<?php
require_once "config.php";
no_cache_json_headers();
header('Content-Type: application/json');

$conn = require_json_auth(['INVENTORY_STAFF']);

try {
    // ── Must stay in lockstep with the metric in dashboard.php ─────────────
    // The modal is opened from the Pending PO card, so this query and that metric
    // are the same question asked twice. Both now build their WHERE from the one
    // shared fragment, pendingPurchaseOrderLineWhere(), so the two cannot drift:
    //
    //   pendingPurchaseOrderLineWhere()  ->  Status = 'PENDING'
    //
    // This endpoint answers that same set as rows, one per purchase order line
    // still awaiting receipt, so the number of lines listed is the number on the
    // card.
    //
    // ── One row per ordered line, not per PO document ───────────────────────
    // purchase_orders stores a single Variant_ID with Quantity_Ordered per row,
    // so ordering three variants of one shoe under PO_Number 'PO-0001' writes
    // three PENDING rows and the card counts three. This list therefore shows one
    // line per row, and the shared PO number is repeated down the table so the
    // grouping stays readable. Rolling the lines up per PO_Number here would
    // silently change what the card is counting.
    //
    // Supplier, product and variant lookups are LEFT JOINed: they are display
    // detail and must never drop a row the card already counted, so a missing
    // lookup row leaves the name blank instead of shrinking the list.
    $sql = "SELECT po.Purchase_Order_ID,
                   po.PO_Number,
                   po.Variant_ID,
                   po.Quantity_Ordered,
                   po.Quantity_Received,
                   po.Cost_Price,
                   po.Total_Cost,
                   po.Order_Date,
                   po.Expected_Date,
                   po.Status,
                   po.Reason,
                   po.Notes,
                   pv.SKU,
                   p.Product_ID,
                   p.Product_Name,
                   p.Brand,
                   s.Supplier_Name,
                   sz.Size,
                   sz.Size_Unit,
                   col.Color_Name
            FROM purchase_orders po
            LEFT JOIN supplier s ON po.Supplier_ID = s.Supplier_ID
            LEFT JOIN product_variants pv ON po.Variant_ID = pv.Variant_ID
            LEFT JOIN products p ON pv.Product_ID = p.Product_ID
            LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
            LEFT JOIN colors col ON pv.Color_ID = col.Color_ID
             WHERE " . pendingPurchaseOrderLineWhere('po') . "
             ORDER BY po.Order_Date ASC, po.Purchase_Order_ID ASC";

    $stmt = $conn->query($sql);

    $orders = [];
    $seen = [];
    $totalCost = 0.0;
    $totalUnits = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        // Purchase_Order_ID is the primary key of the table being listed, so a
        // duplicate is impossible; this is the same safety net the other
        // endpoints keep.
        $key = (string) ($row['Purchase_Order_ID'] ?? '');
        if ($key !== '' && isset($seen[$key])) {
            continue;
        }
        if ($key !== '') {
            $seen[$key] = true;
        }

        $row['Quantity_Ordered'] = (int) $row['Quantity_Ordered'];
        $row['Quantity_Received'] = (int) $row['Quantity_Received'];
        $orders[] = $row;
        $totalCost += (float) $row['Total_Cost'];
        $totalUnits += $row['Quantity_Ordered'];
    }

    echo json_encode([
        'success' => true,
        'generated_at' => date('Y-m-d H:i:s'),
        // count is the card's number: purchase order lines with Status = 'PENDING'.
        'count' => count($orders),
        'total_cost' => $totalCost,
        'total_units' => $totalUnits,
        'orders' => $orders,
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    error_log('fetch_pending_po error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Could not load pending purchase orders.']);
}
