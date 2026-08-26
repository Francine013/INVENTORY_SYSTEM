<?php
require_once __DIR__ . '/config.php';
$db = new Database();
$conn = $db->getConnection();

foreach (['customers', 'customer'] as $table) {
    echo "TABLE $table\n";
    try {
        $stmt = $conn->query("SELECT * FROM `$table` ORDER BY 1 DESC LIMIT 10");
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            echo json_encode($row, JSON_UNESCAPED_SLASHES) . PHP_EOL;
        }
    } catch (Throwable $e) {
        echo $e->getMessage() . PHP_EOL;
    }
}
