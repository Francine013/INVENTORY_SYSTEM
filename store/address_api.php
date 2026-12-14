<?php
require_once __DIR__ . '/config.php';
header('Content-Type: application/json');

if (!store_is_logged_in()) {
    echo json_encode(['success' => false, 'error' => 'Not authenticated.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'error' => 'Invalid request.']);
    exit;
}

store_require_csrf_json();

$cust = (int) $_SESSION['customer_id'];
$action = $_POST['action'] ?? '';
$label = trim($_POST['label'] ?? 'Home');
$phone = trim($_POST['phone'] ?? '');
$street = trim($_POST['addr_street'] ?? '');
$barangay = trim($_POST['addr_barangay'] ?? '');
$city = trim($_POST['addr_city'] ?? '');
$province = trim($_POST['addr_province'] ?? '');
$postal = trim($_POST['addr_postal'] ?? '');
$is_default = isset($_POST['is_default']) ? 1 : 0;
$full_addr = implode("\n", array_filter([$street, $barangay . ', ' . $city, $province . ', ' . $postal]));

if (empty($street) || empty($city)) {
    echo json_encode(['success' => false, 'error' => 'Street and City are required.']);
    exit;
}

$countStmt = $conn->prepare("SELECT COUNT(*) FROM customer_addresses WHERE Customer_ID = ?");
$countStmt->execute([$cust]);
$isFirst = ($countStmt->fetchColumn() == 0);
if ($isFirst) $is_default = 1;

if ($is_default == 1) {
    $conn->prepare("UPDATE customer_addresses SET Is_Default = 0 WHERE Customer_ID = ?")->execute([$cust]);
}

if ($action === 'add') {
    $stmt = $conn->prepare("INSERT INTO customer_addresses (Customer_ID, Label, Contact_Number, Address_Street, Address_Barangay, Address_City, Address_Province, Address_Postal, Full_Address, Is_Default) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([$cust, $label, $phone, $street, $barangay, $city, $province, $postal, $full_addr, $is_default]);
    $newId = (int) $conn->lastInsertId();
    ensureSingleDefaultAddress($conn, $cust);

    $addrStmt = $conn->prepare("SELECT * FROM customer_addresses WHERE Address_ID = ? AND Customer_ID = ?");
    $addrStmt->execute([$newId, $cust]);
    $address = $addrStmt->fetch(PDO::FETCH_ASSOC);

    echo json_encode(['success' => true, 'address' => $address]);
} elseif ($action === 'edit') {
    $addrId = (int) ($_POST['address_id'] ?? 0);
    if ($addrId <= 0) {
        echo json_encode(['success' => false, 'error' => 'Invalid address.']);
        exit;
    }
    $stmt = $conn->prepare("UPDATE customer_addresses SET Label = ?, Contact_Number = ?, Address_Street = ?, Address_Barangay = ?, Address_City = ?, Address_Province = ?, Address_Postal = ?, Full_Address = ?, Is_Default = ? WHERE Address_ID = ? AND Customer_ID = ?");
    $stmt->execute([$label, $phone, $street, $barangay, $city, $province, $postal, $full_addr, $is_default, $addrId, $cust]);
    ensureSingleDefaultAddress($conn, $cust);

    $addrStmt = $conn->prepare("SELECT * FROM customer_addresses WHERE Address_ID = ? AND Customer_ID = ?");
    $addrStmt->execute([$addrId, $cust]);
    $address = $addrStmt->fetch(PDO::FETCH_ASSOC);

    echo json_encode(['success' => true, 'address' => $address]);
} else {
    echo json_encode(['success' => false, 'error' => 'Invalid action.']);
}
