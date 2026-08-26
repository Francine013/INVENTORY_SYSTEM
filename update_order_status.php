<?php
session_start();
require_once 'config.php';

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

$allowed = [
    'Payment Verification',
    'Payment Verified',
    'Re-upload Proof of Payment',
    'Cancelled',
    'CANCELLED',
    'Preparing Order',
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

    $handledBy = (int) $_SESSION['User_id'];
    $conn->beginTransaction();

    // If cancelling — revert stock back to inventory
    if ($new_status === 'CANCELLED' || $new_status === 'Cancelled') {
        // Get all items for this sale
        $itemsStmt = $conn->prepare("
            SELECT Variant_ID, Quantity FROM sales_item WHERE Sale_ID = ?
        ");
        $itemsStmt->execute([$sale_id]);
        $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

        // Restore stock for each item
        $restoreStmt = $conn->prepare("
            UPDATE inventory 
            SET Quantity_In_Stock = Quantity_In_Stock + ?
            WHERE Variant_ID = ?
        ");
        foreach ($items as $item) {
            $restoreStmt->execute([$item['Quantity'], $item['Variant_ID']]);
        }

        // Also update sales_item status
        $conn->prepare("UPDATE sales_item SET Status = 'CANCELLED' WHERE Sale_ID = ?")
            ->execute([$sale_id]);
    }

    $shipping_fee = isset($_POST['shipping_fee']) ? floatval($_POST['shipping_fee']) : null;

    if ($is_delivery_retry && ($new_status !== 'Out for Delivery' || $rider_name === '' || $rider_contact === '' || $shipping_fee === null || $shipping_fee < 0)) {
        throw new Exception('Rider name, contact, and shipping fee are required for delivery retry.');
    }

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

    // Fetch transaction number and online status for logging
    $saleMetaStmt = $conn->prepare("SELECT Transaction_Number, is_Online FROM sales WHERE Sale_ID = ?");
    $saleMetaStmt->execute([$sale_id]);
    $saleMeta = $saleMetaStmt->fetch(PDO::FETCH_ASSOC);
    $transNum = $saleMeta['Transaction_Number'] ?? ('#' . $sale_id);
    $isOnline = ($saleMeta['is_Online'] ?? '') === 'Yes';

    // UPDATE activity status, Processed_By, and timestamp
    $conn->prepare("
        UPDATE activity SET Status = ?, Processed_By = ?, Transaction_Date = NOW()
        WHERE Activity_Number = ?
    ")->execute([$new_status, $handledBy, $transNum]);

    // Log action to system_audit_logs for Recent Activity feed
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

    // ── Attribution stamps based on status ──────────────────────────────────

    // 1. Payment Verified / Preparing Order / Preparing to Ship → stamp who handled & processed
    if (in_array(strtolower($new_status), ['payment verified', 'preparing order', 'preparing to ship'])) {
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
                break;
            case 'PREPARING ORDER':
                $msg = "Your order #$orderNum is now being prepared.";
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
    echo json_encode(['success' => true]);

} catch (Exception $e) {
    $conn->rollBack();
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}