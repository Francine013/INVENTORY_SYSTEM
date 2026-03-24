<?php
date_default_timezone_set('Asia/Manila');
class Database {
    private $host = "localhost";
    private $db = "inventory_db";
    private $user = "root";
    private $pass = "";
    public $conn;

   public function getConnection() {
    try {
        $this->conn = new PDO("mysql:host=$this->host;dbname=$this->db", $this->user, $this->pass);
        $this->conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->conn->exec("SET NAMES utf8");
        $this->conn->exec("SET time_zone = '+08:00'"); // ← dagdag ito (Philippine Time)
    } catch (PDOException $e) {
        echo "DB Error: " . $e->getMessage();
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
function checkAccess($allowedRoles, $redirectUrl = 'dashboard.php') {
    // Ensure session is started
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }

    // 1. Check if user is logged in
    if (!isset($_SESSION['User_id']) || empty($_SESSION['Role'])) {
        header("Location: login.php");
        exit;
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
?>
