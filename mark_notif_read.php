<?php
session_start();
require_once "config.php";
no_cache_json_headers();

if (!isset($_SESSION['User_id']) || !isset($_POST['id'])) {
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

if (!verify_app_csrf()) {
    http_response_code(403);
    echo json_encode(['error' => 'Invalid or missing security token.']);
    exit;
}

$db = new Database();
$conn = $db->getConnection();
$notif_id = (int) $_POST['id'];
$user_id = $_SESSION['User_id'];
$role = $_SESSION['Role'] ?? '';

$stmt = $conn->prepare("UPDATE notifications SET Is_Read = 1 WHERE Notification_ID = ? AND ((User_ID = ? AND (Target_Role IS NULL OR Target_Role != 'CUSTOMER')) OR (User_ID IS NULL AND (Target_Role IS NULL OR Target_Role = ?)))");
$stmt->execute([$notif_id, $user_id, $role]);

echo json_encode(['success' => true]);
?>