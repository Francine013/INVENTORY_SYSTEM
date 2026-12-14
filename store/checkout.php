<?php
require_once __DIR__ . '/config.php';

if (!store_is_logged_in()) {
  $currentUrl = 'checkout.php' . (!empty($_SERVER['QUERY_STRING']) ? '?' . $_SERVER['QUERY_STRING'] : '');
  header('Location: login.php?return_to=' . urlencode($currentUrl));
  exit;
}

$isBuyNow = !empty($_REQUEST['buy_now']) && !empty($_SESSION['buy_now']) && is_array($_SESSION['buy_now']);
if ($isBuyNow) {
  // Buy Now: checkout ONLY the selected product/variant and quantity.
  // The regular cart is left untouched.
  $bn = $_SESSION['buy_now'];
  $cart = [[
    'product_id' => (int) ($bn['product_id'] ?? 0),
    'variant_id' => !empty($bn['variant_id']) ? (int) $bn['variant_id'] : null,
    'qty' => max(1, (int) ($bn['qty'] ?? 1)),
    'cart_index' => 'buy_now'
  ]];
  $selected_indices = [];
} else {
  if (!empty($_REQUEST['buy_now']) && empty($_SESSION['buy_now'])) {
    $_SESSION['store_msg'] = 'Buy Now session expired. Please try again.';
    header('Location: cart.php');
    exit;
  }
  $cart = store_cart_items();
  if (empty($cart)) {
    $_SESSION['store_msg'] = 'Cart empty';
    header('Location: cart.php');
    exit;
  }

  // Block checkout while ANY cart item is unavailable (e.g. out of stock) —
  // it must be removed from the cart first, even if it was not selected.
  foreach ($cart as $stockItem) {
    $stockCheck = store_validate_product_stock_request(
      $conn,
      (int) ($stockItem['product_id'] ?? 0),
      !empty($stockItem['variant_id']) ? (int) $stockItem['variant_id'] : null,
      (int) ($stockItem['qty'] ?? 1)
    );
    if (!$stockCheck['valid']) {
      $_SESSION['store_msg'] = 'Some items in your cart are no longer available or have insufficient stock. Please remove them from your cart to continue.';
      header('Location: cart.php');
      exit;
    }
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
    if ($isBuyNow) {
      header('Location: product.php?id=' . $pid);
      exit;
    }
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

// Check if any cart items had their promo stock limit exhausted by another order
$exhaustedPromos = store_check_exhausted_promos($conn, $cart);
$hasExhaustedPromo = !empty($exhaustedPromos);
$confirmedNoPromo = (isset($_REQUEST['confirm_no_promo']) && $_REQUEST['confirm_no_promo'] == '1');

// Active promo discounts for the selected cart items
$promoInfo = store_compute_promo_discounts($conn, $cart);

if ($confirmedNoPromo && !empty($exhaustedPromos)) {
  $exhaustedVariantIds = array_column($exhaustedPromos, 'variant_id');
  $filteredLines = [];
  foreach ($promoInfo['lines'] as $line) {
    if (!in_array((int) $line['variant_id'], $exhaustedVariantIds, true)) {
      $filteredLines[] = $line;
    }
  }
  $promoInfo['lines'] = $filteredLines;
  $promoInfo['total_discount'] = array_sum(array_column($filteredLines, 'discount'));
}

$promo_total = (float) $promoInfo['total_discount'];
$promo_total = min($promo_total, (float) $total);
$grandBase = max(0.0, (float) $total - $promo_total);
$promoByVariant = [];
foreach ($promoInfo['lines'] as $pl) {
  $promoByVariant[$pl['variant_id']] = $pl;
}

// Determine which promo lines are Buy-1-Take-1 (for the free-unit note)
$b1t1PromoIds = [];
if (!empty($promoInfo['lines'])) {
  $promoIds = array_values(array_unique(array_column($promoInfo['lines'], 'promo_id')));
  $ph2 = implode(',', array_fill(0, count($promoIds), '?'));
  $promoTypeStmt = $conn->prepare("SELECT Promo_ID FROM promotions WHERE Promo_ID IN ($ph2) AND UPPER(Discount_Type) = 'B1T1'");
  $promoTypeStmt->execute($promoIds);
  foreach ($promoTypeStmt->fetchAll(PDO::FETCH_COLUMN) as $pidRow) {
    $b1t1PromoIds[(int) $pidRow] = true;
  }
}

$cust = store_current_customer();
$custDetailsStmt = $conn->prepare("SELECT Full_Name, Contact_Number, Email FROM customer WHERE Customer_ID = ?");
$custDetailsStmt->execute([$_SESSION['customer_id']]);
$custInfo = $custDetailsStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$customerName = trim($cust['name'] ?? $custInfo['Full_Name'] ?? '');

require_once dirname(__DIR__) . '/includes/loyalty_helper.php';
$loyalty = getCustomerLoyalty($_SESSION['customer_id'], $conn);
$points_to_earn = floor($total / LOYALTY_PESOS_PER_POINT);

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

$locationData = function_exists('store_load_ph_locations') ? store_load_ph_locations() : ['provinces' => []];
$locationProvinces = $locationData['provinces'] ?? [];

require_once __DIR__ . '/includes/header.php';
?>

<div class="store-content">
  <!-- Styles exactly mapping the user preferences -->
  <style>
    .checkout-grid {
      display: grid;
      grid-template-columns: 1fr 380px;
      gap: 24px;
      margin-top: 12px;
      align-items: start;
    }

    @media (max-width: 900px) {
      .checkout-grid {
        grid-template-columns: 1fr;
      }
    }

    .chk-card {
      background: TRANSPARENT !important;
      padding: 18px;
      margin-bottom: 18px;

    }

    .ord-summary {
      background: #0C090A !important;
      border: 1px solid #4D4D4F;
      border-radius: var(--radius-md);
      padding: 20px;
      margin-bottom: 18px;
      display: flex;
      flex-direction: column;
      min-height: 0;
    }

    .chk-title {
      width: 100%;
      font-size: 1rem;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.1em;
      color: var(--text-secondary);
      margin-bottom: 12px;
      border-bottom: 1px solid var(--border-color);
      padding-bottom: 8px;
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
      overflow-y: auto;
      background: transparent;
      padding: 16px;
      box-sizing: border-box;
    }

    .checkout-scroll .chk-card+.chk-card {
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

    @media (max-width: 480px) {
      .pm-grid {
        grid-template-columns: 1fr;
      }
    }

    .pm-card {
      position: relative;
      border: 1px solid #4D4D4F;
      border-radius: var(--radius-md);
      padding: 14px;
      cursor: pointer;
      transition: all 0.2s ease;
      display: flex;
      flex-direction: column;
      align-items: center;
      gap: 8px;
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
      font-size: 1.5rem;
      color: var(--text-primary);
    }

    .pm-card.selected .pm-icon {
      color: var(--accent-primary);
    }

    .pm-name {
      font-weight: 700;
      font-size: 0.9rem;
    }

    /* Order Summary Sub-items */
    .so-item {
      display: flex;
      align-items: center;
      gap: 10px;
      margin-bottom: 10px;
      padding-bottom: 10px;
      border-bottom: 1px solid var(--border-light);
    }

    .so-img {
      width: 48px;
      height: 48px;
      background: rgba(255, 255, 255, 0.05);
      border-radius: 0;
      border: 1px solid var(--border-color);
      padding: 3px;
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
      font-size: 0.851rem;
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
      padding: 12px;
      margin-top: 8px;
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
      background: rgba(239, 68, 68, 0.10);
      color: #ef4444;
      border: 1px solid rgba(239, 68, 68, 0.25);
      padding: 8px 12px;
      border-radius: 8px;
      margin-bottom: 12px;
      font-size: 0.80rem;
      font-weight: 500;
      line-height: 1.4;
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

    /* Order Summary items scroll area */
    .ord-items-scroll {
      flex: 1;
      overflow-y: auto;
      padding-right: 6px;
      margin-bottom: 10px;
      min-height: 60px;
    }

    .ord-items-scroll::-webkit-scrollbar {
      width: 6px;
    }

    .ord-items-scroll::-webkit-scrollbar-thumb {
      background: #CFCFCF;
      border-radius: 10px;
    }

    .ord-items-scroll::-webkit-scrollbar-thumb:hover {
      background: #D10A2C;
    }

    .ord-items-scroll::-webkit-scrollbar-track {
      background: transparent;
    }

    /* Responsive adjustments */
    @media (max-width: 600px) {
      .checkout-grid {
        gap: 16px;
      }

      .chk-card {
        padding: 14px;
      }

      .ord-summary {
        padding: 14px;
      }

      .so-details p {
        font-size: 0.85rem;
      }

      .so-price {
        font-size: 0.80rem;
      }

      .delivery-summary-row {
        grid-template-columns: 100px 1fr;
      }

      #btnProceed {
        width: 100% !important;
      }
    }
  </style>

  <div class="store-section-header">
    <h2><i class="fas fa-lock"></i> Secure Checkout</h2>
    <div class="store-section-line"></div>
  </div>

  <form id="checkoutForm" action="payment.php" method="POST">

    <!-- Forward the exact item indices -->
    <input type="hidden" name="confirm_no_promo" id="confirmNoPromoInput" value="<?= $confirmedNoPromo ? '1' : '0' ?>">
    <?php if (!empty($isBuyNow)): ?>
      <input type="hidden" name="buy_now" value="1">
    <?php else: ?>
    <?php
    $safe_indices = array_map('strval', $selected_indices);
    foreach ($safe_indices as $idx):
      ?>
      <input type="hidden" name="selected_items[]" value="<?= htmlspecialchars($idx) ?>">
    <?php endforeach; ?>
    <?php endif; ?>

    <!-- Modal for Exhausted Promo Confirmation -->
    <?php if ($hasExhaustedPromo && !$confirmedNoPromo): ?>
      <div id="promoExhaustedModal" class="promo-modal-overlay">
        <div class="promo-modal-card">
          <div class="promo-modal-icon">
            <i class="fas fa-exclamation-triangle"></i>
          </div>
          <h3 class="promo-modal-title">
            Promo Quantity Exceeded / Limit Reached
          </h3>
          <p class="promo-modal-desc">
            Another customer recently completed an order and the promo limit for the following product(s) has been
            reached:
          </p>
          <div class="promo-modal-items">
            <?php foreach ($exhaustedPromos as $ex): ?>
              <div class="promo-modal-item">
                <div class="promo-modal-item-name">
                  <i class="fas fa-box" style="color: var(--accent-primary, #e11d48); margin-right: 6px;"></i>
                  <?= htmlspecialchars($ex['product_name']) ?>
                </div>
                <div class="promo-modal-item-details">
                  Promo: <strong><?= htmlspecialchars($ex['promo_name']) ?></strong> (Quota limit reached)
                </div>
              </div>
            <?php endforeach; ?>
          </div>
          <p class="promo-modal-question">
            Would you like to continue purchasing at the regular price?
          </p>
          <div class="promo-modal-actions">
            <button type="button" class="promo-btn-confirm" onclick="confirmProceedWithoutPromo()">
              <i class="fas fa-check"></i> Yes, Continue
            </button>
            <a href="cart.php" class="promo-btn-cancel">
              <i class="fas fa-arrow-left"></i> No, Return to Cart
            </a>
          </div>
        </div>
      </div>

      <style>
        .promo-modal-overlay {
          position: fixed !important;
          top: 0 !important;
          left: 0 !important;
          width: 100vw !important;
          height: 100vh !important;
          z-index: 99999999 !important;
          background: rgba(0, 0, 0, 0.88) !important;
          backdrop-filter: blur(8px);
          -webkit-backdrop-filter: blur(8px);
          display: flex !important;
          align-items: center;
          justify-content: center;
          padding: 16px;
          box-sizing: border-box;
        }

        .promo-modal-card {
          background: #121214;
          border: 1px solid #3f3f46;
          border-radius: 16px;
          max-width: 480px;
          width: 92%;
          padding: 28px 24px;
          text-align: center;
          box-shadow: 0 25px 60px rgba(0, 0, 0, 0.9);
          animation: promoModalPop 0.25s cubic-bezier(0.34, 1.56, 0.64, 1);
          box-sizing: border-box;
        }

        @keyframes promoModalPop {
          from {
            opacity: 0;
            transform: scale(0.85);
          }

          to {
            opacity: 1;
            transform: scale(1);
          }
        }

        .promo-modal-icon {
          width: 64px;
          height: 64px;
          border-radius: 50%;
          background: rgba(245, 158, 11, 0.15);
          color: #f59e0b;
          display: inline-flex;
          align-items: center;
          justify-content: center;
          font-size: 2rem;
          margin: 0 auto 16px;
          border: 1px solid rgba(245, 158, 11, 0.3);
        }

        .promo-modal-title {
          margin: 0 0 10px;
          font-size: 1.2rem;
          font-weight: 800;
          color: #f4f4f5;
          letter-spacing: -0.01em;
        }

        .promo-modal-desc {
          font-size: 0.88rem;
          color: #a1a1aa;
          line-height: 1.55;
          margin-bottom: 18px;
        }

        .promo-modal-items {
          background: rgba(255, 255, 255, 0.04);
          border: 1px solid #3f3f46;
          border-radius: 10px;
          padding: 14px 16px;
          margin-bottom: 20px;
          text-align: left;
        }

        .promo-modal-item-name {
          font-weight: 700;
          color: #f4f4f5;
          font-size: 0.92rem;
          margin-bottom: 4px;
        }

        .promo-modal-item-details {
          font-size: 0.82rem;
          color: #f59e0b;
        }

        .promo-modal-question {
          font-size: 0.92rem;
          font-weight: 700;
          color: #f4f4f5;
          margin-bottom: 24px;
        }

        .promo-modal-actions {
          display: flex;
          gap: 12px;
          justify-content: center;
          flex-wrap: wrap;
        }

        .promo-btn-confirm {
          flex: 1;
          min-width: 150px;
          padding: 12px 18px;
          font-size: 0.88rem;
          font-weight: 700;
          border-radius: 20px;
          border: none;
          background: #e11d48;
          color: #ffffff;
          cursor: pointer;
          transition: all 0.2s ease;
          display: inline-flex;
          align-items: center;
          justify-content: center;
          gap: 8px;
        }

        .promo-btn-confirm:hover {
          background: #be123c;
          transform: translateY(-1px);
        }

        .promo-btn-cancel {
          flex: 1;
          min-width: 150px;
          padding: 12px 18px;
          font-size: 0.88rem;
          font-weight: 700;
          border-radius: 20px;
          border: 1px solid #52525b;
          background: transparent;
          color: #d4d4d8;
          text-decoration: none;
          text-align: center;
          transition: all 0.2s ease;
          display: inline-flex;
          align-items: center;
          justify-content: center;
          gap: 8px;
        }

        .promo-btn-cancel:hover {
          background: rgba(255, 255, 255, 0.08);
          color: #ffffff;
        }
      </style>
      <script>
        function confirmProceedWithoutPromo() {
          const confirmInput = document.getElementById('confirmNoPromoInput');
          if (confirmInput) confirmInput.value = '1';
          const form = document.getElementById('checkoutForm');
          if (form) {
            form.action = 'checkout.php';
            form.submit();
          }
        }
      </script>
    <?php endif; ?>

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
                <input type="radio" name="payment_method" value="PayMaya" required
                  onchange="selectPayment('pm_paymaya')">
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
                  You will be <strong style="color:var(--text-primary);">notified of the exact shipping fee</strong>
                  once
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
              const card = document.getElementById(choiceId);
              if (card) {
                card.classList.add('selected');
                const radio = card.querySelector('input[name="payment_method"]');
                if (radio) {
                  radio.checked = true;
                  sessionStorage.setItem('checkout_selected_payment', radio.value);
                }
              }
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
              const card = document.getElementById('addr_' + addressId);
              if (card) {
                card.classList.add('selected');
                const radio = card.querySelector('input[name="selected_address_id"]');
                if (radio) {
                  radio.checked = true;
                  sessionStorage.setItem('checkout_selected_address', addressId);
                }
              }
              checkBothSelected();
            }

            document.addEventListener('DOMContentLoaded', function () {
              const savedPayment = sessionStorage.getItem('checkout_selected_payment');
              if (savedPayment) {
                const pRadio = document.querySelector('input[name="payment_method"][value="' + savedPayment + '"]');
                if (pRadio) {
                  pRadio.checked = true;
                  const parentLabel = pRadio.closest('.pm-card');
                  if (parentLabel) {
                    document.querySelectorAll('.pm-card:not(.addr-card)').forEach(el => el.classList.remove('selected'));
                    parentLabel.classList.add('selected');
                  }
                }
              }

              const savedAddress = sessionStorage.getItem('checkout_selected_address');
              if (savedAddress) {
                const aRadio = document.querySelector('input[name="selected_address_id"][value="' + savedAddress + '"]');
                if (aRadio) {
                  aRadio.checked = true;
                  document.querySelectorAll('.addr-card').forEach(el => el.classList.remove('selected'));
                  const parentCard = document.getElementById('addr_' + savedAddress);
                  if (parentCard) parentCard.classList.add('selected');
                }
              }

              checkBothSelected();

              const form = document.getElementById('checkoutForm');
              if (form) {
                form.addEventListener('submit', function () {
                  sessionStorage.removeItem('checkout_selected_payment');
                  sessionStorage.removeItem('checkout_selected_address');
                });
              }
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
            <div class="chk-title"
              style="justify-content: space-between; border-bottom: none; padding-bottom: 0; margin-bottom: 0;">
              <div>Delivery Information</div>
              <button type="button" class="btn secondary" onclick="openCheckoutAddressModal()"
                style="font-size: 0.60rem; padding: 6px 12px; font-weight: 600; cursor:pointer;"><i class="fas fa-plus"></i> Add
                Address</button>
            </div>

            <div class="delivery-divider"></div>

            <div style="border-bottom: 1px solid var(--border-light); margin-bottom: 20px; padding-bottom: 0;">

              <p style="font-size:0.80rem; color:var(--text-secondary); margin-bottom:12px;">
                Contact details are fetched from your account. Select an address below.
              </p>

              <div style="margin-bottom:16px; width:100%;">

                <div
                  style="display:grid; grid-template-columns: 1fr 1fr; align-items:center; margin-bottom:8px; width:100%;">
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
              <div class="delivery-error" id="deliveryNoBanner"><i class="fas fa-exclamation-circle"
                  style="margin-right:6px;"></i> No delivery addresses found. Please click "Add Address" to add one
                before proceeding.</div>
            <?php endif; ?>
              <div id="checkoutAddressList" style="display: grid; gap: 12px;">
                <?php foreach ($customerAddresses as $addr):
                  $isSelected = ((int) $addr['Address_ID'] === $defaultAddressId);
                  $isChecked = $isSelected ? 'checked' : '';
                  $addrJson = htmlspecialchars(json_encode($addr), ENT_QUOTES, 'UTF-8');
                  ?>
                  <label class="pm-card addr-card <?= $isSelected ? 'selected' : '' ?>"
                    id="addr_<?= $addr['Address_ID'] ?>">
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
                        <button type="button" class="checkout-edit-addr-btn" data-address='<?= $addrJson ?>'
                          onclick="event.preventDefault(); event.stopPropagation(); editCheckoutAddress(this.getAttribute('data-address'));"
                          style="margin-left:auto; background:rgba(255,255,255,0.06); border:1px solid rgba(255,255,255,0.1); color:var(--text-secondary); cursor:pointer; width:26px; height:26px; border-radius:6px; display:inline-flex; align-items:center; justify-content:center; font-size:0.7rem; flex-shrink:0; transition:all 0.2s;">
                          <i class="fas fa-pen"></i>
                        </button>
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
          $shoesQty = store_cart_shoes_qty($conn, $cart);
          // Freebie qty = shoes qty, but capped by available sock stock
          $freebieQty = ($freebieSock && $hasShoes)
            ? min($shoesQty, (int) ($freebieSock['stock'] ?? 0))
            : 0;
          ?>
          <?php if ($hasShoes && $freebieSock && $freebieQty > 0): ?>
            <div
              style="background: rgba(16, 185, 129, 0.08); border: 1px solid rgba(16, 185, 129, 0.3); border-radius: var(--radius-sm); padding: 12px 14px; margin-bottom: 16px; font-size: 0.85rem; color: var(--text-primary); display: flex; align-items: flex-start; gap: 10px;">
              <i class="fas fa-gift" style="color: #10B981; font-size: 1.1rem; margin-top: 2px; flex-shrink: 0;"></i>
              <div>
                <strong style="color: #10B981; display: block; margin-bottom: 2px;">🎁 Freebie Eligible!</strong>
                Includes <strong><?= $freebieQty ?>x Free Socks</strong>
                (<?= htmlspecialchars($freebieSock['Product_Name']) ?>)
                complimentary with your shoe order.
                <?php if ($freebieQty < $shoesQty): ?>
                  <br><small style="color: #F59E0B;">⚠ Only <?= $freebieQty ?> pair<?= $freebieQty > 1 ? 's' : '' ?>
                    available in free socks (you ordered <?= $shoesQty ?> pair<?= $shoesQty > 1 ? 's' : '' ?> of
                    shoes).</small>
                <?php endif; ?>
              </div>
            </div>
          <?php elseif ($hasShoes && (!$freebieSock || $freebieQty === 0)): ?>
            <div
              style="background: rgba(245, 158, 11, 0.08); border: 1px solid rgba(245, 158, 11, 0.3); border-radius: var(--radius-sm); padding: 12px 14px; margin-bottom: 16px; font-size: 0.85rem; color: var(--text-primary); display: flex; align-items: flex-start; gap: 10px;">
              <i class="fas fa-exclamation-circle"
                style="color: #F59E0B; font-size: 1.1rem; margin-top: 2px; flex-shrink: 0;"></i>
              <div>
                <strong style="color: #F59E0B; display: block; margin-bottom: 2px;">Free Socks Update</strong>
              Free socks promotion applies to shoe orders.
 <strong>Free socks are available until supplies last.</strong> 
              </div>
            </div>
          <?php else: ?>
            <div style="background: rgba(255, 255, 255, 0.03); border: 1px solid var(--border-light); border-radius: var(--radius-sm); padding: 12px 14px; margin-bottom: 16px; 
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

          <div class="ord-items-scroll">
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
              <?php
              $vId = (int) ($item['variant_id'] ?? 0);
              if (isset($promoByVariant[$vId])):
                $pl = $promoByVariant[$vId];
                $freeNote = !empty($pl['free_qty']) ? ' (+' . (int) $pl['free_qty'] . ' FREE)' : (!empty($b1t1PromoIds[$pl['promo_id']]) && intdiv($q, 2) > 0 ? ' (+' . intdiv($q, 2) . ' FREE)' : '');
                $discDisplay = ($pl['discount'] > 0) ? ' -₱' . number_format($pl['discount'], 2) : '';
                ?>
                <div class="so-promo" style="margin-top:4px; font-size:0.70rem; color:#e74c3c; font-weight:800;">
                  <i class="fas fa-tag"></i> <?= htmlspecialchars($pl['promo_name']) ?><?= $discDisplay ?><?= $freeNote ?>
                </div>
              <?php endif; ?>
              <div class="so-item">
                <div class="so-img"><img src="<?= htmlspecialchars($img) ?>" alt="Product"
                    onerror="this.onerror=null;this.src='../IMAGES/placeholder.png';"></div>
                <div class="so-details">
                  <p><?= htmlspecialchars($it['Product_Name']) ?></p>
                  <small>Qty: <?= $q ?>   <?= $variantLabel ? '| ' . htmlspecialchars($variantLabel) : '' ?></small>
                </div>
                <div class="so-price">₱<?= number_format($it['Selling_Price'], 2) ?></div>
              </div>
            <?php endforeach; ?>
          </div>

          <div style="border-top:2px dashed var(--border-color); padding-top:20px; margin-bottom:50px;">
            <div class="so-total-row" style="margin-bottom: 8px;"><span>Subtotal</span>
              <span>₱<?= number_format($total, 2) ?></span>
            </div>
            <?php if ($promoInfo['lines']): ?>
              <?php foreach ($promoInfo['lines'] as $pl): ?>
                <div class="so-total-row" style="margin-bottom: 8px; color: #e74c3c;">
                  <span><i class="fas fa-tag"></i> Promo Discount (<?= htmlspecialchars($pl['promo_name']) ?>)</span>
                  <span>-₱<?= number_format($pl['discount'], 2) ?></span>
                </div>
              <?php endforeach; ?>
            <?php endif; ?>
            <div id="points_discount_row" class="so-total-row"
              style="margin-bottom: 8px; color: #2ecc71; display: none;">
              <span>Points Discount</span> <span id="points_discount_val">-₱0.00</span>
            </div>
            <div class="so-total-row"
              style="font-size: 1.1rem; font-weight: 800; color: #F59E0B; border-top: 1px solid var(--border-color); padding-top: 10px;">
              <span>Grand Total</span> <span id="final_total_val">₱<?= number_format($grandBase, 2) ?></span>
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
  const orderSubtotal = <?= (float) $grandBase ?>;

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

<!-- Address Modal for Checkout -->
<style>
  .chk-addr-modal { display:none; position:fixed; inset:0; background:rgba(0,0,0,0.85); z-index:999999 !important; align-items:center; justify-content:center; backdrop-filter:blur(6px); padding:16px; }
  .chk-addr-modal.active { display:flex; }
  .chk-addr-modal .modal-box { background:var(--bg-secondary); width:100%; max-width:520px; border-radius:var(--radius-lg); border:1px solid var(--border-color); padding:26px 28px; max-height:90vh; overflow-y:auto; box-shadow:var(--shadow-xl); }
  .chk-addr-modal .modal-header { display:flex; justify-content:space-between; align-items:center; margin-bottom:18px; border-bottom:1px solid var(--border-light); padding-bottom:14px; }
  .chk-addr-modal .modal-title { font-size:1.15rem; font-weight:800; color:var(--text-primary); text-transform:uppercase; letter-spacing:0.04em; display:flex; align-items:center; gap:8px; font-family:'Jakarta Sans', sans-serif; }
  .chk-addr-modal .modal-close { background:rgba(255,255,255,0.05); border:1px solid var(--border-light); color:var(--text-muted); cursor:pointer; font-size:1.1rem; width:32px; height:32px; border-radius:var(--radius-sm); display:inline-flex; align-items:center; justify-content:center; transition:all 0.2s ease; }
  .chk-addr-modal .modal-close:hover { color:var(--text-primary); background:rgba(255,255,255,0.12); }
  .chk-addr-modal .form-group { width:100%; display:block; margin-bottom:14px; }
  .chk-addr-modal .form-group label { display:block; margin-bottom:6px; font-size:0.74rem; font-weight:700; color:var(--text-secondary); text-transform:uppercase; letter-spacing:0.05em; }
  .chk-province-wrap { position:relative; }
  .chk-province-dropdown { position:relative; width:100%; }
  .chk-province-trigger { width:100%; padding:9px 12px; height:38px; border-radius:var(--radius-sm); border:1px solid rgba(255,255,255,0.1); background:#181818; color:var(--text-primary); font-size:0.88rem; font-family:inherit; display:flex; align-items:center; justify-content:space-between; cursor:pointer; box-sizing:border-box; transition:all 0.2s ease; outline:none; user-select:none; }
  .chk-province-trigger i { font-size:0.7rem; color:var(--text-muted); transition:transform 0.2s ease; }
  .chk-province-dropdown.open .chk-province-trigger { border-color:var(--accent-primary); background:#1c1c1c; box-shadow:0 0 0 3px rgba(176,0,32,0.15); }
  .chk-province-dropdown.open .chk-province-trigger i { transform:rotate(180deg); }
  .chk-province-list { position:absolute; top:100%; left:0; right:0; margin-top:4px; background:#1a1a1a; border:1px solid rgba(255,255,255,0.12); border-radius:var(--radius-sm); max-height:200px; overflow-y:auto; z-index:9999; display:none; box-shadow:0 8px 24px rgba(0,0,0,0.6); }
  .chk-province-dropdown.open .chk-province-list { display:block; }
  .chk-province-option { padding:8px 12px; font-size:0.86rem; color:var(--text-primary); cursor:pointer; transition:background 0.15s ease; }
  .chk-province-option:hover { background:rgba(255,255,255,0.06); }
  .chk-province-option.selected { background:rgba(176,0,32,0.25); color:#fff; font-weight:600; }
  .chk-city-wrap { position:relative; }
  .chk-city-dropdown { position:relative; width:100%; }
  .chk-city-trigger { width:100%; padding:9px 12px; height:38px; border-radius:var(--radius-sm); border:1px solid rgba(255,255,255,0.1); background:#181818; color:var(--text-primary); font-size:0.88rem; font-family:inherit; display:flex; align-items:center; justify-content:space-between; cursor:pointer; box-sizing:border-box; transition:all 0.2s ease; outline:none; user-select:none; }
  .chk-city-trigger i { font-size:0.7rem; color:var(--text-muted); transition:transform 0.2s ease; }
  .chk-city-dropdown.open .chk-city-trigger { border-color:var(--accent-primary); background:#1c1c1c; box-shadow:0 0 0 3px rgba(176,0,32,0.15); }
  .chk-city-dropdown.open .chk-city-trigger i { transform:rotate(180deg); }
  .chk-city-dropdown.disabled .chk-city-trigger { opacity:0.45; cursor:not-allowed; background:#121212; }
  .chk-city-dropdown.disabled .chk-city-trigger i { opacity:0.45; }
  .chk-city-list { position:absolute; top:100%; left:0; right:0; margin-top:4px; background:#1a1a1a; border:1px solid rgba(255,255,255,0.12); border-radius:var(--radius-sm); max-height:200px; overflow-y:auto; z-index:9999; display:none; box-shadow:0 8px 24px rgba(0,0,0,0.6); }
  .chk-city-dropdown.open .chk-city-list { display:block; }
  .chk-city-option { padding:8px 12px; font-size:0.86rem; color:var(--text-primary); cursor:pointer; transition:background 0.15s ease; }
  .chk-city-option:hover { background:rgba(255,255,255,0.06); }
  .chk-city-option.selected { background:rgba(176,0,32,0.25); color:#fff; font-weight:600; }
  .chk-brgy-wrap { position:relative; }
  .chk-brgy-dropdown { position:relative; width:100%; }
  .chk-brgy-trigger { width:100%; padding:9px 12px; height:38px; border-radius:var(--radius-sm); border:1px solid rgba(255,255,255,0.1); background:#181818; color:var(--text-primary); font-size:0.88rem; font-family:inherit; display:flex; align-items:center; justify-content:space-between; cursor:pointer; box-sizing:border-box; transition:all 0.2s ease; outline:none; user-select:none; }
  .chk-brgy-trigger i { font-size:0.7rem; color:var(--text-muted); transition:transform 0.2s ease; }
  .chk-brgy-dropdown.open .chk-brgy-trigger { border-color:var(--accent-primary); background:#1c1c1c; box-shadow:0 0 0 3px rgba(176,0,32,0.15); }
  .chk-brgy-dropdown.open .chk-brgy-trigger i { transform:rotate(180deg); }
  .chk-brgy-dropdown.disabled .chk-brgy-trigger { opacity:0.45; cursor:not-allowed; background:#121212; }
  .chk-brgy-dropdown.disabled .chk-brgy-trigger i { opacity:0.45; }
  .chk-brgy-list { position:absolute; top:100%; left:0; right:0; margin-top:4px; background:#1a1a1a; border:1px solid rgba(255,255,255,0.12); border-radius:var(--radius-sm); max-height:200px; overflow-y:auto; z-index:9999; display:none; box-shadow:0 8px 24px rgba(0,0,0,0.6); }
  .chk-brgy-dropdown.open .chk-brgy-list { display:block; }
  .chk-brgy-option { padding:8px 12px; font-size:0.86rem; color:var(--text-primary); cursor:pointer; transition:background 0.15s ease; }
  .chk-brgy-option:hover { background:rgba(255,255,255,0.06); }
  .chk-brgy-option.selected { background:rgba(176,0,32,0.25); color:#fff; font-weight:600; }
  .chk-addr-modal input[type="text"], .chk-addr-modal select { width:100%; padding:9px 12px; height:38px; border-radius:var(--radius-sm); border:1px solid rgba(255,255,255,0.1); background:#181818; color:var(--text-primary); font-size:0.88rem; font-family:inherit; outline:none; box-sizing:border-box; transition:all 0.2s ease; }
  .chk-addr-modal select:disabled { opacity:0.45; cursor:not-allowed; background:#121212; }
  .chk-addr-modal input[type="text"]:focus, .chk-addr-modal select:focus { border-color:var(--accent-primary); background:#1c1c1c; box-shadow:0 0 0 3px rgba(176,0,32,0.15); }
  .chk-addr-modal input[readonly] { background:#121212; color:var(--text-muted); cursor:default; }
  .chk-addr-modal select option { background:#181818; color:#fff; }
  .chk-addr-modal .grid-2 { display:grid; grid-template-columns:1fr 1fr; gap:12px; }
  .chk-addr-modal .grid-2 .form-group { margin-bottom:0; }
  .chk-addr-modal .default-checkbox-wrap { display:flex; align-items:center; gap:10px; padding:10px 14px; background:rgba(255,255,255,0.02); border:1px solid var(--border-light); border-radius:var(--radius-sm); cursor:pointer; margin-top:10px; transition:background 0.2s ease; }
  .chk-addr-modal .default-checkbox-wrap:hover { background:rgba(255,255,255,0.04); }
  .chk-addr-modal .default-checkbox-wrap input[type="checkbox"] { width:18px; height:18px; cursor:pointer; accent-color:var(--accent-primary); margin:0; }
  .chk-addr-modal .default-checkbox-wrap span { font-size:0.85rem; font-weight:600; color:var(--text-primary); cursor:pointer; user-select:none; }
  .chk-addr-modal .modal-actions { display:flex; gap:10px; justify-content:flex-end; margin-top:20px; padding-top:16px; border-top:1px solid var(--border-light); }
  .chk-addr-modal .modal-actions .btn { padding:9px 20px; font-size:0.82rem; font-weight:700; border-radius:var(--radius-sm); cursor:pointer; border:none; transition:all 0.2s ease; }
  .chk-addr-modal .modal-actions .btn.secondary { background:rgba(255,255,255,0.06); color:var(--text-secondary); border:1px solid var(--border-light); }
  .chk-addr-modal .modal-actions .btn.secondary:hover { background:rgba(255,255,255,0.1); }
  .chk-addr-modal .modal-actions .btn:not(.secondary) { background:var(--accent-primary); color:#fff; }
  .chk-addr-modal .modal-actions .btn:not(.secondary):hover { background:var(--accent-hover); }
  @media (max-width:600px) { .chk-addr-modal { padding:12px; align-items:flex-start; padding-top:24px; overflow-y:auto; } .chk-addr-modal .modal-box { max-height:88vh; padding:20px 16px; } .chk-addr-modal .grid-2 { grid-template-columns:1fr; } }
</style>

<div class="chk-addr-modal" id="chkAddrModal">
  <div class="modal-box">
    <div class="modal-header">
      <div class="modal-title" id="chkAddrModalTitle">
        <i class="fas fa-map-marker-alt" style="color:var(--accent-primary);"></i> Add New Address
      </div>
      <button class="modal-close" onclick="closeCheckoutAddressModal()"><i class="fas fa-times"></i></button>
    </div>
    <form id="chkAddrForm" onsubmit="submitCheckoutAddress(event)">
      <input type="hidden" name="action" value="add" id="chkAddrAction">
      <input type="hidden" name="address_id" value="" id="chkAddrId">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(store_csrf_token()) ?>">

      <div class="form-group">
        <label>Label</label>
        <select name="label" id="chkAddrLabel" required>
          <option value="Home">Home</option>
          <option value="Work">Work</option>
          <option value="Other">Other</option>
        </select>
      </div>

      <div class="form-group">
        <label>Street / House No.</label>
        <input type="text" name="addr_street" id="chkAddrStreet" placeholder="e.g. 123 Main St, Apt 4B" required>
      </div>

      <div class="form-group chk-province-wrap">
        <label>Province</label>
        <div class="chk-province-dropdown" id="chkProvinceDropdown">
          <div class="chk-province-trigger" id="chkProvinceTrigger" tabindex="0">
            <span id="chkProvinceLabel">Select Province</span>
            <i class="fas fa-chevron-down"></i>
          </div>
          <div class="chk-province-list" id="chkProvinceList">
            <?php foreach ($locationProvinces as $lp): ?>
              <div class="chk-province-option" data-value="<?= htmlspecialchars($lp['name']) ?>"><?= htmlspecialchars($lp['name']) ?></div>
            <?php endforeach; ?>
          </div>
        </div>
        <input type="hidden" name="addr_province" id="chkAddrProvince" value="">
      </div>

      <div class="grid-2">
        <div class="form-group chk-city-wrap">
          <label>City / Municipality</label>
          <div class="chk-city-dropdown disabled" id="chkCityDropdown">
            <div class="chk-city-trigger" id="chkCityTrigger" tabindex="0">
              <span id="chkCityLabel">Select City / Municipality</span>
              <i class="fas fa-chevron-down"></i>
            </div>
            <div class="chk-city-list" id="chkCityList"></div>
          </div>
          <input type="hidden" name="addr_city" id="chkAddrCity" value="">
        </div>
        <div class="form-group chk-brgy-wrap">
          <label>Barangay</label>
          <div class="chk-brgy-dropdown disabled" id="chkBrgyDropdown">
            <div class="chk-brgy-trigger" id="chkBrgyTrigger" tabindex="0">
              <span id="chkBrgyLabel">Select Barangay</span>
              <i class="fas fa-chevron-down"></i>
            </div>
            <div class="chk-brgy-list" id="chkBrgyList"></div>
          </div>
          <input type="hidden" name="addr_barangay" id="chkAddrBarangay" value="">
        </div>
      </div>

      <div class="form-group">
        <label>Postal Code</label>
        <input type="text" name="addr_postal" id="chkAddrPostal" placeholder="Auto-filled from location" readonly>
      </div>

      <label class="default-checkbox-wrap" for="chkAddrDefault">
        <input type="checkbox" name="is_default" id="chkAddrDefault" value="1">
        <span>Set as Default Address</span>
      </label>

      <div class="modal-actions">
        <button type="button" class="btn secondary" onclick="closeCheckoutAddressModal()">Cancel</button>
        <button class="btn" type="submit"><i class="fas fa-check"></i> Save Address</button>
      </div>
    </form>
  </div>
</div>

<script>
window.phLocationsData = <?= json_encode($locationData, JSON_UNESCAPED_UNICODE) ?>;

(function() {
  var locationData = (window.phLocationsData && Array.isArray(window.phLocationsData.provinces) && window.phLocationsData.provinces.length > 0)
    ? window.phLocationsData : { provinces: [] };

  var provinceInput = document.getElementById('chkAddrProvince');
  var provinceTrigger = document.getElementById('chkProvinceTrigger');
  var provinceList = document.getElementById('chkProvinceList');
  var provinceLabel = document.getElementById('chkProvinceLabel');
  var provinceDropdown = document.getElementById('chkProvinceDropdown');
  var cityInput = document.getElementById('chkAddrCity');
  var cityTrigger = document.getElementById('chkCityTrigger');
  var cityList = document.getElementById('chkCityList');
  var cityLabel = document.getElementById('chkCityLabel');
  var cityDropdown = document.getElementById('chkCityDropdown');
  var brgyInput = document.getElementById('chkAddrBarangay');
  var brgyTrigger = document.getElementById('chkBrgyTrigger');
  var brgyList = document.getElementById('chkBrgyList');
  var brgyLabel = document.getElementById('chkBrgyLabel');
  var brgyDropdown = document.getElementById('chkBrgyDropdown');
  var postalInput = document.getElementById('chkAddrPostal');

  // --- Province custom dropdown ---
  function openProvinceDropdown() {
    provinceDropdown.classList.add('open');
    var curVal = provinceInput.value;
    provinceList.querySelectorAll('.chk-province-option').forEach(function(opt) {
      opt.classList.toggle('selected', opt.dataset.value === curVal);
    });
  }
  function closeProvinceDropdown() { provinceDropdown.classList.remove('open'); }
  function toggleProvinceDropdown() {
    if (provinceDropdown.classList.contains('open')) closeProvinceDropdown();
    else openProvinceDropdown();
  }
  function setProvinceValue(val) {
    provinceInput.value = val || '';
    provinceLabel.textContent = val || 'Select Province';
    provinceList.querySelectorAll('.chk-province-option').forEach(function(opt) {
      opt.classList.toggle('selected', opt.dataset.value === val);
    });
  }

  provinceTrigger.addEventListener('click', function(e) { e.stopPropagation(); toggleProvinceDropdown(); });
  provinceTrigger.addEventListener('keydown', function(e) {
    if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggleProvinceDropdown(); }
    if (e.key === 'Escape') closeProvinceDropdown();
  });
  provinceList.querySelectorAll('.chk-province-option').forEach(function(opt) {
    opt.addEventListener('click', function(e) {
      e.stopPropagation();
      setProvinceValue(opt.dataset.value);
      closeProvinceDropdown();
      provinceInput.dispatchEvent(new Event('change'));
    });
  });

  // --- City custom dropdown ---
  function openCityDropdown() {
    if (cityDropdown.classList.contains('disabled')) return;
    cityDropdown.classList.add('open');
    var curVal = cityInput.value;
    cityList.querySelectorAll('.chk-city-option').forEach(function(opt) {
      opt.classList.toggle('selected', opt.dataset.value === curVal);
    });
  }
  function closeCityDropdown() { cityDropdown.classList.remove('open'); }
  function toggleCityDropdown() {
    if (cityDropdown.classList.contains('open')) closeCityDropdown();
    else openCityDropdown();
  }
  function setCityValue(val) {
    cityInput.value = val || '';
    cityLabel.textContent = val || 'Select City / Municipality';
    cityList.querySelectorAll('.chk-city-option').forEach(function(opt) {
      opt.classList.toggle('selected', opt.dataset.value === val);
    });
  }
  function enableCityDropdown() { cityDropdown.classList.remove('disabled'); }
  function disableCityDropdown() {
    cityDropdown.classList.remove('disabled');
    cityDropdown.classList.add('disabled');
    closeCityDropdown();
  }

  cityTrigger.addEventListener('click', function(e) { e.stopPropagation(); toggleCityDropdown(); });
  cityTrigger.addEventListener('keydown', function(e) {
    if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggleCityDropdown(); }
    if (e.key === 'Escape') closeCityDropdown();
  });

  // --- Barangay custom dropdown ---
  function openBrgyDropdown() {
    if (brgyDropdown.classList.contains('disabled')) return;
    brgyDropdown.classList.add('open');
    var curVal = brgyInput.value;
    brgyList.querySelectorAll('.chk-brgy-option').forEach(function(opt) {
      opt.classList.toggle('selected', opt.dataset.value === curVal);
    });
  }
  function closeBrgyDropdown() { brgyDropdown.classList.remove('open'); }
  function toggleBrgyDropdown() {
    if (brgyDropdown.classList.contains('open')) closeBrgyDropdown();
    else openBrgyDropdown();
  }
  function setBrgyValue(val) {
    brgyInput.value = val || '';
    brgyLabel.textContent = val || 'Select Barangay';
    brgyList.querySelectorAll('.chk-brgy-option').forEach(function(opt) {
      opt.classList.toggle('selected', opt.dataset.value === val);
    });
  }
  function enableBrgyDropdown() { brgyDropdown.classList.remove('disabled'); }
  function disableBrgyDropdown() {
    brgyDropdown.classList.remove('disabled');
    brgyDropdown.classList.add('disabled');
    closeBrgyDropdown();
  }

  brgyTrigger.addEventListener('click', function(e) { e.stopPropagation(); toggleBrgyDropdown(); });
  brgyTrigger.addEventListener('keydown', function(e) {
    if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggleBrgyDropdown(); }
    if (e.key === 'Escape') closeBrgyDropdown();
  });

  document.addEventListener('click', function(e) {
    if (!provinceDropdown.contains(e.target)) closeProvinceDropdown();
    if (!cityDropdown.contains(e.target)) closeCityDropdown();
    if (!brgyDropdown.contains(e.target)) closeBrgyDropdown();
  });

  // --- Helpers ---
  function sortByName(items) {
    return [...items].sort(function(a, b) {
      return String(a.name).localeCompare(String(b.name), undefined, { sensitivity: 'base' });
    });
  }
  function normalizeLocationName(value) {
    return String(value || '').trim().replace(/\s+/g, ' ').toLowerCase();
  }
  function normalizeBarangayEntry(item, fallbackPostal) {
    if (!item) return null;
    if (typeof item === 'string') {
      var n = item.trim();
      return n ? { name: n, postal: fallbackPostal || '' } : null;
    }
    if (typeof item === 'object') {
      var n2 = String(item.name || item.label || '').trim();
      return n2 ? { name: n2, postal: String(item.postal || fallbackPostal || '') } : null;
    }
    return null;
  }

  function populateBarangays(provinceName, cityName, optTarget, selectedCityRecord) {
    var prov = (locationData.provinces || []).find(function(p) {
      return normalizeLocationName(p.name) === normalizeLocationName(provinceName);
    });
    brgyList.innerHTML = '';
    setBrgyValue('');
    disableBrgyDropdown();
    if (postalInput) postalInput.value = '';
    if (!prov) return;
    var city = selectedCityRecord || (prov.cities || []).find(function(c) {
      return normalizeLocationName(c.name) === normalizeLocationName(cityName);
    });
    if (!city) return;
    var brgy = sortByName((city.barangays || []).map(function(b) {
      return normalizeBarangayEntry(b, city.postal || '');
    }).filter(Boolean));
    brgy.forEach(function(b) {
      var div = document.createElement('div');
      div.className = 'chk-brgy-option';
      div.dataset.value = b.name;
      div.dataset.postal = b.postal || '';
      div.textContent = b.name;
      div.addEventListener('click', function(e) {
        e.stopPropagation();
        setBrgyValue(b.name);
        closeBrgyDropdown();
        if (b.postal && postalInput) postalInput.value = b.postal;
        brgyInput.dispatchEvent(new Event('change'));
      });
      brgyList.appendChild(div);
    });
    enableBrgyDropdown();
    if (optTarget) {
      var match = brgy.find(function(b) { return normalizeLocationName(b.name) === normalizeLocationName(optTarget); });
      if (match) { setBrgyValue(match.name); if (match.postal && postalInput) postalInput.value = match.postal; }
      else { setBrgyValue(optTarget); }
    }
  }

  function populateCities(provinceName, optTargetCity, optTargetBarangay) {
    var prov = (locationData.provinces || []).find(function(p) {
      return normalizeLocationName(p.name) === normalizeLocationName(provinceName);
    });
    cityList.innerHTML = '';
    setCityValue('');
    disableCityDropdown();
    brgyList.innerHTML = '';
    setBrgyValue('');
    disableBrgyDropdown();
    if (postalInput) postalInput.value = '';
    if (!prov) return;
    var cities = sortByName(prov.cities || []);
    cities.forEach(function(city) {
      var div = document.createElement('div');
      div.className = 'chk-city-option';
      div.dataset.value = city.name;
      div.dataset.cityName = city.name;
      div.textContent = city.name;
      div.addEventListener('click', function(e) {
        e.stopPropagation();
        setCityValue(city.name);
        closeCityDropdown();
        cityInput.dispatchEvent(new Event('change'));
      });
      cityList.appendChild(div);
    });
    enableCityDropdown();
    if (optTargetCity) {
      var match = cities.find(function(c) { return normalizeLocationName(c.name) === normalizeLocationName(optTargetCity); });
      if (match) { setCityValue(match.name); populateBarangays(provinceName, match.name, optTargetBarangay); }
      else { setCityValue(optTargetCity); }
    }
  }

  function populateProvinces(targetProvince, targetCity, targetBarangay) {
    if ((locationData.provinces || []).length > 0) {
      provinceList.innerHTML = '';
      sortByName(locationData.provinces || []).forEach(function(p) {
        var div = document.createElement('div');
        div.className = 'chk-province-option';
        div.dataset.value = p.name;
        div.textContent = p.name;
        div.addEventListener('click', function(e) {
          e.stopPropagation();
          setProvinceValue(p.name);
          closeProvinceDropdown();
          provinceInput.dispatchEvent(new Event('change'));
        });
        provinceList.appendChild(div);
      });
    }
    var prov = targetProvince || provinceInput.value || '';
    if (prov) {
      var match = (locationData.provinces || []).find(function(p) {
        return normalizeLocationName(p.name) === normalizeLocationName(prov);
      });
      if (match) { setProvinceValue(match.name); populateCities(match.name, targetCity, targetBarangay); }
      else { setProvinceValue(prov); disableCityDropdown(); cityList.innerHTML = ''; setCityValue(''); brgyList.innerHTML = ''; setBrgyValue(''); disableBrgyDropdown(); if (postalInput) postalInput.value = ''; }
    } else {
      setProvinceValue('');
      disableCityDropdown();
      cityList.innerHTML = '';
      setCityValue('');
      brgyList.innerHTML = '';
      setBrgyValue('');
      disableBrgyDropdown();
      if (postalInput) postalInput.value = '';
    }
  }

  window.populateCheckoutLocationOptions = populateProvinces;

  provinceInput.addEventListener('change', function() {
    var v = provinceInput.value;
    if (!v) { disableCityDropdown(); cityList.innerHTML = ''; setCityValue(''); brgyList.innerHTML = ''; setBrgyValue(''); disableBrgyDropdown(); if (postalInput) postalInput.value = ''; return; }
    populateCities(v);
  });

  cityInput.addEventListener('change', function() {
    var prov = provinceInput.value;
    var city = cityInput.value;
    if (!city || !prov) { brgyList.innerHTML = ''; setBrgyValue(''); disableBrgyDropdown(); if (postalInput) postalInput.value = ''; return; }
    var cityOpt = cityList.querySelector('.chk-city-option[data-value="' + city.replace(/"/g, '\\"') + '"]');
    var provData = (locationData.provinces || []).find(function(p) { return normalizeLocationName(p.name) === normalizeLocationName(prov); });
    var cities = provData ? sortByName(provData.cities || []) : [];
    var cityRecord = null;
    if (cityOpt) {
      var idx = Array.from(cityList.querySelectorAll('.chk-city-option')).indexOf(cityOpt);
      cityRecord = idx >= 0 ? cities[idx] : null;
    }
    populateBarangays(prov, cityRecord ? cityRecord.name : city, '', cityRecord);
  });

  brgyInput.addEventListener('change', function() {
    var prov = provinceInput.value;
    var city = cityInput.value;
    var brgy = brgyInput.value;
    if (!brgy || !prov || !city) { if (postalInput) postalInput.value = ''; return; }
    var provData = (locationData.provinces || []).find(function(p) { return normalizeLocationName(p.name) === normalizeLocationName(prov); });
    var cityData = (provData && provData.cities || []).find(function(c) { return normalizeLocationName(c.name) === normalizeLocationName(city); });
    var brgyListData = cityData ? (cityData.barangays || []).map(function(b) { return normalizeBarangayEntry(b, cityData.postal || ''); }).filter(Boolean) : [];
    var match = brgyListData.find(function(b) { return normalizeLocationName(b.name) === normalizeLocationName(brgy); });
    if (postalInput) postalInput.value = match && match.postal ? match.postal : (cityData && cityData.postal ? cityData.postal : '');
  });
})();

function openCheckoutAddressModal() {
  document.getElementById('chkAddrModalTitle').innerHTML = '<i class="fas fa-map-marker-alt" style="color:var(--accent-primary);"></i> Add New Address';
  document.getElementById('chkAddrAction').value = 'add';
  document.getElementById('chkAddrId').value = '';
  document.getElementById('chkAddrLabel').value = 'Home';
  document.getElementById('chkAddrStreet').value = '';
  document.getElementById('chkAddrPostal').value = '';
  document.getElementById('chkAddrDefault').checked = false;
  var ps = document.getElementById('chkAddrProvince');
  var cs = document.getElementById('chkAddrCity');
  var bs = document.getElementById('chkAddrBarangay');
  if (ps) ps.value = '';
  document.getElementById('chkProvinceLabel').textContent = 'Select Province';
  if (cs) cs.value = '';
  document.getElementById('chkCityLabel').textContent = 'Select City / Municipality';
  document.getElementById('chkCityDropdown').classList.add('disabled');
  document.getElementById('chkCityList').innerHTML = '';
  if (bs) { bs.value = ''; }
  document.getElementById('chkBrgyLabel').textContent = 'Select Barangay';
  document.getElementById('chkBrgyDropdown').classList.add('disabled');
  document.getElementById('chkBrgyList').innerHTML = '';
  if (window.populateCheckoutLocationOptions) window.populateCheckoutLocationOptions();
  document.getElementById('chkAddrModal').classList.add('active');
}

function editCheckoutAddress(jsonStr) {
  try {
    var data = JSON.parse(jsonStr);
    document.getElementById('chkAddrModalTitle').innerHTML = '<i class="fas fa-edit" style="color:var(--accent-primary);"></i> Edit Address';
    document.getElementById('chkAddrAction').value = 'edit';
    document.getElementById('chkAddrId').value = data.Address_ID;
    document.getElementById('chkAddrLabel').value = data.Label || 'Home';
    document.getElementById('chkAddrStreet').value = data.Address_Street || '';
    document.getElementById('chkAddrPostal').value = data.Address_Postal || '';
    document.getElementById('chkAddrDefault').checked = (data.Is_Default == 1);
    if (window.populateCheckoutLocationOptions) {
      window.populateCheckoutLocationOptions(data.Address_Province || '', data.Address_City || '', data.Address_Barangay || '');
    } else {
      document.getElementById('chkAddrProvince').value = data.Address_Province || '';
      document.getElementById('chkProvinceLabel').textContent = data.Address_Province || 'Select Province';
      document.getElementById('chkAddrCity').value = data.Address_City || '';
      document.getElementById('chkCityLabel').textContent = data.Address_City || 'Select City / Municipality';
      document.getElementById('chkAddrBarangay').value = data.Address_Barangay || '';
      document.getElementById('chkBrgyLabel').textContent = data.Address_Barangay || 'Select Barangay';
    }
    document.getElementById('chkAddrModal').classList.add('active');
  } catch(e) { console.error('Failed to parse address:', e); }
}

function closeCheckoutAddressModal() {
  document.getElementById('chkAddrModal').classList.remove('active');
}

function submitCheckoutAddress(e) {
  e.preventDefault();
  var form = document.getElementById('chkAddrForm');
  if (submitCheckoutAddress._busy) return false;
  submitCheckoutAddress._busy = true;
  var formData = new FormData(form);
  formData.append('action', document.getElementById('chkAddrAction').value);
  formData.append('address_id', document.getElementById('chkAddrId').value);

  var saveBtn = form.querySelector('.modal-actions .btn:not(.secondary)');
  if (saveBtn) { saveBtn.disabled = true; saveBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving...'; }

  function restoreSaveBtn() {
    submitCheckoutAddress._busy = false;
    if (saveBtn) { saveBtn.disabled = false; saveBtn.innerHTML = '<i class="fas fa-check"></i> Save Address'; }
  }

  fetch('address_api.php', {
    method: 'POST',
    body: formData,
    credentials: 'include'
  })
  .then(function(r) { return r.json(); })
  .then(function(data) {
    restoreSaveBtn();
    if (data.success && data.address) {
      closeCheckoutAddressModal();
      var addr = data.address;
      var addrId = addr.Address_ID;
      var isEdit = document.getElementById('chkAddrAction').value === 'edit';
      var existingCard = document.getElementById('addr_' + addrId);

      if (existingCard) {
        // Update existing card in place
        var labelEl = existingCard.querySelector('[style*="font-weight: 800"]');
        if (labelEl) {
          var defBadge = labelEl.querySelector('span');
          var hasDefault = addr.Is_Default == 1;
          if (defBadge && !hasDefault) defBadge.remove();
          if (!defBadge && hasDefault) {
            labelEl.insertAdjacentHTML('beforeend', '<span style="font-size:0.7rem;font-weight:700;background:var(--accent-primary);color:#fff;padding:2px 6px;border-radius:4px;text-transform:uppercase;">Default</span>');
          }
        }
        var addrBody = existingCard.querySelector('[style*="white-space: pre-line"]');
        if (addrBody) addrBody.textContent = addr.Full_Address;
        var phoneEl = existingCard.querySelectorAll('[style*="font-size: 0.90rem"]');
        if (phoneEl[0]) phoneEl[0].textContent = addr.Contact_Number || '';
        selectAddress(addrId);
      } else {
        // Build new card and insert it
        var icon = addr.Label === 'Work' ? 'fa-building' : 'fa-home';
        var defaultBadge = addr.Is_Default == 1 ? '<span style="font-size:0.7rem;font-weight:700;background:var(--accent-primary);color:#fff;padding:2px 6px;border-radius:4px;text-transform:uppercase;">Default</span>' : '';
        var phoneLine = addr.Contact_Number ? '<div style="font-size:0.90rem;color:var(--text-primary);margin-top:0;">' + escapeHtml(addr.Contact_Number) + '</div>' : '';
        var cardHtml = '<input type="radio" name="selected_address_id" value="' + addrId + '" required onchange="selectAddress(' + addrId + ')">'
          + '<div style="position:absolute;top:16px;right:18px;width:32px;height:32px;display:flex;align-items:center;justify-content:center;">'
          + '<i class="fas ' + icon + '" style="font-size:1.1rem;color:var(--text-primary);"></i></div>'
          + '<div style="flex-grow:1;">'
          + '<div style="font-weight:800;font-size:1rem;color:var(--text-primary);display:flex;align-items:center;gap:8px;margin-bottom:18px;">'
          + escapeHtml(addr.Label) + defaultBadge
          + '<button type="button" class="checkout-edit-addr-btn" data-address=\'' + JSON.stringify(addr).replace(/'/g, '&#39;') + '\' onclick="event.preventDefault();event.stopPropagation();editCheckoutAddress(this.getAttribute(\'data-address\'));" style="margin-left:auto;background:rgba(255,255,255,0.06);border:1px solid rgba(255,255,255,0.1);color:var(--text-secondary);cursor:pointer;width:26px;height:26px;border-radius:6px;display:inline-flex;align-items:center;justify-content:center;font-size:0.7rem;flex-shrink:0;transition:all 0.2s;"><i class="fas fa-pen"></i></button>'
          + '</div>' + phoneLine
          + '<div style="font-size:0.90rem;color:var(--text-secondary);margin-top:2px;white-space:pre-line;line-height:1.4;">' + escapeHtml(addr.Full_Address) + '</div>'
          + '</div>';

        var newLabel = document.createElement('label');
        newLabel.className = 'pm-card addr-card';
        newLabel.id = 'addr_' + addrId;
        newLabel.innerHTML = cardHtml;
        var grid = document.getElementById('checkoutAddressList');
        if (!grid) {
          grid = document.createElement('div');
          grid.id = 'checkoutAddressList';
          grid.style.cssText = 'display: grid; gap: 12px;';
          var noBannerEl = document.getElementById('deliveryNoBanner');
          if (noBannerEl && noBannerEl.parentNode) {
            noBannerEl.parentNode.insertBefore(grid, noBannerEl.nextSibling);
          }
        }
        if (grid) { grid.prepend(newLabel); }
        var noBanner = document.getElementById('deliveryNoBanner');
        if (noBanner) noBanner.style.display = 'none';
        selectAddress(addrId);
      }
    } else {
      alert(data.error || 'Failed to save address.');
    }
  })
  .catch(function() {
    restoreSaveBtn();
    alert('Network error. Please try again.');
  });
}

function escapeHtml(s) {
  var d = document.createElement('div');
  d.textContent = s || '';
  return d.innerHTML;
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>