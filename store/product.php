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

// check active promos for this product, per-variant
$promoFor = $conn->prepare("SELECT pp.Variant_ID, pr.Promo_ID, pr.Promo_Name, pr.Discount_Type, pr.Discount_Value FROM promotions pr JOIN promotion_products pp ON pr.Promo_ID = pp.Promo_ID JOIN product_variants pv ON pp.Variant_ID = pv.Variant_ID WHERE pv.Product_ID = ? AND pr.Is_Active = 1 AND CURDATE() BETWEEN pr.Start_Date AND pr.End_Date AND (pp.Qty_Limit IS NULL OR pp.Qty_Used < pp.Qty_Limit)");
$promoFor->execute([$id]);
$promoByVariant = [];
while ($pr = $promoFor->fetch(PDO::FETCH_ASSOC)) {
  if (!isset($promoByVariant[$pr['Variant_ID']])) {
    $promoByVariant[$pr['Variant_ID']] = $pr;
  }
}
$basePrice = (float) $p['Selling_Price'];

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
$availableVariants = $variants;

$promoPriceFor = function ($promo) use ($basePrice) {
  if (!$promo)
    return null;
  if ($promo['Discount_Type'] == 'PERCENTAGE') {
    return round($basePrice * (1 - ((float) $promo['Discount_Value'] / 100)), 2);
  }
  if ($promo['Discount_Type'] == 'FIXED') {
    return max(0, $basePrice - (float) $promo['Discount_Value']);
  }
  return null;
};

foreach ($variants as &$variant) {
  $promo = $promoByVariant[$variant['Variant_ID']] ?? null;
  $variant['unit_price'] = $basePrice;
  $variant['promo_price'] = $promoPriceFor($promo);
  $variant['promo_name'] = ($variant['promo_price'] !== null && $promo) ? $promo['Promo_Name'] : null;
}
unset($variant);

$availableVariants = array_values(array_filter($variants, function ($variant) {
  return (int) ($variant['stock'] ?? 0) > 0;
}));

