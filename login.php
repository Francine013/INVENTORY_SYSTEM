<?php
session_start(); // must be at very top
error_reporting(E_ALL);
ini_set('display_errors', 1);

require_once "config.php";
require_once "user.php";

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $db = new Database();
    $conn = $db->getConnection();

    $Username = trim($_POST['Username'] ?? '');
    $Password = trim($_POST['Password'] ?? '');

    if (!$Username || !$Password) {
        $error = "Username and Password are required!";
    } else {
        $user = new User($conn);
        $user->Username = $Username;

        if ($user->userNameExists()) {
            if ($user->verifyPassword($Password)) {
                $_SESSION['User_id'] = $user->User_id;
                $_SESSION['Username'] = $user->Username;
                header("Location: dashboard.php");
                exit;
            } else {
                $error = "Wrong password!";
            }
        } else {
            $error = "Username not found!";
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
<script>
function togglePassword() {
    const passwordField = document.getElementById('Password');
    const eyeIcon = document.getElementById('eye-icon');
    if(passwordField.type === 'password'){
        passwordField.type = 'text';
    } else {
        passwordField.type = 'password';
    }
}
</script>
</head>
<body>
<div class="login-container">
    <div class="login-box">
        <div class="login-header">
            <h2>Inventory System</h2>
            <p>Please login to continue</p>
        </div>

        <?php if($error): ?>
        <div class="error-message">
            <span>⚠️</span>
            <p><?= htmlspecialchars($error) ?></p>
        </div>
        <?php endif; ?>

        <form method="POST" action="login.php" class="login-form">
            <div class="form-group">
                <label for="Username">Username</label>
                <input type="text" name="Username" id="Username" required>
            </div>
            <div class="form-group">
                <label for="Password">Password</label>
                <div class="password-container">
                    <input type="password" name="Password" id="Password" required>
                    <span class="password-toggle" onclick="togglePassword()">
                        <svg id="eye-icon" xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2">
                            <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                            <circle cx="12" cy="12" r="3"></circle>
                        </svg>
                    </span>
                </div>
            </div>
            <button type="submit" class="login-btn">Login</button>
        </form>
    </div>
</div>
</body>
</html>
