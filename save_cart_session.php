<?php
session_start();

require_once "config.php";

header('Content-Type: application/json');
no_cache_json_headers();

if (empty($_SESSION['User_id'])) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

if (!verify_app_csrf()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Invalid or missing security token.']);
    exit;
}

$db = new Database();
$conn = $db->getConnection();

// Read JSON input
$input = file_get_contents('php://input');
$data = json_decode($input, true);

if (!$data || !isset($data['action'])) {
    echo json_encode(['success' => false, 'message' => 'Invalid data']);
    exit;
}

$user_id = $_SESSION['User_id'];

try {
    if ($data['action'] === 'save') {
        $cart_data = json_encode($data['cart']);
        $discount_pct = min(100.0, max(0.0, (float)($data['discountPercentage'] ?? 0)));
        $discount_fixed = min(1000000.0, max(0.0, (float)($data['discountFixed'] ?? 0)));
        $order_type = in_array($data['orderType'] ?? '', ['walk-in', 'online'], true) ? $data['orderType'] : 'walk-in';

        // Upsert into pos_cart_sessions
        $stmt = $conn->prepare("
            INSERT INTO pos_cart_sessions (user_id, cart_data, discount_percentage, discount_fixed, order_type) 
            VALUES (:user_id, :cart_data, :discount_pct, :discount_fixed, :order_type)
            ON DUPLICATE KEY UPDATE 
            cart_data = VALUES(cart_data),
            discount_percentage = VALUES(discount_percentage),
            discount_fixed = VALUES(discount_fixed),
            order_type = VALUES(order_type)
        ");
        
        $stmt->bindParam(':user_id', $user_id);
        $stmt->bindParam(':cart_data', $cart_data);
        $stmt->bindParam(':discount_pct', $discount_pct);
        $stmt->bindParam(':discount_fixed', $discount_fixed);
        $stmt->bindParam(':order_type', $order_type);
        
        $stmt->execute();
        
        echo json_encode(['success' => true]);
    } else if ($data['action'] === 'clear') {
        $stmt = $conn->prepare("DELETE FROM pos_cart_sessions WHERE user_id = :user_id");
        $stmt->bindParam(':user_id', $user_id);
        $stmt->execute();
        
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Unknown action']);
    }
} catch (PDOException $e) {
    http_response_code(500);
    error_log('save_cart_session error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Could not save your cart session.']);
}
?>
