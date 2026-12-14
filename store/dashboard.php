<?php
require_once __DIR__ . '/config.php';

if (!store_is_logged_in()) {
  header('Location: login.php?return_to=dashboard.php');
  exit;
}
store_no_cache_headers();

// ── AJAX (JSON): customer account deletion ─────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_account') {
  if (!store_is_logged_in()) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Not authenticated.']);
    exit;
  }
  store_require_csrf_json();
  header('Content-Type: application/json');

  $custId = (int) $_SESSION['customer_id'];
  $res = ['success' => false, 'message' => ''];

  // Spam-safety: throttle consecutive deletion attempts server-side so rapid
  // double clicks / retries cannot hammer password verification or the DB.
  $now = microtime(true);
  if (($now - (float) ($_SESSION['delete_account_last'] ?? 0)) < 2.0) {
    http_response_code(429);
    $res['message'] = 'Please wait a moment before trying again.';
    echo json_encode($res);
    exit;
  }
  $_SESSION['delete_account_last'] = $now;

  $password = (string) ($_POST['password'] ?? '');

  if ($password === '') {
    $res['message'] = 'Please enter your password to confirm.';
    echo json_encode($res);
    exit;
  }

  $rowStmt = $conn->prepare("SELECT Customer_ID, Password_Hash, Username, Email FROM customer WHERE Customer_ID = ? LIMIT 1");
  $rowStmt->execute([$custId]);
  $custRow = $rowStmt->fetch(PDO::FETCH_ASSOC);

  if (!$custRow) {
    $res['message'] = 'Account not found. Please try again later.';
    echo json_encode($res);
    exit;
  }

  if (empty($custRow['Password_Hash']) || !password_verify($password, $custRow['Password_Hash'])) {
    $res['message'] = 'Incorrect password. Please try again.';
    echo json_encode($res);
    exit;
  }

  // Final order statuses that no longer block account deletion. Every other
  // (active/pending) status blocks deletion, so new statuses are safe by default.
  $finalStatuses = ['DELIVERED', 'COMPLETED', 'CANCELLED', 'VOIDED', 'PAYMENT REJECTED'];
  $ph = implode(',', array_fill(0, count($finalStatuses), '?'));

  $checkOrders = $conn->prepare("SELECT COUNT(*) FROM customer_orders WHERE Customer_ID = ? AND UPPER(COALESCE(Status, '')) NOT IN ($ph)");
  $checkOrders->execute(array_merge([$custId], $finalStatuses));
  $activeOrders = (int) $checkOrders->fetchColumn();

  // Online orders mirror into the sales table used by the admin/POS side.
  if ($activeOrders === 0) {
    try {
      $checkSales = $conn->prepare("SELECT COUNT(*) FROM sales WHERE Customer_ID = ? AND UPPER(COALESCE(Status, '')) NOT IN ($ph)");
      $checkSales->execute(array_merge([$custId], $finalStatuses));
      $activeOrders += (int) $checkSales->fetchColumn();
    } catch (Exception $e) {
      // Ignore if the sales table/column does not exist in this deployment.
    }
  }

  if ($activeOrders > 0) {
    $res['message'] = 'You still have active orders (payment verification, shipping, or delivery in progress). Please wait until all your orders are completed or cancelled before deleting your account.';
    echo json_encode($res);
    exit;
  }

  // ── Anonymize / soft-delete the account while preserving business records ──
  try {
    $conn->beginTransaction();

    $oldEmail = strtolower(trim((string) ($custRow['Email'] ?? '')));

    // Unique, non-identifying credentials so the UNIQUE constraint on
    // Username/Email parties is preserved but the account can no longer log in.
    $newUsername = 'deleted_' . $custId . '_' . substr(bin2hex(random_bytes(4)), 0, 8);
    $newEmail = $newUsername . '@deleted.invalid';
    $newHash = password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT);

    // Optional cleanups first (a missing table must not block account deletion).
    try {
      $conn->prepare("DELETE FROM customer_cart WHERE Customer_ID = ?")->execute([$custId]);
    } catch (Exception $e) {
    }
    try {
      $conn->prepare("DELETE FROM customer_addresses WHERE Customer_ID = ?")->execute([$custId]);
    } catch (Exception $e) {
    }
    try {
      $conn->prepare("UPDATE product_reviews SET Customer_ID = NULL WHERE Customer_ID = ?")->execute([$custId]);
    } catch (Exception $e) {
    }
    try {
      if ($oldEmail !== '') {
        $conn->prepare("UPDATE store_otp SET used = 1 WHERE email = ?")->execute([$oldEmail]);
      }
    } catch (Exception $e) {
    }

    // Core anonymization of the account record.
    $anonymize = $conn->prepare("
      UPDATE customer SET
        First_Name = 'Deleted',
        Last_Name = 'User',
        Full_Name = 'Deleted User',
        Username = ?,
        Email = ?,
        Password_Hash = ?,
        Is_Verified = 0,
        Gender = NULL,
        FB_Name = NULL,
        Contact_Number = NULL,
        Address = NULL,
        Delivery_Address = NULL,
        Address_Street = NULL,
        Address_Barangay = NULL,
        Address_City = NULL,
        Address_Province = NULL,
        Address_Postal = NULL,
        FB_Link = NULL
      WHERE Customer_ID = ?
    ");
    $anonymize->execute([$newUsername, $newEmail, $newHash, $custId]);

    $conn->commit();
  } catch (Exception $e) {
    if ($conn->inTransaction()) {
      $conn->rollBack();
    }
    $res['message'] = 'Could not delete your account. Please try again later.';
    echo json_encode($res);
    exit;
  }

  // Expire the current session so the deleted account can no longer be used.
  $_SESSION = [];
  if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
  }
  session_destroy();

  $res['success'] = true;
  $res['message'] = 'Your account has been deleted. Thank you for shopping with us.';
  $res['redirect'] = 'index.php';
  echo json_encode($res);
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

