<?php
$conn = new PDO('mysql:host=localhost;dbname=inventory_db','root','');
$conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$conn->exec("SET time_zone = '+08:00'");

$log = [];

// Add Qty_Limit to promotion_products
$check = $conn->query("SHOW COLUMNS FROM promotion_products LIKE 'Qty_Limit'")->rowCount();
if ($check === 0) {
    $conn->exec("ALTER TABLE promotion_products ADD COLUMN Qty_Limit INT DEFAULT NULL AFTER Original_Price");
    $log[] = "✅ Added Qty_Limit column to promotion_products";
} else {
    $log[] = "ℹ️ Qty_Limit already exists";
}

// Add Qty_Used to promotion_products
$check2 = $conn->query("SHOW COLUMNS FROM promotion_products LIKE 'Qty_Used'")->rowCount();
if ($check2 === 0) {
    $conn->exec("ALTER TABLE promotion_products ADD COLUMN Qty_Used INT NOT NULL DEFAULT 0 AFTER Qty_Limit");
    $log[] = "✅ Added Qty_Used column to promotion_products";
} else {
    $log[] = "ℹ️ Qty_Used already exists";
}

echo "<pre>" . implode("\n", $log) . "</pre>";
