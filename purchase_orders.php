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
$Role = $_SESSION['Role'] ?? 'ADMIN';
$First_Name = $_SESSION['First_Name'] ?? '';
$Last_Name = $_SESSION['Last_Name'] ?? '';
$Full_Name = trim($First_Name . ' ' . $Last_Name);

// Only INVENTORY_STAFF and ADMIN can access this page
if ($Role != 'INVENTORY_STAFF' && $Role != 'ADMIN') {
    header("Location: dashboard.php");
    exit;
}

$successMsg = $_SESSION['successMsg'] ?? '';
$errorMsg = $_SESSION['errorMsg'] ?? '';

// Clear messages after reading
unset($_SESSION['successMsg']);
unset($_SESSION['errorMsg']);

// ========== HELPER FUNCTION: VERIFY PASSWORD ==========
function verifyUserPassword($conn, $user_id, $password)
{
    try {
        $stmt = $conn->prepare("SELECT Password_Hash FROM users WHERE User_ID = ?");
        $stmt->execute([$user_id]);
        $hash = $stmt->fetchColumn();
        return $hash && password_verify($password, $hash);
    }
    catch (PDOException $e) {
        return false;
    }
}

// ========== HANDLE FORM SUBMISSIONS ==========

// REQUEST PURCHASE ORDER (Inventory Staff)
if (isset($_POST['request_po']) && ($Role == 'INVENTORY_STAFF' || $Role == 'ADMIN')) {
    $auth_password = $_POST['auth_password'] ?? '';
    if (!verifyUserPassword($conn, $User_id, $auth_password)) {
        $_SESSION['errorMsg'] = "Invalid password. Action denied.";
        header("Location: purchase_orders.php");
        exit;
    }

    try {
        $variant_id = $_POST['variant_id'];
        $supplier_id = $_POST['supplier_id'];
        $quantity = intval($_POST['quantity']);
        $cost_price = floatval($_POST['cost_price']);
        $expected_date = $_POST['expected_date'] ?? null;
        $notes = $_POST['notes'] ?? '';
        $reason = $_POST['reason'] ?? ''; // Added Reason field

        $total_cost = $quantity * $cost_price;

        // Generate PO Number
        $po_number = 'PO-' . date('Ymd') . '-' . rand(1000, 9999);

        // Insert Purchase Order
        $stmt = $conn->prepare("
            INSERT INTO purchase_orders 
            (PO_Number, Variant_ID, Quantity_Ordered, Supplier_ID, User_ID, Cost_Price, Total_Cost, Expected_Date, Status, Notes, Reason) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'PENDING', ?, ?)
        ");
        $stmt->execute([$po_number, $variant_id, $quantity, $supplier_id, $User_id, $cost_price, $total_cost, $expected_date, $notes, $reason]);
        $po_id = $conn->lastInsertId();

        // Create Transaction Record
        $trans_number = 'TRANS-PO-' . date('Ymd') . '-' . rand(1000, 9999);
        $stmt = $conn->prepare("
            INSERT INTO transaction 
            (Transaction_Type, Transaction_Number, Processed_By, Reference_ID, Supplier_ID, Status, Notes) 
            VALUES ('PURCHASE', ?, ?, ?, ?, 'PENDING', ?)
        ");
        $stmt->execute([$trans_number, $User_id, $po_id, $supplier_id, 'PO Request: ' . $po_number]);

        $_SESSION['successMsg'] = "Purchase Order $po_number created successfully! Awaiting approval.";
        header("Location: purchase_orders.php");
        exit;
    }
    catch (PDOException $e) {
        $_SESSION['errorMsg'] = "Error creating purchase order: " . $e->getMessage();
        header("Location: purchase_orders.php");
        exit;
    }
}

// APPROVE PURCHASE ORDER (Admin Only)
if (isset($_POST['approve_po']) && ($Role == 'ADMIN')) {
    $auth_password = $_POST['auth_password'] ?? '';
    if (!verifyUserPassword($conn, $User_id, $auth_password)) {
        $_SESSION['errorMsg'] = "Invalid password. Action denied.";
        header("Location: purchase_orders.php");
        exit;
    }

    try {
        $po_id = $_POST['po_id'];

        // Update PO Status
        $stmt = $conn->prepare("UPDATE purchase_orders SET Status = 'APPROVED' WHERE Purchase_Order_ID = ?");
        $stmt->execute([$po_id]);

        // Update Transaction with Approved_By (but keep status as PENDING until received)
        $stmt = $conn->prepare("
            UPDATE transaction 
            SET Approved_By = ?
            WHERE Transaction_Type = 'PURCHASE' AND Reference_ID = ?
        ");
        $stmt->execute([$User_id, $po_id]);

        $_SESSION['successMsg'] = "Purchase Order approved successfully!";
        header("Location: purchase_orders.php");
        exit;
    }
    catch (PDOException $e) {
        $_SESSION['errorMsg'] = "Error approving purchase order: " . $e->getMessage();
        header("Location: purchase_orders.php");
        exit;
    }
}

// REJECT PURCHASE ORDER (Admin Only)
if (isset($_POST['reject_po']) && ($Role == 'ADMIN')) {
    $auth_password = $_POST['auth_password'] ?? '';
    if (!verifyUserPassword($conn, $User_id, $auth_password)) {
        $_SESSION['errorMsg'] = "Invalid password. Action denied.";
        header("Location: purchase_orders.php");
        exit;
    }

    try {
        $po_id = $_POST['po_id'];
        $reject_reason = $_POST['reject_reason'] ?? 'No reason provided';

        // Update PO Status
        $stmt = $conn->prepare("UPDATE purchase_orders SET Status = 'REJECTED', Notes = CONCAT(IFNULL(Notes, ''), '\nRejected: ', ?) WHERE Purchase_Order_ID = ?");
        $stmt->execute([$reject_reason, $po_id]);

        // Update Transaction
        $stmt = $conn->prepare("
            UPDATE transaction 
            SET Approved_By = ?, Status = 'CANCELLED', Notes = CONCAT(IFNULL(Notes, ''), '\nRejection: ', ?)
            WHERE Transaction_Type = 'PURCHASE' AND Reference_ID = ?
        ");
        $stmt->execute([$User_id, $reject_reason, $po_id]);

        $_SESSION['successMsg'] = "Purchase Order rejected.";
        header("Location: purchase_orders.php");
        exit;
    }
    catch (PDOException $e) {
        $_SESSION['errorMsg'] = "Error rejecting purchase order: " . $e->getMessage();
        header("Location: purchase_orders.php");
        exit;
    }
}

// CANCEL PURCHASE ORDER (Inventory Staff - only their own pending POs)
if (isset($_POST['cancel_po']) && ($Role == 'INVENTORY_STAFF' || $Role == 'ADMIN')) {
    $auth_password = $_POST['auth_password'] ?? '';
    if (!verifyUserPassword($conn, $User_id, $auth_password)) {
        $_SESSION['errorMsg'] = "Invalid password. Action denied.";
        header("Location: purchase_orders.php");
        exit;
    }

    try {
        $po_id = $_POST['po_id'];

        // Check if user owns this PO or is admin/owner
        $stmt = $conn->prepare("SELECT User_ID, Status FROM purchase_orders WHERE Purchase_Order_ID = ?");
        $stmt->execute([$po_id]);
        $po = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($po && ($po['User_ID'] == $User_id || $Role == 'ADMIN')) {
            if ($po['Status'] == 'PENDING') {
                $stmt = $conn->prepare("UPDATE purchase_orders SET Status = 'CANCELLED' WHERE Purchase_Order_ID = ?");
                $stmt->execute([$po_id]);

                // Update Transaction
                $stmt = $conn->prepare("UPDATE transaction SET Status = 'CANCELLED' WHERE Transaction_Type = 'PURCHASE' AND Reference_ID = ?");
                $stmt->execute([$po_id]);

                $_SESSION['successMsg'] = "Purchase Order cancelled successfully.";
                header("Location: purchase_orders.php");
                exit;
            }
            else {
                $_SESSION['errorMsg'] = "Only PENDING orders can be cancelled.";
                header("Location: purchase_orders.php");
                exit;
            }
        }
        else {
            $_SESSION['errorMsg'] = "You don't have permission to cancel this order.";
            header("Location: purchase_orders.php");
            exit;
        }
    }
    catch (PDOException $e) {
        $_SESSION['errorMsg'] = "Error cancelling purchase order: " . $e->getMessage();
        header("Location: purchase_orders.php");
        exit;
    }
}

// RECEIVE STOCK (Admin Only)
if (isset($_POST['receive_stock']) && ($Role == 'ADMIN')) {
    $auth_password = $_POST['auth_password'] ?? '';
    if (!verifyUserPassword($conn, $User_id, $auth_password)) {
        $_SESSION['errorMsg'] = "Invalid password. Action denied.";
        header("Location: purchase_orders.php");
        exit;
    }

    try {
        $po_id = $_POST['po_id'];
        $quantity_received = intval($_POST['quantity_received']);

        // Get PO details
        $stmt = $conn->prepare("
            SELECT po.*, po.Quantity_Ordered - po.Quantity_Received as Remaining 
            FROM purchase_orders po 
            WHERE po.Purchase_Order_ID = ?
        ");
        $stmt->execute([$po_id]);
        $po = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($po && $po['Status'] == 'APPROVED') {
            $new_total_received = $po['Quantity_Received'] + $quantity_received;

            if ($new_total_received > $po['Quantity_Ordered']) {
                $_SESSION['errorMsg'] = "Cannot receive more than ordered quantity!";
                header("Location: purchase_orders.php");
                exit;
            }
            else {
                $conn->beginTransaction();

                try {
                    // Update Purchase Order
                    $new_status = ($new_total_received >= $po['Quantity_Ordered']) ? 'RECEIVED' : 'APPROVED';
                    $received_date = ($new_status == 'RECEIVED') ? date('Y-m-d') : null;

                    $stmt = $conn->prepare("
                        UPDATE purchase_orders 
                        SET Quantity_Received = ?, Status = ?, Received_Date = ? 
                        WHERE Purchase_Order_ID = ?
                    ");
                    $stmt->execute([$new_total_received, $new_status, $received_date, $po_id]);

                    // Update Inventory
                    $stmt = $conn->prepare("
                        UPDATE inventory 
                        SET Quantity_In_Stock = Quantity_In_Stock + ? 
                        WHERE Variant_ID = ?
                    ");
                    $stmt->execute([$quantity_received, $po['Variant_ID']]);

                    // Update transaction notes with receipt history
                    $receive_notes = "\n[" . date('Y-m-d H:i') . "] Received $quantity_received units.";
                    $stmt = $conn->prepare("
                        UPDATE transaction 
                        SET Status = ?, Notes = CONCAT(IFNULL(Notes, ''), ?)
                        WHERE Transaction_Type = 'PURCHASE' AND Reference_ID = ?
                    ");
                    $stmt->execute([($new_status == 'RECEIVED' ? 'COMPLETED' : 'PENDING'), $receive_notes, $po_id]);

                    // Get the Transaction_ID of the original transaction to link details
                    $stmt = $conn->prepare("SELECT Transaction_ID FROM transaction WHERE Transaction_Type = 'PURCHASE' AND Reference_ID = ?");
                    $stmt->execute([$po_id]);
                    $transaction_id = $stmt->fetchColumn();

                    // Get current stock for transaction_details
                    $stmt = $conn->prepare("SELECT Quantity_In_Stock FROM inventory WHERE Variant_ID = ?");
                    $stmt->execute([$po['Variant_ID']]);
                    $current_stock = $stmt->fetchColumn();

                    $previous_stock = $current_stock - $quantity_received;

                    // Insert transaction_details (this maintains the audit trail per receipt)
                    $stmt = $conn->prepare("
                        INSERT INTO transaction_details 
                        (Transaction_ID, Variant_ID, Quantity, Previous_Stock, New_Stock, Unit_Price)
                        VALUES (?, ?, ?, ?, ?, ?)
                    ");
                    $stmt->execute([
                        $transaction_id,
                        $po['Variant_ID'],
                        $quantity_received,
                        $previous_stock,
                        $current_stock,
                        $po['Cost_Price']
                    ]);

                    $conn->commit();
                    $_SESSION['successMsg'] = "Stock received successfully! Added $quantity_received units to inventory.";
                    header("Location: purchase_orders.php");
                    exit;

                }
                catch (Exception $e) {
                    $conn->rollback();
                    throw $e;
                }
            }
        }
        else {
            $_SESSION['errorMsg'] = "Purchase Order must be APPROVED before receiving stock.";
            header("Location: purchase_orders.php");
            exit;
        }
    }
    catch (PDOException $e) {
        $_SESSION['errorMsg'] = "Error receiving stock: " . $e->getMessage();
        header("Location: purchase_orders.php");
        exit;
    }
}

// ========== FETCH DATA ==========

// Get filter status
$filter_status = $_GET['status'] ?? 'all';
$search = $_GET['search'] ?? '';

// Build WHERE clause
$whereConditions = ["1=1"];
$params = [];

// For Inventory Staff, only show their own POs
if ($Role == 'INVENTORY_STAFF') {
    $whereConditions[] = "po.User_ID = :user_id";
    $params[':user_id'] = $User_id;
}

if ($filter_status != 'all') {
    $whereConditions[] = "po.Status = :status";
    $params[':status'] = strtoupper($filter_status);
}

if ($search) {
    $whereConditions[] = "(po.PO_Number LIKE :search OR p.Product_Name LIKE :search OR p.Brand LIKE :search OR s.Supplier_Name LIKE :search)";
    $params[':search'] = "%$search%";
}

$whereSQL = implode(" AND ", $whereConditions);

// Fetch Purchase Orders
try {
    $sql = "
        SELECT 
            po.*,
            pv.SKU,
            p.Product_Name,
            p.Brand,
            p.Cost_Price as Product_Cost,
            sz.Size,
            sz.Size_Unit,
            c.Color_Name,
            s.Supplier_Name,
            s.Contact_Number as Supplier_Contact,
            u.First_Name,
            u.Last_Name,
            CONCAT(u.First_Name, ' ', u.Last_Name) as Requested_By,
            i.Quantity_In_Stock as Current_Stock,
            t.Approved_By,
            CONCAT(approver.First_Name, ' ', approver.Last_Name) as Approved_By_Name
        FROM purchase_orders po
        INNER JOIN product_variants pv ON po.Variant_ID = pv.Variant_ID
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        INNER JOIN sizes sz ON pv.Size_ID = sz.Size_ID
        INNER JOIN colors c ON pv.Color_ID = c.Color_ID
        INNER JOIN supplier s ON po.Supplier_ID = s.Supplier_ID
        INNER JOIN users u ON po.User_ID = u.User_ID
        LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
        LEFT JOIN transaction t ON t.Transaction_Type = 'PURCHASE' AND t.Reference_ID = po.Purchase_Order_ID
        LEFT JOIN users approver ON t.Approved_By = approver.User_ID
        WHERE $whereSQL
        GROUP BY po.Purchase_Order_ID
        ORDER BY 
            CASE po.Status
                WHEN 'PENDING' THEN 1
                WHEN 'APPROVED' THEN 2
                WHEN 'RECEIVED' THEN 3
                WHEN 'REJECTED' THEN 4
                WHEN 'CANCELLED' THEN 5
            END,
            po.Order_Date DESC
    ";

    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $purchase_orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get stats
    $totalPending = $conn->query("SELECT COUNT(*) FROM purchase_orders WHERE Status = 'PENDING'")->fetchColumn();
    $totalApproved = $conn->query("SELECT COUNT(*) FROM purchase_orders WHERE Status = 'APPROVED'")->fetchColumn();
    $totalReceived = $conn->query("SELECT COUNT(*) FROM purchase_orders WHERE Status = 'RECEIVED'")->fetchColumn();
    $totalValue = $conn->query("SELECT COALESCE(SUM(Total_Cost), 0) FROM purchase_orders WHERE Status IN ('PENDING', 'APPROVED')")->fetchColumn();

    // Get low stock items for quick request
    $lowStockItems = $conn->query("
        SELECT 
            pv.Variant_ID,
            pv.SKU,
            p.Product_Name,
            p.Brand,
            p.Cost_Price,
            sz.Size,
            sz.Size_Unit,
            c.Color_Name,
            i.Quantity_In_Stock,
            p.Product_ID
        FROM inventory i
        INNER JOIN product_variants pv ON i.Variant_ID = pv.Variant_ID
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        INNER JOIN sizes sz ON pv.Size_ID = sz.Size_ID
        INNER JOIN colors c ON pv.Color_ID = c.Color_ID
        WHERE i.Quantity_In_Stock <= 2 AND p.Status = 'ACTIVE'
        ORDER BY i.Quantity_In_Stock ASC, p.Product_Name
        LIMIT 10
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Get variants for dropdown
    $variants = $conn->query("
        SELECT 
            pv.Variant_ID,
            pv.SKU,
            p.Product_Name,
            p.Brand,
            p.Cost_Price,
            sz.Size,
            sz.Size_Unit,
            c.Color_Name,
            i.Quantity_In_Stock
        FROM product_variants pv
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        INNER JOIN sizes sz ON pv.Size_ID = sz.Size_ID
        INNER JOIN colors c ON pv.Color_ID = c.Color_ID
        LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
        WHERE p.Status = 'ACTIVE'
        ORDER BY p.Product_Name, sz.Size, c.Color_Name
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Get suppliers
    $suppliers = $conn->query("SELECT * FROM supplier ORDER BY Supplier_Name")->fetchAll(PDO::FETCH_ASSOC);


}
catch (PDOException $e) {
    $purchase_orders = [];
    $lowStockItems = [];
    $variants = [];
    $suppliers = [];
    $errorMsg = "Database error: " . $e->getMessage();
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Purchase Orders - Kicks on the South</title>
    
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    
    <!-- Main Styles -->
    <link rel="stylesheet" href="style.css">
</head>
<body>

<?php include 'includes/sidebar.php'; ?>

<div class="main-content">
    <!-- Page Header -->

    <!-- Page Header -->
      <div class="page-header">
    <p class="date"><?php echo date('l, F j, Y'); ?></p>
    <h1 class="page-title">Purchase Orders</h1>
    <div class="user-header-info">
        <span class="user-name"><?php echo htmlspecialchars($First_Name . ' ' . $Last_Name); ?></span>
        <span class="role-badge <?php echo strtolower($Role); ?>"><?php echo $Role; ?></span>
        <?php if ($Role == 'INVENTORY_STAFF' || $Role == 'ADMIN'): ?>
        <?php
endif; ?>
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

    <!-- Low Stock Alerts -->
    <?php if (count($lowStockItems) > 0 && ($Role == 'INVENTORY_STAFF' || $Role == 'ADMIN')): ?>
    <div class="alerts-container">
        <div class="alert warning po-alert-warning">
            <div class="po-alert-content">
                <i class="fas fa-exclamation-triangle"></i>
                <div class="po-alert-text">
                    <strong><?php echo count($lowStockItems); ?> item(s) low on stock (≤2 units)</strong>
                    <p>Quick request available below</p>
                </div>
            </div>
            <a href="#low-stock-section" class="po-view-link">
                <i class="fas fa-arrow-down"></i> View Low Stock
            </a>
        </div>
    </div>
    <?php
endif; ?>

    <!-- Stats Grid -->
    <div class="stats-grid po-stats-grid">
        <div class="stat-box pending">
            <h3>Pending Approval</h3>
            <div class="number"><?php echo $totalPending; ?></div>
        </div>
        <div class="stat-box approved">
            <h3>Approved</h3>
            <div class="number"><?php echo $totalApproved; ?></div>
        </div>
        <div class="stat-box completed">
            <h3>Received</h3>
            <div class="number"><?php echo $totalReceived; ?></div>
        </div>
        <div class="stat-box value">
            <h3>Total Value</h3>
            <div class="number">₱<?php echo number_format($totalValue, 2); ?></div>
        </div>
    </div>

    <!-- Filter Tabs -->
    <div class="filter-tabs">
        <button class="filter-tab <?php echo $filter_status == 'all' ? 'active' : ''; ?>" 
                onclick="window.location.href='?status=all'">
            All Orders
        </button>
        <button class="filter-tab <?php echo $filter_status == 'pending' ? 'active' : ''; ?>" 
                onclick="window.location.href='?status=pending'">
            Pending
        </button>
        <button class="filter-tab <?php echo $filter_status == 'approved' ? 'active' : ''; ?>" 
                onclick="window.location.href='?status=approved'">
            Approved
        </button>
        <button class="filter-tab <?php echo $filter_status == 'received' ? 'active' : ''; ?>" 
                onclick="window.location.href='?status=received'">
            Received
        </button>
        <button class="filter-tab <?php echo $filter_status == 'cancelled' ? 'active' : ''; ?>" 
                onclick="window.location.href='?status=cancelled'">
            Cancelled
        </button>
        <button class="filter-tab <?php echo $filter_status == 'rejected' ? 'active' : ''; ?>" 
                onclick="window.location.href='?status=rejected'">
            Rejected
        </button>
    </div>

    <!-- Search -->
<form method="GET" action="">
    <input type="hidden" name="status" value="<?php echo htmlspecialchars($filter_status); ?>">

    <div class="filters po-filters-container">
        
        <!-- LEFT SIDE -->
        <div class="po-filters-left">
            <div class="filter-group">
                <label>Search</label>
                <input type="text" name="search" placeholder="PO number, product name, brand, supplier..." 
                    value="<?php echo htmlspecialchars($search); ?>">
            </div>

        </div>

        <!-- RIGHT SIDE -->
        <div>
            <button type="button" onclick="openRequestModal()" class="btn btn-primary">
                <i class="fas fa-plus-circle"></i> Request Purchase Order
            </button>
        </div>

    </div>
</form>


    <!-- Purchase Orders Table -->
    <div class="card">
        <?php if (count($purchase_orders) > 0): ?>
        <div style="overflow-x: auto;">
            <table>
                <thead>
                    <tr>
                        <th>PO Number</th>
                        <th>Product</th>
                        <th>Variant</th>
                        <th>Supplier</th>
                        <th>Qty Ordered</th>
                        <th>Qty Received</th>
                        <th>Unit Price</th>
                        <th>Total Cost</th>
                        <th>Requested By</th>
                        <th>Approved By</th>
                        <th>Order Date</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($purchase_orders as $po): ?>
                    <tr>
                        <td><strong><?php echo htmlspecialchars($po['PO_Number']); ?></strong></td>
                        <td>
                            <div class="po-table-product">
                                <strong><?php echo htmlspecialchars($po['Brand']); ?></strong><br>
                                <small><?php echo htmlspecialchars($po['Product_Name']); ?></small>
                            </div>
                        </td>
                        <td>
                            <span class="stock-badge stock-good"><?php echo htmlspecialchars($po['SKU']); ?></span><br>
                            <small><?php echo htmlspecialchars($po['Size'] . $po['Size_Unit'] . ' / ' . $po['Color_Name']); ?></small>
                        </td>
                        <td>
                            <div class="po-table-supplier">
                                <strong><?php echo htmlspecialchars($po['Supplier_Name']); ?></strong><br>
                                <small><?php echo htmlspecialchars($po['Supplier_Contact']); ?></small>
                            </div>
                        </td>
                        <td><strong class="po-table-qty"><?php echo $po['Quantity_Ordered']; ?></strong></td>
                        <td>
                            <strong class="po-table-qty po-table-received"><?php echo $po['Quantity_Received']; ?></strong>
                            <?php if ($po['Quantity_Received'] > 0): ?>
                            
                            <?php
        endif; ?>
                        </td>
                        <td>₱<?php echo number_format($po['Cost_Price'], 2); ?></td>
                        <td><strong>₱<?php echo number_format($po['Total_Cost'], 2); ?></strong></td>
                        <td><?php echo htmlspecialchars($po['Requested_By']); ?></td>
                        <td><?php echo $po['Approved_By_Name'] ? htmlspecialchars($po['Approved_By_Name']) : '-'; ?></td>
                        <td><?php echo date('M d, Y', strtotime($po['Order_Date'])); ?></td>
                        <td>
                            <?php
        $statusClass = '';
        switch ($po['Status']) {
            case 'PENDING':
                $statusClass = 'status-pending';
                break;
            case 'APPROVED':
                $statusClass = 'status-badge';
                break;
            case 'RECEIVED':
                $statusClass = 'status-completed';
                break;
            case 'REJECTED':
                $statusClass = 'status-inactive';
                break;
            case 'CANCELLED':
                $statusClass = 'status-inactive';
                break;
        }
?>
                            <span class="status-badge <?php echo $statusClass; ?>">
                                <?php echo $po['Status']; ?>
                            </span>
                        </td>
                        <td>
                            <div class="action-btns">
                                <?php if ($po['Status'] == 'PENDING' && ($Role == 'ADMIN')): ?>
                                    <button class="btn btn-sm btn-primary" 
                                            onclick="approvePO(<?php echo $po['Purchase_Order_ID']; ?>, '<?php echo $po['PO_Number']; ?>')"
                                            title="Approve">
                                        <i class="fas fa-check"></i>
                                    </button>
                                                                    <?php if ($po['Status'] == 'PENDING' && ($po['User_ID'] == $User_id || $Role == 'ADMIN')): ?>
                                    <button class="btn btn-sm btn-secondary" 
                                            onclick="cancelPO(<?php echo $po['Purchase_Order_ID']; ?>, '<?php echo $po['PO_Number']; ?>')"
                                            title="Cancel">
                                        <i class="fas fa-ban"></i>
                                    </button>
                                <?php
            endif; ?>

         <?php if ($po['Status'] == 'APPROVED' && ($Role == 'ADMIN')): ?>
                                    <button class="btn btn-sm btn-primary" 
                                            onclick="openReceiveModal(<?php echo $po['Purchase_Order_ID']; ?>, '<?php echo $po['PO_Number']; ?>', <?php echo $po['Quantity_Ordered']; ?>, <?php echo $po['Quantity_Received']; ?>)"
                                            title="Receive Stock">
                                        <i class="fas fa-box-open"></i>
                                    </button>
                                <?php
            endif; ?>
                                    <button class="btn btn-sm btn-danger" 
                                            onclick="rejectPO(<?php echo $po['Purchase_Order_ID']; ?>, '<?php echo $po['PO_Number']; ?>')"
                                            title="Reject">
                                        <i class="fas fa-times"></i>
                                    </button>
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
            <i class="fas fa-file-invoice"></i>
            <h3>No Purchase Orders Found</h3>
            <p>Start by creating a purchase order request above.</p>
        </div>
        <?php
endif; ?>
    </div>

    <!-- Low Stock Quick Request Section -->
    <?php if (count($lowStockItems) > 0 && ($Role == 'INVENTORY_STAFF' || $Role == 'ADMIN')): ?>
    <div id="low-stock-section" class="card po-quick-request-card">
        <h3 class="po-quick-request-title">
            <i class="fas fa-exclamation-triangle" style="color: #f39c12;"></i> 
            Low Stock Items - Quick Request
        </h3>
        <div style="overflow-x: auto;">
            <table>
                <thead>
                    <tr>
                        <th>SKU</th>
                        <th>Product</th>
                        <th>Variant</th>
                        <th>Current Stock</th>
                        <th>Quick Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($lowStockItems as $item): ?>
                    <tr>
                        <td><strong><?php echo htmlspecialchars($item['SKU']); ?></strong></td>
                        <td>
                            <strong><?php echo htmlspecialchars($item['Brand']); ?></strong><br>
                            <small><?php echo htmlspecialchars($item['Product_Name']); ?></small>
                        </td>
                        <td><?php echo htmlspecialchars($item['Size'] . $item['Size_Unit'] . ' / ' . $item['Color_Name']); ?></td>
                        <td>
                            <span class="stock-badge <?php echo $item['Quantity_In_Stock'] == 0 ? 'stock-out' : 'stock-low'; ?>">
                                <?php echo $item['Quantity_In_Stock']; ?> units
                            </span>
                        </td>
                        <td>
                            <button class="btn btn-sm btn-warning" 
                                    onclick="quickRequestPO(<?php echo $item['Variant_ID']; ?>, '<?php echo htmlspecialchars($item['Product_Name']); ?>', <?php echo $item['Cost_Price']; ?>)">
                                <i class="fas fa-shopping-cart"></i> Request PO
                            </button>
                        </td>
                    </tr>
                    <?php
    endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php
endif; ?>

</div>

<!-- REQUEST PO MODAL -->
<div id="requestModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2>Request Purchase Order</h2>
            <span class="close" onclick="closeRequestModal()">&times;</span>
        </div>
        <form method="POST" action="" onsubmit="return validatePOForm()">
            <input type="hidden" name="request_po" value="1">
            
            <div class="form-group">
                <label>Select Product Variant *</label>
                <select name="variant_id" id="variant_select" required onchange="updateCostPrice()">
                    <option value="">Choose a variant...</option>
                    <?php foreach ($variants as $v): ?>
                    <option value="<?php echo $v['Variant_ID']; ?>" 
                            data-cost="<?php echo $v['Cost_Price']; ?>"
                            data-sku="<?php echo $v['SKU']; ?>"
                            data-stock="<?php echo $v['Quantity_In_Stock'] ?? 0; ?>">
                        <?php echo htmlspecialchars($v['Brand'] . ' - ' . $v['Product_Name'] . ' (' . $v['SKU'] . ') - Stock: ' . ($v['Quantity_In_Stock'] ?? 0)); ?>
                    </option>
                    <?php
endforeach; ?>
                </select>
            </div>
            
            <div class="form-group">
                <label>Supplier *</label>
                <select name="supplier_id" id="supplier_select" required>
                    <option value="">Choose a supplier...</option>
                    <?php foreach ($suppliers as $s): ?>
                    <option value="<?php echo $s['Supplier_ID']; ?>">
                        <?php echo htmlspecialchars($s['Supplier_Name'] . ' - ' . $s['Contact_Number']); ?>
                    </option>
                    <?php
endforeach; ?>
                </select>
            </div>
            
            <div class="form-row">
                <div class="form-group">
                    <label>Quantity to Order *</label>
                    <input type="number" name="quantity" min="1" required oninput="updateTotalCost()">
                </div>
                
                <div class="form-group">
                    <label>Cost Price per Unit *</label>
                    <input type="number" name="cost_price" id="cost_price" step="0.01" min="0" required readonly class="readonly-input">
                </div>
            </div>
            
            <div class="form-group">
                <label>Expected Delivery Date</label>
                <input type="date" name="expected_date" min="<?php echo date('Y-m-d'); ?>">
            </div>
            
            <div class="form-group">
                <label>Reason (Optional)</label>
                <textarea name="reason" rows="2" placeholder="Why is this purchase order needed?"></textarea>
            </div>

            <div class="form-group">
                <label>Notes (Optional)</label>
                <textarea name="notes" rows="2" placeholder="Additional delivery notes..."></textarea>
            </div>
            
            <div id="total_cost_display" class="po-total-cost-display" style="display: none;">
                <strong class="po-total-cost-value">Total Cost: ₱<span id="total_cost_value">0.00</span></strong>
            </div>

            <div class="form-group" style="margin-top: 15px; border-top: 1px solid var(--border-color); padding-top: 15px;">
                <label>Confirm with Password *</label>
                <input type="password" name="auth_password" required placeholder="Enter your password to confirm">
            </div>
            
            <button type="submit" class="btn btn-primary" style="width: 100%;">
                <i class="fas fa-paper-plane"></i> Submit Request
            </button>
        </form>
    </div>
</div>

<!-- APPROVE FORM (Hidden) -->
<form id="approveForm" method="POST" action="" style="display: none;">
    <input type="hidden" name="approve_po" value="1">
    <input type="hidden" name="po_id" id="approve_po_id">
</form>

<!-- REJECT FORM (Hidden) -->
<form id="rejectForm" method="POST" action="" style="display: none;">
    <input type="hidden" name="reject_po" value="1">
    <input type="hidden" name="po_id" id="reject_po_id">
    <input type="hidden" name="reject_reason" id="hidden_reject_reason">
</form>



<!-- RECEIVE STOCK MODAL -->
<div id="receiveModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2>Receive Stock</h2>
            <span class="close" onclick="closeReceiveModal()">&times;</span>
        </div>
        <form method="POST" action="">
            <input type="hidden" name="receive_stock" value="1">
            <input type="hidden" name="po_id" id="receive_po_id">
            
            <p style="margin-bottom: 15px;">
                PO Number: <strong id="receive_po_number"></strong>
            </p>
            
            <div class="po-modal-stats-container">
                <div class="po-modal-stats-grid">
                    <div>
                        <div class="po-modal-stat-label">Ordered</div>
                        <div class="po-modal-stat-value ordered" id="receive_qty_ordered">0</div>
                    </div>
                    <div>
                        <div class="po-modal-stat-label">Received</div>
                        <div class="po-modal-stat-value received" id="receive_qty_received">0</div>
                    </div>
                    <div>
                        <div class="po-modal-stat-label">Remaining</div>
                        <div class="po-modal-stat-value remaining" id="receive_qty_remaining">0</div>
                    </div>
                </div>
            </div>
            
            <div class="form-group">
                <label>Quantity Receiving Now *</label>
                <input type="number" name="quantity_received" id="receive_quantity" min="1" required>
            </div>

            <div class="form-group" style="margin-top: 15px; border-top: 1px solid var(--border-color); padding-top: 15px;">
                <label>Confirm with Password *</label>
                <input type="password" name="auth_password" required placeholder="Enter your password to confirm">
            </div>
            
            <button type="submit" class="btn btn-primary" style="width: 100%;">
                <i class="fas fa-check-circle"></i> Confirm Receipt
            </button>
        </form>
    </div>
</div>

<!-- CANCEL FORM (Hidden) -->
<form id="cancelForm" method="POST" action="" style="display: none;">
    <input type="hidden" name="cancel_po" value="1">
    <input type="hidden" name="po_id" id="cancel_po_id">
</form>

<!-- GENERIC PASSWORD CONFIRM MODAL -->
<div id="passwordConfirmModal" class="modal">
    <div class="modal-content" style="max-width: 420px;">
        <div class="modal-header" style="position:relative; display:flex; align-items:center; gap:10px; padding-right:36px;">
            <i id="passwordConfirmIcon" class="fas fa-shield-alt" style="color:#27ae60; font-size:1.3rem;"></i>
            <h2 style="margin:0;">Confirm Action</h2>
            <span class="close" onclick="closePasswordConfirmModal()" style="position:absolute; top:15%; right:12px; transform:translateY(-50%); line-height:1;">&times;</span>
        </div>

        <div style="margin: 18px 0 20px; padding: 14px 16px; background: #f0f0f0; border-radius: 8px; border-left: 4px solid #c11b17; color: #1a1a1a; font-size: 0.93rem; line-height: 1.55;" id="password_confirm_message">
            Please enter your password to confirm this action.
        </div>

        <div id="password_confirm_reason_group" class="form-group" style="display:none; margin-bottom: 20px;">
            <label>Reason for Rejection <span style="color:#e74c3c;">*</span></label>
            <textarea id="password_confirm_reason" rows="3" placeholder="Explain why this PO is being rejected..." style="width:100%; border-radius:6px; border:1px solid var(--border-color); padding:10px; font-family:inherit;"></textarea>
        </div>

        <div class="form-group" style="position:relative;">
            <label>Your Password <span style="color:#e74c3c;">*</span></label>
            <input type="password" id="generic_auth_password"
                   placeholder="Enter your password to proceed..."
                   style="padding-right: 42px;"
                   onkeydown="if(event.key === 'Enter') confirmActionWithPassword()">
            <button type="button"
                    onclick="(function(){var i=document.getElementById('generic_auth_password');i.type=i.type==='password'?'text':'password';})()"
                    style="position:absolute;right:10px;top:34px;background:none;border:none;cursor:pointer;color:var(--text-secondary,#888);font-size:0.95rem;"
                    title="Show/hide password">
                <i class="fas fa-eye"></i>
            </button>
        </div>

        <div style="display:flex; gap:10px; margin-top:6px;">
            <button type="button" id="passwordConfirmBtn" class="btn btn-primary" style="flex:2; background-color: #2c3e50; border-color: #2c3e50;" onclick="confirmActionWithPassword()">
                <i class="fas fa-check-circle"></i> Confirm
            </button>
        </div>
    </div>
</div>
<script>
// Live search for purchase orders
const poSearch = document.querySelector('input[name="search"]');
let poSearchTimer;

poSearch.addEventListener('input', function() {
    clearTimeout(poSearchTimer);
    poSearchTimer = setTimeout(function() {
        document.querySelector('form[action=""]').submit();
    }, 400);
});
</script>
<!-- JavaScript -->
<script src="functionality.js?v=2.2"></script>



</body>
</html>