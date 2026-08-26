<?php
require 'config.php';
$db = new Database();
$conn = $db->getConnection();

echo json_encode([
    'customer' => $conn->query("DESC customer")->fetchAll(PDO::FETCH_ASSOC),
    'sales' => $conn->query("DESC sales")->fetchAll(PDO::FETCH_ASSOC)
]);
