<?php
session_start();
$_SESSION['User_id'] = 1;
$_SESSION['Username'] = 'admin';
$_SESSION['Role'] = 'ADMIN';
$_SESSION['First_Name'] = 'Test';
$_SESSION['Last_Name'] = 'Admin';

require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

$User_id = $_SESSION['User_id'];
$Role = $_SESSION['Role'] ?? 'ADMIN';
$First_Name = $_SESSION['First_Name'] ?? '';

// Define role-based permissions
$allowedReports = [
    'ADMIN' => [
        'sales_summary', 'product_sales', 'top_selling', 
        'purchase_orders', 'x_read', 'z_read', 
        'inventory_analytics', 'stock_aging', 'receiving_history',
        'sales_trends', 'category_sales'
    ],
    'INVENTORY_STAFF' => [
        'purchase_orders', 'inventory_analytics', 'stock_aging', 'receiving_history'
    ],
    'CASHIER' => [
        'x_read'
    ]
];

// Define Report Categories for UI
$reportCategories = [
    'Sales Reports' => [
        'sales_summary' => ['label' => 'Sales Summary', 'icon' => 'fas fa-shopping-cart'],
        'x_read' => ['label' => 'Shift (X-Read)', 'icon' => 'fas fa-cash-register'],
        'z_read' => ['label' => 'End-of-Day (Z-Read)', 'icon' => 'fas fa-lock'],
        'product_sales' => ['label' => 'Product Sales', 'icon' => 'fas fa-box']
    ],
    'Inventory Reports' => [
        'stock_aging' => ['label' => 'Stock Aging', 'icon' => 'fas fa-hourglass-half'],
        'receiving_history' => ['label' => 'Receiving History', 'icon' => 'fas fa-truck-loading'],
        'top_selling' => ['label' => 'Top Selling Items', 'icon' => 'fas fa-fire']
    ],
    'Purchasing' => [
        'purchase_orders' => ['label' => 'Purchase Orders (PO)', 'icon' => 'fas fa-file-invoice']
    ],
    'Analytics' => [
        'inventory_analytics' => ['label' => 'Inventory Analytics', 'icon' => 'fas fa-magnifying-glass-chart'],
        'sales_trends' => ['label' => 'Sales Trends', 'icon' => 'fas fa-chart-line'],
        'category_sales' => ['label' => 'Category Sales', 'icon' => 'fas fa-layer-group']
    ]
];

// Check if user has access to reports
if(!isset($allowedReports[$Role])) {
    header("Location: dashboard.php");
    exit;
}

$report_type = $_GET['report_type'] ?? 'sales_summary';

// Check if user can access requested report type
if(!in_array($report_type, $allowedReports[$Role])) {
    header("Location: reports.php?report_type=" . $allowedReports[$Role][0]);
    exit;
}

// Determine if user can see cost/profit data
$canSeeCosts = in_array($Role, ['ADMIN']);

// Get filter parameters (Default to start of year for Sales Summary initial load)
$is_initial_load = !isset($_GET['date_from']) && !isset($_GET['date_to']);
$date_from = $_GET['date_from'] ?? ($report_type == 'sales_summary' ? date('Y-01-01') : date('Y-m-01'));
$date_to = $_GET['date_to'] ?? date('Y-m-d');
$category_filter = $_GET['category'] ?? '';
$brand_filter = $_GET['brand'] ?? '';

// Initialize variables
$categories = [];
$brands = [];
$reportData = [];
$reportTitle = '';
$reportDescription = '';
$summary = [];
$error_msg = '';

// Handle Z-Read Generation
if(isset($_POST['generate_z_read']) && in_array($Role, ['ADMIN'])) {
    try {
        $z_date = $_POST['z_date'];
        
        // 1. Aggregate daily data
        $stmt = $conn->prepare("
            SELECT 
                COUNT(Sale_ID) as Trans_Count,
                SUM(Total_Amount) as Total_Sales,
                SUM(Total_Amount * 0.12) as Total_VAT,
                SUM(Discount_Amount) as Total_Discounts,
                SUM(Refund_Amount) as Total_Returns,
                SUM(Total_Amount) - SUM(Discount_Amount) as Net_Sales
            FROM sales 
            WHERE DATE(Sale_Date) = ? AND Status = 'COMPLETED'
        ");
        $stmt->execute([$z_date]);
        $z_data = $stmt->fetch(PDO::FETCH_ASSOC);
        
        // 2. Breakdown by payment method
        $stmt = $conn->prepare("SELECT Payment_Method, SUM(Total_Amount) as Total FROM sales WHERE DATE(Sale_Date) = ? AND Status = 'COMPLETED' GROUP BY Payment_Method");
        $stmt->execute([$z_date]);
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
            $User_id, $z_date, 
            $z_data['Total_Sales'] ?: 0, 
            $z_data['Total_VAT'] ?: 0, 
            $z_data['Total_Discounts'] ?: 0, 
            $z_data['Total_Returns'] ?: 0,
            $z_data['Total_Sales'] ?: 0, 
            $z_data['Net_Sales'] ?: 0,
            $cash, $gcash, $card, $items_sold, $z_data['Trans_Count'] ?: 0
        ]);
        
        // 5. Close all shifts for this date
        $stmt = $conn->prepare("UPDATE cash_drawer SET Status = 'CLOSED', Closed_At = NOW() WHERE DATE(Opened_At) = ? AND Status = 'OPEN'");
        $stmt->execute([$z_date]);
        
        $_SESSION['successMsg'] = "Z-Read report for $z_date generated and day closed successfully.";
        header("Location: reports.php?report_type=z_read&date=$z_date");
        exit;
    } catch(PDOException $e) {
        $error_msg = "Error generating Z-Read: " . $e->getMessage();
    }
}

// Only load categories and brands if needed for current report type
if(in_array($report_type, ['product_sales', 'inventory_analytics', 'category_sales'])) {
    $categories = $conn->query("SELECT * FROM category ORDER BY Category_Name")->fetchAll(PDO::FETCH_ASSOC);
    $brands = $conn->query("SELECT DISTINCT Brand FROM products ORDER BY Brand")->fetchAll(PDO::FETCH_ASSOC);
}

