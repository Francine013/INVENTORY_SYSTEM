<?php
require_once "config.php";
no_cache_json_headers();
header('Content-Type: application/json');

$conn = require_json_auth(['ADMIN', 'CASHIER', 'INVENTORY_STAFF']);

// The query below reads Revenue_Date, a generated column this helper creates on
// first use. The page that renders the modal already calls it, but this endpoint
// can also be hit directly, so the dependency is declared here too.
ensureRevenueDateColumns($conn);

try {
    // ── Must stay in lockstep with the metric in dashboard.php ─────────────
    // The modal is opened from the Sold Items card, so this query and that
    // metric are the same question asked twice. The card is:
    //
    //   SELECT COALESCE(SUM(si.Quantity), 0)
    //   FROM sales_item si
    //   INNER JOIN sales s ON si.Sale_ID = s.Sale_ID
    //   WHERE DATE(s.Revenue_Date) = CURDATE() AND salesRevenueStatusFilter('s')
    //
    // Revenue_Date (COALESCE(Payment_Verified_At, Sale_Date)) and the shared
    // status filter are both required here: on their own they are what keep
    // online orders verified today inside the same set the card sums.
    //
    // This endpoint returns one line per product/variant sold rather than per
    // sales_item row, so the printed sheet reads as "what was sold today" and its
    // total_qty is the card's number exactly.
    //
    // Product, brand, category, size and colour are LEFT JOINed: they are display
    // detail and must never drop a line the card already counted, so a missing
    // lookup row leaves the name blank instead of shrinking the total.
    $sql = "SELECT si.Variant_ID,
                   p.Product_Name,
                   p.Brand,
                   c.Category_Name,
                   sz.Size,
                   sz.Size_Unit,
                   col.Color_Name,
                   pv.SKU,
                   SUM(si.Quantity) AS Quantity,
                   SUM(si.Subtotal) AS Subtotal,
                   COUNT(DISTINCT si.Sale_ID) AS Transaction_Count
            FROM sales_item si
            INNER JOIN sales s ON si.Sale_ID = s.Sale_ID
            INNER JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
            INNER JOIN products p ON pv.Product_ID = p.Product_ID
            LEFT JOIN category c ON p.Category_ID = c.Category_ID
            LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
            LEFT JOIN colors col ON pv.Color_ID = col.Color_ID
            WHERE DATE(" . salesEffectiveDateExpr('s') . ") = CURDATE()
              AND " . salesRevenueStatusFilter('s') . "
            GROUP BY si.Variant_ID, p.Product_Name, p.Brand, c.Category_Name,
                     sz.Size, sz.Size_Unit, col.Color_Name, pv.SKU
            ORDER BY Quantity DESC, p.Product_Name ASC, pv.Variant_ID ASC";

    $stmt = $conn->query($sql);

    $items = [];
    $totalQty = 0;
    $totalValue = 0.0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $row['Quantity'] = (int) $row['Quantity'];
        $row['Transaction_Count'] = (int) $row['Transaction_Count'];
        $row['Subtotal'] = (float) $row['Subtotal'];
        $items[] = $row;
        $totalQty += $row['Quantity'];
        $totalValue += $row['Subtotal'];
    }

    echo json_encode([
        'success' => true,
        'generated_at' => date('Y-m-d H:i:s'),
        'count' => count($items),
        // total_qty is the card's number: units sold across today's completed sales.
        'total_qty' => $totalQty,
        'total_value' => $totalValue,
        'items' => $items,
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    error_log('fetch_sold_items error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Could not load sold items.']);
}
