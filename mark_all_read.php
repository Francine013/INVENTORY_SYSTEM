<?php
session_start();
require_once "config.php";

if (!isset($_SESSION['User_id'])) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

$db = new Database();
$conn = $db->getConnection();
$user_id = $_SESSION['User_id'];
$role = $_SESSION['Role'] ?? '';

// Mark all notifications for this user/role as read
$stmt = $conn->prepare("UPDATE notifications SET Is_Read = 1 WHERE ((User_ID = ? AND (Target_Role IS NULL OR Target_Role != 'CUSTOMER')) OR (User_ID IS NULL AND (Target_Role IS NULL OR Target_Role = ?))) AND Is_Read = 0");
$stmt->execute([$user_id, $role]);

echo json_encode(['success' => true]);
?>