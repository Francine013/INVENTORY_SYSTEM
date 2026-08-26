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
  $stmt->execute(array_values($ids));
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
$custDetailsStmt = $conn->prepare("SELECT Full_Name, Contact_Number, Email FROM customer WHERE Customer_ID = ?");
$custDetailsStmt->execute([$_SESSION['customer_id']]);
$custInfo = $custDetailsStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$customerName = trim($cust['name'] ?? $custInfo['Full_Name'] ?? '');

require_once dirname(__DIR__) . '/includes/loyalty_helper.php';
$loyalty = getCustomerLoyalty($_SESSION['customer_id'], $conn);
$points_to_earn = floor($total / 100);

ensureSingleDefaultAddress($conn, (int) $_SESSION['customer_id']);

$addrStmt = $conn->prepare("SELECT * FROM customer_addresses WHERE Customer_ID = ? ORDER BY Is_Default DESC, Created_At DESC");
$addrStmt->execute([$_SESSION['customer_id']]);
$customerAddresses = $addrStmt->fetchAll(PDO::FETCH_ASSOC);
$hasDeliveryInfo = !empty($customerAddresses);

// Determine the actual default address (falls back to the first address if none is flagged default)
$defaultAddressId = 0;
foreach ($customerAddresses as $a) {
  if (!empty($a['Is_Default'])) {
    $defaultAddressId = (int) $a['Address_ID'];
    break;
  }
}
if ($defaultAddressId === 0 && !empty($customerAddresses)) {
  $defaultAddressId = (int) $customerAddresses[0]['Address_ID'];
}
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
      background: TRANSPARENT !important;
      padding: 30px;
      margin-bottom: 30px;

    }

    .ord-summary {
     background: #0C090A !important;
     border: 1px solid #4D4D4F;
    border-radius: var(--radius-md);
     padding: 30px;
     margin-bottom: 30px;
     height: 650px;
    display: flex;
     flex-direction: column;
    }

    .chk-title {
       width: 100%;
    font-size: 1.1rem;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: 0.1em;
    color: var(--text-secondary);
    margin-bottom: 16px;
    border-bottom: 1px solid var(--border-color);
    padding-bottom: 10px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    }

    .delivery-divider {
    width: 100%;
    border-bottom: 1px solid var(--border-color);
    margin-top: 12px;
    margin-bottom: 16px;
}

.checkout-scroll {
     height: 800px;
  max-height: 800px;
  overflow-y: auto;
  background: transparent;
  padding: 24px;
  box-sizing: border-box;
}
.checkout-scroll .chk-card + .chk-card {
    margin-top: 0;
    padding-top: 24px;
    border-top: 1px solid var(--border-color);
}

.checkout-scroll::-webkit-scrollbar {
    width: 8px;
}

.checkout-scroll::-webkit-scrollbar-thumb {
    background: #CFCFCF;
    border-radius: 10px;
    min-height: 30px;
}

.checkout-scroll::-webkit-scrollbar-thumb:hover {
    background: #D10A2C;
}

