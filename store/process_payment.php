<?php
ini_set('display_errors', 0);
error_reporting(E_ALL);
require_once __DIR__ . '/config.php';
store_no_cache_headers();

if (!store_is_logged_in()) {
    header('Location: login.php?return_to=cart.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $_SESSION['store_msg'] = 'Invalid request.';
    header('Location: cart.php');
    exit;
}

// CSRF + single-use nonce: blocks cross-site requests and duplicate submission
// (Back/Refresh or double-click) from creating two orders / two stock deductions.
if (!store_verify_csrf() || empty($_SESSION['pay_nonce']) || !hash_equals($_SESSION['pay_nonce'], (string) ($_POST['pay_nonce'] ?? ''))) {
    $_SESSION['store_msg'] = 'Your checkout session expired. Please review your cart and try again.';
    header('Location: cart.php');
    exit;
}
$_SESSION['pay_nonce'] = null;

$payment_method = $_POST['payment_method'] ?? '';
$selected_indices = $_POST['selected_items'] ?? [];

// Buy Now: checkout ONLY the selected product/variant and quantity.
// The regular cart is left untouched.
$isBuyNow = !empty($_POST['buy_now'] ?? $_GET['buy_now'] ?? null) && !empty($_SESSION['buy_now']) && is_array($_SESSION['buy_now']);
$buyNowReturn = 'checkout.php?buy_now=1';

if ($isBuyNow) {
    $bn = $_SESSION['buy_now'];
    $cart = [[
        'product_id' => (int) ($bn['product_id'] ?? 0),
        'variant_id' => !empty($bn['variant_id']) ? (int) $bn['variant_id'] : null,
        'qty' => max(1, (int) ($bn['qty'] ?? 1)),
        'cart_index' => 'buy_now'
    ]];
    $selected_indices = [];
} else {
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
}

if (empty($payment_method) || empty($_FILES['proof_of_payment']['name'])) {
    $_SESSION['store_msg'] = 'Payment method and proof of payment are required.';
    header('Location: ' . ($isBuyNow ? $buyNowReturn : 'cart.php'));
    exit;
}

if (empty($cart)) {
    $_SESSION['store_msg'] = 'No valid items found for checkout.';
    header('Location: ' . ($isBuyNow ? $buyNowReturn : 'cart.php'));
    exit;
}

// 1. FILE UPLOAD LOGIC — content is validated by inspecting the actual bytes
// (never the client-sent MIME type/extension) and the stored extension is
// assigned server-side, so a script file can never be saved to uploads/payments.
$targetDir = __DIR__ . '/../uploads/payments/';
if (!file_exists($targetDir)) {
    mkdir($targetDir, 0755, true);
}

$tmpPath = $_FILES['proof_of_payment']['tmp_name'];
if (!is_file($tmpPath) || !@getimagesize($tmpPath)) {
    $_SESSION['store_msg'] = 'The uploaded proof of payment is not a valid image.';
    header('Location: ' . ($isBuyNow ? $buyNowReturn : 'cart.php'));
    exit;
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$detectedType = $finfo->file($tmpPath);
$extMap = [
    'image/jpeg' => 'jpg',
    'image/jpg'  => 'jpg',
    'image/png'  => 'png',
    'image/webp' => 'webp'
];
if (!isset($extMap[$detectedType])) {
    $_SESSION['store_msg'] = 'Sorry, only JPG, JPEG, and PNG files are allowed.';
    header('Location: ' . ($isBuyNow ? $buyNowReturn : 'cart.php'));
    exit;
}

if ($_FILES['proof_of_payment']['size'] > 5 * 1024 * 1024) {
    $_SESSION['store_msg'] = 'Your proof of payment image must be smaller than 5MB.';
    header('Location: ' . ($isBuyNow ? $buyNowReturn : 'cart.php'));
    exit;
}

$fileName = bin2hex(random_bytes(16)) . '.' . $extMap[$detectedType];
$targetFilePath = $targetDir . $fileName;

if (!move_uploaded_file($tmpPath, $targetFilePath)) {
    $_SESSION['store_msg'] = 'Sorry, there was an error uploading your proof of payment.';
    header('Location: ' . ($isBuyNow ? $buyNowReturn : 'cart.php'));
    exit;
}

$dbFilePath = 'uploads/payments/' . $fileName;

// 2. ORDER PROCESSING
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
        header('Location: ' . ($isBuyNow ? $buyNowReturn : 'cart.php'));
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

$exhaustedPromos = store_check_exhausted_promos($conn, $cart);
$confirmNoPromo = isset($_POST['confirm_no_promo']) && $_POST['confirm_no_promo'] == '1';

if (!empty($exhaustedPromos) && !$confirmNoPromo) {
    $_SESSION['store_msg'] = 'The promotion limit for item(s) in your cart has been reached by another customer. Please confirm if you wish to continue purchasing at regular price.';
    header('Location: ' . ($isBuyNow ? $buyNowReturn : 'checkout.php'));
    exit;
}

$promoInfo = store_compute_promo_discounts($conn, $cart);
$exhaustedVariantIds = !empty($exhaustedPromos) ? array_column($exhaustedPromos, 'variant_id') : [];

if ($confirmNoPromo && !empty($exhaustedVariantIds)) {
    $filteredLines = [];
    foreach ($promoInfo['lines'] as $line) {
        if (!in_array((int) $line['variant_id'], $exhaustedVariantIds, true)) {
            $filteredLines[] = $line;
        }
    }
    $promoInfo['lines'] = $filteredLines;
    $promoInfo['total_discount'] = array_sum(array_column($filteredLines, 'discount'));
}

$promo_discount = (float) $promoInfo['total_discount'];
$promo_discount = min($promo_discount, $subtotal);

// Aggregate per-promo breakdown for the receipt (Subtotal - promo deductions = Total)
$promoBreakdown = [];
foreach ($promoInfo['lines'] as $pl) {
    $key = (int) $pl['promo_id'];
    if (!isset($promoBreakdown[$key])) {
        $promoBreakdown[$key] = [
            'promo_id' => $key,
            'promo_name' => (string) ($pl['promo_name'] ?? 'Promo'),
            'promo_type' => (string) ($pl['promo_type'] ?? ''),
            'discount' => 0.0,
            'free_qty' => 0,
        ];
    }
    $promoBreakdown[$key]['discount'] = round($promoBreakdown[$key]['discount'] + (float) $pl['discount'], 2);
    if (!empty($pl['free_qty'])) {
        $promoBreakdown[$key]['free_qty'] += (int) $pl['free_qty'];
    }
}
$promoBreakdownJson = json_encode(array_values($promoBreakdown));

$redeem_points = (int) ($_POST['redeem_points'] ?? 0);
if ($redeem_points < 0) {
    $redeem_points = 0;
}
if ($redeem_points > $loyalty['points']) {
    $redeem_points = $loyalty['points'];
}
if ($redeem_points > max(0, $subtotal - $promo_discount)) {
    $redeem_points = (int) floor(max(0, $subtotal - $promo_discount));
}
$net_total = max(0, $subtotal - $promo_discount - $redeem_points);

$selected_address_id = (int) ($_POST['selected_address_id'] ?? 0);
if ($selected_address_id <= 0) {
    $_SESSION['store_msg'] = 'Delivery address is required.';
    header('Location: ' . ($isBuyNow ? $buyNowReturn : 'checkout.php'));
    exit;
}

// Fetch selected delivery address
$addrStmt = $conn->prepare("SELECT Contact_Number, Address_Street, Address_Barangay, Address_City, Address_Province, Address_Postal, Full_Address FROM customer_addresses WHERE Address_ID = ? AND Customer_ID = ?");
$addrStmt->execute([$selected_address_id, $cust]);
$addrData = $addrStmt->fetch(PDO::FETCH_ASSOC);

if (!$addrData) {
    $_SESSION['store_msg'] = 'Invalid delivery address selected.';
    header('Location: ' . ($isBuyNow ? $buyNowReturn : 'checkout.php'));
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
    $conn->exec("ALTER TABLE sales ADD COLUMN IF NOT EXISTS Promo_Breakdown TEXT NULL");
} catch (Exception $e) {
}

try {
    $conn->exec("ALTER TABLE activity ADD COLUMN IF NOT EXISTS Customer_address_ID INT DEFAULT NULL");
} catch (Exception $e) {
}

try {
    ensureSalesItemSupplierIdColumn($conn);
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
        (Transaction_Number, Customer_ID, User_ID, Subtotal, Total, Amount_Paid, Discount, Discount_Type, Discount_Amount, Promo_Discount, Promo_Breakdown, Points_Redeemed, is_Online, Payment_Method, Reference_Number, Status, Order_Source)
        VALUES
        (:sale_number, :customer_id, NULL, :subtotal, :total, :amount_paid, :discount_amount, 'FIXED', :discount_amount, :promo_discount, :promo_breakdown, :points_redeemed, 'Yes', :payment_method, :reference_number, 'Payment Verification', 'Customer Website')
    ");
    $saleStmt->execute([
        ':sale_number' => $sale_number,
        ':customer_id' => $cust,
        ':subtotal' => $subtotal,
        ':total' => $net_total,
        ':amount_paid' => $net_total,
        ':discount_amount' => $redeem_points,
        ':promo_discount' => $promo_discount,
        ':promo_breakdown' => $promoBreakdownJson,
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
    $saleItemStmt = $conn->prepare("INSERT INTO sales_item (Sale_ID, Variant_ID, Quantity, Price, Status, Supplier_ID) VALUES (?, ?, ?, ?, 'SOLD', ?)");
    $activityDetailsStmt = $conn->prepare("INSERT INTO activity_details (Activity_ID, Variant_ID, Quantity, Previous_Stock, New_Stock, Unit_Price) VALUES (?, ?, ?, ?, ?, ?)");
    $inventoryRowStmt = $conn->prepare("SELECT Inventory_ID, Quantity_In_Stock FROM inventory WHERE Variant_ID = ? FOR UPDATE");
    $inventoryInsertStmt = $conn->prepare("INSERT INTO inventory (Variant_ID, Quantity_In_Stock) VALUES (?, 0)");
    $deductStmt = $conn->prepare("UPDATE inventory SET Quantity_In_Stock = Quantity_In_Stock - ? WHERE Variant_ID = ? AND Quantity_In_Stock >= ? LIMIT 1");
    $fifoSupplierStmt = $conn->prepare("
        SELECT act.Supplier_ID
        FROM activity_details ad
        JOIN activity act ON ad.Activity_ID = act.Activity_ID
        WHERE ad.Variant_ID = ?
          AND act.Supplier_ID IS NOT NULL
          AND act.Supplier_ID > 0
          AND act.Activity_Type IN ('PURCHASE', 'ADD PRODUCT', 'Stock Addition')
        GROUP BY act.Supplier_ID, ad.Variant_ID
        HAVING (
            SUM(ad.Quantity) - COALESCE((
                SELECT SUM(si.Quantity)
                FROM sales_item si
                WHERE si.Variant_ID = ad.Variant_ID
                  AND si.Supplier_ID = act.Supplier_ID
                  AND si.Status IN ('SOLD', 'COMPLETED')
            ), 0)
        ) > 0
        ORDER BY MIN(act.Activity_ID) ASC
        LIMIT 1
    ");
    $fallbackSupplierStmt = $conn->prepare("
        SELECT act.Supplier_ID
        FROM activity_details ad
        JOIN activity act ON ad.Activity_ID = act.Activity_ID
        WHERE ad.Variant_ID = ?
          AND act.Supplier_ID IS NOT NULL
          AND act.Supplier_ID > 0
        ORDER BY act.Activity_ID DESC
        LIMIT 1
    ");
    $poSupplierStmt = $conn->prepare("SELECT po.Supplier_ID FROM purchase_orders po WHERE po.Variant_ID = ? ORDER BY po.Purchase_Order_ID DESC LIMIT 1");
    $siSupplierStmt = $conn->prepare("SELECT Supplier_ID FROM supplier_inventory WHERE Variant_ID = ? AND Quantity > 0 ORDER BY Quantity DESC LIMIT 1");

    foreach ($cart as $item) {
        $pid = (int) ($item['product_id'] ?? 0);
        $q = (int) ($item['qty'] ?? 1);
        $vId = !empty($item['variant_id']) ? (int) $item['variant_id'] : null;

        if (!isset($items[$pid]) || $q <= 0 || !$vId) {
            continue;
        }

        $price = (float) $items[$pid]['Selling_Price'];
        $subtotal = $price * $q;

        $resolvedSupplierId = null;
        $fifoSupplierStmt->execute([$vId]);
        $resolvedSupplierId = $fifoSupplierStmt->fetchColumn() ?: null;
        if (!$resolvedSupplierId) {
            $fallbackSupplierStmt->execute([$vId]);
            $resolvedSupplierId = $fallbackSupplierStmt->fetchColumn() ?: null;
        }
        if (!$resolvedSupplierId) {
            $poSupplierStmt->execute([$vId]);
            $resolvedSupplierId = $poSupplierStmt->fetchColumn() ?: null;
        }
        if (!$resolvedSupplierId) {
            $siSupplierStmt->execute([$vId]);
            $resolvedSupplierId = $siSupplierStmt->fetchColumn() ?: null;
        }
        $resolvedSupplierId = $resolvedSupplierId ? (int) $resolvedSupplierId : null;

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

        if ($resolvedSupplierId && $q > 0) {
            $conn->prepare("
                INSERT INTO supplier_inventory (Variant_ID, Supplier_ID, Quantity)
                VALUES (?, ?, 0)
                ON DUPLICATE KEY UPDATE
                    Quantity = Quantity,
                    Last_Updated = CURRENT_TIMESTAMP
            ")->execute([$vId, $resolvedSupplierId]);

            $conn->prepare("
                UPDATE supplier_inventory
                SET Quantity = GREATEST(0, Quantity - ?),
                    Last_Updated = CURRENT_TIMESTAMP
                WHERE Variant_ID = ? AND Supplier_ID = ?
            ")->execute([$q, $vId, $resolvedSupplierId]);
        }

        $saleItemStmt->execute([$sale_id, $vId, $q, $price, $resolvedSupplierId]);
        $activityDetailsStmt->execute([$activity_id, $vId, $q, $prevStock, $newStock, $price]);

        // Promo quota consumption: B1T1 quota counts PAIRS (the promo quantity
        // entered at creation is the number of Buy 1 Take 1 transactions,
        // each consuming 2 stock units). All other promos count units.
        $promoLineMatch = null;
        foreach (($promoInfo['lines'] ?? []) as $pl) {
            if ((int) ($pl['variant_id'] ?? 0) === $vId) {
                $promoLineMatch = $pl;
                break;
            }
        }
        $isB1t1Item = ($promoLineMatch && ($promoLineMatch['promo_type'] ?? '') === 'B1T1')
            || in_array($vId, store_b1t1_variant_ids($conn), true)
            || (!empty($pid) && in_array($pid, store_b1t1_product_ids($conn), true));

        $promoIncrement = $isB1t1Item
            ? (int) ($promoLineMatch['free_qty'] ?? intdiv($q, 2))
            : $q;

        if ((!$confirmNoPromo || !in_array($vId, $exhaustedVariantIds, true)) && $promoIncrement > 0) {
            $conn->prepare("
                UPDATE promotion_products pp
                JOIN promotions pr ON pp.Promo_ID = pr.Promo_ID
                SET pp.Qty_Used = LEAST(pp.Qty_Used + ?, pp.Qty_Limit)
                WHERE (pp.Variant_ID = ? OR (UPPER(pr.Discount_Type) = 'B1T1' AND pp.Promo_ID = ?))
                  AND pr.Is_Active = 1
                  AND pp.Qty_Limit IS NOT NULL
            ")->execute([$promoIncrement, $vId, (int) ($promoLineMatch['promo_id'] ?? 0)]);
        }
    }

    // Automatically check and add Free Socks if order qualifies (contains Shoes and free socks are available in stock)
    if (store_cart_has_shoes($conn, $cart)) {
        $freebieSock = store_get_available_freebie_sock($conn);
        if ($freebieSock && !empty($freebieSock['Variant_ID'])) {
            $fvId = (int) $freebieSock['Variant_ID'];
            $fpId = (int) $freebieSock['Product_ID'];
            $fPrice = 0.00;

            // Freebie qty = total shoes qty ordered, capped by available sock stock
            $shoesQty = store_cart_shoes_qty($conn, $cart);
            $sockStock = (int) ($freebieSock['stock'] ?? 0);
            $fQty = min($shoesQty, $sockStock);

            if ($fQty > 0) {
                $inventoryRowStmt->execute([$fvId]);
                $fInvRow = $inventoryRowStmt->fetch(PDO::FETCH_ASSOC);
                $fPrevStock = (int) ($fInvRow['Quantity_In_Stock'] ?? 0);

                // Re-confirm available stock (race-condition safe)
                $fQty = min($fQty, $fPrevStock);

                if ($fQty > 0) {
                    $fNewStock = $fPrevStock - $fQty;
                    $deductStmt->execute([$fQty, $fvId, $fQty]);
                    if ($deductStmt->rowCount() > 0) {
                        $freebieSupplierId = null;
                        $fifoSupplierStmt->execute([$fvId]);
                        $freebieSupplierId = $fifoSupplierStmt->fetchColumn() ?: null;
                        if (!$freebieSupplierId) {
                            $fallbackSupplierStmt->execute([$fvId]);
                            $freebieSupplierId = $fallbackSupplierStmt->fetchColumn() ?: null;
                        }
                        if (!$freebieSupplierId) {
                            $poSupplierStmt->execute([$fvId]);
                            $freebieSupplierId = $poSupplierStmt->fetchColumn() ?: null;
                        }
                        if (!$freebieSupplierId) {
                            $siSupplierStmt->execute([$fvId]);
                            $freebieSupplierId = $siSupplierStmt->fetchColumn() ?: null;
                        }
                        if (!$freebieSupplierId) {
                            $freebieSupplierId = resolve_variant_supplier($conn, $fvId);
                        }
                        $freebieSupplierId = $freebieSupplierId ? (int) $freebieSupplierId : null;

                        if ($freebieSupplierId && $fQty > 0) {
                            $conn->prepare("
                                INSERT INTO supplier_inventory (Variant_ID, Supplier_ID, Quantity)
                                VALUES (?, ?, 0)
                                ON DUPLICATE KEY UPDATE
                                    Quantity = Quantity,
                                    Last_Updated = CURRENT_TIMESTAMP
                            ")->execute([$fvId, $freebieSupplierId]);

                            $conn->prepare("
                                UPDATE supplier_inventory
                                SET Quantity = GREATEST(0, Quantity - ?),
                                    Last_Updated = CURRENT_TIMESTAMP
                                WHERE Variant_ID = ? AND Supplier_ID = ?
                            ")->execute([$fQty, $fvId, $freebieSupplierId]);
                        }

                        $insItem->execute([$orderId, $fpId, $fvId, $fQty, $fPrice]);
                        $saleItemStmt->execute([$sale_id, $fvId, $fQty, $fPrice, $freebieSupplierId]);
                        $activityDetailsStmt->execute([$activity_id, $fvId, $fQty, $fPrevStock, $fNewStock, $fPrice]);
                    }
                }
            }
        }
    }

    $conn->prepare("UPDATE customer_orders SET Total_Amount = ? WHERE Order_ID = ?")->execute([$net_total, $orderId]);

    // Auto-deactivate a promo only when EVERY limited variant is exhausted
    // (a variant that hits its quota must not kill the promo for other variants)
    $conn->prepare("
        UPDATE promotions pr
        JOIN (
            SELECT pp.Promo_ID
            FROM promotion_products pp
            WHERE pp.Qty_Limit IS NOT NULL
            GROUP BY pp.Promo_ID
            HAVING COUNT(*) = SUM(CASE WHEN pp.Qty_Used >= pp.Qty_Limit THEN 1 ELSE 0 END)
        ) exhausted ON pr.Promo_ID = exhausted.Promo_ID
        SET pr.Is_Active = 0
        WHERE pr.Is_Active = 1
    ")->execute();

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

    // Clear purchased session items (Buy Now leaves the regular cart untouched)
    if ($isBuyNow) {
        unset($_SESSION['buy_now']);
    } elseif (!empty($selected_indices)) {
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

    if (!empty($_SESSION['customer_id'])) {
        store_save_customer_cart($conn, (int) $_SESSION['customer_id'], $_SESSION['cart']);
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
    $_SESSION['store_msg'] = 'We could not finalize your order. Please try again, and contact us if the problem continues.';
    header('Location: ' . ($isBuyNow ? $buyNowReturn : 'cart.php'));
    exit;
}
