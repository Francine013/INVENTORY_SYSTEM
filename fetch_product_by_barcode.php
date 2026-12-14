<?php
require_once "config.php";
no_cache_json_headers();
header('Content-Type: application/json');

$conn = require_json_auth(['ADMIN', 'CASHIER', 'INVENTORY_STAFF']);

if (!isset($_GET['barcode'])) {
    echo json_encode(['success' => false, 'error' => 'No barcode provided']);
    exit;
}

$barcode = trim($_GET['barcode']);

try {
    if (isset($_GET['check_variant'])) {
        $productId = (int) ($_GET['product_id'] ?? 0);
        $color = trim($_GET['color'] ?? '');
        $size = trim($_GET['size'] ?? '');

        if ($productId <= 0 || $color === '' || $size === '') {
            echo json_encode(['success' => true, 'variant' => null]);
            exit;
        }

        $variantStmt = $conn->prepare("SELECT pv.Variant_ID, pv.Barcode, pv.SKU
            FROM product_variants pv
            LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
            LEFT JOIN colors co ON pv.Color_ID = co.Color_ID
            WHERE pv.Product_ID = ?
              AND LOWER(TRIM(COALESCE(sz.Size, ''))) = LOWER(TRIM(?))
              AND LOWER(TRIM(COALESCE(co.Color_Name, ''))) = LOWER(TRIM(?))
              AND COALESCE(pv.Barcode, '') <> ''
            ORDER BY pv.Variant_ID
            LIMIT 1");
        $variantStmt->execute([$productId, $size, $color]);
        echo json_encode(['success' => true, 'variant' => $variantStmt->fetch(PDO::FETCH_ASSOC) ?: null]);
        exit;
    }

    $stmt = $conn->prepare("
        SELECT 
            pv.Variant_ID, 
            pv.Product_ID,
            pv.SKU, 
            pv.Barcode,
            p.Image_Path AS Product_Image_Path,
            p.Product_Name, 
            p.Brand, 
            p.Selling_Price as Price,
            sz.Size,
            sz.Size_Unit, 
            co.Color_Name,
            cat.Category_Name,
            COALESCE(i.Quantity_In_Stock, 0) as Stock
        FROM product_variants pv
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        INNER JOIN category cat ON p.Category_ID = cat.Category_ID
        LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
        LEFT JOIN colors co ON pv.Color_ID = co.Color_ID
        LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
        WHERE pv.Barcode = ? AND p.Status = 'ACTIVE'
        LIMIT 1
    ");
    $stmt->execute([$barcode]);
    $product = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($product) {
        if ($product['Stock'] > 0) {
            echo json_encode(['success' => true, 'product' => $product]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Product is out of stock.', 'product' => $product]);
        }
    } else {
        echo json_encode(['success' => false, 'error' => 'Barcode not found.']);
    }
} catch (PDOException $e) {
    http_response_code(500);
    error_log('fetch_product_by_barcode error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Could not look up the product.']);
}
?>