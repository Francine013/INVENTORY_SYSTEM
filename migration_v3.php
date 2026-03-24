<?php
require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

try {
    // 1. Create notifications table
    $conn->exec("
        CREATE TABLE IF NOT EXISTS `notifications` (
            `Notification_ID` int(11) NOT NULL AUTO_INCREMENT,
            `User_ID` int(11) DEFAULT NULL, -- NULL for everyone
            `Type` varchar(50) NOT NULL,
            `Message` text NOT NULL,
            `Is_Read` tinyint(1) DEFAULT 0,
            `Created_At` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`Notification_ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");

    // 2. Add Void_Reason to sales
    $conn->exec("
        ALTER TABLE `sales` ADD COLUMN `Void_Reason` TEXT DEFAULT NULL;
    ");

    // 3. Add Void_By to sales
    $conn->exec("
        ALTER TABLE `sales` ADD COLUMN `Void_By` INT(11) DEFAULT NULL;
    ");

    echo "Migration v3 successful!";
} catch (PDOException $e) {
    echo "Migration v3 failed: " . $e->getMessage();
}
?>
