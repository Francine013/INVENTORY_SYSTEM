<?php
require_once 'config.php';
$db = new Database();
$conn = $db->getConnection();

$tables = ['system_audit_logs', 'cart_action_logs', 'users'];
foreach ($tables as $t) {
    echo "=== $t ===\n";
    $s = $conn->query("SELECT * FROM $t ORDER BY 1 DESC LIMIT 3");
    while ($r = $s->fetch(PDO::FETCH_ASSOC)) {
        print_r($r);
        echo "---\n";
    }
}
