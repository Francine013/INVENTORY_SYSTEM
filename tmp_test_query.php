<?php
require 'config.php';
$db = new Database();
$conn = $db->getConnection();
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$date_cond = '1=1';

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
        orig.Transaction_Number AS Related_Sale_Number,
        t.is_Online AS is_Online,
        t.Rider_Name AS Rider_Name,
        s.Sale_ID AS Sale_ID,
        'TRANSACTION' AS Source,
        si.Selling_Price,
        si.Cost_Price,
        si.Profit,
        (si.Selling_Price * ABS(td.Quantity)) AS Revenue
    FROM `activity` t
    LEFT JOIN users u ON t.Processed_By = u.User_ID
    LEFT JOIN activity_details td ON t.Activity_ID = td.Activity_ID
    LEFT JOIN product_variants pv ON td.Variant_ID = pv.Variant_ID
    LEFT JOIN products p ON pv.Product_ID = p.Product_ID
    LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
    LEFT JOIN colors c ON pv.Color_ID = c.Color_ID
    LEFT JOIN sales s ON t.Reference_ID = s.Sale_ID
    LEFT JOIN sales orig ON t.Reference_ID = orig.Sale_ID
    LEFT JOIN sales_item si ON si.Sale_ID = t.Reference_ID AND si.Variant_ID = td.Variant_ID
    WHERE ($date_cond) AND t.Activity_Type = 'SALE' ORDER BY Entry_Date DESC
";

try {
    $stmt = $conn->query($transactionSql);
    echo "Success: " . count($stmt->fetchAll()) . " rows\n";
} catch (Exception $e) {
    echo "PDO Error: " . $e->getMessage() . "\n";
}
?>