<?php
date_default_timezone_set('Asia/Manila');

/**
 * Ensure the double-submit CSRF cookie exists for admin-side AJAX.
 * The JS layer (functionality.js / includes) reads it and echoes it back via
 * the X-CSRF-Token header; endpoints verify it with verify_app_csrf().
 */
function ensure_app_csrf_cookie(): void
{
    $cookieName = 'app_csrf';
    if (!empty($_COOKIE[$cookieName]) && is_string($_COOKIE[$cookieName]) && preg_match('/^[a-f0-9]{64}$/', $_COOKIE[$cookieName])) {
        return;
    }
    $value = bin2hex(random_bytes(32));
    if (!headers_sent()) {
        setcookie($cookieName, $value, 0, '/', '', !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off', false);
        $_COOKIE[$cookieName] = $value;
    }
}

/**
 * Constant-time verification of the admin CSRF double-submit cookie against
 * a submitted token (X-CSRF-Token header or csrf_token field).
 */
function verify_app_csrf(): bool
{
    $cookie = $_COOKIE['app_csrf'] ?? '';
    if (!is_string($cookie) || !preg_match('/^[a-f0-9]{64}$/', $cookie)) {
        return false;
    }
    $sent = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    return is_string($sent) && hash_equals($cookie, $sent);
}

ensure_app_csrf_cookie();

class Database
{
    private $host = "localhost";
    private $db = "u471803939_inventory_db";
    private $user = "u471803939_inventory_user";
    private $pass = "KicksSouth08";
    public $conn;

    public function getConnection()
    {
        try {
            $this->conn = new PDO("mysql:host=$this->host;dbname=$this->db", $this->user, $this->pass);
            $this->conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->conn->exec("SET NAMES utf8");
            $this->conn->exec("SET time_zone = '+08:00'"); // Philippine Time
        } catch (PDOException $e) {
            try {
                $this->conn = new PDO("mysql:host=localhost;dbname=$this->db", "root", "");
                $this->conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                $this->conn->exec("SET NAMES utf8");
            } catch (PDOException $e2) {
                try {
                    $this->conn = new PDO("mysql:host=localhost;dbname=inventory_db", "root", "");
                    $this->conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
                    $this->conn->exec("SET NAMES utf8");
                } catch (PDOException $e3) {
                    die("<div style='font-family:\"Jakarta Sans\", sans-serif;padding:20px;background:#fee2e2;color:#6d1b1b;border-left:4px solid #e74c3c;border-radius:6px;margin:20px;'>"
                        . "<strong>Database Connection Error:</strong> " . htmlspecialchars($e->getMessage())
                        . "<br><small>Please make sure MySQL is running in XAMPP.</small></div>");
                }
            }
        }
        return $this->conn;
    }
}


/**
 * Centralized Role-Based Access Control
 * 
 * @param array|string $allowedRoles  List of roles allowed to access the page (e.g., ['ADMIN', 'OWNER'])
 * @param string       $redirectUrl   URL to redirect if unauthorized (default: dashboard.php)
 */
function redirectToLoginWithMessage($message)
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    $_SESSION = [];
    session_destroy();

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }

    session_write_close();
    $redirectUrl = 'login.php?auth_message=' . urlencode($message);
    header('Location: ' . $redirectUrl);
    exit;
}

function validateActiveSession($conn)
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    if (empty($_SESSION['User_id'])) {
        return false;
    }

    $stmt = $conn->prepare("SELECT Status FROM users WHERE User_ID = ?");
    $stmt->execute([(int) $_SESSION['User_id']]);
    $status = $stmt->fetchColumn();

    if ($status !== 'ACTIVE') {
        redirectToLoginWithMessage('Account has been deactivated, please call or inform the admin.');
    }

    return true;
}

function ensureHandledDateColumns(PDO $conn): void
{
    try {
        $conn->exec("ALTER TABLE sales ADD COLUMN IF NOT EXISTS Handled_Date TIMESTAMP NULL DEFAULT NULL AFTER Handled_By");
        $conn->exec("ALTER TABLE customer_orders ADD COLUMN IF NOT EXISTS Handled_Date TIMESTAMP NULL DEFAULT NULL AFTER Handled_By");
        $conn->exec("UPDATE sales SET Handled_Date = Sale_Date WHERE Handled_By IS NOT NULL AND Handled_Date IS NULL");
    } catch (Exception $e) {
        // Swallow schema errors to avoid breaking the page when the table is unavailable.
    }
}

