<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/header.php';

if (!store_is_logged_in()) {
  header('Location: login.php?return_to=dashboard.php');
  exit;
}
$cust = $_SESSION['customer_id'];
require_once dirname(__DIR__) . '/includes/loyalty_helper.php';
$loyalty = getCustomerLoyalty($cust, $conn);

$stmt = $conn->prepare("SELECT * FROM customer WHERE Customer_ID = ?");
$stmt->execute([$cust]);
$customer = $stmt->fetch(PDO::FETCH_ASSOC);
$customerName = is_array($customer)
  ? trim($customer['Full_Name'] ?: (($customer['First_Name'] ?? '') . ' ' . ($customer['Last_Name'] ?? '')))
  : '';
$customerName = $customerName ?: 'there';

// Fetch default customer address from the new customer_addresses table
$addrStmt = $conn->prepare("SELECT Full_Address FROM customer_addresses WHERE Customer_ID = ? AND Is_Default = 1 LIMIT 1");
$addrStmt->execute([$cust]);
$customerAddress = $addrStmt->fetchColumn();

// Fallback to the latest address if no default is explicitly marked
if (!$customerAddress) {
  $addrStmt = $conn->prepare("SELECT Full_Address FROM customer_addresses WHERE Customer_ID = ? ORDER BY Created_At DESC LIMIT 1");
  $addrStmt->execute([$cust]);
  $customerAddress = $addrStmt->fetchColumn();
}

// Fallback to the legacy customer.Address column if address book is empty
if (!$customerAddress && is_array($customer) && !empty($customer['Address'])) {
  $customerAddress = $customer['Address'];
}

// Count orders
$orderCount = $conn->prepare("SELECT COUNT(*) FROM customer_orders WHERE Customer_ID = ?");
$orderCount->execute([$cust]);
$numOrders = (int) $orderCount->fetchColumn();

// Custom Status counts
$pendingStmt = $conn->prepare("SELECT COUNT(*) FROM customer_orders WHERE Customer_ID = ? AND Status IN ('Pending Payment', 'Payment Verified', 'Preparing Order')");
$pendingStmt->execute([$cust]);
$pendingOrders = (int) $pendingStmt->fetchColumn();

$toShipStmt = $conn->prepare("SELECT COUNT(*) FROM customer_orders WHERE Customer_ID = ? AND Status IN ('Ready for Pickup', 'To Ship')");
$toShipStmt->execute([$cust]);
$toShipOrders = (int) $toShipStmt->fetchColumn();

$completedStmt = $conn->prepare("SELECT COUNT(*) FROM customer_orders WHERE Customer_ID = ? AND Status = 'Completed'");
$completedStmt->execute([$cust]);
$completedOrders = (int) $completedStmt->fetchColumn();

