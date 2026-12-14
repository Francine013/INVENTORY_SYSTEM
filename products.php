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

// Check if user has access to products
if($Role != 'INVENTORY_STAFF' && $Role != 'ADMIN' && $Role != 'OWNER') {
    header("Location: dashboard.php");
    exit;
}

// Handle success/error messages
$success_msg = $_GET['success'] ?? '';
$error_msg = $_GET['error'] ?? '';

// Filter parameters
$search = $_GET['search'] ?? '';
$category = $_GET['category'] ?? '';
$status = $_GET['status'] ?? 'ACTIVE';

// Build query
$whereConditions = [];
$params = [];

if($status) {
    $whereConditions[] = "p.Status = :status";
    $params[':status'] = $status;
}

if($search) {
    $whereConditions[] = "(p.Product_Name LIKE :search OR p.Brand LIKE :search OR p.Code_Name LIKE :search)";
    $params[':search'] = "%$search%";
}

if($category) {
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
    
    // Get sizes and colors for variant management
    $sizes = $conn->query("SELECT * FROM sizes ORDER BY Size")->fetchAll(PDO::FETCH_ASSOC);
    $colors = $conn->query("SELECT * FROM colors ORDER BY Color_Name")->fetchAll(PDO::FETCH_ASSOC);
    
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
    
} catch(PDOException $e) {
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
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="jakarta-sans.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<style>
body, button, input, select, textarea, table, th, td {
    font-family: 'Jakarta Sans', sans-serif;
}
.page-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 25px;
}
.page-header h1 {
    margin: 0;
    color: #2c3e50;
    font-size: 1.8em;
}
.btn {
    padding: 10px 20px;
    border: none;
    border-radius: 5px;
    cursor: pointer;
    text-decoration: none;
    display: inline-block;
    font-size: 14px;
    transition: all 0.3s;
}
.btn-primary {
    background: #1abc9c;
    color: white;
}
.btn-primary:hover {
    background: #16a085;
}
.btn-secondary {
    background: #3498db;
    color: white;
}
.btn-secondary:hover {
    background: #2980b9;
}
.card {
    background: #fff;
    padding: 20px;
    border-radius: 10px;
    margin-bottom: 15px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.1);
}
.stats-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 15px;
    margin-bottom: 20px;
}
.stat-box {
    padding: 20px;
    border-radius: 10px;
    color: white;
    text-align: center;
}
.stat-box.total {background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);}
.stat-box.active {background: linear-gradient(135deg, #43e97b 0%, #38f9d7 100%);}
.stat-box.inactive {background: linear-gradient(135deg, #95a5a6 0%, #7f8c8d 100%);}
.stat-box.variants {background: linear-gradient(135deg, #f093fb 0%, #f5576c 100%);}
.stat-box h3 {margin: 0 0 10px 0; font-size: 1em; opacity: 0.9;}
.stat-box .number {font-size: 2em; font-weight: bold;}
.filters {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    margin-bottom: 20px;
    padding: 15px;
    background: #f8f9fa;
    border-radius: 8px;
}
.filter-group {
    flex: 1;
    min-width: 200px;
}
.filter-group label {
    display: block;
    margin-bottom: 5px;
    font-weight: bold;
    color: #2c3e50;
}
.filter-group input,
.filter-group select {
    width: 100%;
    padding: 8px;
    border: 1px solid #ddd;
    border-radius: 5px;
}
.filter-tabs {
    display: flex;
    gap: 5px;
    margin-bottom: 15px;
}
.filter-tab {
    padding: 10px 20px;
    background: #ecf0f1;
    border: none;
    border-radius: 5px;
    cursor: pointer;
    transition: all 0.3s;
}
.filter-tab.active {
    background: #1abc9c;
    color: white;
    font-weight: bold;
}
table {
    width: 100%;
    border-collapse: collapse;
}
thead {
    background: #34495e;
    color: white;
}
th {
    padding: 12px;
    text-align: left;
    font-weight: 600;
    font-size: 0.9em;
}
tbody tr {
    border-bottom: 1px solid #dee2e6;
    transition: background 0.2s;
}
tbody tr:hover { background: transparent; }
td {
    padding: 12px;
    font-size: 0.9em;
}
.status-badge {
    padding: 5px 10px;
    border-radius: 20px;
    font-weight: bold;
    font-size: 0.85em;
}
.status-active {
    background: #d4edda;
    color: #155724;
}
.status-inactive {
    background: #f8d7da;
    color: #721c24;
}
.status-discontinued {
    background: #e2e3e5;
    color: #383d41;
}
.action-btns {
    display: flex;
    gap: 5px;
}
.btn-sm {
    padding: 5px 10px;
    font-size: 12px;
}
.btn-info {
    background: #3498db;
    color: white;
}
.btn-info:hover {
    background: #2980b9;
}
.btn-warning {
    background: #f39c12;
    color: white;
}
.btn-warning:hover {
    background: #e67e22;
}
.btn-danger {
    background: #e74c3c;
    color: white;
}
.btn-danger:hover {
    background: #c0392b;
}
.empty-state {
    text-align: center;
    padding: 40px;
    color: #95a5a6;
}
.empty-state i {
    font-size: 4em;
    margin-bottom: 15px;
}
.alert {
    padding: 15px;
    margin-bottom: 20px;
    border-radius: 5px;
}
.alert-success {
    background: #d4edda;
    color: #155724;
    border: 1px solid #28a745;
}
.alert-error {
    background: #f8d7da;
    color: #721c24;
    border: 1px solid #dc3545;
}

/* Modal Styles */
.modal {
    display: none;
    position: fixed;
    z-index: 1000;
    left: 0;
    top: 0;
    width: 100%;
    height: 100%;
    background: rgba(0,0,0,0.5);
    overflow-y: auto;
}
.modal-content {
    background: white;
    margin: 3% auto;
    padding: 30px;
    border-radius: 10px;
    width: 90%;
    max-width: 600px;
}
.modal-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 20px;
}
.modal-header h2 {
    margin: 0;
    color: #2c3e50;
}
.close {
    font-size: 28px;
    font-weight: bold;
    cursor: pointer;
    color: #95a5a6;
}
.close:hover {
    color: #2c3e50;
}
.form-group {
    margin-bottom: 15px;
}
.form-group label {
    display: block;
    margin-bottom: 5px;
    font-weight: bold;
    color: #2c3e50;
}
.form-group input,
.form-group select,
.form-group textarea {
    width: 100%;
    padding: 10px;
    border: 1px solid #ddd;
    border-radius: 5px;
    box-sizing: border-box;
}
.form-row {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 15px;
}
.variant-item {
    display: flex;
    gap: 10px;
    margin-bottom: 10px;
    padding: 10px;
    background: #f8f9fa;
    border-radius: 5px;
    align-items: center;
}
.variant-item select {
    flex: 1;
    padding: 8px;
    border: 1px solid #ddd;
    border-radius: 5px;
}
.variant-item .btn-danger {
    padding: 8px 12px;
}
</style>
</head>
<body>

<?php include 'includes/sidebar.php'; ?>

<div class="main-content">
    <div class="page-header">
        <div>
            <h1><i class="fas fa-box"></i> Products Management</h1>
        </div>
        <div>
            <a href="#" onclick="openAddModal(); return false;" class="btn btn-primary">
                <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M440-440H200v-80h240v-240h80v240h240v80H520v240h-80v-240Z"/></svg> Add Product
            </a>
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
        <button class="filter-tab <?php echo $status == '' ? 'active' : ''; ?>" 
                onclick="window.location.href='products.php?status='">
            All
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

    <!-- Products Table -->
    <div class="card">
        <?php if(count($products) > 0): ?>
        <div style="overflow-x: auto;">
            <table>
                <thead>
                    <tr>
                        <th>Code</th>
                        <th>Product Name</th>
                        <th>Brand</th>
                        <th>Category</th>
                        <th>Cost Price</th>
                        <th>Selling Price</th>
                        <th>Profit</th>
                        <th>Variants</th>
                        <th>Total Stock</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach($products as $product): ?>
                    <?php 
                        $profit = $product['Selling_Price'] - $product['Cost_Price'];
                        $profitPercent = ($product['Cost_Price'] > 0) ? ($profit / $product['Cost_Price']) * 100 : 0;
                    ?>
                    <tr>
                        <td><strong><?php echo htmlspecialchars($product['Code_Name']); ?></strong></td>
                        <td><?php echo htmlspecialchars($product['Product_Name']); ?></td>
                        <td><?php echo htmlspecialchars($product['Brand']); ?></td>
                        <td><?php echo htmlspecialchars($product['Category_Name']); ?></td>
                        <td>₱<?php echo number_format($product['Cost_Price'], 2); ?></td>
                        <td>₱<?php echo number_format($product['Selling_Price'], 2); ?></td>
                        <td>
                            ₱<?php echo number_format($profit, 2); ?>
                            <small style="color: #27ae60;">(<?php echo number_format($profitPercent, 1); ?>%)</small>
                        </td>
                        <td><?php echo $product['Variant_Count']; ?></td>
                        <td><strong><?php echo $product['Total_Stock']; ?></strong></td>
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
                                    <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M607.5-372.5Q660-425 660-500t-52.5-127.5Q555-680 480-680t-127.5 52.5Q300-575 300-500t52.5 127.5Q405-320 480-320t127.5-52.5Zm-204-51Q372-455 372-500t31.5-76.5Q435-608 480-608t76.5 31.5Q588-545 588-500t-31.5 76.5Q525-392 480-392t-76.5-31.5ZM214-281.5Q94-363 40-500q54-137 174-218.5T480-800q146 0 266 81.5T920-500q-54 137-174 218.5T480-200q-146 0-266-81.5ZM480-500Zm207.5 160.5Q782-399 832-500q-50-101-144.5-160.5T480-720q-113 0-207.5 59.5T128-500q50 101 144.5 160.5T480-280q113 0 207.5-59.5Z"/></svg>
                                </button>
                                <button class="btn btn-sm btn-info" 
                                        onclick="editProduct(<?php echo $product['Product_ID']; ?>)">
                                    <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M200-200h57l391-391-57-57-391 391v57Zm-80 80v-170l528-527q12-11 26.5-17t30.5-6q16 0 31 6t26 18l55 56q12 11 17.5 26t5.5 30q0 16-5.5 30.5T817-647L290-120H120Zm640-584-56-56 56 56Zm-141 85-28-29 57 57-29-28Z"/></svg>
                                </button>
                                <?php if($product['Status'] == 'ACTIVE'): ?>
                                <button class="btn btn-sm btn-danger" 
                                        onclick="deactivateProduct(<?php echo $product['Product_ID']; ?>)">
                                    <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M791-55 686-160H160v-112q0-34 17.5-62.5T224-378q45-23 91.5-37t94.5-21L55-791l57-57 736 736-57 57ZM240-240h366L486-360h-6q-56 0-111 13.5T260-306q-9 5-14.5 14t-5.5 20v32Zm496-138q29 14 46 42.5t18 61.5L666-408q18 7 35.5 14t34.5 16ZM568-506l-59-59q23-9 37-29.5t14-45.5q0-33-23.5-56.5T480-720q-25 0-45.5 14T405-669l-59-59q23-34 58-53t76-19q66 0 113 47t47 113q0 41-19 76t-53 58Zm38 266H240h366ZM457-617Z"/></svg>
                                </button>
                                <?php else: ?>
                                <button class="btn btn-sm btn-primary" 
                                        onclick="activateProduct(<?php echo $product['Product_ID']; ?>)">
                                    <i class="fas fa-check"></i>
                                </button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php else: ?>
        <div class="empty-state">
            <i class="fas fa-box-open"></i>
            <h3>No products found</h3>
            <p>Try adjusting your filters or add a new product.</p>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- Add Product Modal -->
<div id="addModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2>Add New Product</h2>
            <span class="close" onclick="closeAddModal()">&times;</span>
        </div>
        <form id="addForm" method="POST" action="add_product.php">
            <div class="form-group">
                <label>Product Name *</label>
                <input type="text" name="product_name" required>
            </div>
            
            <div class="form-row">
                <div class="form-group">
                    <label>Brand *</label>
                    <input type="text" name="brand" required>
                </div>
                <div class="form-group">
                    <label>Category *</label>
                    <select name="category_id" required>
                        <option value="">Select Category</option>
                        <?php foreach($categories as $cat): ?>
                        <option value="<?php echo $cat['Category_ID']; ?>">
                            <?php echo htmlspecialchars($cat['Category_Name']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            
            <div class="form-group">
                <label>Code Name *</label>
                <input type="text" name="code_name" placeholder="e.g., NK-AF1-L" required>
            </div>
            
            <div class="form-row">
                <div class="form-group">
                    <label>Cost Price *</label>
                    <input type="number" name="cost_price" step="0.01" min="0" required>
                </div>
                <div class="form-group">
                    <label>Selling Price *</label>
                    <input type="number" name="selling_price" step="0.01" min="0" required>
                </div>
            </div>
            
            <div class="form-group">
                <label>Variants</label>
                <div id="variantsList">
                    <div class="variant-item">
                        <select name="sizes[]">
                            <option value="">Size</option>
                            <?php foreach($sizes as $size): ?>
                            <option value="<?php echo $size['Size_ID']; ?>">
                                <?php echo htmlspecialchars($size['Size'] . ' ' . $size['Size_Unit']); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                        <select name="colors[]">
                            <option value="">Color</option>
                            <?php foreach($colors as $color): ?>
                            <option value="<?php echo $color['Color_ID']; ?>">
                                <?php echo htmlspecialchars($color['Color_Name']); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                        <button type="button" class="btn btn-sm btn-danger" onclick="removeVariant(this)">
                            <i class="fas fa-times"></i>
                        </button>
                    </div>
                </div>
                <button type="button" class="btn btn-secondary" onclick="addVariant()">
                    <i class="fas fa-plus"></i> Add Variant
                </button>
            </div>
            
            <button type="submit" class="btn btn-primary" style="width: 100%; margin-top: 10px;">
                <i class="fas fa-save"></i> Save Product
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

<script>
// Add Product Modal
function openAddModal() {
    document.getElementById('addModal').style.display = 'block';
}

function closeAddModal() {
    document.getElementById('addModal').style.display = 'none';
    document.getElementById('addForm').reset();
}

// Variants Management
function addVariant() {
    const variantsList = document.getElementById('variantsList');
    const newVariant = document.querySelector('.variant-item').cloneNode(true);
    newVariant.querySelectorAll('select').forEach(select => select.value = '');
    variantsList.appendChild(newVariant);
}

function removeVariant(btn) {
    const variantsList = document.getElementById('variantsList');
    if(variantsList.children.length > 1) {
        btn.closest('.variant-item').remove();
    } else {
        alert('At least one variant is required');
    }
}

// View Variants
function viewVariants(productId) {
    document.getElementById('variantsModal').style.display = 'block';
    
    fetch('get_variants.php?product_id=' + productId)
        .then(response => response.text())
        .then(data => {
            document.getElementById('variantsContent').innerHTML = data;
        })
        .catch(error => {
            document.getElementById('variantsContent').innerHTML = '<p>Error loading variants</p>';
        });
}

function closeVariantsModal() {
    document.getElementById('variantsModal').style.display = 'none';
}

// Edit Product
function editProduct(productId) {
    window.location.href = 'edit_product.php?id=' + productId;
}

// Activate/Deactivate
function activateProduct(productId) {
    if(confirm('Activate this product?')) {
        window.location.href = 'update_product_status.php?id=' + productId + '&status=ACTIVE';
    }
}

function deactivateProduct(productId) {
    if(confirm('Deactivate this product?')) {
        window.location.href = 'update_product_status.php?id=' + productId + '&status=INACTIVE';
    }
}

// Modals do not close on outside click to prevent accidental dismissal
window.onclick = function(event) {
    // Intentionally no-op: outside clicks do not close modals
}
</script>

</body>
</html>