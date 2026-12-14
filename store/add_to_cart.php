<?php
require_once __DIR__ . '/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

if (!store_verify_csrf()) {
    $pid = intval($_POST['product_id'] ?? 0);
    $_SESSION['store_msg'] = 'Your session expired. Please try again.';
    $_SESSION['store_msg_type'] = 'error';
    header('Location: ' . ($pid > 0 ? 'product.php?id=' . $pid : 'products.php'));
    exit;
}

$pid = intval($_POST['product_id'] ?? 0);
$qty = max(1, intval($_POST['qty'] ?? 1));
$variantId = !empty($_POST['variant_id']) ? intval($_POST['variant_id']) : null;
$directCheckout = !empty($_POST['direct_checkout']) || !empty($_POST['checkout_now']);

// require login per spec
// if (!store_is_logged_in()) {
//     $ret = 'product.php?id=' . $pid;
//     header('Location: login.php?return_to=' . urlencode($ret)); exit;
// }

$variantStmt = $conn->prepare("SELECT pv.Variant_ID
FROM product_variants pv
WHERE pv.Product_ID = ?");
$variantStmt->execute([$pid]);
$variantRows = $variantStmt->fetchAll(PDO::FETCH_ASSOC);

if (!empty($variantRows)) {
    $variantIds = array_map(function ($row) {
        return (int) $row['Variant_ID'];
    }, $variantRows);

    if (empty($variantId) || !in_array($variantId, $variantIds, true)) {
        $_SESSION['store_msg'] = 'Please select a variant before adding this item to cart.';
        header('Location: product.php?id=' . $pid);
        exit;
    }
}

// One item added per action; B1T1 applies across qualifying items of the same parent product
$qty = store_snap_b1t1_qty($conn, (int) $variantId, $qty);

$validation = store_validate_product_stock_request($conn, $pid, $variantId, $qty);
if (!$validation['valid']) {
    $_SESSION['store_msg'] = $validation['message'];
    header('Location: product.php?id=' . $pid);
    exit;
}

// Buy Now (direct checkout): checkout ONLY the selected product/variant and
// quantity. Do NOT add to or merge with the existing cart.
if ($directCheckout) {
    $_SESSION['buy_now'] = [
        'product_id' => $pid,
        'variant_id' => $variantId,
        'qty' => $qty
    ];
    header('Location: checkout.php?buy_now=1');
    exit;
}

// add to session cart (server cart is the source of truth for logged-in customers)
if (!empty($_SESSION['customer_id'])) {
    store_sync_customer_cart($conn, (int) $_SESSION['customer_id']);
}
if (empty($_SESSION['cart']) || !is_array($_SESSION['cart'])) {
    $_SESSION['cart'] = [];
}

$found = false;
$targetIndex = null;
foreach ($_SESSION['cart'] as $index => $item) {
    if (!is_array($item)) {
        continue;
    }

    if ((int) ($item['product_id'] ?? 0) === $pid && (int) ($item['variant_id'] ?? 0) === (int) ($variantId ?? 0)) {
        $existingQty = max(1, intval($item['qty'] ?? 1));
        $newQty = $existingQty + $qty;
        $newQty = store_snap_b1t1_qty($conn, (int) $variantId, $newQty);
        if ($newQty > $validation['stock']) {
            $_SESSION['store_msg'] = 'Unable to add item to your cart. The quantity you entered exceeds the available stock.';
            header('Location: product.php?id=' . $pid);
            exit;
        }

        $_SESSION['cart'][$index]['qty'] = $newQty;
        $found = true;
        $targetIndex = $index;
        break;
    }
}

if (!$found) {
    $_SESSION['cart'][] = [
        'product_id' => $pid,
        'variant_id' => $variantId,
        'qty' => $qty
    ];
    $targetIndex = array_key_last($_SESSION['cart']);
}

if (!empty($_SESSION['customer_id'])) {
    store_save_customer_cart($conn, (int) $_SESSION['customer_id'], $_SESSION['cart']);
}

$_SESSION['store_msg'] = 'Added to cart';
$_SESSION['store_msg_type'] = 'success';
header('Location: product.php?id=' . $pid);
exit;
