<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/header.php';

$search = trim($_GET['search'] ?? '');
$promo = trim($_GET['promo'] ?? '');
$category = trim($_GET['category'] ?? '');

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
          SELECT pv.Product_ID, pv.Image AS variant_image
          FROM product_variants pv
          JOIN (
            SELECT Product_ID, MIN(Variant_ID) AS Variant_ID
            FROM product_variants
            GROUP BY Product_ID
          ) first_variant ON first_variant.Variant_ID = pv.Variant_ID
        ) vimg ON vimg.Product_ID = p.Product_ID
        LEFT JOIN category c ON p.Category_ID = c.Category_ID
        WHERE p.Selling_Price > 0
          AND COALESCE(inv.total_stock, 0) > 0";
$params = [];

if ($search) {
    $sql .= " AND (p.Product_Name LIKE ? OR p.Brand LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
} elseif ($promo) {
    $sql .= " AND EXISTS (
        SELECT 1 FROM promotion_products pp
        JOIN promotions pr ON pp.Promo_ID = pr.Promo_ID
        WHERE pp.Product_ID = p.Product_ID
          AND pr.Is_Active = 1
          AND CURDATE() BETWEEN pr.Start_Date AND pr.End_Date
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
      justify-content: space-between;
      align-items: flex-end;
      flex-wrap: wrap;
      gap: 12px;
      margin-bottom: 24px;
      padding-bottom: 14px;
      border-bottom: 1px solid var(--border-color, rgba(255, 255, 255, 0.08));
    }

    .catalog-title-wrap {
      display: flex;
      align-items: baseline;
      gap: 10px;
    }

    .catalog-title {
      font-size: 1.5rem;
      font-weight: 800;
      letter-spacing: -0.02em;
      color: var(--text-primary, #fff);
      margin: 0;
      text-transform: uppercase;
    }

    .catalog-count {
      font-size: 0.8rem;
      font-weight: 600;
      color: var(--text-muted, #888);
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

    .category-pills-bar {
      display: flex;
      gap: 8px;
      overflow-x: auto;
      padding: 2px 2px 18px 2px;
      scrollbar-width: none;
      -ms-overflow-style: none;
      margin-bottom: 12px;
    }

    .category-pills-bar::-webkit-scrollbar {
      display: none;
    }

    .catalog-pill {
      flex: 0 0 auto;
      padding: 7px 18px;
      border-radius: 20px;
      background: #141414;
      border: 1px solid rgba(255, 255, 255, 0.1);
      color: var(--text-secondary, #b3b3b3);
      font-size: 0.82rem;
      font-weight: 600;
      text-decoration: none;
      transition: all 0.2s ease;
      letter-spacing: 0.02em;
    }

    .catalog-pill:hover {
      color: #fff;
      border-color: rgba(255, 255, 255, 0.3);
      background: #1c1c1c;
    }

    .catalog-pill.active {
      background: var(--accent-gradient, linear-gradient(135deg, #B00020 0%, #800015 100%));
      color: #fff;
      border-color: var(--accent-primary, #B00020);
      font-weight: 700;
      box-shadow: 0 2px 10px rgba(176, 0, 32, 0.35);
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
        grid-template-columns: repeat(2, 1fr);
        gap: 12px;
      }
    }

    @media (max-width: 420px) {
      .catalog-grid {
        grid-template-columns: 1fr;
      }
    }

    .catalog-card {
      display: flex;
      flex-direction: column;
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
  </style>

  <div class="catalog-header">
    <div class="catalog-title-wrap">
      <h1 class="catalog-title">
        <?php if ($search): ?>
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

    <?php if ($search || $promo || ($category && $category !== 'All')): ?>
      <a href="products.php" class="catalog-clear-link">
        <i class="fas fa-times"></i> Clear Filter
      </a>
    <?php endif; ?>
  </div>

  <?php if (!$search && !$promo): ?>
    <div class="category-pills-bar">
      <?php foreach ($tabs as $tab):
        $isActive = ($tab === 'All' && !$category || $category === $tab);
        ?>
        <a href="products.php?category=<?= urlencode($tab) ?>" class="catalog-pill<?= $isActive ? ' active' : '' ?>">
          <?= htmlspecialchars($tab) ?>
        </a>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <div class="catalog-grid">
    <?php if (empty($products)): ?>
      <div class="catalog-empty-wrap">
        <div class="catalog-empty-icon"><i class="fas fa-search"></i></div>
        <div class="catalog-empty-text">No sneakers or items match your current filter.</div>
        <a href="products.php" class="catalog-empty-btn"><i class="fas fa-redo"></i> Browse All Products</a>
      </div>
    <?php else:
      foreach ($products as $p): ?>
        <a href="product.php?id=<?= $p['Product_ID'] ?>" class="catalog-card">
          <div class="catalog-card-image">
            <?php $imgSrc = store_resolve_product_image_url($p['display_image'] ?? '', $p['Image_Path'] ?? ''); ?>
            <img src="<?= htmlspecialchars($imgSrc) ?>" alt="<?= htmlspecialchars($p['Product_Name']) ?>"
              onerror="this.onerror=null;this.src='/INVENTORY_SYSTEM/IMAGES/placeholder.png';">
          </div>
          <div class="catalog-card-body">
            <span class="catalog-card-brand"><?= htmlspecialchars($p['Brand'] ?? 'Uncategorized') ?></span>
            <h3 class="catalog-card-name"><?= htmlspecialchars($p['Product_Name']) ?></h3>
            <?php if (!empty($p['Code_Name'])): ?>
              <div class="catalog-card-meta"><?= htmlspecialchars($p['Code_Name']) ?></div>
            <?php endif; ?>
            <div class="catalog-card-footer">
              <span class="catalog-card-price">₱<?= number_format($p['Selling_Price'], 2) ?></span>
              <span class="catalog-card-btn" aria-hidden="true"><i class="fas fa-arrow-right"></i></span>
            </div>
          </div>
        </a>
      <?php endforeach;
    endif; ?>
  </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>