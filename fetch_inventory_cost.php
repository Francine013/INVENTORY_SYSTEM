<?php
require_once "config.php";
no_cache_json_headers();
header('Content-Type: application/json');

$conn = require_json_auth(['ADMIN', 'INVENTORY_STAFF']);

try {
    // ── Must stay in lockstep with the metric in dashboard.php ─────────────
    // The modal is opened from the Total Inventory Cost card, so this query and
    // that metric are the same question asked twice. The card sums:
    //
    //   SELECT COALESCE(SUM(i.Quantity_In_Stock * p.Cost_Price), 0)
    //   FROM inventory i
    //   INNER JOIN product_variants pv ON i.Variant_ID = pv.Variant_ID
    //   INNER JOIN products p ON pv.Product_ID = p.Product_ID
    //   WHERE p.Status = 'ACTIVE'
    //
    // This endpoint returns one line per active-product stock line and sums the
    // same expression, so the printed total is the card's figure and the line
    // count below is the number of stock lines behind it.
    //
    // Category, size and colour are LEFT JOINed: display detail only, so a missing
    // lookup row leaves a blank name instead of dropping a valued line.
    $sql = "SELECT i.Variant_ID,
                   i.Quantity_In_Stock,
                   p.Product_ID,
                   p.Product_Name,
                   p.Brand,
                   p.Cost_Price,
                   c.Category_Name,
                   sz.Size,
                   sz.Size_Unit,
                   col.Color_Name,
                   pv.SKU,
                   (i.Quantity_In_Stock * p.Cost_Price) AS Line_Cost
            FROM inventory i
            INNER JOIN product_variants pv ON i.Variant_ID = pv.Variant_ID
            INNER JOIN products p ON pv.Product_ID = p.Product_ID
            LEFT JOIN category c ON p.Category_ID = c.Category_ID
            LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
            LEFT JOIN colors col ON pv.Color_ID = col.Color_ID
            WHERE p.Status = 'ACTIVE'
            ORDER BY Line_Cost DESC, p.Product_Name ASC, pv.Variant_ID ASC";

    $stmt = $conn->query($sql);

    $items = [];
    $productIds = [];
    $totalCost = 0.0;
    $totalQty = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $row['Quantity_In_Stock'] = (int) $row['Quantity_In_Stock'];
        $row['Line_Cost'] = (float) $row['Line_Cost'];
        $items[] = $row;
        $totalCost += $row['Line_Cost'];
        $totalQty += $row['Quantity_In_Stock'];
        if (!empty($row['Product_ID'])) {
            $productIds[(string) $row['Product_ID']] = true;
        }
    }

    echo json_encode([
        'success' => true,
        'generated_at' => date('Y-m-d H:i:s'),
        'count' => count($items),
        'product_count' => count($productIds),
        'total_qty' => $totalQty,
        // total_cost is the card's number.
        'total_cost' => $totalCost,
        'items' => $items,
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    error_log('fetch_inventory_cost error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Could not load inventory cost.']);
}
