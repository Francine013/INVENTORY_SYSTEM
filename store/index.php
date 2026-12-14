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
        WHERE p.Selling_Price > 0";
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
      <a href="products.php?search=Jordan" class="btn-hero hover-lift" style="display:inline-flex; align-items:center; justify-content:center; text-align:center;">View Collection</a>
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
        New Arrivals
      </h2>
      <a href="products.php"
        style="color:white; text-transform:uppercase; font-size:0.75rem; font-weight:700;">Shop All <i
          class="fas fa-arrow-right"></i></a>
    </div>
  <?php endif; ?>

  <style>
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
  </style>

  <div class="catalog-grid">
    <?php if (empty($products)): ?>
      <p style="grid-column:1/-1; color:var(--text-muted); font-size:1.2rem; text-align:center; padding:50px 0;">No
        products found.</p>
    <?php else: ?>
      <?php foreach ($products as $p): ?>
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
              <span class="catalog-card-btn<?= (int) $p['total_stock'] <= 0 ? ' is-oos' : '' ?>"
                aria-hidden="true"><i class="fas fa-cart-shopping"></i></span>
            </div>
          </div>
        </a>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>
</div>

<script>
  (function () {
    var POLL_MS = 20000;

    function markCardOutOfStock(card) {
      card.classList.add('is-oos');
      var btn = card.querySelector('.catalog-card-btn');
      if (btn) btn.classList.add('is-oos');
      var imgWrap = card.querySelector('.catalog-card-image');
      if (imgWrap && !imgWrap.querySelector('.catalog-card-oos')) {
        var tag = document.createElement('span');
        tag.className = 'catalog-card-oos';
        tag.textContent = 'Out of Stock';
        imgWrap.appendChild(tag);
      }
    }

    function pollProductStock() {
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
            if (stock === null) return;
            if (stock <= 0) {
              // keep the card visible for display only: label it
              markCardOutOfStock(card);
            }
          });
        })
        .catch(function () { });
    }

    document.addEventListener('DOMContentLoaded', function () {
      setTimeout(pollProductStock, POLL_MS);
      setInterval(pollProductStock, POLL_MS);
    });
  })();
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>