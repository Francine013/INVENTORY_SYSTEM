<?php
session_start(); // must be at very top
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once "config.php";
require_once "user.php";
require_once "includes/mailer_config.php";

$error = '';
$resetError = '';
$changePassError = '';
$showChangePassModal = false;
$success = $_SESSION['successMsg'] ?? '';
unset($_SESSION['successMsg']);
$authModalMessage = trim($_GET['auth_message'] ?? '');
if ($authModalMessage === '') {
    $authModalMessage = $_SESSION['auth_modal_message'] ?? '';
}
if (!empty($authModalMessage)) {
    unset($_SESSION['auth_modal_message']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $db = new Database();
    $conn = $db->getConnection();
    $user = new User($conn);

    // --- CASE 1: LOGIN ---
    if (isset($_POST['login'])) {
        $Username = trim($_POST['Username'] ?? '');
        $Password = trim($_POST['Password'] ?? '');

        if (!$Username || !$Password) {
            $error = "Username and Password are required!";
        } else {
            $user->Username = $Username;
            if ($user->userNameExists()) {
                // 1. Check if account is locked
                if ($user->Login_Attempts <= 0) {
                    $error = "Account is locked due to 3 failed attempts. Please contact Admin.";
                }
                // 2. Check if account is inactive
                else if ($user->Status != 'ACTIVE') {
                    $error = "Account is deactivated. Please contact Admin.";
                }
                // 3. Verify Password
                else if ($user->verifyPassword($Password)) {
                    $user->recordLastLogin(); // Resets attempts to 3 and updates Last_Login

                    $_SESSION['User_id'] = $user->User_id;
                    $_SESSION['Username'] = $user->Username;
                    $_SESSION['Role'] = $user->Role;
                    $_SESSION['First_Name'] = $user->First_Name;
                    $_SESSION['Last_Name'] = $user->Last_Name;

                    // 4. Check if password change is required
                    if ($user->Changed_Password == 1) {
                        $showChangePassModal = true;
                        $_SESSION['pending_user_id'] = $user->User_id;
                    } else {
                        require_once "includes/notif_triggers.php";
                        recordLoginNotification($conn, $user->User_id, $user->Role);
                        $conn->prepare("INSERT INTO system_audit_logs (User_ID, Action, Description) VALUES (?, 'LOGIN', 'User logged in successfully.')")->execute([$user->User_id]);
                        header("Location: dashboard.php");
                        exit;
                    }
                } else {
                    $user->recordFailedAttempt();
                    $remaining = $user->Login_Attempts - 1;
                    $error = "Wrong password! Attempts remaining: " . max(0, $remaining);
                }
            } else {
                $error = "Username not found!";
            }
        }
    }

    // --- CASE 2: FORGOT PASSWORD (EMAIL CHECK) ---
    if (isset($_POST['forgot_password'])) {
        $email = trim($_POST['Email'] ?? '');
        if ($user->emailExists($email)) {
            // Generate a 6-digit code
            $code = str_pad(rand(0, 999999), 6, '0', STR_PAD_LEFT);
            $stmt = $conn->prepare("UPDATE users SET Reset_Code = ? WHERE User_ID = ?");
            $stmt->execute([$code, $user->User_id]);

            $sent = sendResetCode($user->Email, $user->First_Name, $code);
            if ($sent) {
                $success = "A reset code has been sent to your email (<b>" . htmlspecialchars($user->Email) . "</b>).";
            } else {
                $error = "Failed to send email. Ensure your SMTP settings in <code>includes/config_mail.php</code> are correct.";
            }
        } else {
            $error = "Email not found in our records.";
        }
    }

    // --- CASE 3: RESET PASSWORD (CODE + NEW PASS) ---
    // --- CASE 3: RESET PASSWORD (CODE + NEW PASS) ---
    if (isset($_POST['reset_password'])) {
        $email = trim($_POST['Email'] ?? '');
        $code = trim($_POST['Code'] ?? '');
        $new_pass = $_POST['NewPassword'] ?? '';
        $confirm_pass = $_POST['ConfirmPassword'] ?? '';

        if (empty($new_pass)) {
            $resetError = "Please enter a new password.";
        } else if ($new_pass !== $confirm_pass) {
            $resetError = "Passwords do not match.";
        } else if (!$user->emailExists($email)) {
            $resetError = "Email not found in our records.";
        } else if (empty($code) || trim($user->Reset_Code) !== trim($code)) {
            // ← MALI ang code = error  (!== hindi ===)
            $resetError = "Invalid or incorrect reset code. Please try again.";
        } else {
            // ✅ TAMA ang code = i-reset
            $hash = password_hash($new_pass, PASSWORD_DEFAULT);
            $stmt = $conn->prepare("UPDATE users SET Password_Hash = ?, Reset_Code = NULL, Login_Attempts = 3 WHERE User_ID = ?");
            $stmt->execute([$hash, $user->User_id]);
            $_SESSION['successMsg'] = "Password reset successfully! You can now login.";
            header("Location: login.php");
            exit;
        }
    }

    // --- CASE 4: CHG PASS REQUIRED ---
    if (isset($_POST['change_password'])) {
        $user_id = $_SESSION['pending_user_id'] ?? null;
        $current_pass = $_POST['current_password'] ?? '';
        $new_pass = $_POST['new_password'] ?? '';
        $confirm_pass = $_POST['confirm_password'] ?? '';

        if (!$user_id) {
            $error = "Session expired. Please login again.";
        } else {
            // Fetch current user data for password verification
            $db = new Database();
            $conn = $db->getConnection();
            $stmt = $conn->prepare("SELECT * FROM users WHERE User_ID = ?");
            $stmt->execute([$user_id]);
            $userData = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$userData) {
                $error = "User not found.";
            } else if (!password_verify($current_pass, $userData['Password_Hash'])) {
                $changePassError = "The current password you entered is incorrect.";
                $showChangePassModal = true;
            } else if (strlen($new_pass) < 6) {
                $changePassError = "New password must be at least 6 characters long.";
                $showChangePassModal = true;
            } else if ($new_pass !== $confirm_pass) {
                $changePassError = "New password and confirmation do not match.";
                $showChangePassModal = true;
            } else if ($current_pass === $new_pass) {
                $changePassError = "New password must be different from the current one.";
                $showChangePassModal = true;
            } else {
                $new_hash = password_hash($new_pass, PASSWORD_DEFAULT);
                $stmt = $conn->prepare("UPDATE users SET Password_Hash = ?, Changed_Password = 0, Login_Attempts = 3 WHERE User_ID = ?");
                if ($stmt->execute([$new_hash, $user_id])) {
                    // Log them in fully
                    $_SESSION['User_id'] = $userData['User_ID'];
                    $_SESSION['Username'] = $userData['Username'];
                    $_SESSION['Role'] = $userData['Role'];
                    $_SESSION['First_Name'] = $userData['First_Name'];
                    $_SESSION['Last_Name'] = $userData['Last_Name'];
                    unset($_SESSION['pending_user_id']);

                    $success = "Password updated successfully! Welcome, " . htmlspecialchars($userData['First_Name']) . ".";
                    require_once "includes/notif_triggers.php";
                    recordLoginNotification($conn, $userData['User_ID'], $userData['Role']);
                    $conn->prepare("INSERT INTO system_audit_logs (User_ID, Action, Description) VALUES (?, 'LOGIN', 'User logged in successfully.')")->execute([$userData['User_ID']]);
                    header("refresh:2;url=dashboard.php");
                } else {
                    $changePassError = "Something went wrong. Please try again.";
                    $showChangePassModal = true;
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Login - Inventory System</title>
    <link rel="stylesheet" href="style.css">
    <style>
        .login-page {
            background-color: #080304 !important;
            background-image:
                radial-gradient(circle at 90% 10%, rgba(90, 20, 20, 0.45) 0%, transparent 55%),
                radial-gradient(circle at 10% 90%, rgba(55, 55, 55, 0.35) 0%, transparent 50%),
                radial-gradient(circle at 50% 50%, rgba(35, 35, 35, 0.65) 0%, transparent 100%) !important;
            background-repeat: no-repeat;
            background-size: cover;
            background-position: center;
            background-attachment: fixed;
            min-height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 20px;
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif !important;
            color: #ffffff !important;
        }
        .login-page .login-container {
            background: rgba(255, 255, 255, 0.04) !important;
            backdrop-filter: blur(8px);
            -webkit-backdrop-filter: blur(8px);
            border: 1px solid rgba(255, 255, 255, 0.1) !important;
            box-shadow: 0 12px 32px 0 rgba(0, 0, 0, 0.6) !important;
            border-radius: 20px !important;
            overflow: hidden;
            width: 700px;
            max-width: 95%;
            height: auto;
            min-height: 450px;
            display: flex;
            gap: 0;
        }
        .login-page .login-box {
            background: transparent !important;
            border-radius: 0 20px 20px 0 !important;
            color: #ffffff !important;
        }
        .login-page .login-header h2 {
            color: #ffffff !important;
            font-size: 24px !important;
            font-weight: 700 !important;
        }
        .login-page .login-header p {
            color: #DADBDD !important;
            font-size: 0.9rem !important;
        }
        .login-page .form-group label {
            display: block;
        margin: 0 0 6px 0;
            color: #DADBDD !important;
            font-size: 0.875rem !important;
            font-weight: 500 !important;
        }
        .login-page .form-group input {
            width: 100% !important;
            display: block;
            margin: 0 auto;
            padding: 10px 15px !important;
            background: transparent !important;
            backdrop-filter: blur(8px);
            -webkit-backdrop-filter: blur(8px);
             border: 1px solid #CFCFCF !important;
            border-radius: 20px !important;
            color: #ffffff !important;
            font-size: 0.95rem !important;
            outline: none !important;
            transition: all 0.2s ease !important;
        }
        .login-page .form-group input:focus {
            box-shadow: 0 0 0 2px rgba(193, 27, 23, 0.25) !important;
        }
        .login-page .login-btn {
            width: 200px !important;
            margin: 0 auto;
            display: block;
            border-radius: 20px !important;
            background: linear-gradient(135deg, #c11b17 0%, #8b0000 100%) !important;
            color: #ffffff !important;
            border: none !important;
            font-weight: 700 !important;
            box-shadow: 0 2px 8px rgba(193, 27, 23, 0.25) !important;
            transition: all 0.25s ease !important;
            cursor: pointer !important;
        }
        .login-page .login-btn:hover {
            transform: translateY(-1px) !important;
            box-shadow: 0 4px 14px rgba(193, 27, 23, 0.35) !important;
            background: linear-gradient(135deg, #d42020 0%, #a01010 100%) !important;
        }
        .login-page a {
            color: #DADBDD !important;
            transition: color 0.2s ease !important;
        }
        .login-page a:hover {
            color: #ffffff !important;
            text-decoration: underline !important;
        }
        .login-page .password-toggle {
            color: rgba(255, 255, 255, 0.6) !important;
        }
        .login-page .modal-content {
            background: rgba(20, 20, 20, 0.85) !important;
            backdrop-filter: blur(20px) !important;
            -webkit-backdrop-filter: blur(20px) !important;
            border: 1px solid rgba(255, 255, 255, 0.1) !important;
            box-shadow: 0 20px 60px rgba(0, 0, 0, 0.75) !important;
            border-radius: 20px !important;
            color: #ffffff !important;
        }
        .login-page .modal-header {
            border-bottom: 1px solid rgba(255, 255, 255, 0.1) !important;
            background: transparent !important;
            padding: 20px 25px !important;
            border-radius: 20px 20px 0 0 !important;
        }
        .login-page .modal-header h2 {
            color: #ffffff !important;
            font-weight: 700 !important;
            font-size: 22px !important;
        }
        .login-page .modal-header .close {
            color: rgba(255, 255, 255, 0.6) !important;
            font-size: 24px !important;
            opacity: 1 !important;
        }
        .login-page .modal-header .close:hover {
            color: #ffffff !important;
            opacity: 1 !important;
        }
        .login-page .modal-body {
            background: transparent !important;
            padding: 25px !important;
            border-radius: 0 0 20px 20px !important;
        }
        .login-page .modal-body p {
            color: #DADBDD !important;
            font-size: 0.9em !important;
            line-height: 1.5 !important;
        }
        .login-page .modal-body label {
            color: #ffffff !important;
            font-weight: 600 !important;
            font-size: 14px !important;
        }
        .login-page .modal-body input {
            width: 100% !important;
            padding: 12px 15px !important;
            border: 1px solid rgba(255, 255, 255, 0.2) !important;
            border-radius: 20px !important;
            background: transparent !important;
            color: #ffffff !important;
            outline: none !important;
            font-size: 14px !important;
        }
        .login-page .modal-body input:focus {
            border-color: #c11b17 !important;
            box-shadow: 0 0 0 2px rgba(193, 27, 23, 0.25) !important;
        }
        .login-page .modal-body input::placeholder {
            color: rgba(255, 255, 255, 0.4) !important;
        }
        .login-page .modal-body input[readonly] {
            background: rgba(255, 255, 255, 0.05) !important;
            border-color: rgba(255, 255, 255, 0.1) !important;
            color: rgba(255, 255, 255, 0.5) !important;
            cursor: not-allowed !important;
        }
        .login-page .modal-body hr {
            border: 0 !important;
            border-top: 1px solid rgba(255, 255, 255, 0.1) !important;
            margin: 20px 0 !important;
        }
           .store-navbar {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            z-index: 1000;
            background: transparent !important;
            border-bottom: none !important;
            box-shadow: none !important;
            padding: 15px 0;
            font-family: 'Plus Jakarta Sans', sans-serif !important;
        }
        .store-navbar .container {
            display: flex;
            justify-content: space-between;
            align-items: center;
            width: 100%;
            max-width: 1200px;
            margin: 0 auto;
            padding: 0 20px;
            box-sizing: border-box;
        }
        .store-navbar .header-brand a {
            display: flex;
            align-items: center;
            gap: 12px;
            text-decoration: none;
        }
        .store-navbar .header-logo {
            height: 24px;
            filter: brightness(1.5);
        }
        .store-navbar .header-name {
            color: #ffffff !important;
            font-weight: 800;
            text-transform: uppercase;
            font-size: 0.82rem;
            letter-spacing: 0.5px;
        }
        .store-navbar .header-nav {
            display: flex;
            gap: 40px;
            align-items: center;
        }
        .store-navbar .header-nav span {
            color: #ffffff !important;
            font-size: 0.85rem;
            text-transform: uppercase;
            letter-spacing: 1px;
            font-weight: 800;
            font-family: 'Inter', sans-serif !important;
        }
        .store-navbar .header-actions a {
            color: #ffffff !important;
            text-decoration: none;
            font-weight: 700;
            font-size: 0.82rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            transition: opacity 0.2s ease;
        }
        .store-navbar .header-actions a:hover {
            opacity: 0.8;
            text-decoration: none !important;
        }
        .login-page .forgot-password-link:hover {
            color: #ffffff !important;
            border-bottom-color: #ffffff !important;
        }

    .login-container .login-image {
    flex: 0 0 280px;
    height: 100%;
    min-height: 400px;
    background-color: #fff;
     background: url('IMAGES/koslogo.png') center/80% no-repeat !important;
    background-size: 220px auto;
    background-repeat: no-repeat;
    background-position: center;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 15px 0 0 15px;
    overflow: hidden;
}

    </style>
</head>

<body>
    <div class="login-page">
        <header class="store-navbar">
            <div class="container store-header-inner">
                <div class="header-brand">
                    <a href="/INVENTORY_SYSTEM/store/index.php">
                        <img src="IMAGES/koslogo.png" alt="KOS" class="header-logo">
                        <span class="header-name">Kicks on the South</span>
                    </a>
                </div>

                <nav class="header-nav">
                    <span>Manage Inventory</span>
                    <span>Track Stock Levels</span>
                    <span>Monitor Operations</span>
                </nav>

                <div class="header-actions">
                    <a href="/INVENTORY_SYSTEM/store/index.php"><i class="fas fa-shopping-bag" style="margin-right: 5px;"></i> ‎ </a>
                </div>
            </div>
        </header>

        <div class="login-container">
            <div class="login-image">
                <img src="IMAGES/koslogo.jpg">
            </div>

            <div class="login-box" style="position: relative;">
                <div class="login-header" style="margin-bottom: 0px; text-align: center;">
                    <h2 style="margin-bottom: 0px; font-size: 24px;">Welcome Back!</h2>
                    <p style="color: #666; font-size: 0.75em; margin-bottom: 10px;">Please login to continue</p>
                </div>

                <?php if (!empty($error)): ?>
                    <div
                        style="color: #6d1b1b; font-size: 0.8em; background: #fee2e2; padding: 6px 10px; border-radius: 4px; margin-bottom: 10px; border-left: 3px solid #e74c3c;">
                        <?= htmlspecialchars($error) ?>
                    </div>
                <?php endif; ?>

                <?php if (!empty($success)): ?>
                    <div
                        style="color: #064e3b; font-size: 0.8em; background: #d1fae5; padding: 6px 10px; border-radius: 4px; margin-bottom: 10px; border-left: 3px solid #27ae60;">
                        <?= htmlspecialchars($success) ?>
                    </div>
                <?php endif; ?>

                <form method="POST" action="login.php" class="login-form" style="gap: 10px;">
                    <input type="hidden" name="login" value="1">
                    <div class="form-group" style="gap: 2px;">
                        <label for="Username" style="font-size: 13px;">Username</label>
                        <input type="text" name="Username" id="Username" required style="padding: 10px;">
                    </div>
                    <div class="form-group password-container" style="gap: 2px;">
                        <label for="Password" style="font-size: 13px;">Password</label>
                        <div style="position: relative;">
                            <input type="password" name="Password" id="Password" required
                                style="padding: 10px; padding-right: 45px;">
                            <span class="password-toggle" onclick="togglePassword()"
                                style="position: absolute; right: 8px; top: 50%; transform: translateY(-50%); cursor: pointer; color: rgba(0,0,0,0.3);">
                                <svg id="eye-icon" xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="none"
                                    stroke="currentColor" stroke-width="2">
                                    <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                                    <circle cx="12" cy="12" r="3"></circle>
                                </svg>
                            </span>
                        </div>
                    </div>
                    <button type="submit" class="login-btn"
                        style="margin-top: 10px; width: 100%; padding: 10px;">Login</button>
                    <div style="text-align: center; margin-top: 15px;">
                        <a href="#" onclick="showForgotModal(); return false;" class="forgot-password-link"
                            style="font-size: 0.8rem; color: #DADBDD; text-decoration: none; font-weight: 400; border-bottom: 1px solid rgba(255, 255, 255, 0.4); padding-bottom: 2px; transition: all 0.2s ease;">Forgot Password?</a>
                    </div>
                </form>
            </div>
        </div>

        <!-- Forgot Password Modal -->
        <div id="forgotModal" class="modal">
            <div class="modal-content"
                style="max-width: 420px; background: #ffffff; border: none; box-shadow: 0 20px 60px rgba(0,0,0,0.15); border-radius: 12px;">
                <div class="modal-header"
                    style="border-bottom: 1px solid #f0f0f0; background: #ffffff; padding: 20px 25px; border-radius: 12px 12px 0 0;">
                    <h2 id="modalTitle" style="color: #333333; font-weight: 700; margin: 0; font-size: 22px;">Forgot
                        Password</h2>
                    <span class="close" onclick="hideForgotModal()"
                        style="color: #999999; font-size: 24px;">&times;</span>
                </div>

                <div class="modal-body" style="padding: 25px; background: #ffffff; border-radius: 0 0 12px 12px;">
                    <?php if (!empty($resetError)): ?>
                        <div id="modalError"
                            style="color: #6d1b1b; font-size: 0.85em; font-weight: 700; margin-bottom: 15px; padding: 12px; background: #fee2e2; border-radius: 6px; border-left: 5px solid #e74c3c; box-shadow: 0 2px 4px rgba(0,0,0,0.05);">
                            <i class="fas fa-exclamation-circle" style="margin-right: 8px;"></i>
                            <?= htmlspecialchars($resetError) ?>
                        </div>
                    <?php endif; ?>

                    <!-- Step 1: Enter Email -->
                    <form id="forgotStep1" method="POST" action="login.php">
                        <input type="hidden" name="forgot_password" value="1">
                        <p style="font-size:0.9em; color: #666666; margin-bottom:15px; line-height: 1.5;">Enter your
                            registered email to receive a reset code.</p>
                        <div class="form-group" style="margin-bottom: 20px;">
                            <label
                                style="color: #333333; font-weight: 600; font-size: 14px; display:block; margin-bottom:8px;">Email
                                Address</label>
                            <input type="email" name="Email" required placeholder="example@gmail.com"
                                style="width:100%; padding:12px; border:1px solid #dddddd; border-radius:8px; background: #fdfdfd; color: #333333; outline: none; font-size: 14px;">
                        </div>
                        <button type="submit" class="login-btn" style="width:100%; padding: 12px; font-size: 15px;">
                            <i class="fas fa-paper-plane" style="margin-right:8px;"></i> Send Reset Code
                        </button>
                    </form>

                    <!-- Step 2: Enter Code & New Pass -->
                    <form id="forgotStep2" method="POST" action="login.php" style="display:none;"
                        onsubmit="return validatePasswordUpdate('forgotStep2', 'forgotLocalError')">
                        <input type="hidden" name="reset_password" value="1">
                        <div id="forgotLocalError"
                            style="display:none; color: #6d1b1b; font-size: 0.85em; font-weight: 700; margin-bottom: 15px; padding: 12px; background: #fee2e2; border-radius: 6px; border-left: 5px solid #e74c3c;">
                        </div>
                        <div class="form-group" style="margin-bottom:15px;">
                            <label
                                style="color: #333333; font-weight: 600; font-size: 14px; display:block; margin-bottom:8px;">Email
                                Address</label>
                            <input type="email" name="Email" id="confirmEmail" readonly
                                style="width:100%; padding:12px; background: #f5f5f5; border: 1px solid #eeeeee; border-radius:8px; color: #777777; outline: none; cursor: not-allowed;">
                        </div>
                        <div class="form-group" style="margin-bottom:15px;">
                            <label
                                style="color: #333333; font-weight: 600; font-size: 14px; display:block; margin-bottom:8px;">Reset
                                Code</label>
                            <input type="text" name="Code" required placeholder="6-digit code"
                                style="width:100%; padding:12px; border:1px solid #dddddd; border-radius:8px; background: #fdfdfd; color: #333333; outline: none;">
                        </div>
                        <div class="form-group" style="margin-bottom:15px;">
                            <label
                                style="color: #333333; font-weight: 600; font-size: 14px; display:block; margin-bottom:8px;">New
                                Password</label>
                            <input type="password" name="NewPassword" id="ResetNewPassword" required
                                style="width:100%; padding:12px; border:1px solid #dddddd; border-radius:8px; background: #fdfdfd; color: #333333; outline: none;">
                        </div>
                        <div class="form-group" style="margin-bottom:15px;">
                            <label
                                style="color: #333333; font-weight: 600; font-size: 14px; display:block; margin-bottom:8px;">Confirm
                                Password</label>
                            <input type="password" name="ConfirmPassword" required
                                style="width:100%; padding:12px; border:1px solid #dddddd; border-radius:8px; background: #fdfdfd; color: #333333; outline: none;">
                        </div>
                        <button type="submit" class="login-btn" style="width:100%; padding: 12px; font-size: 15px;">
                            <i class="fas fa-lock" style="margin-right:8px;"></i> Update Password
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <!-- Change Password Required Modal -->
        <div id="changePassModal" class="modal">
            <div class="modal-content"
                style="max-width: 420px; background: #ffffff; border: none; box-shadow: 0 20px 60px rgba(0,0,0,0.15); border-radius: 12px;">
                <div class="modal-header"
                    style="border-bottom: 1px solid #f0f0f0; background: #ffffff; padding: 20px 25px; border-radius: 12px 12px 0 0;">
                    <h2 style="color: #333333; font-weight: 700; margin: 0; font-size: 20px;">
                        <i class="fas fa-key" style="color: #f39c12; margin-right: 10px;"></i>Password Update Required
                    </h2>
                </div>
                <div class="modal-body" style="padding: 25px;">
                    <?php if (!empty($changePassError)): ?>
                        <div id="changePassError"
                            style="color: #6d1b1b; font-size: 0.85em; font-weight: 700; margin-bottom: 15px; padding: 12px; background: #fee2e2; border-radius: 6px; border-left: 5px solid #e74c3c;">
                            <?= htmlspecialchars($changePassError) ?>
                        </div>
                    <?php endif; ?>
                    <div id="changePassLocalError"
                        style="display:none; color: #6d1b1b; font-size: 0.85em; font-weight: 700; margin-bottom: 15px; padding: 12px; background: #fee2e2; border-radius: 6px; border-left: 5px solid #e74c3c;">
                    </div>

                    <form id="changePassForm" method="POST" action="login.php"
                        onsubmit="return validatePasswordUpdate('changePassForm', 'changePassLocalError')">
                        <input type="hidden" name="change_password" value="1">
                        <p style="font-size:0.9em; color: #666666; margin-bottom:20px; line-height: 1.5;">Your account
                            requires a password update for security reasons. Please enter a new password (min 6
                            characters).</p>

                        <div class="form-group" style="margin-bottom:15px;">
                            <label
                                style="color: #333333; font-weight: 600; font-size: 14px; display:block; margin-bottom:8px;">Current
                                Password</label>
                            <input type="password" name="current_password" required placeholder="Enter current password"
                                style="width:100%; padding:12px; border:1px solid #dddddd; border-radius:8px; background: #fdfdfd; color: #333333; outline: none;">
                        </div>
                        <hr style="margin: 20px 0; border: 0; border-top: 1px solid #eee;">
                        <div class="form-group" style="margin-bottom:15px;">
                            <label
                                style="color: #333333; font-weight: 600; font-size: 14px; display:block; margin-bottom:8px;">New
                                Password</label>
                            <input type="password" name="new_password" required placeholder="At least 6 characters"
                                style="width:100%; padding:12px; border:1px solid #dddddd; border-radius:8px; background: #fdfdfd; color: #333333; outline: none;">
                        </div>
                        <div class="form-group" style="margin-bottom:20px;">
                            <label
                                style="color: #333333; font-weight: 600; font-size: 14px; display:block; margin-bottom:8px;">Confirm
                                New Password</label>
                            <input type="password" name="confirm_password" required placeholder="Repeat new password"
                                style="width:100%; padding:12px; border:1px solid #dddddd; border-radius:8px; background: #fdfdfd; color: #333333; outline: none;">
                        </div>
                        <button type="submit" class="login-btn" style="width:100%; padding: 12px; font-size: 15px;">
                            <i class="fas fa-check-circle" style="margin-right:8px;"></i> Update Password & Login
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <?php if (!empty($authModalMessage)): ?>
        <div id="session-expired-modal"
            style="position:fixed; inset:0; background:rgba(0,0,0,0.65); display:flex; align-items:center; justify-content:center; z-index:9999; padding:20px;">
            <div
                style="background:#fff; width:min(420px,100%); border-radius:12px; padding:24px 22px; box-shadow:0 20px 50px rgba(0,0,0,.25); text-align:center;">
                <div
                    style="width:46px;height:46px;border-radius:50%;background:#800000;color:#fff;display:inline-flex;align-items:center;justify-content:center;font-size:24px;font-weight:700;margin-bottom:12px;">
                    !</div>
                <h3 style="margin:0 0 8px; color:#800000;">Session Expired</h3>
                <p style="margin:0 0 16px; color:#555; line-height:1.5;">
                    <?php echo htmlspecialchars($authModalMessage); ?>
                </p>
                <button type="button" onclick="document.getElementById('session-expired-modal').style.display='none';"
                    style="background:#800000;color:#fff;border:none;padding:10px 18px;border-radius:8px;cursor:pointer;font-weight:600;">OK</button>
            </div>
        </div>
    <?php endif; ?>

    <script src="functionality.js?v=<?= time() ?>"></script>
    <script>
        // Inline helpers in case external JS load is slow
        function showForgotModal() {
            const modal = document.getElementById('forgotModal');
            if (modal) modal.style.display = 'block';
        }
        function showChangePassModal() {
            const modal = document.getElementById('changePassModal');
            if (modal) modal.style.display = 'block';
        }

        // Logic to switch to Step 2 if user is continuing reset
        <?php if ((isset($_POST['forgot_password']) && isset($user) && $user->User_id) || (isset($_POST['reset_password']) && !empty($resetError))): ?>
            document.getElementById('forgotStep1').style.display = 'none';
            document.getElementById('forgotStep2').style.display = 'block';
            document.getElementById('modalTitle').innerText = 'Reset Password';
            document.getElementById('confirmEmail').value = '<?= htmlspecialchars($_POST['Email'] ?? '') ?>';
            showForgotModal();
        <?php endif; ?>

        // Show Change Password modal if flag set
        <?php if ($showChangePassModal): ?>
            showChangePassModal();
        <?php endif; ?>
    </script>
</body>

</html>