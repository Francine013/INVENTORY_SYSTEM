<?php
require_once __DIR__ . '/config.php';

// --- Process POST before any HTML output ---
$returnTo = $_GET['return_to'] ?? $_POST['return_to'] ?? '';
if ($returnTo && !preg_match('/^[a-zA-Z0-9_\-\.\?\=\&\%]+$/', $returnTo)) {
  $returnTo = '';
}
$redirectTo = $_GET['redirect_to'] ?? '';
if ($redirectTo && !preg_match('/^[a-zA-Z0-9_\-\.\?\=\&\%]+$/', $redirectTo)) {
  $redirectTo = '';
}

if (session_status() === PHP_SESSION_NONE)
  session_start();

if (isset($_POST['update_profile'])) {
  if (!empty($_SESSION['customer_id'])) {
    $full = trim($_POST['full_name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    if ($full && $email) {
      $upd = $conn->prepare("UPDATE customer SET Full_Name = ?, Email = ? WHERE Customer_ID = ?");
      $upd->execute([$full, $email, $_SESSION['customer_id']]);
      $_SESSION['customer_name'] = $full;
      $_SESSION['store_msg'] = 'Profile updated successfully! Redirecting to checkout in 2 seconds...';
      $_SESSION['store_msg_type'] = 'success';
    }
  }
  $dest = $returnTo ? $returnTo : 'checkout.php';
  header('Location: profile.php?redirect_to=' . urlencode($dest) . ($returnTo ? '&return_to=' . urlencode($returnTo) : ''));
  exit;
}

require_once __DIR__ . '/includes/header.php';

if (!store_is_logged_in()) {
  header('Location: login.php?return_to=profile.php');
  exit;
}
$cust = $_SESSION['customer_id'];

// Fetch Personal Info
$stmt = $conn->prepare("SELECT * FROM customer WHERE Customer_ID = ?");
$stmt->execute([$cust]);
$customer = $stmt->fetch(PDO::FETCH_ASSOC);
if (is_array($customer) && empty(trim((string) ($customer['Full_Name'] ?? '')))) {
  $customer['Full_Name'] = trim(($customer['First_Name'] ?? '') . ' ' . ($customer['Last_Name'] ?? ''));
}

require_once dirname(__DIR__) . '/includes/loyalty_helper.php';
$loyalty = getCustomerLoyalty($cust, $conn);

// Fetch Addresses
ensureSingleDefaultAddress($conn, (int) $cust);

$addrStmt = $conn->prepare("SELECT * FROM customer_addresses WHERE Customer_ID = ? ORDER BY Is_Default DESC, Created_At DESC");
$addrStmt->execute([$cust]);
$addresses = $addrStmt->fetchAll(PDO::FETCH_ASSOC);

// Routing helpers (reused across the page so the checkout hand-off keeps working everywhere)
$backTarget = $returnTo ?: 'checkout.php';
$profileFormReturn = $returnTo ?: 'checkout.php';
$addrModalReturn = $returnTo ?: 'profile.php?redirect_to=checkout.php';
$setDefaultReturn = $returnTo ?: 'profile.php?redirect_to=checkout.php';
$deleteReturn = $returnTo ? ('profile.php?return_to=' . urlencode($returnTo)) : 'profile.php';
?>

<div class="store-content">
  <style>
    .profile-grid {
      display: flex;
      flex-direction: column;
      gap: 24px;
      max-width: 820px;
      margin: 0 auto;
    }

    .profile-card {
      background: var(--bg-secondary);
      border: 1px solid var(--border-color);
      border-radius: var(--radius-md);
      padding: 24px 28px;
      box-shadow: var(--shadow-sm);
    }

    .profile-card-header {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 6px;
    }

    .profile-card-title {
      font-size: 1.15rem;
      font-weight: 800;
      color: var(--text-primary);
      margin: 0;
      display: flex;
      align-items: center;
      gap: 8px;
      font-family: 'Plus Jakarta Sans', sans-serif;
    }

    .profile-card-title i {
      color: var(--accent-primary);
    }

    .profile-card-subtitle {
      color: var(--text-muted);
      font-size: 0.82rem;
      margin: 0 0 20px 0;
      line-height: 1.5;
    }

    .profile-form-grid {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 16px;
    }

    @media (max-width: 600px) {
      .profile-form-grid {
        grid-template-columns: 1fr;
      }
    }

    .profile-form-group {
      display: flex;
      flex-direction: column;
      gap: 6px;
    }

    .profile-form-group label {
      font-size: 0.74rem;
      font-weight: 700;
      color: var(--text-secondary);
      text-transform: uppercase;
      letter-spacing: 0.05em;
    }

    .profile-form-group input {
      width: 100%;
      padding: 10px 14px;
      height: 40px;
      border-radius: var(--radius-sm);
      border: 1px solid rgba(255, 255, 255, 0.1);
      background: #181818;
      color: #fff;
      font-size: 0.9rem;
      font-family: inherit;
      box-sizing: border-box;
      outline: none;
      transition: all 0.2s ease;
    }

    .profile-form-group input:focus {
      border-color: var(--accent-primary);
      background: #1c1c1c;
      box-shadow: 0 0 0 3px rgba(176, 0, 32, 0.15);
    }

    .profile-form-actions {
      display: flex;
      justify-content: flex-end;
      margin-top: 18px;
    }

    .profile-form-actions .btn {
      padding: 10px 22px;
      font-size: 0.88rem;
      font-weight: 700;
      display: inline-flex;
      align-items: center;
      gap: 8px;
    }

    /* Redirect / hand-off banner */
    .profile-redirect-banner {
      max-width: 820px;
      margin: 0 auto 20px;
      background: rgba(16, 185, 129, 0.12);
      border: 1px solid #10B981;
      border-radius: var(--radius-md);
      padding: 16px 20px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 15px;
      flex-wrap: wrap;
    }

    .profile-redirect-banner .msg {
      display: flex;
      align-items: center;
      gap: 12px;
      color: var(--text-primary);
      font-weight: 600;
      font-size: 0.92rem;
    }

    .profile-redirect-banner .msg i {
      color: #10B981;
      font-size: 1.25rem;
    }

    .profile-redirect-banner #redirectCountdown {
      color: #10B981;
      font-size: 1.1rem;
    }

    .profile-redirect-banner .btn {
      padding: 8px 16px;
      font-size: 0.85rem;
      font-weight: 700;
      white-space: nowrap;
    }

    /* Address Book Cards */
    .addr-list {
      display: flex;
      flex-direction: column;
      gap: 12px;
    }

    .addr-card {
      background: rgba(255, 255, 255, 0.02);
      border: 1px solid var(--border-color);
      border-radius: var(--radius-md);
      padding: 18px 20px;
      position: relative;
      transition: all 0.2s ease;
      cursor: pointer;
    }

    .addr-card:hover {
      border-color: rgba(255, 255, 255, 0.18);
      background: rgba(255, 255, 255, 0.035);
      transform: translateY(-1px);
    }

    .addr-card.is-default {
      border-color: var(--accent-primary);
      background: rgba(176, 0, 32, 0.04);
      box-shadow: 0 0 15px rgba(176, 0, 32, 0.08);
    }

    .addr-header {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 10px;
    }

    .addr-label {
      font-weight: 800;
      font-size: 0.95rem;
      color: var(--text-primary);
      display: flex;
      align-items: center;
      gap: 8px;
    }

    .addr-label i {
      color: var(--accent-primary);
      font-size: 0.9rem;
    }

    .addr-default-badge {
      font-size: 0.68rem;
      font-weight: 800;
      background: var(--accent-primary);
      color: #fff;
      padding: 2px 8px;
      border-radius: 9999px;
      text-transform: uppercase;
      letter-spacing: 0.04em;
    }

    .addr-actions {
      display: flex;
      align-items: center;
      gap: 6px;
    }

    .addr-actions form {
      display: inline;
      margin: 0;
    }

    .btn-icon {
      background: rgba(255, 255, 255, 0.04);
      border: 1px solid var(--border-light);
      color: var(--text-muted);
      cursor: pointer;
      transition: all 0.2s ease;
      font-size: 0.85rem;
      width: 32px;
      height: 32px;
      border-radius: var(--radius-sm);
      display: inline-flex;
      align-items: center;
      justify-content: center;
    }

    .btn-icon:hover {
      color: var(--text-primary);
      background: rgba(255, 255, 255, 0.1);
      border-color: rgba(255, 255, 255, 0.2);
    }

    .btn-icon.delete-btn:hover {
      color: var(--status-error);
      background: rgba(239, 68, 68, 0.12);
      border-color: rgba(239, 68, 68, 0.3);
    }

    .addr-phone {
      font-weight: 700;
      color: var(--text-primary);
      font-size: 0.85rem;
      margin-bottom: 6px;
      display: flex;
      align-items: center;
      gap: 6px;
    }

    .addr-phone i {
      color: var(--text-muted);
      font-size: 0.78rem;
    }

    .addr-body {
      font-size: 0.88rem;
      color: var(--text-secondary);
      line-height: 1.5;
      white-space: pre-wrap;
    }

    .addr-empty-state {
      text-align: center;
      padding: 36px 20px;
      border: 1px dashed var(--border-color);
      border-radius: var(--radius-md);
      color: var(--text-muted);
    }

    .addr-empty-state i {
      font-size: 2.2rem;
      margin-bottom: 10px;
      opacity: 0.4;
      display: block;
    }

    .addr-empty-state p {
      font-size: 0.88rem;
      margin: 0;
      color: var(--text-secondary);
    }

    /* Address Modal */
    .addr-modal {
      display: none;
      position: fixed;
      inset: 0;
      background: rgba(0, 0, 0, 0.78);
      z-index: 1000;
      align-items: center;
      justify-content: center;
      backdrop-filter: blur(6px);
      padding: 16px;
    }

    .addr-modal.active {
      display: flex;
    }

    .modal-box {
      background: var(--bg-secondary);
      width: 100%;
      max-width: 520px;
      border-radius: var(--radius-lg);
      border: 1px solid var(--border-color);
      padding: 26px 28px;
      max-height: 90vh;
      overflow-y: auto;
      box-shadow: var(--shadow-xl);
    }

    .modal-header {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 18px;
      border-bottom: 1px solid var(--border-light);
      padding-bottom: 14px;
    }

    .modal-title {
      font-size: 1.15rem;
      font-weight: 800;
      color: var(--text-primary);
      text-transform: uppercase;
      letter-spacing: 0.04em;
      display: flex;
      align-items: center;
      gap: 8px;
      font-family: 'Plus Jakarta Sans', sans-serif;
    }

    .modal-close {
      background: rgba(255, 255, 255, 0.05);
      border: 1px solid var(--border-light);
      color: var(--text-muted);
      cursor: pointer;
      font-size: 1.1rem;
      width: 32px;
      height: 32px;
      border-radius: var(--radius-sm);
      display: inline-flex;
      align-items: center;
      justify-content: center;
      transition: all 0.2s ease;
    }

    .modal-close:hover {
      color: var(--text-primary);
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
      font-size: 0.74rem;
      font-weight: 700;
      color: var(--text-secondary);
      text-transform: uppercase;
      letter-spacing: 0.05em;
    }

    .addr-modal input[type="text"],
    .addr-modal select {
      width: 100%;
      padding: 9px 12px;
      height: 38px;
      border-radius: var(--radius-sm);
      border: 1px solid rgba(255, 255, 255, 0.1);
      background: #181818;
      color: var(--text-primary);
      font-size: 0.88rem;
      font-family: inherit;
      outline: none;
      box-sizing: border-box;
      transition: all 0.2s ease;
    }

    .addr-modal select:disabled {
      opacity: 0.45;
      cursor: not-allowed;
      background: #121212;
    }

    .addr-modal input[type="text"]:focus,
    .addr-modal select:focus {
      border-color: var(--accent-primary);
      background: #1c1c1c;
      box-shadow: 0 0 0 3px rgba(176, 0, 32, 0.15);
    }

    .addr-modal input[readonly] {
      background: #121212;
      color: var(--text-muted);
      cursor: default;
    }

    .addr-modal select option {
      background: #181818;
      color: #fff;
    }

    .addr-modal .grid-2 {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 12px;
    }

    @media (max-width: 500px) {
      .addr-modal .grid-2 {
        grid-template-columns: 1fr;
      }
    }

    .addr-modal .grid-2 .form-group {
      margin-bottom: 0;
    }

    .default-checkbox-wrap {
      display: flex;
      align-items: center;
      gap: 10px;
      padding: 10px 14px;
      background: rgba(255, 255, 255, 0.02);
      border: 1px solid var(--border-light);
      border-radius: var(--radius-sm);
      cursor: pointer;
      margin-top: 10px;
      transition: background 0.2s ease;
    }

    .default-checkbox-wrap:hover {
      background: rgba(255, 255, 255, 0.04);
    }

    .default-checkbox-wrap input[type="checkbox"] {
      width: 18px;
      height: 18px;
      cursor: pointer;
      accent-color: var(--accent-primary);
      margin: 0;
    }

    .default-checkbox-wrap span {
      font-size: 0.85rem;
      font-weight: 600;
      color: var(--text-primary);
      cursor: pointer;
      user-select: none;
    }

    .modal-actions {
      display: flex;
      gap: 10px;
      justify-content: flex-end;
      margin-top: 20px;
      padding-top: 16px;
      border-top: 1px solid var(--border-light);
    }

    .modal-actions .btn {
      padding: 9px 18px;
      font-size: 0.85rem;
      font-weight: 700;
    }
  </style>

  <div style="max-width:820px; margin: 0 auto 20px;">
    <a href="<?= htmlspecialchars($backTarget) ?>" class="btn secondary"
      style="display:inline-flex; align-items:center; gap:8px; font-size:0.85rem; padding:7px 14px;">
      <i class="fas fa-arrow-left"></i> Back
    </a>
  </div>

  <?php if (!empty($redirectTo)): ?>
    <div class="profile-redirect-banner">
      <div class="msg">
        <i class="fas fa-spinner fa-spin"></i>
        <span>Changes saved! Returning to checkout in <strong id="redirectCountdown">2</strong>s...</span>
      </div>
      <a href="<?= htmlspecialchars($redirectTo) ?>" class="btn">Return Now</a>
    </div>
    <script>
      (function () {
        var secondsLeft = 2;
        var countdownEl = document.getElementById('redirectCountdown');
        var timer = setInterval(function () {
          secondsLeft--;
          if (countdownEl) countdownEl.textContent = secondsLeft;
          if (secondsLeft <= 0) {
            clearInterval(timer);
            window.location.href = <?= json_encode($redirectTo) ?>;
          }
        }, 1000);
      })();
    </script>
  <?php endif; ?>

  <div class="profile-grid">
    <!-- Loyalty Banner -->
    <div
      style="background: <?= $loyalty['badge_color'] ?>15; border: 1px dashed <?= $loyalty['badge_color'] ?>50; border-radius: 12px; padding: 20px; display: flex; align-items: center; gap: 15px; margin: 0; max-width: 100%;">
      <div
        style="width: 50px; height: 50px; border-radius: 50%; background: <?= $loyalty['badge_color'] ?>; color: white; display: flex; align-items: center; justify-content: center; font-size: 20px;">
        <i class="fas <?= $loyalty['badge_icon'] ?>"></i>
      </div>
      <div>
        <h3 style="margin: 0; font-size: 1.1rem; color: var(--text-primary);"><?= $loyalty['badge'] ?> Member</h3>
        <p style="margin: 0; font-size: 0.9rem; color: var(--text-secondary);">You have <strong
            style="color: <?= $loyalty['badge_color'] ?>; font-size: 1rem;"><?= number_format($loyalty['points']) ?></strong>
          loyalty points from <?= number_format($loyalty['checkouts']) ?> completed orders.</p>
      </div>
    </div>

    <!-- Personal Info -->
    <div class="profile-card">
      <div class="profile-card-header">
        <h2 class="profile-card-title"><i class="fas fa-user-edit"></i> Personal Information</h2>
      </div>
      <p class="profile-card-subtitle">Update your personal account details below.</p>

      <form method="POST">
        <input type="hidden" name="update_profile" value="1">
        <input type="hidden" name="return_to" value="<?= htmlspecialchars($profileFormReturn) ?>">
        <div class="profile-form-grid">
          <div class="profile-form-group">
            <label>Full Name</label>
            <input name="full_name" value="<?= htmlspecialchars($customer['Full_Name']) ?>" required>
          </div>
          <div class="profile-form-group">
            <label>Email Address</label>
            <input name="email" type="email" value="<?= htmlspecialchars($customer['Email']) ?>" required>
          </div>
        </div>
        <div class="profile-form-actions">
          <button class="btn" type="submit"><i class="fas fa-save"></i> Save Changes</button>
        </div>
      </form>
    </div>

    <!-- Address Book -->
    <div class="profile-card">
      <div class="profile-card-header">
        <h2 class="profile-card-title"><i class="fas fa-map-marker-alt"></i> Address Book</h2>
        <button class="btn secondary" style="padding: 7px 14px; font-size: 0.82rem; display:inline-flex; align-items:center; gap:6px;" onclick="openAddressModal()">
          <i class="fas fa-plus"></i> Add Address
        </button>
      </div>
      <p class="profile-card-subtitle">Manage your delivery addresses and set a default for checkout.</p>

      <?php if (empty($addresses)): ?>
        <div class="addr-empty-state">
          <i class="fas fa-map-marked-alt"></i>
          <p>No addresses saved yet. Click "Add Address" above to save one.</p>
        </div>
      <?php else: ?>
        <div class="addr-list">
          <?php foreach ($addresses as $add): ?>
            <div class="addr-card <?= $add['Is_Default'] ? 'is-default' : '' ?>"
              data-address-id="<?= (int) $add['Address_ID'] ?>" data-is-default="<?= $add['Is_Default'] ? '1' : '0' ?>"
              title="Click to set as default address">
              <div class="addr-header">
                <div class="addr-label">
                  <i class="fas <?= $add['Label'] === 'Work' ? 'fa-building' : 'fa-home' ?>"></i>
                  <?= htmlspecialchars($add['Label']) ?>
                  <?php if ($add['Is_Default']): ?>
                    <span class="addr-default-badge">Default</span>
                  <?php endif; ?>
                </div>
                <div class="addr-actions">
                  <form id="set_default_form_<?= (int) $add['Address_ID'] ?>" method="POST" action="address_handler.php"
                    style="display:none;">
                    <input type="hidden" name="action" value="set_default">
                    <input type="hidden" name="address_id" value="<?= (int) $add['Address_ID'] ?>">
                    <input type="hidden" name="return_to" value="<?= htmlspecialchars($setDefaultReturn) ?>">
                  </form>

                  <button type="button" class="btn-icon edit-address-btn" title="Edit Address"
                    data-address='<?= json_encode($add, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>'>
                    <i class="fas fa-edit"></i>
                  </button>

                  <form method="POST" action="address_handler.php" onsubmit="return confirm('Delete this address?');">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="address_id" value="<?= $add['Address_ID'] ?>">
                    <input type="hidden" name="return_to" value="<?= htmlspecialchars($deleteReturn) ?>">
                    <button type="submit" class="btn-icon delete-btn" title="Delete Address"><i class="fas fa-trash"></i></button>
                  </form>
                </div>
              </div>
              <?php if (!empty($add['Contact_Number'])): ?>
                <div class="addr-phone">
                  <i class="fas fa-phone-alt"></i>
                  <?= htmlspecialchars($add['Contact_Number']) ?>
                </div>
              <?php endif; ?>
              <div class="addr-body"><?= htmlspecialchars($add['Full_Address']) ?></div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<!-- Address Modal -->