// Fetch all customer addresses for the address dropdown
$allAddrStmt = $conn->prepare("SELECT * FROM customer_addresses WHERE Customer_ID = ? ORDER BY Is_Default DESC, Created_At DESC");
$allAddrStmt->execute([$cust]);
$customerAddresses = $allAddrStmt->fetchAll(PDO::FETCH_ASSOC);

// If no addresses in customer_addresses, fallback to legacy Address column
if (empty($customerAddresses) && is_array($customer) && !empty($customer['Address'])) {
  $customerAddresses = [[
    'Address_ID' => 0,
    'Full_Address' => $customer['Address'],
    'Is_Default' => 1,
    'Label' => 'Default Address'
  ]];
}

// Count orders
$orderCount = $conn->prepare("SELECT COUNT(*) FROM customer_orders WHERE Customer_ID = ?");
$orderCount->execute([$cust]);
$numOrders = (int) $orderCount->fetchColumn();

// Custom Status counts
$pendingOrders = 0;
$toShipOrders = 0;
$completedOrders = 0;
$cancelledOrders = 0;

try {
  $statusCountStmt = $conn->prepare("SELECT Status, COUNT(*) AS Total FROM customer_orders WHERE Customer_ID = ? GROUP BY Status");
  $statusCountStmt->execute([(int) $cust]);
  foreach ($statusCountStmt->fetchAll(PDO::FETCH_ASSOC) as $statusRow) {
    $statusUp = strtoupper(trim((string) ($statusRow['Status'] ?? '')));
    $statusTotal = (int) $statusRow['Total'];

    switch ($statusUp) {
      case 'PAYMENT VERIFICATION':
      case 'RE-UPLOAD PROOF OF PAYMENT':
        $pendingOrders += $statusTotal;
        break;

      case 'PAYMENT VERIFIED':
      case 'PREPARING ORDER':
      case 'PREPARING TO SHIP':
      case 'RIDER ASSIGNED':
      case 'SHIPPED':
      case 'OUT FOR DELIVERY':
      case 'DELIVERY CONFIRMATION':
      case 'DELIVERY CONFIRMATION PENDING':
      case 'DELIVERY CONCERN':
      case 'DELIVERY ISSUE':
        $toShipOrders += $statusTotal;
        break;

      case 'COMPLETED':
      case 'DELIVERED':
        $completedOrders += $statusTotal;
        break;

      case 'CANCELLED':
      case 'VOIDED':
      case 'PAYMENT REJECTED':
        $cancelledOrders += $statusTotal;
        break;
    }
  }
} catch (Exception $e) {
  error_log('dashboard.php: order status counts failed for customer ' . ((int) $cust) . ' - ' . $e->getMessage());
}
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

require_once __DIR__ . '/includes/header.php';
?>

