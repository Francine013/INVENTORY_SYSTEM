<?php
session_start();
require_once "config.php";
require_once "includes/po_helpers.php";
$db = new Database();
$conn = $db->getConnection();

if (!isset($_SESSION['User_id'])) {
    header("Location: login.php");
    exit;
}

$Role = strtoupper($_SESSION['Role'] ?? 'STAFF');
$Full_Name = ($_SESSION['First_Name'] ?? '') . ' ' . ($_SESSION['Last_Name'] ?? '');
checkAccess(['ADMIN', 'INVENTORY_STAFF']);

function ensureRTVAuthorizedByColumn(PDO $conn)
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        // Ensure Authorized_by exists and allows NULL
        $stmt = $conn->prepare("SHOW COLUMNS FROM rtv_records LIKE 'Authorized_by'");
        $stmt->execute();
        if (!$stmt->fetch(PDO::FETCH_ASSOC)) {
            $conn->exec("ALTER TABLE rtv_records ADD COLUMN Authorized_by VARCHAR(255) DEFAULT NULL");
        } else {
            $conn->exec("ALTER TABLE rtv_records MODIFY COLUMN Authorized_by VARCHAR(255) DEFAULT NULL");
        }

        // Ensure Status column is VARCHAR(50) so REJECTED and APPROVED are supported
        $conn->exec("ALTER TABLE rtv_records MODIFY COLUMN Status VARCHAR(50) NOT NULL DEFAULT 'PENDING'");

        // Ensure Variant_ID in rtv_records allows NULL or 0 for multi-item returns
        $conn->exec("ALTER TABLE rtv_records MODIFY COLUMN Variant_ID INT(11) NULL DEFAULT NULL");

        // Ensure Activity_ID in activity_details allows 0 for RTV details
        $conn->exec("ALTER TABLE activity_details MODIFY COLUMN Activity_ID INT(11) NULL DEFAULT 0");
    } catch (PDOException $e) {
        // If the database user cannot modify schema, ignore and continue.
    }
}

ensureRTVAuthorizedByColumn($conn);

$success = $_GET['success'] ?? '';
$error = $_GET['error'] ?? '';

// Handle RTV Action
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'rtv_submit') {
    $supplier_id = intval($_POST['supplier_id'] ?? 0);
    $reason = trim($_POST['reason'] ?? '');
    $rider_name = trim($_POST['rider_name'] ?? '');
    $processor_name = trim(($_SESSION['First_Name'] ?? '') . ' ' . ($_SESSION['Last_Name'] ?? ''));
    $items = $_POST['items'] ?? [];

    // Fallback for single variant if submitted traditionally
    if (empty($items) && !empty($_POST['variant_id'])) {
        $items = [
            [
                'variant_id' => intval($_POST['variant_id']),
                'quantity' => intval($_POST['quantity'] ?? 1)
            ]
        ];
    }

    if (empty($supplier_id) || empty($items) || !is_array($items) || $reason === '') {
        header("Location: rtv.php?error=" . urlencode("Please select a supplier, at least one product variant with valid quantity, and provide a reason/notes."));
        exit;
    }

    // Consolidate duplicate variants into clean items
    $clean_items = [];
    foreach ($items as $it) {
        $v_id = intval($it['variant_id'] ?? 0);
        $qty = intval($it['quantity'] ?? 0);
        if ($v_id > 0 && $qty > 0) {
            if (isset($clean_items[$v_id])) {
                $clean_items[$v_id] += $qty;
            } else {
                $clean_items[$v_id] = $qty;
            }
        }
    }

    if (empty($clean_items)) {
        header("Location: rtv.php?error=" . urlencode("Please specify valid return quantities for the selected variants."));
        exit;
    }

    // If admin is creating, auto-approve immediately
    $is_admin_create = ($Role === 'ADMIN');
    $initial_status  = $is_admin_create ? 'APPROVED' : 'PENDING';
    $authorized_by   = $is_admin_create ? $processor_name : null;

    try {
        $conn->beginTransaction();

        $total_qty = array_sum($clean_items);
        $first_variant_id = array_key_first($clean_items);

        // 1. Record single RTV header
        $insRtv = $conn->prepare("
            INSERT INTO rtv_records (Variant_ID, Supplier_ID, Quantity, Reason, Processor, Created_At, Status, Authorized_by, Rider_Name)
            VALUES (?, ?, ?, ?, ?, NOW(), ?, ?, ?)
        ");
        $insRtv->execute([$first_variant_id, $supplier_id, $total_qty, $reason, $processor_name, $initial_status, $authorized_by, $rider_name ?: null]);
        $rtv_id = (int) $conn->lastInsertId();

        $deductInv = $conn->prepare("UPDATE inventory SET Quantity_In_Stock = Quantity_In_Stock - ? WHERE Variant_ID = ? AND Quantity_In_Stock >= ?");
        $stkStmt = $conn->prepare("
            SELECT i.Quantity_In_Stock, COALESCE(p.Cost_Price, p.Selling_Price, 0.00) AS Unit_Price
            FROM inventory i
            JOIN product_variants pv ON i.Variant_ID = pv.Variant_ID
            JOIN products p ON pv.Product_ID = p.Product_ID
            WHERE i.Variant_ID = ?
        ");
        $insActDet = $conn->prepare("
            INSERT INTO activity_details (Activity_ID, rtv_ID, Variant_ID, Quantity, Previous_Stock, New_Stock, Unit_Price)
            VALUES (0, ?, ?, ?, ?, ?, ?)
        ");

        // 2. Process each variant: deduct stock & insert into activity_details with rtv_ID
        foreach ($clean_items as $variant_id => $quantity) {
            // Fetch current stock and price
            $stkStmt->execute([$variant_id]);
            $stkRow = $stkStmt->fetch(PDO::FETCH_ASSOC);
            if (!$stkRow || $stkRow['Quantity_In_Stock'] < $quantity) {
                throw new Exception("Insufficient stock for variant ID {$variant_id}.");
            }
            $prev_stock = (int) $stkRow['Quantity_In_Stock'];
            $new_stock = $prev_stock - $quantity;
            $unit_price = (float) $stkRow['Unit_Price'];

            // Deduct Stock immediately
            $deductInv->execute([$quantity, $variant_id, $quantity]);
            if ($deductInv->rowCount() === 0) {
                throw new Exception("Insufficient stock for variant ID {$variant_id}.");
            }

            // Insert into activity_details using rtv_ID
            $insActDet->execute([$rtv_id, $variant_id, $quantity, $prev_stock, $new_stock, $unit_price]);
        }

        $conn->commit();

        $itemCount = count($clean_items);

        if ($is_admin_create) {
            // Send supplier email immediately since admin auto-approved
            $email_sent = triggerRTVEmail($conn, $rtv_id);
            $email_note = $email_sent ? ' Notification email sent to supplier.' : ' (Note: Supplier has no registered email or email could not be sent.)';
            $msg = "RTV-" . str_pad($rtv_id, 4, '0', STR_PAD_LEFT) . " created and auto-approved for {$itemCount} variant(s) ({$total_qty} pcs)." . $email_note;
        } else {
            $msg = "RTV request RTV-" . str_pad($rtv_id, 4, '0', STR_PAD_LEFT) . " for {$itemCount} variant(s) ({$total_qty} pcs) created and waiting for Admin approval.";
        }

        header("Location: rtv.php?success=" . urlencode($msg));
        exit;
    } catch (Exception $e) {
        if ($conn && $conn->inTransaction()) {
            $conn->rollBack();
        }
        $error = "Error: " . $e->getMessage();
    }
}

// Handle Admin Reject
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'reject_rtv' && $Role == 'ADMIN') {
    $rtv_id = intval($_POST['rtv_id'] ?? 0);
    try {
        $conn->beginTransaction();

        $stmt = $conn->prepare("SELECT * FROM rtv_records WHERE rtv_id = ? AND Status = 'PENDING'");
        $stmt->execute([$rtv_id]);
        $rtv = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($rtv) {
            // Check if items are recorded in activity_details
            $detStmt = $conn->prepare("SELECT Variant_ID, Quantity FROM activity_details WHERE rtv_ID = ?");
            $detStmt->execute([$rtv_id]);
            $detRows = $detStmt->fetchAll(PDO::FETCH_ASSOC);

            if (!empty($detRows)) {
                $restoreStmt = $conn->prepare("UPDATE inventory SET Quantity_In_Stock = Quantity_In_Stock + ? WHERE Variant_ID = ?");
                foreach ($detRows as $dr) {
                    $restoreStmt->execute([$dr['Quantity'], $dr['Variant_ID']]);
                }
            } elseif (!empty($rtv['Variant_ID']) && empty($rtv['PO_ID'])) {
                // Fallback for legacy single-item records
                $stmt = $conn->prepare("UPDATE inventory SET Quantity_In_Stock = Quantity_In_Stock + ? WHERE Variant_ID = ?");
                $stmt->execute([$rtv['Quantity'], $rtv['Variant_ID']]);
            }

            $approver_name = trim(($_SESSION['First_Name'] ?? '') . ' ' . ($_SESSION['Last_Name'] ?? ''));
            $stmt = $conn->prepare("UPDATE rtv_records SET Status = 'REJECTED', Authorized_by = ? WHERE rtv_id = ?");
            $stmt->execute([$approver_name, $rtv_id]);

            $conn->commit();
            header("Location: rtv.php?success=" . urlencode("RTV request rejected and stock restored"));
            exit;
        } else {
            $conn->rollBack();
            header("Location: rtv.php?error=" . urlencode("Pending RTV record not found or already processed."));
            exit;
        }
    } catch (Exception $e) {
        if ($conn && $conn->inTransaction()) {
            $conn->rollBack();
        }
        $error = "Rejection Error: " . $e->getMessage();
    }
}

// Handle Admin Approval
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'approve_rtv' && $Role == 'ADMIN') {
    $is_ajax = !empty($_POST['ajax']);
    $rtv_id = intval($_POST['rtv_id'] ?? 0);
    $admin_password = trim($_POST['admin_password'] ?? '');

    // Verify admin password first
    if (empty($admin_password)) {
        if ($is_ajax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Please enter your admin password.']);
            exit;
        }
        header("Location: rtv.php?error=" . urlencode("Password is required to approve an RTV."));
        exit;
    }

    $adminStmt = $conn->prepare("SELECT Password_Hash FROM users WHERE User_ID = ? LIMIT 1");
    $adminStmt->execute([$_SESSION['User_id']]);
    $adminRow = $adminStmt->fetch(PDO::FETCH_ASSOC);

    if (!$adminRow || !password_verify($admin_password, $adminRow['Password_Hash'])) {
        if ($is_ajax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Incorrect password. Please try again.']);
            exit;
        }
        header("Location: rtv.php?error=" . urlencode("Incorrect password. RTV approval was not processed."));
        exit;
    }

    try {
        $conn->beginTransaction();

        // Get RTV details
        $stmt = $conn->prepare("SELECT * FROM rtv_records WHERE rtv_id = ? AND Status = 'PENDING'");
        $stmt->execute([$rtv_id]);
        $rtv = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($rtv) {
            // Update Status to APPROVED, record approver
            $approver_name = trim(($_SESSION['First_Name'] ?? '') . ' ' . ($_SESSION['Last_Name'] ?? ''));
            $stmt = $conn->prepare("UPDATE rtv_records SET Status = 'APPROVED', Authorized_by = ? WHERE rtv_id = ?");
            $stmt->execute([$approver_name, $rtv_id]);

            $conn->commit();

            // Trigger email notification to supplier when Admin approves
            $email_sent = triggerRTVEmail($conn, (int)$rtv_id);

            $succMsg = $email_sent
                ? "RTV approved and notification email sent to supplier."
                : "RTV approved. (Note: Supplier has no registered email or email could not be sent)";

            if ($is_ajax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => true, 'message' => $succMsg]);
                exit;
            }

            header("Location: rtv.php?success=" . urlencode($succMsg));
            exit;
        } else {
            $conn->rollBack();
            if ($is_ajax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => 'Pending RTV record not found or already processed.']);
                exit;
            }
            header("Location: rtv.php?error=" . urlencode("Pending RTV record not found or already processed."));
            exit;
        }
    } catch (Exception $e) {
        if ($conn && $conn->inTransaction()) {
            $conn->rollBack();
        }
        if ($is_ajax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Approval Error: ' . $e->getMessage()]);
            exit;
        }
        $error = "Approval Error: " . $e->getMessage();
    }
}

