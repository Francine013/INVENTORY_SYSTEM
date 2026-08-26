<?php
require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

echo "--- TABLES ---\n";
$tables = $conn->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
foreach ($tables as $table) {
    echo $table . "\n";
}

echo "\n--- SALES COLUMNS ---\n";
$columns = $conn->query("DESC sales")->fetchAll(PDO::FETCH_ASSOC);
foreach ($columns as $column) {
    print_r($column);
}

echo "\n--- CUSTOMER COLUMNS ---\n";
$columns = $conn->query("DESC customer")->fetchAll(PDO::FETCH_ASSOC);
foreach ($columns as $column) {
    print_r($column);
}
?>