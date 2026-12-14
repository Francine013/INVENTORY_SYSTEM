<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/header.php';

$search = trim($_GET['search'] ?? '');
$promo = trim($_GET['promo'] ?? '');
$category = trim($_GET['category'] ?? '');
$minPrice = is_numeric($_GET['min_price'] ?? null) ? (float) $_GET['min_price'] : null;
$maxPrice = is_numeric($_GET['max_price'] ?? null) ? (float) $_GET['max_price'] : null;
if ($minPrice !== null && $minPrice < 0) {
  $minPrice = 0.0;
}
if ($maxPrice !== null && $maxPrice < 0) {
  $maxPrice = 0.0;
}
if ($minPrice !== null && $maxPrice !== null && $minPrice > $maxPrice) {
  $tmp = $minPrice;
  $minPrice = $maxPrice;
  $maxPrice = $tmp;
}
$priceFiltered = ($minPrice !== null || $maxPrice !== null);

$tabs = ['All', 'Jersey', 'Shoes', 'Slides', 'Socks', 'Bags'];

$sql = "SELECT p.*, COALESCE(inv.total_stock, 0) as total_stock,
               c.Category_Name,
               COALESCE(vimg.variant_image, p.Image_Path) AS display_image,
               COALESCE(p.Avg_Rating, 0) as avg_rating,
               COALESCE(p.Review_Count, 0) as review_count
        FROM products p
        LEFT JOIN (
          SELECT pv.Product_ID, SUM(i.Quantity_In_Stock) as total_stock
          FROM product_variants pv
          JOIN inventory i ON pv.Variant_ID = i.Variant_ID
          GROUP BY pv.Product_ID
        ) inv ON p.Product_ID = inv.Product_ID
        LEFT JOIN (
          SELECT pv.Product_ID, pv.Image AS variant_image,
                 first_variant.Variant_ID AS first_variant_id
          FROM product_variants pv
          JOIN (
            SELECT Product_ID, MIN(Variant_ID) AS Variant_ID
            FROM product_variants
            GROUP BY Product_ID
          ) first_variant ON first_variant.Variant_ID = pv.Variant_ID
        ) vimg ON vimg.Product_ID = p.Product_ID
        LEFT JOIN category c ON p.Category_ID = c.Category_ID
        WHERE p.Selling_Price > 0";
$params = [];

if ($search) {
  $sql .= " AND (p.Product_Name LIKE ? OR p.Brand LIKE ?)";
  $params[] = "%$search%";
  $params[] = "%$search%";
} elseif ($promo) {
  $sql .= " AND EXISTS (
        SELECT 1 FROM promotion_products pp
        JOIN promotions pr ON pp.Promo_ID = pr.Promo_ID
        JOIN product_variants pv ON pv.Variant_ID = pp.Variant_ID
        WHERE pv.Product_ID = p.Product_ID
          AND pr.Is_Active = 1
          AND CURDATE() BETWEEN pr.Start_Date AND pr.End_Date
          AND (pp.Qty_Limit IS NULL OR pp.Qty_Used < pp.Qty_Limit)
    )";
} elseif ($category && $category !== 'All') {
  $cleanCat = trim($category);
  if (strcasecmp($cleanCat, 'Bags') === 0 || strcasecmp($cleanCat, 'Bag') === 0) {
    $sql .= " AND (c.Category_Name LIKE ? OR c.Category_Name LIKE ?)";
    $params[] = "%Bag%";
    $params[] = "%Bags%";
  } else {
    $sql .= " AND c.Category_Name LIKE ?";
    $params[] = "%$cleanCat%";
  }
}

if ($priceFiltered) {
  if ($minPrice !== null) {
    $sql .= " AND p.Selling_Price >= ?";
    $params[] = $minPrice;
  }
  if ($maxPrice !== null) {
    $sql .= " AND p.Selling_Price <= ?";
    $params[] = $maxPrice;
  }
}
$sql .= " ORDER BY p.Product_ID DESC";

