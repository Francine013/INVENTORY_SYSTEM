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

/**
 * Deduct a quantity from the supplier_inventory rows that actually hold stock for a
 * variant. Prefers the given (user-selected) supplier when it holds stock; any
 * remainder is taken from the other stock-holding suppliers (largest first) so the
 * supplier ledger total always matches the on-hand inventory total.
 *
 * @param PDO      $conn                Active database connection
 * @param int      $variantId           Variant being adjusted
 * @param int|null $preferredSupplierId Supplier chosen in the modal (or null)
 * @param int      $qty                 Quantity to remove from the ledger
 */
function deductSupplierLedger(PDO $conn, int $variantId, ?int $preferredSupplierId, int $qty, bool $selectedSupplierOnly = false): void
{
    if ($qty <= 0) {
        return;
    }

    if ($selectedSupplierOnly) {
        if (!$preferredSupplierId) {
            throw new Exception('Select a supplier before deducting stock.');
        }

        $selectedStockStmt = $conn->prepare("SELECT Quantity FROM supplier_inventory WHERE Variant_ID = ? AND Supplier_ID = ? FOR UPDATE");
        $selectedStockStmt->execute([$variantId, $preferredSupplierId]);
        $selectedStock = $selectedStockStmt->fetchColumn();
        if ($selectedStock === false) {
            throw new Exception('The selected supplier has no stock record for this variant.');
        }
        if ((int) $selectedStock < $qty) {
            throw new Exception('The selected supplier has only ' . (int) $selectedStock . ' unit(s) of this variant available.');
        }

        $selectedDeductStmt = $conn->prepare("UPDATE supplier_inventory SET Quantity = Quantity - ?, Last_Updated = CURRENT_TIMESTAMP WHERE Variant_ID = ? AND Supplier_ID = ? AND Quantity >= ?");
        $selectedDeductStmt->execute([$qty, $variantId, $preferredSupplierId, $qty]);
        if ($selectedDeductStmt->rowCount() !== 1) {
            throw new Exception('Unable to deduct stock from the selected supplier ledger.');
        }
        return;
    }

    $ensureStmt = $conn->prepare("
        INSERT INTO supplier_inventory (Variant_ID, Supplier_ID, Quantity)
        VALUES (?, ?, 0)
        ON DUPLICATE KEY UPDATE Quantity = Quantity, Last_Updated = CURRENT_TIMESTAMP
    ");
    $reduceStmt = $conn->prepare("
        UPDATE supplier_inventory
        SET Quantity = GREATEST(0, Quantity - ?), Last_Updated = CURRENT_TIMESTAMP
        WHERE Variant_ID = ? AND Supplier_ID = ?
    ");

    // Always keep a row for the preferred supplier (even at 0) so the user's
    // selection stays visible in the supplier breakdown.
    if ($preferredSupplierId) {
        $ensureStmt->execute([$variantId, $preferredSupplierId]);
    }

    $holdersStmt = $conn->prepare("
        SELECT Supplier_ID, Quantity
        FROM supplier_inventory
        WHERE Variant_ID = ? AND Quantity > 0
        ORDER BY Quantity DESC, Supplier_ID ASC
    ");
    $holdersStmt->execute([$variantId]);
    $holders = $holdersStmt->fetchAll(PDO::FETCH_ASSOC);

    $remaining = $qty;

    // 1) Deduct from the preferred supplier first when it holds stock.
    if ($preferredSupplierId && $remaining > 0) {
        foreach ($holders as $row) {
            if ((int) $row['Supplier_ID'] !== $preferredSupplierId) {
                continue;
            }
            $available = (int) $row['Quantity'];
            if ($available <= 0) {
                break;
            }
            $take = min($remaining, $available);
            $reduceStmt->execute([$take, $variantId, $preferredSupplierId]);
            $remaining -= $take;
            break;
        }
    }

    // 2) Fall back to the remaining stock holders (largest stock first).
    foreach ($holders as $row) {
        if ($remaining <= 0) {
            break;
        }
        $supplierId = (int) $row['Supplier_ID'];
        if ($preferredSupplierId && $supplierId === $preferredSupplierId) {
            continue;
        }
        $available = (int) $row['Quantity'];
        if ($available <= 0) {
            continue;
        }
        $take = min($remaining, $available);
        $reduceStmt->execute([$take, $variantId, $supplierId]);
        $remaining -= $take;
    }
}

function inventoryAdjustmentImageExtension(array $file, string $label): string
{
    $uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($uploadError !== UPLOAD_ERR_OK) {
        if ($uploadError === UPLOAD_ERR_INI_SIZE || $uploadError === UPLOAD_ERR_FORM_SIZE) {
            throw new Exception("$label exceeds the hosting upload size limit.");
        }
        throw new Exception("Unable to upload $label. Please select the image again.");
    }

    $imageInfo = @getimagesize($file['tmp_name'] ?? '');
    $extensions = [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG => 'png',
    ];
    $imageType = is_array($imageInfo) ? ($imageInfo[2] ?? 0) : 0;
    if (!isset($extensions[$imageType])) {
        throw new Exception("$label must be a valid JPG/JPEG or PNG image.");
    }

    return $extensions[$imageType];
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

    // --- Handle uploaded product image file (takes priority over URL) ---
    $upload_dir = __DIR__ . '/uploads/products/';
    if (!is_dir($upload_dir)) mkdir($upload_dir, 0755, true);
    $productImageUploaded = false;
    $variantImageUploaded = false;

    try {
        if (isset($_FILES['edit_product_image_file'])
            && $_FILES['edit_product_image_file']['error'] !== UPLOAD_ERR_NO_FILE) {
            $ext = inventoryAdjustmentImageExtension($_FILES['edit_product_image_file'], 'Product image');
            $fname = 'prod_' . time() . '_' . uniqid() . '.' . $ext;
            $dest = $upload_dir . $fname;
            if (!move_uploaded_file($_FILES['edit_product_image_file']['tmp_name'], $dest)) {
                throw new Exception('Unable to save the product image.');
            }
            $edit_product_image_url = 'uploads/products/' . $fname;
            $productImageUploaded = true;
        }

        // --- Handle uploaded variant image file (takes priority over URL) ---
        $upload_dir_var = __DIR__ . '/uploads/products/variants/';
        if (!is_dir($upload_dir_var)) mkdir($upload_dir_var, 0755, true);

        if (isset($_FILES['edit_variant_image_file'])
            && $_FILES['edit_variant_image_file']['error'] !== UPLOAD_ERR_NO_FILE) {
            $ext = inventoryAdjustmentImageExtension($_FILES['edit_variant_image_file'], 'Variant image');
            $fname = 'var_' . time() . '_' . uniqid() . '.' . $ext;
            $dest = $upload_dir_var . $fname;
            if (!move_uploaded_file($_FILES['edit_variant_image_file']['tmp_name'], $dest)) {
                throw new Exception('Unable to save the variant image.');
            }
            $edit_variant_image_url = 'uploads/products/variants/' . $fname;
            $variantImageUploaded = true;
        }
    } catch (Exception $e) {
        header("Location: inventory.php?error=" . urlencode($e->getMessage()));
        exit;
    }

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
            if ($new_color_name !== '' && !preg_match('/^[A-Za-z][A-Za-z\s\'\-\(\)\.]*$/', $new_color_name)) {
                header("Location: inventory.php?error=" . urlencode("Invalid color name. Letters only (no numbers or special characters)."));
                exit;
            }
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
        $edit_supplier_id = $_POST['edit_supplier_id'] ?? $_POST['damaged_supplier_id'] ?? '';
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

        $isDamageOnlyAdjustment = ($action_type === 'damage_only' && $quantity > 0);
        if ($isDamageOnlyAdjustment && !$edit_supplier_id) {
            throw new Exception('Please select a supplier before deducting damaged stock.');
        }

        // Fallback: if the damage form was submitted without a supplier field,
        // infer the current supplier from the latest activity / purchase order for this variant.
        if (!$edit_supplier_id && $variant_id && !$isDamageOnlyAdjustment) {
            $supplierFallbackStmt = $conn->prepare("
                SELECT act.Supplier_ID
                FROM activity_details ad
                JOIN activity act ON ad.Activity_ID = act.Activity_ID
                WHERE ad.Variant_ID = ? AND act.Supplier_ID IS NOT NULL AND act.Supplier_ID > 0
                ORDER BY act.Activity_ID DESC
                LIMIT 1
            ");
            $supplierFallbackStmt->execute([$variant_id]);
            $edit_supplier_id = (int) $supplierFallbackStmt->fetchColumn();

            if (!$edit_supplier_id) {
                $poSupplierStmt = $conn->prepare("
                    SELECT po.Supplier_ID
                    FROM purchase_orders po
                    WHERE po.Variant_ID = ? AND po.Supplier_ID > 0
                    ORDER BY po.Purchase_Order_ID DESC
                    LIMIT 1
                ");
                $poSupplierStmt->execute([$variant_id]);
                $edit_supplier_id = (int) $poSupplierStmt->fetchColumn();
            }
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
            if ($productImageUploaded || array_key_exists('edit_product_image_url', $_POST)) {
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
        if ($variantImageUploaded || array_key_exists('edit_variant_image_url', $_POST)) {
            $varUpdates[] = "Image = ?";
            $varParams[] = $edit_variant_image_url;
        }
        if (!empty($varUpdates)) {
            $varParams[] = $variant_id;
            $conn->prepare("UPDATE product_variants SET " . implode(", ", $varUpdates) . " WHERE Variant_ID = ?")->execute($varParams);
        }

        $current_stock = 0;
        $new_stock = 0;
        $created_rtv_id = null;

        // Handle stock adjustment only if quantity > 0
        if ($quantity > 0) {
            // Validation: Ensure variant exists
            $varCheck = $conn->prepare("SELECT Variant_ID, Product_ID FROM product_variants WHERE Variant_ID = ?");
            $varCheck->execute([$variant_id]);
            if (!$varCheck->fetch()) {
                throw new Exception("Cannot process damaged stock: This item has no variants.");
            }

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

            // Validation: Ensure there is stock to deduct
            if ($current_stock <= 0) {
                throw new Exception("Cannot process damaged stock: This variant currently has 0 stock in inventory.");
            }
            if ($adjustment_type === 'remove' && $quantity > $current_stock) {
                throw new Exception("Damaged quantity ({$quantity}) cannot exceed current available stock ({$current_stock}).");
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

            // Determine Damage Classification
            $damage_type = trim($_POST['damage_type_val'] ?? $_POST['damage_type'] ?? '');
            $is_supplier_defect = ($damage_type === 'SUPPLIER_DEFECT' || stripos($notes, '[Supplier Defect]') !== false);
            $is_store_damage = ($damage_type === 'STORE_DAMAGE' || stripos($notes, '[Store Damage]') !== false);

            // Clean user note: strip any existing damage tags and redundant prefixes
            $clean_user_note = preg_replace('/(\s*(\[(DAMAGED PRODUCT|STORE DAMAGE|SUPPLIER DEFECT|STORE_DAMAGE|SUPPLIER_DEFECT)\]\s*|Note:\s*|Damaged Product\s*))+/i', '', $notes);
            $clean_user_note = trim($clean_user_note, " \t\n\r.");

            // Build standard damage tag
            if ($is_supplier_defect) {
                $damage_tag = '[Supplier Defect]';
            } elseif ($is_store_damage) {
                $damage_tag = '[Store Damage]';
            } else {
                $damage_tag = '[DAMAGED PRODUCT]';
            }

            // Update inventory
            $conn->prepare("
                UPDATE inventory
                SET Quantity_In_Stock = ?, Last_Updated = CURRENT_TIMESTAMP
                WHERE Variant_ID = ?
            ")->execute([$new_stock, $variant_id]);

            // ── Also sync supplier_inventory so it never drifts from inventory ──────────────
            // Deduct the damaged quantity from the supplier(s) that actually hold stock
            // for this variant, preferring the supplier selected in the modal. Before
            // this fix the deduction only touched the selected supplier and was clamped
            // at zero when that supplier held no stock, so the ledger total stayed high
            // and ensureSupplierInventoryTable() silently restored the inventory on the
            // next page load.
            if ($adjustment_type === 'remove') {
                deductSupplierLedger(
                    $conn,
                    (int) $variant_id,
                    $edit_supplier_id ? (int) $edit_supplier_id : null,
                    (int) $quantity,
                    $isDamageOnlyAdjustment
                );
            } elseif ($edit_supplier_id) {
                // "set": apply the net change to the selected supplier's ledger row.
                $si_delta = $new_stock - $current_stock; // negative = deduction
                $conn->prepare("
                    INSERT INTO supplier_inventory (Variant_ID, Supplier_ID, Quantity)
                    VALUES (?, ?, 0)
                    ON DUPLICATE KEY UPDATE
                        Quantity = Quantity,
                        Last_Updated = CURRENT_TIMESTAMP
                ")->execute([$variant_id, $edit_supplier_id]);

                $conn->prepare("
                    UPDATE supplier_inventory
                    SET Quantity = GREATEST(0, Quantity + ?),
                        Last_Updated = CURRENT_TIMESTAMP
                    WHERE Variant_ID = ? AND Supplier_ID = ?
                ")->execute([$si_delta, $variant_id, $edit_supplier_id]);
            }

            // ── Record in transaction table ──────────────────────────────────────
            $trans_number = generateActivityNumber($conn);
            $adj_label = strtoupper($adjustment_type); // REMOVE or SET
            $note_body = !empty($clean_user_note) ? " Note: $clean_user_note" : '';
            $damage_detail = "$damage_tag Damaged Product$note_body from Damage Activity Number $trans_number";
            $trans_notes = "[ADJUSTMENT – $adj_label] Prev: $current_stock → New: $new_stock. Note: $damage_detail";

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

            // ── Auto-Request RTV for Supplier Defect ───────────────────────────
            if ($is_supplier_defect) {
                $rtv_supplier_id = $edit_supplier_id;
                if (!$rtv_supplier_id) {
                    // Look up from recent activity
                    $actSupStmt = $conn->prepare("
                        SELECT act.Supplier_ID 
                        FROM activity_details ad 
                        JOIN activity act ON ad.Activity_ID = act.Activity_ID 
                        WHERE ad.Variant_ID = ? AND act.Supplier_ID IS NOT NULL AND act.Supplier_ID > 0 
                        ORDER BY act.Activity_ID DESC LIMIT 1
                    ");
                    $actSupStmt->execute([$variant_id]);
                    $rtv_supplier_id = (int) $actSupStmt->fetchColumn();
                }
                if (!$rtv_supplier_id) {
                    // Look up from purchase orders
                    $poSupStmt = $conn->prepare("
                        SELECT po.Supplier_ID 
                        FROM purchase_orders po 
                        WHERE po.Variant_ID = ? AND po.Supplier_ID > 0 
                        ORDER BY po.Purchase_Order_ID DESC LIMIT 1
                    ");
                    $poSupStmt->execute([$variant_id]);
                    $rtv_supplier_id = (int) $poSupStmt->fetchColumn();
                }
                if (!$rtv_supplier_id) {
                    // Fallback to first available supplier in system
                    $firstSup = $conn->query("SELECT Supplier_ID FROM supplier WHERE Is_Active = 1 LIMIT 1")->fetchColumn();
                    $rtv_supplier_id = (int) ($firstSup ?: 1);
                }

                $processor_name = trim(($_SESSION['First_Name'] ?? '') . ' ' . ($_SESSION['Last_Name'] ?? ''));
                // All new RTVs from inventory defect start as PENDING so inventory staff can assign a rider before Admin approval
                $rtv_status = 'PENDING';
                $authorized_by = null;
                // Format: [Supplier Defect] Damaged Product Note: {reason} from Damage Activity Number {number}
                $rtv_reason = $damage_detail;

                $insRtv = $conn->prepare("
                    INSERT INTO rtv_records (Variant_ID, Supplier_ID, Quantity, Reason, Processor, Authorized_by, Status, Created_At)
                    VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
                ");
                $insRtv->execute([$variant_id, $rtv_supplier_id, $quantity, $rtv_reason, $processor_name, $authorized_by, $rtv_status]);
                $created_rtv_id = (int) $conn->lastInsertId();

                // Link rtv_ID in activity_details
                if ($created_rtv_id && $Activity_ID) {
                    $conn->prepare("UPDATE activity_details SET rtv_ID = ? WHERE Activity_ID = ? AND Variant_ID = ?")
                        ->execute([$created_rtv_id, $Activity_ID, $variant_id]);
                }
            }
        } elseif ($edit_supplier_id !== null) {
            $supplierLinkStmt = $conn->prepare("SELECT 1 FROM supplier_inventory WHERE Variant_ID = ? AND Supplier_ID = ? LIMIT 1");
            $supplierLinkStmt->execute([$variant_id, $edit_supplier_id]);
            if (!$supplierLinkStmt->fetchColumn()) {
                $trans_number = generateActivityNumber($conn);
                $stmt = $conn->prepare("
                    INSERT INTO activity
                    (Activity_Type, Activity_Number, Processed_By, Supplier_ID, Status, Notes)
                    VALUES ('ADJUSTMENT', ?, ?, ?, 'COMPLETED', ?)
                ");
                $stmt->execute([$trans_number, $User_id, $edit_supplier_id, "[INFO UPDATE] Supplier association added via Edit Modal."]);
            }
        }

        // ── Handle variant images upload ─────────────────────────────────────
        $uploaded_images = [];
        if (isset($_FILES['variant_images']) && is_array($_FILES['variant_images']['name'])) {
            $max_size = 5 * 1024 * 1024; // 5MB
            $upload_dir = __DIR__ . '/uploads/products/variants/';
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0755, true);
            }

            $file_count = count($_FILES['variant_images']['name']);
            for ($f = 0; $f < $file_count; $f++) {
                $file = [
                    'error' => $_FILES['variant_images']['error'][$f] ?? UPLOAD_ERR_NO_FILE,
                    'size' => $_FILES['variant_images']['size'][$f] ?? 0,
                    'tmp_name' => $_FILES['variant_images']['tmp_name'][$f] ?? '',
                ];
                if ($file['error'] === UPLOAD_ERR_NO_FILE)
                    continue;
                if ((int) $file['size'] > $max_size)
                    throw new Exception('Additional variant images must be no larger than 5 MB each.');

                $file_ext = inventoryAdjustmentImageExtension($file, 'Additional variant image');
                $file_name = 'variant_' . $variant_id . '_' . time() . '_' . $f . '.' . $file_ext;
                $file_path = $upload_dir . $file_name;

                if (!move_uploaded_file($file['tmp_name'], $file_path)) {
                    throw new Exception('Unable to save an additional variant image.');
                }
                $uploaded_images[] = 'uploads/products/variants/' . $file_name;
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
            if (!empty($created_rtv_id)) {
                $msg = "Damaged stock deducted ({$quantity}). Return to Vendor (RTV #{$created_rtv_id}) has been automatically created.";
            } elseif (!empty($is_store_damage)) {
                $msg = "Damaged stock deducted ({$quantity}). ($current_stock → $new_stock)";
            } else {
                $msg = "Stock adjusted successfully! ($current_stock → $new_stock | $change_text)";
            }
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