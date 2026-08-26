<?php
require 'config.php';
$db = new Database();
$conn = $db->getConnection();
$tables = ['products', 'product_variants', 'inventory'];
$output = "";
foreach ($tables as $t) {
    $output .= "=== $t ===\n";
    try {
        $cols = $conn->query("DESC $t")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($cols as $c) {
            $output .= str_pad($c['Field'], 20) . " | " . $c['Type'] . "\n";
        }
    } catch (Exception $e) {
        $output .= "Error: " . $e->getMessage() . "\n";
    }
}
file_put_contents('tmp_schema.txt', $output);
?>