<?php
require_once __DIR__ . '/config.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Invalid request method.']);
    exit;
}

// if (!store_is_logged_in()) {
//     http_response_code(401);
//     echo json_encode(['success' => false, 'error' => 'Please log in to continue.']);
//     exit;
// }

$productId = intval($_POST['product_id'] ?? 0);
$variantId = !empty($_POST['variant_id']) ? intval($_POST['variant_id']) : null;
$qty = max(1, intval($_POST['qty'] ?? 1));

$validation = store_validate_product_stock_request($conn, $productId, $variantId, $qty);

if (!$validation['valid']) {
    http_response_code(422);
    echo json_encode([
        'success' => false,
        'error' => $validation['message']
    ]);
    exit;
}

echo json_encode([
    'success' => true,
    'available_stock' => (int) $validation['stock'],
    'requested_qty' => (int) $validation['requested_qty']
]);
exit;