// Handle Manual Completion after supplier confirmation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'complete_rtv' && in_array($Role, ['ADMIN', 'INVENTORY_STAFF'], true)) {
    $rtv_id = intval($_POST['rtv_id'] ?? 0);
    try {
        $conn->beginTransaction();

        $stmt = $conn->prepare("SELECT rtv_id, Status FROM rtv_records WHERE rtv_id = ? AND Status IN ('APPROVED', 'RETURNED')");
        $stmt->execute([$rtv_id]);
        $rtv = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($rtv) {
            $stmt = $conn->prepare("UPDATE rtv_records SET Status = 'COMPLETED' WHERE rtv_id = ?");
            $stmt->execute([$rtv_id]);
            $conn->commit();

            header("Location: rtv.php?success=" . urlencode("RTV marked as completed"));
            exit;
        } else {
            $conn->rollBack();
            header("Location: rtv.php?error=" . urlencode("RTV record not found or cannot be marked as completed."));
            exit;
        }
    } catch (Exception $e) {
        if ($conn && $conn->inTransaction()) {
            $conn->rollBack();
        }
        $error = "Completion Error: " . $e->getMessage();
    }
}

// Fetch active suppliers only
$suppliers = $conn->query("SELECT Supplier_ID, Supplier_Name, Email, Contact_Number, Address FROM supplier WHERE Is_Active = 1 ORDER BY Supplier_Name")->fetchAll(PDO::FETCH_ASSOC);

