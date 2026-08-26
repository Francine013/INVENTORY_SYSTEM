<?php
require_once __DIR__ . '/../config.php';

try {
    $db = new Database();
    $conn = $db->getConnection();

    // 1. Add Barcode column if it doesn't exist
    $checkColumn = $conn->query("SHOW COLUMNS FROM product_variants LIKE 'Barcode'");
    if ($checkColumn->rowCount() == 0) {
        echo "Adding 'Barcode' column to 'product_variants' table...\n";
        $conn->exec("ALTER TABLE product_variants ADD COLUMN Barcode VARCHAR(50) UNIQUE AFTER SKU");
        echo "Column 'Barcode' added successfully.\n";
    } else {
        echo "Column 'Barcode' already exists.\n";
    }

    // 2. Populate existing variants with a barcode if empty
    // Let's use a 12-digit numeric barcode starting with 10...
    $stmt = $conn->query("SELECT Variant_ID FROM product_variants WHERE Barcode IS NULL OR Barcode = ''");
    $variants = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (count($variants) > 0) {
        echo "Populating empty barcodes for " . count($variants) . " variants...\n";
        $updateStmt = $conn->prepare("UPDATE product_variants SET Barcode = ? WHERE Variant_ID = ?");

        foreach ($variants as $v) {
            // Generate a random 12-digit barcode for existing items
            // Format: 10 + 10 random digits
            $newBarcode = '10' . str_pad(mt_rand(0, 9999999999), 10, '0', STR_PAD_LEFT);
            $updateStmt->execute([$newBarcode, $v['Variant_ID']]);
        }
        echo "Barcodes populated successfully.\n";
    }

    echo "Migration completed successfully.\n";

} catch (PDOException $e) {
    die("Migration Error: " . $e->getMessage());
}
?>