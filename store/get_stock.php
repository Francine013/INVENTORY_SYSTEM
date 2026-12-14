<?php
// get_stock.php — lightweight public endpoint para sa real-time stock polling
require_once __DIR__ . '/config.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

// Accept: ?product_id=X  (single product — product.php)
//         ?ids=1,2,3,...  (multiple products — products.php)

$productId = isset($_GET['product_id']) ? intval($_GET['product_id']) : 0;
$idsParam = $_GET['ids'] ?? '';

try {
    if ($productId > 0) {
        // ── Single product: return per-variant stock + total ──────────────────
        $stmt = $conn->prepare("
            SELECT pv.Variant_ID,
                   COALESCE(i.Quantity_In_Stock, 0) AS stock
            FROM product_variants pv
            LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
            WHERE pv.Product_ID = ?
        ");
        $stmt->execute([$productId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $variants = [];
        $total = 0;
        foreach ($rows as $r) {
            $q = (int) $r['stock'];
            $variants[(int) $r['Variant_ID']] = $q;
            $total += $q;
        }

        echo json_encode([
            'success' => true,
            'total' => $total,
            'variants' => $variants,
        ]);

    } elseif ($idsParam !== '') {
        // ── Multiple products: return total stock per product ─────────────────
        $ids = array_filter(array_map('intval', explode(',', $idsParam)));
        if (empty($ids)) {
            echo json_encode(['success' => true, 'products' => []]);
            exit;
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $conn->prepare("
            SELECT pv.Product_ID,
                   SUM(COALESCE(i.Quantity_In_Stock, 0)) AS total_stock
            FROM product_variants pv
            LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
            WHERE pv.Product_ID IN ($placeholders)
            GROUP BY pv.Product_ID
        ");
        $stmt->execute($ids);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $products = [];
        foreach ($rows as $r) {
            $products[(int) $r['Product_ID']] = (int) $r['total_stock'];
        }

        echo json_encode([
            'success' => true,
            'products' => $products,
        ]);

    } else {
        echo json_encode(['success' => false, 'error' => 'No product specified.']);
    }

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'DB error']);
}
