<?php
require_once __DIR__ . '/config.php';

header('Content-Type: text/plain');

$trans = 'TRANS-20260809-0003';

// 1. Check the order details
$stmt = $conn->prepare("SELECT Order_ID, Customer_ID, Status, Delivered_At, Transaction_Number FROM customer_orders WHERE Transaction_Number = ?");
$stmt->execute([$trans]);
$order = $stmt->fetch(PDO::FETCH_ASSOC);

echo "=== ORDER DETAILS ===\n";
print_r($order);

if (!$order) {
    echo "ORDER NOT FOUND IN customer_orders!\n";
    exit;
}

$orderId = $order['Order_ID'];
$custId = $order['Customer_ID'];

// 2. Hours since Delivered_At
if ($order['Delivered_At']) {
    $stmt2 = $conn->prepare("SELECT TIMESTAMPDIFF(HOUR, Delivered_At, NOW()) as hours_since FROM customer_orders WHERE Order_ID = ?");
    $stmt2->execute([$orderId]);
    $hrs = $stmt2->fetchColumn();
    echo "\nHours since Delivered_At: $hrs\n";
} else {
    echo "\nDelivered_At is still NULL!\n";
}

// 3. Check for existing DELIVERY_CONFIRMATION notification
$stmt3 = $conn->prepare("SELECT * FROM notifications WHERE User_ID = ? AND Target_Role = 'CUSTOMER' AND Type = 'DELIVERY_CONFIRMATION' AND Link LIKE ?");
$stmt3->execute([$custId, '%id=' . $orderId . '%']);
$existing = $stmt3->fetchAll(PDO::FETCH_ASSOC);

echo "\n=== EXISTING DELIVERY_CONFIRMATION NOTIFICATIONS ===\n";
print_r($existing);

// 4. Manually trigger the insert
echo "\n=== MANUALLY INSERT NOTIFICATION ===\n";
$msg = "Have you received your order #$trans? Please let us know so we can complete your order.";
$link = "order_summary.php?id=" . $orderId;
try {
    $conn->prepare("INSERT INTO notifications (User_ID, Target_Role, Type, Message, Link, Is_Read) VALUES (?, 'CUSTOMER', 'DELIVERY_CONFIRMATION', ?, ?, 0)")
        ->execute([$custId, $msg, $link]);
    echo "Notification inserted! Notification_ID: " . $conn->lastInsertId() . "\n";
} catch (Exception $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
}
?>