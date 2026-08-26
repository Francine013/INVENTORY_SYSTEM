<?php
require_once 'config.php';
$db = new Database();
$conn = $db->getConnection();

$output = "Running migrations...\n";

// 1. Modify Status columns to VARCHAR(50)
try {
    $conn->exec("ALTER TABLE sales MODIFY COLUMN Status VARCHAR(50) DEFAULT NULL");
    $output .= "Modified sales.Status to VARCHAR(50)\n";
} catch (Exception $e) {
    $output .= "Error modifying sales.Status: " . $e->getMessage() . "\n";
}

try {
    $conn->exec("ALTER TABLE activity MODIFY COLUMN Status VARCHAR(50) DEFAULT NULL");
    $output .= "Modified activity.Status to VARCHAR(50)\n";
} catch (Exception $e) {
    $output .= "Error modifying activity.Status: " . $e->getMessage() . "\n";
}

// 2. Add Order_Source to sales
try {
    $conn->exec("ALTER TABLE sales ADD COLUMN Order_Source VARCHAR(100) DEFAULT NULL");
    $output .= "Added sales.Order_Source column\n";
} catch (Exception $e) {
    $output .= "Note: sales.Order_Source column might already exist or error: " . $e->getMessage() . "\n";
}

// 3. Add Order_Source to customer_orders
try {
    $conn->exec("ALTER TABLE customer_orders ADD COLUMN Order_Source VARCHAR(100) DEFAULT NULL");
    $output .= "Added customer_orders.Order_Source column\n";
} catch (Exception $e) {
    $output .= "Note: customer_orders.Order_Source column might already exist or error: " . $e->getMessage() . "\n";
}

$output .= "Migrations completed.\n";
file_put_contents('migration_log_output.txt', $output);
echo "Logged migration to migration_log_output.txt\n";
?>