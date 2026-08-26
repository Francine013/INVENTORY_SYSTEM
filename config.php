<?php
date_default_timezone_set('Asia/Manila');
class Database
{
    private $host = "localhost";
    private $db = "inventory_db";
    private $user = "root";
    private $pass = "";
    public $conn;

    public function getConnection()
    {
        try {
            $this->conn = new PDO("mysql:host=$this->host;dbname=$this->db", $this->user, $this->pass);
            $this->conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->conn->exec("SET NAMES utf8");
            $this->conn->exec("SET time_zone = '+08:00'"); // Philippine Time
        } catch (PDOException $e) {
            die("<div style='font-family:sans-serif;padding:20px;background:#fee2e2;color:#6d1b1b;border-left:4px solid #e74c3c;border-radius:6px;margin:20px;'>"
                . "<strong>Database Connection Error:</strong> " . htmlspecialchars($e->getMessage())
                . "<br><small>Please make sure MySQL is running in XAMPP.</small></div>");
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

        $prodsStmt = $conn->prepare("SELECT Product_ID, Original_Price FROM promotion_products WHERE Promo_ID = ?");
        $prodsStmt->execute([$promoId]);
        $items = $prodsStmt->fetchAll(PDO::FETCH_ASSOC);

        $getCurrPrice = $conn->prepare("SELECT Selling_Price FROM products WHERE Product_ID = ?");
        $setOrigPrice = $conn->prepare("UPDATE promotion_products SET Original_Price = ? WHERE Promo_ID = ? AND Product_ID = ?");
        $setSellPrice = $conn->prepare("UPDATE products SET Selling_Price = ? WHERE Product_ID = ?");

        foreach ($items as $item) {
            $pid = (int) $item['Product_ID'];
            $origPrice = $item['Original_Price'];

            if ($origPrice === null || $origPrice === '') {
                $getCurrPrice->execute([$pid]);
                $currPrice = $getCurrPrice->fetchColumn();
                if ($currPrice !== false && (float) $currPrice != $value) {
                    $origPrice = $currPrice;
                    $setOrigPrice->execute([$origPrice, $promoId, $pid]);
                }
            }

            $setSellPrice->execute([$value, $pid]);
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
            SELECT Product_ID, Original_Price
            FROM promotion_products
            WHERE Promo_ID = ?
        ");
        $prodsStmt->execute([$promoId]);
        $items = $prodsStmt->fetchAll(PDO::FETCH_ASSOC);

        $revertPrice = $conn->prepare("UPDATE products SET Selling_Price = ? WHERE Product_ID = ?");
        $clearOrig = $conn->prepare("UPDATE promotion_products SET Original_Price = NULL WHERE Promo_ID = ? AND Product_ID = ?");

        foreach ($items as $item) {
            $pid = (int) $item['Product_ID'];
            $orig = $item['Original_Price'];

            if ($orig !== null && $orig !== '') {
                $revertPrice->execute([$orig, $pid]);
                $clearOrig->execute([$promoId, $pid]);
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
            SELECT pp.Promo_ID, pp.Product_ID, pp.Original_Price
            FROM promotion_products pp
            LEFT JOIN promotions pr ON pp.Promo_ID = pr.Promo_ID
            WHERE pr.Promo_ID IS NULL AND pp.Original_Price IS NOT NULL
        ");
        $orphanRows = $orphansStmt->fetchAll(PDO::FETCH_ASSOC);
        if (!empty($orphanRows)) {
            $revertStmt = $conn->prepare("UPDATE products SET Selling_Price = ? WHERE Product_ID = ?");
            foreach ($orphanRows as $row) {
                $revertStmt->execute([$row['Original_Price'], $row['Product_ID']]);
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

        // ── 2. Auto-deactivate PROMOTIONAL_PRICE promos that hit Qty_Limit ──────
        $conn->exec("
            UPDATE promotions pr
            JOIN (
                SELECT Promo_ID
                FROM promotion_products
                WHERE Qty_Limit IS NOT NULL AND Qty_Used >= Qty_Limit
            ) limited ON pr.Promo_ID = limited.Promo_ID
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
?>