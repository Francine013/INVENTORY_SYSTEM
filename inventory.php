<?php
session_start();
if(!isset($_SESSION['User_id'])){
    header("Location: login.php");
    exit;
}

require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

$User_id = $_SESSION['User_id'];
$Role = $_SESSION['Role'] ?? 'ADMIN';
$First_Name = $_SESSION['First_Name'] ?? '';

// Check access - CASHIER has read-only access
if($Role != 'INVENTORY_STAFF' && $Role != 'ADMIN' && $Role != 'CASHIER') {
    header("Location: dashboard.php");
    exit;
}

// Handle success/error messages
$success_msg = $_GET['success'] ?? '';
$error_msg = $_GET['error'] ?? '';

// Prevent modifications by CASHIER
if($Role == 'CASHIER' && $_SERVER['REQUEST_METHOD'] == 'POST') {
    header("Location: inventory.php?error=Unauthorized action");
    exit;
}

// ========== PROMOTIONS ACTIONS (Admin Only) ==========
if ($Role == 'ADMIN') {
    $promoSuccess = '';
    $promoError = '';
    $is_ajax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest';

    // Save Promo
    if (isset($_POST['save_promo'])) {
        try {
            $promo_id = $_POST['promo_id'] ?? null;
            $name = trim($_POST['promo_name']);
            $type = $_POST['discount_type'];
            $value = floatval($_POST['discount_value'] ?? 0);
            $start = $_POST['start_date'];
            $end = $_POST['end_date'];
            $is_active = isset($_POST['is_active']) ? 1 : 0;
            $product_ids = $_POST['products'] ?? [];

            $conn->beginTransaction();
            if ($promo_id) {
                $stmt = $conn->prepare("UPDATE promotions SET Promo_Name = ?, Discount_Type = ?, Discount_Value = ?, Start_Date = ?, End_Date = ?, Is_Active = ? WHERE Promo_ID = ?");
                $stmt->execute([$name, $type, $value, $start, $end, $is_active, $promo_id]);
                $conn->prepare("DELETE FROM promotion_products WHERE Promo_ID = ?")->execute([$promo_id]);
            } else {
                $stmt = $conn->prepare("INSERT INTO promotions (Promo_Name, Discount_Type, Discount_Value, Start_Date, End_Date, Is_Active) VALUES (?, ?, ?, ?, ?, ?)");
                $stmt->execute([$name, $type, $value, $start, $end, $is_active]);
                $promo_id = $conn->lastInsertId();
            }

            if (!empty($product_ids)) {
                $prodStmt = $conn->prepare("INSERT INTO promotion_products (Promo_ID, Product_ID) VALUES (?, ?)");
                foreach ($product_ids as $pid) { $prodStmt->execute([$promo_id, $pid]); }
            }
            $conn->commit();
            if ($is_ajax) { echo json_encode(['success' => true]); exit; }
            header("Location: inventory.php?filter=promos&success=Promotion saved");
            exit;
        } catch (Exception $e) {
            if ($conn->inTransaction()) $conn->rollBack();
            if ($is_ajax) { echo json_encode(['success' => false, 'message' => $e->getMessage()]); exit; }
            $promoError = $e->getMessage();
        }
    }

    // Toggle/Delete
    if (isset($_POST['toggle_status']) || isset($_POST['delete_promo'])) {
        try {
            $pid = $_POST['promo_id'];
            if (isset($_POST['delete_promo'])) {
                $conn->prepare("DELETE FROM promotions WHERE Promo_ID = ?")->execute([$pid]);
                $msg = "Promotion deleted";
            } else {
                $conn->prepare("UPDATE promotions SET Is_Active = ? WHERE Promo_ID = ?")->execute([$_POST['status'], $pid]);
                $msg = "Status updated";
            }
            header("Location: inventory.php?filter=promos&success=" . urlencode($msg));
            exit;
        } catch (Exception $e) { $promoError = $e->getMessage(); }
    }
}

// Filtering and searching
$filter = $_GET['filter'] ?? 'all';
$search = $_GET['search'] ?? '';
$category = $_GET['category'] ?? '';

$whereConditions = ["p.Status = 'ACTIVE'"];
$params = [];

if($filter == 'low') {
    $whereConditions[] = "COALESCE(i.Quantity_In_Stock, 0) <= 2 AND COALESCE(i.Quantity_In_Stock, 0) > 0";
}

if($filter == 'out') {
    $whereConditions[] = "COALESCE(i.Quantity_In_Stock, 0) = 0";
}

