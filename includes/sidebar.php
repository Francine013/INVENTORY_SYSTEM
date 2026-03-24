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
$Last_Name = $user['Last_Name'] ?? '';
$Role = $user['Role'] ?? 'CASHIER'; // Default to lowest role if unsure


require_once __DIR__ . "/../config.php";
$db = new Database();
$conn = $db->getConnection();


$pendingPO = 0;
if ($Role == 'ADMIN') {
    try {
        $pendingPO = $conn->query("SELECT COUNT(*) FROM purchase_orders WHERE Status = 'PENDING'")->fetchColumn() ?? 0;
    }
    catch (PDOException $e) {
        $pendingPO = 0;
    }
}


$current_page = basename($_SERVER['PHP_SELF']);

// Fetch active theme
$theme_stmt = $conn->query("SELECT theme FROM settings WHERE id = 1");
$active_theme = $theme_stmt->fetchColumn() ?: 'light';
?>

<!-- Immediate Theme Application Script -->
<script>
(function() {
    const theme = <?php echo json_encode($active_theme); ?>;
    const applyTheme = (t) => {
        if (t === 'system') {
            document.documentElement.classList.add('theme-system');
            const isDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
            document.documentElement.setAttribute('data-theme', isDark ? 'dark' : 'light');
        } else {
            document.documentElement.classList.remove('theme-system');
            document.documentElement.setAttribute('data-theme', t || 'light');
        }
    };

    applyTheme(theme);

    // Listen for system changes if in system mode
    window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', e => {
        if (document.documentElement.classList.contains('theme-system')) {
            document.documentElement.setAttribute('data-theme', e.matches ? 'dark' : 'light');
        }
    });
})();
</script>


<div class="sidebar">
    <div class="sidebar-header">
        <img src="images/koslogo.png" alt="Kicks on the South Logo" class="sidebar-logo">
    </div>
    
    <nav class="sidebar-nav">
        <a href="dashboard.php" class="<?php echo($current_page == 'dashboard.php') ? 'active' : ''; ?>">
            <i class="fas fa-home"></i> Dashboard
        </a>
        
        <?php if ($Role == 'CASHIER' || $Role == 'ADMIN'): ?>
        <a href="pos.php" class="<?php echo($current_page == 'pos.php') ? 'active' : ''; ?>">
            <i class="fas fa-cash-register"></i> Point of Sale
        </a>
        
        <a href="sales.php" class="<?php echo($current_page == 'sales.php') ? 'active' : ''; ?>">
            <i class="fas fa-receipt"></i> Sales
        </a>

        <?php if ($Role == 'CASHIER'): ?>
        <a href="inventory.php" class="<?php echo($current_page == 'inventory.php') ? 'active' : ''; ?>">
            <i class="fas fa-boxes"></i> Inventory
        </a>
        <a href="products.php" class="<?php echo($current_page == 'products.php') ? 'active' : ''; ?>">
            <i class="fas fa-box"></i> Products
        </a>
        <a href="reports.php?report_type=x_read" class="<?php echo($_GET['report_type'] ?? '') == 'x_read' ? 'active' : ''; ?>">
            <i class="fas fa-clock"></i> Shift (X-Read)
        </a>
        <?php
    endif; ?>
        <?php
endif; ?>
        
        <?php if ($Role == 'INVENTORY_STAFF' || $Role == 'ADMIN'): ?>
        <a href="inventory.php" class="<?php echo($current_page == 'inventory.php') ? 'active' : ''; ?>">
            <i class="fas fa-boxes"></i> Inventory
        </a>
        
        <a href="products.php" class="<?php echo($current_page == 'products.php') ? 'active' : ''; ?>">
            <i class="fas fa-box"></i> Products
        </a>
        

        <a href="purchase_orders.php" class="<?php echo($current_page == 'purchase_orders.php') ? 'active' : ''; ?>">
            <i class="fas fa-file-invoice"></i> Purchase Orders
            <?php if ($pendingPO > 0 && ($Role == 'ADMIN')): ?>
            <span class="badge-notification"><?php echo $pendingPO; ?></span>
            <?php
    endif; ?>
        </a>
        

        <a href="suppliers.php" class="<?php echo($current_page == 'suppliers.php') ? 'active' : ''; ?>">
            <i class="fas fa-truck"></i> Suppliers
        </a>

        <a href="rtv.php" class="<?php echo($current_page == 'rtv.php') ? 'active' : ''; ?>">
            <i class="fas fa-undo-alt"></i> RTV (Returns)
        </a>
        <?php
endif; ?>
        
        <?php if ($Role == 'ADMIN' || $Role == 'INVENTORY_STAFF'): ?>
        <a href="reports.php" class="<?php echo($current_page == 'reports.php') ? 'active' : ''; ?>">
            <i class="fas fa-chart-line"></i> Reports
        </a>
        <?php
endif; ?>

       
        
        <?php if ($Role == 'ADMIN'): ?>

        <a href="users.php" class="<?php echo($current_page == 'users.php') ? 'active' : ''; ?>">
            <i class="fas fa-user-shield"></i> User Management
        </a>
        <?php
endif; ?>
         <?php if ($Role == 'ADMIN'): ?>
        <a href="settings.php" class="<?php echo($current_page == 'settings.php') ? 'active' : ''; ?>">
            <i class="fas fa-cog"></i> Settings
        </a>
        <?php
endif; ?>

        <a href="logout.php" onclick="return confirm('Are you sure you want to logout?');">
    <i class="fas fa-sign-out-alt"></i> Logout
</a>

    </nav>
    

    <div class="sidebar-footer">
        <p style="text-align: center; color: #a2a3b7; font-size: 11px;">
            &copy; <?php echo date('Y'); ?> Kicks on the South
        </p>
    </div>
</div>