<div class="addr-modal" id="addrModal">
  <div class="modal-box">
    <div class="modal-header">
      <div class="modal-title" id="addrModalTitle">
        <i class="fas fa-map-marker-alt" style="color:var(--accent-primary);"></i> Add New Address
      </div>
      <button class="modal-close" onclick="closeAddressModal()"><i class="fas fa-times"></i></button>
    </div>
    <form method="POST" action="address_handler.php">
      <input type="hidden" name="action" value="add" id="addrAction">
      <input type="hidden" name="address_id" value="" id="addrId">
      <input type="hidden" name="return_to" value="<?= htmlspecialchars($addrModalReturn) ?>">

      <div class="form-group">
        <label>Label</label>
        <select name="label" id="addrLabel" required>
          <option value="Home">Home</option>
          <option value="Work">Work</option>
          <option value="Other">Other</option>
        </select>
      </div>

      <div class="form-group">
        <label>Street / House No.</label>
        <input type="text" name="addr_street" id="addrStreet" placeholder="e.g. 123 Main St, Apt 4B" required>
      </div>

      <div class="form-group">
        <label>Province</label>
        <select name="addr_province" id="addrProvince" class="location-select" required>
          <option value="">Select Province</option>
        </select>
      </div>

      <div class="grid-2">
        <div class="form-group">
          <label>City / Municipality</label>
          <select name="addr_city" id="addrCity" class="location-select" required disabled>
            <option value="">Select City / Municipality</option>
          </select>
        </div>
        <div class="form-group">
          <label>Barangay</label>
          <select name="addr_barangay" id="addrBarangay" class="location-select" required disabled>
            <option value="">Select Barangay</option>
          </select>
        </div>
      </div>

      <div class="form-group">
        <label>Postal Code</label>
        <input type="text" name="addr_postal" id="addrPostal" placeholder="Auto-filled from location" readonly>
      </div>

      <label class="default-checkbox-wrap" for="addrDefault">
        <input type="checkbox" name="is_default" id="addrDefault" value="1">
        <span>Set as Default Address</span>
      </label>

      <div class="modal-actions">
        <button type="button" class="btn secondary" onclick="closeAddressModal()">Cancel</button>
        <button class="btn" type="submit"><i class="fas fa-check"></i> Save Address</button>
      </div>
    </form>
  </div>
