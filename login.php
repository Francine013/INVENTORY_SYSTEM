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
                    $error = "Account is inactive. Please contact Admin.";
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
    if (isset($_POST['reset_password'])) {
        $email = trim($_POST['Email'] ?? '');
        $code = trim($_POST['Code'] ?? '');
        $new_pass = $_POST['NewPassword'] ?? '';
        $confirm_pass = $_POST['ConfirmPassword'] ?? '';

        if ($new_pass !== $confirm_pass) {
            $resetError = "Passwords do not match.";
        } else if ($user->emailExists($email)) {
            if ($user->Reset_Code === $code && !empty($code)) {
                $hash = password_hash($new_pass, PASSWORD_DEFAULT);
                $stmt = $conn->prepare("UPDATE users SET Password_Hash = ?, Reset_Code = NULL, Login_Attempts = 3 WHERE User_ID = ?");
                $stmt->execute([$hash, $user->User_id]);
                $_SESSION['successMsg'] = "Password reset successfully! You can now login.";
                header("Location: login.php");
                exit;
            }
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
    .modal-content input::placeholder {
        color: #999999 !important;
    }
</style>
</head>
<body>
<div class="login-page">
    <div class="top-navbar">
        <div class ="topbar-items">
            <span> Manage Inventory</span>
            <span> Track Stock Levels</span>
             <span> Monitor Operations</span>
        </div>
    </div>

    <div class="login-container">
        <div class="login-image">
          
        </div>

        <div class="login-box" style="position: relative;">
            <div class="login-header" style="margin-bottom: 0px; text-align: center;">
                <h2 style="margin-bottom: 0px; font-size: 24px;">Welcome Back</h2>
                <p style="color: #666; font-size: 0.75em; margin-bottom: 10px;">Please login to continue</p>
            </div>

            <?php if(!empty($error)): ?>
                <div style="color: #6d1b1b; font-size: 0.8em; background: #fee2e2; padding: 6px 10px; border-radius: 4px; margin-bottom: 10px; border-left: 3px solid #e74c3c;">
                    <?= htmlspecialchars($error) ?>
                </div>
            <?php endif; ?>

            <?php if(!empty($success)): ?>
                <div style="color: #064e3b; font-size: 0.8em; background: #d1fae5; padding: 6px 10px; border-radius: 4px; margin-bottom: 10px; border-left: 3px solid #27ae60;">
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
                        <input type="password" name="Password" id="Password" required style="padding: 10px; padding-right: 45px;">
                        <span class="password-toggle" onclick="togglePassword()" style="position: absolute; right: 8px; top: 50%; transform: translateY(-50%); cursor: pointer; color: rgba(0,0,0,0.3);">
                            <svg id="eye-icon" xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2">
                                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                                <circle cx="12" cy="12" r="3"></circle>
                            </svg>
                        </span>
                    </div>
                </div>
                <div style="text-align: left; margin-top: -2px;">
                    <a href="#" onclick="showForgotModal(); return false;" style="font-size: 0.75em; color: #3498db; text-decoration: none; font-weight: 500;">Forgot Password?</a>
                </div>
                <button type="submit" class="login-btn" style="margin-top: 10px; width: 100%; padding: 10px;">Login</button>
            </form>
        </div>
    </div>

    <!-- Forgot Password Modal -->
    <div id="forgotModal" class="modal">
        <div class="modal-content" style="max-width: 420px; background: #ffffff; border: none; box-shadow: 0 20px 60px rgba(0,0,0,0.15); border-radius: 12px;">
            <div class="modal-header" style="border-bottom: 1px solid #f0f0f0; background: #ffffff; padding: 20px 25px; border-radius: 12px 12px 0 0;">
                <h2 id="modalTitle" style="color: #333333; font-weight: 700; margin: 0; font-size: 22px;">Forgot Password</h2>
                <span class="close" onclick="hideForgotModal()" style="color: #999999; font-size: 24px;">&times;</span>
            </div>
            
            <div class="modal-body" style="padding: 25px; background: #ffffff; border-radius: 0 0 12px 12px;">
                <?php if(!empty($resetError)): ?>
                <div id="modalError" style="color: #6d1b1b; font-size: 0.85em; font-weight: 700; margin-bottom: 15px; padding: 12px; background: #fee2e2; border-radius: 6px; border-left: 5px solid #e74c3c; box-shadow: 0 2px 4px rgba(0,0,0,0.05);">
                    <i class="fas fa-exclamation-circle" style="margin-right: 8px;"></i> <?= htmlspecialchars($resetError) ?>
                </div>
                <?php endif; ?>
                
                <!-- Step 1: Enter Email -->
                <form id="forgotStep1" method="POST" action="login.php">
                    <input type="hidden" name="forgot_password" value="1">
                    <p style="font-size:0.9em; color: #666666; margin-bottom:15px; line-height: 1.5;">Enter your registered email to receive a reset code.</p>
                    <div class="form-group" style="margin-bottom: 20px;">
                        <label style="color: #333333; font-weight: 600; font-size: 14px; display:block; margin-bottom:8px;">Email Address</label>
                        <input type="email" name="Email" required placeholder="example@gmail.com" 
                               style="width:100%; padding:12px; border:1px solid #dddddd; border-radius:8px; background: #fdfdfd; color: #333333; outline: none; font-size: 14px;">
                    </div>
                    <button type="submit" class="login-btn" style="width:100%; padding: 12px; font-size: 15px;">
                       <i class="fas fa-paper-plane" style="margin-right:8px;"></i> Send Reset Code
                    </button>
                </form>

                <!-- Step 2: Enter Code & New Pass -->
                <form id="forgotStep2" method="POST" action="login.php" style="display:none;" onsubmit="return validatePasswordUpdate('forgotStep2', 'forgotLocalError')">
                    <input type="hidden" name="reset_password" value="1">
                    <div id="forgotLocalError" style="display:none; color: #6d1b1b; font-size: 0.85em; font-weight: 700; margin-bottom: 15px; padding: 12px; background: #fee2e2; border-radius: 6px; border-left: 5px solid #e74c3c;"></div>
                    <div class="form-group" style="margin-bottom:15px;">
                        <label style="color: #333333; font-weight: 600; font-size: 14px; display:block; margin-bottom:8px;">Email Address</label>
                        <input type="email" name="Email" id="confirmEmail" readonly 
                               style="width:100%; padding:12px; background: #f5f5f5; border: 1px solid #eeeeee; border-radius:8px; color: #777777; outline: none; cursor: not-allowed;">
                    </div>
                    <div class="form-group" style="margin-bottom:15px;">
                        <label style="color: #333333; font-weight: 600; font-size: 14px; display:block; margin-bottom:8px;">Reset Code</label>
                        <input type="text" name="Code" required placeholder="6-digit code" 
                               style="width:100%; padding:12px; border:1px solid #dddddd; border-radius:8px; background: #fdfdfd; color: #333333; outline: none;">
                    </div>
                    <div class="form-group" style="margin-bottom:15px;">
                        <label style="color: #333333; font-weight: 600; font-size: 14px; display:block; margin-bottom:8px;">New Password</label>
                        <input type="password" name="NewPassword" id="ResetNewPassword" required 
                               style="width:100%; padding:12px; border:1px solid #dddddd; border-radius:8px; background: #fdfdfd; color: #333333; outline: none;">
                    </div>
                    <div class="form-group" style="margin-bottom:15px;">
                        <label style="color: #333333; font-weight: 600; font-size: 14px; display:block; margin-bottom:8px;">Confirm Password</label>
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
        <div class="modal-content" style="max-width: 420px; background: #ffffff; border: none; box-shadow: 0 20px 60px rgba(0,0,0,0.15); border-radius: 12px;">
            <div class="modal-header" style="border-bottom: 1px solid #f0f0f0; background: #ffffff; padding: 20px 25px; border-radius: 12px 12px 0 0;">
                <h2 style="color: #333333; font-weight: 700; margin: 0; font-size: 20px;">
                    <i class="fas fa-key" style="color: #f39c12; margin-right: 10px;"></i>Password Update Required
                </h2>
            </div>
            <div class="modal-body" style="padding: 25px;">
                <?php if(!empty($changePassError)): ?>
                <div id="changePassError" style="color: #6d1b1b; font-size: 0.85em; font-weight: 700; margin-bottom: 15px; padding: 12px; background: #fee2e2; border-radius: 6px; border-left: 5px solid #e74c3c;">
                    <?= htmlspecialchars($changePassError) ?>
                </div>
                <?php endif; ?>
                <div id="changePassLocalError" style="display:none; color: #6d1b1b; font-size: 0.85em; font-weight: 700; margin-bottom: 15px; padding: 12px; background: #fee2e2; border-radius: 6px; border-left: 5px solid #e74c3c;"></div>

                <form id="changePassForm" method="POST" action="login.php" onsubmit="return validatePasswordUpdate('changePassForm', 'changePassLocalError')">
                    <input type="hidden" name="change_password" value="1">
                    <p style="font-size:0.9em; color: #666666; margin-bottom:20px; line-height: 1.5;">Your account requires a password update for security reasons. Please enter a new password (min 6 characters).</p>
                    
                    <div class="form-group" style="margin-bottom:15px;">
                        <label style="color: #333333; font-weight: 600; font-size: 14px; display:block; margin-bottom:8px;">Current Password</label>
                        <input type="password" name="current_password" required placeholder="Enter current password"
                               style="width:100%; padding:12px; border:1px solid #dddddd; border-radius:8px; background: #fdfdfd; color: #333333; outline: none;">
                    </div>
                    <hr style="margin: 20px 0; border: 0; border-top: 1px solid #eee;">
                    <div class="form-group" style="margin-bottom:15px;">
                        <label style="color: #333333; font-weight: 600; font-size: 14px; display:block; margin-bottom:8px;">New Password</label>
                        <input type="password" name="new_password" required placeholder="At least 6 characters"
                               style="width:100%; padding:12px; border:1px solid #dddddd; border-radius:8px; background: #fdfdfd; color: #333333; outline: none;">
                    </div>
                    <div class="form-group" style="margin-bottom:20px;">
                        <label style="color: #333333; font-weight: 600; font-size: 14px; display:block; margin-bottom:8px;">Confirm New Password</label>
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
<?php if((isset($_POST['forgot_password']) && isset($user) && $user->User_id) || isset($_POST['reset_password'])): ?>
    document.getElementById('forgotStep1').style.display = 'none';
    document.getElementById('forgotStep2').style.display = 'block';
    document.getElementById('modalTitle').innerText = 'Reset Password';
    document.getElementById('confirmEmail').value = '<?= htmlspecialchars($_POST['Email'] ?? '') ?>';
    showForgotModal();
<?php endif; ?>

// Show Change Password modal if flag set
<?php if($showChangePassModal): ?>
    showChangePassModal();
<?php endif; ?>
</script>
</body>
</html>