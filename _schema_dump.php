<?php
require 'config.php';

$conn = require_json_auth(['ADMIN']);
no_cache_json_headers();

try {
    header('Content-Type: application/json');
    echo json_encode([
        'customer' => $conn->query("DESC customer")->fetchAll(PDO::FETCH_ASSOC),
        'sales' => $conn->query("DESC sales")->fetchAll(PDO::FETCH_ASSOC)
    ], JSON_PRETTY_PRINT);
} catch (PDOException $e) {
    header('Content-Type: application/json');
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Unable to read schema.']);
}