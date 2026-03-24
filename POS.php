<?php
session_start();
date_default_timezone_set('Asia/Manila');
if(empty($_SESSION['User_id'])){
    header("Location: login.php");
    exit;
}

require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

$Username   = $_SESSION['Username'] ?? '';
$User_id    = $_SESSION['User_id'];
$First_Name = $_SESSION['First_Name'] ?? '';
$Last_Name  = $_SESSION['Last_Name'] ?? '';

// Enforce Access
checkAccess(['ADMIN', 'CASHIER']);
$Role = $_SESSION['Role'];

$receipt_data    = null;
$success_message = null;
$error_message   = null;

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

            // 1. Generate Receipt Number (Basis: Date + Daily Transaction Count)
            $today = date('Ymd');
            $countStmt = $conn->prepare("SELECT COUNT(*) FROM sales WHERE DATE(Sale_Date) = CURDATE()");
            $countStmt->execute();
            $dailyCount = (int)$countStmt->fetchColumn() + 1;
            // Format: INV-YYYYMMDD-XXXX (e.g., INV-20231027-0001)
            $sale_number = 'INV-' . $today . '-' . str_pad($dailyCount, 4, '0', STR_PAD_LEFT);
            
            $order_type  = $_POST['order_type'];
            $customer_id = null;

            // Handle customer for online orders
            if ($order_type === 'online' && !empty($_POST['customer_data'])) {
                $customerData = json_decode($_POST['customer_data'], true);
                $custStmt = $conn->prepare("
                    INSERT INTO customer (FB_Name, Contact_Number, FB_Link, Delivery_Address)
                    VALUES (?, ?, ?, ?)
                ");
                $custStmt->execute([
                    $customerData['fb_name'],
                    $customerData['contact'],
                    $customerData['fb_link'],
                    $customerData['address']
                ]);
                $customer_id = $conn->lastInsertId();
            }

            $total_amount     = (float) ($_POST['total_amount'] ?? 0); // GROSS (Subtotal in UI)
            $net_amount       = (float) ($_POST['net_amount'] ?? 0);   // FINAL TOTAL
            $amount_paid      = (float) $_POST['amount_paid'];
            $discount         = (float) ($_POST['discount_value'] ?? 0);
            $discount_type    = $_POST['discount_type'] ?? 'FIXED';
            $discount_amount  = (float) ($_POST['discount_amount'] ?? 0); // Manual discount
            $promo_discount   = (float) ($_POST['promo_discount'] ?? 0);  // Automatic promo discount
            $payment_method   = $_POST['payment_method'];

            $reference_number = $_POST['reference_number'] ?? null;

            if ($amount_paid < $net_amount) {
                throw new Exception("Insufficient payment amount.");
            }

            // Strict Payment Validation (PH Denominations)
            $allowed_denominations = [
                (float)$net_amount,
                ceil($net_amount / 100) * 100,
                ceil($net_amount / 500) * 500,
                ceil($net_amount / 1000) * 1000
            ];
            
            $is_valid_denomination = false;
            foreach ($allowed_denominations as $a) {
                if (abs($a - $amount_paid) < 0.01) {
                    $is_valid_denomination = true;
                    break;
                }
            }
            
            if (!$is_valid_denomination) {
                throw new Exception("Invalid payment amount based on Philippine currency habits.");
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
                if ($available < (int)$item['quantity']) {
                    throw new Exception("Insufficient stock for item: " . htmlspecialchars($item['name']));
                }
            }

            // Insert sale
            $saleStmt = $conn->prepare("
                INSERT INTO sales 
                (Sale_Number, Customer_ID, User_ID, Total_Amount, Net_Amount, Amount_Paid, Change_Amount, Discount, Discount_Type, Discount_Amount, Promo_Discount, is_Online, Payment_Method, Reference_Number, Status)
                VALUES 
                (:sale_number, :customer_id, :user_id, :total_amount, :net_amount, :amount_paid, :change_amount, :discount, :discount_type, :discount_amount, :promo_discount, :is_online, :payment_method, :reference_number, 'COMPLETED')
            ");
            $change_amount = $amount_paid - $net_amount;
            $saleStmt->bindParam(':sale_number', $sale_number);
            $saleStmt->bindParam(':customer_id', $customer_id);
            $saleStmt->bindParam(':user_id', $User_id);
            $saleStmt->bindParam(':total_amount', $total_amount);
            $saleStmt->bindParam(':net_amount', $net_amount);
            $saleStmt->bindParam(':amount_paid', $amount_paid);
            $saleStmt->bindParam(':change_amount', $change_amount);
            $saleStmt->bindParam(':discount', $discount);
            $saleStmt->bindParam(':discount_type', $discount_type);
            $saleStmt->bindParam(':discount_amount', $discount_amount);
            $saleStmt->bindParam(':promo_discount', $promo_discount);
            $saleStmt->bindParam(':is_online', $is_online);
            $saleStmt->bindParam(':payment_method', $payment_method);
            $saleStmt->bindParam(':reference_number', $reference_number);
            $saleStmt->execute();
            $sale_id = $conn->lastInsertId();

            // Insert transaction
            $tranStmt = $conn->prepare("
                INSERT INTO transaction
                (Transaction_Type, Transaction_Number, is_Online, Processed_By, Customer_ID, Status, Reference_ID)
                VALUES ('SALE', ?, ?, ?, ?, 'COMPLETED', ?)
            ");
            $tranStmt->execute([
                $sale_number, $is_online, $User_id, $customer_id, $reference_number
            ]);
            $transaction_id = $conn->lastInsertId();

            $itemStmt = $conn->prepare("
                INSERT INTO sales_item (Sale_ID, Variant_ID, Quantity, Price, Status)
                VALUES (?, ?, ?, ?, 'SOLD')
            ");
            $stockStmt = $conn->prepare("
                UPDATE inventory 
                SET Quantity_In_Stock = Quantity_In_Stock - ?
                WHERE Variant_ID = ?
            ");
            $tranDetailsStmt = $conn->prepare("
                INSERT INTO transaction_details
                (Transaction_ID, Variant_ID, Quantity, Previous_Stock, New_Stock, Unit_Price)
                VALUES (?, ?, ?, ?, ?, ?)
            ");

            foreach ($cartItems as &$item) {
                $prev_stock_stmt = $conn->prepare("SELECT Quantity_In_Stock FROM inventory WHERE Variant_ID = ?");
                $prev_stock_stmt->execute([$item['variant_id']]);
                $prev_stock = (int) $prev_stock_stmt->fetchColumn();
                $new_stock  = $prev_stock - (int) $item['quantity'];

                $itemStmt->execute([$sale_id, $item['variant_id'], $item['quantity'], $item['price']]);
                $stockStmt->execute([$item['quantity'], $item['variant_id']]);
                $tranDetailsStmt->execute([$transaction_id, $item['variant_id'], $item['quantity'], $prev_stock, $new_stock, $item['price']]);
                
                // Track if item has a promo for receipt display
                // (Looking up from activePromos which are already in $activePromos)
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
                }
            }
            unset($item);

            $conn->commit();

            // Clear the saved cart session since checkout was successful
            $clearStmt = $conn->prepare("DELETE FROM pos_cart_sessions WHERE user_id = ?");
            $clearStmt->execute([$User_id]);

            $order_label     = ($is_online === 'Yes') ? "Online Order" : "Walk-in";
            $success_message = "Sale completed! Sale #: {$sale_number} ({$order_label})";

            // Build receipt data
            $receipt_data = [
                'sale_number'      => $sale_number,
                'date'             => date('Y-m-d H:i:s'),
                'transaction_type' => $order_label,
                'items'            => $cartItems,
                'total_amount'     => $total_amount, // Gross total (Subtotal)
                'net_amount'       => $net_amount,   // Final amount
                'discount_amount'  => $discount_amount, // Manual
                'promo_discount'   => $promo_discount, // Promo
                'discount_type'    => $discount_type,
                'discount_value'   => $discount,
                'change'           => $amount_paid - $net_amount,
                'payment_method'   => $payment_method,
                'reference_number' => $reference_number,
                'cashier'          => $First_Name . ' ' . $Last_Name,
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
            p.Product_ID, p.Brand, p.Product_Name, p.Selling_Price, p.Code_Name as SKU, p.Image_Path,
            p.Category_ID, c.Category_Name,
            SUM(i.Quantity_In_Stock) as Total_Stock
        FROM products p
        INNER JOIN product_variants pv ON p.Product_ID = pv.Product_ID
        INNER JOIN inventory i ON pv.Variant_ID = i.Variant_ID
        LEFT JOIN category c ON p.Category_ID = c.Category_ID
        WHERE p.Status = 'ACTIVE'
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
            pv.Variant_ID, pv.Product_ID,
            s.Size, s.Size_Unit, co.Color_Name,
            IFNULL(i.Quantity_In_Stock, 0) as Quantity_In_Stock,
            p.Selling_Price
        FROM product_variants pv
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
        LEFT JOIN sizes s ON pv.Size_ID = s.Size_ID
        LEFT JOIN colors co ON pv.Color_ID = co.Color_ID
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

// ── Get Saved Cart Session ──
$saved_cart_session = null;
try {
    $sessionStmt = $conn->prepare("SELECT * FROM pos_cart_sessions WHERE user_id = ?");
    $sessionStmt->execute([$User_id]);
    $saved_cart_session = $sessionStmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    // Ignore error if table doesn't exist yet
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>POS — Point of Sale | Kicks on the South</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link rel="stylesheet" href="style.css">
</head>
<body class="pos-page">
    <?php include 'includes/sidebar.php'; ?>

    <div class="main-content pos-v2-main-wrapper">
        <!-- ── Standard Page Header (consistent with other pages) ── -->
        <div class="page-header">
            <p class="date"><?php echo date('l, F j, Y'); ?></p>
            <h1 class="page-title">Point of Sale</h1>
            <div class="user-header-info">
                <div class="notification-wrapper">
                    <i class="fas fa-bell notification-bell" id="notifBell"></i>
                    <span class="notif-badge" id="notifCount" style="display:none;">0</span>
                    <div class="notif-dropdown" id="notifDropdown">
                        <div class="notif-header">Notifications</div>
                        <div class="notif-list" id="notifList">
                            <div class="notif-empty">No new notifications</div>
                        </div>
                    </div>
                </div>
                <span class="user-name"><?php echo htmlspecialchars($First_Name . ' ' . $Last_Name); ?></span>
                <span class="role-badge <?php echo strtolower($Role); ?>"><?php echo $Role; ?></span>
            </div>
        </div>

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
                        <input type="text" class="search-box-v2" id="searchBox" placeholder="Search by name or brand... (F2)">
                    </div>
                </div>

                <!-- Category Tabs -->
                <div class="category-tabs-v2">
                    <button class="cat-tab active" data-category="all">All</button>
                    <?php foreach($categories as $cat): ?>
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
                        <?php foreach($products as $p): ?>
                        <div class="product-card-v2"
                             data-category-id="<?php echo $p['Category_ID']; ?>"
                             data-product-id="<?php echo $p['Product_ID']; ?>"
                             data-brand="<?php echo addslashes(htmlspecialchars($p['Brand'])); ?>"
                             data-name="<?php echo addslashes(htmlspecialchars($p['Product_Name'])); ?>"
                             data-sku="<?php echo addslashes(htmlspecialchars($p['SKU'] ?? '')); ?>">
                            
                            <div class="card-image-area">
                                <?php 
                                    $img = $p['Image_Path'];
                                    $is_url = filter_var($img, FILTER_VALIDATE_URL) !== false;
                                    if(!empty($img) && ($is_url || file_exists($img))): 
                                ?>
                                    <img src="<?php echo htmlspecialchars($img); ?>" 
                                         alt="<?php echo htmlspecialchars($p['Product_Name']); ?>" 
                                         class="product-img-v2" style="object-fit: cover; width: 100%; height: 100%;">
                                <?php else: ?>
                                    <div class="product-placeholder-v2">
                                        <svg viewBox="0 0 80 50" fill="none" xmlns="http://www.w3.org/2000/svg" class="shoe-svg-icon">
                                            <path d="M5 35 C10 20 25 15 40 18 L70 22 C73 22 75 25 74 28 L72 32 C71 34 69 35 67 35 Z" fill="currentColor"/>
                                            <path d="M20 35 L65 35 C67 35 68 33 67 32 L40 18 C30 15 18 22 15 30 Z" fill="currentColor" opacity="0.5"/>
                                        </svg>
                                    </div>
                                <?php endif; ?>
                                <div class="stock-badge-v2 <?php echo ($p['Total_Stock'] <= 5) ? 'low-stock' : ''; ?>">
                                    <?php if($p['Total_Stock'] <= 5) echo '⚠ '; ?><?php echo $p['Total_Stock']; ?> in stock
                                </div>
                            </div>

                            <div class="card-info-v2">
                                <div class="product-brand-v2"><?php echo htmlspecialchars($p['Brand']); ?></div>
                                <h4 class="product-name-v2"><?php echo htmlspecialchars($p['Product_Name']); ?></h4>
                                <div class="product-code-v2"><?php echo htmlspecialchars($p['SKU'] ?? 'N/A'); ?></div>
                                
                                <div class="card-footer-v2">
                                    <div class="product-price-v2">₱<?php echo number_format($p['Selling_Price'], 2); ?></div>
                                    <button class="add-to-cart-v2 select-variant-btn">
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

                <div class="discount-input-area" id="discountInputArea" style="display: none;">
                    <div style="display: flex; flex-direction: column; gap: 8px; width: 100%;">
                        <div style="display: flex; align-items: center; justify-content: space-between;">
                            <span class="disc-label">Discount %</span>
                            <input type="number" id="discountPercentage" min="0" max="100" value="0" class="disc-input">
                        </div>
                        <div style="display: flex; align-items: center; justify-content: space-between;">
                            <span class="disc-label">Discount (₱)</span>
                            <input type="number" id="discountFixed" min="0" value="0" class="disc-input" style="width: 80px;">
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
                    <div class="summary-row-v2" id="promoLine" style="display: none; color: #27ae60; font-weight: 600;">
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
                        <label class="order-type-btn-v2">
                            <input type="radio" name="order_type" value="online">
                            <div class="order-type-content">
                                <span>📦</span> Online
                            </div>
                        </label>
                    </div>

                    <button class="checkout-btn-v2" id="checkoutBtn" disabled>
                        <span>→ Proceed to Checkout</span>
                    </button>
                </div>
            </div>
        </div>

    </div><!-- /.main-content -->


    <!-- ══════════════════════════════════════
         RECEIPT  (server-rendered; auto-prints)
    ══════════════════════════════════════ -->
    <?php if ($receipt_data): ?>
    <div id="receipt-print">
        <div class="receipt-header">
            <?php if (file_exists('images/koslogo.png')): ?>
                <img src="images/koslogo.png" alt="Logo" class="receipt-logo">
            <?php endif; ?>
            <h1 class="receipt-store-name"><?php echo strtoupper(htmlspecialchars($settings['store_name'])); ?></h1>
            <p class="receipt-store-info"><?php echo htmlspecialchars($settings['receipt_header']); ?></p>
            <p class="receipt-store-info"><?php echo htmlspecialchars($settings['store_address']); ?></p>
            <p class="receipt-store-info"><?php echo htmlspecialchars($settings['store_contact']); ?></p>
        </div>

        <div class="receipt-divider"></div>
        <div class="receipt-section-title">Sale Invoice</div>
        <div class="receipt-divider"></div>

        <div class="receipt-meta">
            <div class="receipt-meta-row">
                <span>Invoice No:</span>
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
                <span><?php echo htmlspecialchars($receipt_data['transaction_type']); ?></span>
            </div>
            <?php if ($receipt_data['payment_method'] !== 'CASH' && !empty($receipt_data['reference_number'])): ?>
            <div class="receipt-meta-row">
                <span>Ref No:</span>
                <span><?php echo htmlspecialchars($receipt_data['reference_number']); ?></span>
            </div>
            <?php endif; ?>
        </div>

        <div class="receipt-divider"></div>
        <div class="receipt-section-title">Item Details</div>
        <div class="receipt-divider"></div>

        <div class="receipt-items">
            <?php foreach ($receipt_data['items'] as $item):
                $item_name    = $item['name'] ?? ($item['product_name'] ?? 'Unknown');
                $brand        = $item['brand'] ?? '';
                $variant_info = '';
                if (!empty($item['variant_display'])) {
                    $variant_info = ' (' . $item['variant_display'] . ')';
                } elseif (!empty($item['size']) || !empty($item['color'])) {
                    $variant_info = ' (' . trim(($item['size'] ?? '') . ' ' . ($item['color'] ?? '')) . ')';
                }
                $line_total = (float)$item['price'] * (int)$item['quantity'];
                $full_name  = strtoupper(htmlspecialchars($brand . ' ' . $item_name . $variant_info));
            ?>
            <div class="receipt-item-row">
                <span class="receipt-item-name"><?php echo $full_name; ?></span>
                <div class="receipt-item-details">
                    <span><?php echo (int)$item['quantity']; ?> x ₱<?php echo number_format((float)$item['price'],2); ?></span>
                    <span>₱<?php echo number_format($line_total,2); ?></span>
                </div>
                <?php if (!empty($item['promo_name'])): ?>
                <div style="font-size: 8px; opacity: 0.8; margin-top: -2px;">
                    * <?php echo htmlspecialchars($item['promo_name']); ?>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>

        <div class="receipt-divider"></div>

        <div class="receipt-totals">
            <div class="receipt-total-row">
                <span>Subtotal:</span>
                <span>₱<?php echo number_format($receipt_data['total_amount'],2); ?></span>
            </div>
            <?php if (!empty($receipt_data['promo_discount'])): ?>
            <div class="receipt-total-row">
                <span>Promo Discount:</span>
                <span>-₱<?php echo number_format($receipt_data['promo_discount'], 2); ?></span>
            </div>
            <?php endif; ?>
            <?php if (!empty($receipt_data['discount_amount'])): ?>
            <div class="receipt-total-row">
                <span>Added Discount <?php echo ($receipt_data['discount_type'] === 'PERCENT') ? "({$receipt_data['discount_value']}%)" : ""; ?>:</span>
                <span>-₱<?php echo number_format($receipt_data['discount_amount'], 2); ?></span>
            </div>
            <?php endif; ?>
            <div class="receipt-total-row grand-total">
                <span>Total:</span>
                <span>₱<?php echo number_format($receipt_data['net_amount'],2); ?></span>
            </div>
            <div class="receipt-divider" style="margin: 4px 0;"></div>
            <div class="receipt-total-row">
                <span>Payment (<?php echo strtoupper(htmlspecialchars($receipt_data['payment_method'])); ?>):</span>
                <span>₱<?php echo number_format($receipt_data['amount_paid'],2); ?></span>
            </div>
            <div class="receipt-total-row">
                <span>Change:</span>
                <span>₱<?php echo number_format($receipt_data['change'],2); ?></span>
            </div>
        </div>

        <div class="receipt-divider"></div>
        <div class="receipt-footer">
            <?php echo nl2br(htmlspecialchars($settings['receipt_footer'])); ?>
            <br><br>
            *** THANK YOU ***
        </div>
    </div>
    <?php endif; ?>


    <!-- ══════════════════════════════════════
         MODALS
    ══════════════════════════════════════ -->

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
        <div class="modal-content" style="max-width: 400px;">
            <div class="modal-header">
                <h2><i class="fas fa-lock" style="margin-right: 10px; color: var(--accent-primary);"></i>Confirm Action</h2>
                <span class="close" onclick="closePasswordModal()">&times;</span>
            </div>
            <div class="modal-body">
                <p id="passwordModalMessage" style="margin-bottom: 20px; font-size: 14px; color: var(--text-secondary);">
                    This action requires password confirmation to proceed.
                </p>
                <div class="checkout-form-group">
                    <label>Logged-in User Password</label>
                    <input type="password" id="confirmPasswordInput" placeholder="Enter your password" 
                           style="width: 100%; padding: 12px; border: 1px solid var(--border-color); border-radius: 8px;">
                </div>
                <div id="passwordError" style="color: #e74c3c; font-size: 13px; margin-top: 10px; display: none;">
                    <i class="fas fa-exclamation-circle"></i> Incorrect password.
                </div>
                <button type="button" class="complete-btn" onclick="verifyPasswordAction()" style="margin-top: 25px; width: 100%;">
                    <i class="fas fa-check-circle"></i> Confirm
                </button>
            </div>
        </div>
    </div>

    <!-- Confirmation Modal -->
    <div id="customConfirmModal" class="modal">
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

    <!-- PHP data init only; all JS logic is in functionality.js -->
    <script>
        const variantsData = <?php echo json_encode($variantsData); ?>;
        const activePromos = <?php echo json_encode($activePromos); ?>;
        const initialCartState = <?php echo json_encode($saved_cart_session); ?>;
        <?php if ($receipt_data): ?>window.posReceiptReady = true;<?php endif; ?>
    </script>
    <script src="functionality.js"></script>
</body>
</html>