if($search) {
    $whereConditions[] = "(p.Product_Name LIKE :search OR p.Brand LIKE :search OR pv.SKU LIKE :search)";
    $params[':search'] = "%$search%";
}

if($category) {
    $whereConditions[] = "p.Category_ID = :category";
    $params[':category'] = $category;
}

$whereSQL = implode(" AND ", $whereConditions);

// Get inventory data
try {
    $sql = "
        SELECT 
            p.Product_ID,
            p.Product_Name,
            p.Brand,
            p.Code_Name,
            p.Cost_Price,
            p.Selling_Price,
            p.Image_Path,
            c.Category_Name,
            pv.Variant_ID,
            pv.SKU,
            s.Size,
            s.Size_Unit,
            col.Color_Name,
            i.Inventory_ID,
            COALESCE(i.Quantity_In_Stock, 0) as Quantity_In_Stock,
            i.Last_Updated
        FROM products p
        INNER JOIN category c ON p.Category_ID = c.Category_ID
        INNER JOIN product_variants pv ON p.Product_ID = pv.Product_ID
        INNER JOIN sizes s ON pv.Size_ID = s.Size_ID
        INNER JOIN colors col ON pv.Color_ID = col.Color_ID
        LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
        WHERE $whereSQL
        ORDER BY p.Product_Name, s.Size, col.Color_Name
    ";
    
    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $inventory = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $categories = $conn->query("SELECT * FROM category ORDER BY Category_Name")->fetchAll(PDO::FETCH_ASSOC);
    
    // Stats
    $totalItems = $conn->query("
        SELECT COUNT(*) 
        FROM product_variants pv
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        WHERE p.Status = 'ACTIVE'
    ")->fetchColumn();
    
    $lowStockCount = $conn->query("
        SELECT COUNT(*) 
        FROM inventory i
        INNER JOIN product_variants pv ON i.Variant_ID = pv.Variant_ID
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
         WHERE i.Quantity_In_Stock <= 2 
      AND i.Quantity_In_Stock != 0  AND p.Status = 'ACTIVE'
    ")->fetchColumn();
    
    $outOfStockCount = $conn->query("
        SELECT COUNT(*) 
        FROM inventory i
        INNER JOIN product_variants pv ON i.Variant_ID = pv.Variant_ID
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        WHERE i.Quantity_In_Stock = 0 AND p.Status = 'ACTIVE'
    ")->fetchColumn();
    
    $totalValue = $conn->query("
        SELECT COALESCE(SUM(i.Quantity_In_Stock * p.Selling_Price), 0)
        FROM inventory i
        INNER JOIN product_variants pv ON i.Variant_ID = pv.Variant_ID
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        WHERE p.Status = 'ACTIVE'
    ")->fetchColumn();
    
} catch(PDOException $e) {
    $inventory = [];
    $categories = [];
    $error_msg = $e->getMessage();
}

// ========== FETCH PROMO DATA (If on Promos Tab) ==========
$promoList = [];
$promoProducts = [];
$totalPromos = 0;
$activePromosCount = 0;

if ($filter == 'promos' && $Role == 'ADMIN') {
    $p_search = $_GET['search'] ?? '';
    $p_type = $_GET['type'] ?? 'all';
    $p_where = ["1=1"];
    $p_params = [];

    if ($p_search) {
        $p_where[] = "Promo_Name LIKE :p_search";
        $p_params[':p_search'] = "%$p_search%";
    }
    if ($p_type != 'all') {
        $p_where[] = "Discount_Type = :p_type";
        $p_params[':p_type'] = $p_type;
    }

    $p_whereSQL = implode(" AND ", $p_where);
    $promoStmt = $conn->prepare("SELECT * FROM promotions WHERE $p_whereSQL ORDER BY Start_Date DESC");
    $promoStmt->execute($p_params);
    $promoList = $promoStmt->fetchAll(PDO::FETCH_ASSOC);

    // Fetch products with insights for promotional targeting
    $promoProducts = $conn->query("
        SELECT 
            p.Product_ID, 
            p.Brand, 
            p.Product_Name, 
            p.Date_Added,
            COALESCE(sales.total_sold, 0) as sales_last_14,
            COALESCE(inv.total_stock, 0) as total_stock,
            COALESCE(inv.oldest_arrival, p.Date_Added) as oldest_arrival
        FROM products p
        LEFT JOIN (
            SELECT pv.Product_ID, SUM(si.Quantity) as total_sold
            FROM sales_item si
            JOIN sales s ON si.Sale_ID = s.Sale_ID
            JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
            WHERE s.Sale_Date >= DATE_SUB(NOW(), INTERVAL 14 DAY)
            AND s.Status = 'COMPLETED'
            GROUP BY pv.Product_ID
        ) sales ON p.Product_ID = sales.Product_ID
        LEFT JOIN (
            SELECT pv.Product_ID, SUM(i.Quantity_In_Stock) as total_stock, MIN(NULLIF(po.Received_Date, '0000-00-00 00:00:00')) as oldest_arrival
            FROM product_variants pv
            JOIN inventory i ON pv.Variant_ID = i.Variant_ID
            LEFT JOIN purchase_orders po ON pv.Variant_ID = po.Variant_ID AND po.Status = 'COMPLETED'
            WHERE i.Quantity_In_Stock > 0
            GROUP BY pv.Product_ID
        ) inv ON p.Product_ID = inv.Product_ID
        WHERE p.Status = 'ACTIVE' AND COALESCE(inv.total_stock, 0) > 0
        ORDER BY p.Brand, p.Product_Name
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Stats
    $totalPromos = $conn->query("SELECT COUNT(*) FROM promotions")->fetchColumn();
    $activePromosCount = $conn->query("SELECT COUNT(*) FROM promotions WHERE Is_Active = 1 AND CURDATE() BETWEEN Start_Date AND End_Date")->fetchColumn();
}

if (!function_exists('getPromoProducts')) {
    function getPromoProducts($conn, $promo_id) {
        $stmt = $conn->prepare("SELECT Product_ID FROM promotion_products WHERE Promo_ID = ?");
        $stmt->execute([$promo_id]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Inventory Management - Kicks on the South</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="style.css">
</head>
<body>

<?php include 'includes/sidebar.php'; ?>

<div class="main-content">
    <!-- Page Header -->
      <div class="page-header">
    <p class="date"><?php echo date('l, F j, Y'); ?></p>
    <h1 class="page-title">Inventory</h1>
    <div class="user-header-info">
        <span class="user-name"><?php echo htmlspecialchars($First_Name . ' ' . $Last_Name); ?></span>
        <span class="role-badge <?php echo strtolower($Role); ?>"><?php echo $Role; ?></span>
    </div>
    </div>

    <!-- Success/Error Messages -->
    <?php if($success_msg): ?>
    <div class="alert alert-success">
        <i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($success_msg); ?>
    </div>
    <?php endif; ?>
    
    <?php if($error_msg): ?>
    <div class="alert alert-error">
        <i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error_msg); ?>
    </div>
    <?php endif; ?>

    <!-- Stats Grid -->
    <div class="stats-grid">
        <?php if ($filter !== 'promos'): ?>
            <div class="stat-box total">
                <h3>Total Variants</h3>
                <div class="number"><?php echo $totalItems; ?></div>
            </div>
            <div class="stat-box low">
                <h3>Low Stock</h3>
                <div class="number"><?php echo $lowStockCount; ?></div>
            </div>
            <div class="stat-box out">
                <h3>Out of Stock</h3>
                <div class="number"><?php echo $outOfStockCount; ?></div>
            </div>
            <div class="stat-box value">
                <h3>Inventory Value</h3>
                <div class="number">₱<?php echo number_format($totalValue, 2); ?></div>
            </div>
        <?php else: ?>
            <div class="stat-box total">
                <h3>Total Promos</h3>
                <div class="number"><?php echo $totalPromos; ?></div>
            </div>
            <div class="stat-box active">
                <h3>Currently Running</h3>
                <div class="number"><?php echo $activePromosCount; ?></div>
            </div>
        <?php endif; ?>
    </div>

    <!-- Filter Tabs -->
    <div class="filter-tabs">
        <button class="filter-tab <?php echo $filter == 'all' ? 'active' : ''; ?>" 
                onclick="window.location.href='inventory.php?filter=all'">
            All Items
        </button>
        <button class="filter-tab <?php echo $filter == 'low' ? 'active' : ''; ?>" 
                onclick="window.location.href='inventory.php?filter=low'">
            Low Stock
        </button>
        <button class="filter-tab <?php echo $filter == 'out' ? 'active' : ''; ?>" 
                onclick="window.location.href='inventory.php?filter=out'">
            Out of Stock
        </button>
        <?php if ($Role == 'ADMIN'): ?>
        <button class="filter-tab <?php echo $filter == 'promos' ? 'active' : ''; ?>" 
                onclick="window.location.href='inventory.php?filter=promos'">
            Promotions
        </button>
        <?php endif; ?>
    </div>

    <!-- Search & Filter Form -->
    <?php if ($filter !== 'promos'): ?>
        <form method="GET" action="inventory.php">
            <input type="hidden" name="filter" value="<?php echo htmlspecialchars($filter); ?>">
            <div class="filters">
                <div class="filter-group">
                    <label>Search</label>
                    <input type="text" name="search" placeholder="Product name, brand, SKU..." 
                        value="<?php echo htmlspecialchars($search); ?>">
                </div>
                <div class="filter-group">
                    <label>Category</label>
                    <select name="category">
                        <option value="">All Categories</option>
                        <?php foreach($categories as $cat): ?>
                        <option value="<?php echo $cat['Category_ID']; ?>" 
                                <?php echo $category == $cat['Category_ID'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($cat['Category_Name']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-group" style="display: flex; align-items: flex-end;">
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-search"></i> Search
                    </button>
                </div>
            </div>
        </form>
    <?php else: ?>
        <!-- Promo Toolbar -->
        <div class="filters">
            <div class="filter-group">
                <form method="GET" style="display: flex; gap: 10px; align-items: flex-end;">
                    <input type="hidden" name="filter" value="promos">
                    <div>
                        <label>Search Promo</label>
                        <input type="text" name="search" placeholder="Search promo name..." value="<?= htmlspecialchars($search) ?>">
                    </div>
                    <div>
                        <label>Type</label>
                        <select name="type" onchange="this.form.submit()">
                            <option value="all">All Types</option>
                            <option value="PERCENTAGE" <?= (isset($_GET['type']) && $_GET['type'] == 'PERCENTAGE') ? 'selected' : '' ?>>Percentage</option>
                            <option value="FIXED" <?= (isset($_GET['type']) && $_GET['type'] == 'FIXED') ? 'selected' : '' ?>>Fixed Amount</option>
                            <option value="B1T1" <?= (isset($_GET['type']) && $_GET['type'] == 'B1T1') ? 'selected' : '' ?>>Buy 1 Take 1</option>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i> Search</button>
                </form>
            </div>
            <div style="display: flex; align-items: flex-end;">
                <button class="btn btn-primary" onclick="openPromoModal()"><i class="fas fa-plus"></i> Create New Promo</button>
            </div>
        </div>
    <?php endif; ?>

    <!-- Main Content Area -->
    <?php if ($filter !== 'promos'): ?>
        <div class="card">
            <?php if(count($inventory) > 0): ?>
            <div style="overflow-x: auto;">
                <table>
                    <thead>
                        <tr>
                            <th>Image</th>
                            <th>SKU</th>
                            <th>Product Name</th>
                            <th>Brand</th>
                            <th>Category</th>
                            <th>Size</th>
                            <th>Color</th>
                            <th>Cost Price</th>
                            <th>Selling Price</th>
                            <th>Stock</th>
                            <th>Status</th>
                            <th>Last Updated</th>
                            <?php if($Role != 'CASHIER'): ?>
                            <th>Actions</th>
                            <?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach($inventory as $item): ?>
                        <tr>
                            <td>
                                <?php 
                                    $img = $item['Image_Path'];
                                    $is_url = filter_var($img, FILTER_VALIDATE_URL) !== false;
                                    if(!empty($img) && ($is_url || file_exists($img))): 
                                ?>
                                    <img src="<?php echo htmlspecialchars($img); ?>" alt="Product" style="width: 50px; height: 50px; object-fit: cover; border-radius: 5px;">
                                <?php else: ?>
                                    <div style="width: 50px; height: 50px; background: #eee; border-radius: 5px; display: flex; align-items: center; justify-content: center; color: #aaa;">
                                        <i class="fas fa-image"></i>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td><strong><?php echo htmlspecialchars($item['SKU']); ?></strong></td>
                            <td><?php echo htmlspecialchars($item['Product_Name']); ?></td>
                            <td><?php echo htmlspecialchars($item['Brand']); ?></td>
                            <td><?php echo htmlspecialchars($item['Category_Name']); ?></td>
                            <td><?php echo htmlspecialchars($item['Size'] . ' ' . $item['Size_Unit']); ?></td>
                            <td><?php echo htmlspecialchars($item['Color_Name']); ?></td>
                            <td>₱<?php echo number_format($item['Cost_Price'], 2); ?></td>
                            <td>₱<?php echo number_format($item['Selling_Price'], 2); ?></td>
                            <td>
                                <strong style="font-size: 1.2em;">
                                    <?php echo $item['Quantity_In_Stock']; ?>
                                </strong>
                            </td>
                            <td>
                                <?php
                                $stock = $item['Quantity_In_Stock'];
                                if($stock == 0) {
                                    echo '<span class="stock-badge stock-out">Out</span>';
                                } elseif($stock <= 2 AND $stock != 0) {
                                    echo '<span class="stock-badge stock-low">Low</span>';
                                } else {
                                    echo '<span class="stock-badge stock-good">Good</span>';
                                }
                                ?>
                            </td>
                            <td>
                                <?php 
                                echo $item['Last_Updated'] 
                                    ? date('M d, Y g:i A', strtotime($item['Last_Updated'])) 
                                    : 'Never'; 
                                ?>
                            </td>
                            <?php if($Role != 'CASHIER'): ?>
                            <td>
                                <div class="action-btns">
                                    <button class="btn btn-sm btn-warning" 
                                            onclick="adjustStock(<?php echo $item['Variant_ID']; ?>, '<?php echo htmlspecialchars($item['SKU']); ?>', <?php echo $item['Quantity_In_Stock']; ?>, '<?php echo htmlspecialchars(addslashes($item['Product_Name'])); ?>')">
                                        <i class="fas fa-edit"></i>
                                    </button>
                                    <button class="btn btn-sm btn-info" 
                                            onclick="viewHistory(<?php echo $item['Variant_ID']; ?>, '<?php echo htmlspecialchars($item['SKU']); ?>')">
                                        <i class="fas fa-history"></i>
                                    </button>
                                </div>
                            </td>
                            <?php endif; ?>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php else: ?>
            <div class="empty-state">
                <i class="fas fa-inbox"></i>
                <h3>No inventory items found</h3>
                <p>Try adjusting your filters or add products first.</p>
            </div>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <!-- Promotions Grid View -->
        <div class="promo-card-grid">
            <?php foreach ($promoList as $p): 
                $today = date('Y-m-d');
                $isExpired = $today > $p['End_Date'];
                $isFuture = $today < $p['Start_Date'];
                $statusClass = 'status-inactive';
                if ($p['Is_Active']) {
                    if ($isExpired) $statusClass = 'status-expired';
                    else if ($isFuture) $statusClass = 'status-inactive';
                    else $statusClass = 'status-active';
                }
                $linkedProds = getPromoProducts($conn, $p['Promo_ID']);
            ?>
            <div class="promo-card">
                <style>
                    .promo-card { background: var(--bg-secondary); border-radius: 12px; border: 1px solid var(--border-color); padding: 20px; position: relative; transition: transform 0.2s, box-shadow 0.2s; }
                    .promo-card:hover { transform: translateY(-5px); box-shadow: 0 10px 20px rgba(0,0,0,0.2); }
                    .promo-header { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 15px; }
                    .promo-type-badge { padding: 4px 10px; border-radius: 6px; font-size: 10px; font-weight: 700; text-transform: uppercase; }
                    .type-percentage { background: rgba(52, 152, 219, 0.15); color: #3498db; }
                    .type-fixed { background: rgba(155, 89, 182, 0.15); color: #9b59b2; }
                    .type-b1t1 { background: rgba(230, 126, 34, 0.15); color: #e67e22; }
                    .promo-status-dot { width: 10px; height: 10px; border-radius: 50%; display: inline-block; margin-right: 5px; }
                    .status-active { background: #2ecc71; box-shadow: 0 0 8px #2ecc71; }
                    .status-inactive { background: #95a5a6; }
                    .status-expired { background: #e74c3c; }
                    .promo-details { font-size: 0.85rem; color: var(--text-secondary); margin-bottom: 15px; }
                    .promo-value { font-size: 1.3rem; font-weight: 800; color: var(--text-primary); margin-bottom: 10px; }
                    .promo-card-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 20px; margin-top: 20px; }
                    
                    /* Insight Badges */
                    .ins-badge { font-size: 0.65rem; font-weight: 700; padding: 2px 6px; border-radius: 4px; text-transform: uppercase; }
                    .ins-fast { background: rgba(46, 204, 113, 0.2); color: #2ecc71; border: 1px solid rgba(46, 204, 113, 0.3); }
                    .ins-slow { background: rgba(241, 196, 15, 0.2); color: #f1c40f; border: 1px solid rgba(241, 196, 15, 0.3); }
                    .ins-old { background: rgba(231, 76, 60, 0.2); color: #e74c3c; border: 1px solid rgba(231, 76, 60, 0.3); }
                </style>
                <div class="promo-header">
                    <div>
                        <span class="promo-type-badge type-<?= strtolower($p['Discount_Type']) ?>"><?= $p['Discount_Type'] ?></span>
                        <h3 style="margin: 8px 0 2px 0;"><?= htmlspecialchars($p['Promo_Name']) ?></h3>
                    </div>
                    <div class="action-btns">
                        <button class="btn btn-sm btn-warning" onclick='openPromoModal(<?= json_encode($p) ?>, <?= json_encode($linkedProds) ?>)'><i class="fas fa-edit"></i></button>
                        <form method="POST" style="display: inline;" onsubmit="return confirm('Delete this promo?')">
                            <input type="hidden" name="delete_promo" value="1">
                            <input type="hidden" name="promo_id" value="<?= $p['Promo_ID'] ?>">
                            <button type="submit" class="btn btn-sm btn-error"><i class="fas fa-trash"></i></button>
                        </form>
                    </div>
                </div>

                <div class="promo-value">
                    <?php if ($p['Discount_Type'] == 'PERCENTAGE') echo $p['Discount_Value'] . '% OFF';
                          else if ($p['Discount_Type'] == 'FIXED') echo '₱' . number_format($p['Discount_Value'], 2) . ' OFF';
                          else echo 'BUY 1 GET 1'; ?>
                </div>

                <div class="promo-details">
                    <p><i class="fas fa-calendar-alt"></i> <?= date('M d', strtotime($p['Start_Date'])) ?> - <?= date('M d, Y', strtotime($p['End_Date'])) ?></p>
                    <p><i class="fas fa-tag"></i> <?= count($linkedProds) ?> Products linked</p>
                </div>

                <div style="display: flex; justify-content: space-between; align-items: center;">
                    <span style="font-size: 0.8rem;">
                        <span class="promo-status-dot <?= $statusClass ?>"></span>
                        <?php if ($isExpired) echo "Expired"; else if ($p['Is_Active']) echo "Running"; else echo "Inactive"; ?>
                    </span>
                    <form method="POST">
                        <input type="hidden" name="toggle_status" value="1">
                        <input type="hidden" name="promo_id" value="<?= $p['Promo_ID'] ?>">
                        <input type="hidden" name="status" value="<?= $p['Is_Active'] ? 0 : 1 ?>">
                        <button type="submit" class="btn btn-sm" style="background: <?= $p['Is_Active'] ? '#e74c3c' : '#2ecc71' ?>; color: #fff; border:none; padding: 5px 10px; border-radius: 4px; cursor: pointer;">
                            <?= $p['Is_Active'] ? 'Deactivate' : 'Activate' ?>
                        </button>
                    </form>
                </div>
            </div>
            <?php endforeach; ?>
            <?php if (empty($promoList)): ?>
                <div class="card" style="grid-column: 1/-1; text-align: center; padding: 40px;">
                    <i class="fas fa-tag" style="font-size: 3em; opacity: 0.2; margin-bottom: 15px;"></i>
                    <h3>No promotions found</h3>
                    <p>Click "Create New Promo" to get started.</p>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div>

<!-- Adjust Stock Modal -->
<div id="adjustModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2>Adjust Stock</h2>
            <span class="close" onclick="closeAdjustModal()">&times;</span>
        </div>
        <form id="adjustForm" method="POST" action="adjust_stock.php">
            <input type="hidden" name="variant_id" id="variant_id">
            
            <div class="form-group">
                <label>Product</label>
                <input type="text" id="product_name" readonly>
            </div>
            
            <div class="form-group">
                <label>SKU</label>
                <input type="text" id="sku_display" readonly>
            </div>
            
            <div class="form-group">
                <label>Current Stock</label>
                <input type="text" id="current_stock" readonly>
            </div>
            
            <div class="form-group">
                <label>Adjustment Type *</label>
                <select name="adjustment_type" id="adjustment_type" required>
                    <option value="add">Add Stock (+)</option>
                    <option value="remove">Remove Stock (-)</option>
                    <option value="set">Set Stock (=)</option>
                </select>
            </div>
            
            <div class="form-group">
                <label>Quantity *</label>
                <input type="number" name="quantity" id="quantity" min="1" required>
            </div>
            
            <div class="form-group">
                <label>Reason/Notes</label>
                <input type="text" name="notes" placeholder="e.g., Damaged, Returns, Manual count, Supplier delivery">
            </div>
            
            <button type="submit" class="btn btn-primary" style="width: 100%;">
                <i class="fas fa-save"></i> Save Adjustment
                <form id="adjustForm" method="POST" action="adjust_stock.php">
            </button>
        </form>
    </div>
</div>

<!-- View History Modal -->
<div id="historyModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2>Stock History</h2>
            <span class="close" onclick="closeHistoryModal()">&times;</span>
        </div>
        <div id="historyContent">
            <!-- Will be loaded via JavaScript -->
        </div>
    </div>
</div>

<!-- PROMO MODAL (Admin Only) -->
<?php if ($Role == 'ADMIN'): ?>
<div id="promoModal" class="modal">
    <div class="modal-content" style="width: 550px; height: auto; background: #111; border: 1px solid #333; border-radius: 15px; padding: 25px;">
        <div class="modal-header">
            <h2 id="promoModalTitle">Create Promotion</h2>
            <span class="close" onclick="closePromoModal()">&times;</span>
        </div>
        <form id="promoForm" method="POST">
            <input type="hidden" name="save_promo" value="1">
            <input type="hidden" name="promo_id" id="promo_id">
            
            <div class="form-group">
                <label>Promo Name</label>
                <input type="text" name="promo_name" id="promo_name" required placeholder="Summer Sale 2024" style="width:100%; padding:10px; background:#1a1a1a; border:1px solid #333; color:#fff; border-radius:8px;">
            </div>

            <div style="display:grid; grid-template-columns:1fr 1fr; gap:15px; margin-bottom:15px;">
                <div class="form-group">
                    <label>Discount Type</label>
                    <select name="discount_type" id="discount_type" required onchange="toggleValueField()" style="width:100%; padding:10px; background:#1a1a1a; border:1px solid #333; color:#fff; border-radius:8px;">
                        <option value="PERCENTAGE">Percentage</option>
                        <option value="FIXED">Fixed Amount</option>
                        <option value="B1T1">Buy 1 Take 1</option>
                    </select>
                </div>
                <div class="form-group" id="valueGroup">
                    <label id="valueLabel">Discount Value</label>
                    <input type="number" step="0.01" name="discount_value" id="discount_value" style="width:100%; padding:10px; background:#1a1a1a; border:1px solid #333; color:#fff; border-radius:8px;">
                </div>
            </div>

            <div style="display:grid; grid-template-columns:1fr 1fr; gap:15px; margin-bottom:15px;">
                <div class="form-group">
                    <label>Start Date</label>
                    <input type="date" name="start_date" id="start_date" required style="width:100%; padding:10px; background:#1a1a1a; border:1px solid #333; color:#fff; border-radius:8px;">
                </div>
                <div class="form-group">
                    <label>End Date</label>
                    <input type="date" name="end_date" id="end_date" required style="width:100%; padding:10px; background:#1a1a1a; border:1px solid #333; color:#fff; border-radius:8px;">
                </div>
            </div>

            <div class="form-group" style="margin-bottom:15px;">
                <label>Target Products (Check to include)</label>
                <div style="margin-bottom: 8px; display: flex; gap: 10px;">
                    <input type="text" id="prodSearch" placeholder="Search products..." onkeyup="filterPromoProds()" style="padding: 6px; font-size: 0.8rem; background:#1a1a1a; border:1px solid #333; color:#fff; border-radius:4px; flex:1;">
                    <button type="button" class="btn btn-sm" onclick="toggleAllPromoProds(true)">All</button>
                    <button type="button" class="btn btn-sm" onclick="toggleAllPromoProds(false)">None</button>
                </div>
                <div class="product-checklist" id="prodList" style="max-height: 180px; overflow-y: auto; border: 1px solid #333; border-radius: 8px; padding: 10px; background: rgba(0,0,0,0.5);">
                    <?php if (isset($promoProducts)): ?>
                        <?php foreach ($promoProducts as $prod): 
                            $badges = [];
                            if ($prod['sales_last_14'] > 5) $badges[] = '<span class="ins-badge ins-fast">Fast-Moving</span>';
                            if ($prod['sales_last_14'] < 5 && $prod['total_stock'] > 0) $badges[] = '<span class="ins-badge ins-slow">Slow-Moving</span>';
                            
                            $oldAge = strtotime('-30 days');
                            $isOld = ($prod['total_stock'] > 0 && strtotime($prod['oldest_arrival']) < $oldAge);
                            if ($isOld) $badges[] = '<span class="ins-badge ins-old">Old Stock</span>';
                        ?>
                        <div class="promo-product-item" style="display:flex; align-items:center; gap:10px; padding:10px 0; border-bottom:1px solid #222;">
                            <input type="checkbox" name="products[]" value="<?= $prod['Product_ID'] ?>" id="p<?= $prod['Product_ID'] ?>" class="promo-prod-check">
                            <div style="flex:1;">
                                <label for="p<?= $prod['Product_ID'] ?>" style="font-size:0.85rem; color:#fff; cursor:pointer; display:block; font-weight:600;"><?= htmlspecialchars($prod['Brand'] . ' - ' . $prod['Product_Name']) ?></label>
                                <div style="display:flex; gap:8px; margin-top:4px; align-items:center;">
                                    <span style="font-size:0.7rem; color:#888; background:rgba(255,255,255,0.05); padding:2px 6px; border-radius:4px;">Stock: <?= $prod['total_stock'] ?></span>
                                    <div style="display:flex; gap:4px;">
                                        <?= implode('', $badges) ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <div class="form-group">
                <label style="display: flex; align-items: center; gap: 10px; cursor: pointer; color:#888; font-size:0.9rem;">
                    <input type="checkbox" name="is_active" id="promo_is_active" checked style="width: auto;">
                    Promotion is active
                </label>
            </div>

            <div style="display: flex; gap: 10px; margin-top: 20px;">
                <button type="button" class="btn" onclick="closePromoModal()" style="flex: 1; background: #333; color: #fff;">Cancel</button>
                <button type="submit" class="btn btn-primary" style="flex: 2;">Save Promotion</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<script src="functionality.js"></script>
<script>
// Promotion Management Functions
function openPromoModal(promo = null, checkedProds = []) {
    const modal = document.getElementById('promoModal');
    const form = document.getElementById('promoForm');
    const title = document.getElementById('promoModalTitle');
    
    form.reset();
    document.getElementById('promo_id').value = '';
    title.innerText = "Create Promotion";
    
    // Clear checkboxes
    document.querySelectorAll('.promo-prod-check').forEach(cb => cb.checked = false);

    if (promo) {
        title.innerText = "Edit Promotion";
        document.getElementById('promo_id').value = promo.Promo_ID;
        document.getElementById('promo_name').value = promo.Promo_Name;
        document.getElementById('discount_type').value = promo.Discount_Type;
        document.getElementById('discount_value').value = promo.Discount_Value;
        document.getElementById('start_date').value = promo.Start_Date;
        document.getElementById('end_date').value = promo.End_Date;
        document.getElementById('promo_is_active').checked = parseInt(promo.Is_Active);
        
        // Check linked products
        checkedProds.forEach(pid => {
            const cb = document.getElementById('p' + pid);
            if (cb) cb.checked = true;
        });
    }

    toggleValueField();
    modal.style.display = 'block';
}

function closePromoModal() {
    document.getElementById('promoModal').style.display = 'none';
}

function toggleValueField() {
    const type = document.getElementById('discount_type').value;
    const valueGroup = document.getElementById('valueGroup');
    const valueLabel = document.getElementById('valueLabel');
    const valueInput = document.getElementById('discount_value');

    if (type === 'B1T1') {
        valueGroup.style.opacity = '0.3';
        valueInput.disabled = true;
        valueInput.required = false;
        valueInput.value = '0';
    } else {
        valueGroup.style.opacity = '1';
        valueInput.disabled = false;
        valueInput.required = true;
        valueLabel.innerText = (type === 'PERCENTAGE') ? "Discount Percentage (%)" : "Fixed Discount Amount (₱)";
    }
}

function filterPromoProds() {
    const q = document.getElementById('prodSearch').value.toLowerCase();
    const items = document.querySelectorAll('.promo-product-item');
    items.forEach(item => {
        const text = item.innerText.toLowerCase();
        item.style.display = text.includes(q) ? 'flex' : 'none';
    });
}

function toggleAllPromoProds(checked) {
    document.querySelectorAll('.promo-prod-check').forEach(cb => {
        if (cb.parentElement.style.display !== 'none') {
            cb.checked = checked;
        }
    });
}

// Close modal when clicking outside
window.onclick = function(event) {
    const promoModal = document.getElementById('promoModal');
    const adjustModal = document.getElementById('adjustModal');
    const historyModal = document.getElementById('historyModal');
    
    if (event.target == promoModal) closePromoModal();
    if (event.target == adjustModal) closeAdjustModal();
    if (event.target == historyModal) closeHistoryModal();
}
</script>
</body>
</html>