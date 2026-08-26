<?php
require_once __DIR__ . "/notif_migration.php";

// Helper to upsert a summary notification only if needed
function upsertSummaryNotification($conn, $type, $msg, $targetRole)
{
    // Check if a summary for this type exists for today
    $stmt = $conn->prepare("SELECT Notification_ID, Message FROM notifications WHERE Type = ? AND CAST(Created_At AS DATE) = CURDATE() LIMIT 1");
    $stmt->execute([$type]);
    $existing = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($existing) {
        // If it exists but message is different, update it (optionally renew timestamp)
        if ($existing['Message'] !== $msg) {
            $update = $conn->prepare("UPDATE notifications SET Message = ?, Is_Read = 0, Created_At = NOW() WHERE Notification_ID = ?");
            $update->execute([$msg, $existing['Notification_ID']]);
        }
    } else {
        // If it doesn't exist, insert new
        $insert = $conn->prepare("INSERT INTO notifications (Type, Message, Target_Role) VALUES (?, ?, ?)");
        $insert->execute([$type, $msg, $targetRole]);
    }
}

// Function to check low stock and create notifications
function checkLowStockAlerts($conn)
{
    ensureNotificationTable($conn);
    try {
        $outOfStock = $conn->query("SELECT COUNT(*) FROM inventory WHERE Quantity_In_Stock = 0")->fetchColumn();
        $lowStock = $conn->query("SELECT COUNT(*) FROM inventory WHERE Quantity_In_Stock > 0 AND Quantity_In_Stock <= 2")->fetchColumn();

        if ($outOfStock > 0 || $lowStock > 0) {
            $messages = [];
            if ($outOfStock > 0)
                $messages[] = "$outOfStock product(s) are OUT OF STOCK";
            if ($lowStock > 0)
                $messages[] = "$lowStock product(s) are running low on stock";
            $msg = implode(" and ", $messages) . ". Click to view details.";

            upsertSummaryNotification($conn, 'LOW_STOCK', $msg, 'ADMIN');
        }
    } catch (Exception $e) {
    }
}

// Function to check pending purchase orders
function checkPendingPurchaseOrders($conn)
{
    ensureNotificationTable($conn);
    try {
        $stmt = $conn->query("SELECT COUNT(*) FROM purchase_orders WHERE Status = 'PENDING'");
        $count = $stmt->fetchColumn();

        if ($count > 0) {
            $msg = "$count purchase order(s) awaiting approval.";
            upsertSummaryNotification($conn, 'PENDING_PO', $msg, 'ADMIN');
        }
    } catch (Exception $e) {
    }
}

// Function to check COD orders pending delivery
function checkPendingCODDeliveries($conn)
{
    ensureNotificationTable($conn);
    try {
        $stmt = $conn->query("SELECT COUNT(*) FROM sales WHERE Payment_Method = 'COD' AND Status = 'PENDING'");
        $count = $stmt->fetchColumn();

        if ($count > 0) {
            $msg = "$count COD order(s) pending delivery.";
            upsertSummaryNotification($conn, 'PENDING_COD', $msg, 'CASHIER');
        }
    } catch (Exception $e) {
    }
}

// Function to record a login notification for the user
function recordLoginNotification($conn, $user_id, $role)
{
    ensureNotificationTable($conn);
    try {
        $msg = "You have logged in successfully as " . htmlspecialchars($role) . " on " . date('M d, Y h:i A') . ".";


        $notifStmt = $conn->prepare("INSERT INTO notifications (User_ID, Target_Role, Type, Message) VALUES (?, ?, 'LOGIN', ?)");
        $notifStmt->execute([$user_id, $role, $msg]);
    } catch (Exception $e) {
    }
}
?>