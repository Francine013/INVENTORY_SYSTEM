<?php
require 'config.php';
$db = new Database();
$conn = $db->getConnection();
$tables = ['products', 'product_variants', 'inventory', 'activity'];
foreach ($tables as $t) {
    echo "\n--- $t ---\n";
    try {
        $cols = $conn->query("DESC $t")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($cols as $c) {
            echo $c['Field'] . " (" . $c['Type'] . ")\n";
        }
    } catch (Exception $e) {
        echo "Error: " . $e->getMessage() . "\n";
    }
}
?>