<?php
session_start();
require_once "config.php";

if(!isset($_SESSION['User_id']) || !isset($_POST['id'])){
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$db = new Database();
$conn = $db->getConnection();
$notif_id = $_POST['id'];

$stmt = $conn->prepare("UPDATE notifications SET Is_Read = 1 WHERE Notification_ID = ? AND (User_ID IS NULL OR User_ID = ?)");
$stmt->execute([$notif_id, $_SESSION['User_id']]);

echo json_encode(['success' => true]);
?>
