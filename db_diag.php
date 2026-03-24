<?php
require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

$output = "";

if (!$conn) {
    $output .= "CONNECTION_FAILED\n";
} else {
    $tables = $conn->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    $output .= "TABLES: " . implode(", ", $tables) . "\n";

    if (in_array('sales', $tables)) {
        $count = $conn->query("SELECT COUNT(*) FROM sales")->fetchColumn();
        $output .= "SALES_COUNT: " . $count . "\n";
    } else {
        $output .= "SALES_TABLE_MISSING\n";
    }

    if (in_array('rtv_records', $tables)) {
        $output .= "RTV_RECORDS_EXISTS\n";
    } else {
        $output .= "RTV_RECORDS_MISSING\n";
    }
}

file_put_contents("diag_result.txt", $output);
echo "DIAG_COMPLETE";
?>
