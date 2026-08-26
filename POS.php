<?php
session_start();
date_default_timezone_set('Asia/Manila');
if (empty($_SESSION['User_id'])) {
    header("Location: login.php");
    exit;
}


require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

if (!function_exists('pos_resolve_product_image_url')) {
    function pos_resolve_product_image_url($candidate, $productId = 0)
    {
        $candidate = trim((string) ($candidate ?? ''));
        if (!empty($candidate)) {
            if (filter_var($candidate, FILTER_VALIDATE_URL)) {
                return $candidate;
            }
            $relativePath = ltrim($candidate, '/');
            if (strpos($relativePath, 'INVENTORY_SYSTEM/') === 0) {
                $relativePath = substr($relativePath, strlen('INVENTORY_SYSTEM/'));
            }
            if (file_exists(__DIR__ . '/' . $relativePath)) {
                return '/INVENTORY_SYSTEM/' . $relativePath;
            }
            if (file_exists(__DIR__ . '/store/' . $relativePath)) {
                return '/INVENTORY_SYSTEM/store/' . $relativePath;
            }
            if (file_exists(__DIR__ . '/IMAGES/' . basename($relativePath))) {
                return '/INVENTORY_SYSTEM/IMAGES/' . basename($relativePath);
            }
        }
        $defaults = [
            '/INVENTORY_SYSTEM/IMAGES/nm1.jpg',
            '/INVENTORY_SYSTEM/IMAGES/nm2.jpg',
            '/INVENTORY_SYSTEM/IMAGES/nm3.jpg',
            '/INVENTORY_SYSTEM/IMAGES/ns1.jpg',
            '/INVENTORY_SYSTEM/IMAGES/ns2.jpg',
            '/INVENTORY_SYSTEM/IMAGES/shoecutout.png'
        ];
        $idx = ($productId > 0) ? ($productId % count($defaults)) : 0;
        return $defaults[$idx];
    }
}

$Username = $_SESSION['Username'] ?? '';
$User_id = $_SESSION['User_id'];
$First_Name = $_SESSION['First_Name'] ?? '';
$Last_Name = $_SESSION['Last_Name'] ?? '';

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
        'store_contact' => '09XX-XXX-XXXX',
        'receipt_header' => 'Premium Sneakers & Streetwear',
        'receipt_footer' => "NO REFUND • NO EXCHANGE\nThank you for shopping!"
    ];
}

