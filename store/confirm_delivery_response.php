<?php
session_start();
require_once __DIR__ . '/config.php';
store_no_cache_headers();

header('Content-Type: application/json');

if (!store_is_logged_in()) {
    echo json_encode(['success' => false, 'error' => 'Please log in.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Invalid request method.']);
    exit;
}

store_require_csrf_json();

$orderId = (int) ($_POST['order_id'] ?? 0);
$response = trim(strtolower($_POST['response'] ?? '')); // 'yes' or 'no'

if ($orderId <= 0 || !in_array($response, ['yes', 'no'])) {
    echo json_encode(['success' => false, 'error' => 'Invalid parameters.']);
    exit;
}

try {
    $cust = $_SESSION['customer_id'];

    // Verify ownership and current status
    $stmt = $conn->prepare("SELECT * FROM customer_orders WHERE Order_ID = ? AND Customer_ID = ?");
    $stmt->execute([$orderId, $cust]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        echo json_encode(['success' => false, 'error' => 'Order not found.']);
        exit;
    }

    $allowedForConfirm = ['Out for Delivery', 'Delivered', 'Delivery Confirmation'];
    if (!in_array($order['Status'], $allowedForConfirm)) {
        echo json_encode(['success' => false, 'error' => 'This order cannot be confirmed at this stage.']);
        exit;
    }

    $orderNum = $order['Transaction_Number'];

    // Get sale_id for multi-table update
    $saleStmt = $conn->prepare("SELECT Sale_ID FROM sales WHERE Transaction_Number = ?");
    $saleStmt->execute([$orderNum]);
    $saleId = (int) $saleStmt->fetchColumn();

    $conn->beginTransaction();

    if ($response === 'yes') {
        // Mark order as Completed
        $conn->prepare("UPDATE customer_orders SET Status = 'Completed' WHERE Order_ID = ?")->execute([$orderId]);
        if ($saleId > 0) {
            $conn->prepare("UPDATE sales SET Status = 'Completed' WHERE Sale_ID = ?")->execute([$saleId]);
            $conn->prepare("UPDATE activity SET Status = 'Completed' WHERE Activity_Number = ?")->execute([$orderNum]);
        }

        $link = "order_summary.php?id=" . $orderId;
        $msg = "Your order #$orderNum has been successfully completed. Thank you for shopping with us! You can now leave a review on your purchased items.";
        $conn->prepare("INSERT INTO notifications (User_ID, Target_Role, Type, Message, Link) VALUES (?, 'CUSTOMER', 'ORDER_UPDATE', ?, ?)")
            ->execute([$cust, $msg, $link]);

        // Notify admin/cashier that the customer confirmed receipt of the order.
        $adminMsg = "✅ Delivery confirmation received: Customer confirmed receipt of order #$orderNum. Order is now marked as Completed.";
        $adminLink = $saleId > 0 ? "sale_id=$saleId" : '';
        $conn->prepare("INSERT INTO notifications (User_ID, Target_Role, Type, Message, Link) VALUES (NULL, 'ADMIN', 'DELIVERY_RECEIVED', ?, ?)")
            ->execute([$adminMsg, $adminLink]);
        $conn->prepare("INSERT INTO notifications (User_ID, Target_Role, Type, Message, Link) VALUES (NULL, 'CASHIER', 'DELIVERY_RECEIVED', ?, ?)")
            ->execute([$adminMsg, $adminLink]);

        // Mark the delivery confirmation notification as read (if exists)
        $conn->prepare("UPDATE notifications SET Is_Read = 1 WHERE User_ID = ? AND Type = 'DELIVERY_CONFIRMATION' AND Link LIKE ?")
            ->execute([$cust, '%id=' . $orderId . '%']);

        $conn->commit();
        echo json_encode(['success' => true, 'redirect' => 'order_summary.php?id=' . $orderId]);

    } else {
        // Mark as a pending delivery confirmation state for admin dashboard clarity.
        $conn->prepare("UPDATE customer_orders SET Status = 'Delivery Confirmation Pending' WHERE Order_ID = ?")->execute([$orderId]);
        if ($saleId > 0) {
            $conn->prepare("UPDATE sales SET Status = 'Delivery Confirmation Pending' WHERE Sale_ID = ?")->execute([$saleId]);
            $conn->prepare("UPDATE activity SET Status = 'Delivery Confirmation Pending' WHERE Activity_Number = ?")->execute([$orderNum]);
        }

        $link = "order_summary.php?id=" . $orderId;

        // Customer reassurance notification
        $custMsg = "We're sorry to hear that you haven't received your order #$orderNum yet. Your response has been recorded and our staff will contact you to verify your concern.";
        $conn->prepare("INSERT INTO notifications (User_ID, Target_Role, Type, Message, Link) VALUES (?, 'CUSTOMER', 'ORDER_UPDATE', ?, ?)")
            ->execute([$cust, $custMsg, $link]);

        // Notify Admin/Cashier in main inventory system
        $adminMsg = "⚠️ Delivery Confirmation Pending: Order #$orderNum — Customer has not yet confirmed receipt of the order. Please verify delivery with the customer and rider.";
        $adminLink = $saleId > 0 ? "sale_id=$saleId" : '';
        $conn->prepare("INSERT INTO notifications (User_ID, Target_Role, Type, Message, Link) VALUES (NULL, 'ADMIN', 'DELIVERY_CONCERN', ?, ?)")
            ->execute([$adminMsg, $adminLink]);
        $conn->prepare("INSERT INTO notifications (User_ID, Target_Role, Type, Message, Link) VALUES (NULL, 'CASHIER', 'DELIVERY_CONCERN', ?, ?)")
            ->execute([$adminMsg, $adminLink]);

        // Mark the delivery confirmation notification as read for this order
        $conn->prepare("UPDATE notifications SET Is_Read = 1 WHERE User_ID = ? AND Type = 'DELIVERY_CONFIRMATION' AND Link LIKE ?")
            ->execute([$cust, '%id=' . $orderId . '%']);

        $conn->commit();
        echo json_encode(['success' => true, 'message' => 'Your response has been recorded. Our staff will contact you shortly.']);
    }

} catch (Exception $e) {
    if (isset($conn) && $conn->inTransaction())
        $conn->rollBack();
    error_log('confirm_delivery_response error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'We could not record your response. Please try again.']);
}
