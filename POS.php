<?php
session_start();
date_default_timezone_set('Asia/Manila');
if (empty($_SESSION['User_id'])) {
    header("Location: login.php");
    exit;
}


require_once "config.php";
require_once "includes/loyalty_helper.php";
$db = new Database();
$conn = $db->getConnection();
ensureSupplierInventoryTable($conn);

// Base path of the app derived from the running script, so image URLs work
// whether the site is served from the domain root (live) or a sub-folder
// such as /INVENTORY_SYSTEM/ (local XAMPP). e.g. "/POS.php" -> "" and
// "/INVENTORY_SYSTEM/POS.php" -> "/INVENTORY_SYSTEM".
if (!function_exists('pos_app_base_path')) {
    function pos_app_base_path()
    {
        static $base = null;
        if ($base !== null) {
            return $base;
        }
        $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        // dirname() can return a backslash on Windows; normalise before rtrim.
        $dir = rtrim(str_replace('\\', '/', dirname($script)), '/');
        $base = ($dir === '' || $dir === '/') ? '' : $dir;
        return $base;
    }
}

if (!function_exists('pos_default_product_image')) {
    function pos_default_product_image($productId = 0)
    {
        $defaults = ['nm1.jpg', 'nm2.jpg', 'nm3.jpg', 'ns1.jpg', 'ns2.jpg', 'shoecutout.png'];
        $idx = ((int) $productId > 0) ? ((int) $productId % count($defaults)) : 0;
        return pos_app_base_path() . '/IMAGES/' . $defaults[$idx];
    }
}

if (!function_exists('pos_resolve_product_image_url')) {
    function pos_resolve_product_image_url($candidate, $productId = 0)
    {
        $candidate = trim((string) ($candidate ?? ''));
        if ($candidate !== '') {
            // Old products stored a pasted full http/https link - use it as-is.
            if (filter_var($candidate, FILTER_VALIDATE_URL)) {
                return $candidate;
            }

            $base = pos_app_base_path();
            $relativePath = ltrim(str_replace('\\', '/', $candidate), '/');
            // Legacy rows still carry the old local folder prefix.
            if (strpos($relativePath, 'INVENTORY_SYSTEM/') === 0) {
                $relativePath = substr($relativePath, strlen('INVENTORY_SYSTEM/'));
            }

            // [server path to test, matching public URL]
            $lookup = [
                [__DIR__ . '/' . $relativePath, $base . '/' . $relativePath],
                [__DIR__ . '/store/' . $relativePath, $base . '/store/' . $relativePath],
                [__DIR__ . '/IMAGES/' . basename($relativePath), $base . '/IMAGES/' . basename($relativePath)],
            ];

            foreach ($lookup as $pair) {
                if (is_file($pair[0])) {
                    // Encode each segment so spaces / special characters in the
                    // file name survive as a valid URL.
                    return implode('/', array_map('rawurlencode', explode('/', $pair[1])));
                }
            }
        }
        return pos_default_product_image($productId);
    }
}

$Username = $_SESSION['Username'] ?? '';
$User_id = $_SESSION['User_id'];
$First_Name = $_SESSION['First_Name'] ?? '';
$Last_Name = $_SESSION['Last_Name'] ?? '';

// ── FIFO: Ensure sales_item has Supplier_ID column ──────────────────────
ensureSalesItemSupplierIdColumn($conn);

if (!function_exists('pos_resolve_variant_supplier')) {
    function pos_resolve_variant_supplier(PDO $conn, int $variantId): ?int
    {
        return resolve_variant_supplier($conn, $variantId);
    }
}

$audit_success = $_SESSION['audit_success'] ?? null;
$generic_success = $_SESSION['success_msg'] ?? null;
if ($audit_success || $generic_success) {
    unset($_SESSION['audit_success']);
    unset($_SESSION['success_msg']);
}

// Enforce Access
checkAccess(['ADMIN', 'CASHIER']);
$Role = $_SESSION['Role'];

$is_exchange = isset($_GET['exchange']) && $_GET['exchange'] == '1';
$exchange_item_id = $is_exchange ? $_GET['item_id'] : null;
$exchange_sale_id = $is_exchange ? (int) $_GET['sale_id'] : null;
$exchange_credit = $is_exchange ? (float) $_GET['credit'] : 0.00;
$exchange_orig_sku = $is_exchange ? $_GET['orig_sku'] : '';

// SOD Lock: Block sales if SOD is not completed for today
$sod_completed = isSODCompleted($conn);
$sod_missing = !$sod_completed;
$audit_lock_message = '';
$show_audit_lock = false;

