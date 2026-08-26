<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);
require_once __DIR__ . '/config.php';

if (!store_is_logged_in()) {
    header('Location: login.php?return_to=cart.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $_SESSION['store_msg'] = 'Invalid request.';
    header('Location: cart.php');
    exit;
}

$payment_method = $_POST['payment_method'] ?? '';
$selected_indices = $_POST['selected_items'] ?? [];

if (empty($payment_method) || empty($_FILES['proof_of_payment']['name'])) {
    $_SESSION['store_msg'] = 'Payment method and proof of payment are required.';
    header('Location: cart.php');
    exit;
}

// 1. FILE UPLOAD LOGIC
$targetDir = __DIR__ . '/../uploads/payments/';
if (!file_exists($targetDir)) {
    mkdir($targetDir, 0777, true);
}

$fileName = uniqid() . '_' . preg_replace("/[^a-zA-Z0-9.]/", "", basename($_FILES["proof_of_payment"]["name"]));
$targetFilePath = $targetDir . $fileName;
$fileType = strtolower(pathinfo($targetFilePath, PATHINFO_EXTENSION));

$allowedTypes = ['jpg', 'png', 'jpeg'];
if (!in_array($fileType, $allowedTypes)) {
    $_SESSION['store_msg'] = 'Sorry, only JPG, JPEG, and PNG files are allowed.';
    header('Location: cart.php');
    exit;
}

if (!move_uploaded_file($_FILES["proof_of_payment"]["tmp_name"], $targetFilePath)) {
    $_SESSION['store_msg'] = 'Sorry, there was an error uploading your proof of payment.';
    header('Location: cart.php');
    exit;
}

$dbFilePath = 'uploads/payments/' . $fileName;

// 2. ORDER PROCESSING
$cart = store_cart_items();
if (!empty($selected_indices)) {
    if (!is_array($selected_indices)) {
        $selected_indices = [$selected_indices];
    }
    $safe_indices = array_map('strval', $selected_indices);
    $cart = array_filter($cart, function ($it) use ($safe_indices) {
        return isset($it['cart_index']) && in_array((string) $it['cart_index'], $safe_indices);
    });
}

if (empty($cart)) {
    $_SESSION['store_msg'] = 'No valid items found for checkout.';
    header('Location: cart.php');
    exit;
}

$ids = array_unique(array_column($cart, 'product_id'));
if (!empty($ids)) {
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $conn->prepare("SELECT Product_ID, Product_Name, Selling_Price FROM products WHERE Product_ID IN ($placeholders)");
    $stmt->execute(array_values($ids));
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC | PDO::FETCH_UNIQUE);
} else {
    $items = [];
}

// Revalidate cart items against the latest database inventory before processing
foreach ($cart as $item) {
    $pid = (int) ($item['product_id'] ?? 0);
    $q = (int) ($item['qty'] ?? 1);
    $vId = !empty($item['variant_id']) ? (int) $item['variant_id'] : null;
    $validation = store_validate_product_stock_request($conn, $pid, $vId, $q);

    if (!$validation['valid']) {
        $_SESSION['store_msg'] = 'Some items in your cart are no longer available or have insufficient stock. Please review your cart before proceeding.';
        header('Location: cart.php');
        exit;
    }
}

// Compute Totals & Create Order
$cust = $_SESSION['customer_id'];
$total = 0;
foreach ($cart as $item) {
    $pid = (int) ($item['product_id'] ?? 0);
    $q = (int) ($item['qty'] ?? 1);
    if (isset($items[$pid])) {
        $total += $items[$pid]['Selling_Price'] * $q;
    }
}

require_once dirname(__DIR__) . '/includes/loyalty_helper.php';
$loyalty = getCustomerLoyalty($cust, $conn);
$subtotal = $total;
$redeem_points = (int) ($_POST['redeem_points'] ?? 0);
if ($redeem_points < 0) {
    $redeem_points = 0;
}
if ($redeem_points > $loyalty['points']) {
    $redeem_points = $loyalty['points'];
}
if ($redeem_points > $subtotal) {
    $redeem_points = (int) floor($subtotal);
}
$net_total = max(0, $subtotal - $redeem_points);

