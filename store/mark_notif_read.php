<?php
session_start();
require_once __DIR__ . '/config.php';

if (!store_is_logged_in()) {
    exit;
}

$cust_id = $_SESSION['customer_id'];
$id = $_POST['id'] ?? 0;

$stmt = $conn->prepare("UPDATE notifications SET Is_Read = 1 WHERE Notification_ID = ? AND (User_ID = ? OR User_ID IS NULL) AND Target_Role = 'CUSTOMER'");
$stmt->execute([$id, $cust_id]);
?>