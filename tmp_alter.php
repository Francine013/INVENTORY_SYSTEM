<?php
require 'config.php';
$db = new Database();
$conn = $db->getConnection();
try {
    $conn->exec("ALTER TABLE sales MODIFY COLUMN Status ENUM('COMPLETED','PENDING','CANCELLED','REFUNDED','VOIDED','CONFIRMED','PREPARING','READY_FOR_PICKUP','OUT_FOR_DELIVERY','DELIVERED') DEFAULT 'COMPLETED'");
    $conn->exec("ALTER TABLE transaction MODIFY COLUMN Status ENUM('PENDING','COMPLETED','CANCELLED','CONFIRMED','PREPARING','READY_FOR_PICKUP','OUT_FOR_DELIVERY','DELIVERED') DEFAULT 'PENDING'");
    echo "ALTER SUCCESS";
} catch (Exception $e) {
    echo "ERROR: " . $e->getMessage();
}
?>