.checkout-scroll::-webkit-scrollbar-track {
    background: transparent;
}

    /* Payment Method Cards */
    .pm-grid {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 16px;
    }

    .pm-card {
    position: relative;
    border: 1px solid #4D4D4F;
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
  border-color: #D90429;
  background: hsla(0, 78%, 72%, 0.02);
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
      border-radius: 0;
      border: 1px solid var(--border-color);
      padding: 4px;
    }

    .so-img img {
      width: 100%;
     height: 100%;
     object-fit: fill;
    }
    
    .so-details p {
      margin: 0;
      font-weight: 600;
      font-size: 0.95rem;
    }

    .so-details small {
      color: var(--text-secondary);
      font-size: 0.8rem;
    }

    .so-price {
      margin-left: auto;
      font-weight: 800;
      font-size:0.851rem;
    }

    .so-total-row {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-top: 10px;
      font-size: 0.95rem;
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
    .ord-summary div[style*="overflow-y:auto"]::-webkit-scrollbar {
  width: 8px;
}

.ord-summary div[style*="overflow-y:auto"]::-webkit-scrollbar-thumb {
  background: #CFCFCF;
  border-radius: 10px;
}

.ord-summary div[style*="overflow-y:auto"]::-webkit-scrollbar-thumb:hover {
  background: #D10A2C;
}

.ord-summary div[style*="overflow-y:auto"]::-webkit-scrollbar-track {
  background: transparent;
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
    
      <div class="chk-left">
        <div class="checkout-scroll">
        <div class="chk-card">
          <div class="chk-title"> PAYMENT METHOD</div>
          <p style="color:var(--text-secondary); font-size:0.85rem; margin-bottom:20px;">Please select your preferred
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

          <!-- Shipping Fee Notice -->
          <div
            style="margin-top:18px; background:rgba(245,158,11,0.08); border:1px solid rgba(245,158,11,0.35); border-radius:var(--radius-sm); padding:14px 16px; display:flex; align-items:flex-start; gap:12px;">
            <i class="fas fa-truck" style="color:#f59e0b; font-size:0.85rem; margin-top:2px; flex-shrink:0;"></i>
            <div>
              <div style="font-weight:800; color:#f59e0b; font-size:0.75rem; margin-bottom:4px;">SHIPPING FEE NOTICE
              </div>
              <div style="font-size:0.80rem; color:var(--text-secondary); line-height:1.6;">
                Shipping fee is <strong style="color:var(--text-primary);">Cash on Delivery (COD)</strong> and depends
                on your delivery location.
                You will be <strong style="color:var(--text-primary);">notified of the exact shipping fee</strong> once
                your order is marked <em>Out for Delivery</em>. 
              </div>
            </div>
          </div>
        </div>

        <script>
          function checkBothSelected() {
            const paymentSelected = document.querySelector('input[name="payment_method"]:checked');
            const addressSelected = document.querySelector('input[name="selected_address_id"]:checked');
            setProceedButtonState(!!(paymentSelected && addressSelected));
          }

          function selectPayment(choiceId) {
            document.querySelectorAll('.pm-card:not(.addr-card)').forEach(el => el.classList.remove('selected'));
            document.getElementById(choiceId).classList.add('selected');
            checkBothSelected();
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
            if (!proceedBtn) return;
            proceedBtn.disabled = !enabled;
            proceedBtn.style.opacity = enabled ? '1' : '0.4';
            proceedBtn.style.cursor = enabled ? 'pointer' : 'not-allowed';
          }

          function selectAddress(addressId) {
            document.querySelectorAll('.addr-card').forEach(el => el.classList.remove('selected'));
            document.getElementById('addr_' + addressId).classList.add('selected');
            checkBothSelected();
          }

          document.addEventListener('DOMContentLoaded', function () {
            // Check if there is an initially selected address
            checkBothSelected();
          });
        </script>

        <style>
          .addr-card {
          position: relative;
          display: flex;
          align-items: flex-start;
          text-align: left;
          padding: 14px 16px;
          gap: 10px; 
        }

         .addr-card input[type="radio"] {             
          position: absolute;             
          opacity: 0;          
         }

        </style>

        <div class="chk-card">
          <div class="chk-title" style="justify-content: space-between; border-bottom: none; padding-bottom: 0; margin-bottom: 0;">
            <div>Delivery Information</div>
            <a href="profile.php?return_to=checkout.php" class="btn secondary"
              style="font-size: 0.60rem; padding: 6px 12px; font-weight: 600;"><i class="fas fa-edit"></i> Manage
              Addresses</a>
          </div>

     <div class="delivery-divider"></div>

<div style="border-bottom: 1px solid var(--border-light); margin-bottom: 20px; padding-bottom: 0;">

  <p style="font-size:0.80rem; color:var(--text-secondary); margin-bottom:12px;">
    Contact details are fetched from your account. Select an address below.
  </p>

<div style="margin-bottom:16px; width:100%;">

  <div style="display:grid; grid-template-columns: 1fr 1fr; align-items:center; margin-bottom:8px; width:100%;">
    <div style="font-size: 0.85rem; font-weight:700; color:var(--text-secondary);">
      NAME:
    </div>

    <div style="font-weight:600; color:var(--text-primary); text-align:right;">
      <?= htmlspecialchars($customerName ?: ($cust['name'] ?? 'User')) ?>
    </div>
  </div>

  <div style="display:grid; grid-template-columns: 1fr 1fr; align-items:center; width:100%;">
    <div style="font-weight:600; color:var(--text-secondary);">
      EMAIL:
    </div>

    <div style="color:var(--text-secondary); text-align:right;">
      <?= htmlspecialchars($custInfo['Email'] ?? $cust['email'] ?? '') ?>
    </div>
  </div>

</div>

</div>

          <?php if (!$hasDeliveryInfo): ?>
            <div class="delivery-error" id="deliveryNoBanner">No delivery addresses found. Please click "Manage
              Addresses"
              to add one before proceeding.</div>
          <?php else: ?>
            <div style="display: grid; gap: 12px;">
              <?php foreach ($customerAddresses as $addr):
                $isSelected = ((int) $addr['Address_ID'] === $defaultAddressId);
                $isChecked = $isSelected ? 'checked' : '';
                ?>
                <label class="pm-card addr-card <?= $isSelected ? 'selected' : '' ?>" id="addr_<?= $addr['Address_ID'] ?>">
                  <input type="radio" name="selected_address_id" value="<?= $addr['Address_ID'] ?>" <?= $isChecked ?>
                    required onchange="selectAddress(<?= $addr['Address_ID'] ?>)">
                  <div
                       style="position: absolute; top: 16px; right: 18px; width: 32px; height: 32px; display: flex; align-items: center; justify-content: center;">
                     <i class="fas <?= $addr['Label'] === 'Work' ? 'fa-building' : 'fa-home' ?>"
                    style="font-size: 1.1rem; color: var(--text-primary);"></i>
                  </div>

                  <div style="flex-grow: 1;">
                    <div
                      style="font-weight: 800; font-size: 1rem; color: var(--text-primary); display: flex; align-items: center; gap: 8px; margin-bottom: 18px;">
                      <?= htmlspecialchars($addr['Label']) ?>
                      <?php if ($addr['Is_Default']): ?>
                        <span
                          style="font-size: 0.7rem; font-weight: 700; background: var(--accent-primary); color: #fff; padding: 2px 6px; border-radius: 4px; text-transform: uppercase;">Default</span>
                      <?php endif; ?>
                    </div>
                    <div style="font-size: 0.90rem;  color: var(--text-primary); margin-top: 0;">
                      <?= htmlspecialchars($addr['Contact_Number']) ?>
                    </div>
                    <div
                      style="font-size: 0.90rem; color: var(--text-secondary); margin-top: 2px; white-space: pre-line ; line-height: 1.4;">
                      <?= htmlspecialchars($addr['Full_Address']) ?>
                    </div>
                  </div>
                </label>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
          <!-- Loyalty Points Redemption Section -->
          <?php if (!empty($_SESSION['customer_id']) && $loyalty['points'] > 0): ?>
            <div class="chk-card"
              style="margin-top: 24px; border-color: var(--border-color); background: var(--bg-secondary);">
              <div class="chk-title" style="margin-bottom: 12px; font-size: 1.1rem; color: var(--text-primary);">
                <i class="fas fa-coins" style="color: #f1c40f;"></i> Redeem Loyalty Points
              </div>
              <div
                style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px; font-size: 0.9rem;">
                <span style="color: var(--text-secondary);">Available Balance:</span>
                <span style="font-weight: 700; color: #f1c40f; font-size: 1rem;"><i class="fas fa-coins"></i>
                  <?= number_format($loyalty['points']) ?> Points</span>
              </div>
              <div style="font-size: 0.8rem; color: var(--text-muted); margin-bottom: 12px;">
                Rule: 1 Loyalty Point = ₱1.00 Discount (Max redemption:
                ₱<?= number_format(min($loyalty['points'], $total), 2) ?>)
              </div>
              <div style="display: flex; gap: 10px; align-items: center;">
                <div style="flex: 1; position: relative;">
                  <input type="number" id="redeem_points_input" name="redeem_points" min="0"
                    max="<?= min($loyalty['points'], (int) floor($total)) ?>" value="0"
                    placeholder="Enter points to redeem"
                    style="width: 100%; padding: 10px 14px; border-radius: 8px; border: 1px solid var(--border-color); background: var(--bg-tertiary, #1a1a1a); color: #ffffff; font-weight: 700;"
                    oninput="updatePointsDiscount()">
                </div>
                <button type="button" onclick="applyMaxPoints()" class="btn btn-secondary"
                  style="padding: 10px 16px; font-size: 0.85rem; font-weight: 700; white-space: nowrap;">
                  Use Max
                </button>
              </div>
              <div id="points_error"
                style="color: #C11B17; font-size: 0.8rem; margin-top: 8px; font-weight: 600; display: none;"></div>
            </div>
          <?php endif; ?>

        </div>

        </div><!-- /.checkout-scroll -->
      </div><!-- /.chk-left -->

      <!-- RIGHT COL: Order Summary Output -->
      <div class="chk-right">
        <div class="ord-summary" style="position:sticky; top:100px;">
          <div class="chk-title">Order Summary</div>

          <?php
          $hasShoes = store_cart_has_shoes($conn, $cart);
          $freebieSock = store_get_available_freebie_sock($conn);
          ?>
          <?php if ($hasShoes && $freebieSock): ?>
            <div
              style="background: rgba(16, 185, 129, 0.08); border: 1px solid rgba(16, 185, 129, 0.3); border-radius: var(--radius-sm); padding: 12px 14px; margin-bottom: 16px; font-size: 0.85rem; color: var(--text-primary); display: flex; align-items: flex-start; gap: 10px;">
              <i class="fas fa-gift" style="color: #10B981; font-size: 1.1rem; margin-top: 2px; flex-shrink: 0;"></i>
              <div>
                <strong style="color: #10B981; display: block; margin-bottom: 2px;">🎁 Freebie Eligible!</strong>
                Includes <strong>1x Free Socks</strong> (<?= htmlspecialchars($freebieSock['Product_Name']) ?>)
                complimentary with your shoe order.
              </div>
            </div>
          <?php elseif ($hasShoes && !$freebieSock): ?>
            <div
              style="background: rgba(245, 158, 11, 0.08); border: 1px solid rgba(245, 158, 11, 0.3); border-radius: var(--radius-sm); padding: 12px 14px; margin-bottom: 16px; font-size: 0.85rem; color: var(--text-primary); display: flex; align-items: flex-start; gap: 10px;">
              <i class="fas fa-exclamation-circle"
                style="color: #F59E0B; font-size: 1.1rem; margin-top: 2px; flex-shrink: 0;"></i>
              <div>
                <strong style="color: #F59E0B; display: block; margin-bottom: 2px;">Free Socks Update</strong>
                Free socks promotion applies to Shoe orders, but free socks are currently <strong>Out of Stock</strong> in
                inventory.
              </div>
            </div>
          <?php else: ?>
            <div
              style="background: rgba(255, 255, 255, 0.03); border: 1px solid var(--border-light); border-radius: var(--radius-sm); padding: 12px 14px; margin-bottom: 16px; 
              font-size: 0.75rem; color: var(--text-secondary); display: flex; align-items: flex-start; gap: 10px;">
              <i class="fas fa-info-circle"
                style="color: var(--text-muted); font-size: 0.80rem; margin-top: 2px; flex-shrink: 0;"></i>
              <div>
                <strong style="color: var(--text-primary); display: block; margin-bottom: 2px;">FREE SOCKS POLICY</strong>
                Free socks are automatically included with <strong>Shoe purchases</strong> (subject to stock
                availability).
              </div>
            </div>
          <?php endif; ?>

          <div style="max-height:250px; overflow-y:auto; padding-right:10px; margin-bottom:10px;">
            <?php foreach ($cart as $item):
              $pid = (int) ($item['product_id'] ?? 0);
              if (!isset($items[$pid]))
                continue;
              $it = $items[$pid];
              $q = (int) ($item['qty'] ?? 1);

              $variantLabel = '';
              $selectedVariantImage = '';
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

                $variantImageStmt = $conn->prepare("SELECT Image FROM product_variants WHERE Variant_ID = ? LIMIT 1");
                $variantImageStmt->execute([(int) $item['variant_id']]);
                $selectedVariantImage = $variantImageStmt->fetchColumn() ?: '';
              }
              $img = store_resolve_product_image_url($selectedVariantImage, $item['variant_image'] ?? $it['display_image'] ?? $it['Image_Path'] ?? '');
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

          <div style="border-top:2px dashed var(--border-color); padding-top:20px; margin-bottom:50px;">
            <div class="so-total-row" style="margin-bottom: 8px;"><span>Subtotal</span>
              <span>₱<?= number_format($total, 2) ?></span>
            </div>
            <div id="points_discount_row" class="so-total-row"
              style="margin-bottom: 8px; color: #2ecc71; display: none;">
              <span>Points Discount</span> <span id="points_discount_val">-₱0.00</span>
            </div>
            <div class="so-total-row"
              style="font-size: 1.1rem; font-weight: 800; color: #F59E0B; border-top: 1px solid var(--border-color); padding-top: 10px;">
              <span>Grand Total</span> <span id="final_total_val">₱<?= number_format($total, 2) ?></span>
            </div>

            <?php if ($points_to_earn > 0): ?>
              <div
                style="background: <?= $loyalty['badge_color'] ?>15; border: 1px dashed <?= $loyalty['badge_color'] ?>50; border-radius: 8px; padding: 12px; margin-top: 15px; display: flex; align-items: center; gap: 10px;">
                <i class="fas fa-coins" style="color: <?= $loyalty['badge_color'] ?>;"></i>
                <div style="font-size: 0.8rem; color: var(--text-secondary);">
                  You will earn <strong
                    style="color: <?= $loyalty['badge_color'] ?>;">+<?= number_format($points_to_earn) ?></strong>
                  loyalty
                  points upon completion of this order.
                </div>
              </div>
            <?php endif; ?>
          </div>

          <button id="btnProceed" type="submit" class="btn"
          style="width:80%; margin:0 auto; margin-top: -30px; border-radius:20px; box-sizing:border-box; padding:12px 16px; font-size:0.85rem; font-weight:700; text-transform:uppercase;"
  disabled>
  <i class="fas fa-lock"></i> Proceed to Payment
</button>
          <div style="text-align:center; margin-top:16px;">
  <a href="cart.php"
    style="display:block; width:80%; margin:0 auto; color:var(--text-muted); font-size:0.9rem; font-weight:600; text-decoration:none;">
    <i class="fas fa-arrow-left"></i> Return to Cart
  </a>
          </div>
        </div>
      </div>

    </div>
  </form>
</div>

<script>
  const maxAvailablePoints = <?= (int) ($loyalty['points'] ?? 0) ?>;
  const orderSubtotal = <?= (float) $total ?>;

  function updatePointsDiscount() {
    const input = document.getElementById('redeem_points_input');
    if (!input) return;

    const errDiv = document.getElementById('points_error');
    const discRow = document.getElementById('points_discount_row');
    const discVal = document.getElementById('points_discount_val');
    const finalVal = document.getElementById('final_total_val');

    let pts = parseInt(input.value) || 0;
    let err = '';

    if (pts < 0) {
      pts = 0;
      input.value = 0;
    }

    if (pts > maxAvailablePoints) {
      err = `You cannot redeem more than ${maxAvailablePoints.toLocaleString()} available points.`;
      pts = maxAvailablePoints;
      input.value = pts;
    }

    if (pts > orderSubtotal) {
      err = `Discount cannot exceed the order subtotal (₱${orderSubtotal.toLocaleString('en-PH', { minimumFractionDigits: 2 })}).`;
      pts = Math.floor(orderSubtotal);
      input.value = pts;
    }

    if (err) {
      errDiv.innerText = err;
      errDiv.style.display = 'block';
    } else {
      errDiv.style.display = 'none';
    }

    const discount = pts; // 1 point = ₱1
    const finalTotal = Math.max(0, orderSubtotal - discount);

    if (discount > 0) {
      discRow.style.display = 'flex';
      discVal.innerText = '-₱' + discount.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    } else {
      discRow.style.display = 'none';
    }

    if (finalVal) {
      finalVal.innerText = '₱' + finalTotal.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }
  }

  function applyMaxPoints() {
    const input = document.getElementById('redeem_points_input');
    if (!input) return;
    const maxUsable = Math.min(maxAvailablePoints, Math.floor(orderSubtotal));
    input.value = maxUsable;
    updatePointsDiscount();
  }
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>