<?php
require_once 'config.php';

try {
    $db = new Database();
    $conn = $db->getConnection();
    
    $queries = [
        "CREATE TABLE IF NOT EXISTS promotions (
            Promo_ID INT AUTO_INCREMENT PRIMARY KEY,
            Promo_Name VARCHAR(100) NOT NULL,
            Discount_Type ENUM('PERCENTAGE', 'FIXED', 'B1T1') NOT NULL,
            Discount_Value DECIMAL(10,2) DEFAULT 0,
            Start_Date DATE NOT NULL,
            End_Date DATE NOT NULL,
            Is_Active TINYINT(1) DEFAULT 1,
            Created_At TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        
        "CREATE TABLE IF NOT EXISTS promotion_products (
            Promo_ID INT NOT NULL,
            Product_ID INT NOT NULL,
            PRIMARY KEY (Promo_ID, Product_ID),
            FOREIGN KEY (Promo_ID) REFERENCES promotions(Promo_ID) ON DELETE CASCADE,
            FOREIGN KEY (Product_ID) REFERENCES products(Product_ID) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
    ];
    
    foreach ($queries as $sql) {
        $conn->exec($sql);
        echo "Executed: " . substr($sql, 0, 50) . "...\n";
    }
    
    echo "\nDatabase migration for Promo System completed successfully.\n";
} catch (PDOException $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
?>