/**
 * The one definition of a pending purchase order line, shared by the dashboard
 * card and its detail modal so the two can never drift apart.
 *
 * The rule is deliberately Status = 'PENDING' and nothing broader. A line stays
 * PENDING until the receiving screen first touches it: purchase_orders.php sets
 * 'APPROVED' once any units are processed and 'RECEIVED' only when the ordered
 * quantity is fully accounted for, so PENDING is exactly "awaiting first
 * receipt" and no other status is admitted here.
 *
 * purchase_orders stores one row per ordered variant rather than one row per PO
 * document, so a line is a row: three variants of one shoe under one PO_Number
 * are three pending lines.
 */
function pendingPurchaseOrderLineWhere(string $alias = 'po'): string
{
    $prefix = ($alias !== '') ? $alias . '.' : '';

    return "{$prefix}Status = 'PENDING'";
}

/**
 * Run a single metric query, returning $fallback if it fails.
 *
 * Every dashboard metric used to sit inside one shared try/catch, so a single
 * failing query jumped straight to the catch and reset all of them to 0 at once.
 * That is how the Pending PO card could read 0 while its modal, which is a
 * separate request with its own error handling, still listed its rows: the card's
 * query had succeeded and its value was then overwritten.
 *
 * Each metric is now isolated, so one broken query costs only its own card, and
 * the failure is logged with the metric name, the SQL and the driver message so
 * the offending query can be identified rather than guessed at.
 */
function metric_query(PDO $conn, string $sql, string $name = 'metric', $fallback = 0)
{
    try {
        $value = $conn->query($sql)->fetchColumn();

        return ($value === false || $value === null) ? $fallback : $value;
    } catch (PDOException $e) {
        error_log("dashboard metric [$name] failed: " . $e->getMessage() . " | SQL: " . preg_replace('/\s+/', ' ', $sql));

        return $fallback;
    }
}

/**
 * Row-returning counterpart to metric_query(), for the metrics that feed lists
 * and charts rather than a single number.
 */
function metric_rows(PDO $conn, string $sql, string $name = 'metric', array $fallback = [])
{
    try {
        return $conn->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("dashboard metric [$name] failed: " . $e->getMessage() . " | SQL: " . preg_replace('/\s+/', ' ', $sql));

        return $fallback;
    }
}

/**
 * Ensure the revenue-recognition columns exist on `sales`.
 *
 * Payment_Verified_At records the single moment an online order's payment was
 * confirmed. Revenue_Date is a VIRTUAL generated column
 * (COALESCE(Payment_Verified_At, Sale_Date)) so revenue is booked on the day
 * the payment was confirmed, not the day the order was placed.
 *
 * Idempotent and never throws — a schema hiccup must not break the page.
 * Portable across MySQL/MariaDB via information_schema (no ADD COLUMN IF NOT
 * EXISTS, which silently fails on MySQL < 8).
 */
function ensureRevenueDateColumns(PDO $conn): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        $hasColumn = static function (string $column) use ($conn): bool {
            $stmt = $conn->prepare(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME   = 'sales'
                   AND COLUMN_NAME  = ?"
            );
            $stmt->execute([$column]);
            return ((int) $stmt->fetchColumn()) > 0;
        };

        if (!$hasColumn('Payment_Verified_At')) {
            $conn->exec("ALTER TABLE `sales` ADD COLUMN `Payment_Verified_At` TIMESTAMP NULL DEFAULT NULL");
        }

        if (!$hasColumn('Revenue_Date')) {
            $conn->exec(
                "ALTER TABLE `sales`
                 ADD COLUMN `Revenue_Date` TIMESTAMP
                 GENERATED ALWAYS AS (COALESCE(`Payment_Verified_At`, `Sale_Date`)) VIRTUAL"
            );
        }
    } catch (Exception $e) {
        // Silently fail — never break a page for a schema migration
    }
}

