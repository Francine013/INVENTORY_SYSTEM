<?php 
session_start();

if (isset($_SESSION['User_id'])) {
    require_once "config.php";
    try {
        $db = new Database();
        $conn = $db->getConnection();
        $stmt = $conn->prepare("INSERT INTO system_audit_logs (User_ID, Action, Description) VALUES (?, 'LOGOUT', 'User logged out.')");
        $stmt->execute([$_SESSION['User_id']]);
    } catch (Exception $e) {
    }
}

$_SESSION = [];

session_destroy();

header("Location: login.php");
exit;
?>
