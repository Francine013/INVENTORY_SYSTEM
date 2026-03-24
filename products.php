<?php
session_start();
if (!isset($_SESSION['User_id'])) {
    header("Location: login.php");
    exit;
}

require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

$User_id = $_SESSION['User_id'];
$Role = $_SESSION['Role'] ?? 'CASHIER';
$First_Name = $_SESSION['First_Name'] ?? '';

// Check if user has access to products
// ADMIN/OWNER: Manage. STAFF/CASHIER: View Only.
checkAccess(['ADMIN', 'INVENTORY_STAFF', 'CASHIER']);

// Prevent modifications by CASHIER
if($Role == 'CASHIER' && $_SERVER['REQUEST_METHOD'] == 'POST') {
    header("Location: products.php?error=Unauthorized action");
    exit;
}

// Handle success/error messages
$success_msg = $_GET['success'] ?? '';
$error_msg = $_GET['error'] ?? '';

// Filter parameters
$search = $_GET['search'] ?? '';
$category = $_GET['category'] ?? '';
$status = $_GET['status'] ?? 'ACTIVE';

$action = $_POST['action'] ?? $_GET['action'] ?? '';

// ========== ADD PRODUCT ==========
if ($action == 'add' && $_SERVER['REQUEST_METHOD'] == 'POST') {
    checkAccess(['ADMIN', 'INVENTORY_STAFF']); // Staff cannot add
    $product_name = trim($_POST['product_name']);
    $brand = trim($_POST['brand']);
    $category_id = $_POST['category_id'];
    $new_category = trim($_POST['new_category'] ?? '');
    $code_name = trim($_POST['code_name']);
    $cost_price = floatval($_POST['cost_price']);
    $selling_price = floatval($_POST['selling_price']);
    $sizes = $_POST['sizes'] ?? [];
    $new_sizes = $_POST['new_sizes'] ?? []; // Custom size values for 'new' entries
    $new_size_units = $_POST['new_size_units'] ?? []; // Custom size units for 'new' entries
    $colors = $_POST['colors'] ?? [];
    $new_colors = $_POST['new_colors'] ?? []; // NEW: per-variant custom color names
    $quantities = $_POST['quantities'] ?? [];

    // ========== AUTO-INSERT CATEGORY ==========
    if ($category_id === 'new' && !empty($new_category)) {
        try {
            $conn->prepare("INSERT IGNORE INTO category (Category_Name) VALUES (?)")->execute([$new_category]);
            $stmt = $conn->prepare("SELECT Category_ID FROM category WHERE Category_Name = ?");
            $stmt->execute([$new_category]);
            $category_id = $stmt->fetchColumn();
        }
        catch (PDOException $e) {
            header("Location: products.php?error=" . urlencode("Failed to add category: " . $e->getMessage()));
            exit;
        }
    }

    // ========== VALIDATION ==========
    $errors = [];

    // Validate cost price
    if ($cost_price <= 0) {
        $errors[] = "Cost price must be greater than 0";
    }

    // Validate selling price
    if ($selling_price <= 0) {
        $errors[] = "Selling price must be greater than 0";
    }

    // Validate selling price > cost price
    if ($selling_price <= $cost_price) {
        $errors[] = "Selling price (₱" . number_format($selling_price, 2) . ") must be greater than cost price (₱" . number_format($cost_price, 2) . ")";
    }

    // Validate variants
    if (empty($sizes) || empty($colors)) {
        $errors[] = "Please add at least one product variant";
    }

    // Validate all quantities > 0
    foreach ($quantities as $qi => $qty) {
        if (intval($qty) <= 0) {
            $errors[] = "Quantity for variant " . ($qi + 1) . " must be greater than 0.";
        }
    }

    // ========== IMAGE UPLOAD HANDLING ==========
    $image_path = null;

    // Check if an image URL was provided
    if (!empty($_POST['product_image_url'])) {
        $image_path = filter_var($_POST['product_image_url'], FILTER_SANITIZE_URL);
    }
    // Otherwise check for file upload
    elseif (isset($_FILES['product_image']) && $_FILES['product_image']['error'] == 0) {
        $allowed = ['jpg', 'jpeg', 'png', 'gif'];
        $filename = $_FILES['product_image']['name'];
        $file_ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $file_size = $_FILES['product_image']['size'];

        if (!in_array($file_ext, $allowed)) {
            $errors[] = "Invalid image format. Only JPG, JPEG, PNG, and GIF are allowed.";
        }
        if ($file_size > 5 * 1024 * 1024) { // 5MB limit
            $errors[] = "Image size exceeds 5MB limit.";
        }

        if (empty($errors)) {
            $new_filename = uniqid('prod_') . '.' . $file_ext;
            $upload_dir = 'uploads/products/';

            // Create directory if it doesn't exist
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0755, true);
            }

            $destination = $upload_dir . $new_filename;
            if (move_uploaded_file($_FILES['product_image']['tmp_name'], $destination)) {
                $image_path = $destination;
            }
            else {
                $errors[] = "Failed to upload image.";
            }
        }
    }

    // If there are validation errors, redirect back
    if (!empty($errors)) {
        $error_msg = implode(', ', $errors);
        header("Location: products.php?error=" . urlencode($error_msg));
        exit;
    }

    try {
        $conn->beginTransaction();

        // 1. INSERT PRODUCT
        $stmt = $conn->prepare("
            INSERT INTO products (Brand, Category_ID, Product_Name, Code_Name, Cost_Price, Selling_Price, Image_Path, Status)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'ACTIVE')
        ");
        $stmt->execute([$brand, $category_id, $product_name, $code_name, $cost_price, $selling_price, $image_path]);
        $product_id = $conn->lastInsertId();

        // 2. CREATE VARIANTS (for selected sizes and colors)
        $variant_count = 0;
        for ($i = 0; $i < count($sizes); $i++) {
            if (!empty($sizes[$i]) && !empty($colors[$i])) {
                $size_id = $sizes[$i];
                $new_size_val = trim($new_sizes[$i] ?? '');
                $new_size_unit = trim($new_size_units[$i] ?? 'US');

                // Auto-insert new size if needed
                if ($size_id === 'new' && !empty($new_size_val)) {
                    // Check if size+unit already exists
                    $chkSize = $conn->prepare("SELECT Size_ID FROM sizes WHERE Size = ? AND Size_Unit = ?");
                    $chkSize->execute([$new_size_val, $new_size_unit]);
                    $existingSize = $chkSize->fetchColumn();

                    if ($existingSize) {
                        // Use the existing one
                        $size_id = $existingSize;
                    }
                    else {
                        $conn->prepare("INSERT INTO sizes (Size, Size_Unit) VALUES (?, ?)")->execute([$new_size_val, $new_size_unit]);
                        $size_id = $conn->lastInsertId();
                    }
                }
                $color_id = $colors[$i];
                $new_color_name = trim($new_colors[$i] ?? '');

                // Auto-insert new color if needed
                if ($color_id === 'new' && !empty($new_color_name)) {
                    $conn->prepare("INSERT IGNORE INTO colors (Color_Name) VALUES (?)")->execute([$new_color_name]);
                    $stmtC = $conn->prepare("SELECT Color_ID FROM colors WHERE Color_Name = ?");
                    $stmtC->execute([$new_color_name]);
                    $color_id = $stmtC->fetchColumn();
                }

                $initial_quantity = isset($quantities[$i]) ? intval($quantities[$i]) : 0;

                // Validate quantity
                if ($initial_quantity < 0) {
                    $initial_quantity = 0;
                }

                // Get size and color names for SKU
                $stmt = $conn->prepare("SELECT Size FROM sizes WHERE Size_ID = ?");
                $stmt->execute([$size_id]);
                $size_data = $stmt->fetch(PDO::FETCH_ASSOC);

                $stmt = $conn->prepare("SELECT Color_Name FROM colors WHERE Color_ID = ?");
                $stmt->execute([$color_id]);
                $color_data = $stmt->fetch(PDO::FETCH_ASSOC);

                $size_name = $size_data['Size'];
                $color_name = $color_data['Color_Name'];

                // Generate SKU: BRAND-SIZE-COLOR (e.g., NIK-9-BLK)
                $brand_code = strtoupper(substr($brand, 0, 3));
                $size_code = $size_name;
                $color_code = strtoupper(substr($color_name, 0, 3));
                $sku = $brand_code . '-' . $size_code . '-' . $color_code;

                // Check if variant already exists
                $checkStmt = $conn->prepare("
                    SELECT Variant_ID FROM product_variants 
                    WHERE Product_ID = ? AND Size_ID = ? AND Color_ID = ?
                ");
                $checkStmt->execute([$product_id, $size_id, $color_id]);

                if (!$checkStmt->fetch()) {
                    // 3. INSERT VARIANT
                    $stmt = $conn->prepare("
                        INSERT INTO product_variants (Product_ID, Size_ID, Color_ID, SKU)
                        VALUES (?, ?, ?, ?)
                    ");
                    $stmt->execute([$product_id, $size_id, $color_id, $sku]);
                    $variant_id = $conn->lastInsertId();

                    // 4. CREATE INVENTORY RECORD (with initial quantity)
                    $stmt = $conn->prepare("
                        INSERT INTO inventory (Variant_ID, Quantity_In_Stock)
                        VALUES (?, ?)
                    ");
                    $stmt->execute([$variant_id, $initial_quantity]);

                    $variant_count++;
                }
            }
        }

        $conn->commit();

        if ($variant_count > 0) {
            header("Location: products.php?success=Product added! ($variant_count variants created)");
        }
        else {
            header("Location: products.php?success=Product added! (No variants created)");
        }
        exit;

    }
    catch (PDOException $e) {
        $conn->rollBack();
        header("Location: products.php?error=" . urlencode($e->getMessage()));
        exit;
    }
}

// ========== EDIT PRODUCT ==========
elseif ($action == 'edit' && $_SERVER['REQUEST_METHOD'] == 'POST') {
    checkAccess(['ADMIN', 'INVENTORY_STAFF']);
    $product_id = $_POST['product_id'];
    $product_name = trim($_POST['product_name']);
    $brand = trim($_POST['brand']);
    $category_id = $_POST['category_id'];
    $code_name = trim($_POST['code_name']);
    $cost_price = floatval($_POST['cost_price']);
    $selling_price = floatval($_POST['selling_price']);

    // ========== VALIDATION ==========
    $errors = [];

    if ($cost_price <= 0) {
        $errors[] = "Cost price must be greater than 0";
    }

    if ($selling_price <= 0) {
        $errors[] = "Selling price must be greater than 0";
    }

    if ($selling_price <= $cost_price) {
        $errors[] = "Selling price must be greater than cost price";
    }

    // ========== EDIT IMAGE UPLOAD HANDLING ==========
    $image_update_sql = "";
    $image_params = [];

    // Check if an image URL was provided
    if (!empty($_POST['edit_product_image_url'])) {
        $image_url = filter_var($_POST['edit_product_image_url'], FILTER_SANITIZE_URL);
        $image_update_sql = ", Image_Path = ?";
        $image_params[] = $image_url;
    }
    // Otherwise check for file upload
    elseif (isset($_FILES['edit_product_image']) && $_FILES['edit_product_image']['error'] == 0) {
        $allowed = ['jpg', 'jpeg', 'png', 'gif'];
        $filename = $_FILES['edit_product_image']['name'];
        $file_ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $file_size = $_FILES['edit_product_image']['size'];

        if (!in_array($file_ext, $allowed)) {
            $errors[] = "Invalid image format. Only JPG, JPEG, PNG, and GIF are allowed.";
        }
        if ($file_size > 5 * 1024 * 1024) { // 5MB limit
            $errors[] = "Image size exceeds 5MB limit.";
        }

        if (empty($errors)) {
            $new_filename = uniqid('prod_') . '.' . $file_ext;
            $upload_dir = 'uploads/products/';

            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0755, true);
            }

            $destination = $upload_dir . $new_filename;
            if (move_uploaded_file($_FILES['edit_product_image']['tmp_name'], $destination)) {
                $image_update_sql = ", Image_Path = ?";
                $image_params[] = $destination;
            }
            else {
                $errors[] = "Failed to upload image.";
            }
        }
    }

    if (!empty($errors)) {
        $error_msg = implode(', ', $errors);
        header("Location: products.php?error=" . urlencode($error_msg));
        exit;
    }

    try {
        $sql = "
            UPDATE products 
            SET Product_Name = ?, Brand = ?, Category_ID = ?, Code_Name = ?, 
                Cost_Price = ?, Selling_Price = ?
                $image_update_sql
            WHERE Product_ID = ?
        ";

        $params = array_merge([$product_name, $brand, $category_id, $code_name, $cost_price, $selling_price], $image_params, [$product_id]);

        $stmt = $conn->prepare($sql);
        $stmt->execute($params);

        header("Location: products.php?success=Product updated successfully!");
        exit;

    }
    catch (PDOException $e) {
        header("Location: products.php?error=" . urlencode($e->getMessage()));
        exit;
    }
}

