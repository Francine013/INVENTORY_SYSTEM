<?php
// Function to check low stock and create notifications
function checkLowStockAlerts($conn) {
    try {
        $stmt = $conn->query("
            SELECT p.Product_Name, s.Size, s.Size_Unit, co.Color_Name, i.Quantity_In_Stock 
            FROM inventory i
            JOIN product_variants pv ON i.Variant_ID = pv.Variant_ID
            JOIN products p ON pv.Product_ID = p.Product_ID
            LEFT JOIN sizes s ON pv.Size_ID = s.Size_ID
            LEFT JOIN colors co ON pv.Color_ID = co.Color_ID
            WHERE i.Quantity_In_Stock <= 5
        ");
        $lowStockItems = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($lowStockItems as $item) {
            $msg = "Low Stock Alert: " . $item['Product_Name'] . " (" . $item['Size'] . $item['Size_Unit'] . " / " . $item['Color_Name'] . ") - Only " . $item['Quantity_In_Stock'] . " left!";
            
            // Check if notification already exists within 24 hours to avoid spam
            $checkStmt = $conn->prepare("SELECT COUNT(*) FROM notifications WHERE Message = ? AND Created_At > DATE_SUB(NOW(), INTERVAL 1 DAY)");
            $checkStmt->execute([$msg]);
            if ($checkStmt->fetchColumn() == 0) {
                $notifStmt = $conn->prepare("INSERT INTO notifications (Type, Message) VALUES ('LOW_STOCK', ?)");
                $notifStmt->execute([$msg]);
            }
        }
    } catch (Exception $e) {
        // Silently fail or log
    }
}
?>