/**
 * Shared "counts as revenue" status predicate for the `sales` table.
 *
 * The Today's Sales Revenue metric and the Today's Completed Sales modal must
 * agree on exactly which rows belong to a day, otherwise the modal's total and
 * row list disagree with the metric it is opened from.
 *
 * Applies to online AND walk-in sales alike — nothing here looks at is_Online.
 * A sale's day comes from Revenue_Date: in-store sales land on Sale_Date, online
 * orders on Payment_Verified_At.
 *
 * Counted:   walk-in/in-store sales (COMPLETED, EXCHANGED, ...), plus online
 *            orders whose payment has been confirmed (Payment Verified,
 *            Preparing Order, Shipped, Completed, Delivered, ...) regardless of
 *            their later status transitions.
 * Excluded:  voided and cancelled sales, and orders still awaiting payment
 *            verification (their payment is not revenue yet).
 *
 * NULL-tolerant on purpose: `NULL NOT IN (...)` evaluates to NULL, not TRUE,
 * which would silently drop a real sale that simply has no status recorded.
 * Such rows are counted, not hidden.
 *
 * @param  string|null $alias Optional table alias to qualify the column.
 * @return string SQL fragment (without the AND keyword).
 */
function salesRevenueStatusFilter($alias = null): string
{
    $prefix = (is_string($alias) && $alias !== '') ? $alias . '.' : '';
    return "({$prefix}Status IS NULL OR {$prefix}Status NOT IN ('VOIDED', 'Cancelled', 'CANCELLED', 'Payment Verification', 'Re-upload Proof of Payment'))";
}

function getPublicFileUrl($storedPath, $scriptPath = null)
{
    $storedPath = trim((string) ($storedPath ?? ''));
    if ($storedPath === '') {
        return '';
    }

    if (preg_match('/^https?:\/\//i', $storedPath)) {
        return $storedPath;
    }

    $cleanPath = '/' . ltrim($storedPath, '/');
    $scriptPath = $scriptPath ?: ($_SERVER['SCRIPT_NAME'] ?? '/');

    $basePath = '/';
    if (!empty($scriptPath) && $scriptPath !== '/') {
        $basePath = dirname(dirname($scriptPath));
    }

    $basePath = rtrim((string) $basePath, '/');
    if ($basePath === '' || $basePath === '.') {
        $basePath = '';
    }

    return $basePath . $cleanPath;
}

function checkAccess($allowedRoles, $redirectUrl = 'dashboard.php')
{
    // Ensure session is started
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    // 1. Check if user is logged in
    if (!isset($_SESSION['User_id']) || empty($_SESSION['Role'])) {
        header("Location: login.php");
        exit;
    }

    $db = new Database();
    $conn = $db->getConnection();
    if ($conn instanceof PDO) {
        validateActiveSession($conn);
    }

    // 2. Normalize allowed roles to array
    if (is_string($allowedRoles)) {
        $allowedRoles = [$allowedRoles];
    }

    // 3. Check if user's role is in the allowed list
    // We treat 'CASHIER' and 'INVENTORY_STAFF' as 'STAFF' for broader checks if needed,
    // or strictly check the exact role name from DB.
    // For this system, we will check exact matches.

    if (!in_array($_SESSION['Role'], $allowedRoles)) {
        // Unauthorized - redirect
        // Prevent infinite redirect loop if dashboard is also restricted (though it shouldn't be for logged-in users)
        if (basename($_SERVER['PHP_SELF']) !== $redirectUrl) {
            header("Location: $redirectUrl");
        } else {
            // If already at dashboard and still restricted, show error or login
            echo "Access Denied. You do not have permission to view this page.";
            exit;
        }
        exit;
    }
}

/**
 * Send JSON cache-busting headers (no-store) for sensitive responses.
 */
function no_cache_json_headers(): void
{
    if (!headers_sent()) {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: 0');
    }
}

/**
 * JSON access control for staff/admin AJAX endpoints.
 * Responds 401/403 as JSON and stops execution when the caller is not allowed.
 *
 * @param array $allowedRoles Exact role names allowed (e.g. ['ADMIN', 'CASHIER']).
 * @return PDO Active database connection for the authenticated staff member.
 */
function require_json_auth(array $allowedRoles): PDO
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    $deny = function ($code, $message) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code($code);
        no_cache_json_headers();
        echo json_encode(['success' => false, 'error' => $message]);
        exit;
    };

    if (empty($_SESSION['User_id']) || empty($_SESSION['Role']) || !in_array($_SESSION['Role'], $allowedRoles, true)) {
        $deny(403, 'Access denied.');
    }

    $db = new Database();
    $conn = $db->getConnection();
    if ($conn instanceof PDO) {
        validateActiveSession($conn);
    }

    return $conn;
}

/**
 * Return the current session CSRF token, generating one on first use.
 */
function csrf_token(): string
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Hidden input field carrying the CSRF token for classic HTML form POSTs.
 */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

