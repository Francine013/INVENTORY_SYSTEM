<?php
session_start();
if (!isset($_SESSION['User_id'])) {
    header("Location: login.php");
    exit;
}

require_once "config.php";
require_once "includes/mailer_config.php";
$db = new Database();
$conn = $db->getConnection();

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
        $target_id = $_POST['user_id'];
        $stmt = $conn->prepare("UPDATE users SET Login_Attempts = 3 WHERE User_ID = ?");
        $stmt->execute([$target_id]);
        $successMsg = "Login attempts reset to 3.";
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
        $errorMsg = "Cannot delete user. They may have associated sales or records. Try deactivating instead.";
    } catch (Exception $e) {
        $errorMsg = $e->getMessage();
    }
}

// ========== FETCH STATS ==========
$totalUsers = $conn->query("SELECT COUNT(*) FROM users")->fetchColumn();
$activeUsers = $conn->query("SELECT COUNT(*) FROM users WHERE Status = 'ACTIVE'")->fetchColumn();
$lockedUsers = $conn->query("SELECT COUNT(*) FROM users WHERE Login_Attempts <= 0")->fetchColumn();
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
    <link rel="stylesheet" href="style.css">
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
            background: var(--bg-card) !important;
            color: var(--text-primary) !important;
            border: 1px solid var(--border-color) !important;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.4) !important;
            width: 500px;
            max-width: 90%;
            margin: 3% auto !important;
            /* Standard margin */
            border-radius: 12px !important;
        }

        .modal-header {
            border-bottom: 1px solid var(--border-color) !important;
            padding: 20px !important;
        }

        .modal-header h2 {
            color: var(--text-primary) !important;
            margin: 0;
        }

        .modal-body,
        .modal-content form {
            padding: 20px !important;
        }

        .modal-body label,
        .form-group label {
            color: var(--text-primary) !important;
            margin-bottom: 8px;
            display: block;
        }

        .modal-content input,
        .modal-content textarea {
            background: var(--bg-card) !important;
            border: 1px solid var(--border-color) !important;
            color: var(--text-primary) !important;
            padding: 12px;
            border-radius: 8px;
            width: 100%;
            box-sizing: border-box;
        }

        .modal-content select {
            background: var(--bg-card) !important;
            border: 1px solid var(--border-color) !important;
            color: var(--text-primary) !important;
            padding: 10px 12px;
            border-radius: 8px;
            width: 100%;
            box-sizing: border-box;
            height: 44px;
            line-height: 1.5;
            appearance: auto;
            -webkit-appearance: auto;
            overflow: visible;
        }

        .modal-content input:focus,
        .modal-content select:focus {
            border-color: var(--accent-primary) !important;
            outline: none;
        }

        .modal-content input::placeholder {
            color: var(--text-secondary) !important;
        }

        #addModal .close,
        #editModal .close {
            color: var(--text-primary) !important;
            font-size: 28px;
        }

        .modal-content .btn-primary {
            background: var(--accent-primary) !important;
            color: #ffffff !important;
            font-weight: 700 !important;
            border: none !important;
            padding: 14px !important;
            border-radius: 8px !important;
            transition: all 0.3s ease;
        }

        .modal-content .btn-primary:hover {
            background: var(--accent-hover) !important;
            transform: translateY(-2px);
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
        html, body {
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
        .main-content > .card {
            flex: 1;
            min-height: 0;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }
        .main-content > .card > div[style*="overflow-x"] {
            flex: 1;
            min-height: 0;
            overflow: auto !important;
        }
        .main-content > .card table thead th {
            position: sticky;
            top: 0;
            z-index: 10;
            background: var(--bg-card);
        }
    </style>
</head>

<body>

    <?php include 'includes/sidebar.php'; ?>

    <div class="main-content">
        <div class="page-header">
            <p class="date"><?php echo date('l, F j, Y'); ?></p>
            <h1 class="page-title">User Management</h1>
            <div class="user-header-info">
                <?php include 'includes/notif_bell.php'; ?>
                <span
                    class="user-name"><?php echo htmlspecialchars($First_Name . ' ' . ($_SESSION['Last_Name'] ?? '')); ?></span>
                <span class="role-badge <?php echo strtolower($Role); ?>"><?php echo $Role; ?></span>
            </div>
        </div>

        <!-- Stats Grid -->
        <div class="stats-grid">
            <div class="stat-box total">
                <h3>Total Users</h3>
                <div class="number"><?php echo $totalUsers; ?></div>
            </div>
            <div class="stat-box active">
                <h3>Active Accounts</h3>
                <div class="number"><?php echo $activeUsers; ?></div>
            </div>
            <div class="stat-box out">
                <h3>Locked</h3>
                <div class="number"><?php echo $lockedUsers; ?></div>
            </div>
            <div class="stat-box value">
                <h3>Admins/Owners</h3>
                <div class="number"><?php echo $adminCount; ?></div>
            </div>
        </div>

        <!-- Search & Filter Form -->
        <form method="GET" action="users.php">
            <div class="filters">
                <div class="filter-group">
                    <label>Search Users</label>
                    <input type="text" name="search" placeholder="Name, username, email..."
                        value="<?php echo htmlspecialchars($search); ?>">
                </div>
                <div class="filter-group">
                    <label>Filter Role</label>
                    <select name="role" onchange="this.form.submit()">
                        <option value="all">All Roles</option>
                        <option value="ADMIN" <?php echo $filter_role == 'ADMIN' ? 'selected' : ''; ?>>ADMIN</option>
                        <option value="INVENTORY_STAFF" <?php echo $filter_role == 'INVENTORY_STAFF' ? 'selected' : ''; ?>>INVENTORY STAFF</option>
                        <option value="CASHIER" <?php echo $filter_role == 'CASHIER' ? 'selected' : ''; ?>>CASHIER
                        </option>
                    </select>
                </div>
                <div class="filter-group">
                    <label>Status</label>
                    <select name="status" onchange="this.form.submit()">
                        <option value="all">All Status</option>
                        <option value="ACTIVE" <?php echo $filter_status == 'ACTIVE' ? 'selected' : ''; ?>>ACTIVE</option>
                        <option value="DEACTIVATED" <?php echo $filter_status == 'DEACTIVATED' ? 'selected' : ''; ?>>DEACTIVATED
                        </option>
                    </select>
                </div>
                <div class="filter-group" style="display: flex; align-items: flex-end;">
                    <button type="button" onclick="openAddModal()" class="btn btn-primary" style="height: 42px;">
                        <i class="fas fa-plus-circle"></i> Add User
                    </button>
                </div>
            </div>
        </form>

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
                <table>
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
                                <td style="font-size: 0.85em; color: var(--text-secondary);">
                                    <?php echo $u['Last_Login'] ? date('M d, H:i', strtotime($u['Last_Login'])) : 'Never'; ?>
                                </td>
                                <td>
                                    <div style="display: flex; flex-direction: column;">
                                        <span style="font-weight: 600; color: var(--text-primary);">
                                            <?php echo htmlspecialchars($u['First_Name'] . ' ' . $u['Last_Name']); ?>
                                            <?php if ($u['User_ID'] == $User_id)
                                                echo '<i class="fas fa-circle-user" style="color:#3498db; margin-left:3px;" title="YOU"></i>'; ?>
                                        </span>
                                        <span
                                            style="font-size: 0.8em; color: #3498db;"><?php echo htmlspecialchars($u['Email']); ?></span>
                                        <span
                                            style="font-size: 0.75em; color: var(--text-secondary);"><?php echo htmlspecialchars($u['Username']); ?></span>
                                    </div>
                                </td>
                                <td>
                                    <?php
                                     $roleClass = '';
                                     switch ($u['Role']) {
                                         case 'ADMIN':
                                             $roleClass = 'stock-badge stock-good';
                                             break;
                                         default:
                                             $roleClass = 'stock-badge';
                                     }
                                     ?>
                                    <span class="<?php echo $roleClass; ?>"><?php echo $u['Role']; ?></span>
                                </td>
                                <td>
                                    <?php if ($u['Login_Attempts'] <= 0): ?>
                                        <span style="color: #e74c3c; font-weight: 700;"><i class="fas fa-lock"></i> Locked</span>
                                    <?php else: ?>
                                        <span style="color: var(--text-primary); font-weight: 600;"><?php echo $u['Login_Attempts']; ?>/3</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($u['Status'] == 'ACTIVE'): ?>
                                        <span class="status-badge status-completed">Active</span>
                                        <?php
                                    else: ?>
                                        <span class="status-badge status-deactivated">Deactivated</span>
                                        <?php
                                    endif; ?>
                                </td>
                                <td>
                                    <div class="action-btns">
                                        <button class="btn btn-sm btn-info" title="Edit User"
                                            onclick='openEditModal(<?php echo json_encode($u); ?>)'>
                                            <i class="fas fa-edit"></i>
                                        </button>

                                        <?php if ($u['Login_Attempts'] < 3): ?>
                                            <button class="btn btn-sm" style="background:#f1c40f; color:white;"
                                                title="Reset Attempts"
                                                onclick="confirmResetAttempts(<?php echo $u['User_ID']; ?>, '<?php echo $u['Username']; ?>')">
                                                <i class="fas fa-key"></i>
                                            </button>
                                            <?php
                                        endif; ?>

                                        <?php if ($u['Status'] != 'ACTIVE' && $u['User_ID'] != $User_id): ?>
                                            <button class="btn btn-sm btn-danger" title="Delete User"
                                                onclick="confirmDelete(<?php echo $u['User_ID']; ?>, '<?php echo $u['Username']; ?>')">
                                                <i class="fas fa-trash"></i>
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
                        <small id="edit_status_note" style="display:none; color:#e67e22; margin-top:4px; font-size:0.8em;">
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
            const statusNote    = document.getElementById('edit_status_note');
            const statusSelect  = document.getElementById('edit_status');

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
            if (event.target.className === 'modal') {
                event.target.style.display = "none";
            }
        }
    </script>

</body>

</html>