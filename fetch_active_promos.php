<?php
require_once "config.php";
no_cache_json_headers();
header('Content-Type: application/json');

$conn = require_json_auth(['ADMIN']);

try {
    // ── Must stay in lockstep with the metric in dashboard.php ─────────────
    // The modal is opened from the Active Promo card, whose value is
    // count($activePromos) where the card's own query is:
    //
    //   SELECT p.*, DATEDIFF(p.End_Date, CURDATE()) as Days_Left,
    //          COUNT(pp.Variant_ID) as Product_Count
    //   FROM promotions p
    //   LEFT JOIN promotion_products pp ON p.Promo_ID = pp.Promo_ID
    //   WHERE p.Is_Active = 1 AND CURDATE() BETWEEN p.Start_Date AND p.End_Date
    //   GROUP BY p.Promo_ID
    //   ORDER BY p.End_Date ASC
    //
    // "Active" is therefore two conditions, not one: the flag must be on AND
    // today must fall inside the start/end window. Both are kept exactly.
    //
    // The card's LEFT JOIN + GROUP BY is flattened to a correlated subquery for
    // Product_Count. It returns the same number (COUNT over the matching
    // promotion_products rows, 0 when a promotion has none, which is what
    // COUNT(pp.Variant_ID) yields on a LEFT JOIN with no match) without
    // collapsing the per-promotion columns into a group. The card query itself
    // is left untouched.
    $sql = "SELECT p.Promo_ID,
                   p.Promo_Name,
                   p.Discount_Type,
                   p.Discount_Value,
                   p.Start_Date,
                   p.End_Date,
                   DATEDIFF(p.End_Date, CURDATE()) AS Days_Left,
                   (SELECT COUNT(pp.Variant_ID)
                      FROM promotion_products pp
                     WHERE pp.Promo_ID = p.Promo_ID) AS Product_Count
            FROM promotions p
            WHERE p.Is_Active = 1 AND CURDATE() BETWEEN p.Start_Date AND p.End_Date
            ORDER BY p.End_Date ASC, p.Promo_ID ASC";

    $stmt = $conn->query($sql);

    $promos = [];
    $seen = [];
    $soonestEnd = '';
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $key = (string) ($row['Promo_ID'] ?? '');
        if ($key !== '' && isset($seen[$key])) {
            continue;
        }
        if ($key !== '') {
            $seen[$key] = true;
        }

        $row['Product_Count'] = (int) $row['Product_Count'];
        $row['Days_Left'] = (int) $row['Days_Left'];
        // Discount_Value is only meaningful for PERCENTAGE/FIXED; the card's own
        // renderer already leaves it blank for B1T1 and PROMOTIONAL_PRICE.
        $promos[] = $row;

        if ($soonestEnd === '' || strcmp((string) $row['End_Date'], $soonestEnd) < 0) {
            $soonestEnd = (string) $row['End_Date'];
        }
    }

    echo json_encode([
        'success' => true,
        'generated_at' => date('Y-m-d H:i:s'),
        'count' => count($promos),
        'soonest_end_date' => $soonestEnd,
        'promos' => $promos,
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    error_log('fetch_active_promos error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Could not load active promotions.']);
}
