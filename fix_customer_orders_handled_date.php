<?php
require 'config.php';
$db = new Database();
$conn = $db->getConnection();

try {
    $conn->exec("ALTER TABLE customer_orders ADD COLUMN IF NOT EXISTS Handled_Date TIMESTAMP NULL DEFAULT NULL AFTER Handled_By");
    $conn->exec("UPDATE sales SET Handled_Date = Sale_Date WHERE Handled_By IS NOT NULL AND Handled_Date IS NULL");
    $conn->exec("UPDATE customer_orders SET Handled_Date = Created_At WHERE Handled_By IS NOT NULL AND Handled_Date IS NULL");

    $salesCheck = $conn->query("SHOW COLUMNS FROM sales LIKE 'Handled_Date'");
    $ordersCheck = $conn->query("SHOW COLUMNS FROM customer_orders LIKE 'Handled_Date'");

    echo "sales Handled_Date: " . ($salesCheck->rowCount() > 0 ? 'exists' : 'missing') . PHP_EOL;
    echo "customer_orders Handled_Date: " . ($ordersCheck->rowCount() > 0 ? 'exists' : 'missing') . PHP_EOL;
} catch (Exception $e) {
    echo "ERROR: " . $e->getMessage() . PHP_EOL;
}
