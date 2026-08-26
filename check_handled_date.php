<?php
require 'config.php';

try {
    // Check if Handled_Date column exists
    $check = $conn->query("SHOW COLUMNS FROM sales LIKE 'Handled_Date'");
    if ($check->rowCount() === 0) {
        $conn->exec("ALTER TABLE sales ADD COLUMN Handled_Date TIMESTAMP NULL DEFAULT NULL AFTER Handled_By");
        echo "✓ Added Handled_Date column to sales table\n";
    } else {
        echo "✓ Handled_Date column already exists\n";
    }
    
    // Also check customer_orders
    $check2 = $conn->query("SHOW COLUMNS FROM customer_orders LIKE 'Handled_Date'");
    if ($check2->rowCount() === 0) {
        $conn->exec("ALTER TABLE customer_orders ADD COLUMN Handled_Date TIMESTAMP NULL DEFAULT NULL AFTER Handled_By");
        echo "✓ Added Handled_Date column to customer_orders table\n";
    } else {
        echo "✓ Handled_Date column already exists in customer_orders\n";
    }
} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
?>
