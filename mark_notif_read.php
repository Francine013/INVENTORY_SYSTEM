<?php
session_start();
require_once "config.php";

if (!isset($_SESSION['User_id']) || !isset($_POST['id'])) {
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$db = new Database();
$conn = $db->getConnection();
$notif_id = $_POST['id'];
$user_id = $_SESSION['User_id'];
$role = $_SESSION['Role'] ?? '';

$stmt = $conn->prepare("UPDATE notifications SET Is_Read = 1 WHERE Notification_ID = ? AND ((User_ID = ? AND (Target_Role IS NULL OR Target_Role != 'CUSTOMER')) OR (User_ID IS NULL AND (Target_Role IS NULL OR Target_Role = ?)))");
$stmt->execute([$notif_id, $user_id, $role]);

echo json_encode(['success' => true]);
?>