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

    $conn->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS customer_cart (
            Cart_ID INT AUTO_INCREMENT PRIMARY KEY,
            Customer_ID INT NOT NULL,
            Product_ID INT NOT NULL,
            Variant_ID INT DEFAULT NULL,
            Qty INT NOT NULL DEFAULT 1,
            Created_At DATETIME DEFAULT CURRENT_TIMESTAMP,
            Updated_At DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY (Customer_ID)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
    SQL);

    // OTP request ledger: server-side proof of code issuance, verification and
    // single-use consumption. Nothing about OTP validity lives in the session,
    // so clients cannot forge a verified state by editing cookies/JS.
    $conn->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS store_otp (
            id INT AUTO_INCREMENT PRIMARY KEY,
            email VARCHAR(200) NOT NULL,
            purpose VARCHAR(20) NOT NULL,
            otp_hash VARCHAR(255) NOT NULL,
            attempts INT NOT NULL DEFAULT 0,
            verified TINYINT(1) NOT NULL DEFAULT 0,
            used TINYINT(1) NOT NULL DEFAULT 0,
            expires_at DATETIME NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_email_purpose (email, purpose),
            KEY idx_created (created_at)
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

    // ── Chat Messages Table ──
    $conn->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS chat_messages (
            Message_ID INT AUTO_INCREMENT PRIMARY KEY,
            Customer_ID INT NOT NULL,
            Order_ID INT DEFAULT NULL,
            Sender_Type ENUM('CUSTOMER','CASHIER','SYSTEM') NOT NULL DEFAULT 'CUSTOMER',
            Sender_ID INT DEFAULT NULL,
            Message TEXT NOT NULL,
            Reply_To INT DEFAULT NULL,
            Is_Read TINYINT(1) NOT NULL DEFAULT 0,
            Created_At TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_customer (Customer_ID),
            INDEX idx_order (Order_ID),
            INDEX idx_sender (Sender_Type, Sender_ID),
            INDEX idx_unread (Customer_ID, Sender_Type, Is_Read)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
    SQL);

    // Add Reply_To column if it doesn't exist (migration for existing tables)
    try {
        $conn->exec("ALTER TABLE chat_messages ADD COLUMN Reply_To INT DEFAULT NULL AFTER Message");
    } catch (Throwable $e) {
        // Column already exists, ignore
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
    $placeholder = '../IMAGES/placeholder.png';

    foreach ([$variantImage, $productImage] as $candidate) {
        if ($candidate === '') {
            continue;
        }

        if (filter_var($candidate, FILTER_VALIDATE_URL)) {
            return $candidate;
        }

        $relativePath = ltrim($candidate, '/');
        $absolutePath = __DIR__ . '/../' . $relativePath;

        $host = $_SERVER['HTTP_HOST'] ?? '';
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https://' : 'http://';
        $subdomainPrefix = (stripos($host, 'shop.') === 0) ? ($scheme . substr($host, 5) . '/') : '../';

        if (file_exists($absolutePath)) {
            return $subdomainPrefix . $relativePath;
        }

        if (strpos($relativePath, 'uploads/') === 0 || strpos($relativePath, 'IMAGES/') === 0) {
            return $subdomainPrefix . $relativePath;
        }

        return $subdomainPrefix . $relativePath;
    }

    return $placeholder;
}

// Simple helper: logged-in customer
function store_is_logged_in()
{
    return !empty($_SESSION['customer_id']);
}

// Normalizes a Philippine mobile number to the canonical 09XXXXXXXXX form so
// 9123456789, 09123456789 and +639123456789 are all treated as the same number.
function store_normalize_phone($raw): string
{
    $d = preg_replace('/[^0-9]/', '', (string) $raw);
    if (strlen($d) > 10) {
        if (strpos($d, '63') === 0) {
            $d = substr($d, 2);
        } elseif (strpos($d, '063') === 0) {
            $d = substr($d, 3);
        }
        if (strlen($d) > 10 && $d[0] === '0') {
            $d = substr($d, 1);
        }
    }
    return strlen($d) === 10 ? '0' . $d : $d;
}

// Prevent authenticated pages from being cached so the browser Back button
// cannot restore them (or their cached copy) after logout.
function store_no_cache_headers(): void
{
    if (headers_sent()) {
        return;
    }
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
}

// Outputs a page that redirects to $url by replacing the current history
// entry instead of pushing a new one. This keeps the Sign In / Sign Up page
// and its POST out of history, so the browser Back button never triggers a
// "Confirm Form Resubmission" prompt or returns to an auth page.
function store_replace_redirect(string $url): void
{
    $jsonUrl = json_encode($url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    $htmlUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
    echo '<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Redirecting...</title>
<script>
    window.location.replace(' . $jsonUrl . ');
</script>
<meta http-equiv="refresh" content="0;url=' . $htmlUrl . '">
</head>
<body>
</body>
</html>';
    exit;
}

/**
 * Session-based CSRF token for the storefront.
 * State-changing AJAX/form requests must submit this token (via the
 * X-CSRF-Token header injected by the shared fetch wrapper, or a hidden
 * csrf_token field for classic form posts) or they are rejected.
 */
function store_csrf_token(): string
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (empty($_SESSION['store_csrf_token']) || !is_string($_SESSION['store_csrf_token'])) {
        $_SESSION['store_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['store_csrf_token'];
}

/**
 * <script> block exposing the CSRF token as window.STORE_CSRF_TOKEN.
 * Call from the storefront header so every same-origin fetch can attach it.
 */
function store_csrf_js(): string
{
    return '<script>window.STORE_CSRF_TOKEN=' . json_encode(store_csrf_token(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>';
}

/**
 * Hidden input field carrying the CSRF token for classic HTML form POSTs.
 */
function store_csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(store_csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

/**
 * Constant-time comparison of a submitted token (header or field) against
 * the session token.
 */
function store_verify_csrf(): bool
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $sessionToken = $_SESSION['store_csrf_token'] ?? '';
    if (!is_string($sessionToken) || $sessionToken === '') {
        return false;
    }
    $sent = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    return is_string($sent) && hash_equals($sessionToken, $sent);
}

/**
 * Reject state-changing JSON requests that did not carry a valid CSRF token.
 */
function store_require_csrf_json(): void
{
    if (!store_verify_csrf()) {
        header('Content-Type: application/json');
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Your session expired. Please refresh the page and try again.']);
        exit;
    }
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
            $cityPostal = trim((string) ($city['postal'] ?? ''));

            $barangays = [];
            foreach ($city['barangays'] ?? [] as $barangay) {
                if (is_string($barangay)) {
                    $bName = trim($barangay);
                    if ($bName !== '') {
                        $barangays[] = [
                            'name' => $bName,
                            'postal' => $cityPostal
                        ];
                    }
                } elseif (is_array($barangay)) {
                    $bName = trim((string) ($barangay['name'] ?? $barangay['label'] ?? ''));
                    if ($bName !== '') {
                        $barangays[] = [
                            'name' => $bName,
                            'postal' => trim((string) ($barangay['postal'] ?? $cityPostal))
                        ];
                    }
                }
            }

            usort($barangays, function ($a, $b) {
                return strcasecmp($a['name'], $b['name']);
            });

            $cities[] = [
                'name' => $cityName,
                'postal' => $cityPostal,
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

        if (is_numeric($value) && (is_string($key) || is_int($key))) {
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
 * Product IDs currently covered by an ACTIVE Buy-1-Take-1 (B1T1) promotion.
 */
function store_b1t1_product_ids(PDO $conn): array
{
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        $stmt = $conn->prepare(
            "SELECT DISTINCT pv.Product_ID FROM promotion_products pp
             JOIN promotions pr ON pr.Promo_ID = pp.Promo_ID
             JOIN product_variants pv ON pp.Variant_ID = pv.Variant_ID
             WHERE pr.Is_Active = 1 AND UPPER(pr.Discount_Type) = 'B1T1'
               AND CURDATE() BETWEEN pr.Start_Date AND pr.End_Date
               AND (pp.Qty_Limit IS NULL OR pp.Qty_Used < pp.Qty_Limit)"
        );
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $pid) {
            $cache[] = (int) $pid;
        }
    }
    return $cache;
}

/**
 * Variant IDs currently covered by an ACTIVE Buy-1-Take-1 (B1T1) promotion.
 * All variants belonging to an active B1T1 parent Product ID qualify.
 */
function store_b1t1_variant_ids(PDO $conn): array
{
    static $cache = null;
    if ($cache === null) {
        $pids = store_b1t1_product_ids($conn);
        $cache = [];
        if (!empty($pids)) {
            $ph = implode(',', array_fill(0, count($pids), '?'));
            $stmt = $conn->prepare("SELECT Variant_ID FROM product_variants WHERE Product_ID IN ($ph)");
            $stmt->execute($pids);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $vid) {
                $cache[] = (int) $vid;
            }
        }
    }
    return $cache;
}

/**
 * Quantity helper for B1T1 items.
 * Per requirement: one scan/add must remain one item/quantity.
 * Does not force even pairs or auto-add extra units.
 */
function store_snap_b1t1_qty(PDO $conn, int $variantId, int $qty): int
{
    return max(1, $qty);
}

/**
 * Compute active promo discounts for the given cart items.
 * Core rule: B1T1 is applied per parent Product ID, NOT per Variant.
 *
 * Returns:
 *   total_discount : float  (sum of all promo discounts)
 *   lines          : array  (variant_id, promo_id, promo_name, discount, free_qty)
 *   promo_names    : array  (distinct promo names)
 */
function store_compute_promo_discounts($conn, array $cartItems): array
{
    $result = ['total_discount' => 0.0, 'lines' => [], 'promo_names' => []];

    if (empty($cartItems)) {
        return $result;
    }

    $pids = array_values(array_unique(array_filter(array_map(function ($i) {
        return (int) ($i['product_id'] ?? 0);
    }, $cartItems))));

    $prices = [];
    if (!empty($pids)) {
        $ph = implode(',', array_fill(0, count($pids), '?'));
        $stmt = $conn->prepare("SELECT Product_ID, Selling_Price FROM products WHERE Product_ID IN ($ph)");
        $stmt->execute($pids);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $prices[(int) $r['Product_ID']] = (float) $r['Selling_Price'];
        }
    }

    $activePromos = [];
    try {
        $stmt = $conn->prepare("
            SELECT p.Promo_ID, p.Promo_Name, p.Discount_Type, p.Discount_Value,
                   GROUP_CONCAT(DISTINCT pp.Variant_ID) AS Variant_IDs,
                   GROUP_CONCAT(DISTINCT pv.Product_ID) AS Product_IDs
            FROM promotions p
            LEFT JOIN promotion_products pp ON p.Promo_ID = pp.Promo_ID
                AND (pp.Qty_Limit IS NULL OR pp.Qty_Used < pp.Qty_Limit)
            LEFT JOIN product_variants pv ON pp.Variant_ID = pv.Variant_ID
            WHERE p.Is_Active = 1 AND CURDATE() BETWEEN p.Start_Date AND p.End_Date
            GROUP BY p.Promo_ID
        ");
        $stmt->execute();
        $activePromos = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return $result;
    }

    if (empty($activePromos)) {
        return $result;
    }

    $lines = [];
    $b1t1Groups = [];
    $otherItems = [];

    foreach ($cartItems as $item) {
        $vId = (int) ($item['variant_id'] ?? 0);
        $qty = (int) ($item['qty'] ?? 1);
        $pid = (int) ($item['product_id'] ?? 0);
        if ($vId <= 0 || $qty <= 0 || !isset($prices[$pid])) {
            continue;
        }

        $promo = null;
        foreach ($activePromos as $p) {
            $pType = strtoupper((string) ($p['Discount_Type'] ?? ''));
            if ($pType === 'B1T1') {
                $prodIds = array_filter(array_map('trim', explode(',', $p['Product_IDs'] ?? '')));
                if (in_array((string) $pid, $prodIds, true)) {
                    $promo = $p;
                    break;
                }
            } else {
                $varIds = array_filter(array_map('trim', explode(',', $p['Variant_IDs'] ?? '')));
                if (in_array((string) $vId, $varIds, true)) {
                    $promo = $p;
                    break;
                }
            }
        }
        if (!$promo) {
            continue;
        }

        $promoType = strtoupper((string) ($promo['Discount_Type'] ?? ''));
        if ($promoType === 'B1T1') {
            $key = $promo['Promo_ID'] . '_' . $pid;
            if (!isset($b1t1Groups[$key])) {
                $b1t1Groups[$key] = [
                    'promo' => $promo,
                    'product_id' => $pid,
                    'unit_price' => $prices[$pid],
                    'items' => []
                ];
            }
            $b1t1Groups[$key]['items'][] = [
                'variant_id' => $vId,
                'qty' => $qty,
                'product_id' => $pid
            ];
        } else {
            $otherItems[] = [
                'variant_id' => $vId,
                'qty' => $qty,
                'product_id' => $pid,
                'promo' => $promo,
                'unit_price' => $prices[$pid]
            ];
        }
    }

    // Process non-B1T1 promos
    foreach ($otherItems as $oi) {
        $promo = $oi['promo'];
        $promoType = strtoupper((string) ($promo['Discount_Type'] ?? ''));
        $unitPrice = $oi['unit_price'];
        $qty = $oi['qty'];
        $vId = $oi['variant_id'];

        $discount = 0.0;
        if ($promoType === 'PERCENTAGE') {
            $discount = ($unitPrice * $qty) * ((float) ($promo['Discount_Value'] ?? 0) / 100.0);
        } elseif ($promoType === 'FIXED') {
            $discount = (float) ($promo['Discount_Value'] ?? 0) * $qty;
        }

        if ($discount > 0) {
            $lines[] = [
                'variant_id' => $vId,
                'product_id' => $oi['product_id'],
                'promo_id' => (int) $promo['Promo_ID'],
                'promo_name' => (string) $promo['Promo_Name'],
                'promo_type' => $promoType,
                'discount' => round($discount, 2),
                'free_qty' => 0,
            ];
        }
    }

    // Process B1T1 groups (per parent Product_ID)
    foreach ($b1t1Groups as $group) {
        $promo = $group['promo'];
        $unitPrice = $group['unit_price'];
        $totalQty = array_sum(array_column($group['items'], 'qty'));
        $totalFree = intdiv($totalQty, 2);
        $totalDiscount = $totalFree * $unitPrice;

        if ($totalDiscount > 0) {
            $remFree = $totalFree;
            foreach ($group['items'] as $gItem) {
                $itemFree = min($remFree, $gItem['qty']);
                $itemDiscount = $itemFree * $unitPrice;
                $remFree -= $itemFree;

                $lines[] = [
                    'variant_id' => $gItem['variant_id'],
                    'product_id' => $gItem['product_id'],
                    'promo_id' => (int) $promo['Promo_ID'],
                    'promo_name' => (string) $promo['Promo_Name'],
                    'promo_type' => 'B1T1',
                    'discount' => round($itemDiscount, 2),
                    'free_qty' => $itemFree,
                ];
            }
        }
    }

    $result['lines'] = $lines;
    $result['total_discount'] = round(array_sum(array_column($lines, 'discount')), 2);
    $result['promo_names'] = array_values(array_unique(array_column($lines, 'promo_name')));
    return $result;
}

/**
 * Returns any cart items that are associated with a promo whose quota is exhausted
 * (i.e. Qty_Limit is NOT NULL and Qty_Used >= Qty_Limit or remaining limit < required qty, OR Is_Active = 0).
 */
function store_check_exhausted_promos($conn, array $cartItems): array
{
    $exhausted = [];
    if (empty($cartItems)) {
        return $exhausted;
    }

    foreach ($cartItems as $item) {
        $vId = (int) ($item['variant_id'] ?? 0);
        $qty = (int) ($item['qty'] ?? 1);
        if ($vId <= 0)
            continue;

        try {
            $stmt = $conn->prepare("
                SELECT p.Promo_ID, p.Promo_Name, p.Discount_Type, p.Discount_Value, p.Is_Active,
                       pp.Qty_Limit, pp.Qty_Used, prod.Product_Name
                FROM promotion_products pp
                JOIN promotions p ON pp.Promo_ID = p.Promo_ID
                JOIN product_variants pv ON pp.Variant_ID = pv.Variant_ID
                JOIN products prod ON pv.Product_ID = prod.Product_ID
                WHERE pp.Variant_ID = ?
                   OR (UPPER(p.Discount_Type) = 'B1T1' AND pv.Product_ID = (SELECT Product_ID FROM product_variants WHERE Variant_ID = ? LIMIT 1) AND p.Is_Active = 1)
                ORDER BY p.Promo_ID DESC,
                         (pp.Qty_Limit IS NULL OR pp.Qty_Used < pp.Qty_Limit) DESC
                LIMIT 1
            ");
            $stmt->execute([$vId, $vId]);
            $promo = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($promo) {
                $limit = $promo['Qty_Limit'] !== null ? (int) $promo['Qty_Limit'] : null;
                $used = (int) $promo['Qty_Used'];
                $promoType = strtoupper((string) ($promo['Discount_Type'] ?? ''));

                $requiredUnits = ($promoType === 'B1T1') ? intdiv($qty, 2) : $qty;
                if ($requiredUnits <= 0)
                    $requiredUnits = 1;

                $isExhausted = false;
                if ($limit !== null) {
                    if ($used >= $limit || ($limit - $used) < $requiredUnits) {
                        $isExhausted = true;
                    }
                } elseif ((int) $promo['Is_Active'] === 0) {
                    $isExhausted = true;
                }

                if ($isExhausted) {
                    $exhausted[] = [
                        'variant_id' => $vId,
                        'product_name' => (string) ($promo['Product_Name'] ?? 'Product'),
                        'promo_name' => (string) ($promo['Promo_Name'] ?? 'Promotion'),
                        'qty_limit' => $limit,
                        'qty_used' => $used,
                        'available' => $limit !== null ? max(0, $limit - $used) : 0
                    ];
                }
            }
        } catch (Exception $e) {
            // Ignore database errors
        }
    }

    return $exhausted;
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
 * Return total quantity of Shoes products in the given cart items.
 */
function store_cart_shoes_qty($conn, array $cartItems): int
{
    if (empty($cartItems)) {
        return 0;
    }

    $productIds = [];
    foreach ($cartItems as $item) {
        $pid = (int) ($item['product_id'] ?? 0);
        if ($pid > 0) {
            $productIds[$pid] = true;
        }
    }
    $productIds = array_keys($productIds);
    if (empty($productIds)) {
        return 0;
    }

    $placeholders = implode(',', array_fill(0, count($productIds), '?'));
    $stmt = $conn->prepare("
        SELECT p.Product_ID
        FROM products p
        JOIN category c ON p.Category_ID = c.Category_ID
        WHERE p.Product_ID IN ($placeholders)
          AND (c.Category_Name = 'Shoes' OR c.Category_ID = 1)
    ");
    $stmt->execute(array_values($productIds));
    $shoeIds = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'Product_ID');
    $shoeIdSet = array_flip($shoeIds);

    $total = 0;
    foreach ($cartItems as $item) {
        $pid = (int) ($item['product_id'] ?? 0);
        if (isset($shoeIdSet[$pid])) {
            $total += (int) ($item['qty'] ?? 1);
        }
    }
    return $total;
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

/**
 * Save customer session cart to database.
 */
function store_save_customer_cart(PDO $conn, int $customerId, array $cartItems): void
{
    if ($customerId <= 0) {
        return;
    }
    try {
        $del = $conn->prepare("DELETE FROM customer_cart WHERE Customer_ID = ?");
        $del->execute([$customerId]);

        $ins = $conn->prepare("INSERT INTO customer_cart (Customer_ID, Product_ID, Variant_ID, Qty) VALUES (?, ?, ?, ?)");
        foreach ($cartItems as $item) {
            if (!is_array($item)) {
                continue;
            }
            $pid = intval($item['product_id'] ?? 0);
            $vid = !empty($item['variant_id']) ? intval($item['variant_id']) : null;
            $qty = max(1, intval($item['qty'] ?? 1));
            if ($pid > 0) {
                $ins->execute([$customerId, $pid, $vid, $qty]);
            }
        }
    } catch (Exception $e) {
        // Suppress or handle error
    }
}

/**
 * Load customer cart from database into $_SESSION['cart'].
 * Merges existing session cart items if present.
 */
const STORE_OTP_EXPIRES_SECONDS = 600; // 10 min OTP validity
const STORE_OTP_RESEND_SECONDS = 300;  // 5 min resend cooldown
const STORE_OTP_MAX_PER_24H = 3;       // max OTP requests per email+purpose per 24h

/**
 * Issue a new OTP for the given purpose ('signup' or 'forgot').
 * Enforces, server-side: 3 requests per email per 24h and a 5-minute
 * resend cooldown. Issuing a new code invalidates every previous code
 * for the same email+purpose (only the latest row is ever usable).
 *
 * Returns ['ok'=>bool, 'otp'=>?string, 'otp_id'=>?int, 'cooldown'=>int, 'limit'=>bool, 'error'=>?string]
 */
function store_otp_issue(PDO $conn, string $purpose, string $email): array
{
    $email = strtolower(trim($email));
    $purpose = in_array($purpose, ['signup', 'forgot', 'email_change'], true) ? $purpose : 'signup';
    $bad = ['ok' => false, 'otp' => null, 'otp_id' => null, 'cooldown' => 0, 'limit' => false, 'error' => null];

    try {
        // Rolling 24h request cap
        $q = $conn->prepare("SELECT COUNT(*) FROM store_otp WHERE email = ? AND purpose = ? AND created_at >= (NOW() - INTERVAL 24 HOUR)");
        $q->execute([$email, $purpose]);
        if ((int) $q->fetchColumn() >= STORE_OTP_MAX_PER_24H) {
            $bad['limit'] = true;
            $bad['error'] = 'You have reached the maximum number of verification code requests for this email. Please try again after 24 hours.';
            return $bad;
        }

        // 5-minute resend cooldown (measured from the most recently issued code)
        $q = $conn->prepare("SELECT id, created_at FROM store_otp WHERE email = ? AND purpose = ? ORDER BY id DESC LIMIT 1");
        $q->execute([$email, $purpose]);
        $latest = $q->fetch(PDO::FETCH_ASSOC);
        if ($latest) {
            $cooldown = STORE_OTP_RESEND_SECONDS - (time() - strtotime($latest['created_at']));
            if ($cooldown > 0) {
                $bad['cooldown'] = $cooldown;
                $bad['error'] = 'Please wait before requesting another code.';
                return $bad;
            }
        }

        $otp = strval(random_int(100000, 999999));
        $hash = password_hash($otp, PASSWORD_DEFAULT);
        $ins = $conn->prepare("INSERT INTO store_otp (email, purpose, otp_hash, expires_at) VALUES (?, ?, ?, (NOW() + INTERVAL " . (int) STORE_OTP_EXPIRES_SECONDS . " SECOND))");
        $ins->execute([$email, $purpose, $hash]);
        $otpId = (int) $conn->lastInsertId();

        // Any previous code for this email+purpose is now invalid.
        $conn->prepare("UPDATE store_otp SET used = 1 WHERE email = ? AND purpose = ? AND id != ?")
            ->execute([$email, $purpose, $otpId]);

        return ['ok' => true, 'otp' => $otp, 'otp_id' => $otpId, 'cooldown' => STORE_OTP_RESEND_SECONDS, 'limit' => false, 'error' => null];
    } catch (Exception $e) {
        $bad['error'] = 'Could not generate a verification code. Please try again.';
        return $bad;
    }
}

/**
 * Verify an entered code against the stored (email, purpose, id) row.
 * The row must belong to the correct email + purpose, not be used,
 * not be expired, and match the entered code. When $commitVerified is
 * true the row is marked verified so a later reset/INSERT can trust it.
 *
 * Returns ['ok'=>bool, 'error'=>?string]
 */
function store_otp_verify(PDO $conn, string $purpose, string $email, int $otpId, string $entered, bool $commitVerified): array
{
    $email = strtolower(trim($email));
    try {
        $q = $conn->prepare("SELECT id, email, purpose, otp_hash, attempts, verified, used, expires_at FROM store_otp WHERE id = ?");
        $q->execute([$otpId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);

        if (!$row || strcasecmp($row['email'], $email) !== 0 || $row['purpose'] !== $purpose) {
            return ['ok' => false, 'error' => 'Verification code not found. Please request a new one.'];
        }
        if ((int) $row['used'] === 1) {
            return ['ok' => false, 'error' => 'This verification code has already been used. Please request a new one.'];
        }
        if ($row['expires_at'] !== null && strtotime($row['expires_at']) < time()) {
            return ['ok' => false, 'error' => 'Verification code expired. Please request a new one.'];
        }
        if (!password_verify(trim($entered), $row['otp_hash'])) {
            $conn->prepare("UPDATE store_otp SET attempts = attempts + 1 WHERE id = ?")->execute([$otpId]);
            return ['ok' => false, 'error' => 'Incorrect verification code. Please try again.'];
        }
        if ($commitVerified) {
            $conn->prepare("UPDATE store_otp SET verified = 1 WHERE id = ?")->execute([$otpId]);
        }
        return ['ok' => true, 'error' => null];
    } catch (Exception $e) {
        return ['ok' => false, 'error' => 'Something went wrong while verifying your code. Please try again.'];
    }
}

/**
 * Latest OTP row for an email+purpose, or null.
 */
function store_otp_latest(PDO $conn, string $purpose, string $email): ?array
{
    $email = strtolower(trim($email));
    try {
        $q = $conn->prepare("SELECT id, email, purpose, verified, used, expires_at, created_at FROM store_otp WHERE email = ? AND purpose = ? ORDER BY id DESC LIMIT 1");
        $q->execute([$email, $purpose]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Exception $e) {
        return null;
    }
}

/**
 * Seconds remaining before a new code can be requested (0 = allowed now).
 */
function store_otp_cooldown_left(PDO $conn, string $purpose, string $email): int
{
    $row = store_otp_latest($conn, $purpose, $email);
    if (!$row) {
        return 0;
    }
    $left = STORE_OTP_RESEND_SECONDS - (time() - strtotime($row['created_at']));
    return max(0, $left);
}

/**
 * True only when the OTP row for this exact pending flow was genuinely
 * verified server-side, is still the latest, unused and unexpired.
 */
function store_otp_require_verified(PDO $conn, string $purpose, string $email, int $otpId): bool
{
    $row = store_otp_latest($conn, $purpose, $email);
    if (!$row || (int) $row['id'] !== $otpId) {
        return false;
    }
    if ((int) $row['used'] === 1) {
        return false;
    }
    if ($row['expires_at'] !== null && strtotime($row['expires_at']) < time()) {
        return false;
    }
    return (int) $row['verified'] === 1;
}

/**
 * Mark an OTP as consumed (single-use enforcement).
 */
function store_otp_consume(PDO $conn, int $otpId): void
{
    if ($otpId <= 0) {
        return;
    }
    try {
        $conn->prepare("UPDATE store_otp SET used = 1 WHERE id = ?")->execute([$otpId]);
    } catch (Exception $e) {
    }
}

/**
 * Delete an OTP row (e.g. when the email could not be sent, so it does not
 * consume the user's resend quota or count toward the 24h request cap).
 */
function store_otp_purge(PDO $conn, int $otpId): void
{
    if ($otpId <= 0) {
        return;
    }
    try {
        $conn->prepare("DELETE FROM store_otp WHERE id = ?")->execute([$otpId]);
    } catch (Exception $e) {
    }
}

/**
 * Format a seconds value as M:SS for countdown messages (e.g. 299 -> 4:59).
 */
function store_format_cooldown(int $seconds): string
{
    return sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
}

function store_load_customer_cart(PDO $conn, int $customerId): void
{
    if ($customerId <= 0) {
        return;
    }
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    try {
        $stmt = $conn->prepare("SELECT Product_ID, Variant_ID, Qty FROM customer_cart WHERE Customer_ID = ?");
        $stmt->execute([$customerId]);
        $dbItems = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $sessionCart = store_cart_items();

        $merged = [];
        // Load DB items
        foreach ($dbItems as $row) {
            $pid = intval($row['Product_ID']);
            $vid = !empty($row['Variant_ID']) ? intval($row['Variant_ID']) : null;
            $qty = max(1, intval($row['Qty']));
            $key = $pid . '_' . ($vid ?? 0);
            $merged[$key] = [
                'product_id' => $pid,
                'variant_id' => $vid,
                'qty' => $qty
            ];
        }

        // Merge any existing session cart items
        foreach ($sessionCart as $item) {
            $pid = intval($item['product_id'] ?? 0);
            $vid = !empty($item['variant_id']) ? intval($item['variant_id']) : null;
            $qty = max(1, intval($item['qty'] ?? 1));
            if ($pid <= 0)
                continue;
            $key = $pid . '_' . ($vid ?? 0);
            if (isset($merged[$key])) {
                $merged[$key]['qty'] += $qty;
            } else {
                $merged[$key] = [
                    'product_id' => $pid,
                    'variant_id' => $vid,
                    'qty' => $qty
                ];
            }
        }

        $_SESSION['cart'] = array_values($merged);
        store_save_customer_cart($conn, $customerId, $_SESSION['cart']);
    } catch (Exception $e) {
        // Fallback
    }
}

function store_sync_customer_cart(PDO $conn, int $customerId): void
{
    if ($customerId <= 0) {
        return;
    }
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    try {
        $stmt = $conn->prepare("SELECT Product_ID, Variant_ID, Qty FROM customer_cart WHERE Customer_ID = ?");
        $stmt->execute([$customerId]);

        $_SESSION['cart'] = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $productId = (int) $row['Product_ID'];
            if ($productId <= 0) {
                continue;
            }

            $_SESSION['cart'][] = [
                'product_id' => $productId,
                'variant_id' => !empty($row['Variant_ID']) ? (int) $row['Variant_ID'] : null,
                'qty' => max(1, (int) $row['Qty'])
            ];
        }
    } catch (Exception $e) {
        // Keep the current session cart if the database cart cannot be read.
    }
}

?>