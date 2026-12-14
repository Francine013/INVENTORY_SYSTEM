<?php
session_start();
require_once __DIR__ . '/config.php';
store_no_cache_headers();

header('Content-Type: application/json');

if (!store_is_logged_in()) {
    echo json_encode(['success' => false, 'error' => 'Not logged in.']);
    exit;
}

store_require_csrf_json();

$cust_id = $_SESSION['customer_id'];
$order_id = intval($_POST['order_id'] ?? 0);

if (!$order_id) {
    echo json_encode(['success' => false, 'error' => 'Invalid order.']);
    exit;
}

// Verify order belongs to this customer and is in the correct state
$stmt = $conn->prepare("SELECT * FROM customer_orders WHERE Order_ID = ? AND Customer_ID = ?");
$stmt->execute([$order_id, $cust_id]);
$order = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$order) {
    echo json_encode(['success' => false, 'error' => 'Order not found or unauthorized.']);
    exit;
}

if (!in_array($order['Status'], ['Re-upload Proof of Payment', 'Payment Verification'])) {
    echo json_encode(['success' => false, 'error' => 'This order does not require a proof of payment upload right now.']);
    exit;
}

if (empty($_FILES['proof_image']) || $_FILES['proof_image']['error'] !== UPLOAD_ERR_OK) {
    echo json_encode(['success' => false, 'error' => 'Please choose a valid image file.']);
    exit;
}

$tmpPath = $_FILES['proof_image']['tmp_name'];

// Validate by inspecting actual file content, never the client-sent MIME type.
if (!is_file($tmpPath) || !@getimagesize($tmpPath)) {
    echo json_encode(['success' => false, 'error' => 'The uploaded file is not a valid image.']);
    exit;
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$detected = $finfo->file($tmpPath);
$extMap = [
    'image/jpeg' => 'jpg',
    'image/jpg'  => 'jpg',
    'image/png'  => 'png',
    'image/webp' => 'webp'
];
if (!isset($extMap[$detected])) {
    echo json_encode(['success' => false, 'error' => 'Only JPG and PNG images are allowed.']);
    exit;
}

if ($_FILES['proof_image']['size'] > 5 * 1024 * 1024) {
    echo json_encode(['success' => false, 'error' => 'File is too large. Maximum size is 5MB.']);
    exit;
}

// Build upload path — save to the ROOT-level uploads/payments folder
// (INVENTORY_SYSTEM/uploads/payments/), same location the POS/checkout side uses,
// since this file lives inside /store/, we go one level up with '..'
$uploadDir = __DIR__ . '/../uploads/payments/';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0755, true);
}

$uniqueName = bin2hex(random_bytes(16)) . '.' . $extMap[$detected];
$destPath = $uploadDir . $uniqueName;
$relativePath = 'uploads/payments/' . $uniqueName;

if (!move_uploaded_file($_FILES['proof_image']['tmp_name'], $destPath)) {
    echo json_encode(['success' => false, 'error' => 'Failed to save the uploaded file.']);
    exit;
}

try {
    $conn->beginTransaction();

    // Update customer_orders status and Proof_Of_Payment
    $conn->prepare("UPDATE customer_orders SET Status = 'Payment Verification', Proof_Of_Payment = ? WHERE Order_ID = ?")
        ->execute([$relativePath, $order_id]);

    // Update matching sales row (Reference_Number holds the proof-of-payment path)
    $conn->prepare("UPDATE sales SET Reference_Number = ?, Status = 'Payment Verification' WHERE Transaction_Number = ?")
        ->execute([$relativePath, $order['Transaction_Number']]);

    // Update matching activity log status if exists
    $conn->prepare("UPDATE activity SET Status = 'Payment Verification' WHERE Activity_Number = ?")
        ->execute([$order['Transaction_Number']]);

    // Notify admins and cashiers that a new proof of payment was submitted
    $msg = "Customer re-uploaded proof of payment for order #" . $order['Transaction_Number'] . ".";
    $saleId = 0;
    $sStmt = $conn->prepare("SELECT Sale_ID FROM sales WHERE Transaction_Number = ?");
    $sStmt->execute([$order['Transaction_Number']]);
    $saleId = (int) $sStmt->fetchColumn();
    $link = $saleId > 0 ? "sale_id=$saleId" : "";

    $staffNotif = $conn->prepare("
        INSERT INTO notifications (User_ID, Target_Role, Type, Message, Link)
        VALUES (NULL, ?, 'ORDER_UPDATE', ?, ?)
    ");
    foreach (['ADMIN', 'CASHIER'] as $role) {
        $staffNotif->execute([$role, $msg, $link]);
    }

    $conn->commit();
    echo json_encode(['success' => true]);

} catch (Exception $e) {
    $conn->rollBack();
    echo json_encode(['success' => false, 'error' => 'Database error. Please try again.']);
}