$cancelledStmt = $conn->prepare("SELECT COUNT(*) FROM customer_orders WHERE Customer_ID = ? AND Status IN ('Payment Rejected', 'Cancelled')");
$cancelledStmt->execute([$cust]);
$cancelledOrders = (int) $cancelledStmt->fetchColumn();
// Fetch recent orders preview with the matching sales transaction number
$recentOrdersStmt = $conn->prepare("SELECT o.*, s.Transaction_Number AS Sales_Transaction_Number
  FROM customer_orders o
  LEFT JOIN sales s ON s.Transaction_Number = o.Transaction_Number
  WHERE o.Customer_ID = ? ORDER BY o.Created_At DESC LIMIT 3");
$recentOrdersStmt->execute([$cust]);
$recentOrders = $recentOrdersStmt->fetchAll(PDO::FETCH_ASSOC);

// Calculate Avatar Initials
$words = explode(" ", $customerName);
$initials = "";
foreach ($words as $w) {
  $initials .= strtoupper(substr($w, 0, 1));
}
$initials = substr($initials, 0, 2);
if (empty($initials)) {
  $initials = "U";
}
?>

<div class="store-content" style="max-width: 1050px; margin: 0 auto; padding: 20px 16px;">
  <div class="store-section-header" style="margin-bottom: 10px;">
    <h2>Account Dashboard</h2>
    <div class="store-section-line"></div>
  </div>

  <div class="profile-grid-container">
    <!-- Left: Profile Sidebar -->
    <div class="profile-sidebar-card">
      <div class="profile-avatar-circle"><?= htmlspecialchars($initials) ?></div>
      <div class="profile-name"><?= htmlspecialchars($customerName) ?></div>
      <div class="profile-username">@<?= htmlspecialchars($customer['Username'] ?? 'member') ?></div>

      <div
        style="margin-top: 15px; display: inline-flex; align-items: center; gap: 8px; padding: 6px 12px; background: <?= $loyalty['badge_color'] ?>20; border: 1px solid <?= $loyalty['badge_color'] ?>40; border-radius: 20px; color: <?= $loyalty['badge_color'] ?>;">
        <i class="fas <?= $loyalty['badge_icon'] ?>"></i>
        <span style="font-size: 0.85rem; font-weight: 700;"><?= $loyalty['badge'] ?> &bull;
          <?= number_format($loyalty['points']) ?> Pts</span>
      </div>

      <div class="profile-id-badge"
        style="font-size:0.75rem; background:rgba(0,0,0,0.2); color:var(--text-secondary); padding:4px 10px; border-radius:12px; margin-top:12px; display:inline-block; font-weight:700; border:1px solid var(--border-color);">
        Customer ID: <?= htmlspecialchars(store_get_customer_display_id($conn, $cust)) ?>
      </div>

      <div class="profile-meta-info">
        <div class="profile-meta-item">
          <i class="fas fa-envelope"></i>
          <span><?= htmlspecialchars($customer['Email'] ?? '') ?></span>
        </div>
        <div class="profile-meta-item">
          <i class="fas fa-calendar-alt"></i>
          <span>Member since <?= date('M Y', strtotime($customer['Created_At'] ?? 'now')) ?></span>
        </div>
        <?php if (!empty($customerAddress)): ?>
          <div class="profile-meta-item">
            <i class="fas fa-map-marker-alt"></i>
            <span><?= htmlspecialchars($customerAddress) ?></span>
          </div>
        <?php endif; ?>
      </div>

      <div style="margin-top: 24px;">
        <a class="btn" href="profile.php"
          style="width: 100%; display: inline-flex; justify-content: center; align-items: center; gap: 8px;"><i
            class="fas fa-user-edit"></i> Edit Profile</a>
      </div>
    </div>

    <!-- Right: Account Overview -->
    <div class="profile-main-content">
      <!-- Info Cards Row -->
      <div class="profile-stats-row">
        <div class="profile-stat-box">
          <div class="profile-stat-icon" style="color: #F59E0B; background: rgba(245, 158, 11, 0.1);">
            <i class="fas fa-hourglass-half"></i>
          </div>
          <div class="profile-stat-info">
            <div class="stat-num"><?= $pendingOrders ?></div>
            <div class="stat-lbl">Pending Orders</div>
          </div>
        </div>

        <div class="profile-stat-box">
          <div class="profile-stat-icon" style="color: #3b82f6; background: rgba(59, 130, 246, 0.1);">
            <i class="fas fa-truck"></i>
          </div>
          <div class="profile-stat-info">
            <div class="stat-num"><?= $toShipOrders ?></div>
            <div class="stat-lbl">To Ship</div>
          </div>
        </div>

        <div class="profile-stat-box">
          <div class="profile-stat-icon" style="color: #10B981; background: rgba(16, 185, 129, 0.1);">
            <i class="fas fa-check-circle"></i>
          </div>
          <div class="profile-stat-info">
            <div class="stat-num"><?= $completedOrders ?></div>
            <div class="stat-lbl">Completed Orders</div>
          </div>
        </div>

        <div class="profile-stat-box">
          <div class="profile-stat-icon" style="color: #EF4444; background: rgba(239, 68, 68, 0.1);">
            <i class="fas fa-times-circle"></i>
          </div>
          <div class="profile-stat-info">
            <div class="stat-num"><?= $cancelledOrders ?></div>
            <div class="stat-lbl">Cancelled Orders</div>
          </div>
        </div>
      </div>

      <!-- Profile Details Card -->
      <div class="profile-card-premium">
        <h3><i class="fas fa-address-card"></i> Personal Information</h3>
        <div class="profile-info-grid">
          <div class="profile-info-field">
            <label>Full Name</label>
            <div class="field-val"><?= htmlspecialchars($customerName) ?></div>
          </div>
          <div class="profile-info-field">
            <label>Username</label>
            <div class="field-val"><?= htmlspecialchars($customer['Username'] ?? '') ?></div>
          </div>
          <div class="profile-info-field" style="grid-column: span 2;">
            <label>Email Address</label>
            <div class="field-val"><?= htmlspecialchars($customer['Email'] ?? '') ?></div>
          </div>
          <div class="profile-info-field" style="grid-column: span 2;">
            <label>Default Shipping Address</label>
            <div class="field-val"
              style="font-weight: 500; color: <?= empty($customerAddress) ? 'var(--text-muted)' : 'var(--text-primary)' ?>;">
              <?= !empty($customerAddress) ? nl2br(htmlspecialchars($customerAddress)) : 'No shipping address set yet. Tap Edit Profile to set one.' ?>
            </div>
          </div>
        </div>
      </div>

      <!-- Recent Orders Summary Card -->
      <div class="profile-card-premium">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px;">
          <h3 style="margin: 0;"><i class="fas fa-history"></i> Recent Orders</h3>
          <?php if ($numOrders > 0): ?>
            <a href="orders.php"
              style="color: var(--accent-primary); font-size: 0.85rem; font-weight: 700; text-decoration: none;">View All
              Orders <i class="fas fa-arrow-right"></i></a>
          <?php endif; ?>
        </div>

        <?php if (empty($recentOrders)): ?>
          <div class="empty-state" style="padding: 20px 0;">
            <i class="fas fa-box-open" style="font-size: 2rem;"></i>
            <p>You haven't placed any orders yet.</p>
          </div>
        <?php else: ?>
          <table class="cart-table" style="font-size: 0.9rem;">
            <thead>
              <tr>
                <th>Transaction Number</th>
                <th>Total</th>
                <th>Status</th>
                <th>Date</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($recentOrders as $o):
                $statusClass = strtolower($o['Status']);
                ?>
                <tr>
                  <td style="font-weight:700;"><?= htmlspecialchars($o['Sales_Transaction_Number'] ?: $o['Transaction_Number'] ?: 'N/A') ?></td>
                  <td style="font-weight:600;">₱<?= number_format($o['Total_Amount'], 2) ?></td>
                  <td><span class="status-badge <?= $statusClass ?>"><?= htmlspecialchars($o['Status']) ?></span></td>
                  <td style="color:var(--text-muted); font-size:0.83rem;">
                    <?= date('M d, Y', strtotime($o['Created_At'])) ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    </div>
  </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>