<div class="store-content">
  <style>
    /* Clean Luxury Monochrome & Red Dashboard */
    .dashboard-wrap {
      max-width: 960px;
      margin: 0 auto;
      padding: 10px 0 40px;
    }

    /* Open Containerless Profile & Details */
    .dash-profile-section {
      width: 100%;
      margin-bottom: 24px;
    }

    .dash-profile-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 18px;
      flex-wrap: wrap;
      margin-bottom: 20px;
    }

    .dash-hero-left {
      display: flex;
      align-items: center;
      gap: 16px;
      min-width: 0;
      flex: 1;
    }

    .dash-avatar-circle {
      width: 62px;
      height: 62px;
      font-size: 1.35rem;
      font-weight: 800;
      border-radius: 50%;
      background: linear-gradient(135deg, var(--accent-primary, #B00020) 0%, #68000f 100%);
      color: #fff;
      display: flex;
      justify-content: center;
      align-items: center;
      border: 2px solid rgba(255, 255, 255, 0.15);
      flex-shrink: 0;
      box-shadow: 0 4px 14px rgba(176, 0, 32, 0.35);
    }

    .dash-hero-info {
      min-width: 0;
      flex: 1;
    }

    .dash-hero-name {
      font-size: 1.25rem;
      font-weight: 800;
      color: #ffffff;
      line-height: 1.25;
      margin-bottom: 2px;
      word-break: break-word;
    }

    .dash-hero-username {
      font-size: 0.8rem;
      color: var(--accent-primary, #B00020);
      font-weight: 700;
      margin-bottom: 6px;
    }

    .dash-hero-badges {
      display: flex;
      flex-wrap: wrap;
      gap: 6px;
      align-items: center;
    }

    .dash-badge-pill {
      display: inline-flex;
      align-items: center;
      gap: 5px;
      padding: 3px 10px;
      border-radius: 14px;
      font-size: 0.72rem;
      font-weight: 700;
      letter-spacing: 0.02em;
    }

    .dash-badge-loyalty {
      background: rgba(176, 0, 32, 0.15);
      border: 1px solid rgba(176, 0, 32, 0.35);
      color: #ffffff;
    }

    .dash-badge-id {
      background: #1c1c1c;
      border: 1px solid rgba(255, 255, 255, 0.1);
      color: #d4d4d8;
    }

    .dash-hero-actions {
      display: flex;
      align-items: center;
      gap: 10px;
      flex-wrap: wrap;
    }

    .dash-btn-primary {
      padding: 9px 20px;
      font-size: 0.8rem;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.04em;
      border-radius: 20px;
      background: var(--accent-gradient, linear-gradient(135deg, #B00020 0%, #800015 100%));
      color: #fff;
      border: none;
      display: inline-flex;
      align-items: center;
      gap: 8px;
      cursor: pointer;
      text-decoration: none;
      transition: background 0.2s ease;
      box-shadow: 0 4px 14px rgba(176, 0, 32, 0.35);
    }

    .dash-btn-primary:hover {
      background: var(--accent-hover, #D90429);
      color: #fff;
    }

    .dgr-delete-btn {
      padding: 8px 16px;
      font-size: 0.75rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.04em;
      border-radius: 20px;
      background: #181818;
      color: #a1a1aa;
      border: 1px solid rgba(255, 255, 255, 0.14);
      cursor: pointer;
      transition: all 0.2s ease;
    }

    .dgr-delete-btn:hover {
      background: rgba(176, 0, 32, 0.15);
      border-color: rgba(176, 0, 32, 0.4);
      color: #ff6b6b;
    }

    /* Subtle Dividers */
    .dash-section-divider {
      height: 1px;
      background: rgba(255, 255, 255, 0.1);
      margin: 26px 0;
      width: 100%;
    }

    /* Personal Details Section (No Outer Card, Clean & Open) */
    .dash-personal-section {
      width: 100%;
      margin-top: 14px;
    }

    .dash-section-title {
      font-size: 0.9rem;
      font-weight: 800;
      letter-spacing: 0.06em;
      text-transform: uppercase;
      color: #ffffff;
      margin-bottom: 14px;
    }

    .dash-details-grid {
      display: grid;
      grid-template-columns: repeat(2, 1fr);
      gap: 16px 28px;
    }

    .dash-detail-item {
      display: flex;
      flex-direction: column;
      gap: 4px;
    }

    .dash-detail-full {
      grid-column: 1 / -1;
    }

    .dash-detail-lbl {
      font-size: 0.72rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.05em;
      color: #a1a1aa;
    }

    .dash-detail-val {
      font-size: 0.9rem;
      font-weight: 700;
      color: #ffffff;
      word-break: break-word;
    }

    .dash-addr-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 10px;
      margin-bottom: 6px;
      flex-wrap: wrap;
    }

    .dash-addr-dropdown-wrap {
      position: relative;
      display: inline-flex;
      align-items: center;
      background: #1e1e1e;
      border: 1px solid rgba(255, 255, 255, 0.14);
      border-radius: 16px;
      padding: 0;
      transition: all 0.2s ease;
      max-width: 100%;
    }

    .dash-addr-dropdown-wrap:hover,
    .dash-addr-dropdown-wrap:focus-within {
      border-color: var(--accent-primary, #B00020);
      box-shadow: 0 0 0 2px rgba(176, 0, 32, 0.25);
    }

    .dash-addr-select {
      appearance: none;
      -webkit-appearance: none;
      -moz-appearance: none;
      background: transparent !important;
      border: none !important;
      outline: none !important;
      font-size: 0.72rem;
      font-weight: 700;
      color: #ffffff !important;
      font-family: inherit;
      cursor: pointer;
      padding: 3px 26px 3px 10px !important;
      margin: 0 !important;
      box-shadow: none !important;
      line-height: normal;
      box-sizing: border-box;
      max-width: 260px;
      text-overflow: ellipsis;
      white-space: nowrap;
      overflow: hidden;
    }

    .dash-addr-select option {
      background: #1e1e1e;
      color: #ffffff;
      font-size: 0.78rem;
      font-weight: 600;
    }

    .dash-addr-chevron {
      position: absolute;
      right: 7px;
      top: 50%;
      transform: translateY(-50%);
      pointer-events: none;
      color: #a1a1aa;
      display: inline-flex;
    }

    .dash-addr-pill {
      background: rgba(255, 255, 255, 0.04);
      border: 1px solid rgba(255, 255, 255, 0.09);
      border-radius: 8px;
      padding: 9px 14px;
      font-size: 0.85rem;
      font-weight: 600;
      color: #f4f4f5;
      line-height: 1.4;
      word-break: break-word;
      white-space: normal;
    }

    /* Side-by-Side Order Stat Icons in a Single Row (Circular Notification Badge on Top of Icons) */
    .dash-stats-row {
      display: grid;
      grid-template-columns: repeat(4, 1fr);
      gap: 12px;
      margin: 20px 0;
    }

    .dash-stat-item {
      display: flex;
      flex-direction: column;
      align-items: center;
      text-align: center;
      padding: 4px;
    }

    .dash-stat-icon-wrap {
      position: relative;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      margin-bottom: 8px;
    }

    .dash-stat-circle {
      width: 48px;
      height: 48px;
      border-radius: 50%;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 1.15rem;
      transition: all 0.2s ease;
    }

    .dash-stat-badge {
      position: absolute;
      top: -5px;
      right: -4px;
      background: var(--accent-primary, #B00020);
      color: #ffffff;
      font-size: 0.72rem;
      font-weight: 800;
      min-width: 20px;
      height: 20px;
      border-radius: 10px;
      border: 2px solid #0f0f0f;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      padding: 0 5px;
      line-height: 1;
      box-sizing: border-box;
      box-shadow: 0 2px 8px rgba(0, 0, 0, 0.6);
      z-index: 2;
    }

    .stat-circle-pending {
      background: rgba(255, 255, 255, 0.06);
      color: #d4d4d8;
      border: 1px solid rgba(255, 255, 255, 0.12);
    }

    .stat-circle-toship {
      background: rgba(176, 0, 32, 0.14);
      color: #ffffff;
      border: 1px solid rgba(176, 0, 32, 0.32);
    }

    .stat-circle-completed {
      background: rgba(255, 255, 255, 0.09);
      color: #ffffff;
      border: 1px solid rgba(255, 255, 255, 0.18);
    }

    .stat-circle-cancelled {
      background: rgba(176, 0, 32, 0.09);
      color: #ff6b6b;
      border: 1px solid rgba(176, 0, 32, 0.25);
    }

    .dash-stat-lbl {
      font-size: 0.72rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.04em;
      color: #a1a1aa;
      white-space: nowrap;
    }

    /* Open Clean Recent Orders Section (No Container/Card Border) */
    .dash-recent-orders-wrap {
      margin-top: 10px;
      width: 100%;
    }

    .dash-recent-orders-header {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 16px;
      padding-bottom: 10px;
      border-bottom: 1px solid rgba(255, 255, 255, 0.1);
    }

    .dash-recent-orders-title {
      font-size: 0.95rem;
      font-weight: 800;
      letter-spacing: 0.05em;
      text-transform: uppercase;
      color: #ffffff;
      margin: 0;
    }

    .dash-view-all-link {
      color: var(--accent-primary, #B00020);
      font-size: 0.75rem;
      font-weight: 700;
      text-decoration: none;
      text-transform: uppercase;
      letter-spacing: 0.04em;
      display: inline-flex;
      align-items: center;
      gap: 5px;
      transition: color 0.2s ease;
    }

    .dash-view-all-link:hover {
      color: var(--accent-hover, #D90429);
    }

    .dash-open-table {
      width: 100%;
      border-collapse: collapse;
      font-size: 0.84rem;
    }

    .dash-open-table th {
      padding: 10px 14px;
      font-weight: 700;
      color: #a1a1aa;
      font-size: 0.72rem;
      text-transform: uppercase;
      letter-spacing: 0.05em;
      border-bottom: 1px solid rgba(255, 255, 255, 0.12);
      text-align: left;
    }

    .dash-open-table td {
      padding: 14px;
      border-bottom: 1px solid rgba(255, 255, 255, 0.06);
      vertical-align: middle;
    }

    .dash-open-table tr:hover td {
      background: rgba(255, 255, 255, 0.02);
    }

    .dash-open-table tr:hover td {
      background: rgba(255, 255, 255, 0.02);
    }

    /* Strict Monochromatic & Red Status Badges */
    .dash-status-badge {
      display: inline-flex;
      align-items: center;
      gap: 4px;
      padding: 3px 9px;
      border-radius: 12px;
      font-size: 0.7rem;
      font-weight: 700;
      letter-spacing: 0.02em;
      text-transform: uppercase;
      white-space: nowrap;
    }

    .dash-status-badge.completed,
    .dash-status-badge.delivered {
      background: rgba(255, 255, 255, 0.08);
      color: #ffffff;
      border: 1px solid rgba(255, 255, 255, 0.18);
    }

    .dash-status-badge.pending,
    .dash-status-badge.payment-verification,
    .dash-status-badge.to-ship,
    .dash-status-badge.ready-for-pickup {
      background: rgba(255, 255, 255, 0.05);
      color: #CFCFCF;
      border: 1px solid rgba(255, 255, 255, 0.1);
    }

    .dash-status-badge.cancelled,
    .dash-status-badge.payment-rejected,
    .dash-status-badge.voided {
      background: rgba(176, 0, 32, 0.12);
      color: #ff6b6b;
      border: 1px solid rgba(176, 0, 32, 0.3);
    }

    /* Modal styling */
    .addr-modal {
      display: none;
      position: fixed;
      inset: 0;
      background: rgba(0, 0, 0, 0.85);
      z-index: 999999 !important;
      align-items: center;
      justify-content: center;
      backdrop-filter: blur(6px);
      padding: 16px;
      overflow-y: auto;
    }

    .addr-modal.active {
      display: flex;
    }

    .modal-box {
      background: #161616;
      width: 100%;
      max-width: 440px;
      margin: auto;
      box-sizing: border-box;
      border-radius: var(--radius-lg, 16px);
      border: 1px solid rgba(255, 255, 255, 0.12);
      padding: 24px;
      max-height: 90vh;
      overflow-y: auto;
      box-shadow: 0 20px 50px rgba(0, 0, 0, 0.6);
    }

    .modal-header {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 16px;
      border-bottom: 1px solid rgba(255, 255, 255, 0.08);
      padding-bottom: 12px;
    }

    .modal-title {
      font-size: 1rem;
      font-weight: 800;
      color: var(--text-primary, #fff);
      text-transform: uppercase;
      letter-spacing: 0.04em;
      display: flex;
      align-items: center;
      gap: 8px;
    }

    .modal-close {
      background: rgba(255, 255, 255, 0.05);
      border: 1px solid rgba(255, 255, 255, 0.1);
      color: var(--text-muted, #888);
      cursor: pointer;
      font-size: 1rem;
      width: 30px;
      height: 30px;
      border-radius: 8px;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      transition: all 0.2s ease;
    }

    .modal-close:hover {
      color: #fff;
      background: rgba(255, 255, 255, 0.12);
    }

    .addr-modal .form-group {
      width: 100%;
      display: block;
      margin-bottom: 14px;
    }

    .addr-modal .form-group label {
      display: block;
      margin-bottom: 6px;
      font-size: 0.72rem;
      font-weight: 700;
      color: var(--text-secondary, #CFCFCF);
      text-transform: uppercase;
      letter-spacing: 0.05em;
    }

    .addr-modal input[type="password"] {
      width: 100%;
      padding: 10px 14px;
      height: 40px;
      border-radius: 8px;
      border: 1px solid rgba(255, 255, 255, 0.12);
      background: #101010;
      color: #fff;
      font-size: 0.88rem;
      font-family: inherit;
      outline: none;
      box-sizing: border-box;
      transition: all 0.2s ease;
    }

    .addr-modal input[type="password"]:focus {
      border-color: var(--accent-primary, #B00020);
      background: #141414;
      box-shadow: 0 0 0 3px rgba(176, 0, 32, 0.2);
    }

    .modal-actions {
      display: flex;
      gap: 10px;
      justify-content: flex-end;
      margin-top: 18px;
      padding-top: 14px;
      border-top: 1px solid rgba(255, 255, 255, 0.08);
    }

    .modal-actions .btn {
      padding: 9px 18px;
      font-size: 0.82rem;
      font-weight: 700;
      border-radius: 8px;
    }

    .danger-warning-box {
      background: rgba(176, 0, 32, 0.08);
      border: 1px solid rgba(176, 0, 32, 0.25);
      border-radius: 8px;
      padding: 12px 14px;
      margin-bottom: 14px;
    }

    .danger-warning-box p {
      margin: 0 0 6px 0;
      font-size: 0.8rem;
      font-weight: 700;
      color: #ff6b6b;
      display: flex;
      align-items: center;
      gap: 8px;
    }

    .danger-warning-box ul {
      margin: 0;
      padding-left: 18px;
      color: var(--text-secondary, #CFCFCF);
      font-size: 0.78rem;
      line-height: 1.5;
    }

    .btn-danger {
      background: #B00020;
      color: #fff;
      border: none;
      box-shadow: 0 4px 14px rgba(176, 0, 32, 0.35);
      cursor: pointer;
    }

    .btn-danger:hover {
      background: #D90429;
      color: #fff;
    }

    .btn-danger:disabled {
      opacity: 0.5;
      cursor: not-allowed;
      background: #555;
      box-shadow: none;
    }

    @media (max-width: 768px) {
      .dash-stats-row {
        grid-template-columns: repeat(2, 1fr);
        gap: 16px;
      }
      .dash-details-grid {
        grid-template-columns: 1fr;
        gap: 12px;
      }
    }

    @media (max-width: 600px) {
      .dash-profile-section {
        padding: 0;
      }

      .dash-hero-left {
        gap: 12px;
      }

      .dash-avatar-circle {
        width: 48px;
        height: 48px;
        font-size: 1.1rem;
      }

      .dash-hero-name {
        font-size: 1.05rem;
      }

      .dash-hero-actions {
        width: 100%;
        justify-content: flex-start;
      }

      .dash-btn-primary, .dgr-delete-btn {
        flex: 1;
        justify-content: center;
        text-align: center;
      }
    }
  </style>

  <div class="dashboard-wrap fade-in">
    <!-- UNIFIED USER PROFILE & PERSONAL DETAILS (Containerless, Open & Clean) -->
    <div class="dash-profile-section">
      <div class="dash-profile-header">
        <div class="dash-hero-left">
          <div class="dash-avatar-circle"><?= htmlspecialchars($initials) ?></div>
          <div class="dash-hero-info">
            <div class="dash-hero-name"><?= htmlspecialchars($customerName) ?></div>
            <div class="dash-hero-username">@<?= htmlspecialchars($customer['Username'] ?? 'member') ?></div>
            <div class="dash-hero-badges">
              <div class="dash-badge-pill dash-badge-loyalty">
                <i class="fas fa-crown" style="color: #ff6b6b;"></i>
                <span><?= htmlspecialchars($loyalty['badge'] ?? 'Member') ?> &bull; <?= number_format($loyalty['points'] ?? 0) ?> Pts</span>
              </div>
              <div class="dash-badge-pill dash-badge-id">
                ID: <?= htmlspecialchars(store_get_customer_display_id($conn, $cust)) ?>
              </div>
            </div>
          </div>
        </div>
        <div class="dash-hero-actions">
          <a class="dash-btn-primary" href="profile.php">
            <i class="fas fa-user-edit"></i> Edit Profile
          </a>
          <button type="button" class="dgr-delete-btn" id="deleteAccountOpenBtn">
            Delete Account
          </button>
        </div>
      </div>

      <!-- PERSONAL DETAILS (Directly below avatar & name, containerless, no icons on labels) -->
      <div class="dash-personal-section">
        <h3 class="dash-section-title">Personal Details</h3>
        <div class="dash-details-grid">
          <div class="dash-detail-item">
            <span class="dash-detail-lbl">Full Name</span>
            <span class="dash-detail-val"><?= htmlspecialchars($customerName) ?></span>
          </div>
          <div class="dash-detail-item">
            <span class="dash-detail-lbl">Username</span>
            <span class="dash-detail-val"><?= htmlspecialchars($customer['Username'] ?? 'N/A') ?></span>
          </div>
          <div class="dash-detail-item">
            <span class="dash-detail-lbl">Email Address</span>
            <span class="dash-detail-val"><?= htmlspecialchars($customer['Email'] ?? 'N/A') ?></span>
          </div>
          <div class="dash-detail-item">
            <span class="dash-detail-lbl">Member Since</span>
            <span class="dash-detail-val"><?= date('F Y', strtotime($customer['Created_At'] ?? 'now')) ?></span>
          </div>
          <div class="dash-detail-item dash-detail-full">
            <div class="dash-addr-header">
              <span class="dash-detail-lbl">Default Shipping Address</span>
              <?php if (!empty($customerAddresses)): ?>
                <div class="dash-addr-dropdown-wrap">
                  <select class="dash-addr-select" id="dashAddrSelect" onchange="updateDashAddressDisplay(this)" aria-label="Select Shipping Address">
                    <?php 
                    $selectedAddrFound = false;
                    foreach ($customerAddresses as $idx => $addr): 
                      $oneLineAddr = trim(preg_replace('/\s+/', ' ', str_replace(["\r\n", "\r", "\n"], ', ', $addr['Full_Address'] ?? '')));
                      $isDef = !empty($addr['Is_Default']);
                      $label = !empty($addr['Label']) ? htmlspecialchars($addr['Label']) : ('Address ' . ($idx + 1));
                      if ($isDef) { $label .= ' (Default)'; }
                    ?>
                      <option value="<?= htmlspecialchars($oneLineAddr) ?>" <?= $isDef ? 'selected' : '' ?>>
                        <?= $label ?>
                      </option>
                    <?php endforeach; ?>
                  </select>
                  <svg class="dash-addr-chevron" xmlns="http://www.w3.org/2000/svg" height="15px" viewBox="0 -960 960 960" width="15px" fill="currentColor">
                    <path d="M480-345 240-585l56-56 184 184 184-184 56 56-240 240Z"/>
                  </svg>
                </div>
              <?php endif; ?>
            </div>
            <div class="dash-addr-pill" id="dashAddrPill">
              <?php 
                $initialAddr = '';
                if (!empty($customerAddresses)) {
                  $initialAddr = $customerAddresses[0]['Full_Address'] ?? '';
                  foreach ($customerAddresses as $a) {
                    if (!empty($a['Is_Default'])) {
                      $initialAddr = $a['Full_Address'];
                      break;
                    }
                  }
                }
                $formattedInitialAddr = trim(preg_replace('/\s+/', ' ', str_replace(["\r\n", "\r", "\n"], ', ', $initialAddr)));
              ?>
              <?= !empty($formattedInitialAddr) ? htmlspecialchars($formattedInitialAddr) : 'No shipping address set yet. Tap Edit Profile to add your delivery address.' ?>
            </div>
          </div>
        </div>
      </div>
    </div>

    <script>
      function updateDashAddressDisplay(sel) {
        var pill = document.getElementById('dashAddrPill');
        if (pill && sel && sel.value) {
          pill.textContent = sel.value;
        }
      }
    </script>

    <!-- SUBTLE DIVIDER SEPARATING PROFILE FROM ORDER STATUS -->
    <div class="dash-section-divider"></div>

    <!-- ORDER STATUS STATS (Single row side-by-side with circular badge on top of icons) -->
    <div class="dash-stats-row">
      <div class="dash-stat-item">
        <div class="dash-stat-icon-wrap">
          <div class="dash-stat-circle stat-circle-pending">
            <i class="fas fa-hourglass-half"></i>
          </div>
          <span class="dash-stat-badge"><?= $pendingOrders ?></span>
        </div>
        <div class="dash-stat-lbl">Pending Orders</div>
      </div>

      <div class="dash-stat-item">
        <div class="dash-stat-icon-wrap">
          <div class="dash-stat-circle stat-circle-toship">
            <i class="fas fa-truck-fast"></i>
          </div>
          <span class="dash-stat-badge"><?= $toShipOrders ?></span>
        </div>
        <div class="dash-stat-lbl">To Ship</div>
      </div>

      <div class="dash-stat-item">
        <div class="dash-stat-icon-wrap">
          <div class="dash-stat-circle stat-circle-completed">
            <i class="fas fa-box-archive"></i>
          </div>
          <span class="dash-stat-badge"><?= $completedOrders ?></span>
        </div>
        <div class="dash-stat-lbl">Completed Orders</div>
      </div>

      <div class="dash-stat-item">
        <div class="dash-stat-icon-wrap">
          <div class="dash-stat-circle stat-circle-cancelled">
            <i class="fas fa-ban"></i>
          </div>
          <span class="dash-stat-badge"><?= $cancelledOrders ?></span>
        </div>
        <div class="dash-stat-lbl">Cancelled Orders</div>
      </div>
    </div>

    <!-- SUBTLE DIVIDER SEPARATING ORDER STATUS FROM RECENT ORDERS -->
    <div class="dash-section-divider"></div>

    <!-- RECENT ORDERS SECTION (At the very bottom, open appearance, no container box or icon on title) -->
    <div class="dash-recent-orders-wrap">
      <div class="dash-recent-orders-header">
        <h3 class="dash-recent-orders-title">Recent Orders</h3>
        <?php if ($numOrders > 0): ?>
          <a href="orders.php" class="dash-view-all-link">
            View All <i class="fas fa-arrow-right"></i>
          </a>
        <?php endif; ?>
      </div>

      <?php if (empty($recentOrders)): ?>
        <div class="empty-state" style="padding: 28px 0; text-align: center;">
          <i class="fas fa-box-open" style="font-size: 2rem; color: var(--text-muted, #71717a); opacity: 0.4; margin-bottom: 8px;"></i>
          <p style="font-size: 0.82rem; color: var(--text-secondary, #CFCFCF); margin: 0;">You haven't placed any online orders yet.</p>
        </div>
      <?php else: ?>
        <div class="orders-table-wrapper" style="overflow-x: auto; -webkit-overflow-scrolling: touch; width: 100%;">
          <table class="dash-open-table">
            <thead>
              <tr>
                <th>Transaction #</th>
                <th>Total</th>
                <th>Status</th>
                <th>Date</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($recentOrders as $o):
                $rawStatus = (string) ($o['Status'] ?? '');
                $statusSlug = strtolower(str_replace([' ', '_'], '-', $rawStatus));
                ?>
                <tr>
                  <td style="font-weight: 700; color: var(--text-primary, #fff);">
                    <?= htmlspecialchars($o['Sales_Transaction_Number'] ?: $o['Transaction_Number'] ?: 'N/A') ?>
                  </td>
                  <td style="font-weight: 700; color: var(--text-primary, #fff);">
                    ₱<?= number_format($o['Total_Amount'], 2) ?>
                  </td>
                  <td>
                    <span class="dash-status-badge <?= htmlspecialchars($statusSlug) ?>">
                      <?= htmlspecialchars($rawStatus) ?>
                    </span>
                  </td>
                  <td style="color: var(--text-muted, #71717a); font-size: 0.78rem;">
                    <?= date('M d, Y', strtotime($o['Created_At'])) ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<!-- Account Deletion Confirmation Modal -->
<div class="addr-modal" id="deleteAccountModal">
  <div class="modal-box" style="max-width:440px;">
    <div class="modal-header">
      <div class="modal-title">
        <i class="" style="color:var(--status-error);"></i> Delete Account
      </div>
      <button class="modal-close" type="button" onclick="closeDeleteAccountModal()" id="deleteAccountCloseBtn">
        <i class="fas fa-times"></i>
      </button>
    </div>
    <div style="padding:18px 20px 20px;">
      <div class="danger-warning-box" style="margin-bottom:16px;">
        <p><i class="fas fa-exclamation-triangle"></i> This action cannot be undone.</p>
        <ul>
          <li>Your account, saved addresses, and cart will be permanently deleted.</li>
          <li>Your order history stays in our system for reporting and audit purposes.</li>
          <li>You will be logged out and can no longer sign in with this account.</li>
        </ul>
      </div>

      <div class="form-group">
        <label>Enter your password</label>
        <input type="password" id="deletePassword" placeholder="Current password" autocomplete="current-password">
      </div>

      <p id="deleteAccountMsg" style="margin:0 0 12px;font-size:0.8rem;min-height:1.1em;"></p>

      <div class="modal-actions">
        <button type="button" class="btn secondary" id="deleteAccountCancelBtn" onclick="closeDeleteAccountModal()">Cancel</button>
        <button type="button" class="btn btn-danger" id="deleteAccountConfirmBtn" disabled>
        Permanently Delete
        </button>
      </div>
    </div>
  </div>
</div>

<!-- Final Confirmation Modal -->
<div class="addr-modal" id="deleteFinalConfirmModal">
  <div class="modal-box" style="max-width:400px;">
    <div class="modal-header">
      <div class="modal-title">
        <i class="" style="color:var(--status-error);"></i> Confirmation
      </div>
      <button class="modal-close" type="button" onclick="closeDeleteFlow()" id="deleteFinalCloseBtn">
        <i class="fas fa-times"></i>
      </button>
    </div>
    <div style="padding:18px 20px 20px;">
      <p style="margin:0 0 6px;font-size:0.95rem;font-weight:800;color:white;">
        Are you sure you want to delete your account permanently?
      </p>
      <p style="margin:0 0 12px;font-size:0.8rem;color:var(--text-secondary);">
        This action cannot be undone. Your account, saved addresses, and cart will be permanently removed.
      </p>

      <p id="deleteFinalMsg" style="margin:0 0 12px;font-size:0.8rem;min-height:1.1em;"></p>

      <div class="modal-actions">
        <button type="button" class="btn secondary" id="deleteFinalNoBtn">No, go back</button>
        <button type="button" class="btn btn-danger" id="deleteFinalYesBtn">
          Yes, proceed
        </button>
      </div>
    </div>
  </div>
</div>

<script>
  (function () {
    var modal = document.getElementById('deleteAccountModal');
    var finalModal = document.getElementById('deleteFinalConfirmModal');
    var openBtn = document.getElementById('deleteAccountOpenBtn');
    var closeBtn = document.getElementById('deleteAccountCloseBtn');
    var cancelBtn = document.getElementById('deleteAccountCancelBtn');
    var passwordInput = document.getElementById('deletePassword');
    var confirmBtn = document.getElementById('deleteAccountConfirmBtn');
    var msgEl = document.getElementById('deleteAccountMsg');

    var finalCloseBtn = document.getElementById('deleteFinalCloseBtn');
    var finalNoBtn = document.getElementById('deleteFinalNoBtn');
    var finalYesBtn = document.getElementById('deleteFinalYesBtn');
    var finalMsgEl = document.getElementById('deleteFinalMsg');

    if (!modal || !openBtn || !confirmBtn || !finalModal || !finalYesBtn) return;

    var submitting = false;

    var SAVE_KEY = 'kots_delete_modal_state';

    function saveModalState(step) {
      try { sessionStorage.setItem(SAVE_KEY, step); } catch (e) { }
    }

    function clearModalState() {
      try { sessionStorage.removeItem(SAVE_KEY); } catch (e) { }
    }

    function setDeleteMsg(text, ok) {
      if (!msgEl) return;
      msgEl.textContent = text || '';
      msgEl.style.color = ok ? '#16a34a' : '#ef4444';
    }

    function setFinalMsg(text, ok) {
      if (!finalMsgEl) return;
      finalMsgEl.textContent = text || '';
      finalMsgEl.style.color = ok ? '#16a34a' : '#ef4444';
    }

    function syncConfirmState() {
      confirmBtn.disabled = submitting || passwordInput.value.trim() === '';
    }

    function showStepOne(msgText, ok) {
      saveModalState('step1');
      modal.classList.add('active');
      setDeleteMsg(msgText || '', !!ok);
      passwordInput.disabled = false;
      if (closeBtn) closeBtn.disabled = false;
      if (cancelBtn) cancelBtn.disabled = false;
      syncConfirmState();
      if (!passwordInput.value) passwordInput.focus();
    }

    window.openDeleteAccountModal = function () {
      if (submitting) return;
      passwordInput.value = '';
      showStepOne('', true);
    };

    window.closeDeleteAccountModal = function () {
      if (submitting) return;
      clearModalState();
      modal.classList.remove('active');
    };

    function setFinalBtnLoading(loading) {
      finalYesBtn.innerHTML = loading
        ? '<i class="fas fa-spinner fa-spin"></i> Deleting account...'
        : ' Yes, proceed';
    }

    function openFinalConfirm() {
      if (submitting || finalModal.classList.contains('active')) return;
      saveModalState('step2');
      setFinalMsg('', false);
      setFinalBtnLoading(false);
      finalYesBtn.disabled = false;
      finalNoBtn.disabled = false;
      if (finalCloseBtn) finalCloseBtn.disabled = false;
      modal.classList.remove('active');
      finalModal.classList.add('active');
    }

    window.closeDeleteFinalConfirmModal = function () {
      if (submitting) return;
      finalModal.classList.remove('active');
      // "No" returns to the previous confirmation step.
      showStepOne('', true);
    };

    // Fully close the whole deletion flow (returns to the dashboard).
    function closeDeleteFlow() {
      if (submitting) return;
      clearModalState();
      finalModal.classList.remove('active');
      modal.classList.remove('active');
    }
    window.closeDeleteFlow = closeDeleteFlow;

    if (openBtn) openBtn.addEventListener('click', function () {
      if (!submitting) openDeleteAccountModal();
    });
    if (closeBtn) closeBtn.addEventListener('click', closeDeleteAccountModal);
    if (cancelBtn) cancelBtn.addEventListener('click', closeDeleteAccountModal);

    confirmBtn.addEventListener('click', function () {
      if (submitting || confirmBtn.disabled) return;
      openFinalConfirm();
    });

    passwordInput.addEventListener('input', syncConfirmState);

    if (finalNoBtn) finalNoBtn.addEventListener('click', closeDeleteFinalConfirmModal);

    // Enter in the password step advances to the final confirmation; Enter in
    // the final modal triggers deletion. Escape backs out of the current step.
    modal.addEventListener('keydown', function (e) {
      if (submitting) return;
      if (e.key === 'Escape') {
        closeDeleteAccountModal();
        return;
      }
      if (e.key === 'Enter') {
        e.preventDefault();
        if (!confirmBtn.disabled) openFinalConfirm();
      }
    });

    finalModal.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') {
        closeDeleteFinalConfirmModal();
        return;
      }
      if (e.key === 'Enter') {
        e.preventDefault();
        if (!submitting && !finalYesBtn.disabled) performDeleteAccount();
      }
    });

    function performDeleteAccount() {
      if (submitting || finalYesBtn.disabled) return;
      submitting = true;

      setFinalMsg('Deleting your account...', false);
      setFinalBtnLoading(true);
      finalYesBtn.disabled = true;
      finalNoBtn.disabled = true;
      if (finalCloseBtn) finalCloseBtn.disabled = true;
      if (closeBtn) closeBtn.disabled = true;
      if (cancelBtn) cancelBtn.disabled = true;

      var fd = new FormData();
      fd.append('action', 'delete_account');
      fd.append('password', passwordInput.value);

      fetch('dashboard.php', { method: 'POST', body: fd })
        .then(function (r) {
          return r.json().catch(function () {
            return { success: false, message: 'Unexpected server response. Please try again.' };
          }).then(function (d) {
            d._http = r.status;
            return d;
          });
        })
        .then(function (d) {
          if (!d) return;

          if (d.success) {
            clearModalState();
            setFinalMsg(d.message || 'Your account has been deleted.', true);
            finalYesBtn.disabled = true;
            finalNoBtn.disabled = true;
            if (finalCloseBtn) finalCloseBtn.disabled = true;
            setTimeout(function () {
              window.location.href = d.redirect || 'index.php';
            }, 1800);
            return;
          }

          if (d._http === 429) {
            // Server rate limit: keep the final confirmation locked briefly so
            // rapid clicking can never fire overlapping deletion requests.
            setFinalMsg(d.message || 'Please wait a moment before trying again.', false);
            setTimeout(function () {
              submitting = false;
              setFinalBtnLoading(false);
              finalYesBtn.disabled = false;
              finalNoBtn.disabled = false;
              if (finalCloseBtn) finalCloseBtn.disabled = false;
            }, 2600);
            return;
          }

          // Any other failure (wrong password, active orders, ...) returns to
          // the password step with the error message shown there.
          submitting = false;
          setFinalBtnLoading(false);
          finalModal.classList.remove('active');
          showStepOne(d.message || 'Could not delete your account. Please try again.', false);
        })
        .catch(function () {
          submitting = false;
          setFinalBtnLoading(false);
          finalModal.classList.remove('active');
          showStepOne('Could not reach the server. Please try again.', false);
        });
    }

    finalYesBtn.addEventListener('click', function () {
      if (!submitting) performDeleteAccount();
    });

    // Keep the active deletion modal open across a page reload.
    var restoreStep = null;
    try { restoreStep = sessionStorage.getItem(SAVE_KEY); } catch (e) { }
    if (restoreStep === 'step2') {
      openFinalConfirm();
    } else if (restoreStep === 'step1') {
      openDeleteAccountModal();
    }
  })();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>