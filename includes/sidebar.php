<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}


if (!isset($_SESSION['User_id'])) {
    header("Location: login.php");
    exit;
}

$User_id = $_SESSION['User_id'];


require_once __DIR__ . "/../config.php";
$db = new Database();
$conn = $db->getConnection();

$stmt = $conn->prepare("SELECT First_Name, Last_Name, Role FROM users WHERE User_id = ?");
$stmt->execute([$User_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);

$First_Name = $user['First_Name'] ?? '';
$Last_Name  = $user['Last_Name'] ?? '';
$Role       = $user['Role'] ?? 'ADMIN';


require_once __DIR__ . "/../config.php";
$db = new Database();
$conn = $db->getConnection();


$pendingPO = 0;
if($Role == 'OWNER' || $Role == 'ADMIN') {
    try {
        $pendingPO = $conn->query("SELECT COUNT(*) FROM purchase_orders WHERE Status = 'PENDING'")->fetchColumn() ?? 0;
    } catch(PDOException $e) {
        $pendingPO = 0;
    }
}


$current_page = basename($_SERVER['PHP_SELF']);
?>

<style>
body {
    font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; 
    margin: 0 !important;
    padding: 0 !important;
    background: #f5f5f5;
}

.sidebar {
    width: 240px;
    min-width: 240px;
    max-width: 240px;
    background: #2c3e50; 
    color: #ecf0f1; 
    height: 100vh; 
    position: fixed; 
    top: 0;
    left: 0;
    padding: 0; 
    overflow-y: auto;
    box-shadow: 2px 0 5px rgba(0,0,0,0.1);
    z-index: 1000;
    display: flex;
    flex-direction: column;
}

.sidebar-header {
    padding: 20px; 
    background: #34495e; 
    border-bottom: 2px solid #1abc9c;
    flex-shrink: 0; /* Prevent header from shrinking */
}

.sidebar-header h3 {
    margin: 0 0 5px 0; 
    font-size: 1.2em;
    color: #1abc9c;
    white-space: nowrap; /* Prevent text wrapping */
}

.sidebar-header p {
    margin: 0; 
    font-size: 0.85em; 
    opacity: 0.8;
}

.sidebar-nav {
    padding: 10px 0;
    flex: 1; /* Take up remaining space */
    overflow-y: auto;
}

.sidebar a {
    display: flex;
    align-items: center;
    color: #ecf0f1; 
    padding: 12px 20px;
    text-decoration: none;
    transition: all 0.3s;
    position: relative;
    white-space: nowrap; /* Prevent text wrapping */
}

.sidebar a:hover {
    background: #34495e;
    padding-left: 25px;
}

.sidebar a.active {
    background: #1abc9c; 
    color: #fff; 
    font-weight: bold;
    border-left: 4px solid #16a085;
}

.sidebar a.active::before {
    content: '';
    position: absolute;
    right: 0;
    top: 0;
    bottom: 0;
    width: 3px;
    background: #16a085;
}

.sidebar a i {
    width: 20px;
    margin-right: 10px;
    text-align: center;
    font-size: 1em;
}

.role-badge {
    display: inline-block;
    font-size: 0.75em; 
    padding: 3px 8px; 
    background: #16a085; 
    border-radius: 12px;
    font-weight: bold;
    margin-top: 5px;
}

.badge-notification {
    background: #e74c3c; 
    padding: 2px 8px; 
    border-radius: 10px; 
    font-size: 0.75em; 
    margin-left: auto;
    font-weight: bold;
}

/* FIXED: Main content area */
.main-content {
    margin-left: 240px !important;
    padding: 20px;
    min-height: 100vh;
    width: calc(100% - 240px);
    box-sizing: border-box;
}

/* FIXED: Footer at bottom */
.sidebar-footer {
    padding: 15px 20px;
    background: #34495e;
    border-top: 2px solid #2c3e50;
    font-size: 0.85em;
    flex-shrink: 0; /* Prevent footer from shrinking */
}

.sidebar-footer p {
    margin: 0;
    color: #ecf0f1;
    line-height: 1.5;
}

.user-name {
    font-weight: 600;
    color: #1abc9c;
    display: block;
    margin-bottom: 5px;
}
</style>

<div class="sidebar">
    <div class="sidebar-header">
        <h3>👟 Kicks on the South</h3>
    </div>
    
    <nav class="sidebar-nav">
        <a href="dashboard.php" class="<?php echo ($current_page == 'dashboard.php') ? 'active' : ''; ?>">
            <i class="fas fa-home"></i> Dashboard
        </a>
        
        <?php if($Role == 'CASHIER' || $Role == 'ADMIN' || $Role == 'OWNER'): ?>
        <a href="pos.php" class="<?php echo ($current_page == 'pos.php') ? 'active' : ''; ?>">
            <i class="fas fa-cash-register"></i> Point of Sale
        </a>
        
        <a href="sales.php" class="<?php echo ($current_page == 'sales.php') ? 'active' : ''; ?>">
            <i class="fas fa-receipt"></i> Sales
        </a>
        
        <a href="customers.php" class="<?php echo ($current_page == 'customers.php') ? 'active' : ''; ?>">
            <i class="fas fa-users"></i> Customers
        </a>
        <?php endif; ?>
        
        <?php if($Role == 'INVENTORY_STAFF' || $Role == 'ADMIN' || $Role == 'OWNER'): ?>
        <a href="inventory.php" class="<?php echo ($current_page == 'inventory.php') ? 'active' : ''; ?>">
            <i class="fas fa-boxes"></i> Inventory
        </a>
        
        <a href="products.php" class="<?php echo ($current_page == 'products.php') ? 'active' : ''; ?>">
            <i class="fas fa-box"></i> Products
        </a>
        

        <a href="purchase-orders.php" class="<?php echo ($current_page == 'purchase-orders.php') ? 'active' : ''; ?>">
            <i class="fas fa-file-invoice"></i> Purchase Orders
            <?php if($pendingPO > 0 && ($Role == 'OWNER' || $Role == 'ADMIN')): ?>
            <span class="badge-notification"><?php echo $pendingPO; ?></span>
            <?php endif; ?>
        </a>
        

        <a href="suppliers.php" class="<?php echo ($current_page == 'suppliers.php') ? 'active' : ''; ?>">
            <i class="fas fa-truck"></i> Suppliers
        </a>
        <?php endif; ?>
        
        <?php if($Role == 'ADMIN' || $Role == 'OWNER'): ?>

        <a href="reports.php" class="<?php echo ($current_page == 'reports.php') ? 'active' : ''; ?>">
            <i class="fas fa-chart-line"></i> Reports
        </a>
        <?php endif; ?>
        
        <?php if($Role == 'OWNER'): ?>

        <a href="users.php" class="<?php echo ($current_page == 'users.php') ? 'active' : ''; ?>">
            <i class="fas fa-user-shield"></i> User Management
        </a>
        <?php endif; ?>
        

        <a href="logout.php" onclick="return confirm('Are you sure you want to logout?');">
    <i class="fas fa-sign-out-alt"></i> Logout
</a>

    </nav>
    

    <div class="sidebar-footer">
        <p>
            <?php echo htmlspecialchars("User: ".$First_Name . ' ' . $Last_Name); ?></span>
            <span class="role-badge"><?php echo $Role; ?></span>
        </p>
    </div>
</div>