<?php
require 'config.php';
$db = new Database();
$conn = $db->getConnection();
if (!$conn) {
    echo "DB connection failed\n";
    exit(1);
}
$date_from = '';
$date_to = '';
$is_date_filter = false;
$activity_filter = 'all';

$transactionSql = "
    SELECT
        t.Activity_ID AS Entry_ID,
        t.Activity_ID AS Activity_ID,
        t.Transaction_Date AS Entry_Date,
        t.Activity_Number AS Reference_Number,
        COALESCE(p.Brand, 'N/A') AS Brand,
        COALESCE(p.Product_Name, 'N/A') AS Product_Name,
        COALESCE(pv.SKU, 'N/A') AS SKU,
        COALESCE(CONCAT(sz.Size, ' ', sz.Size_Unit), 'N/A') AS Size,
        COALESCE(c.Color_Name, 'N/A') AS Color_Name,
        td.Quantity AS Qty_Changed,
        td.Previous_Stock,
        td.New_Stock,
        COALESCE(CONCAT(u.First_Name, ' ', u.Last_Name), 'Unknown') AS Processed_By,
        t.Activity_Type AS Activity_Type,
        IF(t.Notes LIKE '%[DAMAGED PRODUCT]%', 'YES', 'NO') AS Is_Damaged,
        t.Notes,
        t.Reference_ID AS Reference_ID,
        orig.Activity_Number AS Related_Sale_Number,
        t.is_Online AS is_Online,
        t.Rider_Name AS Rider_Name,
        s.Sale_ID AS Sale_ID,
        'TRANSACTION' AS Source
    FROM `activity` t
    LEFT JOIN users u ON t.Processed_By = u.User_ID
    LEFT JOIN activity_details td ON t.Activity_ID = td.Activity_ID
    LEFT JOIN product_variants pv ON td.Variant_ID = pv.Variant_ID
    LEFT JOIN products p ON pv.Product_ID = p.Product_ID
    LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
    LEFT JOIN colors c ON pv.Color_ID = c.Color_ID
    LEFT JOIN sales s ON t.Reference_ID = s.Sale_ID
    LEFT JOIN sales orig ON t.Reference_ID = orig.Sale_ID
    WHERE t.Activity_Type IN ('ADJUSTMENT', 'PURCHASE ORDER', 'SALE')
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
        cal.action_type AS Activity_Type,
        'NO' AS Is_Damaged,
        cal.item_details AS Notes,
        NULL AS Reference_ID,
        NULL AS Related_Sale_Number,
        'No' AS is_Online,
        NULL AS Rider_Name,
        NULL AS Sale_ID,
        'CART' AS Source
    FROM cart_action_logs cal
    LEFT JOIN users u ON cal.user_id = u.User_ID
    WHERE 1=1
";

$params = [];
$sql = "{$transactionSql} UNION ALL {$cartSql} ORDER BY Entry_Date DESC";

try {
    $stmt = $conn->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->execute();
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    echo "Success: " . count($rows) . " rows\n";
    if (count($rows) > 0) {
        echo json_encode(array_slice($rows, 0, 5), JSON_PRETTY_PRINT) . "\n";
    }
} catch (PDOException $e) {
    echo "PDO Error: " . $e->getMessage() . "\n";
    echo "SQL: " . $sql . "\n";
}
?>
