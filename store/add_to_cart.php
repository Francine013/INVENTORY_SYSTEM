<?php
require_once __DIR__ . '/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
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

$validation = store_validate_product_stock_request($conn, $pid, $variantId, $qty);
if (!$validation['valid']) {
    $_SESSION['store_msg'] = $validation['message'];
    header('Location: product.php?id=' . $pid);
    exit;
}

// add to session cart
if (empty($_SESSION['cart']) || !is_array($_SESSION['cart'])) {
    $_SESSION['cart'] = [];
}

$found = false;
foreach ($_SESSION['cart'] as $index => $item) {
    if (!is_array($item)) {
        continue;
    }

    if ((int) ($item['product_id'] ?? 0) === $pid && (int) ($item['variant_id'] ?? 0) === (int) ($variantId ?? 0)) {
        $existingQty = max(1, intval($item['qty'] ?? 1));
        $newQty = $existingQty + $qty;
        if ($newQty > $validation['stock']) {
            $_SESSION['store_msg'] = 'Unable to add item to your cart. The quantity you entered exceeds the available stock.';
            header('Location: product.php?id=' . $pid);
            exit;
        }

        $_SESSION['cart'][$index]['qty'] = $newQty;
        $found = true;
        break;
    }
}

if (!$found) {
    $_SESSION['cart'][] = [
        'product_id' => $pid,
        'variant_id' => $variantId,
        'qty' => $qty
    ];
}

$_SESSION['store_msg'] = 'Added to cart';
$_SESSION['store_msg_type'] = 'success';
if ($directCheckout) {
    header('Location: checkout.php');
    exit;
}
header('Location: product.php?id=' . $pid);
exit;
