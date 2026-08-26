<?php
session_start();
require_once "config.php";

if (!isset($_SESSION['User_id'])) {
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$db = new Database();
$conn = $db->getConnection();
$user_id = $_SESSION['User_id'];
$role = $_SESSION['Role'] ?? '';

// 1. Fetch unread count
$stmt = $conn->prepare("SELECT COUNT(*) FROM notifications WHERE ((User_ID = ? AND (Target_Role IS NULL OR Target_Role != 'CUSTOMER')) OR (User_ID IS NULL AND (Target_Role IS NULL OR Target_Role = ?))) AND Is_Read = 0");
$stmt->execute([$user_id, $role]);
$count = $stmt->fetchColumn();

// 2. Fetch latest notifications
$stmt = $conn->prepare("SELECT * FROM notifications WHERE ((User_ID = ? AND (Target_Role IS NULL OR Target_Role != 'CUSTOMER')) OR (User_ID IS NULL AND (Target_Role IS NULL OR Target_Role = ?))) ORDER BY Notification_ID DESC LIMIT 10");
$stmt->execute([$user_id, $role]);
$notifs = $stmt->fetchAll(PDO::FETCH_ASSOC);

echo json_encode([
    'count' => $count,
    'notifications' => $notifs
]);
?>