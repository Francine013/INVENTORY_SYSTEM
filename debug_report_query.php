<?php
require 'config.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (empty($_SESSION['User_id']) || empty($_SESSION['Role']) || $_SESSION['Role'] !== 'ADMIN') {
    http_response_code(403);
    header('Content-Type: text/plain');
    echo "Access denied.";
    exit;
}
header('Cache-Control: no-store');

$db = new Database();
$conn = $db->getConnection();

try {
    $stmt = $conn->query("SHOW COLUMNS FROM sales LIKE 'Handled_Date'");
    echo "sales Handled_Date: " . ($stmt->rowCount() > 0 ? 'exists' : 'missing') . PHP_EOL;

    $stmt = $conn->query("SHOW COLUMNS FROM customer_orders LIKE 'Handled_Date'");
    echo "customer_orders Handled_Date: " . ($stmt->rowCount() > 0 ? 'exists' : 'missing') . PHP_EOL;

    $row = $conn->query("SELECT COUNT(*) FROM sales")->fetchColumn();
    echo "sales total: " . $row . PHP_EOL;

    $row = $conn->query("SELECT COUNT(*) FROM sales WHERE Handled_By IS NOT NULL")->fetchColumn();
    echo "sales handled_by not null: " . $row . PHP_EOL;

    $row = $conn->query("SELECT COUNT(*) FROM sales WHERE Handled_By IS NOT NULL AND DATE(Handled_Date) = CURDATE()")->fetchColumn();
    echo "sales handled today: " . $row . PHP_EOL;

    $row = $conn->query("SELECT COUNT(*) FROM sales WHERE Handled_By IS NULL AND DATE(Sale_Date) = CURDATE() ")->fetchColumn();
    echo "sales created today unhandled: " . $row . PHP_EOL;

    $sample = $conn->query("SELECT Sale_ID, Transaction_Number, User_ID, Handled_By, Sale_Date, Handled_Date FROM sales ORDER BY Sale_ID DESC LIMIT 10");
    echo "sample rows:\n";
    foreach ($sample as $r) {
        echo json_encode($r, JSON_UNESCAPED_SLASHES) . PHP_EOL;
    }
} catch (Exception $e) {
    echo 'ERROR: ' . $e->getMessage() . PHP_EOL;
}
