<?php
require_once "config.php";
$db = new Database();
$conn = $db->getConnection();
$stmt = $conn->prepare("DELETE FROM users WHERE Username = ?");
$stmt->execute(['testuser1']);
echo "Deleted testuser1";
?>
