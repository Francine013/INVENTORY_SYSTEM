<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

if (!$conn) {
    die("Connection failed\n");
}

try {
    echo "--- Table Structure: notifications ---\n";
    $stmt = $conn->query("DESCRIBE notifications");
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        print_r($row);
    }

    echo "\n--- Latest 5 Notifications ---\n";
    $stmt = $conn->query("SELECT * FROM notifications ORDER BY Created_At DESC LIMIT 5");
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        print_r($row);
    }

    echo "\n--- Total Count ---\n";
    echo $conn->query("SELECT COUNT(*) FROM notifications")->fetchColumn() . "\n";

} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
?>