try {
    switch($report_type) {

        case 'sales_summary':
            $reportTitle = 'Sales Summary Report';
            $reportDescription = 'Comprehensive overview of sales performance and analytics';

            // Pagination Logic
            $p = isset($_GET['p']) ? (int)$_GET['p'] : 1;
            $limit = 20;
            $offset = ($p - 1) * $limit;

            // 1. Get total records for pagination
            $countSql = "SELECT COUNT(*) FROM sales WHERE Sale_Date BETWEEN :date_from AND :date_to";
            $countStmt = $conn->prepare($countSql);
            $countStmt->execute([':date_from' => $date_from . ' 00:00:00', ':date_to' => $date_to . ' 23:59:59']);
            $totalRecords = $countStmt->fetchColumn();
            $totalPages = ceil($totalRecords / $limit);

            // 2. Main paginated transactions query
            $sql = "
                SELECT 
                    s.Sale_Number,
                    DATE_FORMAT(s.Sale_Date, '%Y-%m-%d %h:%i %p') as Sale_Date,
                    s.Total_Amount,
                    s.Amount_Paid,
                    s.Change_Amount,
                    s.Payment_Method,
                    s.is_Online,
                    s.Status,
                    CONCAT(u.First_Name, ' ', u.Last_Name) as Cashier,
                    c.FB_Name as Customer_Name,
                    (SELECT COUNT(*) FROM sales_item WHERE Sale_ID = s.Sale_ID) as Total_Items
                FROM sales s
                LEFT JOIN users u ON s.User_ID = u.User_ID
                LEFT JOIN customer c ON s.Customer_ID = c.Customer_ID
                WHERE s.Sale_Date BETWEEN :date_from AND :date_to
                ORDER BY s.Sale_Date DESC
                LIMIT :limit OFFSET :offset
            ";

            $stmt = $conn->prepare($sql);
            $stmt->bindValue(':date_from', $date_from . ' 00:00:00');
            $stmt->bindValue(':date_to', $date_to . ' 23:59:59');
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $stmt->execute();
            $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // 3. Advanced Metrics (Gross, Net, Online/Walkin, Returns)
            $metricsSql = "
                SELECT 
                    SUM(Total_Amount + Discount_Amount) as Gross_Sales,
                    SUM(CASE WHEN Status = 'COMPLETED' THEN Total_Amount ELSE 0 END) as Net_Sales,
                    COUNT(CASE WHEN Status = 'REFUNDED' OR Status = 'CANCELLED' THEN 1 END) as Refund_Count,
                    SUM(CASE WHEN Status = 'REFUNDED' OR Status = 'CANCELLED' THEN Total_Amount ELSE 0 END) as Refund_Amount,
                    COUNT(Sale_ID) as Total_Trans,
                    SUM(CASE WHEN is_Online = 1 THEN 1 ELSE 0 END) as Total_Online,
                    SUM(CASE WHEN is_Online = 0 THEN 1 ELSE 0 END) as Total_Walkin
                FROM sales
                WHERE Sale_Date BETWEEN :date_from AND :date_to
            ";
            $metricsStmt = $conn->prepare($metricsSql);
            $metricsStmt->execute([':date_from' => $date_from . ' 00:00:00', ':date_to' => $date_to . ' 23:59:59']);
            $metrics = $metricsStmt->fetch(PDO::FETCH_ASSOC);

            $summary['gross_sales'] = $metrics['Gross_Sales'] ?? 0;
            $summary['net_sales'] = $metrics['Net_Sales'] ?? 0;
            $summary['total_transactions'] = $metrics['Total_Trans'] ?? 0;
            $summary['total_online'] = $metrics['Total_Online'] ?? 0;
            $summary['total_walkin'] = $metrics['Total_Walkin'] ?? 0;
            $summary['refund_count'] = $metrics['Refund_Count'] ?? 0;
            $summary['refund_amount'] = $metrics['Refund_Amount'] ?? 0;

            // 4. Top 5 Selling Products
            $topProductsSql = "
                SELECT p.Product_Name, SUM(si.Quantity) as Sold, SUM(si.Subtotal) as Revenue
                FROM sales s
                JOIN sales_item si ON s.Sale_ID = si.Sale_ID
                JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
                JOIN products p ON pv.Product_ID = p.Product_ID
                WHERE s.Sale_Date BETWEEN :date_from AND :date_to AND s.Status = 'COMPLETED'
                GROUP BY p.Product_ID
                ORDER BY Sold DESC
                LIMIT 5
            ";
            $topProductsStmt = $conn->prepare($topProductsSql);
            $topProductsStmt->execute([':date_from' => $date_from . ' 00:00:00', ':date_to' => $date_to . ' 23:59:59']);
            $summary['top_products'] = $topProductsStmt->fetchAll(PDO::FETCH_ASSOC);

            // 5. Sales by Category
            $categorySalesSql = "
                SELECT cat.Category_Name, SUM(si.Subtotal) as Revenue
                FROM sales s
                JOIN sales_item si ON s.Sale_ID = si.Sale_ID
                JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
                JOIN products p ON pv.Product_ID = p.Product_ID
                JOIN category cat ON p.Category_ID = cat.Category_ID
                WHERE s.Sale_Date BETWEEN :date_from AND :date_to AND s.Status = 'COMPLETED'
                GROUP BY cat.Category_ID
                ORDER BY Revenue DESC
            ";
            $catStmt = $conn->prepare($categorySalesSql);
            $catStmt->execute([':date_from' => $date_from . ' 00:00:00', ':date_to' => $date_to . ' 23:59:59']);
            $summary['category_sales'] = $catStmt->fetchAll(PDO::FETCH_ASSOC);

            // 6. Payment Methods Breakdown
            $paymentSql = "
                SELECT Payment_Method, SUM(Total_Amount) as Total
                FROM sales
                WHERE Sale_Date BETWEEN :date_from AND :date_to AND Status = 'COMPLETED'
                GROUP BY Payment_Method
            ";
            $payStmt = $conn->prepare($paymentSql);
            $payStmt->execute([':date_from' => $date_from . ' 00:00:00', ':date_to' => $date_to . ' 23:59:59']);
            $summary['payments'] = $payStmt->fetchAll(PDO::FETCH_ASSOC);

            // 7. Sales Trend (Daily)
            $trendSql = "
                SELECT DATE(Sale_Date) as Day, SUM(Total_Amount) as Total
                FROM sales
                WHERE Sale_Date BETWEEN :date_from AND :date_to AND Status = 'COMPLETED'
                GROUP BY DATE(Sale_Date)
                ORDER BY Day ASC
            ";
            $trendStmt = $conn->prepare($trendSql);
            $trendStmt->execute([':date_from' => $date_from . ' 00:00:00', ':date_to' => $date_to . ' 23:59:59']);
            $summary['trends'] = $trendStmt->fetchAll(PDO::FETCH_ASSOC);
            break;



        case 'product_sales':
            $reportTitle = 'Product Sales Report';
            $reportDescription = 'Sales performance by product';

            $whereConditions = ["s.Sale_Date BETWEEN :date_from AND :date_to"];
            $params = [
                ':date_from' => $date_from . ' 00:00:00',
                ':date_to' => $date_to . ' 23:59:59'
            ];

            if($category_filter) {
                $whereConditions[] = "p.Category_ID = :category";
                $params[':category'] = $category_filter;
            }

            if($brand_filter) {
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
            $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $summary['total_units'] = array_sum(array_column($reportData, 'Units_Sold'));
            $summary['total_revenue'] = array_sum(array_column($reportData, 'Total_Revenue'));
            $summary['total_profit'] = array_sum(array_column($reportData, 'Total_Profit'));
            $summary['avg_profit_margin'] = $summary['total_revenue'] > 0 ?
                ($summary['total_profit'] / $summary['total_revenue']) * 100 : 0;
            break;



        case 'top_selling':
            $reportTitle = 'Top Selling Products';
            $reportDescription = 'Best performing products by sales volume';

            $sql = "
                SELECT 
                    p.Brand,
                    p.Product_Name,
                    cat.Category_Name,
                    SUM(si.Quantity) as Total_Sold,
                    SUM(si.Subtotal) as Total_Revenue,
                    SUM((si.Price - p.Cost_Price) * si.Quantity) as Total_Profit,
                    COUNT(DISTINCT s.Sale_ID) as Number_of_Sales,
                    ROUND(AVG(si.Quantity), 2) as Avg_Quantity_Per_Sale
                FROM sales s
                INNER JOIN sales_item si ON s.Sale_ID = si.Sale_ID
                INNER JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
                INNER JOIN products p ON pv.Product_ID = p.Product_ID
                INNER JOIN category cat ON p.Category_ID = cat.Category_ID
                WHERE s.Sale_Date BETWEEN :date_from AND :date_to
                AND s.Status = 'COMPLETED'
                GROUP BY p.Product_ID
                ORDER BY Total_Sold DESC
                LIMIT 20
            ";

            $stmt = $conn->prepare($sql);
            $stmt->execute([
                ':date_from' => $date_from . ' 00:00:00',
                ':date_to' => $date_to . ' 23:59:59'
            ]);
            $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $summary['total_products'] = count($reportData);
            $summary['total_sold'] = array_sum(array_column($reportData, 'Total_Sold'));
            $summary['total_revenue'] = array_sum(array_column($reportData, 'Total_Revenue'));
            break;




        case 'purchase_orders':
            $reportTitle = 'Purchase Orders Report';
            $reportDescription = 'Supplier orders and delivery tracking';

            $sql = "
                SELECT 
                    po.PO_Number,
                    s.Supplier_Name,
                    DATE_FORMAT(po.Order_Date, '%Y-%m-%d') as Order_Date,
                    DATE_FORMAT(po.Expected_Date, '%Y-%m-%d') as Expected_Delivery,
                    DATE_FORMAT(po.Received_Date, '%Y-%m-%d') as Actual_Delivery,
                    po.Total_Cost as Total_Amount,
                    po.Status,
                    'PAID' as Payment_Status,
                    CONCAT(u.First_Name, ' ', u.Last_Name) as Ordered_By,
                    1 as Total_Items,
                    po.Quantity_Ordered as Total_Quantity
                FROM purchase_orders po
                LEFT JOIN users u ON po.User_ID = u.User_ID
                LEFT JOIN supplier s ON po.Supplier_ID = s.Supplier_ID
                WHERE po.Order_Date BETWEEN :date_from AND :date_to
                ORDER BY po.Order_Date DESC
            ";

            $stmt = $conn->prepare($sql);
            $stmt->execute([
                ':date_from' => $date_from . ' 00:00:00',
                ':date_to' => $date_to . ' 23:59:59'
            ]);
            $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $summary['total_orders'] = count($reportData);
            $summary['total_amount'] = array_sum(array_column($reportData, 'Total_Amount'));
            $summary['pending'] = count(array_filter($reportData, function($item) {
                return $item['Status'] == 'PENDING';
            }));
            $summary['delivered'] = count(array_filter($reportData, function($item) {
                return $item['Status'] == 'RECEIVED';
            }));
            $summary['cancelled'] = count(array_filter($reportData, function($item) {
                return $item['Status'] == 'CANCELLED';
            }));
            $summary['total_items'] = array_sum(array_column($reportData, 'Total_Quantity'));
            break;

        case 'x_read':
            $reportTitle = 'X-READ (Shift Sales Report)';
            $reportDescription = 'Total sales and breakdown for the current/selected shift';

            // Get current open drawer if no drawer_id specified
            $drawer_id = $_GET['drawer_id'] ?? null;
            if(!$drawer_id) {
                $stmt = $conn->prepare("SELECT Drawer_ID FROM cash_drawer WHERE Status = 'OPEN' ORDER BY Opened_At DESC LIMIT 1");
                $stmt->execute();
                $drawer_id = $stmt->fetchColumn();
            }

            if($drawer_id) {
                $sql = "
                    SELECT 
                        cd.*, 
                        u.First_Name, u.Last_Name,
                        (SELECT SUM(Total_Amount) FROM sales WHERE Drawer_ID = cd.Drawer_ID AND Status = 'COMPLETED') as Total_Sales,
                        (SELECT COUNT(*) FROM sales WHERE Drawer_ID = cd.Drawer_ID AND Status = 'COMPLETED') as Trans_Count,
                        (SELECT SUM(Quantity) FROM sales_item si JOIN sales s ON si.Sale_ID = s.Sale_ID WHERE s.Drawer_ID = cd.Drawer_ID AND s.Status = 'COMPLETED') as Items_Count
                    FROM cash_drawer cd
                    JOIN users u ON cd.User_ID = u.User_ID
                    WHERE cd.Drawer_ID = ?
                ";
                $stmt = $conn->prepare($sql);
                $stmt->execute([$drawer_id]);
                $drawer = $stmt->fetch(PDO::FETCH_ASSOC);

                if($drawer) {
                    $reportData = [$drawer];
                    $summary['opening_balance'] = $drawer['Opening_Balance'];
                    $summary['total_sales'] = $drawer['Total_Sales'] ?? 0;
                    $summary['trans_count'] = $drawer['Trans_Count'] ?? 0;
                    $summary['items_count'] = $drawer['Items_Count'] ?? 0;
                    
                    // Payment breakdown
                    $stmt = $conn->prepare("SELECT Payment_Method, SUM(Total_Amount) as Total FROM sales WHERE Drawer_ID = ? AND Status = 'COMPLETED' GROUP BY Payment_Method");
                    $stmt->execute([$drawer_id]);
                    $summary['payments'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
                }
            } else {
                $error_msg = "No active shift found.";
            }
            break;

        case 'z_read':
            $reportTitle = 'Z-READ (End-of-Day Report)';
            $reportDescription = 'Consolidated daily sales and terminal closure';

            $target_date = $_GET['date'] ?? date('Y-m-d');
            
            // Check if Z-Read already exists for this date
            $stmt = $conn->prepare("SELECT * FROM z_reads WHERE Date = ?");
            $stmt->execute([$target_date]);
            $existing_z = $stmt->fetch(PDO::FETCH_ASSOC);

            if($existing_z) {
                $reportData = [$existing_z];
                $summary = $existing_z;
            } else {
                // Aggregate from sales for the date
                $sql = "
                    SELECT 
                        COUNT(Sale_ID) as Trans_Count,
                        SUM(Total_Amount) as Total_Sales,
                        SUM(Total_Amount * 0.12) as Total_VAT, -- Assuming 12%
                        SUM(Discount_Amount) as Total_Discounts,
                        SUM(Refund_Amount) as Total_Returns,
                        SUM(Total_Amount) - SUM(Discount_Amount) as Net_Sales
                    FROM sales 
                    WHERE DATE(Sale_Date) = ? AND Status = 'COMPLETED'
                ";
                $stmt = $conn->prepare($sql);
                $stmt->execute([$target_date]);
                $summary = $stmt->fetch(PDO::FETCH_ASSOC);
                
                // Get Items count
                $stmt = $conn->prepare("SELECT SUM(si.Quantity) FROM sales_item si JOIN sales s ON si.Sale_ID = s.Sale_ID WHERE DATE(s.Sale_Date) = ? AND s.Status = 'COMPLETED'");
                $stmt->execute([$target_date]);
                $summary['Items_Sold'] = $stmt->fetchColumn() ?: 0;
            }
            break;

            break;

        case 'inventory_analytics':
            $reportTitle = 'Inventory Performance Analytics';
            $reportDescription = 'Fast-moving, slow-moving, and sell-through analysis';

            $sql = "
                SELECT 
                    p.Brand, p.Product_Name, pv.SKU,
                    SUM(si.Quantity) as Units_Sold,
                    COALESCE(i.Quantity_In_Stock, 0) as Current_Stock,
                    ROUND(SUM(si.Quantity) / NULLIF(SUM(si.Quantity) + COALESCE(i.Quantity_In_Stock, 0), 0) * 100, 2) as Sell_Through_Rate,
                    MAX(s.Sale_Date) as Last_Sale_Date
                FROM product_variants pv
                JOIN products p ON pv.Product_ID = p.Product_ID
                LEFT JOIN sales_item si ON pv.Variant_ID = si.Variant_ID
                LEFT JOIN sales s ON si.Sale_ID = s.Sale_ID AND s.Status = 'COMPLETED' AND s.Sale_Date >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
                GROUP BY pv.Variant_ID
                ORDER BY Units_Sold DESC
            ";
            $stmt = $conn->query($sql);
            $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);
            break;


        case 'stock_aging':
            $reportTitle = 'Stock Aging Report';
            $reportDescription = 'How long items stay in inventory';

            $sql = "
                SELECT 
                    p.Brand, p.Product_Name, pv.SKU,
                    COALESCE(i.Quantity_In_Stock, 0) as Stock,
                    i.Last_Updated,
                    DATEDIFF(NOW(), i.Last_Updated) as Days_In_Stock
                FROM product_variants pv
                JOIN products p ON pv.Product_ID = p.Product_ID
                JOIN inventory i ON pv.Variant_ID = i.Variant_ID
                WHERE i.Quantity_In_Stock > 0
                ORDER BY Days_In_Stock DESC
            ";
            $stmt = $conn->query($sql);
            $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);
            break;

        case 'receiving_history':
            $reportTitle = 'Receiving History Report';
            $reportDescription = 'Log of all stock receipts from suppliers';

            $sql = "
                SELECT 
                    tr.Transaction_Date,
                    tr.Transaction_Number,
                    po.PO_Number,
                    p.Brand, p.Product_Name, pv.SKU,
                    td.Quantity as Received_Qty,
                    td.Unit_Price as Cost_Price,
                    (td.Quantity * td.Unit_Price) as Subtotal
                FROM transaction_details td
                JOIN transaction tr ON td.Transaction_ID = tr.Transaction_ID
                JOIN product_variants pv ON td.Variant_ID = pv.Variant_ID
                JOIN products p ON pv.Product_ID = p.Product_ID
                LEFT JOIN purchase_orders po ON tr.Reference_ID = po.Purchase_Order_ID AND tr.Transaction_Type = 'PURCHASE'
                WHERE tr.Transaction_Date BETWEEN :date_from AND :date_to
                ORDER BY tr.Transaction_Date DESC
            ";
            $stmt = $conn->prepare($sql);
            $stmt->execute([':date_from' => $date_from . ' 00:00:00', ':date_to' => $date_to . ' 23:59:59']);
            $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);
            break;

        case 'gross_profit':
            $reportTitle = 'Gross Profit Report';
            $reportDescription = 'Detailed analysis of profit margins';

            $sql = "
                SELECT 
                    DATE(s.Sale_Date) as Date,
                    SUM(si.Subtotal) as Total_Revenue,
                    SUM(si.Quantity * p.Cost_Price) as Total_Cost,
                    SUM(si.Subtotal - (si.Quantity * p.Cost_Price)) as Gross_Profit,
                    ROUND((SUM(si.Subtotal - (si.Quantity * p.Cost_Price)) / SUM(si.Subtotal)) * 100, 2) as Margin_Percent
                FROM sales s
                JOIN sales_item si ON s.Sale_ID = si.Sale_ID
                JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
                JOIN products p ON pv.Product_ID = p.Product_ID
                WHERE s.Status = 'COMPLETED' AND s.Sale_Date BETWEEN :date_from AND :date_to
                GROUP BY DATE(s.Sale_Date)
                ORDER BY Date DESC
            ";
            $stmt = $conn->prepare($sql);
            $stmt->execute([':date_from' => $date_from . ' 00:00:00', ':date_to' => $date_to . ' 23:59:59']);
            $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);
            break;

        case 'sales_trends':
            $reportTitle = 'Sales Trends & Comparison';
            $reportDescription = 'Current period vs Previous period growth analysis';

            // Calculate previous period
            $start = new DateTime($date_from);
            $end = new DateTime($date_to);
            $interval = $start->diff($end)->days + 1;
            $prev_end = (clone $start)->modify("-1 day")->format('Y-m-d');
            $prev_start = (clone $start)->modify("-$interval days")->format('Y-m-d');

            // Current Period
            $stmt = $conn->prepare("SELECT SUM(Total_Amount) FROM sales WHERE Status='COMPLETED' AND Sale_Date BETWEEN ? AND ?");
            $stmt->execute([$date_from.' 00:00:00', $date_to.' 23:59:59']);
            $current_sales = $stmt->fetchColumn() ?: 0;

            // Previous Period
            $stmt = $conn->prepare("SELECT SUM(Total_Amount) FROM sales WHERE Status='COMPLETED' AND Sale_Date BETWEEN ? AND ?");
            $stmt->execute([$prev_start.' 00:00:00', $prev_end.' 23:59:59']);
            $prev_sales = $stmt->fetchColumn() ?: 0;

            $growth = $prev_sales > 0 ? (($current_sales - $prev_sales) / $prev_sales) * 100 : ($current_sales > 0 ? 100 : 0);

            $summary = [
                'current_sales' => $current_sales,
                'prev_sales' => $prev_sales,
                'growth' => $growth,
                'period_days' => $interval
            ];

            // Detailed Trend Data
            $sql = "SELECT DATE(Sale_Date) as Label, SUM(Total_Amount) as Value FROM sales WHERE Status='COMPLETED' AND Sale_Date BETWEEN :start AND :end GROUP BY DATE(Sale_Date) ORDER BY Label ASC";
            $stmt = $conn->prepare($sql);
            $stmt->execute([':start' => $date_from.' 00:00:00', ':end' => $date_to.' 23:59:59']);
            $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);
            break;

        case 'category_sales':
            $reportTitle = 'Sales per Category';
            $reportDescription = 'Strategic breakdown of performance by category (e.g. Sports vs Casual)';

            $sql = "
                SELECT 
                    cat.Category_Name,
                    COUNT(DISTINCT s.Sale_ID) as Trans_Count,
                    SUM(si.Quantity) as Units_Sold,
                    SUM(si.Subtotal) as Total_Revenue,
                    SUM(si.Subtotal - (si.Quantity * p.Cost_Price)) as Total_Profit
                FROM sales s
                JOIN sales_item si ON s.Sale_ID = si.Sale_ID
                JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
                JOIN products p ON pv.Product_ID = p.Product_ID
                JOIN category cat ON p.Category_ID = cat.Category_ID
                WHERE s.Status = 'COMPLETED' AND s.Sale_Date BETWEEN :date_from AND :date_to
                GROUP BY cat.Category_ID
                ORDER BY Total_Revenue DESC
            ";
            $stmt = $conn->prepare($sql);
            $stmt->execute([':date_from' => $date_from . ' 00:00:00', ':date_to' => $date_to . ' 23:59:59']);
            $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);
            break;

        default:
            $reportTitle = 'Select a Report';
            $reportDescription = 'Please select a report type from the tabs above.';
            break;
    }

} catch(PDOException $e) {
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

<style>
    /* Categorized Reports Navigation */
    .reports-nav-container {
        margin-bottom: 25px;
        background: #fff;
        border-radius: 12px;
        padding: 5px;
        box-shadow: 0 2px 10px rgba(0,0,0,0.05);
        border: 1px solid #ebedf2;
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
        color: #5c6873;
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
        background: #f8f9fb;
        color: #2c3e50;
    }
    
    .nav-category-toggle.active {
        color: #c11b17;
        background: #fff5f5;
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
        background: #fff;
        border-radius: 10px;
        box-shadow: 0 10px 25px rgba(0,0,0,0.1);
        border: 1px solid #ebedf2;
        animation: slideDown 0.2s ease-out;
    }
    
    @keyframes slideDown {
        from { opacity: 0; transform: translateY(-10px); }
        to { opacity: 1; transform: translateY(0); }
    }
    
    .nav-item-dropdown.open .dropdown-menu {
        display: block;
    }
    
    .dropdown-item {
        display: flex;
        align-items: center;
        gap: 12px;
        padding: 10px 20px;
        color: #5c6873;
        text-decoration: none;
        font-size: 14px;
        transition: all 0.2s;
    }
    
    .dropdown-item i {
        width: 16px;
        text-align: center;
        color: #a4b0be;
    }
    
    .dropdown-item:hover {
        background: #f8f9fb;
        color: #c11b17;
    }
    
    .dropdown-item:hover i {
        color: #c11b17;
    }
    
    .dropdown-item.active {
        color: #c11b17;
        background: #fff5f5;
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
        background: #1a1a1a;
        border-radius: 12px;
        padding: 20px;
        box-shadow: 0 4px 15px rgba(0,0,0,0.3);
        border-left: 4px solid #e74c3c;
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
        color: #fff;
        display: flex;
        align-items: center;
        gap: 10px;
    }

    .card-header .badge {
        background: rgba(231, 76, 60, 0.2);
        color: #e74c3c;
        padding: 4px 10px;
        border-radius: 20px;
        font-size: 0.75rem;
        font-weight: 600;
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

    .item-info .name { color: #ccc; }
    .item-info .count, .item-info .value { font-weight: 600; color: #fff; }

    .progress-bar {
        height: 8px;
        background: #333;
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
        background: #222;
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

    .pay-info .label { font-size: 0.75rem; color: #888; }
    .pay-info .amount { font-weight: 600; color: #fff; }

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
        color: #666;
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
        background: #1a1a1a;
        border: 1px solid #333;
        color: #ccc;
        text-decoration: none;
        border-radius: 6px;
        font-size: 0.9rem;
        transition: all 0.2s;
    }

    .page-link:hover {
        background: #333;
        color: #fff;
        border-color: #e74c3c;
    }

    .page-link.active {
        background: #e74c3c;
        color: #fff;
        border-color: #e74c3c;
    }

    .page-info {
        color: #888;
        font-size: 0.9rem;
    }


    /* Professional Print Header (Visible only on print) */
    @media print {
        .reports-nav-container, .no-print {
            display: none !important;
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
            border: none;
            border-left: 2px solid #ebedf2;
            margin-left: 20px;
            padding-left: 0;
            border-radius: 0;
        }
        .nav-category-toggle {
            justify-content: space-between;
            width: 100%;
        }
    }
</style>
</head>
<body>

<?php include 'includes/sidebar.php'; ?>

<div class="main-content">
    <div class="page-header">
    <p class="date"><?php echo date('l, F j, Y'); ?></p>
    <h1 class="page-title">Reports</h1>
    <div class="user-header-info">
        <span class="user-name"><?php echo htmlspecialchars($First_Name . ' ' . $Last_Name); ?></span>
        <span class="role-badge <?php echo strtolower($Role); ?>"><?php echo $Role; ?></span>
    </div>
    </div>

    <?php if($error_msg): ?>
    <div class="alert alert-error">
        <i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error_msg); ?>
    </div>
    <?php endif; ?>

    <!-- Categorized Report Navigation -->
    <div class="reports-nav-container no-print">
        <ul class="reports-nav-list">
            <?php foreach($reportCategories as $categoryName => $reportsInCat): 
                // Filter reports allowed for this role
                $visibleReports = array_filter($reportsInCat, function($type) use ($allowedReports, $Role) {
                    return in_array($type, $allowedReports[$Role]);
                }, ARRAY_FILTER_USE_KEY);
                
                if(empty($visibleReports)) continue;
                
                // Check if any report in this category is active
                $isCategoryActive = array_key_exists($report_type, $visibleReports);
            ?>
            <li class="nav-item-dropdown <?php echo $isCategoryActive ? 'active-parent' : ''; ?>">
                <button class="nav-category-toggle <?php echo $isCategoryActive ? 'active' : ''; ?>" onclick="toggleDropdown(this)">
                    <span><?php echo $categoryName; ?></span>
                    <i class="fas fa-chevron-down"></i>
                </button>
                <div class="dropdown-menu">
                    <?php foreach($visibleReports as $type => $details): ?>
                    <a href="reports.php?report_type=<?php echo $type; ?>&date_from=<?php echo $date_from; ?>&date_to=<?php echo $date_to; ?>" 
                       class="dropdown-item <?php echo $report_type == $type ? 'active' : ''; ?>">
                        <i class="<?php echo $details['icon']; ?>"></i>
                        <?php echo $details['label']; ?>
                    </a>
                    <?php endforeach; ?>
                </div>
            </li>
            <?php endforeach; ?>
        </ul>
    </div>


    <!-- Filters -->
    <?php if(in_array($report_type, ['sales_summary', 'product_sales', 'top_selling', 'purchase_orders', 'sales_trends'])): ?>
    <form method="GET" action="reports.php" class="no-print">
        <input type="hidden" name="report_type" value="<?php echo htmlspecialchars($report_type); ?>">
        <div class="filters">
            <div class="filter-group">
                <label>Date From</label>
                <input type="date" name="date_from" value="<?php echo htmlspecialchars($date_from); ?>" required>
            </div>
            <div class="filter-group">
                <label>Date To</label>
                <input type="date" name="date_to" value="<?php echo htmlspecialchars($date_to); ?>" required>
            </div>

            <?php if(in_array($report_type, ['product_sales'])): ?>
            <div class="filter-group">
                <label>Category</label>
                <select name="category">
                    <option value="">All Categories</option>
                    <?php foreach($categories as $cat): ?>
                    <option value="<?php echo $cat['Category_ID']; ?>"
                            <?php echo $category_filter == $cat['Category_ID'] ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($cat['Category_Name']); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="filter-group">
                <label>Brand</label>
                <select name="brand">
                    <option value="">All Brands</option>
                    <?php foreach($brands as $brand): ?>
                    <option value="<?php echo htmlspecialchars($brand['Brand']); ?>"
                            <?php echo $brand_filter == $brand['Brand'] ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($brand['Brand']); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>

            <div class="filter-group" style="display: flex; align-items: flex-end;">
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-filter"></i> Apply Filters
                </button>
            </div>
        </div>
    </form>
    <?php endif; ?>

    <!-- Professional Print Header (Visible only on print) -->
    <div class="print-only-header">
        <div class="print-brand">
            <div class="print-logo-text">👟 Kicks on the South</div>
            <div class="print-tagline">Premium Shoe Inventory & Sales Analytics</div>
        </div>
        <div class="print-report-info">
            <h2><?php echo htmlspecialchars($reportTitle); ?></h2>
            <div class="print-meta">
                <span><strong>Date Generated:</strong> <?php echo date('F d, Y h:i A'); ?></span>
                <span><strong>Generated By:</strong> <?php echo $_SESSION['First_Name'] . ' ' . $_SESSION['Last_Name']; ?></span>
                <span><strong>Report Period:</strong> <?php echo date('M d, Y', strtotime($date_from)); ?> to <?php echo date('M d, Y', strtotime($date_to)); ?></span>
            </div>
        </div>
    </div>

    <!-- Report Header (Screen Only) -->
    <div class="report-header no-print">
        <h1><?php echo htmlspecialchars($reportTitle); ?></h1>
        <p><?php echo htmlspecialchars($reportDescription); ?></p>

        <p><strong>Period:</strong> <?php echo date('F d, Y', strtotime($date_from)); ?> to <?php echo date('F d, Y', strtotime($date_to)); ?></p>
    </div>

    <!-- Export Buttons -->
    <div class="export-buttons no-print">
        <button class="print-btn" id="printReportBtn">
            <i class="fas fa-print"></i> Print Report
        </button>
        <button class="excel-btn" id="exportExcelBtn">
            <i class="fas fa-file-excel"></i> Export to Excel
        </button>
    </div>

    <!-- Summary Section -->
    <?php if(!empty($summary)): ?>
    <div class="summary-grid">
        <?php
        switch($report_type) {
            case 'sales_summary':
                ?>
                <div class="summary-box">
                    <h4>Total Transactions</h4>
                    <div class="value"><?php echo number_format($summary['total_transactions']); ?></div>
                    <small>All sales records</small>
                </div>
                <div class="summary-box">
                    <h4>Online Orders</h4>
                    <div class="value"><?php echo number_format($summary['total_online']); ?></div>
                    <small>Processed online</small>
                </div>
                <div class="summary-box">
                    <h4>Walk-in Orders</h4>
                    <div class="value"><?php echo number_format($summary['total_walkin']); ?></div>
                    <small>In-store transactions</small>
                </div>
                <div class="summary-box revenue">
                    <h4>Subtotal</h4>
                    <div class="value">₱<?php echo number_format($summary['gross_sales'], 2); ?></div>
                    <small>Pre-discount amount</small>
                </div>
                <?php
                break;

            case 'product_sales':
                ?>
                <div class="summary-box">
                    <h4>Total Units Sold</h4>
                    <div class="value"><?php echo number_format($summary['total_units']); ?></div>
                </div>
                <div class="summary-box revenue">
                    <h4>Total Revenue</h4>
                    <div class="value">₱<?php echo number_format($summary['total_revenue'], 2); ?></div>
                </div>
                <div class="summary-box profit">
                    <h4>Total Profit</h4>
                    <div class="value">₱<?php echo number_format($summary['total_profit'], 2); ?></div>
                </div>
                <div class="summary-box">
                    <h4>Average Profit Margin</h4>
                    <div class="value"><?php echo number_format($summary['avg_profit_margin'], 2); ?>%</div>
                </div>
                <?php
                break;







            case 'purchase_orders':
                ?>
                <div class="summary-box">
                    <h4>Total PO Orders</h4>
                    <div class="value"><?php echo number_format($summary['total_orders']); ?></div>
                </div>
                <div class="summary-box cost">
                    <h4>Total</h4>
                    <div class="value">₱<?php echo number_format($summary['total_amount'], 2); ?></div>
                </div>
                <div class="summary-box warning">
                    <h4>Pending</h4>
                    <div class="value"><?php echo $summary['pending']; ?></div>
                </div>
                <div class="summary-box profit">
                    <h4>Delivered</h4>
                    <div class="value"><?php echo $summary['delivered']; ?></div>
                </div>
                <div class="summary-box cost">
                    <h4>Cancelled</h4>
                    <div class="value"><?php echo $summary['cancelled']; ?></div>
                </div>
                <div class="summary-box">
                    <h4>Total Items</h4>
                    <div class="value"><?php echo number_format($summary['total_items']); ?></div>
                </div>
                <?php
                break;

            case 'x_read':
                ?>
                <div class="summary-box">
                    <h4>Shift Status</h4>
                    <div class="value"><?php echo $reportData[0]['Status'] ?? 'N/A'; ?></div>
                </div>
                <div class="summary-box revenue">
                    <h4>Shift Sales</h4>
                    <div class="value">₱<?php echo number_format($summary['total_sales'], 2); ?></div>
                </div>
                <div class="summary-box">
                    <h4>Transactions</h4>
                    <div class="value"><?php echo number_format($summary['trans_count']); ?></div>
                </div>
                <div class="summary-box">
                    <h4>Items Sold</h4>
                    <div class="value"><?php echo number_format($summary['items_count']); ?></div>
                </div>
                <?php foreach($summary['payments'] as $pay): ?>
                <div class="summary-box">
                    <h4><?php echo $pay['Payment_Method']; ?></h4>
                    <div class="value">₱<?php echo number_format($pay['Total'], 2); ?></div>
                </div>
                <?php endforeach; ?>
                <?php
                break;

            case 'z_read':
                ?>
                <div class="summary-box revenue">
                    <h4>Gross Sales</h4>
                    <div class="value">₱<?php echo number_format($summary['Total_Sales'], 2); ?></div>
                </div>
                <div class="summary-box">
                    <h4>VAT (12%)</h4>
                    <div class="value">₱<?php echo number_format($summary['Total_VAT'], 2); ?></div>
                </div>
                <div class="summary-box cost">
                    <h4>Returns</h4>
                    <div class="value">₱<?php echo number_format($summary['Total_Returns'], 2); ?></div>
                </div>
                <div class="summary-box profit">
                    <h4>Net Sales</h4>
                    <div class="value">₱<?php echo number_format($summary['Net_Sales'], 2); ?></div>
                </div>
                <?php if(!isset($existing_z) || !$existing_z): ?>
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
                <?php else: ?>
                <div class="summary-box profit">
                    <h4>Status</h4>
                    <div class="value">CLOSED</div>
                </div>
                <?php endif; ?>
                <?php
                break;

            case 'inventory_analytics':
                $fast_moving = array_slice($reportData, 0, 5);
                ?>
                <div class="summary-box profit">
                    <h4>Fastest Moving</h4>
                    <div class="value"><?php echo $fast_moving[0]['Product_Name'] ?? 'N/A'; ?></div>
                </div>
                <div class="summary-box">
                    <h4>Avg Sell-Through</h4>
                    <div class="value"><?php 
                        $avg_st = count($reportData) > 0 ? array_sum(array_column($reportData, 'Sell_Through_Rate')) / count($reportData) : 0;
                        echo number_format($avg_st, 2); 
                    ?>%</div>
                </div>
                <?php
                break;

            case 'gross_profit':
                ?>
                <div class="summary-box revenue">
                    <h4>Total Revenue</h4>
                    <div class="value">₱<?php echo number_format(array_sum(array_column($reportData, 'Total_Revenue')), 2); ?></div>
                </div>
                <div class="summary-box cost">
                    <h4>Total Cost</h4>
                    <div class="value">₱<?php echo number_format(array_sum(array_column($reportData, 'Total_Cost')), 2); ?></div>
                </div>
                <div class="summary-box profit">
                    <h4>Overall Profit</h4>
                    <div class="value">₱<?php echo number_format(array_sum(array_column($reportData, 'Gross_Profit')), 2); ?></div>
                </div>
                <?php
                break;


        }
        ?>
    </div>
    <?php endif; ?>

    <!-- Report Data Table -->
    <div class="card">
        <?php if(count($reportData) > 0): ?>
        <div style="overflow-x: auto;">
            <table id="reportTable">
                <thead>
                    <tr>
                        <?php
                        switch($report_type) {
                            case 'sales_summary':
                                echo '<th>Sale #</th><th>Date</th><th>Customer</th><th>Cashier</th><th>Items</th><th>Subtotal</th><th>Amount Paid</th><th>Change</th><th>Payment</th><th>Type</th><th>Status</th>';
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
                                echo '<th>Shift #</th><th>Cashier</th><th>Opened At</th><th>Closed At</th><th>Opening Bal.</th><th>Total Sales</th><th>Transactions</th><th>Items</th><th>Status</th>';
                                break;

                            case 'z_read':
                                echo '<th>Date</th><th>Subtotal</th><th>VAT</th><th>Discounts</th><th>Returns</th><th>Total</th><th>Items Sold</th><th>Transactions</th><th>Generated At</th>';
                                break;

                            case 'inventory_analytics':
                                echo '<th>Brand</th><th>Product</th><th>SKU</th><th>Units Sold (30d)</th><th>Current Stock</th><th>Sell-Through %</th><th>Last Sale</th>';
                                break;


                            case 'stock_aging':
                                echo '<th>Brand</th><th>Product</th><th>SKU</th><th>Current Stock</th><th>Last Updated</th><th>Days in Stock</th>';
                                break;

                            case 'receiving_history':
                                echo '<th>Date</th><th>Trans #</th><th>PO #</th><th>Brand</th><th>Product</th><th>SKU</th><th>Qty</th><th>Cost Price</th><th>Subtotal</th>';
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
                    foreach($reportData as $row):
                        switch($report_type) {

                            case 'sales_summary':
                                ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($row['Sale_Number']); ?></strong></td>
                                    <td><?php echo htmlspecialchars($row['Sale_Date']); ?></td>
                                    <td><?php echo htmlspecialchars($row['Customer_Name'] ?? 'Walk-in'); ?></td>
                                    <td><?php echo htmlspecialchars($row['Cashier']); ?></td>
                                    <td><?php echo $row['Total_Items']; ?></td>
                                    <td>₱<?php echo number_format($row['Total_Amount'], 2); ?></td>
                                    <td>₱<?php echo number_format($row['Amount_Paid'], 2); ?></td>
                                    <td>₱<?php echo number_format($row['Change_Amount'], 2); ?></td>
                                    <td><?php echo htmlspecialchars($row['Payment_Method']); ?></td>
                                    <td><?php echo $row['is_Online'] == 'Yes' ? 'Online' : 'Walk-in'; ?></td>
                                    <td><span class="status-badge status-<?php echo strtolower($row['Status']); ?>"><?php echo htmlspecialchars($row['Status']); ?></span></td>
                                </tr>
                                <?php
                                break;



                            case 'product_sales':
                                ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($row['Brand']); ?></td>
                                    <td><?php echo htmlspecialchars($row['Product_Name']); ?></td>
                                    <td><?php echo htmlspecialchars($row['Category_Name']); ?></td>
                                    <td><?php echo htmlspecialchars($row['SKU']); ?></td>
                                    <td><?php echo htmlspecialchars($row['Size']); ?></td>
                                    <td><?php echo htmlspecialchars($row['Color_Name']); ?></td>
                                    <td><strong><?php echo $row['Units_Sold']; ?></strong></td>
                                    <td>₱<?php echo number_format($row['Cost_Price'], 2); ?></td>
                                    <td>₱<?php echo number_format($row['Selling_Price'], 2); ?></td>
                                    <td><strong>₱<?php echo number_format($row['Total_Revenue'], 2); ?></strong></td>
                                    <td style="color: #27ae60;"><strong>₱<?php echo number_format($row['Total_Profit'], 2); ?></strong></td>
                                    <td><?php echo $row['Profit_Margin']; ?>%</td>
                                </tr>
                                <?php
                                break;




                            case 'top_selling':
                                ?>
                                <tr>
                                    <td><?php echo $row_num++; ?></td>
                                    <td><?php echo htmlspecialchars($row['Brand']); ?></td>
                                    <td><?php echo htmlspecialchars($row['Product_Name']); ?></td>
                                    <td><?php echo htmlspecialchars($row['Category_Name']); ?></td>
                                    <td><strong><?php echo $row['Total_Sold']; ?></strong></td>
                                    <td>₱<?php echo number_format($row['Total_Revenue'], 2); ?></td>
                                    <td style="color: #27ae60;">₱<?php echo number_format($row['Total_Profit'], 2); ?></td>
                                    <td><?php echo $row['Number_of_Sales']; ?></td>
                                    <td><?php echo $row['Avg_Quantity_Per_Sale']; ?></td>
                                </tr>
                                <?php
                                break;




                            case 'purchase_orders':
                                ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($row['PO_Number']); ?></strong></td>
                                    <td><?php echo htmlspecialchars($row['Supplier_Name']); ?></td>
                                    <td><?php echo date('M d, Y', strtotime($row['Order_Date'])); ?></td>
                                    <td><?php echo $row['Expected_Delivery'] ? date('M d, Y', strtotime($row['Expected_Delivery'])) : '-'; ?></td>
                                    <td><?php echo $row['Actual_Delivery'] ? date('M d, Y', strtotime($row['Actual_Delivery'])) : '-'; ?></td>
                                    <td><?php echo $row['Total_Items']; ?></td>
                                    <td><?php echo $row['Total_Quantity']; ?></td>
                                    <td><strong>₱<?php echo number_format($row['Total_Amount'], 2); ?></strong></td>
                                    <td><span class="status-badge status-<?php echo strtolower($row['Status']); ?>"><?php echo htmlspecialchars($row['Status']); ?></span></td>
                                    <td><?php echo htmlspecialchars($row['Payment_Status']); ?></td>
                                    <td><?php echo htmlspecialchars($row['Ordered_By']); ?></td>
                                </tr>
                                <?php
                                break;

                            case 'x_read':
                                ?>
                                <tr>
                                    <td><strong>#<?php echo $row['Drawer_ID']; ?></strong></td>
                                    <td><?php echo htmlspecialchars($row['First_Name'] . ' ' . $row['Last_Name']); ?></td>
                                    <td><?php echo date('M d, Y h:i A', strtotime($row['Opened_At'])); ?></td>
                                    <td><?php echo $row['Closed_At'] ? date('M d, Y h:i A', strtotime($row['Closed_At'])) : '-'; ?></td>
                                    <td>₱<?php echo number_format($row['Opening_Balance'], 2); ?></td>
                                    <td><strong>₱<?php echo number_format($row['Total_Sales'], 2); ?></strong></td>
                                    <td><?php echo $row['Trans_Count']; ?></td>
                                    <td><?php echo $row['Items_Count']; ?></td>
                                    <td><span class="status-badge status-<?php echo strtolower($row['Status']); ?>"><?php echo $row['Status']; ?></span></td>
                                </tr>
                                <?php
                                break;

                            case 'z_read':
                                ?>
                                <tr>
                                    <td><strong><?php echo date('M d, Y', strtotime($row['Date'])); ?></strong></td>
                                    <td>₱<?php echo number_format($row['Total_Sales'], 2); ?></td>
                                    <td>₱<?php echo number_format($row['Total_VAT'], 2); ?></td>
                                    <td>₱<?php echo number_format($row['Total_Discounts'], 2); ?></td>
                                    <td>₱<?php echo number_format($row['Total_Returns'], 2); ?></td>
                                    <td><strong>₱<?php echo number_format($row['Net_Sales'], 2); ?></strong></td>
                                    <td><?php echo $row['Items_Sold']; ?></td>
                                    <td><?php echo $row['Transactions_Count']; ?></td>
                                    <td><?php echo date('M d, Y h:i A', strtotime($row['Generated_At'])); ?></td>
                                </tr>
                                <?php
                                break;

                            case 'inventory_analytics':
                                ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($row['Brand']); ?></td>
                                    <td><?php echo htmlspecialchars($row['Product_Name']); ?></td>
                                    <td><?php echo htmlspecialchars($row['SKU']); ?></td>
                                    <td><strong><?php echo $row['Units_Sold'] ?: 0; ?></strong></td>
                                    <td><?php echo $row['Current_Stock']; ?></td>
                                    <td>
                                        <div class="progress-bar">
                                            <div class="progress-fill" style="width: <?php echo min(100, $row['Sell_Through_Rate']); ?>%"></div>
                                        </div>
                                        <small><?php echo $row['Sell_Through_Rate']; ?>%</small>
                                    </td>
                                    <td><?php echo $row['Last_Sale_Date'] ? date('M d, Y', strtotime($row['Last_Sale_Date'])) : '-'; ?></td>
                                </tr>
                                <?php
                                break;

                            case 'stock_aging':
                                $ageClass = $row['Days_In_Stock'] > 90 ? 'text-danger' : ($row['Days_In_Stock'] > 30 ? 'text-warning' : '');
                                ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($row['Brand']); ?></td>
                                    <td><?php echo htmlspecialchars($row['Product_Name']); ?></td>
                                    <td><?php echo htmlspecialchars($row['SKU']); ?></td>
                                    <td><?php echo $row['Stock']; ?></td>
                                    <td><?php echo date('M d, Y', strtotime($row['Last_Updated'])); ?></td>
                                    <td class="<?php echo $ageClass; ?>"><strong><?php echo $row['Days_In_Stock']; ?> Days</strong></td>
                                </tr>
                                <?php
                                break;

                            case 'receiving_history':
                                ?>
                                <tr>
                                    <td><?php echo date('M d, Y', strtotime($row['Transaction_Date'])); ?></td>
                                    <td><?php echo htmlspecialchars($row['Transaction_Number']); ?></td>
                                    <td><?php echo htmlspecialchars($row['PO_Number'] ?? '-'); ?></td>
                                    <td><?php echo htmlspecialchars($row['Brand']); ?></td>
                                    <td><?php echo htmlspecialchars($row['Product_Name']); ?></td>
                                    <td><?php echo htmlspecialchars($row['SKU']); ?></td>
                                    <td><?php echo $row['Received_Qty']; ?></td>
                                    <td>₱<?php echo number_format($row['Cost_Price'], 2); ?></td>
                                    <td><strong>₱<?php echo number_format($row['Subtotal'], 2); ?></strong></td>
                                </tr>
                                <?php
                                break;

                            case 'sales_trends':
                                ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($row['Label']); ?></strong></td>
                                    <td>₱<?php echo number_format($row['Value'], 2); ?></td>
                                </tr>
                                <?php
                                break;
                        }
                    endforeach;
                    ?>
                </tbody>
            </table>
        </div>

        <?php if($report_type === 'sales_summary' && $totalPages > 1): ?>
        <div class="pagination no-print">
            <?php if($p > 1): ?>
            <a href="?report=sales_summary&p=<?php echo $p-1; ?>&date_from=<?php echo $date_from; ?>&date_to=<?php echo $date_to; ?>" class="page-link">
                <i class="fas fa-chevron-left"></i>
            </a>
            <?php endif; ?>

            <div class="page-info">
                Page <?php echo $p; ?> of <?php echo $totalPages; ?>
            </div>

            <?php if($p < $totalPages): ?>
            <a href="?report=sales_summary&p=<?php echo $p+1; ?>&date_from=<?php echo $date_from; ?>&date_to=<?php echo $date_to; ?>" class="page-link">
                <i class="fas fa-chevron-right"></i>
            </a>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php else: ?>
        <div class="empty-state">
            <i class="fas fa-chart-line"></i>
            <h3>No Data Found</h3>
            <p>No data available for the selected filters and date range.</p>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- External JavaScript -->
<script src="functionality.js"></script>
<script>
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
    document.addEventListener('click', function(event) {
        if (!event.target.closest('.nav-item-dropdown')) {
            document.querySelectorAll('.nav-item-dropdown').forEach(item => {
                item.classList.remove('open');
            });
        }
    });
</script>
</body>
</html>