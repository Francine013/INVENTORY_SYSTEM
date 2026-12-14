<?php
// include root app config then store-specific config
require_once __DIR__ . '/../../config.php';
require_once __DIR__ . '/../config.php';
// Cart count (database-backed for logged-in customers so the badge matches the
// latest server cart shared across devices)
if (!empty($_SESSION['customer_id'])) {
    store_sync_customer_cart($conn, (int) $_SESSION['customer_id']);
}
$cartCount = store_cart_count();
?>
<!doctype html>
<html lang="en" data-theme="light">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Kicks on the South</title>
    <!-- Font: Jakarta Sans -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="../jakarta-sans.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <link rel="stylesheet" href="style.css">
    <script>
        // Apply saved theme immediately
        (function () {
            var t = localStorage.getItem('store_theme') || 'light';
            document.documentElement.setAttribute('data-theme', t);
        })();
    </script>
    <?php echo store_csrf_js(); ?>
    <script>
        // CSRF: attach the session token to every same-origin fetch request.
        // The server rejects state-changing requests without a valid token,
        // preventing cross-site request forgery against the storefront.
        (function () {
            var token = window.STORE_CSRF_TOKEN || '';
            if (!token || typeof window.fetch !== 'function') {
                return;
            }
            var origFetch = window.fetch.bind(window);
            window.fetch = function (input, init) {
                init = init || {};
                var headers = init.headers instanceof Headers ? init.headers : new Headers(init.headers || {});
                headers.set('X-CSRF-Token', token);
                init.headers = headers;
                return origFetch(input, init);
            };
        })();
    </script>
    <?php if (store_is_logged_in()): ?>
    <script>
        // If an authenticated page is restored from the browser's back/forward
        // cache, reload it so the server revalidates the login session. This
        // prevents a logged-out visitor from seeing a cached copy of a
        // previous account's activity via the Back button.
        window.addEventListener('pageshow', function (event) {
            if (event.persisted) {
                window.location.reload();
            }
        });
    </script>
    <?php endif; ?>
</head>

