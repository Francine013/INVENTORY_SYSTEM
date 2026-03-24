<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once "config.php";

echo "<h2>Database Synchronization</h2>";

try {
    $db = new Database();
    $conn = $db->getConnection();
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    echo "Connected successfully to Database.<br>";

    // Initialize first row if empty
    $count = $conn->query("SELECT COUNT(*) FROM settings")->fetchColumn();
    if ($count == 0) {
        $conn->exec("INSERT INTO settings (id) VALUES (1)");
        echo "Initialized settings row.<br>";
    }

    // 1b. Patch Sales Table for POS features
    echo "<br>Processing 'sales' table for POS features...<br>";
    $sales_columns = $conn->query("DESCRIBE sales")->fetchAll(PDO::FETCH_COLUMN);
    
    $missing_sales_cols = [
        'Discount_Amount' => "DECIMAL(10,2) DEFAULT '0.00' AFTER Amount_Paid",
        'is_Online'       => "ENUM('Yes','No') DEFAULT 'No' AFTER Discount_Amount",
        'Payment_Method'  => "VARCHAR(50) DEFAULT 'CASH' AFTER is_Online",
        'Reference_Number'=> "VARCHAR(100) DEFAULT NULL AFTER Payment_Method"
    ];

    foreach ($missing_sales_cols as $col => $definition) {
        if (!in_array($col, $sales_columns)) {
            $conn->exec("ALTER TABLE sales ADD COLUMN $col $definition");
            echo "Added column to sales: $col<br>";
        } else {
            echo "Column already exists: $col<br>";
        }
    }

    echo "<h3 style='color: green;'>Success! Database is now synchronized.</h3>";
    echo "<p>You can now save your system settings without errors.</p>";
    echo "<a href='pos.php'>Go back to POS</a>";

} catch (Exception $e) {
    echo "<h3 style='color: red;'>Error during sync:</h3> " . $e->getMessage();
}
?>
