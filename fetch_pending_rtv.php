<?php
require_once "config.php";
no_cache_json_headers();
header('Content-Type: application/json');

$conn = require_json_auth(['INVENTORY_STAFF']);

try {
    // ── Must stay in lockstep with the metric in dashboard.php ─────────────
    // The modal is opened from the Pending RTV card, so this query and that
    // metric are the same question asked twice. The card is:
    //
    //   SELECT COUNT(*)
    //   FROM rtv_records
    //   WHERE Status IN ('PENDING', 'RIDER_ASSIGNED')
    //
    // This endpoint answers that same set as rows, one per return still awaiting
    // approval, so the number of lines listed is the number on the card.
    //
    // Pending is two states, not one: PENDING has not been dispatched to a rider
    // yet, RIDER_ASSIGNED already has one, and both are still waiting on the
    // approve/reject decision. This is exactly the definition rtv.php uses for
    // its own pending tile and its pending tab, so the card agrees with the page
    // the user is sent to from it.
    //
    // Supplier, product and variant lookups are LEFT JOINed: they are display
    // detail and must never drop a row the card already counted, so a missing
    // lookup row leaves the name blank instead of shrinking the list.
    $sql = "SELECT r.rtv_id,
                   r.Variant_ID,
                   r.Supplier_ID,
                   r.Quantity,
                   r.Reason,
                   r.Processor,
                   r.Status,
                   r.Rider_Name,
                   r.Rider_Contact,
                   r.Created_At,
                   pv.SKU,
                   p.Product_ID,
                   p.Product_Name,
                   p.Brand,
                   s.Supplier_Name,
                   sz.Size,
                   sz.Size_Unit,
                   col.Color_Name
            FROM rtv_records r
            LEFT JOIN supplier s ON r.Supplier_ID = s.Supplier_ID
            LEFT JOIN product_variants pv ON r.Variant_ID = pv.Variant_ID
            LEFT JOIN products p ON pv.Product_ID = p.Product_ID
            LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
            LEFT JOIN colors col ON pv.Color_ID = col.Color_ID
            WHERE r.Status IN ('PENDING', 'RIDER_ASSIGNED')
            ORDER BY r.Created_At ASC, r.rtv_id ASC";

    $stmt = $conn->query($sql);

    $rtvs = [];
    $seen = [];
    $totalUnits = 0;
    $awaitingApproval = 0;
    $withRider = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        // rtv_id is the primary key of the table being listed, so a duplicate is
        // impossible; this is the same safety net the other endpoints keep.
        $key = (string) ($row['rtv_id'] ?? '');
        if ($key !== '' && isset($seen[$key])) {
            continue;
        }
        if ($key !== '') {
            $seen[$key] = true;
        }

        $row['Quantity'] = (int) $row['Quantity'];
        $rtvs[] = $row;
        $totalUnits += $row['Quantity'];

        // Split of the two pending states, as extra context on the card's number.
        if (strtoupper((string) $row['Status']) === 'RIDER_ASSIGNED') {
            $withRider++;
        } else {
            $awaitingApproval++;
        }
    }

    echo json_encode([
        'success' => true,
        'generated_at' => date('Y-m-d H:i:s'),
        // count is the card's number: returns in PENDING or RIDER_ASSIGNED.
        'count' => count($rtvs),
        'total_units' => $totalUnits,
        'awaiting_dispatch_count' => $awaitingApproval,
        'rider_assigned_count' => $withRider,
        'rtvs' => $rtvs,
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    error_log('fetch_pending_rtv error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Could not load pending returns.']);
}
