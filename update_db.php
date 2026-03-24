<?php
require_once "config.php";

$db = new Database();
$conn = $db->getConnection();

try {
    // 1. Create cash_drawer table
    $conn->exec("
        CREATE TABLE IF NOT EXISTS `cash_drawer` (
            `Drawer_ID` int(11) NOT NULL AUTO_INCREMENT,
            `User_ID` int(11) NOT NULL,
            `Opening_Balance` decimal(12,2) NOT NULL,
            `Expected_Closing_Balance` decimal(12,2) DEFAULT NULL,
            `Actual_Closing_Balance` decimal(12,2) DEFAULT NULL,
            `Discrepancy` decimal(12,2) DEFAULT NULL,
            `Opened_At` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `Closed_At` timestamp NULL DEFAULT NULL,
            `Status` enum('OPEN','CLOSED') DEFAULT 'OPEN',
            PRIMARY KEY (`Drawer_ID`),
            KEY `User_ID` (`User_ID`),
            CONSTRAINT `cash_drawer_ibfk_1` FOREIGN KEY (`User_ID`) REFERENCES `users` (`User_ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    // 2. Create system_audit_logs table
    $conn->exec("
        CREATE TABLE IF NOT EXISTS `system_audit_logs` (
            `Log_ID` int(11) NOT NULL AUTO_INCREMENT,
            `User_ID` int(11) NOT NULL,
            `Action` varchar(100) NOT NULL,
            `Entity_ID` int(11) DEFAULT NULL,
            `Description` text DEFAULT NULL,
            `Log_Date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`Log_ID`),
            KEY `User_ID` (`User_ID`),
            CONSTRAINT `audit_logs_ibfk_1` FOREIGN KEY (`User_ID`) REFERENCES `users` (`User_ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    $conn->exec("
        ALTER TABLE `sales` MODIFY COLUMN `Status` ENUM('COMPLETED','PENDING','CANCELLED','REFUNDED','VOIDED') DEFAULT 'COMPLETED';
    ");

    $conn->exec("
        ALTER TABLE `sales_item` MODIFY COLUMN `Status` ENUM('SOLD','EXCHANGED','RETURNED','VOIDED') DEFAULT 'SOLD';
    ");

    // 3. Create z_reads table
    $conn->exec("
        CREATE TABLE IF NOT EXISTS `z_reads` (
            `Z_Read_ID` int(11) NOT NULL AUTO_INCREMENT,
            `User_ID` int(11) NOT NULL,
            `Date` date NOT NULL,
            `Total_Sales` decimal(12,2) NOT NULL,
            `Total_VAT` decimal(12,2) NOT NULL DEFAULT 0.00,
            `Total_Discounts` decimal(12,2) NOT NULL DEFAULT 0.00,
            `Total_Returns` decimal(12,2) NOT NULL DEFAULT 0.00,
            `Gross_Sales` decimal(12,2) NOT NULL,
            `Net_Sales` decimal(12,2) NOT NULL,
            `Cash_Sales` decimal(12,2) NOT NULL DEFAULT 0.00,
            `GCash_Sales` decimal(12,2) NOT NULL DEFAULT 0.00,
            `Card_Sales` decimal(12,2) NOT NULL DEFAULT 0.00,
            `Items_Sold` int(11) NOT NULL DEFAULT 0,
            `Transactions_Count` int(11) NOT NULL DEFAULT 0,
            `Generated_At` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`Z_Read_ID`),
            KEY `User_ID` (`User_ID`),
            CONSTRAINT `z_reads_ibfk_1` FOREIGN KEY (`User_ID`) REFERENCES `users` (`User_ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    // Add Refund_Amount to sales if it doesn't exist
    try {
        $conn->exec("ALTER TABLE `sales` ADD COLUMN `Refund_Amount` DECIMAL(12,2) DEFAULT 0.00 AFTER `Change_Amount`;");
    } catch (PDOException $e) { }

    echo "Database updated successfully.\n";

} catch (PDOException $e) {
    echo "Error updating database: " . $e->getMessage() . "\n";
}
?>
