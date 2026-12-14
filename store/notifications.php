<?php
require_once __DIR__ . '/config.php';

if (!store_is_logged_in()) {
    header('Location: login.php?return_to=notifications.php');
    exit;
}

$cust_id = $_SESSION['customer_id'];

// Trigger delivery confirmation prompt generation logic
try {
    try {
        $conn->exec("ALTER TABLE customer_orders ADD COLUMN IF NOT EXISTS Delivered_At DATETIME DEFAULT NULL");
    } catch (Exception $e) { /* Column may exist */ }

    // Backfill delivered orders missing Delivered_At timestamp
    $conn->exec("
        UPDATE customer_orders
        SET Delivered_At = DATE_SUB(NOW(), INTERVAL 48 HOUR)
        WHERE Status = 'Delivered'
          AND Delivered_At IS NULL
    ");

    // Cleanup stale delivery confirmation prompts
    $conn->exec("
        DELETE n FROM notifications n
        JOIN customer_orders o ON (
            n.Link LIKE CONCAT('%order_summary.php?id=', o.Order_ID, '%')
            OR n.Link LIKE CONCAT('%order_summary.php?trans=', o.Transaction_Number, '%')
        )
        WHERE n.Type = 'DELIVERY_CONFIRMATION'
          AND n.Target_Role = 'CUSTOMER'
          AND o.Status != 'Delivered'
    ");

    $checkStmt = $conn->prepare("
        SELECT o.Order_ID, o.Transaction_Number
        FROM customer_orders o
        WHERE o.Customer_ID = ?
          AND o.Status = 'Delivered'
          AND o.Delivered_At IS NOT NULL
          AND TIMESTAMPDIFF(HOUR, o.Delivered_At, NOW()) >= 24
          AND NOT EXISTS (
              SELECT 1 FROM notifications n
              WHERE n.User_ID = ?
                AND n.Target_Role = 'CUSTOMER'
                AND n.Type = 'DELIVERY_CONFIRMATION'
                AND n.Link LIKE CONCAT('%order_summary.php?id=', o.Order_ID, '%')
          )
        LIMIT 5
    ");
    $checkStmt->execute([$cust_id, $cust_id]);
    $pendingOrders = $checkStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($pendingOrders as $po) {
        $link = "order_summary.php?id=" . $po['Order_ID'];
        $msg = "Have you received your order #" . $po['Transaction_Number'] . "? Please let us know so we can complete your order.";
        $conn->prepare("INSERT INTO notifications (User_ID, Target_Role, Type, Message, Link, Is_Read) VALUES (?, 'CUSTOMER', 'DELIVERY_CONFIRMATION', ?, ?, 0)")
            ->execute([$cust_id, $msg, $link]);
    }
} catch (Exception $e) {
    // Silently fail
}

// Fetch all notifications for current user
$stmt = $conn->prepare("SELECT * FROM notifications WHERE (User_ID = ? OR User_ID IS NULL) AND Target_Role = 'CUSTOMER' ORDER BY Created_At DESC, Notification_ID DESC LIMIT 100");
$stmt->execute([$cust_id]);
$allNotifications = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Count unread
$unreadTotal = 0;
$orderTypes = ['ORDER_PLACED', 'ORDER_UPDATE', 'DELIVERY_CONFIRMATION', 'NEW_ONLINE_ORDER', 'DELIVERY_RECEIVED', 'DELIVERY_CONCERN'];
$promoTypes = ['PROMOTION', 'LOYALTY_REWARD', 'DISCOUNT'];
$accountTypes = ['ACCOUNT_UPDATE', 'PASSWORD_RESET', 'SECURITY'];

foreach ($allNotifications as $n) {
    if ((int) ($n['Is_Read'] ?? 0) === 0) {
        $unreadTotal++;
    }
}

require_once __DIR__ . '/includes/header.php';
?>

<style>
    .notif-page-container {
        max-width: 680px;
        margin: 0 auto;
        padding: 16px 14px 40px;
    }

    /* Page Header */
    .notif-page-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        margin-bottom: 16px;
        padding-bottom: 12px;
        border-bottom: 1px solid var(--border-color, rgba(255, 255, 255, 0.1));
    }

    .notif-page-title-wrap {
        display: flex;
        align-items: center;
        gap: 12px;
    }

    .notif-back-btn {
        width: 36px;
        height: 36px;
        border-radius: 50%;
        background: rgba(255, 255, 255, 0.05);
        border: 1px solid var(--border-light, rgba(255, 255, 255, 0.12));
        color: var(--text-primary, #fff);
        display: inline-flex;
        align-items: center;
        justify-content: center;
        text-decoration: none;
        transition: all 0.2s ease;
    }

    .notif-back-btn:hover {
        background: rgba(255, 255, 255, 0.12);
        color: var(--accent-primary, #B00020);
    }

    .notif-page-title {
        font-size: 1.25rem;
        font-weight: 800;
        color: var(--text-primary, #fff);
        margin: 0;
        letter-spacing: -0.01em;
        font-family: 'Jakarta Sans', sans-serif;
    }

    .mark-all-read-btn {
        background: rgba(176, 0, 32, 0.12);
        border: 1px solid rgba(176, 0, 32, 0.35);
        color: var(--accent-primary, #e50914);
        font-size: 0.76rem;
        font-weight: 700;
        padding: 6px 12px;
        border-radius: 20px;
        cursor: pointer;
        transition: all 0.2s ease;
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }

    .mark-all-read-btn:hover {
        background: var(--accent-primary, #B00020);
        color: #fff;
    }

    /* Filter Tabs Bar - Using Main Theme Colors */
    .notif-filter-tabs {
        display: flex;
        gap: 8px;
        overflow-x: auto;
        padding-bottom: 8px;
        margin-bottom: 16px;
        scrollbar-width: none;
    }

    .notif-filter-tabs::-webkit-scrollbar {
        display: none;
    }

    .notif-tab-btn {
        background: rgba(255, 255, 255, 0.04);
        border: 1px solid var(--border-color, rgba(255, 255, 255, 0.08));
        color: var(--text-secondary, #aaa);
        padding: 6px 14px;
        border-radius: 20px;
        font-size: 0.78rem;
        font-weight: 600;
        cursor: pointer;
        white-space: nowrap;
        transition: all 0.2s ease;
    }

    .notif-tab-btn.active {
        background: var(--accent-primary, #B00020);
        color: #fff;
        border-color: var(--accent-primary, #B00020);
    }

    /* Section Header */
    .notif-feed-section-header {
        font-size: 0.78rem;
        font-weight: 800;
        color: var(--text-muted, #888);
        text-transform: uppercase;
        letter-spacing: 0.06em;
        margin: 14px 0 10px;
        display: flex;
        justify-content: space-between;
        align-items: center;
    }

    /* Feed Notification List */
    .notif-feed-list {
        display: flex;
        flex-direction: column;
        gap: 10px;
    }

    .notif-feed-item {
        background: var(--bg-secondary, #181818);
        border: 1px solid var(--border-color, rgba(255, 255, 255, 0.08));
        border-radius: 12px;
        padding: 14px 16px;
        position: relative;
        transition: all 0.2s ease;
        cursor: pointer;
        display: flex;
        gap: 14px;
    }

    .notif-feed-item.unread {
        border-left: 3px solid var(--accent-primary, #B00020);
        background: rgba(176, 0, 32, 0.04);
    }

    .notif-feed-item:hover {
        background: rgba(255, 255, 255, 0.035);
        border-color: rgba(255, 255, 255, 0.16);
    }

    /* Standardized Brand Theme Icon Containers (No Multi-color) */
    .notif-item-icon {
        width: 40px;
        height: 40px;
        border-radius: 50%;
        background: rgba(176, 0, 32, 0.12);
        color: var(--accent-primary, #B00020);
        border: 1px solid rgba(176, 0, 32, 0.25);
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1rem;
        flex-shrink: 0;
        margin-top: 2px;
    }

    .notif-item-content {
        flex: 1;
        min-width: 0;
    }

    .notif-item-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        margin-bottom: 4px;
    }

    .notif-item-title {
        font-size: 0.88rem;
        font-weight: 700;
        color: var(--text-primary, #fff);
        margin: 0;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .notif-item-time {
        font-size: 0.7rem;
        color: var(--text-muted, #777);
        flex-shrink: 0;
    }

    .notif-item-msg {
        font-size: 0.8rem;
        color: var(--text-secondary, #ccc);
        line-height: 1.45;
        margin: 0 0 6px 0;
        word-break: break-word;
    }

    /* Unread Indicator Dot */
    .notif-unread-dot {
        width: 8px;
        height: 8px;
        border-radius: 50%;
        background: var(--accent-primary, #B00020);
        display: inline-block;
        margin-left: 6px;
    }

    /* Interactive Delivery Prompt Box */
    .delivery-prompt-box {
        margin-top: 10px;
        padding: 10px 12px;
        background: rgba(255, 255, 255, 0.04);
        border: 1px solid rgba(255, 255, 255, 0.1);
        border-radius: 8px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        flex-wrap: wrap;
    }

    .delivery-prompt-txt {
        font-size: 0.76rem;
        font-weight: 600;
        color: var(--text-primary, #fff);
    }

    .delivery-prompt-actions {
        display: flex;
        gap: 6px;
    }

    .btn-prompt-yes {
        background: var(--accent-primary, #B00020);
        color: #fff;
        border: none;
        padding: 4px 10px;
        border-radius: 6px;
        font-size: 0.74rem;
        font-weight: 700;
        cursor: pointer;
    }

    .btn-prompt-no {
        background: rgba(255, 255, 255, 0.08);
        color: var(--text-muted, #aaa);
        border: 1px solid rgba(255, 255, 255, 0.15);
        padding: 4px 10px;
        border-radius: 6px;
        font-size: 0.74rem;
        font-weight: 700;
        cursor: pointer;
    }

    /* Empty State */
    .notif-empty-card {
        background: var(--bg-secondary, #181818);
        border: 1px dashed var(--border-color, rgba(255, 255, 255, 0.12));
        border-radius: 12px;
        padding: 45px 20px;
        text-align: center;
        color: var(--text-muted, #777);
    }

    .notif-empty-card i {
        font-size: 2.5rem;
        margin-bottom: 12px;
        opacity: 0.35;
        color: var(--text-muted, #777);
    }

    .notif-empty-card h3 {
        margin: 0 0 6px 0;
        font-size: 1.05rem;
        color: var(--text-primary, #fff);
    }

    .notif-empty-card p {
        margin: 0;
        font-size: 0.82rem;
    }
</style>

<div class="store-content notif-page-container">
    <!-- Page Header -->
    <div class="notif-page-header">
        <div class="notif-page-title-wrap">
            <h1 class="notif-page-title">Notifications</h1>
        </div>
        <?php if ($unreadTotal > 0): ?>
            <button class="mark-all-read-btn" onclick="pageMarkAllAsRead(event)">
                <i class="fas fa-check-double"></i> Mark All as Read
            </button>
        <?php endif; ?>
    </div>

    <!-- Filter Tabs -->
    <div class="notif-filter-tabs">
        <button class="notif-tab-btn active" data-filter="all" onclick="setNotifFilter('all', this)">
            All (<?= count($allNotifications) ?>)
        </button>
        <button class="notif-tab-btn" data-filter="order" onclick="setNotifFilter('order', this)">
            Orders
        </button>
        <button class="notif-tab-btn" data-filter="promo" onclick="setNotifFilter('promo', this)">
            Promos
        </button>
        <button class="notif-tab-btn" data-filter="unread" onclick="setNotifFilter('unread', this)">
            Unread (<?= $unreadTotal ?>)
        </button>
    </div>

    <!-- Feed Section Header -->
    <div class="notif-feed-section-header">
        <span id="notifFeedTitle">All Notifications</span>
        <span style="font-size:0.7rem; font-weight:600; text-transform:none;" id="notifFeedCount">
            <?= count($allNotifications) ?> items
        </span>
    </div>

    <!-- Feed List -->
    <div class="notif-feed-list" id="notifFeedList">
        <?php if (empty($allNotifications)): ?>
            <div class="notif-empty-card">
                <i class="far fa-bell-slash"></i>
                <h3>No Notifications Yet</h3>
                <p>You have no notifications right now. Order updates and promos will appear here.</p>
            </div>
        <?php else: ?>
            <?php foreach ($allNotifications as $n):
                $isRead = (int) ($n['Is_Read'] ?? 0);
                $type = strtoupper($n['Type'] ?? '');
                $link = htmlspecialchars($n['Link'] ?? '#');

                // Categorize for filtering
                $catGroup = 'system';
                if (in_array($type, $orderTypes))
                    $catGroup = 'order';
                elseif (in_array($type, $promoTypes))
                    $catGroup = 'promo';
                elseif (in_array($type, $accountTypes))
                    $catGroup = 'account';

                // Icon selection (Brand Main Theme Colors Only)
                $iconClass = 'fas fa-bell';
                $titleText = 'System Notification';

                if ($type === 'DELIVERY_CONFIRMATION') {
                    $iconClass = 'fas fa-shipping-fast';
                    $titleText = 'Delivery Confirmation';
                } elseif (in_array($type, ['ORDER_PLACED', 'ORDER_UPDATE', 'NEW_ONLINE_ORDER'])) {
                    $iconClass = 'fas fa-box-open';
                    $titleText = 'Order Update';
                } elseif (in_array($type, ['DELIVERY_RECEIVED'])) {
                    $iconClass = 'fas fa-check-circle';
                    $titleText = 'Order Received';
                } elseif (in_array($type, $promoTypes)) {
                    $iconClass = 'fas fa-tags';
                    $titleText = 'Promotion & Reward';
                } elseif (in_array($type, $accountTypes)) {
                    $iconClass = 'fas fa-user-shield';
                    $titleText = 'Account Alert';
                }

                $timeAgo = date('M d, Y h:i A', strtotime($n['Created_At']));
                ?>

                <div class="notif-feed-item <?= $isRead ? '' : 'unread' ?>" data-category="<?= $catGroup ?>"
                    data-unread="<?= $isRead ? '0' : '1' ?>" data-id="<?= (int) $n['Notification_ID'] ?>"
                    data-link="<?= $link ?>" onclick="handleNotifClick(event, this)">

                    <div class="notif-item-icon">
                        <i class="<?= $iconClass ?>"></i>
                    </div>

                    <div class="notif-item-content">
                        <div class="notif-item-header">
                            <h4 class="notif-item-title">
                                <?= htmlspecialchars($titleText) ?>
                                <?php if (!$isRead): ?>
                                    <span class="notif-unread-dot"></span>
                                <?php endif; ?>
                            </h4>
                            <span class="notif-item-time">
                                <?= $timeAgo ?>
                            </span>
                        </div>

                        <p class="notif-item-msg">
                            <?= htmlspecialchars($n['Message']) ?>
                        </p>

                        <?php if ($type === 'DELIVERY_CONFIRMATION'):
                            preg_match('/id=(\d+)/', $n['Link'], $m);
                            $orderId = $m[1] ?? 0;
                            ?>
                            <div class="delivery-prompt-box" onclick="event.stopPropagation()">
                                <span class="delivery-prompt-txt"><i class="fas fa-question-circle"
                                        style="color:var(--accent-primary);"></i> Did you receive this package?</span>
                                <div class="delivery-prompt-actions">
                                    <button class="btn-prompt-yes"
                                        onclick="respondDelivery(event, <?= (int) $orderId ?>, 'received', <?= (int) $n['Notification_ID'] ?>)">
                                        <i class="fas fa-check"></i> Yes
                                    </button>
                                    <button class="btn-prompt-no"
                                        onclick="respondDelivery(event, <?= (int) $orderId ?>, 'concern', <?= (int) $n['Notification_ID'] ?>)">
                                        <i class="fas fa-times"></i> Issue
                                    </button>
                                </div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<script>
    function setNotifFilter(filter, btn) {
        document.querySelectorAll('.notif-tab-btn').forEach(b => b.classList.remove('active'));
        if (btn) btn.classList.add('active');

        const items = document.querySelectorAll('.notif-feed-item');
        let visibleCount = 0;

        items.forEach(item => {
            const cat = item.getAttribute('data-category');
            const isUnread = item.getAttribute('data-unread') === '1';

            let show = false;
            if (filter === 'all') show = true;
            else if (filter === 'unread') show = isUnread;
            else show = (cat === filter);

            item.style.display = show ? 'flex' : 'none';
            if (show) visibleCount++;
        });

        const titleEl = document.getElementById('notifFeedTitle');
        const countEl = document.getElementById('notifFeedCount');

        const filterNames = {
            'all': 'All Notifications',
            'order': 'Order Updates',
            'promo': 'Promotions & Rewards',
            'account': 'Account & Security',
            'system': 'System Updates',
            'unread': 'Unread Notifications'
        };

        if (titleEl) titleEl.textContent = filterNames[filter] || 'Notifications';
        if (countEl) countEl.textContent = visibleCount + ' items';
    }

    function handleNotifClick(e, element) {
        if (e.target.closest('.delivery-prompt-box')) return;

        const id = element.getAttribute('data-id');
        const link = element.getAttribute('data-link');

        if (id) {
            const formData = new FormData();
            formData.append('id', id);
            fetch('mark_notif_read.php', { method: 'POST', body: formData })
                .then(() => {
                    localStorage.setItem('kos_customer_notifications_refresh', Date.now());
                }).catch(() => { });
        }

        if (link && link !== '#') {
            window.location.href = link;
        }
    }

    function pageMarkAllAsRead(e) {
        e.preventDefault();
        fetch('mark_all_read.php', { method: 'POST' })
            .then(() => {
                document.querySelectorAll('.notif-feed-item.unread').forEach(item => {
                    item.classList.remove('unread');
                    item.setAttribute('data-unread', '0');
                    const dot = item.querySelector('.notif-unread-dot');
                    if (dot) dot.remove();
                });
                const markBtn = document.querySelector('.mark-all-read-btn');
                if (markBtn) markBtn.remove();
                localStorage.setItem('kos_customer_notifications_refresh', Date.now());
            });
    }

    function respondDelivery(e, orderId, responseType, notifId) {
        e.preventDefault();
        e.stopPropagation();

        if (!orderId) return;

        const formData = new FormData();
        formData.append('order_id', orderId);
        formData.append('response', responseType);

        fetch('confirm_delivery_response.php', {
            method: 'POST',
            body: formData
        }).then(res => res.json())
          .then(data => {
              if (data.success) {
                  alert(data.message || 'Thank you for your feedback!');
                  window.location.href = 'order_summary.php?id=' + orderId;
              } else {
                  alert(data.error || 'Unable to update order delivery status.');
              }
          }).catch(err => {
              alert('Network error. Please try again.');
          });
    }
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>