<?php
session_start();
ignore_user_abort(true);
set_time_limit(60);
require_once 'config.php';
require_once 'includes/mailer_config.php';

header('Content-Type: application/json');

if (empty($_SESSION['User_id'])) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Invalid request method']);
    exit;
}

$sale_id = (int) ($_POST['sale_id'] ?? 0);
$new_status = trim($_POST['status'] ?? '');
$rider_name = trim($_POST['rider_name'] ?? '');
$rider_contact = trim($_POST['rider_contact'] ?? '');
$rider_vehicle = trim($_POST['rider_vehicle'] ?? '');
$is_delivery_retry = ($_POST['delivery_retry'] ?? '') === '1';
$cancel_reason = trim($_POST['cancel_reason'] ?? '');

$allowed = [
    'Payment Verification',
    'Payment Verified',
    'Re-upload Proof of Payment',
    'Preparing Order',
    'Cancelled',
    'CANCELLED',
    'Preparing to Ship',
    'Rider Assigned',
    'Shipped',
    'Out for Delivery',
    'Delivered',
    'Completed',
    'Delivery Concern',
    'Delivery Issue',
    'Delivery Confirmation',
    'Delivery Confirmation Pending',
    'Pending Delivery Confirmation',
    'PENDING',
    'CONFIRMED',
    'PREPARING',
    'AWAITING_RIDER',
    'READY_FOR_PICKUP'
];

if (!$sale_id || !in_array(strtolower($new_status), array_map('strtolower', $allowed))) {
    echo json_encode(['success' => false, 'error' => 'Invalid parameters']);
    exit;
}

