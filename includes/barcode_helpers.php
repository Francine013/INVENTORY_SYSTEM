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

if (!function_exists('generateUniqueCodeName')) {
    /**
     * Generates a unique product Code_Name (e.g. NIK-AIFO)
     */
    function generateUniqueCodeName($conn, $brand, $product_name)
    {
        $brandClean = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $brand));
        $brandPrefix = substr($brandClean, 0, 3);
        if (strlen($brandPrefix) < 3) {
            $brandPrefix = str_pad($brandPrefix, 3, 'X');
        }

        $words = preg_split('/\s+/', trim($product_name));
        $namePart = '';
        if (count($words) > 1) {
            foreach ($words as $w) {
                $clean = preg_replace('/[^A-Za-z0-9]/', '', $w);
                if (!empty($clean)) {
                    $namePart .= strtoupper(substr($clean, 0, 2));
                }
            }
            $namePart = substr($namePart, 0, 6);
        } else {
            $clean = preg_replace('/[^A-Za-z0-9]/', '', $product_name);
            $namePart = strtoupper(substr($clean, 0, 6));
        }
        if (empty($namePart)) {
            $namePart = 'PRD';
        }

        $baseCode = $brandPrefix . '-' . $namePart;
        $codeName = $baseCode;
        $counter = 1;

        $checkStmt = $conn->prepare("SELECT COUNT(*) FROM products WHERE Code_Name = ?");
        while (true) {
            $checkStmt->execute([$codeName]);
            if ($checkStmt->fetchColumn() == 0) {
                break;
            }
            $counter++;
            $codeName = $baseCode . '-' . $counter;
        }
        return $codeName;
    }
}

if (!function_exists('generateSKU')) {
    /**
     * Generates a standardized, human-readable, and collision-resistant SKU.
     * Format: BRAND-PROD-SIZE-COLOR-PRODUCTID
     * Example: NIK-AIFO-10-BLAC-0042
     *
     * @param PDO $conn Database connection
     * @param string $brand Brand name
     * @param string $product_name Product name
     * @param string|int $size Size text or Size_ID
     * @param string|int $color Color text or Color_ID
     * @param int|string $product_id Product ID (for collision guarantee)
     * @return string The generated SKU
     */
    function generateSKU($conn, $brand, $product_name, $size, $color, $product_id = 0)
    {
        // Clean brand (3 chars)
        $b = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', (string)$brand), 0, 3));
        if (empty($b)) {
            $b = 'GEN';
        }

        // Clean product name abbreviation (up to 4 chars)
        $words = preg_split('/\s+/', trim((string)$product_name));
        $prod_code = '';
        if (count($words) > 1) {
            foreach ($words as $w) {
                $clean = preg_replace('/[^A-Za-z0-9]/', '', $w);
                if (!empty($clean)) {
                    $prod_code .= strtoupper(substr($clean, 0, 2));
                }
            }
            $prod_code = substr($prod_code, 0, 4);
        } else {
            $clean = preg_replace('/[^A-Za-z0-9]/', '', (string)$product_name);
            $prod_code = strtoupper(substr($clean, 0, 4));
        }
        if (empty($prod_code)) {
            $prod_code = 'PRD';
        }

        // Clean size (e.g. 10 -> 10, 9.5 -> 95, One Size -> ONESIZE)
        $s = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$size));
        if (empty($s)) {
            $s = 'OS'; // One Size / Default
        }

        // Smart color abbreviation:
        // 1 word: first 4 chars (e.g. Black -> BLAC, White -> WHIT, Red -> RED)
        // 2 words: 2 chars each (e.g. Core Black -> COBL, Light Blue -> LIBL, Gold / Yellow -> GOYE)
        // 3 words: 1st, 2nd, and 2 of 3rd (e.g. Dark Navy Blue -> DNBL)
        // 4+ words: 1st letter of each (e.g. Mauve Pop & Royal Sapphire -> MPRS)
        $color_clean = preg_replace('/[&+]/', ' ', (string)$color);
        $color_parts = preg_split('/[\s\/\-_]+/', trim($color_clean));
        $valid_color_words = [];
        foreach ($color_parts as $cw) {
            $cleaned_w = preg_replace('/[^A-Za-z0-9]/', '', $cw);
            if (!empty($cleaned_w) && !in_array(strtolower($cleaned_w), ['and', 'with', 'or'])) {
                $valid_color_words[] = strtoupper($cleaned_w);
            }
        }

        $num_c_words = count($valid_color_words);
        if ($num_c_words === 0) {
            $c = 'COL';
        } elseif ($num_c_words === 1) {
            $c = substr($valid_color_words[0], 0, 4);
        } elseif ($num_c_words === 2) {
            $c = substr($valid_color_words[0], 0, 2) . substr($valid_color_words[1], 0, 2);
        } elseif ($num_c_words === 3) {
            $c = substr($valid_color_words[0], 0, 1) . substr($valid_color_words[1], 0, 1) . substr($valid_color_words[2], 0, 2);
        } else {
            $c = '';
            foreach ($valid_color_words as $vw) {
                $c .= substr($vw, 0, 1);
            }
            $c = substr($c, 0, 4);
        }

        // Product ID suffix (padded to 4 digits, e.g. 0042)
        $id_suffix = str_pad((string)(int)$product_id, 4, '0', STR_PAD_LEFT);

        $base_sku = "$b-$prod_code-$s-$c-$id_suffix";
        $sku = $base_sku;
        $counter = 2;

        // Database uniqueness guarantee
        if ($conn) {
            try {
                $stmt = $conn->prepare("SELECT COUNT(*) FROM product_variants WHERE SKU = ?");
                while (true) {
                    $stmt->execute([$sku]);
                    if ((int)$stmt->fetchColumn() === 0) {
                        break;
                    }
                    $sku = $base_sku . '-' . $counter;
                    $counter++;
                }
            } catch (Exception $e) {}
        }

        return $sku;
    }
}
?>