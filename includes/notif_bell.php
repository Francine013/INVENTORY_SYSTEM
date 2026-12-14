<?php
// includes/notif_bell.php
// Global notification bell component
?>
<script>
    (function () {
        if (window.__csrfFetchWrapped) return;
        window.__csrfFetchWrapped = true;
        function getCookieValue(name) {
            var m = document.cookie.match(new RegExp('(?:^|; )' + name.replace(/([.*+?^=!:${}()|\[\]\/\\])/g, '\\$1') + '=([^;]*)'));
            return m ? decodeURIComponent(m[1]) : '';
        }
        var token = getCookieValue('app_csrf');
        if (!token || typeof window.fetch !== 'function') return;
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
<div class="notification-wrapper" id="notifWrapper">
    <div class="notification-bell" id="notifBellBtn" onclick="toggleNotifDropdown(event)">
        <i class="fas fa-bell"></i>
        <span class="notif-badge" id="notifBadgeCount" style="display: none;">0</span>
    </div>
    <div class="notif-dropdown" id="notifDropdown">
        <div
            style="padding: 10px 14px; border-bottom: 1px solid var(--border-color); display: flex; justify-content: space-between; align-items: center; background: var(--bg-card);">
            <span style="font-size: 13px; font-weight: 700; color: var(--text-primary);"><i class="fas fa-bell"
                    style="color: var(--accent-primary); margin-right: 6px;"></i> Notifications</span>
            <button onclick="markAllAsRead()"
                style="background: none; border: none; color: var(--accent-primary); font-size: 11px; font-weight: 600; cursor: pointer;">Mark
                all read</button>
        </div>
        <div id="notif-list" style="max-height: 350px; overflow-y: auto;">
            <!-- Notifications will be loaded here -->
        </div>
    </div>
</div>

<script>
    (function () {
        const CURRENT_USER_ROLE = '<?php echo strtoupper($_SESSION['Role'] ?? ""); ?>';
        let isOpen = false;

        window.toggleNotifDropdown = function (e) {
            e.stopPropagation();
            const dropdown = document.getElementById('notifDropdown');
            isOpen = !isOpen;
            dropdown.classList.toggle('show', isOpen);
            if (isOpen) fetchNotifications();
        };

        document.addEventListener('click', (e) => {
            if (isOpen && !document.getElementById('notifWrapper').contains(e.target)) {
                isOpen = false;
                document.getElementById('notifDropdown').classList.remove('show');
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

        function updateBadge(count) {
            const badge = document.getElementById('notifBadgeCount');
            if (count > 0) {
                badge.innerText = count > 99 ? '99+' : count;
                badge.style.display = 'inline-flex';
            } else {
                badge.style.display = 'none';
            }
        }

        const getIconClass = (type) => {
            switch (type) {
                case 'LOW_STOCK': return 'fa-exclamation-triangle';
                case 'EXPIRING': return 'fa-hourglass-half';
                case 'OUT_OF_STOCK': return 'fa-times-circle';
                case 'PENDING_PO': return 'fa-file-invoice';
                case 'PENDING_COD': return 'fa-truck';
                case 'LOGIN': return 'fa-user-check';
                case 'DELIVERY_CONCERN': return 'fa-exclamation-circle';
                case 'NEW_ONLINE_ORDER': return 'fa-shopping-cart';
                case 'DELIVERY_RECEIVED': return 'fa-check-double';
                case 'ORDER_UPDATE': return 'fa-box';
                default: return 'fa-info-circle';
            }
        };

        const getIconColor = (type) => {
            switch (type) {
                case 'LOW_STOCK': return '#f39c12';
                case 'EXPIRING': return '#e67e22';
                case 'OUT_OF_STOCK': return '#e74c3c';
                case 'PENDING_PO': return '#3498db';
                case 'PENDING_COD': return '#1abc9c';
                case 'LOGIN': return '#27ae60';
                case 'DELIVERY_CONCERN': return '#e74c3c';
                case 'NEW_ONLINE_ORDER': return '#c11b17';
                case 'DELIVERY_RECEIVED': return '#16a34a';
                case 'ORDER_UPDATE': return '#6366f1';
                default: return '#95a5a6';
            }
        };

        const getLinkForType = (type, linkField) => {
            const isSalesType = ['NEW_ONLINE_ORDER', 'PENDING_COD', 'DELIVERY_RECEIVED', 'DELIVERY_CONCERN', 'ORDER_UPDATE', 'SALE', 'SALES', 'VOID', 'CANCELLED'].includes((type || '').toUpperCase());
            const hasSaleLink = linkField && (linkField.includes('sale_id=') || linkField.includes('POS.php'));

            if (CURRENT_USER_ROLE === 'ADMIN' && (isSalesType || hasSaleLink)) {
                return 'reports.php?report_type=activity_logs&activity_filter=sales';
            }

            // If the DB already stored a proper URL, use it
            if (linkField && !linkField.match(/^sale_id=/)) return linkField;

            switch (type) {
                case 'LOW_STOCK':
                case 'OUT_OF_STOCK': return 'purchase_orders.php';
                case 'EXPIRING': return 'inventory.php';
                case 'PENDING_PO': return 'purchase_orders.php';
                case 'PENDING_COD':
                case 'NEW_ONLINE_ORDER':
                case 'DELIVERY_RECEIVED':
                case 'DELIVERY_CONCERN': return (CURRENT_USER_ROLE === 'ADMIN') ? 'reports.php?report_type=activity_logs&activity_filter=sales' : 'POS.php?tab=orders';
                case 'LOGIN': return 'dashboard.php';
                default: return 'dashboard.php';
            }
        };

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

        function formatTimeAgo(dateStr) {
            const date = new Date(dateStr.replace(' ', 'T'));
            const seconds = Math.floor((new Date() - date) / 1000);
            if (seconds < 60) return 'Just now';
            const minutes = Math.floor(seconds / 60);
            if (minutes < 60) return `${minutes}m ago`;
            const hours = Math.floor(minutes / 60);
            if (hours < 24) return `${hours}h ago`;
            return `${Math.floor(hours / 24)}d ago`;
        }

        function renderList(notifications) {
            const list = document.getElementById('notif-list');
            if (!notifications || notifications.length === 0) {
                list.innerHTML = `
                <div style="padding: 40px 20px; text-align: center; color: var(--text-secondary);">
                    <i class="fas fa-check-circle" style="font-size: 30px; color: var(--status-success); opacity: 0.5; margin-bottom: 10px; display: block;"></i>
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
                    <div class="notif-date-divider" style="padding: 6px 12px; background: #1a1a1a; border-top: 1px solid rgba(255, 255, 255, 0.1); border-bottom: 1px solid rgba(255, 255, 255, 0.1); font-size: 11px; font-weight: 700; color: #ff6b6b; letter-spacing: 0.5px; display: flex; align-items: center; gap: 8px; position: sticky; top: 0; z-index: 5; box-shadow: 0 2px 5px rgba(0,0,0,0.4);">
                        <i class="far fa-calendar-alt" style="font-size: 11px; color: #ff6b6b;"></i>
                        <span>${currentGroup}</span>
                        <div style="flex: 1; height: 1px; background: rgba(255, 255, 255, 0.1);"></div>
                    </div>`;
                }

                const iconClass = getIconClass(n.Type);
                const iconColor = getIconColor(n.Type);
                const timeAgo = formatTimeAgo(n.Created_At);
                const link = getLinkForType(n.Type, n.Link);
                const isUnread = n.Is_Read == 0;
                const dataType = n.Type ? n.Type.replace(/'/g, '') : '';
                const dataLink = link ? link.replace(/'/g, '') : '';
                const msgSafe = (n.Message || '').replace(/'/g, "\\'").replace(/\n/g, ' ');

                html += `
                <div class="notif-item ${isUnread ? 'unread' : ''}" 
                     onclick="handleNotifClick(${n.Notification_ID}, '${dataLink}', '${dataType}', '${msgSafe}', this)"
                     style="padding: 10px 12px; border-bottom: 1px solid var(--border-color); cursor: pointer; transition: all 0.2s ease; display: flex; align-items: flex-start; gap: 10px; background: ${isUnread ? 'rgba(255, 255, 255, 0.08)' : 'transparent'}; border-left: 3px solid ${isUnread ? 'var(--accent-primary, #c11b17)' : 'transparent'};">
                    <div style="width: 32px; height: 32px; border-radius: 8px; background: ${iconColor}20; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                        <i class="fas ${iconClass}" style="color: ${iconColor}; font-size: 13px;"></i>
                    </div>
                    <div style="flex: 1;">
                        <p class="notif-msg" style="margin: 0; font-size: 12px; font-weight: ${isUnread ? '600' : '400'}; color: var(--text-primary); line-height: 1.35;">${n.Message}</p>
                        <span style="font-size: 10px; color: var(--text-secondary); margin-top: 3px; display: block;">${timeAgo}</span>
                    </div>
                    ${isUnread ? '<div class="notif-dot" style="width: 6px; height: 6px; background: var(--accent-primary, #c11b17); border-radius: 50%; margin-top: 4px; flex-shrink: 0;"></div>' : ''}
                </div>`;
            });

            list.innerHTML = html;
        }

        window.handleNotifClick = (id, link, type, msg, element) => {
            // Optimistically update clicked notification item to READ state immediately
            if (element && element.classList.contains('unread')) {
                element.classList.remove('unread');
                element.style.background = 'transparent';
                element.style.borderLeft = '3px solid transparent';
                const msgEl = element.querySelector('.notif-msg');
                if (msgEl) msgEl.style.fontWeight = '400';
                const dotEl = element.querySelector('.notif-dot');
                if (dotEl) dotEl.remove();

                // Optimistically decrement unread badge count
                const badge = document.getElementById('notifBadgeCount');
                if (badge) {
                    let cur = parseInt(badge.innerText, 10);
                    if (!isNaN(cur) && cur > 0) {
                        cur -= 1;
                        if (cur > 0) {
                            badge.innerText = cur > 99 ? '99+' : cur;
                        } else {
                            badge.style.display = 'none';
                        }
                    }
                }
            }

            const formData = new FormData();
            formData.append('id', id);
            fetch('mark_notif_read.php', { method: 'POST', body: formData })
                .then(() => {
                    const isSalesNotif = (
                        (type && ['NEW_ONLINE_ORDER', 'PENDING_COD', 'DELIVERY_RECEIVED', 'DELIVERY_CONCERN', 'ORDER_UPDATE', 'SALE', 'SALES', 'VOID', 'CANCELLED'].includes(type.toUpperCase())) ||
                        (link && (link.includes('sale_id=') || link.includes('POS.php') || link.includes('tab=orders') || link.includes('activity_filter=sales'))) ||
                        (msg && (msg.toLowerCase().includes('order') || msg.toLowerCase().includes('sale') || msg.toLowerCase().includes('transaction') || msg.toLowerCase().includes('cod') || msg.toLowerCase().includes('payment')))
                    );

                    // For Admin role: sales-related notifications MUST go directly to Sales Transaction Logs in reports.php
                    if (CURRENT_USER_ROLE === 'ADMIN' && isSalesNotif) {
                        window.location.href = 'reports.php?report_type=activity_logs&activity_filter=sales';
                        return;
                    }

                    // If link contains sale_id → try modal first, else redirect to POS orders tab
                    if (link && link.match && link.match(/sale_id=(\d+)/)) {
                        const saleId = link.match(/sale_id=(\d+)/)[1];
                        if (typeof openOrderDetailsWithStatusSelector === 'function') {
                            _openOrderModal(saleId);
                        } else {
                            // Not on POS page — redirect there with the sale highlighted
                            window.location.href = 'POS.php?tab=orders&highlight=' + saleId;
                        }
                        return;
                    }

                    // Navigate using the resolved link
                    if (link && link !== '#') {
                        window.location.href = link;
                    } else {
                        fetchNotifications();
                    }
                });
        };

        function _openOrderModal(saleId, defaultStatus = 'Delivery Confirmation Pending') {
            const dropdown = document.getElementById('notifDropdown');
            if (dropdown) dropdown.classList.remove('show');
            openOrderDetailsWithStatusSelector(saleId, defaultStatus);
            fetchNotifications();
        }

        window.markAllAsRead = () => {
            fetch('mark_all_read.php', { method: 'POST' })
                .then(() => fetchNotifications());
        };

        // Initial fetch
        fetchNotifications();
        // Poll every 5 seconds for near real-time updates
        setInterval(fetchNotifications, 5000);
    })();
</script>