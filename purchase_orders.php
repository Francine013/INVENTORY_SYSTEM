<?php
session_start();
if (!isset($_SESSION['User_id'])) {
    header("Location: login.php");
    exit;
}


require_once "config.php";
require_once "includes/barcode_helpers.php";
require_once "includes/po_helpers.php";
$db = new Database();
$conn = $db->getConnection();

$User_id = $_SESSION['User_id'];
$Role = strtoupper($_SESSION['Role'] ?? 'ADMIN');
$First_Name = $_SESSION['First_Name'] ?? '';
$Last_Name = $_SESSION['Last_Name'] ?? '';
$Full_Name = trim($First_Name . ' ' . $Last_Name);

function ensureSupplierIsActiveColumn(PDO $conn): void
{
    try {
        $stmt = $conn->prepare("SHOW COLUMNS FROM supplier LIKE 'Is_Active'");
        $stmt->execute();
        if (!$stmt->fetch(PDO::FETCH_ASSOC)) {
            $conn->exec("ALTER TABLE supplier ADD COLUMN Is_Active TINYINT(1) NOT NULL DEFAULT 1 AFTER Address");
        }
        $conn->exec("UPDATE supplier SET Is_Active = 1 WHERE Is_Active IS NULL");
    } catch (PDOException $e) {
        // Ignore schema-level issues so purchase orders keep working.
    }
}

ensureSupplierIsActiveColumn($conn);
ensureSupplierInventoryTable($conn);

checkAccess(['ADMIN', 'INVENTORY_STAFF']);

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
        error_log('Supplier uniqueness validation failed: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['available' => false, 'message' => 'Unable to validate this value right now.']);
    }
    exit;
}

// Handle success/error messages
$successMsg = $_GET['successMsg'] ?? $_SESSION['successMsg'] ?? '';
$errorMsg = $_GET['errorMsg'] ?? $_SESSION['errorMsg'] ?? '';
$reopenPOOnError = ($_GET['open_po'] ?? '') === '1' && $errorMsg !== '';
$startPOGeneration = trim($_GET['start_po_generation'] ?? '');

// Consume flash messages after copying them to local variables for this request.
unset($_SESSION['successMsg']);
unset($_SESSION['errorMsg']);

// Initialize PO stats to avoid undefined variable warnings if DB fetch fails
$totalPending = 0;
$totalApproved = 0;
$totalReceived = 0;
$totalValue = 0;

// SOD Lock: Block MODIFICATIONS if SOD is not completed for today
$sod_missing = !isSODCompleted($conn);
if ($_SERVER['REQUEST_METHOD'] == 'POST' && $sod_missing) {
    $_SESSION['errorMsg'] = "Start of Day (SOD) is required before processing any transactions.";
    header("Location: audit.php?type=SOD");
    exit;
}

// ========== HELPER FUNCTION: VERIFY PASSWORD ==========
function verifyUserPassword($conn, $user_id, $password)
{
    try {
        $stmt = $conn->prepare("SELECT Password_Hash FROM users WHERE User_ID = ?");
        $stmt->execute([$user_id]);
        $hash = $stmt->fetchColumn();
        return $hash && password_verify($password, $hash);
    } catch (PDOException $e) {
        return false;
    }
}

