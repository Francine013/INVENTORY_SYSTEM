<?php
session_start();
require_once "config.php";
$db = new Database();
$conn = $db->getConnection();
$stmt = $conn->query("SELECT * FROM users WHERE Username = 'admin' LIMIT 1");
$user = $stmt->fetch(PDO::FETCH_ASSOC);
if($user) {
    $_SESSION['User_id'] = $user['User_ID'];
    $_SESSION['Role'] = $user['Role'];
    $_SESSION['Username'] = $user['Username'];
    $_SESSION['First_Name'] = $user['First_Name'];
    $_SESSION['Last_Name'] = $user['Last_Name'];
    header("Location: reports.php");
} else {
    echo "No admin user found.";
}
?>
