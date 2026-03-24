<?php
require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

try {
    echo "Starting Sync...\n";
    
    // 1. Create rtv_records if missing
    $conn->exec("CREATE TABLE IF NOT EXISTS `rtv_records` (
        `rtv_id` int(11) NOT NULL AUTO_INCREMENT,
        `Variant_ID` int(11) NOT NULL,
        `Supplier_ID` int(11) NOT NULL,
        `Quantity` int(11) NOT NULL,
        `Reason` text,
        `Processor` varchar(255),
        `Created_At` timestamp NOT NULL DEFAULT current_timestamp(),
        PRIMARY KEY (`rtv_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    echo "rtv_records table sync ok\n";

    // 2. Create settings if missing
    $conn->exec("CREATE TABLE IF NOT EXISTS `settings` (
        `id` int(11) NOT NULL AUTO_INCREMENT,
        `store_name` varchar(255) NOT NULL,
        `store_address` text,
        `store_contact` varchar(50),
        `store_email` varchar(100),
        `currency_symbol` varchar(10) DEFAULT '₱',
        `tax_rate` decimal(5,2) DEFAULT 12.00,
        PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
    
    $stmt = $conn->query("SELECT COUNT(*) FROM settings");
    if ($stmt->fetchColumn() == 0) {
        $conn->exec("INSERT INTO settings (store_name, store_address, store_contact, store_email)
                     VALUES ('Kicks on the South', 'Sample Street', '09123456789', 'store@example.com')");
    }
    echo "settings table sync ok\n";

    // 3. Add Image column to products if missing
    try {
        $conn->exec("ALTER TABLE products ADD COLUMN Image VARCHAR(255) DEFAULT NULL;");
        echo "products.Image column added\n";
    } catch (Exception $e) {}

    echo "Sync Complete!";
} catch (Exception $e) {
    echo "ERROR: " . $e->getMessage();
}
?>
