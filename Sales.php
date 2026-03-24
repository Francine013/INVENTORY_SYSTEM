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
$Full_Name = trim($First_Name . ' ' . $Last_Name);

// Only CASHIER and ADMIN can access this page
checkAccess(['ADMIN', 'CASHIER']);

$successMsg = '';
$errorMsg = '';

// ========== HANDLE ACTIONS ==========

// Handle Void Action
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'void_sale') {
    if ($Role !== 'ADMIN') {
        header("Location: sales.php?error=Unauthorized action");
        exit;
    }

    $sale_id = $_POST['sale_id'];
    $reason = $_POST['reason'];

    try {
        $conn->beginTransaction();

        // 1. Update Sale Status
        $stmt = $conn->prepare("UPDATE sales SET Status = 'VOIDED', Void_Reason = ?, Void_By = ? WHERE Sale_ID = ? AND Status = 'COMPLETED'");
        $stmt->execute([$reason, $User_id, $sale_id]);

        if ($stmt->rowCount() > 0) {
            // 2. Restock items
            $itemsStmt = $conn->prepare("SELECT Variant_ID, Quantity FROM sales_item WHERE Sale_ID = ?");
            $itemsStmt->execute([$sale_id]);
            $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($items as $item) {
                $restockStmt = $conn->prepare("UPDATE inventory SET Quantity_In_Stock = Quantity_In_Stock + ? WHERE Variant_ID = ?");
                $restockStmt->execute([$item['Quantity'], $item['Variant_ID']]);
            }

            // 3. Update Sales Items Status
            $updateItemsStmt = $conn->prepare("UPDATE sales_item SET Status = 'VOIDED' WHERE Sale_ID = ?");
            $updateItemsStmt->execute([$sale_id]);

            // 4. Log the action
            $saleNumStmt = $conn->prepare("SELECT Sale_Number FROM sales WHERE Sale_ID = ?");
            $saleNumStmt->execute([$sale_id]);
            $saleNum = $saleNumStmt->fetchColumn();

            $logStmt = $conn->prepare("INSERT INTO system_audit_logs (User_ID, Action, Entity_ID, Description) VALUES (?, 'VOID_SALE', ?, ?)");
            $logStmt->execute([$User_id, $sale_id, "Voided Sale #$saleNum. Reason: $reason"]);

            $conn->commit();
            header("Location: sales.php?success=Sale #$saleNum voided successfully");
        }
        else {
            $conn->rollBack();
            header("Location: sales.php?error=Failed to void sale");
        }
        exit;
    }
    catch (Exception $e) {
        $conn->rollBack();
        header("Location: sales.php?error=Error: " . $e->getMessage());
        exit;
    }
}

