<?php
session_start();
if (!isset($_SESSION['User_id'])) {
    header("Location: login.php");
    exit;
}

require_once "config.php";
require_once "includes/barcode_helpers.php";
$db = new Database();
$conn = $db->getConnection();

$User_id = $_SESSION['User_id'];
$Role = $_SESSION['Role'] ?? 'ADMIN';
$First_Name = $_SESSION['First_Name'] ?? '';

checkAccess(['ADMIN', 'INVENTORY_STAFF', 'CASHIER']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $postMaxSize = trim((string) ini_get('post_max_size'));
    if (preg_match('/^(\d+(?:\.\d+)?)\s*([KMG]?)B?$/i', $postMaxSize, $postMaxMatch)) {
        $postMaxBytes = (float) $postMaxMatch[1];
        $postMaxUnit = strtoupper($postMaxMatch[2]);
        $postMaxBytes *= $postMaxUnit === 'G' ? 1024 * 1024 * 1024 : ($postMaxUnit === 'M' ? 1024 * 1024 : ($postMaxUnit === 'K' ? 1024 : 1));
        if ($postMaxBytes > 0 && (int) $_SERVER['CONTENT_LENGTH'] > $postMaxBytes) {
            header('Location: inventory.php?error=' . urlencode('The selected photos exceed the hosting upload limit. Reduce the image sizes or ask your hosting provider to increase post_max_size.'));
            exit;
        }
    }
}

