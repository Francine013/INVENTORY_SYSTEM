<?php
// includes/notif_migration.php
function ensureNotificationTable($conn)
{
    try {
        // Create table if not exists with support for Target_Role
        $conn->exec("CREATE TABLE IF NOT EXISTS notifications (
            Notification_ID INT AUTO_INCREMENT PRIMARY KEY,
            User_ID INT DEFAULT NULL,
            Target_Role VARCHAR(50) DEFAULT NULL,
            Type VARCHAR(50),
            Message TEXT,
            Is_Read TINYINT(1) DEFAULT 0,
            Created_At TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

        // Check if Target_Role column exists (migration for existing tables)
        $check = $conn->query("SHOW COLUMNS FROM notifications LIKE 'Target_Role'")->fetch();
        if (!$check) {
            $conn->exec("ALTER TABLE notifications ADD COLUMN Target_Role VARCHAR(50) DEFAULT NULL AFTER User_ID");
        }
    } catch (Exception $e) {
        // Log error
    }
}
?>