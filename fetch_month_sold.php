<?php
require_once "config.php";
no_cache_json_headers();
header('Content-Type: application/json');

$conn = require_json_auth(['CASHIER', 'ADMIN']);

try {
    ensureRevenueDateColumns($conn);

    // ── Must stay in lockstep with the metric in dashboard.php ─────────────
    // The modal is opened from the Total Sold (1 Month) card, so this query and
    // that metric are the same question asked twice. The card is:
    //
    //   SELECT COALESCE(SUM(si.Quantity), 0)
    //   FROM sales_item si
    //   INNER JOIN sales s ON si.Sale_ID = s.Sale_ID
    //   WHERE COALESCE(s.Payment_Verified_At, s.Sale_Date) >= '<1st of month 00:00:00>'
    //     AND COALESCE(s.Payment_Verified_At, s.Sale_Date) <  '<tomorrow 00:00:00>'
    //     AND (
    //           (s.is_Online = 'Yes' AND <shared valid-sale predicate>)
    //        OR (s.is_Online = 'No'  AND <shared valid-sale predicate>)
    //     )
    //
    // This endpoint answers that same set as rows, one per sold line, so the
    // quantities listed add up to the card's number by construction.
    //
    // ── The window is a calendar month to date, not a rolling 30 days ───────
    // It runs from the 1st of the current month up to and including today.
    //
    // ── Online and Walk-In are combined, and cannot be double counted ───────
    // The two order types are one OR, not two separate counts, and this is the
    // same definition the Today's Total Revenue and Total Transactions cards
    // use. sales.is_Online is enum('Yes','No') NOT NULL, so a row cannot satisfy
    // both branches and every qualifying sale's lines appear exactly once. The
    // INNER JOIN to sales is likewise one row per sales_item row, so joining the
    // two order types together cannot replicate a line.
    //
    // ── Why sales_item.Status is deliberately not filtered ───────────────────
    // "Sold" here means units on valid sales. Adding a
    // sales_item.Status = 'SOLD' filter would quietly subtract returned or
    // voided lines from the listed rows and make the printed total disagree with
    // the card, so the status column is carried through to the table instead so
    // the cashier can see a per-line status where one exists.
    //
    // ── Why the product joins are all LEFT ────────────────────────────────────
    // The card sums sales_item.Quantity with no product join at all, so it counts
    // every line on a valid sale. These joins exist only to label each line, and
    // every one of them targets a PRIMARY KEY (product_variants.Variant_ID,
    // products.Product_ID, category.Category_ID, sizes.Size_ID, colors.Color_ID),
    // so none can duplicate a line and inflate the sum.
    //
    // They must also not *drop* a line. sales_item has no foreign key on
    // Variant_ID, and product_variants has none on Product_ID, so a variant or
    // product deleted after the sale was recorded would leave an orphan line.
    // An INNER JOIN would silently hide those units here while the card still
    // counted them, which is exactly the mismatch this list exists to rule out.
    // LEFT JOINs keep every line the card counts; the affected columns simply
    // render as "-".
    $monthStart    = date('Y-m-01 00:00:00');
    $dayAfterToday = date('Y-m-d 00:00:00', strtotime('+1 day'));

    $sql = "SELECT si.Item_ID,
                   si.Sale_ID,
                   si.Variant_ID,
                   si.Quantity,
                   si.Price,
                   si.Status AS Item_Status,
                   s.Transaction_Number,
                   COALESCE(s.Payment_Verified_At, s.Sale_Date) AS Revenue_Date,
                   s.Sale_Date,
                   s.Payment_Verified_At,
                   -- Order type and status are carried per line so the modal and
                   -- the printed sheet can show which branch of the valid-sale
                   -- predicate each line qualified through, rather than leaving
                   -- the cashier to infer it.
                   s.is_Online,
                   s.Status AS Sale_Status,
                   pv.SKU,
                   p.Product_ID,
                   p.Product_Name,
                   p.Brand,
                   c.Category_Name,
                   sz.Size,
                   sz.Size_Unit,
                   col.Color_Name
             FROM sales_item si
             INNER JOIN sales s ON si.Sale_ID = s.Sale_ID
             LEFT JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
             LEFT JOIN products p ON pv.Product_ID = p.Product_ID
             LEFT JOIN category c ON p.Category_ID = c.Category_ID
             LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
             LEFT JOIN colors col ON pv.Color_ID = col.Color_ID
                        WHERE COALESCE(s.Payment_Verified_At, s.Sale_Date) >= ?
                            AND COALESCE(s.Payment_Verified_At, s.Sale_Date) < ?
              AND (
                    (s.is_Online = 'Yes' AND " . salesRevenueStatusFilter('s') . ")
                      OR (s.is_Online = 'No' AND " . salesRevenueStatusFilter('s') . ")
              )
            ORDER BY s.Revenue_Date DESC, s.Sale_ID DESC, p.Product_Name ASC, si.Item_ID ASC";

    $stmt = $conn->prepare($sql);
    $stmt->execute([$monthStart, $dayAfterToday]);

    $items = [];
    $seen = [];
    $saleIds = [];
    $totalUnits = 0;
    $onlineUnits = 0;
    $walkInUnits = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        // Item_ID is the primary key of the table being listed, so a duplicate is
        // impossible; this is the same safety net the other endpoints keep.
        $key = (string) ($row['Item_ID'] ?? '');
        if ($key !== '' && isset($seen[$key])) {
            continue;
        }
        if ($key !== '') {
            $seen[$key] = true;
        }

        $row['Quantity'] = (int) $row['Quantity'];
        $items[] = $row;
        $totalUnits += $row['Quantity'];
        if ($row['Sale_ID'] !== null) {
            $saleIds[(string) $row['Sale_ID']] = true;
        }
        // Split of the two order types, taken from the very rows that make up the
        // total, so the two figures always add back up to it.
        if (strtoupper(trim((string) $row['is_Online'])) === 'YES') {
            $onlineUnits += $row['Quantity'];
        } else {
            $walkInUnits += $row['Quantity'];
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
        'count' => count($items),
        // total_units is the card's number: the card sums Quantity over exactly
        // these rows, so the listed quantities and the printed total are the card
        // by construction.
        'total_units' => $totalUnits,
        // Extra context, all derived from the same rows rather than a second query,
        // so none of it can drift from the total above.
        'transaction_count' => count($saleIds),
        'online_units' => $onlineUnits,
        'walk_in_units' => $walkInUnits,
        'items' => $items,
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    error_log('fetch_month_sold error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Could not load sold items.']);
}
