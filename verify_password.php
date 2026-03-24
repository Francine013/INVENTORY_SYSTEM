<?php
session_start();
require_once 'config.php';

if (!isset($_SESSION['User_id'])) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$db = new Database();
$conn = $db->getConnection();

$data = json_decode(file_get_contents('php://input'), true);
$password = $data['password'] ?? '';
$action_type = $data['action_type'] ?? '';
$item_details = $data['item_details'] ?? '';
$user_id = $_SESSION['User_id'];

if (empty($password)) {
    echo json_encode(['success' => false, 'message' => 'Password required']);
    exit;
}

try {
    // Get user hash
    $stmt = $conn->prepare("SELECT Password_Hash FROM users WHERE User_ID = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($user && password_verify($password, $user['Password_Hash'])) {
        // Log action
        $logStmt = $conn->prepare("INSERT INTO cart_action_logs (user_id, action_type, item_details) VALUES (?, ?, ?)");
        $logStmt->execute([$user_id, $action_type, $item_details]);

        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Incorrect password']);
    }
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => 'Error: ' . $e->getMessage()]);
}
?>
