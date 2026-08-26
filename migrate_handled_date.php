<?php
require 'config.php';

try {
    // 1. Add Handled_Date column to sales if it doesn't exist
    $checkSales = $conn->query("SHOW COLUMNS FROM sales LIKE 'Handled_Date'");
    if ($checkSales->rowCount() === 0) {
        $conn->exec("ALTER TABLE sales ADD COLUMN Handled_Date TIMESTAMP NULL DEFAULT NULL AFTER Handled_By");
        echo "✓ Added Handled_Date column to sales table\n";
    } else {
        echo "✓ Handled_Date column already exists in sales\n";
    }
    
    // 2. Add Handled_Date column to customer_orders if it doesn't exist
    $checkOrders = $conn->query("SHOW COLUMNS FROM customer_orders LIKE 'Handled_Date'");
    if ($checkOrders->rowCount() === 0) {
        $conn->exec("ALTER TABLE customer_orders ADD COLUMN Handled_Date TIMESTAMP NULL DEFAULT NULL AFTER Handled_By");
        echo "✓ Added Handled_Date column to customer_orders table\n";
    } else {
        echo "✓ Handled_Date column already exists in customer_orders\n";
    }
    
    // 3. Backfill Handled_Date for existing sales where Handled_By is set
    // For sales where Handled_By is set but Handled_Date is NULL, use Sale_Date
    $backfillStmt = $conn->prepare("
        UPDATE sales 
        SET Handled_Date = Sale_Date 
        WHERE Handled_By IS NOT NULL AND Handled_Date IS NULL
    ");
    $backfillStmt->execute();
    $affectedRows = $backfillStmt->rowCount();
    if ($affectedRows > 0) {
        echo "✓ Backfilled Handled_Date for $affectedRows existing sales\n";
    } else {
        echo "✓ No sales needed backfilling for Handled_Date\n";
    }
    
    // 4. Backfill Handled_Date for existing customer_orders
    $backfillOrders = $conn->prepare("
        UPDATE customer_orders 
        SET Handled_Date = Created_At 
        WHERE Handled_By IS NOT NULL AND Handled_Date IS NULL
    ");
    $backfillOrders->execute();
    $affectedRows2 = $backfillOrders->rowCount();
    if ($affectedRows2 > 0) {
        echo "✓ Backfilled Handled_Date for $affectedRows2 existing orders\n";
    } else {
        echo "✓ No orders needed backfilling for Handled_Date\n";
    }
    
    echo "\n✅ Migration complete!\n";
    
} catch (Exception $e) {
    echo "❌ Error: " . $e->getMessage() . "\n";
    die(1);
}
?>
