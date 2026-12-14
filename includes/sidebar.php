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

$First_Name = '';
$Last_Name = '';
$Role = $_SESSION['Role'] ?? 'CASHIER';
// Sidebar-scoped counters. These are deliberately NOT named $pendingPO: this
// file is included mid-page, and an include shares the including page's variable
// scope. Naming one of these $pendingPO reset dashboard.php's own metric to 0
// as a side effect of drawing the navigation, because it is recomputed here only
// for ADMIN while the Pending PO card belongs to Inventory Staff.
$sidebarPendingPO = 0;
$purchaseAlertCount = 0;
$pendingAudits = 0;
$active_theme = 'light';

if ($conn) {
    try {
        $stmt = $conn->prepare("SELECT First_Name, Last_Name, Role FROM users WHERE User_id = ?");
        $stmt->execute([$User_id]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($user) {
            $First_Name = $user['First_Name'];
            $Last_Name = $user['Last_Name'];
            $Role = $user['Role'];
        }

        if ($Role == 'ADMIN') {
            $sidebarPendingPO = metric_query($conn, "
                SELECT COUNT(*)
                FROM purchase_orders
                WHERE " . pendingPurchaseOrderLineWhere('') . "
            ", 'sidebarPendingPO');
            $pendingAudits = $conn->query("SELECT COUNT(*) FROM daily_audits WHERE Status = 'PENDING'")->fetchColumn() ?? 0;
        }

        if ($Role == 'ADMIN' || $Role == 'INVENTORY_STAFF') {
            $purchaseAlertCount = $conn->query("SELECT COUNT(*)
                FROM inventory i
                JOIN product_variants pv ON pv.Variant_ID = i.Variant_ID
                JOIN products p ON p.Product_ID = pv.Product_ID
                WHERE COALESCE(i.Quantity_In_Stock, 0) <= 2
                  AND p.Status = 'ACTIVE'")->fetchColumn() ?? 0;
        }

        // Fetch active theme
        $theme_stmt = $conn->query("SELECT theme FROM settings WHERE id = 1");
        $active_theme = $theme_stmt->fetchColumn() ?: 'light';
    } catch (PDOException $e) {
        // Silently fail or log, but don't crash the page
    }
} else {
    // Optional: show a warning banner that DB is down
    $db_down = true;
}

$sidebar_current_page = basename($_SERVER['PHP_SELF']);
?>

<!-- Immediate Theme Application Script -->
<script>
    (function () {
        const theme = <?php echo json_encode($active_theme); ?>;
        const applyTheme = (t) => {
            document.documentElement.classList.remove('theme-system');
            document.documentElement.setAttribute('data-theme', t === 'dark' ? 'dark' : 'light');
        };

        applyTheme(theme);
    })();
</script>


<div class="sidebar">
    <div class="sidebar-header">
        <img src="IMAGES/header-logo.png" alt="Kicks on the South Logo" class="sidebar-logo logo-light">
        <img src="IMAGES/loginlogo.png" alt="Kicks on the South Logo" class="sidebar-logo logo-dark">
    </div>

    <nav class="sidebar-nav">
         <a href="dashboard.php" class="<?php echo ($sidebar_current_page == 'dashboard.php') ? 'active' : ''; ?>">
            <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor">
                <path d="M240-200h120v-240h240v240h120v-360L480-740 240-560v360Zm-80 80v-480l320-240 320 240v480H520v-240h-80v240H160Zm320-350Z"/>
            </svg>
            <span>Dashboard</span>
        </a>

        <?php if ($Role == 'CASHIER'): ?>
            <a href="POS.php" class="<?php echo ($sidebar_current_page == 'POS.php') ? 'active' : ''; ?>">
                <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor">
                    <path d="M280-640q-33 0-56.5-23.5T200-720v-80q0-33 23.5-56.5T280-880h400q33 0 56.5 23.5T760-800v80q0 33-23.5 56.5T680-640H280Zm0-80h400v-80H280v80ZM160-80q-33 0-56.5-23.5T80-160v-40h800v40q0 33-23.5 56.5T800-80H160ZM80-240l139-313q10-22 30-34.5t43-12.5h376q23 0 43 12.5t30 34.5l139 313H80Zm260-80h40q8 0 14-6t6-14q0-8-6-14t-14-6h-40q-8 0-14 6t-6 14q0 8 6 14t14 6Zm0-80h40q8 0 14-6t6-14q0-8-6-14t-14-6h-40q-8 0-14 6t-6 14q0 8 6 14t14 6Zm0-80h40q8 0 14-6t6-14q0-8-6-14t-14-6h-40q-8 0-14 6t-6 14q0 8 6 14t14 6Zm120 160h40q8 0 14-6t6-14q0-8-6-14t-14-6h-40q-8 0-14 6t-6 14q0 8 6 14t14 6Zm0-80h40q8 0 14-6t6-14q0-8-6-14t-14-6h-40q-8 0-14 6t-6 14q0 8 6 14t14 6Zm0-80h40q8 0 14-6t6-14q0-8-6-14t-14-6h-40q-8 0-14 6t-6 14q0 8 6 14t14 6Zm120 160h40q8 0 14-6t6-14q0-8-6-14t-14-6h-40q-8 0-14 6t-6 14q0 8 6 14t14 6Zm0-80h40q8 0 14-6t6-14q0-8-6-14t-14-6h-40q-8 0-14 6t-6 14q0 8 6 14t14 6Zm0-80h40q8 0 14-6t6-14q0-8-6-14t-14-6h-40q-8 0-14 6t-6 14q0 8 6 14t14 6Z"/>
                </svg>
                <span>Point of Sale</span>
            </a>

            <a href="sales.php" class="<?php echo ($sidebar_current_page == 'sales.php') ? 'active' : ''; ?>">
                <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor">
                    <path d="M280-280h80v-200h-80v200Zm320 0h80v-400h-80v400Zm-160 0h80v-120h-80v120Zm0-200h80v-80h-80v80ZM200-120q-33 0-56.5-23.5T120-200v-560q0-33 23.5-56.5T200-840h560q33 0 56.5 23.5T840-760v560q0 33-23.5 56.5T760-120H200Zm0-80h560v-560H200v560Zm0-560v560-560Z"/>
                </svg>
                <span>Sales</span>
            </a>

            <a href="reports.php?report_type=activity_logs&activity_filter=all"
                class="<?php echo (($_GET['report_type'] ?? '') === 'activity_logs' && ($_GET['activity_filter'] ?? '') === 'all') ? 'active' : ''; ?>">
                <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor">
                    <path d="M200-120q-33 0-56.5-23.5T120-200v-560q0-33 23.5-56.5T200-840h560q33 0 56.5 23.5T840-760v560q0 33-23.5 56.5T760-120H200Zm0-80h560v-560H200v560Zm0-560v560-560Zm163 450 117-71 117 71-31-133 104-90-137-11-53-126-53 126-137 11 104 90-31 133Z"/>
                </svg>
                <span>Reports</span>
            </a>
        <?php endif; ?>

        <?php if ($Role == 'INVENTORY_STAFF'): ?>
            <a href="inventory.php" class="<?php echo ($sidebar_current_page == 'inventory.php') ? 'active' : ''; ?>">
                <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor">
                    <path d="M440-183v-274L200-596v274l240 139Zm80 0 240-139v-274L520-457v274Zm-80 92L160-252q-19-11-29.5-29T120-321v-318q0-22 10.5-40t29.5-29l280-161q19-11 40-11t40 11l280 161q19 11 29.5 29t10.5 40v318q0 22-10.5 40T800-252L520-91q-19 11-40 11t-40-11Zm200-528 77-44-237-137-78 45 238 136Zm-160 93 78-45-237-137-78 45 237 137Z"/>
                </svg>
                <span>Inventory</span>
            </a>
        <?php endif; ?>

        <?php if ($Role == 'ADMIN' || $Role == 'INVENTORY_STAFF'): ?>
            <a href="purchase_orders.php" class="<?php echo ($sidebar_current_page == 'purchase_orders.php') ? 'active' : ''; ?>">
                <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor">
                    <path d="M120-80v-800l60 60 60-60 60 60 60-60 60 60 60-60 60 60 60-60 60 60 60-60 60 60 60-60v800l-60-60-60 60-60-60-60 60-60-60-60 60-60-60-60 60-60-60-60 60-60-60 60-60Zm120-200h480v-80H240v80Zm0-160h480v-80H240v80Zm0-160h480v-80H240v80Zm-40 404h560v-568H200v568Zm0-568v568-568Z"/>
                </svg>
                <span>Purchase Orders</span>
                <?php if ($purchaseAlertCount > 0): ?>
                    <span class="badge-notification" style="background: #e74c3c;"><?php echo $purchaseAlertCount; ?></span>
                <?php endif; ?>
                <?php if ($sidebarPendingPO > 0 && ($Role == 'ADMIN')): ?>
                    <span class="badge-notification"><?php echo $sidebarPendingPO; ?></span>
                <?php endif; ?>
            </a>

            <a href="suppliers.php" class="<?php echo ($sidebar_current_page == 'suppliers.php') ? 'active' : ''; ?>">
                <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor">
                    <path d="M40-160v-112q0-34 17.5-62.5T104-378q62-31 126-46.5T360-440q66 0 130 15.5T616-378q29 15 46.5 43.5T680-272v112H40Zm720 0v-120q0-44-24.5-84.5T666-434q51 6 96 20.5t84 35.5q36 20 55 44.5t19 53.5v120H760ZM247-527q-47-47-47-113t47-113q47-47 113-47t113 47q47 47 47 113t-47 113q-47 47-113 47t-113-47Zm466 0q-47 47-113 47-11 0-28-2.5t-28-5.5q27-32 41.5-71t14.5-81q0-42-14.5-81T544-792q14-5 28-6.5t28-1.5q66 0 113 47t47 113q0 66-47 113ZM120-240h480v-32q0-11-5.5-20T580-306q-54-27-109-40.5T360-360q-56 0-111 13.5T140-306q-9 5-14.5 14t-5.5 20v32Zm296.5-343.5Q440-607 440-640t-23.5-56.5Q393-720 360-720t-56.5 23.5Q280-673 280-640t23.5 56.5Q327-560 360-560t56.5-23.5ZM360-240Zm0-400Z"/>
                </svg>
                <span>Suppliers</span>
            </a>

            <a href="rtv.php" class="<?php echo ($sidebar_current_page == 'rtv.php') ? 'active' : ''; ?>">
                <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor">
                    <path d="M280-200v-80h284q63 0 109.5-40T720-420q0-60-46.5-100T564-560H312l104 104-56 56-200-200 200-200 56 56-104 104h252q97 0 166.5 63T800-420q0 94-69.5 157T564-200H280Z"/>
                </svg>
                <span>RTV (Returns)</span>
            </a>

            <?php if ($Role == 'INVENTORY_STAFF'):
                $sodActive    = ($sidebar_current_page == 'audit.php' && ($_GET['type'] ?? '') != 'EOD');
                $eodActive    = ($sidebar_current_page == 'audit.php' && ($_GET['type'] ?? '') == 'EOD');
                $dailyOpsOpen = ($sodActive || $eodActive);
            ?>
                <div class="sidebar-group<?php echo $dailyOpsOpen ? ' is-open' : ''; ?>" data-group-key="dailyOps">
                    <a href="#" class="sidebar-group-toggle" role="button"
                        onclick="toggleSidebarGroup(this); return false;" aria-expanded="<?php echo $dailyOpsOpen ? 'true' : 'false'; ?>"
                        aria-controls="dailyOpsSubmenu" data-auto-open="<?php echo $dailyOpsOpen ? 'true' : 'false'; ?>"
                        title="Daily Operations">
                        <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor">
                            <path d="m612-292 56-56-148-148v-184h-80v216l172 172ZM480-80q-83 0-156-31.5T197-197q-54-54-85.5-127T80-480q0-83 31.5-156T197-763q54-54 127-85.5T480-880q83 0 156 31.5T763-763q54 54 85.5 127T880-480q0 83-31.5 156T763-197q-54 54-127 85.5T480-80Zm0-80q134 0 227-93t93-227q0-134-93-227t-227-93q-134 0-227 93t-93 227q0 134 93 227t227 93Zm0-320Z"/>
                        </svg>
                        <span>Daily Operations</span>
                        <i class="fas fa-chevron-down sidebar-group-arrow" aria-hidden="true"></i>
                    </a>

                    <div class="sidebar-submenu" id="dailyOpsSubmenu">
                        <a href="audit.php?type=SOD" class="<?php echo $sodActive ? 'active' : ''; ?>">
                            <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor">
                                <path d="m424-312 282-282-56-56-226 226-114-114-56 56 170 170ZM200-120q-33 0-56.5-23.5T120-200v-560q0-33 23.5-56.5T200-840h168q13-36 43.5-58t68.5-22q38 0 68.5 22t43.5 58h168q33 0 56.5 23.5T840-760v560q0 33-23.5 56.5T760-120H200Zm0-80h560v-560H200v560Zm280-590q13 0 21.5-8.5T510-820q0-13-8.5-21.5T480-850q-13 0-21.5 8.5T450-820q0 13 8.5 21.5T480-790ZM200-200v-560 560Z"/>
                            </svg>
                            <span>Start of Day</span>
                        </a>
                        <a href="audit.php?type=EOD" class="<?php echo $eodActive ? 'active' : ''; ?>">
                            <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor">
                                <path d="M280-280h400v-80H280v80Zm0-160h400v-80H280v80Zm0-160h400v-80H280v80ZM200-120q-33 0-56.5-23.5T120-200v-560q0-33 23.5-56.5T200-840h168q13-36 43.5-58t68.5-22q38 0 68.5 22t43.5 58h168q33 0 56.5 23.5T840-760v560q0 33-23.5 56.5T760-120H200Zm0-80h560v-560H200v560Zm280-590q13 0 21.5-8.5T510-820q0-13-8.5-21.5T480-850q-13 0-21.5 8.5T450-820q0 13 8.5 21.5T480-790ZM200-200v-560 560Z"/>
                            </svg>
                            <span>End of Day</span>
                        </a>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($Role == 'ADMIN' || $Role == 'INVENTORY_STAFF'): ?>
            <a href="reports.php"
                class="<?php echo (in_array($sidebar_current_page, ['reports.php', 'customers.php'])) ? 'active' : ''; ?>">
                <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor">
                    <path d="M200-120q-33 0-56.5-23.5T120-200v-560q0-33 23.5-56.5T200-840h560q33 0 56.5 23.5T840-760v560q0 33-23.5 56.5T760-120H200Zm0-80h560v-560H200v560Zm0-560v560-560Zm163 450 117-71 117 71-31-133 104-90-137-11-53-126-53 126-137 11 104 90-31 133Z"/>
                </svg>
                <span>Reports</span>
                <?php if ($pendingAudits > 0 && $Role == 'ADMIN'): ?>
                    <span class="badge-notification" style="background: #ffc107; color: #111;"><?php echo $pendingAudits; ?></span>
                <?php endif; ?>
            </a>
        <?php endif; ?>

        <?php if ($Role == 'ADMIN'): ?>
            <a href="users.php" class="<?php echo ($sidebar_current_page == 'users.php') ? 'active' : ''; ?>">
                <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor">
                    <path d="M287-527q-47-47-47-113t47-113q47-47 113-47t113 47q47 47 47 113t-47 113q-47 47-113 47t-113-47ZM80-160v-112q0-33 17-62t47-44q51-26 115-44t141-18h14q6 0 12 2-8 18-13.5 37.5T404-360h-4q-71 0-127.5 18T180-306q-9 5-14.5 14t-5.5 20v32h252q6 21 16 41.5t22 38.5H80Zm560 40-12-60q-12-5-22.5-10.5T584-204l-58 18-40-68 46-40q-2-14-2-26t2-26l-46-40 40-68 58 18q11-8 21.5-13.5T628-460l12-60h80l12 60q12 5 22.5 11t21.5 15l58-20 40 70-46 40q2 12 2 25t-2 25l46 40-40 68-58-18q-11 8-21.5 13.5T732-180l-12 60h-80Zm96.5-143.5Q760-287 760-320t-23.5-56.5Q713-400 680-400t-56.5 23.5Q600-353 600-320t23.5 56.5Q647-240 680-240t56.5-23.5ZM400-640Zm12 400Z"/>
                </svg>
                <span>User Management</span>
            </a>

            <?php
            $settingsActive = ($sidebar_current_page == 'settings.php');
            $promoActive    = ($sidebar_current_page == 'inventory.php' && ($_GET['filter'] ?? '') === 'promos');
            $settingsGroupOpen = ($settingsActive || $promoActive);
            ?>
            <div class="sidebar-group<?php echo $settingsGroupOpen ? ' is-open' : ''; ?>" data-group-key="settings">
                <a href="#" class="sidebar-group-toggle" role="button"
                    onclick="toggleSidebarGroup(this); return false;" aria-expanded="<?php echo $settingsGroupOpen ? 'true' : 'false'; ?>"
                    aria-controls="settingsSubmenu" data-auto-open="<?php echo $settingsGroupOpen ? 'true' : 'false'; ?>"
                    title="Settings">
                    <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor">
                        <path d="m370-80-16-128q-13-5-24.5-12T307-235l-119 50L78-375l103-78q-1-7-1-13.5v-27q0-6.5 1-13.5L78-585l110-190 119 50q11-8 23-15t24-12l16-128h220l16 128q13 5 24.5 12t22.5 15l119-50 110 190-103 78q1 7 1 13.5v27q0 6.5-2 13.5l103 78-110 190-118-50q-11 8-23 15t-24 12L590-80H370Zm70-80h79l14-106q31-8 57.5-23.5T639-327l99 41 39-68-86-65q5-14 7-29.5t2-31.5q0-16-2-31.5t-7-29.5l86-65-39-68-99 42q-22-23-48.5-38.5T533-694l-13-106h-79l-14 106q-31 8-57.5 23.5T321-633l-99-41-39 68 86 64q-5 15-7 30t-2 32q0 16 2 31t7 30l-86 65 39 68 99-42q22 23 48.5 38.5T427-266l13 106Zm42-180q58 0 99-41t41-99q0-58-41-99t-99-41q-59 0-99.5 41T342-480q0 58 40.5 99t99.5 41Zm-2-140Z"/>
                    </svg>
                    <span>Settings</span>
                    <i class="fas fa-chevron-down sidebar-group-arrow" aria-hidden="true"></i>
                </a>

                <div class="sidebar-submenu" id="settingsSubmenu">
                    <a href="settings.php" class="<?php echo $settingsActive ? 'active' : ''; ?>">
                        <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor">
                            <path d="M440-160v-240h80v80h320v80H520v80h-80Zm-320-80v-80h240v80H120Zm160-160v-80H120v-80h160v-80h80v240h-80Zm160-80v-80h400v80H440Zm160-160v-240h80v80h200v80H680v80h-80Zm-480-80v-80h400v80H120Z"/>
                        </svg>
                        <span>General Settings</span>
                    </a>
                    <a href="inventory.php?filter=promos" class="<?php echo $promoActive ? 'active' : ''; ?>">
                        <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor">
                            <path d="m840-337-339 339q-12 12-28 18t-33 6q-17 0-33-6t-28-18L78-299q-12-12-18-28t-6-33V-760q0-33 23.5-56.5T134-840h400q17 0 33 6.5t28 18.5l305 306q12 12 17.5 27.5T923-450q0 16-5.5 31.5T900-391l-60 54Zm-60-57 60-54-360-360H134v346l346 346 300-278ZM240-660q25 0 42.5-17.5T300-720q0-25-17.5-42.5T240-780q-25 0-42.5 17.5T180-720q0 25 17.5 42.5T240-660Z"/>
                        </svg>
                        <span>Promo</span>
                    </a>
                </div>
            </div>
        <?php endif; ?>

    </nav>


    <div class="sidebar-footer">
        <a href="logout.php" id="sidebarLogoutLink" onclick="return openLogoutConfirmModal();" class="sidebar-logout-btn">
            <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M200-120q-33 0-56.5-23.5T120-200v-560q0-33 23.5-56.5T200-840h280v80H200v560h280v80H200Zm440-160-55-58 102-102H360v-80h327L585-622l55-58 200 200-200 200Z"/></svg> <span>Logout</span>
        </a>
    </div>
</div>

<!-- Logout Confirmation Modal -->
<div id="logoutConfirmModal" class="um-modal" style="display:none;">
    <div class="um-card um-card--sm">
        <div class="um-body">
            <div style="display:flex; gap:13px; align-items:flex-start;">
                <div class="um-dialog-icon um-dialog-icon--danger">
                    <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M200-120q-33 0-56.5-23.5T120-200v-560q0-33 23.5-56.5T200-840h280v80H200v560h280v80H200Zm440-160-55-58 102-102H360v-80h327L585-622l55-58 200 200-200 200Z"/></svg>
                </div>
                <div style="min-width:0; flex:1 1 auto;">
                    <h3 class="um-head__title" style="margin:0 0 7px;">Logout</h3>
                    <div class="um-dialog-body">Are you sure you want to logout?</div>
                </div>
            </div>
        </div>
        <div class="um-foot">
            <button type="button" class="um-btn um-btn--secondary" id="logoutCancelBtn">Cancel</button>
            <button type="button" class="um-btn um-btn--primary" id="logoutConfirmBtn">
                <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M200-120q-33 0-56.5-23.5T120-200v-560q0-33 23.5-56.5T200-840h280v80H200v560h280v80H200Zm440-160-55-58 102-102H360v-80h327L585-622l55-58 200 200-200 200Z"/></svg> Logout
            </button>
        </div>
    </div>
</div>

<style>
    /* ── Sidebar Typography & Link Layout ─────────────── */
    .sidebar a,
    .sidebar-group-toggle {
        display: flex;
        align-items: center;
        padding: 8px 12px;
        margin: 2px 8px;
        color: var(--text-secondary);
        text-decoration: none;
        font-size: 11.5px;
        font-weight: 600;
        letter-spacing: 0.6px;
        text-transform: uppercase;
        border-radius: 20px;
        transition: all 0.25s ease;
    }

    /* ── Top-level Sidebar Icons ──────────────────────── */
    .sidebar a svg,
    .sidebar-group-toggle svg,
    .sidebar-logout-btn svg {
        width: 18px;
        height: 18px;
        min-width: 18px;
        min-height: 18px;
        margin-right: 10px;
        fill: currentColor;
        flex-shrink: 0;
        display: inline-block;
        vertical-align: middle;
        transition: opacity 0.2s ease, transform 0.2s ease;
        opacity: 0.85;
    }

    .sidebar a:hover svg,
    .sidebar-group-toggle:hover svg,
    .sidebar-logout-btn:hover svg {
        opacity: 1;
    }

    .sidebar a.active svg {
        opacity: 1;
    }

    /* ── Badge Notifications ──────────────────────────── */
    .sidebar a .badge-notification {
        margin-left: auto;
        font-size: 10px;
        padding: 2px 6px;
        border-radius: 8px;
        font-weight: 700;
        line-height: 1.2;
        text-transform: none;
        letter-spacing: normal;
    }

    .sidebar a .badge-notification + .badge-notification {
        margin-left: 4px;
    }

    /* ── Sidebar Footer Logout Button ─────────────────── */
    .sidebar-footer {
        padding: 10px 12px;
        border-top: 1px solid var(--border-color);
        margin-top: auto;
    }

    .sidebar-footer a,
    .sidebar-logout-btn {
        display: flex;
        align-items: center;
        padding: 9px 14px;
        border-radius: 12px;
        color: var(--text-secondary) !important;
        text-decoration: none;
        font-size: 11.5px;
        font-weight: 600;
        letter-spacing: 0.6px;
        text-transform: uppercase;
        transition: all 0.2s ease;
    }

    .sidebar-footer a svg,
    .sidebar-logout-btn svg {
        width: 18px;
        height: 18px;
        min-width: 18px;
        min-height: 18px;
        margin-right: 10px;
        fill: currentColor;
        flex-shrink: 0;
    }

    .sidebar-footer a:hover,
    .sidebar-logout-btn:hover {
        background: rgba(193, 27, 23, 0.12);
        color: var(--accent-primary, #c11b17) !important;
    }

    .sidebar-footer a:hover svg,
    .sidebar-logout-btn:hover svg {
        opacity: 1;
        fill: currentColor;
    }

    [data-theme='light'] .sidebar-footer a,
    [data-theme='light'] .sidebar-logout-btn {
        color: #374151 !important;
    }

    [data-theme='dark'] .sidebar-footer a,
    [data-theme='dark'] .sidebar-logout-btn {
        color: #d1d5db !important;
    }

    [data-theme='dark'] .sidebar-footer a:hover,
    [data-theme='dark'] .sidebar-logout-btn:hover {
        background: rgba(193, 27, 23, 0.18);
        color: #f87171 !important;
    }

    /* The pill track */
    .theme-toggle-btn {
        position: relative;
        width: 46px;
        height: 24px;
        border-radius: 999px;
        border: none;
        cursor: pointer;
        background: #374151;
        transition: background 0.35s ease;
        flex-shrink: 0;
        padding: 0;
        outline: none;
        box-shadow: inset 0 1px 3px rgba(0, 0, 0, 0.4);
    }

    [data-theme='light'] .theme-toggle-btn {
        background: #c11b17;
    }

    /* The sliding knob */
    .toggle-knob {
        position: absolute;
        top: 3px;
        left: 3px;
        width: 18px;
        height: 18px;
        border-radius: 50%;
        background: #ffffff;
        transition: transform 0.35s cubic-bezier(0.34, 1.56, 0.64, 1);
        box-shadow: 0 1px 4px rgba(0, 0, 0, 0.4);
    }

    [data-theme='light'] .toggle-knob {
        transform: translateX(22px);
    }

    /* Sidebar Logo Light/Dark Mode Visibility */
    .sidebar-logo.logo-dark {
        display: none;
    }

    [data-theme='dark'] .sidebar-logo.logo-light {
        display: none;
    }

    [data-theme='dark'] .sidebar-logo.logo-dark {
        display: block;
    }

    /* ── Collapsible sidebar group (Settings; Daily Operations) ── */
    .sidebar-group {
        position: relative;
    }

    .sidebar-group .sidebar-group-toggle {
        display: flex;
        align-items: center;
        cursor: pointer;
        user-select: none;
    }

    .sidebar-group .sidebar-group-arrow {
        margin-left: auto;
        margin-right: 2px;
        font-size: 10px;
        transition: transform 0.25s ease;
        opacity: 0.75;
    }

    .sidebar-group-toggle:hover .sidebar-group-arrow {
        opacity: 1;
    }

    .sidebar-group.is-open > .sidebar-group-toggle .sidebar-group-arrow {
        transform: rotate(180deg);
    }

    /* Submenu container: strictly hidden unless parent has .is-open */
    .sidebar-group .sidebar-submenu {
        display: none !important;
        margin: 4px 10px 6px 26px !important;
        padding-left: 12px !important;
        border-left: 2px solid rgba(150, 150, 150, 0.25);
    }

    .sidebar-group.is-open > .sidebar-submenu {
        display: block !important;
    }

    /* Submenu links with clear indention */
    .sidebar-group .sidebar-submenu a {
        display: flex !important;
        align-items: center !important;
        padding: 7px 12px !important;
        margin: 3px 0 !important;
        font-size: 10.5px !important;
        font-weight: 600 !important;
        letter-spacing: 0.5px !important;
        text-transform: uppercase !important;
        border-radius: 16px !important;
        color: var(--text-secondary);
        text-decoration: none;
        transition: all 0.2s ease;
    }

    .sidebar-group .sidebar-submenu a svg {
        width: 15px !important;
        height: 15px !important;
        min-width: 15px !important;
        min-height: 15px !important;
        margin-right: 8px !important;
        fill: currentColor;
        flex-shrink: 0;
        display: inline-block;
        vertical-align: middle;
        opacity: 0.85;
        transition: opacity 0.2s ease;
    }

    .sidebar-group .sidebar-submenu a:hover svg,
    .sidebar-group .sidebar-submenu a.active svg {
        opacity: 1;
    }

    .sidebar-group .sidebar-submenu a:hover {
        background: var(--border-color);
        color: var(--text-secondary);
    }

    .sidebar-group .sidebar-submenu a.active {
        background: linear-gradient(90deg,
                rgba(193, 27, 23, 0.85),
                rgba(120, 10, 10, 0.6)) !important;
        color: #ffffff !important;
        font-weight: 600;
        box-shadow: 0 2px 8px rgba(193, 27, 23, 0.35);
    }

    /* ── Logout confirmation modal ───────────────────────
       The dialog reuses the shared .um-* modal system from style.css, so its
       card chrome, spacing, typography and buttons are the same ones every
       other system modal renders with. The rules below repeat those exact
       tokens and declarations, scoped to this modal's own id, because the
       sidebar is also included by pages that do not load style.css
       (products.php ships its own stylesheet) and the dialog has to look the
       same there too. Lengths are the px equivalent of the .um-* rem values
       at the 12px root font-size style.css sets, so the two copies resolve
       to identical pixels rather than one of them winning the cascade. */
    #logoutConfirmModal {
        --um-backdrop: rgba(23, 20, 24, 0.55);
        --um-surface: #ffffff;
        --um-foot-bg: #fbfbfc;
        --um-border: #d1d5db;
        --um-text: #111111;
        --um-text-soft: #6b7280;
        --um-hover: #f3f4f6;
        --um-shadow: 0 24px 60px rgba(15, 15, 20, 0.28), 0 4px 14px rgba(15, 15, 20, 0.16);
        --um-danger: #dc2626;
        --um-danger-bg: rgba(220, 38, 38, 0.08);
        --accent-primary: #c11b17;
        --accent-hover: #a83228;
        --text-on-accent: #ffffff;

        position: fixed;
        inset: 0;
        z-index: 10000;
        display: none;
        align-items: center;
        justify-content: center;
        padding: 18px;
        box-sizing: border-box;
        overflow-y: auto;
        background: var(--um-backdrop);
        backdrop-filter: blur(6px) saturate(1.05);
        -webkit-backdrop-filter: blur(6px) saturate(1.05);
        font-family: inherit;
    }

    [data-theme='dark'] #logoutConfirmModal {
        --um-backdrop: rgba(0, 0, 0, 0.70);
        --um-surface: #141414;
        --um-foot-bg: #191919;
        --um-border: #2e2e31;
        --um-text: #f4f4f5;
        --um-text-soft: #a1a1aa;
        --um-hover: #222226;
        --um-shadow: 0 26px 64px rgba(0, 0, 0, 0.72), 0 4px 16px rgba(0, 0, 0, 0.5);
        --um-danger: #f87171;
        --um-danger-bg: rgba(248, 113, 113, 0.12);
    }

    #logoutConfirmModal .um-card {
        position: relative;
        display: flex;
        flex-direction: column;
        width: 100%;
        max-width: 440px;
        max-height: calc(100vh - 36px);
        background: var(--um-surface);
        color: var(--um-text);
        border: 1px solid var(--um-border);
        border-radius: 14px;
        box-shadow: var(--um-shadow);
        overflow: hidden;
        animation: logoutModalIn 0.18s ease;
    }

    #logoutConfirmModal .um-body {
        flex: 1 1 auto;
        overflow-y: auto;
        padding: 15px 18px;
    }

    #logoutConfirmModal .um-head__title {
        margin: 0;
        font-size: 11.4px;
        font-weight: 800;
        color: var(--um-text);
        line-height: 1.3;
    }

    #logoutConfirmModal .um-dialog-icon {
        width: 44px;
        height: 44px;
        flex: 0 0 auto;
        display: grid;
        place-items: center;
        font-size: 13.8px;
        border-radius: 50%;
        background: var(--um-danger-bg);
        color: var(--um-danger);
    }

    #logoutConfirmModal .um-dialog-body {
        font-size: 9.6px;
        line-height: 1.6;
        color: var(--um-text-soft);
    }

    #logoutConfirmModal .um-foot {
        flex: 0 0 auto;
        display: flex;
        justify-content: flex-end;
        align-items: center;
        gap: 9px;
        flex-wrap: wrap;
        padding: 12px 18px;
        background: var(--um-foot-bg);
        border-top: 1px solid var(--um-border);
    }

    #logoutConfirmModal .um-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 6px;
        height: 32px;
        padding: 0 14px;
        font-family: inherit;
        font-size: 9.36px;
        font-weight: 700;
        line-height: 1;
        border-radius: 8px;
        border: 1px solid transparent;
        cursor: pointer;
        white-space: nowrap;
        transition: background 0.15s, border-color 0.15s, color 0.15s, opacity 0.15s;
    }

    #logoutConfirmModal .um-btn:disabled {
        opacity: 0.55;
        cursor: not-allowed;
    }

    #logoutConfirmModal .um-btn--secondary {
        background: var(--um-surface);
        color: var(--um-text);
        border-color: var(--um-border);
    }

    #logoutConfirmModal .um-btn--secondary:hover:not(:disabled) {
        background: var(--um-hover);
    }

    #logoutConfirmModal .um-btn--primary {
        background: var(--accent-primary);
        color: var(--text-on-accent, #fff);
        border-color: var(--accent-primary);
    }

    #logoutConfirmModal .um-btn--primary:hover:not(:disabled) {
        background: var(--accent-hover);
        border-color: var(--accent-hover);
    }

    @keyframes logoutModalIn {
        from {
            opacity: 0;
            transform: translateY(10px) scale(0.98);
        }

        to {
            opacity: 1;
            transform: translateY(0) scale(1);
        }
    }

    @media (max-width: 720px) {
        #logoutConfirmModal {
            padding: 10px;
        }

        #logoutConfirmModal .um-card {
            max-height: calc(100vh - 20px);
            border-radius: 12px;
        }
    }
