<?php
// Store config: reuse main app config and DB connection
require_once __DIR__ . '/../config.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function ensureSingleDefaultAddress(PDO $conn, int $customerId): void
{
    try {
        if ($customerId <= 0) {
            return;
        }

        // Check if there is any explicit default address
        $defStmt = $conn->prepare(
            "SELECT Address_ID FROM customer_addresses WHERE Customer_ID = ? AND Is_Default = 1 ORDER BY Created_At DESC, Address_ID DESC"
        );
        $defStmt->execute([$customerId]);
        $defaultIds = $defStmt->fetchAll(PDO::FETCH_COLUMN);

        $keep = null;
        if (!empty($defaultIds)) {
            $keep = (int) $defaultIds[0];
        } else {
            $pickStmt = $conn->prepare(
                "SELECT Address_ID FROM customer_addresses WHERE Customer_ID = ? ORDER BY Created_At DESC, Address_ID DESC LIMIT 1"
            );
            $pickStmt->execute([$customerId]);
            $found = $pickStmt->fetchColumn();
            if ($found !== false && $found !== null) {
                $keep = (int) $found;
            }
        }

        if ($keep !== null) {
            $conn->prepare("UPDATE customer_addresses SET Is_Default = 0 WHERE Customer_ID = ? AND Address_ID != ?")
                ->execute([$customerId, $keep]);

            $conn->prepare("UPDATE customer_addresses SET Is_Default = 1 WHERE Customer_ID = ? AND Address_ID = ?")
                ->execute([$customerId, $keep]);

            // Sync the default address into the customer table
            $addrRowStmt = $conn->prepare("SELECT * FROM customer_addresses WHERE Address_ID = ? AND Customer_ID = ?");
            $addrRowStmt->execute([$keep, $customerId]);
            $addrRow = $addrRowStmt->fetch(PDO::FETCH_ASSOC);

            if ($addrRow) {
                $syncStmt = $conn->prepare("
                    UPDATE customer SET
                        Address = ?,
                        Delivery_Address = ?,
                        Address_Street = ?,
                        Address_Barangay = ?,
                        Address_City = ?,
                        Address_Province = ?,
                        Address_Postal = ?,
                        Contact_Number = COALESCE(NULLIF(?, ''), Contact_Number)
                    WHERE Customer_ID = ?
                ");
                $syncStmt->execute([
                    $addrRow['Full_Address'],
                    $addrRow['Full_Address'],
                    $addrRow['Address_Street'],
                    $addrRow['Address_Barangay'],
                    $addrRow['Address_City'],
                    $addrRow['Address_Province'],
                    $addrRow['Address_Postal'],
                    $addrRow['Contact_Number'],
                    $customerId
                ]);
            }
        }
    } catch (Exception $e) {
        // Ignore normalization errors; this is a safety guard.
    }
}

$db = new Database();
$conn = $db->getConnection();

try {
    $conn->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS customer (
            Customer_ID INT AUTO_INCREMENT PRIMARY KEY,
            First_Name VARCHAR(50) DEFAULT NULL,
            Last_Name VARCHAR(50) DEFAULT NULL,
            Full_Name VARCHAR(200) DEFAULT NULL,
            Username VARCHAR(100) NOT NULL UNIQUE,
            Email VARCHAR(200) NOT NULL UNIQUE,
            Password_Hash VARCHAR(255) DEFAULT NULL,
            Is_Verified TINYINT(1) NOT NULL DEFAULT 0,
            Gender ENUM('Male','Female') DEFAULT NULL,
            FB_Name VARCHAR(50) DEFAULT NULL,
            Contact_Number VARCHAR(50) DEFAULT NULL,
            Address TEXT DEFAULT NULL,
            Delivery_Address TEXT DEFAULT NULL,
            Address_Street VARCHAR(255) DEFAULT NULL,
            Address_Barangay VARCHAR(255) DEFAULT NULL,
            Address_City VARCHAR(255) DEFAULT NULL,
            Address_Province VARCHAR(255) DEFAULT NULL,
            Address_Postal VARCHAR(50) DEFAULT NULL,
            FB_Link VARCHAR(100) DEFAULT NULL,
            Created_At DATETIME DEFAULT CURRENT_TIMESTAMP,
            Updated_At DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        )
    SQL);

    // Ensure the shared customer table has the fields needed by the storefront
    try {
        $conn->exec("ALTER TABLE customer ADD COLUMN IF NOT EXISTS Full_Name VARCHAR(200) DEFAULT NULL");
        $conn->exec("ALTER TABLE customer ADD COLUMN IF NOT EXISTS Contact_Number VARCHAR(50) DEFAULT NULL");
        $conn->exec("ALTER TABLE customer ADD COLUMN IF NOT EXISTS Address TEXT DEFAULT NULL");
        $conn->exec("ALTER TABLE customer ADD COLUMN IF NOT EXISTS Delivery_Address TEXT DEFAULT NULL");
        $conn->exec("ALTER TABLE customer ADD COLUMN IF NOT EXISTS Address_Street VARCHAR(255) DEFAULT NULL");
        $conn->exec("ALTER TABLE customer ADD COLUMN IF NOT EXISTS Address_Barangay VARCHAR(255) DEFAULT NULL");
        $conn->exec("ALTER TABLE customer ADD COLUMN IF NOT EXISTS Address_City VARCHAR(255) DEFAULT NULL");
        $conn->exec("ALTER TABLE customer ADD COLUMN IF NOT EXISTS Address_Province VARCHAR(255) DEFAULT NULL");
        $conn->exec("ALTER TABLE customer ADD COLUMN IF NOT EXISTS Address_Postal VARCHAR(50) DEFAULT NULL");
    } catch (PDOException $e) {
        // Ignore if database engine does not support IF NOT EXISTS or columns already exist
    }

    // If an old store-specific customers table exists, migrate its records into the shared customer table.
    try {
        $hasOldTable = (bool) $conn->query("SHOW TABLES LIKE 'customers'")->fetchColumn();
        if ($hasOldTable) {
            $conn->exec(<<<'SQL'
                INSERT IGNORE INTO customer (Full_Name, Username, Email, Password_Hash, Address, Created_At, Updated_At)
                SELECT Full_Name, Username, Email, Password_Hash, Address, Created_At, Updated_At FROM customers
            SQL);

            $conn->exec(<<<'SQL'
                UPDATE customer c
                JOIN customers s ON c.Email = s.Email
                SET c.Full_Name = COALESCE(NULLIF(c.Full_Name, ''), s.Full_Name),
                    c.Username = COALESCE(NULLIF(c.Username, ''), s.Username),
                    c.Address = COALESCE(NULLIF(c.Address, ''), s.Address),
                    c.Password_Hash = COALESCE(NULLIF(c.Password_Hash, ''), s.Password_Hash)
                WHERE c.Email = s.Email
            SQL);
        }
    } catch (PDOException $e) {
        // Ignore migration failures; storefront will still work using the customer table.
    }

    try {
        $conn->exec("ALTER TABLE customer_orders DROP FOREIGN KEY customer_orders_ibfk_1");
    } catch (PDOException $e) {
        // Ignore if constraint doesn't exist
    }

    $conn->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS customer_orders (
            Order_ID INT AUTO_INCREMENT PRIMARY KEY,
            Customer_ID INT NOT NULL,
            Total_Amount DECIMAL(12,2) NOT NULL,
            Status VARCHAR(50) DEFAULT 'PENDING',
            Created_At DATETIME DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (Customer_ID) REFERENCES customer(Customer_ID)
        )
    SQL);

    $conn->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS customer_order_items (
            Item_ID INT AUTO_INCREMENT PRIMARY KEY,
            Order_ID INT NOT NULL,
            Product_ID INT NOT NULL,
            Variant_ID INT DEFAULT NULL,
            Quantity INT NOT NULL,
            Price DECIMAL(12,2) NOT NULL,
            FOREIGN KEY (Order_ID) REFERENCES customer_orders(Order_ID)
        )
    SQL);

    // Ensure inventory table exists for stock tracking
    $conn->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS inventory (
            Variant_ID INT NOT NULL,
            Quantity_In_Stock INT NOT NULL DEFAULT 0,
            FOREIGN KEY (Variant_ID) REFERENCES product_variants(Variant_ID) ON DELETE CASCADE
        );
    SQL);

    try {
        $conn->exec("ALTER TABLE customer_order_items ADD COLUMN IF NOT EXISTS Variant_ID INT DEFAULT NULL AFTER Product_ID");
    } catch (PDOException $e) {
        // Ignore schema migration failures; storefront will still work when the column already exists.
    }

    // Schema updates for Payments
    try {
        $conn->exec("ALTER TABLE customer_orders ADD COLUMN Transaction_Number VARCHAR(50) DEFAULT NULL");
    } catch (PDOException $e) {
    }
    try {
        $conn->exec("ALTER TABLE customer_orders ADD COLUMN Payment_Method VARCHAR(50) DEFAULT NULL");
    } catch (PDOException $e) {
    }
    try {
        $conn->exec("ALTER TABLE customer_orders ADD COLUMN Proof_Of_Payment VARCHAR(255) DEFAULT NULL");
    } catch (PDOException $e) {
    }

    // Schema updates for Dynamic Delivery System
    try {
        $conn->exec("ALTER TABLE customer_orders ADD COLUMN Delivery_Name VARCHAR(200) DEFAULT NULL");
    } catch (PDOException $e) {
    }
    try {
        $conn->exec("ALTER TABLE customer_orders ADD COLUMN Delivery_Phone VARCHAR(50) DEFAULT NULL");
    } catch (PDOException $e) {
    }
    try {
        $conn->exec("ALTER TABLE customer_orders ADD COLUMN Delivery_Address TEXT DEFAULT NULL");
    } catch (PDOException $e) {
    }
    try {
        $conn->exec("ALTER TABLE customer_orders ADD COLUMN Shipping_Fee DECIMAL(10,2) DEFAULT 0.00");
    } catch (PDOException $e) {
    }
    try {
        $conn->exec("ALTER TABLE sales ADD COLUMN Shipping_Fee DECIMAL(10,2) DEFAULT 0.00");
    } catch (PDOException $e) {
    }

    $conn->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS store_reviews (
            Review_ID INT AUTO_INCREMENT PRIMARY KEY,
            customer_name VARCHAR(100) NOT NULL,
            rating TINYINT NOT NULL DEFAULT 5,
            comment TEXT NOT NULL,
            image_url VARCHAR(255) DEFAULT NULL,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    SQL);

    $reviewCount = $conn->query("SELECT COUNT(*) FROM store_reviews")->fetchColumn();
    if ((int) $reviewCount === 0) {
        $conn->exec("INSERT INTO store_reviews (customer_name, rating, comment, image_url, is_active, created_at) VALUES
            ('Mika Santos', 5, 'Fast checkout and the sneakers arrived in perfect condition.', '', 1, NOW()),
            ('Jared Cruz', 5, 'The whole ordering experience felt premium from start to finish.', '', 1, NOW()),
            ('Liza Reyes', 5, 'Great quality and super easy to track my order.', '', 1, NOW())");
    }

    // Per-item purchase reviews
    $conn->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS product_reviews (
            Review_ID INT AUTO_INCREMENT PRIMARY KEY,
            Sale_ID INT NOT NULL,
            Item_ID INT NOT NULL,
            Variant_ID INT NOT NULL,
            Product_ID INT NOT NULL,
            Customer_ID INT DEFAULT NULL,
            Rating TINYINT NOT NULL CHECK (Rating >= 1 AND Rating <= 5),
            Comment TEXT DEFAULT NULL,
            Image_Paths JSON DEFAULT NULL,
            Is_Active TINYINT NOT NULL DEFAULT 1,
            Created_At TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            Updated_At TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY (Item_ID),
            FOREIGN KEY (Sale_ID) REFERENCES sales(Sale_ID) ON DELETE CASCADE,
            FOREIGN KEY (Item_ID) REFERENCES sales_item(Item_ID) ON DELETE CASCADE,
            FOREIGN KEY (Variant_ID) REFERENCES product_variants(Variant_ID) ON DELETE CASCADE,
            FOREIGN KEY (Product_ID) REFERENCES products(Product_ID) ON DELETE CASCADE,
            FOREIGN KEY (Customer_ID) REFERENCES customer(Customer_ID) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
    SQL);

    try {
        $conn->exec("ALTER TABLE products ADD COLUMN IF NOT EXISTS Avg_Rating DECIMAL(3,2) NOT NULL DEFAULT 0.00");
    } catch (PDOException $e) {
    }
    try {
        $conn->exec("ALTER TABLE products ADD COLUMN IF NOT EXISTS Review_Count INT NOT NULL DEFAULT 0");
    } catch (PDOException $e) {
    }

} catch (PDOException $e) {
    // Ignore table creation errors; pages will still use the existing schema if available.
}

