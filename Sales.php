<?php
session_start();
date_default_timezone_set('Asia/Manila');
if (!isset($_SESSION['User_id'])) {
    header("Location: login.php");
    exit;
}


require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

$User_id = $_SESSION['User_id'];
$Role = strtoupper($_SESSION['Role'] ?? 'CASHIER');
$First_Name = $_SESSION['First_Name'] ?? '';
$Last_Name = $_SESSION['Last_Name'] ?? '';

checkAccess(['ADMIN', 'CASHIER', 'INVENTORY_STAFF']);

$success_msg = '';
$error_msg = '';

// ─────────────────────────────────────────────────────────────────
// AJAX: Return a sale item
// ─────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'return_sale') {
    header('Content-Type: application/json');

    $sale_id = (int) ($_POST['sale_id'] ?? 0);
    $reason = trim($_POST['reason'] ?? 'Customer return');
    $confirm_pass = $_POST['confirm_password'] ?? '';
    $items_raw = $_POST['items'] ?? '[]';

    if (!$sale_id) {
        echo json_encode(['success' => false, 'message' => 'Invalid request.']);
        exit;
    }
    if ($confirm_pass === '') {
        echo json_encode(['success' => false, 'message' => 'Password confirmation is required.']);
        exit;
    }

    // Verify current user's password
    $pwStmt = $conn->prepare("SELECT Password_Hash FROM users WHERE User_ID = ? AND Status = 'ACTIVE' LIMIT 1");
    $pwStmt->execute([$User_id]);
    $pwHash = $pwStmt->fetchColumn();
    if (!$pwHash || !password_verify($confirm_pass, $pwHash)) {
        echo json_encode(['success' => false, 'message' => 'Incorrect password. Return cancelled.']);
        exit;
    }

    $itemsToReturn = json_decode($items_raw, true);
    if (!is_array($itemsToReturn) || count($itemsToReturn) === 0) {
        echo json_encode(['success' => false, 'message' => 'No items selected for return.']);
        exit;
    }

    try {
        $conn->beginTransaction();

        $processor = trim($First_Name . ' ' . $Last_Name);
        $totalCredit = 0.00;
        $totalCreditDiscount = 0.00;
        $origSku = '';
        $new_item_ids = [];

        $saleDiscountStmt = $conn->prepare("SELECT Subtotal, Discount_Amount, Promo_Discount FROM sales WHERE Sale_ID = ? LIMIT 1");
        $saleDiscountStmt->execute([$sale_id]);
        $saleDiscountInfo = $saleDiscountStmt->fetch(PDO::FETCH_ASSOC);
        $saleSubtotal = (float) ($saleDiscountInfo['Subtotal'] ?? 0);
        $saleDiscountTotal = (float) ($saleDiscountInfo['Discount_Amount'] ?? 0)
            + (float) ($saleDiscountInfo['Promo_Discount'] ?? 0);

        foreach ($itemsToReturn as $retItem) {
            $item_id = (int) $retItem['item_id'];
            $qty = (int) $retItem['qty'];
            $reason = trim($retItem['reason']);
            // Classify condition based on keywords in typed reason
            $isDefective = preg_match('/defect|damage|sira|broken|issue|reject|void|rtv|gasgas|basag|butas/i', $reason);
            $condition = $isDefective ? 'DEFECTIVE' : 'GOOD';

            // Fetch transaction item details
            $stmt = $conn->prepare("
                SELECT si.*, pv.Variant_ID, pv.SKU, p.Product_Name, p.Cost_Price,
                       s.Transaction_Number, s.Status as Sale_Status,
                       s.Subtotal as Sale_Subtotal,
                       s.Discount_Amount as Sale_Discount_Amount,
                       s.Promo_Discount as Sale_Promo_Discount
                FROM sales_item si
                JOIN sales s ON si.Sale_ID = s.Sale_ID
                JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
                JOIN products p ON pv.Product_ID = p.Product_ID
                WHERE si.Item_ID = ? AND si.Sale_ID = ?
                LIMIT 1
            ");
            $stmt->execute([$item_id, $sale_id]);
            $item = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$item)
                throw new Exception("Sale item ID $item_id not found.");
           if (!in_array(strtoupper($item['Sale_Status']), ['COMPLETED', 'DELIVERED']))
    throw new Exception("Only completed or delivered sales can be returned.");
            if ($item['Status'] !== 'SOLD')
                throw new Exception("Item {$item['SKU']} has already been returned or exchanged.");
            if ($qty < 1 || $qty > $item['Quantity'])
                throw new Exception("Invalid quantity for SKU {$item['SKU']}.");

            if ($origSku === '') {
                $origSku = $item['SKU'];
            }

            // Split line item if returning partial quantity
            if ($qty < $item['Quantity']) {
                $remainingQty = $item['Quantity'] - $qty;
                // Update original row with remaining sold quantity
                $conn->prepare("UPDATE sales_item SET Quantity = ? WHERE Item_ID = ?")->execute([$remainingQty, $item_id]);

                // Insert new row for returned quantity
                $insItem = $conn->prepare("
                    INSERT INTO sales_item (Sale_ID, Variant_ID, Quantity, Price, Status)
                    VALUES (?, ?, ?, ?, 'RETURNED')
                ");
                $insItem->execute([$sale_id, $item['Variant_ID'], $qty, $item['Price']]);
                $target_item_id = $conn->lastInsertId();
            } else {
                // Update existing row status
                $conn->prepare("UPDATE sales_item SET Status = 'RETURNED' WHERE Item_ID = ?")->execute([$item_id]);
                $target_item_id = $item_id;
            }

            $new_item_ids[] = $target_item_id;

            $grossItemAmount = $qty * (float) $item['Price'];
            $itemDiscount = 0.0;
            if ($saleSubtotal > 0 && $saleDiscountTotal > 0) {
                $itemDiscount = $saleDiscountTotal * ($grossItemAmount / $saleSubtotal);
            }
            // Credit uses the original gross paid price; discount is applied separately in POS.
            $itemCredit = $grossItemAmount;
            $totalCredit += $itemCredit;
            $totalCreditDiscount += $itemDiscount;

            $variant_id = $item['Variant_ID'];

            // Fetch current stock
            $prevStockStmt = $conn->prepare("SELECT Quantity_In_Stock FROM inventory WHERE Variant_ID = ?");
            $prevStockStmt->execute([$variant_id]);
            $prevStock = (int) $prevStockStmt->fetchColumn();

            // 1. GOOD CONDITION: Add back to inventory
            if ($condition === 'GOOD') {
                $newStock = $prevStock + $qty;
                $conn->prepare("UPDATE inventory SET Quantity_In_Stock = Quantity_In_Stock + ? WHERE Variant_ID = ?")
                    ->execute([$qty, $variant_id]);

                // Log adjustment activity
                $transStmt = $conn->prepare("
                    INSERT INTO `activity` (Activity_Type, Activity_Number, Processed_By, Received_By, Reference_ID, Status, Notes)
                    VALUES ('RETURN', ?, ?, 0, ?, 'COMPLETED', ?)
                ");
                $transNumber = generateActivityNumber($conn);
                $rtvReason = "Customer Return (Good Condition) from Sale #{$item['Transaction_Number']}. Reason: $reason";
                $transStmt->execute([$transNumber, $User_id, $sale_id, $rtvReason]);
                $trans_id = $conn->lastInsertId();

                $conn->prepare("
                    INSERT INTO activity_details (Activity_ID, Variant_ID, Quantity, Previous_Stock, New_Stock, Unit_Price)
                    VALUES (?, ?, ?, ?, ?, ?)
                ")->execute([$trans_id, $variant_id, $qty, $prevStock, $newStock, $item['Price']]);
            }
            // 2. DEFECTIVE CONDITION: Create RTV Record directly (Do NOT add back to inventory)
            else {
                $supplierIdStmt = $conn->prepare("
                    SELECT po.Supplier_ID FROM purchase_orders po
                    WHERE po.Variant_ID = ? AND po.Status = 'RECEIVED'
                    ORDER BY po.Received_Date DESC LIMIT 1
                ");
                $supplierIdStmt->execute([$variant_id]);
                $supplier_id = (int) ($supplierIdStmt->fetchColumn() ?: 1);

                $rtvStatus = ($Role === 'ADMIN') ? 'RETURNED' : 'PENDING';

                $rtvStmt = $conn->prepare("
                    INSERT INTO rtv_records (Variant_ID, Supplier_ID, Quantity, Reason, Processor, Status, Created_At, Sale_ID)
                    VALUES (?, ?, ?, ?, ?, ?, NOW(), ?)
                ");
                $rtvReason = "Customer Return (Defective) from Sale #{$item['Transaction_Number']}. Reason: $reason";
                $rtvStmt->execute([$variant_id, $supplier_id, $qty, $rtvReason, $processor, $rtvStatus, $sale_id]);
                $rtv_id = $conn->lastInsertId();

                // Log adjustment activity (previous stock and new stock remain identical since it's defective)
                $transStmt = $conn->prepare("
                    INSERT INTO `activity` (Activity_Type, Activity_Number, Processed_By, Received_By, Reference_ID, Status, Notes)
                    VALUES ('RETURN', ?, ?, 0, ?, 'COMPLETED', ?)
                ");
                $transNumber = generateActivityNumber($conn);
                $transStmt->execute([$transNumber, $User_id, $sale_id, "Customer return. RTV-$rtv_id created ($rtvStatus). $rtvReason"]);
                $trans_id = $conn->lastInsertId();

                $conn->prepare("
                    INSERT INTO activity_details (Activity_ID, Variant_ID, Quantity, Previous_Stock, New_Stock, Unit_Price)
                    VALUES (?, ?, ?, ?, ?, ?)
                ")->execute([$trans_id, $variant_id, $qty, $prevStock, $prevStock, $item['Price']]);
            }
        }

        // Update overall sales status to RETURNED if all items are returned
        $unreturnedCount = $conn->prepare("
            SELECT COUNT(*) FROM sales_item
            WHERE Sale_ID = ? AND Status NOT IN ('RETURNED','VOIDED','EXCHANGED')
        ");
        $unreturnedCount->execute([$sale_id]);
        if ((int) $unreturnedCount->fetchColumn() === 0) {
            $exchangedCount = $conn->prepare("SELECT COUNT(*) FROM sales_item WHERE Sale_ID = ? AND Status = 'EXCHANGED'");
            $exchangedCount->execute([$sale_id]);
            $newStatus = ((int) $exchangedCount->fetchColumn() > 0) ? 'EXCHANGED' : 'RETURNED';
            $conn->prepare("UPDATE sales SET Status = ? WHERE Sale_ID = ?")->execute([$newStatus, $sale_id]);
        }

        $conn->commit();

        echo json_encode([
            'success' => true,
            'message' => "Items returned successfully.",
            'credit' => $totalCredit,
            'credit_discount' => $totalCreditDiscount,
            'orig_sku' => $origSku,
            'item_id' => implode(',', $new_item_ids),
            'sale_id' => $sale_id
        ]);
    } catch (Exception $e) {
        if ($conn->inTransaction())
            $conn->rollBack();
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ─────────────────────────────────────────────────────────────────
// AJAX: Cancel an exchange in progress (simply close session, keep return audit intact)
// ─────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cancel_exchange') {
    header('Content-Type: application/json');
    echo json_encode(['success' => true, 'message' => 'Exchange cancelled. Return record remains saved as Returned.']);
    exit;
}
// ─────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'void_sale') {
    header('Content-Type: application/json');

    if (!in_array($Role, ['ADMIN', 'CASHIER'])) {
        echo json_encode(['success' => false, 'message' => 'Not authorized.']);
        exit;
    }

    $sale_id = (int) ($_POST['sale_id'] ?? 0);
    $reason = trim($_POST['reason'] ?? '');
    $confirm_pass = $_POST['confirm_password'] ?? '';

    if (!$sale_id || !$reason) {
        echo json_encode(['success' => false, 'message' => 'Sale ID and reason are required.']);
        exit;
    }
    if ($confirm_pass === '') {
        echo json_encode(['success' => false, 'message' => 'Password confirmation is required.']);
        exit;
    }

    // ── Verify the current user's password ──
    $pwStmt = $conn->prepare("SELECT Password_Hash FROM users WHERE User_ID = ? AND Status = 'ACTIVE' LIMIT 1");
    $pwStmt->execute([$User_id]);
    $pwHash = $pwStmt->fetchColumn();
    if (!$pwHash || !password_verify($confirm_pass, $pwHash)) {
        echo json_encode(['success' => false, 'message' => 'Incorrect password. Void cancelled.']);
        exit;
    }

    try {
        $conn->beginTransaction();

        // Fetch the sale
       $saleStmt = $conn->prepare("SELECT * FROM sales WHERE Sale_ID = ? AND Status IN ('COMPLETED','PENDING','DELIVERED') LIMIT 1");
        $saleStmt->execute([$sale_id]);
        $sale = $saleStmt->fetch(PDO::FETCH_ASSOC);

        if (!$sale)
            throw new Exception("Sale not found or cannot be voided.");

        $isOnline = ($sale['is_Online'] === 'Yes' || strtoupper(trim((string) ($sale['is_Online'] ?? 'No'))) === 'YES');
        if ($isOnline) {
            throw new Exception("Online orders cannot be voided.");
        }

        // Enforce same-day void restriction
        $saleDateStr = date('Y-m-d', strtotime($sale['Sale_Date']));
        $todayDateStr = date('Y-m-d');
        if ($saleDateStr !== $todayDateStr) {
            throw new Exception("Voiding is only permitted on the same day the transaction was made ($saleDateStr).");
        }

        // Mark sale as VOIDED
        $conn->prepare("UPDATE sales SET Status = 'VOIDED' WHERE Sale_ID = ?")->execute([$sale_id]);

        // Mark all items as VOIDED
        $conn->prepare("UPDATE sales_item SET Status = 'VOIDED' WHERE Sale_ID = ?")->execute([$sale_id]);

        // Restore inventory for each item
        $itemsStmt = $conn->prepare("SELECT si.Variant_ID, si.Quantity FROM sales_item si WHERE si.Sale_ID = ?");
        $itemsStmt->execute([$sale_id]);
        $voidItems = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($voidItems as $it) {
            $conn->prepare("UPDATE inventory SET Quantity_In_Stock = Quantity_In_Stock + ? WHERE Variant_ID = ?")
                ->execute([$it['Quantity'], $it['Variant_ID']]);
        }

        // ── Log void transaction (VOID type, VOID- prefix) ──
        $transNumber = generateActivityNumber($conn);
        $processor = trim($First_Name . ' ' . $Last_Name);
        $notes = "[VOID] Sale #{$sale['Transaction_Number']} voided by {$processor}. Reason: {$reason}";

        $conn->prepare("
            INSERT INTO `activity`
                (Activity_Type, Activity_Number, Processed_By, Received_By, Reference_ID, Status, Notes)
            VALUES
                ('VOID', ?, ?, 0, ?, 'COMPLETED', ?)
        ")->execute([$transNumber, $User_id, $sale_id, $notes]);

        $conn->commit();

        echo json_encode([
            'success' => true,
            'message' => "Transaction {$sale['Transaction_Number']} has been voided and inventory restored.",
            'sale_id' => $sale_id,
            'txn_num' => $sale['Transaction_Number'],
        ]);
    } catch (Exception $e) {
        if ($conn->inTransaction())
            $conn->rollBack();
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// ─────────────────────────────────────────────────────────────────
// AJAX: Get items for a sale (expand row)
// ─────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['ajax_items'])) {
    header('Content-Type: application/json');
    $sale_id = (int) ($_GET['sale_id'] ?? 0);
    if (!$sale_id) {
        echo json_encode([]);
        exit;
    }

    $stmt = $conn->prepare("
        SELECT si.Item_ID, si.Quantity, si.Price, si.Subtotal, si.Status AS Item_Status,
               p.Product_Name, p.Brand, p.Cost_Price, p.Image_Path,
               pv.SKU, sz.Size, sz.Size_Unit, col.Color_Name, cat.Category_Name,
               s.Sale_ID, s.Transaction_Number, s.Sale_Date, s.Status AS Sale_Status,
               s.Total AS Sale_Total, s.Subtotal AS Sale_Subtotal,
               s.Discount_Amount AS Sale_Discount, s.Promo_Discount AS Sale_Promo_Discount,
               s.is_Online,
               (DATE(s.Sale_Date) = CURDATE()) AS Is_Today
        FROM sales_item si
        JOIN sales s ON si.Sale_ID = s.Sale_ID
        JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
        JOIN products p ON pv.Product_ID = p.Product_ID
        LEFT JOIN category cat ON p.Category_ID = cat.Category_ID
        LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
        LEFT JOIN colors col ON pv.Color_ID = col.Color_ID
        WHERE si.Sale_ID = ?
        ORDER BY si.Item_ID ASC
    ");
    $stmt->execute([$sale_id]);
    echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['ajax_exchange_receipt'])) {
    header('Content-Type: application/json');
    $sale_id = (int) ($_GET['sale_id'] ?? 0);
    if (!$sale_id) {
        echo json_encode(['success' => false, 'message' => 'Invalid request.']);
        exit;
    }

    $activityStmt = $conn->prepare("
        SELECT a.Activity_ID, a.Activity_Number, a.Transaction_Date, a.Processed_By, a.Reference_ID,
               a.Is_Exchange, a.Exchange_Item_ID, a.Exchange_Credit, a.Exchange_Difference,
               a.Notes, CONCAT(u.First_Name, ' ', u.Last_Name) AS Cashier
        FROM activity a
        LEFT JOIN users u ON a.Processed_By = u.User_ID
        WHERE a.Activity_Type = 'EXCHANGE' AND a.Reference_ID = ?
        ORDER BY a.Transaction_Date DESC, a.Activity_ID DESC
        LIMIT 1
    ");
    $activityStmt->execute([$sale_id]);
    $activity = $activityStmt->fetch(PDO::FETCH_ASSOC);

    if (!$activity) {
        echo json_encode(['success' => false, 'message' => 'No exchange receipt found.']);
        exit;
    }

    $originalSaleNumber = null;
    $originalSaleId = (int) ($activity['Reference_ID'] ?: 0);
    if ($originalSaleId) {
        $origSaleStmt = $conn->prepare("SELECT Transaction_Number FROM sales WHERE Sale_ID = ? LIMIT 1");
        $origSaleStmt->execute([$originalSaleId]);
        $originalSaleNumber = $origSaleStmt->fetchColumn();
    }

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
    $returnedItemsStmt->execute([$originalSaleId ?: $sale_id]);
    $returnedItems = $returnedItemsStmt->fetchAll(PDO::FETCH_ASSOC);

    $replacementItemsStmt = $conn->prepare("
        SELECT ad.Quantity, ad.Unit_Price AS Price,
               p.Product_Name, p.Brand, pv.SKU,
               sz.Size, sz.Size_Unit, col.Color_Name
        FROM activity_details ad
        JOIN product_variants pv ON ad.Variant_ID = pv.Variant_ID
        JOIN products p ON pv.Product_ID = p.Product_ID
        LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
        LEFT JOIN colors col ON pv.Color_ID = col.Color_ID
        WHERE ad.Activity_ID = ?
        ORDER BY ad.Detail_ID ASC
    ");
    $replacementItemsStmt->execute([$activity['Activity_ID']]);
    $replacementItems = $replacementItemsStmt->fetchAll(PDO::FETCH_ASSOC);

    $exchangeData = [];
    if (!empty($activity['Notes'])) {
        $decodedNotes = json_decode($activity['Notes'], true);
        if (is_array($decodedNotes)) {
            $exchangeData = $decodedNotes;
        }
    }

    echo json_encode([
        'success' => true,
        'receipt' => [
            'transaction_number' => $activity['Activity_Number'],
            'original_sale_number' => $originalSaleNumber,
            'sale_date' => $activity['Transaction_Date'],
            'cashier' => $activity['Cashier'] ?: '—',
            'payment_method' => $exchangeData['payment_method'] ?? '—',
            'reference_number' => $exchangeData['reference_number'] ?? '',
            'amount_paid' => (float) ($exchangeData['amount_paid'] ?? 0),
            'change_amount' => (float) ($exchangeData['change_amount'] ?? 0),
            'exchange_credit' => (float) ($activity['Exchange_Credit'] ?? 0),
            'exchange_difference' => (float) ($activity['Exchange_Difference'] ?? 0),
            'returned_items' => $returnedItems,
            'replacement_items' => $replacementItems,
        ]
    ]);
    exit;
}

// ─────────────────────────────────────────────────────────────────
// FILTERS
// ─────────────────────────────────────────────────────────────────
$search = trim($_GET['search'] ?? '');
$dateFrom = $_GET['date_from'] ?? '';
$dateTo = $_GET['date_to'] ?? '';
$statusFilt = $_GET['status'] ?? 'all';
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 20;
$offset = ($page - 1) * $perPage;

// Build WHERE (against the sales table directly)
$where = [];
$params = [];

if ($dateFrom !== '') {
    $where[] = "s.Sale_Date >= :df";
    $params[':df'] = $dateFrom . ' 00:00:00';
}
if ($dateTo !== '') {
    $where[] = "s.Sale_Date <= :dt";
    $params[':dt'] = $dateTo . ' 23:59:59';
}

// for Total details
if ($statusFilt === 'EXCHANGED') {
    $where[] = "(
        (s.Status = 'EXCHANGED' OR s.Sale_ID IN (SELECT DISTINCT Sale_ID FROM sales_item WHERE Status = 'EXCHANGED'))
        AND s.Status NOT IN ('VOIDED','CANCELLED')
    )";
} elseif ($statusFilt === 'RETURNED') {
    $where[] = "(
        (s.Status IN ('RETURNED', 'REFUNDED') OR s.Sale_ID IN (SELECT DISTINCT Sale_ID FROM sales_item WHERE Status = 'RETURNED'))
        AND NOT EXISTS (SELECT 1 FROM sales_item exchanged_si WHERE exchanged_si.Sale_ID = s.Sale_ID AND exchanged_si.Status = 'EXCHANGED')
        AND s.Status NOT IN ('VOIDED','CANCELLED')
    )";
} elseif ($statusFilt === 'PENDING') {
    $where[] = "s.Status IN ('PENDING','CONFIRMED','PREPARING ORDER','PREPARING TO SHIP','RIDER ASSIGNED','READY_FOR_PICKUP','OUT FOR DELIVERY','AWAITING_RIDER','Payment Verification','PAYMENT_VERIFICATION')";
} elseif ($statusFilt === 'COMPLETED') {
    $where[] = "s.Status IN ('COMPLETED','DELIVERED')";
} elseif ($statusFilt === 'VOIDED') {
    $where[] = "s.Status IN ('VOIDED','CANCELLED')";
} elseif ($statusFilt !== 'all') {
    $where[] = "s.Status = :status";
    $params[':status'] = $statusFilt;
}

if ($search !== '') {
    $where[] = "(
        s.Transaction_Number LIKE :s1
        OR COALESCE(c.FB_Name, CONCAT(c.First_Name,' ',c.Last_Name)) LIKE :s2
        OR COALESCE(CONCAT(h.First_Name,' ',h.Last_Name), 'Unassigned') LIKE :s3
    )";
    $params[':s1'] = "%$search%";
    $params[':s2'] = "%$search%";
    $params[':s3'] = "%$search%";
}

$whereSQL = !empty($where) ? implode(" AND ", $where) : "1=1";

$actParams = [
    ':act_df' => ($dateFrom !== '' ? $dateFrom . ' 00:00:00' : '1000-01-01 00:00:00'),
    ':act_dt' => ($dateTo !== '' ? $dateTo . ' 23:59:59' : '9999-12-31 23:59:59'),
];

// ─────────────────────────────────────────────────────────────────
// QUERIES  (one row per TRANSACTION, not per line-item)
// ─────────────────────────────────────────────────────────────────
try {
    // Count distinct sales
    $countStmt = $conn->prepare("
    SELECT COUNT(DISTINCT s.Sale_ID)
    FROM sales s
    LEFT JOIN customer c ON s.Customer_ID = c.Customer_ID
    LEFT JOIN users h ON COALESCE(s.Handled_By, s.User_ID) = h.User_ID
    WHERE $whereSQL
");
    $countStmt->execute($params);
    $totalRecords = (int) $countStmt->fetchColumn();
    $totalPages = max(1, (int) ceil($totalRecords / $perPage));

    // ── Conditional SQL fragment: only add SOLD items when NOT viewing the EXCHANGED tab ──
    $exchangeSoldAddon = ($statusFilt !== 'EXCHANGED')
        ? "+ COALESCE((
                SELECT SUM(si2.Price * si2.Quantity)
                FROM sales_item si2
                WHERE si2.Sale_ID = s.Sale_ID
                  AND si2.Status = 'SOLD'
            ), 0)"
        : "";

    // Main query — one row per sale
    $stmt = $conn->prepare("
        SELECT
            s.Sale_ID,
            s.Transaction_Number,
            s.Sale_Date,
            s.Status          AS Sale_Status,
            s.Payment_Method,
            s.is_Online,
            s.Total,
            s.Subtotal,
            s.Discount_Amount,
            s.Amount_Paid,
            s.Change_Amount,
            s.Reference_Number,
            COALESCE(CONCAT(h.First_Name, ' ', h.Last_Name), 'Unassigned') AS Handled_By,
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
    $exchangeSoldAddon
    WHEN EXISTS (SELECT 1 FROM sales_item si2 WHERE si2.Sale_ID = s.Sale_ID AND si2.Status = 'RETURNED')
    THEN COALESCE((
        SELECT SUM(si2.Price * si2.Quantity)
        FROM sales_item si2
        WHERE si2.Sale_ID = s.Sale_ID
          AND si2.Status = 'RETURNED'
    ), 0)
    ELSE s.Total
END AS Display_Total,
            COALESCE(c.FB_Name, CONCAT(c.First_Name, ' ', c.Last_Name), 'Walk-in') AS Customer_Name,
            COUNT(si.Item_ID)            AS Item_Count,
            SUM(si.Quantity)             AS Total_Qty,
            GROUP_CONCAT(DISTINCT si.Status ORDER BY si.Status SEPARATOR ',') AS Item_Statuses
        FROM sales s
        LEFT JOIN customer c   ON s.Customer_ID  = c.Customer_ID
        LEFT JOIN users h      ON COALESCE(s.Handled_By, s.User_ID) = h.User_ID
        LEFT JOIN sales_item si ON si.Sale_ID     = s.Sale_ID
        WHERE $whereSQL
        GROUP BY s.Sale_ID
        ORDER BY s.Sale_Date DESC
        LIMIT $perPage OFFSET $offset
    ");
    $stmt->execute($params);
    $sales = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Summary stats
    $statStmt = $conn->prepare("
    SELECT
        COUNT(*) AS total_sales,
        COALESCE(SUM(CASE WHEN sq.Status NOT IN ('Payment Verification','VOIDED','CANCELLED') THEN sq.Sale_Total ELSE 0 END), 0) AS total_revenue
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
                $exchangeSoldAddon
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
        LEFT JOIN customer c ON s.Customer_ID = c.Customer_ID
        LEFT JOIN users h ON COALESCE(s.Handled_By, s.User_ID) = h.User_ID
        WHERE $whereSQL
    ) AS sq
");
    $statStmt->execute($params);
    $stats = $statStmt->fetch(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    $sales = [];
    $totalRecords = 0;
    $totalPages = 1;
    $stats = ['total_sales' => 0, 'total_revenue' => 0];
    $error_msg = "Error loading sales: " . $e->getMessage();
}

$canVoid = in_array($Role, ['ADMIN', 'CASHIER']);

// ─── Status counts for tab pills ───────────────────────────────
try {
    $countBase = "FROM sales s LEFT JOIN customer c ON s.Customer_ID = c.Customer_ID LEFT JOIN users h ON COALESCE(s.Handled_By, s.User_ID) = h.User_ID";
    $countWhere = [];
    $countParams = [];
    if ($dateFrom !== '') {
        $countWhere[] = "s.Sale_Date >= :df";
        $countParams[':df'] = $dateFrom . ' 00:00:00';
    }
    if ($dateTo !== '') {
        $countWhere[] = "s.Sale_Date <= :dt";
        $countParams[':dt'] = $dateTo . ' 23:59:59';
    }
    if ($search !== '') {
        $countWhere[] = "(
        s.Transaction_Number LIKE :s1
        OR COALESCE(c.FB_Name, CONCAT(c.First_Name,' ',c.Last_Name)) LIKE :s2
        OR COALESCE(CONCAT(h.First_Name,' ',h.Last_Name), 'Unassigned') LIKE :s3
    )";
        $countParams[':s1'] = "%$search%";
        $countParams[':s2'] = "%$search%";
        $countParams[':s3'] = "%$search%";
    }
    $countBaseWhere = !empty($countWhere) ? 'WHERE ' . implode(' AND ', $countWhere) : '';
    $tabCountSQL = "
        SELECT
            COUNT(DISTINCT s.Sale_ID) AS total_all,
            COUNT(DISTINCT CASE WHEN s.Status IN ('COMPLETED','DELIVERED') THEN s.Sale_ID END) AS total_completed,
            COUNT(DISTINCT CASE WHEN s.Status IN ('PENDING','CONFIRMED','PREPARING ORDER','PREPARING TO SHIP','RIDER ASSIGNED','READY_FOR_PICKUP','OUT FOR DELIVERY','AWAITING_RIDER','Payment Verification','PAYMENT_VERIFICATION') THEN s.Sale_ID END) AS total_pending,
            COUNT(DISTINCT CASE WHEN
                (s.Status IN ('RETURNED', 'REFUNDED') OR EXISTS (SELECT 1 FROM sales_item returned_si WHERE returned_si.Sale_ID = s.Sale_ID AND returned_si.Status = 'RETURNED'))
                AND NOT EXISTS (SELECT 1 FROM sales_item exchanged_si WHERE exchanged_si.Sale_ID = s.Sale_ID AND exchanged_si.Status = 'EXCHANGED')
                AND s.Status NOT IN ('VOIDED','CANCELLED')
                THEN s.Sale_ID END) AS total_returned,
            COUNT(DISTINCT CASE WHEN
                (s.Status = 'EXCHANGED' OR EXISTS (SELECT 1 FROM sales_item exchanged_si WHERE exchanged_si.Sale_ID = s.Sale_ID AND exchanged_si.Status = 'EXCHANGED'))
                AND s.Status NOT IN ('VOIDED','CANCELLED')
                THEN s.Sale_ID END) AS total_exchanged,
            COUNT(DISTINCT CASE WHEN s.Status IN ('VOIDED','CANCELLED') THEN s.Sale_ID END) AS total_voided
        $countBase $countBaseWhere
    ";
    $tcStmt = $conn->prepare($tabCountSQL);
    foreach ($countParams as $k => $v) {
        $tcStmt->bindValue($k, $v);
    }
    $tcStmt->execute();
    $tabCounts = $tcStmt->fetch(PDO::FETCH_ASSOC);
} catch (Exception $e2) {
    $tabCounts = ['total_all' => 0, 'total_completed' => 0, 'total_pending' => 0, 'total_returned' => 0, 'total_exchanged' => 0, 'total_voided' => 0];
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sales Transactions – Kicks on the South</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="style.css">
    <style>
        /* ══════════════════════════════════════
           STAT CARDS
        ══════════════════════════════════════ */
        .sales-stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 12px;
            margin-bottom: 16px;
        }

        .sales-stat-card {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 8px;
            padding: 10px 12px;
            display: flex;
            align-items: center;
            gap: 12px;
            box-shadow: var(--shadow-sm);
            transition: all 0.2s ease;
            position: relative;
            overflow: hidden;
        }

        .sales-stat-card:hover {
            transform: translateY(-1px);
            border-color: var(--accent-primary);
            box-shadow: var(--shadow-lg);
        }

        .sales-stat-card::before {
            content: '';
            position: absolute;
            inset: 0 auto 0 0;
            width: 3px;
            background: var(--accent-primary);
        }

        .stat-icon {
            width: 34px;
            height: 34px;
            border-radius: 7px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 0.95rem;
            flex-shrink: 0;
        }

        .stat-icon.blue {
            background: rgba(52, 152, 219, 0.15);
            color: 'red';
        }

        .stat-icon.green {
           background: rgba(231, 76, 60, 0.15);
            color: 'red';
        }

        .stat-icon.orange {
            background: rgba(230, 126, 34, 0.15);
            color: #e67e22;
        }

        .stat-icon.red {
            background: rgba(231, 76, 60, 0.15);
            color: #e74c3c;
        }

        .stat-text-value {
            font-size: 1.2rem;
            font-weight: 700;
            color: var(--text-primary);
            line-height: 1.1;
        }

        .stat-text-label {
            font-size: 10px;
            font-weight: 600;
            color: var(--text-secondary);
            text-transform: uppercase;
            letter-spacing: 0.05em;
            margin-top: 2px;
        }

        /* ══════════════════════════════════════
           FILTERS — STATUS TABS + SEARCH ROW
        ══════════════════════════════════════ */

        /* --- top row: compact status tabs --- */
        .status-tabs {
            display: flex;
            flex-wrap: wrap;
            gap: 4px;
            margin-bottom: 10px;
        }

        .status-tab {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 5px 10px;
            border-radius: 5px;
            border: 1px solid var(--border-color);
            background: var(--bg-card);
            color: var(--text-secondary);
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            text-decoration: none;
            transition: all 0.18s ease;
            white-space: nowrap;
            user-select: none;
        }

        .status-tab:hover {
            border-color: rgba(231, 76, 60, 0.5);
            color: #e74c3c;
            background: rgba(231, 76, 60, 0.05);
        }

        .status-tab.active {
            border-color: var(--accent-primary);
            color: #fff;
        }

        .status-tab .tab-count {
            background: rgba(255, 255, 255, 0.22);
            padding: 1px 7px;
            border-radius: 20px;
            font-size: 0.72rem;
            font-weight: 800;
        }

        .status-tab:not(.active) .tab-count {
            background: rgba(255, 255, 255, 0.06);
            color: var(--text-secondary);
        }

        /* Keep active states compact and consistent with module status colors. */
        .tab-all.active {
            background: #c11b17;
        }

        .tab-completed.active {
            background: #27ae60;
        }

        .tab-pending.active {
            background: #f1c40f;
            color: #1a1a1a;
        }

        .tab-pending.active .tab-count {
            background: rgba(0, 0, 0, 0.15);
            color: #1a1a1a;
        }

        .tab-returned.active {
            background: #e67e22;
        }

        .tab-exchanged.active {
            background: #8e44ad;
        }

        .tab-voided.active {
            background: #636e72;
        }

        /* --- bottom row: search + date row --- */
        .sales-filter-row {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
            align-items: flex-end;
            margin-bottom: 16px;
        }

        .sales-filter-row .sfr-search {
            flex: 1 1 220px;
            position: relative;
        }

        .sales-filter-row .sfr-search i {
            position: absolute;
            left: 12px;
            top: 50%;
            transform: translateY(-50%);
            color: var(--text-secondary);
            pointer-events: none;
            font-size: 0.85rem;
        }

        .sales-filter-row .sfr-search input {
            width: 100%;
            box-sizing: border-box;
            padding: 9px 12px 9px 34px;
            border-radius: 9px;
            border: 1.5px solid var(--border-color);
            background: var(--bg-primary);
            color: var(--text-primary);
            font-size: 0.88rem;
            transition: border-color 0.2s;
        }

        .sales-filter-row .sfr-search input:focus {
            outline: none;
            border-color: #e74c3c;
            box-shadow: 0 0 0 3px rgba(231, 76, 60, 0.12);
        }

        .sfr-date {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }

        .sfr-date label {
            font-size: 0.72rem;
            font-weight: 700;
            color: var(--text-secondary);
            text-transform: uppercase;
            letter-spacing: 0.04em;
            white-space: nowrap;
        }

        .sfr-date input[type=date] {
            padding: 8px 10px;
            border-radius: 8px;
            border: 1.5px solid var(--border-color);
            background: var(--bg-primary);
            color: var(--text-primary);
            font-size: 0.85rem;
            height: 38px;
            cursor: pointer;
            transition: border-color 0.2s;
        }

        .sfr-date input[type=date]:focus {
            outline: none;
            border-color: #e74c3c;
        }

        .sfr-date .sfr-sep {
            color: var(--text-secondary);
            font-size: 0.8rem;
            font-weight: 700;
        }

        .sfr-clear-btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 8px 14px;
            border-radius: 8px;
            border: 1.5px solid var(--border-color);
            background: transparent;
            color: var(--text-secondary);
            font-size: 0.82rem;
            font-weight: 700;
            cursor: pointer;
            text-decoration: none;
            transition: all 0.18s;
            white-space: nowrap;
        }

        .sfr-clear-btn:hover {
            border-color: #e74c3c;
            color: #e74c3c;
            background: rgba(231, 76, 60, 0.06);
        }

        /* active filter bar indicator */
        .filter-active-bar {
            display: none;
            align-items: center;
            gap: 8px;
            padding: 8px 14px;
            background: rgba(231, 76, 60, 0.08);
            border: 1px solid rgba(231, 76, 60, 0.2);
            border-radius: 8px;
            font-size: 0.82rem;
            color: #e74c3c;
            font-weight: 600;
            margin-bottom: 8px;
        }

        .filter-active-bar.show {
            display: flex;
        }

        /* ══════════════════════════════════════
           PAGE & TABLE WRAPPER LAYOUT (INTERNAL SCROLL)
        ══════════════════════════════════════ */
        html,
        body {
            height: 100%;
            overflow: auto;
        }

        .main-content {
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            overflow: visible;
            box-sizing: border-box;
            padding-bottom: 20px;
        }

        .sales-table-wrap {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 14px;
            overflow: hidden;
            box-shadow: var(--shadow);
            flex: 1;
            min-height: 0;
            display: flex;
            flex-direction: column;
        }

        .sales-table-wrap-inner {
            flex: 1;
            min-height: 0;
            overflow: auto;
        }

        .sales-table-wrap table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.875rem;
        }

        .sales-table-wrap thead th {
            position: sticky;
            top: 0;
            z-index: 10;
            background: var(--bg-card);
            padding: 12px 16px;
            text-align: left;
            font-size: 0.72rem;
            font-weight: 700;
            color: var(--text-secondary);
            text-transform: uppercase;
            letter-spacing: 0.05em;
            white-space: nowrap;
            border-bottom: 1px solid var(--border-color);
        }

        .sales-table-wrap tbody tr.sale-row {
            border-bottom: 1px solid var(--border-color);
            transition: background 0.15s;
            cursor: pointer;
        }

        .sales-table-wrap tbody tr.sale-row:hover {
            background: rgba(255, 255, 255, 0.035);
        }

        .sales-table-wrap tbody tr.sale-row.expanded {
            background: rgba(52, 152, 219, 0.05);
        }

        .sales-table-wrap tbody tr.sale-row:last-child {
            border-bottom: none;
        }

        .sales-table-wrap td {
            padding: 13px 16px;
            color: var(--text-primary);
            vertical-align: middle;
        }

        /* ── Expand caret ── */
        .expand-toggle {
            color: var(--text-secondary);
            transition: transform 0.25s;
            font-size: 0.85rem;
        }

        tr.expanded .expand-toggle {
            transform: rotate(90deg);
            color: #3498db;
        }

        /* ── Transaction number ── */
        .txn-number {
            font-family: 'Courier New', monospace;
            font-size: 0.82rem;
            font-weight: 700;
            color: var(--text-primary);
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .txn-date {
            font-size: 0.73rem;
            color: var(--text-secondary);
            margin-top: 2px;
        }

        .txn-badge-exchange {
            font-size: 0.62rem;
            font-weight: 800;
            background: rgba(155, 89, 182, 0.15);
            color: #9b59b6;
            padding: 1px 6px;
            border-radius: 4px;
            vertical-align: middle;
        }

        /* ── Amount ── */
        .amount-cell {
            font-size: 0.95rem;
            font-weight: 700;
        }

        .profit-positive {
            color: #2ecc71;
            font-weight: 700;
            font-size: 0.85rem;
        }

        .profit-negative {
            color: #e74c3c;
            font-weight: 700;
            font-size: 0.85rem;
        }

        /* ══════════════════════════════════════
           SALE STATUS BADGE
        ══════════════════════════════════════ */
        .sale-badge {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 4px 10px;
            border-radius: 20px;
            font-size: 0.7rem;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            white-space: nowrap;
        }

        .sb-completed {
            background: rgba(46, 204, 113, 0.15);
            color: #2ecc71;
        }

        .sb-exchanged {
            background: rgba(155, 89, 182, 0.18);
            color: #9b59b6;
        }

        .sb-returned {
            background: rgba(230, 126, 34, 0.18);
            color: #e67e22;
        }

        .sb-refunded {
            background: rgba(231, 76, 60, 0.15);
            color: #e74c3c;
        }

        .sb-voided {
            background: rgba(127, 140, 141, 0.15);
            color: #95a5a6;
        }

        .sb-cancelled {
            background: rgba(192, 57, 43, 0.12);
            color: #c0392b;
        }

        .sb-delivered {
            background: rgba(52, 152, 219, 0.15);
            color: #3498db;
        }

        .sb-pending {
            background: rgba(241, 196, 15, 0.15);
            color: #f1c40f;
        }

        .sb-preparing {
            background: rgba(230, 126, 34, 0.15);
            color: #e67e22;
        }

        .sb-out_for_delivery {
            background: rgba(52, 152, 219, 0.12);
            color: #2980b9;
        }

        .sb-confirmed {
            background: rgba(155, 89, 182, 0.15);
            color: #9b59b6;
        }

        .sb-awaiting_rider {
            background: rgba(241, 196, 15, 0.12);
            color: #d4ac0d;
        }

        /* ══════════════════════════════════════
           PAYMENT BADGE
        ══════════════════════════════════════ */
        .pay-badge {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 3px 8px;
            border-radius: 5px;
            font-size: 0.72rem;
            font-weight: 700;
        }

        .pay-cash {
            background: rgba(46, 204, 113, 0.1);
            color: #2ecc71;
        }

        .pay-gcash {
            background: rgba(52, 152, 219, 0.1);
            color: #3498db;
        }

        .pay-bank {
            background: rgba(155, 89, 182, 0.1);
            color: #9b59b6;
        }

        .pay-online {
            background: rgba(241, 196, 15, 0.1);
            color: #d4ac0d;
        }

        /* ══════════════════════════════════════
           ITEM STATUS BADGE (inside expand)
        ══════════════════════════════════════ */
        .item-badge {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            padding: 3px 9px;
            border-radius: 20px;
            font-size: 0.68rem;
            font-weight: 700;
            text-transform: uppercase;
        }

        .ib-sold {
            background: rgba(46, 204, 113, 0.12);
            color: #2ecc71;
        }

        .ib-returned {
            background: rgba(231, 76, 60, 0.12);
            color: #e74c3c;
        }

        .ib-exchanged {
            background: rgba(52, 152, 219, 0.12);
            color: #3498db;
        }

        .ib-voided {
            background: rgba(127, 140, 141, 0.12);
            color: #95a5a6;
        }

        /* ══════════════════════════════════════
           EXPANDED ITEMS PANEL
        ══════════════════════════════════════ */
        .items-expand-row {
            display: none;
        }

        .items-expand-row.open {
            display: table-row;
        }

        .items-expand-cell {
            padding: 0 !important;
            background: rgba(0, 0, 0, 0.12);
        }

        .items-panel {
            padding: 12px 20px 16px 52px;
            border-top: 1px solid var(--border-color);
            border-bottom: 2px solid rgba(52, 152, 219, 0.2);
        }

        .items-panel-title {
            font-size: 0.73rem;
            font-weight: 800;
            color: var(--text-secondary);
            text-transform: uppercase;
            letter-spacing: 0.05em;
            margin-bottom: 10px;
        }

        .items-inner-table {
            width: 100%;
            border-collapse: collapse;
        }

        .items-inner-table th {
            font-size: 0.68rem;
            font-weight: 700;
            color: var(--text-secondary);
            text-transform: uppercase;
            letter-spacing: 0.04em;
            padding: 6px 10px;
            border-bottom: 1px solid var(--border-color);
            text-align: left;
        }

        .items-inner-table td {
            padding: 9px 10px;
            font-size: 0.83rem;
            border-bottom: 1px solid rgba(255, 255, 255, 0.04);
            vertical-align: middle;
            color: var(--text-primary);
        }

        .items-inner-table tr:last-child td {
            border-bottom: none;
        }

        .item-thumb {
            width: 36px;
            height: 36px;
            border-radius: 8px;
            object-fit: cover;
            background: var(--bg-primary);
            flex-shrink: 0;
        }

        .item-thumb-ph {
            width: 36px;
            height: 36px;
            border-radius: 8px;
            background: var(--bg-primary);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            color: var(--text-secondary);
            font-size: 1rem;
        }

        .item-name {
            font-weight: 600;
            line-height: 1.3;
            font-size: 0.83rem;
        }

        .item-sku {
            font-size: 0.72rem;
            color: var(--text-secondary);
        }

        .items-panel-actions {
            display: flex;
            gap: 8px;
            margin-top: 14px;
            padding-top: 12px;
            border-top: 1px solid var(--border-color);
            flex-wrap: wrap;
        }

        .btn-return {
            background: linear-gradient(135deg, #e74c3c, #c0392b);
            color: #fff;
            border: none;
            padding: 7px 14px;
            border-radius: 8px;
            font-size: 0.8rem;
            font-weight: 700;
            cursor: pointer;
            transition: opacity 0.2s, transform 0.15s;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }

        .btn-return:hover {
            opacity: 0.88;
            transform: translateY(-1px);
        }

        .btn-return:disabled {
            opacity: 0.35;
            cursor: not-allowed;
            transform: none;
        }

        .btn-exchange-link {
            background: linear-gradient(135deg, #3498db, #2980b9);
            color: #fff;
            padding: 7px 14px;
            border-radius: 8px;
            font-size: 0.8rem;
            font-weight: 700;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            text-decoration: none;
            transition: opacity 0.2s, transform 0.15s;
        }

        .btn-exchange-link:hover {
            opacity: 0.88;
            transform: translateY(-1px);
        }

        .btn-void {
            background: transparent;
            color: #95a5a6;
            border: 1px solid rgba(127, 140, 141, 0.3);
            padding: 7px 14px;
            border-radius: 8px;
            font-size: 0.8rem;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.2s;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }

        .btn-void:hover {
            background: rgba(231, 76, 60, 0.1);
            color: #e74c3c;
            border-color: #e74c3c;
        }

        .items-loading {
            padding: 20px;
            text-align: center;
            color: var(--text-secondary);
            font-size: 0.85rem;
        }

        /* ══════════════════════════════════════
           EMPTY STATE
        ══════════════════════════════════════ */
        .sales-empty {
            text-align: center;
            padding: 60px 20px;
            color: var(--text-secondary);
        }

        .sales-empty i {
            font-size: 3rem;
            opacity: 0.25;
            display: block;
            margin-bottom: 16px;
        }

        .sales-empty h3 {
            font-size: 1.1rem;
            margin-bottom: 6px;
        }

        /* ══════════════════════════════════════
           PAGINATION
        ══════════════════════════════════════ */
        .pagination-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 14px 18px;
            border-top: 1px solid var(--border-color);
            flex-wrap: wrap;
            gap: 10px;
        }

        .pagination-info {
            color: var(--text-secondary);
            font-size: 0.85rem;
        }

        .pagination-links {
            display: flex;
            gap: 6px;
        }

        .pg-link {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 34px;
            height: 34px;
            padding: 0 10px;
            border-radius: 7px;
            border: 1px solid var(--border-color);
            background: var(--bg-card);
            color: var(--text-secondary);
            text-decoration: none;
            font-size: 0.85rem;
            font-weight: 600;
            transition: all 0.2s;
        }

        .pg-link:hover {
            border-color: #e74c3c;
            color: #e74c3c;
        }

        .pg-link.active {
            background: #e74c3c;
            color: #fff;
            border-color: #e74c3c;
        }

        /* ══════════════════════════════════════
           MODALS
        ══════════════════════════════════════ */
        .modal-overlay {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.6);
            backdrop-filter: blur(4px);
            z-index: 9000;
            align-items: center;
            justify-content: center;
        }

        .modal-overlay.active {
            display: flex;
        }

        .modal-box {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 16px;
            padding: 28px 30px;
            width: 100%;
            max-width: 480px;
            box-shadow: 0 20px 60px rgba(0, 0, 0, 0.4);
            animation: modalIn 0.25s cubic-bezier(0.34, 1.56, 0.64, 1);
        }

        @keyframes modalIn {
            from {
                opacity: 0;
                transform: scale(0.92) translateY(20px);
            }

            to {
                opacity: 1;
                transform: scale(1) translateY(0);
            }
        }

        .modal-box h2 {
            font-size: 1.15rem;
            font-weight: 800;
            margin: 0 0 5px;
        }

        .modal-box .modal-sub {
            font-size: 0.85rem;
            color: var(--text-secondary);
            margin-bottom: 20px;
        }

        .modal-preview {
            background: var(--bg-primary);
            border-radius: 10px;
            padding: 13px 16px;
            display: flex;
            gap: 14px;
            align-items: center;
            margin-bottom: 18px;
            border: 1px solid var(--border-color);
        }

        .modal-preview-icon {
            width: 44px;
            height: 44px;
            border-radius: 8px;
            object-fit: cover;
            background: var(--bg-card);
            display: flex;
            align-items: center;
            justify-content: center;
            color: var(--text-secondary);
            font-size: 1.2rem;
            flex-shrink: 0;
        }

        .modal-preview-name {
            font-weight: 700;
            font-size: 0.9rem;
            margin-bottom: 3px;
        }

        .modal-preview-meta {
            font-size: 0.78rem;
            color: var(--text-secondary);
        }

        .form-group-modal {
            margin-bottom: 16px;
        }

        .form-group-modal label {
            display: block;
            font-size: 0.78rem;
            font-weight: 700;
            color: var(--text-secondary);
            text-transform: uppercase;
            letter-spacing: 0.04em;
            margin-bottom: 6px;
        }

        .form-group-modal textarea,
        .form-group-modal input {
            width: 100%;
            box-sizing: border-box;
            padding: 10px 13px;
            border-radius: 9px;
            border: 1px solid var(--border-color);
            background: var(--bg-primary);
            color: var(--text-primary);
            font-size: 0.9rem;
            resize: vertical;
        }

        .modal-warning-box {
            background: rgba(231, 76, 60, 0.08);
            border: 1px solid rgba(231, 76, 60, 0.2);
            border-radius: 10px;
            padding: 11px 14px;
            margin-bottom: 16px;
            font-size: 0.82rem;
            color: var(--text-secondary);
        }

        .modal-footer {
            display: flex;
            gap: 10px;
            justify-content: flex-end;
            margin-top: 20px;
        }

        /* ══════════════════════════════════════
           TOAST
        ══════════════════════════════════════ */
        .toast-msg {
            position: fixed;
            bottom: 24px;
            right: 24px;
            padding: 13px 18px;
            border-radius: 10px;
            color: #fff;
            font-weight: 700;
            font-size: 0.88rem;
            z-index: 99999;
            box-shadow: 0 8px 24px rgba(0, 0, 0, 0.3);
            display: flex;
            align-items: center;
            gap: 10px;
            max-width: 380px;
            animation: slideInToast 0.3s ease;
            opacity: 0;
        }

        @keyframes slideInToast {
            from {
                transform: translateY(30px);
                opacity: 0;
            }

            to {
                transform: translateY(0);
                opacity: 1;
            }
        }

        @keyframes shakeField {

            0%,
            100% {
                transform: translateX(0);
            }

            20% {
                transform: translateX(-6px);
            }

            40% {
                transform: translateX(6px);
            }

            60% {
                transform: translateX(-4px);
            }

            80% {
                transform: translateX(4px);
            }
        }

        .toast-success {
            background: linear-gradient(135deg, #27ae60, #2ecc71);
        }

        .toast-error {
            background: linear-gradient(135deg, #c0392b, #e74c3c);
        }
    </style>
</head>

<body>
    <?php include 'includes/sidebar.php'; ?>

    <div class="main-content">
        <!-- Page Header -->
        <div class="page-header">
            <p class="date"><?php echo date('l, F j, Y'); ?></p>
            <h1 class="page-title">Sales
                Transactions</h1>
            <div class="user-header-info">
                <?php include 'includes/notif_bell.php'; ?>
                <span class="user-name"><?php echo htmlspecialchars($First_Name . ' ' . $Last_Name); ?></span>
                <span class="role-badge <?php echo strtolower($Role); ?>"><?php echo $Role; ?></span>
            </div>
        </div>

        <?php if ($error_msg): ?>
            <div class="alert alert-error"><i class="fas fa-exclamation-circle"></i>
                <?php echo htmlspecialchars($error_msg); ?></div>
        <?php endif; ?>

        <!-- ── Stats ── -->
        <div class="sales-stats-grid">
            <div class="sales-stat-card">
                <div class="stat-icon red"><i class="fas fa-shopping-bag"></i></div>
                <div>
                    <div class="stat-text-value"><?php echo number_format($stats['total_sales']); ?></div>
                    <div class="stat-text-label">Total Transactions</div>
                </div>
            </div>
            <div class="sales-stat-card">
                <div class="stat-icon green"><i class="fas fa-peso-sign"></i></div>
                <div>
                    <div class="stat-text-value">₱<?php echo number_format($stats['total_revenue'], 0); ?></div>
                    <div class="stat-text-label"><?php
                    if ($statusFilt === 'EXCHANGED')
                        echo 'Total Exchange';
                    elseif ($statusFilt === 'RETURNED')
                        echo 'Total Returned';
                    elseif ($statusFilt === 'PENDING')
                        echo 'Total Pending';
                    else
                        echo 'Total Sales';
                    ?></div>
                </div>
            </div>
            <!-- <div class="sales-stat-card">
            <div class="stat-icon red"><i class="fas fa-check-circle"></i></div>
            <div>
                <div class="stat-text-value"><?php echo number_format($stats['completed_count']); ?></div>
                <div class="stat-text-label">Completed Sales</div>
            </div>
        </div> -->
        </div>

        <!-- ── Filters ── -->
        <form method="GET" action="sales.php" id="filterForm" class="no-print">
            <!-- Hidden field carries status tab selection -->
            <input type="hidden" name="status" id="statusInput" value="<?php echo htmlspecialchars($statusFilt); ?>">

            <!-- Active filter indicator -->
            <?php
            $hasActiveFilter = ($search !== '' || $dateFrom !== '' || $dateTo !== '' || $statusFilt !== 'all');
            ?>
            <div class="filter-active-bar <?php echo $hasActiveFilter ? 'show' : ''; ?>" id="activeFilterBar">
                <i class="fas fa-filter"></i>
                <span id="activeFilterText">
                    <?php
                    $parts = [];
                    if ($statusFilt !== 'all')
                        $parts[] = 'Status: ' . ucfirst(strtolower($statusFilt));
                    if ($search !== '')
                        $parts[] = 'Search: "' . htmlspecialchars($search) . '"';
                    if ($dateFrom !== '' || $dateTo !== '') {
                        $datePart = '';
                        if ($dateFrom !== '')
                            $datePart .= date('M d, Y', strtotime($dateFrom));
                        if ($dateFrom !== '' && $dateTo !== '')
                            $datePart .= ' – ';
                        if ($dateTo !== '')
                            $datePart .= date('M d, Y', strtotime($dateTo));
                        $parts[] = 'Date: ' . $datePart;
                    }
                    echo implode(' &nbsp;·&nbsp; ', $parts);
                    ?>
                </span>
                <a href="sales.php"
                    style="margin-left:auto;color:#e74c3c;font-size:0.78rem;text-decoration:none;font-weight:700;">
                    <i class="fas fa-times"></i> Clear all
                </a>
            </div>

            <!-- Status tab pills -->
            <div class="status-tabs">
                <?php
                $tabs = [
                    ['val' => 'all', 'label' => 'All', 'cls' => 'tab-all', 'cnt' => $tabCounts['total_all'], 'icon' => 'fa-list'],
                    ['val' => 'COMPLETED', 'label' => 'Completed', 'cls' => 'tab-completed', 'cnt' => $tabCounts['total_completed'], 'icon' => 'fa-clock'],
                    ['val' => 'PENDING', 'label' => 'Pending', 'cls' => 'tab-pending', 'cnt' => $tabCounts['total_pending'], 'icon' => 'fa-clock'],
                    ['val' => 'RETURNED', 'label' => 'Returned', 'cls' => 'tab-returned', 'cnt' => $tabCounts['total_returned'], 'icon' => 'fa-undo'],
                    ['val' => 'EXCHANGED', 'label' => 'Exchanged', 'cls' => 'tab-exchanged', 'cnt' => $tabCounts['total_exchanged'], 'icon' => 'fa-exchange-alt'],
                    ['val' => 'VOIDED', 'label' => 'Voided & Cancelled', 'cls' => 'tab-voided', 'cnt' => $tabCounts['total_voided'], 'icon' => 'fa-ban'],
                ];
                foreach ($tabs as $tab):
                    $isActive = $statusFilt === $tab['val'];
                    ?>
                    <button type="button"
                        class="status-tab <?php echo $tab['cls']; ?> <?php echo $isActive ? 'active' : ''; ?>"
                        onclick="setStatusTab('<?php echo $tab['val']; ?>')" title="Filter by <?php echo $tab['label']; ?>">
                        <i class="fas <?php echo $tab['icon']; ?>"></i>
                        <?php echo $tab['label']; ?>
                        <span class="tab-count"><?php echo number_format($tab['cnt']); ?></span>
                    </button>
                <?php endforeach; ?>
            </div>

            <!-- Search + Date row -->
            <div class="sales-filter-row">
                <!-- Search -->
                <div class="sfr-search">
                    <i class="fas fa-search"></i>
                    <input type="text" name="search" id="searchInput" placeholder="Search transaction # or customer…"
                        value="<?php echo htmlspecialchars($search); ?>" autocomplete="off">
                </div>

                <!-- Date range -->
                <div class="sfr-date">
                    <label>From</label>
                    <input type="date" name="date_from" id="dateFrom" value="<?php echo htmlspecialchars($dateFrom); ?>"
                        max="<?php echo date('Y-m-d'); ?>">
                    <span class="sfr-sep">→</span>
                    <label>To</label>
                    <input type="date" name="date_to" id="dateTo" value="<?php echo htmlspecialchars($dateTo); ?>"
                        max="<?php echo date('Y-m-d'); ?>">
                </div>

                <!-- Clear -->
                <?php if ($hasActiveFilter): ?>
                    <a href="sales.php" class="sfr-clear-btn" title="Clear all filters">
                        <i class="fas fa-times-circle"></i> Clear
                    </a>
                <?php endif; ?>
            </div>
        </form>

        <!-- ── Table ── -->
        <div class="sales-table-wrap">
            <?php if (empty($sales)): ?>
                <div class="sales-empty">
                    <i class="fas fa-receipt"></i>
                    <h3>No Transactions Found</h3>
                    <p>No sales match your current filters. Try adjusting the date range or status.</p>
                </div>
            <?php else: ?>
                <div class="sales-table-wrap-inner">
                    <table id="salesTable">
                        <thead>
                            <tr>
                                <th style="width:32px;"></th><!-- expand caret -->
                                <th>Transaction / Date</th>
                                <th>Order Type</th>
                                <th>Items</th>
                                <th>Amount</th>
                                <th>Discount</th>
                                <!-- <th>Profit</th> -->
                                <th>Payment</th>
                                <th>Handled By</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($sales as $idx => $row):

                                $rawStatus = $row['Sale_Status'] ?? '';
                                $isExchange = !empty($row['Item_Statuses']) && stripos($row['Item_Statuses'], 'EXCHANGED') !== false;
                                $hasReturned = !empty($row['Item_Statuses']) && stripos($row['Item_Statuses'], 'RETURNED') !== false;
                                $displayTotal = ($statusFilt === 'RETURNED')
                                    ? (float) ($row['Display_Total'] ?? $row['Total'] ?? 0)
                                    : (float) ($row['Total'] ?? 0);
                                $discountAmt = ($statusFilt === 'RETURNED')
                                    ? 0
                                    : max((float) ($row['Discount_Amount'] ?? 0), (float) ($row['Subtotal'] ?? 0) - $displayTotal);

                                if ($rawStatus === 'EXCHANGED' || $isExchange) {
                                    $displayStatus = 'EXCHANGED';
                                } elseif ($statusFilt === 'RETURNED' || $rawStatus === 'RETURNED' || ($hasReturned && stripos($row['Item_Statuses'], 'SOLD') === false)) {
                                    $displayStatus = 'RETURNED';
                                } else {
                                    $displayStatus = $rawStatus;
                                }

                                $isOnline = ($row['is_Online'] === 'Yes' || strtoupper(trim((string) ($row['is_Online'] ?? 'No'))) === 'YES');
                                $statusKey = strtolower(str_replace([' ', '/'], '_', $displayStatus));
                                $isSaleToday = (date('Y-m-d', strtotime($row['Sale_Date'])) === date('Y-m-d'));
                                $canVoidThis = $canVoid && !$isOnline && in_array($rawStatus, ['COMPLETED', 'PENDING']) && $isSaleToday;
                                ?>
                                <tr class="sale-row" id="sale-row-<?php echo $row['Sale_ID']; ?>"
                                    onclick="toggleItems(<?php echo $row['Sale_ID']; ?>)">
                                    <td style="text-align:center;padding-left:10px;">
                                        <i class="fas fa-chevron-right expand-toggle"
                                            id="caret-<?php echo $row['Sale_ID']; ?>"></i>
                                    </td>
                                    <td>
                                        <div class="txn-number">
                                            <?php echo htmlspecialchars($row['Transaction_Number']); ?>
                                            <?php if ($isExchange): ?>
                                                <span class="txn-badge-exchange">EXCHANGE</span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="txn-date"><?php echo date('M d, Y  h:i A', strtotime($row['Sale_Date'])); ?>
                                        </div>
                                    </td>
                                    <td>
                                        <?php if ($isOnline): ?>
                                            <div style="display:inline-flex;flex-direction:column;gap:2px;">
                                                <span class="pay-badge pay-online" style="width:fit-content;"><i class="fas fa-globe"></i> Online Order</span>
                                                <?php $custName = trim($row['Customer_Name'] ?? ''); if ($custName && $custName !== 'Walk-in'): ?>
                                                    <div style="font-size:0.75rem;color:var(--text-secondary);margin-top:2px;"><i class="fas fa-user" style="font-size:0.68rem;margin-right:3px;"></i><?php echo htmlspecialchars($custName); ?></div>
                                                <?php endif; ?>
                                            </div>
                                        <?php else: ?>
                                            <span style="font-size:0.83rem;color:var(--text-secondary);"><i class="fas fa-store" style="margin-right:4px;opacity:0.6;"></i>Walk-in</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span style="font-weight:700;"><?php echo $row['Item_Count']; ?></span>
                                        <span style="color:var(--text-secondary);font-size:0.8rem;">
                                            item<?php echo $row['Item_Count'] != 1 ? 's' : ''; ?></span>
                                        <span
                                            style="color:var(--text-secondary);font-size:0.78rem;">&nbsp;(<?php echo $row['Total_Qty']; ?>
                                            pcs)</span>
                                    </td>
                                    <td class="amount-cell">
                                        <div style="font-size:0.92rem;font-weight:700;">
                                            ₱<?php echo number_format($displayTotal, 2); ?></div>
                                        <?php if ($discountAmt > 0): ?>
                                            <div
                                                style="font-size:0.70rem;color:var(--text-secondary);text-decoration:line-through;opacity:0.8;">
                                                ₱<?php echo number_format($row['Subtotal'], 2); ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($discountAmt > 0): ?>
                                            <span
                                                style="color:#e74c3c;font-weight:700;background:rgba(231,76,60,0.12);padding:4px 9px;border-radius:6px;font-size:0.82rem;display:inline-flex;align-items:center;gap:4px;">
                                                <i class="fas fa-tag"></i> -₱<?php echo number_format($discountAmt, 2); ?>
                                            </span>
                                        <?php else: ?>
                                            <span style="color:var(--text-secondary);font-size:0.82rem;">—</span>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <div style="display:inline-flex;flex-direction:column;gap:3px;">
                                        <?php
                                        $pm  = $row['Payment_Method'] ?? '';
                                        $isOnline = ($row['is_Online'] === 'Yes');
                                        $ref = trim($row['Reference_Number'] ?? '');
                                        // Determine if ref is a file path (proof of payment image) or a plain ref number
                                        $refIsFile = $ref !== '' && (
                                            preg_match('/\.(jpg|jpeg|png|gif|webp|pdf)$/i', $ref) ||
                                            str_contains($ref, 'uploads/') ||
                                            str_contains($ref, 'proof') ||
                                            str_contains($ref, '/')
                                        );
                                        $refUrl = $refIsFile ? ('/' . ltrim($ref, '/')) : null;
                                        $pmUpper = strtoupper($pm);
                                        $showRef = $ref !== '' && in_array($pmUpper, ['GCASH','PAYMAYA','MAYA','PAYMONGO']) ||
                                                   ($isOnline && $ref !== '');
                                        if ($pmUpper === 'CASH'): ?>
                                            <span class="pay-badge pay-cash"><i class="fas fa-money-bill"></i> Cash</span>
                                        <?php elseif ($pmUpper === 'GCASH'): ?>
                                            <span class="pay-badge pay-gcash"><i class="fas fa-mobile-alt"></i> GCash</span>
                                        <?php elseif (in_array($pmUpper, ['PAYMAYA','MAYA'])): ?>
                                            <span class="pay-badge pay-gcash" style="background:linear-gradient(135deg,#00c897,#00a86b);"><i class="fas fa-mobile-alt"></i> Maya</span>
                                        <?php elseif ($isOnline && $pm === ''): ?>
                                            <span class="pay-badge pay-online"><i class="fas fa-globe"></i> Online</span>
                                        <?php else: ?>
                                            <span class="pay-badge pay-bank"><i class="fas fa-university"></i> <?php echo htmlspecialchars($pm ?: '—'); ?></span>
                                        <?php endif; ?>
                                        <?php if ($showRef): ?>
                                            <?php if ($refIsFile): ?>
                                                <!-- <a href="<?php echo htmlspecialchars($refUrl); ?>" target="_blank"
                                                   onclick="event.stopPropagation();"
                                                   style="font-size:0.70rem;color:#3498db;text-decoration:none;display:flex;align-items:center;gap:3px;max-width:130px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"
                                                   title="View proof of payment">
                                                    <i class="fas fa-receipt" style="font-size:0.65rem;flex-shrink:0;"></i> View Proof
                                                </a> -->
                                            <?php else: ?>
                                                <div style="font-size:0.70rem;color:var(--text-secondary);max-width:130px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"
                                                     title="Ref#: <?php echo htmlspecialchars($ref); ?>">
                                                    <i class="fas fa-receipt" style="font-size:0.65rem;margin-right:2px;opacity:0.7;"></i><?php echo htmlspecialchars($ref); ?>
                                                </div>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                        </div>
                                    </td>
                                    <td style="font-size:0.85rem;">
                                        <?php echo htmlspecialchars($row['Handled_By'] ?? 'Unassigned'); ?>
                                    </td>
                                    <td>
                                        <span class="sale-badge sb-<?php echo $statusKey; ?>">
                                            <?php
                                            $statusLabel = [
                                                'COMPLETED' => '<i class="fas fa-check-circle"></i> Completed',
                                                'EXCHANGED' => '<i class="fas fa-exchange-alt"></i> Exchanged',
                                                'RETURNED' => '<i class="fas fa-undo"></i> Returned',
                                                'REFUNDED' => '<i class="fas fa-undo"></i> Refunded',
                                                'VOIDED' => '<i class="fas fa-ban"></i> Voided',
                                                'CANCELLED' => '<i class="fas fa-times-circle"></i> Cancelled',
                                                'DELIVERED' => '<i class="fas fa-truck"></i> Delivered',
                                                'PENDING' => '<i class="fas fa-clock"></i> Pending',
                                                'CONFIRMED' => '<i class="fas fa-thumbs-up"></i> Confirmed',
                                                'PREPARING' => '<i class="fas fa-box"></i> Preparing',
                                                'READY_FOR_PICKUP' => '<i class="fas fa-store"></i> Ready',
                                                'OUT_FOR_DELIVERY' => '<i class="fas fa-motorcycle"></i> On the way',
                                                'AWAITING_RIDER' => '<i class="fas fa-user-clock"></i> Awaiting Rider',
                                            ][$displayStatus] ?? ('<i class="fas fa-info-circle"></i> ' . htmlspecialchars($displayStatus));
                                            echo $statusLabel;
                                            ?>
                                        </span>
                                    </td>
                                </tr>
                                <!-- Expand row -->
                                <tr class="items-expand-row" id="expand-<?php echo $row['Sale_ID']; ?>">
                                    <td class="items-expand-cell" colspan="10">
                                        <div class="items-panel" id="panel-<?php echo $row['Sale_ID']; ?>">
                                            <div class="items-loading"><i class="fas fa-spinner fa-spin"></i> Loading items…
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Pagination -->
                <div class="pagination-bar">
                    <span class="pagination-info">
                        Showing
                        <?php echo number_format($offset + 1); ?>–<?php echo number_format(min($offset + $perPage, $totalRecords)); ?>
                        of <?php echo number_format($totalRecords); ?> transactions
                    </span>
                    <div class="pagination-links">
                        <?php
                        $baseQ = http_build_query(['search' => $search, 'date_from' => $dateFrom, 'date_to' => $dateTo, 'status' => $statusFilt]);
                        if ($page > 1): ?>
                            <a href="sales.php?<?php echo $baseQ; ?>&page=<?php echo $page - 1; ?>" class="pg-link">
                                <i class="fas fa-chevron-left"></i>
                            </a>
                        <?php endif;
                        $start = max(1, $page - 2);
                        $end = min($totalPages, $page + 2);
                        for ($p = $start; $p <= $end; $p++): ?>
                            <a href="sales.php?<?php echo $baseQ; ?>&page=<?php echo $p; ?>"
                                class="pg-link <?php echo $p === $page ? 'active' : ''; ?>"><?php echo $p; ?></a>
                        <?php endfor;
                        if ($page < $totalPages): ?>
                            <a href="sales.php?<?php echo $baseQ; ?>&page=<?php echo $page + 1; ?>" class="pg-link">
                                <i class="fas fa-chevron-right"></i>
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div><!-- /.sales-table-wrap -->
    </div><!-- /.main-content -->

    <!-- ─── Return Modal ─── -->
    <div class="modal-overlay" id="returnModal" onclick="if(event.target===this)closeModal('returnModal')">
        <div class="modal-box" style="max-width: 650px; width: 95%;">
            <h2><i class="fas fa-undo-alt" style="color:#e74c3c;margin-right:8px;"></i>Return Items</h2>
            <p class="modal-sub">Select the items you want to return, their quantities, and their reasons.</p>

            <!-- Items List Container -->
            <div id="returnItemsList"
                style="margin-bottom: 20px; max-height: 280px; overflow-y: auto; border: 1px solid var(--border-color); border-radius: 8px; padding: 12px; background: rgba(255,255,255,0.02);">
                <!-- Rendered dynamically via JS -->
            </div>

            <div class="form-group-modal">
                <label><i class="fas fa-lock" style="margin-right:4px;color:#e74c3c;"></i>Confirm Your Password</label>
                <div style="position:relative;">
                    <input type="password" id="returnPassword"
                        placeholder="Enter your password to authorize this return" style="padding-right:42px;">
                    <button type="button" onclick="toggleReturnPw()" tabindex="-1"
                        style="position:absolute;right:10px;top:50%;transform:translateY(-50%);background:none;border:none;color:var(--text-secondary);cursor:pointer;font-size:1rem;">
                        <i class="fas fa-eye" id="returnPwIcon"></i>
                    </button>
                </div>
            </div>
            <div class="modal-warning-box">
                <i class="fas fa-info-circle" style="color:#e74c3c;margin-right:5px;"></i>
                <strong>Note:</strong> Items in good condition are added back to inventory. Defective items will create
                an RTV request.
            </div>
            <div class="modal-footer">
                <button class="btn btn-secondary" onclick="closeModal('returnModal')">Cancel</button>
                <button class="btn btn-danger" id="confirmReturnBtn" onclick="submitReturn()">
                    <i class="fas fa-undo-alt"></i> Confirm Return
                </button>
            </div>
        </div>
    </div>

    <!-- ─── Exchange Receipt Modal ─── -->
    <div class="modal-overlay" id="exchangeReceiptModal"
        onclick="if(event.target===this)closeModal('exchangeReceiptModal')">
        <div class="modal-box" style="max-width: 780px; width: 95%; max-height: 85vh; overflow: auto;">
            <h2><i class="fas fa-receipt" style="color:#3498db;margin-right:8px;"></i>Exchange Receipt</h2>
            <p class="modal-sub">This is a view-only copy of the exchange summary for this transaction.</p>
            <div id="exchangeReceiptContent" style="display:grid;gap:12px;"></div>
            <div class="modal-footer">
                <button class="btn btn-secondary" onclick="closeModal('exchangeReceiptModal')">Close</button>
            </div>
        </div>
    </div>

    <!-- ─── Void Modal ─── -->
    <div class="modal-overlay" id="voidModal" onclick="if(event.target===this)closeModal('voidModal')">
        <div class="modal-box">
            <h2><i class="fas fa-ban" style="color:#e74c3c;margin-right:8px;"></i>Void Transaction</h2>
            <p class="modal-sub">This will cancel the entire sale and restore inventory. This action <strong>cannot be
                    undone</strong>.</p>

            <div class="modal-preview" id="voidPreview">
                <div class="modal-preview-icon" style="font-size:1.4rem;color:#e74c3c;">
                    <i class="fas fa-receipt"></i>
                </div>
                <div>
                    <div class="modal-preview-name" id="voidTxnNum">—</div>
                    <div class="modal-preview-meta" id="voidTxnMeta">—</div>
                </div>
            </div>

            <div class="form-group-modal">
                <label>Reason for Voiding</label>
                <textarea id="voidReason" rows="2"
                    placeholder="e.g. Incorrect product, cashier error, customer request…"></textarea>
            </div>

            <div class="form-group-modal">
                <label><i class="fas fa-lock" style="margin-right:4px;color:#e74c3c;"></i>Confirm Your Password</label>
                <div style="position:relative;">
                    <input type="password" id="voidPassword" placeholder="Enter your password to authorize this void"
                        style="padding-right:42px;">
                    <button type="button" onclick="toggleVoidPw()" tabindex="-1"
                        style="position:absolute;right:10px;top:50%;transform:translateY(-50%);background:none;border:none;color:var(--text-secondary);cursor:pointer;font-size:1rem;">
                        <i class="fas fa-eye" id="voidPwIcon"></i>
                    </button>
                </div>
            </div>

            <div class="modal-warning-box" style="background:rgba(231,76,60,0.1);border-color:rgba(231,76,60,0.3);">
                <i class="fas fa-exclamation-triangle" style="color:#e74c3c;margin-right:5px;"></i>
                <strong>Warning:</strong> All items will be voided and stock restored immediately. This void will be
                recorded in the transaction log.
            </div>

            <div class="modal-footer">
                <button class="btn btn-secondary" onclick="closeModal('voidModal')">Cancel</button>
                <button class="btn btn-danger" id="confirmVoidBtn" onclick="submitVoid()">
                    <i class="fas fa-ban"></i> Void Transaction
                </button>
            </div>
        </div>
    </div>

    <!-- Toast -->
    <div id="toastMsg" class="toast-msg" style="display:none;"></div>

    <script>
        // ════════════════════════════════════════
        // FILTER UX — STATUS TABS + DEBOUNCE SEARCH
        // ════════════════════════════════════════

        /** Set status tab and immediately submit the filter form */
        function setStatusTab(val) {
            document.getElementById('statusInput').value = val;
            // reset pagination when changing tab
            const pageInputs = document.querySelectorAll('input[name="page"]');
            pageInputs.forEach(p => p.value = 1);
            document.getElementById('filterForm').submit();
        }

        (function initFilters() {
            const searchInput = document.getElementById('searchInput');
            const dateFrom = document.getElementById('dateFrom');
            const dateTo = document.getElementById('dateTo');
            const form = document.getElementById('filterForm');

            if (!form) return;

            // Debounced search: submit after 600ms idle
            let searchTimer = null;
            if (searchInput) {
                searchInput.addEventListener('input', function () {
                    clearTimeout(searchTimer);
                    searchTimer = setTimeout(function () {
                        form.submit();
                    }, 600);
                });
                // prevent Enter from double-submitting
                searchInput.addEventListener('keydown', function (e) {
                    if (e.key === 'Enter') {
                        e.preventDefault();
                        clearTimeout(searchTimer);
                        form.submit();
                    }
                });
            }

            // Auto-submit when date changes
            if (dateFrom) dateFrom.addEventListener('change', function () { form.submit(); });
            if (dateTo) dateTo.addEventListener('change', function () {
                // If dateTo is set but dateFrom is empty, clear dateTo and ignore
                if (dateTo.value && dateFrom && !dateFrom.value) {
                    dateFrom.value = dateTo.value;
                }
                form.submit();
            });
        })();

        // ════════════════════════════════════════
        // EXPAND / COLLAPSE ITEMS
        // ════════════════════════════════════════
        const _loaded = {}; // cache loaded panels

        function toggleItems(saleId) {
            const expandRow = document.getElementById('expand-' + saleId);
            const saleRow = document.getElementById('sale-row-' + saleId);
            const caret = document.getElementById('caret-' + saleId);
            const panel = document.getElementById('panel-' + saleId);

            const isOpen = expandRow.classList.contains('open');

            if (isOpen) {
                expandRow.classList.remove('open');
                saleRow.classList.remove('expanded');
                return;
            }

            // Open
            expandRow.classList.add('open');
            saleRow.classList.add('expanded');

            if (_loaded[saleId]) return; // already fetched

            // Fetch items via AJAX
            fetch(`sales.php?ajax_items=1&sale_id=${saleId}`)
                .then(r => r.json())
                .then(items => {
                    _loaded[saleId] = true;
                    renderItemsPanel(panel, saleId, items);
                })
                .catch(() => {
                    panel.innerHTML = '<div class="items-loading" style="color:#e74c3c;"><i class="fas fa-exclamation-circle"></i> Failed to load items.</div>';
                });
        }

        function renderItemsPanel(panel, saleId, items) {
            if (!items || items.length === 0) {
                panel.innerHTML = '<div class="items-loading">No items found for this transaction.</div>';
                return;
            }

            const saleStatus = (items[0].Sale_Status || '').toUpperCase();
            const isToday = items[0].Is_Today == 1;
            const isOnline = (items[0].is_Online || '').toUpperCase() === 'YES';

            const canVoid = <?php echo $canVoid ? 'true' : 'false'; ?>;
            const canVoidThis = canVoid && !isOnline && ['COMPLETED', 'PENDING', ''].includes(saleStatus) && isToday;
            const txnNum = items[0].Transaction_Number;
            const isExchangeSale = items.some(it => it.Item_Status === 'EXCHANGED');

            const returnedItems = items.filter(it => it.Item_Status === 'RETURNED');
            const hasUnexchangedReturned = returnedItems.length > 0;

            let rows = '';
            let hasReturnable = false;

            items.forEach((it, i) => {
                const isSold = it.Item_Status === 'SOLD';
                const isReturned = it.Item_Status === 'RETURNED';
                const isExchanged = it.Item_Status === 'EXCHANGED';
                const isVoided = it.Item_Status === 'VOIDED';
               const canReturn = ['COMPLETED', 'DELIVERED'].includes(saleStatus) && isSold;
                if (canReturn) hasReturnable = true;

                const saleSubtotal = parseFloat(it.Sale_Subtotal || 0);
                const saleDiscount = parseFloat(it.Sale_Discount || 0) + parseFloat(it.Sale_Promo_Discount || 0);
                const itemGross = parseFloat(it.Price) * parseInt(it.Quantity);
                const itemDiscount = saleSubtotal > 0 && saleDiscount > 0 ? saleDiscount * (itemGross / saleSubtotal) : 0;
                const itemCredit = itemGross;

                const imgHtml = it.Image_Path
                    ? `<img src="${it.Image_Path}" class="item-thumb" onerror="this.style.display='none';this.nextSibling.style.display='inline-flex';">
               <span class="item-thumb-ph" style="display:none;"><i class="fas fa-shoe-prints"></i></span>`
                    : `<span class="item-thumb-ph"><i class="fas fa-shoe-prints"></i></span>`;

                const badgeCls = { SOLD: 'ib-sold', RETURNED: 'ib-returned', EXCHANGED: 'ib-exchanged', VOIDED: 'ib-voided' }[it.Item_Status] || 'ib-sold';
                const badgeIcon = { SOLD: 'fa-check', RETURNED: 'fa-undo', EXCHANGED: 'fa-exchange-alt', VOIDED: 'fa-ban' }[it.Item_Status] || 'fa-check';

               
                const exchangeBtn = isReturned
                    ? `<a class="btn-exchange-link" href="POS.php?exchange=1&item_id=${it.Item_ID}&sale_id=${it.Sale_ID}&credit=${itemCredit.toFixed(2)}&credit_discount=${itemDiscount.toFixed(2)}&orig_sku=${encodeURIComponent(it.SKU)}"
                onclick="event.stopPropagation()">
                <i class="fas fa-exchange-alt"></i> Exchange
               </a>`
                    : '';

                rows += `
        <tr id="item-row-${it.Item_ID}">
            <td>
                <div style="display:flex;align-items:center;gap:10px;">
                    ${imgHtml}
                    <div>
                        <div class="item-name">${escH(it.Brand + ' ' + it.Product_Name)}</div>
                        <div class="item-sku">${escH(it.SKU)} · ${escH((it.Size || '—') + ' ' + (it.Size_Unit || ''))} · ${escH(it.Color_Name || '—')}</div>
                    </div>
                </div>
            </td>
            <td>${it.Quantity}</td>
            <td>₱${parseFloat(it.Price).toLocaleString('en-PH', { minimumFractionDigits: 2 })}</td>
            <td><strong>₱${parseFloat(it.Subtotal).toLocaleString('en-PH', { minimumFractionDigits: 2 })}</strong></td>
           
            <td>
                <span class="item-badge ${badgeCls}" id="ibadge-${it.Item_ID}">
                    <i class="fas ${badgeIcon}"></i> ${it.Item_Status}
                </span>
            </td>
            <td id="iaction-${it.Item_ID}" onclick="event.stopPropagation()">
                ${exchangeBtn}
            </td>
        </tr>`;
            });

            const returnedItemIdsStr = returnedItems.map(it => it.Item_ID).join(',');
            const totalReturnedCredit = returnedItems.reduce((acc, it) => {
                const gross = parseFloat(it.Price) * parseInt(it.Quantity);
                const saleDiscount = parseFloat(it.Sale_Discount || 0) + parseFloat(it.Sale_Promo_Discount || 0);
                const saleSubtotal = parseFloat(it.Sale_Subtotal || 0);
                const itemDiscount = saleSubtotal > 0 && saleDiscount > 0 ? saleDiscount * (gross / saleSubtotal) : 0;
                return acc + gross;
            }, 0);
            const totalReturnedDiscount = returnedItems.reduce((acc, it) => {
                const gross = parseFloat(it.Price) * parseInt(it.Quantity);
                const saleDiscount = parseFloat(it.Sale_Discount || 0) + parseFloat(it.Sale_Promo_Discount || 0);
                const saleSubtotal = parseFloat(it.Sale_Subtotal || 0);
                return acc + (saleSubtotal > 0 && saleDiscount > 0 ? saleDiscount * (gross / saleSubtotal) : 0);
            }, 0);
            const firstReturnedSku = returnedItems.length > 0 ? returnedItems[0].SKU : '';

            const exchangeReturnedBtn = hasUnexchangedReturned
                ? `<a class="btn-exchange-link" style="background:linear-gradient(135deg, #9b59b6, #8e44ad);"
              href="POS.php?exchange=1&item_id=${returnedItemIdsStr}&sale_id=${saleId}&credit=${totalReturnedCredit.toFixed(2)}&credit_discount=${totalReturnedDiscount.toFixed(2)}&orig_sku=${encodeURIComponent(firstReturnedSku)}"
              onclick="event.stopPropagation()">
              <i class="fas fa-exchange-alt"></i> Exchange Returned Items (₱${totalReturnedCredit.toLocaleString('en-PH', { minimumFractionDigits: 2 })})
           </a>`
                : '';

            const viewExchangeBtn = isExchangeSale
                ? `<button class="btn-exchange-link" onclick="event.stopPropagation();openExchangeReceiptModal(${saleId},'${escJ(txnNum)}')">
               <i class="fas fa-receipt"></i> View Exchange Receipt
           </button>`
                : '';

            const voidBtn = canVoidThis
                ? `<button class="btn-void" onclick="event.stopPropagation();openVoidModal(${saleId},'${escJ(txnNum)}','${saleStatus}',${items.length})">
               <i class="fas fa-ban"></i> Void Entire Transaction
           </button>`
                : '';

            const returnBtn = ['COMPLETED', 'DELIVERED'].includes(saleStatus) && hasReturnable
                ? `<button class="btn-return" onclick="event.stopPropagation();openReturnModal(${saleId},'${escJ(txnNum)}')">
               <i class="fas fa-undo"></i> Return Items
           </button>`
                : '';

            const saleSubtotal = parseFloat(items[0].Sale_Subtotal || 0);
            const saleTotal = parseFloat(items[0].Sale_Total || 0);
            const saleDiscount = Math.max(
                parseFloat(items[0].Sale_Discount || 0) + parseFloat(items[0].Sale_Promo_Discount || 0),
                saleSubtotal - saleTotal
            );

            const discountHtml = saleDiscount > 0
                ? `<span style="color:#e74c3c;font-weight:700;background:rgba(231,76,60,0.1);padding:3px 8px;border-radius:6px;">
               <i class="fas fa-tag"></i> Discount: -₱${saleDiscount.toLocaleString('en-PH', { minimumFractionDigits: 2 })}
           </span>`
                : '';

            panel.innerHTML = `
        <div class="items-panel-title"><i class="fas fa-list" style="margin-right:5px;"></i>Items in this Transaction</div>
        <div style="overflow-x:auto;">
            <table class="items-inner-table">
                <thead>
                    <tr>
                        <th>Product</th>
                        <th>Qty</th>
                        <th>Unit Price</th>
                        <th>Subtotal</th>
                        
                        <th>Status</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>${rows}</tbody>
            </table>
        </div>
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;margin-top:14px;padding-top:12px;border-top:1px solid var(--border-color);">
            <div class="items-panel-actions" style="margin-top:0;padding-top:0;border-top:none;">${exchangeReturnedBtn}${viewExchangeBtn}${voidBtn}${returnBtn}</div>
            <div style="display:flex;gap:14px;align-items:center;font-size:0.84rem;margin-left:auto;">
                <span style="color:var(--text-secondary);">Subtotal: <strong>₱${saleSubtotal.toLocaleString('en-PH', { minimumFractionDigits: 2 })}</strong></span>
                ${discountHtml}
                <span style="font-size:0.95rem;font-weight:800;color:var(--text-primary);">Total: ₱${saleTotal.toLocaleString('en-PH', { minimumFractionDigits: 2 })}</span>
            </div>
        </div>
    `;
        }

        // ════════════════════════════════════════
        // EXCHANGE RECEIPT MODAL
        // ════════════════════════════════════════
        async function openExchangeReceiptModal(saleId, txnNum) {
            const content = document.getElementById('exchangeReceiptContent');
            content.innerHTML = '<div style="padding:24px;text-align:center;color:var(--text-secondary);"><i class="fas fa-spinner fa-spin"></i> Loading exchange receipt...</div>';
            openModal('exchangeReceiptModal');

            try {
                const res = await fetch(`sales.php?ajax_exchange_receipt=1&sale_id=${saleId}`);
                const data = await res.json();
                if (!data.success) throw new Error(data.message || 'Unable to load receipt.');

                const receipt = data.receipt || {};
                const returnedRows = (receipt.returned_items || []).map(item => {
                    const lineTotal = parseFloat(item.Price || 0) * parseInt(item.Quantity || 0);
                    const variantText = [item.Size || '', item.Size_Unit || '', item.Color_Name || ''].filter(Boolean).join(' ');
                    return `
                <div style="padding:10px 0;border-bottom:1px solid var(--border-color);display:flex;justify-content:space-between;gap:12px;align-items:flex-start;">
                    <div>
                        <div style="font-weight:700;">${escH((item.Brand || '') + ' ' + (item.Product_Name || '')).trim()}</div>
                        <div style="font-size:0.75rem;color:var(--text-secondary);">${escH(item.SKU || '')}${variantText ? ' · ' + escH(variantText) : ''}</div>
                    </div>
                    <div style="text-align:right;font-size:0.82rem;">
                        <div>${parseInt(item.Quantity || 0)} x ₱${parseFloat(item.Price || 0).toLocaleString('en-PH', { minimumFractionDigits: 2 })}</div>
                        <div style="font-weight:700;">₱${lineTotal.toLocaleString('en-PH', { minimumFractionDigits: 2 })}</div>
                    </div>
                </div>`;
                }).join('');

                const replacementRows = (receipt.replacement_items || []).map(item => {
                    const lineTotal = parseFloat(item.Price || 0) * parseInt(item.Quantity || 0);
                    const variantText = [item.Size || '', item.Size_Unit || '', item.Color_Name || ''].filter(Boolean).join(' ');
                    return `
                <div style="padding:10px 0;border-bottom:1px solid var(--border-color);display:flex;justify-content:space-between;gap:12px;align-items:flex-start;">
                    <div>
                        <div style="font-weight:700;">${escH((item.Brand || '') + ' ' + (item.Product_Name || '')).trim()}</div>
                        <div style="font-size:0.75rem;color:var(--text-secondary);">${escH(item.SKU || '')}${variantText ? ' · ' + escH(variantText) : ''}</div>
                    </div>
                    <div style="text-align:right;font-size:0.82rem;">
                        <div>${parseInt(item.Quantity || 0)} x ₱${parseFloat(item.Price || 0).toLocaleString('en-PH', { minimumFractionDigits: 2 })}</div>
                        <div style="font-weight:700;">₱${lineTotal.toLocaleString('en-PH', { minimumFractionDigits: 2 })}</div>
                    </div>
                </div>`;
                }).join('');

                content.innerHTML = `
            <div style="display:grid;gap:14px;">
                <div style="border:1px solid var(--border-color);border-radius:12px;padding:16px;background:rgba(255,255,255,0.03);">
                    <div style="font-size:0.82rem;text-transform:uppercase;letter-spacing:0.08em;color:var(--text-secondary);margin-bottom:6px;">Exchange Transaction</div>
                    <div style="font-size:1.05rem;font-weight:800;">${escH(receipt.transaction_number || txnNum || '—')}</div>
                    <div style="font-size:0.82rem;color:var(--text-secondary);margin-top:4px;">Original Sale: ${escH(receipt.original_sale_number || '—')}</div>
                </div>
                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:10px;">
                    <div style="border:1px solid var(--border-color);border-radius:10px;padding:12px;background:rgba(255,255,255,0.025);">
                        <div style="font-size:0.72rem;text-transform:uppercase;letter-spacing:0.08em;color:var(--text-secondary);">Date</div>
                        <div style="font-weight:700;margin-top:4px;">${escH(receipt.sale_date ? new Date(receipt.sale_date).toLocaleString('en-PH', { dateStyle: 'medium', timeStyle: 'short' }) : '—')}</div>
                    </div>
                    <div style="border:1px solid var(--border-color);border-radius:10px;padding:12px;background:rgba(255,255,255,0.025);">
                        <div style="font-size:0.72rem;text-transform:uppercase;letter-spacing:0.08em;color:var(--text-secondary);">Cashier</div>
                        <div style="font-weight:700;margin-top:4px;">${escH(receipt.cashier || '—')}</div>
                    </div>
                    <div style="border:1px solid var(--border-color);border-radius:10px;padding:12px;background:rgba(255,255,255,0.025);">
                        <div style="font-size:0.72rem;text-transform:uppercase;letter-spacing:0.08em;color:var(--text-secondary);">Payment</div>
                        <div style="font-weight:700;margin-top:4px;">${escH(receipt.payment_method || '—')}</div>
                    </div>
                </div>
                <div style="border:1px solid var(--border-color);border-radius:12px;padding:14px;background:rgba(255,255,255,0.03);">
                    <div style="font-size:0.82rem;text-transform:uppercase;letter-spacing:0.08em;color:var(--text-secondary);margin-bottom:8px;">Returned Items</div>
                    ${returnedRows ? returnedRows : '<div style="color:var(--text-secondary);padding:8px 0;">No returned items recorded.</div>'}
                </div>
                <div style="border:1px solid var(--border-color);border-radius:12px;padding:14px;background:rgba(255,255,255,0.03);">
                    <div style="font-size:0.82rem;text-transform:uppercase;letter-spacing:0.08em;color:var(--text-secondary);margin-bottom:8px;">Replacement Items</div>
                    ${replacementRows ? replacementRows : '<div style="color:var(--text-secondary);padding:8px 0;">No replacement items recorded.</div>'}
                </div>
                <div style="border:1px solid var(--border-color);border-radius:12px;padding:14px;background:rgba(255,255,255,0.03);">
                    <div style="display:flex;justify-content:space-between;align-items:center;padding:6px 0;border-bottom:1px solid var(--border-color);">
                        <span style="color:var(--text-secondary);">Exchange Credit</span>
                        <strong>-₱${parseFloat(receipt.exchange_credit || 0).toLocaleString('en-PH', { minimumFractionDigits: 2 })}</strong>
                    </div>
                    <div style="display:flex;justify-content:space-between;align-items:center;padding:6px 0;">
                        <span style="color:var(--text-secondary);">Difference</span>
                        <strong>${parseFloat(receipt.exchange_difference || 0) >= 0 ? '₱' : '-₱'}${Math.abs(parseFloat(receipt.exchange_difference || 0)).toLocaleString('en-PH', { minimumFractionDigits: 2 })}</strong>
                    </div>
                </div>
            </div>`;
            } catch (e) {
                content.innerHTML = '<div style="padding:24px;text-align:center;color:#e74c3c;"><i class="fas fa-exclamation-circle"></i> Failed to load exchange receipt.</div>';
            }
        }

        // ════════════════════════════════════════
        // RETURN MODAL
        // ════════════════════════════════════════
        let _retSaleId = null;

        async function openReturnModal(saleId, txnNum) {
            _retSaleId = saleId;
            const listContainer = document.getElementById('returnItemsList');
            listContainer.innerHTML = '<div style="text-align:center;padding:20px;"><i class="fas fa-spinner fa-spin"></i> Loading transaction items...</div>';

            document.getElementById('returnPassword').value = '';
            const icon = document.getElementById('returnPwIcon');
            if (icon) icon.className = 'fas fa-eye';
            const pw = document.getElementById('returnPassword');
            if (pw) pw.type = 'password';

            openModal('returnModal');

            try {
                const res = await fetch(`sales.php?ajax_items=1&sale_id=${saleId}`);
                const items = await res.json();

                // Filter items that can be returned (status === 'SOLD'), explicitly disallowing 'Sock-Freebies'
                const returnableItems = items.filter(it => it.Item_Status === 'SOLD' && (!it.Category_Name || it.Category_Name.trim().toUpperCase() !== 'SOCK-FREEBIES'));

                if (returnableItems.length === 0) {
                    listContainer.innerHTML = '<div style="text-align:center;padding:20px;color:var(--text-secondary);">No returnable items left in this transaction.</div>';
                    document.getElementById('confirmReturnBtn').disabled = true;
                    return;
                }

                document.getElementById('confirmReturnBtn').disabled = false;

                let html = '<table style="width:100%;border-collapse:collapse;font-size:0.85rem;color:var(--text-primary);">';
                html += '<thead style="border-bottom:1px solid var(--border-color);text-align:left;">';
                html += '<tr><th style="padding:5px;"></th><th style="padding:5px;">Item</th><th style="width:70px;padding:5px;text-align:center;">Qty</th><th style="width:180px;padding:5px;">Reason for Return</th></tr>';
                html += '</thead><tbody>';

                returnableItems.forEach(it => {
                    html += `
            <tr style="border-bottom:1px dotted var(--border-color);" data-item-id="${it.Item_ID}" data-variant-id="${it.Variant_ID}" data-price="${it.Price}">
                <td style="padding:10px 5px;text-align:center;vertical-align:middle;">
                    <input type="checkbox" class="ret-check" onchange="toggleRetItemRow(this)" style="width:16px;height:16px;cursor:pointer;">
                </td>
                <td style="padding:10px 5px;vertical-align:middle;">
                    <div style="font-weight:700;">${escH(it.Brand + ' ' + it.Product_Name)}</div>
                    <div style="font-size:0.75rem;color:var(--text-secondary);">${escH(it.SKU)} · ${escH(it.Size)} ${escH(it.Size_Unit)}</div>
                    <div style="font-size:0.75rem;color:var(--text-secondary);">Price: ₱${parseFloat(it.Price).toLocaleString('en-PH', { minimumFractionDigits: 2 })}</div>
                </td>
                <td style="padding:10px 5px;vertical-align:middle;text-align:center;">
                    <input type="number" class="ret-qty" value="1" min="1" max="${it.Quantity}" disabled 
                           style="width:55px;padding:3px 5px;border-radius:4px;border:1px solid var(--border-color);text-align:center;background:transparent;color:inherit;">
                    <span style="font-size:0.75rem;color:var(--text-secondary);display:block;text-align:center;">Max: ${it.Quantity}</span>
                </td>
                <td style="padding:10px 5px;vertical-align:middle;">
                    <input type="text" class="ret-reason" placeholder="e.g. Defective, wrong size" disabled required 
                           style="width:100%;padding:5px;border-radius:4px;border:1px solid var(--border-color);font-size:0.78rem;background:transparent;color:inherit;">
                </td>
            </tr>`;
                });
                html += '</tbody></table>';
                listContainer.innerHTML = html;

            } catch (e) {
                listContainer.innerHTML = '<div style="text-align:center;padding:20px;color:#e74c3c;"><i class="fas fa-exclamation-circle"></i> Failed to load transaction items.</div>';
            }
        }

        function toggleRetItemRow(chk) {
            const tr = chk.closest('tr');
            const qtyInput = tr.querySelector('.ret-qty');
            const reasonInput = tr.querySelector('.ret-reason');
            qtyInput.disabled = !chk.checked;
            reasonInput.disabled = !chk.checked;
            if (chk.checked) {
                reasonInput.focus();
            }
        }

        function toggleReturnPw() {
            const pw = document.getElementById('returnPassword');
            const icon = document.getElementById('returnPwIcon');
            if (pw.type === 'password') { pw.type = 'text'; icon.className = 'fas fa-eye-slash'; }
            else { pw.type = 'password'; icon.className = 'fas fa-eye'; }
        }

        async function submitReturn() {
            const pass = document.getElementById('returnPassword').value;

            if (!pass) {
                showToast('Password confirmation is required.', 'error');
                document.getElementById('returnPassword').focus();
                return;
            }

            const rows = document.querySelectorAll('#returnItemsList tbody tr');
            const selectedItems = [];
            let isValid = true;

            rows.forEach(tr => {
                const chk = tr.querySelector('.ret-check');
                if (chk && chk.checked) {
                    const itemId = tr.getAttribute('data-item-id');
                    const variantId = tr.getAttribute('data-variant-id');
                    const price = parseFloat(tr.getAttribute('data-price'));
                    const qty = parseInt(tr.querySelector('.ret-qty').value);
                    const maxQty = parseInt(tr.querySelector('.ret-qty').max);
                    const reasonInput = tr.querySelector('.ret-reason');
                    const reasonVal = reasonInput.value.trim();

                    if (!reasonVal) {
                        showToast('Please enter a reason for each returned item.', 'error');
                        reasonInput.focus();
                        isValid = false;
                        return;
                    }

                    if (qty < 1 || qty > maxQty) {
                        showToast('Invalid return quantity selected.', 'error');
                        isValid = false;
                        return;
                    }

                    selectedItems.push({
                        item_id: itemId,
                        variant_id: variantId,
                        price: price,
                        qty: qty,
                        reason: reasonVal
                    });
                }
            });

            if (!isValid) return;

            if (selectedItems.length === 0) {
                showToast('Please select at least one item to return.', 'error');
                return;
            }

            const btn = document.getElementById('confirmReturnBtn');
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Verifying…';

            try {
                const fd = new FormData();
                fd.append('action', 'return_sale');
                fd.append('sale_id', _retSaleId);
                fd.append('reason', selectedItems[0].reason); // Fallback for single reason fields
                fd.append('confirm_password', pass);
                fd.append('items', JSON.stringify(selectedItems));

                const res = await fetch('sales.php', { method: 'POST', body: fd });
                const data = await res.json();

                if (data.success) {
                    closeModal('returnModal');
                    showToast(data.message, 'success');

                    if (data.credit > 0) {
                        window.location.href = `POS.php?exchange=1&item_id=${data.item_id}&sale_id=${_retSaleId}&credit=${data.credit}&credit_discount=${data.credit_discount || 0}&orig_sku=${encodeURIComponent(data.orig_sku || '')}`;
                    } else {
                        location.reload();
                    }
                } else {
                    showToast(data.message || 'Return failed.', 'error');
                    const pwField = document.getElementById('returnPassword');
                    pwField.style.borderColor = '#e74c3c';
                    pwField.style.animation = 'none';
                    setTimeout(() => { pwField.style.animation = 'shakeField 0.4s ease'; }, 10);
                    setTimeout(() => { pwField.style.borderColor = ''; pwField.style.animation = ''; }, 800);
                }
            } catch (e) {
                showToast('Network error. Please try again.', 'error');
            } finally {
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-undo-alt"></i> Confirm Return';
            }
        }

        // ════════════════════════════════════════
        // VOID MODAL
        // ════════════════════════════════════════
        let _voidSaleId = null;

        function openVoidModal(saleId, txnNum, status, itemCount) {
            _voidSaleId = saleId;
            document.getElementById('voidTxnNum').textContent = txnNum;
            document.getElementById('voidTxnMeta').textContent = `${itemCount} item(s)  ·  Status: ${status}`;
            document.getElementById('voidReason').value = '';
            document.getElementById('voidPassword').value = '';
            const icon = document.getElementById('voidPwIcon');
            if (icon) icon.className = 'fas fa-eye';
            const pw = document.getElementById('voidPassword');
            if (pw) pw.type = 'password';
            openModal('voidModal');
            setTimeout(() => document.getElementById('voidReason').focus(), 200);
        }

        function toggleVoidPw() {
            const pw = document.getElementById('voidPassword');
            const icon = document.getElementById('voidPwIcon');
            if (pw.type === 'password') { pw.type = 'text'; icon.className = 'fas fa-eye-slash'; }
            else { pw.type = 'password'; icon.className = 'fas fa-eye'; }
        }

        async function submitVoid() {
            const reason = document.getElementById('voidReason').value.trim();
            const pass = document.getElementById('voidPassword').value;

            if (!reason) {
                showToast('Please enter a reason for voiding.', 'error');
                document.getElementById('voidReason').focus();
                return;
            }
            if (!pass) {
                showToast('Password confirmation is required.', 'error');
                document.getElementById('voidPassword').focus();
                return;
            }

            const btn = document.getElementById('confirmVoidBtn');
            btn.disabled = true;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Verifying…';

            try {
                const fd = new FormData();
                fd.append('action', 'void_sale');
                fd.append('sale_id', _voidSaleId);
                fd.append('reason', reason);
                fd.append('confirm_password', pass);

                const res = await fetch('sales.php', { method: 'POST', body: fd });
                const data = await res.json();

                if (data.success) {
                    closeModal('voidModal');
                    showToast(data.message, 'success');

                    // Update badge on the transaction row
                    const row = document.getElementById('sale-row-' + _voidSaleId);
                    if (row) {
                        const badge = row.querySelector('.sale-badge');
                        if (badge) badge.outerHTML = '<span class="sale-badge sb-voided"><i class="fas fa-ban"></i> Voided</span>';
                    }

                    // Reload the expanded items panel
                    delete _loaded[_voidSaleId];
                    const expandRow = document.getElementById('expand-' + _voidSaleId);
                    if (expandRow?.classList.contains('open')) {
                        const panel = document.getElementById('panel-' + _voidSaleId);
                        panel.innerHTML = '<div class="items-loading"><i class="fas fa-spinner fa-spin"></i> Reloading…</div>';
                        fetch(`sales.php?ajax_items=1&sale_id=${_voidSaleId}`)
                            .then(r => r.json())
                            .then(items => renderItemsPanel(panel, _voidSaleId, items));
                    }
                } else {
                    showToast(data.message || 'Void failed.', 'error');
                    // Shake the password field on wrong password
                    const pwField = document.getElementById('voidPassword');
                    pwField.style.borderColor = '#e74c3c';
                    pwField.style.animation = 'none';
                    setTimeout(() => { pwField.style.animation = 'shakeField 0.4s ease'; }, 10);
                    setTimeout(() => { pwField.style.borderColor = ''; pwField.style.animation = ''; }, 800);
                }
            } catch {
                showToast('Network error. Please try again.', 'error');
            } finally {
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-ban"></i> Void Transaction';
            }
        }

        // ════════════════════════════════════════
        // MODAL HELPERS
        // ════════════════════════════════════════
        function openModal(id) { document.getElementById(id).classList.add('active'); }
        function closeModal(id) { document.getElementById(id).classList.remove('active'); }

        document.addEventListener('keydown', e => {
            if (e.key === 'Escape') {
                closeModal('returnModal');
                closeModal('voidModal');
                closeModal('exchangeReceiptModal');
            }
        });

        // ════════════════════════════════════════
        // TOAST
        // ════════════════════════════════════════
        let _toastTimer = null;
        function showToast(msg, type = 'success') {
            const el = document.getElementById('toastMsg');
            el.className = 'toast-msg toast-' + type;
            el.innerHTML = (type === 'success' ? '<i class="fas fa-check-circle"></i>' : '<i class="fas fa-exclamation-circle"></i>') + ' ' + msg;
            el.style.display = 'flex';
            el.style.opacity = '1';
            if (_toastTimer) clearTimeout(_toastTimer);
            _toastTimer = setTimeout(() => {
                el.style.opacity = '0';
                setTimeout(() => { el.style.display = 'none'; }, 400);
            }, 4500);
        }

        // ════════════════════════════════════════
        // STRING HELPERS
        // ════════════════════════════════════════
        function escH(s) { return String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;'); }
        function escJ(s) { return String(s || '').replace(/\\/g, '\\\\').replace(/'/g, "\\'").replace(/"/g, '\\"'); }

        // ════════════════════════════════════════
        // AUTO SUBMIT FILTERS
        // ════════════════════════════════════════
        document.addEventListener('DOMContentLoaded', () => {
            const form = document.getElementById('filterForm');
            if (!form) return;

            const searchInput = form.querySelector('input[name="search"]');
            const dateFromInput = form.querySelector('input[name="date_from"]');
            const dateToInput = form.querySelector('input[name="date_to"]');
            const statusSelect = form.querySelector('select[name="status"]');

            // Auto submit on change for status select
            if (statusSelect) {
                statusSelect.addEventListener('change', () => form.submit());
            }

            // Smart auto submit for date fields (triggers on blur/enter to avoid premature submit while typing)
            [dateFromInput, dateToInput].forEach(elem => {
                if (elem) {
                    let originalValue = elem.value;
                    elem.addEventListener('focus', () => {
                        originalValue = elem.value;
                    });
                    elem.addEventListener('blur', () => {
                        if (elem.value !== originalValue) {
                            form.submit();
                        }
                    });
                    elem.addEventListener('keydown', (e) => {
                        if (e.key === 'Enter') {
                            e.preventDefault();
                            if (elem.value !== originalValue) {
                                form.submit();
                            }
                        }
                    });
                }
            });

            // Debounced search auto submit
            let searchTimeout;
            if (searchInput) {
                searchInput.addEventListener('input', () => {
                    clearTimeout(searchTimeout);
                    searchTimeout = setTimeout(() => {
                        form.submit();
                    }, 600);
                });

                // Maintain cursor focus at end of value on reload if search parameter is present
                const urlParams = new URLSearchParams(window.location.search);
                if (urlParams.has('search') && urlParams.get('search').trim() !== '') {
                    const val = searchInput.value;
                    searchInput.value = '';
                    searchInput.focus();
                    searchInput.value = val;
                }
            }
        });
    </script>
</body>

</html>