<?php
require 'config.php';

$check = $conn->query("SHOW COLUMNS FROM sales LIKE 'Handled_Date'");
if ($check->rowCount() > 0) {
    echo "✓ Handled_Date column exists\n";
} else {
    echo "✗ Handled_Date column does NOT exist, adding now...\n";
    try {
        $conn->exec("ALTER TABLE sales ADD COLUMN Handled_Date TIMESTAMP NULL DEFAULT NULL AFTER Handled_By");
        echo "✓ Successfully added Handled_Date column\n";
    } catch (Exception $e) {
        echo "Error adding column: " . $e->getMessage() . "\n";
    }
}
?>
