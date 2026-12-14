<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/header.php';

if (!store_is_logged_in()) {
  $currentUrl = 'checkout.php' . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '');
  header('Location: login.php?return_to=' . urlencode($currentUrl));
  exit;
}

$cart = store_cart_items();
if (empty($cart)) {
  $_SESSION['store_msg'] = 'Cart empty';
  header('Location: cart.php');
  exit;
}

// 1. FILTER SELECTIVE CHECKOUT PAYLOAD
$selected_indices = $_REQUEST['selected_items'] ?? [];
if (!empty($selected_indices)) {
  if (!is_array($selected_indices)) {
    $selected_indices = [$selected_indices];
  }
  // Convert to strings for exact match safety
  $safe_indices = array_map('strval', $selected_indices);
  $cart = array_filter($cart, function ($it) use ($safe_indices) {
    return isset($it['cart_index']) && in_array((string) $it['cart_index'], $safe_indices);
  });
}
if (empty($cart)) {
  $_SESSION['store_msg'] = 'No available items selected for checkout.';
  header('Location: cart.php');
  exit;
}


// Fetch items
$ids = array_unique(array_map(function ($item) {
  return (int) ($item['product_id'] ?? 0);
}, $cart));
$ids = array_filter($ids, function ($id) {
  return $id > 0;
});

