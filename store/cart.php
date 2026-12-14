<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/header.php';

$cart = store_cart_items();
if (empty($cart)) {
  ?>
  <div class="store-content">
    <div class="store-section-header">
      <h2><i class="fas fa-shopping-bag"></i> Your Cart</h2>
      <div class="store-section-line"></div>
    </div>

    <div style="text-align:center; padding:40px 20px;">
      <i class="fas fa-shopping-bag"
        style="font-size:3rem; color:var(--text-muted); margin-bottom:18px; opacity:0.3;"></i>

      <h3
        style="font-size:1.25rem; color:var(--text-primary); margin-bottom:10px; font-weight:700; letter-spacing:-0.02em;">
        Your Cart is Empty
      </h3>

      <p style="color:var(--text-secondary); margin-bottom:24px; font-size:0.85rem;">
        Looks like you haven't added any kicks to your cart yet. Discover our premium collection.
      </p>

      <a class="btn" href="index.php"
        style="display:inline-flex; width:auto; min-width:200px; max-width:100%; border-radius:20px; box-sizing:border-box; padding:12px 24px; font-size:0.85rem; font-weight:700; text-transform:uppercase; justify-content:center; align-items:center; gap:8px;">
        <i class="fas fa-arrow-left"></i> Continue Shopping
      </a>
    </div>
  </div>
  <?php
  require_once __DIR__ . '/includes/footer.php';
  exit;
}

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

$available_items = [];
$out_of_stock_items = [];
$stockClamped = false;