$initialPrice = $basePrice;
$initialOld = null;
$initialPromoName = null;
if (isset($availableVariants[0])) {
  $firstPp = $availableVariants[0]['promo_price'] ?? null;
  if ($firstPp !== null) {
    $initialPrice = (float) $firstPp;
    $initialOld = $basePrice;
    $initialPromoName = $availableVariants[0]['promo_name'] ?? null;
  }
}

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
      max-width: 900px;
      margin: 48px auto 28px;
      padding: 0 16px;
    }

    .product-detail-layout {
      display: grid;
      grid-template-columns: 1.05fr 0.95fr;
      gap: 16px;
      align-items: start;
    }

    @media (max-width: 860px) {
      .product-page-container {
        margin: 20px auto;
        padding: 0 12px;
      }

      .product-detail-layout {
        display: flex;
        flex-direction: column;
        gap: 20px;
        width: 100%;
      }

      .product-gallery-container {
        position: relative !important;
        top: 0 !important;
        width: 100%;
        display: flex;
        flex-direction: column;
        gap: 12px;
        clear: both;
      }

      .product-info-panel {
        width: 100%;
        display: flex;
        flex-direction: column;
        clear: both;
      }
    }

    @media (max-width: 480px) {
      .reviews-card {
        padding: 16px;
      }

      .product-title {
        font-size: 1.2rem;
        line-height: 1.3;
      }

      .price-current {
        font-size: 1.15rem;
      }

      .price-wrapper {
        gap: 8px;
        align-items: center;
        flex-wrap: wrap;
      }

      .stock-status-badge {
        margin-left: auto;
        font-size: 0.72rem;
        padding: 3px 8px;
        flex-shrink: 0;
      }

      .thumb-btn {
        flex: 0 0 54px;
        height: 54px;
      }

      .attribute-options {
        gap: 8px;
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
      padding: 12px;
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

    .thumbnail-pagination {
      display: flex;
      align-items: center;
      justify-content: flex-end;
      gap: 8px;
      min-height: 28px;
      color: var(--text-muted, #a1a1aa);
      font-size: 0.75rem;
    }

    .thumbnail-pagination button {
      width: 28px;
      height: 28px;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      border: 1px solid var(--border-color, rgba(255, 255, 255, 0.12));
      border-radius: 7px;
      background: rgba(255, 255, 255, 0.04);
      color: var(--text-primary, #fff);
      cursor: pointer;
    }

    .thumbnail-pagination button:hover {
      border-color: var(--accent-primary, #B00020);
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
      font-size: 1.1rem;
      font-weight: 800;
      line-height: 1.25;
      letter-spacing: -0.02em;
      color: var(--text-primary, #fff);
      margin: 0 0 4px 0;
    }

    .rating-summary {
      display: flex;
      align-items: center;
      gap: 6px;
      margin-bottom: 8px;
      font-size: 0.78rem;
    }

    .price-wrapper {
      display: flex;
      align-items: baseline;
      flex-wrap: wrap;
      gap: 8px;
      padding: 7px 0;
      border-top: 1px solid var(--border-color, rgba(255, 255, 255, 0.08));
      border-bottom: 1px solid var(--border-color, rgba(255, 255, 255, 0.08));
      margin-bottom: 10px;
    }

    .price-current {
      font-size: 1rem;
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
      margin-bottom: 10px;
    }

    .product-description-text {
      font-size: 0.82rem;
      line-height: 1.5;
      color: var(--text-secondary, #b3b3b3);
      margin: 0;
    }

    .attribute-block {
      margin-bottom: 10px;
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

    .attribute-options .attr-btn {
      flex: 1 1 calc(33.333% - 6px);
      max-width: calc(50% - 3px);
      min-width: 0;
      display: block;
      height: 32px;
      line-height: 30px;
      padding: 0 8px;
      text-align: center;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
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

    /* Pager for long color/size option lists (keeps panel compact) */
    .attr-pager {
      display: flex;
      align-items: center;
      gap: 8px;
      margin-top: 6px;
    }

    .attr-page-btn {
      width: 26px;
      height: 26px;
      border-radius: 50%;
      border: 1.5px solid var(--border-color, rgba(255, 255, 255, 0.15));
      background: transparent;
      color: var(--text-primary, #fff);
      font-size: 0.9rem;
      line-height: 1;
      cursor: pointer;
      display: flex;
      align-items: center;
      justify-content: center;
      padding: 0;
    }

    .attr-page-btn:hover {
      border-color: #fff;
    }

    .attr-page-label {
      font-size: 0.72rem;
      font-weight: 700;
      color: var(--text-secondary, #aaa);
      min-width: 36px;
      text-align: center;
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
      min-height: 32px;
      padding: 4px 12px;
      line-height: 1.3;
      text-align: center;
      border-radius: 24px;
      font-size: 0.80rem;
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
      box-sizing: border-box;
    }

    .btn-nike-add:hover:not(:disabled) {
      transform: translateY(-1px);
      box-shadow: 0 5px 18px rgba(176, 0, 32, 0.5);
      background: linear-gradient(135deg, #d42020 0%, #a01010 100%);
    }

    .btn-nike-checkout {
      width: 100%;
      min-height: 30px;
      padding: 4px 12px;
      line-height: 1.3;
      text-align: center;
      border-radius: 24px;
      font-size: 0.78rem;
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
      box-sizing: border-box;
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
      max-width: 900px;
      margin: 32px auto 48px;
      padding: 0 16px;
    }

    .reviews-card {
      background: var(--bg-secondary, #141414);
      border: 1px solid var(--border-color, rgba(255, 255, 255, 0.08));
      border-radius: var(--radius-md, 12px);
      padding: 24px 28px;
      box-shadow: 0 4px 20px rgba(0, 0, 0, 0.3);
    }

    .reviews-header {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin: 0 0 20px 0;
      padding-bottom: 14px;
      border-bottom: 1px solid var(--border-light, rgba(255, 255, 255, 0.08));
      flex-wrap: wrap;
      gap: 12px;
    }

    .reviews-title-wrap {
      display: flex;
      align-items: center;
      gap: 10px;
    }

    .reviews-title {
      font-size: 1.02rem;
      font-weight: 800;
      letter-spacing: 0.03em;
      text-transform: uppercase;
      color: var(--text-primary, #fff);
      margin: 0;
      display: flex;
      align-items: center;
      gap: 8px;
    }

    .reviews-badge-count {
      background: rgba(255, 255, 255, 0.06);
      border: 1px solid rgba(255, 255, 255, 0.1);
      color: var(--text-muted, #9e9e9e);
      font-size: 0.78rem;
      font-weight: 700;
      padding: 3px 10px;
      border-radius: 20px;
    }

    .reviews-avg-rating {
      display: flex;
      align-items: center;
      gap: 8px;
      font-size: 0.9rem;
      color: var(--text-secondary, #ccc);
      font-weight: 700;
    }

    .reviews-list {
      display: flex;
      flex-direction: column;
      gap: 14px;
    }

    .review-item {
      background: rgba(255, 255, 255, 0.02);
      border: 1px solid rgba(255, 255, 255, 0.05);
      border-radius: 10px;
      padding: 16px 18px;
      transition: border-color 0.2s ease;
    }

    .review-item:hover {
      border-color: rgba(255, 255, 255, 0.12);
    }

    .review-author-row {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 8px;
      flex-wrap: wrap;
      gap: 8px;
    }

    .review-author-info {
      display: flex;
      align-items: center;
      gap: 10px;
    }

    .review-avatar {
      width: 34px;
      height: 34px;
      border-radius: 50%;
      background: linear-gradient(135deg, var(--accent-primary, #b00020), #e53935);
      color: #fff;
      display: flex;
      align-items: center;
      justify-content: center;
      font-weight: 800;
      font-size: 0.82rem;
      text-transform: uppercase;
      box-shadow: 0 2px 8px rgba(176, 0, 32, 0.3);
    }

    .review-author-name {
      font-weight: 700;
      font-size: 0.88rem;
      color: var(--text-primary, #fff);
    }

    .review-verified-tag {
      font-size: 0.72rem;
      color: #10b981;
      font-weight: 600;
      display: inline-flex;
      align-items: center;
      gap: 4px;
      margin-left: 6px;
    }

    .review-stars-wrap {
      color: #f59e0b;
      font-size: 0.8rem;
    }

    .review-date-text {
      color: var(--text-muted, #888);
      font-size: 0.75rem;
      font-weight: 600;
    }

    .review-comment-text {
      color: var(--text-secondary, #d1d1d1);
      line-height: 1.55;
      font-size: 0.85rem;
      margin: 8px 0 10px 0;
      font-style: italic;
    }

    .review-gallery {
      display: flex;
      gap: 8px;
      flex-wrap: wrap;
      margin-top: 10px;
    }

    .review-photo-thumb {
      width: 52px;
      height: 52px;
      object-fit: cover;
      border-radius: 8px;
      border: 1px solid rgba(255, 255, 255, 0.12);
      cursor: pointer;
      transition: transform 0.2s ease, border-color 0.2s ease;
    }

    .review-photo-thumb:hover {
      transform: scale(1.06);
      border-color: var(--accent-primary, #b00020);
    }

    /* Review Filter Bar */
    .review-filter-bar {
      display: flex;
      flex-wrap: wrap;
      gap: 8px;
      margin-bottom: 18px;
    }

    .review-filter-btn {
      background: rgba(255, 255, 255, 0.04);
      border: 1px solid rgba(255, 255, 255, 0.1);
      color: var(--text-secondary, #ccc);
      padding: 6px 14px;
      border-radius: 20px;
      font-size: 0.78rem;
      font-weight: 700;
      cursor: pointer;
      transition: all 0.2s ease;
      display: inline-flex;
      align-items: center;
      gap: 6px;
    }

    .review-filter-btn:hover:not(:disabled) {
      background: rgba(255, 255, 255, 0.08);
      border-color: rgba(255, 255, 255, 0.2);
      color: #fff;
    }

    .review-filter-btn.active {
      background: var(--accent-primary, #b00020);
      border-color: var(--accent-primary, #b00020);
      color: #fff;
      box-shadow: 0 2px 10px rgba(176, 0, 32, 0.3);
    }

    .review-filter-btn:disabled {
      opacity: 0.35;
      cursor: not-allowed;
    }

    /* Lightbox Modal */
    .review-lightbox-modal {
      position: fixed;
      top: 0;
      left: 0;
      width: 100vw;
      height: 100vh;
      background: rgba(0, 0, 0, 0.88);
      backdrop-filter: blur(8px);
      z-index: 99999;
      display: none;
      align-items: center;
      justify-content: center;
      padding: 20px;
      box-sizing: border-box;
    }

    .review-lightbox-modal.active {
      display: flex;
    }

    .review-lightbox-content {
      position: relative;
      max-width: 90vw;
      max-height: 85vh;
      border-radius: 12px;
      overflow: hidden;
      box-shadow: 0 15px 40px rgba(0, 0, 0, 0.7);
      border: 1px solid rgba(255, 255, 255, 0.15);
      background: #000;
    }

    .review-lightbox-content img {
      max-width: 100%;
      max-height: 85vh;
      display: block;
      object-fit: contain;
    }

    .review-lightbox-close {
      position: absolute;
      top: 10px;
      right: 12px;
      background: rgba(0, 0, 0, 0.6);
      border: 1px solid rgba(255, 255, 255, 0.2);
      color: #fff;
      font-size: 1.5rem;
      width: 34px;
      height: 34px;
      border-radius: 50%;
      display: flex;
      align-items: center;
      justify-content: center;
      cursor: pointer;
      z-index: 10;
      transition: all 0.2s ease;
      line-height: 1;
    }

    .review-lightbox-close:hover {
      background: var(--accent-primary, #b00020);
      border-color: var(--accent-primary, #b00020);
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
                  onerror="this.onerror=null;this.src='../IMAGES/placeholder.png';">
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
          <?php if (count($allProductImages) > 7): ?>
            <div class="thumbnail-pagination" aria-label="Thumbnail pages">
              <button type="button" id="thumbnailPagePrev" aria-label="Previous thumbnail page">
                <i class="fas fa-chevron-left"></i>
              </button>
              <span id="thumbnailPageIndicator" aria-live="polite"></span>
              <button type="button" id="thumbnailPageNext" aria-label="Next thumbnail page">
                <i class="fas fa-chevron-right"></i>
              </button>
            </div>
          <?php endif; ?>
        <?php endif; ?>
      </div>

      <div class="product-info-panel">
        <div class="brand-tag"><?= htmlspecialchars($p['Brand']) ?></div>
        <h1 class="product-title"><?= htmlspecialchars($p['Product_Name']) ?></h1>

        <div class="rating-summary">
          <?php if ((float) ($p['avg_rating'] ?? 0) > 0): ?>
            <?= store_render_stars((float) ($p['avg_rating'] ?? 0), (int) ($p['review_count'] ?? 0)) ?>
          <?php else: ?>
            <div style="font-size:0.85rem; color:var(--text-muted); font-weight:600;"><i class="far fa-star"></i> No
              reviews yet</div>
          <?php endif; ?>
        </div>

        <div class="price-wrapper">
          <span class="price-current" id="priceCurrent">₱<?= number_format($initialPrice, 2) ?></span>
          <?php if ($initialOld !== null): ?>
            <span class="price-original" id="priceOriginal">₱<?= number_format($initialOld, 2) ?></span>
          <?php else: ?>
            <span class="price-original" id="priceOriginal" style="display:none;"></span>
          <?php endif; ?>
          <?php if ($initialPromoName): ?>
            <span class="promo-tag" id="promoTag"><?= htmlspecialchars($initialPromoName) ?></span>
          <?php else: ?>
            <span class="promo-tag" id="promoTag" style="display:none;"></span>
          <?php endif; ?>
          <span class="stock-status-badge" id="stockStatusWrap"
            style="color:<?= (int) $p['total_stock'] <= 0 ? 'var(--status-error)' : 'var(--text-primary)' ?>; border-color:<?= (int) $p['total_stock'] <= 0 ? 'rgba(239,68,68,0.35)' : 'rgba(255,255,255,0.15)' ?>; background:<?= (int) $p['total_stock'] <= 0 ? 'rgba(239,68,68,0.08)' : 'rgba(255,255,255,0.04)' ?>; transition:all 0.3s ease;">
            <i class="fas fa-<?= (int) $p['total_stock'] <= 0 ? 'exclamation-circle' : 'layer-group' ?>"
              id="stockStatusIcon"></i>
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
          <?php echo store_csrf_field(); ?>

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
                const checkoutDirectForm = document.getElementById('checkoutDirectForm');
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
                    return '../' + trimmed;
                  }
                  return '../' + trimmed;
                }

                if (!variantInput || !addBtn || !addToCartForm || !qtyInput) {
                  return;
                }

                async function validateCart() {
                  if (!variantInput.value) {
                    alert("Please select required variants to continue.");
                    const targetEl = document.getElementById('sizeOptions') || document.getElementById('colorOptions');
                    if (targetEl) targetEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    return false;
                  }

                  try {
                    const formData = new FormData(addToCartForm);
                    const response = await fetch('check_stock.php', {
                      method: 'POST',
                      body: formData
                    });
                    if (!response.ok) {
                      const errData = await response.json().catch(() => ({}));
                      if (response.status === 422 || errData.error) {
                        alert(errData.error || 'Unable to validate this product right now.');
                        return false;
                      }
                      return true;
                    }
                    const data = await response.json();

                    if (!data.success) {
                      alert(data.error || 'Unable to validate this product right now.');
                      return false;
                    }

                    return true;
                  } catch (e) {
                    // Fall back to server-side check in add_to_cart.php
                    return true;
                  }
                }

                // Direct Checkout validation uses ONLY its own transaction fields
                // (product_id, variant_id, qty, direct_checkout=1, csrf_token)
                // from checkoutDirectForm — never the cart-merged addToCartForm.
                async function validateDirectCheckout() {
                  if (!variantInput.value) {
                    alert("Please select required variants to continue.");
                    const targetEl = document.getElementById('sizeOptions') || document.getElementById('colorOptions');
                    if (targetEl) targetEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
                    return false;
                  }

                  if (!checkoutDirectForm) {
                    return true;
                  }

                  const directVariantInput = checkoutDirectForm.querySelector('[name="variant_id"]');
                  const directQtyInput = checkoutDirectForm.querySelector('[name="qty"]');
                  if (directVariantInput) directVariantInput.value = variantInput.value;
                  if (directQtyInput) directQtyInput.value = qtyInput.value;

                  try {
                    const formData = new FormData(checkoutDirectForm);
                    const response = await fetch('check_stock.php', {
                      method: 'POST',
                      body: formData
                    });
                    if (!response.ok) {
                      const errData = await response.json().catch(() => ({}));
                      if (response.status === 422 || errData.error) {
                        alert(errData.error || 'Unable to validate this product right now.');
                        return false;
                      }
                      return true;
                    }
                    const data = await response.json();

                    if (!data.success) {
                      alert(data.error || 'Unable to validate this product right now.');
                      return false;
                    }

                    return true;
                  } catch (e) {
                    // Fall back to server-side check in add_to_cart.php
                    return true;
                  }
                }

                addToCartForm.addEventListener('submit', async function (event) {
                  event.preventDefault();
                  if (this.dataset.submitting === '1') return;   // guard: ignore spam clicks
                  this.dataset.submitting = '1';
                  addBtn.disabled = true;
                  if (checkoutBtn) checkoutBtn.disabled = true;

                  try {
                    const canSubmit = await validateCart();
                    if (canSubmit) {
                      this.submit();
                      return; // page will navigate; no need to re-enable
                    }
                  } catch (e) { /* fall through to re-enable */ }

                  // validation failed or errored — re-enable
                  this.dataset.submitting = '0';
                  addBtn.disabled = false;
                  if (checkoutBtn) checkoutBtn.disabled = false;
                });

                if (checkoutBtn) {
                  checkoutBtn.addEventListener('click', async function (event) {
                    event.preventDefault();
                    if (addToCartForm.dataset.submitting === '1') return;

                    if (!variantInput.value) {
                      alert("Please select required variants to continue.");
                      const targetEl = document.getElementById('sizeOptions') || document.getElementById('colorOptions');
                      if (targetEl) targetEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
                      return;
                    }

                    addToCartForm.dataset.submitting = '1';
                    checkoutBtn.disabled = true;
                    addBtn.disabled = true;
                    try {
                      const canProceed = await validateDirectCheckout();
                      if (!canProceed) {
                        addToCartForm.dataset.submitting = '0';
                        checkoutBtn.disabled = false;
                        addBtn.disabled = false;
                        return;
                      }
                    } catch (e) { /* fall through to proceed */ }

                    if (checkoutDirectForm) {
                      const directVariantInput = checkoutDirectForm.querySelector('[name="variant_id"]');
                      const directQtyInput = checkoutDirectForm.querySelector('[name="qty"]');
                      if (directVariantInput) directVariantInput.value = variantInput.value;
                      if (directQtyInput) directQtyInput.value = qtyInput.value;
                      checkoutDirectForm.submit();
                    } else {
                      if (directCheckoutFlag) directCheckoutFlag.value = '1';
                      addToCartForm.submit();
                    }
                  });
                }

                qtyInput.addEventListener('change', async function () {
                  const qty = parseInt(this.value || 1, 10);
                  if (!qty || qty < 1) {
                    this.value = 1;
                  }
                  const stockMax = parseInt(this.max);
                  if (!isNaN(stockMax) && stockMax > 0 && parseInt(this.value) > stockMax) {
                    this.value = stockMax;
                  }
                  // Use isolated validation so a quantity that is valid on its own
                  // is never rejected/reset merely because the existing cart
                  // holds the same variant. Stock limits are still enforced on submit.
                  const canSubmit = await validateDirectCheckout();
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

                    const selPriceCur = document.getElementById('priceCurrent');
                    if (selPriceCur) {
                      const promoP = parseFloat(possible[0].promo_price);
                      const hasPromo = possible[0].promo_price !== null && !isNaN(promoP) && promoP >= 0;
                      const shownPrice = hasPromo ? promoP : parseFloat(possible[0].unit_price);
                      selPriceCur.textContent = '₱' + shownPrice.toFixed(2);
                      const selPriceOrig = document.getElementById('priceOriginal');
                      if (selPriceOrig) {
                        if (hasPromo) {
                          selPriceOrig.textContent = '₱' + parseFloat(possible[0].unit_price).toFixed(2);
                          selPriceOrig.style.display = '';
                        } else {
                          selPriceOrig.style.display = 'none';
                        }
                      }
                      const selPromoTag = document.getElementById('promoTag');
                      if (selPromoTag) {
                        if (hasPromo && possible[0].promo_name) {
                          selPromoTag.textContent = possible[0].promo_name;
                          selPromoTag.style.display = '';
                        } else {
                          selPromoTag.style.display = 'none';
                        }
                      }
                    }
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
                  if (sizeBtns.length === 1) currentSize = sizeBtns[0].dataset.val;
                  if (colorBtns.length === 1) currentColor = colorBtns[0].dataset.val;
                  updateSelection();
                <?php else: ?>
                  const ov = document.getElementById('selectedVariantIdOverride');
                  if (ov) {
                    variantInput.value = ov.value;
                    if (checkoutVariantInput) checkoutVariantInput.value = ov.value;
                    addBtn.disabled = false;
                    addBtn.style.opacity = '1';
                    addBtn.style.cursor = 'pointer';
                    if (checkoutBtn) {
                      checkoutBtn.disabled = false;
                      checkoutBtn.style.opacity = '1';
                      checkoutBtn.style.cursor = 'pointer';
                    }
                  }
                <?php endif; ?>
              });
            </script>

            <script>
              // Paginate long color/size option lists so the panel stays compact
              // no matter how many variants exist. Hidden buttons stay in the DOM,
              // so selection state and all existing handlers keep working.
              document.addEventListener('DOMContentLoaded', function () {
                var PER_PAGE = 6;
                ['colorOptions', 'sizeOptions'].forEach(function (id) {
                  var wrap = document.getElementById(id);
                  if (!wrap) return;
                  var btns = Array.prototype.slice.call(wrap.querySelectorAll('.attr-btn'));
                  if (btns.length <= PER_PAGE) return;
                  var pages = Math.ceil(btns.length / PER_PAGE);
                  var page = 0;
                  var pager = document.createElement('div');
                  pager.className = 'attr-pager';
                  pager.innerHTML = '<button type="button" class="attr-page-btn" data-dir="-1" aria-label="Previous options">‹</button>' +
                    '<span class="attr-page-label"></span>' +
                    '<button type="button" class="attr-page-btn" data-dir="1" aria-label="Next options">›</button>';
                  wrap.parentNode.insertBefore(pager, wrap.nextSibling);
                  var label = pager.querySelector('.attr-page-label');
                  function render() {
                    btns.forEach(function (b, i) {
                      b.style.display = (Math.floor(i / PER_PAGE) === page) ? '' : 'none';
                    });
                    label.textContent = (page + 1) + ' / ' + pages;
                  }
                  function jumpToSelected() {
                    for (var i = 0; i < btns.length; i++) {
                      if (btns[i].classList.contains('selected')) {
                        page = Math.floor(i / PER_PAGE);
                        render();
                        return;
                      }
                    }
                  }
                  pager.querySelectorAll('.attr-page-btn').forEach(function (pb) {
                    pb.addEventListener('click', function () {
                      page = (page + parseInt(pb.getAttribute('data-dir'), 10) + pages) % pages;
                      render();
                    });
                  });
                  btns.forEach(function (b) {
                    b.addEventListener('click', function () { setTimeout(jumpToSelected, 0); });
                  });
                  render();
                });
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
              <input type="number" name="qty" value="1" min="1" class="qty-input" id="qtyInput">
            </div>

            <div class="buttons-row">
              <button class="btn btn-add btn-nike-add" type="submit" <?= empty($availableVariants) ? 'disabled style="opacity:0.6; cursor:not-allowed;"' : '' ?>>
                <i class="fas fa-cart-plus"></i>
                <?= empty($availableVariants) ? 'Out of Stock' : 'Add to cart' ?>
              </button>

              <button class="btn secondary btn-checkout btn-nike-checkout" id="checkoutNowBtn" type="button"
                <?= empty($availableVariants) ? 'disabled style="opacity:0.6; cursor:not-allowed;"' : '' ?>>
                <i class="fas fa-credit-card"></i> Checkout Now
              </button>

              <a class="btn-nike-back" href="products.php" id="backBtn">
                <i class="fas fa-arrow-left"></i> Back to Products
              </a>
            </div>

        </form>

        <form method="POST" action="add_to_cart.php" id="checkoutDirectForm" style="display:none;">
          <input type="hidden" name="product_id" value="<?= $p['Product_ID'] ?>">
          <input type="hidden" name="variant_id" id="checkoutSelectedVariantId" value="">
          <input type="hidden" name="qty" value="1" class="qty-input-hidden">
          <input type="hidden" name="direct_checkout" value="1">
          <?php echo store_csrf_field(); ?>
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
    const thumbnailPageSize = 7;
    const thumbnailPageCount = Math.ceil(total / thumbnailPageSize);
    const thumbnailPageIndicator = document.getElementById('thumbnailPageIndicator');
    const thumbnailPagePrev = document.getElementById('thumbnailPagePrev');
    const thumbnailPageNext = document.getElementById('thumbnailPageNext');
    let thumbnailPage = 0;

    function showThumbnailPage(page) {
      if (!strip) return;
      thumbnailPage = ((page % thumbnailPageCount) + thumbnailPageCount) % thumbnailPageCount;
      strip.querySelectorAll('.thumb-btn').forEach((btn, i) => {
        btn.style.display = Math.floor(i / thumbnailPageSize) === thumbnailPage ? '' : 'none';
      });
      if (thumbnailPageIndicator) {
        thumbnailPageIndicator.textContent = `${thumbnailPage + 1} / ${thumbnailPageCount}`;
      }
    }

    showThumbnailPage(0);

    function goToSlide(idx) {
      current = ((idx % total) + total) % total;
      track.style.transform = `translateX(-${current * 100}%)`;
      if (badge) badge.textContent = `${current + 1} / ${total}`;

      if (strip) {
        const currentThumbnailPage = Math.floor(current / thumbnailPageSize);
        if (currentThumbnailPage !== thumbnailPage) showThumbnailPage(currentThumbnailPage);
        strip.querySelectorAll('.thumb-btn').forEach((btn, i) => {
          btn.classList.toggle('active', i === current);
        });
      }
    }

    if (thumbnailPagePrev) {
      thumbnailPagePrev.addEventListener('click', () => showThumbnailPage(thumbnailPage - 1));
    }
    if (thumbnailPageNext) {
      thumbnailPageNext.addEventListener('click', () => showThumbnailPage(thumbnailPage + 1));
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

<?php if (!empty($allReviews)):
  $totalRatingSum = array_sum(array_column($allReviews, 'Rating'));
  $avgRating = count($allReviews) > 0 ? round($totalRatingSum / count($allReviews), 1) : 5.0;

  $countAll = count($allReviews);
  $count5 = 0;
  $count4 = 0;
  $count3 = 0;
  $count2 = 0;
  $count1 = 0;
  $countPhotos = 0;
  foreach ($allReviews as $r) {
    $rt = (int) $r['Rating'];
    if ($rt === 5)
      $count5++;
    elseif ($rt === 4)
      $count4++;
    elseif ($rt === 3)
      $count3++;
    elseif ($rt === 2)
      $count2++;
    elseif ($rt === 1)
      $count1++;

    if (!empty($r['Image_Paths']) && count(json_decode($r['Image_Paths'], true) ?: []) > 0) {
      $countPhotos++;
    }
  }
  ?>
  <div class="reviews-container">
    <div class="reviews-card">
      <div class="reviews-header">
        <div class="reviews-title-wrap">
          <h3 class="reviews-title"><i class="fas fa-star" style="color:#f59e0b;"></i> Customer Reviews</h3>
          <span class="reviews-badge-count"><?= count($allReviews) ?>
            review<?= count($allReviews) !== 1 ? 's' : '' ?></span>
        </div>
        <div class="reviews-avg-rating">
          <span><?= number_format($avgRating, 1) ?></span>
          <div class="review-stars-wrap">
            <?php for ($s = 1; $s <= 5; $s++): ?>
              <i class="<?= $s <= round($avgRating) ? 'fas' : 'far' ?> fa-star"></i>
            <?php endfor; ?>
          </div>
        </div>
      </div>

      <!-- Review Filter Bar -->
      <div class="review-filter-bar">
        <button type="button" class="review-filter-btn active" data-filter="all" onclick="filterReviews('all', this)">
          All (<?= $countAll ?>)
        </button>
        <button type="button" class="review-filter-btn" data-filter="5" onclick="filterReviews('5', this)" <?= $count5 === 0 ? 'disabled' : '' ?>>
          <i class="fas fa-star" style="color:#f59e0b;"></i> 5 Stars (<?= $count5 ?>)
        </button>
        <button type="button" class="review-filter-btn" data-filter="4" onclick="filterReviews('4', this)" <?= $count4 === 0 ? 'disabled' : '' ?>>
          <i class="fas fa-star" style="color:#f59e0b;"></i> 4 Stars (<?= $count4 ?>)
        </button>
        <button type="button" class="review-filter-btn" data-filter="3" onclick="filterReviews('3', this)" <?= $count3 === 0 ? 'disabled' : '' ?>>
          <i class="fas fa-star" style="color:#f59e0b;"></i> 3 Stars (<?= $count3 ?>)
        </button>
        <button type="button" class="review-filter-btn" data-filter="2" onclick="filterReviews('2', this)" <?= $count2 === 0 ? 'disabled' : '' ?>>
          <i class="fas fa-star" style="color:#f59e0b;"></i> 2 Stars (<?= $count2 ?>)
        </button>
        <button type="button" class="review-filter-btn" data-filter="1" onclick="filterReviews('1', this)" <?= $count1 === 0 ? 'disabled' : '' ?>>
          <i class="fas fa-star" style="color:#f59e0b;"></i> 1 Star (<?= $count1 ?>)
        </button>
        <button type="button" class="review-filter-btn" data-filter="photos" onclick="filterReviews('photos', this)"
          <?= $countPhotos === 0 ? 'disabled' : '' ?>>
          <i class="fas fa-camera"></i> With Photos (<?= $countPhotos ?>)
        </button>
      </div>

      <div id="reviewFilterEmpty"
        style="display:none; text-align:center; padding: 24px 10px; color:var(--text-muted); font-size:0.85rem;">
        <i class="fas fa-filter" style="font-size:1.5rem; margin-bottom:8px; display:block; opacity:0.5;"></i>
        No reviews match the selected filter.
      </div>

      <div class="reviews-list">
        <?php foreach ($allReviews as $rev):
          $initial = mb_substr(trim($rev['Customer_Name'] ?? 'C'), 0, 1, 'UTF-8');
          $hasImgs = !empty($rev['Image_Paths']) && count(json_decode($rev['Image_Paths'], true) ?: []) > 0;
          ?>
          <div class="review-item" data-rating="<?= (int) $rev['Rating'] ?>" data-has-photo="<?= $hasImgs ? '1' : '0' ?>">
            <div class="review-author-row">
              <div class="review-author-info">
                <div class="review-avatar"><?= htmlspecialchars(strtoupper($initial ?: 'C')) ?></div>
                <div>
                  <span class="review-author-name"><?= htmlspecialchars($rev['Customer_Name']) ?></span>
                  <span class="review-verified-tag"><i class="fas fa-check-circle"></i> Verified Buyer</span>
                </div>
              </div>
              <div style="display:flex; align-items:center; gap:12px;">
                <div class="review-stars-wrap">
                  <?php for ($s = 1; $s <= 5; $s++): ?>
                    <i class="<?= $s <= (int) $rev['Rating'] ? 'fas' : 'far' ?> fa-star"></i>
                  <?php endfor; ?>
                </div>
                <span class="review-date-text"><?= date('M d, Y', strtotime($rev['Created_At'])) ?></span>
              </div>
            </div>

            <?php if (!empty($rev['Comment'])): ?>
              <p class="review-comment-text">“<?= htmlspecialchars($rev['Comment']) ?>”</p>
            <?php endif; ?>

            <?php if (!empty($rev['Image_Paths'])):
              $imgs = json_decode($rev['Image_Paths'], true);
              if (!empty($imgs)): ?>
                <div class="review-gallery">
                  <?php foreach ($imgs as $img):
                    $fullSrc = '../' . htmlspecialchars($img);
                    ?>
                    <img src="<?= $fullSrc ?>" class="review-photo-thumb" alt="Review photo"
                      onclick="openReviewImageModal('<?= $fullSrc ?>')" onerror="this.style.display='none'">
                  <?php endforeach; ?>
                </div>
              <?php endif;
            endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>

  <!-- Review Image Lightbox Modal -->
  <div id="reviewImageModal" class="review-lightbox-modal" onclick="closeReviewImageModal(event)">
    <div class="review-lightbox-content" onclick="event.stopPropagation()">
      <button type="button" class="review-lightbox-close" onclick="closeReviewImageModal()">&times;</button>
      <img id="reviewLightboxImg" src="" alt="Review Photo Full View">
    </div>
  </div>

  <script>
    function openReviewImageModal(src) {
      var modal = document.getElementById('reviewImageModal');
      var img = document.getElementById('reviewLightboxImg');
      if (modal && img) {
        img.src = src;
        modal.classList.add('active');
        document.body.style.overflow = 'hidden';
      }
    }

    function closeReviewImageModal(e) {
      var modal = document.getElementById('reviewImageModal');
      if (modal) {
        modal.classList.remove('active');
        document.body.style.overflow = '';
      }
    }

    function filterReviews(filterType, btnEl) {
      var buttons = document.querySelectorAll('.review-filter-btn');
      buttons.forEach(function (b) { b.classList.remove('active'); });
      if (btnEl) btnEl.classList.add('active');

      var items = document.querySelectorAll('.review-item');
      var visibleCount = 0;

      items.forEach(function (item) {
        var rating = item.getAttribute('data-rating');
        var hasPhoto = item.getAttribute('data-has-photo');

        if (filterType === 'all') {
          item.style.display = 'block';
          visibleCount++;
        } else if (filterType === 'photos') {
          if (hasPhoto === '1') {
            item.style.display = 'block';
            visibleCount++;
          } else {
            item.style.display = 'none';
          }
        } else {
          if (rating === filterType) {
            item.style.display = 'block';
            visibleCount++;
          } else {
            item.style.display = 'none';
          }
        }
      });

      var emptyNotice = document.getElementById('reviewFilterEmpty');
      if (emptyNotice) {
        emptyNotice.style.display = visibleCount === 0 ? 'block' : 'none';
      }
    }
  </script>
<?php endif; ?>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

<script>
  (function () {
    var PRODUCT_ID = <?= (int) $p['Product_ID'] ?>;
    var POLL_MS = 15000; // every 15 seconds

    function applyStockUpdate(total, variants) {
      // ── 1. Update the stock badge ─────────────────────────────────────────
      var wrap = document.getElementById('stockStatusWrap');
      var icon = document.getElementById('stockStatusIcon');
      var label = document.getElementById('stockStatusText');
      var disp = document.getElementById('displayStock');

      if (wrap && icon && label && disp) {
        if (total <= 0) {
          wrap.style.color = 'var(--status-error)';
          wrap.style.borderColor = 'rgba(239,68,68,0.35)';
          wrap.style.background = 'rgba(239,68,68,0.08)';
          icon.className = 'fas fa-exclamation-circle';
          label.textContent = 'Status: ';
          disp.textContent = 'Out of Stock';
        } else {
          wrap.style.color = 'var(--text-primary)';
          wrap.style.borderColor = 'rgba(255,255,255,0.15)';
          wrap.style.background = 'rgba(255,255,255,0.04)';
          icon.className = 'fas fa-layer-group';
          label.textContent = 'Total Available: ';
          disp.textContent = total;
        }
      }

      // ── 2. Update variant buttons (size/color) ────────────────────────────
      document.querySelectorAll('.attr-btn').forEach(function (btn) {
        var vid = parseInt(btn.dataset.variantId || '0', 10);
        if (!vid) return;
        var stock = (variants && variants[vid] !== undefined) ? variants[vid] : 0;
        if (stock <= 0) {
          btn.classList.add('disabled');
          btn.disabled = true;
        } else {
          btn.classList.remove('disabled');
          btn.disabled = false;
        }
      });

      // ── 3. Update qty input max & Add-to-Cart button ──────────────────────
      var qtyInput = document.querySelector('.qty-input');
      var addBtn = document.querySelector('.btn-add');
      if (qtyInput) {
        qtyInput.max = total > 0 ? total : 0;
        if (total > 0 && parseInt(qtyInput.value) > total) {
          qtyInput.value = total;
        }
      }
      if (addBtn) {
        addBtn.disabled = total <= 0;
      }
    }

    function pollStock() {
      fetch('get_stock.php?product_id=' + PRODUCT_ID)
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (data.success) {
            applyStockUpdate(data.total, data.variants);
          }
        })
        .catch(function () { /* silently ignore network errors */ });
    }

    // Start polling after page is ready
    document.addEventListener('DOMContentLoaded', function () {
      setTimeout(pollStock, POLL_MS);
      setInterval(pollStock, POLL_MS);
    });
  })();
</script>