<?php
require_once __DIR__ . '/config.php';

header('Content-Type: application/json');

if (!store_is_logged_in()) {
    echo json_encode(['success' => false, 'error' => 'Not logged in']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Invalid request method']);
    exit;
}

$action = $_POST['action'] ?? '';
$index = isset($_POST['index']) ? $_POST['index'] : null;

if (!isset($_SESSION['cart']) || !is_array($_SESSION['cart'])) {
    echo json_encode(['success' => false, 'error' => 'Cart is currently empty']);
    exit;
}

if ($index === null || !isset($_SESSION['cart'][$index])) {
    echo json_encode(['success' => false, 'error' => 'Invalid cart item selected']);
    exit;
}

if ($action === 'remove') {
    unset($_SESSION['cart'][$index]);
    echo json_encode(['success' => true]);
    exit;
}

if ($action === 'update') {
    $qty = intval($_POST['qty'] ?? 1);
    if ($qty < 1) {
        echo json_encode(['success' => false, 'error' => 'Quantity must be at least 1. To remove, use the remove button.']);
        exit;
    }

    $productId = intval($_SESSION['cart'][$index]['product_id'] ?? 0);
    $variantId = !empty($_SESSION['cart'][$index]['variant_id']) ? intval($_SESSION['cart'][$index]['variant_id']) : null;
    $validation = store_validate_product_stock_request($conn, $productId, $variantId, $qty);

    if (!$validation['valid']) {
        if ($validation['message'] === 'This product is now Out of Stock and can no longer be added to your cart.') {
            $_SESSION['cart'][$index]['qty'] = 1;
            echo json_encode([
                'success' => true,
                'out_of_stock' => true,
                'stock' => 0,
                'message' => 'This item is currently Out of Stock and has been excluded from checkout.'
            ]);
        } else {
            $_SESSION['cart'][$index]['qty'] = max(1, (int) $validation['stock']);
            echo json_encode([
                'success' => true,
                'adjusted' => true,
                'stock' => (int) $validation['stock'],
                'message' => 'The quantity has been updated because only ' . $validation['stock'] . ' item(s) are currently available.'
            ]);
        }
        exit;
    }

    if (is_numeric($_SESSION['cart'][$index]) && !is_array($_SESSION['cart'][$index])) {
        $_SESSION['cart'][$index] = $qty;
    } else {
        $_SESSION['cart'][$index]['qty'] = $qty;
    }

    echo json_encode(['success' => true]);
    exit;
}

echo json_encode(['success' => false, 'error' => 'Unknown action provided']);
exit;
