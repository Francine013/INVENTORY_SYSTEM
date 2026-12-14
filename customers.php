<?php
session_start();
if (!isset($_SESSION['User_id'])) {
    header("Location: login.php");
    exit;
}

require_once "config.php";
require_once "includes/loyalty_helper.php";
$db = new Database();
$conn = $db->getConnection();

$User_id = $_SESSION['User_id'];
$Role = $_SESSION['Role'] ?? 'STAFF';

// Allow ADMIN and CASHIER
checkAccess(['ADMIN', 'CASHIER']);

$successMsg = '';
$errorMsg = '';

// ========== HANDLE ACTIONS (AJAX READY) ==========
$is_ajax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest';

// ADD CUSTOMER
if (isset($_POST['add_customer'])) {
    try {
        $first_name = trim($_POST['first_name']);
        $last_name = trim($_POST['last_name']);
        $gender = trim($_POST['gender']);
        $contact = trim($_POST['contact_number']);
        $address = trim($_POST['address']);
        $fb_name = trim($_POST['fb_name']);
        $fb_link = trim($_POST['fb_link']);

        if (empty($first_name) && empty($fb_name)) {
            throw new Exception("Either First Name or FB Name is required.");
        }

        $stmt = $conn->prepare("
            INSERT INTO customer (First_Name, Last_Name, Gender, Contact_Number, Delivery_Address, FB_Name, FB_Link) 
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([$first_name, $last_name, $gender, $contact, $address, $fb_name, $fb_link]);

        $successMsg = "Customer added successfully.";
        if ($is_ajax) {
            echo json_encode(['success' => true, 'message' => $successMsg]);
            exit;
        }
    } catch (Exception $e) {
        if ($is_ajax) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
        $errorMsg = $e->getMessage();
    }
}

// UPDATE CUSTOMER
if (isset($_POST['update_customer'])) {
    try {
        $cust_id = $_POST['customer_id'];
        $first_name = trim($_POST['first_name']);
        $last_name = trim($_POST['last_name']);
        $gender = trim($_POST['gender']);
        $contact = trim($_POST['contact_number']);
        $address = trim($_POST['address']);
        $fb_name = trim($_POST['fb_name']);
        $fb_link = trim($_POST['fb_link']);

        if (empty($first_name) && empty($fb_name)) {
            throw new Exception("Either First Name or FB Name is required.");
        }

        $stmt = $conn->prepare("
            UPDATE customer 
            SET First_Name = ?, Last_Name = ?, Gender = ?, Contact_Number = ?, Delivery_Address = ?, FB_Name = ?, FB_Link = ?
            WHERE Customer_ID = ?
        ");
        $stmt->execute([$first_name, $last_name, $gender, $contact, $address, $fb_name, $fb_link, $cust_id]);

        $successMsg = "Customer updated successfully.";
        if ($is_ajax) {
            echo json_encode(['success' => true, 'message' => $successMsg]);
            exit;
        }
    } catch (Exception $e) {
        if ($is_ajax) {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
        $errorMsg = $e->getMessage();
    }
}

// DELETE CUSTOMER
if (isset($_POST['delete_customer'])) {
    try {
        $delete_id = filter_input(INPUT_POST, 'customer_id', FILTER_VALIDATE_INT);
        if (!$delete_id)
            throw new Exception("Invalid Customer ID.");

        // Prevent deleting if they have sales
        $check = $conn->prepare("SELECT COUNT(*) FROM sales WHERE Customer_ID = ?");
        $check->execute([$delete_id]);
        if ($check->fetchColumn() > 0) {
            throw new Exception("Cannot delete customer. They have existing transactions.");
        }

        $stmt = $conn->prepare("DELETE FROM customer WHERE Customer_ID = ?");
        $stmt->execute([$delete_id]);

        $successMsg = "Customer deleted successfully.";
    } catch (Exception $e) {
        $errorMsg = $e->getMessage();
    }
}


// GET CUSTOMER ORDERS (AJAX)
if (isset($_GET['get_orders'])) {
    try {
        $cust_id = filter_input(INPUT_GET, 'customer_id', FILTER_VALIDATE_INT);
        if (!$cust_id)
            throw new Exception("Invalid Customer ID.");

        // Fetch Orders with Items
        $stmt = $conn->prepare("
            SELECT Sale_ID, Transaction_Number, Total, Sale_Date, Status, Payment_Method
            FROM sales 
            WHERE Customer_ID = ? 
            ORDER BY Sale_Date DESC
        ");
        $stmt->execute([$cust_id]);
        $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($orders as &$order) {
            $itemStmt = $conn->prepare("
                SELECT si.Quantity, si.Price, p.Product_Name, pv.Variant_ID
                FROM sales_item si
                JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
                JOIN products p ON pv.Product_ID = p.Product_ID
                WHERE si.Sale_ID = ?
            ");
            $itemStmt->execute([$order['Sale_ID']]);
            $order['items'] = $itemStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        // Summary Analytics
        $statsStmt = $conn->prepare("
            SELECT 
                COUNT(*) as Total_Orders,
                SUM(IF(Status = 'COMPLETED', Total, 0)) as Total_Spent,
                AVG(IF(Status = 'COMPLETED', Total, NULL)) as Avg_Value,
                MAX(Sale_Date) as Latest_Order
            FROM sales 
            WHERE Customer_ID = ?
        ");
        $statsStmt->execute([$cust_id]);
        $stats = $statsStmt->fetch(PDO::FETCH_ASSOC);

        $loyalty = getCustomerLoyalty($cust_id, $conn);

        echo json_encode([
            'success' => true,
            'orders' => $orders,
            'stats' => [
                'total_spent' => number_format($stats['Total_Spent'] ?? 0, 2),
                'total_orders' => $stats['Total_Orders'] ?? 0,
                'avg_value' => number_format($stats['Avg_Value'] ?? 0, 2),
                'latest_order' => $stats['Latest_Order'] ? date('M d, Y', strtotime($stats['Latest_Order'])) : 'N/A',
                'loyalty_points' => number_format($loyalty['points']),
                'lifetime_points' => number_format($loyalty['lifetime_points']),
                'points_redeemed' => number_format($loyalty['points_redeemed']),
                'completed_orders' => $loyalty['checkouts'],
                'loyalty_badge' => $loyalty['badge'],
                'loyalty_badge_color' => $loyalty['badge_color'],
                'loyalty_badge_icon' => $loyalty['badge_icon'],
                'next_badge' => $loyalty['next_badge'],
                'orders_to_next' => $loyalty['orders_to_next'],
                'progress_pct' => $loyalty['progress_pct']
            ]
        ]);
        exit;
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
        exit;
    }
}

// ========== FETCH STATS ==========
$totalCustomers = $conn->query("SELECT COUNT(*) FROM customer")->fetchColumn();
$totalTransactions = $conn->query("SELECT COUNT(*) FROM sales WHERE Customer_ID IS NOT NULL AND Status = 'COMPLETED'")->fetchColumn();
$totalRevenue = $conn->query("SELECT SUM(Total) FROM sales WHERE Customer_ID IS NOT NULL AND Status = 'COMPLETED'")->fetchColumn() ?? 0;

// ========== FETCH CUSTOMERS WITH FILTERS ==========
$search = $_GET['search'] ?? '';

$where = ["1=1"];
$params = [];

if ($search) {
    $where[] = "(First_Name LIKE :search OR Last_Name LIKE :search OR FB_Name LIKE :search OR Contact_Number LIKE :search)";
    $params[':search'] = "%$search%";
}

$whereSQL = implode(" AND ", $where);
$stmt = $conn->prepare("
    SELECT c.*, 
           COUNT(s.Sale_ID) as Total_Orders,
           SUM(IF(s.Status = 'COMPLETED', s.Total, 0)) as Total_Spent
    FROM customer c
    LEFT JOIN sales s ON c.Customer_ID = s.Customer_ID
    WHERE $whereSQL
    GROUP BY c.Customer_ID
    ORDER BY c.Created_At DESC
");
$stmt->execute($params);
$customers = $stmt->fetchAll(PDO::FETCH_ASSOC);

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>Customers Dashboard - Kicks on the South</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="style.css">
    <style>
        .modal {
            display: none;
            position: fixed;
            z-index: 1000;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.5);
            overflow-y: auto;
        }

        .modal-content {
            background: #EEEEEE !important;
            color: #111827 !important;
            border: 1px solid #d1d5db !important;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.35) !important;
            width: 600px;
            max-width: 90%;
            margin: 3% auto !important;
            border-radius: 14px !important;
        }

        .modal-header {
            background: #EEEEEE !important;
            border-bottom: 1px solid #d1d5db !important;
            padding: 20px !important;
        }

        .modal-header h2 {
            color: #111827 !important;
            margin: 0;
        }

        .modal-body,
        .modal-content form {
            background: #EEEEEE !important;
            padding: 20px !important;
        }

        .modal-body label,
        .form-group label {
            color: #1f2937 !important;
            font-weight: 600 !important;
            margin-bottom: 8px;
            display: block;
        }

        .modal-content input,
        .modal-content select {
            background: #ffffff !important;
            border: 1px solid #cccccc !important;
            color: #111827 !important;
            padding: 8px 14px;
            border-radius: 20px !important;
            width: 100%;
            box-sizing: border-box;
            height: 38px;
        }

        .modal-content textarea {
            background: #ffffff !important;
            border: 1px solid #cccccc !important;
            color: #111827 !important;
            padding: 10px 14px;
            border-radius: 14px !important;
            width: 100%;
            box-sizing: border-box;
        }

        .modal-content input:focus,
        .modal-content select:focus,
        .modal-content textarea:focus {
            border-color: #3b82f6 !important;
            outline: none;
        }

        #addModal .close,
        #editModal .close {
            color: #4b5563 !important;
            font-size: 24px;
            cursor: pointer;
            float: right;
        }

        .modal-content .btn-primary {
            background: var(--accent-primary) !important;
            color: #ffffff !important;
            font-weight: 700 !important;
            border: none !important;
            padding: 8px 20px !important;
            height: 38px !important;
            border-radius: 24px !important;
            transition: all 0.3s ease;
            width: 100%;
            cursor: pointer;
        }

        .modal-content .btn-primary:hover {
            background: var(--accent-hover) !important;
            transform: translateY(-1px);
        }

        .modal-error,
        .modal-success {
            padding: 12px;
            border-radius: 8px;
            margin-bottom: 15px;
            display: none;
            font-size: 0.9em;
        }

        .modal-error {
            background: rgba(193, 27, 23, 0.1);
            color: var(--accent-primary);
            border: 1px solid rgba(193, 27, 23, 0.3);
        }

        .modal-success {
            background: rgba(16, 185, 129, 0.1);
            color: var(--status-success);
            border: 1px solid rgba(16, 185, 129, 0.3);
        }

        .form-row {
            display: flex;
            gap: 15px;
            margin-bottom: 15px;
        }

        .form-row>div {
            flex: 1;
        }

        /* Order History Modal Specific Styles */
        .history-stats {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 12px;
            margin-bottom: 25px;
        }

        .h-stat-card {
            background: #1a1a1a;
            padding: 15px;
            border-radius: 10px;
            border: 1px solid #333;
            text-align: center;
        }

        .h-stat-label {
            font-size: 0.75rem;
            color: #888;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 5px;
        }

        .h-stat-value {
            font-size: 1.1rem;
            font-weight: 700;
            color: #fff;
        }

        .h-stat-card.highlight .h-stat-value {
            color: #ffffff;
        }

        .order-history-table-wrapper {
            max-height: 400px;
            overflow-y: auto;
            border-radius: 8px;
            border: 1px solid #333;
        }

        .order-history-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 0.9rem;
        }

        .order-history-table th {
            background: #1a1a1a;
            position: sticky;
            top: 0;
            padding: 12px;
            text-align: left;
            border-bottom: 1px solid #333;
            color: #888;
        }

        .order-history-table td {
            padding: 12px;
            border-bottom: 1px solid #222;
        }

        .status-pill {
            padding: 3px 10px;
            border-radius: 20px;
            font-size: 0.7rem;
            font-weight: 700;
            text-transform: uppercase;
            border: 1px solid #444;
        }

        .status-completed {
            background: #000;
            color: #ffffff;
            border-color: #555;
        }

        .status-pending {
            background: #333;
            color: #ffffff;
        }

        .status-cancelled {
            background: #C11B17;
            color: #ffffff;
            border-color: #C11B17;
        }

        .payment-pill {
            font-size: 0.7rem;
            padding: 2px 6px;
            border-radius: 3px;
            font-weight: 500;
            text-transform: uppercase;
            border: 1px solid #444;
            color: #888;
            background: #1a1a1a;
        }

        .pay-cash {
            border-color: #555;
        }

        .pay-gcash {
            border-color: #555;
            color: #888;
        }

        .pay-bank_transfer {
            border-color: #555;
            color: #888;
        }

        .item-row {
            font-size: 0.8rem;
            color: #888;
            margin-top: 4px;
            display: block;
            padding-left: 8px;
        }

        .item-qty {
            font-weight: 600;
            color: #ccc;
            margin-right: 5px;
        }
    </style>
</head>

<body>

    <?php include 'includes/sidebar.php'; ?>

    <div class="main-content">
        <div class="page-header">
            <div class="header-left">
                <p class="date"><?php echo date('l, F j, Y'); ?></p>
            </div>
            <h1 class="page-title">Customer Management</h1>
            <div class="header-right">
                <?php include 'includes/notif_bell.php'; ?>
                <div class="user-profile-section user-header-info">
                    <?php include 'includes/theme_toggle.php'; ?>
                    <div class="user-profile-details">
                        <span class="user-role <?php echo strtolower(str_replace(' ', '_', $Role)); ?>"><?php echo htmlspecialchars(str_replace('_', ' ', $Role)); ?></span>
                        <span class="user-name"><?php echo htmlspecialchars($_SESSION['First_Name'] . ' ' . ($_SESSION['Last_Name'] ?? '')); ?></span>
                    </div>
                    <div class="user-avatar-circle <?php echo strtolower(str_replace(' ', '_', $Role)); ?>">
                        <i class="fas fa-user"></i>
                    </div>
                </div>
            </div>
        </div>

        <!-- Stats Grid -->
        <div class="stats-grid">
            <div class="stat-box">
                <h3>Total Customers</h3>
                <div class="number"><?php echo number_format($totalCustomers); ?></div>
            </div>
            <div class="stat-box active">
                <h3>Registered Transactions</h3>
                <div class="number"><?php echo number_format($totalTransactions); ?></div>
            </div>
            <div class="stat-box success">
                <h3>Total Revenue (Registered)</h3>
                <div class="number">₱<?php echo number_format($totalRevenue, 2); ?></div>
            </div>
        </div>

        <!-- Search & Filter Form -->
        <form method="GET" action="customers.php">
            <div class="filters">
                <div class="filter-group" style="flex:2;">
                    <label>Search Customers</label>
                    <input type="text" name="search" placeholder="Name, FB name, phone..."
                        value="<?php echo htmlspecialchars($search); ?>">
                </div>
                <div class="filter-group" style="display: flex; align-items: flex-end; gap: 10px;">
                    <button type="submit" class="btn btn-secondary" style="height: 38px; border-radius: 24px; padding: 0 18px;"><i class="fas fa-search"></i>
                        Search</button>
                    <button type="button" onclick="openAddModal()" class="btn btn-primary" style="height: 38px; border-radius: 24px; padding: 0 20px;">
                        <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M440-440H200v-80h240v-240h80v240h240v80H520v240h-80v-240Z"/></svg> Add Customer
                    </button>
                </div>
            </div>
        </form>

        <?php if ($successMsg): ?>
            <div class="alert alert-success"
                style="padding:15px; margin-bottom:20px; border-radius:10px; border: 1px solid rgba(16,185,129,0.3); background: rgba(16,185,129,0.1); color: var(--status-success); display:flex; align-items:center; gap:12px;">
                <i class="fas fa-check-circle" style="font-size:1.4em;"></i>
                <div><?php echo $successMsg; ?></div>
            </div>
        <?php endif; ?>

        <?php if ($errorMsg): ?>
            <div class="alert alert-danger"
                style="padding:15px; margin-bottom:20px; border-radius:10px; border: 1px solid rgba(239,68,68,0.3); background: rgba(239,68,68,0.1); color: var(--status-error); display:flex; align-items:center; gap:12px;">
                <i class="fas fa-exclamation-circle" style="font-size:1.4em;"></i>
                <div><?php echo $errorMsg; ?></div>
            </div>
        <?php endif; ?>

        <div class="card">
            <div style="overflow-x: auto;">
                <table>
                    <thead>
                        <tr>
                            <th>Date Added</th>
                            <th>Name</th>
                            <th>Contact</th>
                            <th>Address</th>
                            <th>Loyalty Status</th>
                            <th>Orders</th>
                            <th>Total Spent</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($customers as $c):
                            $loyalty = getCustomerLoyalty($c['Customer_ID'], $conn);
                            ?>
                            <tr>
                                <td style="font-size: 0.85em; color: #1e293b;">
                                    <?php echo date('M d, Y', strtotime($c['Created_At'])); ?>
                                </td>
                                <td>
                                    <div style="font-weight: 600; color: #1e293b;">
                                        <?php echo htmlspecialchars(trim($c['First_Name'] . ' ' . $c['Last_Name']) ?: 'Unnamed'); ?>
                                    </div>
                                    <div style="font-size: 0.8em; color: #64748b;">
                                        <?php echo htmlspecialchars($c['FB_Name'] ? 'FB: ' . $c['FB_Name'] : ''); ?>
                                    </div>
                                    <div style="font-size: 0.8em; color: #64748b;">
                                        <?php echo htmlspecialchars($c['Gender'] ?? ''); ?>
                                    </div>
                                </td>
                                <td><?php echo htmlspecialchars($c['Contact_Number'] ?: '-'); ?></td>
                                <td><?php echo htmlspecialchars($c['Delivery_Address'] ?: '-'); ?></td>
                                <td>
                                    <span class="badge"
                                        style="background: <?= $loyalty['badge_color'] ?>20; color: <?= $loyalty['badge_color'] ?>; border: 1px solid <?= $loyalty['badge_color'] ?>40; font-weight: 700; font-size: 0.78rem; display: inline-flex; align-items: center; gap: 4px; padding: 4px 8px; border-radius: 6px;">
                                        <i class="fas <?= $loyalty['badge_icon'] ?>"></i> <?= $loyalty['badge'] ?>
                                        (<?= number_format($loyalty['points']) ?> pts)
                                    </span>
                                </td>
                                <td><span class="badge"
                                        style="background: #f1f5f9; color: #1e293b; border: 1px solid #e2e8f0;"><?php echo $c['Total_Orders']; ?></span>
                                </td>
                                <td style="font-weight: 600; color: #1e293b;">
                                    ₱<?php echo number_format($c['Total_Spent'], 2); ?></td>
                                <td>
                                    <div class="action-btns">
                                        <button class="btn btn-sm btn-info" title="Edit Customer"
                                            onclick='openEditModal(<?php echo json_encode($c); ?>)'>
                                            <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M200-200h57l391-391-57-57-391 391v57Zm-80 80v-170l528-527q12-11 26.5-17t30.5-6q16 0 31 6t26 18l55 56q12 11 17.5 26t5.5 30q0 16-5.5 30.5T817-647L290-120H120Zm640-584-56-56 56 56Zm-141 85-28-29 57 57-29-28Z"/></svg>
                                        </button>
                                        <button class="btn btn-sm btn-secondary" title="View Order History"
                                            onclick="viewOrderHistory(<?php echo $c['Customer_ID']; ?>, '<?php echo addslashes($c['First_Name'] . ' ' . $c['Last_Name']); ?>')">
                                            <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M607.5-372.5Q660-425 660-500t-52.5-127.5Q555-680 480-680t-127.5 52.5Q300-575 300-500t52.5 127.5Q405-320 480-320t127.5-52.5Zm-204-51Q372-455 372-500t31.5-76.5Q435-608 480-608t76.5 31.5Q588-545 588-500t-31.5 76.5Q525-392 480-392t-76.5-31.5ZM214-281.5Q94-363 40-500q54-137 174-218.5T480-800q146 0 266 81.5T920-500q-54 137-174 218.5T480-200q-146 0-266-81.5ZM480-500Zm207.5 160.5Q782-399 832-500q-50-101-144.5-160.5T480-720q-113 0-207.5 59.5T128-500q50 101 144.5 160.5T480-280q113 0 207.5-59.5Z"/></svg>
                                        </button>
                                        <?php if ($c['Total_Orders'] == 0): ?>
                                            <button class="btn btn-sm btn-danger" title="Delete Customer"
                                                onclick="confirmDelete(<?php echo $c['Customer_ID']; ?>)">
                                                <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M600-240v-80h160v80H600Zm0-320v-80h280v80H600Zm0 160v-80h240v80H600ZM120-640H80v-80h160v-60h160v60h160v80h-40v360q0 33-23.5 56.5T440-200H200q-33 0-56.5-23.5T120-280v-360Zm80 0v360h240v-360H200Zm0 0v360-360Z"/></svg>
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <!-- DELETE FORM -->
    <form id="deleteForm" method="POST" style="display:none;">
        <input type="hidden" name="delete_customer" value="1">
        <input type="hidden" name="customer_id" id="delete_customer_id">
    </form>

    <!-- ADD CUSTOMER MODAL -->
    <div id="addModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <span class="close" onclick="closeAddModal()">&times;</span>
                <h2>Add New Customer</h2>
            </div>
            <form id="addCustomerForm" method="POST">
                <input type="hidden" name="add_customer" value="1">
                <div id="addModalError" class="modal-error"></div>
                <div id="addModalSuccess" class="modal-success"></div>

                <div class="form-row">
                    <div class="form-group">
                        <label>First Name</label><input type="text" name="first_name" placeholder="First Name">
                    </div>
                    <div class="form-group">
                        <label>Last Name</label><input type="text" name="last_name" placeholder="Last Name">
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Gender</label>
                        <select name="gender">
                            <option value="">Select Gender</option>
                            <option value="Male">Male</option>
                            <option value="Female">Female</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Contact Number</label><input type="text" name="contact_number" placeholder="09XXXXXXXXX">
                    </div>
                </div>

                <div class="form-group" style="margin-bottom:15px;">
                    <label>Address</label><textarea name="address" placeholder="Complete address"></textarea>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>FB Name</label><input type="text" name="fb_name" placeholder="FB Name">
                    </div>
                    <div class="form-group">
                        <label>FB Link</label><input type="text" name="fb_link" placeholder="facebook.com/...">
                    </div>
                </div>

                <button type="submit" class="btn btn-primary" style="margin-top: 15px;">Save Customer</button>
            </form>
        </div>
    </div>

    <!-- EDIT CUSTOMER MODAL -->
    <div id="editModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <span class="close" onclick="closeEditModal()">&times;</span>
                <h2>Edit Customer</h2>
            </div>
            <form id="editCustomerForm" method="POST">
                <input type="hidden" name="update_customer" value="1">
                <input type="hidden" name="customer_id" id="edit_customer_id">
                <div id="editModalError" class="modal-error"></div>
                <div id="editModalSuccess" class="modal-success"></div>

                <div class="form-row">
                    <div class="form-group">
                        <label>First Name</label><input type="text" name="first_name" id="edit_first_name">
                    </div>
                    <div class="form-group">
                        <label>Last Name</label><input type="text" name="last_name" id="edit_last_name">
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Gender</label>
                        <select name="gender" id="edit_gender">
                            <option value="">Select Gender</option>
                            <option value="Male">Male</option>
                            <option value="Female">Female</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Contact Number</label><input type="text" name="contact_number" id="edit_contact_number">
                    </div>
                </div>

                <div class="form-group" style="margin-bottom:15px;">
                    <label>Address</label><textarea name="address" id="edit_address"></textarea>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>FB Name</label><input type="text" name="fb_name" id="edit_fb_name">
                    </div>
                    <div class="form-group">
                        <label>FB Link</label><input type="text" name="fb_link" id="edit_fb_link">
                    </div>
                </div>

                <button type="submit" class="btn btn-primary" style="margin-top: 10px;">Save Update</button>
            </form>
        </div>
    </div>

    <!-- ORDER HISTORY MODAL (Analytics Style) -->
    <div id="historyModal" class="modal">
        <div class="modal-content" style="width: 800px; max-width: 95%;">
            <div class="modal-header">
                <span class="close" onclick="closeHistoryModal()">&times;</span>
                <h2 id="historyTitle">Customer Details</h2>
            </div>
            <div class="modal-body">
                <!-- LOYALTY REWARDS SECTION -->
                <div
                    style="background: #181818; border: 1px solid #333; border-radius: 10px; padding: 18px; margin-bottom: 20px;">
                    <div
                        style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #2a2a2a; padding-bottom: 12px; margin-bottom: 15px;">
                        <h3
                            style="margin: 0; font-size: 1.1rem; color: #fff; display: flex; align-items: center; gap: 8px;">
                            <i class="fas fa-crown" style="color: #f1c40f;"></i> Loyalty Rewards
                        </h3>
                        <span id="loyaltyBadgePill" class="badge"
                            style="font-size: 0.85rem; font-weight: 700; padding: 5px 12px; border-radius: 20px; color: #fff; background: #6c757d;">
                            <i id="loyaltyBadgeIcon" class="fas fa-user"></i> <span id="loyaltyBadgeName">Regular
                                Customer</span>
                        </span>
                    </div>

                    <div style="display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; margin-bottom: 15px;">
                        <div class="h-stat-card">
                            <div class="h-stat-label">Current Points</div>
                            <div class="h-stat-value" id="statCurrentPoints" style="color: #f1c40f;">0</div>
                        </div>
                        <div class="h-stat-card">
                            <div class="h-stat-label">Lifetime Points</div>
                            <div class="h-stat-value" id="statLifetimePoints">0</div>
                        </div>
                        <div class="h-stat-card">
                            <div class="h-stat-label">Points Redeemed</div>
                            <div class="h-stat-value" id="statPointsRedeemed">0</div>
                        </div>
                        <div class="h-stat-card">
                            <div class="h-stat-label">Completed Orders</div>
                            <div class="h-stat-value" id="statCompletedOrders">0</div>
                        </div>
                    </div>

                    <div>
                        <div
                            style="display: flex; justify-content: space-between; font-size: 0.82rem; color: #aaa; margin-bottom: 6px;">
                            <span>Progress to Next Badge: <strong id="statNextBadge"
                                    style="color: #fff;">-</strong></span>
                            <span id="statProgressText" style="font-weight: 600;">-</span>
                        </div>
                        <div
                            style="background: #252525; border-radius: 10px; height: 10px; overflow: hidden; border: 1px solid #333;">
                            <div id="statProgressBar"
                                style="background: linear-gradient(90deg, #f1c40f, #e67e22); height: 100%; width: 0%; transition: width 0.4s ease;">
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Analytic Header -->
                <div class="history-stats">
                    <div class="h-stat-card highlight">
                        <div class="h-stat-label">Total Spent</div>
                        <div class="h-stat-value" id="statTotalSpent">₱0.00</div>
                    </div>
                    <div class="h-stat-card">
                        <div class="h-stat-label">Total Orders</div>
                        <div class="h-stat-value" id="statTotalOrders">0</div>
                    </div>
                    <div class="h-stat-card">
                        <div class="h-stat-label">Avg Order</div>
                        <div class="h-stat-value" id="statAvgValue">₱0.00</div>
                    </div>
                    <div class="h-stat-card">
                        <div class="h-stat-label">Latest Order</div>
                        <div class="h-stat-value" id="statLatestOrder">N/A</div>
                    </div>
                </div>

                <div class="order-history-table-wrapper">
                    <table class="order-history-table">
                        <thead>
                            <tr>
                                <th>TXN No.</th>
                                <th>Date</th>
                                <th>Payment</th>
                                <th>Status</th>
                                <th>Total</th>
                            </tr>
                        </thead>
                        <tbody id="orderHistoryList">
                            <!-- Loaded via JS -->
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>


    <script>
        function openAddModal() { document.getElementById('addModal').style.display = 'block'; }
        function closeAddModal() { document.getElementById('addModal').style.display = 'none'; document.getElementById('addCustomerForm').reset(); }
        function openEditModal(c) {
            document.getElementById('edit_customer_id').value = c.Customer_ID;
            document.getElementById('edit_first_name').value = c.First_Name || '';
            document.getElementById('edit_last_name').value = c.Last_Name || '';
            document.getElementById('edit_gender').value = c.Gender || '';
            document.getElementById('edit_contact_number').value = c.Contact_Number || '';
            document.getElementById('edit_address').value = c.Delivery_Address || '';
            document.getElementById('edit_fb_name').value = c.FB_Name || '';
            document.getElementById('edit_fb_link').value = c.FB_Link || '';
            document.getElementById('editModal').style.display = 'block';
        }
        function closeEditModal() { document.getElementById('editModal').style.display = 'none'; document.getElementById('editCustomerForm').reset(); }
        function confirmDelete(id) {
            if (confirm('Are you sure you want to delete this customer?')) {
                document.getElementById('delete_customer_id').value = id;
                document.getElementById('deleteForm').submit();
            }
        }
        window.onclick = function (event) {
            // Intentionally no-op: outside clicks do not close modals
        }

        // AJAX Handling
        function handleAjaxSubmit(formId, modalErrorId, modalSuccessId) {
            document.getElementById(formId).onsubmit = function (e) {
                e.preventDefault();
                const err = document.getElementById(modalErrorId);
                const suc = document.getElementById(modalSuccessId);
                fetch('customers.php', { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: new FormData(this) })
                    .then(res => res.json())
                    .then(data => {
                        if (data.success) {
                            err.style.display = 'none';
                            suc.innerHTML = data.message;
                            suc.style.display = 'block';
                            setTimeout(() => location.reload(), 1500);
                        } else {
                            suc.style.display = 'none';
                            err.textContent = data.message;
                            err.style.display = 'block';
                        }
                    })
                    .catch(() => { err.textContent = "Error occurred."; err.style.display = 'block'; });
            };
        }
        handleAjaxSubmit('addCustomerForm', 'addModalError', 'addModalSuccess');
        handleAjaxSubmit('editCustomerForm', 'editModalError', 'editModalSuccess');

        function viewOrderHistory(id, name) {
            const modal = document.getElementById('historyModal');
            const list = document.getElementById('orderHistoryList');
            const title = document.getElementById('historyTitle');

            title.innerText = `Customer Details: ${name}`;
            list.innerHTML = '<tr><td colspan="5" style="text-align:center; padding: 20px;">Loading order history...</td></tr>';
            modal.style.display = 'block';

            fetch(`customers.php?get_orders=1&customer_id=${id}`)
                .then(res => res.json())
                .then(data => {
                    if (data.success) {
                        // Update General Stats
                        document.getElementById('statTotalSpent').innerText = '₱' + data.stats.total_spent;
                        document.getElementById('statTotalOrders').innerText = data.stats.total_orders;
                        document.getElementById('statAvgValue').innerText = '₱' + data.stats.avg_value;
                        document.getElementById('statLatestOrder').innerText = data.stats.latest_order;

                        // Update Loyalty Rewards Section
                        const badgePill = document.getElementById('loyaltyBadgePill');
                        const badgeIcon = document.getElementById('loyaltyBadgeIcon');
                        const badgeName = document.getElementById('loyaltyBadgeName');

                        badgePill.style.background = data.stats.loyalty_badge_color || '#6c757d';
                        badgeIcon.className = 'fas ' + (data.stats.loyalty_badge_icon || 'fa-user');
                        badgeName.innerText = data.stats.loyalty_badge || 'Regular Customer';

                        document.getElementById('statCurrentPoints').innerText = data.stats.loyalty_points || '0';
                        document.getElementById('statLifetimePoints').innerText = data.stats.lifetime_points || '0';
                        document.getElementById('statPointsRedeemed').innerText = data.stats.points_redeemed || '0';
                        document.getElementById('statCompletedOrders').innerText = data.stats.completed_orders || '0';

                        const nextBadgeEl = document.getElementById('statNextBadge');
                        const progressTextEl = document.getElementById('statProgressText');
                        const progressBarEl = document.getElementById('statProgressBar');

                        if (data.stats.next_badge === 'Max Tier') {
                            nextBadgeEl.innerText = 'Max Tier Achieved (Gold)';
                            progressTextEl.innerText = '100% (Gold)';
                            progressBarEl.style.width = '100%';
                        } else {
                            nextBadgeEl.innerText = data.stats.next_badge + ` (${data.stats.orders_to_next} more completed orders)`;
                            progressTextEl.innerText = `${data.stats.progress_pct}%`;
                            progressBarEl.style.width = data.stats.progress_pct + '%';
                        }

                        // Load Table
                        if (data.orders.length === 0) {
                            list.innerHTML = '<tr><td colspan="5" style="text-align:center; padding: 20px;">No transactions found.</td></tr>';
                        } else {
                            list.innerHTML = data.orders.map(o => {
                                const itemsHtml = o.items.map(i => `
                        <span class="item-row"><span class="item-qty">${i.Quantity}x</span> ${i.Product_Name}</span>
                    `).join('');

                                const payClass = 'pay-' + (o.Payment_Method || 'CASH').toLowerCase();
                                const payLabel = o.Payment_Method || 'CASH';

                                return `
                        <tr>
                            <td style="font-weight:700; vertical-align: top;">${o.Transaction_Number}</td>
                            <td style="font-size:0.85rem; vertical-align: top;">${new Date(o.Sale_Date).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })}</td>
                            <td style="vertical-align: top;"><span class="payment-pill ${payClass}">${payLabel}</span></td>
                            <td style="vertical-align: top;"><span class="status-pill status-${o.Status.toLowerCase()}">${o.Status}</span></td>
                            <td style="vertical-align: top;">
                                <div style="color:#ffffff; font-weight:700; font-size: 1.1rem;">₱${parseFloat(o.Total).toLocaleString('en-PH', { minimumFractionDigits: 2 })}</div>
                                <div style="margin-top: 8px; border-top: 1px solid #222; padding-top: 5px;">
                                    <div style="font-size: 0.7rem; color: #555; text-transform: uppercase;">Items Ordered:</div>
                                    ${itemsHtml}
                                </div>
                            </td>
                        </tr>
                    `;
                            }).join('');
                        }
                    } else {
                        list.innerHTML = `<tr><td colspan="5" style="text-align:center; color:#e74c3c;">Error: ${data.message}</td></tr>`;
                    }
                })
                .catch(err => {
                    list.innerHTML = '<tr><td colspan="5" style="text-align:center; color:#e74c3c;">Failed to load data.</td></tr>';
                });
        }

        function closeHistoryModal() {
            document.getElementById('historyModal').style.display = 'none';
        }
    </script>
</body>

</html>