</style>

<script>
    (function () {
        // Sync toggle visuals with current theme on load
        function syncToggleUI() {
            const isDark = document.documentElement.getAttribute('data-theme') === 'dark';
            const icon = document.getElementById('themeIcon');
            const text = document.getElementById('themeText');
            if (icon) {
                icon.className = isDark ? 'fas fa-moon' : 'fas fa-sun';
            }
            if (text) {
                text.textContent = isDark ? 'Dark Mode' : 'Light Mode';
            }
        }
        syncToggleUI();
        window._syncToggleUI = syncToggleUI;
    })();

    function toggleTheme() {
        const html = document.documentElement;
        const current = html.getAttribute('data-theme') || 'dark';
        const next = current === 'dark' ? 'light' : 'dark';

        html.classList.remove('theme-system');
        html.setAttribute('data-theme', next);
        window._syncToggleUI && window._syncToggleUI();

        // Persist to server
        const csrf = document.cookie.match(/(?:^|;\s*)app_csrf=([a-f0-9]{64})/);
        fetch('save_theme.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'theme=' + next + '&csrf_token=' + encodeURIComponent(csrf ? csrf[1] : '')
        });
    }

    // ── Logout confirmation ──
    // The sidebar link keeps its real href, so nothing about the logout flow
    // changes: the dialog only decides whether the browser is allowed to follow
    // it. `openLogoutConfirmModal` returns false to hold the navigation, and
    // the Logout button then goes to the exact same target the link points at,
    // read from the link itself so the two can never drift apart.
    function openLogoutConfirmModal() {
        const modal = document.getElementById('logoutConfirmModal');
        if (!modal) return true;

        modal.style.display = 'flex';

        // Focus lands on Cancel, so Enter or Escape never logs anyone out by
        // accident.
        const cancelBtn = document.getElementById('logoutCancelBtn');
        if (cancelBtn) cancelBtn.focus();

        return false;
    }

    function closeLogoutConfirmModal() {
        const modal = document.getElementById('logoutConfirmModal');
        if (modal) modal.style.display = 'none';
    }

    function confirmLogout() {
        const link = document.getElementById('sidebarLogoutLink');
        const target = (link && link.getAttribute('href')) || 'logout.php';

        // Guard against a double submit reaching logout.php twice; the session
        // is torn down on the first request anyway.
        const confirmBtn = document.getElementById('logoutConfirmBtn');
        if (confirmBtn) {
            confirmBtn.disabled = true;
            confirmBtn.textContent = 'Logging out…';
        }

        window.location.href = target;
    }

    window.openLogoutConfirmModal = openLogoutConfirmModal;
    window.closeLogoutConfirmModal = closeLogoutConfirmModal;
    window.confirmLogout = confirmLogout;

    (function () {
        const modal = document.getElementById('logoutConfirmModal');
        if (!modal) return;

        document.getElementById('logoutCancelBtn').addEventListener('click', closeLogoutConfirmModal);
        document.getElementById('logoutConfirmBtn').addEventListener('click', confirmLogout);

        // Clicking the backdrop dismisses, matching the other system modals.
        modal.addEventListener('click', function (e) {
            if (e.target === modal) closeLogoutConfirmModal();
        });

        document.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape') return;
            if (modal.style.display === 'none' || !modal.style.display) return;
            closeLogoutConfirmModal();
        });
    })();

    // ── Collapsible sidebar groups (Settings, Daily Operations) ──
    // `is-open` is the single source of truth for the row, and `aria-expanded`
    // always mirrors it. `setSidebarGroup` is the only writer, so the class and
    // the ARIA state can never disagree and the submenu can never re-open on
    // its own.
    //
    // PHP marks a group open when the current page is one of its children, so a
    // deep link to one of them already shows the submenu (and still works with JS
    // off). That server default must not override the user: once they close the
    // group, it stays closed — including while they are on one of its pages —
    // until they open it again. The choice is kept per tab, so navigating away
    // and back never re-opens it behind their back, and clicking a main item
    // still lands on a closed group.
    //
    // The stored choice is keyed by each group's own data-group-key, so a second
    // group on the same page can never inherit another group's state (and two
    // users sharing a browser tab each keep their own). The key for the Settings
    // group is unchanged, so its existing behaviour and stored choice carry
    // over exactly.
    const SIDEBAR_GROUP_PREF_PREFIX = 'sidebarGroup';

    function sidebarGroupPrefKey(key) {
        const k = String(key || '');
        return SIDEBAR_GROUP_PREF_PREFIX + (k ? k.charAt(0).toUpperCase() + k.slice(1) : '');
    }

    function groupKeyOf(group) {
        return group && group.getAttribute ? (group.getAttribute('data-group-key') || '') : '';
    }

    function readSidebarGroupPref(key) {
        try {
            return window.sessionStorage.getItem(sidebarGroupPrefKey(key));
        } catch (e) {
            return null;   // storage unavailable (private mode) → keep server default
        }
    }

    function writeSidebarGroupPref(key, state) {
        try {
            window.sessionStorage.setItem(sidebarGroupPrefKey(key), state);
        } catch (e) {
            /* nothing we can do; the toggle still works for this page */
        }
    }

    function setSidebarGroup(group, open) {
        if (!group) return;
        if (open) {
            group.classList.add('is-open');
        } else {
            group.classList.remove('is-open');
        }
        const toggle = group.querySelector('.sidebar-group-toggle');
        if (toggle) toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    function toggleSidebarGroup(toggle) {
        const group = toggle && toggle.closest ? toggle.closest('.sidebar-group') : null;
        if (!group) return false;
        const open = !group.classList.contains('is-open');
        setSidebarGroup(group, open);
        writeSidebarGroupPref(groupKeyOf(group), open ? 'open' : 'closed');
        return false;
    }
    window.toggleSidebarGroup = toggleSidebarGroup;
    window.setSidebarGroup = setSidebarGroup;

    // Runs once per page load, so a stored "closed" always wins over the
    // server's own choice. No preference yet → the server's choice stands,
    // which is what opens the group on a direct visit to one of its pages.
    function initSidebarGroups() {
        const groups = document.querySelectorAll('.sidebar-group');
        if (!groups.length) return;

        groups.forEach(function (group) {
            const toggle = group.querySelector('.sidebar-group-toggle');
            if (!toggle) return;
            const pref = readSidebarGroupPref(groupKeyOf(group));

            if (pref === 'closed') {
                setSidebarGroup(group, false);
            } else {
                setSidebarGroup(group, toggle.getAttribute('data-auto-open') === 'true');
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initSidebarGroups);
    } else {
        initSidebarGroups();
    }

    // Enter works natively on the anchor; Space needs handling.
    document.addEventListener('keydown', function (e) {
        if (e.key !== ' ' && e.key !== 'Spacebar') return;
        const toggle = e.target && e.target.closest ? e.target.closest('.sidebar-group-toggle') : null;
        if (!toggle) return;
        e.preventDefault();
        toggleSidebarGroup(toggle);
    });

    // ── Universal Tab Persistence Across Modules ──
    (function () {
        function restoreAndTrackTabs() {
            try {
                const path = window.location.pathname.replace(/\/$/, '');
                const params = new URLSearchParams(window.location.search);

                // 1. POS Main Tabs
                const posTabs = document.querySelector('.pos-main-tabs');
                if (posTabs) {
                    const key = 'activeTab_' + path + '_pos_main';
                    const saved = localStorage.getItem(key);
                    if (!params.has('tab') && saved) {
                        const btn = posTabs.querySelector(`[data-target="${saved}"]`);
                        if (btn && !btn.classList.contains('active')) {
                            document.querySelectorAll('.pos-main-tab').forEach(t => t.classList.remove('active'));
                            btn.classList.add('active');
                            document.querySelectorAll('.pos-tab-content-area').forEach(c => c.style.display = 'none');
                            const content = document.getElementById(saved);
                            if (content) content.style.display = 'block';
                        }
                    }
                    posTabs.addEventListener('click', function (e) {
                        const btn = e.target.closest('.pos-main-tab');
                        if (btn && btn.getAttribute('data-target')) {
                            localStorage.setItem(key, btn.getAttribute('data-target'));
                        }
                    });
                }

                // 2. Category Tabs
                const catTabs = document.querySelector('.category-tabs-v2');
                if (catTabs) {
                    const key = 'activeTab_' + path + '_pos_cat';
                    const saved = localStorage.getItem(key);
                    if (!params.has('category') && saved) {
                        const btn = catTabs.querySelector(`[data-category="${saved}"]`);
                        if (btn && !btn.classList.contains('active')) {
                            document.querySelectorAll('.cat-tab').forEach(b => b.classList.remove('active'));
                            btn.classList.add('active');
                            if (typeof window.updateProductGridDisplay === 'function') {
                                window.updateProductGridDisplay();
                            }
                        }
                    }
                    catTabs.addEventListener('click', function (e) {
                        const btn = e.target.closest('.cat-tab');
                        if (btn && btn.getAttribute('data-category') !== null) {
                            localStorage.setItem(key, btn.getAttribute('data-category'));
                        }
                    });
                }

                // 3. Status & Filter Tabs across all pages
                const statusContainers = document.querySelectorAll('.status-tabs, .filter-tabs, .category-tabs, .tab-group');
                statusContainers.forEach((container, idx) => {
                    const key = 'activeTab_' + path + '_status_' + idx;
                    container.addEventListener('click', function (e) {
                        const btn = e.target.closest('button, a, .status-tab, .filter-tab, .category-tab');
                        if (btn) {
                            const val = btn.getAttribute('data-target') || btn.getAttribute('data-status') || btn.getAttribute('data-category') || btn.getAttribute('href');
                            if (val) localStorage.setItem(key, val);
                        }
                    });
                });
            } catch (e) {
                console.warn('Tab persistence notice:', e);
            }
        }

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', restoreAndTrackTabs);
        } else {
            restoreAndTrackTabs();
        }
    })();
</script>