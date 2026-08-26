<?php
// include root app config then store-specific config
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../config.php';
// Cart count
$cartCount = store_cart_count();
?>
<!doctype html>
<html lang="en" data-theme="light">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Kicks on the South</title>
    <!-- Modern Fonts: Plus Jakarta Sans for headers, Inter for body -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet"
        href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <link rel="stylesheet" href="/INVENTORY_SYSTEM/store/style.css">
    <script>
        // Apply saved theme immediately
        (function () {
            var t = localStorage.getItem('store_theme') || 'light';
            document.documentElement.setAttribute('data-theme', t);
        })();
    </script>
</head>

<body>

    <!-- PREMIUM UNIFIED NAVBAR -->
    <header class="store-navbar">
        <div class="container store-header-inner"
            style="display:flex; justify-content:space-between; align-items:center;">
            <!-- Left: Brand -->
            <div class="header-brand">
                <a href="/INVENTORY_SYSTEM/store/index.php"
                    style="display:flex; align-items:center; gap:12px; text-decoration:none;">
                    <img src="../IMAGES/koslogo.png" alt="KOS" class="header-logo"
                        style="height:24px; filter:brightness(1.5);">
                    <span class="header-name"
                        style="color:var(--text-primary); font-weight:800; text-transform:uppercase; font-size:0.82rem; letter-spacing:0.5px;">Kicks
                        on the South</span>
                </a>
            </div>

            <!-- Center: Navigation -->
            <nav class="header-nav" style="display:flex; gap:20px;">
                <a href="index.php" class="nav-link">Home</a>
                <a href="products.php" class="nav-link">Shop All</a>
                <a href="products.php?promo=1" class="nav-link">Promo</a>
            </nav>

            <!-- Right: Actions -->
            <div class="header-actions" style="display:flex; align-items:center; gap:15px;">
                <form action="index.php" method="GET" class="store-search-wrap-premium">
                    <input type="text" name="search" placeholder="Search sneakers..." aria-label="Search"
                        value="<?php echo htmlspecialchars($_GET['search'] ?? ''); ?>">
                    <button type="submit"><i class="fas fa-search"></i></button>
                </form>

                <!-- Cart is now visible to everyone, logged in or not -->
                <a href="cart.php" class="icon-btn cart-btn" style="position:relative;">
                    <i class="fas fa-shopping-bag"></i>
                    <?php if ($cartCount > 0): ?>
                        <span class="cart-badge"
                            style="position:absolute; top:-5px; right:-5px; background:var(--accent-primary); color:#fff; font-size:0.7rem; font-weight:bold; padding:2px 6px; border-radius:10px; border:2px solid var(--bg-card);"><?php echo $cartCount; ?></span>
                    <?php endif; ?>
                </a>

                <?php if (store_is_logged_in()): ?>
                    <!-- Notification Button -->
                    <div class="notification-wrapper" id="notifWrapper" style="position:relative; display:inline-block;">
                        <a href="#" class="icon-btn" id="notifBellBtn" title="Notifications" style="position:relative;"
                            onclick="toggleNotifDropdown(event)">
                            <i class="far fa-bell"></i>
                            <span class="cart-badge" id="notifBadgeCount"
                                style="position:absolute; top:-5px; right:-5px; background:var(--accent-primary); color:#fff; font-size:0.7rem; font-weight:bold; padding:2px 6px; border-radius:10px; border:2px solid var(--bg-card); display:none;">0</span>
                        </a>
                        <div class="notif-dropdown" id="notifDropdown"
                            style="display:none; position:absolute; right:0; top:45px; width:320px; background:var(--bg-card); border:1px solid var(--border-color); border-radius:var(--radius-md); box-shadow:var(--shadow-lg); z-index:1000; overflow:hidden;">
                            <div
                                style="padding:12px 15px; border-bottom:1px solid var(--border-color); display:flex; justify-content:space-between; align-items:center; background:var(--bg-secondary);">
                                <span style="font-weight:700; color:var(--text-primary); font-size:0.9rem;"><i
                                        class="fas fa-bell" style="color:var(--accent-primary); margin-right:8px;"></i>
                                    Notifications</span>
                                <button onclick="markAllAsRead(event)"
                                    style="background:none; border:none; color:var(--accent-primary); font-size:11px; font-weight:600; cursor:pointer;">Mark
                                    all read</button>
                            </div>
                            <div id="notif-list" style="max-height:250px; overflow-y:auto;">
                                <!-- Loaded dynamically -->
                            </div>
                        </div>
                    </div>

                    <a href="dashboard.php" class="icon-btn" title="Account"><i class="far fa-user"></i></a>
                    <a href="logout.php" class="icon-btn" title="Logout"><i class="fas fa-sign-out-alt"></i></a>

                    <script>
                        (function () {
                            let isOpen = false;

                            window.toggleNotifDropdown = function (e) {
                                e.preventDefault();
                                e.stopPropagation();
                                const dropdown = document.getElementById('notifDropdown');
                                isOpen = !isOpen;
                                dropdown.style.display = isOpen ? 'block' : 'none';
                                if (isOpen) fetchNotifications();
                            };

                            document.addEventListener('click', (e) => {
                                const wrapper = document.getElementById('notifWrapper');
                                if (isOpen && wrapper && !wrapper.contains(e.target)) {
                                    isOpen = false;
                                    document.getElementById('notifDropdown').style.display = 'none';
                                }
                            });

                            function fetchNotifications() {
                                fetch('/INVENTORY_SYSTEM/store/fetch_notifications.php')
                                    .then(res => res.json())
                                    .then(data => {
                                        updateBadge(data.count);
                                        renderList(data.notifications);
                                    });
                            }

                            window.addEventListener('storage', function (event) {
                                if (event.key === 'kos_customer_notifications_refresh') {
                                    fetchNotifications();
                                }
                            });

                            document.addEventListener('visibilitychange', function () {
                                if (!document.hidden) {
                                    fetchNotifications();
                                }
                            });

                            function updateBadge(count) {
                                const badge = document.getElementById('notifBadgeCount');
                                if (badge) {
                                    if (count > 0) {
                                        badge.innerText = count > 99 ? '99+' : count;
                                        badge.style.display = 'block';
                                    } else {
                                        badge.style.display = 'none';
                                    }
                                }
                            }

                            function renderList(notifications) {
                                const list = document.getElementById('notif-list');
                                if (!list) return;
                                if (!notifications || notifications.length === 0) {
                                    list.innerHTML = `
                                <div class="notif-empty">
                                    <i class="fas fa-check-circle" style="font-size: 24px; color: var(--status-success); opacity: 0.5; margin-bottom: 8px; display: block;"></i>
                                    <p style="margin: 0; font-weight: 600;">All caught up!</p>
                                </div>`;
                                    return;
                                }

                                list.innerHTML = notifications.map(n => {
                                    const isUnread = n.Is_Read == 0;
                                    const linkAttr = n.Link ? n.Link.replace(/'/g, "\\'") : '';
                                    const msgAttr = n.Message ? n.Message.replace(/'/g, "\\'").replace(/\n/g, ' ') : '';

                                    // Special rendering for DELIVERY_CONFIRMATION type
                                    if (n.Type === 'DELIVERY_CONFIRMATION') {
                                        // Extract order_id from Link e.g. "order_summary.php?id=42"
                                        const idMatch = n.Link ? n.Link.match(/[?&]id=(\d+)/) : null;
                                        const orderId = idMatch ? idMatch[1] : '';

                                        return `
                                    <div class="notif-item ${isUnread ? 'unread' : ''}"
                                         style="background: ${isUnread ? 'rgba(193,27,23,0.06)' : 'transparent'}; padding: 12px 14px; border-bottom: 1px solid var(--border-color);">
                                        <div style="display:flex; gap:10px; align-items:flex-start;">
                                            <i class="fas fa-truck" style="color:var(--accent-primary); margin-top:3px; flex-shrink:0;"></i>
                                            <div style="flex:1;">
                                                <p style="margin:0 0 10px; font-size:0.85rem; color:var(--text-primary); line-height:1.4; font-weight:600;">${n.Message}</p>
                                                <div style="display:flex; gap:8px;">
                                                    <button onclick="respondDelivery(event, ${orderId}, 'yes', ${n.Notification_ID})"
                                                        style="flex:1; padding:7px 10px; background:linear-gradient(135deg,#10b981,#059669); color:#fff; border:none; border-radius:6px; font-size:0.8rem; font-weight:700; cursor:pointer; display:flex; align-items:center; justify-content:center; gap:5px; transition:opacity 0.2s;">
                                                        <i class="fas fa-check"></i> Yes, received!
                                                    </button>
                                                    <button onclick="respondDelivery(event, ${orderId}, 'no', ${n.Notification_ID})"
                                                        style="flex:1; padding:7px 10px; background:rgba(239,68,68,0.12); color:#ef4444; border:1.5px solid rgba(239,68,68,0.3); border-radius:6px; font-size:0.8rem; font-weight:700; cursor:pointer; display:flex; align-items:center; justify-content:center; gap:5px; transition:opacity 0.2s;">
                                                        <i class="fas fa-times"></i> Not yet
                                                    </button>
                                                </div>
                                            </div>
                                            ${isUnread ? '<div style="width:6px;height:6px;background:var(--accent-primary);border-radius:50%;margin-top:5px;flex-shrink:0;"></div>' : ''}
                                        </div>
                                    </div>`;
                                    }

                                    return `
                                <div class="notif-item ${isUnread ? 'unread' : ''}" 
                                     onclick="handleNotifClick(${n.Notification_ID}, '${linkAttr}', '${msgAttr}')"
                                     style="background: ${isUnread ? 'rgba(193, 27, 23, 0.05)' : 'transparent'}; cursor: pointer;">
                                    <div style="flex: 1;">
                                        <p style="margin: 0; font-size: 0.85rem; color: var(--text-primary); line-height: 1.4;">${n.Message}</p>
                                    </div>
                                    ${isUnread ? '<div style="width: 6px; height: 6px; background: var(--accent-primary); border-radius: 50%; margin-top: 5px; flex-shrink:0;"></div>' : ''}
                                </div>`;
                                }).join('');
                            }

                            window.respondDelivery = function (e, orderId, response, notifId) {
                                e.stopPropagation();
                                if (!orderId) return;
                                const btn = e.currentTarget;
                                btn.disabled = true;
                                btn.style.opacity = '0.6';

                                const formData = new FormData();
                                formData.append('order_id', orderId);
                                formData.append('response', response);

                                fetch('/INVENTORY_SYSTEM/store/confirm_delivery_response.php', {
                                    method: 'POST',
                                    body: formData
                                })
                                    .then(r => r.json())
                                    .then(data => {
                                        if (data.success) {
                                            if (data.redirect) {
                                                window.location.href = data.redirect;
                                            } else {
                                                // Mark notification visually as read and refresh
                                                fetchNotifications();
                                                alert(data.message || 'Response recorded. Our staff will contact you soon.');
                                            }
                                        } else {
                                            alert(data.error || 'Something went wrong. Please try again.');
                                            btn.disabled = false;
                                            btn.style.opacity = '1';
                                        }
                                    })
                                    .catch(() => {
                                        alert('A network error occurred. Please try again.');
                                        btn.disabled = false;
                                        btn.style.opacity = '1';
                                    });
                            };

                            window.handleNotifClick = (id, link, message) => {
                                const formData = new FormData();
                                formData.append('id', id);
                                fetch('/INVENTORY_SYSTEM/store/mark_notif_read.php', { method: 'POST', body: formData })
                                    .then(() => {
                                        if (link && link.trim() !== '') {
                                            window.location.href = '/INVENTORY_SYSTEM/store/' + link;
                                        } else if (message) {
                                            const match = message.match(/#(TRANS-[\w-]+|\d+)/i);
                                            if (match && match[1]) {
                                                const matchedStr = match[1];
                                                if (matchedStr.toUpperCase().startsWith('TRANS-')) {
                                                    window.location.href = '/INVENTORY_SYSTEM/store/order_summary.php?trans=' + encodeURIComponent(matchedStr);
                                                } else {
                                                    window.location.href = '/INVENTORY_SYSTEM/store/order_summary.php?id=' + parseInt(matchedStr, 10);
                                                }
                                            } else {
                                                window.location.href = '/INVENTORY_SYSTEM/store/dashboard.php';
                                            }
                                        } else {
                                            window.location.href = '/INVENTORY_SYSTEM/store/dashboard.php';
                                        }
                                    });
                            };

                            window.markAllAsRead = (e) => {
                                if (e) {
                                    e.stopPropagation();
                                }
                                fetch('/INVENTORY_SYSTEM/store/mark_all_read.php', { method: 'POST' })
                                    .then(() => fetchNotifications());
                            };

                            // Initial fetch
                            fetchNotifications();
                            // Poll every 5 seconds as a fallback for near real-time customer notification updates
                            setInterval(fetchNotifications, 5000);
                        })();
                    </script>
                <?php else: ?>
                    <a href="login.php" class="icon-btn" title="Login"><i class="far fa-user"></i></a>
                <?php endif; ?>
            </div>

        </div>
    </header>

    <main class="store-main">

        <?php
        // flash message support
        if (!empty($_SESSION['store_msg'])) {
            $msgType = $_SESSION['store_msg_type'] ?? 'error';
            if ($msgType === 'success') {
                $bg = 'rgba(16, 185, 129, 0.12)';
                $border = '#10B981';
                $icon = 'fa-check-circle';
            } else {
                $bg = 'rgba(176, 0, 32, 0.1)';
                $border = 'var(--accent-primary)';
                $icon = 'fa-exclamation-circle';
            }
            echo '<div class="store-content" style="margin-top:24px; margin-bottom: 0; padding-bottom: 0;">'
                . '<div class="flash" style="background: ' . $bg . '; border: 1px solid ' . $border . '; color: #fff; padding: 16px 20px; border-radius: var(--radius-sm); display: flex; align-items: center; gap: 12px; font-weight: 600;">'
                . '<i class="fas ' . $icon . '" style="color: ' . $border . '; font-size: 1.2rem;"></i> '
                . htmlspecialchars($_SESSION['store_msg'])
                . '</div></div>';
            unset($_SESSION['store_msg'], $_SESSION['store_msg_type']);
        }
        ?>