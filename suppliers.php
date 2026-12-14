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

function ensureSupplierIsActiveColumn(PDO $conn): void
{
    try {
        $stmt = $conn->prepare("SHOW COLUMNS FROM supplier LIKE 'Is_Active'");
        $stmt->execute();
        if (!$stmt->fetch(PDO::FETCH_ASSOC)) {
            $conn->exec("ALTER TABLE supplier ADD COLUMN Is_Active TINYINT(1) NOT NULL DEFAULT 1 AFTER Address");
        }
        $conn->exec("UPDATE supplier SET Is_Active = 1 WHERE Is_Active IS NULL");
    } catch (PDOException $e) {
        // Ignore schema-level failures to keep the page usable on older/newer DB setups.
    }
}

ensureSupplierIsActiveColumn($conn);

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
            if (!preg_match('/^639[0-9]{9}$/', $contact_number))
                throw new Exception("Contact number must start with 639 and be 12 digits total.");
            if (!preg_match('/^[^\s@]+@(gmail|yahoo)\.com$/i', $email))
                throw new Exception("Email must end with @gmail.com or @yahoo.com");
            $stmt = $conn->prepare("SELECT Supplier_ID FROM supplier WHERE Supplier_Name = ?");
            $stmt->execute([$supplier_name]);
            if ($stmt->fetch())
                throw new Exception("Supplier with this name already exists");
            $stmt = $conn->prepare("SELECT COUNT(*) FROM supplier WHERE Contact_Number = ?");
            $stmt->execute([$contact_number]);
            if ($stmt->fetchColumn() > 0)
                throw new Exception("Contact number already used.");
            $stmt = $conn->prepare("SELECT COUNT(*) FROM supplier WHERE Email = ?");
            $stmt->execute([$email]);
            if ($stmt->fetchColumn() > 0)
                throw new Exception("Email already used.");
            $stmt = $conn->prepare("INSERT INTO supplier (Supplier_Name, Contact_Number, Email, Address) VALUES (?, ?, ?, ?)");
            $stmt->execute([$supplier_name, $contact_number, $email, $address]);
            $response = ['success' => true, 'message' => 'Supplier added successfully!'];
        } elseif (isset($_POST['update_supplier'])) {
            $supplier_id = intval($_POST['supplier_id']);
            $supplier_name = trim($_POST['supplier_name']);
            $contact_number = trim($_POST['contact_number']);
            $email = trim($_POST['email']);
            $address = trim($_POST['address']);
            if (empty($supplier_name) || empty($contact_number) || empty($email) || empty($address))
                throw new Exception("All fields are required.");
            if (!preg_match('/^639[0-9]{9}$/', $contact_number))
                throw new Exception("Contact number must start with 639 and be 12 digits total.");
            if (!preg_match('/^[^\s@]+@(gmail|yahoo)\.com$/i', $email))
                throw new Exception("Email must end with @gmail.com or @yahoo.com");
            $stmt = $conn->prepare("SELECT Supplier_ID FROM supplier WHERE Supplier_Name = ? AND Supplier_ID != ?");
            $stmt->execute([$supplier_name, $supplier_id]);
            if ($stmt->fetch())
                throw new Exception("Another supplier with this name already exists");
            $stmt = $conn->prepare("SELECT COUNT(*) FROM supplier WHERE Contact_Number = ? AND Supplier_ID != ?");
            $stmt->execute([$contact_number, $supplier_id]);
            if ($stmt->fetchColumn() > 0)
                throw new Exception("Contact number already used.");
            $stmt = $conn->prepare("SELECT COUNT(*) FROM supplier WHERE Email = ? AND Supplier_ID != ?");
            $stmt->execute([$email, $supplier_id]);
            if ($stmt->fetchColumn() > 0)
                throw new Exception("Email already used.");
            $stmt = $conn->prepare("UPDATE supplier SET Supplier_Name = ?, Contact_Number = ?, Email = ?, Address = ? WHERE Supplier_ID = ?");
            $stmt->execute([$supplier_name, $contact_number, $email, $address, $supplier_id]);
            $response = ['success' => true, 'message' => 'Supplier updated successfully!'];
        } elseif (isset($_POST['delete_supplier'])) {
            $supplier_id = intval($_POST['supplier_id']);

            $stmt = $conn->prepare("SELECT Is_Active FROM supplier WHERE Supplier_ID = ?");
            $stmt->execute([$supplier_id]);
            $isActive = (int) $stmt->fetchColumn();
            if ($isActive === 0) {
                throw new Exception("This supplier is already deactivated.");
            }

            $stmt = $conn->prepare("SELECT COUNT(*) FROM purchase_orders WHERE Supplier_ID = ? AND Status IN ('PENDING', 'APPROVED')");
            $stmt->execute([$supplier_id]);
            $activeOrderCount = $stmt->fetchColumn();

            if ($activeOrderCount > 0) {
                throw new Exception("Cannot deactivate supplier while it still has $activeOrderCount pending/approved purchase order(s). Please resolve or complete the related purchase orders first.");
            }

            $stmt = $conn->prepare("UPDATE supplier SET Is_Active = 0 WHERE Supplier_ID = ?");
            $stmt->execute([$supplier_id]);
            $response = ['success' => true, 'message' => 'Supplier deactivated successfully!'];
        } elseif (isset($_POST['activate_supplier'])) {
            $supplier_id = intval($_POST['supplier_id']);

            $stmt = $conn->prepare("SELECT Is_Active FROM supplier WHERE Supplier_ID = ?");
            $stmt->execute([$supplier_id]);
            $isActive = (int) $stmt->fetchColumn();
            if ($isActive === 1) {
                throw new Exception("This supplier is already active.");
            }

            $stmt = $conn->prepare("UPDATE supplier SET Is_Active = 1 WHERE Supplier_ID = ?");
            $stmt->execute([$supplier_id]);
            $response = ['success' => true, 'message' => 'Supplier activated successfully!'];
        } elseif (isset($_POST['check_supplier_unique'])) {
            $field = $_POST['field'] ?? '';
            $value = trim($_POST['value'] ?? '');
            $exclude = (int) ($_POST['exclude'] ?? 0);
            $allowed = ['Supplier_Name', 'Contact_Number', 'Email'];
            $response = ['success' => true, 'exists' => false, 'message' => ''];
            if (!in_array($field, $allowed, true)) {
                $response['message'] = 'Invalid field.';
            } elseif ($value !== '') {
                $sql = "SELECT COUNT(*) FROM supplier WHERE `$field` = ?";
                $params = [$value];
                if ($exclude > 0) {
                    $sql .= " AND Supplier_ID != ?";
                    $params[] = $exclude;
                }
                $stmt = $conn->prepare($sql);
                $stmt->execute($params);
                if ($stmt->fetchColumn() > 0) {
                    $response['exists'] = true;
                    $response['message'] = 'This ' . strtolower(str_replace('_', ' ', $field)) . ' is already used.';
                }
            }
        }
    } catch (Exception $e) {
        $response['message'] = $e->getMessage();
    }
    echo json_encode($response);
    exit;
}

