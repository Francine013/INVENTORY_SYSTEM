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


$stmt = $conn->prepare("SELECT Role, First_Name FROM users WHERE User_id = ?");
$stmt->execute([$User_id]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);
$Role = $user['Role'] ?? 'ADMIN';
$First_Name = $user['First_Name'] ?? '';


if($Role != 'INVENTORY_STAFF' && $Role != 'ADMIN' && $Role != 'OWNER') {
    header("Location: dashboard.php");
    exit;
}


$filter = $_GET['filter'] ?? 'all';
$search = $_GET['search'] ?? '';
$category = $_GET['category'] ?? '';


$whereConditions = ["p.Status = 'ACTIVE'"];
$params = [];

if($filter == 'low') {
    $whereConditions[] = "i.Quantity_In_Stock <= 2";
}

if($filter == 'out') {
    $whereConditions[] = "i.Quantity_In_Stock = 0";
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


try {
    $sql = "
        SELECT 
            p.Product_ID,
            p.Product_Name,
            p.Brand,
            p.Code_Name,
            p.Cost_Price,
            p.Selling_Price,
            c.Category_Name,
            pv.Variant_ID,
            pv.SKU,
            s.Size,
            s.Size_Unit,
            col.Color_Name,
            i.Inventory_ID,
            i.Quantity_In_Stock,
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
    

    $totalItems = $conn->query("SELECT COUNT(*) FROM inventory")->fetchColumn();
    $lowStockCount = $conn->query("SELECT COUNT(*) FROM inventory WHERE Quantity_In_Stock <= 2")->fetchColumn();
    $outOfStockCount = $conn->query("SELECT COUNT(*) FROM inventory WHERE Quantity_In_Stock = 0")->fetchColumn();
    $totalValue = $conn->query("
        SELECT COALESCE(SUM(i.Quantity_In_Stock * p.Selling_Price), 0)
        FROM inventory i
        INNER JOIN product_variants pv ON i.Variant_ID = pv.Variant_ID
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
    ")->fetchColumn();
    
} catch(PDOException $e) {
    $inventory = [];
    $categories = [];
    $error = $e->getMessage();
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Inventory Management - Kicks on the South</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
<style>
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
    background: #95a5a6;
    color: white;
}
.btn-secondary:hover {
    background: #7f8c8d;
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
.stat-box.total {background: linear-gradient(green);}
.stat-box.low {background: linear-gradient(green);}
.stat-box.out {background: linear-gradient(green);}
.stat-box.value {background: linear-gradient(green);}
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
}
tbody tr {
    border-bottom: 1px solid #dee2e6;
    transition: background 0.2s;
}
tbody tr:hover {
    background: #f8f9fa;
}
td {
    padding: 12px;
}
.stock-badge {
    padding: 5px 10px;
    border-radius: 20px;
    font-weight: bold;
    font-size: 0.9em;
}
.stock-good {
    background: #d4edda;
    color: #155724;
}
.stock-low {
    background: #fff3cd;
    color: #856404;
}
.stock-out {
    background: #f8d7da;
    color: #721c24;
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
.empty-state {
    text-align: center;
    padding: 40px;
    color: #95a5a6;
}
.empty-state i {
    font-size: 4em;
    margin-bottom: 15px;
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
}
.modal-content {
    background: white;
    margin: 10% auto;
    padding: 30px;
    border-radius: 10px;
    width: 90%;
    max-width: 500px;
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
.form-group input {
    width: 100%;
    padding: 10px;
    border: 1px solid #ddd;
    border-radius: 5px;
}
</style>
</head>
<body>

<?php include 'includes/sidebar.php'; ?>

<div class="main-content">
    <div class="page-header">
        <div>
            <h1><i class="fas fa-boxes"></i> Inventory Management</h1>
        </div>
        <div>
            <a href="#" onclick="openAdjustModal()" class="btn btn-primary">
                <i class="fas fa-plus-minus"></i> Adjust Stock
            </a>
        </div>
    </div>


    <div class="stats-grid">
        <div class="stat-box total">
            <h3>Total Items</h3>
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
            <h3>Amount Receivable</h3>
            <div class="number">₱<?php echo number_format($totalValue, 2); ?></div>
        </div>
    </div>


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
    </div>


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


    <div class="card">
        <?php if(count($inventory) > 0): ?>
        <div style="overflow-x: auto;">
            <table>
                <thead>
                    <tr>
                        <th>SKU</th>
                        <th>Product Name</th>
                        <th>Brand</th>
                        <th>Category</th>
                        <th>Unit Size</th>
                        <th>Size</th>
                        <th>Color</th>
                        <th>Cost Price</th>
                        <th>Selling Price</th>
                        <th>Stock</th>
                        <th>Status</th>
                        <th>Last Updated</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach($inventory as $item): ?>
                    <tr>
                        <td><strong><?php echo htmlspecialchars($item['SKU']); ?></strong></td>
                        <td><?php echo htmlspecialchars($item['Product_Name']); ?></td>
                        <td><?php echo htmlspecialchars($item['Brand']); ?></td>
                        <td><?php echo htmlspecialchars($item['Category_Name']); ?></td>
                        <td><?php echo htmlspecialchars($item['Size_Unit']); ?></td>
                        <td><?php echo htmlspecialchars($item['Size']); ?></td>
                        <td><?php echo htmlspecialchars($item['Color_Name']); ?></td>
                        <td>₱<?php echo number_format($item['Cost_Price'], 2); ?></td>
                        <td>₱<?php echo number_format($item['Selling_Price'], 2); ?></td>
                        <td>
                            <strong style="font-size: 1.2em;">
                                <?php echo $item['Quantity_In_Stock'] ?? 0; ?>
                            </strong>
                        </td>
                        <td>
                            <?php
                            $stock = $item['Quantity_In_Stock'] ?? 0;
                            if($stock == 0) {
                                echo '<span class="stock-badge stock-out">Out of Stock</span>';
                            } elseif($stock <= 2) {
                                echo '<span class="stock-badge stock-low">Low Stock</span>';
                            } else {
                                echo '<span class="stock-badge stock-good">Available</span>';
                            }
                            ?>
                        </td>
                        <td>
                            <?php 
                            echo $item['Last_Updated'] 
                                ? date('M d, Y', strtotime($item['Last_Updated'])) 
                                : 'N/A'; 
                            ?>
                        </td>
                        <td>
                            <div class="action-btns">
                                <button class="btn btn-sm btn-info" 
                                        onclick="viewHistory(<?php echo $item['Variant_ID']; ?>)">
                                    <i class="fas fa-history"></i>
                                </button>
                                <button class="btn btn-sm btn-warning" 
                                        onclick="adjustStock(<?php echo $item['Variant_ID']; ?>, '<?php echo htmlspecialchars($item['SKU']); ?>', <?php echo $item['Quantity_In_Stock'] ?? 0; ?>)">
                                    <i class="fas fa-edit"></i>
                                </button>
                            </div>
                        </td>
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
</div>


<div id="adjustModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2>Adjust Stock</h2>
            <span class="close" onclick="closeAdjustModal()">&times;</span>
        </div>
        <form id="adjustForm" method="POST" action="adjust_stock.php">
            <input type="hidden" name="variant_id" id="variant_id">
            
            <div class="form-group">
                <label>SKU</label>
                <input type="text" id="sku_display" readonly style="background: #f8f9fa;">
            </div>
            
            <div class="form-group">
                <label>Current Stock</label>
                <input type="text" id="current_stock" readonly style="background: #f8f9fa;">
            </div>
            
            <div class="form-group">
                <label>Adjustment Type</label>
                <select name="adjustment_type" id="adjustment_type" required>
                    <option value="add">Add Stock</option>
                    <option value="remove">Remove Stock</option>
                    <option value="set">Set Stock</option>
                </select>
            </div>
            
            <div class="form-group">
                <label>Quantity</label>
                <input type="number" name="quantity" min="0" required>
            </div>
            
            <div class="form-group">
                <label>Reason/Notes</label>
                <input type="text" name="notes" placeholder="e.g., Damaged, Returns, Manual count">
            </div>
            
            <button type="submit" class="btn btn-primary" style="width: 100%;">
                <i class="fas fa-save"></i> Save Adjustment
            </button>
        </form>
    </div>
</div>

<script>
function openAdjustModal() {
    document.getElementById('adjustModal').style.display = 'block';
}

function closeAdjustModal() {
    document.getElementById('adjustModal').style.display = 'none';
}

function adjustStock(variantId, sku, currentStock) {
    document.getElementById('variant_id').value = variantId;
    document.getElementById('sku_display').value = sku;
    document.getElementById('current_stock').value = currentStock;
    openAdjustModal();
}

function viewHistory(variantId) {
    alert('Stock history for Variant ID: ' + variantId + '\n(Feature coming soon)');
}

window.onclick = function(event) {
    const modal = document.getElementById('adjustModal');
    if (event.target == modal) {
        closeAdjustModal();
    }
}
</script>

</body>
</html>