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
$Last_Name = $_SESSION['Last_Name'] ?? '';

// Only ADMIN and INVENTORY_STAFF can access this page
if ($Role != 'ADMIN' && $Role != 'INVENTORY_STAFF') {
    header("Location: dashboard.php");
    exit;
}

$successMsg = '';
$errorMsg = '';

// ========== AJAX HANDLERS ==========
if (isset($_POST['ajax']) || (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] == 'XMLHttpRequest')) {
    header('Content-Type: application/json');
    $response = ['success' => false, 'message' => ''];

    try {
        if (isset($_POST['add_supplier'])) {
            $supplier_name = trim($_POST['supplier_name']);
            $contact_number = trim($_POST['contact_number']);
            $email = trim($_POST['email']);
            $address = trim($_POST['address']);
            if (empty($supplier_name) || empty($contact_number) || empty($email) || empty($address))
                throw new Exception("All fields are required.");
            $stmt = $conn->prepare("SELECT Supplier_ID FROM supplier WHERE Supplier_Name = ?");
            $stmt->execute([$supplier_name]);
            if ($stmt->fetch())
                throw new Exception("Supplier with this name already exists");
            $stmt = $conn->prepare("INSERT INTO supplier (Supplier_Name, Contact_Number, Email, Address) VALUES (?, ?, ?, ?)");
            $stmt->execute([$supplier_name, $contact_number, $email, $address]);
            $response = ['success' => true, 'message' => 'Supplier added successfully!'];
        }
        elseif (isset($_POST['update_supplier'])) {
            $supplier_id = intval($_POST['supplier_id']);
            $supplier_name = trim($_POST['supplier_name']);
            $contact_number = trim($_POST['contact_number']);
            $email = trim($_POST['email']);
            $address = trim($_POST['address']);
            if (empty($supplier_name) || empty($contact_number) || empty($email) || empty($address))
                throw new Exception("All fields are required.");
            $stmt = $conn->prepare("SELECT Supplier_ID FROM supplier WHERE Supplier_Name = ? AND Supplier_ID != ?");
            $stmt->execute([$supplier_name, $supplier_id]);
            if ($stmt->fetch())
                throw new Exception("Another supplier with this name already exists");
            $stmt = $conn->prepare("UPDATE supplier SET Supplier_Name = ?, Contact_Number = ?, Email = ?, Address = ? WHERE Supplier_ID = ?");
            $stmt->execute([$supplier_name, $contact_number, $email, $address, $supplier_id]);
            $response = ['success' => true, 'message' => 'Supplier updated successfully!'];
        }
        elseif (isset($_POST['delete_supplier'])) {
            $supplier_id = intval($_POST['supplier_id']);
            $stmt = $conn->prepare("SELECT COUNT(*) FROM purchase_orders WHERE Supplier_ID = ? AND Status = 'PENDING'");
            $stmt->execute([$supplier_id]);
            $pendingCount = $stmt->fetchColumn();
            if ($pendingCount > 0)
                throw new Exception("Cannot delete supplier. They have $pendingCount pending purchase order(s).");
            $stmt = $conn->prepare("DELETE FROM supplier WHERE Supplier_ID = ?");
            $stmt->execute([$supplier_id]);
            $response = ['success' => true, 'message' => 'Supplier deleted successfully!'];
        }
    }
    catch (Exception $e) {
        $response['message'] = $e->getMessage();
    }
    echo json_encode($response);
    exit;
}

// ========== FETCH DATA ==========

// Get search filter
$search = $_GET['search'] ?? '';

// Build WHERE clause
$whereConditions = ["1=1"];
$params = [];

if ($search) {
    $whereConditions[] = "(Supplier_Name LIKE :search OR Contact_Number LIKE :search OR Email LIKE :search)";
    $params[':search'] = "%$search%";
}

$whereSQL = implode(" AND ", $whereConditions);

