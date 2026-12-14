<?php
session_start();
require_once __DIR__ . '/config.php';
store_no_cache_headers();

if (!store_is_logged_in()) {
    echo json_encode(['count' => 0, 'notifications' => []]);
    exit;
}

$cust_id = $_SESSION['customer_id'];

// Only generate the delivery confirmation prompt after 24 hours have passed since the order was DELIVERED
// and only if the customer has not already responded to that order.
try {
    // Ensure Delivered_At column exists — checked, not blindly run, so the
    // 5-second header poll does not issue ALTER on every request.
    try {
        $colCheck = $conn->query("SHOW COLUMNS FROM customer_orders LIKE 'Delivered_At'");
        if (!$colCheck->fetch()) {
            $conn->exec("ALTER TABLE customer_orders ADD COLUMN Delivered_At DATETIME DEFAULT NULL");
        }
    } catch (Exception $e) { /* column may already exist */
    }

    // Backfill (scoped to this customer only): old 'Delivered' orders get
    // Delivered_At = 48 hours ago so the 24hr reminder fires immediately.
    $conn->prepare("
        UPDATE customer_orders
        SET Delivered_At = DATE_SUB(NOW(), INTERVAL 48 HOUR)
        WHERE Status = 'Delivered'
          AND Delivered_At IS NULL
          AND Customer_ID = ?
    ")->execute([$cust_id]);

    // Cleanup (scoped to this customer only): delete stale delivery-confirmation
    // notifications for orders no longer in "Delivered" status.
    $conn->prepare("
        DELETE n FROM notifications n
        JOIN customer_orders o ON (
            n.Link LIKE CONCAT('%order_summary.php?id=', o.Order_ID, '%')
            OR n.Link LIKE CONCAT('%order_summary.php?trans=', o.Transaction_Number, '%')
        )
        WHERE n.Type = 'DELIVERY_CONFIRMATION'
          AND n.Target_Role = 'CUSTOMER'
          AND n.User_ID = ?
          AND o.Status != 'Delivered'
    ")->execute([$cust_id]);

    $checkStmt = $conn->prepare("
        SELECT o.Order_ID, o.Transaction_Number
        FROM customer_orders o
        WHERE o.Customer_ID = ?
          AND o.Status = 'Delivered'
          AND o.Delivered_At IS NOT NULL
          AND TIMESTAMPDIFF(HOUR, o.Delivered_At, NOW()) >= 24
          AND NOT EXISTS (
              SELECT 1 FROM notifications n
              WHERE n.User_ID = ?
                AND n.Target_Role = 'CUSTOMER'
                AND n.Type = 'DELIVERY_CONFIRMATION'
                AND n.Link LIKE CONCAT('%order_summary.php?id=', o.Order_ID, '%')
          )
        LIMIT 5
    ");
    $checkStmt->execute([$cust_id, $cust_id]);
    $pendingOrders = $checkStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($pendingOrders as $po) {
        $link = "order_summary.php?id=" . $po['Order_ID'];
        $msg = "Have you received your order #" . $po['Transaction_Number'] . "? Please let us know so we can complete your order.";
        $conn->prepare("INSERT INTO notifications (User_ID, Target_Role, Type, Message, Link, Is_Read) VALUES (?, 'CUSTOMER', 'DELIVERY_CONFIRMATION', ?, ?, 0)")
            ->execute([$cust_id, $msg, $link]);
    }
} catch (Exception $e) {
    // silently fail to not break notification fetch
}

// 1. Unread count
$stmt = $conn->prepare("SELECT COUNT(*) FROM notifications WHERE (User_ID = ? OR User_ID IS NULL) AND Target_Role = 'CUSTOMER' AND Is_Read = 0");
$stmt->execute([$cust_id]);
$count = (int) $stmt->fetchColumn();

// 2. Latest 30 notifications
$stmt = $conn->prepare("SELECT * FROM notifications WHERE (User_ID = ? OR User_ID IS NULL) AND Target_Role = 'CUSTOMER' ORDER BY Created_At DESC, Notification_ID DESC LIMIT 30");
$stmt->execute([$cust_id]);
$notifs = $stmt->fetchAll(PDO::FETCH_ASSOC);

echo json_encode([
    'count' => $count,
    'notifications' => $notifs
]);
?>