// ========== CHANGE STATUS ==========
elseif ($action == 'change_status') {
    checkAccess(['ADMIN', 'INVENTORY_STAFF']);
    $product_id = $_GET['product_id'] ?? 0;
    $status = $_GET['status'] ?? 'ACTIVE';

    try {
        $stmt = $conn->prepare("UPDATE products SET Status = ? WHERE Product_ID = ?");
        $stmt->execute([$status, $product_id]);

        header("Location: products.php?success=Product status updated to $status!");
        exit;

    }
    catch (PDOException $e) {
        header("Location: products.php?error=" . urlencode($e->getMessage()));
        exit;
    }
}

// ========== DELETE PRODUCT ==========
elseif ($action == 'delete') {
    checkAccess(['ADMIN', 'INVENTORY_STAFF']);
    $product_id = $_GET['product_id'] ?? 0;

    try {
        $conn->beginTransaction();

        // Get all variant IDs for this product
        $stmt = $conn->prepare("SELECT Variant_ID FROM product_variants WHERE Product_ID = ?");
        $stmt->execute([$product_id]);
        $variants = $stmt->fetchAll(PDO::FETCH_COLUMN);

        // Delete inventory records
        if (count($variants) > 0) {
            $placeholders = implode(',', array_fill(0, count($variants), '?'));
            $stmt = $conn->prepare("DELETE FROM inventory WHERE Variant_ID IN ($placeholders)");
            $stmt->execute($variants);
        }

        // Delete variants
        $stmt = $conn->prepare("DELETE FROM product_variants WHERE Product_ID = ?");
        $stmt->execute([$product_id]);

        // Delete product
        $stmt = $conn->prepare("DELETE FROM products WHERE Product_ID = ?");
        $stmt->execute([$product_id]);

        $conn->commit();
        header("Location: products.php?success=Product deleted successfully!");
        exit;

    }
    catch (PDOException $e) {
        $conn->rollBack();
        header("Location: products.php?error=" . urlencode($e->getMessage()));
        exit;
    }
}

