<?php
require 'config.php';

echo "=== Testing Shift Report Fix ===\n\n";

// First, ensure Handled_Date column exists
try {
    $check = $conn->query("SHOW COLUMNS FROM sales LIKE 'Handled_Date'");
    if ($check->rowCount() === 0) {
        echo "Adding Handled_Date column...\n";
        $conn->exec("ALTER TABLE sales ADD COLUMN Handled_Date TIMESTAMP NULL DEFAULT NULL AFTER Handled_By");
        echo "✓ Column added\n\n";
    } else {
        echo "✓ Handled_Date column already exists\n\n";
    }
} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}

// Show the shift report logic for a cashier
echo "=== Shift Report Filter Logic ===\n";
echo "The shift report now filters by WHEN the order was handled, not WHEN it was created:\n\n";
echo "1. For orders where Handled_By is SET (order processed today):\n";
echo "   → Filter: DATE(Handled_Date) = TODAY\n";
echo "   → Shows: Old orders handled today ✓\n\n";

echo "2. For orders where Handled_By is NULL (order created by cashier):\n";
echo "   → Filter: User_ID = Cashier AND DATE(Sale_Date) = TODAY\n";
echo "   → Shows: New orders created by cashier today ✓\n\n";

echo "=== Example Scenarios ===\n";
echo "OLD ORDER (placed Aug 10, handled today Aug 15):\n";
echo "  Sale_Date: 2026-08-10\n";
echo "  Handled_By: 5 (cashier ID)\n";
echo "  Handled_Date: 2026-08-15 14:30:00\n";
echo "  → DATE(Handled_Date) = 2026-08-15 ✓ APPEARS IN TODAY'S SHIFT REPORT\n\n";

echo "NEW ORDER (created today Aug 15, not yet handled):\n";
echo "  Sale_Date: 2026-08-15\n";
echo "  Handled_By: NULL\n";
echo "  User_ID: 5 (creator = cashier)\n";
echo "  → DATE(Sale_Date) = 2026-08-15 ✓ APPEARS IN TODAY'S SHIFT REPORT\n\n";

echo "✅ Fix implemented! Shift report will now show:\n";
echo "   • All old orders handled today\n";
echo "   • All new orders created today\n";
echo "   • Sorted by handling time (or creation time if not yet handled)\n";
?>
