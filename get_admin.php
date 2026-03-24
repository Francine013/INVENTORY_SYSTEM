<?php
require_once "config.php";
$db = new Database();
$conn = $db->getConnection();
$stmt = $conn->query("SELECT Username FROM users WHERE Role = 'ADMIN' LIMIT 1");
$admin = $stmt->fetch(PDO::FETCH_ASSOC);
echo "Admin Username: " . ($admin['Username'] ?? 'None found');
?>
