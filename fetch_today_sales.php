<?php
require_once "config.php";
no_cache_json_headers();
header('Content-Type: application/json');

$conn = require_json_auth(['ADMIN', 'CASHIER', 'INVENTORY_STAFF']);

try {
    ensureRevenueDateColumns($conn);

    // ── Which sales belong to today's revenue? ─────────────────────────────
    // Revenue_Date = COALESCE(Payment_Verified_At, Sale_Date), so:
    //   • regular/in-store sales land on the day they were recorded (Sale_Date)
    //   • online orders land on the day their payment was confirmed
    //     (Payment_Verified_At) — never on the day the order was placed
    // The day expression is written as that COALESCE rather than relying on the
    // Revenue_Date column, so this endpoint cannot drift away from the metric.
    //
    // ── Must stay in lockstep with the metric in dashboard.php ─────────────
    // The modal is opened from the Today's Total Sales Revenue card, so the rows
    // here and the amount in the card are the same question asked twice. The
    // card and this endpoint both include qualifying online sales and completed
    // walk-in sales, and exclude exchange adjustments:
    //
    //   is_Online = 'Yes' → the shared revenue-recognition predicate
    //   is_Online = 'No'  → Status = 'COMPLETED' outright
    //
    // The two branches are keyed on the Yes/No enum, which is NOT NULL, so no row
    // can satisfy both and a sale still appears exactly once — that is what keeps
    // the modal's running total equal to the card's number. Online orders keep the
    // shared predicate unchanged; walk-ins require a genuinely completed sale
    // rather than merely "not voided/cancelled", which is what a completion
    // requirement actually means for in-store revenue.
    //
    $sql = "SELECT s.Sale_ID,
                   s.Transaction_Number,
                   s.Subtotal,
                   s.Total,
                   s.Payment_Method,
                   s.Sale_Date,
                   s.Payment_Verified_At,
                   s.Revenue_Date,
                   s.Status,
                   s.is_Online,
                   COALESCE(
                       NULLIF(TRIM(CONCAT(COALESCE(u.First_Name, ''), ' ', COALESCE(u.Last_Name, ''))), ''),
                       NULLIF(TRIM(CONCAT(COALESCE(h.First_Name, ''), ' ', COALESCE(h.Last_Name, ''))), ''),
                       'Unknown'
                   ) AS Cashier_Name
            FROM sales s
            LEFT JOIN users u ON s.User_ID = u.User_ID
            LEFT JOIN users h ON s.Handled_By = h.User_ID
             WHERE DATE(COALESCE(s.Payment_Verified_At, s.Sale_Date)) = CURDATE()
               AND (
                    (s.is_Online = 'Yes' AND " . salesRevenueStatusFilter('s') . ")
                    OR (s.is_Online = 'No' AND s.Status = 'COMPLETED')
               )
             ORDER BY s.Revenue_Date DESC, s.Sale_ID DESC";

    $stmt = $conn->query($sql);

    $sales = [];
    $seen = [];
    $total = 0.0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $key = isset($row['Sale_ID']) && $row['Sale_ID'] !== null
            ? (string) $row['Sale_ID']
            : (string) ($row['Transaction_Number'] ?? '');

        if ($key !== '' && isset($seen[$key])) {
            continue; // safety net: never list the same sale twice
        }
        if ($key !== '') {
            $seen[$key] = true;
        }

        $sales[] = $row;
        $total += (float) $row['Total'];
    }

    echo json_encode([
        'success' => true,
        'generated_at' => date('Y-m-d H:i:s'),
        'count' => count($sales),
        'total' => $total,
        'sales' => $sales,
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    error_log('fetch_today_sales error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Could not load sales data.']);
}
