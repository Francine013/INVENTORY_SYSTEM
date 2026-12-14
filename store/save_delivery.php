<?php
require_once __DIR__ . '/config.php';
store_no_cache_headers();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: checkout.php');
    exit;
}

if (!store_is_logged_in()) {
    header('Location: login.php?return_to=checkout.php');
    exit;
}

$isAjax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest';
if (!store_verify_csrf()) {
    $_SESSION['store_msg'] = 'Your session expired. Please try again.';
    if ($isAjax) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => $_SESSION['store_msg']]);
    } else {
        header('Location: checkout.php');
    }
    exit;
}
$full = trim($_POST['full_name'] ?? '');
$phone = trim($_POST['phone'] ?? '');
$addr_street = trim($_POST['addr_street'] ?? '');
$addr_barangay = trim($_POST['addr_barangay'] ?? '');
$addr_city = trim($_POST['addr_city'] ?? '');
$addr_province = trim($_POST['addr_province'] ?? '');
$addr_postal = trim($_POST['addr_postal'] ?? '');
$return_to = basename($_POST['return_to'] ?? 'checkout.php');
if ($return_to !== 'checkout.php') {
    $return_to = 'checkout.php';
}
$selected_items = $_POST['selected_items'] ?? [];

$validationError = null;
if (empty($full) || empty($phone) || empty($addr_street) || empty($addr_barangay) || empty($addr_city) || empty($addr_province) || empty($addr_postal)) {
    $validationError = 'Please complete all delivery fields before saving.';
} elseif (!preg_match('/^09\d{9}$/', $phone)) {
    $validationError = 'Please enter a valid contact number in the format 09XXXXXXXXX.';
} elseif (!preg_match('/^\d{4,5}$/', $addr_postal)) {
    $validationError = 'Please select a valid barangay so the postal code can be populated.';
}

if ($validationError !== null) {
    if ($isAjax) {
        http_response_code(422);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => $validationError]);
        exit;
    }

    $_SESSION['store_msg'] = $validationError;
    $query = http_build_query(['selected_items' => $selected_items]);
    header('Location: ' . $return_to . ($query ? "?{$query}" : ''));
    exit;
}

$address = implode("\n", array_filter([$addr_street, $addr_barangay . ', ' . $addr_city, $addr_province . ', ' . $addr_postal]));

try {
    $check = $conn->prepare("SELECT Address_Street, Address_Barangay, Address_City, Address_Province, Address_Postal FROM customer WHERE Customer_ID = ?");
    $check->execute([$_SESSION['customer_id']]);
    $existing = $check->fetch(PDO::FETCH_ASSOC) ?: [];
    $existingDelivery = !empty(trim($existing['Address_Street'] ?? '')) || !empty(trim($existing['Address_Barangay'] ?? '')) || !empty(trim($existing['Address_City'] ?? '')) || !empty(trim($existing['Address_Province'] ?? '')) || !empty(trim($existing['Address_Postal'] ?? ''));

    $parts = array_values(array_filter(explode(' ', $full)));
    if (count($parts) > 1) {
        $lastName = array_pop($parts);
        $firstName = implode(' ', $parts);
    } else {
        $firstName = $full;
        $lastName = '';
    }

    $st = $conn->prepare("UPDATE customer SET First_Name = ?, Last_Name = ?, Full_Name = ?, Contact_Number = ?, Address = ?, Delivery_Address = ?, Address_Street = ?, Address_Barangay = ?, Address_City = ?, Address_Province = ?, Address_Postal = ? WHERE Customer_ID = ?");
    $st->execute([$firstName, $lastName, $full, $phone, $address, $address, $addr_street, $addr_barangay, $addr_city, $addr_province, $addr_postal, $_SESSION['customer_id']]);
    $_SESSION['customer_name'] = $full;
    $_SESSION['store_msg'] = $existingDelivery ? 'Delivery information updated successfully.' : 'Delivery information saved successfully.';
    $_SESSION['store_msg_type'] = 'success';

    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode([
            'success' => true,
            'message' => $_SESSION['store_msg'],
            'customer_name' => $full,
            'contact_number' => $phone,
            'address' => $address,
        ]);
        exit;
    }
} catch (Exception $e) {
    if ($isAjax) {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Unable to save delivery information. Please try again.']);
        exit;
    }

    $_SESSION['store_msg'] = 'Unable to save delivery information. Please try again.';
}

$query = http_build_query(['selected_items' => $selected_items]);
header('Location: ' . $return_to . ($query ? "?{$query}" : ''));
exit;
?>