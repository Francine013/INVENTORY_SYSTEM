<?php
require_once 'config.php';
no_cache_json_headers();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Invalid request method']);
    exit;
}

$conn = require_json_auth(['ADMIN', 'CASHIER']);

if (!verify_app_csrf()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid or missing security token.']);
    exit;
}

$sale_id = (int)($_POST['sale_id'] ?? 0);
$rider_name = trim($_POST['rider_name'] ?? '');
$rider_contact = trim($_POST['rider_contact'] ?? '');
$rider_vehicle = trim($_POST['rider_vehicle'] ?? '');
$est_delivery = trim($_POST['est_delivery_time'] ?? '');
$notes = trim($_POST['delivery_notes'] ?? '');

if (!$sale_id || !$rider_name || !$rider_contact) {
    echo json_encode(['success' => false, 'error' => 'Missing required fields']);
    exit;
}

// Length caps keep audit-log descriptions and DB columns within sane limits.
$rider_name = mb_substr($rider_name, 0, 100);
$rider_contact = mb_substr($rider_contact, 0, 50);
$rider_vehicle = mb_substr($rider_vehicle, 0, 100);
$notes = mb_substr($notes, 0, 500);

try {
    $conn->beginTransaction();

    $stmt = $conn->prepare("
        UPDATE sales 
        SET Rider_Name       = ?,
            Rider_Contact    = ?,
            Rider_Vehicle    = ?,
            Est_Delivery_Time = ?,
            Delivery_Notes   = ?,
            Status           = 'Rider Assigned'
        WHERE Sale_ID = ?
    ");

    $stmt->execute([
        $rider_name,
        $rider_contact,
        $rider_vehicle,
        $est_delivery ?: null,
        $notes,
        $sale_id
    ]);

    $handledBy = (int) $_SESSION['User_id'];

    // Update customer_orders
    $stmtCust = $conn->prepare("
        UPDATE customer_orders 
        SET Status = 'Rider Assigned', Handled_By = ?, Handled_Date = NOW()
        WHERE Transaction_Number = (SELECT Transaction_Number FROM sales WHERE Sale_ID = ?)
    ");
    $stmtCust->execute([$handledBy, $sale_id]);

    // Fetch transaction number
    $transStmt = $conn->prepare("SELECT Transaction_Number FROM sales WHERE Sale_ID = ?");
    $transStmt->execute([$sale_id]);
    $transNum = $transStmt->fetchColumn() ?: ('#' . $sale_id);

    // Update activity
    $stmtAct = $conn->prepare("
        UPDATE activity 
        SET Status = 'Rider Assigned', Processed_By = ?, Transaction_Date = NOW()
        WHERE Activity_Number = ?
    ");
    $stmtAct->execute([$handledBy, $transNum]);

    // Log to system_audit_logs for Recent Activity
    $auditDesc = "Assigned rider {$rider_name} to order #{$transNum}";
    $conn->prepare("
        INSERT INTO system_audit_logs (User_ID, Action, Entity_ID, Description, Log_Date)
        VALUES (?, 'RIDER_ASSIGNED', ?, ?, NOW())
    ")->execute([$handledBy, $sale_id, $auditDesc]);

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
        $msg = "A delivery rider has been assigned to your order #$orderNum.";
        $link = "order_summary.php?trans=" . urlencode($orderNum);

        $notifStore = $conn->prepare("INSERT INTO notifications (User_ID, Target_Role, Type, Message, Link) VALUES (?, 'CUSTOMER', 'ORDER_UPDATE', ?, ?)");
        $notifStore->execute([$cId, $msg, $link]);
    }

    $conn->commit();
    echo json_encode(['success' => true]);

} catch (Exception $e) {
    if (isset($conn) && $conn->inTransaction()) {
        $conn->rollBack();
    }
    error_log('pos_rider_assignment error: ' . $e->getMessage());
    echo json_encode(['success' => false, 'error' => 'Could not assign the rider. Please try again.']);
}