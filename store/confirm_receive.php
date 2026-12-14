<?php
session_start();
require_once __DIR__ . '/config.php';
store_no_cache_headers();

header('Content-Type: application/json');

if (!store_is_logged_in()) {
    echo json_encode(['success' => false, 'error' => 'Please log in to confirm receipt of order.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Invalid request method.']);
    exit;
}

store_require_csrf_json();

$orderId = (int) ($_POST['order_id'] ?? 0);
if ($orderId <= 0) {
    echo json_encode(['success' => false, 'error' => 'Invalid parameters.']);
    exit;
}

try {
    $cust = $_SESSION['customer_id'];

    // Verify order ownership
    $stmt = $conn->prepare("SELECT * FROM customer_orders WHERE Order_ID = ? AND Customer_ID = ?");
    $stmt->execute([$orderId, $cust]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        echo json_encode(['success' => false, 'error' => 'Order not found.']);
        exit;
    }

    $current_status = $order['Status'];
    $allowed_statuses = ['Shipped', 'Out for Delivery', 'Delivered', 'Delivery Confirmation'];

    // If already completed, return success
    if (strcasecmp($current_status, 'Completed') === 0) {
        echo json_encode(['success' => true]);
        exit;
    }

    if (!in_array($current_status, $allowed_statuses)) {
        echo json_encode(['success' => false, 'error' => 'Order cannot be marked as received in its current status: ' . htmlspecialchars($current_status)]);
        exit;
    }

    $conn->beginTransaction();

    $orderNum = $order['Transaction_Number'];

    // Retrieve corresponding Sale_ID
    $saleStmt = $conn->prepare("SELECT Sale_ID FROM sales WHERE Transaction_Number = ?");
    $saleStmt->execute([$orderNum]);
    $saleId = (int) $saleStmt->fetchColumn();

    // Update customer_orders status
    $conn->prepare("UPDATE customer_orders SET Status = 'Completed' WHERE Order_ID = ?")
        ->execute([$orderId]);

    if ($saleId > 0) {
        // Update sales status
        $conn->prepare("UPDATE sales SET Status = 'Completed' WHERE Sale_ID = ?")
            ->execute([$saleId]);

        // Update activity status
        $conn->prepare("UPDATE activity SET Status = 'Completed' WHERE Activity_Number = ?")
            ->execute([$orderNum]);
    }

    // Insert customer notification
    $msg = "Your order #$orderNum has been successfully completed. Thank you for shopping with us!";
    $notifStore = $conn->prepare("INSERT INTO notifications (User_ID, Target_Role, Type, Message) VALUES (?, 'CUSTOMER', 'ORDER_UPDATE', ?)");
    $notifStore->execute([$cust, $msg]);

    // Notify admin/cashier that the customer confirmed receipt of the order.
    $adminMsg = "✅ Delivery confirmation received: Customer confirmed receipt of order #$orderNum. Order is now marked as Completed.";
    $adminLink = $saleId > 0 ? "sale_id=$saleId" : '';
    $conn->prepare("INSERT INTO notifications (User_ID, Target_Role, Type, Message, Link) VALUES (NULL, 'ADMIN', 'DELIVERY_RECEIVED', ?, ?)")
        ->execute([$adminMsg, $adminLink]);
    $conn->prepare("INSERT INTO notifications (User_ID, Target_Role, Type, Message, Link) VALUES (NULL, 'CASHIER', 'DELIVERY_RECEIVED', ?, ?)")
        ->execute([$adminMsg, $adminLink]);

    $conn->commit();
    echo json_encode(['success' => true]);

} catch (Exception $e) {
    if ($conn->inTransaction()) {
        $conn->rollBack();
    }
    error_log('confirm_receive error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'We could not confirm receipt right now. Please try again.']);
}
