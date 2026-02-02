<?php
session_start();

if(empty($_SESSION['User_id'])){
    header("Location: login.php");
    exit;
}

require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

$Username = $_SESSION['Username'] ?? '';
$User_id  = $_SESSION['User_id'];

$Role = 'CASHIER';
$roleStmt = $conn->prepare("SELECT Role FROM users WHERE User_id = ?");
$roleStmt->execute([$User_id]);
if ($row = $roleStmt->fetch(PDO::FETCH_ASSOC)) {
    $Role = $row['Role'];
}

// teh para sa transaction to ahhhh --- checkout ganern
// teh para sa transaction to ahhhh --- checkout ganern
if (!empty($_POST['complete_sale'])) {
    // ito lang iyong may mga access
    if (!in_array($Role, ['OWNER', 'CASHIER', 'ADMIN'])) {
        $error_message = "You are not authorized to process sales.";
    } else {
        try {
            $conn->beginTransaction();

            $sale_number = 'SALE-' . date('Ymd') . '-' . mt_rand(1000, 9999);

            $order_type       = $_POST['order_type']; // 'walk-in' or 'online'
            $customer_id      = null;
            
            // Handle customer for online orders
            if ($order_type === 'online' && !empty($_POST['customer_data'])) {
                $customerData = json_decode($_POST['customer_data'], true);
                
                // Insert new customer into database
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
            
            $total_amount     = $_POST['total_amount'];
            $amount_paid      = $_POST['amount_paid'];
            $payment_method   = $_POST['payment_method'];
            $reference_number = $_POST['reference_number'] ?? null;
            
            // Check kung online ba or walk-in
            $is_online = ($order_type === 'online') ? 'Yes' : 'No';

            $cartItems = json_decode($_POST['cart_data'], true);
            if (!is_array($cartItems)) {
                throw new Exception("Invalid cart data.");
            }

            // transaction sa sale teh
            $saleStmt = $conn->prepare("
                INSERT INTO sales 
                (Sale_Number, Customer_ID, User_ID, Total_Amount, Amount_Paid, is_Online, Payment_Method, Reference_Number, Status)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'COMPLETED')
            ");
            $saleStmt->execute([
                $sale_number,
                $customer_id,
                $User_id,
                $total_amount,
                $amount_paid,
                $is_online,
                $payment_method,
                $reference_number
            ]);
            $sale_id = $conn->lastInsertId();

            // same lang din sa sale to - matching is_Online value!
            $tranStmt = $conn->prepare("
                INSERT INTO transaction
                (Transaction_Type, Transaction_Number, is_Online, Processed_By, Customer_ID, Status, Reference_ID)
                VALUES ('SALE', ?, ?, ?, ?, 'COMPLETED', ?)
            ");
            $tranStmt->execute([
                $sale_number,
                $is_online,
                $User_id,
                $customer_id,
                $reference_number
            ]);
            $transaction_id = $conn->lastInsertId();

            $itemStmt = $conn->prepare("
                INSERT INTO sales_item 
                (Sale_ID, Variant_ID, Quantity, Price, Status)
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

            foreach ($cartItems as $item) {
                // susko para matandaan ,,, kunin muna iyong stock ng product
                $prev_stock_stmt = $conn->prepare("SELECT Quantity_In_Stock FROM inventory WHERE Variant_ID = ?");
                $prev_stock_stmt->execute([$item['variant_id']]);
                $prev_stock = $prev_stock_stmt->fetchColumn();
                $new_stock = $prev_stock - $item['quantity'];

                $itemStmt->execute([
                    $sale_id,
                    $item['variant_id'],
                    $item['quantity'],
                    $item['price']
                ]);

                // and then is uhmmm ,, i-uupdate iyong stock sa inventory table
                $stockStmt->execute([
                    $item['quantity'],
                    $item['variant_id']
                ]);

                // and then papasok na iyong data sa mga table
                $tranDetailsStmt->execute([
                    $transaction_id,
                    $item['variant_id'],
                    $item['quantity'],
                    $prev_stock,
                    $new_stock,
                    $item['price']
                ]);
            }

            $conn->commit();
            $order_label = ($is_online === 'Yes') ? "Online Order" : "Walk-in";
            $success_message = "Sale completed successfully! Sale Number: {$sale_number} ({$order_label})";

        } catch (Exception $e) {
            $conn->rollBack();
            $error_message = "Transaction failed: " . $e->getMessage();
        }
    }
}

// for display to teh
$products = [];
try {
    $productsSql = "
        SELECT 
            p.Product_ID,
            p.Brand,
            p.Product_Name,
            p.Selling_Price,
            p.Category_ID,
            c.Category_Name,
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

// for display din to, pero per variants
$variantsData = [];
try {
    $variantsStmt = $conn->query("
        SELECT 
            pv.Variant_ID,
            pv.Product_ID,
            s.Size,
            s.Size_Unit,
            co.Color_Name,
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

// dito naman is for customer, but optional lang to and ang main focus is para sa online ordering (fb)
$customers = [];
try {
    $customers = $conn->query("
        SELECT Customer_ID, FB_Name 
        FROM customer 
        ORDER BY FB_Name
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
}

// per category naman to
$categories = [];
try {
    $categories = $conn->query("
        SELECT Category_ID, Category_Name 
        FROM category 
        ORDER BY Category_Name
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $categories = [];
}

?>


<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>POS - Point of Sale</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link rel="stylesheet" href="style.css">
</head>
<body>

<?php include 'includes/sidebar.php'; ?>
    <a href="dashboard.php"><i class="fas fa-home"></i> Dashboard</a>
    <?php if(in_array($Role, ['ADMIN','OWNER'])): ?>
        <a href="products.php"><i class="fas fa-box"></i> Products</a>
        <a href="reports.php"><i class="fas fa-file-alt"></i> Reports</a>
    <?php endif; ?>
</div>

<div class="main-content">
    <h1>🛒 Point of Sale System</h1>
    
    <?php if(isset($success_message)): ?>
        <div class="alert alert-success">✅ <?php echo $success_message; ?></div>
    <?php endif; ?>
    
    <?php if(isset($error_message)): ?>
        <div class="alert alert-error">❌ <?php echo $error_message; ?></div>
    <?php endif; ?>

    <div class="pos-container">

        <div class="products-section">
            <h2>Select Products</h2>
            <input type="text" class="search-box" id="searchBox" placeholder="🔍 Search products...">

            <div class="category-filter">
                <button class="active" onclick="filterCategory('all')">All</button>
                <?php foreach($categories as $cat): ?>
                    <button onclick="filterCategory(<?php echo $cat['Category_ID']; ?>)">
                        <?php echo htmlspecialchars($cat['Category_Name']); ?>
                    </button>
                <?php endforeach; ?>
            </div>

           <div class="product-grid" id="productGrid">
            <?php foreach($products as $p): ?>
            <div class="product-card" 
                 data-category-id="<?php echo $p['Category_ID']; ?>"
                    onclick='openVariantModal(<?php echo $p['Product_ID']; ?>, "<?php echo addslashes($p['Brand']); ?>", "<?php echo addslashes($p['Product_Name']); ?>")'>
                <div class="brand"><?php echo htmlspecialchars($p['Brand']); ?></div>
                <h4><?php echo htmlspecialchars($p['Product_Name']); ?></h4>
                <div class="price">₱<?php echo number_format($p['Selling_Price'], 2); ?></div>
                <div class="stock-badge"><i class="fas fa-layer-group"></i> Select Variant</div>
            </div>
            <?php endforeach; ?>
            </div>
        </div>

        <div class="cart-section">
            <h2>Shopping Cart</h2>
            <div class="cart-items" id="cartItems">
                <div class="empty-cart">
                    <i class="fas fa-shopping-cart" style="font-size: 48px; color: #ddd;"></i>
                    <p>Cart is empty</p>
                </div>
            </div>

            <div class="cart-total">
                <div class="total-row">
                    <strong>TOTAL:</strong>
                    <strong id="totalAmount">₱0.00</strong>
                </div>
            </div>

            <div class="payment-section">
                <!-- ORDER TYPE SELECTION -->
                <div class="order-type-selector">
                    <label class="radio-option">
                        <input type="radio" name="order_type" value="walk-in" checked onchange="toggleOrderType()">
                        <div class="radio-content">
                            <i class="fas fa-walking"></i>
                            <span>Walk-in Customer</span>
                        </div>
                    </label>
                    <label class="radio-option">
                        <input type="radio" name="order_type" value="online" onchange="toggleOrderType()">
                        <div class="radio-content">
                            <i class="fas fa-shopping-bag"></i>
                            <span>Online Order</span>
                        </div>
                    </label>
                </div>

                <!-- CUSTOMER SECTION (for online orders only) -->
                <div id="customerSection" style="display: none;">
                    <input type="text" id="customer_fb_name" placeholder="Customer FB Name *">
                    <input type="text" id="customer_contact" placeholder="Contact Number *">
                    <input type="text" id="customer_fb_link" placeholder="Facebook Profile Link">
                    <textarea id="customer_address" placeholder="Delivery Address *" rows="2"></textarea>
                </div>

                <!-- PAYMENT METHOD (changes based on order type) -->
                <select id="payment_method" required>
                    <option value="CASH">Cash</option>
                    <option value="GCASH">GCash</option>
                    <option value="BANK_TRANSFER">Bank Transfer</option>
                </select>

                <input type="text" id="reference_number" placeholder="Reference Number (optional)">
                <input type="number" id="amount_paid" placeholder="Amount Paid" step="0.01">

                <div id="changeAmount" style="text-align:center; margin:10px 0; font-size:18px; color:#27ae60;"></div>

                <button class="complete-btn" onclick="completeSale()" id="completeBtn" disabled>
                    <i class="fas fa-check-circle"></i> Complete Sale
                </button>
            </div>
        </div>

    </div>
</div>

<div id="variantModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <span class="close" onclick="closeVariantModal()">&times;</span>
            <h2 id="modalProductName"></h2>
            <p id="modalBrand"></p>
        </div>
        <div class="modal-body">
            <h3>Select Size and Color</h3>
            <div id="variantOptions" class="variant-grid"></div>
        </div>
    </div>
</div>

<script>
const variantsData = <?php echo json_encode($variantsData); ?>;
</script>
<script src="functionality.js"></script>
</body>
</html>