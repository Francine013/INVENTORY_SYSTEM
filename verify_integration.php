<?php
require_once __DIR__ . '/config.php';

$db = new Database();
$conn = $db->getConnection();

$out = "";

// 1. Check sales.Status type
$stmt = $conn->query("DESC sales");
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    if ($row['Field'] === 'Status') {
        $out .= "sales.Status column type: {$row['Type']}\n";
    }
    if ($row['Field'] === 'Order_Source') {
        $out .= "sales.Order_Source column exists: YES (type: {$row['Type']})\n";
    }
}

// 2. Check activity.Status type
$stmt = $conn->query("DESC activity");
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    if ($row['Field'] === 'Status') {
        $out .= "activity.Status column type: {$row['Type']}\n";
    }
}

// 3. Check customer_orders.Order_Source
$stmt = $conn->query("DESC customer_orders");
while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    if ($row['Field'] === 'Order_Source') {
        $out .= "customer_orders.Order_Source column exists: YES\n";
    }
    if ($row['Field'] === 'Status') {
        $out .= "customer_orders.Status column type: {$row['Type']}\n";
    }
}

// 4. Show latest order from store
$stmt = $conn->query("SELECT Transaction_Number, Status, Order_Source, is_Online FROM sales WHERE is_Online='Yes' ORDER BY Sale_ID DESC LIMIT 5");
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
$out .= "\n--- Last 5 Online Sales ---\n";
foreach ($rows as $r) {
    $out .= "TxN: {$r['Transaction_Number']} | Status: {$r['Status']} | Source: {$r['Order_Source']} | Online: {$r['is_Online']}\n";
}

file_put_contents(__DIR__ . '/verify_out.txt', $out);
echo "Written to verify_out.txt\n";
?>