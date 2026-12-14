<?php
session_start();
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");
header("Expires: 0");
if (!isset($_SESSION['User_id'])) {
    header("Location: login.php");
    exit;
}


require_once "config.php";
$db = new Database();
$conn = $db->getConnection();
ensureHandledDateColumns($conn);
ensureRevenueDateColumns($conn);

/*
 * Single source of truth for "does this row count as revenue?" across every
 * sales surface on this page. Defined once here so the metric cards, the
 * transaction list, the pagination count, the trend and the shift report can
 * never drift apart, and so no role gets its own status/date rules.
 *
 * A sale's day comes from Revenue_Date (Payment_Verified_At for online orders,
 * Sale_Date for walk-in sales); the day window itself is added per report from
 * the shared $is_date_filter / $date_from / $date_to values.
 */
$salesStatusCond = salesRevenueStatusFilter();
$salesStatusCondS = salesRevenueStatusFilter('s');
$salesStatusCondSq = salesRevenueStatusFilter('sq');

if (!function_exists('historicalBatchCostExpr')) {
    /**
     * Historical per-batch cost for one sales_item row. Cost must stay tied to
     * the stock batch/receipt the units came from (variant + supplier + PO
     * receipt), never to the product's latest Cost_Price. Selling price may
     * follow the latest price; cost must not.
     *
     * Resolution order per row:
     *   1. Latest RECEIVED PO for the same variant (+ sale-time supplier when
     *      known) received on or before the sale's revenue day.
     *   2. Latest RECEIVED PO for the same variant (+ supplier) at any date.
     *   3. The product's current Cost_Price (fallback for non-PO stock).
     */
    function historicalBatchCostExpr($siAlias = 'si', $saleAlias = 's', $fallback = 'p.Cost_Price')
    {
        $supplierMatch = "({$siAlias}.Supplier_ID IS NULL OR {$siAlias}.Supplier_ID <= 0 OR po.Supplier_ID = {$siAlias}.Supplier_ID)";
        $supplierMatch2 = "({$siAlias}.Supplier_ID IS NULL OR {$siAlias}.Supplier_ID <= 0 OR po2.Supplier_ID = {$siAlias}.Supplier_ID)";
        return "COALESCE((SELECT po.Cost_Price FROM purchase_orders po"
            . " WHERE po.Variant_ID = {$siAlias}.Variant_ID AND po.Status = 'RECEIVED'"
            . " AND {$supplierMatch}"
            . " AND po.Received_Date IS NOT NULL AND po.Received_Date NOT IN ('0000-00-00', '0000-00-00 00:00:00')"
            . " AND DATE(po.Received_Date) <= DATE({$saleAlias}.Revenue_Date)"
            . " ORDER BY po.Received_Date DESC, po.Purchase_Order_ID DESC LIMIT 1),"
            . " (SELECT po2.Cost_Price FROM purchase_orders po2"
            . " WHERE po2.Variant_ID = {$siAlias}.Variant_ID AND po2.Status = 'RECEIVED'"
            . " AND {$supplierMatch2}"
            . " ORDER BY po2.Received_Date DESC, po2.Purchase_Order_ID DESC LIMIT 1),"
            . " {$fallback})";
    }
}

if (!function_exists('salesOrderEventActions')) {
    /**
     * Order-lifecycle actions written by update_order_status.php. Each one is a
     * real sales transaction, so the report groups them under the fixed "Sales"
     * activity and reports the specific state in Details. A null value means
     * "read the target status out of the description text" (status to 'X').
     */
    function salesOrderEventActions()
    {
        return [
            // A null value means "read the target status out of the description text"
            // (status to 'X'), which is how the event is labelled at the time it was
            // written. The action name alone is NOT treated as the status: an
            // ONLINE_ORDER_UPDATE row is logged for every online status transition
            // (Preparing Order, Shipped, Delivered, ...), so mapping it to a fixed
            // label would state a status the event never had.
            //
            // PAYMENT_VERIFIED is the one action that is unambiguous by itself,
            // because update_order_status.php writes it only on a transition INTO
            // that status, and its description says "Approved payment verification
            // for online order #...". Any other action resolves to null and takes
            // its label from the description, so the row can only ever be shown as
            // the event that was actually recorded.
            'PAYMENT_VERIFIED' => 'Payment Verified',
            'PAYMENT_REJECTED' => 'Re-upload Proof of Payment',
            'DELIVERY_RETRY' => 'Out for Delivery',
            'RIDER_ASSIGNED' => 'Rider Assigned',
            'ONLINE_ORDER_UPDATE' => null,
            'ORDER_STATUS_UPDATE' => null,
            'ORDER_CANCELLED' => null,
        ];
    }
}

if (!function_exists('salesOrderEventStatus')) {
    /**
     * The state an order-lifecycle action represents, given its action name and
     * the free-text description it was logged with. Returns '' when unknown.
     */
    function salesOrderEventStatus($action, $description)
    {
        $map = salesOrderEventActions();
        $action = strtoupper(trim((string) $action));
        if (!array_key_exists($action, $map)) {
            return '';
        }
        $description = trim((string) $description);
        $status = (string) $map[$action];
        if ($status === '' && preg_match("/status to '([^']+)'/i", $description, $m)) {
            $status = $m[1];
        }
        if ($status === '' && stripos($description, 'cancelled') !== false) {
            $status = stripos($description, 'void') !== false ? 'Voided' : 'Cancelled';
        }
        return $status;
    }
}

if (!function_exists('salesStatusLabel')) {
    /**
     * Normalises a stored status (COMPLETED, 'Payment Verification', ...) into the
     * wording shown in the report. '' is returned for an empty status.
     */
    function salesStatusLabel($status)
    {
        $status = trim((string) $status);
        if ($status === '') {
            return '';
        }
        $map = [
            'PAYMENT VERIFICATION' => 'Payment Verified',
            'PAYMENT VERIFIED' => 'Payment Verified',
            'COMPLETED' => 'Completed',
            'COMPLETE' => 'Completed',
            'EXCHANGED' => 'Exchanged',
            'PREPARING ORDER' => 'Preparing Order',
            'PREPARING TO SHIP' => 'Preparing to Ship',
            'RIDER ASSIGNED' => 'Rider Assigned',
            'DELIVERED' => 'Delivered',
            'DELIVERY CONFIRMATION PENDING' => 'Delivery Confirmation Pending',
            'RE-UPLOAD PROOF OF PAYMENT' => 'Re-upload Proof of Payment',
            'CANCELLED' => 'Cancelled',
            'CANCELED' => 'Cancelled',
            'VOIDED' => 'Voided',
            'VOID' => 'Voided',
        ];
        $key = strtoupper($status);
        if (isset($map[$key])) {
            return $map[$key];
        }
        return ucwords(strtolower(str_replace('_', ' ', $status)));
    }
}

if (!function_exists('salesOnlineOnlyStatuses')) {
    /**
     * Statuses that only exist in the online-order fulfilment lifecycle. A walk-in
     * sale must never be reported as one of these.
     */
    function salesOnlineOnlyStatuses()
    {
        return [
            'Payment Verification' => true,
            'Payment Verified' => true,
            'Preparing Order' => true,
            'Preparing to Ship' => true,
            'Rider Assigned' => true,
            'Out for Delivery' => true,
            'Delivered' => true,
            'Delivery Confirmation Pending' => true,
            'Re-upload Proof of Payment' => true,
        ];
    }
}

if (!function_exists('salesChannelStatusLabel')) {
    /**
     * Resolves the status a sales row may report, given its channel.
     *
     * Online orders report their real online-order status. Walk-in sales report
     * their real sales status, so an online-only status carried by the logged
     * event is discarded in favour of the sale's own status (normally Completed).
     */
    function salesChannelStatusLabel($eventStatusLabel, $isOnline, $saleStatus)
    {
        $eventStatusLabel = trim((string) $eventStatusLabel);
        $saleStatusLabel = trim((string) salesStatusLabel($saleStatus));

        if ($isOnline === null) {
            return $eventStatusLabel !== '' ? $eventStatusLabel : $saleStatusLabel;
        }
        if ($isOnline) {
            return $eventStatusLabel !== '' ? $eventStatusLabel : $saleStatusLabel;
        }
        // Walk-in sale: never show an online-order status.
        if ($eventStatusLabel === '') {
            return $saleStatusLabel;
        }
        if (isset(salesOnlineOnlyStatuses()[$eventStatusLabel])) {
            return $saleStatusLabel;
        }
        return $eventStatusLabel;
    }
}

if (!function_exists('salesPromoLines')) {
    /**
     * Builds the Promo lines shown in the View modal for a sale.
     *
     * The per-sale Promo_Breakdown JSON is the historical record (the promo may
     * since have been renamed or deleted), so its promo_name/discount/free_qty are
     * used as-is. The product is resolved by intersecting the promo's variants
     * (promotion_products) with the items actually bought in this sale, so a promo
     * covering several products only lists the ones on this transaction.
     *
     * Returns an empty array when the sale had no promo, which the modal renders
     * as NONE.
     */
    function salesPromoLines($conn, $saleId, $breakdownJson)
    {
        $raw = trim((string) $breakdownJson);
        if ($raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $saleId = (int) $saleId;
        $lines = [];
        foreach ($decoded as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $name = trim((string) ($entry['promo_name'] ?? ''));
            $promoId = (int) ($entry['promo_id'] ?? 0);
            $discount = (float) ($entry['discount'] ?? 0);
            $freeQty = (int) ($entry['free_qty'] ?? 0);
            $type = strtoupper(trim((string) ($entry['promo_type'] ?? '')));

            if ($name === '' && $promoId <= 0 && $discount <= 0 && $freeQty <= 0) {
                continue;
            }

            // Products covered by this promo that are actually in the sale.
            $products = [];
            if ($promoId > 0 && $saleId > 0) {
                $st = $conn->prepare("
                    SELECT DISTINCT p.Product_Name, p.Brand
                    FROM promotion_products pp
                    JOIN sales_item si ON si.Sale_ID = ? AND si.Variant_ID = pp.Variant_ID
                    LEFT JOIN product_variants pv ON pv.Variant_ID = si.Variant_ID
                    LEFT JOIN products p ON p.Product_ID = pv.Product_ID
                    WHERE pp.Promo_ID = ?
                ");
                $st->execute([$saleId, $promoId]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
                    $pn = trim((string) ($p['Product_Name'] ?? ''));
                    if ($pn === '') {
                        continue;
                    }
                    $brand = trim((string) ($p['Brand'] ?? ''));
                    $products[] = $brand !== '' ? $pn . ' (' . $brand . ')' : $pn;
                }
            }

            $lines[] = [
                'name' => $name !== '' ? $name : ('Promo #' . $promoId),
                'type' => $type,
                'products' => $products,
                'discount' => $discount > 0 ? $discount : null,
                'free_qty' => $freeQty > 0 ? $freeQty : 0,
            ];
        }
        return $lines;
    }
}

if (!function_exists('formatExchangeNote')) {
    function formatExchangeNote($note)
    {
        $raw = trim((string) $note);
        if ($raw === '' || $raw[0] !== '{') {
            return $raw;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return $raw;
        }
        $parts = [];
        foreach (['customer_name' => 'Customer', 'reference_number' => 'Ref', 'payment_method' => 'Payment'] as $key => $label) {
            if (isset($data[$key]) && trim((string) $data[$key]) !== '') {
                $parts[] = $label . ': ' . trim((string) $data[$key]);
            }
        }
        foreach (['exchange_credit' => 'Credit', 'exchange_difference' => 'Difference', 'amount_paid' => 'Amount Paid', 'change_amount' => 'Change'] as $key => $label) {
            if (isset($data[$key]) && $data[$key] !== '' && $data[$key] !== null) {
                $parts[] = $label . ': ₱' . number_format((float) $data[$key], 2);
            }
        }
        return $parts ? implode(' | ', $parts) : $raw;
    }
}

if (!function_exists('ensureActivityDetailsForSales')) {
    function ensureActivityDetailsForSales($conn)
    {
        try {
            $conn->exec("ALTER TABLE activity_details ALTER COLUMN rtv_ID SET DEFAULT 0");
        } catch (Exception $e) {
        }

        try {
            // Clean up invalid or orphaned activity_details rows for sales/transactions that have no matching variant
            $conn->exec("DELETE ad FROM activity_details ad
                JOIN activity a ON ad.Activity_ID = a.Activity_ID
                LEFT JOIN product_variants pv ON ad.Variant_ID = pv.Variant_ID
                WHERE a.Activity_Type IN ('SALE', 'VOID')
                  AND (ad.Variant_ID IS NULL OR ad.Variant_ID <= 0 OR pv.Variant_ID IS NULL)");
        } catch (Exception $e) {
        }

        try {
            $stmt = $conn->query("
                SELECT t.Activity_ID, t.Activity_Number, t.is_Online, t.Reference_ID, t.Activity_Type
                FROM activity t
                WHERE t.Activity_Type IN ('SALE', 'VOID')
                  AND NOT EXISTS (SELECT 1 FROM activity_details td WHERE td.Activity_ID = t.Activity_ID)
            ");
            $missingActivities = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
            if (empty($missingActivities)) {
                return;
            }

            $insStmt = $conn->prepare("
                INSERT INTO activity_details (Activity_ID, rtv_ID, Variant_ID, Quantity, Previous_Stock, New_Stock, Unit_Price)
                VALUES (?, 0, ?, ?, ?, ?, ?)
            ");

            foreach ($missingActivities as $act) {
                $aid = (int) $act['Activity_ID'];
                $actNum = trim((string) ($act['Activity_Number'] ?? ''));
                $isOnline = strtoupper(trim((string) ($act['is_Online'] ?? 'No'))) === 'YES';
                $refId = (int) ($act['Reference_ID'] ?? 0);

                if ($isOnline && $actNum !== '') {
                    $sStmt = $conn->prepare("SELECT Sale_ID FROM sales WHERE Transaction_Number = ? LIMIT 1");
                    $sStmt->execute([$actNum]);
                } elseif ($refId > 0) {
                    $sStmt = $conn->prepare("SELECT Sale_ID FROM sales WHERE Sale_ID = ? LIMIT 1");
                    $sStmt->execute([$refId]);
                } elseif ($actNum !== '') {
                    $sStmt = $conn->prepare("SELECT Sale_ID FROM sales WHERE Transaction_Number = ? LIMIT 1");
                    $sStmt->execute([$actNum]);
                } else {
                    continue;
                }
                $saleId = $sStmt->fetchColumn();
                if (!$saleId) {
                    continue;
                }

                $siStmt = $conn->prepare("SELECT Variant_ID, Quantity, Price FROM sales_item WHERE Sale_ID = ?");
                $siStmt->execute([$saleId]);
                $items = $siStmt->fetchAll(PDO::FETCH_ASSOC);

                foreach ($items as $it) {
                    $vId = (int) ($it['Variant_ID'] ?? 0);
                    $qty = (int) ($it['Quantity'] ?? 1);
                    $price = (float) ($it['Price'] ?? 0);
                    if ($vId <= 0) {
                        continue;
                    }

                    $stkStmt = $conn->prepare("SELECT Quantity_In_Stock FROM inventory WHERE Variant_ID = ?");
                    $stkStmt->execute([$vId]);
                    $curStock = (int) $stkStmt->fetchColumn();

                    $insStmt->execute([$aid, $vId, $qty, $curStock, $curStock, $price]);
                }
            }
        } catch (Exception $e) {
        }
    }
}
ensureActivityDetailsForSales($conn);

if (!function_exists('isAssortedPlaceholderRow')) {
    function isAssortedPlaceholderRow($row)
    {
        $sku = strtoupper(trim((string) ($row['SKU'] ?? '')));
        $size = strtoupper(trim((string) ($row['Size'] ?? '')));
        $color = strtoupper(trim((string) ($row['Color_Name'] ?? '')));
        return (strpos($sku, 'ASSORTED') !== false) || $size === 'ASSORTED' || $color === 'ASSORTED';
    }
}

if (!function_exists('filterAssortedParentRows')) {
    function filterAssortedParentRows($rows)
    {
        $groups = [];
        foreach ($rows as $idx => $row) {
            $aid = $row['Reference_ID'] ?? null;
            if ($aid === null || $aid === '')
                continue;
            if (isAssortedPlaceholderRow($row)) {
                $groups[$aid]['assorted'][] = $idx;
            } else {
                $groups[$aid]['breakdown'][] = $idx;
            }
        }
        $toRemove = [];
        foreach ($groups as $aid => $g) {
            if (!empty($g['assorted']) && !empty($g['breakdown'])) {
                foreach ($g['assorted'] as $i) {
                    $toRemove[$i] = true;
                }
            }
        }
        if (empty($toRemove))
            return array_values($rows);
        $filtered = [];
        foreach ($rows as $idx => $row) {
            if (!isset($toRemove[$idx])) {
                $filtered[] = $row;
            }
        }
        return $filtered;
    }
}

$User_id = (int) $_SESSION['User_id'];
$Role = $_SESSION['Role'] ?? 'ADMIN';
$First_Name = $_SESSION['First_Name'] ?? '';
$Last_Name = $_SESSION['Last_Name'] ?? '';
$Full_Name = trim($First_Name . ' ' . $Last_Name);
$isAuditLogScoped = ($Role !== 'ADMIN');

$render_full_table = isset($_GET['render_full_table']);
$print_mode = isset($_GET['print_mode']);



// AJAX Handler for Audit Details (SOD & EOD)
if (isset($_GET['get_audit_details'])) {
    if (!in_array($Role, ['ADMIN', 'INVENTORY_STAFF'])) {
        header('Content-Type: application/json', true, 403);
        echo json_encode(['error' => 'Access denied']);
        exit;
    }
    $audit_id = (int) $_GET['get_audit_details'];
    try {
        // 1. Get current audit record date
        $auditStmt = $conn->prepare("SELECT Audit_ID, Audit_Date, Audit_Type FROM daily_audits WHERE Audit_ID = ?");
        $auditStmt->execute([$audit_id]);
        $currentAudit = $auditStmt->fetch(PDO::FETCH_ASSOC);

        if (!$currentAudit) {
            header('Content-Type: application/json');
            echo json_encode(['items' => []]);
            exit;
        }

        $auditDate = $currentAudit['Audit_Date'];

        // 2. Find SOD and EOD Audit IDs for this Audit_Date
        $sodStmt = $conn->prepare("SELECT Audit_ID FROM daily_audits WHERE Audit_Date = ? AND Audit_Type = 'SOD' ORDER BY Audit_ID DESC LIMIT 1");
        $sodStmt->execute([$auditDate]);
        $sod_id = (int) ($sodStmt->fetchColumn() ?: 0);

        $eodStmt = $conn->prepare("SELECT Audit_ID FROM daily_audits WHERE Audit_Date = ? AND Audit_Type = 'EOD' ORDER BY Audit_ID DESC LIMIT 1");
        $eodStmt->execute([$auditDate]);
        $eod_id = (int) ($eodStmt->fetchColumn() ?: 0);

        // 3. Fetch audit details for SOD and EOD
        $stmt = $conn->prepare("SELECT
                pv.Variant_ID,
                pv.SKU,
                p.Product_Name,
                p.Brand,
                sz.Size,
                sz.Size_Unit,
                cl.Color_Name,
                COALESCE(sod_ad.Expected_Qty, eod_ad.Expected_Qty, 0) AS Expected_Qty,
                sod_ad.Counted_Qty AS SOD_Counted_Qty,
                sod_ad.Variance AS SOD_Variance,
                sod_ad.Reason AS SOD_Reason,
                eod_ad.Counted_Qty AS EOD_Counted_Qty,
                eod_ad.Variance AS EOD_Variance,
                eod_ad.Reason AS EOD_Reason
            FROM product_variants pv
            JOIN products p ON pv.Product_ID = p.Product_ID
            LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
            LEFT JOIN colors cl ON pv.Color_ID = cl.Color_ID
            LEFT JOIN audit_details sod_ad ON pv.Variant_ID = sod_ad.Variant_ID AND sod_ad.Audit_ID = :sod_id
            LEFT JOIN audit_details eod_ad ON pv.Variant_ID = eod_ad.Variant_ID AND eod_ad.Audit_ID = :eod_id
            WHERE (sod_ad.Detail_ID IS NOT NULL OR eod_ad.Detail_ID IS NOT NULL)
            ORDER BY p.Brand, p.Product_Name, pv.SKU");
        $stmt->execute([':sod_id' => $sod_id, ':eod_id' => $eod_id]);
        $details = $stmt->fetchAll(PDO::FETCH_ASSOC);

        header('Content-Type: application/json');
        echo json_encode([
            'audit_date' => $auditDate,
            'has_sod' => ($sod_id > 0),
            'has_eod' => ($eod_id > 0),
            'items' => $details
        ]);
        exit;
    } catch (PDOException $e) {
        header('Content-Type: application/json', true, 500);
        echo json_encode(['error' => $e->getMessage()]);
        exit;
    }
}

// AJAX Handler for Sale Details
if (isset($_GET['get_sale_details'])) {
    $sale_id = (int) $_GET['get_sale_details'];
    $saleRole = $_SESSION['Role'] ?? 'ADMIN';
    try {
        $stmt = $conn->prepare("
            SELECT s.*,
                   u.First_Name, u.Last_Name,
                   COALESCE(CONCAT(u.First_Name, ' ', u.Last_Name), 'Unassigned') as Cashier_Name,
                   c.FB_Name, c.Contact_Number, c.FB_Link, c.Delivery_Address,
                   c.First_Name AS Customer_First_Name, c.Last_Name AS Customer_Last_Name
            FROM sales s
            LEFT JOIN users u ON s.User_ID = u.User_ID
            LEFT JOIN customer c ON s.Customer_ID = c.Customer_ID
            WHERE s.Sale_ID = ?
        ");
        $stmt->execute([$sale_id]);
        $sale = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($sale) {
            /*
             * Scoped roles may only open a sale that appears in their own audit
             * history. ADMIN sees every sale. Without this the View button on the
             * audit log would become a way to read any transaction by id.
             */
            if ($saleRole !== 'ADMIN') {
                $scopeUserId = (int) ($_SESSION['User_id'] ?? 0);
                $allowedStmt = $conn->prepare("
                    SELECT
                        (SELECT COUNT(*)
                         FROM activity t
                         WHERE t.Activity_Type = 'SALE'
                           AND t.Reference_ID = ?
                           AND t.Processed_By = ?)
                      + (SELECT COUNT(*)
                         FROM system_audit_logs sal
                         WHERE sal.Action IN ('ONLINE_ORDER_UPDATE', 'ORDER_STATUS_UPDATE', 'PAYMENT_VERIFIED',
                                              'PAYMENT_REJECTED', 'DELIVERY_RETRY', 'ORDER_CANCELLED', 'RIDER_ASSIGNED')
                           AND sal.Description LIKE CONCAT('%#', ?, '%')
                           AND sal.User_ID = ?)
                ");
                $allowedStmt->execute([$sale_id, $scopeUserId, (string) ($sale['Transaction_Number'] ?? ''), $scopeUserId]);
                if ((int) $allowedStmt->fetchColumn() === 0) {
                    echo json_encode(['error' => 'Access denied']);
                    exit;
                }
            }

            /*
             * Order / status history for this sale. Two ledgers record it: the
             * activity table (one row per status transition) and system_audit_logs
             * (the order-lifecycle actions written by update_order_status.php).
             * Both are merged so the modal shows the whole progression; a sale that
             * only exists in one of them still gets a history. Sales recorded in
             * neither come back empty and the modal says so instead of a blank
             * section.
             */
            $historyStmt = $conn->prepare("
                SELECT t.Activity_ID, t.Transaction_Date, t.Status, t.Notes, t.Processed_By,
                       COALESCE(CONCAT(u.First_Name, ' ', u.Last_Name), 'System') AS Processed_By_Name
                FROM activity t
                LEFT JOIN users u ON t.Processed_By = u.User_ID
                WHERE t.Activity_Type = 'SALE' AND t.Reference_ID = ?
                ORDER BY t.Transaction_Date ASC, t.Activity_ID ASC
            ");
            $historyStmt->execute([$sale_id]);
            $history = $historyStmt->fetchAll(PDO::FETCH_ASSOC);

            // Order-lifecycle rows for the same transaction number.
            $txnNumber = trim((string) ($sale['Transaction_Number'] ?? ''));
            if ($txnNumber !== '') {
                $orderActions = array_keys(salesOrderEventActions());
                $inList = implode(',', array_fill(0, count($orderActions), '?'));
                $orderHistoryStmt = $conn->prepare("
                    SELECT sal.Log_ID, sal.Log_Date, sal.Action, sal.Description, sal.User_ID,
                           COALESCE(CONCAT(u.First_Name, ' ', u.Last_Name), 'System') AS Processed_By_Name
                    FROM system_audit_logs sal
                    LEFT JOIN users u ON sal.User_ID = u.User_ID
                    WHERE sal.Action IN ($inList)
                      AND sal.Description LIKE CONCAT('%#', ?, '%')
                    ORDER BY sal.Log_Date ASC, sal.Log_ID ASC
                ");
                $orderHistoryStmt->execute(array_merge($orderActions, [$txnNumber]));
                foreach ($orderHistoryStmt->fetchAll(PDO::FETCH_ASSOC) as $oh) {
                    $history[] = [
                        'Activity_ID'       => null,
                        'Log_ID'            => $oh['Log_ID'] ?? null,
                        'Transaction_Date'  => $oh['Log_Date'] ?? '',
                        'Status'            => '',
                        'Status_Label'      => salesOrderEventStatus($oh['Action'] ?? '', $oh['Description'] ?? ''),
                        'Notes'             => $oh['Description'] ?? '',
                        'Processed_By'      => $oh['User_ID'] ?? null,
                        'Processed_By_Name' => $oh['Processed_By_Name'] ?? 'System',
                        'Source'            => 'system_audit_logs',
                    ];
                }
            }

            foreach ($history as &$h) {
                $rawStatus = trim((string) ($h['Status'] ?? ''));
                $h['Status_Label'] = $rawStatus === ''
                    ? (trim((string) ($h['Status_Label'] ?? '')) ?: 'Recorded')
                    : salesStatusLabel($rawStatus);
                $h['Source'] = $h['Source'] ?? 'activity';
            }
            unset($h);

            // Chronological, and drop the same transition recorded in both ledgers.
            usort($history, static function ($a, $b) {
                $ta = strtotime((string) ($a['Transaction_Date'] ?? '')) ?: 0;
                $tb = strtotime((string) ($b['Transaction_Date'] ?? '')) ?: 0;
                if ($ta !== $tb) {
                    return $ta <=> $tb;
                }
                $ia = (int) ($a['Activity_ID'] ?? 0);
                $ib = (int) ($b['Activity_ID'] ?? 0);
                if ($ia !== $ib) {
                    return $ia <=> $ib;
                }
                return strcmp((string) ($a['Source'] ?? ''), (string) ($b['Source'] ?? ''));
            });
            $deduped = [];
            foreach ($history as $h) {
                $prev = $deduped ? $deduped[count($deduped) - 1] : null;
                if ($prev
                    && $prev['Status_Label'] === $h['Status_Label']
                    && (string) $prev['Transaction_Date'] === (string) $h['Transaction_Date']) {
                    continue;
                }
                $deduped[] = $h;
            }
            $history = $deduped;
            $sale['status_history'] = $history;

            // The sale's own current status uses the same wording as the history rows.
            $sale['Status_Label'] = salesStatusLabel($sale['Status'] ?? '');

            $returnedItemsStmt = $conn->prepare(" 
                        SELECT si.Quantity, si.Price, si.Subtotal,
                               p.Product_Name, p.Brand, pv.SKU,
                               sz.Size, sz.Size_Unit, col.Color_Name
                        FROM sales_item si
                        JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
                        JOIN products p ON pv.Product_ID = p.Product_ID
                        LEFT JOIN category cat ON p.Category_ID = cat.Category_ID
                        LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
                        LEFT JOIN colors col ON pv.Color_ID = col.Color_ID
                        WHERE si.Sale_ID = ? AND si.Status = 'EXCHANGED'
                          AND COALESCE(cat.Category_Name, '') != 'Sock-Freebies'
                        ORDER BY si.Item_ID ASC
                    ");
            $returnedItemsStmt->execute([$sale_id]);
            $sale['returned_items'] = $returnedItemsStmt->fetchAll(PDO::FETCH_ASSOC);

            $stmt = $conn->prepare("
                SELECT si.*, pv.SKU, p.Product_Name, p.Brand, sz.Size, sz.Size_Unit, cl.Color_Name
                FROM sales_item si
                INNER JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
                INNER JOIN products p ON pv.Product_ID = p.Product_ID
                INNER JOIN sizes sz ON pv.Size_ID = sz.Size_ID
                INNER JOIN colors cl ON pv.Color_ID = cl.Color_ID
                WHERE si.Sale_ID = ?
            ");
            $stmt->execute([$sale_id]);
            $sale['items'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode($sale);
        } else {
            echo json_encode(['error' => 'Sale not found']);
        }
    } catch (PDOException $e) {
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}



// AJAX Handler for Product Variants (from products.php)
if (isset($_GET['get_variants'])) {
    $product_id = $_GET['get_variants'];
    // Cost/batch columns are ADMIN-only: non-admins get exactly the old field set.
    $variantCostSelect = '';
    if (($Role ?? '') === 'ADMIN') {
        $variantCostSelect = ",
            p.Cost_Price AS Cost_Price,
            p.Selling_Price AS Selling_Price,
            (SELECT po.Cost_Price FROM purchase_orders po
              WHERE po.Variant_ID = pv.Variant_ID AND po.Status = 'RECEIVED'
              ORDER BY po.Received_Date DESC, po.Purchase_Order_ID DESC LIMIT 1) AS Last_Batch_Cost,
            (SELECT DATE_FORMAT(po.Received_Date, '%Y-%m-%d') FROM purchase_orders po
              WHERE po.Variant_ID = pv.Variant_ID AND po.Status = 'RECEIVED'
              ORDER BY po.Received_Date DESC, po.Purchase_Order_ID DESC LIMIT 1) AS Last_Batch_Date";
    }
    $stmt = $conn->prepare("
        SELECT pv.Variant_ID, pv.Barcode, pv.SKU, s.Size, s.Size_Unit, c.Color_Name, COALESCE(i.Quantity_In_Stock, 0) as Stock{$variantCostSelect}
        FROM product_variants pv
        INNER JOIN sizes s ON pv.Size_ID = s.Size_ID
        INNER JOIN colors c ON pv.Color_ID = c.Color_ID
        LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
        LEFT JOIN products p ON p.Product_ID = pv.Product_ID
        WHERE pv.Product_ID = ?
        ORDER BY s.Size, c.Color_Name
    ");
    $stmt->execute([$product_id]);
    $variantRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    // Per-batch received history (ADMIN-only), newest batch first. PO receipts
    // come from purchase_orders; Add Product / Stock Addition batches (which
    // the Add modal records only in activity_details, never as PO rows) are
    // appended with their activity number as the Reference.
    if (($Role ?? '') === 'ADMIN' && !empty($variantRows)) {
        $batchStmt = $conn->prepare("
            (SELECT PO_Number AS Reference, DATE_FORMAT(Received_Date, '%Y-%m-%d') AS Received_Date,
                    Cost_Price, Quantity_Received
             FROM purchase_orders
             WHERE Variant_ID = ? AND Status = 'RECEIVED' AND Received_Date IS NOT NULL)
            UNION ALL
            (SELECT a.Activity_Number AS Reference, DATE_FORMAT(a.Transaction_Date, '%Y-%m-%d') AS Received_Date,
                    ad.Unit_Price AS Cost_Price, ad.Quantity AS Quantity_Received
             FROM activity_details ad
             JOIN activity a ON a.Activity_ID = ad.Activity_ID
             WHERE ad.Variant_ID = ?
               AND a.Activity_Type IN ('Stock Addition', 'ADD PRODUCT')
               AND a.Status = 'COMPLETED'
               AND (ad.rtv_ID IS NULL OR ad.rtv_ID = 0))
            ORDER BY Received_Date DESC
        ");
        foreach ($variantRows as &$vRow) {
            $vId = (int) ($vRow['Variant_ID'] ?? 0);
            $batchStmt->execute([$vId, $vId]);
            $vRow['batches'] = $batchStmt->fetchAll(PDO::FETCH_ASSOC);
        }
        unset($vRow);
    }
    echo json_encode($variantRows);
    exit;
}

// AJAX Handler for Customer Orders (from customers.php)
if (isset($_GET['get_customer_orders'])) {
    header('Content-Type: application/json');
    $customer_id = $_GET['get_customer_orders'];
    try {
        $stmt = $conn->prepare("
            SELECT Sale_ID, Transaction_Number, Sale_Date, Payment_Method, Status, Total,
                CASE WHEN is_Online = 'Yes' THEN 'Online' ELSE 'Walk-in' END AS Order_Type
            FROM sales
            WHERE Customer_ID = ?
            ORDER BY Sale_Date DESC
        ");
        $stmt->execute([$customer_id]);
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    } catch (PDOException $e) {
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}

// AJAX Handler for Customer Reviews
if (isset($_GET['get_customer_reviews'])) {
    header('Content-Type: application/json');
    $customer_id = $_GET['get_customer_reviews'];
    try {
        $stmt = $conn->prepare("
            SELECT pr.Review_ID, pr.Rating, pr.Comment, pr.Created_At, p.Product_Name, p.Brand
            FROM product_reviews pr
            LEFT JOIN products p ON pr.Product_ID = p.Product_ID
            WHERE pr.Customer_ID = ?
            ORDER BY pr.Created_At DESC
        ");
        $stmt->execute([$customer_id]);
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    } catch (PDOException $e) {
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}



// Define role-based permissions
$allowedReports = [
    'ADMIN' => [
        'sales_summary',
        'product_catalog',
        'product_sales',
        'purchase_orders',
        'x_read',
        'transaction_history',
        'z_read',
        'stock_performance',
        'receiving_history',
        'customers',
        'audit_logs',
        'daily_audit',
        'stock_movement'
    ],
    'INVENTORY_STAFF' => [
        'purchase_orders',
        'stock_performance',
        'stock_movement',
        'audit_logs',
        'daily_audit'
    ],
    'CASHIER' => [
        'audit_logs',
        'customers',
    ]
];

// Define Report Categories for UI
$reportCategories = [
    'Sales' => [
        'sales_summary' => ['label' => 'Sales Dashboard', 'icon' => 'fas fa-chart-line'],
        'transaction_history' => ['label' => 'Transaction History', 'icon' => 'fas fa-history'],
        'product_sales' => ['label' => 'Sales by Item & Profit', 'icon' => 'fas fa-box'],
        'x_read' => ['label' => 'Shift Report', 'icon' => 'fas fa-cash-register'],
        'z_read' => ['label' => 'Closing Report', 'icon' => 'fas fa-lock']
    ],
    'Inventory' => [
        'product_catalog' => ['label' => 'Product Catalog', 'icon' => 'fas fa-boxes-stacked'],
        'stock_movement' => ['label' => 'Inventory Movement', 'icon' => 'fas fa-exchange-alt'],
        'receiving_history' => ['label' => 'Stock-In History', 'icon' => 'fas fa-truck-loading'],
        'daily_audit' => ['label' => 'Daily Inventory Audit', 'icon' => 'fas fa-clipboard-check'],
        'audit_logs' => ['label' => 'Audit History', 'icon' => 'fas fa-clipboard-check']
    ],
    'Other' => [
        'purchase_orders' => ['label' => 'Suppliers (PO)', 'icon' => 'fas fa-file-invoice'],
        'customers' => ['label' => 'Customer List', 'icon' => 'fas fa-users']
    ]
];

// Check if user has access to reports
if (!isset($allowedReports[$Role])) {
    header("Location: dashboard.php");
    exit;
}

// --- HUB METRICS (ALWAYS CALCULATED) ---
$hubMetrics = [];
try {
    // Today's Profit
    // Today's Profit uses the historical batch cost per sold unit, not the product's latest cost.
    $stmt = $conn->prepare("SELECT SUM(si.Subtotal - (si.Quantity * (" . historicalBatchCostExpr('si', 's', 'p.Cost_Price') . "))) FROM sales s JOIN sales_item si ON s.Sale_ID = si.Sale_ID JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID JOIN products p ON pv.Product_ID = p.Product_ID WHERE " . salesRevenueStatusFilter('s') . " AND DATE(s.Revenue_Date) = CURDATE()");
    $stmt->execute();
    $hubMetrics['sales_summary'] = '₱' . number_format($stmt->fetchColumn() ?: 0, 0);

    // Inventory Health: keep this count consistent with the table's Health_Status rules.
    $stmt = $conn->query("SELECT COUNT(*)
        FROM product_variants pv
        LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
        LEFT JOIN (
            SELECT si.Variant_ID, COALESCE(SUM(si.Quantity), 0) AS Units_Sold
            FROM sales_item si
            JOIN sales s ON si.Sale_ID = s.Sale_ID AND s.Status = 'COMPLETED'
            GROUP BY si.Variant_ID
        ) sold ON sold.Variant_ID = pv.Variant_ID
        WHERE COALESCE(i.Quantity_In_Stock, 0) <= 0
           OR (
                NOT (
                    COALESCE(sold.Units_Sold, 0) / NULLIF(COALESCE(sold.Units_Sold, 0) + COALESCE(i.Quantity_In_Stock, 0), 0) >= 0.35
                    OR COALESCE(sold.Units_Sold, 0) >= 5
                )
                AND (
                    COALESCE(sold.Units_Sold, 0) / NULLIF(COALESCE(sold.Units_Sold, 0) + COALESCE(i.Quantity_In_Stock, 0), 0) < 0.10
                    OR COALESCE(sold.Units_Sold, 0) <= 1
                )
           )");
    $hubMetrics['stock_performance'] = $stmt->fetchColumn() . ' Slow Items';

    // Total SKUs
    $stmt = $conn->query("SELECT COUNT(*) FROM product_variants");
    $hubMetrics['product_catalog'] = $stmt->fetchColumn() . ' Active SKUs';

    // Total Customers
    $stmt = $conn->query("SELECT COUNT(*) FROM customer");
    $hubMetrics['customers'] = $stmt->fetchColumn() . ' Customers';

    // Pending POs
    $stmt = $conn->query("SELECT COUNT(DISTINCT PO_Number) FROM purchase_orders WHERE Status = 'PENDING'");
    $hubMetrics['purchase_orders'] = $stmt->fetchColumn() . ' Pending POs';

    // Last Stock In
    $stmt = $conn->query("SELECT DATE_FORMAT(MAX(Transaction_Date), '%M %d') FROM inventory_transactions WHERE Activity_Type = 'RECEIVING'");
    $hubMetrics['receiving_history'] = 'Last: ' . ($stmt->fetchColumn() ?: 'N/A');

    // Audit History
    $stmt = $conn->query("SELECT COUNT(*) FROM daily_audits WHERE DATE(Audit_Date) = CURDATE()");
    $hubMetrics['audit_logs'] = $stmt->fetchColumn() > 0 ? 'Audited Today' : 'Pending Audit';

    // Stock Movement (all activity_details rows)
    $stmt = $conn->query("SELECT COUNT(*) FROM activity_details");
    $hubMetrics['stock_movement'] = $stmt->fetchColumn() . ' Movements';

} catch (Exception $e) {
    // Fallback for missing tables or columns
}

// Redirect any activity_logs references to the unified audit_logs
if (($_GET['report_type'] ?? '') === 'activity_logs') {
    $redirectParams = $_GET;
    unset($redirectParams['report_type']);
    $redirectParams['report_type'] = 'audit_logs';
    header("Location: reports.php?" . http_build_query($redirectParams));
    exit;
}

$report_type = $_GET['report_type'] ?? 'audit_logs';

// ACTIVITY LOG COMPUTAION
// ACTIVITY LOG COMPUTAION
$activityHubCards = [];
try {
    if ($Role === 'CASHIER') {
        $activityHubCards[] = [
            'key' => 'audit_logs',
            'title' => 'Audit Logs',
            'href' => '?report_type=audit_logs',
            'metric' => 'Audit Logs',
            'subtext' => 'Activity Logs',
            'icon' => 'fas fa-clipboard-list'
        ];

        $custCount = (int) ($conn->query("SELECT COUNT(*) FROM customer")->fetchColumn() ?: 0);
        $activityHubCards[] = [
            'key' => 'customers',
            'title' => 'Customers List',
            'href' => '?report_type=customers',
            'metric' => number_format($custCount) . ' Customers',
            'subtext' => 'Customer Accounts',
            'icon' => 'fas fa-users'
        ];

    } elseif ($Role === 'INVENTORY_STAFF') {
        $activityHubCards[] = [
            'key' => 'audit_logs',
            'title' => 'Audit Logs',
            'href' => '?report_type=audit_logs',
            'metric' => 'Audit Logs',
            'subtext' => 'Activity Logs',
            'icon' => 'fas fa-clipboard-list'
        ];
        $smCount = (int) ($conn->query("SELECT COUNT(*) FROM activity_details")->fetchColumn() ?: 0);
        $activityHubCards[] = [
            'key' => 'stock_movement',
            'title' => 'Inventory Movement',
            'href' => '?report_type=stock_movement',
            'metric' => number_format($smCount) . ' Movements',
            'subtext' => 'Stock In & Out Records',
            'icon' => 'fas fa-boxes-stacked'
        ];
        $auditToday = (int) ($conn->query("SELECT COUNT(*) FROM daily_audits WHERE DATE(Audit_Date) = CURDATE()")->fetchColumn() ?: 0);
        $activityHubCards[] = [
            'key' => 'daily_audit',
            'title' => 'Daily Inventory Movement',
            'href' => '?report_type=daily_audit',
            'metric' => ($auditToday > 0 ? 'Audited Today' : 'Pending Audit'),
            'subtext' => 'Daily Audits (SOD / EOD)',
            'icon' => 'fas fa-calendar-check'
        ];
    } else {
        $actTotal = (int) $conn->query("SELECT COUNT(*) FROM `activity` WHERE Activity_Type IN ('EXCHANGE','ADJUSTMENT','RETURN','VOID')")->fetchColumn();
        $cartTotal = (int) $conn->query("SELECT COUNT(*) FROM cart_action_logs")->fetchColumn();
        $rtvTotal = (int) $conn->query("SELECT COUNT(*) FROM rtv_records")->fetchColumn();
        $salesTotal = (int) $conn->query("SELECT COUNT(*) FROM sales")->fetchColumn();
        $poTotal = (int) $conn->query("SELECT COUNT(DISTINCT PO_Number) FROM purchase_orders")->fetchColumn();
        $totalActivities = $actTotal + $cartTotal + $rtvTotal + $salesTotal + $poTotal;
        $summary['total_activities'] = $totalActivities;

        $smCount = (int) ($conn->query("SELECT COUNT(*) FROM activity_details")->fetchColumn() ?: 0);
        $auditToday = (int) ($conn->query("SELECT COUNT(*) FROM daily_audits WHERE DATE(Audit_Date) = CURDATE()")->fetchColumn() ?: 0);
        $custCount = (int) ($conn->query("SELECT COUNT(*) FROM customer")->fetchColumn() ?: 0);

        $activityHubCards[] = [
            'key' => 'audit_logs',
            'title' => 'Audit Logs',
            'href' => '?report_type=audit_logs',
            'metric' => number_format($totalActivities) . ' Logs',
            'subtext' => 'System & User Activities',
            'icon' => 'fas fa-clipboard-list'
        ];

        $activityHubCards[] = [
            'key' => 'stock_movement',
            'title' => 'Inventory Movement',
            'href' => '?report_type=stock_movement',
            'metric' => number_format($smCount) . ' Movements',
            'subtext' => 'Stock In & Out Records',
            'icon' => 'fas fa-boxes-stacked'
        ];

        $activityHubCards[] = [
            'key' => 'daily_audit',
            'title' => 'Daily Inventory Movement',
            'href' => '?report_type=daily_audit',
            'metric' => ($auditToday > 0 ? 'Audited Today' : 'Pending Audit'),
            'subtext' => 'Daily Audits (SOD / EOD)',
            'icon' => 'fas fa-calendar-check'
        ];

        $activityHubCards[] = [
            'key' => 'customers',
            'title' => 'Customers List',
            'href' => '?report_type=customers',
            'metric' => number_format($custCount) . ' Customers',
            'subtext' => 'Registered Customer Base',
            'icon' => 'fas fa-users'
        ];
    }

} catch (Exception $e) {
    $activityHubCards = [];
}

// Check if user can access requested report type

// Initialize filter vars used in HTML (prevents undefined variable warnings)
$sm_type_filter = $_GET['sm_type'] ?? 'all';

// Initialize filter vars used in HTML (prevents undefined variable warnings)
$sm_type_filter = $_GET['sm_type'] ?? 'all';
if ($report_type && !in_array($report_type, $allowedReports[$Role])) {
    header("Location: reports.php"); // Send back to Hub if unauthorized
    exit;
}

// Determine if user can see cost/profit data
$canSeeCosts = in_array($Role, ['ADMIN']);

// Get filter parameters (Activity logs default to all records unless a date range is provided)
$is_initial_load = !isset($_GET['date_from']) && !isset($_GET['date_to']);
$date_from = $_GET['date_from'] ?? '';
$date_to = $_GET['date_to'] ?? '';
$is_date_filter = $date_from !== '' && $date_to !== '';
$category_filter = $_GET['category'] ?? '';
$brand_filter = $_GET['brand'] ?? '';
$status_filter = $_GET['status_filter'] ?? 'all';
$channel_filter = $_GET['channel_filter'] ?? 'all';
$currentMonth = (int) date('n');
$currentYear = (int) date('Y');
$customerChartPeriod = in_array($_GET['customer_chart_period'] ?? 'month', ['year', 'month', 'day'], true)
    ? ($_GET['customer_chart_period'] ?? 'month')
    : 'month';
$customerChartYear = (int) ($_GET['customer_chart_year'] ?? $currentYear);
$customerChartYear = in_array($customerChartYear, [2025, 2026], true) ? $customerChartYear : $currentYear;
$customerChartMonth = (int) ($_GET['customer_chart_month'] ?? $currentMonth);
$customerChartMonth = ($customerChartMonth >= 1 && $customerChartMonth <= 12) ? $customerChartMonth : $currentMonth;
$customerChartData = [];

if ($report_type === 'x_read' && $Role === 'CASHIER' && $date_from === '' && $date_to === '') {
    $date_from = date('Y-m-d');
    $date_to = date('Y-m-d');
    $is_date_filter = true;
}

// Initialize variables
$categories = [];
$brands = [];
$reportData = [];
$reportTitle = '';
$reportDescription = '';
$summary = [];
$error_msg = '';
// Sales insight (Audit Logs -> Activity Type = Sales only). Populated inside the
// audit_logs case; defaults keep the Sales-only section hidden everywhere else.
$isSalesActivityView = false;
$salesTopProducts = [];
$salesTopTotalUnits = 0;
$salesTopTotalRevenue = 0;
$salesTopTotalProfit = 0;
$salesTopMaxUnits = 1;
$salesTopSubtitle = '';

// Handle Z-Read Generation
if (isset($_POST['generate_z_read']) && in_array($Role, ['ADMIN'])) {
    try {
        $z_date = $_POST['z_date'];

        // 1. Aggregate daily data - Using same logic as sales.php metrics
        $stmt = $conn->prepare("
            SELECT
                COALESCE(SUM(CASE WHEN {$salesStatusCondSq} THEN sq.Sale_Total ELSE 0 END), 0) AS Total_Sales,
                0 AS Total_VAT,
                COALESCE(SUM(Discount_Amount), 0) AS Total_Discounts
            FROM sales s
            LEFT JOIN (
                SELECT
                    s.Sale_ID,
                    s.Status,
                    CASE
                        WHEN s.Status = 'EXCHANGED' THEN COALESCE((
                            SELECT SUM(ad.Unit_Price * ad.Quantity)
                            FROM activity_details ad
                            JOIN activity a ON a.Activity_ID = ad.Activity_ID
                            WHERE a.Activity_Type = 'EXCHANGE'
                              AND a.Status = 'COMPLETED'
                              AND a.Reference_ID = s.Sale_ID
                            ORDER BY a.Activity_ID DESC
                            LIMIT 1
                        ), 0)
                        + COALESCE((
                            SELECT SUM(si2.Price * si2.Quantity)
                            FROM sales_item si2
                            WHERE si2.Sale_ID = s.Sale_ID
                              AND si2.Status = 'SOLD'
                        ), 0)
                        WHEN EXISTS (SELECT 1 FROM sales_item si2 WHERE si2.Sale_ID = s.Sale_ID AND si2.Status = 'RETURNED')
                        THEN COALESCE((
                            SELECT SUM(si2.Price * si2.Quantity)
                            FROM sales_item si2
                            WHERE si2.Sale_ID = s.Sale_ID
                              AND si2.Status = 'RETURNED'
                        ), 0)
                        ELSE s.Total
                    END AS Sale_Total
                FROM sales s
                WHERE DATE(Revenue_Date) = ?
            ) sq ON s.Sale_ID = sq.Sale_ID
            WHERE DATE(s.Revenue_Date) = ? AND s.Status = 'COMPLETED'
        ");
        $stmt->execute([$z_date, $z_date]);
        $salesZ = $stmt->fetch(PDO::FETCH_ASSOC);

        $stmt = $conn->prepare("
            SELECT
                COALESCE(SUM(CASE WHEN Exchange_Difference < 0 THEN ABS(Exchange_Difference) ELSE 0 END), 0) AS Total_Returns,
                COALESCE(SUM(Exchange_Difference), 0) AS Exchange_Cash
            FROM activity
            WHERE Activity_Type = 'EXCHANGE' AND DATE(Transaction_Date) = ? AND Status = 'COMPLETED'
        ");
        $stmt->execute([$z_date]);
        $exchangeZ = $stmt->fetch(PDO::FETCH_ASSOC);

        $z_data = [
            'Total_Sales' => ($salesZ['Total_Sales'] ?? 0),
            'Total_VAT' => 0,
            'Total_Discounts' => ($salesZ['Total_Discounts'] ?? 0),
            'Total_Returns' => ($exchangeZ['Total_Returns'] ?? 0),
            'Net_Sales' => ($salesZ['Total_Sales'] ?? 0) + ($exchangeZ['Exchange_Cash'] ?? 0),
        ];

        // 2. Breakdown by payment method — include exchange cash movement using activity notes
        $stmt = $conn->prepare("SELECT Payment_Method, SUM(TotalAmount) as Total FROM (
                SELECT Payment_Method, Total as TotalAmount FROM sales
                WHERE DATE(Revenue_Date) = ? AND Status = 'COMPLETED'
                UNION ALL
                SELECT JSON_UNQUOTE(JSON_EXTRACT(Notes, '$.payment_method')) AS Payment_Method,
                       Exchange_Difference AS TotalAmount
                FROM activity
                WHERE Activity_Type = 'EXCHANGE' AND DATE(Transaction_Date) = ? AND Status = 'COMPLETED'
            ) t
            GROUP BY Payment_Method");
        $stmt->execute([$z_date, $z_date]);
        $payments = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

        $cash = $payments['CASH'] ?? 0;
        $gcash = $payments['GCASH'] ?? 0;
        $card = ($payments['CARD'] ?? 0) + ($payments['CREDIT'] ?? 0);

        // 3. Items count
        $stmt = $conn->prepare("SELECT SUM(si.Quantity) FROM sales_item si JOIN sales s ON si.Sale_ID = s.Sale_ID WHERE DATE(s.Revenue_Date) = ? AND s.Status = 'COMPLETED'");
        $stmt->execute([$z_date]);
        $items_sold = $stmt->fetchColumn() ?: 0;

        // 4. Save to z_reads
        $stmt = $conn->prepare("
            INSERT INTO z_reads (User_ID, Date, Total_Sales, Total_VAT, Total_Discounts, Total_Returns, Gross_Sales, Net_Sales, Cash_Sales, GCash_Sales, Card_Sales, Items_Sold, Transactions_Count)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $User_id,
            $z_date,
            $z_data['Total_Sales'] ?: 0,
            $z_data['Total_VAT'] ?: 0,
            $z_data['Total_Discounts'] ?: 0,
            $z_data['Total_Returns'] ?: 0,
            $z_data['Total_Sales'] ?: 0,
            $z_data['Net_Sales'] ?: 0,
            $cash,
            $gcash,
            $card,
            $items_sold,
            $z_data['Trans_Count'] ?: 0
        ]);

        // 5. Close all shifts for this date
        $stmt = $conn->prepare("UPDATE cash_drawer SET Status = 'CLOSED', Closed_At = NOW() WHERE DATE(Opened_At) = ? AND Status = 'OPEN'");
        $stmt->execute([$z_date]);

        $_SESSION['successMsg'] = "Z-Read report for $z_date generated and day closed successfully.";
        header("Location: reports.php?report_type=z_read&date=$z_date");
        exit;
    } catch (PDOException $e) {
        $error_msg = "Error generating Z-Read: " . $e->getMessage();
    }
}



// Only load categories and brands if needed for current report type
if (in_array($report_type, ['product_sales', 'inventory_analytics', 'category_sales', 'product_catalog', 'stock_performance', 'stock_movement'])) {
    $categories = $conn->query("SELECT * FROM category ORDER BY Category_Name")->fetchAll(PDO::FETCH_ASSOC);
    $brands = $conn->query("SELECT DISTINCT Brand FROM products ORDER BY Brand")->fetchAll(PDO::FETCH_ASSOC);
}
// Product-catalog options for the Inventory Movement product filter tab
$smProducts = [];
if ($report_type === 'stock_movement') {
    $smProducts = $conn->query("SELECT Product_ID, Brand, Product_Name FROM products ORDER BY Brand, Product_Name")->fetchAll(PDO::FETCH_ASSOC);
}

try {
    $p = isset($_GET['p']) && (int) $_GET['p'] > 0 ? (int) $_GET['p'] : 1;
    $limit = 10; // Exactly 10 items per page
    $offset = ($p - 1) * $limit;
    $totalRecords = 0;
    $totalPages = 1;

    switch ($report_type) {
        case 'product_catalog':
            $reportTitle = 'Product Catalog';
            $reportDescription = 'Full inventory of products including availability and out-of-stock items';

            $whereConditions = ["1=1"];
            $params = [];

            if ($brand_filter) {
                $whereConditions[] = "p.Brand = :brand";
                $params[':brand'] = $brand_filter;
            }
            if ($category_filter) {
                $whereConditions[] = "p.Category_ID = :category";
                $params[':category'] = $category_filter;
            }

            $sql = "
                SELECT 
                    p.*,
                    c.Category_Name,
                    COUNT(DISTINCT pv.Variant_ID) as Variant_Count,
                    COALESCE(SUM(i.Quantity_In_Stock), 0) as Total_Stock
                FROM products p
                INNER JOIN category c ON p.Category_ID = c.Category_ID
                LEFT JOIN product_variants pv ON p.Product_ID = pv.Product_ID
                LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
                WHERE " . implode(" AND ", $whereConditions) . "
                GROUP BY p.Product_ID
                ORDER BY p.Product_Name
            ";
            $stmt = $conn->prepare($sql);
            $stmt->execute($params);
            $allCatalogData = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $totalRecords = count($allCatalogData);
            $totalPages = $render_full_table ? 1 : max(1, ceil($totalRecords / $limit));
            $reportData = $render_full_table ? $allCatalogData : array_slice($allCatalogData, $offset, $limit);
            break;

        case 'transaction_history':
            $reportTitle = 'Transaction History';
            $reportDescription = 'Detailed sales transactions with void controls and status tracking';

            $countSql = "SELECT COUNT(*) FROM sales WHERE 1=1";
            $countParams = [];
            if ($is_date_filter) {
                $countSql .= " AND Revenue_Date BETWEEN :date_from AND :date_to";
                $countParams[':date_from'] = $date_from . ' 00:00:00';
                $countParams[':date_to'] = $date_to . ' 23:59:59';
            }
            if ($status_filter !== 'all') {
                $countSql .= " AND Status = :status_filter";
                $countParams[':status_filter'] = $status_filter === 'VOID' ? 'VOIDED' : $status_filter;
            }
            $countStmt = $conn->prepare($countSql);
            $countStmt->execute($countParams);
            $totalRecords = $countStmt->fetchColumn();
            $totalPages = $render_full_table ? 1 : max(1, ceil($totalRecords / $limit));

            $sql = "
                SELECT 
                    s.Sale_ID,
                    s.Transaction_Number,
                    DATE_FORMAT(s.Sale_Date, '%Y-%m-%d %h:%i %p') as Sale_Date,
                    s.Subtotal,
                    s.Total,
                    s.Discount_Amount,
                    s.Amount_Paid,
                    s.Change_Amount,
                    s.Payment_Method,
                    s.is_Online,
                    CASE WHEN s.Status = 'VOIDED' THEN 'VOID TRANSACTION' ELSE s.Status END as Status,
                    COALESCE(CONCAT(h.First_Name, ' ', h.Last_Name), CONCAT(u.First_Name, ' ', u.Last_Name), 'Unassigned') as Cashier,
                    COALESCE(
                        NULLIF(TRIM(c.FB_Name), ''),
                        NULLIF(TRIM(CONCAT_WS(' ', c.First_Name, c.Last_Name)), ''),
                        NULLIF(TRIM(c.Full_Name), ''),
                        'Walk-in Customer'
                    ) as Customer_Name,
                    (SELECT COUNT(*) FROM sales_item WHERE Sale_ID = s.Sale_ID) as Total_Items
                FROM sales s
                LEFT JOIN users h ON s.Handled_By = h.User_ID
                LEFT JOIN users u ON s.User_ID = u.User_ID
                LEFT JOIN customer c ON s.Customer_ID = c.Customer_ID
                WHERE 1=1";
            if ($is_date_filter) {
                $sql .= " AND s.Revenue_Date BETWEEN :date_from AND :date_to";
            }
            if ($status_filter !== 'all') {
                $sql .= " AND s.Status = :status_filter";
            }
            $sql .= "
                ORDER BY s.Sale_Date DESC";
            if (!$render_full_table) {
                $sql .= "
                    LIMIT :limit OFFSET :offset";
            }

            $stmt = $conn->prepare($sql);
            if ($is_date_filter) {
                $stmt->bindValue(':date_from', $date_from . ' 00:00:00');
                $stmt->bindValue(':date_to', $date_to . ' 23:59:59');
            }
            if ($status_filter !== 'all') {
                $stmt->bindValue(':status_filter', $status_filter === 'VOID' ? 'VOIDED' : $status_filter);
            }
            if (!$render_full_table) {
                $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
                $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            }
            $stmt->execute();
            $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);

            break;

        case 'sales_summary':
            $reportTitle = 'Sales Dashboard';
            $reportDescription = 'General business performance and summaries';

            // 1. Get total records for pagination
            // Uses the same Revenue_Date window and status predicate as every other
            // sales surface, so the row list can never disagree with the counts.
            $countSql = "SELECT COUNT(*) FROM sales WHERE " . $salesStatusCond;
            $countParams = [];
            if ($is_date_filter) {
                $countSql .= " AND Revenue_Date BETWEEN :date_from AND :date_to";
                $countParams[':date_from'] = $date_from . ' 00:00:00';
                $countParams[':date_to'] = $date_to . ' 23:59:59';
            }
            $countStmt = $conn->prepare($countSql);
            $countStmt->execute($countParams);
            $totalRecords = $countStmt->fetchColumn();
            $totalPages = $render_full_table ? 1 : max(1, ceil($totalRecords / $limit));

            // 2. Main paginated transactions query
            $sql = "
                SELECT 
                    s.Sale_ID,
                    s.Transaction_Number,
                    DATE_FORMAT(s.Revenue_Date, '%Y-%m-%d %h:%i %p') as Sale_Date,
                    s.Subtotal,
                    s.Total,
                    s.Discount_Amount,
                    s.Amount_Paid,
                    s.Change_Amount,
                    s.Payment_Method,
                    s.is_Online,
                    CASE WHEN s.Status = 'VOIDED' THEN 'VOID TRANSACTION' ELSE s.Status END as Status,
                    COALESCE(CONCAT(h.First_Name, ' ', h.Last_Name), CONCAT(u.First_Name, ' ', u.Last_Name), 'Unassigned') as Cashier,
                    COALESCE(
                        NULLIF(TRIM(c.FB_Name), ''),
                        NULLIF(TRIM(CONCAT_WS(' ', c.First_Name, c.Last_Name)), ''),
                        NULLIF(TRIM(c.Full_Name), ''),
                        'Walk-in Customer'
                    ) as Customer_Name,
                    (SELECT COUNT(*) FROM sales_item WHERE Sale_ID = s.Sale_ID) as Total_Items
                FROM sales s
                LEFT JOIN users h ON s.Handled_By = h.User_ID
                LEFT JOIN users u ON s.User_ID = u.User_ID
                LEFT JOIN customer c ON s.Customer_ID = c.Customer_ID
                WHERE " . $salesStatusCondS;
            if ($is_date_filter) {
                $sql .= " AND s.Revenue_Date BETWEEN :date_from AND :date_to";
            }
            $sql .= "
                ORDER BY s.Revenue_Date DESC";
            if (!$render_full_table) {
                $sql .= "
                    LIMIT :limit OFFSET :offset";
            }

            $stmt = $conn->prepare($sql);
            if ($is_date_filter) {
                $stmt->bindValue(':date_from', $date_from . ' 00:00:00');
                $stmt->bindValue(':date_to', $date_to . ' 23:59:59');
            }
            if (!$render_full_table) {
                $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
                $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            }
            $stmt->execute();
            $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // 3. Advanced Metrics (Gross, Net, Online/Walkin, Returns) - Using same logic as sales.php metrics
            $dateCondition = $is_date_filter ? "Revenue_Date BETWEEN :date_from AND :date_to" : "1=1";
            $actDateCondition = $is_date_filter ? "Transaction_Date BETWEEN :date_from AND :date_to" : "1=1";
            // Profit must use each sold unit's historical batch cost, not the product's latest cost.
            $histCostSalesAgg = historicalBatchCostExpr('si', 'sales', 'p.Cost_Price');
            $metricsSql = "
                SELECT 
                    SUM(CASE WHEN {$salesStatusCond} THEN Subtotal ELSE 0 END) as Gross_Sales,
                    COALESCE((
                        SELECT SUM(CASE WHEN {$salesStatusCondSq} THEN sq.Sale_Total ELSE 0 END)
                        FROM (
                            SELECT
                                s.Sale_ID,
                                s.Status,
                                CASE
                                    WHEN s.Status = 'EXCHANGED' THEN COALESCE((
                                        SELECT SUM(ad.Unit_Price * ad.Quantity)
                                        FROM activity_details ad
                                        JOIN activity a ON a.Activity_ID = ad.Activity_ID
                                        WHERE a.Activity_Type = 'EXCHANGE'
                                          AND a.Status = 'COMPLETED'
                                          AND a.Reference_ID = s.Sale_ID
                                        ORDER BY a.Activity_ID DESC
                                        LIMIT 1
                                    ), 0)
                                    + COALESCE((
                                        SELECT SUM(si2.Price * si2.Quantity)
                                        FROM sales_item si2
                                        WHERE si2.Sale_ID = s.Sale_ID
                                          AND si2.Status = 'SOLD'
                                    ), 0)
                                    WHEN EXISTS (SELECT 1 FROM sales_item si2 WHERE si2.Sale_ID = s.Sale_ID AND si2.Status = 'RETURNED')
                                    THEN COALESCE((
                                        SELECT SUM(si2.Price * si2.Quantity)
                                        FROM sales_item si2
                                        WHERE si2.Sale_ID = s.Sale_ID
                                          AND si2.Status = 'RETURNED'
                                    ), 0)
                                    ELSE s.Total
                                END AS Sale_Total
                            FROM sales s
                            WHERE $dateCondition
                        ) sq
                    ), 0)
                    + COALESCE((SELECT SUM(Exchange_Difference) FROM activity WHERE Activity_Type = 'EXCHANGE' AND $actDateCondition AND Status = 'COMPLETED'), 0) as Net_Sales,
                    COALESCE((
                        SELECT SUM(CASE WHEN {$salesStatusCondSq} THEN sq.Sale_Total ELSE 0 END)
                        FROM (
                            SELECT
                                s.Sale_ID,
                                s.Status,
                                CASE
                                    WHEN s.Status = 'EXCHANGED' THEN COALESCE((
                                        SELECT SUM(ad.Unit_Price * ad.Quantity)
                                        FROM activity_details ad
                                        JOIN activity a ON a.Activity_ID = ad.Activity_ID
                                        WHERE a.Activity_Type = 'EXCHANGE'
                                          AND a.Status = 'COMPLETED'
                                          AND a.Reference_ID = s.Sale_ID
                                        ORDER BY a.Activity_ID DESC
                                        LIMIT 1
                                    ), 0)
                                    + COALESCE((
                                        SELECT SUM(si2.Price * si2.Quantity)
                                        FROM sales_item si2
                                        WHERE si2.Sale_ID = s.Sale_ID
                                          AND si2.Status = 'SOLD'
                                    ), 0)
                                    WHEN EXISTS (SELECT 1 FROM sales_item si2 WHERE si2.Sale_ID = s.Sale_ID AND si2.Status = 'RETURNED')
                                    THEN COALESCE((
                                        SELECT SUM(si2.Price * si2.Quantity)
                                        FROM sales_item si2
                                        WHERE si2.Sale_ID = s.Sale_ID
                                          AND si2.Status = 'RETURNED'
                                    ), 0)
                                    ELSE s.Total
                                END AS Sale_Total
                            FROM sales s
                            WHERE $dateCondition
                        ) sq
                    ), 0)
                    + COALESCE((SELECT SUM(Exchange_Difference) FROM activity WHERE Activity_Type = 'EXCHANGE' AND $actDateCondition AND Status = 'COMPLETED'), 0) as Total_Sales,
                    COUNT(CASE WHEN Status = 'REFUNDED' OR Status = 'CANCELLED' OR Status = 'Cancelled' THEN 1 END) as Refund_Count,
                    SUM(CASE WHEN Status = 'REFUNDED' OR Status = 'CANCELLED' OR Status = 'Cancelled' THEN Subtotal ELSE 0 END) as Refund_Amount,
                    COUNT(CASE WHEN {$salesStatusCond} THEN Sale_ID END) as Total_Trans,
                    SUM(CASE WHEN is_Online = 'Yes' AND {$salesStatusCond} THEN 1 ELSE 0 END) as Total_Online,
                    SUM(CASE WHEN is_Online = 'No' AND {$salesStatusCond} THEN 1 ELSE 0 END) as Total_Walkin,
                    SUM(CASE WHEN {$salesStatusCond} THEN Subtotal - (SELECT SUM(si.Quantity * ({$histCostSalesAgg})) FROM sales_item si JOIN products p ON (SELECT Product_ID FROM product_variants WHERE Variant_ID = si.Variant_ID) = p.Product_ID WHERE si.Sale_ID = sales.Sale_ID) ELSE 0 END) as Total_Profit
                FROM sales
                WHERE $dateCondition
            ";
            $metricsParams = [];
            if ($is_date_filter) {
                $metricsParams[':date_from'] = $date_from . ' 00:00:00';
                $metricsParams[':date_to'] = $date_to . ' 23:59:59';
            }
            $metricsStmt = $conn->prepare($metricsSql);
            $metricsStmt->execute($metricsParams);
            $metrics = $metricsStmt->fetch(PDO::FETCH_ASSOC);

            $summary['gross_sales'] = $metrics['Total_Sales'] ?? ($metrics['Net_Sales'] ?? 0);
            $summary['net_sales'] = $metrics['Net_Sales'] ?? 0;
            $summary['total_transactions'] = $metrics['Total_Trans'] ?? 0;
            $summary['total_online'] = $metrics['Total_Online'] ?? 0;
            $summary['total_walkin'] = $metrics['Total_Walkin'] ?? 0;
            $summary['refund_count'] = $metrics['Refund_Count'] ?? 0;
            $summary['refund_amount'] = $metrics['Refund_Amount'] ?? 0;
            $summary['total_profit'] = $metrics['Total_Profit'] ?? 0;

            // 4. Top 5 Selling Products
            $topDateCond = $is_date_filter ? "s.Revenue_Date BETWEEN :date_from AND :date_to AND" : "";
            $topProductsSql = "
                SELECT p.Product_Name, SUM(si.Quantity) as Sold, SUM(si.Subtotal) as Revenue
                FROM sales s
                JOIN sales_item si ON s.Sale_ID = si.Sale_ID
                JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
                JOIN products p ON pv.Product_ID = p.Product_ID
                WHERE $topDateCond {$salesStatusCondS}
                GROUP BY p.Product_ID
                ORDER BY Sold DESC
                LIMIT 5
            ";
            $topProductsStmt = $conn->prepare($topProductsSql);
            $topParams = [];
            if ($is_date_filter) {
                $topParams[':date_from'] = $date_from . ' 00:00:00';
                $topParams[':date_to'] = $date_to . ' 23:59:59';
            }
            $topProductsStmt->execute($topParams);
            $summary['top_products'] = $topProductsStmt->fetchAll(PDO::FETCH_ASSOC);

            // 5. Sales Trend (Growth Analysis)
            $trendDateCond = $is_date_filter ? "Revenue_Date BETWEEN :date_from AND :date_to AND" : "";
            $trendActDateCond = $is_date_filter ? "Transaction_Date BETWEEN :date_from AND :date_to AND" : "";
            $trendSql = "
                SELECT Day, SUM(Total) AS Total FROM (
                    SELECT DATE(Revenue_Date) as Day, Total FROM sales
                    WHERE $trendDateCond {$salesStatusCond}
                    UNION ALL
                    SELECT DATE(Transaction_Date) as Day, Exchange_Difference AS Total
                    FROM activity
                    WHERE $trendActDateCond Activity_Type = 'EXCHANGE' AND Status = 'COMPLETED'
                ) t
                GROUP BY Day
                ORDER BY Day ASC
            ";
            $trendStmt = $conn->prepare($trendSql);
            $trendParams = [];
            if ($is_date_filter) {
                $trendParams[':date_from'] = $date_from . ' 00:00:00';
                $trendParams[':date_to'] = $date_to . ' 23:59:59';
            }
            $trendStmt->execute($trendParams);
            $summary['trends'] = $trendStmt->fetchAll(PDO::FETCH_ASSOC);
            break;



        case 'product_sales':
            $reportTitle = 'Sales by Item & Profit';
            $reportDescription = 'Detailed profitability for every shoe variant';

            $whereConditions = ["1=1"];
            $params = [];
            if ($is_date_filter) {
                $whereConditions[] = "s.Revenue_Date BETWEEN :date_from AND :date_to";
                $params[':date_from'] = $date_from . ' 00:00:00';
                $params[':date_to'] = $date_to . ' 23:59:59';
            }

            if ($category_filter) {
                $whereConditions[] = "p.Category_ID = :category";
                $params[':category'] = $category_filter;
            }

            if ($brand_filter) {
                $whereConditions[] = "p.Brand = :brand";
                $params[':brand'] = $brand_filter;
            }

            // Per-unit profit uses each sold unit's historical batch cost, not the product's latest cost.
            $histCostVariant = historicalBatchCostExpr('si', 's', 'p.Cost_Price');
            $sql = "
                SELECT 
                    p.Brand,
                    p.Product_Name,
                    cat.Category_Name,
                    pv.SKU,
                    CONCAT(sz.Size, ' ', sz.Size_Unit) as Size,
                    c.Color_Name,
                    SUM(si.Quantity) as Units_Sold,
                    ROUND(SUM(({$histCostVariant}) * si.Quantity) / NULLIF(SUM(si.Quantity), 0), 2) as Cost_Price,
                    si.Price as Selling_Price,
                    SUM(si.Subtotal) as Total_Revenue,
                    SUM((si.Price - ({$histCostVariant})) * si.Quantity) as Total_Profit,
                    ROUND((SUM((si.Price - ({$histCostVariant})) * si.Quantity) / SUM(si.Subtotal)) * 100, 2) as Profit_Margin
                FROM sales s
                INNER JOIN sales_item si ON s.Sale_ID = si.Sale_ID
                INNER JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
                INNER JOIN products p ON pv.Product_ID = p.Product_ID
                INNER JOIN category cat ON p.Category_ID = cat.Category_ID
                LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
                LEFT JOIN colors c ON pv.Color_ID = c.Color_ID
                WHERE " . implode(" AND ", $whereConditions) . "
                AND s.Status = 'COMPLETED'
                GROUP BY pv.Variant_ID
                ORDER BY Units_Sold DESC
            ";

            $stmt = $conn->prepare($sql);
            $stmt->execute($params);
            $allProductSalesData = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $summary['total_units'] = array_sum(array_column($allProductSalesData, 'Units_Sold'));
            $summary['total_revenue'] = array_sum(array_column($allProductSalesData, 'Total_Revenue'));
            $summary['total_profit'] = array_sum(array_column($allProductSalesData, 'Total_Profit'));
            $summary['avg_profit_margin'] = $summary['total_revenue'] > 0 ?
                ($summary['total_profit'] / $summary['total_revenue']) * 100 : 0;

            $totalRecords = count($allProductSalesData);
            $totalPages = $render_full_table ? 1 : max(1, ceil($totalRecords / $limit));
            $reportData = $render_full_table ? $allProductSalesData : array_slice($allProductSalesData, $offset, $limit);
            break;



        // Consolidated into Sales Dashboard




        case 'purchase_orders':
            $reportTitle = 'Purchase Orders Report';
            $reportDescription = 'Supplier orders and delivery tracking';

            $whereConditions = ["1=1"];
            $params = [];
            if ($is_date_filter) {
                $whereConditions[] = "po.Order_Date BETWEEN :date_from AND :date_to";
                $params[':date_from'] = $date_from . ' 00:00:00';
                $params[':date_to'] = $date_to . ' 23:59:59';
            }

            $poStatusExpr = "
                CASE 
                    WHEN SUM(CASE WHEN po.Status = 'PENDING' THEN 1 ELSE 0 END) > 0 THEN 'PENDING'
                    WHEN SUM(CASE WHEN po.Status = 'CANCELLED' THEN 1 ELSE 0 END) = COUNT(*) THEN 'CANCELLED'
                    WHEN SUM(CASE WHEN po.Status = 'REJECTED' THEN 1 ELSE 0 END) = COUNT(*) THEN 'REJECTED'
                    WHEN SUM(CASE WHEN po.Status = 'RECEIVED' THEN 1 ELSE 0 END) = COUNT(*) THEN 'RECEIVED'
                    WHEN SUM(CASE WHEN po.Status = 'APPROVED' THEN 1 ELSE 0 END) > 0 THEN 'APPROVED'
                    ELSE COALESCE(NULLIF(MIN(po.Status), ''), 'PENDING')
                END
            ";

            $sql = "
                SELECT 
                    po.PO_Number,
                    MAX(s.Supplier_Name) as Supplier_Name,
                    DATE_FORMAT(MAX(po.Order_Date), '%Y-%m-%d') as Order_Date,
                    DATE_FORMAT(MIN(po.Expected_Date), '%Y-%m-%d') as Expected_Delivery,
                    DATE_FORMAT(MAX(po.Received_Date), '%Y-%m-%d') as Actual_Delivery,
                    SUM(po.Total_Cost) as Subtotal,
                    {$poStatusExpr} AS Status,
                    'PAID' as Payment_Status,
                    CONCAT(MAX(u.First_Name), ' ', MAX(u.Last_Name)) as Ordered_By,
                    COUNT(*) as Total_Items,
                    SUM(po.Quantity_Ordered) as Total_Quantity
                FROM purchase_orders po
                LEFT JOIN users u ON po.User_ID = u.User_ID
                LEFT JOIN supplier s ON po.Supplier_ID = s.Supplier_ID
                WHERE " . implode(" AND ", $whereConditions) . "
                GROUP BY po.PO_Number
                ORDER BY MAX(po.Order_Date) DESC
            ";

            $stmt = $conn->prepare($sql);
            $stmt->execute($params);
            $allPOData = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $summary['total_orders'] = count($allPOData);
            $summary['subtotal'] = array_sum(array_column($allPOData, 'Subtotal'));
            $summary['pending'] = count(array_filter($allPOData, function ($item) {
                return $item['Status'] == 'PENDING';
            }));
            $summary['approved'] = count(array_filter($allPOData, function ($item) {
                return $item['Status'] == 'APPROVED';
            }));
            $summary['delivered'] = count(array_filter($allPOData, function ($item) {
                return $item['Status'] == 'RECEIVED';
            }));
            $summary['cancelled'] = count(array_filter($allPOData, function ($item) {
                return $item['Status'] == 'CANCELLED';
            }));
            $summary['rejected'] = count(array_filter($allPOData, function ($item) {
                return $item['Status'] == 'REJECTED';
            }));
            $summary['total_items'] = array_sum(array_column($allPOData, 'Total_Quantity'));

            $totalRecords = count($allPOData);
            $totalPages = $render_full_table ? 1 : max(1, ceil($totalRecords / $limit));
            $reportData = $render_full_table ? $allPOData : array_slice($allPOData, $offset, $limit);
            break;

        case 'x_read':
            $reportTitle = 'Shift Report';
            $reportDescription = $Role === 'CASHIER'
                ? 'All transactions processed by you, including walk-in and online customer orders.'
                : 'Sales for the current cashier shift';

            if ($Role === 'CASHIER') {
                // Same revenue window and status rules as every other sales surface:
                // the day comes from Revenue_Date and the shared status predicate
                // decides what counts, so this role can never report a different
                // figure for the same selected date. Only the ownership scope below
                // is Cashier-specific.
                $dateClause = " AND DATE(s.Revenue_Date) = CURDATE() ";
                $statusClause = " AND {$salesStatusCondS} ";
                $channelClause = '';
                $countParams = [':cashier_id' => $User_id];

                if ($is_date_filter) {
                    $dateClause = " AND s.Revenue_Date BETWEEN :date_from AND :date_to ";
                    $countParams[':date_from'] = $date_from . ' 00:00:00';
                    $countParams[':date_to'] = $date_to . ' 23:59:59';
                }

                if ($channel_filter === 'walk_in') {
                    $channelClause = " AND s.is_Online = 'No' ";
                } elseif ($channel_filter === 'online') {
                    $channelClause = " AND s.is_Online = 'Yes' ";
                }

                $countSql = "
                    SELECT COUNT(*)
                    FROM sales s
                    WHERE (s.Handled_By = :cashier_id OR (s.Handled_By IS NULL AND s.User_ID = :cashier_id))
                    $statusClause
                    $dateClause
                    $channelClause
                ";
                $countStmt = $conn->prepare($countSql);
                $countStmt->execute($countParams);
                $totalRecords = (int) $countStmt->fetchColumn();
                $totalPages = max(1, (int) ceil($totalRecords / $limit));

                $sql = "
                    SELECT
                        s.Sale_ID,
                        s.Transaction_Number,
                        DATE_FORMAT(s.Revenue_Date, '%Y-%m-%d %h:%i %p') AS Sale_Date,
                        COALESCE(
                            NULLIF(TRIM(c.FB_Name), ''),
                            NULLIF(TRIM(CONCAT_WS(' ', c.First_Name, c.Last_Name)), ''),
                            NULLIF(TRIM(c.Full_Name), ''),
                            'Walk-in Customer'
                        ) AS Customer_Name,
                        s.is_Online,
                        s.Payment_Method,
                        s.Total,
                        s.Subtotal,
                        s.Discount_Amount,
                        CASE WHEN s.Status = 'VOIDED' THEN 'VOID TRANSACTION' ELSE s.Status END AS Status,
                        COALESCE(CONCAT(h.First_Name, ' ', h.Last_Name), CONCAT(u.First_Name, ' ', u.Last_Name), 'Unassigned') AS Cashier,
                        (SELECT COUNT(*) FROM sales_item WHERE Sale_ID = s.Sale_ID) AS Total_Items
                    FROM sales s
                    LEFT JOIN users h ON s.Handled_By = h.User_ID
                    LEFT JOIN users u ON s.User_ID = u.User_ID
                    LEFT JOIN customer c ON s.Customer_ID = c.Customer_ID
                    WHERE (s.Handled_By = :cashier_id OR (s.Handled_By IS NULL AND s.User_ID = :cashier_id))
                    $statusClause
                    $dateClause
                    $channelClause
                    ORDER BY s.Revenue_Date DESC
                    " . (!$render_full_table ? "LIMIT :limit OFFSET :offset" : "") . "
                ";

                $stmt = $conn->prepare($sql);
                $stmt->bindValue(':cashier_id', $User_id, PDO::PARAM_INT);
                if ($is_date_filter) {
                    $stmt->bindValue(':date_from', $date_from . ' 00:00:00');
                    $stmt->bindValue(':date_to', $date_to . ' 23:59:59');
                }
                if (!$render_full_table) {
                    $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
                    $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
                }
                $stmt->execute();
                $reportData = $stmt->fetchAll(PDO::FETCH_ASSOC);

                $summary['total_transactions'] = count($reportData);
                $summary['total_sales'] = array_sum(array_map(fn($row) => (float) ($row['Total'] ?? 0), $reportData));
                $summary['trans_count'] = $summary['total_transactions'];
                $summary['walkin_count'] = count(array_filter($reportData, fn($row) => strtoupper(trim((string) ($row['is_Online'] ?? 'No'))) === 'NO'));
                $summary['online_count'] = count(array_filter($reportData, fn($row) => strtoupper(trim((string) ($row['is_Online'] ?? 'No'))) === 'YES'));
                $summary['total_items'] = array_sum(array_map(fn($row) => (int) ($row['Total_Items'] ?? 0), $reportData));
                $summary['payments'] = [];
                $summary['opening_balance'] = 0;
                $summary['total_refunds'] = 0;
                $summary['items_count'] = $summary['total_items'];
            } else {
                // Get current open drawer if no drawer_id specified
                $drawer_id = $_GET['drawer_id'] ?? null;
                if (!$drawer_id) {
                    $stmt = $conn->prepare("SELECT Drawer_ID FROM cash_drawer WHERE Status = 'OPEN' ORDER BY Opened_At DESC LIMIT 1");
                    $stmt->execute();
                    $drawer_id = $stmt->fetchColumn();
                }

                if ($drawer_id) {
                    $sql = "
                        SELECT 
                            cd.*, 
                            u.First_Name, u.Last_Name,
                            COALESCE((
                                SELECT SUM(CASE WHEN {$salesStatusCondSq} THEN sq.Sale_Total ELSE 0 END)
                                FROM (
                                    SELECT
                                        s.Sale_ID,
                                        s.Status,
                                        CASE
                                            WHEN s.Status = 'EXCHANGED' THEN COALESCE((
                                                SELECT SUM(ad.Unit_Price * ad.Quantity)
                                                FROM activity_details ad
                                                JOIN activity a ON a.Activity_ID = ad.Activity_ID
                                                WHERE a.Activity_Type = 'EXCHANGE'
                                                  AND a.Status = 'COMPLETED'
                                                  AND a.Reference_ID = s.Sale_ID
                                                ORDER BY a.Activity_ID DESC
                                                LIMIT 1
                                            ), 0)
                                            + COALESCE((
                                                SELECT SUM(si2.Price * si2.Quantity)
                                                FROM sales_item si2
                                                WHERE si2.Sale_ID = s.Sale_ID
                                                  AND si2.Status = 'SOLD'
                                            ), 0)
                                            WHEN EXISTS (SELECT 1 FROM sales_item si2 WHERE si2.Sale_ID = s.Sale_ID AND si2.Status = 'RETURNED')
                                            THEN COALESCE((
                                                SELECT SUM(si2.Price * si2.Quantity)
                                                FROM sales_item si2
                                                WHERE si2.Sale_ID = s.Sale_ID
                                                  AND si2.Status = 'RETURNED'
                                            ), 0)
                                            ELSE s.Total
                                        END AS Sale_Total
                                    FROM sales s
                                    WHERE s.Drawer_ID = cd.Drawer_ID
                                ) sq
                            ), 0)
                            + COALESCE((SELECT SUM(Exchange_Difference) FROM activity WHERE Activity_Type = 'EXCHANGE' AND JSON_UNQUOTE(JSON_EXTRACT(Notes, '$.drawer_id')) = cd.Drawer_ID AND Status = 'COMPLETED'), 0) as Total_Sales,
                            (SELECT COALESCE(ABS(SUM(CASE WHEN Exchange_Difference < 0 THEN Exchange_Difference ELSE 0 END)), 0) FROM activity WHERE Activity_Type = 'EXCHANGE' AND JSON_UNQUOTE(JSON_EXTRACT(Notes, '$.drawer_id')) = cd.Drawer_ID AND Status = 'COMPLETED') as Total_Refunds,
                            (SELECT COUNT(*) FROM sales WHERE Drawer_ID = cd.Drawer_ID AND {$salesStatusCond})
                            + (SELECT COUNT(*) FROM activity WHERE Activity_Type = 'EXCHANGE' AND JSON_UNQUOTE(JSON_EXTRACT(Notes, '$.drawer_id')) = cd.Drawer_ID AND Status = 'COMPLETED') as Trans_Count,
                            (SELECT COALESCE(SUM(Quantity), 0) FROM sales_item si JOIN sales s ON si.Sale_ID = s.Sale_ID WHERE s.Drawer_ID = cd.Drawer_ID AND {$salesStatusCondS})
                            + (SELECT COALESCE(SUM(ad.Quantity), 0) FROM activity_details ad JOIN activity a ON ad.Activity_ID = a.Activity_ID WHERE a.Activity_Type = 'EXCHANGE' AND JSON_UNQUOTE(JSON_EXTRACT(a.Notes, '$.drawer_id')) = cd.Drawer_ID AND a.Status = 'COMPLETED') as Items_Count
                        FROM cash_drawer cd
                        JOIN users u ON cd.User_ID = u.User_ID
                        WHERE cd.Drawer_ID = ?
                    ";
                    $stmt = $conn->prepare($sql);
                    $stmt->execute([$drawer_id]);
                    $drawer = $stmt->fetch(PDO::FETCH_ASSOC);

                    if ($drawer) {
                        $reportData = [$drawer];
                        $summary['opening_balance'] = $drawer['Opening_Balance'];
                        $summary['total_sales'] = $drawer['Total_Sales'] ?? 0;
                        $summary['total_refunds'] = $drawer['Total_Refunds'] ?? 0;
                        $summary['trans_count'] = $drawer['Trans_Count'] ?? 0;
                        $summary['items_count'] = $drawer['Items_Count'] ?? 0;

                        // Payment breakdown — for exchanges, only count the actual cash movement (Exchange_Difference)
                        $stmt = $conn->prepare("SELECT Payment_Method, SUM(TotalAmount) AS Total FROM (
                                SELECT Payment_Method, Total AS TotalAmount FROM sales
                                WHERE Drawer_ID = ? AND {$salesStatusCond}
                                UNION ALL
                                SELECT JSON_UNQUOTE(JSON_EXTRACT(Notes, '$.payment_method')) AS Payment_Method,
                                       GREATEST(0.00, Exchange_Difference) AS TotalAmount
                                FROM activity
                                WHERE Activity_Type = 'EXCHANGE' AND JSON_UNQUOTE(JSON_EXTRACT(Notes, '$.drawer_id')) = ? AND Status = 'COMPLETED'
                            ) t
                            GROUP BY Payment_Method");
                        $stmt->execute([$drawer_id, $drawer_id]);
                        $summary['payments'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    }
                } else {
                    $error_msg = "No active shift found.";
                }
            }
            break;

        case 'z_read':
            $reportTitle = 'Closing Report';
            $reportDescription = 'Final summary for day-end reconciliation';

            $target_date = $_GET['date'] ?? date('Y-m-d');

            // Check if Z-Read already exists for this date
            try {
                $stmt = $conn->prepare("SELECT * FROM z_reads WHERE Date = ?");
                $stmt->execute([$target_date]);
                $existing_z = $stmt->fetch(PDO::FETCH_ASSOC);
            } catch (PDOException $e) {
                if (stripos($e->getMessage(), 'z_reads') !== false) {
                    $existing_z = false;
                } else {
                    throw $e;
                }
            }

            if ($existing_z) {
                $reportData = [$existing_z];
                $summary = $existing_z;
            } else {
                // Aggregate from sales for the date - Using same logic as sales.php metrics
                $sql = "
                    SELECT
                        (SELECT COUNT(*) FROM sales WHERE DATE(Revenue_Date) = :date AND STATUS = 'COMPLETED')
                        + (SELECT COUNT(*) FROM activity WHERE Activity_Type = 'EXCHANGE' AND DATE(Transaction_Date) = :date AND Status = 'COMPLETED') as Trans_Count,
                        COALESCE((
                            SELECT SUM(CASE WHEN {$salesStatusCondSq} THEN sq.Sale_Total ELSE 0 END)
                            FROM (
                                SELECT
                                    s.Sale_ID,
                                    s.Status,
                                    CASE
                                        WHEN s.Status = 'EXCHANGED' THEN COALESCE((
                                            SELECT SUM(ad.Unit_Price * ad.Quantity)
                                            FROM activity_details ad
                                            JOIN activity a ON a.Activity_ID = ad.Activity_ID
                                            WHERE a.Activity_Type = 'EXCHANGE'
                                              AND a.Status = 'COMPLETED'
                                              AND a.Reference_ID = s.Sale_ID
                                            ORDER BY a.Activity_ID DESC
                                            LIMIT 1
                                        ), 0)
                                        + COALESCE((
                                            SELECT SUM(si2.Price * si2.Quantity)
                                            FROM sales_item si2
                                            WHERE si2.Sale_ID = s.Sale_ID
                                              AND si2.Status = 'SOLD'
                                        ), 0)
                                        WHEN EXISTS (SELECT 1 FROM sales_item si2 WHERE si2.Sale_ID = s.Sale_ID AND si2.Status = 'RETURNED')
                                        THEN COALESCE((
                                            SELECT SUM(si2.Price * si2.Quantity)
                                            FROM sales_item si2
                                            WHERE si2.Sale_ID = s.Sale_ID
                                              AND si2.Status = 'RETURNED'
                                        ), 0)
                                        ELSE s.Total
                                    END AS Sale_Total
                                FROM sales s
                                WHERE DATE(s.Revenue_Date) = :date
                            ) sq
                        ), 0)
                        + COALESCE((SELECT SUM(Exchange_Difference) FROM activity WHERE Activity_Type = 'EXCHANGE' AND DATE(Transaction_Date) = :date AND Status = 'COMPLETED'), 0) as Total_Sales,
                        0 as Total_VAT,
                        (SELECT COALESCE(SUM(Discount_Amount), 0) FROM sales WHERE DATE(Revenue_Date) = :date AND STATUS = 'COMPLETED') as Total_Discounts,
                        COALESCE(ABS((SELECT COALESCE(SUM(CASE WHEN Exchange_Difference < 0 THEN Exchange_Difference ELSE 0 END), 0) FROM activity WHERE Activity_Type = 'EXCHANGE' AND DATE(Transaction_Date) = :date AND Status = 'COMPLETED')), 0) as Total_Returns,
                        COALESCE((
                            SELECT SUM(CASE WHEN {$salesStatusCondSq} THEN sq.Sale_Total ELSE 0 END)
                            FROM (
                                SELECT
                                    s.Sale_ID,
                                    s.Status,
                                    CASE
                                        WHEN s.Status = 'EXCHANGED' THEN COALESCE((
                                            SELECT SUM(ad.Unit_Price * ad.Quantity)
                                            FROM activity_details ad
                                            JOIN activity a ON a.Activity_ID = ad.Activity_ID
                                            WHERE a.Activity_Type = 'EXCHANGE'
                                              AND a.Status = 'COMPLETED'
                                              AND a.Reference_ID = s.Sale_ID
                                            ORDER BY a.Activity_ID DESC
                                            LIMIT 1
                                        ), 0)
                                        + COALESCE((
                                            SELECT SUM(si2.Price * si2.Quantity)
                                            FROM sales_item si2
                                            WHERE si2.Sale_ID = s.Sale_ID
                                              AND si2.Status = 'SOLD'
                                        ), 0)
                                        WHEN EXISTS (SELECT 1 FROM sales_item si2 WHERE si2.Sale_ID = s.Sale_ID AND si2.Status = 'RETURNED')
                                        THEN COALESCE((
                                            SELECT SUM(si2.Price * si2.Quantity)
                                            FROM sales_item si2
                                            WHERE si2.Sale_ID = s.Sale_ID
                                              AND si2.Status = 'RETURNED'
                                        ), 0)
                                        ELSE s.Total
                                    END AS Sale_Total
                                FROM sales s
                                WHERE DATE(s.Revenue_Date) = :date
                            ) sq
                        ), 0)
                        + COALESCE((SELECT SUM(Exchange_Difference) FROM activity WHERE Activity_Type = 'EXCHANGE' AND DATE(Transaction_Date) = :date AND Status = 'COMPLETED'), 0) as Net_Sales
                    ";
                $stmt = $conn->prepare($sql);
                $stmt->execute([':date' => $target_date]);
                $summary = $stmt->fetch(PDO::FETCH_ASSOC);

                // Get Items count
                $itemsStmt = $conn->prepare("SELECT SUM(si.Quantity) FROM sales_item si JOIN sales s ON si.Sale_ID = s.Sale_ID WHERE DATE(s.Revenue_Date) = ? AND s.Status = 'COMPLETED'");
                $itemsStmt->execute([$target_date]);
                $items_sold = $itemsStmt->fetchColumn() ?: 0;

                // Build a reportData row for the table display (pending z-read)
                $reportData = [
                    array_merge($summary ?? [], [
                        'Date' => $target_date,
                        'Total_Discounts' => $summary['Total_Discounts'] ?? 0,
                        'Total_Returns' => $summary['Total_Returns'] ?? 0,
                        'Items_Sold' => $items_sold,
                        'Transactions_Count' => $summary['Trans_Count'] ?? 0,
                        'Generated_At' => null,
                    ])
                ];
            }
            break;

        case 'stock_performance':
            $reportTitle = 'Inventory Health';
            $reportDescription = 'Analysis of movement, age, and stock levels';

            $whereConditions = ["1=1"];
            $params = [];
            if ($brand_filter) {
                $whereConditions[] = "p.Brand = :brand";
                $params[':brand'] = $brand_filter;
            }
            if ($category_filter) {
                $whereConditions[] = "p.Category_ID = :category";
                $params[':category'] = $category_filter;
            }

            $dateJoinCond = "";
            if ($is_date_filter) {
                $dateJoinCond = " AND s.Revenue_Date BETWEEN :date_from AND :date_to";
                $params[':date_from'] = $date_from . ' 00:00:00';
                $params[':date_to'] = $date_to . ' 23:59:59';
            }

            $sql = "
                SELECT 
                    p.Product_ID,
                    p.Brand, p.Product_Name, pv.SKU, pv.Variant_ID,
                    sz.Size, sz.Size_Unit, cl.Color_Name,
                    c.Category_Name,
                    COALESCE(SUM(si.Quantity), 0) as Units_Sold,
                    COALESCE(i.Quantity_In_Stock, 0) as Current_Stock,
                    ROUND(COALESCE(SUM(si.Quantity), 0) / NULLIF(COALESCE(SUM(si.Quantity), 0) + COALESCE(i.Quantity_In_Stock, 0), 0) * 100, 2) as Sell_Through_Rate,
                    DATEDIFF(NOW(), i.Last_Updated) as Days_In_Stock,
                    MAX(s.Sale_Date) as Last_Sale_Date
                FROM product_variants pv
                JOIN products p ON pv.Product_ID = p.Product_ID
                LEFT JOIN category c ON p.Category_ID = c.Category_ID
                LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
                LEFT JOIN colors cl ON pv.Color_ID = cl.Color_ID
                LEFT JOIN sales_item si ON pv.Variant_ID = si.Variant_ID
                LEFT JOIN sales s ON si.Sale_ID = s.Sale_ID AND s.Status = 'COMPLETED' {$dateJoinCond}
                LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
                WHERE " . implode(" AND ", $whereConditions) . "
                GROUP BY pv.Variant_ID
                ORDER BY p.Brand, p.Product_Name, pv.SKU
            ";
            $stmt = $conn->prepare($sql);
            $stmt->execute($params);
            $allStockPerf = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Batch fetch all stock movements for these variants
            $variantIds = array_column($allStockPerf, 'Variant_ID');
            $movementsByVariant = [];

            if (!empty($variantIds)) {
                $inPlaceholders = implode(',', array_fill(0, count($variantIds), '?'));

                // 1. Fetch from activity_details & activity
                $actDateCond = "";
                $actParams = $variantIds;
                if ($is_date_filter) {
                    $actDateCond = " AND t.Transaction_Date BETWEEN ? AND ?";
                    $actParams[] = $date_from . ' 00:00:00';
                    $actParams[] = $date_to . ' 23:59:59';
                }

                $smSql = "
                    SELECT 
                        td.Detail_ID,
                        td.Variant_ID,
                        td.Quantity,
                        td.Previous_Stock,
                        td.New_Stock,
                        td.Unit_Price,
                        t.Activity_ID,
                        t.Transaction_Date AS Entry_Date,
                        CASE WHEN t.Activity_Type = 'SALE' THEN s.Transaction_Number ELSE COALESCE(t.Activity_Number, NULL) END AS Reference_Number,
                        t.Activity_Type,
                        t.Status,
                        CASE
                            WHEN t.Activity_Type = 'SALE' AND (t.Notes IS NULL OR TRIM(t.Notes) = '')
                                THEN IF(COALESCE(t.is_Online, 'No') = 'Yes', 'Online order', 'Walk-in sale')
                            ELSE COALESCE(t.Notes, '')
                        END AS Notes,
                        CASE
                            WHEN t.Activity_Type = 'SALE'
                                THEN COALESCE(
                                    CONCAT(u.First_Name, ' ', u.Last_Name),
                                    CONCAT(u2.First_Name, ' ', u2.Last_Name),
                                    CONCAT(u3.First_Name, ' ', u3.Last_Name),
                                    'System'
                                )
                            ELSE COALESCE(CONCAT(u.First_Name, ' ', u.Last_Name), COALESCE(t.Processed_By, 'System'))
                        END AS Processed_By
                    FROM activity_details td
                    JOIN activity t ON td.Activity_ID = t.Activity_ID
                    LEFT JOIN sales s ON t.Activity_Type = 'SALE' AND t.Reference_ID = s.Sale_ID
                    LEFT JOIN users u ON t.Processed_By = u.User_ID
                    LEFT JOIN users u2 ON s.User_ID = u2.User_ID
                    LEFT JOIN users u3 ON s.Handled_By = u3.User_ID
                                        WHERE td.Variant_ID IN ($inPlaceholders) {$actDateCond}
                                            AND (td.Previous_Stock IS NULL OR td.New_Stock IS NULL OR td.Previous_Stock <> td.New_Stock)
                                              AND NOT (t.Activity_Type = 'ADJUSTMENT' AND COALESCE(t.Notes, '') LIKE '[INFO UPDATE]%')
                    ORDER BY t.Transaction_Date DESC, td.Detail_ID DESC
                ";
                $stmtSm = $conn->prepare($smSql);
                $stmtSm->execute($actParams);
                $rawMovements = $stmtSm->fetchAll(PDO::FETCH_ASSOC);

                // 2. Fetch from activity_details (multi-variant RTV) and legacy rtv_records
                $rtvDateCondAd = "";
                $rtvDateCondR = "";
                $dateParams = [];
                if ($is_date_filter) {
                    $rtvDateCondAd = " AND r.Created_At BETWEEN ? AND ?";
                    $rtvDateCondR = " AND r.Created_At BETWEEN ? AND ?";
                    $dateParams = [$date_from . ' 00:00:00', $date_to . ' 23:59:59'];
                }
                $rtvParams = array_merge($variantIds, $dateParams, $variantIds, $dateParams);

                $rtvSql = "
                    (SELECT 
                        ad.Detail_ID AS Detail_ID,
                        ad.Variant_ID,
                        ad.Quantity,
                        ad.Previous_Stock AS Previous_Stock,
                        ad.New_Stock AS New_Stock,
                        COALESCE(ad.Unit_Price, p.Cost_Price, 0) AS Unit_Price,
                        r.rtv_id AS Activity_ID,
                        r.Created_At AS Entry_Date,
                        CONCAT('RTV-', LPAD(r.rtv_id, 4, '0')) AS Reference_Number,
                        'RTV' AS Activity_Type,
                        r.Status,
                        r.Reason AS Notes,
                        COALESCE(r.Processor, 'Unknown') AS Processed_By
                    FROM activity_details ad
                    JOIN rtv_records r ON ad.rtv_ID = r.rtv_id
                    LEFT JOIN product_variants pv ON ad.Variant_ID = pv.Variant_ID
                    LEFT JOIN products p ON pv.Product_ID = p.Product_ID
                    WHERE ad.Variant_ID IN ($inPlaceholders) {$rtvDateCondAd})
                    UNION ALL
                    (SELECT 
                        r.rtv_id AS Detail_ID,
                        r.Variant_ID,
                        r.Quantity,
                        NULL AS Previous_Stock,
                        NULL AS New_Stock,
                        COALESCE(p.Cost_Price, 0) AS Unit_Price,
                        r.rtv_id AS Activity_ID,
                        r.Created_At AS Entry_Date,
                        CONCAT('RTV-', LPAD(r.rtv_id, 4, '0')) AS Reference_Number,
                        'RTV' AS Activity_Type,
                        r.Status,
                        r.Reason AS Notes,
                        COALESCE(r.Processor, 'Unknown') AS Processed_By
                    FROM rtv_records r
                    LEFT JOIN product_variants pv ON r.Variant_ID = pv.Variant_ID
                    LEFT JOIN products p ON pv.Product_ID = p.Product_ID
                    WHERE r.Variant_ID IN ($inPlaceholders) {$rtvDateCondR}
                      AND NOT EXISTS (SELECT 1 FROM activity_details ad2 WHERE ad2.rtv_ID = r.rtv_id)
                    )
                    ORDER BY Entry_Date DESC
                ";
                $stmtRtv = $conn->prepare($rtvSql);
                $stmtRtv->execute($rtvParams);
                $rawRtv = $stmtRtv->fetchAll(PDO::FETCH_ASSOC);

                $combinedMovements = array_merge($rawMovements, $rawRtv);
                usort($combinedMovements, function ($a, $b) {
                    return strtotime($b['Entry_Date']) <=> strtotime($a['Entry_Date']);
                });

                foreach ($combinedMovements as $mv) {
                    $movementsByVariant[$mv['Variant_ID']][] = $mv;
                }
            }

            $totalStockSum = 0;
            $totalInflowSum = 0;
            $totalOutflowSum = 0;
            $totalMovementsCount = 0;

            foreach ($allStockPerf as &$item) {
                $item['Movements'] = $movementsByVariant[$item['Variant_ID']] ?? [];
                $item['Movement_Count'] = count($item['Movements']);
                $totalMovementsCount += $item['Movement_Count'];
                $totalStockSum += (int) ($item['Current_Stock'] ?? 0);

                $totIn = 0;
                $totOut = 0;
                foreach ($item['Movements'] as $mv) {
                    $type = strtoupper(trim($mv['Activity_Type'] ?? ''));
                    $qty = (int) ($mv['Quantity'] ?? 0);
                    $prev = $mv['Previous_Stock'];
                    $next = $mv['New_Stock'];

                    // RTV rows are listed as context, but their stock impact is either already
                    // recorded by the linked activity_details row (duplicate) or has no recorded
                    // stock delta, so excluding them keeps flow totals from double-counting
                    // (e.g. an Outflow of -13 against a stock level of 11).
                    if ($type === 'RTV') {
                        continue;
                    }

                    if ($prev !== null && $next !== null) {
                        $diff = $next - $prev;
                        if ($diff > 0)
                            $totIn += $diff;
                        else
                            $totOut += abs($diff);
                    } else {
                        if (in_array($type, ['SALE', 'RTV', 'RETURN_SUPPLIER'])) {
                            $totOut += abs($qty);
                        } else {
                            $totIn += abs($qty);
                        }
                    }
                }
                $item['Total_Inflow'] = $totIn;
                $item['Total_Outflow'] = $totOut;
                $totalInflowSum += $totIn;
                $totalOutflowSum += $totOut;

                // Determine Health Status
                $curStk = (int) ($item['Current_Stock'] ?? 0);
                $str = (float) ($item['Sell_Through_Rate'] ?? 0);
                $sold = (int) ($item['Units_Sold'] ?? 0);
                if ($curStk <= 0) {
                    $item['Health_Status'] = 'Out of Stock';
                    $item['Health_Badge'] = 'status-danger';
                } elseif ($str >= 35 || $sold >= 5) {
                    $item['Health_Status'] = 'Fast Moving';
                    $item['Health_Badge'] = 'status-success';
                } elseif ($str < 10 || $sold <= 1) {
                    $item['Health_Status'] = 'Slow Moving';
                    $item['Health_Badge'] = 'status-warning';
                } else {
                    $item['Health_Status'] = 'Healthy';
                    $item['Health_Badge'] = 'status-info';
                }
            }
            unset($item);

            // Filter button counts
            $health_filter = $_GET['health_filter'] ?? 'all';
            $healthCounts = [
                'all' => count($allStockPerf),
                'slow' => count(array_filter($allStockPerf, fn($i) => in_array($i['Health_Status'], ['Slow Moving', 'Out of Stock']))),
                'fast' => count(array_filter($allStockPerf, fn($i) => $i['Health_Status'] === 'Fast Moving'))
            ];

            // Apply Health Filter if selected
            if ($health_filter === 'slow') {
                $allStockPerf = array_values(array_filter($allStockPerf, fn($i) => in_array($i['Health_Status'], ['Slow Moving', 'Out of Stock'])));
            } elseif ($health_filter === 'fast') {
                $allStockPerf = array_values(array_filter($allStockPerf, fn($i) => $i['Health_Status'] === 'Fast Moving'));
            }

            // Summary metrics removed per user request (empty summary for stock_performance)
            $totalRecords = count($allStockPerf);
            $totalPages = $render_full_table ? 1 : max(1, ceil($totalRecords / $limit));
            $reportData = $render_full_table ? $allStockPerf : array_slice($allStockPerf, $offset, $limit);
            break;

        case 'inventory_analytics':
        case 'stock_aging':
            // Merged into stock_performance
            break;

        case 'receiving_history':
            $reportTitle = 'Stock-In History';
            $reportDescription = 'Log of all inventory added to stock';

            $whereConditions = ["1=1"];
            $params = [];
            if ($is_date_filter) {
                $whereConditions[] = "tr.Transaction_Date BETWEEN :date_from AND :date_to";
                $params[':date_from'] = $date_from . ' 00:00:00';
                $params[':date_to'] = $date_to . ' 23:59:59';
            }

            $sql = "
                SELECT 
                    tr.Transaction_Date,
                    tr.Activity_Number,
                    po.PO_Number,
                    p.Brand, p.Product_Name, pv.SKU,
                    td.Quantity as Received_Qty,
                    td.Unit_Price as Cost_Price,
                    (td.Quantity * td.Unit_Price) as Subtotal
                FROM activity_details td
                JOIN activity tr ON td.Activity_ID = tr.Activity_ID
                JOIN product_variants pv ON td.Variant_ID = pv.Variant_ID
                JOIN products p ON pv.Product_ID = p.Product_ID
                LEFT JOIN purchase_orders po ON tr.Reference_ID = po.Purchase_Order_ID AND tr.Activity_Type = 'PURCHASE'
                WHERE " . implode(" AND ", $whereConditions) . "
                ORDER BY tr.Transaction_Date DESC
            ";
            $stmt = $conn->prepare($sql);
            $stmt->execute($params);
            $allReceiving = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $totalRecords = count($allReceiving);
            $totalPages = $render_full_table ? 1 : max(1, ceil($totalRecords / $limit));
            $reportData = $render_full_table ? $allReceiving : array_slice($allReceiving, $offset, $limit);
            break;

        case 'stock_movement':
            $reportTitle = 'Inventory Movement';
            $reportDescription = 'Hierarchical view of product variants and their stock movements';
            $sm_type_filter = $_GET['sm_type'] ?? 'all';
            $sm_product_filter = $_GET['sm_product'] ?? '';
            $sm_view = ($_GET['sm_view'] ?? 'movement') === 'catalog' ? 'catalog' : 'movement';

            // Product Catalog tab: same product list as the Product Catalog report
            // (honours the Product / Category / Brand filters above). Ends the case
            // early so the movement queries below don't run in this view.
            if ($sm_view === 'catalog') {
                $smCatalogConds = ["1=1"];
                $smCatalogParams = [];
                if (!empty($sm_product_filter)) {
                    $smCatalogConds[] = "p.Product_ID = :sm_product";
                    $smCatalogParams[':sm_product'] = $sm_product_filter;
                }
                if (!empty($brand_filter)) {
                    $smCatalogConds[] = "p.Brand = :brand";
                    $smCatalogParams[':brand'] = $brand_filter;
                }
                if (!empty($category_filter)) {
                    $smCatalogConds[] = "p.Category_ID = :category";
                    $smCatalogParams[':category'] = $category_filter;
                }
                $smCatalogStmt = $conn->prepare("
                    SELECT
                        p.*,
                        c.Category_Name,
                        COUNT(DISTINCT pv.Variant_ID) as Variant_Count,
                        COALESCE(SUM(i.Quantity_In_Stock), 0) as Total_Stock
                    FROM products p
                    INNER JOIN category c ON p.Category_ID = c.Category_ID
                    LEFT JOIN product_variants pv ON p.Product_ID = pv.Product_ID
                    LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
                    WHERE " . implode(" AND ", $smCatalogConds) . "
                    GROUP BY p.Product_ID
                    ORDER BY p.Product_Name
                ");
                $smCatalogStmt->execute($smCatalogParams);
                $smCatalogFull = $smCatalogStmt->fetchAll(PDO::FETCH_ASSOC);
                $totalRecords = count($smCatalogFull);
                $totalPages = $render_full_table ? 1 : max(1, ceil($totalRecords / $limit));
                $reportData = $render_full_table ? $smCatalogFull : array_slice($smCatalogFull, $offset, $limit);
                break;
            }

            $whereConditions = ["1=1"];
            $params = [];
            if (!empty($sm_product_filter)) {
                $whereConditions[] = "p.Product_ID = :sm_product";
                $params[':sm_product'] = $sm_product_filter;
            }
            if (!empty($brand_filter)) {
                $whereConditions[] = "p.Brand = :brand";
                $params[':brand'] = $brand_filter;
            }
            if (!empty($category_filter)) {
                $whereConditions[] = "p.Category_ID = :category";
                $params[':category'] = $category_filter;
            }

            $sql = "
                SELECT 
                    p.Product_ID,
                    p.Brand, p.Product_Name, pv.SKU, pv.Variant_ID,
                    sz.Size, sz.Size_Unit, cl.Color_Name,
                    c.Category_Name,
                    COALESCE(i.Quantity_In_Stock, 0) as Current_Stock
                FROM product_variants pv
                JOIN products p ON pv.Product_ID = p.Product_ID
                LEFT JOIN category c ON p.Category_ID = c.Category_ID
                LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
                LEFT JOIN colors cl ON pv.Color_ID = cl.Color_ID
                LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
                WHERE " . implode(" AND ", $whereConditions) . "
                ORDER BY p.Brand, p.Product_Name, pv.SKU
            ";
            $stmt = $conn->prepare($sql);
            $stmt->execute($params);
            $allVariants = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $variantIds = array_column($allVariants, 'Variant_ID');
            $movementsByVariant = [];

            if (!empty($variantIds)) {
                $inPlaceholders = implode(',', array_fill(0, count($variantIds), '?'));

                $actConditions = ["td.Variant_ID IN ($inPlaceholders)"];
                $actParams = $variantIds;
                // Display-only: sales still awaiting payment (Payment Verification
                // / Re-upload Proof of Payment) stay VISIBLE so nothing goes
                // missing, but are NOT counted in IN/OUT (see totals loop below
                // where they are skipped like pending RTVs). activity.Status is
                // synced with the order status on every transition, so it is a
                // reliable marker for both online and walk-in sales.
                if ($is_date_filter) {
                    $actConditions[] = "t.Transaction_Date BETWEEN ? AND ?";
                    $actParams[] = $date_from . ' 00:00:00';
                    $actParams[] = $date_to . ' 23:59:59';
                }
                if ($sm_type_filter !== 'all' && strtoupper($sm_type_filter) !== 'RTV') {
                    $actConditions[] = "t.Activity_Type = ?";
                    $actParams[] = strtoupper($sm_type_filter);
                }

                $smSql = "
                    SELECT 
                        td.Detail_ID,
                        td.Variant_ID,
                        td.Quantity,
                        td.Previous_Stock,
                        td.New_Stock,
                        td.Unit_Price,
                        t.Activity_ID,
                        COALESCE(s2.Sale_Date, t.Transaction_Date) AS Entry_Date,
                        CASE WHEN t.Activity_Type = 'SALE' THEN COALESCE(s2.Transaction_Number, s.Transaction_Number) ELSE COALESCE(t.Activity_Number, NULL) END AS Reference_Number,
                        t.Activity_Type,
                        t.Status,
                        CASE
                            WHEN t.Activity_Type = 'SALE' AND (t.Notes IS NULL OR TRIM(t.Notes) = '')
                                THEN IF(COALESCE(t.is_Online, 'No') = 'Yes', 'Online order', 'Walk-in sale')
                            ELSE COALESCE(t.Notes, '')
                        END AS Notes,
                        CASE
                            WHEN t.Activity_Type = 'SALE'
                                THEN COALESCE(
                                    CONCAT(u.First_Name, ' ', u.Last_Name),
                                    CONCAT(u2.First_Name, ' ', u2.Last_Name),
                                    CONCAT(u3.First_Name, ' ', u3.Last_Name),
                                    'System'
                                )
                            ELSE COALESCE(CONCAT(u.First_Name, ' ', u.Last_Name), COALESCE(t.Processed_By, 'System'))
                        END AS Processed_By
                    FROM activity_details td
                    JOIN activity t ON td.Activity_ID = t.Activity_ID
                    LEFT JOIN sales s ON t.Activity_Type = 'SALE' AND t.Reference_ID = s.Sale_ID
                    LEFT JOIN sales s2 ON t.Activity_Type = 'SALE' AND t.Activity_Number = s2.Transaction_Number
                    LEFT JOIN users u ON t.Processed_By = u.User_ID
                    LEFT JOIN users u2 ON s.User_ID = u2.User_ID
                    LEFT JOIN users u3 ON s.Handled_By = u3.User_ID
                                        WHERE " . implode(" AND ", $actConditions) . "
                                            AND (td.Previous_Stock IS NULL OR td.New_Stock IS NULL OR td.Previous_Stock <> td.New_Stock)
                                              AND NOT (t.Activity_Type = 'ADJUSTMENT' AND COALESCE(t.Notes, '') LIKE '[INFO UPDATE]%')
                    ORDER BY t.Transaction_Date DESC, td.Detail_ID DESC
                ";
                $stmtSm = $conn->prepare($smSql);
                $stmtSm->execute($actParams);
                $rawMovements = $stmtSm->fetchAll(PDO::FETCH_ASSOC);

                $rawRtv = [];
                if ($sm_type_filter === 'all' || strtoupper($sm_type_filter) === 'RTV') {
                    $rtvDateCondAd = "";
                    $rtvDateCondR = "";
                    $dateParams = [];
                    if ($is_date_filter) {
                        $rtvDateCondAd = " AND r.Created_At BETWEEN ? AND ?";
                        $rtvDateCondR = " AND r.Created_At BETWEEN ? AND ?";
                        $dateParams = [$date_from . ' 00:00:00', $date_to . ' 23:59:59'];
                    }
                    $rtvParams = array_merge($variantIds, $dateParams, $variantIds, $dateParams);

                    $rtvSql = "
                        (SELECT 
                            ad.Detail_ID AS Detail_ID,
                            ad.Variant_ID,
                            ad.Quantity,
                            ad.Previous_Stock AS Previous_Stock,
                            ad.New_Stock AS New_Stock,
                            COALESCE(ad.Unit_Price, p.Cost_Price, 0) AS Unit_Price,
                            r.rtv_id AS Activity_ID,
                            r.Created_At AS Entry_Date,
                            CONCAT('RTV-', LPAD(r.rtv_id, 4, '0')) AS Reference_Number,
                            'RTV' AS Activity_Type,
                            r.Status,
                            r.Reason AS Notes,
                            COALESCE(r.Processor, 'Unknown') AS Processed_By
                        FROM activity_details ad
                        JOIN rtv_records r ON ad.rtv_ID = r.rtv_id
                        LEFT JOIN product_variants pv ON ad.Variant_ID = pv.Variant_ID
                        LEFT JOIN products p ON pv.Product_ID = p.Product_ID
                        WHERE ad.Variant_ID IN ($inPlaceholders) {$rtvDateCondAd})
                        UNION ALL
                        (SELECT 
                            r.rtv_id AS Detail_ID,
                            r.Variant_ID,
                            r.Quantity,
                            NULL AS Previous_Stock,
                            NULL AS New_Stock,
                            COALESCE(p.Cost_Price, 0) AS Unit_Price,
                            r.rtv_id AS Activity_ID,
                            r.Created_At AS Entry_Date,
                            CONCAT('RTV-', LPAD(r.rtv_id, 4, '0')) AS Reference_Number,
                            'RTV' AS Activity_Type,
                            r.Status,
                            r.Reason AS Notes,
                            COALESCE(r.Processor, 'Unknown') AS Processed_By
                        FROM rtv_records r
                        LEFT JOIN product_variants pv ON r.Variant_ID = pv.Variant_ID
                        LEFT JOIN products p ON pv.Product_ID = p.Product_ID
                        WHERE r.Variant_ID IN ($inPlaceholders) {$rtvDateCondR}
                          AND NOT EXISTS (SELECT 1 FROM activity_details ad2 WHERE ad2.rtv_ID = r.rtv_id)
                        )
                        ORDER BY Entry_Date DESC
                    ";
                    $stmtRtv = $conn->prepare($rtvSql);
                    $stmtRtv->execute($rtvParams);
                    $rawRtv = $stmtRtv->fetchAll(PDO::FETCH_ASSOC);
                }

                $combinedMovements = array_merge($rawMovements, $rawRtv);
                usort($combinedMovements, function ($a, $b) {
                    $cmp = strtotime($b['Entry_Date']) <=> strtotime($a['Entry_Date']);
                    if ($cmp === 0) {
                        $cmp = (int) ($b['Detail_ID'] ?? 0) <=> (int) ($a['Detail_ID'] ?? 0);
                    }
                    return $cmp;
                });

                foreach ($combinedMovements as $mv) {
                    $movementsByVariant[$mv['Variant_ID']][] = $mv;
                }
            }

            foreach ($allVariants as &$item) {
                $item['Movements'] = $movementsByVariant[$item['Variant_ID']] ?? [];
                $item['Movement_Count'] = count($item['Movements']);

                $totIn = 0;
                $totOut = 0;
                foreach ($item['Movements'] as $mv) {
                    $type = strtoupper(trim($mv['Activity_Type'] ?? ''));
                    $qty = (int) ($mv['Quantity'] ?? 0);
                    $prev = $mv['Previous_Stock'];
                    $next = $mv['New_Stock'];

                    // RTV rows are listed as context. Only a finalized RTV
                    // (APPROVED / RETURNED / COMPLETED) actually removed stock;
                    // a PENDING / REJECTED / RIDER_ASSIGNED RTV leaves inventory
                    // untouched (e.g. RTV-0005 PENDING still shows 9 → 5 in the
                    // ledger while stock is 10), so only finalized ones count
                    // toward IN/OUT. Pending ones stay visible but excluded.
                    if ($type === 'RTV' && !in_array(strtoupper(trim($mv['Status'] ?? '')), ['APPROVED', 'RETURNED', 'COMPLETED'], true)) {
                        continue;
                    }

                    // Awaiting-payment sales stay listed (see row display below)
                    // but never enter IN/OUT until the payment is verified.
                    if ($type === 'SALE' && in_array(strtoupper(trim($mv['Status'] ?? '')), ['PAYMENT VERIFICATION', 'RE-UPLOAD PROOF OF PAYMENT'], true)) {
                        continue;
                    }

                    if ($prev !== null && $next !== null) {
                        $diff = $next - $prev;
                        if ($diff > 0)
                            $totIn += $diff;
                        else
                            $totOut += abs($diff);
                    } else {
                        if (in_array($type, ['SALE', 'RTV', 'RETURN_SUPPLIER'])) {
                            $totOut += abs($qty);
                        } else {
                            $totIn += abs($qty);
                        }
                    }
                }
                $item['Total_Inflow'] = $totIn;
                $item['Total_Outflow'] = $totOut;
            }
            unset($item);

            // If a specific movement type filter was applied, filter variants that have movements
            if ($sm_type_filter !== 'all') {
                $allVariants = array_values(array_filter($allVariants, fn($v) => $v['Movement_Count'] > 0));
            }

            // Summary boxes over the full filtered set (pre-pagination). These
            // were previously never assigned, so the boxes always read zero.
            $summary['sm_total'] = array_sum(array_column($allVariants, 'Movement_Count'));
            $summary['sm_added'] = array_sum(array_column($allVariants, 'Total_Inflow'));
            $summary['sm_removed'] = array_sum(array_column($allVariants, 'Total_Outflow'));
            $summary['sm_skus'] = count(array_filter($allVariants, fn($v) => ($v['Movement_Count'] ?? 0) > 0));

            $totalRecords = count($allVariants);
            $totalPages = $render_full_table ? 1 : max(1, ceil($totalRecords / $limit));
            $reportData = $render_full_table ? $allVariants : array_slice($allVariants, $offset, $limit);
            break;

        case 'gross_profit':
        case 'sales_trends':
        case 'category_sales':
            // Redirect to Sales Dashboard
            header("Location: reports.php?report_type=sales_summary");
            exit;

        case 'audit_logs':
            $reportTitle = 'Audit Trail';
            $reportDescription = 'Unified system audit trail — all activities in one place';
            $activity_filter = $_GET['activity_filter'] ?? 'all';
            $audit_user_filter = trim($_GET['audit_user'] ?? '');
            $audit_role_filter = $_GET['audit_role'] ?? 'all';

            // Chart grouping parameters for the two Audit Logs bar charts
            $activityChartPeriod = in_array($_GET['chart_period'] ?? 'month', ['year', 'month', 'week', 'day'], true)
                ? ($_GET['chart_period'] ?? 'month')
                : 'month';
            $activityChartYear = (int) ($_GET['chart_year'] ?? $currentYear);
            $activityChartYear = in_array($activityChartYear, [2025, 2026], true) ? $activityChartYear : $currentYear;
            $activityChartMonth = (int) ($_GET['chart_month'] ?? $currentMonth);
            $activityChartMonth = ($activityChartMonth >= 1 && $activityChartMonth <= 12) ? $activityChartMonth : $currentMonth;

            // Map filter values to the effective activity types used in the query.
            // VOIDED and CANCELLED are kept as separate effective types: a transaction
            // logged as 'VOID' or a sale whose status is 'VOIDED' resolves to 'VOIDED',
            // while a cancelled sale resolves to 'CANCELLED'.
            $activityTypesToShow = match ($activity_filter) {
                'LOGIN', 'LOGOUT', 'PASSWORD_CHANGE', 'FORGOT_PASSWORD' => [$activity_filter],
                // Login security events: each one is its own effective type so
                // they can be filtered separately from a plain successful login.
                'LOGIN_FAILED' => ['LOGIN_FAILED'],
                'ACCOUNT_LOCKED' => ['ACCOUNT_LOCKED'],
                'LOGIN_BLOCKED' => ['LOGIN_BLOCKED'],
                'LOGIN_ATTEMPTS_RESET' => ['LOGIN_ATTEMPTS_RESET'],
                'SOD', 'EOD' => [$activity_filter],
                'SALE' => ['SALE'],
                'EXCHANGE' => ['EXCHANGE'],
                'RETURN' => ['RETURN', 'RETURNED'],
                'PURCHASE_ORDER' => ['PURCHASE ORDER'],
                'STOCK_ADJUSTMENT' => ['ADJUSTMENT', 'STOCK ADDITION', 'ADD PRODUCT', 'STOCK DISCREPANCY', 'RETURN_SUPPLIER'],
                'VOID' => ['VOIDED'],
                'CANCELLED' => ['CANCELLED'],
                'RTV' => ['RTV'],
                // POS cart actions are normalised into their own effective types
                // (CART CLEAR / CART REMOVE / CART REDUCE) so each one gets a
                // readable badge; CART LOG catches any other cart action.
                'CART_LOG' => ['CART CLEAR', 'CART REMOVE', 'CART REDUCE', 'CART LOG'],
                default => null,
            };

            // Role-based server-side access enforcement:
            // ADMIN: can see ALL users' logs.
            // CASHIER & INVENTORY_STAFF: can ONLY see their own logs.
            $scopedUserId = (int) $User_id;
            if ($isAuditLogScoped) {
                // Non-admins are strictly locked to their own logs
                // Invalidate any user/role filter from GET to prevent URL tampering
                $audit_user_filter = $Full_Name;
                $audit_role_filter = $Role;
                $userCond = '';
                $userParams = [];
                $roleCond = '';
                $roleParams = [];
                $scopeSubquerySystem = "AND sal.User_ID = :scoped_uid_sys";
                $scopeSubqueryAudit  = "AND da.Initiated_By = :scoped_uid_aud";
                $scopeSubqueryAct    = "AND t.Processed_By = :scoped_uid_act";
                $scopeSubqueryRtv    = "AND u3.User_ID = :scoped_uid_rtv";
                $scopeSubqueryCart   = "AND cal.user_id = :scoped_uid_cart";
                $scopeOuterCond      = "AND raw_ev.User_ID = :scoped_uid_out";
                $scopeParams = [
                    ':scoped_uid_sys' => $scopedUserId,
                    ':scoped_uid_aud' => $scopedUserId,
                    ':scoped_uid_act' => $scopedUserId,
                    ':scoped_uid_out' => $scopedUserId,
                ];
                // The RTV source is only included for ADMIN / INVENTORY_STAFF,
                // so only bind its user-scope param when the subquery will exist.
                if (in_array($Role, ['ADMIN', 'INVENTORY_STAFF'], true)) {
                    $scopeParams[':scoped_uid_rtv'] = $scopedUserId;
                }
                // Same for the cart-log source (ADMIN / CASHIER only).
                if (in_array($Role, ['ADMIN', 'CASHIER'], true)) {
                    $scopeParams[':scoped_uid_cart'] = $scopedUserId;
                }
            } else {
                $scopeSubquerySystem = "";
                $scopeSubqueryAudit  = "";
                $scopeSubqueryAct    = "";
                $scopeSubqueryRtv    = "";
                $scopeSubqueryCart   = "";
                $scopeOuterCond      = "";
                $scopeParams         = [];

                $userCond = '';
                $userParams = [];
                if ($audit_user_filter !== '') {
                    $userCond = "AND raw_ev.User_Name LIKE :audit_user";
                    $userParams[':audit_user'] = '%' . $audit_user_filter . '%';
                }

                $roleCond = '';
                $roleParams = [];
                if ($audit_role_filter !== 'all' && $audit_role_filter !== '') {
                    $roleCond = "AND raw_ev.User_Role = :audit_role";
                    $roleParams[':audit_role'] = $audit_role_filter;
                }
            }

            // Default activity scope per role:
            //  - INVENTORY_STAFF → only Purchase, RTV and stock adjustment type logs.
            //  - CASHIER        → only Sales, Exchange, Returns, Voided, Cancelled.
            // Admins keep access to every activity type.
            $roleScopeEffTypes = null;
            if ($Role === 'INVENTORY_STAFF') {
                $roleScopeEffTypes = ['PURCHASE ORDER', 'RTV', 'ADJUSTMENT', 'STOCK ADDITION', 'ADD PRODUCT', 'STOCK DISCREPANCY', 'RETURN_SUPPLIER', 'LOGIN', 'LOGOUT', 'ACCOUNT_LOCKED', 'FORGOT_PASSWORD'];
            } elseif ($Role === 'CASHIER') {
                // Cart actions are included because the POS cart is a cashier workflow.
                $roleScopeEffTypes = ['SALE', 'EXCHANGE', 'RETURN', 'RETURNED', 'VOIDED', 'CANCELLED', 'CART CLEAR', 'CART REMOVE', 'CART REDUCE', 'CART LOG', 'LOGIN', 'LOGOUT', 'ACCOUNT_LOCKED', 'FORGOT_PASSWORD'];
            }
            $roleCondEff = '';
            $roleEffParams = [];
            if ($roleScopeEffTypes !== null) {
                $rolePh = [];
                foreach ($roleScopeEffTypes as $i => $t) {
                    $k = ":roleeff_{$i}";
                    $rolePh[] = $k;
                    $roleEffParams[$k] = $t;
                }
                $roleCondEff = "AND eff_ev.Activity_Type IN (" . implode(',', $rolePh) . ")";
            }

            // User-selected activity type filter applies on the effective type.
            $actTypeCond = '';
            $actTypeParams = [];
            if ($activityTypesToShow !== null) {
                $typePh = [];
                foreach ($activityTypesToShow as $i => $t) {
                    $k = ":act_{$i}";
                    $typePh[] = $k;
                    $actTypeParams[$k] = $t;
                }
                $actTypeCond = "AND eff_ev.Activity_Type IN (" . implode(',', $typePh) . ")";
            }

            // Date params shared across all subqueries
            $dateParams = $is_date_filter ? [':date_from' => $date_from . ' 00:00:00', ':date_to' => $date_to . ' 23:59:59'] : [];
            $dateSql = $is_date_filter ? "AND _col BETWEEN :date_from AND :date_to" : "";
            $dateSqlSystem = $is_date_filter ? "AND sal.Log_Date BETWEEN :date_from AND :date_to" : "";
            $dateSqlAudit  = $is_date_filter ? "AND da.Created_At BETWEEN :date_from AND :date_to" : "";
            $dateSqlActivity = $is_date_filter ? "AND t.Transaction_Date BETWEEN :date_from AND :date_to" : "";
            $dateSqlRtv = $is_date_filter ? "AND r.Created_At BETWEEN :date_from AND :date_to" : "";
            $dateSqlCart = $is_date_filter ? "AND cal.created_at BETWEEN :date_from AND :date_to" : "";

            // Chart time-window: month/week/day views constrain the underlying event rows
            // to the selected chart year, and month/week/day views also respect the
            // selected chart month (so the CHART MONTH dropdown actually filters).
            // Kept separate from the date filter so the bar charts and the table stay
            // consistent.
            $chartSqlSystem = $chartSqlAudit = $chartSqlActivity = $chartSqlRtv = $chartSqlCart = '';
            $chartParams = [];
            if (in_array($activityChartPeriod, ['month', 'week', 'day'], true)) {
                $chartSqlSystem   = "AND YEAR(sal.Log_Date) = :chart_year";
                $chartSqlAudit    = "AND YEAR(da.Created_At) = :chart_year";
                $chartSqlActivity = "AND YEAR(t.Transaction_Date) = :chart_year";
                $chartSqlRtv      = "AND YEAR(r.Created_At) = :chart_year";
                $chartSqlCart     = "AND YEAR(cal.created_at) = :chart_year";
                $chartParams[':chart_year'] = $activityChartYear;
                if (in_array($activityChartPeriod, ['month', 'week', 'day'], true)) {
                    $chartSqlSystem   .= " AND MONTH(sal.Log_Date) = :chart_month";
                    $chartSqlAudit    .= " AND MONTH(da.Created_At) = :chart_month";
                    $chartSqlActivity .= " AND MONTH(t.Transaction_Date) = :chart_month";
                    $chartSqlRtv      .= " AND MONTH(r.Created_At) = :chart_month";
                    $chartSqlCart     .= " AND MONTH(cal.created_at) = :chart_month";
                    $chartParams[':chart_month'] = $activityChartMonth;
                }
            }

            // RTV records are only surfaced to ADMIN and INVENTORY_STAFF (they are not
            // part of the Cashier's Sales/Exchange/Returns/Voided/Cancelled scope).
            $rtvSourceSql = '';
            if (in_array($Role, ['ADMIN', 'INVENTORY_STAFF'], true)) {
                $rtvSourceSql = "
                    UNION ALL
                    -- SOURCE 4: RTV records (Return to Vendor)
                    SELECT
                        r.Created_At AS Event_Date,
                        COALESCE(u3.User_ID, 0) AS User_ID,
                        COALESCE(CONCAT(u3.First_Name, ' ', u3.Last_Name), r.Processor, CONCAT('RTV #', r.rtv_id)) AS User_Name,
                        COALESCE(u3.Role, 'INVENTORY_STAFF') AS User_Role,
                        'RTV' AS Activity_Type,
                        r.Status AS Status,
                        CONCAT('RTV-', LPAD(r.rtv_id, 4, '0')) AS Transaction_Number,
                        NULL AS Activity_Number,
                        CONCAT('RTV — ', COALESCE(TRIM(r.Reason), ''), ' (Status: ', COALESCE(r.Status, ''), ')') AS Details,
                        'rtv_records' AS Source_Table,
                        r.rtv_id AS Source_ID
                    FROM rtv_records r
                    LEFT JOIN users u3 ON CONCAT(TRIM(u3.First_Name), ' ', TRIM(u3.Last_Name)) = TRIM(r.Processor)
                    WHERE 1=1 {$dateSqlRtv} {$chartSqlRtv} {$scopeSubqueryRtv}
                ";
            }

            // Cart action logs come from the POS cart (clear cart, remove item,
            // reduce quantity). They are only surfaced to ADMIN and CASHIER because
            // the cart is a cashier workflow.
            $cartSourceSql = '';
            if (in_array($Role, ['ADMIN', 'CASHIER'], true)) {
                $cartSourceSql = "
                    UNION ALL
                    -- SOURCE 5: POS cart action logs
                    SELECT
                        cal.created_at AS Event_Date,
                        COALESCE(u4.User_ID, 0) AS User_ID,
                        COALESCE(CONCAT(u4.First_Name, ' ', u4.Last_Name), CONCAT('User #', cal.user_id), 'Unknown') AS User_Name,
                        COALESCE(u4.Role, '') AS User_Role,
                        CASE UPPER(REPLACE(TRIM(COALESCE(cal.action_type, '')), ' ', '_'))
                            WHEN 'CLEAR_CART' THEN 'CART CLEAR'
                            WHEN 'REMOVE_ITEM' THEN 'CART REMOVE'
                            WHEN 'REDUCE_QUANTITY' THEN 'CART REDUCE'
                            ELSE 'CART LOG'
                        END AS Activity_Type,
                        'COMPLETED' AS Status,
                        NULL AS Transaction_Number,
                        CONCAT('CART-', LPAD(cal.log_id, 6, '0')) AS Activity_Number,
                        COALESCE(
                            NULLIF(TRIM(cal.item_details), ''),
                            CONCAT('Cart action: ', COALESCE(NULLIF(TRIM(cal.action_type), ''), 'not specified'))
                        ) AS Details,
                        'cart_action_logs' AS Source_Table,
                        cal.log_id AS Source_ID
                    FROM cart_action_logs cal
                    LEFT JOIN users u4 ON cal.user_id = u4.User_ID
                    WHERE 1=1 {$dateSqlCart} {$chartSqlCart} {$scopeSubqueryCart}
                ";
            }

            $allParams = array_merge($dateParams, $chartParams, $scopeParams, $userParams, $roleParams, $actTypeParams, $roleEffParams);

            // --- ONE unified query: 4 UNION sources -> effective type -> single table ---
            // A sale whose status ended as VOIDED or CANCELLED is re-labelled so Voided
            // and Cancelled are shown as their own activity types (never merged together).
            $auditSql = "
                SELECT Event_Date, User_ID, User_Name, User_Role, Activity_Type, Status, Transaction_Number, Activity_Number, Details, Source_Table, Source_ID,
                       -- Sales rows resolve their Sale_ID here (Transaction_Number is the sale's
                       -- unique natural key) so the View modal can load the whole transaction
                       -- plus its order/status history. Order events only carry the number inside
                       -- their free-text Description, so it is parsed back out. NULL otherwise.
                       -- NOTE: every outer column must be qualified with eff_ev. An unqualified
                       -- Transaction_Number here resolves to sales.Transaction_Number inside the
                       -- subquery (inner scope wins), turning the comparison into a tautology
                       -- that matched Sale_ID 1 for every row.
                       CASE WHEN Source_Table = 'activity' AND Activity_Type IN ('SALE', 'VOIDED', 'CANCELLED', 'VOID')
                            THEN (SELECT sx.Sale_ID FROM sales sx WHERE sx.Transaction_Number = eff_ev.Transaction_Number LIMIT 1)
                            WHEN Source_Table = 'system_audit_logs' AND Activity_Type IN ('ONLINE_ORDER_UPDATE', 'ORDER_STATUS_UPDATE', 'PAYMENT_VERIFIED',
                                                                                          'PAYMENT_REJECTED', 'DELIVERY_RETRY', 'ORDER_CANCELLED', 'RIDER_ASSIGNED')
                            THEN (SELECT sx.Sale_ID FROM sales sx
                                  WHERE sx.Transaction_Number = TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(eff_ev.Details, '#', -1), ' ', 1)) LIMIT 1)
                            ELSE NULL END AS Sale_ID,
                       -- Same lookup for the channel, so Details can say 'Online Order' or
                       -- 'Walk-in Sale' from the record itself instead of guessing.
                       CASE WHEN Source_Table = 'activity' AND Activity_Type IN ('SALE', 'VOIDED', 'CANCELLED', 'VOID')
                            THEN (SELECT sx.is_Online FROM sales sx WHERE sx.Transaction_Number = eff_ev.Transaction_Number LIMIT 1)
                            WHEN Source_Table = 'system_audit_logs' AND Activity_Type IN ('ONLINE_ORDER_UPDATE', 'ORDER_STATUS_UPDATE', 'PAYMENT_VERIFIED',
                                                                                          'PAYMENT_REJECTED', 'DELIVERY_RETRY', 'ORDER_CANCELLED', 'RIDER_ASSIGNED')
                            THEN (SELECT sx.is_Online FROM sales sx
                                  WHERE sx.Transaction_Number = TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(eff_ev.Details, '#', -1), ' ', 1)) LIMIT 1)
                            ELSE NULL END AS Sale_Is_Online,
                       -- The sale's own status is the authoritative one for the View modal:
                       -- a Walk-in Sale must report its sales status (normally Completed) and
                       -- must never pick up an online-order status such as 'Preparing to Ship'.
                       CASE WHEN Source_Table = 'activity' AND Activity_Type IN ('SALE', 'VOIDED', 'CANCELLED', 'VOID')
                            THEN (SELECT sx.Status FROM sales sx WHERE sx.Transaction_Number = eff_ev.Transaction_Number LIMIT 1)
                            WHEN Source_Table = 'system_audit_logs' AND Activity_Type IN ('ONLINE_ORDER_UPDATE', 'ORDER_STATUS_UPDATE', 'PAYMENT_VERIFIED',
                                                                                          'PAYMENT_REJECTED', 'DELIVERY_RETRY', 'ORDER_CANCELLED', 'RIDER_ASSIGNED')
                            THEN (SELECT sx.Status FROM sales sx
                                  WHERE sx.Transaction_Number = TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(eff_ev.Details, '#', -1), ' ', 1)) LIMIT 1)
                            ELSE NULL END AS Sale_Status,
                       -- The transaction's money breakdown, shown in the View modal's details
                       -- table beside Status. Subtotal and Total come straight from the sale row.
                       -- Discount is deliberately NOT sales.Discount: that column only holds the
                       -- manual discount and stays 0 when a promo or points were applied, so it
                       -- would read 0.00 for every sale. The modal derives Discount as
                       -- Subtotal - Total (manual + promo + points) so the three figures agree.
                       CASE WHEN Source_Table = 'activity' AND Activity_Type IN ('SALE', 'VOIDED', 'CANCELLED', 'VOID')
                            THEN (SELECT sx.Subtotal FROM sales sx WHERE sx.Transaction_Number = eff_ev.Transaction_Number LIMIT 1)
                            WHEN Source_Table = 'system_audit_logs' AND Activity_Type IN ('ONLINE_ORDER_UPDATE', 'ORDER_STATUS_UPDATE', 'PAYMENT_VERIFIED',
                                                                                        'PAYMENT_REJECTED', 'DELIVERY_RETRY', 'ORDER_CANCELLED', 'RIDER_ASSIGNED')
                            THEN (SELECT sx.Subtotal FROM sales sx
                                  WHERE sx.Transaction_Number = TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(eff_ev.Details, '#', -1), ' ', 1)) LIMIT 1)
                            ELSE NULL END AS Sale_Subtotal,
                       CASE WHEN Source_Table = 'activity' AND Activity_Type IN ('SALE', 'VOIDED', 'CANCELLED', 'VOID')
                            THEN (SELECT sx.Total FROM sales sx WHERE sx.Transaction_Number = eff_ev.Transaction_Number LIMIT 1)
                            WHEN Source_Table = 'system_audit_logs' AND Activity_Type IN ('ONLINE_ORDER_UPDATE', 'ORDER_STATUS_UPDATE', 'PAYMENT_VERIFIED',
                                                                                        'PAYMENT_REJECTED', 'DELIVERY_RETRY', 'ORDER_CANCELLED', 'RIDER_ASSIGNED')
                            THEN (SELECT sx.Total FROM sales sx
                                  WHERE sx.Transaction_Number = TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(eff_ev.Details, '#', -1), ' ', 1)) LIMIT 1)
                            ELSE NULL END AS Sale_Total,
                       -- The sale's Promo_Breakdown JSON, shown as the Promo field in the View
                       -- modal (NONE when it is null or an empty array). It is the historical
                       -- record of what promo ran at the time, so it is preferred over the
                       -- current promotions row.
                       CASE WHEN Source_Table = 'activity' AND Activity_Type IN ('SALE', 'VOIDED', 'CANCELLED', 'VOID')
                            THEN (SELECT sx.Promo_Breakdown FROM sales sx WHERE sx.Transaction_Number = eff_ev.Transaction_Number LIMIT 1)
                            WHEN Source_Table = 'system_audit_logs' AND Activity_Type IN ('ONLINE_ORDER_UPDATE', 'ORDER_STATUS_UPDATE', 'PAYMENT_VERIFIED',
                                                                                        'PAYMENT_REJECTED', 'DELIVERY_RETRY', 'ORDER_CANCELLED', 'RIDER_ASSIGNED')
                            THEN (SELECT sx.Promo_Breakdown FROM sales sx
                                  WHERE sx.Transaction_Number = TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(eff_ev.Details, '#', -1), ' ', 1)) LIMIT 1)
                            ELSE NULL END AS Sale_Promo_Breakdown
                FROM (
                    SELECT
                        raw_ev.Event_Date,
                        raw_ev.User_ID,
                        raw_ev.User_Name,
                        raw_ev.User_Role,
                        raw_ev.Status,
                        raw_ev.Transaction_Number,
                        raw_ev.Activity_Number,
                        raw_ev.Details,
                        raw_ev.Source_Table,
                        raw_ev.Source_ID,
                        CASE
                            WHEN UPPER(COALESCE(raw_ev.Activity_Type, '')) IN ('SALE', 'VOID')
                                 AND UPPER(COALESCE(raw_ev.Status, '')) IN ('VOIDED', 'VOID') THEN 'VOIDED'
                            WHEN UPPER(COALESCE(raw_ev.Activity_Type, '')) IN ('SALE', 'VOID')
                                 AND UPPER(COALESCE(raw_ev.Status, '')) IN ('CANCELLED', 'CANCELED') THEN 'CANCELLED'
                            ELSE UPPER(COALESCE(raw_ev.Activity_Type, ''))
                        END AS Activity_Type
                    FROM (
                        -- SOURCE 1: Auth events (Login, Logout, Password Change, Forgot Password)
                        SELECT
                            sal.Log_Date AS Event_Date,
                            sal.User_ID AS User_ID,
                            COALESCE(CONCAT(u.First_Name, ' ', u.Last_Name), CONCAT('User #', sal.User_ID)) AS User_Name,
                            COALESCE(u.Role, '') AS User_Role,
                            sal.Action AS Activity_Type,
                            NULL AS Status,
                            NULL AS Transaction_Number,
                            NULL AS Activity_Number,
                            COALESCE(sal.Description, sal.Action) AS Details,
                            'system_audit_logs' AS Source_Table,
                            sal.Log_ID AS Source_ID
                        FROM system_audit_logs sal
                        LEFT JOIN users u ON sal.User_ID = u.User_ID
                        WHERE 1=1 {$dateSqlSystem} {$chartSqlSystem} {$scopeSubquerySystem}
                          AND (sal.User_ID = 0 OR u.User_ID IS NOT NULL)
                          AND COALESCE(sal.Description, '') NOT LIKE 'Customer%'

                        UNION ALL

                        -- SOURCE 2: Inventory audits (SOD/EOD)
                        SELECT
                            da.Created_At AS Event_Date,
                            da.Initiated_By AS User_ID,
                            COALESCE(CONCAT(u1.First_Name, ' ', u1.Last_Name), CONCAT('User #', da.Initiated_By), 'Unknown') AS User_Name,
                            COALESCE(u1.Role, '') AS User_Role,
                            da.Audit_Type AS Activity_Type,
                            NULL AS Status,
                            NULL AS Transaction_Number,
                            NULL AS Activity_Number,
                            CONCAT(da.Audit_Type, ' inventory audit completed — ', COALESCE(CONCAT(u1.First_Name, ' ', u1.Last_Name), CONCAT('User #', da.Initiated_By), 'Unknown')) AS Details,
                            'daily_audits' AS Source_Table,
                            da.Audit_ID AS Source_ID
                        FROM daily_audits da
                        LEFT JOIN users u1 ON da.Initiated_By = u1.User_ID
                        WHERE 1=1 {$dateSqlAudit} {$chartSqlAudit} {$scopeSubqueryAudit}

                        UNION ALL

                        -- SOURCE 3: All system activity (Sales, POs, Exchanges, Returns, Adjustments, Voids)
                        SELECT
                            t.Transaction_Date AS Event_Date,
                            t.Processed_By AS User_ID,
                            COALESCE(CONCAT(u2.First_Name, ' ', u2.Last_Name), CONCAT('User #', t.Processed_By), 'System') AS User_Name,
                            COALESCE(u2.Role, '') AS User_Role,
                            t.Activity_Type AS Activity_Type,
                            t.Status AS Status,
                            COALESCE(s.Transaction_Number, po.PO_Number) AS Transaction_Number,
                            t.Activity_Number AS Activity_Number,
                            CASE
                                -- Sales rows only carry a channel marker here. The final
                                -- Activity/Details text is assembled in PHP so the Activity
                                -- stays the fixed category (Sales) while the specific
                                -- order status moves into Details. These two literals are
                                -- the marker the renderer keys off, so keep them in sync.
                                WHEN t.Activity_Type = 'SALE'
                                     THEN CASE WHEN COALESCE(t.is_Online, 'No') = 'Yes' THEN 'Online Order' ELSE 'Walk-in Sale' END
                                ELSE COALESCE(
                                    NULLIF(TRIM(t.Notes), ''),
                                    CONCAT(t.Activity_Type, ' — ', COALESCE(
                                        po.PO_Number,
                                        s.Transaction_Number,
                                        CONCAT('Activity #', t.Activity_Number),
                                        t.Activity_Type
                                    ))
                                )
                            END AS Details,
                            'activity' AS Source_Table,
                            t.Activity_ID AS Source_ID
                        FROM `activity` t
                        LEFT JOIN users u2 ON t.Processed_By = u2.User_ID
                        LEFT JOIN purchase_orders po ON t.Activity_Type IN ('PURCHASE ORDER') AND t.Reference_ID = po.Purchase_Order_ID
                        LEFT JOIN sales s ON t.Activity_Type = 'SALE' AND t.Reference_ID = s.Sale_ID
                        -- SOD/EOD audits are already reported by SOURCE 2 (daily_audits).
                        -- audit.php also mirrors them into the activity feed, so those
                        -- mirror rows are dropped here to avoid listing each
                        -- Start/End of Day audit twice.
                        WHERE 1=1 {$dateSqlActivity} {$chartSqlActivity} {$scopeSubqueryAct}
                          AND UPPER(COALESCE(t.Activity_Type, '')) NOT IN ('SOD', 'EOD')
                        {$rtvSourceSql}
                        {$cartSourceSql}
                    ) raw_ev
                    WHERE 1=1 {$scopeOuterCond} {$userCond} {$roleCond}
                ) eff_ev
                WHERE 1=1 {$actTypeCond} {$roleCondEff}
                ORDER BY eff_ev.Event_Date DESC
            ";

            $auditStmt = $conn->prepare($auditSql);
            $auditStmt->execute($allParams);
            $allAuditLogs = $auditStmt->fetchAll(PDO::FETCH_ASSOC);

            // --- Build the two "Audit Logs" bar charts from the filtered report data ---
            $auditWeekMeta = [];
            if ($activityChartPeriod === 'year') {
                $activityPeriodKeys = ['2025', '2026'];
            } elseif ($activityChartPeriod === 'week') {
                // Week boundaries follow the real ISO-8601 calendar, which is the week
                // structure the Philippine calendar uses: weeks start on Monday and run
                // to Sunday. Each week is clipped to the selected month, so a month that
                // begins mid-week opens with a short first week and a month that ends
                // mid-week closes with a short last one.
                // The axis then counts those weeks from 1 within the chosen month
                // (Week 1, Week 2, ...), while $auditWeekIsoToIndex maps a record's
                // ISO week back to the position it occupies on that axis.
                $monthStart = new DateTimeImmutable(sprintf('%04d-%02d-01 12:00:00', $activityChartYear, $activityChartMonth));
                $monthEnd = $monthStart->modify('last day of this month');
                $weekCursor = $monthStart->modify('-' . ((int) $monthStart->format('N') - 1) . ' days');

                $activityPeriodKeys = [];
            $auditWeekMeta = [];
            $auditWeekIsoToIndex = [];
                $auditWeekIsoToIndex = [];
                $weekIndex = 0;
                while ($weekCursor <= $monthEnd) {
                    $weekIndex++;
                    $isoWeek = (int) $weekCursor->format('W');
                    $weekEnd = $weekCursor->modify('+6 days');
                    $segStart = $weekCursor < $monthStart ? $monthStart : $weekCursor;
                    $segEnd = $weekEnd > $monthEnd ? $monthEnd : $weekEnd;
                    $activityPeriodKeys[] = $weekIndex;
                    $auditWeekMeta[$weekIndex] = [$segStart, $segEnd];
                    $auditWeekIsoToIndex[$isoWeek] = $weekIndex;
                    $weekCursor = $weekCursor->modify('+7 days');
                }
            } elseif ($activityChartPeriod === 'day') {
                $activityPeriodKeys = range(1, (int) date('t', mktime(0, 0, 0, $activityChartMonth, 1, $activityChartYear)));
            } else {
                $activityPeriodKeys = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
            }
            // Bar chart series are role-appropriate: STAFF sees Purchase/RTV and stock
            // adjustments; CASHIER sees Sales/Exchanges and Returns/Voided/Cancelled;
            // ADMIN keeps the full set.
            if ($Role === 'INVENTORY_STAFF') {
                $auditColorsA = ['Purchase Orders' => '#3498db', 'RTV' => '#e67e22'];
                $auditGradA = [
                    'Purchase Orders' => 'linear-gradient(180deg,#3498db 0%,#2980b9 100%)',
                    'RTV' => 'linear-gradient(180deg,#e67e22 0%,#d35400 100%)',
                ];
                $auditColorsB = [
                    'Stock Addition' => '#2ecc71',
                    'Stock Discrepancy' => '#1d4ed8',
                    'Damaged' => '#e74c3c',
                    'Add Product' => '#9b59b6',
                ];
                $auditGradB = [
                    'Stock Addition' => 'linear-gradient(180deg,#2ecc71 0%,#27ae60 100%)',
                    'Stock Discrepancy' => 'linear-gradient(180deg,#1d4ed8 0%,#1e40af 100%)',
                    'Damaged' => 'linear-gradient(180deg,#e74c3c 0%,#c0392b 100%)',
                    'Add Product' => 'linear-gradient(180deg,#9b59b6 0%,#8e44ad 100%)',
                ];
            } elseif ($Role === 'CASHIER') {
                $auditColorsA = ['Sales' => '#2ecc71', 'Exchanges' => '#9b59b6'];
                $auditGradA = [
                    'Sales' => 'linear-gradient(180deg,#2ecc71 0%,#27ae60 100%)',
                    'Exchanges' => 'linear-gradient(180deg,#9b59b6 0%,#8e44ad 100%)',
                ];
                $auditColorsB = ['Returns' => '#f1c40f', 'Voided' => '#e74c3c', 'Cancelled' => '#be123c'];
                $auditGradB = [
                    'Returns' => 'linear-gradient(180deg,#f1c40f 0%,#f39c12 100%)',
                    'Voided' => 'linear-gradient(180deg,#e74c3c 0%,#c0392b 100%)',
                    'Cancelled' => 'linear-gradient(180deg,#be123c 0%,#9f1239 100%)',
                ];
            } else {
                $auditColorsA = ['Sales' => '#2ecc71', 'Purchase Orders' => '#3498db'];
                $auditGradA = [
                    'Sales' => 'linear-gradient(180deg,#2ecc71 0%,#27ae60 100%)',
                    'Purchase Orders' => 'linear-gradient(180deg,#3498db 0%,#2980b9 100%)',
                ];
                $auditColorsB = ['Sales' => '#2ecc71', 'Exchanges' => '#9b59b6', 'Returns' => '#f1c40f', 'Voided' => '#e74c3c', 'Cancelled' => '#be123c'];
                $auditGradB = [
                    'Sales' => 'linear-gradient(180deg,#2ecc71 0%,#27ae60 100%)',
                    'Exchanges' => 'linear-gradient(180deg,#9b59b6 0%,#8e44ad 100%)',
                    'Returns' => 'linear-gradient(180deg,#f1c40f 0%,#f39c12 100%)',
                    'Voided' => 'linear-gradient(180deg,#e74c3c 0%,#c0392b 100%)',
                    'Cancelled' => 'linear-gradient(180deg,#be123c 0%,#9f1239 100%)',
                ];
            }
            $auditChartDataA = [];
            $auditChartDataB = [];
            foreach ($activityPeriodKeys as $pk) {
                $auditChartDataA[(string) $pk] = array_fill_keys(array_keys($auditColorsA), 0);
                $auditChartDataB[(string) $pk] = array_fill_keys(array_keys($auditColorsB), 0);
            }
            $auditChartSeenA = [];
            $auditChartSeenB = [];

            foreach ($allAuditLogs as $alRow) {
                $alRawDate = trim((string) ($alRow['Event_Date'] ?? ''));
                if ($alRawDate === '') continue;
                $alTs = strtotime($alRawDate);
                if ($alTs === false || $alTs <= 0 || (int) date('Y', $alTs) < 1000) continue;

                if ($activityChartPeriod === 'day') {
                    if ((int) date('Y', $alTs) !== $activityChartYear || (int) date('n', $alTs) !== $activityChartMonth) continue;
                } elseif ($activityChartPeriod === 'week') {
                    if ((int) date('Y', $alTs) !== $activityChartYear || (int) date('n', $alTs) !== $activityChartMonth) continue;
                } elseif ($activityChartPeriod === 'year' && !in_array((int) date('Y', $alTs), [2025, 2026], true)) {
                    continue;
                }

                $pk = (string) match ($activityChartPeriod) {
                    'year' => date('Y', $alTs),
                    // ISO week -> that week's 1-based slot on the axis. A record whose
                    // ISO week is not on the axis yields 0, which is not a key in
                    // $auditChartDataA, so the guard below drops it.
                    'week' => $auditWeekIsoToIndex[(int) date('W', $alTs)] ?? 0,
                    'day' => (int) date('j', $alTs),
                    default => date('M', $alTs),
                };
                if (!isset($auditChartDataA[$pk])) continue;

                $alType = strtoupper(trim((string) ($alRow['Activity_Type'] ?? '')));
                $alEntry = (string) ($alRow['Source_Table'] ?? '') . '#' . (string) ($alRow['Source_ID'] ?? '');

                if ($Role === 'INVENTORY_STAFF') {
                    $seriesA = match (true) {
                        $alType === 'PURCHASE ORDER' || $alType === 'PURCHASE' => 'Purchase Orders',
                        $alType === 'RTV' || $alType === 'RETURN_SUPPLIER' => 'RTV',
                        default => null,
                    };
                    $seriesB = match (true) {
                        $alType === 'STOCK ADDITION' => 'Stock Addition',
                        $alType === 'STOCK DISCREPANCY' => 'Stock Discrepancy',
                        $alType === 'ADJUSTMENT' && stripos((string) ($alRow['Details'] ?? ''), '[INFO UPDATE]') === false => 'Damaged',
                        $alType === 'ADD PRODUCT' => 'Add Product',
                        default => null,
                    };
                } elseif ($Role === 'CASHIER') {
                    $seriesA = match (true) {
                        $alType === 'SALE' => 'Sales',
                        $alType === 'EXCHANGE' => 'Exchanges',
                        default => null,
                    };
                    $seriesB = match (true) {
                        $alType === 'RETURN' || $alType === 'RETURNED' => 'Returns',
                        $alType === 'VOIDED' || $alType === 'VOID' => 'Voided',
                        $alType === 'CANCELLED' => 'Cancelled',
                        default => null,
                    };
                } else {
                    $seriesA = match (true) {
                        $alType === 'SALE' => 'Sales',
                        $alType === 'PURCHASE ORDER' || $alType === 'PURCHASE' => 'Purchase Orders',
                        default => null,
                    };
                    $seriesB = match (true) {
                        $alType === 'SALE' => 'Sales',
                        $alType === 'EXCHANGE' => 'Exchanges',
                        $alType === 'RETURN' || $alType === 'RETURNED' => 'Returns',
                        $alType === 'VOIDED' || $alType === 'VOID' => 'Voided',
                        $alType === 'CANCELLED' => 'Cancelled',
                        default => null,
                    };
                }
                if ($seriesA !== null && !isset($auditChartSeenA[$pk][$seriesA][$alEntry])) {
                    $auditChartSeenA[$pk][$seriesA][$alEntry] = true;
                    $auditChartDataA[$pk][$seriesA]++;
                }

                if ($seriesB !== null && !isset($auditChartSeenB[$pk][$seriesB][$alEntry])) {
                    $auditChartSeenB[$pk][$seriesB][$alEntry] = true;
                    $auditChartDataB[$pk][$seriesB]++;
                }
            }

            $auditChartTotalsA = [];
            $auditChartTotalsB = [];
            foreach ($auditChartDataA as $sub) foreach ($sub as $k => $v) $auditChartTotalsA[$k] = ($auditChartTotalsA[$k] ?? 0) + $v;
            foreach ($auditChartDataB as $sub) foreach ($sub as $k => $v) $auditChartTotalsB[$k] = ($auditChartTotalsB[$k] ?? 0) + $v;
            $auditChartGrandA = array_sum($auditChartTotalsA);
            $auditChartGrandB = array_sum($auditChartTotalsB);
            $auditChartMaxA = max(1, max(array_map('max', $auditChartDataA)));
            $auditChartMaxB = max(1, max(array_map('max', $auditChartDataB)));

            $auditChartClass = 'activity-bar-chart-' . htmlspecialchars($activityChartPeriod, ENT_QUOTES, 'UTF-8');
            if ($activityChartPeriod === 'day') {
                $auditChartSubtitle = date('F', mktime(0, 0, 0, $activityChartMonth, 1)) . ' ' . $activityChartYear . ' - daily activity counts';
            } elseif ($activityChartPeriod === 'week') {
                $auditChartSubtitle = 'Weekly activity counts for ' . date('F', mktime(0, 0, 0, $activityChartMonth, 1)) . ' ' . $activityChartYear;
            } elseif ($activityChartPeriod === 'month') {
                $auditChartSubtitle = 'Activity counts for ' . date('F', mktime(0, 0, 0, $activityChartMonth, 1)) . ' ' . $activityChartYear;
            } else {
                $auditChartSubtitle = 'Activity counts grouped per year';
            }

            // Week date-range tooltips + axis labels for the bar labels
            $auditBarTitles = [];
            $auditPeriodLabels = [];
            $auditPeriodRanges = [];
            if ($activityChartPeriod === 'week') {
                foreach ($activityPeriodKeys as $wk) {
                    $wkKey = (string) $wk;
                    [$segStart, $segEnd] = $auditWeekMeta[(int) $wk];
                    $auditBarTitles[$wkKey] = $segStart->format('M j') . ' - ' . $segEnd->format('M j, Y');
                    $auditPeriodLabels[$wkKey] = 'Week ' . $wk;
                    // Compact range for the axis. Segments are clipped to the selected
                    // month, so both ends share it and the month prints only once.
                    $auditPeriodRanges[$wkKey] = $segStart->format('M j') . ' - ' . $segEnd->format('j');
                }
            }

            $totalRecords = count($allAuditLogs);
            $totalPages = $render_full_table ? 1 : max(1, ceil($totalRecords / $limit));
            $reportData = $render_full_table ? $allAuditLogs : array_slice($allAuditLogs, $offset, $limit);

            // --- Sales insight: Top Selling Products (Audit Logs -> Activity Type = Sales only) ---
            // Shown only when the Record Category filter is Sales.
            //
            // The money boxes (Total Sales / Total Profit) use the SAME per-sale
            // formula as the Total Sales Revenue header in sales.php so the two
            // pages tally:
            //   - EXCHANGED sale -> replacement value (latest COMPLETED exchange
            //     activity) + its remaining SOLD lines;
            //   - sale containing RETURNED lines -> value of the returned lines;
            //   - otherwise -> s.Total (net of Discount_Amount / Promo_Discount).
            // The sale set is gated exactly like sales.php: every status counts
            // EXCEPT pending 'Payment Verification', VOIDED and CANCELLED (matched
            // case-insensitively, so 'Cancelled' is out too). The same gate drives
            // Total Profit, so an excluded sale can never contribute profit.
            // NOTE: to stay identical to sales.php, paid 'Payment Verified' orders
            // and 'Re-upload Proof of Payment' count as revenue here.
            // The day window follows s.Sale_Date (like sales.php, not Revenue_Date)
            // and non-admins are scoped to their own sales. Roles outside the Sales
            // scope (e.g. INVENTORY_STAFF) get an empty set.
            $isSalesActivityView = ($activity_filter === 'SALE');
            $salesTopProducts = [];
            $salesTopTotalUnits = 0;
            $salesTopTotalRevenue = 0;
            $salesTopTotalProfit = 0;
            $salesTopMaxUnits = 1;
            $salesTopSubtitle = '';
            if ($isSalesActivityView && ($roleScopeEffTypes === null || in_array('SALE', $roleScopeEffTypes, true))) {
                try {
                    // Revenue gate, mirrored from sales.php (case-insensitive).
                    $salesTopRevOK = "UPPER(COALESCE(s.Status,'')) NOT IN ('PAYMENT VERIFICATION','VOIDED','CANCELLED','CANCELED')";
                    $salesTopConds = [$salesTopRevOK];
                    $salesTopParams = [];
                    if ($is_date_filter) {
                        $salesTopConds[] = "s.Sale_Date BETWEEN :sales_top_from AND :sales_top_to";
                        $salesTopParams[':sales_top_from'] = $date_from . ' 00:00:00';
                        $salesTopParams[':sales_top_to'] = $date_to . ' 23:59:59';
                    }
                    if ($isAuditLogScoped) {
                        $salesTopConds[] = "s.User_ID = :sales_top_uid";
                        $salesTopParams[':sales_top_uid'] = $scopedUserId;
                    }
                    // Date/scope only here; the revenue gate stays in the CASE so the
                    // totals query mirrors the sales.php subquery structure.
                    $salesTopScopeWhere = [];
                    if ($is_date_filter) {
                        $salesTopScopeWhere[] = "s.Sale_Date BETWEEN :sales_top_from AND :sales_top_to";
                    }
                    if ($isAuditLogScoped) {
                        $salesTopScopeWhere[] = "s.User_ID = :sales_top_uid";
                    }
                    $salesTopScopeSql = $salesTopScopeWhere ? ('WHERE ' . implode(' AND ', $salesTopScopeWhere)) : '';

                    // Per-sale NET total — identical branches to sales.php.
                    $salesTopNetExpr = "CASE
                        WHEN s.Status = 'EXCHANGED' THEN COALESCE((
                            SELECT SUM(ad.Unit_Price * ad.Quantity)
                            FROM activity_details ad
                            JOIN activity a ON a.Activity_ID = ad.Activity_ID
                            WHERE a.Activity_Type = 'EXCHANGE'
                              AND a.Status = 'COMPLETED'
                              AND a.Reference_ID = s.Sale_ID
                            ORDER BY a.Activity_ID DESC
                            LIMIT 1
                        ), 0)
                        + COALESCE((
                            SELECT SUM(si2.Price * si2.Quantity)
                            FROM sales_item si2
                            WHERE si2.Sale_ID = s.Sale_ID
                              AND si2.Status = 'SOLD'
                        ), 0)
                        WHEN EXISTS (SELECT 1 FROM sales_item si2 WHERE si2.Sale_ID = s.Sale_ID AND si2.Status = 'RETURNED')
                        THEN COALESCE((
                            SELECT SUM(si2.Price * si2.Quantity)
                            FROM sales_item si2
                            WHERE si2.Sale_ID = s.Sale_ID
                              AND si2.Status = 'RETURNED'
                        ), 0)
                        ELSE s.Total
                    END";

                    // Historical batch cost of one sales_item row (same helper as the
                    // rest of reports.php — cost stays tied to the PO batch).
                    //
                    // PROMO / B1T1 NOTE — enforced profit formula:
                    //   Profit = Actual Paid (s.Total branch above) − Cost of ALL
                    //   units handed to the customer.
                    // Both writers (walk-in POS.php, online process_payment.php)
                    // record sales_item.Quantity as the TOTAL units given: paid +
                    // B1T1 free units together (free = floor(qty/2), discount =
                    // free × unit price, stock is decremented by the same qty),
                    // and promo freebies (e.g. socks) are stored as extra Price=0
                    // rows. So costing every non-returned/non-exchanged line at
                    // its full Quantity already costs every free/given unit, and
                    // s.Total is already net of manual/promo discounts and points
                    // (verified: Total = Subtotal − Discount − Promo − Points on
                    // every row). Negative results are kept as-is (loss).
                    // Owner policy: the Sock-Freebies promo category is EXCLUDED
                    // from profit cost (its lines carry no revenue either), so
                    // freebie socks never move Total Profit. Revenue is untouched.
                    // The COALESCE(..., 0) only guarantees a unit with a genuinely
                    // unknown cost still contributes a row instead of vanishing
                    // from SUM() via NULL; it changes no existing figure.
                    $salesTopHistCogs = "COALESCE((" . historicalBatchCostExpr('si2', 's', 'p2.Cost_Price') . "), 0)";
                    $salesTopSoldCogs = "COALESCE((SELECT SUM(si2.Quantity * ({$salesTopHistCogs}))
                        FROM sales_item si2
                        JOIN product_variants pv2 ON pv2.Variant_ID = si2.Variant_ID
                        JOIN products p2 ON p2.Product_ID = pv2.Product_ID
                        LEFT JOIN category c2 ON c2.Category_ID = p2.Category_ID
                        WHERE si2.Sale_ID = s.Sale_ID
                          AND UPPER(COALESCE(si2.Status, '')) NOT IN ('RETURNED', 'EXCHANGED')
                          AND COALESCE(c2.Category_Name, '') != 'Sock-Freebies'), 0)";
                    $salesTopReturnedCogs = "COALESCE((SELECT SUM(si2.Quantity * ({$salesTopHistCogs}))
                        FROM sales_item si2
                        JOIN product_variants pv2 ON pv2.Variant_ID = si2.Variant_ID
                        JOIN products p2 ON p2.Product_ID = pv2.Product_ID
                        LEFT JOIN category c2 ON c2.Category_ID = p2.Category_ID
                        WHERE si2.Sale_ID = s.Sale_ID
                          AND UPPER(COALESCE(si2.Status, '')) = 'RETURNED'
                          AND COALESCE(c2.Category_Name, '') != 'Sock-Freebies'), 0)";
                    // Cost of the replacement items handed out on an exchange (latest
                    // COMPLETED exchange only, mirroring the revenue branch). Valued
                    // at product cost since exchange lines carry selling prices.
                    $salesTopReplCogs = "COALESCE((SELECT SUM(ad.Quantity * COALESCE(p3.Cost_Price, 0))
                        FROM activity_details ad
                        JOIN activity a ON a.Activity_ID = ad.Activity_ID
                        LEFT JOIN product_variants pv3 ON pv3.Variant_ID = ad.Variant_ID
                        LEFT JOIN products p3 ON p3.Product_ID = pv3.Product_ID
                        LEFT JOIN category c3 ON c3.Category_ID = p3.Category_ID
                        WHERE a.Activity_Type = 'EXCHANGE'
                          AND a.Status = 'COMPLETED'
                          AND a.Reference_ID = s.Sale_ID
                          AND COALESCE(c3.Category_Name, '') != 'Sock-Freebies'
                          AND a.Activity_ID = (SELECT MAX(a2.Activity_ID) FROM activity a2
                              WHERE a2.Activity_Type = 'EXCHANGE' AND a2.Status = 'COMPLETED'
                                AND a2.Reference_ID = s.Sale_ID)), 0)";
                    $salesTopExchCogs = "COALESCE((SELECT SUM(si2.Quantity * ({$salesTopHistCogs}))
                        FROM sales_item si2
                        JOIN product_variants pv2 ON pv2.Variant_ID = si2.Variant_ID
                        JOIN products p2 ON p2.Product_ID = pv2.Product_ID
                        LEFT JOIN category c2 ON c2.Category_ID = p2.Category_ID
                        WHERE si2.Sale_ID = s.Sale_ID AND si2.Status = 'SOLD'
                          AND COALESCE(c2.Category_Name, '') != 'Sock-Freebies'), 0) + ({$salesTopReplCogs})";
                    // Cost of goods follows the same branches as revenue, so profit
                    // always compares like with like.
                    $salesTopCogsExpr = "CASE
                        WHEN s.Status = 'EXCHANGED' THEN ({$salesTopExchCogs})
                        WHEN EXISTS (SELECT 1 FROM sales_item si2 WHERE si2.Sale_ID = s.Sale_ID AND si2.Status = 'RETURNED')
                        THEN ({$salesTopReturnedCogs})
                        ELSE ({$salesTopSoldCogs})
                    END";
                    // Net units actually sold (returned/exchanged lines don't count).
                    $salesTopUnitsExpr = "COALESCE((SELECT SUM(si2.Quantity)
                        FROM sales_item si2
                        WHERE si2.Sale_ID = s.Sale_ID
                          AND UPPER(COALESCE(si2.Status, '')) NOT IN ('RETURNED', 'EXCHANGED')), 0)";

                    // Totals over ALL matching sales (no LIMIT) — this is what the
                    // Total Sales / Total Profit boxes show.
                    $salesTopTotalsStmt = $conn->prepare("
                        SELECT
                            COALESCE(SUM(CASE WHEN {$salesTopRevOK} THEN ({$salesTopNetExpr}) ELSE 0 END), 0) AS Total_Sales,
                            COALESCE(SUM(CASE WHEN {$salesTopRevOK} THEN ({$salesTopCogsExpr}) ELSE 0 END), 0) AS Total_COGS,
                            COALESCE(SUM(CASE WHEN {$salesTopRevOK} THEN ({$salesTopUnitsExpr}) ELSE 0 END), 0) AS Total_Units,
                            COUNT(DISTINCT CASE WHEN {$salesTopRevOK} THEN s.Sale_ID END) AS Txn_Count
                        FROM sales s
                        {$salesTopScopeSql}
                    ");
                    $salesTopTotalsStmt->execute($salesTopParams);
                    $salesTopTotals = $salesTopTotalsStmt->fetch(PDO::FETCH_ASSOC) ?: [];
                    $salesTopTotalRevenue = (float) ($salesTopTotals['Total_Sales'] ?? 0);
                    $salesTopTotalProfit = (float) ($salesTopTotals['Total_Sales'] ?? 0) - (float) ($salesTopTotals['Total_COGS'] ?? 0);
                    $salesTopTotalUnits = (int) ($salesTopTotals['Total_Units'] ?? 0);

                    // Graph: top 10 products by net units sold under the same sale
                    // set (returned/exchanged lines excluded from ranking too).
                    // Sock-Freebies are promo giveaways, not sold products, so they
                    // are excluded from this ranking only (same predicate used in
                    // sales.php / the View modal). Money boxes below intentionally
                    // still cover every sale so they keep tallying sales.php.
                    $salesTopWhere = implode(' AND ', $salesTopConds);
                    $salesTopStmt = $conn->prepare("
                        SELECT p.Product_Name, p.Brand,
                               SUM(si.Quantity) AS Units_Sold,
                               SUM(si.Subtotal) AS Revenue,
                               COUNT(DISTINCT s.Sale_ID) AS Txn_Count
                        FROM sales s
                        JOIN sales_item si ON si.Sale_ID = s.Sale_ID
                        JOIN product_variants pv ON pv.Variant_ID = si.Variant_ID
                        JOIN products p ON p.Product_ID = pv.Product_ID
                        LEFT JOIN category cat ON cat.Category_ID = p.Category_ID
                        WHERE {$salesTopWhere}
                          AND UPPER(COALESCE(si.Status, '')) NOT IN ('RETURNED', 'EXCHANGED')
                          AND COALESCE(cat.Category_Name, '') != 'Sock-Freebies'
                        GROUP BY p.Product_ID, p.Product_Name, p.Brand
                        ORDER BY Units_Sold DESC
                        LIMIT 10
                    ");
                    $salesTopStmt->execute($salesTopParams);
                    $salesTopProducts = $salesTopStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
                    foreach ($salesTopProducts as $stp) {
                        $salesTopMaxUnits = max($salesTopMaxUnits, (int) ($stp['Units_Sold'] ?? 0));
                    }
                    $salesTopSubtitle = $is_date_filter
                        ? ('Units sold · ' . $date_from . ' to ' . $date_to)
                        : 'Units sold · all recorded sales';
                } catch (Exception $e) {
                    $salesTopProducts = [];
                }
            }

            // Attach line items for audit rows that represent multi-product transactions.
            foreach ($reportData as $idx => $r) {
                $reportData[$idx]['details_data'] = [];
                if (($r['Source_Table'] ?? '') === 'daily_audits' && !empty($r['Source_ID'])) {
                    try {
                        $detailStmt = $conn->prepare("SELECT ad.Expected_Qty, ad.Counted_Qty, ad.Variance, ad.Reason,
                            pv.SKU, p.Product_Name, p.Brand,
                            sz.Size, sz.Size_Unit, cl.Color_Name
                            FROM audit_details ad
                            LEFT JOIN product_variants pv ON ad.Variant_ID = pv.Variant_ID
                            LEFT JOIN products p ON pv.Product_ID = p.Product_ID
                            LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
                            LEFT JOIN colors cl ON pv.Color_ID = cl.Color_ID
                            WHERE ad.Audit_ID = ? ORDER BY p.Brand, p.Product_Name ASC");
                        $detailStmt->execute([(int) $r['Source_ID']]);
                        $reportData[$idx]['details_data'] = $detailStmt->fetchAll(PDO::FETCH_ASSOC);
                    } catch (PDOException $e) {
                    }
                } elseif (($r['Source_Table'] ?? '') === 'activity'
                    && in_array(strtoupper((string) ($r['Activity_Type'] ?? '')), ['PURCHASE ORDER', 'PURCHASE'], true)
                    && trim((string) ($r['Transaction_Number'] ?? '')) !== '') {
                    try {
                        $detailStmt = $conn->prepare("
                            SELECT po.PO_Number, po.Quantity_Ordered, po.Quantity_Received, po.Status,
                                   COALESCE(rtv.Returned_Qty, 0) AS Quantity_Returned,
                                   p.Brand, p.Product_Name, pv.SKU,
                                   sz.Size, sz.Size_Unit, cl.Color_Name
                            FROM purchase_orders po
                            LEFT JOIN product_variants pv ON po.Variant_ID = pv.Variant_ID
                            LEFT JOIN products p ON pv.Product_ID = p.Product_ID
                            LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
                            LEFT JOIN colors cl ON pv.Color_ID = cl.Color_ID
                            LEFT JOIN (
                                SELECT PO_ID, SUM(Quantity) AS Returned_Qty
                                FROM rtv_records
                                WHERE PO_ID IS NOT NULL
                                GROUP BY PO_ID
                            ) rtv ON rtv.PO_ID = po.Purchase_Order_ID
                            WHERE po.PO_Number = ?
                            ORDER BY po.Purchase_Order_ID ASC
                        ");
                        $detailStmt->execute([trim((string) $r['Transaction_Number'])]);
                        $reportData[$idx]['details_data'] = $detailStmt->fetchAll(PDO::FETCH_ASSOC);
                    } catch (PDOException $e) {
                    }
                } elseif (($r['Source_Table'] ?? '') === 'rtv_records' && !empty($r['Source_ID'])) {
                    try {
                        $rtvLookup = $conn->prepare("SELECT PO_ID FROM rtv_records WHERE rtv_id = ? LIMIT 1");
                        $rtvLookup->execute([(int) $r['Source_ID']]);
                        $poId = (int) ($rtvLookup->fetchColumn() ?: 0);
                        $rtvWhere = $poId > 0 ? 'r.PO_ID = ?' : 'r.rtv_id = ?';
                        $detailStmt = $conn->prepare("
                            SELECT r.rtv_id AS RTV_ID, po.PO_Number, r.Quantity,
                                   r.Status AS RTV_Status, r.Reason AS Return_Reason,
                                   p.Brand, p.Product_Name, pv.SKU,
                                   sz.Size, sz.Size_Unit, cl.Color_Name
                            FROM rtv_records r
                            LEFT JOIN purchase_orders po ON r.PO_ID = po.Purchase_Order_ID
                            LEFT JOIN product_variants pv ON r.Variant_ID = pv.Variant_ID
                            LEFT JOIN products p ON pv.Product_ID = p.Product_ID
                            LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
                            LEFT JOIN colors cl ON pv.Color_ID = cl.Color_ID
                            WHERE $rtvWhere
                            ORDER BY r.rtv_id ASC
                        ");
                        $detailStmt->execute([$poId > 0 ? $poId : (int) $r['Source_ID']]);
                        $rtvItems = $detailStmt->fetchAll(PDO::FETCH_ASSOC);
                        foreach ($rtvItems as &$rtvItem) {
                            $reason = trim((string) ($rtvItem['Return_Reason'] ?? ''));
                            if (preg_match('/\bReason:\s*(.*?)(?:\s+Notes:|$)/i', $reason, $reasonMatch)) {
                                $reason = trim($reasonMatch[1]);
                            }
                            $rtvItem['Return_Reason'] = $reason;
                        }
                        unset($rtvItem);
                        $reportData[$idx]['details_data'] = $rtvItems;
                    } catch (PDOException $e) {
                    }
                }
            }
            break;

        case 'daily_audit':
            $reportTitle = 'Daily Inventory Audit';
            $reportDescription = 'Daily manual inventory counts (Start & End of Day) grouped by audit date';

            $dailyAuditDateSql = $is_date_filter ? "AND DATE(da.Audit_Date) BETWEEN :date_from AND :date_to" : "";
            $dailyAuditParams = $is_date_filter ? [':date_from' => $date_from, ':date_to' => $date_to] : [];

            // Each row = one Audit_Date (SOD and EOD combined), newest date first
            $dailyAuditSql = "
                SELECT
                    da.Audit_Date,
                    MIN(COALESCE(CONCAT(u1.First_Name, ' ', u1.Last_Name), 'Unknown User')) AS Initiator,
                    MAX(CASE WHEN da.Audit_Type = 'SOD' THEN da.Status END) AS SOD_Status,
                    MAX(CASE WHEN da.Audit_Type = 'EOD' THEN da.Status END) AS EOD_Status,
                    MAX(CASE WHEN da.Audit_Type = 'SOD' THEN da.Audit_ID END) AS SOD_Audit_ID,
                    MAX(CASE WHEN da.Audit_Type = 'EOD' THEN da.Audit_ID END) AS EOD_Audit_ID,
                    (SELECT COUNT(DISTINCT ad.Variant_ID)
                        FROM daily_audits d1
                        JOIN audit_details ad ON ad.Audit_ID = d1.Audit_ID
                        WHERE d1.Audit_Date = da.Audit_Date) AS Total_Items,
                    (SELECT COALESCE(SUM(ABS(ad2.Variance)), 0)
                        FROM daily_audits d2
                        JOIN audit_details ad2 ON ad2.Audit_ID = d2.Audit_ID
                        WHERE d2.Audit_Date = da.Audit_Date) AS Total_Variance
                FROM daily_audits da
                LEFT JOIN users u1 ON da.Initiated_By = u1.User_ID
                WHERE 1=1 {$dailyAuditDateSql}
                GROUP BY da.Audit_Date
                ORDER BY da.Audit_Date DESC
            ";
            $dailyAuditStmt = $conn->prepare($dailyAuditSql);
            $dailyAuditStmt->execute($dailyAuditParams);
            $allDailyAudits = $dailyAuditStmt->fetchAll(PDO::FETCH_ASSOC);

            $totalRecords = count($allDailyAudits);
            $totalPages = $render_full_table ? 1 : max(1, ceil($totalRecords / $limit));
            $reportData = $render_full_table ? $allDailyAudits : array_slice($allDailyAudits, $offset, $limit);
            break;

        case 'customers':
            $reportTitle = 'Customer Life-time Value';
            $reportDescription = 'Who are your best customers?';

            $search = $_GET['search'] ?? '';
            $where = ["1=1"];
            $params = [];

            if ($search) {
                $where[] = "(c.First_Name LIKE :search OR c.Last_Name LIKE :search OR c.FB_Name LIKE :search OR c.Contact_Number LIKE :search)";
                $params[':search'] = "%$search%";
            }

            if ($is_date_filter) {
                $where[] = "c.Created_At BETWEEN :date_from AND :date_to";
                $params[':date_from'] = $date_from . ' 00:00:00';
                $params[':date_to'] = $date_to . ' 23:59:59';
            }

            $whereSQL = implode(" AND ", $where);
            $sql = "
    SELECT c.*, 
           COUNT(s.Sale_ID) as Total_Orders,
           SUM(CASE WHEN UPPER(TRIM(COALESCE(s.Status, ''))) NOT IN ('VOIDED', 'CANCELLED', 'PAYMENT VERIFICATION') THEN s.Total ELSE 0 END) as Total_Spent
    FROM customer c
    LEFT JOIN sales s ON c.Customer_ID = s.Customer_ID
    WHERE $whereSQL
    GROUP BY c.Customer_ID
    ORDER BY c.Created_At DESC
";
            $stmt = $conn->prepare($sql);
            $stmt->execute($params);
            $allCustomers = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $totalRecords = count($allCustomers);
            $totalPages = $render_full_table ? 1 : max(1, ceil($totalRecords / $limit));
            $reportData = $render_full_table ? $allCustomers : array_slice($allCustomers, $offset, $limit);

            // Fetch stats for the header
            $totalCustomers = $conn->query("SELECT COUNT(*) FROM customer")->fetchColumn();
            $totalTransactions = $conn->query("SELECT COUNT(*) FROM sales WHERE Customer_ID IS NOT NULL AND Status = 'COMPLETED'")->fetchColumn();
            $totalRevenue = $conn->query(
                "SELECT 
        COALESCE((SELECT SUM(Total) FROM sales WHERE Customer_ID IS NOT NULL AND UPPER(TRIM(COALESCE(Status, ''))) NOT IN ('VOIDED', 'CANCELLED', 'PAYMENT VERIFICATION')), 0)
        + COALESCE((SELECT SUM(Exchange_Difference) FROM activity WHERE Customer_ID IS NOT NULL AND Activity_Type = 'EXCHANGE' AND Status = 'COMPLETED'), 0)
    "
            )->fetchColumn() ?? 0;

            if ($customerChartPeriod === 'year') {
                $customerChartKeys = ['2025', '2026'];
            } elseif ($customerChartPeriod === 'day') {
                $customerChartKeys = range(1, cal_days_in_month(CAL_GREGORIAN, $customerChartMonth, $customerChartYear));
            } else {
                $customerChartKeys = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
            }
            $customerChartData = array_fill_keys($customerChartKeys, 0);
            foreach ($allCustomers as $customer) {
                $createdAt = $customer['Created_At'] ?? null;
                $timestamp = $createdAt ? strtotime($createdAt) : false;
                if ($timestamp === false) {
                    continue;
                }
                if (
                    $customerChartPeriod === 'day'
                    && ((int) date('Y', $timestamp) !== $customerChartYear
                        || (int) date('n', $timestamp) !== $customerChartMonth)
                ) {
                    continue;
                }
                if (
                    $customerChartPeriod === 'month'
                    && (int) date('Y', $timestamp) !== $customerChartYear
                ) {
                    continue;
                }
                if (
                    $customerChartPeriod === 'year'
                    && !in_array((int) date('Y', $timestamp), [2025, 2026], true)
                ) {
                    continue;
                }
                $customerChartKey = match ($customerChartPeriod) {
                    'year' => date('Y', $timestamp),
                    'day' => (int) date('j', $timestamp),
                    default => date('M', $timestamp),
                };
                if (isset($customerChartData[$customerChartKey])) {
                    $customerChartData[$customerChartKey]++;
                }
            }
            break;

        default:
            $reportTitle = 'Select a Report';
            $reportDescription = 'Please select a report type from the tabs above.';
            break;
    }

} catch (PDOException $e) {
    error_log("Report Error [" . $report_type . "]: " . $e->getMessage());
    $error_msg = "Error generating report. Please try again or contact support.";
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports - Kicks on the South</title>

    <!-- Font Awesome Icons -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

    <!-- External Stylesheets -->
    <link rel="stylesheet" href="style.css?v=<?php echo filemtime('style.css'); ?>">
    <!-- Flatpickr datepicker -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/flatpickr/dist/flatpickr.min.css">

    <style>
        /* Categorized Reports Navigation */
        .reports-nav-container {
            margin-bottom: 25px;
            background: var(--bg-card);
            border-radius: 12px;
            padding: 5px;
            box-shadow: var(--shadow);
            border: 1px solid var(--border-color);
        }

        .receipt-close {
            position: absolute;
            top: 12px;
            right: 15px;
            width: 32px;
            height: 32px;
            border: none;
            border-radius: 50%;
            background: #222;
            color: #fff;
            font-size: 24px;
            line-height: 28px;
            cursor: pointer;
        }

        .receipt-close:hover {
            background: #c00;
        }

        .reports-nav-list {
            display: flex;
            flex-wrap: wrap;
            list-style: none;
            padding: 0;
            margin: 0;
            gap: 5px;
        }

        .nav-item-dropdown {
            position: relative;
        }

        .nav-category-toggle {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 12px 20px;
            color: var(--text-secondary);
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
            border-radius: 8px;
            transition: all 0.2s ease;
            background: none;
            border: none;
            font-size: 14px;
            white-space: nowrap;
        }

        .nav-category-toggle:hover {
            background: var(--bg-primary);
            color: var(--text-primary);
        }

        .nav-category-toggle.active {
            color: #c11b17;
            background: rgba(193, 27, 23, 0.08);
        }

        .nav-category-toggle i.fa-chevron-down {
            font-size: 12px;
            transition: transform 0.2s ease;
        }

        .nav-item-dropdown.open .nav-category-toggle i.fa-chevron-down {
            transform: rotate(180deg);
        }

        .dropdown-menu {
            display: none;
            position: absolute;
            top: 100%;
            left: 0;
            z-index: 1000;
            min-width: 200px;
            padding: 8px 0;
            margin-top: 5px;
            background: var(--bg-card);
            border-radius: 10px;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.35);
            border: 1px solid var(--border-color);
            animation: slideDown 0.2s ease-out;
        }

        @keyframes slideDown {
            from {
                opacity: 0;
                transform: translateY(-10px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .nav-item-dropdown.open .dropdown-menu {
            display: block;
        }

        .dropdown-item {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 10px 20px;
            color: var(--text-secondary);
            text-decoration: none;
            font-size: 14px;
            transition: all 0.2s;
        }

        .dropdown-item i {
            width: 16px;
            text-align: center;
            color: var(--text-secondary);
        }

        .dropdown-item:hover {
            background: var(--bg-primary);
            color: #c11b17;
        }

        .dropdown-item:hover i {
            color: #c11b17;
        }

        .print-only-header {
            display: none !important;
        }

        @media print {
            .print-only-header {
                display: flex !important;
                margin-bottom: 12px !important;
                padding-bottom: 12px !important;
                border-bottom: 1px solid #000 !important;
                font-size: 1rem !important;
            }




            .print-only-header h1,
            .print-only-header h2,
            .print-only-header .print-meta {
                color: #000 !important;
            }

            .print-only-header h1 {
                font-size: 1.4rem !important;
                margin-bottom: 0.25rem !important;
            }

            .print-only-header h2 {
                font-size: 1.1rem !important;
                margin-top: 0.25rem !important;
            }
        }

        .dropdown-item.active {

            color: #c11b17;
            background: rgba(193, 27, 23, 0.08);
            font-weight: 600;
        }

        .dropdown-item.active i {
            color: #c11b17;
        }

        /* Advanced Analytics Section */
        .analytics-row {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 20px;
            margin-bottom: 30px;
        }

        .analytics-card {
            background: var(--bg-card);
            color: var(--text-primary);
            border-radius: 12px;
            padding: 20px;
            box-shadow: var(--shadow-sm);
            border: 1px solid var(--border-color);
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        }

        .analytics-card:hover {
            box-shadow: var(--shadow-md);
        }

        .analytics-card.full-width {
            grid-column: 1 / -1;
        }

        .card-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
        }

        .card-header h3 {
            margin: 0;
            font-size: 1.1rem;
            color: var(--text-primary);
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .card-header .badge {
            background: #e74c3c;
            color: #ffffff;
            padding: 4px 10px;
            border-radius: 4px;
            font-size: 0.75rem;
            font-weight: 600;
            text-transform: uppercase;
        }

        .analytics-list {
            display: flex;
            flex-direction: column;
            gap: 15px;
        }

        .analytics-item {
            display: flex;
            flex-direction: column;
            gap: 5px;
        }

        .item-info {
            display: flex;
            justify-content: space-between;
            font-size: 0.9rem;
        }

        .item-info .name {
            color: var(--text-secondary);
        }

        .item-info .count,
        .item-info .value {
            font-weight: 600;
            color: var(--text-primary);
        }

        .progress-bar {
            height: 8px;
            background: var(--border-color);
            border-radius: 4px;
            overflow: hidden;
        }

        .progress-fill {
            height: 100%;
            background: #e74c3c;
            border-radius: 4px;
        }

        .payment-grid {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 15px;
        }

        .payment-box {
            display: flex;
            align-items: center;
            gap: 12px;
            background: var(--bg-primary);
            border: 1px solid var(--border-color);
            padding: 12px;
            border-radius: 8px;
        }

        .payment-box .icon {
            font-size: 1.5rem;
            color: #e74c3c;
            width: 40px;
            text-align: center;
        }

        .pay-info {
            display: flex;
            flex-direction: column;
        }

        .pay-info .label {
            font-size: 0.75rem;
            color: var(--text-secondary);
        }

        .pay-info .amount {
            font-weight: 600;
            color: var(--text-primary);
        }

        /* --- Hierarchical Inventory Movement Styles (Inventory Health) --- */
        .parent-entry-row {
            border-top: 2px solid rgba(255, 255, 255, 0.1);
            font-weight: 600;
            transition: background 0.15s ease;
        }

        .parent-entry-row:hover {
            background: rgba(255, 255, 255, 0.03);
        }

        .parent-entry-row td {
            padding: 10px 10px !important;
            vertical-align: middle !important;
        }

        .parent-badge-tag {
            display: inline-block;
            font-size: 0.72rem;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: var(--text-muted);
            margin-right: 6px;
        }

        .child-movement-row {
            display: none;
            /* hidden by default — expand via toggle button */
            background: transparent;
            border-bottom: 1px solid rgba(255, 255, 255, 0.04);
            font-size: 0.86rem;
        }

        .child-movement-row:hover {
            background: rgba(255, 255, 255, 0.02);
        }

        .child-movement-row td {
            padding: 8px 10px !important;
            color: var(--text-secondary);
        }

        .child-indicator-label {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            color: #95a5a6;
            font-size: 0.78rem;
            font-weight: 700;
            letter-spacing: 0.02em;
            padding-left: 20px;
            white-space: nowrap;
        }

        .child-indicator-label i {
            color: #e74c3c;
            font-size: 0.75rem;
        }

        .parent-toggle-btn {
            background: none;
            border: 1px solid rgba(255, 255, 255, 0.15);
            color: var(--text-primary);
            border-radius: 6px;
            padding: 4px 10px;
            font-size: 0.75rem;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            text-align: center;
            gap: 5px;
            transition: all 0.2s;
        }

        .parent-toggle-btn:hover {
            background: rgba(255, 255, 255, 0.1);
            border-color: #e74c3c;
        }

        .parent-toggle-btn i {
            transition: transform 0.2s ease;
        }

        .parent-toggle-btn.collapsed i {
            transform: rotate(-90deg);
        }

        .print-only-row {
            display: none !important;
        }

        /* Trend Chart */
        .trend-wrapper {
            height: 200px;
            display: flex;
            align-items: flex-end;
            padding-top: 20px;
        }

        .trend-chart-list {
            display: flex;
            align-items: flex-end;
            gap: 5px;
            height: 100%;
            width: 100%;
            overflow-x: auto;
            padding-bottom: 20px;
        }

        .trend-bar-wrapper {
            flex: 1;
            min-width: 25px;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 10px;
            height: 100%;
            justify-content: flex-end;
        }

        .trend-bar {
            width: 80%;
            background: linear-gradient(to top, #c0392b, #e74c3c);
            border-radius: 4px 4px 0 0;
            transition: height 0.3s ease;
            cursor: pointer;
        }

        .trend-bar:hover {
            background: #ff5e5e;
        }

        .trend-label {
            font-size: 0.7rem;
            color: var(--text-secondary);
        }

        /* Pagination */
        .pagination {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 10px;
            margin-top: 30px;
            padding: 20px 0;
        }

        .page-link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 35px;
            height: 35px;
            padding: 0 10px;
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            color: var(--text-secondary);
            text-decoration: none;
            border-radius: 6px;
            font-size: 0.9rem;
            transition: all 0.2s;
        }

        .page-link:hover {
            background: var(--bg-primary);
            color: var(--text-primary);
            border-color: #e74c3c;
        }

        .page-link.active {
            background: #e74c3c;
            color: #fff;
            border-color: #e74c3c;
        }

        .page-info {
            color: var(--text-secondary);
            font-size: 0.9rem;
        }


        /* --- OPTIMIZED PRINT STYLES FOR LANDSCAPE REPORTS (LONG PAPER 8.5 x 13 INCHES) --- */
        @page {
            size: 330.2mm 215.9mm;
            /* Long Paper / Folio (8.5 x 13 inches) Landscape */
            margin: 6mm;
        }

        /* Health Report Table - responsive wrapper */
        .health-report-table-wrapper {
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            width: 100%;
        }

        .health-report-table {
            table-layout: auto;
            min-width: 500px;
            width: 100%;
        }

        .health-report-table th,
        .health-report-table td {
            padding: 9px 10px;
            white-space: normal;
            word-break: break-word;
        }

        /* Product name column */
        .health-report-table td:first-child,
        .health-report-table th:first-child {
            white-space: normal;
            min-width: 140px;
        }

        .health-report-table .parent-badge-tag,
        .health-report-table .badge,
        .health-report-table .btn {
            white-space: nowrap;
        }

        .health-report-table td:first-child>div {
            min-width: 0;
        }

        .health-report-table td:first-child strong {
            overflow-wrap: anywhere;
        }

        /* --- Consistent font size across ALL report tables --- */
        .report-table th,
        .report-table td {
            font-size: 0.875rem;
        }

        @media (max-width: 768px) {

            .health-report-table th,
            .health-report-table td {
                font-size: 0.78rem;
                padding: 6px 7px;
                white-space: normal !important;
                word-break: break-word !important;
            }
        }

        /* --- Inventory Health: compact screen view + scroll panes (screen only) --- */
        @media screen {
            .health-report-table-wrapper {
                max-height: 66vh;
                overflow: auto;
                -webkit-overflow-scrolling: touch;
                overscroll-behavior: contain;
            }

            .health-report-table {
                min-width: 1200px !important;
            }

            .health-report-table thead th {
                position: sticky;
                top: 0;
                z-index: 2;
                background: var(--bg-card) !important;
            }

            .parent-entry-row td {
                padding: 4px 7px !important;
                font-size: 0.7rem !important;
                line-height: 1.15 !important;
            }

            .parent-entry-row td strong {
                font-size: 0.72rem !important;
            }

            .parent-entry-row td code {
                font-size: 0.65rem !important;
            }

            .health-report-table .badge {
                font-size: 0.62rem !important;
            }

            .health-report-table-wrapper::-webkit-scrollbar {
                height: 8px;
                width: 8px;
            }

            .health-report-table-wrapper::-webkit-scrollbar-thumb {
                background: rgba(128, 128, 128, 0.45);
                border-radius: 4px;
            }

            .inv-health-subnav .btn,
            .inv-health-filters .btn {
                height: 28px !important;
                padding: 0 10px !important;
                font-size: 11px !important;
                border-radius: 14px !important;
            }
        }

        .sales-payment-summary-box {
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            margin: 14px 0 16px 0;
            align-items: center;
        }

        .sales-payment-summary-box .sales-summary-mini-card {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 8px;
            padding: 8px 14px;
            font-size: 13px;
            box-shadow: var(--shadow-sm);
        }

        .sales-payment-summary-box .sales-summary-mini-card .label {
            color: var(--text-secondary);
            font-weight: 600;
        }

        .sales-payment-summary-box .sales-summary-mini-card.cash .val {
            color: #27ae60;
            font-size: 14px;
            font-weight: 700;
        }

        .sales-payment-summary-box .sales-summary-mini-card.paymaya .val {
            color: #00b4d8;
            font-size: 14px;
            font-weight: 700;
        }

        .sales-payment-summary-box .sales-summary-mini-card.gcash .val {
            color: #0077b6;
            font-size: 14px;
            font-weight: 700;
        }

        @media print {

            :root,
            html,
            body,
            body * {
                --text-primary: #000000 !important;
                --text-secondary: #000000 !important;
                --text-muted: #000000 !important;
                --text-dark: #000000 !important;
                --text-light: #000000 !important;
                --border-color: #777777 !important;
                color: #000000 !important;
                -webkit-text-fill-color: #000000 !important;
                opacity: 1 !important;
            }

            html,
            body {
                background: #ffffff !important;
                color: #000000 !important;
                margin: 0 !important;
                padding: 0 !important;
                font-family: 'Jakarta Sans', sans-serif !important;
                font-size: 10pt !important;
            }

            body *:not(.activity-bar-fill) {
                box-shadow: none !important;
                text-shadow: none !important;
                color: #000000 !important;
                background: transparent !important;
                border-color: #cccccc !important;
            }

            /* Force all report containers visible without breaking table display */
            .card,
            .report-table-wrapper,
            .xread-report-body,
            .xread-stat-card,
            .shift-report-banner,
            .summary-box {
                display: block !important;
                visibility: visible !important;
                height: auto !important;
                width: auto !important;
                max-width: 100% !important;
                overflow: visible !important;
                color: #000000 !important;
                background: transparent !important;
            }

            .main-content {
                display: block !important;
                width: 100% !important;
                max-width: 100% !important;
                margin: 0 !important;
                padding: 0 !important;
                background: #ffffff !important;
            }

            .reports-nav-container,
            .hub-container,
            .summary-grid,
            .activity-filter-card,
            .activity-filter-form,
            .filters,
            .filter-actions,
            .report-actions,
            .pagination,
            .page-header,
            .page-info,
            .page-link,
            .no-print,
            #sidebar,
            .sidebar,
            button,
            form,
            input,
            select,
            .modal,
            .print-only-footer,
            .alert {
                display: none !important;
                visibility: hidden !important;
                height: 0 !important;
                width: 0 !important;
                margin: 0 !important;
                padding: 0 !important;
                overflow: hidden !important;
            }

            .card {
                background: transparent !important;
                border: none !important;
                box-shadow: none !important;
                padding: 0 !important;
                margin: 0 !important;
            }

            .sales-payment-summary-box {
                display: flex !important;
                visibility: visible !important;
                flex-direction: row !important;
                flex-wrap: wrap !important;
                gap: 12px !important;
                margin: 8px 0 14px 0 !important;
                page-break-inside: avoid !important;
                break-inside: avoid !important;
            }

            .sales-payment-summary-box * {
                visibility: visible !important;
            }

            .sales-payment-summary-box .sales-summary-mini-card {
                display: inline-flex !important;
                visibility: visible !important;
                align-items: center !important;
                gap: 6px !important;
                background: #f8fafc !important;
                border: 1px solid #333333 !important;
                border-radius: 4px !important;
                padding: 6px 12px !important;
                font-size: 9.5pt !important;
                color: #000000 !important;
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
            }

            .sales-payment-summary-box .sales-summary-mini-card .label {
                color: #222222 !important;
                font-weight: 600 !important;
            }

            .sales-payment-summary-box .sales-summary-mini-card .val {
                color: #000000 !important;
                font-weight: 700 !important;
            }

            .print-only-header {
                display: flex !important;
                align-items: flex-start !important;
                justify-content: flex-start !important;
                gap: 16px !important;
                margin: 0 0 10px 0 !important;
                padding: 0 0 8px 0 !important;
                border-bottom: 2px solid #111111 !important;
                width: 100% !important;
                color: #000000 !important;
            }

            .print-only-header img {
                max-width: 72px !important;
                max-height: 48px !important;
                object-fit: contain !important;
            }

            .print-only-header h1 {
                margin: 0 0 2px 0 !important;
                font-size: 1.2rem !important;
                font-weight: 800 !important;
                color: #000000 !important;
                text-transform: uppercase !important;
            }

            .print-only-header h2 {
                margin: 2px 0 4px 0 !important;
                font-size: 1rem !important;
                font-weight: 700 !important;
                color: #b0100d !important;
                border-bottom: 1px solid #d9d9d9 !important;
                padding-bottom: 3px !important;
            }

            .print-meta-grid {
                display: flex !important;
                flex-wrap: wrap !important;
                gap: 4px 16px !important;
                font-size: 0.85rem !important;
                color: #111111 !important;
            }

            .report-table,
            #reportTable {
                display: table !important;
                width: 100% !important;
                border-collapse: collapse !important;
                margin-top: 6px !important;
                margin-bottom: 10px !important;
                table-layout: auto !important;
                page-break-inside: auto !important;
            }

            .report-table thead,
            #reportTable thead {
                display: table-header-group !important;
            }

            .report-table tbody,
            #reportTable tbody {
                display: table-row-group !important;
            }

            .report-table tbody tr,
            #reportTable tbody tr {
                display: table-row !important;
                page-break-inside: avoid !important;
                break-inside: avoid !important;
            }

            .report-table thead th,
            #reportTable thead th {
                display: table-cell !important;
                background: #eef2f6 !important;
                color: #000000 !important;
                font-weight: 800 !important;
                font-size: 0.68rem !important;
                text-transform: uppercase !important;
                letter-spacing: 0.02em !important;
                border: 1px solid #222222 !important;
                padding: 4px 6px !important;
                text-align: left !important;
                white-space: nowrap !important;
            }

            .report-table td,
            #reportTable td,
            .report-table td *,
            #reportTable td *,
            .report-table th,
            #reportTable th,
            .report-table th * {
                color: #000000 !important;
                opacity: 1 !important;
                text-shadow: none !important;
            }

            .report-table td,
            #reportTable td {
                display: table-cell !important;
                color: #000000 !important;
                font-size: 0.7rem !important;
                border: 1px solid #777777 !important;
                padding: 4px 5px !important;
                vertical-align: middle !important;
                word-break: normal !important;
                word-wrap: normal !important;
            }

            .report-table .no-print,
            #reportTable .no-print,
            .report-table th.no-print,
            .report-table td.no-print {
                display: none !important;
            }

            .status-badge,
            .badge,
            .variance-badge,
            .btn {
                border: 1px solid #111111 !important;
                background: #ffffff !important;
                color: #000000 !important;
                font-weight: 700 !important;
                padding: 2px 5px !important;
                border-radius: 4px !important;
                font-size: 0.65rem !important;
                white-space: nowrap !important;
                opacity: 1 !important;
                display: inline-block !important;
            }

            .day-group-row,
            .day-group-row td,
            .day-group-row td * {
                background: #eef2f6 !important;
                color: #000000 !important;
                font-weight: 800 !important;
            }

            /* Hierarchical Inventory Movement Print Styles */
            .parent-entry-row,
            #reportTable tbody tr.parent-entry-row {
                background: #eef2f6 !important;
                border-top: 2px solid #000000 !important;
                border-bottom: 1px solid #777777 !important;
                page-break-inside: avoid !important;
                break-inside: avoid !important;
            }

            .parent-entry-row td,
            #reportTable tbody tr.parent-entry-row td {
                font-weight: 800 !important;
                color: #000000 !important;
                background: #eef2f6 !important;
                padding: 6px 6px !important;
                font-size: 0.72rem !important;
            }

            .parent-badge-tag {
                border: 1px solid #000000 !important;
                background: #ffffff !important;
                color: #000000 !important;
            }

            .print-only-tag {
                display: inline !important;
            }

            .print-only-row,
            .child-movement-row,
            #reportTable tbody tr.print-only-row,
            #reportTable tbody tr.child-movement-row {
                display: table-row !important;
                visibility: visible !important;
                background: #ffffff !important;
                page-break-inside: avoid !important;
                break-inside: avoid !important;
            }

            .child-movement-row td,
            #reportTable tbody tr.child-movement-row td {
                color: #000000 !important;
                background: #ffffff !important;
                padding: 4px 6px !important;
                font-size: 0.68rem !important;
                border-bottom: 1px dashed #aaaaaa !important;
            }

            .child-indicator-label {
                padding-left: 15px !important;
                color: #000000 !important;
                font-weight: 700 !important;
            }

            .child-indicator-label i {
                display: none !important;
            }
        }

        /* --- HEADER CATEGORY DROPDOWN & LABEL --- */
        .page-header .header-category-filter-wrap {
            display: inline-flex;
            align-items: center;
            gap: 12px;
            margin: 0;
            padding: 0;
        }

        .page-header .header-category-select-box {
            margin: 0;
            position: relative;
            background: #EEEEEE;
            border: 1.30px solid #E5E4E2;
            padding: 0;
            border-radius: 20px;
            color: black;
            font-size: 13px;
            font-weight: 800;
            white-space: nowrap;
            display: inline-flex;
            align-items: center;
            cursor: pointer;
            box-sizing: border-box;
            transition: all 0.2s ease;
        }

        [data-theme='dark'] .page-header .header-category-select-box {
            background: #262626;
            color: #ffffff;
            border: 1px solid #383838;
        }

        .page-header .header-category-select-box:hover,
        .page-header .header-category-select-box:focus-within {
            box-shadow: 0 0 0 2px rgba(193, 27, 23, 0.2);
        }

        [data-theme='dark'] .page-header .header-category-select-box:hover,
        [data-theme='dark'] .page-header .header-category-select-box:focus-within {
            box-shadow: 0 0 0 2px rgba(255, 82, 82, 0.3);
        }

        .page-header .header-category-select {
            appearance: none;
            -webkit-appearance: none;
            -moz-appearance: none;
            background: transparent !important;
            border: none !important;
            outline: none !important;
            font-size: 13px;
            font-weight: 800;
            color: black !important;
            font-family: inherit;
            cursor: pointer;
            padding: 8px 36px 8px 14px !important;
            margin: 0 !important;
            box-shadow: none !important;
            line-height: normal;
            width: 100%;
            box-sizing: border-box;
        }

        [data-theme='dark'] .page-header .header-category-select {
            color: #ffffff !important;
        }

        .page-header .header-category-select option {
            background: #ffffff;
            color: #111111;
            font-size: 13px;
            font-weight: 600;
            padding: 6px 10px;
        }

        [data-theme='dark'] .page-header .header-category-select option {
            background: #262626;
            color: #ffffff;
        }

        .page-header .header-category-dropdown-arrow {
            position: absolute;
            right: 12px;
            top: 50%;
            transform: translateY(-50%);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            color: #666666;
            fill: currentColor;
            pointer-events: none;
            flex-shrink: 0;
        }

        [data-theme='dark'] .page-header .header-category-dropdown-arrow {
            color: #aaaaaa;
        }

        .page-header .header-category-text {
            font-size: 13px;
            font-weight: 700;
            color: var(--text-secondary, #666666);
            letter-spacing: 0.2px;
            white-space: nowrap;
            user-select: none;
        }

        [data-theme='dark'] .page-header .header-category-text {
            color: #aaaaaa;
        }

        /* --- ACTIVITY FILTER TOOLBAR (CONTAINER & HOVER EFFECT REMOVED) --- */
        .activity-filter-card {
            background: transparent !important;
            border: none !important;
            border-radius: 0 !important;
            box-shadow: none !important;
            padding: 0 !important;
            margin-bottom: 22px !important;
            transform: none !important;
            transition: none !important;
            display: block !important;
        }

        .activity-filter-card:hover {
            transform: none !important;
            box-shadow: none !important;
            border-color: transparent !important;
            background: transparent !important;
        }

        .activity-filter-card .activity-filter-form,
        .activity-filter-form {
            display: flex;
            flex-wrap: wrap;
            align-items: flex-end;
            gap: 12px 14px;
            width: 100%;
            margin: 0;
            padding: 0;
        }

        .activity-filter-card .filter-field,
        .activity-filter-card>form>div:not(.filter-actions) {
            display: flex;
            flex-direction: column;
            justify-content: flex-end;
            flex: 1 1 140px;
            min-width: 125px;
            gap: 6px;
            padding: 0;
            margin: 0;
        }

        .activity-filter-card label {
            display: block;
            margin: 0 0 1px 0;
            padding: 0;
            color: var(--text-secondary);
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            line-height: 1.2;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            user-select: none;
        }

        [data-theme='dark'] .activity-filter-card label {
            color: #aaaaaa;
        }

        .activity-filter-card input[type="text"],
        .activity-filter-card input[type="date"],
        .activity-filter-card select,
        .activity-filter-card .date-picker,
        .activity-filter-card .flatpickr-input,
        .activity-filter-card .flatpickr-alt {
            width: 100%;
            height: 36px;
            padding: 0 14px;
            border-radius: 20px;
            border: 1px solid var(--border-color);
            background: var(--bg-primary);
            color: var(--text-primary);
            font-size: 11.5px;
            font-weight: 600;
            box-sizing: border-box;
            transition: border-color 0.2s ease, box-shadow 0.2s ease;
            font-family: inherit;
        }

        .activity-filter-card input::placeholder {
            color: var(--text-secondary);
            opacity: 0.65;
            font-size: 11.5px;
            font-weight: 500;
        }

        .activity-filter-card input:focus,
        .activity-filter-card select:focus,
        .activity-filter-card .flatpickr-input:focus {
            outline: none;
            border-color: var(--accent-primary, #c11b17);
            box-shadow: 0 0 0 2px rgba(193, 27, 23, 0.15);
        }

        [data-theme='dark'] .activity-filter-card input:focus,
        [data-theme='dark'] .activity-filter-card select:focus,
        [data-theme='dark'] .activity-filter-card .flatpickr-input:focus {
            border-color: #ff5252;
            box-shadow: 0 0 0 2px rgba(255, 82, 82, 0.25);
        }

        .activity-filter-card .filter-actions {
            display: inline-flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: flex-end;
            gap: 6px;
            margin-left: auto;
            padding: 0;
            align-self: flex-end;
            flex: 0 0 auto;
        }

        .activity-filter-card .filter-actions .btn,
        .activity-filter-card .filter-actions .print-btn,
        .activity-filter-card .filter-actions .excel-btn,
        .activity-filter-card .filter-actions .report-action-btn {
            box-sizing: border-box;
            height: 38px;
            min-height: 38px;
            max-height: 38px;
            padding: 0 18px;
            font-size: 11.5px;
            font-weight: 700;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            border-radius: 24px;
            cursor: pointer;
            text-decoration: none;
            border: none;
            margin: 0;
            white-space: nowrap;
            transition: all 0.2s ease;
        }

        .activity-filter-card .filter-actions .btn-primary {
            background: var(--accent-primary, #c11b17);
            color: #ffffff;
        }

        .activity-filter-card .filter-actions .btn-primary:hover {
            background: #a31512;
            transform: translateY(-1px);
            box-shadow: 0 3px 10px rgba(193, 27, 23, 0.25);
        }

        .activity-filter-card .filter-actions .btn-secondary,
        .activity-filter-card .filter-actions .report-action-btn {
            background: var(--bg-card, #ffffff);
            color: var(--text-primary);
            border: 1px solid var(--border-color);
        }

        [data-theme='dark'] .activity-filter-card .filter-actions .btn-secondary,
        [data-theme='dark'] .activity-filter-card .filter-actions .report-action-btn {
            background: var(--bg-card);
            color: var(--text-primary);
            border: 1px solid var(--border-color);
        }

        .activity-filter-card .filter-actions .btn-secondary:hover,
        .activity-filter-card .filter-actions .report-action-btn:hover {
            background: var(--bg-primary);
            border-color: var(--text-secondary);
            transform: translateY(-1px);
        }

        .activity-filter-card .filter-actions .print-btn {
            background: var(--bg-card, #ffffff);
            color: var(--text-primary);
            border: 1px solid var(--border-color);
        }

        [data-theme='dark'] .activity-filter-card .filter-actions .print-btn {
            background: var(--bg-card);
            color: var(--text-primary);
            border: 1px solid var(--border-color);
        }

        .activity-filter-card .filter-actions .print-btn:hover {
            background: var(--bg-primary);
            border-color: var(--text-secondary);
            transform: translateY(-1px);
        }

        .activity-filter-card .filter-actions .excel-btn {
            background: #107c41 !important;
            color: #ffffff !important;
            border: none !important;
        }

        .activity-filter-card .filter-actions .excel-btn:hover {
            background: #0b5c30 !important;
            transform: translateY(-1px) !important;
            box-shadow: 0 3px 10px rgba(16, 124, 65, 0.25) !important;
        }

        @media (max-width: 900px) {
            .activity-filter-card .filter-actions {
                width: 100%;
                justify-content: flex-end;
                margin-left: 0;
                margin-top: 4px;
            }
        }

        @media (max-width: 600px) {
            .activity-filter-card>form>div:not(.filter-actions),
            .activity-filter-card .filter-field {
                flex: 1 1 100%;
                min-width: 100%;
            }
            .activity-filter-card .filter-actions {
                width: 100%;
                justify-content: stretch;
            }
            .activity-filter-card .filter-actions button,
            .activity-filter-card .filter-actions a {
                flex: 1 1 auto;
            }
        }

        @keyframes fadeIn {
            from {
                opacity: 0;
                transform: translateY(10px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        /* --- Activity Log Bar Chart (Clustered Multi-Series Layout) --- */
        .activity-bar-chart {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 14px;
            padding: 20px 24px 22px;
            margin-bottom: 18px;
            box-shadow: 0 4px 14px rgba(0, 0, 0, 0.15);
        }

        .activity-charts-row {
            display: flex;
            gap: 18px;
            margin-bottom: 18px;
        }

        .activity-charts-row .activity-bar-chart {
            flex: 1;
            min-width: 0;
            margin-bottom: 0;
        }

        @media (max-width: 900px) {
            .activity-charts-row {
                flex-direction: column;
            }
        }

        .activity-bar-chart-header {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            margin-bottom: 12px;
        }

        .activity-bar-chart-header h3 {
            margin: 0 0 3px 0;
            font-size: 0.98rem;
            font-weight: 800;
            color: var(--text-primary);
            letter-spacing: -0.01em;
        }

        .activity-bar-chart-header span {
            font-size: 0.77rem;
            color: var(--text-secondary);
        }

        .activity-bar-chart-total {
            text-align: right;
        }

        .activity-bar-chart-total .total-num {
            display: block;
            font-size: 1.45rem;
            font-weight: 800;
            color: var(--text-primary);
            line-height: 1;
        }

        .activity-bar-chart-total .total-lbl {
            font-size: 0.72rem;
            color: var(--text-secondary);
            text-transform: uppercase;
            letter-spacing: 0.06em;
        }

        /* Top Color Legend */
        .activity-bar-legend {
            display: flex;
            align-items: center;
            gap: 16px;
            margin-bottom: 18px;
            padding-bottom: 10px;
            border-bottom: 1px dashed rgba(255, 255, 255, 0.08);
            flex-wrap: wrap;
        }

        .activity-bar-legend .legend-item {
            display: flex;
            align-items: center;
            gap: 7px;
            font-size: 0.76rem;
            font-weight: 600;
            color: var(--text-secondary);
        }

        .activity-bar-legend .legend-dot {
            width: 10px;
            height: 10px;
            border-radius: 3px;
            display: inline-block;
            box-shadow: 0 0 4px rgba(0, 0, 0, 0.3);
        }

        .activity-bar-legend .legend-count {
            color: var(--text-primary);
            font-weight: 700;
            font-size: 0.75rem;
        }

        /* Plot Container */
        .activity-bar-chart-plot {
            display: flex;
            align-items: flex-end;
            gap: 4px;
            height: 150px;
            padding-top: 14px;
            padding-bottom: 54px;
            position: relative;
            border-bottom: 2px solid rgba(255, 255, 255, 0.12);
        }

        /* Horizontal gridlines background */
        .activity-bar-chart-plot::before {
            content: '';
            position: absolute;
            inset: 14px 0 54px 0;
            background-image: repeating-linear-gradient(to bottom,
                    rgba(255, 255, 255, 0.05),
                    rgba(255, 255, 255, 0.05) 1px,
                    transparent 1px,
                    transparent 25%);
            pointer-events: none;
        }

        /* Mode-specific Plot Alignments & Contiguous Spacing */
        .activity-bar-chart-year .activity-bar-chart-plot {
            justify-content: center;
            gap: 40px;
        }

        .activity-bar-chart-month .activity-bar-chart-plot {
            justify-content: center;
            gap: 6px;
        }

        .activity-bar-chart-week .activity-bar-chart-plot {
            justify-content: center;
            gap: 14px;
            overflow: hidden;
            height: 210px;
            padding-bottom: 64px;
        }

        /* Keep the gridlines aligned with the shortened bar area above the
           two-line axis label. */
        .activity-bar-chart-week .activity-bar-chart-plot::before {
            inset: 14px 0 64px 0;
        }

        .activity-bar-chart-day .activity-bar-chart-plot {
            justify-content: flex-start;
            gap: 2px;
            overflow-x: auto;
            overflow-y: hidden;
            scrollbar-width: thin;
        }

        /* Group container for multi-series period slots */
        .activity-bar-group {
            flex: 0 0 auto;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: flex-end;
            height: 100%;
            position: relative;
            min-width: 0;
        }

        .activity-bar-chart-month .activity-bar-group {
            flex: 1 1 0;
            min-width: 0;
            max-width: 72px;
        }

        .activity-bar-chart-year .activity-bar-group {
            flex: 0 0 160px;
            max-width: 160px;
        }

        /* Weeks stretch to fill the plot so the axis uses the full width and the
           "Week N" labels get room instead of colliding. */
        .activity-bar-chart-week .activity-bar-group {
            flex: 1 1 0;
            min-width: 0;
            max-width: 130px;
        }

        .activity-bar-chart-day .activity-bar-group {
            flex: 0 0 38px;
            max-width: 38px;
        }

        .activity-bar-cluster {
            display: flex;
            align-items: flex-end;
            gap: 2px;
            height: 100%;
            width: 100%;
            justify-content: center;
        }

        .activity-bar-chart-month .activity-bar-cluster {
            gap: 3px;
        }

        .activity-bar-chart-year .activity-bar-cluster {
            gap: 6px;
        }

        .activity-bar-chart-week .activity-bar-cluster {
            gap: 5px;
        }

        /* Flexible Bar Item */
        .activity-bar-item {
            flex: 1;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: flex-end;
            height: 100%;
            position: relative;
            cursor: default;
            min-width: 0;
            width: 100%;
        }

        .activity-bar-chart-day .activity-bar-item {
            max-width: 22px;
        }

        .activity-bar-chart-day .activity-bar-cluster .activity-bar-item {
            max-width: 7px;
        }

        .activity-bar-chart-week .activity-bar-item {
            max-width: 58px;
        }

        .activity-bar-chart-week .activity-bar-cluster .activity-bar-item {
            max-width: 26px;
        }

        .activity-bar-chart-month .activity-bar-item {
            max-width: 72px;
        }

        .activity-bar-chart-month .activity-bar-cluster .activity-bar-item {
            max-width: 16px;
        }

        .activity-bar-chart-year .activity-bar-item {
            max-width: 160px;
        }

        .activity-bar-chart-year .activity-bar-cluster .activity-bar-item {
            max-width: 48px;
        }

        .activity-bar-track {
            width: 100%;
            flex: 1;
            display: flex;
            align-items: flex-end;
            border-radius: 3px 3px 0 0;
            overflow: visible;
            position: relative;
        }

        .activity-bar-fill {
            width: 100%;
            border-radius: 3px 3px 0 0;
            min-height: 3px;
            transition: height 0.45s cubic-bezier(.4, 0, .2, 1), opacity 0.2s;
            position: relative;
        }

        .activity-bar-fill::after {
            content: '';
            position: absolute;
            inset: 0;
            background: linear-gradient(to bottom, rgba(255, 255, 255, 0.25) 0%, transparent 65%);
            border-radius: inherit;
            pointer-events: none;
        }

        .activity-bar-item:hover .activity-bar-fill {
            opacity: 0.88;
            filter: brightness(1.18);
        }

        .activity-bar-value {
            position: absolute;
            left: 50%;
            transform: translateX(-50%);
            font-size: 0.62rem;
            font-weight: 700;
            color: var(--text-secondary);
            line-height: 1;
            transition: color 0.15s;
            white-space: nowrap;
            pointer-events: none;
        }

        .activity-bar-chart-day .activity-bar-value {
            font-size: 0.58rem;
        }

        .activity-bar-item:hover .activity-bar-value {
            color: var(--text-primary);
        }

        /* Zero values: dim appearance */
        .activity-bar-item[data-zero="1"] .activity-bar-fill {
            opacity: 0.25;
            background: var(--border-color) !important;
        }

        .activity-bar-item[data-zero="1"] .activity-bar-value {
            opacity: 0.4;
            color: var(--border-color);
        }

        .activity-bar-label {
            position: absolute;
            bottom: -30px;
            left: 50%;
            transform: translateX(-50%);
            font-size: 0.66rem;
            font-weight: 600;
            color: var(--text-secondary);
            white-space: nowrap;
            text-align: center;
            line-height: 1;
            min-width: 44px;
        }

        .activity-bar-chart-day .activity-bar-label {
            font-size: 0.62rem;
        }

        .activity-bar-chart-week .activity-bar-label {
            font-size: 0.72rem;
            min-width: 0;
        }

        /* Date range under each week so the axis is readable without hovering. */
        .activity-bar-sublabel {
            display: block;
            margin-top: 4px;
            font-size: 0.58rem;
            font-weight: 500;
            letter-spacing: 0.01em;
            color: var(--text-secondary);
            opacity: 0.75;
        }

        .activity-bar-chart-week .activity-bar-value {
            font-size: 0.7rem;
        }

        .activity-bar-chart-year .activity-bar-label {
            min-width: 56px;
        }

        .activity-bar-chart-month .activity-bar-label {
            font-size: 0.6rem;
            min-width: 28px;
        }

        /* Tooltip on hover */
        .activity-bar-item::after {
            content: attr(title);
            display: none;
            position: absolute;
            bottom: calc(100% + 6px);
            left: 50%;
            transform: translateX(-50%);
            background: rgba(15, 18, 25, 0.94);
            color: #fff;
            font-size: 0.72rem;
            font-weight: 600;
            padding: 4px 10px;
            border-radius: 6px;
            white-space: nowrap;
            z-index: 50;
            pointer-events: none;
            box-shadow: 0 4px 14px rgba(0, 0, 0, 0.4);
            border: 1px solid var(--border-color);
        }

        .activity-bar-item:hover::after {
            display: block;
        }

        /* Tooltip on hover */
        .activity-bar-item::after {
            content: attr(title);
            display: none;
            position: absolute;
            bottom: calc(100% + 6px);
            left: 50%;
            transform: translateX(-50%);
            background: rgba(15, 18, 25, 0.92);
            color: #fff;
            font-size: 0.72rem;
            font-weight: 600;
            padding: 4px 10px;
            border-radius: 6px;
            white-space: nowrap;
            z-index: 50;
            pointer-events: none;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.35);
        }

        .activity-bar-item:hover::after {
            display: block;
        }

        @media print {
            .activity-bar-chart {
                display: block !important;
                visibility: visible !important;
                page-break-inside: avoid;
                break-inside: avoid;
                margin: 0 0 14px !important;
                padding: 12px 14px 16px !important;
                border: 1px solid #777 !important;
                box-shadow: none !important;
                background: #fff !important;
            }

            .activity-bar-chart * {
                visibility: visible !important;
            }

            .activity-bar-chart-plot {
                display: flex !important;
                align-items: flex-end !important;
                overflow: visible !important;
                height: 150px !important;
                padding: 14px 0 54px !important;
                border-bottom: 2px solid #555 !important;
            }

            .activity-bar-chart-plot::before {
                background: none !important;
            }

            .activity-bar-group,
            .activity-bar-item {
                height: 100% !important;
                flex: 1 1 0 !important;
                min-width: 0 !important;
                max-width: none !important;
                position: relative !important;
            }

            .activity-bar-cluster {
                height: 100% !important;
            }

            .activity-bar-track {
                height: 100% !important;
                flex: 1 !important;
                overflow: visible !important;
                border-radius: 3px 3px 0 0 !important;
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
                color-adjust: exact !important;
            }

            .activity-bar-fill {
                display: block !important;
                opacity: 1 !important;
                min-height: 3px !important;
                border-radius: 3px 3px 0 0 !important;
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
                color-adjust: exact !important;
            }

            .activity-bar-fill::after {
                background: none !important;
            }

            .activity-bar-value {
                position: absolute !important;
                left: 50% !important;
                transform: translateX(-50%);
                font-size: 8pt !important;
                font-weight: 700 !important;
                color: #000 !important;
                -webkit-text-fill-color: #000 !important;
                margin-bottom: 0 !important;
                line-height: 1 !important;
                white-space: nowrap !important;
                z-index: 2 !important;
            }

            .activity-bar-chart-year .activity-bar-group {
                flex: 0 1 150px !important;
            }

            .activity-bar-chart-week .activity-bar-group {
                flex: 0 1 26px !important;
            }

            /* Paper is far narrower than the screen layout, so the per-week date
               range would collide with the neighbouring label. Drop it. */
            .activity-bar-sublabel {
                display: none !important;
            }

            .activity-bar-item[data-zero="1"] .activity-bar-fill {
                background: #f0f0f0 !important;
                opacity: 0.25 !important;
            }

            .activity-bar-item[data-zero="1"] .activity-bar-value {
                color: #999 !important;
                -webkit-text-fill-color: #999 !important;
                opacity: 0.6 !important;
            }

            .activity-bar-chart-plot .activity-bar-label {
                bottom: -30px !important;
                min-width: 0 !important;
                font-size: 7pt !important;
                color: #000 !important;
                white-space: nowrap !important;
                visibility: visible !important;
            }

            .activity-bar-legend {
                display: flex !important;
                align-items: center !important;
                gap: 16px !important;
                margin-bottom: 12px !important;
                padding-bottom: 8px !important;
                border-bottom: 1px dashed #ccc !important;
                flex-wrap: wrap !important;
                visibility: visible !important;
            }

            .activity-bar-legend .legend-item {
                display: inline-flex !important;
                align-items: center !important;
                gap: 6px !important;
                font-size: 8.5pt !important;
                font-weight: 600 !important;
                color: #222 !important;
                visibility: visible !important;
            }

            .activity-bar-legend .legend-dot {
                width: 10px !important;
                height: 10px !important;
                border-radius: 3px !important;
                display: inline-block !important;
                box-shadow: none !important;
                border: 1px solid rgba(0, 0, 0, 0.15) !important;
                -webkit-print-color-adjust: exact !important;
                print-color-adjust: exact !important;
                color-adjust: exact !important;
                visibility: visible !important;
            }

            .activity-bar-legend .legend-count {
                color: #000 !important;
                font-weight: 700 !important;
                font-size: 8.5pt !important;
                visibility: visible !important;
            }

            .activity-bar-chart-header,
            .activity-bar-chart-header h3,
            .activity-bar-chart-header span,
            .activity-bar-chart-total .total-num,
            .activity-bar-chart-total .total-lbl,
            .activity-bar-value,
            .activity-bar-label {
                color: #000 !important;
                visibility: visible !important;
            }
        }

        /* Responsive Adjustments */
        @media (max-width: 768px) {
            .reports-nav-list {
                flex-direction: column;
                width: 100%;
            }

            .nav-item-dropdown {
                width: 100%;
            }

            .dropdown-menu {
                position: static;
                width: 100%;
                box-shadow: none;
                border: 1px solid var(--border-color);
                margin-left: 0;
                padding-left: 0;
                border-radius: 6px;
            }

            .nav-category-toggle {
                justify-content: space-between;
                width: 100%;
            }

            .report-hub-grid {
                grid-template-columns: 1fr;
            }
        }

        /* --- Reports-page modal theming --- */
        .rpt-modal-content {
            background: #EEEEEE !important;
            border: 1px solid #d1d5db !important;
            color: #111827 !important;
            margin: 5% auto;
            padding: 20px;
            border-radius: 14px;
            box-shadow: 0 5px 30px rgba(0, 0, 0, 0.35);
        }

        .rpt-modal-content.w-70 {
            width: 70%;
        }

        .rpt-modal-content.w-60 {
            width: 60%;
        }

        .rpt-modal-content.w-50 {
            width: 50%;
        }

        .rpt-modal-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 20px;
            border-bottom: 1px solid #d1d5db;
            padding-bottom: 10px;
        }

        .rpt-modal-header h2 {
            margin: 0;
            color: #111827;
        }

        .rpt-modal-close {
            color: #4b5563;
            font-size: 28px;
            font-weight: bold;
            cursor: pointer;
            line-height: 1;
            transition: color 0.2s;
        }

        .rpt-modal-close:hover {
            color: var(--text-primary);
        }

        .rpt-modal-footer {
            margin-top: 20px;
            text-align: right;
        }

        .rpt-modal-body {
            max-height: 500px;
            overflow-y: auto;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
        }

        .rpt-modal-body .report-table {
            min-width: 860px;
        }

        .rpt-modal-body .report-table td:last-child {
            white-space: normal !important;
            overflow-wrap: break-word;
            word-break: break-word;
            min-width: 160px;
            max-width: 320px;
        }

        /* --- Modal compaction: audit details + inventory movement --- */
        .rpt-modal-body {
            max-height: 48vh;
        }

        #auditEventModal .rpt-modal-body {
            padding: 14px !important;
        }

        #auditEventModal .rpt-modal-body .report-table {
            min-width: 900px;
        }

        #auditEventModal .rpt-modal-body .report-table th,
        #auditEventModal .rpt-modal-body .report-table td {
            padding: 6px 8px !important;
            font-size: 0.76rem !important;
        }

        #auditEventModal .rpt-modal-body .report-table th {
            font-size: 0.68rem !important;
            text-transform: uppercase;
            letter-spacing: 0.03em;
        }

        #inventoryMovementModal .rpt-modal-content {
            max-height: 68vh !important;
            display: flex;
            flex-direction: column;
        }

        #inventoryMovementModal .rpt-modal-header {
            flex: 0 0 auto;
            margin-bottom: 0;
        }

        #invMoveModalBody {
            flex: 1 1 auto;
            min-height: 0;
            max-height: 52vh !important;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            gap: 12px;
            padding: 14px !important;
        }

        #invMoveModalBody > div:first-child {
            margin-bottom: 0 !important;
        }

        .invMove-scroll-area {
            flex: 1 1 auto;
            min-height: 0;
            overflow-y: auto;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            padding-right: 4px;
        }

        #invMoveModalBody .report-table thead th,
        #auditEventModal .rpt-modal-body .report-table thead th {
            position: sticky;
            top: 0;
            z-index: 2;
            background: var(--bg-primary) !important;
        }

        #invMoveModalBody .report-table {
            min-width: 900px;
        }

        #invMoveModalBody .report-table th,
        #invMoveModalBody .report-table td {
            font-size: 0.76rem !important;
        }

        #invMoveModalBody .report-table tbody td {
            white-space: nowrap;
        }

        #invMoveModalBody .report-table td:last-child {
            white-space: normal !important;
            overflow-wrap: break-word;
            word-break: break-word;
            min-width: 180px;
            max-width: 300px;
        }

        /* --- Modal compaction: daily inventory audit + customer hub modals --- */
        /* No horizontal scrollbar: drop the min-width floor and let cells wrap. */
        #dailyAuditModal .rpt-modal-content,
        #customerHistoryModal .rpt-modal-content,
        #customerReviewsModal .rpt-modal-content {
            overflow: hidden;
        }

        #dailyAuditModal .rpt-modal-body,
        #customerHistoryModal .rpt-modal-body,
        #customerReviewsModal .rpt-modal-body {
            overflow-x: hidden;
        }

        #dailyAuditModal .rpt-modal-body .report-table,
        #customerHistoryModal .rpt-modal-body .report-table,
        #customerReviewsModal .rpt-modal-body .report-table {
            min-width: 0;
            width: 100%;
        }

        #dailyAuditModal .rpt-modal-body .report-table {
            table-layout: fixed;
        }

        /* Customers Hub: let the browser allocate column width from the content so
           nothing spills into the neighbouring column. */
        #customerHistoryModal .rpt-modal-body .report-table,
        #customerReviewsModal .rpt-modal-body .report-table {
            table-layout: auto;
        }

        #dailyAuditModal .rpt-modal-body .report-table th,
        #dailyAuditModal .rpt-modal-body .report-table td,
        #customerHistoryModal .rpt-modal-body .report-table th,
        #customerHistoryModal .rpt-modal-body .report-table td,
        #customerReviewsModal .rpt-modal-body .report-table th,
        #customerReviewsModal .rpt-modal-body .report-table td {
            white-space: normal;
            overflow-wrap: break-word;
            word-break: break-word;
        }

        /* Daily Inventory Audit, Customer Order History and Customer Reviews all
           share one box size so the three modals are visually identical. */
        #dailyAuditModal .rpt-modal-content,
        #customerHistoryModal .rpt-modal-content,
        #customerReviewsModal .rpt-modal-content {
            max-width: 1000px;
            width: 90%;
            margin: 4% auto;
            padding: 16px;
        }

        #dailyAuditModal .rpt-modal-header,
        #customerHistoryModal .rpt-modal-header,
        #customerReviewsModal .rpt-modal-header {
            margin-bottom: 12px;
            padding-bottom: 8px;
        }

        #dailyAuditModal .rpt-modal-header h2,
        #customerHistoryModal .rpt-modal-header h2,
        #customerReviewsModal .rpt-modal-header h2 {
            font-size: 1.05rem;
        }

        #dailyAuditModal .rpt-modal-body,
        #customerHistoryModal .rpt-modal-body,
        #customerReviewsModal .rpt-modal-body {
            max-height: 42vh;
            padding: 12px !important;
        }

        #dailyAuditModal .rpt-modal-footer {
            margin-top: 12px;
        }

        #dailyAuditModal .rpt-modal-body .report-table th,
        #dailyAuditModal .rpt-modal-body .report-table td {
            padding: 5px 6px !important;
            font-size: 0.74rem !important;
        }

        #dailyAuditModal .rpt-modal-body .report-table thead th {
            font-size: 0.66rem !important;
        }

        /* Daily Audit modal: keep the 10-column table usable — allow
           horizontal scrolling with a min-width floor instead of crushing
           and clipping columns (both themes). */
        #dailyAuditModal .rpt-modal-body {
            overflow-x: auto !important;
        }

        #dailyAuditModal .rpt-modal-body .report-table {
            min-width: 900px !important;
        }

        /* Daily Audit summary "Not recorded" badges: beat the global
           .status-pending white-text rule so the text stays readable. */
        #dailyAuditSummaryInfo .status-badge.status-pending {
            background: var(--bg-surface-strong, rgba(0, 0, 0, 0.08)) !important;
            color: var(--text-secondary) !important;
            border: 1px solid var(--border-color) !important;
        }

        /* Match the modal content to the system theme */
        #dailyAuditModal .rpt-modal-content,
        #customerHistoryModal .rpt-modal-content,
        #customerReviewsModal .rpt-modal-content {
            background: #EEEEEE !important;
            color: #111827 !important;
        }

        #dailyAuditModal .rpt-modal-content *,
        #customerHistoryModal .rpt-modal-content *,
        #customerReviewsModal .rpt-modal-content * {
            color: #111827;
        }

        #dailyAuditModal .rpt-modal-content .report-table thead th,
        #customerHistoryModal .rpt-modal-content .report-table thead th,
        #customerReviewsModal .rpt-modal-content .report-table thead th {
            background: #e2e4e8 !important;
            color: #111827 !important;
            border-color: #cbd5e1 !important;
        }

        #dailyAuditModal .rpt-modal-content .report-table td,
        #customerHistoryModal .rpt-modal-content .report-table td,
        #customerReviewsModal .rpt-modal-content .report-table td {
            background: #ffffff !important;
            color: #1f2937 !important;
            border-color: #e2e8f0 !important;
        }

        [data-theme='dark'] #dailyAuditModal .rpt-modal-content {
            background: #111111 !important;
            color: #e5e7eb !important;
            border-color: #333333 !important;
        }

        [data-theme='dark'] #dailyAuditModal .rpt-modal-header,
        [data-theme='dark'] #dailyAuditModal .rpt-modal-body,
        [data-theme='dark'] #dailyAuditModal .rpt-modal-footer {
            background: #111111 !important;
            border-color: #333333 !important;
        }

        [data-theme='dark'] #dailyAuditModal .rpt-modal-content * {
            color: #e5e7eb !important;
        }

        [data-theme='dark'] #dailyAuditModal .rpt-modal-content .report-table thead th {
            background: #292929 !important;
            color: #f3f4f6 !important;
            border-color: #404040 !important;
        }

        [data-theme='dark'] #dailyAuditModal .rpt-modal-content .report-table td {
            background: #1b1b1b !important;
            color: #e5e7eb !important;
            border-color: #333333 !important;
        }

        [data-theme='dark'] #dailyAuditModal .rpt-modal-content .status-badge.status-staff {
            background: rgba(99, 102, 241, 0.2) !important;
            color: #c7d2fe !important;
            border-color: rgba(99, 102, 241, 0.35) !important;
        }

        [data-theme='dark'] #dailyAuditModal .rpt-modal-content .status-badge.status-pending {
            background: #262626 !important;
            color: #d1d5db !important;
            border-color: #525252 !important;
        }

        /* Customer Order History follows the active theme independently. */
        [data-theme='dark'] #customerHistoryModal .rpt-modal-content {
            background: #111111 !important;
            color: #ffffff !important;
            border-color: #333333 !important;
        }

        [data-theme='dark'] #customerHistoryModal .rpt-modal-header,
        [data-theme='dark'] #customerHistoryModal .rpt-modal-body {
            background: #111111 !important;
            border-color: #333333 !important;
        }

        [data-theme='dark'] #customerHistoryModal .rpt-modal-content * {
            color: #ffffff !important;
        }

        [data-theme='dark'] #customerHistoryModal .rpt-modal-content .report-table thead th {
            background: #292929 !important;
            color: #ffffff !important;
            border-color: #404040 !important;
        }

        [data-theme='dark'] #customerHistoryModal .rpt-modal-content .report-table td {
            background: #1b1b1b !important;
            color: #ffffff !important;
            border-color: #333333 !important;
        }

        #customerHistoryModal .rpt-modal-content .status-badge {
            color: #000000 !important;
        }

        [data-theme='dark'] #customerHistoryModal .rpt-modal-content .status-badge {
            color: #ffffff !important;
        }

        /* Customers Hub table cells — same compact density as the audit table.
           No !important needed here: these cells carry no inline styles. */
        #customerHistoryModal .rpt-modal-body .report-table th,
        #customerHistoryModal .rpt-modal-body .report-table td,
        #customerReviewsModal .rpt-modal-body .report-table th,
        #customerReviewsModal .rpt-modal-body .report-table td {
            padding: 5px 6px;
            font-size: 0.74rem;
        }

        /* Order History: Date | TXN # | Order Type | Payment | Status | Total */
        #customerHistoryModal .rpt-modal-body .report-table th:nth-child(1),
        #customerHistoryModal .rpt-modal-body .report-table td:nth-child(1) {
            width: 18%;
        }

        #customerHistoryModal .rpt-modal-body .report-table th:nth-child(2),
        #customerHistoryModal .rpt-modal-body .report-table td:nth-child(2) {
            width: 22%;
        }

        #customerHistoryModal .rpt-modal-body .report-table th:nth-child(3),
        #customerHistoryModal .rpt-modal-body .report-table td:nth-child(3),
        #customerHistoryModal .rpt-modal-body .report-table th:nth-child(4),
        #customerHistoryModal .rpt-modal-body .report-table td:nth-child(4) {
            width: 15%;
        }

        #customerHistoryModal .rpt-modal-body .report-table th:nth-child(5),
        #customerHistoryModal .rpt-modal-body .report-table td:nth-child(5) {
            width: 14%;
        }

        #customerHistoryModal .rpt-modal-body .report-table th:nth-child(6),
        #customerHistoryModal .rpt-modal-body .report-table td:nth-child(6) {
            width: 16%;
        }

        /* Customer Reviews: Date | Product | Rating | Comment */
        #customerReviewsModal .rpt-modal-body .report-table th:nth-child(1),
        #customerReviewsModal .rpt-modal-body .report-table td:nth-child(1) {
            width: 16%;
        }

        #customerReviewsModal .rpt-modal-body .report-table th:nth-child(2),
        #customerReviewsModal .rpt-modal-body .report-table td:nth-child(2) {
            width: 30%;
        }

        #customerReviewsModal .rpt-modal-body .report-table th:nth-child(3),
        #customerReviewsModal .rpt-modal-body .report-table td:nth-child(3) {
            width: 14%;
        }

        #customerReviewsModal .rpt-modal-body .report-table th:nth-child(4),
        #customerReviewsModal .rpt-modal-body .report-table td:nth-child(4) {
            width: 40%;
        }

        /* Neutralise the shared .rpt-modal-body td:last-child width clamp so the
           per-column widths above are what actually apply. */
        #customerHistoryModal .rpt-modal-body .report-table td:last-child,
        #customerReviewsModal .rpt-modal-body .report-table td:last-child {
            min-width: 0;
            max-width: none;
        }

        /* report-table inside modals */
        .report-table {
            width: 100%;
            border-collapse: collapse;
        }

        .report-table th,
        .report-table td {
            padding: 8px 12px;
            border-bottom: 1px solid var(--border-color);
            color: var(--text-primary);
            font-size: 0.9rem;
        }

        .report-table thead th {
            background: var(--bg-primary);
            font-weight: 600;
        }

        .filters {
            background: linear-gradient(180deg, rgba(255, 255, 255, 0.02), rgba(255, 255, 255, 0.01));
            border: 1px solid var(--border-color);
            border-radius: 12px;
            padding: 10px 16px;
            box-shadow: 0 8px 20px rgba(0, 0, 0, 0.18);
            margin-bottom: 16px;
        }

        .filter-group {
            min-width: 140px;
        }

        .filter-group label {
            color: var(--text-secondary);
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            margin-bottom: 4px;
            font-weight: 700;
        }

        .filter-group input[type="date"],
        .filter-group select {
            background: rgba(17, 20, 28, 0.96);
            border: 1px solid var(--border-color);
            border-radius: 6px;
            height: 32px;
            padding: 0 8px;
            color: var(--text-primary);
            font-size: 12px;
            transition: all 0.2s ease;
            appearance: none;
            -webkit-appearance: none;
            -moz-appearance: none;
            background-image: linear-gradient(45deg, transparent 50%, #d5d9df 50%), linear-gradient(135deg, #d5d9df 50%, transparent 50%);
            background-position: calc(100% - 14px) calc(50% - 2px), calc(100% - 8px) calc(50% - 2px);
            background-size: 6px 6px, 6px 6px;
            background-repeat: no-repeat;
        }

        .filter-group select option {
            background: #11141c;
            color: var(--text-primary);
            padding: 10px 12px;
        }

        .filter-group input[type="date"]:focus,
        .filter-group select:focus {
            border-color: #d63c2f;
            box-shadow: 0 0 0 3px rgba(214, 60, 47, 0.12);
            outline: none;
        }

        .summary-grid {
            gap: 16px;
            margin-bottom: 20px;
        }

        .summary-box {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 10px;
            padding: 12px 14px;
            min-height: 70px;
            display: flex;
            flex-direction: column;
            justify-content: center;
            box-shadow: var(--shadow-sm);
            transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        }

        .summary-box:hover {
            transform: translateY(-2px);
            border-color: var(--accent-primary);
            box-shadow: var(--shadow-md);
        }

        .summary-box h4 {
            margin: 0 0 4px 0;
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: var(--text-secondary);
            font-weight: 700;
        }

        .summary-box .value {
            font-size: clamp(1.15rem, 2vw, 1.35rem);
            font-weight: 800;
            color: var(--text-primary);
            letter-spacing: -0.03em;
        }

        .report-table {
            border: 1px solid var(--border-color);
            border-radius: 8px;
            overflow: hidden;
            background: rgba(255, 255, 255, 0.01);
        }

        .report-table thead th {
            background: linear-gradient(180deg, rgba(255, 255, 255, 0.04), rgba(255, 255, 255, 0.02));
            color: var(--text-primary);
            font-size: 9.5px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            border-bottom: 1px solid var(--border-color);
            padding: 4px 6px;
            white-space: nowrap;
        }

        .report-table tbody td {
            padding: 2.5px 6px;
            border-bottom: 1px solid var(--border-color);
            vertical-align: middle;
            font-size: 10.5px;
            white-space: nowrap;
            line-height: 1.15;
        }

        .report-table tbody tr:hover {
            background: transparent;
        }

        .status-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 3px 10px;
            font-size: 0.68rem;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            border-radius: 20px;
            background: transparent;
        }

        .status-admin {
            background: #fee2e2 !important;
            color: #b91c1c !important;
            border: 1px solid #fca5a5 !important;
        }

        .status-staff {
            background: #e0e7ff !important;
            color: #3730a3 !important;
            border: 1px solid #c7d2fe !important;
        }

        .status-cashier {
            background: #fef3c7 !important;
            color: #92400e !important;
            border: 1px solid #fde68a !important;
        }

        [data-theme='dark'] .status-admin {
            background: rgba(193, 27, 23, 0.25) !important;
            color: #fca5a5 !important;
            border: 1px solid rgba(193, 27, 23, 0.45) !important;
        }

        [data-theme='dark'] .status-staff {
            background: rgba(99, 102, 241, 0.2) !important;
            color: #c7d2fe !important;
            border: 1px solid rgba(99, 102, 241, 0.35) !important;
        }

        [data-theme='dark'] .status-cashier {
            background: rgba(245, 158, 11, 0.2) !important;
            color: #fde68a !important;
            border: 1px solid rgba(245, 158, 11, 0.35) !important;
        }

        .status-completed,
        .status-complete {
            background: transparent;
            color: #16a34a;
        }

        .status-cancelled,
        .status-canceled,
        .status-void-transaction {
            background: transparent;
            color: #dc2626;
        }

        .status-pending,
        .status-payment-verification,
        .status-preparing-order {
            background: transparent;
            color: #d97706;
        }

        .status-delivered,
        .status-delivery-confirmation-pending,
        .status-voided {
            background: transparent;
            color: #0284c7;
        }

        .badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background: rgba(255, 255, 255, 0.06);
            border: 1px solid var(--border-color);
            border-radius: 999px;
            font-size: 0.7rem;
            font-weight: 700;
            padding: 4px 8px;
            letter-spacing: 0.03em;
        }

        /* --- Action Buttons with #EEEEEE Background & High Visibility Icons --- */
        .btn-info,
        .inventory-health-view-btn,
        .view-receipt-btn,
        .view-order-history-btn,
        .view-customer-reviews-btn {
            background: #EEEEEE !important;
            color: #1a1a1a !important;
            border: 1.2px solid #d4d4d8 !important;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.08) !important;
            border-radius: 8px !important;
            cursor: pointer;
            transition: all 0.2s ease;
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
            gap: 5px;
        }

        .btn-info:hover,
        .inventory-health-view-btn:hover,
        .view-receipt-btn:hover,
        .view-order-history-btn:hover,
        .view-customer-reviews-btn:hover {
            background: #e0e0e0 !important;
            border-color: #c4c4c8 !important;
            transform: translateY(-1px);
        }

        .btn-info i,
        .btn-info svg,
        .inventory-health-view-btn i,
        .view-receipt-btn i,
        .report-table i.fa-eye,
        i.fa-eye {
            color: #0284c7 !important;
            fill: #0284c7 !important;
            display: inline-block !important;
        }

        .view-order-history-btn i {
            color: #b45309 !important;
            display: inline-block !important;
        }

        .view-customer-reviews-btn i {
            color: #d97706 !important;
            display: inline-block !important;
        }

        /* --- Shift Report Enhanced Stat Cards --- */
        .shift-report-banner {
            display: flex;
            align-items: center;
            gap: 16px;
            background: linear-gradient(135deg, rgba(214, 60, 47, 0.12) 0%, rgba(214, 60, 47, 0.04) 100%);
            border: 1px solid rgba(214, 60, 47, 0.25);
            border-radius: 14px;
            padding: 18px 24px;
            margin-bottom: 20px;
        }

        .shift-report-banner .banner-icon {
            width: 52px;
            height: 52px;
            background: linear-gradient(135deg, #d63c2f, #a01e14);
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.4rem;
            color: #fff;
            flex-shrink: 0;
            box-shadow: 0 4px 14px rgba(214, 60, 47, 0.35);
        }

        .shift-report-banner .banner-text h2 {
            margin: 0 0 4px 0;
            font-size: 1.15rem;
            font-weight: 800;
            color: var(--text-primary);
        }

        .shift-report-banner .banner-text p {
            margin: 0;
            font-size: 0.85rem;
            color: var(--text-secondary);
        }

        .shift-report-banner .banner-meta {
            margin-left: auto;
            text-align: right;
        }

        .shift-report-banner .banner-meta .meta-date {
            font-size: 0.8rem;
            color: var(--text-secondary);
            white-space: nowrap;
        }

        .shift-report-banner .banner-meta .meta-cashier {
            font-size: 0.92rem;
            font-weight: 700;
            color: var(--text-primary);
        }

        .xread-stat-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 16px;
            margin-bottom: 24px;
            animation: fadeIn 0.5s ease;
        }

        .xread-stat-card {
            background: linear-gradient(160deg, rgba(255, 255, 255, 0.03) 0%, rgba(255, 255, 255, 0.01) 100%);
            border: 1px solid var(--card-border-color);
            border-radius: 10px;
            padding: 14px 16px;
            display: flex;
            align-items: flex-start;
            gap: 12px;
            transition: transform 0.25s ease, box-shadow 0.25s ease;
            position: relative;
            overflow: hidden;
        }

        .xread-stat-card::before {
            content: '';
            position: absolute;
            inset: 0;
            border-radius: 10px;
            opacity: 0;
            transition: opacity 0.25s;
        }

        .xread-stat-card:hover {
            transform: translateY(-4px);
            box-shadow: 0 12px 30px rgba(0, 0, 0, 0.25);
        }

        .xread-stat-card .card-icon {
            width: 36px;
            height: 36px;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1rem;
            flex-shrink: 0;
        }

        .xread-stat-card.ic-default .card-icon {
            background: rgba(214, 60, 47, 0.15);
            color: #d63c2f;
        }

        .xread-stat-card.ic-green .card-icon {
            background: rgba(46, 157, 82, 0.15);
            color: #2e9d52;
        }

        .xread-stat-card.ic-amber .card-icon {
            background: rgba(240, 173, 78, 0.15);
            color: #f0ad4e;
        }

        .xread-stat-card.ic-blue .card-icon {
            background: rgba(59, 130, 246, 0.15);
            color: #3b82f6;
        }

        .xread-stat-card.ic-purple .card-icon {
            background: rgba(139, 92, 246, 0.15);
            color: #8b5cf6;
        }

        .xread-stat-card .card-body {
            flex: 1;
        }

        .xread-stat-card .card-label {
            font-size: 0.72rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-secondary);
            margin-bottom: 4px;
        }

        .xread-stat-card .card-value {
            font-size: clamp(1.15rem, 2vw, 1.35rem);
            font-weight: 800;
            color: var(--text-primary);
            letter-spacing: -0.03em;
            line-height: 1.1;
        }

        .xread-stat-card.ic-default .card-value {
            color: #d63c2f;
        }

        .xread-stat-card.ic-green .card-value {
            color: #2e9d52;
        }

        .xread-stat-card.ic-amber .card-value {
            color: #f0ad4e;
        }

        .xread-stat-card.ic-blue .card-value {
            color: #3b82f6;
        }

        .xread-stat-card.ic-purple .card-value {
            color: #8b5cf6;
        }

        /* ── Remove Border / Card Container Around Table ── */
        .card.report-table-card,
        .report-table-card {
            background: transparent !important;
            border: none !important;
            box-shadow: none !important;
            padding-left: 0 !important;
            padding-right: 0 !important;
        }
        .report-table {
            border: none !important;
            border-radius: 0 !important;
            background: transparent !important;
        }

        /* ── Pagination Arrow Visibility & Styling ── */
        .reports-page .page-link,
        .main-content .page-link {
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
            width: 32px !important;
            height: 32px !important;
            border-radius: 8px !important;
            text-decoration: none !important;
            cursor: pointer !important;
            transition: all 0.2s ease !important;
        }
        .reports-page .page-link i,
        .reports-page .page-link i.fas,
        .main-content .page-link i,
        .main-content .page-link i.fas {
            display: inline-block !important;
            font-size: 13px !important;
            line-height: 1 !important;
            opacity: 1 !important;
            visibility: visible !important;
        }
        /* Light mode pagination */
        .reports-page .page-link,
        [data-theme='light'] .reports-page .page-link {
            background: #EEEEEE !important;
            border: 1.2px solid #d4d4d8 !important;
            color: #111827 !important;
        }
        .reports-page .page-link i,
        [data-theme='light'] .reports-page .page-link i {
            color: #111827 !important;
        }
        .reports-page .page-link:hover,
        [data-theme='light'] .reports-page .page-link:hover {
            background: #e0e0e0 !important;
            border-color: #c4c4c8 !important;
        }
        /* Dark mode pagination */
        [data-theme='dark'] .reports-page .page-link {
            background: #262626 !important;
            border: 1.2px solid #3f3f46 !important;
            color: #ffffff !important;
        }
        [data-theme='dark'] .reports-page .page-link i {
            color: #ffffff !important;
        }
        [data-theme='dark'] .reports-page .page-link:hover {
            background: #333333 !important;
            border-color: #52525b !important;
        }

        /* ── Action Buttons & Icons (Daily Inventory Movement, Audit Logs, Customer List) ── */
        .reports-page td.no-print,
        .reports-page .report-table td.no-print {
            text-align: center !important;
            vertical-align: middle !important;
        }

        .reports-page .action-buttons,
        .reports-page .action-btns {
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
            gap: 6px !important;
            margin: 0 auto !important;
            vertical-align: middle !important;
        }

        .main-content .view-order-history-btn,
        .main-content .view-customer-reviews-btn,
        .reports-page .action-buttons .btn:not(.btn-secondary),
        .reports-page .action-buttons button:not(.btn-secondary),
        .reports-page .action-btns .btn,
        .reports-page .action-btns button,
        .reports-page .btn-info:not(.inventory-health-view-btn) {
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
            text-align: center !important;
            width: 28px !important;
            min-width: 28px !important;
            max-width: 28px !important;
            height: 28px !important;
            min-height: 28px !important;
            max-height: 28px !important;
            padding: 0 !important;
            margin: 0 !important;
            gap: 0 !important;
            border-radius: 8px !important;
            background: #EEEEEE !important;
            border: 1.2px solid #d4d4d8 !important;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.08) !important;
            cursor: pointer !important;
            text-decoration: none !important;
            transition: all 0.2s ease !important;
            box-sizing: border-box !important;
            font-size: 0 !important;
            line-height: 1 !important;
            overflow: hidden !important;
            vertical-align: middle !important;
        }
        .reports-page .action-buttons .btn:hover,
        .reports-page .action-buttons button:hover,
        .reports-page .btn-info:hover {
            background: #e4e4e7 !important;
            border-color: #a1a1aa !important;
            transform: translateY(-1px);
        }
        .reports-page .action-buttons svg,
        .reports-page .action-buttons button svg,
        .reports-page .action-buttons .btn svg,
        .reports-page .action-btns svg,
        .reports-page .btn-info svg,
        .reports-page .view-order-history-btn svg,
        .reports-page .view-customer-reviews-btn svg {
            width: 16px !important;
            height: 16px !important;
            margin: 0 auto !important;
            padding: 0 !important;
            display: block !important;
            vertical-align: middle !important;
            flex-shrink: 0 !important;
        }
        .reports-page .action-buttons .btn-info svg,
        .reports-page .action-buttons button.btn-info svg,
        .reports-page .action-buttons .btn-info i,
        .reports-page .action-buttons button.btn-info i {
            color: #0284c7 !important;
            fill: #0284c7 !important;
            opacity: 1 !important;
            visibility: visible !important;
        }
        .reports-page .action-buttons i,
        .reports-page .action-buttons button i,
        .reports-page .action-buttons .btn i,
        .reports-page .action-btns i,
        .reports-page .btn-info i,
        .main-content .view-order-history-btn i,
        .main-content .view-order-history-btn i.fas,
        .reports-page .action-buttons .view-order-history-btn i {
            color: #b45309 !important;
            margin: 0 auto !important;
            padding: 0 !important;
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
            text-align: center !important;
            font-size: 12px !important;
            width: 16px !important;
            height: 16px !important;
            line-height: 1 !important;
            opacity: 1 !important;
            visibility: visible !important;
            flex-shrink: 0 !important;
        }
        .main-content .view-customer-reviews-btn i,
        .main-content .view-customer-reviews-btn i.fas,
        .reports-page .action-buttons .view-customer-reviews-btn i {
            color: #d97706 !important;
            margin: 0 auto !important;
            padding: 0 !important;
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
            text-align: center !important;
            font-size: 12px !important;
            line-height: 1 !important;
            width: 16px !important;
            height: 16px !important;
            opacity: 1 !important;
            visibility: visible !important;
            flex-shrink: 0 !important;
        }
        .reports-page .action-buttons .view-variants-btn i {
            color: #0284c7 !important;
        }
        /* Dark mode Action buttons */
        [data-theme='dark'] .main-content .view-order-history-btn,
        [data-theme='dark'] .main-content .view-customer-reviews-btn,
        [data-theme='dark'] .reports-page .action-buttons .btn,
        [data-theme='dark'] .reports-page .action-buttons button {
            background: #262626 !important;
            border: 1.2px solid #3f3f46 !important;
            color: #ffffff !important;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.4) !important;
        }
        [data-theme='dark'] .main-content .view-order-history-btn:hover,
        [data-theme='dark'] .main-content .view-customer-reviews-btn:hover,
        [data-theme='dark'] .reports-page .action-buttons .btn:hover,
        [data-theme='dark'] .reports-page .action-buttons button:hover {
            background: #333333 !important;
            border-color: #52525b !important;
        }
        [data-theme='dark'] .reports-page .action-buttons .btn-info svg,
        [data-theme='dark'] .reports-page .action-buttons button.btn-info svg,
        [data-theme='dark'] .reports-page .action-buttons .btn-info i,
        [data-theme='dark'] .reports-page .action-buttons button.btn-info i {
            color: #38bdf8 !important;
            fill: #38bdf8 !important;
        }
        [data-theme='dark'] .main-content .view-order-history-btn i,
        [data-theme='dark'] .reports-page .action-buttons .view-order-history-btn i {
            color: #fbbf24 !important;
        }
        [data-theme='dark'] .main-content .view-customer-reviews-btn i,
        [data-theme='dark'] .reports-page .action-buttons .view-customer-reviews-btn i {
            color: #f59e0b !important;
        }
        [data-theme='dark'] .reports-page .action-buttons .view-variants-btn i {
            color: #38bdf8 !important;
        }

        /* ── Audit Logs Activity Badges ── */
        .audit-activity-badge {
            display: inline-flex !important;
            align-items: center !important;
            gap: 5px !important;
            padding: 3px 10px !important;
            border-radius: 6px !important;
            font-size: 0.75rem !important;
            font-weight: 700 !important;
            white-space: nowrap !important;
            line-height: 1.4 !important;
        }
        .audit-activity-badge i,
        .audit-activity-badge i.fas {
            display: inline-block !important;
            font-size: 11px !important;
            line-height: 1 !important;
            opacity: 1 !important;
            visibility: visible !important;
        }

        /* Light Mode Badges: High-contrast pastel background with clear dark text */
        .audit-activity-badge.act-sales {
            background: #dcfce7 !important;
            color: #15803d !important;
            border: 1px solid #86efac !important;
        }
        .audit-activity-badge.act-sales i { color: #15803d !important; }

        .audit-activity-badge.act-auth {
            background: #dbeafe !important;
            color: #1d4ed8 !important;
            border: 1px solid #93c5fd !important;
        }
        .audit-activity-badge.act-auth i { color: #1d4ed8 !important; }

        .audit-activity-badge.act-danger {
            background: #fee2e2 !important;
            color: #b91c1c !important;
            border: 1px solid #fca5a5 !important;
        }
        .audit-activity-badge.act-danger i { color: #b91c1c !important; }

        .audit-activity-badge.act-warning {
            background: #fef3c7 !important;
            color: #92400e !important;
            border: 1px solid #fcd34d !important;
        }
        .audit-activity-badge.act-warning i { color: #92400e !important; }

        .audit-activity-badge.act-info {
            background: #e0f2fe !important;
            color: #0369a1 !important;
            border: 1px solid #7dd3fc !important;
        }
        .audit-activity-badge.act-info i { color: #0369a1 !important; }

        .audit-activity-badge.act-purple {
            background: #f3e8ff !important;
            color: #7e22ce !important;
            border: 1px solid #d8b4fe !important;
        }
        .audit-activity-badge.act-purple i { color: #7e22ce !important; }

        .audit-activity-badge.act-neutral {
            background: #f3f4f6 !important;
            color: #374151 !important;
            border: 1px solid #d1d5db !important;
        }
        .audit-activity-badge.act-neutral i { color: #374151 !important; }

        /* Dark Mode Badges */
        [data-theme='dark'] .audit-activity-badge.act-sales {
            background: rgba(34, 197, 94, 0.2) !important;
            color: #86efac !important;
            border: 1px solid rgba(34, 197, 94, 0.4) !important;
        }
        [data-theme='dark'] .audit-activity-badge.act-sales i { color: #86efac !important; }

        [data-theme='dark'] .audit-activity-badge.act-auth {
            background: rgba(59, 130, 246, 0.2) !important;
            color: #93c5fd !important;
            border: 1px solid rgba(59, 130, 246, 0.4) !important;
        }
        [data-theme='dark'] .audit-activity-badge.act-auth i { color: #93c5fd !important; }

        [data-theme='dark'] .audit-activity-badge.act-danger {
            background: rgba(239, 68, 68, 0.2) !important;
            color: #fca5a5 !important;
            border: 1px solid rgba(239, 68, 68, 0.4) !important;
        }
        [data-theme='dark'] .audit-activity-badge.act-danger i { color: #fca5a5 !important; }

        [data-theme='dark'] .audit-activity-badge.act-warning {
            background: rgba(245, 158, 11, 0.2) !important;
            color: #fde68a !important;
            border: 1px solid rgba(245, 158, 11, 0.4) !important;
        }
        [data-theme='dark'] .audit-activity-badge.act-warning i { color: #fde68a !important; }

        [data-theme='dark'] .audit-activity-badge.act-info {
            background: rgba(14, 165, 233, 0.2) !important;
            color: #7dd3fc !important;
            border: 1px solid rgba(14, 165, 233, 0.4) !important;
        }
        [data-theme='dark'] .audit-activity-badge.act-info i { color: #7dd3fc !important; }

        [data-theme='dark'] .audit-activity-badge.act-purple {
            background: rgba(168, 85, 247, 0.2) !important;
            color: #d8b4fe !important;
            border: 1px solid rgba(168, 85, 247, 0.4) !important;
        }
        [data-theme='dark'] .audit-activity-badge.act-purple i { color: #d8b4fe !important; }

        [data-theme='dark'] .audit-activity-badge.act-neutral {
            background: rgba(156, 163, 175, 0.2) !important;
            color: #e5e7eb !important;
            border: 1px solid rgba(156, 163, 175, 0.4) !important;
        }
        [data-theme='dark'] .audit-activity-badge.act-neutral i { color: #e5e7eb !important; }
    </style>
</head>

<body class="reports-page">

    <?php include 'includes/sidebar.php'; ?>

    <div class="main-content">
        <?php if ($report_type): ?>
            <?php
            $catName = '';
            if (!empty($category_filter) && !empty($categories)) {
                foreach ($categories as $c) {
                    if ($c['Category_ID'] == $category_filter) {
                        $catName = $c['Category_Name'];
                        break;
                    }
                }
            }
            ?>
            <!-- Professional Print Header (Visible only on print) -->
            <div class="print-only-header" style="display:none;">
                <div style="flex:0 0 85px; margin-top:20px;">
                    <img src="IMAGES/header-logo.png" alt="Logo" style="max-width:85px; max-height:45px; object-fit:contain;">
                </div>
                <div style="flex:1;">
                    <div style="display:flex; justify-content:space-between; align-items:baseline;">
                        <h1 style="margin:0; font-size:1.3rem; font-weight:800; color:#000; text-transform:uppercase;">Kicks
                            on the South</h1>

                    </div>
                    <h2
                        style="margin:2px 0 6px 0; font-size:1.05rem; color:#b0100d; font-weight:700; border-bottom:1px solid #ddd; padding-bottom:3px;">
                        <?php echo htmlspecialchars($reportTitle); ?>
                    </h2>
                    <div class="print-meta-grid">
                        <div><strong>Report Period:</strong>
                            <?php echo $is_date_filter ? date('M d, Y', strtotime($date_from)) . ' to ' . date('M d, Y', strtotime($date_to)) : 'All Records'; ?>
                        </div>
                        <div><strong>Date Generated:</strong>
                            <?php echo date('F d, Y h:i A'); ?>
                        </div>
                        <div><strong>Generated By:</strong>
                            <?php echo htmlspecialchars($Full_Name); ?>
                        </div>
                        <?php if (!empty($catName)): ?>
                            <div><strong>Category:</strong>
                                <?php echo htmlspecialchars($catName); ?>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($brand_filter)): ?>
                            <div><strong>Brand:</strong>
                                <?php echo htmlspecialchars($brand_filter); ?>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($status_filter) && $status_filter !== 'all'): ?>
                            <div><strong>Status:</strong>
                                <?php echo htmlspecialchars(ucwords(strtolower($status_filter))); ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($report_type === 'audit_logs' && !empty($activity_filter) && $activity_filter !== 'all'): ?>
                            <div><strong>Activity:</strong>
                                <?php echo htmlspecialchars(ucwords(str_replace('_', ' ', $activity_filter))); ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($report_type === 'audit_logs' && !empty($audit_user_filter)): ?>
                            <div><strong>User:</strong> <?php echo htmlspecialchars($audit_user_filter); ?></div>
                        <?php endif; ?>
                        <?php if ($report_type === 'audit_logs' && !empty($audit_role_filter) && $audit_role_filter !== 'all'): ?>
                            <div><strong>User Type:</strong> <?php echo htmlspecialchars($audit_role_filter); ?></div>
                        <?php endif; ?>
                        <?php if ($report_type === 'customers' && !empty($search)): ?>
                            <div><strong>Search Term:</strong> "
                                <?php echo htmlspecialchars($search); ?>"
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <div class="page-header no-print">
            <div class="header-left">
                <?php
                $categoryDropdownOptions = [
                    'audit_logs' => 'Audit Logs',
                    'stock_movement' => 'Inventory Movement',
                    'daily_audit' => 'Daily Inventory Movement',
                    'customers' => 'Customers List'
                ];
                $userPermittedCategories = array_filter($categoryDropdownOptions, function($key) use ($allowedReports, $Role) {
                    if (!isset($allowedReports[$Role])) return true;
                    return in_array($key, $allowedReports[$Role]);
                }, ARRAY_FILTER_USE_KEY);
                if (empty($userPermittedCategories)) {
                    $userPermittedCategories = $categoryDropdownOptions;
                }
                ?>
                <div class="header-category-filter-wrap">
                    <span class="header-category-text">Select Record Category</span>
                    <div class="header-category-select-box" onclick="const sel=document.getElementById('reportCategoryDropdown'); if(event.target!==sel){ try{ if(typeof sel.showPicker==='function') sel.showPicker(); else { sel.focus(); } }catch(e){ sel.focus(); } }">
                        <select class="header-category-select" id="reportCategoryDropdown" onchange="if(this.value) window.location.href='reports.php?report_type=' + this.value;" aria-label="Select Record Category">
                            <?php if (!array_key_exists($report_type, $userPermittedCategories)): ?>
                                <option value="" disabled selected hidden>Select Record Category</option>
                            <?php endif; ?>
                            <?php foreach ($userPermittedCategories as $catVal => $catLabel): ?>
                                <option value="<?php echo htmlspecialchars($catVal); ?>" <?php echo ($report_type === $catVal) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($catLabel); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <svg class="header-category-dropdown-arrow" xmlns="http://www.w3.org/2000/svg" height="18px" viewBox="0 -960 960 960" width="18px" fill="currentColor">
                            <path d="M480-360 280-560h400L480-360Z"/>
                        </svg>
                    </div>
                </div>
            </div>
            <h1 class="page-title">
                <?php echo $report_type ? 'Reports' : 'Command Center'; ?>
            </h1>
            <div class="header-right">
                <?php include 'includes/notif_bell.php'; ?>
                <div class="user-profile-section user-header-info">
                    <?php include 'includes/theme_toggle.php'; ?>
                    <div class="user-profile-details">
                        <span class="user-role <?php echo strtolower(str_replace(' ', '_', $Role)); ?>"><?php echo htmlspecialchars(str_replace('_', ' ', $Role)); ?></span>
                        <span class="user-name"><?php echo htmlspecialchars($First_Name . ' ' . $Last_Name); ?></span>
                    </div>
                    <div class="user-avatar-circle <?php echo strtolower(str_replace(' ', '_', $Role)); ?>">
                        <i class="fas fa-user"></i>
                    </div>
                </div>
            </div>
        </div>



        <?php if ($error_msg): ?>
            <div class="alert alert-error">
                <i class="fas fa-exclamation-circle"></i>
                <?php echo htmlspecialchars($error_msg); ?>
            </div>
            <?php
        endif; ?>

        <?php if ($report_type === 'stock_movement'): ?>
            <!-- Inventory sub-tabs: Movement list | Product Catalog (top-level view switcher) -->
            <?php
            $smTabBase = $_GET;
            unset($smTabBase['p']);
            $smTabMovement = http_build_query(array_merge($smTabBase, ['sm_view' => 'movement']));
            $smTabCatalog = http_build_query(array_merge($smTabBase, ['sm_view' => 'catalog']));
            ?>
            <style>
                .sm-view-tabs { display: inline-flex; gap: 4px; background: var(--bg-card); border: 1px solid var(--border-color); border-radius: 26px; padding: 5px; margin: 2px 0 18px 0; box-shadow: var(--shadow-sm); }
                .sm-view-tabs a { display: inline-flex; align-items: center; gap: 8px; padding: 10px 22px; border-radius: 22px; font-size: 0.8rem; font-weight: 800; letter-spacing: 0.04em; text-transform: uppercase; color: var(--text-secondary); text-decoration: none; transition: all 0.2s ease; }
                .sm-view-tabs a:hover { color: var(--text-primary); }
                .sm-view-tabs a.active { background: var(--accent-gradient); color: #fff; box-shadow: 0 3px 8px rgba(193, 27, 23, 0.35); }
            </style>
            <div class="no-print sm-view-tabs">
                <a href="?<?php echo htmlspecialchars($smTabMovement); ?>" class="<?php echo ($sm_view ?? 'movement') !== 'catalog' ? 'active' : ''; ?>">
                    <i class="fas fa-exchange-alt"></i> Inventory Movement
                </a>
                <a href="?<?php echo htmlspecialchars($smTabCatalog); ?>" class="<?php echo ($sm_view ?? 'movement') === 'catalog' ? 'active' : ''; ?>">
                    <i class="fas fa-boxes-stacked"></i> Product Catalog
                </a>
            </div>
        <?php endif; ?>

        <!-- Shift Report Banner (x_read only) -->
        <?php if ($report_type === 'x_read'): ?>
            <div class="shift-report-banner no-print">
                <div class="banner-icon">
                    <i class="fas fa-cash-register"></i>
                </div>
                <div class="banner-text">
                    <h2>Shift Report</h2>
                    <p><?php echo $Role === 'CASHIER' ? 'Your transactions — walk-in &amp; online orders processed during your shift.' : 'Sales summary across cashier shifts for the selected period.'; ?>
                    </p>
                </div>
                <div class="banner-meta">
                    <div class="meta-cashier"><?php echo htmlspecialchars($First_Name . ' ' . $Last_Name); ?></div>
                    <div class="meta-date"><?php echo date('F j, Y'); ?></div>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($report_type === 'customers'): ?>
            <div class="no-print activity-filter-card">
                <form method="GET" action="reports.php" class="activity-filter-form" id="customerFilterForm">
                    <input type="hidden" name="report_type" value="customers">
                    <div class="filter-field">
                        <label>SEARCH CUSTOMER</label>
                        <input type="text" name="search" placeholder="Name, FB name, or contact"
                            value="<?php echo htmlspecialchars($search ?? ''); ?>">
                    </div>
                    <div class="filter-field">
                        <label>DATE FROM</label>
                        <input type="text" name="date_from" class="date-picker" placeholder="dd/mm/yyyy"
                            value="<?php echo htmlspecialchars($date_from); ?>">
                    </div>
                    <div class="filter-field">
                        <label>DATE TO</label>
                        <input type="text" name="date_to" class="date-picker" placeholder="dd/mm/yyyy"
                            value="<?php echo htmlspecialchars($date_to); ?>">
                    </div>
                    <div class="filter-field">
                        <label>CHART GROUPING</label>
                        <select name="customer_chart_period">
                            <option value="year" <?php echo $customerChartPeriod === 'year' ? 'selected' : ''; ?>>Per Year
                            </option>
                            <option value="month" <?php echo $customerChartPeriod === 'month' ? 'selected' : ''; ?>>Per Month
                            </option>
                            <option value="day" <?php echo $customerChartPeriod === 'day' ? 'selected' : ''; ?>>Per Day
                            </option>
                        </select>
                    </div>
                    <div class="filter-field">
                        <label>CHART YEAR</label>
                        <select name="customer_chart_year">
                            <?php foreach ([2025, 2026] as $chartYear): ?>
                                <option value="<?php echo $chartYear; ?>" <?php echo $customerChartYear === $chartYear ? 'selected' : ''; ?>><?php echo $chartYear; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="filter-field">
                        <label>CHART MONTH</label>
                        <select name="customer_chart_month">
                            <?php for ($chartMonth = 1; $chartMonth <= 12; $chartMonth++): ?>
                                <option value="<?php echo $chartMonth; ?>" <?php echo $customerChartMonth === $chartMonth ? 'selected' : ''; ?>><?php echo date('F', mktime(0, 0, 0, $chartMonth, 1)); ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>
                    <div class="filter-actions">
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-filter"></i> Apply Filter
                        </button>
                        <a href="reports.php?report_type=customers" class="btn btn-secondary report-action-btn">
                            <i class="fas fa-undo"></i> Clear Filters
                        </a>
                        <button type="button" class="print-btn">
                            <i class="fas fa-print"></i> Print Report
                        </button>
                    </div>
                </form>
            </div>

            <?php
            $customerChartMax = max(1, max($customerChartData));
            $customerChartTotal = array_sum($customerChartData);
            $customerChartTitle = $customerChartPeriod === 'day'
                ? 'New Customer Accounts - ' . date('F', mktime(0, 0, 0, $customerChartMonth, 1)) . ' ' . $customerChartYear
                : 'New Customer Accounts';
            ?>
            <div class="activity-bar-chart activity-bar-chart-<?php echo htmlspecialchars($customerChartPeriod); ?>"
                aria-label="Customer account creation bar chart">
                <div class="activity-bar-chart-header">
                    <div>
                        <h3><?php echo htmlspecialchars($customerChartTitle); ?></h3>
                        <span>Customers who created accounts, grouped per
                            <?php echo htmlspecialchars($customerChartPeriod); ?></span>
                    </div>
                    <div class="activity-bar-chart-total">
                        <span class="total-num"><?php echo number_format($customerChartTotal); ?></span>
                        <span class="total-lbl">New Accounts</span>
                    </div>
                </div>
                <div class="activity-bar-legend">
                    <div class="legend-item">
                        <span class="legend-dot" style="background:#ff4757 !important;"></span>
                        <span>Account Creations</span>
                        <span class="legend-count">(<?php echo number_format($customerChartTotal); ?>)</span>
                    </div>
                </div>
                <div class="activity-bar-chart-plot">
                    <?php foreach ($customerChartData as $chartLabel => $count): ?>
                        <?php $cnt = (int) $count; ?>
                        <div class="activity-bar-item" data-zero="<?php echo $cnt === 0 ? '1' : '0'; ?>"
                            title="<?php echo htmlspecialchars($chartLabel . ': ' . number_format($cnt)); ?>">
                            <div class="activity-bar-track">
                                <div class="activity-bar-fill"
                                    style="height: <?php echo max(3, ($cnt / $customerChartMax) * 100); ?>%; background: linear-gradient(180deg, #ff4757 0%, #c0392b 100%) !important;">
                                </div>
                                <div class="activity-bar-value" style="bottom: calc(<?php echo max(3, ($cnt / $customerChartMax) * 100); ?>% + 4px);"><?php echo number_format($cnt); ?></div>
                            </div>
                            <div class="activity-bar-label"><?php echo htmlspecialchars($chartLabel); ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        <?php endif; ?>

        <?php if ($report_type === 'daily_audit'): ?>
            <!-- Daily Inventory Movement Filter Bar (No container, matching Customer List & Inventory Movement) -->
            <div class="no-print activity-filter-card">
                <form method="GET" action="reports.php" class="activity-filter-form" id="dailyAuditFilterForm">
                    <input type="hidden" name="report_type" value="daily_audit">
                    <div class="filter-field">
                        <label>DATE FROM</label>
                        <input type="text" name="date_from" class="date-picker" placeholder="dd/mm/yyyy"
                            value="<?php echo htmlspecialchars($date_from); ?>">
                    </div>
                    <div class="filter-field">
                        <label>DATE TO</label>
                        <input type="text" name="date_to" class="date-picker" placeholder="dd/mm/yyyy"
                            max="<?php echo date('Y-m-d'); ?>" value="<?php echo htmlspecialchars($date_to); ?>">
                    </div>
                    <div class="filter-actions">
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-filter"></i> Apply Filter
                        </button>
                        <a href="reports.php?report_type=daily_audit" class="btn btn-secondary report-action-btn">
                            <i class="fas fa-undo"></i> Clear Filters
                        </a>
                        <button type="button" class="print-btn">
                            <i class="fas fa-print"></i> Print Report
                        </button>
                        <button type="button" class="excel-btn">
                            <i class="fas fa-file-excel"></i> Export to Excel
                        </button>
                    </div>
                </form>
            </div>
        <?php endif; ?>

        <!-- Filters -->
        <?php if ($report_type && in_array($report_type, ['sales_summary', 'transaction_history', 'product_sales', 'stock_performance', 'receiving_history', 'top_selling', 'purchase_orders', 'sales_trends', 'x_read'])): ?>
            <h2 class="section-title"><i class="fas fa-filter"></i> Report Configuration &amp; Filters</h2>
            <form method="GET" action="reports.php" class="no-print">
                <input type="hidden" name="report_type" value="<?php echo htmlspecialchars($report_type); ?>">
                <div class="filters">
                    <div class="filter-group">
                        <label>DATE FROM</label>
                        <input type="text" name="date_from" class="date-picker rpt-date" placeholder="dd/mm/yyyy"
                            value="<?php echo htmlspecialchars($date_from); ?>">
                    </div>
                    <div class="filter-group">
                        <label>DATE TO</label>
                        <input type="text" name="date_to" class="date-picker rpt-date" placeholder="dd/mm/yyyy"
                            value="<?php echo htmlspecialchars($date_to); ?>">
                    </div>
                    <?php if ($report_type === 'transaction_history'): ?>
                        <div class="filter-group">
                            <label>STATUS</label>
                            <select name="status_filter" onchange="this.form.submit()">
                                <?php
                                $transactionStatusOptions = [
                                    'all' => 'All Statuses',
                                    'COMPLETED' => 'Completed',
                                    'VOID' => 'Void',
                                    'CANCELLED' => 'Cancelled',
                                    'REFUNDED' => 'Refunded',
                                    'PENDING' => 'Pending',
                                ];
                                foreach ($transactionStatusOptions as $value => $label): ?>
                                    <option value="<?php echo $value; ?>" <?php echo $status_filter === $value ? 'selected' : ''; ?>>
                                        <?php echo $label; ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    <?php endif; ?>

                    <?php if ($report_type === 'x_read' && $Role === 'CASHIER'): ?>
                        <div class="filter-group">
                            <label>ORDER TYPE</label>
                            <select name="channel_filter" onchange="this.form.submit()">
                                <option value="all" <?php echo $channel_filter === 'all' ? 'selected' : ''; ?>>All Orders</option>
                                <option value="walk_in" <?php echo $channel_filter === 'walk_in' ? 'selected' : ''; ?>>Walk-in
                                </option>
                                <option value="online" <?php echo $channel_filter === 'online' ? 'selected' : ''; ?>>Online
                                </option>
                            </select>
                        </div>
                    <?php endif; ?>

                    <?php if (in_array($report_type, ['product_sales', 'stock_performance'])): ?>
                        <div class="filter-group">
                            <label>CATEGORY</label>
                            <select name="category" onchange="this.form.submit()">
                                <option value="">All Categories</option>
                                <?php foreach ($categories as $cat): ?>
                                    <option value="<?php echo $cat['Category_ID']; ?>" <?php echo $category_filter == $cat['Category_ID'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($cat['Category_Name']); ?>
                                    </option>
                                    <?php
                                endforeach; ?>
                            </select>
                        </div>

                        <div class="filter-group">
                            <label>BRAND</label>
                            <select name="brand" onchange="this.form.submit()">
                                <option value="">All Brands</option>
                                <?php foreach ($brands as $brand): ?>
                                    <option value="<?php echo htmlspecialchars($brand['Brand']); ?>" <?php echo $brand_filter == $brand['Brand'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($brand['Brand']); ?>
                                    </option>
                                    <?php
                                endforeach; ?>
                            </select>
                        </div>
                        <?php
                    endif; ?>

                    <div style="margin-left:auto; display:flex; gap:6px; align-items:flex-end; flex-shrink:0;">
                        <button type="submit" class="btn btn-primary"
                            style="height:36px; padding:0 16px; font-size:11px; font-weight:700; display:inline-flex; align-items:center; gap:6px; border-radius:24px;">
                            <i class="fas fa-filter"></i> Apply Filter
                        </button>
                        <a href="reports.php?report_type=<?php echo htmlspecialchars($report_type); ?>"
                            class="btn btn-secondary report-action-btn"
                            style="height:36px; padding:0 16px; font-size:11px; font-weight:700; display:inline-flex; align-items:center; gap:6px; border-radius:24px; text-decoration:none; border:none; margin:0;">
                            <i class="fas fa-undo"></i> Clear Filters
                        </a>
                        <button type="button" class="print-btn"
                            style="height:36px; padding:0 16px; font-size:11px; font-weight:700; display:inline-flex; align-items:center; gap:6px; border-radius:24px; border:none; margin:0;">
                            <i class="fas fa-print"></i> Print Report
                        </button>
                        <button type="button" class="excel-btn"
                            style="height:36px; padding:0 16px; font-size:11px; font-weight:700; display:inline-flex; align-items:center; gap:6px; border-radius:24px; border:none; margin:0;">
                            <i class="fas fa-file-excel"></i> Export to Excel
                        </button>
                    </div>
                </div>
            </form>
            <?php
        endif; ?>

        <?php if ($report_type): ?>
            <!-- Primary report header removed to declutter UI; top page header remains visible -->
        <?php endif; ?>

        <?php if ($report_type): ?>
            <!-- Primary report header removed to declutter UI; top page header remains visible -->
        <?php endif; ?>

        <?php if ($report_type): ?>
            <!-- Report-Specific Actions -->
            <div class="report-actions no-print" style="margin-bottom: 20px;">
                <?php if ($report_type == 'customers'): ?>
                    <!-- <button onclick="openAddCustomerModal()" class="btn btn-primary">
                        <i class="fas fa-plus-circle"></i> Add Customer
                    </button> -->
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <!-- Summary Section -->
        <?php if (!empty($summary) && $report_type !== 'stock_movement'): ?>
             <?php if ($report_type !== 'x_read'): ?>
                <div class="summary-grid">
                <?php endif; ?>
                <?php
                switch ($report_type) {
                    case 'transaction_history':
                        ?>
                        <div class="summary-box">
                            <h4>Total Transactions</h4>
                            <div class="value">
                                <?php echo number_format(count($reportData)); ?>
                            </div>
                        </div>
                        <div class="summary-box revenue">
                            <h4>Total Revenue</h4>
                            <div class="value">₱
                                <?php echo number_format(array_sum(array_column($reportData, 'Total')), 2); ?>
                            </div>
                        </div>
                        <?php
                        break;

                    case 'product_catalog':
                        $activeCount = count(array_filter($reportData, function ($p) {
                            return $p['Status'] == 'ACTIVE';
                        }));
                        $oosCount = count(array_filter($reportData, function ($p) {
                            return $p['Total_Stock'] <= 0;
                        }));
                        ?>
                        <div class="summary-box">
                            <h4>Total Products</h4>
                            <div class="value">
                                <?php echo number_format(count($reportData)); ?>
                            </div>
                        </div>
                        <div class="summary-box profit">
                            <h4>Active</h4>
                            <div class="value">
                                <?php echo number_format($activeCount); ?>
                            </div>
                        </div>
                        <div class="summary-box cost">
                            <h4>Out of Stock</h4>
                            <div class="value">
                                <?php echo number_format($oosCount); ?>
                            </div>
                        </div>
                        <?php
                        break;

                    case 'customers':
                        ?>
                        <div class="summary-box">
                            <h4>Total Customers</h4>
                            <div class="value">
                                <?php echo number_format($totalCustomers); ?>
                            </div>
                        </div>
                        <div class="summary-box success">
                            <h4>Transactions</h4>
                            <div class="value">
                                <?php echo number_format($totalTransactions); ?>
                            </div>
                        </div>
                        <div class="summary-box revenue">
                            <h4>Total Revenue</h4>
                            <div class="value">₱
                                <?php echo number_format($totalRevenue, 2); ?>
                            </div>
                        </div>
                        <?php
                        break;

                    case 'sales_summary':
                        ?>
                        <div class="summary-box">
                            <h4>Orders</h4>
                            <div class="value">
                                <?php echo number_format($summary['total_transactions']); ?>
                            </div>
                        </div>
                        <div class="summary-box revenue">
                            <h4>Subtotal</h4>
                            <div class="value">₱
                                <?php echo number_format($summary['gross_sales'], 2); ?>
                            </div>
                        </div>
                        <div class="summary-box profit">
                            <h4>Profit</h4>
                            <div class="value">₱
                                <?php echo number_format($summary['total_profit'], 2); ?>
                            </div>
                        </div>
                        <div class="summary-box success">
                            <h4>Net Sales</h4>
                            <div class="value">₱
                                <?php echo number_format($summary['net_sales'], 2); ?>
                            </div>
                        </div>
                        <?php
                        break;

                    case 'product_sales':
                        ?>
                        <div class="summary-box">
                            <h4>Total Units Sold</h4>
                            <div class="value">
                                <?php echo number_format($summary['total_units']); ?>
                            </div>
                        </div>
                        <div class="summary-box revenue">
                            <h4>Total Revenue</h4>
                            <div class="value">₱
                                <?php echo number_format($summary['total_revenue'], 2); ?>
                            </div>
                        </div>
                        <div class="summary-box profit">
                            <h4>Total Profit</h4>
                            <div class="value">₱
                                <?php echo number_format($summary['total_profit'], 2); ?>
                            </div>
                        </div>
                        <div class="summary-box">
                            <h4>Average Profit Margin</h4>
                            <div class="value">
                                <?php echo number_format($summary['avg_profit_margin'], 2); ?>%
                            </div>
                        </div>
                        <?php
                        break;







                    case 'purchase_orders':
                        ?>
                        <div class="summary-box">
                            <h4>Total PO Orders</h4>
                            <div class="value">
                                <?php echo number_format($summary['total_orders']); ?>
                            </div>
                        </div>
                        <div class="summary-box cost">
                            <h4>Total</h4>
                            <div class="value">₱
                                <?php echo number_format($summary['subtotal'], 2); ?>
                            </div>
                        </div>
                        <div class="summary-box warning">
                            <h4>Pending</h4>
                            <div class="value">
                                <?php echo $summary['pending']; ?>
                            </div>
                        </div>
                        <div class="summary-box" style="border-left: 4px solid #3b82f6;">
                            <h4>Approved</h4>
                            <div class="value">
                                <?php echo $summary['approved'] ?? 0; ?>
                            </div>
                        </div>
                        <div class="summary-box profit">
                            <h4>Delivered</h4>
                            <div class="value">
                                <?php echo $summary['delivered']; ?>
                            </div>
                        </div>
                        <div class="summary-box cost">
                            <h4>Cancelled</h4>
                            <div class="value">
                                <?php echo $summary['cancelled']; ?>
                            </div>
                        </div>
                        <div class="summary-box">
                            <h4>Total Items</h4>
                            <div class="value">
                                <?php echo number_format($summary['total_items']); ?>
                            </div>
                        </div>
                        <?php
                        break;

                    case 'x_read':
                        if ($Role === 'CASHIER') {
                            echo '<div class="xread-stat-grid no-print">';
                            ?>
                            <div class="xread-stat-card ic-default">
                                <div class="card-icon"><i class="fas fa-receipt"></i></div>
                                <div class="card-body">
                                    <div class="card-label">Total Transactions</div>
                                    <div class="card-value"><?php echo number_format($summary['total_transactions']); ?></div>
                                </div>
                            </div>
                            <div class="xread-stat-card ic-green">
                                <div class="card-icon"><i class="fas fa-walking"></i></div>
                                <div class="card-body">
                                    <div class="card-label">Walk-in</div>
                                    <div class="card-value"><?php echo number_format($summary['walkin_count']); ?></div>
                                </div>
                            </div>
                            <div class="xread-stat-card ic-amber">
                                <div class="card-icon"><i class="fas fa-wifi"></i></div>
                                <div class="card-body">
                                    <div class="card-label">Online Orders</div>
                                    <div class="card-value"><?php echo number_format($summary['online_count']); ?></div>
                                </div>
                            </div>
                            <div class="xread-stat-card ic-blue">
                                <div class="card-icon"><i class="fas fa-peso-sign"></i></div>
                                <div class="card-body">
                                    <div class="card-label">Total Sales</div>
                                    <div class="card-value">₱<?php echo number_format($summary['total_sales'], 2); ?></div>
                                </div>
                            </div>
                            <?php
                            echo '</div>'; // close xread-stat-grid
                        } else {
                            echo '<div class="xread-stat-grid no-print">';
                            ?>
                            <div class="xread-stat-card ic-amber">
                                <div class="card-icon"><i class="fas fa-toggle-on"></i></div>
                                <div class="card-body">
                                    <div class="card-label">Shift Status</div>
                                    <div class="card-value" style="font-size:1.2rem;"><?php echo $reportData[0]['Status'] ?? 'N/A'; ?>
                                    </div>
                                </div>
                            </div>
                            <div class="xread-stat-card ic-blue">
                                <div class="card-icon"><i class="fas fa-peso-sign"></i></div>
                                <div class="card-body">
                                    <div class="card-label">Shift Sales (Net Cash)</div>
                                    <div class="card-value">₱<?php echo number_format($summary['total_sales'], 2); ?></div>
                                </div>
                            </div>
                            <?php if (!empty($summary['total_refunds']) && $summary['total_refunds'] > 0): ?>
                                <div class="xread-stat-card ic-default">
                                    <div class="card-icon"><i class="fas fa-rotate-left"></i></div>
                                    <div class="card-body">
                                        <div class="card-label">Exchange Refunds Out</div>
                                        <div class="card-value">-₱<?php echo number_format($summary['total_refunds'], 2); ?></div>
                                    </div>
                                </div>
                            <?php endif; ?>
                            <div class="xread-stat-card ic-green">
                                <div class="card-icon"><i class="fas fa-arrow-right-arrow-left"></i></div>
                                <div class="card-body">
                                    <div class="card-label">Transactions</div>
                                    <div class="card-value"><?php echo number_format($summary['trans_count']); ?></div>
                                </div>
                            </div>
                            <div class="xread-stat-card ic-purple">
                                <div class="card-icon"><i class="fas fa-box-open"></i></div>
                                <div class="card-body">
                                    <div class="card-label">Items Sold</div>
                                    <div class="card-value"><?php echo number_format($summary['items_count']); ?></div>
                                </div>
                            </div>
                            <?php foreach ($summary['payments'] as $pay): ?>
                                <div class="xread-stat-card ic-default">
                                    <div class="card-icon"><i class="fas fa-credit-card"></i></div>
                                    <div class="card-body">
                                        <div class="card-label"><?php echo htmlspecialchars($pay['Payment_Method']); ?></div>
                                        <div class="card-value">₱<?php echo number_format($pay['Total'], 2); ?></div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                            <?php
                            echo '</div>'; // close xread-stat-grid
                        }
                        break;

                    case 'z_read':
                        ?>
                        <div class="summary-box revenue">
                            <h4>Subtotal</h4>
                            <div class="value">₱
                                <?php echo number_format($summary['Total_Sales'], 2); ?>
                            </div>
                        </div>
                        <div class="summary-box">
                            <h4>VAT (12%)</h4>
                            <div class="value">₱
                                <?php echo number_format($summary['Total_VAT'], 2); ?>
                            </div>
                        </div>
                        <div class="summary-box cost">
                            <h4>Returns</h4>
                            <div class="value">₱
                                <?php echo number_format($summary['Total_Returns'], 2); ?>
                            </div>
                        </div>
                        <div class="summary-box profit">
                            <h4>Total</h4>
                            <div class="value">₱
                                <?php echo number_format($summary['Net_Sales'], 2); ?>
                            </div>
                        </div>
                        <?php if (!isset($existing_z) || !$existing_z): ?>
                            <div class="summary-box warning">
                                <h4>Status</h4>
                                <div class="value">PENDING</div>
                                <form method="POST" style="margin-top: 10px;">
                                    <input type="hidden" name="z_date" value="<?php echo $target_date; ?>">
                                    <button type="submit" name="generate_z_read" id="generateZReadBtn" class="btn btn-primary btn-sm">
                                        Generate & Close Day
                                    </button>
                                </form>
                            </div>
                            <?php
                        else: ?>
                            <div class="summary-box profit">
                                <h4>Status</h4>
                                <div class="value">CLOSED</div>
                            </div>
                            <?php
                        endif; ?>
                        <?php
                        break;

                    case 'stock_performance':
                        // Metrics removed per user request for clean hub
                        break;

                    case 'audit_logs':
                        $totalEvents = count($allAuditLogs);
                        $loginEvents = count(array_filter($allAuditLogs, fn($a) => in_array(($a['Activity_Type'] ?? ''), ['LOGIN', 'LOGOUT', 'LOGIN_FAILED', 'ACCOUNT_LOCKED', 'LOGIN_BLOCKED'], true)));
                        $failedLoginEvents = count(array_filter($allAuditLogs, fn($a) => in_array(($a['Activity_Type'] ?? ''), ['LOGIN_FAILED', 'ACCOUNT_LOCKED', 'LOGIN_BLOCKED'], true)));
                        $pwEvents = count(array_filter($allAuditLogs, fn($a) => in_array(($a['Activity_Type'] ?? ''), ['PASSWORD_CHANGE', 'FORGOT_PASSWORD'], true)));
                        $auditEvents = count(array_filter($allAuditLogs, fn($a) => in_array(($a['Activity_Type'] ?? ''), ['SOD', 'EOD'], true)));
                        $transactionEvents = count(array_filter($allAuditLogs, fn($a) => stripos((string) ($a['Details'] ?? ''), '[INFO UPDATE]') === false && in_array(($a['Activity_Type'] ?? ''), ['SALE', 'EXCHANGE', 'RETURN', 'RETURNED', 'PURCHASE ORDER', 'ADJUSTMENT', 'STOCK ADDITION', 'ADD PRODUCT', 'STOCK DISCREPANCY', 'RETURN_SUPPLIER', 'VOIDED', 'CANCELLED', 'RTV'], true)));
                        ?>
                        <div class="summary-box">
                            <h4>Total Events</h4>
                            <div class="value"><?php echo number_format($totalEvents); ?></div>
                        </div>
                        <div class="summary-box profit">
                            <h4>Login / Logout</h4>
                            <div class="value"><?php echo number_format($loginEvents); ?></div>
                        </div>
                        <div class="summary-box cost">
                            <h4>Failed Logins / Locks</h4>
                            <div class="value"><?php echo number_format($failedLoginEvents); ?></div>
                        </div>
                        <div class="summary-box cost">
                            <h4>Password Events</h4>
                            <div class="value"><?php echo number_format($pwEvents); ?></div>
                        </div>
                        <div class="summary-box">
                            <h4>Inventory Audits</h4>
                            <div class="value"><?php echo number_format($auditEvents); ?></div>
                        </div>
                        <div class="summary-box">
                            <h4>Transactions</h4>
                            <div class="value"><?php echo number_format($transactionEvents); ?></div>
                        </div>
                        <?php
                        break;




                    case 'stock_movement':
                        // Rendered below the table (after pagination) for this
                        // report so filters + table stay at the top.
                        break;


                }
                ?>
                <?php if ($report_type !== 'x_read'): ?>
                </div>
            <?php endif; ?>
            <?php
        endif; ?>

        <!-- Report Data Table -->
        <?php if ($report_type === 'stock_movement'): ?>
            <!-- Stock Movement Filter Bar -->
            <div class="no-print activity-filter-card">
                <form method="GET" class="activity-filter-form" id="smFilterForm">
                    <input type="hidden" name="report_type" value="stock_movement">
                    <input type="hidden" name="sm_view" value="<?php echo ($sm_view ?? 'movement') === 'catalog' ? 'catalog' : 'movement'; ?>">
                    <?php if (($sm_view ?? 'movement') !== 'catalog'): ?>
                    <div class="filter-field">
                        <label>DATE FROM</label>
                        <input type="text" name="date_from" class="date-picker" placeholder="dd/mm/yyyy"
                            value="<?php echo htmlspecialchars($date_from); ?>"
                            onchange="document.getElementById('smFilterForm').submit()">
                    </div>
                    <div class="filter-field">
                        <label>DATE TO</label>
                        <input type="text" name="date_to" class="date-picker" placeholder="dd/mm/yyyy"
                            max="<?php echo date('Y-m-d'); ?>" value="<?php echo htmlspecialchars($date_to); ?>"
                            onchange="document.getElementById('smFilterForm').submit()">
                    </div>
                    <div class="filter-field">
                        <label>MOVEMENT TYPE</label>
                        <select name="sm_type" onchange="document.getElementById('smFilterForm').submit()">
                            <option value="all" <?php echo ($sm_type_filter ?? 'all') === 'all' ? 'selected' : ''; ?>>All Movements</option>
                            <option value="SALE" <?php echo ($sm_type_filter ?? '') === 'SALE' ? 'selected' : ''; ?>>Sales (Stock Out)</option>
                            <option value="PURCHASE ORDER" <?php echo ($sm_type_filter ?? '') === 'PURCHASE ORDER' ? 'selected' : ''; ?>>Purchase Orders (Stock In)</option>
                            <option value="RETURN" <?php echo ($sm_type_filter ?? '') === 'RETURN' ? 'selected' : ''; ?>>Customer Returns</option>
                            <option value="EXCHANGE" <?php echo ($sm_type_filter ?? '') === 'EXCHANGE' ? 'selected' : ''; ?>>Exchanges</option>
                            <option value="ADJUSTMENT" <?php echo ($sm_type_filter ?? '') === 'ADJUSTMENT' ? 'selected' : ''; ?>>Adjustments</option>
                            <option value="VOID" <?php echo ($sm_type_filter ?? '') === 'VOID' ? 'selected' : ''; ?>>Void Transactions</option>
                            <option value="RTV" <?php echo ($sm_type_filter ?? '') === 'RTV' ? 'selected' : ''; ?>>Return to Vendor (RTV)</option>
                        </select>
                    </div>
                    <?php endif; ?>
                    <div class="filter-field">
                        <label>PRODUCT</label>
                        <select name="sm_product" onchange="document.getElementById('smFilterForm').submit()">
                            <option value="">All Products</option>
                            <?php foreach (($smProducts ?? []) as $smProd): ?>
                                <option value="<?php echo (int) $smProd['Product_ID']; ?>" <?php echo (string) ($sm_product_filter ?? '') === (string) $smProd['Product_ID'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars(trim(($smProd['Brand'] ?? '') . ' - ' . ($smProd['Product_Name'] ?? ''), ' -')); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="filter-field">
                        <label>CATEGORY</label>
                        <select name="category" onchange="document.getElementById('smFilterForm').submit()">
                            <option value="">All Categories</option>
                            <?php foreach (($categories ?? []) as $cat): ?>
                                <option value="<?php echo $cat['Category_ID']; ?>" <?php echo (string) ($category_filter ?? '') === (string) $cat['Category_ID'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($cat['Category_Name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="filter-field">
                        <label>BRAND</label>
                        <select name="brand" onchange="document.getElementById('smFilterForm').submit()">
                            <option value="">All Brands</option>
                            <?php foreach (($brands ?? []) as $brand): ?>
                                <option value="<?php echo htmlspecialchars($brand['Brand']); ?>" <?php echo ($brand_filter ?? '') == ($brand['Brand'] ?? '') ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($brand['Brand']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="filter-actions">
                        <a href="reports.php?report_type=stock_movement&sm_view=<?php echo ($sm_view ?? 'movement') === 'catalog' ? 'catalog' : 'movement'; ?>" class="btn btn-secondary report-action-btn">
                            <i class="fas fa-undo"></i> Clear Filters
                        </a>
                        <button type="button" class="print-btn">
                            <i class="fas fa-print"></i> Print Report
                        </button>
                        <button type="button" class="excel-btn">
                            <i class="fas fa-file-excel"></i> Export to Excel
                        </button>
                    </div>
                </form>
            </div>
        <?php endif; ?>


        <?php if ($report_type === 'audit_logs'): ?>
            <!-- Audit Log Filter Bar -->
            <div class="no-print activity-filter-card">
                <form method="GET" class="activity-filter-form" id="auditFilterForm">
                    <input type="hidden" name="report_type" value="audit_logs">
                    <div class="filter-field">
                        <label>DATE FROM</label>
                        <input type="text" name="date_from" class="date-picker" placeholder="dd/mm/yyyy"
                            value="<?php echo htmlspecialchars($date_from); ?>">
                    </div>
                    <div class="filter-field">
                        <label>DATE TO</label>
                        <input type="text" name="date_to" class="date-picker" placeholder="dd/mm/yyyy"
                            max="<?php echo date('Y-m-d'); ?>" value="<?php echo htmlspecialchars($date_to); ?>">
                    </div>
                    <div class="filter-field">
                        <label>USER</label>
                        <input type="text" name="audit_user" placeholder="<?php echo $isAuditLogScoped ? htmlspecialchars($Full_Name) : 'Search name...'; ?>"
                            value="<?php echo htmlspecialchars($audit_user_filter); ?>"
                            <?php echo $isAuditLogScoped ? 'readonly title="You can only view your own audit logs"' : ''; ?>
                            style="<?php echo $isAuditLogScoped ? 'background:var(--bg-secondary); cursor:not-allowed;' : ''; ?>">
                    </div>
                    <div class="filter-field">
                        <label>USER TYPE</label>
                        <?php if ($isAuditLogScoped): ?>
                            <select name="audit_role" disabled style="background:var(--bg-secondary); cursor:not-allowed;">
                                <option value="<?php echo htmlspecialchars($Role); ?>" selected><?php echo htmlspecialchars(match(strtoupper($Role)) { 'CASHIER' => 'Cashier', 'INVENTORY_STAFF' => 'Inventory Staff', default => $Role }); ?> (My Role)</option>
                            </select>
                            <input type="hidden" name="audit_role" value="<?php echo htmlspecialchars($Role); ?>">
                        <?php else: ?>
                            <select name="audit_role">
                                <option value="all" <?php echo $audit_role_filter === 'all' ? 'selected' : ''; ?>>All Types</option>
                                <option value="ADMIN" <?php echo $audit_role_filter === 'ADMIN' ? 'selected' : ''; ?>>Admin</option>
                                <option value="CASHIER" <?php echo $audit_role_filter === 'CASHIER' ? 'selected' : ''; ?>>Cashier</option>
                                <option value="INVENTORY_STAFF" <?php echo $audit_role_filter === 'INVENTORY_STAFF' ? 'selected' : ''; ?>>Inventory Staff</option>
                            </select>
                        <?php endif; ?>
                    </div>
                    <div class="filter-field">
                        <label>ACTIVITY TYPE</label>
                        <select name="activity_filter">
                            <?php
                            $auditFilterOptions = [
                                'all' => 'All Activities',
                                'LOGIN' => 'Logged In',
                                'LOGIN_FAILED' => 'Failed Login',
                                'ACCOUNT_LOCKED' => 'Account Locked',
                                'LOGIN_BLOCKED' => 'Login Blocked (Locked)',
                                'LOGIN_ATTEMPTS_RESET' => 'Attempts Reset',
                                'LOGOUT' => 'Logged Out',
                                'PASSWORD_CHANGE' => 'Change Password',
                                'FORGOT_PASSWORD' => 'Forgot Password',
                                'SOD' => 'Start of Day Audit',
                                'EOD' => 'End of Day Audit',
                                'SALE' => 'Sales',
                                'EXCHANGE' => 'Exchange Processed',
                                'RETURN' => 'Return Processed',
                                'PURCHASE_ORDER' => 'Purchase Order Created',
                                'STOCK_ADJUSTMENT' => 'Stock Adjustment',
                                'VOID' => 'Void Transaction',
                                'CANCELLED' => 'Order Cancelled',
                                'RTV' => 'Return to Vendor',
                                'CART_LOG' => 'Cart Logs',
                            ];
                            // Only expose the activity types each role is allowed to view:
                            //  - INVENTORY_STAFF → Purchase, RTV, Stock Adjustments
                            //  - CASHIER        → Sales, Exchange, Returns, Voided, Cancelled
                            //  - ADMIN          → everything
                            if ($Role === 'INVENTORY_STAFF') {
                                $auditFilterOptions = [
                                    'all' => 'All Activities',
                                    'LOGIN' => 'Logged In',
                                    'LOGOUT' => 'Logged Out',
                                    'ACCOUNT_LOCKED' => 'Account Locked',
                                    'FORGOT_PASSWORD' => 'Forgot Password',
                                    'PURCHASE_ORDER' => 'Purchase Order Created',
                                    'RTV' => 'Return to Vendor',
                                    'STOCK_ADJUSTMENT' => 'Stock Adjustment',
                                ];
                            } elseif ($Role === 'CASHIER') {
                                $auditFilterOptions = [
                                    'all' => 'All Activities',
                                    'LOGIN' => 'Logged In',
                                    'LOGOUT' => 'Logged Out',
                                    'ACCOUNT_LOCKED' => 'Account Locked',
                                    'FORGOT_PASSWORD' => 'Forgot Password',
                                    'SALE' => 'Sales',
                                    'EXCHANGE' => 'Exchange Processed',
                                    'RETURN' => 'Return Processed',
                                    'VOID' => 'Void Transaction',
                                    'CANCELLED' => 'Order Cancelled',
                                    'CART_LOG' => 'Cart Logs',
                                ];
                            }
                            foreach ($auditFilterOptions as $val => $lbl):
                            ?>
                                <option value="<?php echo $val; ?>" <?php echo $activity_filter === $val ? 'selected' : ''; ?>><?php echo $lbl; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="filter-field">
                        <label>CHART GROUPING</label>
                        <select name="chart_period" onchange="const _cm = document.querySelector('[name=\'chart_month\']'); if (_cm) { _cm.disabled = this.value === 'year'; }">
                            <option value="year" <?php echo $activityChartPeriod === 'year' ? 'selected' : ''; ?>>Per Year</option>
                            <option value="month" <?php echo $activityChartPeriod === 'month' ? 'selected' : ''; ?>>Per Month</option>
                            <option value="week" <?php echo $activityChartPeriod === 'week' ? 'selected' : ''; ?>>Per Week</option>
                            <option value="day" <?php echo $activityChartPeriod === 'day' ? 'selected' : ''; ?>>Per Date</option>
                        </select>
                    </div>
                    <div class="filter-field">
                        <label>CHART YEAR</label>
                        <select name="chart_year">
                            <option value="2025" <?php echo $activityChartYear === 2025 ? 'selected' : ''; ?>>2025</option>
                            <option value="2026" <?php echo $activityChartYear === 2026 ? 'selected' : ''; ?>>2026</option>
                        </select>
                    </div>
                    <div class="filter-field">
                        <label>CHART MONTH</label>
                        <select name="chart_month" <?php echo $activityChartPeriod === 'year' ? 'disabled' : ''; ?>>
                            <?php for ($cm = 1; $cm <= 12; $cm++): ?>
                                <option value="<?php echo $cm; ?>" <?php echo $activityChartMonth === $cm ? 'selected' : ''; ?>><?php echo date('M', mktime(0, 0, 0, $cm, 1)); ?></option>
                            <?php endfor; ?>
                        </select>
                    </div>

                    <div class="filter-actions">
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-filter"></i> Apply Filter
                        </button>
                        <a href="reports.php?report_type=audit_logs" class="btn btn-secondary report-action-btn">
                            <i class="fas fa-undo"></i> Clear Filters
                        </a>
                        <button type="button" class="print-btn">
                            <i class="fas fa-print"></i> Print Report
                        </button>
                        <button type="button" class="excel-btn">
                            <i class="fas fa-file-excel"></i> Export to Excel
                        </button>
                    </div>
                </form>
            </div>

            <!-- Two Activity Bar Charts: Sales vs Purchase Orders (left), Sales / Exchanges / Returns (right) -->
            <div class="activity-charts-row">

                <div class="activity-bar-chart <?php echo $auditChartClass; ?>" aria-label="Sales vs Purchase Orders bar chart">
                    <div class="activity-bar-chart-header">
                        <div>
                            <h3><i class="fas fa-chart-column" style="color:#3498db; margin-right:6px;"></i> <?php echo $Role === 'INVENTORY_STAFF' ? 'Purchase Orders &amp; RTVs' : ($Role === 'CASHIER' ? 'Sales &amp; Exchanges' : 'Sales vs Purchase Orders'); ?></h3>
                            <span><?php echo $auditChartSubtitle; ?></span>
                        </div>
                        <div class="activity-bar-chart-total">
                            <span class="total-num"><?php echo number_format($auditChartGrandA); ?></span>
                            <span class="total-lbl">Total</span>
                        </div>
                    </div>
                    <div class="activity-bar-legend">
                        <?php foreach ($auditChartTotalsA as $alLabel => $alCount): ?>
                            <div class="legend-item">
                                <span class="legend-dot" style="background:<?php echo $auditColorsA[$alLabel]; ?> !important;"></span>
                                <span><?php echo $alLabel; ?></span>
                                <span class="legend-count">(<?php echo number_format($alCount); ?>)</span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="activity-bar-chart-plot">
                        <?php foreach ($auditChartDataA as $pk => $series): ?>
                            <div class="activity-bar-group" title="<?php echo htmlspecialchars($auditBarTitles[$pk] ?? $pk); ?>">
                                <div class="activity-bar-cluster">
                                    <?php foreach ($series as $alLabel => $alCount): $alC = (int) $alCount; ?>
                                        <div class="activity-bar-item" data-zero="<?php echo $alC === 0 ? '1' : '0'; ?>" title="<?php echo htmlspecialchars(($auditBarTitles[$pk] ?? $pk) . ': ' . $alLabel . ' = ' . number_format($alC)); ?>">
                                            <div class="activity-bar-track">
                                                <div class="activity-bar-fill" style="height:<?php echo number_format(max(3, ($alC / $auditChartMaxA) * 100), 1); ?>%; background:<?php echo $auditGradA[$alLabel]; ?>;"></div>
                                                <div class="activity-bar-value" style="bottom:calc(<?php echo number_format(max(3, ($alC / $auditChartMaxA) * 100), 1); ?>% + 4px);"><?php echo number_format($alC); ?></div>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <div class="activity-bar-label"><?php echo htmlspecialchars($auditPeriodLabels[$pk] ?? $pk); ?><?php if (isset($auditPeriodRanges[$pk])): ?><span class="activity-bar-sublabel"><?php echo htmlspecialchars($auditPeriodRanges[$pk]); ?></span><?php endif; ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="activity-bar-chart <?php echo $auditChartClass; ?>" aria-label="Sales, Exchanges, Returns, Voided and Cancelled bar chart">
                    <div class="activity-bar-chart-header">
                        <div>
                            <h3><i class="fas fa-chart-column" style="color:<?php echo $Role === 'CASHIER' ? '#2ecc71' : '#9b59b6'; ?>; margin-right:6px;"></i>
                                <?php echo match ($Role) {
                                    'INVENTORY_STAFF' => 'Stock Adjustments',
                                    'CASHIER' => 'Sales, Exchanges, Returns, Voided &amp; Cancelled',
                                    default => 'Sales, Exchanges, Returns, Voided &amp; Cancelled',
                                }; ?></h3>
                            <span><?php echo $auditChartSubtitle; ?></span>
                        </div>
                        <div class="activity-bar-chart-total">
                            <span class="total-num"><?php echo number_format($auditChartGrandB); ?></span>
                            <span class="total-lbl">Total</span>
                        </div>
                    </div>
                    <div class="activity-bar-legend">
                        <?php foreach ($auditChartTotalsB as $alLabel => $alCount): ?>
                            <div class="legend-item">
                                <span class="legend-dot" style="background:<?php echo $auditColorsB[$alLabel]; ?> !important;"></span>
                                <span><?php echo $alLabel; ?></span>
                                <span class="legend-count">(<?php echo number_format($alCount); ?>)</span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="activity-bar-chart-plot">
                        <?php foreach ($auditChartDataB as $pk => $series): ?>
                            <div class="activity-bar-group" title="<?php echo htmlspecialchars($auditBarTitles[$pk] ?? $pk); ?>">
                                <div class="activity-bar-cluster">
                                    <?php foreach ($series as $alLabel => $alCount): $alC = (int) $alCount; ?>
                                        <div class="activity-bar-item" data-zero="<?php echo $alC === 0 ? '1' : '0'; ?>" title="<?php echo htmlspecialchars(($auditBarTitles[$pk] ?? $pk) . ': ' . $alLabel . ' = ' . number_format($alC)); ?>">
                                            <div class="activity-bar-track">
                                                <div class="activity-bar-fill" style="height:<?php echo number_format(max(3, ($alC / $auditChartMaxB) * 100), 1); ?>%; background:<?php echo $auditGradB[$alLabel]; ?>;"></div>
                                                <div class="activity-bar-value" style="bottom:calc(<?php echo number_format(max(3, ($alC / $auditChartMaxB) * 100), 1); ?>% + 4px);"><?php echo number_format($alC); ?></div>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <div class="activity-bar-label"><?php echo htmlspecialchars($auditPeriodLabels[$pk] ?? $pk); ?><?php if (isset($auditPeriodRanges[$pk])): ?><span class="activity-bar-sublabel"><?php echo htmlspecialchars($auditPeriodRanges[$pk]); ?></span><?php endif; ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

            </div>

            <?php if (!empty($isSalesActivityView)): ?>
                <!-- Sales-only insight: Top Selling Products graph + ADMIN-only money boxes.
                     Rendered only when the Record Category (Activity Type) filter is Sales.
                     Existing charts, summary and table above/below are untouched. -->
                <style>
                    .sales-top-card { margin-bottom: 18px; }
                    .sales-top-bars { display: flex; flex-direction: column; gap: 12px; margin-top: 6px; }
                    .sales-top-row { display: grid; grid-template-columns: 30px minmax(160px, 260px) 1fr auto; gap: 12px; align-items: center; }
                    .sales-top-rank { width: 28px; height: 28px; border-radius: 8px; display: flex; align-items: center; justify-content: center; font-weight: 800; font-size: 0.8rem; color: #fff; background: linear-gradient(180deg, #2ecc71 0%, #27ae60 100%); }
                    .sales-top-name { font-weight: 700; font-size: 0.85rem; color: var(--text-primary); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
                    .sales-top-sub { font-size: 0.72rem; color: var(--text-secondary); font-weight: 400; }
                    .sales-top-track { height: 22px; background: var(--bg-primary); border: 1px solid var(--border-color); border-radius: 11px; overflow: hidden; position: relative; }
                    .sales-top-fill { height: 100%; border-radius: 11px; background: linear-gradient(90deg, #2ecc71 0%, #27ae60 100%); transition: width 0.3s ease; }
                    .sales-top-qty { font-weight: 800; font-size: 0.9rem; color: var(--text-primary); white-space: nowrap; text-align: right; }
                    .sales-top-qty small { display: block; font-weight: 600; font-size: 0.7rem; color: var(--text-secondary); }
                    .sales-top-empty { padding: 18px; text-align: center; color: var(--text-secondary); font-size: 0.85rem; }
                    @media (max-width: 700px) {
                        .sales-top-row { grid-template-columns: 30px 1fr auto; }
                        .sales-top-track { grid-column: 2 / 4; }
                    }
                </style>

                <?php if ($Role === 'ADMIN'): ?>
                    <div class="summary-grid">
                        <div class="summary-box revenue" title="Total Sales Revenue">
                            <h4>Total Sales</h4>
                            <div class="value">₱<?php echo number_format($salesTopTotalRevenue, 2); ?></div>
                        </div>
                        <div class="summary-box profit" title="Total Sales Profit">
                            <h4>Total Profit</h4>
                            <div class="value">₱<?php echo number_format($salesTopTotalProfit, 2); ?></div>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="activity-bar-chart sales-top-card" aria-label="Top selling products chart">
                    <div class="activity-bar-chart-header">
                        <div>
                            <h3><i class="fas fa-trophy" style="color:#f1c40f; margin-right:6px;"></i> Top Selling Products</h3>
                            <span><?php echo htmlspecialchars($salesTopSubtitle); ?><?php echo $isAuditLogScoped ? ' · my sales' : ''; ?></span>
                        </div>
                        <div class="activity-bar-chart-total">
                            <span class="total-num"><?php echo number_format($salesTopTotalUnits); ?></span>
                            <span class="total-lbl">Units Sold</span>
                        </div>
                    </div>
                    <?php if (!empty($salesTopProducts)): ?>
                        <div class="sales-top-bars">
                            <?php $salesTopRank = 1; ?>
                            <?php foreach ($salesTopProducts as $stp): ?>
                                <?php
                                $stpUnits = (int) ($stp['Units_Sold'] ?? 0);
                                $stpWidth = $salesTopMaxUnits > 0 ? max(2, ($stpUnits / $salesTopMaxUnits) * 100) : 2;
                                $stpLabel = trim((string) ($stp['Brand'] ?? '')) !== ''
                                    ? trim((string) ($stp['Brand'] ?? '')) . ' — ' . trim((string) ($stp['Product_Name'] ?? ''))
                                    : trim((string) ($stp['Product_Name'] ?? ''));
                                ?>
                                <div class="sales-top-row" title="<?php echo htmlspecialchars($stpLabel . ': ' . number_format($stpUnits) . ' sold · ₱' . number_format((float) ($stp['Revenue'] ?? 0), 2) . ' revenue'); ?>">
                                    <div class="sales-top-rank"><?php echo $salesTopRank++; ?></div>
                                    <div>
                                        <div class="sales-top-name"><?php echo htmlspecialchars($stpLabel); ?></div>
                                        <div class="sales-top-sub"><?php echo number_format((int) ($stp['Txn_Count'] ?? 0)); ?> transaction(s)</div>
                                    </div>
                                    <div class="sales-top-track">
                                        <div class="sales-top-fill" style="width:<?php echo number_format($stpWidth, 1); ?>%;"></div>
                                    </div>
                                    <div class="sales-top-qty"><?php echo number_format($stpUnits); ?> <small>sold · ₱<?php echo number_format((float) ($stp['Revenue'] ?? 0), 2); ?></small></div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php else: ?>
                        <div class="sales-top-empty">No completed sales found for the selected period.</div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>



        <div class="card report-table-card">
            <?php if ($report_type === 'stock_movement' && ($sm_view ?? 'movement') !== 'catalog'): ?>
                <div class="no-print"
                    style="display:flex; justify-content:space-between; align-items:center; margin-bottom:15px; padding-bottom:12px; border-bottom:1px solid var(--border-color);">
                    <div
                        style="font-weight:700; font-size:0.95rem; color:var(--text-primary); display:flex; align-items:center; gap:8px;">
                        <i class="fas fa-boxes" style="color:var(--accent-primary);"></i>
                        <span>Inventory Movement by Product &amp; Variant</span>

                    </div>
                    <div style="display:flex; gap:8px;">
                        <button type="button" class="btn btn-sm btn-secondary" onclick="expandAllMovements()"
                            style="font-size:0.8rem; padding:5px 14px; height:32px; border-radius:20px; display:inline-flex; align-items:center; gap:5px; border:none; cursor:pointer;">
                            <i class="fas fa-expand-alt"></i> Expand All
                        </button>
                        <button type="button" class="btn btn-sm btn-secondary" onclick="collapseAllMovements()"
                            style="font-size:0.8rem; padding:5px 14px; height:32px; border-radius:20px; display:inline-flex; align-items:center; gap:5px; border:none; cursor:pointer;">
                            <i class="fas fa-compress-alt"></i> Collapse All
                        </button>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($report_type === 'stock_movement'): ?>
                <style>
                    /* Inventory Movement readability: body text at the 0.9rem scale
                       used by report tables elsewhere on this page (e.g. modals),
                       headers match other table headers. Screen only, so print
                       sizing is untouched. Scoped to .movement-table. */
                    @media screen {
                        .movement-table thead th { font-size: 0.7rem !important; }
                        .movement-table tbody td { font-size: 0.9rem !important; line-height: 1.5 !important; }
                        .movement-table tbody tr.parent-entry-row td,
                        .movement-table tbody tr.parent-entry-row td * { font-size: 0.95rem !important; line-height: 1.5 !important; }
                        .movement-table tbody tr.child-movement-row td,
                        .movement-table tbody tr.child-movement-row td * { font-size: 0.85rem !important; line-height: 1.5 !important; }
                        .movement-table tbody tr.child-movement-header td,
                        .movement-table tbody tr.child-movement-header td * { font-size: 0.75rem !important; }
                    }
                </style>
            <?php endif; ?>

            <?php
                $uniqueLogIds = [];
                foreach ($reportData as $r) {
                    $k = $r['Entry_ID'] ?? ($r['Activity_ID'] ?? ($r['Activity_Number'] ?? ($r['Reference_Number'] ?? ($r['Sale_ID'] ?? null))));
                    if ($k !== null && $k !== '') {
                        $uniqueLogIds[$k] = true;
                    } else {
                        $uniqueLogIds[spl_object_hash((object) $r)] = true;
                    }
                }
                $groups = !empty($reportData) ? [['label' => '', 'rows' => $reportData, 'filter' => $activity_filter ?? 'all', 'unique_count' => count($uniqueLogIds)]] : [];
                $displayGroups = $groups;
            ?>

            <?php if (!empty($displayGroups)): ?>

                <?php foreach ($displayGroups as $group): ?>
                    <?php
                    ?>
                    <div class="report-table-wrapper<?php echo $report_type === 'stock_performance' ? ' health-report-table-wrapper' : ''; ?>"
                        style="overflow-x: auto; -webkit-overflow-scrolling: touch; width: 100%; max-width: 100%;">
                        <table id="reportTable"
                            class="report-table<?php echo $report_type === 'stock_performance' ? ' health-report-table' : ''; ?><?php echo $report_type === 'stock_movement' ? ' movement-table' : ''; ?>"
                            style="<?php echo ($report_type === 'stock_movement' && ($sm_view ?? 'movement') !== 'catalog') ? 'table-layout:fixed; width:100%;' : 'width:100%; min-width:850px;'; ?>">
                            <thead>
                                <tr>
                                    <?php
                                    switch ($report_type) {
                                        case 'sales_summary':
                                            echo '<th>Transaction No.</th><th>Date</th><th>Customer</th><th>Cashier</th><th>Items</th><th>Total</th><th>Discount</th><th>Subtotal</th><th>Status</th><th class="no-print">Actions</th>';
                                            break;

                                        case 'transaction_history':
                                            echo '<th>Date</th><th>Trans #</th><th>Customer</th><th>Cashier</th><th>Items</th><th>Total</th><th>Payment</th><th>Status</th><th class="no-print">Actions</th>';
                                            break;

                                        case 'product_catalog':
                                            echo '<th>Brand</th><th>Product Name</th><th>Category</th><th>Variants</th><th>Stock</th><th>Status</th><th class="no-print">Actions</th>';
                                            break;

                                        case 'customers':
                                            echo '<th>Date Added</th><th>Name / FB</th><th>Contact</th><th>Address</th><th>Orders</th><th>Spent</th><th class="no-print">Actions</th>';
                                            break;

                                        case 'audit_logs':
                                            echo '<th>Date/Time</th><th>User</th><th>User Type</th><th>Activity</th><th>Details</th><th class="no-print">Actions</th>';
                                            break;
                                        case 'daily_audit':
                                            echo '<th>Audit Date</th><th>Initiator / User</th><th style="text-align:center;">Total Items</th><th style="text-align:center;">Total Variance</th><th class="no-print" style="text-align:center;">Actions</th>';
                                            break;
                                        case 'stock_movement':
                                            if (($sm_view ?? 'movement') === 'catalog') {
                                                echo '<th>Brand</th><th>Product Name</th><th>Category</th><th>Variants</th><th>Stock</th><th class="no-print" style="text-align:center;">Actions</th>';
                                                break;
                                            }
                                            echo '<th class="no-print" style="width:36px; text-align:center;"></th><th>PRODUCT / PRODUCT VARIANT</th><th style="width:13%;">SKU</th><th style="width:13%;">SIZE &amp; COLOR</th><th style="text-align:center; width:8%;">STOCK</th><th style="text-align:center; width:7%;">IN (+)</th><th style="text-align:center; width:7%;">OUT (-)</th>';
                                            break;


                                        case 'product_sales':
                                            echo '<th>Brand</th><th>Product</th><th>Category</th><th>SKU</th><th>Size</th><th>Color</th><th>Units Sold</th><th>Cost Price</th><th>Selling Price</th><th>Revenue</th><th>Profit</th><th>Margin %</th>';
                                            break;




                                        case 'top_selling':
                                            echo '<th>#</th><th>Brand</th><th>Product</th><th>Category</th><th>Units Sold</th><th>Revenue</th><th>Profit</th><th>Sales Count</th><th>Avg Qty/Sale</th>';
                                            break;




                                        case 'purchase_orders':
                                            echo '<th>PO Number</th><th>Supplier</th><th>Order Date</th><th>Expected Delivery</th><th>Actual Delivery</th><th>Items</th><th>Quantity</th><th>Total</th><th>Status</th><th>Payment</th><th>Ordered By</th>';
                                            break;

                                        case 'x_read':
                                            if ($Role === 'CASHIER') {
                                                echo '<th>Transaction / Date</th><th>Customer</th><th>Items</th><th>Amount</th><th>Discount</th><th>Payment</th><th>Cashier</th><th>Status</th>';
                                            } else {
                                                echo '<th>Shift #</th><th>Cashier</th><th>Opened At</th><th>Closed At</th><th>Opening Bal.</th><th>Total Sales</th><th>Transactions</th><th>Items</th><th>Status</th>';
                                            }
                                            break;

                                        case 'z_read':
                                            echo '<th>Date</th><th>Subtotal</th><th>VAT</th><th>Discounts</th><th>Returns</th><th>Total</th><th>Items Sold</th><th>Transactions</th><th>Generated At</th>';
                                            break;

                                        case 'stock_performance':
                                            echo '<th style="width:29%;">Product &amp; Brand</th><th style="width:13%;">SKU</th><th style="width:14%;">Size &amp; Color</th><th style="text-align:center; width:9%;">Current Stock</th><th style="text-align:center; width:7%;">Units Sold</th><th style="text-align:center; width:8%;">Sell-Through %</th><th style="text-align:center; width:11%;">Health Status</th><th class="no-print" style="text-align:center; width:9%;">Action</th>';
                                            break;

                                        case 'receiving_history':
                                            echo '<th>Date</th><th>Stock-In #</th><th>PO #</th><th>Brand</th><th>Product</th><th>SKU</th><th>Qty</th><th>Cost</th><th>Subtotal</th>';
                                            break;



                                        case 'sales_trends':
                                            echo '<th>Date / Label</th><th>Value</th>';
                                            break;
                                    }
                                    ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $row_num = 1;
                                $previous_day = null;
                                $lastRenderedSaleKey = null;
                                foreach ($group['rows'] as $row):
                                    if ($report_type === 'x_read' && $Role === 'CASHIER') {
                                        $current_day = date('Y-m-d', strtotime($row['Sale_Date']));
                                        if ($previous_day !== $current_day) {
                                            $previous_day = $current_day;
                                            $day_label = date('F j, Y', strtotime($row['Sale_Date']));
                                            echo '<tr class="day-group-row">
                                                <td colspan="8" style="font-weight:700; letter-spacing:0.04em; color:var(--text-primary); padding:10px 12px;">
                                                    <i class="fas fa-calendar-day" style="margin-right:8px;"></i>' . htmlspecialchars($day_label) . '
                                                </td>
                                              </tr>';
                                        }
                                    }

                                    if ($report_type === 'audit_logs') {
                                        $logDayRaw = trim((string) ($row['Event_Date'] ?? ''));
                                        $logDayTs = ($logDayRaw !== '') ? strtotime($logDayRaw) : false;
                                        $auditDayKey = ($logDayTs === false || $logDayTs <= 0 || (int) date('Y', $logDayTs) < 1000)
                                            ? null
                                            : date('Y-m-d', $logDayTs);
                                        if ($previous_day !== $auditDayKey) {
                                            $previous_day = $auditDayKey;
                                            if ($auditDayKey !== null) {
                                                $auditDayLabel = date('F j, Y', $logDayTs);
                                                echo '<tr class="day-group-row">
                                                    <td colspan="6" style="font-weight:700; letter-spacing:0.04em; color:var(--text-primary); padding:10px 12px;">
                                                        <i class="fas fa-calendar-day" style="margin-right:8px;"></i>' . htmlspecialchars($auditDayLabel) . '
                                                    </td>
                                                  </tr>';
                                            }
                                        }
                                    }

                                    switch ($report_type) {

                                        case 'sales_summary':
                                            ?>
                                            <tr>
                                                <td><strong>
                                                        <?php echo htmlspecialchars($row['Transaction_Number']); ?>
                                                    </strong></td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Sale_Date']); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Customer_Name'] ?? 'Walk-in'); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Cashier']); ?>
                                                </td>
                                                <td>
                                                    <?php echo $row['Total_Items']; ?>
                                                </td>
                                                <td>₱
                                                    <?php echo number_format($row['Subtotal'], 2); ?>
                                                </td>
                                                <td class="text-danger">-₱
                                                    <?php echo number_format($row['Discount_Amount'], 2); ?>
                                                </td>
                                                <td><strong>₱
                                                        <?php echo number_format($row['Total'], 2); ?>
                                                    </strong></td>
                                                <td><span class="status-badge status-<?php echo strtolower($row['Status']); ?>">
                                                        <?php echo htmlspecialchars($row['Status']); ?>
                                                    </span>
                                                </td>

                                            </tr>
                                            <?php
                                            break;

                                        case 'transaction_history':
                                            ?>
                                            <tr>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Sale_Date']); ?>
                                                </td>
                                                <td><strong>
                                                        <?php echo htmlspecialchars($row['Transaction_Number']); ?>
                                                    </strong></td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Customer_Name'] ?? 'Walk-in'); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Cashier']); ?>
                                                </td>
                                                <td>
                                                    <?php echo $row['Total_Items']; ?>
                                                </td>
                                                <td><strong>₱
                                                        <?php echo number_format($row['Total'], 2); ?>
                                                    </strong></td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Payment_Method']); ?>
                                                </td>
                                                <td><span class="status-badge status-<?php echo strtolower($row['Status']); ?>">
                                                        <?php echo htmlspecialchars($row['Status']); ?>
                                                    </span>
                                                </td>
                                                <td class="no-print">
                                                    <div class="action-buttons">
                                                        <button class="btn btn-sm btn-info" onclick="viewSaleDetails(<?php echo $row['Sale_ID']; ?>)" title="View Details"><svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M607.5-372.5Q660-425 660-500t-52.5-127.5Q555-680 480-680t-127.5 52.5Q300-575 300-500t52.5 127.5Q405-320 480-320t127.5-52.5Zm-204-51Q372-455 372-500t31.5-76.5Q435-608 480-608t76.5 31.5Q588-545 588-500t-31.5 76.5Q525-392 480-392t-76.5-31.5ZM214-281.5Q94-363 40-500q54-137 174-218.5T480-800q146 0 266 81.5T920-500q-54 137-174 218.5T480-200q-146 0-266-81.5ZM480-500Zm207.5 160.5Q782-399 832-500q-50-101-144.5-160.5T480-720q-113 0-207.5 59.5T128-500q50 101 144.5 160.5T480-280q113 0 207.5-59.5Z"/></svg></button>
                                                    </div>
                                                </td>
                                            </tr>
                                            <?php
                                            break;



                                        case 'product_catalog':
                                            ?>
                                            <tr>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Brand']); ?>
                                                </td>
                                                <td><strong>
                                                        <?php echo htmlspecialchars($row['Product_Name']); ?>
                                                    </strong></td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Category_Name']); ?>
                                                </td>
                                                <td><span class="badge">
                                                        <?php echo $row['Variant_Count']; ?> Variants
                                                    </span></td>
                                                <td>
                                                    <span
                                                        class="badge <?php echo $row['Total_Stock'] <= 2 ? 'variance-neg' : 'variance-pos'; ?>"
                                                        style="color:white; padding: 4px 8px; border-radius: 4px;">
                                                        <?php echo $row['Total_Stock']; ?> in stock
                                                    </span>
                                                </td>
                                                <td><span class="status-badge status-<?php echo strtolower($row['Status']); ?>">
                                                        <?php echo $row['Status']; ?>
                                                    </span>
                                                </td>
                                                <td class="no-print">
                                                    <div class="action-buttons">
                                                        <button class="btn btn-sm btn-secondary"
                                                            onclick="viewVariants(<?php echo $row['Product_ID']; ?>)" title="View Variants">
                                                            <i class="fas fa-layer-group"></i> View Variants
                                                        </button>
                                                    </div>
                                                </td>
                                            </tr>
                                            <?php
                                            break;

                                        case 'customers':
                                            ?>
                                            <tr>
                                                <td>
                                                    <?php echo date('M d, Y', strtotime($row['Created_At'])); ?>
                                                </td>
                                                <td>
                                                    <div style="font-weight: 600;">
                                                        <?php echo htmlspecialchars(trim($row['First_Name'] . ' ' . $row['Last_Name']) ?: 'Unnamed'); ?>
                                                    </div>
                                                    <div style="font-size: 0.8em; color: var(--text-secondary);">
                                                        <?php echo htmlspecialchars($row['FB_Name'] ? 'FB: ' . $row['FB_Name'] : ''); ?>
                                                    </div>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Contact_Number'] ?: '-'); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Delivery_Address'] ?: '-'); ?>
                                                </td>
                                                <td><span class="badge">
                                                        <?php echo $row['Total_Orders']; ?>
                                                    </span></td>
                                                <td><strong>₱
                                                        <?php echo number_format($row['Total_Spent'], 2); ?>
                                                    </strong></td>
                                                <td class="no-print">
                                                    <div class="action-buttons">
                                                        <?php $custFullName = trim($row['First_Name'] . ' ' . $row['Last_Name']) ?: 'Unnamed'; ?>
                                                        <button type="button" class="btn btn-sm btn-secondary view-order-history-btn"
                                                            data-customer-id="<?php echo (int) $row['Customer_ID']; ?>"
                                                            data-customer-name="<?php echo htmlspecialchars($custFullName, ENT_QUOTES, 'UTF-8'); ?>"
                                                            title="Order History"><i class="fas fa-history"></i></button>
                                                        <button type="button" class="btn btn-sm btn-warning view-customer-reviews-btn"
                                                            data-customer-id="<?php echo (int) $row['Customer_ID']; ?>"
                                                            data-customer-name="<?php echo htmlspecialchars($custFullName, ENT_QUOTES, 'UTF-8'); ?>"
                                                            title="Customer Reviews"><i class="fas fa-star"></i></button>
                                                    </div>
                                                </td>
                                            </tr>
                                            <?php
                                            break;



                                        case 'product_sales':
                                            ?>
                                            <tr>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Brand']); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Product_Name']); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Category_Name']); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['SKU']); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Size']); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Color_Name']); ?>
                                                </td>
                                                <td><strong>
                                                        <?php echo $row['Units_Sold']; ?>
                                                    </strong></td>
                                                <td>₱
                                                    <?php echo number_format($row['Cost_Price'], 2); ?>
                                                </td>
                                                <td>₱
                                                    <?php echo number_format($row['Selling_Price'], 2); ?>
                                                </td>
                                                <td><strong>₱
                                                        <?php echo number_format($row['Total_Revenue'], 2); ?>
                                                    </strong></td>
                                                <td>
                                                    <strong>₱
                                                        <?php echo number_format($row['Total_Profit'], 2); ?>
                                                    </strong>
                                                </td>
                                                <td>
                                                    <?php echo $row['Profit_Margin']; ?>%
                                                </td>
                                            </tr>
                                            <?php
                                            break;




                                        case 'top_selling':
                                            ?>
                                            <tr>
                                                <td>
                                                    <?php echo $row_num++; ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Brand']); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Product_Name']); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Category_Name']); ?>
                                                </td>
                                                <td><strong>
                                                        <?php echo $row['Total_Sold']; ?>
                                                    </strong></td>
                                                <td>₱
                                                    <?php echo number_format($row['Total_Revenue'], 2); ?>
                                                </td>
                                                <td>₱
                                                    <?php echo number_format($row['Total_Profit'], 2); ?>
                                                </td>
                                                <td>
                                                    <?php echo $row['Number_of_Sales']; ?>
                                                </td>
                                                <td>
                                                    <?php echo $row['Avg_Quantity_Per_Sale']; ?>
                                                </td>
                                            </tr>
                                            <?php
                                            break;




                                        case 'purchase_orders':
                                            ?>
                                            <tr>
                                                <td>
                                                    <strong>
                                                        <?php echo htmlspecialchars($row['PO_Number']); ?>
                                                    </strong>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Supplier_Name']); ?>
                                                </td>
                                                <td>
                                                    <?php echo date('M d, Y', strtotime($row['Order_Date'])); ?>
                                                </td>
                                                <td>
                                                    <?php echo $row['Expected_Delivery'] ? date('M d, Y', strtotime($row['Expected_Delivery'])) : '-'; ?>
                                                </td>
                                                <td>
                                                    <?php echo $row['Actual_Delivery'] ? date('M d, Y', strtotime($row['Actual_Delivery'])) : '-'; ?>
                                                </td>
                                                <td>
                                                    <?php echo $row['Total_Items']; ?>
                                                </td>
                                                <td>
                                                    <?php echo $row['Total_Quantity']; ?>
                                                </td>
                                                <td><strong>₱
                                                        <?php echo number_format($row['Subtotal'], 2); ?>
                                                    </strong></td>
                                                <td><span class="status-badge status-<?php echo strtolower($row['Status']); ?>">
                                                        <?php echo htmlspecialchars($row['Status']); ?>
                                                    </span>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Payment_Status']); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Ordered_By']); ?>
                                                </td>
                                            </tr>
                                            <?php
                                            break;

                                        case 'x_read':
                                            if ($Role === 'CASHIER') {
                                                $isOnline = strtoupper(trim((string) ($row['is_Online'] ?? 'No'))) === 'YES';
                                                $statusKey = strtolower(str_replace(' ', '-', trim((string) ($row['Status'] ?? ''))));
                                                ?>
                                                <tr>
                                                    <td>
                                                        <div style="font-weight:700; white-space:nowrap;">
                                                            <?php echo htmlspecialchars($row['Transaction_Number']); ?>
                                                        </div>
                                                        <div style="font-size: 0.8em; color: var(--text-secondary);">
                                                            <?php echo htmlspecialchars($row['Sale_Date']); ?>
                                                        </div>
                                                    </td>
                                                    <td><?php echo htmlspecialchars($row['Customer_Name'] ?? 'Walk-in'); ?></td>
                                                    <td><?php echo (int) ($row['Total_Items'] ?? 0); ?>
                                                        item<?php echo (int) ($row['Total_Items'] ?? 0) == 1 ? '' : 's'; ?><?php echo $isOnline ? ' <span class="badge" style="padding:3px 6px; margin-left:6px;">Online</span>' : ' <span class="badge" style="padding:3px 6px; margin-left:6px;">Walk-in</span>'; ?>
                                                    </td>
                                                    <td><strong>₱<?php echo number_format((float) ($row['Total'] ?? 0), 2); ?></strong></td>
                                                    <td class="text-danger">
                                                        -₱<?php echo number_format((float) ($row['Discount_Amount'] ?? 0), 2); ?></td>
                                                    <td>
                                                        <?php echo htmlspecialchars($row['Payment_Method'] ?? '—'); ?>
                                                    </td>
                                                    <td><?php echo htmlspecialchars($row['Cashier'] ?? '—'); ?></td>
                                                    <td><span
                                                            class="status-badge status-<?php echo $statusKey; ?>"><?php echo htmlspecialchars($row['Status']); ?></span>
                                                    </td>
                                                </tr>
                                                <?php
                                            } else {
                                                ?>
                                                <tr>
                                                    <td><strong>#
                                                            <?php echo $row['Drawer_ID']; ?>
                                                        </strong></td>
                                                    <td>
                                                        <?php echo htmlspecialchars($row['First_Name'] . ' ' . $row['Last_Name']); ?>
                                                    </td>
                                                    <td>
                                                        <?php echo date('M d, Y h:i A', strtotime($row['Opened_At'])); ?>
                                                    </td>
                                                    <td>
                                                        <?php echo $row['Closed_At'] ? date('M d, Y h:i A', strtotime($row['Closed_At'])) : '-'; ?>
                                                    </td>
                                                    <td>₱
                                                        <?php echo number_format($row['Opening_Balance'], 2); ?>
                                                    </td>
                                                    <td><strong>₱
                                                            <?php echo number_format($row['Total_Sales'], 2); ?>
                                                        </strong></td>
                                                    <td>
                                                        <?php echo $row['Trans_Count']; ?>
                                                    </td>
                                                    <td>
                                                        <?php echo $row['Items_Count']; ?>
                                                    </td>
                                                    <td><span class="status-badge status-<?php echo strtolower($row['Status']); ?>">
                                                            <?php echo $row['Status']; ?>
                                                        </span>
                                                    </td>
                                                </tr>
                                                <?php
                                            }
                                            break;

                                        case 'z_read':
                                            ?>
                                            <tr>
                                                <td><strong>
                                                        <?php echo date('M d, Y', strtotime($row['Date'])); ?>
                                                    </strong></td>
                                                <td>₱
                                                    <?php echo number_format($row['Total_Sales'], 2); ?>
                                                </td>
                                                <td>₱
                                                    <?php echo number_format($row['Total_VAT'], 2); ?>
                                                </td>
                                                <td>₱
                                                    <?php echo number_format($row['Total_Discounts'], 2); ?>
                                                </td>
                                                <td>₱
                                                    <?php echo number_format($row['Total_Returns'], 2); ?>
                                                </td>
                                                <td><strong>₱
                                                        <?php echo number_format($row['Net_Sales'], 2); ?>
                                                    </strong></td>
                                                <td>
                                                    <?php echo $row['Items_Sold']; ?>
                                                </td>
                                                <td>
                                                    <?php echo $row['Transactions_Count']; ?>
                                                </td>
                                                <td>
                                                    <?php echo $row['Generated_At'] ? date('M d, Y h:i A', strtotime($row['Generated_At'])) : '<em style="color:var(--text-secondary)">Pending</em>'; ?>
                                                </td>
                                            </tr>
                                            <?php
                                            break;

                                        case 'audit_logs':
                                            $eventDateTime = trim((string) ($row['Event_Date'] ?? ''));
                                            $eventDateRawTs = ($eventDateTime !== '') ? strtotime($eventDateTime) : false;
                                            if ($eventDateRawTs === false || $eventDateRawTs <= 0 || (int) date('Y', $eventDateRawTs) < 1000) {
                                                $eventDateFormatted = '';
                                            } else {
                                                $eventDateFormatted = date('M d, Y h:i A', $eventDateRawTs);
                                            }
                                            $eventDateDisplay = $eventDateFormatted !== '' ? $eventDateFormatted : 'Date not recorded';
                                            $activityType = strtoupper(trim($row['Activity_Type'] ?? 'UNKNOWN'));
                                            $userName = htmlspecialchars($row['User_Name'] ?? 'Unknown');
                                            $userRole = $row['User_Role'] ?? '';
                                            $statusValue = trim((string) ($row['Status'] ?? ''));
$transactionNumber = trim((string) ($row['Transaction_Number'] ?? ''));
$activityNum = trim((string) ($row['Activity_Number'] ?? ''));
$rawDetails = trim((string) ($row['Details'] ?? ''));
$sourceTable = $row['Source_Table'] ?? '';
$sourceId = (int) ($row['Source_ID'] ?? 0);
$detailData = $row['details_data'] ?? [];
                                            if ($activityType === 'EXCHANGE' && $rawDetails !== '' && $rawDetails[0] === '{') {
                                                $rawDetails = formatExchangeNote($rawDetails);
                                            }

                                            /*
                                             * Sales rows (online orders and walk-in sales alike) always
                                             * report the fixed category "Sales" as the Activity. The
                                             * specific order state is never the Activity; it belongs in
                                             * Details, next to the transaction number:
                                             *   Online Order #TRANS-20260918-0045 — Payment Verified
                                             *   Walk-in Sale — Completed
                                             * A sale whose event ended Voided/Cancelled is re-typed to
                                             * VOIDED/CANCELLED further up, but it is still a sale, so it
                                             * keeps the "Sales" activity and carries the state in Details.
                                             * The two channel markers below are emitted only by SOURCE 3,
                                             * so they reliably identify those sale rows; order-lifecycle
                                             * actions from system_audit_logs are matched by action name.
                                             */
                                            $salesChannelMarkers = ['Online Order', 'Walk-in Sale'];
                                            $isChannelMarkerRow = in_array($rawDetails, $salesChannelMarkers, true);

                                            // Order-lifecycle actions from system_audit_logs are
                                            // sales events too, so they share the 'Sales' activity.
                                            $isOrderEventRow = array_key_exists($activityType, salesOrderEventActions());

                                            $isSalesRow = $isChannelMarkerRow || $isOrderEventRow;

                                            $salesStatusLabel = static function (string $status): string {
                                                return salesStatusLabel($status);
                                            };

                                            if ($isSalesRow) {
                                                /*
                                                 * Everything below describes THE EVENT, not the sale.
                                                 *
                                                 * An audit row is a historical fact: it was written at a
                                                 * moment, with the transaction number, channel and status
                                                 * that applied then. The sale's current state must never
                                                 * be used to fill in a gap, because doing so silently
                                                 * rewrites history: a Sep 26 "Preparing Order" event
                                                 * would re-render as whatever the order happens to be
                                                 * today, under today's channel, and a status that was
                                                 * never recorded would appear.
                                                 *
                                                 * For order-lifecycle rows (system_audit_logs) the only
                                                 * trusted source is the row's own fields — the
                                                 * description text and the action. The Sale_* columns
                                                 * (Sale_Is_Online, Sale_Status) are live lookups against
                                                 * `sales` and are therefore excluded from this path
                                                 * entirely. For activity rows the row IS the event, and
                                                 * its own Status/is_Online fields are used.
                                                 */
                                                $isOnlineChannel = null;
                                                $saleRef = '';
                                                $rawEventStatus = '';

                                                if ($isOrderEventRow) {
                                                    // system_audit_logs: everything from this row alone.
                                                    // The transaction number is the one embedded in the
                                                    // description by update_order_status.php.
                                                    if (preg_match('/#\s*(TRANS-[0-9A-Za-z\-]+)/i', $rawDetails, $txnMatch)) {
                                                        $saleRef = $txnMatch[1];
                                                    }
                                                    // Channel comes from the action, never from the sale.
                                                    // update_order_status.php writes ONLINE_ORDER_UPDATE for
                                                    // online orders and ORDER_STATUS_UPDATE for in-store
                                                    // ones, and the payment/rider actions are online-only,
                                                    // so those name the channel outright.
                                                    if (in_array(
                                                        $activityType,
                                                        ['ONLINE_ORDER_UPDATE', 'PAYMENT_VERIFIED', 'PAYMENT_REJECTED', 'RIDER_ASSIGNED', 'DELIVERY_RETRY'],
                                                        true
                                                    )) {
                                                        $isOnlineChannel = true;
                                                    } elseif ($activityType === 'ORDER_STATUS_UPDATE') {
                                                        $isOnlineChannel = false;
                                                    } else {
                                                        // ORDER_CANCELLED is written for both channels
                                                        // under one action and its text ("Cancelled
                                                        // order #...") names neither. Leave it
                                                        // unknown rather than labelling it wrongly; the
                                                        // description check below may still resolve it.
                                                        $isOnlineChannel = null;
                                                    }
                                                    // Status comes from the description
                                                    // ("status to 'X'"), or, for PAYMENT_VERIFIED, from
                                                    // the action. An unrecognised event yields '' and is
                                                    // simply shown without a status rather than guessing.
                                                    $rawEventStatus = salesOrderEventStatus($activityType, $rawDetails);
                                                } else {
                                                    // activity rows: the row itself is the event.
                                                    $isOnlineChannel = ($rawDetails === 'Online Order');
                                                    $saleRef = $transactionNumber;
                                                    $rawEventStatus = $salesStatusLabel($statusValue);
                                                }

                                                if ($isOnlineChannel === null && stripos($rawDetails, 'online order') !== false) {
                                                    $isOnlineChannel = true;
                                                }

                                                // null after the description check means the stored
                                                // record genuinely does not say which channel this
                                                // event belonged to, so no channel is shown.
                                                $orderTypeLabel = $isOnlineChannel === null
                                                    ? 'Order'
                                                    : ($isOnlineChannel ? 'Online Order' : 'Walk-in Sale');

                                                $detailsParts = [$orderTypeLabel];
                                                if ($saleRef !== '') {
                                                    $detailsParts[0] = $orderTypeLabel . ' #' . $saleRef;
                                                }

                                                // Walk-in rows still get the channel correction (an
                                                // online-only status must never be shown on an in-store
                                                // sale), but the status passed in is the event's own —
                                                // never a live sale lookup.
                                                $eventStatusText = salesChannelStatusLabel(
                                                    $rawEventStatus,
                                                    $isOnlineChannel,
                                                    ''
                                                );

                                                // The View modal's Status column shows the transaction's
                                                // real status, not the per-event state.
                                                $saleStatusText = $salesStatusLabel($row['Sale_Status'] ?? '');

                                                // Money breakdown for the same details table. Discount is
                                                // the real deduction (Subtotal - Total) because the stored
                                                // sales.Discount only records a manual discount and stays
                                                // 0.00 when a promo or points reduced the total.
                                                $saleSubtotal = ($row['Sale_Subtotal'] ?? null);
                                                $saleTotal = ($row['Sale_Total'] ?? null);
                                                if ($saleSubtotal !== null && $saleTotal !== null) {
                                                    $saleSubtotal = (float) $saleSubtotal;
                                                    $saleTotal = (float) $saleTotal;
                                                    $saleDiscount = round($saleSubtotal - $saleTotal, 2);
                                                } else {
                                                    $saleSubtotal = $saleTotal = $saleDiscount = null;
                                                }

                                                // Promo lines for the same details table. Resolving the
                                                // products costs two lookups, so the result is cached
                                                // per sale: one event row and its later status
                                                // changes all resolve once.
                                                $salePromoLines = [];
                                                $promoJson = (string) ($row['Sale_Promo_Breakdown'] ?? '');
                                                if (trim($promoJson) !== '') {
                                                    static $promoCache = [];
                                                    $promoKey = ((int) ($row['Sale_ID'] ?? 0)) . '|' . $promoJson;
                                                    if (!array_key_exists($promoKey, $promoCache)) {
                                                        $promoCache[$promoKey] = salesPromoLines($conn, (int) ($row['Sale_ID'] ?? 0), $promoJson);
                                                    }
                                                    $salePromoLines = $promoCache[$promoKey];
                                                }

                                                if ($eventStatusText !== '') {
                                                    $detailsParts[] = $eventStatusText;
                                                }
                                                $details = htmlspecialchars(implode(' — ', $detailsParts));
                                            } else {
                                                $orderTypeLabel = '';
                                                $saleStatusText = '';
                                                $saleSubtotal = $saleTotal = $saleDiscount = null;
                                                $salePromoLines = [];
                                                if (in_array($activityType, ['PURCHASE ORDER', 'PURCHASE'], true)) {
                                                    $poNumber = $transactionNumber !== '' ? $transactionNumber : $activityNum;
                                                    $itemCount = count($detailData);
                                                    $details = htmlspecialchars('PO ' . $poNumber . ($itemCount ? ' · ' . $itemCount . ' product(s)' : ''));
                                                } elseif ($activityType === 'RTV' && !empty($detailData)) {
                                                    $rtvItem = $detailData[0];
                                                    foreach ($detailData as $candidate) {
                                                        if ((int) ($candidate['RTV_ID'] ?? 0) === $sourceId) {
                                                            $rtvItem = $candidate;
                                                            break;
                                                        }
                                                    }
                                                    $rtvParts = [$transactionNumber !== '' ? $transactionNumber : 'RTV'];
                                                    if (!empty($rtvItem['PO_Number'])) {
                                                        $rtvParts[] = 'PO ' . $rtvItem['PO_Number'];
                                                    }
                                                    $productLabel = trim(($rtvItem['Brand'] ?? '') . ' ' . ($rtvItem['Product_Name'] ?? ''));
                                                    $variantLabel = trim(implode(' / ', array_filter([
                                                        trim(($rtvItem['Size'] ?? '') . ' ' . ($rtvItem['Size_Unit'] ?? '')),
                                                        trim((string) ($rtvItem['Color_Name'] ?? '')),
                                                    ])));
                                                    if ($productLabel !== '') {
                                                        $rtvParts[] = $productLabel . ($variantLabel !== '' ? ' (' . $variantLabel . ')' : '');
                                                    }
                                                    if (isset($rtvItem['Quantity'])) {
                                                        $rtvParts[] = 'Qty ' . $rtvItem['Quantity'];
                                                    }
                                                    if (!empty($rtvItem['Return_Reason'])) {
                                                        $rtvParts[] = 'Reason: ' . $rtvItem['Return_Reason'];
                                                    }
                                                    $details = htmlspecialchars(implode(' · ', $rtvParts));
                                                } else {
                                                    $details = htmlspecialchars($rawDetails);
                                                }
                                            }

                                            // The View modal number: Sales keep their Transaction Number, Purchase
                                            // orders show the PO number, RTV rows show the RTV number, the other
                                            // activity types show their Activity Number, and categories that have
                                            // none (auth/audit events) omit the field entirely.
                                            if ($activityType === 'SALE') {
                                                $modalNumLabel = 'Transaction Number';
                                                $modalNumValue = $transactionNumber !== '' ? $transactionNumber : $activityNum;
                                            } elseif (in_array($activityType, ['PURCHASE ORDER', 'PURCHASE'], true)) {
                                                $modalNumLabel = 'Activity Number';
                                                $modalNumValue = $transactionNumber !== '' ? $transactionNumber : $activityNum;
                                            } elseif (in_array($activityType, ['RTV', 'RETURN_SUPPLIER'], true)) {
                                                $rtvNumber = $transactionNumber;
                                                if ($rtvNumber === '' && preg_match('/RTV[-\s]*#?\s*(\d+)/i', ' ' . $rawDetails . ' ', $rtvNumMatch)) {
                                                    $rtvNumber = 'RTV-' . str_pad((string) $rtvNumMatch[1], 4, '0', STR_PAD_LEFT);
                                                }
                                                $modalNumLabel = 'Activity Number';
                                                $modalNumValue = $rtvNumber !== '' ? $rtvNumber : $activityNum;
                                            } elseif ($activityNum !== '') {
                                                $modalNumLabel = 'Activity Number';
                                                $modalNumValue = $activityNum;
                                            } else {
                                                $modalNumLabel = '';
                                                $modalNumValue = '';
                                            }

                                            // Data stored as a damage ADJUSTMENT when stock is deducted; an info
                                            // edit (no stock movement) is logged as '[INFO UPDATE]', so show that
                                            // as 'EDIT PRODUCT' instead of 'DAMAGED'.
                                            if ($isSalesRow) {
                                                // Fixed category for every sale, whatever state it reached.
                                                $activityLabel = 'Sales';
                                            } elseif ($activityType === 'ADJUSTMENT' && stripos((string) ($row['Details'] ?? ''), '[CANCELLED ORDER RESTORE]') !== false) {
                                                $activityLabel = 'Cancelled Restore';
                                            } elseif ($activityType === 'ADJUSTMENT' && stripos((string) ($row['Details'] ?? ''), '[INFO UPDATE]') !== false) {
                                                $activityLabel = 'SUPPLIER UPDATE';
                                            } else {
                                                $activityLabel = match ($activityType) {
                                                'LOGIN' => 'Logged In',
                                                'LOGIN_FAILED' => 'Failed Login',
                                                'ACCOUNT_LOCKED' => 'Account Locked',
                                                'LOGIN_BLOCKED' => 'Login Blocked',
                                                'LOGIN_ATTEMPTS_RESET' => 'Attempts Reset',
                                                'LOGOUT' => 'Logged Out',
                                                'PASSWORD_CHANGE' => 'Change Password',
                                                'FORGOT_PASSWORD' => 'Forgot Password',
                                                'SOD' => 'Start of Day Audit',
                                                'EOD' => 'End of Day Audit',
                                                'SALE' => 'Sales',
                                                'EXCHANGE' => 'Exchange Processed',
                                                'RETURN', 'RETURNED' => 'Return Processed',
                                                'PURCHASE ORDER' => 'Purchase Order Created',
                                                'ADJUSTMENT' => 'DAMAGED',
                                                'STOCK ADDITION' => 'Stock Addition',
                                                'ADD PRODUCT' => 'Add Product',
                                                'STOCK DISCREPANCY' => 'Stock Discrepancy',
                                                'RETURN_SUPPLIER' => 'Return to Vendor',
                                                'VOID', 'VOIDED' => 'Transaction Voided',
                                                'CANCELLED' => 'Order Cancelled',
                                                'RTV' => 'Return to Vendor',
                                                'CART CLEAR' => 'Cart Cleared',
                                                'CART REMOVE' => 'Item Removed',
                                                'CART REDUCE' => 'Quantity Reduced',
                                                'CART LOG' => 'Cart Action',
                                                default => ucwords(strtolower(str_replace('_', ' ', $activityType))),
                                            };
                                            }

                                            // RTV records carry their own status (PENDING / APPROVED / REJECTED /
                                            // RETURNED), while the supplier-return ledger row may still read as
                                            // COMPLETED — surface the actual RTV status instead.
                                            $rtvStatusMap = [
                                                'PENDING' => 'Pending',
                                                'RIDER_ASSIGNED' => 'Rider Assigned',
                                                'APPROVED' => 'Approved',
                                                'REJECTED' => 'Rejected',
                                                'RETURNED' => 'Returned',
                                                'COMPLETED' => 'Completed',
                                            ];
                                            if (in_array($activityType, ['RETURN_SUPPLIER', 'RTV'], true) &&
                                                preg_match('/RTV[-\s]*#?\s*(\d+)/i', $rawDetails . ' ' . $transactionNumber, $rtvIdMatch)) {
                                                try {
                                                    $rtvStmt = $conn->prepare("SELECT Status FROM rtv_records WHERE rtv_id = ? LIMIT 1");
                                                    $rtvStmt->execute([(int) $rtvIdMatch[1]]);
                                                    $rtvActual = $rtvStmt->fetchColumn();
                                                    if ($rtvActual !== false && trim((string) $rtvActual) !== '') {
                                                        $statusValue = trim((string) $rtvActual);
                                                    }
                                                } catch (Exception $e) {
                                                }
                                            }
                                            $statusLabel = $statusValue !== ''
                                                ? htmlspecialchars($rtvStatusMap[$statusValue] ?? ucwords(strtolower(str_replace('_', ' ', $statusValue))))
                                                : '';

                                            // Badge color (dark backgrounds for contrast)
                                            $actBadgeBg = match ($activityType) {
                                                'LOGIN' => '#14532d',
                                                'LOGIN_FAILED' => '#991b1b',
                                                'ACCOUNT_LOCKED' => '#7f1d1d',
                                                'LOGIN_BLOCKED' => '#7f1d1d',
                                                'LOGIN_ATTEMPTS_RESET' => '#1f2937',
                                                'LOGOUT' => '#374151',
                                                'PASSWORD_CHANGE' => '#92400e',
                                                'FORGOT_PASSWORD' => '#991b1b',
                                                'SOD' => '#1e40af',
                                                'EOD' => '#4c1d95',
                                                'SALE' => '#065f46',
                                                'EXCHANGE' => '#6b21a8',
                                                'RETURN', 'RETURNED' => '#b45309',
                                                'PURCHASE ORDER' => '#1e40af',
                                                'ADJUSTMENT' => '#b45309',
                                                'STOCK ADDITION' => '#b45309',
                                                'ADD PRODUCT' => '#b45309',
                                                'STOCK DISCREPANCY' => '#1d4ed8',
                                                'RETURN_SUPPLIER' => '#7f1d1d',
                                                'VOID', 'VOIDED' => '#991b1b',
                                                'CANCELLED' => '#be123c',
                                                'RTV' => '#7f1d1d',
                                                'CART CLEAR' => '#9f1239',
                                                'CART REMOVE' => '#b45309',
                                                'CART REDUCE' => '#a16207',
                                                'CART LOG' => '#374151',
                                                default => '#374151',
                                            };
                                            $actIcon = match ($activityType) {
                                                'LOGIN' => 'fa-right-to-bracket',
                                                'LOGIN_FAILED' => 'fa-user-lock',
                                                'ACCOUNT_LOCKED' => 'fa-lock',
                                                'LOGIN_BLOCKED' => 'fa-ban',
                                                'LOGIN_ATTEMPTS_RESET' => 'fa-key',
                                                'LOGOUT' => 'fa-right-from-bracket',
                                                'PASSWORD_CHANGE' => 'fa-key',
                                                'FORGOT_PASSWORD' => 'fa-unlock',
                                                'SOD' => 'fa-sun',
                                                'EOD' => 'fa-moon',
                                                'SALE' => 'fa-receipt',
                                                'EXCHANGE' => 'fa-right-left',
                                                'RETURN', 'RETURNED' => 'fa-rotate-left',
                                                'PURCHASE ORDER' => 'fa-truck',
                                                'ADJUSTMENT' => 'fa-boxes-stacked',
                                                'STOCK ADDITION' => 'fa-boxes-stacked',
                                                'ADD PRODUCT' => 'fa-boxes-stacked',
                                                'STOCK DISCREPANCY' => 'fa-clipboard-check',
                                                'RETURN_SUPPLIER' => 'fa-truck-arrow-right',
                                                'VOID', 'VOIDED' => 'fa-ban',
                                                'CANCELLED' => 'fa-circle-xmark',
                                                'RTV' => 'fa-truck-arrow-right',
                                                'CART CLEAR' => 'fa-cart-xmark',
                                                'CART REMOVE' => 'fa-cart-minus',
                                                'CART REDUCE' => 'fa-minus',
                                                'CART LOG' => 'fa-cart-shopping',
                                                default => 'fa-circle-info',
                                            };

                                            $actClass = match ($activityType) {
                                                'LOGIN', 'SOD' => 'act-auth',
                                                'SALE', 'CART LOG' => 'act-sales',
                                                'EXCHANGE', 'EOD' => 'act-purple',
                                                'LOGIN_FAILED', 'ACCOUNT_LOCKED', 'LOGIN_BLOCKED', 'FORGOT_PASSWORD', 'RETURN_SUPPLIER', 'VOID', 'VOIDED', 'CANCELLED', 'RTV', 'CART CLEAR' => 'act-danger',
                                                'PASSWORD_CHANGE', 'RETURN', 'RETURNED', 'ADJUSTMENT', 'STOCK ADDITION', 'ADD PRODUCT', 'CART REMOVE', 'CART REDUCE' => 'act-warning',
                                                'PURCHASE ORDER', 'STOCK DISCREPANCY' => 'act-info',
                                                default => 'act-neutral',
                                            };

                                            // A sale re-typed to VOIDED/CANCELLED now reports the
                                            // "Sales" activity, so keep the sales badge/icon rather
                                            // than the void/cancel one.
                                            if ($isSalesRow) {
                                                $actClass = 'act-sales';
                                                $actBadgeBg = '#065f46';
                                                $actIcon = 'fa-receipt';
                                            }

                                            // Role badge
                                            $roleLabel = match (strtoupper($userRole)) {
                                                'ADMIN' => 'Admin',
                                                'CASHIER' => 'Cashier',
                                                'INVENTORY_STAFF' => 'Staff',
                                                default => htmlspecialchars($userRole),
                                            };
                                            $roleBadgeClass = match (strtoupper($userRole)) {
                                                'ADMIN' => 'status-admin',
                                                'CASHIER' => 'status-cashier',
                                                'INVENTORY_STAFF' => 'status-staff',
                                                default => 'status-pending',
                                            };
                                            ?>
                                            <tr>
                                                <td style="white-space:nowrap;"><strong><?php echo $eventDateDisplay; ?></strong></td>
                                                <td><?php echo $userName; ?></td>
                                                <td><span class="status-badge <?php echo $roleBadgeClass; ?>"><?php echo $roleLabel; ?></span></td>
                                                <td>
                                                    <span class="audit-activity-badge <?php echo $actClass; ?>">
                                                        <i class="fas <?php echo $actIcon; ?>"></i>
                                                        <?php echo $activityLabel; ?>
                                                    </span>
                                                </td>
                                                <td style="max-width:360px; word-wrap:break-word; font-size:0.82rem; color:var(--text-secondary);"><?php echo $details; ?></td>
                                                <td class="no-print">
                                                    <div class="action-buttons" style="display:flex; gap:6px; align-items:center;">
                                                        <button type="button" class="btn btn-sm btn-info"
                                                            onclick='viewAuditLogEvent(<?php echo htmlspecialchars(json_encode([
                                                                'date' => $eventDateFormatted !== '' ? $eventDateFormatted : 'Date not recorded',
                                                                'user' => $userName,
                                                                'role' => $roleLabel,
                                                                'activity' => $activityLabel,
                                                                'details' => $details,
                                                                'status' => $statusLabel,
                                                                // Sales rows only: the channel and the transaction's real
                                                                // status, so the modal's single table can show them
                                                                // without a second details section.
                                                                'order_type' => $orderTypeLabel,
                                                                'sale_status' => $saleStatusText,
                                                                // Sales rows only: the transaction's money breakdown.
                                                                // Discount is the real deduction (Subtotal - Total).
                                                                'sale_subtotal' => $saleSubtotal,
                                                                'sale_discount' => $saleDiscount,
                                                                'sale_total' => $saleTotal,
                                                                // Sales rows only: promo lines, or NONE when
                                                                // the sale had no promo applied.
                                                                'sale_promo' => $salePromoLines,
                                                                'transaction_number' => $modalNumValue !== '' ? htmlspecialchars($modalNumValue) : '',
                                                                'number_label' => $modalNumLabel,
                                                                'source_table' => $sourceTable,
                                                                'source_id' => $sourceId,
                                                                'items' => $detailData,
                                                                'inventory_item_type' => $sourceTable === 'rtv_records'
                                                                    ? 'rtv'
                                                                    : (in_array($activityType, ['PURCHASE ORDER', 'PURCHASE'], true) ? 'purchase_order' : ''),
                                                                // Sales rows carry the sale key so the View modal can
                                                                // load the full transaction plus its order/status history.
                                                                'sale_id' => ($isSalesRow && in_array($sourceTable, ['activity', 'system_audit_logs'], true))
                                                                    ? (int) ($row['Sale_ID'] ?? 0) : 0,
                                                            ]), ENT_QUOTES); ?>)'
                                                            title="View Details"><svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M607.5-372.5Q660-425 660-500t-52.5-127.5Q555-680 480-680t-127.5 52.5Q300-575 300-500t52.5 127.5Q405-320 480-320t127.5-52.5Zm-204-51Q372-455 372-500t31.5-76.5Q435-608 480-608t76.5 31.5Q588-545 588-500t-31.5 76.5Q525-392 480-392t-76.5-31.5ZM214-281.5Q94-363 40-500q54-137 174-218.5T480-800q146 0 266 81.5T920-500q-54 137-174 218.5T480-200q-146 0-266-81.5ZM480-500Zm207.5 160.5Q782-399 832-500q-50-101-144.5-160.5T480-720q-113 0-207.5 59.5T128-500q50 101 144.5 160.5T480-280q113 0 207.5-59.5Z"/></svg></button>
                                                    </div>
                                                </td>
                                            </tr>
                                            <?php
                                            break;

                                        case 'daily_audit':
                                            $auditDateStr = $row['Audit_Date'] ?? '';
                                            $auditDateDisplay = $auditDateStr !== '' ? date('M d, Y', strtotime($auditDateStr)) : 'N/A';
                                            $initiatorName = trim($row['Initiator'] ?? '');
                                            if ($initiatorName === '')
                                                $initiatorName = 'Unknown User';
                                            $totalItems = (int) ($row['Total_Items'] ?? 0);
                                            $totalVariance = (float) ($row['Total_Variance'] ?? 0);
                                            $sodStatus = $row['SOD_Status'] ?? null;
                                            $eodStatus = $row['EOD_Status'] ?? null;
                                            $sodAuditId = (int) ($row['SOD_Audit_ID'] ?? 0);
                                            $eodAuditId = (int) ($row['EOD_Audit_ID'] ?? 0);
                                            $viewAuditId = $eodAuditId > 0 ? $eodAuditId : $sodAuditId;

                                            $totalVarianceClass = $totalVariance == 0 ? 'variance-zero' : ($totalVariance > 0 ? 'variance-pos' : 'variance-neg');
                                            ?>
                                            <tr>
                                                <td><strong><?php echo htmlspecialchars($auditDateDisplay); ?></strong></td>
                                                <td><?php echo htmlspecialchars($initiatorName); ?></td>
                                                <td style="text-align:center;"><span class="status-badge status-staff"><?php echo $totalItems; ?></span></td>
                                                <td style="text-align:center;">
                                                    <span class="variance-badge <?php echo $totalVarianceClass; ?>" style="font-weight:700;">
                                                        <?php echo number_format($totalVariance); ?>
                                                    </span>
                                                </td>
                                                <td class="no-print" style="text-align:center;">
                                                    <div class="action-buttons" style="display:flex; gap:6px; align-items:center; justify-content:center;">
                                                        <button type="button" class="btn btn-sm btn-info"
                                                            onclick='viewDailyAuditDetails(<?php echo $viewAuditId; ?>, <?php echo htmlspecialchars(json_encode($auditDateDisplay), ENT_QUOTES); ?>)'
                                                            title="View Details"><i class="fas fa-eye"></i></button>
                                                    </div>
                                                </td>
                                            </tr>
                                            <?php
                                            break;

                                        case 'stock_performance':
                                            $vId = (int) ($row['Variant_ID'] ?? 0);
                                            $movements = $row['Movements'] ?? [];
                                            $movementCount = count($movements);
                                            $sizeStr = trim(($row['Size'] ?? '') . ' ' . ($row['Size_Unit'] ?? ''));
                                            if ($sizeStr === '')
                                                $sizeStr = 'N/A';
                                            $colorStr = $row['Color_Name'] ?? 'N/A';
                                            $currentStock = (int) ($row['Current_Stock'] ?? 0);
                                            $unitsSold = (int) ($row['Units_Sold'] ?? 0);
                                            $totalInflow = (int) ($row['Total_Inflow'] ?? 0);
                                            $totalOutflow = (int) ($row['Total_Outflow'] ?? 0);
                                            $brand = $row['Brand'] ?? 'N/A';
                                            $productName = $row['Product_Name'] ?? 'N/A';
                                            $sku = $row['SKU'] ?? 'N/A';
                                            $healthStatus = $row['Health_Status'] ?? 'Healthy';

                                            $healthBadgeStyle = 'background:transparent; color:#3498db; font-weight:700;';
                                            $healthIcon = 'fa-check';
                                            if ($healthStatus === 'Fast Moving') {
                                                $healthBadgeStyle = 'background:transparent; color:#27ae60; font-weight:700;';
                                                $healthIcon = 'fa-bolt';
                                            } elseif ($healthStatus === 'Slow Moving') {
                                                $healthBadgeStyle = 'background:transparent; color:#e67e22; font-weight:700;';
                                                $healthIcon = 'fa-arrow-trend-down';
                                            } elseif ($healthStatus === 'Out of Stock') {
                                                $healthBadgeStyle = 'background:transparent; color:#e74c3c; font-weight:700;';
                                                $healthIcon = 'fa-triangle-exclamation';
                                            }

                                            $itemJsonData = [
                                                'brand' => $brand,
                                                'product_name' => $productName,
                                                'sku' => $sku,
                                                'size' => $sizeStr,
                                                'color' => $colorStr,
                                                'category' => $row['Category_Name'] ?? 'N/A',
                                                'current_stock' => $currentStock,
                                                'units_sold' => $unitsSold,
                                                'sell_through_rate' => $row['Sell_Through_Rate'] ?? 0,
                                                'total_inflow' => $totalInflow,
                                                'total_outflow' => $totalOutflow,
                                                'health_status' => $healthStatus,
                                                'movements' => $movements
                                            ];
                                            ?>
                                            <!-- COMPACT INVENTORY HEALTH ROW -->
                                            <tr class="parent-entry-row" id="parent-row-<?php echo $vId; ?>">
                                                <td>
                                                    <div style="display:flex; align-items:center; gap:6px;">
                                                        <span class="parent-badge-tag"><?php echo htmlspecialchars($brand); ?></span>
                                                        <strong style="color:var(--text-primary); font-size:0.86rem;">
                                                            <?php echo htmlspecialchars($productName); ?>
                                                        </strong>
                                                    </div>
                                                </td>
                                                <td>
                                                    <code
                                                        style="font-weight:600; font-size:0.8rem; color:var(--text-secondary);"><?php echo htmlspecialchars($sku); ?></code>
                                                </td>
                                                <td style="font-size:0.82rem;">
                                                    <?php echo htmlspecialchars($sizeStr); ?> / <?php echo htmlspecialchars($colorStr); ?>
                                                </td>
                                                <td
                                                    style="text-align:center; font-size:0.85rem; font-weight:600; color:var(--text-primary);">
                                                    <?php echo number_format($currentStock); ?>
                                                </td>
                                                <td style="text-align:center; font-size:0.82rem; font-weight:600;">
                                                    <?php echo number_format($unitsSold); ?>
                                                </td>
                                                <td
                                                    style="text-align:center; font-size:0.82rem; font-weight:700; color:var(--text-primary);">
                                                    <?php echo number_format((float) ($row['Sell_Through_Rate'] ?? 0), 1); ?>%
                                                </td>
                                                <td style="text-align:center;">
                                                    <span style="<?php echo $healthBadgeStyle; ?> font-size:0.78rem;">
                                                        <?php echo htmlspecialchars($healthStatus); ?>
                                                    </span>
                                                </td>
                                                <td class="no-print" style="text-align:center;">
                                                    <button type="button" class="btn btn-sm btn-info inventory-health-view-btn"
                                                        data-inventory-movement="<?php echo htmlspecialchars(json_encode($itemJsonData, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8'); ?>"
                                                        style="height:28px; padding:0 10px; font-size:11px; font-weight:600; display:inline-flex; align-items:center; gap:5px; border-radius:6px; border:none; cursor:pointer;">
                                                        <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M607.5-372.5Q660-425 660-500t-52.5-127.5Q555-680 480-680t-127.5 52.5Q300-575 300-500t52.5 127.5Q405-320 480-320t127.5-52.5Zm-204-51Q372-455 372-500t31.5-76.5Q435-608 480-608t76.5 31.5Q588-545 588-500t-31.5 76.5Q525-392 480-392t-76.5-31.5ZM214-281.5Q94-363 40-500q54-137 174-218.5T480-800q146 0 266 81.5T920-500q-54 137-174 218.5T480-200q-146 0-266-81.5ZM480-500Zm207.5 160.5Q782-399 832-500q-50-101-144.5-160.5T480-720q-113 0-207.5 59.5T128-500q50 101 144.5 160.5T480-280q113 0 207.5-59.5Z"/></svg> View
                                                    </button>
                                                </td>
                                            </tr>
                                            <?php
                                            break;

                                        case 'receiving_history':
                                            ?>
                                            <tr>
                                                <td>
                                                    <?php echo date('M d, Y', strtotime($row['Transaction_Date'])); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Transaction_Number']); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['PO_Number'] ?? '-'); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Brand']); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['Product_Name']); ?>
                                                </td>
                                                <td>
                                                    <?php echo htmlspecialchars($row['SKU']); ?>
                                                </td>
                                                <td>
                                                    <?php echo $row['Received_Qty']; ?>
                                                </td>
                                                <td>₱
                                                    <?php echo number_format($row['Cost_Price'], 2); ?>
                                                </td>
                                                <td><strong>₱
                                                        <?php echo number_format($row['Subtotal'], 2); ?>
                                                    </strong></td>
                                            </tr>
                                            <?php
                                            break;

                                        case 'stock_movement':
                                            if (($sm_view ?? 'movement') === 'catalog') {
                                                ?>
                                                <tr>
                                                    <td>
                                                        <?php echo htmlspecialchars($row['Brand']); ?>
                                                    </td>
                                                    <td><strong>
                                                            <?php echo htmlspecialchars($row['Product_Name']); ?>
                                                        </strong></td>
                                                    <td>
                                                        <?php echo htmlspecialchars($row['Category_Name']); ?>
                                                    </td>
                                                    <td><span class="badge">
                                                            <?php echo $row['Variant_Count']; ?> Variants
                                                        </span></td>
                                                    <td>
                                                        <span
                                                            class="badge <?php echo $row['Total_Stock'] <= 2 ? 'variance-neg' : 'variance-pos'; ?>"
                                                            style="color:white; padding: 4px 8px; border-radius: 4px;">
                                                            <?php echo $row['Total_Stock']; ?> in stock
                                                        </span>
                                                    </td>
                                                    <td class="no-print" style="text-align:center;">
                                                        <div class="action-buttons" style="display:flex; justify-content:center;">
                                                            <button class="btn btn-sm btn-secondary view-variants-btn"
                                                                onclick="viewVariants(<?php echo $row['Product_ID']; ?>)" title="View Variants">
                                                                <i class="fas fa-eye"></i>
                                                            </button>
                                                        </div>
                                                    </td>
                                                </tr>
                                                <?php
                                                break;
                                            }
                                            $vId = (int) ($row['Variant_ID'] ?? 0);
                                            $movements = $row['Movements'] ?? [];
                                            $movementCount = count($movements);
                                            $sizeStr = trim(($row['Size'] ?? '') . ' ' . ($row['Size_Unit'] ?? ''));
                                            if ($sizeStr === '')
                                                $sizeStr = 'N/A';
                                            $colorStr = $row['Color_Name'] ?? 'N/A';
                                            $currentStock = (int) ($row['Current_Stock'] ?? 0);
                                            $totalInflow = (int) ($row['Total_Inflow'] ?? 0);
                                            $totalOutflow = (int) ($row['Total_Outflow'] ?? 0);
                                            $brand = $row['Brand'] ?? 'N/A';
                                            $productName = $row['Product_Name'] ?? 'N/A';
                                            $sku = $row['SKU'] ?? 'N/A';
                                            ?>
                                            <!-- PARENT ENTRY: PRODUCT / PRODUCT VARIANT -->
                                            <tr class="parent-entry-row" id="parent-row-<?php echo $vId; ?>">
                                                <!-- Col 1: Toggle expand button -->
                                                <td class="no-print" style="text-align:center; padding:6px 4px !important; width:36px;">
                                                        <button type="button" class="parent-toggle-btn collapsed"
                                                            onclick="toggleParentChildRows(<?php echo $vId; ?>, this)"
                                                            style="padding:3px 7px; font-size:0.72rem; min-width:30px;"><i class="fas fa-chevron-right"></i></button>
                                                </td>
                                                <!-- Col 2: Product / Brand + Movements count -->
                                                <td>
                                                    <div style="display:flex; align-items:center; gap:7px; flex-wrap:wrap;">
                                                        <span class="parent-badge-tag"><?php echo htmlspecialchars($brand); ?></span>
                                                        <span
                                                            style="font-weight:700; font-size:0.88rem; color:var(--text-primary);"><?php echo htmlspecialchars($productName); ?></span>
                                                        <span
                                                            style="font-size:0.75rem; color:var(--text-muted);">
                                                            · <?php echo $movementCount; ?>
                                                            Movement<?php echo $movementCount === 1 ? '' : 's'; ?>
                                                        </span>
                                                    </div>
                                                </td>
                                                <!-- Col 3: SKU -->
                                                <td>
                                                    <code
                                                        style="font-weight:600; font-size:0.8rem; color:var(--text-secondary);"><?php echo htmlspecialchars($sku); ?></code>
                                                </td>
                                                <!-- Col 4: Size & Color -->
                                                <td style="font-size:0.82rem;"><?php echo htmlspecialchars($sizeStr); ?> /
                                                    <?php echo htmlspecialchars($colorStr); ?>
                                                </td>
                                                <!-- Col 5: Current Stock -->
                                                <td
                                                    style="text-align:center; font-size:0.85rem; font-weight:600; color:var(--text-primary);">
                                                    <?php echo number_format($currentStock); ?>
                                                </td>
                                                <!-- Col 6: Inflow -->
                                                <td style="text-align:center; color:#27ae60; font-weight:700; font-size:0.88rem;">
                                                    +<?php echo number_format($totalInflow); ?></td>
                                                <!-- Col 7: Outflow -->
                                                <td style="text-align:center; color:#e74c3c; font-weight:700; font-size:0.88rem;">
                                                    -<?php echo number_format($totalOutflow); ?></td>
                                            </tr>

                                            <!-- STOCK MOVEMENT ENTRIES -->
                                            <?php if ($movementCount > 0): ?>
                                                <!-- Section header (replaces the repeating "CHILD" tag) -->
                                                <tr class="child-movement-row child-movement-header child-of-<?php echo $vId; ?>">
                                                    <td class="no-print" style="border-right:2px solid rgba(214,60,47,0.3);"></td>
                                                    <td colspan="6" style="padding:9px 10px 3px 16px !important;">
                                                        <div style="display:inline-flex; align-items:center; gap:8px;">
                                                            <span style="font-size:0.74rem; font-weight:800; letter-spacing:0.07em; text-transform:uppercase; color:var(--text-primary);">Stock Movements</span>
                                                            <span class="no-print" style="font-size:0.68rem; color:var(--text-muted);">
                                                                <?php echo $movementCount; ?> record<?php echo $movementCount === 1 ? '' : 's'; ?> — SKU <?php echo htmlspecialchars($sku); ?>
                                                            </span>
                                                        </div>
                                                    </td>
                                                </tr>
                                                <tr class="child-movement-row child-movement-header child-of-<?php echo $vId; ?>">
                                                    <td class="no-print" style="border-right:2px solid rgba(214,60,47,0.3);"></td>
                                                    <td style="padding:2px 10px 4px 16px !important; font-size:0.66rem; font-weight:700; text-transform:uppercase; letter-spacing:0.04em; color:var(--text-muted);">Date / Activity / Reference</td>
                                                    <td style="padding:2px 10px 4px !important; font-size:0.66rem; font-weight:700; text-transform:uppercase; letter-spacing:0.04em; color:var(--text-muted);">Processed By</td>
                                                    <td style="padding:2px 10px 4px !important; font-size:0.66rem; font-weight:700; text-transform:uppercase; letter-spacing:0.04em; color:var(--text-muted);">Notes / Reason</td>
                                                    <td style="padding:2px 10px 4px !important; font-size:0.66rem; font-weight:700; text-transform:uppercase; letter-spacing:0.04em; color:var(--text-muted); text-align:center;">Stock (Prev &rarr; New)</td>
                                                    <td colspan="2" style="padding:2px 10px 4px !important; font-size:0.66rem; font-weight:700; text-transform:uppercase; letter-spacing:0.04em; color:var(--text-muted); text-align:center;">Qty Change</td>
                                                </tr>
                                                <?php foreach ($movements as $mvIndex => $mv): ?>
                                                    <?php
                                                    $mvType = strtoupper(trim($mv['Activity_Type'] ?? ''));
                                                    $mvQty = (int) ($mv['Quantity'] ?? 0);
                                                    $mvDate = $mv['Entry_Date'] ? date('M d, Y', strtotime($mv['Entry_Date'])) : '—';
                                                    $mvRef = $mv['Reference_Number'] ?? '—';
                                                    $mvPrev = $mv['Previous_Stock'];
                                                    $mvNew = $mv['New_Stock'];
                                                    $mvBy = $mv['Processed_By'] ?? 'System';
$mvNotes = trim($mv['Notes'] ?? '');
                    if ($mvNotes === '')
                        $mvNotes = '—';
                    $mvDisplayType = $mvType;
                    if ($mvType === 'ADJUSTMENT') {
                        if (stripos((string) ($mv['Notes'] ?? ''), '[CANCELLED ORDER RESTORE]') !== false) {
                            $mvDisplayType = 'CANCELLED RESTORE';
                        } elseif (stripos((string) ($mv['Notes'] ?? ''), '[INFO UPDATE]') !== false) {
                            $mvDisplayType = 'SUPPLIER UPDATE';
                        } else {
                            $mvDisplayType = 'DAMAGED';
                        }
                    }
                    // Display-only: tag non-finalized RTVs so the -4 style rows
                    // are not mistaken for counted outflows (they are excluded
                    // from IN/OUT totals below until APPROVED/RETURNED/COMPLETED).
                    $mvExcludedRtv = ($mvType === 'RTV' && !in_array(strtoupper(trim($mv['Status'] ?? '')), ['APPROVED', 'RETURNED', 'COMPLETED'], true));
                    // Highlight awaiting-payment sales with their live status
                    // (e.g. SALE (PAYMENT VERIFICATION)) so the deducted-but-
                    // uncounted row is visible instead of missing.
                    $mvExcludedSale = ($mvType === 'SALE' && in_array(strtoupper(trim($mv['Status'] ?? '')), ['PAYMENT VERIFICATION', 'RE-UPLOAD PROOF OF PAYMENT'], true));
                    if ($mvExcludedSale) {
                        $mvDisplayType .= ' (' . strtoupper(trim($mv['Status'])) . ')';
                    }
                    if ($mvType === 'RTV' && !empty($mv['Status'])) {
                        $mvDisplayType .= ' (' . strtoupper(trim($mv['Status'])) . ')';
                    }
                    $mvNotes = htmlspecialchars($mvNotes);

                                                    $badgeColor = '#95a5a6';
                                                    $isNegative = false;
                                                    if ($mvType === 'ADJUSTMENT') {
                                                        $badgeColor = ($mvDisplayType === 'EDIT PRODUCT') ? '#8e44ad' : (($mvDisplayType === 'CANCELLED RESTORE') ? '#27ae60' : '#f39c12');
                                                    }
                                                    if ($mvPrev !== null && $mvNew !== null) {
                                                        $diff = $mvNew - $mvPrev;
                                                        if ($diff < 0)
                                                            $isNegative = true;
                                                        $displayQty = ($diff >= 0 ? '+' : '-') . abs($diff);
                                                    } else {
                                                        if (in_array($mvType, ['SALE', 'RTV', 'RETURN_SUPPLIER'])) {
                                                            $isNegative = true;
                                                            $displayQty = '-' . abs($mvQty);
                                                        } else {
                                                            $displayQty = '+' . abs($mvQty);
                                                        }
                                                    }

                                                    switch ($mvType) {
                                                        case 'SALE':
                                                            $badgeColor = !empty($mvExcludedSale) ? '#95a5a6' : '#e74c3c';
                                                            break;
                                                        case 'PURCHASE ORDER':
                                                        case 'ADD PRODUCT':
                                                        case 'STOCK ADDITION':
                                                            $badgeColor = '#27ae60';
                                                            break;
                                                        case 'RETURN':
                                                            $badgeColor = '#3498db';
                                                            break;
                                                        case 'EXCHANGE':
                                                            $badgeColor = '#9b59b6';
                                                            break;
                                                        case 'ADJUSTMENT':
                                                            break;
                                                        case 'VOID':
                                                        case 'RTV':
                                                            $badgeColor = '#e67e22';
                                                            break;
                                                        case 'OPENING':
                                                            $badgeColor = '#3498db';
                                                            break;
                                                    }
                                                    ?>
                                                    <tr class="child-movement-row child-of-<?php echo $vId; ?>">
                                                        <!-- Col 1: empty (no toggle needed for children) -->
                                                        <td class="no-print" style="border-right:2px solid rgba(214,60,47,0.3);"></td>
                                                        <!-- Col 2: date + type badge + reference -->
                                                        <td style="padding-left:16px !important;">
                                                            <div style="display:flex; align-items:center; gap:5px; flex-wrap:wrap;">
                                                                <span
                                                                    style="font-size:0.72rem; color:var(--text-secondary);"><?php echo $mvDate; ?></span>
                                                                <span
                                                                    style="display:inline-block; font-size:0.75rem; font-weight:700; color:<?php echo $badgeColor; ?>; background:transparent;"><?php echo htmlspecialchars($mvDisplayType); ?></span>
                                                                <code
                                                                    style="font-size:0.68rem; color:var(--text-secondary);"><?php echo htmlspecialchars($mvRef); ?></code>
                                                            </div>
                                                        </td>
                                                        <!-- Col 3: Processed By -->
                                                        <td style="font-size:0.78rem; color:var(--text-secondary);">
                                                            <?php echo htmlspecialchars($mvBy); ?>
                                                        </td>
                                                        <!-- Col 4: Notes -->
                                                        <td style="font-size:0.75rem; color:var(--text-muted); white-space:pre-line; word-break:break-word;"
                                                            title="<?php echo htmlspecialchars($mv['Notes'] ?? ''); ?>"><?php echo $mvNotes; ?></td>
                                                        <!-- Col 5: Stock flow prev&rarr;new -->
                                                        <td style="text-align:center; font-size:0.78rem; color:var(--text-secondary);">
                                                            <?php if ($mvPrev !== null && $mvNew !== null): ?>
                                                                <?php echo (int) $mvPrev; ?> &rarr; <strong
                                                                    style="color:var(--text-primary);"><?php echo (int) $mvNew; ?></strong>
                                                            <?php else: ?>&mdash;<?php endif; ?>
                                                        </td>
                                                        <!-- Col 6+7: Qty change spanning 2 cols -->
                                                        <td colspan="2"
                                                            style="text-align:center; font-weight:700; font-size:0.88rem; color:<?php echo (!empty($mvExcludedRtv) || !empty($mvExcludedSale)) ? 'var(--text-muted)' : ($isNegative ? '#e74c3c' : '#27ae60'); ?>;"
                                                            <?php if (!empty($mvExcludedRtv)): ?>title="Not counted in OUT — RTV not yet finalized (no stock deducted). Counts only when APPROVED / RETURNED / COMPLETED."<?php elseif (!empty($mvExcludedSale)): ?>title="Not counted in OUT — awaiting payment verification (stock already reserved). Counts when payment is verified."<?php endif; ?>>
                                                            <?php echo $displayQty; ?><?php if (!empty($mvExcludedRtv) || !empty($mvExcludedSale)): ?> <span style="font-size:0.65rem; font-weight:600;">(pending)</span><?php endif; ?>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <tr class="child-movement-row child-of-<?php echo $vId; ?>">
                                                    <td class="no-print"></td>
                                                        <td colspan="6"
                                                        style="padding-left:30px !important; font-size:0.8rem; color:var(--text-muted); font-style:italic;">
                                                        <i class="fas fa-level-up-alt fa-rotate-90"
                                                            style="font-size:0.65rem; color:#e74c3c;"></i>&nbsp; No stock movement records found
                                                        for this variant in the selected period.
                                                    </td>
                                                </tr>
                                            <?php endif; ?>
                                            <?php
                                            break;

                                    }
                                endforeach;
                                ?>
                            </tbody>
                        </table>
                    </div>
                <?php endforeach; ?>



                <?php if (isset($totalPages) && $totalPages > 1 && !$render_full_table): ?>
                    <div class="pagination no-print">
                        <?php if ($p > 1): ?>
                            <?php
                            $prevParams = $_GET;
                            $prevParams['p'] = $p - 1;
                            ?>
                            <a href="?<?php echo http_build_query($prevParams); ?>" class="page-link">
                                <i class="fas fa-chevron-left"></i>
                            </a>
                        <?php endif; ?>

                        <div class="page-info">
                            Page <?php echo $p; ?> of <?php echo $totalPages; ?>
                        </div>

                        <?php if ($p < $totalPages): ?>
                            <?php
                            $nextParams = $_GET;
                            $nextParams['p'] = $p + 1;
                            ?>
                            <a href="?<?php echo http_build_query($nextParams); ?>" class="page-link">
                                <i class="fas fa-chevron-right"></i>
                            </a>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <?php if ($report_type === 'stock_movement' && !empty($summary)): ?>
                    <!-- Movement summary sits below filters + table on this report -->
                    <div class="summary-grid" style="margin-top:20px;">
                        <?php if (($sm_view ?? 'movement') === 'catalog'): ?>
                            <?php
                            $smCatFull = $smCatalogFull ?? [];
                            $smCatActive = count(array_filter($smCatFull, fn($p) => ($p['Status'] ?? '') == 'ACTIVE'));
                            $smCatOos = count(array_filter($smCatFull, fn($p) => (int) ($p['Total_Stock'] ?? 0) <= 0));
                            ?>
                            <div class="summary-box">
                                <h4>Total Products</h4>
                                <div class="value"><?php echo number_format(count($smCatFull)); ?></div>
                            </div>
                            <div class="summary-box profit">
                                <h4>Active</h4>
                                <div class="value"><?php echo number_format($smCatActive); ?></div>
                            </div>
                            <div class="summary-box cost">
                                <h4>Out of Stock</h4>
                                <div class="value"><?php echo number_format($smCatOos); ?></div>
                            </div>
                        <?php else: ?>
                            
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <?php
            else: ?>
                <div class="empty-state">
                    <i class="fas fa-chart-line"></i>
                    <h3>No Data Found</h3>
                    <p>No data available for the selected filters and date range.</p>
                </div>
                <?php
            endif; ?>
        </div>
    </div>

    <!-- External JavaScript -->
    <!-- Receipt Viewer Modal -->
    <div id="receiptModal" class="modal"
        style="display:none; position:fixed; z-index:99999; left:0; top:0; width:100vw; height:100vh; background:rgba(0,0,0,0.85); backdrop-filter:blur(8px); -webkit-backdrop-filter:blur(8px); align-items:center; justify-content:center; padding:16px; box-sizing:border-box;">

        <div
            style="position:relative; width:100%; max-width:540px; background:#18181b; border:1.5px solid #27272a; border-radius:14px; overflow:hidden; box-shadow:0 25px 50px -12px rgba(0,0,0,0.8); display:flex; flex-direction:column; max-height:90vh;">

            <!-- Header -->
            <div
                style="display:flex; justify-content:space-between; align-items:center; padding:14px 18px; background:#18181b; border-bottom:1px solid #27272a; color:#fff;">
                <div
                    style="display:flex; align-items:center; gap:8px; font-weight:700; font-size:0.95rem; color:#ffffff;">
                
                    <i class="fas fa-receipt" style="color:var(--accent-primary, #c11b17);"></i> Payment Proof & Receipt
                </div>

                <button type="button" onclick="closeReceipt()"
                    style="width:30px; height:30px; border:none; border-radius:50%; background:#dc2626; color:#ffffff; font-size:18px; line-height:1; cursor:pointer; display:flex; align-items:center; justify-content:center; transition:background 0.2s ease;"
                    title="Close">
                    &times;
                </button>
            </div>

            <!-- Receipt Image Container -->
            <div
                style="padding:16px; text-align:center; background:#09090b; overflow-y:auto; flex:1; display:flex; align-items:center; justify-content:center; min-height:220px;">
                <img id="receiptImage" src="" alt="Receipt"
                    style="max-width:100%; max-height:75vh; object-fit:contain; border-radius:8px; box-shadow:0 8px 24px rgba(0,0,0,0.6);">
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/flatpickr"></script>
    <script src="functionality.js?v=<?php echo time(); ?>"></script>
    <script>
        // Initialize flatpickr on date inputs
        document.addEventListener('DOMContentLoaded', function () {
            if (window.flatpickr) {
                // Standard report date inputs (.rpt-date) — no auto-submit, uses Apply Filter button
                flatpickr('.rpt-date[name="date_from"]', {
                    dateFormat: 'Y-m-d',
                    altInput: true,
                    altFormat: 'd/m/Y',
                    altInputClass: 'flatpickr-alt',
                    allowInput: true,
                    clickOpens: true
                });

                flatpickr('.rpt-date[name="date_to"]', {
                    dateFormat: 'Y-m-d',
                    altInput: true,
                    altFormat: 'd/m/Y',
                    altInputClass: 'flatpickr-alt',
                    allowInput: true,
                    clickOpens: true,
                    maxDate: 'today'
                });

                // Activity/Audit log date pickers — auto-submits on change
                flatpickr('.date-picker:not(.rpt-date)[name="date_from"]', {
                    dateFormat: 'Y-m-d',
                    altInput: true,
                    altFormat: 'd/m/Y',
                    altInputClass: 'flatpickr-alt',
                    allowInput: true,
                    clickOpens: true,
                    onChange: function (selectedDates, dateStr, instance) {
                        const f = instance.input.closest('form');
                        if (f && f.id !== 'customerFilterForm') setTimeout(() => f.submit(), 60);
                    }
                });

                flatpickr('.date-picker:not(.rpt-date)[name="date_to"]', {
                    dateFormat: 'Y-m-d',
                    altInput: true,
                    altFormat: 'd/m/Y',
                    altInputClass: 'flatpickr-alt',
                    allowInput: true,
                    clickOpens: true,
                    maxDate: 'today',
                    onChange: function (selectedDates, dateStr, instance) {
                        const f = instance.input.closest('form');
                        if (f && f.id !== 'customerFilterForm') setTimeout(() => f.submit(), 60);
                    }
                });

                // General fallback for any other .date-picker (non date_from/date_to)
                flatpickr('.date-picker:not([name="date_from"]):not([name="date_to"])', {
                    dateFormat: 'Y-m-d',
                    altInput: true,
                    altFormat: 'd/m/Y',
                    altInputClass: 'flatpickr-alt',
                    allowInput: true,
                    clickOpens: true,
                    maxDate: 'today'
                });
            }

            // Live Client-Side Search (Filters table rows instantly as user types, without reloading/refreshing page)
            const searchInputs = document.querySelectorAll('input[name="search"]');
            searchInputs.forEach(input => {
                input.addEventListener('input', function () {
                    const query = this.value.toLowerCase().trim();
                    const table = document.getElementById('reportTable');
                    if (!table) return;

                    // Support for hierarchical parent-child rows (Inventory Health)
                    const parentRows = table.querySelectorAll('tbody tr.parent-entry-row');
                    if (parentRows.length > 0) {
                        parentRows.forEach(pRow => {
                            const vId = pRow.id.replace('parent-row-', '');
                            const childRows = table.querySelectorAll('.child-of-' + vId);
                            const parentText = pRow.textContent.toLowerCase();
                            let childMatch = false;
                            childRows.forEach(cRow => {
                                if (cRow.textContent.toLowerCase().includes(query)) childMatch = true;
                            });

                            if (query === '' || parentText.includes(query) || childMatch) {
                                pRow.style.display = '';
                                childRows.forEach(cRow => {
                                    cRow.style.display = '';
                                });
                            } else {
                                pRow.style.display = 'none';
                                childRows.forEach(cRow => {
                                    cRow.style.display = 'none';
                                });
                            }
                        });
                        return;
                    }

                    const rows = table.querySelectorAll('tbody tr');
                    rows.forEach(row => {
                        const text = row.textContent.toLowerCase();
                        row.style.display = text.includes(query) ? '' : 'none';
                    });
                });
            });
        });

        // Hierarchical movement row toggles for Inventory Health
        function toggleParentChildRows(variantId, btn) {
            const childRows = document.querySelectorAll('.child-of-' + variantId);
            if (!childRows.length) return;
            const isHidden = window.getComputedStyle(childRows[0]).display === 'none';
            childRows.forEach(row => {
                row.style.display = isHidden ? 'table-row' : 'none';
            });
            if (btn) {
                const icon = btn.querySelector('i');
                if (icon) {
                    if (isHidden) {
                        icon.className = 'fas fa-chevron-down';
                        btn.classList.remove('collapsed');
                    } else {
                        icon.className = 'fas fa-chevron-right';
                        btn.classList.add('collapsed');
                    }
                }
            }
        }

        function expandAllMovements() {
            document.querySelectorAll('.child-movement-row').forEach(row => {
                row.style.display = 'table-row';
            });
            document.querySelectorAll('.parent-toggle-btn').forEach(btn => {
                const icon = btn.querySelector('i');
                if (icon) icon.className = 'fas fa-chevron-down';
                btn.classList.remove('collapsed');
            });
        }

        function collapseAllMovements() {
            document.querySelectorAll('.child-movement-row').forEach(row => {
                row.style.display = 'none';
            });
            document.querySelectorAll('.parent-toggle-btn').forEach(btn => {
                const icon = btn.querySelector('i');
                if (icon) icon.className = 'fas fa-chevron-right';
                btn.classList.add('collapsed');
            });
        }
        function viewReceipt(imageUrl) {
            const modal = document.getElementById('receiptModal');
            const image = document.getElementById('receiptImage');

            if (!modal || !image) return;

            image.src = imageUrl;
            modal.style.display = 'flex';
        }
        document.addEventListener('click', function (event) {
            const button = event.target.closest('.view-receipt-btn');
            if (!button) return;
            event.preventDefault();
            event.stopPropagation();
            const imageUrl = button.getAttribute('data-receipt-url');
            if (imageUrl) {
                viewReceipt(imageUrl);
            }
        });
        function closeReceipt() {
            const modal = document.getElementById('receiptModal');
            const image = document.getElementById('receiptImage');

            if (modal) {
                modal.style.display = 'none';
            }

            if (image) {
                image.src = '';
            }
        }
        function toggleDropdown(button) {
            const parent = button.closest('.nav-item-dropdown');
            const isOpen = parent.classList.contains('open');
            // Close all other dropdowns
            document.querySelectorAll('.nav-item-dropdown').forEach(item => {
                if (item !== parent) item.classList.remove('open');
            });
            // Toggle current
            parent.classList.toggle('open');
        }
        // Close dropdowns when clicking outside
        document.addEventListener('click', function (event) {
            if (!event.target.closest('.nav-item-dropdown')) {
                document.querySelectorAll('.nav-item-dropdown').forEach(item => {
                    item.classList.remove('open');
                });
            }
        });

        function viewAuditLogEvent(data) {
            document.getElementById('auditEventTitle').textContent = data.activity + ' — ' + data.date;

            /*
             * One unified details table. Sales rows additionally report their
             * channel (Order Type), the transaction's real status, and its
             * money breakdown (Subtotal / Discount / Total Amount); a Walk-in
             * Sale shows its sales status (normally Completed) and never an
             * online-order status such as 'Preparing to Ship'.
             */
            const auditPeso = v => (v === null || v === undefined || v === '')
                ? '-'
                : '₱' + Number(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            let infoHtml = '<table class="report-table" style="width:100%; border-collapse:collapse;">';
            infoHtml += auditInfoRow('Date/Time', data.date);
            if (data.transaction_number) {
                infoHtml += auditInfoRow(data.number_label || 'Transaction Number', data.transaction_number);
            }
            if (data.order_type) {
                infoHtml += auditInfoRow('Order Type', data.order_type);
            }
            infoHtml += auditInfoRow('Status', data.sale_status || data.status || '-');
            // The transaction's own figures, for Sales rows only. Discount is the
            // real deduction (Subtotal - Total), so the three always agree.
            if (data.order_type) {
                infoHtml += auditInfoRow('Subtotal', auditPeso(data.sale_subtotal));
                infoHtml += auditInfoRow('Discount', auditPeso(data.sale_discount));
                infoHtml += auditInfoRow('Total Amount', auditPeso(data.sale_total));
                infoHtml += auditInfoRow('Promo', renderAuditPromo(data.sale_promo));
            }
            infoHtml += auditInfoRow('User', data.user);
            infoHtml += auditInfoRow('User Type', data.role);
            infoHtml += '<tr><td style="padding:10px; font-weight:700; color:var(--text-secondary); border-bottom:1px solid var(--border-color);">Activity</td><td style="padding:10px; border-bottom:1px solid var(--border-color);"><strong>' + data.activity + '</strong></td></tr>';
            infoHtml += '<tr><td style="padding:10px; font-weight:700; color:var(--text-secondary);">Details</td><td style="padding:10px;">' + data.details + '</td></tr>';
            infoHtml += '</table>';
            document.getElementById('auditEventInfo').innerHTML = infoHtml;

            const itemsContainer = document.getElementById('auditEventItems');
            if (data.source_table === 'daily_audits' && Array.isArray(data.items) && data.items.length > 0) {
                let tableHtml = '<h4 style="margin:16px 0 10px; font-size:0.9rem; font-weight:700; color:var(--text-primary);">Audit Item Details</h4>';
                tableHtml += '<table class="report-table" style="width:100%; border-collapse:collapse;"><thead><tr>';
                tableHtml += '<th style="padding:8px; text-align:left; font-size:0.72rem; text-transform:uppercase; letter-spacing:0.04em;">Product</th>';
                tableHtml += '<th style="padding:8px; text-align:left; font-size:0.72rem; text-transform:uppercase; letter-spacing:0.04em;">SKU</th>';
                tableHtml += '<th style="padding:8px; text-align:left; font-size:0.72rem; text-transform:uppercase; letter-spacing:0.04em;">Size</th>';
                tableHtml += '<th style="padding:8px; text-align:left; font-size:0.72rem; text-transform:uppercase; letter-spacing:0.04em;">Color</th>';
                tableHtml += '<th style="padding:8px; text-align:center; font-size:0.72rem; text-transform:uppercase; letter-spacing:0.04em;">Expected</th>';
                tableHtml += '<th style="padding:8px; text-align:center; font-size:0.72rem; text-transform:uppercase; letter-spacing:0.04em;">Counted</th>';
                tableHtml += '<th style="padding:8px; text-align:center; font-size:0.72rem; text-transform:uppercase; letter-spacing:0.04em;">Variance</th>';
                tableHtml += '<th style="padding:8px; text-align:left; font-size:0.72rem; text-transform:uppercase; letter-spacing:0.04em;">Reason</th>';
                tableHtml += '</tr></thead><tbody>';
                data.items.forEach(function(item) {
                    const variance = item.Variance || 0;
                    const varClass = variance == 0 ? 'variance-zero' : (variance > 0 ? 'variance-pos' : 'variance-neg');
                    tableHtml += '<tr>';
                    tableHtml += '<td style="padding:8px; border-bottom:1px solid var(--border-color);"><strong>' + (item.Brand || 'N/A') + ' ' + (item.Product_Name || 'N/A') + '</strong></td>';
                    tableHtml += '<td style="padding:8px; border-bottom:1px solid var(--border-color);">' + (item.SKU || '-') + '</td>';
                    tableHtml += '<td style="padding:8px; border-bottom:1px solid var(--border-color);">' + (item.Size || '-') + '</td>';
                    tableHtml += '<td style="padding:8px; border-bottom:1px solid var(--border-color);">' + (item.Color_Name || '-') + '</td>';
                    tableHtml += '<td style="padding:8px; border-bottom:1px solid var(--border-color); text-align:center;">' + (item.Expected_Qty ?? '-') + '</td>';
                    tableHtml += '<td style="padding:8px; border-bottom:1px solid var(--border-color); text-align:center; font-weight:600;">' + (item.Counted_Qty ?? '-') + '</td>';
                    tableHtml += '<td style="padding:8px; border-bottom:1px solid var(--border-color); text-align:center;"><span class="variance-badge ' + varClass + '">' + (variance > 0 ? '+' : '') + variance + '</span></td>';
                    tableHtml += '<td style="padding:8px; border-bottom:1px solid var(--border-color);">' + (item.Reason || '-') + '</td>';
                    tableHtml += '</tr>';
                });
                tableHtml += '</tbody></table>';
                itemsContainer.innerHTML = tableHtml;
            } else if (Array.isArray(data.items) && data.items.length > 0 && data.inventory_item_type) {
                itemsContainer.innerHTML = renderAuditInventoryItems(data.items, data.inventory_item_type);
            } else {
                itemsContainer.innerHTML = '';
            }

            // Sales rows open the whole transaction, not just the single logged event.
            // The unified details table above already shows Order Type, Status and
            // Details, so only the order/status history and the line items are added here.
            const salesContainer = document.getElementById('auditEventSales');
            if (data.sale_id) {
                salesContainer.innerHTML = '<p style="color:var(--text-secondary); font-size:0.82rem; margin:14px 0 0;">Loading transaction details<span class="invMove-dots">...</span></p>';
                fetch('reports.php?get_sale_details=' + encodeURIComponent(data.sale_id))
                    .then(r => r.json())
                    .then(sale => {
                        if (!sale || sale.error) {
                            salesContainer.innerHTML = '<p style="color:#e74c3c; font-size:0.82rem; margin:14px 0 0;">' +
                                ((sale && sale.error) ? sale.error : 'Transaction details unavailable.') + '</p>';
                            return;
                        }
                        salesContainer.innerHTML = renderAuditSaleDetails(sale);
                    })
                    .catch(() => {
                        salesContainer.innerHTML = '<p style="color:#e74c3c; font-size:0.82rem; margin:14px 0 0;">Failed to load transaction details.</p>';
                    });
            } else {
                salesContainer.innerHTML = '';
            }

            document.getElementById('auditEventModal').style.display = 'block';
        }

        function renderAuditInventoryItems(items, type) {
            const isPurchaseOrder = type === 'purchase_order';
            const title = isPurchaseOrder ? 'Purchase Order Products' : 'Returned Products';
            const headers = isPurchaseOrder
                ? ['Product', 'SKU', 'Variant', 'Ordered', 'Received', 'Returned', 'Status']
                : ['Product', 'SKU', 'Variant', 'PO Number', 'Return Qty', 'Status', 'Reason'];
            let html = '<h4 style="margin:16px 0 10px; font-size:0.9rem; font-weight:700; color:var(--text-primary);">' + title + ' (' + items.length + ')</h4>';
            html += '<table class="report-table" style="width:100%; border-collapse:collapse;"><thead><tr>';
            headers.forEach(label => {
                html += '<th style="padding:8px; text-align:left; font-size:0.72rem; text-transform:uppercase;">' + label + '</th>';
            });
            html += '</tr></thead><tbody>';
            items.forEach(item => {
                const product = [item.Brand, item.Product_Name].filter(Boolean).join(' ') || '-';
                const variant = [
                    [item.Size, item.Size_Unit].filter(Boolean).join(' '),
                    item.Color_Name
                ].filter(Boolean).join(' / ') || '-';
                const values = isPurchaseOrder
                    ? [product, item.SKU || '-', variant, item.Quantity_Ordered ?? '-', item.Quantity_Received ?? 0, item.Quantity_Returned ?? 0, item.Status || '-']
                    : [product, item.SKU || '-', variant, item.PO_Number || '-', item.Quantity ?? '-', item.RTV_Status || '-', item.Return_Reason || '-'];
                html += '<tr>' + values.map(value =>
                    '<td style="padding:8px; border-bottom:1px solid var(--border-color);">' + auditEsc(value) + '</td>'
                ).join('') + '</tr>';
            });
            html += '</tbody></table>';
            return html;
        }

        function auditInfoRow(label, value) {
            return '<tr><td style="padding:10px; width:36%; font-weight:700; color:var(--text-secondary); border-bottom:1px solid var(--border-color);">' +
                label + '</td><td style="padding:10px; border-bottom:1px solid var(--border-color);">' +
                (value === null || value === undefined || value === '' ? '-' : value) + '</td></tr>';
        }

        /*
         * The Promo cell: NONE when the sale had no promo, otherwise one line per
         * promo reading "<name> — <product(s)> [+N FREE] — <amount>", e.g.
         * "B1T1 — Samba OG (Adidas) (+1 FREE) — ₱1,500.00".
         */
        function renderAuditPromo(lines) {
            if (!Array.isArray(lines) || lines.length === 0) return 'NONE';
            const peso = v => (v === null || v === undefined || v === '')
                ? '-'
                : '₱' + Number(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            return lines.map(function (l) {
                l = l || {};
                let s = l.name || 'Promo';
                if (Array.isArray(l.products) && l.products.length) s += ' — ' + l.products.join(', ');
                if (l.free_qty) s += ' (+' + l.free_qty + ' FREE)';
                if (l.discount !== null && l.discount !== undefined && l.discount !== '') s += ' — ' + peso(l.discount);
                return auditEsc(s);
            }).join('<br>');
        }

        function auditEsc(v) {
            if (v === null || v === undefined) return '';
            return String(v)
                .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
        }

        /*
         * Only the order/status history and the line items are rendered here.
         * The transaction's own fields (Date/Time, Transaction Number, Order Type,
         * Status, User, User Type, Activity, Details) live in the single unified
         * table above, so there is no second details table and no separate
         * "Online Order Details" / "Walk-in Sale Details" section.
         */
        function renderAuditSaleDetails(sale) {
            const peso = v => (v === null || v === undefined || v === '') ? '-' : '₱' + Number(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
            const when = v => {
                if (!v) return '-';
                const d = new Date(String(v).replace(' ', 'T'));
                return isNaN(d.getTime()) ? auditEsc(v) : d.toLocaleString();
            };

            let html = '';
            const history = Array.isArray(sale.status_history) ? sale.status_history : [];
            html += '<h4 style="margin:18px 0 8px; font-size:0.9rem; font-weight:700; color:var(--text-primary);">Order / Status History</h4>';
            if (!history.length) {
                html += '<p style="color:var(--text-secondary); font-size:0.82rem;">No status history recorded for this transaction.</p>';
            } else {
                html += '<table class="report-table" style="width:100%; border-collapse:collapse;"><thead><tr>';
                html += '<th style="padding:7px 10px; text-align:left; font-size:0.72rem; text-transform:uppercase;">#</th>';
                html += '<th style="padding:7px 10px; text-align:left; font-size:0.72rem; text-transform:uppercase;">Date/Time</th>';
                html += '<th style="padding:7px 10px; text-align:left; font-size:0.72rem; text-transform:uppercase;">Status</th>';
                html += '<th style="padding:7px 10px; text-align:left; font-size:0.72rem; text-transform:uppercase;">Processed By</th>';
                html += '<th style="padding:7px 10px; text-align:left; font-size:0.72rem; text-transform:uppercase;">Notes</th>';
                html += '</tr></thead><tbody>';
                history.forEach((h, i) => {
                    html += '<tr>';
                    html += '<td style="padding:7px 10px; border-bottom:1px solid var(--border-color);">' + (i + 1) + '</td>';
                    html += '<td style="padding:7px 10px; border-bottom:1px solid var(--border-color); white-space:nowrap;">' + when(h.Transaction_Date) + '</td>';
                    html += '<td style="padding:7px 10px; border-bottom:1px solid var(--border-color);"><strong>' + auditEsc(h.Status_Label || '-') + '</strong></td>';
                    html += '<td style="padding:7px 10px; border-bottom:1px solid var(--border-color);">' + auditEsc(h.Processed_By_Name || '-') + '</td>';
                    html += '<td style="padding:7px 10px; border-bottom:1px solid var(--border-color);">' + auditEsc(h.Notes || '-') + '</td>';
                    html += '</tr>';
                });
                html += '</tbody></table>';
            }

            if (Array.isArray(sale.items) && sale.items.length) {
                html += '<h4 style="margin:18px 0 8px; font-size:0.9rem; font-weight:700; color:var(--text-primary);">Items (' + sale.items.length + ')</h4>';
                html += '<table class="report-table" style="width:100%; border-collapse:collapse;"><thead><tr>';
                html += '<th style="padding:7px 10px; text-align:left; font-size:0.72rem; text-transform:uppercase;">Product</th>';
                html += '<th style="padding:7px 10px; text-align:left; font-size:0.72rem; text-transform:uppercase;">SKU</th>';
                html += '<th style="padding:7px 10px; text-align:left; font-size:0.72rem; text-transform:uppercase;">Variant</th>';
                html += '<th style="padding:7px 10px; text-align:center; font-size:0.72rem; text-transform:uppercase;">Qty</th>';
                html += '<th style="padding:7px 10px; text-align:right; font-size:0.72rem; text-transform:uppercase;">Subtotal</th>';
                html += '</tr></thead><tbody>';
                sale.items.forEach(it => {
                    const variant = [it.Size, it.Color_Name].filter(Boolean).join(' / ');
                    html += '<tr>';
                    html += '<td style="padding:7px 10px; border-bottom:1px solid var(--border-color);"><strong>' + auditEsc((it.Brand ? it.Brand + ' ' : '') + (it.Product_Name || '-')) + '</strong></td>';
                    html += '<td style="padding:7px 10px; border-bottom:1px solid var(--border-color);">' + auditEsc(it.SKU || '-') + '</td>';
                    html += '<td style="padding:7px 10px; border-bottom:1px solid var(--border-color);">' + auditEsc(variant || '-') + '</td>';
                    html += '<td style="padding:7px 10px; border-bottom:1px solid var(--border-color); text-align:center;">' + auditEsc(it.Quantity ?? '-') + '</td>';
                    html += '<td style="padding:7px 10px; border-bottom:1px solid var(--border-color); text-align:right;">' + peso(it.Subtotal) + '</td>';
                    html += '</tr>';
                });
                html += '</tbody></table>';
            }

            return html;
        }

        function closeAuditEventModal() {
            document.getElementById('auditEventModal').style.display = 'none';
        }

        function varianceBadgeHtml(v) {
            if (v === null || v === undefined) return '<span style="color:var(--text-secondary);">-</span>';
            const num = Number(v);
            const cls = num == 0 ? 'variance-zero' : (num > 0 ? 'variance-pos' : 'variance-neg');
            return '<span class="variance-badge ' + cls + '" style="font-weight:700; font-size:0.78rem;">' + (num > 0 ? '+' : '') + num + '</span>';
        }

        function viewDailyAuditDetails(auditId, dateStr) {
            const container = document.getElementById('dailyAuditDetailsContent');
            container.innerHTML = '<p style="text-align:center; padding:24px; color:var(--text-secondary);">Loading details...</p>';
            document.getElementById('dailyAuditSummaryInfo').innerHTML = '';
            document.getElementById('dailyAuditDetailTitle').textContent = 'Daily Inventory Audit Details - ' + dateStr;
            document.getElementById('dailyAuditModal').style.display = 'block';

            fetch('reports.php?get_audit_details=' + encodeURIComponent(auditId))
                .then(response => response.json())
                .then(data => {
                    if (data.error) {
                        container.innerHTML = '<p style="color:#e74c3c; text-align:center; padding:24px;">' + data.error + '</p>';
                        return;
                    }

                    let summaryHtml = '<div style="display:flex; flex-wrap:wrap; gap:8px 24px; margin-bottom:14px;">';
                    summaryHtml += '<span style="font-size:0.8rem; color:var(--text-secondary);"><strong style="color:var(--text-primary);">Audit Date:</strong> ' + (data.audit_date || dateStr) + '</span>';
                    summaryHtml += (data.has_sod ? '<span class="status-badge status-staff" style="background:var(--accent-primary, #c11b17); color:var(--text-on-accent, #fff);">Start of Day: Completed</span>' : '<span class="status-badge status-pending" style="background:var(--bg-surface-strong, rgba(0,0,0,0.08)); color:var(--text-secondary); border:1px solid var(--border-color);">Start of Day: Not recorded</span>');
                    summaryHtml += (data.has_eod ? '<span class="status-badge status-staff" style="background:#7f1d1d; color:var(--text-on-accent, #fff);">End of Day: Completed</span>' : '<span class="status-badge status-pending" style="background:var(--bg-surface-strong, rgba(0,0,0,0.08)); color:var(--text-secondary); border:1px solid var(--border-color);">End of Day: Not recorded</span>');
                    summaryHtml += '</div>';
                    document.getElementById('dailyAuditSummaryInfo').innerHTML = summaryHtml;

                    let html = '<table class="report-table" style="width:100%; border-collapse:collapse;"><thead><tr>';
                    html += '<th style="padding:8px; text-align:left; font-size:0.72rem; text-transform:uppercase; letter-spacing:0.04em;">Product / Variant</th>';
                    html += '<th style="padding:8px; text-align:left; font-size:0.72rem; text-transform:uppercase; letter-spacing:0.04em;">SKU</th>';
                    html += '<th style="padding:8px; text-align:left; font-size:0.72rem; text-transform:uppercase; letter-spacing:0.04em;">Size</th>';
                    html += '<th style="padding:8px; text-align:left; font-size:0.72rem; text-transform:uppercase; letter-spacing:0.04em;">Color</th>';
                    html += '<th style="padding:8px; text-align:center; font-size:0.72rem; text-transform:uppercase; letter-spacing:0.04em;">Expected</th>';
                    html += '<th style="padding:8px; text-align:center; font-size:0.72rem; text-transform:uppercase; letter-spacing:0.04em;">SOD Count</th>';
                    html += '<th style="padding:8px; text-align:center; font-size:0.72rem; text-transform:uppercase; letter-spacing:0.04em;">SOD Var</th>';
                    html += '<th style="padding:8px; text-align:center; font-size:0.72rem; text-transform:uppercase; letter-spacing:0.04em;">EOD Count</th>';
                    html += '<th style="padding:8px; text-align:center; font-size:0.72rem; text-transform:uppercase; letter-spacing:0.04em;">EOD Var</th>';
                    html += '<th style="padding:8px; text-align:left; font-size:0.72rem; text-transform:uppercase; letter-spacing:0.04em;">Reason</th>';
                    html += '</tr></thead><tbody>';

                    if (!Array.isArray(data.items) || data.items.length === 0) {
                        html += '<tr><td colspan="10" style="padding:24px; text-align:center; color:var(--text-secondary);">No audit details recorded for this date.</td></tr>';
                    } else {
                        data.items.forEach(function(item) {
                            const itemHasSod = item.SOD_Counted_Qty !== null && item.SOD_Counted_Qty !== undefined;
                            const itemHasEod = item.EOD_Counted_Qty !== null && item.EOD_Counted_Qty !== undefined;
                            const sodVar = itemHasSod ? Number(item.SOD_Variance) : null;
                            const eodVar = itemHasEod ? Number(item.EOD_Variance) : null;
                            const sodReason = itemHasSod ? (item.SOD_Reason || '-') : '-';
                            const eodReason = itemHasEod ? (item.EOD_Reason || '-') : '-';
                            const reasons = [];
                            if (sodReason !== '-') reasons.push('SOD: ' + sodReason);
                            if (eodReason !== '-') reasons.push('EOD: ' + eodReason);
                            const reasonText = reasons.length > 0 ? reasons.join('<br>') : '-';

                            html += '<tr>';
                            html += '<td style="padding:8px; border-bottom:1px solid var(--border-color);"><strong>' + (item.Brand || 'N/A') + ' ' + (item.Product_Name || 'N/A') + '</strong></td>';
                            html += '<td style="padding:8px; border-bottom:1px solid var(--border-color);">' + (item.SKU || '-') + '</td>';
                            html += '<td style="padding:8px; border-bottom:1px solid var(--border-color);">' + (item.Size || '-') + '</td>';
                            html += '<td style="padding:8px; border-bottom:1px solid var(--border-color);">' + (item.Color_Name || '-') + '</td>';
                            html += '<td style="padding:8px; border-bottom:1px solid var(--border-color); text-align:center;">' + (item.Expected_Qty === null || item.Expected_Qty === undefined ? '-' : item.Expected_Qty) + '</td>';
                            html += '<td style="padding:8px; border-bottom:1px solid var(--border-color); text-align:center; font-weight:600;">' + (itemHasSod ? item.SOD_Counted_Qty : '-') + '</td>';
                            html += '<td style="padding:8px; border-bottom:1px solid var(--border-color); text-align:center;">' + varianceBadgeHtml(sodVar) + '</td>';
                            html += '<td style="padding:8px; border-bottom:1px solid var(--border-color); text-align:center; font-weight:600;">' + (itemHasEod ? item.EOD_Counted_Qty : '-') + '</td>';
                            html += '<td style="padding:8px; border-bottom:1px solid var(--border-color); text-align:center;">' + varianceBadgeHtml(eodVar) + '</td>';
                            html += '<td style="padding:8px; border-bottom:1px solid var(--border-color); max-width:180px; word-wrap:break-word;">' + reasonText + '</td>';
                            html += '</tr>';
                        });
                    }
                    html += '</tbody></table>';
                    container.innerHTML = html;
                })
                .catch(function() {
                    container.innerHTML = '<p style="color:#e74c3c; text-align:center; padding:24px;">Failed to load audit details.</p>';
                });
        }

        function closeDailyAuditModal() {
            document.getElementById('dailyAuditModal').style.display = 'none';
        }

        function toggleAuditDetails(btn) {
            const tr = btn.closest('tr');
            if (!tr) return;
            const next = tr.nextElementSibling;
            if (!next || !next.classList.contains('audit-details-row')) return;
            if (next.style.display === 'none' || next.style.display === '') {
                next.style.display = 'table-row';
                btn.classList.add('active');
            } else {
                next.style.display = 'none';
                btn.classList.remove('active');
            }
        }

        function viewSaleDetails(saleId) {
            const container = document.getElementById('saleDetailsContent');
            container.innerHTML = '<p style="text-align:center;">Loading details...</p>';
            document.getElementById('saleDetailsModal').style.display = 'block';

            fetch('reports.php?get_sale_details=' + saleId)
                .then(response => response.json())
                .then(sale => {
                    if (sale.error) {
                        container.innerHTML = `<p style="color:red;">Error: ${sale.error}</p>`;
                        return;
                    }
                    let itemsHtml = '';
                    sale.items.forEach(item => {
                        itemsHtml += `
                        <tr>
                            <td>${item.SKU}</td>
                            <td>${item.Brand} ${item.Product_Name}</td>
                            <td>${item.Size}${item.Size_Unit} / ${item.Color_Name}</td>
                            <td>${item.Quantity}</td>
                            <td>₱${parseFloat(item.Price).toLocaleString()}</td>
                            <td><strong>₱${parseFloat(item.Subtotal).toLocaleString()}</strong></td>
                        </tr>`;
                    });

                    container.innerHTML = `
                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 20px;">
                        <div>
                            <p><strong>Transaction:</strong> ${sale.Transaction_Number}</p>
                            <p><strong>Date:</strong> ${sale.Sale_Date}</p>
                            <p><strong>Cashier:</strong> ${sale.Cashier_Name}</p>
                        </div>
                        <div>
                            <p><strong>Customer:</strong> ${sale.FB_Name || 'Walk-in'}</p>
                            <p><strong>Payment:</strong> ${sale.Payment_Method}</p>
                            <p><strong>Status:</strong> <span class="status-badge status-${sale.Status.toLowerCase()}">${sale.Status}</span></p>
                        </div>
                    </div>
                    <table class="report-table">
                        <thead><tr><th>SKU</th><th>Product</th><th>Variant</th><th>Qty</th><th>Price</th><th>Total</th></tr></thead>
                        <tbody>${itemsHtml}</tbody>
                    </table>
                    <div style="text-align: right; margin-top: 20px; font-size: 1.1rem;">
                        <p>Subtotal: ₱${parseFloat(sale.Subtotal).toLocaleString()}</p>
                        <p>Discount: -₱${parseFloat(sale.Discount_Amount).toLocaleString()}</p>
                        <p><strong>Total: ₱${parseFloat(sale.Total).toLocaleString()}</strong></p>
                    </div>
                `;
                });
        }

        function closeSaleModal() {
            document.getElementById('saleDetailsModal').style.display = 'none';
        }



        // Variants Logic
        function viewVariants(productId) {
            const container = document.getElementById('variantContent');
            container.innerHTML = '<p>Loading...</p>';
            document.getElementById('variantModal').style.display = 'block';
            fetch('reports.php?get_variants=' + productId)
                .then(r => r.json())
                .then(data => {
                    const rows = Array.isArray(data) ? data : [];
                    const showCost = rows.length > 0 && ('Cost_Price' in rows[0]);
                    const peso = v => (v === null || v === undefined || v === '') ? '-' : '₱' + Number(v).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                    const num = v => (v === null || v === undefined || v === '') ? 0 : Number(v);
                    const totalStocks = rows.reduce((a, v) => a + (parseInt(v.Stock) || 0), 0);
                    let html = `<style>
                        .var-modal-total { display:flex; gap:10px; align-items:stretch; margin-bottom:12px; }
                        .var-modal-total .var-total-box { flex:1; background:var(--bg-primary); border:1px solid var(--border-color); border-left:4px solid var(--accent-primary); border-radius:10px; padding:8px 14px; }
                        .var-modal-total .var-total-box .lbl { font-size:0.68rem; font-weight:700; text-transform:uppercase; letter-spacing:0.05em; color:var(--text-secondary); }
                        .var-modal-total .var-total-box .val { font-size:1.25rem; font-weight:800; color:var(--text-primary); line-height:1.2; }
                        .var-table-wrap { overflow-x:auto; }
                        .var-table-wrap .report-table th, .var-table-wrap .report-table td { padding:6px 8px; font-size:0.82rem; white-space:nowrap; }
                        .var-batch-toggle { background:none; border:1px solid var(--border-color); border-radius:6px; color:var(--text-primary); font-size:0.72rem; font-weight:700; padding:2px 8px; cursor:pointer; white-space:nowrap; }
                        .var-batch-toggle:hover { border-color:var(--accent-primary); color:var(--accent-primary); }
                        .var-batch-row { display:none; }
                        .var-batch-row.open { display:table-row; }
                        .var-batch-sub { background:var(--bg-primary); border:1px dashed var(--border-color); border-radius:8px; padding:6px 10px; margin:2px 0 6px 0; font-size:0.78rem; }
                        .var-batch-sub table { width:100%; border-collapse:collapse; }
                        .var-batch-sub th { text-align:left; font-size:0.66rem; text-transform:uppercase; letter-spacing:0.04em; color:var(--text-secondary); padding:3px 6px; border-bottom:1px solid var(--border-color); }
                        .var-batch-sub td { padding:3px 6px; border-bottom:1px solid var(--border-color); color:var(--text-primary); }
                        .var-batch-sub tr:last-child td { border-bottom:none; }
                    </style>`;
                    html += `<div class="var-modal-total">
                        <div class="var-total-box"><div class="lbl">Total Stocks (All Variants)</div><div class="val">${totalStocks.toLocaleString()}</div></div>
                        <div class="var-total-box"><div class="lbl">Variants</div><div class="val">${rows.length}</div></div>
                    </div>`;
                    html += `<div class="var-table-wrap"><table class="report-table"><thead><tr><th>Variant</th><th>SKU</th><th>Qty</th>`
                        + (showCost ? '<th>Cost Price</th><th>Selling Price</th><th>Per-Batch Cost</th>' : '') + '</tr></thead><tbody>';
                    rows.forEach((v, idx) => {
                        const batches = Array.isArray(v.batches) ? v.batches : [];
                        const hasBatches = showCost && batches.length > 0;
                        html += `<tr>
                            <td><strong>${v.Size}${v.Size_Unit} / ${v.Color_Name}</strong><br><span style="font-family:monospace; font-size:0.72rem; color:var(--text-secondary);">${v.Barcode || ''}</span></td>
                            <td>${v.SKU}</td>
                            <td><strong>${v.Stock}</strong></td>`
                            + (showCost ? `<td>${peso(v.Cost_Price)}</td><td>${peso(v.Selling_Price)}</td>
                            <td>${hasBatches
                                ? `<button type="button" class="var-batch-toggle" onclick="document.getElementById('var-batch-${idx}').classList.toggle('open'); this.textContent = document.getElementById('var-batch-${idx}').classList.contains('open') ? 'Hide batches' : 'View ' + ${batches.length} + ' batch(es)';">View ${batches.length} batch(es)</button>`
                                : '<span style="color:var(--text-secondary);">—</span>'}</td>` : '')
                            + `</tr>`;
                        if (hasBatches) {
                            html += `<tr class="var-batch-row" id="var-batch-${idx}"><td colspan="${showCost ? 6 : 3}"><div class="var-batch-sub"><table>
                                <thead><tr><th>Received</th><th>Reference</th><th>Batch Cost</th><th>Qty Received</th></tr></thead><tbody>`;
                            batches.forEach(b => {
                                html += `<tr><td>${b.Received_Date || '-'}</td><td>${b.Reference || '-'}</td><td><strong>${peso(b.Cost_Price)}</strong></td><td>${b.Quantity_Received ?? '-'}</td></tr>`;
                            });
                            html += `</tbody></table></div></td></tr>`;
                        }
                    });
                    html += '</tbody></table></div>';
                    container.innerHTML = html;
                });
        }

        function closeVariantModal() {
            document.getElementById('variantModal').style.display = 'none';
        }

        // Modals do not close on outside click to prevent accidental dismissal
        window.addEventListener('click', function (event) {
            // Intentionally no-op: outside clicks do not close modals
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                closeReceipt();
                closeDailyAuditModal();
            }
        });
        window.onclick = function (event) {
            // Intentionally no-op: outside clicks do not close modals
        };

        function closeCustomerHistoryModal() { document.getElementById('customerHistoryModal').style.display = 'none'; }

        function closeCustomerReviewsModal() { document.getElementById('customerReviewsModal').style.display = 'none'; }

        function closeInventoryMovementModal() {
            const modal = document.getElementById('inventoryMovementModal');
            if (modal) modal.style.display = 'none';
        }

        function viewProductMovements(data) {
            const modal = document.getElementById('inventoryMovementModal');
            if (!modal) return;

            document.getElementById('invMoveModalTitle').textContent = (data.brand ? data.brand + ' - ' : '') + (data.product_name || 'Product Details');
            document.getElementById('invMoveModalSubtitle').textContent = 'SKU: ' + (data.sku || 'N/A') + ' | Size: ' + (data.size || 'N/A') + ' | Color: ' + (data.color || 'N/A') + ' | Category: ' + (data.category || 'N/A');

            const movements = data.movements || [];
            let movementsHtml = '';

            if (movements.length > 0) {
                movements.forEach((mv, idx) => {
                    const mvType = (mv.Activity_Type || '').toUpperCase().trim();
                    const mvDate = mv.Entry_Date ? new Date(mv.Entry_Date).toLocaleString() : '—';
                    const mvRef = mv.Reference_Number || '—';
                    const mvPrev = mv.Previous_Stock;
                    const mvNew = mv.New_Stock;
                    const mvQty = parseInt(mv.Quantity || 0);
                    const mvBy = mv.Processed_By || 'System';
                    let mvTypeLabel = mvType;
                    let mvNotes = mv.Notes ? mv.Notes : '—';
                    if (mvType === 'ADJUSTMENT') {
                        const notesUp = String(mv.Notes || '').toUpperCase();
                        mvTypeLabel = notesUp.indexOf('[CANCELLED ORDER RESTORE]') !== -1 ? 'CANCELLED RESTORE' : (notesUp.indexOf('[INFO UPDATE]') !== -1 ? 'SUPPLIER UPDATE' : 'DAMAGED');
                    }
                    if (mvType === 'SALE' && ['PAYMENT VERIFICATION', 'RE-UPLOAD PROOF OF PAYMENT'].includes(String(mv.Status || '').toUpperCase().trim())) {
                        mvTypeLabel += ' (' + String(mv.Status).toUpperCase().trim() + ')';
                    }

                    let badgeColor = '#95a5a6';
                    let isNegative = false;
                    let displayQty = '+' + Math.abs(mvQty);

                    if (mvPrev !== null && mvNew !== null && mvPrev !== undefined && mvNew !== undefined) {
                        const diff = parseInt(mvNew) - parseInt(mvPrev);
                        if (diff < 0) isNegative = true;
                        displayQty = (diff >= 0 ? '+' : '-') + Math.abs(diff);
                    } else {
                        if (['SALE', 'RTV', 'RETURN_SUPPLIER'].includes(mvType)) {
                            isNegative = true;
                            displayQty = '-' + Math.abs(mvQty);
                        }
                    }

                    if (mvType === 'ADJUSTMENT') {
                        badgeColor = mvTypeLabel === 'EDIT PRODUCT' ? '#8e44ad' : (mvTypeLabel === 'CANCELLED RESTORE' ? '#27ae60' : '#f39c12');
                    }
                    switch (mvType) {
                        case 'SALE': badgeColor = '#e74c3c'; break;
                        case 'PURCHASE ORDER':
                        case 'ADD PRODUCT':
                        case 'STOCK ADDITION': badgeColor = '#27ae60'; break;
                        case 'RETURN': badgeColor = '#3498db'; break;
                        case 'EXCHANGE': badgeColor = '#9b59b6'; break;
                        case 'ADJUSTMENT': break;
                        case 'VOID':
                        case 'RTV': badgeColor = '#e67e22'; break;
                    }

                    const qtyColor = isNegative ? '#e74c3c' : '#27ae60';
                    const transitionText = (mvPrev !== null && mvNew !== null && mvPrev !== undefined && mvNew !== undefined)
                        ? `${mvPrev} &rarr; <strong>${mvNew}</strong>`
                        : '—';

                    movementsHtml += `
                        <tr>
                            <td style="font-size:0.8rem; white-space:nowrap; padding:8px 10px;">${mvDate}</td>
                            <td style="padding:8px 10px;">
                                <span style="display:inline-block; font-size:0.75rem; font-weight:700; color:${badgeColor}; background:transparent;">${mvTypeLabel || '—'}</span>
                            </td>
                            <td style="padding:8px 10px;"><code style="font-size:0.78rem;">${mvRef}</code></td>
                            <td style="text-align:center; font-weight:700; color:${qtyColor}; font-size:0.9rem; padding:8px 10px;">${displayQty}</td>
                            <td style="text-align:center; font-size:0.82rem; padding:8px 10px;">${transitionText}</td>
                            <td style="font-size:0.82rem; padding:8px 10px;">${mvBy}</td>
                            <td style="font-size:0.8rem; color:var(--text-secondary); max-width:200px; word-break:break-word; padding:8px 10px;">${mvNotes}</td>
                        </tr>
                    `;
                });
            } else {
                movementsHtml = '<tr><td colspan="7" style="text-align:center; padding:20px; color:var(--text-muted); font-style:italic;">No stock movement records found for this product variant.</td></tr>';
            }

            const html = `
                <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(130px, 1fr)); gap:10px; margin-bottom:18px;">
                    <div style="background:var(--bg-primary); padding:10px 12px; border-radius:8px; border:1px solid var(--border-color); text-align:center;">
                        <div style="font-size:0.72rem; color:var(--text-secondary); font-weight:700; text-transform:uppercase;">Current Stock</div>
                        <div style="font-size:1.15rem; font-weight:800; color:#3498db; margin-top:2px;">${(data.current_stock || 0).toLocaleString()}</div>
                    </div>
                    <div style="background:var(--bg-primary); padding:10px 12px; border-radius:8px; border:1px solid var(--border-color); text-align:center;">
                        <div style="font-size:0.72rem; color:var(--text-secondary); font-weight:700; text-transform:uppercase;">Units Sold</div>
                        <div style="font-size:1.15rem; font-weight:800; color:var(--text-primary); margin-top:2px;">${(data.units_sold || 0).toLocaleString()}</div>
                    </div>
                    <div style="background:var(--bg-primary); padding:10px 12px; border-radius:8px; border:1px solid var(--border-color); text-align:center;">
                        <div style="font-size:0.72rem; color:var(--text-secondary); font-weight:700; text-transform:uppercase;">Total In (+)</div>
                        <div style="font-size:1.15rem; font-weight:800; color:#27ae60; margin-top:2px;">+${(data.total_inflow || 0).toLocaleString()}</div>
                    </div>
                    <div style="background:var(--bg-primary); padding:10px 12px; border-radius:8px; border:1px solid var(--border-color); text-align:center;">
                        <div style="font-size:0.72rem; color:var(--text-secondary); font-weight:700; text-transform:uppercase;">Total Out (-)</div>
                        <div style="font-size:1.15rem; font-weight:800; color:#e74c3c; margin-top:2px;">-${(data.total_outflow || 0).toLocaleString()}</div>
                    </div>
                    <div style="background:var(--bg-primary); padding:10px 12px; border-radius:8px; border:1px solid var(--border-color); text-align:center;">
                        <div style="font-size:0.72rem; color:var(--text-secondary); font-weight:700; text-transform:uppercase;">Health Status</div>
                        <div style="font-size:0.85rem; font-weight:700; color:var(--text-primary); margin-top:4px;">${data.health_status || 'Healthy'}</div>
                    </div>
                </div>

                <div class="invMove-scroll-area">
                <h4 style="margin:0 0 10px 0; font-size:0.9rem; font-weight:700; color:var(--text-primary); display:flex; align-items:center; gap:6px;">
                    <i class="fas fa-history" style="color:var(--accent-primary);"></i> Stock Movement History (${movements.length})
                </h4>

                <div style="overflow-x:auto;">
                    <table class="report-table" style="width:100%; border-collapse:collapse;">
                        <thead>
                            <tr>
                                <th style="padding:8px 10px; font-size:0.72rem;">Date &amp; Time</th>
                                <th style="padding:8px 10px; font-size:0.72rem;">Activity Type</th>
                                <th style="padding:8px 10px; font-size:0.72rem;">Reference #</th>
                                <th style="padding:8px 10px; font-size:0.72rem; text-align:center;">Change</th>
                                <th style="padding:8px 10px; font-size:0.72rem; text-align:center;">Stock Level</th>
                                <th style="padding:8px 10px; font-size:0.72rem;">Processed By</th>
                                <th style="padding:8px 10px; font-size:0.72rem;">Notes / Reason</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${movementsHtml}
                        </tbody>
                    </table>
                </div>
                </div>
            `;

            document.getElementById('invMoveModalBody').innerHTML = html;
            modal.style.display = 'block';
        }

        function viewCustomerOrderHistory(custId, name) {
            const modal = document.getElementById('customerHistoryModal');
            const title = document.getElementById('custHistoryTitle');
            const container = document.getElementById('custHistoryContent');
            if (!modal || !container) {
                console.error('Order History modal elements missing', { modal: !!modal, container: !!container });
                return;
            }
            if (title) title.textContent = name + "'s Order History";
            container.innerHTML = '<p style="text-align:center;">Loading...</p>';
            modal.style.display = 'block';

            const customerOrdersUrl = window.location.pathname + '?get_customer_orders=' + encodeURIComponent(custId);

            fetch(customerOrdersUrl, {
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json'
                }
            })
                .then(r => {
                    if (!r.ok) {
                        return r.text().then(text => {
                            throw new Error(`HTTP ${r.status}: ${text.substring(0, 200)}`);
                        });
                    }
                    const contentType = r.headers.get('Content-Type') || '';
                    if (!contentType.toLowerCase().includes('application/json')) {
                        return r.text().then(text => {
                            throw new Error(`Expected JSON, got HTML/text response: ${text.substring(0, 200)}`);
                        });
                    }
                    return r.json();
                })
                .then(data => {
                    if (!Array.isArray(data)) {
                        throw new Error('Unexpected response format');
                    }
                    if (data.length === 0) {
                        container.innerHTML = '<p style="text-align:center; padding: 20px;">No orders found for this customer.</p>';
                        return;
                    }
                    let html = '<table class="report-table"><thead><tr><th>Date</th><th>TXN #</th><th>Order Type</th><th>Payment</th><th>Status</th><th>Total</th></tr></thead><tbody>';
                    data.forEach(o => {
                        html += `<tr>
                            <td>${o.Sale_Date || 'N/A'}</td>
                            <td><strong>${o.Transaction_Number || o.Activity_Number || 'N/A'}</strong></td>
                            <td>${o.Order_Type || 'N/A'}</td>
                            <td>${o.Payment_Method || 'N/A'}</td>
                            <td><span class="status-badge status-${(o.Status || 'unknown').toLowerCase()}">${o.Status || 'Unknown'}</span></td>
                            <td>₱${o.Total !== undefined ? parseFloat(o.Total).toLocaleString() : '0.00'}</td>
                        </tr>`;
                    });
                    html += '</tbody></table>';
                    container.innerHTML = html;
                })
                .catch(err => {
                    console.error('Order history load error:', err);
                    container.innerHTML = `<p style="text-align:center; color:red; padding: 20px;">Error loading order history: ${err.message}</p>`;
                });
        }

        function viewCustomerReviews(custId, name) {
            const modal = document.getElementById('customerReviewsModal');
            const title = document.getElementById('custReviewsTitle');
            const container = document.getElementById('custReviewsContent');
            if (!modal || !container) {
                console.error('Customer Reviews modal elements missing', { modal: !!modal, container: !!container });
                return;
            }
            if (title) title.textContent = name + "'s Customer Reviews";
            container.innerHTML = '<p style="text-align:center;">Loading...</p>';
            modal.style.display = 'block';
            const customerReviewsUrl = window.location.pathname + '?get_customer_reviews=' + encodeURIComponent(custId);
            fetch(customerReviewsUrl, {
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json'
                }
            })
                .then(r => {
                    if (!r.ok) {
                        return r.text().then(text => {
                            throw new Error(`HTTP ${r.status}: ${text.substring(0, 200)}`);
                        });
                    }
                    const contentType = r.headers.get('Content-Type') || '';
                    if (!contentType.toLowerCase().includes('application/json')) {
                        return r.text().then(text => {
                            throw new Error(`Expected JSON, got HTML/text response: ${text.substring(0, 200)}`);
                        });
                    }
                    return r.json();
                })
                .then(data => {
                    if (data.length === 0) {
                        container.innerHTML = '<p style="text-align:center; padding: 20px;">No reviews found for this customer.</p>';
                        return;
                    }
                    let html = '<table class="report-table"><thead><tr><th>Date</th><th>Product</th><th>Rating</th><th>Comment</th></tr></thead><tbody>';
                    data.forEach(r => {
                        const stars = '★'.repeat(Math.max(0, Math.min(5, parseInt(r.Rating || 0)))) + '☆'.repeat(Math.max(0, 5 - Math.max(0, Math.min(5, parseInt(r.Rating || 0)))));
                        html += `<tr>
                    <td>${r.Created_At}</td>
                            <td>${r.Brand ? r.Brand + ' - ' : ''}${r.Product_Name || 'N/A'}</td>
                            <td>${stars}</td>
                            <td>${r.Comment ? r.Comment : 'No comment'}</td>
                        </tr>`;
                    });
                    html += '</tbody></table>';
                    container.innerHTML = html;
                })
                .catch(err => {
                    container.innerHTML = '<p style="text-align:center; color:red; padding: 20px;">Error loading custom            er reviews.</p>';
                });
        }

        window.viewCustomerOrderHistory = viewCustomerOrderHistory;
        window.viewCustomerReviews = viewCustomerReviews;
    </script>

    <!-- Audit Event Details Modal -->
    <div id="auditEventModal" class="modal"
        style="display:none; position: fixed; z-index: 2000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.4);">
        <div class="rpt-modal-content w-60" style="max-width: 950px; width: 92%;">
            <div class="rpt-modal-header">
                <h2 id="auditEventTitle">Audit Event Details</h2>
                <span onclick="closeAuditEventModal()" class="rpt-modal-close">&times;</span>
            </div>
            <div class="rpt-modal-body" style="padding: 20px;">
                <div id="auditEventInfo" style="margin-bottom: 16px;"></div>
                <div id="auditEventItems"></div>
                <div id="auditEventSales"></div>
            </div>
            <div class="rpt-modal-footer">
                <button onclick="closeAuditEventModal()" class="btn btn-secondary">Close</button>
            </div>
        </div>
    </div>

    <!-- Daily Inventory Audit Details Modal -->
    <div id="dailyAuditModal" class="modal"
        style="display:none; position: fixed; z-index: 2000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.4);">
        <div class="rpt-modal-content w-80">
            <div class="rpt-modal-header">
                <h2 id="dailyAuditDetailTitle">Daily Inventory Audit Details</h2>
                <span onclick="closeDailyAuditModal()" class="rpt-modal-close">&times;</span>
            </div>
            <div class="rpt-modal-body" style="padding: 20px;">
                <div id="dailyAuditSummaryInfo" style="margin-bottom: 10px;"></div>
                <div id="dailyAuditDetailsContent"><p style="text-align:center; padding:24px; color:var(--text-secondary);">Loading details...</p></div>
            </div>
            <div class="rpt-modal-footer">
                <button onclick="closeDailyAuditModal()" class="btn btn-secondary">Close</button>
            </div>
        </div>
    </div>

    <!-- Sale Details Modal -->
    <div id="saleDetailsModal" class="modal"
        style="display:none; position: fixed; z-index: 2000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.4);">
        <div class="rpt-modal-content w-60">
            <div class="rpt-modal-header">
                <h2>Sale Details</h2>
                <span onclick="closeSaleModal()" class="rpt-modal-close">&times;</span>
            </div>
            <div id="saleDetailsContent">
                <!-- Loaded via AJAX -->
            </div>
            <div class="rpt-modal-footer">
                <button onclick="closeSaleModal()" class="btn btn-secondary">Close</button>
            </div>
        </div>
    </div>

    <!-- Product Variants Modal -->
    <div id="variantModal" class="modal"
        style="display:none; position: fixed; z-index: 2000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.4);">
        <div class="rpt-modal-content w-80" style="max-width:900px; width:92%;">
            <div class="rpt-modal-header">
                <h2 id="variantTitle">Product Variants</h2>
                <span onclick="closeVariantModal()" class="rpt-modal-close">&times;</span>
            </div>
            <div id="variantContent">
                <!-- Loaded via AJAX -->
            </div>
        </div>
    </div>



    <!-- Customer History Modal -->
    <div id="customerHistoryModal" class="modal"
        style="display:none; position: fixed; z-index: 2000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.4);">
        <div class="rpt-modal-content w-70">
            <div class="rpt-modal-header">
                <h2 id="custHistoryTitle">Customer Order History</h2>
                <span onclick="closeCustomerHistoryModal()" class="rpt-modal-close">&times;</span>
            </div>
            <div id="custHistoryContent" class="rpt-modal-body">
                <!-- Loaded via AJAX -->
            </div>
        </div>
    </div>

    <!-- Customer Reviews Modal -->
    <div id="customerReviewsModal" class="modal"
        style="display:none; position: fixed; z-index: 2000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.4);">
        <div class="rpt-modal-content w-70">
            <div class="rpt-modal-header">
                <h2 id="custReviewsTitle">Customer Reviews</h2>
                <span onclick="closeCustomerReviewsModal()" class="rpt-modal-close">&times;</span>
            </div>
            <div id="custReviewsContent" class="rpt-modal-body">
                <!-- Loaded via AJAX -->
            </div>
        </div>
    </div>

    <!-- Inventory Movement Details Modal -->
    <div id="inventoryMovementModal" class="modal"
        style="display:none; position: fixed; z-index: 2000; left: 0; top: 0; width: 100%; height: 100%; overflow: auto; background-color: rgba(0,0,0,0.5);">
        <div class="rpt-modal-content w-80"
            style="max-width: 980px; width: 92%; margin: 30px auto; border-radius: 12px; background: var(--bg-card); box-shadow: 0 10px 30px rgba(0,0,0,0.5); overflow: hidden;">
            <div class="rpt-modal-header"
                style="padding: 16px 20px; display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid var(--border-color); background: var(--bg-primary);">
                <div>
                    <h2 id="invMoveModalTitle"
                        style="margin:0; font-size:1.15rem; font-weight:700; color:var(--text-primary);">Product
                        Inventory Movements</h2>
                    <p id="invMoveModalSubtitle"
                        style="margin:3px 0 0 0; font-size:0.8rem; color:var(--text-secondary);"></p>
                </div>
                <span onclick="closeInventoryMovementModal()" class="rpt-modal-close"
                    style="font-size:22px; cursor:pointer; color:var(--text-secondary);">&times;</span>
            </div>

            <div id="invMoveModalBody" style="padding: 20px; max-height: 70vh; overflow-y: auto;">
                <!-- Loaded by JS -->
            </div>
        </div>
    </div>

    <script>
        // Print and Export handlers for reports
        document.addEventListener('DOMContentLoaded', function () {
            const printButtons = document.querySelectorAll('.print-btn');
            const exportButtons = document.querySelectorAll('.excel-btn');
            printButtons.forEach(btn => btn.addEventListener('click', handlePrint));
            exportButtons.forEach(btn => btn.addEventListener('click', handleExport));

            function getFilterSummary() {
                const dateFrom = document.querySelector('input[name="date_from"]')?.value || '';
                const dateTo = document.querySelector('input[name="date_to"]')?.value || '';
                const activityFilter = document.querySelector('select[name="activity_filter"]')?.selectedOptions[0]?.text || '';
                const statusFilter = document.querySelector('select[name="status_filter"]')?.selectedOptions[0]?.text || '';
                const brandFilter = document.querySelector('select[name="brand_filter"]')?.selectedOptions[0]?.text || '';
                const parts = [];
                if (dateFrom || dateTo) parts.push('Period: ' + (dateFrom && dateTo ? dateFrom + ' to ' + dateTo : (dateFrom || dateTo)));
                if (activityFilter) parts.push('Activity: ' + activityFilter);
                if (statusFilter) parts.push('Status: ' + statusFilter);
                if (brandFilter) parts.push('Brand: ' + brandFilter);
                return parts.join(' | ') || 'All Records';
            }

            function handlePrint(event) {
                if (event) event.preventDefault();

                // If paginated, reload with full table first
                const currentUrl = new URL(window.location.href);
                if (currentUrl.searchParams.get('render_full_table') !== '1') {
                    currentUrl.searchParams.set('render_full_table', '1');
                    currentUrl.searchParams.set('auto_print', '1');
                    currentUrl.searchParams.delete('p');
                    window.location.href = currentUrl.toString();
                    return;
                }

                window.print();
            }

            if (new URLSearchParams(window.location.search).get('auto_print') === '1') {
                const cleanUrl = new URL(window.location.href);
                cleanUrl.searchParams.delete('auto_print');
                window.history.replaceState({}, '', cleanUrl.toString());
                setTimeout(() => {
                    handlePrint(null);
                }, 300);
            }

            function removeColumn(table, colIndex) {
                const rows = table.querySelectorAll('tr');
                rows.forEach(row => {
                    if (row.children[colIndex]) row.removeChild(row.children[colIndex]);
                });
            }

            function handleExport(event) {
                if (event) event.preventDefault();
                const tables = document.querySelectorAll('.report-table');
                if (!tables || tables.length === 0) { alert('No data to export for the selected filters.'); return; }
                const filenameParts = [<?php echo json_encode($reportTitle); ?>,
                    (document.querySelector('input[name="date_from"]')?.value || ''),
                    (document.querySelector('input[name="date_to"]')?.value || ''),
                    'by', <?php echo json_encode($Full_Name); ?>];
                const filename = filenameParts.filter(Boolean).join('_').replace(/\s+/g, '_') + '.csv';

                const rows = [];
                tables.forEach((table) => {
                    const prevH4 = table.closest('.report-table-wrapper')?.previousElementSibling;
                    if (prevH4 && prevH4.tagName === 'H4') {
                        if (rows.length > 0) rows.push(['']);
                        rows.push(['"' + prevH4.innerText.trim().replace(/"/g, '""') + '"']);
                    }
                    const headerCells = Array.from(table.querySelectorAll('thead th')).filter(th => !th.classList.contains('no-print'));
                    if (headerCells.length) {
                        rows.push(headerCells.map(h => '"' + h.innerText.trim().replace(/"/g, '""') + '"').join(','));
                    }
                    const trs = table.querySelectorAll('tbody tr');
                    trs.forEach(tr => {
                        const cells = Array.from(tr.querySelectorAll('td')).filter((td, idx) => {
                            const th = table.querySelectorAll('thead th')[idx];
                            return th && !th.classList.contains('no-print');
                        });
                        if (cells.length) {
                            rows.push(cells.map(c => '"' + c.innerText.trim().replace(/"/g, '""') + '"').join(','));
                        }
                    });
                });

                const csv = rows.join('\r\n');
                const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = filename;
                document.body.appendChild(a);
                a.click();
                setTimeout(() => { document.body.removeChild(a); URL.revokeObjectURL(url); }, 1000);
            }
        });
    </script>

    <script>
    </script>