// ========== FETCH DATA ==========

// Pagination
$per_page = 10;
$page = max(1, intval($_GET['page'] ?? 1));

// Get search filter
$search = trim($_GET['search'] ?? '');

// Build WHERE clause
$whereConditions = ["1=1"];
$params = [];

if ($search !== '') {
    $whereConditions[] = "(s.Supplier_Name LIKE :search OR s.Contact_Number LIKE :search OR s.Email LIKE :search OR s.Address LIKE :search)";
    $params[':search'] = "%$search%";
}

$whereSQL = implode(" AND ", $whereConditions);

// Fetch Suppliers with statistics & pagination
try {
    // Count total records for pagination
    $countSql = "SELECT COUNT(*) FROM supplier s WHERE $whereSQL";
    $countStmt = $conn->prepare($countSql);
    $countStmt->execute($params);
    $totalRecords = (int) $countStmt->fetchColumn();
    $totalPages = max(1, (int) ceil($totalRecords / $per_page));
    $page = min($page, $totalPages);
    $offset = ($page - 1) * $per_page;

    $sql = "
        SELECT 
            s.*,
            COALESCE(pos.Total_Orders, 0) as Total_Orders,
            COALESCE(pos.Pending_Orders, 0) as Pending_Orders,
            COALESCE(pos.Approved_Orders, 0) as Approved_Orders,
            COALESCE(pos.Completed_Orders, 0) as Completed_Orders,
            COALESCE(pos.Total_Spent, 0) as Total_Spent,
            pos.Last_Order_Date
        FROM supplier s
        LEFT JOIN (
            SELECT
                po.Supplier_ID,
                COUNT(DISTINCT CASE WHEN po.Status NOT IN ('REJECTED', 'CANCELLED') THEN po.PO_Number END) as Total_Orders,
                COUNT(DISTINCT CASE WHEN po.Status = 'PENDING' THEN po.PO_Number END) as Pending_Orders,
                COUNT(DISTINCT CASE WHEN po.Status = 'APPROVED' THEN po.PO_Number END) as Approved_Orders,
                COUNT(DISTINCT CASE WHEN po.Status = 'RECEIVED' THEN po.PO_Number END) as Completed_Orders,
                COALESCE(SUM(po.Cost_Price * COALESCE(po.Quantity_Received, 0)), 0) as Total_Spent,
                MAX(po.Order_Date) as Last_Order_Date
            FROM purchase_orders po
            GROUP BY po.Supplier_ID
        ) pos ON s.Supplier_ID = pos.Supplier_ID
        WHERE $whereSQL
        ORDER BY s.Supplier_Name ASC
        LIMIT {$per_page} OFFSET {$offset}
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
    $totalOrders = $conn->query("SELECT COUNT(DISTINCT PO_Number) FROM purchase_orders WHERE Status NOT IN ('REJECTED', 'CANCELLED')")->fetchColumn();
    $totalSpent = $conn->query("SELECT COALESCE(SUM(Cost_Price * COALESCE(Quantity_Received, 0)), 0) FROM purchase_orders")->fetchColumn();

} catch (PDOException $e) {
    $suppliers = [];
    $totalRecords = 0;
    $totalPages = 1;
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
    <style>
        html,
        body.suppliers-page {
            height: 100vh !important;
            max-height: 100vh !important;
            overflow: hidden !important;
            margin: 0 !important;
        }

        body.suppliers-page .main-content {
            height: 100vh !important;
            max-height: 100vh !important;
            overflow: hidden !important;
            padding: 8px 18px !important;
            box-sizing: border-box !important;
            display: flex !important;
            flex-direction: column !important;
        }

        body.suppliers-page .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 12px;
            margin-bottom: 16px;
        }



        body.suppliers-page .card {
            background: transparent !important;
            border: none !important;
            box-shadow: none !important;
            padding: 0 !important;
            margin-bottom: 0;
            flex: 1;
            min-height: 0;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
        }

        body.suppliers-page .table-wrap {
            overflow-x: auto;
            overflow-y: auto;
            flex: 1;
        }

        body.suppliers-page table th {
            padding: 5px 6px;
            font-size: 10px;
            text-transform: uppercase;
        }

        body.suppliers-page table td {
            padding: 4px 6px;
            font-size: 11px;
        }

        .field-msg {
            font-size: 11px;
            min-height: 14px;
            margin-top: 4px;
            color: #e74c3c;
            line-height: 1.25;
        }

        .field-msg.ok {
            color: #27ae60;
        }

        .conf-summary {
            padding: 6px 25px 20px;
        }

        .conf-summary .conf-row {
            display: flex;
            gap: 12px;
            padding: 8px 12px;
            border-radius: 6px;
            margin-bottom: 6px;
            background: rgba(127, 140, 141, 0.08);
        }

        .conf-summary .conf-row label {
            font-size: 10px;
            color: var(--text-secondary);
            text-transform: uppercase;
            letter-spacing: 0.05em;
            width: 105px;
            flex: 0 0 105px;
            padding-top: 2px;
        }

        .conf-summary .conf-row span {
            font-size: 12px;
            color: var(--text-primary);
            word-break: break-word;
        }

        #supplierDetailsContent .supplier-details-layout {
            grid-template-columns: minmax(0, 1fr) minmax(0, 1.3fr);
        }

        #supplierDetailsContent .supplier-insights-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 8px;
        }

        #supplierDetailsContent .supplier-insight-card {
            min-width: 0;
            box-sizing: border-box;
        }

        #supplierDetailsContent .supplier-insight-total {
            background: linear-gradient(135deg, #fff1f0, #ffffff) !important;
            border: 1px solid #c11b17 !important;
            box-shadow: 0 4px 14px rgba(193, 27, 23, 0.14);
        }

        #supplierDetailsContent .supplier-insight-total-label {
            color: #a31512 !important;
            font-weight: 700;
            letter-spacing: 0.06em;
        }

        #supplierDetailsContent .supplier-insight-total-value {
            color: #a31512 !important;
            font-size: 24px !important;
            line-height: 1.1;
        }

        [data-theme='dark'] #supplierDetailsContent .supplier-insight-total {
            background: linear-gradient(135deg, #3b1b1b, #261616) !important;
            border-color: #e04b45 !important;
            box-shadow: 0 4px 16px rgba(224, 75, 69, 0.2);
        }

        [data-theme='dark'] #supplierDetailsContent .supplier-insight-total-label,
        [data-theme='dark'] #supplierDetailsContent .supplier-insight-total-value {
            color: #ffaaa5 !important;
        }

        @media (max-width: 560px) {
            #supplierDetailsContent .supplier-details-layout {
                grid-template-columns: minmax(0, 1fr) !important;
            }
        }

        @media (max-width: 360px) {
            #supplierDetailsContent .supplier-insights-grid {
                grid-template-columns: minmax(0, 1fr);
            }
        }

        /* Suppliers Module - Edit Action Button */
        body.suppliers-page .btn-action-edit,
        .suppliers-page .action-btns .btn-action-edit {
            background-color: #c11b17 !important;
            background-image: none !important;
            border-color: #a31512 !important;
        }

        body.suppliers-page .btn-action-edit svg,
        body.suppliers-page .btn-action-edit i,
        .suppliers-page .action-btns .btn-action-edit svg,
        .suppliers-page .action-btns .btn-action-edit i {
            color: #EEEEEE !important;
            fill: #EEEEEE !important;
        }

        body.suppliers-page .btn-action-edit:hover,
        .suppliers-page .action-btns .btn-action-edit:hover {
            background-color: #a31512 !important;
            border-color: #8b0000 !important;
        }

        body.suppliers-page .btn-action-edit:hover svg,
        body.suppliers-page .btn-action-edit:hover i,
        .suppliers-page .action-btns .btn-action-edit:hover svg,
        .suppliers-page .action-btns .btn-action-edit:hover i {
            color: #ffffff !important;
            fill: #ffffff !important;
        }

        [data-theme='dark'] body.suppliers-page .btn-action-edit,
        [data-theme='dark'] .suppliers-page .action-btns .btn-action-edit {
            background-color: #c11b17 !important;
            background-image: none !important;
            border-color: #a31512 !important;
        }

        [data-theme='dark'] body.suppliers-page .btn-action-edit svg,
        [data-theme='dark'] body.suppliers-page .btn-action-edit i,
        [data-theme='dark'] .suppliers-page .action-btns .btn-action-edit svg,
        [data-theme='dark'] .suppliers-page .action-btns .btn-action-edit i {
            color: #EEEEEE !important;
            fill: #EEEEEE !important;
        }

        [data-theme='dark'] body.suppliers-page .btn-action-edit:hover,
        [data-theme='dark'] .suppliers-page .action-btns .btn-action-edit:hover {
            background-color: #a31512 !important;
            border-color: #8b0000 !important;
        }
    </style>