// VIEW SALE DETAILS
$viewingSale = null;
if (isset($_GET['view']) && !empty($_GET['view'])) {
    $sale_id = intval($_GET['view']);

    try {
        // Get sale details
        $sql = "
            SELECT 
                s.*,
                u.First_Name,
                u.Last_Name,
                CONCAT(u.First_Name, ' ', u.Last_Name) as Cashier_Name,
                c.FB_Name,
                c.Contact_Number,
                c.FB_Link,
                c.Delivery_Address
            FROM sales s
            INNER JOIN users u ON s.User_ID = u.User_ID
            LEFT JOIN customer c ON s.Customer_ID = c.Customer_ID
            WHERE s.Sale_ID = ?
        ";

        // Role-based access
        if ($Role == 'CASHIER') {
            $sql .= " AND s.User_ID = ?";
            $stmt = $conn->prepare($sql);
            $stmt->execute([$sale_id, $User_id]);
        }
        else {
            $stmt = $conn->prepare($sql);
            $stmt->execute([$sale_id]);
        }

        $viewingSale = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($viewingSale) {
            // Get sale items
            $stmt = $conn->prepare("
                SELECT 
                    si.*,
                    pv.SKU,
                    p.Product_Name,
                    p.Brand,
                    sz.Size,
                    sz.Size_Unit,
                    c.Color_Name
                FROM sales_item si
                INNER JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
                INNER JOIN products p ON pv.Product_ID = p.Product_ID
                INNER JOIN sizes sz ON pv.Size_ID = sz.Size_ID
                INNER JOIN colors c ON pv.Color_ID = c.Color_ID
                WHERE si.Sale_ID = ?
            ");
            $stmt->execute([$sale_id]);
            $viewingSale['items'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }
    catch (PDOException $e) {
        $errorMsg = "Error loading sale details: " . $e->getMessage();
    }
}

// ========== FETCH DATA ==========

// Get filters
$filter_status = $_GET['status'] ?? 'all';
$filter_payment = $_GET['payment'] ?? 'all';
$filter_type = $_GET['type'] ?? 'all';
$date_from = $_GET['date_from'] ?? '';
$date_to = $_GET['date_to'] ?? '';
$search = $_GET['search'] ?? '';

// Build WHERE clause
$whereConditions = ["1=1"];
$params = [];

// Role-based filtering - CASHIER sees only their sales
if ($Role == 'CASHIER') {
    $whereConditions[] = "s.User_ID = :user_id";
    $params[':user_id'] = $User_id;
}

// Status filter
if ($filter_status != 'all') {
    $whereConditions[] = "s.Status = :status";
    $params[':status'] = strtoupper($filter_status);
}

// Payment method filter
if ($filter_payment != 'all') {
    $whereConditions[] = "s.Payment_Method = :payment";
    $params[':payment'] = strtoupper($filter_payment);
}

// Type filter (Walk-in vs Online)
if ($filter_type == 'walkin') {
    $whereConditions[] = "s.is_Online = 'No'";
}
elseif ($filter_type == 'online') {
    $whereConditions[] = "s.is_Online = 'Yes'";
}

// Date range filter
if ($date_from) {
    $whereConditions[] = "DATE(s.Sale_Date) >= :date_from";
    $params[':date_from'] = $date_from;
}

if ($date_to) {
    $whereConditions[] = "DATE(s.Sale_Date) <= :date_to";
    $params[':date_to'] = $date_to;
}

// Search filter
if ($search) {
    $whereConditions[] = "(s.Sale_Number LIKE :search OR c.FB_Name LIKE :search OR u.First_Name LIKE :search OR u.Last_Name LIKE :search)";
    $params[':search'] = "%$search%";
}

$whereSQL = implode(" AND ", $whereConditions);

// Fetch Sales
try {
    $sql = "
        SELECT 
            s.*,
            u.First_Name,
            u.Last_Name,
            CONCAT(u.First_Name, ' ', u.Last_Name) as Cashier_Name,
            c.FB_Name,
            c.Contact_Number,
            COUNT(DISTINCT si.Item_ID) as Total_Items
        FROM sales s
        INNER JOIN users u ON s.User_ID = u.User_ID
        LEFT JOIN customer c ON s.Customer_ID = c.Customer_ID
        LEFT JOIN sales_item si ON s.Sale_ID = si.Sale_ID
        WHERE $whereSQL
        GROUP BY s.Sale_ID
        ORDER BY s.Sale_Date DESC
    ";

    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $sales = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get statistics
    $statWhere = ($Role == 'CASHIER') ? "WHERE User_ID = $User_id" : "WHERE 1=1";

    $totalSales = $conn->query("SELECT COUNT(*) FROM sales $statWhere")->fetchColumn();
    $totalCompleted = $conn->query("SELECT COUNT(*) FROM sales $statWhere AND Status = 'COMPLETED'")->fetchColumn();
    $totalPending = $conn->query("SELECT COUNT(*) FROM sales $statWhere AND Status = 'PENDING'")->fetchColumn();
    $totalRevenue = $conn->query("SELECT COALESCE(SUM(Net_Amount), 0) FROM sales $statWhere AND Status = 'COMPLETED'")->fetchColumn();

    // Today's sales
    $todayRevenue = $conn->query("SELECT COALESCE(SUM(Net_Amount), 0) FROM sales $statWhere AND DATE(Sale_Date) = CURDATE() AND Status = 'COMPLETED'")->fetchColumn();
    $todayCount = $conn->query("SELECT COUNT(*) FROM sales $statWhere AND DATE(Sale_Date) = CURDATE()")->fetchColumn();

    // This month's sales
    $monthRevenue = $conn->query("SELECT COALESCE(SUM(Net_Amount), 0) FROM sales $statWhere AND MONTH(Sale_Date) = MONTH(CURDATE()) AND YEAR(Sale_Date) = YEAR(CURDATE()) AND Status = 'COMPLETED'")->fetchColumn();

    // Payment method breakdown
    $cashSales = $conn->query("SELECT COALESCE(SUM(Net_Amount), 0) FROM sales $statWhere AND Payment_Method = 'CASH' AND Status = 'COMPLETED'")->fetchColumn();
    $gcashSales = $conn->query("SELECT COALESCE(SUM(Net_Amount), 0) FROM sales $statWhere AND Payment_Method = 'GCASH' AND Status = 'COMPLETED'")->fetchColumn();


}
catch (PDOException $e) {
    $sales = [];
    $errorMsg = "Database error: " . $e->getMessage();
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sales - Kicks on the South</title>
    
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
    <h1 class="page-title">Sales Management</h1>
    <div class="user-header-info">
        <div class="notification-wrapper">
            <i class="fas fa-bell notification-bell" id="notifBell"></i>
            <span class="notif-badge" id="notifCount" style="display:none;">0</span>
            <div class="notif-dropdown" id="notifDropdown">
                <div class="notif-header">Notifications</div>
                <div class="notif-list" id="notifList">
                    <div class="notif-empty">No new notifications</div>
                </div>
            </div>
        </div>
        <span class="user-name"><?php echo htmlspecialchars($First_Name . ' ' . $Last_Name); ?></span>
        <span class="role-badge <?php echo strtolower($Role); ?>"><?php echo $Role; ?></span>
            <p><?php echo $Role == 'CASHIER' ? 'Your sales transactions' : ''; ?></p>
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
    <div class="stat-box sales-total">
        <h3>Total Sales</h3>
        <div class="number"><?php echo $totalSales; ?></div>
    </div>

    <div class="stat-box sales-completed">
        <h3>Completed</h3>
        <div class="number"><?php echo $totalCompleted; ?></div>
    </div>

    <div class="stat-box sales-today">
        <h3>Today's Sales</h3>
        <div class="number"><?php echo $todayCount; ?></div>
        <small style="opacity:0.9;">
            ₱<?php echo number_format($todayRevenue, 2); ?>
        </small>
    </div>

    <div class="stat-box sales-revenue">
        <h3>Total Revenue</h3>
        <div class="number">
            ₱<?php echo number_format($totalRevenue, 2); ?>
        </div>
        <small style="opacity:0.9;">
            This Month: ₱<?php echo number_format($monthRevenue, 2); ?>
        </small>
    </div>
</div>

    <!-- Filter Tabs -->
    <div class="filter-tabs">
        <button class="filter-tab <?php echo $filter_status == 'all' ? 'active' : ''; ?>" 
                onclick="updateFilter('status', 'all')">
            All Sales
        </button>
        <button class="filter-tab <?php echo $filter_status == 'completed' ? 'active' : ''; ?>" 
                onclick="updateFilter('status', 'completed')">
            Completed
        </button>
        <button class="filter-tab <?php echo $filter_status == 'pending' ? 'active' : ''; ?>" 
                onclick="updateFilter('status', 'pending')">
            Pending
        </button>
        <!-- <button class="filter-tab <?php echo $filter_status == 'cancelled' ? 'active' : ''; ?>" 
                onclick="updateFilter('status', 'cancelled')">
            Cancelled
        </button> -->
        <button class="filter-tab <?php echo $filter_status == 'refunded' ? 'active' : ''; ?>" 
                onclick="updateFilter('status', 'refunded')">
            RTV
        </button>
<div style="margin-left:auto;">
    <a href="pos.php" class="btn btn-primary sales">
        <i class="fas fa-plus-circle"></i> New Sale
    </a>
</div>

    </div>

    <!-- Filters -->
    <form method="GET" action="sales.php" id="filterForm">
        <input type="hidden" name="status" id="status_filter" value="<?php echo htmlspecialchars($filter_status); ?>">
        <div class="filters">
            <div class="filter-group">
                <label>Search</label>
                <input type="text" name="search" placeholder="Sale number or customer" 
                       value="<?php echo htmlspecialchars($search); ?>">
            </div>
            
            <div class="filter-group">
                <label>Payment Method</label>
                <select name="payment" onchange="this.form.submit()">
                    <option value="all" <?php echo $filter_payment == 'all' ? 'selected' : ''; ?>>All Methods</option>
                    <option value="cash" <?php echo $filter_payment == 'cash' ? 'selected' : ''; ?>>Cash</option>
                    <option value="gcash" <?php echo $filter_payment == 'gcash' ? 'selected' : ''; ?>>GCash</option>
                    <option value="bank_transfer" <?php echo $filter_payment == 'bank_transfer' ? 'selected' : ''; ?>>Bank Transfer</option>
                    <option value="cod" <?php echo $filter_payment == 'cod' ? 'selected' : ''; ?>>COD</option>
                    <option value="credit_card" <?php echo $filter_payment == 'credit_card' ? 'selected' : ''; ?>>Credit Card</option>
                </select>
            </div>
            
            <div class="filter-group">
                <label>Type</label>
                <select name="type" onchange="this.form.submit()">
                    <option value="all" <?php echo $filter_type == 'all' ? 'selected' : ''; ?>>All Types</option>
                    <option value="walkin" <?php echo $filter_type == 'walkin' ? 'selected' : ''; ?>>Walk-in</option>
                    <option value="online" <?php echo $filter_type == 'online' ? 'selected' : ''; ?>>Online</option>
                </select>
            </div>
            
            <div class="filter-group">
                <label>Date From</label>
                <input type="date" name="date_from" value="<?php echo htmlspecialchars($date_from); ?>" onchange="this.form.submit()">
            </div>
            
            <div class="filter-group">
                <label>Date To</label>
                <input type="date" name="date_to" value="<?php echo htmlspecialchars($date_to); ?>" onchange="this.form.submit()">
            </div>
            
            <div class="filter-group" style="display: flex; align-items: flex-end; gap: 8px;">
          <a href="sales.php" class="btn btn-secondary">
    <i class="fas fa-redo"></i> Reset
</a>
            </div>
        </div>
    </form>

    <!-- Sales Table -->
    <div class="card">
        <?php if (count($sales) > 0): ?>
        <div style="overflow-x: auto;">
            <table>
                <thead>
                    <tr>
                        <th>Sale Invoice</th>
                        <th>Date & Time</th>
                        <th>Customer</th>
                        <th>Cashier</th>
                        <th>Items</th>
                        <th>Subtotal</th>
                        <th>Discount</th>
                        <th>Total</th>
                        <th>Payment</th>
                        <th>Type</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($sales as $sale): ?>
                    <tr>
                        <td><strong><?php echo htmlspecialchars($sale['Sale_Number']); ?></strong></td>
                        <td>
                            <strong><?php echo date('M d, Y', strtotime($sale['Sale_Date'])); ?></strong><br>
                            <small><?php echo date('h:i A', strtotime($sale['Sale_Date'])); ?></small>
                        </td>
                        <td>
                            <?php if ($sale['FB_Name']): ?>
                                <strong><?php echo htmlspecialchars($sale['FB_Name']); ?></strong><br>
                                <small><?php echo htmlspecialchars($sale['Contact_Number']); ?></small>
                            <?php
        else: ?>
                                <span style="color: #7f8c8d;">Walk-in Customer</span>
                            <?php
        endif; ?>
                        </td>
                        <td><?php echo htmlspecialchars($sale['Cashier_Name']); ?></td>
                        <td><strong style="font-size: 1.1em;"><?php echo $sale['Total_Items']; ?></strong></td>
                        <td>₱<?php echo number_format($sale['Total_Amount'], 2); ?></td>
                        <td class="text-danger">-₱<?php echo number_format($sale['Discount_Amount'], 2); ?></td>
                        <td><strong style="font-size: 1.1em; color: #27ae60;">₱<?php echo number_format($sale['Net_Amount'], 2); ?></strong></td>
                        <td>
                            <span class="payment-badge payment-<?php echo strtolower($sale['Payment_Method']); ?>">
                                <?php echo $sale['Payment_Method']; ?>
                            </span>
                            <?php if ($sale['Reference_Number']): ?>
                            <br><small>Ref: <?php echo htmlspecialchars($sale['Reference_Number']); ?></small>
                            <?php
        endif; ?>
                        </td>
                        <td>
                            <?php if ($sale['is_Online'] == 'Yes'): ?>
                                <span class="type-badge type-online">
                                    <i class="fas fa-globe"></i> Online
                                </span>
                            <?php
        else: ?>
                                <span class="type-badge type-walkin">
                                    <i class="fas fa-walking"></i> Walk-in
                                </span>
                            <?php
        endif; ?>
                        </td>
                        <td>
                            <?php
        $statusClass = '';
        switch ($sale['Status']) {
            case 'COMPLETED':
                $statusClass = 'status-completed';
                break;
            case 'PENDING':
                $statusClass = 'status-pending';
                break;
            case 'CANCELLED':
                $statusClass = 'status-inactive';
                break;
            case 'REFUNDED':
                $statusClass = 'status-badge';
                break;
            case 'VOIDED':
                $statusClass = 'status-voided';
                break;
        }
?>
                            <span class="status-badge <?php echo $statusClass; ?>">
                                <?php echo $sale['Status']; ?>
                            </span>
                        </td>
                        <td>
                            <div class="action-btns">
                                <a href="sales.php?view=<?php echo $sale['Sale_ID']; ?>" class="btn btn-sm btn-info" title="View Details">
                                    <i class="fas fa-eye"></i>
                                </a>
                                <!-- Reprint disabled as per requirement -->
                                <?php if ($sale['Status'] == 'COMPLETED' && ($Role == 'ADMIN')): ?>
                                <!-- <button type="button" class="btn btn-sm btn-danger" onclick="confirmVoid(<?php echo $sale['Sale_ID']; ?>, '<?php echo $sale['Sale_Number']; ?>')" title="Void Sale">
                                    <i class="fas fa-ban"></i>
                                </button> -->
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
            <i class="fas fa-receipt"></i>
            <h3>No Sales Found</h3>
            <p>No sales match your current filters.</p>
        </div>
        <?php
endif; ?>
    </div>

</div>

<!-- SALE DETAILS MODAL -->
<?php if ($viewingSale): ?>
<div id="saleDetailsModal" class="modal" style="display: block;">
    <div class="modal-content" style="max-width: 600px;">
        <div class="modal-header" style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid var(--border-color); padding: 1px 18px;">
            <h2 style="margin: 0; color: var(--text-primary); font-size: 1.25rem;">Sale Details</h2>
            <button class="close-modal" onclick="window.location.href='sales.php'" style="background: none; border: none; font-size: 20px; color: var(--text-secondary); cursor: pointer; transition: color 0.2s;">
                <i class="fas fa-times"></i>
            </button>
        </div>
        
        <div style="padding: 0 15px 15px 15px;">
            <!-- Sale Info -->
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 12px;">
                <div>
                    <h5 style="margin: 0 0 4px 0; color: var(--text-primary); font-size: 0.8rem;">Sale Information</h5>
                    <div style="background: var(--bg-primary); padding: 8px; border-radius: 8px; border: 1px solid var(--border-color); font-size: 0.75rem;">
                        <p><strong>Invoice:</strong> <?php echo htmlspecialchars($viewingSale['Sale_Number']); ?></p>
                        <p style="margin-top: 2px;"><strong>Date:</strong> <?php echo date('M d, Y h:i A', strtotime($viewingSale['Sale_Date'])); ?></p>
                        <p style="margin-top: 2px;"><strong>Cashier:</strong> <?php echo htmlspecialchars($viewingSale['Cashier_Name']); ?></p>
                        <p style="margin-top: 2px;"><strong>Status:</strong> 
                            <span class="status-badge status-<?php echo strtolower($viewingSale['Status']); ?>" style="padding: 1px 6px; font-size: 0.65rem; border-radius: 4px;">
                                <?php echo $viewingSale['Status']; ?>
                            </span>
                        </p>
                    </div>
                </div>
                
                <div>
                    <h5 style="margin: 0 0 4px 0; color: var(--text-primary); font-size: 0.8rem;">Customer Information</h5>
                    <div style="background: var(--bg-primary); padding: 8px; border-radius: 8px; border: 1px solid var(--border-color); font-size: 0.75rem;">
                        <?php if ($viewingSale['FB_Name']): ?>
                            <p><strong>Name:</strong> <?php echo htmlspecialchars($viewingSale['FB_Name']); ?></p>
                            <p style="margin-top: 2px;"><strong>Contact:</strong> <?php echo htmlspecialchars($viewingSale['Contact_Number']); ?></p>
                            <?php if ($viewingSale['FB_Link']): ?>
                            <p style="margin-top: 2px;"><strong>FB:</strong> <a href="<?php echo htmlspecialchars($viewingSale['FB_Link']); ?>" target="_blank">View Profile</a></p>
                            <?php
        endif; ?>
                        <?php
    else: ?>
                            <p style="color: var(--text-secondary);">Walk-in Customer</p>
                        <?php
    endif; ?>
                    </div>
                </div>
            </div>
            
            <!-- Items -->
            <h5 style="margin: 0 0 4px 0; color: var(--text-primary); font-size: 0.8rem;">Items Purchased</h5>
            <div style="overflow-x: auto; margin-bottom: 8px;">
                <table style="font-size: 0.75rem;">
                    <thead>
                        <tr>
                            <th>SKU</th>
                            <th>Product</th>
                            <th>Variant</th>
                            <th>Quantity</th>
                            <th>Price</th>
                            <th>Subtotal</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($viewingSale['items'] as $item): ?>
                        <tr>
                            <td><strong><?php echo htmlspecialchars($item['SKU']); ?></strong></td>
                            <td>
                                <strong><?php echo htmlspecialchars($item['Brand']); ?></strong><br>
                                <small><?php echo htmlspecialchars($item['Product_Name']); ?></small>
                            </td>
                            <td><?php echo htmlspecialchars($item['Size'] . $item['Size_Unit'] . ' / ' . $item['Color_Name']); ?></td>
                            <td><strong><?php echo $item['Quantity']; ?></strong></td>
                            <td>₱<?php echo number_format($item['Price'], 2); ?></td>
                            <td><strong>₱<?php echo number_format($item['Subtotal'], 2); ?></strong></td>
                        </tr>
                        <?php
    endforeach; ?>
                    </tbody>
                </table>
            </div>
            
            <!-- Payment Summary -->
            <div style="background: var(--bg-primary); padding: 10px; border-radius: 8px; border: 1px solid var(--border-color); border-left: 4px solid var(--accent-primary);">
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px; font-size: 0.75rem;">
                    <div>
                        <p><strong>Method:</strong> 
                            <span class="payment-badge payment-<?php echo strtolower($viewingSale['Payment_Method']); ?>" style="padding: 0 6px; font-size: 0.65rem;">
                                <?php echo $viewingSale['Payment_Method']; ?>
                            </span>
                        </p>
                        <?php if (strtoupper($viewingSale['Payment_Method']) !== 'CASH' && !empty($viewingSale['Reference_Number'])): ?>
                            <p style="margin-top: 4px;"><strong>Ref #:</strong> <span style="font-family: monospace; color: var(--text-secondary);"><?php echo htmlspecialchars($viewingSale['Reference_Number']); ?></span></p>
                        <?php
    endif; ?>
                    </div>
                    <div style="text-align: right;">
                        <p><strong>Subtotal:</strong> ₱<?php echo number_format($viewingSale['Total_Amount'], 2); ?></p>
                        <?php if ($viewingSale['Discount_Amount'] > 0): ?>
                        <p><strong>Disc:</strong> <span style="color: var(--status-error);">-₱<?php echo number_format($viewingSale['Discount_Amount'], 2); ?></span></p>
                        <?php
    endif; ?>
                        <p><strong>Total:</strong> <span style="font-size: 1.1rem; color: var(--text-primary); font-weight: 700;">₱<?php echo number_format($viewingSale['Net_Amount'], 2); ?></span></p>
                        <p style="font-size: 0.7rem; color: var(--text-secondary);">Paid: ₱<?php echo number_format($viewingSale['Amount_Paid'], 2); ?> | Change: ₱<?php echo number_format($viewingSale['Change_Amount'], 2); ?></p>
                    </div>
                </div>
            </div>
            
            <!-- <div style="margin-top: 20px; display: flex; gap: 10px; justify-content: flex-end;">
                <button class="btn btn-primary" onclick="window.location.href='sales.php'">
                    <i class="fas fa-times"></i> Close
                </button>
            </div> -->
        </div>
    </div>
</div>
<?php
endif; ?>

<!-- JavaScript -->
<script>
function confirmVoid(saleId, saleNumber) {
    const reason = prompt(`Are you sure you want to VOID Sale #${saleNumber}?\n\nThis will restock the items and cancel the record.\n\nPlease enter reason for voiding:`);
    if (reason && reason.trim() !== "") {
        const form = document.createElement('form');
        form.method = 'POST';
        form.action = 'sales.php';
        
        const actionInput = document.createElement('input');
        actionInput.type = 'hidden';
        actionInput.name = 'action';
        actionInput.value = 'void_sale';
        form.appendChild(actionInput);
        
        const idInput = document.createElement('input');
        idInput.type = 'hidden';
        idInput.name = 'sale_id';
        idInput.value = saleId;
        form.appendChild(idInput);
        
        const reasonInput = document.createElement('input');
        reasonInput.type = 'hidden';
        reasonInput.name = 'reason';
        reasonInput.value = reason;
        form.appendChild(reasonInput);
        
        document.body.appendChild(form);
        form.submit();
    }
}
</script>

<script>
// Live search
const searchInput = document.querySelector('input[name="search"]');
let searchTimer;

searchInput.addEventListener('input', function() {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(function() {
        document.getElementById('filterForm').submit();
    }, 400); // 400ms delay pagkatapos mag-type
});
</script>
<script src="functionality.js"></script>
</body>
</html>