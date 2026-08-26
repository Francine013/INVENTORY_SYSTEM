<?php
require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

try {
    // 1. Add Rider Columns to sales table
    $columns = [
        "Rider_Name VARCHAR(255) DEFAULT NULL",
        "Rider_Contact VARCHAR(50) DEFAULT NULL",
        "Rider_Vehicle VARCHAR(100) DEFAULT NULL",
        "Est_Delivery_Time DATETIME DEFAULT NULL",
        "Delivery_Notes TEXT DEFAULT NULL"
    ];

    foreach ($columns as $col) {
        $colName = explode(" ", $col)[0];
        $check = $conn->query("SHOW COLUMNS FROM sales LIKE '$colName'")->fetch();
        if (!$check) {
            $conn->exec("ALTER TABLE sales ADD COLUMN $col");
            echo "Added $colName\n";
        } else {
            echo "$colName already exists\n";
        }
    }

    // 2. Update Status column to include new status if it's an ENUM
    // First check existing column type
    $stmt = $conn->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_NAME = 'sales' AND COLUMN_NAME = 'Status'");
    $type = $stmt->fetchColumn();

    if ($type && strpos($type, 'enum') !== false) {
        // Extend existing ENUM
        if (strpos($type, 'AWAITING_RIDER') === false) {
            $newType = str_replace(")", ",'AWAITING_RIDER')", $type);
            $conn->exec("ALTER TABLE sales MODIFY COLUMN Status $newType");
            echo "Updated Status ENUM\n";
        } else {
            echo "Status already contains AWAITING_RIDER\n";
        }
    } else {
        echo "Status is not an ENUM or could not be fetched: $type\n";
    }

    echo "Migration completed successfully!";
} catch (Exception $e) {
    echo "Migration failed: " . $e->getMessage();
}
?>