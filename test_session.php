<?php
session_start();
require_once "config.php";
$db = new Database();
$conn = $db->getConnection();
$stmt = $conn->query("SELECT * FROM users WHERE Role = 'ADMIN' AND Status = 'ACTIVE' LIMIT 1");
$u = $stmt->fetch(PDO::FETCH_ASSOC);
if ($u) {
    $_SESSION['User_id'] = $u['User_ID'];
    $_SESSION['Role'] = $u['Role'];
    $_SESSION['First_Name'] = $u['First_Name'];
    $_SESSION['Last_Name'] = $u['Last_Name'];
    $_SESSION['Username'] = $u['Username'];
}
header('Location: purchase_orders.php');
exit;
