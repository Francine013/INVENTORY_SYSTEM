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

$sale_id = $_POST['sale_id'] ?? null;
$rider_name = $_POST['rider_name'] ?? null;
$rider_contact = $_POST['rider_contact'] ?? null;
$rider_vehicle = $_POST['rider_vehicle'] ?? null;
$est_delivery = $_POST['est_delivery_time'] ?? null;
$notes = $_POST['delivery_notes'] ?? null;

if (!$sale_id || !$rider_name || !$rider_contact) {
    echo json_encode(['success' => false, 'error' => 'Missing required fields']);
    exit;
}

try {
    $db = new Database();
    $conn = $db->getConnection();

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
    echo json_encode(['success' => false, 'error' => 'Database error: ' . $e->getMessage()]);
}