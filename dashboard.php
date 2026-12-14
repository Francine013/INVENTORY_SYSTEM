<?php
session_start();
if (!isset($_SESSION['User_id'])) {
    header("Location: login.php");
    exit;
}

require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

if ($conn instanceof PDO) {
    validateActiveSession($conn);
    ensureRevenueDateColumns($conn);
}

$Username = $_SESSION['Username'] ?? '';
$User_id = $_SESSION['User_id'];

$table = 'users';
$stmt = $conn->prepare("SELECT * FROM $table WHERE User_id = ?");
$stmt->execute([$User_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

$Role = $user['Role'] ?? $_SESSION['Role'] ?? 'ADMIN';
$First_Name = $user['First_Name'] ?? '';
$Last_Name = $user['Last_Name'] ?? '';

$audit_success = $_SESSION['audit_success'] ?? null;
$generic_success = $_SESSION['success_msg'] ?? null;
if ($audit_success || $generic_success) {
    unset($_SESSION['audit_success']);
    unset($_SESSION['success_msg']);
}

// Allow all roles to access dashboard, but content differs
require_once "includes/notif_triggers.php";
checkLowStockAlerts($conn);
if (in_array($Role, ['ADMIN']))
    checkPendingPurchaseOrders($conn);
if (in_array($Role, ['CASHIER', 'ADMIN']))
    checkPendingCODDeliveries($conn);

if (!isset($_SESSION['Role'])) {
    header("Location: login.php");
    exit;
}

// Role-scoped metric defaults. Declared before the query block so neither the
// catch handler below nor the templates can ever read an undefined variable.
$cashierTodaySales = 0;
$monthTransactions = 0;
$monthSold = 0;
$pendingRTV = 0;

try {
    // ========== KEY BUSINESS METRICS ==========
    // Pending Purchase Orders
    //
    // The WHERE is the shared pendingPurchaseOrderLineWhere() fragment, the same
    // one fetch_pending_po.php filters on, so the card and its modal answer the
    // same question. One purchase_orders row is one ordered line, so COUNT(*) is
    // the number of lines the modal lists.
    $pendingPO = metric_query($conn, "
        SELECT COUNT(*)
        FROM purchase_orders
        WHERE " . pendingPurchaseOrderLineWhere('') . "
    ", 'pendingPO');

    $pendingPOCost = metric_query($conn, "
        SELECT COALESCE(SUM(Total_Cost), 0)
        FROM purchase_orders
        WHERE " . pendingPurchaseOrderLineWhere('') . "
    ", 'pendingPOCost');

    $totalProducts = metric_query($conn, "
        SELECT COUNT(DISTINCT i.Variant_ID)
        FROM inventory i
        INNER JOIN product_variants pv ON i.Variant_ID = pv.Variant_ID
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        WHERE i.Quantity_In_Stock > 0 AND p.Status = 'ACTIVE'
    ", 'totalProducts');

    // Inventory Metrics
    $inventoryCost = metric_query($conn, "
        SELECT COALESCE(SUM(i.Quantity_In_Stock * p.Cost_Price), 0)
        FROM inventory i
        INNER JOIN product_variants pv ON i.Variant_ID = pv.Variant_ID
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        WHERE p.Status = 'ACTIVE'
    ", 'inventoryCost');

    $totalStockQty = metric_query($conn, "
        SELECT COALESCE(SUM(i.Quantity_In_Stock), 0)
        FROM inventory i
        INNER JOIN product_variants pv ON i.Variant_ID = pv.Variant_ID
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        WHERE p.Status = 'ACTIVE'
    ", 'totalStockQty');

    $lowStock = metric_query($conn, "
        SELECT COUNT(*) 
        FROM inventory i
        INNER JOIN product_variants pv ON i.Variant_ID = pv.Variant_ID
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        WHERE i.Quantity_In_Stock <= 2 
        AND i.Quantity_In_Stock > 0 
        AND p.Status = 'ACTIVE'
        AND IFNULL(pv.Barcode, '') != '' 
        AND TRIM(pv.Barcode) != ''
    ", 'lowStock');

    // Admin's daily revenue uses the same sales-only definition as the Cashier
    // card and today's-sales modal. Exchange adjustments are not sales revenue.
    $todaySales = metric_query($conn, "
        SELECT COALESCE(SUM(s.Total), 0)
        FROM sales s
        WHERE DATE(COALESCE(s.Payment_Verified_At, s.Sale_Date)) = CURDATE()
          AND (
                (s.is_Online = 'Yes' AND " . salesRevenueStatusFilter('s') . ")
             OR (s.is_Online = 'No' AND s.Status = 'COMPLETED')
          )
    ", 'todaySales');

    // ═══════════════════════════════════════════════════════════════════════
    // Role-scoped metrics
    //
    // Each of these backs a card that is shown to exactly one role, so they are
    // only queried for that role. Every metric above this block is computed for
    // everyone and is left exactly as it was.
    // ═══════════════════════════════════════════════════════════════════════
    if ($Role === 'CASHIER') {
        // Both roles display the same sales-only daily revenue total.
        $cashierTodaySales = $todaySales;
    }

    // ═══════════════════════════════════════════════════════════════════════
    // The two monthly cards below are the Cashier's own metrics, which the Admin
    // dashboard now also shows, so they are computed for both roles.
    //
    // Nothing in this block is new or altered: the window, the valid-sale
    // predicate and both queries are the Cashier's existing code, byte for byte,
    // reached by one more role. Only the set of roles that reaches them changed,
    // which is why $cashierTodaySales above stays behind the Cashier-only gate.
    // ═══════════════════════════════════════════════════════════════════════
    if (in_array($Role, ['CASHIER', 'ADMIN'], true)) {
        // ── The window: 1st of the current month up to and including today ─────
        // This is a calendar month to date, NOT a rolling 30-day window. It is
        // written as a half-open range on COALESCE(Payment_Verified_At, Sale_Date)
        // (>= 1st 00:00:00, < tomorrow 00:00:00) rather than
        // DATE_FORMAT(Revenue_Date, '%Y-%m') = 'YYYY-MM', which would also admit
        // anything dated later in the month, and rather than INTERVAL 30 DAY,
        // which would silently slide the window. Both bounds are half-open and
        // adjacent, so the window is exactly the 1st through today inclusive
        // with no gap and no overlap at midnight.
        $monthStart     = date('Y-m-01 00:00:00');
        $dayAfterToday  = date('Y-m-d 00:00:00', strtotime('+1 day'));

        // ── What counts as a valid sale ───────────────────────────────────────
        // Both monthly cards and their detail modals share one definition:
        //
        //   is_Online = 'Yes' → the shared revenue-recognition predicate
        //   is_Online = 'No'  → the shared valid-sale predicate
        //
        // Online and Walk-In are therefore combined, not counted separately.
        //
        // ── Why this cannot double count ─────────────────────────────────────
        // sales.is_Online is enum('Yes','No') NOT NULL, so a row is either
        // online or walk-in and can never satisfy both branches of the OR. Every
        // qualifying sale is therefore returned exactly once, and walk-in rows
        // use the same cancelled, voided, and unpaid-status exclusions.
        $monthValidWhere = "
              COALESCE(s.Payment_Verified_At, s.Sale_Date) >= '{$monthStart}'
              AND COALESCE(s.Payment_Verified_At, s.Sale_Date) < '{$dayAfterToday}'
              AND (
                    (s.is_Online = 'Yes' AND " . salesRevenueStatusFilter('s') . ")
                      OR (s.is_Online = 'No' AND " . salesRevenueStatusFilter('s') . ")
              )";

        $monthTransactions = metric_query($conn, "
            SELECT COUNT(DISTINCT s.Sale_ID)
            FROM sales s
            WHERE {$monthValidWhere}
        ", 'monthTransactions');

        // "Sold" counts units, not peso, across the same valid sales.
        // sales_item.Status is deliberately not filtered: the dashboard's Top
        // Categories query below sums Quantity without a predicate on it, so a
        // per-line status is left visible in the detail table instead of being
        // silently subtracted from the card.
        $monthSold = metric_query($conn, "
            SELECT COALESCE(SUM(si.Quantity), 0)
            FROM sales_item si
            INNER JOIN sales s ON si.Sale_ID = s.Sale_ID
            WHERE {$monthValidWhere}
        ", 'monthSold');
    }

    if ($Role === 'INVENTORY_STAFF') {
        // Pending is two states, not one, and both are still awaiting approval:
        // PENDING has not been dispatched, RIDER_ASSIGNED already has a rider.
        // This is exactly how rtv.php counts its own pending tile ($statPending)
        // and how its list view filters the pending tab, so the card agrees with
        // the RTV page the user is sent to from it.
        $pendingRTV = metric_query($conn, "
            SELECT COUNT(*)
            FROM rtv_records
            WHERE Status IN ('PENDING', 'RIDER_ASSIGNED')
        ", 'pendingRTV');
    }

    // Alerts
    $codOrdersCount = metric_query($conn, "
        SELECT COUNT(*) FROM sales WHERE Payment_Method = 'COD' AND Status = 'PENDING'
    ", 'codOrdersCount');

    // Active Promotions for Dashboard
    $activePromos = metric_rows($conn, "
        SELECT p.*, DATEDIFF(p.End_Date, CURDATE()) as Days_Left, COUNT(pp.Variant_ID) as Product_Count
        FROM promotions p
        LEFT JOIN promotion_products pp ON p.Promo_ID = pp.Promo_ID
        WHERE p.Is_Active = 1 AND CURDATE() BETWEEN p.Start_Date AND p.End_Date
        GROUP BY p.Promo_ID
        ORDER BY p.End_Date ASC
    ", 'activePromos');

    // --- CHART DATA GENERATION ---
    // 1. Sales over last 12 months
    $trendDates = [];
    $trendSalesData = [];

    for ($i = 11; $i >= 0; $i--) {
        $monthStr = date('Y-m', mktime(0, 0, 0, date('m') - $i, 1, date('Y')));
        $monthLabel = date('M Y', mktime(0, 0, 0, date('m') - $i, 1, date('Y')));
        $trendDates[] = $monthLabel;

        $salesAmt = metric_query($conn, "
            SELECT 
                (SELECT COALESCE(SUM(Total), 0) FROM sales WHERE DATE_FORMAT(Revenue_Date, '%Y-%m') = '$monthStr' AND " . salesRevenueStatusFilter() . ")
                +
                (SELECT COALESCE(SUM(Exchange_Difference), 0) FROM activity WHERE Activity_Type = 'EXCHANGE' AND DATE_FORMAT(Transaction_Date, '%Y-%m') = '$monthStr' AND Status = 'COMPLETED')
        ", "trendSales[$monthStr]");

        $trendSalesData[] = (float) $salesAmt;
    }

    // 2. Top Selling Categories
    $topCategories = metric_rows($conn, "
        SELECT c.Category_Name, SUM(si.Quantity) as total_sold
        FROM sales_item si
        INNER JOIN sales s ON si.Sale_ID = s.Sale_ID
        INNER JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        INNER JOIN category c ON p.Category_ID = c.Category_ID
        WHERE s.Status = 'COMPLETED'
        GROUP BY c.Category_ID
        ORDER BY total_sold DESC
        LIMIT 5
    ", 'topCategories');

    $catLabels = [];
    $catData = [];
    foreach ($topCategories as $row) {
        $catLabels[] = $row['Category_Name'];
        $catData[] = (int) $row['total_sold'];
    }

    // (Removed at user's request)

    // Kept as a backstop only. Every metric above is individually guarded by
    // metric_query()/metric_rows(), so a single failing query no longer reaches
    // here and can no longer reset the cards that already succeeded. This block
    // now only supplies values if something outside the guarded metrics throws
    // (the chart aggregation loop, for instance), so it assigns only what is
    // still unset rather than overwriting computed numbers with 0.
} catch (PDOException $e) {
    error_log('dashboard metric block failed: ' . $e->getMessage());
    foreach (['pendingPO', 'pendingPOCost', 'totalProducts', 'inventoryCost', 'totalStockQty',
              'lowStock', 'todaySales', 'cashierTodaySales', 'monthTransactions', 'monthSold',
              'pendingRTV', 'codOrdersCount'] as $unsetMetric) {
        if (!isset($$unsetMetric)) {
            $$unsetMetric = 0;
        }
    }
    foreach (['activePromos', 'topCategories', 'trendDates', 'trendSalesData',
              'catLabels', 'catData'] as $unsetMetric) {
        if (!isset($$unsetMetric)) {
            $$unsetMetric = [];
        }
    }
}
$username = $Username;
$role = $Role;
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - Kicks on the South</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <!-- Include Chart.js -->
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/chartjs-plugin-datalabels@2.0.0"></script>
    <link rel="stylesheet" href="style.css?v=<?php echo time(); ?>">
    <style>
        /* Management Dashboard Custom Styles - Ultra Compact */
        .dashboard-summary-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 10px;
            margin-bottom: 14px;
        }

        .dashboard-charts {
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 10px;
            margin-bottom: 14px;
        }

        .chart-box {
            background: var(--bg-card);
            border-radius: 8px;
            padding: 10px 12px;
            box-shadow: var(--shadow-md);
            border: 1px solid var(--border-color);
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        }

        .chart-box h3 {
            margin-top: 0;
            margin-bottom: 8px;
            font-size: 0.88rem;
            font-weight: 600;
            color: var(--text-primary);
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .chart-box h3 i {
            color: #3498db;
        }

        .chart-container-inner {
            position: relative;
            height: 190px;
            width: 100%;
        }

        @media (max-width: 900px) {
            .dashboard-charts {
                grid-template-columns: 1fr;
            }
        }

        /* Promotions Section Styling */
        .promotions-section {
            margin-top: 14px;
            margin-bottom: 14px;
        }

        .promo-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
            gap: 10px;
            margin-top: 8px;
        }

        .promo-dashboard-card {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 10px;
            padding: 10px 12px;
            color: var(--text-primary);
            position: relative;
            overflow: hidden;
            box-shadow: var(--shadow-md);
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            min-height: 110px;
            transition: transform 0.3s cubic-bezier(0.4, 0, 0.2, 1), box-shadow 0.3s cubic-bezier(0.4, 0, 0.2, 1), border-color 0.3s;
        }

        .promo-dashboard-card:hover {
            transform: translateY(-2px);
            box-shadow: var(--shadow-lg);
            border-color: var(--border-color);
        }

        .promo-card-bg-icon {
            display: none;
        }

        .promo-card-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            width: 100%;
        }

        .promo-badge {
            padding: 3px 8px;
            border-radius: 12px;
            font-size: 0.68rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            background: var(--bg-surface-strong, #f1f5f9);
            border: 1px solid var(--border-color);
        }

        .promo-dashboard-card.percentage .promo-badge {
            color: var(--accent-primary);
        }

        .promo-dashboard-card.fixed .promo-badge {
            color: var(--status-warning);
        }

        .promo-dashboard-card.b1t1 .promo-badge {
            color: var(--status-success);
        }

        .promo-days-badge {
            background: var(--bg-primary);
            border: 1px solid var(--border-color);
            padding: 2px 7px;
            border-radius: 12px;
            font-size: 0.68rem;
            font-weight: 600;
            color: var(--text-secondary);
            display: flex;
            align-items: center;
            gap: 4px;
        }

        .promo-title {
            font-size: 0.88rem;
            font-weight: 700;
            margin: 4px 0 2px 0 !important;
            line-height: 1.25;
            color: var(--text-primary) !important;
        }

        .promo-value-display {
            font-size: 1.2rem;
            font-weight: 800;
            margin: 2px 0;
            letter-spacing: -0.5px;
            color: var(--text-primary);
        }

        .promo-dashboard-card.percentage .promo-value-display {
            color: var(--accent-primary);
        }

        .promo-dashboard-card.fixed .promo-value-display {
            color: var(--status-warning);
        }

        .promo-dashboard-card.b1t1 .promo-value-display {
            color: var(--status-success);
        }

        .promo-footer {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-top: 8px;
            font-size: 0.72rem;
            border-top: 1px solid var(--border-color);
            padding-top: 6px;
            color: var(--text-secondary);
        }
    </style>
</head>

<body>

    <?php include 'includes/sidebar.php'; ?>

    <div class="main-content">
        <!-- Header -->
        <div class="page-header">
            <div class="header-left">
                <p class="date"><?php echo date('l, F j, Y'); ?></p>
            </div>
            <h1 class="page-title">Dashboard Summary</h1>
            <div class="header-right">
                <?php include 'includes/notif_bell.php'; ?>
                <div class="user-profile-section user-header-info">
                    <?php include 'includes/theme_toggle.php'; ?>
                    <div class="user-profile-details">
                        <span class="user-role <?php echo strtolower(str_replace(' ', '_', $Role)); ?>"><?php echo htmlspecialchars(str_replace('_', ' ', $Role)); ?></span>
                        <span class="user-name"><?php echo htmlspecialchars($First_Name . ' ' . $Last_Name); ?></span>
                    </div>
                    <div class="user-avatar-circle <?php echo strtolower(str_replace(' ', '_', $Role)); ?>">
                        <i class="fas fa-user"></i>
                    </div>
                </div>
            </div>
        </div>

        <?php if ($audit_success || $generic_success): ?>
            <!-- Audit Success Modal -->
            <div id="auditSuccessModal" class="audit-modal-overlay">
                <div class="audit-modal-content">
                    <div class="audit-modal-icon">
                        <i class="fas fa-check-circle"></i>
                    </div>
                    <h3 class="audit-modal-title"><?php echo htmlspecialchars($audit_success['title'] ?? 'Audit Submitted Successfully!'); ?></h3>
                    <p class="audit-modal-body">
                        <?php echo htmlspecialchars($audit_success['message'] ?? $generic_success); ?>
                    </p>
                    <?php if (!empty($audit_success['date'])): ?>
                        <div class="audit-modal-date">
                            <i class="far fa-calendar-alt"></i> Date: <?php echo htmlspecialchars($audit_success['date']); ?>
                        </div>
                    <?php endif; ?>
                    <div class="audit-modal-actions">
                        <?php if (in_array($Role, ['CASHIER', 'ADMIN'])): ?>
                            <a href="POS.php" class="btn-audit-modal btn-primary">
                                <i class="fas fa-cash-register"></i> Go to POS
                            </a>
                        <?php endif; ?>
                        <button type="button" class="btn-audit-modal btn-secondary" onclick="closeAuditSuccessModal()">
                            Close
                        </button>
                    </div>
                </div>
            </div>

            <style>
                .audit-modal-overlay {
                    position: fixed;
                    top: 0; left: 0; right: 0; bottom: 0;
                    background: rgba(0, 0, 0, 0.6);
                    backdrop-filter: blur(4px);
                    z-index: 9999;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    animation: fadeIn 0.25s ease-out;
                }

                .audit-modal-content {
                    background: var(--bg-card, #ffffff);
                    color: var(--text-primary, #1e293b);
                    width: 90%;
                    max-width: 440px;
                    padding: 30px 24px;
                    border-radius: 16px;
                    text-align: center;
                    box-shadow: 0 20px 25px -5px rgba(0,0,0,0.2), 0 10px 10px -5px rgba(0,0,0,0.1);
                    border: 1px solid var(--border-color, #e2e8f0);
                    animation: slideUp 0.3s cubic-bezier(0.34, 1.56, 0.64, 1);
                }

                .audit-modal-icon {
                    font-size: 54px;
                    color: #10b981;
                    margin-bottom: 12px;
                    line-height: 1;
                }

                .audit-modal-title {
                    font-size: 20px;
                    font-weight: 700;
                    margin-bottom: 8px;
                }

                .audit-modal-body {
                    font-size: 14px;
                    color: var(--text-secondary, #64748b);
                    line-height: 1.5;
                    margin-bottom: 16px;
                }

                .audit-modal-date {
                    font-size: 12px;
                    font-weight: 600;
                    background: var(--bg-surface-strong, #f8f9fb);
                    padding: 6px 12px;
                    border-radius: 6px;
                    display: inline-block;
                    margin-bottom: 20px;
                    color: var(--text-primary, #334155);
                }

                .audit-modal-actions {
                    display: flex;
                    gap: 10px;
                    justify-content: center;
                }

                .btn-audit-modal {
                    padding: 10px 20px;
                    border-radius: 8px;
                    font-size: 13px;
                    font-weight: 600;
                    cursor: pointer;
                    text-decoration: none;
                    display: inline-flex;
                    align-items: center;
                    gap: 8px;
                    border: none;
                    transition: transform 0.15s, opacity 0.15s;
                }

                .btn-audit-modal:hover {
                    opacity: 0.9;
                    transform: translateY(-1px);
                }

                .btn-audit-modal.btn-primary {
                    background: var(--accent-primary, #c11b17);
                    color: #ffffff;
                }

                .btn-audit-modal.btn-secondary {
                    background: var(--bg-surface-strong, #e2e8f0);
                    color: var(--text-primary, #334155);
                }

                @keyframes fadeIn {
                    from { opacity: 0; }
                    to { opacity: 1; }
                }

                @keyframes slideUp {
                    from { opacity: 0; transform: translateY(20px); }
                    to { opacity: 1; transform: translateY(0); }
                }
            </style>

            <script>
                function closeAuditSuccessModal() {
                    const modal = document.getElementById('auditSuccessModal');
                    if (modal) modal.style.display = 'none';
                }
            </script>
        <?php endif; ?>

        <!-- Dashboard Main Content -->

        <h2 class="section-title"><i class="fas fa-chart-pie"></i> Business Overview</h2>
        <!-- Summary Cards Row -->
        <?php if ($Role === 'CASHIER'): ?>
            <!-- ══ Cashier: 3 sales metrics (Today's Total Revenue highlighted in red) ══ -->
            <div class="dashboard-summary-grid role-cashier">
                <div class="metric-card light highlight-red clickable-card" onclick="openTodaySalesModal()">
                    <div class="metric-value">₱<?php echo number_format($cashierTodaySales, 2); ?></div>
                    <div class="metric-label">Today's Total Revenue</div>
                </div>

                <div class="metric-card sales clickable-card" onclick="openMonthTransactionsModal()">
                    <div class="metric-value"><?php echo number_format($monthTransactions); ?></div>
                    <div class="metric-label">Total Transactions (Month to Date)</div>
                    <div class="metric-subtext">
                        <span style="color: var(--text-secondary); font-weight: 600;"><i class="fas fa-calendar-alt"></i>
                            <?php echo htmlspecialchars(date('F Y')); ?></span>
                    </div>
                </div>

                <div class="metric-card profit clickable-card" onclick="openMonthSoldModal()">
                    <div class="metric-value"><?php echo number_format($monthSold); ?></div>
                    <div class="metric-label">Total Sold (Month to Date)</div>
                    <div class="metric-subtext">
                        <span style="color: var(--text-secondary); font-weight: 600;"><i class="fas fa-calendar-alt"></i>
                            <?php echo htmlspecialchars(date('F Y')); ?></span>
                    </div>
                </div>
            </div>
        <?php elseif ($Role === 'INVENTORY_STAFF'): ?>
            <!-- ══ Inventory Staff: 4 stock & procurement metrics (Total Item Stocks highlighted in red) ══ -->
            <div class="dashboard-summary-grid role-inventory_staff">
                <div class="metric-card light warning highlight-red clickable-card" onclick="openStockItemsModal()">
                    <div class="metric-value"><?php echo number_format($totalStockQty); ?></div>
                    <div class="metric-label">Total Item Stocks</div>
                    <div class="metric-subtext">
                        <?php if ($lowStock > 0): ?>
                            <span style="color: rgba(255, 255, 255, 0.95); font-weight: 600;"><i
                                    class="fas fa-exclamation-circle"></i>
                                <?php echo $lowStock; ?> low stock item(s)</span>
                        <?php else: ?>
                            <span style="color: rgba(255, 255, 255, 0.95); font-weight: 600;"><i class="fas fa-check-circle"></i>
                                Stock levels are healthy</span>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="metric-card inventory clickable-card" onclick="openActiveProductsModal()">
                    <div class="metric-value"><?php echo $totalProducts; ?></div>
                    <div class="metric-label">Active Stocks</div>
                </div>

                <div class="metric-card pending clickable-card" onclick="openPendingRtvModal()">
                    <div class="metric-value"><?php echo $pendingRTV; ?></div>
                    <div class="metric-label">Pending RTV</div>
                    <div class="metric-subtext">
                        <span style="color: var(--text-secondary); font-weight: 600;"><i class="fas fa-undo-alt"></i>
                            Awaiting approval</span>
                    </div>
                </div>

                <div class="metric-card warning clickable-card" onclick="openPendingPoModal()">
                    <div class="metric-value"><?php echo $pendingPO; ?></div>
                    <div class="metric-label">Pending PO</div>
                    <div class="metric-subtext">
                        <span style="color: var(--text-secondary); font-weight: 600;"><i class="fas fa-truck"></i>
                            Awaiting receipt</span>
                    </div>
                </div>
            </div>
        <?php else: ?>
            <!-- ══ Admin: 6 metric cards in 2 rows ══ -->
            <div class="admin-metrics-container">
                <!-- Top Row: Today's Sales Revenue and Total Inventory Cost (Red & slightly wider) -->
                <div class="admin-metrics-row top-row">
                    <div class="metric-card light clickable-card" onclick="openTodaySalesModal()">
                        <div class="metric-value">₱<?php echo number_format($todaySales, 2); ?></div>
                        <div class="metric-label">Today's Sales Revenue</div>
                    </div>

                    <div class="metric-card cost highlight-red clickable-card"
                        onclick="location.href='reports.php?report_type=inventory_valuation'">
                        <div class="metric-value">₱<?php echo number_format($inventoryCost, 2); ?></div>
                        <div class="metric-label">Total Inventory Cost</div>
                    </div>
                </div>

                <!-- Bottom Row: Remaining 4 metric cards (slightly thinner, same overall width) -->
                <div class="admin-metrics-row bottom-row">
                    <div class="metric-card inventory clickable-card" onclick="openActiveProductsModal()">
                        <div class="metric-value"><?php echo $totalProducts; ?></div>
                        <div class="metric-label">Active Products</div>
                    </div>

                    <div class="metric-card light warning clickable-card" onclick="openStockItemsModal()">
                        <div class="metric-value"><?php echo number_format($totalStockQty); ?></div>
                        <div class="metric-label">Total Items in Stock</div>
                        <div class="metric-subtext">
                            <?php if ($lowStock > 0): ?>
                                <span style="color: var(--status-error); font-weight: 600;"><i
                                        class="fas fa-exclamation-circle"></i>
                                    <?php echo $lowStock; ?> low stock item(s)</span>
                            <?php else: ?>
                                <span style="color: var(--status-success); font-weight: 600;"><i class="fas fa-check-circle"></i>
                                    Stock levels are healthy</span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="metric-card sales clickable-card" onclick="openMonthTransactionsModal()">
                        <div class="metric-value"><?php echo number_format($monthTransactions); ?></div>
                        <div class="metric-label">Total Transactions (Month to Date)</div>
                        <div class="metric-subtext">
                            <span style="color: var(--text-secondary); font-weight: 600;"><i class="fas fa-calendar-alt"></i>
                                <?php echo htmlspecialchars(date('F Y')); ?></span>
                        </div>
                    </div>

                    <div class="metric-card profit clickable-card" onclick="openMonthSoldModal()">
                        <div class="metric-value"><?php echo number_format($monthSold); ?></div>
                        <div class="metric-label">Total Sold (Month to Date)</div>
                        <div class="metric-subtext">
                            <span style="color: var(--text-secondary); font-weight: 600;"><i class="fas fa-calendar-alt"></i>
                                <?php echo htmlspecialchars(date('F Y')); ?></span>
                        </div>
                    </div>
                </div>
            </div>
        <?php endif; ?>



        <?php
        // Shared <th> style for every card-detail table below. This is the exact
        // inline style the Today's Sales modal used on its own headers, so the
        // tables are pixel-identical to the original one.
        $metricThStyle = 'text-align:left; padding: 12px 10px; border-bottom: 1px solid var(--border-color); color: var(--text-secondary);';

        // Detail modals are emitted per role, so a page only ever carries the
        // markup for cards that role can actually open. This mirrors the strict
        // card gating in the summary grid above.
        $canSeeSales = in_array($Role, ['CASHIER', 'ADMIN'], true);
        $canSeeStock = in_array($Role, ['INVENTORY_STAFF', 'ADMIN'], true);

        // Inventory Staff renamed two of these cards, so the two shared stock
        // modals carry the same role-specific heading as the card they were
        // opened from. Admin keeps its original wording untouched.
        $activeStockTitle = $Role === 'INVENTORY_STAFF' ? 'Active Stocks' : 'Active Products';
        $totalStockTitle = $Role === 'INVENTORY_STAFF' ? 'Total Item Stocks' : 'Items in Stock';
        ?>

        <?php if ($canSeeSales): ?>
            <div id="todaySalesModal" class="modal" onclick="if (event.target === this) closeTodaySalesModal()">
                <div class="modal-content">
                    <div class="modal-header"
                        style="display:flex; justify-content:space-between; align-items:center; gap:16px;">
                        <div>
                            <h2>Today's Completed Sales</h2>
                            <p style="margin: 8px 0 0; color: var(--text-secondary); font-size: 0.95rem;">A breakdown of
                                all completed sales for today.</p>
                        </div>
                        <div style="display:flex; align-items:center; gap:8px;">
                            <button type="button" class="btn btn-primary" id="todaySalesPrintBtn"
                                onclick="printTodaySales()">Print</button>
                            <button type="button" class="btn btn-secondary" onclick="closeTodaySalesModal()">Close</button>
                        </div>
                    </div>
                <div class="modal-body" style="padding-top: 12px;">
                    <div id="todaySalesLoading" style="text-align:center; padding: 40px 20px; color: var(--text-secondary);">
                        <i class="fas fa-spinner fa-spin" style="font-size: 2rem; margin-bottom: 16px; display:inline-block;"></i>
                        <p style="margin: 0;">Loading latest sales...</p>
                    </div>

                    <div id="todaySalesError" style="display:none; text-align:center; padding: 40px 20px; color: var(--status-error);">
                        <i class="fas fa-exclamation-circle" style="font-size: 2rem; margin-bottom: 16px; display:inline-block;"></i>
                        <p style="margin: 0;" id="todaySalesErrorMsg">Could not load sales data.</p>
                    </div>

                    <div id="todaySalesContent" style="display:none;">
                        <div style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:10px; font-size:0.85rem; color:var(--text-secondary);">
                            <span id="todaySalesCount"></span>
                            <span id="todaySalesTotal" style="font-weight:700; color:var(--text-primary);"></span>
                        </div>
                        <div style="overflow-x:auto;">
                            <table style="width:100%; border-collapse: collapse;">
                                <thead>
                                    <tr>
                                        <th
                                            style="text-align:left; padding: 12px 10px; border-bottom: 1px solid var(--border-color); color: var(--text-secondary);">
                                            Transaction</th>
                                        <th
                                            style="text-align:right; padding: 12px 10px; border-bottom: 1px solid var(--border-color); color: var(--text-secondary);">
                                            Total</th>
                                        <th
                                            style="text-align:left; padding: 12px 10px; border-bottom: 1px solid var(--border-color); color: var(--text-secondary);">
                                            Payment</th>
                                        <th
                                            style="text-align:left; padding: 12px 10px; border-bottom: 1px solid var(--border-color); color: var(--text-secondary);">
                                            Order Type</th>
                                        <th
                                            style="text-align:left; padding: 12px 10px; border-bottom: 1px solid var(--border-color); color: var(--text-secondary);">
                                            Date</th>
                                        <th
                                            style="text-align:left; padding: 12px 10px; border-bottom: 1px solid var(--border-color); color: var(--text-secondary);">
                                            Cashier</th>
                                    </tr>
                                </thead>
                                <tbody id="todaySalesTableBody"></tbody>
                            </table>
                        </div>
                    </div>

                    <div id="todaySalesEmpty" style="display:none; text-align:center; padding: 40px 20px; color: var(--text-secondary);">
                        <i class="fas fa-receipt"
                            style="font-size: 2rem; margin-bottom: 16px; display:inline-block;"></i>
                        <p style="margin: 0;">No completed sales recorded for today.</p>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <?php if ($canSeeStock): ?>
            <!-- Active Stocks / Active Products detail modal -->
        <div id="activeProductsModal" class="modal" onclick="if (event.target === this) closeActiveProductsModal()">
            <div class="modal-content">
                <div class="modal-header"
                    style="display:flex; justify-content:space-between; align-items:center; gap:16px;">
                    <div>
                        <h2><?php echo htmlspecialchars($activeStockTitle); ?></h2>
                        <p style="margin: 8px 0 0; color: var(--text-secondary); font-size: 0.95rem;">Every in-stock
                            variant of every active product.</p>
                    </div>
                    <div style="display:flex; align-items:center; gap:8px;">
                        <button type="button" class="btn btn-primary" id="activeProductsPrintBtn"
                            onclick="printActiveProducts()">Print</button>
                        <button type="button" class="btn btn-secondary" onclick="closeActiveProductsModal()">Close</button>
                    </div>
                </div>
                <div class="modal-body" style="padding-top: 12px;">
                    <div id="activeProductsLoading"
                        style="text-align:center; padding: 40px 20px; color: var(--text-secondary);">
                        <i class="fas fa-spinner fa-spin" style="font-size: 2rem; margin-bottom: 16px; display:inline-block;"></i>
                        <p style="margin: 0;">Loading active products...</p>
                    </div>

                    <div id="activeProductsError" style="display:none; text-align:center; padding: 40px 20px; color: var(--status-error);">
                        <i class="fas fa-exclamation-circle" style="font-size: 2rem; margin-bottom: 16px; display:inline-block;"></i>
                        <p style="margin: 0;" id="activeProductsErrorMsg">Could not load active products.</p>
                    </div>

                    <div id="activeProductsContent" style="display:none;">
                        <div
                            style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:10px; font-size:0.85rem; color:var(--text-secondary);">
                            <span id="activeProductsCount"></span>
                            <span id="activeProductsTotal" style="font-weight:700; color:var(--text-primary);"></span>
                        </div>
                        <div style="overflow-x:auto;">
                            <table style="width:100%; border-collapse: collapse;">
                                <thead>
                                    <tr>
                                        <th style="<?php echo $metricThStyle; ?>">Product</th>
                                        <th style="<?php echo $metricThStyle; ?>">Brand</th>
                                        <th style="<?php echo $metricThStyle; ?>">Category</th>
                                        <th style="<?php echo $metricThStyle; ?>">Variant</th>
                                        <th style="<?php echo $metricThStyle; ?>">SKU</th>
                                        <th style="<?php echo $metricThStyle; ?>">Barcode</th>
                                        <th style="<?php echo $metricThStyle; ?>text-align:right;">In Stock</th>
                                    </tr>
                                </thead>
                                <tbody id="activeProductsTableBody"></tbody>
                            </table>
                        </div>
                    </div>

                    <div id="activeProductsEmpty" style="display:none; text-align:center; padding: 40px 20px; color: var(--text-secondary);">
                        <i class="fas fa-box-open"
                            style="font-size: 2rem; margin-bottom: 16px; display:inline-block;"></i>
                        <p style="margin: 0;">No active products currently have stock.</p>
                    </div>
                </div>
            </div>
        </div>

        <!-- Total Items in Stock detail modal -->
        <div id="stockItemsModal" class="modal" onclick="if (event.target === this) closeStockItemsModal()">
            <div class="modal-content">
                <div class="modal-header"
                    style="display:flex; justify-content:space-between; align-items:center; gap:16px;">
                    <div>
                        <h2><?php echo htmlspecialchars($totalStockTitle); ?></h2>
                        <p style="margin: 8px 0 0; color: var(--text-secondary); font-size: 0.95rem;">All stock lines
                            for active products and their quantities.</p>
                    </div>
                    <div style="display:flex; align-items:center; gap:8px;">
                        <button type="button" class="btn btn-primary" id="stockItemsPrintBtn"
                            onclick="printStockItems()">Print</button>
                        <button type="button" class="btn btn-secondary" onclick="closeStockItemsModal()">Close</button>
                    </div>
                </div>
                <div class="modal-body" style="padding-top: 12px;">
                    <div id="stockItemsLoading"
                        style="text-align:center; padding: 40px 20px; color: var(--text-secondary);">
                        <i class="fas fa-spinner fa-spin" style="font-size: 2rem; margin-bottom: 16px; display:inline-block;"></i>
                        <p style="margin: 0;">Loading stock items...</p>
                    </div>

                    <div id="stockItemsError" style="display:none; text-align:center; padding: 40px 20px; color: var(--status-error);">
                        <i class="fas fa-exclamation-circle" style="font-size: 2rem; margin-bottom: 16px; display:inline-block;"></i>
                        <p style="margin: 0;" id="stockItemsErrorMsg">Could not load stock items.</p>
                    </div>

                    <div id="stockItemsContent" style="display:none;">
                        <div
                            style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:10px; font-size:0.85rem; color:var(--text-secondary);">
                            <span id="stockItemsCount"></span>
                            <span id="stockItemsTotal" style="font-weight:700; color:var(--text-primary);"></span>
                        </div>
                        <div style="overflow-x:auto;">
                            <table style="width:100%; border-collapse: collapse;">
                                <thead>
                                    <tr>
                                        <th style="<?php echo $metricThStyle; ?>">Product</th>
                                        <th style="<?php echo $metricThStyle; ?>">Brand</th>
                                        <th style="<?php echo $metricThStyle; ?>">Category</th>
                                        <th style="<?php echo $metricThStyle; ?>">Variant</th>
                                        <th style="<?php echo $metricThStyle; ?>">SKU</th>
                                        <th style="<?php echo $metricThStyle; ?>">Barcode</th>
                                        <th style="<?php echo $metricThStyle; ?>text-align:right;">Qty in Stock</th>
                                    </tr>
                                </thead>
                                <tbody id="stockItemsTableBody"></tbody>
                            </table>
                        </div>
                    </div>

                    <div id="stockItemsEmpty" style="display:none; text-align:center; padding: 40px 20px; color: var(--text-secondary);">
                        <i class="fas fa-boxes"
                            style="font-size: 2rem; margin-bottom: 16px; display:inline-block;"></i>
                        <p style="margin: 0;">No stock items recorded for active products.</p>
                    </div>
                </div>
            </div>
        </div>

        <?php endif; ?>

        <?php if ($Role === 'ADMIN'): ?>
            <!-- Active Promo detail modal -->
        <div id="activePromosModal" class="modal" onclick="if (event.target === this) closeActivePromosModal()">
            <div class="modal-content">
                <div class="modal-header"
                    style="display:flex; justify-content:space-between; align-items:center; gap:16px;">
                    <div>
                        <h2>Active Promotions</h2>
                        <p style="margin: 8px 0 0; color: var(--text-secondary); font-size: 0.95rem;">A breakdown of
                            every promotion that is switched on and within its date range.</p>
                    </div>
                    <div style="display:flex; align-items:center; gap:8px;">
                        <button type="button" class="btn btn-primary" id="activePromosPrintBtn"
                            onclick="printActivePromos()">Print</button>
                        <button type="button" class="btn btn-secondary" onclick="closeActivePromosModal()">Close</button>
                    </div>
                </div>
                <div class="modal-body" style="padding-top: 12px;">
                    <div id="activePromosLoading"
                        style="text-align:center; padding: 40px 20px; color: var(--text-secondary);">
                        <i class="fas fa-spinner fa-spin" style="font-size: 2rem; margin-bottom: 16px; display:inline-block;"></i>
                        <p style="margin: 0;">Loading active promotions...</p>
                    </div>

                    <div id="activePromosError" style="display:none; text-align:center; padding: 40px 20px; color: var(--status-error);">
                        <i class="fas fa-exclamation-circle" style="font-size: 2rem; margin-bottom: 16px; display:inline-block;"></i>
                        <p style="margin: 0;" id="activePromosErrorMsg">Could not load active promotions.</p>
                    </div>

                    <div id="activePromosContent" style="display:none;">
                        <div
                            style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:10px; font-size:0.85rem; color:var(--text-secondary);">
                            <span id="activePromosCount"></span>
                            <span id="activePromosTotal" style="font-weight:700; color:var(--text-primary);"></span>
                        </div>
                        <div style="overflow-x:auto;">
                            <table style="width:100%; border-collapse: collapse;">
                                <thead>
                                    <tr>
                                        <th style="<?php echo $metricThStyle; ?>">Promotion</th>
                                        <th style="<?php echo $metricThStyle; ?>">Discount</th>
                                        <th style="<?php echo $metricThStyle; ?>text-align:right;">Products</th>
                                        <th style="<?php echo $metricThStyle; ?>">Start</th>
                                        <th style="<?php echo $metricThStyle; ?>">End</th>
                                        <th style="<?php echo $metricThStyle; ?>">Time Left</th>
                                    </tr>
                                </thead>
                                <tbody id="activePromosTableBody"></tbody>
                            </table>
                        </div>
                    </div>

                    <div id="activePromosEmpty" style="display:none; text-align:center; padding: 40px 20px; color: var(--text-secondary);">
                        <i class="fas fa-tags"
                            style="font-size: 2rem; margin-bottom: 16px; display:inline-block;"></i>
                        <p style="margin: 0;">No promotions are active right now.</p>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <?php if (in_array($Role, ['CASHIER', 'ADMIN'], true)): ?>
            <!-- ══ Cashier + Admin detail modals ══
                 These two modals belong to the two monthly cards, which the Admin
                 dashboard now shows too, so Admin carries the same markup. The
                 modal, its fetch, its reconciliation note and its print sheet are
                 all unchanged; the cards simply have to be openable. -->

            <!-- Total Transactions (1 Month) detail modal -->
            <div id="monthTransactionsModal" class="modal"
                onclick="if (event.target === this) closeMonthTransactionsModal()">
                <div class="modal-content">
                    <div class="modal-header"
                        style="display:flex; justify-content:space-between; align-items:center; gap:16px;">
                        <div>
                            <h2>Total Transactions (1 Month)</h2>
                            <p style="margin: 8px 0 0; color: var(--text-secondary); font-size: 0.95rem;">Every valid
                                sale from both Online and Walk-In orders, from the 1st of
                                <?php echo htmlspecialchars(date('F Y')); ?> up to today.</p>
                        </div>
                        <div style="display:flex; align-items:center; gap:8px;">
                            <button type="button" class="btn btn-primary" id="monthTransactionsPrintBtn"
                                onclick="printMonthTransactions()">Print</button>
                            <button type="button" class="btn btn-secondary"
                                onclick="closeMonthTransactionsModal()">Close</button>
                        </div>
                    </div>
                    <div class="modal-body" style="padding-top: 12px;">
                        <div id="monthTransactionsLoading"
                            style="text-align:center; padding: 40px 20px; color: var(--text-secondary);">
                            <i class="fas fa-spinner fa-spin"
                                style="font-size: 2rem; margin-bottom: 16px; display:inline-block;"></i>
                            <p style="margin: 0;">Loading transactions...</p>
                        </div>

                        <div id="monthTransactionsError"
                            style="display:none; text-align:center; padding: 40px 20px; color: var(--status-error);">
                            <i class="fas fa-exclamation-circle"
                                style="font-size: 2rem; margin-bottom: 16px; display:inline-block;"></i>
                            <p style="margin: 0;" id="monthTransactionsErrorMsg">Could not load transactions.</p>
                        </div>

                        <div id="monthTransactionsContent" style="display:none;">
                            <div
                                style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:10px; font-size:0.85rem; color:var(--text-secondary);">
                                <span id="monthTransactionsCount"></span>
                                <span id="monthTransactionsTotal"
                                    style="font-weight:700; color:var(--text-primary);"></span>
                            </div>
                            <div class="reconcile-note" id="monthTransactionsReconcile" style="display:none;"></div>
                            <div style="overflow-x:auto;">
                                <table style="width:100%; border-collapse: collapse;">
                                    <thead>
                                        <tr>
                                            <th style="<?php echo $metricThStyle; ?>">Transaction</th>
                                            <th style="<?php echo $metricThStyle; ?>">Date</th>
                                            <th style="<?php echo $metricThStyle; ?>">Order Type</th>
                                            <th style="<?php echo $metricThStyle; ?>">Status</th>
                                            <th style="<?php echo $metricThStyle; ?>">Payment</th>
                                            <th style="<?php echo $metricThStyle; ?>text-align:right;">Items</th>
                                            <th style="<?php echo $metricThStyle; ?>text-align:right;">Units</th>
                                            <th style="<?php echo $metricThStyle; ?>text-align:right;">Total</th>
                                            <th style="<?php echo $metricThStyle; ?>">Cashier</th>
                                        </tr>
                                    </thead>
                                    <tbody id="monthTransactionsTableBody"></tbody>
                                </table>
                            </div>
                        </div>

                        <div id="monthTransactionsEmpty"
                            style="display:none; text-align:center; padding: 40px 20px; color: var(--text-secondary);">
                            <i class="fas fa-receipt"
                                style="font-size: 2rem; margin-bottom: 16px; display:inline-block;"></i>
                            <p style="margin: 0;">No valid sales recorded this month.</p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Total Sold (1 Month) detail modal -->
            <div id="monthSoldModal" class="modal" onclick="if (event.target === this) closeMonthSoldModal()">
                <div class="modal-content">
                    <div class="modal-header"
                        style="display:flex; justify-content:space-between; align-items:center; gap:16px;">
                        <div>
                            <h2>Total Sold (1 Month)</h2>
                            <p style="margin: 8px 0 0; color: var(--text-secondary); font-size: 0.95rem;">Every unit
                                sold on valid Online and Walk-In sales, from the 1st of
                                <?php echo htmlspecialchars(date('F Y')); ?> up to today.</p>
                        </div>
                        <div style="display:flex; align-items:center; gap:8px;">
                            <button type="button" class="btn btn-primary" id="monthSoldPrintBtn"
                                onclick="printMonthSold()">Print</button>
                            <button type="button" class="btn btn-secondary" onclick="closeMonthSoldModal()">Close</button>
                        </div>
                    </div>
                    <div class="modal-body" style="padding-top: 12px;">
                        <div id="monthSoldLoading"
                            style="text-align:center; padding: 40px 20px; color: var(--text-secondary);">
                            <i class="fas fa-spinner fa-spin"
                                style="font-size: 2rem; margin-bottom: 16px; display:inline-block;"></i>
                            <p style="margin: 0;">Loading sold items...</p>
                        </div>

                        <div id="monthSoldError"
                            style="display:none; text-align:center; padding: 40px 20px; color: var(--status-error);">
                            <i class="fas fa-exclamation-circle"
                                style="font-size: 2rem; margin-bottom: 16px; display:inline-block;"></i>
                            <p style="margin: 0;" id="monthSoldErrorMsg">Could not load sold items.</p>
                        </div>

                        <div id="monthSoldContent" style="display:none;">
                            <div
                                style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:10px; font-size:0.85rem; color:var(--text-secondary);">
                                <span id="monthSoldCount"></span>
                                <span id="monthSoldTotal" style="font-weight:700; color:var(--text-primary);"></span>
                            </div>
                            <div class="reconcile-note" id="monthSoldReconcile" style="display:none;"></div>
                            <div style="overflow-x:auto;">
                                <table style="width:100%; border-collapse: collapse;">
                                    <thead>
                                        <tr>
                                            <th style="<?php echo $metricThStyle; ?>">Transaction</th>
                                            <th style="<?php echo $metricThStyle; ?>">Date</th>
                                            <th style="<?php echo $metricThStyle; ?>">Order Type</th>
                                            <th style="<?php echo $metricThStyle; ?>">Product</th>
                                            <th style="<?php echo $metricThStyle; ?>">Brand</th>
                                            <th style="<?php echo $metricThStyle; ?>">Category</th>
                                            <th style="<?php echo $metricThStyle; ?>">Variant</th>
                                            <th style="<?php echo $metricThStyle; ?>">SKU</th>
                                            <th style="<?php echo $metricThStyle; ?>text-align:right;">Qty Sold</th>
                                        </tr>
                                    </thead>
                                    <tbody id="monthSoldTableBody"></tbody>
                                </table>
                            </div>
                        </div>

                        <div id="monthSoldEmpty"
                            style="display:none; text-align:center; padding: 40px 20px; color: var(--text-secondary);">
                            <i class="fas fa-box-open"
                                style="font-size: 2rem; margin-bottom: 16px; display:inline-block;"></i>
                            <p style="margin: 0;">No units sold on valid sales this month.</p>
                        </div>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($Role === 'INVENTORY_STAFF'): ?>
            <!-- ══ Inventory Staff detail modals ══ -->

            <!-- Pending RTV detail modal -->
            <div id="pendingRtvModal" class="modal" onclick="if (event.target === this) closePendingRtvModal()">
                <div class="modal-content">
                    <div class="modal-header"
                        style="display:flex; justify-content:space-between; align-items:center; gap:16px;">
                        <div>
                            <h2>Pending RTV</h2>
                            <p style="margin: 8px 0 0; color: var(--text-secondary); font-size: 0.95rem;">Every return to
                                vendor still awaiting approval.</p>
                        </div>
                        <div style="display:flex; align-items:center; gap:8px;">
                            <button type="button" class="btn btn-primary" id="pendingRtvPrintBtn"
                                onclick="printPendingRtv()">Print</button>
                            <button type="button" class="btn btn-secondary" onclick="closePendingRtvModal()">Close</button>
                        </div>
                    </div>
                    <div class="modal-body" style="padding-top: 12px;">
                        <div id="pendingRtvLoading"
                            style="text-align:center; padding: 40px 20px; color: var(--text-secondary);">
                            <i class="fas fa-spinner fa-spin"
                                style="font-size: 2rem; margin-bottom: 16px; display:inline-block;"></i>
                            <p style="margin: 0;">Loading pending returns...</p>
                        </div>

                        <div id="pendingRtvError"
                            style="display:none; text-align:center; padding: 40px 20px; color: var(--status-error);">
                            <i class="fas fa-exclamation-circle"
                                style="font-size: 2rem; margin-bottom: 16px; display:inline-block;"></i>
                            <p style="margin: 0;" id="pendingRtvErrorMsg">Could not load pending returns.</p>
                        </div>

                        <div id="pendingRtvContent" style="display:none;">
                            <div
                                style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:10px; font-size:0.85rem; color:var(--text-secondary);">
                                <span id="pendingRtvCount"></span>
                                <span id="pendingRtvTotal" style="font-weight:700; color:var(--text-primary);"></span>
                            </div>
                            <div style="overflow-x:auto;">
                                <table style="width:100%; border-collapse: collapse;">
                                    <thead>
                                        <tr>
                                            <th style="<?php echo $metricThStyle; ?>">RTV #</th>
                                            <th style="<?php echo $metricThStyle; ?>">Product</th>
                                            <th style="<?php echo $metricThStyle; ?>">Variant</th>
                                            <th style="<?php echo $metricThStyle; ?>">SKU</th>
                                            <th style="<?php echo $metricThStyle; ?>">Supplier</th>
                                            <th style="<?php echo $metricThStyle; ?>text-align:right;">Qty</th>
                                            <th style="<?php echo $metricThStyle; ?>">Status</th>
                                            <th style="<?php echo $metricThStyle; ?>">Rider</th>
                                            <th style="<?php echo $metricThStyle; ?>">Created</th>
                                        </tr>
                                    </thead>
                                    <tbody id="pendingRtvTableBody"></tbody>
                                </table>
                            </div>
                        </div>

                        <div id="pendingRtvEmpty"
                            style="display:none; text-align:center; padding: 40px 20px; color: var(--text-secondary);">
                            <i class="fas fa-circle-check"
                                style="font-size: 2rem; margin-bottom: 16px; display:inline-block;"></i>
                            <p style="margin: 0;">No returns are awaiting approval.</p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Pending PO detail modal -->
            <div id="pendingPoModal" class="modal" onclick="if (event.target === this) closePendingPoModal()">
                <div class="modal-content">
                    <div class="modal-header"
                        style="display:flex; justify-content:space-between; align-items:center; gap:16px;">
                        <div>
                            <h2>Pending PO</h2>
                            <p style="margin: 8px 0 0; color: var(--text-secondary); font-size: 0.95rem;">Every purchase
                                order line still awaiting receipt.</p>
                        </div>
                        <div style="display:flex; align-items:center; gap:8px;">
                            <button type="button" class="btn btn-primary" id="pendingPoPrintBtn"
                                onclick="printPendingPo()">Print</button>
                            <button type="button" class="btn btn-secondary" onclick="closePendingPoModal()">Close</button>
                        </div>
                    </div>
                    <div class="modal-body" style="padding-top: 12px;">
                        <div id="pendingPoLoading"
                            style="text-align:center; padding: 40px 20px; color: var(--text-secondary);">
                            <i class="fas fa-spinner fa-spin"
                                style="font-size: 2rem; margin-bottom: 16px; display:inline-block;"></i>
                            <p style="margin: 0;">Loading pending purchase orders...</p>
                        </div>

                        <div id="pendingPoError"
                            style="display:none; text-align:center; padding: 40px 20px; color: var(--status-error);">
                            <i class="fas fa-exclamation-circle"
                                style="font-size: 2rem; margin-bottom: 16px; display:inline-block;"></i>
                            <p style="margin: 0;" id="pendingPoErrorMsg">Could not load pending purchase orders.</p>
                        </div>

                        <div id="pendingPoContent" style="display:none;">
                            <div
                                style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; margin-bottom:10px; font-size:0.85rem; color:var(--text-secondary);">
                                <span id="pendingPoCount"></span>
                                <span id="pendingPoTotal" style="font-weight:700; color:var(--text-primary);"></span>
                            </div>
                            <div class="reconcile-note" id="pendingPoReconcile" style="display:none;"></div>
                            <div style="overflow-x:auto;">
                                <table style="width:100%; border-collapse: collapse;">
                                    <thead>
                                        <tr>
                                            <th style="<?php echo $metricThStyle; ?>">PO #</th>
                                            <th style="<?php echo $metricThStyle; ?>">Product</th>
                                            <th style="<?php echo $metricThStyle; ?>">Variant</th>
                                            <th style="<?php echo $metricThStyle; ?>">SKU</th>
                                            <th style="<?php echo $metricThStyle; ?>">Supplier</th>
                                            <th style="<?php echo $metricThStyle; ?>text-align:right;">Ordered</th>
                                            <th style="<?php echo $metricThStyle; ?>text-align:right;">Cost</th>
                                            <th style="<?php echo $metricThStyle; ?>text-align:right;">Total</th>
                                            <th style="<?php echo $metricThStyle; ?>">Expected</th>
                                        </tr>
                                    </thead>
                                    <tbody id="pendingPoTableBody"></tbody>
                                </table>
                            </div>
                        </div>

                        <div id="pendingPoEmpty"
                            style="display:none; text-align:center; padding: 40px 20px; color: var(--text-secondary);">
                            <i class="fas fa-circle-check"
                                style="font-size: 2rem; margin-bottom: 16px; display:inline-block;"></i>
                            <p style="margin: 0;">No purchase orders are awaiting receipt.</p>
                        </div>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <?php if (in_array($Role, ['ADMIN'])): ?>
            <h2 class="section-title"><i class="fas fa-chart-line"></i> Sales Analytics</h2>
            <div class="dashboard-charts">
                <div class="chart-box">
                    <h3><i class="fas fa-chart-line"></i> 12-Month Sales Trend</h3>
                    <div class="chart-container-inner">
                        <canvas id="salesTrendChart"></canvas>
                    </div>
                </div>

                <div class="chart-box">
                    <h3><i class="fas fa-chart-pie"></i> Top Categories</h3>
                    <div class="chart-container-inner">
                        <?php if (empty($catLabels)): ?>
                            <div style="display: flex; flex-direction: column; align-items: center; justify-content: center; height: 100%; color: var(--text-secondary); text-align: center;">
                                <i class="fas fa-chart-pie" style="font-size: 2rem; margin-bottom: 8px; opacity: 0.4;"></i>
                                <p style="margin: 0; font-size: 0.85rem;">No category sales recorded yet.</p>
                            </div>
                        <?php else: ?>
                            <canvas id="categoryChart"></canvas>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <!-- Recent Activity (Unified Feed) -->
        <?php if (in_array($Role, ['CASHIER', 'INVENTORY_STAFF', 'ADMIN'])): ?>
            <?php
            // Fetch unified activity: activity table + system_audit_logs
            try {
                $activityUserFilter = $Role === 'ADMIN' ? '' : ' AND a.Processed_By = ?';
                $auditUserFilter = $Role === 'ADMIN' ? '' : ' AND sal.User_ID = ?';
                // Resolve an activity row to its sale ONCE, and use the SAME
                // resolution for both the transaction number and the status, so
                // the pair can never come from two different transactions.
                //
                // The two sale paths link differently and used to be conflated:
                //   - walk-in (POS.php)      : Reference_ID = sales.Sale_ID
                //   - online (process_payment): Activity_Number = Transaction_Number,
                //                             Reference_ID = customer_orders.Order_ID
                // Joining Reference_ID = Sale_ID therefore compared an Order_ID
                // against Sale_ID for online orders and could attach an unrelated
                // transaction number to the row's own status. Prefer the exact
                // Transaction_Number match, fall back to Reference_ID, and never
                // join non-SALE activities (an EXCHANGE's Reference_ID points at
                // the original sale and must keep its own Activity_Number).
                $activitySql = "
                    SELECT
                        'activity' AS source,
                        a.Activity_ID AS id,
                        a.Activity_Type AS type,
                        COALESCE(s.Transaction_Number, a.Activity_Number) AS ref_number,
                        COALESCE(s.Status, a.Status) AS status,
                        a.Transaction_Date AS log_time,
                        CONCAT(u.First_Name, ' ', u.Last_Name) AS actor,
                        a.Notes AS notes,
                        a.is_Online
                    FROM activity a
                    LEFT JOIN users u ON a.Processed_By = u.User_ID
                    LEFT JOIN sales s
                        ON a.Activity_Type = 'SALE'
                       AND s.Sale_ID = COALESCE(
                              (SELECT s2.Sale_ID
                                 FROM sales s2
                                WHERE s2.Transaction_Number = a.Activity_Number
                                LIMIT 1),
                              a.Reference_ID
                          )
                    WHERE DATE(a.Transaction_Date) = CURDATE()$activityUserFilter
                    UNION ALL
                    SELECT
                        'audit' AS source,
                        sal.Log_ID AS id,
                        sal.Action AS type,
                        NULL AS ref_number,
                        NULL AS status,
                        sal.Log_Date AS log_time,
                        CONCAT(u.First_Name, ' ', u.Last_Name) AS actor,
                        sal.Description AS notes,
                        NULL AS is_Online
                    FROM system_audit_logs sal
                    LEFT JOIN users u ON sal.User_ID = u.User_ID
                    WHERE DATE(sal.Log_Date) = CURDATE()
                      AND sal.Action NOT IN ('ONLINE_ORDER_UPDATE', 'ORDER_CANCELLED', 'ORDER_STATUS_UPDATE', 'PAYMENT_VERIFIED', 'PAYMENT_REJECTED', 'DELIVERY_RETRY')
                      -- A rider assignment is already visible on the transaction's
                      -- own SALE activity row (that row now shows the sale's live
                      -- status), so listing it again duplicates the same update.
                      -- Matched with the SAME link rules as the join above, since
                      -- the two order types reference their sale differently.
                      AND NOT (
                            sal.Action = 'RIDER_ASSIGNED'
                        AND sal.Entity_ID IS NOT NULL
                        AND EXISTS (
                              SELECT 1
                              FROM activity a2
                              WHERE a2.Activity_Type = 'SALE'
                                AND DATE(a2.Transaction_Date) = CURDATE()
                                AND (
                                      a2.Activity_Number = (SELECT s3.Transaction_Number
                                                              FROM sales s3
                                                             WHERE s3.Sale_ID = sal.Entity_ID)
                                   OR (a2.is_Online <> 'Yes' AND a2.Reference_ID = sal.Entity_ID)
                                )
                          )
                      )
                      $auditUserFilter
                    ORDER BY log_time DESC
                    LIMIT 5
                ";
                $activityStmt = $conn->prepare($activitySql);
                $activityParams = $Role === 'ADMIN' ? [] : [$User_id, $User_id];
                $activityStmt->execute($activityParams);
                $recentActivities = $activityStmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (PDOException $e) {
                $recentActivities = [];
            }

            // Icon + color map per activity type
            $activityMeta = [
                'SALE' => ['icon' => 'fa-receipt', 'color' => '#2ecc71', 'label' => 'Sale'],
                'PURCHASE ORDER' => ['icon' => 'fa-truck', 'color' => '#3498db', 'label' => 'Purchase Order'],
                'EXCHANGE' => ['icon' => 'fa-arrows-rotate', 'color' => '#f39c12', 'label' => 'Exchange'],
                'RETURN' => ['icon' => 'fa-undo', 'color' => '#e74c3c', 'label' => 'Return'],
                'RETURN_SUPPLIER' => ['icon' => 'fa-truck-ramp-box', 'color' => '#e74c3c', 'label' => 'Return to Supplier'],
                'ADJUSTMENT' => ['icon' => 'fa-sliders', 'color' => '#9b59b6', 'label' => 'Adjustment'],
                'VOID' => ['icon' => 'fa-ban', 'color' => '#7f8c8d', 'label' => 'Void'],
                'LOGIN' => ['icon' => 'fa-right-to-bracket', 'color' => '#1abc9c', 'label' => 'Login'],
                'LOGIN_FAILED' => ['icon' => 'fa-user-lock', 'color' => '#e74c3c', 'label' => 'Failed Login'],
                'ACCOUNT_LOCKED' => ['icon' => 'fa-lock', 'color' => '#e74c3c', 'label' => 'Account Locked'],
                'LOGIN_BLOCKED' => ['icon' => 'fa-ban', 'color' => '#e67e22', 'label' => 'Login Blocked'],
                'LOGIN_ATTEMPTS_RESET' => ['icon' => 'fa-key', 'color' => '#3498db', 'label' => 'Attempts Reset'],
                'LOGOUT' => ['icon' => 'fa-right-from-bracket', 'color' => '#95a5a6', 'label' => 'Logout'],
                'SOD' => ['icon' => 'fa-sun', 'color' => '#f39c12', 'label' => 'Start of Day Audit'],
                'EOD' => ['icon' => 'fa-moon', 'color' => '#8e44ad', 'label' => 'End of Day Audit'],
                'ONLINE_ORDER_UPDATE' => ['icon' => 'fa-globe', 'color' => '#3498db', 'label' => 'Online Order Update'],
                'PAYMENT_VERIFIED' => ['icon' => 'fa-circle-check', 'color' => '#2ecc71', 'label' => 'Payment Verified'],
                'PAYMENT_REJECTED' => ['icon' => 'fa-circle-xmark', 'color' => '#e74c3c', 'label' => 'Payment Rejected'],
                'DELIVERY_RETRY' => ['icon' => 'fa-redo', 'color' => '#3b82f6', 'label' => 'Re-attempt Delivery'],
                'RIDER_ASSIGNED' => ['icon' => 'fa-motorcycle', 'color' => '#f59e0b', 'label' => 'Rider Assigned'],
                'ORDER_CANCELLED' => ['icon' => 'fa-ban', 'color' => '#ef4444', 'label' => 'Order Cancelled'],
                'ORDER_STATUS_UPDATE' => ['icon' => 'fa-rotate', 'color' => '#8b5cf6', 'label' => 'Status Update'],
            ];
            $defaultMeta = ['icon' => 'fa-circle-info', 'color' => '#a2a3b7', 'label' => 'System Event'];
            ?>

            <h2 class="section-title"><i class="fas fa-history"></i> Recent Activity</h2>
            <div class="activity-card" style="padding: 0; overflow: hidden;">
                <div class="activity-header"
                    style="padding: 10px 16px 8px; border-bottom: 1px solid var(--border-color); display: flex; justify-content: space-between; align-items: center;">
                    <h3
                        style="margin: 0; font-size: 0.82rem; font-weight: 700; color: var(--text-primary); display: flex; align-items: center; gap: 8px;">
                      
                    </h3>
                    <a href="reports.php?report_type=activity_logs&activity_filter=all" class="view-all" style="font-size: 0.72rem;">View Full Logs →</a>
                </div>

                <?php if (!empty($recentActivities)): ?>
                    <div style="display: flex; flex-direction: column;">
                        <?php foreach ($recentActivities as $i => $act):
                            $typeKey = strtoupper($act['type']);
                            $meta = $activityMeta[$typeKey] ?? $defaultMeta;
                            $label = $meta['label'];
                            $icon = $meta['icon'];
                            $color = $meta['color'];

                            // Format status badge
                            $statusHtml = '';
                            if (!empty($act['status'])) {
                                $sColor = match (strtolower($act['status'])) {
                                    'completed' => '#2ecc71',
                                    'pending' => '#f39c12',
                                    'cancelled', 'voided' => '#e74c3c',
                                    default => '#7f8c8d'
                                };
                                $statusHtml = '<span style="display:inline-block; padding: 1px 8px; border-radius: 10px; font-size: 0.65rem; font-weight: 700; background: ' . $sColor . '22; color: ' . $sColor . '; text-transform: uppercase; letter-spacing: 0.3px;">' . htmlspecialchars($act['status']) . '</span>';
                            }

                            // Format ref number
                            $refHtml = '';
                            if (!empty($act['ref_number'])) {
                                $refHtml = '<span style="font-weight: 700; color: var(--text-primary);">' . htmlspecialchars($act['ref_number']) . '</span> · ';
                            }

                            // Online badge
                            $onlineHtml = '';
                            if ($act['is_Online'] === 'Yes') {
                                $onlineHtml = ' <span style="font-size:0.65rem; color: #3498db; font-weight:700;">ONLINE</span>';
                            }

                            // Short note
                            $note = $act['notes'] ?? '';
                            if (stripos($note, 'Customer placed') !== false) {
                                $note = '';
                            }
                            if (strlen($note) > 90)
                                $note = substr($note, 0, 87) . '…';

                            $timeStr = date('M d, g:i A', strtotime($act['log_time']));
                            $borderBottom = ($i < count($recentActivities) - 1) ? '1px solid var(--border-color)' : 'none';
                            ?>
                            <div style="display: flex; align-items: flex-start; gap: 12px; padding: 8px 16px; border-bottom: <?php echo $borderBottom; ?>; transition: background 0.15s; cursor: pointer;"
                                onmouseover="this.style.background='rgba(255,255,255,0.03)'"
                                onmouseout="this.style.background='transparent'" onclick="window.location.href='reports.php?report_type=activity_logs&activity_filter=all'">
                                <!-- Icon bubble -->
                                <div
                                    style="flex-shrink: 0; width: 28px; height: 28px; border-radius: 50%; background: <?php echo $color; ?>22; display: flex; align-items: center; justify-content: center; margin-top: 1px;">
                                    <i class="fas <?php echo $icon; ?>"
                                        style=" color: <?php echo $color; ?>; font-size: 0.75rem;"></i>
                                </div>
                                <!-- Content -->
                                <div style="flex: 1; min-width: 0;">
                                    <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap; margin-bottom: 2px;">
                                        <span
                                            style="font-size: 0.72rem; font-weight: 700; color: <?php echo $color; ?>; text-transform: uppercase; letter-spacing: 0.4px;"><?php echo $label . $onlineHtml; ?></span>
                                        <?php echo $statusHtml; ?>
                                    </div>
                                    <div
                                        style="font-size: 0.78rem; color: var(--text-secondary); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">
                                        <?php echo $refHtml; ?>
                                        <?php if ($note): ?><span><?php echo htmlspecialchars($note); ?></span><?php endif; ?>
                                    </div>
                                </div>
                                <!-- Meta: actor + timestamp -->
                                <div style="flex-shrink: 0; text-align: right; min-width: 100px;">
                                    <div style="font-size: 0.72rem; color: var(--text-primary); font-weight: 600;">
                                        <?php echo htmlspecialchars($act['actor'] ?? '—'); ?>
                                    </div>
                                    <div style="font-size: 0.68rem; color: var(--text-muted); margin-top: 1px;">
                                        <?php echo $timeStr; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <div style="text-align: center; padding: 40px 20px; color: var(--text-secondary);">
                        <i class="fas fa-history"
                            style="font-size: 2rem; margin-bottom: 12px; display: block; opacity: 0.3;"></i>
                        <p style="margin: 0;">No recent activity found.</p>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>


    </div>

    <script src="functionality.js"></script>

    <!-- Chart.js Initialization -->
    <?php if (in_array($Role, ['ADMIN'])): ?>
        <script>
            document.addEventListener('DOMContentLoaded', function () {
                // Register the datalabels plugin
                Chart.register(ChartDataLabels);

                // Helper to get theme-aware colors for Chart.js canvas contexts
                function getChartThemeColors() {
                    const isDark = document.documentElement.getAttribute('data-theme') === 'dark';
                    const computedText = getComputedStyle(document.documentElement).getPropertyValue('--text-primary').trim();
                    const computedCard = getComputedStyle(document.documentElement).getPropertyValue('--bg-card').trim();
                    return {
                        isDark: isDark,
                        textColor: computedText || (isDark ? '#f8fafc' : '#1e293b'),
                        cardBg: computedCard || (isDark ? '#141414' : '#e0e0e0'),
                        gridColor: isDark ? 'rgba(255, 255, 255, 0.05)' : 'rgba(0, 0, 0, 0.06)',
                        tickColor: isDark ? '#a2a3b7' : '#64748b'
                    };
                }

                let initialTheme = getChartThemeColors();

                // Shared Chart.js Defaults
                Chart.defaults.font.family = "'Jakarta Sans', sans-serif";
                Chart.defaults.color = initialTheme.textColor;

                let salesChartInstance = null;
                let categoryChartInstance = null;

                // Sales Trend Chart
                const salesCanvas = document.getElementById('salesTrendChart');
                if (salesCanvas) {
                    const salesCtx = salesCanvas.getContext('2d');
                    const gradient = salesCtx.createLinearGradient(0, 0, 0, 300);
                    gradient.addColorStop(0, 'rgba(231, 76, 60, 0.4)');
                    gradient.addColorStop(1, 'rgba(231, 76, 60, 0)');

                    salesChartInstance = new Chart(salesCtx, {
                        type: 'line',
                        data: {
                            labels: <?php echo json_encode($trendDates); ?>,
                            datasets: [{
                                label: 'Sales Revenue (₱)',
                                data: <?php echo json_encode($trendSalesData); ?>,
                                borderColor: '#e74c3c',
                                backgroundColor: gradient,
                                borderWidth: 3,
                                pointBackgroundColor: '#e74c3c',
                                pointBorderColor: '#fff',
                                pointHoverBackgroundColor: '#fff',
                                pointHoverBorderColor: '#e74c3c',
                                pointRadius: 4,
                                pointHoverRadius: 6,
                                fill: true,
                                tension: 0.4,
                                cubicInterpolationMode: 'monotone'
                            }]
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            plugins: {
                                datalabels: {
                                    display: true,
                                    align: 'top',
                                    anchor: 'end',
                                    color: '#e74c3c',
                                    font: { weight: '600', size: 10 },
                                    formatter: function (value) {
                                        if (value === 0) return '';
                                        if (value >= 1000) return '₱' + (value / 1000).toFixed(1) + 'k';
                                        return '₱' + value.toLocaleString();
                                    }
                                },
                                legend: { display: false },
                                tooltip: {
                                    mode: 'index',
                                    intersect: false,
                                    backgroundColor: '#1a1a1a',
                                    titleColor: '#fff',
                                    bodyColor: '#fff',
                                    borderColor: '#e74c3c',
                                    borderWidth: 1,
                                    padding: 12,
                                    cornerRadius: 8,
                                    callbacks: {
                                        label: function (context) {
                                            return 'Revenue: ₱' + context.parsed.y.toLocaleString();
                                        }
                                    }
                                }
                            },
                            scales: {
                                y: {
                                    beginAtZero: true,
                                    grid: { color: initialTheme.gridColor, drawBorder: false },
                                    ticks: {
                                        color: initialTheme.tickColor,
                                        font: { size: 10 },
                                        callback: value => '₱' + value.toLocaleString()
                                    }
                                },
                                x: {
                                    grid: { display: false },
                                    ticks: { color: initialTheme.tickColor, font: { size: 10 } }
                                }
                            }
                        }
                    });
                }

                // Category Distribution Chart
                const catCanvas = document.getElementById('categoryChart');
                if (catCanvas) {
                    const catCtx = catCanvas.getContext('2d');
                    const catLabels = <?php echo json_encode($catLabels); ?>;
                    const catData = <?php echo json_encode($catData); ?>;
                    const gradientColors = [
                        ['#e74c3c', '#c0392b'],
                        ['#3498db', '#1d6fa5'],
                        ['#2ecc71', '#1f9c55'],
                        ['#f1c40f', '#d4ac0d'],
                        ['#9b59b6', '#7d3c98']
                    ];
                    const catBackgrounds = catData.map((_, idx) => {
                        const colors = gradientColors[idx % gradientColors.length];
                        const gradient = catCtx.createLinearGradient(0, 0, 0, 360);
                        gradient.addColorStop(0, colors[0]);
                        gradient.addColorStop(1, colors[1]);
                        return gradient;
                    });
                    categoryChartInstance = new Chart(catCtx, {
                        type: 'doughnut',
                        data: {
                            labels: catLabels,
                            datasets: [{
                                data: catData,
                                backgroundColor: catBackgrounds,
                                borderWidth: 2,
                                borderColor: initialTheme.cardBg,
                                hoverOffset: 15
                            }]
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            cutout: '65%',
                            plugins: {
                                datalabels: {
                                    color: '#fff',
                                    font: { weight: 'bold', size: 12 },
                                    formatter: value => value || ''
                                },
                                legend: {
                                    position: 'right',
                                    labels: {
                                        usePointStyle: true,
                                        pointStyle: 'circle',
                                        font: { family: "'Jakarta Sans', sans-serif", size: 11, weight: '500' },
                                        color: initialTheme.textColor,
                                        padding: 16
                                    }
                                },
                                tooltip: {
                                    backgroundColor: '#1a1a1a',
                                    titleColor: '#fff',
                                    bodyColor: '#fff',
                                    borderColor: 'rgba(255, 255, 255, 0.1)',
                                    borderWidth: 1,
                                    padding: 12,
                                    cornerRadius: 8
                                }
                            }
                        }
                    });
                }

                // Theme observer to dynamically update chart colors on theme toggle
                const chartThemeObserver = new MutationObserver(() => {
                    const theme = getChartThemeColors();
                    Chart.defaults.color = theme.textColor;

                    if (categoryChartInstance) {
                        categoryChartInstance.options.plugins.legend.labels.color = theme.textColor;
                        if (categoryChartInstance.data.datasets && categoryChartInstance.data.datasets[0]) {
                            categoryChartInstance.data.datasets[0].borderColor = theme.cardBg;
                        }
                        categoryChartInstance.update();
                    }

                    if (salesChartInstance) {
                        if (salesChartInstance.options.scales.y) {
                            salesChartInstance.options.scales.y.grid.color = theme.gridColor;
                            salesChartInstance.options.scales.y.ticks.color = theme.tickColor;
                        }
                        if (salesChartInstance.options.scales.x) {
                            salesChartInstance.options.scales.x.ticks.color = theme.tickColor;
                        }
                        salesChartInstance.update();
                    }
                });

                chartThemeObserver.observe(document.documentElement, {
                    attributes: true,
                    attributeFilter: ['data-theme']
                });
            });
        </script>
    <?php endif; ?>

    <script>
        let todaySalesInFlight = false;
        let todaySalesLast = null;

        // ═══════════════════════════════════════════════════════════════════════
        // Shared card-detail modal plumbing
        //
        // The Active Products, Total Items in Stock and Active Promo cards open
        // detail modals that copy the Today's Sales Revenue modal exactly: click
        // the card, the overlay opens and body scroll locks, the data is fetched
        // on open, and one of four mutually exclusive states (loading, error,
        // content, empty) is shown. Closing is by the Close button or by
        // clicking the backdrop. The three new modals additionally carry a Print
        // button, which the sales modal does not have.
        // ═══════════════════════════════════════════════════════════════════════

        // The single cell renderer for every dashboard detail table. The sales
        // modal's own todaySalesCell() delegates here so its output is unchanged
        // and the new tables cannot drift away from it.
        function metricCell(text, alignRight, bold) {
            const td = document.createElement('td');
            td.textContent = text;
            let css = 'padding: 10px; border-bottom: 1px solid var(--border-color); color: var(--text-primary);';
            if (alignRight) css += ' text-align: right;';
            if (bold) css += ' font-weight: 600;';
            td.setAttribute('style', css);
            return td;
        }

        // Shows exactly one of the four states for a modal whose elements are
        // named <prefix>Loading / <prefix>Error / <prefix>Content / <prefix>Empty.
        function dashboardModalShowState(prefix, state) {
            const map = {
                loading: prefix + 'Loading',
                error: prefix + 'Error',
                content: prefix + 'Content',
                empty: prefix + 'Empty'
            };
            Object.keys(map).forEach(function (key) {
                const el = document.getElementById(map[key]);
                if (el) el.style.display = (key === state) ? '' : 'none';
            });
        }

        // Shared loader: same fetch options, same success check and same error
        // surfacing as loadTodaySales().
        function loadDashboardModal(url, printBtnId, onData, showState, errorMsgId) {
            showState('loading');
            setMetricPrintEnabled(printBtnId, false);

            return fetch(url + (url.indexOf('?') === -1 ? '?' : '&') + 't=' + Date.now(), {
                cache: 'no-store',
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            })
                .then(function (r) {
                    if (!r.ok) throw new Error('Request failed (' + r.status + ')');
                    return r.json();
                })
                .then(function (data) {
                    if (!data || data.success !== true) {
                        throw new Error((data && data.error) || 'Could not load data.');
                    }
                    onData(data);
                })
                .catch(function (err) {
                    const msg = document.getElementById(errorMsgId);
                    if (msg) msg.textContent = err.message || 'Could not load data.';
                    showState('error');
                });
        }

        function metricNumber(value) {
            const n = Number(value || 0);
            return n.toLocaleString('en-PH');
        }

        // The one peso formatter for every dashboard detail list. The sales
        // modal's own todaySalesMoney() delegates here so its output is unchanged
        // and the new tables cannot drift away from it.
        function metricMoney(value) {
            const n = Number(value || 0);
            return '₱' + n.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }

        function metricPlural(count, singular, plural) {
            return count === 1 ? singular : plural;
        }

        // "10 US / Triple White" — the two lookup columns joined, skipping
        // whichever side has no value rather than printing an empty segment.
        function metricVariantLabel(row) {
            const r = row || {};
            const sizeBits = [];
            if (r.Size != null && String(r.Size).trim() !== '') sizeBits.push(String(r.Size).trim());
            if (r.Size_Unit != null && String(r.Size_Unit).trim() !== '') sizeBits.push(String(r.Size_Unit).trim());
            const size = sizeBits.join(' ');
            const color = r.Color_Name != null ? String(r.Color_Name).trim() : '';
            const combined = [size, color].filter(function (v) { return v !== ''; }).join(' / ');
            return combined !== '' ? combined : '-';
        }

        function metricFormatDateOnly(raw) {
            if (!raw) return '-';
            const d = new Date(String(raw).replace(' ', 'T'));
            if (isNaN(d.getTime())) return String(raw);
            return d.toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: '2-digit' });
        }

        // "Sep 01 – Sep 28, 2026" — the exact inclusive window a month-to-date
        // card covers. Stated on screen and on the printed sheet so "1 Month" is
        // never left to be read as a rolling 30 days.
        function metricPeriodLabel(payload) {
            if (!payload) return '';
            if (payload.period_start && payload.period_end) {
                return metricFormatDateOnly(payload.period_start) + ' – '
                    + metricFormatDateOnly(payload.period_end);
            }
            return payload.month_label || payload.month || '';
        }

        // The status a sale actually carries. A valid online sale is not required to
        // have one at all, so a dash is shown rather than inventing a value, while a
        // walk-in is only ever listed because its status is COMPLETED.
        function metricSaleStatus(raw) {
            const text = String(raw == null ? '' : raw).trim();
            if (text === '') return '--';
            return text.replace(/_/g, ' ');
        }

        // The card's number was computed when the page loaded; the endpoint behind
        // the modal is fetched when the card is clicked. If a sale is taken in
        // between, the card is simply stale — so rather than silently showing a
        // list that disagrees with the number the user just clicked, the
        // difference is stated on screen. When they agree, nothing is shown.
        function metricReconcile(prefix, cardValue, listedValue, unitWord) {
            const el = document.getElementById(prefix + 'Reconcile');
            if (!el) return;
            const card = Number(cardValue);
            const listed = Number(listedValue);
            if (!isFinite(card) || card === listed) {
                el.textContent = '';
                el.style.display = 'none';
                return;
            }
            el.style.display = '';
            el.textContent = 'Card shows ' + metricNumber(card) + ' ' + unitWord
                + ' but this list has ' + metricNumber(listed)
                + '. Reload the page to refresh the card.';
        }

        // The card values as computed server-side on page load. Only used to
        // detect that the card is stale, never to replace the endpoint's own
        // figures. The metrics are computed for every role, defaulting to 0, so
        // these are always defined.
        const METRIC_CARD_MONTH_TRANSACTIONS = <?php echo (int) $monthTransactions; ?>;
        const METRIC_CARD_MONTH_SOLD = <?php echo (int) $monthSold; ?>;
        const METRIC_CARD_PENDING_PO = <?php echo (int) $pendingPO; ?>;

        function metricPrintTimestamp(raw) {            if (!raw) return '';
            const d = new Date(String(raw).replace(' ', 'T'));
            if (isNaN(d.getTime())) return String(raw);
            return d.toLocaleString('en-PH', {
                year: 'numeric', month: 'short', day: '2-digit',
                hour: 'numeric', minute: '2-digit', hour12: true
            });
        }

        // Mirrors the promo value wording used by the promo cards further down
        // this page, so the list and the printed sheet read the same as the
        // dashboard cards do.
        function metricPromoValue(promo) {
            const type = String((promo && promo.Discount_Type) || '').toUpperCase();
            const value = Math.round(Number((promo && promo.Discount_Value) || 0));
            if (type === 'PERCENTAGE') return metricNumber(value) + '% OFF';
            if (type === 'FIXED') return '₱' + metricNumber(value) + ' OFF';
            if (type === 'B1T1') return 'Buy 1 Take 1';
            return '-';
        }

        function metricPromoDaysLeft(days) {
            const d = parseInt(days, 10);
            if (isNaN(d)) return '-';
            if (d === 0) return 'Ends Today!';
            if (d === 1) return 'Ends Tomorrow!';
            if (d < 0) return 'Expired';
            return d + ' Days Left';
        }

        // ── Print ────────────────────────────────────────────────────────────
        // A Print button is only meaningful once a list is on screen, so it stays
        // disabled through loading, error and empty states.
        function setMetricPrintEnabled(buttonId, enabled) {
            const btn = document.getElementById(buttonId);
            if (!btn) return;
            btn.disabled = !enabled;
            btn.style.opacity = enabled ? '' : '0.5';
            btn.style.cursor = enabled ? '' : 'not-allowed';
        }

        function metricEscapeHtml(value) {
            return String(value == null ? '' : value)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');
        }

        /**
         * Prints the rows currently listed in a modal as a clean, self-contained
         * document: black on white, bordered table, header row repeated on every
         * page and rows kept off page breaks.
         *
         * A hidden off-screen iframe is used rather than window.open() so the
         * popup blocker cannot suppress printing and the modal stays open behind
         * the browser's print dialog. It is positioned off-screen instead of
         * being hidden with visibility/display, because a document that is not
         * rendered prints as a blank page in some browsers.
         *
         * @param {Object} opts
         * @param {string} opts.title    Heading and document title.
         * @param {string} opts.meta     Sub-heading, normally the generated-at time.
         * @param {Array}  opts.columns  [{label, align, bold}]
         * @param {Array}  opts.rows     Array of arrays, one per line, in column order.
         * @param {string} [opts.summary] Bolded line printed under the table.
         * @param {boolean}[opts.landscape]
         * @param {string} [opts.generatedBy] Name shown as "Generated By".
         */
        const METRIC_PRINT_GENERATED_BY = <?php echo json_encode(trim($First_Name . ' ' . $Last_Name) !== '' ? trim($First_Name . ' ' . $Last_Name) : 'System'); ?>;
        function metricPrintDocument(opts) {
            const columns = opts.columns || [];
            const rows = opts.rows || [];
            const generatedBy = opts.generatedBy || METRIC_PRINT_GENERATED_BY || '';

            // "Date Generated" stamped at print time, same format as reports.
            const now = new Date();
            const monthNames = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
            let hours = now.getHours();
            const ampm = hours >= 12 ? 'PM' : 'AM';
            hours = hours % 12;
            if (hours === 0) hours = 12;
            const minutes = (now.getMinutes() < 10 ? '0' : '') + now.getMinutes();
            const generatedAt = monthNames[now.getMonth()] + ' ' + now.getDate() + ', ' + now.getFullYear()
                + ' ' + hours + ':' + minutes + ' ' + ampm;

            const head = columns.map(function (c) {
                return '<th style="text-align:' + (c.align || 'left') + ';">' + metricEscapeHtml(c.label) + '</th>';
            }).join('');

            const body = rows.map(function (row) {
                const cells = row.map(function (value, i) {
                    const col = columns[i] || {};
                    const bold = col.bold ? ' font-weight:700;' : '';
                    return '<td style="text-align:' + (col.align || 'left') + ';' + bold + '">'
                        + metricEscapeHtml(value) + '</td>';
                }).join('');
                return '<tr>' + cells + '</tr>';
            }).join('');

            const html = '<!DOCTYPE html><html><head><meta charset="utf-8">'
                + '<title>' + metricEscapeHtml(opts.title) + '</title><style>'
                + 'body{font-family:"Segoe UI",Arial,Helvetica,sans-serif;color:#111;margin:0;padding:16px;}'
                + '.print-head{display:flex;gap:12px;align-items:flex-start;margin:0 0 12px;}'
                + '.print-logo{flex:0 0 85px;}'
                + '.print-logo img{max-width:85px;max-height:45px;object-fit:contain;}'
                + '.print-head-text{flex:1;}'
                + 'h1{font-size:17px;margin:0;font-weight:800;text-transform:uppercase;}'
                + 'h2{font-size:13px;margin:2px 0 6px;color:#b0100d;font-weight:700;border-bottom:1px solid #ddd;padding-bottom:4px;}'
                + '.print-meta-grid{font-size:11px;color:#333;}'
                + '.meta{font-size:11px;color:#555;margin:0 0 12px;}'
                + 'table{width:100%;border-collapse:collapse;font-size:11px;}'
                + 'th,td{border:1px solid #999;padding:5px 6px;}'
                + 'th{background:#ececec;}'
                + 'thead{display:table-header-group;}'
                + 'tr{page-break-inside:avoid;}'
                + '.summary{margin-top:10px;font-size:12px;font-weight:700;}'
                + '@page{size:' + (opts.landscape ? 'landscape' : 'portrait') + ';margin:12mm;}'
                + '</style></head><body>'
                + '<div class="print-head"><div class="print-logo"><img src="IMAGES/header-logo.png" alt="Logo"></div>'
                + '<div class="print-head-text"><h1>Kicks on the South</h1>'
                + '<h2>' + metricEscapeHtml(opts.title) + '</h2>'
                + '<div class="print-meta-grid"><div><strong>Generated By:</strong> ' + metricEscapeHtml(generatedBy) + '</div>'
                + '<div><strong>Date Generated:</strong> ' + metricEscapeHtml(generatedAt) + '</div></div>'
                + '</div></div>'
                + (opts.meta ? '<p class="meta">' + metricEscapeHtml(opts.meta) + '</p>' : '')
                + '<table><thead><tr>' + head + '</tr></thead><tbody>' + body + '</tbody></table>'
                + (opts.summary ? '<p class="summary">' + metricEscapeHtml(opts.summary) + '</p>' : '')
                + '</body></html>';

            let frame = document.getElementById('metricPrintFrame');
            if (!frame) {
                frame = document.createElement('iframe');
                frame.id = 'metricPrintFrame';
                frame.setAttribute('aria-hidden', 'true');
                frame.setAttribute('tabindex', '-1');
                frame.style.cssText = 'position:fixed;left:-10000px;top:0;width:1px;height:1px;border:0;';
                document.body.appendChild(frame);
            }

            const doc = frame.contentWindow.document;
            doc.open();
            doc.write(html);
            doc.close();

            // Let the document lay out before the print dialog reads it.
            setTimeout(function () {
                frame.contentWindow.focus();
                frame.contentWindow.print();
            }, 150);
        }

        // Inventory Staff renamed two of the shared stock cards, so the printed
        // heading follows the same role-specific title its modal shows. For
        // ADMIN these are the original strings, so its sheets are unchanged.
        const METRIC_ACTIVE_STOCK_TITLE = <?php echo json_encode($activeStockTitle); ?>;
        const METRIC_TOTAL_STOCK_TITLE = <?php echo json_encode($totalStockTitle); ?>;

        // ═══════════════════════════════════════════════════════════════════════
        // Active Products / Active Stocks
        // ═══════════════════════════════════════════════════════════════════════
        let activeProductsInFlight = false;
        let activeProductsLast = null;

        function activeProductsShowState(state) {
            dashboardModalShowState('activeProducts', state);
        }

        function renderActiveProducts(payload) {
            const rows = Array.isArray(payload.products) ? payload.products : [];
            const tbody = document.getElementById('activeProductsTableBody');
            if (tbody) tbody.textContent = '';
            activeProductsLast = null;

            if (!rows.length) {
                setMetricPrintEnabled('activeProductsPrintBtn', false);
                activeProductsShowState('empty');
                return;
            }

            rows.forEach(function (row) {
                const tr = document.createElement('tr');
                tr.appendChild(metricCell(row.Product_Name || '-', false, false));
                tr.appendChild(metricCell(row.Brand || '-', false, false));
                tr.appendChild(metricCell(row.Category_Name || '-', false, false));
                tr.appendChild(metricCell(metricVariantLabel(row), false, false));
                tr.appendChild(metricCell(row.SKU || '-', false, false));
                tr.appendChild(metricCell(row.Barcode || '-', false, false));
                tr.appendChild(metricCell(metricNumber(row.Quantity_In_Stock), true, true));
                tbody.appendChild(tr);
            });

            // The card counts distinct in-stock variants, so the row count is the
            // card's number; the product count is extra context.
            const variantCount = rows.length;
            const productCount = Number(payload.product_count || 0);
            const countEl = document.getElementById('activeProductsCount');
            if (countEl) {
                countEl.textContent = metricNumber(variantCount) + ' in-stock '
                    + metricPlural(variantCount, 'variant', 'variants')
                    + ' across ' + metricNumber(productCount) + ' active '
                    + metricPlural(productCount, 'product', 'products');
            }
            const totalEl = document.getElementById('activeProductsTotal');
            if (totalEl) {
                const units = Number(payload.total_units || 0);
                totalEl.textContent = 'Total in stock: ' + metricNumber(units) + ' '
                    + metricPlural(units, 'unit', 'units');
            }

            activeProductsLast = payload;
            setMetricPrintEnabled('activeProductsPrintBtn', true);
            activeProductsShowState('content');
        }

        function loadActiveProducts() {
            if (activeProductsInFlight) return;
            activeProductsInFlight = true;
            loadDashboardModal('fetch_active_products.php', 'activeProductsPrintBtn',
                renderActiveProducts, activeProductsShowState, 'activeProductsErrorMsg')
                .finally(function () { activeProductsInFlight = false; });
        }

        function printActiveProducts() {
            const payload = activeProductsLast;
            if (!payload || !Array.isArray(payload.products) || !payload.products.length) return;
            metricPrintDocument({
                title: METRIC_ACTIVE_STOCK_TITLE,
                meta: 'In-stock variants of active products · Generated '
                    + metricPrintTimestamp(payload.generated_at),
                columns: [
                    { label: 'Product' },
                    { label: 'Brand' },
                    { label: 'Category' },
                    { label: 'Variant' },
                    { label: 'SKU' },
                    { label: 'Barcode' },
                    { label: 'In Stock', align: 'right', bold: true }
                ],
                rows: payload.products.map(function (row) {
                    return [
                        row.Product_Name || '-',
                        row.Brand || '-',
                        row.Category_Name || '-',
                        metricVariantLabel(row),
                        row.SKU || '-',
                        row.Barcode || '-',
                        metricNumber(row.Quantity_In_Stock)
                    ];
                }),
                summary: 'Total in stock: ' + metricNumber(payload.total_units) + ' quantities across '
                    + metricNumber(payload.products.length) + ' in-stock variants.',
                landscape: true
            });
        }

        function openActiveProductsModal() {
            const modal = document.getElementById('activeProductsModal');
            if (!modal) return;
            modal.style.display = 'block';
            document.body.style.overflow = 'hidden';
            loadActiveProducts();
        }

        function closeActiveProductsModal() {
            const modal = document.getElementById('activeProductsModal');
            if (!modal) return;
            modal.style.display = 'none';
            document.body.style.overflow = '';
        }

        // ═══════════════════════════════════════════════════════════════════════
        // Total Items in Stock
        // ═══════════════════════════════════════════════════════════════════════
        let stockItemsInFlight = false;
        let stockItemsLast = null;

        function stockItemsShowState(state) {
            dashboardModalShowState('stockItems', state);
        }

        function renderStockItems(payload) {
            const rows = Array.isArray(payload.items) ? payload.items : [];
            const tbody = document.getElementById('stockItemsTableBody');
            if (tbody) tbody.textContent = '';
            stockItemsLast = null;

            if (!rows.length) {
                setMetricPrintEnabled('stockItemsPrintBtn', false);
                stockItemsShowState('empty');
                return;
            }

            rows.forEach(function (row) {
                const tr = document.createElement('tr');
                tr.appendChild(metricCell(row.Product_Name || '-', false, false));
                tr.appendChild(metricCell(row.Brand || '-', false, false));
                tr.appendChild(metricCell(row.Category_Name || '-', false, false));
                tr.appendChild(metricCell(metricVariantLabel(row), false, false));
                tr.appendChild(metricCell(row.SKU || '-', false, false));
                tr.appendChild(metricCell(row.Barcode || '-', false, false));
                tr.appendChild(metricCell(metricNumber(row.Quantity_In_Stock), true, true));
                tbody.appendChild(tr);
            });

            const lineCount = rows.length;
            const outOfStock = Number(payload.out_of_stock_count || 0);
            const countEl = document.getElementById('stockItemsCount');
            if (countEl) {
                countEl.textContent = metricNumber(lineCount) + ' stock '
                    + metricPlural(lineCount, 'item', 'items')
                    + (outOfStock > 0
                        ? ' · ' + metricNumber(outOfStock) + ' out of stock'
                        : '');
            }
            const totalEl = document.getElementById('stockItemsTotal');
            if (totalEl) {
                const qty = Number(payload.total_qty || 0);
                totalEl.textContent = 'Total: ' + metricNumber(qty) + ' '
                    + metricPlural(qty, 'unit', 'units');
            }

            stockItemsLast = payload;
            setMetricPrintEnabled('stockItemsPrintBtn', true);
            stockItemsShowState('content');
        }

        function loadStockItems() {
            if (stockItemsInFlight) return;
            stockItemsInFlight = true;
            loadDashboardModal('fetch_stock_items.php', 'stockItemsPrintBtn',
                renderStockItems, stockItemsShowState, 'stockItemsErrorMsg')
                .finally(function () { stockItemsInFlight = false; });
        }

        function printStockItems() {
            const payload = stockItemsLast;
            if (!payload || !Array.isArray(payload.items) || !payload.items.length) return;
            metricPrintDocument({
                title: METRIC_TOTAL_STOCK_TITLE,
               
                columns: [
                    { label: 'Product' },
                    { label: 'Brand' },
                    { label: 'Category' },
                    { label: 'Variant' },
                    { label: 'SKU' },
                    { label: 'Barcode' },
                    { label: 'Qty in Stock', align: 'right', bold: true }
                ],
                rows: payload.items.map(function (row) {
                    return [
                        row.Product_Name || '-',
                        row.Brand || '-',
                        row.Category_Name || '-',
                        metricVariantLabel(row),
                        row.SKU || '-',
                        row.Barcode || '-',
                        metricNumber(row.Quantity_In_Stock)
                    ];
                }),
                summary: 'Total: ' + metricNumber(payload.total_qty) + ' quantities across '
                    + metricNumber(payload.items.length) + ' product variants ('
                    + metricNumber(payload.out_of_stock_count || 0) + ' out of stock).',
                landscape: true
            });
        }

        function openStockItemsModal() {
            const modal = document.getElementById('stockItemsModal');
            if (!modal) return;
            modal.style.display = 'block';
            document.body.style.overflow = 'hidden';
            loadStockItems();
        }

        function closeStockItemsModal() {
            const modal = document.getElementById('stockItemsModal');
            if (!modal) return;
            modal.style.display = 'none';
            document.body.style.overflow = '';
        }

        // "PENDING" / "RIDER_ASSIGNED" are storage values; the two pending states
        // are spelled out the same way the RTV page labels them.
        function metricRtvStatus(raw) {
            const v = String(raw == null ? '' : raw).trim().toUpperCase();
            if (v === 'PENDING') return 'PENDING';
            if (v === 'RIDER_ASSIGNED') return 'RIDER ASSIGNED';
            return v === '' ? '-' : v;
        }

        // ═══════════════════════════════════════════════════════════════════════
        // Total Transactions (1 Month) — Cashier
        // ═══════════════════════════════════════════════════════════════════════
        let monthTransactionsInFlight = false;
        let monthTransactionsLast = null;

        function monthTransactionsShowState(state) {
            dashboardModalShowState('monthTransactions', state);
        }

        function renderMonthTransactions(payload) {
            const rows = Array.isArray(payload.sales) ? payload.sales : [];
            const tbody = document.getElementById('monthTransactionsTableBody');
            if (tbody) tbody.textContent = '';
            monthTransactionsLast = null;

            if (!rows.length) {
                setMetricPrintEnabled('monthTransactionsPrintBtn', false);
                monthTransactionsShowState('empty');
                return;
            }

            rows.forEach(function (sale) {
                const tr = document.createElement('tr');
                tr.appendChild(metricCell(sale.Transaction_Number || '-', false, true));
                // The day the sale counts toward revenue, matching the sales table.
                tr.appendChild(metricCell(todaySalesFormatDate(sale.Revenue_Date || sale.Sale_Date), false, false));
                tr.appendChild(metricCell(todaySalesOrderType(sale.is_Online), false, false));
                // Shown so the valid-sale filter is visible per row: a walk-in is
                // only listed because its Status is COMPLETED.
                tr.appendChild(metricCell(metricSaleStatus(sale.Status), false, false));
                tr.appendChild(metricCell(sale.Payment_Method || '-', false, false));
                tr.appendChild(metricCell(metricNumber(sale.Item_Lines), true, false));
                tr.appendChild(metricCell(metricNumber(sale.Total_Quantity), true, true));
                tr.appendChild(metricCell(metricMoney(sale.Total), true, false));
                tr.appendChild(metricCell(sale.Cashier_Name || '-', false, false));
                tbody.appendChild(tr);
            });

            // The card counts completed sales in the month, so the row count is the
            // card's number; the peso total and unit count are extra context.
            const count = rows.length;
            const countEl = document.getElementById('monthTransactionsCount');
            if (countEl) {
                countEl.textContent = metricNumber(count) + ' transaction'
                    + metricPlural(count, '', 's') + ' · ' + metricPeriodLabel(payload);
            }
            const totalEl = document.getElementById('monthTransactionsTotal');
            if (totalEl) {
                const online = Number(payload.online_count || 0);
                const walkIn = Number(payload.walk_in_count || 0);
                totalEl.textContent = 'Total: ' + metricMoney(payload.total)
                    + ' · ' + metricNumber(payload.total_units)
                    + metricPlural(Number(payload.total_units || 0), ' unit', ' units')
                    + ' · ' + metricNumber(online) + ' online / '
                    + metricNumber(walkIn) + ' walk-in';
            }

            metricReconcile('monthTransactions', METRIC_CARD_MONTH_TRANSACTIONS, count, 'transactions');

            monthTransactionsLast = payload;
            setMetricPrintEnabled('monthTransactionsPrintBtn', true);
            monthTransactionsShowState('content');
        }

        function loadMonthTransactions() {
            if (monthTransactionsInFlight) return;
            monthTransactionsInFlight = true;
            loadDashboardModal('fetch_month_transactions.php', 'monthTransactionsPrintBtn',
                renderMonthTransactions, monthTransactionsShowState, 'monthTransactionsErrorMsg')
                .finally(function () { monthTransactionsInFlight = false; });
        }

        function printMonthTransactions() {
            const payload = monthTransactionsLast;
            if (!payload || !Array.isArray(payload.sales) || !payload.sales.length) return;
            metricPrintDocument({
                title: 'Total Transactions (1 Month)',
                meta: 'Valid Online and Walk-In sales, ' + metricPeriodLabel(payload)
                    + ' · Generated ' + metricPrintTimestamp(payload.generated_at),
                columns: [
                    { label: 'Transaction', bold: true },
                    { label: 'Date' },
                    { label: 'Order Type' },
                    { label: 'Status' },
                    { label: 'Payment' },
                    { label: 'Items', align: 'right' },
                    { label: 'Units', align: 'right', bold: true },
                    { label: 'Total', align: 'right', bold: true },
                    { label: 'Cashier' }
                ],
                rows: payload.sales.map(function (sale) {
                    return [
                        sale.Transaction_Number || '-',
                        todaySalesFormatDate(sale.Revenue_Date || sale.Sale_Date),
                        todaySalesOrderType(sale.is_Online),
                        metricSaleStatus(sale.Status),
                        sale.Payment_Method || '-',
                        metricNumber(sale.Item_Lines),
                        metricNumber(sale.Total_Quantity),
                        metricMoney(sale.Total),
                        sale.Cashier_Name || '-'
                    ];
                }),
                summary: metricNumber(payload.sales.length) + ' transaction'
                    + metricPlural(payload.sales.length, '', 's') + ' totalling '
                    + metricMoney(payload.total) + ' and '
                    + metricNumber(payload.total_units) + ' units'
                    + ' (' + metricNumber(Number(payload.online_count || 0)) + ' online, '
                    + metricNumber(Number(payload.walk_in_count || 0)) + ' walk-in).',
                landscape: true
            });
        }

        function openMonthTransactionsModal() {
            const modal = document.getElementById('monthTransactionsModal');
            if (!modal) return;
            modal.style.display = 'block';
            document.body.style.overflow = 'hidden';
            loadMonthTransactions();
        }

        function closeMonthTransactionsModal() {
            const modal = document.getElementById('monthTransactionsModal');
            if (!modal) return;
            modal.style.display = 'none';
            document.body.style.overflow = '';
        }

        // ═══════════════════════════════════════════════════════════════════════
        // Total Sold (1 Month) — Cashier
        // ═══════════════════════════════════════════════════════════════════════
        let monthSoldInFlight = false;
        let monthSoldLast = null;

        function monthSoldShowState(state) {
            dashboardModalShowState('monthSold', state);
        }

        function renderMonthSold(payload) {
            const rows = Array.isArray(payload.items) ? payload.items : [];
            const tbody = document.getElementById('monthSoldTableBody');
            if (tbody) tbody.textContent = '';
            monthSoldLast = null;

            if (!rows.length) {
                setMetricPrintEnabled('monthSoldPrintBtn', false);
                monthSoldShowState('empty');
                return;
            }

            rows.forEach(function (item) {
                const tr = document.createElement('tr');
                tr.appendChild(metricCell(item.Transaction_Number || '-', false, true));
                // The day the parent sale counts toward revenue, so a line can be
                // tied to the same day the monthly window counted it on.
                tr.appendChild(metricCell(todaySalesFormatDate(item.Revenue_Date || item.Sale_Date), false, false));
                tr.appendChild(metricCell(todaySalesOrderType(item.is_Online), false, false));
                tr.appendChild(metricCell(item.Product_Name || '-', false, false));
                tr.appendChild(metricCell(item.Brand || '-', false, false));
                tr.appendChild(metricCell(item.Category_Name || '-', false, false));
                tr.appendChild(metricCell(metricVariantLabel(item), false, false));
                tr.appendChild(metricCell(item.SKU || '-', false, false));
                tr.appendChild(metricCell(metricNumber(item.Quantity), true, true));
                tbody.appendChild(tr);
            });

            // The card sums Quantity over these same rows, so the listed units add
            // up to the card's number by construction.
            const units = Number(payload.total_units || 0);
            const lineCount = rows.length;
            const countEl = document.getElementById('monthSoldCount');
            if (countEl) {
                countEl.textContent = metricNumber(lineCount) + ' sold '
                    + metricPlural(lineCount, 'line', 'lines') + ' · ' + metricPeriodLabel(payload);
            }
            const totalEl = document.getElementById('monthSoldTotal');
            if (totalEl) {
                const online = Number(payload.online_units || 0);
                const walkIn = Number(payload.walk_in_units || 0);
                totalEl.textContent = 'Total sold: ' + metricNumber(units) + ' '
                    + metricPlural(units, 'unit', ' units')
                    + ' · ' + metricNumber(online) + ' online / '
                    + metricNumber(walkIn) + ' walk-in';
            }

            metricReconcile('monthSold', METRIC_CARD_MONTH_SOLD, units, 'units');

            monthSoldLast = payload;
            setMetricPrintEnabled('monthSoldPrintBtn', true);
            monthSoldShowState('content');
        }

        function loadMonthSold() {
            if (monthSoldInFlight) return;
            monthSoldInFlight = true;
            loadDashboardModal('fetch_month_sold.php', 'monthSoldPrintBtn',
                renderMonthSold, monthSoldShowState, 'monthSoldErrorMsg')
                .finally(function () { monthSoldInFlight = false; });
        }

        function printMonthSold() {
            const payload = monthSoldLast;
            if (!payload || !Array.isArray(payload.items) || !payload.items.length) return;
            metricPrintDocument({
                title: 'Total Sold (1 Month)',
                meta: 'Units sold on valid Online and Walk-In sales, ' + metricPeriodLabel(payload)
                    + ' · Generated ' + metricPrintTimestamp(payload.generated_at),
                columns: [
                    { label: 'Transaction', bold: true },
                    { label: 'Date' },
                    { label: 'Order Type' },
                    { label: 'Product' },
                    { label: 'Brand' },
                    { label: 'Category' },
                    { label: 'Variant' },
                    { label: 'SKU' },
                    { label: 'Qty Sold', align: 'right', bold: true }
                ],
                rows: payload.items.map(function (item) {
                    return [
                        item.Transaction_Number || '-',
                        todaySalesFormatDate(item.Revenue_Date || item.Sale_Date),
                        todaySalesOrderType(item.is_Online),
                        item.Product_Name || '-',
                        item.Brand || '-',
                        item.Category_Name || '-',
                        metricVariantLabel(item),
                        item.SKU || '-',
                        metricNumber(item.Quantity)
                    ];
                }),
                summary: metricNumber(payload.total_units) + ' units sold across '
                    + metricNumber(payload.items.length) + ' lines and '
                    + metricNumber(Number(payload.transaction_count || 0)) + ' transactions'
                    + ' (' + metricNumber(Number(payload.online_units || 0)) + ' units online, '
                    + metricNumber(Number(payload.walk_in_units || 0)) + ' units walk-in).',
                landscape: true
            });
        }

        function openMonthSoldModal() {
            const modal = document.getElementById('monthSoldModal');
            if (!modal) return;
            modal.style.display = 'block';
            document.body.style.overflow = 'hidden';
            loadMonthSold();
        }

        function closeMonthSoldModal() {
            const modal = document.getElementById('monthSoldModal');
            if (!modal) return;
            modal.style.display = 'none';
            document.body.style.overflow = '';
        }

        // ═══════════════════════════════════════════════════════════════════════
        // Pending RTV — Inventory Staff
        // ═══════════════════════════════════════════════════════════════════════
        let pendingRtvInFlight = false;
        let pendingRtvLast = null;

        function pendingRtvShowState(state) {
            dashboardModalShowState('pendingRtv', state);
        }

        function renderPendingRtv(payload) {
            const rows = Array.isArray(payload.rtvs) ? payload.rtvs : [];
            const tbody = document.getElementById('pendingRtvTableBody');
            if (tbody) tbody.textContent = '';
            pendingRtvLast = null;

            if (!rows.length) {
                setMetricPrintEnabled('pendingRtvPrintBtn', false);
                pendingRtvShowState('empty');
                return;
            }

            rows.forEach(function (rtv) {
                const tr = document.createElement('tr');
                tr.appendChild(metricCell('#' + (rtv.rtv_id || '-'), false, true));
                tr.appendChild(metricCell(rtv.Product_Name || '-', false, false));
                tr.appendChild(metricCell(metricVariantLabel(rtv), false, false));
                tr.appendChild(metricCell(rtv.SKU || '-', false, false));
                tr.appendChild(metricCell(rtv.Supplier_Name || '-', false, false));
                tr.appendChild(metricCell(metricNumber(rtv.Quantity), true, true));
                tr.appendChild(metricCell(metricRtvStatus(rtv.Status), false, false));
                tr.appendChild(metricCell(rtv.Rider_Name || '-', false, false));
                tr.appendChild(metricCell(metricFormatDateOnly(rtv.Created_At), false, false));
                tbody.appendChild(tr);
            });

            // The card counts rows in PENDING or RIDER_ASSIGNED, so the row count is
            // the card's number; the two-state split and units are extra context.
            const count = rows.length;
            const countEl = document.getElementById('pendingRtvCount');
            if (countEl) {
                countEl.textContent = metricNumber(count) + ' return'
                    + metricPlural(count, '', 's') + ' awaiting approval';
            }
            const totalEl = document.getElementById('pendingRtvTotal');
            if (totalEl) {
                const units = Number(payload.total_units || 0);
                totalEl.textContent = metricNumber(units) + ' ' + metricPlural(units, 'unit', 'units')
                    + ' · ' + metricNumber(payload.awaiting_dispatch_count || 0) + ' undispatched · '
                    + metricNumber(payload.rider_assigned_count || 0) + ' rider assigned';
            }

            pendingRtvLast = payload;
            setMetricPrintEnabled('pendingRtvPrintBtn', true);
            pendingRtvShowState('content');
        }

        function loadPendingRtv() {
            if (pendingRtvInFlight) return;
            pendingRtvInFlight = true;
            loadDashboardModal('fetch_pending_rtv.php', 'pendingRtvPrintBtn',
                renderPendingRtv, pendingRtvShowState, 'pendingRtvErrorMsg')
                .finally(function () { pendingRtvInFlight = false; });
        }

        function printPendingRtv() {
            const payload = pendingRtvLast;
            if (!payload || !Array.isArray(payload.rtvs) || !payload.rtvs.length) return;
            metricPrintDocument({
                title: 'Pending RTV',
                meta: 'Returns to vendor awaiting approval.'
                    ,
                columns: [
                    { label: 'RTV #', bold: true },
                    { label: 'Product' },
                    { label: 'Variant' },
                    { label: 'SKU' },
                    { label: 'Supplier' },
                    { label: 'Qty', align: 'right', bold: true },
                    { label: 'Status' },
                    { label: 'Rider' },
                    { label: 'Created' }
                ],
                rows: payload.rtvs.map(function (rtv) {
                    return [
                        '#' + (rtv.rtv_id || '-'),
                        rtv.Product_Name || '-',
                        metricVariantLabel(rtv),
                        rtv.SKU || '-',
                        rtv.Supplier_Name || '-',
                        metricNumber(rtv.Quantity),
                        metricRtvStatus(rtv.Status),
                        rtv.Rider_Name || '-',
                        metricFormatDateOnly(rtv.Created_At)
                    ];
                }),
                summary: metricNumber(payload.rtvs.length) + ' return'
                    + metricPlural(payload.rtvs.length, '', 's') + ' totalling '
                    + metricNumber(payload.total_units) + ' quantities.',
                landscape: true
            });
        }

        function openPendingRtvModal() {
            const modal = document.getElementById('pendingRtvModal');
            if (!modal) return;
            modal.style.display = 'block';
            document.body.style.overflow = 'hidden';
            loadPendingRtv();
        }

        function closePendingRtvModal() {
            const modal = document.getElementById('pendingRtvModal');
            if (!modal) return;
            modal.style.display = 'none';
            document.body.style.overflow = '';
        }

        // ═══════════════════════════════════════════════════════════════════════
        // Pending PO — Inventory Staff
        // ═══════════════════════════════════════════════════════════════════════
        let pendingPoInFlight = false;
        let pendingPoLast = null;

        function pendingPoShowState(state) {
            dashboardModalShowState('pendingPo', state);
        }

        function renderPendingPo(payload) {
            const rows = Array.isArray(payload.orders) ? payload.orders : [];
            const tbody = document.getElementById('pendingPoTableBody');
            if (tbody) tbody.textContent = '';
            pendingPoLast = null;

            if (!rows.length) {
                setMetricPrintEnabled('pendingPoPrintBtn', false);
                pendingPoShowState('empty');
                return;
            }

            rows.forEach(function (order) {
                const tr = document.createElement('tr');
                tr.appendChild(metricCell(order.PO_Number || '-', false, true));
                tr.appendChild(metricCell(order.Product_Name || '-', false, false));
                tr.appendChild(metricCell(metricVariantLabel(order), false, false));
                tr.appendChild(metricCell(order.SKU || '-', false, false));
                tr.appendChild(metricCell(order.Supplier_Name || '-', false, false));
                tr.appendChild(metricCell(metricNumber(order.Quantity_Ordered), true, true));
                tr.appendChild(metricCell(metricMoney(order.Cost_Price), true, false));
                tr.appendChild(metricCell(metricMoney(order.Total_Cost), true, true));
                tr.appendChild(metricCell(metricFormatDateOnly(order.Expected_Date), false, false));
                tbody.appendChild(tr);
            });

            // The card counts PENDING purchase order lines, so the row count is the
            // card's number; the cost and unit totals are extra context.
            const lineCount = rows.length;
            const countEl = document.getElementById('pendingPoCount');
            if (countEl) {
                countEl.textContent = metricNumber(lineCount) + ' pending PO '
                    + metricPlural(lineCount, 'line', 'lines');
            }
            const totalEl = document.getElementById('pendingPoTotal');
            if (totalEl) {
                const units = Number(payload.total_units || 0);
                totalEl.textContent = 'Total cost: ' + metricMoney(payload.total_cost)
                    + ' · ' + metricNumber(units) + ' ' + metricPlural(units, 'unit', 'units');
            }

            metricReconcile('pendingPo', METRIC_CARD_PENDING_PO, lineCount, 'pending PO lines');

            pendingPoLast = payload;
            setMetricPrintEnabled('pendingPoPrintBtn', true);
            pendingPoShowState('content');
        }

        function loadPendingPo() {
            if (pendingPoInFlight) return;
            pendingPoInFlight = true;
            loadDashboardModal('fetch_pending_po.php', 'pendingPoPrintBtn',
                renderPendingPo, pendingPoShowState, 'pendingPoErrorMsg')
                .finally(function () { pendingPoInFlight = false; });
        }

        function printPendingPo() {
            const payload = pendingPoLast;
            if (!payload || !Array.isArray(payload.orders) || !payload.orders.length) return;
            metricPrintDocument({
                title: 'Pending PO',
              
                columns: [
                    { label: 'PO #', bold: true },
                    { label: 'Product' },
                    { label: 'Variant' },
                    { label: 'SKU' },
                    { label: 'Supplier' },
                    { label: 'Ordered', align: 'right', bold: true },
                    { label: 'Cost', align: 'right' },
                    { label: 'Total', align: 'right', bold: true },
                    { label: 'Expected' }
                ],
                rows: payload.orders.map(function (order) {
                    return [
                        order.PO_Number || '-',
                        order.Product_Name || '-',
                        metricVariantLabel(order),
                        order.SKU || '-',
                        order.Supplier_Name || '-',
                        metricNumber(order.Quantity_Ordered),
                        metricMoney(order.Cost_Price),
                        metricMoney(order.Total_Cost),
                        metricFormatDateOnly(order.Expected_Date)
                    ];
                }),
                summary: metricNumber(payload.orders.length) + ' pending PO '
                    + metricPlural(payload.orders.length, 'line', 'lines') + ' totalling '
                    + metricMoney(payload.total_cost) + '.',
                landscape: true
            });
        }

        function openPendingPoModal() {
            const modal = document.getElementById('pendingPoModal');
            if (!modal) return;
            modal.style.display = 'block';
            document.body.style.overflow = 'hidden';
            loadPendingPo();
        }

        function closePendingPoModal() {
            const modal = document.getElementById('pendingPoModal');
            if (!modal) return;
            modal.style.display = 'none';
            document.body.style.overflow = '';
        }

        // ═══════════════════════════════════════════════════════════════════════
        // Active Promo
        // ═══════════════════════════════════════════════════════════════════════
        let activePromosInFlight = false;
        let activePromosLast = null;

        function activePromosShowState(state) {
            dashboardModalShowState('activePromos', state);
        }

        function renderActivePromos(payload) {
            const rows = Array.isArray(payload.promos) ? payload.promos : [];
            const tbody = document.getElementById('activePromosTableBody');
            if (tbody) tbody.textContent = '';
            activePromosLast = null;

            if (!rows.length) {
                setMetricPrintEnabled('activePromosPrintBtn', false);
                activePromosShowState('empty');
                return;
            }

            rows.forEach(function (promo) {
                const tr = document.createElement('tr');
                tr.appendChild(metricCell(promo.Promo_Name || '-', false, true));
                tr.appendChild(metricCell(metricPromoValue(promo), false, false));
                const products = Number(promo.Product_Count || 0);
                tr.appendChild(metricCell(metricNumber(products), true, false));
                tr.appendChild(metricCell(metricFormatDateOnly(promo.Start_Date), false, false));
                tr.appendChild(metricCell(metricFormatDateOnly(promo.End_Date), false, false));
                tr.appendChild(metricCell(metricPromoDaysLeft(promo.Days_Left), false, false));
                tbody.appendChild(tr);
            });

            const promoCount = rows.length;
            const countEl = document.getElementById('activePromosCount');
            if (countEl) {
                countEl.textContent = metricNumber(promoCount) + ' active '
                    + metricPlural(promoCount, 'promotion', 'promotions');
            }
            const totalEl = document.getElementById('activePromosTotal');
            if (totalEl) {
                totalEl.textContent = payload.soonest_end_date
                    ? 'Ends soonest: ' + metricFormatDateOnly(payload.soonest_end_date)
                    : '';
            }

            activePromosLast = payload;
            setMetricPrintEnabled('activePromosPrintBtn', true);
            activePromosShowState('content');
        }

        function loadActivePromos() {
            if (activePromosInFlight) return;
            activePromosInFlight = true;
            loadDashboardModal('fetch_active_promos.php', 'activePromosPrintBtn',
                renderActivePromos, activePromosShowState, 'activePromosErrorMsg')
                .finally(function () { activePromosInFlight = false; });
        }

        function printActivePromos() {
            const payload = activePromosLast;
            if (!payload || !Array.isArray(payload.promos) || !payload.promos.length) return;
            metricPrintDocument({
                title: 'Active Promotions',
                meta: 'Promotions switched on and within their date range · Generated '
                    + metricPrintTimestamp(payload.generated_at),
                columns: [
                    { label: 'Promotion' },
                    { label: 'Discount' },
                    { label: 'Products', align: 'right' },
                    { label: 'Start' },
                    { label: 'End' },
                    { label: 'Time Left' }
                ],
                rows: payload.promos.map(function (promo) {
                    return [
                        promo.Promo_Name || '-',
                        metricPromoValue(promo),
                        metricNumber(promo.Product_Count || 0),
                        metricFormatDateOnly(promo.Start_Date),
                        metricFormatDateOnly(promo.End_Date),
                        metricPromoDaysLeft(promo.Days_Left)
                    ];
                }),
                summary: metricNumber(payload.promos.length) + ' active '
                    + metricPlural(payload.promos.length, 'promotion', 'promotions') + '.',
                landscape: false
            });
        }

        function openActivePromosModal() {
            const modal = document.getElementById('activePromosModal');
            if (!modal) return;
            modal.style.display = 'block';
            document.body.style.overflow = 'hidden';
            loadActivePromos();
        }

        function closeActivePromosModal() {
            const modal = document.getElementById('activePromosModal');
            if (!modal) return;
            modal.style.display = 'none';
            document.body.style.overflow = '';
        }

        function todaySalesMoney(value) {
            return metricMoney(value);
        }

        function todaySalesFormatDate(raw) {
            if (!raw) return '';
            const d = new Date(String(raw).replace(' ', 'T'));
            if (isNaN(d.getTime())) return raw;
            return d.toLocaleString('en-PH', {
                month: 'short', day: '2-digit',
                hour: 'numeric', minute: '2-digit', hour12: true
            });
        }

        function todaySalesOrderType(isOnline) {
            const v = String(isOnline == null ? '' : isOnline).trim().toUpperCase();
            return v === 'YES' ? 'ONLINE' : 'WALK-IN';
        }

        function todaySalesCell(text, alignRight, bold) {
            return metricCell(text, alignRight, bold);
        }

        function todaySalesShowState(state) {
            dashboardModalShowState('todaySales', state);
        }

        function renderTodaySales(payload) {
            const rows = Array.isArray(payload.sales) ? payload.sales : [];
            const tbody = document.getElementById('todaySalesTableBody');
            if (tbody) tbody.textContent = '';
            todaySalesLast = null;

            if (!rows.length) {
                setMetricPrintEnabled('todaySalesPrintBtn', false);
                todaySalesShowState('empty');
                return;
            }

            rows.forEach(function (sale) {
                const tr = document.createElement('tr');
                tr.appendChild(todaySalesCell(sale.Transaction_Number || '-', false, true));
                tr.appendChild(todaySalesCell(todaySalesMoney(sale.Total), true, false));
                tr.appendChild(todaySalesCell(sale.Payment_Method || '-', false, false));
                tr.appendChild(todaySalesCell(todaySalesOrderType(sale.is_Online), false, false));
                // Show the day the sale counts toward revenue (Payment_Verified_At
                // for online orders, Sale_Date for in-store sales), not the date an
                // online order happened to be placed.
                tr.appendChild(todaySalesCell(todaySalesFormatDate(sale.Revenue_Date || sale.Sale_Date), false, false));
                tr.appendChild(todaySalesCell(sale.Cashier_Name || '-', false, false));
                tbody.appendChild(tr);
            });

            const countEl = document.getElementById('todaySalesCount');
            if (countEl) {
                countEl.textContent = rows.length + (rows.length === 1 ? ' transaction' : ' transactions');
            }
            const totalEl = document.getElementById('todaySalesTotal');
            if (totalEl) {
                totalEl.textContent = 'Total: ' + todaySalesMoney(payload.total);
            }

            todaySalesLast = payload;
            setMetricPrintEnabled('todaySalesPrintBtn', true);
            todaySalesShowState('content');
        }

        function loadTodaySales() {
            if (todaySalesInFlight) return;
            todaySalesInFlight = true;
            todaySalesShowState('loading');
            setMetricPrintEnabled('todaySalesPrintBtn', false);

            fetch('fetch_today_sales.php?t=' + Date.now(), {
                cache: 'no-store',
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            })
                .then(function (r) {
                    if (!r.ok) throw new Error('Request failed (' + r.status + ')');
                    return r.json();
                })
                .then(function (data) {
                    if (!data || data.success !== true) {
                        throw new Error((data && data.error) || 'Could not load sales data.');
                    }
                    renderTodaySales(data);
                })
                .catch(function (err) {
                    const msg = document.getElementById('todaySalesErrorMsg');
                    if (msg) msg.textContent = err.message || 'Could not load sales data.';
                    todaySalesShowState('error');
                })
                .finally(function () {
                    todaySalesInFlight = false;
                });
        }

        // Prints exactly the rows the modal is showing, through the shared
        // metricPrintDocument() used by every other card detail sheet.
        function printTodaySales() {
            const payload = todaySalesLast;
            if (!payload || !Array.isArray(payload.sales) || !payload.sales.length) return;
            metricPrintDocument({
                title: "Today's Completed Sales",
                meta: 'Completed sales for today · Generated '
                    + metricPrintTimestamp(payload.generated_at),
                columns: [
                    { label: 'Transaction', bold: true },
                    { label: 'Total', align: 'right', bold: true },
                    { label: 'Payment' },
                    { label: 'Order Type' },
                    { label: 'Date' },
                    { label: 'Cashier' }
                ],
                rows: payload.sales.map(function (sale) {
                    return [
                        sale.Transaction_Number || '-',
                        todaySalesMoney(sale.Total),
                        sale.Payment_Method || '-',
                        todaySalesOrderType(sale.is_Online),
                        // The day the sale counts toward revenue, matching the table.
                        todaySalesFormatDate(sale.Revenue_Date || sale.Sale_Date),
                        sale.Cashier_Name || '-'
                    ];
                }),
                summary: metricNumber(payload.sales.length) + ' transaction'
                    + metricPlural(payload.sales.length, '', 's') + ' totalling '
                    + todaySalesMoney(payload.total) + '.',
                landscape: false
            });
        }

        function openTodaySalesModal() {
            const modal = document.getElementById('todaySalesModal');
            if (!modal) return;
            modal.style.display = 'block';
            document.body.style.overflow = 'hidden';
            loadTodaySales();
        }

        function closeTodaySalesModal() {
            const modal = document.getElementById('todaySalesModal');
            if (!modal) return;
            modal.style.display = 'none';
            document.body.style.overflow = '';
        }
    </script>

</body>

</html>