// Recalculates and updates Avg_Rating and Review_Count for a Product_ID
function store_update_product_rating_cache($conn, $productId)
{
    $productId = (int) $productId;
    if ($productId <= 0)
        return;

    try {
        $stmt = $conn->prepare("
            SELECT COALESCE(AVG(Rating), 0) as avg_rating, COUNT(*) as review_count
            FROM product_reviews
            WHERE Product_ID = ? AND Is_Active = 1
        ");
        $stmt->execute([$productId]);
        $res = $stmt->fetch(PDO::FETCH_ASSOC);

        $avgRating = (float) ($res['avg_rating'] ?? 0.00);
        $reviewCount = (int) ($res['review_count'] ?? 0);

        $upd = $conn->prepare("
            UPDATE products
            SET Avg_Rating = ?, Review_Count = ?
            WHERE Product_ID = ?
        ");
        $upd->execute([$avgRating, $reviewCount, $productId]);
    } catch (Exception $e) {
        // Silently ignore or log
    }
}

// Renders the star rating HTML snippet
function store_render_stars($rating, $reviewCount = null)
{
    $rating = (float) $rating;
    $output = '<div class="stars" style="font-size:0.75rem; color:#f59e0b; margin-bottom:10px; display:inline-flex; gap:2px; align-items:center;">';
    for ($i = 1; $i <= 5; $i++) {
        if ($rating >= $i) {
            $output .= '<i class="fas fa-star"></i>';
        } elseif ($rating >= $i - 0.5) {
            $output .= '<i class="fas fa-star-half-alt"></i>';
        } else {
            $output .= '<i class="far fa-star"></i>';
        }
    }

    $output .= ' <span style="color:var(--text-muted); margin-left:4px; font-weight:600;">(' . number_format($rating, 1) . ')</span>';

    if ($reviewCount !== null) {
        $output .= '<span style="color:var(--text-muted); margin-left:6px; font-weight:600; font-size:0.75rem;">' . (int) $reviewCount . ' review(s)</span>';
    }

    $output .= '</div>';
    return $output;
}

function store_resolve_product_image_url($variantImage = '', $productImage = '')
{
    $variantImage = trim((string) ($variantImage ?? ''));
    $productImage = trim((string) ($productImage ?? ''));
    $placeholder = '/INVENTORY_SYSTEM/IMAGES/placeholder.png';

    foreach ([$variantImage, $productImage] as $candidate) {
        if ($candidate === '') {
            continue;
        }

        if (filter_var($candidate, FILTER_VALIDATE_URL)) {
            return $candidate;
        }

        $relativePath = ltrim($candidate, '/');
        $absolutePath = __DIR__ . '/../' . $relativePath;

        if (file_exists($absolutePath)) {
            return '/INVENTORY_SYSTEM/' . $relativePath;
        }

        if (strpos($relativePath, 'uploads/') === 0 || strpos($relativePath, 'IMAGES/') === 0) {
            return '/INVENTORY_SYSTEM/' . $relativePath;
        }

        return '/INVENTORY_SYSTEM/' . $relativePath;
    }

    return $placeholder;
}

// Simple helper: logged-in customer
function store_is_logged_in()
{
    return !empty($_SESSION['customer_id']);
}

function store_current_customer()
{
    if (!store_is_logged_in())
        return null;
    return [
        'id' => $_SESSION['customer_id'],
        'name' => $_SESSION['customer_name'] ?? '',
        'email' => $_SESSION['customer_email'] ?? ''
    ];
}

function store_get_customer_display_id($conn, $customerId)
{
    if (!$customerId)
        return '';
    try {
        $stmt = $conn->prepare("
            SELECT Created_At, 
                   (SELECT COUNT(*) FROM customer c2 WHERE c2.Customer_ID <= c1.Customer_ID) as rank 
            FROM customer c1 
            WHERE c1.Customer_ID = ?
        ");
        $stmt->execute([$customerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $year = date('Y', strtotime($row['Created_At'] ?: 'now'));
            $rankStr = str_pad($row['rank'], 4, '0', STR_PAD_LEFT);
            return $rankStr . '-' . $year;
        }
    } catch (Exception $e) {
    }
    return '';
}

function store_load_ph_locations()
{
    $path = __DIR__ . '/data/ph_locations.json';
    if (!is_file($path)) {
        return ['provinces' => []];
    }

    $raw = file_get_contents($path);
    if ($raw === false) {
        return ['provinces' => []];
    }

    $data = json_decode($raw, true);
    if (!is_array($data) || !isset($data['provinces']) || !is_array($data['provinces'])) {
        return ['provinces' => []];
    }

    $provinces = [];
    foreach ($data['provinces'] as $province) {
        $provinceName = trim((string) ($province['name'] ?? ''));
        if ($provinceName === '') {
            continue;
        }

        $cities = [];
        foreach ($province['cities'] ?? [] as $city) {
            $cityName = trim((string) ($city['name'] ?? ''));
            if ($cityName === '') {
                continue;
            }

            $barangays = [];
            foreach ($city['barangays'] ?? [] as $barangay) {
                $barangayName = trim((string) ($barangay['name'] ?? ''));
                if ($barangayName === '') {
                    continue;
                }

                $barangays[] = [
                    'name' => $barangayName,
                    'postal' => trim((string) ($barangay['postal'] ?? ''))
                ];
            }

            usort($barangays, function ($a, $b) {
                return strcasecmp($a['name'], $b['name']);
            });

            $cities[] = [
                'name' => $cityName,
                'barangays' => $barangays
            ];
        }

        usort($cities, function ($a, $b) {
            return strcasecmp($a['name'], $b['name']);
        });

        $provinces[] = [
            'name' => $provinceName,
            'cities' => $cities
        ];
    }

    usort($provinces, function ($a, $b) {
        return strcasecmp($a['name'], $b['name']);
    });

    return ['provinces' => $provinces];
}

function store_validate_ph_location_selection($provinceName, $cityName, $barangayName)
{
    $data = store_load_ph_locations();
    $provinces = $data['provinces'] ?? [];

    foreach ($provinces as $province) {
        if (strcasecmp($province['name'] ?? '', $provinceName) !== 0) {
            continue;
        }

        foreach ($province['cities'] ?? [] as $city) {
            if (strcasecmp($city['name'] ?? '', $cityName) !== 0) {
                continue;
            }

            foreach ($city['barangays'] ?? [] as $barangay) {
                if (strcasecmp($barangay['name'] ?? '', $barangayName) === 0) {
                    return true;
                }
            }
        }
    }

    return false;
}

function store_validate_product_stock_request($conn, $productId, $variantId = null, $requestedQty = 1)
{
    global $conn;

    $productId = (int) $productId;
    $requestedQty = max(1, (int) $requestedQty);
    $variantId = $variantId ? (int) $variantId : null;

    if ($productId <= 0) {
        return ['valid' => false, 'message' => 'Product not found.'];
    }

    $productStmt = $conn->prepare("SELECT Product_ID, Product_Name, Status FROM products WHERE Product_ID = ? LIMIT 1");
    $productStmt->execute([$productId]);
    $product = $productStmt->fetch(PDO::FETCH_ASSOC);

    if (!$product) {
        return ['valid' => false, 'message' => 'Product not found.'];
    }

    if (strtoupper($product['Status'] ?? '') !== 'ACTIVE') {
        return ['valid' => false, 'message' => 'This product is currently unavailable and cannot be added to your cart.'];
    }

    if ($variantId) {
        $variantStmt = $conn->prepare("SELECT pv.Variant_ID FROM product_variants pv WHERE pv.Product_ID = ? AND pv.Variant_ID = ? LIMIT 1");
        $variantStmt->execute([$productId, $variantId]);
        if (!$variantStmt->fetch(PDO::FETCH_ASSOC)) {
            return ['valid' => false, 'message' => 'Please select a valid variant before adding this item to cart.'];
        }
    }

    $stockStmt = $conn->prepare("SELECT COALESCE(SUM(Quantity_In_Stock), 0) AS stock FROM inventory WHERE Variant_ID = ?");
    if ($variantId) {
        $stockStmt->execute([$variantId]);
    } else {
        $stockStmt = $conn->prepare("SELECT COALESCE(SUM(i.Quantity_In_Stock), 0) AS stock
            FROM inventory i
            JOIN product_variants pv ON pv.Variant_ID = i.Variant_ID
            WHERE pv.Product_ID = ?");
        $stockStmt->execute([$productId]);
    }

    $availableStock = (int) $stockStmt->fetchColumn();

    if ($availableStock <= 0) {
        return ['valid' => false, 'message' => 'This product is now Out of Stock and can no longer be added to your cart.'];
    }

    if ($requestedQty > $availableStock) {
        return ['valid' => false, 'message' => 'Unable to add item to your cart. The quantity you entered exceeds the available stock.'];
    }

    return [
        'valid' => true,
        'product_name' => $product['Product_Name'] ?? '',
        'stock' => $availableStock,
        'requested_qty' => $requestedQty,
        'variant_id' => $variantId
    ];
}

function store_cart_items()
{
    $cart = $_SESSION['cart'] ?? [];
    if (!is_array($cart) || empty($cart)) {
        return [];
    }

    $items = [];
    foreach ($cart as $key => $value) {
        if (is_array($value) && (array_key_exists('product_id', $value) || array_key_exists('variant_id', $value) || array_key_exists('qty', $value))) {
            $items[] = [
                'product_id' => intval($value['product_id'] ?? 0),
                'variant_id' => !empty($value['variant_id']) ? intval($value['variant_id']) : null,
                'qty' => max(1, intval($value['qty'] ?? 1)),
                'cart_index' => $key
            ];
            continue;
        }

        if (is_numeric($value) && is_string($key)) {
            $items[] = [
                'product_id' => intval($key),
                'variant_id' => null,
                'qty' => max(1, intval($value)),
                'cart_index' => $key
            ];
        }
    }

    return $items;
}

function store_cart_count()
{
    return count(store_cart_items());
}

/**
 * Check if cart or list of cart items contains any product in 'Shoes' category
 */
function store_cart_has_shoes($conn, array $cartItems): bool
{
    if (empty($cartItems)) {
        return false;
    }

    $productIds = [];
    foreach ($cartItems as $item) {
        $pid = (int) ($item['product_id'] ?? 0);
        if ($pid > 0) {
            $productIds[] = $pid;
        }
    }

    $productIds = array_unique($productIds);
    if (empty($productIds)) {
        return false;
    }

    $placeholders = implode(',', array_fill(0, count($productIds), '?'));
    $stmt = $conn->prepare("
        SELECT COUNT(*) 
        FROM products p
        JOIN category c ON p.Category_ID = c.Category_ID
        WHERE p.Product_ID IN ($placeholders)
          AND (c.Category_Name = 'Shoes' OR c.Category_ID = 1)
    ");
    $stmt->execute(array_values($productIds));
    return ((int) $stmt->fetchColumn()) > 0;
}

/**
 * Fetch available freebie sock variant with stock > 0 in inventory
 */
function store_get_available_freebie_sock($conn): ?array
{
    try {
        $stmt = $conn->query("
            SELECT 
                pv.Variant_ID,
                pv.Product_ID,
                p.Product_Name,
                p.Brand,
                IFNULL(i.Quantity_In_Stock, 0) AS stock,
                c.Category_Name
            FROM product_variants pv
            INNER JOIN products p ON pv.Product_ID = p.Product_ID
            INNER JOIN category c ON p.Category_ID = c.Category_ID
            INNER JOIN inventory i ON pv.Variant_ID = i.Variant_ID
            WHERE p.Status = 'ACTIVE'
              AND i.Quantity_In_Stock > 0
              AND (c.Category_Name = 'Sock-Freebies' OR c.Category_ID = 6 OR (c.Category_Name = 'Socks' AND p.Selling_Price = 0))
            ORDER BY i.Quantity_In_Stock DESC, pv.Variant_ID ASC
            LIMIT 1
        ");
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $row : null;
    } catch (Exception $e) {
        return null;
    }
}

?>