<?php
require_once __DIR__ . '/config.php';

header('Content-Type: application/json');

$field = trim($_GET['field'] ?? '');
$value = trim($_GET['value'] ?? '');

// Anti-enumeration throttle: at most one availability check per field+value
// per 5 seconds, so this endpoint cannot be scripted to harvest accounts.
$throttleKey = 'avail_' . $field . '_' . md5(strtolower($value));
$now = time();
if (isset($_SESSION[$throttleKey]) && ($now - (int) $_SESSION[$throttleKey]) < 5) {
    http_response_code(429);
    echo json_encode(['available' => true, 'message' => 'Please wait a moment before checking again.']);
    exit;
}
$_SESSION[$throttleKey] = $now;

$response = ['available' => true, 'message' => ''];

if ($field === 'username') {
    if ($value === '') {
        echo json_encode(['available' => false, 'message' => 'Username is required.']);
        exit;
    }
    $stmt = $conn->prepare("SELECT COUNT(*) FROM customer WHERE Username = ?");
    $stmt->execute([$value]);
    if ($stmt->fetchColumn() > 0) {
        $response = ['available' => false, 'message' => 'Username is already taken.'];
    } else {
        $response = ['available' => true, 'message' => 'Username is available!'];
    }
} elseif ($field === 'email') {
    if ($value === '' || !filter_var($value, FILTER_VALIDATE_EMAIL)) {
        echo json_encode(['available' => false, 'message' => 'Please enter a valid email address.']);
        exit;
    }
    $stmt = $conn->prepare("SELECT COUNT(*) FROM customer WHERE Email = ?");
    $stmt->execute([$value]);
    if ($stmt->fetchColumn() > 0) {
        $response = ['available' => false, 'message' => 'Email address is already registered.'];
    } else {
        $response = ['available' => true, 'message' => 'Email address is available!'];
    }
} elseif ($field === 'phone') {
    $normalized = store_normalize_phone($value);
    if ($normalized === '' || !preg_match('/^09\d{9}$/', $normalized)) {
        echo json_encode(['available' => false, 'message' => 'Please enter a valid mobile number.']);
        exit;
    }
    $stmt = $conn->prepare("SELECT COUNT(*) FROM customer WHERE Contact_Number = ?");
    $stmt->execute([$normalized]);
    if ($stmt->fetchColumn() > 0) {
        $response = ['available' => false, 'message' => 'This contact number is already registered.'];
    } else {
        $response = ['available' => true, 'message' => 'Contact number is available!'];
    }
} else {
    $response = ['available' => false, 'message' => 'Invalid check requested.'];
}

echo json_encode($response);