// A new day cannot proceed while the Inventory Staff's previous EOD is missing.
try {
    if ($sod_missing) {
        // Find the single most recent SOD before today
        $latestPrevSodStmt = $conn->query("
            SELECT sod.Audit_Date, eod.Audit_ID AS EOD_ID, CONCAT(u.First_Name, ' ', u.Last_Name) AS Staff_Name
            FROM daily_audits sod
            LEFT JOIN daily_audits eod
                ON DATE(eod.Audit_Date) = DATE(sod.Audit_Date)
               AND eod.Audit_Type = 'EOD'
               AND eod.Status = 'APPROVED'
            LEFT JOIN users u ON u.User_ID = sod.Initiated_By
            WHERE sod.Audit_Type = 'SOD'
              AND sod.Status = 'APPROVED'
              AND DATE(sod.Audit_Date) < CURDATE()
            ORDER BY sod.Audit_Date DESC
            LIMIT 1
        ");
        $latestPrevSod = $latestPrevSodStmt->fetch(PDO::FETCH_ASSOC);

        if ($latestPrevSod && empty($latestPrevSod['EOD_ID'])) {
            $staffName = trim($latestPrevSod['Staff_Name'] ?? '') ?: 'Inventory Staff';
            $auditDate = date('F j, Y', strtotime($latestPrevSod['Audit_Date']));
            $audit_lock_message = "$staffName has not completed the End of Day (EOD) audit for $auditDate. Complete the pending EOD and today's Start of Day (SOD) before processing transactions.";
            $show_audit_lock = true;
        } else {
            $audit_lock_message = 'Inventory Staff has not completed today\'s Start of Day (SOD) audit. Complete the SOD before processing transactions.';
            $show_audit_lock = true;
        }
    } else {
        $show_audit_lock = false;
        $audit_lock_message = '';
    }
} catch (PDOException $e) {
    $audit_lock_message = $sod_missing ? 'Inventory Staff has not completed the required Start of Day (SOD) audit. Complete it before processing transactions.' : '';
    $show_audit_lock = $audit_lock_message !== '';
}

if ($show_audit_lock && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $_SESSION['pos_audit_lock_message'] = $audit_lock_message;
    $returnQuery = $_SERVER['QUERY_STRING'] ?? '';
    header('Location: POS.php' . ($returnQuery !== '' ? '?' . $returnQuery : ''));
    exit;
}

if (!empty($_SESSION['pos_audit_lock_message'])) {
    $audit_lock_message = $_SESSION['pos_audit_lock_message'];
    unset($_SESSION['pos_audit_lock_message']);
    $show_audit_lock = true;
}

$receipt_data = null;
$success_message = null;
$error_message = null;

// 1. Fetch Store Settings
$settings = $conn->query("SELECT * FROM settings WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
if (!$settings) {
    $settings = [
        'store_name' => 'KICKS ON THE SOUTH',
        'store_address' => 'South City',

        'receipt_header' => 'Premium Sneakers & Streetwear',
        'receipt_footer' => "NO REFUND • NO EXCHANGE\nThank you for shopping!"
    ];
}

// 2. Fetch Active Promotions (only variants that still have promo quota left)
$today = date('Y-m-d');
$promoQuery = $conn->prepare("
    SELECT p.*, GROUP_CONCAT(DISTINCT pp.Variant_ID) as Variant_IDs,
           GROUP_CONCAT(DISTINCT pv.Product_ID) as B1T1_Product_IDs
    FROM promotions p
    LEFT JOIN promotion_products pp ON p.Promo_ID = pp.Promo_ID
        AND (pp.Qty_Limit IS NULL OR pp.Qty_Used < pp.Qty_Limit)
    LEFT JOIN product_variants pv ON pp.Variant_ID = pv.Variant_ID
    WHERE p.Is_Active = 1 AND ? BETWEEN p.Start_Date AND p.End_Date
    GROUP BY p.Promo_ID
");
$promoQuery->execute([$today]);
$activePromos = $promoQuery->fetchAll(PDO::FETCH_ASSOC);

// ── Process sale completion ──
if (!empty($_POST['complete_sale'])) {
    if (!in_array($Role, ['CASHIER', 'ADMIN'])) {
        $error_message = "You are not authorized to process sales.";
    } else {
        try {
            try { $conn->exec("ALTER TABLE sales ADD COLUMN IF NOT EXISTS Points_Redeemed INT DEFAULT 0"); } catch (Exception $e) { }

            $conn->beginTransaction();

            // 1. Prepare transaction metadata
            $order_type = $_POST['order_type'];
            $sale_number = null;
            $activity_number_custom = generateActivityNumber($conn);
            $customer_id = null;

            $customer_id = !empty($_POST['customer_id']) ? (int) $_POST['customer_id'] : null;
            $customer_name = "Walk-in";
            $customer_address = "";
            $customer_contact = "";

            if (!$customer_id && !empty($_POST['customer_data'])) {
                $customerData = json_decode($_POST['customer_data'], true);
                if (!empty($customerData['first_name']) || !empty($customerData['fb_name'])) {
                    $custStmt = $conn->prepare("
                        INSERT INTO customer (First_Name, Last_Name, Gender, Email, Delivery_Address, FB_Name, Contact_Number, FB_Link)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    $custStmt->execute([
                        $customerData['first_name'] ?? null,
                        $customerData['last_name'] ?? null,
                        $customerData['gender'] ?? null,
                        $customerData['email'] ?? null,
                        $customerData['address'] ?? null,
                        $customerData['fb_name'] ?? null,
                        $customerData['contact'] ?? null,
                        $customerData['fb_link'] ?? null
                    ]);
                    $customer_id = $conn->lastInsertId();
                    $customer_name = trim(($customerData['first_name'] ?? '') . ' ' . ($customerData['last_name'] ?? ''));
                    if (empty($customer_name))
                        $customer_name = $customerData['fb_name'];
                    $customer_address = $customerData['address'] ?? '';
                    $customer_contact = $customerData['contact'] ?? '';
                }
            } elseif ($customer_id) {
                $custStmt = $conn->prepare("SELECT * FROM customer WHERE Customer_ID = ?");
                $custStmt->execute([$customer_id]);
                $c = $custStmt->fetch(PDO::FETCH_ASSOC);
                if ($c) {
                    $customer_name = trim(
                        trim((string) ($c['FB_Name'] ?? ''))
                        ?: trim((string) ($c['First_Name'] ?? '') . ' ' . trim((string) ($c['Last_Name'] ?? '')))
                        ?: trim((string) ($c['Full_Name'] ?? ''))
                        ?: 'Walk-in Customer'
                    );
                    $addrLookup = $conn->prepare("SELECT Full_Address, Contact_Number FROM customer_addresses WHERE Customer_ID = ? ORDER BY Is_Default DESC, Created_At DESC LIMIT 1");
                    $addrLookup->execute([$customer_id]);
                    $caRow = $addrLookup->fetch(PDO::FETCH_ASSOC);
                    $customer_address = $caRow['Full_Address'] ?? $c['Delivery_Address'] ?? '';
                    $customer_contact = $caRow['Contact_Number'] ?? $c['Contact_Number'] ?? '';

                    if (!empty($_POST['customer_data'])) {
                        $cData = json_decode($_POST['customer_data'], true);
                        $newEmail = trim($cData['email'] ?? '');
                        if ($newEmail !== '' && $newEmail !== trim((string) ($c['Email'] ?? ''))) {
                            $updEmail = $conn->prepare("UPDATE customer SET Email = ? WHERE Customer_ID = ?");
                            $updEmail->execute([$newEmail, (int) $customer_id]);
                        }
                    }
                }
            }

            $subtotal = (float) ($_POST['subtotal'] ?? 0); // GROSS (Subtotal in UI)
            $total = (float) ($_POST['total'] ?? 0);   // FINAL TOTAL
            $amount_paid = (float) $_POST['amount_paid'];
            $discount = (float) ($_POST['discount_value'] ?? 0);
            $discount_type = $_POST['discount_type'] ?? 'FIXED';
            $discount_amount = (float) ($_POST['discount_amount'] ?? 0); // Manual discount
            $promo_discount = (float) ($_POST['promo_discount'] ?? 0);  // Automatic promo discount
            $payment_method = $_POST['payment_method'];
            $reference_number = trim($_POST['reference_number'] ?? '');
            $pmUpper = strtoupper($payment_method);
            if ($pmUpper !== 'CASH' && empty($reference_number)) {
                throw new Exception("Reference Number is required for {$payment_method} transactions.");
            }

            // Parse exchange parameters from the request
            $is_exchange_post = !empty($_POST['is_exchange']) ? 1 : 0;
            $exchange_item_id_post = $is_exchange_post ? $_POST['exchange_item_id'] : null;
            $exchange_credit_post = $is_exchange_post ? (float) $_POST['exchange_credit'] : 0.00;
            $exchange_difference_post = $is_exchange_post ? (float) $_POST['exchange_difference'] : 0.00;

            // Loyalty points redemption — validated against the customer's available balance
            $loyalty_points_used = (int) ($_POST['loyalty_points'] ?? 0);
            if ($loyalty_points_used < 0) {
                $loyalty_points_used = 0;
            }
            if ($loyalty_points_used > 0) {
                if ($is_exchange_post) {
                    throw new Exception("Loyalty points cannot be redeemed on exchange transactions.");
                }
                if (!$customer_id) {
                    throw new Exception("Select a customer to redeem loyalty points.");
                }
                $lk = getCustomerLoyalty($customer_id, $conn);
                $available_points = (int) $lk['points'];
                if ($loyalty_points_used < 1) {
                    throw new Exception("Invalid loyalty points amount.");
                }
                if ($loyalty_points_used > $available_points) {
                    throw new Exception("Loyalty points exceed the customer's available balance ({$available_points} pts).");
                }
                $maxByTotal = (int) floor($total);
                if ($loyalty_points_used > $maxByTotal) {
                    $loyalty_points_used = $maxByTotal;
                }
                $total = max(0, $total - $loyalty_points_used);
            }

            $target_total_for_payment = $is_exchange_post ? max(0.0, $exchange_difference_post) : $total;

            if ($amount_paid < $target_total_for_payment - 0.01) {
                throw new Exception("Insufficient payment amount.");
            }

            if ($target_total_for_payment > 0) {
                // ── PH Currency Validation ──
                // Accept ONLY realistic amounts a customer would pay using Philippine currency:
                //   1. Exact amount (coins + bills combo)
                //   2. Rounded up to nearest ₱5, ₱10, ₱20, ₱50, ₱100, ₱200, ₱500, ₱1000
                //   3. Common bill multiples (₱100, ₱200, ₱500, ₱1000) × N that are >= target

                $allowed_amounts = [];
                $allowed_amounts[] = round((float) $target_total_for_payment, 2); // Exact amount always valid

                // Denomination roundings
                $denominations = [5, 10, 20, 50, 100, 200, 500, 1000];
                foreach ($denominations as $denom) {
                    $rounded = ceil($target_total_for_payment / $denom) * $denom;
                    if ($rounded >= $target_total_for_payment) {
                        $allowed_amounts[] = (float) $rounded;
                    }
                }

                // Common bill multiples above total
                $bill_denoms = [100, 200, 500, 1000];
                foreach ($bill_denoms as $bill) {
                    for ($m = 1; $m <= 20; $m++) {
                        $amt = $bill * $m;
                        if ($amt >= $target_total_for_payment && $amt <= $target_total_for_payment + 20000) {
                            $allowed_amounts[] = (float) $amt;
                        }
                    }
                }

                $allowed_amounts = array_unique($allowed_amounts);

                // Hard maximum: prevent absurd amounts
                $hard_max = max($target_total_for_payment * 5, $target_total_for_payment + 20000);
                if ($amount_paid > $hard_max + 0.01) {
                    throw new Exception("Payment amount too large. Maximum accepted: ₱" . number_format($hard_max, 2));
                }

                $is_valid_denomination = false;
                foreach ($allowed_amounts as $a) {
                    if (abs($a - $amount_paid) < 0.01) {
                        $is_valid_denomination = true;
                        break;
                    }
                }

                if (!$is_valid_denomination) {
                    throw new Exception("Invalid payment amount. ₱" . number_format($amount_paid, 2) . " is not a valid Philippine cash denomination. Please use the suggested amounts.");
                }
            } else {
                // If even exchange or refund, amount_paid must be 0
                if (abs($amount_paid) > 0.01) {
                    throw new Exception("Amount paid must be 0.00 for even exchanges or refunds.");
                }
            }

            $is_online = ($order_type === 'online') ? 'Yes' : 'No';

            $cartItems = json_decode($_POST['cart_data'], true);
            if (!is_array($cartItems) || count($cartItems) === 0) {
                throw new Exception("Invalid or empty cart data.");
            }

            // Exchanges do not receive freebie socks
            if ($is_exchange_post) {
                $cartItems = array_values(array_filter($cartItems, function ($item) {
                    return empty($item['is_freebie']);
                }));
                if (count($cartItems) === 0) {
                    throw new Exception("Exchange cart contains no replacement items.");
                }
            }

            // Validate stock before inserting
            foreach ($cartItems as $item) {
                $stockCheck = $conn->prepare("SELECT Quantity_In_Stock FROM inventory WHERE Variant_ID = ?");
                $stockCheck->execute([$item['variant_id']]);
                $available = (int) $stockCheck->fetchColumn();
                if ($available < (int) $item['quantity']) {
                    throw new Exception("Insufficient stock for item: " . htmlspecialchars($item['name']));
                }
            }

            // Online orders start as PENDING until delivered; walk-in are COMPLETED immediately
            $sale_status = ($order_type === 'online') ? 'PENDING' : 'COMPLETED';
            $change_amount = $is_exchange_post
                ? ($amount_paid - max(0.0, $exchange_difference_post))
                : ($amount_paid - $total);

            $sale_id = null;
            if (!$is_exchange_post) {
                $today_format = date('Ymd'); // YYYYMMDD format
                // Global sequential counter — does NOT reset per day
                $globalMaxStmt = $conn->query("
                    SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(Transaction_Number, '-', -1) AS UNSIGNED)), 0)
                    FROM sales
                    WHERE Transaction_Number REGEXP '^TRANS-[0-9]{8}-[0-9]+$'
                ");
                $globalMax = (int) $globalMaxStmt->fetchColumn();
                $nextNum = $globalMax + 1;
                // Format: TRANS-YYYYMMDD-XXXX (e.g., TRANS-20260728-0009)
                $sale_number = 'TRANS-' . $today_format . '-' . str_pad($nextNum, 4, '0', STR_PAD_LEFT);

                $saleStmt = $conn->prepare("
                    INSERT INTO sales 
                    (Transaction_Number, Customer_ID, User_ID, Subtotal, Total, Amount_Paid, Discount, Discount_Type, Discount_Amount, Promo_Discount, is_Online, Payment_Method, Reference_Number, Status, Handled_By, Handled_Date, Points_Redeemed)
                    VALUES 
                    (:sale_number, :customer_id, :user_id, :subtotal, :total, :amount_paid, :discount, :discount_type, :discount_amount, :promo_discount, :is_online, :payment_method, :reference_number, :sale_status, :handled_by, NOW(), :points_redeemed)
                ");
                $saleStmt->bindParam(':sale_number', $sale_number);
                $saleStmt->bindParam(':customer_id', $customer_id);
                $saleStmt->bindParam(':user_id', $User_id);
                $saleStmt->bindParam(':subtotal', $subtotal);
                $saleStmt->bindParam(':total', $total);
                $saleStmt->bindParam(':amount_paid', $amount_paid);
                $saleStmt->bindParam(':discount', $discount);
                $saleStmt->bindParam(':discount_type', $discount_type);
                $saleStmt->bindParam(':discount_amount', $discount_amount);
                $saleStmt->bindParam(':promo_discount', $promo_discount);
                $saleStmt->bindParam(':is_online', $is_online);
                $saleStmt->bindParam(':payment_method', $payment_method);
                $saleStmt->bindParam(':reference_number', $reference_number);
                $saleStmt->bindParam(':sale_status', $sale_status);
                $saleStmt->bindParam(':handled_by', $User_id);
                $saleStmt->bindValue(':points_redeemed', $loyalty_points_used, PDO::PARAM_INT);
                $saleStmt->execute();
                $sale_id = $conn->lastInsertId();
            }

            // If it's an exchange, update the original returned item(s) to 'EXCHANGED' status in sales_item
            if ($is_exchange_post && $exchange_item_id_post) {
                $item_ids = array_filter(array_map('intval', explode(',', $exchange_item_id_post)));
                $updateItemStmt = $conn->prepare("UPDATE sales_item SET Status = 'EXCHANGED', Exchange_Date = NOW() WHERE Item_ID = ?");
                foreach ($item_ids as $id) {
                    $updateItemStmt->execute([$id]);
                }
            }

            // Insert transaction
            $Activity_Type = $is_exchange_post ? 'EXCHANGE' : 'SALE';
            $activity_status = $is_exchange_post ? 'COMPLETED' : $sale_status;
            $original_sale_id = null;
            $original_sale_number = null;
            if ($is_exchange_post) {
                $item_ids = array_filter(array_map('intval', explode(',', $exchange_item_id_post ?: '')));
                $first_item_id = $item_ids[0] ?? null;
                if ($first_item_id) {
                    $originItemStmt = $conn->prepare("SELECT Sale_ID FROM sales_item WHERE Item_ID = ? LIMIT 1");
                    $originItemStmt->execute([$first_item_id]);
                    $original_sale_id = (int) $originItemStmt->fetchColumn();
                    if ($original_sale_id) {
                        $originalSaleStmt = $conn->prepare("SELECT Transaction_Number FROM sales WHERE Sale_ID = ? LIMIT 1");
                        $originalSaleStmt->execute([$original_sale_id]);
                        $original_sale_number = $originalSaleStmt->fetchColumn();

                        // Mark original sale status as EXCHANGED
                        $conn->prepare("UPDATE sales SET Status = 'EXCHANGED' WHERE Sale_ID = ?")->execute([$original_sale_id]);
                    }
                }
            }
            $activity_reference_id = $is_exchange_post ? $original_sale_id : $sale_id;
            $activity_notes = $is_exchange_post ? json_encode([
                'exchange_credit' => $exchange_credit_post,
                'exchange_difference' => $exchange_difference_post,
                'payment_method' => $payment_method,
                'amount_paid' => $amount_paid,
                'change_amount' => $change_amount,
                'reference_number' => $reference_number,
                'customer_id' => $customer_id,
                'customer_name' => $customer_name,
                'customer_address' => $customer_address,
                'customer_contact' => $customer_contact
            ], JSON_UNESCAPED_UNICODE) : null;

            // Persist exchange metadata into dedicated activity columns as well as notes
            $act_is_exchange = $is_exchange_post ? 1 : 0;
            $act_exchange_item_id = $first_item_id ?? null;
            $act_exchange_credit = $exchange_credit_post;
            $act_exchange_difference = $exchange_difference_post;

            $tranStmt = $conn->prepare("
                INSERT INTO activity
                (Activity_Type, Activity_Number, is_Online, Processed_By, Customer_ID, Status, Reference_ID, Notes, Is_Exchange, Exchange_Item_ID, Exchange_Credit, Exchange_Difference, Received_By)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)
            ");
            $tranStmt->execute([
                $Activity_Type,
                $activity_number_custom,
                $is_online,
                $User_id,
                $customer_id,
                $activity_status,
                $activity_reference_id,
                $activity_notes,
                $act_is_exchange,
                $act_exchange_item_id,
                $act_exchange_credit,
                $act_exchange_difference
            ]);
            $Activity_ID = $conn->lastInsertId();

            $stockStmt = $conn->prepare("
                UPDATE inventory 
                SET Quantity_In_Stock = Quantity_In_Stock - ?
                WHERE Variant_ID = ?
            ");
            $tranDetailsStmt = $conn->prepare("
                INSERT INTO activity_details
                (Activity_ID, Variant_ID, Quantity, Previous_Stock, New_Stock, Unit_Price)
                VALUES (?, ?, ?, ?, ?, ?)
            ");

            if (!$is_exchange_post) {
                $itemStmt = $conn->prepare("
                    INSERT INTO sales_item (Sale_ID, Variant_ID, Quantity, Price, Status, Supplier_ID)
                    VALUES (?, ?, ?, ?, 'SOLD', ?)
                ");
            }

            $promo_lines = [];
            $cartVariantIds = array_values(array_unique(array_filter(array_map(
                static function ($saleItem) {
                    return (int) ($saleItem['variant_id'] ?? 0);
                },
                $cartItems
            ))));
            $cartProductIds = [];
            if (!empty($cartVariantIds)) {
                $variantPlaceholders = implode(',', array_fill(0, count($cartVariantIds), '?'));
                $productLookup = $conn->prepare("SELECT Variant_ID, Product_ID FROM product_variants WHERE Variant_ID IN ($variantPlaceholders)");
                $productLookup->execute($cartVariantIds);
                foreach ($productLookup->fetchAll(PDO::FETCH_ASSOC) as $variantRow) {
                    $cartProductIds[(int) $variantRow['Variant_ID']] = (int) $variantRow['Product_ID'];
                }
            }

            $promoForCartItems = [];
            $b1t1Groups = [];
            foreach ($cartItems as $cartItemIndex => $cartItem) {
                $variantId = (int) ($cartItem['variant_id'] ?? 0);
                $productId = $cartProductIds[$variantId] ?? 0;
                foreach ($activePromos as $promo) {
                    $promoType = strtoupper((string) ($promo['Discount_Type'] ?? ''));
                    if ($promoType === 'B1T1') {
                        $promoProductIds = array_filter(array_map('trim', explode(',', $promo['B1T1_Product_IDs'] ?? '')));
                        $matchesPromo = $productId > 0 && in_array((string) $productId, $promoProductIds, true);
                    } else {
                        $promoVariantIds = array_filter(array_map('trim', explode(',', $promo['Variant_IDs'] ?? '')));
                        $matchesPromo = in_array((string) $variantId, $promoVariantIds, true);
                    }

                    if (!$matchesPromo) {
                        continue;
                    }

                    $promoForCartItems[$cartItemIndex] = $promo;
                    if ($promoType === 'B1T1') {
                        $groupKey = (int) $promo['Promo_ID'] . '_' . $productId;
                        if (!isset($b1t1Groups[$groupKey])) {
                            $b1t1Groups[$groupKey] = ['quantity' => 0, 'item_indexes' => []];
                        }
                        $b1t1Groups[$groupKey]['quantity'] += (int) ($cartItem['quantity'] ?? 0);
                        $b1t1Groups[$groupKey]['item_indexes'][] = $cartItemIndex;
                    }
                    break;
                }
            }

            $b1t1ItemDetails = [];
            foreach ($b1t1Groups as $group) {
                $remainingFreeQty = intdiv($group['quantity'], 2);
                foreach ($group['item_indexes'] as $cartItemIndex) {
                    $itemQty = (int) ($cartItems[$cartItemIndex]['quantity'] ?? 0);
                    $freeQty = min($remainingFreeQty, $itemQty);
                    $b1t1ItemDetails[$cartItemIndex] = [
                        'free_qty' => $freeQty,
                        'discount' => $freeQty * (float) ($cartItems[$cartItemIndex]['price'] ?? 0),
                    ];
                    $remainingFreeQty -= $freeQty;
                }
            }

            foreach ($cartItems as $cartItemIndex => &$item) {
                $prev_stock_stmt = $conn->prepare("SELECT Quantity_In_Stock FROM inventory WHERE Variant_ID = ?");
                $prev_stock_stmt->execute([$item['variant_id']]);
                $prev_stock = (int) $prev_stock_stmt->fetchColumn();
                $new_stock = $prev_stock - (int) $item['quantity'];

                if ($new_stock < 0) {
                    throw new Exception("Insufficient stock for item: " . htmlspecialchars($item['name']));
                }

                $soldSupplierId = pos_resolve_variant_supplier($conn, (int) $item['variant_id']);
                if (!$is_exchange_post) {
                    $itemStmt->execute([$sale_id, $item['variant_id'], $item['quantity'], $item['price'], $soldSupplierId]);
                }

                $stockStmt->execute([$item['quantity'], $item['variant_id']]);
                if ($stockStmt->rowCount() !== 1) {
                    throw new Exception("Failed to update stock for item: " . htmlspecialchars($item['name']));
                }

                // Keep supplier inventory ledger synchronized with every stock deduction.
                // Ensure the row exists before decrementing, or the stock will appear stuck.
                if (!empty($soldSupplierId) && (int) $item['quantity'] > 0) {
                    $conn->prepare("
                        INSERT INTO supplier_inventory (Variant_ID, Supplier_ID, Quantity)
                        VALUES (?, ?, 0)
                        ON DUPLICATE KEY UPDATE
                            Quantity = Quantity,
                            Last_Updated = CURRENT_TIMESTAMP
                    ")->execute([$item['variant_id'], (int) $soldSupplierId]);

                    $conn->prepare("
                        UPDATE supplier_inventory
                        SET Quantity = GREATEST(0, Quantity - ?),
                            Last_Updated = CURRENT_TIMESTAMP
                        WHERE Variant_ID = ? AND Supplier_ID = ?
                    ")->execute([(int) $item['quantity'], $item['variant_id'], (int) $soldSupplierId]);
                }

                $tranDetailsStmt->execute([$Activity_ID, $item['variant_id'], $item['quantity'], $prev_stock, $new_stock, $item['price']]);

                $item['promo_name'] = null;
                $item['promo_type'] = null;
                $item['promo_free_qty'] = 0;
                $matchedPromo = $promoForCartItems[$cartItemIndex] ?? null;
                if ($matchedPromo) {
                    $item['promo_name'] = $matchedPromo['Promo_Name'];
                    $item['promo_type'] = strtoupper((string) ($matchedPromo['Discount_Type'] ?? ''));
                    $item['promo_free_qty'] = (int) ($b1t1ItemDetails[$cartItemIndex]['free_qty'] ?? 0);
                    $promoId = (int) $matchedPromo['Promo_ID'];
                    $qty = (int) $item['quantity'];
                    $unitPrice = (float) $item['price'];
                    $amount = 0.0;
                    if ($item['promo_type'] === 'PERCENTAGE') {
                        $amount = ($unitPrice * $qty) * ((float) ($matchedPromo['Discount_Value'] ?? 0) / 100.0);
                    } elseif ($item['promo_type'] === 'FIXED') {
                        $amount = (float) ($matchedPromo['Discount_Value'] ?? 0) * $qty;
                    } elseif ($item['promo_type'] === 'B1T1') {
                        $amount = (float) ($b1t1ItemDetails[$cartItemIndex]['discount'] ?? 0);
                    }

                    if ($amount > 0) {
                        if (!isset($promo_lines[$promoId])) {
                            $promo_lines[$promoId] = [
                                'promo_id' => $promoId,
                                'promo_name' => (string) $matchedPromo['Promo_Name'],
                                'promo_type' => $item['promo_type'],
                                'discount' => 0.0,
                                'free_qty' => 0,
                            ];
                        }
                        $promo_lines[$promoId]['discount'] += $amount;
                        if ($item['promo_type'] === 'B1T1') {
                            $promo_lines[$promoId]['free_qty'] += (int) ($b1t1ItemDetails[$cartItemIndex]['free_qty'] ?? 0);
                        }
                    }
                }

// Promo quota consumption: B1T1 quota counts PAIRS (the promo quantity
                    // entered at creation is the number of Buy 1 Take 1 transactions,
                    // each consuming 2 stock units). All other promos count units.
                    $promoIncrement = ($item['promo_type'] === 'B1T1')
                        ? (int) ($b1t1ItemDetails[$cartItemIndex]['free_qty'] ?? 0)
                        : (int) $item['quantity'];

                    $conn->prepare("
                    UPDATE promotion_products pp
                    JOIN promotions pr ON pp.Promo_ID = pr.Promo_ID
                    SET pp.Qty_Used = LEAST(pp.Qty_Used + ?, pp.Qty_Limit)
                    WHERE pp.Variant_ID = ?
                      AND pr.Is_Active = 1
                      AND pp.Qty_Limit IS NOT NULL
                ")->execute([$promoIncrement, $item['variant_id']]);
            }
            unset($item);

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

            $conn->commit();

            if (!$is_exchange_post && $is_online === 'No' && !empty($customer_id)) {
                try {
                    $notification_message = "Your walk-in purchase #{$sale_number} is complete.";
                    if ($loyalty_points_used > 0) {
                        $notification_message .= " You redeemed {$loyalty_points_used} loyalty points (₱" . number_format($loyalty_points_used, 2) . ').';
                    } else {
                        $notification_message .= ' Thank you for shopping with us.';
                    }

                    $notificationStmt = $conn->prepare("INSERT INTO notifications (User_ID, Target_Role, Type, Message, Link) VALUES (?, 'CUSTOMER', 'ORDER_UPDATE', ?, 'notifications.php')");
                    $notificationStmt->execute([(int) $customer_id, $notification_message]);
                } catch (Throwable $notificationError) {
                    error_log('POS walk-in customer notification failed: ' . $notificationError->getMessage());
                }
            }

            $returned_items = [];
            $replacement_items = $cartItems;

            if ($is_exchange_post) {
                if ($original_sale_id) {
                    $returnedItemsStmt = $conn->prepare(" 
                        SELECT si.Quantity, si.Price, si.Subtotal,
                               p.Product_Name, p.Brand, pv.SKU,
                               sz.Size, sz.Size_Unit, col.Color_Name
                        FROM sales_item si
                        JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
                        JOIN products p ON pv.Product_ID = p.Product_ID
                        LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
                        LEFT JOIN colors col ON pv.Color_ID = col.Color_ID
                        WHERE si.Sale_ID = ? AND si.Status = 'EXCHANGED'
                        ORDER BY si.Item_ID ASC
                    ");
                    $returnedItemsStmt->execute([$original_sale_id]);
                    $returned_items = $returnedItemsStmt->fetchAll(PDO::FETCH_ASSOC);
                }
            }

            // Clear the saved cart session since checkout was successful
            try {
                $clearStmt = $conn->prepare("DELETE FROM pos_cart_sessions WHERE user_id = ?");
                $clearStmt->execute([$User_id]);
            } catch (PDOException $e) {
                // Ignore error if table doesn't exist yet
            }

            $order_label = ($is_online === 'Yes') ? "Online Order" : "Walk-in";
            if ($is_exchange_post) {
                $success_message = "Exchange completed successfully! Receipt #: {$activity_number_custom}";
            } else {
                $success_message = ($order_type === 'online')
                    ? "Online order created! Transaction #: {$sale_number} — now visible in Order Tracking."
                    : "Sale completed! Transaction #: {$sale_number} ({$order_label})";
            }

            // Build receipt data
            $receipt_data = [
                'sale_number' => $is_exchange_post ? $activity_number_custom : $sale_number,
                'date' => date('Y-m-d H:i:s'),
                'Activity_Type' => $is_exchange_post ? 'EXCHANGE' : $order_label,
                'items' => $cartItems,
                'subtotal' => $subtotal, // Gross total (Subtotal)
                'total' => $total,   // Final amount
                'discount_amount' => $discount_amount, // Manual
                'promo_discount' => $promo_discount, // Promo
                'promo_lines' => array_values($promo_lines), // Per-promo breakdown for receipt
                'discount_type' => $discount_type,
                'discount_value' => $discount,
                'change' => $change_amount,
                'amount_paid' => $amount_paid,
                'payment_method' => $payment_method,
                'reference_number' => $reference_number,
                'cashier' => $First_Name . ' ' . $Last_Name,
                'customer_name' => $customer_name,
                'customer_address' => $customer_address,
                'customer_contact' => $customer_contact,
                'loyalty_points' => $loyalty_points_used,
                'is_exchange' => $is_exchange_post,
                'original_sale_number' => $original_sale_number,
                'returned_items' => $returned_items,
                'replacement_items' => $replacement_items,
                'exchange_credit' => $exchange_credit_post,
                'exchange_difference' => $exchange_difference_post
            ];

        } catch (Exception $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            $error_message = "Transaction failed: " . $e->getMessage();
        }
    }
}

// ── Get products ──
$products = [];
try {
    $productsSql = "
        SELECT 
            p.Product_ID, p.Brand, p.Product_Name, p.Selling_Price, p.Code_Name as SKU,
            COALESCE(vimg.variant_image, NULLIF(p.Image_Path, '')) AS Image_Path,
            p.Category_ID, c.Category_Name,
            SUM(i.Quantity_In_Stock) as Total_Stock,
            GROUP_CONCAT(DISTINCT s.Size SEPARATOR ', ') as Sizes,
            GROUP_CONCAT(DISTINCT pv.Barcode SEPARATOR ', ') as Barcodes
        FROM products p
        INNER JOIN product_variants pv ON p.Product_ID = pv.Product_ID
        INNER JOIN inventory i ON pv.Variant_ID = i.Variant_ID
        LEFT JOIN sizes s ON pv.Size_ID = s.Size_ID
        LEFT JOIN category c ON p.Category_ID = c.Category_ID
        LEFT JOIN (
            SELECT pv2.Product_ID, pv2.Image AS variant_image
            FROM product_variants pv2
            JOIN (
                SELECT Product_ID, MIN(Variant_ID) AS Variant_ID
                FROM product_variants
                WHERE Image IS NOT NULL AND Image != ''
                GROUP BY Product_ID
            ) first_vimg ON first_vimg.Variant_ID = pv2.Variant_ID
        ) vimg ON vimg.Product_ID = p.Product_ID
        WHERE p.Status = 'ACTIVE'
          AND (c.Category_Name IS NULL OR LOWER(TRIM(c.Category_Name)) <> 'sock-freebies')
        GROUP BY p.Product_ID
        HAVING Total_Stock > 0
        ORDER BY p.Brand, p.Product_Name
    ";
    $products = $conn->query($productsSql)->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $products = [];
}

// ── Get variants ──
$variantsData = [];
try {
    $variantsStmt = $conn->query("
        SELECT 
            pv.Variant_ID, pv.Product_ID, pv.Barcode,
            s.Size, s.Size_Unit, co.Color_Name,
            COALESCE(NULLIF(pv.Image, ''), NULLIF(p.Image_Path, '')) AS Image_Path,
            IFNULL(i.Quantity_In_Stock, 0) as Quantity_In_Stock,
            p.Selling_Price, p.Category_ID, c.Category_Name
        FROM product_variants pv
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
        LEFT JOIN sizes s ON pv.Size_ID = s.Size_ID
        LEFT JOIN colors co ON pv.Color_ID = co.Color_ID
        LEFT JOIN category c ON p.Category_ID = c.Category_ID
    ");
    $variantsData = $variantsStmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($variantsData as &$v) {
        $v['Image_Path'] = pos_resolve_product_image_url($v['Image_Path'] ?? '', $v['Product_ID'] ?? 0);
    }
    unset($v);
} catch (PDOException $e) {
    $variantsData = [];
}

// ── Get categories ──
$categories = [];
try {
    $categories = $conn->query("
        SELECT Category_ID, Category_Name
        FROM category
        WHERE LOWER(TRIM(Category_Name)) <> 'sock-freebies'
        ORDER BY Category_Name
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $categories = [];
}

// ── Get Freebies (Socks with price 0) ──
$freebies = [];
try {
    // Get free socks variants with available stock
    $freeStmt = $conn->query("
        SELECT 
            pv.Variant_ID, pv.Product_ID,
            p.Product_Name, p.Brand,
            s.Size, s.Size_Unit, co.Color_Name,
            COALESCE(NULLIF(pv.Image, ''), NULLIF(p.Image_Path, '')) AS Image_Path,
            IFNULL(i.Quantity_In_Stock, 0) as Stock,
            c.Category_ID, c.Category_Name
        FROM product_variants pv
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        INNER JOIN category c ON p.Category_ID = c.Category_ID
        LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
        LEFT JOIN sizes s ON pv.Size_ID = s.Size_ID
        LEFT JOIN colors co ON pv.Color_ID = co.Color_ID
        WHERE (c.Category_Name = 'Sock-Freebies' OR c.Category_ID = 6 OR (c.Category_Name = 'Socks' AND p.Selling_Price = 0))
        AND p.Status = 'ACTIVE' AND i.Quantity_In_Stock > 0
        ORDER BY RAND()
        LIMIT 1
    ");
    $freebies = $freeStmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($freebies as &$f) {
        $f['Image_Path'] = pos_resolve_product_image_url($f['Image_Path'] ?? '', $f['Product_ID'] ?? 0);
    }
    unset($f);
} catch (PDOException $e) {
    $freebies = [];
}

// ── POS Payment Methods (only Cash, GCash, UnionBank, PayMaya) ──
$payment_methods = ['CASH', 'GCASH', 'UNIONBANK', 'PayMaya'];
$payment_method_labels = [
    'CASH' => 'Cash',
    'GCASH' => 'GCash',
    'UNIONBANK' => 'UnionBank',
    'PayMaya' => 'PayMaya'
];

// ── Get Saved Cart Session ──
$saved_cart_session = null;
try {
    $sessionStmt = $conn->prepare("SELECT * FROM pos_cart_sessions WHERE user_id = ?");
    $sessionStmt->execute([$User_id]);
    $saved_cart_session = $sessionStmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    // Ignore error if table doesn't exist yet
}

$all_pos_orders = [];
$online_orders_active = [];
$online_orders_history = [];
try {
    ensureHandledDateColumns($conn);
    $ordersSql = "
        SELECT 
            s.*,
            COALESCE(co.Proof_Of_Payment, s.Reference_Number) AS Proof_Of_Payment,
            c.Customer_ID, c.First_Name, c.Last_Name, c.FB_Name,
            COALESCE(ca.Contact_Number, co.Delivery_Phone, c.Contact_Number) AS Contact_Number,
            COALESCE(ca.Full_Address, co.Delivery_Address, c.Delivery_Address) AS Delivery_Address
        FROM sales s
        LEFT JOIN customer_orders co ON co.Transaction_Number = s.Transaction_Number
        LEFT JOIN customer c ON s.Customer_ID = c.Customer_ID
        LEFT JOIN activity act ON (act.Activity_Number = s.Transaction_Number AND act.Activity_Type = 'SALE')
        LEFT JOIN customer_addresses ca ON act.Customer_address_ID = ca.Address_ID
        WHERE s.is_Online = 'Yes'
        /*
          Most-recent action first: a row must move to the top the moment its
          status changes, regardless of when the order was originally placed.

          sales.Handled_Date alone is not a reliable action timestamp - assigning
          a rider (pos_rider_assignment.php) writes customer_orders.Handled_Date
          and activity.Transaction_Date with NOW() but leaves sales.Handled_Date
          stale, so that update never lifted the row. Take the latest of every
          action timestamp instead. Each source falls back to the order's own
          date, so a never-actioned order still sorts by when it was placed.
          Sale_ID is a final tiebreaker to keep the ordering stable.
        */
        ORDER BY GREATEST(
            COALESCE(s.Handled_Date, s.Sale_Date),
            COALESCE(co.Handled_Date, s.Sale_Date),
            COALESCE(act.Transaction_Date, s.Sale_Date)
        ) DESC,
        s.Sale_Date DESC,
        s.Sale_ID DESC
    ";
    $all_pos_orders = $conn->query($ordersSql)->fetchAll(PDO::FETCH_ASSOC);

    // History tab: Completed, Delivered, and Cancelled orders
    $history_statuses = ['DELIVERED', 'Delivered', 'CANCELLED', 'Cancelled', 'COMPLETED', 'Completed', 'VOIDED'];
    foreach ($all_pos_orders as $order) {
        if (in_array($order['Status'], $history_statuses)) {
            $online_orders_history[] = $order;
        } else {
            $online_orders_active[] = $order;
        }
    }
} catch (PDOException $e) {
}
$pending_orders = count($online_orders_active);

// ── Get Customer Reviews ──
$customer_reviews = [];
try {
    $reviewsSql = "
        SELECT 
            pr.Review_ID, pr.Rating, pr.Comment, pr.Created_At, pr.Image_Paths,
            s.Transaction_Number, s.Sale_ID,
            COALESCE(NULLIF(TRIM(c.FB_Name), ''), NULLIF(TRIM(CONCAT_WS(' ', c.First_Name, c.Last_Name)), ''), 'Anonymous') AS Customer_Name,
            p.Product_Name, p.Brand, pv.SKU
        FROM product_reviews pr
        JOIN sales s ON pr.Sale_ID = s.Sale_ID
        LEFT JOIN customer c ON pr.Customer_ID = c.Customer_ID
        JOIN product_variants pv ON pr.Variant_ID = pv.Variant_ID
        JOIN products p ON pr.Product_ID = p.Product_ID
        WHERE pr.Is_Active = 1
        ORDER BY pr.Created_At DESC
    ";
    $customer_reviews = $conn->query($reviewsSql)->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $customer_reviews = [];
}

$total_reviews = count($customer_reviews);
$avg_rating = $total_reviews > 0
    ? array_sum(array_column($customer_reviews, 'Rating')) / $total_reviews
    : 0;


?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>POS — Point of Sale | Kicks on the South</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="style.css?v=<?php echo time(); ?>">
    <style>
        .product-img-v2 {
            object-fit: contain !important;
            width: 100% !important;
            height: 100% !important;
        }
        
        /* Thermal receipt: 58mm roll / 48mm printable / max 3276mm long.
           Every rule is scoped to #receipt-print so it overrides the print
           defaults in style.css without modifying that file. */
        body:has(#receipt-print) {
            width: 58mm !important;
        }

        #receipt-print {
            width: 58mm !important;
            max-width: 58mm !important;
            max-height: 3276mm !important;
            margin: 0 auto !important;
            padding: 4mm 5mm 12mm !important;
            box-sizing: border-box !important;
            background: #fff !important;
            font-family: 'Courier New', 'DejaVu Sans Mono', Consolas, monospace !important;
            font-size: 9.5px !important;
            line-height: 1.35 !important;
            color: #000 !important;
            overflow-wrap: break-word !important;
            word-break: normal !important;
        }

        #receipt-print * {
            font-weight: normal !important;
            font-style: normal !important;
            letter-spacing: normal !important;
            text-decoration: none !important;
            text-shadow: none !important;
            box-shadow: none !important;
            background: transparent !important;
            color: #000 !important;
            text-align: left !important;
        }

        #receipt-print .rx-head {
            text-align: center !important;
            margin: 0 0 1.5mm;
        }

        #receipt-print .rx-store-name {
            text-align: center !important;
            font-size: 12.5px !important;
            font-weight: 700 !important;
            letter-spacing: 0.5px !important;
            text-transform: uppercase;
            line-height: 1.2;
            margin: 0 0 0.8mm;
            word-break: break-word;
        }

        #receipt-print .rx-tagline {
            text-align: center !important;
            font-size: 8.5px !important;
            line-height: 1.3;
            margin: 0;
            word-break: break-word;
        }

        #receipt-print .rx-store-line {
            text-align: center !important;
            font-size: 8.5px !important;
            line-height: 1.3;
            margin: 0.3mm 0 0;
            word-break: break-word;
        }

        #receipt-print .rx-doc-type {
            text-align: center !important;
            font-size: 9px !important;
            font-weight: 700 !important;
            letter-spacing: 0.6px !important;
            text-transform: uppercase;
            margin: 1.2mm 0 0;
        }

        #receipt-print .rx-rule {
            border-top: 1px solid #000 !important;
            margin: 1.5mm 0;
        }

        #receipt-print .rx-rule-dash {
            border-top: 1px dashed #000 !important;
            margin: 1.2mm 0;
        }

        #receipt-print .rx-section {
            text-align: center !important;
            font-size: 8.5px !important;
            font-weight: 700 !important;
            letter-spacing: 0.8px !important;
            text-transform: uppercase;
            margin: 0 0 1mm;
        }

        #receipt-print .rx-kv {
            display: flex !important;
            flex-wrap: wrap !important;
            align-items: baseline !important;
            justify-content: space-between !important;
            gap: 0 1.5mm !important;
            width: 100% !important;
            margin: 0;
            font-size: 9.5px !important;
            line-height: 1.3;
        }

        #receipt-print .rx-k {
            flex: 0 1 auto;
            min-width: 0;
            white-space: normal;
            word-break: normal;
            overflow-wrap: break-word;
        }

        #receipt-print .rx-v {
            margin-left: auto;
            text-align: right !important;
            white-space: normal;
            word-break: normal !important;
            overflow-wrap: break-word;
            max-width: 100%;
        }

        #receipt-print .rx-kv .rx-k {
            font-size: 9px !important;
        }

        #receipt-print .rx-item {
            margin: 0 0 1.8mm;
        }

        #receipt-print .rx-item:last-child {
            margin-bottom: 0;
        }

        #receipt-print .rx-item-name {
            font-size: 9.5px !important;
            font-weight: 700 !important;
            line-height: 1.25;
            word-break: break-word;
        }

        #receipt-print .rx-item-variant {
            font-size: 8.5px !important;
            line-height: 1.25;
            margin-top: 0.2mm;
            word-break: break-word;
        }

        #receipt-print .rx-item-note {
            font-size: 8px !important;
            line-height: 1.2;
            margin-top: 0.3mm;
            word-break: break-word;
        }

        #receipt-print .rx-item-line {
            display: flex !important;
            align-items: baseline !important;
            justify-content: space-between !important;
            gap: 1.5mm !important;
            width: 100% !important;
            margin-top: 0.5mm;
            font-size: 9.5px !important;
            line-height: 1.25;
        }

        #receipt-print .rx-item-line .rx-k {
            font-size: 9.5px !important;
        }

        #receipt-print .rx-item-line .rx-v {
            font-weight: 700 !important;
        }

        #receipt-print .rx-freebie-tag {
            text-align: center !important;
            font-size: 8px !important;
            font-weight: 700 !important;
            letter-spacing: 0.6px !important;
            text-transform: uppercase;
            margin: 1.2mm 0 1mm;
        }

        #receipt-print .rx-total-row {
            line-height: 1.35;
        }

        #receipt-print .rx-grand {
            font-size: 11.5px !important;
            font-weight: 700 !important;
            letter-spacing: 0.3px !important;
        }

        #receipt-print .rx-grand .rx-k {
            font-size: 11.5px !important;
            text-transform: uppercase;
        }

        #receipt-print .rx-grand .rx-v {
              font-size: 12px !important;
        }

        #receipt-print .rx-foot {
              padding: 10px 14px;
            font-size: 8.5px !important;
            line-height: 1.35;
        }

        #receipt-print .rx-thanks {
            text-align: center !important;
            font-size: 9.5px !important;
            font-weight: 700 !important;
            margin: 1.5mm 0 0;
        }

        #receipt-print .rx-notice {
            text-align: center !important;
            font-size: 8.5px !important;
            font-weight: 700 !important;
            letter-spacing: 0.2px !important;
            text-transform: uppercase;
            border-top: 1px solid #000 !important;
            border-bottom: 1px solid #000 !important;
            margin: 1.5mm 0 0;
            padding: 1mm 0;
        }

        @media print {
            
            @page {
                size: 58mm auto;
                margin: 0 !important;
            }

            body:has(#receipt-print) {
                width: 58mm !important;
                height: auto !important;
                min-height: auto !important;
            }

            #receipt-print {
                width: 58mm !important;
                max-width: 58mm !important;
                max-height: 3276mm !important;
            }
        }
        
    </style>
