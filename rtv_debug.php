<?php
session_start();
require_once 'config.php';
require_once 'includes/po_helpers.php';

$db = new Database();
$conn = $db->getConnection();

header('Content-Type: text/plain');

echo "=== RTV Email Diagnostic ===\n\n";

// 1. Check supplier emails
echo "--- Supplier Email Status ---\n";
$stmt = $conn->query("SELECT Supplier_ID, Supplier_Name, Email, Is_Active FROM supplier ORDER BY Supplier_Name");
$suppliers = $stmt->fetchAll(PDO::FETCH_ASSOC);
foreach ($suppliers as $s) {
    $email_status = empty($s['Email']) ? '❌ NO EMAIL' : '✅ ' . $s['Email'];
    echo "ID:{$s['Supplier_ID']} | {$s['Supplier_Name']} | {$email_status} | Active:" . ($s['Is_Active'] ? 'YES' : 'NO') . "\n";
}

// 2. Check recent RTV records
echo "\n--- Recent RTV Records (last 10) ---\n";
$stmt = $conn->query("
    SELECT r.rtv_id, r.Status, r.Supplier_ID, s.Supplier_Name, s.Email, r.Created_At
    FROM rtv_records r
    JOIN supplier s ON r.Supplier_ID = s.Supplier_ID
    ORDER BY r.Created_At DESC
    LIMIT 10
");
$rtvs = $stmt->fetchAll(PDO::FETCH_ASSOC);
foreach ($rtvs as $r) {
    $email_status = empty($r['Email']) ? '❌ NO EMAIL' : '✅ ' . $r['Email'];
    echo "RTV#{$r['rtv_id']} | {$r['Status']} | {$r['Supplier_Name']} | {$email_status} | {$r['Created_At']}\n";
}

// 3. Check rtv_records columns (does Rider_Name exist?)
echo "\n--- rtv_records Table Columns ---\n";
$stmt = $conn->query("DESCRIBE rtv_records");
$cols = $stmt->fetchAll(PDO::FETCH_ASSOC);
foreach ($cols as $c) {
    echo $c['Field'] . ' | ' . $c['Type'] . ' | Null:' . $c['Null'] . "\n";
}

// 4. Test SMTP connection
echo "\n--- SMTP Config ---\n";
echo "Host: " . SMTP_HOST . "\n";
echo "Port: " . SMTP_PORT . "\n";
echo "User: " . SMTP_USER . "\n";
echo "Pass: " . (empty(SMTP_PASS) ? '❌ EMPTY' : '✅ SET (' . strlen(SMTP_PASS) . ' chars)') . "\n";

// 5. Check PHP error log for RTV email entries
echo "\n--- PHP Error Log (last RTV email entries) ---\n";
$log_path = 'C:/xampp/php/logs/php_error_log';
if (file_exists($log_path)) {
    $lines = file($log_path);
    $rtv_lines = array_filter($lines, function($l) {
        return stripos($l, 'rtv') !== false || stripos($l, 'RTV') !== false;
    });
    $rtv_lines = array_slice(array_values($rtv_lines), -20); // Last 20 RTV-related log entries
    foreach ($rtv_lines as $l) {
        echo trim($l) . "\n";
    }
} else {
    echo "Log file not found at: $log_path\n";
    // Try XAMPP default log
    $log_path2 = ini_get('error_log');
    echo "PHP error_log configured at: " . ($log_path2 ?: 'NOT SET') . "\n";
}
