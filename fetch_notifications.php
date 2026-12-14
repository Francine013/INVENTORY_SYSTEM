<?php
require_once "config.php";
no_cache_json_headers();
header('Content-Type: application/json');

$conn = require_json_auth(['ADMIN', 'CASHIER', 'INVENTORY_STAFF']);

$user_id = $_SESSION['User_id'];
$role = $_SESSION['Role'] ?? '';

try {
    // 1. Fetch unread count
    $stmt = $conn->prepare("SELECT COUNT(*) FROM notifications WHERE ((User_ID = ? AND (Target_Role IS NULL OR Target_Role != 'CUSTOMER')) OR (User_ID IS NULL AND (Target_Role IS NULL OR Target_Role = ?))) AND Is_Read = 0");
    $stmt->execute([$user_id, $role]);
    $count = $stmt->fetchColumn();

    // 2. Fetch latest notifications
    $stmt = $conn->prepare("SELECT * FROM notifications WHERE ((User_ID = ? AND (Target_Role IS NULL OR Target_Role != 'CUSTOMER')) OR (User_ID IS NULL AND (Target_Role IS NULL OR Target_Role = ?))) ORDER BY Notification_ID DESC LIMIT 30");
    $stmt->execute([$user_id, $role]);
    $notifs = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode([
        'count' => $count,
        'notifications' => $notifs
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    error_log('fetch_notifications error: ' . $e->getMessage());
    echo json_encode(['error' => 'Could not load notifications.']);
}
?>