</head>

<body class="pos-page">
    <?php include 'includes/sidebar.php'; ?>

    <div class="main-content pos-v2-main-wrapper">
        <div class="page-header">
            <div class="header-left">
                <div class="header-search-wrap" style="width: 280px;">
                    <svg class="header-search-icon" xmlns="http://www.w3.org/2000/svg" height="18px" viewBox="0 -960 960 960" width="18px" fill="currentColor"><path d="M784-120 532-372q-30 24-69 38t-83 14q-109 0-184.5-75.5T120-580q0-109 75.5-184.5T380-840q109 0 184.5 75.5T640-580q0 44-14 83t-38 69l252 252-56 56ZM380-400q75 0 127.5-52.5T560-580q0-75 52.5-127.5T380-760q-75 0-127.5 52.5T200-580q0 75 52.5 127.5T380-400Z"/></svg>
                    <input type="text" class="header-search-input" id="orderSearchBox"
                        placeholder="Search orders, customers..." autocomplete="off">
                    <span id="posClearSearchBtn" class="header-search-clear" style="display:none; cursor:pointer;" onclick="var sb=document.getElementById('orderSearchBox'); if(sb){sb.value=''; sb.dispatchEvent(new Event('input', {bubbles:true})); sb.focus(); this.style.display='none';}">
                        <svg xmlns="http://www.w3.org/2000/svg" height="16px" viewBox="0 -960 960 960" width="16px" fill="currentColor"><path d="m256-200-56-56 224-224-224-224 56-56 224 224 224-224 56 56-224 224 224 224-56 56-224-224-224 224Z"/></svg>
                    </span>
                </div>
            </div>
            <h1 class="page-title">Point of Sale</h1>
            <div class="header-right">
                <?php include 'includes/notif_bell.php'; ?>
                <div class="user-profile-section user-header-info">
                    <?php include 'includes/theme_toggle.php'; ?>
                    <div class="user-profile-details">
                        <span class="user-role <?php echo strtolower(str_replace(' ', '_', $Role)); ?>"><?php echo htmlspecialchars(str_replace('_', ' ', $Role)); ?></span>
                        <span class="user-name"><?php echo htmlspecialchars($First_Name . ' ' . $Last_Name); ?></span>
                    </div>
                    <div class="user-avatar-circle <?php echo strtolower(str_replace(' ', '_', $Role)); ?>">
                        <i class="fas fa-user"></i>
                    </div>
                </div>
            </div>
        </div>

        <?php if ($audit_success || $generic_success): ?>
            <!-- Audit Success Modal -->
            <div id="auditSuccessModal" class="audit-modal-overlay">
                <div class="audit-modal-content">
                    <div class="audit-modal-icon">
                        <i class="fas fa-check-circle"></i>
                    </div>
                    <h3 class="audit-modal-title">
                        <?php echo htmlspecialchars($audit_success['title'] ?? 'Audit Submitted Successfully!'); ?>
                    </h3>
                    <p class="audit-modal-body">
                        <?php echo htmlspecialchars($audit_success['message'] ?? $generic_success); ?>
                    </p>
                    <?php if (!empty($audit_success['date'])): ?>
                        <div class="audit-modal-date">
                            <i class="far fa-calendar-alt"></i> Date: <?php echo htmlspecialchars($audit_success['date']); ?>
                        </div>
                    <?php endif; ?>
                    <div class="audit-modal-actions">
                        <button type="button" class="btn-audit-modal btn-primary" onclick="closeAuditSuccessModal()">
                            <i class="fas fa-thumbs-up"></i> Got it, Start Sales
                        </button>
                    </div>
                </div>
            </div>

            <style>
                .audit-modal-overlay {
                    position: fixed;
                    top: 0;
                    left: 0;
                    right: 0;
                    bottom: 0;
                    background: rgba(0, 0, 0, 0.6);
                    backdrop-filter: blur(4px);
                    z-index: 9999;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    animation: fadeIn 0.25s ease-out;
                }

                .audit-modal-content {
                    background: var(--bg-card, #ffffff);
                    color: var(--text-primary, #1e293b);
                    width: 90%;
                    max-width: 440px;
                    padding: 30px 24px;
                    border-radius: 16px;
                    text-align: center;
                    box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.2), 0 10px 10px -5px rgba(0, 0, 0, 0.1);
                    border: 1px solid var(--border-color, #e2e8f0);
                    animation: slideUp 0.3s cubic-bezier(0.34, 1.56, 0.64, 1);
                }

                .audit-modal-icon {
                    font-size: 54px;
                    color: #10b981;
                    margin-bottom: 12px;
                    line-height: 1;
                }

                .audit-modal-title {
                    font-size: 20px;
                    font-weight: 700;
                    margin-bottom: 8px;
                }

                .audit-modal-body {
                    font-size: 14px;
                    color: var(--text-secondary, #64748b);
                    line-height: 1.5;
                    margin-bottom: 16px;
                }

                .audit-modal-date {
                    font-size: 12px;
                    font-weight: 600;
                    background: var(--bg-surface-strong, #f8f9fb);
                    padding: 6px 12px;
                    border-radius: 6px;
                    display: inline-block;
                    margin-bottom: 20px;
                    color: var(--text-primary, #334155);
                }

                .audit-modal-actions {
                    display: flex;
                    gap: 10px;
                    justify-content: center;
                }

                .btn-audit-modal {
                    padding: 10px 20px;
                    border-radius: 8px;
                    font-size: 13px;
                    font-weight: 600;
                    cursor: pointer;
                    text-decoration: none;
                    display: inline-flex;
                    align-items: center;
                    gap: 8px;
                    border: none;
                    transition: transform 0.15s, opacity 0.15s;
                }

                .btn-audit-modal:hover {
                    opacity: 0.9;
                    transform: translateY(-1px);
                }

                .btn-audit-modal.btn-primary {
                    background: var(--accent-primary, #c11b17);
                    color: #ffffff;
                }

                @keyframes fadeIn {
                    from {
                        opacity: 0;
                    }

                    to {
                        opacity: 1;
                    }
                }

                @keyframes slideUp {
                    from {
                        opacity: 0;
                        transform: translateY(20px);
                    }

                    to {
                        opacity: 1;
                        transform: translateY(0);
                    }
                }
            </style>

            <script>
                function closeAuditSuccessModal() {
                    const modal = document.getElementById('auditSuccessModal');
                    if (modal) modal.style.display = 'none';
                }
            </script>
        <?php endif; ?>

        <?php if ($is_exchange): ?>
            <div class="alert alert-info pos-alert"
                style="margin: 0 28px 15px; display: flex; align-items: center; justify-content: space-between; background-color: #d1ecf1; border-color: #bee5eb; color: #0c5460;">
                <div>
                    <i class="fas fa-exchange-alt"></i>
                    <span><strong>Exchange Mode Active:</strong> Credit of
                        <strong>₱<?php echo number_format($exchange_credit, 2); ?></strong> from returned SKU:
                        <strong><?php echo htmlspecialchars($exchange_orig_sku); ?></strong> (Sale
                        #<?php echo $exchange_sale_id; ?>).</span>
                </div>
                <button type="button" class="btn btn-sm btn-secondary"
                    onclick="confirmCancelExchange('<?php echo htmlspecialchars($exchange_item_id); ?>', <?php echo $exchange_sale_id; ?>)"
                    style="padding: 4px 10px; background-color: #6c757d; color: #fff; border: none; border-radius: 4px; font-size: 12px; font-weight: 700; cursor: pointer;">Cancel
                    Exchange</button>
            </div>
        <?php endif; ?>

        <?php if ($error_message): ?>
            <div class="alert alert-error pos-alert" style="margin: 0 28px 15px;">
                <i class="fas fa-exclamation-circle"></i>
                <span><?php echo htmlspecialchars($error_message); ?></span>
            </div>
        <?php endif; ?>

        <?php if ($success_message): ?>
            <div class="alert alert-success pos-alert" style="margin: 0 28px 15px;">
                <i class="fas fa-check-circle"></i>
                <span><?php echo htmlspecialchars($success_message); ?></span>
            </div>
        <?php endif; ?>

        <!-- POS TABS -->
        <?php $active_orders_count = count($online_orders_active); ?>
        <style>
            .pos-main-tab {
                color: var(--text-secondary);
                border-bottom: 3px solid transparent;
            }

            .pos-main-tab.active {
                color: var(--accent-primary);
                border-bottom: 3px solid var(--accent-primary);
            }
        </style>
        <?php
        $active_main_tab = (isset($_GET['tab']) && $_GET['tab'] === 'orders') ? 'orders' : 'new-sale';
        ?>
        <div class="pos-main-tabs"
            style="margin: 0 14px 12px; display: flex; gap: 4px; border-bottom: 2px solid var(--border-color);">
            <button class="pos-main-tab <?php echo $active_main_tab === 'new-sale' ? 'active' : ''; ?>"
                data-target="pos-new-sale-tab"
                style="padding: 6px 14px; background: none; border: none; font-size: 0.8rem; font-weight: 600; cursor: pointer; transition: 0.2s;"><i
                    class="fas fa-cash-register" style="margin-right: 7px;"></i>Walk-in Orders</button>
            <button class="pos-main-tab <?php echo $active_main_tab === 'orders' ? 'active' : ''; ?>"
                data-target="pos-manage-orders-tab"
                style="padding: 6px 14px; background: none; border: none; font-size: 0.8rem; font-weight: 600; cursor: pointer; transition: 0.2s;"><i
                    class="fas fa-truck-fast" style="margin-right: 7px;"></i>Online Ordering Tracking <span
                    id="onlineOrderBadge"
                    style="display:<?php echo $active_orders_count > 0 ? 'inline-block' : 'none'; ?>; background:var(--status-error); color:white; padding:1px 7px; border-radius:10px; font-size:11px; margin-left:5px; font-weight:bold;"><?php echo $active_orders_count; ?></span></button>
        </div>

        <div id="pos-new-sale-tab" class="pos-tab-content-area"
            style="display: <?php echo $active_main_tab === 'new-sale' ? 'block' : 'none'; ?>;">
            <div class="pos-v2-content">
                <!-- ════ PRODUCTS PANEL ════ -->
                <div class="products-panel">
                    <!-- Category Filter Dropdown -->
                    <div class="user-filter-controls" style="margin: 4px 14px 14px;">
                        <div class="user-filter-group">
                            <label for="pos_category_filter"><i class="fas fa-filter"></i> Select Product Category</label>
                            <select id="pos_category_filter" name="pos_category_filter">
                                <option value="all">All Categories</option>
                                <?php foreach ($categories as $cat): ?>
                                    <option value="<?php echo $cat['Category_ID']; ?>">
                                        <?php echo htmlspecialchars($cat['Category_Name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <!-- Product Grid -->
                    <div class="product-grid-v2" id="productGrid">
                        <?php if (empty($products)): ?>
                            <div class="pos-empty-state-v2">
                                <i class="fas fa-box-open"></i>
                                <p>No products available</p>
                            </div>
                        <?php else: ?>
                            <div class="pos-empty-state-v2" id="searchEmptyState"
                                style="display:none; width:100%; justify-content:center; align-items:center; flex-direction:column; padding: 40px; color: var(--text-secondary); grid-column: 1 / -1;">
                                <i class="fas fa-search" style="font-size: 3em; margin-bottom:10px; opacity:0.3;"></i>
                                <p>No products found for this search.</p>
                            </div>
                            <?php foreach ($products as $p): ?>
                                <?php
                                $imgSrc = pos_resolve_product_image_url($p['Image_Path'] ?? '', $p['Product_ID'] ?? 0);
                                $defaultImgSrc = pos_default_product_image($p['Product_ID'] ?? 0);
                                ?>
                                <div class="product-card-v2" data-category-id="<?php echo $p['Category_ID']; ?>"
                                    data-category-name="<?php echo addslashes(htmlspecialchars_decode($p['Category_Name'])); ?>"
                                    data-sizes="<?php echo addslashes(htmlspecialchars_decode($p['Sizes'] ?? '')); ?>"
                                    data-product-id="<?php echo $p['Product_ID']; ?>"
                                    data-brand="<?php echo addslashes(htmlspecialchars_decode($p['Brand'])); ?>"
                                    data-name="<?php echo addslashes(htmlspecialchars_decode($p['Product_Name'])); ?>"
                                    data-sku="<?php echo addslashes(htmlspecialchars_decode($p['SKU'] ?? '')); ?>"
                                    data-barcode="<?php echo addslashes(htmlspecialchars_decode($p['Barcodes'] ?? '')); ?>"
                                    data-image="<?php echo htmlspecialchars($imgSrc); ?>">

                                    <div class="card-image-area">
                                        <?php if (!empty($imgSrc) && $imgSrc !== '/INVENTORY_SYSTEM/IMAGES/placeholder.png'): ?>
                                            <img src="<?php echo htmlspecialchars($imgSrc); ?>"
                                                alt="<?php echo htmlspecialchars($p['Product_Name']); ?>" class="product-img-v2"
                                                onerror="this.onerror=function(){this.style.display='none'; this.nextElementSibling.style.display='flex';}; this.src='<?php echo htmlspecialchars($defaultImgSrc, ENT_QUOTES); ?>';">
                                            <div class="product-placeholder-v2"
                                                style="display:none; width:100%; height:100%; align-items:center; justify-content:center;">
                                                <i class="fas fa-shoe-prints" style="font-size: 2.5rem; opacity: 0.25;"></i>
                                            </div>
                                        <?php else: ?>
                                            <div class="product-placeholder-v2"
                                                style="display:flex; width:100%; height:100%; align-items:center; justify-content:center;">
                                                <i class="fas fa-shoe-prints" style="font-size: 2.5rem; opacity: 0.25;"></i>
                                            </div>
                                        <?php endif; ?>
                                        <div class="stock-badge-v2 <?php echo ($p['Total_Stock'] <= 2) ? 'low-stock' : ''; ?>">
                                            <?php if ($p['Total_Stock'] <= 2)
                                                echo '⚠ '; ?>         <?php echo $p['Total_Stock']; ?>
                                            in stock
                                        </div>
                                    </div>

                                    <div class="card-info-v2">
                                        <div class="product-brand-v2"><?php echo htmlspecialchars($p['Brand']); ?></div>
                                        <h4 class="product-name-v2"><?php echo htmlspecialchars($p['Product_Name']); ?></h4>
                                        <div class="product-code-v2"><?php echo htmlspecialchars($p['SKU'] ?? 'N/A'); ?></div>

                                        <div class="card-footer-v2">
                                            <div class="product-price-v2">₱<?php echo number_format($p['Selling_Price'], 2); ?>
                                            </div>
                                            <button class="add-to-cart-v2 select-variant-btn" type="button" title="Add to cart">
                                                <svg xmlns="http://www.w3.org/2000/svg" height="15px" viewBox="0 -960 960 960" width="15px" fill="#ffffff" style="display:inline-block; vertical-align:middle;"><path d="M440-440H200v-80h240v-240h80v240h240v80H520v240h-80v-240Z"/></svg>
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- ════ CART PANEL ════ -->
                <div class="cart-panel-v2">
                    <div class="cart-header-v2">
                        <div class="cart-title-group">
                            
                            <h2 class="cart-title-v2">Cart</h2>
                            <span class="cart-badge-v2" id="cartItemCount">0</span>
                        </div>
                        <div class="cart-actions-v2">
                            <button class="cart-btn-v2" id="addDiscountBtn" title="Discount (%D)">
                                % Discount
                            </button>
                            <button class="cart-btn-v2 delete" id="clearCartBtn" title="Clear (F9)">
                                Clear
                            </button>
                        </div>
                    </div>

                    <!-- Order Type Selector (top of cart) -->
                    <div class="order-type-v2" style="padding: 0 14px; margin-top: 10px;">
                        <label class="order-type-btn-v2">
                            <input type="radio" name="order_type" value="walk-in" checked>
                            <!-- <div class="order-type-content">
                                <span></span> Walk
                            </div> -->
                        </label>
                        <!-- <label class="order-type-btn-v2">
                            <input type="radio" name="order_type" value="online">
                            <div class="order-type-content">
                                <span>📦</span> Online
                            </div>
                        </label> -->
                    </div>

                    <?php if ($is_exchange): ?>
                        <div class="exchange-cart-badge"
                            style="background: rgba(155, 89, 182, 0.12); border: 1px solid rgba(155, 89, 182, 0.25); border-radius: 10px; padding: 12px 14px; margin: 10px 14px 0; display: flex; flex-direction: column; gap: 8px;">
                            <div
                                style="display: flex; align-items: center; gap: 8px; color: #9b59b6; font-size: 0.8rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em;">
                                <i class="fas fa-exchange-alt"></i>
                                <span>Exchange Mode Active</span>
                            </div>
                            <div style="font-size: 0.78rem; color: #e2e3e5; line-height: 1.4;">
                                Credit: <strong
                                    style="color: #fff;">₱<?php echo number_format($exchange_credit, 2); ?></strong><br>
                                Returned SKU: <strong
                                    style="color: #fff; font-family: monospace;"><?php echo htmlspecialchars($exchange_orig_sku); ?></strong>
                            </div>
                            <button type="button" class="btn btn-sm btn-secondary"
                                onclick="confirmCancelExchange('<?php echo htmlspecialchars($exchange_item_id); ?>', <?php echo $exchange_sale_id; ?>)"
                                style="width: 100%; border: none; padding: 7px 10px; background: #6c757d; color: #fff; border-radius: 6px; font-size: 11px; font-weight: 700; cursor: pointer; transition: background 0.2s;">
                                Cancel Exchange
                            </button>
                        </div>
                    <?php endif; ?>

                    <div class="discount-input-area" id="discountInputArea" style="display: none;">
                        <div style="display: flex; flex-direction: column; gap: 8px; width: 100%;">
                            <div style="display: flex; align-items: center; justify-content: space-between;">
                                <span class="disc-label">Discount %</span>
                                <input type="number" id="discountPercentage" min="0" max="100" value="0"
                                    class="disc-input">
                            </div>
                            <div style="display: flex; align-items: center; justify-content: space-between;">
                                <span class="disc-label">Discount (₱)</span>
                                <input type="number" id="discountFixed" min="0" value="0" class="disc-input"
                                    style="width: 80px;">
                            </div>
                        </div>
                    </div>

                    <!-- Cart Items List -->
                    <div class="cart-items-list-v2" id="cartContainer">
                        <div class="empty-cart-v2">
                            <div class="empty-icon-v2">🧺</div>
                            <p class="empty-text-v2">Your basket is currently empty</p>
                            <span class="empty-subtext-v2">Select items from the product grid to begin</span>
                        </div>
                    </div>

                    <!-- Cart Summary Area -->
                    <div class="cart-summary-v2">
                        <div class="summary-row-v2">
                            <span class="summary-label-v2">Subtotal</span>
                            <span class="summary-value-v2" id="cartSubtotal">₱0.00</span>
                        </div>
                        <div class="summary-row-v2" id="promoLine"
                            style="display: none; color: #27ae60; font-weight: 600;">
                            <span class="summary-label-v2"><i class="fas fa-tag"></i> Promo Discount</span>
                            <span class="summary-value-v2" id="promoDiscount">-₱0.00</span>
                        </div>
                        <div class="summary-row-v2 discount-row" id="discountLine" style="display: none;">
                            <span class="summary-label-v2">Discount (<span id="discountValueDisplay">0</span>%)</span>
                            <span class="summary-value-v2 neg" id="cartDiscount">-₱0.00</span>
                        </div>
                        <div class="summary-row-v2 discount-row" id="fixedDiscountLine" style="display: none;">
                            <span class="summary-label-v2">Added Discount</span>
                            <span class="summary-value-v2 neg" id="cartFixedDiscount">-₱0.00</span>
                        </div>

                        <!-- Exchange Credit Row -->
                        <div class="summary-row-v2" id="exchangeLine"
                            style="display: none; color: #e67e22; font-weight: 600;">
                            <span class="summary-label-v2"><i class="fas fa-exchange-alt"></i> Exchange Credit</span>
                            <span class="summary-value-v2" id="exchangeCreditVal">-₱0.00</span>
                        </div>

                        <div class="grand-total-row-v2">
                            <span class="total-label-v2">Total</span>
                            <span class="total-value-v2" id="cartGrandTotal">₱0.00</span>
                        </div>

                        <button class="checkout-btn-v2" id="checkoutBtn" disabled style="border-radius: 30px !important;">
                            <span>→ Proceed to Checkout</span>
                        </button>
                    </div>
                </div>
            </div>
        </div> <!-- End pos-new-sale-tab -->

        <!-- MANAGE ORDERS TAB CONTENT -->
        <div id="pos-manage-orders-tab" class="pos-tab-content-area"
            style="display: <?php echo $active_main_tab === 'orders' ? 'block' : 'none'; ?>; padding: 0 28px;">
            <div class="orders-panel"
                style="background: transparent; border: none; box-shadow: none; border-radius: 0; height: calc(100vh - 160px); display: flex; flex-direction: column;">
                <div class="panel-header"
                    style="padding: 4px 0 14px 0; border-bottom: none; display: flex; align-items: center; justify-content: space-between; gap: 15px;">
                    <div class="panel-title-group" style="display: flex; align-items: center; gap: 10px;">
                        <div
                            style="background: rgba(193, 27, 23, 0.1); color: var(--accent-primary); width: 32px; height: 32px; border-radius: 8px; display: flex; align-items: center; justify-content: center; font-size: 0.95rem;">
                            <i class="fas fa-truck-fast"></i>
                        </div>
                        <div>
                            <h2 class="panel-title" style="margin: 0; font-size: 14px; color: var(--text-primary);">
                                Online Order Tracking</h2>
                            <p style="margin: 0; font-size: 11px; color: var(--text-secondary);">Manage and monitor all
                                online transactions</p>
                        </div>
                    </div>
                </div>

                <!-- ORDER TRACKING SUB-TABS -->
                <div class="order-sub-tabs"
                    style="display: flex; padding: 0 0 14px 0; background: transparent; border-bottom: none; gap: 8px;">
                    <button class="order-sub-tab active" data-tab="active" onclick="switchOrderSubTab('active')" id="activeTabBtn">
                        Active Orders <span class="tab-count"><?php echo count($online_orders_active); ?></span>
                    </button>
                    <button class="order-sub-tab" data-tab="history" onclick="switchOrderSubTab('history')" id="historyTabBtn">
                        Order History <span class="tab-count"><?php echo count($online_orders_history); ?></span>
                    </button>
                    <button class="order-sub-tab" data-tab="reviews" onclick="switchOrderSubTab('reviews')" id="reviewsTabBtn">
                        <i class="fas fa-star" style="color:#f1c40f;"></i> Customer Reviews
                        <span class="tab-count"><?php echo $total_reviews; ?></span>
                    </button>
                    <button class="order-sub-tab" data-tab="chat" onclick="switchOrderSubTab('chat')" id="chatTabBtn">
                        Chat <span class="tab-count" id="chatUnreadBadge" style="display: none;">0</span>
                    </button>

                    <!-- ACTIVE ORDERS STATUS FILTER (client-side, combines with the header search) -->
                    <div class="order-status-filter-wrap" id="orderStatusFilterWrap">
                        <label class="order-status-filter-label" for="orderStatusFilter">
                            <i class="fas fa-filter"></i> Status
                        </label>
                        <select id="orderStatusFilter" class="order-status-filter-select" autocomplete="off">
                            <?php
                            $pos_active_statuses = [
                                'Payment Verification' => 'Payment Verification',
                                'Payment Verified' => 'Payment Verified',
                                'Re-upload Proof of Payment' => 'Re-upload Proof of Payment',
                                'Preparing to Ship' => 'Preparing to Ship',
                                'Rider Assigned' => 'Rider Assigned',
                                'Out for Delivery' => 'Out for Delivery',
                                'Delivery Confirmation Pending' => 'Delivery Confirmation Pending',
                            ];
                            ?>
                            <option value="all">All Statuses</option><?php foreach ($pos_active_statuses as $status_value => $status_label): ?><option
                                    value="<?php echo htmlspecialchars($status_value); ?>"
                                    data-label="<?php echo htmlspecialchars($status_label); ?>"><?php echo htmlspecialchars($status_label); ?></option><?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <!-- ACTIVE ORDERS STATUS FILTER STYLES (new — nothing else touched) -->
                <style>
                    .order-status-filter-wrap {
                        margin-left: auto;
                        display: inline-flex;
                        align-items: center;
                        gap: 7px;
                    }

                    .order-status-filter-label {
                        font-size: 11px;
                        font-weight: 700;
                        letter-spacing: 0.3px;
                        text-transform: uppercase;
                        color: var(--text-secondary);
                        white-space: nowrap;
                        display: inline-flex;
                        align-items: center;
                        gap: 5px;
                    }

                    .order-status-filter-select {
                        max-width: 240px;
                        padding: 6px 28px 6px 14px;
                        border-radius: 20px;
                        border: 1px solid var(--border-color);
                        background-color: var(--bg-card);
                        color: var(--text-primary);
                        font-size: 12px;
                        font-weight: 600;
                        font-family: inherit;
                        line-height: 1.4;
                        cursor: pointer;
                        appearance: none;
                        -webkit-appearance: none;
                        background-image: url("data:image/svg+xml;charset=utf-8,%3Csvg xmlns='http://www.w3.org/2000/svg' width='10' height='6' viewBox='0 0 10 6'%3E%3Cpath d='M1 1l4 4 4-4' fill='none' stroke='%236b7280' stroke-width='1.6' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E");
                        background-repeat: no-repeat;
                        background-position: right 11px center;
                        transition: border-color 0.2s ease, color 0.2s ease;
                    }

                    .order-status-filter-select:hover {
                        border-color: var(--accent-primary);
                    }

                    .order-status-filter-select:focus {
                        outline: none;
                        border-color: var(--accent-primary);
                    }

                    .order-status-filter-select.is-filtered {
                        border-color: var(--accent-primary);
                        color: var(--accent-primary);
                    }

                    .order-status-filter-select option {
                        background: var(--bg-card);
                        color: var(--text-primary);
                    }

                    .pos-orders-table tbody tr.order-status-filter-hidden {
                        display: none !important;
                    }
                </style>

                <div class="orders-table-wrapper"
                    style="flex: 1; min-height: 0; overflow-y: auto; padding: 0; background: transparent; border: none;">
                    <?php
                    $c_bg_row = 'var(--bg-card)';
                    $c_bg_alt = 'var(--bg-primary)';
                    $c_text = 'var(--text-primary)';
                    $c_muted = 'var(--text-secondary)';
                    $c_border = 'var(--border-color)';
                    ?>
                    <style>
                        .pos-orders-table {
                            width: 100%;
                            border-collapse: collapse;
                        }

                        .pos-orders-table thead tr {
                            background:
                                <?php echo $c_bg_alt; ?>
                                !important;
                            border-bottom: 2px solid
                                <?php echo $c_border; ?>
                                !important;
                            color:
                                <?php echo $c_muted; ?>
                                !important;
                            font-size: 10px;
                            letter-spacing: 0.5px;
                            text-transform: uppercase;
                            position: sticky;
                            top: 0;
                            z-index: 10;
                        }

                        .pos-orders-table th {
                            padding: 10px 14px;
                              padding: 10px 14px;
                            text-align: left;
                            color:
                                <?php echo $c_muted; ?>
                                !important;
                        }

                        .pos-orders-table tbody tr {
                            background: var(--bg-card) !important;
                            transition: background 0.15s;
                            border-bottom: 1px solid var(--border-color) !important;
                            cursor: pointer;
                            border-radius: 0 !important;
                            box-shadow: none !important;
                            transform: none !important;
                        }

                        .review-hidden {
                            display: none !important;
                        }

                        .pos-orders-table tbody tr:hover {
                            background: transparent !important;
                            transform: none !important;
                        }

                        .pos-orders-table td {
                            padding: 10px 14px;
                            color: var(--text-primary) !important;
                            background: transparent !important;
                            border-radius: 0 !important;
                            box-shadow: none !important;
                            transform: none !important;
                        }

                        .pos-orders-table tbody tr.awaiting-rider {
                            background: rgba(245, 158, 11, 0.12) !important;
                        }

                        .status-badge {
                            padding: 6px 12px;
                            border-radius: 20px;
                            font-size: 11px;
                            font-weight: 700;
                            white-space: nowrap;
                            display: inline-flex;
                            align-items: center;
                            gap: 6px;
                        }

                        .status-badge.pending {
                            background: rgba(217, 119, 6, 0.12);
                            color: #d97706;
                            border: 1px solid rgba(217, 119, 6, 0.3);
                        }

                        .status-badge.confirmed {
                            background: rgba(37, 99, 235, 0.12);
                            color: #3b82f6;
                            border: 1px solid rgba(37, 99, 235, 0.3);
                        }

                        .status-badge.preparing {
                            background: rgba(220, 38, 38, 0.12);
                            color: #ef4444;
                            border: 1px solid rgba(220, 38, 38, 0.3);
                        }

                        .status-badge.awaiting_rider {
                            background: rgba(234, 88, 12, 0.12);
                            color: #f97316;
                            border: 1.5px dashed rgba(234, 88, 12, 0.4);
                        }

                        .status-badge.ready_for_pickup {
                            background: rgba(147, 51, 234, 0.12);
                            color: #a855f7;
                            border: 1px solid rgba(147, 51, 234, 0.3);
                        }

                        .status-badge.out_for_delivery {
                            background: rgba(22, 163, 74, 0.12);
                            color: #22c55e;
                            border: 1px solid rgba(22, 163, 74, 0.3);
                        }

                        .status-badge.delivered,
                        .status-badge.completed {
                            background: rgba(22, 163, 74, 0.12);
                            color: #16a34a;
                            border: 1px solid rgba(22, 163, 74, 0.3);
                        }

                        .status-badge.cancelled,
                        .status-badge.voided {
                            background: rgba(153, 27, 27, 0.12);
                            color: #ef4444;
                            border: 1px solid rgba(153, 27, 27, 0.3);
                        }

                        /* Payment Stage */
                        .status-badge.payment-verification {
                            background: rgba(245, 158, 11, 0.12);
                            color: #f59e0b;
                            border: 1px solid rgba(245, 158, 11, 0.3);
                        }

                        .status-badge.payment-verified {
                            background: rgba(37, 99, 235, 0.12);
                            color: #3b82f6;
                            border: 1px solid rgba(37, 99, 235, 0.3);
                        }

                        .status-badge.re-upload-proof-of-payment {
                            background: rgba(239, 68, 68, 0.12);
                            color: #ef4444;
                            border: 1.5px dashed rgba(239, 68, 68, 0.4);
                        }

                        /* Processing Stage */
                        .status-badge.preparing-order {
                            background: rgba(220, 38, 38, 0.12);
                            color: #ef4444;
                            border: 1px solid rgba(220, 38, 38, 0.3);
                        }

                        .status-badge.preparing-to-ship {
                            background: rgba(234, 88, 12, 0.12);
                            color: #f97316;
                            border: 1px solid rgba(234, 88, 12, 0.3);
                        }

                        /* Shipping Stage */
                        .status-badge.rider-assigned {
                            background: rgba(139, 92, 246, 0.12);
                            color: #8b5cf6;
                            border: 1.5px dashed rgba(139, 92, 246, 0.4);
                        }

                        .status-badge.shipped {
                            background: rgba(22, 163, 74, 0.12);
                            color: #16a34a;
                            border: 1px solid rgba(22, 163, 74, 0.3);
                        }

                        .status-badge.out-for-delivery {
                            background: rgba(22, 163, 74, 0.12);
                            color: #22c55e;
                            border: 1px solid rgba(22, 163, 74, 0.3);
                        }

                        .pos-orders-table .action-btn,
                        .action-btn {
                            width: 36px;
                            height: 36px;
                            border-radius: 8px;
                            border: 1px solid var(--border-color);
                            display: inline-flex;
                            align-items: center;
                            justify-content: center;
                            cursor: pointer;
                            transition: all 0.18s ease;
                            background: #EEEEEE !important;
                            color: var(--text-primary) !important;
                        }

                        [data-theme='dark'] .pos-orders-table .action-btn,
                        [data-theme='dark'] .action-btn {
                            background: #262626 !important;
                            border-color: #3f3f46 !important;
                            color: #f1f5f9 !important;
                        }

                        .pos-orders-table .action-btn svg,
                        .pos-orders-table .action-btn i,
                        .action-btn svg,
                        .action-btn i {
                            display: inline-flex !important;
                            vertical-align: middle;
                        }

                        [data-theme='dark'] .pos-orders-table .action-btn svg,
                        [data-theme='dark'] .action-btn svg {
                            fill: #60a5fa !important;
                        }

                        .pos-orders-table .action-btn:hover,
                        .action-btn:hover {
                            transform: translateY(-1px);
                            box-shadow: 0 3px 8px rgba(0, 0, 0, 0.1);
                        }

                        .pos-orders-table .action-btn.btn-view-proof,
                        .action-btn.btn-view-proof {
                            width: auto !important;
                            padding: 0 12px !important;
                            gap: 6px !important;
                            font-size: 12px !important;
                            font-weight: 600 !important;
                            background: rgba(37, 99, 235, 0.08) !important;
                            color: #2563eb !important;
                            border-color: rgba(37, 99, 235, 0.25) !important;
                        }

                        [data-theme='dark'] .pos-orders-table .action-btn.btn-view-proof,
                        [data-theme='dark'] .action-btn.btn-view-proof {
                            background: rgba(59, 130, 246, 0.15) !important;
                            color: #60a5fa !important;
                            border-color: rgba(59, 130, 246, 0.35) !important;
                        }

                        .action-btn.primary {
                            background: #EEEEEE !important;
                            color: #2563eb !important;
                            border-color: var(--border-color) !important;
                        }

                        [data-theme='dark'] .action-btn.primary {
                            background: #262626 !important;
                            color: #60a5fa !important;
                            border-color: #3f3f46 !important;
                        }
                    </style>

                    <!-- Active Orders Table -->
                    <div id="active-orders-section">
                        <table class="pos-orders-table" id="activeOrdersTable">
                            <thead>
                                <tr>
                                    <th>Order ID & Date</th>
                                    <th>Customer Details</th>
                                    <th>Status</th>
                                    <th>Total</th>
                                    <th>Proof of Payment</th>
                                    <th style="text-align: right;">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($online_orders_active)): ?>
                                    <tr>
                                        <td colspan="5"
                                            style="padding: 80px; text-align: center; color: var(--text-secondary) !important; background: var(--bg-card) !important;">
                                            <div style="font-size: 3rem; margin-bottom: 20px; opacity: 0.2;"><i
                                                    class="fas fa-box-open"></i></div>
                                            <p
                                                style="margin:0; font-size:16px; font-weight: 500; color: var(--text-primary) !important;">
                                                No active online orders</p>
                                            <p
                                                style="margin:5px 0 0; font-size:13px; color: var(--text-secondary) !important;">
                                                New orders will appear here automatically</p>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($online_orders_active as $order):
                                        $is_awaiting_rider = ($order['Status'] === 'AWAITING_RIDER');
                                        $row_class = $is_awaiting_rider ? 'awaiting-rider' : '';
                                        ?>
                                        <tr class="<?php echo $row_class; ?>"
                                            data-status="<?php echo htmlspecialchars($order['Status']); ?>"
                                            onclick="handleOrderRowClick(event, <?php echo $order['Sale_ID']; ?>, '<?php echo $order['Status']; ?>')">

                                            <td>
                                                <div
                                                    style="font-weight: 700; color: <?php echo $c_text; ?> !important; margin-bottom: 4px; font-size: 14px;">
                                                    <?php echo htmlspecialchars($order['Transaction_Number']); ?>
                                                </div>
                                                <div style="font-size: 12px; color: <?php echo $c_muted; ?> !important;"><i
                                                        class="far fa-clock"
                                                        style="margin-right:6px;"></i><?php echo date('M d, Y h:i A', strtotime($order['Sale_Date'])); ?>
                                                </div>
                                            </td>
                                            <td>
                                                <?php
                                                $cust_name = trim(($order['First_Name'] ?? '') . ' ' . ($order['Last_Name'] ?? ''));
                                                if (empty($cust_name))
                                                    $cust_name = $order['FB_Name'] ?? 'Walk-in';
                                                ?>
                                                <div style="font-weight: 600; font-size: 14px; color: <?php echo $c_text; ?>;">
                                                    <?php echo htmlspecialchars($cust_name); ?>
                                                </div>
                                                <?php if (!empty($order['Delivery_Address'])): ?>
                                                    <div
                                                        style="font-size: 11px; color: <?php echo $c_muted; ?>; margin-top: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 200px;">
                                                        <i class="fas fa-map-marker-alt"
                                                            style="margin-right:6px;"></i><?php echo htmlspecialchars($order['Delivery_Address']); ?>
                                                    </div>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php
                                                $status = $order['Status'];
                                                if ($status === 'AWAITING_RIDER') {
                                                    $displayStatus = 'Rider Not Assigned';
                                                } elseif ($status === 'CONFIRMED') {
                                                    $displayStatus = 'Order Placed';
                                                } else {
                                                    $displayStatus = $status;
                                                }
                                                ?>
                                                <span
                                                    class="status-badge <?php echo strtolower(str_replace(' ', '-', $status)); ?>">
                                                    <i class="fas fa-circle" style="font-size: 8px;"></i>
                                                    <?php echo $displayStatus; ?>
                                                </span>
                                            </td>
                                            <td style="font-weight: 700; color: <?php echo $c_text; ?>; font-size: 15px;">
                                                ₱<?php echo number_format($order['Total'], 2); ?>
                                            </td>
                                            <td onclick="event.stopPropagation()">
                                                <?php
                                                $ref = trim($order['Proof_Of_Payment'] ?? $order['Reference_Number'] ?? '');
                                                $has_proof = ($ref !== '' && (stripos($ref, 'uploads/') === 0 || stripos($ref, 'http://') === 0 || stripos($ref, 'https://') === 0 || stripos($ref, '/uploads/') === 0 || stripos($ref, '\\uploads\\') !== false || stripos($ref, 'upload') !== false));

                                                // Build a full absolute URL server-side so JS never has to guess
                                                if ($has_proof && stripos($ref, 'http') !== 0) {
                                                    $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                                                    $host = $_SERVER['HTTP_HOST'];
                                                    // Derive app base path from PHP_SELF: e.g. "/INVENTORY_SYSTEM/POS.php" → "/INVENTORY_SYSTEM/"
                                                    $appBase = rtrim(str_replace('\\', '/', dirname($_SERVER['PHP_SELF'])), '/') . '/';
                                                    $cleanRef = ltrim(str_replace('\\', '/', $ref), '/');
                                                    // Strip any accidental double INVENTORY_SYSTEM prefix
                                                    $appDir = ltrim($appBase, '/');
                                                    if ($appDir && stripos($cleanRef, $appDir) === 0) {
                                                        $cleanRef = substr($cleanRef, strlen($appDir));
                                                    }
                                                    $fullProofUrl = $proto . '://' . $host . $appBase . $cleanRef;
                                                } else {
                                                    $fullProofUrl = $ref;
                                                }
                                                ?>
                                                <?php if ($has_proof): ?>
                                                    <button class="action-btn btn-view-proof"
                                                        onclick="viewProofOfPayment('<?php echo htmlspecialchars($fullProofUrl, ENT_QUOTES); ?>', '<?php echo htmlspecialchars($order['Transaction_Number']); ?>')"
                                                        title="View Proof of Payment">
                                                        <svg xmlns="http://www.w3.org/2000/svg" height="15px" viewBox="0 -960 960 960" width="15px" fill="currentColor" style="display:inline-block; vertical-align:middle;"><path d="M240-80q-33 0-56.5-23.5T160-160v-640q0-33 23.5-56.5T240-880h480q33 0 56.5 23.5T800-800v640q0 33-23.5 56.5T720-80H240Zm0-80h480v-640H240v640Zm80-120h320v-80H320v80Zm0-160h320v-80H320v80Zm0-160h320v-80H320v80ZM240-160v-640 640Z"/></svg>
                                                        <span>View</span>
                                                    </button>
                                                <?php else: ?>
                                                    <span style="font-size: 12px; color: <?php echo $c_muted; ?>;">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td style="text-align: right;">
                                                <div style="display: flex; gap: 8px; justify-content: flex-end;"
                                                    onclick="event.stopPropagation()">
                                                    <button class="action-btn btn-action-chat"
                                                        onclick="_openCashierChatFromOrder(<?php echo $order['Customer_ID'] ?? 0; ?>, <?php echo $order['Sale_ID']; ?>)"
                                                        title="Chat with Customer">
                                                        <svg xmlns="http://www.w3.org/2000/svg" height="16px" viewBox="0 -960 960 960" width="16px" fill="#2563eb"><path d="M240-400h480v-80H240v80Zm0-120h480v-80H240v80Zm0-120h480v-80H240v80ZM80-80v-720q0-33 23.5-56.5T160-880h640q33 0 56.5 23.5T880-800v480q0 33-23.5 56.5T800-240H240L80-80Zm126-240h594v-480H160v525l46-45Zm-46 0v-480 480Z"/></svg>
                                                    </button>
                                                    <button class="action-btn btn-action-status"
                                                        onclick="openOrderDetailsWithStatusSelector(<?php echo $order['Sale_ID']; ?>, '<?php echo $order['Status']; ?>')"
                                                        title="Update Order Status">
                                                        <svg xmlns="http://www.w3.org/2000/svg" height="16px" viewBox="0 -960 960 960" width="16px" fill="#2563eb"><path d="M200-200h57l391-391-57-57-391 391v57Zm-80 80v-170l528-527q12-11 26.5-17t30.5-6q16 0 31 6t26 18l55 56q12 11 17.5 26t5.5 30q0 16-5.5 30.5T817-647L290-120H120Zm640-584-56-56 56 56Zm-141 85-28-29 57 57-29-28Z"/></svg>
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- Order History Table -->

                    <!-- Order History Table -->
                    <div id="history-orders-section" style="display: none;">
                        <table class="pos-orders-table" id="historyOrdersTable">
                            <thead>
                                <tr>
                                    <th>Order ID & Date</th>
                                    <th>Customer Details</th>
                                    <th>Status</th>
                                    <th>Total</th>
                                    <th style="text-align: right;">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($online_orders_history)): ?>
                                    <tr>
                                        <td colspan="6"
                                            style="padding: 80px; text-align: center; color: <?php echo $c_muted; ?> !important; background: <?php echo $c_bg_row; ?> !important;">
                                            <div style="font-size: 3rem; margin-bottom: 20px; opacity: 0.2;"><i
                                                    class="fas fa-history"></i></div>
                                            <p
                                                style="margin:0; font-size:16px; font-weight: 500; color: <?php echo $c_text; ?> !important;">
                                                No order history found</p>
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php foreach ($online_orders_history as $order): ?>
                                        <tr onclick="viewSaleDetails(<?php echo $order['Sale_ID']; ?>)">
                                            <td>
                                                <div
                                                    style="font-weight: 700; color: <?php echo $c_text; ?> !important; margin-bottom: 4px; font-size: 14px;">
                                                    <?php echo htmlspecialchars($order['Transaction_Number']); ?>
                                                </div>
                                                <div style="font-size: 12px; color: <?php echo $c_muted; ?> !important;"><i
                                                        class="far fa-clock"
                                                        style="margin-right:6px;"></i><?php echo date('M d, Y h:i A', strtotime($order['Sale_Date'])); ?>
                                                </div>
                                            </td>
                                            <td>
                                                <?php
                                                $cust_name = trim(($order['First_Name'] ?? '') . ' ' . ($order['Last_Name'] ?? ''));
                                                if (empty($cust_name))
                                                    $cust_name = $order['FB_Name'] ?? 'Walk-in';
                                                ?>
                                                <div
                                                    style="font-weight: 600; font-size: 14px; color: <?php echo $c_text; ?> !important;">
                                                    <?php echo htmlspecialchars($cust_name); ?>
                                                </div>
                                            </td>
                                            <td>
                                                <span class="status-badge <?php echo strtolower($order['Status']); ?>">
                                                    <i class="fas fa-circle" style="font-size: 8px;"></i>
                                                    <?php echo str_replace('_', ' ', $order['Status']); ?>
                                                </span>
                                            </td>
                                            <td
                                                style="font-weight: 700; color: <?php echo $c_muted; ?> !important; font-size: 15px;">
                                                ₱<?php echo number_format($order['Total'], 2); ?>
                                            </td>
                                            <td style="text-align: right;">
                                                <div style="display: flex; gap: 8px; justify-content: flex-end;"
                                                    onclick="event.stopPropagation()">
                                                    <button class="action-btn btn-action-history"
                                                        onclick="viewSaleDetails(<?php echo $order['Sale_ID']; ?>)"
                                                        title="View Order">
                                                        <svg xmlns="http://www.w3.org/2000/svg" height="16px" viewBox="0 -960 960 960" width="16px" fill="#2563eb"><path d="M480-320q75 0 127.5-52.5T660-500q0-75-52.5-127.5T480-680q-75 0-127.5 52.5T300-500q0 75 52.5 127.5T480-320Zm0-72q-45 0-76.5-31.5T372-500q0-45 31.5-76.5T480-608q45 0 76.5 31.5T588-500q0 45-31.5 76.5T480-392Zm0 192q-146 0-266-81.5T40-500q54-137 174-218.5T480-800q146 0 266 81.5T920-500q-54 137-174 218.5T480-200Zm0-300Zm0 220q113 0 207.5-59.5T832-500q-47-101-141.5-160.5T480-720q-113 0-207.5 59.5T128-500q47 101 141.5 160.5T480-280Z"/></svg>
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- Customer Reviews Section -->
                    <div id="reviews-section" style="display: none;">
                        <!-- Overall Rating Summary -->
                        <div
                            style="padding: 24px; display:flex; align-items:center; gap:24px; border-bottom:1px solid var(--border-color); background: var(--bg-primary);">
                            <div style="text-align:center; min-width:100px;">
                                <div style="font-size:36px; font-weight:800; color:var(--text-primary); line-height:1;">
                                    <?php echo number_format($avg_rating, 1); ?>
                                </div>
                                <div style="color:#f1c40f; font-size:16px; margin-top:4px;">
                                    <?php
                                    $full = floor($avg_rating);
                                    $half = ($avg_rating - $full) >= 0.5;
                                    for ($i = 1; $i <= 5; $i++) {
                                        if ($i <= $full)
                                            echo '★';
                                        elseif ($i == $full + 1 && $half)
                                            echo '⯨';
                                        else
                                            echo '☆';
                                    }
                                    ?>
                                </div>
                                <div style="font-size:11px; color:var(--text-secondary); margin-top:4px;">
                                    <?php echo $total_reviews; ?> review<?php echo $total_reviews != 1 ? 's' : ''; ?>
                                </div>
                            </div>
                            <div style="flex:1; color:var(--text-secondary); font-size:13px;">
                                Overall customer satisfaction based on all completed product reviews.
                            </div>
                        </div>

                        <div
                            style="padding: 20px 24px; display: flex; flex-direction: column; align-items: center; gap: 14px; border-bottom: 1px solid var(--border-color); background: var(--bg-card);">
                            <h3 style="margin: 0; font-size: 15px; color: var(--text-primary); align-self: flex-start;">
                                All Reviews</h3>

                            <div class="star-filter-group" id="starFilterGroup"
                                style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; justify-content:center;">
                                <button type="button" class="star-filter-btn active" data-rating="all"
                                    onclick="filterReviewsByStar('all')">
                                    All Stars
                                </button>
                                <button type="button" class="star-filter-btn" data-rating="5"
                                    onclick="filterReviewsByStar('5')">
                                    ★★★★★ <span class="star-filter-count">5</span>
                                </button>
                                <button type="button" class="star-filter-btn" data-rating="4"
                                    onclick="filterReviewsByStar('4')">
                                    ★★★★☆ <span class="star-filter-count">4</span>
                                </button>
                                <button type="button" class="star-filter-btn" data-rating="3"
                                    onclick="filterReviewsByStar('3')">
                                    ★★★☆☆ <span class="star-filter-count">3</span>
                                </button>
                                <button type="button" class="star-filter-btn" data-rating="2"
                                    onclick="filterReviewsByStar('2')">
                                    ★★☆☆☆ <span class="star-filter-count">2</span>
                                </button>
                                <button type="button" class="star-filter-btn" data-rating="1"
                                    onclick="filterReviewsByStar('1')">
                                    ★☆☆☆☆ <span class="star-filter-count">1</span>
                                </button>
                            </div>
                        </div>

                        <style>
                            .star-filter-btn {
                                padding: 8px 16px;
                                border: 1.5px solid var(--border-color);
                                border-radius: 20px;
                                background: var(--bg-primary);
                                color: var(--text-secondary);
                                font-size: 13px;
                                font-weight: 600;
                                cursor: pointer;
                                transition: all 0.2s ease;
                                display: inline-flex;
                                align-items: center;
                                gap: 6px;
                                letter-spacing: 0.5px;
                            }

                            .star-filter-btn:hover {
                                border-color: #f1c40f;
                                color: var(--text-primary);
                            }

                            .star-filter-btn.active {
                                background: rgba(241, 196, 15, 0.12);
                                border-color: #f1c40f;
                                color: #f1c40f;
                            }

                            .star-filter-count {
                                background: rgba(255, 255, 255, 0.08);
                                padding: 1px 7px;
                                border-radius: 10px;
                                font-size: 11px;
                                font-weight: 700;
                            }

                            .star-filter-btn.active .star-filter-count {
                                background: rgba(241, 196, 15, 0.2);
                            }
                        </style>
                        <table class="pos-orders-table" id="reviewsTable">
                            <thead>
                                <tr>
                                    <th>Order #</th>
                                    <th>Customer</th>
                                    <th>Product</th>
                                    <th>Rating</th>
                                    <th>Comment</th>
                                    <th>Date</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($customer_reviews)): ?>
                                    <tr>
                                        <td colspan="6"
                                            style="padding: 80px; text-align: center; color: var(--text-secondary) !important;">
                                            <div style="font-size: 3rem; margin-bottom: 20px; opacity: 0.2;"><i
                                                    class="fas fa-star"></i></div>
                                            <p
                                                style="margin:0; font-size:16px; font-weight:500; color: var(--text-primary) !important;">
                                                No reviews yet</p>
                                            <p style="margin:5px 0 0; font-size:13px;">Customer reviews will appear here
                                                once submitted</p>
                                        </td>
                                    </tr>
                                <?php else:
                                    foreach ($customer_reviews as $r):
                                        $imagePaths = [];
                                        if (!empty($r['Image_Paths'])) {
                                            $decoded = json_decode($r['Image_Paths'], true);
                                            if (is_array($decoded)) $imagePaths = $decoded;
                                        }
                                        $reviewData = json_encode([
                                            'order'    => $r['Transaction_Number'],
                                            'customer' => $r['Customer_Name'],
                                            'product'  => $r['Brand'] . ' ' . $r['Product_Name'],
                                            'sku'      => $r['SKU'],
                                            'rating'   => (int) $r['Rating'],
                                            'comment'  => $r['Comment'] ?: '',
                                            'date'     => date('M d, Y', strtotime($r['Created_At'])),
                                            'images'   => $imagePaths,
                                        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
                                    ?>
                                        <tr data-rating="<?php echo (int) $r['Rating']; ?>"
                                            onclick="openReviewModal(<?php echo htmlspecialchars($reviewData, ENT_QUOTES); ?>)"
                                            style="cursor:pointer; transition: background 0.15s;"
                                            onmouseover="this.style.background='rgba(193,27,23,0.05)'"
                                            onmouseout="this.style.background=''">
                                            <td style="font-weight:700;">
                                                <?php echo htmlspecialchars($r['Transaction_Number']); ?>
                                            </td>
                                            <td><?php echo htmlspecialchars($r['Customer_Name']); ?></td>
                                            <td>
                                                <?php echo htmlspecialchars($r['Brand'] . ' ' . $r['Product_Name']); ?><br>
                                                <small style="color:var(--text-secondary);"><?php echo htmlspecialchars($r['SKU']); ?></small>
                                            </td>
                                            <td style="color:#f1c40f; white-space:nowrap;">
                                                <?php echo str_repeat('★', (int) $r['Rating']) . str_repeat('☆', 5 - (int) $r['Rating']); ?>
                                            </td>
                                            <td style="max-width:220px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap;">
                                                <?php echo htmlspecialchars($r['Comment'] ?: '—'); ?>
                                                <?php if (!empty($imagePaths)): ?>
                                                    <span style="margin-left:6px; color:#c11b17; font-size:11px; font-weight:600;">
                                                        <i class="fas fa-camera"></i> <?php echo count($imagePaths); ?>
                                                    </span>
                                                <?php endif; ?>
                                            </td>
                                            <td style="font-size:12px; color:var(--text-secondary);">
                                                <?php echo date('M d, Y', strtotime($r['Created_At'])); ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    <tr id="noReviewsMatchRow" style="display:none;">
                                        <td colspan="6"
                                            style="padding: 40px; text-align: center; color: var(--text-secondary) !important;">
                                            <p style="margin:0; font-size:15px; font-weight:500;">No reviews match the
                                                selected filter.</p>
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- Review Detail Modal -->
                    <div id="reviewDetailModal" onclick="if(event.target===this)closeReviewModal()"
                        style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.55); z-index:9999; align-items:center; justify-content:center; padding:20px;">
                        <div style="background:var(--bg-card); border-radius:12px; max-width:560px; width:100%; max-height:90vh; overflow-y:auto; box-shadow:0 20px 60px rgba(0,0,0,0.4); position:relative;">
                            <!-- Modal Header -->
                            <div style="padding:16px 20px; border-bottom:1px solid var(--border-color); display:flex; align-items:center; justify-content:space-between; background:var(--bg-primary); border-radius:12px 12px 0 0;">
                                <div>
                                    <div style="font-weight:700; font-size:14px; color:var(--text-primary);">Review Details</div>
                                    <div id="rdOrder" style="font-size:11px; color:var(--text-secondary); margin-top:2px;"></div>
                                </div>
                                <button onclick="closeReviewModal()" style="background:none; border:none; font-size:18px; color:var(--text-secondary); cursor:pointer; padding:4px 8px; border-radius:6px;">&times;</button>
                            </div>
                            <!-- Customer + Date -->
                            <div style="padding:14px 20px; border-bottom:1px solid var(--border-color); display:flex; justify-content:space-between; align-items:center; gap:10px;">
                                <div style="display:flex; align-items:center; gap:10px;">
                                    <div style="width:36px; height:36px; border-radius:50%; background:rgba(193,27,23,0.12); display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                                        <i class="fas fa-user" style="color:#c11b17; font-size:14px;"></i>
                                    </div>
                                    <div>
                                        <div id="rdCustomer" style="font-weight:600; font-size:13px; color:var(--text-primary);"></div>
                                        <div id="rdDate" style="font-size:11px; color:var(--text-secondary);"></div>
                                    </div>
                                </div>
                                <div id="rdStars" style="font-size:20px; color:#f1c40f; flex-shrink:0;"></div>
                            </div>
                            <!-- Product Info -->
                            <div style="padding:14px 20px; border-bottom:1px solid var(--border-color);">
                                <div style="font-size:10px; text-transform:uppercase; letter-spacing:0.8px; color:var(--text-secondary); margin-bottom:6px; font-weight:600;">Product Reviewed</div>
                                <div id="rdProduct" style="font-weight:700; font-size:13px; color:var(--text-primary);"></div>
                                <div id="rdSku" style="font-size:11px; color:var(--text-secondary); margin-top:3px;"></div>
                            </div>
                            <!-- Comment -->
                            <div style="padding:14px 20px;" id="rdCommentSection">
                                <div style="font-size:10px; text-transform:uppercase; letter-spacing:0.8px; color:var(--text-secondary); margin-bottom:6px; font-weight:600;">Comment</div>
                                <div id="rdComment" style="font-size:13px; color:var(--text-primary); line-height:1.6; white-space:pre-wrap;"></div>
                            </div>
                            <!-- Photos -->
                            <div id="rdPhotosSection" style="padding:0 20px 16px; display:none;">
                                <div style="font-size:10px; text-transform:uppercase; letter-spacing:0.8px; color:var(--text-secondary); margin-bottom:8px; font-weight:600; border-top:1px solid var(--border-color); padding-top:14px;">Photos</div>
                                <div id="rdPhotosGrid" style="display:flex; flex-wrap:wrap; gap:8px;"></div>
                            </div>
                        </div>
                    </div>

                    <!-- Review Photo Lightbox -->
                    <div id="reviewLightbox" onclick="closeReviewLightbox()"
                        style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.88); z-index:10000; align-items:center; justify-content:center;">
                        <img id="reviewLightboxImg" src="" alt="Review Photo" style="max-width:92vw; max-height:92vh; border-radius:8px; object-fit:contain; box-shadow:0 8px 40px rgba(0,0,0,0.6);">
                        <button onclick="closeReviewLightbox()" style="position:absolute; top:18px; right:24px; background:rgba(255,255,255,0.15); border:none; color:white; font-size:22px; cursor:pointer; border-radius:50%; width:40px; height:40px;">&times;</button>
                    </div>

                    <script>
                    function openReviewModal(data) {
                        document.getElementById('rdOrder').textContent = 'Order: ' + data.order;
                        document.getElementById('rdCustomer').textContent = data.customer;
                        document.getElementById('rdDate').textContent = data.date;
                        document.getElementById('rdProduct').textContent = data.product;
                        document.getElementById('rdSku').textContent = data.sku;
                        document.getElementById('rdComment').textContent = data.comment || '(No comment)';
                        var stars = '';
                        for (var i = 1; i <= 5; i++) stars += i <= data.rating ? '★' : '☆';
                        document.getElementById('rdStars').textContent = stars;

                        var photosSection = document.getElementById('rdPhotosSection');
                        var photosGrid = document.getElementById('rdPhotosGrid');
                        photosGrid.innerHTML = '';
                        if (data.images && data.images.length > 0) {
                            data.images.forEach(function(src) {
                                // Build proper URL relative to public_html root
                                var url = '/' + src.replace(/^\/+/, '');
                                var img = document.createElement('img');
                                img.src = url;
                                img.alt = 'Review photo';
                                img.style.cssText = 'width:110px; height:110px; object-fit:cover; border-radius:8px; cursor:zoom-in; border:2px solid var(--border-color); transition:transform 0.15s;';
                                img.onmouseover = function() { this.style.transform = 'scale(1.05)'; };
                                img.onmouseout = function() { this.style.transform = ''; };
                                img.onclick = function(e) { e.stopPropagation(); openReviewLightbox(url); };
                                photosGrid.appendChild(img);
                            });
                            photosSection.style.display = 'block';
                        } else {
                            photosSection.style.display = 'none';
                        }

                        var modal = document.getElementById('reviewDetailModal');
                        modal.style.display = 'flex';
                        document.body.style.overflow = 'hidden';
                    }
                    function closeReviewModal() {
                        document.getElementById('reviewDetailModal').style.display = 'none';
                        document.body.style.overflow = '';
                    }
                    function openReviewLightbox(src) {
                        document.getElementById('reviewLightboxImg').src = src;
                        var lb = document.getElementById('reviewLightbox');
                        lb.style.display = 'flex';
                    }
                    function closeReviewLightbox() {
                        document.getElementById('reviewLightbox').style.display = 'none';
                        document.getElementById('reviewLightboxImg').src = '';
                    }
                    document.addEventListener('keydown', function(e) {
                        if (e.key === 'Escape') { closeReviewModal(); closeReviewLightbox(); }
                    });
                    </script>

                    <!-- Chat Section -->

                    <div id="chat-section" style="display: none; height: calc(100vh - 320px); min-height: 0; flex-direction: column; overflow: hidden;">
                        <div style="display: flex; flex-direction: column; height: 100%; flex: 1; min-height: 0; overflow: hidden;">
                            <!-- Main content: conversation list + chat area -->
                            <div style="display: flex; flex: 1; min-height: 0; overflow: hidden;">
                                <!-- Conversation List / Customer Search Panel (Left) -->
                                <div id="chatConvListPanel" style="width: 280px; border-right: 1px solid var(--border-color); display: flex; flex-direction: column; flex-shrink: 0; min-height: 0; background: var(--bg-primary);">
                                    <!-- Customer Search Header (100% width of left panel) -->
                                    <div style="padding: 10px 12px; border-bottom: 1px solid var(--border-color); background: var(--bg-primary); flex-shrink: 0; height: 50px; display: flex; align-items: center; box-sizing: border-box; width: 100%;">
                                        <div id="chatTotalUnread" style="background: #ef4444; color: white; padding: 2px 8px; border-radius: 10px; font-size: 10px; font-weight: 700; display: none; margin-right: 6px; flex-shrink: 0;">0</div>
                                        <div style="position: relative; width: 100%; flex: 1; min-width: 0; box-sizing: border-box;">
                                            <i class="fas fa-search" style="color: var(--text-secondary); position: absolute; left: 10px; top: 50%; transform: translateY(-50%); font-size: 11px; pointer-events: none;"></i>
                                            <input type="text" id="chatSearchInput" placeholder="Search customer by name..."
                                                style="width: 100%; background: var(--bg-card); border: 1px solid var(--border-color); border-radius: 6px; padding: 6px 10px 6px 30px; color: var(--text-primary); font-size: 11px; outline: none; box-sizing: border-box;"
                                                oninput="searchChatCustomers(this.value)">
                                        </div>
                                    </div>

                                    <!-- Conversation Items -->
                                    <div id="chatConvItems" style="flex: 1; overflow-y: auto; min-height: 0;">
                                        <div style="padding: 30px 14px; text-align: center; color: var(--text-secondary);">
                                            <i class="fas fa-comments" style="font-size: 1.8rem; opacity: 0.2; margin-bottom: 8px;"></i>
                                            <p style="margin: 0; font-size: 11px;">Search for a customer or select a conversation</p>
                                        </div>
                                    </div>
                                </div>

                                <!-- Chat Area (Right) -->
                                <div id="chatAreaPanel" style="flex: 1; display: flex; flex-direction: column; min-width: 0; min-height: 0;">
                                    <!-- Chat Header -->
                                    <div id="chatAreaHeader" style="padding: 9px 12px; border-bottom: 1px solid var(--border-color); display: none; align-items: center; justify-content: space-between; background: var(--bg-primary); flex-shrink: 0; height: 50px;">
                                        <div style="display: flex; align-items: center; gap: 8px;">
                                            <div style="width: 32px; height: 32px; border-radius: 50%; background: rgba(193,27,23,0.12); display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                                                <i class="fas fa-user" style="color: #c11b17; font-size: 12px;"></i>
                                            </div>
                                            <div>
                                                <div id="chatAreaCustomerName" style="font-weight: 700; font-size: 12px; color: var(--text-primary);">Customer</div>
                                                <div id="chatAreaOrderInfo" style="font-size: 10px; color: var(--text-secondary); display: none;"></div>
                                            </div>
                                        </div>
                                        <button onclick="closeCashierChat()" style="background: none; border: 1px solid var(--border-color); color: var(--text-secondary); padding: 3px 8px; border-radius: 6px; cursor: pointer; font-size: 11px; font-weight: 600;">Close</button>
                                    </div>

                                    <!-- Messages -->
                                    <div id="chatAreaMessages" style="flex: 1; overflow-y: auto; overflow-x: hidden; padding: 12px 14px; display: flex; flex-direction: column; gap: 8px; background: var(--bg-card); min-height: 0;">
                                        <div style="text-align: center; padding: 40px 16px; color: var(--text-secondary);">
                                            <i class="fas fa-comment-dots" style="font-size: 2.5rem; opacity: 0.15; margin-bottom: 10px; display: block;"></i>
                                            <p style="margin: 0; font-size: 13px; font-weight: 600;">Select a customer conversation</p>
                                            <p style="margin: 4px 0 0; font-size: 11px;">Search for a customer or click a conversation from the list</p>
                                        </div>
                                    </div>

                                    <!-- Input -->
                                    <div id="chatAreaInput" style="padding: 8px 12px; border-top: 1px solid var(--border-color); display: none; background: var(--bg-primary); flex-shrink: 0;">
                                        <div id="cashierChatAttachmentPreview" style="display:none; align-items:center; gap:8px; margin-bottom:8px; padding:6px 8px; background:var(--bg-card); border:1px solid var(--border-color); border-radius:8px;">
                                            <div id="cashierChatAttachmentThumbnail" style="width:42px; height:42px; display:flex; align-items:center; justify-content:center; overflow:hidden; border-radius:5px; background:var(--bg-primary); color:var(--text-secondary); flex-shrink:0;"></div>
                                            <span id="cashierChatAttachmentName" style="min-width:0; flex:1; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; color:var(--text-primary); font-size:11px;"></span>
                                            <button type="button" onclick="clearCashierChatAttachment()" title="Remove attachment" aria-label="Remove attachment" style="width:28px; height:28px; border:0; border-radius:6px; background:transparent; color:var(--text-secondary); cursor:pointer;"><i class="fas fa-times"></i></button>
                                        </div>
                                        <!-- Reply Preview -->
                                        <div id="chatReplyPreview" style="display:none; padding:6px 10px; margin-bottom:6px; background:rgba(193,27,23,0.08); border-left:3px solid #c44; border-radius:0 6px 6px 0; font-size:11px; color:var(--text-secondary); position:relative;">
                                            <div id="chatReplyPreviewText" style="overflow:hidden; text-overflow:ellipsis; white-space:nowrap; padding-right:20px;"></div>
                                            <button onclick="cancelChatReply()" style="position:absolute; top:4px; right:4px; width:18px; height:18px; border-radius:50%; border:none; background:rgba(255,255,255,0.1); color:var(--text-secondary); cursor:pointer; display:flex; align-items:center; justify-content:center; font-size:9px;">&times;</button>
                                        </div>
                                        <form id="cashierChatForm" action="javascript:void(0);" onsubmit="sendCashierChatMessage(event); return false;" style="display: flex; gap: 8px; align-items: flex-end;">
                                            <input type="hidden" id="cashierChatCustomerId" value="">
                                            <input type="hidden" id="cashierChatOrderId" value="">
                                            <input type="file" id="cashierChatAttachment" accept="image/jpeg,image/png,image/gif,image/webp,video/mp4,video/webm,video/quicktime" style="display:none;" onchange="previewCashierChatAttachment(this)">
                                            <button type="button" onclick="document.getElementById('cashierChatAttachment').click()" title="Attach image or video" aria-label="Attach image or video" style="width:36px; height:36px; border:1px solid var(--border-color); border-radius:8px; background:var(--bg-card); color:var(--text-secondary); cursor:pointer; display:flex; align-items:center; justify-content:center; flex-shrink:0;">
                                                <i class="fas fa-paperclip"></i>
                                            </button>
                                            <textarea id="cashierChatInput" placeholder="Type a message..." rows="1"
                                                style="flex: 1; background: var(--bg-card); border: 1px solid var(--border-color); border-radius: 8px; padding: 8px 10px; color: var(--text-primary); font-size: 12px; resize: none; max-height: 70px; font-family: inherit; outline: none; line-height: 1.3;"
                                                onkeydown="if(event.key==='Enter'&&!event.shiftKey){event.preventDefault();sendCashierChatMessage(event);return false;}"
                                                oninput="this.style.height='auto';this.style.height=Math.min(this.scrollHeight,70)+'px';sendCashierTyping();"></textarea>
                                            <button type="submit" id="cashierChatSendBtn"
                                                style="width: 34px; height: 34px; border-radius: 8px; border: none; background: #c11b17; color: white; cursor: pointer; display: flex; align-items: center; justify-content: center; flex-shrink: 0; font-size: 13px;">
                                                <i class="fas fa-paper-plane"></i>
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div id="cashierChatLimitModal" role="alertdialog" aria-modal="true" aria-labelledby="cashierChatLimitTitle" aria-describedby="cashierChatLimitMessage"
                        style="display:none; position:fixed; inset:0; z-index:10020; align-items:center; justify-content:center; padding:20px; background:rgba(0,0,0,.58); backdrop-filter:blur(3px);">
                        <div style="width:min(100%,380px); padding:24px; border:1px solid var(--border-color); border-radius:16px; background:var(--bg-card); color:var(--text-primary); text-align:center; box-shadow:0 20px 50px rgba(0,0,0,.28);">
                            <div style="width:52px; height:52px; margin:0 auto 14px; display:flex; align-items:center; justify-content:center; border-radius:50%; background:rgba(193,27,23,.12); color:#c11b17; font-size:22px;">
                                <i class="fas fa-triangle-exclamation" aria-hidden="true"></i>
                            </div>
                            <h3 id="cashierChatLimitTitle" style="margin:0 0 8px; color:var(--text-primary); font-size:18px;">Attachment too large</h3>
                            <p id="cashierChatLimitMessage" style="margin:0 0 20px; color:var(--text-secondary); font-size:13px; line-height:1.5;">You reached the 15 MB limit. Please try again.</p>
                            <button type="button" onclick="closeCashierChatLimitModal()"
                                style="min-width:100px; padding:9px 18px; border:0; border-radius:8px; background:#c11b17; color:#fff; font-size:13px; font-weight:700; cursor:pointer;">OK</button>
                        </div>
                    </div>

                </div>
            </div>
        </div>

    </div><!-- /.main-content -->


    <!-- ══════════════════════════════════════
         RECEIPT  (server-rendered; auto-prints)
    ══════════════════════════════════════ -->
    <?php
    $rx_render_items = function (array $rows, string $fallbackName) {
        foreach ($rows as $r):
            $rx_name = trim((string) ($r['name'] ?? ($r['product_name'] ?? '')));
            if ($rx_name === '') {
                $rx_name = $fallbackName;
            }
            $rx_brand = trim((string) ($r['brand'] ?? ''));
            $rx_var = trim((string) ($r['variant_display'] ?? ''));
            if ($rx_var === '') {
                $rx_var = trim(
                    ((string) ($r['size'] ?? $r['Size'] ?? '')) . ' ' .
                    ((string) ($r['size_unit'] ?? $r['Size_Unit'] ?? '')) . ' ' .
                    ((string) ($r['color'] ?? $r['Color_Name'] ?? ''))
                );
            }
            $rx_sub = [];
            if ($rx_brand !== '' && stripos($rx_name, $rx_brand) === false) {
                $rx_sub[] = $rx_brand;
            }
            if ($rx_var !== '') {
                $rx_sub[] = $rx_var;
            }
            $rx_qty = (int) ($r['quantity'] ?? $r['Quantity'] ?? 0);
            $rx_price = (float) ($r['price'] ?? $r['Price'] ?? 0);
            $rx_promo = trim((string) ($r['promo_name'] ?? ''));
            ?>
            <div class="rx-item">
                <div class="rx-item-name"><?php echo htmlspecialchars($rx_name); ?></div>
                <?php if ($rx_sub): ?>
                    <div class="rx-item-variant"><?php echo htmlspecialchars(implode(' • ', $rx_sub)); ?></div>
                <?php endif; ?>
                <?php if ($rx_promo !== ''): ?>
                    <div class="rx-item-note">* <?php echo htmlspecialchars($rx_promo); ?><?php if (strtoupper((string) ($r['promo_type'] ?? '')) === 'B1T1' && !empty($r['promo_free_qty'])): ?> (<?php echo (int) $r['promo_free_qty']; ?> FREE)<?php endif; ?></div>
                <?php endif; ?>
                <div class="rx-item-line">
                    <span class="rx-k"><?php echo $rx_qty; ?> &times; ₱<?php echo number_format($rx_price, 2); ?></span>
                    <span class="rx-v">₱<?php echo number_format($rx_price * $rx_qty, 2); ?></span>
                </div>
            </div>
        <?php endforeach;
    };
    ?>
    <?php if ($receipt_data):
        $rx_store_name = strtoupper(trim((string) ($settings['store_name'] ?? 'KICKS ON THE SOUTH')));
        $rx_tagline = trim((string) ($settings['receipt_header'] ?? ''));
        $rx_address = trim((string) ($settings['store_address'] ?? ''));
        $rx_contact = trim((string) ($settings['store_contact'] ?? ''));
        $rx_footer = trim((string) ($settings['receipt_footer'] ?? ''));
        $rx_pm = (string) $receipt_data['payment_method'];
        $rx_pm_label = $payment_method_labels[strtoupper($rx_pm)] ?? $rx_pm;
        $rx_cust_name = trim((string) ($receipt_data['customer_name'] ?? ''));
        $rx_cust_tel = trim((string) ($receipt_data['customer_contact'] ?? ''));
        $rx_is_exch = !empty($receipt_data['is_exchange']);
    ?>
    <div id="receipt-print">
        <div class="rx-head">
            <div class="rx-store-name"><?php echo htmlspecialchars($rx_store_name); ?></div>
            <?php if ($rx_tagline !== ''): ?>
                <div class="rx-tagline"><?php echo htmlspecialchars($rx_tagline); ?></div>
            <?php endif; ?>
            <?php if ($rx_address !== ''): ?>
                <div class="rx-store-line"><?php echo nl2br(htmlspecialchars($rx_address)); ?></div>
            <?php endif; ?>
            <?php if ($rx_contact !== ''): ?>
                <div class="rx-store-line"><?php echo htmlspecialchars($rx_contact); ?></div>
            <?php endif; ?>
        </div>

        <div class="rx-doc-type"><?php echo $rx_is_exch ? 'Exchange Receipt' : 'Sales Receipt'; ?></div>
        <div class="rx-rule"></div>

        <div class="rx-kv">
            <span class="rx-k">Receipt No.</span>
            <span class="rx-v"><?php echo htmlspecialchars($receipt_data['sale_number']); ?></span>
        </div>
        <div class="rx-kv">
            <span class="rx-k">Date</span>
            <span class="rx-v"><?php echo date('m/d/Y g:i A', strtotime($receipt_data['date'])); ?></span>
        </div>
        <div class="rx-kv">
            <span class="rx-k">Cashier</span>
            <span class="rx-v"><?php echo htmlspecialchars($receipt_data['cashier']); ?></span>
        </div>
        <div class="rx-kv">
            <span class="rx-k">Order Type</span>
            <span class="rx-v"><?php echo htmlspecialchars($rx_is_exch ? 'Exchange' : $receipt_data['Activity_Type']); ?></span>
        </div>
        <?php if ($rx_is_exch && !empty($receipt_data['original_sale_number'])): ?>
            <div class="rx-kv">
                <span class="rx-k">Original Sale</span>
                <span class="rx-v"><?php echo htmlspecialchars($receipt_data['original_sale_number']); ?></span>
            </div>
        <?php endif; ?>
        <?php if ($rx_pm !== 'CASH' && !empty($receipt_data['reference_number'])): ?>
            <div class="rx-kv">
                <span class="rx-k">Ref No.</span>
                <span class="rx-v"><?php echo htmlspecialchars($receipt_data['reference_number']); ?></span>
            </div>
        <?php endif; ?>

        <?php if ($rx_cust_name !== '' || $rx_cust_tel !== ''): ?>
            <div class="rx-rule-dash"></div>
            <div class="rx-section">Customer</div>
            <?php if ($rx_cust_name !== ''): ?>
                <div class="rx-kv">
                    <span class="rx-k">Name</span>
                    <span class="rx-v"><?php echo htmlspecialchars($rx_cust_name); ?></span>
                </div>
            <?php endif; ?>
            <?php if ($rx_cust_tel !== ''): ?>
                <div class="rx-kv">
                    <span class="rx-k">Contact</span>
                    <span class="rx-v"><?php echo htmlspecialchars($rx_cust_tel); ?></span>
                </div>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($rx_is_exch): ?>

            <div class="rx-rule"></div>
            <div class="rx-section">Returned Items</div>
            <?php $rx_render_items($receipt_data['returned_items'] ?? [], 'Item'); ?>

            <div class="rx-rule"></div>
            <div class="rx-section">Replacement Items</div>
            <?php
            $rx_normalRep = [];
            $rx_freeRep = [];
            foreach ($receipt_data['replacement_items'] as $rx_it) {
                if (!empty($rx_it['is_freebie'])) {
                    $rx_freeRep[] = $rx_it;
                } else {
                    $rx_normalRep[] = $rx_it;
                }
            }
            $rx_render_items($rx_normalRep, 'Item');
            ?>
            <?php if ($rx_freeRep): ?>
                <div class="rx-freebie-tag">Freebies</div>
                <?php $rx_render_items($rx_freeRep, 'Freebie'); ?>
            <?php endif; ?>

            <div class="rx-rule"></div>
            <div class="rx-section">Payment Summary</div>

            <div class="rx-kv rx-total-row">
                <span class="rx-k">Subtotal</span>
                <span class="rx-v">₱<?php echo number_format($receipt_data['subtotal'], 2); ?></span>
            </div>
            <div class="rx-kv rx-total-row">
                <span class="rx-k">Exchange Credit</span>
                <span class="rx-v">-₱<?php echo number_format($receipt_data['exchange_credit'], 2); ?></span>
            </div>
            <div class="rx-rule-dash"></div>
            <?php if ($receipt_data['exchange_difference'] > 0): ?>
                <div class="rx-kv rx-total-row rx-grand">
                    <span class="rx-k">Total</span>
                    <span class="rx-v">₱<?php echo number_format($receipt_data['exchange_difference'], 2); ?></span>
                </div>
            <?php elseif ($receipt_data['exchange_difference'] < 0): ?>
                <div class="rx-kv rx-total-row rx-grand">
                    <span class="rx-k">Total</span>
                    <span class="rx-v">-₱<?php echo number_format(abs($receipt_data['exchange_difference']), 2); ?></span>
                </div>
            <?php else: ?>
                <div class="rx-kv rx-total-row rx-grand">
                    <span class="rx-k">Total</span>
                    <span class="rx-v">₱0.00</span>
                </div>
            <?php endif; ?>
            <div class="rx-rule-dash"></div>
            <div class="rx-kv rx-total-row">
                <span class="rx-k">Payment Method</span>
                <span class="rx-v"><?php echo htmlspecialchars($rx_pm_label); ?></span>
            </div>
            <div class="rx-kv rx-total-row">
                <span class="rx-k">Amount Paid</span>
                <span class="rx-v">₱<?php echo number_format($receipt_data['amount_paid'], 2); ?></span>
            </div>
            <div class="rx-kv rx-total-row">
                <span class="rx-k">Change</span>
                <span class="rx-v">₱<?php echo number_format($receipt_data['change'], 2); ?></span>
            </div>

            <div class="rx-rule"></div>
            <?php if ($rx_footer !== ''): ?>
                <div class="rx-foot"><?php echo nl2br(htmlspecialchars($rx_footer)); ?></div>
            <?php endif; ?>
            <div class="rx-thanks">Thank you for shopping with us.</div>
            <div class="rx-notice">THIS IS NOT AN OFFICIAL RECEIPT.</div>
        <?php else: ?>
            <?php
            $rx_normal = [];
            $rx_freebiesList = [];
            foreach ($receipt_data['items'] as $rx_it) {
                if (!empty($rx_it['is_freebie'])) {
                    $rx_freebiesList[] = $rx_it;
                } else {
                    $rx_normal[] = $rx_it;
                }
            }
            ?>

            <div class="rx-rule"></div>
            <div class="rx-section">Items</div>
            <?php $rx_render_items($rx_normal, 'Item'); ?>
            <?php if ($rx_freebiesList): ?>
                <div class="rx-freebie-tag">Freebies</div>
                <?php $rx_render_items($rx_freebiesList, 'Freebie'); ?>
            <?php endif; ?>

            <div class="rx-rule"></div>
            <div class="rx-section">Payment Summary</div>

            <div class="rx-kv rx-total-row">
                <span class="rx-k">Subtotal</span>
                <span class="rx-v">₱<?php echo number_format($receipt_data['subtotal'], 2); ?></span>
            </div>
            <?php if (!empty($receipt_data['discount_amount'])): ?>
                <div class="rx-kv rx-total-row">
                    <span class="rx-k">Discount<?php echo ($receipt_data['discount_type'] === 'PERCENT') ? ' (' . $receipt_data['discount_value'] . '%)' : ''; ?></span>
                    <span class="rx-v">-₱<?php echo number_format($receipt_data['discount_amount'], 2); ?></span>
                </div>
            <?php endif; ?>

            <?php
            $rx_promoNames = array_values(array_unique(array_filter(array_map(function ($ri) {
                return $ri['promo_name'] ?? '';
            }, $receipt_data['items']))));
            ?>
            <?php if (!empty($receipt_data['promo_discount']) && (float) $receipt_data['promo_discount'] > 0): ?>
                <?php $rx_promoLines = $receipt_data['promo_lines'] ?? []; ?>
                <?php if (empty($rx_promoLines)): ?>
                    <div class="rx-kv rx-total-row">
                        <span class="rx-k">Discount<?php echo $rx_promoNames ? ' (' . htmlspecialchars(implode(', ', $rx_promoNames)) . ')' : ''; ?></span>
                        <span class="rx-v">-₱<?php echo number_format((float) $receipt_data['promo_discount'], 2); ?></span>
                    </div>
                <?php else: ?>
                    <?php foreach ($rx_promoLines as $rx_pl): ?>
                        <div class="rx-kv rx-total-row">
                            <span class="rx-k"><?php echo htmlspecialchars($rx_pl['promo_name']); ?><?php if (($rx_pl['promo_type'] ?? '') === 'B1T1'): ?> (B1T1)<?php endif; ?><?php if (!empty($rx_pl['free_qty'])): ?> (<?php echo (int) $rx_pl['free_qty']; ?> FREE)<?php endif; ?></span>
                            <span class="rx-v">-₱<?php echo number_format((float) $rx_pl['discount'], 2); ?></span>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            <?php endif; ?>

            <div class="rx-rule-dash"></div>
            <div class="rx-kv rx-total-row rx-grand">
                <span class="rx-k">Total</span>
                <span class="rx-v">₱<?php echo number_format($receipt_data['total'], 2); ?></span>
            </div>
            <div class="rx-rule-dash"></div>

            <div class="rx-kv rx-total-row">
                <span class="rx-k">Payment Method</span>
                <span class="rx-v"><?php echo htmlspecialchars($rx_pm_label); ?></span>
            </div>
            <div class="rx-kv rx-total-row">
                <span class="rx-k">Amount Paid</span>
                <span class="rx-v">₱<?php echo number_format($receipt_data['amount_paid'], 2); ?></span>
            </div>
            <?php if (!empty($receipt_data['loyalty_points'])): ?>
                <div class="rx-kv rx-total-row">
                    <span class="rx-k">Loyalty Pts</span>
                    <span class="rx-v">-₱<?php echo number_format($receipt_data['loyalty_points'], 2); ?> (<?php echo (int) $receipt_data['loyalty_points']; ?> pts)</span>
                </div>
            <?php endif; ?>
            <div class="rx-kv rx-total-row">
                <span class="rx-k">Change</span>
                <span class="rx-v">₱<?php echo number_format($receipt_data['change'], 2); ?></span>
            </div>

            <div class="rx-rule"></div>
            <?php if ($rx_footer !== ''): ?>
                <div class="rx-foot"><?php echo nl2br(htmlspecialchars($rx_footer)); ?></div>
            <?php endif; ?>
            <div class="rx-thanks">Thank you for shopping with us.</div>
            <div class="rx-notice">THIS IS NOT AN OFFICIAL RECEIPT.</div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <!-- ══════════════════════════════════════
         MODALS
    ══════════════════════════════════════ -->

    <!-- Order Details Modal -->
    <div id="orderDetailsModal" class="modal"
        style="display: none; position: fixed; z-index: 9999; left: 0; top: 0; width: 100%; height: 100%; overflow: hidden; background-color: rgba(0,0,0,0.8); backdrop-filter: blur(8px);">
        <div class="modal-content"
            style="background-color: var(--bg-surface); border: 1px solid var(--border-color); margin: auto; width: min(90vw, 640px); max-width: 880px; border-radius: 12px; box-shadow: 0 10px 40px rgba(0,0,0,0.5); overflow: hidden; display: flex; flex-direction: column; max-height: 85vh; padding: 0;">
            <div
                style="padding: 10px 14px; border-bottom: 1px solid var(--border-color); display: flex; justify-content: space-between; align-items: center; background: rgba(255,255,255,0.02);">
                <h3
                    style="margin: 0; color: var(--text-primary); font-size: 14px; font-family: 'Jakarta Sans', sans-serif; font-weight: 700; letter-spacing: 0.01em;">
                    <i class="fas fa-shopping-bag" style="color: var(--accent-primary); margin-right: 8px;"></i>Order
                    Details <span id="modalOrderNum"
                        style="color: var(--text-secondary); font-size: 13px; margin-left: 6px; font-family: 'Jakarta Sans', sans-serif; font-weight: 700; letter-spacing: 0.02em;"></span>
                </h3>
                <button class="close"
                    style="background: none; border: none; color: var(--text-secondary); font-size: 18px; cursor: pointer;">&times;</button>
            </div>

            <div id="orderDetailsContent" style="padding: 8px 12px; overflow-y: auto; flex: 1; min-height: 0;">
                <div style="text-align: center; color: var(--text-secondary); padding: 30px;">
                    <i class="fas fa-spinner fa-spin" style="font-size: 24px; margin-bottom: 12px;"></i>
                    <p style="margin:0; font-size:13px;">Loading order specifics...</p>
                </div>
            </div>
        </div>
    </div>

    <!-- Variant Selection Modal -->
    <div id="variantModal" class="modal">
        <div class="modal-content" style="max-width: 520px; border-radius: 18px; padding: 24px; box-shadow: 0 20px 40px rgba(0,0,0,0.25);">
            <div class="modal-header" style="border-bottom: 1px solid var(--border-color); padding-bottom: 14px; margin-bottom: 18px; display: flex; align-items: flex-start; justify-content: space-between;">
                <div>
                    <span id="modalBrand" style="display: inline-block; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 1px; color: var(--accent-primary); background: rgba(193, 27, 23, 0.08); padding: 2px 8px; border-radius: 6px; margin-bottom: 6px;"></span>
                    <h2 id="modalProductName" style="margin: 0; font-size: 18px; font-weight: 700; color: var(--text-primary);"></h2>
                </div>
                <button type="button" class="close" onclick="closeVariantModal()" style="background: none; border: none; font-size: 24px; line-height: 1; cursor: pointer; color: var(--text-secondary); width: 34px; height: 34px; border-radius: 50%; display: flex; align-items: center; justify-content: center; transition: 0.2s;" title="Close (Esc)">&times;</button>
            </div>
            <div class="modal-body" id="variantOptions" style="padding: 0;"></div>
        </div>
    </div>

    <!-- Assign Rider Modal -->
    <div id="riderModal" class="modal">
        <div class="modal-content" style="max-width: 500px; border-radius: 16px; padding: 0; overflow: hidden;">
            <div class="modal-header"
                style="background: #f8fafc; border-bottom: 1px solid #e2e8f0; padding: 20px 24px;">
                <div style="display: flex; align-items: center; gap: 12px;">
                    <div
                        style="background: #fff7ed; color: #ea580c; width: 40px; height: 40px; border-radius: 10px; display: flex; align-items: center; justify-content: center;">
                        <i class="fas fa-motorcycle"></i>
                    </div>
                    <div>
                        <h2 style="margin: 0; font-size: 18px; color: #1e293b;">Assign Delivery Rider</h2>
                        <p style="margin: 0; font-size: 13px; color: #64748b;">Enter delivery details for order <span
                                id="riderModalOrderNum" style="font-weight: 700; color: #1e293b;">#0000</span></p>
                    </div>
                </div>
                <span class="close" onclick="closeRiderModal()" style="font-size: 20px;">&times;</span>
            </div>
            <div class="modal-body" style="padding: 24px;">
                <form id="riderAssignmentForm">
                    <input type="hidden" id="riderSaleId" name="sale_id">

                    <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-bottom: 20px;">
                        <div class="checkout-form-group" style="grid-column: span 2;">
                            <label
                                style="display: block; margin-bottom: 8px; font-weight: 600; color: #475569; font-size: 13px;">Rider
                                Name*</label>
                            <input type="text" id="riderName" name="rider_name" required placeholder="Full Name"
                                style="width: 100%; padding: 12px; border: 1.5px solid #e2e8f0; border-radius: 10px; font-size: 14px;">
                        </div>

                        <div class="checkout-form-group">
                            <label
                                style="display: block; margin-bottom: 8px; font-weight: 600; color: #475569; font-size: 13px;">Contact
                                Number*</label>
                            <input type="text" id="riderContact" name="rider_contact" required
                                placeholder="09XX XXX XXXX"
                                style="width: 100%; padding: 12px; border: 1.5px solid #e2e8f0; border-radius: 10px; font-size: 14px;">
                        </div>

                        <div class="checkout-form-group">
                            <label
                                style="display: block; margin-bottom: 8px; font-weight: 600; color: #475569; font-size: 13px;">Vehicle
                                Info</label>
                            <input type="text" id="riderVehicle" name="rider_vehicle"
                                placeholder="e.g. Honda Click (ABC-123)"
                                style="width: 100%; padding: 12px; border: 1.5px solid #e2e8f0; border-radius: 10px; font-size: 14px;">
                        </div>

                        <div class="checkout-form-group" style="grid-column: span 2;">
                            <label
                                style="display: block; margin-bottom: 8px; font-weight: 600; color: #475569; font-size: 13px;">Estimated
                                Delivery Time</label>
                            <input type="datetime-local" id="estDeliveryTime" name="est_delivery_time"
                                style="width: 100%; padding: 12px; border: 1.5px solid #e2e8f0; border-radius: 10px; font-size: 14px;">
                        </div>

                        <div class="checkout-form-group" style="grid-column: span 2;">
                            <label
                                style="display: block; margin-bottom: 8px; font-weight: 600; color: #475569; font-size: 13px;">Delivery
                                Notes</label>
                            <textarea id="deliveryNotes" name="delivery_notes" placeholder="Any special instructions..."
                                rows="2"
                                style="width: 100%; padding: 12px; border: 1.5px solid #e2e8f0; border-radius: 10px; font-size: 14px; resize: none;"></textarea>
                        </div>
                    </div>

                    <div style="display: flex; gap: 12px; margin-top: 10px;">
                        <button type="button" onclick="closeRiderModal()"
                            style="flex: 1; padding: 14px; border: 1px solid #e2e8f0; background: white; color: #64748b; border-radius: 12px; font-weight: 600; cursor: pointer; transition: 0.2s;">Cancel</button>
                        <button type="submit"
                            style="flex: 2; padding: 14px; border: none; background: #ea580c; color: white; border-radius: 12px; font-weight: 700; cursor: pointer; transition: 0.2s;">Assign
                            Rider & Proceed</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Checkout Modal -->
    <div id="checkoutModal" class="modal">
        <div class="modal-content checkout-modal-content">
            <div class="modal-header">
                <div>
                    <h2>Checkout</h2>
                    <p id="checkoutOrderType">Walk-in Customer</p>
                </div>
                <span class="close" title="Close (Esc)">&times;</span>
            </div>
            <div class="modal-body" id="checkoutContent"></div>
        </div>
    </div>

    <!-- Password Verification Modal -->
    <div id="passwordModal" class="modal">
        <div class="modal-content" style="max-width: 320px; padding: 20px 22px;">
            <div class="modal-header" style="padding-bottom: 10px; margin-bottom: 12px;">
                <h2 style="font-size: 16px;"><i class="fas fa-lock"
                        style="margin-right: 8px; color: var(--accent-primary);"></i>Confirm Action</h2>
                <span class="close" onclick="closePasswordModal()">&times;</span>
            </div>
            <div class="modal-body" style="padding: 0;">
                <p id="passwordModalMessage"
                    style="margin-bottom: 14px; font-size: 13px; color: var(--text-secondary); line-height: 1.4;">
                    This action requires password confirmation to proceed.
                </p>
                <div class="checkout-form-group">
                    <label style="font-size: 12px; font-weight: 600; margin-bottom: 6px; display: block;">Logged-in User
                        Password</label>
                    <input type="password" id="confirmPasswordInput" placeholder="Enter your password"
                        style="width: 100%; padding: 8px 12px; border: 1px solid var(--border-color); border-radius: 8px; font-size: 13px;">
                </div>
                <div id="passwordError" style="color: #e74c3c; font-size: 12px; margin-top: 8px; display: none;">
                    <i class="fas fa-exclamation-circle"></i> Incorrect password.
                </div>
                <div style="display: flex; gap: 8px; margin-top: 16px;">
                    <button type="button" onclick="closePasswordModal()"
                        style="flex: 1; padding: 9px 12px; font-size: 13px; font-weight: 600; border-radius: 8px; border: 1px solid var(--border-color); background: transparent; color: var(--text-secondary); cursor: pointer; transition: all 0.2s;">
                        Cancel
                    </button>
                    <button type="button" class="complete-btn" onclick="verifyPasswordAction()"
                        style="flex: 1; padding: 9px 12px; font-size: 13px; margin: 0;">
                        <i class="fas fa-check-circle"></i> Confirm
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Confirmation Modal -->
    <div id="customConfirmModal" class="modal" style="z-index: 999999;">
        <div class="modal-content confirm-modal-content">
            <i class="fas fa-question-circle confirm-icon" id="confirmIcon"></i>
            <div class="confirm-title" id="confirmTitle">Confirm Action</div>
            <p class="confirm-message" id="confirmMessage"></p>
            <div class="confirm-buttons">
                <button id="confirmCancelBtn" class="confirm-cancel-btn">
                    <i class="fas fa-times"></i> Cancel
                </button>
                <button id="confirmOkBtn" class="confirm-ok-btn">
                    <i class="fas fa-check"></i> Confirm
                </button>
            </div>
        </div>
    </div>

    <!-- Proof of Payment Lightbox Modal -->
    <div id="proofOfPaymentModal" class="modal" style="z-index: 99999;">
        <div class="modal-content" style="max-width: 480px; padding: 0; overflow: hidden; text-align: center;">
            <div
                style="padding: 18px 22px; border-bottom: 1px solid var(--border-color); display: flex; justify-content: space-between; align-items: center;">
                <h3 style="margin: 0; font-size: 16px; color: var(--text-primary);">
                    <i class="fas fa-receipt" style="color: var(--accent-primary); margin-right: 8px;"></i>
                    Proof of Payment <span id="popOrderNum"
                        style="color: var(--text-secondary); font-weight: 400; font-size: 13px;"></span>
                </h3>
                <span class="close" onclick="closeProofOfPaymentModal()" style="position: static;">&times;</span>
            </div>
            <div style="padding: 20px; background: var(--bg-primary);">
                <img id="popImage" src="" alt="Proof of Payment"
                    style="max-width: 100%; max-height: 65vh; border-radius: 10px; box-shadow: var(--shadow-lg); display: block; margin: 0 auto;">
                <div id="popError"
                    style="display:none; padding: 30px; color: var(--text-secondary); flex-direction: column; align-items: center; gap: 12px; text-align:center;">
                    <i class="fas fa-image" style="font-size: 40px; opacity: 0.3;"></i>
                    <p style="margin:0;">Image failed to load. The file may not exist on the server.</p>
                    <code id="popUrlNote"
                        style="font-size:10px; color:var(--text-muted); word-break:break-all; max-width:400px; display:block;"></code>
                    <a id="popDownloadLink" href="#" target="_blank"
                        style="display:inline-flex; align-items:center; gap:6px; background: var(--accent-primary); color:#fff; padding: 8px 18px; border-radius: 8px; font-size: 13px; font-weight: 700; text-decoration: none;">
                        <i class="fas fa-external-link-alt"></i> Open in New Tab
                    </a>
                </div>
            </div>
        </div>
    </div>

    <script>
        // PHP-generated base URL for uploads — handles any subfolder configuration automatically
        const POP_UPLOADS_BASE = '<?php
        $docRoot = rtrim(str_replace("\\", "/", $_SERVER["DOCUMENT_ROOT"]), "/");
        $scriptDir = rtrim(str_replace("\\", "/", dirname(__FILE__)), "/");
        $appRelPath = str_replace($docRoot, "", $scriptDir);
        $appRelPath = trim($appRelPath, "/");
        echo ($appRelPath ? "/" . $appRelPath . "/" : "/");
        ?>';

        function viewProofOfPayment(url, orderNum) {
            if (!url) return;

            const img = document.getElementById('popImage');
            const errDiv = document.getElementById('popError');
            const dlLink = document.getElementById('popDownloadLink');
            const urlNote = document.getElementById('popUrlNote');

            // Reset state first
            img.style.display = 'block';
            errDiv.style.display = 'none';
            if (dlLink) dlLink.href = url;
            if (urlNote) urlNote.textContent = url;

            // Re-attach onerror EVERY time (it gets nulled after first fire)
            img.onerror = function () {
                this.onerror = null;
                this.style.display = 'none';
                errDiv.style.display = 'flex';
            };

            img.src = url;
            document.getElementById('popOrderNum').textContent = '\u2014 ' + orderNum;
            document.getElementById('proofOfPaymentModal').style.display = 'flex';
        }

        function closeProofOfPaymentModal() {
            document.getElementById('proofOfPaymentModal').style.display = 'none';
            const img = document.getElementById('popImage');
            img.onerror = null;
            img.src = '';
        }

        document.getElementById('proofOfPaymentModal')?.addEventListener('click', function (e) {
            if (e.target === this) closeProofOfPaymentModal();
        });
    </script>

    <!-- PHP data init only; all JS logic is in functionality.js -->
    <script>
        const variantsData = <?php echo json_encode($variantsData); ?>;
        const activePromos = <?php echo json_encode($activePromos); ?>;
        const initialCartState = <?php echo json_encode($saved_cart_session); ?>;
        const dbPaymentMethods = <?php echo json_encode($payment_methods); ?>;
        const posPaymentLabels = <?php echo json_encode($payment_method_labels); ?>;
        const freebieVariants = <?php echo json_encode($freebies); ?>;
        const SHOES_CATEGORY_ID = 1; // ID for Shoes category

        // Exchange Data
        const isExchange = <?php echo $is_exchange ? 'true' : 'false'; ?>;
        const exchangeItemId = <?php echo json_encode($exchange_item_id); ?>;
        const exchangeSaleId = <?php echo json_encode($exchange_sale_id); ?>;
        const exchangeCredit = <?php echo json_encode($exchange_credit); ?>;
        const exchangeOrigSku = <?php echo json_encode($exchange_orig_sku); ?>;

        function confirmCancelExchange(itemId, saleId) {
            showConfirmModal(
                "Exit Exchange Mode? The item return will remain validly recorded as RETURNED.",
                function () {
                    window.location.href = 'POS.php';
                },
                {
                    title: "Exit Exchange Mode",
                    icon: "fa-exchange-alt",
                    iconColor: "#3498db",
                    okLabel: "Exit Exchange Mode",
                    okIcon: "fa-arrow-left"
                }
            );
        }

        <?php if ($receipt_data): ?>window.posReceiptReady = true; <?php endif; ?>
    </script>

    <script>
        window.addEventListener('DOMContentLoaded', function () {
            const params = new URLSearchParams(window.location.search);
            if (params.get('tab') === 'orders') {
                document.querySelectorAll('.pos-main-tab').forEach(t => t.classList.remove('active'));
                document.querySelectorAll('.pos-tab-content-area').forEach(c => c.style.display = 'none');

                const ordersTab = document.querySelector('[data-target="pos-manage-orders-tab"]');
                const ordersContent = document.getElementById('pos-manage-orders-tab');
                if (ordersTab) ordersTab.classList.add('active');
                if (ordersContent) ordersContent.style.display = 'block';
            }
        });
    </script>


    <script src="store/includes/chat_media_viewer.js?v=<?php echo time(); ?>"></script>
    <script src="functionality.js?v=<?php echo time(); ?>"></script>

    <!--  Inventory audit lock modal (rendered dynamically & updated real-time) -->
    <div id="sodModal" class="modal"
        style="display: <?php echo $show_audit_lock ? 'block' : 'none'; ?>; position: fixed; z-index: 9999; left: 0; top: 0; width: 100%; height: 100%; overflow: hidden; background-color: rgba(0,0,0,0.8); backdrop-filter: blur(8px);">
        <div class="modal-content"
            style="background-color: #fff; margin: 15% auto; padding: 40px; border: none; width: 450px; border-radius: 16px; text-align: center; box-shadow: 0 10px 40px rgba(0,0,0,0.3); animation: slideDown 0.4s cubic-bezier(0.18, 0.89, 0.32, 1.28);">
            <div
                style="background: #fff5f5; color: #c11b17; width: 80px; height: 80px; line-height: 80px; border-radius: 50%; font-size: 32px; margin: 0 auto 25px; border: 4px solid #fed7d7;">
                <i class="fas fa-lock"></i>
            </div>
            <h2 style="margin-bottom: 15px; color: #2d3748; font-weight: 700;">Inventory Audit Required</h2>
            <p id="sodModalMessage" style="color: #4a5568; line-height: 1.6; margin-bottom: 30px; font-size: 16px;">
                <?php echo htmlspecialchars($audit_lock_message); ?>
            </p>
            <div style="display: flex; flex-direction: column; gap: 12px;">
                <button type="button" id="sodActionButton" class="btn btn-primary" onclick="showInventoryStaffValidation()"
                    style="padding: 14px; border-radius: 10px; font-weight: 600; border: none;">
                    <i class="fas fa-clipboard-check" style="margin-right: 8px;"></i> Perform Start of Day (SOD)
                </button>
                <div id="inventoryStaffValidation"
                    style="display:none; padding:10px 12px; border:1px solid rgba(230,126,34,.4); border-radius:8px; background:#fff7ed; color:#9a3412; font-size:13px; line-height:1.45;">
                    <i class="fas fa-info-circle" style="margin-right:5px;"></i>
                    Inventory Staff has not yet completed the SOD. Please wait for the Inventory Staff to complete the
                    required audit before continuing.
                </div>
                <button type="button" class="btn btn-secondary" data-lock-back="true"
                    onclick="window.history.back();"
                    style="padding: 12px 14px; border-radius: 10px; font-weight: 600; border: none;">
                    <i class="fas fa-arrow-left" style="margin-right: 8px;"></i> Back
                </button>
            </div>
        </div>
    </div>
    <script>
        function showInventoryStaffValidation() {
            const validation = document.getElementById('inventoryStaffValidation');
            const msgElem = document.getElementById('sodModalMessage');
            const currentRole = <?php echo json_encode(strtoupper($Role ?? '')); ?>;

            if (currentRole !== 'INVENTORY_STAFF') {
                if (msgElem) {
                    msgElem.textContent = 'Inventory Staff has not yet completed the SOD. Cashiers and Admins are not allowed to complete or continue the SOD process.';
                }
                if (validation) {
                    validation.style.display = 'block';
                    validation.innerHTML = '<i class="fas fa-info-circle" style="margin-right:5px;"></i> Inventory Staff has not yet completed the SOD. Cashiers and Admins are not allowed to complete or continue the SOD process.';
                }
                return;
            }

            if (validation) {
                validation.style.display = 'block';
                validation.innerHTML = '<i class="fas fa-info-circle" style="margin-right:5px;"></i> SOD/EOD audit is the responsibility of the Inventory Staff. Please ask the Inventory Staff to complete the required audit.';
            }
        }

        const posSodLockEnabled = <?php echo ($show_audit_lock && !in_array($Role, ['INVENTORY_STAFF'], true)) ? 'true' : 'false'; ?>;

        document.addEventListener('click', function (event) {
            const modal = document.getElementById('sodModal');
            if (!posSodLockEnabled || !modal || modal.style.display === 'none') {
                return;
            }

            if (
                event.target.closest('#sodModal') ||
                event.target.closest('#sodActionButton') ||
                event.target.closest('#inventoryStaffValidation') ||
                event.target.closest('[data-lock-back="true"]')
            ) {
                return;
            }

            event.preventDefault();
            event.stopPropagation();
            modal.style.display = 'block';
            document.body.style.overflow = 'hidden';
            showInventoryStaffValidation();
        }, true);

        document.addEventListener('keydown', function (event) {
            if (!posSodLockEnabled) {
                return;
            }

            if (event.key === 'Escape' || event.key === 'Tab') {
                event.preventDefault();
                event.stopPropagation();
                showInventoryStaffValidation();
            }
        });

        // Real-time Audit Status Polling
        (function initAuditStatusRealtime() {
            function checkAuditStatusRealtime() {
                fetch('ajax_check_audit_status.php')
                    .then(res => res.json())
                    .then(data => {
                        const modal = document.getElementById('sodModal');
                        const msgElem = document.getElementById('sodModalMessage');
                        if (!modal) return;

                        if (data.show_audit_lock) {
                            if (msgElem && data.audit_lock_message) {
                                msgElem.textContent = data.audit_lock_message;
                            }
                            modal.style.display = 'block';
                            document.body.style.overflow = 'hidden';
                        } else {
                            modal.style.display = 'none';
                            document.body.style.overflow = 'auto';
                        }
                    })
                    .catch(err => console.error('Real-time audit status check failed:', err));
            }

            // Poll every 5 seconds silently
            setInterval(checkAuditStatusRealtime, 5000);
        })();
    </script>
    <style>
        <?php if ($show_audit_lock): ?>
            body {
                overflow: hidden;
            }

        <?php endif; ?>

        @keyframes slideDown {
            from {
                opacity: 0;
                transform: translateY(-50px);
            }

            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
    </style>
</body>

<!-- Star Rating Filter -->
<script>
    function filterReviewsByStar(starVal) {
        var table = document.getElementById('reviewsTable');
        if (!table) return;
        var rows = table.querySelectorAll('tbody tr[data-rating]');
        var searchBox = document.getElementById('orderSearchBox');
        var query = searchBox ? searchBox.value.toLowerCase() : '';

        document.querySelectorAll('.star-filter-btn').forEach(function (btn) {
            btn.classList.toggle('active', btn.getAttribute('data-rating') === starVal);
        });

        var visibleCount = 0;
        rows.forEach(function (row) {
            var rowRating = row.getAttribute('data-rating');
            var starMatch = starVal === 'all' || rowRating === starVal;
            var textMatch = query === '' || row.innerText.toLowerCase().includes(query);
            if (starMatch && textMatch) {
                row.classList.remove('review-hidden');
                visibleCount++;
            } else {
                row.classList.add('review-hidden');
            }
        });

        var emptyRow = document.getElementById('noReviewsMatchRow');
        if (emptyRow) {
            emptyRow.classList.toggle('review-hidden', !(visibleCount === 0 && rows.length > 0));
        }
    }
</script>

<!-- Active Orders Status Filter (works together with the #orderSearchBox customer search) -->
<script>
    function applyOrderStatusFilter() {
        var select = document.getElementById('orderStatusFilter');
        var table = document.getElementById('activeOrdersTable');
        if (!select || !table) return;

        var rows = table.querySelectorAll('tbody tr[data-status]');
        var counts = {};
        var total = 0;
        rows.forEach(function (row) {
            var st = row.getAttribute('data-status');
            counts[st] = (counts[st] || 0) + 1;
            total++;
        });

        // Per-status counts: e.g. "Payment Verification (3)"
        for (var j = 0; j < select.options.length; j++) {
            var opt = select.options[j];
            if (opt.value === 'all') {
                opt.textContent = 'All Statuses (' + total + ')';
            } else {
                opt.textContent = (opt.getAttribute('data-label') || opt.value) + ' (' + (counts[opt.value] || 0) + ')';
            }
        }

        var selected = select.value;
        var searchBox = document.getElementById('orderSearchBox');
        var query = searchBox ? searchBox.value.trim().toLowerCase() : '';
        var visible = 0;

        rows.forEach(function (row) {
            var statusMatch = selected === 'all' || row.getAttribute('data-status') === selected;
            var textMatch = query === '' || row.innerText.toLowerCase().indexOf(query) !== -1;
            // Status hiding uses a class, the text search uses inline display,
            // so both filters stack no matter which handler runs last.
            row.classList.toggle('order-status-filter-hidden', !statusMatch);
            row.style.display = textMatch ? '' : 'none';
            if (statusMatch && textMatch) visible++;
        });

        select.classList.toggle('is-filtered', selected !== 'all');

        var msgRow = document.getElementById('orderStatusNoMatchRow');
        if (!msgRow && rows.length > 0) {
            msgRow = document.createElement('tr');
            msgRow.id = 'orderStatusNoMatchRow';
            msgRow.innerHTML = '<td colspan="6" style="padding: 40px 14px; text-align: center; color: var(--text-secondary) !important; background: var(--bg-card) !important;">' +
                '<i class="fas fa-filter" style="display:block; font-size: 2rem; margin-bottom: 10px; opacity: 0.2;"></i>' +
                '<span style="font-size: 13px; font-weight: 500;">No orders match the current status or search filter.</span></td>';
            table.querySelector('tbody').appendChild(msgRow);
        }
        if (msgRow) msgRow.style.display = (rows.length > 0 && visible === 0) ? '' : 'none';
    }

    (function initOrderStatusFilter() {
        var select = document.getElementById('orderStatusFilter');
        var searchBox = document.getElementById('orderSearchBox');
        if (select) select.addEventListener('change', applyOrderStatusFilter);
        if (searchBox) searchBox.addEventListener('input', applyOrderStatusFilter);
        applyOrderStatusFilter();
    })();
</script>

<!-- Auto-refresh Active Orders Table via AJAX Polling -->
<script>
    (function initPOSAutoRefresh() {
        function fetchActiveOrders() {
            const tableBody = document.querySelector('#activeOrdersTable tbody');
            if (!tableBody) return;

            // Don't auto-refresh if a modal is currently open over it
            if (document.querySelector('.modal-overlay.active')) return;

            fetch('ajax_active_orders.php')
                .then(res => res.text())
                .then(html => {
                    if (html.trim() !== '') {
                        tableBody.innerHTML = html;
                        // Re-apply the status filter + customer search to the freshly rendered rows
                        if (typeof applyOrderStatusFilter === 'function') applyOrderStatusFilter();
                    }
                })
                .catch(err => console.error('Active orders refresh failed:', err));
        }

        // Poll every 10 seconds silently
        setInterval(fetchActiveOrders, 10000);

        // POS header search clear toggle
        var posSearchInput = document.getElementById('orderSearchBox') || document.getElementById('searchBox');
        var posClearBtn = document.getElementById('posClearSearchBtn');
        if (posSearchInput && posClearBtn) {
            posSearchInput.addEventListener('input', function () {
                posClearBtn.style.display = this.value.trim() ? 'inline-flex' : 'none';
            });
        }
    })();
</script>

</html>