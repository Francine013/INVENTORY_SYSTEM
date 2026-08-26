<?php
session_start();
require_once "config.php";

if (empty($_SESSION['User_id'])) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

$db = new Database();
$conn = $db->getConnection();

$sale_id = (int)($_GET['sale_id'] ?? 0);
if (!$sale_id) {
    echo json_encode(['success' => false, 'error' => 'Invalid sale ID']);
    exit;
}

try {
    // Get order + customer info
    $stmt = $conn->prepare("
        SELECT s.*, 
               c.First_Name, c.Last_Name, c.FB_Name,
               COALESCE(ca.Contact_Number, co.Delivery_Phone, c.Contact_Number) AS Contact_Number,
               COALESCE(ca.Full_Address, co.Delivery_Address, c.Delivery_Address) AS Delivery_Address
        FROM sales s
        LEFT JOIN customer_orders co ON co.Transaction_Number = s.Transaction_Number
        LEFT JOIN customer c ON s.Customer_ID = c.Customer_ID
        LEFT JOIN activity act ON (act.Activity_Number = s.Transaction_Number AND act.Activity_Type = 'SALE')
        LEFT JOIN customer_addresses ca ON act.Customer_address_ID = ca.Address_ID
        WHERE s.Sale_ID = ?
    ");
    $stmt->execute([$sale_id]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        echo json_encode(['success' => false, 'error' => 'Order not found']);
        exit;
    }

    // Get order items
    $itemsStmt = $conn->prepare("
        SELECT si.Quantity, si.Price,
               (si.Quantity * si.Price) as Subtotal,
               p.Product_Name, p.Brand,
               s.Size, co.Color_Name
        FROM sales_item si
        INNER JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        LEFT JOIN sizes s ON pv.Size_ID = s.Size_ID
        LEFT JOIN colors co ON pv.Color_ID = co.Color_ID
        WHERE si.Sale_ID = ?
    ");
    $itemsStmt->execute([$sale_id]);
    $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'success' => true,
        'order' => $order,
        'items' => $items
    ]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
?>