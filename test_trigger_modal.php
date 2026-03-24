<?php
require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

// Let's set ADMIN to Changed_Password = 1 for testing
$username = 'ADMIN';
$stmt = $conn->prepare("UPDATE users SET Changed_Password = 1 WHERE Username = ?");
if ($stmt->execute([$username])) {
    echo "User $username updated to Changed_Password = 1 successfully.<br>";
} else {
    echo "Failed to update user.<br>";
}

// Also show the current status
$stmt = $conn->prepare("SELECT Username, Changed_Password FROM users WHERE Username = ?");
$stmt->execute([$username]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);
echo "Current Status: Username: " . $user['Username'] . ", Changed_Password: " . $user['Changed_Password'];
?>