function generatePurchaseOrderArtifacts(PDO $conn, $po_number): bool
{
    $stmt = $conn->prepare("
        SELECT 
            po.*,
            pv.SKU,
            p.Product_Name,
            p.Brand,
            sz.Size,
            sz.Size_Unit,
            c.Color_Name,
            s.Supplier_Name,
            s.Contact_Number AS Supplier_Contact,
            s.Email AS Supplier_Email,
            s.Address AS Supplier_Address,
            u.First_Name,
            u.Last_Name,
            cat.Category_Name
        FROM purchase_orders po
        LEFT JOIN product_variants pv ON po.Variant_ID = pv.Variant_ID
        LEFT JOIN products p ON pv.Product_ID = p.Product_ID
        LEFT JOIN category cat ON p.Category_ID = cat.Category_ID
        LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
        LEFT JOIN colors c ON pv.Color_ID = c.Color_ID
        LEFT JOIN supplier s ON po.Supplier_ID = s.Supplier_ID
        LEFT JOIN users u ON po.User_ID = u.User_ID
        WHERE po.PO_Number = ?
        ORDER BY po.Purchase_Order_ID ASC
    ");
    $stmt->execute([$po_number]);
    $po_rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$po_rows) {
        throw new RuntimeException('Purchase Order not found.');
    }

    $po_items = [];
    $grand_total = 0;
    foreach ($po_rows as $row) {
        $base_desc = trim(($row['Brand'] ?? '') . ' ' . ($row['Product_Name'] ?? ''));
        $new_product = [];
        if ($base_desc === '' && !empty($row['Notes'])) {
            $meta = decodeNewProductMeta($row['Notes']);
            $new_product = $meta['new_product'] ?? [];
            $base_desc = trim(($new_product['brand'] ?? '') . ' ' . ($new_product['name'] ?? 'New Product'));
        }

        $variant_details = [];
        $sz_str = trim(($row['Size'] ?? ($new_product['size'] ?? '')) . ' ' . ($row['Size_Unit'] ?? ''));
        if ($sz_str !== '') {
            $variant_details[] = $sz_str;
        }
        $col_str = trim($row['Color_Name'] ?? ($new_product['color'] ?? ''));
        if ($col_str !== '') {
            $variant_details[] = $col_str;
        }

        $variant_suffix = !empty($variant_details) ? ' (' . implode(' · ', $variant_details) . ')' : '';
        $full_desc = ($base_desc !== '' ? $base_desc : 'New Product') . $variant_suffix;

        $qty = (float) $row['Quantity_Ordered'];
        $cost = (float) $row['Cost_Price'];
        $subtotal = $qty * $cost;

        $po_items[] = [
            'sku' => $row['SKU'] ?? ($new_product['sku'] ?? 'N/A'),
            'product_name' => $full_desc,
            'quantity' => $qty,
            'cost_price' => $cost,
            'total' => $subtotal
        ];
        $grand_total += (float) ($row['Total_Cost'] ?: $subtotal);
    }

    $first_row = $po_rows[0];
    $uploads_dir = __DIR__ . '/uploads';
    if (!is_dir($uploads_dir) && !mkdir($uploads_dir, 0777, true) && !is_dir($uploads_dir)) {
        throw new RuntimeException('Unable to create the uploads directory.');
    }

    $pdf_path = $uploads_dir . '/' . $po_number . '.pdf';
    $png_path = $uploads_dir . '/' . $po_number . '.png';

    $supplier_info = [
        'name' => $first_row['Supplier_Name'] ?? 'Supplier',
        'contact' => $first_row['Supplier_Contact'] ?? '',
        'email' => $first_row['Supplier_Email'] ?? '',
        'address' => $first_row['Supplier_Address'] ?? '',
    ];

    $order_info = [
        'po_number' => $po_number,
        'order_date' => !empty($first_row['Order_Date']) ? date('F j, Y, g:i a', strtotime($first_row['Order_Date'])) : date('F j, Y, g:i a'),
        'expected_date' => (!empty($first_row['Expected_Date']) && $first_row['Expected_Date'] !== '0000-00-00') ? date('F j, Y', strtotime($first_row['Expected_Date'])) : 'N/A',
        'requested_by' => trim(($first_row['First_Name'] ?? '') . ' ' . ($first_row['Last_Name'] ?? '')) ?: 'N/A',
    ];

    generatePOImage($po_number, $supplier_info['name'], $po_items, $grand_total, $png_path);
    generatePOPDF(
        $po_number,
        $supplier_info,
        $po_items,
        $grand_total,
        $first_row['Notes'] ?? '',
        $first_row['Reason'] ?? '',
        $first_row['Expected_Date'] ?? null,
        $pdf_path,
        $order_info
    );

    // Email notification to the supplier is sent only after the purchase
    // has been approved. Artifacts (PDF/PNG) are always generated, but the
    // email is skipped while the PO is still PENDING. This also covers the
    // rider-assigned auto-approved case: the email is sent only once the
    // approval is completed (ADMIN-created orders are already APPROVED at
    // generation time, so they send immediately; staff PENDING orders send
    // later from the approve_po handler).
    $statuses = array_unique(array_map('strtoupper', array_column($po_rows, 'Status')));
    $has_pending = in_array('PENDING', $statuses, true);
    $has_approved = in_array('APPROVED', $statuses, true) || in_array('RECEIVED', $statuses, true);
    $is_approved = (!$has_pending && $has_approved);
    if (!$is_approved) {
        return false;
    }

    // Always use the supplier's registered email address from the supplier table.
    $registered_email = trim((string) ($first_row['Supplier_Email'] ?? ''));
    $registered_name = $supplier_info['name'];
    try {
        $regStmt = $conn->prepare("SELECT Email, Supplier_Name FROM supplier WHERE Supplier_ID = ? LIMIT 1");
        $regStmt->execute([$first_row['Supplier_ID']]);
        $regRow = $regStmt->fetch(PDO::FETCH_ASSOC);
        if ($regRow) {
            if (trim((string) ($regRow['Email'] ?? '')) !== '') {
                $registered_email = trim((string) $regRow['Email']);
            }
            if (trim((string) ($regRow['Supplier_Name'] ?? '')) !== '') {
                $registered_name = $regRow['Supplier_Name'];
            }
        }
    } catch (Throwable $ignored) {
    }

    if ($registered_email === '') {
        return false;
    }

    try {
        return (bool) sendPOEmail($po_number, $registered_email, $registered_name, $po_items, $grand_total, $pdf_path, $png_path);
    } catch (Throwable $e) {
        error_log('PO Email Error: ' . $e->getMessage());
        return false;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['generate_po'])) {
    header('Content-Type: application/json');
    try {
        generatePurchaseOrderArtifacts($conn, trim($_GET['generate_po']));
        echo json_encode(['success' => true]);
    } catch (Throwable $e) {
        error_log('PO Generation Error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'PO files or email could not be generated.']);
    }
    exit;
}

function findExistingVariantByUniqueFields($conn, $sku, $barcode = null)
{
    if (!empty($sku)) {
        $stmt = $conn->prepare("SELECT Variant_ID FROM product_variants WHERE SKU = ? LIMIT 1");
        $stmt->execute([$sku]);
        $variant_id = $stmt->fetchColumn();
        if ($variant_id) {
            return (int) $variant_id;
        }
    }

    if (!empty($barcode)) {
        $stmt = $conn->prepare("SELECT Variant_ID FROM product_variants WHERE Barcode = ? LIMIT 1");
        $stmt->execute([$barcode]);
        $variant_id = $stmt->fetchColumn();
        if ($variant_id) {
            return (int) $variant_id;
        }
    }

    return null;
}

function findOrCreateProduct($conn, $name, $brand, $category_id, $cost_price, $selling_price, $code_name)
{
    $stmt = $conn->prepare("SELECT Product_ID FROM products WHERE Code_Name = ? OR (LOWER(Product_Name) = LOWER(?) AND LOWER(Brand) = LOWER(?) AND Category_ID = ?) LIMIT 1");
    $stmt->execute([$code_name, $name, $brand, $category_id]);
    $product_id = $stmt->fetchColumn();

    if ($product_id) {
        return (int) $product_id;
    }

    $stmt = $conn->prepare("INSERT INTO products (Product_Name, Brand, Category_ID, Cost_Price, Selling_Price, Status, Code_Name) VALUES (?, ?, ?, ?, ?, 'ACTIVE', ?)");
    $stmt->execute([$name, $brand, $category_id, $cost_price, $selling_price, $code_name]);
    return (int) $conn->lastInsertId();
}

function findOrCreateVariant($conn, $product_id, $size_id, $color_id, $sku, $barcode = null, $generateBarcode = false)
{
    $existing_variant_id = findExistingVariantByUniqueFields($conn, $sku, $barcode);
    if ($existing_variant_id) {
        return (int) $existing_variant_id;
    }

    $stmt = $conn->prepare("SELECT Variant_ID FROM product_variants WHERE Product_ID = ? AND Size_ID = ? AND Color_ID = ? LIMIT 1");
    $stmt->execute([$product_id, $size_id, $color_id]);
    $variant_id = $stmt->fetchColumn();
    if ($variant_id) {
        return (int) $variant_id;
    }

    if (empty($barcode)) {
        // Only generate a barcode if explicitly requested (e.g., upon receiving stock)
        $barcode = $generateBarcode ? generateUniqueBarcode($conn) : null;
    }

    $stmt = $conn->prepare("INSERT INTO product_variants (Product_ID, Size_ID, Color_ID, SKU, Barcode) VALUES (?, ?, ?, ?, ?)");
    $stmt->execute([$product_id, $size_id, $color_id, $sku, $barcode]);
    $variant_id = (int) $conn->lastInsertId();

    // Do NOT auto-create an inventory row here. Inventory should be created/updated when stock is received.
    return $variant_id;
}

function decodeNewProductMeta($notes)
{
    if (empty($notes)) {
        return null;
    }

    if (preg_match('/NEW_PRODUCT:([A-Za-z0-9+\/=]+)/', $notes, $matches)) {
        $decoded = base64_decode($matches[1]);
        $meta = json_decode($decoded, true);
        return is_array($meta) ? $meta : null;
    }

    return null;
}

function createProductVariantFromPONotes($conn, $po, $barcode = null)
{
    $meta = decodeNewProductMeta($po['Notes'] ?? '');
    if (empty($meta['new_product'])) {
        throw new Exception('New product metadata is missing for PO row ' . ($po['Purchase_Order_ID'] ?? 'unknown'));
    }

    $np = $meta['new_product'];
    $product_id = findOrCreateProduct(
        $conn,
        $np['name'] ?? 'Unnamed Product',
        $np['brand'] ?? 'Unknown',
        $np['category_id'] ?? 0,
        $np['cost_price'] ?? 0,
        ($np['cost_price'] ?? 0) * 1.5,
        $np['sku'] ?? null
    );

    $stmt = $conn->prepare("SELECT Size_ID FROM sizes WHERE Size = ? LIMIT 1");
    $stmt->execute([$np['size'] ?? '']);
    $size_id = $stmt->fetchColumn();
    if (!$size_id) {
        $stmt = $conn->prepare("INSERT INTO sizes (Size, Size_Unit) VALUES (?, 'US')");
        $stmt->execute([$np['size'] ?? '']);
        $size_id = $conn->lastInsertId();
    }

    $stmt = $conn->prepare("SELECT Color_ID FROM colors WHERE Color_Name = ? LIMIT 1");
    $stmt->execute([$np['color'] ?? '']);
    $color_id = $stmt->fetchColumn();
    if (!$color_id) {
        $stmt = $conn->prepare("INSERT INTO colors (Color_Name) VALUES (?)");
        $stmt->execute([$np['color'] ?? '']);
        $color_id = $conn->lastInsertId();
    }

    $variant_id = findOrCreateVariant($conn, $product_id, $size_id, $color_id, $np['sku'] ?? null, $barcode, false);

    if (!empty($po['Purchase_Order_ID'])) {
        $stmt = $conn->prepare("UPDATE purchase_orders SET Variant_ID = ? WHERE Purchase_Order_ID = ?");
        $stmt->execute([$variant_id, $po['Purchase_Order_ID']]);
    }

    return $variant_id;
}

function resolvePurchaseOrderReceiptTransaction($conn, $po, $user_id)
{
    // Try to find activity by exact PO ID
    $stmt = $conn->prepare("SELECT Activity_ID FROM activity WHERE Activity_Type = 'PURCHASE ORDER' AND Reference_ID = ? LIMIT 1");
    $stmt->execute([$po['Purchase_Order_ID']]);
    $Activity_ID = $stmt->fetchColumn();

    if ($Activity_ID) {
        return (int) $Activity_ID;
    }

    // Try to find activity by PO Number (since multiple PO rows might share one activity created by the first PO item)
    if (!empty($po['PO_Number'])) {
        $stmt = $conn->prepare("
            SELECT a.Activity_ID 
            FROM activity a
            JOIN purchase_orders p ON a.Reference_ID = p.Purchase_Order_ID
            WHERE a.Activity_Type = 'PURCHASE ORDER' AND p.PO_Number = ?
            LIMIT 1
        ");
        $stmt->execute([$po['PO_Number']]);
        $Activity_ID = $stmt->fetchColumn();
        if ($Activity_ID) {
            return (int) $Activity_ID;
        }
    }

    $trans_number = generateActivityNumber($conn);
    $stmt = $conn->prepare("INSERT INTO activity (Activity_Type, Activity_Number, Processed_By, Reference_ID, Supplier_ID, Status, Notes) VALUES ('PURCHASE ORDER', ?, ?, ?, ?, 'PENDING', ?)");
    $stmt->execute([$trans_number, $user_id, $po['Purchase_Order_ID'], $po['Supplier_ID'], 'PO Receipt: ' . ($po['PO_Number'] ?? '')]);
    return (int) $conn->lastInsertId();
}

if (isset($_POST['request_po']) && ($Role == 'INVENTORY_STAFF' || $Role == 'ADMIN')) {
    $auth_password = $_POST['auth_password'] ?? '';
    if (!verifyUserPassword($conn, $User_id, $auth_password)) {
        $_SESSION['errorMsg'] = "Invalid password. Action denied.";
        header("Location: purchase_orders.php?open_po=1");
        exit;
    }

    try {
        $variant_ids = $_POST['variant_ids'] ?? [];
        $quantities = $_POST['quantities'] ?? [];
        $cost_prices = $_POST['cost_prices'] ?? [];
        $is_new_products = $_POST['is_new_product'] ?? [];

        $new_names = $_POST['new_product_names'] ?? [];
        $new_brands = $_POST['new_product_brands'] ?? [];
        $new_categories = $_POST['new_product_categories'] ?? [];
        $new_category_names = $_POST['new_product_category_names'] ?? [];
        $new_colors = $_POST['new_product_colors'] ?? [];
        $new_sizes = $_POST['new_product_sizes'] ?? [];

        $po_cart_data = $_POST['po_cart_data'] ?? '';
        if (!empty($po_cart_data)) {
            $decodedCart = json_decode($po_cart_data, true);
            if (is_array($decodedCart) && count($decodedCart) > 0) {
                $variant_ids = [];
                $quantities = [];
                $cost_prices = [];
                $is_new_products = [];
                $new_names = [];
                $new_brands = [];
                $new_categories = [];
                $new_category_names = [];
                $new_colors = [];
                $new_sizes = [];

                foreach ($decodedCart as $item) {
                    $variant_ids[] = $item['variant_id'] ?? '';
                    $quantities[] = $item['quantity'] ?? 0;
                    $cost_prices[] = $item['cost_price'] ?? 0;
                    $is_new_products[] = !empty($item['is_new']) ? 1 : 0;

                    if (!empty($item['is_new']) && !empty($item['new_details'])) {
                        $new_names[] = $item['new_details']['name'] ?? '';
                        $new_brands[] = $item['new_details']['brand'] ?? '';
                        $new_categories[] = $item['new_details']['category_id'] ?? '';
                        $new_category_names[] = $item['new_details']['category_name'] ?? '';
                        $new_colors[] = $item['new_details']['color'] ?? '';
                        $new_sizes[] = $item['new_details']['size'] ?? '';
                    }
                }
            }
        }

        $supplier_id = $_POST['supplier_id'];
        $expected_date = $_POST['expected_date'] ?? null;
        $reason = $_POST['reason'] ?? '';
        $notes = $_POST['notes'] ?? '';

        // Single-item fallback: if cart arrays are empty, use the single inputs
        if (empty($variant_ids)) {
            $single_variant = $_POST['variant_id'] ?? '';
            $single_qty = $_POST['quantity'] ?? '';
            $single_cost = $_POST['cost_price'] ?? '';
            if (!empty($single_variant) && $single_qty > 0) {
                $variant_ids = [$single_variant];
                $quantities = [$single_qty];
                $cost_prices = [$single_cost];
                // If new product, also push new product details
                if ($single_variant === 'new') {
                    $new_names = [$_POST['new_product_name'] ?? ''];
                    $new_brands = [$_POST['new_product_brand'] ?? ''];
                    $new_categories = [$_POST['new_product_category_id'] ?? ''];
                    $new_category_names = [$_POST['new_product_category_name'] ?? ''];
                    $new_colors = [$_POST['new_product_color'] ?? ''];
                    $new_sizes = [$_POST['new_product_size'] ?? ''];
                }
            }
        }

        if (empty($variant_ids)) {
            $_SESSION['errorMsg'] = "No items selected for Purchase Order.";
            header("Location: purchase_orders.php");
            exit;
        }

        // Expected date validation: max 2 months from today
        if (!empty($expected_date)) {
            $max_date = date('Y-m-d', strtotime('+2 months'));
            if ($expected_date > $max_date) {
                $_SESSION['errorMsg'] = "Expected delivery date cannot exceed 2 months from today (max: $max_date).";
                header("Location: purchase_orders.php");
                exit;
            }
        }

        $conn->beginTransaction();

        if ($supplier_id === 'new') {
            $new_sup_name = trim($_POST['new_supplier_name'] ?? '');
            $new_sup_contact = preg_replace('/\D+/', '', $_POST['new_supplier_contact'] ?? '');
            $new_sup_email = trim($_POST['new_supplier_email'] ?? '');

            if ($new_sup_name === '') {
                throw new Exception('Supplier name is required.');
            }
            if (!preg_match('/^639\d{9}$/', $new_sup_contact)) {
                throw new Exception('Supplier contact must start with 639 and contain exactly 12 digits.');
            }
            $new_sup_address = trim($_POST['new_supplier_address'] ?? '');
            if ($new_sup_address === '') {
                throw new Exception('Supplier address is required.');
            }
            if ($new_sup_email === '') {
                throw new Exception('Supplier email is required.');
            }
            if (!filter_var($new_sup_email, FILTER_VALIDATE_EMAIL)
                || !preg_match('/@(gmail|yahoo)\.com$/i', $new_sup_email)) {
                throw new Exception('Supplier email must be a valid @gmail.com or @yahoo.com address.');
            }

            $duplicateName = $conn->prepare("SELECT 1 FROM supplier WHERE LOWER(TRIM(Supplier_Name)) = LOWER(TRIM(?)) LIMIT 1");
            $duplicateName->execute([$new_sup_name]);
            if ($duplicateName->fetchColumn()) {
                throw new Exception('Supplier name already exists. Please use the existing supplier instead.');
            }
            $duplicateEmail = $conn->prepare("SELECT 1 FROM supplier WHERE LOWER(TRIM(Email)) = LOWER(TRIM(?)) LIMIT 1");
            $duplicateEmail->execute([$new_sup_email]);
            if ($duplicateEmail->fetchColumn()) {
                throw new Exception('Supplier email already exists.');
            }
        }

        // 1. Handle New Supplier
        if ($supplier_id === 'new') {
            $new_sup_name = trim($_POST['new_supplier_name'] ?? '');
            $new_sup_contact = preg_replace('/\D+/', '', $_POST['new_supplier_contact'] ?? '');
            $new_sup_email = trim($_POST['new_supplier_email'] ?? '');
            $stmt = $conn->prepare("INSERT INTO supplier (Supplier_Name, Contact_Number, Email, Address) VALUES (?, ?, ?, ?)");
            $stmt->execute([$new_sup_name, $new_sup_contact, $new_sup_email, $new_sup_address]);
            $supplier_id = $conn->lastInsertId();
        }

        // Generate Sequential PO Number: PO-YYYYMMDD-0001
        $today_prefix = 'PO-' . date('Ymd') . '-';
        $stmt_seq = $conn->prepare("SELECT PO_Number FROM purchase_orders WHERE PO_Number LIKE ? ORDER BY PO_Number DESC LIMIT 1");
        $stmt_seq->execute([$today_prefix . '%']);
        $last_po = $stmt_seq->fetchColumn();
        if ($last_po) {
            $last_seq = intval(substr($last_po, -4));
            $next_seq = $last_seq + 1;
        } else {
            $next_seq = 1;
        }
        $po_number = $today_prefix . str_pad($next_seq, 4, '0', STR_PAD_LEFT);

        $new_idx = 0;
        $first_po_id = null;
        foreach ($variant_ids as $index => $variant_id) {
            $quantity = floatval($quantities[$index]);
            $cost_price = floatval($cost_prices[$index]);
            $total_cost = $quantity * $cost_price;
            $item_notes = $notes;

            // 2. Handle New Product
            if ($variant_id === 'new') {
                $name = trim($new_names[$new_idx] ?? '');
                $brand = trim($new_brands[$new_idx] ?? '');
                $cat = trim($new_categories[$new_idx] ?? '');
                $category_name = trim($new_category_names[$new_idx] ?? '');
                $color_val = trim($new_colors[$new_idx] ?? '');
                $size_val = trim($new_sizes[$new_idx] ?? '');

                if (empty($name) || empty($brand) || empty($cat) || empty($color_val) || empty($size_val)) {
                    throw new Exception('New product details are required for new product purchase orders.');
                }
                if ($cat === 'new') {
                    if ($category_name === '') {
                        throw new Exception('Enter a category name or select an existing category.');
                    }
                    $findCategory = $conn->prepare("SELECT Category_ID FROM category WHERE LOWER(TRIM(Category_Name)) = LOWER(TRIM(?)) LIMIT 1");
                    $findCategory->execute([$category_name]);
                    $existingCategoryId = $findCategory->fetchColumn();
                    if ($existingCategoryId) {
                        $cat = (int) $existingCategoryId;
                    } else {
                        $insertCategory = $conn->prepare("INSERT INTO category (Category_Name) VALUES (?)");
                        $insertCategory->execute([$category_name]);
                        $cat = (int) $conn->lastInsertId();
                    }
                }

                // Generate product code name and find or create product immediately
                $code_name = generateUniqueCodeName($conn, $brand, $name);
                $product_id = findOrCreateProduct($conn, $name, $brand, $cat, $cost_price, $cost_price * 1.5, $code_name);

                // Generate standardized, human-readable, collision-resistant SKU
                $sku = generateSKU($conn, $brand, $name, $size_val, $color_val, $product_id);

                // Find or create size
                $stmt_sz = $conn->prepare("SELECT Size_ID FROM sizes WHERE Size = ? LIMIT 1");
                $stmt_sz->execute([$size_val]);
                $size_id = $stmt_sz->fetchColumn();
                if (!$size_id) {
                    $stmt_sz = $conn->prepare("INSERT INTO sizes (Size, Size_Unit) VALUES (?, 'US')");
                    $stmt_sz->execute([$size_val]);
                    $size_id = $conn->lastInsertId();
                }

                // Find or create color
                $stmt_cl = $conn->prepare("SELECT Color_ID FROM colors WHERE Color_Name = ? LIMIT 1");
                $stmt_cl->execute([$color_val]);
                $color_id = $stmt_cl->fetchColumn();
                if (!$color_id) {
                    $stmt_cl = $conn->prepare("INSERT INTO colors (Color_Name) VALUES (?)");
                    $stmt_cl->execute([$color_val]);
                    $color_id = $conn->lastInsertId();
                }

                // Find or create variant (barcode is NOT auto-generated anymore)
                $variant_id = findOrCreateVariant($conn, $product_id, $size_id, $color_id, $sku, null, false);

                $new_meta = [
                    'name' => $name,
                    'brand' => $brand,
                    'category_id' => $cat,
                    'color' => $color_val,
                    'size' => $size_val,
                    'sku' => $sku,
                    'cost_price' => $cost_price
                ];
                $encoded = base64_encode(json_encode(['new_product' => $new_meta]));
                $item_notes = trim(($notes ?? '') . "\nNEW_PRODUCT:" . $encoded);

                $new_idx++;
            }

            // 3. Insert Purchase Order (Auto-approve if ADMIN)
            $po_status = ($Role === 'ADMIN') ? 'APPROVED' : 'PENDING';
            $status_to_insert = !empty($po_status) ? $po_status : 'PENDING';
            // we removed Approved_By logic for purchase_orders
            $stmt = $conn->prepare("INSERT INTO purchase_orders (PO_Number, Variant_ID, Quantity_Ordered, Supplier_ID, User_ID, Cost_Price, Total_Cost, Expected_Date, Status, Notes, Reason) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$po_number, $variant_id, $quantity, $supplier_id, $User_id, $cost_price, $total_cost, $expected_date, $status_to_insert, $item_notes, $reason]);
            $po_id = $conn->lastInsertId();

            if ($first_po_id === null) {
                $first_po_id = $po_id;

                // Insert activity record only once, on the first PO item
                $trans_status = ($Role == 'ADMIN') ? 'APPROVED' : 'PENDING';
                $trans_number = generateActivityNumber($conn);
                $activity_approved_by = ($Role == 'ADMIN') ? $User_id : null;
                $stmt_act = $conn->prepare("INSERT INTO activity (Activity_Type, Activity_Number, Processed_By, Reference_ID, Supplier_ID, Approved_By, Status, Notes) VALUES ('PURCHASE ORDER', ?, ?, ?, ?, ?, ?, ?)");
                $stmt_act->execute([$trans_number, $User_id, $first_po_id, $supplier_id, $activity_approved_by, $trans_status, 'PO Request: ' . $po_number]);
                $activity_id = $conn->lastInsertId();
            }

            // Also insert into activity_details so it shows correctly in Activity Logs report
            if (!empty($variant_id)) {
                // Get current stock so the log has context (PO requests don't change stock yet, so New = Prev)
                $stmt_stock = $conn->prepare("SELECT Quantity_In_Stock FROM inventory WHERE Variant_ID = ?");
                $stmt_stock->execute([$variant_id]);
                $curr_stock = $stmt_stock->fetchColumn();
                if ($curr_stock === false)
                    $curr_stock = 0;

                $stmt_det = $conn->prepare("INSERT INTO activity_details (Activity_ID, Variant_ID, Quantity, Previous_Stock, New_Stock, Unit_Price) VALUES (?, ?, ?, ?, ?, ?)");
                // We leave QTY as the quantity ordered. Stock doesn't change yet, but report needs it.
                $stmt_det->execute([$activity_id, $variant_id, $quantity, $curr_stock, $curr_stock, $cost_price]);
            }
        }

        $conn->commit();
        file_put_contents('debug_po.log', "[" . date('Y-m-d H:i:s') . "] request_po COMMIT success. PO Number: $po_number, Items: " . count($variant_ids) . "\n", FILE_APPEND);

        $auto_note = ($Role == 'ADMIN') ? ' (Auto-Approved)' : '';
        $_SESSION['successMsg'] = "Purchase Order $po_number created successfully!$auto_note " . count($variant_ids) . " items added."
            . " <a href='uploads/$po_number.pdf' target='_blank' style='color:#3498db;text-decoration:underline;'>Download PDF</a>"
            . " | <a href='print_po.php?po_number=$po_number' target='_blank' style='color:#3498db;text-decoration:underline;'>Print PO</a>";
        header("Location: purchase_orders.php?start_po_generation=" . urlencode($po_number));
        exit;
    } catch (Exception $e) {
        $conn->rollBack();
        file_put_contents('debug_po.log', "[" . date('Y-m-d H:i:s') . "] request_po ERROR: " . $e->getMessage() . "\n", FILE_APPEND);
        $_SESSION['errorMsg'] = "Error in PO process: " . $e->getMessage();
        header("Location: purchase_orders.php");
        exit;
    }
}

// APPROVE PURCHASE ORDER (Admin Only)
if (isset($_POST['approve_po']) && ($Role == 'ADMIN')) {
    $auth_password = $_POST['auth_password'] ?? '';
    if (!verifyUserPassword($conn, $User_id, $auth_password)) {
        $_SESSION['errorMsg'] = "Invalid password. Action denied.";
        header("Location: purchase_orders.php");
        exit;
    }

    try {
        $po_id = $_POST['po_id'];
        $poNumStmt = $conn->prepare("SELECT PO_Number FROM purchase_orders WHERE Purchase_Order_ID = ?");
        $poNumStmt->execute([$po_id]);
        $targetPoNum = $poNumStmt->fetchColumn();

        // Update all line items belonging to this PO
        if ($targetPoNum) {
            $stmt = $conn->prepare("UPDATE purchase_orders SET Status = 'APPROVED' WHERE PO_Number = ?");
            $stmt->execute([$targetPoNum]);
        } else {
            $stmt = $conn->prepare("UPDATE purchase_orders SET Status = 'APPROVED' WHERE Purchase_Order_ID = ?");
            $stmt->execute([$po_id]);
        }

        // UPDATE activity with Approved_By (but keep status as PENDING until received)
        $stmt = $conn->prepare("
            UPDATE activity 
            SET Approved_By = ?, Status = 'APPROVED'
            WHERE Activity_Type = 'PURCHASE ORDER' AND Reference_ID = ?
        ");
        $stmt->execute([$User_id, $po_id]);

        // Send the supplier email notification only once the approval is completed,
        // to the supplier's registered email address (handled inside
        // generatePurchaseOrderArtifacts, which also covers the rider-assigned
        // auto-approved case by checking the APPROVED status).
        $email_sent = false;
        $po_number_for_email = is_string($targetPoNum) ? trim($targetPoNum) : '';
        if ($po_number_for_email !== '') {
            try {
                $email_sent = generatePurchaseOrderArtifacts($conn, $po_number_for_email);
            } catch (Throwable $emailEx) {
                error_log('PO Approval Email Error: ' . $emailEx->getMessage());
                $email_sent = false;
            }
        }

        $_SESSION['successMsg'] = $email_sent
            ? "Purchase Order approved successfully! Notification email sent to supplier."
            : "Purchase Order approved successfully! (Note: Supplier has no registered email or email could not be sent.)";
        header("Location: purchase_orders.php");
        exit;
    } catch (PDOException $e) {
        $_SESSION['errorMsg'] = "Error approving purchase order: " . $e->getMessage();
        header("Location: purchase_orders.php");
        exit;
    }
}

// REJECT PURCHASE ORDER (Admin Only)
if (isset($_POST['reject_po']) && ($Role == 'ADMIN')) {
    $auth_password = $_POST['auth_password'] ?? '';
    if (!verifyUserPassword($conn, $User_id, $auth_password)) {
        $_SESSION['errorMsg'] = "Invalid password. Action denied.";
        header("Location: purchase_orders.php");
        exit;
    }

    try {
        $po_id = $_POST['po_id'];
        $reject_reason = $_POST['reject_reason'] ?? 'No reason provided';
        $poNumStmt = $conn->prepare("SELECT PO_Number FROM purchase_orders WHERE Purchase_Order_ID = ?");
        $poNumStmt->execute([$po_id]);
        $targetPoNum = $poNumStmt->fetchColumn();

        // Update all line items belonging to this PO
        if ($targetPoNum) {
            $stmt = $conn->prepare("UPDATE purchase_orders SET Status = 'REJECTED', Notes = CONCAT(IFNULL(Notes, ''), '\nRejected: ', ?) WHERE PO_Number = ?");
            $stmt->execute([$reject_reason, $targetPoNum]);
        } else {
            $stmt = $conn->prepare("UPDATE purchase_orders SET Status = 'REJECTED', Notes = CONCAT(IFNULL(Notes, ''), '\nRejected: ', ?) WHERE Purchase_Order_ID = ?");
            $stmt->execute([$reject_reason, $po_id]);
        }

        // UPDATE activity
        $stmt = $conn->prepare("
            UPDATE activity 
            SET Approved_By = ?, Status = 'CANCELLED', Notes = CONCAT(IFNULL(Notes, ''), '\nRejection: ', ?)
            WHERE Activity_Type = 'PURCHASE ORDER' AND Reference_ID = ?
        ");
        $stmt->execute([$User_id, $reject_reason, $po_id]);

        $_SESSION['successMsg'] = "Purchase Order rejected.";
        header("Location: purchase_orders.php");
        exit;
    } catch (PDOException $e) {
        $_SESSION['errorMsg'] = "Error rejecting purchase order: " . $e->getMessage();
        header("Location: purchase_orders.php");
        exit;
    }
}

// CANCEL PURCHASE ORDER (Inventory Staff - only their own pending POs)
if (isset($_POST['cancel_po']) && ($Role == 'INVENTORY_STAFF' || $Role == 'ADMIN')) {
    $auth_password = $_POST['auth_password'] ?? '';
    if (!verifyUserPassword($conn, $User_id, $auth_password)) {
        $_SESSION['errorMsg'] = "Invalid password. Action denied.";
        header("Location: purchase_orders.php");
        exit;
    }

    try {
        $po_id = $_POST['po_id'];

        // Check if user owns this PO or is admin/owner
        $stmt = $conn->prepare("SELECT User_ID, Status, PO_Number FROM purchase_orders WHERE Purchase_Order_ID = ?");
        $stmt->execute([$po_id]);
        $po = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($po && ($po['User_ID'] == $User_id || $Role == 'ADMIN')) {
            if ($po['Status'] == 'PENDING') {
                $targetPoNum = $po['PO_Number'] ?? '';
                if ($targetPoNum !== '') {
                    $stmt = $conn->prepare("UPDATE purchase_orders SET Status = 'CANCELLED' WHERE PO_Number = ?");
                    $stmt->execute([$targetPoNum]);
                } else {
                    $stmt = $conn->prepare("UPDATE purchase_orders SET Status = 'CANCELLED' WHERE Purchase_Order_ID = ?");
                    $stmt->execute([$po_id]);
                }

                // UPDATE activity
                $stmt = $conn->prepare("
UPDATE activity 
SET Approved_By = ?, Status = 'CANCELLED'
WHERE Activity_Type = 'PURCHASE ORDER' AND Reference_ID = ?
");
                $stmt->execute([$User_id, $po_id]);

                $_SESSION['successMsg'] = "Purchase Order cancelled successfully.";
                header("Location: purchase_orders.php");
                exit;
            } else {
                $_SESSION['errorMsg'] = "Only PENDING orders can be cancelled.";
                header("Location: purchase_orders.php");
                exit;
            }
        } else {
            $_SESSION['errorMsg'] = "You don't have permission to cancel this order.";
            header("Location: purchase_orders.php");
            exit;
        }
    } catch (PDOException $e) {
        $_SESSION['errorMsg'] = "Error cancelling purchase order: " . $e->getMessage();
        header("Location: purchase_orders.php");
        exit;
    }
}

// RECEIVE STOCK (Admin/Staff)
if (isset($_POST['receive_stock']) && ($Role == 'ADMIN' || $Role == 'INVENTORY_STAFF')) {
    $auth_password = $_POST['auth_password'] ?? '';
    if (!verifyUserPassword($conn, $User_id, $auth_password)) {
        $_SESSION['errorMsg'] = "Invalid password. Action denied.";
        header("Location: purchase_orders.php");
        exit;
    }

    try {
        file_put_contents('debug_receive.log', "[" . date('Y-m-d H:i:s') . "] receive_stock start. POST keys: " . implode(', ', array_keys($_POST)) . "\n", FILE_APPEND);
        $rider_name = trim($_POST['rider_name'] ?? '');
        $return_reason = trim($_POST['return_reason'] ?? '');
        $item_selling_prices = is_array($_POST['item_selling_price'] ?? null)
            ? $_POST['item_selling_price']
            : (isset($_POST['item_selling_price']) ? [$_POST['item_selling_price']] : []);
        $fallback_selling_price = floatval($_POST['selling_price'] ?? ($item_selling_prices[0] ?? 0));

        // Support both single-item and batch (arrays of po_ids / quantities)
        $po_ids = is_array($_POST['po_id']) ? $_POST['po_id'] : [$_POST['po_id']];
        $quantities_received = is_array($_POST['quantity_received']) ? $_POST['quantity_received'] : [$_POST['quantity_received']];
        $quantities_returned = is_array($_POST['quantity_returned'] ?? []) ? ($_POST['quantity_returned'] ?? []) : [$_POST['quantity_returned'] ?? 0];
        $barcodes = is_array($_POST['barcode'] ?? []) ? $_POST['barcode'] : [$_POST['barcode'] ?? ''];
        $receive_colors = is_array($_POST['receive_color'] ?? []) ? $_POST['receive_color'] : [$_POST['receive_color'] ?? ''];
        $receive_sizes = is_array($_POST['receive_size'] ?? []) ? $_POST['receive_size'] : [$_POST['receive_size'] ?? ''];

        $conn->beginTransaction();
        $total_added = 0;
        $total_returned = 0;
        $po_number_used = '';
        $rtv_ids_to_email = [];

        foreach ($po_ids as $idx => $po_id) {
            $po_id = intval($po_id);
            $quantity_received = floatval($quantities_received[$idx] ?? 0);
            $quantity_returned = floatval($quantities_returned[$idx] ?? 0);
            $barcode = trim($barcodes[$idx] ?? '');
            $receive_color = trim($receive_colors[$idx] ?? '');
            $receive_size = trim($receive_sizes[$idx] ?? '');

            if ($po_id <= 0)
                continue;

            // Get PO item details
            $stmt = $conn->prepare("
                SELECT
                    po.*,
                    po.Quantity_Ordered - po.Quantity_Received AS Remaining,
                    p.Brand,
                    p.Product_ID,
                    p.Product_Name,
                    pv.SKU,
                    c.Category_Name
                FROM purchase_orders po
                LEFT JOIN product_variants pv ON po.Variant_ID = pv.Variant_ID
                LEFT JOIN products p ON pv.Product_ID = p.Product_ID
                LEFT JOIN category c ON p.Category_ID = c.Category_ID
                WHERE po.Purchase_Order_ID = ?
            ");
            $stmt->execute([$po_id]);
            $po = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$po || $po['Status'] !== 'APPROVED')
                continue;
            if ($po_number_used === '')
                $po_number_used = $po['PO_Number'];

            $remaining = max(0, floatval($po['Quantity_Ordered']) - floatval($po['Quantity_Received']));
            if ($quantity_received < 0 || $quantity_returned < 0) {
                throw new Exception("Received and returned quantities cannot be negative for PO item #$po_id.");
            }
            if ($quantity_received > $remaining + 0.001 || $quantity_returned > $remaining + 0.001 || ($quantity_received + $quantity_returned) > $remaining + 0.001) {
                throw new Exception("Received and returned quantities cannot exceed the remaining quantity ({$remaining}) for PO item #$po_id.");
            }

            $cat_name = trim($po['Category_Name'] ?? '');
            $prod_name = trim($po['Product_Name'] ?? '');
            $brand_name = trim($po['Brand'] ?? '');
            $is_sock_freebie = (stripos($cat_name, 'sock-freebies') !== false) ||
                               (stripos($cat_name, 'sock freebie') !== false) ||
                               (stripos($prod_name, 'sock-freebies') !== false) ||
                               (stripos($brand_name, 'sock-freebies') !== false);

            $row_selling_price = isset($item_selling_prices[$idx])
                ? floatval($item_selling_prices[$idx])
                : $fallback_selling_price;

            $po_cost_price = floatval($po['Cost_Price'] ?? 0);
            if ($is_sock_freebie) {
                $row_selling_price = 0;
            } elseif ($quantity_received > 0) {
                if ($row_selling_price <= 0) {
                    throw new Exception("Selling price is required and must be greater than zero for " . ($po['Product_Name'] ?: 'item') . ".");
                }
                if ($row_selling_price < $po_cost_price) {
                    throw new Exception("Selling price must not be lower than the PO cost price (₱" . number_format($po_cost_price, 2) . ") for " . ($po['Product_Name'] ?: 'item') . ".");
                }
            }

            // Expanded multi-color rows use the actual color/size variant for inventory.
            $inventory_variant_id = (int) ($po['Variant_ID'] ?? 0);
            if ($receive_color !== '' && $receive_size !== '') {
                $colorStmt = $conn->prepare("SELECT Color_ID FROM colors WHERE Color_Name = ? LIMIT 1");
                $colorStmt->execute([$receive_color]);
                $receive_color_id = $colorStmt->fetchColumn();
                if (!$receive_color_id) {
                    $colorStmt = $conn->prepare("INSERT INTO colors (Color_Name) VALUES (?)");
                    $colorStmt->execute([$receive_color]);
                    $receive_color_id = $conn->lastInsertId();
                }

                $sizeStmt = $conn->prepare("SELECT Size_ID FROM sizes WHERE Size = ? LIMIT 1");
                $sizeStmt->execute([$receive_size]);
                $receive_size_id = $sizeStmt->fetchColumn();
                if (!$receive_size_id) {
                    $sizeStmt = $conn->prepare("INSERT INTO sizes (Size, Size_Unit) VALUES (?, 'US')");
                    $sizeStmt->execute([$receive_size]);
                    $receive_size_id = $conn->lastInsertId();
                }

                $variantStmt = $conn->prepare("SELECT Variant_ID FROM product_variants WHERE Product_ID = ? AND Size_ID = ? AND Color_ID = ? LIMIT 1");
                $variantStmt->execute([$po['Product_ID'], $receive_size_id, $receive_color_id]);
                $inventory_variant_id = (int) ($variantStmt->fetchColumn() ?: 0);
                if (!$inventory_variant_id) {
                    $variantSku = generateSKU($conn, $po['Brand'] ?? '', $po['Product_Name'] ?? '', $receive_size, $receive_color, $po['Product_ID'] ?? 0);
                    $inventory_variant_id = findOrCreateVariant($conn, $po['Product_ID'], $receive_size_id, $receive_color_id, $variantSku, null, false);
                }
            }

            // -- ASSORTED BREAKDOWN PATH --
            // If the PO item's variant is Assorted (Color or Size = 'Assorted'),
            // the breakdown JSON is submitted via assorted_breakdown_[po_id]
            $bdKey = 'assorted_breakdown_' . $po_id;
            $assortedJson = trim($_POST[$bdKey] ?? '');
            $isAssortedItem = false;

            // Check if this is an assorted variant
            if (!empty($po['Variant_ID'])) {
                $stmtChk = $conn->prepare("
                    SELECT c.Color_Name, sz.Size
                    FROM product_variants pv
                    LEFT JOIN colors c ON pv.Color_ID = c.Color_ID
                    LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
                    WHERE pv.Variant_ID = ?
                ");
                $stmtChk->execute([$po['Variant_ID']]);
                $variantInfo = $stmtChk->fetch(PDO::FETCH_ASSOC);
                if (
                    !empty($assortedJson) ||
                    ($variantInfo && (
                        strtolower($variantInfo['Color_Name'] ?? '') === 'assorted' ||
                        strtolower($variantInfo['Size'] ?? '') === 'assorted' ||
                        strpos($variantInfo['Color_Name'] ?? '', ',') !== false
                    ))
                ) {
                    $isAssortedItem = true;
                }
            }

            if (($isAssortedItem || !empty($assortedJson)) && !empty($assortedJson)) {
                $breakdownRows = json_decode($assortedJson, true);
                if (!is_array($breakdownRows) || count($breakdownRows) === 0) {
                    throw new Exception("Assorted breakdown is required for this PO item (#$po_id).");
                }

                // Validate received quantity plus the automatically returned balance.
                $orderedQty = floatval($po['Quantity_Ordered']) - floatval($po['Quantity_Received']);
                $bdTotalReceived = 0;
                foreach ($breakdownRows as $bdRow) {
                    $bd_recv = isset($bdRow['qty_received']) ? floatval($bdRow['qty_received']) : floatval($bdRow['qty'] ?? 0);
                    if ($bd_recv < 0) {
                        throw new Exception("Received quantity cannot be negative for an assorted variant on PO item #$po_id.");
                    }
                    $bdTotalReceived += max(0, $bd_recv);
                }
                $assortedReturnedQty = max(0, $orderedQty - $bdTotalReceived);
                if ($bdTotalReceived + $assortedReturnedQty > $orderedQty + 0.001) {
                    throw new Exception("Received and returned quantities cannot exceed the remaining ordered quantity ($orderedQty) for PO item #$po_id.");
                }

                // Get product_id and cost from the assorted variant
                $stmtProd = $conn->prepare("
                    SELECT pv.Product_ID, p.Cost_Price, p.Product_Name, p.Brand
                    FROM product_variants pv
                    JOIN products p ON pv.Product_ID = p.Product_ID
                    WHERE pv.Variant_ID = ?
                ");
                $stmtProd->execute([$po['Variant_ID']]);
                $prodRow = $stmtProd->fetch(PDO::FETCH_ASSOC);
                if (!$prodRow) {
                    throw new Exception("Cannot find product for assorted variant on PO #$po_id.");
                }
                $assorted_product_id = $prodRow['Product_ID'];
                $unit_cost = floatval($po['Cost_Price'] ?? $prodRow['Cost_Price']);
                if (!empty($assorted_product_id)) {
                    $conn->prepare("UPDATE products SET Selling_Price = ? WHERE Product_ID = ?")
                        ->execute([$row_selling_price, $assorted_product_id]);
                }

                // Resolve Activity_ID — look up activity row by PO number (Reference_ID)
                $stmtAct = $conn->prepare("
                    SELECT Activity_ID FROM activity
                    WHERE Activity_Type = 'PURCHASE ORDER' AND Reference_ID = ?
                    ORDER BY Activity_ID DESC LIMIT 1
                ");
                $stmtAct->execute([$po_id]);
                $bd_Activity_ID = $stmtAct->fetchColumn();
                if (!$bd_Activity_ID) {
                    // Create a new activity row if none exists
                    $bd_act_number = generateActivityNumber($conn);
                    $conn->prepare("
                        INSERT INTO activity (Activity_Type, Activity_Number, Reference_ID, Transaction_Date, Status, Processed_By, Notes)
                        VALUES ('PURCHASE ORDER', ?, ?, NOW(), 'PENDING', ?, ?)
                    ")->execute([$bd_act_number, $po_id, $User_id, "PO receive started. Rider: $rider_name."]);
                    $bd_Activity_ID = $conn->lastInsertId();
                }

                $bd_total_received = 0;
                $bd_total_returned = 0;
                $receiveBarcodes = [];

                foreach ($breakdownRows as $bdRow) {
                    $bd_color = trim($bdRow['color'] ?? '');
                    $bd_size = trim($bdRow['size'] ?? '');
                    $bd_qty = floatval($bdRow['qty'] ?? 0);
                    $bd_barcode = trim($bdRow['barcode'] ?? '');
                    // Support qty_received / qty_returned split (new UI) or fall back to full qty received
                    $bd_qty_received = isset($bdRow['qty_received']) ? floatval($bdRow['qty_received']) : $bd_qty;
                    $bd_qty_returned = 0;

                    if ($bd_qty <= 0 || empty($bd_color) || empty($bd_size))
                        continue;

                    // Barcode required only when receiving (not when only returning)
                    if ($bd_barcode === '' && $bd_qty_received > 0) {
                        throw new Exception("A barcode is required for {$bd_color} / {$bd_size} (receiving {$bd_qty_received} units).");
                    }
                    if ($bd_barcode !== '') {
                        if (isset($receiveBarcodes[$bd_barcode])) {
                            throw new Exception("Duplicate barcode '$bd_barcode' detected. Each color variant must have a unique barcode.");
                        }
                        $receiveBarcodes[$bd_barcode] = true;

                        // Only block if barcode belongs to a DIFFERENT product's variant
                        $existingBarcodeStmt = $conn->prepare("
                            SELECT pv.Variant_ID FROM product_variants pv
                            WHERE pv.Barcode = ?
                            AND pv.Product_ID != ?
                            LIMIT 1
                        ");
                        $existingBarcodeStmt->execute([$bd_barcode, $assorted_product_id]);
                        if ($existingBarcodeStmt->fetchColumn()) {
                            throw new Exception("Barcode '$bd_barcode' is already used by a different product. Please use a unique barcode for {$bd_color} / {$bd_size}.");
                        }
                    }

                    // Find or create size
                    $stmtSz = $conn->prepare("SELECT Size_ID FROM sizes WHERE Size = ? LIMIT 1");
                    $stmtSz->execute([$bd_size]);
                    $bd_size_id = $stmtSz->fetchColumn();
                    if (!$bd_size_id) {
                        $conn->prepare("INSERT INTO sizes (Size, Size_Unit) VALUES (?, 'US')")->execute([$bd_size]);
                        $bd_size_id = $conn->lastInsertId();
                    }

                    // Find or create color
                    $stmtCl = $conn->prepare("SELECT Color_ID FROM colors WHERE Color_Name = ? LIMIT 1");
                    $stmtCl->execute([$bd_color]);
                    $bd_color_id = $stmtCl->fetchColumn();
                    if (!$bd_color_id) {
                        $conn->prepare("INSERT INTO colors (Color_Name) VALUES (?)")->execute([$bd_color]);
                        $bd_color_id = $conn->lastInsertId();
                    }

                    // Resolve by barcode first so a new barcode is never discarded.
                    $bd_variant_id = null;
                    if ($bd_barcode !== '') {
                        $stmtBarcodeVariant = $conn->prepare("SELECT Variant_ID, Product_ID FROM product_variants WHERE Barcode = ? LIMIT 1");
                        $stmtBarcodeVariant->execute([$bd_barcode]);
                        $barcodeVariant = $stmtBarcodeVariant->fetch(PDO::FETCH_ASSOC);
                        if ($barcodeVariant) {
                            if ((int) $barcodeVariant['Product_ID'] !== (int) $assorted_product_id) {
                                throw new Exception("Barcode '$bd_barcode' is already assigned to a different product.");
                            }
                            $bd_variant_id = (int) $barcodeVariant['Variant_ID'];
                        }
                    }

                    // Reuse a matching variant only when it has no barcode yet.
                    if (!$bd_variant_id) {
                        $stmtFindV = $conn->prepare("
                            SELECT Variant_ID, Barcode FROM product_variants
                            WHERE Product_ID = ? AND Size_ID = ? AND Color_ID = ?
                            ORDER BY CASE WHEN Barcode IS NULL OR Barcode = '' THEN 0 ELSE 1 END, Variant_ID
                            LIMIT 1
                        ");
                        $stmtFindV->execute([$assorted_product_id, $bd_size_id, $bd_color_id]);
                        $matchingVariant = $stmtFindV->fetch(PDO::FETCH_ASSOC);
                        if ($matchingVariant && empty($matchingVariant['Barcode'])) {
                            $bd_variant_id = (int) $matchingVariant['Variant_ID'];
                            $conn->prepare("UPDATE product_variants SET Barcode = ? WHERE Variant_ID = ?")
                                ->execute([$bd_barcode, $bd_variant_id]);
                        }
                    }

                    if (!$bd_variant_id) {
                        // Auto-generate a standardized, unique SKU for a genuinely new barcode variant.
                        $final_sku = generateSKU($conn, $prodRow['Brand'] ?? '', $prodRow['Product_Name'] ?? '', $bd_size, $bd_color, $assorted_product_id);

                        $conn->prepare("
                            INSERT INTO product_variants (Product_ID, Size_ID, Color_ID, SKU, Barcode)
                            VALUES (?, ?, ?, ?, ?)
                        ")->execute([$assorted_product_id, $bd_size_id, $bd_color_id, $final_sku, $bd_barcode]);
                        $bd_variant_id = (int) $conn->lastInsertId();
                    }

                    // Only add received qty to inventory (not returned)
                    if ($bd_qty_received > 0) {
                        // Update inventory
                        $stmtInv = $conn->prepare("SELECT Quantity_In_Stock FROM inventory WHERE Variant_ID = ? FOR UPDATE");
                        $stmtInv->execute([$bd_variant_id]);
                        $bd_current_stock = $stmtInv->fetchColumn();
                        if ($bd_current_stock === false) {
                            $conn->prepare("INSERT INTO inventory (Variant_ID, Quantity_In_Stock) VALUES (?, 0)")->execute([$bd_variant_id]);
                            $bd_current_stock = 0;
                        }
                        $conn->prepare("UPDATE inventory SET Quantity_In_Stock = Quantity_In_Stock + ? WHERE Variant_ID = ?")->execute([$bd_qty_received, $bd_variant_id]);

                        // Track in supplier_inventory for the ordered supplier
                        if (!empty($po['Supplier_ID']) && $po['Supplier_ID'] > 0 && !empty($bd_variant_id)) {
                            $conn->prepare("
                                INSERT INTO supplier_inventory (Variant_ID, Supplier_ID, Quantity)
                                VALUES (?, ?, ?)
                                ON DUPLICATE KEY UPDATE Quantity = Quantity + VALUES(Quantity), Last_Updated = CURRENT_TIMESTAMP
                            ")->execute([$bd_variant_id, $po['Supplier_ID'], $bd_qty_received]);
                        }

                        // Log activity_details row
                        $conn->prepare("
                            INSERT INTO activity_details (Activity_ID, Variant_ID, Quantity, Previous_Stock, New_Stock, Unit_Price)
                            VALUES (?, ?, ?, ?, ?, ?)
                        ")->execute([$bd_Activity_ID, $bd_variant_id, $bd_qty_received, $bd_current_stock, $bd_current_stock + $bd_qty_received, $unit_cost]);
                    }

                    // Create RTV for returned qty
                    if ($bd_qty_returned > 0) {
                        $rtv_status = ($Role === 'ADMIN') ? 'RETURNED' : 'PENDING';
                        $authorized_by = ($Role === 'ADMIN') ? $Full_Name : null;
                        $conn->prepare("
                            INSERT INTO rtv_records (Variant_ID, Supplier_ID, Quantity, Reason, Processor, Created_At, Status, Authorized_by, Rider_Name, PO_ID)
                            VALUES (?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?)
                        ")->execute([
                                    $bd_variant_id,
                                    $po['Supplier_ID'],
                                    $bd_qty_returned,
                                    "Returned during PO assorted delivery: " . $return_reason,
                                    $Full_Name,
                                    $rtv_status,
                                    $authorized_by,
                                    $rider_name,
                                    $po_id
                                ]);
                        $rtv_id = $conn->lastInsertId();
                        $rtv_ids_to_email[] = $rtv_id;
                    }

                    $bd_total_received += $bd_qty_received;
                    $bd_total_returned += $bd_qty_returned;
                    $total_added += $bd_qty_received;
                    $total_returned += $bd_qty_returned;
                }

                // Return the unreceived balance as one seller-facing RTV.
                $bd_total_returned = $assortedReturnedQty;
                if ($bd_total_returned > 0) {
                    $rtv_status = ($Role === 'ADMIN') ? 'RETURNED' : 'PENDING';
                    $authorized_by = ($Role === 'ADMIN') ? $Full_Name : null;
                    $conn->prepare("
                        INSERT INTO rtv_records (Variant_ID, Supplier_ID, Quantity, Reason, Processor, Created_At, Status, Authorized_by, Rider_Name, PO_ID)
                        VALUES (?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?)
                    ")->execute([
                                $po['Variant_ID'],
                                $po['Supplier_ID'],
                                $bd_total_returned,
                                "Automatically returned from assorted PO delivery: " . $return_reason,
                                $Full_Name,
                                $rtv_status,
                                $authorized_by,
                                $rider_name,
                                $po_id
                            ]);
                    $rtv_ids_to_email[] = $conn->lastInsertId();
                }

                $po_new_received = $po['Quantity_Received'] + $bd_total_received;
                $po_total_processed = $po_new_received + $bd_total_returned;

                $new_status = ($po_total_processed >= $po['Quantity_Ordered']) ? 'RECEIVED' : 'APPROVED';

                // Mark PO item as RECEIVED or keep APPROVED if partially processed
                $conn->prepare("
                    UPDATE purchase_orders
                    SET Quantity_Received = ?, Status = ?, Received_Date = ?
                    WHERE Purchase_Order_ID = ?
                ")->execute([$po_new_received, $new_status, date('Y-m-d'), $po_id]);

                // Update activity row
                $conn->prepare("
                    UPDATE activity
                    SET Status = 'COMPLETED', Received_By = ?, Rider_Name = ?, Processed_By = ?,
                        Notes = CONCAT(IFNULL(Notes,''), ?)
                    WHERE Activity_ID = ?
                ")->execute([
                            $User_id,
                            $rider_name,
                            $User_id,
                            "\n[" . date('Y-m-d H:i') . "] Assorted breakdown processed (Received: {$bd_total_received}, Returned: {$bd_total_returned}). Rider: $rider_name.",
                            $bd_Activity_ID
                        ]);

                continue; // Skip normal single-variant receive for this po_id
            }
            // -- END ASSORTED BREAKDOWN PATH --

            $new_total_received = $po['Quantity_Received'] + $quantity_received;
            if ($new_total_received > $po['Quantity_Ordered']) {
                $new_total_received = $po['Quantity_Ordered'];
                $quantity_received = $new_total_received - $po['Quantity_Received'];
            }

            $total_processed = $new_total_received + $quantity_returned;
            $new_status = ($total_processed >= $po['Quantity_Ordered']) ? 'RECEIVED' : 'APPROVED';
            $received_date = ($new_status === 'RECEIVED') ? date('Y-m-d') : null;

            // Update purchase_orders row
            $stmt = $conn->prepare("
                UPDATE purchase_orders
                SET Quantity_Received = ?, Status = ?, Received_Date = ?
                WHERE Purchase_Order_ID = ?
            ");
            $stmt->execute([$new_total_received, $new_status, $received_date, $po_id]);

            if ($quantity_received > 0) {
                if ($barcode === '') {
                    throw new Exception("A barcode is required for the variant being received.");
                }

                if ($receive_color === '' && !$is_sock_freebie && !empty($po['Product_ID'])) {
                    $conn->prepare("UPDATE products SET Selling_Price = ? WHERE Product_ID = ?")
                        ->execute([$row_selling_price, $po['Product_ID']]);
                }

                // Resolve Activity_ID — look up activity row by PO number (Reference_ID)
                $stmtAct = $conn->prepare("
                    SELECT Activity_ID FROM activity
                    WHERE Activity_Type = 'PURCHASE ORDER' AND Reference_ID = ?
                    ORDER BY Activity_ID DESC LIMIT 1
                ");
                $stmtAct->execute([$po_id]);
                $Activity_ID = $stmtAct->fetchColumn();
                if (!$Activity_ID) {
                    $act_number = generateActivityNumber($conn);
                    $conn->prepare("
                        INSERT INTO activity (Activity_Type, Activity_Number, Reference_ID, Transaction_Date, Status, Processed_By, Notes)
                        VALUES ('PURCHASE ORDER', ?, ?, NOW(), 'PENDING', ?, 'PO receive started.')
                    ")->execute([$act_number, $po_id, $User_id]);
                    $Activity_ID = $conn->lastInsertId();
                }

                if ($new_status === 'RECEIVED') {
                    $conn->prepare("UPDATE activity SET Received_By = ? WHERE Activity_ID = ?")
                        ->execute([$User_id, $Activity_ID]);
                }

                // Ensure the target inventory variant exists.
                if (empty($inventory_variant_id)) {
                    $stmt_taken = $conn->prepare("SELECT Variant_ID FROM product_variants WHERE Barcode = ? LIMIT 1");
                    $stmt_taken->execute([$barcode]);
                    if ($stmt_taken->fetchColumn()) {
                        throw new Exception("Barcode '$barcode' is already assigned to a different product variant.");
                    }
                    // Create missing plain variant (no size/color) for legacy POs
                    $conn->prepare("INSERT INTO product_variants (Product_ID, SKU, Barcode) VALUES (?, ?, ?)")
                        ->execute([$po['Product_ID'], 'LEGACY-GEN-' . time(), $barcode]);
                    $inventory_variant_id = $conn->lastInsertId();

                    if (empty($inventory_variant_id)) {
                        throw new Exception('Unable to determine variant for received PO row #' . $po_id);
                    }
                    $conn->prepare("UPDATE purchase_orders SET Variant_ID = ? WHERE Purchase_Order_ID = ?")
                        ->execute([$inventory_variant_id, $po_id]);
                } elseif ($receive_color === '') {
                    $stmt_check = $conn->prepare("SELECT Barcode FROM product_variants WHERE Variant_ID = ?");
                    $stmt_check->execute([$inventory_variant_id]);
                    $existing_barcode = $stmt_check->fetchColumn();
                    if (empty($existing_barcode)) {
                        $stmt_taken = $conn->prepare("SELECT Variant_ID FROM product_variants WHERE Barcode = ? AND Variant_ID != ? LIMIT 1");
                        $stmt_taken->execute([$barcode, $inventory_variant_id]);
                        if ($stmt_taken->fetchColumn()) {
                            throw new Exception("Barcode '$barcode' is already assigned to a different product variant.");
                        }
                        $conn->prepare("UPDATE product_variants SET Barcode = ? WHERE Variant_ID = ?")
                            ->execute([$barcode, $inventory_variant_id]);
                    }
                }

                // Update existing product row's selling price in place.
                if (!empty($po['Product_ID'])) {
                    $conn->prepare("UPDATE products SET Selling_Price = ? WHERE Product_ID = ?")
                        ->execute([$row_selling_price, $po['Product_ID']]);
                }
                $stmt = $conn->prepare("SELECT Quantity_In_Stock FROM inventory WHERE Variant_ID = ? FOR UPDATE");
                $stmt->execute([$inventory_variant_id]);
                $current_stock = $stmt->fetchColumn();
                if ($current_stock === false) {
                    $conn->prepare("INSERT INTO inventory (Variant_ID, Quantity_In_Stock) VALUES (?, 0)")
                        ->execute([$inventory_variant_id]);
                    $current_stock = 0;
                }
                $conn->prepare("UPDATE inventory SET Quantity_In_Stock = Quantity_In_Stock + ? WHERE Variant_ID = ?")
                    ->execute([$quantity_received, $inventory_variant_id]);

                // Track in supplier_inventory for the ordered supplier
                if (!empty($po['Supplier_ID']) && $po['Supplier_ID'] > 0 && !empty($inventory_variant_id)) {
                    $conn->prepare("
                        INSERT INTO supplier_inventory (Variant_ID, Supplier_ID, Quantity)
                        VALUES (?, ?, ?)
                        ON DUPLICATE KEY UPDATE Quantity = Quantity + VALUES(Quantity), Last_Updated = CURRENT_TIMESTAMP
                    ")->execute([$inventory_variant_id, $po['Supplier_ID'], $quantity_received]);
                }

                // Record the receipt with the actual stock before and after values.
                $conn->prepare("
                    INSERT INTO activity_details
                        (Activity_ID, Variant_ID, Quantity, Previous_Stock, New_Stock, Unit_Price)
                    VALUES (?, ?, ?, ?, ?, ?)
                ")->execute([
                            $Activity_ID,
                            $inventory_variant_id,
                            $quantity_received,
                            $current_stock,
                            $current_stock + $quantity_received,
                            $po_cost_price
                        ]);

                $total_added += $quantity_received;
            }

            // Handle RTV if items returned
            if ($quantity_returned > 0) {
                if (empty($inventory_variant_id)) {
                    // Create missing plain variant for legacy POs being returned
                    $conn->prepare("INSERT INTO product_variants (Product_ID, SKU, Barcode) VALUES (?, ?, ?)")
                        ->execute([$po['Product_ID'], 'LEGACY-RTV-' . time(), null]);
                    $inventory_variant_id = $conn->lastInsertId();

                    if (empty($inventory_variant_id)) {
                        throw new Exception('Unable to determine variant for returned PO row #' . $po_id);
                    }
                    $conn->prepare("UPDATE purchase_orders SET Variant_ID = ? WHERE Purchase_Order_ID = ?")
                        ->execute([$inventory_variant_id, $po_id]);
                }
                $rtv_status = ($Role === 'ADMIN') ? 'RETURNED' : 'PENDING';
                $authorized_by = ($Role === 'ADMIN') ? $Full_Name : null;
                $conn->prepare("
                    INSERT INTO rtv_records (Variant_ID, Supplier_ID, Quantity, Reason, Processor, Created_At, Status, Authorized_by, Rider_Name, PO_ID)
                    VALUES (?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?)
                ")->execute([
                            $inventory_variant_id,
                            $po['Supplier_ID'],
                            $quantity_returned,
                            "Returned during PO delivery: " . $return_reason,
                            $Full_Name,
                            $rtv_status,
                            $authorized_by,
                            $rider_name,
                            $po_id
                        ]);
                $rtv_id = $conn->lastInsertId();
                $total_returned += $quantity_returned;
                $rtv_ids_to_email[] = $rtv_id;
            }

            // UPDATE activity notes
            $receive_notes = "\n[" . date('Y-m-d H:i') . "] Received $quantity_received, Returned $quantity_returned. Rider: $rider_name.";
            $conn->prepare("
                UPDATE activity
                SET Status = ?, Rider_Name = ?, Processed_By = ?, Received_By = ?, Notes = CONCAT(IFNULL(Notes, ''), ?)
                WHERE Activity_Type = 'PURCHASE ORDER' AND Reference_ID = ?
            ")->execute([
                        ($new_status === 'RECEIVED' ? 'COMPLETED' : 'PENDING'),
                        $rider_name,
                        $User_id,
                        $User_id,
                        $receive_notes,
                        $po_id
                    ]);
        }

        $conn->commit();
        file_put_contents('debug_receive.log', "[" . date('Y-m-d H:i:s') . "] receive_stock COMMIT. Added: $total_added units, Returned: $total_returned units.\n", FILE_APPEND);

        // Trigger RTV Emails after transaction is committed successfully
        $email_errors = [];
        if (!empty($rtv_ids_to_email)) {
            foreach ($rtv_ids_to_email as $rid) {
                try {
                    if (!triggerRTVEmail($conn, $rid)) {
                        $email_errors[] = "RTV ID $rid failed to send";
                    }
                } catch (Exception $e) {
                    $email_errors[] = "RTV ID $rid: " . $e->getMessage();
                }
            }
        }

        $msg = "Stock received successfully! Added $total_added units to inventory.";
        if ($total_returned > 0) {
            $msg .= " $total_returned units recorded as PENDING RTV";
            if (empty($email_errors)) {
                $msg .= " and supplier email notification sent.";
            } else {
                // Add warning about email failures
                $msg .= " but email notification FAILED: " . implode("; ", $email_errors);
                error_log("RTV Email failures: " . implode(" | ", $email_errors));
            }
        }
        $_SESSION['successMsg'] = $msg;
        header("Location: purchase_orders.php");
        exit;

    } catch (Exception $e) {
        if ($conn->inTransaction())
            $conn->rollback();
        file_put_contents('debug_receive.log', "[" . date('Y-m-d H:i:s') . "] receive_stock ERROR: " . $e->getMessage() . "\n", FILE_APPEND);
        $_SESSION['errorMsg'] = "Error receiving stock: " . $e->getMessage();
        header("Location: purchase_orders.php");
        exit;
    }
}

// ========== FETCH DATA ==========

// Get filter status (same filtering style as rtv.php)
$filter_status = strtolower(trim($_GET['status'] ?? 'all'));
$valid_statuses = ['all', 'pending', 'approved', 'completed', 'received', 'cancelled', 'rejected'];
if (!in_array($filter_status, $valid_statuses, true)) {
    $filter_status = 'all';
}
// 'completed' is an alias of the purchase 'received' (completed) state,
// matching the Completed filter in rtv.php while preserving the existing Received filter.
$filter_status_for_query = ($filter_status === 'completed') ? 'received' : $filter_status;
$search = trim($_GET['search'] ?? '');

$poStatusExpr = "
    CASE 
        WHEN SUM(CASE WHEN po.Status = 'PENDING' THEN 1 ELSE 0 END) > 0 THEN 'PENDING'
        WHEN SUM(CASE WHEN po.Status = 'CANCELLED' THEN 1 ELSE 0 END) = COUNT(*) THEN 'CANCELLED'
        WHEN SUM(CASE WHEN po.Status = 'REJECTED' THEN 1 ELSE 0 END) = COUNT(*) THEN 'REJECTED'
        WHEN SUM(CASE WHEN po.Status = 'RECEIVED' THEN 1 ELSE 0 END) = COUNT(*) THEN 'RECEIVED'
        WHEN SUM(CASE WHEN po.Status = 'APPROVED' THEN 1 ELSE 0 END) > 0 THEN 'APPROVED'
        ELSE COALESCE(NULLIF(MIN(po.Status), ''), 'PENDING')
    END
";

// Build WHERE clause (row-level search by PO number, product, brand, supplier)
$whereConditions = ["1=1"];
$params = [];

if ($search !== '') {
    $whereConditions[] = "(po.PO_Number LIKE :search OR p.Product_Name LIKE :search OR p.Brand LIKE :search OR s.Supplier_Name LIKE :search)";
    $params[':search'] = "%$search%";
}

$whereSQL = implode(" AND ", $whereConditions);

// Status filtering is applied at the unique Purchase Order level via HAVING
$havingConditions = [];
if ($filter_status_for_query !== 'all') {
    $havingConditions[] = "({$poStatusExpr}) = :status";
    $params[':status'] = strtoupper($filter_status_for_query);
}
$havingSQL = !empty($havingConditions) ? "HAVING " . implode(" AND ", $havingConditions) : "";

// Fetch Purchase Orders
try {
    $sql = "
        SELECT
            MIN(po.Purchase_Order_ID) AS Purchase_Order_ID,
            po.PO_Number,
            po.Supplier_ID,
            s.Supplier_Name,
            s.Contact_Number AS Supplier_Contact,
            CONCAT(u.First_Name, ' ', u.Last_Name) AS Requested_By,
            {$poStatusExpr} AS Status,
            MAX(po.Order_Date) AS Order_Date,
            MIN(po.Expected_Date) AS Expected_Date,
            SUM(po.Quantity_Ordered) AS Quantity_Ordered,
            SUM(po.Quantity_Received) AS Quantity_Received,
            SUM(po.Total_Cost) AS Total_Cost,
            MIN(po.Notes) AS Notes,
            MIN(po.Reason) AS Reason,
            MIN(t.Approved_By) AS Approved_By,
            MIN(CONCAT(approver.First_Name, ' ', approver.Last_Name)) AS Approved_By_Name,
            MIN(t.Received_By) AS Received_By,
            MIN(CONCAT(receiver.First_Name, ' ', receiver.Last_Name)) AS Received_By_Name,
            MIN(cat.Category_Name) AS Category_Name,
            MIN(p.Brand) AS Brand,
            MIN(p.Product_Name) AS Product_Name,
            MIN(p.Cost_Price) AS Product_Cost,
            MIN(p.Selling_Price) AS Selling_Price,
            MIN(pv.SKU) AS SKU,
            MIN(sz.Size) AS Size,
            MIN(sz.Size_Unit) AS Size_Unit,
            MIN(c.Color_Name) AS Color_Name,
            MAX(po.Received_Date) AS Received_Date
        FROM purchase_orders po
        LEFT JOIN product_variants pv ON po.Variant_ID = pv.Variant_ID
        LEFT JOIN products p ON pv.Product_ID = p.Product_ID
        LEFT JOIN category cat ON p.Category_ID = cat.Category_ID
        LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
        LEFT JOIN colors c ON pv.Color_ID = c.Color_ID
        INNER JOIN supplier s ON po.Supplier_ID = s.Supplier_ID
        INNER JOIN users u ON po.User_ID = u.User_ID
        LEFT JOIN activity t ON t.Activity_Type = 'PURCHASE ORDER' AND t.Reference_ID = po.Purchase_Order_ID
        LEFT JOIN users approver ON t.Approved_By = approver.User_ID
        LEFT JOIN users receiver ON t.Received_By = receiver.User_ID
        WHERE $whereSQL
        GROUP BY po.PO_Number
        $havingSQL
        ORDER BY 
            DATE(MAX(po.Order_Date)) DESC,
            CASE {$poStatusExpr}
                WHEN 'PENDING' THEN 1
                WHEN 'APPROVED' THEN 2
                WHEN 'RECEIVED' THEN 3
                WHEN 'REJECTED' THEN 4
                WHEN 'CANCELLED' THEN 5
                ELSE 6
            END,
            MAX(po.Order_Date) DESC
    ";

    // Pagination Logic based on unique Purchase Orders
    $records_per_page = 25;
    $countSql = "
        SELECT COUNT(*) FROM (
            SELECT po.PO_Number
            FROM purchase_orders po 
            LEFT JOIN product_variants pv ON po.Variant_ID = pv.Variant_ID
            LEFT JOIN products p ON pv.Product_ID = p.Product_ID
            INNER JOIN supplier s ON po.Supplier_ID = s.Supplier_ID
            WHERE $whereSQL
            GROUP BY po.PO_Number
            $havingSQL
        ) AS filtered_pos
    ";
    $countStmt = $conn->prepare($countSql);
    $countStmt->execute($params);
    $total_records = (int) $countStmt->fetchColumn();
    $total_pages = ceil($total_records / $records_per_page);

    $current_page = (isset($_GET['page']) && is_numeric($_GET['page'])) ? (int) $_GET['page'] : 1;
    if ($current_page > $total_pages && $total_pages > 0)
        $current_page = $total_pages;
    if ($current_page < 1)
        $current_page = 1;
    $offset = ($current_page - 1) * $records_per_page;

    $sql .= " LIMIT $records_per_page OFFSET $offset";

    $stmt = $conn->prepare($sql);
    $stmt->execute($params);
    $purchase_order_rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Group multiple rows for the same PO number into a single PO transaction representation.
    $purchase_orders = [];
    foreach ($purchase_order_rows as $row) {
        $po_number = $row['PO_Number'];
        if (!isset($purchase_orders[$po_number])) {
            $purchase_orders[$po_number] = [
                'Purchase_Order_ID' => $row['Purchase_Order_ID'],
                'PO_Number' => $row['PO_Number'],
                'User_ID' => $row['User_ID'] ?? null,
                'Supplier_ID' => $row['Supplier_ID'],
                'Supplier_Name' => $row['Supplier_Name'],
                'Supplier_Contact' => $row['Supplier_Contact'],
                'Requested_By' => $row['Requested_By'],
                'Approved_By_Name' => $row['Approved_By_Name'],
                'Received_By_Name' => $row['Received_By_Name'],
                'Status' => $row['Status'],
                'Order_Date' => $row['Order_Date'],
                'Expected_Date' => $row['Expected_Date'],
                'Received_Date' => $row['Received_Date'] ?? null,
                'Total_Cost' => 0,
                'Quantity_Ordered' => 0,
                'Quantity_Received' => 0,
                'Selling_Price' => $row['Selling_Price'] ?? 0,
                'Items' => [],
                'Summary_Product' => $row['Brand'] . ' ' . $row['Product_Name'],
                'Summary_SKU' => $row['SKU'],
                'Summary_Size' => $row['Size'],
                'Summary_Size_Unit' => $row['Size_Unit'],
                'Summary_Color' => $row['Color_Name'],
                'Summary_Category' => $row['Category_Name'],
            ];
        }

        $purchase_orders[$po_number]['Quantity_Ordered'] += floatval($row['Quantity_Ordered']);
        $purchase_orders[$po_number]['Quantity_Received'] += floatval($row['Quantity_Received']);
        $purchase_orders[$po_number]['Total_Cost'] += floatval($row['Total_Cost']);
        $purchase_orders[$po_number]['Items'][] = [
            'Purchase_Order_ID' => $row['Purchase_Order_ID'] ?? null,
            'Variant_ID' => $row['Variant_ID'] ?? null,
            'Product_ID' => $row['Product_ID'] ?? null,
            'Product_Name' => $row['Product_Name'] ?? ($row['Product_Name'] ?? ''),
            'Brand' => $row['Brand'] ?? '',
            'SKU' => $row['SKU'] ?? '',
            'Size' => $row['Size'] ?? '',
            'Size_Unit' => $row['Size_Unit'] ?? '',
            'Color_Name' => $row['Color_Name'] ?? '',
            'Category_Name' => $row['Category_Name'] ?? '',
            'Quantity_Ordered' => $row['Quantity_Ordered'] ?? 0,
            'Quantity_Received' => $row['Quantity_Received'] ?? 0,
            'Cost_Price' => $row['Cost_Price'] ?? 0,
            'Selling_Price' => $row['Selling_Price'] ?? 0,
            'Total_Cost' => $row['Total_Cost'] ?? 0,
            'Status' => $row['Status'] ?? '',
            'Notes' => $row['Notes'] ?? '',
            'Reason' => $row['Reason'] ?? '',
        ];
    }
    // Fetch detailed item rows for the PO numbers on this page to ensure each item's fields exist
    $po_numbers = array_keys($purchase_orders);
    if (count($po_numbers) > 0) {
        $placeholders = implode(',', array_fill(0, count($po_numbers), '?'));
        $detailSql = "
            SELECT po.*, pv.SKU, pv.Barcode, p.Product_Name, p.Brand, pv.Variant_ID, p.Product_ID, p.Cost_Price AS Current_Product_Cost, p.Selling_Price, sz.Size, sz.Size_Unit, c.Color_Name, cat.Category_Name
            FROM purchase_orders po
            LEFT JOIN product_variants pv ON po.Variant_ID = pv.Variant_ID
            LEFT JOIN products p ON pv.Product_ID = p.Product_ID
            LEFT JOIN category cat ON p.Category_ID = cat.Category_ID
            LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
            LEFT JOIN colors c ON pv.Color_ID = c.Color_ID
            WHERE po.PO_Number IN ($placeholders)
            ORDER BY po.PO_Number, po.Purchase_Order_ID
        ";
        $detailStmt = $conn->prepare($detailSql);
        $detailStmt->execute($po_numbers);
        $detailRows = $detailStmt->fetchAll(PDO::FETCH_ASSOC);

        // Reset aggregated counters and replace Items with actual detail rows
        foreach ($purchase_orders as $pn => &$grp) {
            $grp['Items'] = [];
            $grp['Quantity_Ordered'] = 0;
            $grp['Quantity_Received'] = 0;
            $grp['Total_Cost'] = 0;
        }
        unset($grp);

        foreach ($detailRows as $drow) {
            $pn = $drow['PO_Number'];
            if (!isset($purchase_orders[$pn]))
                continue;
            $purchase_orders[$pn]['Items'][] = [
                'Purchase_Order_ID' => $drow['Purchase_Order_ID'],
                'Variant_ID' => $drow['Variant_ID'],
                'Product_ID' => $drow['Product_ID'],
                'Product_Name' => $drow['Product_Name'],
                'Brand' => $drow['Brand'],
                'SKU' => $drow['SKU'],
                'Barcode' => $drow['Barcode'],
                'Size' => $drow['Size'],
                'Size_Unit' => $drow['Size_Unit'],
                'Color_Name' => $drow['Color_Name'],
                'Category_Name' => $drow['Category_Name'] ?? '',
                'Quantity_Ordered' => $drow['Quantity_Ordered'],
                'Quantity_Received' => $drow['Quantity_Received'],
                'Cost_Price' => $drow['Cost_Price'] ?? 0,
                'Selling_Price' => $drow['Selling_Price'] ?? 0,
                'Total_Cost' => $drow['Total_Cost'] ?? ($drow['Quantity_Ordered'] * ($drow['Cost_Price'] ?? 0)),
                'Status' => $drow['Status'],
                'Notes' => $drow['Notes'],
                'Reason' => $drow['Reason'],
            ];

            $purchase_orders[$pn]['Quantity_Ordered'] += floatval($drow['Quantity_Ordered']);
            $purchase_orders[$pn]['Quantity_Received'] += floatval($drow['Quantity_Received']);
            $purchase_orders[$pn]['Total_Cost'] += floatval($drow['Total_Cost']);
        }

        // Populate top-level representative fields from the first item so template references work
        foreach ($purchase_orders as $pn => &$grp) {
            if (!empty($grp['Items'][0])) {
                $first = $grp['Items'][0];
                $grp['Brand'] = $first['Brand'] ?? ($grp['Brand'] ?? '');
                $grp['Product_Name'] = $first['Product_Name'] ?? ($grp['Product_Name'] ?? '');
                $grp['SKU'] = $first['SKU'] ?? ($grp['SKU'] ?? '');
                $grp['Size'] = $first['Size'] ?? ($grp['Size'] ?? '');
                $grp['Size_Unit'] = $first['Size_Unit'] ?? ($grp['Size_Unit'] ?? '');
                $grp['Color_Name'] = $first['Color_Name'] ?? ($grp['Color_Name'] ?? '');
                $grp['Cost_Price'] = $first['Cost_Price'] ?? ($grp['Cost_Price'] ?? 0);
                $grp['Selling_Price'] = $first['Selling_Price'] ?? ($grp['Selling_Price'] ?? 0);
                $grp['Variant_ID'] = $first['Variant_ID'] ?? ($grp['Variant_ID'] ?? null);
                $grp['Product_ID'] = $first['Product_ID'] ?? ($grp['Product_ID'] ?? null);
                $grp['User_ID'] = $first['User_ID'] ?? ($grp['User_ID'] ?? null);
                $grp['Category_Name'] = $first['Category_Name'] ?? ($grp['Category_Name'] ?? '');
            }
        }
        unset($grp);

        // Fetch assorted breakdown from activity_details for received POs
        $received_po_ids = [];
        foreach ($purchase_orders as $pn => $grp) {
            if ($grp['Status'] === 'RECEIVED' || $grp['Status'] === 'COMPLETED') {
                foreach ($grp['Items'] as $item) {
                    $received_po_ids[] = $item['Purchase_Order_ID'];
                }
            }
        }

        if (count($received_po_ids) > 0) {
            $bd_placeholders = implode(',', array_fill(0, count($received_po_ids), '?'));
            $bdSql = "
                SELECT
                    ad.Variant_ID,
                    ad.Quantity,
                    pv.SKU,
                    pv.Barcode,
                    p.Product_Name,
                    p.Brand,
                    sz.Size,
                    sz.Size_Unit,
                    c.Color_Name,
                    a.Reference_ID AS PO_ID
                FROM activity_details ad
                JOIN activity a ON ad.Activity_ID = a.Activity_ID
                JOIN product_variants pv ON ad.Variant_ID = pv.Variant_ID
                JOIN products p ON pv.Product_ID = p.Product_ID
                LEFT JOIN sizes sz ON pv.Size_ID = sz.Size_ID
                LEFT JOIN colors c ON pv.Color_ID = c.Color_ID
                WHERE a.Activity_Type = 'PURCHASE ORDER'
                  AND a.Reference_ID IN ($bd_placeholders)
                ORDER BY a.Reference_ID, ad.Detail_ID
            ";
            $bdStmt = $conn->prepare($bdSql);
            $bdStmt->execute($received_po_ids);
            $bdRows = $bdStmt->fetchAll(PDO::FETCH_ASSOC);

            // Group breakdown rows by PO_ID
            $breakdownByPO = [];
            foreach ($bdRows as $br) {
                $breakdownByPO[$br['PO_ID']][] = $br;
            }

            // Inject into the matching PO Items
            foreach ($purchase_orders as $pn => &$grp) {
                foreach ($grp['Items'] as $idx => &$item) {
                    $poId = $item['Purchase_Order_ID'];
                    // Check if this item is assorted (color or size is 'Assorted')
                    $isAssorted = (stripos($item['Color_Name'] ?? '', 'assorted') !== false)
                        || (stripos($item['Size'] ?? '', 'assorted') !== false);
                    if ($isAssorted && isset($breakdownByPO[$poId])) {
                        $item['Assorted_Breakdown'] = $breakdownByPO[$poId];
                    }
                }
            }
            unset($grp, $item);
        }
    }

    $purchase_orders = array_values($purchase_orders);

    // Get stats based on unique Purchase Order key (PO_Number)
    $statsSql = "
        SELECT 
            COUNT(CASE WHEN PO_Status = 'PENDING' THEN 1 END) AS total_pending,
            COUNT(CASE WHEN PO_Status = 'APPROVED' THEN 1 END) AS total_approved,
            COUNT(CASE WHEN PO_Status = 'RECEIVED' THEN 1 END) AS total_received,
            COALESCE(SUM(CASE WHEN PO_Status IN ('PENDING', 'APPROVED') THEN total_po_cost ELSE 0 END), 0) AS total_value
        FROM (
            SELECT 
                po.PO_Number,
                SUM(po.Total_Cost) AS total_po_cost,
                {$poStatusExpr} AS PO_Status
            FROM purchase_orders po
            GROUP BY po.PO_Number
        ) AS po_summary
    ";
    $statsRow = $conn->query($statsSql)->fetch(PDO::FETCH_ASSOC);
    $totalPending = (int) ($statsRow['total_pending'] ?? 0);
    $totalApproved = (int) ($statsRow['total_approved'] ?? 0);
    $totalReceived = (int) ($statsRow['total_received'] ?? 0);
    $totalValue = (float) ($statsRow['total_value'] ?? 0);

    // Get low stock items for quick request
    $lowStockItems = $conn->query("
        SELECT 
            pv.Variant_ID,
            pv.SKU,
            p.Product_Name,
            p.Brand,
            p.Cost_Price,
            sz.Size,
            sz.Size_Unit,
            c.Color_Name,
            i.Quantity_In_Stock,
            p.Product_ID
        FROM inventory i
        INNER JOIN product_variants pv ON i.Variant_ID = pv.Variant_ID
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        INNER JOIN sizes sz ON pv.Size_ID = sz.Size_ID
        INNER JOIN colors c ON pv.Color_ID = c.Color_ID
        WHERE i.Quantity_In_Stock <= 2 AND p.Status = 'ACTIVE'
                    AND NOT EXISTS (
                            SELECT 1
                            FROM purchase_orders active_po
                            WHERE active_po.Variant_ID = pv.Variant_ID
                                AND active_po.Status IN ('PENDING', 'APPROVED')
                    )
        ORDER BY i.Quantity_In_Stock ASC, p.Product_Name
        LIMIT 10
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Get variants for dropdown
    $variants = $conn->query("
        SELECT 
            pv.Variant_ID,
            pv.SKU,
            p.Product_Name,
            p.Brand,
            p.Cost_Price,
            sz.Size,
            sz.Size_Unit,
            c.Color_Name,
            i.Quantity_In_Stock
        FROM product_variants pv
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        INNER JOIN sizes sz ON pv.Size_ID = sz.Size_ID
        INNER JOIN colors c ON pv.Color_ID = c.Color_ID
        LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
        WHERE p.Status = 'ACTIVE'
        ORDER BY p.Product_Name, sz.Size, c.Color_Name
    ")->fetchAll(PDO::FETCH_ASSOC);

    // Get active suppliers only
    $suppliers = $conn->query("SELECT * FROM supplier WHERE Is_Active = 1 ORDER BY Supplier_Name")->fetchAll(PDO::FETCH_ASSOC);

    // Get categories for Quick Add
    $categories = $conn->query("SELECT * FROM category ORDER BY Category_Name")->fetchAll(PDO::FETCH_ASSOC);


} catch (PDOException $e) {
    $purchase_orders = [];
    $lowStockItems = [];
    $variants = [];
    $suppliers = [];
    $errorMsg = "Database error: " . $e->getMessage();
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Purchase Orders - Kicks on the South</title>

    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">

    <!-- Main Styles -->
    <link rel="stylesheet" href="style.css">
    <style>
        html,
        body {
            min-height: 100vh;
            overflow-x: hidden;
        }

        #receiveModal[style*="display: block"],
        #receiveModal[style*="display: flex"] {
            display: flex !important;
            align-items: center !important;
            justify-content: center !important;
        }

        #requestModal[style*="display: block"],
        #requestModal[style*="display: flex"] {
            display: flex !important;
            align-items: flex-start !important;
            justify-content: center !important;
            overflow: hidden !important;
        }

        html:has(#requestModal[style*="display: block"]),
        html:has(#requestModal[style*="display: flex"]) {
            scrollbar-gutter: stable;
        }

        #receiveModal .modal-content {
            max-width: 700px !important;
            width: 95% !important;
            margin: auto !important;
            max-height: calc(100vh - 30px) !important;
            overflow-x: hidden !important;
            overflow-y: auto !important;
            -webkit-overflow-scrolling: touch;
        }

        #requestModal .modal-content {
            max-width: 700px !important;
            width: 95% !important;
            margin: 0 auto !important;
            max-height: 100% !important;
            overflow: hidden !important;
            display: flex !important;
            flex-direction: column !important;
        }

        #requestModal .modal-content > .modal-header {
            flex-shrink: 0;
        }

        #requestModal #poRequestForm {
            display: flex;
            flex-direction: column;
            flex: 1 1 auto;
            min-height: 0;
        }

        #requestModal #po_modal_error {
            flex-shrink: 0;
        }

        #requestModal .po-modal-scrollarea {
            flex: 1 1 auto;
            min-height: 0;
            overflow-y: auto;
            -webkit-overflow-scrolling: touch;
            scrollbar-width: thin;
            scrollbar-color: #e74c3c transparent;
        }

        #requestModal .po-modal-scrollarea::-webkit-scrollbar {
            width: 6px;
        }

        #requestModal .po-modal-scrollarea::-webkit-scrollbar-track {
            background: transparent;
        }

        #requestModal .po-modal-scrollarea::-webkit-scrollbar-thumb {
            background: #e74c3c;
            border-radius: 10px;
        }

        #requestModal #poRequestForm > div:last-child {
            flex-shrink: 0;
        }

        #receiveModal .bd-color,
        #receiveModal .bd-size {
            box-sizing: border-box !important;
            width: 100% !important;
            max-width: 100% !important;
            min-width: 0 !important;
        }

        #receiveModal tbody tr:has(> .bd-color) > td:first-child {
            vertical-align: middle;
        }

        .main-content {
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            box-sizing: border-box;
            padding-bottom: 30px;
        }

        .filter-tabs {
            margin: 0 0 14px 0 !important;
        }

        .po-table-card {
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            border-radius: 14px;
            overflow: hidden;
            box-shadow: var(--shadow);
            margin-bottom: 24px;
        }

        .po-table-wrap {
            max-height: 680px;
            overflow-y: auto;
            overflow-x: auto;
        }

        .po-table-wrap table {
            width: 100%;
            border-collapse: collapse;
            table-layout: fixed;
        }

        /* Fixed column widths — total ~100% */
        .po-table-wrap table colgroup col:nth-child(1) {
            width: 13%;
        }

        /* PO Number */
        .po-table-wrap table colgroup col:nth-child(2) {
            width: 20%;
        }

        /* Product */
        .po-table-wrap table colgroup col:nth-child(3) {
            width: 12%;
        }

        /* Supplier */
        .po-table-wrap table colgroup col:nth-child(4) {
            width: 9%;
        }

        /* Qty */
        .po-table-wrap table colgroup col:nth-child(5) {
            width: 11%;
        }

        /* Total Cost */
        .po-table-wrap table colgroup col:nth-child(6) {
            width: 16%;
        }

        /* Users */
        .po-table-wrap table colgroup col:nth-child(7) {
            width: 8%;
        }

        /* Date */
        .po-table-wrap table colgroup col:nth-child(8) {
            width: 8%;
        }

        /* Status */
        .po-table-wrap table colgroup col:nth-child(9) {
            width: 9%;
        }

        /* Actions */

        .po-table-wrap table thead th {
            position: sticky;
            top: 0;
            z-index: 10;
            background: var(--bg-card);
            padding: 5px 6px;
            font-size: 0.6rem;
            font-weight: 700;
            color: var(--text-secondary);
            text-transform: uppercase;
            letter-spacing: 0.03em;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            border-bottom: 1px solid var(--border-color);
        }

        .po-table-wrap table td {
            padding: 7px 5px;
            font-size: 10.5px;
            line-height: 1.15;
            vertical-align: middle;
            border-bottom: 1px solid var(--border-color);
            color: var(--text-primary);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        .po-table-wrap table td strong {
            font-size: 10.5px;
        }

        .po-table-wrap table td small {
            font-size: 9.5px;
            color: var(--text-secondary);
        }

        .po-table-product strong,
        .po-table-supplier strong,
        .po-table-qty {
            font-size: 10.5px;
        }

        .stock-badge {
            font-size: 9px;
            padding: 1px 5px;
            border-radius: 6px;
            display: inline-block;
            font-weight: 600;
            vertical-align: middle;
        }

        .po-section-division {
            background: rgba(193, 27, 23, 0.08);
            border: 1px solid rgba(193, 27, 23, 0.14);
            border-radius: 4px;
            padding: 4px 12px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin: 16px 0 10px;
            box-sizing: border-box;
        }

        [data-theme='dark'] .po-section-division {
            background-color: rgba(28, 28, 28, 0.30);
            border-color: rgba(255, 255, 255, 0.06);
        }

        .po-section-division h3 {
            margin: 0;
            font-size: 0.85rem;
            font-weight: 700;
            color: var(--text-primary);
            display: flex;
            align-items: center;
            gap: 8px;
            text-transform: uppercase;
            letter-spacing: 0.8px;
        }
    </style>
</head>

<body class="purchase-orders-page">

    <?php include 'includes/sidebar.php'; ?>

    <div class="main-content">
        <!-- Page Header -->

        <!-- Page Header -->
        <div class="page-header">
            <div class="header-left">
                <form method="GET" action="purchase_orders.php" class="header-search-form">
                    <input type="hidden" name="status" value="<?php echo htmlspecialchars($filter_status); ?>">
                    <div class="header-search-wrap">
                        <svg class="header-search-icon" xmlns="http://www.w3.org/2000/svg" height="18px" viewBox="0 -960 960 960" width="18px" fill="currentColor"><path d="M784-120 532-372q-30 24-69 38t-83 14q-109 0-184.5-75.5T120-580q0-109 75.5-184.5T380-840q109 0 184.5 75.5T640-580q0 44-14 83t-38 69l252 252-56 56ZM380-400q75 0 127.5-52.5T560-580q0-75-52.5-127.5T380-760q-75 0-127.5 52.5T200-580q0 75 52.5 127.5T380-400Z"/></svg>
                        <input type="text" name="search" class="header-search-input" placeholder="Search PO, product, supplier..." value="<?php echo htmlspecialchars($search); ?>">
                        <?php if (!empty($search)): ?>
                            <a href="purchase_orders.php<?php echo $filter_status !== 'all' ? '?status=' . urlencode($filter_status) : ''; ?>" class="header-search-clear" title="Clear search">
                                <svg xmlns="http://www.w3.org/2000/svg" height="16px" viewBox="0 -960 960 960" width="16px" fill="currentColor"><path d="m256-200-56-56 224-224-224-224 56-56 224 224 224-224 56 56-224 224 224 224-56 56-224-224-224 224Z"/></svg>
                            </a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
            <h1 class="page-title">Purchase Orders</h1>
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



        <!-- Success/Error Messages -->
        <?php if ($successMsg): ?>
            <?php if (strpos($successMsg, 'created successfully!') !== false): ?>
                <!-- Professional Success Modal -->
                <?php
                // Extract PO number
                preg_match('/(PO-\d+-\d+)/', $successMsg, $matches);
                $po_num = $matches[1] ?? 'PO-Order';

                // Construct links
                $pdf_link = "uploads/" . $po_num . ".pdf";
                $print_link = "print_po.php?po_number=" . $po_num;

                // Check if auto-approved
                $is_auto_approved = (strpos($successMsg, 'Auto-Approved') !== false);
                ?>

                <div id="poSuccessModal" class="modal" style="
                    display: flex;
                    position: fixed;
                    inset: 0;
                    z-index: 9999;
                    background: rgba(0, 0, 0, 0.88);
                    backdrop-filter: blur(6px);
                    align-items: center;
                    justify-content: center;
                    animation: poModalFadeIn .25s ease;
                ">

                    <div class="modal-content" style="
                        background: #EEEEEE;
                        border: 1px solid #dcdcdc;
                        border-radius: 14px;
                        width: 90%;
                        max-width: 460px;
                        padding: 34px 30px 28px;
                        box-shadow: 0 20px 55px rgba(0, 0, 0, 0.25);
                        text-align: center;
                        color: #111111;
                        animation: poModalSlideIn .3s ease;
                    ">

                        <!-- Success Icon -->
                        <div style="
                            background: rgba(181, 18, 27, 0.12);
                            color: #d71920;
                            width: 76px;
                            height: 76px;
                            border-radius: 50%;
                            font-size: 32px;
                            margin: 0 auto 20px;
                            border: 2px solid rgba(181, 18, 27, 0.35);
                            display: flex;
                            align-items: center;
                            justify-content: center;
                        ">
                            <i class="fas fa-check"></i>
                        </div>

                        <!-- Title -->
                        <h2 style="
                            margin: 0 0 10px;
                            color: #111111;
                            font-size: 1.55rem;
                            font-weight: 700;
                            letter-spacing: -0.3px;
                        ">
                            PO Created Successfully!
                        </h2>

                        <!-- Description -->
                        <p style="
                            color: #4b5563;
                            line-height: 1.6;
                            margin: 0 0 25px;
                            font-size: 0.94rem;
                        ">
                            Purchase Order
                            <strong style="color: #d71920;">
                                <?php echo htmlspecialchars($po_num); ?>
                            </strong>
                            has been successfully
                            created<?php echo $is_auto_approved ? ' and <strong style="color:#111111;">Auto-Approved</strong>' : ''; ?>.
                        </p>

                        <!-- Action Buttons -->
                        <div style="
                            display: flex;
                            flex-direction: column;
                            gap: 10px;
                            margin-bottom: 18px;
                        ">

                            <!-- Download PDF -->
                            <a href="<?php echo htmlspecialchars($pdf_link); ?>" target="_blank" class="btn" style="
                                background: #b5121b;
                                border: 1px solid #b5121b;
                                color: #ffffff;
                                padding: 9px 16px;
                                border-radius: 24px;
                                font-weight: 600;
                                text-decoration: none;
                                display: flex;
                                align-items: center;
                                justify-content: center;
                                gap: 9px;
                                font-size: 0.88rem;
                                transition: all 0.2s ease;
                            " onmouseover="this.style.background='#920e16';this.style.borderColor='#920e16'"
                                onmouseout="this.style.background='#b5121b';this.style.borderColor='#b5121b'">
                                <i class="fas fa-file-pdf"></i>
                                Download PDF
                            </a>

                            <!-- Print PO -->
                            <a href="<?php echo htmlspecialchars($print_link); ?>" target="_blank" class="btn" style="
                                background: #ffffff;
                                border: 1px solid #cccccc;
                                color: #111111;
                                padding: 9px 16px;
                                border-radius: 24px;
                                font-weight: 600;
                                text-decoration: none;
                                display: flex;
                                align-items: center;
                                justify-content: center;
                                gap: 9px;
                                font-size: 0.88rem;
                                transition: all 0.2s ease;
                            " onmouseover="this.style.background='#e0e0e0';this.style.borderColor='#cccccc'"
                                onmouseout="this.style.background='#ffffff';this.style.borderColor='#cccccc'">
                                <i class="fas fa-print"></i>
                                Print PO
                            </a>
                        </div>

                        <!-- Close Button -->
                        <button onclick="document.getElementById('poSuccessModal').style.display='none'" class="btn" style="
                            background: #dddddd;
                            border: 1px solid #cccccc;
                            color: #222222;
                            width: 100%;
                            padding: 8px 16px;
                            border-radius: 24px;
                            font-weight: 600;
                            font-size: 0.88rem;
                            cursor: pointer;
                            transition: all 0.2s ease;
                        "
                            onmouseover="this.style.background='#cccccc';this.style.color='#000000';this.style.borderColor='#bbbbbb'"
                            onmouseout="this.style.background='#dddddd';this.style.color='#222222';this.style.borderColor='#cccccc'">
                            Close
                        </button>

                    </div>
                </div>

            <?php else: ?>
                <?php
                $messageTitle = 'Success';
                $messageIcon = 'fa-check-circle';
                $messageColor = '#27ae60';
                $messageBackground = 'rgba(39,174,96,.14)';
                $messageButtonClass = 'btn-primary';
                $messageButtonIcon = 'fa-check';

                if (stripos($successMsg, 'rejected') !== false) {
                    $messageTitle = 'Rejected';
                    $messageIcon = 'fa-times-circle';
                    $messageColor = '#e74c3c';
                    $messageBackground = 'rgba(231,76,60,.14)';
                    $messageButtonClass = 'btn-danger';
                    $messageButtonIcon = 'fa-times';
                } elseif (stripos($successMsg, 'cancelled') !== false) {
                    $messageTitle = 'Cancelled';
                    $messageIcon = 'fa-ban';
                    $messageColor = '#c11b17';
                    $messageBackground = 'rgba(193,27,23,.14)';
                    $messageButtonClass = 'btn-danger';
                    $messageButtonIcon = 'fa-ban';
                }
                ?>
                <div id="poMessageModal" class="modal"
                    style="display:flex; position:fixed; inset:0; z-index:9999; background:rgba(0,0,0,.72); align-items:center; justify-content:center; padding:20px;"
                    onclick="if(event.target === this) this.style.display='none';">
                    <div class="modal-content"
                        style="width:100%; max-width:430px; padding:30px 28px 24px; border-top:4px solid <?php echo $messageColor; ?>; text-align:center;">
                        <div
                            style="width:60px; height:60px; margin:0 auto 16px; border-radius:50%; display:flex; align-items:center; justify-content:center; background:<?php echo $messageBackground; ?>; color:<?php echo $messageColor; ?>; font-size:26px;">
                            <i class="fas <?php echo $messageIcon; ?>"></i>
                        </div>
                        <h2 style="margin:0 0 10px; color:var(--text-primary); font-size:1.35rem;"><?php echo $messageTitle; ?>
                        </h2>
                        <p style="margin:0; color:var(--text-secondary); line-height:1.55;">
                            <?php echo htmlspecialchars($successMsg); ?>
                        </p>
                        <button type="button" class="btn <?php echo $messageButtonClass; ?>"
                            onclick="document.getElementById('poMessageModal').style.display='none'"
                            style="margin-top:22px; min-width:110px;">
                            <i class="fas <?php echo $messageButtonIcon; ?>"></i> Close
                        </button>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>

        <?php if ($errorMsg): ?>
            <div id="poMessageModal" class="modal"
                style="display:flex; position:fixed; inset:0; z-index:9999; background:rgba(0,0,0,.72); align-items:center; justify-content:center; padding:20px;"
                onclick="if(event.target === this) this.style.display='none';">
                <div class="modal-content"
                    style="width:100%; max-width:430px; padding:30px 28px 24px; border-top:4px solid #e74c3c; text-align:center;">
                    <div
                        style="width:60px; height:60px; margin:0 auto 16px; border-radius:50%; display:flex; align-items:center; justify-content:center; background:rgba(231,76,60,.14); color:#e74c3c; font-size:26px;">
                        <i class="fas fa-exclamation-circle"></i>
                    </div>
                    <h2 style="margin:0 0 10px; color:var(--text-primary); font-size:1.35rem;">Unable to Complete</h2>
                    <p style="margin:0; color:var(--text-secondary); line-height:1.55;">
                        <?php echo htmlspecialchars($errorMsg); ?>
                    </p>
                    <button type="button" class="btn btn-secondary"
                        onclick="document.getElementById('poMessageModal').style.display='none'"
                        style="margin-top:22px; min-width:110px;">
                        <i class="fas fa-times"></i> Close
                    </button>
                </div>
            </div>
        <?php endif; ?>

        <!-- Purchase Orders Main Content -->
        <h2 class="section-title"><i class="fas fa-chart-pie"></i> Purchase Orders Overview</h2>

        <!-- Stats Grid -->
        <div class="stats-grid po-stats-grid">
            <div class="stat-box pending" onclick="window.location.href='?status=pending'" style="cursor:pointer;"
                title="Filter by Pending">
                <div class="number"><?php echo $totalPending; ?></div>
                <h3>Pending Approval</h3>
            </div>
            <div class="stat-box approved" onclick="window.location.href='?status=approved'" style="cursor:pointer;"
                title="Filter by Approved">
                <div class="number"><?php echo $totalApproved; ?></div>
                <h3>Approved</h3>
            </div>
            <div class="stat-box completed" onclick="window.location.href='?status=completed'" style="cursor:pointer;"
                title="Filter by Completed">
                <div class="number"><?php echo $totalReceived; ?></div>
                <h3>Received</h3>
            </div>
            <div class="stat-box value">
                <div class="number">₱<?php echo number_format($totalValue, 2); ?></div>
                <h3>Outstanding Purchase Value</h3>
            </div>
        </div>

        <h2 class="section-title"><i class="fas fa-file-invoice"></i> Orders List &amp; Management</h2>

        <!-- Purchase Order Filters & Action Bar -->
        <div class="user-toolbar po-actions-row">
            <form method="GET" action="purchase_orders.php" class="user-filter-controls" style="margin: 0;">
                <?php if (!empty($search)): ?>
                    <input type="hidden" name="search" value="<?php echo htmlspecialchars($search); ?>">
                <?php endif; ?>
                <div class="user-filter-group">
                    <label for="po-filter-status">Status</label>
                    <select id="po-filter-status" name="status" onchange="this.form.submit()">
                        <option value="all" <?php echo $filter_status === 'all' ? 'selected' : ''; ?>>All Status</option>
                        <option value="pending" <?php echo $filter_status === 'pending' ? 'selected' : ''; ?>>Pending</option>
                        <option value="approved" <?php echo $filter_status === 'approved' ? 'selected' : ''; ?>>Approved</option>
                        <option value="received" <?php echo $filter_status === 'received' ? 'selected' : ''; ?>>Received</option>
                        <option value="cancelled" <?php echo $filter_status === 'cancelled' ? 'selected' : ''; ?>>Cancelled</option>
                        <option value="rejected" <?php echo $filter_status === 'rejected' ? 'selected' : ''; ?>>Rejected</option>
                    </select>
                </div>
            </form>
            <div class="user-toolbar-actions">
                <button type="button" onclick="openRequestModal()" class="btn btn-primary">
                    <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M440-440H200v-80h240v-240h80v240h240v80H520v240h-80v-240Z"/></svg> Request Purchase Order
                </button>
            </div>
        </div>


        <!-- Purchase Orders & Quick Request Unified Card Container -->
        <div class="po-table-card">
            <?php if (count($purchase_orders) > 0): ?>
                <div class="po-table-wrap">
                    <table>
                        <colgroup>
                            <col />
                            <col />
                            <col />
                            <col />
                            <col />
                            <col />
                            <col />
                            <col />
                            <col />
                        </colgroup>
                        <thead>
                            <tr>
                                <th>PO #</th>
                                <th>Product</th>
                                <th>Supplier</th>
                                <th style="text-align:center;">Qty (Ord/Rec)</th>
                                <th>Total Cost</th>
                                <th>Users</th>
                                <th>Date</th>
                                <th>Status</th>
                                <th style="text-align:center;">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($purchase_orders as $po): ?>
                                <tr onclick="viewPODetails(<?php echo $po['Purchase_Order_ID']; ?>)" style="cursor: pointer;"
                                    class="hover-row">
                                    <td style="white-space: nowrap;"><strong
                                            style="letter-spacing:-0.02em; font-size:11px;"><?php echo htmlspecialchars($po['PO_Number']); ?></strong>
                                    </td>
                                    <td>
                                        <div class="po-table-product" style="line-height:1.2;">
                                            <strong
                                                style="font-size:11px; display:inline-block; font-weight:700; color:var(--text-primary);"><?php echo htmlspecialchars(trim($po['Brand'] . ' ' . $po['Product_Name'])); ?></strong>
                                            <div
                                                style="font-size:9.5px; color:var(--text-secondary); display:flex; align-items:center; gap:4px; margin-top:2px; flex-wrap:nowrap;">
                                                <span class="stock-badge stock-good"
                                                    style="font-size:8.5px; padding:0px 4px; white-space:nowrap;"><?php echo htmlspecialchars($po['SKU']); ?></span>
                                                <span
                                                    style="white-space:nowrap;"><?php echo htmlspecialchars($po['Size'] . $po['Size_Unit'] . ' / ' . $po['Color_Name']); ?></span>
                                                <?php if (strtolower($po['Size'] ?? '') === 'assorted' || strtolower($po['Color_Name'] ?? '') === 'assorted'): ?>
                                                    <span
                                                        style="font-size:0.58rem; font-weight:700; color:#f39c12; background:rgba(243,156,18,0.15); border:1px solid rgba(243,156,18,0.35); padding:0px 3px; border-radius:4px; white-space:nowrap;">
                                                        <i class="fas fa-palette" style="margin-right:2px;"></i>Assorted
                                                    </span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </td>
                                    <td>
                                        <strong
                                            style="font-size:10.5px; display:block; font-weight:700;"><?php echo htmlspecialchars($po['Supplier_Name']); ?></strong>
                                    </td>
                                    <td style="text-align:center;">
                                        <strong
                                            style="color:var(--text-primary);"><?php echo floatval($po['Quantity_Ordered']); ?></strong>
                                        <span style="color:var(--text-secondary); font-size:10px;">/</span>
                                        <strong
                                            style="color:#2ecc71;"><?php echo floatval($po['Quantity_Received']); ?></strong>
                                    </td>
                                    <td><strong>₱<?php echo number_format($po['Total_Cost'], 2); ?></strong></td>
                                    <td>
                                        <div style="font-size:9.5px; line-height:1.3;">
                                            <div><span style="color:var(--text-secondary);">Req:</span>
                                                <strong><?php echo htmlspecialchars($po['Requested_By']); ?></strong>
                                            </div>
                                            <?php if (!empty($po['Approved_By_Name']) && $po['Approved_By_Name'] !== '-'): ?>
                                                <div><span style="color:var(--text-secondary);">Proc:</span>
                                                    <?php echo htmlspecialchars($po['Approved_By_Name']); ?></div>
                                            <?php endif; ?>
                                            <?php if ($po['Status'] == 'RECEIVED' && !empty($po['Received_By_Name']) && $po['Received_By_Name'] !== '-'): ?>
                                                <div><span style="color:var(--text-secondary);">Rec:</span>
                                                    <?php echo htmlspecialchars($po['Received_By_Name']); ?></div>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                    <td style="font-size:10px;"><?php echo date('M d', strtotime($po['Order_Date'])); ?></td>
                                    <td style="white-space:nowrap;">
                                        <?php
                                        $statusClass = '';
                                        switch ($po['Status']) {
                                            case 'PENDING':
                                                $statusClass = 'status-pending';
                                                break;
                                            case 'APPROVED':
                                                $statusClass = 'status-badge';
                                                break;
                                            case 'RECEIVED':
                                                $statusClass = 'status-completed';
                                                break;
                                            case 'REJECTED':
                                                $statusClass = 'status-inactive';
                                                break;
                                            case 'CANCELLED':
                                                $statusClass = 'status-inactive';
                                                break;
                                        }
                                        ?>
                                        <span class="status-badge <?php echo $statusClass; ?>"
                                            style="font-size:9.5px; padding:2px 6px;">
                                            <?php echo $po['Status']; ?>
                                        </span>
                                    </td>
                                    <td onclick="event.stopPropagation();" style="white-space:nowrap;">
                                        <div class="action-btns"
                                            style="display: flex; gap: 5px; flex-wrap: nowrap; align-items:center;">
                                            <?php if ($po['Status'] == 'PENDING'): ?>
                                                <?php if ($Role == 'ADMIN'): ?>
                                                    <button class="btn-po-action btn-po-approve" data-tooltip="Approve"
                                                        onclick="approvePO(<?php echo $po['Purchase_Order_ID']; ?>, '<?php echo $po['PO_Number']; ?>')">
                                                        <i class="fas fa-check"></i>
                                                    </button>
                                                    <button class="btn-po-action btn-po-reject" data-tooltip="Reject"
                                                        onclick="rejectPO(<?php echo $po['Purchase_Order_ID']; ?>, '<?php echo $po['PO_Number']; ?>')">
                                                        <i class="fas fa-times"></i>
                                                    </button>
                                                <?php endif; ?>

                                                <?php if ($po['User_ID'] == $User_id || $Role == 'ADMIN'): ?>
                                                    <button class="btn-po-action btn-po-cancel" data-tooltip="Cancel"
                                                        onclick="cancelPO(<?php echo $po['Purchase_Order_ID']; ?>, '<?php echo $po['PO_Number']; ?>')">
                                                        <i class="fas fa-ban"></i>
                                                    </button>
                                                <?php endif; ?>

                                            <?php elseif ($po['Status'] == 'APPROVED' && ($Role == 'ADMIN' || $Role == 'INVENTORY_STAFF')): ?>
                                                <button class="btn-po-action btn-po-receive" data-tooltip="Receive Stock"
                                                    onclick="openReceiveModal('<?php echo $po['PO_Number']; ?>')">
                                                    <i class="fas fa-box-open"></i>
                                                </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php else: ?>
                <div class="empty-state" style="padding: 40px 20px; text-align: center;">
                    <i class="fas fa-file-invoice"
                        style="font-size: 2.5rem; opacity: 0.3; margin-bottom: 12px; display: block;"></i>
                    <h3 style="margin: 0 0 6px;">No Purchase Orders Found</h3>
                    <p style="color: var(--text-secondary); margin: 0;">Start by creating a purchase order request above.
                    </p>
                </div>
            <?php endif; ?>

            <!-- Low Stock Quick Request Division Bar -->
            <?php if (count($lowStockItems) > 0 && ($Role == 'INVENTORY_STAFF' || $Role == 'ADMIN')): ?>
                <div class="po-section-division" id="low-stock-section">
                    <h3>
                        <i class="fas fa-exclamation-triangle" style="color: #c11b17;"></i>
                        Low Stock Items – Quick Request
                    </h3>
                    <span
                        style="font-size: 0.75rem; font-weight: 700; color: #c11b17; background: rgba(193, 27, 23, 0.15); padding: 4px 12px; border-radius: 20px;">
                        <?php echo count($lowStockItems); ?> Items Need Restock
                    </span>
                </div>
                <div class="po-table-wrap po-low-stock-wrap" style="max-height: 380px; overflow-x: auto; overflow-y: auto; padding-bottom: 8px;">
                    <table style="width: 100%; min-width: 680px; table-layout: auto; border-collapse: collapse;">
                        <thead>
                            <tr>
                                <th style="width: 15%;">SKU</th>
                                <th style="width: 32%;">Product</th>
                                <th style="width: 23%;">Variant</th>
                                <th style="width: 15%;">Current Stock</th>
                                <th style="width: 15%; text-align: center;">Quick Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($lowStockItems as $item): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($item['SKU']); ?></strong></td>
                                    <td>
                                        <strong><?php echo htmlspecialchars($item['Brand']); ?></strong><br>
                                        <small><?php echo htmlspecialchars($item['Product_Name']); ?></small>
                                    </td>
                                    <td><?php echo htmlspecialchars($item['Size'] . $item['Size_Unit'] . ' / ' . $item['Color_Name']); ?>
                                    </td>
                                    <td>
                                        <span
                                            class="stock-badge <?php echo $item['Quantity_In_Stock'] == 0 ? 'stock-out' : 'stock-low'; ?>">
                                            <?php echo $item['Quantity_In_Stock']; ?> units
                                        </span>
                                    </td>
                                    <td>
                                        <button class="btn btn-sm btn-danger"
                                            onclick="quickRequestPO(<?php echo $item['Variant_ID']; ?>, '<?php echo htmlspecialchars($item['Product_Name']); ?>', <?php echo $item['Cost_Price']; ?>)">
                                            <i class="fas fa-shopping-cart"></i> Request PO
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

    </div>

    <!-- REQUEST PO MODAL -->
    <div id="requestModal" class="modal"
        style="display:none;align-items:center;justify-content:center;position:fixed;inset:0;z-index:10000;background:rgba(0,0,0,0.75);backdrop-filter:blur(4px);padding:20px;overflow-y:auto;box-sizing:border-box;">
        <div class="modal-content"
            style="max-width:700px;width:95%;padding:14px 18px;max-height:82vh;overflow-y:auto;margin:auto;box-sizing:border-box;border-radius:12px;">
            <div class="modal-header"
                style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;padding-bottom:10px;border-bottom:1px solid var(--border-color);">
                <h2 style="margin:0;display:flex;align-items:center;gap:8px;font-size:1.15rem;">
                    <i class="fas fa-file-signature" style="color:var(--primary-color);"></i>
                    <span>Request Purchase Order</span>
                </h2>
                <span class="close" onclick="closeRequestModal()"
                    style="line-height:1;font-size:1.35rem;">&times;</span>
            </div>
            <form id="poRequestForm" method="POST" action="" onsubmit="return validatePOForm()">
                <input type="hidden" name="request_po" value="1">
                <input type="hidden" name="po_cart_data" id="po_cart_data" value="">

                <!-- Client-side Validation Error Container -->
                <div id="po_modal_error"
                    style="display:none;background:#fee2e2;border:1px solid #fca5a5;color:#b91c1c;padding:8px 14px;border-radius:6px;margin-bottom:10px;font-size:0.85rem;font-weight:500;">
                </div>

                <div class="po-modal-scrollarea">

                <!-- Row 1: Product Variant & Supplier -->
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:12px;">
                    <div class="form-group" style="margin-bottom:0;">
                        <label
                            style="font-size:11px;text-transform:uppercase;font-weight:700;letter-spacing:0.04em;margin-bottom:5px;display:block;">Select
                            Product Variant *</label>
                        <select name="variant_id" id="variant_select" onchange="toggleQuickAddProduct(this)"
                            style="height:36px;font-size:0.88rem;padding:4px 10px;">
                            <option value="">Choose a variant...</option>
                            <option value="new" style="font-weight: bold; color: var(--primary-color);">[+] Add New
                                Product</option>
                            <?php foreach ($variants as $v): ?>
                                <option value="<?php echo $v['Variant_ID']; ?>" data-cost="<?php echo $v['Cost_Price']; ?>"
                                    data-sku="<?php echo $v['SKU']; ?>"
                                    data-stock="<?php echo $v['Quantity_In_Stock'] ?? 0; ?>">
                                    <?php echo htmlspecialchars($v['Brand'] . ' - ' . $v['Product_Name'] . ' (' . $v['SKU'] . ') - Stock: ' . ($v['Quantity_In_Stock'] ?? 0)); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group" style="margin-bottom:0;">
                        <label
                            style="font-size:11px;text-transform:uppercase;font-weight:700;letter-spacing:0.04em;margin-bottom:5px;display:block;">Supplier
                            *</label>
                        <select name="supplier_id" id="supplier_select" required onchange="toggleQuickAddSupplier(this)"
                            style="height:36px;font-size:0.88rem;padding:4px 10px;">
                            <option value="">Choose a supplier...</option>
                            <option value="new" style="font-weight: bold; color: var(--primary-color);">[+] Add New
                                Supplier</option>
                            <?php foreach ($suppliers as $s): ?>
                                <option value="<?php echo $s['Supplier_ID']; ?>">
                                    <?php echo htmlspecialchars($s['Supplier_Name'] . ' - ' . $s['Contact_Number']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <!-- Quick Add Product Fields (Hidden by default) -->
                <div id="quick_add_product_fields"
                    style="display:none;background:var(--bg-secondary);padding:12px 14px;border-radius:8px;margin-bottom:12px;border:1px solid var(--border-color);">
                    <h4 style="margin-top:0;margin-bottom:10px;font-size:0.88rem;color:var(--primary-color);">New
                        Product Details</h4>
                    <div class="form-row" style="margin-bottom:8px;">
                        <div class="form-group" style="margin-bottom:0;">
                            <label style="font-size:11px;text-transform:uppercase;font-weight:700;">Product Name
                                *</label>
                            <input type="text" id="new_product_name" name="new_product_name"
                                placeholder="e.g. Jordan 1 Retro" style="height:34px;font-size:0.85rem;">
                        </div>
                        <div class="form-group" style="margin-bottom:0;">
                            <label style="font-size:11px;text-transform:uppercase;font-weight:700;">Brand *</label>
                            <input type="text" id="new_product_brand" name="new_product_brand" placeholder="e.g. Nike"
                                style="height:34px;font-size:0.85rem;">
                        </div>
                    </div>
                    <div class="form-group" style="margin-bottom:8px;">
                        <label style="font-size:11px;text-transform:uppercase;font-weight:700;">Category *</label>
                        <select id="new_product_category_id" name="new_product_category_id"
                            onchange="toggleNewCategoryInput(this); handleCategoryAutoFillSize(this)" style="height:34px;font-size:0.85rem;">
                            <option value="">Select Category</option>
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?php echo $cat['Category_ID']; ?>">
                                    <?php echo htmlspecialchars($cat['Category_Name']); ?>
                                </option>
                            <?php endforeach; ?>
                            <option value="new">+ Add New Category</option>
                        </select>
                        <input type="text" id="new_product_category_name" name="new_product_category_name"
                            placeholder="Enter category name" oninput="handleCategoryAutoFillSize(document.getElementById('new_product_category_id'))"
                            onblur="resolveExistingPOCategory(this)"
                            style="display:none;height:34px;font-size:0.85rem;margin-top:6px;">
                        <small id="new_product_category_status" style="display:none;font-size:10px;margin-top:2px;"></small>
                    </div>
                    <div class="form-row">
                        <div class="form-group" style="margin-bottom:0;">
                            <label style="font-size:11px;text-transform:uppercase;font-weight:700;">Color *</label>
                            <div style="display:flex;gap:6px;">
                                <input type="text" id="new_product_color" name="new_product_color"
                                    placeholder="e.g. Black/White" style="flex:1;height:34px;font-size:0.85rem;">
                                <button type="button" class="btn btn-sm btn-secondary"
                                    onclick="document.getElementById('new_product_color').value='Assorted'"
                                    style="padding:0 10px;white-space:nowrap;font-size:12px;height:34px;">
                                    <i class="fas fa-palette"></i> Assorted
                                </button>
                            </div>
                        </div>
                        <div class="form-group" style="margin-bottom:0;">
                            <label style="font-size:11px;text-transform:uppercase;font-weight:700;">Size *</label>
                            <div style="display:flex;gap:6px;">
                                <input type="text" id="new_product_size" name="new_product_size" placeholder="e.g. 10.5"
                                    style="flex:1;height:34px;font-size:0.85rem;">
                                <button type="button" class="btn btn-sm btn-secondary"
                                    onclick="document.getElementById('new_product_size').value='Assorted'"
                                    style="padding:0 10px;white-space:nowrap;font-size:12px;height:34px;">
                                    <i class="fas fa-random"></i> Assorted
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Quick Add Supplier Fields (Hidden by default) -->
                <div id="quick_add_supplier_fields"
                    style="display:none;background:var(--bg-secondary);padding:12px 14px;border-radius:8px;margin-bottom:12px;border:1px solid var(--border-color);">
                    <h4 style="margin-top:0;margin-bottom:10px;font-size:0.88rem;color:var(--primary-color);">New
                        Supplier Details</h4>
                    <div class="form-group" style="margin-bottom:8px;">
                        <label style="font-size:11px;text-transform:uppercase;font-weight:700;">Supplier Name *</label>
                        <input type="text" id="new_supplier_name" name="new_supplier_name" placeholder="Business Name" disabled
                            style="height:34px;font-size:0.85rem;">
                        <small id="new_supplier_name_status" style="display:block;min-height:14px;font-size:10px;margin-top:2px;"></small>
                    </div>
                    <div class="form-row" style="margin-bottom:8px;">
                        <div class="form-group" style="margin-bottom:0;">
                            <label style="font-size:11px;text-transform:uppercase;font-weight:700;">Contact Number *</label>
                            <input type="text" id="new_supplier_contact" name="new_supplier_contact"
                                inputmode="numeric" maxlength="12" pattern="639[0-9]{9}" disabled
                                placeholder="639XXXXXXXXX"
                                style="height:34px;font-size:0.85rem;">
                            <small id="new_supplier_contact_status" style="display:block;min-height:14px;font-size:10px;margin-top:2px;"></small>
                        </div>
                        <div class="form-group" style="margin-bottom:0;">
                            <label style="font-size:11px;text-transform:uppercase;font-weight:700;">Email *</label>
                            <input type="email" id="new_supplier_email" name="new_supplier_email"
                                placeholder="Gmail or Yahoo address"
                                disabled
                                style="height:34px;font-size:0.85rem;">
                            <small id="new_supplier_email_status" style="display:block;min-height:14px;font-size:10px;margin-top:2px;"></small>
                        </div>
                    </div>
                    <div class="form-group" style="margin-bottom:0;">
                        <label style="font-size:11px;text-transform:uppercase;font-weight:700;">Address *</label>
                        <textarea id="new_supplier_address" name="new_supplier_address" rows="1"
                            disabled
                            style="font-size:0.85rem;height:34px;"></textarea>
                    </div>
                </div>

                <!-- Row 2: Quantity, Cost Price, Expected Date -->
                <div style="display:grid;grid-template-columns:1fr 1fr 1.2fr;gap:12px;margin-bottom:12px;">
                    <div class="form-group" style="margin-bottom:0;">
                        <label
                            style="font-size:11px;text-transform:uppercase;font-weight:700;letter-spacing:0.04em;margin-bottom:5px;display:block;">Qty
                            to Order *</label>
                        <input type="number" name="quantity" id="po_quantity" min="0.01" step="any"
                            oninput="updateTotalCost()" placeholder="Quantity"
                            style="height:36px;font-size:0.88rem;padding:4px 10px;">
                    </div>

                    <div class="form-group" style="margin-bottom:0;">
                        <label
                            style="font-size:11px;text-transform:uppercase;font-weight:700;letter-spacing:0.04em;margin-bottom:5px;display:block;">Cost
                            Price / Unit *</label>
                        <input type="number" name="cost_price" id="cost_price" step="0.01" min="0"
                            oninput="updateTotalCost()" placeholder="0.00"
                            style="height:36px;font-size:0.88rem;padding:4px 10px;">
                    </div>

                    <div class="form-group" style="margin-bottom:0;">
                        <label
                            style="font-size:11px;text-transform:uppercase;font-weight:700;letter-spacing:0.04em;margin-bottom:5px;display:block;">Expected
                            Delivery</label>
                        <input type="date" name="expected_date" id="po_expected_date" min="<?php echo date('Y-m-d'); ?>"
                            style="height:36px;font-size:0.88rem;padding:4px 10px;">
                    </div>
                </div>

                <!-- PO Items (Cart) Table -->
                <div class="po-cart-container"
                    style="margin-top:8px;border:1px solid var(--border-color);border-radius:8px;overflow:hidden;">
                    <div
                        style="background:var(--bg-secondary);padding:8px 12px;font-weight:600;font-size:0.88rem;border-bottom:1px solid var(--border-color);display:flex;justify-content:space-between;align-items:center;">
                        <span>PO Items (Cart)</span>
                        <button type="button" onclick="addToPOCart()" class="btn btn-sm btn-secondary"
                            style="height:28px;padding:0 10px;font-size:0.8rem;gap:5px;">
                            <i class="fas fa-plus"></i> Add to List
                        </button>
                    </div>
                    <div style="max-height:160px;min-height:75px;overflow-y:auto;">
                        <table class="po-cart-table"
                            style="width:100%;border-collapse:collapse;margin-bottom:0;font-size:0.82rem;">
                            <thead>
                                <tr style="background:var(--bg-hover);font-size:0.75rem;text-transform:uppercase;">
                                    <th style="padding:6px 10px;text-align:left;">Product/Variant</th>
                                    <th style="padding:6px 10px;text-align:center;width:70px;">Qty</th>
                                    <th style="padding:6px 10px;text-align:right;width:100px;">Cost</th>
                                    <th style="padding:6px 10px;text-align:center;width:50px;">Action</th>
                                </tr>
                            </thead>
                            <tbody id="po_cart_body">
                                <tr>
                                    <td colspan="4"
                                        style="text-align:center;color:var(--text-secondary);padding:16px;font-size:0.82rem;">
                                        No items added yet.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div id="po_cart_footer"
                        style="padding:8px 12px;background:var(--bg-secondary);border-top:1px solid var(--border-color);text-align:right;font-size:0.88rem;display:none;">
                        <strong>Total Batch Cost: ₱<span id="po_batch_total">0.00</span></strong>
                    </div>
                </div>

                <!-- Hidden container for submitted array data -->
                <div id="hidden_cart_inputs"></div>

                <!-- Row 3: Shared Reason & Shared Notes -->
                <div style="display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-top:10px;margin-bottom:10px;">
                    <div class="form-group" style="margin-bottom:0;">
                        <label
                            style="font-size:11px;text-transform:uppercase;font-weight:700;letter-spacing:0.04em;margin-bottom:4px;display:block;">Shared
                            Reason (Optional)</label>
                        <textarea name="reason" rows="2" placeholder="Why is this batch needed?"
                            style="font-size:0.85rem;padding:6px 10px;height:44px;resize:vertical;"></textarea>
                    </div>

                    <div class="form-group" style="margin-bottom:0;">
                        <label
                            style="font-size:11px;text-transform:uppercase;font-weight:700;letter-spacing:0.04em;margin-bottom:4px;display:block;">Shared
                            Notes (Optional)</label>
                        <textarea name="notes" rows="2" placeholder="Additional delivery notes..."
                            style="font-size:0.85rem;padding:6px 10px;height:44px;resize:vertical;"></textarea>
                    </div>
                </div>

                <div id="total_cost_display" class="po-total-cost-display" style="display:none;margin-top:6px;">
                    <strong class="po-total-cost-value" style="font-size:0.88rem;">Total Cost: ₱<span
                            id="total_cost_value">0.00</span></strong>
                </div>

                </div>

                <!-- Row 4: Password & Submit Button -->
                <div
                    style="margin-top:12px;border-top:1px solid var(--border-color);padding-top:12px;display:grid;grid-template-columns:1.2fr 1fr;gap:12px;align-items:flex-end;">
                    <div class="form-group" style="margin-bottom:0;">
                        <label
                            style="font-size:11px;text-transform:uppercase;font-weight:700;letter-spacing:0.04em;margin-bottom:4px;display:block;">Confirm
                            with Password *</label>
                        <input type="password" name="auth_password" required placeholder="Enter your password"
                            style="height:38px;font-size:0.88rem;padding:4px 10px;">
                    </div>
                    <button type="submit" id="submit_batch_po" class="btn btn-primary" onclick="renderPOCart()"
                        style="height:38px;display:flex;align-items:center;justify-content:center;gap:8px;font-size:0.88rem;font-weight:600;margin:0;border-radius:6px;">
                        <i class="fas fa-paper-plane"></i> Submit Batch Request
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- APPROVE FORM (Hidden) -->
    <form id="approveForm" method="POST" action="" style="display: none;">
        <input type="hidden" name="approve_po" value="1">
        <input type="hidden" name="po_id" id="approve_po_id">
    </form>

    <!-- REJECT FORM (Hidden) -->
    <form id="rejectForm" method="POST" action="" style="display: none;">
        <input type="hidden" name="reject_po" value="1">
        <input type="hidden" name="po_id" id="reject_po_id">
        <input type="hidden" name="reject_reason" id="hidden_reject_reason">
    </form>



    <!-- RECEIVE STOCK MODAL -->
    <div id="receiveModal" class="modal"
        style="display:none;align-items:center;justify-content:center;position:fixed;inset:0;z-index:10000;background:rgba(0,0,0,0.75);backdrop-filter:blur(4px);padding:15px;overflow-y:auto;box-sizing:border-box;">
        <div class="modal-content"
            style="max-width:700px;width:95%;padding:10px 14px;max-height:86vh;overflow-y:auto;margin:auto;box-sizing:border-box;border-radius:12px;">
            <div class="modal-header"
                style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;padding-bottom:6px;border-bottom:1px solid var(--border-color);">
                <div style="display:flex;align-items:center;gap:10px;">
                    <h2 style="margin:0;display:flex;align-items:center;gap:6px;font-size:1.05rem;">
                        <i class="fas fa-boxes" style="color:var(--accent-primary, #c11b17);font-size:1rem;"></i>
                        <span>Receive Stock</span>
                    </h2>
                    <span id="receive_po_number"
                        style="font-size:0.8rem;color:var(--accent-primary);font-family:monospace;font-weight:700;background:rgba(193,27,23,0.1);padding:2px 8px;border-radius:4px;border:1px solid rgba(193,27,23,0.25);"></span>
                </div>
                <span class="close" onclick="closeReceiveModal()" style="line-height:1;font-size:1.3rem;">&times;</span>
            </div>
            <form id="poReceiveForm" method="POST" action="" onsubmit="return prepareReceiveSubmit()">
                <input type="hidden" name="receive_stock" value="1">
                <input type="hidden" name="po_id" id="receive_po_id">

                <div class="po-modal-stats-container" style="padding:8px 10px;margin:4px 0 8px;">
                    <div class="po-modal-stats-grid" style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;width:100%;">
                        <div style="width:100%;box-sizing:border-box;padding:16px;min-height:100px;display:flex;flex-direction:column;justify-content:center;">
                            <div class="po-modal-stat-label" style="font-size:10px;">ORDERED</div>
                            <div class="po-modal-stat-value ordered" id="receive_qty_ordered"
                                style="font-size:1.45rem;line-height:1.15;">0</div>
                        </div>
                        <div style="width:100%;box-sizing:border-box;padding:16px;min-height:100px;display:flex;flex-direction:column;justify-content:center;">
                            <div class="po-modal-stat-label" style="font-size:10px;">RECEIVED</div>
                            <div class="po-modal-stat-value received" id="receive_qty_received"
                                style="font-size:1.45rem;line-height:1.15;">0</div>
                        </div>
                        <div style="width:100%;box-sizing:border-box;padding:16px;min-height:100px;display:flex;flex-direction:column;justify-content:center;">
                            <div class="po-modal-stat-label" style="font-size:10px;">REMAINING</div>
                            <div class="po-modal-stat-value remaining" id="receive_qty_remaining"
                                style="font-size:1.45rem;line-height:1.15;">0</div>
                        </div>
                    </div>
                </div>

                <div class="form-group" style="margin-bottom:6px;">
                    <label style="text-transform:uppercase;font-size:10px;letter-spacing:0.04em;">RIDER NAME <span
                            style="color:#e74c3c;">*</span></label>
                    <input type="text" name="rider_name" id="rider_name" required
                        placeholder="Name of rider who delivered" style="height:28px;font-size:0.85rem;">
                </div>

                <div class="form-group" id="receive_single_price_group" style="display:none;margin-bottom:6px;">
                    <label style="text-transform:uppercase;font-size:10px;letter-spacing:0.04em;">SELLING PRICE (₱)</label>
                    <input type="number" id="selling_price" min="0" step="0.01"
                        placeholder="Enter selling price" style="height:28px;font-size:0.85rem;">
                </div>


                <div id="assorted_breakdown_section"
                    style="display:none; margin-top:10px; border: 1px solid #c11b17; border-radius:8px; padding:10px; background: rgba(193,27,23,0.06);">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                        <div>
                            <span
                                style="font-size:0.78rem; font-weight:700; color:#c11b17; text-transform: uppercase; letter-spacing: 0.04em;">
                                <i class="fas fa-palette" style="margin-right:5px;"></i>ASSORTED STOCK — SPECIFY
                                VARIANTS
                            </span>
                            <div style="font-size:0.72rem; color: var(--text-secondary); margin-top:2px;">
                                Enter the actual Color, Size, and Quantity for each variant received.
                            </div>
                        </div>
                        <button type="button" onclick="addAssortedBreakdownRow()" class="btn btn-sm btn-secondary"
                            style="white-space:nowrap; gap:5px; height: 28px; padding: 0 8px; font-size:0.78rem;">
                            <i class="fas fa-plus"></i> Add Row
                        </button>
                    </div>

                    <div style="overflow-x:auto;">
                        <table style="width:100%; border-collapse:collapse; font-size:0.78rem;"
                            id="assorted_breakdown_table">
                            <thead>
                                <tr
                                    style="border-bottom:1px solid var(--border-color); color:var(--text-secondary); font-size:0.7rem; text-transform:uppercase; letter-spacing:0.04em;">
                                    <th style="padding:5px 6px; text-align:left;">COLOR *</th>
                                    <th style="padding:5px 6px; text-align:left;">SIZE *</th>
                                    <th style="padding:5px 6px; text-align:center; width:70px;">QTY *</th>
                                    <th style="padding:5px 6px; text-align:left;">BARCODE</th>
                                    <th style="padding:5px 6px; text-align:center; width:36px;"></th>
                                </tr>
                            </thead>
                            <tbody id="assorted_breakdown_body">
                                <!-- rows added via JS -->
                            </tbody>
                        </table>
                    </div>

                    <!-- Live qty validator -->
                    <div id="assorted_qty_status"
                        style="margin-top:8px; padding:6px 10px; border-radius:5px; font-size:0.78rem; font-weight:600; display:none;">
                    </div>
                </div>

                <!-- Standard per-item breakdown section (non-assorted multi-item POs) -->
                <div id="receive_breakdown_section"
                    style="margin-top: 15px; border-top: 1px solid var(--border-color); padding-top: 15px; display: none;">
                    <div
                        style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
                        <label
                            style="display: flex; align-items: center; gap: 8px; cursor: pointer; font-weight: 600; text-transform: uppercase; font-size: 11px; letter-spacing: 0.04em;">
                            <input type="checkbox" id="use_breakdown" name="use_breakdown" value="1"
                                onchange="toggleReceiveBreakdown(this)">
                            <span>BREAKDOWN ASSORTED STOCK</span>
                        </label>
                        <button type="button" id="add_breakdown_row_btn" class="btn btn-sm btn-secondary"
                            onclick="addReceiveBreakdownRow()" style="display: none; height: 32px; padding: 0 10px;">
                            <i class="fas fa-plus"></i> Add Row
                        </button>
                    </div>

                    <div id="receive_breakdown_container"
                        style="display: none; max-height: 250px; overflow-y: auto; padding-right: 5px;">
                        <!-- Breakdown rows added here -->
                    </div>

                    <div id="breakdown_validator_msg" style="margin-top: 10px; font-size: 0.85rem; display: none;">
                    </div>
                </div>

                <div class="form-group" id="return_reason_group" style="display: none;">
                    <label style="text-transform: uppercase; font-size: 11px; letter-spacing: 0.04em;">REASON FOR RETURN
                        <span style="color:#e74c3c;">*</span></label>
                    <textarea name="return_reason" id="return_reason" rows="2"
                        placeholder="Why are these items being returned?"></textarea>
                </div>

                <div class="form-group"
                    style="margin-top: 10px; border-top: 1px solid var(--border-color); padding-top: 10px;">
                    <label style="text-transform: uppercase; font-size: 10px; letter-spacing: 0.04em;">CONFIRM WITH
                        PASSWORD <span style="color:#e74c3c;">*</span></label>
                    <input type="password" name="auth_password" required placeholder="Enter your password to confirm"
                        style="height: 28px;font-size:0.85rem;">
                    <div id="po_auth_error" style="display: none; color: #e74c3c; font-size: 0.85rem; margin-top: 6px;">
                    </div>
                </div>

                <button type="submit" id="receive_submit_btn" class="btn btn-primary"
                    style="width: 100%; height: 34px; display: flex; align-items: center; justify-content: center; gap: 6px; font-weight: 600; font-size: 0.85rem; border-radius: 6px; margin-top:10px;">
                    <i class="fas fa-check-circle"></i> Confirm Receipt
                </button>
            </form>
        </div>
    </div>

    <!-- CANCEL FORM (Hidden) -->
    <form id="cancelForm" method="POST" action="" style="display: none;">
        <input type="hidden" name="cancel_po" value="1">
        <input type="hidden" name="po_id" id="cancel_po_id">
    </form>

    <!-- GENERIC PASSWORD CONFIRM MODAL -->
    <div id="passwordConfirmModal" class="modal">
        <div class="modal-content" style="max-width: 420px;">
            <div class="modal-header"
                style="position:relative; display:flex; align-items:center; gap:10px; padding-right:36px;">
                <i id="passwordConfirmIcon" class="fas fa-shield-alt" style="color:#27ae60; font-size:1.3rem;"></i>
                <h2 style="margin:0;">Confirm Action</h2>
                <span class="close" onclick="closePasswordConfirmModal()"
                    style="position:absolute; top:15%; right:12px; transform:translateY(-50%); line-height:1;">&times;</span>
            </div>

            <div style="margin: 16px 0 18px; padding: 12px 14px; background: var(--secondary-bg, rgba(255,255,255,0.05)); border: 1px solid var(--border-color); border-radius: 8px; color: var(--text-primary); font-size: 0.88rem; line-height: 1.55;"
                id="password_confirm_message">
                Please enter your password to confirm this action.
            </div>

            <div id="password_confirm_reason_group" class="form-group" style="display:none; margin-bottom: 20px;">
                <label>Reason for Rejection <span style="color:#e74c3c;">*</span></label>
                <textarea id="password_confirm_reason" rows="3" placeholder="Explain why this PO is being rejected..."
                    style="width:100%; border-radius:6px; border:1px solid var(--border-color); padding:10px; font-family:inherit;"></textarea>
            </div>

            <div class="form-group" style="position:relative;">
                <label>Your Password <span style="color:#e74c3c;">*</span></label>
                <input type="password" id="generic_auth_password" placeholder="Enter your password to proceed..."
                    style="padding-right: 42px;" onkeydown="if(event.key === 'Enter') confirmActionWithPassword()">
                <button type="button"
                    onclick="(function(){var i=document.getElementById('generic_auth_password');i.type=i.type==='password'?'text':'password';})()"
                    style="position:absolute;right:10px;top:34px;background:none;border:none;cursor:pointer;color:var(--text-secondary,#888);font-size:0.95rem;"
                    title="Show/hide password">
                    <i class="fas fa-eye"></i>
                </button>
            </div>

            <div style="display:flex; gap:10px; margin-top:6px;">
                <button type="button" id="passwordConfirmBtn" class="btn btn-primary"
                    style="flex:2; background-color: #2c3e50; border-color: #2c3e50;"
                    onclick="confirmActionWithPassword()">
                    <i class="fas fa-check-circle"></i> Confirm
                </button>
            </div>
        </div>
    </div>
    <script>
        // Live search for purchase orders
        const poSearch = document.querySelector('input[name="search"]');
        let poSearchTimer;

        poSearch.addEventListener('input', function () {
            clearTimeout(poSearchTimer);
            poSearchTimer = setTimeout(function () {
                document.querySelector('form[action=""]').submit();
            }, 400);
        });

        // Store PO Data for Modal
        const purchaseOrders = <?php echo json_encode($purchase_orders); ?>;

        // Keep Request PO open on backdrop clicks before shared window handlers run.
        document.addEventListener('click', function (event) {
            const requestModal = document.getElementById('requestModal');
            if (requestModal && event.target === requestModal) {
                event.preventDefault();
                event.stopPropagation();
            }
        }, true);

        function viewPODetails(id) {
            // Remove existing modal if any
            const existing = document.getElementById('poDetailsModal');
            if (existing) existing.remove();

            const po = purchaseOrders.find(p => p.Purchase_Order_ID == id);
            if (!po) return;

            let statusColor = '';
            let statusIcon = '';
            switch (po.Status) {
                case 'PENDING': statusColor = '#c11b17'; statusIcon = 'fa-clock'; break;
                case 'APPROVED': statusColor = '#3498db'; statusIcon = 'fa-check-circle'; break;
                case 'RECEIVED': statusColor = '#2ecc71'; statusIcon = 'fa-box-open'; break;
                case 'REJECTED': statusColor = '#e74c3c'; statusIcon = 'fa-times-circle'; break;
                default: statusColor = '#e74c3c'; statusIcon = 'fa-question-circle';
            }

            const orderDate = new Date(po.Order_Date).toLocaleDateString('en-US', { month: 'long', day: 'numeric', year: 'numeric' });
            const isReceived = Boolean(po.Received_Date && po.Received_Date !== '0000-00-00' && (po.Status === 'RECEIVED' || Number(po.Quantity_Received) > 0));
            const receivedDate = isReceived ? new Date(po.Received_Date).toLocaleDateString('en-US', { month: 'long', day: 'numeric', year: 'numeric' }) : '-';
            const expectedDate = po.Expected_Date && po.Expected_Date !== '0000-00-00' ? new Date(po.Expected_Date).toLocaleDateString('en-US', { month: 'long', day: 'numeric', year: 'numeric' }) : '-';

            const modalHtml = `
            <div id="poDetailsModal" style="position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,0.7);backdrop-filter:blur(8px);display:flex;align-items:center;justify-content:center;animation:poModalFadeIn .25s ease;" onclick="if(event.target===this)this.remove()">
                <div style="background:#EEEEEE;border:1px solid #d1d5db;border-radius:14px;width:95%;max-width:680px;box-shadow:0 20px 50px rgba(0,0,0,0.4);animation:poModalSlideIn .3s ease;" onclick="event.stopPropagation()">

                    <!-- Header -->
                    <div style="padding:16px 20px;border-bottom:1px solid #d1d5db;display:flex;justify-content:space-between;align-items:center;background:#EEEEEE;border-radius:14px 14px 0 0;">
                        <div>
                            <div style="display:flex;align-items:center;gap:8px;margin-bottom:3px;">
                                <i class="fas fa-file-invoice" style="font-size:15px;color:${statusColor};"></i>
                                <h2 style="margin:0;color:#111827;font-size:16px;font-weight:700;">${po.PO_Number}</h2>
                                <span style="background:${statusColor}18;color:${statusColor};padding:3px 10px;border-radius:20px;font-size:10px;font-weight:700;border:1px solid ${statusColor}35;letter-spacing:.5px;">
                                    <i class="fas ${statusIcon}" style="margin-right:3px;"></i>${po.Status}
                                </span>
                            </div>
                            <p style="margin:0;color:#4b5563;font-size:11px;">Ordered on ${orderDate}</p>
                        </div>
                        <button onclick="document.getElementById('poDetailsModal').remove()" style="background:#ffffff;border:1px solid #d1d5db;color:#4b5563;width:28px;height:28px;border-radius:50%;font-size:15px;cursor:pointer;display:flex;align-items:center;justify-content:center;transition:all .2s;" onmouseover="this.style.background='#e5e7eb';this.style.color='#111827'" onmouseout="this.style.background='#ffffff';this.style.color='#4b5563'">&times;</button>
                    </div>

                    <!-- Body -->
                    <div style="padding:16px 20px;display:grid;grid-template-columns:1fr 1fr;gap:14px;background:#EEEEEE;">

                        <!-- Product Items Table (spans full width) -->
                        <div style="background:#ffffff;padding:12px 14px;border-radius:8px;border:1px solid #d1d5db;grid-column:1/-1;">
                            <h3 style="color:#4b5563;font-size:9px;text-transform:uppercase;letter-spacing:1.2px;margin:0 0 10px 0;font-weight:600;"><i class="fas fa-box" style="margin-right:5px;color:#4b5563;"></i>Product Information <span style="color:#2563eb;font-weight:700;">(${po.Items ? po.Items.length : 1} item${(po.Items && po.Items.length > 1) ? 's' : ''})</span></h3>
                            <div style="overflow-x:auto;">
                            <table style="width:100%;border-collapse:collapse;font-size:0.78rem;">
                                <thead>
                                    <tr style="border-bottom:1px solid #e5e7eb;">
                                        <th style="padding:6px 8px;text-align:left;color:#4b5563;font-weight:600;font-size:9px;text-transform:uppercase;letter-spacing:.5px;">Product</th>
                                        <th style="padding:6px 8px;text-align:left;color:#4b5563;font-weight:600;font-size:9px;text-transform:uppercase;letter-spacing:.5px;">SKU</th>
                                        <th style="padding:6px 8px;text-align:center;color:#4b5563;font-weight:600;font-size:9px;text-transform:uppercase;letter-spacing:.5px;">Size / Color</th>
                                        <th style="padding:6px 8px;text-align:center;color:#4b5563;font-weight:600;font-size:9px;text-transform:uppercase;letter-spacing:.5px;">Unit Cost</th>
                                        <th style="padding:6px 8px;text-align:center;color:#4b5563;font-weight:600;font-size:9px;text-transform:uppercase;letter-spacing:.5px;">Ordered</th>
                                        <th style="padding:6px 8px;text-align:center;color:#4b5563;font-weight:600;font-size:9px;text-transform:uppercase;letter-spacing:.5px;">Received</th>
                                        <th style="padding:6px 8px;text-align:right;color:#4b5563;font-weight:600;font-size:9px;text-transform:uppercase;letter-spacing:.5px;">Subtotal</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    ${(() => {
                    let actualGrandTotal = 0;
                    let actualTotalOrdered = 0;
                    let actualTotalReceived = 0;

                    const rowsHtml = (po.Items && po.Items.length > 0 ? po.Items : [po]).map(item => {
                        const itemReceived = parseInt(item.Quantity_Received || 0);
                        const itemOrdered = parseInt(item.Quantity_Ordered || 0);
                        const subtotal = parseFloat(item.Cost_Price || 0) * itemReceived; // Use received qty

                        const isFullyReceived = itemReceived >= itemOrdered;
                        const receivedColor = isFullyReceived ? '#16a34a' : (itemReceived > 0 ? '#c11b17' : '#6b7280');

                        actualTotalOrdered += itemOrdered;
                        actualTotalReceived += itemReceived;
                        actualGrandTotal += subtotal;

                        let subRows = '';
                        if (item.Assorted_Breakdown && item.Assorted_Breakdown.length > 0) {
                            // Filter out the dummy parent variant from the breakdown (by ID or 'Assorted' substring)
                            const children = item.Assorted_Breakdown.filter(bd => bd.Variant_ID != item.Variant_ID && !((bd.Size || '').toLowerCase().includes('assorted')));
                            if (children.length > 0) {
                                subRows = children.map(bd => {
                                    const bdQty = parseInt(bd.Quantity || 0);
                                    return `
                                        <tr style="border-bottom:1px solid #f3f4f6;background:#f9fafb;">
                                            <td style="padding:6px 10px 6px 28px;">
                                                <span style="color:#6b7280;margin-right:4px;">↳</span>
                                                <span style="color:#374151;font-size:0.82rem;">${(bd.Brand || '') + (bd.Brand ? ' ' : '') + (bd.Product_Name || '')}</span>
                                            </td>
                                            <td style="padding:6px 10px;color:#6b7280;font-size:0.78rem;">${bd.SKU || '-'}</td>
                                            <td style="padding:6px 10px;text-align:center;color:#4b5563;font-size:0.82rem;">${bd.Size || '-'} ${bd.Size_Unit || ''} · ${bd.Color_Name || '-'}</td>
                                            <td style="padding:6px 10px;text-align:center;color:#6b7280;">-</td>
                                            <td style="padding:6px 10px;text-align:center;color:#6b7280;">-</td>
                                            <td style="padding:6px 10px;text-align:center;"><span style="color:#16a34a;font-weight:600;">${bdQty}</span></td>
                                            <td style="padding:6px 10px;text-align:right;color:#6b7280;">-</td>
                                        </tr>`;
                                }).join('');
                            }
                        }

                        return `
                                        <tr style="border-bottom:1px solid #e5e7eb;">
                                            <td style="padding:7px 8px;">
                                                <div style="font-weight:600;color:#111827;font-size:0.8rem;">${(item.Brand || '') + (item.Brand ? ' ' : '') + (item.Product_Name || 'New Product')}</div>
                                                <div style="font-size:0.7rem;color:#6b7280;margin-top:1px;">${item.Category_Name || ''}</div>
                                            </td>
                                            <td style="padding:7px 8px;color:#4b5563;font-size:0.75rem;">${item.SKU || '-'}</td>
                                            <td style="padding:7px 8px;text-align:center;color:#374151;font-size:0.78rem;">${item.Size || '-'} ${item.Size_Unit || ''} · ${item.Color_Name || '-'}</td>
                                            <td style="padding:7px 8px;text-align:center;color:#374151;font-size:0.78rem;">₱${parseFloat(item.Cost_Price || 0).toLocaleString(undefined, { minimumFractionDigits: 2 })}</td>
                                            <td style="padding:7px 8px;text-align:center;color:#374151;font-size:0.78rem;">${itemOrdered}</td>
                                            <td style="padding:7px 8px;text-align:center;"><span style="color:${receivedColor};font-weight:600;font-size:0.78rem;">${itemReceived}</span></td>
                                            <td style="padding:7px 8px;text-align:right;color:#2563eb;font-weight:600;font-size:0.78rem;">₱${subtotal.toLocaleString(undefined, { minimumFractionDigits: 2 })}</td>
                                        </tr>${subRows}`;
                    }).join('');

                    return `
${rowsHtml}
                                </tbody>
                                <tfoot style="border-top:1px solid #d1d5db;background:#f3f4f6;">
                                    <tr>
                                        <td colspan="4" style="padding:8px 8px;color:#4b5563;font-size:11px;">Grand Total</td>
                                        <td style="padding:8px 8px;text-align:center;color:#111827;font-weight:700;font-size:11px;">${actualTotalOrdered}</td>
                                        <td style="padding:8px 8px;text-align:center;color:${actualTotalReceived >= actualTotalOrdered ? '#16a34a' : (actualTotalReceived > 0 ? '#d97706' : '#6b7280')};font-weight:700;font-size:11px;">${actualTotalReceived}</td>
                                        <td style="padding:8px 8px;text-align:right;color:#2563eb;font-size:13px;font-weight:700;">₱${actualGrandTotal.toLocaleString(undefined, { minimumFractionDigits: 2 })}</td>
                                    </tr>
                                </tfoot>`;
                })()}
                            </table>
                            </div>
                        </div>
                        <!-- Supplier -->
                        <div style="background:#ffffff;padding:12px 14px;border-radius:8px;border:1px solid #d1d5db;">
                            <h3 style="color:#4b5563;font-size:9px;text-transform:uppercase;letter-spacing:1.2px;margin:0 0 8px 0;font-weight:600;"><i class="fas fa-truck" style="margin-right:5px;color:#4b5563;"></i>Supplier Details</h3>
                            <h4 style="margin:0 0 4px 0;color:#111827;font-size:13px;font-weight:600;">${po.Supplier_Name}</h4>
                            <p style="margin:0;color:#4b5563;font-size:11px;"><i class="fas fa-phone-alt" style="margin-right:5px;color:#4b5563;"></i>${po.Supplier_Contact || 'N/A'}</p>
                        </div>

                        <!-- Audit Trail -->
                        <div style="background:#ffffff;padding:12px 14px;border-radius:8px;border:1px solid #d1d5db;">
                            <h3 style="color:#4b5563;font-size:9px;text-transform:uppercase;letter-spacing:1.2px;margin:0 0 8px 0;font-weight:600;"><i class="fas fa-users" style="margin-right:5px;color:#4b5563;"></i>Audit Trail</h3>
                            <div style="display:flex;flex-direction:column;gap:7px;">
                                <div style="display:flex;justify-content:space-between;align-items:center;">
                                    <span style="color:#6b7280;font-size:11px;">Requested By</span>
                                    <span style="color:#111827;font-weight:500;font-size:11px;">${po.Requested_By}</span>
                                </div>
                                <div style="display:flex;justify-content:space-between;align-items:center;">
                                    <span style="color:#6b7280;font-size:11px;">Approved By</span>
                                    <span style="color:#111827;font-weight:500;font-size:11px;">${po.Approved_By_Name || '-'}</span>
                                </div>
                                <div style="display:flex;justify-content:space-between;align-items:center;">
                                    <span style="color:#6b7280;font-size:11px;">Received By</span>
                                    <span style="color:#111827;font-weight:500;font-size:11px;">${po.Status === 'RECEIVED' && po.Received_By_Name ? po.Received_By_Name : '-'}</span>
                                </div>
                            </div>
                            ${po.Reason ? `<div style="margin-top:8px;border-top:1px solid #e5e7eb;padding-top:8px;">
                                <span style="display:block;color:#6b7280;font-size:9px;text-transform:uppercase;margin-bottom:2px;">Reason</span>
                                <span style="color:#374151;font-size:11px;font-style:italic;">"${po.Reason}"</span>
                            </div>` : ''}
                        </div>

                    </div>

                    <!-- Dates Footer -->
                    <div style="padding:10px 20px;border-top:1px solid #d1d5db;display:flex;gap:20px;background:#EEEEEE;border-radius:0 0 14px 14px;">
                        <div>
                            <span style="color:#6b7280;font-size:9px;text-transform:uppercase;letter-spacing:.5px;">Order Date</span>
                            <p style="margin:2px 0 0;color:#111827;font-size:11px;font-weight:500;">${orderDate}</p>
                        </div>
                        <div>
                            <span style="color:#6b7280;font-size:9px;text-transform:uppercase;letter-spacing:.5px;">Expected Date</span>
                            <p style="margin:2px 0 0;color:#111827;font-size:11px;font-weight:500;">${expectedDate}</p>
                        </div>
                        <div>
                            <span style="color:#6b7280;font-size:9px;text-transform:uppercase;letter-spacing:.5px;">Received Date</span>
                            <p style="margin:2px 0 0;color:${isReceived ? '#16a34a' : '#111827'};font-size:11px;font-weight:500;">${receivedDate}</p>
                        </div>
                    </div>

                </div>
            </div>

                </div>
            </div>
            <style>
                @keyframes poModalFadeIn { from{opacity:0} to{opacity:1} }
                @keyframes poModalSlideIn { from{opacity:0;transform:translateY(-20px) scale(.97)} to{opacity:1;transform:translateY(0) scale(1)} }
                #poDetailsModal > div::-webkit-scrollbar { width:6px }
                #poDetailsModal > div::-webkit-scrollbar-track { background:transparent }
                #poDetailsModal > div::-webkit-scrollbar-thumb { background:#333;border-radius:3px }
                [data-theme='dark'] #poDetailsModal > div {
                    background:#111214 !important;
                    border-color:#303238 !important;
                }
                [data-theme='dark'] #poDetailsModal > div > div:nth-child(1),
                [data-theme='dark'] #poDetailsModal > div > div:nth-child(2),
                [data-theme='dark'] #poDetailsModal > div > div:nth-child(3) {
                    background:#111214 !important;
                    border-color:#303238 !important;
                }
                [data-theme='dark'] #poDetailsModal > div > div:nth-child(2) > div {
                    background:#181a1e !important;
                    border-color:#303238 !important;
                }
                [data-theme='dark'] #poDetailsModal [style*="background:#ffffff"],
                [data-theme='dark'] #poDetailsModal [style*="background:#f9fafb"],
                [data-theme='dark'] #poDetailsModal [style*="background:#f3f4f6"] {
                    background:#202226 !important;
                }
                [data-theme='dark'] #poDetailsModal [style*="border-bottom:1px solid #e5e7eb"],
                [data-theme='dark'] #poDetailsModal [style*="border-bottom:1px solid #f3f4f6"],
                [data-theme='dark'] #poDetailsModal [style*="border-top:1px solid #d1d5db"],
                [data-theme='dark'] #poDetailsModal [style*="border-top:1px solid #e5e7eb"] {
                    border-color:#303238 !important;
                }
                [data-theme='dark'] #poDetailsModal [style*="color:#111827"] { color:#f3f4f6 !important; }
                [data-theme='dark'] #poDetailsModal [style*="color:#4b5563"],
                [data-theme='dark'] #poDetailsModal [style*="color:#374151"] { color:#c4c7ce !important; }
                [data-theme='dark'] #poDetailsModal [style*="color:#6b7280"] { color:#9ca3af !important; }
                [data-theme='dark'] #poDetailsModal thead tr { background:#25272c; }
                [data-theme='dark'] #poDetailsModal button {
                    background:#202226 !important;
                    border-color:#3b3e45 !important;
                    color:#d1d5db !important;
                }
            </style>
            `;
            document.body.insertAdjacentHTML('beforeend', modalHtml);
        }
    </script>
    <!-- JavaScript -->
    <script src="functionality.js?v=<?php echo filemtime('functionality.js'); ?>"></script>

    <?php if ($startPOGeneration !== ''): ?>
    <script>
        fetch('purchase_orders.php?generate_po=<?php echo rawurlencode($startPOGeneration); ?>', {
            credentials: 'same-origin'
        }).catch(function (error) {
            console.error('PO artifact generation failed:', error);
        });
    </script>
    <?php endif; ?>

    <?php if ($reopenPOOnError): ?>
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            if (typeof openRequestModal === 'function') {
                openRequestModal();
                showPOModalError(<?php echo json_encode($errorMsg); ?>);
            }
        });
    </script>
    <?php endif; ?>

    <?php if ($sod_missing): ?>
    <!-- Start of Day Required Modal -->
    <div id="sodModal" class="modal"
        style="display: block; position: fixed; z-index: 9999; left: 0; top: 0; width: 100%; height: 100%; overflow: hidden; background-color: rgba(0,0,0,0.8); backdrop-filter: blur(8px);">
        <div class="modal-content"
            style="background-color: #fff; margin: 15% auto; padding: 40px; border: none; width: 450px; border-radius: 16px; text-align: center; box-shadow: 0 10px 40px rgba(0,0,0,0.3); animation: slideDown 0.4s cubic-bezier(0.18, 0.89, 0.32, 1.28);">
            <div
                style="background: #fff5f5; color: #c11b17; width: 80px; height: 80px; line-height: 80px; border-radius: 50%; font-size: 32px; margin: 0 auto 25px; border: 4px solid #fed7d7;">
                <i class="fas fa-lock"></i>
            </div>
            <h2 style="margin-bottom: 15px; color: #2d3748; font-weight: 700;">Start of Day Required</h2>
            <p style="color: #4a5568; line-height: 1.6; margin-bottom: 30px; font-size: 16px;">
                You must complete the <strong>Start of Day (SOD)</strong> inventory audit before you can manage purchase
                orders or receive stock.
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

</body>

</html>