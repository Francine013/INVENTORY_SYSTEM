<?php
require_once "config.php";
$db = new Database();
$conn = $db->getConnection();
try {
    $res = $conn->query("DESCRIBE sales");
    file_put_contents('c:/xampp/htdocs/INVENTORY_SYSTEM/db_out.txt', print_r($res->fetchAll(PDO::FETCH_ASSOC), true));
} catch(Exception $e) {
    file_put_contents('c:/xampp/htdocs/INVENTORY_SYSTEM/db_out.txt', "Error: " . $e->getMessage());
}

