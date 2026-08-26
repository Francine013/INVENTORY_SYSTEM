<?php
/**
 * address_handler.php
 * Handles Add, Edit, Delete, and Set Default actions for customer addresses.
 */
require_once __DIR__ . '/config.php';

if (!store_is_logged_in()) {
    header('Location: login.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $cust = $_SESSION['customer_id'];
    $return_to = $_POST['return_to'] ?? 'profile.php';
    if ($return_to && !preg_match('/^[a-zA-Z0-9_\-\.\?\=\&\%\/]+$/', $return_to)) {
        $return_to = 'profile.php';
    }

    if ($action === 'add' || $action === 'edit') {
        $label = trim($_POST['label'] ?? 'Home');
        $phone = trim($_POST['phone'] ?? '');
        $street = trim($_POST['addr_street'] ?? '');
        $barangay = trim($_POST['addr_barangay'] ?? '');
        $city = trim($_POST['addr_city'] ?? '');
        $province = trim($_POST['addr_province'] ?? '');
        $postal = trim($_POST['addr_postal'] ?? '');
        $full_addr = implode("\n", array_filter([$street, $barangay . ', ' . $city, $province . ', ' . $postal]));

        if (empty($street) || empty($city)) {
            $_SESSION['store_msg'] = 'Street and City are required.';
            header("Location: $return_to");
            exit;
        }

        // If it's the very first address, make it default automatically
        $countStmt = $conn->prepare("SELECT COUNT(*) FROM customer_addresses WHERE Customer_ID = ?");
        $countStmt->execute([$cust]);
        $isFirst = ($countStmt->fetchColumn() == 0);

        $is_default = isset($_POST['is_default']) ? 1 : 0;
        if ($isFirst)
            $is_default = 1;

        if ($is_default == 1) {
            $conn->prepare("UPDATE customer_addresses SET Is_Default = 0 WHERE Customer_ID = ?")->execute([$cust]);
        }

        if ($action === 'add') {
            $stmt = $conn->prepare("INSERT INTO customer_addresses (Customer_ID, Label, Contact_Number, Address_Street, Address_Barangay, Address_City, Address_Province, Address_Postal, Full_Address, Is_Default) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$cust, $label, $phone, $street, $barangay, $city, $province, $postal, $full_addr, $is_default]);
            $newId = (int) $conn->lastInsertId();
            ensureSingleDefaultAddress($conn, $cust);
            $_SESSION['store_msg'] = 'Address added successfully!';
            $_SESSION['store_msg_type'] = 'success';
        } else {
            $addrId = (int) $_POST['address_id'];
            $stmt = $conn->prepare("UPDATE customer_addresses SET Label = ?, Contact_Number = ?, Address_Street = ?, Address_Barangay = ?, Address_City = ?, Address_Province = ?, Address_Postal = ?, Full_Address = ?, Is_Default = ? WHERE Address_ID = ? AND Customer_ID = ?");
            $stmt->execute([$label, $phone, $street, $barangay, $city, $province, $postal, $full_addr, $is_default, $addrId, $cust]);
            ensureSingleDefaultAddress($conn, $cust);
            $_SESSION['store_msg'] = 'Address updated successfully!';
            $_SESSION['store_msg_type'] = 'success';
        }
    } elseif ($action === 'delete') {
        $addrId = (int) $_POST['address_id'];

        $stmt = $conn->prepare("DELETE FROM customer_addresses WHERE Address_ID = ? AND Customer_ID = ?");
        $stmt->execute([$addrId, $cust]);
        ensureSingleDefaultAddress($conn, $cust);

        $_SESSION['store_msg'] = 'Address deleted successfully.';
        $_SESSION['store_msg_type'] = 'success';
    } elseif ($action === 'set_default') {
        $addrId = (int) $_POST['address_id'];
        $conn->prepare("UPDATE customer_addresses SET Is_Default = 0 WHERE Customer_ID = ?")
            ->execute([$cust]);
        $conn->prepare("UPDATE customer_addresses SET Is_Default = 1 WHERE Customer_ID = ? AND Address_ID = ?")
            ->execute([$cust, $addrId]);
        ensureSingleDefaultAddress($conn, $cust);
        $_SESSION['store_msg'] = 'Default address updated.';
        $_SESSION['store_msg_type'] = 'success';
    }

    $redirectTarget = $return_to ?: 'profile.php';
    header("Location: $redirectTarget");
    exit;
}
header('Location: profile.php');
