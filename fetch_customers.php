<?php
require_once "config.php";
no_cache_json_headers();

$conn = require_json_auth(['ADMIN', 'CASHIER']);
require_once "includes/loyalty_helper.php";

$query = $_GET['query'] ?? '';

if (strlen($query) < 2) {
    echo json_encode([]);
    exit;
}

try {
    $stmt = $conn->prepare("
        SELECT Customer_ID, First_Name, Last_Name, Email, Gender, FB_Name, Contact_Number, FB_Link, Delivery_Address, Address
        FROM customer 
        WHERE First_Name LIKE :q 
           OR Last_Name LIKE :q 
           OR CONCAT(First_Name, ' ', Last_Name) LIKE :q
           OR FB_Name LIKE :q 
           OR Contact_Number LIKE :q
        ORDER BY First_Name, Last_Name
        LIMIT 10
    ");
    $searchTerm = '%' . $query . '%';
    $stmt->execute([':q' => $searchTerm]);
    $customers = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Add Loyalty info to each result
    foreach ($customers as &$c) {
        $loyalty = getCustomerLoyalty($c['Customer_ID'], $conn);
        $c['loyalty_points'] = $loyalty['points'];
        $c['loyalty_badge'] = $loyalty['badge'];
        $c['loyalty_badge_color'] = $loyalty['badge_color'];
        $c['loyalty_badge_icon'] = $loyalty['badge_icon'];
    }

    header('Content-Type: application/json');
    echo json_encode($customers);
} catch (PDOException $e) {
    http_response_code(500);
    error_log('fetch_customers error: ' . $e->getMessage());
    echo json_encode(['error' => 'Could not search customers.']);
}