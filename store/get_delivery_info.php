<?php
require_once __DIR__ . '/config.php';

header('Content-Type: application/json');

if (!store_is_logged_in()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Not authenticated.']);
    exit;
}

try {
    $stmt = $conn->prepare(
        "SELECT c.Full_Name, c.Contact_Number, c.Address_Street, c.Address_Barangay, c.Address_City, c.Address_Province, c.Address_Postal
         FROM customer c
         WHERE c.Customer_ID = ?"
    );
    $stmt->execute([$_SESSION['customer_id']]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Customer not found.']);
        exit;
    }

    $cust = store_current_customer();
    $customerName = trim($cust['name'] ?? $_SESSION['customer_name'] ?? $row['Full_Name'] ?? '');

    $address = implode("\n", array_filter([
        trim($row['Address_Street'] ?? ''),
        trim($row['Address_Barangay'] ?? '') . ', ' . trim($row['Address_City'] ?? ''),
        trim($row['Address_Province'] ?? '') . ', ' . trim($row['Address_Postal'] ?? ''),
    ], function ($p) {
        return trim($p, ', ') !== ''; }));

    echo json_encode([
        'success' => true,
        'customer_name' => $customerName,
        'contact_number' => trim($row['Contact_Number'] ?? ''),
        'address_street' => trim($row['Address_Street'] ?? ''),
        'address_barangay' => trim($row['Address_Barangay'] ?? ''),
        'address_city' => trim($row['Address_City'] ?? ''),
        'address_province' => trim($row['Address_Province'] ?? ''),
        'address_postal' => trim($row['Address_Postal'] ?? ''),
        'address' => $address,
    ]);
} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Server error.']);
}
