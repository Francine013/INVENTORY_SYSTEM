<?php
/**
 * Shared utility for generating unique barcodes
 */

/**
 * Generates a unique 12-digit barcode.
 * Format: 10 + 10 random digits (numeric only)
 * This ensures compatibility with most 1D scanners.
 * 
 * @param PDO $conn Database connection
 * @return string The unique barcode
 */
function generateUniqueBarcode($conn)
{
    $unique = false;
    $barcode = '';

    while (!$unique) {
        // Generate a 12-digit number starting with 10
        $barcode = '10' . str_pad(mt_rand(0, 9999999999), 10, '0', STR_PAD_LEFT);

        // Check if it already exists
        $stmt = $conn->prepare("SELECT COUNT(*) FROM product_variants WHERE Barcode = ?");
        $stmt->execute([$barcode]);
        if ($stmt->fetchColumn() == 0) {
            $unique = true;
        }
    }

    return $barcode;
}
?>