$selected_address_id = (int) ($_POST['selected_address_id'] ?? 0);
if ($selected_address_id <= 0) {
    $_SESSION['store_msg'] = 'Delivery address is required.';
    header('Location: checkout.php');
    exit;
}

// Fetch selected delivery address
$addrStmt = $conn->prepare("SELECT Contact_Number, Address_Street, Address_Barangay, Address_City, Address_Province, Address_Postal, Full_Address FROM customer_addresses WHERE Address_ID = ? AND Customer_ID = ?");
$addrStmt->execute([$selected_address_id, $cust]);
$addrData = $addrStmt->fetch(PDO::FETCH_ASSOC);

if (!$addrData) {
    $_SESSION['store_msg'] = 'Invalid delivery address selected.';
    header('Location: checkout.php');
    exit;
}

// Fetch Customer Name
$customerStmt = $conn->prepare("SELECT COALESCE(Full_Name, CONCAT_WS(' ', First_Name, Last_Name)) AS cName FROM customer WHERE Customer_ID = ?");
$customerStmt->execute([$cust]);
$custData = $customerStmt->fetch(PDO::FETCH_ASSOC);

$dName = trim($custData['cName'] ?? 'Customer');
$dPhone = trim($addrData['Contact_Number'] ?? '');
$dAddr = trim($addrData['Full_Address'] ?? '');
if (empty($dAddr)) {
    $dAddr = trim(implode("\n", array_filter([
        $addrData['Address_Street'] ?? '',
        trim(($addrData['Address_Barangay'] ?? '') . ', ' . ($addrData['Address_City'] ?? ''), ', '),
        trim(($addrData['Address_Province'] ?? '') . ', ' . ($addrData['Address_Postal'] ?? ''), ', ')
    ])));
}

$normalizedPaymentMethod = 'CASH';
if (strcasecmp($payment_method, 'GCash') === 0 || strcasecmp($payment_method, 'PayMaya') === 0) {
    $normalizedPaymentMethod = 'GCASH';
} elseif (strcasecmp($payment_method, 'Bank Transfer') === 0 || strcasecmp($payment_method, 'BANK TRANSFER') === 0) {
    $normalizedPaymentMethod = 'BANK TRANSFER';
}

try {
    $conn->exec("ALTER TABLE customer_orders ADD COLUMN IF NOT EXISTS Points_Redeemed INT DEFAULT 0");
} catch (Exception $e) {
}

try {
    $conn->exec("ALTER TABLE sales ADD COLUMN IF NOT EXISTS Points_Redeemed INT DEFAULT 0");
} catch (Exception $e) {
}

try {
    $conn->exec("ALTER TABLE activity ADD COLUMN IF NOT EXISTS Customer_address_ID INT DEFAULT NULL");
} catch (Exception $e) {
}

// Strict Database Insertions
if (!$conn->inTransaction()) {
    $conn->beginTransaction();
}

