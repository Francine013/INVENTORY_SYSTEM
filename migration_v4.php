<?php
require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

try {
    // 1. Create settings table
    $conn->exec("
        CREATE TABLE IF NOT EXISTS `settings` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `store_name` varchar(255) NOT NULL,
            `store_address` text,
            `store_contact` varchar(50),
            `store_email` varchar(100),
            `currency_symbol` varchar(10) DEFAULT '₱',
            `tax_rate` decimal(5,2) DEFAULT 12.00,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    // 2. Insert default settings if empty
    $stmt = $conn->query("SELECT COUNT(*) FROM settings");
    if ($stmt->fetchColumn() == 0) {
        $conn->exec("
            INSERT INTO settings (store_name, store_address, store_contact, store_email)
            VALUES ('Inventory System', 'Sample Street, City', '09123456789', 'store@example.com')
        ");
    }

    echo "Migration v4 successful!";
} catch (PDOException $e) {
    echo "Migration v4 failed: " . $e->getMessage();
}
?>
