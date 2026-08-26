<?php
ini_set('display_errors', 1);
error_reporting(E_ALL);

require_once 'config.php';

// Ensure a customer session exists
$_SESSION['customer_id'] = 1;
$_SESSION['customer_name'] = 'Test Client';
$_SESSION['customer_email'] = 'test@example.com';

// Mock request method
$_SERVER['REQUEST_METHOD'] = 'POST';

// 1. Get an active product variant with stock
$stmtProduct = $conn->query("
    SELECT pv.Variant_ID, pv.Product_ID, i.Quantity_In_Stock 
    FROM product_variants pv
    JOIN products p ON pv.Product_ID = p.Product_ID 
    JOIN inventory i ON pv.Variant_ID = i.Variant_ID
    WHERE p.Status = 'ACTIVE' AND i.Quantity_In_Stock > 0
    LIMIT 1
");
$variant = $stmtProduct->fetch(PDO::FETCH_ASSOC);

if (!$variant) {
    echo "No in-stock active variants found. Populating stock for testing...\n";
    // Find any variant
    $anyVar = $conn->query("SELECT Variant_ID, Product_ID FROM product_variants LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if (!$anyVar) {
        die("No product variants found in database. Cannot run test.\n");
    }
    // Set stock
    $conn->prepare("INSERT INTO inventory (Variant_ID, Quantity_In_Stock) VALUES (?, 10) ON DUPLICATE KEY UPDATE Quantity_In_Stock = 10")
        ->execute([$anyVar['Variant_ID']]);
    $variant = [
        'Variant_ID' => $anyVar['Variant_ID'],
        'Product_ID' => $anyVar['Product_ID'],
        'Quantity_In_Stock' => 10
    ];
}

echo "Testing with Variant ID: {$variant['Variant_ID']}, Product ID: {$variant['Product_ID']}, Stock: {$variant['Quantity_In_Stock']}\n";

// Mock the cart items in $_SESSION
$_SESSION['cart'] = [
    [
        'product_id' => $variant['Product_ID'],
        'variant_id' => $variant['Variant_ID'],
        'qty' => 1
    ]
];

// Mock POST details
$_POST['payment_method'] = 'GCash';
$_POST['selected_items'] = [];
$_POST['delivery_name'] = 'Test Receiver';
$_POST['delivery_phone'] = '09123456789';
$_POST['delivery_address'] = '123 Test Street, Manila';

// Mock FILES (need a real file path for proof of payment)
$dummyFile = __DIR__ . '/dummy_payment.jpg';
file_put_contents($dummyFile, 'dummy payment proof content');
$_FILES['proof_of_payment'] = [
    'name' => 'dummy_payment.jpg',
    'type' => 'image/jpeg',
    'tmp_name' => $dummyFile,
    'error' => 0,
    'size' => filesize($dummyFile)
];

// Run the checkout process!
try {
    // Buffer output to catch headers/redirects
    ob_start();
    require 'process_payment.php';
    $out = ob_get_clean();
    echo "Checkout output: " . substr($out, 0, 500) . "\n";

    // Check results in DB
    $resOrder = $conn->query("SELECT * FROM customer_orders ORDER BY Order_ID DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $resSale = $conn->query("SELECT * FROM sales ORDER BY Sale_ID DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $resAct = $conn->query("SELECT * FROM activity ORDER BY Activity_ID DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);

    echo "\n=== Transaction Verification ===\n";
    echo "Customer Orders Status: " . ($resOrder['Status'] ?? 'N/A') . "\n";
    echo "Customer Orders Source: " . ($resOrder['Order_Source'] ?? 'N/A') . "\n";
    echo "Sales Status: " . ($resSale['Status'] ?? 'N/A') . "\n";
    echo "Sales IsOnline: " . ($resSale['is_Online'] ?? 'N/A') . "\n";
    echo "Sales Source: " . ($resSale['Order_Source'] ?? 'N/A') . "\n";
    echo "Activity Status: " . ($resAct['Status'] ?? 'N/A') . "\n";
    echo "Activity IsOnline: " . ($resAct['is_Online'] ?? 'N/A') . "\n";

    // Cleanup dummy file
    if (file_exists($dummyFile)) {
        unlink($dummyFile);
    }
} catch (Exception $e) {
    echo "Checkout Failed: " . $e->getMessage() . "\n";
}
?>