<?php
session_start(); // must be at very top
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once "config.php";
require_once "user.php";
require_once "includes/mailer_config.php";
require_once "includes/login_guard.php";

$error = '';
$resetError = '';
$changePassError = '';
$showChangePassModal = false;
$loginLocked = false; // true when the account is in its 15-minute lockout window
$loginAttemptsInfo = null; // attempt-tracking state shown in the attempts meter
$loginSuccessTransition = false;
$transitionUserName = '';
$transitionUserRole = '';
$roleColor = '#c11b17';
$roleBg = 'rgba(193, 27, 23, 0.15)';
$roleGlow = 'rgba(193, 27, 23, 0.35)';
$roleDisplayName = 'User';

function getLoginRoleDetails($role) {
    $r = strtoupper(trim(str_replace([' ', '-'], '_', $role ?? '')));
    if ($r === 'ADMIN') {
        return [
            'color' => '#C11B17',
            'bg' => '#ffffff',
            'glow' => 'rgba(193, 27, 23, 0.35)',
            'display' => 'Admin'
        ];
    } elseif ($r === 'INVENTORY' || $r === 'INVENTORY_STAFF' || strpos($r, 'INVENTORY') !== false) {
        return [
            'color' => '#FF8C00',
            'bg' => 'rgba(255, 140, 0, 0.15)',
            'glow' => 'rgba(255, 140, 0, 0.35)',
            'display' => ($r === 'INVENTORY_STAFF') ? 'Inventory Staff' : 'Inventory'
        ];
    } elseif ($r === 'STAFF' || $r === 'CASHIER' || strpos($r, 'STAFF') !== false) {
        return [
            'color' => '#57E964',
            'bg' => 'rgba(87, 233, 100, 0.15)',
            'glow' => 'rgba(87, 233, 100, 0.35)',
            'display' => ($r === 'CASHIER') ? 'Cashier' : 'Staff'
        ];
    } else {
        return [
            'color' => '#C11B17',
            'bg' => '#ffffff',
            'glow' => 'rgba(193, 27, 23, 0.35)',
            'display' => ucwords(strtolower(str_replace('_', ' ', $role)))
        ];
    }
}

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

    // Consecutive-failed-attempt tracking. Idempotent, and safe to run before
    // any login query so the lock columns always exist.
    login_guard_ensure_schema($conn);

    // --- CASE 1: LOGIN ---
    if (isset($_POST['login'])) {
        $Username = trim($_POST['Username'] ?? '');
        $Password = trim($_POST['Password'] ?? '');

        if (!$Username || !$Password) {
            $error = "Username and Password are required!";
        } else {
            $user->Username = $Username;
            if ($user->userNameExists()) {
                // 1. Check if the account is locked (3 failed attempts). An
                //    admin lock lifts itself after 15 minutes; a cashier /
                //    inventory lock waits for an admin reset in User
                //    Management. An expired admin lock is lifted here, so the
                //    user logs straight back in.
                $lockState = login_guard_account_state($conn, $Username);
                $loginLocked = !empty($lockState['locked']);

                if ($loginLocked) {
                    $loginAttemptsInfo = $lockState;
                    $error = login_guard_lock_message($lockState);
                    login_guard_log(
                        $conn,
                        $lockState['user_id'],
                        $Username,
                        'LOGIN_BLOCKED',
                        'Login attempt refused — ' . lcfirst(login_guard_lock_summary($lockState))
                    );
                }
                // 2. Check if account is inactive
                else if ($user->Status != 'ACTIVE') {
                    $error = "Account is deactivated. Please contact Admin.";
                    login_guard_log($conn, $user->User_id, $Username, 'LOGIN_FAILED', 'Login attempt refused — account is deactivated.');
                }
                // 3. Verify Password
                else if ($user->verifyPassword($Password)) {
                    $user->recordLastLogin(); // Resets attempts and clears any lock
                    login_guard_reset($conn, (int) $user->User_id);
                    login_guard_log(
                        $conn,
                        $user->User_id,
                        $Username,
                        'LOGIN',
                        'User logged in successfully. Role: ' . $user->Role
                            . '. Failed-attempt counter reset to ' . (int) LOGIN_MAX_ATTEMPTS . '.'
                    );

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
                        $loginSuccessTransition = true;
                        $transitionUserName = trim(($user->First_Name ?? '') . ' ' . ($user->Last_Name ?? ''));
                        if ($transitionUserName === '') {
                            $transitionUserName = $user->Username;
                        }
                        $transitionUserRole = $user->Role;
                        $roleInfo = getLoginRoleDetails($transitionUserRole);
                        $roleColor = $roleInfo['color'];
                        $roleBg = $roleInfo['bg'];
                        $roleGlow = $roleInfo['glow'];
                        $roleDisplayName = $roleInfo['display'];
                    }
                } else {
                    $lockState = login_guard_register_failure($conn, (int) $user->User_id, $Username);
                    $loginLocked = !empty($lockState['locked']);
                    $loginAttemptsInfo = $lockState;
                    $error = login_guard_failure_message($lockState, 'Wrong password');

                    login_guard_log(
                        $conn,
                        $user->User_id,
                        $Username,
                        'LOGIN_FAILED',
                        'Failed login attempt — wrong password. '
                            . login_guard_attempts_note($lockState)
                    );

                    if ($loginLocked) {
                        login_guard_log(
                            $conn,
                            $user->User_id,
                            $Username,
                            'ACCOUNT_LOCKED',
                            login_guard_lock_summary($lockState)
                        );
                    }
                }
            } else {
                $error = "Username not found!";
                login_guard_log($conn, null, $Username, 'LOGIN_FAILED', 'Failed login attempt — username not found.');
            }
        }
    }

    // --- CASE 2: FORGOT PASSWORD (EMAIL CHECK) ---
    if (isset($_POST['forgot_password'])) {
        $email = trim($_POST['Email'] ?? '');
        if ($user->emailExists($email)) {
            try {
                $recentReqStmt = $conn->prepare("
                    SELECT 1 FROM system_audit_logs
                    WHERE User_ID = ? AND Action = 'FORGOT_PASSWORD'
                      AND Description LIKE 'Password reset requested%'
                      AND Log_Date >= (NOW() - INTERVAL 5 MINUTE)
                    LIMIT 1
                ");
                $recentReqStmt->execute([(int) $user->User_id]);
                if (!$recentReqStmt->fetchColumn()) {
                    $conn->prepare("INSERT INTO system_audit_logs (User_ID, Action, Description) VALUES (?, 'FORGOT_PASSWORD', 'Password reset requested.')")->execute([(int) $user->User_id]);
                }
            } catch (Exception $e) {
            }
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
            $stmt = $conn->prepare("UPDATE users SET Password_Hash = ?, Reset_Code = NULL, Login_Attempts = 3, Login_Locked_Until = NULL WHERE User_ID = ?");
            $stmt->execute([$hash, $user->User_id]);
            login_guard_reset($conn, (int) $user->User_id);
            try {
                $conn->prepare("INSERT INTO system_audit_logs (User_ID, Action, Description) VALUES (?, 'FORGOT_PASSWORD', 'Password reset completed.')")->execute([$user->User_id]);
            } catch (Exception $e) {
            }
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
                $stmt = $conn->prepare("UPDATE users SET Password_Hash = ?, Changed_Password = 0, Login_Attempts = 3, Login_Locked_Until = NULL WHERE User_ID = ?");
                if ($stmt->execute([$new_hash, $user_id])) {
                    login_guard_reset($conn, (int) $user_id);
                    try {
                        $conn->prepare("INSERT INTO system_audit_logs (User_ID, Action, Description) VALUES (?, 'PASSWORD_CHANGE', 'User changed password (forced change).')")->execute([$user_id]);
                    } catch (Exception $e) {
                    }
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
                    login_guard_log(
                        $conn,
                        (int) $userData['User_ID'],
                        (string) ($userData['Username'] ?? ''),
                        'LOGIN',
                        'User logged in successfully. Role: ' . $userData['Role']
                            . '. Failed-attempt counter reset to ' . (int) LOGIN_MAX_ATTEMPTS . '.'
                    );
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
    <!-- Font: Jakarta Sans & FontAwesome -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="jakarta-sans.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="style.css">
    <?php if (!empty($loginSuccessTransition)): ?>
        <meta http-equiv="refresh" content="3;url=dashboard.php">
    <?php endif; ?>
    <style>
        @import url('jakarta-sans.css');

        /* Smooth Login Success Transition (3-second duration) */
        .login-success-transition {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            text-align: center;
            padding: 10px 0 6px;
            animation: loginFadeInUp 0.6s cubic-bezier(0.16, 1, 0.3, 1) forwards;
        }

        @keyframes loginFadeInUp {
            0% {
                opacity: 0;
                transform: translateY(16px) scale(0.94);
            }
            100% {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        .login-user-avatar {
            width: 72px;
            height: 72px;
            min-width: 72px;
            min-height: 72px;
            border-radius: 50%;
            background: #242424;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 14px;
            border: 2.5px solid #c11b17;
            transition: all 0.3s ease;
        }

        .login-user-avatar i {
            font-size: 30px;
            display: inline-block !important;
        }

        .login-user-name {
            font-family: 'Jakarta Sans', sans-serif !important;
            font-size: 1.25rem !important;
            font-weight: 800 !important;
            color: #ffffff !important;
            letter-spacing: -0.02em !important;
            line-height: 1.25 !important;
            margin: 0 0 8px 0 !important;
            text-shadow: 0 2px 10px rgba(0, 0, 0, 0.5) !important;
            word-break: break-word;
        }

        .login-user-role-badge {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            padding: 5px 18px;
            border-radius: 9999px !important;
            font-family: 'Jakarta Sans', sans-serif !important;
            font-size: 0.76rem !important;
            font-weight: 800 !important;
            letter-spacing: 0.05em !important;
            text-transform: uppercase !important;
            border: 1.5px solid;
            margin-bottom: 22px;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.25);
        }

        .login-trans-progress-wrap {
            width: 140px;
            height: 3px;
            background: rgba(255, 255, 255, 0.12);
            border-radius: 3px;
            overflow: hidden;
            position: relative;
            margin-top: 4px;
        }

        .login-trans-progress-bar {
            height: 100%;
            width: 0%;
            border-radius: 3px;
            animation: loginProgressBar 3s cubic-bezier(0.4, 0, 0.2, 1) forwards;
        }

        @keyframes loginProgressBar {
            0% {
                width: 0%;
            }
            100% {
                width: 100%;
            }
        }

        .login-page {
       background: 
    radial-gradient(circle at 50% 50%, rgba(255, 255, 255, 0.85) 0%, transparent 60%),
    radial-gradient(circle at 100% 0%, #C99A93 0%, #E5D4D0 20%, transparent 55%),
    radial-gradient(circle at 0% 100%, #D8B9B4 0%, #E9D9D6 20%, transparent 50%),
    #F4F4F6;
            background-position: center;
            background-attachment: fixed;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
            padding: 80px 24px 40px;
            box-sizing: border-box;
            font-family: 'Jakarta Sans', sans-serif !important;
            line-height: 1.6 !important;
            letter-spacing: -0.011em !important;
            color: #ffffff !important;
            position: relative;
        }

        .login-page .login-container {
            background: #1F1D1D !important;
            border: 1px solid rgba(255, 255, 255, 0.12) !important;
            box-shadow: 0 24px 60px -12px rgba(0, 0, 0, 0.4), 0 8px 24px -6px rgba(0, 0, 0, 0.25), inset 0 1px 0 rgba(255, 255, 255, 0.12) !important;
            border-radius: 20px !important;
            overflow: hidden;
            width: 660px;
            max-width: 100%;
            height: auto;
            min-height: 420px;
            display: flex;
            align-items: stretch;
            gap: 0;
            box-sizing: border-box;
            margin: -20px 0 0 0;
        }

        .login-page .login-box {
            flex: 1;
            min-width: 0;
            background: transparent !important;
            border-radius: 0 20px 20px 0 !important;
            color: #ffffff !important;
            padding: 32px 34px !important;
            display: flex;
            flex-direction: column;
            justify-content: center;
            box-sizing: border-box;
        }

        .login-page .login-header {
            margin-bottom: 20px;
            text-align: center;
        }

        .login-page .login-header h2 {
            font-family: 'Jakarta Sans', sans-serif !important;
            color: #ffffff !important;
            font-size: 1.85rem !important;
            font-weight: 800 !important;
            letter-spacing: -0.025em !important;
            line-height: 1.25 !important;
            margin: 0 0 6px 0 !important;
            text-shadow: 0 2px 8px rgba(0, 0, 0, 0.35) !important;
        }

        .login-page .login-header p {
            font-family: 'Jakarta Sans', sans-serif !important;
            color: #d1d5db !important;
            font-size: 0.86rem !important;
            line-height: 1.5 !important;
            letter-spacing: -0.011em !important;
            margin: 0 !important;
        }

        .login-page .login-form {
           display: flex;
           flex-direction: column;
           gap: 14px;
           width: 100%;
           max-width: 400px;
           margin: 0 auto;
        }

        .login-page .form-group {
            display: flex;
            flex-direction: column;
            gap: 6px;
            width: 100%;
            text-align: left;
            margin: 0;
        }

        .login-page .form-group label {
            display: block;
            margin: 0 0 2px 0;
            color: #CFCFCF !important;
            font-family: 'Jakarta Sans', sans-serif !important;
            font-size: 0.82rem !important;
            font-weight: 600 !important;
            letter-spacing: -0.011em !important;
            line-height: 1.2;
        }

        .login-page .form-group input {
            width: 100% !important;
            display: block;
            margin: 0;
            padding: 9px 14px !important;
            background: rgba(255, 255, 255, 0.05) !important;
            border: 1px solid rgba(255, 255, 255, 0.16) !important;
            border-radius: 20px !important;
            color: #ffffff !important;
            font-family: 'Jakarta Sans', sans-serif !important;
            font-size: 0.88rem !important;
            letter-spacing: -0.011em !important;
            outline: none !important;
            transition: all 0.25s ease !important;
            box-sizing: border-box !important;
        }

        .login-page .form-group input:focus {
            border: 1px solid #c11b17 !important;
            background: rgba(255, 255, 255, 0.08) !important;
            box-shadow: 0 0 0 3px rgba(193, 27, 23, 0.22) !important;
        }

        .login-page .password-input-wrap {
            position: relative;
            width: 100%;
        }

        .login-page .password-input-wrap input {
            padding-right: 44px !important;
        }

        .login-page .password-toggle {
            position: absolute;
            right: 14px;
            top: 50%;
            transform: translateY(-50%);
            cursor: pointer;
            color: rgba(255, 255, 255, 0.6) !important;
            display: flex;
            align-items: center;
            justify-content: center;
            z-index: 10;
        }

        .login-page .login-btn {
            width: 65% !important;
            margin: 8px auto 0 !important;
            display: flex !important;
            align-items: center;
            justify-content: center;
            padding: 10px 16px !important;
            border-radius: 24px !important;
            background: var(--accent-gradient, linear-gradient(135deg, #c11b17 0%, #8b0000 100%)) !important;
            color: #ffffff !important;
            border: none !important;
            font-family: 'Jakarta Sans', sans-serif !important;
            font-weight: 700 !important;
            font-size: 0.88rem !important;
            letter-spacing: 0.02em !important;
            box-shadow: 0 2px 8px rgba(193, 27, 23, 0.25) !important;
            transition: all 0.25s ease !important;
            cursor: pointer !important;
            box-sizing: border-box;
        }

        .login-page .login-btn:hover {
            color: #ffffff !important;
            background: linear-gradient(135deg, #d42020 0%, #a01010 100%) !important;
            transform: translateY(-1px) !important;
            box-shadow: 0 4px 14px rgba(193, 27, 23, 0.35) !important;
        }

        .login-page .login-btn:active {
            transform: translateY(0) !important;
            box-shadow: 0 2px 6px rgba(193, 27, 23, 0.25) !important;
        }

        .login-page a {
            color: #a1a1aa !important;
            transition: color 0.3s ease !important;
        }

        .login-page a:hover {
            color: #ffffff !important;
            text-decoration: none !important;
        }

        .login-page .password-toggle {
            color: rgba(255, 255, 255, 0.6) !important;
        }

        .login-page .modal-content {
            background: rgba(20, 20, 20, 0.9) !important;
            backdrop-filter: blur(20px) !important;
            -webkit-backdrop-filter: blur(20px) !important;
            border: 1px solid rgba(255, 255, 255, 0.1) !important;
            box-shadow: 0 20px 60px rgba(0, 0, 0, 0.6) !important;
            border-radius: 12px !important;
            color: #ffffff !important;
        }

        .login-page .modal-header {
            border-bottom: 1px solid rgba(255, 255, 255, 0.1) !important;
            background: transparent !important;
            padding: 20px 25px !important;
            border-radius: 12px 12px 0 0 !important;
        }

        .login-page .modal-header h2 {
            font-family: 'Jakarta Sans', sans-serif !important;
            color: #ffffff !important;
            font-weight: 800 !important;
            font-size: 1.35rem !important;
            letter-spacing: -0.02em !important;
        }

        .login-page .modal-header .close {
            color: rgba(255, 255, 255, 0.6) !important;
            font-size: 24px !important;
            opacity: 1 !important;
            transition: color 0.3s ease !important;
        }

        .login-page .modal-header .close:hover {
            color: #ffffff !important;
        }

        .login-page .modal-body {
            background: transparent !important;
            padding: 25px !important;
            border-radius: 0 0 12px 12px !important;
        }

        .login-page .modal-body p {
            font-family: 'Jakarta Sans', sans-serif !important;
            color: #a1a1aa !important;
            font-size: 0.88rem !important;
            line-height: 1.5 !important;
            letter-spacing: -0.011em !important;
        }

        #forgotModal .modal-content,
        #forgotModal .modal-header,
        #forgotModal .modal-body {
            background: #ffffff !important;
            color: #000000 !important;
        }

        #forgotModal .modal-header h2 {
            color: #000000 !important;
        }

        #forgotModal .modal-header .close {
            color: #000000 !important;
        }

        #forgotModal .modal-body p {
            color: #000000 !important;
        }

        #forgotModal .modal-body label {
            color: #000000 !important;
        }

        #forgotModal .modal-body input {
            background: #ffffff !important;
            color: #000000 !important;
            border-color: #cbd5e1 !important;
        }

        #forgotModal .modal-body input::placeholder {
            color: #000000 !important;
        }

        .login-page .modal-body label {
            font-family: 'Jakarta Sans', sans-serif !important;
            color: #CFCFCF !important;
            font-weight: 600 !important;
            font-size: 0.82rem !important;
            letter-spacing: -0.011em !important;
        }

        .login-page .modal-body input {
            width: 100% !important;
            padding: 12px 15px !important;
            border: 1px solid rgba(255, 255, 255, 0.15) !important;
            border-radius: 8px !important;
            background: rgba(255, 255, 255, 0.05) !important;
            color: #ffffff !important;
            outline: none !important;
            font-family: 'Jakarta Sans', sans-serif !important;
            font-size: 14px !important;
            letter-spacing: -0.011em !important;
            transition: all 0.3s ease !important;
        }

        .login-page .modal-body input:focus {
            border-color: #c11b17 !important;
            background: rgba(255, 255, 255, 0.08) !important;
            box-shadow: 0 0 0 3px rgba(193, 27, 23, 0.2) !important;
        }

        .login-page .modal-body input::placeholder {
            color: rgba(255, 255, 255, 0.4) !important;
        }

        .login-page .modal-body input[readonly] {
            background: rgba(255, 255, 255, 0.02) !important;
            border-color: rgba(255, 255, 255, 0.05) !important;
            color: rgba(255, 255, 255, 0.3) !important;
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
            box-shadow: none !important;
            padding: 22px 0 18px;
            font-family: 'Jakarta Sans', sans-serif !important;
            box-sizing: border-box;
        }

        .store-navbar .container {
            position: relative;
            display: flex;
            justify-content: space-between;
            align-items: center;
            width: 100%;
            max-width: 1240px;
            margin: 0 auto;
            padding: 0 40px;
            box-sizing: border-box;
        }

        .store-navbar .header-brand a {
            display: flex;
            align-items: center;
            gap: 14px;
            background: #E5E5E5;
            border: 1px solid #262626;
            padding: 8px 18px;
            border-radius: 28px;
            text-decoration: none;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.05);
            transition: opacity 0.2s ease;
        }

        .store-navbar .header-brand a:hover {
            opacity: 0.88;
        }

        .store-navbar .header-logo {
            height: 24px;
            width: auto;
            object-fit: contain;
            display: block;
            filter: brightness(1.5);
        }

        .store-navbar .header-name {
            color: #262626 !important;
            font-family: 'Jakarta Sans', sans-serif !important;
            font-weight: 800 !important;
            text-transform: uppercase !important;
            font-size: 0.82rem !important;
            letter-spacing: 0.5px !important;
            line-height: 1;
        }

        .store-navbar .header-nav {
            position: absolute;
            left: 50%;
            transform: translateX(-50%);
            display: flex;
            gap: 18px;
            align-items: center;
            justify-content: center;
            white-space: nowrap;
        }

        .store-navbar .header-nav span,
        .store-navbar .header-nav a {
            color: #1a1a1a !important;
            font-size: 0.95rem !important;
            text-transform: uppercase !important;
            letter-spacing: 0.05em !important;
            font-weight: 700 !important;
            font-family: 'Jakarta Sans', sans-serif !important;
            transition: color 0.2s ease !important;
            text-decoration: none !important;
            line-height: 1;
        }

        .store-navbar .header-nav span:hover,
        .store-navbar .header-nav a:hover {
            color: #c11b17 !important;
        }

        .store-navbar .header-nav-dot {
            width: 4px;
            height: 4px;
            border-radius: 50%;
            background-color: #c11b17;
            display: inline-block;
            opacity: 0.85;
            flex-shrink: 0;
        }

        .store-navbar .header-actions {
            display: flex;
            align-items: center;
            justify-content: flex-end;
        }

        .store-navbar .header-actions a {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            color: #ffffff !important;
            text-decoration: none !important;
            font-family: 'Jakarta Sans', sans-serif !important;
            font-weight: 700 !important;
            font-size: 0.82rem !important;
            text-transform: uppercase !important;
            letter-spacing: 0.5px !important;
            transition: opacity 0.3s ease !important;
        }

        .store-navbar .header-actions a:hover {
            opacity: 0.8 !important;
            text-decoration: none !important;
        }

        .login-page .forgot-password-wrap {
            text-align: center;
            margin-top: 14px;
            font-family: 'Jakarta Sans', sans-serif !important;
            font-size: 0.82rem !important;
            color: #E9E4D4 !important;
             letter-spacing: -0.011em !important;
        }

        /* Consecutive failed-attempt meter (3 attempts, then a 15 min lockout) */
        .login-page .attempts-meter {
            width: 100%;
            box-sizing: border-box;
            padding: 9px 14px;
            border-radius: 20px;
            background: rgba(255, 255, 255, 0.05);
            border: 1px solid rgba(255, 255, 255, 0.16);
            font-family: 'Jakarta Sans', sans-serif !important;
        }

        .login-page .attempts-meter.is-locked {
            background: rgba(193, 27, 23, 0.12);
            border-color: #c11b17;
        }

        .login-page .attempts-meter-row {
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .login-page .attempts-meter-label {
            color: #CFCFCF !important;
            font-size: 0.75rem;
            font-weight: 600;
            letter-spacing: -0.011em;
            line-height: 1.2;
        }

        .login-page .is-locked .attempts-meter-label {
            color: #ff8a85 !important;
        }

        .login-page .attempts-dots {
            display: inline-flex;
            gap: 5px;
            flex: 1;
        }

        .login-page .attempts-dot {
            width: 22px;
            height: 5px;
            border-radius: 3px;
            background: rgba(255, 255, 255, 0.16);
            display: inline-block;
        }

        .login-page .attempts-dot.is-left {
            background: #e8e8e8;
        }

        .login-page .is-locked .attempts-dot {
            background: #c11b17;
        }

        .login-page .attempts-meter-count {
            color: #ffffff !important;
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.01em;
            white-space: nowrap;
        }

        .login-page .attempts-meter-hint {
            margin-top: 4px;
            color: rgba(255, 255, 255, 0.55) !important;
            font-size: 0.7rem;
            font-weight: 500;
            line-height: 1.35;
        }

        .login-page .login-btn[disabled] {
            opacity: 0.55;
            cursor: not-allowed;
            box-shadow: none;
            transform: none;
        }

    .login-page .forgot-password-link {
    color: #ffffff !important;
    text-decoration: underline;
    text-underline-offset: 3px;
    font-weight: 600 !important;
    margin-left: 4px;
    transition: all 0.3s ease !important;
    display: inline-block;
}

        .login-page .forgot-password-link:hover {
           color: #c11b17 !important;
        }

        .login-container .login-image {
            flex: 0 0 260px;
            min-height: 400px;
            background-color: #1a1a1d !important;
            background: url('IMAGES/loginimage.jpg') center/160% no-repeat !important;
            background-size: 160px auto;
            display: flex;
            align-items: center;
            justify-content: center;
            border-radius: 20px 0 0 20px;
            overflow: hidden;
            border-right: 1px solid rgba(255, 255, 255, 0.08);
            box-sizing: border-box;
        }

        @media (max-width: 768px) {
            .login-page {
                padding: 72px 16px 28px;
            }

            .store-navbar {
                padding: 16px 0;
            }

            .store-navbar .container {
                padding: 0 16px;
            }

            .store-navbar .header-nav {
                display: none;
            }

            .login-page .login-container {
                flex-direction: column;
                width: 100%;
                max-width: 380px;
                min-height: auto;
                border-radius: 20px !important;
            }

            .login-container .login-image {
                flex: 0 0 110px;
                min-height: 110px;
                border-radius: 20px 20px 0 0;
                border-right: none;
                border-bottom: 1px solid rgba(255, 255, 255, 0.08);
                background-size: 130px auto;
            }

            .login-page .login-box {
                border-radius: 0 0 20px 20px !important;
                padding: 24px 20px !important;
            }

            .login-page .login-btn {
                width: 80% !important;
            }
        }
    </style>
</head>

<body>
    <div class="login-page">
        <header class="store-navbar">
            <div class="container store-header-inner">
                <div class="header-brand">
                    <a href="https://shop.kicksonthesouth.store/">
                        <img src="IMAGES/header-logo.png" alt="KOS" class="header-logo">
                        <span class="header-name">Kicks on the South</span>
                    </a>
                </div>

                <nav class="header-nav">
                    <span>Manage Inventory</span>
                    <span class="header-nav-dot"></span>
                    <span>Track Stock Levels</span>
                    <span class="header-nav-dot"></span>
                    <span>Monitor Operations</span>
                </nav>

                <div class="header-actions" aria-hidden="true" style="visibility: hidden; pointer-events: none;">
                    <a href="javascript:void(0)" tabindex="-1">
                        <i class="fas fa-shopping-bag"></i>
                    </a>
                </div>
            </div>
        </header>

        <div class="login-container">
            <div class="login-image">
            </div>

            <div class="login-box" style="position: relative;">
                <div class="login-header" <?= $loginSuccessTransition ? 'style="margin-bottom: 14px;"' : '' ?>>
                    <h2>Welcome Back!</h2>
                    <?php if (!$loginSuccessTransition): ?>
                        <p>Please login to continue</p>
                    <?php endif; ?>
                </div>

                <?php if ($loginSuccessTransition): ?>
                    <!-- Smooth 3-second login transition displaying user avatar, name, and role -->
                    <div class="login-success-transition">
                        <div class="login-user-avatar" style="border-color: <?= $roleColor ?>; box-shadow: 0 0 22px <?= $roleGlow ?>;">
                            <i class="fas fa-user" style="color: <?= $roleColor ?>;"></i>
                        </div>
                        <div class="login-user-name"><?= htmlspecialchars($transitionUserName) ?></div>
                        <div class="login-user-role-badge" style="color: <?= $roleColor ?>; border-color: <?= $roleColor ?>; background: <?= $roleBg ?>;">
                            <?= htmlspecialchars($roleDisplayName) ?>
                        </div>
                        <div class="login-trans-progress-wrap">
                            <div class="login-trans-progress-bar" style="background: <?= $roleColor ?>;"></div>
                        </div>
                    </div>
                <?php else: ?>
                    <?php if (!empty($error)): ?>
                        <div
                            style="color: #6d1b1b; font-size: 0.8em; background: #fee2e2; padding: 7px 12px; border-radius: 8px; margin-bottom: 12px; border-left: 3px solid #e74c3c; font-family: 'Jakarta Sans', sans-serif; font-weight: 500;">
                            <?= htmlspecialchars($error) ?>
                        </div>
                    <?php endif; ?>

                    <?php if (!empty($success)): ?>
                        <div
                            style="color: #064e3b; font-size: 0.8em; background: #d1fae5; padding: 7px 12px; border-radius: 8px; margin-bottom: 12px; border-left: 3px solid #27ae60; font-family: 'Jakarta Sans', sans-serif; font-weight: 500;">
                            <?= htmlspecialchars($success) ?>
                        </div>
                    <?php endif; ?>

                    <form method="POST" action="login.php" class="login-form" id="loginForm">
                        <input type="hidden" name="login" value="1">
                        <div class="form-group">
                            <label for="Username">Username</label>
                            <input type="text" name="Username" id="Username" required placeholder="Enter your username"
                                value="<?= htmlspecialchars($_POST['Username'] ?? '', ENT_QUOTES, 'UTF-8') ?>" autocomplete="username">
                        </div>
                        <div class="form-group password-container">
                            <label for="Password">Password</label>
                            <div class="password-input-wrap">
                                <input type="password" name="Password" id="Password" required placeholder="Enter your password"
                                    autocomplete="current-password">
                                <span class="password-toggle" onclick="togglePassword()">
                                    <svg id="eye-icon" xmlns="http://www.w3.org/2000/svg" width="18" height="18"
                                        viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
                                        stroke-linecap="round" stroke-linejoin="round">
                                        <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                                        <circle cx="12" cy="12" r="3"></circle>
                                    </svg>
                                </span>
                            </div>
                        </div>

                        <?php if (!empty($loginAttemptsInfo)): ?>
                            <?php
                            $attemptsLeft  = $loginLocked ? 0 : max(0, (int) $loginAttemptsInfo['attempts_remaining']);
                            $unlockClock   = login_guard_unlock_time($loginAttemptsInfo);
                            $autoUnlocks   = login_guard_is_temporary($loginAttemptsInfo);
                            ?>
                            <div class="attempts-meter<?= $loginLocked ? ' is-locked' : '' ?>" role="status" aria-live="polite"
                                data-lock-seconds="<?= ($loginLocked && $autoUnlocks) ? (int) $loginAttemptsInfo['seconds_remaining'] : 0 ?>">
                                <div class="attempts-meter-row">
                                    <span class="attempts-meter-label">
                                        <?php if ($loginLocked): ?>
                                            Account locked
                                        <?php else: ?>
                                            Attempts remaining
                                        <?php endif; ?>
                                    </span>
                                    <span class="attempts-dots" aria-hidden="true">
                                        <?php for ($i = 0; $i < (int) LOGIN_MAX_ATTEMPTS; $i++): ?>
                                            <span class="attempts-dot<?= $i < $attemptsLeft ? ' is-left' : ' is-used' ?>"></span>
                                        <?php endfor; ?>
                                    </span>
                                    <span class="attempts-meter-count">
                                        <?php if (!$loginLocked): ?>
                                            <?= $attemptsLeft ?> of <?= (int) LOGIN_MAX_ATTEMPTS ?>
                                        <?php elseif ($autoUnlocks): ?>
                                            <?= $unlockClock !== '' ? htmlspecialchars($unlockClock) : (int) LOGIN_LOCK_MINUTES . ' min' ?>
                                        <?php else: ?>
                                            Locked
                                        <?php endif; ?>
                                    </span>
                                </div>
                                <div class="attempts-meter-hint">
                                    <?php if (!$loginLocked): ?>
                                        After <?= (int) LOGIN_MAX_ATTEMPTS ?> failed attempts the login is <?= $autoUnlocks ? 'locked for ' . (int) LOGIN_LOCK_MINUTES . ' minutes' : 'locked until an administrator resets the account' ?>.
                                    <?php elseif ($autoUnlocks): ?>
                                        Too many failed attempts. The account unlocks automatically
                                        <?= $unlockClock !== '' ? 'at ' . htmlspecialchars($unlockClock) : 'in ' . (int) LOGIN_LOCK_MINUTES . ' minutes' ?>.
                                    <?php else: ?>
                                        Too many failed attempts. Only an administrator can unlock this account from User Management.
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endif; ?>

                        <button type="submit" class="login-btn" id="loginBtn"<?= $loginLocked ? ' disabled' : '' ?>>LOGIN</button>
                        <div class="forgot-password-wrap">
                            <span>Forgot Password?</span>
                            <a href="#" onclick="showForgotModal(); return false;" class="forgot-password-link">Click here</a>
                        </div>
                    </form>
                <?php endif; ?>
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
                            <div style="position: relative;">
                                <input type="password" name="NewPassword" id="ResetNewPassword" required
                                    style="width:100%; padding:12px; padding-right:40px; border:1px solid #dddddd; border-radius:8px; background: #fdfdfd; color: #333333; outline: none;">
                                <button type="button" onclick="toggleForgotPw('ResetNewPassword', this)"
                                    title="Show password" aria-label="Show password"
                                    style="position:absolute; right:10px; top:50%; transform:translateY(-50%); background:none; border:none; padding:0; cursor:pointer; color:#999999; font-size:14px; line-height:1;">
                                    <i class="fas fa-eye"></i>
                                </button>
                            </div>
                        </div>
                        <div class="form-group" style="margin-bottom:15px;">
                            <label
                                style="color: #333333; font-weight: 600; font-size: 14px; display:block; margin-bottom:8px;">Confirm
                                Password</label>
                            <div style="position: relative;">
                                <input type="password" name="ConfirmPassword" id="ResetConfirmPassword" required
                                    style="width:100%; padding:12px; padding-right:40px; border:1px solid #dddddd; border-radius:8px; background: #fdfdfd; color: #333333; outline: none;">
                                <button type="button" onclick="toggleForgotPw('ResetConfirmPassword', this)"
                                    title="Show password" aria-label="Show password"
                                    style="position:absolute; right:10px; top:50%; transform:translateY(-50%); background:none; border:none; padding:0; cursor:pointer; color:#999999; font-size:14px; line-height:1;">
                                    <i class="fas fa-eye"></i>
                                </button>
                            </div>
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
        function toggleForgotPw(inputId, btn) {
            var input = document.getElementById(inputId);
            var icon = btn.querySelector('i');
            if (input.type === 'password') {
                input.type = 'text';
                icon.className = 'fas fa-eye-slash';
                btn.title = 'Hide password';
                btn.setAttribute('aria-label', 'Hide password');
            } else {
                input.type = 'password';
                icon.className = 'fas fa-eye';
                btn.title = 'Show password';
                btn.setAttribute('aria-label', 'Show password');
            }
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

        // Smooth 3-second transition redirect after successful login
        <?php if (!empty($loginSuccessTransition)): ?>
            setTimeout(function () {
                window.location.href = 'dashboard.php';
            }, 3000);
        <?php endif; ?>

        // Login button loading state to prevent spam clicking
        const loginFormEl = document.getElementById('loginForm');
        if (loginFormEl) {
            loginFormEl.addEventListener('submit', function () {
                const btn = document.getElementById('loginBtn');
                if (btn) {
                    btn.disabled = true;
                    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Logging in...';
                }
            });
        }

        // Temporary lockout countdown: re-enable the form once the 15 minute
        // window has passed so the user can retry without reloading the page.
        (function () {
            const meter = document.querySelector('.attempts-meter');
            const btn = document.getElementById('loginBtn');
            if (!meter || !btn) return;

            let remaining = parseInt(meter.dataset.lockSeconds || '0', 10);
            if (!remaining || isNaN(remaining)) return;

            const countEl = meter.querySelector('.attempts-meter-count');
            const labelEl = meter.querySelector('.attempts-meter-label');
            const hintEl = meter.querySelector('.attempts-meter-hint');
            const dots = Array.prototype.slice.call(meter.querySelectorAll('.attempts-dot'));
            const tick = setInterval(function () {
                remaining--;

                if (remaining <= 0) {
                    clearInterval(tick);
                    meter.classList.remove('is-locked');
                    btn.disabled = false;
                    btn.innerHTML = 'LOGIN';
                    if (labelEl) labelEl.textContent = 'Attempts remaining';
                    if (countEl) countEl.textContent = <?= (int) LOGIN_MAX_ATTEMPTS ?> + ' of ' + <?= (int) LOGIN_MAX_ATTEMPTS ?>;
                    if (hintEl) hintEl.textContent = 'The lockout has expired. You can try logging in again.';
                    dots.forEach(function (d) {
                        d.classList.remove('is-used');
                        d.classList.add('is-left');
                    });
                    return;
                }

                if (countEl) {
                    const mins = Math.floor(remaining / 60);
                    const secs = remaining % 60;
                    countEl.textContent = mins + ':' + (secs < 10 ? '0' : '') + secs;
                }
                if (hintEl) {
                    hintEl.textContent = 'Too many failed attempts. The account unlocks automatically in '
                        + Math.max(1, Math.ceil(remaining / 60)) + ' minute'
                        + (Math.ceil(remaining / 60) === 1 ? '' : 's') + '.';
                }
            }, 1000);
        })();
    </script>
</body>

</html>