if (($_GET['ajax'] ?? '') === 'check_supplier_field') {
    header('Content-Type: application/json');
    $field = $_GET['field'] ?? '';
    $value = trim($_GET['value'] ?? '');
    if (!in_array($field, ['name', 'email'], true) || $value === '') {
        echo json_encode(['available' => false, 'message' => 'Enter a value to check.']);
        exit;
    }

    try {
        $column = $field === 'name' ? 'Supplier_Name' : 'Email';
        $stmt = $conn->prepare("SELECT 1 FROM supplier WHERE LOWER(TRIM($column)) = LOWER(TRIM(?)) LIMIT 1");
        $stmt->execute([$value]);
        echo json_encode(['available' => !$stmt->fetchColumn()]);
    } catch (PDOException $e) {
        error_log('Inventory supplier uniqueness check failed: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['available' => false, 'message' => 'Unable to verify uniqueness right now.']);
    }
    exit;
}

// Ensure per-supplier stock tracking table exists and is bootstrapped
ensureSupplierInventoryTable($conn);

require_once "includes/variant_images_migration.php";

if (!function_exists('generateUniqueCodeName')) {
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

function findVariantBySku($conn, $sku, $ignore_variant_id = null)
{
    $sql = "SELECT Variant_ID FROM product_variants WHERE SKU = ?";
    $params = [$sku];
    if ($ignore_variant_id !== null) {
        $sql .= " AND Variant_ID != ?";
        $params[] = $ignore_variant_id;
    }
    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    return (int) $stmt->fetchColumn();
}

function findVariantByBarcode($conn, $barcode, $ignore_variant_id = null)
{
    $sql = "SELECT Variant_ID FROM product_variants WHERE Barcode = ?";
    $params = [$barcode];
    if ($ignore_variant_id !== null) {
        $sql .= " AND Variant_ID != ?";
        $params[] = $ignore_variant_id;
    }
    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    return (int) $stmt->fetchColumn();
}

function getVariantDuplicateError($conn, $sku, $barcode, $ignore_variant_id = null)
{
    if (!empty($sku)) {
        $existing_id = findVariantBySku($conn, $sku, $ignore_variant_id);
        if ($existing_id) {
            return "SKU '$sku' already exists for another variant.";
        }
    }

    if (!empty($barcode)) {
        $existing_id = findVariantByBarcode($conn, $barcode, $ignore_variant_id);
        if ($existing_id) {
            return "Barcode '$barcode' already exists for another variant.";
        }
    }

    return null;
}

function inventoryValidateUploadedImage(array $file, string $label): string
{
    $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($uploadError !== UPLOAD_ERR_OK) {
        if ($uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE) {
            throw new Exception("$label exceeds the hosting upload size limit.");
        }
        if ($uploadError === UPLOAD_ERR_PARTIAL) {
            throw new Exception("$label upload was incomplete. Please try again.");
        }
        if ($uploadError === UPLOAD_ERR_NO_TMP_DIR || $uploadError === UPLOAD_ERR_CANT_WRITE) {
            throw new Exception("$label could not be saved by the server. Please contact the hosting provider.");
        }
        throw new Exception("Unable to upload $label. Please select the image again.");
    }

    if ((int) ($file['size'] ?? 0) > 5 * 1024 * 1024) {
        throw new Exception("$label must be no larger than 5 MB.");
    }

    $imageInfo = @getimagesize($file['tmp_name'] ?? '');
    $imageExtensions = [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG => 'png',
    ];
    $imageType = is_array($imageInfo) ? ($imageInfo[2] ?? 0) : 0;
    if (!isset($imageExtensions[$imageType])) {
        throw new Exception("$label must be a valid JPG/JPEG or PNG image no larger than 5 MB.");
    }

    return $imageExtensions[$imageType];
}

function inventoryEnsureUploadDirectory(string $directory, string $label): void
{
    if (!is_dir($directory) && !@mkdir($directory, 0755, true) && !is_dir($directory)) {
        throw new Exception("The server could not create the $label upload folder. Please contact the hosting provider.");
    }
    if (!is_writable($directory)) {
        throw new Exception("The server cannot write to the $label upload folder. Please contact the hosting provider.");
    }
}

// ========== VARIANT FULL INFO AJAX ==========
if (isset($_GET['action']) && $_GET['action'] == 'get_variant_full_info') {
    $variant_id = intval($_GET['variant_id'] ?? 0);
    $stmt = $conn->prepare("
        SELECT 
            p.Product_ID, p.Product_Name, p.Category_ID, p.Image_Path AS Product_Image,
            pv.SKU, pv.Image AS Variant_Image, pv.Barcode, pv.Size_ID, pv.Color_ID,
            COALESCE(
                (SELECT act.Supplier_ID FROM activity_details ad JOIN activity act ON ad.Activity_ID = act.Activity_ID WHERE ad.Variant_ID = pv.Variant_ID AND act.Supplier_ID IS NOT NULL AND act.Supplier_ID > 0 ORDER BY act.Activity_ID DESC LIMIT 1),
                (SELECT po.Supplier_ID FROM purchase_orders po WHERE po.Variant_ID = pv.Variant_ID ORDER BY po.Purchase_Order_ID DESC LIMIT 1)
            ) AS Supplier_ID,
            s.Size, c.Color_Name,
            COALESCE(
                (SELECT sup.Supplier_Name FROM activity_details ad JOIN activity act ON ad.Activity_ID = act.Activity_ID JOIN supplier sup ON act.Supplier_ID = sup.Supplier_ID WHERE ad.Variant_ID = pv.Variant_ID AND act.Supplier_ID IS NOT NULL AND act.Supplier_ID > 0 ORDER BY act.Activity_ID DESC LIMIT 1),
                (SELECT s2.Supplier_Name FROM purchase_orders po2 JOIN supplier s2 ON po2.Supplier_ID = s2.Supplier_ID WHERE po2.Variant_ID = pv.Variant_ID ORDER BY po2.Purchase_Order_ID DESC LIMIT 1),
                'None / Unassigned'
            ) AS Supplier_Name,
            COALESCE(i.Quantity_In_Stock, 0) AS current_stock
        FROM product_variants pv 
        JOIN products p ON pv.Product_ID = p.Product_ID 
        LEFT JOIN sizes s ON pv.Size_ID = s.Size_ID
        LEFT JOIN colors c ON pv.Color_ID = c.Color_ID
        LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
        WHERE pv.Variant_ID = ?
    ");
    $stmt->execute([$variant_id]);
    $data = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($data) {
        $stmtImg = $conn->prepare("SELECT Image_ID, Image_Path FROM variant_images WHERE Variant_ID = ? ORDER BY Sort_Order ASC, Image_ID ASC");
        $stmtImg->execute([$variant_id]);
        $data['additional_images'] = $stmtImg->fetchAll(PDO::FETCH_ASSOC);

        // Fetch per-supplier stock breakdown from supplier_inventory (accurate ledger)
        $supBreakdownStmt = $conn->prepare("
            SELECT si.Supplier_ID, s.Supplier_Name, si.Quantity AS available_qty
            FROM supplier_inventory si
            JOIN supplier s ON si.Supplier_ID = s.Supplier_ID
            WHERE si.Variant_ID = ?
            ORDER BY si.Quantity DESC, s.Supplier_Name
        ");
        $supBreakdownStmt->execute([$variant_id]);
        $data['supplier_breakdown'] = $supBreakdownStmt->fetchAll(PDO::FETCH_ASSOC);

        // Fetch all variants for this product with their current stock and supplier breakdown
        $prodVariantsStmt = $conn->prepare("
            SELECT
                pv.Variant_ID, pv.SKU, pv.Barcode,
                sz.Size, col.Color_Name,
                COALESCE(i.Quantity_In_Stock, 0) AS Quantity_In_Stock,
                COALESCE(
                    (SELECT act.Supplier_ID FROM activity_details ad JOIN activity act ON ad.Activity_ID = act.Activity_ID WHERE ad.Variant_ID = pv.Variant_ID AND act.Supplier_ID IS NOT NULL AND act.Supplier_ID > 0 ORDER BY act.Activity_ID DESC LIMIT 1),
                    (SELECT po.Supplier_ID FROM purchase_orders po WHERE po.Variant_ID = pv.Variant_ID ORDER BY po.Purchase_Order_ID DESC LIMIT 1),
                    0
                ) AS Supplier_ID,
                COALESCE(
                    (SELECT sup.Supplier_Name FROM activity_details ad JOIN activity act ON ad.Activity_ID = act.Activity_ID JOIN supplier sup ON act.Supplier_ID = sup.Supplier_ID WHERE ad.Variant_ID = pv.Variant_ID AND act.Supplier_ID IS NOT NULL AND act.Supplier_ID > 0 ORDER BY act.Activity_ID DESC LIMIT 1),
                    (SELECT s2.Supplier_Name FROM purchase_orders po2 JOIN supplier s2 ON po2.Supplier_ID = s2.Supplier_ID WHERE po2.Variant_ID = pv.Variant_ID ORDER BY po2.Purchase_Order_ID DESC LIMIT 1),
                    'None / Unassigned'
                ) AS Supplier_Name
            FROM product_variants pv
            LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
            LEFT JOIN colors col ON pv.Color_ID = col.Color_ID
            LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
            WHERE pv.Product_ID = ?
            ORDER BY pv.Variant_ID ASC
        ");
        $prodVariantsStmt->execute([$data['Product_ID']]);
        $allVariants = $prodVariantsStmt->fetchAll(PDO::FETCH_ASSOC);

        // Enrich each variant with its per-supplier breakdown from supplier_inventory
        $supVarStmt = $conn->prepare("
            SELECT si.Supplier_ID, s.Supplier_Name, si.Quantity AS available_qty
            FROM supplier_inventory si
            JOIN supplier s ON si.Supplier_ID = s.Supplier_ID
            WHERE si.Variant_ID = ?
            ORDER BY si.Quantity DESC, s.Supplier_Name
        ");
        foreach ($allVariants as &$av) {
            $supVarStmt->execute([$av['Variant_ID']]);
            $av['supplier_breakdown'] = $supVarStmt->fetchAll(PDO::FETCH_ASSOC);
        }
        unset($av);

        $data['all_product_variants'] = $allVariants;
    }

    echo json_encode($data ? $data : ['error' => 'Not found']);
    exit;
}

// ========== GET PRODUCTS LIST AJAX (for Add Product searchable dropdown) ==========
if (isset($_GET['action']) && $_GET['action'] == 'get_products_list') {
    $stmt = $conn->query("
        SELECT p.Product_ID, p.Product_Name, p.Brand, p.Category_ID, p.Cost_Price, p.Selling_Price, p.Image_Path,
               c.Category_Name,
               COALESCE(
                   (SELECT act.Supplier_ID FROM activity_details ad JOIN activity act ON ad.Activity_ID = act.Activity_ID
                    WHERE act.Supplier_ID IS NOT NULL AND act.Supplier_ID > 0
                    AND ad.Variant_ID IN (SELECT Variant_ID FROM product_variants WHERE Product_ID = p.Product_ID)
                    ORDER BY act.Activity_ID DESC LIMIT 1),
                   0
               ) AS Supplier_ID
        FROM products p
        JOIN category c ON p.Category_ID = c.Category_ID
        WHERE p.Status = 'ACTIVE'
        ORDER BY p.Product_Name ASC
        LIMIT 500
    ");
    $products_list = $stmt->fetchAll(PDO::FETCH_ASSOC);
    header('Content-Type: application/json');
    echo json_encode($products_list);
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'match_existing_product') {
    header('Content-Type: application/json');
    $productName = trim($_GET['product_name'] ?? '');
    $brandName = trim($_GET['brand'] ?? '');
    if ($productName === '' || $brandName === '') {
        echo json_encode(['product' => null]);
        exit;
    }

    try {
        $stmt = $conn->prepare("
            SELECT p.Product_ID, p.Product_Name, p.Brand, p.Category_ID, p.Cost_Price, p.Selling_Price, p.Image_Path,
                   COALESCE(
                       (SELECT act.Supplier_ID FROM activity_details ad JOIN activity act ON ad.Activity_ID = act.Activity_ID
                        WHERE act.Supplier_ID IS NOT NULL AND act.Supplier_ID > 0
                        AND ad.Variant_ID IN (SELECT Variant_ID FROM product_variants WHERE Product_ID = p.Product_ID)
                        ORDER BY act.Activity_ID DESC LIMIT 1),
                       0
                   ) AS Supplier_ID
            FROM products p
            WHERE p.Status = 'ACTIVE'
              AND LOWER(TRIM(p.Product_Name)) = LOWER(TRIM(?))
              AND LOWER(TRIM(p.Brand)) = LOWER(TRIM(?))
            ORDER BY p.Product_ID ASC
            LIMIT 1
        ");
        $stmt->execute([$productName, $brandName]);
        echo json_encode(['product' => $stmt->fetch(PDO::FETCH_ASSOC) ?: null]);
    } catch (PDOException $e) {
        error_log('Inventory exact product match failed: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['error' => 'Unable to check for an existing product right now.']);
    }
    exit;
}

// ========== VARIANT IMAGES AJAX ==========
if (isset($_GET['action'])) {
    if ($_GET['action'] == 'get_variant_images') {
        $variant_id = $_GET['variant_id'] ?? 0;
        $stmt = $conn->prepare("SELECT Image_ID, Image_Path FROM variant_images WHERE Variant_ID = ? ORDER BY Sort_Order ASC");
        $stmt->execute([$variant_id]);
        echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC));
        exit;
    }
    if ($_GET['action'] == 'upload_variant_images' && $_SERVER['REQUEST_METHOD'] == 'POST') {
        $variant_id = intval($_POST['variant_id'] ?? 0);
        if (!$variant_id) {
            echo json_encode(['success' => false, 'error' => 'Invalid variant ID']);
            exit;
        }

        $uploaded_images = [];
        if (isset($_FILES['variant_images']) && is_array($_FILES['variant_images']['name'])) {
            $upload_dir = __DIR__ . '/uploads/products/variants/';
            inventoryEnsureUploadDirectory($upload_dir, 'variant image');

            $file_count = count($_FILES['variant_images']['name']);
            for ($f = 0; $f < $file_count; $f++) {
                $file = [
                    'error' => $_FILES['variant_images']['error'][$f] ?? UPLOAD_ERR_NO_FILE,
                    'size' => $_FILES['variant_images']['size'][$f] ?? 0,
                    'tmp_name' => $_FILES['variant_images']['tmp_name'][$f] ?? '',
                ];
                try {
                    $file_ext = inventoryValidateUploadedImage($file, 'Additional variant image');
                } catch (Exception $e) {
                    http_response_code(400);
                    header('Content-Type: application/json');
                    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
                    exit;
                }
                $file_name = 'variant_' . $variant_id . '_' . time() . '_' . rand(1000, 9999) . '.' . $file_ext;
                $file_path = $upload_dir . $file_name;

                if (move_uploaded_file($file['tmp_name'], $file_path)) {
                    $uploaded_images[] = 'uploads/products/variants/' . $file_name;
                }
            }
        }

        if (!empty($uploaded_images)) {
            $maxSort = $conn->prepare("SELECT COALESCE(MAX(Sort_Order), -1) + 1 FROM variant_images WHERE Variant_ID = ?");
            $maxSort->execute([$variant_id]);
            $sortStart = (int) $maxSort->fetchColumn();

            $insertStmt = $conn->prepare("INSERT INTO variant_images (Variant_ID, Image_Path, Sort_Order) VALUES (?, ?, ?)");
            foreach ($uploaded_images as $idx => $imgPath) {
                $insertStmt->execute([$variant_id, $imgPath, $sortStart + $idx]);
            }
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'error' => 'No valid images uploaded']);
        }
        exit;
    }
    if ($_GET['action'] == 'delete_variant_image') {
        $image_id = $_GET['image_id'] ?? 0;
        $stmt = $conn->prepare("SELECT Image_Path FROM variant_images WHERE Image_ID = ?");
        $stmt->execute([$image_id]);
        $path = $stmt->fetchColumn();
        if ($path) {
            $abs_path = __DIR__ . '/' . $path;
            if (file_exists($abs_path))
                unlink($abs_path);
            $conn->prepare("DELETE FROM variant_images WHERE Image_ID = ?")->execute([$image_id]);
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Image not found']);
        }
        exit;
    }
}

// ========== VARIANT HISTORY AJAX (Added for Stock History) ==========
if (isset($_GET['action']) && $_GET['action'] == 'variant_history') {
    $variant_id = $_GET['variant_id'] ?? 0;

    // Get product/sku details
    $stmt = $conn->prepare("SELECT p.Product_Name, pv.SKU FROM product_variants pv JOIN products p ON pv.Product_ID = p.Product_ID WHERE pv.Variant_ID = ?");
    $stmt->execute([$variant_id]);
    $prod = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$prod) {
        echo "<div style='padding:20px; text-align:center; color:#e74c3c;'>Variant not found.</div>";
        exit;
    }

    // ---- Regular activity history ----
    $histStmt = $conn->prepare("
        SELECT 
            t.Transaction_Date AS sort_date,
            t.Transaction_Date, 
            t.Activity_Type, 
            t.Activity_Number, 
            t.is_Online,
            t.Status AS Activity_Status,
            td.Quantity, 
            td.Previous_Stock, 
            td.New_Stock, 
            u.First_Name AS User_First_Name, 
            u.Last_Name AS User_Last_Name,
            hu.First_Name AS Handler_First_Name,
            hu.Last_Name AS Handler_Last_Name,
            s.Status AS Sale_Status,
            sup.Supplier_Name,
            t.Notes,
            'ACTIVITY' AS record_source,
            NULL AS rtv_status,
            NULL AS rtv_id
        FROM activity_details td
        JOIN activity t ON td.Activity_ID = t.Activity_ID
        LEFT JOIN users u ON t.Processed_By = u.User_ID
        LEFT JOIN sales s ON t.Activity_Number = s.Transaction_Number
        LEFT JOIN users hu ON COALESCE(s.Handled_By, t.Approved_By, s.User_ID) = hu.User_ID
        LEFT JOIN supplier sup ON t.Supplier_ID = sup.Supplier_ID
        WHERE td.Variant_ID = ? AND td.Activity_ID != 0

        UNION ALL

        -- RTV records via activity_details (Activity_ID = 0)
        SELECT
            r.Created_At AS sort_date,
            r.Created_At AS Transaction_Date,
            'RTV' AS Activity_Type,
            r.rtv_id AS Activity_Number,
            'No' AS is_Online,
            r.Status AS Activity_Status,
            ad.Quantity,
            ad.Previous_Stock,
            ad.New_Stock,
            u.First_Name AS User_First_Name,
            u.Last_Name AS User_Last_Name,
            NULL AS Handler_First_Name,
            NULL AS Handler_Last_Name,
            NULL AS Sale_Status,
            sup.Supplier_Name,
            r.Reason AS Notes,
            'RTV' AS record_source,
            r.Status AS rtv_status,
            r.rtv_id AS rtv_id
        FROM activity_details ad
        JOIN rtv_records r ON ad.rtv_ID = r.rtv_id
        LEFT JOIN users u ON r.Processor = u.First_Name OR CONCAT(u.First_Name, ' ', u.Last_Name) = r.Processor
        LEFT JOIN supplier sup ON r.Supplier_ID = sup.Supplier_ID
        WHERE ad.Variant_ID = ? AND ad.Activity_ID = 0

        ORDER BY sort_date DESC, Activity_Number DESC
    ");
    $histStmt->execute([$variant_id, $variant_id]);
    $history = $histStmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($history)) {
        echo "<div style='padding:20px; text-align:center; color:var(--text-secondary,#aaa);'>No stock history found for this variant in transactions.</div>";
    } else {
        echo "<div style='overflow-x: auto;'>";
        echo "<table style='width: 100%; border-collapse: collapse; text-align: left; font-size: 0.9em;'>";
        echo "<thead style='background: rgba(255,255,255,0.03); color: var(--text-secondary,#aaa);'><tr>
                <th style='padding: 10px 12px; border-bottom: 1px solid rgba(255,255,255,0.1);'>DATE</th>
                <th style='padding: 10px 12px; border-bottom: 1px solid rgba(255,255,255,0.1);'>TYPE</th>
                <th style='padding: 10px 12px; border-bottom: 1px solid rgba(255,255,255,0.1);'>TRANS #</th>
                <th style='padding: 10px 12px; border-bottom: 1px solid rgba(255,255,255,0.1);'>PREV STOCK</th>
                <th style='padding: 10px 12px; border-bottom: 1px solid rgba(255,255,255,0.1);'>QTY CHANGED</th>
                <th style='padding: 10px 12px; border-bottom: 1px solid rgba(255,255,255,0.1);'>NEW STOCK</th>
                <th style='padding: 10px 12px; border-bottom: 1px solid rgba(255,255,255,0.1);'>PROCESSED BY</th>
              </tr></thead>";
        echo "<tbody>";
        foreach ($history as $h) {
            $actType = trim($h['Activity_Type']);
            $recordSource = $h['record_source'] ?? 'ACTIVITY';

            $typeClass = 'color: #3498db;';
            if ($actType == 'PURCHASE' || $actType == 'Stock Addition' || $actType == 'ADD PRODUCT' || $actType == 'RETURN_SUPPLIER') {
                $typeClass = 'color: #2ecc71;';
            } elseif ($actType == 'SALE') {
                $typeClass = 'color: #e74c3c;';
            } elseif ($actType == 'ADJUSTMENT') {
                $typeClass = 'color: #f39c12;';
            } elseif ($actType == 'RTV') {
                $typeClass = 'color: #9b59b6;';
            }

            // Determine display for quantity change
            $qtyDiff = $h['New_Stock'] - $h['Previous_Stock'];
            if ($qtyDiff > 0) {
                $qtyDisplay = "<span style='color:#2ecc71'>+" . $qtyDiff . "</span>";
            } elseif ($qtyDiff < 0) {
                $qtyDisplay = "<span style='color:#e74c3c'>" . $qtyDiff . "</span>";
            } else {
                if ($actType == 'ADD PRODUCT' || $actType == 'Stock Addition' || $actType == 'PURCHASE' || $actType == 'RETURN_SUPPLIER') {
                    $qtyDisplay = "<span style='color:#2ecc71'>+" . abs($h['Quantity']) . "</span>";
                } elseif ($actType == 'SALE' || $actType == 'ADJUSTMENT') {
                    $qtyDisplay = "<span style='color:#e74c3c'>-" . abs($h['Quantity']) . "</span>";
                } elseif ($actType == 'RTV') {
                    $qtyDisplay = "<span style='color:#9b59b6'>-" . abs($h['Quantity']) . "</span>";
                } else {
                    $qtyDisplay = "0";
                }
            }

            // Determine Processed By
            if ($recordSource === 'RTV') {
                $rtvStatusRaw = strtoupper($h['rtv_status'] ?? '');
                $rtvStatusColors = [
                    'PENDING' => '#f39c12',
                    'APPROVED' => '#3498db',
                    'RETURNED' => '#2ecc71',
                    'COMPLETED' => '#2ecc71',
                    'REJECTED' => '#e74c3c',
                ];
                $rtvColor = $rtvStatusColors[$rtvStatusRaw] ?? '#aaa';
                $processedBy = htmlspecialchars($h['User_First_Name'] . ' ' . $h['User_Last_Name']);
                if (empty(trim($processedBy))) {
                    $processedBy = '<span style="opacity:0.6; font-style:italic;">System</span>';
                }
                // Show RTV status badge next to processor
                $processedBy .= " <span style='font-size:0.78em; font-weight:700; color:$rtvColor; margin-left:4px;'>[$rtvStatusRaw]</span>";
            } else {
                $isOnline = ($h['is_Online'] === 'Yes' || stripos($h['Notes'] ?? '', 'online') !== false);
                $orderStatus = strtolower(trim($h['Sale_Status'] ?: ($h['Activity_Status'] ?? '')));

                $userFullName = trim(($h['User_First_Name'] ?? '') . ' ' . ($h['User_Last_Name'] ?? ''));
                $handlerFullName = trim(($h['Handler_First_Name'] ?? '') . ' ' . ($h['Handler_Last_Name'] ?? ''));
                $staffAssigned = !empty($userFullName) ? $userFullName : $handlerFullName;

                if ($isOnline) {
                    if ($orderStatus === 'payment verification' || $orderStatus === 'pending payment' || $orderStatus === 'pending') {
                        if (!empty($staffAssigned)) {
                            $processedBy = htmlspecialchars($staffAssigned);
                        } else {
                            $processedBy = '<span style="color:#f39c12; font-weight:600; font-style:italic;">Pending</span>';
                        }
                    } else {
                        if (!empty($staffAssigned)) {
                            $processedBy = htmlspecialchars($staffAssigned);
                        } else {
                            $processedBy = '<span style="color:#f39c12; font-weight:600; font-style:italic;">Pending</span>';
                        }
                    }
                } else {
                    if (!empty($staffAssigned)) {
                        $processedBy = htmlspecialchars($staffAssigned);
                    } elseif (!empty($h['Supplier_Name'])) {
                        $processedBy = htmlspecialchars($h['Supplier_Name']);
                    } else {
                        $processedBy = '<span style="opacity:0.6; font-style:italic;">System</span>';
                    }
                }
            }

            $displayType = $actType == 'ADJUSTMENT' ? 'DAMAGED' : ($actType == 'RETURN_SUPPLIER' ? 'RTV REJECTED' : $actType);

            // RTV row styling — slightly tinted background
            $rowStyle = ($recordSource === 'RTV')
                ? "border-bottom: 1px solid rgba(155,89,182,0.2); background: rgba(155,89,182,0.04);"
                : "border-bottom: 1px solid rgba(255,255,255,0.06);";

            echo "<tr style='$rowStyle'>";
            echo "<td style='padding: 10px 12px;'>" . date('M d, Y h:i A', strtotime($h['Transaction_Date'])) . "</td>";
            echo "<td style='padding: 10px 12px; font-weight: bold; $typeClass'>" . htmlspecialchars($displayType) . "</td>";
            // For RTV show RTV-XXXX format
            if ($recordSource === 'RTV') {
                echo "<td style='padding: 10px 12px; font-size: 0.9em; font-family: monospace;'>RTV-" . str_pad($h['Activity_Number'], 4, '0', STR_PAD_LEFT) . "</td>";
            } else {
                echo "<td style='padding: 10px 12px; font-size: 0.9em; font-family: monospace;'>" . htmlspecialchars($h['Activity_Number']) . "</td>";
            }
            echo "<td style='padding: 10px 12px;'>" . $h['Previous_Stock'] . "</td>";
            echo "<td style='padding: 10px 12px; font-weight: bold;'>" . $qtyDisplay . "</td>";
            echo "<td style='padding: 10px 12px; font-weight: bold;'>" . $h['New_Stock'] . "</td>";
            echo "<td style='padding: 10px 12px;'>" . $processedBy . "</td>";
            echo "</tr>";
            if (!empty($h['Notes'])) {
                $noteLabel = ($recordSource === 'RTV') ? 'Reason' : 'Notes';
                echo "<tr style='$rowStyle'><td colspan='7' style='padding: 6px 12px 12px; font-size: 0.85em; color: var(--text-secondary,#aaa); font-style: italic;'>$noteLabel: " . nl2br(htmlspecialchars($h['Notes'])) . "</td></tr>";
            }
        }
        echo "</tbody></table></div>";
    }
    exit;
}

// Handle success/error messages
$success_msg = $_GET['success'] ?? '';
$error_msg = $_GET['error'] ?? '';

// SOD Lock: Block MODIFICATIONS if SOD is not completed for today
$sod_missing = !isSODCompleted($conn);
if ($_SERVER['REQUEST_METHOD'] == 'POST' && $sod_missing) {
    // Check if it's an AJAX request
    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') {
        echo json_encode(['success' => false, 'message' => "Start of Day (SOD) is required before processing any transactions."]);
    } else {
        header("Location: audit.php?type=SOD");
    }
    exit;
}

// Prevent modifications by CASHIER
if ($Role == 'CASHIER' && $_SERVER['REQUEST_METHOD'] == 'POST') {
    header("Location: inventory.php?error=Unauthorized action");
    exit;
}

// ========== ADD NEW PRODUCT ACTIONS (Admin/Staff) ==========
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_product' && $Role != 'CASHIER') {
    $name = trim($_POST['product_name'] ?? '');
    $brand = trim($_POST['brand'] ?? '');
    $cat_id = $_POST['category_id'] ?? '';
    $new_category = trim($_POST['new_category'] ?? '');
    $supplier_id = $_POST['supplier_id'] ?? '';
    $new_supplier_name = trim($_POST['new_supplier_name'] ?? '');
    $new_supplier_contact = trim($_POST['new_supplier_contact'] ?? '');
    $new_supplier_email = trim($_POST['new_supplier_email'] ?? '');
    $new_supplier_address = trim($_POST['new_supplier_address'] ?? '');
    $cost = floatval($_POST['cost_price'] ?? 0);
    $selling = floatval($_POST['selling_price'] ?? 0);
    $product_image_url = trim($_POST['product_image_url'] ?? '');

    $variants = $_POST['variants'] ?? [];

    // Ensure Image column exists OUTSIDE the transaction
    try {
        $conn->exec("ALTER TABLE product_variants ADD COLUMN IF NOT EXISTS Image VARCHAR(255) NULL");
    } catch (Exception $e) {
    }

    if (empty($variants) || !is_array($variants)) {
        header("Location: inventory.php?error=No variants submitted.");
        exit;
    }

    // If supplier_id or category_id is missing (e.g. disabled field during submission), attempt to auto-resolve from existing barcodes
    if (empty($supplier_id) || empty($cat_id)) {
        $checkPreStmt = $conn->prepare("
            SELECT p.Category_ID,
                   COALESCE(
                       (SELECT act.Supplier_ID FROM activity_details ad JOIN activity act ON ad.Activity_ID = act.Activity_ID WHERE ad.Variant_ID = pv.Variant_ID AND act.Supplier_ID IS NOT NULL AND act.Supplier_ID > 0 ORDER BY act.Activity_ID DESC LIMIT 1),
                       (SELECT po.Supplier_ID FROM purchase_orders po WHERE po.Variant_ID = pv.Variant_ID ORDER BY po.Purchase_Order_ID DESC LIMIT 1)
                   ) AS Resolved_Supplier_ID
            FROM product_variants pv 
            JOIN products p ON pv.Product_ID = p.Product_ID 
            WHERE pv.Barcode = ? LIMIT 1
        ");
        foreach ($variants as $v) {
            $bc = trim($v['barcode'] ?? '');
            if ($bc) {
                $checkPreStmt->execute([$bc]);
                if ($existingMeta = $checkPreStmt->fetch(PDO::FETCH_ASSOC)) {
                    if (empty($supplier_id) && !empty($existingMeta['Resolved_Supplier_ID'])) {
                        $supplier_id = $existingMeta['Resolved_Supplier_ID'];
                    }
                    if (empty($cat_id) && !empty($existingMeta['Category_ID'])) {
                        $cat_id = $existingMeta['Category_ID'];
                    }
                    if (!empty($supplier_id) && !empty($cat_id)) {
                        break;
                    }
                }
            }
        }
    }

    // Server-side validation for ADD_NEW Category
    if ($cat_id === 'ADD_NEW' && empty($new_category)) {
        header("Location: inventory.php?error=" . urlencode("Please enter a name for the new category."));
        exit;
    }

    // Server-side validation for Supplier
    if (empty($supplier_id)) {
        header("Location: inventory.php?error=" . urlencode("Please select a supplier for the product."));
        exit;
    }
    if ($supplier_id === 'ADD_NEW') {
        if (empty($new_supplier_name)) {
            header("Location: inventory.php?error=" . urlencode("Supplier name is required when adding a new supplier."));
            exit;
        }
        if (empty($new_supplier_contact)) {
            header("Location: inventory.php?error=" . urlencode("Supplier contact number is required when adding a new supplier."));
            exit;
        }
        if (!preg_match('/^639\d{9}$/', $new_supplier_contact)) {
            header("Location: inventory.php?error=" . urlencode("Contact number must start with 639 and be exactly 12 digits (e.g. 639XXXXXXXXX)."));
            exit;
        }
        if (empty($new_supplier_email)) {
            header("Location: inventory.php?error=" . urlencode("Supplier email is required when adding a new supplier."));
            exit;
        }
        if (!filter_var($new_supplier_email, FILTER_VALIDATE_EMAIL)
            || !preg_match('/@(gmail|yahoo)\.com$/i', $new_supplier_email)) {
            header("Location: inventory.php?error=" . urlencode("Supplier email must be a valid @gmail.com or @yahoo.com address."));
            exit;
        }
        if (empty($new_supplier_address)) {
            header("Location: inventory.php?error=" . urlencode("Supplier address is required when adding a new supplier."));
            exit;
        }

        $duplicateNameStmt = $conn->prepare("SELECT 1 FROM supplier WHERE LOWER(TRIM(Supplier_Name)) = LOWER(TRIM(?)) LIMIT 1");
        $duplicateNameStmt->execute([$new_supplier_name]);
        if ($duplicateNameStmt->fetchColumn()) {
            header("Location: inventory.php?error=" . urlencode("Supplier name already exists."));
            exit;
        }
        $duplicateEmailStmt = $conn->prepare("SELECT 1 FROM supplier WHERE LOWER(TRIM(Email)) = LOWER(TRIM(?)) LIMIT 1");
        $duplicateEmailStmt->execute([$new_supplier_email]);
        if ($duplicateEmailStmt->fetchColumn()) {
            header("Location: inventory.php?error=" . urlencode("Supplier email already exists."));
            exit;
        }
    }

    // Check if category is Sock-Freebies (Freebies can have selling <= cost, e.g. 0.00)
    $is_freebie_cat = false;
    if ($cat_id === 'ADD_NEW') {
        if (stripos($new_category, 'freebie') !== false) {
            $is_freebie_cat = true;
        }
    } elseif (!empty($cat_id)) {
        $catCheckStmt = $conn->prepare("SELECT Category_Name FROM category WHERE Category_ID = ?");
        $catCheckStmt->execute([$cat_id]);
        $cName = (string) $catCheckStmt->fetchColumn();
        if (stripos($cName, 'freebie') !== false) {
            $is_freebie_cat = true;
        }
    }

    // Server-side validation for Cost and Selling Price (exempt for freebies)
    if (!$is_freebie_cat && $selling <= $cost) {
        header("Location: inventory.php?error=" . urlencode("Selling price (₱" . number_format($selling, 2) . ") must be greater than cost price (₱" . number_format($cost, 2) . ")."));
        exit;
    }

    try {
        $productImageUploaded = false;
        if (isset($_FILES['product_image_file']) && $_FILES['product_image_file']['error'] !== UPLOAD_ERR_NO_FILE) {
            $productImageExtension = inventoryValidateUploadedImage($_FILES['product_image_file'], 'Product image');

            $productImageDir = __DIR__ . '/uploads/products/';
            inventoryEnsureUploadDirectory($productImageDir, 'product image');
            $productImageName = 'prod_' . time() . '_' . uniqid() . '.' . $productImageExtension;
            if (!move_uploaded_file($_FILES['product_image_file']['tmp_name'], $productImageDir . $productImageName)) {
                throw new Exception('Unable to save the product image.');
            }
            $product_image_url = 'uploads/products/' . $productImageName;
            $productImageUploaded = true;
        }

        $conn->beginTransaction();

        // 1. Resolve Category
        if ($cat_id === 'ADD_NEW') {
            $findCatStmt = $conn->prepare("SELECT Category_ID FROM category WHERE Category_Name = ?");
            $findCatStmt->execute([$new_category]);
            $existingCatId = $findCatStmt->fetchColumn();
            if ($existingCatId) {
                $cat_id = (int) $existingCatId;
            } else {
                $stmt = $conn->prepare("INSERT INTO category (Category_Name) VALUES (?)");
                $stmt->execute([$new_category]);
                $cat_id = (int) $conn->lastInsertId();
            }
        }

        $is_socks_cat = false;
        if ($cat_id) {
            $catNameStmt = $conn->prepare("SELECT Category_Name FROM category WHERE Category_ID = ?");
            $catNameStmt->execute([$cat_id]);
            $catName = (string) $catNameStmt->fetchColumn();
            if (stripos($catName, 'sock') !== false) {
                $is_socks_cat = true;
            }
        }

        // Resolve Supplier
        if ($supplier_id === 'ADD_NEW') {
            $stmtCheckSup = $conn->prepare("SELECT Supplier_ID FROM supplier WHERE LOWER(TRIM(Supplier_Name)) = LOWER(TRIM(?)) LIMIT 1");
            $stmtCheckSup->execute([$new_supplier_name]);
            $existingSupId = $stmtCheckSup->fetchColumn();
            if ($existingSupId) {
                throw new Exception('Supplier name already exists. Please select the existing supplier.');
            } else {
                $stmtCheckEmail = $conn->prepare("SELECT Supplier_ID FROM supplier WHERE LOWER(TRIM(Email)) = LOWER(TRIM(?)) LIMIT 1");
                $stmtCheckEmail->execute([$new_supplier_email]);
                if ($stmtCheckEmail->fetchColumn()) {
                    throw new Exception('Supplier email already exists.');
                }
                $stmtNewSup = $conn->prepare("INSERT INTO supplier (Supplier_Name, Contact_Number, Email, Address, Is_Active) VALUES (?, ?, ?, ?, 1)");
                $stmtNewSup->execute([$new_supplier_name, $new_supplier_contact, $new_supplier_email, $new_supplier_address]);
                $supplier_id = (int) $conn->lastInsertId();
            }
        } else {
            $supplier_id = intval($supplier_id);
        }

        // 2. Discover Product_ID from selected product or existing barcodes, or Create New Product
        $product_id = null;
        $selected_product_id = !empty($_POST['selected_product_id']) ? intval($_POST['selected_product_id']) : null;
        if ($selected_product_id) {
            $pCheck = $conn->prepare("SELECT Product_ID FROM products WHERE Product_ID = ?");
            $pCheck->execute([$selected_product_id]);
            if ($pCheck->fetchColumn()) {
                $product_id = $selected_product_id;
            }
        }

        if (!$product_id) {
            $existingProductStmt = $conn->prepare("
                SELECT Product_ID, Category_ID
                FROM products
                WHERE Status = 'ACTIVE'
                  AND LOWER(TRIM(Product_Name)) = LOWER(TRIM(?))
                  AND LOWER(TRIM(Brand)) = LOWER(TRIM(?))
                ORDER BY Product_ID ASC
                LIMIT 1
            ");
            $existingProductStmt->execute([$name, $brand]);
            $existingProduct = $existingProductStmt->fetch(PDO::FETCH_ASSOC);
            if ($existingProduct) {
                $product_id = (int) $existingProduct['Product_ID'];
                $cat_id = (int) $existingProduct['Category_ID'];
            }
        }

        $existing_barcodes = [];
        $checkStmt = $conn->prepare("SELECT Variant_ID, Product_ID, Barcode FROM product_variants WHERE Barcode = ?");

        foreach ($variants as $v) {
            $bc = trim($v['barcode'] ?? '');
            if ($bc) {
                $checkStmt->execute([$bc]);
                if ($row = $checkStmt->fetch(PDO::FETCH_ASSOC)) {
                    $existing_barcodes[$bc] = $row;
                    if (!$product_id)
                        $product_id = $row['Product_ID'];
                }
            }
        }

        // Create new Product if no barcodes existed
        if (!$product_id) {
            $code_name = generateUniqueCodeName($conn, $brand, $name);
            $stmt = $conn->prepare("INSERT INTO products (Product_Name, Brand, Category_ID, Cost_Price, Selling_Price, Status, Code_Name, Image_Path) VALUES (?, ?, ?, ?, ?, 'ACTIVE', ?, ?)");
            $stmt->execute([$name, $brand, $cat_id, $cost, $selling, $code_name, $product_image_url]);
            $product_id = $conn->lastInsertId();
        }
        if ($productImageUploaded) {
            $conn->prepare("UPDATE products SET Image_Path = ? WHERE Product_ID = ?")
                ->execute([$product_image_url, $product_id]);
        }

        // 3. Create SINGLE Activity Log for the transaction with determined Activity_Type and Supplier_ID
        $is_existing_stock = !empty($existing_barcodes);
        $has_positive_qty = false;
        foreach ($variants as $v) {
            if (trim($v['barcode'] ?? '') !== '' && intval($v['quantity'] ?? 0) > 0) {
                $has_positive_qty = true;
                break;
            }
        }
        $activity_type = $is_existing_stock ? 'Stock Addition' : 'ADD PRODUCT';
        $trans_number = generateActivityNumber($conn);
        $notes = $is_existing_stock
            ? "[STOCK ADDITION via Modal] Added stock for " . count($variants) . " variant(s)."
            : "[ADD PRODUCT via Modal] Created new product with " . count($variants) . " variant(s).";

        // Existing barcodes with qty 0 add no stock, so no stock-addition log is written.
        if (!$is_existing_stock || $has_positive_qty) {
            $stmt = $conn->prepare("INSERT INTO activity (Activity_Type, Activity_Number, Processed_By, Supplier_ID, Status, Notes) VALUES (?, ?, ?, ?, 'COMPLETED', ?)");
            $stmt->execute([$activity_type, $trans_number, $User_id, $supplier_id, $notes]);
            $activity_id = $conn->lastInsertId();
        } else {
            $activity_id = 0;
        }

        // Helper arrays to cache New Size/Color creations in this loop
        $created_sizes = [];
        $created_colors = [];

        // 4. Process Each Variant
        foreach ($variants as $variantIndex => $v) {
            $bc = trim($v['barcode'] ?? '');
            $qty = intval($v['quantity'] ?? 0);
            if ($qty < 0 || empty($bc))
                continue;

            $img = trim($v['variant_image_url'] ?? '');
            $variantImageUploaded = false;
            if (isset($_FILES['variant_image_files']['error'][$variantIndex])
                && $_FILES['variant_image_files']['error'][$variantIndex] !== UPLOAD_ERR_NO_FILE) {
                $variantImageFile = [
                    'error' => $_FILES['variant_image_files']['error'][$variantIndex],
                    'size' => $_FILES['variant_image_files']['size'][$variantIndex] ?? 0,
                    'tmp_name' => $_FILES['variant_image_files']['tmp_name'][$variantIndex] ?? '',
                ];
                $variantImageExtension = inventoryValidateUploadedImage($variantImageFile, 'Variant image');

                $variantImageDir = __DIR__ . '/uploads/products/variants/';
                inventoryEnsureUploadDirectory($variantImageDir, 'variant image');
                $variantImageName = 'var_' . time() . '_' . uniqid() . '.' . $variantImageExtension;
                if (!move_uploaded_file($variantImageFile['tmp_name'], $variantImageDir . $variantImageName)) {
                    throw new Exception('Unable to save the variant image.');
                }
                $img = 'uploads/products/variants/' . $variantImageName;
                $variantImageUploaded = true;
            }

            if (isset($existing_barcodes[$bc])) {
                // STOCK ADDITION FOR EXISTING VARIANT
                $var_id = $existing_barcodes[$bc]['Variant_ID'];

                if ($variantImageUploaded) {
                    $conn->prepare("UPDATE product_variants SET Image = ? WHERE Variant_ID = ?")
                        ->execute([$img, $var_id]);
                }

                $invStmt = $conn->prepare("SELECT Quantity_In_Stock FROM inventory WHERE Variant_ID = ?");
                $invStmt->execute([$var_id]);
                $invRow = $invStmt->fetch(PDO::FETCH_ASSOC);
                $current_stock = $invRow ? intval($invRow['Quantity_In_Stock']) : 0;
                $new_stock = $current_stock + $qty;

                if ($qty > 0) {
                    if ($invRow) {
                        $conn->prepare("UPDATE inventory SET Quantity_In_Stock = ?, Last_Updated = CURRENT_TIMESTAMP WHERE Variant_ID = ?")->execute([$new_stock, $var_id]);
                    } else {
                        $conn->prepare("INSERT INTO inventory (Variant_ID, Quantity_In_Stock) VALUES (?, ?)")->execute([$var_id, $new_stock]);
                    }

                    // Track per-supplier stock addition
                    if ($supplier_id > 0) {
                        $conn->prepare("
                            INSERT INTO supplier_inventory (Variant_ID, Supplier_ID, Quantity)
                            VALUES (?, ?, ?)
                            ON DUPLICATE KEY UPDATE Quantity = Quantity + VALUES(Quantity), Last_Updated = CURRENT_TIMESTAMP
                        ")->execute([$var_id, $supplier_id, $qty]);
                    }

                    // Tie this stock batch to its acquisition cost so later cost updates
                    // never rewrite this transaction's costing.
                    $conn->prepare("INSERT INTO activity_details (Activity_ID, Variant_ID, Quantity, Previous_Stock, New_Stock, Unit_Price) VALUES (?, ?, ?, ?, ?, ?)")->execute([$activity_id, $var_id, $qty, $current_stock, $new_stock, $cost]);
                }
            } else {
                // ADD ENTIRELY NEW VARIANT
                $s_id = $v['size_id'] ?? '';
                $s_new = trim($v['size_new'] ?? '');
                $c_id = $v['color_id'] ?? '';
                $c_new = trim($v['color_new'] ?? '');

                // Resolve Size ID
                if ($is_socks_cat && !empty($one_size_id)) {
                    $s_id = $one_size_id;
                } elseif ($s_id === 'ADD_NEW') {
                    $s_key = strtolower(trim($s_new));
                    if (isset($created_sizes[$s_key])) {
                        $s_id = $created_sizes[$s_key];
                    } else {
                        $foundS = $conn->prepare("SELECT Size_ID FROM sizes WHERE Size = ? LIMIT 1");
                        $foundS->execute([$s_new]);
                        $foundSizeId = $foundS->fetchColumn();
                        if ($foundSizeId) {
                            $s_id = (int) $foundSizeId;
                        } else {
                            $sStmt = $conn->prepare("INSERT INTO sizes (Size, Size_Unit) VALUES (?, 'US')");
                            $sStmt->execute([$s_new]);
                            $s_id = $conn->lastInsertId();
                        }
                        $created_sizes[$s_key] = $s_id;
                    }
                }

                // Resolve Color ID
                if ($c_id === 'ADD_NEW') {
                    if ($c_new !== '' && !preg_match('/^[A-Za-z][A-Za-z\s\'\-\(\)\.]*$/', $c_new)) {
                        header("Location: inventory.php?error=" . urlencode("Invalid color name. Letters only (no numbers or special characters)."));
                        exit;
                    }
                    $c_key = strtolower(trim($c_new));
                    if (isset($created_colors[$c_key])) {
                        $c_id = $created_colors[$c_key];
                    } else {
                        $foundC = $conn->prepare("SELECT Color_ID FROM colors WHERE Color_Name = ? LIMIT 1");
                        $foundC->execute([$c_new]);
                        $foundColorId = $foundC->fetchColumn();
                        if ($foundColorId) {
                            $c_id = (int) $foundColorId;
                        } else {
                            $cStmt = $conn->prepare("INSERT INTO colors (Color_Name) VALUES (?)");
                            $cStmt->execute([$c_new]);
                            $c_id = $conn->lastInsertId();
                        }
                        $created_colors[$c_key] = $c_id;
                    }
                }

                // Resolve actual Size and Color names for standardized, human-readable SKU
                $size_name = $s_new;
                if (empty($size_name) && !empty($s_id)) {
                    $stmtS = $conn->prepare("SELECT Size FROM sizes WHERE Size_ID = ? LIMIT 1");
                    $stmtS->execute([(int) $s_id]);
                    $size_name = $stmtS->fetchColumn() ?: '';
                }

                $color_name = $c_new;
                if (empty($color_name) && !empty($c_id)) {
                    $stmtC = $conn->prepare("SELECT Color_Name FROM colors WHERE Color_ID = ? LIMIT 1");
                    $stmtC->execute([(int) $c_id]);
                    $color_name = $stmtC->fetchColumn() ?: '';
                }

                $sku = generateSKU($conn, $brand, $name, $size_name, $color_name, $product_id);

                $conn->prepare("INSERT INTO product_variants (Product_ID, Size_ID, Color_ID, SKU, Barcode, Image) VALUES (?, ?, ?, ?, ?, ?)")->execute([$product_id, $s_id, $c_id, $sku, $bc, $img]);
                $var_id = $conn->lastInsertId();

                $conn->prepare("INSERT INTO inventory (Variant_ID, Quantity_In_Stock) VALUES (?, ?) ON DUPLICATE KEY UPDATE Quantity_In_Stock = Quantity_In_Stock + VALUES(Quantity_In_Stock), Last_Updated = CURRENT_TIMESTAMP")->execute([$var_id, $qty]);

                // Track per-supplier stock for new variant
                if ($qty > 0 && $supplier_id > 0) {
                    $conn->prepare("
                        INSERT INTO supplier_inventory (Variant_ID, Supplier_ID, Quantity)
                        VALUES (?, ?, ?)
                        ON DUPLICATE KEY UPDATE Quantity = Quantity + VALUES(Quantity), Last_Updated = CURRENT_TIMESTAMP
                    ")->execute([$var_id, $supplier_id, $qty]);
                }

                // Tie this stock batch to its acquisition cost so later cost updates
                // never rewrite this transaction's costing.
                if ($qty > 0) {
                    $conn->prepare("INSERT INTO activity_details (Activity_ID, Variant_ID, Quantity, Previous_Stock, New_Stock, Unit_Price) VALUES (?, ?, ?, 0, ?, ?)")->execute([$activity_id, $var_id, $qty, $qty, $cost]);
                }
            }
        }

        $conn->commit();
        header("Location: inventory.php?success=" . urlencode("Successfully processed " . count($variants) . " variant(s)."));
        exit;
    } catch (Exception $e) {
        if ($conn->inTransaction()) {
            $conn->rollBack();
        }
        header("Location: inventory.php?error=Error processing variants: " . urlencode($e->getMessage()));
        exit;
    }
}

// ========== PROMOTIONS ACTIONS (Admin Only) ==========
// Run promo maintenance on every page load — auto-deactivates expired promos
// and reverts PROMOTIONAL_PRICE products to their original prices.
runPromoMaintenance($conn);

if ($Role == 'ADMIN') {
    $promoSuccess = '';
    $promoError = '';
    $is_ajax = !empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest';

    // ── Save Promo ───────────────────────────────────────────────────────────
    if (isset($_POST['save_promo'])) {
        try {
            $promo_id = $_POST['promo_id'] ?? null;
            $name = trim($_POST['promo_name']);

            // Discount type: use custom input if "Add new" was selected
            $type_raw = $_POST['discount_type_custom'] ?? ($_POST['discount_type'] ?? '');
            $type = is_array($type_raw)
                ? implode(',', array_map('trim', $type_raw))
                : trim($type_raw);

            $value = floatval($_POST['discount_value'] ?? 0);
            $start_date = $_POST['start_date'] ?? null;
            $start_time = $_POST['start_time'] ?? '00:00';
            $end_date = $_POST['end_date'] ?? null;
            $end_time = $_POST['end_time'] ?? '23:59';
            $product_ids = $_POST['products'] ?? [];
            $product_qtys = $_POST['product_qty'] ?? [];

            // Auto-determine is_active: if end datetime hasn't passed → active; if expired → force inactive
            $now_str = date('Y-m-d H:i:s');
            $end_dt_check = ($end_date && $end_time) ? $end_date . ' ' . $end_time . ':00' : null;
            if ($end_dt_check && $end_dt_check < $now_str) {
                $is_active = 0; // expired — cannot activate
            } elseif ($promo_id) {
                // Editing an existing promo that is still valid → auto-activate
                $is_active = 1;
            } else {
                $is_active = isset($_POST['is_active']) ? 1 : 0;
            }

            // Build datetime strings
            $start_dt = ($start_date && $start_time) ? $start_date . ' ' . $start_time . ':00' : null;
            $end_dt = ($end_date && $end_time) ? $end_date . ' ' . $end_time . ':00' : null;

            // Date/time validation: a new promo must not start in the past, and
            // the end must always be later than the start (date and time).
            // Edits keep a promo's existing (possibly past) start so old promos
            // remain editable, but end > start still applies.
            if (!$promo_id && $start_dt && $start_dt < $now_str) {
                header("Location: inventory.php?filter=promos&error=" . urlencode("Start date/time cannot be in the past."));
                exit;
            }
            if ($start_dt && $end_dt && $end_dt <= $start_dt) {
                header("Location: inventory.php?filter=promos&error=" . urlencode("End date/time must be later than start date/time."));
                exit;
            }

            $normalizedType = strtoupper($type);

            $conn->beginTransaction();

            if ($promo_id) {
                // ── EDIT MODE ────────────────────────────────────────────────
                // Before wiping promotion_products, save any existing Original_Price
                // so we don't lose the true original after re-insert.
                $savedOriginals = [];
                if ($normalizedType === 'PROMOTIONAL_PRICE') {
                    $origFetch = $conn->prepare(
                        "SELECT Variant_ID, Original_Price FROM promotion_products WHERE Promo_ID = ? AND Original_Price IS NOT NULL"
                    );
                    $origFetch->execute([$promo_id]);
                    foreach ($origFetch->fetchAll(PDO::FETCH_ASSOC) as $row) {
                        $savedOriginals[$row['Variant_ID']] = $row['Original_Price'];
                    }
                    // If the promo type is changing away from PROMOTIONAL_PRICE or
                    // variants are being removed, revert those removed variants first
                    $oldVids = $conn->prepare("SELECT Variant_ID FROM promotion_products WHERE Promo_ID = ?");
                    $oldVids->execute([$promo_id]);
                    $oldVidList = array_column($oldVids->fetchAll(PDO::FETCH_ASSOC), 'Variant_ID');
                    $removedVids = array_diff($oldVidList, array_map('intval', $product_ids));
                    if (!empty($removedVids)) {
                        foreach ($removedVids as $rvid) {
                            if (isset($savedOriginals[$rvid])) {
                                $conn->prepare("UPDATE products p JOIN product_variants pv ON p.Product_ID = pv.Product_ID SET p.Selling_Price = ? WHERE pv.Variant_ID = ?")
                                    ->execute([$savedOriginals[$rvid], $rvid]);
                            }
                        }
                    }
                }

                $stmt = $conn->prepare(
                    "UPDATE promotions SET Promo_Name=?, Discount_Type=?, Discount_Value=?,
                     Start_Date=?, Start_DateTime=?, End_Date=?, End_DateTime=?, Is_Active=?
                     WHERE Promo_ID=?"
                );
                $stmt->execute([$name, $type, $value, $start_date, $start_dt, $end_date, $end_dt, $is_active, $promo_id]);
                $conn->prepare("DELETE FROM promotion_products WHERE Promo_ID = ?")->execute([$promo_id]);

            } else {
                // ── CREATE MODE ──────────────────────────────────────────────
                $savedOriginals = [];
                $stmt = $conn->prepare(
                    "INSERT INTO promotions (Promo_Name, Discount_Type, Discount_Value, Start_Date, Start_DateTime, End_Date, End_DateTime, Is_Active)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([$name, $type, $value, $start_date, $start_dt, $end_date, $end_dt, $is_active]);
                $promo_id = $conn->lastInsertId();
            }

            // B1T1 validation: the entered promo quantity N is the number of
            // Buy-1-Take-1 pairs, and each pair consumes 2 units of stock.
            // So N requires 2*N units — this must not exceed available stock.
            if ($normalizedType === 'B1T1') {
                $stockStmt = $conn->prepare("
                    SELECT COALESCE(SUM(i.Quantity_In_Stock), 0) AS stock
                    FROM product_variants selected
                    JOIN product_variants pv ON pv.Product_ID = selected.Product_ID
                    LEFT JOIN inventory i ON i.Variant_ID = pv.Variant_ID
                    WHERE selected.Variant_ID = ?
                ");
                foreach ($product_ids as $vid) {
                    $vid = (int) $vid;
                    if (!isset($product_qtys[$vid])) {
                        continue; // no quota entered → unlimited
                    }
                    $qty = (int) $product_qtys[$vid];
                    if ($qty <= 0) {
                        continue;
                    }
                    $stockStmt->execute([$vid]);
                    $available = (int) $stockStmt->fetchColumn();
                    $required = $qty * 2;
                    if ($required > $available) {
                        throw new Exception("B1T1 promo quantity $qty requires $required units of stock for this product (each Buy 1 Take 1 transaction consumes 2 units), but only $available unit(s) are available. Reduce the quantity to " . (int) floor($available / 2) . " or less.");
                    }
                }
            }

            // Insert variant rows into promotion_products (preserve saved original price if edit mode)
            if (!empty($product_ids)) {
                $prodStmt = $conn->prepare("INSERT INTO promotion_products (Promo_ID, Variant_ID, Qty_Limit, Original_Price) VALUES (?, ?, ?, ?)");
                foreach ($product_ids as $vid) {
                    $vid = (int) $vid;
                    $qty_limit = isset($product_qtys[$vid]) ? max(1, (int) $product_qtys[$vid]) : null;
                    $origPriceToStore = $savedOriginals[$vid] ?? null;
                    $prodStmt->execute([$promo_id, $vid, $qty_limit, $origPriceToStore]);
                }
            }

            // Apply promo prices if active, or revert if inactive
            if ($normalizedType === 'PROMOTIONAL_PRICE') {
                if ($is_active == 1) {
                    applyPromoPrices($conn, (int) $promo_id);
                } else {
                    revertPromoPrices($conn, (int) $promo_id);
                }
            }

            $conn->commit();
            if ($is_ajax) {
                echo json_encode(['success' => true]);
                exit;
            }
            header("Location: inventory.php?filter=promos&success=Promotion saved");
            exit;

        } catch (Exception $e) {
            if ($conn->inTransaction())
                $conn->rollBack();
            $msg = $e->getMessage();
            if ($is_ajax) {
                echo json_encode(['success' => false, 'message' => $msg]);
                exit;
            }
            header("Location: inventory.php?filter=promos&error=" . urlencode("Promo save failed: $msg"));
            exit;
        }
    }

    // ── Toggle Active / Delete ───────────────────────────────────────────────
    if (isset($_POST['toggle_status']) || isset($_POST['delete_promo'])) {
        try {
            $pid = (int) $_POST['promo_id'];

            if (isset($_POST['delete_promo'])) {
                // Revert prices for this promo before deleting
                revertPromoPrices($conn, $pid);
                $conn->prepare("DELETE FROM promotion_products WHERE Promo_ID = ?")->execute([$pid]);
                $conn->prepare("DELETE FROM promotions WHERE Promo_ID = ?")->execute([$pid]);
                $msg = "Promotion deleted";
            } else {
                $newStatus = (int) $_POST['status'];
                $conn->prepare("UPDATE promotions SET Is_Active = ? WHERE Promo_ID = ?")->execute([$newStatus, $pid]);

                if ($newStatus == 1) {
                    applyPromoPrices($conn, $pid);
                } else {
                    revertPromoPrices($conn, $pid);
                }
                $msg = "Status updated";
            }
            header("Location: inventory.php?filter=promos&success=" . urlencode($msg));
            exit;
        } catch (Exception $e) {
            $promoError = $e->getMessage();
        }
    }
}

// Filtering and searching
$filter = $_GET['filter'] ?? 'all';
$search = $_GET['search'] ?? '';
$category = $_GET['category'] ?? '';

$whereConditions = ["p.Status = 'ACTIVE'"];
$params = [];

// Only include products/variants that HAVE a barcode (exclude missing/empty barcodes)
$whereConditions[] = "IFNULL(pv.Barcode, '') != '' AND TRIM(pv.Barcode) != ''";

// Hide 'Assorted' placeholder variants if they have 0 stock
$whereConditions[] = "NOT ( (s.Size LIKE '%Assorted%' OR col.Color_Name LIKE '%Assorted%') AND COALESCE(i.Quantity_In_Stock, 0) = 0 )";

if ($filter == 'low') {
    $whereConditions[] = "COALESCE(i.Quantity_In_Stock, 0) <= 2 AND COALESCE(i.Quantity_In_Stock, 0) > 0";
}

if ($filter == 'out') {
    $whereConditions[] = "COALESCE(i.Quantity_In_Stock, 0) = 0";
}

if ($filter == 'instock') {
    $whereConditions[] = "COALESCE(i.Quantity_In_Stock, 0) > 0";
}

if ($search) {
    $whereConditions[] = "(p.Product_Name LIKE :search OR p.Brand LIKE :search OR pv.SKU LIKE :search OR pv.Barcode LIKE :search OR c.Category_Name LIKE :search OR col.Color_Name LIKE :search OR s.Size LIKE :search)";
    $params[':search'] = "%$search%";
}

if ($category) {
    $whereConditions[] = "p.Category_ID = :category";
    $params[':category'] = $category;
}

$whereSQL = implode(" AND ", $whereConditions);

// Get inventory data
try {
    $sql = "
        SELECT 
            p.Product_ID,
            p.Product_Name,
            p.Brand,
            p.Code_Name,
            p.Cost_Price,
            p.Selling_Price,
            p.Image_Path,
            pv.Image AS Variant_Image,
            c.Category_Name,
            pv.Variant_ID,
            pv.SKU,
            pv.Barcode,
            s.Size,
            s.Size_Unit,
            col.Color_Name,
            i.Inventory_ID,
            COALESCE(i.Quantity_In_Stock, 0) as Quantity_In_Stock,
            i.Last_Updated
        FROM products p
        INNER JOIN category c ON p.Category_ID = c.Category_ID
        INNER JOIN product_variants pv ON p.Product_ID = pv.Product_ID
        INNER JOIN sizes s ON pv.Size_ID = s.Size_ID
        INNER JOIN colors col ON pv.Color_ID = col.Color_ID
        LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
        WHERE $whereSQL
        ORDER BY p.Product_Name, s.Size, col.Color_Name
    ";

    // Pagination Logic
    $records_per_page = 25;
    $countSql = "SELECT COUNT(*) FROM products p 
                 INNER JOIN category c ON p.Category_ID = c.Category_ID
                 INNER JOIN product_variants pv ON p.Product_ID = pv.Product_ID
                 INNER JOIN sizes s ON pv.Size_ID = s.Size_ID
                 INNER JOIN colors col ON pv.Color_ID = col.Color_ID
                 LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
                 WHERE $whereSQL";
    $countStmt = $conn->prepare($countSql);
    $countStmt->execute($params);
    $total_filtered = $countStmt->fetchColumn();
    $total_pages = ceil($total_filtered / $records_per_page);

    $current_page = (isset($_GET['page']) && is_numeric($_GET['page'])) ? (int) $_GET['page'] : 1;
    if ($current_page > $total_pages && $total_pages > 0)
        $current_page = $total_pages;
    if ($current_page < 1)
        $current_page = 1;
    $offset = ($current_page - 1) * $records_per_page;

    $sql .= " LIMIT $records_per_page OFFSET $offset";

    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $inventory = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $categories = $conn->query("SELECT * FROM category ORDER BY Category_Name")->fetchAll(PDO::FETCH_ASSOC);
    $sizes = $conn->query("SELECT * FROM sizes ORDER BY Size")->fetchAll(PDO::FETCH_ASSOC);
    $colors = $conn->query("SELECT * FROM colors ORDER BY Color_Name")->fetchAll(PDO::FETCH_ASSOC);
    $suppliers = $conn->query("SELECT Supplier_ID, Supplier_Name FROM supplier WHERE Is_Active = 1 ORDER BY Supplier_Name")->fetchAll(PDO::FETCH_ASSOC);

    // Filter colors: remove "Assorted"
    $filtered_colors = array_values(array_filter($colors, function ($c) {
        return strcasecmp(trim($c['Color_Name']), 'Assorted') !== 0;
    }));

    // Classify sizes:
    // 1. Shoes/Slides: Numeric only (no Assorted)
    // 2. Jersey: Alpha/Letter size only (no numbers, no Assorted)
    // 3. Bag: Non-numeric only (no numbers, no Assorted)
    // 4. Socks / Sock-Freebies: One Size only
    $one_size_id = null;
    $numeric_sizes = [];
    $jersey_sizes = [];
    $bag_sizes = [];
    $filtered_sizes = [];

    foreach ($sizes as $s) {
        $sName = trim($s['Size']);
        // Exclude "Assorted" everywhere
        if (strcasecmp($sName, 'Assorted') === 0) {
            continue;
        }

        if (strcasecmp($sName, 'One Size') === 0 || strcasecmp($sName, 'Universal') === 0 || strcasecmp($sName, 'Free Size') === 0) {
            $one_size_id = $s['Size_ID'];
            continue;
        }

        $filtered_sizes[] = $s;

        if (is_numeric($sName) || preg_match('/^[0-9]+(\.[0-9]+)?$/', $sName)) {
            $numeric_sizes[] = $s;
        } else {
            // Check if standard alpha / apparel size for Jersey
            if (preg_match('/^(XS|S|M|L|XL|XXL|XXXL|2XL|3XL|4XL|XLL|SMALL|MEDIUM|LARGE)$/i', $sName)) {
                $jersey_sizes[] = $s;
            }
            // Bag sizes: all non-numeric sizes (e.g. "Small, 31L", "Medium", etc.) excluding "Black" data anomaly
            if (strcasecmp($sName, 'Black') !== 0) {
                $bag_sizes[] = $s;
            }
        }
    }

    if (!$one_size_id) {
        $osCheck = $conn->query("SELECT Size_ID FROM sizes WHERE Size = 'One Size' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if ($osCheck) {
            $one_size_id = $osCheck['Size_ID'];
        } else {
            $conn->exec("INSERT INTO sizes (Size, Size_Unit) VALUES ('One Size', 'US')");
            $one_size_id = $conn->lastInsertId();
            $sizes = $conn->query("SELECT * FROM sizes ORDER BY Size")->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    // Stats
    // Stats (only variants with barcodes)
    $totalItems = $conn->query("
        SELECT COUNT(*) 
        FROM product_variants pv
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        WHERE p.Status = 'ACTIVE' AND IFNULL(pv.Barcode, '') != '' AND TRIM(pv.Barcode) != ''
    ")->fetchColumn();

    $lowStockCount = $conn->query("
        SELECT COUNT(*) 
        FROM inventory i
        INNER JOIN product_variants pv ON i.Variant_ID = pv.Variant_ID
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        WHERE i.Quantity_In_Stock <= 2 
        AND i.Quantity_In_Stock != 0 AND p.Status = 'ACTIVE'
        AND IFNULL(pv.Barcode, '') != '' AND TRIM(pv.Barcode) != ''
    ")->fetchColumn();

    $outOfStockCount = $conn->query("
        SELECT COUNT(*) 
        FROM inventory i
        INNER JOIN product_variants pv ON i.Variant_ID = pv.Variant_ID
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        WHERE i.Quantity_In_Stock = 0 AND p.Status = 'ACTIVE'
        AND IFNULL(pv.Barcode, '') != '' AND TRIM(pv.Barcode) != ''
    ")->fetchColumn();

    $totalValue = $conn->query("
        SELECT COALESCE(SUM(i.Quantity_In_Stock * p.Selling_Price), 0)
        FROM inventory i
        INNER JOIN product_variants pv ON i.Variant_ID = pv.Variant_ID
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        WHERE p.Status = 'ACTIVE' AND IFNULL(pv.Barcode, '') != '' AND TRIM(pv.Barcode) != ''
    ")->fetchColumn();

} catch (PDOException $e) {
    $inventory = [];
    $categories = [];
    $suppliers = [];
    $error_msg = $e->getMessage();
}

// ========== FETCH PROMO DATA (If on Promos Tab) ==========
$promoList = [];
$promoProducts = [];
$totalPromos = 0;
$activePromosCount = 0;

if ($filter == 'promos' && $Role == 'ADMIN') {
    $p_search = $_GET['search'] ?? '';
    $p_type = $_GET['type'] ?? 'all';
    $p_where = ["1=1"];
    $p_params = [];

    if ($p_search) {
        $p_where[] = "Promo_Name LIKE :p_search";
        $p_params[':p_search'] = "%$p_search%";
    }
    if ($p_type != 'all') {
        $p_where[] = "Discount_Type = :p_type";
        $p_params[':p_type'] = $p_type;
    }

    $p_whereSQL = implode(" AND ", $p_where);
    $promoStmt = $conn->prepare("
        SELECT *,
               TIME(IFNULL(Start_DateTime, CONCAT(Start_Date, ' 00:00:00'))) AS Start_Time,
               TIME(IFNULL(End_DateTime,   CONCAT(End_Date,   ' 23:59:59'))) AS End_Time
        FROM promotions
        WHERE $p_whereSQL
        ORDER BY Start_Date DESC
    ");
    $promoStmt->execute($p_params);
    $promoList = $promoStmt->fetchAll(PDO::FETCH_ASSOC);

    // Fetch products with insights for promotional targeting.
    // Also retrieve active-promo assignment info so locked products can be marked.
    $promoProducts = $conn->query("
        SELECT
            pv.Variant_ID,
            pv.Product_ID,
            p.Brand,
            p.Product_Name,
            p.Selling_Price,
            p.Date_Added,
            COALESCE(sales.total_sold, 0) as sales_last_14,
            COALESCE(inv.stock, 0) as total_stock,
            COALESCE(inv.oldest_arrival, p.Date_Added) as oldest_arrival,
            c.Category_Name,
            CONCAT(COALESCE(s.Size, ''), CASE WHEN TRIM(COALESCE(cn.Color_Name, '')) != '' THEN CONCAT(' / ', TRIM(cn.Color_Name)) ELSE '' END) AS variant_label,
            COALESCE(s.Size, '') AS Size,
            COALESCE(cn.Color_Name, '') AS Color_Name,
            pv.Barcode,
            promo_pr.Promo_ID AS active_promo_id,
            promo_pr.Promo_Name AS active_promo_name,
            promo_pp.Qty_Limit AS active_promo_qty
        FROM product_variants pv
        JOIN products p ON p.Product_ID = pv.Product_ID
        LEFT JOIN category c ON c.Category_ID = p.Category_ID
        LEFT JOIN sizes s ON s.Size_ID = pv.Size_ID
        LEFT JOIN colors cn ON cn.Color_ID = pv.Color_ID
        LEFT JOIN (
            SELECT pv.Variant_ID, SUM(i.Quantity_In_Stock) as stock,
                   MIN(NULLIF(po.Received_Date, '0000-00-00 00:00:00')) as oldest_arrival
            FROM product_variants pv
            JOIN inventory i ON pv.Variant_ID = i.Variant_ID
            LEFT JOIN purchase_orders po ON pv.Variant_ID = po.Variant_ID AND po.Status = 'COMPLETED'
            WHERE i.Quantity_In_Stock > 0
            GROUP BY pv.Variant_ID
        ) inv ON inv.Variant_ID = pv.Variant_ID
        LEFT JOIN (
            SELECT si.Variant_ID, SUM(si.Quantity) as total_sold
            FROM sales_item si
            JOIN sales s ON si.Sale_ID = s.Sale_ID
            WHERE s.Sale_Date >= DATE_SUB(NOW(), INTERVAL 14 DAY)
              AND s.Status = 'COMPLETED'
            GROUP BY si.Variant_ID
        ) sales ON sales.Variant_ID = pv.Variant_ID
        LEFT JOIN promotion_products promo_pp
               ON promo_pp.Variant_ID = pv.Variant_ID
        LEFT JOIN promotions promo_pr
               ON promo_pr.Promo_ID = promo_pp.Promo_ID
              AND promo_pr.Is_Active = 1
              AND (promo_pr.End_DateTime IS NULL OR promo_pr.End_DateTime >= NOW())
        WHERE p.Status = 'ACTIVE'
          AND COALESCE(inv.stock, 0) >= 1
          AND (c.Category_Name IS NULL OR c.Category_Name != 'Sock-Freebies')
          AND TRIM(COALESCE(pv.Barcode, '')) != ''
        GROUP BY pv.Variant_ID
        ORDER BY p.Brand, p.Product_Name, s.Size, cn.Color_Name
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Also fetch saved qty limits for each product in each promo (for edit mode)
    $promoProductQtys = [];
    if (!empty($promoList)) {
        $allPromoIds = array_column($promoList, 'Promo_ID');
        $idsPlaceholders = implode(',', array_fill(0, count($allPromoIds), '?'));
        $qtyStmt = $conn->prepare(
            "SELECT Promo_ID, Variant_ID, Qty_Limit, Qty_Used FROM promotion_products WHERE Promo_ID IN ($idsPlaceholders)"
        );
        $qtyStmt->execute($allPromoIds);
        foreach ($qtyStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $promoProductQtys[$row['Promo_ID']][$row['Variant_ID']] = [
                'qty_limit' => $row['Qty_Limit'],
                'qty_used' => $row['Qty_Used'],
            ];
        }
    }

    // Stats
    $totalPromos = $conn->query("SELECT COUNT(*) FROM promotions")->fetchColumn();
    $activePromosCount = $conn->query("
        SELECT COUNT(*) FROM promotions
        WHERE Is_Active = 1
          AND (
                (End_DateTime IS NOT NULL AND NOW() BETWEEN Start_DateTime AND End_DateTime)
             OR (End_DateTime IS NULL      AND CURDATE() BETWEEN Start_Date AND End_Date)
          )
    ")->fetchColumn();
}

if (!function_exists('getPromoProducts')) {
    function getPromoProducts($conn, $promo_id)
    {
        $stmt = $conn->prepare("SELECT Variant_ID FROM promotion_products WHERE Promo_ID = ?");
        $stmt->execute([$promo_id]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
}
if (!function_exists('getPromoProductQtys')) {
    function getPromoProductQtys($conn, $promo_id): array
    {
        $stmt = $conn->prepare("SELECT Variant_ID, Qty_Limit, Qty_Used FROM promotion_products WHERE Promo_ID = ?");
        $stmt->execute([$promo_id]);
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[$row['Variant_ID']] = ['qty_limit' => $row['Qty_Limit'], 'qty_used' => $row['Qty_Used']];
        }
        return $result;
    }
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Inventory Management - Kicks on the South</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="style.css">
    <script src="functionality.js?v=<?php echo time(); ?>" defer></script>
    <style>
        /* Damage Classification radios: highlight the selected one in red */
        input[name="damage_type"] {
            accent-color: var(--text-secondary, #fff);
        }

        input[name="damage_type"]:checked {
            accent-color: #e74c3c;
        }

        label:has(input[name="damage_type"]:checked) {
            border-color: rgba(231, 76, 60, 0.7) !important;
            background: rgba(231, 76, 60, 0.08) !important;
            box-shadow: 0 0 0 1px rgba(231, 76, 60, 0.35);
        }

        label:has(input[name="damage_type"]:checked) strong {
            color: #e74c3c;
        }

        /* Promo Card Styles */
        .promo-card {
            background: var(--bg-card);
            border-radius: 8px;
            border: 1px solid var(--border-color);
            padding: 10px 12px;
            min-width: 0;
            position: relative;
            transition: border-color 0.2s, box-shadow 0.2s;
        }

        .promo-card:hover {
            border-color: var(--text-secondary);
            box-shadow: var(--shadow-sm);
        }

        .promo-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 8px;
            margin-bottom: 10px;
        }

        .promo-header > div:first-child {
            min-width: 0;
        }

        .promo-status-dot {
            width: 10px;
            height: 10px;
            border-radius: 50%;
            display: inline-block;
            margin-right: 5px;
        }

        .status-active {
            background: #2ecc71;
            box-shadow: 0 0 8px #2ecc71;
        }

        .status-inactive {
            background: #95a5a6;
        }

        .status-expired {
            background: #e74c3c;
        }

        .promo-details {
            font-size: 0.76rem;
            color: var(--text-secondary);
            margin-bottom: 10px;
        }

        .promo-value {
            font-size: 1rem;
            font-weight: 800;
            color: var(--text-primary);
            margin-bottom: 8px;
        }

        .promo-card h3 {
            font-size: 0.92rem;
            line-height: 1.25;
            overflow-wrap: anywhere;
        }

        .promo-card-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 12px;
            margin-top: 20px;
        }

        @media (max-width: 1100px) {
            .promo-card-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }

        @media (max-width: 600px) {
            .promo-card-grid {
                grid-template-columns: minmax(0, 1fr);
                gap: 10px;
            }
        }

        /* Vertical scroller for the Promos tab (Active -> Inactive -> Expired) */
        .promo-v-scroller {
            max-height: 64vh;
            min-height: 260px;
            overflow-y: auto;
            overflow-x: hidden;
            padding-right: 12px;
            scroll-behavior: smooth;
            -webkit-overflow-scrolling: touch;
            scrollbar-width: thin;
            scrollbar-color: #e74c3c transparent;
            mask-image: linear-gradient(to bottom, #000 92%, transparent 100%);
            -webkit-mask-image: linear-gradient(to bottom, #000 92%, transparent 100%);
        }

        .promo-v-scroller::-webkit-scrollbar {
            width: 8px;
        }

        .promo-v-scroller::-webkit-scrollbar-track {
            background: rgba(255, 255, 255, 0.04);
            border-radius: 10px;
        }

        .promo-v-scroller::-webkit-scrollbar-thumb {
            background: #e74c3c;
            border-radius: 10px;
        }

        .promo-v-scroller::-webkit-scrollbar-thumb:hover {
            background: #ff5f50;
        }

        #promoModal .modal-content {
            width: 95%;
            max-width: 700px;
            max-height: 90vh;
            min-height: 0;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            box-sizing: border-box;
            margin: auto !important;
        }

        /* Keep the promo dialog centered within the viewport at every screen size. */
        #promoModal {
            position: fixed;
            inset: 0;
            width: 100%;
            height: 100%;
            box-sizing: border-box;
            padding: 20px;
            overflow-y: auto;
            align-items: center !important;
            justify-content: center !important;
        }

        #promoModal .modal-content {
            margin: auto !important;
            max-height: calc(100vh - 40px);
        }

        /* Promo checklist text: theme-readable in both modes (was hardcoded white) */
        #promoModal .promo-prod-title {
            color: var(--text-primary) !important;
        }

        #promoModal .promo-prod-meta {
            color: var(--text-secondary) !important;
        }

        #promoModal .stock-pill {
            background: var(--bg-surface-strong, rgba(0, 0, 0, 0.06)) !important;
            color: var(--text-primary) !important;
            border: 1px solid var(--border-color) !important;
        }

        [data-theme='dark'] #promoModal .stock-pill {
            background: rgba(255, 255, 255, 0.06) !important;
            color: #e2e8f0 !important;
        }

        #promoModal .modal-header {
            flex: 0 0 auto;
            position: relative;
            z-index: 1;
            background: var(--bg-card);
        }

        /* Promo modal: live date/time validation messages — readable in both themes */
        #promoModal .promo-dt-err {
            display: block;
            margin-top: 5px;
            font-size: 0.8rem;
            font-weight: 600;
            line-height: 1.4;
            color: #c0392b;
        }

        [data-theme='dark'] #promoModal .promo-dt-err {
            color: #ff8a80;
        }

        #promoModal input.promo-dt-invalid {
            border-color: #e74c3c !important;
        }

        /* Promo modal: disabled Save button stays legible in both themes */
        #promoSubmitBtn:disabled {
            opacity: 0.55;
            cursor: not-allowed;
            filter: grayscale(0.3);
        }

        /* Promo modal: responsive date/time rows */
        @media (max-width: 640px) {
            #promoModal .modal-content {
                width: 100% !important;
                max-width: 100% !important;
                margin: 2vh auto !important;
                padding-left: 14px !important;
                padding-right: 14px !important;
            }

            #promoModal .promo-dt-grid {
                grid-template-columns: 1fr !important;
            }

            #promoModal .promo-dt-row {
                flex-wrap: wrap !important;
            }

            #promoModal .promo-dt-row input[type="time"] {
                width: 100% !important;
                flex: 1 !important;
            }
        }

        #promoForm {
            flex: 1 1 auto;
            min-height: 0;
            overflow-x: hidden;
            overflow-y: auto;
            overscroll-behavior: contain;
            scrollbar-width: thin;
            scrollbar-color: #e74c3c transparent;
        }

        #promoForm::-webkit-scrollbar {
            width: 8px;
        }

        #promoForm::-webkit-scrollbar-thumb {
            background: #e74c3c;
            border-radius: 10px;
        }

        /* Insight Badges */
        .ins-badge {
            font-size: 0.65rem;
            font-weight: 700;
            padding: 2px 6px;
            border-radius: 4px;
            text-transform: uppercase;
        }

        .ins-fast {
            background: rgba(46, 204, 113, 0.2);
            color: #2ecc71;
            border: 1px solid rgba(46, 204, 113, 0.3);
        }

        .ins-slow {
            background: rgba(241, 196, 15, 0.2);
            color: #f1c40f;
            border: 1px solid rgba(241, 196, 15, 0.3);
        }

        .ins-old {
            background: rgba(231, 76, 60, 0.2);
            color: #e74c3c;
            border: 1px solid rgba(231, 76, 60, 0.3);
        }

        /* Table Label Fix */
        .btn-label {
            font-size: 0.85rem;
            margin-left: 5px;
            font-weight: 600;
        }

        .variant-info {
            display: block;
            font-size: 0.85rem;
            color: var(--text-secondary);
        }

        /* Compact Target products checklist refinements */
        .product-checklist {
            --item-bg: rgba(255, 255, 255, 0.02);
        }

        .promo-product-item {
            margin-bottom: 6px;
        }

        .promo-prod-label {
            display: grid;
            grid-template-columns: 30px 48px 1fr 96px;
            gap: 8px;
            align-items: center;
            padding: 8px 10px;
            border-radius: 8px;
            background: var(--item-bg);
            border: 1px solid rgba(255, 255, 255, 0.03);
            cursor: pointer;
            transition: background .12s ease, transform .06s ease;
        }

        .promo-prod-label:hover {
            background: rgba(255, 255, 255, 0.03);
            transform: translateY(-1px);
        }

        .promo-prod-label input[type="checkbox"] {
            width: 16px;
            height: 16px;
            margin: 0;
        }

        .promo-thumb {
            width: 48px;
            height: 48px;
            border-radius: 6px;
            overflow: hidden;
            background: #0b0b0b;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .promo-thumb img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            display: block;
        }

        .promo-thumb-placeholder {
            width: 100%;
            height: 100%;
            background: linear-gradient(90deg, #0b0b0b, #121212);
            border-radius: 6px;
        }

        .promo-prod-info {
            min-width: 0;
        }

        .promo-prod-title {
            font-weight: 700;
            color: #fff;
            font-size: 0.92rem;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .promo-prod-meta {
            display: flex;
            gap: 6px;
            align-items: center;
            margin-top: 4px;
            color: #bdbdbd;
            font-size: 0.8rem;
        }

        .stock-pill {
            background: rgba(255, 255, 255, 0.04);
            padding: 3px 6px;
            border-radius: 6px;
            color: #ddd;
            font-weight: 600;
            font-size: 0.78rem;
        }

        .promo-badges .ins-badge {
            margin-left: 6px;
            font-size: 0.64rem;
            padding: 2px 5px;
        }

        .promo-prod-meta>div {
            flex: 0 0 auto;
        }

        .promo-prod-meta input[type=number] {
            text-align: center;
            width: 56px;
            padding: 5px;
            border-radius: 6px;
            border: 1px solid rgba(255, 255, 255, 0.04);
            background: #0f0f0f;
            color: #fff;
            font-size: 0.9rem;
        }

        .promo-prod-meta input[type=number]:disabled {
            opacity: 0.45;
        }

        /* Right column container for stock/badges and qty */
        .promo-meta-right {
            display: flex;
            flex-direction: column;
            align-items: flex-end;
            gap: 4px;
        }

        .promo-meta-right .right-top {
            display: flex;
            gap: 6px;
            align-items: center;
        }

        .promo-meta-right .right-qty {
            display: flex;
            gap: 6px;
            align-items: center;
        }

        .promo-prod-meta input[type=number]:disabled {
            opacity: 0.45;
        }

        .promo-prod-label:focus-within {
            outline: 2px solid rgba(100, 150, 255, 0.12);
        }

        #prodList {
            scrollbar-width: thin;
        }

        #prodList::-webkit-scrollbar {
            height: 8px;
            width: 10px;
        }

        /* Internal Table Scroll & Sticky Headers */
        html,
        body {
            height: 100%;
            overflow: hidden;
            /* No page scroll — only table scrolls */
        }

        .main-content {
            display: flex;
            flex-direction: column;
            height: 100vh;
            overflow: hidden;
            box-sizing: border-box;
        }

        .inventory-table-container,
        .main-content > .inventory-table-container,
        .main-content > .card {
            flex: 1;
            min-height: 0;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }

        .inventory-table-container > div[style*="overflow-x"],
        .main-content > .card > div[style*="overflow-x"] {
            flex: 1;
            min-height: 0;
            overflow-x: auto !important;
            overflow-y: auto !important;
            scrollbar-width: thin !important;
            scrollbar-color: #e74c3c rgba(255, 255, 255, 0.05) !important;
            -webkit-overflow-scrolling: touch;
        }

        .inventory-table-container > div[style*="overflow-x"]::-webkit-scrollbar,
        .main-content > .card > div[style*="overflow-x"]::-webkit-scrollbar {
            width: 8px !important;
            height: 8px !important;
            display: block !important;
        }

        .inventory-table-container > div[style*="overflow-x"]::-webkit-scrollbar-track,
        .main-content > .card > div[style*="overflow-x"]::-webkit-scrollbar-track {
            background: rgba(255, 255, 255, 0.04) !important;
            border-radius: 6px !important;
        }

        [data-theme='light'] .inventory-table-container > div[style*="overflow-x"]::-webkit-scrollbar-track {
            background: rgba(0, 0, 0, 0.06) !important;
        }

        .inventory-table-container > div[style*="overflow-x"]::-webkit-scrollbar-thumb,
        [data-theme='light'] .inventory-table-container > div[style*="overflow-x"]::-webkit-scrollbar-thumb,
        [data-theme='dark'] .inventory-table-container > div[style*="overflow-x"]::-webkit-scrollbar-thumb,
        .main-content > .card > div[style*="overflow-x"]::-webkit-scrollbar-thumb {
            background: #e74c3c !important;
            border-radius: 6px !important;
        }

        .inventory-table-container > div[style*="overflow-x"]::-webkit-scrollbar-thumb:hover,
        [data-theme='light'] .inventory-table-container > div[style*="overflow-x"]::-webkit-scrollbar-thumb:hover,
        [data-theme='dark'] .inventory-table-container > div[style*="overflow-x"]::-webkit-scrollbar-thumb:hover,
        .main-content > .card > div[style*="overflow-x"]::-webkit-scrollbar-thumb:hover {
            background: #ff5f50 !important;
        }

        .inventory-table-container table thead th,
        .main-content > .card table thead th {
            position: sticky;
            top: 0;
            z-index: 10;
            background: var(--bg-card, #1e1e2e);
            box-shadow: 0 1px 0 var(--border-color, rgba(255, 255, 255, 0.1));
        }

        /* Modal Overlays: Keep modal centered and prevent backdrop scrolling */
        #adjustModal,
        #inventoryAddProductModal {
            overflow: hidden !important;
            overflow-y: hidden !important;
        }

        /* Modal Content Scrollers: Scroll internally with custom scrollbar */
        #adjustModal .modal-content,
        #inventoryAddProductModal .modal-content {
            max-height: 90vh !important;
            overflow-y: auto !important;
            overflow-x: hidden !important;
            padding-top: 0 !important;
            position: relative !important;
            scrollbar-width: thin !important;
            scrollbar-color: #e74c3c rgba(255, 255, 255, 0.05) !important;
            -webkit-overflow-scrolling: touch;
        }

        /* Modal Headers: Pin firmly at top so title and description never move when scrolling */
        #adjustModal .modal-content > div:first-child,
        #inventoryAddProductModal .modal-content > div:first-child {
            position: sticky !important;
            top: 0 !important;
            z-index: 50 !important;
            background: var(--bg-card, #1e1e2e) !important;
            margin-top: 0 !important;
            margin-left: -24px !important;
            margin-right: -24px !important;
            padding-top: 18px !important;
            padding-bottom: 12px !important;
            padding-left: 24px !important;
            padding-right: 24px !important;
            border-bottom: 1px solid var(--border-color, rgba(255, 255, 255, 0.1)) !important;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.12) !important;
        }

        /* Modal Scrollbars */
        #adjustModal .modal-content::-webkit-scrollbar,
        #inventoryAddProductModal .modal-content::-webkit-scrollbar,
        #historyModal #historyContent::-webkit-scrollbar {
            width: 8px !important;
            height: 8px !important;
            display: block !important;
        }

        #adjustModal .modal-content::-webkit-scrollbar-track,
        #inventoryAddProductModal .modal-content::-webkit-scrollbar-track,
        #historyModal #historyContent::-webkit-scrollbar-track {
            background: rgba(255, 255, 255, 0.04) !important;
            border-radius: 10px !important;
        }

        [data-theme='light'] #adjustModal .modal-content::-webkit-scrollbar-track,
        [data-theme='light'] #inventoryAddProductModal .modal-content::-webkit-scrollbar-track,
        [data-theme='light'] #historyModal #historyContent::-webkit-scrollbar-track {
            background: rgba(0, 0, 0, 0.06) !important;
        }

        #adjustModal .modal-content::-webkit-scrollbar-thumb,
        [data-theme='light'] #adjustModal .modal-content::-webkit-scrollbar-thumb,
        [data-theme='dark'] #adjustModal .modal-content::-webkit-scrollbar-thumb,
        #inventoryAddProductModal .modal-content::-webkit-scrollbar-thumb,
        [data-theme='light'] #inventoryAddProductModal .modal-content::-webkit-scrollbar-thumb,
        [data-theme='dark'] #inventoryAddProductModal .modal-content::-webkit-scrollbar-thumb,
        #historyModal #historyContent::-webkit-scrollbar-thumb,
        [data-theme='light'] #historyModal #historyContent::-webkit-scrollbar-thumb,
        [data-theme='dark'] #historyModal #historyContent::-webkit-scrollbar-thumb {
            background: #e74c3c !important;
            border-radius: 10px !important;
        }

        #adjustModal .modal-content::-webkit-scrollbar-thumb:hover,
        [data-theme='light'] #adjustModal .modal-content::-webkit-scrollbar-thumb:hover,
        [data-theme='dark'] #adjustModal .modal-content::-webkit-scrollbar-thumb:hover,
        #inventoryAddProductModal .modal-content::-webkit-scrollbar-thumb:hover,
        [data-theme='light'] #inventoryAddProductModal .modal-content::-webkit-scrollbar-thumb:hover,
        [data-theme='dark'] #inventoryAddProductModal .modal-content::-webkit-scrollbar-thumb:hover,
        #historyModal #historyContent::-webkit-scrollbar-thumb:hover,
        [data-theme='light'] #historyModal #historyContent::-webkit-scrollbar-thumb:hover,
        [data-theme='dark'] #historyModal #historyContent::-webkit-scrollbar-thumb:hover {
            background: #ff5f50 !important;
        }

        #edit_supplier_variants_list {
            scrollbar-width: thin;
            scrollbar-color: #e74c3c rgba(255, 255, 255, 0.05);
        }

        #edit_supplier_variants_list::-webkit-scrollbar {
            width: 6px;
        }

        #edit_supplier_variants_list::-webkit-scrollbar-track {
            background: rgba(255, 255, 255, 0.04);
            border-radius: 6px;
        }

        #edit_supplier_variants_list::-webkit-scrollbar-thumb,
        [data-theme='light'] #edit_supplier_variants_list::-webkit-scrollbar-thumb,
        [data-theme='dark'] #edit_supplier_variants_list::-webkit-scrollbar-thumb {
            background: #e74c3c !important;
            border-radius: 6px;
        }

        #historyModal #historyContent {
            scrollbar-width: thin !important;
            scrollbar-color: #e74c3c rgba(255, 255, 255, 0.05) !important;
        }

        /* Searchable product name dropdown */
        .product-search-wrapper {
            position: relative;
        }

        .product-search-input {
            width: 100%;
            cursor: pointer;
        }

        .product-dropdown-list {
            position: absolute;
            top: 100%;
            left: 0;
            right: 0;
            z-index: 99999;
            background: var(--bg-card, #1e1e2e);
            border: 1px solid rgba(255, 255, 255, 0.15);
            border-radius: 8px;
            max-height: 220px;
            overflow-y: auto;
            box-shadow: 0 8px 24px rgba(0, 0, 0, 0.5);
            display: none;
            margin-top: 3px;
        }

        .product-dropdown-list.open {
            display: block;
        }

        .product-dropdown-item {
            padding: 8px 12px;
            cursor: pointer;
            font-size: 0.85rem;
            border-bottom: 1px solid rgba(255, 255, 255, 0.05);
            transition: background 0.15s;
        }

        .product-dropdown-item:hover,
        .product-dropdown-item.highlighted {
            background: rgba(193, 27, 23, 0.12);
        }

        .product-dropdown-item .pdrop-name {
            font-weight: 600;
            color: var(--text-primary);
        }

        .product-dropdown-item .pdrop-brand {
            font-size: 0.75rem;
            color: var(--text-secondary);
            margin-top: 1px;
        }

        .product-dropdown-item.add-new-item {
            color: #c11b17;
            font-weight: 700;
            background: rgba(193, 27, 23, 0.04);
        }

        .product-dropdown-item.add-new-item:hover {
            background: rgba(193, 27, 23, 0.12);
        }

        /* Step Card & Status styling for Add Product Modal */
        .modal-step-card {
            background: rgba(255, 255, 255, 0.035);
            border: 1px solid rgba(255, 255, 255, 0.08);
            border-radius: 10px;
            padding: 16px 20px;
            margin-bottom: 16px;
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.15);
        }

        .modal-step-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding-bottom: 10px;
            margin-bottom: 14px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.07);
        }

        .modal-step-title {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 0.95rem;
            font-weight: 700;
            color: var(--text-primary, #fff);
            letter-spacing: 0.3px;
        }

        .modal-step-pill {
            background: #c11b17;
            color: #fff;
            font-size: 0.72rem;
            font-weight: 800;
            padding: 2px 8px;
            border-radius: 12px;
            letter-spacing: 0.5px;
        }

        .product-status-banner {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 0.78rem;
            font-weight: 600;
            padding: 4px 12px;
            border-radius: 16px;
            transition: all 0.2s ease;
        }

        .product-status-banner.new {
            background: rgba(52, 152, 219, 0.12);
            color: #3498db;
            border: 1px solid rgba(52, 152, 219, 0.3);
        }

        .product-status-banner.existing {
            background: rgba(46, 204, 113, 0.12);
            color: #2ecc71;
            border: 1px solid rgba(46, 204, 113, 0.3);
        }

        .btn-change-product {
            background: rgba(231, 76, 60, 0.15);
            color: #e74c3c;
            border: 1px solid rgba(231, 76, 60, 0.35);
            border-radius: 14px;
            font-size: 0.75rem;
            font-weight: 700;
            padding: 3px 10px;
            cursor: pointer;
            transition: all 0.2s ease;
        }

        .btn-change-product:hover {
            background: #e74c3c;
            color: #fff;
        }

        /* Add Product Modal: keep Step 1 / Step 2 pill text + Add Another Variant text white in both themes */
        #inventoryAddProductModal .modal-step-pill,
        [data-theme='light'] #inventoryAddProductModal .modal-step-pill,
        [data-theme='dark'] #inventoryAddProductModal .modal-step-pill {
            background: #c11b17 !important;
            color: #fff !important;
        }

        #inventoryAddProductModal .modal-step-header .btn {
            color: #fff !important;
        }

        /* Add Product Modal: light-mode readable cards */
        [data-theme='light'] .modal-step-card {
            background: #f8fafc !important;
            border-color: #e2e8f0 !important;
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.06) !important;
        }

        [data-theme='light'] .modal-step-header {
            border-bottom-color: #e2e8f0 !important;
        }

        .variant-barcode-status-row td {
            padding: 0 4px 7px !important;
        }

        #inventoryAddProductModal input[type="file"] {
            display: block;
            width: 100% !important;
            max-width: 100%;
            min-width: 0;
            box-sizing: border-box;
            margin: 0 auto;
        }

        #inventoryAddProductModal #product_image_filename,
        #inventoryAddProductModal [id^="variant_image_filename_"] {
            text-align: center;
        }

        /* Add Product Modal: clean file-input ("Choose File | No file chosen")
           rendering — the global .form-control padding clips the native button,
           so give file inputs their own comfortable box and button. */
        #inventoryAddProductModal input[type="file"].form-control {
            height: auto !important;
            min-height: 40px !important;
            padding: 6px 8px !important;
            line-height: 1.4 !important;
            cursor: pointer !important;
        }

        #inventoryAddProductModal input[type="file"].form-control::file-selector-button {
            background: #e9ecef !important;
            color: #333 !important;
            border: 1px solid #ced4da !important;
            border-radius: 6px !important;
            padding: 5px 12px !important;
            margin-right: 10px !important;
            font-size: 0.8rem !important;
            font-weight: 600 !important;
            cursor: pointer !important;
        }

        [data-theme='dark'] #inventoryAddProductModal input[type="file"].form-control::file-selector-button {
            background: rgba(255, 255, 255, 0.12) !important;
            color: #fff !important;
            border-color: rgba(255, 255, 255, 0.2) !important;
        }

        #adjustModal .additional-url-row {
            width: 100%;
            min-width: 0;
        }

        #adjustModal .additional-url-row input[type="file"] {
            flex: 1 1 0;
            width: 0;
            min-width: 0;
            max-width: 100%;
            box-sizing: border-box;
            overflow: hidden;
        }

        #adjustModal .additional-url-row > button {
            flex: 0 0 auto;
        }

        /* Edit Modal: same clean file-input ("Choose File | No file chosen")
           rendering as the Add modal. */
        #adjustModal input[type="file"].form-control {
            height: auto !important;
            min-height: 40px !important;
            padding: 6px 8px !important;
            line-height: 1.4 !important;
            cursor: pointer !important;
        }

        #adjustModal input[type="file"].form-control::file-selector-button {
            background: #e9ecef !important;
            color: #333 !important;
            border: 1px solid #ced4da !important;
            border-radius: 6px !important;
            padding: 5px 12px !important;
            margin-right: 10px !important;
            font-size: 0.8rem !important;
            font-weight: 600 !important;
            cursor: pointer !important;
        }

        [data-theme='dark'] #adjustModal input[type="file"].form-control::file-selector-button {
            background: rgba(255, 255, 255, 0.12) !important;
            color: #fff !important;
            border-color: rgba(255, 255, 255, 0.2) !important;
        }

        .variant-barcode-status {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            color: var(--text-primary, #1f2937);
            font-size: 0.78rem;
            line-height: 1.35;
        }

        .variant-barcode-status-row.is-existing .variant-barcode-status {
            padding: 7px 10px;
            border: 1px solid rgba(46, 204, 113, 0.35);
            border-radius: 6px;
            background: rgba(46, 204, 113, 0.08);
        }

        .variant-barcode-status-message {
            display: flex;
            align-items: center;
            gap: 6px;
            min-width: 0;
        }

        .variant-barcode-status-message strong {
            color: #15803d;
        }

        .vrow-change-btn {
            flex: 0 0 auto;
            padding: 4px 9px;
            border: 1px solid rgba(231, 76, 60, 0.35);
            border-radius: 5px;
            background: rgba(231, 76, 60, 0.08);
            color: #c0392b;
            font-size: 0.74rem;
            font-weight: 700;
            cursor: pointer;
        }

        [data-theme='dark'] .variant-barcode-status-message strong {
            color: #4ade80;
        }

        [data-theme='dark'] .vrow-change-btn {
            color: #ff8a80;
        }

        @media (max-width: 480px) {
            .variant-barcode-status {
                align-items: flex-start;
                flex-direction: column;
                gap: 7px;
            }
        }

        /* Edit Product Modal: keep Save Changes readable in both themes */
        #saveAdjustBtn {
            color: #fff !important;
        }

        [data-theme='light'] #saveAdjustBtn:not(:disabled) {
            background: #1e9e57 !important;
            color: #fff !important;
            border-color: #177a44 !important;
        }

        /* Add Product Modal: fully responsive */
        @media (max-width: 640px) {
            #inventoryAddProductModal {
                padding: 10px !important;
            }

            #inventoryAddProductModal .modal-content {
                width: 100% !important;
                max-width: 100% !important;
                padding: 14px !important;
            }

            #inventoryAddProductModal .modal-step-card {
                padding: 12px !important;
            }

            #inventoryAddProductModal .modal-step-header {
                flex-direction: column !important;
                align-items: flex-start !important;
                gap: 8px !important;
            }

            #inventoryAddProductModal .modal-step-card div[style*="grid-template-columns"] {
                grid-template-columns: 1fr !important;
            }
        }
    </style>