// Fetch Suppliers with statistics
try {
    $sql = "
        SELECT 
            s.*,
            COUNT(DISTINCT po.Purchase_Order_ID) as Total_Orders,
            COALESCE(SUM(CASE WHEN po.Status = 'PENDING' THEN 1 ELSE 0 END), 0) as Pending_Orders,
            COALESCE(SUM(CASE WHEN po.Status = 'APPROVED' THEN 1 ELSE 0 END), 0) as Approved_Orders,
            COALESCE(SUM(CASE WHEN po.Status = 'RECEIVED' THEN 1 ELSE 0 END), 0) as Completed_Orders,
            COALESCE(SUM(CASE WHEN po.Status IN ('APPROVED', 'RECEIVED') THEN po.Total_Cost ELSE 0 END), 0) as Total_Spent,
            MAX(po.Order_Date) as Last_Order_Date
        FROM supplier s
        LEFT JOIN purchase_orders po ON s.Supplier_ID = po.Supplier_ID
        WHERE $whereSQL
        GROUP BY s.Supplier_ID
        ORDER BY s.Supplier_Name ASC
    ";

    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $suppliers = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get overall statistics
    $totalSuppliers = $conn->query("SELECT COUNT(*) FROM supplier")->fetchColumn();
    $activeSuppliers = $conn->query("
        SELECT COUNT(DISTINCT Supplier_ID) 
        FROM purchase_orders 
        WHERE Order_Date >= DATE_SUB(NOW(), INTERVAL 3 MONTH)
    ")->fetchColumn();
    $totalOrders = $conn->query("SELECT COUNT(*) FROM purchase_orders")->fetchColumn();
    $totalSpent = $conn->query("SELECT COALESCE(SUM(Total_Cost), 0) FROM purchase_orders WHERE Status IN ('APPROVED', 'RECEIVED')")->fetchColumn();


}
catch (PDOException $e) {
    $suppliers = [];
    $errorMsg = "Database error: " . $e->getMessage();
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Suppliers - Kicks on the South</title>
    
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    
    <!-- Main Styles -->
    <link rel="stylesheet" href="style.css">
</head>
<body>

<?php include 'includes/sidebar.php'; ?>

<div class="main-content">
    <!-- Page Header -->
      <div class="page-header">
    <p class="date"><?php echo date('l, F j, Y'); ?></p>
    <h1 class="page-title">Suppliers</h1>
    <div class="user-header-info">
        <span class="user-name"><?php echo htmlspecialchars($First_Name . ' ' . $Last_Name); ?></span>
        <span class="role-badge <?php echo strtolower($Role); ?>"><?php echo $Role; ?></span>
    </div>
    </div>

    <!-- Success/Error Messages -->
    <?php if ($successMsg): ?>
    <div class="alert alert-success">
        <i class="fas fa-check-circle"></i>
        <span><?php echo htmlspecialchars($successMsg); ?></span>
    </div>
    <?php
endif; ?>

    <?php if ($errorMsg): ?>
    <div class="alert alert-error">
        <i class="fas fa-exclamation-circle"></i>
        <span><?php echo htmlspecialchars($errorMsg); ?></span>
    </div>
    <?php
endif; ?>

    <!-- Statistics Grid -->
    <div class="stats-grid">
        <div class="stat-box totalsuppliers">
            <h3>Total Suppliers</h3>
            <div class="number"><?php echo $totalSuppliers; ?></div>
        </div>
        <div class="stat-box activesuppliers">
            <h3>Active Suppliers</h3>
            <div class="number"><?php echo $activeSuppliers; ?></div>
            <small style="opacity: 0.9;">Last 3 months</small>
        </div>
        <div class="stat-box totalorders">
            <h3>Total Orders</h3>
            <div class="number"><?php echo $totalOrders; ?></div>
        </div>
        <div class="stat-box value">
            <h3>Total Spent</h3>
            <div class="number">₱<?php echo number_format($totalSpent, 2); ?></div>
        </div>
    </div>

    <!-- Search -->
    <!-- Search & Filters -->
    <div class="filters">
        <div class="filter-group">
            <label>Search Suppliers</label>
            <input type="text" name="search" placeholder="Supplier name, contact, email..." 
                   value="<?php echo htmlspecialchars($search); ?>" oninput="liveSearch()">
        </div>
        <div class="filter-group" style="display: flex; align-items: flex-end;">
            <button type="button" onclick="openAddModal()" class="btn btn-primary" style="height: 42px;">
                <i class="fas fa-plus-circle"></i> Add Supplier
            </button>
        </div>
    </div>

    <!-- Suppliers Table -->
    <div class="card">
        <?php if (count($suppliers) > 0): ?>
        <div style="overflow-x: auto;">
            <table>
                <thead>
                    <tr>
                        <th>Supplier Name</th>
                        <th>Contact Info</th>
                        <th>Address</th>
                        <th>Total Orders</th>
                        <th>Pending</th>
                        <th>Approved</th>
                        <th>Completed</th>
                        <th>Total Spent</th>
                        <th>Last Order</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($suppliers as $supplier): ?>
                    <tr>
                        <td>
                            <strong style="font-size: 1.1em; color: #2c3e50;">
                                <?php echo htmlspecialchars($supplier['Supplier_Name']); ?>
                            </strong>
                        </td>
                        <td>
                            <?php if ($supplier['Contact_Number']): ?>
                                <div><i class="fas fa-phone" style="color: #3498db;"></i> <?php echo htmlspecialchars($supplier['Contact_Number']); ?></div>
                            <?php
        endif; ?>
                            <?php if ($supplier['Email']): ?>
                                <div><i class="fas fa-envelope" style="color: #e74c3c;"></i> <?php echo htmlspecialchars($supplier['Email']); ?></div>
                            <?php
        endif; ?>
                            <?php if (!$supplier['Contact_Number'] && !$supplier['Email']): ?>
                                <span style="color: #95a5a6;">No contact info</span>
                            <?php
        endif; ?>
                        </td>
                        <td>
                            <?php if ($supplier['Address']): ?>
                                <small><?php echo htmlspecialchars($supplier['Address']); ?></small>
                            <?php
        else: ?>
                                <span style="color: #95a5a6;">-</span>
                            <?php
        endif; ?>
                        </td>
                        <td>
                            <strong style="font-size: 1.1em;">
                                <?php echo $supplier['Total_Orders']; ?>
                            </strong>
                        </td>
                        <td>
                            <?php if ($supplier['Pending_Orders'] > 0): ?>
                                <span class="status-badge status-pending">
                                    <?php echo $supplier['Pending_Orders']; ?>
                                </span>
                            <?php
        else: ?>
                                <span style="color: #95a5a6;">0</span>
                            <?php
        endif; ?>
                        </td>
                        <td>
                            <?php if ($supplier['Approved_Orders'] > 0): ?>
                                <span class="status-badge" style="background: #d1ecf1; color: #0c5460;">
                                    <?php echo $supplier['Approved_Orders']; ?>
                                </span>
                            <?php
        else: ?>
                                <span style="color: #95a5a6;">0</span>
                            <?php
        endif; ?>
                        </td>
                        <td>
                            <?php if ($supplier['Completed_Orders'] > 0): ?>
                                <span class="status-badge status-completed">
                                    <?php echo $supplier['Completed_Orders']; ?>
                                </span>
                            <?php
        else: ?>
                                <span style="color: #95a5a6;">0</span>
                            <?php
        endif; ?>
                        </td>
                        <td>
                            <strong style="color: #27ae60; font-size: 1em;">
                                ₱<?php echo number_format($supplier['Total_Spent'], 2); ?>
                            </strong>
                        </td>
                        <td>
                            <?php if ($supplier['Last_Order_Date']): ?>
                                <small><?php echo date('M d, Y', strtotime($supplier['Last_Order_Date'])); ?></small>
                            <?php
        else: ?>
                                <span style="color: #95a5a6;">No orders</span>
                            <?php
        endif; ?>
                        </td>
                        <td>
                            <div class="action-btns">
                                <button class="btn btn-sm btn-info" 
                                        onclick="viewSupplierDetails(<?php echo $supplier['Supplier_ID']; ?>)"
                                        title="View Details">
                                    <i class="fas fa-eye"></i>
                                </button>
                                <button class="btn btn-sm btn-primary" 
                                        onclick="editSupplier(<?php echo $supplier['Supplier_ID']; ?>)"
                                        title="Edit">
                                    <i class="fas fa-edit"></i>
                                </button>
                                <button class="btn btn-sm btn-danger" 
                                        onclick="deleteSupplier(<?php echo $supplier['Supplier_ID']; ?>, '<?php echo htmlspecialchars($supplier['Supplier_Name']); ?>', <?php echo $supplier['Total_Orders']; ?>)"
                                        title="Delete">
                                    <i class="fas fa-trash"></i>
                                </button>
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
            <i class="fas fa-truck"></i>
            <h3>No Suppliers Found</h3>
            <p>Start by adding your first supplier above.</p>
        </div>
        <?php
endif; ?>
    </div>

</div>

<!-- ADD SUPPLIER MODAL -->
<div id="addModal" class="modal">
    <div class="modal-content" style="background: #111111 !important; color: #ffffff !important; border: 1px solid #333333 !important;">
        <div class="modal-header" style="border-bottom: 1px solid #333333 !important;">
            <h2 style="color: #ffffff !important;">Add New Supplier</h2>
            <span class="close" onclick="closeAddModal()" style="color: #95a5a6;">&times;</span>
        </div>
        <div class="modal-message"></div>
        <form id="addSupplierForm" onsubmit="submitAddSupplier(event)">
            <input type="hidden" name="add_supplier" value="1">
            
            <div class="form-group">
                <label style="color: #eeeeee !important;">Supplier Name *</label>
                <input type="text" name="supplier_name" required placeholder="Enter supplier name" style="background: #1a1a1a !important; color: #ffffff !important; border-color: #333333 !important;">
            </div>
            
            <div class="form-row">
                <div class="form-group">
                    <label style="color: #eeeeee !important;">Contact Number *</label>
                    <input type="text" name="contact_number" required placeholder="09XX XXX XXXX" style="background: #1a1a1a !important; color: #ffffff !important; border-color: #333333 !important;">
                </div>
                
                <div class="form-group">
                    <label style="color: #eeeeee !important;">Email *</label>
                    <input type="email" name="email" required placeholder="supplier@example.com" style="background: #1a1a1a !important; color: #ffffff !important; border-color: #333333 !important;">
                </div>
            </div>
            
            <div class="form-group">
                <label style="color: #eeeeee !important;">Address *</label>
                <textarea name="address" rows="3" required placeholder="Complete address..." style="background: #1a1a1a !important; color: #ffffff !important; border-color: #333333 !important;"></textarea>
            </div>
            
            <button type="submit" class="btn btn-primary" style="width: 100%; height: 45px; font-weight: 600;">
                <i class="fas fa-plus-circle"></i> Add Supplier
            </button>
        </form>
    </div>
</div>

<!-- EDIT SUPPLIER MODAL -->
<div id="editModal" class="modal">
    <div class="modal-content" style="background: #111111 !important; color: #ffffff !important; border: 1px solid #333333 !important;">
        <div class="modal-header" style="border-bottom: 1px solid #333333 !important;">
            <h2 style="color: #ffffff !important;">Edit Supplier</h2>
            <span class="close" onclick="closeEditModal()" style="color: #95a5a6;">&times;</span>
        </div>
        <div class="modal-message"></div>
        <form id="editSupplierForm" onsubmit="submitEditSupplier(event)">
            <input type="hidden" name="update_supplier" value="1">
            <input type="hidden" name="supplier_id" id="edit_supplier_id">
            
            <div class="form-group">
                <label style="color: #eeeeee !important;">Supplier Name *</label>
                <input type="text" name="supplier_name" id="edit_supplier_name" required style="background: #1a1a1a !important; color: #ffffff !important; border-color: #333333 !important;">
            </div>
            
            <div class="form-row">
                <div class="form-group">
                    <label style="color: #eeeeee !important;">Contact Number *</label>
                    <input type="text" name="contact_number" id="edit_contact_number" required style="background: #1a1a1a !important; color: #ffffff !important; border-color: #333333 !important;">
                </div>
                
                <div class="form-group">
                    <label style="color: #eeeeee !important;">Email *</label>
                    <input type="email" name="email" id="edit_email" required style="background: #1a1a1a !important; color: #ffffff !important; border-color: #333333 !important;">
                </div>
            </div>
            
            <div class="form-group">
                <label style="color: #eeeeee !important;">Address *</label>
                <textarea name="address" id="edit_address" rows="3" required style="background: #1a1a1a !important; color: #ffffff !important; border-color: #333333 !important;"></textarea>
            </div>
            
            <button type="submit" class="btn btn-primary" style="width: 100%; height: 45px; font-weight: 600;">
                <i class="fas fa-save"></i> Save Update
            </button>
        </form>
    </div>
</div>

<!-- VIEW SUPPLIER DETAILS MODAL -->
<div id="viewModal" class="modal">
    <div class="modal-content" style="max-width: 900px; background: #111111 !important; color: #ffffff !important; border: 1px solid #333333 !important;">
        <div class="modal-header" style="border-bottom: 1px solid #333333 !important;">
            <h2 id="view_supplier_name" style="color: #ffffff !important;">Supplier Details</h2>
            <span class="close" onclick="closeViewModal()" style="color: #95a5a6;">&times;</span>
        </div>
        <div id="supplierDetailsContent" style="padding: 20px;">
            <div style="text-align: center; padding: 40px; color: #95a5a6;">
                <i class="fas fa-spinner fa-spin" style="font-size: 2em;"></i>
                <p>Loading supplier details...</p>
            </div>
        </div>
    </div>
</div>

<!-- DELETE CONFIRMATION MODAL -->
<div id="deleteModal" class="modal">
    <div class="modal-content" style="max-width: 450px; background: #111111 !important; color: #ffffff !important; border: 1px solid #333333 !important; text-align: center; padding: 40px 30px !important;">
        <div class="modal-message"></div>
        <div id="deleteModalContent">
            <i class="fas fa-exclamation-triangle" style="font-size: 60px; color: #e74c3c; margin-bottom: 25px;"></i>
            <h2 style="color: #ffffff !important; margin-bottom: 15px; font-size: 24px;">Delete Supplier?</h2>
            <p style="color: #b0b0b0 !important; margin-bottom: 30px; line-height: 1.6;">Are you sure you want to delete <span id="delete_supplier_name_display" style="color: #ffffff; font-weight: 600;"></span>? This action cannot be undone.</p>
            
            <div style="display: flex; gap: 15px; justify-content: center;">
                <button type="button" class="btn btn-secondary" onclick="closeDeleteModal()" style="padding: 12px 25px; border-radius: 8px;">Cancel</button>
                <button type="button" class="btn btn-danger" onclick="confirmDeleteSupplier()" style="padding: 12px 25px; border-radius: 8px; background: #e74c3c !important;">Delete Supplier</button>
            </div>
        </div>
        <div id="deleteModalPending" style="display: none;">
            <i class="fas fa-ban" style="font-size: 60px; color: #f39c12; margin-bottom: 25px;"></i>
            <h2 style="color: #ffffff !important; margin-bottom: 15px; font-size: 24px;">Cannot Delete</h2>
            <p id="delete_block_reason" style="color: #b0b0b0 !important; margin-bottom: 30px; line-height: 1.6;"></p>
            <button type="button" class="btn btn-secondary" onclick="closeDeleteModal()" style="padding: 12px 25px; border-radius: 8px; width: 100%;">I Understand</button>
        </div>
    </div>
</div>

<!-- DELETE FORM (Hidden) -->
<form id="deleteForm" method="POST" action="suppliers.php" style="display: none;">
    <input type="hidden" name="delete_supplier" value="1">
    <input type="hidden" name="supplier_id" id="delete_supplier_id">
</form>

<!-- JavaScript -->
<script src="functionality.js"></script>

<script>
// Embedded supplier data for JavaScript access
const suppliersData = <?php echo json_encode($suppliers); ?>;

// Live search for suppliers
let supplierSearchTimer;
function liveSearch() {
    clearTimeout(supplierSearchTimer);
    supplierSearchTimer = setTimeout(function() {
        const searchVal = document.querySelector('input[name="search"]').value;
        window.location.href = 'suppliers.php?search=' + encodeURIComponent(searchVal);
    }, 500);
}

// Global Message Handler
function showModalMessage(modalId, message, isSuccess = true) {
    const msgDiv = document.querySelector(`#${modalId} .modal-message`);
    const alertClass = isSuccess ? 'alert-success' : 'alert-error';
    const icon = isSuccess ? 'fa-check-circle' : 'fa-exclamation-circle';
    
    msgDiv.innerHTML = `
        <div class="alert ${alertClass}" style="margin-bottom: 20px; border-radius: 8px;">
            <i class="fas ${icon}"></i>
            <span>${message}</span>
        </div>
    `;
    
    if(isSuccess) {
        setTimeout(() => {
            window.location.reload();
        }, 1500);
    }
}

// Add Supplier AJAX
function submitAddSupplier(e) {
    e.preventDefault();
    // Validate email domain
    const emailValue = document.querySelector('#addSupplierForm input[name="email"]').value;
    if(!emailValue.toLowerCase().endsWith('@gmail.com')) {
        showModalMessage('addModal', 'Only @gmail.com email addresses are allowed.', false);
        return;
    }

    const form = e.target;
    const formData = new FormData(form);
    formData.append('ajax', '1');

    fetch('suppliers.php', {
        method: 'POST',
        body: formData
    })
    .then(res => res.json())
    .then(data => {
        if(data.success) {
            showModalMessage('addModal', data.message, true);
            form.reset();
        } else {
            showModalMessage('addModal', data.message, false);
        }
    })
    .catch(err => showModalMessage('addModal', 'Connection error. Please try again.', false));
}

// Edit Supplier AJAX
function submitEditSupplier(e) {
    e.preventDefault();
    // Validate email domain
    const emailValue = document.getElementById('edit_email').value;
    if(!emailValue.toLowerCase().endsWith('@gmail.com')) {
        showModalMessage('editModal', 'Only @gmail.com email addresses are allowed.', false);
        return;
    }

    const form = e.target;
    const formData = new FormData(form);
    formData.append('ajax', '1');

    fetch('suppliers.php', {
        method: 'POST',
        body: formData
    })
    .then(res => res.json())
    .then(data => {
        if(data.success) {
            showModalMessage('editModal', data.message, true);
        } else {
            showModalMessage('editModal', data.message, false);
        }
    })
    .catch(err => showModalMessage('editModal', 'Connection error. Please try again.', false));
}

// Custom Delete Flow
let currentDeleteId = null;
function deleteSupplier(id, name, totalOrders) {
    // Note: totalOrders here is Total_Orders from PHP, but we need to check Pending_Orders
    const supplier = suppliersData.find(s => s.Supplier_ID == id);
    currentDeleteId = id;
    
    document.getElementById('delete_supplier_name_display').textContent = name;
    document.getElementById('deleteModal').style.display = 'block';
    document.body.style.overflow = 'hidden';
    
    const msgDiv = document.querySelector('#deleteModal .modal-message');
    msgDiv.innerHTML = ''; // Clear previous messages
    
    if(supplier && supplier.Pending_Orders > 0) {
        document.getElementById('deleteModalContent').style.display = 'none';
        document.getElementById('deleteModalPending').style.display = 'block';
        document.getElementById('delete_block_reason').innerHTML = `This supplier has <strong>${supplier.Pending_Orders} pending</strong> purchase order(s). <br><br>Please complete or cancel these orders first before deleting the supplier.`;
    } else {
        document.getElementById('deleteModalContent').style.display = 'block';
        document.getElementById('deleteModalPending').style.display = 'none';
    }
}

function closeDeleteModal() {
    document.getElementById('deleteModal').style.display = 'none';
    document.body.style.overflow = 'auto';
}

function confirmDeleteSupplier() {
    const formData = new FormData();
    formData.append('ajax', '1');
    formData.append('delete_supplier', '1');
    formData.append('supplier_id', currentDeleteId);

    fetch('suppliers.php', {
        method: 'POST',
        body: formData
    })
    .then(res => res.json())
    .then(data => {
        if(data.success) {
            showModalMessage('deleteModal', data.message, true);
        } else {
            showModalMessage('deleteModal', data.message, false);
        }
    })
    .catch(err => showModalMessage('deleteModal', 'Connection error. Please try again.', false));
}

// View Supplier Details (Premium Layout)
function viewSupplierDetails(id) {
    const supplier = suppliersData.find(s => s.Supplier_ID == id);
    if(!supplier) return;
    
    document.getElementById('view_supplier_name').textContent = supplier.Supplier_Name;
    const content = document.getElementById('supplierDetailsContent');
    
    // Build ultra-premium organized layout with consistent black theme
    let html = `
        <div style="display: grid; grid-template-columns: 1fr 1.2fr; gap: 30px; animation: modalFadeIn 0.3s ease-out;">
            <!-- Left Panel: Profile & Contact -->
            <div style="background: #1a1a1a; padding: 25px; border-radius: 12px; border: 1px solid #333333; box-shadow: 0 4px 15px rgba(0,0,0,0.3);">
                <div style="text-align: center; margin-bottom: 25px;">
                    <div style="width: 70px; height: 70px; background: #2a2a2a; border-radius: 50%; display: flex; align-items: center; justify-content: center; margin: 0 auto 15px; border: 2px solid #333333;">
                        <i class="fas fa-truck-loading" style="font-size: 30px; color: #ffffff;"></i>
                    </div>
                    <h3 style="color: #ffffff; font-size: 20px; margin-bottom: 5px;">${supplier.Supplier_Name}</h3>
                    <span style="font-size: 12px; color: #888888; text-transform: uppercase; letter-spacing: 1px;">Partner Supplier</span>
                </div>

                <div style="border-top: 1px solid #333333; padding-top: 20px;">
                    <h4 style="color: #ffffff; font-size: 14px; margin-bottom: 15px; border-left: 3px solid #ffffff; padding-left: 10px;">Contact Details</h4>
                    <div style="margin-bottom: 15px;">
                        <label style="display: block; font-size: 10px; color: #666666; text-transform: uppercase; margin-bottom: 4px;">Phone Number</label>
                        <div style="color: #dddddd; font-size: 15px;">${supplier.Contact_Number || 'Not documented'}</div>
                    </div>
                    <div style="margin-bottom: 15px;">
                        <label style="display: block; font-size: 10px; color: #666666; text-transform: uppercase; margin-bottom: 4px;">Email Address</label>
                        <div style="color: #dddddd; font-size: 15px; word-break: break-all;">${supplier.Email || 'Not documented'}</div>
                    </div>
                    <div>
                        <label style="display: block; font-size: 10px; color: #666666; text-transform: uppercase; margin-bottom: 4px;">Business Address</label>
                        <div style="color: #dddddd; font-size: 14px; line-height: 1.5;">${supplier.Address || 'Not documented'}</div>
                    </div>
                </div>
            </div>
            
            <!-- Right Panel: Performance & Stats -->
            <div style="display: flex; flex-direction: column; gap: 20px;">
                <h4 style="color: #ffffff; font-size: 16px; margin-bottom: 5px; display: flex; align-items: center; gap: 10px;">
                    <i class="fas fa-chart-pie" style="color: #888888;"></i> 
                    Business Insights
                </h4>
                
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 15px;">
                    <div style="background: #1a1a1a; padding: 20px; border-radius: 12px; border: 1px solid #333333; text-align: center;">
                        <span style="display: block; font-size: 10px; color: #888888; margin-bottom: 5px; text-transform: uppercase;">Total Orders</span>
                        <span style="font-size: 28px; font-weight: 700; color: #ffffff;">${supplier.Total_Orders}</span>
                    </div>
                    <div style="background: #1a1a1a; padding: 20px; border-radius: 12px; border: 1px solid #333333; text-align: center;">
                        <span style="display: block; font-size: 10px; color: #888888; margin-bottom: 5px; text-transform: uppercase;">In Progress</span>
                        <span style="font-size: 28px; font-weight: 700; color: #ffffff;">${supplier.Pending_Orders}</span>
                    </div>
                    
                </div>
                
                <div style="background: #1a1a1a; padding: 25px; border-radius: 12px; border: 1px solid #333333; flex-grow: 1;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 20px; border-bottom: 1px solid #2a2a2a; padding-bottom: 15px;">
                        <span style="color: #888888; font-size: 14px;">Total Financial Volume</span>
                        <span style="font-weight: 700; color: #ffffff; font-size: 22px;">₱${parseFloat(supplier.Total_Spent).toLocaleString(undefined, {minimumFractionDigits: 2})}</span>
                    </div>
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
                        <span style="color: #666666; font-size: 13px;">Member Since</span>
                        <span style="color: #dddddd; font-size: 14px;">${supplier.Created_At ? new Date(supplier.Created_At).toLocaleDateString('en-US', {month: 'long', year: 'numeric'}) : 'N/A'}</span>
                    </div>
                    <div style="display: flex; justify-content: space-between; align-items: center;">
                        <span style="color: #666666; font-size: 13px;">Last Transaction</span>
                        <span style="color: #dddddd; font-size: 14px;">${supplier.Last_Order_Date ? new Date(supplier.Last_Order_Date).toLocaleDateString('en-US', {month: 'short', day: 'numeric', year: 'numeric'}) : 'None'}</span>
                    </div>
                </div>
                
                <div style="margin-top: auto; display: flex; gap: 12px; justify-content: flex-end;">
                    <button class="btn btn-secondary" onclick="closeViewModal()" style="width: 100px; height: 45px; border-radius: 8px;">Close</button>
                    <button class="btn btn-primary" onclick="editSupplier(${supplier.Supplier_ID}); closeViewModal();" style="width: 160px; height: 45px; font-weight: 600; border-radius: 8px; background: #ffffff; color: #000000; border: none;">
                        <i class="fas fa-pen-to-square"></i> Modify Records
                    </button>
                </div>
            </div>
        </div>
        <style>
            @keyframes modalFadeIn {
                from { opacity: 0; transform: translateY(10px); }
                to { opacity: 1; transform: translateY(0); }
            }
        </style>
    `;
    
    content.innerHTML = html;
    document.getElementById('viewModal').style.display = 'block';
    document.body.style.overflow = 'hidden';
}

function closeViewModal() {
    document.getElementById('viewModal').style.display = 'none';
    document.body.style.overflow = 'auto';
}

function openAddModal() {
    document.getElementById('addModal').style.display = 'block';
    document.body.style.overflow = 'hidden';
    document.querySelector('#addModal .modal-message').innerHTML = '';
}

function closeAddModal() {
    document.getElementById('addModal').style.display = 'none';
    document.body.style.overflow = 'auto';
}

function openEditModal() {
    document.getElementById('editModal').style.display = 'block';
    document.body.style.overflow = 'hidden';
    document.querySelector('#editModal .modal-message').innerHTML = '';
}

function closeEditModal() {
    document.getElementById('editModal').style.display = 'none';
    document.body.style.overflow = 'auto';
}

function editSupplier(id) {
    const supplier = suppliersData.find(s => s.Supplier_ID == id);
    if(!supplier) return;
    
    document.getElementById('edit_supplier_id').value = supplier.Supplier_ID;
    document.getElementById('edit_supplier_name').value = supplier.Supplier_Name;
    document.getElementById('edit_contact_number').value = supplier.Contact_Number || '';
    document.getElementById('edit_email').value = supplier.Email || '';
    document.getElementById('edit_address').value = supplier.Address || '';
    
    openEditModal();
}

// Close modals on click outside
window.onclick = function(event) {
    const modals = document.querySelectorAll('.modal');
    modals.forEach(modal => {
        if (event.target == modal) {
            modal.style.display = 'none';
            document.body.style.overflow = 'auto';
        }
    });
}
</script>
</body>
</html>