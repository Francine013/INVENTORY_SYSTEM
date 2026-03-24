<?php
session_start();
require_once "config.php";

if(!isset($_SESSION['User_id'])){
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$db = new Database();
$conn = $db->getConnection();
$user_id = $_SESSION['User_id'];

// 1. Fetch unread count
$stmt = $conn->prepare("SELECT COUNT(*) FROM notifications WHERE (User_ID IS NULL OR User_ID = ?) AND Is_Read = 0");
$stmt->execute([$user_id]);
$count = $stmt->fetchColumn();

// 2. Fetch latest notifications
$stmt = $conn->prepare("SELECT * FROM notifications WHERE (User_ID IS NULL OR User_ID = ?) ORDER BY Created_At DESC LIMIT 10");
$stmt->execute([$user_id]);
$notifs = $stmt->fetchAll(PDO::FETCH_ASSOC);

echo json_encode([
    'count' => $count,
    'notifications' => $notifs
]);
?>
