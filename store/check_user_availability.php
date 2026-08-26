<?php
require_once __DIR__ . '/config.php';

header('Content-Type: application/json');

$field = trim($_GET['field'] ?? '');
$value = trim($_GET['value'] ?? '');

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
} else {
    $response = ['available' => false, 'message' => 'Invalid check requested.'];
}

echo json_encode($response);
