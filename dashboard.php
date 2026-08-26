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

try {
    // ========== KEY BUSINESS METRICS ==========
    // Pending Purchase Orders
    $pendingPO = $conn->query("
        SELECT COUNT(*) 
        FROM purchase_orders 
        WHERE Status = 'PENDING'
    ")->fetchColumn() ?? 0;

    $pendingPOCost = $conn->query("
        SELECT COALESCE(SUM(Total_Cost), 0)
        FROM purchase_orders 
        WHERE Status = 'PENDING'
    ")->fetchColumn() ?? 0;

    $totalProducts = $conn->query("
        SELECT COUNT(DISTINCT i.Variant_ID)
        FROM inventory i
        INNER JOIN product_variants pv ON i.Variant_ID = pv.Variant_ID
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        WHERE i.Quantity_In_Stock > 0 AND p.Status = 'ACTIVE'
    ")->fetchColumn() ?? 0;

    // Inventory Metrics
    $inventoryCost = $conn->query("
        SELECT COALESCE(SUM(i.Quantity_In_Stock * p.Cost_Price), 0)
        FROM inventory i
        INNER JOIN product_variants pv ON i.Variant_ID = pv.Variant_ID
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        WHERE p.Status = 'ACTIVE'
    ")->fetchColumn() ?? 0;

    $totalStockQty = $conn->query("
        SELECT COALESCE(SUM(i.Quantity_In_Stock), 0)
        FROM inventory i
        INNER JOIN product_variants pv ON i.Variant_ID = pv.Variant_ID
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        WHERE p.Status = 'ACTIVE'
    ")->fetchColumn() ?? 0;

    $lowStock = $conn->query("
        SELECT COUNT(*) 
        FROM inventory i
        INNER JOIN product_variants pv ON i.Variant_ID = pv.Variant_ID
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        WHERE i.Quantity_In_Stock <= 2 
        AND i.Quantity_In_Stock > 0 
        AND p.Status = 'ACTIVE'
        AND IFNULL(pv.Barcode, '') != '' 
        AND TRIM(pv.Barcode) != ''
    ")->fetchColumn() ?? 0;

    // Sales Metrics
    $todaySales = $conn->query("
        SELECT 
            (SELECT COALESCE(SUM(Total), 0) FROM sales WHERE DATE(Sale_Date) = CURDATE() AND Status NOT IN ('VOIDED', 'Cancelled', 'CANCELLED', 'Payment Verification', 'Re-upload Proof of Payment'))
            + 
            (SELECT COALESCE(SUM(Exchange_Difference), 0) FROM activity WHERE Activity_Type = 'EXCHANGE' AND DATE(Transaction_Date) = CURDATE() AND Status = 'COMPLETED')
    ")->fetchColumn() ?? 0;

    $todayCompletedSales = $conn->query(
        "SELECT s.Transaction_Number, s.Subtotal, s.Total, s.Payment_Method, s.Sale_Date, s.Status, 
               CONCAT(u.First_Name, ' ', u.Last_Name) as Cashier_Name 
        FROM sales s 
        LEFT JOIN users u ON s.User_ID = u.User_ID 
        WHERE DATE(s.Sale_Date) = CURDATE() AND s.Status = 'COMPLETED' 
        ORDER BY s.Sale_Date DESC"
    )->fetchAll(PDO::FETCH_ASSOC);
    // Alerts
    $codOrdersCount = $conn->query("
        SELECT COUNT(*) FROM sales WHERE Payment_Method = 'COD' AND Status = 'PENDING'
    ")->fetchColumn() ?? 0;

    // Active Promotions for Dashboard
    $activePromos = $conn->query("
        SELECT p.*, DATEDIFF(p.End_Date, CURDATE()) as Days_Left, COUNT(pp.Product_ID) as Product_Count
        FROM promotions p
        LEFT JOIN promotion_products pp ON p.Promo_ID = pp.Promo_ID
        WHERE p.Is_Active = 1 AND CURDATE() BETWEEN p.Start_Date AND p.End_Date
        GROUP BY p.Promo_ID
        ORDER BY p.End_Date ASC
    ")->fetchAll(PDO::FETCH_ASSOC);

    // --- CHART DATA GENERATION ---
    // 1. Sales over last 12 months
    $trendDates = [];
    $trendSalesData = [];

    for ($i = 11; $i >= 0; $i--) {
        $monthStr = date('Y-m', mktime(0, 0, 0, date('m') - $i, 1, date('Y')));
        $monthLabel = date('M Y', mktime(0, 0, 0, date('m') - $i, 1, date('Y')));
        $trendDates[] = $monthLabel;

        $salesAmt = $conn->query("
            SELECT 
                (SELECT COALESCE(SUM(Total), 0) FROM sales WHERE DATE_FORMAT(Sale_Date, '%Y-%m') = '$monthStr' AND Status NOT IN ('VOIDED', 'Cancelled', 'CANCELLED', 'Payment Verification', 'Re-upload Proof of Payment'))
                +
                (SELECT COALESCE(SUM(Exchange_Difference), 0) FROM activity WHERE Activity_Type = 'EXCHANGE' AND DATE_FORMAT(Transaction_Date, '%Y-%m') = '$monthStr' AND Status = 'COMPLETED')
        ")->fetchColumn() ?? 0;

        $trendSalesData[] = (float) $salesAmt;
    }

    // 2. Top Selling Categories
    $topCategories = $conn->query("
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
    ")->fetchAll(PDO::FETCH_ASSOC);

    $catLabels = [];
    $catData = [];
    foreach ($topCategories as $row) {
        $catLabels[] = $row['Category_Name'];
        $catData[] = (int) $row['total_sold'];
    }

    $topBrand = $topBrandRow['Brand'] ?? 'N/A';
    $topBrandQty = $topBrandRow['total_sold'] ?? 0;
    // (Removed at user's request)

} catch (PDOException $e) {
    $inventoryCost = $totalStockQty = 0;
    $lowStock = $todaySales = 0;
    $pendingPO = $codOrdersCount = $pendingPOCost = $totalProducts = 0;
    $trendDates = [];
    $trendSalesData = [];
    $catLabels = [];
    $catData = [];
    $activePromos = [];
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
        }


        .promo-dashboard-card.percentage:hover {
            border-color: var(--accent-primary);
        }

        .promo-dashboard-card.fixed:hover {
            border-color: var(--status-warning);
        }

        .promo-dashboard-card.b1t1:hover {
            border-color: var(--status-success);
        }

        .promo-card-bg-icon {
            position: absolute;
            right: -15px;
            bottom: -15px;
            font-size: 60px;
            pointer-events: none;
            transform: rotate(-15deg);
            transition: transform 0.3s ease;
        }

        .promo-dashboard-card:hover .promo-card-bg-icon {
            transform: rotate(-10deg) scale(1.05);
        }

        .promo-dashboard-card.percentage .promo-card-bg-icon {
            color: var(--accent-primary);
            opacity: 0.05;
        }

        .promo-dashboard-card.fixed .promo-card-bg-icon {
            color: var(--status-warning);
            opacity: 0.05;
        }

        .promo-dashboard-card.b1t1 .promo-card-bg-icon {
            color: var(--status-success);
            opacity: 0.05;
        }

        .promo-card-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            width: 100%;
        }

        .promo-badge {
            padding: 2px 8px;
            border-radius: 12px;
            font-size: 0.68rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .promo-dashboard-card.percentage .promo-badge {
            background: rgba(193, 27, 23, 0.1);
            color: var(--accent-primary);
        }

        .promo-dashboard-card.fixed .promo-badge {
            background: rgba(245, 158, 11, 0.1);
            color: var(--status-warning);
        }

        .promo-dashboard-card.b1t1 .promo-badge {
            background: rgba(16, 185, 129, 0.1);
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
            <h1 class="page-title">Dashboard Summary</h1>
            <div class="header-right" style="display: flex; align-items: center; gap: 15px;">
                <span class="user-name"><?php echo htmlspecialchars($First_Name . ' ' . $Last_Name); ?></span>
                <span class="role-badge <?php echo strtolower($Role); ?>"><?php echo $Role; ?></span>
                <?php include 'includes/notif_bell.php'; ?>
            </div>
        </div>

        <!-- Dashboard Main Content -->

        <h2 class="section-title"><i class="fas fa-chart-pie"></i> Business Overview</h2>
        <!-- Summary Cards Row -->
        <?php
        $isSalesClickable = in_array($Role, ['CASHIER', 'ADMIN']);
        $isInvClickable   = in_array($Role, ['INVENTORY_STAFF', 'ADMIN']);
        ?>
        <div class="dashboard-summary-grid">
            <!-- Sales Revenue Today -->
            <?php if (in_array($Role, ['CASHIER', 'ADMIN', 'INVENTORY_STAFF'])): ?>
                <div class="metric-card light <?php echo $isSalesClickable ? 'clickable-card' : ''; ?>" 
                    <?php if ($isSalesClickable): ?>onclick="openTodaySalesModal()"<?php else: ?>style="cursor: default;"<?php endif; ?>>
                    <div class="metric-header">
                        <div class="metric-label">Today's Sales Revenue</div>
                        <i class="fas fa-cash-register metric-icon" style="color: var(--status-success);"></i>
                    </div>
                    <div class="metric-value">₱<?php echo number_format($todaySales, 2); ?></div>
                    <div class="metric-subtext">Total successfully completed sales today</div>
                </div>
            <?php endif; ?>

            <!-- Inventory Cost -->
            <?php if (in_array($Role, ['ADMIN'])): ?>
                <div class="metric-card cost clickable-card"
                    onclick="location.href='reports.php?report_type=inventory_valuation'">
                    <div class="metric-header">
                        <div class="metric-label">Total Inventory Cost</div>
                        <i class="fas fa-coins metric-icon" style="color: var(--status-warning);"></i>
                    </div>
                    <div class="metric-value">₱<?php echo number_format($inventoryCost, 2); ?></div>
                    <div class="metric-subtext">Capital invested in current stock</div>
                </div>
            <?php endif; ?>

            <!-- Total Active Products -->
            <?php if (in_array($Role, ['INVENTORY_STAFF', 'ADMIN', 'CASHIER'])): ?>
                <div class="metric-card inventory <?php echo $isInvClickable ? 'clickable-card' : ''; ?>" 
                    <?php if ($isInvClickable): ?>onclick="location.href='inventory.php'"<?php else: ?>style="cursor: default;"<?php endif; ?>>
                    <div class="metric-header">
                        <div class="metric-label">Active Products</div>
                        <i class="fas fa-box metric-icon" style="color: #8e44ad;"></i>
                    </div>
                    <div class="metric-value"><?php echo $totalProducts; ?></div>
                    <div class="metric-subtext">Product variants with stock available</div>
                </div>
            <?php endif; ?>

            <!-- Total Stock Qty -->
            <div class="metric-card light warning <?php echo $isInvClickable ? 'clickable-card' : ''; ?>" 
                <?php if ($isInvClickable): ?>onclick="location.href='inventory.php'"<?php else: ?>style="cursor: default;"<?php endif; ?>>
                <div class="metric-header">
                    <div class="metric-label">Total Items in Stock</div>
                    <i class="fas fa-boxes metric-icon" style="color: #d35400;"></i>
                </div>
                <div class="metric-value"><?php echo number_format($totalStockQty); ?></div>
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

            <div class="metric-card <?php echo $isInvClickable ? 'clickable-card' : ''; ?>" 
                style="<?php if (!$isInvClickable): ?>cursor: default;<?php endif; ?>"
                <?php if ($Role === 'ADMIN'): ?>
                    onclick="location.href='inventory.php?filter=promos'"
                <?php elseif ($isInvClickable): ?>
                    onclick="const el = document.getElementById('active-promotions-section'); if(el) el.scrollIntoView({behavior: 'smooth'});"
                <?php endif; ?>>
                <div class="metric-header">
                    <div class="metric-label">Active Promo</div>
                    <i class="fas fa-tags metric-icon" style="color: var(--accent-primary);"></i>
                </div>
                <div class="metric-value"><?php echo count($activePromos); ?></div>
                <div class="metric-subtext">Currently running campaigns</div>
            </div>
        </div>

        <div id="todaySalesModal" class="modal" onclick="if (event.target === this) closeTodaySalesModal()">
            <div class="modal-content">
                <div class="modal-header"
                    style="display:flex; justify-content:space-between; align-items:center; gap:16px;">
                    <div>
                        <h2>Today's Completed Sales</h2>
                        <p style="margin: 8px 0 0; color: var(--text-secondary); font-size: 0.95rem;">A breakdown of all
                            completed sales for today.</p>
                    </div>
                    <button type="button" class="btn btn-secondary" onclick="closeTodaySalesModal()">Close</button>
                </div>
                <div class="modal-body" style="padding-top: 12px;">
                    <?php if (!empty($todayCompletedSales)): ?>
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
                                            Date</th>
                                        <th
                                            style="text-align:left; padding: 12px 10px; border-bottom: 1px solid var(--border-color); color: var(--text-secondary);">
                                            Cashier</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($todayCompletedSales as $sale): ?>
                                        <tr>
                                            <td
                                                style="padding: 10px; border-bottom: 1px solid var(--border-color); color: var(--text-primary); font-weight:600;">
                                                <?php echo htmlspecialchars($sale['Transaction_Number']); ?>
                                            </td>
                                            <td
                                                style="padding: 10px; border-bottom: 1px solid var(--border-color); color: var(--text-primary); text-align:right;">
                                                ₱<?php echo number_format($sale['Total'], 2); ?></td>
                                            <td
                                                style="padding: 10px; border-bottom: 1px solid var(--border-color); color: var(--text-primary);">
                                                <?php echo htmlspecialchars($sale['Payment_Method']); ?>
                                            </td>
                                            <td
                                                style="padding: 10px; border-bottom: 1px solid var(--border-color); color: var(--text-primary);">
                                                <?php echo date('M d, g:i A', strtotime($sale['Sale_Date'])); ?>
                                            </td>
                                            <td
                                                style="padding: 10px; border-bottom: 1px solid var(--border-color); color: var(--text-primary);">
                                                <?php echo htmlspecialchars($sale['Cashier_Name']); ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <div style="text-align:center; padding: 40px 20px; color: var(--text-secondary);">
                            <i class="fas fa-receipt"
                                style="font-size: 2rem; margin-bottom: 16px; display:inline-block;"></i>
                            <p style="margin: 0;">No completed sales recorded for today.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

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
                        <canvas id="categoryChart"></canvas>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <!-- Active Promotions Section -->
        <div id="active-promotions-section" class="promotions-section">
            <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 15px;">
                <h2 class="section-title" style="margin: 0;"><i class="fas fa-tags"></i> Active Promo</h2>
                <?php if ($Role === 'ADMIN'): ?>
                    <a href="inventory.php?filter=promos" class="btn btn-sm btn-primary" style="display: inline-flex; align-items: center; gap: 6px;">
                        <i class="fas fa-plus"></i> Create Promotion
                    </a>
                <?php endif; ?>
            </div>
            <?php if (!empty($activePromos)): ?>
                <div class="promo-grid">
                    <?php foreach ($activePromos as $promo):
                        $type = strtolower($promo['Discount_Type']);
                        $cardClass = 'promo-dashboard-card ' . $type;
                        $bgIcon = 'fa-tag';
                        $valDisplay = '';

                        if ($promo['Discount_Type'] === 'PERCENTAGE') {
                            $bgIcon = 'fa-percent';
                            $valDisplay = number_format($promo['Discount_Value'], 0) . '% OFF';
                        } elseif ($promo['Discount_Type'] === 'FIXED') {
                            $bgIcon = 'fa-sack-dollar';
                            $valDisplay = '₱' . number_format($promo['Discount_Value'], 0) . ' OFF';
                        } elseif ($promo['Discount_Type'] === 'B1T1') {
                            $bgIcon = 'fa-gift';
                            $valDisplay = 'Buy 1 Take 1';
                        }

                        $daysLeft = $promo['Days_Left'];
                        $daysText = '';
                        if ($daysLeft == 0) {
                            $daysText = 'Ends Today!';
                        } elseif ($daysLeft == 1) {
                            $daysText = 'Ends Tomorrow!';
                        } elseif ($daysLeft < 0) {
                            $daysText = 'Expired';
                        } else {
                            $daysText = $daysLeft . ' Days Left';
                        }
                        ?>
                        <div class="<?php echo $cardClass; ?>" <?php if ($Role === 'ADMIN'): ?>onclick="location.href='inventory.php?filter=promos'" style="cursor: pointer;"<?php endif; ?>>
                            <i class="fas <?php echo $bgIcon; ?> promo-card-bg-icon"></i>
                            <div class="promo-card-header">
                                <span class="promo-badge"><?php echo htmlspecialchars($promo['Discount_Type']); ?></span>
                                <span class="promo-days-badge"><i class="far fa-clock"></i> <?php echo $daysText; ?></span>
                            </div>
                            <div>
                                <h3 class="promo-title"><?php echo htmlspecialchars($promo['Promo_Name']); ?></h3>
                                <div class="promo-value-display"><?php echo $valDisplay; ?></div>
                            </div>
                            <div class="promo-footer">
                                <span><i class="fas fa-box"></i> <?php echo $promo['Product_Count']; ?> target items</span>
                                <span
                                    style="font-size: 0.75rem; opacity: 0.8;"><?php echo date('M d', strtotime($promo['Start_Date'])) . ' - ' . date('M d, Y', strtotime($promo['End_Date'])); ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <div class="chart-box" style="text-align: center; padding: 40px 20px;">
                    <i class="fas fa-tags"
                        style="font-size: 3rem; color: var(--border-color); margin-bottom: 15px; opacity: 0.5;"></i>
                    <p style="color: var(--text-secondary); margin: 0;">No active promo running at the moment.</p>
                    <?php if ($Role == 'ADMIN'): ?>
                        <a href="inventory.php?filter=promos" class="btn btn-sm btn-primary"
                            style="margin-top: 15px; display: inline-block;">
                            <i class="fas fa-plus"></i> Create Promotion
                        </a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- Recent Activity (Unified Feed) -->
        <?php if (in_array($Role, ['CASHIER', 'INVENTORY_STAFF', 'ADMIN'])): ?>
            <?php
            // Fetch unified activity: activity table + system_audit_logs
            try {
                $activityUserFilter = $Role === 'ADMIN' ? '' : ' AND a.Processed_By = ?';
                $auditUserFilter = $Role === 'ADMIN' ? '' : ' AND sal.User_ID = ?';
                $activitySql = "
                    SELECT
                        'activity' AS source,
                        a.Activity_ID AS id,
                        a.Activity_Type AS type,
                        COALESCE(s.Transaction_Number, a.Activity_Number) AS ref_number,
                        a.Status AS status,
                        a.Transaction_Date AS log_time,
                        CONCAT(u.First_Name, ' ', u.Last_Name) AS actor,
                        a.Notes AS notes,
                        a.is_Online
                    FROM activity a
                    LEFT JOIN users u ON a.Processed_By = u.User_ID
                    LEFT JOIN sales s ON a.Reference_ID = s.Sale_ID AND a.Activity_Type = 'SALE'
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
                    WHERE DATE(sal.Log_Date) = CURDATE()$auditUserFilter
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
                        <i class="fas fa-bolt" style="color: var(--accent-primary);"></i> Live Activity Feed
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

                // Shared Chart.js Defaults
                Chart.defaults.font.family = "'Inter', 'Segoe UI', Roboto, Helvetica, Arial, sans-serif";
                Chart.defaults.color = '#7f8c8d';

                // Sales Trend Chart
                const salesCtx = document.getElementById('salesTrendChart').getContext('2d');
                if (salesCtx) {
                    const gradient = salesCtx.createLinearGradient(0, 0, 0, 300);
                    gradient.addColorStop(0, 'rgba(231, 76, 60, 0.4)');
                    gradient.addColorStop(1, 'rgba(231, 76, 60, 0)');

                    new Chart(salesCtx, {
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
                                    grid: { color: 'rgba(255, 255, 255, 0.05)', drawBorder: false },
                                    ticks: {
                                        color: '#a2a3b7',
                                        font: { size: 10 },
                                        callback: value => '₱' + value.toLocaleString()
                                    }
                                },
                                x: {
                                    grid: { display: false },
                                    ticks: { color: '#a2a3b7', font: { size: 10 } }
                                }
                            }
                        }
                    });
                }

                // Category Distribution Chart
                const catCtx = document.getElementById('categoryChart').getContext('2d');
                if (catCtx) {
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
                    new Chart(catCtx, {
                        type: 'doughnut',
                        data: {
                            labels: catLabels,
                            datasets: [{
                                data: catData,
                                backgroundColor: catBackgrounds,
                                borderWidth: 2,
                                borderColor: 'var(--bg-card)',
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
                                        font: { family: "'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif", size: 11, weight: '400' },
                                        color: 'var(--text-primary)',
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

                function openTodaySalesModal() {
                    const modal = document.getElementById('todaySalesModal');
                    if (!modal) return;
                    modal.style.display = 'block';
                    document.body.style.overflow = 'hidden';
                }

                function closeTodaySalesModal() {
                    const modal = document.getElementById('todaySalesModal');
                    if (!modal) return;
                    modal.style.display = 'none';
                    document.body.style.overflow = '';
                }
            });
        </script>
    <?php endif; ?>

    <script>
        function openTodaySalesModal() {
            const modal = document.getElementById('todaySalesModal');
            if (!modal) return;
            modal.style.display = 'block';
            document.body.style.overflow = 'hidden';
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