</div>

<script>
  function resetAddressFormFields() {
    const modal = document.getElementById('addrModal');
    if (!modal) return;

    document.getElementById('addrAction').value = 'add';
    document.getElementById('addrId').value = '';
    document.getElementById('addrLabel').value = 'Home';
    document.getElementById('addrStreet').value = '';
    document.getElementById('addrPostal').value = '';
    document.getElementById('addrDefault').checked = false;

    const provinceSelect = document.getElementById('addrProvince');
    const citySelect = document.getElementById('addrCity');
    const barangaySelect = document.getElementById('addrBarangay');
    if (provinceSelect) provinceSelect.value = '';
    if (citySelect) {
      citySelect.innerHTML = '<option value="">Select City / Municipality</option>';
      citySelect.disabled = true;
    }
    if (barangaySelect) {
      barangaySelect.innerHTML = '<option value="">Select Barangay</option>';
      barangaySelect.disabled = true;
    }
  }

  function openAddressModal() {
    document.getElementById('addrModalTitle').innerHTML = '<i class="fas fa-map-marker-alt" style="color:var(--accent-primary);"></i> Add New Address';
    resetAddressFormFields();
    if (window.populateAddressLocationOptions) {
      window.populateAddressLocationOptions();
    }
    document.getElementById('addrModal').classList.add('active');
  }

  function editAddress(data) {
    document.getElementById('addrModalTitle').innerHTML = '<i class="fas fa-edit" style="color:var(--accent-primary);"></i> Edit Address';
    document.getElementById('addrAction').value = 'edit';
    document.getElementById('addrId').value = data.Address_ID;
    document.getElementById('addrLabel').value = data.Label;
    document.getElementById('addrStreet').value = data.Address_Street;
    document.getElementById('addrPostal').value = data.Address_Postal;
    document.getElementById('addrDefault').checked = (data.Is_Default == 1);

    if (window.populateAddressLocationOptions) {
      window.populateAddressLocationOptions(data.Address_Province || '', data.Address_City || '', data.Address_Barangay || '');
    } else {
      document.getElementById('addrProvince').value = data.Address_Province || '';
      document.getElementById('addrCity').value = data.Address_City || '';
      document.getElementById('addrBarangay').value = data.Address_Barangay || '';
    }

    document.getElementById('addrModal').classList.add('active');
  }

  function closeAddressModal() {
    document.getElementById('addrModal').classList.remove('active');
  }

  document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.edit-address-btn').forEach(function (button) {
      button.addEventListener('click', function (event) {
        event.preventDefault();
        event.stopPropagation();

        const payload = this.getAttribute('data-address');
        if (!payload) return;

        try {
          const data = JSON.parse(payload);
          editAddress(data);
        } catch (error) {
          console.error('Failed to parse address payload:', error);
        }
      });
    });

    document.querySelectorAll('.addr-card').forEach(function (card) {
      card.addEventListener('click', function (event) {
        if (event.target.closest('.btn-icon') || event.target.closest('button') || event.target.closest('form')) {
          return;
        }

        if (this.dataset.isDefault === '1') {
          return;
        }

        const form = document.getElementById('set_default_form_' + this.dataset.addressId);
        if (!form) return;

        const returnTo = window.location.pathname + window.location.search;
        let returnInput = form.querySelector('input[name="return_to"]');
        if (!returnInput) {
          returnInput = document.createElement('input');
          returnInput.type = 'hidden';
          returnInput.name = 'return_to';
          form.appendChild(returnInput);
        }
        returnInput.value = returnTo;
        form.submit();
      });
    });

    const provinceSelect = document.getElementById('addrProvince');
    const citySelect = document.getElementById('addrCity');
    const barangaySelect = document.getElementById('addrBarangay');
    const postalInput = document.getElementById('addrPostal');

    if (!provinceSelect || !citySelect || !barangaySelect) return;

    let locationData = { provinces: [] };

    function sortByName(items) {
      return [...items].sort(function (a, b) {
        return String(a.name).localeCompare(String(b.name), undefined, { sensitivity: 'base' });
      });
    }

    function normalizeBarangayEntry(item, fallbackPostal) {
      if (!item) return null;
      if (typeof item === 'string') {
        const name = item.trim();
        if (!name) return null;
        return { name: name, postal: fallbackPostal || '' };
      }
      if (typeof item === 'object') {
        const name = String(item.name || item.label || '').trim();
        if (!name) return null;
        return {
          name: name,
          postal: String(item.postal || fallbackPostal || '')
        };
      }
      return null;
    }

    function optionMarkup(value, label) {
      return '<option value="' + value + '">' + label + '</option>';
    }

    function resetSelect(select, placeholder) {
      if (!select) return;
      select.innerHTML = optionMarkup('', placeholder);
      select.disabled = true;
    }

    function populateCities(provinceName, optTargetCity, optTargetBarangay) {
      const province = (locationData.provinces || []).find(function (item) {
        return item.name === provinceName;
      });

      resetSelect(citySelect, 'Select City / Municipality');
      resetSelect(barangaySelect, 'Select Barangay');
      if (postalInput) postalInput.value = '';

      if (!province) return;

      const cities = sortByName(province.cities || []);
      cities.forEach(function (city) {
        citySelect.insertAdjacentHTML('beforeend', optionMarkup(city.name, city.name));
      });

      citySelect.disabled = false;
      const targetCity = optTargetCity || citySelect.dataset.selected || '';
      if (targetCity) {
        citySelect.value = targetCity;
        populateBarangays(provinceName, targetCity, optTargetBarangay);
      }
    }

    function populateBarangays(provinceName, cityName, optTargetBarangay) {
      const province = (locationData.provinces || []).find(function (item) {
        return item.name === provinceName;
      });

      resetSelect(barangaySelect, 'Select Barangay');
      if (postalInput) postalInput.value = '';

      if (!province) return;

      const city = (province.cities || []).find(function (item) {
        return item.name === cityName;
      });
      if (!city) return;

      const barangays = sortByName((city.barangays || [])
        .map(function (item) {
          return normalizeBarangayEntry(item, city.postal || '');
        })
        .filter(Boolean));

      barangays.forEach(function (barangay) {
        barangaySelect.insertAdjacentHTML('beforeend', optionMarkup(barangay.name, barangay.name));
      });

      barangaySelect.disabled = false;
      const targetBarangay = optTargetBarangay || barangaySelect.dataset.selected || '';
      if (targetBarangay) {
        barangaySelect.value = targetBarangay;
        const matched = barangays.find(function (item) {
          return item.name === targetBarangay;
        });
        if (matched && matched.postal && postalInput) {
          postalInput.value = matched.postal;
        }
      }
    }

    function populateProvinces(targetProvince, targetCity, targetBarangay) {
      provinceSelect.innerHTML = optionMarkup('', 'Select Province');
      const provinces = sortByName(locationData.provinces || []);
      provinces.forEach(function (province) {
        provinceSelect.insertAdjacentHTML('beforeend', optionMarkup(province.name, province.name));
      });

      provinceSelect.disabled = false;
      if (targetProvince) {
        provinceSelect.value = targetProvince;
        populateCities(targetProvince, targetCity, targetBarangay);
      } else {
        resetSelect(citySelect, 'Select City / Municipality');
        resetSelect(barangaySelect, 'Select Barangay');
        if (postalInput) postalInput.value = '';
      }
    }

    window.populateAddressLocationOptions = populateProvinces;

    provinceSelect.addEventListener('change', function () {
      const selectedProvince = provinceSelect.value;
      if (!selectedProvince) {
        resetSelect(citySelect, 'Select City / Municipality');
        resetSelect(barangaySelect, 'Select Barangay');
        if (postalInput) postalInput.value = '';
        return;
      }
      populateCities(selectedProvince);
    });

    citySelect.addEventListener('change', function () {
      const selectedProvince = provinceSelect.value;
      const selectedCity = citySelect.value;
      if (!selectedCity || !selectedProvince) {
        resetSelect(barangaySelect, 'Select Barangay');
        if (postalInput) postalInput.value = '';
        return;
      }
      populateBarangays(selectedProvince, selectedCity);
    });

    barangaySelect.addEventListener('change', function () {
      const selectedProvince = provinceSelect.value;
      const selectedCity = citySelect.value;
      const selectedBarangay = barangaySelect.value;
      if (!selectedBarangay || !selectedProvince || !selectedCity) {
        if (postalInput) postalInput.value = '';
        return;
      }

      const province = (locationData.provinces || []).find(function (item) {
        return item.name === selectedProvince;
      });
      const city = (province && province.cities || []).find(function (item) {
        return item.name === selectedCity;
      });
      const barangay = ((city && city.barangays || [])
        .map(function (item) {
          return normalizeBarangayEntry(item, city && city.postal ? city.postal : '');
        })
        .filter(Boolean))
        .find(function (item) {
          return item.name === selectedBarangay;
        });
      if (postalInput) postalInput.value = barangay && barangay.postal ? barangay.postal : '';
    });

    fetch('data/ph_locations.json')
      .then(function (response) {
        if (!response.ok) throw new Error('Unable to load Philippine location data.');
        return response.json();
      })
      .then(function (data) {
        locationData = data || { provinces: [] };
        populateProvinces();
      })
      .catch(function () {
        provinceSelect.innerHTML = optionMarkup('', 'Location data unavailable');
        provinceSelect.disabled = true;
        citySelect.disabled = true;
        barangaySelect.disabled = true;
      });
  });
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>