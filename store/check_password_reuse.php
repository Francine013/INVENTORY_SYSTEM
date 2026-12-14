<?php
// Live "new password must differ from current password" check for the
// customer forgot-password reset flow.
//
// Security: the check only runs when this browser session holds a
// forgot-password flow whose OTP is already server-side VERIFIED, so the
// endpoint cannot be used as a password oracle without access to the
// account's email inbox. The response reveals nothing except whether the
// submitted candidate matches the account's current password.
require_once __DIR__ . '/config.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false]);
    exit;
}

$pending = $_SESSION['forgot_pending'] ?? null;
if (
    !$pending || empty($pending['customer_id']) || empty($pending['email'])
    || !store_otp_require_verified($conn, 'forgot', (string) $pending['email'], (int) ($pending['otp_id'] ?? 0))
) {
    http_response_code(403);
    echo json_encode(['ok' => false]);
    exit;
}

$candidate = (string) ($_POST['password'] ?? '');
if ($candidate === '') {
    echo json_encode(['ok' => true, 'same' => false]);
    exit;
}

try {
    $stmt = $conn->prepare("SELECT Password_Hash FROM customer WHERE Customer_ID = ? LIMIT 1");
    $stmt->execute([(int) $pending['customer_id']]);
    $hash = $stmt->fetchColumn();
    $same = (!empty($hash) && password_verify($candidate, (string) $hash));
    echo json_encode(['ok' => true, 'same' => $same]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['ok' => false]);
}
exit;
