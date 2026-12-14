<?php
require_once "config.php";
no_cache_json_headers();
header('Content-Type: application/json');

$conn = require_json_auth(['CASHIER', 'ADMIN']);

try {
    ensureRevenueDateColumns($conn);

    // ── Must stay in lockstep with the metric in dashboard.php ─────────────
    // The modal is opened from the Total Transactions (1 Month) card, so this
    // query and that metric are the same question asked twice. The card is:
    //
    //   SELECT COUNT(DISTINCT s.Sale_ID)
    //   FROM sales s
    //   WHERE COALESCE(s.Payment_Verified_At, s.Sale_Date) >= '<1st of month 00:00:00>'
    //     AND COALESCE(s.Payment_Verified_At, s.Sale_Date) <  '<tomorrow 00:00:00>'
    //     AND (
    //           (s.is_Online = 'Yes' AND <shared valid-sale predicate>)
    //        OR (s.is_Online = 'No'  AND <shared valid-sale predicate>)
    //     )
    //
    // This endpoint answers that same set as rows, one per valid sale, so the
    // number of lines listed is the number on the card.
    //
    // ── The window is a calendar month to date, not a rolling 30 days ───────
    // It runs from the 1st of the current month up to and including today. That
    // is why the end bound is tomorrow at midnight rather than the end of the
    // month: a sale cannot be booked on a future day, so the two are equivalent
    // in practice, but the explicit bound states the intended window and keeps
    // the list from growing if that ever changes.
    //
    // ── Online and Walk-In are combined, and cannot be double counted ───────
    // The two order types are one OR, not two separate counts, and this is the
    // same definition the Today's Total Revenue card uses. sales.is_Online is
    // enum('Yes','No') NOT NULL, so a row cannot satisfy both branches and every
    // qualifying sale appears exactly once. Payment-verification, voided, and
    // cancelled statuses excluded by the shared predicate are not listed.
    //
    // The window uses COALESCE(Payment_Verified_At, Sale_Date): a walk-in sale books on its own
    // Sale_Date, an online order books on the day its payment was confirmed.
    //
    // Both bounds are computed in PHP and bound as parameters rather than being
    // written as MySQL's own CURRENT_DATE, so the card and this endpoint can
    // never disagree about which month "this month" is.
    $monthStart    = date('Y-m-01 00:00:00');
    $dayAfterToday = date('Y-m-d 00:00:00', strtotime('+1 day'));

    $sql = "SELECT s.Sale_ID,
                   s.Transaction_Number,
                   s.Total,
                   s.Payment_Method,
                   s.is_Online,
                   s.Sale_Date,
                   s.Payment_Verified_At,
                   COALESCE(s.Payment_Verified_At, s.Sale_Date) AS Revenue_Date,
                   s.Status,
                   (SELECT COUNT(*)
                      FROM sales_item si
                     WHERE si.Sale_ID = s.Sale_ID) AS Item_Lines,
                   (SELECT COALESCE(SUM(si2.Quantity), 0)
                      FROM sales_item si2
                     WHERE si2.Sale_ID = s.Sale_ID) AS Total_Quantity,
                   COALESCE(
                       NULLIF(TRIM(CONCAT(COALESCE(u.First_Name, ''), ' ', COALESCE(u.Last_Name, ''))), ''),
                       NULLIF(TRIM(CONCAT(COALESCE(h.First_Name, ''), ' ', COALESCE(h.Last_Name, ''))), ''),
                       'Unknown'
                   ) AS Cashier_Name
            FROM sales s
            LEFT JOIN users u ON s.User_ID = u.User_ID
            LEFT JOIN users h ON s.Handled_By = h.User_ID
                        WHERE COALESCE(s.Payment_Verified_At, s.Sale_Date) >= ?
                            AND COALESCE(s.Payment_Verified_At, s.Sale_Date) < ?
              AND (
                    (s.is_Online = 'Yes' AND " . salesRevenueStatusFilter('s') . ")
                      OR (s.is_Online = 'No' AND " . salesRevenueStatusFilter('s') . ")
              )
            ORDER BY s.Revenue_Date DESC, s.Sale_ID DESC";

    $stmt = $conn->prepare($sql);
    $stmt->execute([$monthStart, $dayAfterToday]);

    $sales = [];
    $seen = [];
    $total = 0.0;
    $units = 0;
    $onlineCount = 0;
    $walkInCount = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        // Sale_ID is the primary key of the table being listed, so a duplicate is
        // impossible; this is the same safety net the other endpoints keep.
        $key = (string) ($row['Sale_ID'] ?? '');
        if ($key !== '' && isset($seen[$key])) {
            continue;
        }
        if ($key !== '') {
            $seen[$key] = true;
        }

        $row['Item_Lines'] = (int) $row['Item_Lines'];
        $row['Total_Quantity'] = (int) $row['Total_Quantity'];
        $sales[] = $row;
        $total += (float) $row['Total'];
        $units += $row['Total_Quantity'];
        // Split of the two order types, counted from the very rows that make up
        // the list, so the two figures always add back up to count.
        if (strtoupper(trim((string) $row['is_Online'])) === 'YES') {
            $onlineCount++;
        } else {
            $walkInCount++;
        }
    }

    echo json_encode([
        'success' => true,
        'generated_at' => date('Y-m-d H:i:s'),
        'month' => date('Y-m'),
        'month_label' => date('F Y'),
        // The exact inclusive window this list covers, so the modal and the
        // printed sheet can state which days are included rather than leaving
        // "1 Month" to be interpreted.
        'period_start' => date('Y-m-d', strtotime($monthStart)),
        'period_end' => date('Y-m-d'),
        // count is the card's number: valid sales in the calendar month to date.
        'count' => count($sales),
        'total' => $total,
        'total_units' => $units,
        // Extra context, derived from the same rows rather than a second query, so
        // the Online and Walk-In figures cannot drift apart or from count.
        'online_count' => $onlineCount,
        'walk_in_count' => $walkInCount,
        'sales' => $sales,
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    error_log('fetch_month_transactions error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Could not load transactions.']);
}