// Fetch in-stock variants with auto-detected Supplier_ID from activity/activity_details or rtv_records
$items = $conn->query("
    SELECT pv.Variant_ID, pv.SKU, p.Product_Name, p.Brand, i.Quantity_In_Stock,
           COALESCE(
               (SELECT a.Supplier_ID 
                FROM activity_details ad 
                JOIN activity a ON ad.Activity_ID = a.Activity_ID 
                WHERE ad.Variant_ID = pv.Variant_ID AND a.Supplier_ID IS NOT NULL AND a.Supplier_ID > 0 
                ORDER BY a.Transaction_Date DESC LIMIT 1),
               (SELECT r.Supplier_ID 
                FROM rtv_records r 
                WHERE r.Variant_ID = pv.Variant_ID AND r.Supplier_ID > 0 
                ORDER BY r.Created_At DESC LIMIT 1),
               0
           ) AS Supplier_ID,
           COALESCE(
               (SELECT s.Supplier_Name 
                FROM activity_details ad 
                JOIN activity a ON ad.Activity_ID = a.Activity_ID 
                JOIN supplier s ON a.Supplier_ID = s.Supplier_ID 
                WHERE ad.Variant_ID = pv.Variant_ID AND a.Supplier_ID IS NOT NULL AND a.Supplier_ID > 0 
                ORDER BY a.Transaction_Date DESC LIMIT 1),
               (SELECT s2.Supplier_Name 
                FROM rtv_records r2 
                JOIN supplier s2 ON r2.Supplier_ID = s2.Supplier_ID 
                WHERE r2.Variant_ID = pv.Variant_ID AND r2.Supplier_ID > 0 
                ORDER BY r2.Created_At DESC LIMIT 1),
               ''
           ) AS Supplier_Name
    FROM product_variants pv
    JOIN products p ON pv.Product_ID = p.Product_ID
    JOIN inventory i ON pv.Variant_ID = i.Variant_ID
    WHERE i.Quantity_In_Stock > 0
    ORDER BY p.Product_Name, pv.SKU
")->fetchAll(PDO::FETCH_ASSOC);

// Metrics counts (all time totals)
$statCompleted = (int) $conn->query("SELECT COUNT(*) FROM rtv_records WHERE Status = 'COMPLETED'")->fetchColumn();
$statApproved  = (int) $conn->query("SELECT COUNT(*) FROM rtv_records WHERE Status IN ('APPROVED', 'RETURNED')")->fetchColumn();
$statPending   = (int) $conn->query("SELECT COUNT(*) FROM rtv_records WHERE Status = 'PENDING'")->fetchColumn();
$statRejected  = (int) $conn->query("SELECT COUNT(*) FROM rtv_records WHERE Status = 'REJECTED'")->fetchColumn();

// Filter Status
$filter_status = strtolower(trim($_GET['status'] ?? 'all'));
$valid_statuses = ['all', 'completed', 'pending', 'approved', 'rejected'];
if (!in_array($filter_status, $valid_statuses, true)) {
    $filter_status = 'all';
}

$where_clause = "";
if ($filter_status === 'completed') {
    $where_clause = "WHERE r.Status = 'COMPLETED'";
} elseif ($filter_status === 'pending') {
    $where_clause = "WHERE r.Status = 'PENDING'";
} elseif ($filter_status === 'approved') {
    $where_clause = "WHERE r.Status IN ('APPROVED', 'RETURNED')";
} elseif ($filter_status === 'rejected') {
    $where_clause = "WHERE r.Status = 'REJECTED'";
}

// Pagination
$per_page = 7;
$total_records = 0;
$page = max(1, intval($_GET['page'] ?? 1));

$count_result = $conn->query("SELECT COUNT(*) FROM rtv_records r {$where_clause}")->fetchColumn();
$total_records = (int) $count_result;
$total_pages = max(1, (int) ceil($total_records / $per_page));
$page = min($page, $total_pages);
$offset = ($page - 1) * $per_page;

$history_sql = "
    SELECT r.*, s.Supplier_Name, po.PO_Number, sl.Transaction_Number AS Sale_Number,
           pv.SKU AS Legacy_SKU, p.Product_Name AS Legacy_Product_Name
    FROM rtv_records r
    JOIN supplier s ON r.Supplier_ID = s.Supplier_ID
    LEFT JOIN product_variants pv ON r.Variant_ID = pv.Variant_ID
    LEFT JOIN products p ON pv.Product_ID = p.Product_ID
    LEFT JOIN purchase_orders po ON r.PO_ID = po.Purchase_Order_ID
    LEFT JOIN sales sl ON r.Sale_ID = sl.Sale_ID
    {$where_clause}
    ORDER BY 
        CASE 
            WHEN r.Status = 'PENDING' THEN 1
            WHEN r.Status IN ('APPROVED', 'RETURNED') THEN 2
            WHEN r.Status = 'REJECTED' THEN 3
            WHEN r.Status = 'COMPLETED' THEN 4
            ELSE 5
        END ASC,
        r.Created_At DESC
    LIMIT {$per_page} OFFSET {$offset}
";
$rtv_history = $conn->query($history_sql)->fetchAll(PDO::FETCH_ASSOC);

// Collect activity_details items for RTVs on current page
$rtv_items_map = [];
if (!empty($rtv_history)) {
    $rtv_ids = array_column($rtv_history, 'rtv_id');
    $in_ids = implode(',', array_map('intval', $rtv_ids));
    $det_rows = $conn->query("
        SELECT ad.rtv_ID, ad.Variant_ID, ad.Quantity, pv.SKU, p.Product_Name, p.Brand
        FROM activity_details ad
        JOIN product_variants pv ON ad.Variant_ID = pv.Variant_ID
        JOIN products p ON pv.Product_ID = p.Product_ID
        WHERE ad.rtv_ID IN ({$in_ids})
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($det_rows as $dr) {
        $rtv_items_map[$dr['rtv_ID']][] = $dr;
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>RTV - Return to Vendor | Kicks on the South</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="style.css">
    <style>
        html, body.rtv-page {
            height: 100vh !important;
            max-height: 100vh !important;
            overflow: hidden !important;
            margin: 0 !important;
        }

        body.rtv-page .main-content {
            height: 100vh !important;
            max-height: 100vh !important;
            overflow: hidden !important;
            padding: 8px 18px !important;
            box-sizing: border-box !important;
            display: flex !important;
            flex-direction: column !important;
        }

        body.rtv-page .page-header {
            margin-bottom: 4px;
            padding-bottom: 2px;
        }

        .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 10px;
            margin-bottom: 6px;
        }

        .stat-box {
            padding: 8px 14px;
            border-radius: 8px;
            background: var(--bg-card);
            box-shadow: var(--shadow);
            transition: all 0.25s ease;
        }

        .stat-box h3 {
            font-size: 0.8rem;
            color: var(--text-secondary);
            margin-bottom: 2px;
            font-weight: 600;
            letter-spacing: 0.3px;
        }

        .stat-box .number {
            font-size: 1.35rem;
            font-weight: 700;
            color: var(--text-primary);
            line-height: 1.1;
        }

        .filter-tabs {
            display: flex;
            gap: 5px;
            margin: 2px 0 6px 0;
            flex-wrap: wrap;
        }

        .filter-tab {
            padding: 4px 12px;
            font-size: 11px;
            border-radius: 5px;
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            color: var(--text-secondary);
            cursor: pointer;
            transition: all 0.2s ease;
        }

        .filter-tab:hover {
            color: var(--text-primary);
            border-color: rgba(255, 255, 255, 0.2);
        }

        .filter-tab.active {
            background: #c11b17;
            color: #fff;
            border-color: #c11b17;
            font-weight: 700;
        }

        .rtv-history-card {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 8px;
            padding: 10px 14px;
            margin-bottom: 0;
        }

        .rtv-history-table-wrap {
            overflow-x: auto;
        }

        .rtv-history-table-wrap table th {
            padding: 4px 6px;
            font-size: 10px;
        }

        .rtv-history-table-wrap table td {
            padding: 4px 6px;
            font-size: 11px;
        }

        .btn-po-complete {
            background-color: rgba(39, 174, 96, 0.15);
            color: #27ae60;
            border-color: rgba(39, 174, 96, 0.35);
        }

        .btn-po-complete:hover {
            background-color: #27ae60;
            color: #fff;
            box-shadow: 0 0 8px rgba(39, 174, 96, 0.45);
        }

        .modal-overlay {
            display: none;
            position: fixed;
            inset: 0;
            z-index: 9999;
            background: rgba(0, 0, 0, 0.7);
            backdrop-filter: blur(4px);
            align-items: center;
            justify-content: center;
            padding: 15px;
        }

        .modal-card {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 12px;
            width: 100%;
            max-width: 760px;
            padding: 24px;
            box-shadow: 0 20px 50px rgba(0, 0, 0, 0.5);
            animation: rtvModalIn .2s ease;
            max-height: 90vh;
            display: flex;
            flex-direction: column;
        }

        @keyframes rtvModalIn {
            from { opacity: 0; transform: scale(.95) translateY(10px); }
            to   { opacity: 1; transform: scale(1) translateY(0); }
        }

        .rtv-item-row {
            display: grid;
            grid-template-columns: 1fr 110px 100px 36px;
            gap: 10px;
            align-items: center;
            background: rgba(255, 255, 255, 0.02);
            border: 1px solid var(--border-color);
            border-radius: 6px;
            padding: 8px 12px;
        }

        .stock-badge {
            font-size: 11px;
            color: var(--text-secondary);
            background: rgba(255, 255, 255, 0.05);
            padding: 5px 8px;
            border-radius: 4px;
            display: inline-block;
            width: 100%;
            text-align: center;
        }
    </style>
</head>

<body class="rtv-page">
    <?php include 'includes/sidebar.php'; ?>
    <div class="main-content">
        <div class="page-header">
            <p class="date"><?php echo date('l, F j, Y'); ?></p>
            <h1 class="page-title">Return to Vendor (RTV)</h1>
            <div class="user-header-info">
                <?php include 'includes/notif_bell.php'; ?>
                <span class="user-name"><?php echo htmlspecialchars($Full_Name); ?></span>
                <span class="role-badge <?php echo strtolower($Role); ?>"><?php echo $Role; ?></span>
            </div>
        </div>

        <?php if ($success): ?>
            <div class="alert alert-success" style="margin-bottom:12px;"><?php echo htmlspecialchars($success); ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="alert alert-error" style="margin-bottom:12px;"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <!-- Stats Grid / Metrics Cards -->
        <div class="stats-grid" style="margin-bottom: 12px;">
            <div class="stat-box completed" onclick="window.location.href='?status=completed'" style="cursor:pointer;" title="Filter by Completed">
                <h3>Completed</h3>
                <div class="number"><?php echo number_format($statCompleted); ?></div>
            </div>
            <div class="stat-box approved" onclick="window.location.href='?status=approved'" style="cursor:pointer;" title="Filter by Approved">
                <h3>Approved</h3>
                <div class="number"><?php echo number_format($statApproved); ?></div>
            </div>
            <div class="stat-box pending" onclick="window.location.href='?status=pending'" style="cursor:pointer;" title="Filter by Pending">
                <h3>Pending</h3>
                <div class="number"><?php echo number_format($statPending); ?></div>
            </div>
            <div class="stat-box rejected" onclick="window.location.href='?status=rejected'" style="cursor:pointer;" title="Filter by Rejected">
                <h3>Rejected</h3>
                <div class="number"><?php echo number_format($statRejected); ?></div>
            </div>
        </div>

        <!-- Filter Tabs -->
        <div class="filter-tabs" style="margin-bottom: 12px;">
            <button class="filter-tab <?php echo $filter_status === 'all' ? 'active' : ''; ?>"
                onclick="window.location.href='?status=all'">
                All
            </button>
            
            <button class="filter-tab <?php echo $filter_status === 'pending' ? 'active' : ''; ?>"
                onclick="window.location.href='?status=pending'">
                Pending
            </button>
            <button class="filter-tab <?php echo $filter_status === 'approved' ? 'active' : ''; ?>"
                onclick="window.location.href='?status=approved'">
                Approved
            </button>
            <button class="filter-tab <?php echo $filter_status === 'rejected' ? 'active' : ''; ?>"
                onclick="window.location.href='?status=rejected'">
                Rejected
            </button>
            <button class="filter-tab <?php echo $filter_status === 'completed' ? 'active' : ''; ?>"
                onclick="window.location.href='?status=completed'">
                Completed
            </button>
        </div>

        <div class="card rtv-history-card" style="padding:14px 18px;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
                <h3 style="margin:0;">RTV History</h3>
                <div style="display:flex; align-items:center; gap:12px;">
                    <span style="font-size:12px; color:var(--text-secondary);">Total Records: <strong><?php echo $total_records; ?></strong></span>
                    <button type="button" class="btn btn-primary" onclick="openCreateRTVModal()"
                        style="display:inline-flex; align-items:center; gap:7px; padding:5px 12px; font-weight:700; font-size:12px; border-radius:6px;">
                        <i class="fas fa-plus"></i> Create RTV
                    </button>
                </div>
            </div>
            <div class="rtv-history-table-wrap">
                <table style="width:100%; border-collapse:collapse; table-layout:auto;">
                    <thead>
                        <tr style="text-align:left; border-bottom:1px solid #444;">
                            <th style="padding:7px 6px; font-size:10px; text-transform:uppercase; white-space:nowrap;">RTV #</th>
                            <th style="padding:7px 6px; font-size:10px; text-transform:uppercase; white-space:nowrap;">Reference</th>
                            <th style="padding:7px 6px; font-size:10px; text-transform:uppercase;">SKU / Product</th>
                            <th style="padding:7px 6px; font-size:10px; text-transform:uppercase;">Supplier</th>
                            <th style="padding:7px 6px; font-size:10px; text-transform:uppercase; text-align:center;">Qty</th>
                            <th style="padding:7px 6px; font-size:10px; text-transform:uppercase; white-space:nowrap;">Rider</th>
                            <th style="padding:7px 6px; font-size:10px; text-transform:uppercase;">Reason</th>
                            <th style="padding:7px 6px; font-size:10px; text-transform:uppercase; white-space:nowrap;">Authorized By</th>
                            <th style="padding:7px 6px; font-size:10px; text-transform:uppercase; text-align:center;">Status</th>
                            <th style="padding:7px 6px; font-size:10px; text-transform:uppercase; text-align:center;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($rtv_history)): ?>
                            <tr>
                                <td colspan="10" style="text-align:center; padding:40px; color:var(--text-secondary);">
                                    <i class="fas fa-box-open" style="font-size:2.5rem; opacity:0.3; margin-bottom:10px; display:block;"></i>
                                    No RTV records found. Click "Create RTV" to create a new return.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($rtv_history as $h): ?>
                                <?php $items_for_row = $rtv_items_map[$h['rtv_id']] ?? []; ?>
                                <tr style="border-bottom:1px solid #333; <?php echo $h['Status'] == 'PENDING' ? 'background:rgba(243,156,18,0.05);' : ''; ?>">
                                    <td style="padding:6px 6px; font-size:11px; white-space:nowrap;">
                                        <strong>RTV-<?php echo str_pad($h['rtv_id'], 4, '0', STR_PAD_LEFT); ?></strong>
                                    </td>
                                    <td style="padding:6px 6px; font-size:11px; white-space:nowrap;">
                                        <?php if ($h['PO_Number']): ?>
                                            <small style="font-size:10px;"><?php echo htmlspecialchars($h['PO_Number']); ?></small>
                                        <?php elseif ($h['Sale_Number']): ?>
                                            <small style="font-size:10px;">Sale: <?php echo htmlspecialchars($h['Sale_Number']); ?></small>
                                        <?php else: ?>
                                            <small style="font-size:10px; color:var(--text-secondary);">—</small>
                                        <?php endif; ?>
                                    </td>
                                    <td style="padding:6px 6px; line-height:1.3;">
                                        <?php if (!empty($items_for_row)): ?>
                                            <?php foreach ($items_for_row as $it): ?>
                                                <div style="margin-bottom:3px;">
                                                    <strong style="font-size:11px;"><?php echo htmlspecialchars($it['SKU']); ?></strong>
                                                    <?php if (count($items_for_row) > 1): ?>
                                                        <span style="font-size:10px; color:var(--text-secondary); font-weight:600;">(x<?php echo $it['Quantity']; ?>)</span>
                                                    <?php endif; ?>
                                                    <br>
                                                    <small style="font-size:10px; color:var(--text-secondary);"><?php echo htmlspecialchars(($it['Brand'] ? $it['Brand'] . ' ' : '') . $it['Product_Name']); ?></small>
                                                </div>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <strong style="font-size:11px;"><?php echo htmlspecialchars($h['Legacy_SKU'] ?? 'N/A'); ?></strong><br>
                                            <small style="font-size:10px; color:var(--text-secondary);"><?php echo htmlspecialchars($h['Legacy_Product_Name'] ?? 'Product'); ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td style="padding:6px 6px; font-size:11px;">
                                        <?php echo htmlspecialchars($h['Supplier_Name']); ?>
                                    </td>
                                    <td style="padding:6px 6px; font-size:11px; text-align:center;">
                                        <strong><?php echo !empty($items_for_row) ? array_sum(array_column($items_for_row, 'Quantity')) : $h['Quantity']; ?></strong>
                                    </td>
                                    <td style="padding:6px 6px; font-size:11px; white-space:nowrap;">
                                        <?php echo htmlspecialchars($h['Rider_Name'] ?: '—'); ?>
                                    </td>
                                    <td style="padding:6px 6px; font-size:11px;">
                                        <small style="font-size:10px; color:var(--text-secondary);"><?php echo htmlspecialchars($h['Reason']); ?></small>
                                    </td>
                                    <td style="padding:6px 6px; font-size:11px; line-height:1.2; white-space:nowrap;">
                                        <span><?php echo htmlspecialchars($h['Authorized_by'] ?: '—'); ?></span><br>
                                        <small style="font-size:10px; color:var(--text-secondary);">Req by: <?php echo htmlspecialchars($h['Processor'] ?: '—'); ?></small>
                                    </td>
                                    <td style="padding:6px 6px; text-align:center; white-space:nowrap;">
                                        <?php
                                        $status = $h['Status'] ?? '';
                                        if ($status === 'COMPLETED'): ?>
                                            <span style="font-size:10px;padding:3px 8px;background:rgba(39,174,96,0.15);color:#27ae60;border-radius:4px;display:inline-block;font-weight:700;">
                                                <i class="" style="margin-right:3px;"></i>COMPLETED
                                            </span>
                                        <?php elseif ($status === 'APPROVED' || $status === 'RETURNED'): ?>
                                            <span style="font-size:10px;padding:3px 8px;background:rgba(52,152,219,0.15);color:#3498db;border-radius:4px;display:inline-block;font-weight:700;">
                                                <i class="" style="margin-right:3px;"></i>APPROVED
                                            </span>
                                        <?php elseif ($status === 'REJECTED'): ?>
                                            <span style="font-size:10px;padding:3px 8px;background:rgba(231,76,60,0.15);color:#e74c3c;border-radius:4px;display:inline-block;font-weight:700;">
                                                <i class="" style="margin-right:3px;"></i>REJECTED
                                            </span>
                                        <?php elseif ($status === 'PENDING'): ?>
                                            <span style="font-size:10px;padding:3px 8px;background:rgba(243,156,18,0.15);color:#f39c12;border-radius:4px;display:inline-block;font-weight:700;">
                                                <i class="" style="margin-right:3px;"></i>PENDING
                                            </span>
                                        <?php else: ?>
                                            <span style="font-size:10px;padding:3px 7px;background:rgba(127,140,141,0.15);color:#95a5a6;border-radius:4px;display:inline-block;">
                                                <?php echo htmlspecialchars($status ?: 'PENDING'); ?>
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td style="padding:6px 6px; text-align:center; white-space:nowrap;">
                                        <?php if ($status === 'PENDING' && $Role === 'ADMIN'): ?>
                                            <div class="action-btns" style="display:inline-flex; gap:6px; align-items:center; justify-content:center;">
                                                <?php
                                                $modal_items = !empty($items_for_row)
                                                    ? array_values($items_for_row)
                                                    : ((!empty($h['Legacy_SKU'])) ? [[
                                                        'SKU'          => $h['Legacy_SKU'],
                                                        'Product_Name' => $h['Legacy_Product_Name'] ?? '',
                                                        'Brand'        => '',
                                                        'Quantity'     => (int)$h['Quantity'],
                                                    ]] : []);
                                                $modal_total_qty = !empty($items_for_row)
                                                    ? array_sum(array_column($items_for_row, 'Quantity'))
                                                    : (int)$h['Quantity'];
                                                ?>
                                                <button type="button"
                                                    class="btn-po-action btn-po-approve" data-tooltip="Approve"
                                                    data-rtv-id="<?php echo $h['rtv_id']; ?>"
                                                    data-supplier="<?php echo htmlspecialchars($h['Supplier_Name'], ENT_QUOTES); ?>"
                                                    data-reason="<?php echo htmlspecialchars($h['Reason'], ENT_QUOTES); ?>"
                                                    data-items="<?php echo htmlspecialchars(json_encode($modal_items), ENT_QUOTES); ?>"
                                                    data-total-qty="<?php echo $modal_total_qty; ?>"
                                                    onclick="openApproveModal(this)">
                                                    <i class="fas fa-check"></i>
                                                </button>
                                                <form method="POST" style="display:inline; margin:0;">
                                                    <input type="hidden" name="action" value="reject_rtv">
                                                    <input type="hidden" name="rtv_id" value="<?php echo $h['rtv_id']; ?>">
                                                    <button type="submit" class="btn-po-action btn-po-reject" data-tooltip="Reject" onclick="return confirm('Reject this return and restore stock?')">
                                                        <i class="fas fa-times"></i>
                                                    </button>
                                                </form>
                                            </div>
                                        <?php elseif (($status === 'APPROVED' || $status === 'RETURNED') && in_array($Role, ['ADMIN', 'INVENTORY_STAFF'], true)): ?>
                                            <div class="action-btns" style="display:inline-flex; gap:6px; align-items:center; justify-content:center;">
                                                <form method="POST" style="display:inline; margin:0;">
                                                    <input type="hidden" name="action" value="complete_rtv">
                                                    <input type="hidden" name="rtv_id" value="<?php echo $h['rtv_id']; ?>">
                                                    <button type="submit" class="btn-po-action btn-po-complete" data-tooltip="Mark Complete" onclick="return confirm('Mark this RTV as Completed?')">
                                                        <i class="fas fa-check-double"></i>
                                                    </button>
                                                </form>
                                            </div>
                                        <?php else: ?>
                                            <span style="color:var(--text-secondary); font-size:12px;">—</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($total_pages > 1): ?>
            <?php $status_query = ($filter_status !== 'all') ? '&status=' . urlencode($filter_status) : ''; ?>
            <div style="display:flex; justify-content:space-between; align-items:center; margin-top:10px; padding-top:8px; border-top:1px solid var(--border-color);">
                <span style="font-size:12px; color:var(--text-secondary);">
                    Page <?php echo $page; ?> of <?php echo $total_pages; ?>
                </span>
                <div style="display:flex; gap:4px; flex-wrap:wrap;">
                    <?php if ($page > 1): ?>
                        <a href="?page=<?php echo $page - 1; ?><?php echo $status_query; ?>" style="display:inline-flex;align-items:center;justify-content:center;min-width:30px;height:28px;padding:0 7px;border:1px solid var(--border-color);border-radius:5px;font-size:11px;color:var(--text-primary);text-decoration:none;background:var(--bg-primary);">&laquo; Prev</a>
                    <?php endif; ?>
                    <?php
                    $range = 2;
                    $start_pg = max(1, $page - $range);
                    $end_pg   = min($total_pages, $page + $range);
                    if ($start_pg > 1): ?>
                        <a href="?page=1<?php echo $status_query; ?>" style="display:inline-flex;align-items:center;justify-content:center;min-width:30px;height:28px;padding:0 7px;border:1px solid var(--border-color);border-radius:5px;font-size:11px;color:var(--text-primary);text-decoration:none;background:var(--bg-primary);">1</a>
                        <?php if ($start_pg > 2): ?><span style="padding:0 3px;line-height:28px;font-size:11px;color:var(--text-secondary);">…</span><?php endif; ?>
                    <?php endif; ?>
                    <?php for ($pg = $start_pg; $pg <= $end_pg; $pg++): ?>
                        <a href="?page=<?php echo $pg; ?><?php echo $status_query; ?>"
                            style="display:inline-flex;align-items:center;justify-content:center;min-width:30px;height:28px;padding:0 7px;border:1px solid <?php echo $pg === $page ? '#e74c3c' : 'var(--border-color)'; ?>;border-radius:5px;font-size:11px;color:<?php echo $pg === $page ? '#fff' : 'var(--text-primary)'; ?>;text-decoration:none;background:<?php echo $pg === $page ? '#e74c3c' : 'var(--bg-primary)'; ?>;font-weight:<?php echo $pg === $page ? '700' : 'normal'; ?>;">
                            <?php echo $pg; ?>
                        </a>
                    <?php endfor; ?>
                    <?php if ($end_pg < $total_pages): ?>
                        <?php if ($end_pg < $total_pages - 1): ?><span style="padding:0 3px;line-height:28px;font-size:11px;color:var(--text-secondary);">…</span><?php endif; ?>
                        <a href="?page=<?php echo $total_pages; ?><?php echo $status_query; ?>" style="display:inline-flex;align-items:center;justify-content:center;min-width:30px;height:28px;padding:0 7px;border:1px solid var(--border-color);border-radius:5px;font-size:11px;color:var(--text-primary);text-decoration:none;background:var(--bg-primary);"><?php echo $total_pages; ?></a>
                    <?php endif; ?>
                    <?php if ($page < $total_pages): ?>
                        <a href="?page=<?php echo $page + 1; ?><?php echo $status_query; ?>" style="display:inline-flex;align-items:center;justify-content:center;min-width:30px;height:28px;padding:0 7px;border:1px solid var(--border-color);border-radius:5px;font-size:11px;color:var(--text-primary);text-decoration:none;background:var(--bg-primary);">Next &raquo;</a>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Create RTV Modal -->
    <div id="createRtvModal" class="modal-overlay" onclick="if(event.target===this) closeCreateRTVModal()">
        <div class="modal-card">
            <div style="display:flex; justify-content:space-between; align-items:center; border-bottom:1px solid var(--border-color); padding-bottom:12px; margin-bottom:16px;">
                <h3 style="margin:0; font-size:1.15rem; color:var(--text-primary); display:flex; align-items:center; gap:8px;">
                    <i class="fas fa-undo-alt" style="color:var(--accent-primary, #e74c3c);"></i> Create Return to Vendor (RTV)
                </h3>
                <button type="button" onclick="closeCreateRTVModal()" style="background:none; border:none; color:var(--text-secondary); font-size:1.4rem; cursor:pointer; line-height:1;">&times;</button>
            </div>

            <form action="rtv.php" method="POST" id="rtvCreateForm" onsubmit="return validateRTVBatchForm(event)" style="display:flex; flex-direction:column; gap:14px; overflow-y:auto; padding-right:4px;">
                <input type="hidden" name="action" value="rtv_submit">

                <!-- 1. Supplier / Seller Selection -->
                <div class="form-group">
                    <label style="font-size:12px; font-weight:700; color:var(--text-primary); display:flex; justify-content:space-between; margin-bottom:6px;">
                        <span>Select Supplier / Seller <span style="color:#e74c3c;">*</span></span>
                        <span style="font-size:11px; font-weight:normal; color:var(--text-secondary);">One supplier per RTV transaction</span>
                    </label>
                    <select name="supplier_id" id="modal_supplier_id" required onchange="onModalSupplierChange(true)"
                        style="width:100%; padding:8px 12px; font-size:13px; background:var(--bg-primary); border:1px solid var(--border-color); color:var(--text-primary); border-radius:6px;">
                        <option value="">-- Select Supplier --</option>
                        <?php foreach ($suppliers as $s): ?>
                            <option value="<?php echo $s['Supplier_ID']; ?>"
                                data-email="<?php echo htmlspecialchars($s['Email'] ?? ''); ?>"
                                data-name="<?php echo htmlspecialchars($s['Supplier_Name']); ?>">
                                <?php echo htmlspecialchars($s['Supplier_Name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <div id="modal_supplier_badge" style="display:none; font-size:11px; margin-top:6px;"></div>
                </div>

                <!-- 2. Multiple Variants Section -->
                <div>
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                        <label style="font-size:12px; font-weight:700; color:var(--text-primary); margin:0;">
                            Variants to Return <span style="color:#e74c3c;">*</span>
                        </label>
                        <button type="button" class="btn btn-secondary btn-sm" onclick="addRTVItemRow()"
                            style="font-size:11px; padding:4px 10px; display:inline-flex; align-items:center; gap:5px; border-radius:4px;">
                            <i class="fas fa-plus"></i> Add Another Variant
                        </button>
                    </div>

                    <div style="display:grid; grid-template-columns: 1fr 110px 100px 36px; gap:10px; font-size:11px; font-weight:700; color:var(--text-secondary); text-transform:uppercase; padding:0 12px 4px;">
                        <span>Variant (SKU)</span>
                        <span style="text-align:center;">In Stock</span>
                        <span style="text-align:center;">Return Qty</span>
                        <span></span>
                    </div>

                    <div id="rtvItemsContainer" style="display:flex; flex-direction:column; gap:8px; max-height:220px; overflow-y:auto; padding-right:2px;">
                        <!-- Dynamic Item Rows Inserted Here -->
                    </div>
                </div>

                <!-- 3. Transaction Details -->
                <div style="display:grid; grid-template-columns:1fr 1fr; gap:14px;">
                    <div class="form-group">
                        <label style="font-size:12px; font-weight:700; color:var(--text-primary); display:block; margin-bottom:6px;">
                            Reason / Notes <span style="color:#e74c3c;">*</span>
                        </label>
                        <input type="text" name="reason" id="modal_rtv_reason" required
                            placeholder="e.g. Defective, Factory damage, Wrong item"
                            style="width:100%; padding:8px 12px; font-size:12px; background:var(--bg-primary); border:1px solid var(--border-color); color:var(--text-primary); border-radius:6px;">
                    </div>
                    <div class="form-group">
                        <label style="font-size:12px; font-weight:700; color:var(--text-primary); display:block; margin-bottom:6px;">
                            Rider / Courier Name <span style="font-size:11px; font-weight:normal; color:var(--text-secondary);">(Optional)</span>
                        </label>
                        <input type="text" name="rider_name" id="modal_rtv_rider"
                            placeholder="e.g. Juan Dela Cruz / Lalamove"
                            style="width:100%; padding:8px 12px; font-size:12px; background:var(--bg-primary); border:1px solid var(--border-color); color:var(--text-primary); border-radius:6px;">
                    </div>
                </div>

                <!-- Footer Actions -->
                <div style="display:flex; justify-content:flex-end; gap:10px; border-top:1px solid var(--border-color); padding-top:14px; margin-top:6px;">
                    <button type="button" class="btn btn-secondary" onclick="closeCreateRTVModal()" style="padding:8px 16px; font-size:12px;">Cancel</button>
                    <button type="submit" class="btn btn-primary" style="padding:8px 22px; font-size:12px; font-weight:700;">
                        <i class="fas fa-check"></i> Process RTV
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Confirm / Error Dialog Modal -->
    <div id="rtvConfirmModal" onclick="if(event.target===this) closeRTVModal()"
        style="display:none; position:fixed; inset:0; z-index:10000; background:rgba(0,0,0,0.7); backdrop-filter:blur(4px); align-items:center; justify-content:center;">
        <div style="background:var(--bg-card); border:1px solid var(--border-color); border-radius:14px; width:92%; max-width:440px; padding:24px 26px; box-shadow:0 20px 50px rgba(0,0,0,0.5); animation:rtvModalIn .2s ease;">
            <div id="rtvModalIcon" style="width:48px;height:48px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:1.3rem;margin-bottom:14px;"></div>
            <h3 id="rtvModalTitle" style="margin:0 0 8px;font-size:1.05rem;font-weight:800;color:var(--text-primary);"></h3>
            <div id="rtvModalBody" style="font-size:0.87rem;color:var(--text-secondary);line-height:1.6;margin-bottom:20px; max-height:200px; overflow-y:auto;"></div>
            <div id="rtvModalActions" style="display:flex;gap:10px;justify-content:flex-end;"></div>
        </div>
    </div>

    <!-- Approve RTV Modal -->
    <div id="approveRtvModal" onclick="if(event.target===this)closeApproveModal()"
        style="display:none;position:fixed;inset:0;z-index:10001;background:rgba(0,0,0,0.7);backdrop-filter:blur(4px);align-items:center;justify-content:center;">
        <div style="background:var(--bg-card);border:1px solid var(--border-color);border-radius:14px;width:92%;max-width:460px;padding:26px;box-shadow:0 20px 50px rgba(0,0,0,0.5);animation:rtvModalIn .2s ease;">

            <!-- Header -->
            <div style="display:flex;align-items:center;gap:12px;margin-bottom:16px;">
                <div style="width:44px;height:44px;border-radius:50%;background:rgba(39,174,96,0.15);color:#27ae60;display:flex;align-items:center;justify-content:center;font-size:1.2rem;flex-shrink:0;">
                    <i class="fas fa-check-circle"></i>
                </div>
                <div>
                    <h3 style="margin:0;font-size:1rem;font-weight:800;color:var(--text-primary);">Approve RTV</h3>
                    <p style="margin:2px 0 0;font-size:12px;color:var(--text-secondary);" id="approveModalSubtitle"></p>
                </div>
            </div>

            <!-- RTV Summary -->
            <div style="background:rgba(255,255,255,0.03);border:1px solid var(--border-color);border-radius:8px;padding:12px 14px;margin-bottom:14px;">
                <div style="font-size:11px;font-weight:700;color:var(--text-secondary);text-transform:uppercase;letter-spacing:.5px;margin-bottom:8px;">Return Summary</div>
                <div id="approveModalItems" style="display:flex;flex-direction:column;gap:5px;margin-bottom:8px;max-height:120px;overflow-y:auto;"></div>
                <div style="border-top:1px solid var(--border-color);padding-top:7px;display:flex;justify-content:space-between;font-size:12px;">
                    <span style="color:var(--text-secondary);">Reason:</span>
                    <strong id="approveModalReason" style="color:var(--text-primary);text-align:right;max-width:250px;"></strong>
                </div>
                <div style="display:flex;justify-content:space-between;font-size:12px;margin-top:4px;">
                    <span style="color:var(--text-secondary);">Total Qty:</span>
                    <strong id="approveModalTotalQty" style="color:var(--text-primary);"></strong>
                </div>
            </div>

            <!-- Inline Error Alert inside Modal -->
            <div id="approveModalError" style="display:none;margin-bottom:12px;padding:9px 12px;background:rgba(231,76,60,0.15);border:1px solid rgba(231,76,60,0.4);border-radius:6px;font-size:12px;color:#e74c3c;align-items:center;gap:8px;">
                <i class="fas fa-exclamation-circle" style="flex-shrink:0;"></i>
                <span id="approveModalErrorText"></span>
            </div>

            <form id="approveRtvForm" method="POST" onsubmit="handleApproveSubmit(event)" style="display:flex;flex-direction:column;gap:12px;">
                <input type="hidden" name="action" value="approve_rtv">
                <input type="hidden" name="rtv_id" id="approveRtvId" value="">
                <input type="hidden" name="ajax" value="1">

                <!-- Admin Password -->
                <div class="form-group">
                    <label style="font-size:12px;font-weight:700;color:var(--text-primary);display:block;margin-bottom:6px;">
                        <i class="fas fa-lock" style="color:#e74c3c;margin-right:5px;"></i>
                        Confirm Your Password <span style="color:#e74c3c;">*</span>
                    </label>
                    <input type="password" name="admin_password" id="approveAdminPassword" required autocomplete="current-password"
                        placeholder="Enter your admin password"
                        style="width:100%;padding:8px 12px;font-size:12px;background:var(--bg-primary);border:1px solid var(--border-color);color:var(--text-primary);border-radius:6px;">
                </div>

                <p style="font-size:12px;color:#2ecc71;margin:0;display:flex;align-items:center;gap:6px;">
                    <i class="fas fa-envelope"></i>
                    Approving will send a notification email to the supplier.
                </p>

                <div style="display:flex;justify-content:flex-end;gap:10px;border-top:1px solid var(--border-color);padding-top:14px;margin-top:4px;">
                    <button type="button" class="btn btn-secondary" onclick="closeApproveModal()" style="padding:7px 16px;font-size:12px;">Cancel</button>
                    <button type="submit" id="approveSubmitBtn" class="btn btn-primary" style="padding:7px 20px;font-size:12px;font-weight:700;background:#27ae60;border-color:#27ae60;">
                        <i class="fas fa-check"></i> Confirm Approve
                    </button>
                </div>
            </form>
        </div>
    </div>

    <script>
        let rowCounter = 0;
        const availableVariants = <?php echo json_encode($items); ?>;
        const allSuppliers = <?php echo json_encode($suppliers); ?>;

        function openCreateRTVModal() {
            document.getElementById('rtvCreateForm').reset();
            document.getElementById('rtvItemsContainer').innerHTML = '';
            document.getElementById('modal_supplier_badge').style.display = 'none';
            rowCounter = 0;
            addRTVItemRow();
            document.getElementById('createRtvModal').style.display = 'flex';
        }

        function closeCreateRTVModal() {
            document.getElementById('createRtvModal').style.display = 'none';
        }

        // ── Approve Modal ──────────────────────────────────────────
        function openApproveModal(btn) {
            const rtvId      = btn.dataset.rtvId;
            const supplier   = btn.dataset.supplier;
            const reason     = btn.dataset.reason;
            const totalQty   = btn.dataset.totalQty;
            let items = [];
            try { items = JSON.parse(btn.dataset.items || '[]'); } catch(e) {}

            document.getElementById('approveRtvId').value = rtvId;
            document.getElementById('approveModalSubtitle').textContent = 'Supplier: ' + supplier;
            document.getElementById('approveModalReason').textContent = reason || '—';
            document.getElementById('approveModalTotalQty').textContent = totalQty + ' pcs';
            document.getElementById('approveAdminPassword').value = '';

            // Reset inline error
            const errBox = document.getElementById('approveModalError');
            if (errBox) {
                errBox.style.display = 'none';
                document.getElementById('approveModalErrorText').textContent = '';
            }

            // Build items list
            const itemsContainer = document.getElementById('approveModalItems');
            if (items && items.length > 0) {
                itemsContainer.innerHTML = items.map(it =>
                    `<div style="display:flex;justify-content:space-between;align-items:center;font-size:12px;padding:3px 0;">
                        <span><strong style="color:var(--text-primary);">${it.SKU || 'SKU'}</strong>
                        <span style="color:var(--text-secondary);font-size:11px;"> — ${it.Brand ? it.Brand + ' ' : ''}${it.Product_Name || ''}</span></span>
                        <span style="background:rgba(255,255,255,0.07);border-radius:4px;padding:2px 8px;font-size:11px;font-weight:700;white-space:nowrap;">x${it.Quantity}</span>
                    </div>`
                ).join('');
            } else {
                itemsContainer.innerHTML = '<div style="font-size:12px;color:var(--text-secondary);">— No item details available</div>';
            }

            document.getElementById('approveRtvModal').style.display = 'flex';
            setTimeout(() => {
                const passInp = document.getElementById('approveAdminPassword');
                if (passInp) passInp.focus();
            }, 100);
        }

        function closeApproveModal() {
            document.getElementById('approveRtvModal').style.display = 'none';
            const errBox = document.getElementById('approveModalError');
            if (errBox) errBox.style.display = 'none';
        }

        async function handleApproveSubmit(e) {
            e.preventDefault();
            const form = document.getElementById('approveRtvForm');
            const submitBtn = document.getElementById('approveSubmitBtn');
            const errBox = document.getElementById('approveModalError');
            const errText = document.getElementById('approveModalErrorText');
            const passInput = document.getElementById('approveAdminPassword');

            // Hide error before submitting
            errBox.style.display = 'none';
            errText.textContent = '';

            const originalBtnHtml = submitBtn.innerHTML;
            submitBtn.disabled = true;
            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Verifying...';

            try {
                const formData = new FormData(form);
                const response = await fetch('rtv.php', {
                    method: 'POST',
                    body: formData
                });

                const data = await response.json();

                if (data.success) {
                    // Success! Redirect to page with success message
                    window.location.href = 'rtv.php?success=' + encodeURIComponent(data.message || 'RTV approved successfully.');
                } else {
                    // Show error inside modal without closing or reloading
                    errText.textContent = data.message || 'Incorrect password. Please try again.';
                    errBox.style.display = 'flex';
                    passInput.value = '';
                    passInput.focus();
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = originalBtnHtml;
                }
            } catch (err) {
                errText.textContent = 'An unexpected error occurred. Please try again.';
                errBox.style.display = 'flex';
                submitBtn.disabled = false;
                submitBtn.innerHTML = originalBtnHtml;
            }
        }

        function buildVariantOptions(selectedSupplierId, currentVal) {
            let html = '<option value="" ' + (!currentVal ? 'selected' : '') + ' disabled>-- Select Variant (SKU) --</option>';
            
            const filtered = availableVariants.filter(v => {
                if (!selectedSupplierId || selectedSupplierId === '' || selectedSupplierId === '0') return true;
                return String(v.Supplier_ID) === String(selectedSupplierId) || String(v.Supplier_ID) === '0';
            });

            filtered.forEach(v => {
                const brand = v.Brand ? v.Brand + ' ' : '';
                const isSelected = String(v.Variant_ID) === String(currentVal) ? 'selected' : '';
                html += `<option value="${v.Variant_ID}" ${isSelected} data-stock="${v.Quantity_In_Stock}" data-sku="${v.SKU}" data-supplier-id="${v.Supplier_ID || 0}" data-supplier-name="${v.Supplier_Name || ''}">
                    ${v.SKU} - ${brand}${v.Product_Name} (${v.Quantity_In_Stock} in stock)
                </option>`;
            });

            return html;
        }

        function onModalSupplierChange(syncDropdowns = true) {
            const sel = document.getElementById('modal_supplier_id');
            const badge = document.getElementById('modal_supplier_badge');
            const supplierId = sel.value;

            if (!supplierId) {
                badge.style.display = 'none';
            } else {
                const opt = sel.options[sel.selectedIndex];
                const email = opt.getAttribute('data-email');
                badge.style.display = 'block';
                if (email) {
                    badge.innerHTML = '<span style="color:#2ecc71;"><i class="fas fa-envelope-circle-check"></i> Return email will be sent to: <strong>' + email + '</strong></span>';
                } else {
                    badge.innerHTML = '<span style="color:#f39c12;"><i class="fas fa-exclamation-triangle"></i> Note: No email address registered for this supplier.</span>';
                }
            }

            if (syncDropdowns) {
                const rows = document.querySelectorAll('.rtv-item-row');
                rows.forEach(row => {
                    const selectEl = row.querySelector('.rtv-variant-select');
                    if (selectEl) {
                        const currentVal = selectEl.value;
                        selectEl.innerHTML = buildVariantOptions(supplierId, currentVal);
                        if (selectEl.value !== currentVal) {
                            const rId = row.id.replace('rtv_row_', '');
                            const stockDisplay = document.getElementById('stock_display_' + rId);
                            const qtyInput = document.getElementById('qty_input_' + rId);
                            if (stockDisplay) stockDisplay.textContent = 'Stock: -';
                            if (qtyInput) qtyInput.removeAttribute('max');
                        }
                    }
                });
            }
        }

        function addRTVItemRow() {
            rowCounter++;
            const container = document.getElementById('rtvItemsContainer');
            const rowId = 'rtv_row_' + rowCounter;
            const currentSupplierId = document.getElementById('modal_supplier_id').value;

            const row = document.createElement('div');
            row.id = rowId;
            row.className = 'rtv-item-row';

            const optionsHtml = buildVariantOptions(currentSupplierId, '');
            const selectHtml = `<select name="items[${rowCounter}][variant_id]" class="rtv-variant-select" required onchange="onRowVariantChange(this, ${rowCounter})" style="width:100%; padding:6px 8px; font-size:12px; height:32px; background:var(--bg-primary); border:1px solid var(--border-color); color:var(--text-primary); border-radius:4px;">
                ${optionsHtml}
            </select>`;

            row.innerHTML = `
                <div>${selectHtml}</div>
                <div style="text-align:center;">
                    <span class="stock-badge" id="stock_display_${rowCounter}">Stock: -</span>
                </div>
                <div>
                    <input type="number" name="items[${rowCounter}][quantity]" id="qty_input_${rowCounter}" min="1" value="1" required placeholder="Qty"
                        style="width:100%; padding:6px 8px; font-size:12px; height:32px; background:var(--bg-primary); border:1px solid var(--border-color); color:var(--text-primary); border-radius:4px; text-align:center;">
                </div>
                <div>
                    <button type="button" onclick="removeRTVItemRow('${rowId}')" title="Remove row" style="color:#e74c3c; background:rgba(231,76,60,0.1); border:none; width:32px; height:32px; border-radius:4px; cursor:pointer; display:flex; align-items:center; justify-content:center;">
                        <i class="fas fa-trash"></i>
                    </button>
                </div>
            `;

            container.appendChild(row);
            updateRemoveButtonsState();
        }

        function removeRTVItemRow(rowId) {
            const row = document.getElementById(rowId);
            if (row) {
                row.remove();
                updateRemoveButtonsState();
            }
        }

        function updateRemoveButtonsState() {
            const rows = document.querySelectorAll('.rtv-item-row');
            const deleteButtons = document.querySelectorAll('.rtv-item-row button');
            if (rows.length <= 1) {
                deleteButtons.forEach(btn => {
                    btn.style.opacity = '0.3';
                    btn.style.cursor = 'not-allowed';
                    btn.disabled = true;
                });
            } else {
                deleteButtons.forEach(btn => {
                    btn.style.opacity = '1';
                    btn.style.cursor = 'pointer';
                    btn.disabled = false;
                });
            }
        }

        function onRowVariantChange(selectEl, rowIndex) {
            const stockDisplay = document.getElementById('stock_display_' + rowIndex);
            const qtyInput = document.getElementById('qty_input_' + rowIndex);
            if (!selectEl.value) {
                if (stockDisplay) stockDisplay.textContent = 'Stock: -';
                if (qtyInput) qtyInput.removeAttribute('max');
                return;
            }
            const opt = selectEl.options[selectEl.selectedIndex];
            const stock = parseInt(opt.getAttribute('data-stock') || '0', 10);
            if (stockDisplay) {
                stockDisplay.innerHTML = '<strong style="color:#2ecc71;">' + stock + '</strong> in stock';
            }
            if (qtyInput) {
                qtyInput.max = stock;
                if (parseInt(qtyInput.value, 10) > stock) {
                    qtyInput.value = stock;
                }
            }

            // Auto-detect supplier from the selected variant
            const supplierSelect = document.getElementById('modal_supplier_id');
            const variantSupplierId = opt.getAttribute('data-supplier-id');
            if (supplierSelect && variantSupplierId && variantSupplierId !== '0') {
                if (!supplierSelect.value) {
                    supplierSelect.value = variantSupplierId;
                    onModalSupplierChange(false);
                    const rows = document.querySelectorAll('.rtv-item-row');
                    rows.forEach(r => {
                        const s = r.querySelector('.rtv-variant-select');
                        if (s && s !== selectEl) {
                            s.innerHTML = buildVariantOptions(variantSupplierId, s.value);
                        }
                    });
                }
            }
        }

        function closeRTVModal() {
            document.getElementById('rtvConfirmModal').style.display = 'none';
        }

        function showRTVModal({ type, title, message, onConfirm }) {
            const modal = document.getElementById('rtvConfirmModal');
            const icon = document.getElementById('rtvModalIcon');
            const titleEl = document.getElementById('rtvModalTitle');
            const bodyEl = document.getElementById('rtvModalBody');
            const actions = document.getElementById('rtvModalActions');

            titleEl.textContent = title;
            bodyEl.innerHTML = message;
            actions.innerHTML = '';

            if (type === 'error') {
                icon.style.background = 'rgba(231,76,60,0.15)';
                icon.style.color = '#e74c3c';
                icon.innerHTML = '<i class="fas fa-exclamation-circle"></i>';

                const okBtn = document.createElement('button');
                okBtn.textContent = 'OK';
                okBtn.className = 'btn btn-secondary';
                okBtn.style.cssText = 'padding:6px 16px; font-size:12px;';
                okBtn.onclick = closeRTVModal;
                actions.appendChild(okBtn);
            } else {
                icon.style.background = 'rgba(52,152,219,0.15)';
                icon.style.color = '#3498db';
                icon.innerHTML = '<i class="fas fa-undo-alt"></i>';

                const cancelBtn = document.createElement('button');
                cancelBtn.textContent = 'Cancel';
                cancelBtn.className = 'btn btn-secondary';
                cancelBtn.style.cssText = 'padding:6px 16px; font-size:12px;';
                cancelBtn.onclick = closeRTVModal;

                const confirmBtn = document.createElement('button');
                confirmBtn.textContent = 'Yes, Process Return';
                confirmBtn.className = 'btn btn-primary';
                confirmBtn.style.cssText = 'padding:6px 18px; font-size:12px; font-weight:700;';
                confirmBtn.onclick = () => { closeRTVModal(); onConfirm(); };

                actions.appendChild(cancelBtn);
                actions.appendChild(confirmBtn);
            }

            modal.style.display = 'flex';
        }

        function validateRTVBatchForm(e) {
            e.preventDefault();

            const supplierSel = document.getElementById('modal_supplier_id');
            const reasonInput = document.getElementById('modal_rtv_reason');
            const rows = document.querySelectorAll('.rtv-item-row');
            let errors = [];

            if (!supplierSel.value) {
                errors.push('Please select a supplier / seller.');
            }

            if (rows.length === 0) {
                errors.push('Please add at least one variant to return.');
            }

            let selectedVariantIds = [];
            let totalQty = 0;

            rows.forEach((row, idx) => {
                const varSelect = row.querySelector('.rtv-variant-select');
                const qtyInput = row.querySelector('input[type="number"]');

                if (!varSelect || !varSelect.value) {
                    errors.push(`Row ${idx + 1}: Please select a product variant.`);
                    return;
                }

                const vId = varSelect.value;
                const opt = varSelect.options[varSelect.selectedIndex];
                const maxStock = parseInt(opt.getAttribute('data-stock') || '0', 10);
                const qty = parseInt(qtyInput ? qtyInput.value : '0', 10);

                if (!qty || qty < 1) {
                    errors.push(`Row ${idx + 1}: Please enter a valid return quantity.`);
                } else if (qty > maxStock) {
                    errors.push(`Row ${idx + 1} (${opt.getAttribute('data-sku')}): Quantity (${qty}) exceeds available stock (${maxStock}).`);
                }

                if (selectedVariantIds.includes(vId)) {
                    errors.push(`Duplicate variant selected: ${opt.getAttribute('data-sku')}. Please combine into one row.`);
                } else {
                    selectedVariantIds.push(vId);
                }

                totalQty += qty;
            });

            if (!reasonInput.value.trim()) {
                errors.push('Reason / Notes is required.');
            }

            if (errors.length > 0) {
                showRTVModal({
                    type: 'error',
                    title: 'Please check the form',
                    message: '<ul style="margin:0;padding-left:18px;">' + errors.map(er => `<li>${er}</li>`).join('') + '</ul>'
                });
                return false;
            }

            // Simple confirmation modal
            showRTVModal({
                type: 'confirm',
                title: 'Create Return to Vendor',
                message: 'Are you sure you want to create a return to vendor?',
                onConfirm: () => {
                    closeCreateRTVModal();
                    document.getElementById('rtvCreateForm').submit();
                }
            });

            return false;
        }

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                closeRTVModal();
                closeApproveModal();
                closeCreateRTVModal();
            }
        });
    </script>
</body>

</html>