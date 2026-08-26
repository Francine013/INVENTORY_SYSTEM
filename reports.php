<?php
session_start();
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: 0");
if (!isset($_SESSION['User_id'])) {
    header("Location: login.php");
    exit;
}


require_once "config.php";
$db = new Database();
$conn = $db->getConnection();
ensureHandledDateColumns($conn);

if (!function_exists('isAssortedPlaceholderRow')) {
    function isAssortedPlaceholderRow($row)
    {
        $sku = strtoupper(trim((string) ($row['SKU'] ?? '')));
        $size = strtoupper(trim((string) ($row['Size'] ?? '')));
        $color = strtoupper(trim((string) ($row['Color_Name'] ?? '')));
        return (strpos($sku, 'ASSORTED') !== false) || $size === 'ASSORTED' || $color === 'ASSORTED';
    }
}

if (!function_exists('filterAssortedParentRows')) {
    function filterAssortedParentRows($rows)
    {
        $groups = [];
        foreach ($rows as $idx => $row) {
            $aid = $row['Reference_ID'] ?? null;
            if ($aid === null || $aid === '')
                continue;
            if (isAssortedPlaceholderRow($row)) {
                $groups[$aid]['assorted'][] = $idx;
            } else {
                $groups[$aid]['breakdown'][] = $idx;
            }
        }
        $toRemove = [];
        foreach ($groups as $aid => $g) {
            if (!empty($g['assorted']) && !empty($g['breakdown'])) {
                foreach ($g['assorted'] as $i) {
                    $toRemove[$i] = true;
                }
            }
        }
        if (empty($toRemove))
            return array_values($rows);
        $filtered = [];
        foreach ($rows as $idx => $row) {
            if (!isset($toRemove[$idx])) {
                $filtered[] = $row;
            }
        }
        return $filtered;
    }
}

$User_id = $_SESSION['User_id'];
$Role = $_SESSION['Role'] ?? 'ADMIN';
$First_Name = $_SESSION['First_Name'] ?? '';
$Last_Name = $_SESSION['Last_Name'] ?? '';
$Full_Name = trim($First_Name . ' ' . $Last_Name);

$render_full_table = isset($_GET['render_full_table']);
$print_mode = isset($_GET['print_mode']);



// AJAX Handler for Audit Details (SOD & EOD)
if (isset($_GET['get_audit_details'])) {
    $audit_id = (int) $_GET['get_audit_details'];
    try {
        // 1. Get current audit record date
        $auditStmt = $conn->prepare("SELECT Audit_ID, Audit_Date, Audit_Type FROM daily_audits WHERE Audit_ID = ?");
        $auditStmt->execute([$audit_id]);
        $currentAudit = $auditStmt->fetch(PDO::FETCH_ASSOC);

        if (!$currentAudit) {
            header('Content-Type: application/json');
            echo json_encode(['items' => []]);
            exit;
        }

        $auditDate = $currentAudit['Audit_Date'];

        // 2. Find SOD and EOD Audit IDs for this Audit_Date
        $sodStmt = $conn->prepare("SELECT Audit_ID FROM daily_audits WHERE Audit_Date = ? AND Audit_Type = 'SOD' ORDER BY Audit_ID DESC LIMIT 1");
        $sodStmt->execute([$auditDate]);
        $sod_id = (int) ($sodStmt->fetchColumn() ?: 0);

        $eodStmt = $conn->prepare("SELECT Audit_ID FROM daily_audits WHERE Audit_Date = ? AND Audit_Type = 'EOD' ORDER BY Audit_ID DESC LIMIT 1");
        $eodStmt->execute([$auditDate]);
        $eod_id = (int) ($eodStmt->fetchColumn() ?: 0);

        // 3. Fetch audit details for SOD and EOD
        $stmt = $conn->prepare("SELECT
                pv.Variant_ID,
                pv.SKU,
                p.Product_Name,
                p.Brand,
                sz.Size,
                sz.Size_Unit,
                cl.Color_Name,
                COALESCE(sod_ad.Expected_Qty, eod_ad.Expected_Qty, 0) AS Expected_Qty,
                sod_ad.Counted_Qty AS SOD_Counted_Qty,
                sod_ad.Variance AS SOD_Variance,
                sod_ad.Reason AS SOD_Reason,
                eod_ad.Counted_Qty AS EOD_Counted_Qty,
                eod_ad.Variance AS EOD_Variance,
                eod_ad.Reason AS EOD_Reason
            FROM product_variants pv
            JOIN products p ON pv.Product_ID = p.Product_ID
            LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
            LEFT JOIN colors cl ON pv.Color_ID = cl.Color_ID
            LEFT JOIN audit_details sod_ad ON pv.Variant_ID = sod_ad.Variant_ID AND sod_ad.Audit_ID = :sod_id
            LEFT JOIN audit_details eod_ad ON pv.Variant_ID = eod_ad.Variant_ID AND eod_ad.Audit_ID = :eod_id
            WHERE (sod_ad.Detail_ID IS NOT NULL OR eod_ad.Detail_ID IS NOT NULL)
            ORDER BY p.Brand, p.Product_Name, pv.SKU");
        $stmt->execute([':sod_id' => $sod_id, ':eod_id' => $eod_id]);
        $details = $stmt->fetchAll(PDO::FETCH_ASSOC);

        header('Content-Type: application/json');
        echo json_encode([
            'audit_date' => $auditDate,
            'has_sod' => ($sod_id > 0),
            'has_eod' => ($eod_id > 0),
            'items' => $details
        ]);
        exit;
    } catch (PDOException $e) {
        header('Content-Type: application/json', true, 500);
        echo json_encode(['error' => $e->getMessage()]);
        exit;
    }
}

// AJAX Handler for Sale Details
if (isset($_GET['get_sale_details'])) {
    $sale_id = $_GET['get_sale_details'];
    try {
        $stmt = $conn->prepare("
            SELECT s.*, u.First_Name, u.Last_Name, CONCAT(u.First_Name, ' ', u.Last_Name) as Cashier_Name,
                   c.FB_Name, c.Contact_Number, c.FB_Link, c.Delivery_Address
            FROM sales s
            INNER JOIN users u ON s.User_ID = u.User_ID
            LEFT JOIN customer c ON s.Customer_ID = c.Customer_ID
            WHERE s.Sale_ID = ?
        ");
        $stmt->execute([$sale_id]);
        $sale = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($sale) {
            $returnedItemsStmt = $conn->prepare(" 
                        SELECT si.Quantity, si.Price, si.Subtotal,
                               p.Product_Name, p.Brand, pv.SKU,
                               sz.Size, sz.Size_Unit, col.Color_Name
                        FROM sales_item si
                        JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
                        JOIN products p ON pv.Product_ID = p.Product_ID
                        LEFT JOIN category cat ON p.Category_ID = cat.Category_ID
                        LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
                        LEFT JOIN colors col ON pv.Color_ID = col.Color_ID
                        WHERE si.Sale_ID = ? AND si.Status = 'EXCHANGED'
                          AND COALESCE(cat.Category_Name, '') != 'Sock-Freebies'
                        ORDER BY si.Item_ID ASC
                    ");
            $returnedItemsStmt->execute([$sale_id]);
            $sale['returned_items'] = $returnedItemsStmt->fetchAll(PDO::FETCH_ASSOC);

            $stmt = $conn->prepare("
                SELECT si.*, pv.SKU, p.Product_Name, p.Brand, sz.Size, sz.Size_Unit, cl.Color_Name
                FROM sales_item si
                INNER JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
                INNER JOIN products p ON pv.Product_ID = p.Product_ID
                INNER JOIN sizes sz ON pv.Size_ID = sz.Size_ID
                INNER JOIN colors cl ON pv.Color_ID = cl.Color_ID
                WHERE si.Sale_ID = ?
            ");
            $stmt->execute([$sale_id]);
            $sale['items'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode($sale);
        } else {
            echo json_encode(['error' => 'Sale not found']);
        }
    } catch (PDOException $e) {
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}



// AJAX Handler for Product Variants (from products.php)
if (isset($_GET['get_variants'])) {
    $product_id = $_GET['get_variants'];
    $stmt = $conn->prepare("
        SELECT pv.Variant_ID, pv.Barcode, pv.SKU, s.Size, s.Size_Unit, c.Color_Name, COALESCE(i.Quantity_In_Stock, 0) as Stock
        FROM product_variants pv
        INNER JOIN sizes s ON pv.Size_ID = s.Size_ID
        INNER JOIN colors c ON pv.Color_ID = c.Color_ID
        LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
        WHERE pv.Product_ID = ?
        ORDER BY s.Size, c.Color_Name
    ");
    $stmt->execute([$product_id]);
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    exit;
}

// AJAX Handler for Customer Orders (from customers.php)
if (isset($_GET['get_customer_orders'])) {
    header('Content-Type: application/json');
    $customer_id = $_GET['get_customer_orders'];
    try {
        $stmt = $conn->prepare("
            SELECT Sale_ID, Transaction_Number, Sale_Date, Payment_Method, Status, Total
            FROM sales
            WHERE Customer_ID = ?
            ORDER BY Sale_Date DESC
        ");
        $stmt->execute([$customer_id]);
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    } catch (PDOException $e) {
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}

// AJAX Handler for Customer Reviews
if (isset($_GET['get_customer_reviews'])) {
    header('Content-Type: application/json');
    $customer_id = $_GET['get_customer_reviews'];
    try {
        $stmt = $conn->prepare("
            SELECT pr.Review_ID, pr.Rating, pr.Comment, pr.Created_At, p.Product_Name, p.Brand
            FROM product_reviews pr
            LEFT JOIN products p ON pr.Product_ID = p.Product_ID
            WHERE pr.Customer_ID = ?
            ORDER BY pr.Created_At DESC
        ");
        $stmt->execute([$customer_id]);
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    } catch (PDOException $e) {
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}



// Define role-based permissions
$allowedReports = [
    'ADMIN' => [
        'sales_summary',
        'product_catalog',
        'product_sales',
        'purchase_orders',
        'x_read',
        'transaction_history',
        'z_read',
        'stock_performance',
        'receiving_history',
        'customers',
        'audit_logs',
        'activity_logs',
        'stock_movement'
    ],
    'INVENTORY_STAFF' => [
        'purchase_orders',
        'stock_performance',
        'stock_movement',
        'activity_logs'
    ],
    'CASHIER' => [
        'activity_logs',
        'customers',
    ]
];

$allowedActivityFilters = [
    'ADMIN' => ['all', 'purchase_orders', 'stock_adjustment', 'return to vendor', 'exchange', 'returned', 'sales', 'void_items'],
    'INVENTORY_STAFF' => ['all', 'purchase_orders', 'stock_adjustment', 'return to vendor'],
    'CASHIER' => ['all', 'exchange', 'returned', 'sales']
];

// Define Report Categories for UI
$reportCategories = [
    'Sales' => [
        'sales_summary' => ['label' => 'Sales Dashboard', 'icon' => 'fas fa-chart-line'],
        'transaction_history' => ['label' => 'Transaction History', 'icon' => 'fas fa-history'],
        'product_sales' => ['label' => 'Sales by Item & Profit', 'icon' => 'fas fa-box'],
        'x_read' => ['label' => 'Shift Report', 'icon' => 'fas fa-cash-register'],
        'z_read' => ['label' => 'Closing Report', 'icon' => 'fas fa-lock']
    ],
    'Inventory' => [
        'product_catalog' => ['label' => 'Product Catalog', 'icon' => 'fas fa-boxes-stacked'],
        'stock_performance' => ['label' => 'Inventory Health', 'icon' => 'fas fa-heart-pulse'],
        'receiving_history' => ['label' => 'Stock-In History', 'icon' => 'fas fa-truck-loading'],
        'stock_movement' => ['label' => 'Stock Movement', 'icon' => 'fas fa-exchange-alt'],
        'audit_logs' => ['label' => 'Audit History', 'icon' => 'fas fa-clipboard-check'],
        'activity_logs' => ['label' => 'Activity Log Report', 'icon' => 'fas fa-history']
    ],
    'Other' => [
        'purchase_orders' => ['label' => 'Suppliers (PO)', 'icon' => 'fas fa-file-invoice'],
        'customers' => ['label' => 'Customer List', 'icon' => 'fas fa-users']
    ]
];

// Check if user has access to reports
if (!isset($allowedReports[$Role])) {
    header("Location: dashboard.php");
    exit;
}

// --- HUB METRICS (ALWAYS CALCULATED) ---
$hubMetrics = [];
try {
    // Today's Profit
    $stmt = $conn->prepare("SELECT SUM(si.Subtotal - (si.Quantity * p.Cost_Price)) FROM sales s JOIN sales_item si ON s.Sale_ID = si.Sale_ID JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID JOIN products p ON pv.Product_ID = p.Product_ID WHERE s.Status = 'COMPLETED' AND DATE(s.Sale_Date) = CURDATE()");
    $stmt->execute();
    $hubMetrics['sales_summary'] = '₱' . number_format($stmt->fetchColumn() ?: 0, 0);

    // Inventory Health: keep this count consistent with the table's Health_Status rules.
    $stmt = $conn->query("SELECT COUNT(*)
        FROM product_variants pv
        LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
        LEFT JOIN (
            SELECT si.Variant_ID, COALESCE(SUM(si.Quantity), 0) AS Units_Sold
            FROM sales_item si
            JOIN sales s ON si.Sale_ID = s.Sale_ID AND s.Status = 'COMPLETED'
            GROUP BY si.Variant_ID
        ) sold ON sold.Variant_ID = pv.Variant_ID
        WHERE COALESCE(i.Quantity_In_Stock, 0) <= 0
           OR (
                NOT (
                    COALESCE(sold.Units_Sold, 0) / NULLIF(COALESCE(sold.Units_Sold, 0) + COALESCE(i.Quantity_In_Stock, 0), 0) >= 0.35
                    OR COALESCE(sold.Units_Sold, 0) >= 5
                )
                AND (
                    COALESCE(sold.Units_Sold, 0) / NULLIF(COALESCE(sold.Units_Sold, 0) + COALESCE(i.Quantity_In_Stock, 0), 0) < 0.10
                    OR COALESCE(sold.Units_Sold, 0) <= 1
                )
           )");
    $hubMetrics['stock_performance'] = $stmt->fetchColumn() . ' Slow Items';

    // Total SKUs
    $stmt = $conn->query("SELECT COUNT(*) FROM product_variants");
    $hubMetrics['product_catalog'] = $stmt->fetchColumn() . ' Active SKUs';

    // Total Customers
    $stmt = $conn->query("SELECT COUNT(*) FROM customer");
    $hubMetrics['customers'] = $stmt->fetchColumn() . ' Customers';

    // Pending POs
    $stmt = $conn->query("SELECT COUNT(*) FROM purchase_orders WHERE Status = 'PENDING'");
    $hubMetrics['purchase_orders'] = $stmt->fetchColumn() . ' Pending POs';

    // Last Stock In
    $stmt = $conn->query("SELECT DATE_FORMAT(MAX(Transaction_Date), '%M %d') FROM inventory_transactions WHERE Activity_Type = 'RECEIVING'");
    $hubMetrics['receiving_history'] = 'Last: ' . ($stmt->fetchColumn() ?: 'N/A');

    // Audit History
    $stmt = $conn->query("SELECT COUNT(*) FROM daily_audits WHERE DATE(Audit_Date) = CURDATE()");
    $hubMetrics['audit_logs'] = $stmt->fetchColumn() > 0 ? 'Audited Today' : 'Pending Audit';

    // Activity Log (damaged products)
    $stmt = $conn->query("SELECT COUNT(*) FROM `activity` WHERE Activity_Type = 'ADJUSTMENT' AND Notes LIKE '%[DAMAGED PRODUCT]%'");
    $hubMetrics['activity_logs'] = $stmt->fetchColumn() . ' Damage Records';

    // Stock Movement (all activity_details rows)
    $stmt = $conn->query("SELECT COUNT(*) FROM activity_details");
    $hubMetrics['stock_movement'] = $stmt->fetchColumn() . ' Movements';

} catch (Exception $e) {
    // Fallback for missing tables or columns
}

$report_type = $_GET['report_type'] ?? 'activity_logs';

// ACTIVITY LOG COMPUTAION
$activityHubCards = [];
try {
    if ($Role === 'CASHIER') {

        $activityHubCards[] = [
            'label' => '',
            'icon' => 'fas fa-receipt',
            'href' => '?report_type=activity_logs&activity_filter=all',
            'metric' => 'Activity Logs'
        ];

        $activityHubCards[] = [
            'label' => "Customer List Reports",
            'icon' => 'fas fa-heart-pulse',
            'href' => '?report_type=customers',
            'metric' => $hubMetrics['customers'] ?? '0 Customers'
        ];



    } elseif ($Role === 'INVENTORY_STAFF') {
        $activityHubCards[] = [
            'label' => '',
            'icon' => 'fas fa-history',
            'href' => '?report_type=activity_logs&activity_filter=all',
            'metric' => 'Activity Logs'
        ];
        $activityHubCards[] = [
            'label' => 'Inventory Health',
            'icon' => 'fas fa-heart-pulse',
            'href' => '?report_type=stock_performance',
            'metric' => $hubMetrics['stock_performance'] ?? '0 Slow Items'
        ];
    } else {
        $actTotal = (int) $conn->query("SELECT COUNT(*) FROM `activity` WHERE Activity_Type IN ('EXCHANGE','ADJUSTMENT','RETURN','VOID')")->fetchColumn();
        $cartTotal = (int) $conn->query("SELECT COUNT(*) FROM cart_action_logs")->fetchColumn();
        $rtvTotal = (int) $conn->query("SELECT COUNT(*) FROM rtv_records")->fetchColumn();
        $salesTotal = (int) $conn->query("SELECT COUNT(*) FROM sales")->fetchColumn();
        $poTotal = (int) $conn->query("SELECT COUNT(*) FROM purchase_orders")->fetchColumn();
        $summary['total_activities'] = $actTotal + $cartTotal + $rtvTotal + $salesTotal + $poTotal;

        $activityHubCards[] = [
            'label' => 'Activity Logs',
            'icon' => 'fas fa-history',
            'href' => '?report_type=activity_logs&activity_filter=all',
            'metric' => $actTotal + $cartTotal + $rtvTotal + $salesTotal + $poTotal . ' Logs'
        ];

        $activityHubCards[] = [
            'label' => 'Inventory Health',
            'icon' => 'fas fa-heart-pulse',
            'href' => '?report_type=stock_performance',
            'metric' => $hubMetrics['stock_performance'] ?? '0 Slow Items'
        ];
        $activityHubCards[] = [
            'label' => 'Operational Reports',
            'icon' => 'fas fa-heart-pulse',
            'href' => '?report_type=audit_logs',
            'metric' => $hubMetrics['audit_logs'] ?? 'Pending Audit'
        ];
        $activityHubCards[] = [
            'label' => "Customer List Reports",
            'icon' => 'fas fa-heart-pulse',
            'href' => '?report_type=customers',
            'metric' => $hubMetrics['customers'] ?? '0 Customers'
        ];
    }

} catch (Exception $e) {
    $activityHubCards = [];
}

// Check if user can access requested report type

// Initialize filter vars used in HTML (prevents undefined variable warnings)
$sm_type_filter = $_GET['sm_type'] ?? 'all';

// Initialize filter vars used in HTML (prevents undefined variable warnings)
$sm_type_filter = $_GET['sm_type'] ?? 'all';
if ($report_type && !in_array($report_type, $allowedReports[$Role])) {
    header("Location: reports.php"); // Send back to Hub if unauthorized
    exit;
}

// Determine if user can see cost/profit data
$canSeeCosts = in_array($Role, ['ADMIN']);

// Get filter parameters (Activity logs default to all records unless a date range is provided)
$is_initial_load = !isset($_GET['date_from']) && !isset($_GET['date_to']);
$date_from = $_GET['date_from'] ?? '';
$date_to = $_GET['date_to'] ?? '';
$is_date_filter = $date_from !== '' && $date_to !== '';
$category_filter = $_GET['category'] ?? '';
$brand_filter = $_GET['brand'] ?? '';
$status_filter = $_GET['status_filter'] ?? 'all';
$channel_filter = $_GET['channel_filter'] ?? 'all';
$activity_filter = $_GET['activity_filter'] ?? 'all';
$currentMonth = (int) date('n');
$currentYear = (int) date('Y');
$activityChartPeriod = in_array($_GET['chart_period'] ?? 'month', ['year', 'month', 'day'], true)
    ? ($_GET['chart_period'] ?? 'month')
    : 'month';
$activityChartYear = (int) ($_GET['chart_year'] ?? $currentYear);
$activityChartYear = in_array($activityChartYear, [2025, 2026], true) ? $activityChartYear : $currentYear;
$activityChartMonth = (int) ($_GET['chart_month'] ?? $currentMonth);
$activityChartMonth = ($activityChartMonth >= 1 && $activityChartMonth <= 12) ? $activityChartMonth : $currentMonth;
$activityChartData = [];
$customerChartPeriod = in_array($_GET['customer_chart_period'] ?? 'month', ['year', 'month', 'day'], true)
    ? ($_GET['customer_chart_period'] ?? 'month')
    : 'month';
$customerChartYear = (int) ($_GET['customer_chart_year'] ?? $currentYear);
$customerChartYear = in_array($customerChartYear, [2025, 2026], true) ? $customerChartYear : $currentYear;
$customerChartMonth = (int) ($_GET['customer_chart_month'] ?? $currentMonth);
$customerChartMonth = ($customerChartMonth >= 1 && $customerChartMonth <= 12) ? $customerChartMonth : $currentMonth;
$customerChartData = [];

if ($report_type === 'x_read' && $Role === 'CASHIER' && $date_from === '' && $date_to === '') {
    $date_from = date('Y-m-d');
    $date_to = date('Y-m-d');
    $is_date_filter = true;
}

// Initialize variables
$categories = [];
$brands = [];
$reportData = [];
$reportTitle = '';
$reportDescription = '';
$summary = [];
$error_msg = '';

// Handle Z-Read Generation
if (isset($_POST['generate_z_read']) && in_array($Role, ['ADMIN'])) {
    try {
        $z_date = $_POST['z_date'];

        // 1. Aggregate daily data - Using same logic as sales.php metrics
        $stmt = $conn->prepare("
            SELECT
                COALESCE(SUM(CASE WHEN sq.Status NOT IN ('Payment Verification','VOIDED','CANCELLED') THEN sq.Sale_Total ELSE 0 END), 0) AS Total_Sales,
                0 AS Total_VAT,
                COALESCE(SUM(Discount_Amount), 0) AS Total_Discounts
            FROM sales s
            LEFT JOIN (
                SELECT
                    s.Sale_ID,
                    s.Status,
                    CASE
                        WHEN s.Status = 'EXCHANGED' THEN COALESCE((
                            SELECT SUM(ad.Unit_Price * ad.Quantity)
                            FROM activity_details ad
                            JOIN activity a ON a.Activity_ID = ad.Activity_ID
                            WHERE a.Activity_Type = 'EXCHANGE'
                              AND a.Status = 'COMPLETED'
                              AND a.Reference_ID = s.Sale_ID
                            ORDER BY a.Activity_ID DESC
                            LIMIT 1
                        ), 0)
                        + COALESCE((
                            SELECT SUM(si2.Price * si2.Quantity)
                            FROM sales_item si2
                            WHERE si2.Sale_ID = s.Sale_ID
                              AND si2.Status = 'SOLD'
                        ), 0)
                        WHEN EXISTS (SELECT 1 FROM sales_item si2 WHERE si2.Sale_ID = s.Sale_ID AND si2.Status = 'RETURNED')
                        THEN COALESCE((
                            SELECT SUM(si2.Price * si2.Quantity)
                            FROM sales_item si2
                            WHERE si2.Sale_ID = s.Sale_ID
                              AND si2.Status = 'RETURNED'
                        ), 0)
                        ELSE s.Total
                    END AS Sale_Total
                FROM sales s
                WHERE DATE(s.Sale_Date) = ?
            ) sq ON s.Sale_ID = sq.Sale_ID
            WHERE DATE(s.Sale_Date) = ? AND s.Status = 'COMPLETED'
        ");
        $stmt->execute([$z_date, $z_date]);
        $salesZ = $stmt->fetch(PDO::FETCH_ASSOC);

        $stmt = $conn->prepare("
            SELECT
                COALESCE(SUM(CASE WHEN Exchange_Difference < 0 THEN ABS(Exchange_Difference) ELSE 0 END), 0) AS Total_Returns,
                COALESCE(SUM(Exchange_Difference), 0) AS Exchange_Cash
            FROM activity
            WHERE Activity_Type = 'EXCHANGE' AND DATE(Transaction_Date) = ? AND Status = 'COMPLETED'
        ");
        $stmt->execute([$z_date]);
        $exchangeZ = $stmt->fetch(PDO::FETCH_ASSOC);

        $z_data = [
            'Total_Sales' => ($salesZ['Total_Sales'] ?? 0),
            'Total_VAT' => 0,
            'Total_Discounts' => ($salesZ['Total_Discounts'] ?? 0),
            'Total_Returns' => ($exchangeZ['Total_Returns'] ?? 0),
            'Net_Sales' => ($salesZ['Total_Sales'] ?? 0) + ($exchangeZ['Exchange_Cash'] ?? 0),
        ];

        // 2. Breakdown by payment method — include exchange cash movement using activity notes
        $stmt = $conn->prepare("SELECT Payment_Method, SUM(TotalAmount) as Total FROM (
                SELECT Payment_Method, Total as TotalAmount FROM sales
                WHERE DATE(Sale_Date) = ? AND Status = 'COMPLETED'
                UNION ALL
                SELECT JSON_UNQUOTE(JSON_EXTRACT(Notes, '$.payment_method')) AS Payment_Method,
                       Exchange_Difference AS TotalAmount
                FROM activity
                WHERE Activity_Type = 'EXCHANGE' AND DATE(Transaction_Date) = ? AND Status = 'COMPLETED'
            ) t
            GROUP BY Payment_Method");
        $stmt->execute([$z_date, $z_date]);
        $payments = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

        $cash = $payments['CASH'] ?? 0;
        $gcash = $payments['GCASH'] ?? 0;
        $card = ($payments['CARD'] ?? 0) + ($payments['CREDIT'] ?? 0);

        // 3. Items count
        $stmt = $conn->prepare("SELECT SUM(si.Quantity) FROM sales_item si JOIN sales s ON si.Sale_ID = s.Sale_ID WHERE DATE(s.Sale_Date) = ? AND s.Status = 'COMPLETED'");
        $stmt->execute([$z_date]);
        $items_sold = $stmt->fetchColumn() ?: 0;

        // 4. Save to z_reads
        $stmt = $conn->prepare("
            INSERT INTO z_reads (User_ID, Date, Total_Sales, Total_VAT, Total_Discounts, Total_Returns, Gross_Sales, Net_Sales, Cash_Sales, GCash_Sales, Card_Sales, Items_Sold, Transactions_Count)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $User_id,
            $z_date,
            $z_data['Total_Sales'] ?: 0,
            $z_data['Total_VAT'] ?: 0,
            $z_data['Total_Discounts'] ?: 0,
            $z_data['Total_Returns'] ?: 0,
            $z_data['Total_Sales'] ?: 0,
            $z_data['Net_Sales'] ?: 0,
            $cash,
            $gcash,
            $card,
            $items_sold,
            $z_data['Trans_Count'] ?: 0
        ]);

        // 5. Close all shifts for this date
        $stmt = $conn->prepare("UPDATE cash_drawer SET Status = 'CLOSED', Closed_At = NOW() WHERE DATE(Opened_At) = ? AND Status = 'OPEN'");
        $stmt->execute([$z_date]);

        $_SESSION['successMsg'] = "Z-Read report for $z_date generated and day closed successfully.";
        header("Location: reports.php?report_type=z_read&date=$z_date");
        exit;
    } catch (PDOException $e) {
        $error_msg = "Error generating Z-Read: " . $e->getMessage();
    }
}



// Only load categories and brands if needed for current report type
if (in_array($report_type, ['product_sales', 'inventory_analytics', 'category_sales', 'product_catalog', 'stock_performance'])) {
    $categories = $conn->query("SELECT * FROM category ORDER BY Category_Name")->fetchAll(PDO::FETCH_ASSOC);
    $brands = $conn->query("SELECT DISTINCT Brand FROM products ORDER BY Brand")->fetchAll(PDO::FETCH_ASSOC);
}

try {
    $p = isset($_GET['p']) && (int) $_GET['p'] > 0 ? (int) $_GET['p'] : 1;
    $limit = 10; // Exactly 10 items per page
    $offset = ($p - 1) * $limit;
    $totalRecords = 0;
    $totalPages = 1;

    switch ($report_type) {
        case 'product_catalog':
            $reportTitle = 'Product Catalog';
            $reportDescription = 'Full inventory of products including availability and out-of-stock items';

            $whereConditions = ["1=1"];
            $params = [];

            if ($brand_filter) {
                $whereConditions[] = "p.Brand = :brand";
                $params[':brand'] = $brand_filter;
            }
            if ($category_filter) {
                $whereConditions[] = "p.Category_ID = :category";
                $params[':category'] = $category_filter;
            }

            $sql = "
                SELECT 
                    p.*,
                    c.Category_Name,
                    COUNT(DISTINCT pv.Variant_ID) as Variant_Count,
                    COALESCE(SUM(i.Quantity_In_Stock), 0) as Total_Stock
                FROM products p
                INNER JOIN category c ON p.Category_ID = c.Category_ID
                LEFT JOIN product_variants pv ON p.Product_ID = pv.Product_ID
                LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
                WHERE " . implode(" AND ", $whereConditions) . "
                GROUP BY p.Product_ID
                ORDER BY p.Product_Name
            ";
            $stmt = $conn->prepare($sql);
            $stmt->execute($params);
            $allCatalogData = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $totalRecords = count($allCatalogData);
            $totalPages = $render_full_table ? 1 : max(1, ceil($totalRecords / $limit));
            $reportData = $render_full_table ? $allCatalogData : array_slice($allCatalogData, $offset, $limit);
            break;

        case 'transaction_history':
            $reportTitle = 'Transaction History';
            $reportDescription = 'Detailed sales transactions with void controls and status tracking';

            $countSql = "SELECT COUNT(*) FROM sales WHERE 1=1";
            $countParams = [];
            if ($is_date_filter) {
                $countSql .= " AND Sale_Date BETWEEN :date_from AND :date_to";
                $countParams[':date_from'] = $date_from . ' 00:00:00';
                $countParams[':date_to'] = $date_to . ' 23:59:59';
            }
            if ($status_filter !== 'all') {
                $countSql .= " AND Status = :status_filter";
                $countParams[':status_filter'] = $status_filter === 'VOID' ? 'VOIDED' : $status_filter;
            }
            $countStmt = $conn->prepare($countSql);
            $countStmt->execute($countParams);
            $totalRecords = $countStmt->fetchColumn();
            $totalPages = $render_full_table ? 1 : max(1, ceil($totalRecords / $limit));

            $sql = "
                SELECT 
                    s.Sale_ID,
                    s.Transaction_Number,
                    DATE_FORMAT(s.Sale_Date, '%Y-%m-%d %h:%i %p') as Sale_Date,
                    s.Subtotal,
                    s.Total,
                    s.Discount_Amount,
                    s.Amount_Paid,
                    s.Change_Amount,
                    s.Payment_Method,
                    s.is_Online,
                    CASE WHEN s.Status = 'VOIDED' THEN 'VOID TRANSACTION' ELSE s.Status END as Status,
                    COALESCE(CONCAT(h.First_Name, ' ', h.Last_Name), CONCAT(u.First_Name, ' ', u.Last_Name), 'Unassigned') as Cashier,
                    COALESCE(
                        NULLIF(TRIM(c.FB_Name), ''),
                        NULLIF(TRIM(CONCAT_WS(' ', c.First_Name, c.Last_Name)), ''),
                        NULLIF(TRIM(c.Full_Name), ''),
                        'Walk-in Customer'
                    ) as Customer_Name,
                    (SELECT COUNT(*) FROM sales_item WHERE Sale_ID = s.Sale_ID) as Total_Items
                FROM sales s
                LEFT JOIN users h ON s.Handled_By = h.User_ID
                LEFT JOIN users u ON s.User_ID = u.User_ID
                LEFT JOIN customer c ON s.Customer_ID = c.Customer_ID
                WHERE 1=1";
            if ($is_date_filter) {
                $sql .= " AND s.Sale_Date BETWEEN :date_from AND :date_to";
            }
            if ($status_filter !== 'all') {
                $sql .= " AND s.Status = :status_filter";
            }
            $sql .= "
                ORDER BY s.Sale_Date DESC";
            if (!$render_full_table) {
                $sql .= "
                    LIMIT :limit OFFSET :offset";
            }

            $stmt = $conn->prepare($sql);
            if ($is_date_filter) {
                $stmt->bindValue(':date_from', $date_from . ' 00:00:00');
                $stmt->bindValue(':date_to', $date_to . ' 23:59:59');
            }
            if ($status_filter !== 'all') {
                $stmt->bindValue(':status_filter', $status_filter === 'VOID' ? 'VOIDED' : $status_filter);
            }
            if (!$render_full_table) {
                $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
                $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            }
            $stmt->execute();
            $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);

            break;

        case 'sales_summary':
            $reportTitle = 'Sales Dashboard';
            $reportDescription = 'General business performance and summaries';

            // 1. Get total records for pagination
            $countSql = "SELECT COUNT(*) FROM sales WHERE 1=1";
            $countParams = [];
            if ($is_date_filter) {
                $countSql .= " AND Sale_Date BETWEEN :date_from AND :date_to";
                $countParams[':date_from'] = $date_from . ' 00:00:00';
                $countParams[':date_to'] = $date_to . ' 23:59:59';
            }
            $countStmt = $conn->prepare($countSql);
            $countStmt->execute($countParams);
            $totalRecords = $countStmt->fetchColumn();
            $totalPages = $render_full_table ? 1 : max(1, ceil($totalRecords / $limit));

            // 2. Main paginated transactions query
            $sql = "
                SELECT 
                    s.Sale_ID,
                    s.Transaction_Number,
                    DATE_FORMAT(s.Sale_Date, '%Y-%m-%d %h:%i %p') as Sale_Date,
                    s.Subtotal,
                    s.Total,
                    s.Discount_Amount,
                    s.Amount_Paid,
                    s.Change_Amount,
                    s.Payment_Method,
                    s.is_Online,
                    CASE WHEN s.Status = 'VOIDED' THEN 'VOID TRANSACTION' ELSE s.Status END as Status,
                    COALESCE(CONCAT(h.First_Name, ' ', h.Last_Name), CONCAT(u.First_Name, ' ', u.Last_Name), 'Unassigned') as Cashier,
                    COALESCE(
                        NULLIF(TRIM(c.FB_Name), ''),
                        NULLIF(TRIM(CONCAT_WS(' ', c.First_Name, c.Last_Name)), ''),
                        NULLIF(TRIM(c.Full_Name), ''),
                        'Walk-in Customer'
                    ) as Customer_Name,
                    (SELECT COUNT(*) FROM sales_item WHERE Sale_ID = s.Sale_ID) as Total_Items
                FROM sales s
                LEFT JOIN users h ON s.Handled_By = h.User_ID
                LEFT JOIN users u ON s.User_ID = u.User_ID
                LEFT JOIN customer c ON s.Customer_ID = c.Customer_ID
                WHERE 1=1";
            if ($is_date_filter) {
                $sql .= " AND s.Sale_Date BETWEEN :date_from AND :date_to";
            }
            $sql .= "
                ORDER BY s.Sale_Date DESC";
            if (!$render_full_table) {
                $sql .= "
                    LIMIT :limit OFFSET :offset";
            }

            $stmt = $conn->prepare($sql);
            if ($is_date_filter) {
                $stmt->bindValue(':date_from', $date_from . ' 00:00:00');
                $stmt->bindValue(':date_to', $date_to . ' 23:59:59');
            }
            if (!$render_full_table) {
                $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
                $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            }
            $stmt->execute();
            $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // 3. Advanced Metrics (Gross, Net, Online/Walkin, Returns) - Using same logic as sales.php metrics
            $dateCondition = $is_date_filter ? "Sale_Date BETWEEN :date_from AND :date_to" : "1=1";
            $actDateCondition = $is_date_filter ? "Transaction_Date BETWEEN :date_from AND :date_to" : "1=1";
            $metricsSql = "
                SELECT 
                    SUM(CASE WHEN Status NOT IN ('VOIDED', 'Cancelled', 'CANCELLED', 'Payment Verification', 'Re-upload Proof of Payment') THEN Subtotal ELSE 0 END) as Gross_Sales,
                    COALESCE((
                        SELECT SUM(CASE WHEN sq.Status NOT IN ('Payment Verification','VOIDED','CANCELLED') THEN sq.Sale_Total ELSE 0 END)
                        FROM (
                            SELECT
                                s.Sale_ID,
                                s.Status,
                                CASE
                                    WHEN s.Status = 'EXCHANGED' THEN COALESCE((
                                        SELECT SUM(ad.Unit_Price * ad.Quantity)
                                        FROM activity_details ad
                                        JOIN activity a ON a.Activity_ID = ad.Activity_ID
                                        WHERE a.Activity_Type = 'EXCHANGE'
                                          AND a.Status = 'COMPLETED'
                                          AND a.Reference_ID = s.Sale_ID
                                        ORDER BY a.Activity_ID DESC
                                        LIMIT 1
                                    ), 0)
                                    + COALESCE((
                                        SELECT SUM(si2.Price * si2.Quantity)
                                        FROM sales_item si2
                                        WHERE si2.Sale_ID = s.Sale_ID
                                          AND si2.Status = 'SOLD'
                                    ), 0)
                                    WHEN EXISTS (SELECT 1 FROM sales_item si2 WHERE si2.Sale_ID = s.Sale_ID AND si2.Status = 'RETURNED')
                                    THEN COALESCE((
                                        SELECT SUM(si2.Price * si2.Quantity)
                                        FROM sales_item si2
                                        WHERE si2.Sale_ID = s.Sale_ID
                                          AND si2.Status = 'RETURNED'
                                    ), 0)
                                    ELSE s.Total
                                END AS Sale_Total
                            FROM sales s
                            WHERE $dateCondition
                        ) sq
                    ), 0)
                    + COALESCE((SELECT SUM(Exchange_Difference) FROM activity WHERE Activity_Type = 'EXCHANGE' AND $actDateCondition AND Status = 'COMPLETED'), 0) as Net_Sales,
                    COALESCE((
                        SELECT SUM(CASE WHEN sq.Status NOT IN ('Payment Verification','VOIDED','CANCELLED') THEN sq.Sale_Total ELSE 0 END)
                        FROM (
                            SELECT
                                s.Sale_ID,
                                s.Status,
                                CASE
                                    WHEN s.Status = 'EXCHANGED' THEN COALESCE((
                                        SELECT SUM(ad.Unit_Price * ad.Quantity)
                                        FROM activity_details ad
                                        JOIN activity a ON a.Activity_ID = ad.Activity_ID
                                        WHERE a.Activity_Type = 'EXCHANGE'
                                          AND a.Status = 'COMPLETED'
                                          AND a.Reference_ID = s.Sale_ID
                                        ORDER BY a.Activity_ID DESC
                                        LIMIT 1
                                    ), 0)
                                    + COALESCE((
                                        SELECT SUM(si2.Price * si2.Quantity)
                                        FROM sales_item si2
                                        WHERE si2.Sale_ID = s.Sale_ID
                                          AND si2.Status = 'SOLD'
                                    ), 0)
                                    WHEN EXISTS (SELECT 1 FROM sales_item si2 WHERE si2.Sale_ID = s.Sale_ID AND si2.Status = 'RETURNED')
                                    THEN COALESCE((
                                        SELECT SUM(si2.Price * si2.Quantity)
                                        FROM sales_item si2
                                        WHERE si2.Sale_ID = s.Sale_ID
                                          AND si2.Status = 'RETURNED'
                                    ), 0)
                                    ELSE s.Total
                                END AS Sale_Total
                            FROM sales s
                            WHERE $dateCondition
                        ) sq
                    ), 0)
                    + COALESCE((SELECT SUM(Exchange_Difference) FROM activity WHERE Activity_Type = 'EXCHANGE' AND $actDateCondition AND Status = 'COMPLETED'), 0) as Total_Sales,
                    COUNT(CASE WHEN Status = 'REFUNDED' OR Status = 'CANCELLED' OR Status = 'Cancelled' THEN 1 END) as Refund_Count,
                    SUM(CASE WHEN Status = 'REFUNDED' OR Status = 'CANCELLED' OR Status = 'Cancelled' THEN Subtotal ELSE 0 END) as Refund_Amount,
                    COUNT(CASE WHEN Status NOT IN ('VOIDED', 'Cancelled', 'CANCELLED', 'Payment Verification', 'Re-upload Proof of Payment') THEN Sale_ID END) as Total_Trans,
                    SUM(CASE WHEN is_Online = 'Yes' AND Status NOT IN ('VOIDED', 'Cancelled', 'CANCELLED', 'Payment Verification', 'Re-upload Proof of Payment') THEN 1 ELSE 0 END) as Total_Online,
                    SUM(CASE WHEN is_Online = 'No' AND Status NOT IN ('VOIDED', 'Cancelled', 'CANCELLED', 'Payment Verification', 'Re-upload Proof of Payment') THEN 1 ELSE 0 END) as Total_Walkin,
                    SUM(CASE WHEN Status NOT IN ('VOIDED', 'Cancelled', 'CANCELLED', 'Payment Verification', 'Re-upload Proof of Payment') THEN Subtotal - (SELECT SUM(si.Quantity * p.Cost_Price) FROM sales_item si JOIN products p ON (SELECT Product_ID FROM product_variants WHERE Variant_ID = si.Variant_ID) = p.Product_ID WHERE si.Sale_ID = sales.Sale_ID) ELSE 0 END) as Total_Profit
                FROM sales
                WHERE $dateCondition
            ";
            $metricsParams = [];
            if ($is_date_filter) {
                $metricsParams[':date_from'] = $date_from . ' 00:00:00';
                $metricsParams[':date_to'] = $date_to . ' 23:59:59';
            }
            $metricsStmt = $conn->prepare($metricsSql);
            $metricsStmt->execute($metricsParams);
            $metrics = $metricsStmt->fetch(PDO::FETCH_ASSOC);

            $summary['gross_sales'] = $metrics['Total_Sales'] ?? ($metrics['Net_Sales'] ?? 0);
            $summary['net_sales'] = $metrics['Net_Sales'] ?? 0;
            $summary['total_transactions'] = $metrics['Total_Trans'] ?? 0;
            $summary['total_online'] = $metrics['Total_Online'] ?? 0;
            $summary['total_walkin'] = $metrics['Total_Walkin'] ?? 0;
            $summary['refund_count'] = $metrics['Refund_Count'] ?? 0;
            $summary['refund_amount'] = $metrics['Refund_Amount'] ?? 0;
            $summary['total_profit'] = $metrics['Total_Profit'] ?? 0;

            // 4. Top 5 Selling Products
            $topDateCond = $is_date_filter ? "s.Sale_Date BETWEEN :date_from AND :date_to AND" : "";
            $topProductsSql = "
                SELECT p.Product_Name, SUM(si.Quantity) as Sold, SUM(si.Subtotal) as Revenue
                FROM sales s
                JOIN sales_item si ON s.Sale_ID = si.Sale_ID
                JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
                JOIN products p ON pv.Product_ID = p.Product_ID
                WHERE $topDateCond s.Status NOT IN ('VOIDED', 'Cancelled', 'CANCELLED', 'Payment Verification', 'Re-upload Proof of Payment')
                GROUP BY p.Product_ID
                ORDER BY Sold DESC
                LIMIT 5
            ";
            $topProductsStmt = $conn->prepare($topProductsSql);
            $topParams = [];
            if ($is_date_filter) {
                $topParams[':date_from'] = $date_from . ' 00:00:00';
                $topParams[':date_to'] = $date_to . ' 23:59:59';
            }
            $topProductsStmt->execute($topParams);
            $summary['top_products'] = $topProductsStmt->fetchAll(PDO::FETCH_ASSOC);

            // 5. Sales Trend (Growth Analysis)
            $trendDateCond = $is_date_filter ? "Sale_Date BETWEEN :date_from AND :date_to AND" : "";
            $trendActDateCond = $is_date_filter ? "Transaction_Date BETWEEN :date_from AND :date_to AND" : "";
            $trendSql = "
                SELECT Day, SUM(Total) AS Total FROM (
                    SELECT DATE(Sale_Date) as Day, Total FROM sales
                    WHERE $trendDateCond Status NOT IN ('VOIDED', 'Cancelled', 'CANCELLED', 'Payment Verification', 'Re-upload Proof of Payment')
                    UNION ALL
                    SELECT DATE(Transaction_Date) as Day, Exchange_Difference AS Total
                    FROM activity
                    WHERE $trendActDateCond Activity_Type = 'EXCHANGE' AND Status = 'COMPLETED'
                ) t
                GROUP BY Day
                ORDER BY Day ASC
            ";
            $trendStmt = $conn->prepare($trendSql);
            $trendParams = [];
            if ($is_date_filter) {
                $trendParams[':date_from'] = $date_from . ' 00:00:00';
                $trendParams[':date_to'] = $date_to . ' 23:59:59';
            }
            $trendStmt->execute($trendParams);
            $summary['trends'] = $trendStmt->fetchAll(PDO::FETCH_ASSOC);
            break;



        case 'product_sales':
            $reportTitle = 'Sales by Item & Profit';
            $reportDescription = 'Detailed profitability for every shoe variant';

            $whereConditions = ["1=1"];
            $params = [];
            if ($is_date_filter) {
                $whereConditions[] = "s.Sale_Date BETWEEN :date_from AND :date_to";
                $params[':date_from'] = $date_from . ' 00:00:00';
                $params[':date_to'] = $date_to . ' 23:59:59';
            }

            if ($category_filter) {
                $whereConditions[] = "p.Category_ID = :category";
                $params[':category'] = $category_filter;
            }

            if ($brand_filter) {
                $whereConditions[] = "p.Brand = :brand";
                $params[':brand'] = $brand_filter;
            }

            $sql = "
                SELECT 
                    p.Brand,
                    p.Product_Name,
                    cat.Category_Name,
                    pv.SKU,
                    CONCAT(sz.Size, ' ', sz.Size_Unit) as Size,
                    c.Color_Name,
                    SUM(si.Quantity) as Units_Sold,
                    p.Cost_Price,
                    si.Price as Selling_Price,
                    SUM(si.Subtotal) as Total_Revenue,
                    SUM((si.Price - p.Cost_Price) * si.Quantity) as Total_Profit,
                    ROUND((SUM((si.Price - p.Cost_Price) * si.Quantity) / SUM(si.Subtotal)) * 100, 2) as Profit_Margin
                FROM sales s
                INNER JOIN sales_item si ON s.Sale_ID = si.Sale_ID
                INNER JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
                INNER JOIN products p ON pv.Product_ID = p.Product_ID
                INNER JOIN category cat ON p.Category_ID = cat.Category_ID
                LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
                LEFT JOIN colors c ON pv.Color_ID = c.Color_ID
                WHERE " . implode(" AND ", $whereConditions) . "
                AND s.Status = 'COMPLETED'
                GROUP BY pv.Variant_ID
                ORDER BY Units_Sold DESC
            ";

            $stmt = $conn->prepare($sql);
            $stmt->execute($params);
            $allProductSalesData = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $summary['total_units'] = array_sum(array_column($allProductSalesData, 'Units_Sold'));
            $summary['total_revenue'] = array_sum(array_column($allProductSalesData, 'Total_Revenue'));
            $summary['total_profit'] = array_sum(array_column($allProductSalesData, 'Total_Profit'));
            $summary['avg_profit_margin'] = $summary['total_revenue'] > 0 ?
                ($summary['total_profit'] / $summary['total_revenue']) * 100 : 0;

            $totalRecords = count($allProductSalesData);
            $totalPages = $render_full_table ? 1 : max(1, ceil($totalRecords / $limit));
            $reportData = $render_full_table ? $allProductSalesData : array_slice($allProductSalesData, $offset, $limit);
            break;



        // Consolidated into Sales Dashboard




        case 'purchase_orders':
            $reportTitle = 'Purchase Orders Report';
            $reportDescription = 'Supplier orders and delivery tracking';

            $whereConditions = ["1=1"];
            $params = [];
            if ($is_date_filter) {
                $whereConditions[] = "po.Order_Date BETWEEN :date_from AND :date_to";
                $params[':date_from'] = $date_from . ' 00:00:00';
                $params[':date_to'] = $date_to . ' 23:59:59';
            }

            $sql = "
                SELECT 
                    po.PO_Number,
                    s.Supplier_Name,
                    DATE_FORMAT(po.Order_Date, '%Y-%m-%d') as Order_Date,
                    DATE_FORMAT(po.Expected_Date, '%Y-%m-%d') as Expected_Delivery,
                    DATE_FORMAT(po.Received_Date, '%Y-%m-%d') as Actual_Delivery,
                    po.Total_Cost as Subtotal,
                    po.Status,
                    'PAID' as Payment_Status,
                    CONCAT(u.First_Name, ' ', u.Last_Name) as Ordered_By,
                    1 as Total_Items,
                    po.Quantity_Ordered as Total_Quantity
                    COALESCE(td.Quantity, vsi.Quantity) AS Qty_Changed,
po.Quantity_Ordered AS PO_Qty_Ordered,
td.Previous_Stock,
td.New_Stock,
                FROM purchase_orders po
                LEFT JOIN users u ON po.User_ID = u.User_ID
                LEFT JOIN supplier s ON po.Supplier_ID = s.Supplier_ID
                WHERE " . implode(" AND ", $whereConditions) . "
                ORDER BY po.Order_Date DESC
            ";

            $stmt = $conn->prepare($sql);
            $stmt->execute($params);
            $allPOData = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $summary['total_orders'] = count($allPOData);
            $summary['subtotal'] = array_sum(array_column($allPOData, 'Subtotal'));
            $summary['pending'] = count(array_filter($allPOData, function ($item) {
                return $item['Status'] == 'PENDING';
            }));
            $summary['delivered'] = count(array_filter($allPOData, function ($item) {
                return $item['Status'] == 'RECEIVED';
            }));
            $summary['cancelled'] = count(array_filter($allPOData, function ($item) {
                return $item['Status'] == 'CANCELLED';
            }));
            $summary['total_items'] = array_sum(array_column($allPOData, 'Total_Quantity'));

            $totalRecords = count($allPOData);
            $totalPages = $render_full_table ? 1 : max(1, ceil($totalRecords / $limit));
            $reportData = $render_full_table ? $allPOData : array_slice($allPOData, $offset, $limit);
            break;

        case 'x_read':
            $reportTitle = 'Shift Report';
            $reportDescription = $Role === 'CASHIER'
                ? 'All transactions processed by you, including walk-in and online customer orders.'
                : 'Sales for the current cashier shift';

            if ($Role === 'CASHIER') {
                // Filter by Handled_Date if order was handled, otherwise by Sale_Date if created by this user
                $dateClause = " AND (
                    (s.Handled_By IS NOT NULL AND DATE(s.Handled_Date) = CURDATE()) OR
                    (s.Handled_By IS NULL AND s.User_ID = :cashier_id AND DATE(s.Sale_Date) = CURDATE())
                ) ";
                $channelClause = '';
                $countParams = [':cashier_id' => $User_id];

                if ($is_date_filter) {
                    $dateClause = " AND (
                        (s.Handled_By IS NOT NULL AND s.Handled_Date BETWEEN :date_from AND :date_to) OR
                        (s.Handled_By IS NULL AND s.User_ID = :cashier_id AND s.Sale_Date BETWEEN :date_from AND :date_to)
                    ) ";
                    $countParams[':date_from'] = $date_from . ' 00:00:00';
                    $countParams[':date_to'] = $date_to . ' 23:59:59';
                }

                if ($channel_filter === 'walk_in') {
                    $channelClause = " AND s.is_Online = 'No' ";
                } elseif ($channel_filter === 'online') {
                    $channelClause = " AND s.is_Online = 'Yes' ";
                }

                $countSql = "
                    SELECT COUNT(*)
                    FROM sales s
                    WHERE (s.Handled_By = :cashier_id OR (s.Handled_By IS NULL AND s.User_ID = :cashier_id))
                    $dateClause
                    $channelClause
                ";
                $countStmt = $conn->prepare($countSql);
                $countStmt->execute($countParams);
                $totalRecords = (int) $countStmt->fetchColumn();
                $totalPages = max(1, (int) ceil($totalRecords / $limit));

                $sql = "
                    SELECT
                        s.Sale_ID,
                        s.Transaction_Number,
                        DATE_FORMAT(s.Sale_Date, '%Y-%m-%d %h:%i %p') AS Sale_Date,
                        COALESCE(
                            NULLIF(TRIM(c.FB_Name), ''),
                            NULLIF(TRIM(CONCAT_WS(' ', c.First_Name, c.Last_Name)), ''),
                            NULLIF(TRIM(c.Full_Name), ''),
                            'Walk-in Customer'
                        ) AS Customer_Name,
                        s.is_Online,
                        s.Payment_Method,
                        s.Total,
                        s.Subtotal,
                        s.Discount_Amount,
                        CASE WHEN s.Status = 'VOIDED' THEN 'VOID TRANSACTION' ELSE s.Status END AS Status,
                        COALESCE(CONCAT(h.First_Name, ' ', h.Last_Name), CONCAT(u.First_Name, ' ', u.Last_Name), 'Unassigned') AS Cashier,
                        (SELECT COUNT(*) FROM sales_item WHERE Sale_ID = s.Sale_ID) AS Total_Items
                    FROM sales s
                    LEFT JOIN users h ON s.Handled_By = h.User_ID
                    LEFT JOIN users u ON s.User_ID = u.User_ID
                    LEFT JOIN customer c ON s.Customer_ID = c.Customer_ID
                    WHERE (s.Handled_By = :cashier_id OR (s.Handled_By IS NULL AND s.User_ID = :cashier_id))
                    $dateClause
                    $channelClause
                    ORDER BY IF(s.Handled_By IS NOT NULL, s.Handled_Date, s.Sale_Date) DESC
                    " . (!$render_full_table ? "LIMIT :limit OFFSET :offset" : "") . "
                ";

                $stmt = $conn->prepare($sql);
                $stmt->bindValue(':cashier_id', $User_id, PDO::PARAM_INT);
                if ($is_date_filter) {
                    $stmt->bindValue(':date_from', $date_from . ' 00:00:00');
                    $stmt->bindValue(':date_to', $date_to . ' 23:59:59');
                }
                if (!$render_full_table) {
                    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
                    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
                }
                $stmt->execute();
                $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);

                $summary['total_transactions'] = count($reportData);
                $summary['total_sales'] = array_sum(array_map(fn($row) => (float) ($row['Total'] ?? 0), $reportData));
                $summary['trans_count'] = $summary['total_transactions'];
                $summary['walkin_count'] = count(array_filter($reportData, fn($row) => strtoupper(trim((string) ($row['is_Online'] ?? 'No'))) === 'NO'));
                $summary['online_count'] = count(array_filter($reportData, fn($row) => strtoupper(trim((string) ($row['is_Online'] ?? 'No'))) === 'YES'));
                $summary['total_items'] = array_sum(array_map(fn($row) => (int) ($row['Total_Items'] ?? 0), $reportData));
                $summary['payments'] = [];
                $summary['opening_balance'] = 0;
                $summary['total_refunds'] = 0;
                $summary['items_count'] = $summary['total_items'];
            } else {
                // Get current open drawer if no drawer_id specified
                $drawer_id = $_GET['drawer_id'] ?? null;
                if (!$drawer_id) {
                    $stmt = $conn->prepare("SELECT Drawer_ID FROM cash_drawer WHERE Status = 'OPEN' ORDER BY Opened_At DESC LIMIT 1");
                    $stmt->execute();
                    $drawer_id = $stmt->fetchColumn();
                }

                if ($drawer_id) {
                    $sql = "
                        SELECT 
                            cd.*, 
                            u.First_Name, u.Last_Name,
                            COALESCE((
                                SELECT SUM(CASE WHEN sq.Status NOT IN ('Payment Verification','VOIDED','CANCELLED') THEN sq.Sale_Total ELSE 0 END)
                                FROM (
                                    SELECT
                                        s.Sale_ID,
                                        s.Status,
                                        CASE
                                            WHEN s.Status = 'EXCHANGED' THEN COALESCE((
                                                SELECT SUM(ad.Unit_Price * ad.Quantity)
                                                FROM activity_details ad
                                                JOIN activity a ON a.Activity_ID = ad.Activity_ID
                                                WHERE a.Activity_Type = 'EXCHANGE'
                                                  AND a.Status = 'COMPLETED'
                                                  AND a.Reference_ID = s.Sale_ID
                                                ORDER BY a.Activity_ID DESC
                                                LIMIT 1
                                            ), 0)
                                            + COALESCE((
                                                SELECT SUM(si2.Price * si2.Quantity)
                                                FROM sales_item si2
                                                WHERE si2.Sale_ID = s.Sale_ID
                                                  AND si2.Status = 'SOLD'
                                            ), 0)
                                            WHEN EXISTS (SELECT 1 FROM sales_item si2 WHERE si2.Sale_ID = s.Sale_ID AND si2.Status = 'RETURNED')
                                            THEN COALESCE((
                                                SELECT SUM(si2.Price * si2.Quantity)
                                                FROM sales_item si2
                                                WHERE si2.Sale_ID = s.Sale_ID
                                                  AND si2.Status = 'RETURNED'
                                            ), 0)
                                            ELSE s.Total
                                        END AS Sale_Total
                                    FROM sales s
                                    WHERE s.Drawer_ID = cd.Drawer_ID
                                ) sq
                            ), 0)
                            + COALESCE((SELECT SUM(Exchange_Difference) FROM activity WHERE Activity_Type = 'EXCHANGE' AND JSON_UNQUOTE(JSON_EXTRACT(Notes, '$.drawer_id')) = cd.Drawer_ID AND Status = 'COMPLETED'), 0) as Total_Sales,
                            (SELECT COALESCE(ABS(SUM(CASE WHEN Exchange_Difference < 0 THEN Exchange_Difference ELSE 0 END)), 0) FROM activity WHERE Activity_Type = 'EXCHANGE' AND JSON_UNQUOTE(JSON_EXTRACT(Notes, '$.drawer_id')) = cd.Drawer_ID AND Status = 'COMPLETED') as Total_Refunds,
                            (SELECT COUNT(*) FROM sales WHERE Drawer_ID = cd.Drawer_ID AND Status = 'COMPLETED')
                            + (SELECT COUNT(*) FROM activity WHERE Activity_Type = 'EXCHANGE' AND JSON_UNQUOTE(JSON_EXTRACT(Notes, '$.drawer_id')) = cd.Drawer_ID AND Status = 'COMPLETED') as Trans_Count,
                            (SELECT COALESCE(SUM(Quantity), 0) FROM sales_item si JOIN sales s ON si.Sale_ID = s.Sale_ID WHERE s.Drawer_ID = cd.Drawer_ID AND s.Status = 'COMPLETED')
                            + (SELECT COALESCE(SUM(ad.Quantity), 0) FROM activity_details ad JOIN activity a ON ad.Activity_ID = a.Activity_ID WHERE a.Activity_Type = 'EXCHANGE' AND JSON_UNQUOTE(JSON_EXTRACT(a.Notes, '$.drawer_id')) = cd.Drawer_ID AND a.Status = 'COMPLETED') as Items_Count
                        FROM cash_drawer cd
                        JOIN users u ON cd.User_ID = u.User_ID
                        WHERE cd.Drawer_ID = ?
                    ";
                    $stmt = $conn->prepare($sql);
                    $stmt->execute([$drawer_id]);
                    $drawer = $stmt->fetch(PDO::FETCH_ASSOC);

                    if ($drawer) {
                        $reportData = [$drawer];
                        $summary['opening_balance'] = $drawer['Opening_Balance'];
                        $summary['total_sales'] = $drawer['Total_Sales'] ?? 0;
                        $summary['total_refunds'] = $drawer['Total_Refunds'] ?? 0;
                        $summary['trans_count'] = $drawer['Trans_Count'] ?? 0;
                        $summary['items_count'] = $drawer['Items_Count'] ?? 0;

                        // Payment breakdown — for exchanges, only count the actual cash movement (Exchange_Difference)
                        $stmt = $conn->prepare("SELECT Payment_Method, SUM(TotalAmount) AS Total FROM (
                                SELECT Payment_Method, Total AS TotalAmount FROM sales
                                WHERE Drawer_ID = ? AND Status = 'COMPLETED'
                                UNION ALL
                                SELECT JSON_UNQUOTE(JSON_EXTRACT(Notes, '$.payment_method')) AS Payment_Method,
                                       GREATEST(0.00, Exchange_Difference) AS TotalAmount
                                FROM activity
                                WHERE Activity_Type = 'EXCHANGE' AND JSON_UNQUOTE(JSON_EXTRACT(Notes, '$.drawer_id')) = ? AND Status = 'COMPLETED'
                            ) t
                            GROUP BY Payment_Method");
                        $stmt->execute([$drawer_id, $drawer_id]);
                        $summary['payments'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    }
                } else {
                    $error_msg = "No active shift found.";
                }
            }
            break;

        case 'z_read':
            $reportTitle = 'Closing Report';
            $reportDescription = 'Final summary for day-end reconciliation';

            $target_date = $_GET['date'] ?? date('Y-m-d');

            // Check if Z-Read already exists for this date
            try {
                $stmt = $conn->prepare("SELECT * FROM z_reads WHERE Date = ?");
                $stmt->execute([$target_date]);
                $existing_z = $stmt->fetch(PDO::FETCH_ASSOC);
            } catch (PDOException $e) {
                if (stripos($e->getMessage(), 'z_reads') !== false) {
                    $existing_z = false;
                } else {
                    throw $e;
                }
            }

            if ($existing_z) {
                $reportData = [$existing_z];
                $summary = $existing_z;
            } else {
                // Aggregate from sales for the date - Using same logic as sales.php metrics
                $sql = "
                    SELECT
                        (SELECT COUNT(*) FROM sales WHERE DATE(Sale_Date) = :date AND STATUS = 'COMPLETED')
                        + (SELECT COUNT(*) FROM activity WHERE Activity_Type = 'EXCHANGE' AND DATE(Transaction_Date) = :date AND Status = 'COMPLETED') as Trans_Count,
                        COALESCE((
                            SELECT SUM(CASE WHEN sq.Status NOT IN ('Payment Verification','VOIDED','CANCELLED') THEN sq.Sale_Total ELSE 0 END)
                            FROM (
                                SELECT
                                    s.Sale_ID,
                                    s.Status,
                                    CASE
                                        WHEN s.Status = 'EXCHANGED' THEN COALESCE((
                                            SELECT SUM(ad.Unit_Price * ad.Quantity)
                                            FROM activity_details ad
                                            JOIN activity a ON a.Activity_ID = ad.Activity_ID
                                            WHERE a.Activity_Type = 'EXCHANGE'
                                              AND a.Status = 'COMPLETED'
                                              AND a.Reference_ID = s.Sale_ID
                                            ORDER BY a.Activity_ID DESC
                                            LIMIT 1
                                        ), 0)
                                        + COALESCE((
                                            SELECT SUM(si2.Price * si2.Quantity)
                                            FROM sales_item si2
                                            WHERE si2.Sale_ID = s.Sale_ID
                                              AND si2.Status = 'SOLD'
                                        ), 0)
                                        WHEN EXISTS (SELECT 1 FROM sales_item si2 WHERE si2.Sale_ID = s.Sale_ID AND si2.Status = 'RETURNED')
                                        THEN COALESCE((
                                            SELECT SUM(si2.Price * si2.Quantity)
                                            FROM sales_item si2
                                            WHERE si2.Sale_ID = s.Sale_ID
                                              AND si2.Status = 'RETURNED'
                                        ), 0)
                                        ELSE s.Total
                                    END AS Sale_Total
                                FROM sales s
                                WHERE DATE(s.Sale_Date) = :date
                            ) sq
                        ), 0)
                        + COALESCE((SELECT SUM(Exchange_Difference) FROM activity WHERE Activity_Type = 'EXCHANGE' AND DATE(Transaction_Date) = :date AND Status = 'COMPLETED'), 0) as Total_Sales,
                        0 as Total_VAT,
                        (SELECT COALESCE(SUM(Discount_Amount), 0) FROM sales WHERE DATE(Sale_Date) = :date AND STATUS = 'COMPLETED') as Total_Discounts,
                        COALESCE(ABS((SELECT COALESCE(SUM(CASE WHEN Exchange_Difference < 0 THEN Exchange_Difference ELSE 0 END), 0) FROM activity WHERE Activity_Type = 'EXCHANGE' AND DATE(Transaction_Date) = :date AND Status = 'COMPLETED')), 0) as Total_Returns,
                        COALESCE((
                            SELECT SUM(CASE WHEN sq.Status NOT IN ('Payment Verification','VOIDED','CANCELLED') THEN sq.Sale_Total ELSE 0 END)
                            FROM (
                                SELECT
                                    s.Sale_ID,
                                    s.Status,
                                    CASE
                                        WHEN s.Status = 'EXCHANGED' THEN COALESCE((
                                            SELECT SUM(ad.Unit_Price * ad.Quantity)
                                            FROM activity_details ad
                                            JOIN activity a ON a.Activity_ID = ad.Activity_ID
                                            WHERE a.Activity_Type = 'EXCHANGE'
                                              AND a.Status = 'COMPLETED'
                                              AND a.Reference_ID = s.Sale_ID
                                            ORDER BY a.Activity_ID DESC
                                            LIMIT 1
                                        ), 0)
                                        + COALESCE((
                                            SELECT SUM(si2.Price * si2.Quantity)
                                            FROM sales_item si2
                                            WHERE si2.Sale_ID = s.Sale_ID
                                              AND si2.Status = 'SOLD'
                                        ), 0)
                                        WHEN EXISTS (SELECT 1 FROM sales_item si2 WHERE si2.Sale_ID = s.Sale_ID AND si2.Status = 'RETURNED')
                                        THEN COALESCE((
                                            SELECT SUM(si2.Price * si2.Quantity)
                                            FROM sales_item si2
                                            WHERE si2.Sale_ID = s.Sale_ID
                                              AND si2.Status = 'RETURNED'
                                        ), 0)
                                        ELSE s.Total
                                    END AS Sale_Total
                                FROM sales s
                                WHERE DATE(s.Sale_Date) = :date
                            ) sq
                        ), 0)
                        + COALESCE((SELECT SUM(Exchange_Difference) FROM activity WHERE Activity_Type = 'EXCHANGE' AND DATE(Transaction_Date) = :date AND Status = 'COMPLETED'), 0) as Net_Sales
                    ";
                $stmt = $conn->prepare($sql);
                $stmt->execute([':date' => $target_date]);
                $summary = $stmt->fetch(PDO::FETCH_ASSOC);

                // Get Items count
                $itemsStmt = $conn->prepare("SELECT SUM(si.Quantity) FROM sales_item si JOIN sales s ON si.Sale_ID = s.Sale_ID WHERE DATE(s.Sale_Date) = ? AND s.Status = 'COMPLETED'");
                $itemsStmt->execute([$target_date]);
                $items_sold = $itemsStmt->fetchColumn() ?: 0;

                // Build a reportData row for the table display (pending z-read)
                $reportData = [
                    array_merge($summary ?? [], [
                        'Date' => $target_date,
                        'Total_Discounts' => $summary['Total_Discounts'] ?? 0,
                        'Total_Returns' => $summary['Total_Returns'] ?? 0,
                        'Items_Sold' => $items_sold,
                        'Transactions_Count' => $summary['Trans_Count'] ?? 0,
                        'Generated_At' => null,
                    ])
                ];
            }
            break;

        case 'stock_performance':
            $reportTitle = 'Inventory Health';
            $reportDescription = 'Analysis of movement, age, and stock levels';

            $whereConditions = ["1=1"];
            $params = [];
            if ($brand_filter) {
                $whereConditions[] = "p.Brand = :brand";
                $params[':brand'] = $brand_filter;
            }
            if ($category_filter) {
                $whereConditions[] = "p.Category_ID = :category";
                $params[':category'] = $category_filter;
            }

            $dateJoinCond = "";
            if ($is_date_filter) {
                $dateJoinCond = " AND s.Sale_Date BETWEEN :date_from AND :date_to";
                $params[':date_from'] = $date_from . ' 00:00:00';
                $params[':date_to'] = $date_to . ' 23:59:59';
            }

            $sql = "
                SELECT 
                    p.Product_ID,
                    p.Brand, p.Product_Name, pv.SKU, pv.Variant_ID,
                    sz.Size, sz.Size_Unit, cl.Color_Name,
                    c.Category_Name,
                    COALESCE(SUM(si.Quantity), 0) as Units_Sold,
                    COALESCE(i.Quantity_In_Stock, 0) as Current_Stock,
                    ROUND(COALESCE(SUM(si.Quantity), 0) / NULLIF(COALESCE(SUM(si.Quantity), 0) + COALESCE(i.Quantity_In_Stock, 0), 0) * 100, 2) as Sell_Through_Rate,
                    DATEDIFF(NOW(), i.Last_Updated) as Days_In_Stock,
                    MAX(s.Sale_Date) as Last_Sale_Date
                FROM product_variants pv
                JOIN products p ON pv.Product_ID = p.Product_ID
                LEFT JOIN category c ON p.Category_ID = c.Category_ID
                LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
                LEFT JOIN colors cl ON pv.Color_ID = cl.Color_ID
                LEFT JOIN sales_item si ON pv.Variant_ID = si.Variant_ID
                LEFT JOIN sales s ON si.Sale_ID = s.Sale_ID AND s.Status = 'COMPLETED' {$dateJoinCond}
                LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
                WHERE " . implode(" AND ", $whereConditions) . "
                GROUP BY pv.Variant_ID
                ORDER BY p.Brand, p.Product_Name, pv.SKU
            ";
            $stmt = $conn->prepare($sql);
            $stmt->execute($params);
            $allStockPerf = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Batch fetch all stock movements for these variants
            $variantIds = array_column($allStockPerf, 'Variant_ID');
            $movementsByVariant = [];

            if (!empty($variantIds)) {
                $inPlaceholders = implode(',', array_fill(0, count($variantIds), '?'));

                // 1. Fetch from activity_details & activity
                $actDateCond = "";
                $actParams = $variantIds;
                if ($is_date_filter) {
                    $actDateCond = " AND t.Transaction_Date BETWEEN ? AND ?";
                    $actParams[] = $date_from . ' 00:00:00';
                    $actParams[] = $date_to . ' 23:59:59';
                }

                $smSql = "
                    SELECT 
                        td.Detail_ID,
                        td.Variant_ID,
                        td.Quantity,
                        td.Previous_Stock,
                        td.New_Stock,
                        td.Unit_Price,
                        t.Activity_ID,
                        t.Transaction_Date AS Entry_Date,
                        t.Activity_Number AS Reference_Number,
                        t.Activity_Type,
                        t.Status,
                        t.Notes,
                        COALESCE(CONCAT(u.First_Name, ' ', u.Last_Name), t.Processed_By, 'System') AS Processed_By
                    FROM activity_details td
                    JOIN activity t ON td.Activity_ID = t.Activity_ID
                    LEFT JOIN users u ON t.Processed_By = u.User_ID
                    WHERE td.Variant_ID IN ($inPlaceholders) {$actDateCond}
                    ORDER BY t.Transaction_Date DESC, td.Detail_ID DESC
                ";
                $stmtSm = $conn->prepare($smSql);
                $stmtSm->execute($actParams);
                $rawMovements = $stmtSm->fetchAll(PDO::FETCH_ASSOC);

                // 2. Fetch from activity_details (multi-variant RTV) and legacy rtv_records
                $rtvDateCondAd = "";
                $rtvDateCondR = "";
                $dateParams = [];
                if ($is_date_filter) {
                    $rtvDateCondAd = " AND r.Created_At BETWEEN ? AND ?";
                    $rtvDateCondR = " AND r.Created_At BETWEEN ? AND ?";
                    $dateParams = [$date_from . ' 00:00:00', $date_to . ' 23:59:59'];
                }
                $rtvParams = array_merge($variantIds, $dateParams, $variantIds, $dateParams);

                $rtvSql = "
                    (SELECT 
                        ad.Detail_ID AS Detail_ID,
                        ad.Variant_ID,
                        ad.Quantity,
                        ad.Previous_Stock AS Previous_Stock,
                        ad.New_Stock AS New_Stock,
                        COALESCE(ad.Unit_Price, p.Cost_Price, 0) AS Unit_Price,
                        r.rtv_id AS Activity_ID,
                        r.Created_At AS Entry_Date,
                        CONCAT('RTV-', r.rtv_id) AS Reference_Number,
                        'RTV' AS Activity_Type,
                        r.Status,
                        r.Reason AS Notes,
                        COALESCE(r.Processor, 'Unknown') AS Processed_By
                    FROM activity_details ad
                    JOIN rtv_records r ON ad.rtv_ID = r.rtv_id
                    LEFT JOIN product_variants pv ON ad.Variant_ID = pv.Variant_ID
                    LEFT JOIN products p ON pv.Product_ID = p.Product_ID
                    WHERE ad.Variant_ID IN ($inPlaceholders) {$rtvDateCondAd})
                    UNION ALL
                    (SELECT 
                        r.rtv_id AS Detail_ID,
                        r.Variant_ID,
                        r.Quantity,
                        NULL AS Previous_Stock,
                        NULL AS New_Stock,
                        COALESCE(p.Cost_Price, 0) AS Unit_Price,
                        r.rtv_id AS Activity_ID,
                        r.Created_At AS Entry_Date,
                        CONCAT('RTV-', r.rtv_id) AS Reference_Number,
                        'RTV' AS Activity_Type,
                        r.Status,
                        r.Reason AS Notes,
                        COALESCE(r.Processor, 'Unknown') AS Processed_By
                    FROM rtv_records r
                    LEFT JOIN product_variants pv ON r.Variant_ID = pv.Variant_ID
                    LEFT JOIN products p ON pv.Product_ID = p.Product_ID
                    WHERE r.Variant_ID IN ($inPlaceholders) {$rtvDateCondR}
                      AND NOT EXISTS (SELECT 1 FROM activity_details ad2 WHERE ad2.rtv_ID = r.rtv_id)
                    )
                    ORDER BY Entry_Date DESC
                ";
                $stmtRtv = $conn->prepare($rtvSql);
                $stmtRtv->execute($rtvParams);
                $rawRtv = $stmtRtv->fetchAll(PDO::FETCH_ASSOC);

                $combinedMovements = array_merge($rawMovements, $rawRtv);
                usort($combinedMovements, function ($a, $b) {
                    return strtotime($b['Entry_Date']) <=> strtotime($a['Entry_Date']);
                });

                foreach ($combinedMovements as $mv) {
                    $movementsByVariant[$mv['Variant_ID']][] = $mv;
                }
            }

            $totalStockSum = 0;
            $totalInflowSum = 0;
            $totalOutflowSum = 0;
            $totalMovementsCount = 0;

            foreach ($allStockPerf as &$item) {
                $item['Movements'] = $movementsByVariant[$item['Variant_ID']] ?? [];
                $item['Movement_Count'] = count($item['Movements']);
                $totalMovementsCount += $item['Movement_Count'];
                $totalStockSum += (int) ($item['Current_Stock'] ?? 0);

                $totIn = 0;
                $totOut = 0;
                foreach ($item['Movements'] as $mv) {
                    $type = strtoupper(trim($mv['Activity_Type'] ?? ''));
                    $qty = (int) ($mv['Quantity'] ?? 0);
                    $prev = $mv['Previous_Stock'];
                    $next = $mv['New_Stock'];

                    if ($prev !== null && $next !== null) {
                        $diff = $next - $prev;
                        if ($diff > 0)
                            $totIn += $diff;
                        else
                            $totOut += abs($diff);
                    } else {
                        if (in_array($type, ['SALE', 'RTV', 'RETURN_SUPPLIER'])) {
                            $totOut += abs($qty);
                        } else {
                            $totIn += abs($qty);
                        }
                    }
                }
                $item['Total_Inflow'] = $totIn;
                $item['Total_Outflow'] = $totOut;
                $totalInflowSum += $totIn;
                $totalOutflowSum += $totOut;

                // Determine Health Status
                $curStk = (int) ($item['Current_Stock'] ?? 0);
                $str = (float) ($item['Sell_Through_Rate'] ?? 0);
                $sold = (int) ($item['Units_Sold'] ?? 0);
                if ($curStk <= 0) {
                    $item['Health_Status'] = 'Out of Stock';
                    $item['Health_Badge'] = 'status-danger';
                } elseif ($str >= 35 || $sold >= 5) {
                    $item['Health_Status'] = 'Fast Moving';
                    $item['Health_Badge'] = 'status-success';
                } elseif ($str < 10 || $sold <= 1) {
                    $item['Health_Status'] = 'Slow Moving';
                    $item['Health_Badge'] = 'status-warning';
                } else {
                    $item['Health_Status'] = 'Healthy';
                    $item['Health_Badge'] = 'status-info';
                }
            }
            unset($item);

            // Filter button counts
            $health_filter = $_GET['health_filter'] ?? 'all';
            $healthCounts = [
                'all' => count($allStockPerf),
                'slow' => count(array_filter($allStockPerf, fn($i) => in_array($i['Health_Status'], ['Slow Moving', 'Out of Stock']))),
                'fast' => count(array_filter($allStockPerf, fn($i) => $i['Health_Status'] === 'Fast Moving'))
            ];

            // Apply Health Filter if selected
            if ($health_filter === 'slow') {
                $allStockPerf = array_values(array_filter($allStockPerf, fn($i) => in_array($i['Health_Status'], ['Slow Moving', 'Out of Stock'])));
            } elseif ($health_filter === 'fast') {
                $allStockPerf = array_values(array_filter($allStockPerf, fn($i) => $i['Health_Status'] === 'Fast Moving'));
            }

            // Summary metrics removed per user request (empty summary for stock_performance)
            $totalRecords = count($allStockPerf);
            $totalPages = $render_full_table ? 1 : max(1, ceil($totalRecords / $limit));
            $reportData = $render_full_table ? $allStockPerf : array_slice($allStockPerf, $offset, $limit);
            break;

        case 'inventory_analytics':
        case 'stock_aging':
            // Merged into stock_performance
            break;

        case 'receiving_history':
            $reportTitle = 'Stock-In History';
            $reportDescription = 'Log of all inventory added to stock';

            $whereConditions = ["1=1"];
            $params = [];
            if ($is_date_filter) {
                $whereConditions[] = "tr.Transaction_Date BETWEEN :date_from AND :date_to";
                $params[':date_from'] = $date_from . ' 00:00:00';
                $params[':date_to'] = $date_to . ' 23:59:59';
            }

            $sql = "
                SELECT 
                    tr.Transaction_Date,
                    tr.Activity_Number,
                    po.PO_Number,
                    p.Brand, p.Product_Name, pv.SKU,
                    td.Quantity as Received_Qty,
                    td.Unit_Price as Cost_Price,
                    (td.Quantity * td.Unit_Price) as Subtotal
                FROM activity_details td
                JOIN activity tr ON td.Activity_ID = tr.Activity_ID
                JOIN product_variants pv ON td.Variant_ID = pv.Variant_ID
                JOIN products p ON pv.Product_ID = p.Product_ID
                LEFT JOIN purchase_orders po ON tr.Reference_ID = po.Purchase_Order_ID AND tr.Activity_Type = 'PURCHASE'
                WHERE " . implode(" AND ", $whereConditions) . "
                ORDER BY tr.Transaction_Date DESC
            ";
            $stmt = $conn->prepare($sql);
            $stmt->execute($params);
            $allReceiving = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $totalRecords = count($allReceiving);
            $totalPages = $render_full_table ? 1 : max(1, ceil($totalRecords / $limit));
            $reportData = $render_full_table ? $allReceiving : array_slice($allReceiving, $offset, $limit);
            break;

        case 'stock_movement':
            $reportTitle = 'Inventory Movement';
            $reportDescription = 'Hierarchical view of product variants and their stock movements';
            $sm_type_filter = $_GET['sm_type'] ?? 'all';

            $whereConditions = ["1=1"];
            $params = [];
            if (!empty($brand_filter)) {
                $whereConditions[] = "p.Brand = :brand";
                $params[':brand'] = $brand_filter;
            }
            if (!empty($category_filter)) {
                $whereConditions[] = "p.Category_ID = :category";
                $params[':category'] = $category_filter;
            }

            $sql = "
                SELECT 
                    p.Product_ID,
                    p.Brand, p.Product_Name, pv.SKU, pv.Variant_ID,
                    sz.Size, sz.Size_Unit, cl.Color_Name,
                    c.Category_Name,
                    COALESCE(i.Quantity_In_Stock, 0) as Current_Stock
                FROM product_variants pv
                JOIN products p ON pv.Product_ID = p.Product_ID
                LEFT JOIN category c ON p.Category_ID = c.Category_ID
                LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
                LEFT JOIN colors cl ON pv.Color_ID = cl.Color_ID
                LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
                WHERE " . implode(" AND ", $whereConditions) . "
                ORDER BY p.Brand, p.Product_Name, pv.SKU
            ";
            $stmt = $conn->prepare($sql);
            $stmt->execute($params);
            $allVariants = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $variantIds = array_column($allVariants, 'Variant_ID');
            $movementsByVariant = [];

            if (!empty($variantIds)) {
                $inPlaceholders = implode(',', array_fill(0, count($variantIds), '?'));

                $actConditions = ["td.Variant_ID IN ($inPlaceholders)"];
                $actParams = $variantIds;
                if ($is_date_filter) {
                    $actConditions[] = "t.Transaction_Date BETWEEN ? AND ?";
                    $actParams[] = $date_from . ' 00:00:00';
                    $actParams[] = $date_to . ' 23:59:59';
                }
                if ($sm_type_filter !== 'all' && strtoupper($sm_type_filter) !== 'RTV') {
                    $actConditions[] = "t.Activity_Type = ?";
                    $actParams[] = strtoupper($sm_type_filter);
                }

                $smSql = "
                    SELECT 
                        td.Detail_ID,
                        td.Variant_ID,
                        td.Quantity,
                        td.Previous_Stock,
                        td.New_Stock,
                        td.Unit_Price,
                        t.Activity_ID,
                        t.Transaction_Date AS Entry_Date,
                        t.Activity_Number AS Reference_Number,
                        t.Activity_Type,
                        t.Status,
                        t.Notes,
                        COALESCE(CONCAT(u.First_Name, ' ', u.Last_Name), t.Processed_By, 'System') AS Processed_By
                    FROM activity_details td
                    JOIN activity t ON td.Activity_ID = t.Activity_ID
                    LEFT JOIN users u ON t.Processed_By = u.User_ID
                    WHERE " . implode(" AND ", $actConditions) . "
                    ORDER BY t.Transaction_Date DESC, td.Detail_ID DESC
                ";
                $stmtSm = $conn->prepare($smSql);
                $stmtSm->execute($actParams);
                $rawMovements = $stmtSm->fetchAll(PDO::FETCH_ASSOC);

                $rawRtv = [];
                if ($sm_type_filter === 'all' || strtoupper($sm_type_filter) === 'RTV') {
                    $rtvDateCondAd = "";
                    $rtvDateCondR = "";
                    $dateParams = [];
                    if ($is_date_filter) {
                        $rtvDateCondAd = " AND r.Created_At BETWEEN ? AND ?";
                        $rtvDateCondR = " AND r.Created_At BETWEEN ? AND ?";
                        $dateParams = [$date_from . ' 00:00:00', $date_to . ' 23:59:59'];
                    }
                    $rtvParams = array_merge($variantIds, $dateParams, $variantIds, $dateParams);

                    $rtvSql = "
                        (SELECT 
                            ad.Detail_ID AS Detail_ID,
                            ad.Variant_ID,
                            ad.Quantity,
                            ad.Previous_Stock AS Previous_Stock,
                            ad.New_Stock AS New_Stock,
                            COALESCE(ad.Unit_Price, p.Cost_Price, 0) AS Unit_Price,
                            r.rtv_id AS Activity_ID,
                            r.Created_At AS Entry_Date,
                            CONCAT('RTV-', r.rtv_id) AS Reference_Number,
                            'RTV' AS Activity_Type,
                            r.Status,
                            r.Reason AS Notes,
                            COALESCE(r.Processor, 'Unknown') AS Processed_By
                        FROM activity_details ad
                        JOIN rtv_records r ON ad.rtv_ID = r.rtv_id
                        LEFT JOIN product_variants pv ON ad.Variant_ID = pv.Variant_ID
                        LEFT JOIN products p ON pv.Product_ID = p.Product_ID
                        WHERE ad.Variant_ID IN ($inPlaceholders) {$rtvDateCondAd})
                        UNION ALL
                        (SELECT 
                            r.rtv_id AS Detail_ID,
                            r.Variant_ID,
                            r.Quantity,
                            NULL AS Previous_Stock,
                            NULL AS New_Stock,
                            COALESCE(p.Cost_Price, 0) AS Unit_Price,
                            r.rtv_id AS Activity_ID,
                            r.Created_At AS Entry_Date,
                            CONCAT('RTV-', r.rtv_id) AS Reference_Number,
                            'RTV' AS Activity_Type,
                            r.Status,
                            r.Reason AS Notes,
                            COALESCE(r.Processor, 'Unknown') AS Processed_By
                        FROM rtv_records r
                        LEFT JOIN product_variants pv ON r.Variant_ID = pv.Variant_ID
                        LEFT JOIN products p ON pv.Product_ID = p.Product_ID
                        WHERE r.Variant_ID IN ($inPlaceholders) {$rtvDateCondR}
                          AND NOT EXISTS (SELECT 1 FROM activity_details ad2 WHERE ad2.rtv_ID = r.rtv_id)
                        )
                        ORDER BY Entry_Date DESC
                    ";
                    $stmtRtv = $conn->prepare($rtvSql);
                    $stmtRtv->execute($rtvParams);
                    $rawRtv = $stmtRtv->fetchAll(PDO::FETCH_ASSOC);
                }

                $combinedMovements = array_merge($rawMovements, $rawRtv);
                usort($combinedMovements, function ($a, $b) {
                    return strtotime($b['Entry_Date']) <=> strtotime($a['Entry_Date']);
                });

                foreach ($combinedMovements as $mv) {
                    $movementsByVariant[$mv['Variant_ID']][] = $mv;
                }
            }

            foreach ($allVariants as &$item) {
                $item['Movements'] = $movementsByVariant[$item['Variant_ID']] ?? [];
                $item['Movement_Count'] = count($item['Movements']);

                $totIn = 0;
                $totOut = 0;
                foreach ($item['Movements'] as $mv) {
                    $type = strtoupper(trim($mv['Activity_Type'] ?? ''));
                    $qty = (int) ($mv['Quantity'] ?? 0);
                    $prev = $mv['Previous_Stock'];
                    $next = $mv['New_Stock'];

                    if ($prev !== null && $next !== null) {
                        $diff = $next - $prev;
                        if ($diff > 0)
                            $totIn += $diff;
                        else
                            $totOut += abs($diff);
                    } else {
                        if (in_array($type, ['SALE', 'RTV', 'RETURN_SUPPLIER'])) {
                            $totOut += abs($qty);
                        } else {
                            $totIn += abs($qty);
                        }
                    }
                }
                $item['Total_Inflow'] = $totIn;
                $item['Total_Outflow'] = $totOut;
            }
            unset($item);

            // If a specific movement type filter was applied, filter variants that have movements
            if ($sm_type_filter !== 'all') {
                $allVariants = array_values(array_filter($allVariants, fn($v) => $v['Movement_Count'] > 0));
            }

            $totalRecords = count($allVariants);
            $totalPages = $render_full_table ? 1 : max(1, ceil($totalRecords / $limit));
            $reportData = $render_full_table ? $allVariants : array_slice($allVariants, $offset, $limit);
            break;

        case 'gross_profit':
        case 'sales_trends':
        case 'category_sales':
            // Redirect to Sales Dashboard
            header("Location: reports.php?report_type=sales_summary");
            exit;

        case 'audit_logs':
            $reportTitle = 'Audit History';
            $reportDescription = 'List of manual inventory counts and stock corrections';
            $activity_filter = $_GET['activity_filter'] ?? 'all';

            $whereConditions = ["1=1"];
            $params = [];
            if ($is_date_filter) {
                $whereConditions[] = "da.Audit_Date BETWEEN :date_from AND :date_to";
                $params[':date_from'] = $date_from;
                $params[':date_to'] = $date_to;
            }

            if (in_array($activity_filter, ['SOD', 'EOD'])) {
                $whereConditions[] = "da.Audit_Type = :audit_type";
                $params[':audit_type'] = $activity_filter;
            }

            $sql = "
                SELECT 
                    da.Audit_Date,
                    MAX(da.Audit_ID) AS Audit_ID,
                    GROUP_CONCAT(DISTINCT CONCAT(u1.First_Name, ' ', u1.Last_Name) SEPARATOR ', ') AS Initiator,
                    (SELECT COUNT(DISTINCT Variant_ID) FROM audit_details WHERE Audit_ID IN (SELECT Audit_ID FROM daily_audits WHERE Audit_Date = da.Audit_Date)) AS Total_Items,
                    (SELECT COALESCE(SUM(ABS(Variance)), 0) FROM audit_details WHERE Audit_ID IN (SELECT Audit_ID FROM daily_audits WHERE Audit_Date = da.Audit_Date)) AS Total_Variance,
                    CASE 
                        WHEN SUM(CASE WHEN da.Status = 'PENDING' THEN 1 ELSE 0 END) > 0 THEN 'PENDING'
                        ELSE 'APPROVED'
                    END AS Status
                FROM daily_audits da
                JOIN users u1 ON da.Initiated_By = u1.User_ID
                WHERE " . implode(" AND ", $whereConditions) . "
                GROUP BY da.Audit_Date
                ORDER BY da.Audit_Date DESC
            ";
            $stmt = $conn->prepare($sql);
            $stmt->execute($params);
            $allAuditLogs = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $totalRecords = count($allAuditLogs);
            $totalPages = $render_full_table ? 1 : max(1, ceil($totalRecords / $limit));
            $reportData = $render_full_table ? $allAuditLogs : array_slice($allAuditLogs, $offset, $limit);

            foreach ($reportData as $idx => $r) {
                try {
                    $detailStmt = $conn->prepare("SELECT ad.Detail_ID, ad.Audit_ID, ad.Variant_ID, ad.Expected_Qty, ad.Counted_Qty, ad.Variance, ad.Reason,
                        pv.SKU AS SKU, p.Product_Name AS Product_Name, p.Brand AS Brand,
                        sz.Size AS Size, sz.Size_Unit AS Size_Unit, cl.Color_Name AS Color_Name
                        FROM audit_details ad
                        LEFT JOIN product_variants pv ON ad.Variant_ID = pv.Variant_ID
                        LEFT JOIN products p ON pv.Product_ID = p.Product_ID
                        LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
                        LEFT JOIN colors cl ON pv.Color_ID = cl.Color_ID
                        WHERE ad.Audit_ID = ? ORDER BY ad.Detail_ID ASC");
                    $detailStmt->execute([$r['Audit_ID']]);
                    $reportData[$idx]['details'] = $detailStmt->fetchAll(PDO::FETCH_ASSOC);
                } catch (PDOException $e) {
                    $reportData[$idx]['details'] = [];
                }
            }
            break;

        case 'activity_logs':
            $reportTitle = 'Activity Logs';
            $reportDescription = 'Comprehensive track of all system activities and logs';
            $activity_filter = $_GET['activity_filter'] ?? 'all';
            $activityChartPeriod = $_GET['chart_period'] ?? 'month';
            if (!in_array($activityChartPeriod, ['year', 'month', 'day'], true)) {
                $activityChartPeriod = 'month';
            }
            $activityChartYear = (int) ($_GET['chart_year'] ?? date('Y'));
            if (!in_array($activityChartYear, [2025, 2026], true)) {
                $activityChartYear = 2026;
            }
            $activityChartMonth = (int) ($_GET['chart_month'] ?? date('n'));
            if ($activityChartMonth < 1 || $activityChartMonth > 12) {
                $activityChartMonth = 1;
            }

            // Non-admin roles may only view the activity sections assigned to them.
            $roleActivityFilters = $allowedActivityFilters[$Role] ?? [];
            if (!in_array($activity_filter, $roleActivityFilters, true)) {
                $activity_filter = 'all';
            }

            // Legacy alias support — old links using 'damaged' or 'stock_addition' still work
            if (in_array($activity_filter, ['damaged', 'stock_addition'])) {
                $activity_filter = 'stock_adjustment';
            }
            // Pagination Logic (Manual Array Slice or DB Pagination)
            $p = isset($_GET['p']) && (int) $_GET['p'] > 0 ? (int) $_GET['p'] : 1;
            $limit = 10; // Exactly 10 items per page as requested
            $offset = ($p - 1) * $limit;

            $date_cond = "1=1";
            $cart_date_cond = "1=1";
            if ($is_date_filter) {
                $date_cond = "t.Transaction_Date BETWEEN :date_from AND :date_to";
                $cart_date_cond = "cal.created_at BETWEEN :cart_date_from AND :cart_date_to";
            }

            $transactionSql = "
                SELECT
                    t.Activity_ID AS Entry_ID,
                    t.Activity_Number AS Activity_Number,
                    t.Transaction_Date AS Entry_Date,
                    COALESCE(s.Transaction_Number, t.Activity_Number) AS Reference_Number,
                    po.PO_Number AS PO_Number,
                    COALESCE(p.Brand, 'N/A') AS Brand,
                    COALESCE(p.Product_Name, 'N/A') AS Product_Name,
                    COALESCE(cat.Category_Name, 'N/A') AS Category_Name,
                    COALESCE(pv.SKU, 'N/A') AS SKU,
                    COALESCE(CONCAT(sz.Size, ' ', sz.Size_Unit), 'N/A') AS Size,
                    COALESCE(c.Color_Name, 'N/A') AS Color_Name,
                  COALESCE(td.Quantity, vsi.Quantity) AS Qty_Changed,
                    td.Previous_Stock,
                    td.New_Stock,
                    COALESCE(
                        CONCAT(u.First_Name, ' ', u.Last_Name),
                        CONCAT(su.First_Name, ' ', su.Last_Name),
                        CONCAT(pu.First_Name, ' ', pu.Last_Name),
                        t.Processed_By,
                        'Unknown'
                    ) AS Processed_By,
                    CASE WHEN t.Activity_Type = 'VOID' THEN 'VOIDED' ELSE t.Status END AS Status,
                    t.Activity_Type AS Activity_Type,
                    IF(t.Notes LIKE '%[DAMAGED PRODUCT]%', 'YES', 'NO') AS Is_Damaged,
                    t.Notes,
                    t.Exchange_Difference AS Exchange_Difference,
                    COALESCE(orig.Total, co.Total_Amount) AS Void_Value,
                    t.Reference_ID AS Reference_ID,
                    po.Quantity_Ordered AS PO_Qty_Ordered,
po.Quantity_Received AS PO_Qty_Received,
                    orig.Transaction_Number AS Related_Sale_Number,
                    t.is_Online AS is_Online,
                    t.Rider_Name AS Rider_Name,
                    s.Sale_ID AS Sale_ID,
                    s.Payment_Method AS Payment_Method,
                    s.Reference_Number AS Payment_Reference,
                    'TRANSACTION' AS Source,
                   COALESCE(si.Price, vsi.Price, p.Selling_Price) AS Selling_Price,
                    COALESCE(s.Discount_Amount, 0) AS Discount_Amount,
                    COALESCE(td.Unit_Price, p.Cost_Price) AS Cost_Price,
                    ((COALESCE(si.Price, p.Selling_Price) - COALESCE(td.Unit_Price, p.Cost_Price)) * ABS(td.Quantity)) AS Profit,
                    (COALESCE(si.Price, p.Selling_Price) * ABS(td.Quantity)) AS Revenue,
                    ((COALESCE(si.Price, p.Selling_Price) * ABS(td.Quantity)) - COALESCE(s.Discount_Amount, 0)) AS Total_Amount
               FROM `activity` t
LEFT JOIN users u ON t.Processed_By = u.User_ID
LEFT JOIN activity_details td ON t.Activity_ID = td.Activity_ID
LEFT JOIN sales_item vsi ON t.Activity_Type = 'VOID' AND t.Reference_ID = vsi.Sale_ID
LEFT JOIN product_variants pv ON pv.Variant_ID = COALESCE(td.Variant_ID, vsi.Variant_ID)
LEFT JOIN products p ON pv.Product_ID = p.Product_ID
LEFT JOIN category cat ON p.Category_ID = cat.Category_ID
LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
LEFT JOIN colors c ON pv.Color_ID = c.Color_ID
LEFT JOIN sales s ON (t.Activity_Type = 'SALE' AND UPPER(t.is_Online) = 'YES' AND t.Activity_Number = s.Transaction_Number) OR ((t.Activity_Type != 'SALE' OR UPPER(t.is_Online) != 'YES') AND t.Reference_ID = s.Sale_ID)
LEFT JOIN users su ON s.User_ID = su.User_ID
LEFT JOIN purchase_orders po ON t.Reference_ID = po.Purchase_Order_ID
LEFT JOIN users pu ON po.User_ID = pu.User_ID
LEFT JOIN customer_orders co ON (t.Activity_Type = 'SALE' AND UPPER(t.is_Online) = 'YES' AND t.Reference_ID = co.Order_ID)
LEFT JOIN sales orig ON (t.Activity_Type = 'SALE' AND UPPER(t.is_Online) = 'YES' AND co.Transaction_Number = orig.Transaction_Number) OR ((t.Activity_Type != 'SALE' OR UPPER(t.is_Online) != 'YES') AND t.Reference_ID = orig.Sale_ID)
LEFT JOIN (
    SELECT Sale_ID, Variant_ID, MAX(Price) as Price 
    FROM sales_item 
    GROUP BY Sale_ID, Variant_ID
) si ON si.Sale_ID = t.Reference_ID AND si.Variant_ID = COALESCE(td.Variant_ID, vsi.Variant_ID)
WHERE ($date_cond)
";

            $cartSql = "
                SELECT
                    cal.log_id AS Entry_ID,
                    NULL AS Activity_ID,
                    cal.created_at AS Entry_Date,
                    NULL AS Reference_Number,
                    'N/A' AS Brand,
                    'N/A' AS Product_Name,
                    'N/A' AS SKU,
                    'N/A' AS Size,
                    'N/A' AS Color_Name,
                    NULL AS Qty_Changed,
                    NULL AS Previous_Stock,
                    NULL AS New_Stock,
                    COALESCE(CONCAT(u.First_Name, ' ', u.Last_Name), 'Unknown') AS Processed_By,
                    NULL AS Status,
                    cal.action_type AS Activity_Type,
                    'NO' AS Is_Damaged,
                    cal.item_details AS Notes,
                    NULL AS Exchange_Difference,
                    NULL AS Void_Value,
                    NULL AS Reference_ID,
                    NULL AS Related_Sale_Number,
                    'No' AS is_Online,
                    NULL AS Rider_Name,
                    NULL AS Sale_ID,
                    'N/A' AS Payment_Method,
                    NULL AS Payment_Reference,
                    'CART' AS Source,
                    0 AS Selling_Price,
                    0 AS Cost_Price,
                    0 AS Profit,
                    0 AS Revenue
                FROM cart_action_logs cal
                LEFT JOIN users u ON cal.user_id = u.User_ID
                WHERE ($cart_date_cond)
            ";

            $rtv_ad_date_cond = $is_date_filter ? "AND r.Created_At BETWEEN :date_from AND :date_to" : "";
            $rtv_r_date_cond  = $is_date_filter ? "AND r.Created_At BETWEEN :date_from AND :date_to" : "";

            $rtvSql = "
                (SELECT
                    ad.Detail_ID AS Entry_ID,
                    r.rtv_id AS Activity_ID,
                    r.Created_At AS Entry_Date,
                    CONCAT('RTV-', r.rtv_id) AS Reference_Number,
                    COALESCE(p.Brand, 'N/A') AS Brand,
                    COALESCE(p.Product_Name, 'N/A') AS Product_Name,
                    COALESCE(pv.SKU, 'N/A') AS SKU,
                    COALESCE(CONCAT(sz.Size, ' ', sz.Size_Unit), 'N/A') AS Size,
                    COALESCE(c.Color_Name, 'N/A') AS Color_Name,
                    ad.Quantity AS Qty_Changed,
                    ad.Previous_Stock AS Previous_Stock,
                    ad.New_Stock AS New_Stock,
                    COALESCE(r.Processor, 'Unknown') AS Processed_By,
                    r.Status AS Status,
                    'RTV' AS Activity_Type,
                    'NO' AS Is_Damaged,
                    r.Reason AS Notes,
                    NULL AS Exchange_Difference,
                    NULL AS Void_Value,
                    NULL AS Reference_ID,
                    NULL AS Related_Sale_Number,
                    'No' AS is_Online,
                    r.Rider_Name AS Rider_Name,
                    r.Sale_ID AS Sale_ID,
                    'N/A' AS Payment_Method,
                    NULL AS Payment_Reference,
                    'RTV' AS Source,
                    0 AS Selling_Price,
                    COALESCE(ad.Unit_Price, p.Cost_Price, 0) AS Cost_Price,
                    0 AS Profit,
                    (ad.Quantity * COALESCE(ad.Unit_Price, p.Cost_Price, 0)) AS Revenue
                FROM activity_details ad
                JOIN rtv_records r ON ad.rtv_ID = r.rtv_id
                LEFT JOIN product_variants pv ON ad.Variant_ID = pv.Variant_ID
                LEFT JOIN products p ON pv.Product_ID = p.Product_ID
                LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
                LEFT JOIN colors c ON pv.Color_ID = c.Color_ID
                WHERE ad.rtv_ID > 0 {$rtv_ad_date_cond})
                UNION ALL
                (SELECT
                    r.rtv_id AS Entry_ID,
                    r.rtv_id AS Activity_ID,
                    r.Created_At AS Entry_Date,
                    CONCAT('RTV-', r.rtv_id) AS Reference_Number,
                    COALESCE(p.Brand, 'N/A') AS Brand,
                    COALESCE(p.Product_Name, 'N/A') AS Product_Name,
                    COALESCE(pv.SKU, 'N/A') AS SKU,
                    COALESCE(CONCAT(sz.Size, ' ', sz.Size_Unit), 'N/A') AS Size,
                    COALESCE(c.Color_Name, 'N/A') AS Color_Name,
                    r.Quantity AS Qty_Changed,
                    NULL AS Previous_Stock,
                    NULL AS New_Stock,
                    COALESCE(r.Processor, 'Unknown') AS Processed_By,
                    r.Status AS Status,
                    'RTV' AS Activity_Type,
                    'NO' AS Is_Damaged,
                    r.Reason AS Notes,
                    NULL AS Exchange_Difference,
                    NULL AS Void_Value,
                    NULL AS Reference_ID,
                    NULL AS Related_Sale_Number,
                    'No' AS is_Online,
                    r.Rider_Name AS Rider_Name,
                    r.Sale_ID AS Sale_ID,
                    'N/A' AS Payment_Method,
                    NULL AS Payment_Reference,
                    'RTV' AS Source,
                    0 AS Selling_Price,
                    COALESCE(p.Cost_Price, 0) AS Cost_Price,
                    0 AS Profit,
                    (r.Quantity * COALESCE(p.Cost_Price, 0)) AS Revenue
                FROM rtv_records r
                LEFT JOIN product_variants pv ON r.Variant_ID = pv.Variant_ID
                LEFT JOIN products p ON pv.Product_ID = p.Product_ID
                LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
                LEFT JOIN colors c ON pv.Color_ID = c.Color_ID
                WHERE NOT EXISTS (SELECT 1 FROM activity_details ad2 WHERE ad2.rtv_ID = r.rtv_id) {$rtv_r_date_cond})
            ";

            $finalSql = "";

            switch ($activity_filter) {

                case 'purchase_orders':
                    $finalSql = $transactionSql . "
            AND t.Activity_Type IN ('PURCHASE ORDER', 'PURCHASE')
            ORDER BY Entry_Date DESC, Entry_ID DESC";
                    break;

                case 'sales':
                    $finalSql = $transactionSql . "
            AND t.Activity_Type IN ('SALE', 'VOID')
            ORDER BY Entry_Date DESC, Entry_ID DESC";
                    break;

                case 'returned':
                    $finalSql = $transactionSql . "
            AND t.Activity_Type IN ('RETURN', 'RETURNED')
            ORDER BY Entry_Date DESC, Entry_ID DESC";
                    break;

                case 'return to vendor':
                    $finalSql = $rtvSql . "
            ORDER BY Entry_Date DESC, Entry_ID DESC";
                    break;

                case 'exchange':
                    $finalSql = $transactionSql . "
            AND t.Activity_Type = 'EXCHANGE'
            AND COALESCE(cat.Category_Name, 'N/A') != 'Sock-Freebies'
            ORDER BY Entry_Date DESC, Entry_ID DESC";
                    break;

                case 'stock_adjustment':
                    $finalSql = $transactionSql . "
            AND (
                (t.Activity_Type = 'ADJUSTMENT' AND t.Notes LIKE '%[DAMAGED PRODUCT]%')
                OR t.Activity_Type IN ('Stock Addition', 'ADD PRODUCT')
            )
            ORDER BY Entry_Date DESC, Entry_ID DESC";
                    break;

                case 'void_items':
                    $finalSql = $cartSql . "
            ORDER BY Entry_Date DESC, Entry_ID DESC";
                    break;

                default:
                    // All Activities is handled separately below.
                    $finalSql = "";
                    break;
            }

            $reportData = [];
            $totalRecords = 0;
            $totalPages = 1;

            if (($activity_filter ?? 'all') === 'all') {
                $allSectionQueries = [
                    'Purchase Order Logs' =>
                        $transactionSql . " AND t.Activity_Type IN ('PURCHASE ORDER', 'PURCHASE')
        ORDER BY Entry_Date DESC, Entry_ID DESC",

                    'Sales Transaction Logs' =>
                        $transactionSql . " AND t.Activity_Type IN ('SALE', 'VOID')
        ORDER BY Entry_Date DESC, Entry_ID DESC",

                    'Adjustment Product Logs' =>
                        $transactionSql . " AND (
            (t.Activity_Type = 'ADJUSTMENT' AND t.Notes LIKE '%[DAMAGED PRODUCT]%')
            OR t.Activity_Type IN ('Stock Addition', 'ADD PRODUCT')
        )
        ORDER BY Entry_Date DESC, Entry_ID DESC",

                    'Return' =>
                        $transactionSql . " AND t.Activity_Type IN ('RETURN', 'RETURNED')
        ORDER BY Entry_Date DESC, Entry_ID DESC",

                    'Exchange' =>
                        $transactionSql . " AND t.Activity_Type = 'EXCHANGE'
        AND COALESCE(cat.Category_Name, 'N/A') != 'Sock-Freebies'
        ORDER BY Entry_Date DESC, Entry_ID DESC",

                    'Return to Vendor (RTV)' =>
                        $rtvSql . " ORDER BY Entry_Date DESC, Entry_ID DESC",

                    'Cart Logs' =>
                        $cartSql . " ORDER BY Entry_Date DESC, Entry_ID DESC"
                ];

                $sectionFilterLabels = [
                    'purchase_orders' => 'Purchase Order Logs',
                    'stock_adjustment' => 'Adjustment Product Logs',
                    'return to vendor' => 'Return to Vendor (RTV)',
                    'exchange' => 'Exchange',
                    'returned' => 'Return',
                    'sales' => 'Sales Transaction Logs'
                ];
                $allowedLabels = $Role === 'ADMIN'
                    ? array_keys($allSectionQueries)
                    : array_values(array_intersect_key($sectionFilterLabels, array_flip($roleActivityFilters)));
                $sectionQueries = array_filter($allSectionQueries, function ($query, $label) use ($allowedLabels) {
                    return in_array($label, $allowedLabels, true);
                }, ARRAY_FILTER_USE_BOTH);

                $allSectionData = [];
                $allData = [];
                $maxSectionCount = 0;
                foreach ($sectionQueries as $label => $sql) {
                    $stmt = $conn->prepare($sql);
                    if ($is_date_filter) {
                        $dateStart = $date_from . ' 00:00:00';
                        $dateEnd = $date_to . ' 23:59:59';
                        if ($label === 'Cart Logs') {
                            $stmt->bindValue(':cart_date_from', $dateStart);
                            $stmt->bindValue(':cart_date_to', $dateEnd);
                        } elseif ($label === 'Return to Vendor (RTV)') {
                            $stmt->bindValue(':date_from', $dateStart);
                            $stmt->bindValue(':date_to', $dateEnd);
                        } else {
                            $stmt->bindValue(':date_from', $dateStart);
                            $stmt->bindValue(':date_to', $dateEnd);
                        }
                    }
                    $stmt->execute();
                    $secData = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    if ($label === 'Purchase Order Logs') {
                        $secData = filterAssortedParentRows($secData);
                    }
                    if (!empty($secData)) {

                        // Count unique activity/transaction logs only.
                        // Child/detail rows with the same Entry_ID count as ONE log.
                        $uniqueLogIds = [];

                        foreach ($secData as $row) {
                            $entryId = $row['Entry_ID'] ?? null;

                            if ($entryId !== null && $entryId !== '') {
                                $uniqueLogIds[$entryId] = true;
                            }
                        }

                        $secCount = count($uniqueLogIds);

                        if ($secCount > $maxSectionCount) {
                            $maxSectionCount = $secCount;
                        }

                        $totalRecords += $secCount;

                        $allData = array_merge($allData, $secData);

                        $allSectionData[$label] = $render_full_table
                            ? $secData
                            : array_slice($secData, $offset, $limit);
                    }
                }
                $totalPages = $render_full_table ? 1 : max(1, (int) ceil($maxSectionCount / $limit));
                $reportData = $allSectionData;
            } else {
                $stmt = $conn->prepare($finalSql);
                if ($is_date_filter) {
                    if ($activity_filter === 'void_items') {
                        $stmt->bindValue(':cart_date_from', $date_from . ' 00:00:00');
                        $stmt->bindValue(':cart_date_to', $date_to . ' 23:59:59');
                    } else {
                        $stmt->bindValue(':date_from', $date_from . ' 00:00:00');
                        $stmt->bindValue(':date_to', $date_to . ' 23:59:59');
                    }
                }
                $stmt->execute();
                $allData = $stmt->fetchAll(PDO::FETCH_ASSOC);
                if ($activity_filter === 'purchase_orders') {
                    $allData = filterAssortedParentRows($allData);
                }
                $totalRecords = count($allData);

                $totalPages = $render_full_table ? 1 : max(1, (int) ceil($totalRecords / $limit));
                $reportData = $render_full_table ? $allData : array_slice($allData, $offset, $limit);
            }

            $summary['cart_action_count'] = 0;
            $summary['total_adjustments'] = 0;
            $summary['damaged_count'] = 0;
            $summary['total_sales_count'] = 0;
            $summary['total_sales_amount'] = 0;
            $summary['sale_row_count'] = 0;
            $summary['sales_units_sold'] = 0;
            $summary['sales_total_revenue'] = 0;
            $summary['sales_total_profit'] = 0;
            $summary['rtv_requests'] = 0;
            $summary['rtv_approved'] = 0;
            $summary['rtv_rejected'] = 0;
            $summary['rtv_returned'] = 0;
            $summary['rtv_completed_value'] = 0;
            $summary['returned_transactions'] = 0;
            $summary['total_returned_value'] = 0;
            $summary['total_returned_items'] = 0;
            $summary['exchange_transactions'] = 0;
            $summary['void_transactions'] = 0;
            $summary['total_void_value'] = 0;
            $summary['purchase_orders'] = 0;
            $summary['total_purchase_value'] = 0;

            $uniqueSales = [];
            $uniquePurchaseOrders = [];
            foreach ($allData as $row) {
                $activityType = strtoupper(trim($row['Activity_Type'] ?? ''));
                $status = strtoupper(trim($row['Status'] ?? ''));
                $isDamaged = (($row['Is_Damaged'] ?? '') === 'YES') || stripos($row['Notes'] ?? '', '[DAMAGED PRODUCT]') !== false;

                if (strtoupper($row['Source'] ?? '') === 'CART') {
                    $summary['cart_action_count']++;
                }

                if ($activityType === 'ADJUSTMENT' || $activityType === 'STOCK ADDITION' || $activityType === 'ADD PRODUCT') {
                    $summary['total_adjustments']++;
                }

                if ($isDamaged) {
                    $summary['damaged_count']++;
                }

                if ($activityType === 'SALE') {
                    $normalizedStatus = strtoupper(trim((string) ($row['Status'] ?? '')));
                    $isCancelledVoided = in_array($normalizedStatus, ['CANCELLED', 'VOIDED', 'VOID'], true);

                    if (!$isCancelledVoided) {
                        $saleKey = trim((string) ($row['Reference_Number'] ?? $row['Sale_ID'] ?? ''));
                        if ($saleKey !== '') {
                            $uniqueSales[$saleKey] = true;
                            $summary['sale_row_count']++;
                            $summary['sales_units_sold'] += floatval($row['Qty_Changed'] ?? 0);
                        }
                    }
                }

                if ($activityType === 'RETURN' || $activityType === 'RETURNED') {
                    $summary['returned_transactions']++;
                    $summary['total_returned_value'] += floatval($row['Revenue'] ?? 0);
                    $summary['total_returned_items'] += abs(floatval($row['Qty_Changed'] ?? 0));
                }
                if ($activityType === 'EXCHANGE') {
                    $summary['exchange_transactions']++;
                }
                if ($activityType === 'VOID' || in_array($status, ['CANCELLED', 'CANCELLED'], true) || in_array($status, ['CANCELLED', 'Cancelled'], true)) {
                    $summary['void_transactions']++;
                    $summary['total_void_value'] += floatval($row['Void_Value'] ?? $row['Revenue'] ?? 0);
                }
                if ($activityType === 'PURCHASE ORDER' || $activityType === 'PURCHASE') {
                    $referenceId = $row['Reference_ID'] ?? null;
                    if ($referenceId !== null && $referenceId !== '') {
                        $uniquePurchaseOrders[$referenceId] = true;
                    }
                    $qty = abs(floatval($row['Qty_Changed'] ?? 0));
                    $costPrice = floatval($row['Cost_Price'] ?? 0);
                    $summary['total_purchase_value'] += $qty * $costPrice;
                }

                if ($activity_filter === 'return to vendor') {
                    if ($status === 'PENDING') {
                        $summary['rtv_requests']++;
                    } elseif ($status === 'RETURNED' || $status === 'APPROVED') {
                        $summary['rtv_approved']++;
                    } elseif ($status === 'REJECTED') {
                        $summary['rtv_rejected']++;
                    } elseif ($status === 'COMPLETED') {
                        $summary['rtv_returned']++;
                        $summary['rtv_completed_value'] += floatval($row['Cost_Price'] ?? 0) * floatval($row['Qty_Changed'] ?? 0);
                    }
                }
            }

            $summary['total_sales_count'] = 0;
            $summary['total_sales_amount'] = 0;
            $summary['sales_total_profit'] = 0;
            $summary['sales_total_revenue'] = 0;
            $summary['sale_row_count'] = 0;
            $summary['sales_units_sold'] = 0;

            if (!empty($uniqueSales)) {
                $saleTransactionKeys = array_keys($uniqueSales);
                $placeholders = implode(',', array_fill(0, count($saleTransactionKeys), '?'));
                $salesStmt = $conn->prepare(
                    "SELECT s.Sale_ID, s.Transaction_Number, s.Status,
                            CASE
                                WHEN s.Status = 'EXCHANGED' THEN COALESCE((
                                    SELECT SUM(ad.Unit_Price * ad.Quantity)
                                    FROM activity_details ad
                                    JOIN activity a ON a.Activity_ID = ad.Activity_ID
                                    WHERE a.Activity_Type = 'EXCHANGE'
                                      AND a.Status = 'COMPLETED'
                                      AND a.Reference_ID = s.Sale_ID
                                    ORDER BY a.Activity_ID DESC
                                    LIMIT 1
                                ), 0)
                                + COALESCE((
                                    SELECT SUM(si2.Price * si2.Quantity)
                                    FROM sales_item si2
                                    WHERE si2.Sale_ID = s.Sale_ID
                                      AND si2.Status = 'SOLD'
                                ), 0)
                                WHEN EXISTS (SELECT 1 FROM sales_item returned_si WHERE returned_si.Sale_ID = s.Sale_ID AND returned_si.Status = 'RETURNED')
                                THEN COALESCE((
                                    SELECT SUM(si3.Price * si3.Quantity)
                                    FROM sales_item si3
                                    WHERE si3.Sale_ID = s.Sale_ID
                                      AND si3.Status = 'RETURNED'
                                ), 0)
                                ELSE s.Total
                            END AS Total,
                            COALESCE(SUM((si.Price - p.Cost_Price) * si.Quantity), 0) AS Total_Profit,
                            COALESCE(SUM(si.Quantity), 0) AS Units_Sold
                     FROM sales s
                     LEFT JOIN sales_item si ON si.Sale_ID = s.Sale_ID
                     LEFT JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
                     LEFT JOIN products p ON pv.Product_ID = p.Product_ID
                     WHERE COALESCE(s.Transaction_Number, CAST(s.Sale_ID AS CHAR)) IN ($placeholders)
                       AND UPPER(TRIM(COALESCE(s.Status, ''))) NOT IN ('CANCELLED', 'VOIDED', 'VOID', 'PAYMENT VERIFICATION', 'RE-UPLOAD PROOF OF PAYMENT')
                     GROUP BY s.Sale_ID, s.Transaction_Number, s.Status"
                );
                $salesStmt->execute($saleTransactionKeys);
                $salesSummary = $salesStmt->fetchAll(PDO::FETCH_ASSOC);

                foreach ($salesSummary as $saleRow) {
                    $summary['total_sales_amount'] += floatval($saleRow['Total'] ?? 0);
                    $summary['sales_total_profit'] += floatval($saleRow['Total_Profit'] ?? 0);
                    $summary['sales_units_sold'] += floatval($saleRow['Units_Sold'] ?? 0);
                }

                $summary['sale_row_count'] = count($uniqueSales);
                $summary['total_sales_count'] = count($uniqueSales);
                $summary['sales_total_revenue'] = $summary['total_sales_amount'];
            }

            if ($activity_filter === 'sales') {
                $salesTotalWhere = "UPPER(TRIM(COALESCE(s.Status, ''))) NOT IN ('VOIDED', 'CANCELLED', 'PAYMENT VERIFICATION', 'PAYMENT_VERIFICATION')";
                $salesTotalParams = [];
                if ($is_date_filter) {
                    $salesTotalWhere .= " AND s.Sale_Date BETWEEN :sales_total_from AND :sales_total_to";
                    $salesTotalParams[':sales_total_from'] = $date_from . ' 00:00:00';
                    $salesTotalParams[':sales_total_to'] = $date_to . ' 23:59:59';
                }
                $salesTotalStmt = $conn->prepare("SELECT COALESCE(SUM(
                    CASE
                        WHEN s.Status = 'EXCHANGED' THEN COALESCE((
                            SELECT SUM(ad.Unit_Price * ad.Quantity)
                            FROM activity_details ad
                            JOIN activity a ON a.Activity_ID = ad.Activity_ID
                            WHERE a.Activity_Type = 'EXCHANGE'
                              AND a.Status = 'COMPLETED'
                              AND a.Reference_ID = s.Sale_ID
                        ), 0) + COALESCE((
                            SELECT SUM(si2.Price * si2.Quantity)
                            FROM sales_item si2
                            WHERE si2.Sale_ID = s.Sale_ID AND si2.Status = 'SOLD'
                        ), 0)
                        WHEN EXISTS (
                            SELECT 1 FROM sales_item returned_si
                            WHERE returned_si.Sale_ID = s.Sale_ID AND returned_si.Status = 'RETURNED'
                        ) THEN COALESCE((
                            SELECT SUM(si3.Price * si3.Quantity)
                            FROM sales_item si3
                            WHERE si3.Sale_ID = s.Sale_ID AND si3.Status = 'RETURNED'
                        ), 0)
                        ELSE s.Total
                    END
                ), 0)
                FROM sales s
                WHERE $salesTotalWhere");
                foreach ($salesTotalParams as $k => $v) {
                    $salesTotalStmt->bindValue($k, $v);
                }
                $salesTotalStmt->execute();
                $summary['total_sales_amount'] = (float) ($salesTotalStmt->fetchColumn() ?: 0);
                $summary['sales_total_revenue'] = $summary['total_sales_amount'];
            }

            if ($activity_filter === 'purchase_orders') {
                $summary['purchase_orders'] = count($uniquePurchaseOrders);

                if ($summary['purchase_orders'] === 0) {
                    $poWhere = "1=1";
                    $poParams = [];
                    if ($is_date_filter) {
                        $poWhere = "Order_Date BETWEEN :po_date_from AND :po_date_to";
                        $poParams[':po_date_from'] = $date_from . ' 00:00:00';
                        $poParams[':po_date_to'] = $date_to . ' 23:59:59';
                    }
                    $poStmt = $conn->prepare("SELECT COUNT(*) AS po_count, COALESCE(SUM(Total_Cost), 0) AS po_total FROM purchase_orders WHERE $poWhere");
                    foreach ($poParams as $k => $v) {
                        $poStmt->bindValue($k, $v);
                    }
                    $poStmt->execute();
                    $poSummary = $poStmt->fetch(PDO::FETCH_ASSOC);
                    $summary['purchase_orders'] = (int) ($poSummary['po_count'] ?? 0);
                    if ($summary['total_purchase_value'] === 0) {
                        $summary['total_purchase_value'] = floatval($poSummary['po_total'] ?? 0);
                    }
                }
            }

            $summary['total_sales_amount'] = $summary['sales_total_revenue'];
            $summary['total_activities'] = $totalRecords;

            // Build multi-series activity chart dataset (grouped by period: day, month, year)
            $activityChartData = [];
            $seenChartLogs = [];

            // Initialize default keys for period
            if ($activityChartPeriod === 'year') {
                $periodKeys = ['2025', '2026'];
            } elseif ($activityChartPeriod === 'day') {
                $daysInMonth = cal_days_in_month(CAL_GREGORIAN, $activityChartMonth, $activityChartYear);
                $periodKeys = range(1, $daysInMonth);
            } else {
                $periodKeys = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
            }

            if ($activity_filter === 'all') {
                foreach ($periodKeys as $pKey) {
                    $activityChartData[$pKey] = [
                        'Sales Transactions' => 0,
                        'Exchanges' => 0,
                        'Returns' => 0,
                        'Purchase Orders' => 0,
                        'Stock Adjustments' => 0,
                        'Return to Vendor' => 0,
                        'Cart Logs' => 0
                    ];
                }
            } else {
                foreach ($periodKeys as $pKey) {
                    $activityChartData[$pKey] = 0;
                }
            }

            foreach ($allData as $row) {
                $activityType = strtoupper(trim((string) ($row['Activity_Type'] ?? '')));
                $entryId = (string) ($row['Entry_ID'] ?? '');
                if ($entryId === '') {
                    continue;
                }

                $dateValue = $row['Entry_Date'] ?? null;
                $timestamp = $dateValue ? strtotime($dateValue) : false;
                if ($timestamp === false) {
                    continue;
                }

                if (
                    $activityChartPeriod === 'day'
                    && ((int) date('Y', $timestamp) !== $activityChartYear
                        || (int) date('n', $timestamp) !== $activityChartMonth)
                ) {
                    continue;
                }
                if (
                    $activityChartPeriod === 'year'
                    && !in_array((int) date('Y', $timestamp), [2025, 2026], true)
                ) {
                    continue;
                }

                $periodKey = match ($activityChartPeriod) {
                    'year' => date('Y', $timestamp),
                    'day' => (int) date('j', $timestamp),
                    default => date('M', $timestamp),
                };

                if ($activity_filter === 'all') {
                    $chartLabel = match (true) {
                        $activityType === 'SALE' => 'Sales Transactions',
                        $activityType === 'EXCHANGE' => 'Exchanges',
                        in_array($activityType, ['RETURN', 'RETURNED'], true) => 'Returns',
                        in_array($activityType, ['PURCHASE ORDER', 'PURCHASE'], true) => 'Purchase Orders',
                        in_array($activityType, ['ADJUSTMENT', 'STOCK ADDITION', 'ADD PRODUCT'], true) => 'Stock Adjustments',
                        $activityType === 'RTV' => 'Return to Vendor',
                        in_array($activityType, ['VOID', 'CART'], true) => 'Cart Logs',
                        default => null,
                    };
                    if ($chartLabel === null || isset($seenChartLogs[$periodKey][$chartLabel][$entryId])) {
                        continue;
                    }
                    $seenChartLogs[$periodKey][$chartLabel][$entryId] = true;
                    if (isset($activityChartData[$periodKey][$chartLabel])) {
                        $activityChartData[$periodKey][$chartLabel]++;
                    }
                } else {
                    if (isset($seenChartLogs[$periodKey][$entryId])) {
                        continue;
                    }
                    $seenChartLogs[$periodKey][$entryId] = true;
                    if (isset($activityChartData[$periodKey])) {
                        $activityChartData[$periodKey]++;
                    }
                }
            }
            break;

        case 'customers':
            $reportTitle = 'Customer Life-time Value';
            $reportDescription = 'Who are your best customers?';

            $search = $_GET['search'] ?? '';
            $where = ["1=1"];
            $params = [];

            if ($search) {
                $where[] = "(c.First_Name LIKE :search OR c.Last_Name LIKE :search OR c.FB_Name LIKE :search OR c.Contact_Number LIKE :search)";
                $params[':search'] = "%$search%";
            }

            if ($is_date_filter) {
                $where[] = "c.Created_At BETWEEN :date_from AND :date_to";
                $params[':date_from'] = $date_from . ' 00:00:00';
                $params[':date_to'] = $date_to . ' 23:59:59';
            }

            $whereSQL = implode(" AND ", $where);
            $sql = "
    SELECT c.*, 
           COUNT(s.Sale_ID) as Total_Orders,
           SUM(CASE WHEN UPPER(TRIM(COALESCE(s.Status, ''))) NOT IN ('VOIDED', 'CANCELLED', 'PAYMENT VERIFICATION') THEN s.Total ELSE 0 END) as Total_Spent
    FROM customer c
    LEFT JOIN sales s ON c.Customer_ID = s.Customer_ID
    WHERE $whereSQL
    GROUP BY c.Customer_ID
    ORDER BY c.Created_At DESC
";
            $stmt = $conn->prepare($sql);
            $stmt->execute($params);
            $allCustomers = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $totalRecords = count($allCustomers);
            $totalPages = $render_full_table ? 1 : max(1, ceil($totalRecords / $limit));
            $reportData = $render_full_table ? $allCustomers : array_slice($allCustomers, $offset, $limit);

            // Fetch stats for the header
            $totalCustomers = $conn->query("SELECT COUNT(*) FROM customer")->fetchColumn();
            $totalTransactions = $conn->query("SELECT COUNT(*) FROM sales WHERE Customer_ID IS NOT NULL AND Status = 'COMPLETED'")->fetchColumn();
            $totalRevenue = $conn->query(
                "SELECT 
        COALESCE((SELECT SUM(Total) FROM sales WHERE Customer_ID IS NOT NULL AND UPPER(TRIM(COALESCE(Status, ''))) NOT IN ('VOIDED', 'CANCELLED', 'PAYMENT VERIFICATION')), 0)
        + COALESCE((SELECT SUM(Exchange_Difference) FROM activity WHERE Customer_ID IS NOT NULL AND Activity_Type = 'EXCHANGE' AND Status = 'COMPLETED'), 0)
    "
            )->fetchColumn() ?? 0;

            if ($customerChartPeriod === 'year') {
                $customerChartKeys = ['2025', '2026'];
            } elseif ($customerChartPeriod === 'day') {
                $customerChartKeys = range(1, cal_days_in_month(CAL_GREGORIAN, $customerChartMonth, $customerChartYear));
            } else {
                $customerChartKeys = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
            }
            $customerChartData = array_fill_keys($customerChartKeys, 0);
            foreach ($allCustomers as $customer) {
                $createdAt = $customer['Created_At'] ?? null;
                $timestamp = $createdAt ? strtotime($createdAt) : false;
                if ($timestamp === false) {
                    continue;
                }
                if (
                    $customerChartPeriod === 'day'
                    && ((int) date('Y', $timestamp) !== $customerChartYear
                        || (int) date('n', $timestamp) !== $customerChartMonth)
                ) {
                    continue;
                }
                if (
                    $customerChartPeriod === 'month'
                    && (int) date('Y', $timestamp) !== $customerChartYear
                ) {
                    continue;
                }
                if (
                    $customerChartPeriod === 'year'
                    && !in_array((int) date('Y', $timestamp), [2025, 2026], true)
                ) {
                    continue;
                }
                $customerChartKey = match ($customerChartPeriod) {
                    'year' => date('Y', $timestamp),
                    'day' => (int) date('j', $timestamp),
                    default => date('M', $timestamp),
                };
                if (isset($customerChartData[$customerChartKey])) {
                    $customerChartData[$customerChartKey]++;
                }
            }
            break;

        default:
            $reportTitle = 'Select a Report';
            $reportDescription = 'Please select a report type from the tabs above.';
            break;
    }

} catch (PDOException $e) {
    error_log("Report Error [" . $report_type . "]: " . $e->getMessage());
    $error_msg = "Error generating report. Please try again or contact support.";
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports - Kicks on the South</title>

    <!-- Font Awesome Icons -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

    <!-- External Stylesheets -->
    <link rel="stylesheet" href="style.css">
    <!-- Flatpickr datepicker -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">

    <style>
        /* Categorized Reports Navigation */
        .reports-nav-container {
            margin-bottom: 25px;
            background: var(--bg-card);
            border-radius: 12px;
            padding: 5px;
            box-shadow: var(--shadow);
            border: 1px solid var(--border-color);
        }

        .receipt-close {
            position: absolute;
            top: 12px;
            right: 15px;
            width: 32px;
            height: 32px;
            border: none;
            border-radius: 50%;
            background: #222;
            color: #fff;
            font-size: 24px;
            line-height: 28px;
            cursor: pointer;
        }

        .receipt-close:hover {
            background: #c00;
        }

        .reports-nav-list {
            display: flex;
            flex-wrap: wrap;
            list-style: none;
            padding: 0;
            margin: 0;
            gap: 5px;
        }

        .nav-item-dropdown {
            position: relative;
        }

        .nav-category-toggle {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 12px 20px;
            color: var(--text-secondary);
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
            border-radius: 8px;
            transition: all 0.2s ease;
            background: none;
            border: none;
            font-size: 14px;
            white-space: nowrap;
        }

        .nav-category-toggle:hover {
            background: var(--bg-primary);
            color: var(--text-primary);
        }

        .nav-category-toggle.active {
            color: #c11b17;
            background: rgba(193, 27, 23, 0.08);
        }

        .nav-category-toggle i.fa-chevron-down {
            font-size: 12px;
            transition: transform 0.2s ease;
        }

        .nav-item-dropdown.open .nav-category-toggle i.fa-chevron-down {
            transform: rotate(180deg);
        }

        .dropdown-menu {
            display: none;
            position: absolute;
            top: 100%;
            left: 0;
            z-index: 1000;
            min-width: 200px;
            padding: 8px 0;
            margin-top: 5px;
            background: var(--bg-card);
            border-radius: 10px;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.35);
            border: 1px solid var(--border-color);
            animation: slideDown 0.2s ease-out;
        }

        @keyframes slideDown {
            from {
                opacity: 0;
                transform: translateY(-10px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .nav-item-dropdown.open .dropdown-menu {
            display: block;
        }

        .dropdown-item {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 10px 20px;
            color: var(--text-secondary);
            text-decoration: none;
            font-size: 14px;
            transition: all 0.2s;
        }

        .dropdown-item i {
            width: 16px;
            text-align: center;
            color: var(--text-secondary);
        }

        .dropdown-item:hover {
            background: var(--bg-primary);
            color: #c11b17;
        }

        .dropdown-item:hover i {
            color: #c11b17;
        }

        .print-only-header {
            display: none !important;
        }

        @media print {
            .print-only-header {
                display: flex !important;
                margin-bottom: 12px !important;
                padding-bottom: 12px !important;
                border-bottom: 1px solid #000 !important;
                font-size: 1rem !important;
            }




            .print-only-header h1,
            .print-only-header h2,
            .print-only-header .print-meta {
                color: #000 !important;
            }

            .print-only-header h1 {
                font-size: 1.4rem !important;
                margin-bottom: 0.25rem !important;
            }

            .print-only-header h2 {
                font-size: 1.1rem !important;
                margin-top: 0.25rem !important;
            }
        }

        .dropdown-item.active {

            color: #c11b17;
            background: rgba(193, 27, 23, 0.08);
            font-weight: 600;
        }

        .dropdown-item.active i {
            color: #c11b17;
        }

        /* Advanced Analytics Section */
        .analytics-row {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 20px;
            margin-bottom: 30px;
        }

        .analytics-card {
            background: var(--bg-card);
            color: var(--text-primary);
            border-radius: 12px;
            padding: 20px;
            box-shadow: var(--shadow-sm);
            border: 1px solid var(--border-color);
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        }

        .analytics-card:hover {
            box-shadow: var(--shadow-md);
        }

        .analytics-card.full-width {
            grid-column: 1 / -1;
        }

        .card-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
        }

        .card-header h3 {
            margin: 0;
            font-size: 1.1rem;
            color: var(--text-primary);
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .card-header .badge {
            background: #e74c3c;
            color: #ffffff;
            padding: 4px 10px;
            border-radius: 4px;
            font-size: 0.75rem;
            font-weight: 600;
            text-transform: uppercase;
        }

        .analytics-list {
            display: flex;
            flex-direction: column;
            gap: 15px;
        }

        .analytics-item {
            display: flex;
            flex-direction: column;
            gap: 5px;
        }

        .item-info {
            display: flex;
            justify-content: space-between;
            font-size: 0.9rem;
        }

        .item-info .name {
            color: var(--text-secondary);
        }

        .item-info .count,
        .item-info .value {
            font-weight: 600;
            color: var(--text-primary);
        }

        .progress-bar {
            height: 8px;
            background: var(--border-color);
            border-radius: 4px;
            overflow: hidden;
        }

        .progress-fill {
            height: 100%;
            background: #e74c3c;
            border-radius: 4px;
        }

        .payment-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 15px;
        }

        .payment-box {
            display: flex;
            align-items: center;
            gap: 12px;
            background: var(--bg-primary);
            border: 1px solid var(--border-color);
            padding: 12px;
            border-radius: 8px;
        }

        .payment-box .icon {
            font-size: 1.5rem;
            color: #e74c3c;
            width: 40px;
            text-align: center;
        }

        .pay-info {
            display: flex;
            flex-direction: column;
        }

        .pay-info .label {
            font-size: 0.75rem;
            color: var(--text-secondary);
        }

        .pay-info .amount {
            font-weight: 600;
            color: var(--text-primary);
        }

        /* --- Hierarchical Inventory Movement Styles (Inventory Health) --- */
        .parent-entry-row {
            background: rgba(255, 255, 255, 0.03);
            border-top: 2px solid rgba(255, 255, 255, 0.1);
            font-weight: 600;
            transition: background 0.15s ease;
        }

        .parent-entry-row:hover {
            background: rgba(255, 255, 255, 0.06);
        }

        .parent-entry-row td {
            padding: 10px 10px !important;
            vertical-align: middle !important;
        }

        .parent-badge-tag {
            display: inline-block;
            padding: 2px 6px;
            border-radius: 4px;
            font-size: 0.72rem;
            font-weight: 700;
            text-transform: uppercase;
            background: rgba(193, 27, 23, 0.15);
            color: #ff5e57;
            border: 1px solid rgba(193, 27, 23, 0.3);
            margin-right: 6px;
        }

        .child-movement-row {
            display: none;
            /* hidden by default — expand via toggle button */
            background: rgba(0, 0, 0, 0.18);
            border-bottom: 1px solid rgba(255, 255, 255, 0.04);
            font-size: 0.86rem;
        }

        .child-movement-row:hover {
            background: rgba(0, 0, 0, 0.28);
        }

        .child-movement-row td {
            padding: 8px 10px !important;
            color: var(--text-secondary);
        }

        .child-indicator-label {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            color: #95a5a6;
            font-size: 0.78rem;
            font-weight: 700;
            letter-spacing: 0.02em;
            padding-left: 20px;
            white-space: nowrap;
        }

        .child-indicator-label i {
            color: #e74c3c;
            font-size: 0.75rem;
        }

        .parent-toggle-btn {
            background: none;
            border: 1px solid rgba(255, 255, 255, 0.15);
            color: var(--text-primary);
            border-radius: 6px;
            padding: 4px 10px;
            font-size: 0.75rem;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            transition: all 0.2s;
        }

        .parent-toggle-btn:hover {
            background: rgba(255, 255, 255, 0.1);
            border-color: #e74c3c;
        }

        .parent-toggle-btn i {
            transition: transform 0.2s ease;
        }

        .parent-toggle-btn.collapsed i {
            transform: rotate(-90deg);
        }

        .print-only-row {
            display: none !important;
        }

        /* Trend Chart */
        .trend-wrapper {
            height: 200px;
            display: flex;
            align-items: flex-end;
            padding-top: 20px;
        }

        .trend-chart-list {
            display: flex;
            align-items: flex-end;
            gap: 5px;
            height: 100%;
            width: 100%;
            overflow-x: auto;
            padding-bottom: 20px;
        }

        .trend-bar-wrapper {
            flex: 1;
            min-width: 25px;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 10px;
            height: 100%;
            justify-content: flex-end;
        }

        .trend-bar {
            width: 80%;
            background: linear-gradient(to top, #c0392b, #e74c3c);
            border-radius: 4px 4px 0 0;
            transition: height 0.3s ease;
            cursor: pointer;
        }

        .trend-bar:hover {
            background: #ff5e5e;
        }

        .trend-label {
            font-size: 0.7rem;
            color: var(--text-secondary);
        }

        /* Pagination */
        .pagination {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 10px;
            margin-top: 30px;
            padding: 20px 0;
        }

        .page-link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 35px;
            height: 35px;
            padding: 0 10px;
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            color: var(--text-secondary);
            text-decoration: none;
            border-radius: 6px;
            font-size: 0.9rem;
            transition: all 0.2s;
        }

        .page-link:hover {
            background: var(--bg-primary);
            color: var(--text-primary);
            border-color: #e74c3c;
        }

        .page-link.active {
            background: #e74c3c;
            color: #fff;
            border-color: #e74c3c;
        }

        .page-info {
            color: var(--text-secondary);
            font-size: 0.9rem;
        }


        /* --- OPTIMIZED PRINT STYLES FOR LANDSCAPE REPORTS (LONG PAPER 8.5 x 13 INCHES) --- */
        @page {
            size: 330.2mm 215.9mm;
            /* Long Paper / Folio (8.5 x 13 inches) Landscape */
            margin: 6mm;
        }

        .health-report-table {
            table-layout: fixed;
        }

        .health-report-table th,
        .health-report-table td {
            padding: 9px 10px;
        }

        .health-report-table th:nth-child(1),
        .health-report-table td:nth-child(1) {
            width: 29%;
        }

        .health-report-table th:nth-child(2),
        .health-report-table td:nth-child(2) {
            width: 13%;
        }

        .health-report-table th:nth-child(3),
        .health-report-table td:nth-child(3) {
            width: 14%;
        }

        .health-report-table th:nth-child(4),
        .health-report-table td:nth-child(4) {
            width: 9%;
        }

        .health-report-table th:nth-child(5),
        .health-report-table td:nth-child(5) {
            width: 7%;
        }

        .health-report-table th:nth-child(6),
        .health-report-table td:nth-child(6) {
            width: 8%;
        }

        .health-report-table th:nth-child(7),
        .health-report-table td:nth-child(7) {
            width: 11%;
        }

        .health-report-table th:nth-child(8),
        .health-report-table td:nth-child(8) {
            width: 9%;
        }

        .health-report-table .parent-badge-tag,
        .health-report-table .badge,
        .health-report-table .btn {
            white-space: nowrap;
        }

        .health-report-table td:first-child>div {
            min-width: 0;
        }

        .health-report-table td:first-child strong {
            overflow-wrap: anywhere;
        }

        @media print {

            :root,
            html,
            body,
            body * {
                --text-primary: #000000 !important;
                --text-secondary: #000000 !important;
                --text-muted: #000000 !important;
                --text-dark: #000000 !important;
                --text-light: #000000 !important;
                --border-color: #777777 !important;
                color: #000000 !important;
                -webkit-text-fill-color: #000000 !important;
                opacity: 1 !important;
            }

            html,
            body {
                background: #ffffff !important;
                color: #000000 !important;
                margin: 0 !important;
                padding: 0 !important;
                font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Arial, sans-serif !important;
                font-size: 10pt !important;
            }

            body * {
                box-shadow: none !important;
                text-shadow: none !important;
                color: #000000 !important;
                background: transparent !important;
                border-color: #cccccc !important;
            }

            /* Force all report containers visible without breaking table display */
            .card,
            .report-table-wrapper,
            .xread-report-body,
            .xread-stat-card,
            .shift-report-banner,
            .summary-box {
                display: block !important;
                visibility: visible !important;
                height: auto !important;
                width: auto !important;
                max-width: 100% !important;
                overflow: visible !important;
                color: #000000 !important;
                background: transparent !important;
            }

            .main-content {
                display: block !important;
                width: 100% !important;
                max-width: 100% !important;
                margin: 0 !important;
                padding: 0 !important;
                background: #ffffff !important;
            }

            .reports-nav-container,
            .hub-container,
            .summary-grid,
            .activity-filter-card,
            .activity-filter-form,
            .filters,
            .filter-actions,
            .report-actions,
            .pagination,
            .page-header,
            .page-info,
            .page-link,
            .no-print,
            #sidebar,
            .sidebar,
            button,
            form,
            input,
            select,
            .modal,
            .print-only-footer,
            .alert {
                display: none !important;
                visibility: hidden !important;
                height: 0 !important;
                width: 0 !important;
                margin: 0 !important;
                padding: 0 !important;
                overflow: hidden !important;
            }

            .card {
                background: transparent !important;
                border: none !important;
                box-shadow: none !important;
                padding: 0 !important;
                margin: 0 !important;
            }

            .print-only-header {
                display: flex !important;
                align-items: flex-start !important;
                justify-content: flex-start !important;
                gap: 16px !important;
                margin: 0 0 10px 0 !important;
                padding: 0 0 8px 0 !important;
                border-bottom: 2px solid #111111 !important;
                width: 100% !important;
                color: #000000 !important;
            }

            .print-only-header img {
                max-width: 72px !important;
                max-height: 48px !important;
                object-fit: contain !important;
            }

            .print-only-header h1 {
                margin: 0 0 2px 0 !important;
                font-size: 1.2rem !important;
                font-weight: 800 !important;
                color: #000000 !important;
                text-transform: uppercase !important;
            }

            .print-only-header h2 {
                margin: 2px 0 4px 0 !important;
                font-size: 1rem !important;
                font-weight: 700 !important;
                color: #b0100d !important;
                border-bottom: 1px solid #d9d9d9 !important;
                padding-bottom: 3px !important;
            }

            .print-meta-grid {
                display: flex !important;
                flex-wrap: wrap !important;
                gap: 4px 16px !important;
                font-size: 0.85rem !important;
                color: #111111 !important;
            }

            .report-table,
            #reportTable {
                display: table !important;
                width: 100% !important;
                border-collapse: collapse !important;
                margin-top: 6px !important;
                margin-bottom: 10px !important;
                table-layout: auto !important;
                page-break-inside: auto !important;
            }

            .report-table thead,
            #reportTable thead {
                display: table-header-group !important;
            }

            .report-table tbody,
            #reportTable tbody {
                display: table-row-group !important;
            }

            .report-table tbody tr,
            #reportTable tbody tr {
                display: table-row !important;
                page-break-inside: avoid !important;
                break-inside: avoid !important;
            }

            .report-table thead th,
            #reportTable thead th {
                display: table-cell !important;
                background: #eef2f6 !important;
                color: #000000 !important;
                font-weight: 800 !important;
                font-size: 0.68rem !important;
                text-transform: uppercase !important;
                letter-spacing: 0.02em !important;
                border: 1px solid #222222 !important;
                padding: 4px 6px !important;
                text-align: left !important;
                white-space: nowrap !important;
            }

            .report-table td,
            #reportTable td,
            .report-table td *,
            #reportTable td *,
            .report-table th,
            #reportTable th,
            .report-table th * {
                color: #000000 !important;
                opacity: 1 !important;
                text-shadow: none !important;
            }

            .report-table td,
            #reportTable td {
                display: table-cell !important;
                color: #000000 !important;
                font-size: 0.7rem !important;
                border: 1px solid #777777 !important;
                padding: 4px 5px !important;
                vertical-align: middle !important;
                word-break: normal !important;
                word-wrap: normal !important;
            }

            .report-table .no-print,
            #reportTable .no-print,
            .report-table th.no-print,
            .report-table td.no-print {
                display: none !important;
            }

            .status-badge,
            .badge,
            .variance-badge,
            .activity-badge,
            .btn {
                border: 1px solid #111111 !important;
                background: #ffffff !important;
                color: #000000 !important;
                font-weight: 700 !important;
                padding: 2px 5px !important;
                border-radius: 4px !important;
                font-size: 0.65rem !important;
                white-space: nowrap !important;
                opacity: 1 !important;
                display: inline-block !important;
            }

            .day-group-row,
            .day-group-row td,
            .day-group-row td * {
                background: #eef2f6 !important;
                color: #000000 !important;
                font-weight: 800 !important;
            }

            /* Hierarchical Inventory Movement Print Styles */
            .parent-entry-row,
            #reportTable tbody tr.parent-entry-row {
                background: #eef2f6 !important;
                border-top: 2px solid #000000 !important;
                border-bottom: 1px solid #777777 !important;
                page-break-inside: avoid !important;
                break-inside: avoid !important;
            }

            .parent-entry-row td,
            #reportTable tbody tr.parent-entry-row td {
                font-weight: 800 !important;
                color: #000000 !important;
                background: #eef2f6 !important;
                padding: 6px 6px !important;
                font-size: 0.72rem !important;
            }

            .parent-badge-tag {
                border: 1px solid #000000 !important;
                background: #ffffff !important;
                color: #000000 !important;
            }

            .print-only-tag {
                display: inline !important;
            }

            .print-only-row,
            .child-movement-row,
            #reportTable tbody tr.print-only-row,
            #reportTable tbody tr.child-movement-row {
                display: table-row !important;
                visibility: visible !important;
                background: #ffffff !important;
                page-break-inside: avoid !important;
                break-inside: avoid !important;
            }

            .child-movement-row td,
            #reportTable tbody tr.child-movement-row td {
                color: #000000 !important;
                background: #ffffff !important;
                padding: 4px 6px !important;
                font-size: 0.68rem !important;
                border-bottom: 1px dashed #aaaaaa !important;
            }

            .child-indicator-label {
                padding-left: 15px !important;
                color: #000000 !important;
                font-weight: 700 !important;
            }

            .child-indicator-label i {
                display: none !important;
            }
        }

        /* --- HUB STYLES (ULTRA-COMPACT STATUS BAR) --- */
        .hub-container {
            padding: 5px 0;
            animation: fadeIn 0.6s cubic-bezier(0.16, 1, 0.3, 1);
        }

        .report-hub-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(180px, 1fr));
            gap: 10px;
            padding: 5px;
        }

        .hub-card {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 10px;
            padding: 10px 14px;
            text-decoration: none;
            display: flex;
            align-items: center;
            gap: 12px;
            transition: all 0.3s ease;
            position: relative;
            overflow: hidden;
        }

        .hub-card:hover {
            transform: translateY(-2px);
            border-color: #ff4d4d;
            background: var(--bg-primary);
        }

        .hub-card-icon {
            width: 32px;
            height: 32px;
            background: rgba(255, 77, 77, 0.1);
            color: #ff4d4d;
            border-radius: 6px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1rem;
            flex-shrink: 0;
        }

        .fa-heart-pulse {
            animation: heartPulse 2s infinite;
        }

        @keyframes heartPulse {

            0%,
            100% {
                transform: scale(1);
                opacity: 1;
            }

            50% {
                transform: scale(1.1);
                opacity: 0.8;
            }
        }

        .hub-card-info {
            display: flex;
            flex-direction: column;
            gap: 0;
            flex-grow: 1;
            overflow: hidden;
        }

        .hub-card-label {
            color: var(--text-secondary);
            font-weight: 500;
            font-size: 0.75rem;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .hub-card-metric {
            color: var(--text-primary);
            font-size: 0.95rem;
            font-weight: 700;
        }

        .hub-card-category {
            display: none;
        }

        .activity-filter-card {
            display: flex;
            flex-wrap: wrap;
            gap: 15px;
            align-items: flex-end;
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 12px;
            padding: 12px 16px 14px;
            box-shadow: var(--shadow);
        }

        .activity-filter-card>form {
            display: flex;
            flex-wrap: wrap;
            gap: 15px;
            width: 100%;
            align-items: flex-end;
        }

        .activity-filter-card>form>div:not(.filter-actions) {
            flex: 1 1 160px;
            min-width: 120px;
            padding: 0;
        }

        .activity-filter-card label {
            display: block;
            margin-bottom: 6px;
            color: var(--text-secondary);
            font-size: 11px;
            font-weight: 700;
        }

        .activity-filter-card input[type="text"],
        .activity-filter-card input[type="date"],
        .activity-filter-card select,
        .activity-filter-card .date-picker,
        .activity-filter-card .flatpickr-input,
        .activity-filter-card .flatpickr-alt {
            width: 100%;
            padding: 5px 8px;
            border-radius: 6px;
            border: 1px solid var(--border-color);
            background: var(--bg-primary);
            color: var(--text-primary);
            font-size: 12px;
            height: 32px;
            box-sizing: border-box;
        }

        .activity-filter-card input::placeholder {
            color: var(--text-secondary);
            opacity: 0.7;
        }

        .activity-filter-card .filter-actions {
            display: flex;
            flex-direction: row;
            justify-content: flex-end;
            gap: 6px;
            flex: 0 0 auto;
            margin-left: auto;
            align-items: center;
            padding: 0;
        }

        /* Activity badge variants */
        .activity-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            color: #fff;
            padding: 6px 12px;
            border-radius: 18px;
            font-size: 0.78rem;
            font-weight: 700;
            white-space: nowrap;
        }

        .activity-badge-refund {
            background: #e74c3c;
        }

        .activity-badge-sale {
            background: #2ecc71;
        }

        .activity-badge-po {
            background: #3498db;
        }

        .activity-badge-cart {
            background: #9b59b6;
        }

        .activity-badge-damaged {
            background: #e67e22;
        }

        .activity-badge-adjust {
            background: #f1c40f;
            background: #1abc9c;
            color: #222;
        }

        .activity-filter-card .filter-actions .note {
            color: var(--text-secondary);
            font-size: 0.85rem;
            margin: 0;
            line-height: 1.4;
        }

        @media (max-width: 1100px) {
            .activity-filter-card>form>div {
                flex: 1 1 100%;
            }
        }

        @media (max-width: 720px) {
            .activity-filter-card {
                grid-template-columns: 1fr;
            }
        }

        @keyframes fadeIn {
            from {
                opacity: 0;
                transform: translateY(10px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        /* ── Activity Log Bar Chart (Clustered Multi-Series Layout) ──── */
        .activity-bar-chart {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 14px;
            padding: 20px 24px 22px;
            margin-bottom: 18px;
            box-shadow: 0 4px 14px rgba(0, 0, 0, 0.15);
        }

        .activity-bar-chart-header {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            margin-bottom: 12px;
        }

        .activity-bar-chart-header h3 {
            margin: 0 0 3px 0;
            font-size: 0.98rem;
            font-weight: 800;
            color: var(--text-primary);
            letter-spacing: -0.01em;
        }

        .activity-bar-chart-header span {
            font-size: 0.77rem;
            color: var(--text-secondary);
        }

        .activity-bar-chart-total {
            text-align: right;
        }

        .activity-bar-chart-total .total-num {
            display: block;
            font-size: 1.45rem;
            font-weight: 800;
            color: var(--text-primary);
            line-height: 1;
        }

        .activity-bar-chart-total .total-lbl {
            font-size: 0.72rem;
            color: var(--text-secondary);
            text-transform: uppercase;
            letter-spacing: 0.06em;
        }

        /* Top Color Legend */
        .activity-bar-legend {
            display: flex;
            align-items: center;
            gap: 16px;
            margin-bottom: 18px;
            padding-bottom: 10px;
            border-bottom: 1px dashed rgba(255, 255, 255, 0.08);
            flex-wrap: wrap;
        }

        .activity-bar-legend .legend-item {
            display: flex;
            align-items: center;
            gap: 7px;
            font-size: 0.76rem;
            font-weight: 600;
            color: var(--text-secondary);
        }

        .activity-bar-legend .legend-dot {
            width: 10px;
            height: 10px;
            border-radius: 3px;
            display: inline-block;
            box-shadow: 0 0 4px rgba(0, 0, 0, 0.3);
        }

        .activity-bar-legend .legend-count {
            color: var(--text-primary);
            font-weight: 700;
            font-size: 0.75rem;
        }

        /* Plot Container */
        .activity-bar-chart-plot {
            display: flex;
            align-items: flex-end;
            gap: 4px;
            height: 140px;
            padding-bottom: 28px;
            position: relative;
            border-bottom: 2px solid rgba(255, 255, 255, 0.12);
        }

        /* Horizontal gridlines background */
        .activity-bar-chart-plot::before {
            content: '';
            position: absolute;
            inset: 0 0 28px 0;
            background-image: repeating-linear-gradient(to bottom,
                    rgba(255, 255, 255, 0.05),
                    rgba(255, 255, 255, 0.05) 1px,
                    transparent 1px,
                    transparent 25%);
            pointer-events: none;
        }

        /* Mode-specific Plot Alignments & Contiguous Spacing */
        .activity-bar-chart-year .activity-bar-chart-plot {
            justify-content: center;
            gap: 40px;
        }

        .activity-bar-chart-month .activity-bar-chart-plot {
            justify-content: center;
            gap: 6px;
        }

        .activity-bar-chart-day .activity-bar-chart-plot {
            justify-content: space-between;
            gap: 2px;
        }

        /* Group container for multi-series period slots */
        .activity-bar-group {
            flex: 0 0 auto;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: flex-end;
            height: 100%;
            position: relative;
            min-width: 0;
        }

        .activity-bar-chart-month .activity-bar-group {
            flex: 0 0 72px;
            max-width: 72px;
        }

        .activity-bar-chart-year .activity-bar-group {
            flex: 0 0 160px;
            max-width: 160px;
        }

        .activity-bar-chart-day .activity-bar-group {
            flex: 1;
        }

        .activity-bar-cluster {
            display: flex;
            align-items: flex-end;
            gap: 2px;
            height: 100%;
            width: 100%;
            justify-content: center;
        }

        .activity-bar-chart-month .activity-bar-cluster {
            gap: 3px;
        }

        .activity-bar-chart-year .activity-bar-cluster {
            gap: 6px;
        }

        /* Flexible Bar Item */
        .activity-bar-item {
            flex: 1;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: flex-end;
            height: 100%;
            position: relative;
            cursor: default;
            min-width: 0;
            width: 100%;
        }

        .activity-bar-chart-day .activity-bar-item {
            max-width: 22px;
        }

        .activity-bar-chart-day .activity-bar-cluster .activity-bar-item {
            max-width: 7px;
        }

        .activity-bar-chart-month .activity-bar-item {
            max-width: 72px;
        }

        .activity-bar-chart-month .activity-bar-cluster .activity-bar-item {
            max-width: 20px;
        }

        .activity-bar-chart-year .activity-bar-item {
            max-width: 160px;
        }

        .activity-bar-chart-year .activity-bar-cluster .activity-bar-item {
            max-width: 48px;
        }

        .activity-bar-track {
            width: 100%;
            flex: 1;
            display: flex;
            align-items: flex-end;
            border-radius: 3px 3px 0 0;
            overflow: visible;
            position: relative;
        }

        .activity-bar-fill {
            width: 100%;
            border-radius: 3px 3px 0 0;
            min-height: 3px;
            transition: height 0.45s cubic-bezier(.4, 0, .2, 1), opacity 0.2s;
            position: relative;
        }

        .activity-bar-fill::after {
            content: '';
            position: absolute;
            inset: 0;
            background: linear-gradient(to bottom, rgba(255, 255, 255, 0.25) 0%, transparent 65%);
            border-radius: inherit;
            pointer-events: none;
        }

        .activity-bar-item:hover .activity-bar-fill {
            opacity: 0.88;
            filter: brightness(1.18);
        }

        .activity-bar-value {
            font-size: 0.62rem;
            font-weight: 700;
            color: var(--text-secondary);
            margin-bottom: 2px;
            line-height: 1;
            transition: color 0.15s;
            white-space: nowrap;
        }

        .activity-bar-chart-day .activity-bar-value {
            font-size: 0.58rem;
        }

        .activity-bar-item:hover .activity-bar-value {
            color: var(--text-primary);
        }

        /* Zero values: dim appearance */
        .activity-bar-item[data-zero="1"] .activity-bar-fill {
            opacity: 0.14;
            background: var(--border-color) !important;
        }

        .activity-bar-item[data-zero="1"] .activity-bar-value {
            opacity: 0;
        }

        .activity-bar-label {
            position: absolute;
            bottom: -22px;
            left: 50%;
            transform: translateX(-50%);
            font-size: 0.66rem;
            font-weight: 600;
            color: var(--text-secondary);
            white-space: nowrap;
            text-align: center;
            line-height: 1;
        }

        .activity-bar-chart-day .activity-bar-label {
            font-size: 0.62rem;
        }

        /* Tooltip on hover */
        .activity-bar-item::after {
            content: attr(title);
            display: none;
            position: absolute;
            bottom: calc(100% + 6px);
            left: 50%;
            transform: translateX(-50%);
            background: rgba(15, 18, 25, 0.94);
            color: #fff;
            font-size: 0.72rem;
            font-weight: 600;
            padding: 4px 10px;
            border-radius: 6px;
            white-space: nowrap;
            z-index: 50;
            pointer-events: none;
            box-shadow: 0 4px 14px rgba(0, 0, 0, 0.4);
            border: 1px solid var(--border-color);
        }

        .activity-bar-item:hover::after {
            display: block;
        }

        /* Tooltip on hover */
        .activity-bar-item::after {
            content: attr(title);
            display: none;
            position: absolute;
            bottom: calc(100% + 6px);
            left: 50%;
            transform: translateX(-50%);
            background: rgba(15, 18, 25, 0.92);
            color: #fff;
            font-size: 0.72rem;
            font-weight: 600;
            padding: 4px 10px;
            border-radius: 6px;
            white-space: nowrap;
            z-index: 50;
            pointer-events: none;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.35);
        }

        .activity-bar-item:hover::after {
            display: block;
        }

        @media print {
            .activity-bar-chart {
                display: block !important;
                visibility: visible !important;
                page-break-inside: avoid;
                break-inside: avoid;
                margin: 0 0 14px !important;
                padding: 12px 14px 16px !important;
                border: 1px solid #777 !important;
                box-shadow: none !important;
                background: #fff !important;
            }

            .activity-bar-chart * {
                visibility: visible !important;
            }

            .activity-bar-chart-plot {
                display: flex !important;
                align-items: flex-end !important;
                overflow: visible !important;
                height: 130px !important;
                padding-bottom: 24px !important;
                border-bottom: 2px solid #555 !important;
            }

            .activity-bar-group,
            .activity-bar-item {
                height: 106px !important;
                flex: 1 1 0 !important;
                min-width: 0 !important;
                max-width: none !important;
                position: relative !important;
            }

            .activity-bar-cluster {
                height: 106px !important;
            }

            .activity-bar-track {
                height: 92px !important;
                flex: none !important;
                background: #f0f0f0 !important;
                overflow: visible !important;
                border-radius: 3px 3px 0 0 !important;
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
                color-adjust: exact !important;
            }

            .activity-bar-fill {
                display: block !important;
                opacity: 1 !important;
                min-height: 3px !important;
                border-radius: 3px 3px 0 0 !important;
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
                color-adjust: exact !important;
            }

            .activity-bar-chart-year .activity-bar-group {
                flex: 0 1 150px !important;
            }

            .activity-bar-chart-day .activity-bar-group {
                flex: 1 1 0 !important;
            }

            .activity-bar-item[data-zero="1"] .activity-bar-fill {
                background: #f0f0f0 !important;
                opacity: 0.25 !important;
            }

            .activity-bar-legend {
                display: flex !important;
                align-items: center !important;
                gap: 16px !important;
                margin-bottom: 12px !important;
                padding-bottom: 8px !important;
                border-bottom: 1px dashed #ccc !important;
                flex-wrap: wrap !important;
                visibility: visible !important;
            }

            .activity-bar-legend .legend-item {
                display: inline-flex !important;
                align-items: center !important;
                gap: 6px !important;
                font-size: 8.5pt !important;
                font-weight: 600 !important;
                color: #222 !important;
                visibility: visible !important;
            }

            .activity-bar-legend .legend-dot {
                width: 10px !important;
                height: 10px !important;
                border-radius: 3px !important;
                display: inline-block !important;
                box-shadow: none !important;
                border: 1px solid rgba(0, 0, 0, 0.15) !important;
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
                color-adjust: exact !important;
                visibility: visible !important;
            }

            .activity-bar-legend .legend-count {
                color: #000 !important;
                font-weight: 700 !important;
                font-size: 8.5pt !important;
                visibility: visible !important;
            }

            .activity-bar-chart-header,
            .activity-bar-chart-header h3,
            .activity-bar-chart-header span,
            .activity-bar-chart-total .total-num,
            .activity-bar-chart-total .total-lbl,
            .activity-bar-value,
            .activity-bar-label {
                color: #000 !important;
                visibility: visible !important;
            }
        }

        /* Responsive Adjustments */
        @media (max-width: 768px) {
            .reports-nav-list {
                flex-direction: column;
                width: 100%;
            }

            .nav-item-dropdown {
                width: 100%;
            }

            .dropdown-menu {
                position: static;
                width: 100%;
                box-shadow: none;
                border: 1px solid var(--border-color);
                margin-left: 0;
                padding-left: 0;
                border-radius: 6px;
            }

            .nav-category-toggle {
                justify-content: space-between;
                width: 100%;
            }

            .report-hub-grid {
                grid-template-columns: 1fr;
            }
        }

        /* ── Reports-page modal theming ── */
        .rpt-modal-content {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            color: var(--text-primary);
            margin: 5% auto;
            padding: 20px;
            border-radius: 12px;
            box-shadow: 0 5px 30px rgba(0, 0, 0, 0.35);
        }

        .rpt-modal-content.w-70 {
            width: 70%;
        }

        .rpt-modal-content.w-60 {
            width: 60%;
        }

        .rpt-modal-content.w-50 {
            width: 50%;
        }

        .rpt-modal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
            border-bottom: 1px solid var(--border-color);
            padding-bottom: 10px;
        }

        .rpt-modal-header h2 {
            margin: 0;
            color: var(--text-primary);
        }

        .rpt-modal-close {
            color: var(--text-secondary);
            font-size: 28px;
            font-weight: bold;
            cursor: pointer;
            line-height: 1;
            transition: color 0.2s;
        }

        .rpt-modal-close:hover {
            color: var(--text-primary);
        }

        .rpt-modal-footer {
            margin-top: 20px;
            text-align: right;
        }

        .rpt-modal-body {
            max-height: 500px;
            overflow-y: auto;
        }

        /* report-table inside modals */
        .report-table {
            width: 100%;
            border-collapse: collapse;
        }

        .report-table th,
        .report-table td {
            padding: 8px 12px;
            border-bottom: 1px solid var(--border-color);
            color: var(--text-primary);
            font-size: 0.9rem;
        }

        .report-table thead th {
            background: var(--bg-primary);
            font-weight: 600;
        }

        .filters {
            background: linear-gradient(180deg, rgba(255, 255, 255, 0.02), rgba(255, 255, 255, 0.01));
            border: 1px solid var(--border-color);
            border-radius: 12px;
            padding: 10px 16px;
            box-shadow: 0 8px 20px rgba(0, 0, 0, 0.18);
            margin-bottom: 16px;
        }

        .filter-group {
            min-width: 140px;
        }

        .filter-group label {
            color: var(--text-secondary);
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            margin-bottom: 4px;
            font-weight: 700;
        }

        .filter-group input[type="date"],
        .filter-group select {
            background: rgba(17, 20, 28, 0.96);
            border: 1px solid var(--border-color);
            border-radius: 6px;
            height: 32px;
            padding: 0 8px;
            color: var(--text-primary);
            font-size: 12px;
            transition: all 0.2s ease;
            appearance: none;
            -webkit-appearance: none;
            -moz-appearance: none;
            background-image: linear-gradient(45deg, transparent 50%, #d5d9df 50%), linear-gradient(135deg, #d5d9df 50%, transparent 50%);
            background-position: calc(100% - 14px) calc(50% - 2px), calc(100% - 8px) calc(50% - 2px);
            background-size: 6px 6px, 6px 6px;
            background-repeat: no-repeat;
        }

        .filter-group select option {
            background: #11141c;
            color: var(--text-primary);
            padding: 10px 12px;
        }

        .filter-group input[type="date"]:focus,
        .filter-group select:focus {
            border-color: #d63c2f;
            box-shadow: 0 0 0 3px rgba(214, 60, 47, 0.12);
            outline: none;
        }

        .summary-grid {
            gap: 16px;
            margin-bottom: 20px;
        }

        .summary-box {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 10px;
            padding: 12px 14px;
            min-height: 70px;
            display: flex;
            flex-direction: column;
            justify-content: center;
            box-shadow: var(--shadow-sm);
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        }

        .summary-box:hover {
            transform: translateY(-2px);
            border-color: var(--accent-primary);
            box-shadow: var(--shadow-md);
        }

        .summary-box h4 {
            margin: 0 0 4px 0;
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: var(--text-secondary);
            font-weight: 700;
        }

        .summary-box .value {
            font-size: clamp(1.15rem, 2vw, 1.35rem);
            font-weight: 800;
            color: var(--text-primary);
            letter-spacing: -0.03em;
        }

        .report-table {
            border: 1px solid var(--border-color);
            border-radius: 8px;
            overflow: hidden;
            background: rgba(255, 255, 255, 0.01);
        }

        .report-table thead th {
            background: linear-gradient(180deg, rgba(255, 255, 255, 0.04), rgba(255, 255, 255, 0.02));
            color: var(--text-primary);
            font-size: 10px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            border-bottom: 1px solid var(--border-color);
            padding: 6px 8px;
            white-space: nowrap;
        }

        .report-table tbody td {
            padding: 4px 8px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.04);
            vertical-align: middle;
            font-size: 11px;
            white-space: nowrap;
            line-height: 1.25;
        }

        .report-table tbody tr:hover {
            background: rgba(214, 60, 47, 0.04);
        }

        .status-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 120px;
            padding: 6px 10px;
            border-radius: 999px;
            font-size: 0.72rem;
            font-weight: 800;
            letter-spacing: 0.04em;
            text-transform: uppercase;
        }

        .status-completed,
        .status-complete {
            background: rgba(46, 157, 82, 0.15);
            color: #7ae0a4;
        }

        .status-cancelled,
        .status-canceled,
        .status-void-transaction {
            background: rgba(239, 68, 68, 0.12);
            color: #ff8d8d;
        }

        .status-pending,
        .status-payment-verification,
        .status-preparing-order {
            background: rgba(240, 173, 78, 0.12);
            color: #f9c56b;
        }

        .status-delivered,
        .status-delivery-confirmation-pending,
        .status-voided {
            background: rgba(59, 130, 246, 0.12);
            color: #8ab6ff;
        }

        .badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background: rgba(255, 255, 255, 0.06);
            border: 1px solid var(--border-color);
            border-radius: 999px;
            font-size: 0.7rem;
            font-weight: 700;
            padding: 4px 8px;
            letter-spacing: 0.03em;
        }

        /* ── Shift Report Enhanced Stat Cards ── */
        .shift-report-banner {
            display: flex;
            align-items: center;
            gap: 16px;
            background: linear-gradient(135deg, rgba(214, 60, 47, 0.12) 0%, rgba(214, 60, 47, 0.04) 100%);
            border: 1px solid rgba(214, 60, 47, 0.25);
            border-radius: 14px;
            padding: 18px 24px;
            margin-bottom: 20px;
        }

        .shift-report-banner .banner-icon {
            width: 52px;
            height: 52px;
            background: linear-gradient(135deg, #d63c2f, #a01e14);
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.4rem;
            color: #fff;
            flex-shrink: 0;
            box-shadow: 0 4px 14px rgba(214, 60, 47, 0.35);
        }

        .shift-report-banner .banner-text h2 {
            margin: 0 0 4px 0;
            font-size: 1.15rem;
            font-weight: 800;
            color: var(--text-primary);
        }

        .shift-report-banner .banner-text p {
            margin: 0;
            font-size: 0.85rem;
            color: var(--text-secondary);
        }

        .shift-report-banner .banner-meta {
            margin-left: auto;
            text-align: right;
        }

        .shift-report-banner .banner-meta .meta-date {
            font-size: 0.8rem;
            color: var(--text-secondary);
            white-space: nowrap;
        }

        .shift-report-banner .banner-meta .meta-cashier {
            font-size: 0.92rem;
            font-weight: 700;
            color: var(--text-primary);
        }

        .xread-stat-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 16px;
            margin-bottom: 24px;
            animation: fadeIn 0.5s ease;
        }

        .xread-stat-card {
            background: linear-gradient(160deg, rgba(255, 255, 255, 0.03) 0%, rgba(255, 255, 255, 0.01) 100%);
            border: 1px solid var(--border-color);
            border-radius: 10px;
            padding: 14px 16px;
            display: flex;
            align-items: flex-start;
            gap: 12px;
            transition: transform 0.25s ease, box-shadow 0.25s ease;
            position: relative;
            overflow: hidden;
        }

        .xread-stat-card::before {
            content: '';
            position: absolute;
            inset: 0;
            border-radius: 10px;
            opacity: 0;
            transition: opacity 0.25s;
        }

        .xread-stat-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 12px 30px rgba(0, 0, 0, 0.25);
        }

        .xread-stat-card .card-icon {
            width: 36px;
            height: 36px;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1rem;
            flex-shrink: 0;
        }

        .xread-stat-card.ic-default .card-icon {
            background: rgba(214, 60, 47, 0.15);
            color: #d63c2f;
        }

        .xread-stat-card.ic-green .card-icon {
            background: rgba(46, 157, 82, 0.15);
            color: #2e9d52;
        }

        .xread-stat-card.ic-amber .card-icon {
            background: rgba(240, 173, 78, 0.15);
            color: #f0ad4e;
        }

        .xread-stat-card.ic-blue .card-icon {
            background: rgba(59, 130, 246, 0.15);
            color: #3b82f6;
        }

        .xread-stat-card.ic-purple .card-icon {
            background: rgba(139, 92, 246, 0.15);
            color: #8b5cf6;
        }

        .xread-stat-card .card-body {
            flex: 1;
        }

        .xread-stat-card .card-label {
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: var(--text-secondary);
            margin-bottom: 4px;
        }

        .xread-stat-card .card-value {
            font-size: clamp(1.15rem, 2vw, 1.35rem);
            font-weight: 800;
            color: var(--text-primary);
            letter-spacing: -0.03em;
            line-height: 1.1;
        }

        .xread-stat-card.ic-default .card-value {
            color: #d63c2f;
        }

        .xread-stat-card.ic-green .card-value {
            color: #2e9d52;
        }

        .xread-stat-card.ic-amber .card-value {
            color: #f0ad4e;
        }

        .xread-stat-card.ic-blue .card-value {
            color: #3b82f6;
        }

        .xread-stat-card.ic-purple .card-value {
            color: #8b5cf6;
        }
    </style>
</head>

<body>

    <?php include 'includes/sidebar.php'; ?>

    <div class="main-content">
        <?php if ($report_type): ?>
            <?php
            $catName = '';
            if (!empty($category_filter) && !empty($categories)) {
                foreach ($categories as $c) {
                    if ($c['Category_ID'] == $category_filter) {
                        $catName = $c['Category_Name'];
                        break;
                    }
                }
            }
            ?>
            <!-- Professional Print Header (Visible only on print) -->
            <div class="print-only-header" style="display:none;">
                <div style="flex:0 0 85px; margin-top:20px;">
                    <img src="IMAGES/koslogo.png" alt="Logo" style="max-width:85px; max-height:45px; object-fit:contain;">
                </div>
                <div style="flex:1;">
                    <div style="display:flex; justify-content:space-between; align-items:baseline;">
                        <h1 style="margin:0; font-size:1.3rem; font-weight:800; color:#000; text-transform:uppercase;">Kicks
                            on the South</h1>

                    </div>
                    <h2
                        style="margin:2px 0 6px 0; font-size:1.05rem; color:#b0100d; font-weight:700; border-bottom:1px solid #ddd; padding-bottom:3px;">
                        <?php echo htmlspecialchars($reportTitle); ?>
                    </h2>
                    <div class="print-meta-grid">
                        <div><strong>Report Period:</strong>
                            <?php echo $is_date_filter ? date('M d, Y', strtotime($date_from)) . ' to ' . date('M d, Y', strtotime($date_to)) : 'All Records'; ?>
                        </div>
                        <div><strong>Date Generated:</strong>
                            <?php echo date('F d, Y h:i A'); ?>
                        </div>
                        <div><strong>Generated By:</strong>
                            <?php echo htmlspecialchars($Full_Name); ?>
                        </div>
                        <?php if (!empty($catName)): ?>
                            <div><strong>Category:</strong>
                                <?php echo htmlspecialchars($catName); ?>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($brand_filter)): ?>
                            <div><strong>Brand:</strong>
                                <?php echo htmlspecialchars($brand_filter); ?>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($status_filter) && $status_filter !== 'all'): ?>
                            <div><strong>Status:</strong>
                                <?php echo htmlspecialchars(ucwords(strtolower($status_filter))); ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($report_type === 'activity_logs' && !empty($activity_filter) && $activity_filter !== 'all'): ?>
                            <div><strong>Activity Filter:</strong>
                                <?php echo htmlspecialchars(ucwords(str_replace('_', ' ', $activity_filter))); ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($report_type === 'audit_logs' && !empty($activity_filter) && $activity_filter !== 'all'): ?>
                            <div><strong>Audit Type:</strong>
                                <?php echo htmlspecialchars($activity_filter === 'SOD' ? 'Start of Day' : ($activity_filter === 'EOD' ? 'End of Day' : $activity_filter)); ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($report_type === 'customers' && !empty($search)): ?>
                            <div><strong>Search Term:</strong> "
                                <?php echo htmlspecialchars($search); ?>"
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <div class="page-header no-print">
            <p class="date">
                <?php echo date('l, F j, Y'); ?>
            </p>
            <h1 class="page-title">
                <?php echo $report_type ? 'Reports' : 'Command Center'; ?>
            </h1>
            <div class="user-header-info">
                <?php include 'includes/notif_bell.php'; ?>
                <span class="user-name">
                    <?php echo htmlspecialchars($First_Name . ' ' . $Last_Name); ?>
                </span>
                <span class="role-badge <?php echo strtolower($Role); ?>">
                    <?php echo $Role; ?>
                </span>
            </div>
        </div>
        <?php if (!empty($activityHubCards)): ?>
            <!-- Activity Log Shortcut Cards -->
            <div class="hub-container no-print">
                <div class="report-hub-grid">
                    <?php foreach ($activityHubCards as $card): ?>
                        <a href="<?php echo $card['href']; ?>" class="hub-card">
                            <div class="hub-card-icon">
                                <i class="<?php echo $card['icon']; ?>"></i>
                            </div>
                            <div class="hub-card-info">
                                <div class="hub-card-label">
                                    <?php echo htmlspecialchars($card['label']); ?>
                                </div>
                                <div class="hub-card-metric">
                                    <?php echo htmlspecialchars($card['metric']); ?>
                                </div>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <!-- Activity Metrics (shown under Activity Hub for quick access) -->
        <?php if ($report_type === 'activity_logs'): ?>
            <?php
            $af = $activity_filter ?? 'all';
            if ($af === 'sales') {
                $sales_transactions = $summary['total_sales_count'] ?? 0;
                $total_sales = $summary['sales_total_revenue'] ?? $summary['total_sales_amount'] ?? 0;
                $total_items = $summary['sales_units_sold'] ?? 0;
                $total_profit = $summary['sales_total_profit'] ?? 0;
                ?>
                <div class="summary-grid" style="margin-top:18px;">
                    <div class="summary-box">
                        <h4>Sales Transactions</h4>
                        <div class="value"><?php echo htmlspecialchars(number_format($sales_transactions)); ?></div>
                    </div>
                    <div class="summary-box revenue">
                        <h4>Total Sales</h4>
                        <div class="value">₱<?php echo number_format($total_sales, 2); ?></div>
                    </div>
                    <div class="summary-box">
                        <h4>Total Items Sold</h4>
                        <div class="value"><?php echo htmlspecialchars(number_format($total_items)); ?></div>
                    </div>
                    <div class="summary-box profit">
                        <h4>Total Profit</h4>
                        <div class="value">₱<?php echo number_format($total_profit, 2); ?></div>
                    </div>
                </div>
                <?php
            } elseif ($af === 'return to vendor') {
                $rtv_requests = $summary['rtv_requests'] ?? 0;
                $rtv_approved = $summary['rtv_approved'] ?? 0;
                $rtv_rejected = $summary['rtv_rejected'] ?? 0;
                $rtv_returned = $summary['rtv_returned'] ?? 0;
                $rtv_completed_value = $summary['rtv_completed_value'] ?? 0;
                ?>
                <div class="summary-grid" style="margin-top:18px;">
                    <div class="summary-box">
                        <h4>RTV Requests</h4>
                        <div class="value"><?php echo htmlspecialchars(number_format($rtv_requests)); ?></div>
                    </div>
                    <div class="summary-box warning">
                        <h4>Approved / Returned</h4>
                        <div class="value"><?php echo htmlspecialchars(number_format($rtv_approved)); ?></div>
                    </div>
                    <div class="summary-box">
                        <h4>Rejected</h4>
                        <div class="value"><?php echo htmlspecialchars(number_format($rtv_rejected)); ?></div>
                    </div>
                    <div class="summary-box profit">
                        <h4>Completed RTVs</h4>
                        <div class="value"><?php echo htmlspecialchars(number_format($rtv_returned)); ?></div>
                    </div>
                    <div class="summary-box revenue">
                        <h4>Completed Value</h4>
                        <div class="value">₱<?php echo number_format($rtv_completed_value, 2); ?></div>
                    </div>
                </div>
                <?php
            } elseif ($af === 'stock_adjustment') {
                $primary_value = $summary['damaged_count'] ?? count($reportData);
                $secondary_value = $summary['total_adjustments'] ?? 0;
                ?>
                <div class="summary-grid" style="margin-top:18px;">
                    <div class="summary-box">
                        <h4>Adjustment Product Logs</h4>
                        <div class="value"><?php echo htmlspecialchars($primary_value); ?></div>
                    </div>
                    <div class="summary-box warning">
                        <h4>Total Adjustments</h4>
                        <div class="value" style="color: #e67e22;"><?php echo htmlspecialchars($secondary_value); ?></div>
                    </div>
                </div>
                <?php
            } elseif ($af === 'returned') {
                ?>
                <div class="summary-grid" style="margin-top:18px;">
                    <div class="summary-box">
                        <h4>Returned Transactions</h4>
                        <div class="value"><?php echo htmlspecialchars($summary['returned_transactions'] ?? 0); ?></div>
                    </div>
                    <div class="summary-box warning">
                        <h4>Total Returned Items</h4>
                        <div class="value" style="color: #e67e22;">
                            <?php echo htmlspecialchars($summary['total_returned_items'] ?? 0); ?>
                        </div>
                    </div>
                    <div class="summary-box revenue">
                        <h4>Total Returned Value</h4>
                        <div class="value">₱<?php echo number_format($summary['total_returned_value'] ?? 0, 2); ?></div>
                    </div>
                </div>
                <?php
            } elseif ($af === 'exchange') {
                ?>
                <div class="summary-grid" style="margin-top:18px;">
                    <div class="summary-box">
                        <h4>Exchange Transactions</h4>
                        <div class="value"><?php echo htmlspecialchars($summary['exchange_transactions'] ?? 0); ?></div>
                    </div>
                </div>
                <?php
            } elseif ($af === 'purchase_orders') {
                ?>
                <div class="summary-grid" style="margin-top:18px;">
                    <div class="summary-box">
                        <h4>Purchase Orders</h4>
                        <div class="value"><?php echo htmlspecialchars($summary['purchase_orders'] ?? 0); ?></div>
                    </div>
                    <div class="summary-box revenue">
                        <h4>Total Purchase Value</h4>
                        <div class="value">₱<?php echo number_format($summary['total_purchase_value'] ?? 0, 2); ?></div>
                    </div>
                </div>
                <?php
            } else {
            }
            ?>
        <?php endif; ?>

        <?php if ($error_msg): ?>
            <div class="alert alert-error">
                <i class="fas fa-exclamation-circle"></i>
                <?php echo htmlspecialchars($error_msg); ?>
            </div>
            <?php
        endif; ?>

        <!-- Shift Report Banner (x_read only) -->
        <?php if ($report_type === 'x_read'): ?>
            <div class="shift-report-banner no-print">
                <div class="banner-icon">
                    <i class="fas fa-cash-register"></i>
                </div>
                <div class="banner-text">
                    <h2>Shift Report</h2>
                    <p><?php echo $Role === 'CASHIER' ? 'Your transactions — walk-in &amp; online orders processed during your shift.' : 'Sales summary across cashier shifts for the selected period.'; ?>
                    </p>
                </div>
                <div class="banner-meta">
                    <div class="meta-cashier"><?php echo htmlspecialchars($First_Name . ' ' . $Last_Name); ?></div>
                    <div class="meta-date"><?php echo date('F j, Y'); ?></div>
                </div>
            </div>
        <?php endif; ?>

        <?php if (in_array($report_type, ['stock_performance', 'stock_movement'])): ?>
            <!-- Inventory Health & Movement Sub-Navigation Tabs -->
            <div class="no-print" style="display:flex; gap:10px; margin: 15px 0 12px 0;">
                <a href="reports.php?report_type=stock_performance"
                    class="btn <?php echo $report_type === 'stock_performance' ? 'btn-primary' : 'btn-secondary'; ?>"
                    style="height:36px; padding:0 18px; font-size:13px; font-weight:700; display:inline-flex; align-items:center; gap:8px; border-radius:20px; text-decoration:none;">
                    <i class="fas fa-heart-pulse"></i> Inventory Health
                </a>
                <a href="reports.php?report_type=stock_movement"
                    class="btn <?php echo $report_type === 'stock_movement' ? 'btn-primary' : 'btn-secondary'; ?>"
                    style="height:36px; padding:0 18px; font-size:13px; font-weight:700; display:inline-flex; align-items:center; gap:8px; border-radius:20px; text-decoration:none;">
                    <i class="fas fa-exchange-alt"></i> Inventory Movement
                </a>
            </div>
        <?php endif; ?>

        <?php if ($report_type === 'customers'): ?>
            <div class="card no-print activity-filter-card">
                <form method="GET" action="reports.php" class="activity-filter-form" id="customerFilterForm">
                    <input type="hidden" name="report_type" value="customers">
                    <div>
                        <label>SEARCH CUSTOMER</label>
                        <input type="text" name="search" placeholder="Name, FB name, or contact"
                            value="<?php echo htmlspecialchars($search ?? ''); ?>">
                    </div>
                    <div>
                        <label>DATE FROM</label>
                        <input type="text" name="date_from" class="date-picker" placeholder="dd/mm/yyyy"
                            value="<?php echo htmlspecialchars($date_from); ?>">
                    </div>
                    <div>
                        <label>DATE TO</label>
                        <input type="text" name="date_to" class="date-picker" placeholder="dd/mm/yyyy"
                            value="<?php echo htmlspecialchars($date_to); ?>">
                    </div>
                    <div>
                        <label>CHART GROUPING</label>
                        <select name="customer_chart_period">
                            <option value="year" <?php echo $customerChartPeriod === 'year' ? 'selected' : ''; ?>>Per Year
                            </option>
                            <option value="month" <?php echo $customerChartPeriod === 'month' ? 'selected' : ''; ?>>Per Month
                            </option>
                            <option value="day" <?php echo $customerChartPeriod === 'day' ? 'selected' : ''; ?>>Per Date
                            </option>
                        </select>
                    </div>
                    <div>
                        <label>CHART YEAR</label>
                        <select name="customer_chart_year">
                            <?php foreach ([2025, 2026] as $chartYear): ?>
                                <option value="<?php echo $chartYear; ?>" <?php echo $customerChartYear === $chartYear ? 'selected' : ''; ?>><?php echo $chartYear; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label>CHART MONTH</label>
                        <select name="customer_chart_month">
                            <?php for ($chartMonth = 1; $chartMonth <= 12; $chartMonth++): ?>
                                <option value="<?php echo $chartMonth; ?>" <?php echo $customerChartMonth === $chartMonth ? 'selected' : ''; ?>><?php echo date('F', mktime(0, 0, 0, $chartMonth, 1)); ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>
                    <div class="filter-actions" style="justify-content:flex-end; gap:6px;">
                        <button type="submit" class="btn btn-primary"
                            style="height:32px; padding:0 10px; font-size:11px; font-weight:600; display:inline-flex; align-items:center; gap:5px; border-radius:6px;">
                            <i class="fas fa-filter"></i> Apply Filter
                        </button>
                        <a href="reports.php?report_type=customers" class="btn btn-secondary report-action-btn"
                            style="height:32px; padding:0 10px; font-size:11px; font-weight:600; display:inline-flex; align-items:center; gap:5px; border-radius:6px; text-decoration:none; border:none; margin:0;">
                            <i class="fas fa-undo"></i> Clear Filters
                        </a>
                        <button type="button" class="print-btn"
                            style="height:32px; padding:0 10px; font-size:11px; font-weight:600; display:inline-flex; align-items:center; gap:5px; border-radius:6px; border:none; margin:0;">
                            <i class="fas fa-print"></i> Print Report
                        </button>
                    </div>
                </form>
            </div>

            <?php
            $customerChartMax = max(1, max($customerChartData));
            $customerChartTotal = array_sum($customerChartData);
            $customerChartTitle = $customerChartPeriod === 'day'
                ? 'New Customer Accounts - ' . date('F', mktime(0, 0, 0, $customerChartMonth, 1)) . ' ' . $customerChartYear
                : 'New Customer Accounts';
            ?>
            <div class="activity-bar-chart activity-bar-chart-<?php echo htmlspecialchars($customerChartPeriod); ?>"
                aria-label="Customer account creation bar chart">
                <div class="activity-bar-chart-header">
                    <div>
                        <h3><?php echo htmlspecialchars($customerChartTitle); ?></h3>
                        <span>Customers who created accounts, grouped per
                            <?php echo htmlspecialchars($customerChartPeriod); ?></span>
                    </div>
                    <div class="activity-bar-chart-total">
                        <span class="total-num"><?php echo number_format($customerChartTotal); ?></span>
                        <span class="total-lbl">New Accounts</span>
                    </div>
                </div>
                <div class="activity-bar-legend">
                    <div class="legend-item">
                        <span class="legend-dot" style="background:#ff4757 !important;"></span>
                        <span>Account Creations</span>
                        <span class="legend-count">(<?php echo number_format($customerChartTotal); ?>)</span>
                    </div>
                </div>
                <div class="activity-bar-chart-plot">
                    <?php foreach ($customerChartData as $chartLabel => $count): ?>
                        <?php $cnt = (int) $count; ?>
                        <div class="activity-bar-item" data-zero="<?php echo $cnt === 0 ? '1' : '0'; ?>"
                            title="<?php echo htmlspecialchars($chartLabel . ': ' . number_format($cnt)); ?>">
                            <div class="activity-bar-value"><?php echo $cnt > 0 ? number_format($cnt) : ''; ?></div>
                            <div class="activity-bar-track">
                                <div class="activity-bar-fill"
                                    style="height: <?php echo max(3, ($cnt / $customerChartMax) * 100); ?>%; background: linear-gradient(180deg, #ff4757 0%, #c0392b 100%) !important;">
                                </div>
                            </div>
                            <div class="activity-bar-label"><?php echo htmlspecialchars($chartLabel); ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <!-- Filters -->
        <?php if ($report_type && in_array($report_type, ['sales_summary', 'transaction_history', 'product_sales', 'stock_performance', 'receiving_history', 'top_selling', 'purchase_orders', 'sales_trends', 'x_read'])): ?>
            <form method="GET" action="reports.php" class="no-print">
                <input type="hidden" name="report_type" value="<?php echo htmlspecialchars($report_type); ?>">
                <div class="filters">
                    <div class="filter-group">
                        <label>DATE FROM</label>
                        <input type="text" name="date_from" class="date-picker rpt-date" placeholder="dd/mm/yyyy"
                            value="<?php echo htmlspecialchars($date_from); ?>">
                    </div>
                    <div class="filter-group">
                        <label>DATE TO</label>
                        <input type="text" name="date_to" class="date-picker rpt-date" placeholder="dd/mm/yyyy"
                            value="<?php echo htmlspecialchars($date_to); ?>">
                    </div>
                    <?php if ($report_type === 'transaction_history'): ?>
                        <div class="filter-group">
                            <label>STATUS</label>
                            <select name="status_filter" onchange="this.form.submit()">
                                <?php
                                $transactionStatusOptions = [
                                    'all' => 'All Statuses',
                                    'COMPLETED' => 'Completed',
                                    'VOID' => 'Void',
                                    'CANCELLED' => 'Cancelled',
                                    'REFUNDED' => 'Refunded',
                                    'PENDING' => 'Pending',
                                ];
                                foreach ($transactionStatusOptions as $value => $label): ?>
                                    <option value="<?php echo $value; ?>" <?php echo $status_filter === $value ? 'selected' : ''; ?>>
                                        <?php echo $label; ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>

                    <?php if ($report_type === 'x_read' && $Role === 'CASHIER'): ?>
                        <div class="filter-group">
                            <label>ORDER TYPE</label>
                            <select name="channel_filter" onchange="this.form.submit()">
                                <option value="all" <?php echo $channel_filter === 'all' ? 'selected' : ''; ?>>All Orders</option>
                                <option value="walk_in" <?php echo $channel_filter === 'walk_in' ? 'selected' : ''; ?>>Walk-in
                                </option>
                                <option value="online" <?php echo $channel_filter === 'online' ? 'selected' : ''; ?>>Online
                                </option>
                            </select>
                        </div>
                    <?php endif; ?>

                    <?php if (in_array($report_type, ['product_sales', 'stock_performance'])): ?>
                        <div class="filter-group">
                            <label>CATEGORY</label>
                            <select name="category" onchange="this.form.submit()">
                                <option value="">All Categories</option>
                                <?php foreach ($categories as $cat): ?>
                                    <option value="<?php echo $cat['Category_ID']; ?>" <?php echo $category_filter == $cat['Category_ID'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($cat['Category_Name']); ?>
                                    </option>
                                    <?php
                                endforeach; ?>
                            </select>
                        </div>

                        <div class="filter-group">
                            <label>BRAND</label>
                            <select name="brand" onchange="this.form.submit()">
                                <option value="">All Brands</option>
                                <?php foreach ($brands as $brand): ?>
                                    <option value="<?php echo htmlspecialchars($brand['Brand']); ?>" <?php echo $brand_filter == $brand['Brand'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($brand['Brand']); ?>
                                    </option>
                                    <?php
                                endforeach; ?>
                            </select>
                        </div>
                        <?php
                    endif; ?>

                    <div style="margin-left:auto; display:flex; gap:6px; align-items:flex-end; flex-shrink:0;">
                        <button type="submit" class="btn btn-primary"
                            style="height:32px; padding:0 10px; font-size:11px; font-weight:600; display:inline-flex; align-items:center; gap:5px; border-radius:6px;">
                            <i class="fas fa-filter"></i> Apply Filter
                        </button>
                        <a href="reports.php?report_type=<?php echo htmlspecialchars($report_type); ?>"
                            class="btn btn-secondary report-action-btn"
                            style="height:32px; padding:0 10px; font-size:11px; font-weight:600; display:inline-flex; align-items:center; gap:5px; border-radius:6px; text-decoration:none; border:none; margin:0;">
                            <i class="fas fa-undo"></i> Clear Filters
                        </a>
                        <button type="button" class="print-btn"
                            style="height:32px; padding:0 10px; font-size:11px; font-weight:600; display:inline-flex; align-items:center; gap:5px; border-radius:6px; border:none; margin:0;">
                            <i class="fas fa-print"></i> Print Report
                        </button>
                        <button type="button" class="excel-btn"
                            style="height:32px; padding:0 10px; font-size:11px; font-weight:600; display:inline-flex; align-items:center; gap:5px; border-radius:6px; border:none; margin:0;">
                            <i class="fas fa-file-excel"></i> Export to Excel
                        </button>
                    </div>
                </div>
            </form>
            <?php
        endif; ?>

        <?php if ($report_type): ?>
            <!-- Primary report header removed to declutter UI; top page header remains visible -->
        <?php endif; ?>

        <?php if ($report_type): ?>
            <!-- Primary report header removed to declutter UI; top page header remains visible -->
        <?php endif; ?>

        <?php if ($report_type): ?>
            <!-- Report-Specific Actions -->
            <div class="report-actions no-print" style="margin-bottom: 20px;">
                <?php if ($report_type == 'customers'): ?>
                    <!-- <button onclick="openAddCustomerModal()" class="btn btn-primary">
                        <i class="fas fa-plus-circle"></i> Add Customer
                    </button> -->
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <!-- Summary Section -->
        <?php if (!empty($summary)): ?>
            <?php if ($report_type !== 'x_read'): ?>
                <div class="summary-grid">
                <?php endif; ?>
                <?php
                switch ($report_type) {
                    case 'transaction_history':
                        ?>
                        <div class="summary-box">
                            <h4>Total Transactions</h4>
                            <div class="value">
                                <?php echo number_format(count($reportData)); ?>
                            </div>
                        </div>
                        <div class="summary-box revenue">
                            <h4>Total Revenue</h4>
                            <div class="value">₱
                                <?php echo number_format(array_sum(array_column($reportData, 'Total')), 2); ?>
                            </div>
                        </div>
                        <?php
                        break;

                    case 'product_catalog':
                        $activeCount = count(array_filter($reportData, function ($p) {
                            return $p['Status'] == 'ACTIVE';
                        }));
                        $oosCount = count(array_filter($reportData, function ($p) {
                            return $p['Total_Stock'] <= 0;
                        }));
                        ?>
                        <div class="summary-box">
                            <h4>Total Products</h4>
                            <div class="value">
                                <?php echo number_format(count($reportData)); ?>
                            </div>
                        </div>
                        <div class="summary-box profit">
                            <h4>Active</h4>
                            <div class="value">
                                <?php echo number_format($activeCount); ?>
                            </div>
                        </div>
                        <div class="summary-box cost">
                            <h4>Out of Stock</h4>
                            <div class="value">
                                <?php echo number_format($oosCount); ?>
                            </div>
                        </div>
                        <?php
                        break;

                    case 'customers':
                        ?>
                        <div class="summary-box">
                            <h4>Total Customers</h4>
                            <div class="value">
                                <?php echo number_format($totalCustomers); ?>
                            </div>
                        </div>
                        <div class="summary-box success">
                            <h4>Transactions</h4>
                            <div class="value">
                                <?php echo number_format($totalTransactions); ?>
                            </div>
                        </div>
                        <div class="summary-box revenue">
                            <h4>Total Revenue</h4>
                            <div class="value">₱
                                <?php echo number_format($totalRevenue, 2); ?>
                            </div>
                        </div>
                        <?php
                        break;

                    case 'sales_summary':
                        ?>
                        <div class="summary-box">
                            <h4>Orders</h4>
                            <div class="value">
                                <?php echo number_format($summary['total_transactions']); ?>
                            </div>
                        </div>
                        <div class="summary-box revenue">
                            <h4>Subtotal</h4>
                            <div class="value">₱
                                <?php echo number_format($summary['gross_sales'], 2); ?>
                            </div>
                        </div>
                        <div class="summary-box profit">
                            <h4>Profit</h4>
                            <div class="value">₱
                                <?php echo number_format($summary['total_profit'], 2); ?>
                            </div>
                        </div>
                        <div class="summary-box success">
                            <h4>Net Sales</h4>
                            <div class="value">₱
                                <?php echo number_format($summary['net_sales'], 2); ?>
                            </div>
                        </div>
                        <?php
                        break;

                    case 'product_sales':
                        ?>
                        <div class="summary-box">
                            <h4>Total Units Sold</h4>
                            <div class="value">
                                <?php echo number_format($summary['total_units']); ?>
                            </div>
                        </div>
                        <div class="summary-box revenue">
                            <h4>Total Revenue</h4>
                            <div class="value">₱
                                <?php echo number_format($summary['total_revenue'], 2); ?>
                            </div>
                        </div>
                        <div class="summary-box profit">
                            <h4>Total Profit</h4>
                            <div class="value">₱
                                <?php echo number_format($summary['total_profit'], 2); ?>
                            </div>
                        </div>
                        <div class="summary-box">
                            <h4>Average Profit Margin</h4>
                            <div class="value">
                                <?php echo number_format($summary['avg_profit_margin'], 2); ?>%
                            </div>
                        </div>
                        <?php
                        break;







                    case 'purchase_orders':
                        ?>
                        <div class="summary-box">
                            <h4>Total PO Orders</h4>
                            <div class="value">
                                <?php echo number_format($summary['total_orders']); ?>
                            </div>
                        </div>
                        <div class="summary-box cost">
                            <h4>Total</h4>
                            <div class="value">₱
                                <?php echo number_format($summary['subtotal'], 2); ?>
                            </div>
                        </div>
                        <div class="summary-box warning">
                            <h4>Pending</h4>
                            <div class="value">
                                <?php echo $summary['pending']; ?>
                            </div>
                        </div>
                        <div class="summary-box profit">
                            <h4>Delivered</h4>
                            <div class="value">
                                <?php echo $summary['delivered']; ?>
                            </div>
                        </div>
                        <div class="summary-box cost">
                            <h4>Cancelled</h4>
                            <div class="value">
                                <?php echo $summary['cancelled']; ?>
                            </div>
                        </div>
                        <div class="summary-box">
                            <h4>Total Items</h4>
                            <div class="value">
                                <?php echo number_format($summary['total_items']); ?>
                            </div>
                        </div>
                        <?php
                        break;

                    case 'x_read':
                        if ($Role === 'CASHIER') {
                            echo '<div class="xread-stat-grid no-print">';
                            ?>
                            <div class="xread-stat-card ic-default">
                                <div class="card-icon"><i class="fas fa-receipt"></i></div>
                                <div class="card-body">
                                    <div class="card-label">Total Transactions</div>
                                    <div class="card-value"><?php echo number_format($summary['total_transactions']); ?></div>
                                </div>
                            </div>
                            <div class="xread-stat-card ic-green">
                                <div class="card-icon"><i class="fas fa-walking"></i></div>
                                <div class="card-body">
                                    <div class="card-label">Walk-in</div>
                                    <div class="card-value"><?php echo number_format($summary['walkin_count']); ?></div>
                                </div>
                            </div>
                            <div class="xread-stat-card ic-amber">
                                <div class="card-icon"><i class="fas fa-wifi"></i></div>
                                <div class="card-body">
                                    <div class="card-label">Online Orders</div>
                                    <div class="card-value"><?php echo number_format($summary['online_count']); ?></div>
                                </div>
                            </div>
                            <div class="xread-stat-card ic-blue">
                                <div class="card-icon"><i class="fas fa-peso-sign"></i></div>
                                <div class="card-body">
                                    <div class="card-label">Total Sales</div>
                                    <div class="card-value">₱<?php echo number_format($summary['total_sales'], 2); ?></div>
                                </div>
                            </div>
                            <?php
                            echo '</div>'; // close xread-stat-grid
                        } else {
                            echo '<div class="xread-stat-grid no-print">';
                            ?>
                            <div class="xread-stat-card ic-amber">
                                <div class="card-icon"><i class="fas fa-toggle-on"></i></div>
                                <div class="card-body">
                                    <div class="card-label">Shift Status</div>
                                    <div class="card-value" style="font-size:1.2rem;"><?php echo $reportData[0]['Status'] ?? 'N/A'; ?>
                                    </div>
                                </div>
                            </div>
                            <div class="xread-stat-card ic-blue">
                                <div class="card-icon"><i class="fas fa-peso-sign"></i></div>
                                <div class="card-body">
                                    <div class="card-label">Shift Sales (Net Cash)</div>
                                    <div class="card-value">₱<?php echo number_format($summary['total_sales'], 2); ?></div>
                                </div>
                            </div>
                            <?php if (!empty($summary['total_refunds']) && $summary['total_refunds'] > 0): ?>
                                <div class="xread-stat-card ic-default">
                                    <div class="card-icon"><i class="fas fa-rotate-left"></i></div>
                                    <div class="card-body">
                                        <div class="card-label">Exchange Refunds Out</div>
                                        <div class="card-value">-₱<?php echo number_format($summary['total_refunds'], 2); ?></div>
                                    </div>
                                </div>
                            <?php endif; ?>
                            <div class="xread-stat-card ic-green">
                                <div class="card-icon"><i class="fas fa-arrow-right-arrow-left"></i></div>
                                <div class="card-body">
                                    <div class="card-label">Transactions</div>
                                    <div class="card-value"><?php echo number_format($summary['trans_count']); ?></div>
                                </div>
                            </div>
                            <div class="xread-stat-card ic-purple">
                                <div class="card-icon"><i class="fas fa-box-open"></i></div>
                                <div class="card-body">
                                    <div class="card-label">Items Sold</div>
                                    <div class="card-value"><?php echo number_format($summary['items_count']); ?></div>
                                </div>
                            </div>
                            <?php foreach ($summary['payments'] as $pay): ?>
                                <div class="xread-stat-card ic-default">
                                    <div class="card-icon"><i class="fas fa-credit-card"></i></div>
                                    <div class="card-body">
                                        <div class="card-label"><?php echo htmlspecialchars($pay['Payment_Method']); ?></div>
                                        <div class="card-value">₱<?php echo number_format($pay['Total'], 2); ?></div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            <?php
                            echo '</div>'; // close xread-stat-grid
                        }
                        break;

                    case 'z_read':
                        ?>
                        <div class="summary-box revenue">
                            <h4>Subtotal</h4>
                            <div class="value">₱
                                <?php echo number_format($summary['Total_Sales'], 2); ?>
                            </div>
                        </div>
                        <div class="summary-box">
                            <h4>VAT (12%)</h4>
                            <div class="value">₱
                                <?php echo number_format($summary['Total_VAT'], 2); ?>
                            </div>
                        </div>
                        <div class="summary-box cost">
                            <h4>Returns</h4>
                            <div class="value">₱
                                <?php echo number_format($summary['Total_Returns'], 2); ?>
                            </div>
                        </div>
                        <div class="summary-box profit">
                            <h4>Total</h4>
                            <div class="value">₱
                                <?php echo number_format($summary['Net_Sales'], 2); ?>
                            </div>
                        </div>
                        <?php if (!isset($existing_z) || !$existing_z): ?>
                            <div class="summary-box warning">
                                <h4>Status</h4>
                                <div class="value">PENDING</div>
                                <form method="POST" style="margin-top: 10px;">
                                    <input type="hidden" name="z_date" value="<?php echo $target_date; ?>">
                                    <button type="submit" name="generate_z_read" id="generateZReadBtn" class="btn btn-primary btn-sm">
                                        Generate & Close Day
                                    </button>
                                </form>
                            </div>
                            <?php
                        else: ?>
                            <div class="summary-box profit">
                                <h4>Status</h4>
                                <div class="value">CLOSED</div>
                            </div>
                            <?php
                        endif; ?>
                        <?php
                        break;

                    case 'stock_performance':
                        // Metrics removed per user request for clean hub
                        break;

                    case 'audit_logs':
                        $totalAudits = count($reportData);
                        $completedCount = count(array_filter($reportData, fn($a) => ($a['Status'] ?? '') === 'APPROVED'));
                        $totalVariance = array_sum(array_column($reportData, 'Total_Variance'));
                        ?>
                        <div class="summary-box">
                            <h4>Total Audits</h4>
                            <div class="value">
                                <?php echo number_format($totalAudits); ?>
                            </div>
                        </div>
                        <div class="summary-box profit">
                            <h4>Completed Audits</h4>
                            <div class="value">
                                <?php echo number_format($completedCount); ?>
                            </div>
                        </div>
                        <div class="summary-box cost">
                            <h4>Total Variance</h4>
                            <div class="value">
                                <?php echo number_format($totalVariance); ?>
                            </div>
                        </div>
                        <?php
                        break;




                    case 'stock_movement':
                        ?>
                        <div class="summary-box">
                            <h4>Total Movements</h4>
                            <div class="value"><?php echo number_format($summary['sm_total'] ?? 0); ?></div>
                        </div>
                        <div class="summary-box profit">
                            <h4>Total Stock Added (+)</h4>
                            <div class="value">+<?php echo number_format($summary['sm_added'] ?? 0); ?></div>
                        </div>
                        <div class="summary-box cost">
                            <h4>Total Stock Removed (−)</h4>
                            <div class="value">−<?php echo number_format($summary['sm_removed'] ?? 0); ?></div>
                        </div>
                        <div class="summary-box">
                            <h4>Unique SKUs Moved</h4>
                            <div class="value"><?php echo number_format($summary['sm_skus'] ?? 0); ?></div>
                        </div>
                        <?php
                        break;


                }
                ?>
                <?php if ($report_type !== 'x_read'): ?>
                </div>
            <?php endif; ?>
            <?php
        endif; ?>

        <!-- Report Data Table -->
        <?php if ($report_type === 'stock_movement'): ?>
            <!-- Stock Movement Filter Bar -->
            <div class="card no-print activity-filter-card">
                <form method="GET" class="activity-filter-form" id="smFilterForm">
                    <input type="hidden" name="report_type" value="stock_movement">
                    <div>
                        <label>Date From</label>
                        <input type="text" name="date_from" class="date-picker" placeholder="dd/mm/yyyy"
                            value="<?php echo htmlspecialchars($date_from); ?>"
                            onchange="document.getElementById('smFilterForm').submit()">
                    </div>
                    <div>
                        <label>Date To</label>
                        <input type="text" name="date_to" class="date-picker" placeholder="dd/mm/yyyy"
                            max="<?php echo date('Y-m-d'); ?>" value="<?php echo htmlspecialchars($date_to); ?>"
                            onchange="document.getElementById('smFilterForm').submit()">
                    </div>
                    <div>
                        <label>Movement Type</label>
                        <select name="sm_type" onchange="document.getElementById('smFilterForm').submit()">
                            <option value="all" <?php echo ($sm_type_filter ?? 'all') === 'all' ? 'selected' : ''; ?>>All
                                Movements</option>
                            <option value="SALE" <?php echo ($sm_type_filter ?? '') === 'SALE' ? 'selected' : ''; ?>>Sales
                                (Stock Out)</option>
                            <option value="PURCHASE ORDER" <?php echo ($sm_type_filter ?? '') === 'PURCHASE ORDER' ? 'selected' : ''; ?>>Purchase Orders (Stock In)</option>
                            <option value="RETURN" <?php echo ($sm_type_filter ?? '') === 'RETURN' ? 'selected' : ''; ?>>
                                Customer Returns</option>
                            <option value="EXCHANGE" <?php echo ($sm_type_filter ?? '') === 'EXCHANGE' ? 'selected' : ''; ?>>
                                Exchanges</option>
                            <option value="ADJUSTMENT" <?php echo ($sm_type_filter ?? '') === 'ADJUSTMENT' ? 'selected' : ''; ?>>
                                Adjustments</option>
                            <option value="VOID" <?php echo ($sm_type_filter ?? '') === 'VOID' ? 'selected' : ''; ?>>Void
                                Transactions</option>
                            <option value="RTV" <?php echo ($sm_type_filter ?? '') === 'RTV' ? 'selected' : ''; ?>>Return to
                                Vendor (RTV)</option>
                        </select>
                    </div>
                    <div class="filter-actions" style="justify-content:flex-end; gap:10px;">
                        <a href="reports.php?report_type=stock_movement" class="btn btn-secondary report-action-btn"
                            style="box-sizing:border-box; height:40px; width:150px; min-width:150px; display:inline-flex; align-items:center; justify-content:center; text-decoration:none; font-size:13px; font-weight:600; padding:0 16px; border-radius:8px; border:none; margin:0;">
                            <i class="fas fa-undo" style="margin-right:6px;"></i> Clear Filters
                        </a>
                        <button type="button" class="print-btn"
                            style="box-sizing:border-box; height:40px; width:150px; min-width:150px; display:inline-flex; align-items:center; justify-content:center; font-size:13px; font-weight:600; padding:0 16px; border-radius:8px; border:none; margin:0;">
                            <i class="fas fa-print"></i> Print Report
                        </button>
                        <button type="button" class="excel-btn"
                            style="box-sizing:border-box; height:40px; width:150px; min-width:150px; display:inline-flex; align-items:center; justify-content:center; font-size:13px; font-weight:600; padding:0 16px; border-radius:8px; border:none; margin:0;">
                            <i class="fas fa-file-excel"></i> Export to Excel
                        </button>
                    </div>
                </form>
            </div>
        <?php endif; ?>
        <?php if ($report_type === 'activity_logs'): ?>
            <!-- Activity Log Filter Bar -->
            <div class="card no-print activity-filter-card">
                <form method="GET" class="activity-filter-form" id="activityFilterForm">
                    <input type="hidden" name="report_type" value="activity_logs">
                    <div>
                        <label>DATE FROM</label>
                        <input type="text" name="date_from" class="date-picker" placeholder="dd/mm/yyyy"
                            value="<?php echo htmlspecialchars($date_from); ?>">
                    </div>
                    <div>
                        <label>DATE TO</label>
                        <input type="text" name="date_to" class="date-picker" placeholder="dd/mm/yyyy"
                            max="<?php echo date('Y-m-d'); ?>" value="<?php echo htmlspecialchars($date_to); ?>">
                    </div>
                    <div>
                        <label>FILTER BY TYPE</label>
                        <select name="activity_filter">
                            <?php $visibleActivityFilters = $allowedActivityFilters[$Role] ?? []; ?>
                            <?php if (in_array('all', $visibleActivityFilters, true)): ?>
                                <option value="all" <?php echo ($activity_filter ?? 'all') === 'all' ? 'selected' : ''; ?>>All
                                    Activities</option>
                            <?php endif; ?>
                            <?php if (in_array('purchase_orders', $visibleActivityFilters, true)): ?>
                                <option value="purchase_orders" <?php echo ($activity_filter ?? 'all') === 'purchase_orders' ? 'selected' : ''; ?>>Purchase Order Logs</option>
                            <?php endif; ?>
                            <?php if (in_array('sales', $visibleActivityFilters, true)): ?>
                                <option value="sales" <?php echo ($activity_filter ?? 'all') === 'sales' ? 'selected' : ''; ?>>
                                    Sales Transaction Logs</option>
                            <?php endif; ?>
                            <?php if (in_array('stock_adjustment', $visibleActivityFilters, true)): ?>
                                <option value="stock_adjustment" <?php echo ($activity_filter ?? 'all') === 'stock_adjustment' ? 'selected' : ''; ?>>Adjustment Product Logs</option>
                            <?php endif; ?>
                            <?php if (in_array('returned', $visibleActivityFilters, true)): ?>
                                <option value="returned" <?php echo ($activity_filter ?? 'all') === 'returned' ? 'selected' : ''; ?>>Return</option>
                            <?php endif; ?>
                            <?php if (in_array('exchange', $visibleActivityFilters, true)): ?>
                                <option value="exchange" <?php echo ($activity_filter ?? 'all') === 'exchange' ? 'selected' : ''; ?>>Exchange</option>
                            <?php endif; ?>
                            <?php if (in_array('return to vendor', $visibleActivityFilters, true)): ?>
                                <option value="return to vendor" <?php echo ($activity_filter ?? 'all') === 'return to vendor' ? 'selected' : ''; ?>>Return to Vendor (RTV)</option>
                            <?php endif; ?>
                            <?php if (in_array('void_items', $visibleActivityFilters, true)): ?>
                                <option value="void_items" <?php echo ($activity_filter ?? 'all') === 'void_items' ? 'selected' : ''; ?>>Cart Logs</option>
                            <?php endif; ?>
                        </select>
                    </div>
                    <div>
                        <label>CHART GROUPING</label>
                        <select name="chart_period">
                            <option value="year" <?php echo ($activityChartPeriod ?? 'month') === 'year' ? 'selected' : ''; ?>>Per Year</option>
                            <option value="month" <?php echo ($activityChartPeriod ?? 'month') === 'month' ? 'selected' : ''; ?>>Per Month</option>
                            <option value="day" <?php echo ($activityChartPeriod ?? 'month') === 'day' ? 'selected' : ''; ?>>
                                Per Day</option>
                        </select>
                    </div>
                    <div>
                        <label>CHART YEAR</label>
                        <select name="chart_year">
                            <?php foreach ([2025, 2026] as $chartYear): ?>
                                <option value="<?php echo $chartYear; ?>" <?php echo ($activityChartYear ?? 2026) === $chartYear ? 'selected' : ''; ?>><?php echo $chartYear; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div>
                        <label>CHART MONTH</label>
                        <select name="chart_month">
                            <?php for ($chartMonth = 1; $chartMonth <= 12; $chartMonth++): ?>
                                <option value="<?php echo $chartMonth; ?>" <?php echo ($activityChartMonth ?? 1) === $chartMonth ? 'selected' : ''; ?>><?php echo date('F', mktime(0, 0, 0, $chartMonth, 1)); ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>
                    <div class="filter-actions" style="justify-content:flex-end; gap:6px;">
                        <button type="submit" class="btn btn-primary"
                            style="height:32px; padding:0 10px; font-size:11px; font-weight:600; display:inline-flex; align-items:center; gap:5px; border-radius:6px;">
                            <i class="fas fa-filter"></i> Apply Filter
                        </button>
                        <a href="reports.php?report_type=activity_logs" class="btn btn-secondary report-action-btn"
                            style="height:32px; padding:0 10px; font-size:11px; font-weight:600; display:inline-flex; align-items:center; gap:5px; border-radius:6px; text-decoration:none; border:none; margin:0;">
                            <i class="fas fa-undo"></i> Clear Filters
                        </a>
                        <button type="button" class="print-btn"
                            style="height:32px; padding:0 10px; font-size:11px; font-weight:600; display:inline-flex; align-items:center; gap:5px; border-radius:6px; border:none; margin:0;">
                            <i class="fas fa-print"></i> Print Report
                        </button>
                        <button type="button" class="excel-btn"
                            style="height:32px; padding:0 10px; font-size:11px; font-weight:600; display:inline-flex; align-items:center; gap:5px; border-radius:6px; border:none; margin:0;">
                            <i class="fas fa-file-excel"></i> Export to Excel
                        </button>
                    </div>
                </form>
            </div>
        <?php endif; ?>

        <?php if ($report_type === 'activity_logs'): ?>
            <?php
            $chartColors = [
                'Sales' => 'linear-gradient(180deg, #ff4757 0%, #c0392b 100%)',
                'Sales Transactions' => '#2ecc71',
                'Sales Transaction Logs' => 'linear-gradient(180deg, #ff4757 0%, #c0392b 100%)',
                'Exchanges' => '#9b59b6',
                'Exchange' => 'linear-gradient(180deg, #9b59b6 0%, #8e44ad 100%)',
                'Returns' => '#f1c40f',
                'Returned' => 'linear-gradient(180deg, #f1c40f 0%, #f39c12 100%)',
                'Return' => 'linear-gradient(180deg, #f1c40f 0%, #f39c12 100%)',
                'Purchase Order Logs' => 'linear-gradient(180deg, #3498db 0%, #2980b9 100%)',
                'Purchase Orders' => 'linear-gradient(180deg, #3498db 0%, #2980b9 100%)',
                'Stock Adjustment' => 'linear-gradient(180deg, #e67e22 0%, #d35400 100%)',
                'Adjustment Product Logs' => 'linear-gradient(180deg, #e67e22 0%, #d35400 100%)',
                'Return To Vendor' => 'linear-gradient(180deg, #e74c3c 0%, #c0392b 100%)',
                'Return To Vendor (RTV)' => 'linear-gradient(180deg, #e74c3c 0%, #c0392b 100%)',
                'Void Items' => 'linear-gradient(180deg, #34495e 0%, #2c3e50 100%)',
                'Cart Logs' => 'linear-gradient(180deg, #34495e 0%, #2c3e50 100%)'
            ];

            $chartDotColors = [
                'Sales' => '#ff4757',
                'Sales Transactions' => '#2ecc71',
                'Sales Transaction Logs' => '#ff4757',
                'Exchanges' => '#9b59b6',
                'Exchange' => '#9b59b6',
                'Returns' => '#f1c40f',
                'Returned' => '#f1c40f',
                'Return' => '#f1c40f',
                'Purchase Order Logs' => '#3498db',
                'Purchase Orders' => '#3498db',
                'Stock Adjustment' => '#e67e22',
                'Adjustment Product Logs' => '#e67e22',
                'Return To Vendor' => '#e74c3c',
                'Return To Vendor (RTV)' => '#e74c3c',
                'Void Items' => '#34495e',
                'Cart Logs' => '#34495e'
            ];

            $chartMax = 1;
            $chartTotal = 0;
            $seriesTotals = [
                'Sales Transactions' => 0,
                'Exchanges' => 0,
                'Returns' => 0
            ];

            if ($activity_filter === 'all') {
                foreach ($activityChartData as $pKey => $subArr) {
                    if (is_array($subArr)) {
                        foreach ($subArr as $actName => $cnt) {
                            $seriesTotals[$actName] = ($seriesTotals[$actName] ?? 0) + $cnt;
                            $chartTotal += $cnt;
                            if ($cnt > $chartMax) {
                                $chartMax = $cnt;
                            }
                        }
                    }
                }
            } else {
                foreach ($activityChartData as $pKey => $cnt) {
                    $cntVal = (int) $cnt;
                    $chartTotal += $cntVal;
                    if ($cntVal > $chartMax) {
                        $chartMax = $cntVal;
                    }
                }
            }

            $chartTitle = $activity_filter === 'all'
                ? 'Activity Comparison'
                : ucwords(str_replace('_', ' ', $activity_filter));
            $chartSubtitle = $activity_filter === 'all'
                ? 'Sales transactions, exchanges and returns grouped per ' . htmlspecialchars($activityChartPeriod)
                : ($activityChartPeriod === 'day'
                    ? 'Daily logs — ' . date('F', mktime(0, 0, 0, $activityChartMonth, 1)) . ' ' . $activityChartYear
                    : 'Logs grouped per ' . htmlspecialchars($activityChartPeriod));
            $chartClass = 'activity-bar-chart-' . htmlspecialchars($activityChartPeriod);
            $filterColor = $chartColors[ucwords(str_replace('_', ' ', $activity_filter))] ?? 'linear-gradient(180deg, #ff4757 0%, #c0392b 100%)';
            $filterDotColor = $chartDotColors[ucwords(str_replace('_', ' ', $activity_filter))] ?? '#ff4757';
            ?>
            <div class="activity-bar-chart <?php echo $chartClass; ?>" aria-label="Activity log bar chart">
                <div class="activity-bar-chart-header">
                    <div>
                        <h3><?php echo htmlspecialchars($chartTitle); ?></h3>
                        <span><?php echo htmlspecialchars($chartSubtitle); ?></span>
                    </div>
                    <div class="activity-bar-chart-total">
                        <span class="total-num"><?php echo number_format($chartTotal); ?></span>
                        <span class="total-lbl">Total Logs</span>
                    </div>
                </div>

                <!-- Top Color Legend -->
                <div class="activity-bar-legend">
                    <?php if ($activity_filter === 'all'): ?>
                        <?php $activityColors = ['Sales Transactions' => '#2ecc71', 'Exchanges' => '#9b59b6', 'Returns' => '#f1c40f', 'Purchase Orders' => '#3498db', 'Stock Adjustments' => '#e67e22', 'Return to Vendor' => '#e74c3c', 'Cart Logs' => '#34495e']; ?>
                        <?php foreach ($activityColors as $legLabel => $legColor): ?>
                            <div class="legend-item">
                                <span class="legend-dot" style="background: <?php echo $legColor; ?> !important;"></span>
                                <span><?php echo htmlspecialchars($legLabel); ?></span>
                                <span class="legend-count">(<?php echo number_format($seriesTotals[$legLabel] ?? 0); ?>)</span>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="legend-item">
                            <span class="legend-dot" style="background: <?php echo $filterDotColor; ?> !important;"></span>
                            <span><?php echo htmlspecialchars($chartTitle); ?></span>
                            <span class="legend-count">(<?php echo number_format($chartTotal); ?>)</span>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="activity-bar-chart-plot">
                    <?php if ($activity_filter === 'all'): ?>
                        <?php foreach ($activityChartData as $pKey => $subArr): ?>
                            <div class="activity-bar-group"
                                title="<?php echo htmlspecialchars($activityChartPeriod . ' ' . $pKey); ?>">
                                <div class="activity-bar-cluster">
                                    <?php $activityColors = ['Sales Transactions' => '#2ecc71', 'Exchanges' => '#9b59b6', 'Returns' => '#f1c40f', 'Purchase Orders' => '#3498db', 'Stock Adjustments' => '#e67e22', 'Return to Vendor' => '#e74c3c', 'Cart Logs' => '#34495e']; ?>
                                    <?php foreach ($activityColors as $actLabel => $actColor): ?>
                                        <?php $cnt = (int) ($subArr[$actLabel] ?? 0); ?>
                                        <div class="activity-bar-item" data-zero="<?php echo $cnt === 0 ? '1' : '0'; ?>"
                                            title="<?php echo htmlspecialchars($pKey . ' - ' . $actLabel . ': ' . number_format($cnt)); ?>">
                                            <div class="activity-bar-value"><?php echo $cnt > 0 ? number_format($cnt) : ''; ?></div>
                                            <div class="activity-bar-track">
                                                <div class="activity-bar-fill"
                                                    style="height: <?php echo max(3, ($cnt / $chartMax) * 100); ?>%; background: <?php echo $actColor; ?> !important;">
                                                </div>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <div class="activity-bar-label"><?php echo htmlspecialchars($pKey); ?></div>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <?php foreach ($activityChartData as $pKey => $count): ?>
                            <?php $cnt = (int) $count; ?>
                            <div class="activity-bar-item" data-zero="<?php echo $cnt === 0 ? '1' : '0'; ?>"
                                title="<?php echo htmlspecialchars($pKey . ': ' . number_format($cnt)); ?>">
                            <div class="activity-bar-value"><?php echo $cnt > 0 ? number_format($cnt) : ''; ?></div>
                            <div class="activity-bar-track">
                                <div class="activity-bar-fill"
                                    style="height: <?php echo max(3, ($cnt / $chartMax) * 100); ?>%; background: <?php echo $filterColor; ?> !important;">
                                </div>
                            </div>
                            <div class="activity-bar-label"><?php echo htmlspecialchars($pKey); ?></div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

        <?php if ($report_type === 'audit_logs'): ?>
            <!-- Audit Log Filter Bar -->
            <div class="card no-print activity-filter-card">
                <form method="GET" class="activity-filter-form" id="auditFilterForm">
                    <input type="hidden" name="report_type" value="audit_logs">
                    <div>
                        <label>DATE FROM</label>
                        <input type="text" name="date_from" class="date-picker" placeholder="dd/mm/yyyy"
                            value="<?php echo htmlspecialchars($date_from); ?>">
                    </div>
                    <div>
                        <label>DATE TO</label>
                        <input type="text" name="date_to" class="date-picker" placeholder="dd/mm/yyyy"
                            max="<?php echo date('Y-m-d'); ?>" value="<?php echo htmlspecialchars($date_to); ?>">
                    </div>

                    <div class="filter-actions" style="justify-content:flex-end; gap:6px;">
                        <button type="submit" class="btn btn-primary"
                            style="height:32px; padding:0 10px; font-size:11px; font-weight:600; display:inline-flex; align-items:center; gap:5px; border-radius:6px;">
                            <i class="fas fa-filter"></i> Apply Filter
                        </button>
                        <a href="reports.php?report_type=audit_logs" class="btn btn-secondary report-action-btn"
                            style="height:32px; padding:0 10px; font-size:11px; font-weight:600; display:inline-flex; align-items:center; gap:5px; border-radius:6px; text-decoration:none; border:none; margin:0;">
                            <i class="fas fa-undo"></i> Clear Filters
                        </a>
                        <button type="button" class="print-btn"
                            style="height:32px; padding:0 10px; font-size:11px; font-weight:600; display:inline-flex; align-items:center; gap:5px; border-radius:6px; border:none; margin:0;">
                            <i class="fas fa-print"></i> Print Report
                        </button>
                        <button type="button" class="excel-btn"
                            style="height:32px; padding:0 10px; font-size:11px; font-weight:600; display:inline-flex; align-items:center; gap:5px; border-radius:6px; border:none; margin:0;">
                            <i class="fas fa-file-excel"></i> Export to Excel
                        </button>
                    </div>
                </form>
            </div>
        <?php endif; ?>



        <div class="card">
            <?php if ($report_type === 'stock_performance'): ?>
                <?php
                $hFilter = $health_filter ?? 'all';
                $currGet = $_GET;
                unset($currGet['health_filter'], $currGet['p']);
                $baseQuery = http_build_query($currGet);
                $allUrl = 'reports.php?' . ($baseQuery ? $baseQuery . '&' : '') . 'health_filter=all';
                $slowUrl = 'reports.php?' . ($baseQuery ? $baseQuery . '&' : '') . 'health_filter=slow';
                $fastUrl = 'reports.php?' . ($baseQuery ? $baseQuery . '&' : '') . 'health_filter=fast';
                ?>
                <div class="no-print"
                    style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px; margin-bottom:15px; padding-bottom:12px; border-bottom:1px solid var(--border-color);">
                    <!-- Inventory Health Category Filter Buttons -->
                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                        <span
                            style="font-weight:700; font-size:0.85rem; color:var(--text-secondary); text-transform:uppercase; letter-spacing:0.04em; margin-right:4px;">
                            <i class="fas fa-heart-pulse" style="color:var(--accent-primary);"></i> Health Filter:
                        </span>
                        <a href="<?php echo htmlspecialchars($allUrl); ?>"
                            class="btn <?php echo $hFilter === 'all' ? 'btn-primary' : 'btn-secondary'; ?>"
                            style="height:32px; padding:0 12px; font-size:12px; font-weight:700; display:inline-flex; align-items:center; gap:6px; border-radius:20px; text-decoration:none;">
                            <i class="fas fa-boxes"></i> All Items <span class="badge"
                                style="background:rgba(255,255,255,0.2); padding:2px 6px; border-radius:10px; font-size:11px;"><?php echo $healthCounts['all'] ?? 0; ?></span>
                        </a>
                        <a href="<?php echo htmlspecialchars($slowUrl); ?>"
                            class="btn <?php echo $hFilter === 'slow' ? 'btn-warning' : 'btn-secondary'; ?>"
                            style="height:32px; padding:0 12px; font-size:12px; font-weight:700; display:inline-flex; align-items:center; gap:6px; border-radius:20px; text-decoration:none; <?php echo $hFilter === 'slow' ? 'background:#e67e22; color:#fff; border-color:#e67e22;' : ''; ?>">
                            <i class="fas fa-arrow-trend-down"></i> Slow Moving Items <span class="badge"
                                style="background:rgba(255,255,255,0.2); padding:2px 6px; border-radius:10px; font-size:11px;"><?php echo $healthCounts['slow'] ?? 0; ?></span>
                        </a>
                        <a href="<?php echo htmlspecialchars($fastUrl); ?>"
                            class="btn <?php echo $hFilter === 'fast' ? 'btn-success' : 'btn-secondary'; ?>"
                            style="height:32px; padding:0 12px; font-size:12px; font-weight:700; display:inline-flex; align-items:center; gap:6px; border-radius:20px; text-decoration:none; <?php echo $hFilter === 'fast' ? 'background:#27ae60; color:#fff; border-color:#27ae60;' : ''; ?>">
                            <i class="fas fa-bolt"></i> Fast Moving Items <span class="badge"
                                style="background:rgba(255,255,255,0.2); padding:2px 6px; border-radius:10px; font-size:11px;"><?php echo $healthCounts['fast'] ?? 0; ?></span>
                        </a>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($report_type === 'stock_movement'): ?>
                <div class="no-print"
                    style="display:flex; justify-content:space-between; align-items:center; margin-bottom:15px; padding-bottom:12px; border-bottom:1px solid var(--border-color);">
                    <div
                        style="font-weight:700; font-size:0.95rem; color:var(--text-primary); display:flex; align-items:center; gap:8px;">
                        <i class="fas fa-boxes" style="color:var(--accent-primary);"></i>
                        <span>Inventory Movement by Product &amp; Variant</span>
                        <span style="font-size:0.8rem; font-weight:400; color:var(--text-secondary);">(Hierarchical
                            View)</span>
                    </div>
                    <div style="display:flex; gap:8px;">
                        <button type="button" class="btn btn-sm btn-secondary" onclick="expandAllMovements()"
                            style="font-size:0.8rem; padding:5px 12px; height:32px; border-radius:6px; display:inline-flex; align-items:center; gap:5px; border:none; cursor:pointer;">
                            <i class="fas fa-expand-alt"></i> Expand All
                        </button>
                        <button type="button" class="btn btn-sm btn-secondary" onclick="collapseAllMovements()"
                            style="font-size:0.8rem; padding:5px 12px; height:32px; border-radius:6px; display:inline-flex; align-items:center; gap:5px; border:none; cursor:pointer;">
                            <i class="fas fa-compress-alt"></i> Collapse All
                        </button>
                    </div>
                </div>
            <?php endif; ?>

            <?php if (count($reportData) > 0): ?>
                <?php
                $isGroupedActivities = ($report_type === 'activity_logs' && ($activity_filter ?? 'all') === 'all');
                $groups = $isGroupedActivities ? $reportData : [['label' => '', 'rows' => $reportData, 'filter' => $activity_filter]];

                if ($isGroupedActivities) {
                    $groups = [];
                    foreach ($reportData as $label => $rows) {
                        if (count($rows) === 0)
                            continue;

                        $fakeAf = 'all';
                        // map $label to $fakeAf
                        if ($label === 'Purchase Order Logs')
                            $fakeAf = 'purchase_orders';
                        elseif ($label === 'Sales Transaction Logs')
                            $fakeAf = 'sales';
                        elseif ($label === 'Stock Adjustment Logs' || $label === 'Adjustment Product Logs')
                            $fakeAf = 'stock_adjustment';
                        elseif ($label === 'Return' || $label === 'Returned')
                            $fakeAf = 'returned';
                        elseif ($label === 'Exchange')
                            $fakeAf = 'exchange';
                        elseif ($label === 'Return to Vendor (RTV)')
                            $fakeAf = 'return to vendor';
                        elseif ($label === 'Cart Logs')
                            $fakeAf = 'void_items';

                        $groups[] = ['label' => $label, 'rows' => $rows, 'filter' => $fakeAf];
                    }
                }
                
                // For grouped activities, show all groups
                $displayGroups = $groups;
                ?>

                <?php if ($isGroupedActivities && count($reportData) > 0): ?>
                    <style>
                        .print-visual-summary {
                            display: block;
                            margin-bottom: 24px;
                            page-break-inside: avoid;
                            break-inside: avoid;
                        }

                        @media print {
                            .print-visual-summary {
                                display: block !important;
                                visibility: visible !important;
                                margin-bottom: 24px !important;
                                page-break-inside: avoid !important;
                                break-inside: avoid !important;
                            }

                            /* Prevent tables from breaking abruptly in print */
                            .report-table-wrapper {
                                page-break-inside: avoid;
                                margin-bottom: 40px !important;
                            }

                            .print-visual-summary .chart-segment {
                                -webkit-print-color-adjust: exact !important;
                                print-color-adjust: exact !important;
                                color-adjust: exact !important;
                                height: 100% !important;
                            }

                            .print-visual-summary .legend-dot {
                                -webkit-print-color-adjust: exact !important;
                                print-color-adjust: exact !important;
                                color-adjust: exact !important;
                                display: inline-block !important;
                            }

                            .print-visual-summary h3,
                            .print-visual-summary div,
                            .print-visual-summary span {
                                color: #000000 !important;
                            }
                        }
                    </style>
                    <div class="print-visual-summary">
                        <h3 style="margin-bottom: 12px; font-weight: 700; font-size: 1.1rem; color: var(--text-primary);">
                            Activity Breakdown Analytics</h3>
                        <div
                            style="width: 100%; height: 24px; display: flex; border-radius: 4px; overflow: hidden; background: #2c3e50; border: 1px solid rgba(255,255,255,0.1);">
                            <?php
                            $groupColors = [
                                'Purchase Order Logs' => '#3498db',
                                'Purchase Orders' => '#3498db',
                                'Sales Transaction Logs' => '#2ecc71',
                                'Sales Transactions' => '#2ecc71',
                                'Sales' => '#2ecc71',
                                'Stock Adjustment Logs' => '#e67e22',
                                'Adjustment Product Logs' => '#e67e22',
                                'Stock Adjustment' => '#e67e22',
                                'Return' => '#f1c40f',
                                'Returned' => '#f1c40f',
                                'Returns' => '#f1c40f',
                                'Exchange' => '#9b59b6',
                                'Exchanges' => '#9b59b6',
                                'Return to Vendor (RTV)' => '#e74c3c',
                                'Return to Vendor' => '#e74c3c',
                                'Return To Vendor' => '#e74c3c',
                                'Void & Cancelled Transactions' => '#95a5a6',
                                'Cart Logs' => '#34495e',
                                'Void Items' => '#34495e',
                            ];
                            
                            $grandTotal = 0;
                            foreach ($displayGroups as $g) {
                                $grandTotal += count($g['rows']);
                            }

                            foreach ($displayGroups as $g):
                                $count = count($g['rows']);
                                if ($count > 0 && $grandTotal > 0):
                                    $pct = ($count / $grandTotal) * 100;
                                    $bgColor = $groupColors[$g['label']] ?? '#7f8c8d';
                                    ?>
                                    <div class="chart-segment"
                                        style="width: <?php echo $pct; ?>%; background: <?php echo $bgColor; ?> !important; border-right: 1px solid rgba(0,0,0,0.2);">
                                    </div>
                                    <?php
                                endif;
                            endforeach;
                            ?>
                        </div>
                        <div style="display: flex; flex-wrap: wrap; gap: 15px; margin-top: 12px;">
                            <?php foreach ($displayGroups as $g):
                                $count = count($g['rows']);
                                if ($count > 0):
                                    $bgColor = $groupColors[$g['label']] ?? '#7f8c8d';
                                    ?>
                                    <div
                                        style="display: flex; align-items: center; font-size: 0.8rem; color: var(--text-primary); font-weight: 600;">
                                        <span class="legend-dot"
                                            style="display:inline-block; width: 10px; height: 10px; border-radius: 50%; background: <?php echo $bgColor; ?> !important; margin-right: 6px;"></span>
                                        <?php echo htmlspecialchars($g['label']) . ' (' . $count . ')'; ?>
                                    </div>
                                    <?php
                                endif;
                            endforeach;
                            ?>
                        </div>
                    </div>
                <?php endif; ?>

                <?php foreach ($displayGroups as $group): ?>
                    <?php
                    if ($isGroupedActivities) {
                        $activity_filter = $group['filter'];
                        // Print Section Label Header
                        echo '<h4 style="margin: 20px 0 10px 0; color: var(--text-primary); font-weight:600; padding: 10px 14px; background: var(--bg-card); border-radius: 8px; border: 1px solid var(--border-color);">' . htmlspecialchars($group['label']) . ' <span style="font-size:0.8em; color:var(--text-secondary); margin-left:10px;">(' . count($group['rows']) . ' Logs)</span></h4>';
                    }
                    ?>
                    <div class="report-table-wrapper"
                        style="<?php echo ($report_type === 'stock_movement' || $report_type === 'stock_performance') ? '' : 'overflow-x: auto;'; ?><?php echo $isGroupedActivities ? 'margin-bottom:30px;' : ''; ?>">
                        <table <?php echo $isGroupedActivities ? '' : 'id="reportTable"'; ?>
                            class="report-table<?php echo $report_type === 'stock_performance' ? ' health-report-table' : ''; ?>"
                            style="<?php echo ($report_type === 'stock_movement' || $report_type === 'stock_performance') ? 'table-layout:fixed; width:100%;' : ''; ?>">
                            <thead>
                                <tr>
                                    <?php
                                    switch ($report_type) {
                                        case 'sales_summary':
                                            echo '<th>Transaction No.</th><th>Date</th><th>Customer</th><th>Cashier</th><th>Items</th><th>Total</th><th>Discount</th><th>Subtotal</th><th>Status</th><th class="no-print">Actions</th>';
                                            break;

                                        case 'transaction_history':
                                            echo '<th>Date</th><th>Trans #</th><th>Customer</th><th>Cashier</th><th>Items</th><th>Total</th><th>Payment</th><th>Status</th><th class="no-print">Actions</th>';
                                            break;

                                        case 'product_catalog':
                                            echo '<th>Brand</th><th>Product Name</th><th>Category</th><th>Variants</th><th>Stock</th><th>Status</th><th class="no-print">Actions</th>';
                                            break;

                                        case 'customers':
                                            echo '<th>Date Added</th><th>Name / FB</th><th>Contact</th><th>Address</th><th>Orders</th><th>Spent</th><th class="no-print">Actions</th>';
                                            break;

                                        case 'audit_logs':
                                            echo '<th>Date</th><th>Total Items</th><th>Total Variance</th><th>Initiated By</th><th>Status</th><th class="no-print">Actions</th>';
                                            break;
                                        // COLUMNS FOR ACTIVITY LOGS BASED ON FILTER
                                        case 'activity_logs':
                                            // Choose table columns based on the active activity filter
                                            $af = ($activity_filter ?? 'all');
                                            if ($af === 'void_items') {
                                                echo '<th>Date</th><th>Type</th><th>Brand</th><th>Product</th><th>Processed By</th><th>Source</th>';
                                            } elseif ($af === 'returned') {
                                                echo '<th>Date</th><th>Type</th><th>Activity #</th><th>Trans #</th><th>Brand</th><th>Product</th><th>SKU</th><th>Variant</th><th>Returned Value</th><th>Prev. Stock</th><th>New Stock</th><th>Processed By</th><th>Status</th>';
                                            } elseif ($af === 'return to vendor') {
                                                echo '<th>Date</th><th>Type</th><th>Activity #</th><th>Brand</th><th>Product</th><th>SKU</th><th>Variant</th><th>Cost Price</th><th>Quantity</th><th>Total Amount</th><th>Processed By</th><th>Status</th><th>Source</th>';
                                            } elseif ($af === 'exchange') {
                                                echo '<th>Date</th><th>Type</th><th>Activity #</th><th>Trans #</th><th>Brand</th><th>Product</th><th>SKU</th><th>Variant</th><th>Exchange Diff</th><th>Prev. Stock</th><th>New Stock</th><th>Processed By</th><th>Status</th>';
                                            } elseif ($af === 'sales') {
                                                echo '<th>Date</th><th>Trans #</th><th>Brand</th><th>Product</th><th>SKU</th><th>Variant</th><th>Qty</th><th>Selling Price</th><th>Discount</th><th>Total Amount</th><th>Processed By</th><th>Payment</th><th>Status</th>';
                                            } elseif ($af === 'purchase_orders') {
                                                echo '<th>Date</th><th>Type</th><th>Activity #</th><th>Brand</th><th>Product</th><th>SKU</th><th>Variant</th><th>Qty Ordered</th><th>Qty Received</th><th>Selling Price</th><th>Cost Price</th><th>Prev. Stock</th><th>New Stock</th><th>Processed By</th><th>Status</th><th>Source</th>';
                                            } elseif ($af === 'stock_adjustment') {
                                                echo '<th>Date</th><th>Type</th><th>Activity #</th><th>Brand</th><th>Product</th><th>SKU</th><th>Variant</th><th>Qty Change</th><th>Prev. Stock</th><th>New Stock</th><th>Processed By</th><th>Status</th><th>Source</th>';
                                            } else {
                                                echo '<th>Date</th><th>Type</th><th>Activity #</th><th>Status</th><th>Brand</th><th>Product</th><th>SKU</th><th>Variant</th><th>Qty Ordered</th><th>Prev. Stock</th><th>New Stock</th><th>Processed By</th><th>Source</th>';
                                            }
                                            break;


                                        case 'stock_movement':
                                            echo '<th class="no-print" style="width:36px; text-align:center;"></th><th>PRODUCT / PRODUCT VARIANT</th><th style="width:13%;">SKU</th><th style="width:13%;">SIZE &amp; COLOR</th><th style="text-align:center; width:9%;">STOCK</th><th style="text-align:center; width:7%;">IN (+)</th><th style="text-align:center; width:7%;">OUT (−)</th>';
                                            break;


                                        case 'product_sales':
                                            echo '<th>Brand</th><th>Product</th><th>Category</th><th>SKU</th><th>Size</th><th>Color</th><th>Units Sold</th><th>Cost Price</th><th>Selling Price</th><th>Revenue</th><th>Profit</th><th>Margin %</th>';
                                            break;




                                        case 'top_selling':
                                            echo '<th>#</th><th>Brand</th><th>Product</th><th>Category</th><th>Units Sold</th><th>Revenue</th><th>Profit</th><th>Sales Count</th><th>Avg Qty/Sale</th>';
                                            break;




                                        case 'purchase_orders':
                                            echo '<th>PO Number</th><th>Supplier</th><th>Order Date</th><th>Expected Delivery</th><th>Actual Delivery</th><th>Items</th><th>Quantity</th><th>Total</th><th>Status</th><th>Payment</th><th>Ordered By</th>';
                                            break;

                                        case 'x_read':
                                            if ($Role === 'CASHIER') {
                                                echo '<th>Transaction / Date</th><th>Customer</th><th>Items</th><th>Amount</th><th>Discount</th><th>Payment</th><th>Cashier</th><th>Status</th>';
                                            } else {
                                                echo '<th>Shift #</th><th>Cashier</th><th>Opened At</th><th>Closed At</th><th>Opening Bal.</th><th>Total Sales</th><th>Transactions</th><th>Items</th><th>Status</th>';
                                            }
                                            break;

                                        case 'z_read':
                                            echo '<th>Date</th><th>Subtotal</th><th>VAT</th><th>Discounts</th><th>Returns</th><th>Total</th><th>Items Sold</th><th>Transactions</th><th>Generated At</th>';
                                            break;

                                        case 'stock_performance':
                                            echo '<th style="width:29%;">Product &amp; Brand</th><th style="width:13%;">SKU</th><th style="width:14%;">Size &amp; Color</th><th style="text-align:center; width:9%;">Current Stock</th><th style="text-align:center; width:7%;">Units Sold</th><th style="text-align:center; width:8%;">Sell-Through %</th><th style="text-align:center; width:11%;">Health Status</th><th class="no-print" style="text-align:center; width:9%;">Action</th>';
                                            break;

                                        case 'receiving_history':
                                            echo '<th>Date</th><th>Stock-In #</th><th>PO #</th><th>Brand</th><th>Product</th><th>SKU</th><th>Qty</th><th>Cost</th><th>Subtotal</th>';
                                            break;



                                        case 'sales_trends':
                                            echo '<th>Date / Label</th><th>Value</th>';
                                            break;
                                    }
                                    ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $row_num = 1;
                                $previous_day = null;
                                $lastRenderedSaleKey = null;
                                foreach ($group['rows'] as $row):
                                    if ($report_type === 'x_read' && $Role === 'CASHIER') {
                                        $current_day = date('Y-m-d', strtotime($row['Sale_Date']));
                                        if ($previous_day !== $current_day) {
                                            $previous_day = $current_day;
                                            $day_label = date('F j, Y', strtotime($row['Sale_Date']));
                                            echo '<tr class="day-group-row" style="background:#161d27;">
                                                <td colspan="8" style="font-weight:700; letter-spacing:0.04em; color:#dfe6f3; padding:10px 12px;">
                                                    <i class="fas fa-calendar-day" style="margin-right:8px;"></i>' . htmlspecialchars($day_label) . '
                                                </td>
                                              </tr>';
                                        }
                                    }

                                    switch ($report_type) {

                                        case 'sales_summary':
                                            ?>
                                            <tr>
                                                <td><strong>
                                                        <?php echo htmlspecialchars($row['Transaction_Number']); ?>
                                                    </strong></td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Sale_Date']); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Customer_Name'] ?? 'Walk-in'); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Cashier']); ?>
                                                </td>
                                                <td>
                                                    <?php echo $row['Total_Items']; ?>
                                                </td>
                                                <td>₱
                                                    <?php echo number_format($row['Subtotal'], 2); ?>
                                                </td>
                                                <td class="text-danger">-₱
                                                    <?php echo number_format($row['Discount_Amount'], 2); ?>
                                                </td>
                                                <td><strong>₱
                                                        <?php echo number_format($row['Total'], 2); ?>
                                                    </strong></td>
                                                <td><span class="status-badge status-<?php echo strtolower($row['Status']); ?>">
                                                        <?php echo htmlspecialchars($row['Status']); ?>
                                                    </span>
                                                </td>

                                            </tr>
                                            <?php
                                            break;

                                        case 'transaction_history':
                                            ?>
                                            <tr>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Sale_Date']); ?>
                                                </td>
                                                <td><strong>
                                                        <?php echo htmlspecialchars($row['Transaction_Number']); ?>
                                                    </strong></td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Customer_Name'] ?? 'Walk-in'); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Cashier']); ?>
                                                </td>
                                                <td>
                                                    <?php echo $row['Total_Items']; ?>
                                                </td>
                                                <td><strong>₱
                                                        <?php echo number_format($row['Total'], 2); ?>
                                                    </strong></td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Payment_Method']); ?>
                                                </td>
                                                <td><span class="status-badge status-<?php echo strtolower($row['Status']); ?>">
                                                        <?php echo htmlspecialchars($row['Status']); ?>
                                                    </span>
                                                </td>
                                                <td class="no-print">
                                                    <div class="action-buttons">
                                                        <button class="btn btn-sm btn-info"
                                                            onclick="viewSaleDetails(<?php echo $row['Sale_ID']; ?>)" title="View Details">
                                                            <i class="fas fa-eye"></i> View Details
                                                        </button>
                                                    </div>
                                                </td>
                                            </tr>
                                            <?php
                                            break;



                                        case 'product_catalog':
                                            ?>
                                            <tr>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Brand']); ?>
                                                </td>
                                                <td><strong>
                                                        <?php echo htmlspecialchars($row['Product_Name']); ?>
                                                    </strong></td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Category_Name']); ?>
                                                </td>
                                                <td><span class="badge">
                                                        <?php echo $row['Variant_Count']; ?> Variants
                                                    </span></td>
                                                <td>
                                                    <span
                                                        class="badge <?php echo $row['Total_Stock'] <= 2 ? 'variance-neg' : 'variance-pos'; ?>"
                                                        style="color:white; padding: 4px 8px; border-radius: 4px;">
                                                        <?php echo $row['Total_Stock']; ?> in stock
                                                    </span>
                                                </td>
                                                <td><span class="status-badge status-<?php echo strtolower($row['Status']); ?>">
                                                        <?php echo $row['Status']; ?>
                                                    </span>
                                                </td>
                                                <td class="no-print">
                                                    <div class="action-buttons">
                                                        <button class="btn btn-sm btn-secondary"
                                                            onclick="viewVariants(<?php echo $row['Product_ID']; ?>)" title="View Variants">
                                                            <i class="fas fa-layer-group"></i> View Variants
                                                        </button>
                                                    </div>
                                                </td>
                                            </tr>
                                            <?php
                                            break;

                                        case 'customers':
                                            ?>
                                            <tr>
                                                <td>
                                                    <?php echo date('M d, Y', strtotime($row['Created_At'])); ?>
                                                </td>
                                                <td>
                                                    <div style="font-weight: 600;">
                                                        <?php echo htmlspecialchars(trim($row['First_Name'] . ' ' . $row['Last_Name']) ?: 'Unnamed'); ?>
                                                    </div>
                                                    <div style="font-size: 0.8em; color: var(--text-secondary);">
                                                        <?php echo htmlspecialchars($row['FB_Name'] ? 'FB: ' . $row['FB_Name'] : ''); ?>
                                                    </div>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Contact_Number'] ?: '-'); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Delivery_Address'] ?: '-'); ?>
                                                </td>
                                                <td><span class="badge">
                                                        <?php echo $row['Total_Orders']; ?>
                                                    </span></td>
                                                <td><strong>₱
                                                        <?php echo number_format($row['Total_Spent'], 2); ?>
                                                    </strong></td>
                                                <td class="no-print">
                                                    <div class="action-buttons">
                                                        <?php $custFullName = trim($row['First_Name'] . ' ' . $row['Last_Name']) ?: 'Unnamed'; ?>
                                                        <button type="button" class="btn btn-sm btn-secondary view-order-history-btn"
                                                            data-customer-id="<?php echo (int) $row['Customer_ID']; ?>"
                                                            data-customer-name="<?php echo htmlspecialchars($custFullName, ENT_QUOTES, 'UTF-8'); ?>"
                                                            title="Order History">
                                                            <i class="fas fa-history"></i>
                                                        </button>
                                                        <button type="button" class="btn btn-sm btn-warning view-customer-reviews-btn"
                                                            data-customer-id="<?php echo (int) $row['Customer_ID']; ?>"
                                                            data-customer-name="<?php echo htmlspecialchars($custFullName, ENT_QUOTES, 'UTF-8'); ?>"
                                                            title="Customer Reviews">
                                                            <i class="fas fa-star"></i>
                                                        </button>
                                                    </div>
                                                </td>
                                            </tr>
                                            <?php
                                            break;



                                        case 'product_sales':
                                            ?>
                                            <tr>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Brand']); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Product_Name']); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Category_Name']); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['SKU']); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Size']); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Color_Name']); ?>
                                                </td>
                                                <td><strong>
                                                        <?php echo $row['Units_Sold']; ?>
                                                    </strong></td>
                                                <td>₱
                                                    <?php echo number_format($row['Cost_Price'], 2); ?>
                                                </td>
                                                <td>₱
                                                    <?php echo number_format($row['Selling_Price'], 2); ?>
                                                </td>
                                                <td><strong>₱
                                                        <?php echo number_format($row['Total_Revenue'], 2); ?>
                                                    </strong></td>
                                                <td>
                                                    <strong>₱
                                                        <?php echo number_format($row['Total_Profit'], 2); ?>
                                                    </strong>
                                                </td>
                                                <td>
                                                    <?php echo $row['Profit_Margin']; ?>%
                                                </td>
                                            </tr>
                                            <?php
                                            break;




                                        case 'top_selling':
                                            ?>
                                            <tr>
                                                <td>
                                                    <?php echo $row_num++; ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Brand']); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Product_Name']); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Category_Name']); ?>
                                                </td>
                                                <td><strong>
                                                        <?php echo $row['Total_Sold']; ?>
                                                    </strong></td>
                                                <td>₱
                                                    <?php echo number_format($row['Total_Revenue'], 2); ?>
                                                </td>
                                                <td>₱
                                                    <?php echo number_format($row['Total_Profit'], 2); ?>
                                                </td>
                                                <td>
                                                    <?php echo $row['Number_of_Sales']; ?>
                                                </td>
                                                <td>
                                                    <?php echo $row['Avg_Quantity_Per_Sale']; ?>
                                                </td>
                                            </tr>
                                            <?php
                                            break;




                                        case 'purchase_orders':
                                            ?>
                                            <tr>
                                                <td>
                                                    <strong>
                                                        <?php echo htmlspecialchars('PO-' . $row['PO_Number']); ?>
                                                    </strong>
                                                </td>
                                                <?php echo htmlspecialchars($row['Supplier_Name']); ?>
                                                </td>
                                                <td>
                                                    <?php echo date('M d, Y', strtotime($row['Order_Date'])); ?>
                                                </td>
                                                <td>
                                                    <?php echo $row['Expected_Delivery'] ? date('M d, Y', strtotime($row['Expected_Delivery'])) : '-'; ?>
                                                </td>
                                                <td>
                                                    <?php echo $row['Actual_Delivery'] ? date('M d, Y', strtotime($row['Actual_Delivery'])) : '-'; ?>
                                                </td>
                                                <td>
                                                    <?php echo $row['Total_Items']; ?>
                                                </td>
                                                <td>
                                                    <?php echo $row['Total_Quantity']; ?>
                                                </td>
                                                <td><strong>₱
                                                        <?php echo number_format($row['Subtotal'], 2); ?>
                                                    </strong></td>
                                                <td><span class="status-badge status-<?php echo strtolower($row['Status']); ?>">
                                                        <?php echo htmlspecialchars($row['Status']); ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Payment_Status']); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Ordered_By']); ?>
                                                </td>
                                            </tr>
                                            <?php
                                            break;

                                        case 'x_read':
                                            if ($Role === 'CASHIER') {
                                                $isOnline = strtoupper(trim((string) ($row['is_Online'] ?? 'No'))) === 'YES';
                                                $statusKey = strtolower(str_replace(' ', '-', trim((string) ($row['Status'] ?? ''))));
                                                ?>
                                                <tr>
                                                    <td>
                                                        <div style="font-weight:700; white-space:nowrap;">
                                                            <?php echo htmlspecialchars($row['Transaction_Number']); ?>
                                                        </div>
                                                        <div style="font-size: 0.8em; color: var(--text-secondary);">
                                                            <?php echo htmlspecialchars($row['Sale_Date']); ?>
                                                        </div>
                                                    </td>
                                                    <td><?php echo htmlspecialchars($row['Customer_Name'] ?? 'Walk-in'); ?></td>
                                                    <td><?php echo (int) ($row['Total_Items'] ?? 0); ?>
                                                        item<?php echo (int) ($row['Total_Items'] ?? 0) == 1 ? '' : 's'; ?><?php echo $isOnline ? ' <span class="badge" style="padding:3px 6px; margin-left:6px;">Online</span>' : ' <span class="badge" style="padding:3px 6px; margin-left:6px;">Walk-in</span>'; ?>
                                                    </td>
                                                    <td><strong>₱<?php echo number_format((float) ($row['Total'] ?? 0), 2); ?></strong></td>
                                                    <td class="text-danger">
                                                        -₱<?php echo number_format((float) ($row['Discount_Amount'] ?? 0), 2); ?></td>
                                                    <td>
                                                        <?php echo htmlspecialchars($row['Payment_Method'] ?? '—'); ?>
                                                    </td>
                                                    <td><?php echo htmlspecialchars($row['Cashier'] ?? '—'); ?></td>
                                                    <td><span
                                                            class="status-badge status-<?php echo $statusKey; ?>"><?php echo htmlspecialchars($row['Status']); ?></span>
                                                    </td>
                                                </tr>
                                                <?php
                                            } else {
                                                ?>
                                                <tr>
                                                    <td><strong>#
                                                            <?php echo $row['Drawer_ID']; ?>
                                                        </strong></td>
                                                    <td>
                                                        <?php echo htmlspecialchars($row['First_Name'] . ' ' . $row['Last_Name']); ?>
                                                    </td>
                                                    <td>
                                                        <?php echo date('M d, Y h:i A', strtotime($row['Opened_At'])); ?>
                                                    </td>
                                                    <td>
                                                        <?php echo $row['Closed_At'] ? date('M d, Y h:i A', strtotime($row['Closed_At'])) : '-'; ?>
                                                    </td>
                                                    <td>₱
                                                        <?php echo number_format($row['Opening_Balance'], 2); ?>
                                                    </td>
                                                    <td><strong>₱
                                                            <?php echo number_format($row['Total_Sales'], 2); ?>
                                                        </strong></td>
                                                    <td>
                                                        <?php echo $row['Trans_Count']; ?>
                                                    </td>
                                                    <td>
                                                        <?php echo $row['Items_Count']; ?>
                                                    </td>
                                                    <td><span class="status-badge status-<?php echo strtolower($row['Status']); ?>">
                                                            <?php echo $row['Status']; ?>
                                                        </span>
                                                    </td>
                                                </tr>
                                                <?php
                                            }
                                            break;

                                        case 'z_read':
                                            ?>
                                            <tr>
                                                <td><strong>
                                                        <?php echo date('M d, Y', strtotime($row['Date'])); ?>
                                                    </strong></td>
                                                <td>₱
                                                    <?php echo number_format($row['Total_Sales'], 2); ?>
                                                </td>
                                                <td>₱
                                                    <?php echo number_format($row['Total_VAT'], 2); ?>
                                                </td>
                                                <td>₱
                                                    <?php echo number_format($row['Total_Discounts'], 2); ?>
                                                </td>
                                                <td>₱
                                                    <?php echo number_format($row['Total_Returns'], 2); ?>
                                                </td>
                                                <td><strong>₱
                                                        <?php echo number_format($row['Net_Sales'], 2); ?>
                                                    </strong></td>
                                                <td>
                                                    <?php echo $row['Items_Sold']; ?>
                                                </td>
                                                <td>
                                                    <?php echo $row['Transactions_Count']; ?>
                                                </td>
                                                <td>
                                                    <?php echo $row['Generated_At'] ? date('M d, Y h:i A', strtotime($row['Generated_At'])) : '<em style="color:var(--text-secondary)">Pending</em>'; ?>
                                                </td>
                                            </tr>
                                            <?php
                                            break;

                                        case 'audit_logs':
                                            $auditDateFormatted = date('M d, Y', strtotime($row['Audit_Date']));
                                            $statusStr = $row['Status'] ?? 'PENDING';
                                            $statusClass = strtolower($statusStr);
                                            $varianceVal = (int) ($row['Total_Variance'] ?? 0);
                                            $varianceBadgeClass = $varianceVal > 0 ? 'variance-pos' : ($varianceVal < 0 ? 'variance-neg' : 'variance-zero');
                                            ?>
                                            <tr>
                                                <td><strong>
                                                        <?php echo $auditDateFormatted; ?>
                                                    </strong></td>
                                                <td>
                                                    <?php echo number_format($row['Total_Items'] ?? 0); ?> items
                                                </td>
                                                <td>
                                                    <span class="variance-badge <?php echo $varianceBadgeClass; ?>">
                                                        <?php echo ($varianceVal > 0 ? '+' : '') . $varianceVal; ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Initiator'] ?? 'Unknown'); ?>
                                                </td>
                                                <td>
                                                    <span class="status-badge status-<?php echo $statusClass; ?>">
                                                        <?php echo htmlspecialchars($statusStr === 'APPROVED' ? 'COMPLETED' : $statusStr); ?>
                                                    </span>
                                                </td>
                                                <td class="no-print">
                                                    <div class="action-buttons" style="display:flex; gap:6px; align-items:center;">
                                                        <button type="button" class="btn btn-sm btn-info"
                                                            onclick="viewAuditDetails(<?php echo (int) $row['Audit_ID']; ?>, '<?php echo htmlspecialchars($auditDateFormatted, ENT_QUOTES); ?>')"
                                                            title="View Details">
                                                            <i class="fas fa-eye"></i>
                                                        </button>
                                                    </div>
                                                </td>
                                            </tr>
                                            <?php
                                            break;

                                        case 'stock_performance':
                                            $vId = (int) ($row['Variant_ID'] ?? 0);
                                            $movements = $row['Movements'] ?? [];
                                            $movementCount = count($movements);
                                            $sizeStr = trim(($row['Size'] ?? '') . ' ' . ($row['Size_Unit'] ?? ''));
                                            if ($sizeStr === '')
                                                $sizeStr = 'N/A';
                                            $colorStr = $row['Color_Name'] ?? 'N/A';
                                            $currentStock = (int) ($row['Current_Stock'] ?? 0);
                                            $unitsSold = (int) ($row['Units_Sold'] ?? 0);
                                            $totalInflow = (int) ($row['Total_Inflow'] ?? 0);
                                            $totalOutflow = (int) ($row['Total_Outflow'] ?? 0);
                                            $brand = $row['Brand'] ?? 'N/A';
                                            $productName = $row['Product_Name'] ?? 'N/A';
                                            $sku = $row['SKU'] ?? 'N/A';
                                            $healthStatus = $row['Health_Status'] ?? 'Healthy';

                                            $healthBadgeStyle = 'background:#2980b9; color:#fff;';
                                            $healthIcon = 'fa-check';
                                            if ($healthStatus === 'Fast Moving') {
                                                $healthBadgeStyle = 'background:#27ae60; color:#fff;';
                                                $healthIcon = 'fa-bolt';
                                            } elseif ($healthStatus === 'Slow Moving') {
                                                $healthBadgeStyle = 'background:#e67e22; color:#fff;';
                                                $healthIcon = 'fa-arrow-trend-down';
                                            } elseif ($healthStatus === 'Out of Stock') {
                                                $healthBadgeStyle = 'background:#c0392b; color:#fff;';
                                                $healthIcon = 'fa-triangle-exclamation';
                                            }

                                            $itemJsonData = [
                                                'brand' => $brand,
                                                'product_name' => $productName,
                                                'sku' => $sku,
                                                'size' => $sizeStr,
                                                'color' => $colorStr,
                                                'category' => $row['Category_Name'] ?? 'N/A',
                                                'current_stock' => $currentStock,
                                                'units_sold' => $unitsSold,
                                                'sell_through_rate' => $row['Sell_Through_Rate'] ?? 0,
                                                'total_inflow' => $totalInflow,
                                                'total_outflow' => $totalOutflow,
                                                'health_status' => $healthStatus,
                                                'movements' => $movements
                                            ];
                                            ?>
                                            <!-- COMPACT INVENTORY HEALTH ROW -->
                                            <tr class="parent-entry-row" id="parent-row-<?php echo $vId; ?>">
                                                <td>
                                                    <div style="display:flex; align-items:center; gap:6px;">
                                                        <span class="parent-badge-tag"><?php echo htmlspecialchars($brand); ?></span>
                                                        <strong style="color:var(--text-primary); font-size:0.86rem;">
                                                            <?php echo htmlspecialchars($productName); ?>
                                                        </strong>
                                                    </div>
                                                </td>
                                                <td>
                                                    <code
                                                        style="font-weight:700; font-size:0.8rem; color:var(--accent-primary);"><?php echo htmlspecialchars($sku); ?></code>
                                                </td>
                                                <td style="font-size:0.82rem;">
                                                    <?php echo htmlspecialchars($sizeStr); ?> / <?php echo htmlspecialchars($colorStr); ?>
                                                </td>
                                                <td style="text-align:center;">
                                                    <span
                                                        style="display:inline-block; padding:2px 8px; border-radius:6px; font-weight:700; font-size:0.82rem; background:rgba(52, 152, 219, 0.15); color:#3498db; border:1px solid rgba(52, 152, 219, 0.3);">
                                                        <?php echo number_format($currentStock); ?>
                                                    </span>
                                                </td>
                                                <td style="text-align:center; font-size:0.82rem; font-weight:600;">
                                                    <?php echo number_format($unitsSold); ?>
                                                </td>
                                                <td
                                                    style="text-align:center; font-size:0.82rem; font-weight:700; color:var(--text-primary);">
                                                    <?php echo number_format((float) ($row['Sell_Through_Rate'] ?? 0), 1); ?>%
                                                </td>
                                                <td style="text-align:center;">
                                                    <span class="badge"
                                                        style="<?php echo $healthBadgeStyle; ?> padding:3px 8px; border-radius:10px; font-size:0.72rem; font-weight:700; display:inline-flex; align-items:center; gap:4px;">
                                                        <i class="fas <?php echo $healthIcon; ?>" style="font-size:10px;"></i>
                                                        <?php echo htmlspecialchars($healthStatus); ?>
                                                    </span>
                                                </td>
                                                <td class="no-print" style="text-align:center;">
                                                    <button type="button" class="btn btn-sm btn-info inventory-health-view-btn"
                                                        data-inventory-movement="<?php echo htmlspecialchars(json_encode($itemJsonData, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>"
                                                        style="height:28px; padding:0 10px; font-size:11px; font-weight:600; display:inline-flex; align-items:center; gap:5px; border-radius:6px; border:none; cursor:pointer;">
                                                        <i class="fas fa-eye"></i> View
                                                    </button>
                                                </td>
                                            </tr>
                                            <?php
                                            break;

                                        case 'receiving_history':
                                            ?>
                                            <tr>
                                                <td>
                                                    <?php echo date('M d, Y', strtotime($row['Transaction_Date'])); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Transaction_Number']); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['PO_Number'] ?? '-'); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Brand']); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Product_Name']); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['SKU']); ?>
                                                </td>
                                                <td>
                                                    <?php echo $row['Received_Qty']; ?>
                                                </td>
                                                <td>₱
                                                    <?php echo number_format($row['Cost_Price'], 2); ?>
                                                </td>
                                                <td><strong>₱
                                                        <?php echo number_format($row['Subtotal'], 2); ?>
                                                    </strong></td>
                                            </tr>
                                            <?php
                                            break;

                                        case 'activity_logs':
                                            ?>
                                            <?php
                                            $isDamaged = stripos($row['Notes'] ?? '', '[DAMAGED PRODUCT]') !== false || (isset($row['Is_Damaged']) && $row['Is_Damaged'] === 'YES');
                                            $qtyChanged = $row['Qty_Changed'] ?? '';
                                            $qtyDisplay = $isDamaged ? abs($qtyChanged) : $qtyChanged;
                                            $qtyColor = ($isDamaged || ($qtyChanged !== '' && $qtyChanged < 0)) ? '#e74c3c' : '#2ecc71';
                                            $entryDate = $row['Entry_Date'] ?? $row['Transaction_Date'] ?? '';
                                            $rawNotes = $row['Notes'] ?? '';
                                            $cartRefNumber = '';
                                            if (strtoupper($row['Source'] ?? '') === 'CART') {
                                                if (preg_match('/Sale\s*#\s*([^\|\s]+)/i', $rawNotes, $match)) {
                                                    $cartRefNumber = $match[1];
                                                } elseif (preg_match('/Transaction\s*#\s*([^\|\s]+)/i', $rawNotes, $match)) {
                                                    $cartRefNumber = $match[1];
                                                }
                                            }
                                            $referenceNumber = $row['Reference_Number'] ?? ($row['Transaction_Number'] ?? ($cartRefNumber ?: '—'));
                                            $extractedNotes = preg_replace('/\[DAMAGED PRODUCT\]\s*/i', '', $rawNotes);
                                            $extractedNotes = preg_replace('/^\s*\[ADJUSTMENT[^\]]*\][^\.]*\.\s*/i', '', $extractedNotes);
                                            if (preg_match('/Note:\s*(.+)$/i', $extractedNotes, $noteMatch)) {
                                                $extractedNotes = trim($noteMatch[1]);
                                            }
                                            $extractedNotes = trim($extractedNotes, ". \t\n\r");
                                            $notes = htmlspecialchars($extractedNotes);
                                            $activityType = strtoupper(trim($row['Activity_Type'] ?? ''));
                                            $isVoided = stripos($rawNotes, 'Voided Transaction') !== false || str_contains($activityType, 'VOID');
                                            $originalSaleNumber = $row['Related_Sale_Number'] ?? '';
                                            $badgeLabel = $activityType ?: $activitySource;
                                            $badgeColor = '#95a5a6';
                                            $rowBorder = '';
                                            if ($isDamaged || (($activity_filter ?? '') === 'damaged' && $activityType === 'ADJUSTMENT')) {
                                                $badgeLabel = 'DAMAGED';
                                                $badgeColor = '#e67e22';
                                                $rowBorder = '';
                                            } elseif ($isVoided || $activityType === 'VOID' || $activityType === 'REFUND') {
                                                $badgeLabel = 'VOID';
                                                $badgeColor = '#e74c3c';
                                                $rowBorder = '';
                                            } elseif ($activityType === 'SALE') {
                                                $badgeLabel = 'SALE';
                                                $badgeColor = '#2ecc71';
                                                $rowBorder = '';
                                            } elseif ($activityType === 'PURCHASE ORDER' || $activityType === 'PURCHASE') {
                                                $badgeLabel = 'PURCHASE ORDER';
                                                $badgeColor = '#3498db';
                                                $rowBorder = '';
                                            } elseif ($activitySource === 'CART') {
                                                $badgeLabel = str_contains(strtoupper($activityType), 'VOID') ? 'VOID ITEM' : ($activityType ?: 'CART ACTION');
                                                $badgeColor = '#9b59b6';
                                                $rowBorder = '';
                                            } elseif ($activityType === 'ADJUSTMENT') {
                                                $badgeLabel = 'ADJUSTMENT';
                                                $badgeColor = '#f1c40f';
                                                $rowBorder = '';
                                            } elseif ($activityType === 'STOCK ADDITION') {
                                                $badgeLabel = 'STOCK ADDITION';
                                                $badgeColor = '#1abc9c';
                                                $rowBorder = '';
                                            }
                                            // badge class mapping for consistent styling
                                            $badgeClass = 'activity-badge';
                                            if ($isDamaged || (($activity_filter ?? '') === 'damaged' && $activityType === 'ADJUSTMENT')) {
                                                $badgeClass .= ' activity-badge-damaged';
                                            } elseif ($isVoided || $activityType === 'REFUND') {
                                                $badgeClass .= ' activity-badge-refund';
                                            } elseif ($activityType === 'SALE') {
                                                $badgeClass .= ' activity-badge-sale';
                                            } elseif ($activityType === 'PURCHASE ORDER' || $activityType === 'PURCHASE') {
                                                $badgeClass .= ' activity-badge-po';
                                            } elseif ($activitySource === 'CART') {
                                                $badgeClass .= ' activity-badge-cart';
                                            } elseif ($activityType === 'ADJUSTMENT') {
                                                $badgeClass .= ' activity-badge-adjust';
                                            } elseif ($activityType === 'STOCK ADDITION') {
                                                $badgeClass .= ' activity-badge-stockadd';
                                            }
                                            $variantLabel = trim(($row['Size'] ?? '') . ' / ' . ($row['Color_Name'] ?? '')) ?: '—';
                                            $sourceLabel = '';
                                            if ($isDamaged) {
                                                $sourceLabel = $notes ? 'Note: ' . $notes : 'Damaged Product';
                                            } elseif ($isVoided) {
                                                if ($originalSaleNumber) {
                                                    $sourceLabel = 'Void of Sale: ' . $originalSaleNumber;
                                                } elseif ($cartRefNumber) {
                                                    $sourceLabel = 'Refund of Sale #' . $cartRefNumber;
                                                } else {
                                                    $sourceLabel = $notes ? 'Refund note: ' . $notes : 'Refund Transaction';
                                                }
                                            } elseif ($activityType === 'PURCHASE ORDER') {
                                                if (preg_match('/Received\s*([0-9]+),\s*Returned\s*([0-9]+)\.\s*Rider:\s*([^\.]+)\.?/i', $row['Notes'] ?? '', $poMatch)) {
                                                    $sourceLabel = 'Received ' . $poMatch[1] . ', Returned ' . $poMatch[2] . '. Rider: ' . trim($poMatch[3]);
                                                } else {
                                                    $sourceLabel = 'Note: ' . ($notes ?: 'Purchase order activity');
                                                }
                                            } elseif ($activityType === 'SALE') {
                                                $sourceLabel = (strtoupper(trim($row['is_Online'] ?? 'No')) === 'YES') ? 'Online Customer' : 'Walk-in Customer';
                                            } elseif ($activityType === 'STOCK ADDITION' || $activityType === 'ADD PRODUCT') {
                                                $sourceLabel = $notes ? 'Note: ' . $notes : ($activityType === 'ADD PRODUCT' ? 'Add Product' : 'Stock Addition');
                                            } elseif ($activityType === 'RETURN' || $activityType === 'RETURNED') {

                                                $sourceLabel = $notes ? $notes : 'Customer Return';

                                            } else {
                                                $sourceLabel = $activitySource;
                                            }
                                            $actionData = json_encode([
                                                'Entry_Date' => $entryDate,
                                                'Activity_Type' => $activityType,
                                                'Activity_ID' => $row['Activity_ID'] ?? null,
                                                'Sale_ID' => $row['Sale_ID'] ?? null,
                                                'Reference_Number' => $referenceNumber,
                                                'Related_Sale_Number' => $originalSaleNumber,
                                                'Brand' => $row['Brand'] ?? '',
                                                'Product_Name' => $row['Product_Name'] ?? '',
                                                'SKU' => $row['SKU'] ?? '',
                                                'Variant' => $variantLabel,
                                                'Qty_Changed' => $qtyDisplay,
                                                'Previous_Stock' => $row['Previous_Stock'] ?? '',
                                                'New_Stock' => $row['New_Stock'] ?? '',
                                                'Processed_By' => $row['Processed_By'] ?? '',
                                                'Source' => $sourceLabel,
                                                'Notes' => $notes,
                                                'Selling_Price' => $row['Selling_Price'] ?? null,
                                                'Cost_Price' => $row['Cost_Price'] ?? null,
                                                'Profit' => $row['Profit'] ?? null,
                                            ], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP);
                                            ?>
                                            <?php if (($activity_filter ?? '') === 'sales'): ?>
                                                <?php
                                                $lastSaleGroupKey = $lastSaleGroupKey ?? null;
                                                $discountAppliedSaleKeys = $discountAppliedSaleKeys ?? [];
                                                $saleGroupKey = (string) (($row['Sale_ID'] ?? '') !== '' ? ($row['Sale_ID'] ?? '') : ($referenceNumber ?? $row['Entry_ID'] ?? ''));
                                                $isFreebieRow = strtoupper(trim((string) ($row['Category_Name'] ?? ''))) === 'SOCK-FREEBIES';
                                                $renderAsChild = $isFreebieRow && $lastSaleGroupKey !== null && $lastSaleGroupKey === $saleGroupKey;
                                                if (!$isFreebieRow) {
                                                    $lastSaleGroupKey = $saleGroupKey;
                                                }
                                                ?>
                                                <tr
                                                    style="<?php echo $renderAsChild ? ' background: rgba(34, 197, 94, 0.06);' : ''; ?>"> echo $renderAsChild ? ' background: rgba(34, 197, 94, 0.06);' : ''; ?><?php echo $renderAsChild ? ' border-left: 3px solid #22c55e;' : ''; ?>">
                                                    <td>
                                                        <?php echo $entryDate ? date('M d, Y h:i A', strtotime($entryDate)) : '—'; ?>
                                                    </td>
                                                    <td><strong>
                                                            <?php echo htmlspecialchars($referenceNumber); ?>
                                                        </strong></td>
                                                    <td>
                                                        <?php echo htmlspecialchars($row['Brand'] ?? '—'); ?>
                                                    </td>
                                                    <td>
                                                        <?php echo htmlspecialchars($row['Product_Name'] ?? '—'); ?>
                                                    </td>
                                                    <td><code><?php echo htmlspecialchars($row['SKU'] ?? '—'); ?></code></td>
                                                    <td>
                                                        <?php echo htmlspecialchars($variantLabel); ?>
                                                    </td>
                                                    <td>
                                                        <?php echo htmlspecialchars($row['Qty_Changed'] ?? '—'); ?>
                                                    </td>
                                                    <td>₱
                                                        <?php echo number_format((float) ($row['Selling_Price'] ?? 0), 2); ?>
                                                    </td>
                                                    <?php
                                                    $isFirstRowOfSale = !isset($discountAppliedSaleKeys[$saleGroupKey]);
                                                    if ($isFirstRowOfSale) {
                                                        $discountAppliedSaleKeys[$saleGroupKey] = true;
                                                    }
                                                    $discountValue = $isFirstRowOfSale ? abs((float) ($row['Discount_Amount'] ?? 0)) : 0;
                                                    ?>
                                                    <td style="color:#22c55e; font-weight:700;">
                                                        ₱<?php echo number_format($discountValue, 2); ?>
                                                    </td>
                                                    <td>
                                                        <?php
                                                        $qtySold = abs((float) ($row['Qty_Changed'] ?? 0));
                                                        $unitSellingPrice = (float) ($row['Selling_Price'] ?? 0);
                                                        $totalAmountValue = ($qtySold * $unitSellingPrice) - $discountValue;
                                                        ?>
                                                        ₱<?php echo number_format($totalAmountValue, 2); ?>
                                                    </td>
                                                    <td>
                                                        <?php echo htmlspecialchars($row['Processed_By'] ?? '—'); ?>
                                                    </td>
                                                    <td>
                                                        <div style="font-weight: 600;">
                                                            <?php
                                                            $payMethod = htmlspecialchars($row['Payment_Method'] ?? '—');
                                                            $saleStat = strtoupper(trim((string) ($row['Status'] ?? '')));
                                                            if (in_array($saleStat, ['PAYMENT VERIFICATION', 'RE-UPLOAD PROOF OF PAYMENT']) && !in_array(strtoupper($payMethod), ['GCASH', 'BANK TRANSFER'])) {
                                                                echo '—';
                                                            } else {
                                                                echo $payMethod ?: '—';
                                                            }
                                                            ?>
                                                        </div>
                                                        <?php
                                                        $refVal = trim($row['Payment_Reference'] ?? '');
                                                        if (strtoupper($payMethod) !== 'CASH' && $refVal !== '' && $payMethod !== '—'):
                                                            $isImg = (stripos($refVal, 'uploads/') !== false || stripos($refVal, '.jpg') !== false || stripos($refVal, '.png') !== false || stripos($refVal, '.jpeg') !== false);
                                                            if ($isImg):
                                                                $cleanRef = ltrim(str_replace('\\', '/', $refVal), '/');
                                                                if (stripos($cleanRef, 'INVENTORY_SYSTEM') === 0) {
                                                                    $cleanRef = ltrim(substr($cleanRef, strlen('INVENTORY_SYSTEM')), '/');
                                                                }
                                                                $imgUrl = "/INVENTORY_SYSTEM/" . $cleanRef;
                                                                ?>
                                                                <div style="margin-top: 4px;">
                                                                    <button type="button" class="view-receipt-btn"
                                                                        data-receipt-url="<?php echo htmlspecialchars($imgUrl, ENT_QUOTES, 'UTF-8'); ?>"
                                                                        style="
        font-size:11px;
        padding:3px 6px;
        border:none;
        border-radius:4px;
        background:rgba(52,152,219,0.1);
        color:#3498db;
        display:inline-flex;
        align-items:center;
        gap:4px;
        font-weight:600;
        cursor:pointer;
        position:relative;
        z-index:9999;
        pointer-events:auto;
    ">
                                                                        <i class="fas fa-image"></i> View Receipt
                                                                    </button>
                                                                </div>
                                                            <?php else: ?>
                                                                <div style="font-size: 0.8em; color: var(--text-secondary);">
                                                                    Ref: <?php echo htmlspecialchars($refVal); ?>
                                                                </div>
                                                            <?php endif; ?>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td>
                                                        <?php
                                                        $saleStatus = strtoupper(trim((string) ($row['Status'] ?? 'UNKNOWN')));
                                                        $saleStatusClass = strtolower(str_replace([' ', '/'], ['-', '-'], $saleStatus));
                                                        ?>
                                                        <span
                                                            class="status-badge status-<?php echo htmlspecialchars($saleStatusClass === '' ? 'unknown' : $saleStatusClass); ?>">
                                                            <?php echo htmlspecialchars($row['Status'] ?? '—'); ?>
                                                        </span>
                                                    </td>
                                                </tr>
                                            <?php else: ?>
                                                <?php if (($activity_filter ?? '') === 'void_items'): ?>
                                                    <?php
                                                    // Extract product name from item details (Notes)
                                                    $details = $row['Notes'] ?? '';
                                                    $detailsClean = preg_replace('/\[.*?\]/', '', $details);
                                                    $productName = '';
                                                    if (preg_match('/["\']([^"\']+)["\']/', $detailsClean, $m)) {
                                                        $productName = trim($m[1]);
                                                    } else {
                                                        $productName = preg_replace('/\b(Removed|Cleared|from cart|from the cart)\b/i', '', $detailsClean);
                                                        $productName = trim($productName, " \t\n\r\"'-.()");
                                                    }
                                                    // Derive brand as first word of product name if available
                                                    $brandPart = '';
                                                    if ($productName !== '') {
                                                        $parts = preg_split('/\s+/', $productName);
                                                        $brandPart = $parts[0] ?? '';
                                                    }
                                                    $displayDate = $entryDate ? date('M d, Y h:i A', strtotime($entryDate)) : '—';
                                                    ?>
                                                    <tr style="<?php echo $rowBorder; ?>">
                                                        <td>
                                                            <?php echo htmlspecialchars($displayDate); ?>
                                                        </td>
                                                        <td>
                                                            <span class="<?php echo $badgeClass; ?>" title="
                                <?php echo htmlspecialchars($badgeLabel); ?>">
                                                                <?php echo htmlspecialchars($badgeLabel); ?>
                                                            </span>
                                                        </td>
                                                        <td>
                                                            <?php echo htmlspecialchars($brandPart ?: ($row['Brand'] ?? '—')); ?>
                                                        </td>
                                                        <td>
                                                            <?php echo htmlspecialchars($productName ?: ($row['Product_Name'] ?? '—')); ?>
                                                        </td>
                                                        <td>

                                                            <?php echo htmlspecialchars($row['Processed_By'] ?? '—'); ?>
                                                        </td>
                                                        <?php if (!in_array(($activity_filter ?? 'all'), ['returned', 'exchange'])): ?>
                                                            <td style="font-size: 0.82rem; color: var(--text-secondary); max-width: 200px;">
                                                                <?php echo $sourceLabel; ?>
                                                            </td>
                                                        <?php endif; ?>
                                                    </tr>
                                                <?php else: ?>
                                                    <tr style="<?php echo $rowBorder; ?>">
                                                        <td>
                                                            <?php echo $entryDate ? date('M d, Y h:i A', strtotime($entryDate)) : '—'; ?>
                                                        </td>
                                                        <td>
                                                            <span class="<?php echo $badgeClass; ?>"
                                                                title="<?php echo htmlspecialchars($badgeLabel); ?>">
                                                                <?php echo htmlspecialchars($badgeLabel); ?>
                                                            </span>
                                                        </td>
                                                        <td><strong>
                                                                <?php echo ($af === 'purchase_orders' && !empty($row['PO_Number']))
                                                                    ? '' . htmlspecialchars($row['PO_Number'])
                                                                    : htmlspecialchars($row['Activity_Number'] ?? $referenceNumber); ?>
                                                            </strong></td>
                                                        <?php if (in_array($af, ['returned', 'exchange'])): ?>
                                                            <td style="font-size: 0.85em; color: var(--text-secondary);">
                                                                <?php echo htmlspecialchars($row['Related_Sale_Number'] ?? '—'); ?>
                                                            </td>
                                                        <?php endif; ?>
                                                        <?php $af = ($activity_filter ?? 'all'); ?>
                                                        <?php if ($af !== 'void_transactions' && $af !== 'void_items' && $af !== 'return to vendor' && $af !== 'purchase_orders' && $af !== 'stock_adjustment' && $af !== 'returned' && $af !== 'exchange'): ?>
                                                            <td>
                                                                <span
                                                                    class="status-badge status-<?php echo strtolower(str_replace(' ', '-', $row['Status'] ?? 'unknown')); ?>">
                                                                    <?php echo htmlspecialchars($row['Status'] ?? '—'); ?>
                                                                </span>
                                                            </td>
                                                        <?php endif; ?>
                                                        <?php if ($af !== 'void_transactions'): ?>
                                                            <td>
                                                                <?php echo htmlspecialchars($row['Brand'] ?? '—'); ?>
                                                            </td>
                                                            <td>
                                                                <?php echo htmlspecialchars($row['Product_Name'] ?? '—'); ?>
                                                            </td>
                                                            <td><code><?php echo htmlspecialchars($row['SKU'] ?? '—'); ?></code></td>
                                                            <td>
                                                                <?php echo htmlspecialchars($variantLabel); ?>
                                                            </td>
                                                        <?php endif; ?>
                                                        <?php if ($af === 'purchase_orders'): ?>
                                                            <td>
                                                                <?php echo htmlspecialchars($row['PO_Qty_Ordered'] ?? '—'); ?>
                                                            </td>
                                                            <td>
                                                                <?php echo htmlspecialchars($row['PO_Qty_Received'] ?? '—'); ?>
                                                            </td>
                                                            <td>₱<?php echo number_format(floatval($row['Selling_Price'] ?? 0), 2); ?></td>
                                                            <td>₱<?php echo number_format(floatval($row['Cost_Price'] ?? 0), 2); ?></td>
                                                            <td>
                                                                <?php echo htmlspecialchars($row['Previous_Stock'] ?? '—'); ?>
                                                            </td>
                                                            <td>
                                                                <?php echo htmlspecialchars($row['New_Stock'] ?? '—'); ?>
                                                            </td>
                                                            <td>
                                                                <?php echo htmlspecialchars($row['Processed_By'] ?? '—'); ?>
                                                            </td>
                                                            <td>
                                                                <span
                                                                    class="status-badge status-<?php echo strtolower(str_replace(' ', '-', $row['Status'] ?? 'unknown')); ?>">
                                                                    <?php echo htmlspecialchars($row['Status'] ?? '—'); ?>
                                                                </span>
                                                            </td>
                                                        <?php elseif ($af === 'stock_adjustment'): ?>
                                                            <td>
                                                                <?php echo htmlspecialchars($row['Qty_Changed'] ?? '—'); ?>
                                                            </td>
                                                            <td>
                                                                <?php echo htmlspecialchars($row['Previous_Stock'] ?? '—'); ?>
                                                            </td>
                                                            <td>
                                                                <?php echo htmlspecialchars($row['New_Stock'] ?? '—'); ?>
                                                            </td>
                                                            <td>
                                                                <?php echo htmlspecialchars($row['Processed_By'] ?? '—'); ?>
                                                            </td>
                                                            <td>
                                                                <span
                                                                    class="status-badge status-<?php echo strtolower(str_replace(' ', '-', $row['Status'] ?? 'unknown')); ?>">
                                                                    <?php echo htmlspecialchars($row['Status'] ?? '—'); ?>
                                                                </span>
                                                            </td>
                                                        <?php elseif ($af === 'returned'): ?>
                                                            <?php $returnedValue = floatval($row['Revenue'] ?? 0); ?>
                                                            <td style="color: #c0392b; font-weight: 700;">
                                                                <?php echo '₱' . number_format($returnedValue, 2); ?>
                                                            </td>
                                                            <td>
                                                                <?php echo htmlspecialchars($row['Previous_Stock'] ?? '—'); ?>
                                                            </td>
                                                            <td>
                                                                <?php echo htmlspecialchars($row['New_Stock'] ?? '—'); ?>
                                                            </td>
                                                            <td>
                                                                <?php echo htmlspecialchars($row['Processed_By'] ?? '—'); ?>
                                                            </td>
                                                        <?php elseif ($af === 'return to vendor'): ?>
                                                            <td>₱<?php echo number_format(floatval($row['Cost_Price'] ?? 0), 2); ?></td>
                                                            <td><?php echo htmlspecialchars($row['Qty_Changed'] ?? '—'); ?></td>
                                                            <td>₱<?php echo number_format(floatval($row['Revenue'] ?? 0), 2); ?></td>
                                                            <td><?php echo htmlspecialchars($row['Processed_By'] ?? '—'); ?></td>
                                                            <td>
                                                                <?php
                                                                $rtvStatusRaw = strtoupper(trim($row['Status'] ?? 'COMPLETED'));
                                                                $rtvStatusLabel = ($rtvStatusRaw === 'RETURNED') ? 'APPROVED' : ($row['Status'] ?? 'COMPLETED');
                                                                $rtvStatusClass = strtolower(str_replace(' ', '-', $rtvStatusRaw === 'RETURNED' ? 'approved' : $rtvStatusRaw));
                                                                ?>
                                                                <span class="status-badge status-<?php echo $rtvStatusClass; ?>">
                                                                    <?php echo htmlspecialchars($rtvStatusLabel); ?>
                                                                </span>
                                                            </td>
                                                        <?php elseif ($af === 'exchange'): ?>
                                                            <td
                                                                style="color: <?php echo ($row['Exchange_Difference'] ?? 0) < 0 ? '#c0392b' : '#27ae60'; ?>; font-weight: 700;">
                                                                <?php $val = $row['Exchange_Difference'] ?? 0;
                                                                echo ($val < 0 ? '-₱' : '₱') . number_format(abs($val), 2); ?>
                                                            </td>
                                                            <td>
                                                                <?php echo htmlspecialchars($row['Previous_Stock'] ?? '—'); ?>
                                                            </td>
                                                            <td>
                                                                <?php echo htmlspecialchars($row['New_Stock'] ?? '—'); ?>
                                                            </td>
                                                            <td>
                                                                <?php echo htmlspecialchars($row['Processed_By'] ?? '—'); ?>
                                                            </td>

                                                        <?php else: ?>
                                                            <td style="color: <?php echo $qtyColor; ?>; font-weight: 700;">
                                                                <?php echo $qtyDisplay !== '' ? $qtyDisplay : '—'; ?>
                                                            </td>
                                                            <td>
                                                                <?php echo htmlspecialchars($row['Previous_Stock'] ?? '—'); ?>
                                                            </td>
                                                            <td>
                                                                <?php echo htmlspecialchars($row['New_Stock'] ?? '—'); ?>
                                                            </td>
                                                            <td>
                                                                <?php echo htmlspecialchars($row['Processed_By'] ?? '—'); ?>
                                                            </td>
                                                        <?php endif; ?>
                                                        <?php if ($af === 'return to vendor'): ?>
                                                            <td style="font-size: 0.82rem; color: var(--text-secondary); max-width: 200px;">
                                                                <?php echo htmlspecialchars($row['Notes'] ?? '—'); ?>
                                                            </td>
                                                        <?php elseif (!in_array($af, ['returned', 'exchange'])): ?>
                                                            <td style="font-size: 0.82rem; color: var(--text-secondary); max-width: 200px;">
                                                                <?php echo $sourceLabel; ?>
                                                            </td>
                                                        <?php endif; ?>
                                                        <?php if (in_array($af, ['returned', 'exchange'])): ?>
                                                            <td>
                                                                <span
                                                                    class="status-badge status-<?php echo strtolower(str_replace(' ', '-', $row['Status'] ?? 'unknown')); ?>">
                                                                    <?php echo htmlspecialchars($row['Status'] ?? '—'); ?>
                                                                </span>
                                                            </td>
                                                        <?php endif; ?>
                                                    </tr>
                                                <?php endif; ?>
                                            <?php endif; ?>
                                            <?php
                                            break;

                                        case 'stock_movement':
                                            $vId = (int) ($row['Variant_ID'] ?? 0);
                                            $movements = $row['Movements'] ?? [];
                                            $movementCount = count($movements);
                                            $sizeStr = trim(($row['Size'] ?? '') . ' ' . ($row['Size_Unit'] ?? ''));
                                            if ($sizeStr === '')
                                                $sizeStr = 'N/A';
                                            $colorStr = $row['Color_Name'] ?? 'N/A';
                                            $currentStock = (int) ($row['Current_Stock'] ?? 0);
                                            $totalInflow = (int) ($row['Total_Inflow'] ?? 0);
                                            $totalOutflow = (int) ($row['Total_Outflow'] ?? 0);
                                            $brand = $row['Brand'] ?? 'N/A';
                                            $productName = $row['Product_Name'] ?? 'N/A';
                                            $sku = $row['SKU'] ?? 'N/A';
                                            ?>
                                            <!-- PARENT ENTRY: PRODUCT / PRODUCT VARIANT -->
                                            <tr class="parent-entry-row" id="parent-row-<?php echo $vId; ?>">
                                                <!-- Col 1: Toggle expand button -->
                                                <td class="no-print" style="text-align:center; padding:6px 4px !important; width:36px;">
                                                    <button type="button" class="parent-toggle-btn"
                                                        onclick="toggleParentChildRows(<?php echo $vId; ?>, this)"
                                                        style="padding:3px 7px; font-size:0.72rem; min-width:30px;">
                                                        <i class="fas fa-chevron-down"></i>
                                                    </button>
                                                </td>
                                                <!-- Col 2: Product / Brand + Movements count -->
                                                <td>
                                                    <div style="display:flex; align-items:center; gap:7px; flex-wrap:wrap;">
                                                        <span class="parent-badge-tag"><?php echo htmlspecialchars($brand); ?></span>
                                                        <span
                                                            style="font-weight:700; font-size:0.88rem; color:var(--text-primary);"><?php echo htmlspecialchars($productName); ?></span>
                                                        <span
                                                            style="display:inline-block; padding:1px 7px; border-radius:10px; font-size:0.72rem; font-weight:700; background:rgba(255,255,255,0.08); color:var(--text-secondary); margin-left:2px;">
                                                            <?php echo $movementCount; ?>
                                                            Movement<?php echo $movementCount === 1 ? '' : 's'; ?>
                                                        </span>
                                                    </div>
                                                </td>
                                                <!-- Col 3: SKU -->
                                                <td>
                                                    <code
                                                        style="font-weight:700; font-size:0.8rem; color:var(--accent-primary);"><?php echo htmlspecialchars($sku); ?></code>
                                                </td>
                                                <!-- Col 4: Size & Color -->
                                                <td style="font-size:0.82rem;"><?php echo htmlspecialchars($sizeStr); ?> /
                                                    <?php echo htmlspecialchars($colorStr); ?>
                                                </td>
                                                <!-- Col 5: Current Stock -->
                                                <td style="text-align:center;">
                                                    <span
                                                        style="display:inline-block; padding:2px 8px; border-radius:6px; font-weight:700; font-size:0.85rem; background:rgba(52,152,219,0.15); color:#3498db; border:1px solid rgba(52,152,219,0.3);">
                                                        <?php echo number_format($currentStock); ?>
                                                    </span>
                                                </td>
                                                <!-- Col 6: Inflow -->
                                                <td style="text-align:center; color:#27ae60; font-weight:700; font-size:0.88rem;">
                                                    +<?php echo number_format($totalInflow); ?></td>
                                                <!-- Col 7: Outflow -->
                                                <td style="text-align:center; color:#e74c3c; font-weight:700; font-size:0.88rem;">
                                                    −<?php echo number_format($totalOutflow); ?></td>
                                            </tr>

                                            <!-- CHILD ENTRIES: STOCK MOVEMENTS -->
                                            <?php if ($movementCount > 0): ?>
                                                <?php foreach ($movements as $mvIndex => $mv): ?>
                                                    <?php
                                                    $mvType = strtoupper(trim($mv['Activity_Type'] ?? ''));
                                                    $mvQty = (int) ($mv['Quantity'] ?? 0);
                                                    $mvDate = $mv['Entry_Date'] ? date('M d, Y', strtotime($mv['Entry_Date'])) : '—';
                                                    $mvRef = $mv['Reference_Number'] ?? '—';
                                                    $mvPrev = $mv['Previous_Stock'];
                                                    $mvNew = $mv['New_Stock'];
                                                    $mvBy = $mv['Processed_By'] ?? 'System';
                                                    $mvNotes = trim($mv['Notes'] ?? '');
                                                    if ($mvNotes === '')
                                                        $mvNotes = '—';
                                                    if (strlen($mvNotes) > 55) {
                                                        $mvNotes = htmlspecialchars(substr($mvNotes, 0, 52)) . '…';
                                                    } else {
                                                        $mvNotes = htmlspecialchars($mvNotes);
                                                    }

                                                    $badgeColor = '#95a5a6';
                                                    $isNegative = false;
                                                    if ($mvPrev !== null && $mvNew !== null) {
                                                        $diff = $mvNew - $mvPrev;
                                                        if ($diff < 0)
                                                            $isNegative = true;
                                                        $displayQty = ($diff >= 0 ? '+' : '−') . abs($diff);
                                                    } else {
                                                        if (in_array($mvType, ['SALE', 'RTV', 'RETURN_SUPPLIER'])) {
                                                            $isNegative = true;
                                                            $displayQty = '−' . abs($mvQty);
                                                        } else {
                                                            $displayQty = '+' . abs($mvQty);
                                                        }
                                                    }

                                                    switch ($mvType) {
                                                        case 'SALE':
                                                            $badgeColor = '#e74c3c';
                                                            break;
                                                        case 'PURCHASE ORDER':
                                                        case 'ADD PRODUCT':
                                                        case 'STOCK ADDITION':
                                                            $badgeColor = '#27ae60';
                                                            break;
                                                        case 'RETURN':
                                                            $badgeColor = '#3498db';
                                                            break;
                                                        case 'EXCHANGE':
                                                            $badgeColor = '#9b59b6';
                                                            break;
                                                        case 'ADJUSTMENT':
                                                            $badgeColor = '#f39c12';
                                                            break;
                                                        case 'VOID':
                                                        case 'RTV':
                                                            $badgeColor = '#e67e22';
                                                            break;
                                                    }
                                                    ?>
                                                    <tr class="child-movement-row child-of-<?php echo $vId; ?>">
                                                        <!-- Col 1: empty (no toggle needed for children) -->
                                                        <td class="no-print" style="border-right:2px solid rgba(214,60,47,0.3);"></td>
                                                        <!-- Col 2: CHILD label + date + type badge + reference -->
                                                        <td style="padding-left:16px !important;">
                                                            <div class="child-indicator-label" style="padding-left:0; margin-bottom:2px;">
                                                                <i class="fas fa-level-up-alt fa-rotate-90" style="font-size:0.65rem;"></i>
                                                                <span style="font-size:0.72rem; color:var(--text-muted);">CHILD — Stock Movement
                                                                    #<?php echo ($mvIndex + 1); ?></span>
                                                            </div>
                                                            <div style="display:flex; align-items:center; gap:5px; flex-wrap:wrap; margin-top:2px;">
                                                                <span
                                                                    style="font-size:0.72rem; color:var(--text-secondary);"><?php echo $mvDate; ?></span>
                                                                <span
                                                                    style="display:inline-block; padding:1px 6px; border-radius:8px; font-size:0.68rem; font-weight:700; color:#fff; background:<?php echo $badgeColor; ?>;"><?php echo htmlspecialchars($mvType); ?></span>
                                                                <code
                                                                    style="font-size:0.68rem; color:var(--text-secondary);"><?php echo htmlspecialchars($mvRef); ?></code>
                                                            </div>
                                                        </td>
                                                        <!-- Col 3: Processed By -->
                                                        <td style="font-size:0.78rem; color:var(--text-secondary);">
                                                            <?php echo htmlspecialchars($mvBy); ?>
                                                        </td>
                                                        <!-- Col 4: Notes -->
                                                        <td style="font-size:0.75rem; color:var(--text-muted); overflow:hidden; text-overflow:ellipsis; max-width:0;"
                                                            title="<?php echo htmlspecialchars($mv['Notes'] ?? ''); ?>"><?php echo $mvNotes; ?></td>
                                                        <!-- Col 5: Stock flow prev→new -->
                                                        <td style="text-align:center; font-size:0.78rem; color:var(--text-secondary);">
                                                            <?php if ($mvPrev !== null && $mvNew !== null): ?>
                                                                <?php echo (int) $mvPrev; ?> → <strong
                                                                    style="color:var(--text-primary);"><?php echo (int) $mvNew; ?></strong>
                                                            <?php else: ?>&mdash;<?php endif; ?>
                                                        </td>
                                                        <!-- Col 6+7: Qty change spanning 2 cols -->
                                                        <td colspan="2"
                                                            style="text-align:center; font-weight:700; font-size:0.88rem; color:<?php echo $isNegative ? '#e74c3c' : '#27ae60'; ?>;">
                                                            <?php echo $displayQty; ?>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <tr class="child-movement-row child-of-<?php echo $vId; ?>">
                                                    <td class="no-print"></td>
                                                    <td colspan="6"
                                                        style="padding-left:30px !important; font-size:0.8rem; color:var(--text-muted); font-style:italic;">
                                                        <i class="fas fa-level-up-alt fa-rotate-90"
                                                            style="font-size:0.65rem; color:#e74c3c;"></i>&nbsp; No stock movement records found
                                                        for this variant in the selected period.
                                                    </td>
                                                </tr>
                                            <?php endif; ?>
                                            <?php
                                            break;

                                    }
                                endforeach;
                                ?>
                            </tbody>
                        </table>
                    </div>
                <?php endforeach; ?>



                <?php if (isset($totalPages) && $totalPages > 1 && !$render_full_table): ?>
                    <div class="pagination no-print">
                        <?php if ($p > 1): ?>
                            <?php
                            $prevParams = $_GET;
                            $prevParams['p'] = $p - 1;
                            ?>
                            <a href="?<?php echo http_build_query($prevParams); ?>" class="page-link">
                                <i class="fas fa-chevron-left"></i>
                            </a>
                        <?php endif; ?>

                        <div class="page-info">
                            Page <?php echo $p; ?> of <?php echo $totalPages; ?>
                        </div>

                        <?php if ($p < $totalPages): ?>
                            <?php
                            $nextParams = $_GET;
                            $nextParams['p'] = $p + 1;
                            ?>
                            <a href="?<?php echo http_build_query($nextParams); ?>" class="page-link">
                                <i class="fas fa-chevron-right"></i>
                            </a>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <?php
            else: ?>
                <div class="empty-state">
                    <i class="fas fa-chart-line"></i>
                    <h3>No Data Found</h3>
                    <p>No data available for the selected filters and date range.</p>
                </div>
                <?php
            endif; ?>
        </div>
    </div>

    <!-- External JavaScript -->
    <!-- Receipt Viewer Modal -->
    <div id="receiptModal" class="modal"
        style="display:none; position:fixed; z-index:3000; left:0; top:0; width:100%; height:100%; overflow:auto; background:rgba(0,0,0,0.75);">

        <div style="
        position:relative;
        width:90%;
        max-width:900px;
        margin:40px auto;
        background:#fff;
        border-radius:10px;
        overflow:hidden;
        box-shadow:0 10px 40px rgba(0,0,0,0.5);
    ">

            <!-- Header -->
            <div style="
            display:flex;
            justify-content:space-between;
            align-items:center;
            padding:12px 18px;
            background:#111;
            color:#fff;
        ">
                <strong style="font-size:16px;">
                    Receipt
                </strong>

                <button type="button" onclick="closeReceipt()" style="
                    width:32px;
                    height:32px;
                    border:none;
                    border-radius:50%;
                    background:#c00;
                    color:#fff;
                    font-size:22px;
                    line-height:28px;
                    cursor:pointer;
                ">
                    &times;
                </button>
            </div>

            <!-- Receipt Image -->
            <div style="
            padding:20px;
            text-align:center;
            background:#222;
            max-height:75vh;
            overflow:auto;
        ">
                <img id="receiptImage" src="" alt="Receipt" style="
                    max-width:100%;
                    max-height:70vh;
                    object-fit:contain;
                    border-radius:5px;
                ">
            </div>

            <!-- Footer -->
            <div style="
            padding:12px 18px;
            text-align:right;
            background:#fff;
            border-top:1px solid #ddd;
        ">


            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
    <script src="functionality.js?v=<?php echo time(); ?>"></script>
    <script>
        // Initialize flatpickr on date inputs
        document.addEventListener('DOMContentLoaded', function () {
            if (window.flatpickr) {
                // Standard report date inputs (.rpt-date) — no auto-submit, uses Apply Filter button
                flatpickr('.rpt-date[name="date_from"]', {
                    dateFormat: 'Y-m-d',
                    altInput: true,
                    altFormat: 'd/m/Y',
                    altInputClass: 'flatpickr-alt',
                    allowInput: true,
                    clickOpens: true
                });

                flatpickr('.rpt-date[name="date_to"]', {
                    dateFormat: 'Y-m-d',
                    altInput: true,
                    altFormat: 'd/m/Y',
                    altInputClass: 'flatpickr-alt',
                    allowInput: true,
                    clickOpens: true,
                    maxDate: 'today'
                });

                // Activity/Audit log date pickers — auto-submits on change
                flatpickr('.date-picker:not(.rpt-date)[name="date_from"]', {
                    dateFormat: 'Y-m-d',
                    altInput: true,
                    altFormat: 'd/m/Y',
                    altInputClass: 'flatpickr-alt',
                    allowInput: true,
                    clickOpens: true,
                    onChange: function (selectedDates, dateStr, instance) {
                        const f = instance.input.closest('form');
                        if (f && f.id !== 'customerFilterForm') setTimeout(() => f.submit(), 60);
                    }
                });

                flatpickr('.date-picker:not(.rpt-date)[name="date_to"]', {
                    dateFormat: 'Y-m-d',
                    altInput: true,
                    altFormat: 'd/m/Y',
                    altInputClass: 'flatpickr-alt',
                    allowInput: true,
                    clickOpens: true,
                    maxDate: 'today',
                    onChange: function (selectedDates, dateStr, instance) {
                        const f = instance.input.closest('form');
                        if (f && f.id !== 'customerFilterForm') setTimeout(() => f.submit(), 60);
                    }
                });

                // General fallback for any other .date-picker (non date_from/date_to)
                flatpickr('.date-picker:not([name="date_from"]):not([name="date_to"])', {
                    dateFormat: 'Y-m-d',
                    altInput: true,
                    altFormat: 'd/m/Y',
                    altInputClass: 'flatpickr-alt',
                    allowInput: true,
                    clickOpens: true,
                    maxDate: 'today'
                });
            }

            // Live Client-Side Search (Filters table rows instantly as user types, without reloading/refreshing page)
            const searchInputs = document.querySelectorAll('input[name="search"]');
            searchInputs.forEach(input => {
                input.addEventListener('input', function () {
                    const query = this.value.toLowerCase().trim();
                    const table = document.getElementById('reportTable');
                    if (!table) return;

                    // Support for hierarchical parent-child rows (Inventory Health)
                    const parentRows = table.querySelectorAll('tbody tr.parent-entry-row');
                    if (parentRows.length > 0) {
                        parentRows.forEach(pRow => {
                            const vId = pRow.id.replace('parent-row-', '');
                            const childRows = table.querySelectorAll('.child-of-' + vId);
                            const parentText = pRow.textContent.toLowerCase();
                            let childMatch = false;
                            childRows.forEach(cRow => {
                                if (cRow.textContent.toLowerCase().includes(query)) childMatch = true;
                            });

                            if (query === '' || parentText.includes(query) || childMatch) {
                                pRow.style.display = '';
                                childRows.forEach(cRow => {
                                    cRow.style.display = '';
                                });
                            } else {
                                pRow.style.display = 'none';
                                childRows.forEach(cRow => {
                                    cRow.style.display = 'none';
                                });
                            }
                        });
                        return;
                    }

                    const rows = table.querySelectorAll('tbody tr');
                    rows.forEach(row => {
                        const text = row.textContent.toLowerCase();
                        row.style.display = text.includes(query) ? '' : 'none';
                    });
                });
            });
        });

        // Hierarchical movemen        t row toggles for Inventory Health
        function toggleParentChildRows(variantId, btn) {
            const childRows = document.querySelectorAll('.child-of-' + variantId);
            if (!childRows.length) return;
            const isHidden = childRows[0].style.display === 'none';
            childRows.forEach(row => {
                row.style.display = isHidden ? 'table-row' : 'none';
            });
            if (btn) {
                const icon = btn.querySelector('i');
                if (icon) {
                    if (isHidden) {
                        icon.className = 'fas fa-chevron-down';
                        btn.classList.remove('collapsed');
                    } else {
                        icon.className = 'fas fa-chevron-right';
                        btn.classList.add('collapsed');
                    }
                }
            }
        }

        function expandAllMovements() {
            document.querySelectorAll('.child-movement-row').forEach(row => {
                row.style.display = 'table-row';
            });
            document.querySelectorAll('.parent-toggle-btn').forEach(btn => {
                const icon = btn.querySelector('i');
                if (icon) icon.className = 'fas fa-chevron-down';
                btn.classList.remove('collapsed');
            });
        }

        function collapseAllMovements() {
            document.querySelectorAll('.child-movement-row').forEach(row => {
                row.style.display = 'none';
            });
            document.querySelectorAll('.parent-toggle-btn').forEach(btn => {
                const icon = btn.querySelector('i');
                if (icon) icon.className = 'fas fa-chevron-right';
                btn.classList.add('collapsed');
            });
        }
        function viewReceipt(imageUrl) {
            const modal = document.getElementById('receiptModal');
            const image = document.getElementById('receiptImage');

            if (!modal || !image) return;

            image.src = imageUrl;
            modal.style.display = 'block';
        }
        document.addEventListener('click', function (event) {
            const button = event.target.closest('.view-receipt-btn');
            if (!button) return;
            event.preventDefault();
            event.stopPropagation();
            const imageUrl = button.getAttribute('data-receipt-url');
            if (imageUrl) {
                viewReceipt(imageUrl);
            }
        });
        function closeReceipt() {
            const modal = document.getElementById('receiptModal');
            const image = document.getElementById('receiptImage');

            if (modal) {
                modal.style.display = 'none';
            }

            if (image) {
                image.src = '';
            }
        }
        function toggleDropdown(button) {
            const parent = button.closest('.nav-item-dropdown');
            const isOpen = parent.classList.contains('open');
            // Close all other dropdowns
            document.querySelectorAll('.nav-item-dropdown').forEach(item => {
                if (item !== parent) item.classList.remove('open');
            });
            // Toggle current
            parent.classList.toggle('open');
        }
        // Close dropdowns when clicking outside
        document.addEventListener('click', function (event) {
            if (!event.target.closest('.nav-item-dropdown')) {
                document.querySelectorAll('.nav-item-dropdown').forEach(item => {
                    item.classList.remove('open');
                });
            }
        });

        function viewAuditDetails(auditId, date, type) {
            const container = document.getElementById('auditDetailsContent');
            container.innerHTML = '<tr><td colspan="9" style="text-align:center; padding: 20px;">Loading...</td></tr>';
            document.getElementById('auditDetailTitle').textContent = 'Audit Details - ' + date;
            document.getElementById('auditModal').style.display = 'block';

            fetch('reports.php?get_audit_details=' + auditId)
                .then(response => response.json())
                .then(res => {
                    const items = res.items || (Array.isArray(res) ? res : []);
                    if (!Array.isArray(items) || items.length === 0) {
                        container.innerHTML = '<tr><td colspan="9" style="text-align:center; padding: 20px;">No audit details found.</td></tr>';
                        return;
                    }

                    if (res.audit_date) {
                        document.getElementById('auditDetailTitle').textContent = 'Audit Details - ' + res.audit_date;
                    }

                    let html = '';
                    items.forEach(item => {
                        const sodVal = (item.SOD_Counted_Qty !== null && item.SOD_Counted_Qty !== undefined) ? item.SOD_Counted_Qty : (item.Counted_Qty ?? '—');
                        const eodVal = (item.EOD_Counted_Qty !== null && item.EOD_Counted_Qty !== undefined) ? item.EOD_Counted_Qty : '—';

                        let variance = 0;
                        if (item.EOD_Variance !== null && item.EOD_Variance !== undefined) {
                            variance = item.EOD_Variance;
                        } else if (item.SOD_Variance !== null && item.SOD_Variance !== undefined) {
                            variance = item.SOD_Variance;
                        } else if (item.Variance !== undefined) {
                            variance = item.Variance;
                        }

                        let reason = item.EOD_Reason || item.SOD_Reason || item.Reason || '-';
                        if (item.SOD_Reason && item.EOD_Reason && item.SOD_Reason !== item.EOD_Reason) {
                            reason = `SOD: ${item.SOD_Reason} | EOD: ${item.EOD_Reason}`;
                        }

                        const varClass = variance == 0 ? 'variance-zero' : (variance > 0 ? 'variance-pos' : 'variance-neg');

                        html += `
                        <tr>
                            <td style="padding:10px; border-bottom:1px solid #333;">
                                <strong>${item.Brand || 'N/A'} ${item.Product_Name || 'N/A'}</strong>
                            </td>
                            <td style="padding:10px; border-bottom:1px solid #333;">${item.SKU || '-'}</td>
                            <td style="padding:10px; border-bottom:1px solid #333;">${item.Size || '-'}</td>
                            <td style="padding:10px; border-bottom:1px solid #333;">${item.Color_Name || '-'}</td>
                            <td style="padding:10px; border-bottom:1px solid #333; text-align:center;">${item.Expected_Qty ?? '-'}</td>
                            <td style="padding:10px; border-bottom:1px solid #333; text-align:center; font-weight:600; background: rgba(59, 130, 246, 0.08);">${sodVal}</td>
                            <td style="padding:10px; border-bottom:1px solid #333; text-align:center; font-weight:600; background: rgba(16, 185, 129, 0.08);">${eodVal}</td>
                            <td style="padding:10px; border-bottom:1px solid #333; text-align:center;">
                                <span class="variance-badge ${varClass}">${variance > 0 ? '+' : ''}${variance}</span>
                            </td>
                            <td style="padding:10px; border-bottom:1px solid #333;">${reason}</td>
                        </tr>
                    `;
                    });
                    container.innerHTML = html;
                })
                .catch(err => {
                    container.innerHTML = '<tr><td colspan="9" style="text-align:center; color:red; padding: 20px;">Error loading details.</td></tr>';
                });
        }

        function closeAuditModal() {
            document.getElementById('auditModal').style.display = 'none';
        }

        function toggleAuditDetails(btn) {
            const tr = btn.closest('tr');
            if (!tr) return;
            const next = tr.nextElementSibling;
            if (!next || !next.classList.contains('audit-details-row')) return;
            if (next.style.display === 'none' || next.style.display === '') {
                next.style.display = 'table-row';
                btn.classList.add('active');
            } else {
                next.style.display = 'none';
                btn.classList.remove('active');
            }
        }

        function viewSaleDetails(saleId) {
            const container = document.getElementById('saleDetailsContent');
            container.innerHTML = '<p style="text-align:center;">Loading details...</p>';
            document.getElementById('saleDetailsModal').style.display = 'block';

            fetch('reports.php?get_sale_details=' + saleId)
                .then(response => response.json())
                .then(sale => {
                    if (sale.error) {
                        container.innerHTML = `<p style="color:red;">Error: ${sale.error}</p>`;
                        return;
                    }
                    let itemsHtml = '';
                    sale.items.forEach(item => {
                        itemsHtml += `
                        <tr>
                            <td>${item.SKU}</td>
                            <td>${item.Brand} ${item.Product_Name}</td>
                            <td>${item.Size}${item.Size_Unit} / ${item.Color_Name}</td>
                            <td>${item.Quantity}</td>
                            <td>₱${parseFloat(item.Price).toLocaleString()}</td>
                            <td><strong>₱${parseFloat(item.Subtotal).toLocaleString()}</strong></td>
                        </tr>`;
                    });

                    container.innerHTML = `
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 20px;">
                        <div>
                            <p><strong>Transaction:</strong> ${sale.Transaction_Number}</p>
                            <p><strong>Date:</strong> ${sale.Sale_Date}</p>
                            <p><strong>Cashier:</strong> ${sale.Cashier_Name}</p>
                        </div>
                        <div>
                            <p><strong>Customer:</strong> ${sale.FB_Name || 'Walk-in'}</p>
                            <p><strong>Payment:</strong> ${sale.Payment_Method}</p>
                            <p><strong>Status:</strong> <span class="status-badge status-${sale.Status.toLowerCase()}">${sale.Status}</span></p>
                        </div>
                    </div>
                    <table class="report-table">
                        <thead><tr><th>SKU</th><th>Product</th><th>Variant</th><th>Qty</th><th>Price</th><th>Total</th></tr></thead>
                        <tbody>${itemsHtml}</tbody>
                    </table>
                    <div style="text-align: right; margin-top: 20px; font-size: 1.1rem;">
                        <p>Subtotal: ₱${parseFloat(sale.Subtotal).toLocaleString()}</p>
                        <p>Discount: -₱${parseFloat(sale.Discount_Amount).toLocaleString()}</p>
                        <p><strong>Total: ₱${parseFloat(sale.Total).toLocaleString()}</strong></p>
                    </div>
                `;
                });
        }

        function closeSaleModal() {
            document.getElementById('saleDetailsModal').style.display = 'none';
        }

        function viewActivityLogRow(data) {
            const container = document.getElementById('activityLogContent');
            if (!container) return;

            const type = (data.Activity_Type || '').toUpperCase();
            const isSale = type === 'SALE';

            const dateLabel = isSale ? 'Sale Date' : 'Refund Date';
            const notesLabel = isSale ? 'Notes' : 'Returned Reason';

            const details = [
                [dateLabel, data.Entry_Date ? new Date(data.Entry_Date).toLocaleString() : '—'],
                ['Activity Type', data.Activity_Type || '—'],
                ['Reference Number', data.Reference_Number || '—'],
            ];

            // "Related Order" is only meaningful for returns/exchanges tied to another sale
            if (!isSale) {
                details.push(['Related Order', data.Related_Sale_Number || '—']);
            }

            details.push(
                ['Brand', data.Brand || '—'],
                ['Product', data.Product_Name || '—'],
                ['SKU', data.SKU || '—'],
                ['Variant', data.Variant || '—'],
                ['Qty Changed', data.Qty_Changed || '—']
            );

            if (isSale) {
                details.push(['Selling Price', data.Selling_Price != null ? '₱' + parseFloat(data.Selling_Price).toLocaleString(undefined, { minimumFractionDigits: 2 }) : '—']);
                details.push(['Cost Price', data.Cost_Price != null ? '₱' + parseFloat(data.Cost_Price).toLocaleString(undefined, { minimumFractionDigits: 2 }) : '—']);
                details.push(['Profit', data.Profit != null ? '₱' + parseFloat(data.Profit).toLocaleString(undefined, { minimumFractionDigits: 2 }) : '—']);
            } else {
                details.push(['Previous Stock', data.Previous_Stock || '—']);
                details.push(['New Stock', data.New_Stock || '—']);
            }

            details.push(['Processed By', data.Processed_By || '—']);
            details.push(['Source', data.Source || '—']);
            details.push([notesLabel, data.Notes || '—']);

            let html = '<table class="report-table" style="width:100%; margin-bottom: 16px;"><tbody>';
            details.forEach(([label, value]) => {
                html += `<tr><td style="padding:10px; width: 36%; font-weight:700; color:var(--text-secondary);">${label}</td><td style="padding:10px;">${value}</td></tr>`;
            });
            html += '</tbody></table>';
            container.innerHTML = html;
            document.getElementById('activityLogModal').style.display = 'block';
        }

        function closeActivityLogModal() {
            document.getElementById('activityLogModal').style.display = 'none';
        }



        // Variants Logic
        function viewVariants(productId) {
            const container = document.getElementById('variantContent');
            container.innerHTML = '<p>Loading...</p>';
            document.getElementById('variantModal').style.display = 'block';
            fetch('reports.php?get_variants=' + productId)
                .then(r => r.json())
                .then(data => {
                    let html = '<table class="report-table"><thead><tr><th>Barcode</th><th>SKU</th><th>Variant</th><th>Stock</th></tr></thead><tbody>';
                    data.forEach(v => {
                        html += `<tr>
                            <td style="font-family: monospace; font-weight: bold;">${v.Barcode || '-'}</td>
                            <td>${v.SKU}</td>
                            <td>${v.Size}${v.Size_Unit} / ${v.Color_Name}</td>
                            <td>${v.Stock}</td>
                        </tr>`;
                    });
                    html += '</tbody></table>';
                    container.innerHTML = html;
                });
        }

        function closeVariantModal() {
            document.getElementById('variantModal').style.display = 'none';
        }

        // Close modals on outside click
        window.addEventListener('click', function (event) {
            const receiptModal = document.getElementById('receiptModal');

            if (event.target === receiptModal) {
                closeReceipt();
            }
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                closeReceipt();
            }
        });
        window.onclick = function (event) {
            const auditModal = document.getElementById('auditModal');
            const saleModal = document.getElementById('saleDetailsModal');
            const variantModal = document.getElementById('variantModal');
            const histCustModal = document.getElementById('customerHistoryModal');
            const reviewsModal = document.getElementById('customerReviewsModal');
            const activityModal = document.getElementById('activityLogModal');
            const invMoveModal = document.getElementById('inventoryMovementModal');

            if (event.target == auditModal) auditModal.style.display = 'none';
            if (event.target == saleModal) saleModal.style.display = 'none';
            if (event.target == variantModal) variantModal.style.display = 'none';
            if (event.target == histCustModal) histCustModal.style.display = 'none';
            if (event.target == reviewsModal) reviewsModal.style.display = 'none';
            if (event.target == activityModal) activityModal.style.display = 'none';
            if (event.target == invMoveModal) invMoveModal.style.display = 'none';
        };

        function closeCustomerHistoryModal() { document.getElementById('customerHistoryModal').style.display = 'none'; }

        function closeCustomerReviewsModal() { document.getElementById('customerReviewsModal').style.display = 'none'; }

        function closeInventoryMovementModal() {
            const modal = document.getElementById('inventoryMovementModal');
            if (modal) modal.style.display = 'none';
        }

        function viewProductMovements(data) {
            const modal = document.getElementById('inventoryMovementModal');
            if (!modal) return;

            document.getElementById('invMoveModalTitle').textContent = (data.brand ? data.brand + ' - ' : '') + (data.product_name || 'Product Details');
            document.getElementById('invMoveModalSubtitle').textContent = 'SKU: ' + (data.sku || 'N/A') + ' | Size: ' + (data.size || 'N/A') + ' | Color: ' + (data.color || 'N/A') + ' | Category: ' + (data.category || 'N/A');

            const movements = data.movements || [];
            let movementsHtml = '';

            if (movements.length > 0) {
                movements.forEach((mv, idx) => {
                    const mvType = (mv.Activity_Type || '').toUpperCase().trim();
                    const mvDate = mv.Entry_Date ? new Date(mv.Entry_Date).toLocaleString() : '—';
                    const mvRef = mv.Reference_Number || '—';
                    const mvPrev = mv.Previous_Stock;
                    const mvNew = mv.New_Stock;
                    const mvQty = parseInt(mv.Quantity || 0);
                    const mvBy = mv.Processed_By || 'System';
                    const mvNotes = mv.Notes ? mv.Notes : '—';

                    let badgeColor = '#95a5a6';
                    let isNegative = false;
                    let displayQty = '+' + Math.abs(mvQty);

                    if (mvPrev !== null && mvNew !== null && mvPrev !== undefined && mvNew !== undefined) {
                        const diff = parseInt(mvNew) - parseInt(mvPrev);
                        if (diff < 0) isNegative = true;
                        displayQty = (diff >= 0 ? '+' : '−') + Math.abs(diff);
                    } else {
                        if (['SALE', 'RTV', 'RETURN_SUPPLIER'].includes(mvType)) {
                            isNegative = true;
                            displayQty = '−' + Math.abs(mvQty);
                        }
                    }

                    switch (mvType) {
                        case 'SALE': badgeColor = '#e74c3c'; break;
                        case 'PURCHASE ORDER':
                        case 'ADD PRODUCT':
                        case 'STOCK ADDITION': badgeColor = '#27ae60'; break;
                        case 'RETURN': badgeColor = '#3498db'; break;
                        case 'EXCHANGE': badgeColor = '#9b59b6'; break;
                        case 'ADJUSTMENT': badgeColor = '#f39c12'; break;
                        case 'VOID':
                        case 'RTV': badgeColor = '#e67e22'; break;
                    }

                    const qtyColor = isNegative ? '#e74c3c' : '#27ae60';
                    const transitionText = (mvPrev !== null && mvNew !== null && mvPrev !== undefined && mvNew !== undefined)
                        ? `${mvPrev} &rarr; <strong>${mvNew}</strong>`
                        : '—';

                    movementsHtml += `
                        <tr>
                            <td style="font-size:0.8rem; white-space:nowrap; padding:8px 10px;">${mvDate}</td>
                            <td style="padding:8px 10px;">
                                <span style="display:inline-block; padding:2px 8px; border-radius:10px; font-size:0.72rem; font-weight:700; color:#fff; background:${badgeColor};">${mvType || '—'}</span>
                            </td>
                            <td style="padding:8px 10px;"><code style="font-size:0.78rem;">${mvRef}</code></td>
                            <td style="text-align:center; font-weight:700; color:${qtyColor}; font-size:0.9rem; padding:8px 10px;">${displayQty}</td>
                            <td style="text-align:center; font-size:0.82rem; padding:8px 10px;">${transitionText}</td>
                            <td style="font-size:0.82rem; padding:8px 10px;">${mvBy}</td>
                            <td style="font-size:0.8rem; color:var(--text-secondary); max-width:200px; word-break:break-word; padding:8px 10px;">${mvNotes}</td>
                        </tr>
                    `;
                });
            } else {
                movementsHtml = '<tr><td colspan="7" style="text-align:center; padding:20px; color:var(--text-muted); font-style:italic;">No stock movement records found for this product variant.</td></tr>';
            }

            const html = `
                <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(130px, 1fr)); gap:10px; margin-bottom:18px;">
                    <div style="background:var(--bg-primary); padding:10px 12px; border-radius:8px; border:1px solid var(--border-color); text-align:center;">
                        <div style="font-size:0.72rem; color:var(--text-secondary); font-weight:700; text-transform:uppercase;">Current Stock</div>
                        <div style="font-size:1.15rem; font-weight:800; color:#3498db; margin-top:2px;">${(data.current_stock || 0).toLocaleString()}</div>
                    </div>
                    <div style="background:var(--bg-primary); padding:10px 12px; border-radius:8px; border:1px solid var(--border-color); text-align:center;">
                        <div style="font-size:0.72rem; color:var(--text-secondary); font-weight:700; text-transform:uppercase;">Units Sold</div>
                        <div style="font-size:1.15rem; font-weight:800; color:var(--text-primary); margin-top:2px;">${(data.units_sold || 0).toLocaleString()}</div>
                    </div>
                    <div style="background:var(--bg-primary); padding:10px 12px; border-radius:8px; border:1px solid var(--border-color); text-align:center;">
                        <div style="font-size:0.72rem; color:var(--text-secondary); font-weight:700; text-transform:uppercase;">Total In (+)</div>
                        <div style="font-size:1.15rem; font-weight:800; color:#27ae60; margin-top:2px;">+${(data.total_inflow || 0).toLocaleString()}</div>
                    </div>
                    <div style="background:var(--bg-primary); padding:10px 12px; border-radius:8px; border:1px solid var(--border-color); text-align:center;">
                        <div style="font-size:0.72rem; color:var(--text-secondary); font-weight:700; text-transform:uppercase;">Total Out (−)</div>
                        <div style="font-size:1.15rem; font-weight:800; color:#e74c3c; margin-top:2px;">−${(data.total_outflow || 0).toLocaleString()}</div>
                    </div>
                    <div style="background:var(--bg-primary); padding:10px 12px; border-radius:8px; border:1px solid var(--border-color); text-align:center;">
                        <div style="font-size:0.72rem; color:var(--text-secondary); font-weight:700; text-transform:uppercase;">Health Status</div>
                        <div style="font-size:0.85rem; font-weight:700; color:var(--text-primary); margin-top:4px;">${data.health_status || 'Healthy'}</div>
                    </div>
                </div>

                <h4 style="margin:0 0 10px 0; font-size:0.9rem; font-weight:700; color:var(--text-primary); display:flex; align-items:center; gap:6px;">
                    <i class="fas fa-history" style="color:var(--accent-primary);"></i> Stock Movement History (${movements.length})
                </h4>

                <div style="overflow-x:auto;">
                    <table class="report-table" style="width:100%; border-collapse:collapse;">
                        <thead>
                            <tr>
                                <th style="padding:8px 10px; font-size:0.72rem;">Date &amp; Time</th>
                                <th style="padding:8px 10px; font-size:0.72rem;">Activity Type</th>
                                <th style="padding:8px 10px; font-size:0.72rem;">Reference #</th>
                                <th style="padding:8px 10px; font-size:0.72rem; text-align:center;">Change</th>
                                <th style="padding:8px 10px; font-size:0.72rem; text-align:center;">Stock Level</th>
                                <th style="padding:8px 10px; font-size:0.72rem;">Processed By</th>
                                <th style="padding:8px 10px; font-size:0.72rem;">Notes / Reason</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${movementsHtml}
                        </tbody>
                    </table>
                </div>
            `;

            document.getElementById('invMoveModalBody').innerHTML = html;
            modal.style.display = 'block';
        }

        function viewCustomerOrderHistory(custId, name) {
            const modal = document.getElementById('customerHistoryModal');
            const title = document.getElementById('custHistoryTitle');
            const container = document.getElementById('custHistoryContent');
            if (!modal || !container) {
                console.error('Order History modal elements missing', { modal: !!modal, container: !!container });
                return;
            }
            if (title) title.textContent = name + "'s Order History";
            container.innerHTML = '<p style="text-align:center;">Loading...</p>';
            modal.style.display = 'block';

            const customerOrdersUrl = window.location.pathname + '?get_customer_orders=' + encodeURIComponent(custId);

            fetch(customerOrdersUrl, {
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json'
                }
            })
                .then(r => {
                    if (!r.ok) {
                        return r.text().then(text => {
                            throw new Error(`HTTP ${r.status}: ${text.substring(0, 200)}`);
                        });
                    }
                    const contentType = r.headers.get('Content-Type') || '';
                    if (!contentType.toLowerCase().includes('application/json')) {
                        return r.text().then(text => {
                            throw new Error(`Expected JSON, got HTML/text response: ${text.substring(0, 200)}`);
                        });
                    }
                    return r.json();
                })
                .then(data => {
                    if (!Array.isArray(data)) {
                        throw new Error('Unexpected response format');
                    }
                    if (data.length === 0) {
                        container.innerHTML = '<p style="text-align:center; padding: 20px;">No orders found for this customer.</p>';
                        return;
                    }
                    let html = '<table class="report-table"><thead><tr><th>Date</th><th>TXN #</th><th>Payment</th><th>Status</th><th>Total</th></tr></thead><tbody>';
                    data.forEach(o => {
                        html += `<tr>
                            <td>${o.Sale_Date || 'N/A'}</td>
                            <td><strong>${o.Transaction_Number || o.Activity_Number || 'N/A'}</strong></td>
                            <td>${o.Payment_Method || 'N/A'}</td>
                            <td><span class="status-badge status-${(o.Status || 'unknown').toLowerCase()}">${o.Status || 'Unknown'}</span></td>
                            <td>₱${o.Total !== undefined ? parseFloat(o.Total).toLocaleString() : '0.00'}</td>
                        </tr>`;
                    });
                    html += '</tbody></table>';
                    container.innerHTML = html;
                })
                .catch(err => {
                    console.error('Order history load error:', err);
                    container.innerHTML = `<p style="text-align:center; color:red; padding: 20px;">Error loading order history: ${err.message}</p>`;
                });
        }

        function viewCustomerReviews(custId, name) {
            const modal = document.getElementById('customerReviewsModal');
            const title = document.getElementById('custReviewsTitle');
            const container = document.getElementById('custReviewsContent');
            if (!modal || !container) {
                console.error('Customer Reviews modal elements missing', { modal: !!modal, container: !!container });
                return;
            }
            if (title) title.textContent = name + "'s Customer Reviews";
            container.innerHTML = '<p style="text-align:center;">Loading...</p>';
            modal.style.display = 'block';
            const customerReviewsUrl = window.location.pathname + '?get_customer_reviews=' + encodeURIComponent(custId);
            fetch(customerReviewsUrl, {
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json'
                }
            })
                .then(r => {
                    if (!r.ok) {
                        return r.text().then(text => {
                            throw new Error(`HTTP ${r.status}: ${text.substring(0, 200)}`);
                        });
                    }
                    const contentType = r.headers.get('Content-Type') || '';
                    if (!contentType.toLowerCase().includes('application/json')) {
                        return r.text().then(text => {
                            throw new Error(`Expected JSON, got HTML/text response: ${text.substring(0, 200)}`);
                        });
                    }
                    return r.json();
                })
                .then(data => {
                    if (data.length === 0) {
                        container.innerHTML = '<p style="text-align:center; padding: 20px;">No reviews found for this customer.</p>';
                        return;
                    }
                    let html = '<table class="report-table"><thead><tr><th>Date</th><th>Product</th><th>Rating</th><th>Comment</th></tr></thead><tbody>';
                    data.forEach(r => {
                        const stars = '★'.repeat(Math.max(0, Math.min(5, parseInt(r.Rating || 0)))) + '☆'.repeat(Math.max(0, 5 - Math.max(0, Math.min(5, parseInt(r.Rating || 0)))));
                        html += `<tr>
                    <td>${r.Created_At}</td>
                            <td>${r.Brand ? r.Brand + ' - ' : ''}${r.Product_Name || 'N/A'}</td>
                            <td>${stars}</td>
                            <td>${r.Comment ? r.Comment : 'No comment'}</td>
                        </tr>`;
                    });
                    html += '</tbody></table>';
                    container.innerHTML = html;
                })
                .catch(err => {
                    container.innerHTML = '<p style="text-align:center; color:red; padding: 20px;">Error loading custom            er reviews.</p>';
                });
        }

        window.viewCustomerOrderHistory = viewCustomerOrderHistory;
        window.viewCustomerReviews = viewCustomerReviews;
    </script>

    <!-- Audit Details Modal -->
    <div id="auditModal" class="modal"
        style="display:none; position: fixed; z-index: 2000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.4);">
        <div class="rpt-modal-content w-60" style="max-width: 950px; width: 92%;">
            <div class="rpt-modal-header">
                <h2 id="auditDetailTitle">Audit Details</h2>
                <span onclick="closeAuditModal()" class="rpt-modal-close">&times;</span>
            </div>
            <div class="rpt-modal-body" style="padding: 20px;">
                <table class="report-table" style="width:100%; border-collapse: collapse;">
                    <thead>
                        <tr>
                            <th style="padding:10px; text-align:left;">PRODUCT</th>
                            <th style="padding:10px; text-align:left;">SKU</th>
                            <th style="padding:10px; text-align:left;">SIZE</th>
                            <th style="padding:10px; text-align:left;">COLOR</th>
                            <th style="padding:10px; text-align:center;">EXPECTED</th>
                            <th style="padding:10px; text-align:center; background: rgba(59, 130, 246, 0.15);">SOD
                                COUNT
                            </th>
                            <th style="padding:10px; text-align:center; background: rgba(16, 185, 129, 0.15);">EOD
                                COUNT
                            </th>
                            <th style="padding:10px; text-align:center;">VARIANCE</th>
                            <th style="padding:10px; text-align:left;">REASON</th>
                        </tr>
                    </thead>
                    <tbody id="auditDetailsContent">
                        <tr>
                            <td colspan="9" style="text-align:center; padding: 20px;">Loading...</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div class="rpt-modal-footer">
                <button onclick="closeAuditModal()" class="btn btn-secondary">Close</button>
            </div>
        </div>
    </div>

    <!-- Sale Details Modal -->
    <div id="saleDetailsModal" class="modal"
        style="display:none; position: fixed; z-index: 2000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.4);">
        <div class="rpt-modal-content w-60">
            <div class="rpt-modal-header">
                <h2>Sale Details</h2>
                <span onclick="closeSaleModal()" class="rpt-modal-close">&times;</span>
            </div>
            <div id="saleDetailsContent">
                <!-- Loaded via AJAX -->
            </div>
            <div class="rpt-modal-footer">
                <button onclick="closeSaleModal()" class="btn btn-secondary">Close</button>
            </div>
        </div>
    </div>

    <!-- Activity Log Row Details Modal -->
    <div id="activityLogModal" class="modal"
        style="display:none; position: fixed; z-index: 2000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.4);">
        <div class="rpt-modal-content w-50">
            <div class="rpt-modal-header">
                <h2>Activity Details</h2>
                <span onclick="closeActivityLogModal()" class="rpt-modal-close">&times;</span>
            </div>
            <div id="activityLogContent">
                <!-- Loaded by JS -->
            </div>
            <div class="rpt-modal-footer">
                <button onclick="closeActivityLogModal()" class="btn btn-secondary">Close</button>
            </div>
        </div>
    </div>

    <!-- Product Variants Modal -->
    <div id="variantModal" class="modal"
        style="display:none; position: fixed; z-index: 2000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.4);">
        <div class="rpt-modal-content w-50">
            <div class="rpt-modal-header">
                <h2 id="variantTitle">Product Variants</h2>
                <span onclick="closeVariantModal()" class="rpt-modal-close">&times;</span>
            </div>
            <div id="variantContent">
                <!-- Loaded via AJAX -->
            </div>
        </div>
    </div>



    <!-- Customer History Modal -->
    <div id="customerHistoryModal" class="modal"
        style="display:none; position: fixed; z-index: 2000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.4);">
        <div class="rpt-modal-content w-70">
            <div class="rpt-modal-header">
                <h2 id="custHistoryTitle">Customer Order History</h2>
                <span onclick="closeCustomerHistoryModal()" class="rpt-modal-close">&times;</span>
            </div>
            <div id="custHistoryContent" class="rpt-modal-body">
                <!-- Loaded via AJAX -->
            </div>
        </div>
    </div>

    <!-- Customer Reviews Modal -->
    <div id="customerReviewsModal" class="modal"
        style="display:none; position: fixed; z-index: 2000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.4);">
        <div class="rpt-modal-content w-70">
            <div class="rpt-modal-header">
                <h2 id="custReviewsTitle">Customer Reviews</h2>
                <span onclick="closeCustomerReviewsModal()" class="rpt-modal-close">&times;</span>
            </div>
            <div id="custReviewsContent" class="rpt-modal-body">
                <!-- Loaded via AJAX -->
            </div>
        </div>
    </div>

    <!-- Inventory Movement Details Modal -->
    <div id="inventoryMovementModal" class="modal"
        style="display:none; position: fixed; z-index: 2000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.5);">
        <div class="rpt-modal-content w-80"
            style="max-width: 980px; width: 92%; margin: 30px auto; border-radius: 12px; background: var(--bg-card); box-shadow: 0 10px 30px rgba(0,0,0,0.5); overflow: hidden;">
            <div class="rpt-modal-header"
                style="padding: 16px 20px; display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid var(--border-color); background: var(--bg-primary);">
                <div>
                    <h2 id="invMoveModalTitle"
                        style="margin:0; font-size:1.15rem; font-weight:700; color:var(--text-primary);">Product
                        Inventory Movements</h2>
                    <p id="invMoveModalSubtitle"
                        style="margin:3px 0 0 0; font-size:0.8rem; color:var(--text-secondary);"></p>
                </div>
                <span onclick="closeInventoryMovementModal()" class="rpt-modal-close"
                    style="font-size:22px; cursor:pointer; color:var(--text-secondary);">&times;</span>
            </div>

            <div id="invMoveModalBody" style="padding: 20px; max-height: 70vh; overflow-y: auto;">
                <!-- Loaded by JS -->
            </div>
        </div>
    </div>

    <script>
        // Print and Export handlers for reports
        document.addEventListener('DOMContentLoaded', function () {
            const printButtons = document.querySelectorAll('.print-btn');
            const exportButtons = document.querySelectorAll('.excel-btn');
            printButtons.forEach(btn => btn.addEventListener('click', handlePrint));
            exportButtons.forEach(btn => btn.addEventListener('click', handleExport));

            function getFilterSummary() {
                const dateFrom = document.querySelector('input[name="date_from"]')?.value || '';
                const dateTo = document.querySelector('input[name="date_to"]')?.value || '';
                const activityFilter = document.querySelector('select[name="activity_filter"]')?.selectedOptions[0]?.text || '';
                const statusFilter = document.querySelector('select[name="status_filter"]')?.selectedOptions[0]?.text || '';
                const brandFilter = document.querySelector('select[name="brand_filter"]')?.selectedOptions[0]?.text || '';
                const parts = [];
                if (dateFrom || dateTo) parts.push('Period: ' + (dateFrom && dateTo ? dateFrom + ' to ' + dateTo : (dateFrom || dateTo)));
                if (activityFilter) parts.push('Activity: ' + activityFilter);
                if (statusFilter) parts.push('Status: ' + statusFilter);
                if (brandFilter) parts.push('Brand: ' + brandFilter);
                return parts.join(' | ') || 'All Records';
            }

            function handlePrint(event) {
                if (event) event.preventDefault();

                // If paginated, reload with full table first
                const currentUrl = new URL(window.location.href);
                if (currentUrl.searchParams.get('render_full_table') !== '1') {
                    currentUrl.searchParams.set('render_full_table', '1');
                    currentUrl.searchParams.set('auto_print', '1');
                    currentUrl.searchParams.delete('p');
                    window.location.href = currentUrl.toString();
                    return;
                }

                window.print();
            }

            if (new URLSearchParams(window.location.search).get('auto_print') === '1') {
                const cleanUrl = new URL(window.location.href);
                cleanUrl.searchParams.delete('auto_print');
                window.history.replaceState({}, '', cleanUrl.toString());
                setTimeout(() => {
                    handlePrint(null);
                }, 300);
            }

            function removeColumn(table, colIndex) {
                const rows = table.querySelectorAll('tr');
                rows.forEach(row => {
                    if (row.children[colIndex]) row.removeChild(row.children[colIndex]);
                });
            }

            function handleExport(event) {
                if (event) event.preventDefault();
                const table = document.getElementById('reportTable');
                if (!table) { alert('No data to export for the selected filters.'); return; }
                const filenameParts = [<?php echo json_encode($reportTitle); ?>,
                    (document.querySelector('input[name="date_from"]')?.value || ''),
                    (document.querySelector('input[name="date_to"]')?.value || ''),
                    'by', <?php echo json_encode($Full_Name); ?>];
                const filename = filenameParts.filter(Boolean).join('_').replace(/\s+/g, '_') + '.csv';

                // Build CSV skipping the 'Actions' column
                const rows = [];
                const headerCells = Array.from(table.querySelectorAll('thead th')).filter(th => !th.classList.contains('no-print'));
                rows.push(headerCells.map(h => '"' + h.innerText.trim().replace(/"/g, '""') + '"').join(','));
                const trs = table.querySelectorAll('tbody tr');
                trs.forEach(tr => {
                    const cells = Array.from(tr.querySelectorAll('td')).filter((td, idx) => {
                        const th = table.querySelectorAll('thead th')[idx];
                        return th && !th.classList.contains('no-print');
                    });
                    rows.push(cells.map(c => '"' + c.innerText.trim().replace(/"/g, '""') + '"').join(','));
                });

                const csv = rows.join('\r\n');
                const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = filename;
                document.body.appendChild(a);
                a.click();
                setTimeout(() => { document.body.removeChild(a); URL.revokeObjectURL(url); }, 1000);
            }
        });
    </script>

    <script>
    </script>