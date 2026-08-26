<?php
require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

try {
    // 1. Modify Status column ENUM
    $conn->exec("ALTER TABLE rtv_records MODIFY COLUMN Status ENUM('PENDING', 'RETURNED', 'COMPLETED') DEFAULT 'PENDING'");
    echo "SUCCESS: Updated rtv_records Status enum to include 'COMPLETED'.\n";
} catch (Exception $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
}
?>
