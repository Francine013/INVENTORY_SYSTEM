<?php
require 'config.php';

try {
    echo "Checking database schema...\n\n";
    
    // Check sales table
    echo "=== Sales Table Columns ===\n";
    $salesCols = $conn->query("SHOW COLUMNS FROM sales")->fetchAll(PDO::FETCH_ASSOC);
    $hasHandledDate = false;
    foreach ($salesCols as $col) {
        echo "  " . str_pad($col['Field'], 20) . " " . $col['Type'] . "\n";
        if ($col['Field'] === 'Handled_Date') {
            $hasHandledDate = true;
        }
    }
    
    if (!$hasHandledDate) {
        echo "\n⚠️  Adding Handled_Date column...\n";
        $conn->exec("ALTER TABLE sales ADD COLUMN Handled_Date TIMESTAMP NULL DEFAULT NULL AFTER Handled_By");
        echo "✓ Added successfully\n";
    }
    
    echo "\n=== Customer Orders Table ===\n";
    $orderCols = $conn->query("SHOW COLUMNS FROM customer_orders")->fetchAll(PDO::FETCH_ASSOC);
    $hasHandledDate2 = false;
    foreach ($orderCols as $col) {
        echo "  " . str_pad($col['Field'], 20) . " " . $col['Type'] . "\n";
        if ($col['Field'] === 'Handled_Date') {
            $hasHandledDate2 = true;
        }
    }
    
    if (!$hasHandledDate2) {
        echo "\n⚠️  Adding Handled_Date column...\n";
        $conn->exec("ALTER TABLE customer_orders ADD COLUMN Handled_Date TIMESTAMP NULL DEFAULT NULL AFTER Handled_By");
        echo "✓ Added successfully\n";
    }
    
    echo "\n✅ Schema check complete\n";
    
} catch (Exception $e) {
    echo "Error: " . $e->getMessage();
}
?>