</head>

<body class="suppliers-page">

    <?php include 'includes/sidebar.php'; ?>

    <div class="main-content">
        <!-- Page Header -->
        <div class="page-header">
            <div class="header-left">
                <form method="GET" action="suppliers.php" class="header-search-form" onsubmit="event.preventDefault(); window.location.href='suppliers.php?search='+encodeURIComponent(this.querySelector('input[name=\'search\']').value)+'&page=1';">
                    <div class="header-search-wrap">
                        <svg class="header-search-icon" xmlns="http://www.w3.org/2000/svg" height="18px" viewBox="0 -960 960 960" width="18px" fill="currentColor"><path d="M784-120 532-372q-30 24-69 38t-83 14q-109 0-184.5-75.5T120-580q0-109 75.5-184.5T380-840q109 0 184.5 75.5T640-580q0 44-14 83t-38 69l252 252-56 56ZM380-400q75 0 127.5-52.5T560-580q0-75-52.5-127.5T380-760q-75 0-127.5 52.5T200-580q0 75 52.5 127.5T380-400Z"/></svg>
                        <input type="text" name="search" class="header-search-input" placeholder="Search suppliers, contact, email..."
                            value="<?php echo htmlspecialchars($search); ?>" oninput="liveSearch()">
                        <?php if (!empty($search)): ?>
                            <a href="suppliers.php" class="header-search-clear" title="Clear search">
                                <svg xmlns="http://www.w3.org/2000/svg" height="16px" viewBox="0 -960 960 960" width="16px" fill="currentColor"><path d="m256-200-56-56 224-224-224-224 56-56 224 224 224-224 56 56-224 224 224 224-56 56-224-224-224 224Z"/></svg>
                            </a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
            <h1 class="page-title">Suppliers</h1>
            <div class="header-right">
                <?php include 'includes/notif_bell.php'; ?>
                <div class="user-profile-section user-header-info">
                    <?php include 'includes/theme_toggle.php'; ?>
                    <div class="user-profile-details">
                        <span class="user-role <?php echo strtolower(str_replace(' ', '_', $Role)); ?>"><?php echo htmlspecialchars(str_replace('_', ' ', $Role)); ?></span>
                        <span class="user-name"><?php echo htmlspecialchars($First_Name . ' ' . $Last_Name); ?></span>
                    </div>
                    <div class="user-avatar-circle <?php echo strtolower(str_replace(' ', '_', $Role)); ?>">
                        <i class="fas fa-user"></i>
                    </div>
                </div>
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
        <h2 class="section-title"><i class="fas fa-truck"></i> Suppliers Overview</h2>
        <div class="stats-grid">
            <div class="stat-box totalsuppliers">
                <div class="number"><?php echo $totalSuppliers; ?></div>
                <h3>Total Suppliers</h3>
            </div>
            <div class="stat-box activesuppliers" title="Active suppliers in the last 3 months">
                <div class="number"><?php echo $activeSuppliers; ?></div>
                <h3>Active Suppliers</h3>
            </div>
            <div class="stat-box totalorders">
                <div class="number"><?php echo $totalOrders; ?></div>
                <h3>Total Orders</h3>
            </div>
            <div class="stat-box value">
                <div class="number">₱<?php echo number_format($totalSpent, 2); ?></div>
                <h3>Total Purchase Order</h3>
            </div>
        </div>

        <!-- Search & Filters -->
        <h2 class="section-title"><i class="fas fa-address-book"></i> Supplier Directory &amp; Management</h2>
        <div class="suppliers-actions-bar">
            <button type="button" onclick="openAddModal()" class="btn btn-primary">
               <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M440-440H200v-80h240v-240h80v240h240v80H520v240h-80v-240Z"/></svg> Add Supplier
            </button>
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
                                <th>Pending</th>
                                <th>Approved</th>
                                <th>Completed</th>
                                <th>Total Orders</th>
                                <th>Total Purchase Order</th>
                                <th>Last Order</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($suppliers as $supplier): ?>
                                <tr>
                                    <td>
                                        <strong style="font-size: 1.1em; color: var(--text-primary);">
                                            <?php echo htmlspecialchars($supplier['Supplier_Name']); ?>
                                        </strong>
                                    </td>
                                    <td>
                                        <?php if ($supplier['Contact_Number']): ?>
                                            <div><i class="fas fa-phone" style="color: #3498db;"></i>
                                                <?php echo htmlspecialchars($supplier['Contact_Number']); ?></div>
                                            <?php
                                        endif; ?>
                                        <?php if ($supplier['Email']): ?>
                                            <div><i class="fas fa-envelope" style="color: #e74c3c;"></i>
                                                <?php echo htmlspecialchars($supplier['Email']); ?></div>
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
                                            <span class="status-badge status-active">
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
                                        <strong style="font-size: 1.1em;">
                                            <?php echo $supplier['Total_Orders']; ?>
                                        </strong>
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
                                                <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M607.5-372.5Q660-425 660-500t-52.5-127.5Q555-680 480-680t-127.5 52.5Q300-575 300-500t52.5 127.5Q405-320 480-320t127.5-52.5Zm-204-51Q372-455 372-500t31.5-76.5Q435-608 480-608t76.5 31.5Q588-545 588-500t-31.5 76.5Q525-392 480-392t-76.5-31.5ZM214-281.5Q94-363 40-500q54-137 174-218.5T480-800q146 0 266 81.5T920-500q-54 137-174 218.5T480-200q-146 0-266-81.5ZM480-500Zm207.5 160.5Q782-399 832-500q-50-101-144.5-160.5T480-720q-113 0-207.5 59.5T128-500q50 101 144.5 160.5T480-280q113 0 207.5-59.5Z"/></svg>
                                            </button>
                                            <button class="btn btn-sm btn-action-edit"
                                                onclick="editSupplier(<?php echo $supplier['Supplier_ID']; ?>)" title="Edit">
                                                <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M200-200h57l391-391-57-57-391 391v57Zm-80 80v-170l528-527q12-11 26.5-17t30.5-6q16 0 31 6t26 18l55 56q12 11 17.5 26t5.5 30q0 16-5.5 30.5T817-647L290-120H120Zm640-584-56-56 56 56Zm-141 85-28-29 57 57-29-28Z"/></svg>
                                            </button>
                                            <?php if ($supplier['Is_Active'] == 1): ?>
                                                <button class="btn btn-sm btn-danger"
                                                    onclick="deleteSupplier(<?php echo $supplier['Supplier_ID']; ?>, '<?php echo htmlspecialchars(addslashes($supplier['Supplier_Name'])); ?>', <?php echo $supplier['Total_Orders']; ?>)"
                                                    title="Deactivate">
                                                    <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M791-55 686-160H160v-112q0-34 17.5-62.5T224-378q45-23 91.5-37t94.5-21L55-791l57-57 736 736-57 57ZM240-240h366L486-360h-6q-56 0-111 13.5T260-306q-9 5-14.5 14t-5.5 20v32Zm496-138q29 14 46 42.5t18 61.5L666-408q18 7 35.5 14t34.5 16ZM568-506l-59-59q23-9 37-29.5t14-45.5q0-33-23.5-56.5T480-720q-25 0-45.5 14T405-669l-59-59q23-34 58-53t76-19q66 0 113 47t47 113q0 41-19 76t-53 58Zm38 266H240h366ZM457-617Z"/></svg>
                                                </button>
                                            <?php else: ?>
                                                <button class="btn btn-sm btn-success"
                                                    onclick="activateSupplier(<?php echo $supplier['Supplier_ID']; ?>, '<?php echo htmlspecialchars(addslashes($supplier['Supplier_Name'])); ?>')"
                                                    title="Activate">
                                                    <i class="fas fa-user-slash"></i>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                                <?php
                            endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Pagination Footer -->
                <?php if ($totalPages > 1): ?>
                    <?php $searchQuery = !empty($search) ? '&search=' . urlencode($search) : ''; ?>
                    <div
                        style="display:flex; justify-content:space-between; align-items:center; margin-top:8px; padding-top:8px; border-top:1px solid var(--border-color);">
                        <span style="font-size:12px; color:var(--text-secondary);">
                            Page <?php echo $page; ?> of <?php echo $totalPages; ?> (Total: <?php echo $totalRecords; ?>
                            suppliers)
                        </span>
                        <div style="display:flex; gap:4px; flex-wrap:wrap;">
                            <?php if ($page > 1): ?>
                                <a href="?page=<?php echo $page - 1; ?><?php echo $searchQuery; ?>"
                                    style="display:inline-flex;align-items:center;justify-content:center;min-width:30px;height:26px;padding:0 7px;border:1px solid var(--border-color);border-radius:5px;font-size:11px;color:var(--text-primary);text-decoration:none;background:var(--bg-primary);">&laquo;
                                    Prev</a>
                            <?php endif; ?>
                            <?php
                            $range = 2;
                            $start_pg = max(1, $page - $range);
                            $end_pg = min($totalPages, $page + $range);
                            if ($start_pg > 1): ?>
                                <a href="?page=1<?php echo $searchQuery; ?>"
                                    style="display:inline-flex;align-items:center;justify-content:center;min-width:30px;height:26px;padding:0 7px;border:1px solid var(--border-color);border-radius:5px;font-size:11px;color:var(--text-primary);text-decoration:none;background:var(--bg-primary);">1</a>
                                <?php if ($start_pg > 2): ?><span
                                        style="padding:0 3px;line-height:26px;font-size:11px;color:var(--text-secondary);">…</span><?php endif; ?>
                            <?php endif; ?>
                            <?php for ($pg = $start_pg; $pg <= $end_pg; $pg++): ?>
                                <a href="?page=<?php echo $pg; ?><?php echo $searchQuery; ?>"
                                    style="display:inline-flex;align-items:center;justify-content:center;min-width:30px;height:26px;padding:0 7px;border:1px solid <?php echo $pg === $page ? '#e74c3c' : 'var(--border-color)'; ?>;border-radius:5px;font-size:11px;color:<?php echo $pg === $page ? '#fff' : 'var(--text-primary)'; ?>;text-decoration:none;background:<?php echo $pg === $page ? '#e74c3c' : 'var(--bg-primary)'; ?>;font-weight:<?php echo $pg === $page ? '700' : 'normal'; ?>;">
                                    <?php echo $pg; ?>
                                </a>
                            <?php endfor; ?>
                            <?php if ($end_pg < $totalPages): ?>
                                <?php if ($end_pg < $totalPages - 1): ?><span
                                        style="padding:0 3px;line-height:26px;font-size:11px;color:var(--text-secondary);">…</span><?php endif; ?>
                                <a href="?page=<?php echo $totalPages; ?><?php echo $searchQuery; ?>"
                                    style="display:inline-flex;align-items:center;justify-content:center;min-width:30px;height:26px;padding:0 7px;border:1px solid var(--border-color);border-radius:5px;font-size:11px;color:var(--text-primary);text-decoration:none;background:var(--bg-primary);"><?php echo $totalPages; ?></a>
                            <?php endif; ?>
                            <?php if ($page < $totalPages): ?>
                                <a href="?page=<?php echo $page + 1; ?><?php echo $searchQuery; ?>"
                                    style="display:inline-flex;align-items:center;justify-content:center;min-width:30px;height:26px;padding:0 7px;border:1px solid var(--border-color);border-radius:5px;font-size:11px;color:var(--text-primary);text-decoration:none;background:var(--bg-primary);">Next
                                    &raquo;</a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>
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
        <div class="modal-content">
            <div class="modal-header">
                <h2>Add New Supplier</h2>
                <span class="close" onclick="closeAddModal()">&times;</span>
            </div>
            <div class="modal-message"></div>
            <form id="addSupplierForm" onsubmit="submitAddSupplier(event)">
                <input type="hidden" name="add_supplier" value="1">

                <div class="form-group">
                    <label>Supplier Name *</label>
                    <input type="text" name="supplier_name" id="add_supplier_name" required placeholder="Enter supplier name"
                        oninput="validateSupplierNameLive(this)">
                    <div class="field-msg" id="add_name_msg"></div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Contact Number *</label>
                        <input type="text" name="contact_number" id="add_contact_number" required placeholder="639XX XXX XXXX"
                            oninput="validateContactLive(this, 'add')">
                        <div class="field-msg" id="add_contact_num_msg"></div>
                    </div>

                    <div class="form-group">
                        <label>Email *</label>
                        <input type="email" name="email" id="add_email" required placeholder="supplier@gmail.com / @yahoo.com"
                            oninput="validateEmailLive(this, 'add')">
                        <div class="field-msg" id="add_email_msg"></div>
                    </div>
                </div>

                <div class="form-group">
                    <label>Address *</label>
                    <textarea name="address" id="add_address" rows="3" required placeholder="Complete address..."></textarea>
                </div>

                <div style="display: flex; justify-content: flex-end; gap: 10px; margin-top: 18px;">
                    <button type="button" class="btn btn-secondary" onclick="closeAddModal()" style="padding: 7px 18px; font-size: 12px; border-radius: 24px; min-width: 90px;">Cancel</button>
                    <button type="submit" class="btn btn-primary" style="padding: 7px 22px; font-size: 12px; font-weight: 600; border-radius: 24px; min-width: 125px;">
                        Add Supplier
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- EDIT SUPPLIER MODAL -->
    <div id="editModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Edit Supplier</h2>
                <span class="close" onclick="closeEditModal()">&times;</span>
            </div>
            <div class="modal-message"></div>
            <form id="editSupplierForm" onsubmit="submitEditSupplier(event)">
                <input type="hidden" name="update_supplier" value="1">
                <input type="hidden" name="supplier_id" id="edit_supplier_id">

                <div class="form-group">
                    <label>Supplier Name *</label>
                    <input type="text" name="supplier_name" id="edit_supplier_name" required
                        oninput="validateSupplierNameLive(this)">
                    <div class="field-msg" id="edit_name_msg"></div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Contact Number *</label>
                        <input type="text" name="contact_number" id="edit_contact_number" required
                            oninput="validateContactLive(this, 'edit')">
                        <div class="field-msg" id="edit_contact_num_msg"></div>
                    </div>

                    <div class="form-group">
                        <label>Email *</label>
                        <input type="email" name="email" id="edit_email" required
                            oninput="validateEmailLive(this, 'edit')">
                        <div class="field-msg" id="edit_email_msg"></div>
                    </div>
                </div>

                <div class="form-group">
                    <label>Address *</label>
                    <textarea name="address" id="edit_address" rows="3" required></textarea>
                </div>

                <div style="display: flex; justify-content: flex-end; gap: 10px; margin-top: 18px;">
                    <button type="button" class="btn btn-secondary" onclick="closeEditModal()" style="padding: 7px 18px; font-size: 12px; border-radius: 24px; min-width: 90px;">Cancel</button>
                    <button type="submit" id="editSupplierSubmit" class="btn btn-primary" disabled style="padding: 7px 22px; font-size: 12px; font-weight: 600; border-radius: 24px; min-width: 125px;">
                        <i class="fas fa-save"></i> Save Update
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- VIEW SUPPLIER DETAILS MODAL -->
    <div id="viewModal" class="modal">
        <div class="modal-content" style="max-width: 560px;">
            <div class="modal-header">
                <h2 id="view_supplier_name">Supplier Details</h2>
                <span class="close" onclick="closeViewModal()">&times;</span>
            </div>
            <div id="supplierDetailsContent" style="padding: 16px; overflow-y: visible;">
                <div style="text-align: center; padding: 40px; color: #95a5a6;">
                    <i class="fas fa-spinner fa-spin" style="font-size: 2em;"></i>
                    <p>Loading supplier details...</p>
                </div>
            </div>
        </div>
    </div>

    <!-- DELETE CONFIRMATION MODAL -->
    <div id="deleteModal" class="modal">
        <div class="modal-content" style="max-width: 450px; text-align: center; padding: 40px 30px !important;">
            <div class="modal-message"></div>
            <div id="deleteModalContent">
                <i class="fas fa-exclamation-triangle"
                    style="font-size: 60px; color: #e74c3c; margin-bottom: 25px;"></i>
                <h2 style="margin-bottom: 15px; font-size: 24px;">Deactivate Supplier?</h2>
                <p style="margin-bottom: 30px; line-height: 1.6;">Are you sure you want to deactivate <span
                        id="delete_supplier_name_display" style="font-weight: 600;"></span>? This supplier will no
                    longer appear in purchase order choices, but the historical records remain.</p>

                <div style="display: flex; gap: 15px; justify-content: center;">
                    <button type="button" class="btn btn-secondary" onclick="closeDeleteModal()"
                        style="padding: 12px 25px; border-radius: 8px;">Cancel</button>
                    <button type="button" class="btn btn-danger" onclick="confirmDeleteSupplier()"
                        style="padding: 12px 25px; border-radius: 8px; background: #e74c3c !important;">Deactivate
                        Supplier</button>
                </div>
            </div>
            <div id="deleteModalPending" style="display: none;">
                <i class="fas fa-ban" style="font-size: 60px; color: #f39c12; margin-bottom: 25px;"></i>
                <h2 style="margin-bottom: 15px; font-size: 24px;">Cannot Deactivate</h2>
                <p id="delete_block_reason" style="margin-bottom: 30px; line-height: 1.6;"></p>
                <button type="button" class="btn btn-secondary" onclick="closeDeleteModal()"
                    style="padding: 12px 25px; border-radius: 8px; width: 100%;">I Understand</button>
            </div>
        </div>
    </div>

    <!-- ADD SUPPLIER CONFIRMATION MODAL -->
    <div id="supplierConfirmModal" class="modal">
        <div class="modal-content" style="max-width: 460px;">
            <div class="modal-header">
                <h2>Confirm Add Supplier</h2>
                <span class="close" onclick="closeSupplierConfirm()">&times;</span>
            </div>
            <div id="supplierConfirmBody"></div>
            <div style="display: flex; gap: 15px; justify-content: center; padding: 0 25px 25px;">
                <button type="button" id="supplierConfirmNo" class="btn btn-secondary" onclick="closeSupplierConfirm()"
                    style="padding: 12px 40px; border-radius: 8px;">No</button>
                <button type="button" id="supplierConfirmYes" class="btn btn-primary" onclick="confirmAddSupplier()"
                    style="padding: 12px 40px; border-radius: 8px;">Yes</button>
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
            supplierSearchTimer = setTimeout(function () {
                const searchVal = document.querySelector('input[name="search"]').value;
                window.location.href = 'suppliers.php?search=' + encodeURIComponent(searchVal) + '&page=1';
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

            if (isSuccess) {
                setTimeout(() => {
                    window.location.reload();
                }, 1500);
            }
        }

        // ---- Live field validation helpers ----
        function checkContact(v) {
            const digits = String(v || '').replace(/\D/g, '');
            if (digits.length === 0) return 'Contact number is required.';
            if (!digits.startsWith('639')) return 'Contact number must start with 639.';
            if (digits.length !== 12) return 'Contact number must be 12 digits total (639 + 9 digits).';
            return '';
        }

        function checkEmail(v) {
            const val = String(v || '').trim();
            if (!val) return 'Email is required.';
            if (!/^[^\s@]+@(gmail|yahoo)\.com$/i.test(val))
                return 'Email must end with @gmail.com or @yahoo.com';
            return '';
        }

        let fieldMsgTimers = {};

        function setFieldMsg(msgId, text, ok) {
            const el = document.getElementById(msgId);
            if (!el) return;
            clearTimeout(fieldMsgTimers[msgId]);
            el.textContent = text;
            el.classList.toggle('ok', !!ok);
            if (text) {
                fieldMsgTimers[msgId] = setTimeout(function () {
                    el.textContent = '';
                    el.classList.remove('ok');
                }, 3000);
            }
            return !!ok;
        }

        // ---- Unique live verification ----
        let uniqTimers = {};
        const uniqResults = {
            add: { name: true, contact: true, email: true },
            edit: { name: true, contact: true, email: true }
        };

        function checkUniqueness(prefix, field) {
            const input = document.getElementById(prefix + '_' +
                (field === 'name' ? 'supplier_name' : field === 'contact' ? 'contact_number' : 'email'));
            const dbField = { name: 'Supplier_Name', contact: 'Contact_Number', email: 'Email' }[field];
            const exclude = prefix === 'edit' ? (parseInt(document.getElementById('edit_supplier_id').value) || 0) : 0;
            return fetch('suppliers.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Content-Type': 'application/x-www-form-urlencoded' },
                body: 'ajax=1&check_supplier_unique=1&field=' + encodeURIComponent(dbField) +
                    '&value=' + encodeURIComponent(input.value.trim()) + '&exclude=' + exclude
            })
                .then(r => r.json())
                .then(d => {
                    uniqResults[prefix][field] = !d.exists;
                    return !d.exists;
                })
                .catch(() => { uniqResults[prefix][field] = true; return true; });
        }

        function liveUniqueField(input, prefix, field, msgId, notFoundMsg) {
            const val = input.value.trim();
            if (!val) { setFieldMsg(msgId, '', false); return; }
            clearTimeout(uniqTimers[msgId]);
            uniqTimers[msgId] = setTimeout(() => {
                checkUniqueness(prefix, field).then(ok => {
                    setFieldMsg(msgId, ok ? 'Looks good!' : notFoundMsg, ok);
                });
            }, 400);
        }

        function validateSupplierNameLive(input) {
            const prefix = input.id.startsWith('add_') ? 'add' : 'edit';
            if (String(input.value || '').trim() === '') {
                setFieldMsg(prefix + '_name_msg', '', false);
                return;
            }
            clearTimeout(uniqTimers[prefix + '_name_msg']);
            liveUniqueField(input, prefix, 'name', prefix + '_name_msg', 'Supplier name already used.');
        }

        function validateContactLive(input, prefix) {
            const digits = String(input.value || '').replace(/[^0-9]/g, '');
            input.value = digits.length > 12 ? digits.slice(0, 12) : digits;
            const err = checkContact(digits);
            const msgId = prefix + '_contact_num_msg';
            if (err) { clearTimeout(uniqTimers[msgId]); setFieldMsg(msgId, err, false); return; }
            liveUniqueField(input, prefix, 'contact', msgId, 'Contact number already used.');
        }

        function validateEmailLive(input, prefix) {
            const err = checkEmail(input.value);
            const msgId = prefix + '_email_msg';
            if (err) { clearTimeout(uniqTimers[msgId]); setFieldMsg(msgId, err, false); return; }
            liveUniqueField(input, prefix, 'email', msgId, 'Email already used.');
        }

        function validateAddFields() {
            const form = document.getElementById('addSupplierForm');
            const name = form.querySelector('[name="supplier_name"]').value.trim();
            const address = form.querySelector('[name="address"]').value.trim();
            if (!name || !address) return 'All fields are required.';
            const cErr = checkContact(form.querySelector('[name="contact_number"]').value);
            if (cErr) return cErr;
            const eErr = checkEmail(form.querySelector('[name="email"]').value);
            if (eErr) return eErr;
            return '';
        }

        // ---- Confirm Modal ----
        let pendingAddForm = null;

        function showSupplierConfirm(summaryHtml) {
            document.getElementById('supplierConfirmBody').innerHTML = summaryHtml;
            document.getElementById('supplierConfirmModal').style.display = 'block';
            document.body.style.overflow = 'hidden';
        }

        function closeSupplierConfirm() {
            document.getElementById('supplierConfirmModal').style.display = 'none';
            document.body.style.overflow = pendingAddForm ? 'hidden' : 'auto';
        }

        function resetConfirmButtons() {
            const yesBtn = document.getElementById('supplierConfirmYes');
            const noBtn = document.getElementById('supplierConfirmNo');
            yesBtn.dataset.busy = '';
            yesBtn.disabled = false;
            yesBtn.innerHTML = '<i class="fas fa-check"></i> Yes';
            noBtn.disabled = false;
        }

        function confirmAddSupplier() {
            const yesBtn = document.getElementById('supplierConfirmYes');
            if (yesBtn.dataset.busy) return;
            yesBtn.dataset.busy = '1';
            yesBtn.disabled = true;
            yesBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Adding...';
            document.getElementById('supplierConfirmNo').disabled = true;

            const form = pendingAddForm;
            const formData = new FormData(form);
            formData.append('ajax', '1');

            fetch('suppliers.php', {
                method: 'POST',
                body: formData
            })
                .then(res => res.json())
                .then(data => {
                    resetConfirmButtons();
                    document.getElementById('supplierConfirmModal').style.display = 'none';
                    document.body.style.overflow = 'auto';
                    if (data.success) {
                        form.reset();
                        form.querySelectorAll('.field-msg').forEach(el => { el.textContent = ''; el.classList.remove('ok'); });
                        showModalMessage('addModal', data.message, true);
                    } else {
                        showModalMessage('addModal', data.message, false);
                    }
                })
                .catch(() => {
                    resetConfirmButtons();
                    document.getElementById('supplierConfirmModal').style.display = 'none';
                    document.body.style.overflow = 'auto';
                    showModalMessage('addModal', 'Connection error. Please try again.', false);
                });
        }

        // Add Supplier AJAX
        function submitAddSupplier(e) {
            e.preventDefault();
            const err = validateAddFields();
            if (err) {
                showModalMessage('addModal', err, false);
                return;
            }

            const form = e.target;
            Promise.all([
                checkUniqueness('add', 'name'),
                checkUniqueness('add', 'contact'),
                checkUniqueness('add', 'email')
            ]).then(unique => {
                if (!unique[0]) {
                    showModalMessage('addModal', 'Supplier name already exists.', false);
                    return;
                }
                if (!unique[1]) {
                    showModalMessage('addModal', 'Contact number already used.', false);
                    return;
                }
                if (!unique[2]) {
                    showModalMessage('addModal', 'Email already used.', false);
                    return;
                }

                const name = form.querySelector('[name="supplier_name"]').value.trim();
                const contact = form.querySelector('[name="contact_number"]').value.trim();
                const email = form.querySelector('[name="email"]').value.trim();
                const address = form.querySelector('[name="address"]').value.trim();
                pendingAddForm = form;

                const escapeHtml = function (str) {
                    return String(str).replace(/[&<>"']/g, function (m) {
                        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m];
                    });
                };

                showSupplierConfirm(`
                    <div class="conf-summary">
                        <div class="conf-row"><label>Supplier Name</label><span>${escapeHtml(name)}</span></div>
                        <div class="conf-row"><label>Contact Number</label><span>${contact}</span></div>
                        <div class="conf-row"><label>Email</label><span>${escapeHtml(email)}</span></div>
                        <div class="conf-row"><label>Address</label><span>${escapeHtml(address)}</span></div>
                    </div>
                `);
            });
        }

        let editSupplierOriginal = null;
        let editSupplierSubmitting = false;

        function getEditSupplierValues() {
            return {
                supplier_name: document.getElementById('edit_supplier_name').value.trim(),
                contact_number: document.getElementById('edit_contact_number').value.trim(),
                email: document.getElementById('edit_email').value.trim(),
                address: document.getElementById('edit_address').value.trim()
            };
        }

        function updateEditSupplierButton() {
            const button = document.getElementById('editSupplierSubmit');
            if (!button || editSupplierSubmitting) return;

            const current = getEditSupplierValues();
            const hasChanges = editSupplierOriginal && Object.keys(current).some(key =>
                current[key] !== editSupplierOriginal[key]
            );
            button.disabled = !hasChanges;
        }

        function setEditSupplierSubmitting(isSubmitting) {
            const button = document.getElementById('editSupplierSubmit');
            if (!button) return;

            editSupplierSubmitting = isSubmitting;
            if (isSubmitting) {
                button.disabled = true;
                button.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Updating...';
            } else {
                button.innerHTML = '<i class="fas fa-save"></i> Save Update';
                updateEditSupplierButton();
            }
        }

        const editSupplierForm = document.getElementById('editSupplierForm');
        if (editSupplierForm) {
            editSupplierForm.addEventListener('input', updateEditSupplierButton);
            editSupplierForm.addEventListener('change', updateEditSupplierButton);
        }

        // Edit Supplier AJAX
        function submitEditSupplier(e) {
            e.preventDefault();
            if (editSupplierSubmitting) return;
            const currentValues = getEditSupplierValues();
            if (!editSupplierOriginal || !Object.keys(currentValues).some(key =>
                currentValues[key] !== editSupplierOriginal[key]
            )) {
                updateEditSupplierButton();
                return;
            }

            const cErr = checkContact(document.getElementById('edit_contact_number').value);
            const eErr = checkEmail(document.getElementById('edit_email').value);
            if (cErr) { showModalMessage('editModal', cErr, false); return; }
            if (eErr) { showModalMessage('editModal', eErr, false); return; }

            setEditSupplierSubmitting(true);
            Promise.all([
                checkUniqueness('edit', 'name'),
                checkUniqueness('edit', 'contact'),
                checkUniqueness('edit', 'email')
            ]).then(unique => {
                if (!unique[0]) {
                    showModalMessage('editModal', 'Another supplier with this name already exists.', false);
                    setEditSupplierSubmitting(false);
                    return;
                }
                if (!unique[1]) {
                    showModalMessage('editModal', 'Contact number already used.', false);
                    setEditSupplierSubmitting(false);
                    return;
                }
                if (!unique[2]) {
                    showModalMessage('editModal', 'Email already used.', false);
                    setEditSupplierSubmitting(false);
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
                        if (data.success) {
                            showModalMessage('editModal', data.message, true);
                        } else {
                            showModalMessage('editModal', data.message, false);
                            setEditSupplierSubmitting(false);
                        }
                    })
                    .catch(err => {
                        showModalMessage('editModal', 'Connection error. Please try again.', false);
                        setEditSupplierSubmitting(false);
                    });
            }).catch(() => {
                showModalMessage('editModal', 'Connection error. Please try again.', false);
                setEditSupplierSubmitting(false);
            });
        }

        // Custom Delete Flow
        let currentDeleteId = null;
        function deleteSupplier(id, name, totalOrders) {
            const supplier = suppliersData.find(s => s.Supplier_ID == id);
            currentDeleteId = id;

            document.getElementById('delete_supplier_name_display').textContent = name;
            document.getElementById('deleteModal').style.display = 'block';
            document.body.style.overflow = 'hidden';

            const msgDiv = document.querySelector('#deleteModal .modal-message');
            msgDiv.innerHTML = '';

            const totalBlockingOrders = (supplier ? (Number(supplier.Pending_Orders || 0) + Number(supplier.Approved_Orders || 0)) : 0);

            if (supplier && totalBlockingOrders > 0) {
                document.getElementById('deleteModalContent').style.display = 'none';
                document.getElementById('deleteModalPending').style.display = 'block';

                const pendingLabel = Number(supplier.Pending_Orders || 0);
                const approvedLabel = Number(supplier.Approved_Orders || 0);
                const labelParts = [];
                if (pendingLabel > 0) labelParts.push(`<strong>${pendingLabel} pending</strong>`);
                if (approvedLabel > 0) labelParts.push(`<strong>${approvedLabel} approved</strong>`);

                const reasonText = labelParts.length > 0
                    ? `This supplier still has ${labelParts.join(' and ')} record(s). <br><br>Please resolve the relevant orders before deactivating the supplier.`
                    : 'This supplier has pending orders that must be cleared before deactivation.';

                document.getElementById('delete_block_reason').innerHTML = reasonText;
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
                    if (data.success) {
                        showModalMessage('deleteModal', data.message, true);
                    } else {
                        showModalMessage('deleteModal', data.message, false);
                    }
                })
                .catch(err => showModalMessage('deleteModal', 'Connection error. Please try again.', false));
        }

        function activateSupplier(id, name) {
            if (!confirm('Activate supplier "' + name + '" again?')) {
                return;
            }

            const formData = new FormData();
            formData.append('ajax', '1');
            formData.append('activate_supplier', '1');
            formData.append('supplier_id', id);

            fetch('suppliers.php', {
                method: 'POST',
                body: formData
            })
                .then(res => res.json())
                .then(data => {
                    if (data.success) {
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
            if (!supplier) return;

            document.getElementById('view_supplier_name').textContent = supplier.Supplier_Name;
            const content = document.getElementById('supplierDetailsContent');

            // Build ultra-premium organized layout with consistent theme
            let html = `
        <div class="supplier-details-layout" style="display: grid; grid-template-columns: 1fr 1.3fr; gap: 14px; animation: modalFadeIn 0.3s ease-out;">
            <!-- Left Panel: Profile & Contact -->
            <div style="background: var(--bg-primary); padding: 14px; border-radius: 10px; border: 1px solid var(--border-color);">
                <div style="text-align: center; margin-bottom: 12px;">
                    <div style="width: 48px; height: 48px; background: var(--bg-card); border-radius: 50%; display: flex; align-items: center; justify-content: center; margin: 0 auto 8px; border: 2px solid var(--border-color);">
                        <i class="fas fa-truck-loading" style="font-size: 20px; color: var(--text-primary);"></i>
                    </div>
                    <h3 style="color: var(--text-primary); font-size: 14px; margin: 0 0 2px;">${supplier.Supplier_Name}</h3>
                    <span style="font-size: 10px; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 1px;">Partner Supplier</span>
                </div>

                <div style="border-top: 1px solid var(--border-color); padding-top: 10px; display: flex; flex-direction: column; gap: 8px;">
                    <div>
                        <label style="display: block; font-size: 9px; color: var(--text-secondary); text-transform: uppercase; margin-bottom: 2px; letter-spacing: 0.05em;">Phone</label>
                        <div style="color: var(--text-primary); font-size: 12px;">${supplier.Contact_Number || '—'}</div>
                    </div>
                    <div>
                        <label style="display: block; font-size: 9px; color: var(--text-secondary); text-transform: uppercase; margin-bottom: 2px; letter-spacing: 0.05em;">Email</label>
                        <div style="color: var(--text-primary); font-size: 12px; word-break: break-all;">${supplier.Email || '—'}</div>
                    </div>
                    <div>
                        <label style="display: block; font-size: 9px; color: var(--text-secondary); text-transform: uppercase; margin-bottom: 2px; letter-spacing: 0.05em;">Address</label>
                        <div style="color: var(--text-primary); font-size: 12px; line-height: 1.4;">${supplier.Address || '—'}</div>
                    </div>
                </div>
            </div>
            
            <!-- Right Panel: Performance & Stats -->
            <div style="display: flex; flex-direction: column; gap: 10px;">
                <div style="display: flex; align-items: center; gap: 6px;">
                    <i class="fas fa-chart-pie" style="color: var(--text-secondary); font-size: 12px;"></i>
                    <span style="color: var(--text-primary); font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em;">Business Insights</span>
                </div>
                
                <div class="supplier-insights-grid">
                    <div class="supplier-insight-card supplier-insight-total" style="padding: 10px 6px; border-radius: 8px; text-align: center;">
                        <span class="supplier-insight-total-label" style="display: block; font-size: 9px; color: var(--text-secondary); margin-bottom: 3px; text-transform: uppercase;">Total Orders</span>
                        <span class="supplier-insight-total-value" style="font-size: 20px; font-weight: 700; color: var(--text-primary);">${supplier.Total_Orders}</span>
                    </div>
                    <div class="supplier-insight-card" style="background: var(--bg-primary); padding: 10px 6px; border-radius: 8px; border: 1px solid var(--border-color); text-align: center;">
                        <span style="display: block; font-size: 9px; color: var(--text-secondary); margin-bottom: 3px; text-transform: uppercase;">Pending</span>
                        <span style="font-size: 20px; font-weight: 700; color: var(--text-primary);">${supplier.Pending_Orders}</span>
                    </div>
                    <div class="supplier-insight-card" style="background: var(--bg-primary); padding: 10px 6px; border-radius: 8px; border: 1px solid var(--border-color); text-align: center;">
                        <span style="display: block; font-size: 9px; color: var(--text-secondary); margin-bottom: 3px; text-transform: uppercase;">Approved</span>
                        <span style="font-size: 20px; font-weight: 700; color: var(--text-primary);">${supplier.Approved_Orders}</span>
                    </div>
                    <div class="supplier-insight-card" style="background: var(--bg-primary); padding: 10px 6px; border-radius: 8px; border: 1px solid var(--border-color); text-align: center;">
                        <span style="display: block; font-size: 9px; color: var(--text-secondary); margin-bottom: 3px; text-transform: uppercase;">Completed</span>
                        <span style="font-size: 20px; font-weight: 700; color: var(--text-primary);">${supplier.Completed_Orders || 0}</span>
                    </div>
                </div>
                
                <div style="background: var(--bg-primary); padding: 12px; border-radius: 8px; border: 1px solid var(--border-color);">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px; border-bottom: 1px solid var(--border-color); padding-bottom: 8px;">
                        <span style="color: var(--text-secondary); font-size: 11px;">Financial Volume</span>
                        <span style="font-weight: 700; color: var(--text-primary); font-size: 15px;">₱${parseFloat(supplier.Total_Spent).toLocaleString(undefined, { minimumFractionDigits: 2 })}</span>
                    </div>
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                        <span style="color: var(--text-secondary); font-size: 11px;">Member Since</span>
                        <span style="color: var(--text-primary); font-size: 12px;">${supplier.Created_At ? new Date(supplier.Created_At).toLocaleDateString('en-US', { month: 'long', year: 'numeric' }) : 'N/A'}</span>
                    </div>
                    <div style="display: flex; justify-content: space-between; align-items: center;">
                        <span style="color: var(--text-secondary); font-size: 11px;">Last Transaction</span>
                        <span style="color: var(--text-primary); font-size: 12px;">${supplier.Last_Order_Date ? new Date(supplier.Last_Order_Date).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }) : 'None'}</span>
                    </div>
                </div>

                <div style="display: flex; justify-content: flex-end; margin-top: 2px;">
                    <button class="btn btn-primary" onclick="editSupplier(${supplier.Supplier_ID}); closeViewModal();" style="height: 36px; padding: 0 16px; font-size: 12px; font-weight: 600; border-radius: 7px;">
                        <i class="fas fa-pen-to-square"></i> Modify Records
                    </button>
                </div>
            </div>
        </div>
        <style>
            @keyframes modalFadeIn {
                from { opacity: 0; transform: translateY(8px); }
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

        function resetAddForm() {
            const form = document.getElementById('addSupplierForm');
            form.reset();
            form.querySelectorAll('.field-msg').forEach(el => { el.textContent = ''; el.classList.remove('ok'); });
            uniqResults.add = { name: true, contact: true, email: true };
            for (const k in uniqTimers) clearTimeout(uniqTimers[k]);
            uniqTimers = {};
            for (const k in fieldMsgTimers) clearTimeout(fieldMsgTimers[k]);
            fieldMsgTimers = {};
        }

        function openAddModal() {
            resetAddForm();
            document.getElementById('addModal').style.display = 'block';
            document.body.style.overflow = 'hidden';
            document.querySelector('#addModal .modal-message').innerHTML = '';
        }

        function closeAddModal() {
            document.getElementById('addModal').style.display = 'none';
            document.body.style.overflow = 'auto';
            resetAddForm();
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
            if (!supplier) return;

            setEditSupplierSubmitting(false);
            document.getElementById('edit_supplier_id').value = supplier.Supplier_ID;
            document.getElementById('edit_supplier_name').value = supplier.Supplier_Name;
            document.getElementById('edit_contact_number').value = supplier.Contact_Number || '';
            document.getElementById('edit_email').value = supplier.Email || '';
            document.getElementById('edit_address').value = supplier.Address || '';
            editSupplierOriginal = getEditSupplierValues();
            updateEditSupplierButton();

            validateContactLive(document.getElementById('edit_contact_number'), 'edit');
            validateEmailLive(document.getElementById('edit_email'), 'edit');

            openEditModal();
        }

        // Modals do not close on outside click to prevent accidental dismissal
        window.onclick = function (event) {
            // Intentionally no-op: outside clicks do not close modals
        }
    </script>
</body>

</html>