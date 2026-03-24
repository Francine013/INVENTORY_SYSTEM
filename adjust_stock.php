<?php
session_start();
if(!isset($_SESSION['User_id'])){
    header("Location: login.php");
    exit;
}

require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

$User_id = $_SESSION['User_id'];
$Role = $_SESSION['Role'] ?? 'ADMIN';

// Check access
if($Role != 'INVENTORY_STAFF' && $Role != 'ADMIN') {
    header("Location: dashboard.php");
    exit;
}

if($_SERVER['REQUEST_METHOD'] == 'POST') {
    $variant_id = $_POST['variant_id'] ?? 0;
    $adjustment_type = $_POST['adjustment_type'] ?? '';
    $quantity = intval($_POST['quantity']);
    $notes = trim($_POST['notes'] ?? '');
    
    // Validation
    if(empty($variant_id) || empty($adjustment_type) || $quantity < 0) {
        header("Location: inventory.php?error=Invalid adjustment data");
        exit;
    }
    
    try {
        $conn->beginTransaction();
        
        // Get current stock
        $stmt = $conn->prepare("SELECT Quantity_In_Stock FROM inventory WHERE Variant_ID = ?");
        $stmt->execute([$variant_id]);
        $current = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if(!$current) {
            // Create inventory record if doesn't exist
            $stmt = $conn->prepare("INSERT INTO inventory (Variant_ID, Quantity_In_Stock) VALUES (?, 0)");
            $stmt->execute([$variant_id]);
            $current_stock = 0;
        } else {
            $current_stock = intval($current['Quantity_In_Stock']);
        }
        
        // Calculate new stock
        switch($adjustment_type) {
            case 'add':
                $new_stock = $current_stock + $quantity;
                break;
            case 'remove':
                $new_stock = $current_stock - $quantity;
                break;
            case 'set':
                $new_stock = $quantity;
                break;
            default:
                throw new Exception("Invalid adjustment type");
        }
        
        // Prevent negative stock (optional - remove if you allow negative)
        if($new_stock < 0) {
            $new_stock = 0;
        }
        
        // Update inventory
        $stmt = $conn->prepare("
            UPDATE inventory 
            SET Quantity_In_Stock = ?, Last_Updated = CURRENT_TIMESTAMP 
            WHERE Variant_ID = ?
        ");
        $stmt->execute([$new_stock, $variant_id]);
        
        // Log transaction (optional but recommended)
        // You can create a transaction_log table for this
        $transaction_number = 'ADJ-' . date('Ymd') . '-' . str_pad($variant_id, 4, '0', STR_PAD_LEFT);
        
        $conn->commit();
        
        $change = $new_stock - $current_stock;
        $change_text = $change >= 0 ? "+$change" : "$change";
        
        header("Location: inventory.php?success=Stock adjusted successfully! ($current_stock → $new_stock | $change_text)");
        exit;
        
    } catch(Exception $e) {
        $conn->rollBack();
        header("Location: inventory.php?error=" . urlencode($e->getMessage()));
        exit;
    }
}

// If not POST, redirect back
header("Location: inventory.php");
exit;
?>