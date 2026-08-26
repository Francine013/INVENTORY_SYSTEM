<?php
$host = "localhost";
$db = "inventory_db";
$user = "root";
$pass = "";

try {
    $conn = new PDO("mysql:host=$host;dbname=$db", $user, $pass);
    $conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $tables = ['sales', 'customer_orders'];
    foreach ($tables as $t) {
        echo "Table: $t\n";
        try {
            $res = $conn->query("DESCRIBE $t");
            while ($row = $res->fetch(PDO::FETCH_ASSOC)) {
                echo $row['Field'] . " - " . $row['Type'] . "\n";
            }
        } catch (PDOException $e) {
            echo "Table $t not found or error: " . $e->getMessage() . "\n";
        }
        echo "\n";
    }
} catch (PDOException $e) {
    echo "DB Error: " . $e->getMessage();
}
?>