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

require_once "includes/variant_images_migration.php";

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
    }

    echo json_encode($data ? $data : ['error' => 'Not found']);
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
            $allowed_types = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
            $max_size = 5 * 1024 * 1024; // 5MB
            $upload_dir = __DIR__ . '/uploads/products/variants/';
            if (!is_dir($upload_dir))
                mkdir($upload_dir, 0755, true);

            $file_count = count($_FILES['variant_images']['name']);
            for ($f = 0; $f < $file_count; $f++) {
                if ($_FILES['variant_images']['error'][$f] !== UPLOAD_ERR_OK)
                    continue;
                if (!in_array($_FILES['variant_images']['type'][$f], $allowed_types))
                    continue;
                if ($_FILES['variant_images']['size'][$f] > $max_size)
                    continue;

                $file_ext = pathinfo($_FILES['variant_images']['name'][$f], PATHINFO_EXTENSION);
                $file_name = 'variant_' . $variant_id . '_' . time() . '_' . rand(1000, 9999) . '.' . $file_ext;
                $file_path = $upload_dir . $file_name;

                if (move_uploaded_file($_FILES['variant_images']['tmp_name'][$f], $file_path)) {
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
            if ($actType == 'PURCHASE' || $actType == 'Stock Addition' || $actType == 'ADD PRODUCT') {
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
                if ($actType == 'ADD PRODUCT' || $actType == 'Stock Addition' || $actType == 'PURCHASE') {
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
                    'PENDING'   => '#f39c12',
                    'APPROVED'  => '#3498db',
                    'RETURNED'  => '#2ecc71',
                    'COMPLETED' => '#2ecc71',
                    'REJECTED'  => '#e74c3c',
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

            $displayType = $actType == 'ADJUSTMENT' ? 'DAMAGED' : $actType;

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
    if ($supplier_id === 'ADD_NEW' && empty($new_supplier_name)) {
        header("Location: inventory.php?error=" . urlencode("Please enter a name for the new supplier."));
        exit;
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
        $conn->beginTransaction();

        // 1. Resolve Category
        if ($cat_id === 'ADD_NEW') {
            $stmt = $conn->prepare("INSERT INTO category (Category_Name) VALUES (?)");
            $stmt->execute([$new_category]);
            $cat_id = $conn->lastInsertId();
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
            $stmtCheckSup = $conn->prepare("SELECT Supplier_ID FROM supplier WHERE Supplier_Name = ?");
            $stmtCheckSup->execute([$new_supplier_name]);
            $existingSupId = $stmtCheckSup->fetchColumn();
            if ($existingSupId) {
                $supplier_id = (int) $existingSupId;
            } else {
                $stmtNewSup = $conn->prepare("INSERT INTO supplier (Supplier_Name, Contact_Number, Email, Address, Is_Active) VALUES (?, ?, ?, ?, 1)");
                $stmtNewSup->execute([$new_supplier_name, $new_supplier_contact, $new_supplier_email, $new_supplier_address]);
                $supplier_id = (int) $conn->lastInsertId();
            }
        } else {
            $supplier_id = intval($supplier_id);
        }

        // 2. Discover Product_ID from existing barcodes, or Create New Product
        $product_id = null;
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

        // 3. Create SINGLE Activity Log for the transaction with determined Activity_Type and Supplier_ID
        $is_existing_stock = !empty($existing_barcodes);
        $activity_type = $is_existing_stock ? 'Stock Addition' : 'ADD PRODUCT';
        $trans_number = generateActivityNumber($conn);
        $notes = $is_existing_stock
            ? "[STOCK ADDITION via Modal] Added stock for " . count($variants) . " variant(s)."
            : "[ADD PRODUCT via Modal] Created new product with " . count($variants) . " variant(s).";

        $stmt = $conn->prepare("INSERT INTO activity (Activity_Type, Activity_Number, Processed_By, Supplier_ID, Status, Notes) VALUES (?, ?, ?, ?, 'COMPLETED', ?)");
        $stmt->execute([$activity_type, $trans_number, $User_id, $supplier_id, $notes]);
        $activity_id = $conn->lastInsertId();

        // Helper arrays to cache New Size/Color creations in this loop
        $created_sizes = [];
        $created_colors = [];

        // 4. Process Each Variant
        foreach ($variants as $v) {
            $bc = trim($v['barcode'] ?? '');
            $qty = intval($v['quantity'] ?? 0);
            if ($qty <= 0 || empty($bc))
                continue;

            if (isset($existing_barcodes[$bc])) {
                // STOCK ADDITION FOR EXISTING VARIANT
                $var_id = $existing_barcodes[$bc]['Variant_ID'];

                $invStmt = $conn->prepare("SELECT Quantity_In_Stock FROM inventory WHERE Variant_ID = ?");
                $invStmt->execute([$var_id]);
                $invRow = $invStmt->fetch(PDO::FETCH_ASSOC);
                $current_stock = $invRow ? intval($invRow['Quantity_In_Stock']) : 0;
                $new_stock = $current_stock + $qty;

                if ($invRow) {
                    $conn->prepare("UPDATE inventory SET Quantity_In_Stock = ?, Last_Updated = CURRENT_TIMESTAMP WHERE Variant_ID = ?")->execute([$new_stock, $var_id]);
                } else {
                    $conn->prepare("INSERT INTO inventory (Variant_ID, Quantity_In_Stock) VALUES (?, ?)")->execute([$var_id, $new_stock]);
                }

                $conn->prepare("INSERT INTO activity_details (Activity_ID, Variant_ID, Quantity, Previous_Stock, New_Stock, Unit_Price) VALUES (?, ?, ?, ?, ?, 0)")->execute([$activity_id, $var_id, $qty, $current_stock, $new_stock]);
            } else {
                // ADD ENTIRELY NEW VARIANT
                $s_id = $v['size_id'] ?? '';
                $s_new = trim($v['size_new'] ?? '');
                $c_id = $v['color_id'] ?? '';
                $c_new = trim($v['color_new'] ?? '');
                $img = trim($v['variant_image_url'] ?? '');

                // Resolve Size ID
                if ($is_socks_cat && !empty($one_size_id)) {
                    $s_id = $one_size_id;
                } elseif ($s_id === 'ADD_NEW') {
                    if (isset($created_sizes[$s_new])) {
                        $s_id = $created_sizes[$s_new];
                    } else {
                        $sStmt = $conn->prepare("INSERT INTO sizes (Size, Size_Unit) VALUES (?, 'US')");
                        $sStmt->execute([$s_new]);
                        $s_id = $conn->lastInsertId();
                        $created_sizes[$s_new] = $s_id;
                    }
                }

                // Resolve Color ID
                if ($c_id === 'ADD_NEW') {
                    if (isset($created_colors[$c_new])) {
                        $c_id = $created_colors[$c_new];
                    } else {
                        $cStmt = $conn->prepare("INSERT INTO colors (Color_Name) VALUES (?)");
                        $cStmt->execute([$c_new]);
                        $c_id = $conn->lastInsertId();
                        $created_colors[$c_new] = $c_id;
                    }
                }

                // Generate a temporary SKU, it won't be heavily used but needs to be unique
                $rand = substr(md5(uniqid()), 0, 4);
                $sku = substr($brand, 0, 3) . "-$s_id-$c_id-" . strtoupper($rand);

                $conn->prepare("INSERT INTO product_variants (Product_ID, Size_ID, Color_ID, SKU, Barcode, Image) VALUES (?, ?, ?, ?, ?, ?)")->execute([$product_id, $s_id, $c_id, $sku, $bc, $img]);
                $var_id = $conn->lastInsertId();

                $conn->prepare("INSERT INTO inventory (Variant_ID, Quantity_In_Stock) VALUES (?, ?)")->execute([$var_id, $qty]);
                $conn->prepare("INSERT INTO activity_details (Activity_ID, Variant_ID, Quantity, Previous_Stock, New_Stock, Unit_Price) VALUES (?, ?, ?, 0, ?, 0)")->execute([$activity_id, $var_id, $qty, $qty]);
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

            $normalizedType = strtoupper($type);

            $conn->beginTransaction();

            if ($promo_id) {
                // ── EDIT MODE ────────────────────────────────────────────────
                // Before wiping promotion_products, save any existing Original_Price
                // so we don't lose the true original after re-insert.
                $savedOriginals = [];
                if ($normalizedType === 'PROMOTIONAL_PRICE') {
                    $origFetch = $conn->prepare(
                        "SELECT Product_ID, Original_Price FROM promotion_products WHERE Promo_ID = ? AND Original_Price IS NOT NULL"
                    );
                    $origFetch->execute([$promo_id]);
                    foreach ($origFetch->fetchAll(PDO::FETCH_ASSOC) as $row) {
                        $savedOriginals[$row['Product_ID']] = $row['Original_Price'];
                    }
                    // If the promo type is changing away from PROMOTIONAL_PRICE or
                    // products are being removed, revert those removed products first
                    $oldPids = $conn->prepare("SELECT Product_ID FROM promotion_products WHERE Promo_ID = ?");
                    $oldPids->execute([$promo_id]);
                    $oldPidList = array_column($oldPids->fetchAll(PDO::FETCH_ASSOC), 'Product_ID');
                    $removedPids = array_diff($oldPidList, array_map('intval', $product_ids));
                    if (!empty($removedPids)) {
                        foreach ($removedPids as $rpid) {
                            if (isset($savedOriginals[$rpid])) {
                                $conn->prepare("UPDATE products SET Selling_Price = ? WHERE Product_ID = ?")
                                    ->execute([$savedOriginals[$rpid], $rpid]);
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

            // B1T1 validation: qty must be even number (pairs)
            if ($normalizedType === 'B1T1') {
                foreach ($product_ids as $pid) {
                    $qty = (int) ($product_qtys[$pid] ?? 1);
                    if ($qty % 2 !== 0) {
                        throw new Exception("B1T1 promotion requires an even quantity for each product (pairs). Product ID $pid has qty $qty.");
                    }
                }
            }

            // Insert products into promotion_products (preserve saved original price if edit mode)
            if (!empty($product_ids)) {
                $prodStmt = $conn->prepare("INSERT INTO promotion_products (Promo_ID, Product_ID, Qty_Limit, Original_Price) VALUES (?, ?, ?, ?)");
                foreach ($product_ids as $pid) {
                    $pid = (int) $pid;
                    $qty_limit = isset($product_qtys[$pid]) ? max(1, (int) $product_qtys[$pid]) : null;
                    $origPriceToStore = $savedOriginals[$pid] ?? null;
                    $prodStmt->execute([$promo_id, $pid, $qty_limit, $origPriceToStore]);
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
            p.Product_ID,
            p.Brand,
            p.Product_Name,
            p.Selling_Price,
            p.Date_Added,
            COALESCE(sales.total_sold, 0) as sales_last_14,
            COALESCE(inv.total_stock, 0) as total_stock,
            COALESCE(inv.oldest_arrival, p.Date_Added) as oldest_arrival,
            -- Which active promo (if any) already owns this product?
            ap.Promo_ID   AS active_promo_id,
            ap.Promo_Name AS active_promo_name,
            app.Qty_Limit AS active_promo_qty
        FROM products p
        LEFT JOIN (
            SELECT pv.Product_ID, SUM(si.Quantity) as total_sold
            FROM sales_item si
            JOIN sales s ON si.Sale_ID = s.Sale_ID
            JOIN product_variants pv ON si.Variant_ID = pv.Variant_ID
            WHERE s.Sale_Date >= DATE_SUB(NOW(), INTERVAL 14 DAY)
            AND s.Status = 'COMPLETED'
            GROUP BY pv.Product_ID
        ) sales ON p.Product_ID = sales.Product_ID
        LEFT JOIN (
            SELECT pv.Product_ID, SUM(i.Quantity_In_Stock) as total_stock,
                   MIN(NULLIF(po.Received_Date, '0000-00-00 00:00:00')) as oldest_arrival
            FROM product_variants pv
            JOIN inventory i ON pv.Variant_ID = i.Variant_ID
            LEFT JOIN purchase_orders po ON pv.Variant_ID = po.Variant_ID AND po.Status = 'COMPLETED'
            WHERE i.Quantity_In_Stock > 0
            GROUP BY pv.Product_ID
        ) inv ON p.Product_ID = inv.Product_ID
        -- Find the single active promo (if any) that currently owns this product
        LEFT JOIN promotion_products app
               ON app.Product_ID = p.Product_ID
        LEFT JOIN promotions ap
               ON ap.Promo_ID = app.Promo_ID
              AND ap.Is_Active = 1
              AND (ap.End_DateTime IS NULL OR ap.End_DateTime >= NOW())
        WHERE p.Status = 'ACTIVE' AND COALESCE(inv.total_stock, 0) >= 1
        GROUP BY p.Product_ID
        ORDER BY p.Brand, p.Product_Name
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Also fetch saved qty limits for each product in each promo (for edit mode)
    $promoProductQtys = [];
    if (!empty($promoList)) {
        $allPromoIds = array_column($promoList, 'Promo_ID');
        $idsPlaceholders = implode(',', array_fill(0, count($allPromoIds), '?'));
        $qtyStmt = $conn->prepare(
            "SELECT Promo_ID, Product_ID, Qty_Limit, Qty_Used FROM promotion_products WHERE Promo_ID IN ($idsPlaceholders)"
        );
        $qtyStmt->execute($allPromoIds);
        foreach ($qtyStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $promoProductQtys[$row['Promo_ID']][$row['Product_ID']] = [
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
        $stmt = $conn->prepare("SELECT Product_ID FROM promotion_products WHERE Promo_ID = ?");
        $stmt->execute([$promo_id]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
}
if (!function_exists('getPromoProductQtys')) {
    function getPromoProductQtys($conn, $promo_id): array
    {
        $stmt = $conn->prepare("SELECT Product_ID, Qty_Limit, Qty_Used FROM promotion_products WHERE Promo_ID = ?");
        $stmt->execute([$promo_id]);
        $result = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $result[$row['Product_ID']] = ['qty_limit' => $row['Qty_Limit'], 'qty_used' => $row['Qty_Used']];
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
        /* Promo Card Styles */
        .promo-card {
            background: var(--bg-secondary);
            border-radius: 12px;
            border: 1px solid var(--border-color);
            padding: 20px;
            position: relative;
            transition: transform 0.2s, box-shadow 0.2s;
        }

        .promo-card:hover {
            transform: translateY(-5px);
            box-shadow: 0 10px 20px rgba(0, 0, 0, 0.2);
        }

        .promo-header {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 15px;
        }

        .promo-type-badge {
            padding: 4px 10px;
            border-radius: 6px;
            font-size: 10px;
            font-weight: 700;
            text-transform: uppercase;
        }

        .type-percentage {
            background: rgba(52, 152, 219, 0.15);
            color: #3498db;
        }

        .type-fixed {
            background: rgba(155, 89, 182, 0.15);
            color: #9b59b2;
        }

        .type-b1t1 {
            background: rgba(230, 126, 34, 0.15);
            color: #e67e22;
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
            font-size: 0.85rem;
            color: var(--text-secondary);
            margin-bottom: 15px;
        }

        .promo-value {
            font-size: 1.3rem;
            font-weight: 800;
            color: var(--text-primary);
            margin-bottom: 10px;
        }

        .promo-card-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
            gap: 20px;
            margin-top: 20px;
        }

        .promo-scroll-container {
            position: relative;
        }

        .promo-scroll-wrapper {
            display: flex;
            gap: 20px;
            overflow-x: auto;
            padding: 5px 2px 14px 2px;
            scroll-behavior: smooth;
            -webkit-overflow-scrolling: touch;
        }

        .promo-scroll-wrapper .promo-card {
            flex: 0 0 300px;
            min-width: 300px;
            max-width: 320px;
        }

        .promo-scroll-wrapper::-webkit-scrollbar {
            height: 7px;
        }

        .promo-scroll-wrapper::-webkit-scrollbar-track {
            background: rgba(255, 255, 255, 0.04);
            border-radius: 10px;
        }

        .promo-scroll-wrapper::-webkit-scrollbar-thumb {
            background: rgba(255, 255, 255, 0.2);
            border-radius: 10px;
        }

        .promo-scroll-wrapper::-webkit-scrollbar-thumb:hover {
            background: rgba(255, 255, 255, 0.4);
        }

        .promo-scroll-btn {
            position: absolute;
            top: 50%;
            transform: translateY(-60%);
            z-index: 5;
            background: rgba(30, 30, 30, 0.92);
            border: 1px solid rgba(255, 255, 255, 0.12);
            color: #fff;
            width: 36px;
            height: 36px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            transition: background 0.2s, opacity 0.2s;
            opacity: 0.7;
            padding: 0;
        }

        .promo-scroll-btn:hover {
            background: rgba(255, 255, 255, 0.15);
            opacity: 1;
        }

        .promo-scroll-btn.left {
            left: -14px;
        }

        .promo-scroll-btn.right {
            right: -14px;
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
            overflow: auto;
        }

        .main-content {
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            overflow: visible;
            box-sizing: border-box;
            padding-bottom: 20px;
        }

        .main-content>.card {
            flex: 1;
            min-height: 0;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }

        .main-content>.card>div[style*="overflow-x"] {
            flex: 1;
            min-height: 0;
            overflow: auto !important;
        }

        .main-content>.card table thead th {
            position: sticky;
            top: 0;
            z-index: 10;
            background: var(--bg-card);
        }
    </style>
</head>

<body>

    <?php include 'includes/sidebar.php'; ?>

    <div class="main-content">
        <!-- Page Header -->
        <div class="page-header">
            <p class="date"><?php echo date('l, F j, Y'); ?></p>
            <h1 class="page-title">Inventory</h1>
            <div class="user-header-info">
                <?php include 'includes/notif_bell.php'; ?>
                <span class="user-name"><?php echo htmlspecialchars($First_Name . ' ' . $Last_Name); ?></span>
                <span class="role-badge <?php echo strtolower($Role); ?>"><?php echo $Role; ?></span>
            </div>
        </div>

        <!-- Success/Error Messages will display as toast boxes -->
        <div id="inventoryMessage" style="display:none;" data-success="<?php echo htmlspecialchars($success_msg); ?>"
            data-error="<?php echo htmlspecialchars($error_msg); ?>"></div>

        <!-- Stats Grid -->
        <div class="stats-grid"
            <?php if ($filter !== 'promos'): ?>
                <div class="stat-box total">
                    <h3>Total Variants</h3>
                    <div class="number"><?php echo $totalItems; ?></div>
                </div>
                <div class="stat-box low">
                    <h3>Low Stock</h3>
                    <div class="number"><?php echo $lowStockCount; ?></div>
                </div>
                <div class="stat-box out">
                    <h3>Out of Stock</h3>
                    <div class="number"><?php echo $outOfStockCount; ?></div>
                </div>
                <div class="stat-box value">
                    <h3>Expected Total Sales</h3>
                    <div class="number">₱<?php echo number_format($totalValue, 2); ?></div>
                </div>
            <?php else: ?>
                <div class="stat-box total">
                    <h3>Total Promos</h3>
                    <div class="number"><?php echo $totalPromos; ?></div>
                </div>
                <div class="stat-box active">
                    <h3>Currently Running</h3>
                    <div class="number"><?php echo $activePromosCount; ?></div>
                </div>
            <?php endif; ?>
        </div>

        <!-- Filter Tabs -->
        <div class="filter-tabs">
            <button class="filter-tab <?php echo $filter == 'all' ? 'active' : ''; ?>"
                onclick="window.location.href='inventory.php?filter=all'">
                All Items
            </button>
            <button class="filter-tab <?php echo $filter == 'instock' ? 'active' : ''; ?>"
                onclick="window.location.href='inventory.php?filter=instock'">
                In Stock
            </button>
            <button class="filter-tab <?php echo $filter == 'low' ? 'active' : ''; ?>"
                onclick="window.location.href='inventory.php?filter=low'">
                Low Stock
            </button>
            <button class="filter-tab <?php echo $filter == 'out' ? 'active' : ''; ?>"
                onclick="window.location.href='inventory.php?filter=out'">
                Out of Stock
            </button>
            <?php if ($Role == 'ADMIN'): ?>
                <button class="filter-tab <?php echo $filter == 'promos' ? 'active' : ''; ?>"
                    onclick="window.location.href='inventory.php?filter=promos'">
                    Promo
                </button>
            <?php endif; ?>
        </div>

        <!-- Search & Filter Form -->
        <?php if ($filter !== 'promos'): ?>
            <div class="filters"
                style="display: flex; justify-content: space-between; align-items: flex-end; gap: 16px; flex-wrap: wrap; margin-bottom: 20px;">
                <form method="GET" action="inventory.php" id="filterForm"
                    style="display: flex; gap: 16px; align-items: flex-end; flex-wrap: wrap; margin: 0; flex: 1;">
                    <input type="hidden" name="filter" value="<?php echo htmlspecialchars($filter); ?>">
                    
                    <!-- Search Input Box -->
                    <div style="flex: 0 1 340px; min-width: 250px;">
                        <label style="display: block; font-size: 0.78rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; color: var(--text-secondary); margin-bottom: 5px;">
                            <i class="fas fa-search" style="margin-right: 4px;"></i> Live Search
                        </label>
                        <div style="position: relative; width: 100%;">
                            <i class="fas fa-search" style="position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: var(--text-secondary); pointer-events: none; font-size: 0.85rem;"></i>
                            <input type="text" name="search" id="searchInput" placeholder="Type to search live (Name, SKU, Barcode, etc.)..."
                                value="<?php echo htmlspecialchars($search); ?>" autocomplete="off"
                                style="width: 100%; height: 38px; padding-left: 36px; padding-right: 32px; background: var(--bg-primary, #181824); color: var(--text-primary, #fff); border: 1px solid var(--border-color, rgba(255,255,255,0.12)); border-radius: 8px; font-size: 0.85rem; box-sizing: border-box; outline: none;"
                                oninput="filterInventoryTableLive(this.value)">
                            <button type="button" id="clearSearchBtn" onclick="clearLiveSearch()"
                                style="position: absolute; right: 10px; top: 50%; transform: translateY(-50%); background: transparent; border: none; color: #888; cursor: pointer; display: <?php echo !empty($search) ? 'block' : 'none'; ?>; font-size: 1.1rem; line-height: 1; padding: 0;" title="Clear search">&times;</button>
                        </div>
                    </div>

                    <!-- Category Select Box -->
                    <div style="flex: 0 1 220px; min-width: 180px;">
                        <label style="display: block; font-size: 0.78rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; color: var(--text-secondary); margin-bottom: 5px;">
                            <i class="fas fa-tags" style="margin-right: 4px;"></i> Category
                        </label>
                        <select name="category" onchange="document.getElementById('filterForm').submit()"
                            style="width: 100%; height: 38px; padding: 0 12px; background: var(--bg-primary, #181824); color: var(--text-primary, #fff); border: 1px solid var(--border-color, rgba(255,255,255,0.12)); border-radius: 8px; font-size: 0.85rem; box-sizing: border-box; outline: none; cursor: pointer;">
                            <option value="">All Categories</option>
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?php echo $cat['Category_ID']; ?>" <?php echo $category == $cat['Category_ID'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($cat['Category_Name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </form>

                <?php if ($Role != 'CASHIER' && $filter !== 'promos'): ?>
                    <div style="display: flex; align-items: flex-end;">
                        <button type="button" id="addProductStockButton" class="btn btn-primary product"
                            aria-label="Add Product" title="Add Product"
                            style="cursor: pointer; position: relative; z-index: 10; height: 38px; padding: 0 18px; display: inline-flex; align-items: center; gap: 8px; font-size: 0.85rem; font-weight: 600; border-radius: 8px;" onclick="openAddProductModal()">
                            <i class="fas fa-plus"></i> Add Product / Stock
                        </button>
                    </div>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <!-- Promo Toolbar -->
            <div class="filters">
                <div class="filter-group">
                    <form method="GET" style="display: flex; gap: 10px; align-items: flex-end;">
                        <input type="hidden" name="filter" value="promos">
                        <div>
                            <label>Search Promo</label>
                            <input type="text" name="search" id="promoSearchInput" placeholder="Search promo name..."
                                value="<?= htmlspecialchars($search) ?>">
                        </div>
                        <div>
                            <label>Type</label>
                            <select name="type" onchange="this.form.submit()">
                                <option value="all">All Types</option>
                                <option value="PERCENTAGE" <?= (isset($_GET['type']) && $_GET['type'] == 'PERCENTAGE') ? 'selected' : '' ?>>Percentage</option>
                                <option value="FIXED" <?= (isset($_GET['type']) && $_GET['type'] == 'FIXED') ? 'selected' : '' ?>>Fixed Amount</option>
                                <option value="B1T1" <?= (isset($_GET['type']) && $_GET['type'] == 'B1T1') ? 'selected' : '' ?>>Buy 1 Take 1</option>
                                <option value="Promotional_Price" <?= (isset($_GET['type']) && $_GET['type'] == 'Promotional_Price') ? 'selected' : '' ?>>Promotional Price</option>
                            </select>
                        </div>
                        <button type="submit" class="btn btn-primary" style="display: none;"><i class="fas fa-search"></i>
                            Search</button>
                    </form>
                </div>
                <div style="display: flex; align-items: flex-end;">
                    <button class="btn btn-primary" onclick="openPromoModal()"><i class="fas fa-plus"></i> Create New
                        Promo</button>
                </div>
            </div>
        <?php endif; ?>

        <!-- Main Content Area -->
        <?php if ($filter !== 'promos'): ?>
            <div class="card">
                <?php if (count($inventory) > 0): ?>
                    <div style="overflow-x: auto;">
                        <table id="mainInventoryTable">
                            <thead>
                                <tr>
                                    <th class="sortable-th" onclick="sortInventoryTable(0, 'string')" title="Click to sort by Product Details" style="cursor: pointer; user-select: none;">
                                        <div style="display:flex; align-items:center; justify-content:space-between; gap:6px;">
                                            <span>Product Details</span>
                                            <i class="fas fa-sort sort-icon" style="opacity:0.35; font-size:0.8em;"></i>
                                        </div>
                                    </th>
                                    <th class="sortable-th" onclick="sortInventoryTable(1, 'string')" title="Click to sort by Barcode" style="cursor: pointer; user-select: none;">
                                        <div style="display:flex; align-items:center; justify-content:space-between; gap:6px;">
                                            <span>Barcode</span>
                                            <i class="fas fa-sort sort-icon" style="opacity:0.35; font-size:0.8em;"></i>
                                        </div>
                                    </th>
                                    <th class="sortable-th" onclick="sortInventoryTable(2, 'string')" title="Click to sort by Brand" style="cursor: pointer; user-select: none;">
                                        <div style="display:flex; align-items:center; justify-content:space-between; gap:6px;">
                                            <span>Brand</span>
                                            <i class="fas fa-sort sort-icon" style="opacity:0.35; font-size:0.8em;"></i>
                                        </div>
                                    </th>
                                    <th class="sortable-th" onclick="sortInventoryTable(3, 'string')" title="Click to sort by Category" style="cursor: pointer; user-select: none;">
                                        <div style="display:flex; align-items:center; justify-content:space-between; gap:6px;">
                                            <span>Category</span>
                                            <i class="fas fa-sort sort-icon" style="opacity:0.35; font-size:0.8em;"></i>
                                        </div>
                                    </th>
                                    <th class="sortable-th" onclick="sortInventoryTable(4, 'string')" title="Click to sort by Variant" style="cursor: pointer; user-select: none;">
                                        <div style="display:flex; align-items:center; justify-content:space-between; gap:6px;">
                                            <span>Variant</span>
                                            <i class="fas fa-sort sort-icon" style="opacity:0.35; font-size:0.8em;"></i>
                                        </div>
                                    </th>
                                    <?php if ($Role == 'ADMIN'): ?>
                                        <th class="sortable-th" onclick="sortInventoryTable(5, 'number')" title="Click to sort by Cost Price" style="cursor: pointer; user-select: none;">
                                            <div style="display:flex; align-items:center; justify-content:space-between; gap:6px;">
                                                <span>Cost</span>
                                                <i class="fas fa-sort sort-icon" style="opacity:0.35; font-size:0.8em;"></i>
                                            </div>
                                        </th>
                                    <?php endif; ?>
                                    <th class="sortable-th" onclick="sortInventoryTable(<?= $Role == 'ADMIN' ? 6 : 5 ?>, 'number')" title="Click to sort by Selling Price" style="cursor: pointer; user-select: none;">
                                        <div style="display:flex; align-items:center; justify-content:space-between; gap:6px;">
                                            <span>Price</span>
                                            <i class="fas fa-sort sort-icon" style="opacity:0.35; font-size:0.8em;"></i>
                                        </div>
                                    </th>
                                    <th class="sortable-th" onclick="sortInventoryTable(<?= $Role == 'ADMIN' ? 7 : 6 ?>, 'number')" title="Click to sort by Stock Quantity" style="cursor: pointer; user-select: none;">
                                        <div style="display:flex; align-items:center; justify-content:space-between; gap:6px;">
                                            <span>Stock</span>
                                            <i class="fas fa-sort sort-icon" style="opacity:0.35; font-size:0.8em;"></i>
                                        </div>
                                    </th>
                                    <th class="sortable-th" onclick="sortInventoryTable(<?= $Role == 'ADMIN' ? 8 : 7 ?>, 'string')" title="Click to sort by Status" style="cursor: pointer; user-select: none;">
                                        <div style="display:flex; align-items:center; justify-content:space-between; gap:6px;">
                                            <span>Status</span>
                                            <i class="fas fa-sort sort-icon" style="opacity:0.35; font-size:0.8em;"></i>
                                        </div>
                                    </th>
                                    <th class="sortable-th" onclick="sortInventoryTable(<?= $Role == 'ADMIN' ? 9 : 8 ?>, 'date')" title="Click to sort by Last Updated" style="cursor: pointer; user-select: none;">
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
                                            <span
                                                style="font-family: monospace; font-size: 0.9em; background: #222; padding: 2px 6px; border-radius: 4px; color: #fff;">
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
                                                        <i class="fas fa-edit"></i>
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
                            <span
                                class="promo-type-badge type-<?= strtolower($p['Discount_Type']) ?>"><?= htmlspecialchars($p['Discount_Type']) ?></span>
                            <h3 style="margin: 8px 0 2px 0;"><?= htmlspecialchars($p['Promo_Name']) ?></h3>
                        </div>
                        <div class="action-btns">
                            <button class="btn btn-sm btn-warning"
                                onclick='openPromoModal(<?= json_encode($p) ?>, <?= json_encode($linkedProds) ?>, <?= json_encode(array_map(fn($r) => $r["qty_limit"], $promoProductQtys[$p["Promo_ID"]] ?? [])) ?>)'><i
                                    class="fas fa-edit"></i></button>
                            <form method="POST" style="display: inline;" onsubmit="return confirm('Delete this promo?')">
                                <input type="hidden" name="delete_promo" value="1">
                                <input type="hidden" name="promo_id" value="<?= $p['Promo_ID'] ?>">
                                <button type="submit" class="btn btn-sm btn-error"><i class="fas fa-trash"></i></button>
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
                <!-- 1. ACTIVE PROMOTIONS SECTION -->
                <div class="promo-section" style="margin-bottom: 35px;">
                    <h3
                        style="margin: 0 0 15px 0; font-size: 1.15rem; display: flex; align-items: center; gap: 10px; color: #fff; border-bottom: 1px solid #222; padding-bottom: 10px;">
                        <i class="fas fa-play-circle" style="color: #2ecc71;"></i>
                        Active Promotions
                        <span
                            style="font-size: 0.78rem; background: rgba(46,204,113,0.15); color: #2ecc71; padding: 2px 9px; border-radius: 12px; border: 1px solid rgba(46,204,113,0.3);">
                            <?= count($activePromosList) ?>
                        </span>
                    </h3>
                    <?php if (!empty($activePromosList)): ?>
                        <div class="promo-scroll-container" style="position:relative; padding: 0 18px;">
                            <button class="promo-scroll-btn left" onclick="scrollPromo(this, -1)" title="Scroll left"><i
                                    class="fas fa-chevron-left"></i></button>
                            <div class="promo-scroll-wrapper" id="scroll-active">
                                <?php foreach ($activePromosList as $p)
                                    $renderPromoCard($p); ?>
                            </div>
                            <button class="promo-scroll-btn right" onclick="scrollPromo(this, 1)" title="Scroll right"><i
                                    class="fas fa-chevron-right"></i></button>
                        </div>
                    <?php else: ?>
                        <div
                            style="background: rgba(255,255,255,0.02); border: 1px dashed #333; border-radius: 8px; padding: 20px; text-align: center; color: #777; font-size: 0.88rem;">
                            <i class="fas fa-info-circle" style="margin-right: 5px;"></i> No active promotions running right now.
                        </div>
                    <?php endif; ?>
                </div>

                <!-- 2. INACTIVE PROMOTIONS SECTION -->
                <div class="promo-section" style="margin-bottom: 35px;">
                    <h3
                        style="margin: 0 0 15px 0; font-size: 1.15rem; display: flex; align-items: center; gap: 10px; color: #fff; border-bottom: 1px solid #222; padding-bottom: 10px;">
                        <i class="fas fa-pause-circle" style="color: #f1c40f;"></i>
                        Inactive Promotions
                        <span
                            style="font-size: 0.78rem; background: rgba(241,196,15,0.15); color: #f1c40f; padding: 2px 9px; border-radius: 12px; border: 1px solid rgba(241,196,15,0.3);">
                            <?= count($inactivePromosList) ?>
                        </span>
                    </h3>
                    <?php if (!empty($inactivePromosList)): ?>
                        <div class="promo-scroll-container" style="position:relative; padding: 0 18px;">
                            <button class="promo-scroll-btn left" onclick="scrollPromo(this, -1)" title="Scroll left"><i
                                    class="fas fa-chevron-left"></i></button>
                            <div class="promo-scroll-wrapper" id="scroll-inactive">
                                <?php foreach ($inactivePromosList as $p)
                                    $renderPromoCard($p); ?>
                            </div>
                            <button class="promo-scroll-btn right" onclick="scrollPromo(this, 1)" title="Scroll right"><i
                                    class="fas fa-chevron-right"></i></button>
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
                        <i class="fas fa-clock" style="color: #e74c3c;"></i>
                        Expired Promotions
                        <span
                            style="font-size: 0.78rem; background: rgba(231,76,60,0.15); color: #e74c3c; padding: 2px 9px; border-radius: 12px; border: 1px solid rgba(231,76,60,0.3);">
                            <?= count($expiredPromosList) ?>
                        </span>
                    </h3>
                    <?php if (!empty($expiredPromosList)): ?>
                        <div class="promo-scroll-container" style="position:relative; padding: 0 18px;">
                            <button class="promo-scroll-btn left" onclick="scrollPromo(this, -1)" title="Scroll left"><i
                                    class="fas fa-chevron-left"></i></button>
                            <div class="promo-scroll-wrapper" id="scroll-expired">
                                <?php foreach ($expiredPromosList as $p)
                                    $renderPromoCard($p); ?>
                            </div>
                            <button class="promo-scroll-btn right" onclick="scrollPromo(this, 1)" title="Scroll right"><i
                                    class="fas fa-chevron-right"></i></button>
                        </div>
                    <?php else: ?>
                        <div
                            style="background: rgba(255,255,255,0.02); border: 1px dashed #333; border-radius: 8px; padding: 20px; text-align: center; color: #777; font-size: 0.88rem;">
                            <i class="fas fa-info-circle" style="margin-right: 5px;"></i> No expired promotions.
                        </div>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>

    <!-- Adjust Stock Modal -->
    <div id="adjustModal" class="modal" style="display:none; position:fixed; z-index:99999; left:0; top:0; width:100%; height:100%; overflow:auto; background:rgba(0,0,0,0.7); backdrop-filter:blur(4px);">
        <div class="modal-content" style="width: 880px; max-width: 95%; background: var(--bg-card, #1c1d29); color: var(--text-primary, #fff); border: 1px solid var(--border-color, rgba(255,255,255,0.08)); border-radius: 14px; box-shadow: 0 14px 45px rgba(0,0,0,0.6); padding: 26px 30px; margin: 2.5% auto; position: relative;">
            
            <!-- Modal Header -->
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:20px; padding-bottom:14px; border-bottom:1px solid var(--border-color, rgba(255,255,255,0.08));">
                <div style="display:flex; align-items:center; gap:12px;">
                    <div style="width:38px; height:38px; border-radius:8px; background:rgba(193,27,23,0.12); border:1px solid rgba(193,27,23,0.25); display:flex; align-items:center; justify-content:center; color:#c11b17; font-size:1.05rem;">
                        <i class="fas fa-edit"></i>
                    </div>
                    <div>
                        <h2 style="margin:0; font-size:1.2rem; font-weight:700; color:var(--text-primary);">Edit Product & Stock</h2>
                        <span style="font-size:0.78rem; color:var(--text-secondary);">Update specifications, variant attributes, and manage inventory deductions.</span>
                    </div>
                </div>
                <span class="close" onclick="closeAdjustModal()" style="font-size:1.5rem; line-height:1; color:var(--text-secondary); cursor:pointer; width:30px; height:30px; display:flex; align-items:center; justify-content:center; border-radius:6px; transition:0.2s;" onmouseover="this.style.background='rgba(255,255,255,0.08)'" onmouseout="this.style.background='transparent'">&times;</span>
            </div>

            <form id="adjustForm" method="POST" action="adjust_stock.php" enctype="multipart/form-data" onsubmit="return validateAdjustForm(this);">
                <input type="hidden" name="variant_id" id="variant_id">
                <input type="hidden" name="adjustment_type" id="adjustment_type" value="remove">
                <input type="hidden" name="action_type" value="save_all">

                <div style="display:flex; gap:24px; align-items:flex-start;">
                    <!-- Left Column: Visuals -->
                    <div style="flex: 0 0 230px; display:flex; flex-direction:column; gap:18px; border-right: 1px solid var(--border-color, rgba(255,255,255,0.08)); padding-right: 20px;">
                        <div style="background:rgba(255,255,255,0.02); border:1px solid var(--border-color, rgba(255,255,255,0.06)); border-radius:10px; padding:12px; text-align:center;">
                            <span style="color:var(--text-secondary); font-size:0.75rem; font-weight:600; text-transform:uppercase; letter-spacing:0.5px; display:block; margin-bottom:8px;">Product Image</span>
                            <img id="adj_product_image" src="" style="width: 100px; height: 100px; object-fit: cover; border-radius: 8px; border: 1px solid rgba(255,255,255,0.1); background:rgba(0,0,0,0.3); margin:0 auto; display:block;" alt="Product Image">
                        </div>
                        <div style="background:rgba(255,255,255,0.02); border:1px solid var(--border-color, rgba(255,255,255,0.06)); border-radius:10px; padding:12px; text-align:center;">
                            <span style="color:var(--text-secondary); font-size:0.75rem; font-weight:600; text-transform:uppercase; letter-spacing:0.5px; display:block; margin-bottom:8px;">Variant Image</span>
                            <img id="adj_variant_image" src="" style="width: 100%; aspect-ratio: 1; max-height:160px; object-fit: cover; border-radius: 8px; border: 1px solid rgba(255,255,255,0.1); background:rgba(0,0,0,0.3); display:block;" alt="Variant Image">
                        </div>
                    </div>

                    <!-- Right Column: Form Fields & Settings -->
                    <div style="flex:1; display:flex; flex-direction:column; gap:18px;">
                        
                        <!-- Section 1: Product & Variant Information -->
                        <div style="background:rgba(255,255,255,0.02); border:1px solid var(--border-color, rgba(255,255,255,0.06)); border-radius:10px; padding:16px;">
                            <div style="font-size:0.82rem; font-weight:700; text-transform:uppercase; letter-spacing:0.5px; color:var(--text-secondary); margin-bottom:14px; display:flex; align-items:center; gap:8px;">
                                <i class="fas fa-info-circle" style="color:var(--accent-primary, #c11b17);"></i> Product & Variant Details
                            </div>

                            <div style="display:grid; grid-template-columns: 1fr 1fr; gap:12px;">
                                <!-- Product Name -->
                                <div class="form-group" style="grid-column: span 2;">
                                    <label style="font-size:0.8rem; font-weight:600; color:var(--text-secondary); margin-bottom:4px;">Product Name</label>
                                    <input type="text" name="edit_product_name" id="edit_product_name" class="form-control" placeholder="Enter product name" style="height:36px; font-size:0.88rem;">
                                </div>

                                <!-- Category Combo Box -->
                                <div class="form-group">
                                    <label style="font-size:0.8rem; font-weight:600; color:var(--text-secondary); margin-bottom:4px;">Category</label>
                                    <select name="edit_category_id" id="edit_category_id" class="form-control" onchange="checkEditNewOption(this, 'edit_new_category_input'); onEditCategoryChange(this);" style="height:36px; font-size:0.88rem;">
                                        <option value="">-- Select Category --</option>
                                        <?php foreach ($categories as $cat): ?>
                                            <option value="<?php echo $cat['Category_ID']; ?>">
                                                <?php echo htmlspecialchars($cat['Category_Name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                        <option value="ADD_NEW">+ Add New Category</option>
                                    </select>
                                    <input type="text" name="edit_new_category" id="edit_new_category_input" placeholder="Enter new category name" class="form-control" style="display:none; margin-top:6px; height:34px; font-size:0.85rem;">
                                </div>

                                <!-- Supplier Combo Box -->
                                <div class="form-group">
                                    <label style="font-size:0.8rem; font-weight:600; color:var(--text-secondary); margin-bottom:4px;">Supplier</label>
                                    <select name="edit_supplier_id" id="edit_supplier_id" class="form-control" onchange="checkEditNewOption(this, 'edit_new_supplier_group')" style="height:36px; font-size:0.88rem;">
                                        <option value="">-- None / Unassigned --</option>
                                        <?php foreach ($suppliers as $sup): ?>
                                            <option value="<?php echo $sup['Supplier_ID']; ?>">
                                                <?php echo htmlspecialchars($sup['Supplier_Name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                        <option value="ADD_NEW">+ Add New Supplier</option>
                                    </select>
                                    <div id="edit_new_supplier_group" style="display:none; margin-top:6px;">
                                        <input type="text" name="edit_new_supplier_name" id="edit_new_supplier_name" placeholder="Enter new supplier name" class="form-control" style="height:34px; font-size:0.85rem; margin-bottom:6px;">
                                        <div style="display:grid; grid-template-columns:1fr 1fr; gap:6px; margin-bottom:6px;">
                                            <input type="text" name="edit_new_supplier_contact" id="edit_new_supplier_contact" placeholder="Contact No (opt)" class="form-control" style="height:32px; font-size:0.82rem;">
                                            <input type="email" name="edit_new_supplier_email" id="edit_new_supplier_email" placeholder="Email (opt)" class="form-control" style="height:32px; font-size:0.82rem;">
                                        </div>
                                        <input type="text" name="edit_new_supplier_address" id="edit_new_supplier_address" placeholder="Address (opt)" class="form-control" style="height:32px; font-size:0.82rem;">
                                    </div>
                                </div>

                                <!-- Size Combo Box -->
                                <div class="form-group">
                                    <label style="font-size:0.8rem; font-weight:600; color:var(--text-secondary); margin-bottom:4px;">Size</label>
                                    <div id="edit_size_wrap">
                                        <select name="edit_size_id" id="edit_size_id" class="form-control" onchange="checkEditNewOption(this, 'edit_new_size_input')" style="height:36px; font-size:0.88rem;">
                                            <option value="">-- Select Size --</option>
                                            <?php foreach ($sizes as $s): ?>
                                                <option value="<?php echo $s['Size_ID']; ?>">
                                                    <?php echo htmlspecialchars($s['Size']); ?>
                                                </option>
                                            <?php endforeach; ?>
                                            <option value="ADD_NEW">+ Add New Size</option>
                                        </select>
                                        <input type="text" name="edit_new_size" id="edit_new_size_input" placeholder="Enter new size (e.g. 10.5)" class="form-control" style="display:none; margin-top:6px; height:34px; font-size:0.85rem;">
                                    </div>
                                </div>

                                <!-- Color Combo Box -->
                                <div class="form-group">
                                    <label style="font-size:0.8rem; font-weight:600; color:var(--text-secondary); margin-bottom:4px;">Color</label>
                                    <select name="edit_color_id" id="edit_color_id" class="form-control" onchange="checkEditNewOption(this, 'edit_new_color_input')" style="height:36px; font-size:0.88rem;">
                                        <option value="">-- Select Color --</option>
                                        <?php foreach ($filtered_colors as $c): ?>
                                            <option value="<?php echo $c['Color_ID']; ?>">
                                                <?php echo htmlspecialchars($c['Color_Name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                        <option value="ADD_NEW">+ Add New Color</option>
                                    </select>
                                    <input type="text" name="edit_new_color" id="edit_new_color_input" placeholder="Enter new color name" class="form-control" style="display:none; margin-top:6px; height:34px; font-size:0.85rem;">
                                </div>

                                <!-- SKU & Barcode (Readonly) -->
                                <div class="form-group">
                                    <label style="font-size:0.8rem; font-weight:600; color:var(--text-secondary); margin-bottom:4px;">SKU</label>
                                    <input type="text" name="edit_sku" id="sku_display" class="form-control" readonly style="height:36px; font-size:0.88rem; background:rgba(0,0,0,0.25); opacity:0.85;">
                                </div>
                                <div class="form-group">
                                    <label style="font-size:0.8rem; font-weight:600; color:var(--text-secondary); margin-bottom:4px;">Barcode</label>
                                    <input type="text" name="edit_barcode" id="barcode_display" class="form-control" readonly style="height:36px; font-size:0.88rem; background:rgba(0,0,0,0.25); opacity:0.85;">
                                </div>

                                <!-- Image URLs -->
                                <div class="form-group" style="grid-column: span 2;">
                                    <label style="font-size:0.8rem; font-weight:600; color:var(--text-secondary); margin-bottom:4px;"><i class="fas fa-link" style="margin-right:4px;"></i> Product Image URL</label>
                                    <input type="url" name="edit_product_image_url" id="edit_product_image_url" class="form-control" placeholder="https://example.com/product.jpg" style="height:34px; font-size:0.85rem;">
                                </div>
                                <div class="form-group" style="grid-column: span 2;">
                                    <label style="font-size:0.8rem; font-weight:600; color:var(--text-secondary); margin-bottom:4px;"><i class="fas fa-link" style="margin-right:4px;"></i> Variant Image URL</label>
                                    <input type="url" name="edit_variant_image_url" id="edit_variant_image_url" class="form-control" placeholder="https://example.com/variant.jpg" style="height:34px; font-size:0.85rem;">
                                </div>

                                <!-- Additional Image URLs Gallery Container -->
                                <div class="form-group" style="grid-column: span 2; background: rgba(0,0,0,0.15); padding: 12px; border-radius: 8px; border: 1px dashed var(--border-color, rgba(255,255,255,0.1));">
                                    <label style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px; font-weight:600; font-size:0.82rem; color:var(--text-primary);">
                                        <span><i class="fas fa-images" style="margin-right:6px; color:var(--text-secondary);"></i> Additional Image URLs</span>
                                        <button type="button" class="btn btn-sm" onclick="addAdditionalImageUrlInput()" style="background:rgba(255,255,255,0.06); color:var(--text-primary); border:1px solid var(--border-color, rgba(255,255,255,0.15)); font-size:0.75rem; padding:3px 8px; border-radius:5px; cursor:pointer;">
                                            <i class="fas fa-plus"></i> Add Image URL
                                        </button>
                                    </label>
                                    <div id="additional_urls_container" style="display:flex; flex-direction:column; gap:8px;"></div>
                                </div>

                                <!-- Existing Gallery Images Preview -->
                                <div class="form-group" id="existing_gallery_wrapper" style="grid-column: span 2; display:none;">
                                    <label style="font-weight:600; font-size:0.82rem; color:var(--text-primary); margin-bottom:6px; display:block;">
                                        <i class="fas fa-photo-video" style="margin-right:6px; color:var(--text-secondary);"></i> Existing Gallery Images
                                    </label>
                                    <div id="existing_gallery_container" style="display:flex; flex-wrap:wrap; gap:8px; background:rgba(0,0,0,0.2); padding:8px; border-radius:8px; border:1px solid var(--border-color, rgba(255,255,255,0.08));"></div>
                                </div>
                            </div>
                        </div>

                        <!-- Section 2: Stock Adjustment (Damaged / Deductions) -->
                        <div style="background:rgba(255,255,255,0.02); border:1px solid var(--border-color, rgba(255,255,255,0.06)); border-radius:10px; padding:16px;">
                            <div style="font-size:0.82rem; font-weight:700; text-transform:uppercase; letter-spacing:0.5px; color:var(--text-secondary); margin-bottom:14px; display:flex; align-items:center; gap:8px;">
                                <i class="fas fa-boxes" style="color:var(--accent-primary, #c11b17);"></i> Stock Adjustment <span style="font-size:0.75rem; font-weight:normal; text-transform:none; color:var(--text-secondary);">(Optional for Damaged items)</span>
                            </div>

                            <div style="display:grid; grid-template-columns: 1fr 1fr; gap:12px;">
                                <div class="form-group">
                                    <label style="font-size:0.8rem; font-weight:600; color:var(--text-secondary); margin-bottom:4px;">Current Stock</label>
                                    <input type="text" id="current_stock" class="form-control" readonly style="height:36px; font-size:0.88rem; background:rgba(0,0,0,0.25); font-weight:600;">
                                </div>
                                <div class="form-group">
                                    <label style="font-size:0.8rem; font-weight:600; color:var(--text-secondary); margin-bottom:4px;">Damaged Quantity</label>
                                    <input type="number" name="quantity" id="quantity" min="0" class="form-control" placeholder="0" style="height:36px; font-size:0.88rem;">
                                </div>
                                <div class="form-group" style="grid-column: span 2;">
                                    <label style="font-size:0.8rem; font-weight:600; color:var(--text-secondary); margin-bottom:4px;">Reason / Notes</label>
                                    <input type="text" name="notes" placeholder="e.g. damaged box, sole defect, stitching issue" class="form-control" style="height:36px; font-size:0.88rem;">
                                </div>
                            </div>
                        </div>

                        <!-- Action Buttons Footer -->
                        <div style="display:flex; justify-content:space-between; align-items:center; margin-top:6px; padding-top:14px; border-top:1px solid var(--border-color, rgba(255,255,255,0.08));">
                            <button type="button" class="btn" id="damagedBtn" onclick="markAsDamaged()" style="background:rgba(231,76,60,0.12); color:#e74c3c; border:1px solid rgba(231,76,60,0.25); padding:9px 16px; border-radius:8px; font-size:0.88rem; font-weight:600; cursor:pointer; display:inline-flex; align-items:center; gap:8px; transition:0.2s;" onmouseover="this.style.background='rgba(231,76,60,0.2)'" onmouseout="this.style.background='rgba(231,76,60,0.12)'">
                                <i class="fas fa-exclamation-triangle"></i> Deduct Damaged Stock
                            </button>

                            <div style="display:flex; gap:10px; align-items:center;">
                                <button type="button" class="btn" onclick="closeAdjustModal()" style="background:rgba(255,255,255,0.06); color:var(--text-secondary); border:1px solid var(--border-color, rgba(255,255,255,0.1)); padding:9px 18px; border-radius:8px; font-size:0.88rem; font-weight:600; cursor:pointer;">
                                    Cancel
                                </button>
                                <button type="submit" class="btn btn-primary" style="background:#c11b17; color:#fff; border:none; padding:9px 24px; font-size:0.88rem; font-weight:600; border-radius:8px; cursor:pointer; display:inline-flex; align-items:center; gap:8px; box-shadow:0 2px 8px rgba(193,27,23,0.35);">
                                    <i class="fas fa-check"></i> Save Changes
                                </button>
                            </div>
                        </div>

                    </div>
                </div>
            </form>
        </div>
    </div>



    <!-- View History Modal -->
    <div id="historyModal" class="modal">
        <div class="modal-content" style="width: 820px; max-width: 95%; max-height: 88vh; display: flex; flex-direction: column;">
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
                style="width: 820px; max-width: 94%; height: auto; background: #111; border: 1px solid #333; border-radius: 15px; padding: 25px;">
                <div class="modal-header">
                    <h2 id="promoModalTitle">Create Promotion</h2>
                    <span class="close" onclick="closePromoModal()">&times;</span>
                </div>
                <form id="promoForm" method="POST">
                    <input type="hidden" name="save_promo" value="1">
                    <input type="hidden" name="promo_id" id="promo_id">

                    <div class="form-group">
                        <label>Promo Name</label>
                        <input type="text" name="promo_name" id="promo_name" required placeholder="Summer Sale 2024"
                            style="width:100%; padding:10px; background:#1a1a1a; border:1px solid #333; color:#fff; border-radius:8px;">
                    </div>

                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:15px; margin-bottom:15px;">
                        <div class="form-group">
                            <label>Discount Type</label>
                            <select name="discount_type" id="discount_type" required onchange="toggleValueField()"
                                style="width:100%; padding:10px; background:#1a1a1a; border:1px solid #333; color:#fff; border-radius:8px;">
                                <option value="PERCENTAGE">Percentage</option>
                                <option value="FIXED">Fixed Amount</option>
                                <option value="PROMOTIONAL_PRICE">Promotional Price</option>
                                <option value="B1T1">Buy 1 Take 1</option>
                                <option value="ADD_NEW">Add new discount type...</option>
                            </select>
                        </div>
                        <div class="form-group" id="valueGroup">
                            <label id="valueLabel">Discount Value</label>
                            <input type="number" step="0.01" name="discount_value" id="discount_value"
                                style="width:100%; padding:10px; background:#1a1a1a; border:1px solid #333; color:#fff; border-radius:8px;">
                        </div>
                        <div class="form-group" id="newTypeGroup" style="display:none; margin-top:8px;">
                            <label>New Discount Type Name</label>
                            <input type="text" id="new_discount_type" placeholder="E.g. BuyXGetY or FlatPercentOnBundle"
                                style="width:100%; padding:10px; background:#1a1a1a; border:1px solid #333; color:#fff; border-radius:8px;">
                        </div>
                    </div>

                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:15px; margin-bottom:15px;">
                        <div class="form-group">
                            <label>Start Date & Time</label>
                            <div style="display:flex; gap:8px;">
                                <input type="date" name="start_date" id="start_date" required
                                    style="flex:1; padding:10px; background:#1a1a1a; border:1px solid #333; color:#fff; border-radius:8px;">
                                <input type="time" name="start_time" id="start_time" required
                                    style="width:130px; padding:10px; background:#1a1a1a; border:1px solid #333; color:#fff; border-radius:8px;">
                            </div>
                        </div>
                        <div class="form-group">
                            <label>End Date & Time</label>
                            <div style="display:flex; gap:8px;">
                                <input type="date" name="end_date" id="end_date" required
                                    style="flex:1; padding:10px; background:#1a1a1a; border:1px solid #333; color:#fff; border-radius:8px;">
                                <input type="time" name="end_time" id="end_time" required
                                    style="width:130px; padding:10px; background:#1a1a1a; border:1px solid #333; color:#fff; border-radius:8px;">
                            </div>
                        </div>
                    </div>

                    <div class="form-group" style="margin-bottom:15px;">
                        <label>Promo Description</label>
                        <textarea name="promo_description" id="promo_description" rows="3" placeholder="Brief description"
                            style="width:100%; padding:10px; background:#1a1a1a; border:1px solid #333; color:#fff; border-radius:8px;"></textarea>
                    </div>

                    <div class="form-group" style="margin-bottom:15px;">
                        <label>Promo Code (optional)</label>
                        <input type="text" name="promo_code" id="promo_code" placeholder="Optional promo code"
                            style="width:100%; padding:10px; background:#1a1a1a; border:1px solid #333; color:#fff; border-radius:8px;">
                    </div>

                    <div class="form-group" style="margin-bottom:15px;">
                        <label>Target Products (Check to include)</label>
                        <div style="margin-bottom: 8px; display: flex; gap: 10px;">
                            <input type="text" id="prodSearch" placeholder="Search products..." onkeyup="filterPromoProds()"
                                style="padding: 6px; font-size: 0.8rem; background:#1a1a1a; border:1px solid #333; color:#fff; border-radius:4px; flex:1;">
                            <button type="button" class="btn btn-sm" onclick="toggleAllPromoProds(true)">All</button>
                            <button type="button" class="btn btn-sm" onclick="toggleAllPromoProds(false)">None</button>
                        </div>
                        <div class="product-checklist" id="prodList"
                            style="max-height: 180px; overflow-y: auto; border: 1px solid #333; border-radius: 8px; padding: 10px; background: rgba(0,0,0,0.5);">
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
                                    <div class="promo-product-item" <?= $lockedAttr ?>
                                        data-active-promo-id="<?= htmlspecialchars($prod['active_promo_id'] ?? '') ?>"
                                        style="<?= $isLockedByPromo ? 'opacity:0.55;' : '' ?>">
                                        <label class="promo-prod-label" for="p<?= $prod['Product_ID'] ?>">
                                            <input type="checkbox" name="products[]" value="<?= $prod['Product_ID'] ?>"
                                                id="p<?= $prod['Product_ID'] ?>" class="promo-prod-check"
                                                data-active-promo-id="<?= htmlspecialchars($prod['active_promo_id'] ?? '') ?>"
                                                onchange="onPromoProdCheck(this)" <?= $isLockedByPromo ? 'disabled title="Already in an active promotion: ' . htmlspecialchars($prod['active_promo_name'] ?? '') . '"' : '' ?>>
                                            <div class="promo-prod-info" style="flex:1;">
                                                <div class="promo-prod-title">
                                                    <?= htmlspecialchars($prod['Brand'] . ' - ' . $prod['Product_Name']) ?>
                                                </div>
                                                <small style="color:#aaa;">₱<?= number_format($prod['Selling_Price'], 2) ?></small>
                                            </div>
                                            <div class="promo-meta-right">
                                                <div class="right-top">
                                                    <span class="stock-pill">Stock: <?= $prod['total_stock'] ?></span>
                                                    <div class="promo-badges"><?= implode(' ', $badges) ?></div>
                                                </div>
                                                <div class="right-qty"
                                                    style="display:flex;align-items:center;gap:6px;margin-top:6px;">
                                                    <label style="font-size:0.82rem;color:#bbb;white-space:nowrap;">Qty
                                                        Limit</label>
                                                    <input type="number" name="product_qty[<?= $prod['Product_ID'] ?>]"
                                                        id="qty<?= $prod['Product_ID'] ?>" value="1" min="1"
                                                        max="<?= max(1, (int) $prod['total_stock']) ?>" class="promo-qty-input"
                                                        disabled
                                                        style="width:74px;padding:5px 8px;background:#0f0f0f;border:1px solid #222;color:#fff;border-radius:6px;">
                                                </div>
                                            </div>
                                        </label>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="form-group" id="activeToggleRow">
                        <label style="display:flex;align-items:center;gap:10px;cursor:pointer;color:#888;font-size:0.9rem;">
                            <input type="checkbox" name="is_active" id="promo_is_active" checked style="width:auto;">
                            Promotion is active
                        </label>
                        <small id="expiredNotice" style="display:none;color:#e74c3c;font-size:0.82rem;margin-top:4px;">
                            <i class="fas fa-lock"></i> This promotion has expired and cannot be activated.
                        </small>
                    </div>

                    <div style="display: flex; gap: 10px; margin-top: 20px;">
                        <button type="button" class="btn" onclick="closePromoModal()"
                            style="flex: 1; background: #333; color: #fff;">Cancel</button>
                        <button type="submit" class="btn btn-primary" style="flex: 2;">Save Promotion</button>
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
            modal.style.display = 'block';
        }

        function closePromoModal() {
            document.getElementById('promoModal').style.display = 'none';
        }

        function scrollPromo(btn, dir) {
            const wrapper = btn.parentElement.querySelector('.promo-scroll-wrapper');
            if (wrapper) wrapper.scrollBy({ left: dir * 320, behavior: 'smooth' });
        }

        function toggleValueField() {
            const type = document.getElementById('discount_type').value;
            const valueGroup = document.getElementById('valueGroup');
            const valueLabel = document.getElementById('valueLabel');
            const valueInput = document.getElementById('discount_value');
            const newTypeGroup = document.getElementById('newTypeGroup');
            const newTypeInput = document.getElementById('new_discount_type');

            if (type === 'B1T1') {
                valueGroup.style.opacity = '0.6';
                valueInput.disabled = false;
                valueInput.required = true;
                valueInput.step = '0.01';
                valueInput.type = 'number';
                valueLabel.innerText = 'Promotional Price (₱)';
                newTypeGroup.style.display = 'none';
                // Snap all checked qty inputs to even
                document.querySelectorAll('.promo-prod-check:checked').forEach(cb => {
                    const qty = document.getElementById('qty' + cb.value);
                    if (qty) {
                        qty.min = 2;
                        qty.step = 2;
                        const v = parseInt(qty.value) || 0;
                        qty.value = v < 2 ? 2 : (v % 2 !== 0 ? v + 1 : v);
                    }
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
        }

        // Reset all qty inputs back to min=1 step=1 (non-B1T1 state)
        function _resetQtyInputs() {
            document.querySelectorAll('.promo-qty-input').forEach(qty => {
                qty.min = 1;
                qty.step = 1;
                const v = parseInt(qty.value) || 1;
                if (v < 1) qty.value = 1;
            });
        }

        function filterPromoProds() {
            const q = document.getElementById('prodSearch').value.toLowerCase();
            const items = document.querySelectorAll('.promo-product-item');
            items.forEach(item => {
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
                            qty.min = 2;
                            qty.step = 2;
                            qty.value = 2;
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
                    qty.min = 2;
                    qty.step = 2;
                    // Snap to even
                    const v = parseInt(qty.value) || 0;
                    qty.value = v < 2 ? 2 : (v % 2 !== 0 ? v + 1 : v);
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
        // When saving, validate and copy custom type
        const promoFormEl = document.getElementById('promoForm');
        if (promoFormEl) promoFormEl.addEventListener('submit', function (e) {
            const sel = document.getElementById('discount_type');
            const type = sel.value;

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
                    hidden.type = 'hidden'; hidden.name = 'discount_type'; hidden.id = 'discount_type_custom';
                    this.appendChild(hidden);
                }
                hidden.value = newType;
            }

            // Require at least one product for PROMOTIONAL_PRICE
            if (type === 'PROMOTIONAL_PRICE') {
                const checked = document.querySelectorAll('.promo-prod-check:checked');
                if (checked.length === 0) {
                    alert('Please select at least one product for Promotional Price.');
                    e.preventDefault(); return false;
                }
            }

            // B1T1: each selected product must have an even qty limit
            if (type === 'B1T1') {
                const checked = document.querySelectorAll('.promo-prod-check:checked');
                let valid = true;
                checked.forEach(cb => {
                    const qtyEl = document.getElementById('qty' + cb.value);
                    if (qtyEl) {
                        const q = parseInt(qtyEl.value) || 1;
                        if (q % 2 !== 0) { valid = false; }
                    }
                });
                if (!valid) {
                    alert('B1T1 promotion requires an EVEN quantity for every selected product (they must come in pairs).');
                    e.preventDefault(); return false;
                }
            }

            // Date/time required
            const sd = document.getElementById('start_date').value;
            const st = document.getElementById('start_time').value;
            const ed = document.getElementById('end_date').value;
            const et = document.getElementById('end_time').value;
            if (!sd || !ed || !st || !et) {
                if (!confirm('Start/End date and time must be set. Continue?')) {
                    e.preventDefault(); return false;
                }
            }

            // Final expired check — block submit if end is in past
            // Final expired check — block submit if end is in past
            // Final expired check — block submit if end is in past
            if (ed && et) {
                const endDT = new Date(ed + 'T' + et);
                if (endDT < new Date()) {
                    // Allow save (to store the record) but is_active will be 0 server-side
                }
            }
        });


        // Close modal when clicking outside
        window.onclick = function (event) {
            const promoModal = document.getElementById('promoModal');
            const adjustModal = document.getElementById('adjustModal');
            const historyModal = document.getElementById('historyModal');
            const addProductModal = document.getElementById('inventoryAddProductModal');

            if (event.target == promoModal) closePromoModal();
            if (event.target == adjustModal) closeAdjustModal();
            if (event.target == historyModal) closeHistoryModal();
            if (event.target == addProductModal) closeAddProductModal();
        }

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                const addProductModal = document.getElementById('inventoryAddProductModal');
                if (addProductModal && addProductModal.style.display === 'block') {
                    closeAddProductModal();
                }
            }
        });

        function markAsDamaged() {
            const qtyInput = document.getElementById('quantity');
            const qty = parseInt(qtyInput.value) || 0;
            if (qty <= 0) {
                showToast('Please enter a quantity to mark as damaged (must be > 0).', 'error');
                qtyInput.focus();
                return;
            }
            const notesInput = document.querySelector('#adjustForm input[name="notes"]');
            const existingNotes = notesInput.value.trim();
            if (!existingNotes) {
                showToast('Please enter the reason why this item is damaged.', 'error');
                notesInput.focus();
                return;
            }
            // Tag the notes with [DAMAGED PRODUCT]
            notesInput.value = '[DAMAGED PRODUCT]' + (existingNotes ? ' ' + existingNotes : '');
            // Set adjustment type to remove
            document.getElementById('adjustment_type').value = 'remove';
            // Submit form
            document.getElementById('adjustForm').submit();

        }
    </script>

    <?php if (false && $sod_missing): ?>
        <!-- Start of Day Required Modal -->
        <div id="sodModal" class="modal"
            style="display: block; position: fixed; z-index: 1000; right: 20px; bottom: 20px; left: auto; top: auto; width: auto; height: auto; overflow: visible; background: transparent; backdrop-filter: none; pointer-events: none;">
            <div class="modal-content"
                style="background-color: #fff; margin: 0; padding: 28px; border: none; width: 390px; max-width: calc(100vw - 40px); border-radius: 16px; text-align: center; box-shadow: 0 10px 40px rgba(0,0,0,0.3); animation: slideDown 0.4s cubic-bezier(0.18, 0.89, 0.32, 1.28); pointer-events: auto;">
                <div
                    style="background: #fff5f5; color: #c11b17; width: 80px; height: 80px; line-height: 80px; border-radius: 50%; font-size: 32px; margin: 0 auto 25px; border: 4px solid #fed7d7;">
                    <i class="fas fa-lock"></i>
                </div>
                <h2 style="margin-bottom: 15px; color: #2d3748; font-weight: 700;">Start of Day Required</h2>
                <p style="color: #4a5568; line-height: 1.6; margin-bottom: 30px; font-size: 16px;">
                    You must complete the <strong>Start of Day (SOD)</strong> inventory audit before you can perform any
                    stock adjustments or transactions.
                </p>
                <div style="display: flex; flex-direction: column; gap: 12px;">
                    <a href="audit.php?type=SOD" class="btn btn-primary"
                        style="background: #c11b17; color: #fff; padding: 14px; text-decoration: none; border-radius: 10px; font-weight: 600; display: block; border: none;">
                        <i class="fas fa-sun" style="margin-right: 8px;"></i> Complete SOD Now
                    </a>
                    <p style="font-size: 12px; color: #a0aec0; margin-top: 10px;">If submitted by staff, Admin approval is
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
        style="display:none; position:fixed; z-index:999999; left:0; top:0; width:100%; height:100%; overflow:auto; background:rgba(0,0,0,0.7); backdrop-filter:blur(5px);">
        <div class="modal-content"
            style="background:var(--bg-card, #1e1e2e); margin:3% auto; padding:28px 32px; width:70%; max-width:900px; border-radius:12px; box-shadow:0 8px 40px rgba(0,0,0,0.6); position:relative;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:20px;">
                <div>
                    <h2 style="margin:0; font-size:1.4em;" id="addProductModalTitle">Add New Product / Add Stock</h2>
                    <small id="addProductModalSubtitle" style="opacity:.6;">Enter a barcode to begin. If it already
                        exists, fields will be auto-filled.</small>
                </div>
                <span onclick="closeAddProductModal()"
                    style="cursor:pointer; font-size:1.6em; line-height:1; opacity:.7;">&times;</span>
            </div>

            <form method="POST" id="addProductForm" style="margin-top:0;"
                onsubmit="return validateInventoryProductAdd();">
                <input type="hidden" name="action" value="add_product">

                <!-- ── SECTION 1: PRODUCT INFO ─────────────────────────────────── -->
                <div
                    style="background:rgba(255,255,255,0.04); border-radius:8px; padding:16px 20px; margin-bottom:20px;">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px;">
                        <strong style="font-size:.95em; text-transform:uppercase; letter-spacing:.5px; opacity:.7;">
                            Product Information</strong>
                        <span id="productLockBadge"
                            style="display:none; background:#e74c3c; color:#fff; font-size:.72em; padding:2px 10px; border-radius:20px; font-weight:600;">🔒
                            Locked – Existing Product</span>
                    </div>
                    <div style="display:grid; grid-template-columns:1fr 1fr; gap:14px;">
                        <div class="form-group"><label>Product Name</label>
                            <input type="text" name="product_name" id="f_product_name" required class="form-control"
                                placeholder="e.g. Air Max 97">
                        </div>
                        <div class="form-group"><label>Brand</label>
                            <input type="text" name="brand" id="f_brand" required class="form-control"
                                placeholder="e.g. Nike">
                        </div>
                        <div class="form-group"><label>Category <span style="color:#e74c3c;">*</span></label>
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
                        <div class="form-group"><label>Supplier <span style="color:#e74c3c;">*</span></label>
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
                                    placeholder="Enter new supplier name" class="form-control"
                                    style="margin-bottom:6px;">
                                <div style="display:grid; grid-template-columns:1fr 1fr; gap:6px; margin-bottom:6px;">
                                    <input type="text" name="new_supplier_contact" id="new_supplier_contact"
                                        placeholder="Contact Number (opt)" class="form-control">
                                    <input type="email" name="new_supplier_email" id="new_supplier_email"
                                        placeholder="Email (opt)" class="form-control">
                                </div>
                                <input type="text" name="new_supplier_address" id="new_supplier_address"
                                    placeholder="Address (opt)" class="form-control">
                            </div>
                        </div>
                        <div class="form-group"><label>Cost Price (₱)</label>
                            <input type="number" step="0.01" name="cost_price" id="f_cost_price" required
                                class="form-control" placeholder="0.00" oninput="checkPriceComparison()">
                        </div>
                        <div class="form-group"><label>Selling Price (₱)</label>
                            <input type="number" step="0.01" name="selling_price" id="f_selling_price" required
                                class="form-control" placeholder="0.00" oninput="checkPriceComparison()">
                            <small id="price_comparison_msg" style="display:block; margin-top:4px; font-size:0.8em;"></small>
                        </div>
                        <div class="form-group"><label>Product Model Image <small
                                    style="opacity:.6;">(URL)</small></label>
                            <input type="url" name="product_image_url" id="f_product_image_url" class="form-control"
                                placeholder="https://example.com/model.jpg">
                        </div>
                    </div>
                </div>

                <!-- ── SECTION 2: VARIANTS ──────────────────────────────────────── -->
                <div style="background:rgba(255,255,255,0.04); border-radius:8px; padding:14px 16px; margin-top:10px;">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px;">
                        <strong style="font-size:.92em; text-transform:uppercase; letter-spacing:.5px; opacity:.7;">🎨
                            Variants</strong>
                        <button type="button" onclick="addVariantRow()"
                            style="background:#c0392b; color:#fff; border:none; border-radius:6px; padding:5px 14px; font-size:.82em; cursor:pointer;">+
                            Add Variant</button>
                    </div>

                    <div style="width:100%; overflow:hidden;">
                        <table style="width:100%; table-layout:fixed; border-collapse:collapse; font-size:.82em;" id="variantTable">
                            <thead>
                                <tr style="border-bottom:1px solid rgba(255,255,255,0.1); text-align:left;">
                                    <th style="width:23%; padding:6px 4px;">Barcode <span style="color:#e74c3c;">*</span></th>
                                    <th style="width:16%; padding:6px 4px;">Size <span style="color:#e74c3c;">*</span></th>
                                    <th style="width:18%; padding:6px 4px;">Color <span style="color:#e74c3c;">*</span></th>
                                    <th style="width:10%; padding:6px 4px;">Qty <span style="color:#e74c3c;">*</span></th>
                                    <th style="width:27%; padding:6px 4px;">Variant Image (URL)</th>
                                    <th style="width:6%; padding:6px 2px; text-align:center;"></th>
                                </tr>
                            </thead>
                            <tbody id="variantTableBody"></tbody>
                        </table>
                    </div>
                </div>

                <div style="margin-top:20px; display:flex; justify-content:flex-end; gap:10px;">
                    <button type="submit" class="btn btn-primary product"
                        style="padding:10px 24px; font-weight:600;">Save</button>
                    <button type="button" onclick="closeAddProductModal()" class="btn btn-secondary"
                        style="padding:10px 20px;">Close</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        // ── Size / Color data from PHP ─────────────────────────────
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

        // Category name → type mapping
        var catTypeMap = <?php
            $catMap = [];
            foreach ($categories as $cat) {
                $name = strtolower(trim($cat['Category_Name']));
                if (strpos($name, 'sock') !== false) {
                    $catMap[(string)$cat['Category_ID']] = 'socks';
                } elseif ($name === 'jersey') {
                    $catMap[(string)$cat['Category_ID']] = 'jersey';
                } elseif ($name === 'bag') {
                    $catMap[(string)$cat['Category_ID']] = 'bag';
                } elseif ($name === 'shoes' || $name === 'slides') {
                    $catMap[(string)$cat['Category_ID']] = 'numeric';
                } else {
                    $catMap[(string)$cat['Category_ID']] = 'all';
                }
            }
            echo json_encode($catMap);
        ?>;

        var variantRowCount = 0;
        var productLocked = false;
        var currentCategoryType = 'all'; // tracks current selected category type for Add modal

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
            rows.forEach(function(row) {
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
            opts.forEach(function(o) {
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
            if (catType === 'socks') {
                sizeTd.innerHTML = buildOneSizeHtml('variants[' + idx + '][size_id]');
            } else {
                var opts = getSizeOptionsForCategory(catType);
                sizeTd.innerHTML = buildSelectHtml('variants[' + idx + '][size_id]', opts, 'Size', true);
            }
        }

        function buildSelectHtml(name, options, addNewLabel, required) {
            var r = required ? 'required' : '';
            var html = '<select name="' + name + '" ' + r + ' class="form-control" style="width:100%; height:32px; font-size:0.82rem; padding:3px 5px; box-sizing:border-box;" onchange="handleVariantSelectChange(this)">';
            html += '<option value="" disabled selected>--</option>';
            options.forEach(function (o) { html += '<option value="' + o.id + '">' + o.label + '</option>'; });
            html += '<option value="ADD_NEW">+ ' + addNewLabel + '</option>';
            html += '</select>';
            html += '<input type="text" name="' + name.replace('_id]', '_new]') + '" placeholder="New ' + addNewLabel + '" class="form-control add-new-input" style="display:none;margin-top:4px;width:100%;height:30px;font-size:0.8rem;padding:2px 5px;box-sizing:border-box;">';
            return html;
        }

        function handleVariantSelectChange(sel) {
            var next = sel.nextElementSibling;
            if (!next) return;
            if (sel.value === 'ADD_NEW') { next.style.display = 'block'; next.required = true; }
            else { next.style.display = 'none'; next.required = false; next.value = ''; }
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

            var tr = document.createElement('tr');
            tr.id = 'vrow_' + idx;
            tr.style.borderBottom = '1px solid rgba(255,255,255,0.06)';
            tr.innerHTML =
                '<td style="padding:4px 4px;">' +
                '<input type="text" name="variants[' + idx + '][barcode]" required class="form-control variant-barcode" style="width:100%; height:32px; font-size:0.82rem; padding:3px 6px; box-sizing:border-box;" value="' + (p.barcode || '') + '"' + (p.locked ? ' readonly style="width:100%; height:32px; font-size:0.82rem; padding:3px 6px; box-sizing:border-box; background:rgba(255,255,255,0.05);"' : '') + ' onblur="lookupVariantBarcode(this,' + idx + ')">' +
                '<span id="vrow_status_' + idx + '" style="font-size:.72em; display:block; line-height:1.2; margin-top:2px;"></span>' +
                '</td>' +
                '<td style="padding:4px 4px;">' + sizeHtml + '</td>' +
                '<td style="padding:4px 4px;">' + colorHtml + '</td>' +
                '<td style="padding:4px 4px;"><input type="number" name="variants[' + idx + '][quantity]" required min="1" class="form-control" style="width:100%; height:32px; font-size:0.82rem; padding:3px 6px; box-sizing:border-box;" value="' + (p.quantity || '') + '"></td>' +
                '<td style="padding:4px 4px;"><input type="url" name="variants[' + idx + '][variant_image_url]" class="form-control" style="width:100%; height:32px; font-size:0.82rem; padding:3px 6px; box-sizing:border-box;" placeholder="https://" value="' + (p.image || '') + '"></td>' +
                '<td style="padding:4px 2px; text-align:center; vertical-align:middle;">' +
                '<button type="button" onclick="removeVariantRow(' + idx + ')" title="Remove" style="background:transparent;border:none;color:#e74c3c;font-size:1.1em;cursor:pointer;padding:0;">✕</button>' +
                '</td>';

            document.getElementById('variantTableBody').appendChild(tr);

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
        }

        function openAddProductModal() {
            var modal = document.getElementById('inventoryAddProductModal');
            if (modal) {
                modal.style.display = 'block';
                document.body.style.overflow = 'hidden';
                var tbody = document.getElementById('variantTableBody');
                if (tbody && tbody.children.length === 0) {
                    addVariantRow();
                }
            }
        }

        function lookupVariantBarcode(input, idx) {
            var bc = input.value.trim();
            if (!bc) return;
            var statusEl = document.getElementById('vrow_status_' + idx);
            if (statusEl) statusEl.innerHTML = '<span style="color:#f39c12;">🔍 Looking up…</span>';

            fetch('check_barcode.php?barcode=' + encodeURIComponent(bc))
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    if (res.found) {
                        var d = res.data;
                        var row = document.getElementById('vrow_' + idx);

                        // Fill and lock size/color
                        var sSel = row.querySelector('[name="variants[' + idx + '][size_id]"]');
                        var cSel = row.querySelector('[name="variants[' + idx + '][color_id]"]');
                        if (sSel) { sSel.value = d.Size_ID; sSel.disabled = true; }
                        if (cSel) { cSel.value = d.Color_ID; cSel.disabled = true; }

                        // Fill variant image
                        var imgInput = row.querySelector('[name="variants[' + idx + '][variant_image_url]"]');
                        if (imgInput && d.Image) imgInput.value = d.Image;

                        // Lock barcode
                        input.readOnly = true;
                        input.style.background = 'rgba(255,255,255,0.05)';

                        if (statusEl) statusEl.innerHTML = '<span style="color:#2ecc71;">✔ Found – Stock: ' + d.Current_Stock + '</span>';

                        // Fill product info if not already locked
                        if (!productLocked) {
                            fillAndLockProductInfo(d);
                        }
                    } else {
                        if (statusEl) statusEl.innerHTML = '<span style="color:#3498db;">✦ New variant</span>';
                        // Unlock product fields if this was the only row
                        unlockProductInfoIfClear();
                    }
                })
                .catch(function () { if (statusEl) statusEl.innerHTML = ''; });
        }

        function fillAndLockProductInfo(d) {
            productLocked = true;
            var fields = {
                'f_product_name': d.Product_Name,
                'f_brand': d.Brand,
                'f_cost_price': d.Cost_Price,
                'f_selling_price': d.Selling_Price,
                'f_product_image_url': d.Image_Path || ''
            };
            Object.keys(fields).forEach(function (id) {
                var el = document.getElementById(id);
                if (el) { el.value = fields[id] || ''; el.readOnly = true; el.style.background = 'rgba(255,255,255,0.05)'; }
            });
            // Set category
            var catSel = document.getElementById('inv_p_category');
            if (catSel && d.Category_ID) {
                catSel.value = d.Category_ID;
                catSel.disabled = true;
                onAddCategoryChange(catSel);
            }

            // Set supplier if available
            var supSel = document.getElementById('inv_p_supplier');
            if (supSel && d.Supplier_ID) { supSel.value = d.Supplier_ID; supSel.disabled = true; }

            document.getElementById('productLockBadge').style.display = 'inline-block';
        }

        function unlockProductInfoIfClear() {
            // Only unlock if no variant row has a found barcode
            var statuses = document.querySelectorAll('[id^="vrow_status_"]');
            var anyFound = false;
            statuses.forEach(function (s) { if (s.innerHTML.indexOf('Found') >= 0) anyFound = true; });
            if (!anyFound && productLocked) {
                productLocked = false;
                ['f_product_name', 'f_brand', 'f_cost_price', 'f_selling_price', 'f_product_image_url'].forEach(function (id) {
                    var el = document.getElementById(id);
                    if (el) { el.readOnly = false; el.style.background = ''; }
                });
                var catSel = document.getElementById('inv_p_category');
                if (catSel) {
                    catSel.disabled = false;
                    onAddCategoryChange(catSel);
                }
                var supSel = document.getElementById('inv_p_supplier');
                if (supSel) { supSel.disabled = false; }
                document.getElementById('productLockBadge').style.display = 'none';
            }
        }

        function closeAddProductModal() {
            var modal = document.getElementById('inventoryAddProductModal');
            var form = document.getElementById('addProductForm');
            var tbody = document.getElementById('variantTableBody');

            if (form) form.reset();
            if (tbody) tbody.innerHTML = '';

            variantRowCount = 0; productLocked = false;
            currentCategoryType = 'all';
            ['f_product_name', 'f_brand', 'f_cost_price', 'f_selling_price', 'f_product_image_url'].forEach(function (id) {
                var el = document.getElementById(id);
                if (el) { el.readOnly = false; el.style.background = ''; }
            });

            var catSel = document.getElementById('inv_p_category');
            if (catSel) catSel.disabled = false;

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

            if (modal) modal.style.display = 'none';
            document.body.style.overflow = 'auto';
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
            if (selectElem.value === 'ADD_NEW') {
                if (groupElem) groupElem.style.display = 'block';
                if (nameInput) { nameInput.required = true; nameInput.focus(); }
            } else {
                if (groupElem) groupElem.style.display = 'none';
                if (nameInput) { nameInput.required = false; nameInput.value = ''; }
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
            }

            var costInput = document.getElementById('f_cost_price');
            var sellingInput = document.getElementById('f_selling_price');
            var cost = parseFloat(costInput ? costInput.value : 0) || 0;
            var selling = parseFloat(sellingInput ? sellingInput.value : 0) || 0;
            var isFreebie = isFreebieCategorySelected();

            if (cost <= 0 && !productLocked) {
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

            // Re-enable all disabled inputs/selects so the browser transmits their values in $_POST
            if (form) {
                var disabledEls = form.querySelectorAll(':disabled');
                disabledEls.forEach(function (el) {
                    el.disabled = false;
                });
            }

            return true;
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
                    }, 800);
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

            var rows = Array.from(tbody.querySelectorAll('tr')).filter(function(r) {
                return !r.classList.contains('no-live-match-row');
            });
            var visibleCount = 0;

            rows.forEach(function(row) {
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

            var rows = Array.from(tbody.querySelectorAll('tr')).filter(function(r) {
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
            table.querySelectorAll('.sort-icon').forEach(function(icon) {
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

            rows.sort(function(a, b) {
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

            rows.forEach(function(row) {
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
                inputs.forEach(function(inp) {
                    inp.value = '';
                });
            }
        }
        window.checkEditNewOption = checkEditNewOption;
    </script>

</body>

</html>