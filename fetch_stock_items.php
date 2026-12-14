<?php
require_once "config.php";
no_cache_json_headers();
header('Content-Type: application/json');

$conn = require_json_auth(['ADMIN', 'INVENTORY_STAFF']);

try {
    // ── Must stay in lockstep with the metric in dashboard.php ─────────────
    // The modal is opened from the Total Items in Stock card, so this query and
    // that metric are the same question asked twice. The card is:
    //
    //   SELECT COALESCE(SUM(i.Quantity_In_Stock), 0)
    //   FROM inventory i
    //   INNER JOIN product_variants pv ON i.Variant_ID = pv.Variant_ID
    //   INNER JOIN products p ON pv.Product_ID = p.Product_ID
    //   WHERE p.Status = 'ACTIVE'
    //
    // ── Why zero-quantity rows are listed ──────────────────────────────────
    // The card deliberately has no "Quantity_In_Stock > 0" predicate, so unlike
    // the Active Products card it counts every stock line of an active product.
    // Adding a > 0 filter here would be a silent behaviour change: the listed
    // lines would no longer be the lines the card adds up, and a stock-take
    // sheet built from this modal would quietly omit every out-of-stock variant
    // an employee most needs to see. Zero rows are therefore kept and the
    // returned total is computed as the plain sum of the listed quantities, so
    // the printed total is the card's number by construction.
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
            WHERE p.Status = 'ACTIVE'
            ORDER BY i.Quantity_In_Stock DESC, p.Product_Name ASC, p.Brand ASC,
                     sz.Size_ID ASC, col.Color_Name ASC, pv.Variant_ID ASC";

    $stmt = $conn->query($sql);

    $items = [];
    $seen = [];
    $totalQty = 0;
    $outOfStock = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $key = (string) ($row['Variant_ID'] ?? '');
        if ($key !== '' && isset($seen[$key])) {
            continue;
        }
        if ($key !== '') {
            $seen[$key] = true;
        }

        $row['Quantity_In_Stock'] = (int) $row['Quantity_In_Stock'];
        if ($row['Quantity_In_Stock'] === 0) {
            $outOfStock++;
        }
        $items[] = $row;
        $totalQty += $row['Quantity_In_Stock'];
    }

    echo json_encode([
        'success' => true,
        'generated_at' => date('Y-m-d H:i:s'),
        'count' => count($items),
        'total_qty' => $totalQty,
        'out_of_stock_count' => $outOfStock,
        'items' => $items,
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    error_log('fetch_stock_items error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Could not load stock items.']);
}
