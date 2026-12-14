<?php
session_start();
if (!isset($_SESSION['User_id'])) {
    header("Location: login.php");
    exit;
}

require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

$User_id = $_SESSION['User_id'];
$Role = $_SESSION['Role']; // Guaranteed by checkAccess/login

$stmt = $conn->prepare("SELECT First_Name, Last_Name FROM users WHERE User_id = ?");
$stmt->execute([$User_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

$First_Name = $user['First_Name'] ?? '';
$Last_Name = $user['Last_Name'] ?? '';

// Allow all roles to access dashboard, but content differs
require_once "includes/notif_triggers.php";
checkLowStockAlerts($conn);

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
        SELECT COUNT(*) 
        FROM products 
        WHERE Status = 'ACTIVE'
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
        SELECT COUNT(DISTINCT p.Product_ID) 
        FROM products p
        INNER JOIN product_variants pv ON p.Product_ID = pv.Product_ID
        INNER JOIN inventory i ON pv.Variant_ID = i.Variant_ID
        WHERE i.Quantity_In_Stock <= 2 AND p.Status = 'ACTIVE'
    ")->fetchColumn() ?? 0;

    // Sales Metrics
    $todaySales = $conn->query("
        SELECT COALESCE(SUM(Total), 0) 
        FROM sales 
        WHERE DATE(Sale_Date) = CURDATE() AND Status = 'COMPLETED'
    ")->fetchColumn() ?? 0;

    // Alerts
    $codOrdersCount = $conn->query("
        SELECT COUNT(*) FROM sales WHERE Payment_Method = 'COD' AND Status = 'PENDING'
    ")->fetchColumn() ?? 0;

    // --- CHART DATA GENERATION ---
    // 1. Sales over last 12 months
    $trendDates = [];
    $trendSalesData = [];

    for ($i = 11; $i >= 0; $i--) {
        $monthStr = date('Y-m', mktime(0, 0, 0, date('m') - $i, 1, date('Y')));
        $monthLabel = date('M Y', mktime(0, 0, 0, date('m') - $i, 1, date('Y')));
        $trendDates[] = $monthLabel;

        $salesAmt = $conn->query("
            SELECT COALESCE(SUM(Total), 0)
            FROM sales
            WHERE DATE_FORMAT(Sale_Date, '%Y-%m') = '$monthStr' AND Status = 'COMPLETED'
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
}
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
        /* Management Dashboard Custom Styles */
        .dashboard-summary-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
            gap: 20px;
            margin-bottom: 30px;
        }

        .dashboard-charts {
            display: grid;
            grid-template-columns: 2fr 1fr;
            gap: 20px;
            margin-bottom: 30px;
        }

        .chart-box {
            background: var(--bg-card);
            border-radius: 12px;
            padding: 24px;
            box-shadow: var(--shadow-md);
            border: 1px solid var(--border-color);
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        }

        .chart-box h3 {
            margin-top: 0;
            margin-bottom: 20px;
            font-size: 1rem;
            font-weight: 600;
            color: var(--text-primary);
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .chart-box h3 i {
            color: #3498db;
        }

        .chart-container-inner {
            position: relative;
            height: 320px;
            width: 100%;
        }

        @media (max-width: 900px) {
            .dashboard-charts {
                grid-template-columns: 1fr;
            }
        }
    </style>
</head>

<body>

    <?php include 'includes/sidebar.php'; ?>

    <div class="main-content">
        <!-- Header -->
        <div class="page-header">
            <p class="date"><?php echo date('l, F j, Y'); ?></p>
            <h1 class="page-title">Management Dashboard</h1>
            <div class="user-header-info">
                <span class="user-name"><?php echo htmlspecialchars($First_Name . ' ' . $Last_Name); ?></span>
                <span class="role-badge <?php echo strtolower($Role); ?>"><?php echo $Role; ?></span>
            </div>
        </div>

        <!-- Alerts -->
        <?php if ($lowStock > 0 || $pendingPO > 0 || $codOrdersCount > 0): ?>
            <div class="alerts-container">
                <?php if ($lowStock > 0 && in_array($Role, ['INVENTORY_STAFF', 'ADMIN'])): ?>
                    <div class="alert warning">
                        <i class="fas fa-exclamation-triangle"></i>
                        <span><strong><?php echo $lowStock; ?></strong> product(s) running low on stock.</span>
                        <a href="inventory.php?filter=low">View Details →</a>
                    </div>
                <?php endif; ?>

                <?php if ($pendingPO > 0 && in_array($Role, ['ADMIN'])): ?>
                    <div class="alert info">
                        <i class="fas fa-clipboard-check"></i>
                        <span><strong><?php echo $pendingPO; ?></strong> purchase order(s) awaiting approval.</span>
                        <a href="purchase_orders.php?status=pending">View Details →</a>
                    </div>
                <?php endif; ?>

                <?php if ($codOrdersCount > 0 && in_array($Role, ['CASHIER', 'ADMIN'])): ?>
                    <div class="alert info">
                        <i class="fas fa-truck"></i>
                        <span><strong><?php echo $codOrdersCount; ?></strong> COD order(s) pending delivery.</span>
                        <a href="sales.php?payment=COD&status=PENDING">Manage →</a>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <h2 class="section-title"><i class="fas fa-chart-pie"></i> Business Overview</h2>
        <!-- Summary Cards Row -->
        <div class="dashboard-summary-grid">
            <!-- Sales Revenue Today -->
            <?php if (in_array($Role, ['CASHIER', 'ADMIN'])): ?>
                <div class="metric-card light clickable-card" onclick="location.href='sales.php'">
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
                <div class="metric-card inventory clickable-card" onclick="location.href='inventory.php'">
                    <div class="metric-header">
                        <div class="metric-label">Active Products</div>
                        <i class="fas fa-box metric-icon" style="color: #8e44ad;"></i>
                    </div>
                    <div class="metric-value"><?php echo $totalProducts; ?></div>
                    <div class="metric-subtext">Total active products in the system</div>
                </div>
            <?php endif; ?>

            <!-- Total Stock Qty -->
            <div class="metric-card light warning clickable-card" onclick="location.href='inventory.php'">
                <div class="metric-header">
                    <div class="metric-label">Total Items in Stock</div>
                    <i class="fas fa-boxes metric-icon" style="color: #d35400;"></i>
                </div>
                <div class="metric-value"><?php echo number_format($totalStockQty); ?></div>
                <div class="metric-subtext">
                    <?php if ($lowStock > 0): ?>
                        <span style="color: var(--status-error); font-weight: 600;"><i class="fas fa-exclamation-circle"></i>
                            <?php echo $lowStock; ?> low stock item(s)</span>
                    <?php else: ?>
                        <span style="color: var(--status-success); font-weight: 600;"><i class="fas fa-check-circle"></i> Stock
                            levels are healthy</span>
                    <?php endif; ?>
                </div>
            </div>
        </div>

    <!-- Analytics Charts (ADMIN & OWNER) -->
    <?php if (in_array($Role, ['ADMIN'])): ?>
        <h2 class="section-title"><i class="fas fa-chart-line"></i> Sales Analytics</h2>
        <div class="dashboard-charts">
            <!-- Sales Trend Chart -->
            <div class="chart-box">
                <h3><i class="fas fa-chart-line"></i> 12-Month Sales Trend</h3>
                <div class="chart-container-inner">
                    <canvas id="salesTrendChart"></canvas>
                </div>
            </div>

            <!-- Category Distribution Chart -->
            <div class="chart-box">
                <h3><i class="fas fa-chart-pie"></i> Top Categories</h3>
                <div class="chart-container-inner">
                    <canvas id="categoryChart"></canvas>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <!-- Recent Transactions -->
    <?php if (in_array($Role, ['CASHIER', 'ADMIN'])): ?>
        <h2 class="section-title"><i class="fas fa-history"></i> Recent Activity</h2>
        <div class="activity-card">
            <div class="activity-header">
                <h3><i class="fas fa-receipt" style="margin-right: 8px; color: #7f8c8d;"></i> Recent Transactions</h3>
                <a href="sales.php" class="view-all">View All →</a>
            </div>
            <?php
            try {
                $sales = $conn->query("
                SELECT s.Transaction_Number, s.Subtotal, s.Total, s.Payment_Method, s.Sale_Date, s.Status,
                       CONCAT(u.First_Name, ' ', u.Last_Name) as Cashier_Name
                FROM sales s
                LEFT JOIN users u ON s.User_ID = u.User_ID
                WHERE DATE(s.Sale_Date) = CURDATE()
                ORDER BY s.Sale_Date DESC 
            ")->fetchAll(PDO::FETCH_ASSOC);

                if ($sales) {
                    echo '<table>';
                    echo '<thead><tr>
                        <th>Transaction</th>
                        <th>Total</th>
                        <th>Payment</th>
                        <th>Date</th>
                        <th>Status</th>
                      </tr></thead><tbody>';
                    foreach ($sales as $s) {
                        $statusClass = $s['Status'] == 'COMPLETED' ? 'status-completed' : 'status-pending';
                        echo "<tr>
                            <td><strong>{$s['Transaction_Number']}</strong></td>
                             <td>
                                <div style='display: flex; flex-direction: column;'>
                                    <span style='font-size: 0.9rem; font-weight: 700;'>₱" . number_format($s['Total'], 2) . "</span>
                                    <small style='color: #7f8c8d; font-size: 0.75rem;'>
                                        Subtotal: <span style='text-decoration: line-through;'>₱" . number_format($s['Subtotal'], 2) . "</span>
                                    </small>
                                </div>
                             </td>
                            <td>{$s['Payment_Method']}</td>
                            <td>" . date('M d, g:i A', strtotime($s['Sale_Date'])) . "</td>
                            <td><span class='status-badge {$statusClass}'>{$s['Status']}</span></td>
                          </tr>";
                    }
                    echo '</tbody></table>';
                } else {
                    echo '<div class="empty-state">
                        <i class="fas fa-receipt"></i>
                        <p>No transactions yet</p>
                      </div>';
                }
            } catch (PDOException $e) {
                echo '<div class="empty-state">
                    <i class="fas fa-exclamation-circle"></i>
                    <p>Unable to load transactions</p>
                  </div>';
            }
            ?>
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
                Chart.defaults.font.family = "'Plus Jakarta Sans', 'Jakarta Sans', sans-serif";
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
                    new Chart(catCtx, {
                        type: 'doughnut',
                        data: {
                            labels: <?php echo json_encode($catLabels); ?>,
                            datasets: [{
                                data: <?php echo json_encode($catData); ?>,
                                backgroundColor: [
                                    '#e74c3c',
                                    '#3498db',
                                    '#2ecc71',
                                    '#f1c40f',
                                    '#9b59b6'
                                ],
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
                                        font: { family: "'Plus Jakarta Sans', 'Jakarta Sans', sans-serif", size: 12 },
                                        color: '#a2a3b7',
                                        padding: 20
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
            });
        </script>
    <?php endif; ?>

</body>

</html>