</head>

<body class="inventory-page <?= ($filter === 'promos') ? 'promos-page' : '' ?>">

    <?php include 'includes/sidebar.php'; ?>

    <div class="main-content">
        <!-- Page Header -->
        <div class="page-header">
            <div class="header-left">
                <?php if ($filter === 'promos'): ?>
                    <form method="GET" action="inventory.php" class="header-search-form">
                        <input type="hidden" name="filter" value="promos">
                        <?php if (isset($_GET['type']) && $_GET['type'] !== 'all'): ?>
                            <input type="hidden" name="type" value="<?php echo htmlspecialchars($_GET['type']); ?>">
                        <?php endif; ?>
                        <div class="header-search-wrap">
                            <svg class="header-search-icon" xmlns="http://www.w3.org/2000/svg" height="18px" viewBox="0 -960 960 960" width="18px" fill="currentColor"><path d="M784-120 532-372q-30 24-69 38t-83 14q-109 0-184.5-75.5T120-580q0-109 75.5-184.5T380-840q109 0 184.5 75.5T640-580q0 44-14 83t-38 69l252 252-56 56ZM380-400q75 0 127.5-52.5T560-580q0-75-52.5-127.5T380-760q-75 0-127.5 52.5T200-580q0 75 52.5 127.5T380-400Z"/></svg>
                            <input type="text" name="search" id="promoSearchInput" class="header-search-input" placeholder="Search promo name..." value="<?php echo htmlspecialchars($search); ?>">
                            <?php if (!empty($search)): ?>
                                <a href="inventory.php?filter=promos<?php echo (isset($_GET['type']) && $_GET['type'] !== 'all') ? '&type=' . urlencode($_GET['type']) : ''; ?>" class="header-search-clear" title="Clear search">
                                    <svg xmlns="http://www.w3.org/2000/svg" height="16px" viewBox="0 -960 960 960" width="16px" fill="currentColor"><path d="m256-200-56-56 224-224-224-224 56-56 224 224 224-224 56 56-224 224 224 224-56 56-224-224-224 224Z"/></svg>
                                </a>
                            <?php endif; ?>
                        </div>
                    </form>
                <?php else: ?>
                    <form method="GET" action="inventory.php" class="header-search-form" onsubmit="event.preventDefault();">
                        <input type="hidden" name="filter" value="<?php echo htmlspecialchars($filter); ?>">
                        <?php if (!empty($category)): ?>
                            <input type="hidden" name="category" value="<?php echo htmlspecialchars($category); ?>">
                        <?php endif; ?>
                        <div class="header-search-wrap">
                            <svg class="header-search-icon" xmlns="http://www.w3.org/2000/svg" height="18px" viewBox="0 -960 960 960" width="18px" fill="currentColor"><path d="M784-120 532-372q-30 24-69 38t-83 14q-109 0-184.5-75.5T120-580q0-109 75.5-184.5T380-840q109 0 184.5 75.5T640-580q0 44-14 83t-38 69l252 252-56 56ZM380-400q75 0 127.5-52.5T560-580q0-75-52.5-127.5T380-760q-75 0-127.5 52.5T200-580q0 75 52.5 127.5T380-400Z"/></svg>
                            <input type="text" name="search" id="searchInput" class="header-search-input" placeholder="Search name, SKU, barcode..." value="<?php echo htmlspecialchars($search); ?>" autocomplete="off" oninput="filterInventoryTableLive(this.value)">
                            <button type="button" id="clearSearchBtn" onclick="clearLiveSearch()" class="header-search-clear" style="display: <?php echo !empty($search) ? 'inline-flex' : 'none'; ?>; background: none; border: none; font-size: inherit; line-height: 1;" title="Clear search">
                                <svg xmlns="http://www.w3.org/2000/svg" height="16px" viewBox="0 -960 960 960" width="16px" fill="currentColor"><path d="m256-200-56-56 224-224-224-224 56-56 224 224 224-224 56 56-224 224 224 224-56 56-224-224-224 224Z"/></svg>
                            </button>
                        </div>
                    </form>
                <?php endif; ?>
            </div>
            <h1 class="page-title">Inventory</h1>
            <div class="header-right">
                <?php include 'includes/notif_bell.php'; ?>
                <div class="user-profile-section user-header-info">
                    <?php include 'includes/theme_toggle.php'; ?>
                    <div class="user-profile-details">
                        <span class="user-role <?php echo strtolower(str_replace(' ', '_', $Role)); ?>"><?php echo htmlspecialchars(str_replace('_', ' ', $Role)); ?></span>
                        <span class="user-name"><?php echo htmlspecialchars($First_Name . ' ' . $Last_Name); ?></span>
                    </div>
                    <div class="user-avatar-circle <?php echo strtolower(str_replace(' ', '_', $Role)); ?>">
                        <i class="fas fa-user"></i>
                    </div>
                </div>
            </div>
        </div>

        <!-- Success/Error Messages will display as toast boxes -->
        <div id="inventoryMessage" style="display:none;" data-success="<?php echo htmlspecialchars($success_msg); ?>"
            data-error="<?php echo htmlspecialchars($error_msg); ?>"></div>

        <!-- Stats Grid -->
        <?php if ($filter === 'promos'): ?>
            <h2 class="section-title"><i class="fas fa-tags"></i> Promotions Overview</h2>
        <?php else: ?>
            <h2 class="section-title"><i class="fas fa-boxes"></i> Inventory Overview</h2>
        <?php endif; ?>
        <div class="stats-grid <?= ($filter === 'promos') ? 'promo-stats-grid' : '' ?>">
            <?php if ($filter !== 'promos'): ?>
                <div class="stat-box total">
                    <div class="number"><?php echo $totalItems; ?></div>
                    <h3>Total Variants</h3>
                </div>
                <div class="stat-box low">
                    <div class="number"><?php echo $lowStockCount; ?></div>
                    <h3>Low Stock</h3>
                </div>
                <div class="stat-box out">
                    <div class="number"><?php echo $outOfStockCount; ?></div>
                    <h3>Out of Stock</h3>
                </div>
                <div class="stat-box value">
                    <div class="number">₱<?php echo number_format($totalValue, 2); ?></div>
                    <h3>Expected Total Sales</h3>
                </div>
            <?php else: ?>
                <div class="stat-box total">
                    <div class="number"><?php echo $totalPromos; ?></div>
                    <h3>Total Promos</h3>
                </div>
                <div class="stat-box active">
                    <div class="number"><?php echo $activePromosCount; ?></div>
                    <h3>Currently Running</h3>
                </div>
            <?php endif; ?>
        </div>

        <?php if ($filter === 'promos'): ?>
            <h2 class="section-title"><i class="fas fa-bullhorn"></i> Active &amp; Scheduled Campaigns</h2>
        <?php else: ?>
            <h2 class="section-title"><i class="fas fa-list"></i> Stock Inventory List</h2>
        <?php endif; ?>

        <!-- Actions & Filter Toolbar -->
        <?php if ($filter !== 'promos'): ?>
            <div class="user-toolbar">
                <form method="GET" action="inventory.php" id="filterForm" class="user-filter-controls" style="margin: 0;">
                    <?php if (!empty($search)): ?>
                        <input type="hidden" name="search" value="<?php echo htmlspecialchars($search); ?>">
                    <?php endif; ?>
                    <div class="user-filter-group">
                        <label for="category-select"><i class="fas fa-tags"></i> Category</label>
                        <select id="category-select" name="category" onchange="document.getElementById('filterForm').submit()">
                            <option value="">All Categories</option>
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?php echo $cat['Category_ID']; ?>" <?php echo $category == $cat['Category_ID'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($cat['Category_Name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="user-filter-group">
                        <label for="status-select"><i class="fas fa-filter"></i> Status</label>
                        <select id="status-select" name="filter" onchange="document.getElementById('filterForm').submit()">
                            <option value="all" <?php echo ($filter == 'all' || empty($filter)) ? 'selected' : ''; ?>>All Status</option>
                            <option value="instock" <?php echo $filter == 'instock' ? 'selected' : ''; ?>>In Stock</option>
                            <option value="low" <?php echo $filter == 'low' ? 'selected' : ''; ?>>Low Stock</option>
                            <option value="out" <?php echo $filter == 'out' ? 'selected' : ''; ?>>Out of Stock</option>
                        </select>
                    </div>
                </form>

                <?php if ($Role != 'CASHIER'): ?>
                    <div class="user-toolbar-actions">
                        <button type="button" id="addProductStockButton" class="btn btn-primary product"
                            aria-label="Add Product" title="Add Product"
                            onclick="openAddProductModal()">
                            <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M440-440H200v-80h240v-240h80v240h240v80H520v240h-80v-240Z"/></svg> Add Product / Stock
                        </button>
                    </div>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="user-toolbar">
                <form method="GET" action="inventory.php" class="user-filter-controls" style="margin: 0;">
                    <input type="hidden" name="filter" value="promos">
                    <?php if (!empty($search)): ?>
                        <input type="hidden" name="search" value="<?php echo htmlspecialchars($search); ?>">
                    <?php endif; ?>
                    <div class="user-filter-group">
                        <label for="promo-type-select"><i class="fas fa-tag"></i> Type</label>
                        <select id="promo-type-select" name="type" onchange="this.form.submit()">
                            <option value="all">All Types</option>
                            <option value="PERCENTAGE" <?php echo (isset($_GET['type']) && $_GET['type'] == 'PERCENTAGE') ? 'selected' : ''; ?>>Percentage</option>
                            <option value="FIXED" <?php echo (isset($_GET['type']) && $_GET['type'] == 'FIXED') ? 'selected' : ''; ?>>Fixed Amount</option>
                            <option value="B1T1" <?php echo (isset($_GET['type']) && $_GET['type'] == 'B1T1') ? 'selected' : ''; ?>>Buy 1 Take 1</option>
                            <option value="Promotional_Price" <?php echo (isset($_GET['type']) && $_GET['type'] == 'Promotional_Price') ? 'selected' : ''; ?>>Promotional Price</option>
                        </select>
                    </div>
                </form>

                <div class="user-toolbar-actions">
                    <button type="button" class="btn btn-primary promo-create-button" onclick="openPromoModal()">
                        <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M440-440H200v-80h240v-240h80v240h240v80H520v240h-80v-240Z"/></svg> Create New Promo
                    </button>
                </div>
            </div>
        <?php endif; ?>

        <!-- Main Content Area -->
        <?php if ($filter !== 'promos'): ?>
            <div class="inventory-table-container" style="background: transparent; border: none; box-shadow: none; padding: 0;">
                <?php if (count($inventory) > 0): ?>
                    <div style="overflow-x: auto;">
                        <table id="mainInventoryTable">
                            <thead>
                                <tr>
                                    <th class="sortable-th" onclick="sortInventoryTable(0, 'string')"
                                        title="Click to sort by Product Details" style="cursor: pointer; user-select: none;">
                                        <div style="display:flex; align-items:center; justify-content:space-between; gap:6px;">
                                            <span>Product Details</span>
                                            <i class="fas fa-sort sort-icon" style="opacity:0.35; font-size:0.8em;"></i>
                                        </div>
                                    </th>
                                    <th class="sortable-th" onclick="sortInventoryTable(1, 'string')"
                                        title="Click to sort by Barcode" style="cursor: pointer; user-select: none;">
                                        <div style="display:flex; align-items:center; justify-content:space-between; gap:6px;">
                                            <span>Barcode</span>
                                            <i class="fas fa-sort sort-icon" style="opacity:0.35; font-size:0.8em;"></i>
                                        </div>
                                    </th>
                                    <th class="sortable-th" onclick="sortInventoryTable(2, 'string')"
                                        title="Click to sort by Brand" style="cursor: pointer; user-select: none;">
                                        <div style="display:flex; align-items:center; justify-content:space-between; gap:6px;">
                                            <span>Brand</span>
                                            <i class="fas fa-sort sort-icon" style="opacity:0.35; font-size:0.8em;"></i>
                                        </div>
                                    </th>
                                    <th class="sortable-th" onclick="sortInventoryTable(3, 'string')"
                                        title="Click to sort by Category" style="cursor: pointer; user-select: none;">
                                        <div style="display:flex; align-items:center; justify-content:space-between; gap:6px;">
                                            <span>Category</span>
                                            <i class="fas fa-sort sort-icon" style="opacity:0.35; font-size:0.8em;"></i>
                                        </div>
                                    </th>
                                    <th class="sortable-th" onclick="sortInventoryTable(4, 'string')"
                                        title="Click to sort by Variant" style="cursor: pointer; user-select: none;">
                                        <div style="display:flex; align-items:center; justify-content:space-between; gap:6px;">
                                            <span>Variant</span>
                                            <i class="fas fa-sort sort-icon" style="opacity:0.35; font-size:0.8em;"></i>
                                        </div>
                                    </th>
                                    <?php if ($Role == 'ADMIN'): ?>
                                        <th class="sortable-th" onclick="sortInventoryTable(5, 'number')"
                                            title="Click to sort by Cost Price" style="cursor: pointer; user-select: none;">
                                            <div style="display:flex; align-items:center; justify-content:space-between; gap:6px;">
                                                <span>Cost</span>
                                                <i class="fas fa-sort sort-icon" style="opacity:0.35; font-size:0.8em;"></i>
                                            </div>
                                        </th>
                                    <?php endif; ?>
                                    <th class="sortable-th"
                                        onclick="sortInventoryTable(<?= $Role == 'ADMIN' ? 6 : 5 ?>, 'number')"
                                        title="Click to sort by Selling Price" style="cursor: pointer; user-select: none;">
                                        <div style="display:flex; align-items:center; justify-content:space-between; gap:6px;">
                                            <span>Price</span>
                                            <i class="fas fa-sort sort-icon" style="opacity:0.35; font-size:0.8em;"></i>
                                        </div>
                                    </th>
                                    <th class="sortable-th"
                                        onclick="sortInventoryTable(<?= $Role == 'ADMIN' ? 7 : 6 ?>, 'number')"
                                        title="Click to sort by Stock Quantity" style="cursor: pointer; user-select: none;">
                                        <div style="display:flex; align-items:center; justify-content:space-between; gap:6px;">
                                            <span>Stock</span>
                                            <i class="fas fa-sort sort-icon" style="opacity:0.35; font-size:0.8em;"></i>
                                        </div>
                                    </th>
                                    <th class="sortable-th"
                                        onclick="sortInventoryTable(<?= $Role == 'ADMIN' ? 8 : 7 ?>, 'string')"
                                        title="Click to sort by Status" style="cursor: pointer; user-select: none;">
                                        <div style="display:flex; align-items:center; justify-content:space-between; gap:6px;">
                                            <span>Status</span>
                                            <i class="fas fa-sort sort-icon" style="opacity:0.35; font-size:0.8em;"></i>
                                        </div>
                                    </th>
                                    <th class="sortable-th"
                                        onclick="sortInventoryTable(<?= $Role == 'ADMIN' ? 9 : 8 ?>, 'date')"
                                        title="Click to sort by Last Updated" style="cursor: pointer; user-select: none;">
                                        <div style="display:flex; align-items:center; justify-content:space-between; gap:6px;">
                                            <span>Last Updated</span>
                                            <i class="fas fa-sort sort-icon" style="opacity:0.35; font-size:0.8em;"></i>
                                        </div>
                                    </th>
                                    <?php if ($Role != 'CASHIER'): ?>
                                        <th>Actions</th>
                                    <?php endif; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($inventory as $item): ?>
                                    <?php
                                    // Skip items that have never been updated yet (display 'Never')
                                    if (empty($item['Last_Updated']) || $item['Last_Updated'] === '0000-00-00 00:00:00') {
                                        continue;
                                    }
                                    ?>
                                    <tr>
                                        <td>
                                            <div style="display: flex; align-items: center; gap: 10px;">
                                                <?php
                                                $img = !empty($item['Variant_Image']) ? $item['Variant_Image'] : $item['Image_Path'];
                                                $is_url = filter_var($img, FILTER_VALIDATE_URL) !== false;
                                                if (!empty($img) && ($is_url || file_exists($img))):
                                                    ?>
                                                    <img src="<?php echo htmlspecialchars($img); ?>" alt="Product"
                                                        style="width: 40px; height: 40px; object-fit: cover; border-radius: 5px;">
                                                <?php else: ?>
                                                    <div
                                                        style="width: 40px; height: 40px; background: #eee; border-radius: 5px; display: flex; align-items: center; justify-content: center; color: #aaa;">
                                                        <i class="fas fa-image"></i>
                                                    </div>
                                                <?php endif; ?>
                                                <div>
                                                    <div style="font-weight: 700;"><?php echo htmlspecialchars($item['SKU']); ?>
                                                    </div>
                                                    <div style="font-size: 0.85rem; color: var(--text-secondary);">
                                                        <?php echo htmlspecialchars($item['Product_Name']); ?>
                                                    </div>
                                                </div>
                                            </div>
                                        </td>
                                        <td>
                                            <span style="font-family: monospace; font-size: 0.9em; color: var(--text-secondary);">
                                                <?php echo htmlspecialchars($item['Barcode'] ?: 'N/A'); ?>
                                            </span>
                                        </td>
                                        <td><?php echo htmlspecialchars($item['Brand']); ?></td>
                                        <td><?php echo htmlspecialchars($item['Category_Name']); ?></td>
                                        <td>
                                            <span class="variant-info"><?php echo htmlspecialchars($item['Color_Name']); ?></span>
                                            <span
                                                class="variant-info"><?php echo htmlspecialchars($item['Size'] . ' ' . $item['Size_Unit']); ?></span>
                                        </td>
                                        <?php if ($Role == 'ADMIN'): ?>
                                            <td>₱<?php echo number_format($item['Cost_Price'], 2); ?></td>
                                        <?php endif; ?>
                                        <td>₱<?php echo number_format($item['Selling_Price'], 2); ?></td>
                                        <td>
                                            <strong style="font-size: 1.2em;" class="dynamic-stock-qty"
                                                data-variant-id="<?php echo $item['Variant_ID'] ?? ''; ?>">
                                                <?php echo $item['Quantity_In_Stock']; ?>
                                            </strong>
                                        </td>
                                        <td class="dynamic-stock-badge" data-variant-id="<?php echo $item['Variant_ID'] ?? ''; ?>">
                                            <?php
                                            $stock = $item['Quantity_In_Stock'];
                                            if ($stock == 0) {
                                                echo '<span class="stock-badge stock-out">Out</span>';
                                            } elseif ($stock <= 2 AND $stock != 0) {
                                                echo '<span class="stock-badge stock-low">Low</span>';
                                            } else {
                                                echo '<span class="stock-badge stock-good">Good</span>';
                                            }
                                            ?>
                                        </td>
                                        <td>
                                            <?php
                                            echo $item['Last_Updated']
                                                ? date('M d, Y g:i A', strtotime($item['Last_Updated']))
                                                : 'Never';
                                            ?>
                                        </td>
                                        <?php if ($Role != 'CASHIER'): ?>
                                            <td>
                                                <div class="action-btns">
                                                    <button class="btn btn-sm btn-warning edit-stock-btn"
                                                        data-variant-id="<?php echo $item['Variant_ID']; ?>"
                                                        data-sku="<?php echo htmlspecialchars($item['SKU'], ENT_QUOTES); ?>"
                                                        data-stock="<?php echo $item['Quantity_In_Stock']; ?>"
                                                        data-name="<?php echo htmlspecialchars($item['Product_Name'], ENT_QUOTES); ?>"
                                                        onclick="handleEditBtnClick(this)">
                                                        <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M200-200h57l391-391-57-57-391 391v57Zm-80 80v-170l528-527q12-11 26.5-17t30.5-6q16 0 31 6t26 18l55 56q12 11 17.5 26t5.5 30q0 16-5.5 30.5T817-647L290-120H120Zm640-584-56-56 56 56Zm-141 85-28-29 57 57-29-28Z"/></svg>
                                                    </button>
                                                    <button class="btn btn-sm btn-info history-btn"
                                                        data-variant-id="<?php echo $item['Variant_ID']; ?>"
                                                        data-sku="<?php echo htmlspecialchars($item['SKU'], ENT_QUOTES); ?>"
                                                        onclick="handleHistoryBtnClick(this)">
                                                        <i class="fas fa-history"></i>
                                                    </button>
                                                </div>
                                            </td>
                                        <?php endif; ?>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>

                    <!-- Pagination Controls -->
                    <?php if ($total_pages > 1): ?>
                        <div class="pagination-container"
                            style="margin-top: 20px; display: flex; justify-content: center; gap: 5px;">
                            <?php
                            $queryParams = $_GET;
                            unset($queryParams['page']);
                            $queryString = http_build_query($queryParams);
                            $base_url = "inventory.php?" . ($queryString ? $queryString . "&" : "");
                            ?>

                            <?php if ($current_page > 1): ?>
                                <a href="<?php echo $base_url; ?>page=1" class="btn btn-sm btn-outline"><i
                                        class="fas fa-angle-double-left"></i> First</a>
                                <a href="<?php echo $base_url; ?>page=<?php echo $current_page - 1; ?>"
                                    class="btn btn-sm btn-outline"><i class="fas fa-angle-left"></i> Prev</a>
                            <?php endif; ?>

                            <span style="display: flex; align-items: center; padding: 0 15px; font-weight: 600;">
                                Page <?php echo $current_page; ?> of <?php echo $total_pages; ?>
                            </span>

                            <?php if ($current_page < $total_pages): ?>
                                <a href="<?php echo $base_url; ?>page=<?php echo $current_page + 1; ?>"
                                    class="btn btn-sm btn-outline">Next <i class="fas fa-angle-right"></i></a>
                                <a href="<?php echo $base_url; ?>page=<?php echo $total_pages; ?>" class="btn btn-sm btn-outline">Last
                                    <i class="fas fa-angle-double-right"></i></a>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                <?php else: ?>
                    <div class="empty-state">
                        <i class="fas fa-inbox"></i>
                        <h3>No inventory items found</h3>
                        <p>Try adjusting your filters or add products first.</p>
                    </div>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <!-- Promotions Categorized Grid View -->
            <?php
            $renderPromoCard = function ($p) use ($conn, $promoProductQtys) {
                $nowDt = date('Y-m-d H:i:s');
                $endDt = $p['End_DateTime'] ?? ($p['End_Date'] . ' 23:59:59');
                $startDt = $p['Start_DateTime'] ?? ($p['Start_Date'] . ' 00:00:00');
                $isExpired = $nowDt > $endDt;
                $isFuture = $nowDt < $startDt;
                $statusClass = 'status-inactive';
                if ($p['Is_Active']) {
                    if ($isExpired)
                        $statusClass = 'status-expired';
                    else if ($isFuture)
                        $statusClass = 'status-inactive';
                    else
                        $statusClass = 'status-active';
                }
                $linkedProds = getPromoProducts($conn, $p['Promo_ID']);
                ?>
                <div class="promo-card">
                    <div class="promo-header">
                        <div>
                            <h3 style="margin: 8px 0 2px 0;"><?= htmlspecialchars($p['Promo_Name']) ?></h3>
                        </div>
                        <div class="action-btns">
                            <button type="button" class="btn btn-sm btn-warning promo-edit-btn"
                                data-promo='<?= htmlspecialchars(json_encode($p, JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8') ?>'
                                data-linked-prods='<?= htmlspecialchars(json_encode($linkedProds, JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8') ?>'
                                data-qtys='<?= htmlspecialchars(json_encode(array_map(fn($r) => $r["qty_limit"], $promoProductQtys[$p["Promo_ID"]] ?? []), JSON_HEX_APOS | JSON_HEX_QUOT), ENT_QUOTES, 'UTF-8') ?>'><svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M200-200h57l391-391-57-57-391 391v57Zm-80 80v-170l528-527q12-11 26.5-17t30.5-6q16 0 31 6t26 18l55 56q12 11 17.5 26t5.5 30q0 16-5.5 30.5T817-647L290-120H120Zm640-584-56-56 56 56Zm-141 85-28-29 57 57-29-28Z"/></svg></button>
                            <form method="POST" style="display: inline;" onsubmit="return confirm('Delete this promo?')">
                                <input type="hidden" name="delete_promo" value="1">
                                <input type="hidden" name="promo_id" value="<?= $p['Promo_ID'] ?>">
                                <button type="submit" class="btn btn-sm btn-error"><svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M600-240v-80h160v80H600Zm0-320v-80h280v80H600Zm0 160v-80h240v80H600ZM120-640H80v-80h160v-60h160v60h160v80h-40v360q0 33-23.5 56.5T440-200H200q-33 0-56.5-23.5T120-280v-360Zm80 0v360h240v-360H200Zm0 0v360-360Z"/></svg></button>
                            </form>
                        </div>
                    </div>

                    <div class="promo-value">
                        <?php if ($p['Discount_Type'] == 'PERCENTAGE')
                            echo $p['Discount_Value'] . '% OFF';
                        else if ($p['Discount_Type'] == 'FIXED')
                            echo '₱' . number_format($p['Discount_Value'], 2) . ' OFF';
                        else if ($p['Discount_Type'] == 'PROMOTIONAL_PRICE')
                            echo '₱' . number_format($p['Discount_Value'], 2) . ' PROMO';
                        else
                            echo 'BUY 1 GET 1'; ?>
                    </div>

                    <div class="promo-details">
                        <p><i class="fas fa-calendar-alt"></i> <?= date('M d', strtotime($p['Start_DateTime'])) ?> -
                            <?= date('M d, Y', strtotime($p['End_DateTime'])) ?>
                        </p>
                        <p><i class="fas fa-tag"></i> <?= count($linkedProds) ?> Products linked</p>
                    </div>

                    <div style="display: flex; justify-content: space-between; align-items: center;">
                        <span style="font-size: 0.8rem;">
                            <span class="promo-status-dot <?= $statusClass ?>"></span>
                            <?php if ($isExpired)
                                echo "Expired";
                            else if ($p['Is_Active'])
                                echo "Running";
                            else
                                echo "Inactive"; ?>
                        </span>
                        <form method="POST">
                            <input type="hidden" name="toggle_status" value="1">
                            <input type="hidden" name="promo_id" value="<?= $p['Promo_ID'] ?>">
                            <input type="hidden" name="status" value="<?= $p['Is_Active'] ? 0 : 1 ?>">
                            <?php
                            $activateBtnDisabled = !$p['Is_Active'] && $isExpired;
                            $activateBtnTitle = $activateBtnDisabled ? 'Cannot activate: promotion has expired' : '';
                            $activateBtnStyle = $p['Is_Active']
                                ? 'background:#e74c3c;'
                                : ($activateBtnDisabled ? 'background:#444;cursor:not-allowed;opacity:0.5;' : 'background:#2ecc71;');
                            ?>
                            <button type="submit" class="btn btn-sm"
                                style="<?= $activateBtnStyle ?> color:#fff; border:none; padding:5px 10px; border-radius:4px;"
                                <?= $activateBtnDisabled ? 'disabled title="' . $activateBtnTitle . '"' : '' ?>>
                                <?= $p['Is_Active'] ? 'Deactivate' : 'Activate' ?>
                            </button>
                        </form>
                    </div>
                </div>
                <?php
            };

            $activePromosList = [];
            $inactivePromosList = [];
            $expiredPromosList = [];

            foreach ($promoList as $p) {
                $nowDt = date('Y-m-d H:i:s');
                $endDt = $p['End_DateTime'] ?? ($p['End_Date'] . ' 23:59:59');
                $isExpired = $nowDt > $endDt;

                if ($isExpired) {
                    $expiredPromosList[] = $p;
                } else if ($p['Is_Active']) {
                    $activePromosList[] = $p;
                } else {
                    $inactivePromosList[] = $p;
                }
            }
            ?>

            <?php if (empty($promoList)): ?>
                <div class="card" style="grid-column: 1/-1; text-align: center; padding: 40px;">
                    <i class="fas fa-tag" style="font-size: 3em; opacity: 0.2; margin-bottom: 15px;"></i>
                    <h3>No promotions found</h3>
                    <p>Click "Create New Promo" to get started.</p>
                </div>
            <?php else: ?>
                <div class="promo-v-scroller" id="promoVScroller">
                    <!-- 1. ACTIVE PROMOTIONS SECTION -->
                    <div class="promo-section" style="margin-bottom: 35px;">
                        <h3
                            style="margin: 0 0 15px 0; font-size: 1.15rem; display: flex; align-items: center; gap: 10px; color: #fff; border-bottom: 1px solid #222; padding-bottom: 10px;">
                            Active Promotions
                        </h3>
                        <?php if (!empty($activePromosList)): ?>
                            <div class="promo-card-grid">
                                <?php foreach ($activePromosList as $p)
                                    $renderPromoCard($p); ?>
                            </div>
                        <?php else: ?>
                            <div
                                style="background: rgba(255,255,255,0.02); border: 1px dashed #333; border-radius: 8px; padding: 20px; text-align: center; color: #777; font-size: 0.88rem;">
                                <i class="fas fa-info-circle" style="margin-right: 5px;"></i> No active promotions running right
                                now.
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- 2. INACTIVE PROMOTIONS SECTION -->
                    <div class="promo-section" style="margin-bottom: 35px;">
                        <h3
                            style="margin: 0 0 15px 0; font-size: 1.15rem; display: flex; align-items: center; gap: 10px; color: #fff; border-bottom: 1px solid #222; padding-bottom: 10px;">
                            Inactive Promotions
                        </h3>
                        <?php if (!empty($inactivePromosList)): ?>
                            <div class="promo-card-grid">
                                <?php foreach ($inactivePromosList as $p)
                                    $renderPromoCard($p); ?>
                            </div>
                        <?php else: ?>
                            <div
                                style="background: rgba(255,255,255,0.02); border: 1px dashed #333; border-radius: 8px; padding: 20px; text-align: center; color: #777; font-size: 0.88rem;">
                                <i class="fas fa-info-circle" style="margin-right: 5px;"></i> No inactive promotions.
                            </div>
                        <?php endif; ?>
                    </div>

                    <!-- 3. EXPIRED PROMOTIONS SECTION -->
                    <div class="promo-section" style="margin-bottom: 35px;">
                        <h3
                            style="margin: 0 0 15px 0; font-size: 1.15rem; display: flex; align-items: center; gap: 10px; color: #fff; border-bottom: 1px solid #222; padding-bottom: 10px;">
                            Expired Promotions
                        </h3>
                        <?php if (!empty($expiredPromosList)): ?>
                            <div class="promo-card-grid">
                                <?php foreach ($expiredPromosList as $p)
                                    $renderPromoCard($p); ?>
                            </div>
                        <?php else: ?>
                            <div
                                style="background: rgba(255,255,255,0.02); border: 1px dashed #333; border-radius: 8px; padding: 20px; text-align: center; color: #777; font-size: 0.88rem;">
                                <i class="fas fa-info-circle" style="margin-right: 5px;"></i> No expired promotions.
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <!-- Adjust Stock Modal -->
    <div id="adjustModal" class="modal"
        style="display:none; align-items:center; justify-content:center; position:fixed; z-index:99999; inset:0; overflow-y:auto; padding:20px; box-sizing:border-box; background:rgba(0,0,0,0.7); backdrop-filter:blur(4px);">
        <div class="modal-content"
            style="width:95%; max-width:700px; max-height:90vh; overflow-y:auto; box-sizing:border-box; transform:none; border-radius:12px; box-shadow:0 14px 45px rgba(0,0,0,0.35); padding:20px 24px; margin:auto; position:relative;">

            <!-- Modal Header (sticky so it stays fixed while content scrolls) -->
            <div
                style="position:sticky; top:-16px; z-index:5; background:var(--bg-surface); display:flex; justify-content:space-between; align-items:center; margin-bottom:12px; padding:16px 0 8px; border-bottom:1px solid var(--border-color);">
                <div style="display:flex; align-items:center; gap:10px;">
                    <div>
                        <h2 style="margin:0; font-size:1.08rem; font-weight:700; color:var(--text-primary);">Edit
                            Product & Stock Adjustment</h2>
                        <span style="font-size:0.75rem; color:var(--text-secondary);">Update specifications, variant
                            attributes, and manage inventory deductions.</span>
                    </div>
                </div>
                <span class="close" onclick="closeAdjustModal()"
                    style="font-size:1.35rem; line-height:1; color:var(--text-secondary); cursor:pointer; width:28px; height:28px; display:flex; align-items:center; justify-content:center; border-radius:6px; transition:0.2s;"
                    onmouseover="this.style.background='rgba(255,255,255,0.08)'"
                    onmouseout="this.style.background='transparent'">&times;</span>
            </div>

            <form id="adjustForm" method="POST" action="adjust_stock.php" enctype="multipart/form-data"
                onsubmit="return handleAdjustSave(event);">
                <input type="hidden" name="variant_id" id="variant_id">
                <input type="hidden" name="adjustment_type" id="adjustment_type" value="remove">
                <input type="hidden" name="action_type" value="save_all">

                <div style="display:flex; gap:16px; align-items:flex-start;">
                    <!-- Left Column: Visuals -->
                    <div
                        style="flex: 0 0 190px; display:flex; flex-direction:column; gap:10px; border-right: 1px solid var(--border-color, rgba(255,255,255,0.08)); padding-right: 14px;">
                        <div
                            style="background:rgba(255,255,255,0.02); border:1px solid var(--border-color, rgba(255,255,255,0.06)); border-radius:8px; padding:8px; text-align:center;">
                            <span
                                style="color:var(--text-secondary); font-size:0.7rem; font-weight:600; text-transform:uppercase; letter-spacing:0.5px; display:block; margin-bottom:6px;">Product
                                Image</span>
                            <img id="adj_product_image" src=""
                                style="width: 75px; height: 75px; object-fit: cover; border-radius: 6px; border: 1px solid rgba(255,255,255,0.1); background:rgba(0,0,0,0.3); margin:0 auto; display:block;"
                                alt="Product Image">
                        </div>
                        <div
                            style="background:rgba(255,255,255,0.02); border:1px solid var(--border-color, rgba(255,255,255,0.06)); border-radius:8px; padding:8px; text-align:center;">
                            <span
                                style="color:var(--text-secondary); font-size:0.7rem; font-weight:600; text-transform:uppercase; letter-spacing:0.5px; display:block; margin-bottom:6px;">Variant
                                Image</span>
                            <img id="adj_variant_image" src=""
                                style="width: 100%; aspect-ratio: 1; max-height:115px; object-fit: cover; border-radius: 6px; border: 1px solid rgba(255,255,255,0.1); background:rgba(0,0,0,0.3); display:block;"
                                alt="Variant Image">
                        </div>
                    </div>

                    <!-- Right Column: Form Fields & Settings -->
                    <div style="flex:1; display:flex; flex-direction:column; gap:10px;">

                        <!-- Section 1: Product & Variant Information -->
                        <div
                            style="background:rgba(255,255,255,0.02); border:1px solid var(--border-color, rgba(255,255,255,0.06)); border-radius:8px; padding:10px 14px;">
                            <div
                                style="font-size:0.78rem; font-weight:700; text-transform:uppercase; letter-spacing:0.5px; color:var(--text-secondary); margin-bottom:10px; display:flex; align-items:center; gap:6px;">
                                Product & Variant Details
                            </div>

                            <div style="display:grid; grid-template-columns: 1fr 1fr; gap:12px;">
                                <!-- Product Name -->
                                <div class="form-group" style="grid-column: span 2;">
                                    <label
                                        style="font-size:0.8rem; font-weight:600; color:var(--text-secondary); margin-bottom:4px;">Product
                                        Name</label>
                                    <input type="text" name="edit_product_name" id="edit_product_name"
                                        class="form-control" placeholder="Enter product name"
                                        style="height:36px; font-size:0.88rem;">
                                </div>

                                <!-- Category Combo Box -->
                                <div class="form-group">
                                    <label
                                        style="font-size:0.8rem; font-weight:600; color:var(--text-secondary); margin-bottom:4px;">Category</label>
                                    <select name="edit_category_id" id="edit_category_id" class="form-control"
                                        onchange="checkEditNewOption(this, 'edit_new_category_input'); onEditCategoryChange(this);"
                                        style="height:36px; font-size:0.88rem;">
                                        <option value="">-- Select Category --</option>
                                        <?php foreach ($categories as $cat): ?>
                                            <option value="<?php echo $cat['Category_ID']; ?>">
                                                <?php echo htmlspecialchars($cat['Category_Name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                        <option value="ADD_NEW">+ Add New Category</option>
                                    </select>
                                    <input type="text" name="edit_new_category" id="edit_new_category_input"
                                        placeholder="Enter new category name" class="form-control"
                                        style="display:none; margin-top:6px; height:34px; font-size:0.85rem;">
                                </div>

                                <!-- Supplier Combo Box -->
                                <div class="form-group">
                                    <label
                                        style="font-size:0.8rem; font-weight:600; color:var(--text-secondary); margin-bottom:4px;">Supplier</label>
                                    <select name="edit_supplier_id" id="edit_supplier_id" class="form-control"
                                        onchange="if (typeof window.onEditSupplierChange === 'function') window.onEditSupplierChange(this.value); var e=document.getElementById('edit_supplier_err'); if(e){e.style.display='none';} this.style.borderColor='';"
                                        style="height:36px; font-size:0.88rem;">

                                        <?php foreach ($suppliers as $sup): ?>
                                            <option value="<?php echo $sup['Supplier_ID']; ?>">
                                                <?php echo htmlspecialchars($sup['Supplier_Name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <!-- Supplier Variants Summary & Stock Breakdown -->
                                    <div id="edit_supplier_info_box"
                                        style="display:none; margin-top:8px; background:rgba(255,255,255,0.03); border:1px solid rgba(255,255,255,0.08); border-radius:8px; padding:8px 10px;">
                                        <div
                                            style="display:flex; justify-content:space-between; align-items:center; margin-bottom:4px;">
                                            <span
                                                style="font-size:0.75rem; font-weight:700; text-transform:uppercase; letter-spacing:0.5px; color:var(--text-secondary);">
                                                Supplier Variants
                                            </span>
                                            <span id="edit_sup_summary_badge"
                                                style="background:rgba(255,255,255,0.06); color:var(--text-secondary); border:1px solid rgba(255,255,255,0.1); font-size:0.7rem; font-weight:600; padding:1px 7px; border-radius:8px;">0
                                                variants</span>
                                        </div>
                                        <div id="edit_supplier_variants_list"
                                            style="max-height:85px; overflow-y:auto; font-size:0.75rem; color:var(--text-secondary);">
                                        </div>
                                    </div>
                                </div>

                                <!-- Size Combo Box -->
                                <div class="form-group">
                                    <label
                                        style="font-size:0.8rem; font-weight:600; color:var(--text-secondary); margin-bottom:4px;">Size</label>
                                    <div id="edit_size_wrap">
                                        <select name="edit_size_id" id="edit_size_id" class="form-control"
                                            onchange="checkEditNewOption(this, 'edit_new_size_input')"
                                            style="height:36px; font-size:0.88rem;">
                                            <option value="">-- Select Size --</option>
                                            <?php foreach ($sizes as $s): ?>
                                                <option value="<?php echo $s['Size_ID']; ?>">
                                                    <?php echo htmlspecialchars($s['Size']); ?>
                                                </option>
                                            <?php endforeach; ?>
                                            <option value="ADD_NEW">+ Add New Size</option>
                                        </select>
                                        <input type="text" name="edit_new_size" id="edit_new_size_input"
                                            placeholder="Enter new size (e.g. 10.5)" class="form-control"
                                            style="display:none; margin-top:6px; height:34px; font-size:0.85rem;">
                                    </div>
                                </div>

                                <!-- Color Combo Box -->
                                <div class="form-group">
                                    <label
                                        style="font-size:0.8rem; font-weight:600; color:var(--text-secondary); margin-bottom:4px;">Color</label>
                                    <select name="edit_color_id" id="edit_color_id" class="form-control"
                                        onchange="checkEditNewOption(this, 'edit_new_color_input')"
                                        style="height:36px; font-size:0.88rem;">
                                        <option value="">-- Select Color --</option>
                                        <?php foreach ($filtered_colors as $c): ?>
                                            <option value="<?php echo $c['Color_ID']; ?>">
                                                <?php echo htmlspecialchars($c['Color_Name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                        <option value="ADD_NEW">+ Add New Color</option>
                                    </select>
                                    <input type="text" name="edit_new_color" id="edit_new_color_input"
                                        placeholder="Enter new color name" class="form-control"
                                        style="display:none; margin-top:6px; height:34px; font-size:0.85rem;"
                                        oninput="filterColorInput(this)">
                                </div>

                                <!-- SKU & Barcode (Readonly) -->
                                <div class="form-group">
                                    <label
                                        style="font-size:0.8rem; font-weight:600; color:var(--text-secondary); margin-bottom:4px;">SKU</label>
                                    <input type="text" name="edit_sku" id="sku_display" class="form-control" readonly
                                        style="height:36px; font-size:0.88rem; background:rgba(0,0,0,0.25); opacity:0.85;">
                                </div>
                                <div class="form-group">
                                    <label
                                        style="font-size:0.8rem; font-weight:600; color:var(--text-secondary); margin-bottom:4px;">Barcode</label>
                                    <input type="text" name="edit_barcode" id="barcode_display" class="form-control"
                                        readonly
                                        style="height:36px; font-size:0.88rem; background:rgba(0,0,0,0.25); opacity:0.85;">
                                </div>

                                <!-- Image URLs -->
                                <div class="form-group" style="grid-column: span 2;">
                                    <label
                                        style="font-size:0.8rem; font-weight:600; color:var(--text-secondary); margin-bottom:4px;">Product Image URL</label>
                                    <input type="url" name="edit_product_image_url" id="edit_product_image_url"
                                        class="form-control" placeholder="https://example.com/product.jpg"
                                        style="height:34px; font-size:0.85rem;">
                                    <label
                                        style="font-size:0.8rem; font-weight:600; color:var(--text-secondary); margin:8px 0 4px;">Or Upload Photo</label>
                                    <input type="file" name="edit_product_image_file" id="edit_product_image_file"
                                        accept=".jpg,.jpeg,.png,image/jpeg,image/png" class="form-control"
                                        style="font-size:0.8rem;" onchange="showSelectedImageFilename(this, 'edit_product_image_filename')">
                                    <small id="edit_product_image_filename" style="display:block; margin-top:3px; font-size:0.72rem; overflow-wrap:anywhere; color:var(--text-secondary);">No file selected</small>
                                </div>
                                <div class="form-group" style="grid-column: span 2;">
                                    <label
                                        style="font-size:0.8rem; font-weight:600; color:var(--text-secondary); margin-bottom:4px;">Variant Image URL</label>
                                    <input type="url" name="edit_variant_image_url" id="edit_variant_image_url"
                                        class="form-control" placeholder="https://example.com/variant.jpg"
                                        style="height:34px; font-size:0.85rem;">
                                    <label
                                        style="font-size:0.8rem; font-weight:600; color:var(--text-secondary); margin:8px 0 4px;">Or Upload Photo</label>
                                    <input type="file" name="edit_variant_image_file" id="edit_variant_image_file"
                                        accept=".jpg,.jpeg,.png,image/jpeg,image/png" class="form-control"
                                        style="font-size:0.8rem;" onchange="showSelectedImageFilename(this, 'edit_variant_image_filename')">
                                    <small id="edit_variant_image_filename" style="display:block; margin-top:3px; font-size:0.72rem; overflow-wrap:anywhere; color:var(--text-secondary);">No file selected</small>
                                </div>

                                <!-- Additional Image URLs Gallery Container -->
                                <div class="form-group"
                                    style="grid-column: span 2; background: rgba(0,0,0,0.15); padding: 12px; border-radius: 8px; border: 1px dashed var(--border-color, rgba(255,255,255,0.1));">
                                    <label
                                        style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px; font-weight:600; font-size:0.82rem; color:var(--text-primary);">
                                        <span>Additional Image URLs</span>
                                        <button type="button" class="btn btn-sm" onclick="addAdditionalImageUrlInput()"
                                            style="background:rgba(255,255,255,0.06); color:var(--text-primary); border:1px solid var(--border-color, rgba(255,255,255,0.15)); font-size:0.75rem; padding:3px 8px; border-radius:5px; cursor:pointer;">
                                            <i class="fas fa-plus"></i> Add Image URL
                                        </button>
                                    </label>
                                    <div id="additional_urls_container"
                                        style="display:flex; flex-direction:column; gap:8px;"></div>
                                </div>

                                <!-- Existing Gallery Images Preview -->
                                <div class="form-group" id="existing_gallery_wrapper"
                                    style="grid-column: span 2; display:none;">
                                    <label
                                        style="font-weight:600; font-size:0.82rem; color:var(--text-primary); margin-bottom:6px; display:block;">
                                        Existing Gallery Images
                                    </label>
                                    <div id="existing_gallery_container" style="display:flex; flex-wrap:wrap; gap:8px;">
                                    </div>
                                </div>
                            </div><!-- end edit image section -->
                        </div><!-- end edit form grid -->

                        <!-- Save Product Info Buttons -->
                        <div
                            style="display:flex; justify-content:flex-end; align-items:flex-start; gap:8px; margin-bottom:10px; padding-bottom:10px; border-bottom:1px solid var(--border-color, rgba(255,255,255,0.08));">
                            <button type="button" class="btn" onclick="closeAdjustModal()"
                                style="background:rgba(255,255,255,0.06); color:var(--text-secondary); border:1px solid var(--border-color, rgba(255,255,255,0.1)); padding:7px 15px; border-radius:6px; font-size:0.82rem; font-weight:600; cursor:pointer; line-height:1.4;">
                                Cancel
                            </button>
                            <div style="display:flex; flex-direction:column; align-items:flex-end; gap:4px;">
                                <button type="submit" id="saveAdjustBtn" class="btn btn-primary"
                                    style="background:#1e9e57; color:#fff; border:1px solid #177a44; padding:7px 20px; font-size:0.82rem; font-weight:700; border-radius:6px; cursor:pointer; display:inline-flex; align-items:center; gap:6px; line-height:1.4; box-shadow:0 2px 8px rgba(30,158,87,0.35); transition:0.2s;"
                                    onmouseover="if(!this.disabled){this.style.background='#177a44'}"
                                    onmouseout="if(!this.disabled){this.style.background='#1e9e57'}">
                                    <i class="fas fa-check"></i> Save Changes
                                </button>
                                <span id="adjust_no_changes_msg"
                                    style="display:none; color:#e74c3c; font-size:0.85rem; font-weight:700;">No changes
                                    to save.</span>
                            </div>
                        </div>

                    </div>
                </div>
            </form>

            <!-- Section 2: Stock Adjustment (Damaged / Deductions) -->
            <form id="damagedStockForm" method="POST" action="adjust_stock.php" enctype="multipart/form-data"
                style="display:block; margin:0;">
                <div
                    style="background:rgba(231,76,60,0.05); border:1px solid rgba(231,76,60,0.25); border-radius:8px; padding:10px 14px; margin:0 0 12px;">
                    <div
                        style="font-size:0.78rem; font-weight:700; text-transform:uppercase; letter-spacing:0.5px; color:#e8a03a; margin-bottom:10px; display:flex; align-items:center; gap:6px;">
                        Stock Adjustment
                        <span
                            style="font-size:0.72rem; font-weight:normal; text-transform:none; color:rgba(232,160,58,0.7);">(Optional
                            for Damaged items)</span>
                    </div>

                    <div style="display:grid; grid-template-columns: 1fr 1fr; gap:10px;">
                        <div class="form-group" style="grid-column:span 2; margin-bottom:0;">
                            <label
                                style="font-size:0.76rem; font-weight:600; color:#e8a03a; margin-bottom:3px; display:block;">Supplier *</label>
                            <select name="damaged_supplier_id" id="damaged_supplier_id" class="form-control" required
                                style="height:34px; font-size:0.82rem;">
                                <option value="" disabled selected>--Select a Supplier--</option>
                            </select>
                        </div>
                        <div class="form-group" style="margin-bottom:0;">
                            <label
                                style="font-size:0.76rem; font-weight:600; color:#e8a03a; margin-bottom:3px; display:block;">Current Stock</label>
                            <input type="text" id="damaged_current_stock" class="form-control" readonly
                                style="height:32px; font-size:0.88rem; background:rgba(232,160,58,0.08); font-weight:700; border-color:rgba(232,160,58,0.2); color:#f0c060;">
                            <div id="edit_variant_supplier_breakdown" style="margin-top:4px; display:none;"></div>
                        </div>
                        <div class="form-group" style="margin-bottom:0;">
                            <label
                                style="font-size:0.76rem; font-weight:600; color:#e74c3c; margin-bottom:3px; display:block;">Damaged Quantity</label>
                            <input type="hidden" name="variant_id" id="damaged_variant_id">
                            <input type="hidden" name="adjustment_type" id="damaged_adjustment_type" value="remove">
                            <input type="hidden" name="action_type" value="damage_only">
                            <input type="number" name="quantity" id="damaged_quantity" min="1" class="form-control"
                                placeholder="Enter quantity (must be > 0 and ≤ stock)"
                                style="height:32px; font-size:0.82rem;" oninput="validateDamageQty(this)">
                            <div id="qty_damage_error"
                                style="color:#e74c3c; font-size:0.75rem; margin-top:3px; display:none;"></div>
                        </div>

                        <!-- Damage Classification Radio Options -->
                        <div class="form-group" style="grid-column: span 2; margin-bottom:0;">
                            <label
                                style="font-size:0.82rem; font-weight:700; color:var(--text-primary); margin-bottom:6px; display:block;">
                                Damage Classification
                            </label>
                            <input type="hidden" name="damage_type_val" id="damaged_damage_type_val"
                                value="STORE_DAMAGE">
                            <div style="display:grid; grid-template-columns: 1fr 1fr; gap:8px;">
                                <label
                                    style="display:flex; align-items:center; gap:10px; background:rgba(255,255,255,0.03); border:1px solid rgba(255,255,255,0.08); padding:10px 12px; border-radius:8px; cursor:pointer; transition:0.2s;"
                                    onmouseover="this.style.borderColor='rgba(255,255,255,0.25)'"
                                    onmouseout="this.style.borderColor='rgba(255,255,255,0.08)'">
                                    <input type="radio" name="damage_type" value="STORE_DAMAGE" checked
                                        style="width:18px; height:18px; cursor:pointer; flex-shrink:0;"
                                        onchange="document.getElementById('damaged_damage_type_val').value=this.value;">
                                    <div>
                                        <strong style="font-size:0.8rem; color:var(--text-primary); display:block;">
                                            Store Damage
                                        </strong>
                                        <span
                                            style="font-size:0.72rem; color:var(--text-secondary); line-height:1.3; display:block;">In-store
                                            / handling. No RTV.</span>
                                    </div>
                                </label>
                                <label
                                    style="display:flex; align-items:center; gap:10px; background:rgba(255,255,255,0.03); border:1px solid rgba(255,255,255,0.08); padding:10px 12px; border-radius:8px; cursor:pointer; transition:0.2s;"
                                    onmouseover="this.style.borderColor='rgba(255,255,255,0.25)'"
                                    onmouseout="this.style.borderColor='rgba(255,255,255,0.08)'">
                                    <input type="radio" name="damage_type" value="SUPPLIER_DEFECT"
                                        style="width:18px; height:18px; cursor:pointer; flex-shrink:0;"
                                        onchange="document.getElementById('damaged_damage_type_val').value=this.value;">
                                    <div>
                                        <strong style="font-size:0.8rem; color:var(--text-primary); display:block;">
                                            Supplier Defect
                                        </strong>
                                        <span
                                            style="font-size:0.72rem; color:var(--text-secondary); line-height:1.3; display:block;">From
                                            supplier. Auto-creates RTV.</span>
                                    </div>
                                </label>
                            </div>
                        </div>

                        <div class="form-group" style="grid-column: span 2; margin-bottom:0;">
                            <label
                                style="font-size:0.76rem; font-weight:600; color:var(--text-secondary); margin-bottom:3px; display:block;">Reason
                                / Notes</label>
                            <input type="text" name="notes" placeholder="e.g. torn sole, broken zipper, water damage"
                                class="form-control" style="height:32px; font-size:0.82rem;">
                        </div>
                    </div>
                </div>

                <!-- Deduct Damaged Stock Footer -->
                <div
                    style="display:flex; justify-content:flex-end; align-items:center; margin-bottom:0; padding-bottom:10px; border-bottom:1px solid rgba(231,76,60,0.15);">
                    <button type="submit" class="btn" id="damagedBtn" onclick="return markAsDamaged();"
                        style="background:#c11b17; color:#fff; border:none; padding:7px 14px; border-radius:6px; font-size:0.82rem; font-weight:600; cursor:pointer; display:inline-flex; align-items:center; gap:6px; box-shadow:0 2px 8px rgba(193,27,23,0.4); transition:0.2s;"
                        onmouseover="this.style.background='#a01510'" onmouseout="this.style.background='#c11b17'">
                        <i class="fas fa-exclamation-triangle"></i> Deduct Damaged Stock
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Confirm Stock Deduction Modal -->
    <div id="confirmDeductModal" class="modal"
        style="display:none; position:fixed; z-index:999999; left:0; top:0; width:100%; height:100%; overflow:auto; background:rgba(0,0,0,0.7); backdrop-filter:blur(4px);">
        <div class="modal-content"
            style="width: 440px; max-width: 92%; background: var(--bg-surface, #EEEEEE); color: var(--text-primary, #111827); border: 1px solid var(--border-color, #d1d5db); border-radius: 12px; box-shadow: 0 14px 45px rgba(0,0,0,0.35); padding: 22px 24px; margin: 15vh auto; position: relative;">
            <div
                style="display:flex; align-items:center; gap:12px; margin-bottom:16px; border-bottom:1px solid var(--border-color, #d1d5db); padding-bottom:12px;">
                <div
                    style="width:36px; height:36px; border-radius:8px; background:rgba(231,76,60,0.15); border:1px solid rgba(231,76,60,0.3); display:flex; align-items:center; justify-content:center; color:#e74c3c; font-size:1rem;">
                    <i class="fas fa-exclamation-triangle"></i>
                </div>
                <div>
                    <h3 style="margin:0; font-size:1.05rem; font-weight:700; color:var(--text-primary, #111827);">Confirm Stock
                        Deduction</h3>
                    <span style="font-size:0.75rem; color:var(--text-secondary, #4b5563);">Verify the stock deduction
                        details.</span>
                </div>
            </div>

            <div
                style="background:var(--bg-card, #ffffff); border:1px solid var(--border-color, #d1d5db); border-radius:8px; padding:12px 16px; margin-bottom:20px; font-size:0.85rem; color:var(--text-primary, #111827); line-height:1.6;">
                <div style="margin-bottom:6px;">• <strong>Quantity:</strong> <span id="confirm_deduct_qty"></span></div>
                <div style="margin-bottom:6px;">• <strong>Type:</strong> <span id="confirm_deduct_type"></span></div>
                <div style="margin-bottom:6px;">• <strong>Reason:</strong> <span id="confirm_deduct_reason"></span>
                </div>
                <div
                    style="margin-top:10px; padding-top:8px; border-top:1px solid var(--border-color, #e5e7eb); color:var(--text-secondary, #4b5563); font-size:0.82rem; font-weight:500;">
                    Proceed?
                </div>
            </div>

            <div style="display:flex; justify-content:flex-end; gap:10px;">
                <button type="button" id="confirmDeductCancelBtn" onclick="closeConfirmDeductModal()"
                    style="background:var(--bg-card, #ffffff); color:var(--text-primary, #374151); border:1px solid var(--border-color, #d1d5db); padding:8px 18px; border-radius:24px; font-size:0.85rem; font-weight:600; cursor:pointer; transition:0.2s;">Cancel</button>
                <button type="button" id="confirmDeductOkBtn" onclick="proceedDeductStock()"
                    style="background:#c11b17; color:#fff; border:none; padding:8px 22px; border-radius:24px; font-size:0.85rem; font-weight:600; cursor:pointer; box-shadow:0 2px 8px rgba(193,27,23,0.4); transition:0.2s;">OK</button>
            </div>
        </div>
    </div>

    <!-- Generic Confirm Before Save Modal (Add Product / Save Changes) -->
    <div id="invGenericConfirmModal" class="modal"
        style="display:none; position:fixed; z-index:1000000; left:0; top:0; width:100%; height:100%; overflow:auto; background:rgba(0,0,0,0.65); backdrop-filter:blur(4px);">
        <div class="modal-content"
            style="width: 520px; max-width: 94%; background: var(--bg-surface, #EEEEEE); color: var(--text-primary, #111827); border: 1px solid var(--border-color, #d1d5db); border-radius: 14px; box-shadow: 0 14px 45px rgba(0,0,0,0.35); padding: 22px 24px; margin: 12vh auto; position: relative;">
            <div style="display:flex; align-items:center; gap:12px; margin-bottom:16px; border-bottom:1px solid var(--border-color, #d1d5db); padding-bottom:12px;">
                <div style="width:36px; height:36px; border-radius:8px; background:rgba(46,204,113,0.15); border:1px solid rgba(46,204,113,0.3); display:flex; align-items:center; justify-content:center; color:#2ecc71; font-size:1rem;">
                    <i class="fas fa-clipboard-check"></i>
                </div>
                <div>
                    <h3 id="invGenTitle" style="margin:0; font-size:1.05rem; font-weight:700; color:var(--text-primary, #111827);">Confirm</h3>
                    <span style="font-size:0.75rem; color:var(--text-secondary, #4b5563);">Please review before you proceed.</span>
                </div>
                <span onclick="closeInvGenericConfirm()"
                    style="margin-left:auto; cursor:pointer; font-size:1.4em; line-height:1; color:var(--text-secondary, #4b5563); transition:opacity 0.2s;"
                    onmouseover="this.style.opacity='1'" onmouseout="this.style.opacity='.7'">&times;</span>
            </div>

            <div id="invGenBody"
                style="background:var(--bg-card, #ffffff); border:1px solid var(--border-color, #d1d5db); border-radius:8px; padding:12px 16px; margin-bottom:20px; font-size:0.85rem; color:var(--text-primary, #111827); line-height:1.6; max-height:50vh; overflow-y:auto;"></div>

            <div style="display:flex; justify-content:flex-end; gap:10px;">
                <button type="button" id="invGenNo" onclick="closeInvGenericConfirm()"
                    style="background:var(--bg-card, #ffffff); color:var(--text-primary, #374151); border:1px solid var(--border-color, #d1d5db); padding:8px 22px; border-radius:24px; font-size:0.85rem; font-weight:600; cursor:pointer; transition:0.2s;">No</button>
                <button type="button" id="invGenYes" onclick="confirmInvGenericYes()"
                    style="background:#2ecc71; color:#fff; border:none; padding:8px 26px; border-radius:24px; font-size:0.85rem; font-weight:600; cursor:pointer; box-shadow:0 2px 8px rgba(46,204,113,0.35); transition:0.2s;">Yes</button>
            </div>
        </div>
    </div>



    <!-- View History Modal -->
    <div id="historyModal" class="modal">
        <div class="modal-content"
            style="width: 820px; max-width: 95%; max-height: 88vh; display: flex; flex-direction: column;">
            <div class="modal-header" style="flex-shrink: 0;">
                <h2>Stock History</h2>
                <span class="close" onclick="closeHistoryModal()">&times;</span>
            </div>
            <div id="historyContent" style="overflow-y: auto; flex: 1; padding: 16px 20px;">
                <!-- Will be loaded via JavaScript -->
            </div>
        </div>
    </div>

    <!-- PROMO MODAL (Admin Only) -->
    <?php if ($Role == 'ADMIN'): ?>
        <div id="promoModal" class="modal">
            <div class="modal-content"
                style="width: 95%; max-width: 700px; max-height: 90vh; height: auto; border-radius: 12px; padding: 20px 24px; box-sizing: border-box;">
                <div class="modal-header" style="border-bottom:1px solid var(--border-color);">
                    <h2 id="promoModalTitle">Create Promotion</h2>
                    <span class="close" onclick="closePromoModal()">&times;</span>
                </div>
                <form id="promoForm" method="POST" action="inventory.php?filter=promos">
                    <input type="hidden" name="save_promo" value="1">
                    <input type="hidden" name="promo_id" id="promo_id">

                    <div class="form-group">
                        <label>Promo Name *</label>
                        <input type="text" name="promo_name" id="promo_name" required placeholder="Summer Sale 2024"
                            style="width:100%; padding:10px; border-radius:8px;">
                    </div>

                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:15px; margin-bottom:15px;">
                        <div class="form-group">
                            <label>Discount Type *</label>
                            <select name="discount_type" id="discount_type" required onchange="toggleValueField()"
                                style="width:100%; padding:10px; border-radius:8px;">
                                <option value="PERCENTAGE">Percentage</option>
                                <option value="FIXED">Fixed Amount</option>
                                <option value="B1T1">Buy 1 Take 1</option>
                            </select>
                        </div>
                        <div class="form-group" id="valueGroup">
                            <label id="valueLabel">Discount Value</label>
                            <input type="number" step="0.01" name="discount_value" id="discount_value"
                                style="width:100%; padding:10px; border-radius:8px;">
                        </div>
                        <div class="form-group" id="newTypeGroup" style="display:none; margin-top:8px;">
                            <label>New Discount Type Name *</label>
                            <input type="text" id="new_discount_type" placeholder="E.g. BuyXGetY or FlatPercentOnBundle"
                                style="width:100%; padding:10px; border-radius:8px;">
                        </div>
                    </div>

                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:15px; margin-bottom:15px;" class="promo-dt-grid">
                        <div class="form-group">
                            <label>Start Date & Time *</label>
                            <div style="display:flex; gap:8px;" class="promo-dt-row">
                                <input type="date" name="start_date" id="start_date" required
                                    style="flex:1; padding:10px; border-radius:8px;">
                                <input type="time" name="start_time" id="start_time" required
                                    style="width:130px; padding:10px; border-radius:8px;">
                            </div>
                            <small id="promo_start_err" class="promo-dt-err" style="display:none;"></small>
                        </div>
                        <div class="form-group">
                            <label>End Date & Time *</label>
                            <div style="display:flex; gap:8px;" class="promo-dt-row">
                                <input type="date" name="end_date" id="end_date" required
                                    style="flex:1; padding:10px; border-radius:8px;">
                                <input type="time" name="end_time" id="end_time" required
                                    style="width:130px; padding:10px; border-radius:8px;">
                            </div>
                            <small id="promo_end_err" class="promo-dt-err" style="display:none;"></small>
                        </div>
                    </div>

                    <div class="form-group" style="margin-bottom:15px;">
                        <label>Promo Description</label>
                        <textarea name="promo_description" id="promo_description" rows="3" placeholder="Brief description"
                            style="width:100%; padding:10px; border-radius:8px;"></textarea>
                    </div>

                    <div class="form-group" style="margin-bottom:15px;">
                        <label>Promo Code (optional)</label>
                        <input type="text" name="promo_code" id="promo_code" placeholder="Optional promo code"
                            style="width:100%; padding:10px; border-radius:8px;">
                    </div>

                    <div class="form-group" style="margin-bottom:15px;">
                        <label>Target Products (Check to include) <span id="targetProductsRequired" style="display:none;">*</span></label>
                        <div style="margin-bottom: 8px; display: flex; gap: 10px;">
                            <input type="text" id="prodSearch" placeholder="Search products..." onkeyup="filterPromoProds()"
                                style="padding: 6px; font-size: 0.8rem; border-radius:4px; flex:1;">
                            <button type="button" class="btn btn-sm btn-secondary" onclick="toggleAllPromoProds(true)">All</button>
                            <button type="button" class="btn btn-sm btn-secondary" onclick="toggleAllPromoProds(false)">None</button>
                        </div>
                        <div class="product-checklist" id="prodList"
                            style="max-height: 180px; overflow-y: auto; border: 1px solid var(--border-color); border-radius: 8px; padding: 10px; background: var(--bg-surface);">
                            <?php if (isset($promoProducts)): ?>
                                <?php foreach ($promoProducts as $prod):
                                    $isLockedByPromo = !empty($prod['active_promo_id']);
                                    $badges = [];
                                    if ($isLockedByPromo)
                                        $badges[] = '<span class="ins-badge" style="background:#c0392b;color:#fff;font-size:0.72rem;padding:2px 7px;border-radius:4px;">In Active Promo</span>';
                                    if ($prod['sales_last_14'] > 5)
                                        $badges[] = '<span class="ins-badge ins-fast">Fast-Moving</span>';
                                    if ($prod['sales_last_14'] < 5 && $prod['total_stock'] > 0)
                                        $badges[] = '<span class="ins-badge ins-slow">Slow-Moving</span>';
                                    $oldAge = strtotime('-30 days');
                                    $isOld = ($prod['total_stock'] > 0 && strtotime($prod['oldest_arrival']) < $oldAge);
                                    if ($isOld)
                                        $badges[] = '<span class="ins-badge ins-old">Old Stock</span>';
                                    // data-locked attribute tells JS whether to allow selection
                                    $lockedAttr = $isLockedByPromo ? 'data-locked="1" data-promo-name="' . htmlspecialchars($prod['active_promo_name'] ?? '') . '"' : '';
                                    ?>
                                    <div class="promo-product-item" data-product-id="<?= (int) $prod['Product_ID'] ?>" <?= $lockedAttr ?>
                                        data-active-promo-id="<?= htmlspecialchars($prod['active_promo_id'] ?? '') ?>"
                                        data-stock="<?= (int) ($prod['total_stock'] ?? 0) ?>"
                                        style="<?= $isLockedByPromo ? 'opacity:0.55;' : '' ?>">
                                        <label class="promo-prod-label" for="p<?= $prod['Variant_ID'] ?>">
                                            <input type="checkbox" name="products[]" value="<?= $prod['Variant_ID'] ?>"
                                                id="p<?= $prod['Variant_ID'] ?>" class="promo-prod-check"
                                                data-active-promo-id="<?= htmlspecialchars($prod['active_promo_id'] ?? '') ?>"
                                                onchange="onPromoProdCheck(this)" <?= $isLockedByPromo ? 'disabled title="Already in an active promotion: ' . htmlspecialchars($prod['active_promo_name'] ?? '') . '"' : '' ?>>
                                            <div class="promo-prod-info" style="flex:1;">
                                                <div class="promo-prod-title">
                                                    <?= htmlspecialchars(($prod['Brand'] ?? '') . ' - ' . ($prod['Product_Name'] ?? '')) ?>
                                                    <?php if (!empty($prod['Size']) || !empty($prod['Color_Name'])): ?>
                                                        <span class="promo-variant-meta" style="color:var(--text-secondary); font-weight:500;">
                                                            -
                                                            <?= htmlspecialchars(trim(($prod['Size'] ?? '') . ' / ' . ($prod['Color_Name'] ?? ''), ' / '), ENT_QUOTES, 'UTF-8') ?>
                                                        </span>
                                                    <?php endif; ?>
                                                </div>
                                                <?php if (!empty($prod['variant_label'])): ?>
                                                    <div class="promo-variant-meta" style="font-size: 0.72rem; color: var(--text-secondary); margin-top: 2px;">
                                                        <?= htmlspecialchars($prod['variant_label']) ?>
                                                    </div>
                                                <?php endif; ?>
                                                <small
                                                    style="color:var(--text-secondary);">₱<?= number_format((float) ($prod['Selling_Price'] ?? 0), 2) ?></small>
                                            </div>
                                            <div class="promo-meta-right">
                                                <div class="right-top">
                                                    <span class="stock-pill">Stock: <?= (int) ($prod['total_stock'] ?? 0) ?></span>
                                                    <div class="promo-badges"><?= implode(' ', $badges) ?></div>
                                                </div>
                                                <div class="right-qty"
                                                    style="display:flex;align-items:center;gap:6px;margin-top:6px;">
                                                    <label style="font-size:0.82rem;color:var(--text-secondary);white-space:nowrap;">Qty
                                                        Limit</label>
                                                    <input type="number" name="product_qty[<?= $prod['Variant_ID'] ?>]"
                                                        id="qty<?= $prod['Variant_ID'] ?>" value="1" min="1"
                                                        max="<?= max(1, (int) ($prod['total_stock'] ?? 0)) ?>"
                                                        class="promo-qty-input" disabled
                                                        style="width:74px;padding:5px 8px;border-radius:6px;">
                                                </div>
                                            </div>
                                        </label>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="form-group" id="activeToggleRow">
                        <label style="display:flex;align-items:center;gap:10px;cursor:pointer;color:var(--text-secondary);font-size:0.9rem;">
                            <input type="checkbox" name="is_active" id="promo_is_active" checked style="width:auto;">
                            Promotion is active
                        </label>
                        <small id="expiredNotice" style="display:none;color:#e74c3c;font-size:0.82rem;margin-top:4px;">
                            <i class="fas fa-lock"></i> This promotion has expired and cannot be activated.
                        </small>
                    </div>

                    <div style="display: flex; gap: 10px; margin-top: 20px;">
                        <button type="button" class="btn btn-secondary" onclick="closePromoModal()"
                            style="flex: 1;">Cancel</button>
                        <button type="submit" id="promoSubmitBtn" class="btn btn-primary" style="flex: 2;">Save Promotion</button>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <script>
        // Promotion Management Functions
        function openPromoModal(promo = null, checkedProds = [], promoQtys = {}) {
            const modal = document.getElementById('promoModal');
            const form = document.getElementById('promoForm');
            const title = document.getElementById('promoModalTitle');

            form.reset();
            document.getElementById('promo_id').value = '';
            // Clear extra fields not guaranteed by reset
            const newTypeGroup = document.getElementById('newTypeGroup');
            if (newTypeGroup) newTypeGroup.style.display = 'none';
            const newTypeInput = document.getElementById('new_discount_type');
            if (newTypeInput) newTypeInput.value = '';
            const desc = document.getElementById('promo_description'); if (desc) desc.value = '';
            const code = document.getElementById('promo_code'); if (code) code.value = '';
            const stime = document.getElementById('start_time'); if (stime) stime.value = '';
            const etime = document.getElementById('end_time'); if (etime) etime.value = '';
            title.innerText = "Create Promotion";

            // Reset checkboxes and hide products assigned to another active promo
            const currentPromoId = promo ? (promo.Promo_ID || '').toString() : '';
            document.querySelectorAll('.promo-prod-check').forEach(cb => {
                cb.checked = false;
                const activePromoId = (cb.getAttribute('data-active-promo-id') || '').toString();
                const itemDiv = cb.closest('.promo-product-item');

                if (activePromoId && activePromoId !== currentPromoId) {
                    cb.disabled = true;
                    if (itemDiv) {
                        itemDiv.style.display = 'none';
                        itemDiv.setAttribute('data-hidden-by-promo', '1');
                    }
                } else {
                    cb.disabled = false;
                    if (itemDiv) {
                        itemDiv.style.display = '';
                        itemDiv.removeAttribute('data-hidden-by-promo');
                    }
                }
            });

            const searchInput = document.getElementById('prodSearch');
            if (searchInput) searchInput.value = '';

            if (promo) {
                title.innerText = "Edit Promotion";
                document.getElementById('promo_id').value = promo.Promo_ID;
                document.getElementById('promo_name').value = promo.Promo_Name;
                // If server stored a custom discount type, present it as ADD_NEW and fill the name
                const known = ['PERCENTAGE', 'FIXED', 'PROMOTIONAL_PRICE', 'B1T1', 'ADD_NEW'];
                const dtype = promo.Discount_Type || promo.discount_type || promo.Type || '';
                const normalized = (dtype || '').toString().trim().toUpperCase();
                if (known.includes(normalized)) {
                    document.getElementById('discount_type').value = normalized;
                } else if (dtype) {
                    document.getElementById('discount_type').value = 'ADD_NEW';
                    const newInput = document.getElementById('new_discount_type');
                    if (newInput) {
                        newInput.value = dtype;
                        const ntg = document.getElementById('newTypeGroup');
                        if (ntg) ntg.style.display = '';
                    }
                } else {
                    document.getElementById('discount_type').value = promo.Discount_Type;
                }
                document.getElementById('discount_value').value = promo.Discount_Value;
                document.getElementById('start_date').value = promo.Start_Date || promo.start_date || '';
                document.getElementById('end_date').value = promo.End_Date || promo.end_date || '';
                // Populate times — PHP returns Start_Time/End_Time from the datetime columns (HH:MM:SS)
                const rawST = promo.Start_Time || promo.start_time || '';
                const rawET = promo.End_Time || promo.end_time || '';
                if (rawST && document.getElementById('start_time')) {
                    document.getElementById('start_time').value = rawST.substring(0, 5); // HH:MM
                }
                if (rawET && document.getElementById('end_time')) {
                    document.getElementById('end_time').value = rawET.substring(0, 5); // HH:MM
                }
                // description and code
                const pd = document.getElementById('promo_description'); if (pd) pd.value = promo.Promo_Description || promo.Description || promo.promo_description || '';
                const pc = document.getElementById('promo_code'); if (pc) pc.value = promo.Promo_Code || promo.Code || promo.promo_code || '';
                // Check linked products and restore their saved qty limits
                checkedProds.forEach(pid => {
                    const cb = document.getElementById('p' + pid);
                    if (cb && !cb.disabled) {
                        cb.checked = true;
                        const qtyEl = document.getElementById('qty' + pid);
                        if (qtyEl) {
                            qtyEl.disabled = false;
                            // Restore saved qty limit if available
                            const savedQty = promoQtys && promoQtys[pid] !== undefined ? promoQtys[pid] : 1;
                            qtyEl.value = savedQty > 0 ? savedQty : 1;
                        }
                    }
                });

                // Determine if promo is expired to lock the activate checkbox
                const endDTStr = promo.End_DateTime || (promo.End_Date + ' 23:59:59');
                const endDT = new Date(endDTStr.replace(' ', 'T'));
                const isExpiredModal = endDT < new Date();
                const activeCheck = document.getElementById('promo_is_active');
                const expiredNotice = document.getElementById('expiredNotice');
                if (isExpiredModal) {
                    activeCheck.checked = false;
                    activeCheck.disabled = true;
                    if (expiredNotice) expiredNotice.style.display = 'block';
                } else {
                    activeCheck.checked = true; // auto-activate when valid
                    activeCheck.disabled = false;
                    if (expiredNotice) expiredNotice.style.display = 'none';
                }
            } else {
                // Create mode: reset active checkbox
                const activeCheck = document.getElementById('promo_is_active');
                if (activeCheck) { activeCheck.checked = true; activeCheck.disabled = false; }
                const expiredNotice = document.getElementById('expiredNotice');
                if (expiredNotice) expiredNotice.style.display = 'none';
            }

            toggleValueField();
            setPromoDateLimits();
            if (typeof validatePromoDateTime === 'function') validatePromoDateTime();
            modal.style.display = 'flex';
        }

        function closePromoModal() {
            setB1T1ProductView(false);
            document.getElementById('promoModal').style.display = 'none';
        }

        document.addEventListener('click', function (event) {
            const createBtn = event.target.closest('.promo-create-button');
            if (createBtn) {
                event.preventDefault();
                if (typeof openPromoModal === 'function') {
                    openPromoModal();
                }
                return;
            }

            const editBtn = event.target.closest('.promo-edit-btn');
            if (editBtn) {
                event.preventDefault();
                if (typeof openPromoModal !== 'function') {
                    return;
                }
                const promo = editBtn.dataset.promo ? JSON.parse(editBtn.dataset.promo) : null;
                const linkedProds = editBtn.dataset.linkedProds ? JSON.parse(editBtn.dataset.linkedProds) : [];
                const qtys = editBtn.dataset.qtys ? JSON.parse(editBtn.dataset.qtys) : [];
                openPromoModal(promo, linkedProds, qtys);
            }
        });

        window.openPromoModal = window.openPromoModal || function (promo = null, checkedProds = [], promoQtys = {}) {
            const modal = document.getElementById('promoModal');
            const form = document.getElementById('promoForm');
            const title = document.getElementById('promoModalTitle');

            if (!modal || !form || !title) return;

            form.reset();
            document.getElementById('promo_id').value = '';
            const newTypeGroup = document.getElementById('newTypeGroup');
            if (newTypeGroup) newTypeGroup.style.display = 'none';
            const newTypeInput = document.getElementById('new_discount_type');
            if (newTypeInput) newTypeInput.value = '';
            const desc = document.getElementById('promo_description'); if (desc) desc.value = '';
            const code = document.getElementById('promo_code'); if (code) code.value = '';
            const stime = document.getElementById('start_time'); if (stime) stime.value = '';
            const etime = document.getElementById('end_time'); if (etime) etime.value = '';
            title.innerText = "Create Promotion";

            const currentPromoId = promo ? (promo.Promo_ID || '').toString() : '';
            document.querySelectorAll('.promo-prod-check').forEach(cb => {
                cb.checked = false;
                const activePromoId = (cb.getAttribute('data-active-promo-id') || '').toString();
                const itemDiv = cb.closest('.promo-product-item');

                if (activePromoId && activePromoId !== currentPromoId) {
                    cb.disabled = true;
                    if (itemDiv) {
                        itemDiv.style.display = 'none';
                        itemDiv.setAttribute('data-hidden-by-promo', '1');
                    }
                } else {
                    cb.disabled = false;
                    if (itemDiv) {
                        itemDiv.style.display = '';
                        itemDiv.removeAttribute('data-hidden-by-promo');
                    }
                }
            });

            const searchInput = document.getElementById('prodSearch');
            if (searchInput) searchInput.value = '';

            if (promo) {
                title.innerText = "Edit Promotion";
                document.getElementById('promo_id').value = promo.Promo_ID;
                document.getElementById('promo_name').value = promo.Promo_Name;
                const known = ['PERCENTAGE', 'FIXED', 'PROMOTIONAL_PRICE', 'B1T1', 'ADD_NEW'];
                const dtype = promo.Discount_Type || promo.discount_type || promo.Type || '';
                const normalized = (dtype || '').toString().trim().toUpperCase();
                if (known.includes(normalized)) {
                    document.getElementById('discount_type').value = normalized;
                } else if (dtype) {
                    document.getElementById('discount_type').value = 'ADD_NEW';
                    const newInput = document.getElementById('new_discount_type');
                    if (newInput) {
                        newInput.value = dtype;
                        const ntg = document.getElementById('newTypeGroup');
                        if (ntg) ntg.style.display = '';
                    }
                } else {
                    document.getElementById('discount_type').value = promo.Discount_Type;
                }
                document.getElementById('discount_value').value = promo.Discount_Value;
                document.getElementById('start_date').value = promo.Start_Date || promo.start_date || '';
                document.getElementById('end_date').value = promo.End_Date || promo.end_date || '';
                const rawST = promo.Start_Time || promo.start_time || '';
                const rawET = promo.End_Time || promo.end_time || '';
                if (rawST && document.getElementById('start_time')) {
                    document.getElementById('start_time').value = rawST.substring(0, 5);
                }
                if (rawET && document.getElementById('end_time')) {
                    document.getElementById('end_time').value = rawET.substring(0, 5);
                }
                const pd = document.getElementById('promo_description'); if (pd) pd.value = promo.Promo_Description || promo.Description || promo.promo_description || '';
                const pc = document.getElementById('promo_code'); if (pc) pc.value = promo.Promo_Code || promo.Code || promo.promo_code || '';
                checkedProds.forEach(pid => {
                    const cb = document.getElementById('p' + pid);
                    if (cb && !cb.disabled) {
                        cb.checked = true;
                        const qtyEl = document.getElementById('qty' + pid);
                        if (qtyEl) {
                            qtyEl.disabled = false;
                            const savedQty = promoQtys && promoQtys[pid] !== undefined ? promoQtys[pid] : 1;
                            qtyEl.value = savedQty > 0 ? savedQty : 1;
                        }
                    }
                });

                const endDTStr = promo.End_DateTime || (promo.End_Date + ' 23:59:59');
                const endDT = new Date(endDTStr.replace(' ', 'T'));
                const isExpiredModal = endDT < new Date();
                const activeCheck = document.getElementById('promo_is_active');
                const expiredNotice = document.getElementById('expiredNotice');
                if (isExpiredModal) {
                    activeCheck.checked = false;
                    activeCheck.disabled = true;
                    if (expiredNotice) expiredNotice.style.display = 'block';
                } else {
                    activeCheck.checked = true;
                    activeCheck.disabled = false;
                    if (expiredNotice) expiredNotice.style.display = 'none';
                }
            } else {
                const activeCheck = document.getElementById('promo_is_active');
                if (activeCheck) { activeCheck.checked = true; activeCheck.disabled = false; }
                const expiredNotice = document.getElementById('expiredNotice');
                if (expiredNotice) expiredNotice.style.display = 'none';
            }

            toggleValueField();
            setPromoDateLimits();
            if (typeof validatePromoDateTime === 'function') validatePromoDateTime();
            modal.style.display = 'flex';
        };

        function setB1T1ProductView(enabled) {
            const productList = document.getElementById('prodList');
            if (!productList) return;

            const items = Array.from(productList.querySelectorAll('.promo-product-item'));
            const isGrouped = productList.classList.contains('b1t1-product-view');

            if (!enabled && isGrouped) {
                items.forEach(item => {
                    const state = item._b1t1DisplayState;
                    if (!state) return;

                    item.style.display = state.display;
                    item.setAttribute('data-stock', state.stock);
                    item.removeAttribute('data-b1t1-duplicate');
                    const checkbox = item.querySelector('.promo-prod-check');
                    const quantity = item.querySelector('.promo-qty-input');
                    if (checkbox) {
                        checkbox.checked = state.checked;
                        checkbox.disabled = state.disabled;
                    }
                    if (quantity) {
                        quantity.value = state.quantityValue;
                        quantity.disabled = state.quantityDisabled;
                    }
                    const stockPill = item.querySelector('.stock-pill');
                    if (stockPill) stockPill.textContent = state.stockText;
                    state.variantMeta.forEach(([element, display]) => { element.style.display = display; });
                    delete item._b1t1DisplayState;
                });
                productList.classList.remove('b1t1-product-view');
                filterPromoProds();
                return;
            }

            if (!enabled || isGrouped) return;

            productList.classList.add('b1t1-product-view');
            const productGroups = new Map();
            items.forEach(item => {
                const checkbox = item.querySelector('.promo-prod-check');
                const quantity = item.querySelector('.promo-qty-input');
                const stockPill = item.querySelector('.stock-pill');
                item._b1t1DisplayState = {
                    display: item.style.display,
                    stock: item.getAttribute('data-stock') || '0',
                    checked: checkbox ? checkbox.checked : false,
                    disabled: checkbox ? checkbox.disabled : false,
                    quantityValue: quantity ? quantity.value : '',
                    quantityDisabled: quantity ? quantity.disabled : false,
                    stockText: stockPill ? stockPill.textContent : '',
                    variantMeta: Array.from(item.querySelectorAll('.promo-variant-meta')).map(element => [element, element.style.display])
                };

                const productId = item.getAttribute('data-product-id');
                if (!productGroups.has(productId)) productGroups.set(productId, []);
                productGroups.get(productId).push(item);
            });

            productGroups.forEach(group => {
                const selectedItem = group.find(item => item._b1t1DisplayState.checked);
                const lockedItem = group.find(item => item.getAttribute('data-hidden-by-promo') === '1');
                const representative = lockedItem || selectedItem || group.reduce((best, item) =>
                    Number(item._b1t1DisplayState.stock) > Number(best._b1t1DisplayState.stock) ? item : best
                );
                const selectedState = selectedItem ? selectedItem._b1t1DisplayState : null;
                const totalStock = group.reduce((total, item) => total + (parseInt(item._b1t1DisplayState.stock, 10) || 0), 0);
                const representativeCheckbox = representative.querySelector('.promo-prod-check');
                const representativeQty = representative.querySelector('.promo-qty-input');

                representative.setAttribute('data-stock', totalStock);
                const stockPill = representative.querySelector('.stock-pill');
                if (stockPill) stockPill.textContent = 'Stock: ' + totalStock;
                representative.querySelectorAll('.promo-variant-meta').forEach(element => { element.style.display = 'none'; });
                if (representativeCheckbox) {
                    representativeCheckbox.checked = !!selectedItem && !lockedItem;
                    representativeCheckbox.disabled = !!lockedItem;
                }
                if (selectedState && representativeQty) {
                    representativeQty.value = selectedState.quantityValue;
                }

                group.forEach(item => {
                    if (item === representative) return;
                    item.style.display = 'none';
                    item.setAttribute('data-b1t1-duplicate', '1');
                    const checkbox = item.querySelector('.promo-prod-check');
                    if (checkbox) {
                        checkbox.checked = false;
                        checkbox.disabled = true;
                    }
                });
            });

            filterPromoProds();
        }

        function toggleValueField() {
            const type = document.getElementById('discount_type').value;
            const valueGroup = document.getElementById('valueGroup');
            const valueLabel = document.getElementById('valueLabel');
            const valueInput = document.getElementById('discount_value');
            const newTypeGroup = document.getElementById('newTypeGroup');
            const newTypeInput = document.getElementById('new_discount_type');

            setB1T1ProductView(type === 'B1T1');

            if (type === 'B1T1') {
                valueGroup.style.opacity = '0.5';
                valueInput.disabled = true;
                valueInput.required = false;
                valueInput.value = '';
                valueInput.step = '0.01';
                valueInput.type = 'number';
                valueLabel.innerText = 'Promotional Price (₱)';
                newTypeGroup.style.display = 'none';
                // Snap all checked qty inputs to a valid B1T1 quota
                document.querySelectorAll('.promo-prod-check:checked').forEach(cb => {
                    const qty = document.getElementById('qty' + cb.value);
                    if (qty) _applyB1T1QtyState(qty);
                });
            } else if (type === 'PERCENTAGE') {
                valueGroup.style.opacity = '1';
                valueInput.disabled = false;
                valueInput.required = true;
                valueInput.step = '0.01';
                valueInput.type = 'number';
                valueLabel.innerText = 'Discount Percentage (%)';
                newTypeGroup.style.display = 'none';
                _resetQtyInputs();
            } else if (type === 'FIXED') {
                valueGroup.style.opacity = '1';
                valueInput.disabled = false;
                valueInput.required = true;
                valueInput.step = '0.01';
                valueInput.type = 'number';
                valueLabel.innerText = 'Fixed Discount Amount (₱)';
                newTypeGroup.style.display = 'none';
                _resetQtyInputs();
            } else if (type === 'PROMOTIONAL_PRICE') {
                valueGroup.style.opacity = '1';
                valueInput.disabled = false;
                valueInput.required = true;
                valueInput.step = '0.01';
                valueInput.type = 'number';
                valueLabel.innerText = 'Promotional Price (₱)';
                newTypeGroup.style.display = 'none';
                _resetQtyInputs();
            } else if (type === 'ADD_NEW') {
                newTypeGroup.style.display = '';
                valueGroup.style.opacity = '1';
                valueInput.disabled = false;
                valueInput.required = true;
                valueInput.step = '0.01';
                valueInput.type = 'number';
                valueLabel.innerText = 'Value for the new discount type';
                if (newTypeInput) newTypeInput.focus();
                _resetQtyInputs();
            } else {
                newTypeGroup.style.display = 'none';
                valueGroup.style.opacity = '1';
                valueInput.disabled = false;
                valueInput.required = true;
                valueLabel.innerText = 'Discount Value';
                _resetQtyInputs();
            }

            valueLabel.textContent = valueLabel.textContent.replace(/\s*\*$/, '') + (valueInput.required ? ' *' : '');
            const targetProductsRequired = document.getElementById('targetProductsRequired');
            if (targetProductsRequired) {
                targetProductsRequired.style.display = ['PROMOTIONAL_PRICE', 'B1T1'].includes(type) ? 'inline' : 'none';
            }
        }

        // B1T1: the entered promo quantity is the number of pairs, so the max
        // quota is floor(stock / 2) — each B1T1 transaction consumes 2 units.
        function _b1t1MaxFor(qty) {
            const item = qty.closest('.promo-product-item');
            const stock = item ? (parseInt(item.getAttribute('data-stock')) || 0) : 0;
            return Math.max(1, Math.floor(stock / 2));
        }

        function _applyB1T1QtyState(qty) {
            const max = _b1t1MaxFor(qty);
            qty.min = 1;
            qty.step = 1;
            qty.max = max;
            const v = parseInt(qty.value) || 1;
            qty.value = Math.min(max, Math.max(1, v));
        }

        // Reset all qty inputs back to min=1 step=1 (non-B1T1 state)
        function _resetQtyInputs() {
            document.querySelectorAll('.promo-qty-input').forEach(qty => {
                qty.min = 1;
                qty.step = 1;
                const item = qty.closest('.promo-product-item');
                const stock = item ? (parseInt(item.getAttribute('data-stock')) || 0) : 0;
                qty.max = Math.max(1, stock);
                const v = parseInt(qty.value) || 1;
                if (v < 1) qty.value = 1;
                else qty.value = Math.min(qty.max, v);
            });
        }

        function filterPromoProds() {
            const q = document.getElementById('prodSearch').value.toLowerCase();
            const items = document.querySelectorAll('.promo-product-item');
            items.forEach(item => {
                if (item.getAttribute('data-b1t1-duplicate') === '1') {
                    item.style.display = 'none';
                    return;
                }
                if (item.getAttribute('data-hidden-by-promo') === '1') {
                    item.style.display = 'none';
                    return;
                }
                const text = item.innerText.toLowerCase();
                item.style.display = text.includes(q) ? '' : 'none';
            });
        }

        function toggleAllPromoProds(checked) {
            const type = document.getElementById('discount_type').value;
            document.querySelectorAll('.promo-product-item').forEach(item => {
                if (item.style.display === 'none') return;
                const cb = item.querySelector('.promo-prod-check');
                // Skip locked (already in another active promo) items
                if (!cb || cb.disabled) return;
                cb.checked = checked;
                const pid = cb.value;
                const qty = document.getElementById('qty' + pid);
                if (qty) {
                    qty.disabled = !checked;
                    if (checked) {
                        if (type === 'B1T1') {
                            _applyB1T1QtyState(qty);
                        } else {
                            qty.min = 1;
                            qty.step = 1;
                            if (!qty.value || parseInt(qty.value) <= 0) qty.value = 1;
                        }
                    }
                }
            });
        }

        function onPromoProdCheck(el) {
            const pid = el.value;
            const qty = document.getElementById('qty' + pid);
            if (!qty) return;
            const type = document.getElementById('discount_type').value;
            if (el.checked) {
                qty.disabled = false;
                if (type === 'B1T1') {
                    _applyB1T1QtyState(qty);
                } else {
                    qty.min = 1;
                    qty.step = 1;
                    if (!qty.value || parseInt(qty.value) <= 0) qty.value = 1;
                }
            } else {
                qty.disabled = true;
            }
        }

        // Auto-disable active checkbox when end datetime is set and already passed
        function checkExpiredFromForm() {
            const ed = document.getElementById('end_date').value;
            const et = document.getElementById('end_time').value;
            const activeCheck = document.getElementById('promo_is_active');
            const expiredNotice = document.getElementById('expiredNotice');
            if (!ed || !et) return;
            const endDT = new Date((ed + 'T' + et));
            const now = new Date();
            if (endDT < now) {
                activeCheck.checked = false;
                activeCheck.disabled = true;
                if (expiredNotice) expiredNotice.style.display = 'block';
            } else {
                activeCheck.disabled = false;
                if (expiredNotice) expiredNotice.style.display = 'none';
            }
        }
        const endDateEl = document.getElementById('end_date');
        const endTimeEl = document.getElementById('end_time');
        if (endDateEl) endDateEl.addEventListener('change', checkExpiredFromForm);
        if (endTimeEl) endTimeEl.addEventListener('change', checkExpiredFromForm);

        function getLocalDateInputValue(date) {
            const year = date.getFullYear();
            const month = String(date.getMonth() + 1).padStart(2, '0');
            const day = String(date.getDate()).padStart(2, '0');
            return year + '-' + month + '-' + day;
        }

        function setPromoDateLimits() {
            const isEdit = !!((document.getElementById('promo_id') || {}).value);
            const today = getLocalDateInputValue(new Date());
            const startDate = document.getElementById('start_date');
            const endDate = document.getElementById('end_date');

            [startDate, endDate].forEach(input => {
                if (!input) return;
                if (isEdit) {
                    input.removeAttribute('min');
                } else {
                    input.min = today;
                }
            });
        }

        // New promos cannot use past dates/times. Show errors as soon as a
        // date is selected, even if the other date/time fields are incomplete.
        function validatePromoDateTime() {
            const sdEl = document.getElementById('start_date');
            const stEl = document.getElementById('start_time');
            const edEl = document.getElementById('end_date');
            const etEl = document.getElementById('end_time');
            const submitBtn = document.getElementById('promoSubmitBtn');
            const startErr = document.getElementById('promo_start_err');
            const endErr = document.getElementById('promo_end_err');
            if (!sdEl || !stEl || !edEl || !etEl) return true;

            const isEdit = !!((document.getElementById('promo_id') || {}).value);

            [sdEl, stEl, edEl, etEl].forEach(el => el.classList.remove('promo-dt-invalid'));
            if (startErr) { startErr.style.display = 'none'; startErr.textContent = ''; }
            if (endErr) { endErr.style.display = 'none'; endErr.textContent = ''; }

            const showErr = (input, box, msg) => {
                if (input) input.classList.add('promo-dt-invalid');
                if (box) { box.textContent = msg; box.style.display = 'block'; }
            };

            let valid = true;
            const sd = sdEl.value, st = stEl.value, ed = edEl.value, et = etEl.value;
            const now = new Date();
            const today = getLocalDateInputValue(now);
            const startDT = sd && st ? new Date(sd + 'T' + st) : null;
            const endDT = ed && et ? new Date(ed + 'T' + et) : null;

            if (!isEdit && sd && sd < today) {
                valid = false;
                showErr(sdEl, startErr, 'Start date cannot be in the past.');
                if (st) stEl.classList.add('promo-dt-invalid');
            } else if (!isEdit && startDT && startDT < now) {
                valid = false;
                showErr(sdEl, startErr, 'Start date/time cannot be in the past.');
                stEl.classList.add('promo-dt-invalid');
            }

            if (!isEdit && ed && ed < today) {
                valid = false;
                showErr(edEl, endErr, 'End date cannot be in the past.');
                if (et) etEl.classList.add('promo-dt-invalid');
            }

            if (!sd || !st || !ed || !et) {
                valid = false;
                if ((!sd || !st) && !(startErr && startErr.textContent)) {
                    showErr(!sd ? sdEl : stEl, startErr, 'Start date and time are required.');
                }
                if ((!ed || !et) && !(endErr && endErr.textContent)) {
                    showErr(!ed ? edEl : etEl, endErr, 'End date and time are required.');
                }
            } else {
                if (endDT <= startDT) {
                    valid = false;
                    showErr(edEl, endErr, 'End date/time must be later than start date/time.');
                    etEl.classList.add('promo-dt-invalid');
                }
            }

            if (submitBtn) {
                submitBtn.disabled = !valid;
                submitBtn.style.opacity = valid ? '' : '0.55';
                submitBtn.style.cursor = valid ? '' : 'not-allowed';
            }
            return valid;
        }

        ['start_date', 'start_time', 'end_date', 'end_time'].forEach(id => {
            const el = document.getElementById(id);
            if (el) {
                el.addEventListener('input', validatePromoDateTime);
                el.addEventListener('change', validatePromoDateTime);
            }
        });
        // When saving, validate and copy custom type
        const promoFormEl = document.getElementById('promoForm');
        if (promoFormEl) promoFormEl.addEventListener('submit', function (e) {
            const sel = document.getElementById('discount_type');
            const type = sel ? sel.value : '';

            document.querySelectorAll('.promo-qty-input').forEach(qty => {
                if (qty.disabled) {
                    qty.disabled = false;
                }
            });

            // Handle ADD_NEW custom type
            if (type === 'ADD_NEW') {
                const newType = document.getElementById('new_discount_type').value.trim();
                if (!newType) {
                    alert('Please enter a name for the new discount type.');
                    e.preventDefault(); return false;
                }
                let hidden = document.getElementById('discount_type_custom');
                if (!hidden) {
                    hidden = document.createElement('input');
                    hidden.type = 'hidden';
                    hidden.name = 'discount_type_custom';
                    hidden.id = 'discount_type_custom';
                    this.appendChild(hidden);
                }
                hidden.value = newType;
            } else {
                const hidden = document.getElementById('discount_type_custom');
                if (hidden) hidden.remove();
            }

            // Require at least one product for PROMOTIONAL_PRICE
            if (type === 'PROMOTIONAL_PRICE') {
                const checked = document.querySelectorAll('.promo-prod-check:checked');
                if (checked.length === 0) {
                    alert('Please select at least one product for Promotional Price.');
                    e.preventDefault(); return false;
                }
            }

            // B1T1: promo quantity N = number of B1T1 pairs; each pair consumes
            // 2 units of stock, so 2*N must not exceed the product's stock.
            if (type === 'B1T1') {
                const checked = document.querySelectorAll('.promo-prod-check:checked');
                let invalidItem = null;
                checked.forEach(cb => {
                    if (invalidItem) return;
                    const qtyEl = document.getElementById('qty' + cb.value);
                    if (!qtyEl) return;
                    const q = parseInt(qtyEl.value) || 0;
                    const item = cb.closest('.promo-product-item');
                    const stock = item ? (parseInt(item.getAttribute('data-stock')) || 0) : 0;
                    if (q * 2 > stock) invalidItem = { q: q, stock: stock };
                });
                if (invalidItem) {
                    alert('B1T1 promo quantity ' + invalidItem.q + ' requires ' + (invalidItem.q * 2) + ' units of stock (each Buy 1 Take 1 transaction consumes 2 units), but only ' + invalidItem.stock + ' unit(s) are available. Reduce the quantity to ' + Math.floor(invalidItem.stock / 2) + ' or less.');
                    e.preventDefault(); return false;
                }
            }

            const promoName = document.getElementById('promo_name').value.trim();
            if (!promoName) {
                alert('Promo name is required.');
                e.preventDefault(); return false;
            }

            const promoValue = document.getElementById('discount_value').value.trim();
            if ((!promoValue || Number(promoValue) <= 0) && type !== 'ADD_NEW' && type !== 'B1T1') {
                alert('Please enter a valid discount value.');
                e.preventDefault(); return false;
            }

            // Date/time validation (live state mirrors the inline messages above)
            if (!validatePromoDateTime()) {
                const startMsg = (document.getElementById('promo_start_err') || {}).textContent;
                const endMsg = (document.getElementById('promo_end_err') || {}).textContent;
                alert(startMsg || endMsg || 'Please fix the promo dates/times before saving.');
                e.preventDefault(); return false;
            }

            // Explicitly submit so the form does not silently stop here.
            return true;
        });


        // Stop backdrop clicks before any shared window-level modal handlers run.
        document.addEventListener('click', function (event) {
            if (event && event.target instanceof Element && event.target.classList.contains('modal')) {
                event.preventDefault();
                event.stopPropagation();
            }
        }, true);

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                const confirmDeductModal = document.getElementById('confirmDeductModal');
                if (confirmDeductModal && confirmDeductModal.style.display === 'block') {
                    closeConfirmDeductModal();
                    return;
                }
                const addProductModal = document.getElementById('inventoryAddProductModal');
                if (addProductModal && addProductModal.style.display === 'block') {
                    closeAddProductModal();
                }
            }
        });

        // Real-time validation for Damaged Quantity input
        function validateDamageQty(input) {
            const errEl = document.getElementById('qty_damage_error');
            const currentStock = parseInt((document.getElementById('damaged_current_stock') || {}).value || 0) || 0;
            const val = parseInt(input.value || 0);
            if (!errEl) return;

            if (isNaN(val) || val <= 0) {
                input.style.borderColor = '#e74c3c';
                errEl.textContent = 'Quantity must be greater than 0.';
                errEl.style.display = 'block';
            } else if (val > currentStock) {
                input.style.borderColor = '#e74c3c';
                errEl.textContent = 'Cannot exceed current stock (' + currentStock + ' pcs). Will result in negative stock.';
                errEl.style.display = 'block';
            } else {
                input.style.borderColor = '#2ecc71';
                errEl.style.display = 'none';
            }
        }

        function getAdjustFormSnapshot(form) {
            const formEl = form || document.getElementById('adjustForm');
            if (!formEl) return {};
            const snapshot = {};

            formEl.querySelectorAll('input, select, textarea').forEach(el => {
                const name = el.name || '';
                // Supplier selection is informational only and must NOT count as an edit.
                if (!name || ['variant_id', 'adjustment_type', 'action_type', 'edit_supplier_id'].includes(name)) return;
                if (el.type === 'radio' || el.type === 'checkbox') {
                    snapshot[name] = el.checked ? (el.value || 'checked') : '';
                    return;
                }
                snapshot[name] = el.value || '';
            });

            return snapshot;
        }

        function hasAdjustFormChanges(form) {
            const current = getAdjustFormSnapshot(form);
            const baseline = window._adjustFormBaseline || {};
            const allKeys = new Set([...Object.keys(baseline), ...Object.keys(current)]);

            for (const key of allKeys) {
                if (String(current[key] || '') !== String(baseline[key] || '')) {
                    return true;
                }
            }

            return false;
        }

        function syncAdjustSaveButtonState() {
            const saveBtn = document.getElementById('saveAdjustBtn');
            const msg = document.getElementById('adjust_no_changes_msg');
            if (!saveBtn) return;

            const changed = hasAdjustFormChanges();
            saveBtn.disabled = !changed;
            saveBtn.style.opacity = changed ? '1' : '0.55';
            saveBtn.style.cursor = changed ? 'pointer' : 'not-allowed';
            saveBtn.style.filter = changed ? 'none' : 'grayscale(0.15)';

            if (msg) {
                msg.style.display = changed ? 'none' : 'block';
            }
        }

        // Validate the Edit / Save Changes form — checks supplier has existing variants
        function validateAdjustForm(form) {
            const supplierSel = document.getElementById('edit_supplier_id');
            const supplierId = supplierSel ? supplierSel.value : '';

            if (!hasAdjustFormChanges(form)) {
                const msg = document.getElementById('adjust_no_changes_msg');
                if (msg) {
                    msg.style.display = 'block';
                    msg.textContent = 'No changes to save.';
                }
                showToast('No changes to save.', 'error');
                const saveBtn = document.getElementById('saveAdjustBtn');
                if (saveBtn) {
                    saveBtn.disabled = true;
                    saveBtn.style.opacity = '0.55';
                    saveBtn.style.cursor = 'not-allowed';
                }
                return false;
            }

            // Only validate if a specific supplier (not empty, not ADD_NEW) is chosen
            if (supplierId && supplierId !== '' && supplierId !== '0' && supplierId !== 'ADD_NEW') {
                const variants = window._currentEditProductVariants || [];
                if (variants.length > 0) {
                    const filtered = variants.filter(v => String(v.Supplier_ID) === String(supplierId));
                    if (filtered.length === 0) {
                        // Show inline error under supplier select
                        let errEl = document.getElementById('edit_supplier_err');
                        if (!errEl) {
                            errEl = document.createElement('div');
                            errEl.id = 'edit_supplier_err';
                            errEl.style.cssText = 'color:#e74c3c; font-size:0.78rem; margin-top:4px; padding:6px 10px; background:rgba(231,76,60,0.1); border-radius:6px; border:1px solid rgba(231,76,60,0.25);';
                            supplierSel.parentNode.appendChild(errEl);
                        }
                        errEl.textContent = '⚠ This supplier has no existing variants for this product. Please select a different supplier or choose "None / Unassigned".';
                        errEl.style.display = 'block';
                        supplierSel.style.borderColor = '#e74c3c';
                        supplierSel.focus();
                        return false; // Block submit — modal stays open
                    } else {
                        // Clear any previous error
                        const errEl = document.getElementById('edit_supplier_err');
                        if (errEl) errEl.style.display = 'none';
                        if (supplierSel) supplierSel.style.borderColor = '';
                    }
                }
            }

            // Validate new color name if ADD_NEW selected
            var adjColorSel = document.getElementById('edit_color_id');
            if (adjColorSel && adjColorSel.value === 'ADD_NEW') {
                var adjColorNew = document.getElementById('edit_new_color_input');
                if (!adjColorNew || !isValidColorName(adjColorNew.value)) {
                    showToast('Color name must be letters only (no numbers or special characters).', 'error');
                    if (adjColorNew) { adjColorNew.focus(); adjColorNew.style.borderColor = '#e74c3c'; }
                    return false;
                }
            }

            return true;
        }

        document.addEventListener('DOMContentLoaded', function () {
            const adjustForm = document.getElementById('adjustForm');
            if (!adjustForm) return;

            adjustForm.querySelectorAll('input, select, textarea').forEach(el => {
                el.addEventListener('input', syncAdjustSaveButtonState);
                el.addEventListener('change', syncAdjustSaveButtonState);
            });

            window._adjustFormBaseline = getAdjustFormSnapshot(adjustForm);
            syncAdjustSaveButtonState();

            // Refresh the "no edits" baseline once the variant data finishes
            // loading into the Edit modal, so Save Changes stays disabled until
            // the user makes an actual edit (supplier selection excluded).
            const installSaveBtnBaselineHook = function () {
                if (typeof window.adjustStock !== 'function') return;
                if (window.adjustStock._saveBtnBaselineWrapped) return;
                const originalAdjustStock = window.adjustStock;
                window.adjustStock = function () {
                    const result = originalAdjustStock.apply(this, arguments);
                    let tries = 0;
                    const iv = setInterval(function () {
                        tries++;
                        const form = document.getElementById('adjustForm');
                        const bc = (document.getElementById('barcode_display') || {}).value;
                        if (form && bc) {
                            window._adjustFormBaseline = getAdjustFormSnapshot(form);
                            syncAdjustSaveButtonState();
                            clearInterval(iv);
                        } else if (tries > 40) {
                            if (form) {
                                window._adjustFormBaseline = getAdjustFormSnapshot(form);
                                syncAdjustSaveButtonState();
                            }
                            clearInterval(iv);
                        }
                    }, 100);
                    return result;
                };
                window.adjustStock._saveBtnBaselineWrapped = true;
            };
            installSaveBtnBaselineHook();
        });

        function markAsDamaged() {
            const variantId = (document.getElementById('variant_id') || {}).value;
            const damagedVariantId = document.getElementById('damaged_variant_id');
            if (damagedVariantId) damagedVariantId.value = variantId;

            const damagedAdjustmentType = document.getElementById('damaged_adjustment_type');
            if (damagedAdjustmentType) damagedAdjustmentType.value = 'remove';

            const damageTypeVal = document.getElementById('damaged_damage_type_val');
            if (damageTypeVal) damageTypeVal.value = document.querySelector('#damagedStockForm input[name="damage_type"]:checked')?.value || 'STORE_DAMAGE';

            // 1. Validation: Ensure variant exists
            if (!variantId || variantId === '0' || variantId.trim() === '') {
                showToast('Cannot process damaged stock: This item has no variants. Please select or add a variant first.', 'error');
                return false;
            }

            const damagedSupplierId = document.getElementById('damaged_supplier_id');
            if (!damagedSupplierId || !damagedSupplierId.value) {
                showToast('Please select the supplier whose stock will be deducted.', 'error');
                if (damagedSupplierId) damagedSupplierId.focus();
                return false;
            }

            // 2. Validation: Check current stock
            const currentStockInput = document.getElementById('damaged_current_stock');
            const currentStock = parseInt(currentStockInput ? currentStockInput.value : 0) || 0;
            if (currentStock <= 0) {
                showToast('Cannot process damaged stock: This variant currently has 0 stock in inventory.', 'error');
                return false;
            }

            // 3. Validation: Check entered damaged quantity
            const qtyInput = document.getElementById('damaged_quantity');
            const qty = parseInt(qtyInput ? qtyInput.value : 0) || 0;
            if (qty <= 0) {
                showToast('Please enter a quantity to mark as damaged (must be > 0).', 'error');
                if (qtyInput) qtyInput.focus();
                return false;
            }
            if (qty > currentStock) {
                showToast('Damaged quantity (' + qty + ') cannot exceed current available stock (' + currentStock + ').', 'error');
                if (qtyInput) qtyInput.focus();
                return false;
            }

            // 4. Validation: Check notes / reason
            const notesInput = document.querySelector('#damagedStockForm input[name="notes"]');
            const rawNotes = notesInput ? notesInput.value.trim() : '';
            if (!rawNotes) {
                showToast('Please enter the reason why this item is damaged.', 'error');
                if (notesInput) notesInput.focus();
                return false;
            }

            // 5. Determine damage classification (Store Damage vs Supplier Defect)
            const damageTypeRadio = document.querySelector('#damagedStockForm input[name="damage_type"]:checked');
            const damageType = damageTypeRadio ? damageTypeRadio.value : 'STORE_DAMAGE';
            const hiddenType = document.getElementById('damaged_damage_type_val');
            if (hiddenType) hiddenType.value = damageType;

            const cleanNotes = rawNotes.replace(/^(?:\[[^\]]*\]\s*)+/i, '');
            notesInput.value = '[' + damageType + '] ' + cleanNotes;

            // 6. Custom Confirmation Modal matching system theme
            const typeLabel = (damageType === 'SUPPLIER_DEFECT')
                ? 'Supplier Defect (This will automatically generate an RTV request to the admin)'
                : 'Store Damage';

            const qtySpan = document.getElementById('confirm_deduct_qty');
            const typeSpan = document.getElementById('confirm_deduct_type');
            const reasonSpan = document.getElementById('confirm_deduct_reason');

            if (qtySpan) qtySpan.textContent = qty + ' pcs';
            if (typeSpan) typeSpan.textContent = typeLabel;
            if (reasonSpan) reasonSpan.textContent = cleanNotes;

            const modal = document.getElementById('confirmDeductModal');
            if (modal) modal.style.display = 'block';

            document.getElementById('damaged_adjustment_type').value = 'remove';
            return false;
        }

        function closeConfirmDeductModal() {
            const modal = document.getElementById('confirmDeductModal');
            if (modal) modal.style.display = 'none';
        }

        function proceedDeductStock() {
            var okBtn = document.getElementById('confirmDeductOkBtn');
            var cancelBtn = document.getElementById('confirmDeductCancelBtn');
            if (okBtn && okBtn.dataset.busy) return;
            if (okBtn) {
                okBtn.dataset.busy = '1';
                okBtn.disabled = true;
                okBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Deducting...';
            }
            if (cancelBtn) cancelBtn.disabled = true;

            closeConfirmDeductModal();
            var form = document.getElementById('damagedStockForm');
            if (form) {
                form.submit();
            }
        }
    </script>

    <?php if (false && $sod_missing): ?>
        <!-- Start of Day Required Modal -->
        <div id="sodModal" class="modal"
            style="display: block; position: fixed; z-index: 1000; right: 20px; bottom: 20px; left: auto; top: auto; width: auto; height: auto; overflow: visible; background: transparent; backdrop-filter: none; pointer-events: none;">
            <div class="modal-content"
                style="margin: 0; padding: 28px; border: 1px solid var(--border-color); width: 390px; max-width: calc(100vw - 40px); border-radius: 16px; text-align: center; box-shadow: 0 10px 40px rgba(0,0,0,0.3); animation: slideDown 0.4s cubic-bezier(0.18, 0.89, 0.32, 1.28); pointer-events: auto;">
                <div
                    style="background: rgba(193, 27, 23, 0.12); color: var(--accent-primary, #c11b17); width: 80px; height: 80px; line-height: 80px; border-radius: 50%; font-size: 32px; margin: 0 auto 25px; border: 2px solid rgba(193, 27, 23, 0.3);">
                    <i class="fas fa-lock"></i>
                </div>
                <h2 style="margin-bottom: 15px; color: var(--text-primary); font-weight: 700;">Start of Day Required</h2>
                <p style="color: var(--text-secondary); line-height: 1.6; margin-bottom: 30px; font-size: 16px;">
                    You must complete the <strong>Start of Day (SOD)</strong> inventory audit before you can perform any
                    stock adjustments or transactions.
                </p>
                <div style="display: flex; flex-direction: column; gap: 12px;">
                    <a href="audit.php?type=SOD" class="btn btn-primary"
                        style="background: var(--accent-primary, #c11b17); color: #fff; padding: 14px; text-decoration: none; border-radius: 10px; font-weight: 600; display: block; border: none;">
                        <i class="fas fa-sun" style="margin-right: 8px;"></i> Complete SOD Now
                    </a>
                    <p style="font-size: 12px; color: var(--text-secondary); margin-top: 10px;">If submitted by staff, Admin approval is
                        required to unlock.</p>
                </div>
            </div>
        </div>
        <style>
            body {
                overflow: hidden;
            }

            /* Lock scroll when SOD is missing */
            @keyframes slideDown {
                from {
                    opacity: 0;
                    transform: translateY(-50px);
                }

                to {
                    opacity: 1;
                    transform: translateY(0);
                }
            }
        </style>
    <?php endif; ?>

    <!-- Add Product Modal -->
    <div id="inventoryAddProductModal" class="modal"
        style="display:none; align-items:center; justify-content:center; position:fixed; z-index:999999; inset:0; overflow-y:auto; padding:20px; box-sizing:border-box; background:rgba(0,0,0,0.7); backdrop-filter:blur(5px);">
        <div class="modal-content"
            style="margin:auto; padding:20px 24px; width:95%; max-width:700px; max-height:90vh; overflow-y:auto; box-sizing:border-box; transform:none; border-radius:14px; box-shadow:0 10px 45px rgba(0,0,0,0.35); position:relative; border:1px solid var(--border-color);">
            <div
                style="position:sticky; top:-20px; z-index:10; background:var(--bg-surface); display:flex; justify-content:space-between; align-items:center; margin-bottom:18px; border-bottom:1px solid var(--border-color); padding:20px 0 14px;">
                <div style="display:flex; align-items:center; gap:12px;">
                    <div>
                        <h2 style="margin:0; font-size:1.3rem; font-weight:700; color:var(--text-primary);" id="addProductModalTitle">Add Product
                            &amp; Stock Intake</h2>
                        <small id="addProductModalSubtitle"
                            style="color:var(--text-secondary); font-size:0.82rem;">Search an existing product
                            or enter barcode to add stock, or create a new product.</small>
                    </div>
                </div>
                <span onclick="closeAddProductModal()"
                    style="cursor:pointer; font-size:1.6em; line-height:1; color:var(--text-secondary); transition:opacity 0.2s;"
                    onmouseover="this.style.opacity='1'" onmouseout="this.style.opacity='.7'">&times;</span>
            </div>

            <form method="POST" id="addProductForm" enctype="multipart/form-data" style="margin-top:0;"
                onsubmit="return handleInventoryAddSubmit(event);">
                <input type="hidden" name="action" value="add_product">

                <!-- ── STEP 1: PRODUCT INFORMATION ─────────────────────────────── -->
                <div class="modal-step-card">
                    <div class="modal-step-header">
                        <div class="modal-step-title">
                            <span class="modal-step-pill">STEP 1</span>
                            <span>Product Information</span>
                        </div>
                        <div style="display:flex; align-items:center; gap:8px;">
                            <span id="productStatusBanner" class="product-status-banner new">
                                New Product Mode
                            </span>
                            <span id="productLockBadge"
                                style="display:none; background:#e74c3c; color:#fff; font-size:.72em; padding:2px 10px; border-radius:20px; font-weight:600;">
                                Locked
                            </span>
                            <button type="button" id="btnChangeProduct" onclick="clearSelectedProduct()"
                                class="btn-change-product" style="display:none;" title="Change selected product">
                                <i class="fas fa-times"></i> Change
                            </button>
                        </div>
                    </div>
                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:14px;">
                        <!-- Product Name: searchable dropdown -->
                        <div class="form-group" style="position:relative;">
                            <label
                                style="font-weight:600; display:flex; align-items:center; justify-content:space-between;">
                                <span>Product Name <span style="color:#e74c3c;">*</span></span>
                                <span id="productLockBadgeInline"
                                    style="display:none;background:#2ecc71;color:#fff;font-size:.68em;padding:1px 8px;border-radius:12px;font-weight:700;">✔
                                    Existing</span>
                            </label>
                            <div class="product-search-wrapper" style="position:relative;">
                                <input type="text" id="f_product_name_search" class="form-control product-search-input"
                                    placeholder="Search existing product or enter new name..." autocomplete="off"
                                    oninput="filterProductDropdown(this.value)" onfocus="openProductDropdown()"
                                    onkeydown="handleProductDropdownKey(event)">
                                <input type="hidden" name="product_name" id="f_product_name" required>
                                <input type="hidden" name="selected_product_id" id="f_selected_product_id" value="">
                                <div class="product-dropdown-list" id="productDropdownList"></div>
                            </div>
                            <small
                                style="font-size:0.75rem; color:var(--text-secondary,#888); margin-top:3px; display:block;">Click
                                or type to search products, or pick "+ Add New".</small>
                        </div>
                        <div class="form-group"><label style="font-weight:600;">Brand <span
                                    style="color:#e74c3c;">*</span></label>
                            <input type="text" name="brand" id="f_brand" required class="form-control"
                                placeholder="e.g. Nike, Adidas">
                        </div>
                        <div class="form-group"><label style="font-weight:600;">Category <span
                                    style="color:#e74c3c;">*</span></label>
                            <select name="category_id" id="inv_p_category" required class="form-control"
                                onchange="checkNewOption(this,'new_category_input'); onAddCategoryChange(this);">
                                <option value="" disabled selected>-- Select Category --</option>
                                <?php foreach ($categories as $cat): ?>
                                    <option value="<?php echo $cat['Category_ID']; ?>"
                                        data-name="<?php echo htmlspecialchars($cat['Category_Name']); ?>">
                                        <?php echo htmlspecialchars($cat['Category_Name']); ?>
                                    </option>
                                <?php endforeach; ?>
                                <option value="ADD_NEW">+ Add New Category</option>
                            </select>
                            <input type="text" name="new_category" id="new_category_input"
                                placeholder="Enter new category name" class="form-control"
                                style="display:none;margin-top:5px;">
                        </div>
                        <div class="form-group"><label style="font-weight:600;">Supplier <span
                                    style="color:#e74c3c;">*</span></label>
                            <select name="supplier_id" id="inv_p_supplier" required class="form-control"
                                onchange="checkNewSupplierOption(this,'new_supplier_group')">
                                <option value="" disabled selected>-- Select Supplier --</option>
                                <?php foreach ($suppliers as $sup): ?>
                                    <option value="<?php echo $sup['Supplier_ID']; ?>"
                                        data-name="<?php echo htmlspecialchars($sup['Supplier_Name']); ?>">
                                        <?php echo htmlspecialchars($sup['Supplier_Name']); ?>
                                    </option>
                                <?php endforeach; ?>
                                <option value="ADD_NEW">+ Add New Supplier</option>
                            </select>
                            <div id="new_supplier_group" style="display:none; margin-top:6px;">
                                <input type="text" name="new_supplier_name" id="new_supplier_name"
                                    placeholder="Supplier Name *" class="form-control" style="margin-bottom:2px;"
                                    oninput="liveValidateSupplierName(this)" onblur="liveValidateSupplierName(this,true)">
                                <small id="supplier_name_live_error"
                                    style="color:#e74c3c;font-size:0.75rem;display:none;margin-bottom:5px;"></small>
                                <div style="display:grid; grid-template-columns:1fr 1fr; gap:6px; margin-bottom:2px;">
                                    <div>
                                        <input type="text" name="new_supplier_contact" id="new_supplier_contact"
                                            placeholder="639XXXXXXXXX *" class="form-control"
                                            inputmode="numeric" maxlength="12" oninput="liveValidateSupplierContact(this)">
                                        <small id="contact_live_error"
                                            style="color:#e74c3c; font-size:0.75rem; display:none; margin-top:2px;"></small>
                                    </div>
                                    <div>
                                        <input type="email" name="new_supplier_email" id="new_supplier_email"
                                            placeholder="Email *" class="form-control"
                                            oninput="liveValidateSupplierEmail(this)" onblur="liveValidateSupplierEmail(this,true)">
                                        <small id="email_live_error"
                                            style="color:#e74c3c; font-size:0.75rem; display:none; margin-top:2px;"></small>
                                    </div>
                                </div>
                                <input type="text" name="new_supplier_address" id="new_supplier_address"
                                    placeholder="Complete Address *" class="form-control" style="margin-top:6px;">
                                <small style="color:#888; font-size:0.75rem; margin-top:4px; display:block;">* All
                                    fields required &bull; Contact: starts with 639, exactly 12 digits &bull; Email:
                                    must be a unique @gmail.com or @yahoo.com address</small>
                            </div>
                        </div>
                        <div class="form-group"><label style="font-weight:600;">Cost Price (₱) <span
                                    style="color:#e74c3c;">*</span></label>
                            <input type="number" step="0.01" name="cost_price" id="f_cost_price" required
                                class="form-control" placeholder="0.00" oninput="checkPriceComparison()">
                        </div>
                        <div class="form-group"><label style="font-weight:600;">Selling Price (₱) <span
                                    style="color:#e74c3c;">*</span></label>
                            <input type="number" step="0.01" name="selling_price" id="f_selling_price" required
                                class="form-control" placeholder="0.00" oninput="checkPriceComparison()">
                            <small id="price_comparison_msg"
                                style="display:block; margin-top:4px; font-size:0.8em;"></small>
                        </div>
                        <div class="form-group" style="grid-column: span 2;"><label style="font-weight:600;">Product
                                Model Image</label>
                            <input type="file" name="product_image_file" id="product_image_file" class="form-control"
                                accept=".jpg,.jpeg,.png,image/jpeg,image/png"
                                onchange="showSelectedImageFilename(this, 'product_image_filename')">
                            <input type="hidden" name="product_image_url" id="f_product_image_url">
                            <small id="product_image_filename" style="display:block; margin-top:3px; overflow-wrap:anywhere;">No file selected</small>
                        </div>
                    </div>
                </div>

                <!-- ── STEP 2: VARIANTS & STOCK INTAKE ────────────────────────── -->
                <div class="modal-step-card" style="margin-top:14px;">
                    <div class="modal-step-header">
                        <div class="modal-step-title">
                            <span class="modal-step-pill">STEP 2</span>
                            <span>Variant Details &amp; Stock Intake</span>
                        </div>
                        <button type="button" onclick="addVariantRow()" class="btn btn-sm"
                            style="background:#c0392b; color:#fff; border:none; border-radius:6px; padding:6px 14px; font-size:.82em; cursor:pointer; display:inline-flex; align-items:center; gap:6px; font-weight:600;">
                            <i class="fas fa-plus"></i> Add Another Variant
                        </button>
                    </div>

                    <div
                        style="background:rgba(52,152,219,0.08); border:1px solid rgba(52,152,219,0.25); padding:7px 12px; border-radius:6px; margin-bottom:12px; font-size:0.8rem; color:#85c1e9; display:flex; align-items:center; gap:8px;">
                        <span><strong>Tip:</strong> Enter an existing barcode to automatically load and lock its
                            <strong>Size</strong>, <strong>Color</strong>, and stock info. Enter a new barcode to
                            register a new variant.</span>
                    </div>

                    <div style="width:100%; overflow-x:auto;">
                        <table style="width:100%; table-layout:fixed; border-collapse:collapse; font-size:.82em;"
                            id="variantTable">
                            <thead>
                                <tr
                                    style="border-bottom:1px solid rgba(255,255,255,0.1); text-align:left; color:var(--text-secondary,#aaa);">
                                    <th style="width:23%; padding:6px 4px;">Barcode <span
                                            style="color:#e74c3c;">*</span></th>
                                    <th style="width:16%; padding:6px 4px;">Size <span
                                            style="color:#e74c3c;">*</span></th>
                                    <th style="width:18%; padding:6px 4px;">Color <span
                                            style="color:#e74c3c;">*</span></th>
                                    <th style="width:10%; padding:6px 4px;">Qty <span
                                            style="color:#e74c3c;">*</span></th>
                                    <th style="width:27%; padding:6px 4px;">Variant Image</th>
                                    <th style="width:6%; padding:6px 2px; text-align:center;"></th>
                                </tr>
                            </thead>
                            <tbody id="variantTableBody"></tbody>
                        </table>
                    </div>
                </div>

                <div style="margin-top:20px; display:flex; justify-content:flex-end; gap:10px;">
                    <button type="submit" class="btn btn-primary product"
                        style="padding:10px 24px; font-weight:600; min-width:120px;">Save Stock</button>
                    <button type="button" onclick="closeAddProductModal()" class="btn btn-secondary"
                        style="padding:10px 20px;">Cancel</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        // ── Size / Color data from PHP ─────────────────────────────
        var sizeOptions = <?php echo json_encode(array_map(function ($s) {
            return ['id' => $s['Size_ID'], 'label' => $s['Size']];
        }, $filtered_sizes ?? [])); ?>;
        var numericSizeOptions = <?php echo json_encode(array_map(function ($s) {
            return ['id' => $s['Size_ID'], 'label' => $s['Size']];
        }, $numeric_sizes ?? [])); ?>;
        var jerseySizeOptions = <?php echo json_encode(array_map(function ($s) {
            return ['id' => $s['Size_ID'], 'label' => $s['Size']];
        }, $jersey_sizes ?? [])); ?>;
        var bagSizeOptions = <?php echo json_encode(array_map(function ($s) {
            return ['id' => $s['Size_ID'], 'label' => $s['Size']];
        }, $bag_sizes ?? [])); ?>;
        var oneSizeId = <?php echo json_encode($one_size_id); ?>;
        var colorOptions = <?php echo json_encode(array_map(function ($c) {
            return ['id' => $c['Color_ID'], 'label' => $c['Color_Name']];
        }, $filtered_colors ?? [])); ?>;

        // ── Product Dropdown Data ───────────────────────────────────
        var _allProducts = []; // will be loaded via AJAX
        var _pdropHighlightIdx = -1;
        var _selectedProductId = null; // null = new product, number = existing product ID
        var _productSelectedFromCatalog = false;

        function loadProductsForDropdown() {
            if (_allProducts.length > 0) return; // already loaded
            fetch('inventory.php?action=get_products_list')
                .then(r => r.json())
                .then(data => { _allProducts = data || []; })
                .catch(() => { });
        }

        function openProductDropdown() {
            loadProductsForDropdown();
            filterProductDropdown(document.getElementById('f_product_name_search').value);
        }

        function filterProductDropdown(query) {
            var list = document.getElementById('productDropdownList');
            if (!list) return;
            var q = (query || '').toLowerCase().trim();
            var filtered = _allProducts.filter(function (p) {
                return p.Product_Name.toLowerCase().indexOf(q) !== -1 ||
                    (p.Brand && p.Brand.toLowerCase().indexOf(q) !== -1);
            });
            var html = '';
            if (filtered.length > 0) {
                filtered.slice(0, 60).forEach(function (p, i) {
                    html += '<div class="product-dropdown-item" data-idx="' + i + '" data-id="' + p.Product_ID + '"' +
                        ' onclick="selectProductFromDropdown(' + JSON.stringify(p).replace(/"/g, '&quot;') + ')">' +
                        '<div class="pdrop-name">' + escHtml(p.Product_Name) + '</div>' +
                        '<div class="pdrop-brand">' + escHtml(p.Brand || '') + ' &middot; ' + escHtml(p.Category_Name || '') + '</div>' +
                        '</div>';
                });
            }
            // Always show "Add New" option
            var addNewLabel = q ? ('+ Add new: "' + escHtml(query) + '"') : '+ Add New Product';
            html += '<div class="product-dropdown-item add-new-item" onclick="selectAddNewProduct(' + JSON.stringify(query).replace(/"/g, '&quot;') + ')">' + addNewLabel + '</div>';
            list.innerHTML = html;
            list.classList.add('open');
            _pdropHighlightIdx = -1;
        }

        function handleProductDropdownKey(e) {
            var list = document.getElementById('productDropdownList');
            if (!list || !list.classList.contains('open')) return;
            var items = list.querySelectorAll('.product-dropdown-item');
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                _pdropHighlightIdx = Math.min(_pdropHighlightIdx + 1, items.length - 1);
                items.forEach(function (it, i) { it.classList.toggle('highlighted', i === _pdropHighlightIdx); });
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                _pdropHighlightIdx = Math.max(_pdropHighlightIdx - 1, 0);
                items.forEach(function (it, i) { it.classList.toggle('highlighted', i === _pdropHighlightIdx); });
            } else if (e.key === 'Enter' && _pdropHighlightIdx >= 0) {
                e.preventDefault();
                items[_pdropHighlightIdx].click();
            } else if (e.key === 'Escape') {
                closeProductDropdown();
            }
        }

        function selectProductFromDropdown(product) {
            _selectedProductId = product.Product_ID;
            _productSelectedFromCatalog = true;
            document.getElementById('f_product_name_search').value = product.Product_Name;
            document.getElementById('f_product_name').value = product.Product_Name;
            document.getElementById('f_selected_product_id').value = product.Product_ID;
            closeProductDropdown();
            // Autofill and lock product info
            fillAndLockProductInfo({
                Product_ID: product.Product_ID,
                Product_Name: product.Product_Name,
                Brand: product.Brand,
                Category_ID: product.Category_ID,
                Supplier_ID: product.Supplier_ID,
                Cost_Price: product.Cost_Price,
                Selling_Price: product.Selling_Price,
                Image_Path: product.Image_Path || ''
            });
            document.getElementById('f_product_name_search').readOnly = true;
            var badge = document.getElementById('productLockBadgeInline');
            if (badge) badge.style.display = 'inline';
            var changeBtn = document.getElementById('btnChangeProduct');
            if (changeBtn) changeBtn.style.display = 'inline-flex';
        }

        async function matchExistingProductFromForm() {
            if (_selectedProductId) return null;
            var searchInput = document.getElementById('f_product_name_search');
            var productName = (searchInput && searchInput.value)
                || (document.getElementById('f_product_name') || {}).value
                || '';
            var brandName = (document.getElementById('f_brand') || {}).value || '';
            productName = productName.trim();
            brandName = brandName.trim();
            if (!productName || !brandName) return null;

            var matchResponse = await fetch('inventory.php?action=match_existing_product&product_name='
                + encodeURIComponent(productName)
                + '&brand=' + encodeURIComponent(brandName), {
                    headers: { 'Accept': 'application/json' },
                    credentials: 'same-origin'
                });
            var matchData = await matchResponse.json();
            if (!matchResponse.ok) {
                throw new Error(matchData.error || 'Unable to check for an existing product.');
            }
            var currentName = ((searchInput && searchInput.value)
                || (document.getElementById('f_product_name') || {}).value
                || '').trim();
            var currentBrand = ((document.getElementById('f_brand') || {}).value || '').trim();
            if (matchData.product && !_selectedProductId
                && currentName.toLowerCase() === productName.toLowerCase()
                && currentBrand.toLowerCase() === brandName.toLowerCase()) {
                selectProductFromDropdown(matchData.product);
                return matchData.product;
            }
            return null;
        }

        ['f_product_name_search', 'f_brand'].forEach(function (id) {
            var input = document.getElementById(id);
            if (input) {
                input.addEventListener('blur', function () {
                    matchExistingProductFromForm().catch(function (error) {
                        console.error('Existing product lookup failed:', error);
                    });
                });
            }
        });

        function selectAddNewProduct(name) {
            _selectedProductId = null;
            _productSelectedFromCatalog = false;
            var searchInput = document.getElementById('f_product_name_search');
            searchInput.value = name || '';
            document.getElementById('f_product_name').value = name || '';
            document.getElementById('f_selected_product_id').value = '';
            closeProductDropdown();
            // Unlock product info if it was locked by a previous selection
            unlockProductInfoIfClear(false);
            searchInput.readOnly = false;
            var badge = document.getElementById('productLockBadgeInline');
            if (badge) badge.style.display = 'none';
            var changeBtn = document.getElementById('btnChangeProduct');
            if (changeBtn) changeBtn.style.display = 'none';
            var statusBanner = document.getElementById('productStatusBanner');
            if (statusBanner) {
                statusBanner.className = 'product-status-banner new';
                statusBanner.textContent = 'New Product Mode';
            }
        }

        function closeProductDropdown() {
            var list = document.getElementById('productDropdownList');
            if (list) list.classList.remove('open');
        }

        // Close dropdown when clicking outside
        document.addEventListener('click', function (e) {
            var wrapper = document.querySelector('.product-search-wrapper');
            if (wrapper && !wrapper.contains(e.target)) {
                closeProductDropdown();
                // If user typed freely without selecting, treat as "Add New"
                var searchInput = document.getElementById('f_product_name_search');
                if (searchInput && !_selectedProductId) {
                    document.getElementById('f_product_name').value = searchInput.value;
                }
            }
        });

        function escHtml(str) {
            return String(str || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        }

        // Category name → type mapping
        var catTypeMap = <?php
        $catMap = [];
        foreach ($categories as $cat) {
            $name = strtolower(trim($cat['Category_Name']));
            if (strpos($name, 'sock') !== false) {
                $catMap[(string) $cat['Category_ID']] = 'socks';
            } elseif ($name === 'jersey') {
                $catMap[(string) $cat['Category_ID']] = 'jersey';
            } elseif ($name === 'bag') {
                $catMap[(string) $cat['Category_ID']] = 'bag';
            } elseif ($name === 'shoes' || $name === 'slides') {
                $catMap[(string) $cat['Category_ID']] = 'numeric';
            } else {
                $catMap[(string) $cat['Category_ID']] = 'all';
            }
        }
        echo json_encode($catMap);
        ?>;

        var variantRowCount = 0;
        var productLocked = false;
        var currentCategoryType = 'all'; // tracks current selected category type for Add modal
        // Snapshot of product info BEFORE any barcode autofill (so we can restore on clear)
        var _preAutofillSnapshot = null;

        // Returns filtered size options based on category type
        function getSizeOptionsForCategory(catType) {
            if (catType === 'numeric') return numericSizeOptions;
            if (catType === 'jersey') return jerseySizeOptions;
            if (catType === 'bag') return bagSizeOptions;
            if (catType === 'socks') return [{ id: oneSizeId, label: 'One Size' }];
            return sizeOptions; // 'all'
        }

        // Called when category changes in Add Product modal
        function onAddCategoryChange(sel) {
            var catId = sel ? (sel.value !== undefined ? sel.value : sel) : '';
            var catType = catTypeMap[catId] || 'all';
            currentCategoryType = catType;
            // Rebuild all existing size selects
            var rows = document.querySelectorAll('#variantTableBody tr');
            rows.forEach(function (row) {
                var idx = row.id.replace('vrow_', '');
                rebuildSizeCellForRow(row, idx, catType);
            });
            checkPriceComparison();
        }

        // Called when category changes in Edit modal
        function onEditCategoryChange(sel, selectedSizeId) {
            var catId = sel ? (sel.value !== undefined ? sel.value : sel) : '';
            var catType = catTypeMap[catId] || 'all';
            var sizeWrap = document.getElementById('edit_size_wrap');
            if (!sizeWrap) return;
            if (catType === 'socks') {
                sizeWrap.innerHTML = buildOneSizeHtml('edit_size_id');
            } else {
                var opts = getSizeOptionsForCategory(catType);
                sizeWrap.innerHTML = buildEditSizeSelectHtml(opts, selectedSizeId);
            }
        }
        window.onEditCategoryChange = onEditCategoryChange;

        function buildEditSizeSelectHtml(opts, selectedSizeId) {
            var html = '<select name="edit_size_id" id="edit_size_id" class="form-control" onchange="checkEditNewOption(this,\'edit_new_size_input\')" style="height:36px; font-size:0.88rem;">';
            html += '<option value="">-- Select Size --</option>';
            opts.forEach(function (o) {
                var sel = (selectedSizeId && String(selectedSizeId) === String(o.id)) ? 'selected' : '';
                html += '<option value="' + o.id + '" ' + sel + '>' + o.label + '</option>';
            });
            html += '<option value="ADD_NEW">+ Add New Size</option>';
            html += '</select>';
            html += '<input type="text" name="edit_new_size" id="edit_new_size_input" placeholder="Enter new size" class="form-control" style="display:none; margin-top:6px; height:34px; font-size:0.85rem;">';
            return html;
        }

        function buildOneSizeHtml(inputId) {
            return '<input type="hidden" name="' + inputId + '" id="' + inputId + '" value="' + oneSizeId + '">' +
                '<input type="text" class="form-control" value="One Size" readonly disabled style="width:100%; height:32px; font-size:0.82rem; padding:3px 5px; box-sizing:border-box; background:rgba(255,255,255,0.05); cursor:not-allowed; color:var(--text-secondary); pointer-events:none;">';
        }

        // Rebuilds the size <td> of a given variant row based on category type
        function rebuildSizeCellForRow(row, idx, catType) {
            var sizeTd = row.querySelector('td:nth-child(2)');
            if (!sizeTd) return;

            var prevSelect = sizeTd.querySelector('select');
            var prevHidden = sizeTd.querySelector('input[type="hidden"]');
            var prevVal = prevSelect ? prevSelect.value : (prevHidden ? prevHidden.value : '');
            var prevText = prevSelect && prevSelect.selectedIndex >= 0 && prevSelect.options[prevSelect.selectedIndex] ? prevSelect.options[prevSelect.selectedIndex].textContent : '';
            var isLocked = prevSelect ? (prevSelect.disabled || prevSelect.dataset.locked === '1') : false;

            if (catType === 'socks') {
                sizeTd.innerHTML = buildOneSizeHtml('variants[' + idx + '][size_id]');
            } else {
                var opts = getSizeOptionsForCategory(catType);
                sizeTd.innerHTML = buildSelectHtml('variants[' + idx + '][size_id]', opts, 'Size', true);
                var newSelect = sizeTd.querySelector('select');
                if (newSelect && prevVal) {
                    var exists = false;
                    for (var i = 0; i < newSelect.options.length; i++) {
                        if (String(newSelect.options[i].value) === String(prevVal)) {
                            exists = true;
                            break;
                        }
                    }
                    if (!exists && prevVal !== 'ADD_NEW') {
                        var opt = document.createElement('option');
                        opt.value = prevVal;
                        opt.textContent = prevText || ('Size ' + prevVal);
                        newSelect.insertBefore(opt, newSelect.lastElementChild);
                    }
                    newSelect.value = prevVal;
                    if (isLocked) {
                        newSelect.disabled = true;
                        newSelect.dataset.locked = '1';
                        newSelect.style.background = 'rgba(255,255,255,0.06)';
                    }
                }
            }
        }

        function buildSelectHtml(name, options, addNewLabel, required) {
            var r = required ? 'required' : '';
            var html = '<select name="' + name + '" ' + r + ' class="form-control" style="width:100%; height:32px; font-size:0.82rem; padding:3px 5px; box-sizing:border-box;" onchange="handleVariantSelectChange(this)">';
            html += '<option value="" disabled selected>--</option>';
            options.forEach(function (o) { html += '<option value="' + o.id + '">' + o.label + '</option>'; });
            html += '<option value="ADD_NEW">+ ' + addNewLabel + '</option>';
            html += '</select>';
            var colorOnInput = (addNewLabel === 'Color') ? ' oninput="filterColorInput(this)"' : '';
            html += '<input type="text" name="' + name.replace('_id]', '_new]') + '" placeholder="New ' + addNewLabel + '" class="form-control add-new-input" style="display:none;margin-top:4px;width:100%;height:30px;font-size:0.8rem;padding:2px 5px;box-sizing:border-box;"' + colorOnInput + '>';
            return html;
        }

        function handleVariantSelectChange(sel) {
            var next = sel.nextElementSibling;
            if (!next) return;
            if (sel.value === 'ADD_NEW') { next.style.display = 'block'; next.required = true; }
            else { next.style.display = 'none'; next.required = false; next.value = ''; }
        }

        function showSelectedImageFilename(input, targetId) {
            var target = document.getElementById(targetId);
            var file = input.files && input.files.length ? input.files[0] : null;
            if (file && (!/\.(jpe?g|png)$/i.test(file.name)
                || (file.type && !['image/jpeg', 'image/png'].includes(file.type.toLowerCase())))) {
                input.value = '';
                if (target) target.textContent = 'No file selected';
                alert('Only JPG/JPEG and PNG images are allowed.');
                return false;
            }
            if (target) {
                target.textContent = file ? file.name : 'No file selected';
            }
            return true;
        }

        function addVariantRow(prefill) {
            variantRowCount++;
            var idx = variantRowCount;
            var p = prefill || {};

            var catType = currentCategoryType || 'all';
            var sizeOpts = getSizeOptionsForCategory(catType);
            var sizeHtml = (catType === 'socks')
                ? buildOneSizeHtml('variants[' + idx + '][size_id]')
                : buildSelectHtml('variants[' + idx + '][size_id]', sizeOpts, 'Size', true);
            var colorHtml = buildSelectHtml('variants[' + idx + '][color_id]', colorOptions, 'Color', true);
            var existingVariantImage = p.image ? String(p.image).split(/[\\/]/).pop() : '';

            var tr = document.createElement('tr');
            tr.id = 'vrow_' + idx;
            tr.style.borderBottom = '1px solid rgba(255,255,255,0.06)';
            tr.innerHTML =
                '<td style="padding:4px 4px;">' +
                '<input type="text" name="variants[' + idx + '][barcode]" required class="form-control variant-barcode" style="width:100%; height:32px; font-size:0.82rem; padding:3px 6px; box-sizing:border-box;" value="' + (p.barcode || '') + '" oninput="handleBarcodeChange(this,' + idx + ')" onblur="lookupVariantBarcode(this,' + idx + ')">' +
                '</td>' +
                '<td style="padding:4px 4px;">' + sizeHtml + '</td>' +
                '<td style="padding:4px 4px;">' + colorHtml + '</td>' +
                '<td style="padding:4px 4px;"><input type="number" name="variants[' + idx + '][quantity]" required min="0" class="form-control" style="width:100%; height:32px; font-size:0.82rem; padding:3px 6px; box-sizing:border-box;" value="' + (p.quantity || '') + '"></td>' +
                '<td style="padding:4px 4px;">' +
                '<input type="file" name="variant_image_files[' + idx + ']" accept=".jpg,.jpeg,.png,image/jpeg,image/png" class="form-control" style="width:100%; font-size:0.75rem; box-sizing:border-box;" onchange="showSelectedImageFilename(this, \'variant_image_filename_' + idx + '\')">' +
                '<small id="variant_image_filename_' + idx + '" style="display:block; margin-top:2px; font-size:0.68rem; overflow-wrap:anywhere;">' + (existingVariantImage ? 'Current: ' + escHtml(existingVariantImage) : 'No file selected') + '</small>' +
                '<input type="hidden" name="variants[' + idx + '][variant_image_url]" value="' + (p.image || '') + '">' +
                '</td>' +
                '<td style="padding:4px 2px; text-align:center; vertical-align:middle;">' +
                '<button type="button" onclick="removeVariantRow(' + idx + ')" title="Remove" style="background:transparent;border:none;color:#e74c3c;font-size:1.1em;cursor:pointer;padding:0;">✕</button>' +
                '</td>';

            document.getElementById('variantTableBody').appendChild(tr);

            var statusRow = document.createElement('tr');
            statusRow.id = 'vrow_validation_row_' + idx;
            statusRow.className = 'variant-barcode-status-row';
            statusRow.style.display = 'none';
            statusRow.innerHTML = '<td colspan="6"><div id="vrow_status_' + idx + '" class="variant-barcode-status"></div></td>';
            document.getElementById('variantTableBody').appendChild(statusRow);

            // Pre-select size/color if provided
            if (p.size_id) { var sSel = tr.querySelector('[name="variants[' + idx + '][size_id]"]'); if (sSel) sSel.value = p.size_id; }
            if (p.color_id) { var cSel = tr.querySelector('[name="variants[' + idx + '][color_id]"]'); if (cSel) cSel.value = p.color_id; }

            // Lock size/color selects if row is locked
            if (p.locked) {
                var selects = tr.querySelectorAll('select');
                selects.forEach(function (s) { s.disabled = true; });
                var inputs = tr.querySelectorAll('input:not([name*="quantity"]):not([name*="variant_image_url"])');
                inputs.forEach(function (i) { i.readOnly = true; });
            }
        }

        function removeVariantRow(idx) {
            var row = document.getElementById('vrow_' + idx);
            if (row) row.remove();
            var statusRow = document.getElementById('vrow_validation_row_' + idx);
            if (statusRow) statusRow.remove();
            unlockProductInfoIfClear(true);
        }

        function setVariantBarcodeStatus(idx, html, isExisting) {
            var statusEl = document.getElementById('vrow_status_' + idx);
            var statusRow = document.getElementById('vrow_validation_row_' + idx);
            if (!statusEl || !statusRow) return;

            statusEl.innerHTML = html;
            statusRow.style.display = html ? 'table-row' : 'none';
            statusRow.classList.toggle('is-existing', !!isExisting);
        }

        function resetVariantRowState(idx) {
            var row = document.getElementById('vrow_' + idx);
            if (!row) return;
            var input = row.querySelector('[name="variants[' + idx + '][barcode]"]');
            if (input) {
                input.dataset.lastFoundBarcode = '';
                input.style.background = '';
                input.style.borderColor = '';
            }
            var sSel = row.querySelector('[name="variants[' + idx + '][size_id]"]');
            var cSel = row.querySelector('[name="variants[' + idx + '][color_id]"]');
            if (sSel) {
                sSel.disabled = false;
                sSel.value = '';
            }
            if (cSel) {
                cSel.disabled = false;
                cSel.value = '';
            }
            var imgInput = row.querySelector('[name="variants[' + idx + '][variant_image_url]"]');
            if (imgInput && imgInput.dataset.autofilled === '1') {
                imgInput.value = '';
                imgInput.dataset.autofilled = '0';
            }
            setVariantBarcodeStatus(idx, '');
        }

        function clearBarcodeRow(idx) {
            var row = document.getElementById('vrow_' + idx);
            if (!row) return;
            var input = row.querySelector('[name="variants[' + idx + '][barcode]"]');
            if (input) {
                input.value = '';
                input.dataset.lastFoundBarcode = '';
                input.readOnly = false;
                input.style.background = '';
                input.style.borderColor = '';
                input.focus();
            }
            resetVariantRowState(idx);
            unlockProductInfoIfClear(!_productSelectedFromCatalog);
        }

        function handleBarcodeChange(input, idx) {
            var bc = input.value.trim();
            var lastFound = input.dataset.lastFoundBarcode || '';
            if (lastFound && bc !== lastFound) {
                resetVariantRowState(idx);
                if (!_productSelectedFromCatalog) _selectedProductId = null;
                unlockProductInfoIfClear(false); // restore snapshot, not wipe
            } else if (!bc) {
                resetVariantRowState(idx);
                if (!_productSelectedFromCatalog) _selectedProductId = null;
                unlockProductInfoIfClear(false); // restore snapshot, not wipe
            }
        }

        function openAddProductModal() {
            var modal = document.getElementById('inventoryAddProductModal');
            if (modal) {
                modal.style.display = 'flex';
                document.body.style.overflow = 'hidden';
                var tbody = document.getElementById('variantTableBody');
                if (tbody && tbody.children.length === 0) {
                    addVariantRow();
                }
                // Preload products list for dropdown
                loadProductsForDropdown();
            }
        }

        function lookupVariantBarcode(input, idx) {
            var bc = input.value.trim();
            if (!bc) {
                resetVariantRowState(idx);
                unlockProductInfoIfClear(false);
                return;
            }

            if (input.dataset.lastFoundBarcode && input.dataset.lastFoundBarcode === bc) {
                return;
            }

            setVariantBarcodeStatus(idx, '<span style="color:#b7791f;">Looking up barcode…</span>');

            fetch('check_barcode.php?barcode=' + encodeURIComponent(bc))
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res.found) {
                        var d = res.data;
                        var row = document.getElementById('vrow_' + idx);

                        input.dataset.lastFoundBarcode = bc;
                        input.readOnly = false; // Barcode stays editable so user can correct typos anytime
                        input.style.background = 'rgba(46, 204, 113, 0.08)';
                        input.style.borderColor = '#2ecc71';

                        // 1. Fill and lock product info FIRST before touching row selects
                        // (this ensures category change rebuilds size selects before setting variant size)
                        if (!productLocked) {
                            fillAndLockProductInfo(d);
                        }

                        // 2. Query and fill size & color for this found variant
                        var sSel = row ? row.querySelector('[name="variants[' + idx + '][size_id]"]') : null;
                        var cSel = row ? row.querySelector('[name="variants[' + idx + '][color_id]"]') : null;

                        if (sSel) {
                            if (d.Size_ID) {
                                var sFound = false;
                                for (var i = 0; i < sSel.options.length; i++) {
                                    if (String(sSel.options[i].value) === String(d.Size_ID)) {
                                        sFound = true;
                                        break;
                                    }
                                }
                                if (!sFound) {
                                    var opt = document.createElement('option');
                                    opt.value = d.Size_ID;
                                    opt.textContent = d.Size || ('Size ' + d.Size_ID);
                                    sSel.insertBefore(opt, sSel.lastElementChild);
                                }
                                sSel.value = d.Size_ID;
                            }
                            sSel.disabled = true;
                            sSel.dataset.locked = '1';
                            sSel.style.background = 'rgba(255,255,255,0.06)';
                        }

                        if (cSel) {
                            if (d.Color_ID) {
                                var cFound = false;
                                for (var j = 0; j < cSel.options.length; j++) {
                                    if (String(cSel.options[j].value) === String(d.Color_ID)) {
                                        cFound = true;
                                        break;
                                    }
                                }
                                if (!cFound) {
                                    var cOpt = document.createElement('option');
                                    cOpt.value = d.Color_ID;
                                    cOpt.textContent = d.Color_Name || ('Color ' + d.Color_ID);
                                    cSel.insertBefore(cOpt, cSel.lastElementChild);
                                }
                                cSel.value = d.Color_ID;
                            }
                            cSel.disabled = true;
                            cSel.dataset.locked = '1';
                            cSel.style.background = 'rgba(255,255,255,0.06)';
                        }

                        // Fill variant image
                        var imgInput = row ? row.querySelector('[name="variants[' + idx + '][variant_image_url]"]') : null;
                        if (imgInput && d.Image) {
                            imgInput.value = d.Image;
                            imgInput.dataset.autofilled = '1';
                        }

                        setVariantBarcodeStatus(idx,
                            '<span class="variant-barcode-status-message"><strong>Existing barcode</strong><span>Current stock: ' +
                            (d.Current_Stock !== undefined ? d.Current_Stock : 0) + '</span></span>' +
                            '<button type="button" onclick="clearBarcodeRow(' + idx + ')" class="vrow-change-btn" title="Clear or edit this barcode">Change barcode</button>',
                            true);
                    } else {
                        input.dataset.lastFoundBarcode = '';
                        input.style.background = '';
                        input.style.borderColor = '';
                        setVariantBarcodeStatus(idx, '<span style="color:#2563eb; font-weight:600;">New variant barcode</span>');

                        var row = document.getElementById('vrow_' + idx);
                        if (row) {
                            var sSel = row.querySelector('[name="variants[' + idx + '][size_id]"]');
                            var cSel = row.querySelector('[name="variants[' + idx + '][color_id]"]');
                            if (sSel) {
                                sSel.disabled = false;
                                sSel.dataset.locked = '0';
                                sSel.style.background = '';
                            }
                            if (cSel) {
                                cSel.disabled = false;
                                cSel.dataset.locked = '0';
                                cSel.style.background = '';
                            }
                        }

                        // Unlock and restore product fields if no other row has a found barcode
                        if (!_productSelectedFromCatalog) _selectedProductId = null;
                        unlockProductInfoIfClear(false);
                    }
                })
                .catch(function () { setVariantBarcodeStatus(idx, ''); });
        }

        function fillAndLockProductInfo(d) {
            // Save snapshot of current values BEFORE we fill (so user can restore on clear)
            if (!_preAutofillSnapshot && !productLocked) {
                _preAutofillSnapshot = {
                    product_name_search: (document.getElementById('f_product_name_search') || {}).value || '',
                    f_product_name: (document.getElementById('f_product_name') || {}).value || '',
                    f_brand: (document.getElementById('f_brand') || {}).value || '',
                    f_cost_price: (document.getElementById('f_cost_price') || {}).value || '',
                    f_selling_price: (document.getElementById('f_selling_price') || {}).value || '',
                    f_product_image_url: (document.getElementById('f_product_image_url') || {}).value || '',
                    category: (document.getElementById('inv_p_category') || {}).value || '',
                    supplier: (document.getElementById('inv_p_supplier') || {}).value || ''
                };
            }
            productLocked = true;
            if (d.Product_ID) {
                _selectedProductId = d.Product_ID;
                var hidProdId = document.getElementById('f_selected_product_id');
                if (hidProdId) hidProdId.value = d.Product_ID;
            }
            // Update the search input display and locked state
            var searchInput = document.getElementById('f_product_name_search');
            if (searchInput && d.Product_Name) {
                searchInput.value = d.Product_Name;
                searchInput.readOnly = true;
            }
            var hidProd = document.getElementById('f_product_name');
            if (hidProd && d.Product_Name) {
                hidProd.value = d.Product_Name;
            }
            var fields = {
                'f_product_name': d.Product_Name,
                'f_brand': d.Brand,
                'f_cost_price': d.Cost_Price,
                'f_selling_price': d.Selling_Price,
                'f_product_image_url': d.Image_Path || ''
            };
            Object.keys(fields).forEach(function (id) {
                var el = document.getElementById(id);
                if (el) {
                    el.value = fields[id] || '';
                    if (id === 'f_cost_price') {
                        // Existing barcode: cost stays editable so the new batch
                        // cost can be entered. The cost-must-not-exceed-selling
                        // rule is still enforced by the live warning, the submit
                        // check and the server-side validation.
                        el.readOnly = false;
                        el.style.background = '';
                    } else {
                        el.readOnly = true; el.style.background = 'rgba(255,255,255,0.05)';
                    }
                }
            });
            // Set category
            var catSel = document.getElementById('inv_p_category');
            if (catSel && d.Category_ID) {
                catSel.value = d.Category_ID;
                catSel.disabled = true;
                onAddCategoryChange(catSel);
            }
            // Set supplier if available — keep supplier editable even for existing products
            // because user may add the same variant from a different supplier
            var supSel = document.getElementById('inv_p_supplier');
            if (supSel && d.Supplier_ID) {
                supSel.value = d.Supplier_ID;
                // Do NOT disable: supSel.disabled = true;
            }

            var badge = document.getElementById('productLockBadge');
            if (badge) badge.style.display = 'inline-block';
            var badgeInline = document.getElementById('productLockBadgeInline');
            if (badgeInline) badgeInline.style.display = 'inline';
            var changeBtn = document.getElementById('btnChangeProduct');
            if (changeBtn) changeBtn.style.display = 'inline-flex';
            var statusBanner = document.getElementById('productStatusBanner');
            if (statusBanner) {
                statusBanner.className = 'product-status-banner existing';
                statusBanner.innerHTML = 'Existing Product: <strong>' + escHtml(d.Product_Name) + '</strong>';
            }
        }

        function unlockProductInfoIfClear(clearValues) {
            // Only unlock if no variant row has a found barcode
            var statuses = document.querySelectorAll('[id^="vrow_status_"]');
            var anyFound = false;
            statuses.forEach(function (s) {
                if (s.innerHTML.indexOf('Found') >= 0 || s.innerHTML.indexOf('Existing') >= 0) anyFound = true;
            });

            // Do not unlock if a found barcode remains or if product was selected from dropdown (unless clearValues is explicitly true)
            if (anyFound) return;
            if (_selectedProductId && !clearValues) return;

            if (productLocked) {
                productLocked = false;
                var snap = _preAutofillSnapshot; // restore from snapshot
                _preAutofillSnapshot = null;

                var searchInput = document.getElementById('f_product_name_search');
                if (searchInput) {
                    searchInput.readOnly = false;
                    if (snap) searchInput.value = snap.product_name_search;
                    else if (clearValues) searchInput.value = '';
                }
                _selectedProductId = null;
                document.getElementById('f_selected_product_id') && (document.getElementById('f_selected_product_id').value = '');

                var fieldMap = {
                    'f_product_name': 'f_product_name',
                    'f_brand': 'f_brand',
                    'f_cost_price': 'f_cost_price',
                    'f_selling_price': 'f_selling_price',
                    'f_product_image_url': 'f_product_image_url'
                };
                Object.keys(fieldMap).forEach(function (id) {
                    var el = document.getElementById(id);
                    if (el) {
                        el.readOnly = false;
                        el.style.background = '';
                        if (snap) el.value = snap[id] || '';
                        else if (clearValues) el.value = '';
                    }
                });

                var catSel = document.getElementById('inv_p_category');
                if (catSel) {
                    catSel.disabled = false;
                    if (snap) catSel.value = snap.category || '';
                    else if (clearValues) catSel.value = '';
                    onAddCategoryChange(catSel);
                }
                var supSel = document.getElementById('inv_p_supplier');
                if (supSel) {
                    supSel.disabled = false;
                    if (snap) supSel.value = snap.supplier || '';
                    else if (clearValues) supSel.value = '';
                }
                var badge = document.getElementById('productLockBadge');
                if (badge) badge.style.display = 'none';
                var badgeInline = document.getElementById('productLockBadgeInline');
                if (badgeInline) badgeInline.style.display = 'none';
                var changeBtn = document.getElementById('btnChangeProduct');
                if (changeBtn) changeBtn.style.display = 'none';

                var statusBanner = document.getElementById('productStatusBanner');
                if (statusBanner) {
                    statusBanner.className = 'product-status-banner new';
                    statusBanner.textContent = 'New Product Mode';
                }

                var priceMsg = document.getElementById('price_comparison_msg');
                if (priceMsg && !snap) priceMsg.innerHTML = '';
                else if (priceMsg) checkPriceComparison();
            }
        }

        function clearSelectedProduct() {
            _selectedProductId = null;
            _productSelectedFromCatalog = false;
            var searchInput = document.getElementById('f_product_name_search');
            if (searchInput) {
                searchInput.value = '';
                searchInput.readOnly = false;
                searchInput.focus();
            }
            var hidProd = document.getElementById('f_product_name');
            if (hidProd) hidProd.value = '';
            var hidProdId = document.getElementById('f_selected_product_id');
            if (hidProdId) hidProdId.value = '';

            var changeBtn = document.getElementById('btnChangeProduct');
            if (changeBtn) changeBtn.style.display = 'none';

            var statusBanner = document.getElementById('productStatusBanner');
            if (statusBanner) {
                statusBanner.className = 'product-status-banner new';
                statusBanner.textContent = 'New Product Mode';
            }

            unlockProductInfoIfClear(true);
        }
        window.clearSelectedProduct = clearSelectedProduct;

        function closeAddProductModal() {
            var modal = document.getElementById('inventoryAddProductModal');
            var form = document.getElementById('addProductForm');
            var tbody = document.getElementById('variantTableBody');

            if (form) form.reset();
            if (tbody) tbody.innerHTML = '';

            variantRowCount = 0; productLocked = false;
            currentCategoryType = 'all';
            _preAutofillSnapshot = null;
            _selectedProductId = null;
            _productSelectedFromCatalog = false;

            // Reset searchable dropdown
            var searchInp = document.getElementById('f_product_name_search');
            if (searchInp) { searchInp.value = ''; searchInp.readOnly = false; }
            var hidProd = document.getElementById('f_product_name');
            if (hidProd) hidProd.value = '';
            var hidProdId = document.getElementById('f_selected_product_id');
            if (hidProdId) hidProdId.value = '';
            closeProductDropdown();
            var badgeInline = document.getElementById('productLockBadgeInline');
            if (badgeInline) badgeInline.style.display = 'none';
            var changeBtn = document.getElementById('btnChangeProduct');
            if (changeBtn) changeBtn.style.display = 'none';
            var statusBanner = document.getElementById('productStatusBanner');
            if (statusBanner) {
                statusBanner.className = 'product-status-banner new';
                statusBanner.innerHTML = '<i class="fas fa-magic"></i> New Product Mode';
            }

            ['f_brand', 'f_cost_price', 'f_selling_price', 'f_product_image_url'].forEach(function (id) {
                var el = document.getElementById(id);
                if (el) { el.readOnly = false; el.style.background = ''; el.value = ''; }
            });

            var catSel = document.getElementById('inv_p_category');
            if (catSel) { catSel.disabled = false; catSel.value = ''; }

            var supSel = document.getElementById('inv_p_supplier');
            if (supSel) supSel.disabled = false;

            var badge = document.getElementById('productLockBadge');
            if (badge) badge.style.display = 'none';

            var newCatInput = document.getElementById('new_category_input');
            if (newCatInput) {
                newCatInput.style.display = 'none';
                newCatInput.required = false;
                newCatInput.value = '';
            }

            var newSupGroup = document.getElementById('new_supplier_group');
            if (newSupGroup) newSupGroup.style.display = 'none';
            var newSupName = document.getElementById('new_supplier_name');
            if (newSupName) { newSupName.required = false; newSupName.value = ''; }
            var newSupContact = document.getElementById('new_supplier_contact');
            if (newSupContact) newSupContact.value = '';
            var newSupEmail = document.getElementById('new_supplier_email');
            if (newSupEmail) newSupEmail.value = '';
            var newSupAddress = document.getElementById('new_supplier_address');
            if (newSupAddress) newSupAddress.value = '';
            resetInventorySupplierValidation();

            if (modal) modal.style.display = 'none';
            document.body.style.overflow = '';
        }

        window.openAddProductModal = openAddProductModal;
        window.closeAddProductModal = closeAddProductModal;
        window.addVariantRow = addVariantRow;
        window.removeVariantRow = removeVariantRow;

        function checkNewOption(selectElem, inputId) {
            var inputElem = document.getElementById(inputId);
            if (selectElem.value === 'ADD_NEW') { inputElem.style.display = 'block'; inputElem.required = true; }
            else { inputElem.style.display = 'none'; inputElem.required = false; inputElem.value = ''; }
        }

        function checkNewSupplierOption(selectElem, groupId) {
            var groupElem = document.getElementById(groupId);
            var nameInput = document.getElementById('new_supplier_name');
            var contactInput = document.getElementById('new_supplier_contact');
            var emailInput = document.getElementById('new_supplier_email');
            var addressInput = document.getElementById('new_supplier_address');
            if (selectElem.value === 'ADD_NEW') {
                if (groupElem) groupElem.style.display = 'block';
                if (nameInput) { nameInput.required = true; nameInput.focus(); }
                if (contactInput) { contactInput.required = true; }
                if (emailInput) { emailInput.required = true; }
                if (addressInput) { addressInput.required = true; }
            } else {
                if (groupElem) groupElem.style.display = 'none';
                [nameInput, contactInput, emailInput, addressInput].forEach(function (el) {
                    if (el) { el.required = false; el.value = ''; }
                });
                resetInventorySupplierValidation();
            }
        }

        function isFreebieCategorySelected() {
            var catSel = document.getElementById('inv_p_category');
            if (!catSel) return false;
            if (catSel.value === 'ADD_NEW') {
                var newCat = (document.getElementById('new_category_input') ? document.getElementById('new_category_input').value : '').toLowerCase();
                return newCat.indexOf('freebie') !== -1;
            }
            var selectedOpt = catSel.options[catSel.selectedIndex];
            var catName = selectedOpt ? (selectedOpt.text || selectedOpt.getAttribute('data-name') || '').toLowerCase() : '';
            return catName.indexOf('freebie') !== -1;
        }

        function checkPriceComparison() {
            var costInput = document.getElementById('f_cost_price');
            var sellingInput = document.getElementById('f_selling_price');
            var msg = document.getElementById('price_comparison_msg');
            if (!msg || !costInput || !sellingInput) return;

            var cost = parseFloat(costInput.value) || 0;
            var selling = parseFloat(sellingInput.value) || 0;
            var isFreebie = isFreebieCategorySelected();

            if (costInput.value !== '' && sellingInput.value !== '') {
                if (isFreebie) {
                    msg.innerHTML = '<span style="color:#2ecc71; font-weight:600;">✔ Freebie / Promo Item (Selling: ₱' + selling.toFixed(2) + ')</span>';
                    sellingInput.style.borderColor = '#2ecc71';
                } else if (selling <= cost) {
                    msg.innerHTML = '<span style="color:#e74c3c; font-weight:600;">⚠️ Selling price should be greater than cost price!</span>';
                    sellingInput.style.borderColor = '#e74c3c';
                } else {
                    var profit = selling - cost;
                    var margin = cost > 0 ? ((profit / cost) * 100).toFixed(1) : '100';
                    msg.innerHTML = '<span style="color:#2ecc71; font-weight:600;">✔ Margin: ₱' + profit.toFixed(2) + ' (' + margin + '%)</span>';
                    sellingInput.style.borderColor = '#2ecc71';
                }
            } else {
                msg.innerHTML = '';
                sellingInput.style.borderColor = '';
            }
        }
        window.checkPriceComparison = checkPriceComparison;

        var inventorySupplierValidation = {
            name: { state: 'idle', value: '', request: 0, timer: null },
            email: { state: 'idle', value: '', request: 0, timer: null }
        };

        function resetInventorySupplierValidation() {
            ['name', 'email'].forEach(function (field) {
                var stateData = inventorySupplierValidation[field];
                clearTimeout(stateData.timer);
                stateData.request++;
                stateData.value = '';
                setInventorySupplierValidation(field, 'idle', '');
            });
            var contactError = document.getElementById('contact_live_error');
            var contactInput = document.getElementById('new_supplier_contact');
            if (contactError) {
                contactError.textContent = '';
                contactError.style.display = 'none';
            }
            if (contactInput) contactInput.style.borderColor = '';
        }

        function setInventorySupplierValidation(field, state, message) {
            var errorId = field === 'name' ? 'supplier_name_live_error' : 'email_live_error';
            var inputId = field === 'name' ? 'new_supplier_name' : 'new_supplier_email';
            var err = document.getElementById(errorId);
            var input = document.getElementById(inputId);
            var stateData = inventorySupplierValidation[field];
            stateData.state = state;

            if (err) {
                err.textContent = message || '';
                err.style.display = message ? 'block' : 'none';
                err.style.color = state === 'valid' ? '#2ecc71' : (state === 'pending' ? '#e8a03a' : '#e74c3c');
            }
            if (input) {
                input.style.borderColor = state === 'valid' ? '#2ecc71' : (state === 'invalid' ? '#e74c3c' : '');
            }
        }

        function checkInventorySupplierUnique(field, input, immediate) {
            var stateData = inventorySupplierValidation[field];
            var value = input.value.trim();
            clearTimeout(stateData.timer);
            stateData.value = value;

            if (!value) {
                setInventorySupplierValidation(field, 'idle', '');
                return;
            }
            if (field === 'email' && (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value) || !/@(gmail|yahoo)\.com$/i.test(value))) {
                setInventorySupplierValidation(field, 'invalid', 'Enter a valid @gmail.com or @yahoo.com email address.');
                return;
            }

            var requestId = ++stateData.request;
            setInventorySupplierValidation(field, 'pending', 'Checking availability...');
            var runCheck = function () {
                var params = new URLSearchParams({
                    ajax: 'check_supplier_field',
                    field: field,
                    value: value
                });
                fetch('inventory.php?' + params.toString(), {
                    credentials: 'same-origin',
                    cache: 'no-store'
                }).then(function (response) {
                    if (!response.ok) throw new Error('Supplier uniqueness request failed.');
                    return response.json();
                }).then(function (result) {
                    if (requestId !== stateData.request || input.value.trim() !== value) return;
                    if (!result || typeof result.available !== 'boolean') {
                        throw new Error((result && result.message) || 'Supplier uniqueness response was invalid.');
                    }
                    setInventorySupplierValidation(
                        field,
                        result.available ? 'valid' : 'invalid',
                        result.available
                            ? (field === 'name' ? 'Supplier name is available.' : 'Email is available.')
                            : (field === 'name' ? 'Supplier name already exists.' : 'Email is already in use.')
                    );
                }).catch(function (error) {
                    if (requestId !== stateData.request) return;
                    console.error('Supplier uniqueness check failed:', error);
                    setInventorySupplierValidation(field, 'invalid', 'Could not verify uniqueness. Please try again.');
                });
            };

            if (immediate) runCheck();
            else stateData.timer = setTimeout(runCheck, 350);
        }

        function liveValidateSupplierName(input, immediate) {
            checkInventorySupplierUnique('name', input, !!immediate);
        }

        function liveValidateSupplierContact(input) {
            var err = document.getElementById('contact_live_error');
            var val = input.value.trim();
            if (!val) {
                err.style.display = 'none';
                input.style.borderColor = '';
                return;
            }
            if (!/^\d+$/.test(val)) {
                err.textContent = '⚠ Must contain numbers only.';
                err.style.display = 'block';
                input.style.borderColor = '#e74c3c';
            } else if (val.length > 0 && !val.startsWith('639')) {
                err.textContent = '⚠ Must start with 639.';
                err.style.display = 'block';
                input.style.borderColor = '#e74c3c';
            } else if (val.length < 12) {
                err.textContent = '⚠ Must be exactly 12 digits (' + val.length + '/12).';
                err.style.display = 'block';
                input.style.borderColor = '#e8a03a';
            } else if (/^639\d{9}$/.test(val)) {
                err.textContent = '✔ Valid contact number.';
                err.style.color = '#2ecc71';
                err.style.display = 'block';
                input.style.borderColor = '#2ecc71';
                return;
            }
            err.style.color = '#e74c3c';
        }
        window.liveValidateSupplierContact = liveValidateSupplierContact;

        function liveValidateSupplierEmail(input, immediate) {
            checkInventorySupplierUnique('email', input, !!immediate);
        }
        window.liveValidateSupplierEmail = liveValidateSupplierEmail;

        function isValidColorName(name) {
            var n = (name || '').trim();
            if (!n) return false;
            if (!/^[A-Za-z]/.test(n)) return false;
            return (/^[A-Za-z][A-Za-z\s'\-\(\)\.]*$/.test(n));
        }

        function filterColorInput(inp) {
            inp.value = inp.value.replace(/[^A-Za-z\s'\-\(\)\.]/g, '');
        }

        function validateInventoryProductAdd() {
            var form = document.getElementById('addProductForm');
            var supSel = document.getElementById('inv_p_supplier');

            // Only require manual selection if not already auto-locked
            if (!supSel || (!supSel.value && !productLocked)) {
                alert('Please select or add a supplier.');
                if (supSel) supSel.focus();
                return false;
            }
            if (supSel && supSel.value === 'ADD_NEW') {
                var newSupName = document.getElementById('new_supplier_name');
                if (!newSupName || !newSupName.value.trim()) {
                    alert('Please enter a name for the new supplier.');
                    if (newSupName) newSupName.focus();
                    return false;
                }
                var newSupContact = document.getElementById('new_supplier_contact');
                var contactVal = newSupContact ? newSupContact.value.trim() : '';
                if (!contactVal) {
                    alert('Please enter a contact number for the new supplier.');
                    if (newSupContact) newSupContact.focus();
                    return false;
                }
                if (!/^639\d{9}$/.test(contactVal)) {
                    alert('Contact number must start with 639 and be exactly 12 digits (e.g. 639XXXXXXXXX).');
                    if (newSupContact) newSupContact.focus();
                    return false;
                }
                var supplierNameState = inventorySupplierValidation.name;
                if (supplierNameState.state !== 'valid' || supplierNameState.value !== newSupName.value.trim()) {
                    liveValidateSupplierName(newSupName, true);
                    alert(supplierNameState.state === 'invalid' && supplierNameState.value === newSupName.value.trim()
                        ? 'Supplier name already exists.'
                        : 'Please wait for the supplier name uniqueness check to finish, then submit again.');
                    newSupName.focus();
                    return false;
                }
                var newSupEmail = document.getElementById('new_supplier_email');
                var emailVal = newSupEmail ? newSupEmail.value.trim() : '';
                if (!emailVal) {
                    alert('Please enter an email address for the new supplier.');
                    if (newSupEmail) newSupEmail.focus();
                    return false;
                }
                if (!/@(gmail|yahoo)\.com$/i.test(emailVal)) {
                    alert('Supplier email must be a valid @gmail.com or @yahoo.com address.');
                    if (newSupEmail) newSupEmail.focus();
                    return false;
                }
                if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(emailVal)) {
                    alert('Please enter a valid supplier email address.');
                    if (newSupEmail) newSupEmail.focus();
                    return false;
                }
                var supplierEmailState = inventorySupplierValidation.email;
                if (supplierEmailState.state !== 'valid' || supplierEmailState.value !== emailVal) {
                    liveValidateSupplierEmail(newSupEmail, true);
                    alert(supplierEmailState.state === 'invalid' && supplierEmailState.value === emailVal
                        ? 'Supplier email is already in use or invalid.'
                        : 'Please wait for the supplier email uniqueness check to finish, then submit again.');
                    newSupEmail.focus();
                    return false;
                }
            }

            var costInput = document.getElementById('f_cost_price');
            var sellingInput = document.getElementById('f_selling_price');
            var cost = parseFloat(costInput ? costInput.value : 0) || 0;
            var selling = parseFloat(sellingInput ? sellingInput.value : 0) || 0;
            var isFreebie = isFreebieCategorySelected();

            var costIsEditable = costInput && !costInput.readOnly;
            if (cost <= 0 && (!productLocked || costIsEditable)) {
                alert('Please enter a valid cost price greater than 0.');
                if (costInput) costInput.focus();
                return false;
            }

            if (selling < 0 && !productLocked) {
                alert('Please enter a valid selling price.');
                if (sellingInput) sellingInput.focus();
                return false;
            }

            if (!isFreebie && selling <= cost) {
                alert('Selling price (₱' + selling.toFixed(2) + ') should be greater than cost price (₱' + cost.toFixed(2) + ').');
                if (sellingInput) sellingInput.focus();
                return false;
            }

            var tbody = document.getElementById('variantTableBody');
            if (!tbody || tbody.rows.length === 0) {
                alert('Please add at least one variant row.');
                return false;
            }

            // Validate new color names (letters only, no random numbers)
            for (var ri = 0; ri < tbody.rows.length; ri++) {
                var row = tbody.rows[ri];
                var cSel = row.querySelector('select[name*="[color_id]"]');
                if (cSel && cSel.value === 'ADD_NEW') {
                    var cNew = row.querySelector('input[name*="[color_new]"]');
                    if (!cNew || !isValidColorName(cNew.value)) {
                        alert('Color name must be letters only (no numbers or special characters). Please enter a valid new color name.');
                        if (cNew) { cNew.focus(); cNew.style.borderColor = '#e74c3c'; }
                        return false;
                    }
                }
            }

            // Re-enable all disabled inputs/selects so the browser transmits their values in $_POST
            if (form) {
                var disabledEls = form.querySelectorAll(':disabled');
                disabledEls.forEach(function (el) {
                    el.disabled = false;
                });
            }

            return true;
        }

        // ── Generic Confirm-Before-Save Modal ─────────────────────────
        var _invGenOnYes = null;

        function openInvGenericConfirm(title, bodyHtml, onYes) {
            var titleEl = document.getElementById('invGenTitle');
            var bodyEl = document.getElementById('invGenBody');
            var yesEl = document.getElementById('invGenYes');
            var noEl = document.getElementById('invGenNo');
            if (titleEl) titleEl.textContent = title;
            if (bodyEl) bodyEl.innerHTML = bodyHtml;
            if (yesEl) {
                yesEl.disabled = false;
                yesEl.innerHTML = 'Yes';
            }
            if (noEl) noEl.disabled = false;
            _invGenOnYes = onYes;
            document.getElementById('invGenericConfirmModal').style.display = 'block';
            document.body.style.overflow = 'hidden';
        }

        function closeInvGenericConfirm() {
            document.getElementById('invGenericConfirmModal').style.display = 'none';
            document.body.style.overflow = '';
        }

        function confirmInvGenericYes() {
            if (!_invGenOnYes) return;
            var yesEl = document.getElementById('invGenYes');
            var noEl = document.getElementById('invGenNo');
            yesEl.disabled = true;
            yesEl.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving...';
            if (noEl) noEl.disabled = true;
            var cb = _invGenOnYes;
            _invGenOnYes = null;
            cb();
        }

        function selDisplayText(selId, newId) {
            var sel = document.getElementById(selId);
            if (!sel) return '';
            if (sel.value === 'ADD_NEW') {
                var n = document.getElementById(newId);
                return n && n.value ? n.value.trim() : '(New option not named)';
            }
            if (sel.selectedIndex > 0) return (sel.options[sel.selectedIndex].text || '').trim();
            return '';
        }

        function buildAddProductSummary() {
            var rows = [];
            var esc = function (s) { return String(s || '').replace(/[&<>"']/g, function (m) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]; }); };

            var name = document.getElementById('f_product_name');
            var search = document.getElementById('f_product_name_search');
            rows.push(['Product Name', esc((name && name.value) ? name.value : (search ? search.value : ''))]);
            rows.push(['Brand', esc((document.getElementById('f_brand') || {}).value)]);

            var catSel = document.getElementById('inv_p_category');
            var catName = catSel ? (catSel.value === 'ADD_NEW' ? ((document.getElementById('new_category_input') || {}).value || '') : (catSel.selectedIndex > 0 ? catSel.options[catSel.selectedIndex].text : '')) : '';
            rows.push(['Category', esc(catName)]);

            var supSel = document.getElementById('inv_p_supplier');
            var supName = supSel ? (supSel.value === 'ADD_NEW' ? ((document.getElementById('new_supplier_name') || {}).value || '') : (supSel.selectedIndex > 0 ? supSel.options[supSel.selectedIndex].text : '')) : '';
            rows.push(['Supplier', esc(supName)]);

            var cost = (document.getElementById('f_cost_price') || {}).value;
            var sell = (document.getElementById('f_selling_price') || {}).value;
            rows.push(['Cost Price', cost ? '₱' + parseFloat(cost).toFixed(2) : '—']);
            rows.push(['Selling Price', sell ? '₱' + parseFloat(sell).toFixed(2) : '—']);

            var tbody = document.getElementById('variantTableBody');
            var count = tbody ? tbody.rows.length : 0;
            var totalQty = 0;
            if (tbody) {
                tbody.querySelectorAll('input[name*="[quantity]"]').forEach(function (i) {
                    totalQty += (parseInt(i.value, 10) || 0);
                });
            }
            rows.push(['Variants', count + ' variant(s)']);
            rows.push(['Total Stock Qty', totalQty + ' pc(s)']);

            var html = '';
            rows.forEach(function (r) {
                html += '<div style="display:flex; gap:12px; padding:5px 0; border-bottom:1px solid rgba(255,255,255,0.05);"><span style="flex:0 0 130px; font-size:0.75rem; color:var(--text-secondary); font-weight:600; text-transform:uppercase; letter-spacing:0.04em; padding-top:2px;">' + r[0] + '</span><span style="flex:1; font-weight:500; word-break:break-word;">' + (r[1] || '—') + '</span></div>';
            });
            return html;
        }

        function buildAdjustSummary() {
            var rows = [];
            var esc = function (s) { return String(s || '').replace(/[&<>"']/g, function (m) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[m]; }); };

            rows.push(['Product Name', esc((document.getElementById('edit_product_name') || {}).value)]);
            rows.push(['Category', esc(selDisplayText('edit_category_id', 'edit_new_category_input'))]);
            rows.push(['Supplier', esc(selDisplayText('edit_supplier_id', null))]);
            rows.push(['Size', esc(selDisplayText('edit_size_id', 'edit_new_size_input'))]);
            rows.push(['Color', esc(selDisplayText('edit_color_id', 'edit_new_color_input'))]);
            rows.push(['SKU', esc((document.getElementById('sku_display') || {}).value)]);
            rows.push(['Barcode', esc((document.getElementById('barcode_display') || {}).value)]);

            var html = '';
            rows.forEach(function (r) {
                if (!r[1]) return;
                html += '<div style="display:flex; gap:12px; padding:5px 0; border-bottom:1px solid rgba(255,255,255,0.05);"><span style="flex:0 0 110px; font-size:0.75rem; color:var(--text-secondary); font-weight:600; text-transform:uppercase; letter-spacing:0.04em; padding-top:2px;">' + r[0] + '</span><span style="flex:1; font-weight:500; word-break:break-word;">' + r[1] + '</span></div>';
            });
            return html;
        }

        async function handleInventoryAddSubmit(e) {
            e.preventDefault();
            if (!_selectedProductId) {
                try {
                    await matchExistingProductFromForm();
                } catch (error) {
                    alert(error.message || 'Unable to check for an existing product. Please try again.');
                    return false;
                }
            }
            if (!validateInventoryProductAdd()) return false;
            openInvGenericConfirm('Add Product & Stock Intake', buildAddProductSummary(), function () {
                var form = document.getElementById('addProductForm');
                if (form) form.submit();
            });
            return false;
        }

        function handleAdjustSave(e) {
            e.preventDefault();
            var form = e.target;
            if (!validateAdjustForm(form)) return false;
            openInvGenericConfirm('Save Changes', buildAdjustSummary(), function () {
                if (form) form.submit();
            });
            return false;
        }

    </script>


    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const addBtn = document.getElementById('addProductStockButton');
            if (addBtn) {
                addBtn.addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    openAddProductModal();
                });
            }

            const searchInput = document.getElementById('searchInput');
            if (searchInput) {
                // Focus at the end if it has a value 
                if (searchInput.value.length > 0) {
                    let val = searchInput.value;
                    searchInput.value = '';
                    searchInput.value = val;
                }

                // If page loaded with a search term, run live filter immediately
                if (searchInput.value.trim().length > 0) {
                    filterInventoryTableLive(searchInput.value);
                }

                let timer;
                searchInput.addEventListener('input', function () {
                    clearTimeout(timer);
                    timer = setTimeout(() => {
                        filterInventoryTableLive(this.value);
                    }, 300);
                });
            }

            const promoSearchInput = document.getElementById('promoSearchInput');
            if (promoSearchInput) {
                let timer;
                if (promoSearchInput.value.length > 0) {
                    promoSearchInput.focus();
                    let val = promoSearchInput.value;
                    promoSearchInput.value = '';
                    promoSearchInput.value = val;
                }

                promoSearchInput.addEventListener('input', function () {
                    clearTimeout(timer);
                    timer = setTimeout(() => {
                        this.form.submit();
                    }, 400);
                });
            }
        });

        // ── LIVE INVENTORY TABLE SEARCH ─────────────────────────────
        function filterInventoryTableLive(query) {
            var filter = (query || '').toLowerCase().trim();
            var clearBtn = document.getElementById('clearSearchBtn');
            if (clearBtn) {
                clearBtn.style.display = filter ? 'block' : 'none';
            }

            var table = document.getElementById('mainInventoryTable');
            if (!table) return;

            var tbody = table.querySelector('tbody');
            if (!tbody) return;

            var rows = Array.from(tbody.querySelectorAll('tr')).filter(function (r) {
                return !r.classList.contains('no-live-match-row');
            });
            var visibleCount = 0;

            rows.forEach(function (row) {
                var text = row.innerText.toLowerCase();
                if (!filter || text.indexOf(filter) !== -1) {
                    row.style.display = '';
                    visibleCount++;
                } else {
                    row.style.display = 'none';
                }
            });

            var existingNoMatch = tbody.querySelector('.no-live-match-row');
            if (visibleCount === 0 && rows.length > 0) {
                if (!existingNoMatch) {
                    var tr = document.createElement('tr');
                    tr.className = 'no-live-match-row';
                    var colCount = table.querySelectorAll('thead th').length || 10;
                    tr.innerHTML = '<td colspan="' + colCount + '" style="text-align:center; padding:30px; color:var(--text-secondary);"><i class="fas fa-search" style="font-size:1.5rem; display:block; margin-bottom:8px; opacity:0.4;"></i>No products or variants matching "<strong>' + filter.replace(/</g, '&lt;').replace(/>/g, '&gt;') + '</strong>"</td>';
                    tbody.appendChild(tr);
                } else {
                    existingNoMatch.style.display = '';
                    existingNoMatch.querySelector('strong').innerText = filter;
                }
            } else if (existingNoMatch) {
                existingNoMatch.style.display = 'none';
            }
        }
        window.filterInventoryTableLive = filterInventoryTableLive;

        function clearLiveSearch() {
            var searchInput = document.getElementById('searchInput');
            if (searchInput) {
                searchInput.value = '';
                filterInventoryTableLive('');
                searchInput.focus();
            }
        }
        window.clearLiveSearch = clearLiveSearch;

        // ── TABLE COLUMN SORTING ────────────────────────────────────
        var currentSortCol = -1;
        var currentSortAsc = true;

        function sortInventoryTable(colIdx, type) {
            var table = document.getElementById('mainInventoryTable');
            if (!table) return;
            var tbody = table.querySelector('tbody');
            if (!tbody) return;

            var rows = Array.from(tbody.querySelectorAll('tr')).filter(function (r) {
                return !r.classList.contains('no-live-match-row');
            });
            if (rows.length === 0) return;

            if (currentSortCol === colIdx) {
                currentSortAsc = !currentSortAsc;
            } else {
                currentSortCol = colIdx;
                currentSortAsc = true;
            }

            // Reset all sort icons
            table.querySelectorAll('.sort-icon').forEach(function (icon) {
                icon.className = 'fas fa-sort sort-icon';
                icon.style.opacity = '0.35';
                icon.style.color = '';
            });

            // Update active header sort icon
            var headers = table.querySelectorAll('thead th');
            if (headers[colIdx]) {
                var activeIcon = headers[colIdx].querySelector('.sort-icon');
                if (activeIcon) {
                    activeIcon.className = currentSortAsc ? 'fas fa-sort-up sort-icon' : 'fas fa-sort-down sort-icon';
                    activeIcon.style.opacity = '1';
                    activeIcon.style.color = 'var(--accent-primary, #c11b17)';
                }
            }

            rows.sort(function (a, b) {
                var cellA = a.children[colIdx] ? a.children[colIdx].innerText.trim() : '';
                var cellB = b.children[colIdx] ? b.children[colIdx].innerText.trim() : '';

                if (type === 'number') {
                    var numA = parseFloat(cellA.replace(/[^0-9.-]+/g, '')) || 0;
                    var numB = parseFloat(cellB.replace(/[^0-9.-]+/g, '')) || 0;
                    return currentSortAsc ? numA - numB : numB - numA;
                } else if (type === 'date') {
                    var dateA = new Date(cellA).getTime() || 0;
                    var dateB = new Date(cellB).getTime() || 0;
                    return currentSortAsc ? dateA - dateB : dateB - dateA;
                } else {
                    return currentSortAsc ? cellA.localeCompare(cellB) : cellB.localeCompare(cellA);
                }
            });

            rows.forEach(function (row) {
                tbody.appendChild(row);
            });
        }
        window.sortInventoryTable = sortInventoryTable;
    </script>

    <!-- Auto-refresh Inventory Stock via AJAX Polling -->
    <script>
        (function initInventoryAutoRefresh() {
            if (typeof window.location.search === 'string' && window.location.search.includes('filter=promos')) return;

            function fetchStockLevels() {
                // Don't auto-refresh if a modal is currently open over it
                if (document.querySelector('.modal[style*="display: block"]')) return;

                fetch('ajax_get_stock_levels.php')
                    .then(res => res.json())
                    .then(data => {
                        if (data.success && data.variants) {
                            // Update stock values seamlessly
                            document.querySelectorAll('.dynamic-stock-qty').forEach(el => {
                                const vId = el.getAttribute('data-variant-id');
                                if (vId && data.variants[vId] !== undefined) {
                                    el.innerText = data.variants[vId];
                                }
                            });

                            // Update badges seamlessly
                            document.querySelectorAll('.dynamic-stock-badge').forEach(el => {
                                const vId = el.getAttribute('data-variant-id');
                                if (vId && data.variants[vId] !== undefined) {
                                    const stock = parseInt(data.variants[vId], 10);
                                    if (stock === 0) {
                                        el.innerHTML = '<span class="stock-badge stock-out">Out</span>';
                                    } else if (stock <= 2 && stock !== 0) {
                                        el.innerHTML = '<span class="stock-badge stock-low">Low</span>';
                                    } else {
                                        el.innerHTML = '<span class="stock-badge stock-good">Good</span>';
                                    }
                                }
                            });
                        }
                    })
                    .catch(err => console.error('Inventory stock refresh failed:', err));
            }

            // Poll every 10 seconds silently
            setInterval(fetchStockLevels, 10000);
        })();

        function checkEditNewOption(selectElem, targetId) {
            var targetElem = document.getElementById(targetId);
            if (!targetElem) return;
            if (selectElem.value === 'ADD_NEW') {
                targetElem.style.display = 'block';
                var firstInput = targetElem.tagName === 'INPUT' ? targetElem : targetElem.querySelector('input');
                if (firstInput) {
                    firstInput.focus();
                }
            } else {
                targetElem.style.display = 'none';
                var inputs = targetElem.querySelectorAll ? targetElem.querySelectorAll('input') : [targetElem];
                inputs.forEach(function (inp) {
                    inp.value = '';
                });
            }
        }
        window.checkEditNewOption = checkEditNewOption;
    </script>

    <script>
        (function initInventoryImageFilenameLabels() {
            function filenameFromPath(path) {
                if (!path || /placeholder|no\+img|load\.\.\./i.test(path)) return '';
                try {
                    return decodeURIComponent(new URL(path, window.location.href).pathname.split('/').pop() || '');
                } catch (error) {
                    return String(path).split(/[\\/]/).pop();
                }
            }

            function watchEditPreview(imageId, labelId) {
                const image = document.getElementById(imageId);
                const label = document.getElementById(labelId);
                if (!image || !label) return;
                const update = function () {
                    const filename = filenameFromPath(image.getAttribute('src') || '');
                    label.textContent = filename ? 'Current: ' + filename : 'No existing photo';
                };
                update();
                new MutationObserver(update).observe(image, { attributes: true, attributeFilter: ['src'] });
            }

            watchEditPreview('adj_product_image', 'edit_product_image_filename');
            watchEditPreview('adj_variant_image', 'edit_variant_image_filename');

            const gallery = document.getElementById('existing_gallery_container');
            if (gallery) {
                const addGalleryFilenames = function () {
                    gallery.querySelectorAll('.existing-gallery-item').forEach(item => {
                        const image = item.querySelector('img');
                        if (!image || item.querySelector('.existing-image-filename')) return;
                        const filename = filenameFromPath(image.getAttribute('src') || '');
                        if (!filename) return;
                        item.style.height = 'auto';
                        item.style.overflow = 'visible';
                        image.style.width = '80px';
                        image.style.height = '80px';
                        const label = document.createElement('small');
                        label.className = 'existing-image-filename';
                        label.textContent = filename;
                        label.style.cssText = 'display:block; width:80px; margin-top:3px; font-size:0.68rem; line-height:1.2; overflow-wrap:anywhere; color:var(--text-secondary);';
                        item.appendChild(label);
                    });
                };
                addGalleryFilenames();
                new MutationObserver(addGalleryFilenames).observe(gallery, { childList: true });
            }

            document.addEventListener('change', function (event) {
                const input = event.target;
                if (!(input instanceof HTMLInputElement) || input.type !== 'file') return;
                const additionalRow = input.closest('#additional_urls_container .additional-url-row');
                if (!additionalRow) return;
                let label = additionalRow.querySelector('.selected-image-filename');
                if (!label) {
                    label = document.createElement('small');
                    label.className = 'selected-image-filename';
                    label.style.cssText = 'display:block; flex:1 0 100%; font-size:0.68rem; line-height:1.2; overflow-wrap:anywhere; color:var(--text-secondary);';
                    additionalRow.appendChild(label);
                }
                label.textContent = input.files && input.files.length ? input.files[0].name : 'No file selected';
            });

            const damagedSupplier = document.getElementById('damaged_supplier_id');
            if (damagedSupplier) {
                const removeSupplierPlaceholder = function () {
                    let removedSelectedOption = false;
                    Array.from(damagedSupplier.options).forEach(option => {
                        // Never remove the disabled "--Select a Supplier--" placeholder entry.
                        if (option.disabled) return;
                        if (option.value === '' || /^--\s*select supplier\s*--$/i.test(option.textContent.trim())) {
                            removedSelectedOption = removedSelectedOption || option.selected;
                            option.remove();
                        }
                    });
                    if (removedSelectedOption) damagedSupplier.selectedIndex = -1;
                };
                removeSupplierPlaceholder();
                new MutationObserver(removeSupplierPlaceholder).observe(damagedSupplier, { childList: true });
            }

            const clearStockAdjustmentSupplier = function () {
                const supplierSelect = document.getElementById('damaged_supplier_id');
                const currentStock = document.getElementById('damaged_current_stock');
                const quantity = document.getElementById('damaged_quantity');
                if (supplierSelect) {
                    supplierSelect.innerHTML = '';
                    const placeholder = document.createElement('option');
                    placeholder.value = '';
                    placeholder.disabled = true;
                    placeholder.textContent = '--Select a Supplier--';
                    supplierSelect.appendChild(placeholder);
                    supplierSelect.selectedIndex = 0;
                }
                if (currentStock) currentStock.value = '';
                if (quantity) quantity.max = '0';
            };

            const populateStockAdjustmentSuppliers = function (supplierBreakdown) {
                const supplierSelect = document.getElementById('damaged_supplier_id');
                const currentStock = document.getElementById('damaged_current_stock');
                const quantity = document.getElementById('damaged_quantity');
                if (!supplierSelect) return;

                supplierSelect.innerHTML = '';
                const placeholder = document.createElement('option');
                placeholder.value = '';
                placeholder.disabled = true;
                placeholder.textContent = '--Select a Supplier--';
                supplierSelect.appendChild(placeholder);
                (Array.isArray(supplierBreakdown) ? supplierBreakdown : []).forEach(stock => {
                    const available = parseInt(stock.available_qty, 10) || 0;
                    if (available <= 0) return;
                    const option = document.createElement('option');
                    option.value = String(stock.Supplier_ID);
                    option.textContent = `${stock.Supplier_Name} — ${available}`;
                    option.dataset.stock = String(available);
                    supplierSelect.appendChild(option);
                });
                supplierSelect.selectedIndex = 0;
                if (currentStock) currentStock.value = '';
                if (quantity) quantity.max = '0';
            };

            const damagedSupplierSelect = document.getElementById('damaged_supplier_id');
            if (damagedSupplierSelect) {
                damagedSupplierSelect.addEventListener('change', function () {
                    const selectedOption = damagedSupplierSelect.selectedOptions[0];
                    const available = selectedOption ? (parseInt(selectedOption.dataset.stock, 10) || 0) : 0;
                    const currentStock = document.getElementById('damaged_current_stock');
                    const quantity = document.getElementById('damaged_quantity');
                    if (currentStock) currentStock.value = selectedOption ? String(available) : '';
                    if (quantity) {
                        quantity.max = String(available);
                        if (quantity.value) validateDamageQty(quantity);
                    }
                });
            }

            const installStockAdjustmentSupplierHooks = function () {
                const originalSupplierUpdate = window.updateEditSupplierStockOptions;
                if (typeof originalSupplierUpdate === 'function' && !originalSupplierUpdate._stockAdjustmentWrapped) {
                    const wrappedSupplierUpdate = function (supplierBreakdown) {
                        const result = originalSupplierUpdate.apply(this, arguments);
                        populateStockAdjustmentSuppliers(supplierBreakdown);
                        return result;
                    };
                    wrappedSupplierUpdate._stockAdjustmentWrapped = true;
                    window.updateEditSupplierStockOptions = wrappedSupplierUpdate;
                }

                const originalAdjustStock = window.adjustStock;
                if (typeof originalAdjustStock === 'function' && !originalAdjustStock._stockAdjustmentWrapped) {
                    const wrappedAdjustStock = function () {
                        const result = originalAdjustStock.apply(this, arguments);
                        clearStockAdjustmentSupplier();
                        return result;
                    };
                    wrappedAdjustStock._stockAdjustmentWrapped = true;
                    window.adjustStock = wrappedAdjustStock;
                }
            };

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', installStockAdjustmentSupplierHooks, { once: true });
            } else {
                installStockAdjustmentSupplierHooks();
            }
        })();
    </script>

</body>

</html>