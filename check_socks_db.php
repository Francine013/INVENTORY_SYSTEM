<?php
require 'config.php';
$conn = (new Database())->getConnection();

echo "=== CUSTOMER_ORDERS COLUMNS ===\n";
print_r($conn->query("DESCRIBE customer_orders")->fetchAll(PDO::FETCH_ASSOC));

echo "=== SALES COLUMNS ===\n";
print_r($conn->query("DESCRIBE sales")->fetchAll(PDO::FETCH_ASSOC));
