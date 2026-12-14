<?php
require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

$search = '';
$dateFrom = '';
$dateTo = '';
$statusFilt = 'all';

$where = [];
$params = [];

if ($dateFrom !== '') {
    $where[] = "s.Sale_Date >= :df";
    $params[':df'] = $dateFrom . ' 00:00:00';
}
if ($dateTo !== '') {
    $where[] = "s.Sale_Date <= :dt";
    $params[':dt'] = $dateTo . ' 23:59:59';
}

if ($statusFilt !== 'all') {
    $where[] = "s.Status = :status";
    $params[':status'] = $statusFilt;
} else {
    $where[] = "s.Status IN ('COMPLETED','DELIVERED','REFUNDED','VOIDED','CANCELLED','CONFIRMED','PREPARING','READY_FOR_PICKUP','OUT_FOR_DELIVERY','AWAITING_RIDER')";
}

if ($search !== '') {
    $where[] = "(s.Transaction_Number LIKE :s OR COALESCE(c.FB_Name, CONCAT(c.First_Name,' ',c.Last_Name)) LIKE :s)";
    $params[':s'] = "%$search%";
}

$whereSQL = !empty($where) ? implode(" AND ", $where) : "1=1";

try {
    echo "Running COUNT query...\n";
    $countStmt = $conn->prepare("
        SELECT COUNT(DISTINCT s.Sale_ID)
        FROM sales s
        LEFT JOIN customer c ON s.Customer_ID = c.Customer_ID
        WHERE $whereSQL
    ");
    $countStmt->execute($params);
    $totalRecords = (int) $countStmt->fetchColumn();
    echo "COUNT SUCCESS: $totalRecords\n\n";
} catch (Exception $e) {
    echo "COUNT FAILED: " . $e->getMessage() . "\n\n";
}

try {
    echo "Running Main Query...\n";
    $stmt = $conn->prepare("
        SELECT
            s.Sale_ID,
            s.Transaction_Number,
            s.Sale_Date,
            s.Status          AS Sale_Status,
            s.Payment_Method,
            s.is_Online,
            s.Total,
            s.Subtotal,
            s.Discount_Amount,
            s.Amount_Paid,
            s.Change_Amount,
            CONCAT(MAX(u.First_Name), ' ', MAX(u.Last_Name)) AS Cashier,
            COALESCE(MAX(c.FB_Name), MAX(CONCAT(c.First_Name, ' ', c.Last_Name)), 'Walk-in') AS Customer_Name,
            COUNT(si.Item_ID)            AS Item_Count,
            SUM(si.Quantity)             AS Total_Qty,
            SUM((si.Price - p.Cost_Price) * si.Quantity) AS Profit,
            GROUP_CONCAT(DISTINCT si.Status ORDER BY si.Status SEPARATOR ',') AS Item_Statuses
        FROM sales s
        LEFT JOIN customer c   ON s.Customer_ID  = c.Customer_ID
        LEFT JOIN users u      ON s.User_ID      = u.User_ID
        LEFT JOIN sales_item si ON si.Sale_ID     = s.Sale_ID
        LEFT JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
        LEFT JOIN products p   ON pv.Product_ID   = p.Product_ID
        WHERE $whereSQL
        GROUP BY s.Sale_ID, u.User_ID, c.Customer_ID
        ORDER BY s.Sale_Date DESC
        LIMIT 20 OFFSET 0
    ");
    foreach ($params as $k => $v)
        $stmt->bindValue($k, $v);
    $stmt->execute();
    $sales = $stmt->fetchAll(PDO::FETCH_ASSOC);
    echo "MAIN QUERY SUCCESS: " . count($sales) . " rows.\n\n";
} catch (Exception $e) {
    echo "MAIN QUERY FAILED: " . $e->getMessage() . "\n\n";
}

try {
    echo "Running stats query...\n";
    $statStmt = $conn->prepare("
        SELECT
            COUNT(DISTINCT s.Sale_ID)  AS total_sales,
            COALESCE(SUM(CASE WHEN s.Status != 'VOIDED' THEN s.Total ELSE 0 END), 0) AS sales_revenue,
            COALESCE(SUM(CASE WHEN s.Status != 'VOIDED' THEN (si.Price - p.Cost_Price) * si.Quantity ELSE 0 END), 0) AS total_profit,
            COUNT(DISTINCT CASE WHEN s.Status IN ('COMPLETED','DELIVERED') THEN s.Sale_ID END) AS completed_count
        FROM sales s
        LEFT JOIN customer c   ON s.Customer_ID  = c.Customer_ID
        LEFT JOIN sales_item si ON si.Sale_ID     = s.Sale_ID
        LEFT JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
        LEFT JOIN products p   ON pv.Product_ID   = p.Product_ID
        WHERE $whereSQL
    ");
    $statStmt->execute($params);
    $stats = $statStmt->fetch(PDO::FETCH_ASSOC);

    $exchangeWhere = [];
    $exchangeParams = [];
    if ($dateFrom !== '') {
        $exchangeWhere[] = "Transaction_Date >= :df";
        $exchangeParams[':df'] = $dateFrom . ' 00:00:00';
    }
    if ($dateTo !== '') {
        $exchangeWhere[] = "Transaction_Date <= :dt";
        $exchangeParams[':dt'] = $dateTo . ' 23:59:59';
    }
    $exchangeWhereSql = !empty($exchangeWhere) ? 'AND ' . implode(' AND ', $exchangeWhere) : '';

    $exchangeStmt = $conn->prepare("SELECT COALESCE(SUM(Exchange_Difference), 0) AS exchange_revenue FROM activity WHERE Activity_Type = 'EXCHANGE' AND Status = 'COMPLETED' $exchangeWhereSql");
    $exchangeStmt->execute($exchangeParams);
    $exchangeRevenue = $exchangeStmt->fetchColumn();

    $stats['total_revenue'] = ($stats['sales_revenue'] ?? 0) + ($exchangeRevenue ?? 0);
    echo "STATS QUERY SUCCESS\n";
    print_r($stats);
} catch (Exception $e) {
    echo "STATS QUERY FAILED: " . $e->getMessage() . "\n\n";
}
?>