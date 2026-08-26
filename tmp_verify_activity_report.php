<?php
require 'config.php';
$db = new Database();
$conn = $db->getConnection();
if (!$conn) { exit(1); }

$sql = "SELECT COUNT(*) FROM `activity` WHERE Activity_Type IN ('ADJUSTMENT','PURCHASE ORDER','SALE')";
$stmt = $conn->query($sql);
echo "activity rows: " . $stmt->fetchColumn() . PHP_EOL;

$sql2 = "SELECT COUNT(*) FROM `cart_action_logs`";
$stmt2 = $conn->query($sql2);
echo "cart logs rows: " . $stmt2->fetchColumn() . PHP_EOL;

$sql3 = "SELECT Activity_ID, Activity_Type, Activity_Number, Transaction_Date FROM `activity` WHERE Activity_Type IN ('ADJUSTMENT','PURCHASE ORDER','SALE') ORDER BY Transaction_Date DESC LIMIT 5";
$stmt3 = $conn->query($sql3);
while ($row = $stmt3->fetch(PDO::FETCH_ASSOC)) {
    echo json_encode($row) . PHP_EOL;
}
?>
