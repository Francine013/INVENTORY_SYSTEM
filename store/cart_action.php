<?php
require_once __DIR__ . '/config.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Invalid request method']);
    exit;
}

store_require_csrf_json();

if (!empty($_SESSION['customer_id'])) {
    store_sync_customer_cart($conn, (int) $_SESSION['customer_id']);
}

$action = $_POST['action'] ?? '';
$index = isset($_POST['index']) ? $_POST['index'] : null;

if (!isset($_SESSION['cart']) || !is_array($_SESSION['cart'])) {
    echo json_encode(['success' => false, 'error' => 'Cart is currently empty']);
    exit;
}

$targetKey = null;
if ($index !== null) {
    if (isset($_SESSION['cart'][$index]) || array_key_exists($index, $_SESSION['cart'])) {
        $targetKey = $index;
    } else if (is_numeric($index)) {
        $intIdx = (int) $index;
        if (isset($_SESSION['cart'][$intIdx]) || array_key_exists($intIdx, $_SESSION['cart'])) {
            $targetKey = $intIdx;
        }
    }
}

if ($targetKey === null) {
    echo json_encode(['success' => false, 'error' => 'Invalid cart item selected']);
    exit;
}

if ($action === 'remove') {
    unset($_SESSION['cart'][$targetKey]);
    if (!empty($_SESSION['customer_id'])) {
        store_save_customer_cart($conn, (int) $_SESSION['customer_id'], $_SESSION['cart']);
    }
    echo json_encode(['success' => true]);
    exit;
}

if ($action === 'update') {
    $qty = intval($_POST['qty'] ?? 1);
    if ($qty < 1) {
        echo json_encode(['success' => false, 'error' => 'Quantity must be at least 1. To remove, use the remove button.']);
        exit;
    }

    $productId = intval($_SESSION['cart'][$targetKey]['product_id'] ?? 0);
    $variantId = !empty($_SESSION['cart'][$targetKey]['variant_id']) ? intval($_SESSION['cart'][$targetKey]['variant_id']) : null;

    // Validate quantity
    $qty = store_snap_b1t1_qty($conn, (int) $variantId, $qty);

    $validation = store_validate_product_stock_request($conn, $productId, $variantId, $qty);

    if (!$validation['valid']) {
        if ($validation['message'] === 'This product is now Out of Stock and can no longer be added to your cart.') {
            $_SESSION['cart'][$targetKey]['qty'] = 1;
            if (!empty($_SESSION['customer_id'])) {
                store_save_customer_cart($conn, (int) $_SESSION['customer_id'], $_SESSION['cart']);
            }
            echo json_encode([
                'success' => true,
                'out_of_stock' => true,
                'stock' => 0,
                'message' => 'This item is currently Out of Stock and has been excluded from checkout.'
            ]);
        } else {
            $_SESSION['cart'][$targetKey]['qty'] = max(1, (int) $validation['stock']);
            if (!empty($_SESSION['customer_id'])) {
                store_save_customer_cart($conn, (int) $_SESSION['customer_id'], $_SESSION['cart']);
            }
            echo json_encode([
                'success' => true,
                'adjusted' => true,
                'stock' => (int) $validation['stock'],
                'message' => 'The quantity has been updated because only ' . $validation['stock'] . ' item(s) are currently available.'
            ]);
        }
        exit;
    }

    if (is_numeric($_SESSION['cart'][$targetKey]) && !is_array($_SESSION['cart'][$targetKey])) {
        $_SESSION['cart'][$targetKey] = $qty;
    } else {
        $_SESSION['cart'][$targetKey]['qty'] = $qty;
    }

    if (!empty($_SESSION['customer_id'])) {
        store_save_customer_cart($conn, (int) $_SESSION['customer_id'], $_SESSION['cart']);
    }

    echo json_encode(['success' => true, 'qty' => $qty]);
    exit;
}

echo json_encode(['success' => false, 'error' => 'Unknown action provided']);
exit;
