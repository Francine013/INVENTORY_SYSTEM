<?php
require_once 'config.php';
$db = new Database();
$conn = $db->getConnection();
$stmt = $conn->query('DESCRIBE customer');
while ($r = $stmt->fetch(PDO::FETCH_ASSOC))
    echo $r['Field'] . ' ' . $r['Type'] . "\n";
