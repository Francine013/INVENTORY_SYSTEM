<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/header.php';

// Fetch active promotions
$promoStmt = $conn->prepare("SELECT * FROM promotions WHERE Is_Active = 1 AND CURDATE() BETWEEN Start_Date AND End_Date ORDER BY Start_Date DESC LIMIT 3");
$promoStmt->execute();
$promos = $promoStmt->fetchAll(PDO::FETCH_ASSOC);

// Search and Filter for Trending or Search
$search = trim($_GET['search'] ?? '');
$sql = "SELECT p.*, COALESCE(inv.total_stock, 0) as total_stock,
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
        WHERE p.Selling_Price > 0
          AND COALESCE(inv.total_stock, 0) > 0";
$params = [];
if ($search) {
  $sql .= " AND (p.Product_Name LIKE ? OR p.Brand LIKE ?)";
  $params[] = "%$search%";
  $params[] = "%$search%";
}
$sql .= " ORDER BY p.Product_ID DESC LIMIT 8"; // "Trending" section limits home page to 8

$stmt = $conn->prepare($sql);
$stmt->execute($params);
$products = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>

<?php if (empty($search)): ?>
  <?php if (!empty($_SESSION['store_msg']) && !empty($_SESSION['customer_id'])): ?>
    <section class="hero-premium fade-in" style="justify-content: center; text-align: center; padding-bottom: 0;">
      <div class="hero-content slide-up"
        style="max-width: 900px; margin: 0 auto; display: flex; flex-direction: column; align-items: center; padding: 0;">
        <div
          style="display:flex; flex-direction:column; align-items:center; justify-content:center; gap:8px; margin-bottom: 8px;">
          <span class="hero-badge" style="margin-bottom:0;">Welcome to Kicks on the South</span>
          <h1 class="hero-title" style="font-size: 2.3rem; margin: 0;">Welcome,
            <span><?= htmlspecialchars(explode(' ', trim($_SESSION['customer_name'] ?? 'there'))[0]) ?></span>
          </h1>
          <p class="hero-subtitle" style="text-align: center; margin: 0;">Your account is ready. Start exploring fresh drops
            and place your order in just a few clicks.</p>
        </div>
      </div>
    </section>
  <?php endif; ?>

  <!-- HERO SECTION PREMIUM -->
  <!-- PROMOTIONAL BANNER -->
  <section class="promo-banner hover-lift slide-up">
    <img src="https://images.unsplash.com/photo-1542291026-7eec264c27ff?auto=format&fit=crop&w=1200&q=80"
      class="promo-banner-img" alt="Jordans" onerror="this.src=''; this.style.background='#222';">
    <div class="promo-banner-content">
      <div class="hero-badge" style="background:var(--accent-hover); color:#fff; border:none;">Limited Drop</div>
      <h2 class="promo-banner-title">Jordan Collection 2026</h2>
      <p class="promo-banner-subtitle">The most exclusive colorways have just arrived. Secure your pair before they sell
        out.</p>
      <a href="products.php?search=Jordan" class="btn-hero hover-lift">View Collection</a>
    </div>
  </section>

<?php endif; ?>

<!-- PRODUCTS GRID SECTION -->
<div class="store-content" id="trending" style="max-width:1050px; margin:0 auto; padding-top:20px;">

  <?php if ($search): ?>
    <div
      style="display:flex; justify-content:space-between; align-items:flex-end; margin-bottom:20px; border-bottom:1px solid var(--border-color); padding-bottom:8px;">
      <h2 style="font-size:1.2rem; font-weight:800; color:var(--text-primary); text-transform:uppercase;">Search:
        "<?= htmlspecialchars($search) ?>"</h2>
      <a href="index.php"
        style="color:var(--text-muted); text-transform:uppercase; font-size:0.75rem; font-weight:700;">Clear Search <i
          class="fas fa-times"></i></a>
    </div>
  <?php else: ?>
    <div
      style="display:flex; justify-content:space-between; align-items:flex-end; margin-bottom:20px; border-bottom:1px solid var(--border-color); padding-bottom:8px;">
      <h2
        style="font-size:1.2rem; font-weight:800; color:var(--text-primary); text-transform:uppercase; letter-spacing:0.5px;">
        Trending Right Now
      </h2>
      <a href="products.php"
        style="color:var(--accent-primary); text-transform:uppercase; font-size:0.75rem; font-weight:700;">Shop All <i
          class="fas fa-arrow-right"></i></a>
    </div>
  <?php endif; ?>

  <div class="premium-product-grid">
    <?php if (empty($products)): ?>
      <p style="grid-column:1/-1; color:var(--text-muted); font-size:1.2rem; text-align:center; padding:50px 0;">No
        products found.</p>
    <?php else: ?>
      <?php foreach ($products as $p): ?>
        <div class="premium-card slide-up">
          <div class="premium-card-img hover-zoom-wrap">
            <?php $imgSrc = store_resolve_product_image_url($p['display_image'] ?? '', $p['Image_Path'] ?? ''); ?>
            <img src="<?= htmlspecialchars($imgSrc) ?>" alt="<?= htmlspecialchars($p['Product_Name']) ?>"
              onerror="this.onerror=null;this.src='/INVENTORY_SYSTEM/IMAGES/placeholder.png';">
            <!-- Quick Actions -->
            <div class="action-buttons">
              <a href="product.php?id=<?= $p['Product_ID'] ?>" class="action-btn" title="Quick View"><i
                  class="fas fa-eye"></i></a>
            </div>
          </div>
          <div class="premium-card-info">
            <span class="premium-brand"><?= htmlspecialchars($p['Brand'] ?? 'Exclusive') ?></span>
            <a href="product.php?id=<?= $p['Product_ID'] ?>" style="text-decoration:none;">
              <h3 class="premium-title"><?= htmlspecialchars($p['Product_Name']) ?></h3>
            </a>
            <?php if ((float) ($p['avg_rating'] ?? 0) > 0): ?>
              <div style="margin-bottom:10px;">
                <?= store_render_stars((float) ($p['avg_rating'] ?? 0), (int) ($p['review_count'] ?? 0)) ?>
              </div>
            <?php else: ?>
              <div class="stars" style="font-size:0.75rem; color:#444; margin-bottom:10px;">
                <i class="far fa-star"></i><i class="far fa-star"></i><i class="far fa-star"></i><i class="far fa-star"></i><i
                  class="far fa-star"></i>
                <span style="color:var(--text-muted); margin-left:4px; font-weight:600; font-size:0.75rem;">No reviews
                  yet</span>
              </div>
            <?php endif; ?>
            <div class="premium-price-row">
              <div class="premium-price">₱<?= number_format($p['Selling_Price'], 2) ?></div>
              <?php if ((int) ($p['total_stock'] ?? 0) <= 0): ?>
                <span class="oos-pill" style="margin-left:8px;">Out of Stock</span>
              <?php else: ?>
                <form action="add_to_cart.php" method="POST" style="margin:0;">
                  <input type="hidden" name="product_id" value="<?= $p['Product_ID'] ?>">
                  <button type="submit" class="premium-add-cart"><i class="fas fa-plus"></i> Cart</button>
                </form>
              <?php endif; ?>
            </div>
          </div>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
