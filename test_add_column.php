<?php
require 'config.php';
$db = new Database();
$conn = $db->getConnection();
try {
    echo "before check\n";
    $res = $conn->query("SHOW COLUMNS FROM sales LIKE 'Handled_Date'");
    echo "count=" . $res->rowCount() . "\n";

    echo "running alter...\n";
    $conn->exec("ALTER TABLE sales ADD COLUMN Handled_Date TIMESTAMP NULL DEFAULT NULL AFTER Handled_By");
    echo "alter success\n";

    $res2 = $conn->query("SHOW COLUMNS FROM sales LIKE 'Handled_Date'");
    echo "after count=" . $res2->rowCount() . "\n";
} catch (Exception $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
}
