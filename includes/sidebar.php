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
$pendingPO = 0;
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
            $pendingPO = $conn->query("SELECT COUNT(*) FROM purchase_orders WHERE Status = 'PENDING'")->fetchColumn() ?? 0;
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
        <a href="dashboard.php" class="<?php echo ($sidebar_current_page == 'dashboard.php') ? 'active' : ''; ?>">
            <i class="fas fa-home"></i> Dashboard
        </a>

        <?php if ($Role == 'CASHIER'): ?>
            <a href="POS.php" class="<?php echo ($sidebar_current_page == 'POS.php') ? 'active' : ''; ?>">
                <i class="fas fa-cash-register"></i> Point of Sale
            </a>

            <?php if ($Role == 'CASHIER'): ?>

                <a href="sales.php" class="<?php echo ($sidebar_current_page == 'sales.php') ? 'active' : ''; ?>">
                    <i class="fas fa-receipt"></i> Sales
                </a>
                <a href="reports.php?report_type=activity_logs&activity_filter=all"
   class="<?php echo (($_GET['report_type'] ?? '') === 'activity_logs' && ($_GET['activity_filter'] ?? '') === 'all') ? 'active' : ''; ?>">
    <i class="fas fa-chart-line"></i> Reports
</a>
               
                <?php
            endif; ?>
            <?php
        endif; ?>

        <?php if ($Role == 'INVENTORY_STAFF'): ?>
            <a href="inventory.php" class="<?php echo ($sidebar_current_page == 'inventory.php') ? 'active' : ''; ?>">
                <i class="fas fa-boxes"></i> Inventory
            </a>
        <?php endif; ?>

            
<?php if ($Role == 'ADMIN' || $Role == 'INVENTORY_STAFF'): ?>
            <a href="purchase_orders.php" class="<?php echo ($sidebar_current_page == 'purchase_orders.php') ? 'active' : ''; ?>">
                <i class="fas fa-file-invoice"></i> Purchase Orders
                <?php if ($purchaseAlertCount > 0): ?>
                    <span class="badge-notification"
                        style="background: #e74c3c; right: 35px;"><?php echo $purchaseAlertCount; ?></span>
                    <?php
                endif; ?>
                <?php if ($pendingPO > 0 && ($Role == 'ADMIN')): ?>
                    <span class="badge-notification"><?php echo $pendingPO; ?></span>
                    <?php
                endif; ?>
            </a>


            <a href="suppliers.php" class="<?php echo ($sidebar_current_page == 'suppliers.php') ? 'active' : ''; ?>">
                <i class="fas fa-truck"></i> Suppliers
            </a>

            <a href="rtv.php" class="<?php echo ($sidebar_current_page == 'rtv.php') ? 'active' : ''; ?>">
                <i class="fas fa-undo-alt"></i> RTV (Returns)
            </a>
            <?php if ($Role == 'INVENTORY_STAFF'): ?>
                <a href="audit.php?type=SOD" class="<?php echo ($sidebar_current_page == 'audit.php' && ($_GET['type'] ?? '') != 'EOD') ? 'active' : ''; ?>">
                    <i class="fas fa-clipboard-check"></i> Start of Day
                </a>
                <a href="audit.php?type=EOD" class="<?php echo ($sidebar_current_page == 'audit.php' && ($_GET['type'] ?? '') == 'EOD') ? 'active' : ''; ?>">
                    <i class="fas fa-clipboard-list"></i> End of Day
                </a>
            <?php endif; ?>
            <?php
        endif; ?>

        <?php if ($Role == 'ADMIN' || $Role == 'INVENTORY_STAFF'): ?>
            <a href="reports.php"
                class="<?php echo (in_array($sidebar_current_page, ['reports.php', 'customers.php'])) ? 'active' : ''; ?>">
                <i class="fas fa-chart-line"></i> Reports
                <?php if ($pendingAudits > 0 && $Role == 'ADMIN'): ?>
                    <span class="badge-notification"
                        style="background: #ffc107; right: 35px;"><?php echo $pendingAudits; ?></span>
                <?php endif; ?>
            </a>
        <?php endif; ?>



        <?php if ($Role == 'ADMIN'): ?>

            <a href="users.php" class="<?php echo ($sidebar_current_page == 'users.php') ? 'active' : ''; ?>">
                <i class="fas fa-user-shield"></i> User Management
            </a>
            <?php
        endif; ?>
        <?php if ($Role == 'ADMIN'): ?>
            <a href="settings.php" class="<?php echo ($sidebar_current_page == 'settings.php') ? 'active' : ''; ?>">
                <i class="fas fa-cog"></i> Settings
            </a>
            <?php
        endif; ?>

        <a href="logout.php" onclick="return confirm('Are you sure you want to logout?');">
            <i class="fas fa-sign-out-alt"></i> Logout
        </a>

    </nav>


    <div class="sidebar-footer">
        <!-- Theme Toggle -->
        <div class="theme-toggle-wrap">
            <span class="theme-toggle-label" id="themeLabel">
                <i class="fas fa-moon" id="themeIcon"></i>
                <span id="themeText">Dark Mode</span>
            </span>
            <button class="theme-toggle-btn" id="themeToggleBtn" onclick="toggleTheme()" title="Switch theme">
                <span class="toggle-knob" id="toggleKnob"></span>
            </button>
        </div>
        <p style="text-align: center; color: #a2a3b7; font-size: 11px; margin-top: 10px;">
            <!-- &copy; <?php echo date('Y'); ?> Kicks on the South -->
        </p>
    </div>
</div>

<style>
    /* ── Theme Toggle in Sidebar Footer ─────────────────── */
    .theme-toggle-wrap {
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding: 8px 4px;
        margin-bottom: 2px;
    }

    .theme-toggle-label {
        display: flex;
        align-items: center;
        gap: 8px;
        font-size: 13px;
        font-weight: 600;
        color: var(--text-secondary);
        transition: color 0.3s;
    }

    .theme-toggle-label i {
        font-size: 14px;
        width: 16px;
        text-align: center;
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
</style>

<script>
    (function () {
        // Sync toggle visuals with current theme on load
        function syncToggleUI() {
            const isDark = document.documentElement.getAttribute('data-theme') === 'dark';
            const icon = document.getElementById('themeIcon');
            const text = document.getElementById('themeText');
            if (!icon || !text) return;
            if (isDark) {
                icon.className = 'fas fa-moon';
                text.textContent = 'Dark Mode';
            } else {
                icon.className = 'fas fa-sun';
                text.textContent = 'Light Mode';
            }
        }
        syncToggleUI();
        window._syncToggleUI = syncToggleUI;
    })();

    function toggleTheme() {
        const html = document.documentElement;
        const current = html.getAttribute('data-theme') || 'dark';
        const next = current === 'dark' ? 'light' : 'dark';

        html.setAttribute('data-theme', next);
        window._syncToggleUI && window._syncToggleUI();

        // Persist to server
        fetch('save_theme.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'theme=' + next
        });
    }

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