try {
    $today_format = date('Ymd');

    // Global sequential counter — does NOT reset per day
    $globalMaxStmt = $conn->query("
        SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(Transaction_Number, '-', -1) AS UNSIGNED)), 0)
        FROM sales
        WHERE Transaction_Number REGEXP '^TRANS-[0-9]{8}-[0-9]+$'
    ");
    $globalMax = (int) $globalMaxStmt->fetchColumn();
    $nextNum = $globalMax + 1;
    $sale_number = 'TRANS-' . $today_format . '-' . str_pad($nextNum, 4, '0', STR_PAD_LEFT);

    $ins = $conn->prepare("INSERT INTO customer_orders (Transaction_Number, Customer_ID, Total_Amount, Status, Payment_Method, Proof_Of_Payment, Delivery_Name, Delivery_Phone, Delivery_Address, Points_Redeemed, Created_At, Order_Source) VALUES (?, ?, ?, 'Payment Verification', ?, ?, ?, ?, ?, ?, NOW(), 'Customer Website')");
    $ins->execute([$sale_number, $cust, $net_total, $normalizedPaymentMethod, $dbFilePath, $dName, $dPhone, $dAddr, $redeem_points]);
    $orderId = $conn->lastInsertId();

    $saleStmt = $conn->prepare("
        INSERT INTO sales
        (Transaction_Number, Customer_ID, User_ID, Subtotal, Total, Amount_Paid, Change_Amount, Discount, Discount_Type, Discount_Amount, Promo_Discount, Points_Redeemed, is_Online, Payment_Method, Reference_Number, Status, Order_Source)
        VALUES
        (:sale_number, :customer_id, NULL, :subtotal, :total, :amount_paid, 0, :discount_amount, 'FIXED', :discount_amount, 0, :points_redeemed, 'Yes', :payment_method, :reference_number, 'Payment Verification', 'Customer Website')
    ");
    $saleStmt->execute([
        ':sale_number' => $sale_number,
        ':customer_id' => $cust,
        ':subtotal' => $subtotal,
        ':total' => $net_total,
        ':amount_paid' => $net_total,
        ':discount_amount' => $redeem_points,
        ':points_redeemed' => $redeem_points,
        ':payment_method' => $normalizedPaymentMethod,
        ':reference_number' => $dbFilePath
    ]);
    $sale_id = $conn->lastInsertId();

    $activityStmt = $conn->prepare("
        INSERT INTO activity
        (Activity_Type, Activity_Number, is_Online, Transaction_Date, Processed_By, Approved_By, Received_By, Reference_ID, Customer_ID, Customer_address_ID, Status, Notes)
        VALUES ('SALE', ?, 'Yes', NOW(), NULL, NULL, NULL, ?, ?, ?, 'Payment Verification', 'Customer placed an online order.')
    ");
    $activityStmt->execute([$sale_number, $orderId, $cust, $selected_address_id]);
    $activity_id = $conn->lastInsertId();

    $insItem = $conn->prepare("INSERT INTO customer_order_items (Order_ID, Product_ID, Variant_ID, Quantity, Price) VALUES (?, ?, ?, ?, ?)");
    $saleItemStmt = $conn->prepare("INSERT INTO sales_item (Sale_ID, Variant_ID, Quantity, Price, Status) VALUES (?, ?, ?, ?, 'SOLD')");
    $activityDetailsStmt = $conn->prepare("INSERT INTO activity_details (Activity_ID, Variant_ID, Quantity, Previous_Stock, New_Stock, Unit_Price) VALUES (?, ?, ?, ?, ?, ?)");
    $inventoryRowStmt = $conn->prepare("SELECT Inventory_ID, Quantity_In_Stock FROM inventory WHERE Variant_ID = ? FOR UPDATE");
    $inventoryInsertStmt = $conn->prepare("INSERT INTO inventory (Variant_ID, Quantity_In_Stock) VALUES (?, 0)");
    $deductStmt = $conn->prepare("UPDATE inventory SET Quantity_In_Stock = Quantity_In_Stock - ? WHERE Variant_ID = ? AND Quantity_In_Stock >= ? LIMIT 1");

    foreach ($cart as $item) {
        $pid = (int) ($item['product_id'] ?? 0);
        $q = (int) ($item['qty'] ?? 1);
        $vId = !empty($item['variant_id']) ? (int) $item['variant_id'] : null;

        if (!isset($items[$pid]) || $q <= 0 || !$vId) {
            continue;
        }

        $price = (float) $items[$pid]['Selling_Price'];
        $subtotal = $price * $q;

        $insItem->execute([$orderId, $pid, $vId, $q, $price]);

        $inventoryRowStmt->execute([$vId]);
        $inventoryRow = $inventoryRowStmt->fetch(PDO::FETCH_ASSOC);

        if (!$inventoryRow) {
            $inventoryInsertStmt->execute([$vId]);
            $prevStock = 0;
        } else {
            $prevStock = (int) ($inventoryRow['Quantity_In_Stock'] ?? 0);
        }

        $newStock = $prevStock - $q;
        if ($newStock < 0) {
            throw new Exception("Insufficient stock for product ID {$pid} during final checkout.");
        }

        $deductStmt->execute([$q, $vId, $q]);
        if ($deductStmt->rowCount() === 0) {
            throw new Exception("Failed to deduct stock for product ID {$pid} during final checkout.");
        }

        $saleItemStmt->execute([$sale_id, $vId, $q, $price]);
        $activityDetailsStmt->execute([$activity_id, $vId, $q, $prevStock, $newStock, $price]);
    }

    // Automatically check and add Free Socks if order qualifies (contains Shoes and free socks are available in stock)
    if (store_cart_has_shoes($conn, $cart)) {
        $freebieSock = store_get_available_freebie_sock($conn);
        if ($freebieSock && !empty($freebieSock['Variant_ID'])) {
            $fvId = (int) $freebieSock['Variant_ID'];
            $fpId = (int) $freebieSock['Product_ID'];
            $fPrice = 0.00;
            $fQty = 1;

            $inventoryRowStmt->execute([$fvId]);
            $fInvRow = $inventoryRowStmt->fetch(PDO::FETCH_ASSOC);
            $fPrevStock = (int) ($fInvRow['Quantity_In_Stock'] ?? 0);

            if ($fPrevStock >= $fQty) {
                $fNewStock = $fPrevStock - $fQty;
                $deductStmt->execute([$fQty, $fvId, $fQty]);
                if ($deductStmt->rowCount() > 0) {
                    $insItem->execute([$orderId, $fpId, $fvId, $fQty, $fPrice]);
                    $saleItemStmt->execute([$sale_id, $fvId, $fQty, $fPrice]);
                    $activityDetailsStmt->execute([$activity_id, $fvId, $fQty, $fPrevStock, $fNewStock, $fPrice]);
                }
            }
        }
    }

    $conn->prepare("UPDATE customer_orders SET Total_Amount = ? WHERE Order_ID = ?")->execute([$total, $orderId]);

    // Insert Customer Notification for Order Placement
    $notifMsg = "You have placed order #$sale_number. Your payment proof has been submitted and is currently awaiting admin verification.";
    $notifLink = "order_summary.php?id=" . $orderId;
    $notifStmt = $conn->prepare("INSERT INTO notifications (User_ID, Target_Role, Type, Message, Link) VALUES (?, 'CUSTOMER', 'ORDER_PLACED', ?, ?)");
    $notifStmt->execute([$cust, $notifMsg, $notifLink]);

    // Insert Real-time Notifications for ADMIN and CASHIER
    $adminNotifMsg = "New online order #$sale_number placed by " . htmlspecialchars($dName) . ". Total: ₱" . number_format($net_total, 2) . ". Payment proof submitted.";
    $adminNotifLink = "sale_id=" . $sale_id;

    $staffNotifStmt = $conn->prepare("INSERT INTO notifications (User_ID, Target_Role, Type, Message, Link) VALUES (NULL, ?, 'NEW_ONLINE_ORDER', ?, ?)");
    $staffNotifStmt->execute(['ADMIN', $adminNotifMsg, $adminNotifLink]);
    $staffNotifStmt->execute(['CASHIER', $adminNotifMsg, $adminNotifLink]);

    // Clear purchased session items
    if (!empty($selected_indices)) {
        $safe_indices = array_map('strval', $selected_indices);
        if (isset($_SESSION['cart']) && is_array($_SESSION['cart'])) {
            foreach ($_SESSION['cart'] as $k => $v) {
                if (in_array((string) $k, $safe_indices)) {
                    unset($_SESSION['cart'][$k]);
                }
            }
        }
    } else {
        $_SESSION['cart'] = [];
    }

    $conn->commit();
    $_SESSION['store_msg'] = 'Thank you for your order! Your payment proof has been submitted successfully.';
    $_SESSION['store_msg_type'] = 'success';
    header("Location: order_summary.php?id=" . $orderId);
    exit;

} catch (Exception $e) {
    if ($conn && $conn->inTransaction()) {
        $conn->rollBack();
    }
    error_log('Process Payment Error: ' . $e->getMessage() . "\nTrace: " . $e->getTraceAsString());
    $_SESSION['store_msg'] = 'Order processing failed: ' . $e->getMessage();
    header('Location: cart.php');
    exit;
}
