<?php
require_once __DIR__ . '/config.php';
try {
    $db = new Database();
    $conn = $db->getConnection();
    
    $test_po = 'PO-TEST-' . time();
    $stmt = $conn->prepare("INSERT INTO purchase_orders (PO_Number, Variant_ID, Quantity_Ordered, Supplier_ID, User_ID, Cost_Price, Total_Cost, Expected_Date, Status, Notes, Reason) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    
    // Insert 1st
    $stmt->execute([$test_po, 1, 1, 1, 1, 10, 10, '2026-07-01', 'PENDING', 'Test 1', 'Reason 1']);
    echo "Inserted first.\n";
    
    // Insert 2nd
    $stmt->execute([$test_po, 2, 2, 1, 1, 20, 40, '2026-07-01', 'PENDING', 'Test 2', 'Reason 2']);
    echo "Inserted second.\n";
    
    // Clean up
    $conn->exec("DELETE FROM purchase_orders WHERE PO_Number = '$test_po'");
    echo "Cleaned up.\n";
} catch (PDOException $e) {
    echo "ERROR: " . $e->getMessage() . "\n";
}
?>
