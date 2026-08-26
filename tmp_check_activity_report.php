<?php
require 'config.php';
$db = new Database();
$conn = $db->getConnection();
if (!$conn) { exit(1); }

$queries = [
  "SELECT COUNT(*) FROM `activity` WHERE Activity_Type = 'ADJUSTMENT' AND Notes LIKE '%[DAMAGED PRODUCT]%'",
  "SELECT COUNT(*) FROM `activity` WHERE Activity_Type IN ('ADJUSTMENT','PURCHASE ORDER','SALE')",
  "SELECT COUNT(*) FROM `cart_action_logs`"
];

foreach ($queries as $sql) {
    $stmt = $conn->query($sql);
    echo $sql . " => " . $stmt->fetchColumn() . PHP_EOL;
}
?>