/**
 * Verify a submitted CSRF token (hidden field or X-CSRF-Token header)
 * against the session token using a constant-time comparison.
 */
function verify_csrf(): bool
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $sessionToken = $_SESSION['csrf_token'] ?? '';
    if (!is_string($sessionToken) || $sessionToken === '') {
        return false;
    }
    $sent = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    return is_string($sent) && hash_equals($sessionToken, $sent);
}

/**
 * Check if the Start of Day (SOD) has been completed and approved for today.
 * 
 * @param PDO $conn Database connection
 * @return bool True if SOD is finalized, false otherwise.
 */
function isSODCompleted($conn)
{
    try {
        $today = date('Y-m-d');
        $stmt = $conn->prepare("SELECT Status
            FROM daily_audits
            WHERE DATE(Audit_Date) = ? AND Audit_Type = 'SOD'
            ORDER BY Audit_ID DESC
            LIMIT 1");
        $stmt->execute([$today]);
        $status = $stmt->fetchColumn();

        return $status === 'APPROVED';
    } catch (PDOException $e) {
        return false;
    }
}

function log_cart_action($conn, $user_id, $action_type, $item_details)
{
    try {
        if (empty($user_id) || (empty($action_type) && empty($item_details))) {
            return false;
        }

        $stmt = $conn->prepare("INSERT INTO cart_action_logs (user_id, action_type, item_details) VALUES (?, ?, ?)");
        return $stmt->execute([$user_id, $action_type, $item_details]);
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * Generate the next sequential Activity_Number in mmddyy-#### format.
 * The sequence is GLOBAL across all Activity_Types (continuous lifetime counter).
 *
 * @param  PDO    $conn  Active database connection
 * @return string        e.g. "071626-0094"
 */
function generateActivityNumber(PDO $conn): string
{
    $stmt = $conn->prepare("
        SELECT MAX(CAST(SUBSTRING_INDEX(Activity_Number, '-', -1) AS UNSIGNED))
        FROM activity
        WHERE Activity_Number REGEXP '^[0-9]{6}-[0-9]{4}$'
    ");
    $stmt->execute();
    $lastSeq = (int) $stmt->fetchColumn();
    $nextSeq = $lastSeq + 1;
    $mmddyy = date('mdy'); // e.g. 071626
    return $mmddyy . '-' . str_pad($nextSeq, 4, '0', STR_PAD_LEFT);
}

/**
 * Applies promotional prices for a PROMOTIONAL_PRICE promo when it becomes active.
 * Records Original_Price in promotion_products if not already set, and sets Selling_Price in products.
 */
function applyPromoPrices(PDO $conn, int $promoId): void
{
    try {
        $promoStmt = $conn->prepare("SELECT Discount_Type, Discount_Value, Is_Active FROM promotions WHERE Promo_ID = ?");
        $promoStmt->execute([$promoId]);
        $promo = $promoStmt->fetch(PDO::FETCH_ASSOC);

        if (!$promo || strtoupper($promo['Discount_Type']) !== 'PROMOTIONAL_PRICE' || (int) $promo['Is_Active'] !== 1) {
            return;
        }

        $value = (float) $promo['Discount_Value'];
        if ($value <= 0)
            return;

        $prodsStmt = $conn->prepare("SELECT Variant_ID, Original_Price FROM promotion_products WHERE Promo_ID = ?");
        $prodsStmt->execute([$promoId]);
        $items = $prodsStmt->fetchAll(PDO::FETCH_ASSOC);

        $getCurrPrice = $conn->prepare("SELECT p.Selling_Price FROM products p JOIN product_variants pv ON p.Product_ID = pv.Product_ID WHERE pv.Variant_ID = ?");
        $setOrigPrice = $conn->prepare("UPDATE promotion_products SET Original_Price = ? WHERE Promo_ID = ? AND Variant_ID = ?");
        $setSellPrice = $conn->prepare("UPDATE products p JOIN product_variants pv ON p.Product_ID = pv.Product_ID SET p.Selling_Price = ? WHERE pv.Variant_ID = ?");

        foreach ($items as $item) {
            $vid = (int) $item['Variant_ID'];
            $origPrice = $item['Original_Price'];

            if ($origPrice === null || $origPrice === '') {
                $getCurrPrice->execute([$vid]);
                $currPrice = $getCurrPrice->fetchColumn();
                if ($currPrice !== false && (float) $currPrice != $value) {
                    $origPrice = $currPrice;
                    $setOrigPrice->execute([$origPrice, $promoId, $vid]);
                }
            }

            $setSellPrice->execute([$value, $vid]);
        }
    } catch (Exception $e) {
        // Silently handle
    }
}

/**
 * Reverts promotional prices for a PROMOTIONAL_PRICE promo when deactivated or deleted.
 */
function revertPromoPrices(PDO $conn, int $promoId): void
{
    try {
        $prodsStmt = $conn->prepare("
            SELECT Variant_ID, Original_Price
            FROM promotion_products
            WHERE Promo_ID = ?
        ");
        $prodsStmt->execute([$promoId]);
        $items = $prodsStmt->fetchAll(PDO::FETCH_ASSOC);

        $revertPrice = $conn->prepare("UPDATE products p JOIN product_variants pv ON p.Product_ID = pv.Product_ID SET p.Selling_Price = ? WHERE pv.Variant_ID = ?");
        $clearOrig = $conn->prepare("UPDATE promotion_products SET Original_Price = NULL WHERE Promo_ID = ? AND Variant_ID = ?");

        foreach ($items as $item) {
            $vid = (int) $item['Variant_ID'];
            $orig = $item['Original_Price'];

            if ($orig !== null && $orig !== '') {
                $revertPrice->execute([$orig, $vid]);
                $clearOrig->execute([$promoId, $vid]);
            }
        }
    } catch (Exception $e) {
        // Silently handle
    }
}

/**
 * Promotional Price Maintenance — runs on every page load.
 *
 * 1. Cleans orphan promotion_products rows and reverts prices if orphaned.
 * 2. Auto-deactivates any promo type whose End_DateTime has passed.
 * 3. Auto-deactivates any PROMOTIONAL_PRICE promo that hit its Qty_Limit.
 * 4. Reverts product prices for any inactive PROMOTIONAL_PRICE promos.
 *
 * @param PDO $conn Active database connection
 */
function runPromoMaintenance(PDO $conn): void
{
    try {
        // ── 0. Cleanup orphan promotion_products & revert if orphaned ─────────
        $orphansStmt = $conn->query("
            SELECT pp.Promo_ID, pp.Variant_ID, pp.Original_Price
            FROM promotion_products pp
            LEFT JOIN promotions pr ON pp.Promo_ID = pr.Promo_ID
            WHERE pr.Promo_ID IS NULL AND pp.Original_Price IS NOT NULL
        ");
        $orphanRows = $orphansStmt->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($orphanRows)) {
            $revertStmt = $conn->prepare("UPDATE products p JOIN product_variants pv ON p.Product_ID = pv.Product_ID SET p.Selling_Price = ? WHERE pv.Variant_ID = ?");
            foreach ($orphanRows as $row) {
                $revertStmt->execute([$row['Original_Price'], $row['Variant_ID']]);
            }
        }
        $conn->exec("DELETE FROM promotion_products WHERE Promo_ID NOT IN (SELECT Promo_ID FROM promotions)");

        // ── 1. Auto-deactivate ANY promo type whose End_DateTime has passed ──────
        $conn->exec("
            UPDATE promotions
            SET Is_Active = 0
            WHERE Is_Active = 1
              AND (
                    (End_DateTime IS NOT NULL AND End_DateTime < NOW())
                 OR (End_DateTime IS NULL      AND End_Date    < CURDATE())
              )
        ");

        // ── 2. Auto-deactivate a promo only when EVERY limited variant is exhausted ──
        $conn->exec("
            UPDATE promotions pr
            JOIN (
                SELECT Promo_ID
                FROM promotion_products
                WHERE Qty_Limit IS NOT NULL
                GROUP BY Promo_ID
                HAVING COUNT(*) = SUM(CASE WHEN Qty_Used >= Qty_Limit THEN 1 ELSE 0 END)
            ) exhausted ON pr.Promo_ID = exhausted.Promo_ID
            SET pr.Is_Active = 0
            WHERE pr.Is_Active = 1
        ");

        // ── 3. Revert PROMOTIONAL_PRICE products for all inactive promos ────────
        $inactivePromos = $conn->query("
            SELECT DISTINCT pp.Promo_ID
            FROM promotion_products pp
            JOIN promotions pr ON pp.Promo_ID = pr.Promo_ID
            WHERE UPPER(pr.Discount_Type) = 'PROMOTIONAL_PRICE'
              AND pp.Original_Price IS NOT NULL
              AND pr.Is_Active = 0
        ")->fetchAll(PDO::FETCH_COLUMN);

        foreach ($inactivePromos as $pId) {
            revertPromoPrices($conn, (int) $pId);
        }

    } catch (Exception $e) {
        // Silently fail — maintenance should never break the page
    }
}

/**
 * Ensure supplier_inventory table exists and is bootstrapped from activity history.
 * This is a safe, idempotent migration — runs on every page load but only does work once.
 * POS / sales deductions are NOT affected; they still use the inventory table as before.
 * supplier_inventory is an additional ledger that tracks stock received per supplier.
 *
 * @param PDO $conn Active database connection
 */
function ensureSupplierInventoryTable(PDO $conn): void
{
    try {
        // 1. Create table if not exists
        $conn->exec("
            CREATE TABLE IF NOT EXISTS `supplier_inventory` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `Variant_ID` INT NOT NULL,
                `Supplier_ID` INT NOT NULL,
                `Quantity` INT NOT NULL DEFAULT 0,
                `Last_Updated` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY `uq_var_sup` (`Variant_ID`, `Supplier_ID`),
                INDEX `idx_variant` (`Variant_ID`),
                INDEX `idx_supplier` (`Supplier_ID`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        // 2. Bootstrap: if table is empty, populate from existing activity history
        $count = (int) $conn->query("SELECT COUNT(*) FROM supplier_inventory")->fetchColumn();
        if ($count === 0) {
            // Aggregate all stock received per variant per supplier from activity (ADD PRODUCT / Stock Addition)
            $conn->exec("
                INSERT INTO supplier_inventory (Variant_ID, Supplier_ID, Quantity)
                SELECT
                    ad.Variant_ID,
                    act.Supplier_ID,
                    GREATEST(0, COALESCE(SUM(ad.Quantity), 0))
                FROM activity_details ad
                JOIN activity act ON ad.Activity_ID = act.Activity_ID
                WHERE act.Supplier_ID IS NOT NULL
                  AND act.Supplier_ID > 0
                  AND act.Activity_Type IN ('PURCHASE', 'ADD PRODUCT', 'Stock Addition', 'STOCK_IN')
                GROUP BY ad.Variant_ID, act.Supplier_ID
                HAVING SUM(ad.Quantity) > 0
                ON DUPLICATE KEY UPDATE
                    Quantity = VALUES(Quantity),
                    Last_Updated = CURRENT_TIMESTAMP
            ");

            // Also subtract quantities already returned via approved/completed RTVs
            $conn->exec("
                UPDATE supplier_inventory si
                JOIN (
                    SELECT r.Variant_ID, r.Supplier_ID, SUM(r.Quantity) AS returned_qty
                    FROM rtv_records r
                    WHERE r.Status IN ('APPROVED', 'RETURNED', 'COMPLETED')
                      AND r.Supplier_ID IS NOT NULL AND r.Supplier_ID > 0
                    GROUP BY r.Variant_ID, r.Supplier_ID
                ) rtv ON si.Variant_ID = rtv.Variant_ID AND si.Supplier_ID = rtv.Supplier_ID
                SET si.Quantity = GREATEST(0, si.Quantity - rtv.returned_qty)
            ");
        }

        // 3. Backfill any received purchase orders not yet recorded in supplier_inventory
        $conn->exec("
            INSERT INTO supplier_inventory (Variant_ID, Supplier_ID, Quantity)
            SELECT
                po.Variant_ID,
                po.Supplier_ID,
                GREATEST(0, COALESCE(SUM(po.Quantity_Received), 0))
            FROM purchase_orders po
            LEFT JOIN supplier_inventory si ON po.Variant_ID = si.Variant_ID AND po.Supplier_ID = si.Supplier_ID
            WHERE po.Supplier_ID IS NOT NULL
              AND po.Supplier_ID > 0
              AND po.Variant_ID IS NOT NULL
              AND po.Variant_ID > 0
              AND po.Quantity_Received > 0
              AND si.id IS NULL
            GROUP BY po.Variant_ID, po.Supplier_ID
            ON DUPLICATE KEY UPDATE
                Quantity = VALUES(Quantity),
                Last_Updated = CURRENT_TIMESTAMP
        ");

        // 4. Reconcile legacy data: inventory should reflect the true stock on hand.
        // If the supplier ledger exceeds inventory, the inventory total is stale and should be
        // corrected upward to match the actual received quantity ledger, not the other way around.
        $variantList = $conn->query("SELECT Variant_ID, SUM(Quantity) AS ledger_total FROM supplier_inventory GROUP BY Variant_ID")->fetchAll(PDO::FETCH_ASSOC);
        $getInventoryTotal = $conn->prepare("SELECT Quantity_In_Stock FROM inventory WHERE Variant_ID = ? LIMIT 1");
        $updateInventoryTotal = $conn->prepare("UPDATE inventory SET Quantity_In_Stock = ?, Last_Updated = CURRENT_TIMESTAMP WHERE Variant_ID = ?");
        $insertInventoryTotal = $conn->prepare("INSERT INTO inventory (Variant_ID, Quantity_In_Stock, Last_Updated) VALUES (?, ?, CURRENT_TIMESTAMP) ON DUPLICATE KEY UPDATE Quantity_In_Stock = VALUES(Quantity_In_Stock), Last_Updated = CURRENT_TIMESTAMP");

        foreach ($variantList as $variantRow) {
            $variantId = (int) ($variantRow['Variant_ID'] ?? 0);
            if ($variantId <= 0) {
                continue;
            }

            $getInventoryTotal->execute([$variantId]);
            $actualTotal = (int) $getInventoryTotal->fetchColumn();
            $ledgerTotal = (int) ($variantRow['ledger_total'] ?? 0);

            if ($ledgerTotal <= $actualTotal) {
                continue;
            }

            if ($actualTotal === 0) {
                $insertInventoryTotal->execute([$variantId, $ledgerTotal]);
                continue;
            }

            $updateInventoryTotal->execute([$ledgerTotal, $variantId]);
        }
    } catch (Exception $e) {
        // Silently fail — never break the page for a schema migration
    }
}

/**
 * Portable helper: ensure sales_item has a Supplier_ID column.
 * Works on both MySQL and MariaDB (avoids ADD COLUMN IF NOT EXISTS which
 * silently fails on MySQL < 8).
 */
function ensureSalesItemSupplierIdColumn(PDO $conn): void
{
    try {
        $exists = (int) $conn->query(
            "SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME   = 'sales_item'
               AND COLUMN_NAME  = 'Supplier_ID'"
        )->fetchColumn();
        if ($exists === 0) {
            $conn->exec("ALTER TABLE `sales_item` ADD COLUMN `Supplier_ID` INT NULL DEFAULT NULL");
        }
    } catch (Exception $e) {
        // Table may not exist yet on fresh install; silently ignore
    }
}

/**
 * Resolve the most likely supplier for a given variant.
 * Uses a FIFO strategy: supplier with remaining unsold stock → most recent
 * supplier activity → most recent purchase order → supplier_inventory row.
 *
 * @return int|null Supplier_ID, or null when unknown
 */
function resolve_variant_supplier(PDO $conn, int $variantId): ?int
{
    $queries = [
        // FIFO: supplier with available stock (received minus sold/completed)
        "
            SELECT act.Supplier_ID
            FROM activity_details ad
            JOIN activity act ON ad.Activity_ID = act.Activity_ID
            WHERE ad.Variant_ID = :variant_id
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
        ",
        // Most recent supplier activity
        "
            SELECT act.Supplier_ID
            FROM activity_details ad
            JOIN activity act ON ad.Activity_ID = act.Activity_ID
            WHERE ad.Variant_ID = :variant_id
              AND act.Supplier_ID IS NOT NULL
              AND act.Supplier_ID > 0
            ORDER BY act.Activity_ID DESC
            LIMIT 1
        ",
        // Most recent purchase order
        "
            SELECT po.Supplier_ID
            FROM purchase_orders po
            WHERE po.Variant_ID = :variant_id
            ORDER BY po.Purchase_Order_ID DESC
            LIMIT 1
        ",
        // supplier_inventory with remaining stock
        "
            SELECT Supplier_ID
            FROM supplier_inventory
            WHERE Variant_ID = :variant_id
              AND Quantity > 0
            ORDER BY Quantity DESC
            LIMIT 1
        "
    ];

    foreach ($queries as $sql) {
        $stmt = $conn->prepare($sql);
        $stmt->execute([':variant_id' => $variantId]);
        $supplierId = (int) $stmt->fetchColumn();
        if ($supplierId > 0) {
            return $supplierId;
        }
    }

    return null;
}
?>