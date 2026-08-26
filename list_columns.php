<?php
require 'config.php';

// List all columns in sales table
$columns = $conn->query("DESC sales")->fetchAll(PDO::FETCH_ASSOC);
echo "Current sales table columns:\n";
foreach ($columns as $col) {
    echo "  - " . $col['Field'] . " (" . $col['Type'] . ")\n";
}
?>
