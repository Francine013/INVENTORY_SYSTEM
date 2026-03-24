<?php
require_once 'config.php';

try {
    $db = new Database();
    $conn = $db->getConnection();
    
    // Check if Discount_Amount exists (the old one) or if we need to rename it
    // Actually simpler to just try adding everything and ignore errors if they exist
    
    $queries = [
        "ALTER TABLE sales ADD COLUMN IF NOT EXISTS Discount DECIMAL(10,2) DEFAULT 0",
        "ALTER TABLE sales ADD COLUMN IF NOT EXISTS Discount_Type ENUM('PERCENT', 'FIXED') DEFAULT 'FIXED'",
        "ALTER TABLE sales ADD COLUMN IF NOT EXISTS Discount_Amount DECIMAL(10,2) DEFAULT 0",
        "ALTER TABLE sales ADD COLUMN IF NOT EXISTS Net_Amount DECIMAL(10,2) DEFAULT 0"
    ];
    
    foreach ($queries as $sql) {
        try {
            $conn->exec($sql);
            echo "Executed: $sql\n";
        } catch (Exception $e) {
            echo "Skipping/Error: " . $e->getMessage() . "\n";
        }
    }
    
    echo "Migration completed.\n";
} catch (PDOException $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
?>
