<?php
require_once "config.php";
$db = new Database();
$conn = $db->getConnection();
$stmt = $conn->query("SELECT Role, COUNT(*) as count FROM users GROUP BY Role");
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    echo $row['Role'] . ": " . $row['count'] . "\n";
}
?>