$stmt = $conn->prepare($sql);
$stmt->execute($params);
$products = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>

<div class="store-content catalog-page-wrap">
  <style>
    .catalog-page-wrap {
      max-width: 1100px;
      margin: 0 auto;
      padding: 30px 20px 60px;
    }

    .catalog-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 16px;
      margin-bottom: 24px;
      padding-bottom: 14px;
      border-bottom: 1px solid var(--border-color, rgba(255, 255, 255, 0.08));
    }

    .catalog-title-wrap {
      display: flex;
      align-items: center;
      gap: 12px;
    }

    .catalog-title {
      font-size: 1.45rem;
      font-weight: 800;
      letter-spacing: -0.02em;
      color: var(--text-primary, #fff);
      margin: 0;
      text-transform: uppercase;
      line-height: 1.2;
    }

    .catalog-count {
      font-size: 0.82rem;
      font-weight: 600;
      color: var(--text-muted, #888);
    }

    .catalog-header-actions {
      display: flex;
      align-items: center;
      justify-content: flex-end;
      gap: 12px;
      margin-left: auto;
    }

    .catalog-category-dropdown-wrap {
      margin: 0;
      position: relative;
      background: #262626;
      border: 1px solid #383838;
      padding: 0;
      border-radius: 20px;
      color: #ffffff;
      font-size: 13px;
      font-weight: 800;
      white-space: nowrap;
      display: inline-flex;
      align-items: center;
      cursor: pointer;
      box-sizing: border-box;
      transition: all 0.2s ease;
      min-width: 200px;
    }

    .catalog-category-dropdown-wrap:hover,
    .catalog-category-dropdown-wrap:focus-within {
      box-shadow: 0 0 0 2px rgba(176, 0, 32, 0.3);
      border-color: var(--accent-primary, #B00020);
    }

    .catalog-category-select {
      appearance: none;
      -webkit-appearance: none;
      -moz-appearance: none;
      background: transparent !important;
      border: none !important;
      outline: none !important;
      font-size: 13px;
      font-weight: 800;
      color: #ffffff !important;
      font-family: inherit;
      cursor: pointer;
      padding: 8px 36px 8px 16px !important;
      margin: 0 !important;
      box-shadow: none !important;
      line-height: normal;
      width: 100%;
      box-sizing: border-box;
    }

    .catalog-category-select option {
      background: #262626;
      color: #ffffff;
      font-size: 13px;
      font-weight: 600;
      padding: 6px 10px;
    }

    .catalog-select-icon {
      position: absolute;
      right: 12px;
      top: 50%;
      transform: translateY(-50%);
      display: inline-flex;
      pointer-events: none;
      color: #a1a1aa;
    }

    @media (max-width: 640px) {
      .catalog-header {
        flex-direction: column;
        align-items: stretch;
        gap: 12px;
      }
      .catalog-title-wrap {
        width: 100%;
        justify-content: flex-start;
      }
      .catalog-header-actions {
        width: 100%;
        justify-content: flex-start;
        margin-left: 0;
        flex-direction: column;
        align-items: stretch;
        gap: 10px;
      }
      .catalog-category-dropdown-wrap {
        width: 100%;
        margin-left: 0;
      }
      .catalog-category-select {
        width: 100%;
      }
    }

    .catalog-clear-link {
      display: inline-flex;
      align-items: center;
      gap: 6px;
      font-size: 0.78rem;
      font-weight: 700;
      color: var(--text-muted, #888);
      text-decoration: none;
      text-transform: uppercase;
      letter-spacing: 0.05em;
      padding: 4px 10px;
      border-radius: 12px;
      border: 1px solid rgba(255, 255, 255, 0.12);
      transition: all 0.2s ease;
    }

    .catalog-clear-link:hover {
      color: #fff;
      border-color: var(--accent-primary, #B00020);
      background: rgba(176, 0, 32, 0.1);
    }

    .catalog-pill.active {
      background: var(--accent-gradient, linear-gradient(135deg, #B00020 0%, #800015 100%));
      color: #fff;
      border-color: var(--accent-primary, #B00020);
      font-weight: 700;
      box-shadow: 0 2px 10px rgba(176, 0, 32, 0.35);
    }

    @media (max-width: 700px) {
      .catalog-page-wrap {
        padding: 18px 12px 40px;
      }
    }

    .catalog-grid {
      display: grid;
      grid-template-columns: repeat(4, 1fr);
      gap: 20px;
    }

    @media (max-width: 1024px) {
      .catalog-grid {
        grid-template-columns: repeat(3, 1fr);
        gap: 16px;
      }
    }

    @media (max-width: 700px) {
      .catalog-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 10px;
      }

      .catalog-card-image {
        padding: 10px;
      }

      .catalog-card-body {
        padding: 10px 10px 12px;
      }

      .catalog-card-brand {
        font-size: 0.62rem;
      }

      .catalog-card-name {
        font-size: 0.82rem;
        min-height: 2.5em;
        line-height: 1.25;
      }

      .catalog-card-price {
        font-size: 0.88rem;
      }

      .catalog-card-btn {
        width: 26px;
        height: 26px;
        font-size: 0.68rem;
      }
    }

    @media (max-width: 420px) {
      .catalog-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 8px;
      }

      .catalog-card {
        border-radius: 12px;
      }

      .catalog-card-image {
        padding: 8px;
      }

      .catalog-card-body {
        padding: 8px 8px 10px;
      }

      .catalog-card-name {
        font-size: 0.78rem;
      }

      .catalog-card-price {
        font-size: 0.84rem;
      }
    }

    .catalog-card {
      display: flex;
      flex-direction: column;
      height: 100%;
      background: #111;
      border: 1px solid var(--border-color, rgba(255, 255, 255, 0.08));
      border-radius: 14px;
      overflow: hidden;
      text-decoration: none;
      transition: all 0.25s cubic-bezier(0.2, 0.8, 0.2, 1);
      position: relative;
    }

    .catalog-card:hover {
      transform: translateY(-4px);
      border-color: rgba(255, 255, 255, 0.22);
      box-shadow: 0 10px 24px rgba(0, 0, 0, 0.5);
    }

    .catalog-card-image {
      position: relative;
      width: 100%;
      aspect-ratio: 1;
      background: radial-gradient(circle at 50% 50%, #1a1a1a 0%, #0d0d0d 100%);
      display: flex;
      align-items: center;
      justify-content: center;
      padding: 16px;
      box-sizing: border-box;
      overflow: hidden;
    }

    .catalog-card-image img {
      max-width: 100%;
      max-height: 100%;
      object-fit: contain;
      filter: drop-shadow(0 8px 14px rgba(0, 0, 0, 0.4));
      transition: transform 0.35s ease;
    }

    .catalog-card:hover .catalog-card-image img {
      transform: scale(1.06);
    }

    .catalog-card-body {
      padding: 14px 16px 16px;
      display: flex;
      flex-direction: column;
      flex-grow: 1;
    }

    .catalog-card-brand {
      font-size: 0.68rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.1em;
      color: var(--accent-primary, #e63946);
      margin-bottom: 4px;
    }

    .catalog-card-name {
      font-size: 0.88rem;
      font-weight: 700;
      color: var(--text-primary, #fff);
      margin: 0 0 6px 0;
      line-height: 1.3;
      display: -webkit-box;
      -webkit-line-clamp: 2;
      -webkit-box-orient: vertical;
      overflow: hidden;
      min-height: 2.3em;
    }

    .catalog-card-meta {
      font-size: 0.72rem;
      color: var(--text-muted, #777);
      margin-bottom: 12px;
      white-space: nowrap;
      overflow: hidden;
      text-overflow: ellipsis;
    }

    .catalog-card-footer {
      display: flex;
      align-items: center;
      justify-content: space-between;
      margin-top: auto;
      padding-top: 10px;
      border-top: 1px solid rgba(255, 255, 255, 0.06);
    }

    .catalog-card-price {
      font-size: 0.95rem;
      font-weight: 800;
      color: var(--text-primary, #fff);
      letter-spacing: -0.01em;
    }

    .catalog-card-btn {
      width: 28px;
      height: 28px;
      border-radius: 50%;
      background: rgba(255, 255, 255, 0.06);
      border: 1px solid rgba(255, 255, 255, 0.12);
      color: #fff;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 0.72rem;
      transition: all 0.2s ease;
      cursor: pointer;
    }

    .catalog-card:hover .catalog-card-btn {
      background: var(--accent-primary, #B00020);
      border-color: var(--accent-primary, #B00020);
      transform: scale(1.08);
    }

    .catalog-card-oos {
      position: absolute;
      top: 10px;
      left: 10px;
      z-index: 2;
      padding: 4px 9px;
      border-radius: 5px;
      background: rgba(239, 68, 68, 0.92);
      border: 1px solid rgba(239, 68, 68, 0.5);
      color: #fff;
      font-size: 0.63rem;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.07em;
    }

    .catalog-card-btn.is-oos {
      opacity: 0.4;
      cursor: not-allowed;
      background: rgba(255, 255, 255, 0.05);
      border-color: rgba(255, 255, 255, 0.1);
    }

    .catalog-card.is-oos:hover .catalog-card-btn {
      background: rgba(255, 255, 255, 0.05);
      border-color: rgba(255, 255, 255, 0.1);
      transform: none;
    }

    .catalog-empty-wrap {
      grid-column: 1 / -1;
      text-align: center;
      padding: 60px 20px;
      background: #111;
      border: 1px solid var(--border-color, rgba(255, 255, 255, 0.08));
      border-radius: 16px;
    }

    .catalog-empty-icon {
      font-size: 2.2rem;
      color: var(--text-muted, #666);
      margin-bottom: 12px;
    }

    .catalog-empty-text {
      font-size: 0.95rem;
      color: var(--text-secondary, #aaa);
      margin-bottom: 18px;
    }

    .catalog-empty-btn {
      display: inline-flex;
      align-items: center;
      gap: 8px;
      padding: 8px 20px;
      border-radius: 20px;
      background: var(--accent-gradient, linear-gradient(135deg, #B00020 0%, #800015 100%));
      color: #fff;
      text-decoration: none;
      font-size: 0.82rem;
      font-weight: 700;
    }

    /* ===== PRICE FILTER (moved here from the navbar/header) =====
       Reuses the .price-filter-* classes styled in includes/header.php.
       The rules below only reproduce the typography the button had inside .header-nav,
       so the moved button looks exactly the same as it did in the navbar. */
    .catalog-header-actions .price-filter-wrap {
      position: relative;
      flex-shrink: 0;
      display: inline-flex;
      align-items: center;
    }

    .catalog-header-actions .price-filter-toggle {
      font-family: 'Jakarta Sans', sans-serif;
      font-weight: 750;
      letter-spacing: 0.05em;
      text-transform: capitalize;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      height: 34px;
      line-height: 1;
      box-sizing: border-box;
      margin: 0;
    }

    @media (max-width: 768px) {
      .catalog-header-actions .price-filter-toggle {
        background: rgba(255, 255, 255, 0.06);
        border: 1px solid rgba(255, 255, 255, 0.15);
        border-radius: 14px;
        padding: 3px 8px;
        font-size: 0.75rem;
        width: auto;
      }
    }
  </style>

  <div class="catalog-header">
    <div class="catalog-title-wrap">
      <h1 class="catalog-title">
        <?php if ($priceFiltered): ?>
          <?= $minPrice !== null ? '₱' . number_format($minPrice, 0) : 'Up to' ?> –
          <?= $maxPrice !== null ? '₱' . number_format($maxPrice, 0) : 'UP' ?>
          <?php if ($category && $category !== 'All'): ?>
            · <?= htmlspecialchars($category) ?>
          <?php endif; ?>
        <?php elseif ($search): ?>
          Search: "<?= htmlspecialchars($search) ?>"
        <?php elseif ($promo): ?>
          Promotions &amp; Offers
        <?php elseif ($category && $category !== 'All'): ?>
          <?= htmlspecialchars($category) ?>
        <?php else: ?>
          All Products
        <?php endif; ?>
      </h1>
      <span class="catalog-count">(<?= count($products) ?>)</span>
    </div>

    <div class="catalog-header-actions">
      <?php if ($search || $promo || $priceFiltered || ($category && $category !== 'All')): ?>
        <a href="products.php" class="catalog-clear-link">
          <i class="fas fa-times"></i> Clear Filter
        </a>
      <?php endif; ?>

      <!-- Price Range Filter (moved here from the navbar/header) -->
      <div class="price-filter-wrap">
        <button type="button"
          class="price-filter-toggle<?php echo (!empty($_GET['min_price']) || !empty($_GET['max_price'])) ? ' active' : ''; ?>"
          onclick="togglePriceFilter(event)" title="Filter by price">
          <i class="fas fa-tags"></i> Price
        </button>
        <form class="price-filter-dropdown" id="priceFilterDropdown" action="products.php" method="GET"
          onsubmit="return validatePriceRange();">
          <div class="price-filter-head">
            <span><i class="fas fa-tags"
                style="color:var(--accent-primary); margin-right:6px;"></i>Price
              Range</span>
            <button type="button" onclick="togglePriceFilter(event)" aria-label="Close">&times;</button>
          </div>
          <div class="price-filter-body">
            <label>
              <span>Min (₱)</span>
              <input type="number" name="min_price" id="minPrice" min="0" step="0.01"
                placeholder="e.g. 500"
                value="<?php echo htmlspecialchars($_GET['min_price'] ?? ''); ?>">
            </label>
            <span class="price-filter-sep">–</span>
            <label>
              <span>Max (₱)</span>
              <input type="number" name="max_price" id="maxPrice" min="0" step="0.01"
                placeholder="e.g. 3000"
                value="<?php echo htmlspecialchars($_GET['max_price'] ?? ''); ?>">
            </label>
          </div>
          <!-- Preserve the active category/search/promo filter when re-applying the price range. -->
          <input type="hidden" name="category" value="<?php echo htmlspecialchars($_GET['category'] ?? ''); ?>">
          <input type="hidden" name="search" value="<?php echo htmlspecialchars($_GET['search'] ?? ''); ?>">
          <input type="hidden" name="promo" value="<?php echo htmlspecialchars($_GET['promo'] ?? ''); ?>">
          <div class="price-filter-actions">
            <button type="submit" class="price-filter-apply"><i class="fas fa-filter"></i>
              Apply</button>
          </div>
        </form>
      </div>

      <script>
        window.togglePriceFilter = function (e) {
          if (e) {
            e.preventDefault();
            e.stopPropagation();
          }
          const dd = document.getElementById('priceFilterDropdown');
          if (!dd) return;
          dd.style.display = (dd.style.display === 'block') ? 'none' : 'block';
        };
        document.addEventListener('click', function (e) {
          const dd = document.getElementById('priceFilterDropdown');
          const wrap = document.querySelector('.price-filter-wrap');
          if (dd && dd.style.display === 'block' && wrap && !wrap.contains(e.target)) {
            dd.style.display = 'none';
          }
        });

        function validatePriceRange() {
          const minInput = document.getElementById('minPrice');
          const maxInput = document.getElementById('maxPrice');

          const minValue = minInput.value.trim();
          const maxValue = maxInput.value.trim();

          const min = parseFloat(minValue);
          const max = parseFloat(maxValue);

          // If both values are entered, maximum must be greater than minimum.
          if (minValue !== '' && maxValue !== '' && max <= min) {
            alert('Maximum price must be greater than the minimum price.');
            maxInput.focus();
            return false;
          }

          return true;
        }
      </script>

      <div class="catalog-category-dropdown-wrap" onclick="const sel=document.getElementById('catalogCategorySelect'); if(event.target!==sel){ try{ if(typeof sel.showPicker==='function') sel.showPicker(); else { sel.focus(); } }catch(e){ sel.focus(); } }">
        <select class="catalog-category-select" id="catalogCategorySelect" onchange="if(this.value){ window.location.href=this.value; }" aria-label="Select Product Category">
          <option value="" disabled <?= empty($category) || $category === 'All' ? 'selected' : '' ?>>Select Product Category</option>
          <option value="products.php<?= $priceFiltered ? '?' . http_build_query(array_filter(['min_price' => $minPrice, 'max_price' => $maxPrice], function($v) { return $v !== null; })) : '' ?>">All Products</option>
          <?php 
          $categoryDropdownOptions = ['Jersey', 'Shoes', 'Slides', 'Socks', 'Bag'];
          foreach ($categoryDropdownOptions as $catOpt):
            $optParams = ['category' => $catOpt];
            if ($minPrice !== null) $optParams['min_price'] = $minPrice;
            if ($maxPrice !== null) $optParams['max_price'] = $maxPrice;
            $optUrl = 'products.php?' . http_build_query($optParams);
            $isSelected = (strcasecmp($category, $catOpt) === 0 || ($catOpt === 'Bag' && strcasecmp($category, 'Bags') === 0));
          ?>
            <option value="<?= htmlspecialchars($optUrl) ?>" <?= $isSelected ? 'selected' : '' ?>>
              <?= htmlspecialchars($catOpt) ?>
            </option>
          <?php endforeach; ?>
        </select>
        <svg class="catalog-select-icon" xmlns="http://www.w3.org/2000/svg" height="18px" viewBox="0 -960 960 960" width="18px" fill="currentColor">
          <path d="M480-345 240-585l56-56 184 184 184-184 56 56-240 240Z" />
        </svg>
      </div>
    </div>
  </div>

  <div class="catalog-grid">
    <?php if (empty($products)): ?>
      <div class="catalog-empty-wrap">
        <div class="catalog-empty-icon"><i class="fas fa-search"></i></div>
        <div class="catalog-empty-text">No sneakers or items match your current filter.</div>
        <a href="products.php" class="catalog-empty-btn"><i class="fas fa-redo"></i> Browse All Products</a>
      </div>
    <?php else:
      foreach ($products as $p): ?>
        <a href="product.php?id=<?= $p['Product_ID'] ?>" class="catalog-card<?= (int) $p['total_stock'] <= 0 ? ' is-oos' : '' ?>"
          data-product-id="<?= $p['Product_ID'] ?>">
          <div class="catalog-card-image">
            <?php $imgSrc = store_resolve_product_image_url($p['display_image'] ?? '', $p['Image_Path'] ?? ''); ?>
            <?php if ((int) $p['total_stock'] <= 0): ?>
              <span class="catalog-card-oos">Out of Stock</span>
            <?php endif; ?>
            <img src="<?= htmlspecialchars($imgSrc) ?>" alt="<?= htmlspecialchars($p['Product_Name']) ?>"
              onerror="this.onerror=null;this.src='../IMAGES/placeholder.png';">
          </div>
          <div class="catalog-card-body">
            <span class="catalog-card-brand"><?= htmlspecialchars($p['Brand'] ?? 'Uncategorized') ?></span>
            <h3 class="catalog-card-name"><?= htmlspecialchars($p['Product_Name']) ?></h3>
            <?php if ((float) ($p['avg_rating'] ?? 0) > 0): ?>
              <div style="margin-bottom:8px;">
                <?= store_render_stars((float) ($p['avg_rating'] ?? 0), (int) ($p['review_count'] ?? 0)) ?>
              </div>
            <?php else: ?>
              <div class="stars" style="font-size:0.72rem; color:#444; margin-bottom:8px;">
                <i class="far fa-star"></i><i class="far fa-star"></i><i class="far fa-star"></i><i class="far fa-star"></i><i
                  class="far fa-star"></i>
                <span style="color:var(--text-muted); margin-left:4px; font-weight:600; font-size:0.72rem;">No reviews
                  yet</span>
              </div>
            <?php endif; ?>
            <div class="catalog-card-footer">
              <span class="catalog-card-price">₱<?= number_format($p['Selling_Price'], 2) ?></span>
              <span class="catalog-card-btn<?= (int) $p['total_stock'] <= 0 ? ' is-oos' : '' ?>" role="button" tabindex="0"
                aria-label="<?= (int) $p['total_stock'] <= 0 ? 'Out of Stock' : 'Buy Now' ?>"
                title="<?= (int) $p['total_stock'] <= 0 ? 'Out of Stock' : 'Buy Now' ?>"
                <?= (int) $p['total_stock'] <= 0 ? 'aria-disabled="true"' : '' ?>><i
                  class="fas fa-cart-shopping"></i></span>
            </div>
          </div>
        </a>
        <form method="POST" action="add_to_cart.php" id="dco_<?= (int) $p['Product_ID'] ?>"
          class="dco-form" style="display:none;">
          <input type="hidden" name="product_id" value="<?= (int) $p['Product_ID'] ?>">
          <input type="hidden" name="variant_id" value="<?= (int) ($p['first_variant_id'] ?? 0) ?>">
          <input type="hidden" name="qty" value="1">
          <input type="hidden" name="direct_checkout" value="1">
          <?php echo store_csrf_field(); ?>
        </form>
      <?php endforeach;
    endif; ?>
  </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>

<script>
  (function () {
    var POLL_MS = 20000; // every 20 seconds

    function markCardOutOfStock(card) {
      card.classList.add('is-oos');
      var btn = card.querySelector('.catalog-card-btn');
      if (btn) {
        btn.classList.add('is-oos');
        btn.setAttribute('aria-disabled', 'true');
        btn.setAttribute('aria-label', 'Out of Stock');
        btn.setAttribute('title', 'Out of Stock');
      }
      var imgWrap = card.querySelector('.catalog-card-image');
      if (imgWrap && !imgWrap.querySelector('.catalog-card-oos')) {
        var tag = document.createElement('span');
        tag.className = 'catalog-card-oos';
        tag.textContent = 'Out of Stock';
        imgWrap.appendChild(tag);
      }
    }

    function pollProductStock() {
      // collect all product IDs from visible cards
      var cards = document.querySelectorAll('.catalog-card[data-product-id]');
      if (!cards.length) return;

      var ids = [];
      cards.forEach(function (card) {
        ids.push(card.dataset.productId);
      });

      fetch('get_stock.php?ids=' + ids.join(','))
        .then(function (r) { return r.json(); })
        .then(function (data) {
          if (!data.success) return;
          var stocks = data.products;
          cards.forEach(function (card) {
            var pid = parseInt(card.dataset.productId, 10);
            var stock = stocks[pid] !== undefined ? stocks[pid] : null;
            if (stock === null) return; // unknown — leave as is
            if (stock <= 0) {
              // keep the card visible for display only: label it and disable Buy Now
              markCardOutOfStock(card);
            }
          });
        })
        .catch(function () { /* silently ignore */ });
    }

    document.addEventListener('DOMContentLoaded', function () {
      setTimeout(pollProductStock, POLL_MS);
      setInterval(pollProductStock, POLL_MS);

      // Direct Checkout: the bolt on each card goes straight to the existing
      // add_to_cart.php -> checkout.php flow (cart.php is skipped).
      document.querySelectorAll('.catalog-card[data-product-id]').forEach(function (card) {
        var btn = card.querySelector('.catalog-card-btn');
        var form = document.getElementById('dco_' + card.dataset.productId);
        if (!btn || !form) return;
        btn.addEventListener('click', function (e) {
          e.preventDefault();
          e.stopPropagation();
          if (btn.classList.contains('is-oos')) return;
          form.submit();
        });
        btn.addEventListener('keydown', function (e) {
          if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            e.stopPropagation();
            if (btn.classList.contains('is-oos')) return;
            form.submit();
          }
        });
      });
    });
  })();
</script>