// 2. Fetch Active Promotions
$today = date('Y-m-d');
$promoQuery = $conn->prepare("
    SELECT p.*, GROUP_CONCAT(pp.Product_ID) as Product_IDs
    FROM promotions p
    LEFT JOIN promotion_products pp ON p.Promo_ID = pp.Promo_ID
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
                        INSERT INTO customer (First_Name, Last_Name, Gender, Delivery_Address, FB_Name, Contact_Number, FB_Link)
                        VALUES (?, ?, ?, ?, ?, ?, ?)
                    ");
                    $custStmt->execute([
                        $customerData['first_name'] ?? null,
                        $customerData['last_name'] ?? null,
                        $customerData['gender'] ?? null,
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

            $reference_number = $_POST['reference_number'] ?? null;

            // Parse exchange parameters from the request
            $is_exchange_post = !empty($_POST['is_exchange']) ? 1 : 0;
            $exchange_item_id_post = $is_exchange_post ? $_POST['exchange_item_id'] : null;
            $exchange_credit_post = $is_exchange_post ? (float) $_POST['exchange_credit'] : 0.00;
            $exchange_difference_post = $is_exchange_post ? (float) $_POST['exchange_difference'] : 0.00;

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
                    (Transaction_Number, Customer_ID, User_ID, Subtotal, Total, Amount_Paid, Change_Amount, Discount, Discount_Type, Discount_Amount, Promo_Discount, is_Online, Payment_Method, Reference_Number, Status)
                    VALUES 
                    (:sale_number, :customer_id, :user_id, :subtotal, :total, :amount_paid, :change_amount, :discount, :discount_type, :discount_amount, :promo_discount, :is_online, :payment_method, :reference_number, :sale_status)
                ");
                $saleStmt->bindParam(':sale_number', $sale_number);
                $saleStmt->bindParam(':customer_id', $customer_id);
                $saleStmt->bindParam(':user_id', $User_id);
                $saleStmt->bindParam(':subtotal', $subtotal);
                $saleStmt->bindParam(':total', $total);
                $saleStmt->bindParam(':amount_paid', $amount_paid);
                $saleStmt->bindParam(':change_amount', $change_amount);
                $saleStmt->bindParam(':discount', $discount);
                $saleStmt->bindParam(':discount_type', $discount_type);
                $saleStmt->bindParam(':discount_amount', $discount_amount);
                $saleStmt->bindParam(':promo_discount', $promo_discount);
                $saleStmt->bindParam(':is_online', $is_online);
                $saleStmt->bindParam(':payment_method', $payment_method);
                $saleStmt->bindParam(':reference_number', $reference_number);
                $saleStmt->bindParam(':sale_status', $sale_status);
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
                    INSERT INTO sales_item (Sale_ID, Variant_ID, Quantity, Price, Status)
                    VALUES (?, ?, ?, ?, 'SOLD')
                ");
            }

            foreach ($cartItems as &$item) {
                $prev_stock_stmt = $conn->prepare("SELECT Quantity_In_Stock FROM inventory WHERE Variant_ID = ?");
                $prev_stock_stmt->execute([$item['variant_id']]);
                $prev_stock = (int) $prev_stock_stmt->fetchColumn();
                $new_stock = $prev_stock - (int) $item['quantity'];

                if ($new_stock < 0) {
                    throw new Exception("Insufficient stock for item: " . htmlspecialchars($item['name']));
                }

                if (!$is_exchange_post) {
                    $itemStmt->execute([$sale_id, $item['variant_id'], $item['quantity'], $item['price']]);
                }
                $stockStmt->execute([$item['quantity'], $item['variant_id']]);
                if ($stockStmt->rowCount() !== 1) {
                    throw new Exception("Failed to update stock for item: " . htmlspecialchars($item['name']));
                }
                $tranDetailsStmt->execute([$Activity_ID, $item['variant_id'], $item['quantity'], $prev_stock, $new_stock, $item['price']]);

                // Track if item has a promo for receipt display
                $pv_stmt = $conn->prepare("SELECT Product_ID FROM product_variants WHERE Variant_ID = ?");
                $pv_stmt->execute([$item['variant_id']]);
                $productId = $pv_stmt->fetchColumn();
                $item['promo_name'] = null;
                if ($productId) {
                    foreach ($activePromos as $p) {
                        $pids = explode(',', $p['Product_IDs'] ?? '');
                        if (in_array($productId, $pids)) {
                            $item['promo_name'] = $p['Promo_Name'];
                            break;
                        }
                    }

                    // Increment Qty_Used for active PROMOTIONAL_PRICE promos covering this product
                    $conn->prepare("
                        UPDATE promotion_products pp
                        JOIN promotions pr ON pp.Promo_ID = pr.Promo_ID
                        SET pp.Qty_Used = pp.Qty_Used + ?
                        WHERE pp.Product_ID = ?
                          AND pr.Is_Active = 1
                          AND UPPER(pr.Discount_Type) = 'PROMOTIONAL_PRICE'
                          AND pp.Qty_Limit IS NOT NULL
                    ")->execute([$item['quantity'], $productId]);
                }
            }
            unset($item);

            $conn->commit();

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
            $clearStmt = $conn->prepare("DELETE FROM pos_cart_sessions WHERE user_id = ?");
            $clearStmt->execute([$User_id]);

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
                'is_exchange' => $is_exchange_post,
                'original_sale_number' => $original_sale_number,
                'returned_items' => $returned_items,
                'replacement_items' => $replacement_items,
                'exchange_credit' => $exchange_credit_post,
                'exchange_difference' => $exchange_difference_post
            ];

        } catch (Exception $e) {
            $conn->rollBack();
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
        WHERE p.Status = 'ACTIVE' AND c.Category_Name != 'Sock-Freebies'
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
} catch (PDOException $e) {
    $variantsData = [];
}

// ── Get categories ──
$categories = [];
try {
    $categories = $conn->query("
        SELECT Category_ID, Category_Name FROM category ORDER BY Category_Name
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
            IFNULL(i.Quantity_In_Stock, 0) as Stock,
            c.Category_ID, c.Category_Name
        FROM product_variants pv
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        INNER JOIN category c ON p.Category_ID = c.Category_ID
        LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
        LEFT JOIN sizes s ON pv.Size_ID = s.Size_ID
        LEFT JOIN colors co ON pv.Color_ID = co.Color_ID
        WHERE p.Selling_Price = 0 AND (c.Category_Name = 'Socks' OR c.Category_Name = 'Sock-Freebies')
        AND p.Status = 'ACTIVE' AND i.Quantity_In_Stock > 0
        ORDER BY RAND()
        LIMIT 1
    ");
    $freebies = $freeStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $freebies = [];
}

// ── Get Payment Methods from DB ──
$payment_methods = [];
try {
    $stmt = $conn->query("SHOW COLUMNS FROM sales WHERE Field = 'Payment_Method'");
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row && preg_match("/^enum\('(.*)'\)$/", $row['Type'], $matches)) {
        $payment_methods = explode("','", $matches[1]);
    }
} catch (Exception $e) {
}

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
        ORDER BY s.Sale_Date DESC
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
            pr.Review_ID, pr.Rating, pr.Comment, pr.Created_At,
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
</head>

<body class="pos-page">
    <?php include 'includes/sidebar.php'; ?>

    <div class="main-content pos-v2-main-wrapper">
        <!-- ── Standard Page Header (matching dashboard header) ── -->
        <div class="page-header">
            <h1 class="page-title">Point of Sale</h1>
            <div class="header-right" style="display: flex; align-items: center; gap: 15px;">
                <span class="user-name"><?php echo htmlspecialchars($First_Name . ' ' . $Last_Name); ?></span>
                <span class="role-badge <?php echo strtolower($Role); ?>"><?php echo $Role; ?></span>
                <?php include 'includes/notif_bell.php'; ?>
            </div>
        </div>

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
        <div class="pos-main-tabs"
            style="margin: 0 14px 12px; display: flex; gap: 4px; border-bottom: 2px solid var(--border-color);">
            <button class="pos-main-tab active" data-target="pos-new-sale-tab"
                style="padding: 6px 14px; background: none; border: none; font-size: 0.8rem; font-weight: 600; cursor: pointer; transition: 0.2s;"><i
                    class="fas fa-cash-register" style="margin-right: 7px;"></i>New Sale</button>
            <button class="pos-main-tab" data-target="pos-manage-orders-tab"
                style="padding: 6px 14px; background: none; border: none; font-size: 0.8rem; font-weight: 600; cursor: pointer; transition: 0.2s;"><i
                    class="fas fa-truck-fast" style="margin-right: 7px;"></i>Online Ordering Tracking <span
                    id="onlineOrderBadge"
                    style="display:<?php echo $active_orders_count > 0 ? 'inline-block' : 'none'; ?>; background:var(--status-error); color:white; padding:1px 7px; border-radius:10px; font-size:11px; margin-left:5px; font-weight:bold;"><?php echo $active_orders_count; ?></span></button>
        </div>

        <div id="pos-new-sale-tab" class="pos-tab-content-area" style="display: block;">
            <div class="pos-v2-content">
                <!-- ════ PRODUCTS PANEL ════ -->
                <div class="products-panel">
                    <div class="panel-header">
                        <div class="panel-title-group">
                            <span class="panel-icon"></span>
                            <h2 class="panel-title">Products</h2>
                            <span class="item-count-badge"><?php echo count($products); ?> items</span>
                        </div>

                        <div class="pos-search-v2">
                            <i class="fas fa-search search-icon"></i>
                            <input type="text" class="search-box-v2" id="searchBox"
                                placeholder="Search by name, brand, barcode, or SKU... (F2)">
                        </div>
                    </div>

                    <!-- Category Tabs -->
                    <div class="category-tabs-v2">
                        <button class="cat-tab active" data-category="all">All</button>
                        <?php foreach ($categories as $cat): ?>
                            <button class="cat-tab" data-category="<?php echo $cat['Category_ID']; ?>">
                                <?php echo htmlspecialchars($cat['Category_Name']); ?>
                            </button>
                        <?php endforeach; ?>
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
                                ?>
                                <div class="product-card-v2" data-category-id="<?php echo $p['Category_ID']; ?>"
                                    data-category-name="<?php echo addslashes(htmlspecialchars_decode($p['Category_Name'])); ?>"
                                    data-sizes="<?php echo addslashes(htmlspecialchars_decode($p['Sizes'] ?? '')); ?>"
                                    data-product-id="<?php echo $p['Product_ID']; ?>"
                                    data-brand="<?php echo addslashes(htmlspecialchars_decode($p['Brand'])); ?>"
                                    data-name="<?php echo addslashes(htmlspecialchars_decode($p['Product_Name'])); ?>"
                                    data-sku="<?php echo addslashes(htmlspecialchars_decode($p['SKU'] ?? '')); ?>"
                                    data-barcode="<?php echo addslashes(htmlspecialchars_decode($p['Barcodes'] ?? '')); ?>">

                                    <div class="card-image-area">
                                        <?php if (!empty($imgSrc) && $imgSrc !== '/INVENTORY_SYSTEM/IMAGES/placeholder.png'): ?>
                                            <img src="<?php echo htmlspecialchars($imgSrc); ?>"
                                                alt="<?php echo htmlspecialchars($p['Product_Name']); ?>" class="product-img-v2"
                                                onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';">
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
                                                <i class="fas fa-plus"></i>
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
                            <span class="cart-icon-v2">🛒</span>
                            <h2 class="cart-title-v2">Cart</h2>
                            <span class="cart-badge-v2" id="cartItemCount">0</span>
                        </div>
                        <div class="cart-actions-v2">
                            <button class="cart-btn-v2" id="addDiscountBtn" title="Discount (%D)">
                                % Disc
                            </button>
                            <button class="cart-btn-v2 delete" id="clearCartBtn" title="Clear (F9)">
                                Clear
                            </button>
                        </div>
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

                        <!-- Order Type Selector -->
                        <div class="order-type-v2">
                            <label class="order-type-btn-v2">
                                <input type="radio" name="order_type" value="walk-in" checked>
                                <div class="order-type-content">
                                    <span>🚶</span> Walk-in
                                </div>
                            </label>
                            <!-- <label class="order-type-btn-v2">
                                <input type="radio" name="order_type" value="online">
                                <div class="order-type-content">
                                    <span>📦</span> Online
                                </div>
                            </label> -->
                        </div>

                        <button class="checkout-btn-v2" id="checkoutBtn" disabled>
                            <span>→ Proceed to Checkout</span>
                        </button>
                    </div>
                </div>
            </div>
        </div> <!-- End pos-new-sale-tab -->

        <!-- MANAGE ORDERS TAB CONTENT -->
        <div id="pos-manage-orders-tab" class="pos-tab-content-area" style="display: none; padding: 0 28px;">
            <div class="orders-panel"
                style="background: var(--bg-card); border: 1px solid var(--border-color); border-radius: 12px; height: calc(100vh - 160px); display: flex; flex-direction: column;">
                <div class="panel-header"
                    style="padding: 12px 16px; border-bottom: 1px solid var(--border-color); display: flex; align-items: center; justify-content: space-between; gap: 15px;">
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

                    <div style="display: flex; align-items: center; gap: 15px; flex: 1; justify-content: flex-end;">
                        <div class="pos-search-v2"
                            style="width: 220px; margin: 0; background: var(--bg-primary); border: 1px solid var(--border-color); border-radius: 6px;">
                            <i class="fas fa-search search-icon" style="color: var(--text-secondary);"></i>
                            <input type="text" class="search-box-v2" id="orderSearchBox"
                                placeholder="Search orders, customers..."
                                style="background: transparent; color: var(--text-primary); border: none; font-size: 11px;">
                        </div>
                    </div>
                </div>

                <!-- ORDER TRACKING SUB-TABS -->
                <div class="order-sub-tabs"
                    style="display: flex; padding: 8px 16px; background: rgba(0,0,0,0.05); border-bottom: 1px solid var(--border-color); gap: 8px;">
                    <button class="order-sub-tab active" data-tab="active" onclick="switchOrderSubTab('active')"
                        id="activeTabBtn"
                        style="padding: 5px 12px; border-radius: 6px; border: none; background: var(--accent-primary); color: white; cursor: pointer; font-weight: 600; font-size: 12px; display: flex; align-items: center; gap: 6px;">
                        Active Orders <span class="tab-count"
                            style="background: rgba(255,255,255,0.2); padding: 1px 6px; border-radius: 8px; font-size: 10px;"><?php echo count($online_orders_active); ?></span>
                    </button>
                    <button class="order-sub-tab" data-tab="history" onclick="switchOrderSubTab('history')"
                        id="historyTabBtn"
                        style="padding: 5px 12px; border-radius: 6px; border: 1px solid var(--border-color); background: var(--bg-card); color: var(--text-secondary); cursor: pointer; font-weight: 600; font-size: 12px; display: flex; align-items: center; gap: 6px;">
                        Order History <span class="tab-count"
                            style="background: rgba(0,0,0,0.1); padding: 1px 6px; border-radius: 8px; font-size: 10px;"><?php echo count($online_orders_history); ?></span>
                    </button>
                    <button class="order-sub-tab" data-tab="reviews" onclick="switchOrderSubTab('reviews')"
                        id="reviewsTabBtn"
                        style="padding: 5px 12px; border-radius: 6px; border: 1px solid var(--border-color); background: var(--bg-card); color: var(--text-secondary); cursor: pointer; font-weight: 600; font-size: 12px; display: flex; align-items: center; gap: 6px;">
                        <i class="fas fa-star" style="color:#f1c40f;"></i> Customer Reviews
                        <span class="tab-count"
                            style="background: rgba(0,0,0,0.1); padding: 1px 6px; border-radius: 8px; font-size: 10px;"><?php echo $total_reviews; ?></span>
                    </button>
                </div>

                <div class="orders-table-wrapper"
                    style="flex: 1; overflow-y: auto; padding: 0; background: var(--bg-card);">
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
                            padding: 8px 14px;
                            font-weight: 700;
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
                            background: var(--bg-primary) !important;
                            transform: none !important;
                        }

                        .pos-orders-table td {
                            padding: 8px 14px;
                            vertical-align: middle;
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

                        .action-btn {
                            width: 36px;
                            height: 36px;
                            border-radius: 8px;
                            border: 1px solid
                                <?php echo $c_border; ?>
                            ;
                            display: flex;
                            align-items: center;
                            justify-content: center;
                            cursor: pointer;
                            transition: 0.2s;
                            background:
                                <?php echo $c_bg_alt; ?>
                            ;
                            color:
                                <?php echo $c_muted; ?>
                            ;
                        }

                        .action-btn.primary {
                            background: rgba(37, 99, 235, 0.1);
                            color: #3b82f6;
                            border-color: rgba(37, 99, 235, 0.3);
                        }

                        .action-btn.success {
                            background: rgba(22, 163, 74, 0.1);
                            color: #16a34a;
                            border-color: rgba(22, 163, 74, 0.3);
                        }

                        .action-btn.danger {
                            background: rgba(220, 38, 38, 0.1);
                            color: #ef4444;
                            border-color: rgba(220, 38, 38, 0.3);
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
                                                    <button class="action-btn primary"
                                                        onclick="viewProofOfPayment('<?php echo htmlspecialchars($fullProofUrl, ENT_QUOTES); ?>', '<?php echo htmlspecialchars($order['Transaction_Number']); ?>')"
                                                        title="View Proof of Payment"
                                                        style="width: auto; padding: 0 12px; gap: 6px; font-size: 12px; font-weight: 600;">
                                                        <i class="fas fa-receipt"></i> View
                                                    </button>
                                                <?php else: ?>
                                                    <span style="font-size: 12px; color: <?php echo $c_muted; ?>;">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td style="text-align: right;">
                                                <div style="display: flex; gap: 8px; justify-content: flex-end;"
                                                    onclick="event.stopPropagation()">
                                                    <button class="action-btn primary"
                                                        onclick="openOrderDetailsWithStatusSelector(<?php echo $order['Sale_ID']; ?>, '<?php echo $order['Status']; ?>')"
                                                        title="Update Order Status"><i class="fas fa-pen"></i></button>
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
                                                    <button class="action-btn primary"
                                                        onclick="viewSaleDetails(<?php echo $order['Sale_ID']; ?>)"
                                                        title="View Order"><i class="fas fa-eye"></i></button>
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
                                    foreach ($customer_reviews as $r): ?>
                                        <tr data-rating="<?php echo (int) $r['Rating']; ?>">
                                            <td style="font-weight:700;">
                                                <?php echo htmlspecialchars($r['Transaction_Number']); ?>
                                            </td>
                                            <td><?php echo htmlspecialchars($r['Customer_Name']); ?></td>
                                            <td>
                                                <?php echo htmlspecialchars($r['Brand'] . ' ' . $r['Product_Name']); ?><br>
                                                <small
                                                    style="color:var(--text-secondary);"><?php echo htmlspecialchars($r['SKU']); ?></small>
                                            </td>
                                            <td style="color:#f1c40f; white-space:nowrap;">
                                                <?php echo str_repeat('★', (int) $r['Rating']) . str_repeat('☆', 5 - (int) $r['Rating']); ?>
                                            </td>
                                            <td style="max-width:280px;"><?php echo htmlspecialchars($r['Comment'] ?: '—'); ?>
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

                </div>
            </div>
        </div>

    </div><!-- /.main-content -->


    <!-- ══════════════════════════════════════
         RECEIPT  (server-rendered; auto-prints)
    ══════════════════════════════════════ -->
    <?php if ($receipt_data): ?>
        <div id="receipt-print">
            <?php if (!empty($receipt_data['is_exchange'])): ?>
                <div class="receipt-header">
                    <h1 class="receipt-store-name"><?php echo strtoupper(htmlspecialchars($settings['store_name'])); ?></h1>
                    <p class="receipt-store-info"><?php echo htmlspecialchars($settings['receipt_header']); ?></p>
                    <p class="receipt-store-info"><?php echo htmlspecialchars($settings['store_address']); ?></p>
                    <p class="receipt-store-info"><?php echo htmlspecialchars($settings['store_contact']); ?></p>
                </div>

                <div class="receipt-divider"></div>
                <div class="receipt-section-title" style="text-align:center; font-weight:800; letter-spacing:0.12em;">EXCHANGE
                    RECEIPT</div>
                <div class="receipt-divider"></div>

                <div class="receipt-meta">
                    <div class="receipt-meta-row">
                        <span>Exchange No:</span>
                        <span><?php echo htmlspecialchars($receipt_data['sale_number']); ?></span>
                    </div>
                    <div class="receipt-meta-row">
                        <span>Original Sale:</span>
                        <span><?php echo htmlspecialchars($receipt_data['original_sale_number'] ?: '—'); ?></span>
                    </div>
                    <div class="receipt-meta-row">
                        <span>Date:</span>
                        <span><?php echo date('m/d/Y g:i A', strtotime($receipt_data['date'])); ?></span>
                    </div>
                    <div class="receipt-meta-row">
                        <span>Cashier:</span>
                        <span><?php echo htmlspecialchars($receipt_data['cashier']); ?></span>
                    </div>
                    <?php if ($receipt_data['payment_method'] !== 'CASH' && !empty($receipt_data['reference_number'])): ?>
                        <div class="receipt-meta-row">
                            <span>Ref No:</span>
                            <span><?php echo htmlspecialchars($receipt_data['reference_number']); ?></span>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if (!empty($receipt_data['customer_name']) && $receipt_data['customer_name'] !== 'Walk-in'): ?>
                    <div class="receipt-divider"></div>
                    <div class="receipt-section-title">Customer Details</div>
                    <div class="receipt-divider"></div>
                    <div class="receipt-meta">
                        <div class="receipt-meta-row">
                            <span>Name:</span>
                            <span><?php echo htmlspecialchars($receipt_data['customer_name']); ?></span>
                        </div>
                        <?php if (!empty($receipt_data['customer_contact'])): ?>
                            <div class="receipt-meta-row">
                                <span>Contact:</span>
                                <span><?php echo htmlspecialchars($receipt_data['customer_contact']); ?></span>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($receipt_data['customer_address'])): ?>
                            <div class="receipt-meta-row" style="align-items:flex-start">
                                <span>Address:</span>
                                <span
                                    style="text-align:right; max-width:60%"><?php echo htmlspecialchars($receipt_data['customer_address']); ?></span>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <div class="receipt-divider"></div>
                <div class="receipt-section-title">Returned Items</div>
                <div class="receipt-divider"></div>
                <div class="receipt-items">
                    <?php foreach ($receipt_data['returned_items'] as $item): ?>
                        <?php
                        $item_name = $item['Product_Name'] ?? 'Unknown';
                        $brand = $item['Brand'] ?? '';
                        $variant_info = '';
                        if (!empty($item['Size']) || !empty($item['Size_Unit']) || !empty($item['Color_Name'])) {
                            $variant_info = ' (' . trim(($item['Size'] ?? '') . ' ' . ($item['Size_Unit'] ?? '') . ' ' . ($item['Color_Name'] ?? '')) . ')';
                        }
                        $line_total = (float) $item['Price'] * (int) $item['Quantity'];
                        $full_name = strtoupper(htmlspecialchars($brand . ' ' . $item_name . $variant_info));
                        ?>
                        <div class="receipt-item-row">
                            <span class="receipt-item-name"><?php echo $full_name; ?></span>
                            <div class="receipt-item-details">
                                <span><?php echo (int) $item['Quantity']; ?> x
                                    ₱<?php echo number_format((float) $item['Price'], 2); ?></span>
                                <span>₱<?php echo number_format($line_total, 2); ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="receipt-divider"></div>
                <div class="receipt-section-title">Replacement Items</div>
                <div class="receipt-divider"></div>
                <div class="receipt-items">
                    <?php foreach ($receipt_data['replacement_items'] as $item): ?>
                        <?php
                        $item_name = $item['name'] ?? ($item['product_name'] ?? 'Unknown');
                        $brand = $item['brand'] ?? '';
                        $variant_info = '';
                        if (!empty($item['variant_display'])) {
                            $variant_info = ' (' . $item['variant_display'] . ')';
                        } elseif (!empty($item['size']) || !empty($item['color'])) {
                            $variant_info = ' (' . trim(($item['size'] ?? '') . ' ' . ($item['color'] ?? '')) . ')';
                        }
                        $line_total = (float) $item['price'] * (int) $item['quantity'];
                        $full_name = strtoupper(htmlspecialchars($brand . ' ' . $item_name . $variant_info));
                        ?>
                        <div class="receipt-item-row">
                            <span class="receipt-item-name"><?php echo $full_name; ?></span>
                            <div class="receipt-item-details">
                                <span><?php echo (int) $item['quantity']; ?> x
                                    ₱<?php echo number_format((float) $item['price'], 2); ?></span>
                                <span>₱<?php echo number_format($line_total, 2); ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="receipt-divider"></div>
                <div class="receipt-totals">
                    <div class="receipt-total-row">
                        <span>Exchange Credit:</span>
                        <span>-₱<?php echo number_format($receipt_data['exchange_credit'], 2); ?></span>
                    </div>
                    <?php if ($receipt_data['exchange_difference'] > 0): ?>
                        <div class="receipt-total-row grand-total">
                            <span>Additional Payment Due:</span>
                            <span>₱<?php echo number_format($receipt_data['exchange_difference'], 2); ?></span>
                        </div>
                    <?php elseif ($receipt_data['exchange_difference'] < 0): ?>
                        <div class="receipt-total-row grand-total">
                            <span>Exchange Difference:</span>
                            <span>-₱<?php echo number_format(abs($receipt_data['exchange_difference']), 2); ?></span>
                        </div>
                    <?php else: ?>
                        <div class="receipt-total-row grand-total">
                            <span>Even Exchange:</span>
                            <span>₱0.00</span>
                        </div>
                    <?php endif; ?>
                    <div class="receipt-divider" style="margin: 4px 0;"></div>
                    <div class="receipt-total-row">
                        <span>Payment (<?php echo strtoupper(htmlspecialchars($receipt_data['payment_method'])); ?>):</span>
                        <span>₱<?php echo number_format($receipt_data['amount_paid'], 2); ?></span>
                    </div>
                    <div class="receipt-total-row">
                        <span>Change:</span>
                        <span>₱<?php echo number_format($receipt_data['change'], 2); ?></span>
                    </div>
                </div>

                <div class="receipt-divider"></div>
                <div class="receipt-footer">
                    <?php echo nl2br(htmlspecialchars($settings['receipt_footer'])); ?>
                    <br><br>
                    *** THANK YOU ***
                </div>
            <?php else: ?>
                <div class="receipt-header">
                    <h1 class="receipt-store-name"><?php echo strtoupper(htmlspecialchars($settings['store_name'])); ?></h1>
                    <p class="receipt-store-info"><?php echo htmlspecialchars($settings['receipt_header']); ?></p>
                    <p class="receipt-store-info"><?php echo htmlspecialchars($settings['store_address']); ?></p>
                    <p class="receipt-store-info"><?php echo htmlspecialchars($settings['store_contact']); ?></p>
                </div>

                <div class="receipt-divider"></div>
                <div class="receipt-section-title"></div>
                <div class="receipt-divider"></div>

                <div class="receipt-meta">
                    <div class="receipt-meta-row">
                        <span>Transaction No:</span>
                        <span><?php echo htmlspecialchars($receipt_data['sale_number']); ?></span>
                    </div>
                    <div class="receipt-meta-row">
                        <span>Date:</span>
                        <span><?php echo date('m/d/Y g:i A', strtotime($receipt_data['date'])); ?></span>
                    </div>
                    <div class="receipt-meta-row">
                        <span>Cashier:</span>
                        <span><?php echo htmlspecialchars($receipt_data['cashier']); ?></span>
                    </div>
                    <div class="receipt-meta-row">
                        <span>Type:</span>
                        <span><?php echo htmlspecialchars($receipt_data['Activity_Type']); ?></span>
                    </div>
                    <?php if ($receipt_data['payment_method'] !== 'CASH' && !empty($receipt_data['reference_number'])): ?>
                        <div class="receipt-meta-row">
                            <span>Ref No:</span>
                            <span><?php echo htmlspecialchars($receipt_data['reference_number']); ?></span>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if (!empty($receipt_data['customer_name']) && $receipt_data['customer_name'] !== 'Walk-in'): ?>
                    <div class="receipt-divider"></div>
                    <div class="receipt-section-title">Customer Details</div>
                    <div class="receipt-divider"></div>
                    <div class="receipt-meta">
                        <div class="receipt-meta-row">
                            <span>Name:</span>
                            <span><?php echo htmlspecialchars($receipt_data['customer_name']); ?></span>
                        </div>
                        <?php if (!empty($receipt_data['customer_contact'])): ?>
                            <div class="receipt-meta-row">
                                <span>Contact:</span>
                                <span><?php echo htmlspecialchars($receipt_data['customer_contact']); ?></span>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($receipt_data['customer_address'])): ?>
                            <div class="receipt-meta-row" style="align-items:flex-start">
                                <span>Address:</span>
                                <span
                                    style="text-align:right; max-width:60%"><?php echo htmlspecialchars($receipt_data['customer_address']); ?></span>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>

                <div class="receipt-divider"></div>
                <div class="receipt-section-title">Item Details</div>
                <div class="receipt-divider"></div>

                <div class="receipt-items">
                    <?php
                    $normalItems = [];
                    $freebiesList = [];
                    foreach ($receipt_data['items'] as $item) {
                        if (!empty($item['is_freebie']))
                            $freebiesList[] = $item;
                        else
                            $normalItems[] = $item;
                    }

                    foreach ($normalItems as $item):
                        $item_name = $item['name'] ?? ($item['product_name'] ?? 'Unknown');
                        $brand = $item['brand'] ?? '';
                        $variant_info = '';
                        if (!empty($item['variant_display'])) {
                            $variant_info = ' (' . $item['variant_display'] . ')';
                        } elseif (!empty($item['size']) || !empty($item['color'])) {
                            $variant_info = ' (' . trim(($item['size'] ?? '') . ' ' . ($item['color'] ?? '')) . ')';
                        }
                        $line_total = (float) $item['price'] * (int) $item['quantity'];
                        $full_name = strtoupper(htmlspecialchars($brand . ' ' . $item_name . $variant_info));
                        ?>
                        <div class="receipt-item-row">
                            <span class="receipt-item-name"><?php echo $full_name; ?></span>
                            <div class="receipt-item-details">
                                <span><?php echo (int) $item['quantity']; ?> x
                                    ₱<?php echo number_format((float) $item['price'], 2); ?></span>
                                <span>₱<?php echo number_format($line_total, 2); ?></span>
                            </div>
                            <?php if (!empty($item['promo_name'])): ?>
                                <div style="font-size: 8px; opacity: 0.8; margin-top: -2px;">
                                    * <?php echo htmlspecialchars($item['promo_name']); ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>

                    <?php if (count($freebiesList) > 0): ?>
                        <div
                            style="margin-top:10px; padding:10px; background: rgba(39,174,96,0.04); border-left:3px solid #27ae60; border-radius:6px; color:#27ae60; font-weight:700;">
                            FREEBIES</div>
                        <?php foreach ($freebiesList as $item):
                            $item_name = $item['name'] ?? ($item['product_name'] ?? 'Freebie');
                            $brand = $item['brand'] ?? '';
                            $variant_info = '';
                            if (!empty($item['variant_display'])) {
                                $variant_info = ' (' . $item['variant_display'] . ')';
                            } elseif (!empty($item['size']) || !empty($item['color'])) {
                                $variant_info = ' (' . trim(($item['size'] ?? '') . ' ' . ($item['color'] ?? '')) . ')';
                            }
                            $line_total = (float) $item['price'] * (int) $item['quantity'];
                            $full_name = strtoupper(htmlspecialchars($brand . ' ' . $item_name . $variant_info));
                            ?>
                            <div class="receipt-item-row">
                                <span class="receipt-item-name"><?php echo $full_name; ?></span>
                                <div class="receipt-item-details">
                                    <span><?php echo (int) $item['quantity']; ?> x
                                        ₱<?php echo number_format((float) $item['price'], 2); ?></span>
                                    <span>₱<?php echo number_format($line_total, 2); ?></span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>

                <div class="receipt-divider"></div>

                <div class="receipt-totals">
                    <div class="receipt-total-row">
                        <span>Subtotal:</span>
                        <span>₱<?php echo number_format($receipt_data['subtotal'], 2); ?></span>
                    </div>
                    <?php if (!empty($receipt_data['discount_amount'])): ?>
                        <div class="receipt-total-row">
                            <span>Added Discount
                                <?php echo ($receipt_data['discount_type'] === 'PERCENT') ? "({$receipt_data['discount_value']}%)" : ""; ?>:</span>
                            <span>-₱<?php echo number_format($receipt_data['discount_amount'], 2); ?></span>
                        </div>
                    <?php endif; ?>

                    <div class="receipt-total-row <?php echo empty($receipt_data['is_exchange']) ? 'grand-total' : ''; ?>">
                        <span>Total:</span>
                        <span>₱<?php echo number_format($receipt_data['total'], 2); ?></span>
                    </div>

                    <?php if (!empty($receipt_data['is_exchange'])): ?>
                        <div class="receipt-total-row">
                            <span>Exchange Credit:</span>
                            <span>-₱<?php echo number_format($receipt_data['exchange_credit'], 2); ?></span>
                        </div>
                        <?php if ($receipt_data['exchange_difference'] > 0): ?>
                            <div class="receipt-total-row grand-total">
                                <span>Additional Payment Due:</span>
                                <span>₱<?php echo number_format($receipt_data['exchange_difference'], 2); ?></span>
                            </div>
                        <?php elseif ($receipt_data['exchange_difference'] < 0): ?>
                            <div class="receipt-total-row grand-total">
                                <span>Exchange Difference:</span>
                                <span>-₱<?php echo number_format(abs($receipt_data['exchange_difference']), 2); ?></span>
                            </div>
                        <?php else: ?>
                            <div class="receipt-total-row grand-total">
                                <span>Even Exchange:</span>
                                <span>₱0.00</span>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>

                    <div class="receipt-divider" style="margin: 4px 0;"></div>
                    <div class="receipt-total-row">
                        <span>Payment (<?php echo strtoupper(htmlspecialchars($receipt_data['payment_method'])); ?>):</span>
                        <span>₱<?php echo number_format($receipt_data['amount_paid'], 2); ?></span>
                    </div>
                    <div class="receipt-total-row">
                        <span>Change:</span>
                        <span>₱<?php echo number_format($receipt_data['change'], 2); ?></span>
                    </div>
                </div>

                <div class="receipt-divider"></div>
                <div class="receipt-footer">
                    <?php echo nl2br(htmlspecialchars($settings['receipt_footer'])); ?>
                    <br><br>
                    *** THANK YOU ***
                </div>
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
            style="background-color: var(--bg-surface); border: 1px solid var(--border-color); margin: 5% auto; width: 750px; border-radius: 12px; box-shadow: 0 10px 40px rgba(0,0,0,0.5); overflow: hidden; display: flex; flex-direction: column; max-height: 90vh;">
            <div
                style="padding: 20px 24px; border-bottom: 1px solid var(--border-color); display: flex; justify-content: space-between; align-items: center; background: rgba(255,255,255,0.02);">
                <h3
                    style="margin: 0; color: var(--text-primary); font-size: 18px; font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; font-weight: 700; letter-spacing: 0.01em;">
                    <i class="fas fa-shopping-bag" style="color: var(--accent-primary); margin-right: 10px;"></i>Order
                    Details <span id="modalOrderNum"
                        style="color: var(--text-secondary); font-size: 14px; margin-left: 8px; font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; font-weight: 700; letter-spacing: 0.02em;"></span>
                </h3>
                <button class="close"
                    style="background: none; border: none; color: var(--text-secondary); font-size: 24px; cursor: pointer;">&times;</button>
            </div>

            <div id="orderDetailsContent" style="padding: 24px; overflow-y: auto; flex: 1;">
                <div style="text-align: center; color: var(--text-secondary); padding: 40px;">
                    <i class="fas fa-spinner fa-spin" style="font-size: 32px; margin-bottom: 20px;"></i>
                    <p>Loading order specifics...</p>
                </div>
            </div>
        </div>
    </div>

    <!-- Variant Selection Modal -->
    <div id="variantModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h2 id="modalProductName"></h2>
                    <p id="modalBrand"></p>
                </div>
                <span class="close" title="Close (Esc)">&times;</span>
            </div>
            <div class="modal-body" id="variantOptions"></div>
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
                    <h2><i class="fas fa-credit-card checkout-icon"></i>Checkout</h2>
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
                <button type="button" class="complete-btn" onclick="verifyPasswordAction()"
                    style="margin-top: 16px; width: 100%; padding: 9px 16px; font-size: 13px;">
                    <i class="fas fa-check-circle"></i> Confirm
                </button>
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
                <button type="button" class="btn btn-primary" onclick="showInventoryStaffValidation()"
                    style="padding: 14px; border-radius: 10px; font-weight: 600; border: none;">
                    <i class="fas fa-clipboard-check" style="margin-right: 8px;"></i> SOD
                </button>
                <div id="inventoryStaffValidation"
                    style="display:none; padding:10px 12px; border:1px solid rgba(230,126,34,.4); border-radius:8px; background:#fff7ed; color:#9a3412; font-size:13px; line-height:1.45;">
                    <i class="fas fa-info-circle" style="margin-right:5px;"></i>
                    SOD/EOD audit is the responsibility of the Inventory Staff. Please ask the Inventory Staff to
                    complete the required audit.
                </div>
                <button type="button" class="btn btn-secondary"
                    onclick="document.getElementById('sodModal').style.display='none'; document.body.style.overflow='auto';"
                    style="padding: 12px 14px; border-radius: 10px; font-weight: 600; border: none;">
                    <i class="fas fa-arrow-left" style="margin-right: 8px;"></i> Stay on POS
                </button>
            </div>
        </div>
    </div>
    <script>
        function showInventoryStaffValidation() {
            var message = document.getElementById('inventoryStaffValidation');
            if (message) message.style.display = 'block';
        }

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

        document.querySelectorAll('.star-filter-btn').forEach(function (btn) {
            btn.classList.toggle('active', btn.getAttribute('data-rating') === starVal);
        });

        var visibleCount = 0;
        rows.forEach(function (row) {
            var rowRating = row.getAttribute('data-rating');
            if (starVal === 'all' || rowRating === starVal) {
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
                    }
                })
                .catch(err => console.error('Active orders refresh failed:', err));
        }

        // Poll every 10 seconds silently
        setInterval(fetchActiveOrders, 10000);
    })();
</script>

</html>