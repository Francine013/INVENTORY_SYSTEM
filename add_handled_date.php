<?php
require 'config.php';

try {
    echo "=== Adding Handled_Date column to sales table ===\n";
    
    // Check if column exists
    $check = $conn->query("SHOW COLUMNS FROM sales LIKE 'Handled_Date'");
    if ($check->rowCount() === 0) {
        $conn->exec("ALTER TABLE sales ADD COLUMN Handled_Date TIMESTAMP NULL DEFAULT NULL AFTER Handled_By");
        echo "✓ Added Handled_Date column\n";
    } else {
        echo "✓ Handled_Date column already exists\n";
    }
    
    echo "\n=== Backfilling Handled_Date ===\n";
    
    // For orders where Handled_By is set, set Handled_Date to Sale_Date (fallback)
    $backfill = $conn->prepare("
        UPDATE sales 
        SET Handled_Date = Sale_Date 
        WHERE Handled_By IS NOT NULL AND Handled_Date IS NULL
    ");
    $backfill->execute();
    $affected = $backfill->rowCount();
    echo "✓ Backfilled $affected orders with Handled_Date = Sale_Date\n";
    
    echo "\n✅ Schema update complete!\n";
    
} catch (Exception $e) {
    echo "❌ Error: " . $e->getMessage() . "\n";
    die(1);
}
?>
