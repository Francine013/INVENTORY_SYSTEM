<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/header.php';

$id = intval($_GET['id'] ?? 0);
if (!$id) {
  $_SESSION['store_msg'] = 'Product not found';
  header('Location: index.php');
  exit;
}

$stmt = $conn->prepare("SELECT p.Product_ID, p.Product_Name, p.Brand, p.Selling_Price, p.Image_Path, p.Code_Name AS Description,
COALESCE(inv.total_stock,0) as total_stock,
COALESCE(p.Avg_Rating, 0) as avg_rating,
COALESCE(p.Review_Count, 0) as review_count
FROM products p
LEFT JOIN (
  SELECT pv.Product_ID, SUM(i.Quantity_In_Stock) as total_stock
  FROM product_variants pv
  JOIN inventory i ON pv.Variant_ID = i.Variant_ID
  GROUP BY pv.Product_ID
) inv ON p.Product_ID = inv.Product_ID
WHERE p.Product_ID = ? LIMIT 1");
$stmt->execute([$id]);
$p = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$p) {
  $_SESSION['store_msg'] = 'Product not found';
  header('Location: index.php');
  exit;
}

// check promo for this product
$promoFor = $conn->prepare("SELECT pr.* FROM promotions pr JOIN promotion_products pp ON pr.Promo_ID = pp.Promo_ID WHERE pp.Product_ID = ? AND pr.Is_Active = 1 AND CURDATE() BETWEEN pr.Start_Date AND pr.End_Date LIMIT 1");
$promoFor->execute([$id]);
$pp = $promoFor->fetch(PDO::FETCH_ASSOC);
$price = $p['Selling_Price'];
$old = null;
if ($pp) {
  if ($pp['Discount_Type'] == 'PERCENTAGE') {
    $old = $price;
    $price = round($price * (1 - ($pp['Discount_Value'] / 100)), 2);
  } else if ($pp['Discount_Type'] == 'FIXED') {
    $old = $price;
    $price = max(0, $price - floatval($pp['Discount_Value']));
  }
}

