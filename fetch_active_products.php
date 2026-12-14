<?php
require_once "config.php";
no_cache_json_headers();
header('Content-Type: application/json');

$conn = require_json_auth(['ADMIN', 'INVENTORY_STAFF']);

try {
    // ── Must stay in lockstep with the metric in dashboard.php ─────────────
    // The modal is opened from the Active Products card, so this query and
    // that metric are the same question asked twice. The card is:
    //
    //   SELECT COUNT(DISTINCT i.Variant_ID)
    //   FROM inventory i
    //   INNER JOIN product_variants pv ON i.Variant_ID = pv.Variant_ID
    //   INNER JOIN products p ON pv.Product_ID = p.Product_ID
    //   WHERE i.Quantity_In_Stock > 0 AND p.Status = 'ACTIVE'
    //
    // This endpoint answers that same set as rows — one row per in-stock
    // variant belonging to an active product — so the number of lines listed
    // is the number on the card. The joins and both predicates are copied from
    // the card verbatim on purpose: the card counts DISTINCT variants, so this
    // list is a variant list (a product with three in-stock sizes contributes
    // three rows) and Product_Count below is only an extra summary of how many
    // distinct products those variants roll up to.
    //
    // Category, size and colour are LEFT JOINed: they are display detail and
    // must never drop a row the card already counted, so a missing lookup row
    // leaves the name blank instead of shrinking the list.
    $sql = "SELECT i.Variant_ID,
                   i.Quantity_In_Stock,
                   i.Last_Updated,
                   pv.SKU,
                   pv.Barcode,
                   p.Product_ID,
                   p.Product_Name,
                   p.Brand,
                   c.Category_Name,
                   sz.Size,
                   sz.Size_Unit,
                   col.Color_Name
            FROM inventory i
            INNER JOIN product_variants pv ON i.Variant_ID = pv.Variant_ID
            INNER JOIN products p ON pv.Product_ID = p.Product_ID
            LEFT JOIN category c ON p.Category_ID = c.Category_ID
            LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
            LEFT JOIN colors col ON pv.Color_ID = col.Color_ID
            WHERE i.Quantity_In_Stock > 0 AND p.Status = 'ACTIVE'
            ORDER BY p.Product_Name ASC, p.Brand ASC, sz.Size_ID ASC, col.Color_Name ASC, pv.Variant_ID ASC";

    $stmt = $conn->query($sql);

    $products = [];
    $seen = [];
    $productIds = [];
    $totalUnits = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        // The card uses COUNT(DISTINCT Variant_ID), so a variant can only be
        // listed once. inventory.Variant_ID is already UNIQUE, and every row
        // here is one inventory row, so this never actually drops anything —
        // it is the same safety net fetch_today_sales.php uses.
        $key = (string) ($row['Variant_ID'] ?? '');
        if ($key !== '' && isset($seen[$key])) {
            continue;
        }
        if ($key !== '') {
            $seen[$key] = true;
        }
        if (!empty($row['Product_ID'])) {
            $productIds[(string) $row['Product_ID']] = true;
        }

        $row['Quantity_In_Stock'] = (int) $row['Quantity_In_Stock'];
        $products[] = $row;
        $totalUnits += $row['Quantity_In_Stock'];
    }

    echo json_encode([
        'success' => true,
        'generated_at' => date('Y-m-d H:i:s'),
        // count is the card's number: distinct in-stock variants.
        'count' => count($products),
        'product_count' => count($productIds),
        'total_units' => $totalUnits,
        'products' => $products,
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    error_log('fetch_active_products error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Could not load active products.']);
}
