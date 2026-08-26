<?php
session_start();
require_once "config.php";

header('Content-Type: application/json');

if (empty($_SESSION['User_id'])) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

$trans = trim($_GET['trans'] ?? '');
if (empty($trans)) {
    echo json_encode(['success' => false, 'error' => 'Missing transaction number']);
    exit;
}

$db = new Database();
$conn = $db->getConnection();

$stmt = $conn->prepare("SELECT Sale_ID, Status FROM sales WHERE Transaction_Number = ? LIMIT 1");
$stmt->execute([$trans]);
$row = $stmt->fetch(PDO::FETCH_ASSOC);

if ($row) {
    echo json_encode(['success' => true, 'sale_id' => (int) $row['Sale_ID'], 'status' => $row['Status']]);
} else {
    echo json_encode(['success' => false, 'error' => 'Not found']);
}