// ========== GET PRODUCT (for edit modal) ==========
elseif ($action == 'get_product') {
    $product_id = $_GET['product_id'] ?? 0;

    try {
        $stmt = $conn->prepare("SELECT * FROM products WHERE Product_ID = ?");
        $stmt->execute([$product_id]);
        $product = $stmt->fetch(PDO::FETCH_ASSOC);

        header('Content-Type: application/json');
        echo json_encode($product);
        exit;

    }
    catch (PDOException $e) {
        header('Content-Type: application/json');
        echo json_encode(['error' => $e->getMessage()]);
        exit;
    }
}

// ========== GET VARIANTS (for view modal) ==========
elseif ($action == 'get_variants') {
    $product_id = $_GET['product_id'] ?? 0;

    try {
        $stmt = $conn->prepare("
            SELECT 
                pv.Variant_ID,
                pv.SKU,
                s.Size,
                s.Size_Unit,
                c.Color_Name,
                COALESCE(i.Quantity_In_Stock, 0) as Stock
            FROM product_variants pv
            INNER JOIN sizes s ON pv.Size_ID = s.Size_ID
            INNER JOIN colors c ON pv.Color_ID = c.Color_ID
            LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
            WHERE pv.Product_ID = ?
            ORDER BY s.Size, c.Color_Name
        ");
        $stmt->execute([$product_id]);
        $variants = $stmt->fetchAll(PDO::FETCH_ASSOC);

        header('Content-Type: application/json');
        echo json_encode($variants);
        exit;

    }
    catch (PDOException $e) {
        header('Content-Type: application/json');
        echo json_encode(['error' => $e->getMessage()]);
        exit;
    }
}

// ========== DISPLAY PRODUCTS PAGE ==========
// Build query
$whereConditions = [];
$params = [];

if ($status) {
    $whereConditions[] = "p.Status = :status";
    $params[':status'] = $status;
}

if ($search) {
    $whereConditions[] = "(p.Product_Name LIKE :search OR p.Brand LIKE :search OR p.Code_Name LIKE :search)";
    $params[':search'] = "%$search%";
}

if ($category) {
    $whereConditions[] = "p.Category_ID = :category";
    $params[':category'] = $category;
}

$whereSQL = count($whereConditions) > 0 ? "WHERE " . implode(" AND ", $whereConditions) : "";

// Get products data
try {
    $sql = "
        SELECT 
            p.*,
            c.Category_Name,
            COUNT(DISTINCT pv.Variant_ID) as Variant_Count,
            COALESCE(SUM(i.Quantity_In_Stock), 0) as Total_Stock
        FROM products p
        INNER JOIN category c ON p.Category_ID = c.Category_ID
        LEFT JOIN product_variants pv ON p.Product_ID = pv.Product_ID
        LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
        $whereSQL
        GROUP BY p.Product_ID
        ORDER BY p.Product_Name
    ";

    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $products = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get categories for filter and add form
    $categories = $conn->query("SELECT * FROM category ORDER BY Category_Name")->fetchAll(PDO::FETCH_ASSOC);

    // Get sizes and colors for variant management — sizes sorted numerically ascending, colors alphabetically
    $sizes = $conn->query("SELECT * FROM sizes ORDER BY CAST(Size AS DECIMAL(5,2)) ASC, Size_Unit ASC")->fetchAll(PDO::FETCH_ASSOC);
    $colors = $conn->query("SELECT * FROM colors ORDER BY Color_Name ASC")->fetchAll(PDO::FETCH_ASSOC);

    // Get stats
    $totalProducts = $conn->query("SELECT COUNT(*) FROM products WHERE Status = 'ACTIVE'")->fetchColumn();
    $activeProducts = $conn->query("SELECT COUNT(*) FROM products WHERE Status = 'ACTIVE'")->fetchColumn();
    $inactiveProducts = $conn->query("SELECT COUNT(*) FROM products WHERE Status = 'INACTIVE'")->fetchColumn();
    $totalVariants = $conn->query("
        SELECT COUNT(*) 
        FROM product_variants pv
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        WHERE p.Status = 'ACTIVE'
    ")->fetchColumn();


}
catch (PDOException $e) {
    $products = [];
    $categories = [];
    $sizes = [];
    $colors = [];
    $error_msg = $e->getMessage();
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Products - Kicks on the South</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<link rel="stylesheet" href="style.css">
</head>
<body>

<?php include 'includes/sidebar.php'; ?>

<div class="main-content">
    <!-- Page Header -->
      <div class="page-header">
    <p class="date"><?php echo date('l, F j, Y'); ?></p>
    <h1 class="page-title">Products Management  </h1>
    <div class="user-header-info">
        <span class="user-name"><?php echo htmlspecialchars($First_Name . ' ' . $Last_Name); ?></span>
        <span class="role-badge <?php echo strtolower($Role); ?>"><?php echo $Role; ?></span>
    </div>
    </div>

    <!-- Success/Error Messages -->
    <?php if ($success_msg): ?>
    <div class="alert alert-success">
        <i class="fas fa-check-circle"></i> <?php echo htmlspecialchars($success_msg); ?>
    </div>
    <?php
endif; ?>
    
    <?php if ($error_msg): ?>
    <div class="alert alert-error">
        <i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error_msg); ?>
    </div>
    <?php
endif; ?>

    <!-- Stats -->
    <div class="stats-grid">
        <div class="stat-box total">
            <h3>Total Products</h3>
            <div class="number"><?php echo $totalProducts; ?></div>
        </div>
        <div class="stat-box active">
            <h3>Active Products</h3>
            <div class="number"><?php echo $activeProducts; ?></div>
        </div>
        <div class="stat-box inactive">
            <h3>Inactive Products</h3>
            <div class="number"><?php echo $inactiveProducts; ?></div>
        </div>
        <div class="stat-box variants">
            <h3>Total Variants</h3>
            <div class="number"><?php echo $totalVariants; ?></div>
        </div>
    </div>

    <!-- Filter Tabs -->
    <div class="filter-tabs">
                <button class="filter-tab <?php echo $status == '' ? 'active' : ''; ?>" 
                onclick="window.location.href='products.php?status='">
            All
        </button>
        <button class="filter-tab <?php echo $status == 'ACTIVE' ? 'active' : ''; ?>" 
                onclick="window.location.href='products.php?status=ACTIVE'">
            Active
        </button>
        <button class="filter-tab <?php echo $status == 'INACTIVE' ? 'active' : ''; ?>" 
                onclick="window.location.href='products.php?status=INACTIVE'">
            Inactive
        </button>
        <button class="filter-tab <?php echo $status == 'DISCONTINUED' ? 'active' : ''; ?>" 
                onclick="window.location.href='products.php?status=DISCONTINUED'">
            Discontinued
        </button>
    </div>

    <!-- Filters -->
    <form method="GET" action="products.php">
         <input type="hidden" name="status" value="<?php echo htmlspecialchars($status); ?>">
    <div class="filters">
        <div class="filter-group">
            <label>Search</label>
            <input type="text" name="search" placeholder="Product name, brand, code..." 
                   value="<?php echo htmlspecialchars($search); ?>">
        </div>
        <div class="filter-group">
            <label>Category</label>
            <select name="category">
                <option value="">All Categories</option>
                <?php foreach ($categories as $cat): ?>
                <option value="<?php echo $cat['Category_ID']; ?>" 
                        <?php echo $category == $cat['Category_ID'] ? 'selected' : ''; ?>>
                    <?php echo htmlspecialchars($cat['Category_Name']); ?>
                </option>
                <?php
endforeach; ?>
            </select>
            </div>
            <div class="filter-group" style="display: flex; align-items: flex-end;">

            </div>
                    <?php if ($Role == 'ADMIN' || $Role == 'INVENTORY_STAFF'): ?>
        <div>
            <a href="#" onclick="openAddModal(); return false;" class="btn btn-primary">
                <i class="fas fa-plus-circle"></i> Add Product
            </a>
        </div>
        <?php
endif; ?>
        </div>
    </form>

    <!-- Products Table -->
    <div class="card">
        <?php if (count($products) > 0): ?>
        <div style="overflow-x: auto;">
            <table>
                <thead>
                    <tr>
                        <th>Image</th>
                        <th>Code</th>
                        <th>Product Name</th>
                        <th>Brand</th>
                        <th>Category</th>
                        <th>Cost Price</th>
                        <th>Selling Price</th>
                        <th>Variants</th>

                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($products as $product): ?>
                    <tr>
                        <td>
                            <?php
        $img = $product['Image_Path'];
        $is_url = filter_var($img, FILTER_VALIDATE_URL) !== false;
        if (!empty($img) && ($is_url || file_exists($img))):
?>
                                <img src="<?php echo htmlspecialchars($img); ?>" alt="Product" style="width: 50px; height: 50px; object-fit: cover; border-radius: 5px;">
                            <?php
        else: ?>
                                <div style="width: 50px; height: 50px; background: #eee; border-radius: 5px; display: flex; align-items: center; justify-content: center; color: #aaa;">
                                    <i class="fas fa-image"></i>
                                </div>
                            <?php
        endif; ?>
                        </td>
                        <td><strong><?php echo htmlspecialchars($product['Code_Name']); ?></strong></td>
                        <td><?php echo htmlspecialchars($product['Product_Name']); ?></td>
                        <td><?php echo htmlspecialchars($product['Brand']); ?></td>
                        <td><?php echo htmlspecialchars($product['Category_Name']); ?></td>
                        <td>₱<?php echo number_format($product['Cost_Price'], 2); ?></td>
                        <td>₱<?php echo number_format($product['Selling_Price'], 2); ?></td>
                        <td><?php echo $product['Variant_Count']; ?></td>
                        <td>
                            <?php
        $statusClass = 'status-' . strtolower($product['Status']);
        echo '<span class="status-badge ' . $statusClass . '">' . $product['Status'] . '</span>';
?>
                        </td>
                        <td>
                            <div class="action-btns">
                                <button class="btn btn-sm btn-secondary" 
                                        onclick="viewVariants(<?php echo $product['Product_ID']; ?>)">
                                    <i class="fas fa-list"></i>
                                </button>
                                
                                <?php if ($Role == 'ADMIN' || $Role == 'INVENTORY_STAFF'): ?>
                                <button class="btn btn-sm btn-info" 
                                        onclick="editProduct(<?php echo $product['Product_ID']; ?>)">
                                    <i class="fas fa-edit"></i>
                                </button>
                                <?php if ($product['Status'] == 'ACTIVE'): ?>
                                <button class="btn btn-sm btn-danger" 
                                        onclick="deactivateProduct(<?php echo $product['Product_ID']; ?>)">
                                    <i class="fas fa-times"></i>
                                </button>
                                <?php
            else: ?>
                                <button class="btn btn-sm btn-primary" 
                                        onclick="activateProduct(<?php echo $product['Product_ID']; ?>)">
                                    <i class="fas fa-check"></i>
                                </button>
                                <?php
            endif; ?>
                                <?php
        endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php
    endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
else: ?>
        <div class="empty-state">
            <i class="fas fa-box-open"></i>
            <h3>No products found</h3>
            <p>Try adjusting your filters or add a new product.</p>
        </div>
        <?php
endif; ?>
    </div>
</div>

<!-- Add Product Modal -->
<div id="addModal" class="modal">
    <div class="modal-content" style="max-width: 700px;">
        <div class="modal-header">
            <h2>Add New Product</h2>
            <span class="close" onclick="closeAddModal()">&times;</span>
        </div>
        <form id="addForm" method="POST" action="products.php" enctype="multipart/form-data" onsubmit="return validateForm()">
            <input type="hidden" name="action" value="add">
            
            <div class="form-row">
                <div class="form-group">
                    <label>Product Name *</label>
                    <input type="text" name="product_name" required>
                </div>
                <div class="form-group">
                    <label>Product Image</label>
                    <div style="display: flex; gap: 10px;">
                        <input type="file" name="product_image" accept="image/png, image/jpeg, image/jpg, image/gif" style="flex: 1;">
                        <input type="url" name="product_image_url" placeholder="OR paste image URL here" style="flex: 1;">
                    </div>
                </div>
            </div>
            
            <div class="form-row">
                <div class="form-group">
                    <label>Brand *</label>
                    <input type="text" name="brand" required>
                </div>
                <div class="form-group">
                    <label>Category *</label>
                    <select name="category_id" id="category_select" required onchange="toggleNewCategory(this, 'new_category_wrap')">
                        <option value="">Select Category</option>
                        <?php foreach ($categories as $cat): ?>
                        <option value="<?php echo $cat['Category_ID']; ?>">
                            <?php echo htmlspecialchars($cat['Category_Name']); ?>
                        </option>
                        <?php
endforeach; ?>
                                <option value="new">-- Add New Category --</option>
                    </select>
                    <div id="new_category_wrap" style="display:none; margin-top:6px;">
                        <input type="text" name="new_category" id="new_category" placeholder="Type new category name">
                    </div>
                </div>
            </div>
            
            <div class="form-group">
                <label>Code Name *</label>
                <input type="text" name="code_name" placeholder="e.g., NK-AF1-L" required>
            </div>
            
            <div class="form-row">
                <div class="form-group">
                    <label>Cost Price * (₱)</label>
                    <input type="number" name="cost_price" id="cost_price" step="0.01" min="0.01" required>
                    <small id="cost_price_error" style="color: red; display: none;">Must be greater than 0</small>
                </div>
                <div class="form-group">
                    <label>Selling Price * (₱)</label>
                    <input type="number" name="selling_price" id="selling_price" step="0.01" min="0.01" required>
                    <small id="selling_price_error" style="color: red; display: none;">Must be greater than cost price</small>
                </div>
            </div>
            
            <div id="profit_display" style="padding: 10px; background: #f0f9ff; border-radius: 5px; margin-bottom: 15px; display: none;">
                <strong>Profit:</strong> <span id="profit_amount" style="color: #27ae60;">₱0.00</span>
                <span id="profit_percent" style="color: #7f8c8d;">(0%)</span>
            </div>
            
            <div class="form-group">
                <label>Product Variants *</label>
                <div id="variantsList">
                    <div class="variant-item" style="display: grid; grid-template-columns: 1fr 1fr 100px 50px; gap: 10px; margin-bottom: 10px; padding: 10px; background: #f8f9fa; border-radius: 5px;">
                        <div>
                            <select name="sizes[]" required onchange="toggleNewSize(this)">
                                <option value="">Select Size</option>
                                <?php foreach ($sizes as $size): ?>
                                <option value="<?php echo $size['Size_ID']; ?>">
                                    <?php echo htmlspecialchars($size['Size'] . ' ' . $size['Size_Unit']); ?>
                                </option>
                                <?php
endforeach; ?>
                                <option value="new">-- Add New Size --</option>
                            </select>
                            <div class="new_size_wrap" style="display:none; margin-top:5px; gap:5px;">
                                <input type="text" name="new_sizes[]" placeholder="Size (e.g. 10.5)" style="flex:1;">
                                <select name="new_size_units[]" style="width:70px;">
                                    <option value="US">US</option>
                                    <option value="EU">EU</option>
                                </select>
                            </div>
                        </div>
                        <div>
                            <select name="colors[]" onchange="toggleNewColor(this)">
                                <option value="">Select Color</option>
                                <?php foreach ($colors as $color): ?>
                                <option value="<?php echo $color['Color_ID']; ?>">
                                    <?php echo htmlspecialchars($color['Color_Name']); ?>
                                </option>
                                <?php
endforeach; ?>
                                <option value="new">-- Add New Color --</option>
                            </select>
                            <input type="text" name="new_colors[]" placeholder="Type new color name" style="display:none; margin-top:5px;">
                        </div>
                        <input type="number" name="quantities[]" min="1" value="1" placeholder="Qty" required>
                        <button type="button" class="btn btn-sm btn-danger" onclick="removeVariant(this)">
                            <i class="fas fa-times"></i>
                        </button>
                    </div>
                </div>
                <button type="button" class="btn btn-secondary" onclick="addVariant()">
                    <i class="fas fa-plus"></i> Add More Variants
                </button>
            </div>
            
            <button type="submit" class="btn btn-primary" style="width: 100%; margin-top: 10px;">
                <i class="fas fa-save"></i> Save Product & Variants
            </button>
        </form>
    </div>
</div>

<!-- Edit Product Modal -->
<div id="editModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2>Edit Product</h2>
            <span class="close" onclick="closeEditModal()">&times;</span>
        </div>
        <form id="editForm" method="POST" action="products.php" enctype="multipart/form-data" onsubmit="return validateEditForm()">
            <input type="hidden" name="action" value="edit">
            <input type="hidden" name="product_id" id="edit_product_id">
            
            <div class="form-row">
                <div class="form-group">
                    <label>Product Name *</label>
                    <input type="text" name="product_name" id="edit_product_name" required>
                </div>
                <div class="form-group">
                    <label>Update Image</label>
                    <div style="display: flex; gap: 10px; margin-bottom: 5px;">
                        <input type="file" name="edit_product_image" accept="image/png, image/jpeg, image/jpg, image/gif" style="flex: 1;">
                        <input type="url" name="edit_product_image_url" placeholder="OR paste image URL here" style="flex: 1;">
                    </div>
                    <small style="color: #7f8c8d;">Leave empty to keep current image</small>
                </div>
            </div>
            
            <div class="form-row">
                <div class="form-group">
                    <label>Brand *</label>
                    <input type="text" name="brand" id="edit_brand" required>
                </div>
                <div class="form-group">
                    <label>Category *</label>
                    <select name="category_id" id="edit_category_id" required>
                        <option value="">Select Category</option>
                        <?php foreach ($categories as $cat): ?>
                        <option value="<?php echo $cat['Category_ID']; ?>">
                            <?php echo htmlspecialchars($cat['Category_Name']); ?>
                        </option>
                        <?php
endforeach; ?>
                    </select>
                </div>
            </div>
            
            <div class="form-group">
                <label>Code Name *</label>
                <input type="text" name="code_name" id="edit_code_name" required>
            </div>
            
            <div class="form-row">
                <div class="form-group">
                    <label>Cost Price * (₱)</label>
                    <input type="number" name="cost_price" id="edit_cost_price" step="0.01" min="0.01" required>
                </div>
                <div class="form-group">
                    <label>Selling Price * (₱)</label>
                    <input type="number" name="selling_price" id="edit_selling_price" step="0.01" min="0.01" required>
                </div>
            </div>
            
            <div id="edit_profit_display" style="padding: 10px; background: #f0f9ff; border-radius: 5px; margin-bottom: 15px;">
                <strong>Profit:</strong> <span id="edit_profit_amount" style="color: #27ae60;">₱0.00</span>
                <span id="edit_profit_percent" style="color: #7f8c8d;">(0%)</span>
            </div>
            
            <button type="submit" class="btn btn-primary" style="width: 100%; margin-top: 10px;">
                <i class="fas fa-save"></i> Update Product
            </button>
        </form>
    </div>
</div>

<!-- View Variants Modal -->
<div id="variantsModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2>Product Variants</h2>
            <span class="close" onclick="closeVariantsModal()">&times;</span>
        </div>
        <div id="variantsContent">
            <!-- Will be loaded via JavaScript -->
        </div>
    </div>
</div>

<script src="functionality.js?v=2.0"></script>
<script>
// Live search for products
const productSearch = document.querySelector('input[name="search"]');
const categorySelect = document.querySelector('select[name="category"]');
let productSearchTimer;

productSearch.addEventListener('input', function() {
    clearTimeout(productSearchTimer);
    productSearchTimer = setTimeout(function() {
        document.querySelector('form[action="products.php"]').submit();
    }, 400);
});

categorySelect.addEventListener('change', function() {
    document.querySelector('form[action="products.php"]').submit();
});

// ===== Auto-insert helpers =====
function toggleNewCategory(sel, wrapId) {
    const wrap = document.getElementById(wrapId);
    const inp  = wrap.querySelector('input');
    if (sel.value === 'new') {
        wrap.style.display = 'block';
        inp.required = true;
    } else {
        wrap.style.display = 'none';
        inp.required = false;
        inp.value = '';
    }
}

function toggleNewColor(sel) {
    const inp = sel.parentElement.querySelector('input[name="new_colors[]"]');
    if (sel.value === 'new') {
        inp.style.display = 'block';
        inp.required = true;
    } else {
        inp.style.display = 'none';
        inp.required = false;
        inp.value = '';
    }
}
function toggleNewSize(sel) {
    const wrap = sel.parentElement.querySelector('.new_size_wrap');
    const sizeInp = wrap.querySelector('input[name="new_sizes[]"]');
    if (sel.value === 'new') {
        wrap.style.display = 'flex';
        sizeInp.required = true;
    } else {
        wrap.style.display = 'none';
        sizeInp.required = false;
        sizeInp.value = '';
    }
}
</script>
</body>
</html>