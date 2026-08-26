<?php
/**
 * Migration: Create variant_images table for multi-image support per variant.
 * This file is idempotent — safe to include multiple times.
 */
try {
    // Create the variant_images table
    $conn->exec("CREATE TABLE IF NOT EXISTS variant_images (
        Image_ID INT AUTO_INCREMENT PRIMARY KEY,
        Variant_ID INT NOT NULL,
        Image_Path VARCHAR(500) NOT NULL,
        Sort_Order INT DEFAULT 0,
        Created_At TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (Variant_ID) REFERENCES product_variants(Variant_ID) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    // Optional: We can drop the product_images table if it exists as it is obsolete
    $conn->exec("DROP TABLE IF EXISTS product_images");
} catch (PDOException $e) {
    // Silently fail — table may already exist or FK issues
}
?>