<?php
error_reporting(E_ALL);
ini_set('display_errors', 1);

$host = "localhost";
$db = "inventory_db";
$user = "root";
$pass = "";

try {
    $conn = new PDO("mysql:host=$host;dbname=$db", $user, $pass);
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    echo "Connection successful!\n";

    echo "--- Table List ---\n";
    $stmt = $conn->query("SHOW TABLES");
    while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
        echo $row[0] . "\n";
    }

    if ($conn->query("SHOW TABLES LIKE 'notifications'")->rowCount() > 0) {
        echo "\n--- Table Structure: notifications ---\n";
        $stmt = $conn->query("DESCRIBE notifications");
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            print_r($row);
        }

        echo "\n--- Latest 5 Notifications ---\n";
        $stmt = $conn->query("SELECT * FROM notifications ORDER BY Created_At DESC LIMIT 5");
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            print_r($row);
        }
    } else {
        echo "\nTable 'notifications' does NOT exist!\n";
    }

} catch (PDOException $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
?>