<body>

    <!-- PREMIUM UNIFIED NAVBAR -->
    <style>
        /* STICKY HEADER (Desktop & Mobile) */
        .store-navbar {
            position: sticky !important;
            top: 0 !important;
            z-index: 99999 !important;
            background: rgba(15, 15, 15, 0.98) !important;
            backdrop-filter: blur(12px) !important;
            -webkit-backdrop-filter: blur(12px) !important;
            border-bottom: 1px solid rgba(255, 255, 255, 0.08) !important;
            box-shadow: 0 4px 20px rgba(0, 0, 0, 0.6) !important;
        }

        .store-header-inner {
            display: flex !important;
            align-items: center !important;
            justify-content: space-between !important;
        }

        .header-brand,
        .header-brand a {
            display: flex !important;
            align-items: center !important;
        }

        /* DEDICATED TYPOGRAPHY & VERTICAL ALIGNMENT FOR NAV ITEMS (Home, Shop, Promo ONLY) */
        .header-nav {
            display: flex !important;
            align-items: center !important;
        }

        .header-nav .nav-link {
            font-family: 'Jakarta Sans', sans-serif !important;
            font-weight: 750 !important;
            letter-spacing: 0.05em !important;
            text-transform: capitalize !important;
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
            height: 34px !important;
            line-height: 1 !important;
            box-sizing: border-box !important;
            margin: 0 !important;
        }

        @media (max-width: 768px) {

            html,
            body {
                overflow-x: clip !important;
                max-width: 100vw !important;
            }

            .store-navbar {
                width: 100% !important;
                max-width: 100vw !important;
                padding: 6px 0 !important;
                position: sticky !important;
                top: 0 !important;
                z-index: 99999 !important;
            }

            .store-header-inner {
                flex-direction: column !important;
                align-items: stretch !important;
                padding: 4px 12px !important;
                gap: 6px !important;
            }

            /* ROW 1: Centered Logo + Title */
            .header-brand {
                order: 1 !important;
                width: 100% !important;
                display: flex !important;
                justify-content: center !important;
                align-items: center !important;
                margin: 0 0 2px 0 !important;
            }

            .header-brand a {
                gap: 10px !important;
            }

            .header-brand img {
                height: 26px !important;
                filter: brightness(1.5) !important;
            }

            .header-name {
                font-size: 0.95rem !important;
                font-weight: 800 !important;
                letter-spacing: 0.6px !important;
            }

            /* ROW 2: HOME | SHOP ALL | PROMO (Balanced 3-Column Grid) */
            .header-nav {
                order: 2 !important;
                width: 100% !important;
                display: grid !important;
                grid-template-columns: repeat(3, 1fr) !important;
                align-items: center !important;
                justify-items: center !important;
                text-align: center !important;
                gap: 0 !important;
                padding: 6px 0 !important;
                margin: 0 !important;
                border-top: none !important;
                border-bottom: 1px solid var(--border-color, rgba(255, 255, 255, 0.08)) !important;
            }

            .header-nav .nav-link {
                display: inline-flex !important;
                align-items: center !important;
                justify-content: center !important;
                text-align: center !important;
                font-family: 'Jakarta Sans', sans-serif !important;
                font-size: 0.78rem !important;
                font-weight: 750 !important;
                text-transform: capitalize !important;
                letter-spacing: 0.05em !important;
                padding: 4px 0 !important;
                width: 100% !important;
                box-sizing: border-box !important;
                white-space: nowrap !important;
            }

            /* ROW 3: Elongated Search Bar (left/middle) + Right-Aligned Action Icons (right) */
            .header-actions {
                order: 3 !important;
                width: 100% !important;
                display: flex !important;
                align-items: center !important;
                justify-content: space-between !important;
                gap: 12px !important;
                margin-top: 4px !important;
                flex-wrap: nowrap !important;
            }

            .store-search-wrap-premium {
                flex: 1 1 auto !important;
                width: 100% !important;
                min-width: 0 !important;
                max-width: none !important;
                margin: 0 !important;
                position: relative !important;
                display: flex !important;
                align-items: center !important;
            }

            .store-search-wrap-premium input {
                width: 100% !important;
                flex: 1 1 auto !important;
                height: 34px !important;
                font-size: 0.78rem !important;
                padding: 4px 32px 4px 12px !important;
                border-radius: 17px !important;
                box-sizing: border-box !important;
            }

            .store-search-wrap-premium button {
                position: absolute !important;
                right: 10px !important;
                top: 50% !important;
                transform: translateY(-50%) !important;
                background: none !important;
                border: none !important;
                padding: 0 !important;
                font-size: 0.78rem !important;
            }

            /* Action Icons Right-Aligned Grouping */
            .header-actions-icons {
                display: flex !important;
                align-items: center !important;
                justify-content: flex-end !important;
                gap: 14px !important;
                flex-shrink: 0 !important;
                margin-left: auto !important;
            }

            .notification-wrapper {
                display: inline-flex !important;
                align-items: center !important;
                justify-content: center !important;
                width: 28px !important;
                height: 28px !important;
                position: relative !important;
                flex-shrink: 0 !important;
            }

            .header-actions-icons .icon-btn {
                width: 28px !important;
                height: 28px !important;
                font-size: 0.95rem !important;
                display: inline-flex !important;
                align-items: center !important;
                justify-content: center !important;
                flex-shrink: 0 !important;
            }
        }

        .header-actions-icons .icon-btn,
        .header-actions-icons .icon-btn:hover,
        .header-actions-icons .icon-btn:active,
        .header-actions-icons .cart-btn,
        .header-actions-icons .cart-btn:hover {
            transform: none !important;
            transition: color 0.2s ease !important;
        }
    </style>

    <!-- PRICE RANGE FILTER -->
    <style>
        .price-filter-wrap {
            position: relative;
            flex-shrink: 0;
        }

        .price-filter-toggle {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: rgba(255, 255, 255, 0.05);
            border: 1px solid rgba(255, 255, 255, 0.15);
            color: var(--text-secondary, #b3b3b3);
            font-size: 0.78rem;
            font-weight: 700;
            letter-spacing: 0.02em;
            padding: 8px 14px;
            border-radius: 20px;
            cursor: pointer;
            transition: all 0.2s ease;
        }

        .price-filter-toggle:hover,
        .price-filter-toggle.active {
            color: #fff;
            border-color: var(--accent-primary, #B00020);
            background: rgba(176, 0, 32, 0.15);
        }

        .price-filter-dropdown {
            display: none;
            position: absolute;
            right: 0;
            top: calc(100% + 10px);
            width: 280px;
            background: #151515;
            border: 1px solid rgba(255, 255, 255, 0.12);
            border-radius: 14px;
            box-shadow: 0 14px 40px rgba(0, 0, 0, 0.7);
            z-index: 10000;
            overflow: hidden;
        }

        .price-filter-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 12px 14px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.08);
            background: #1a1a1a;
            font-size: 0.85rem;
            font-weight: 700;
            color: var(--text-primary, #fff);
        }

        .price-filter-head button {
            background: none;
            border: none;
            color: var(--text-muted, #888);
            font-size: 1.1rem;
            cursor: pointer;
            line-height: 1;
            padding: 2px 4px;
        }

        .price-filter-body {
            display: flex;
            align-items: flex-end;
            gap: 8px;
            padding: 16px 14px;
        }

        .price-filter-body label {
            flex: 1;
            display: flex;
            flex-direction: column;
            gap: 5px;
        }

        .price-filter-body label span {
            font-size: 0.68rem;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            color: var(--text-muted, #888);
        }

        .price-filter-body input {
            width: 100%;
            box-sizing: border-box;
            padding: 9px 10px;
            border-radius: 8px;
            border: 1px solid rgba(255, 255, 255, 0.14);
            background: #101010;
            color: #fff;
            font-size: 0.85rem;
            outline: none;
        }

        .price-filter-body input:focus {
            border-color: var(--accent-primary, #B00020);
        }

        .price-filter-sep {
            padding-bottom: 9px;
            color: var(--text-muted, #888);
            font-size: 0.9rem;
        }

        .price-filter-actions {
            padding: 0 14px 14px;
        }

        .price-filter-apply {
            width: 100%;
            padding: 10px;
            border: none;
            border-radius: 9px;
            background: var(--accent-gradient, linear-gradient(135deg, #B00020 0%, #800015 100%));
            color: #fff;
            font-size: 0.82rem;
            font-weight: 800;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
        }

        .price-filter-apply:hover {
            filter: brightness(1.1);
        }

        @media (max-width: 768px) {
            .price-filter-toggle {
                padding: 6px 10px;
                font-size: 0.7rem;
            }

            .price-filter-dropdown {
                position: absolute !important;
                top: calc(100% + 10px) !important;
                right: 0 !important;
                left: auto !important;
                transform: none !important;
                width: min(320px, calc(100vw - 40px)) !important;
                max-width: none !important;
                z-index: 100000 !important;
            }
        }
    </style>

    <header class="store-navbar">
        <div class="container store-header-inner"
            style="display:flex; justify-content:space-between; align-items:center;">
            <!-- Left: Brand -->
            <div class="header-brand">
                <a href="index.php" style="display:flex; align-items:center; gap:12px; text-decoration:none;">
                   <img src="../IMAGES/loginlogo.png" alt="KOS" style="height:24px;filter:brightness(1.5);">
                    <span class="header-name"
                        style="color:var(--text-primary); font-weight:800; text-transform:uppercase; font-size:0.82rem; letter-spacing:0.5px;">Kicks
                        on the South</span>
                </a>
            </div>

            <!-- Center: Navigation -->
            <div class="header-nav" style="display:flex; gap:22px;">
                <a href="index.php" class="nav-link">Home</a>
                <a href="products.php" class="nav-link">Shop</a>
                <a href="products.php?promo=1" class="nav-link">Promo</a>
            </div>

            <!-- Right: Actions -->
            <div class="header-actions" style="display:flex; align-items:center; gap:14px;">
                    <form action="index.php" method="GET" class="store-search-wrap-premium">
                        <input type="text" name="search" placeholder="Search products..." aria-label="Search"
                            value="<?php echo htmlspecialchars($_GET['search'] ?? ''); ?>">
                        <button type="submit"><i class="fas fa-search"></i></button>
                    </form>

                    <div class="header-actions-icons"
                        style="display:flex; align-items:center; gap:12px;">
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
                            <div class="notification-wrapper" id="notifWrapper"
                                style="position:relative; display:inline-block;">
                                <a href="notifications.php" class="icon-btn" id="notifBellBtn" title="Notifications"
                                    style="position:relative;" onclick="toggleNotifDropdown(event)">
                                    <i class="far fa-bell"></i>
                                    <span class="cart-badge" id="notifBadgeCount"
                                        style="position:absolute; top:-5px; right:-5px; background:var(--accent-primary); color:#fff; font-size:0.7rem; font-weight:bold; padding:2px 6px; border-radius:10px; border:2px solid var(--bg-card); display:none;">0</span>
                                </a>
                                <div class="notif-dropdown" id="notifDropdown">
                                    <div class="notif-header">
                                        <span style="font-weight:700; color:var(--text-primary); font-size:0.9rem;"><i
                                                class="fas fa-bell"
                                                style="color:var(--accent-primary); margin-right:8px;"></i>
                                            Notifications</span>
                                        <div style="display:flex; align-items:center; gap:10px;">
                                            <button onclick="markAllAsRead(event)"
                                                style="background:none; border:none; color:var(--accent-primary); font-size:11px; font-weight:600; cursor:pointer;">Mark
                                                all read</button>
                                            <button onclick="toggleNotifDropdown(event)" aria-label="Close"
                                                style="background:none; border:none; color:var(--text-muted); font-size:16px; font-weight:bold; cursor:pointer; line-height:1; padding:0 2px;">&times;</button>
                                        </div>
                                    </div>
                                    <div id="notif-list">
                                        <!-- Loaded dynamically -->
                                    </div>
                                    <div
                                        style="padding:10px; text-align:center; border-top:1px solid var(--border-color); background:var(--bg-secondary);">
                                        <a href="notifications.php"
                                            style="color:var(--accent-primary); font-size:0.8rem; font-weight:700; text-decoration:none; display:inline-flex; align-items:center; gap:6px;">
                                            View All Notifications <i class="fas fa-chevron-right"
                                                style="font-size:0.7rem;"></i>
                                        </a>
                                    </div>
                                </div>
                            </div>

                            <style>
                                .notif-dropdown {
                                    display: none;
                                    position: absolute;
                                    right: 0;
                                    top: 45px;
                                    width: 330px;
                                    background: var(--bg-card, #141414);
                                    border: 1px solid var(--border-color, #4D4D4F);
                                    border-radius: var(--radius-md, 12px);
                                    box-shadow: var(--shadow-lg, 0 10px 30px rgba(0, 0, 0, 0.7));
                                    z-index: 1000;
                                    overflow: hidden;
                                }

                                .notif-header {
                                    padding: 12px 15px;
                                    border-bottom: 1px solid var(--border-color, #4D4D4F);
                                    display: flex;
                                    justify-content: space-between;
                                    align-items: center;
                                    background: var(--bg-secondary, #1a1a1a);
                                }

                                .notif-dropdown #notif-list {
                                    max-height: 280px;
                                    overflow-y: auto;
                                }

                                @media (max-width: 768px) {
                                    .notif-dropdown {
                                        position: fixed !important;
                                        top: 60px !important;
                                        left: 50% !important;
                                        right: auto !important;
                                        transform: translateX(-50%) !important;
                                        width: calc(100vw - 24px) !important;
                                        max-width: 420px !important;
                                        z-index: 99999 !important;
                                        box-shadow: 0 12px 36px rgba(0, 0, 0, 0.85) !important;
                                        border: 1px solid var(--border-color, #4D4D4F) !important;
                                        border-radius: 14px !important;
                                    }

                                    .notif-dropdown #notif-list {
                                        max-height: 55vh !important;
                                    }
                                }
                            </style>

                            <!-- Chat Button -->
                            <div class="chat-wrapper" id="chatWrapper" style="position:relative; display:inline-block;">
                                <a href="javascript:void(0)" class="icon-btn" id="chatBtn" title="Chat with Store"
                                    style="position:relative; cursor:pointer;">
                                    <i class="far fa-comment-dots"></i>
                                    <span class="cart-badge" id="chatBadgeCount"
                                        style="position:absolute; top:-5px; right:-5px; background:var(--accent-primary); color:#fff; font-size:0.7rem; font-weight:bold; padding:2px 6px; border-radius:10px; border:2px solid var(--bg-card); display:none;">0</span>
                                </a>
                            </div>

                            <a href="dashboard.php" class="icon-btn" title="Account"><i class="far fa-user"></i></a>
                            <a href="logout.php" class="icon-btn" title="Logout" onclick="event.preventDefault(); openLogoutModal(); return false;"><i class="fas fa-sign-out-alt"></i></a>

                            <script>
                                (function () {
                                    let isOpen = false;

                                    window.toggleNotifDropdown = function (e) {
                                        if (window.innerWidth <= 768) {
                                            window.location.href = 'notifications.php';
                                            return;
                                        }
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
                                        fetch('fetch_notifications.php')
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
                                                badge.style.display = 'inline-flex';
                                            } else {
                                                badge.style.display = 'none';
                                            }
                                        }
                                    }

                                    function getDateGroupHeader(dateStr) {
                                        if (!dateStr) return 'Older';
                                        const parts = dateStr.trim().split(' ');
                                        const ymd = parts[0];
                                        if (!ymd) return 'Older';
                                        const [year, month, day] = ymd.split('-').map(Number);
                                        if (!year || !month || !day) return 'Older';

                                        const notifDate = new Date(year, month - 1, day);
                                        const today = new Date();
                                        today.setHours(0, 0, 0, 0);

                                        const yesterday = new Date(today);
                                        yesterday.setDate(today.getDate() - 1);

                                        const notifMidnight = new Date(notifDate);
                                        notifMidnight.setHours(0, 0, 0, 0);

                                        const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
                                        const formattedDate = `${months[month - 1]} ${day}, ${year}`;

                                        if (notifMidnight.getTime() === today.getTime()) {
                                            return 'Today';
                                        } else if (notifMidnight.getTime() === yesterday.getTime()) {
                                            return 'Yesterday';
                                        } else {
                                            return formattedDate;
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

                                        let html = '';
                                        let currentGroup = '';

                                        notifications.forEach(n => {
                                            const groupHeader = getDateGroupHeader(n.Created_At);
                                            if (groupHeader !== currentGroup) {
                                                currentGroup = groupHeader;
                                                html += `
                                    <div class="notif-date-divider" style="padding: 6px 12px; background: #1a1a1a; border-top: 1px solid rgba(255, 255, 255, 0.1); border-bottom: 1px solid rgba(255, 255, 255, 0.1); font-size: 11px; font-weight: 700; color: var(--accent-primary, #c11b17); letter-spacing: 0.5px; display: flex; align-items: center; gap: 8px; position: sticky; top: 0; z-index: 5; box-shadow: 0 2px 5px rgba(0,0,0,0.4);">
                                        <i class="far fa-calendar-alt" style="font-size: 11px; color: var(--accent-primary, #c11b17);"></i>
                                        <span>${currentGroup}</span>
                                        <div style="flex: 1; height: 1px; background: rgba(255, 255, 255, 0.1);"></div>
                                    </div>`;
                                            }

                                            const esc = (s) => String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
                                            const isUnread = n.Is_Read == 0;
                                            const linkAttr = n.Link ? esc(n.Link) : '';
                                            const msgAttr = n.Message ? esc(String(n.Message).replace(/\n/g, ' ')) : '';

                                            // Special rendering for DELIVERY_CONFIRMATION type
                                            if (n.Type === 'DELIVERY_CONFIRMATION') {
                                                const idMatch = n.Link ? n.Link.match(/[?&]id=(\d+)/) : null;
                                                const orderId = idMatch ? idMatch[1] : '';

                                                html += `
                                    <div class="notif-item ${isUnread ? 'unread' : ''}"
                                         style="background: ${isUnread ? 'rgba(193,27,23,0.06)' : 'transparent'}; padding: 12px 14px; border-bottom: 1px solid var(--border-color);">
                                        <div style="display:flex; gap:10px; align-items:flex-start;">
                                            <i class="fas fa-truck" style="color:var(--accent-primary); margin-top:3px; flex-shrink:0;"></i>
                                            <div style="flex:1;">
                                                <p style="margin:0 0 10px; font-size:0.85rem; color:var(--text-primary); line-height:1.4; font-weight:600;">${msgAttr}</p>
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
                                            } else {
                                                html += `
                                    <div class="notif-item ${isUnread ? 'unread' : ''}" 
                                         onclick="handleNotifClick(${n.Notification_ID}, '${linkAttr}', '${msgAttr}')"
                                         style="background: ${isUnread ? 'rgba(193, 27, 23, 0.05)' : 'transparent'}; cursor: pointer;">
                                        <div style="flex: 1;">
                                            <p style="margin: 0; font-size: 0.85rem; color: var(--text-primary); line-height: 1.4;">${msgAttr}</p>
                                        </div>
                                        ${isUnread ? '<div style="width: 6px; height: 6px; background: var(--accent-primary); border-radius: 50%; margin-top: 5px; flex-shrink:0;"></div>' : ''}
                                    </div>`;
                                            }
                                        });

                                        list.innerHTML = html;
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

                                        fetch('confirm_delivery_response.php', {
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
                                        fetch('mark_notif_read.php', { method: 'POST', body: formData })
                                            .then(() => {
                                                if (link && link.trim() !== '') {
                                                    window.location.href = link;
                                                } else if (message) {
                                                    const match = message.match(/#(TRANS-[\w-]+|\d+)/i);
                                                    if (match && match[1]) {
                                                        const matchedStr = match[1];
                                                        if (matchedStr.toUpperCase().startsWith('TRANS-')) {
                                                            window.location.href = 'order_summary.php?trans=' + encodeURIComponent(matchedStr);
                                                        } else {
                                                            window.location.href = 'order_summary.php?id=' + parseInt(matchedStr, 10);
                                                        }
                                                    } else {
                                                        window.location.href = 'dashboard.php';
                                                    }
                                                } else {
                                                    window.location.href = 'dashboard.php';
                                                }
                                            });
                                    };

                                    window.markAllAsRead = (e) => {
                                        if (e) {
                                            e.stopPropagation();
                                        }
                                        fetch('mark_all_read.php', { method: 'POST' })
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

            </div>
    </header>

    <!-- CHAT PANEL (Desktop: Facebook-style docked floating bottom-right chat box) -->
    <div class="chat-panel" id="chatPanel" style="visibility:hidden; pointer-events:none; position:fixed; bottom:0; right:24px; width:360px; height:500px; max-height:calc(100vh - 85px); background:var(--bg-card, #141414); border:1px solid rgba(255,255,255,0.15); border-bottom:none; border-radius:12px 12px 0 0; z-index:99999; display:flex; flex-direction:column; box-shadow:0 -4px 30px rgba(0,0,0,0.6); overflow:hidden;">
        <!-- Chat Header -->
        <div style="padding:10px 14px; border-bottom:1px solid rgba(255,255,255,0.08); display:flex; align-items:center; justify-content:space-between; background:#202020; flex-shrink:0;">
            <div style="display:flex; align-items:center; gap:9px;">
                <i class="fas fa-headset" style="color:var(--accent-primary, #B00020); font-size:1rem;"></i>
                <div>
                    <div style="font-weight:700; font-size:0.85rem; color:var(--text-primary, #ffffff); line-height:1.2;">Kicks on the South</div>
                    <div style="font-size:0.68rem; color:var(--text-secondary, #b3b3b3);">Chat with store support</div>
                </div>
            </div>
            <button id="chatPanelCloseBtn" type="button" aria-label="Close Chat" style="background:none; border:none; color:var(--text-muted, #888); font-size:1.2rem; cursor:pointer; padding:2px 6px; line-height:1; border-radius:6px; transition:all 0.2s;" onmouseover="this.style.background='rgba(255,255,255,0.08)'; this.style.color='#fff';" onmouseout="this.style.background='none'; this.style.color='var(--text-muted, #888)';">&times;</button>
        </div>
        <!-- Chat iframe loads chat.php in embed mode -->
        <iframe id="chatPanelFrame" src="about:blank" style="flex:1; border:none; width:100%; height:100%; background:#181818;"></iframe>
    </div>

    <style>
        /* Chat panel responsive */
        @media (max-width: 768px) {
            .chat-panel { display:none !important; }
        }
    </style>

    <script>
    (function(){
        let chatOpen = false;
        const panel = document.getElementById('chatPanel');
        const badge = document.getElementById('chatBadgeCount');
        const chatBtn = document.getElementById('chatBtn');
        const closeBtn = document.getElementById('chatPanelCloseBtn');
        const chatFrame = document.getElementById('chatPanelFrame');
        const chatUrl = 'chat.php?embed=1';

        window.toggleChatPanel = function(e) {
            if (e) e.preventDefault();
            if (window.innerWidth <= 768) {
                window.location.href = 'chat.php';
                return;
            }
            if (chatOpen) {
                closeChatPanel();
            } else {
                openChatPanel();
            }
        };

        if (chatBtn) {
            chatBtn.addEventListener('click', function(e) {
                e.preventDefault();
                e.stopPropagation();
                window.toggleChatPanel(e);
            });
        }

        if (closeBtn) {
            closeBtn.addEventListener('click', function(e) {
                e.preventDefault();
                closeChatPanel();
            });
        }

        window.closeChatPanel = function() {
            chatOpen = false;
            if (panel) { panel.style.visibility = 'hidden'; panel.style.pointerEvents = 'none'; }
        };

        function openChatPanel() {
            chatOpen = true;
            if (panel) { panel.style.visibility = 'visible'; panel.style.pointerEvents = 'auto'; }
            if (chatFrame && (!chatFrame.src || chatFrame.src === 'about:blank' || !chatFrame.src.includes('chat.php?embed=1'))) {
                chatFrame.src = chatUrl;
            } else if (chatFrame && chatFrame.contentWindow && chatFrame.contentWindow.pollChatNow) {
                try { chatFrame.contentWindow.pollChatNow(); } catch (e) {}
            }
            fetchChatUnread();
        }

        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape' && chatOpen) {
                closeChatPanel();
            }
        });

        function fetchChatUnread() {
            fetch('chat_api.php?action=unread')
                .then(r => r.json())
                .then(data => {
                    if (data.success && badge) {
                        if (data.count > 0) {
                            badge.innerText = data.count > 99 ? '99+' : data.count;
                            badge.style.display = 'block';
                        } else {
                            badge.style.display = 'none';
                        }
                    }
                })
                .catch(function(){});
        }

        window._fetchChatUnread = fetchChatUnread;

        if (document.querySelector('.chat-wrapper')) {
            fetchChatUnread();
            setInterval(fetchChatUnread, 10000);
        }
    })();
    </script>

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
            echo '<div class="store-content" style="margin-top:10px; margin-bottom: 0; padding-bottom: 0; display: flex; justify-content: center;">'
                . '<div class="flash" style="background: ' . $bg . '; border: 1px solid ' . $border . '; color: #fff; padding: 6px 14px; border-radius: 20px; display: inline-flex; align-items: center; gap: 8px; font-size: 0.78rem; font-weight: 600; width: auto; max-width: 90%; box-shadow: 0 4px 12px rgba(0, 0, 0, 0.25);">'
                . '<i class="fas ' . $icon . '" style="color: ' . $border . '; font-size: 0.8rem;"></i> '
                . htmlspecialchars($_SESSION['store_msg'])
                . '</div></div>';
            unset($_SESSION['store_msg'], $_SESSION['store_msg_type']);
        }
        ?>