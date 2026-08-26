<?php
/**
 * Migration: Create product_images table for multi-image support.
 * This file is idempotent — safe to include multiple times.
 */
try {
    // Create the product_images table
    $conn->exec("CREATE TABLE IF NOT EXISTS product_images (
        Image_ID INT AUTO_INCREMENT PRIMARY KEY,
        Product_ID INT NOT NULL,
        Image_Path VARCHAR(500) NOT NULL,
        Sort_Order INT DEFAULT 0,
        Created_At TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (Product_ID) REFERENCES products(Product_ID) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    // Migrate existing Image_Path data from products table (one-time)
    $check = $conn->query("SELECT COUNT(*) FROM product_images")->fetchColumn();
    if ($check == 0) {
        $conn->exec("INSERT INTO product_images (Product_ID, Image_Path, Sort_Order)
            SELECT Product_ID, Image_Path, 0 FROM products WHERE Image_Path IS NOT NULL AND Image_Path != ''");
    }
} catch (PDOException $e) {
    // Silently fail — table may already exist or FK issues
}
?>