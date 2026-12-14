<?php
session_start();
date_default_timezone_set('Asia/Manila');

require_once "config.php";

header('Content-Type: application/json');
no_cache_json_headers();

// Check if user is logged in
if (empty($_SESSION['User_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Not authenticated']);
    exit;
}

if (!verify_app_csrf()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Invalid or missing security token.']);
    exit;
}

$db = new Database();
$conn = $db->getConnection();

$User_id = $_SESSION['User_id'];

// Rate limit: max 10 verification attempts per 5-minute window per session.
$now = time();
if (empty($_SESSION['pw_verify_window']) || ($now - (int) $_SESSION['pw_verify_window']) > 300) {
    $_SESSION['pw_verify_window'] = $now;
    $_SESSION['pw_verify_count'] = 0;
}
if ((int) ($_SESSION['pw_verify_count'] ?? 0) >= 10) {
    http_response_code(429);
    echo json_encode(['success' => false, 'message' => 'Too many attempts. Please wait a few minutes before trying again.']);
    exit;
}
$_SESSION['pw_verify_count'] = (int) ($_SESSION['pw_verify_count'] ?? 0) + 1;

// Get the POST data (JSON or form)
$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = $_POST;
}

$action_type = $input['action_type'] ?? $_POST['action_type'] ?? $_REQUEST['action_type'] ?? 'UNKNOWN';
$item_details = $input['item_details'] ?? $_POST['item_details'] ?? $_REQUEST['item_details'] ?? '';
$provided_password = $input['password'] ?? '';

if (empty($provided_password)) {
    echo json_encode(['success' => false, 'message' => 'Password is required']);
    exit;
}

try {
    // Get the user's password hash from database (using correct column name: Password_Hash)
    $stmt = $conn->prepare("SELECT Password_Hash FROM users WHERE User_id = ?");
    $stmt->execute([$User_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        echo json_encode(['success' => false, 'message' => 'User not found']);
        exit;
    }

    // Verify password against the hash
    if (password_verify($provided_password, $user['Password_Hash'])) {
        // Successful verification resets the attempt counter.
        $_SESSION['pw_verify_count'] = 0;

        // Log all password-confirmed actions for audit history
        if ($action_type !== 'UNKNOWN') {
            log_cart_action($conn, $User_id, $action_type, $item_details);
        }

        echo json_encode([
            'success' => true,
            'message' => 'Password verified',
            'action_type' => $action_type,
            'item_details' => $item_details
        ]);
    } else {
        // Password is incorrect
        echo json_encode(['success' => false, 'message' => 'Incorrect password']);
    }
} catch (Exception $e) {
    http_response_code(500);
    error_log('verify_password error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'Could not verify your password right now. Please try again.']);
}
?>
