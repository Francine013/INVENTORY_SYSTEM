<?php
session_start();
if (!isset($_SESSION['User_id'])) {
    header("Location: login.php");
    exit;
}

require_once "config.php";
require_once "includes/mailer_config.php";
require_once "includes/login_guard.php";
$db = new Database();
$conn = $db->getConnection();

// Login-attempt columns for the lock/unlock state shown on this page.
login_guard_ensure_schema($conn);

$User_id = $_SESSION['User_id'];
$Role = $_SESSION['Role'] ?? 'STAFF';

// STRICT ACCESS: Only ADMIN
checkAccess(['ADMIN']);

$successMsg = '';
$errorMsg = '';

// ========== HANDLE ACTIONS (AJAX READY) ==========
$is_ajax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest';

// ADD USER
if (isset($_POST['add_user'])) {
    try {
        $username = trim($_POST['username']);
        $first_name = trim($_POST['first_name']);
        $last_name = trim($_POST['last_name']);
        $email = trim($_POST['email']);
        $role = $_POST['role'];

        if (empty($username) || empty($first_name) || empty($email) || empty($role)) {
            throw new Exception("All fields are required.");
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !str_ends_with($email, "@gmail.com")) {
            throw new Exception("Invalid email. Must be a valid @gmail.com address.");
        }

        // Check if username exists
        $stmt = $conn->prepare("SELECT User_ID FROM users WHERE Username = ? OR Email = ?");
        $stmt->execute([$username, $email]);
        if ($stmt->fetch()) {
            throw new Exception("Username or Email already exists.");
        }

        // Autogenerate 6-digit password
        $password = str_pad(rand(0, 999999), 6, '0', STR_PAD_LEFT);

        // Hash Password
        $password_hash = password_hash($password, PASSWORD_DEFAULT);

        // Insert User (Changed_Password = 1 by default)
        $stmt = $conn->prepare("
            INSERT INTO users (Username, Password_Hash, First_Name, Last_Name, Email, Role, Status, Login_Attempts, Changed_Password, Created_At) 
            VALUES (?, ?, ?, ?, ?, ?, 'ACTIVE', 3, 1, NOW())
        ");
        $stmt->execute([$username, $password_hash, $first_name, $last_name, $email, $role]);

        // Send Email
        $sent = sendResetCode($email, $first_name, $password); // Reusing sendResetCode for initial password
        if ($sent) {
            $successMsg = "User created successfully. A 6-digit password (<strong>$password</strong>) has been sent to their email.";
        } else {
            $successMsg = "User created, but email failed. Manual password: <strong>$password</strong>";
        }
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

// UPDATE USER
if (isset($_POST['update_user'])) {
    try {
        $edit_user_id = $_POST['user_id'];
        $first_name = trim($_POST['first_name']);
        $last_name = trim($_POST['last_name']);
        $email = trim($_POST['email']);
        $role = $_POST['role'];
        $status = $_POST['status'];

        if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new Exception("Valid Email is required.");
        }

        // Check Email uniqueness (excluding self)
        $stmt = $conn->prepare("SELECT User_ID FROM users WHERE Email = ? AND User_ID != ?");
        $stmt->execute([$email, $edit_user_id]);
        if ($stmt->fetch()) {
            throw new Exception("Email is already used by another user.");
        }

        if ($edit_user_id == $User_id) {
            if ($status == 'DEACTIVATED') {
                throw new Exception("You cannot deactivate your own account.");
            }
        }

        // Block deactivating an ADMIN account
        if ($role === 'ADMIN' && $status === 'DEACTIVATED') {
            throw new Exception("Admin accounts cannot be deactivated.");
        }

        $params = [$first_name, $last_name, $email, $role, $status, $edit_user_id];

        $stmt = $conn->prepare("
            UPDATE users 
            SET First_Name = ?, Last_Name = ?, Email = ?, Role = ?, Status = ?
            WHERE User_ID = ?
        ");
        $stmt->execute($params);

        $successMsg = "User updated successfully.";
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

// RESET ATTEMPTS
if (isset($_POST['reset_attempts'])) {
    try {
        $target_id = (int) $_POST['user_id'];
        // Clears the failed-attempt counter and lifts a temporary lockout, so
        // an admin can release a locked-out user immediately.
        login_guard_reset($conn, $target_id);
        login_guard_log($conn, $target_id, '', 'LOGIN_ATTEMPTS_RESET', 'Failed-attempt counter reset and any temporary lockout lifted by an administrator.');
        $successMsg = "Login attempts reset to " . LOGIN_MAX_ATTEMPTS . " and any lockout was lifted.";
    } catch (Exception $e) {
        $errorMsg = $e->getMessage();
    }
}

// REMOVED: FORCE PASSWORD CHANGE (Handled by initial creation)

// DELETE USER
if (isset($_POST['delete_user'])) {
    try {
        $delete_id = $_POST['user_id'];

        if ($delete_id == $User_id) {
            throw new Exception("You cannot delete your own account.");
        }

        // Check if user is ACTIVE
        $stmt = $conn->prepare("SELECT Status FROM users WHERE User_ID = ?");
        $stmt->execute([$delete_id]);
        $uStatus = $stmt->fetchColumn();

        if ($uStatus == 'ACTIVE') {
            throw new Exception("Cannot delete an ACTIVE user. Please deactivate them first.");
        }

        $stmt = $conn->prepare("DELETE FROM users WHERE User_ID = ?");
        $stmt->execute([$delete_id]);

        $successMsg = "User deleted successfully.";
    } catch (PDOException $e) {
        // Integrity constraint violation likely
        $errorMsg = "Cannot delete user. They may have associated sales or records.";
    } catch (Exception $e) {
        $errorMsg = $e->getMessage();
    }
}

// ========== FETCH STATS ==========
$totalUsers = $conn->query("SELECT COUNT(*) FROM users")->fetchColumn();
$activeUsers = $conn->query("SELECT COUNT(*) FROM users WHERE Status = 'ACTIVE'")->fetchColumn();
// A spent counter is a lockout for every role: admin for 15 minutes, staff
// until they are reset here. If the tracking columns could not be created the
// page still has to work, so report none locked.
try {
    $lockedUsers = $conn->query(
        "SELECT COUNT(*) FROM users
          WHERE Login_Attempts <= 0
            AND Status = 'ACTIVE'"
    )->fetchColumn();
} catch (Exception $e) {
    $lockedUsers = 0;
}
$adminCount = $conn->query("SELECT COUNT(*) FROM users WHERE Role = 'ADMIN'")->fetchColumn();

// ========== FETCH USERS WITH FILTERS ==========
$search = $_GET['search'] ?? '';
$filter_role = $_GET['role'] ?? 'all';
$filter_status = $_GET['status'] ?? 'all';

$where = ["1=1"];
$params = [];

if ($search) {
    $where[] = "(Username LIKE :search OR First_Name LIKE :search OR Last_Name LIKE :search OR Email LIKE :search)";
    $params[':search'] = "%$search%";
}

if ($filter_role != 'all') {
    $where[] = "Role = :role";
    $params[':role'] = $filter_role;
}

if ($filter_status != 'all') {
    $where[] = "Status = :status";
    $params[':status'] = $filter_status;
}

$whereSQL = implode(" AND ", $where);
$stmt = $conn->prepare("SELECT * FROM users WHERE $whereSQL ORDER BY Role ASC, First_Name ASC");
$stmt->execute($params);
$users = $stmt->fetchAll(PDO::FETCH_ASSOC);

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>User Management - Kicks on the South</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="style.css?v=<?php echo filemtime('style.css'); ?>">
    <style>
        /* Centering and Premium Black Theme for Modals */
        .modal {
            display: none;
            position: fixed;
            z-index: 1000;
            left: 0;
            top: 0;
            width: 100%;
            height: 100%;
            background-color: rgba(0, 0, 0, 0.5);
            /* Match global shadow */
            overflow-y: auto;
        }

        .modal-content {
            background: #EEEEEE !important;
            color: #111827 !important;
            border: 1px solid #d1d5db !important;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.35) !important;
            width: 500px;
            max-width: 90%;
            margin: 3% auto !important;
            /* Standard margin */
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

        .modal-content input {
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

        .modal-content select {
            background: #ffffff !important;
            border: 1px solid #cccccc !important;
            color: #111827 !important;
            padding: 8px 14px;
            border-radius: 20px !important;
            width: 100%;
            box-sizing: border-box;
            height: 38px;
            line-height: 1.5;
            appearance: auto;
            -webkit-appearance: auto;
            overflow: visible;
        }

        .modal-content input:focus,
        .modal-content select:focus {
            border-color: #3b82f6 !important;
            outline: none;
        }

        .modal-content input::placeholder {
            color: #6b7280 !important;
        }

        #addModal .close,
        #editModal .close {
            color: #4b5563 !important;
            font-size: 28px;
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
        }

        .modal-content .btn-primary:hover {
            background: var(--accent-hover) !important;
            transform: translateY(-1px);
        }

        /* Consistency for Username placeholder */
        input#edit_username {
            background: var(--bg-primary) !important;
            color: var(--text-secondary) !important;
            border: 1px solid var(--border-color) !important;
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
            background: rgba(239, 68, 68, 0.12);
            color: #ef4444;
            border: 1px solid rgba(239, 68, 68, 0.3);
        }

        .modal-success {
            background: rgba(16, 185, 129, 0.12);
            color: #10b981;
            border: 1px solid rgba(16, 185, 129, 0.3);
        }

        /* Internal Table Scroll & Sticky Headers */
        html,
        body {
            height: 100%;
            overflow: auto;
        }

        .main-content {
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            overflow: visible;
            box-sizing: border-box;
            padding-bottom: 20px;
        }

        .main-content>.card {
            flex: 1;
            min-height: 0;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }

        .main-content>.card>div[style*="overflow-x"] {
            flex: 1;
            min-height: 0;
            overflow: auto !important;
        }

        .main-content>.card table thead th {
            position: sticky;
            top: 0;
            z-index: 10;
            background: var(--bg-card);
        }

        /* Red Theme & Compact Font Size Overhaul for User Management */
        body .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 12px;
            margin-bottom: 16px;
        }



        .filters .filter-group label {
            font-size: 11px !important;
            font-weight: 600 !important;
            color: var(--text-secondary) !important;
            margin-bottom: 4px;
        }

        .filters .filter-group input,
        .filters .filter-group select {
            font-size: 12px !important;
            height: 34px !important;
            border-radius: 6px !important;
            border: 1px solid var(--border-color) !important;
            background: var(--bg-card) !important;
            color: var(--text-primary) !important;
            padding: 4px 10px !important;
            transition: all 0.2s ease;
        }

        .filters .filter-group input:focus,
        .filters .filter-group select:focus {
            border-color: #c11b17 !important;
            box-shadow: 0 0 8px rgba(193, 27, 23, 0.3) !important;
            outline: none;
        }

        .btn-add-user {
            background: linear-gradient(135deg, #c11b17 0%, #8b0000 100%) !important;
            color: #ffffff !important;
            font-weight: 700 !important;
            font-size: 12px !important;
            padding: 0 18px !important;
            height: 38px !important;
            border-radius: 24px !important;
            border: none !important;
            box-shadow: 0 2px 8px rgba(193, 27, 23, 0.3) !important;
            cursor: pointer;
            transition: all 0.2s ease;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        .btn-add-user:hover {
            background: linear-gradient(135deg, #e11d48 0%, #c11b17 100%) !important;
            transform: translateY(-1px);
        }

        /* Compact User Table Styling */
        .user-table {
            width: 100%;
            border-collapse: collapse;
        }

        .user-table th {
            font-size: 11px !important;
            font-weight: 700 !important;
            text-transform: uppercase !important;
            letter-spacing: 0.5px !important;
            padding: 8px 12px !important;
            color: var(--text-secondary) !important;
            background: var(--bg-card) !important;
            border-bottom: 2px solid var(--border-color) !important;
        }

        .user-table td {
            font-size: 12px !important;
            padding: 8px 12px !important;
            vertical-align: middle !important;
            border-bottom: 1px solid var(--border-color) !important;
        }

        .user-table tr:hover td {
            background: transparent !important;
        }

        /* Role & Status Badges */
        .user-role-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 10px;
            font-weight: 700;
            padding: 3px 10px;
            border-radius: 20px;
            letter-spacing: 0.4px;
            text-transform: uppercase;
        }

        .user-role-badge.role-admin {
            background: #fee2e2;
            color: #b91c1c;
            border: 1px solid #fca5a5;
        }

        .user-role-badge.role-staff {
            background: #e0e7ff;
            color: #3730a3;
            border: 1px solid #c7d2fe;
        }

        .user-role-badge.role-cashier {
            background: #fef3c7;
            color: #92400e;
            border: 1px solid #fde68a;
        }

        [data-theme='dark'] .user-role-badge.role-admin {
            background: rgba(193, 27, 23, 0.25);
            color: #fca5a5;
            border: 1px solid rgba(193, 27, 23, 0.45);
        }

        [data-theme='dark'] .user-role-badge.role-staff {
            background: rgba(99, 102, 241, 0.2);
            color: #c7d2fe;
            border: 1px solid rgba(99, 102, 241, 0.35);
        }

        [data-theme='dark'] .user-role-badge.role-cashier {
            background: rgba(245, 158, 11, 0.2);
            color: #fde68a;
            border: 1px solid rgba(245, 158, 11, 0.35);
        }

        .user-status-badge {
            font-size: 10.5px;
            font-weight: 700;
            padding: 3px 10px;
            border-radius: 20px;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }

        .user-status-badge.status-active {
            background: #dcfce7 !important;
            color: #15803d !important;
            border: 1px solid #86efac !important;
        }

        .user-status-badge.status-active i {
            color: #15803d !important;
        }

        .user-status-badge.status-deactivated {
            background: #fee2e2 !important;
            color: #b91c1c !important;
            border: 1px solid #fca5a5 !important;
        }

        .user-status-badge.status-deactivated i {
            color: #b91c1c !important;
        }

        [data-theme='dark'] .user-status-badge.status-active {
            background: rgba(34, 197, 94, 0.18) !important;
            color: #4ade80 !important;
            border: 1px solid rgba(34, 197, 94, 0.35) !important;
        }

        [data-theme='dark'] .user-status-badge.status-active i {
            color: #4ade80 !important;
        }

        [data-theme='dark'] .user-status-badge.status-deactivated {
            background: rgba(239, 68, 68, 0.18) !important;
            color: #f87171 !important;
            border: 1px solid rgba(239, 68, 68, 0.35) !important;
        }

        [data-theme='dark'] .user-status-badge.status-deactivated i {
            color: #f87171 !important;
        }

        /* Action Buttons with #EEEEEE Background & High Visibility Icons */
        .btn-action-edit,
        .btn-action-key,
        .btn-action-trash {
            background: #EEEEEE !important;
            border: 1.2px solid #d4d4d8 !important;
            padding: 6px 9px !important;
            font-size: 12px !important;
            border-radius: 8px !important;
            cursor: pointer;
            transition: all 0.2s ease;
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.08) !important;
        }

        .btn-action-edit svg {
            color: #1d4ed8 !important;
            fill: #1d4ed8 !important;
            display: inline-block !important;
        }

        .btn-action-key i {
            color: #b45309 !important;
            display: inline-block !important;
        }

        .btn-action-trash svg {
            color: #b91c1c !important;
            fill: #b91c1c !important;
            display: inline-block !important;
        }

        .btn-action-edit:hover,
        .btn-action-key:hover,
        .btn-action-trash:hover {
            background: #e0e0e0 !important;
            border-color: #c4c4c8 !important;
            transform: translateY(-1px);
            box-shadow: 0 3px 8px rgba(0, 0, 0, 0.12) !important;
        }

        /* Dark mode action buttons: darker background and crisp icons */
        [data-theme='dark'] .btn-action-edit,
        [data-theme='dark'] .btn-action-key,
        [data-theme='dark'] .btn-action-trash {
            background: #262626 !important;
            border-color: #3f3f46 !important;
            color: #ffffff !important;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.4) !important;
        }

        [data-theme='dark'] .btn-action-edit:hover,
        [data-theme='dark'] .btn-action-key:hover,
        [data-theme='dark'] .btn-action-trash:hover {
            background: #333333 !important;
            border-color: #52525b !important;
        }

        [data-theme='dark'] .btn-action-edit svg {
            color: #60a5fa !important;
            fill: #60a5fa !important;
        }

        [data-theme='dark'] .btn-action-key i {
            color: #fbbf24 !important;
        }

        [data-theme='dark'] .btn-action-trash svg {
            color: #f87171 !important;
            fill: #f87171 !important;
        }

        /* Remove border and card container around user records table */
        body.users-page .card,
        .users-page .main-content > .card {
            background: transparent !important;
            border: none !important;
            box-shadow: none !important;
            padding-left: 0 !important;
            padding-right: 0 !important;
        }
    </style>
</head>

<body class="users-page">

    <?php include 'includes/sidebar.php'; ?>

    <div class="main-content">
        <div class="page-header">
            <div class="header-left">
                <form method="GET" action="users.php" class="header-search-form">
                    <?php if ($filter_role !== 'all'): ?>
                        <input type="hidden" name="role" value="<?php echo htmlspecialchars($filter_role); ?>">
                    <?php endif; ?>
                    <?php if ($filter_status !== 'all'): ?>
                        <input type="hidden" name="status" value="<?php echo htmlspecialchars($filter_status); ?>">
                    <?php endif; ?>
                    <div class="header-search-wrap">
                        <svg class="header-search-icon" xmlns="http://www.w3.org/2000/svg" height="18px" viewBox="0 -960 960 960" width="18px" fill="currentColor"><path d="M784-120 532-372q-30 24-69 38t-83 14q-109 0-184.5-75.5T120-580q0-109 75.5-184.5T380-840q109 0 184.5 75.5T640-580q0 44-14 83t-38 69l252 252-56 56ZM380-400q75 0 127.5-52.5T560-580q0-75-52.5-127.5T380-760q-75 0-127.5 52.5T200-580q0 75 52.5 127.5T380-400Z"/></svg>
                        <input type="text" name="search" class="header-search-input" placeholder="Search users by name, username..."
                            value="<?php echo htmlspecialchars($search); ?>">
                        <?php if (!empty($search)): ?>
                            <a href="users.php<?php 
                                $params = [];
                                if ($filter_role !== 'all') $params['role'] = $filter_role;
                                if ($filter_status !== 'all') $params['status'] = $filter_status;
                                echo !empty($params) ? '?' . http_build_query($params) : '';
                            ?>" class="header-search-clear" title="Clear search">
                                <svg xmlns="http://www.w3.org/2000/svg" height="16px" viewBox="0 -960 960 960" width="16px" fill="currentColor"><path d="m256-200-56-56 224-224-224-224 56-56 224 224 224-224 56 56-224 224 224 224-56 56-224-224-224 224Z"/></svg>
                            </a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
            <h1 class="page-title">User Management</h1>
            <div class="header-right">
                <?php include 'includes/notif_bell.php'; ?>
                <div class="user-profile-section user-header-info">
                    <?php include 'includes/theme_toggle.php'; ?>
                    <div class="user-profile-details">
                        <span class="user-role <?php echo strtolower(str_replace(' ', '_', $Role)); ?>"><?php echo htmlspecialchars(str_replace('_', ' ', $Role)); ?></span>
                        <span class="user-name"><?php echo htmlspecialchars($First_Name . ' ' . (!empty($Last_Name) ? $Last_Name : ($_SESSION['Last_Name'] ?? ''))); ?></span>
                    </div>
                    <div class="user-avatar-circle <?php echo strtolower(str_replace(' ', '_', $Role)); ?>">
                        <i class="fas fa-user"></i>
                    </div>
                </div>
            </div>
        </div>

        <!-- Stats Grid -->
        <h2 class="section-title"><i class="fas fa-users-cog"></i> User Management Overview</h2>
        <div class="stats-grid">
            <div class="stat-box total">
                <div class="number"><?php echo $totalUsers; ?></div>
                <h3>Total Users</h3>
            </div>
            <div class="stat-box active">
                <div class="number"><?php echo $activeUsers; ?></div>
                <h3>Active Accounts</h3>
            </div>
            <div class="stat-box out">
                <div class="number"><?php echo $lockedUsers; ?></div>
                <h3>Locked</h3>
            </div>
            <div class="stat-box value admins">
                <div class="number"><?php echo $adminCount; ?></div>
                <h3>Admins/Owners</h3>
            </div>
        </div>

        <!-- User Accounts & Directory -->
        <h2 class="section-title"><i class="fas fa-user-shield"></i> User Accounts &amp; Directory</h2>

        <!-- User Controls Toolbar -->
        <div class="user-toolbar">
            <form method="GET" action="users.php" class="user-filter-controls">
                <?php if (!empty($search)): ?>
                    <input type="hidden" name="search" value="<?php echo htmlspecialchars($search); ?>">
                <?php endif; ?>
                <div class="user-filter-group">
                    <label for="filter-role">Filter Role</label>
                    <select id="filter-role" name="role" onchange="this.form.submit()">
                        <option value="all">All Roles</option>
                        <option value="ADMIN" <?php echo $filter_role == 'ADMIN' ? 'selected' : ''; ?>>ADMIN</option>
                        <option value="INVENTORY_STAFF" <?php echo $filter_role == 'INVENTORY_STAFF' ? 'selected' : ''; ?>>INVENTORY STAFF</option>
                        <option value="CASHIER" <?php echo $filter_role == 'CASHIER' ? 'selected' : ''; ?>>CASHIER</option>
                    </select>
                </div>
                <div class="user-filter-group">
                    <label for="filter-status">Status</label>
                    <select id="filter-status" name="status" onchange="this.form.submit()">
                        <option value="all">All Status</option>
                        <option value="ACTIVE" <?php echo $filter_status == 'ACTIVE' ? 'selected' : ''; ?>>ACTIVE</option>
                        <option value="DEACTIVATED" <?php echo $filter_status == 'DEACTIVATED' ? 'selected' : ''; ?>>DEACTIVATED</option>
                    </select>
                </div>
            </form>
            <div class="user-toolbar-actions">
                <button type="button" onclick="openAddModal()" class="btn-add-user">
                    <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M440-440H200v-80h240v-240h80v240h240v80H520v240h-80v-240Z"/></svg> Add User
                </button>
            </div>
        </div>

        <?php if ($successMsg): ?>
            <div class="alert alert-success"
                style="padding:12px 16px; margin-bottom:16px; border-radius:8px; background:rgba(39, 174, 96, 0.15); border:1px solid rgba(39, 174, 96, 0.4); color:#2ecc71; display:flex; align-items:center; gap:12px; font-weight:600;">
                <i class="fas fa-check-circle" style="font-size:1.3em;"></i>
                <div><?php echo $successMsg; ?></div>
            </div>
            <?php
        endif; ?>

        <?php if ($errorMsg): ?>
            <div class="alert alert-danger"
                style="padding:12px 16px; margin-bottom:16px; border-radius:8px; background:rgba(231, 76, 60, 0.15); border:1px solid rgba(231, 76, 60, 0.4); color:#e74c3c; display:flex; align-items:center; gap:12px; font-weight:600;">
                <i class="fas fa-exclamation-circle" style="font-size:1.3em;"></i>
                <div><?php echo $errorMsg; ?></div>
            </div>
            <?php
        endif; ?>

        <div class="card">
            <div style="overflow-x: auto;">
                <table class="user-table">
                    <thead>
                        <tr>
                            <th>Last Login</th>
                            <th>User / Email</th>
                            <th>Role</th>
                            <th>Attempts</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($users as $u): ?>
                            <tr>
                                <td style="font-size: 11px; color: var(--text-secondary); font-weight: 500;">
                                    <?php echo $u['Last_Login'] ? date('M d, Y • H:i', strtotime($u['Last_Login'])) : 'Never'; ?>
                                </td>
                                <td>
                                    <div style="display: flex; flex-direction: column; gap: 2px;">
                                        <span style="font-size: 13px; font-weight: 600; color: var(--text-primary);">
                                            <?php echo htmlspecialchars($u['First_Name'] . ' ' . $u['Last_Name']); ?>
                                            <?php if ($u['User_ID'] == $User_id): ?>
                                                <i class="fas fa-check-circle"
                                                    style="color:#c11b17; margin-left:3px; font-size:11px;"
                                                    title="YOU (Current User)"></i>
                                            <?php endif; ?>
                                        </span>
                                        <span
                                            style="font-size: 11px; color: var(--accent-primary, #c11b17); font-weight: 600;"><?php echo htmlspecialchars($u['Email']); ?></span>
                                        <span
                                            style="font-size: 10.5px; color: var(--text-secondary); opacity: 0.85;"><?php echo htmlspecialchars($u['Username']); ?></span>
                                    </div>
                                </td>
                                <td>
                                    <?php
                                    $roleBadgeClass = 'user-role-badge role-staff';
                                    if ($u['Role'] === 'ADMIN') {
                                        $roleBadgeClass = 'user-role-badge role-admin';
                                    } elseif ($u['Role'] === 'CASHIER') {
                                        $roleBadgeClass = 'user-role-badge role-cashier';
                                    }
                                    ?>
                                    <span
                                        class="<?php echo $roleBadgeClass; ?>"><?php echo htmlspecialchars($u['Role']); ?></span>
                                </td>
                                <td>
                                    <?php
                                    $lockUntilTs = !empty($u['Login_Locked_Until']) ? strtotime($u['Login_Locked_Until']) : 0;
                                    $isTempLock  = ($u['Login_Attempts'] <= 0 && $lockUntilTs > time());
                                    $isStaffLock = ($u['Login_Attempts'] <= 0 && !$isTempLock);
                                    ?>
                                    <?php if ($isTempLock): ?>
                                        <span style="color: #ef4444; font-weight: 700; font-size: 11px;" title="Locked until <?php echo date('M j, Y g:i A', $lockUntilTs); ?>">
                                            <i class="fas fa-lock"></i> Locked until <?php echo date('g:i A', $lockUntilTs); ?>
                                        </span>
                                    <?php elseif ($isStaffLock): ?>
                                        <span style="color: #ef4444; font-weight: 700; font-size: 11px;" title="Locked — an administrator must reset this account in User Management">
                                            <i class="fas fa-lock"></i> Locked
                                        </span>
                                    <?php else: ?>
                                        <span
                                            style="color: var(--text-primary); font-weight: 600; font-size: 12px;"><?php echo $u['Login_Attempts']; ?>/3</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($u['Status'] == 'ACTIVE'): ?>
                                        <span class="user-status-badge status-active"><i class="fas fa-circle"
                                                style="font-size:7px;"></i> Active</span>
                                    <?php else: ?>
                                        <span class="user-status-badge status-deactivated"><i class="fas fa-circle"
                                                style="font-size:7px;"></i> Deactivated</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="action-btns" style="display: flex; gap: 8px;">
                                        <button class="btn-action-edit" title="Edit User"
                                            onclick='openEditModal(<?php echo json_encode($u); ?>)'>
                                            <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M200-200h57l391-391-57-57-391 391v57Zm-80 80v-170l528-527q12-11 26.5-17t30.5-6q16 0 31 6t26 18l55 56q12 11 17.5 26t5.5 30q0 16-5.5 30.5T817-647L290-120H120Zm640-584-56-56 56 56Zm-141 85-28-29 57 57-29-28Z"/></svg>
                                        </button>

                                        <?php if ($u['Login_Attempts'] < 3): ?>
                                            <button class="btn-action-key" title="Reset Attempts"
                                                onclick="confirmResetAttempts(<?php echo $u['User_ID']; ?>, '<?php echo $u['Username']; ?>')">
                                                <i class="fas fa-key"></i>
                                            </button>
                                        <?php endif; ?>

                                        <?php if ($u['Status'] != 'ACTIVE' && $u['User_ID'] != $User_id): ?>
                                            <button class="btn-action-trash" title="Delete User"
                                                onclick="confirmDelete(<?php echo $u['User_ID']; ?>, '<?php echo $u['Username']; ?>')">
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

    <!-- HIDDEN FORMS FOR ACTIONS -->
    <form id="resetAttemptsForm" method="POST" style="display:none;">
        <input type="hidden" name="reset_attempts" value="1">
        <input type="hidden" name="user_id" id="reset_user_id">
    </form>

    <form id="forceChangeForm" method="POST" style="display:none;">
        <input type="hidden" name="force_password_change" value="1">
        <input type="hidden" name="user_id" id="force_user_id">
    </form>

    <!-- ADD USER MODAL -->
    <div id="addModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Add New User</h2>
                <span class="close" onclick="closeAddModal()">&times;</span>
            </div>
            <form id="addUserForm" method="POST">
                <input type="hidden" name="add_user" value="1">
                <div id="addModalError" class="modal-error"></div>
                <div id="addModalSuccess" class="modal-success"></div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Username *</label>
                        <input type="text" name="username" required placeholder="Enter username">
                    </div>
                    <div class="form-group">
                        <label>Email * (@gmail.com)</label>
                        <input type="email" name="email" required placeholder="example@gmail.com">
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>First Name *</label>
                        <input type="text" name="first_name" id="add_first_name" required>
                    </div>
                    <div class="form-group">
                        <label>Last Name *</label>
                        <input type="text" name="last_name" id="add_last_name" required>
                    </div>
                </div>

                <div class="form-group">
                    <label>Role *</label>
                    <select name="role" required>
                        <option value="" disabled selected>Select Role</option>
                        <option value="ADMIN">ADMIN</option>
                        <option value="INVENTORY_STAFF">INVENTORY STAFF</option>
                        <option value="CASHIER">CASHIER</option>
                    </select>
                </div>

                <p style="font-size: 0.85em; color: #888; margin-top: 10px;">
                    <i class="fas fa-info-circle"></i> A 6-digit password will be automatically generated and sent to
                    the user's email.
                </p>

                <button type="submit" class="btn btn-primary" style="width:100%; margin-top: 15px;">Create User</button>
            </form>
        </div>
    </div>

    <!-- EDIT USER MODAL -->
    <div id="editModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Edit User</h2>
                <span class="close" onclick="closeEditModal()">&times;</span>
            </div>
            <form id="editUserForm" method="POST">
                <input type="hidden" name="update_user" value="1">
                <input type="hidden" name="user_id" id="edit_user_id">
                <div id="editModalError" class="modal-error"></div>
                <div id="editModalSuccess" class="modal-success"></div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Username</label>
                        <input type="text" id="edit_username" disabled>
                    </div>
                    <div class="form-group">
                        <label>Email *</label>
                        <input type="email" name="email" id="edit_email" required>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>First Name *</label>
                        <input type="text" name="first_name" id="edit_first_name" required>
                    </div>
                    <div class="form-group">
                        <label>Last Name *</label>
                        <input type="text" name="last_name" id="edit_last_name" required>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Role *</label>
                        <select name="role" id="edit_role" required>
                            <option value="ADMIN">ADMIN</option>
                            <option value="INVENTORY_STAFF">INVENTORY STAFF</option>
                            <option value="CASHIER">CASHIER</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Status *</label>
                        <select name="status" id="edit_status" required>
                            <option value="ACTIVE">ACTIVE</option>
                            <option value="DEACTIVATED" id="edit_status_deactivated">DEACTIVATED</option>
                        </select>
                        <small id="edit_status_note"
                            style="display:none; color:#e67e22; margin-top:4px; font-size:0.8em;">
                            <i class="fas fa-exclamation-triangle"></i> Admin accounts cannot be deactivated.
                        </small>
                    </div>
                </div>

                <button type="submit" class="btn btn-primary" style="width:100%; margin-top: 10px;">Save Update</button>
            </form>
        </div>
    </div>

    <!-- DELETE FORM -->
    <form id="deleteForm" method="POST" style="display:none;">
        <input type="hidden" name="delete_user" value="1">
        <input type="hidden" name="user_id" id="delete_user_id">
    </form>

    <script>
        function openAddModal() {
            document.getElementById('addModal').style.display = 'block';
        }
        function closeAddModal() {
            document.getElementById('addModal').style.display = 'none';
            document.getElementById('addModalError').style.display = 'none';
            document.getElementById('addModalSuccess').style.display = 'none';
            document.getElementById('addUserForm').reset();
        }
        function openEditModal(user) {
            var uid = user.User_ID || user.User_id || user.user_id;
            document.getElementById('edit_user_id').value = uid;
            document.getElementById('edit_username').value = user.Username || '';
            document.getElementById('edit_email').value = user.Email || '';
            document.getElementById('edit_first_name').value = user.First_Name || '';
            document.getElementById('edit_last_name').value = user.Last_Name || '';
            document.getElementById('edit_role').value = user.Role || 'STAFF';
            document.getElementById('edit_status').value = user.Status || 'ACTIVE';

            // Apply admin restriction on open
            applyAdminStatusRestriction(user.Role);

            document.getElementById('editModal').style.display = 'block';
        }

        function applyAdminStatusRestriction(role) {
            const deactivatedOpt = document.getElementById('edit_status_deactivated');
            const statusNote = document.getElementById('edit_status_note');
            const statusSelect = document.getElementById('edit_status');

            if (role === 'ADMIN') {
                deactivatedOpt.disabled = true;
                statusNote.style.display = 'block';
                // Force back to ACTIVE if it was DEACTIVATED
                if (statusSelect.value === 'DEACTIVATED') {
                    statusSelect.value = 'ACTIVE';
                }
            } else {
                deactivatedOpt.disabled = false;
                statusNote.style.display = 'none';
            }
        }

        // Re-apply restriction whenever the role changes inside the modal
        document.getElementById('edit_role').addEventListener('change', function () {
            applyAdminStatusRestriction(this.value);
        });

        function closeEditModal() {
            document.getElementById('editModal').style.display = 'none';
            document.getElementById('editModalError').style.display = 'none';
            document.getElementById('editModalSuccess').style.display = 'none';
            document.getElementById('editUserForm').reset();
        }

        // AJAX Form Handling
        // AJAX Form Handling
        document.getElementById('addUserForm').onsubmit = function (e) {
            e.preventDefault();
            const formData = new FormData(this);
            const errorDiv = document.getElementById('addModalError');
            const successDiv = document.getElementById('addModalSuccess');

            fetch('users.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: formData
            })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        errorDiv.style.display = 'none';
                        successDiv.innerHTML = data.message;
                        successDiv.style.display = 'block';

                        // Clear form
                        document.getElementById('addUserForm').reset();

                        // Reload list after a short delay
                        setTimeout(() => {
                            location.reload();
                        }, 3000);
                    } else {
                        successDiv.style.display = 'none';
                        errorDiv.textContent = data.message;
                        errorDiv.style.display = 'block';
                    }
                })
                .catch(err => {
                    errorDiv.textContent = "An error occurred. Please try again.";
                    errorDiv.style.display = 'block';
                });
        };

        document.getElementById('editUserForm').onsubmit = function (e) {
            e.preventDefault();
            const formData = new FormData(this);
            const errorDiv = document.getElementById('editModalError');
            const successDiv = document.getElementById('editModalSuccess');

            fetch('users.php', {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                body: formData
            })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        errorDiv.style.display = 'none';
                        successDiv.innerHTML = data.message;
                        successDiv.style.display = 'block';

                        setTimeout(() => {
                            location.reload();
                        }, 2000);
                    } else {
                        successDiv.style.display = 'none';
                        errorDiv.textContent = data.message;
                        errorDiv.style.display = 'block';
                    }
                })
                .catch(err => {
                    errorDiv.textContent = "An error occurred. Please try again.";
                    errorDiv.style.display = 'block';
                });
        };
        function confirmResetAttempts(id, username) {
            if (confirm('Are you sure you want to reset login attempts for ' + username + ' to 3?')) {
                document.getElementById('reset_user_id').value = id;
                document.getElementById('resetAttemptsForm').submit();
            }
        }
        function confirmForceChange(id, username) {
            if (confirm('Are you sure you want to force ' + username + ' to change their password? This will generate a temporary password.')) {
                document.getElementById('force_user_id').value = id;
                document.getElementById('forceChangeForm').submit();
            }
        }
        function confirmDelete(id, username) {
            if (confirm('Are you sure you want to delete user: ' + username + '? This action cannot be undone.')) {
                document.getElementById('delete_user_id').value = id;
                document.getElementById('deleteForm').submit();
            }
        }
        window.onclick = function (event) {
            // Intentionally no-op: outside clicks do not close modals
        }
    </script>

</body>

</html>