try {
    $db = new Database();
    $conn = $db->getConnection();

    $conn->exec("ALTER TABLE sales ADD COLUMN IF NOT EXISTS Handled_By INT NULL DEFAULT NULL");
    $conn->exec("ALTER TABLE customer_orders ADD COLUMN IF NOT EXISTS Handled_By INT NULL DEFAULT NULL");
    $conn->exec("ALTER TABLE sales ADD COLUMN IF NOT EXISTS Handled_Date TIMESTAMP NULL DEFAULT NULL AFTER Handled_By");
    $conn->exec("ALTER TABLE customer_orders ADD COLUMN IF NOT EXISTS Handled_Date TIMESTAMP NULL DEFAULT NULL AFTER Handled_By");
    // Revenue recognition: set once when payment is confirmed, never changed afterwards.
    $conn->exec("ALTER TABLE sales ADD COLUMN IF NOT EXISTS Payment_Verified_At TIMESTAMP NULL DEFAULT NULL");
    $conn->exec("ALTER TABLE sales ADD COLUMN IF NOT EXISTS Revenue_Date TIMESTAMP GENERATED ALWAYS AS (COALESCE(Payment_Verified_At, Sale_Date)) VIRTUAL");

    $handledBy = (int) $_SESSION['User_id'];
    $conn->beginTransaction();

    // If cancelling — revert stock back to inventory
    if ($new_status === 'CANCELLED' || $new_status === 'Cancelled') {
        // Get all items for this sale
        $itemsStmt = $conn->prepare("
            SELECT Variant_ID, Quantity, Price, Supplier_ID FROM sales_item WHERE Sale_ID = ?
        ");
        $itemsStmt->execute([$sale_id]);
        $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

        // Log the restore as stock movement rows so Inventory Movement stays
        // in tally. Previously the restore wrote no activity_details, leaving
        // phantom stock against the movement ledger.
        $restoreActId = null;
        $restoreActStmt = $conn->prepare("INSERT INTO activity (Activity_Type, Activity_Number, Processed_By, Reference_ID, Status, Notes) VALUES ('ADJUSTMENT', ?, ?, ?, 'COMPLETED', ?)");
        $restoreDetStmt = $conn->prepare("INSERT INTO activity_details (Activity_ID, Variant_ID, Quantity, Previous_Stock, New_Stock, Unit_Price) VALUES (?, ?, ?, ?, ?, ?)");
        $restorePrevStmt = $conn->prepare("SELECT Quantity_In_Stock FROM inventory WHERE Variant_ID = ?");
        $restoreTransNum = $conn->prepare("SELECT Transaction_Number FROM sales WHERE Sale_ID = ? LIMIT 1");
        $restoreTransNum->execute([$sale_id]);
        $restoreTransLabel = '#' . ($restoreTransNum->fetchColumn() ?: $sale_id);

        // Restore stock for each item
        $restoreStmt = $conn->prepare("
            UPDATE inventory 
            SET Quantity_In_Stock = Quantity_In_Stock + ?
            WHERE Variant_ID = ?
        ");
        foreach ($items as $item) {
            $oQty = (int) $item['Quantity'];
            $oVarId = (int) $item['Variant_ID'];
            $restorePrevStmt->execute([$oVarId]);
            $prevStock = $restorePrevStmt->fetchColumn();
            $prevStock = ($prevStock === false) ? 0 : (int) $prevStock;

            $restoreStmt->execute([$item['Quantity'], $item['Variant_ID']]);

            if ($restoreActId === null) {
                $restoreActStmt->execute([
                    generateActivityNumber($conn),
                    $handledBy,
                    $sale_id,
                    '[CANCELLED ORDER RESTORE] Stock returned for cancelled order ' . $restoreTransLabel . ' (' . count($items) . ' item(s)).'
                ]);
                $restoreActId = (int) $conn->lastInsertId();
            }
            $restoreDetStmt->execute([$restoreActId, $oVarId, $oQty, $prevStock, $prevStock + $oQty, (float) ($item['Price'] ?? 0)]);

            // ── Also restore to supplier_inventory ──
            $supId = !empty($item['Supplier_ID']) ? (int) $item['Supplier_ID'] : 0;
            if ($supId <= 0) {
                $resolved = resolve_variant_supplier($conn, $oVarId);
                if ($resolved !== null) {
                    $supId = (int) $resolved;
                }
            }
            if ($supId > 0 && $oQty > 0) {
                $conn->prepare("
                    INSERT INTO supplier_inventory (Variant_ID, Supplier_ID, Quantity)
                    VALUES (?, ?, ?)
                    ON DUPLICATE KEY UPDATE Quantity = Quantity + VALUES(Quantity), Last_Updated = CURRENT_TIMESTAMP
                ")->execute([$oVarId, $supId, $oQty]);
            }
        }

        // Also update sales_item status
        $conn->prepare("UPDATE sales_item SET Status = 'CANCELLED' WHERE Sale_ID = ?")
            ->execute([$sale_id]);
    }

    $shipping_fee = isset($_POST['shipping_fee']) ? floatval($_POST['shipping_fee']) : null;

    if ($is_delivery_retry && ($new_status !== 'Out for Delivery' || $rider_name === '' || $rider_contact === '' || $shipping_fee === null || $shipping_fee < 0)) {
        throw new Exception('Rider name, contact, and shipping fee are required for delivery retry.');
    }

    // ── Is this actually a status change? ────────────────────────────────────
    // Everything below (sales/customer_orders/activity updates, the audit row)
    // is driven by the requested transition, not by whether one occurred. A
    // client that re-sends the status an order already holds would therefore
    // append a duplicate audit row and re-stamp activity.Transaction_Date to
    // NOW(), which both invents a new event and rewrites the timestamp of the
    // real one. Read the current status first and only treat this as a change
    // when it genuinely differs.
    //
    // Comparison is case/whitespace-insensitive because the status vocabulary
    // is a varchar written from many places ('COMPLETED', 'Completed'), while
    // the caller has already been through the same normalisation at the
    // whitelist check above.
    $currentStatusStmt = $conn->prepare("SELECT Transaction_Number, is_Online, Status FROM sales WHERE Sale_ID = ?");
    $currentStatusStmt->execute([$sale_id]);
    $currentSale = $currentStatusStmt->fetch(PDO::FETCH_ASSOC);

    if ($currentSale === false) {
        throw new Exception('Order not found.');
    }

    $currentStatus = trim((string) ($currentSale['Status'] ?? ''));
    $isStatusChange = (strcasecmp($currentStatus, trim($new_status)) !== 0);

    // Update sale status (and shipping fee if provided)
    if ($shipping_fee !== null && $shipping_fee >= 0) {
        if ($is_delivery_retry) {
            $conn->prepare("UPDATE sales SET Status = ?, Handled_By = ?, Handled_Date = NOW(), Shipping_Fee = ?, Rider_Name = ?, Rider_Contact = ?, Rider_Vehicle = ? WHERE Sale_ID = ?")
                ->execute([$new_status, $handledBy, $shipping_fee, $rider_name, $rider_contact, $rider_vehicle, $sale_id]);
        } else {
            $conn->prepare("UPDATE sales SET Status = ?, Handled_By = ?, Handled_Date = NOW(), Shipping_Fee = ? WHERE Sale_ID = ?")
                ->execute([$new_status, $handledBy, $shipping_fee, $sale_id]);
        }

        $customerOrderUpdate = "UPDATE customer_orders SET Status = ?, Handled_By = ?, Handled_Date = NOW(), Shipping_Fee = ?";
        $customerOrderUpdate .= ($new_status === 'Delivered' ? ", Delivered_At = NOW()" : "") . " WHERE Transaction_Number = (SELECT Transaction_Number FROM sales WHERE Sale_ID = ?)";
        $conn->prepare($customerOrderUpdate)->execute([$new_status, $handledBy, $shipping_fee, $sale_id]);
    } else {
        $conn->prepare("UPDATE sales SET Status = ?, Handled_By = ?, Handled_Date = NOW() WHERE Sale_ID = ?")
            ->execute([$new_status, $handledBy, $sale_id]);

        $conn->prepare("
            UPDATE customer_orders SET Status = ?, Handled_By = ?, Handled_Date = NOW()
            " . ($new_status === 'Delivered' ? ", Delivered_At = NOW()" : "") . "
            WHERE Transaction_Number = (SELECT Transaction_Number FROM sales WHERE Sale_ID = ?)
        ")->execute([$new_status, $handledBy, $sale_id]);
    }

    // ── Save the cashier's cancellation reason (shown to the customer) ──────
    // Written only when the status is actually being set to Cancelled, and
    // only when a reason was chosen in the POS cancel modal. Guarded by an
    // information_schema check (prepared statement) so a missing column can
    // never break the cancellation itself.
    if (($new_status === 'CANCELLED' || $new_status === 'Cancelled') && $cancel_reason !== '') {
        $reasonColStmt = $conn->prepare("
            SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'customer_orders' AND COLUMN_NAME = 'cancel_reason'
        ");
        $reasonColStmt->execute();
        if ((int) $reasonColStmt->fetchColumn() > 0) {
            $conn->prepare("
                UPDATE customer_orders SET cancel_reason = ?
                WHERE Transaction_Number = (SELECT Transaction_Number FROM sales WHERE Sale_ID = ?)
            ")->execute([mb_substr($cancel_reason, 0, 255), $sale_id]);
        }
    }

    // ── Revenue recognition timestamp ──────────────────────────────────────
    // Records the exact moment payment is confirmed, and ONLY that moment.
    // COALESCE guarantees it is written once: later status changes
    // (Preparing to Ship, Shipped, Delivered, Completed)
    // can never overwrite or re-trigger it, so revenue is never double counted.
    // Deliberately NOT derived from Handled_Date, which changes on every transition.
    $paymentConfirmedStatuses = ['payment verified'];
    if (in_array(strtolower($new_status), $paymentConfirmedStatuses, true)) {
        $conn->prepare("
            UPDATE sales
            SET Payment_Verified_At = COALESCE(Payment_Verified_At, NOW())
            WHERE Sale_ID = ?
        ")->execute([$sale_id]);
    }

    // Fetch transaction number and online status for logging
    $saleMetaStmt = $conn->prepare("SELECT Transaction_Number, is_Online FROM sales WHERE Sale_ID = ?");
    $saleMetaStmt->execute([$sale_id]);
    $saleMeta = $saleMetaStmt->fetch(PDO::FETCH_ASSOC);
    $transNum = $saleMeta['Transaction_Number'] ?? ('#' . $sale_id);
    $isOnline = ($saleMeta['is_Online'] ?? '') === 'Yes';

    // UPDATE activity status, Processed_By, and timestamp.
    // Transaction_Date is the moment the order actually reached this status, so
    // it is only moved on a real transition. Re-sending the same status must
    // leave the original timestamp alone, otherwise the event that really
    // happened is re-dated to whenever the duplicate request arrived.
    if ($isStatusChange) {
        $conn->prepare("
            UPDATE activity SET Status = ?, Processed_By = ?, Transaction_Date = NOW()
            WHERE Activity_Number = ?
        ")->execute([$new_status, $handledBy, $transNum]);
    }

    // Log action to system_audit_logs for Recent Activity feed.
    // Written only on a real transition, so re-submitting the current status
    // cannot add a second row for an event that already has one.
    if ($isStatusChange) {
        $auditAction = $isOnline ? 'ONLINE_ORDER_UPDATE' : 'ORDER_STATUS_UPDATE';
        $auditDesc = "Updated order #{$transNum} status to '{$new_status}'";

        if (strtolower($new_status) === 'payment verified') {
            $auditAction = 'PAYMENT_VERIFIED';
            $auditDesc = "Approved payment verification for online order #{$transNum}";
        } elseif (strtolower($new_status) === 're-upload proof of payment') {
            $auditAction = 'PAYMENT_REJECTED';
            $auditDesc = "Requested payment proof re-upload for online order #{$transNum}";
        } elseif ($is_delivery_retry) {
            $auditAction = 'DELIVERY_RETRY';
            $auditDesc = "Re-attempted delivery for online order #{$transNum} (Rider: {$rider_name})";
        } elseif (in_array(strtolower($new_status), ['cancelled', 'voided'])) {
            $auditAction = 'ORDER_CANCELLED';
            $auditDesc = "Cancelled order #{$transNum}";
        }

        $conn->prepare("
            INSERT INTO system_audit_logs (User_ID, Action, Entity_ID, Description, Log_Date) 
            VALUES (?, ?, ?, ?, NOW())
        ")->execute([$handledBy, $auditAction, $sale_id, $auditDesc]);
    }

    // ── Attribution stamps based on status ──────────────────────────────────

    // 1. Payment Verified / Preparing to Ship → stamp who handled & processed
    if (in_array(strtolower($new_status), ['payment verified', 'preparing to ship'])) {
        $conn->prepare("
            UPDATE sales SET User_ID = COALESCE(User_ID, ?), Handled_By = ?
            WHERE Sale_ID = ?
        ")->execute([$handledBy, $handledBy, $sale_id]);

        $conn->prepare("
            UPDATE activity
            SET Processed_By = ?,
                Approved_By  = COALESCE(Approved_By, ?)
            WHERE Activity_Number = ?
        ")->execute([$handledBy, $handledBy, $transNum]);
    }

    // 2. Delivered / Completed → stamp who confirmed receipt
    if (in_array(strtolower($new_status), ['delivered', 'completed'])) {
        $conn->prepare("
            UPDATE activity
            SET Received_By = ?, Processed_By = ?
            WHERE Activity_Number = ?
        ")->execute([$handledBy, $handledBy, $transNum]);
    }


    // Insert Customer Notification
    $custStmt = $conn->prepare("
        SELECT c.Customer_ID, c.Transaction_Number
        FROM customer_orders c
        JOIN sales s ON c.Transaction_Number = s.Transaction_Number
        WHERE s.Sale_ID = ?
    ");
    $custStmt->execute([$sale_id]);
    $custTarget = $custStmt->fetch(PDO::FETCH_ASSOC);

    if ($custTarget && !empty($custTarget['Customer_ID'])) {
        $cId = $custTarget['Customer_ID'];
        $orderNum = $custTarget['Transaction_Number'] ?: $sale_id;
        $msg = "";
        $link = null;

        // Kunin ang Order_ID para sa deep-link papuntang order_summary.php
        $orderIdStmt = $conn->prepare("SELECT Order_ID FROM customer_orders WHERE Transaction_Number = ?");
        $orderIdStmt->execute([$custTarget['Transaction_Number']]);
        $realOrderId = $orderIdStmt->fetchColumn();

        if ($realOrderId) {
            $link = "order_summary.php?id=" . $realOrderId;
        } elseif (!empty($custTarget['Transaction_Number'])) {
            $link = "order_summary.php?trans=" . urlencode($custTarget['Transaction_Number']);
        }

        // Fetch current shipping fee for custom notification
        $currentFee = $shipping_fee;
        if ($currentFee === null || $currentFee < 0) {
            $sfStmt = $conn->prepare("SELECT Shipping_Fee FROM sales WHERE Sale_ID = ?");
            $sfStmt->execute([$sale_id]);
            $currentFee = floatval($sfStmt->fetchColumn() ?: 0);
        }

        switch (strtoupper($new_status)) {
            // ── Title-case / spaced statuses (walk-in / general order flow) ──
            case 'PAYMENT VERIFICATION':
                $msg = "Your order #$orderNum has been received and is currently waiting for payment verification.";
                break;
            case 'PAYMENT VERIFIED':
                $msg = "Great news! Your payment for order #$orderNum has been verified. We are now preparing your order.";
                break;
            case 'RE-UPLOAD PROOF OF PAYMENT':
                $msg = "Your payment proof for order #$orderNum could not be verified. Please upload a clearer proof of payment to continue processing your order.";
                if ($realOrderId)
                    $link = "order_summary.php?id=" . $realOrderId;
                break;
            case 'CANCELLED':
                $msg = "Unfortunately, your order #$orderNum has been cancelled. Please contact customer support if you believe this was a mistake.";
                if ($cancel_reason !== '') {
                    $msg .= " Reason: " . $cancel_reason;
                }
                break;
            case 'PREPARING TO SHIP':
                $msg = "Your order #$orderNum has been packed and is now preparing for shipment.";
                break;
            case 'RIDER ASSIGNED':
                $msg = "A delivery rider has been assigned to your order #$orderNum.";
                break;
            case 'SHIPPED':
                $msg = "Your order #$orderNum has been shipped and is on its way.";
                break;
            case 'OUT FOR DELIVERY':
                if ($currentFee > 0) {
                    $formattedFee = number_format($currentFee, 2);
                    $msg = "Your order #$orderNum is out for delivery! Please prepare ₱{$formattedFee} for your shipping fee (Cash on Delivery). Please keep your phone available.";
                } else {
                    $msg = "Your order #$orderNum is out for delivery. Please keep your phone available.";
                }
                break;
            case 'DELIVERED':
                $msg = "Your order #$orderNum has been marked as delivered.";
                break;
            case 'COMPLETED':
                $msg = "Your order #$orderNum has been successfully completed. Thank you for shopping with us!";
                break;

            // ── Underscore / online-order tracking statuses (previously missing) ──
            case 'PENDING':
                $msg = "Your order #$orderNum has been placed and is awaiting confirmation.";
                break;
            case 'CONFIRMED':
                $msg = "Your order #$orderNum has been confirmed and is now Order Placed.";
                break;
            case 'PREPARING':
                $msg = "Your order #$orderNum is now being prepared.";
                break;
            case 'AWAITING_RIDER':
                $msg = "Your order #$orderNum has been packed and is waiting for a rider to be assigned.";
                break;
            case 'READY_FOR_PICKUP':
                $msg = "Your order #$orderNum is ready for pickup!";
                break;
            case 'DELIVERY CONCERN':
                $msg = "We have recorded your delivery concern for order #$orderNum. Our staff will contact you as soon as possible.";
                break;
            case 'DELIVERY ISSUE':
                $msg = "We have flagged order #$orderNum as a delivery issue. Our team is reviewing this with the rider and customer.";
                break;
            case 'DELIVERY CONFIRMATION':
                $msg = "Your order #$orderNum has been delivered. Have you received it? Please confirm via your notifications.";
                break;
            case 'DELIVERY CONFIRMATION PENDING':
                $msg = "Your order #$orderNum is awaiting delivery confirmation. Please let us know once you have received it.";
                break;
            case 'PENDING DELIVERY CONFIRMATION':
                $msg = "Your order #$orderNum is pending delivery confirmation. Please let us know once you have received it.";
                break;
        }

        // Insert notification if a message was resolved for this status
        // Insert notification if a message was resolved for this status
        if (!empty($msg)) {
            $notifStore = $conn->prepare("INSERT INTO notifications (User_ID, Target_Role, Type, Message, Link) VALUES (?, 'CUSTOMER', 'ORDER_UPDATE', ?, ?)");
            $notifStore->execute([$cId, $msg, $link]);
        }
    }

    $conn->commit();

    // Fast non-blocking response to browser so UI updates instantly!
    $resStr = json_encode(['success' => true]);
    if (ob_get_level() > 0) {
        ob_end_clean();
    }
    header("Content-Type: application/json");
    header("Content-Length: " . strlen($resStr));
    header("Connection: close");
    echo $resStr;
    flush();

    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }

    // Send email in background after client receives success!
    if (in_array(strtoupper($new_status), ['OUT FOR DELIVERY', 'OUT_FOR_DELIVERY'])) {
        sendOutForDeliveryEmail($conn, $sale_id);
    }
    exit;

} catch (Exception $e) {
    $conn->rollBack();
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}