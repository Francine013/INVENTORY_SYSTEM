<?php
session_start();
require_once "config.php";
require_once "user.php";

if (!isset($_SESSION['User_id'])) {
    header("Location: login.php");
    exit;
}

$db = new Database();
$conn = $db->getConnection();
$user = new User($conn);
$user->User_id = $_SESSION['User_id'];

// Fetch current user data
$stmt = $conn->prepare("SELECT * FROM users WHERE User_ID = ?");
$stmt->execute([$user->User_id]);
$userData = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$userData) {
    header("Location: logout.php");
    exit;
}

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $current_pass = $_POST['current_password'] ?? '';
    $new_pass = $_POST['new_password'] ?? '';
    $confirm_pass = $_POST['confirm_password'] ?? '';

    if (!password_verify($current_pass, $userData['Password_Hash'])) {
        $error = "The current password you entered is incorrect.";
    } else if (strlen($new_pass) < 6) {
        $error = "New password must be at least 6 characters long.";
    } else if ($new_pass !== $confirm_pass) {
        $error = "New password and confirmation do not match.";
    } else if ($current_pass === $new_pass) {
        $error = "New password must be different from the current one.";
    } else {
        $new_hash = password_hash($new_pass, PASSWORD_DEFAULT);
        $stmt = $conn->prepare("UPDATE users SET Password_Hash = ?, Changed_Password = 0, Login_Attempts = 3 WHERE User_ID = ?");
        if ($stmt->execute([$new_hash, $user->User_id])) {
            try {
                $conn->prepare("INSERT INTO system_audit_logs (User_ID, Action, Description) VALUES (?, 'PASSWORD_CHANGE', 'User changed password.')")->execute([$user->User_id]);
            } catch (Exception $e) {
            }
            $success = "Password updated successfully! Redirecting you to dashboard...";
            header("refresh:2;url=dashboard.php");
        } else {
            $error = "Something went wrong. Please try again.";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Change Password - Kicks on the South</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        .change-pass-container {
            max-width: 400px;
            margin: 100px auto;
            padding: 30px;
            background: white;
            border-radius: 12px;
            box-shadow: 0 10px 25px rgba(0,0,0,0.1);
        }
        .header { text-align: center; margin-bottom: 25px; }
        .header i { font-size: 40px; color: #f39c12; margin-bottom: 15px; }
        .form-group { margin-bottom: 15px; }
        .form-group label { display: block; margin-bottom: 5px; font-weight: 600; }
        .form-group input { width: 100%; padding: 10px; border: 1px solid #ddd; border-radius: 6px; }
        .btn-submit { width: 100%; padding: 12px; background: #3498db; color: white; border: none; border-radius: 6px; cursor: pointer; font-weight: bold; }
        .error { color: #e74c3c; background: #fdeaea; padding: 10px; border-radius: 6px; margin-bottom: 15px; font-size: 0.9em; }
        .success { color: #27ae60; background: #eafaf1; padding: 10px; border-radius: 6px; margin-bottom: 15px; font-size: 0.9em; }
    </style>
</head>
<body style="background: #f4f7f6;">
    <div class="change-pass-container">
        <div class="header">
            <i class="fas fa-key"></i>
            <h2>Password Change Required</h2>
            <p>Your account requires a password update for security reasons.</p>
        </div>

        <?php if($error): ?>
            <div class="error"><i class="fas fa-exclamation-circle"></i> <?php echo $error; ?></div>
        <?php endif; ?>

        <?php if($success): ?>
            <div class="success"><i class="fas fa-check-circle"></i> <?php echo $success; ?></div>
        <?php endif; ?>

        <form method="POST">
            <div class="form-group">
                <label>Current Password</label>
                <input type="password" name="current_password" required placeholder="Enter current password">
            </div>
            <hr style="margin: 20px 0; border: 0; border-top: 1px solid #eee;">
            <div class="form-group">
                <label>New Password</label>
                <input type="password" name="new_password" required placeholder="At least 6 characters">
            </div>
            <div class="form-group">
                <label>Confirm New Password</label>
                <input type="password" name="confirm_password" required placeholder="Repeat new password">
            </div>
            <button type="submit" class="btn-submit">Update Password</button>
        </form>
    </div>
</body>
</html>
