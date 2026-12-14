<?php
require_once "config.php";
no_cache_json_headers();
header('Content-Type: application/json');

$conn = require_json_auth(['ADMIN', 'CASHIER']);

$trans = trim($_GET['trans'] ?? '');
if (empty($trans)) {
    echo json_encode(['success' => false, 'error' => 'Missing transaction number']);
    exit;
}

try {
    $stmt = $conn->prepare("SELECT Sale_ID, Status FROM sales WHERE Transaction_Number = ? LIMIT 1");
    $stmt->execute([$trans]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($row) {
        echo json_encode(['success' => true, 'sale_id' => (int) $row['Sale_ID'], 'status' => $row['Status']]);
    } else {
        echo json_encode(['success' => false, 'error' => 'Not found']);
    }
} catch (PDOException $e) {
    http_response_code(500);
    error_log('lookup_sale error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Could not look up the sale.']);
}
