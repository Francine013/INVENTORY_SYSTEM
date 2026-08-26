<?php
/**
 * migrate_addresses.php
 * Script to create `customer_addresses` table and migrate existing data from `customer`.
 */
require_once __DIR__ . '/config.php';

try {
    $db = new Database();
    $conn = $db->getConnection();
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // 1. Create the new table
    $createTableQuery = "
        CREATE TABLE IF NOT EXISTS customer_addresses (
            Address_ID int(11) NOT NULL AUTO_INCREMENT,
            Customer_ID int(11) NOT NULL,
            Label enum('Home','Work','Other') NOT NULL DEFAULT 'Home',
            Contact_Number varchar(20) DEFAULT NULL,
            Address_Street varchar(255) DEFAULT NULL,
            Address_Barangay varchar(255) DEFAULT NULL,
            Address_City varchar(255) DEFAULT NULL,
            Address_Province varchar(255) DEFAULT NULL,
            Address_Postal varchar(50) DEFAULT NULL,
            Full_Address text DEFAULT NULL,
            Is_Default tinyint(1) NOT NULL DEFAULT 0,
            Created_At timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (Address_ID),
            KEY Customer_ID (Customer_ID),
            CONSTRAINT fk_customer_addresses_customer FOREIGN KEY (Customer_ID) REFERENCES customer (Customer_ID) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ";
    $conn->exec($createTableQuery);
    echo "✔ Created customer_addresses table.\n";

    // 2. Fetch existing customers to migrate their data
    $stmt = $conn->query("SELECT Customer_ID, Contact_Number, Address_Street, Address_Barangay, Address_City, Address_Province, Address_Postal, Address FROM customer");
    $customers = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $insertStmt = $conn->prepare("
        INSERT INTO customer_addresses 
        (Customer_ID, Label, Contact_Number, Address_Street, Address_Barangay, Address_City, Address_Province, Address_Postal, Full_Address, Is_Default)
        VALUES (?, 'Home', ?, ?, ?, ?, ?, ?, ?, 1)
    ");

    $count = 0;
    foreach ($customers as $c) {
        // Only migrate if they actually have some address data
        if (!empty(trim($c['Address_Street'] ?? '')) || !empty(trim($c['Address'] ?? ''))) {
            // Check if they already have an address in the new table (running script multiple times safety)
            $check = $conn->prepare("SELECT COUNT(*) FROM customer_addresses WHERE Customer_ID = ?");
            $check->execute([$c['Customer_ID']]);
            if ($check->fetchColumn() == 0) {
                $insertStmt->execute([
                    $c['Customer_ID'],
                    trim($c['Contact_Number']),
                    trim($c['Address_Street']),
                    trim($c['Address_Barangay']),
                    trim($c['Address_City']),
                    trim($c['Address_Province']),
                    trim($c['Address_Postal']),
                    trim($c['Address'])
                ]);
                $count++;
            }
        }
    }

    echo "✔ Migrated $count existing addresses.\n";
    echo "DONE.\n";

} catch (PDOException $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
}