if (!empty($ids)) {
  $placeholders = implode(',', array_fill(0, count($ids), '?'));
  $stmt = $conn->prepare("SELECT p.Product_ID, p.Product_Name, p.Selling_Price, p.Image_Path,
      COALESCE(vimg.variant_image, p.Image_Path) AS display_image
    FROM products p
    LEFT JOIN (
      SELECT pv.Product_ID, pv.Image AS variant_image
      FROM product_variants pv
      JOIN (
        SELECT Product_ID, MIN(Variant_ID) AS Variant_ID
        FROM product_variants
        GROUP BY Product_ID
      ) first_variant ON first_variant.Variant_ID = pv.Variant_ID
    ) vimg ON vimg.Product_ID = p.Product_ID
    WHERE p.Product_ID IN ($placeholders)");
  $stmt->execute($ids);
  $items = $stmt->fetchAll(PDO::FETCH_ASSOC | PDO::FETCH_UNIQUE);
} else {
  $items = [];
}

// Check latest stock valid proactively before proceeding
foreach ($cart as $item) {
  $pid = (int) ($item['product_id'] ?? 0);
  $q = (int) ($item['qty'] ?? 1);
  $vId = !empty($item['variant_id']) ? (int) $item['variant_id'] : null;

  $validation = store_validate_product_stock_request($conn, $pid, $vId, $q);
  if (!$validation['valid']) {
    $_SESSION['store_msg'] = 'Some items in your cart are no longer available or have insufficient stock. Please review your cart before proceeding.';
    header('Location: cart.php');
    exit;
  }
}

// Calculate total for display
$total = 0;
foreach ($cart as $item) {
  $pid = (int) ($item['product_id'] ?? 0);
  $q = (int) ($item['qty'] ?? 1);
  if (!isset($items[$pid]))
    continue;
  $total += $items[$pid]['Selling_Price'] * $q;
}

$cust = store_current_customer();
$custDetailsStmt = $conn->prepare("SELECT Contact_Number, Address, Delivery_Address, Address_Street, Address_Barangay, Address_City, Address_Province, Address_Postal FROM customer WHERE Customer_ID = ?");
$custDetailsStmt->execute([$_SESSION['customer_id']]);
$custInfo = $custDetailsStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$customerName = trim($cust['name'] ?? $_SESSION['customer_name'] ?? '');
$contactNumber = trim($custInfo['Contact_Number'] ?? '');
$deliveryAddress = trim($custInfo['Address'] ?? $custInfo['Delivery_Address'] ?? '');
$deliveryStreet = trim($custInfo['Address_Street'] ?? '');
$deliveryBarangay = trim($custInfo['Address_Barangay'] ?? '');
$deliveryCity = trim($custInfo['Address_City'] ?? '');
$deliveryProvince = trim($custInfo['Address_Province'] ?? '');
$deliveryPostal = trim($custInfo['Address_Postal'] ?? '');
$hasDeliveryInfo = !empty($customerName) && !empty($contactNumber) && !empty($deliveryStreet) && !empty($deliveryBarangay) && !empty($deliveryCity) && !empty($deliveryProvince) && !empty($deliveryPostal);
$formattedDeliveryAddress = trim(implode("\n", array_filter([
  $deliveryStreet,
  $deliveryBarangay . ', ' . $deliveryCity,
  $deliveryProvince . ', ' . $deliveryPostal,
], function ($part) {
  return $part !== '';
})));
?>

<div class="store-content">
  <!-- Styles exactly mapping the user preferences -->
  <style>
    .checkout-grid {
      display: grid;
      grid-template-columns: 1fr 400px;
      gap: 40px;
      margin-top: 20px;
      align-items: start;
    }

    @media (max-width: 900px) {
      .checkout-grid {
        grid-template-columns: 1fr;
      }
    }

    .chk-card {
      background: var(--bg-secondary);
      border: 1px solid var(--border-color);
      border-radius: var(--radius-lg);
      padding: 30px;
      margin-bottom: 30px;
    }

    .chk-title {
      font-size: 1.3rem;
      font-weight: 800;
      letter-spacing: -0.02em;
      margin-bottom: 24px;
      display: flex;
      align-items: center;
      gap: 10px;
      border-bottom: 1px solid var(--border-light);
      padding-bottom: 16px;
    }

    /* Payment Method Cards */
    .pm-grid {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 16px;
    }

    .pm-card {
      position: relative;
      border: 2px solid var(--border-color);
      border-radius: var(--radius-md);
      padding: 20px;
      cursor: pointer;
      transition: all 0.2s ease;
      display: flex;
      flex-direction: column;
      align-items: center;
      gap: 12px;
    }

    .pm-card:hover {
      border-color: rgba(255, 255, 255, 0.3);
      background: rgba(255, 255, 255, 0.02);
    }

    .pm-card input[type="radio"] {
      position: absolute;
      opacity: 0;
    }

    .pm-card.selected {
      border-color: var(--accent-primary);
      background: rgba(176, 0, 32, 0.05);
    }

    .pm-icon {
      font-size: 2rem;
      color: var(--text-primary);
    }

    .pm-card.selected .pm-icon {
      color: var(--accent-primary);
    }

    .pm-name {
      font-weight: 700;
      font-size: 1.05rem;
    }

    /* Order Summary Sub-items */
    .so-item {
      display: flex;
      align-items: center;
      gap: 16px;
      margin-bottom: 16px;
      padding-bottom: 16px;
      border-bottom: 1px solid var(--border-light);
    }

    .so-img {
      width: 60px;
      height: 60px;
      background: rgba(255, 255, 255, 0.05);
      border-radius: 8px;
      border: 1px solid var(--border-color);
      padding: 4px;
    }

    .so-img img {
      width: 100%;
      height: 100%;
      object-fit: contain;
    }

    .so-details p {
      margin: 0;
      font-weight: 700;
      font-size: 0.95rem;
    }

    .so-details small {
      color: var(--text-muted);
      font-size: 0.8rem;
    }

    .so-price {
      margin-left: auto;
      font-weight: 800;
      font-size: 1rem;
    }

    .so-total-row {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-top: 10px;
      font-size: 1.4rem;
      font-weight: 800;
      color: var(--text-primary);
    }

    .delivery-info-row {
      display: flex;
      justify-content: space-between;
      gap: 16px;
      margin-bottom: 14px;
      align-items: flex-start;
    }

    .delivery-info-row .data-label {
      color: var(--text-muted);
      font-weight: 600;
      width: 35%;
    }

    .delivery-info-row .data-val {
      color: var(--text-primary);
      font-weight: 700;
      width: 65%;
      text-align: right;
      white-space: pre-wrap;
    }

    .delivery-summary {
      border: 1px solid var(--border-color);
      border-radius: var(--radius-md);
      background: rgba(255, 255, 255, 0.03);
      padding: 18px;
      margin-top: 12px;
    }

    .delivery-summary-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 12px;
      margin-bottom: 14px;
    }

    .delivery-summary-title {
      font-size: 1rem;
      font-weight: 800;
      color: var(--text-primary);
    }

    .delivery-summary-grid {
      display: grid;
      gap: 12px;
    }

    .delivery-summary-row {
      display: grid;
      grid-template-columns: 120px 1fr;
      gap: 12px;
      align-items: start;
    }

    .delivery-summary-row .label {
      color: var(--text-muted);
      font-weight: 700;
      font-size: 0.9rem;
    }

    .delivery-summary-row .value {
      color: var(--text-primary);
      font-weight: 700;
      font-size: 0.95rem;
      line-height: 1.5;
      white-space: pre-wrap;
    }

    .delivery-form-message {
      margin-top: 12px;
      padding: 10px 12px;
      border-radius: var(--radius-sm);
      display: none;
      font-size: 0.92rem;
      font-weight: 700;
    }

    .delivery-form-message.error {
      background: rgba(239, 68, 68, 0.12);
      color: #fca5a5;
      border: 1px solid rgba(239, 68, 68, 0.28);
    }

    .delivery-form-message.success {
      background: rgba(34, 197, 94, 0.12);
      color: #bbf7d0;
      border: 1px solid rgba(34, 197, 94, 0.28);
    }

    .location-search-field,
    .location-select {
      width: 100%;
      padding: 12px 14px;
      border-radius: var(--radius-md);
      border: 1px solid var(--border-color);
      background: var(--bg-primary);
      color: var(--text-primary);
      font-size: 0.96rem;
      outline: none;
      transition: border-color 0.2s ease;
    }

    .location-search-field:focus,
    .location-select:focus {
      border-color: var(--accent-primary);
    }

    .location-select:disabled {
      opacity: 0.6;
      cursor: not-allowed;
    }

    .location-loading {
      margin: 8px 0 0;
      color: var(--text-muted);
      font-size: 0.85rem;
      font-weight: 700;
    }

    .delivery-error {
      background: rgba(239, 68, 68, 0.08);
      color: #b91c1c;
      border: 1px solid rgba(239, 68, 68, 0.17);
      padding: 12px 16px;
      border-radius: 12px;
      margin-bottom: 20px;
      font-size: 0.95rem;
    }

    .delivery-edit-form {
      background: rgba(255, 255, 255, 0.03);
      border: 1px solid var(--border-color);
      border-radius: var(--radius-md);
      padding: 20px;
      margin-top: 16px;
    }

    .delivery-edit-form .form-group {
      display: grid;
      gap: 8px;
      margin-bottom: 16px;
    }

    .delivery-edit-form label {
      font-weight: 700;
      color: var(--text-secondary);
      font-size: 0.95rem;
    }

    .delivery-edit-form input,
    .delivery-edit-form textarea {
      width: 100%;
      padding: 10px 14px;
      border: 1px solid var(--border-color);
      border-radius: var(--radius-sm);
      background: var(--bg-primary);
      color: var(--text-primary);
    }

    .delivery-edit-form textarea {
      min-height: 90px;
      resize: vertical;
    }

    .delivery-edit-toggle {
      margin-top: 16px;
      display: inline-flex;
      align-items: center;
      gap: 8px;
    }
  </style>

  <div class="store-section-header">
    <h2><i class="fas fa-lock"></i> Secure Checkout</h2>
    <div class="store-section-line"></div>
  </div>

  <form id="checkoutForm" action="payment.php" method="POST">

    <!-- Forward the exact item indices -->
    <?php
    $safe_indices = array_map('strval', $selected_indices);
    foreach ($safe_indices as $idx):
      ?>
      <input type="hidden" name="selected_items[]" value="<?= htmlspecialchars($idx) ?>">
    <?php endforeach; ?>

    <div class="checkout-grid">

      <!-- LEFT COL: Methods & Customer Details -->
      <div class="chk-left">
        <div class="chk-card">
          <div class="chk-title"><i class="fas fa-wallet"></i> 1. Payment Method</div>
          <p style="color:var(--text-secondary); font-size:0.95rem; margin-bottom:20px;">Please select your preferred
            payment gateway. You will be redirected to process the transaction.</p>

          <div class="pm-grid">
            <label class="pm-card" id="pm_gcash">
              <input type="radio" name="payment_method" value="GCash" required onchange="selectPayment('pm_gcash')">
              <i class="fas fa-mobile-alt pm-icon"></i>
              <span class="pm-name">GCash</span>
            </label>
            <label class="pm-card" id="pm_paymaya">
              <input type="radio" name="payment_method" value="PayMaya" required onchange="selectPayment('pm_paymaya')">
              <i class="far fa-credit-card pm-icon"></i>
              <span class="pm-name">PayMaya</span>
            </label>
          </div>
        </div>

        <script>
          function selectPayment(choiceId) {
            document.querySelectorAll('.pm-card').forEach(el => el.classList.remove('selected'));
            document.getElementById(choiceId).classList.add('selected');
            const proceedBtn = document.getElementById('btnProceed');
            if (proceedBtn && !proceedBtn.disabled) {
              proceedBtn.style.opacity = '1';
              proceedBtn.style.cursor = 'pointer';
            }
          }

          function setDeliveryNotice(message, type) {
            const notice = document.getElementById('deliveryFormMessage');
            if (!notice) {
              return;
            }
            notice.textContent = message;
            notice.className = 'delivery-form-message ' + type;
            notice.style.display = 'block';
          }

          function setProceedButtonState(enabled) {
            const proceedBtn = document.getElementById('btnProceed');
            if (!proceedBtn) {
              return;
            }
            proceedBtn.disabled = !enabled;
            proceedBtn.style.opacity = enabled ? '1' : '0.4';
            proceedBtn.style.cursor = enabled ? 'pointer' : 'not-allowed';
          }

          document.addEventListener('DOMContentLoaded', function () {
            const editBtn = document.getElementById('editDeliveryBtn');
            const editFormWrap = document.getElementById('deliveryEditForm');
            const summaryContainer = document.getElementById('deliverySummary');
            const btnProceed = document.getElementById('btnProceed');
            const btnSave = document.getElementById('btnSaveDelivery');
            const noInfoBanner = document.getElementById('deliveryNoBanner');
            const hasDelivery = <?= $hasDeliveryInfo ? 'true' : 'false' ?>;

            // ── helpers ────────────────────────────────────────────────
            function showSummary() {
              if (editFormWrap) editFormWrap.style.display = 'none';
              if (summaryContainer) summaryContainer.style.display = 'block';
              if (noInfoBanner) noInfoBanner.style.display = 'none';
            }
            function showForm() {
              if (editFormWrap) editFormWrap.style.display = 'block';
              if (summaryContainer) summaryContainer.style.display = 'none';
            }

            // ── initial state ──────────────────────────────────────────
            if (hasDelivery) { showSummary(); } else { showForm(); }
            setProceedButtonState(hasDelivery);

            // ── Edit button: fetch fresh DB data then show form ────────
            if (editBtn) {
              editBtn.addEventListener('click', async function () {
                editBtn.disabled = true;
                editBtn.textContent = 'Loading...';
                try {
                  const res = await fetch('get_delivery_info.php', { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                  const data = await res.json().catch(function () { return {}; });
                  if (data.success) {
                    // Repopulate static fields immediately
                    const phoneField = document.querySelector('[name="phone"]');
                    const streetField = document.querySelector('[name="addr_street"]');
                    if (phoneField) phoneField.value = data.contact_number || '';
                    if (streetField) streetField.value = data.address_street || '';
                    // Cascade province → city → barangay using the global exposed function
                    if (typeof window._populateProvincesForEdit === 'function') {
                      window._populateProvincesForEdit(
                        data.address_province || '',
                        data.address_city || '',
                        data.address_barangay || ''
                      );
                    } else {
                      // Location data not loaded yet — just update the dataset so it loads correctly
                      const ps = document.getElementById('provinceSelect');
                      const cs = document.getElementById('citySelect');
                      const bs = document.getElementById('barangaySelect');
                      if (ps) ps.dataset.selected = data.address_province || '';
                      if (cs) cs.dataset.selected = data.address_city || '';
                      if (bs) bs.dataset.selected = data.address_barangay || '';
                    }
                    const postalInput = document.getElementById('addrPostal');
                    if (postalInput && data.address_postal) postalInput.value = data.address_postal;
                  }
                } catch (e) { /* silently ignore – form will still show with whatever was there */ }
                editBtn.disabled = false;
                editBtn.textContent = 'Edit Delivery Information';
                showForm();
              });
            }

            // ── Save button: AJAX save without page reload ─────────────
            if (btnSave) {
              btnSave.addEventListener('click', async function () {
                // Collect field values manually (no inner form element)
                const phone = (document.querySelector('[name="phone"]')?.value || '').trim();
                const street = (document.querySelector('[name="addr_street"]')?.value || '').trim();
                const province = (document.getElementById('provinceSelect')?.value || '').trim();
                const city = (document.getElementById('citySelect')?.value || '').trim();
                const barangay = (document.getElementById('barangaySelect')?.value || '').trim();
                const postal = (document.getElementById('addrPostal')?.value || '').trim();
                const fullName = (document.querySelector('[name="full_name"]')?.value || '').trim();

                // Client-side validation
                if (!phone || !street || !province || !city || !barangay || !postal) {
                  setDeliveryNotice('Please complete all required delivery fields before saving.', 'error');
                  return;
                }
                if (!/^09\d{9}$/.test(phone)) {
                  setDeliveryNotice('Please enter a valid contact number in the format 09XXXXXXXXX.', 'error');
                  return;
                }
                if (!/^\d{4,5}$/.test(postal)) {
                  setDeliveryNotice('Please select a valid barangay to populate the postal code.', 'error');
                  return;
                }

                btnSave.disabled = true;
                btnSave.textContent = 'Saving...';

                try {
                  const fd = new FormData();
                  fd.append('full_name', fullName);
                  fd.append('phone', phone);
                  fd.append('addr_street', street);
                  fd.append('addr_barangay', barangay);
                  fd.append('addr_city', city);
                  fd.append('addr_province', province);
                  fd.append('addr_postal', postal);

                  const response = await fetch('save_delivery.php', {
                    method: 'POST',
                    body: fd,
                    headers: { 'X-Requested-With': 'XMLHttpRequest' }
                  });

                  const payload = await response.json().catch(function () {
                    return { success: false, message: 'Unable to save delivery information.' };
                  });

                  if (!payload.success) {
                    setDeliveryNotice(payload.message || 'Unable to save delivery information.', 'error');
                    return;
                  }

                  // Update summary display with returned values
                  const elName = document.getElementById('summaryCustomerName');
                  const elPhone = document.getElementById('summaryContactNumber');
                  const elAddr = document.getElementById('summaryDeliveryAddress');
                  if (elName) elName.textContent = payload.customer_name || fullName || 'Customer';
                  if (elPhone) elPhone.textContent = payload.contact_number || phone || 'No contact number saved';
                  if (elAddr) elAddr.textContent = payload.address || 'No delivery address saved';

                  setProceedButtonState(true);
                  showSummary();
                  // Show brief success toast below the summary
                  const toast = document.getElementById('deliverySaveToast');
                  if (toast) {
                    toast.textContent = payload.message || 'Delivery information saved successfully.';
                    toast.style.display = 'block';
                    setTimeout(function () { toast.style.display = 'none'; }, 4000);
                  }

                } catch (error) {
                  setDeliveryNotice('Unable to save delivery information. Please try again.', 'error');
                } finally {
                  btnSave.disabled = false;
                  btnSave.textContent = 'Save Delivery Information';
                }
              });
            }
          });
        </script>

        <div class="chk-card">
          <div class="chk-title"><i class="fas fa-shipping-fast"></i> 2. Delivery Information</div>
          <p style="font-size:0.95rem; color:var(--text-muted); margin-bottom:12px;">Contact details are fetched from
            your secure account profile, but you can edit them before checkout.</p>
          <div style="font-weight:700; color:var(--text-primary); font-size:1.1rem; margin-bottom:4px;">
            <?= htmlspecialchars($customerName ?: ($cust['name'] ?? 'User')) ?>
          </div>
          <div style="color:var(--text-secondary); font-size:0.95rem;"><i class="fas fa-envelope"
              style="margin-right:6px;"></i><?= htmlspecialchars($cust['email'] ?? '') ?></div>

          <div id="deliverySummary" class="delivery-summary"
            style="display: <?= $hasDeliveryInfo ? 'block' : 'none' ?>;">
            <div class="delivery-summary-header">
              <div class="delivery-summary-title">Delivery Information</div>
              <button type="button" class="btn secondary delivery-edit-toggle" id="editDeliveryBtn">
                Edit Delivery Information
              </button>
            </div>
            <div class="delivery-summary-grid">
              <div class="delivery-summary-row">
                <span class="label">Customer Name</span>
                <span class="value"
                  id="summaryCustomerName"><?= htmlspecialchars($customerName ?: ($cust['name'] ?? 'Customer')) ?></span>
              </div>
              <div class="delivery-summary-row">
                <span class="label">Contact Number</span>
                <span class="value"
                  id="summaryContactNumber"><?= htmlspecialchars($contactNumber ?: 'No contact number saved') ?></span>
              </div>
              <div class="delivery-summary-row">
                <span class="label">Delivery Address</span>
                <span class="value"
                  id="summaryDeliveryAddress"><?= htmlspecialchars($formattedDeliveryAddress ?: 'No delivery address saved') ?></span>
              </div>
            </div>
            <div id="deliverySaveToast" class="delivery-form-message success" style="display:none; margin-top:12px;">
            </div>
          </div>

          <?php if (!$hasDeliveryInfo): ?>
            <div class="delivery-error" id="deliveryNoBanner">No valid delivery information has been saved yet. Please
              complete the form below and save your delivery information before proceeding.</div>
          <?php endif; ?>

          <div id="deliveryEditForm" class="delivery-edit-form"
            style="display: <?= $hasDeliveryInfo ? 'none' : 'block' ?>;">
            <!-- NOTE: No <form> wrapper here; submission is handled via AJAX to avoid nested form issues -->
            <div class="form-group">
              <label>Customer Name</label>
              <input type="text" name="full_name" readonly
                value="<?= htmlspecialchars($customerName ?: ($cust['name'] ?? '')) ?>">
            </div>

            <div class="form-group">
              <label>Contact Number</label>
              <input type="text" name="phone" placeholder="09XXXXXXXXX" value="<?= htmlspecialchars($contactNumber) ?>">
            </div>

            <div class="form-group">
              <label>Province</label>
              <input type="text" id="provinceSearch" class="location-search-field" placeholder="Search province..."
                autocomplete="off">
              <select id="provinceSelect" name="addr_province" class="location-select"
                data-selected="<?= htmlspecialchars($deliveryProvince) ?>" style="margin-top:10px;">
                <option value="">Select Province</option>
              </select>
              <p class="location-loading" id="locationLoading">Loading Philippine locations...</p>
            </div>

            <div class="form-group">
              <label>City / Municipality</label>
              <select id="citySelect" name="addr_city" class="location-select"
                data-selected="<?= htmlspecialchars($deliveryCity) ?>" disabled>
                <option value="">Select City / Municipality</option>
              </select>
            </div>

            <div class="form-group">
              <label>Barangay</label>
              <select id="barangaySelect" name="addr_barangay" class="location-select"
                data-selected="<?= htmlspecialchars($deliveryBarangay) ?>" disabled>
                <option value="">Select Barangay</option>
              </select>
            </div>

            <div class="form-group">
              <label>Postal Code</label>
              <input type="text" id="addrPostal" name="addr_postal" placeholder="e.g. 1200"
                value="<?= htmlspecialchars($deliveryPostal) ?>" readonly>
            </div>

            <div class="form-group">
              <label>Street / House No.</label>
              <textarea name="addr_street"
                placeholder="e.g. 123 Rizal St."><?= htmlspecialchars($deliveryStreet) ?></textarea>
            </div>

            <div id="deliveryFormMessage" class="delivery-form-message"></div>
            <button type="button" id="btnSaveDelivery" class="btn" style="width:100%; margin-top:0;">Save Delivery
              Information</button>
          </div>
        </div>
      </div>

      <?php $locationData = function_exists('store_load_ph_locations') ? store_load_ph_locations() : ['provinces' => []]; ?>
      <script>
        window.phLocationsData = <?= json_encode($locationData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
      </script>
      <script>
        // Expose location cascade functions globally so the Edit-Delivery AJAX handler can call them
        window._locationData = { provinces: [] };
        window._populateCitiesForEdit = null;
        window._populateBarangaysForEdit = null;

        document.addEventListener('DOMContentLoaded', function () {
          const provinceSearch = document.getElementById('provinceSearch');
          const provinceSelect = document.getElementById('provinceSelect');
          const citySelect = document.getElementById('citySelect');
          const barangaySelect = document.getElementById('barangaySelect');
          const postalInput = document.getElementById('addrPostal');
          const locationLoading = document.getElementById('locationLoading');

          if (!provinceSelect || !citySelect || !barangaySelect || !provinceSearch) {
            return;
          }

          let locationData = (window.phLocationsData && Array.isArray(window.phLocationsData.provinces) && window.phLocationsData.provinces.length > 0)
            ? window.phLocationsData
            : { provinces: [] };

          function sortByName(items) {
            return [...items].sort(function (a, b) {
              return String(a.name).localeCompare(String(b.name), undefined, { sensitivity: 'base' });
            });
          }

          function optionMarkup(value, label) {
            const escapeOptionText = function (text) {
              return String(text)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
            };
            return '<option value="' + escapeOptionText(value) + '">' + escapeOptionText(label) + '</option>';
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

          function setLoadingState(isLoading) {
            if (locationLoading) {
              locationLoading.style.display = isLoading ? 'block' : 'none';
            }
          }

          function resetSelect(select, placeholder) {
            select.innerHTML = optionMarkup('', placeholder);
            select.disabled = true;
          }

          function applyProvinceFilter() {
            const query = provinceSearch.value.trim().toLowerCase();
            const options = Array.from(provinceSelect.options);
            options.forEach(function (option) {
              if (!option.value) { option.hidden = false; return; }
              const text = (option.text || '').toLowerCase();
              option.hidden = query !== '' && !text.includes(query);
            });
          }

          // populateCities: provinceName required, optTargetCity optional (for edit repopulation)
          function populateCities(provinceName, optTargetCity, optTargetBarangay) {
            const province = (locationData.provinces || []).find(function (item) {
              return item.name === provinceName || item.name.toLowerCase() === (provinceName || '').toLowerCase();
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
              let matchedCity = cities.find(function (c) {
                return c.name === targetCity || c.name.toLowerCase() === targetCity.toLowerCase();
              });
              if (matchedCity) {
                citySelect.value = matchedCity.name;
                populateBarangays(province.name, matchedCity.name, optTargetBarangay);
              } else {
                citySelect.value = targetCity;
              }
            }
          }

          // populateBarangays: supports optional target barangay for edit repopulation
          function populateBarangays(provinceName, cityName, optTargetBarangay) {
            const province = (locationData.provinces || []).find(function (item) {
              return item.name === provinceName || item.name.toLowerCase() === (provinceName || '').toLowerCase();
            });
            resetSelect(barangaySelect, 'Select Barangay');
            if (postalInput) postalInput.value = '';
            if (!province) return;
            const city = (province.cities || []).find(function (item) {
              return item.name === cityName || item.name.toLowerCase() === (cityName || '').toLowerCase();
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
              let matchedBarangay = barangays.find(function (item) {
                return item.name === targetBarangay || item.name.toLowerCase() === targetBarangay.toLowerCase();
              });
              if (matchedBarangay) {
                barangaySelect.value = matchedBarangay.name;
                if (matchedBarangay.postal && postalInput) postalInput.value = matchedBarangay.postal;
              } else {
                barangaySelect.value = targetBarangay;
              }
            }
          }

          function populateProvinces(targetProvince, targetCity, targetBarangay) {
            if ((locationData.provinces || []).length > 0) {
              const currentVal = provinceSelect.value;
              provinceSelect.innerHTML = optionMarkup('', 'Select Province');
              const provinces = sortByName(locationData.provinces || []);
              provinces.forEach(function (province) {
                provinceSelect.insertAdjacentHTML('beforeend', optionMarkup(province.name, province.name));
              });
              if (currentVal) provinceSelect.value = currentVal;
            }
            const prov = targetProvince || provinceSelect.dataset.selected || provinceSelect.value || '';
            provinceSearch.value = '';
            applyProvinceFilter();
            provinceSelect.disabled = false;
            if (prov) {
              let matchedProv = (locationData.provinces || []).find(function (p) {
                return p.name === prov || p.name.toLowerCase() === prov.toLowerCase();
              });
              if (matchedProv) {
                provinceSelect.value = matchedProv.name;
                populateCities(matchedProv.name, targetCity, targetBarangay);
              } else {
                provinceSelect.value = prov;
                resetSelect(citySelect, 'Select City / Municipality');
                resetSelect(barangaySelect, 'Select Barangay');
              }
            } else {
              resetSelect(citySelect, 'Select City / Municipality');
              resetSelect(barangaySelect, 'Select Barangay');
            }
          }

          // Expose for edit-button handler
          window._populateCitiesForEdit = populateCities;
          window._populateBarangaysForEdit = populateBarangays;
          window._populateProvincesForEdit = populateProvinces;

          provinceSearch.addEventListener('input', applyProvinceFilter);
          provinceSelect.addEventListener('change', function () {
            const selectedProvince = provinceSelect.value;
            if (!selectedProvince) {
              resetSelect(citySelect, 'Select City / Municipality');
              resetSelect(barangaySelect, 'Select Barangay');
              postalInput.value = '';
              return;
            }
            populateCities(selectedProvince);
          });

          citySelect.addEventListener('change', function () {
            const selectedProvince = provinceSelect.value;
            const selectedCity = citySelect.value;
            if (!selectedCity || !selectedProvince) {
              resetSelect(barangaySelect, 'Select Barangay');
              postalInput.value = '';
              return;
            }
            populateBarangays(selectedProvince, selectedCity);
          });

          barangaySelect.addEventListener('change', function () {
            const selectedProvince = provinceSelect.value;
            const selectedCity = citySelect.value;
            const selectedBarangay = barangaySelect.value;
            if (!selectedBarangay || !selectedProvince || !selectedCity) {
              postalInput.value = '';
              return;
            }
            const province = (locationData.provinces || []).find(function (item) {
              return item.name === selectedProvince || item.name.toLowerCase() === selectedProvince.toLowerCase();
            });
            const city = (province && province.cities || []).find(function (item) {
              return item.name === selectedCity || item.name.toLowerCase() === selectedCity.toLowerCase();
            });
            const barangays = city ? (city.barangays || []).map(function (item) {
              return normalizeBarangayEntry(item, city.postal || '');
            }).filter(Boolean) : [];
            const barangay = barangays.find(function (item) {
              return item.name === selectedBarangay || item.name.toLowerCase() === selectedBarangay.toLowerCase();
            });
            postalInput.value = barangay && barangay.postal ? barangay.postal : (city && city.postal ? city.postal : '');
          });

          setLoadingState(false);
          populateProvinces();

          if (!locationData.provinces || locationData.provinces.length === 0) {
            setLoadingState(true);
            fetch('data/ph_locations.json')
              .then(function (response) {
                if (!response.ok) {
                  throw new Error('Unable to load location data.');
                }
                return response.json();
              })
              .then(function (data) {
                locationData = data || { provinces: [] };
                populateProvinces();
                setLoadingState(false);
              })
              .catch(function () {
                provinceSelect.disabled = false;
                setLoadingState(false);
              });
          }
        });
      </script>

      <!-- RIGHT COL: Order Summary Output -->
      <div class="chk-right">
        <div class="chk-card" style="position:sticky; top:100px;">
          <div class="chk-title"><i class="fas fa-receipt"></i> Order Summary</div>

          <div style="max-height:350px; overflow-y:auto; padding-right:10px; margin-bottom:20px;">
            <?php foreach ($cart as $item):
              $pid = (int) ($item['product_id'] ?? 0);
              if (!isset($items[$pid]))
                continue;
              $it = $items[$pid];
              $q = (int) ($item['qty'] ?? 1);

              $variantLabel = '';
              if (!empty($item['variant_id'])) {
                $variantStmt = $conn->prepare("SELECT COALESCE(s.Size, '') AS size_name, COALESCE(c.Color_Name, '') AS color_name
                    FROM product_variants pv
                    LEFT JOIN sizes s ON pv.Size_ID = s.Size_ID
                    LEFT JOIN colors c ON pv.Color_ID = c.Color_ID
                    WHERE pv.Variant_ID = ?");
                $variantStmt->execute([(int) $item['variant_id']]);
                $variantInfo = $variantStmt->fetch(PDO::FETCH_ASSOC);
                if ($variantInfo) {
                  $variantLabel = trim((($variantInfo['size_name'] ?? '') . (!empty($variantInfo['size_name']) && !empty($variantInfo['color_name']) ? ' / ' : '') . ($variantInfo['color_name'] ?? '')));
                }
              }
              $img = store_resolve_product_image_url($item['variant_image'] ?? '', $it['display_image'] ?? $it['Image_Path'] ?? '');
              ?>
              <div class="so-item">
                <div class="so-img"><img src="<?= htmlspecialchars($img) ?>" alt="Product"
                    onerror="this.onerror=null;this.src='/INVENTORY_SYSTEM/IMAGES/placeholder.png';"></div>
                <div class="so-details">
                  <p><?= htmlspecialchars($it['Product_Name']) ?></p>
                  <small>Qty: <?= $q ?>   <?= $variantLabel ? '| ' . htmlspecialchars($variantLabel) : '' ?></small>
                </div>
                <div class="so-price">₱<?= number_format($it['Selling_Price'] * $q, 2) ?></div>
              </div>
            <?php endforeach; ?>
          </div>

          <div style="border-top:2px dashed var(--border-color); padding-top:20px; margin-bottom:24px;">
            <div class="so-total-row"><span>Total</span> <span>₱<?= number_format($total, 2) ?></span></div>
          </div>

          <button id="btnProceed" type="submit" class="btn"
            style="width:100%; justify-content:center; padding:16px; font-size:1.05rem; text-transform:uppercase; letter-spacing:0.05em; opacity:0.5; cursor:not-allowed;"
            disabled><i class="fas fa-lock"></i> Proceed to Payment</button>

          <div style="text-align:center; margin-top:16px;">
            <a href="cart.php"
              style="color:var(--text-muted); font-size:0.9rem; font-weight:600; text-decoration:none;"><i
                class="fas fa-arrow-left"></i> Return to Cart</a>
          </div>
        </div>
      </div>

    </div>
  </form>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>