foreach ($cart as $item) {
  if (!isset($item['cart_index']))
    continue;
  $idx = $item['cart_index'];
  $pid = (int) ($item['product_id'] ?? 0);
  if (!isset($items[$pid]))
    continue;

  $it = $items[$pid];
  $qty = (int) ($item['qty'] ?? 1);

  $variantLabel = '';
  $variantImage = '';
  $stock = 0;

  if (!empty($item['variant_id'])) {
    $vId = (int) $item['variant_id'];
    $vStmt = $conn->prepare("SELECT 
            COALESCE(s.Size, '') AS size_name, 
            COALESCE(c.Color_Name, '') AS color_name,
            COALESCE(pv.Image, '') AS variant_image,
            COALESCE((SELECT SUM(Quantity_In_Stock) FROM inventory WHERE Variant_ID = ?), 0) as stock
            FROM product_variants pv
            LEFT JOIN sizes s ON pv.Size_ID = s.Size_ID
            LEFT JOIN colors c ON pv.Color_ID = c.Color_ID
            WHERE pv.Variant_ID = ?");
    $vStmt->execute([$vId, $vId]);
    $vInfo = $vStmt->fetch(PDO::FETCH_ASSOC);
    if ($vInfo) {
      $variantLabel = trim((($vInfo['size_name'] ?? '') . (!empty($vInfo['size_name']) && !empty($vInfo['color_name']) ? ' / ' : '') . ($vInfo['color_name'] ?? '')));
      $stock = (int) $vInfo['stock'];
      $variantImage = $vInfo['variant_image'] ?? '';
    }
  } else {
    $stStmt = $conn->prepare("SELECT COALESCE(SUM(Quantity_In_Stock), 0) as stock FROM inventory i JOIN product_variants pv ON i.Variant_ID = pv.Variant_ID WHERE pv.Product_ID = ?");
    $stStmt->execute([$pid]);
    $stock = (int) $stStmt->fetchColumn();
  }

  if ($stock > 0 && $qty > $stock) {
    $_SESSION['cart'][$idx]['qty'] = $stock;
    $qty = $stock;
    $stockClamped = true;
  }

  $data = [
    'product' => $it,
    'cart_index' => $idx,
    'qty' => $qty,
    'variant_id' => $item['variant_id'] ?? null,
    'variant_label' => $variantLabel,
    'variant_image' => $variantImage ?? '',
    'stock' => $stock,
    'is_b1t1' => (!empty($item['product_id']) && in_array((int) $item['product_id'], store_b1t1_product_ids($conn), true)) || (!empty($item['variant_id']) && in_array((int) $item['variant_id'], store_b1t1_variant_ids($conn), true)),
  ];

  if ($stock > 0) {
    $available_items[] = $data;
  } else {
    $out_of_stock_items[] = $data;
  }
}

if ($stockClamped && !empty($_SESSION['customer_id'])) {
  store_save_customer_cart($conn, (int) $_SESSION['customer_id'], $_SESSION['cart']);
}
?>

<div class="store-content">
  <div id="storeToast" class="store-toast" aria-live="polite"></div>
  <div id="removeItemModal" class="remove-modal" aria-hidden="true">
    <div class="remove-modal-card">
      <h3>Remove item?</h3>
      <p>Are you sure you want to remove this item from your cart?</p>
      <div class="remove-modal-actions">
        <button type="button" id="cancelRemoveBtn" class="btn secondary">Cancel</button>
        <button type="button" id="confirmRemoveBtn" class="btn">Remove</button>
      </div>
    </div>
  </div>
  <style>
    .cart-grid {
      display: grid;
      grid-template-columns: minmax(0, 1fr) 280px;
      gap: 24px;
      align-items: start;
    }

    .cart-items-scroll {
      grid-column: 1;
      height: auto;
      min-width: 0;
    }

    .cart-grid .store-card {
      width: 100%;
      box-sizing: border-box;
    }

    .cart-grid .cart-summary {
      width: 100%;
      margin-top: 0 !important;
      box-sizing: border-box;
      position: sticky;
      top: 90px;
    }

    @media (max-width: 768px) {
      .cart-grid {
        grid-template-columns: 1fr;
      }
    }

    .cart-group-title {
      font-size: 1rem;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.1em;
      color: var(--text-secondary);
      margin-bottom: 10px;
      transform: translate(7px);
      border-bottom: 2px solid var(--border-color);
      padding-top: 8px;
      padding-bottom: 8px;
    }

    .cart-item-row {
      display: grid;
      grid-template-columns: 40px 60px 1fr auto auto;
      gap: 14px;
      align-items: center;
      padding: 10px 0;
      border-bottom: 1px solid var(--border-light);
    }

    .cart-item-row:last-child {
      border-bottom: none;
    }

    .cart-checkbox-wrap {
      display: flex;
      align-items: center;
      justify-content: center;
    }

    input[type="checkbox"].cart-chk {
      width: 22px;
      height: 22px;
      cursor: pointer;
      accent-color: var(--accent-primary);
    }

    .cart-item-img {
      width: 60px;
      height: 72px;
      background: var(--bg-secondary);
      border: 1px solid var(--border-color);
      padding: 4px;
    }

    .cart-item-img img {
      width: 100%;
      height: 100%;
      object-fit: cover;
    }

    .cart-item-info h4 {
      font-size: 0.9rem;
      font-weight: 700;
      color: var(--text-primary);
      margin-bottom: 4px;
    }

    .cart-item-variant {
      font-size: 0.85rem;
      color: var(--text-muted);
      font-weight: 600;
    }

    .cart-item-price {
      font-size: 1rem;
      font-weight: 800;
      color: var(--text-primary);
    }

    .qty-controls {
      display: flex;
      align-items: center;
      gap: 10px;
      background: rgba(255, 255, 255, 0.05);
      padding: 4px;
      border-radius: var(--radius-sm);
      border: 1px solid var(--border-color);
    }

    .qty-btn {
      background: transparent;
      border: none;
      color: var(--text-primary);
      font-size: 1rem;
      width: 30px;
      height: 30px;
      border-radius: var(--radius-sm);
      cursor: pointer;
      display: flex;
      align-items: center;
      justify-content: center;
      transition: all 0.2s;
    }

    .qty-btn:hover:not(:disabled) {
      background: rgba(255, 255, 255, 0.1);
    }

    .qty-btn:disabled {
      opacity: 0.3;
      cursor: not-allowed;
    }

    .qty-num {
      font-size: 0.95rem;
      font-weight: 700;
      width: 30px;
      text-align: center;
      border: none;
      background: transparent;
      color: var(--text-primary);
      pointer-events: none;
    }

    .cart-item-actions {
      display: flex;
      align-items: center;
      gap: 12px;
    }

    .btn-remove {
      background: transparent;
      border: none;
      color: var(--text-muted);
      font-size: 1.1rem;
      cursor: pointer;
      transition: all 0.2s;
      padding: 8px;
      border-radius: 5px;
    }

    .btn-remove:hover {
      color: var(--accent-hover);
      background: rgba(217, 4, 41, 0.1);
    }

    .store-toast {
      position: fixed;
      right: 20px;
      bottom: 20px;
      background: rgba(20, 20, 20, 0.95);
      color: #fff;
      border-radius: 20px;
      padding: 6px 14px;
      font-size: 0.78rem;
      font-weight: 600;
      box-shadow: 0 4px 14px rgba(0, 0, 0, 0.3);
      opacity: 0;
      pointer-events: none;
      transform: translateY(12px);
      transition: all 0.24s ease;
      z-index: 1000;
    }

    .store-toast.show {
      opacity: 1;
      transform: translateY(0);
    }

    .remove-modal {
      position: fixed;
      inset: 0;
      display: none;
      align-items: center;
      justify-content: center;
      background: rgba(0, 0, 0, 0.55);
      z-index: 1100;
      padding: 20px;
    }

    .remove-modal.show {
      display: flex;
    }

    .remove-modal-card {
      width: min(420px, 100%);
      background: var(--bg-secondary);
      border: 1px solid var(--border-color);
      border-radius: var(--radius-md);
      padding: 24px;
      box-shadow: 0 18px 60px rgba(0, 0, 0, 0.35);
    }

    .remove-modal-card h3 {
      margin: 0 0 12px;
      color: var(--text-primary);
      font-size: 1.15rem;
    }

    .remove-modal-card p {
      margin: 0 0 20px;
      color: var(--text-secondary);
      line-height: 1.6;
    }

    .remove-modal-actions {
      display: flex;
      justify-content: flex-end;
      gap: 10px;
    }

    .remove-modal-actions .btn {
      min-width: 100px;
      justify-content: center;
    }

    .oos-pill {
      display: inline-block;
      background: rgba(239, 68, 68, 0.15);
      border: 1px solid rgba(239, 68, 68, 0.3);
      color: var(--status-error);
      font-size: 0.75rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.05em;
      padding: 4px 10px;
      border-radius: 6px;
      margin-top: 8px;
    }

    .oos-row {
      opacity: 0.6;
      filter: grayscale(50%);
    }

    .cart-summary {
      margin-top: 0 !important;
      justify-content: flex-start;
      margin-left: auto;
      width: 250px;
      height: 320px;
      padding: 16px 18px;
      background: #080304;
      border: 1px solid #4D4D4F;
      border-radius: var(--radius-md);
      display: flex;
      flex-direction: column;
      align-items: flex-end;
      gap: 10px;
      box-sizing: border-box;
    }

    .cart-summary-title {
      width: 100%;
      font-size: 1.1rem;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.1em;
      color: var(--text-secondary);
      margin-bottom: 16px;
      border-bottom: 2px solid var(--border-color);
      padding-bottom: 7px;
    }

    .total-label {
      font-weight: 500;
    }

    .cart-total {
      width: 100%;
      display: flex;
      justify-content: space-between;
      align-items: center;
      font-size: 1.1rem;
      font-weight: 700;
      color: var(--text-primary);
      letter-spacing: -0.04em;
      margin-top: -5px;
    }

    @media (max-width: 1024px) {
      .cart-grid {
        grid-template-columns: 1fr;
        gap: 16px;
      }

      .cart-summary {
        width: 100% !important;
        height: auto !important;
        margin-left: 0 !important;
        margin-top: 14px !important;
        position: sticky !important;
        bottom: 12px !important;
        z-index: 99 !important;
        padding: 12px 14px !important;
        background: rgba(8, 3, 4, 0.94) !important;
        backdrop-filter: blur(12px) !important;
        -webkit-backdrop-filter: blur(12px) !important;
        border: 1px solid #4D4D4F !important;
        border-radius: 14px !important;
        box-shadow: 0 -6px 24px rgba(0, 0, 0, 0.6) !important;
        gap: 8px !important;
      }

      .cart-summary-title {
        font-size: 0.9rem !important;
        margin-bottom: 8px !important;
        padding-bottom: 4px !important;
        letter-spacing: 0.08em !important;
      }

      .cart-total {
        font-size: 1rem !important;
        margin-top: 0 !important;
        margin-bottom: 2px !important;
      }

      .cart-summary .btn {
        padding: 9px 14px !important;
        font-size: 0.8rem !important;
        border-radius: 18px !important;
      }

      .cart-summary .btn.secondary {
        padding: 7px 14px !important;
        font-size: 0.78rem !important;
      }
    }

    @media (max-width: 768px) {
      .cart-item-row {
        grid-template-columns: 32px 64px 1fr;
        gap: 10px;
        padding: 12px 0;
      }

      .cart-item-img {
        width: 64px;
        height: 76px;
      }

      .cart-item-info h4 {
        font-size: 0.85rem;
      }

      .cart-item-price {
        font-size: 0.95rem;
      }

      .cart-item-actions {
        grid-column: 1 / -1;
        display: flex;
        justify-content: space-between;
        align-items: center;
        width: 100%;
        margin-top: 6px;
        padding-top: 6px;
        border-top: 1px dashed var(--border-light);
      }
    }

    @media (max-width: 480px) {
      .cart-item-row {
        grid-template-columns: 28px 52px 1fr;
        gap: 8px;
      }

      .cart-item-img {
        width: 52px;
        height: 62px;
      }

      .qty-controls {
        gap: 4px;
        padding: 2px;
      }

      .qty-btn {
        width: 26px;
        height: 26px;
        font-size: 0.85rem;
      }

      .qty-num {
        width: 24px;
        font-size: 0.85rem;
      }
    }
  </style>

  <div class="store-section-header">
    <h2><i class="fas fa-shopping-bag"></i> Your Cart</h2>
    <div class="store-section-line"></div>
  </div>

  <form id="cartCheckoutForm" action="checkout.php" method="GET">
    <div class="cart-grid">
      <div class="cart-items-scroll">

        <!-- AVAILABLE ITEMS -->
        <?php if (!empty($available_items)): ?>
          <div class="store-card">
            <div class="cart-group-title"
              style="display:flex; justify-content:space-between; align-items:center; transform:none; padding-right:10px;">
              <span>SHOPPING CART</span>
              <label
                style="display:inline-flex; align-items:center; gap:8px; font-size:0.8rem; font-weight:700; text-transform:none; letter-spacing:normal; cursor:pointer; color:var(--text-primary);">
                <input type="checkbox" id="selectAllCart" class="cart-chk" checked style="width:18px; height:18px;">
                Select All
              </label>
            </div>
            <?php foreach ($available_items as $item):
              $it = $item['product'] ?? [];
              $q = min((int)($item['qty'] ?? 0), (int)($item['stock'] ?? 0)); // Safely clamp visually
              $isB1t1 = !empty($item['is_b1t1']);
              ?>
              <div class="cart-item-row" data-index="<?= (int) ($item['cart_index'] ?? 0) ?>"
                data-product-id="<?= (int) ($item['product_id'] ?? 0) ?>"
                data-price="<?= number_format((float) ($it['Selling_Price'] ?? 0), 2, '.', '') ?>"<?= $isB1t1 ? ' data-b1t1="1"' : '' ?>>
                <div class="cart-checkbox-wrap">
                  <input type="checkbox" name="selected_items[]" value="<?= $item['cart_index'] ?>"
                    class="cart-chk item-checkbox" checked>
                </div>
                <div class="cart-item-img">
                  <?php $img = store_resolve_product_image_url($item['variant_image'] ?? '', $it['display_image'] ?? $it['Image_Path'] ?? ''); ?>
                  <img src="<?= htmlspecialchars($img) ?>" alt="Product"
                    onerror="this.onerror=null;this.src='../IMAGES/placeholder.png';">
                </div>
                <div class="cart-item-info">
                  <h4><?= htmlspecialchars($it['Product_Name']) ?></h4>
                  <?php if ($item['variant_label']): ?>
                    <div class="cart-item-variant">Variant: <?= htmlspecialchars($item['variant_label']) ?></div>
                  <?php endif; ?>
                  <?php if ($isB1t1): ?>
                    <div style="font-size: 0.72rem; color:#e74c3c; font-weight:800; margin-top:4px;">
                      <i class="fas fa-tag"></i> Buy 1 Take 1<?= ($q >= 2) ? ' &mdash; +' . intdiv($q, 2) . ' FREE' : '' ?>
                    </div>
                  <?php endif; ?>
                  <div style="font-size: 0.75rem; color:var(--status-success); font-weight:700; margin-top:4px;">Stock:
                    <?= $item['stock'] ?> left
                  </div>
                </div>
                <div class="cart-item-price">
                  ₱<span class="p-val"><?= number_format($it['Selling_Price'], 2) ?></span>
                </div>
                <div class="cart-item-actions">
                  <div class="qty-controls">
                    <button type="button" class="qty-btn btn-minus" <?= $q <= 1 ? 'disabled' : '' ?>><i
                        class="fas fa-minus"></i></button>
                    <div class="qty-num val-qty"><?= $q ?></div>
                    <button type="button" class="qty-btn btn-plus" <?= $q >= $item['stock'] ? 'disabled' : '' ?>
                      data-max="<?= (int) $item['stock'] ?>"><i class="fas fa-plus"></i></button>
                  </div>
                  <button type="button" class="btn-remove" title="Remove from cart"><i class="fas fa-trash"></i></button>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>

        <!-- OUT OF STOCK ITEMS -->
        <?php if (!empty($out_of_stock_items)): ?>
          <div class="store-card">
            <div class="cart-group-title" style="color:var(--status-error);">Out of Stock</div>
            <p style="font-size:0.9rem; color:var(--text-muted); margin-bottom:16px;">These items are currently heavily
              requested and ran out of stock. They cannot be processed for checkout.</p>
            <?php foreach ($out_of_stock_items as $item):
              $it = $item['product']; ?>
              <div class="cart-item-row oos-row" data-index="<?= $item['cart_index'] ?>">
                <div class="cart-checkbox-wrap">
                  <input type="checkbox" disabled class="cart-chk">
                </div>
                <div class="cart-item-img">
                  <?php $img = store_resolve_product_image_url($item['variant_image'] ?? '', $it['display_image'] ?? $it['Image_Path'] ?? ''); ?>
                  <img src="<?= htmlspecialchars($img) ?>" alt="Product"
                    onerror="this.onerror=null;this.src='../IMAGES/placeholder.png';">
                </div>
                <div class="cart-item-info">
                  <h4><?= htmlspecialchars($it['Product_Name']) ?></h4>
                  <?php if ($item['variant_label']): ?>
                    <div class="cart-item-variant">Variant: <?= htmlspecialchars($item['variant_label']) ?></div>
                  <?php endif; ?>
                  <span class="oos-pill">Out of Stock</span>
                </div>
                <div class="cart-item-price" style="color:var(--text-muted);">
                  ₱<?= number_format($it['Selling_Price'], 2) ?>
                </div>
                <div class="cart-item-actions">
                  <div class="qty-controls" style="opacity:0.4;">
                    <button type="button" class="qty-btn" disabled><i class="fas fa-minus"></i></button>
                    <div class="qty-num val-qty"><?= $item['qty'] ?></div>
                    <button type="button" class="qty-btn" disabled><i class="fas fa-plus"></i></button>
                  </div>
                  <button type="button" class="btn-remove" title="Remove from cart"><i class="fas fa-trash"></i></button>
                </div>
              </div>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>

      <!-- SUMMARY -->
      <div class="cart-summary">
        <div class="cart-summary-title">Summary</div>

        <div class="cart-total">
          <span class="total-label">Total:</span>
          <span>₱ <span id="grandTotal">0.00</span></span>
        </div>

        <div style="width:100%; margin-top:auto; display:flex; flex-direction:column; gap:10px;">
          <button id="checkoutBtn" type="submit" class="btn"
            style="width:100%; border-radius: 20px; box-sizing:border-box; padding:12px 16px; font-size:0.85rem; font-weight:700; text-transform:uppercase;">
            <i class="fas fa-check-circle"></i> Proceed to Checkout
          </button>

          <a class="btn secondary" href="index.php"
            style="width:100%; border-radius: 20px; box-sizing:border-box; padding:12px 16px; font-size:0.85rem; font-weight:700; margin-left:0;">
            <i class="fas fa-arrow-left"></i> Continue Shopping
          </a>
        </div>

        <p id="checkoutMsg" style="color:var(--status-error);font-size:0.85rem;margin:0;display:none;">Add or select
          available items to proceed.</p>
      </div>
    </div>
  </form>
</div>

<script>
  document.addEventListener('DOMContentLoaded', () => {

    let pendingRemoveIndex = null;
    let pendingRemoveRow = null;

    function showStoreToast(message) {
      const toast = document.getElementById('storeToast');
      if (!toast) return;
      toast.innerText = message;
      toast.classList.add('show');
      clearTimeout(showStoreToast.timeoutId);
      showStoreToast.timeoutId = setTimeout(() => {
        toast.classList.remove('show');
      }, 2600);
    }

    function openRemoveModal(index, row) {
      const modal = document.getElementById('removeItemModal');
      if (!modal) return;
      pendingRemoveIndex = index;
      pendingRemoveRow = row;
      modal.classList.add('show');
      modal.setAttribute('aria-hidden', 'false');
    }

    function closeRemoveModal() {
      const modal = document.getElementById('removeItemModal');
      if (!modal) return;
      modal.classList.remove('show');
      modal.setAttribute('aria-hidden', 'true');
      pendingRemoveIndex = null;
      pendingRemoveRow = null;
    }

    function updateCartBadgeCount() {
      const badge = document.querySelector('.cart-btn .cart-badge');
      if (!badge) return;

      const uniqueItemCount = document.querySelectorAll('.cart-item-row').length;
      if (uniqueItemCount > 0) {
        badge.innerText = uniqueItemCount > 99 ? '99+' : uniqueItemCount;
        badge.style.display = 'inline-flex';
      } else {
        badge.style.display = 'none';
      }
    }

    function calculateTotal() {
      let total = 0;
      let selectedCount = 0;
      const rows = document.querySelectorAll('.cart-item-row:not(.oos-row)');
      rows.forEach(row => {
        const cb = row.querySelector('.item-checkbox');
        if (cb && cb.checked) {
          const price = parseFloat(row.dataset.price || 0);
          const qty = parseInt(row.querySelector('.val-qty').innerText || 0);
          total += (price * qty);
          selectedCount++;
        }
      });

      const selectAll = document.getElementById('selectAllCart');
      if (selectAll && rows.length > 0) {
        selectAll.checked = (selectedCount === rows.length);
      }

      document.getElementById('grandTotal').innerText = total.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

      const btn = document.getElementById('checkoutBtn');
      const msg = document.getElementById('checkoutMsg');
      const oosCount = document.querySelectorAll('.cart-item-row.oos-row').length;
      if (oosCount > 0) {
        btn.disabled = true;
        btn.style.opacity = '0.4';
        btn.style.cursor = 'not-allowed';
        msg.innerText = 'Remove out-of-stock items to proceed.';
        msg.style.display = 'block';
      } else if (selectedCount === 0) {
        btn.disabled = true;
        btn.style.opacity = '0.4';
        btn.style.cursor = 'not-allowed';
        msg.innerText = 'Add or select available items to proceed.';
        msg.style.display = 'block';
      } else {
        btn.disabled = false;
        btn.style.opacity = '1';
        btn.style.cursor = 'pointer';
        msg.style.display = 'none';
      }
    }

    const selectAllBtn = document.getElementById('selectAllCart');
    if (selectAllBtn) {
      selectAllBtn.addEventListener('change', (e) => {
        const checked = e.target.checked;
        document.querySelectorAll('.cart-item-row:not(.oos-row) .item-checkbox').forEach(cb => {
          cb.checked = checked;
        });
        calculateTotal();
      });
    }

    function updateCartAction(index, action, qty = 1, callback) {
      const formData = new FormData();
      formData.append('index', index);
      formData.append('action', action);
      if (qty) formData.append('qty', qty);

      fetch('cart_action.php', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(data => {
          if (data.success) {
            if (data.adjusted || data.out_of_stock) {
              alert(data.message || 'Cart updated.');
            }
            updateCartBadgeCount();
            if (typeof data.qty === 'number') {
              const row = document.querySelector(`.cart-item-row[data-index="${index}"]`);
              if (row) {
                const qtyTxt = row.querySelector('.val-qty');
                const btnPlus = row.querySelector('.btn-plus');
                const btnMinus = row.querySelector('.btn-minus');
                if (qtyTxt) qtyTxt.innerText = data.qty;
                const qString = qtyTxt ? qtyTxt.innerText : String(data.qty);
                const rowQty = parseInt(qString) || data.qty;
                if (btnPlus) btnPlus.disabled = rowQty >= (parseInt(btnPlus.dataset.max) || rowQty);
                if (btnMinus) btnMinus.disabled = rowQty <= 1;
              }
            }
            if (data.adjusted && typeof data.stock === 'number') {
              const row = document.querySelector(`.cart-item-row[data-index="${index}"]`);
              if (row) {
                const qtyTxt = row.querySelector('.val-qty');
                const btnPlus = row.querySelector('.btn-plus');
                const btnMinus = row.querySelector('.btn-minus');
                if (qtyTxt) qtyTxt.innerText = data.stock;
                if (btnPlus) {
                  btnPlus.disabled = data.stock <= 0 || parseInt(qtyTxt?.innerText || 0) >= data.stock;
                  btnPlus.dataset.max = data.stock;
                }
                if (btnMinus) btnMinus.disabled = parseInt(qtyTxt?.innerText || 0) <= 1;
              }
            }
            if (data.out_of_stock) {
              const row = document.querySelector(`.cart-item-row[data-index="${index}"]`);
              if (row) {
                row.classList.add('oos-row');
                const cb = row.querySelector('.item-checkbox');
                if (cb) {
                  cb.checked = false;
                  cb.disabled = true;
                }
                const btnPlus = row.querySelector('.btn-plus');
                const btnMinus = row.querySelector('.btn-minus');
                if (btnPlus) btnPlus.disabled = true;
                if (btnMinus) btnMinus.disabled = true;
              }
            }
            if (callback) callback();
            updateCartBadgeCount();
            calculateTotal();
            if (document.querySelectorAll('.cart-item-row').length === 0) {
              window.location.reload();
            }
          } else {
            alert(data.error || 'Server error updating cart.');
          }
        });
    }

    document.querySelectorAll('.cart-item-row').forEach(row => {
      const index = row.dataset.index;

      const cb = row.querySelector('.item-checkbox');
      if (cb) cb.addEventListener('change', calculateTotal);

      const remBtn = row.querySelector('.btn-remove');
      if (remBtn) {
        remBtn.addEventListener('click', () => {
          openRemoveModal(index, row);
        });
      }

      const btnPlus = row.querySelector('.btn-plus');
      const btnMinus = row.querySelector('.btn-minus');
      const qtyTxt = row.querySelector('.val-qty');

      if (btnPlus && btnMinus && qtyTxt) {
        const step = 1;
        btnPlus.disabled = parseInt(qtyTxt.innerText) >= parseInt(btnPlus.dataset.max);

        btnPlus.addEventListener('click', () => {
          let max = parseInt(btnPlus.dataset.max);
          let current = parseInt(qtyTxt.innerText);
          let next = current + step;
          if (next > max) next = max;
          if (next > current) {
            qtyTxt.innerText = next;
            btnMinus.disabled = next <= 1;
            if (next >= max) btnPlus.disabled = true;
            updateCartAction(index, 'update', next);
          }
        });
        btnMinus.addEventListener('click', () => {
          let current = parseInt(qtyTxt.innerText);
          if (current > 1) {
            let prev = current - 1;
            qtyTxt.innerText = prev;
            btnPlus.disabled = false;
            if (prev <= 1) btnMinus.disabled = true;
            updateCartAction(index, 'update', prev);
          }
        });
      }
    });

    document.getElementById('cancelRemoveBtn')?.addEventListener('click', closeRemoveModal);
    document.getElementById('confirmRemoveBtn')?.addEventListener('click', () => {
      if (pendingRemoveIndex === null || !pendingRemoveRow) {
        closeRemoveModal();
        return;
      }

      pendingRemoveRow.style.opacity = '0.3';
      updateCartAction(pendingRemoveIndex, 'remove', null, () => {
        pendingRemoveRow.remove();
        closeRemoveModal();
        showStoreToast('Item removed from your cart.');
        updateCartBadgeCount();
        calculateTotal();
        if (document.querySelectorAll('.cart-item-row').length === 0) {
          setTimeout(() => window.location.reload(), 300);
        }
      });
    });

    document.getElementById('removeItemModal')?.addEventListener('click', (event) => {
      if (event.target.id === 'removeItemModal') {
        closeRemoveModal();
      }
    });

    updateCartBadgeCount();
    calculateTotal();

    // Prevent spam-clicking the checkout button
    const cartForm = document.getElementById('cartCheckoutForm');
    if (cartForm) {
      cartForm.addEventListener('submit', function () {
        const btn = document.getElementById('checkoutBtn');
        if (btn && !btn.disabled) {
          btn.disabled = true;
          btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Loading...';
        }
      });
    }
  });
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>