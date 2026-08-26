<?php
session_start();
if (!isset($_SESSION['User_id'])) {
    header("Location: login.php");
    exit;
}

require_once "config.php";
$db = new Database();
$conn = $db->getConnection();
$conn->exec("CREATE TABLE IF NOT EXISTS variant_images (
    Image_ID INT AUTO_INCREMENT PRIMARY KEY,
    Variant_ID INT NOT NULL,
    Image_Path VARCHAR(500) NOT NULL,
    Sort_Order INT DEFAULT 0,
    Created_At TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (Variant_ID) REFERENCES product_variants(Variant_ID) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

$User_id = $_SESSION['User_id'];
$Role = $_SESSION['Role'] ?? 'ADMIN';

// Only ADMIN and INVENTORY_STAFF can adjust
if ($Role != 'INVENTORY_STAFF' && $Role != 'ADMIN') {
    header("Location: dashboard.php");
    exit;
}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $variant_id = intval($_POST['variant_id'] ?? 0);
    $adjustment_type = $_POST['adjustment_type'] ?? '';
    $quantity = intval($_POST['quantity'] ?? 0);
    $notes = trim($_POST['notes'] ?? '');
    $action_type = $_POST['action_type'] ?? ''; // Added to distinguish if it's general save

    // Information edits
    $edit_product_name = trim($_POST['edit_product_name'] ?? '');
    $edit_sku = trim($_POST['edit_sku'] ?? '');
    $edit_product_image_url = trim($_POST['edit_product_image_url'] ?? '');
    $edit_variant_image_url = trim($_POST['edit_variant_image_url'] ?? '');
    $edit_color_name = trim($_POST['edit_color_name'] ?? '');

    // Only allow "remove" and "set"
    if (!in_array($adjustment_type, ['remove', 'set'])) {
        header("Location: inventory.php?error=" . urlencode("Only Remove and Set adjustments are allowed."));
        exit;
    }

    if (empty($variant_id)) {
        header("Location: inventory.php?error=" . urlencode("Invalid adjustment data."));
        exit;
    }

    try {
        $conn->beginTransaction();

        // ── Info Updates ──────────────────────────────────────
        // Find the Product_ID for this variant
        $stmtProd = $conn->prepare("SELECT Product_ID, Size_ID, Color_ID FROM product_variants WHERE Variant_ID = ?");
        $stmtProd->execute([$variant_id]);
        $variantRow = $stmtProd->fetch(PDO::FETCH_ASSOC);
        $prod_id = $variantRow ? $variantRow['Product_ID'] : null;

        // 1. Resolve Category
        $edit_category_id = $_POST['edit_category_id'] ?? '';
        if ($edit_category_id === 'ADD_NEW') {
            $new_cat_name = trim($_POST['edit_new_category'] ?? '');
            if ($new_cat_name !== '') {
                $catCheck = $conn->prepare("SELECT Category_ID FROM category WHERE Category_Name = ? LIMIT 1");
                $catCheck->execute([$new_cat_name]);
                $foundCat = $catCheck->fetchColumn();
                if ($foundCat) {
                    $edit_category_id = (int) $foundCat;
                } else {
                    $conn->prepare("INSERT INTO category (Category_Name) VALUES (?)")->execute([$new_cat_name]);
                    $edit_category_id = (int) $conn->lastInsertId();
                }
            } else {
                $edit_category_id = null;
            }
        } elseif ($edit_category_id !== '') {
            $edit_category_id = (int) $edit_category_id;
        } else {
            $edit_category_id = null;
        }

        // 2. Resolve Size
        $edit_size_id = $_POST['edit_size_id'] ?? '';
        if ($edit_size_id === 'ADD_NEW') {
            $new_size_name = trim($_POST['edit_new_size'] ?? '');
            if ($new_size_name !== '') {
                $sizeCheck = $conn->prepare("SELECT Size_ID FROM sizes WHERE Size = ? LIMIT 1");
                $sizeCheck->execute([$new_size_name]);
                $foundSize = $sizeCheck->fetchColumn();
                if ($foundSize) {
                    $edit_size_id = (int) $foundSize;
                } else {
                    $conn->prepare("INSERT INTO sizes (Size, Size_Unit) VALUES (?, 'US')")->execute([$new_size_name]);
                    $edit_size_id = (int) $conn->lastInsertId();
                }
            } else {
                $edit_size_id = null;
            }
        } elseif ($edit_size_id !== '') {
            $edit_size_id = (int) $edit_size_id;
        } else {
            $edit_size_id = null;
        }

        // 3. Resolve Color
        $edit_color_id = $_POST['edit_color_id'] ?? '';
        if ($edit_color_id === 'ADD_NEW') {
            $new_color_name = trim($_POST['edit_new_color'] ?? '');
            if ($new_color_name !== '') {
                $colCheck = $conn->prepare("SELECT Color_ID FROM colors WHERE Color_Name = ? LIMIT 1");
                $colCheck->execute([$new_color_name]);
                $foundCol = $colCheck->fetchColumn();
                if ($foundCol) {
                    $edit_color_id = (int) $foundCol;
                } else {
                    $conn->prepare("INSERT INTO colors (Color_Name) VALUES (?)")->execute([$new_color_name]);
                    $edit_color_id = (int) $conn->lastInsertId();
                }
            } else {
                $edit_color_id = null;
            }
        } elseif ($edit_color_id !== '') {
            $edit_color_id = (int) $edit_color_id;
        } else {
            $edit_color_id = null;
        }

        // 4. Resolve Supplier
        $edit_supplier_id = $_POST['edit_supplier_id'] ?? '';
        if ($edit_supplier_id === 'ADD_NEW') {
            $new_sup_name = trim($_POST['edit_new_supplier_name'] ?? '');
            $new_sup_contact = trim($_POST['edit_new_supplier_contact'] ?? '');
            $new_sup_email = trim($_POST['edit_new_supplier_email'] ?? '');
            $new_sup_address = trim($_POST['edit_new_supplier_address'] ?? '');
            if ($new_sup_name !== '') {
                $supCheck = $conn->prepare("SELECT Supplier_ID FROM supplier WHERE Supplier_Name = ? LIMIT 1");
                $supCheck->execute([$new_sup_name]);
                $foundSup = $supCheck->fetchColumn();
                if ($foundSup) {
                    $edit_supplier_id = (int) $foundSup;
                } else {
                    $conn->prepare("INSERT INTO supplier (Supplier_Name, Contact_Number, Email, Address, Is_Active) VALUES (?, ?, ?, ?, 1)")
                        ->execute([$new_sup_name, $new_sup_contact, $new_sup_email, $new_sup_address]);
                    $edit_supplier_id = (int) $conn->lastInsertId();
                }
            } else {
                $edit_supplier_id = null;
            }
        } elseif ($edit_supplier_id !== '') {
            $edit_supplier_id = (int) $edit_supplier_id;
        } else {
            $edit_supplier_id = null;
        }

        // 5. Update Product Table
        if ($prod_id) {
            $prodUpdates = [];
            $prodParams = [];
            if ($edit_product_name !== '') {
                $prodUpdates[] = "Product_Name = ?";
                $prodParams[] = $edit_product_name;
            }
            if ($edit_category_id !== null) {
                $prodUpdates[] = "Category_ID = ?";
                $prodParams[] = $edit_category_id;
            }
            if ($edit_product_image_url !== '') {
                $prodUpdates[] = "Image_Path = ?";
                $prodParams[] = $edit_product_image_url;
            }
            if (!empty($prodUpdates)) {
                $prodParams[] = $prod_id;
                $conn->prepare("UPDATE products SET " . implode(", ", $prodUpdates) . " WHERE Product_ID = ?")->execute($prodParams);
            }
        }

        // 6. Update Product_Variants Table
        $varUpdates = [];
        $varParams = [];
        if ($edit_size_id !== null) {
            $varUpdates[] = "Size_ID = ?";
            $varParams[] = $edit_size_id;
        }
        if ($edit_color_id !== null) {
            $varUpdates[] = "Color_ID = ?";
            $varParams[] = $edit_color_id;
        }
        if ($edit_sku !== '') {
            $varUpdates[] = "SKU = ?";
            $varParams[] = $edit_sku;
        }
        if ($edit_variant_image_url !== '') {
            $varUpdates[] = "Image = ?";
            $varParams[] = $edit_variant_image_url;
        }
        if (!empty($varUpdates)) {
            $varParams[] = $variant_id;
            $conn->prepare("UPDATE product_variants SET " . implode(", ", $varUpdates) . " WHERE Variant_ID = ?")->execute($varParams);
        }

        $current_stock = 0;
        $new_stock = 0;

        // Handle stock adjustment only if quantity > 0
        if ($quantity > 0) {
            // Get current stock
            $stmt = $conn->prepare("SELECT Quantity_In_Stock FROM inventory WHERE Variant_ID = ?");
            $stmt->execute([$variant_id]);
            $current = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$current) {
                // Create inventory record if it doesn't exist
                $conn->prepare("INSERT INTO inventory (Variant_ID, Quantity_In_Stock) VALUES (?, 0)")->execute([$variant_id]);
                $current_stock = 0;
            } else {
                $current_stock = intval($current['Quantity_In_Stock']);
            }

            // Calculate new stock
            if ($adjustment_type === 'remove') {
                $new_stock = $current_stock - $quantity;
            } else { // set
                $new_stock = $quantity;
            }

            // Prevent negative stock
            if ($new_stock < 0) {
                $new_stock = 0;
            }

            // Update inventory
            $conn->prepare("
                UPDATE inventory
                SET Quantity_In_Stock = ?, Last_Updated = CURRENT_TIMESTAMP
                WHERE Variant_ID = ?
            ")->execute([$new_stock, $variant_id]);

            // ── Record in transaction table ──────────────────────────────────────
            $trans_number = generateActivityNumber($conn);
            $adj_label = strtoupper($adjustment_type); // REMOVE or SET
            // Ensure damaged tag for adjustments
            if ($quantity > 0 && !preg_match('/\[DAMAGED PRODUCT\]/i', $notes)) {
                $notes = trim('[DAMAGED PRODUCT] ' . $notes);
            }
            $trans_notes = "[ADJUSTMENT – $adj_label] Prev: $current_stock → New: $new_stock" . ($notes ? ". Note: $notes" : '');

            $stmt = $conn->prepare("
                INSERT INTO activity
                (Activity_Type, Activity_Number, Processed_By, Supplier_ID, Status, Notes)
                VALUES ('ADJUSTMENT', ?, ?, ?, 'COMPLETED', ?)
            ");
            $stmt->execute([$trans_number, $User_id, $edit_supplier_id, $trans_notes]);
            $Activity_ID = $conn->lastInsertId();

            // ── Record in activity_details table ──────────────────────────────
            // Quantity stored is the absolute change value (can be negative for remove)
            $qty_change = $new_stock - $current_stock; // negative when removing

            $stmt = $conn->prepare("
                INSERT INTO activity_details
                (Activity_ID, Variant_ID, Quantity, Previous_Stock, New_Stock, Unit_Price)
                VALUES (?, ?, ?, ?, ?, 0)
            ");
            $stmt->execute([$Activity_ID, $variant_id, $qty_change, $current_stock, $new_stock]);
        } elseif ($edit_supplier_id !== null) {
            // Quantity is 0 but Supplier was updated - log in activity so it persists
            $trans_number = generateActivityNumber($conn);
            $stmt = $conn->prepare("
                INSERT INTO activity
                (Activity_Type, Activity_Number, Processed_By, Supplier_ID, Status, Notes)
                VALUES ('ADJUSTMENT', ?, ?, ?, 'COMPLETED', ?)
            ");
            $stmt->execute([$trans_number, $User_id, $edit_supplier_id, "[INFO UPDATE] Supplier updated via Edit Modal."]);
            $Activity_ID = $conn->lastInsertId();

            $stmtCur = $conn->prepare("SELECT Quantity_In_Stock FROM inventory WHERE Variant_ID = ?");
            $stmtCur->execute([$variant_id]);
            $curStk = (int) ($stmtCur->fetchColumn() ?: 0);

            $stmt = $conn->prepare("
                INSERT INTO activity_details
                (Activity_ID, Variant_ID, Quantity, Previous_Stock, New_Stock, Unit_Price)
                VALUES (?, ?, 0, ?, ?, 0)
            ");
            $stmt->execute([$Activity_ID, $variant_id, $curStk, $curStk]);
        }

        // ── Handle variant images upload ─────────────────────────────────────
        $uploaded_images = [];
        if (isset($_FILES['variant_images']) && is_array($_FILES['variant_images']['name'])) {
            $allowed_types = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
            $max_size = 5 * 1024 * 1024; // 5MB
            $upload_dir = __DIR__ . '/uploads/products/variants/';
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0755, true);
            }

            $file_count = count($_FILES['variant_images']['name']);
            for ($f = 0; $f < $file_count; $f++) {
                if ($_FILES['variant_images']['error'][$f] !== UPLOAD_ERR_OK)
                    continue;
                if (!in_array($_FILES['variant_images']['type'][$f], $allowed_types))
                    continue;
                if ($_FILES['variant_images']['size'][$f] > $max_size)
                    continue;

                $file_ext = pathinfo($_FILES['variant_images']['name'][$f], PATHINFO_EXTENSION);
                $file_name = 'variant_' . $variant_id . '_' . time() . '_' . $f . '.' . $file_ext;
                $file_path = $upload_dir . $file_name;

                if (move_uploaded_file($_FILES['variant_images']['tmp_name'][$f], $file_path)) {
                    $uploaded_images[] = 'uploads/products/variants/' . $file_name;
                }
            }
        }

        // ── Handle additional image URLs submitted via inputs ─────────────────
        $extra_urls = [];
        if (isset($_POST['additional_image_urls'])) {
            $raw_urls = $_POST['additional_image_urls'];
            if (is_array($raw_urls)) {
                foreach ($raw_urls as $u) {
                    $u = trim($u);
                    if ($u !== '' && filter_var($u, FILTER_VALIDATE_URL))
                        $extra_urls[] = $u;
                }
            } else if (is_string($raw_urls)) {
                $lines = preg_split('/\r\n|\r|\n/', $raw_urls);
                foreach ($lines as $u) {
                    $u = trim($u);
                    if ($u !== '' && filter_var($u, FILTER_VALIDATE_URL))
                        $extra_urls[] = $u;
                }
            }
        }

        $all_new_images = array_values(array_unique(array_merge($uploaded_images, $extra_urls)));

        if (!empty($all_new_images)) {
            // Get max sort order
            $maxSort = $conn->prepare("SELECT COALESCE(MAX(Sort_Order), -1) + 1 FROM variant_images WHERE Variant_ID = ?");
            $maxSort->execute([$variant_id]);
            $sortStart = (int) $maxSort->fetchColumn();

            $insertStmt = $conn->prepare("INSERT INTO variant_images (Variant_ID, Image_Path, Sort_Order) VALUES (?, ?, ?)");
            foreach ($all_new_images as $idx => $imgPath) {
                $insertStmt->execute([$variant_id, $imgPath, $sortStart + $idx]);
            }
        }

        $conn->commit();

        if ($quantity > 0) {
            $change = $new_stock - $current_stock;
            $change_text = $change >= 0 ? "+$change" : "$change";
            $msg = "Stock adjusted successfully! ($current_stock → $new_stock | $change_text)";
            if (!empty($uploaded_images))
                $msg .= " and " . count($uploaded_images) . " images uploaded.";
            header("Location: inventory.php?success=" . urlencode($msg));
        } else {
            if ($action_type === 'save_all' || $edit_sku !== '' || $edit_product_name !== '') {
                $msg = "Variant information updated successfully!";
                if (!empty($uploaded_images))
                    $msg .= " (" . count($uploaded_images) . " additional images uploaded.)";
            } else {
                $msg = empty($uploaded_images) ? "No changes were made." : count($uploaded_images) . " images uploaded successfully.";
            }
            header("Location: inventory.php?success=" . urlencode($msg));
        }
        exit;

    } catch (Exception $e) {
        $conn->rollBack();
        header("Location: inventory.php?error=" . urlencode($e->getMessage()));
        exit;
    }
}

// If not POST, redirect back
header("Location: inventory.php");
exit;
?>