$variantStmt = $conn->prepare("SELECT pv.Variant_ID, COALESCE(s.Size, '') AS size_name, COALESCE(c.Color_Name, '') AS color_name, COALESCE(pv.Image, '') AS image, COALESCE(SUM(i.Quantity_In_Stock), 0) AS stock
FROM product_variants pv
LEFT JOIN sizes s ON pv.Size_ID = s.Size_ID
LEFT JOIN colors c ON pv.Color_ID = c.Color_ID
LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
WHERE pv.Product_ID = ?
GROUP BY pv.Variant_ID, s.Size, c.Color_Name, pv.Image
ORDER BY s.Size, c.Color_Name");
$variantStmt->execute([$id]);
$variants = $variantStmt->fetchAll(PDO::FETCH_ASSOC);
$availableVariants = array_values(array_filter($variants, function ($variant) {
  return (int) ($variant['stock'] ?? 0) > 0;
}));

// Resolve main fallback image
$imgSrc = store_resolve_product_image_url($availableVariants[0]['image'] ?? '', $p['Image_Path'] ?? '');

// Collect all unique product & variant image URLs for slideshow
$allProductImages = [];

$addImageUrl = function ($candidate) use (&$allProductImages) {
  $candidate = trim((string) ($candidate ?? ''));
  if ($candidate === '')
    return;
  $resolved = store_resolve_product_image_url('', $candidate);
  if ($resolved && !in_array($resolved, $allProductImages) && strpos($resolved, 'placeholder.png') === false) {
    $allProductImages[] = $resolved;
  }
};

// 1. Product Main Image
$addImageUrl($p['Image_Path'] ?? '');

// 2. Variant Main Images
foreach ($variants as $v) {
  $addImageUrl($v['image'] ?? '');
}

// 3. Variant Multi-Images (from variant_images table)
try {
  $hasViTable = (bool) $conn->query("SHOW TABLES LIKE 'variant_images'")->fetchColumn();
  if ($hasViTable) {
    $viStmt = $conn->prepare("
      SELECT vi.Image_Path 
      FROM variant_images vi 
      JOIN product_variants pv ON vi.Variant_ID = pv.Variant_ID 
      WHERE pv.Product_ID = ? 
      ORDER BY vi.Sort_Order ASC, vi.Image_ID ASC
    ");
    $viStmt->execute([$id]);
    while ($row = $viStmt->fetch(PDO::FETCH_ASSOC)) {
      $addImageUrl($row['Image_Path']);
    }
  }
} catch (Exception $e) {
}

// 4. Product Multi-Images (from product_images table if present)
try {
  $hasPiTable = (bool) $conn->query("SHOW TABLES LIKE 'product_images'")->fetchColumn();
  if ($hasPiTable) {
    $piStmt = $conn->prepare("SELECT Image_Path FROM product_images WHERE Product_ID = ? ORDER BY Sort_Order ASC, Image_ID ASC");
    $piStmt->execute([$id]);
    while ($row = $piStmt->fetch(PDO::FETCH_ASSOC)) {
      $addImageUrl($row['Image_Path']);
    }
  }
} catch (Exception $e) {
}

// Fallback if no images found
if (empty($allProductImages)) {
  $allProductImages[] = $imgSrc;
}
?>

<div class="store-content">
  <style>
    .product-page-container {
      max-width: 960px;
      margin: 24px auto 48px;
      padding: 0 16px;
    }

    .product-detail-layout {
      display: grid;
      grid-template-columns: 1.05fr 0.95fr;
      gap: 32px;
      align-items: start;
    }

    @media (max-width: 860px) {
      .product-detail-layout {
        grid-template-columns: 1fr;
        gap: 24px;
      }
    }

    .product-gallery-container {
      position: sticky;
      top: 85px;
      display: flex;
      flex-direction: column;
      gap: 12px;
      width: 100%;
    }

    .slideshow-wrapper {
      position: relative;
      width: 100%;
      aspect-ratio: 1;
      background: #111;
      border-radius: 12px;
      overflow: hidden;
      border: 1px solid var(--border-color, rgba(255, 255, 255, 0.08));
      display: flex;
      align-items: center;
      justify-content: center;
      box-shadow: 0 6px 24px rgba(0, 0, 0, 0.4);
    }

    .slideshow-track {
      display: flex;
      width: 100%;
      height: 100%;
      transition: transform 0.45s cubic-bezier(0.22, 1, 0.36, 1);
    }

    .slide-item {
      min-width: 100%;
      height: 100%;
      display: flex;
      align-items: center;
      justify-content: center;
      padding: 20px;
      box-sizing: border-box;
    }

    .slide-item img {
      max-width: 100%;
      max-height: 100%;
      object-fit: contain;
      filter: drop-shadow(0 10px 18px rgba(0, 0, 0, 0.45));
      transition: transform 0.35s ease;
    }

    .slide-item:hover img {
      transform: scale(1.05);
    }

    .slideshow-prev,
    .slideshow-next {
      position: absolute;
      top: 50%;
      transform: translateY(-50%);
      width: 32px;
      height: 32px;
      border-radius: 50%;
      background: rgba(18, 18, 18, 0.75);
      color: #fff;
      border: 1px solid rgba(255, 255, 255, 0.15);
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 0.78rem;
      cursor: pointer;
      z-index: 10;
      transition: all 0.2s ease;
      backdrop-filter: blur(8px);
    }

    .slideshow-prev:hover,
    .slideshow-next:hover {
      background: var(--accent-primary, #B00020);
      border-color: var(--accent-primary, #B00020);
      transform: translateY(-50%) scale(1.06);
    }

    .slideshow-prev {
      left: 10px;
    }

    .slideshow-next {
      right: 10px;
    }

    .slideshow-badge {
      position: absolute;
      bottom: 10px;
      right: 10px;
      background: rgba(0, 0, 0, 0.7);
      color: #DADBDD;
      font-size: 0.68rem;
      font-weight: 700;
      padding: 2px 8px;
      border-radius: 12px;
      backdrop-filter: blur(8px);
      letter-spacing: 0.05em;
      border: 1px solid rgba(255, 255, 255, 0.1);
    }

    .thumbnails-strip {
      display: flex;
      gap: 8px;
      overflow-x: auto;
      padding: 2px 1px;
      scrollbar-width: thin;
    }

    .thumb-btn {
      flex: 0 0 54px;
      height: 54px;
      border-radius: 8px;
      overflow: hidden;
      border: 1.5px solid transparent;
      background: #151515;
      padding: 3px;
      cursor: pointer;
      transition: all 0.2s ease;
      opacity: 0.6;
    }

    .thumb-btn:hover {
      opacity: 0.9;
      border-color: rgba(255, 255, 255, 0.3);
    }

    .thumb-btn.active {
      opacity: 1;
      border-color: var(--accent-primary, #B00020);
      box-shadow: 0 0 8px rgba(176, 0, 32, 0.4);
    }

    .thumb-btn img {
      width: 100%;
      height: 100%;
      object-fit: contain;
    }

    .product-info-panel {
      display: flex;
      flex-direction: column;
    }

    .brand-tag {
      font-size: 0.72rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.1em;
      color: var(--accent-primary, #e63946);
      margin-bottom: 4px;
    }

    .product-title {
      font-size: 1.45rem;
      font-weight: 800;
      line-height: 1.25;
      letter-spacing: -0.02em;
      color: var(--text-primary, #fff);
      margin: 0 0 8px 0;
    }

    .rating-summary {
      display: flex;
      align-items: center;
      gap: 6px;
      margin-bottom: 12px;
      font-size: 0.78rem;
    }

    .price-wrapper {
      display: flex;
      align-items: baseline;
      flex-wrap: wrap;
      gap: 8px;
      padding: 10px 0;
      border-top: 1px solid var(--border-color, rgba(255, 255, 255, 0.08));
      border-bottom: 1px solid var(--border-color, rgba(255, 255, 255, 0.08));
      margin-bottom: 16px;
    }

    .price-current {
      font-size: 1.35rem;
      font-weight: 800;
      color: var(--text-primary, #fff);
      letter-spacing: -0.02em;
    }

    .price-original {
      font-size: 0.95rem;
      color: var(--text-muted, #777);
      text-decoration: line-through;
    }

    .promo-tag {
      background: rgba(220, 38, 38, 0.15);
      color: #ef4444;
      border: 1px solid rgba(220, 38, 38, 0.3);
      font-size: 0.68rem;
      font-weight: 700;
      padding: 2px 8px;
      border-radius: 12px;
      text-transform: uppercase;
    }

    .stock-status-badge {
      margin-left: auto;
      font-size: 0.75rem;
      font-weight: 600;
      padding: 3px 10px;
      border-radius: 14px;
      border: 1px solid rgba(255, 255, 255, 0.15);
      background: rgba(255, 255, 255, 0.04);
      display: inline-flex;
      align-items: center;
      gap: 5px;
    }

    .product-description-section {
      margin-bottom: 16px;
    }

    .product-description-text {
      font-size: 0.82rem;
      line-height: 1.5;
      color: var(--text-secondary, #b3b3b3);
      margin: 0;
    }

    .attribute-block {
      margin-bottom: 16px;
    }

    .attribute-header {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 6px;
    }

    .attribute-title {
      font-size: 0.78rem;
      font-weight: 700;
      color: var(--text-primary, #fff);
      letter-spacing: 0.02em;
    }

    .attribute-options {
      display: flex;
      flex-wrap: wrap;
      gap: 6px;
    }

    .attr-btn {
      min-height: 32px;
      padding: 5px 12px;
      border: 1.5px solid var(--border-color, rgba(255, 255, 255, 0.15));
      border-radius: 8px;
      background: transparent;
      color: var(--text-primary, #fff);
      font-weight: 600;
      font-size: 0.78rem;
      cursor: pointer;
      transition: all 0.2s ease;
      display: flex;
      align-items: center;
      justify-content: center;
      text-align: center;
    }

    .attr-btn:hover:not(.disabled) {
      border-color: rgba(255, 255, 255, 0.6);
      background: rgba(255, 255, 255, 0.05);
    }

    .attr-btn.selected {
      border-color: var(--accent-primary, #B00020) !important;
      background: rgba(176, 0, 32, 0.15) !important;
      color: #fff !important;
      font-weight: 700;
      box-shadow: 0 0 0 1px var(--accent-primary, #B00020);
    }

    .attr-btn.disabled {
      opacity: 0.3;
      cursor: not-allowed;
      text-decoration: line-through;
      border-color: rgba(255, 255, 255, 0.08);
    }

    .product-actions-wrap {
      display: flex;
      flex-direction: column;
      gap: 10px;
      margin-top: 8px;
    }

    .qty-row {
      display: flex;
      align-items: center;
      gap: 8px;
      margin-bottom: 2px;
    }

    .qty-label {
      font-size: 0.78rem;
      font-weight: 600;
      color: var(--text-secondary, #aaa);
    }

    .qty-input {
      width: 50px;
      height: 34px;
      text-align: center;
      font-size: 0.85rem;
      font-weight: 700;
      background: #161616;
      border: 1.5px solid var(--border-color, rgba(255, 255, 255, 0.15));
      color: #fff;
      border-radius: 8px;
      outline: none;
      transition: border-color 0.2s ease;
      box-sizing: border-box;
    }

    .qty-input:focus {
      border-color: var(--accent-primary, #B00020);
    }

    .buttons-row {
      display: flex;
      flex-direction: column;
      gap: 8px;
    }

    .btn-nike-add {
      width: 100%;
      height: 42px;
      border-radius: 24px;
      font-size: 0.84rem;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.05em;
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
      border: none;
      cursor: pointer;
      background: var(--accent-gradient, linear-gradient(135deg, #B00020 0%, #800015 100%));
      color: #fff;
      transition: all 0.25s ease;
      box-shadow: 0 4px 14px rgba(176, 0, 32, 0.35);
    }

    .btn-nike-add:hover:not(:disabled) {
      transform: translateY(-1px);
      box-shadow: 0 5px 18px rgba(176, 0, 32, 0.5);
      background: linear-gradient(135deg, #d42020 0%, #a01010 100%);
    }

    .btn-nike-checkout {
      width: 100%;
      height: 40px;
      border-radius: 24px;
      font-size: 0.82rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.05em;
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 8px;
      border: 1.5px solid rgba(255, 255, 255, 0.2);
      background: transparent;
      color: #fff;
      cursor: pointer;
      transition: all 0.2s ease;
    }

    .btn-nike-checkout:hover:not(:disabled) {
      background: rgba(255, 255, 255, 0.08);
      border-color: #fff;
    }

    .btn-nike-back {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      gap: 5px;
      color: var(--text-muted, #888);
      font-size: 0.78rem;
      font-weight: 600;
      text-decoration: none;
      margin-top: 4px;
      transition: color 0.2s ease;
    }

    .btn-nike-back:hover {
      color: var(--text-primary, #fff);
    }

    .reviews-container {
      max-width: 960px;
      margin: 30px auto 48px;
      padding: 0 16px;
    }

    .reviews-card {
      background: #111;
      border: 1px solid var(--border-color, rgba(255, 255, 255, 0.08));
      border-radius: 12px;
      padding: 20px 24px;
    }

    .reviews-header {
      font-size: 1.05rem;
      font-weight: 800;
      letter-spacing: -0.01em;
      margin: 0 0 16px 0;
      padding-bottom: 12px;
      border-bottom: 1px solid rgba(255, 255, 255, 0.08);
      display: flex;
      align-items: center;
      gap: 8px;
      color: #fff;
    }

    .review-item {
      padding: 12px 0;
      border-bottom: 1px solid rgba(255, 255, 255, 0.06);
    }

    .review-item:last-child {
      border-bottom: none;
    }
  </style>

  <div class="product-page-container">
    <div class="product-detail-layout">

      <div class="product-gallery-container">
        <div class="slideshow-wrapper">
          <div class="slideshow-track" id="slideshowTrack">
            <?php foreach ($allProductImages as $idx => $imgUrl): ?>
              <div class="slide-item">
                <img src="<?= htmlspecialchars($imgUrl) ?>"
                  alt="<?= htmlspecialchars($p['Product_Name']) ?> - Image <?= $idx + 1 ?>"
                  onerror="this.onerror=null;this.src='/INVENTORY_SYSTEM/IMAGES/placeholder.png';">
              </div>
            <?php endforeach; ?>
          </div>

          <?php if (count($allProductImages) > 1): ?>
            <button type="button" class="slideshow-prev" id="slidePrevBtn" aria-label="Previous image">
              <i class="fas fa-chevron-left"></i>
            </button>
            <button type="button" class="slideshow-next" id="slideNextBtn" aria-label="Next image">
              <i class="fas fa-chevron-right"></i>
            </button>
            <div class="slideshow-badge" id="slideBadge">
              1 / <?= count($allProductImages) ?>
            </div>
          <?php endif; ?>
        </div>

        <?php if (count($allProductImages) > 1): ?>
          <div class="thumbnails-strip" id="thumbnailsStrip">
            <?php foreach ($allProductImages as $idx => $imgUrl): ?>
              <button type="button" class="thumb-btn <?= $idx === 0 ? 'active' : '' ?>" data-index="<?= $idx ?>"
                aria-label="View image <?= $idx + 1 ?>">
                <img src="<?= htmlspecialchars($imgUrl) ?>" alt="Thumbnail <?= $idx + 1 ?>">
              </button>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>

      <div class="product-info-panel">
        <div class="brand-tag"><?= htmlspecialchars($p['Brand']) ?></div>
        <h1 class="product-title"><?= htmlspecialchars($p['Product_Name']) ?></h1>

        <div class="rating-summary">
          <?php if ((float) ($p['avg_rating'] ?? 0) > 0): ?>
            <?= store_render_stars((float) ($p['avg_rating'] ?? 0), (int) ($p['review_count'] ?? 0)) ?>
          <?php else: ?>
            <div style="font-size:0.85rem; color:var(--text-muted); font-weight:600;"><i class="far fa-star"></i> No reviews yet</div>
          <?php endif; ?>
        </div>

        <div class="price-wrapper">
          <span class="price-current">₱<?= number_format($price, 2) ?></span>
          <?php if ($old): ?>
            <span class="price-original">₱<?= number_format($old, 2) ?></span>
          <?php endif; ?>
          <?php if ($pp): ?>
            <span class="promo-tag"><?= htmlspecialchars($pp['Promo_Name']) ?></span>
          <?php endif; ?>
          <span class="stock-status-badge" id="stockStatusWrap"
            style="color:<?= (int) $p['total_stock'] <= 0 ? 'var(--status-error)' : 'var(--text-primary)' ?>; border-color:<?= (int) $p['total_stock'] <= 0 ? 'rgba(239,68,68,0.35)' : 'rgba(255,255,255,0.15)' ?>; background:<?= (int) $p['total_stock'] <= 0 ? 'rgba(239,68,68,0.08)' : 'rgba(255,255,255,0.04)' ?>; transition:all 0.3s ease;">
            <i class="fas fa-<?= (int) $p['total_stock'] <= 0 ? 'exclamation-circle' : 'layer-group' ?>" id="stockStatusIcon"></i>
            <span id="stockStatusText"><?= (int) $p['total_stock'] <= 0 ? 'Status: ' : 'Total Available: ' ?></span>
            <span id="displayStock"><?= (int) $p['total_stock'] <= 0 ? 'Out of Stock' : $p['total_stock'] ?></span>
          </span>
        </div>

        <?php if (!empty($p['Description'])): ?>
          <div class="product-description-section">
            <p class="product-description-text"><?= nl2br(htmlspecialchars($p['Description'])) ?></p>
          </div>
        <?php endif; ?>

        <form method="POST" action="add_to_cart.php" class="add-to-cart-form" id="addToCartForm">
          <input type="hidden" name="product_id" value="<?= $p['Product_ID'] ?>">
          <input type="hidden" name="variant_id" id="selectedVariantId" value="">
          <input type="hidden" name="direct_checkout" id="directCheckoutFlag" value="0">

          <?php
          $uniqueSizes = [];
          $uniqueColors = [];
          foreach ($availableVariants as $v) {
            $s = trim($v['size_name'] ?? '');
            $c = trim($v['color_name'] ?? '');
            if ($s !== '' && !in_array($s, $uniqueSizes))
              $uniqueSizes[] = $s;
            if ($c !== '' && !in_array($c, $uniqueColors))
              $uniqueColors[] = $c;
          }
          ?>

          <?php if (!empty($availableVariants)): ?>

            <?php if (!empty($uniqueColors)): ?>
              <div class="attribute-block">
                <div class="attribute-header">
                  <span class="attribute-title">Select Color</span>
                </div>
                <div class="attribute-options" id="colorOptions">
                  <?php foreach ($uniqueColors as $color): ?>
                    <button type="button" class="attr-btn" data-type="color"
                      data-val="<?= htmlspecialchars($color) ?>"><?= htmlspecialchars($color) ?></button>
                  <?php endforeach; ?>
                </div>
              </div>
            <?php endif; ?>

            <?php if (!empty($uniqueSizes)): ?>
              <div class="attribute-block">
                <div class="attribute-header">
                  <span class="attribute-title">Select Size</span>
                </div>
                <div class="attribute-options" id="sizeOptions">
                  <?php foreach ($uniqueSizes as $size): ?>
                    <button type="button" class="attr-btn" data-type="size"
                      data-val="<?= htmlspecialchars($size) ?>"><?= htmlspecialchars($size) ?></button>
                  <?php endforeach; ?>
                </div>
              </div>
            <?php endif; ?>

            <?php if (empty($uniqueSizes) && empty($uniqueColors)): ?>
              <input type="hidden" id="selectedVariantIdOverride" value="<?= $availableVariants[0]['Variant_ID'] ?>">
              <div style="margin-bottom:20px; color:var(--status-success); font-weight: 700;">
                <i class="fas fa-check-circle"></i> Item Available
              </div>
            <?php endif; ?>

            <script>
              document.addEventListener('DOMContentLoaded', function () {
                const availableVariants = <?= json_encode($availableVariants) ?>;
                let currentSize = null;
                let currentColor = null;

                const sizeBtns = document.querySelectorAll('#sizeOptions .attr-btn');
                const colorBtns = document.querySelectorAll('#colorOptions .attr-btn');
                const variantInput = document.getElementById('selectedVariantId');
                const directCheckoutFlag = document.getElementById('directCheckoutFlag');
                const checkoutVariantInput = document.getElementById('checkoutSelectedVariantId');
                const qtyInput = document.querySelector('.qty-input');
                const addBtn = document.querySelector('.btn-add');
                const checkoutBtn = document.getElementById('checkoutNowBtn');
                const addToCartForm = document.getElementById('addToCartForm');
                const productImage = document.getElementById('productMainImage');
                const productFallbackImage = '<?= htmlspecialchars($imgSrc) ?>';

                function resolveProductImageUrl(candidate) {
                  if (!candidate) {
                    return productFallbackImage;
                  }
                  if (/^https?:\/\//i.test(candidate)) {
                    return candidate;
                  }
                  const trimmed = candidate.replace(/^\/+/, '');
                  if (trimmed.indexOf('uploads/') === 0 || trimmed.indexOf('IMAGES/') === 0) {
                    return '/INVENTORY_SYSTEM/' + trimmed;
                  }
                  return '/INVENTORY_SYSTEM/' + trimmed;
                }

                if (!variantInput || !addBtn || !addToCartForm || !qtyInput) {
                  return;
                }

                async function validateCart() {
                  if (!variantInput.value) {
                    alert("Please select required variants to continue.");
                    return false;
                  }

                  const formData = new FormData(addToCartForm);
                  const response = await fetch('check_stock.php', {
                    method: 'POST',
                    body: formData
                  });
                  const data = await response.json();

                  if (!data.success) {
                    alert(data.error || 'Unable to validate this product right now.');
                    return false;
                  }

                  return true;
                }

                addToCartForm.addEventListener('submit', async function (event) {
                  event.preventDefault();
                  const canSubmit = await validateCart();
                  if (canSubmit) {
                    this.submit();
                  }
                });

                qtyInput.addEventListener('change', async function () {
                  const qty = parseInt(this.value || 1, 10);
                  if (!qty || qty < 1) {
                    this.value = 1;
                  }
                  const stockMax = parseInt(this.max);
                  if (!isNaN(stockMax) && stockMax > 0 && parseInt(this.value) > stockMax) {
                    this.value = stockMax;
                  }
                  const canSubmit = await validateCart();
                  if (!canSubmit) {
                    this.value = 1;
                  }
                });

                function updateSelection() {
                  const sizesForColor = currentColor
                    ? new Set(availableVariants.filter(v => (v.color_name || '').trim() === currentColor).map(v => (v.size_name || '').trim()))
                    : null;

                  const colorsForSize = currentSize
                    ? new Set(availableVariants.filter(v => (v.size_name || '').trim() === currentSize).map(v => (v.color_name || '').trim()))
                    : null;

                  sizeBtns.forEach(btn => {
                    const sizeVal = btn.dataset.val;
                    const unavailable = sizesForColor !== null && !sizesForColor.has(sizeVal);
                    btn.classList.toggle('disabled', unavailable);
                    btn.disabled = unavailable;
                    btn.classList.toggle('selected', sizeVal === currentSize);
                  });

                  colorBtns.forEach(btn => {
                    const colorVal = btn.dataset.val;
                    const unavailable = colorsForSize !== null && !colorsForSize.has(colorVal);
                    btn.classList.toggle('disabled', unavailable);
                    btn.disabled = unavailable;
                    btn.classList.toggle('selected', colorVal === currentColor);
                  });

                  let possible = availableVariants;
                  if (currentSize) possible = possible.filter(v => (v.size_name || '').trim() === currentSize);
                  if (currentColor) possible = possible.filter(v => (v.color_name || '').trim() === currentColor);

                  let totalConditions = (sizeBtns.length > 0 ? 1 : 0) + (colorBtns.length > 0 ? 1 : 0);
                  let activeConditions = (currentSize ? 1 : 0) + (currentColor ? 1 : 0);

                  if (activeConditions === totalConditions && possible.length > 0) {
                    const selectedVariantId = possible[0].Variant_ID;
                    const variantStock = parseInt(possible[0].stock) || 0;
                    variantInput.value = selectedVariantId;
                    if (checkoutVariantInput) checkoutVariantInput.value = selectedVariantId;
                    if (directCheckoutFlag) directCheckoutFlag.value = '0';

                    if (qtyInput) {
                      qtyInput.max = variantStock;
                      let currentQty = parseInt(qtyInput.value) || 1;
                      if (currentQty > variantStock) {
                        qtyInput.value = variantStock;
                      }
                      if (currentQty < 1) qtyInput.value = 1;
                    }
                    const qtyHint = document.getElementById('qtyStockHint');
                    if (qtyHint) {
                      qtyHint.textContent = variantStock + ' left in stock';
                      qtyHint.style.display = 'block';
                    }

                    addBtn.disabled = false;
                    addBtn.style.opacity = '1';
                    addBtn.style.cursor = 'pointer';
                    addBtn.innerHTML = '<i class="fas fa-cart-plus"></i> Add to cart';

                    if (checkoutBtn) {
                      checkoutBtn.disabled = false;
                      checkoutBtn.style.opacity = '1';
                      checkoutBtn.style.cursor = 'pointer';
                    }

                    const selectedVariantImage = resolveProductImageUrl(possible[0].image || '');
                    if (typeof window._slideshowGoToImageUrl === 'function') {
                      window._slideshowGoToImageUrl(selectedVariantImage);
                    } else if (productImage) {
                      productImage.src = selectedVariantImage;
                    }

                    document.getElementById('displayStock').innerText = variantStock;
                    document.getElementById('stockStatusText').innerText = 'Available: ';
                    document.getElementById('stockStatusIcon').className = 'fas fa-check-circle';
                    document.getElementById('stockStatusWrap').style.color = 'var(--status-success)';
                    document.getElementById('stockStatusWrap').style.borderColor = 'rgba(16, 185, 129, 0.3)';
                    document.getElementById('stockStatusWrap').style.background = 'rgba(16, 185, 129, 0.1)';
                  } else {
                    variantInput.value = '';
                    if (checkoutVariantInput) checkoutVariantInput.value = '';
                    if (typeof window._slideshowGoToImageUrl === 'function') {
                      window._slideshowGoToImageUrl(productFallbackImage);
                    } else if (productImage) {
                      productImage.src = productFallbackImage;
                    }

                    if (qtyInput) { qtyInput.max = 9999; qtyInput.value = 1; }
                    const qtyHintEl = document.getElementById('qtyStockHint');
                    if (qtyHintEl) qtyHintEl.style.display = 'none';

                    addBtn.disabled = true;
                    addBtn.style.opacity = '0.6';
                    addBtn.style.cursor = 'not-allowed';
                    if (checkoutBtn) {
                      checkoutBtn.disabled = true;
                      checkoutBtn.style.opacity = '0.6';
                      checkoutBtn.style.cursor = 'not-allowed';
                    }
                    if (!currentSize && sizeBtns.length > 0 && !currentColor && colorBtns.length > 0) {
                      addBtn.innerHTML = 'Select Color & Size';
                    } else if (!currentColor && colorBtns.length > 0) {
                      addBtn.innerHTML = 'Select Color';
                    } else if (!currentSize && sizeBtns.length > 0) {
                      addBtn.innerHTML = 'Select Size';
                    } else {
                      addBtn.innerHTML = 'Unavailable';
                    }

                    document.getElementById('displayStock').innerText = '<?= $p['total_stock'] ?>';
                    document.getElementById('stockStatusText').innerText = 'Total Available: ';
                    document.getElementById('stockStatusIcon').className = 'fas fa-layer-group';
                    document.getElementById('stockStatusWrap').style.color = 'var(--text-primary)';
                    document.getElementById('stockStatusWrap').style.borderColor = 'rgba(255,255,255,0.15)';
                    document.getElementById('stockStatusWrap').style.background = 'rgba(255,255,255,0.04)';
                  }
                }

                sizeBtns.forEach(btn => {
                  btn.addEventListener('click', () => {
                    if (btn.disabled) return;
                    currentSize = (currentSize === btn.dataset.val) ? null : btn.dataset.val;
                    updateSelection();
                  });
                });
                colorBtns.forEach(btn => {
                  btn.addEventListener('click', () => {
                    if (btn.disabled) return;
                    currentColor = (currentColor === btn.dataset.val) ? null : btn.dataset.val;
                    updateSelection();
                  });
                });

                <?php if (!empty($uniqueSizes) || !empty($uniqueColors)): ?>
                  updateSelection();
                <?php else: ?>
                  const ov = document.getElementById('selectedVariantIdOverride');
                  if (ov) { variantInput.value = ov.value; addBtn.disabled = false; }
                <?php endif; ?>
              });
            </script>

          <?php elseif (!empty($variants)): ?>
            <div style="margin-bottom:20px; color:var(--text-muted); font-size:0.95rem;">
              <i class="fas fa-exclamation-circle"></i> All variants are currently out of stock.
            </div>
          <?php endif; ?>

          <small id="qtyStockHint"
            style="display:none; color:var(--status-success, #10b981); font-size:0.82rem; font-weight:700; margin-bottom:10px;"></small>

          <div class="product-actions-wrap">
            <div class="qty-row">
              <span class="qty-label">Quantity:</span>
              <input type="number" name="qty" value="1" min="1" max="9999" class="qty-input" id="qtyInput">
            </div>

            <div class="buttons-row">
              <button class="btn btn-add btn-nike-add" type="submit" <?= empty($availableVariants) ? 'disabled style="opacity:0.6; cursor:not-allowed;"' : '' ?>>
                <i class="fas fa-cart-plus"></i>
                <?= empty($availableVariants) ? 'Out of Stock' : 'Add to cart' ?>
              </button>

              <?php if (store_is_logged_in()): ?>
                <button class="btn secondary btn-checkout btn-nike-checkout" id="checkoutNowBtn" type="submit" name="direct_checkout" value="1"
                  <?= empty($availableVariants) ? 'disabled style="opacity:0.6; cursor:not-allowed;"' : '' ?>>
                  <i class="fas fa-credit-card"></i> Checkout Now
                </button>
              <?php endif; ?>

              <a class="btn-nike-back" href="products.php" id="backBtn">
                <i class="fas fa-arrow-left"></i> Back to Products
              </a>
            </div>

            <script>
              document.getElementById('backBtn').addEventListener('click', function (e) {
                if (window.history.length > 1 && document.referrer) {
                  e.preventDefault();
                  window.history.back();
                }
              });

              const checkoutBtn = document.getElementById('checkoutNowBtn');
              if (checkoutBtn) {
                checkoutBtn.addEventListener('click', function () {
                  const variantId = document.getElementById('selectedVariantId')?.value || '';
                  const checkoutVariantId = document.getElementById('checkoutSelectedVariantId');
                  if (checkoutVariantId) checkoutVariantId.value = variantId;
                  const flag = document.getElementById('directCheckoutFlag');
                  if (flag) flag.value = '1';
                });
              }
            </script>
          </div>
        </form>

        <form method="POST" action="add_to_cart.php" id="checkoutDirectForm" style="display:none;">
          <input type="hidden" name="product_id" value="<?= $p['Product_ID'] ?>">
          <input type="hidden" name="variant_id" id="checkoutSelectedVariantId" value="">
          <input type="hidden" name="qty" value="1" class="qty-input-hidden">
          <input type="hidden" name="direct_checkout" value="1">
        </form>
      </div>

    </div>
  </div>
</div>

<script>
  (function () {
    const track = document.getElementById('slideshowTrack');
    if (!track) return;

    const allImages = <?= json_encode($allProductImages) ?>;
    const total = allImages.length;
    let current = 0;

    const prevBtn = document.getElementById('slidePrevBtn');
    const nextBtn = document.getElementById('slideNextBtn');
    const badge = document.getElementById('slideBadge');
    const strip = document.getElementById('thumbnailsStrip');

    function goToSlide(idx) {
      current = ((idx % total) + total) % total;
      track.style.transform = `translateX(-${current * 100}%)`;
      if (badge) badge.textContent = `${current + 1} / ${total}`;

      if (strip) {
        strip.querySelectorAll('.thumb-btn').forEach((btn, i) => {
          btn.classList.toggle('active', i === current);
        });
        const activeThumb = strip.querySelector('.thumb-btn.active');
        if (activeThumb) activeThumb.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'nearest' });
      }
    }

    if (prevBtn) prevBtn.addEventListener('click', () => goToSlide(current - 1));
    if (nextBtn) nextBtn.addEventListener('click', () => goToSlide(current + 1));

    if (strip) {
      strip.querySelectorAll('.thumb-btn').forEach(btn => {
        btn.addEventListener('click', () => goToSlide(parseInt(btn.dataset.index, 10)));
      });
    }

    document.addEventListener('keydown', e => {
      if (total <= 1) return;
      if (e.key === 'ArrowLeft') goToSlide(current - 1);
      if (e.key === 'ArrowRight') goToSlide(current + 1);
    });

    let touchStartX = null;
    const wrapper = track.closest('.slideshow-wrapper');
    if (wrapper) {
      wrapper.addEventListener('touchstart', e => { touchStartX = e.touches[0].clientX; }, { passive: true });
      wrapper.addEventListener('touchend', e => {
        if (touchStartX === null) return;
        const dx = touchStartX - e.changedTouches[0].clientX;
        if (Math.abs(dx) > 40) goToSlide(dx > 0 ? current + 1 : current - 1);
        touchStartX = null;
      }, { passive: true });
    }

    window._slideshowGoToImageUrl = function (resolvedUrl) {
      if (!resolvedUrl || total <= 1) return;
      const idx = allImages.indexOf(resolvedUrl);
      if (idx !== -1) { goToSlide(idx); resetAutoplay(); }
    };

    if (total > 1) {
      const INTERVAL = 4000;
      let autoTimer = null;
      const slideshowWrapper = track.closest('.slideshow-wrapper');

      function startAutoplay() {
        if (autoTimer) return;
        autoTimer = setInterval(() => goToSlide(current + 1), INTERVAL);
      }

      function stopAutoplay() {
        clearInterval(autoTimer);
        autoTimer = null;
      }

      function resetAutoplay() {
        stopAutoplay();
        startAutoplay();
      }

      if (slideshowWrapper) {
        slideshowWrapper.addEventListener('mouseenter', stopAutoplay);
        slideshowWrapper.addEventListener('mouseleave', startAutoplay);
        slideshowWrapper.addEventListener('focusin', stopAutoplay);
        slideshowWrapper.addEventListener('focusout', startAutoplay);
      }

      if (prevBtn) prevBtn.addEventListener('click', resetAutoplay);
      if (nextBtn) nextBtn.addEventListener('click', resetAutoplay);
      if (strip) {
        strip.querySelectorAll('.thumb-btn').forEach(btn =>
          btn.addEventListener('click', resetAutoplay)
        );
      }

      startAutoplay();
    }
  })();
</script>

<?php
// Fetch all verified customer reviews for this product
$reviewsStmt = $conn->prepare("
    SELECT pr.Rating, pr.Comment, pr.Image_Paths, pr.Created_At,
           COALESCE(c.Full_Name, CONCAT_WS(' ', c.First_Name, c.Last_Name), 'Customer') AS Customer_Name
    FROM product_reviews pr
    LEFT JOIN customer c ON pr.Customer_ID = c.Customer_ID
    WHERE pr.Product_ID = ? AND pr.Is_Active = 1
    ORDER BY pr.Created_At DESC
");
$reviewsStmt->execute([$id]);
$allReviews = $reviewsStmt->fetchAll(PDO::FETCH_ASSOC);
?>

<?php if (!empty($allReviews)): ?>
  <div class="reviews-container">
    <div class="reviews-card">
      <h3 class="reviews-header">
        <i class="fas fa-star" style="color:#f59e0b;"></i> Customer Reviews
        <span style="color:var(--text-muted); font-size:0.85rem; font-weight:600;">(<?= count($allReviews) ?> review<?= count($allReviews) !== 1 ? 's' : '' ?>)</span>
      </h3>
      <?php foreach ($allReviews as $rev): ?>
        <div class="review-item">
          <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:10px; margin-bottom:8px;">
            <div>
              <?php for ($s = 1; $s <= 5; $s++): ?>
                <i class="<?= $s <= (int) $rev['Rating'] ? 'fas' : 'far' ?> fa-star" style="color:#f59e0b; font-size:0.82rem;"></i>
              <?php endfor; ?>
              <span style="font-weight:700; color:var(--text-primary); margin-left:8px; font-size:0.9rem;"><?= htmlspecialchars($rev['Customer_Name']) ?></span>
            </div>
            <span style="color:var(--text-muted); font-size:0.75rem; font-weight:600;"><?= date('M d, Y', strtotime($rev['Created_At'])) ?></span>
          </div>
          <?php if (!empty($rev['Comment'])): ?>
            <p style="color:var(--text-secondary); line-height:1.55; margin:0 0 10px 0; font-size:0.88rem;">"<?= htmlspecialchars($rev['Comment']) ?>"</p>
          <?php endif; ?>
          <?php if (!empty($rev['Image_Paths'])):
            $imgs = json_decode($rev['Image_Paths'], true);
            if (!empty($imgs)): ?>
              <div style="display:flex; gap:8px; flex-wrap:wrap; margin-top:10px;">
                <?php foreach ($imgs as $img): ?>
                  <img src="/INVENTORY_SYSTEM/<?= htmlspecialchars($img) ?>"
                    style="width:60px; height:60px; object-fit:cover; border-radius:8px; border:1px solid rgba(255,255,255,0.12); cursor:pointer;"
                    onclick="window.open('/INVENTORY_SYSTEM/<?= htmlspecialchars($img) ?>', '_blank')"
                    onerror="this.style.display='none'">
                <?php endforeach; ?>
              </div>
            <?php endif;
          endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>