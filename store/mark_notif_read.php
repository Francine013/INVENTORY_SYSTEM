<?php
session_start();
require_once __DIR__ . '/config.php';
store_no_cache_headers();

if (!store_is_logged_in()) {
    exit;
}

store_require_csrf_json();

$cust_id = $_SESSION['customer_id'];
$id = (int) ($_POST['id'] ?? 0);
if ($id <= 0) {
    echo json_encode(['success' => false, 'error' => 'Invalid notification.']);
    exit;
}

$stmt = $conn->prepare("UPDATE notifications SET Is_Read = 1 WHERE Notification_ID = ? AND (User_ID = ? OR User_ID IS NULL) AND Target_Role = 'CUSTOMER'");
$stmt->execute([$id, $cust_id]);
echo json_encode(['success' => true]);
?>