<?php
require 'config.php';
$db = new Database();
$conn = $db->getConnection();

try {
    // Check if columns already exist
    $cols = $conn->query("SHOW COLUMNS FROM purchase_orders")->fetchAll(PDO::FETCH_COLUMN);
    $changes = [];

    if (!in_array('Approved_By', $cols)) {
        $conn->exec("ALTER TABLE purchase_orders ADD COLUMN Approved_By INT NULL DEFAULT NULL");
        $changes[] = "Added Approved_By";
    } else {
        $changes[] = "Approved_By already exists";
    }

    if (!in_array('Received_By', $cols)) {
        $conn->exec("ALTER TABLE purchase_orders ADD COLUMN Received_By INT NULL DEFAULT NULL");
        $changes[] = "Added Received_By";
    } else {
        $changes[] = "Received_By already exists";
    }

    echo "Migration complete: " . implode(', ', $changes) . "\n";
} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
