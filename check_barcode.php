<?php
require_once 'config.php';
no_cache_json_headers();
header('Content-Type: application/json');

$conn = require_json_auth(['ADMIN', 'CASHIER', 'INVENTORY_STAFF']);

$barcode = trim($_GET['barcode'] ?? '');
if (empty($barcode)) {
    echo json_encode(['found' => false]);
    exit;
}

try {
    $stmt = $conn->prepare("
        SELECT pv.Variant_ID, pv.SKU, pv.Barcode, pv.Image, 
               COALESCE(
                   (SELECT act.Supplier_ID FROM activity_details ad JOIN activity act ON ad.Activity_ID = act.Activity_ID WHERE ad.Variant_ID = pv.Variant_ID AND act.Supplier_ID IS NOT NULL AND act.Supplier_ID > 0 ORDER BY act.Activity_ID DESC LIMIT 1),
                   (SELECT po.Supplier_ID FROM purchase_orders po WHERE po.Variant_ID = pv.Variant_ID ORDER BY po.Purchase_Order_ID DESC LIMIT 1)
               ) AS Supplier_ID,
               pv.Size_ID, pv.Color_ID,
               s.Size, col.Color_Name,
               p.Product_ID, p.Product_Name, p.Brand, p.Category_ID,
               p.Cost_Price, p.Selling_Price, p.Image_Path,
               cat.Category_Name,
               COALESCE(
                   (SELECT sup.Supplier_Name FROM activity_details ad JOIN activity act ON ad.Activity_ID = act.Activity_ID JOIN supplier sup ON act.Supplier_ID = sup.Supplier_ID WHERE ad.Variant_ID = pv.Variant_ID AND act.Supplier_ID IS NOT NULL AND act.Supplier_ID > 0 ORDER BY act.Activity_ID DESC LIMIT 1),
                   (SELECT s2.Supplier_Name FROM purchase_orders po2 JOIN supplier s2 ON po2.Supplier_ID = s2.Supplier_ID WHERE po2.Variant_ID = pv.Variant_ID ORDER BY po2.Purchase_Order_ID DESC LIMIT 1),
                   'None / Unassigned'
               ) AS Supplier_Name,
               COALESCE(i.Quantity_In_Stock, 0) AS Current_Stock
        FROM product_variants pv
        JOIN products p ON pv.Product_ID = p.Product_ID
        JOIN sizes s ON pv.Size_ID = s.Size_ID
        JOIN colors col ON pv.Color_ID = col.Color_ID
        JOIN category cat ON p.Category_ID = cat.Category_ID
        LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
        WHERE pv.Barcode = ?
        LIMIT 1
    ");
    $stmt->execute([$barcode]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($row) {
        echo json_encode(['found' => true, 'data' => $row]);
    } else {
        echo json_encode(['found' => false]);
    }
} catch (PDOException $e) {
    http_response_code(500);
    error_log('check_barcode error: ' . $e->getMessage());
    echo json_encode(['found' => false, 'error' => 'Could not look up the barcode.']);
}
