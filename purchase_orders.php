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

checkAccess(['ADMIN', 'INVENTORY_STAFF']);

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

function generatePurchaseOrderArtifacts(PDO $conn, $po_number): void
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
        'name'    => $first_row['Supplier_Name'] ?? 'Supplier',
        'contact' => $first_row['Supplier_Contact'] ?? '',
        'email'   => $first_row['Supplier_Email'] ?? '',
        'address' => $first_row['Supplier_Address'] ?? '',
    ];

    $order_info = [
        'po_number'     => $po_number,
        'order_date'    => !empty($first_row['Order_Date']) ? date('F j, Y, g:i a', strtotime($first_row['Order_Date'])) : date('F j, Y, g:i a'),
        'expected_date' => (!empty($first_row['Expected_Date']) && $first_row['Expected_Date'] !== '0000-00-00') ? date('F j, Y', strtotime($first_row['Expected_Date'])) : 'N/A',
        'requested_by'  => trim(($first_row['First_Name'] ?? '') . ' ' . ($first_row['Last_Name'] ?? '')) ?: 'N/A',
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

    if (!empty($first_row['Supplier_Email'])) {
        sendPOEmail($po_number, $first_row['Supplier_Email'], $supplier_info['name'], $po_items, $grand_total, $pdf_path, $png_path);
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

        // 1. Handle New Supplier
        if ($supplier_id === 'new') {
            $new_sup_name = $_POST['new_supplier_name'] ?? 'Unknown Supplier';
            $new_sup_contact = $_POST['new_supplier_contact'] ?? '';
            $new_sup_email = $_POST['new_supplier_email'] ?? '';
            $new_sup_address = $_POST['new_supplier_address'] ?? '';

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
                $color_val = trim($new_colors[$new_idx] ?? '');
                $size_val = trim($new_sizes[$new_idx] ?? '');

                if (empty($name) || empty($brand) || empty($cat) || empty($color_val) || empty($size_val)) {
                    throw new Exception('New product details are required for new product purchase orders.');
                }

                $brand_code = strtoupper(substr(preg_replace('/\s+/', '', $brand), 0, 3));
                $color_code = strtoupper(substr(preg_replace('/\s+/', '', $color_val), 0, 3));
                $sku = $brand_code . "-" . strtoupper(preg_replace('/\s+/', '', $size_val)) . "-" . $color_code;

                // Find or create product immediately
                $product_id = findOrCreateProduct($conn, $name, $brand, $cat, $cost_price, $cost_price * 1.5, $sku);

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

        // Update PO Status
        $stmt = $conn->prepare("UPDATE purchase_orders SET Status = 'APPROVED' WHERE Purchase_Order_ID = ?");
        $stmt->execute([$po_id]);

        // UPDATE activity with Approved_By (but keep status as PENDING until received)
        $stmt = $conn->prepare("
            UPDATE activity 
            SET Approved_By = ?, Status = 'APPROVED'
            WHERE Activity_Type = 'PURCHASE ORDER' AND Reference_ID = ?
        ");
        $stmt->execute([$User_id, $po_id]);

        $_SESSION['successMsg'] = "Purchase Order approved successfully!";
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

        // Update PO Status
        $stmt = $conn->prepare("UPDATE purchase_orders SET Status = 'REJECTED', Notes = CONCAT(IFNULL(Notes, ''), '\nRejected: ', ?) WHERE Purchase_Order_ID = ?");
        $stmt->execute([$reject_reason, $po_id]);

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
        $stmt = $conn->prepare("SELECT User_ID, Status FROM purchase_orders WHERE Purchase_Order_ID = ?");
        $stmt->execute([$po_id]);
        $po = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($po && ($po['User_ID'] == $User_id || $Role == 'ADMIN')) {
            if ($po['Status'] == 'PENDING') {
                $stmt = $conn->prepare("UPDATE purchase_orders SET Status = 'CANCELLED' WHERE Purchase_Order_ID = ?");
                $stmt->execute([$po_id]);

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
        $selling_price = floatval($_POST['selling_price'] ?? 0);

        if ($selling_price <= 0) {
            throw new Exception("Selling price is required and must be greater than zero.");
        }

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
                    p.Product_ID
                FROM purchase_orders po
                LEFT JOIN product_variants pv ON po.Variant_ID = pv.Variant_ID
                LEFT JOIN products p ON pv.Product_ID = p.Product_ID
                WHERE po.Purchase_Order_ID = ?
            ");
            $stmt->execute([$po_id]);
            $po = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$po || $po['Status'] !== 'APPROVED')
                continue;
            if ($po_number_used === '')
                $po_number_used = $po['PO_Number'];

            $po_cost_price = floatval($po['Cost_Price'] ?? 0);
            if ($selling_price <= $po_cost_price) {
                throw new Exception("Selling price must be greater than the PO cost price (₱" . number_format($po_cost_price, 2) . ").");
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
                    $baseSku = $po['SKU'] ?? ('PO-' . $po_id);
                    $colorSku = strtoupper(substr(preg_replace('/[^A-Za-z0-9]+/', '', $receive_color), 0, 8));
                    $variantSku = $baseSku . '-' . ($colorSku ?: 'COLOR');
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
                        ->execute([$selling_price, $assorted_product_id]);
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
                        // Auto-generate a unique SKU for a genuinely new barcode variant.
                        $sku_brand = strtoupper(substr(preg_replace('/\s+/', '', $prodRow['Brand']), 0, 3));
                        $sku_size = strtoupper(preg_replace('/\s+/', '', $bd_size));
                        $sku_color = strtoupper(substr(preg_replace('/\s+/', '', $bd_color), 0, 3));
                        $base_sku = $sku_brand . '-' . $sku_size . '-' . $sku_color;
                        $stmtSkuChk = $conn->prepare("SELECT COUNT(*) FROM product_variants WHERE SKU LIKE ?");
                        $stmtSkuChk->execute([$base_sku . '%']);
                        $sku_count = (int) $stmtSkuChk->fetchColumn();
                        $final_sku = $sku_count > 0 ? $base_sku . '-' . ($sku_count + 1) : $base_sku;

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

            // Clamp inputs: ensure non-negative and do not exceed remaining quantity
            $remaining = max(0, ($po['Quantity_Ordered'] - $po['Quantity_Received']));
            if ($quantity_received < 0)
                $quantity_received = 0;
            if ($quantity_returned < 0)
                $quantity_returned = 0;
            if ($quantity_received > $remaining)
                $quantity_received = $remaining;
            if ($quantity_returned > $remaining)
                $quantity_returned = $remaining;
            // If the sum of inputs exceeds remaining, prioritize the explicitly provided received value and reduce returned
            if (($quantity_received + $quantity_returned) > $remaining) {
                $quantity_returned = max(0, $remaining - $quantity_received);
            }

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
                        ->execute([$selling_price, $po['Product_ID']]);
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

// Get filter status
$filter_status = $_GET['status'] ?? 'all';
$search = $_GET['search'] ?? '';

// Build WHERE clause
$whereConditions = ["1=1"];
$params = [];

if ($filter_status != 'all') {
    $whereConditions[] = "po.Status = :status";
    $params[':status'] = strtoupper($filter_status);
}

if ($search) {
    $whereConditions[] = "(po.PO_Number LIKE :search OR p.Product_Name LIKE :search OR p.Brand LIKE :search OR s.Supplier_Name LIKE :search)";
    $params[':search'] = "%$search%";
}

$whereSQL = implode(" AND ", $whereConditions);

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
            COALESCE(NULLIF(MIN(po.Status), ''), 'PENDING') AS Status,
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
            MIN(t.Transaction_Date) AS Received_Date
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
        ORDER BY 
            DATE(MAX(po.Order_Date)) DESC,
            CASE MIN(po.Status)
                WHEN 'PENDING' THEN 1
                WHEN 'APPROVED' THEN 2
                WHEN 'RECEIVED' THEN 3
                WHEN 'REJECTED' THEN 4
                WHEN 'CANCELLED' THEN 5
                ELSE 6
            END,
            MAX(po.Order_Date) DESC
    ";

    // Pagination Logic
    $records_per_page = 25;
    $countSql = "SELECT COUNT(DISTINCT po.PO_Number) FROM purchase_orders po 
                 LEFT JOIN product_variants pv ON po.Variant_ID = pv.Variant_ID
                 LEFT JOIN products p ON pv.Product_ID = p.Product_ID
                 INNER JOIN supplier s ON po.Supplier_ID = s.Supplier_ID
                 WHERE $whereSQL";
    $countStmt = $conn->prepare($countSql);
    $countStmt->execute($params);
    $total_records = $countStmt->fetchColumn();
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
            SELECT po.*, pv.SKU, pv.Barcode, p.Product_Name, p.Brand, pv.Variant_ID, p.Product_ID, p.Cost_Price, p.Selling_Price, sz.Size, sz.Size_Unit, c.Color_Name, cat.Category_Name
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

    // Get stats
    $totalPending = $conn->query("SELECT COUNT(*) FROM purchase_orders WHERE Status = 'PENDING'")->fetchColumn();
    $totalApproved = $conn->query("SELECT COUNT(*) FROM purchase_orders WHERE Status = 'APPROVED'")->fetchColumn();
    $totalReceived = $conn->query("SELECT COUNT(*) FROM purchase_orders WHERE Status = 'RECEIVED'")->fetchColumn();
    $totalValue = $conn->query("SELECT COALESCE(SUM(Total_Cost), 0) FROM purchase_orders WHERE Status IN ('PENDING', 'APPROVED')")->fetchColumn();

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
        }

        .main-content {
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            box-sizing: border-box;
            padding-bottom: 30px;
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
            overflow-x: hidden;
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
            background: rgba(230, 126, 34, 0.08);
            border-top: 1px solid rgba(230, 126, 34, 0.25);
            border-bottom: 1px solid rgba(230, 126, 34, 0.25);
            padding: 14px 20px;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }

        .po-section-division h3 {
            margin: 0;
            font-size: 0.9rem;
            font-weight: 700;
            color: #e67e22;
            display: flex;
            align-items: center;
            gap: 8px;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }
    </style>
</head>

<body>

    <?php include 'includes/sidebar.php'; ?>

    <div class="main-content">
        <!-- Page Header -->

        <!-- Page Header -->
        <div class="page-header">
            <p class="date"><?php echo date('l, F j, Y'); ?></p>
            <h1 class="page-title">Purchase Orders</h1>
            <div class="user-header-info">
                <?php include 'includes/notif_bell.php'; ?>
                <span class="user-name"><?php echo htmlspecialchars($First_Name . ' ' . $Last_Name); ?></span>
                <span class="role-badge <?php echo strtolower($Role); ?>"><?php echo $Role; ?></span>
                <?php if ($Role == 'INVENTORY_STAFF' || $Role == 'ADMIN'): ?>
                        <?php
                endif; ?>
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

            <div id="poSuccessModal" class="modal"
                style="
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

                <div class="modal-content"
                    style="
                        background: #111111;
                        border: 1px solid #2a2a2a;
                        border-top: 4px solid #b5121b;
                        border-radius: 14px;
                        width: 90%;
                        max-width: 460px;
                        padding: 34px 30px 28px;
                        box-shadow: 0 20px 55px rgba(0, 0, 0, 0.65);
                        text-align: center;
                        color: #ffffff;
                        animation: poModalSlideIn .3s ease;
                    ">

                    <!-- Success Icon -->
                    <div
                        style="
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
                    <h2
                        style="
                            margin: 0 0 10px;
                            color: #ffffff;
                            font-size: 1.55rem;
                            font-weight: 700;
                            letter-spacing: -0.3px;
                        ">
                        PO Created Successfully!
                    </h2>

                    <!-- Description -->
                    <p
                        style="
                            color: #a8a8a8;
                            line-height: 1.6;
                            margin: 0 0 25px;
                            font-size: 0.94rem;
                        ">
                        Purchase Order
                        <strong style="color: #d71920;">
                            <?php echo htmlspecialchars($po_num); ?>
                        </strong>
                        has been successfully
                        created<?php echo $is_auto_approved ? ' and <strong style="color:#ffffff;">Auto-Approved</strong>' : ''; ?>.
                    </p>

                    <!-- Action Buttons -->
                    <div
                        style="
                            display: flex;
                            flex-direction: column;
                            gap: 10px;
                            margin-bottom: 18px;
                        ">

                        <!-- Download PDF -->
                        <a href="<?php echo htmlspecialchars($pdf_link); ?>"
                            target="_blank"
                            class="btn"
                            style="
                                background: #b5121b;
                                border: 1px solid #b5121b;
                                color: #ffffff;
                                padding: 12px 14px;
                                border-radius: 8px;
                                font-weight: 600;
                                text-decoration: none;
                                display: flex;
                                align-items: center;
                                justify-content: center;
                                gap: 9px;
                                font-size: 0.94rem;
                                transition: all 0.2s ease;
                            "
                            onmouseover="this.style.background='#920e16';this.style.borderColor='#920e16'"
                            onmouseout="this.style.background='#b5121b';this.style.borderColor='#b5121b'">
                            <i class="fas fa-file-pdf"></i>
                            Download PDF
                        </a>

                        <!-- Print PO -->
                        <a href="<?php echo htmlspecialchars($print_link); ?>"
                            target="_blank"
                            class="btn"
                            style="
                                background: #ffffff;
                                border: 1px solid #ffffff;
                                color: #111111;
                                padding: 12px 14px;
                                border-radius: 8px;
                                font-weight: 600;
                                text-decoration: none;
                                display: flex;
                                align-items: center;
                                justify-content: center;
                                gap: 9px;
                                font-size: 0.94rem;
                                transition: all 0.2s ease;
                            "
                            onmouseover="this.style.background='#e8e8e8';this.style.borderColor='#e8e8e8'"
                            onmouseout="this.style.background='#ffffff';this.style.borderColor='#ffffff'">
                            <i class="fas fa-print"></i>
                            Print PO
                        </a>
                    </div>

                    <!-- Close Button -->
                    <button
                        onclick="document.getElementById('poSuccessModal').style.display='none'"
                        class="btn"
                        style="
                            background: #1c1c1c;
                            border: 1px solid #333333;
                            color: #999999;
                            width: 100%;
                            padding: 11px 14px;
                            border-radius: 8px;
                            font-weight: 600;
                            font-size: 0.92rem;
                            cursor: pointer;
                            transition: all 0.2s ease;
                        "
                        onmouseover="this.style.background='#262626';this.style.color='#ffffff';this.style.borderColor='#444444'"
                        onmouseout="this.style.background='#1c1c1c';this.style.color='#999999';this.style.borderColor='#333333'">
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
                $messageColor = '#f39c12';
                $messageBackground = 'rgba(243,156,18,.14)';
                $messageButtonClass = 'btn-warning';
                $messageButtonIcon = 'fa-ban';
            }
            ?>
            <div id="poMessageModal" class="modal"
                style="display:flex; position:fixed; inset:0; z-index:9999; background:rgba(0,0,0,.72); align-items:center; justify-content:center; padding:20px;"
                onclick="if(event.target === this) this.style.display='none';">
                <div class="modal-content"
                    style="width:100%; max-width:430px; padding:30px 28px 24px; border-top:4px solid <?php echo $messageColor; ?>; text-align:center;">
                    <div style="width:60px; height:60px; margin:0 auto 16px; border-radius:50%; display:flex; align-items:center; justify-content:center; background:<?php echo $messageBackground; ?>; color:<?php echo $messageColor; ?>; font-size:26px;">
                        <i class="fas <?php echo $messageIcon; ?>"></i>
                    </div>
                    <h2 style="margin:0 0 10px; color:var(--text-primary); font-size:1.35rem;"><?php echo $messageTitle; ?></h2>
                    <p style="margin:0; color:var(--text-secondary); line-height:1.55;">
                        <?php echo htmlspecialchars($successMsg); ?>
                    </p>
                    <button type="button" class="btn <?php echo $messageButtonClass; ?>" onclick="document.getElementById('poMessageModal').style.display='none'"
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
                    <div style="width:60px; height:60px; margin:0 auto 16px; border-radius:50%; display:flex; align-items:center; justify-content:center; background:rgba(231,76,60,.14); color:#e74c3c; font-size:26px;">
                        <i class="fas fa-exclamation-circle"></i>
                    </div>
                    <h2 style="margin:0 0 10px; color:var(--text-primary); font-size:1.35rem;">Unable to Complete</h2>
                    <p style="margin:0; color:var(--text-secondary); line-height:1.55;">
                        <?php echo htmlspecialchars($errorMsg); ?>
                    </p>
                    <button type="button" class="btn btn-secondary" onclick="document.getElementById('poMessageModal').style.display='none'"
                        style="margin-top:22px; min-width:110px;">
                        <i class="fas fa-times"></i> Close
                    </button>
                </div>
            </div>
        <?php endif; ?>

        <!-- Purchase Orders Main Content -->

        <!-- Stats Grid -->
        <div class="stats-grid po-stats-grid">
            <div class="stat-box pending">
                <h3>Pending Approval</h3>
                <div class="number"><?php echo $totalPending; ?></div>
            </div>
            <div class="stat-box approved">
                <h3>Approved</h3>
                <div class="number"><?php echo $totalApproved; ?></div>
            </div>
            <div class="stat-box completed">
                <h3>Received</h3>
                <div class="number"><?php echo $totalReceived; ?></div>
            </div>
            <div class="stat-box value">
                <h3>Outstanding Purchase Value</h3>
                <div class="number">₱<?php echo number_format($totalValue, 2); ?></div>
            </div>
        </div>

        <!-- Filter Tabs -->
        <div class="filter-tabs">
            <button class="filter-tab <?php echo $filter_status == 'all' ? 'active' : ''; ?>"
                onclick="window.location.href='?status=all'">
                All Orders
            </button>
            <button class="filter-tab <?php echo $filter_status == 'pending' ? 'active' : ''; ?>"
                onclick="window.location.href='?status=pending'">
                Pending
            </button>
            <button class="filter-tab <?php echo $filter_status == 'approved' ? 'active' : ''; ?>"
                onclick="window.location.href='?status=approved'">
                Approved
            </button>
            <button class="filter-tab <?php echo $filter_status == 'received' ? 'active' : ''; ?>"
                onclick="window.location.href='?status=received'">
                Received
            </button>
            <button class="filter-tab <?php echo $filter_status == 'cancelled' ? 'active' : ''; ?>"
                onclick="window.location.href='?status=cancelled'">
                Cancelled
            </button>
            <button class="filter-tab <?php echo $filter_status == 'rejected' ? 'active' : ''; ?>"
                onclick="window.location.href='?status=rejected'">
                Rejected
            </button>
        </div>

        <!-- Search -->
        <form method="GET" action="">
            <input type="hidden" name="status" value="<?php echo htmlspecialchars($filter_status); ?>">

            <div class="filters po-filters-container">

                <!-- LEFT SIDE -->
                <div class="po-filters-left">
                    <div class="filter-group">
                        <label>Search</label>
                        <input type="text" name="search" placeholder="PO number, product name, brand, supplier..."
                            value="<?php echo htmlspecialchars($search); ?>">
                    </div>

                </div>

                <!-- RIGHT SIDE -->
                <div>
                    <button type="button" onclick="openRequestModal()" class="btn btn-primary">
                        <i class="fas fa-plus-circle"></i> Request Purchase Order
                    </button>
                </div>

            </div>
        </form>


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
                                <i class="fas fa-exclamation-triangle" style="color: #f39c12;"></i>
                                Low Stock Items – Quick Request
                            </h3>
                            <span
                                style="font-size: 0.75rem; font-weight: 700; color: #e67e22; background: rgba(230, 126, 34, 0.15); padding: 4px 12px; border-radius: 20px;">
                                <?php echo count($lowStockItems); ?> Items Need Restock
                            </span>
                        </div>
                        <div class="po-table-wrap" style="max-height: 350px;">
                            <table>
                                <thead>
                                    <tr>
                                        <th>SKU</th>
                                        <th>Product</th>
                                        <th>Variant</th>
                                        <th>Current Stock</th>
                                        <th>Quick Action</th>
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
                                                        <button class="btn btn-sm btn-warning"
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
    <div id="requestModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2>Request Purchase Order</h2>
                <span class="close" onclick="closeRequestModal()">&times;</span>
            </div>
            <form id="poRequestForm" method="POST" action="" onsubmit="return validatePOForm()">
                <input type="hidden" name="request_po" value="1">
                <input type="hidden" name="po_cart_data" id="po_cart_data" value="">

                <!-- Client-side Validation Error Container -->
                <div id="po_modal_error"
                    style="display: none; background: #fee2e2; border: 1px solid #fca5a5; color: #b91c1c; padding: 12px 15px; border-radius: 8px; margin-bottom: 20px; font-size: 0.9rem; font-weight: 500;">
                </div>

                <div class="form-group">
                    <label>Select Product Variant *</label>
                    <select name="variant_id" id="variant_select" onchange="toggleQuickAddProduct(this)">
                        <option value="">Choose a variant...</option>
                        <option value="new" style="font-weight: bold; color: var(--primary-color);">[+] Add New Product
                        </option>
                        <?php foreach ($variants as $v): ?>
                                    <option value="<?php echo $v['Variant_ID']; ?>" data-cost="<?php echo $v['Cost_Price']; ?>"
                                        data-sku="<?php echo $v['SKU']; ?>"
                                        data-stock="<?php echo $v['Quantity_In_Stock'] ?? 0; ?>">
                                        <?php echo htmlspecialchars($v['Brand'] . ' - ' . $v['Product_Name'] . ' (' . $v['SKU'] . ') - Stock: ' . ($v['Quantity_In_Stock'] ?? 0)); ?>
                                    </option>
                                    <?php
                        endforeach; ?>
                    </select>
                </div>

                <!-- Quick Add Product Fields -->
                <div id="quick_add_product_fields"
                    style="display: none; background: var(--bg-secondary); padding: 15px; border-radius: 8px; margin-bottom: 20px; border: 1px solid var(--border-color);">
                    <h4 style="margin-top: 0; margin-bottom: 10px; font-size: 0.9rem; color: var(--primary-color);">New
                        Product Details</h4>
                    <div class="form-row">
                        <div class="form-group">
                            <label>Product Name *</label>
                            <input type="text" id="new_product_name" name="new_product_name"
                                placeholder="e.g. Jordan 1 Retro">
                        </div>
                        <div class="form-group">
                            <label>Brand *</label>
                            <input type="text" id="new_product_brand" name="new_product_brand" placeholder="e.g. Nike">
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Category *</label>
                        <select id="new_product_category_id" name="new_product_category_id"
                            onchange="handleCategoryAutoFillSize(this)">
                            <option value="">Select Category</option>
                            <?php foreach ($categories as $cat): ?>
                                        <option value="<?php echo $cat['Category_ID']; ?>">
                                            <?php echo htmlspecialchars($cat['Category_Name']); ?>
                                        </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-row" style="margin-top: 15px;">
                        <div class="form-group">
                            <label>Color *</label>
                            <div style="display: flex; gap: 8px;">
                                <input type="text" id="new_product_color" name="new_product_color"
                                    placeholder="e.g. Black/White" style="flex: 1;">
                                <button type="button" class="btn btn-sm btn-secondary"
                                    onclick="document.getElementById('new_product_color').value='Assorted'"
                                    style="padding: 10px; white-space: nowrap; font-size: 13px;">
                                    <i class="fas fa-palette"></i> Assorted
                                </button>
                            </div>
                        </div>
                        <div class="form-group">
                            <label>Size *</label>
                            <div style="display: flex; gap: 8px;">
                                <input type="text" id="new_product_size" name="new_product_size" placeholder="e.g. 10.5"
                                    style="flex: 1;">
                                <button type="button" class="btn btn-sm btn-secondary"
                                    onclick="document.getElementById('new_product_size').value='Assorted'"
                                    style="padding: 10px; white-space: nowrap; font-size: 13px;">
                                    <i class="fas fa-random"></i> Assorted
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="form-group">
                    <label>Supplier *</label>
                    <select name="supplier_id" id="supplier_select" required onchange="toggleQuickAddSupplier(this)">
                        <option value="">Choose a supplier...</option>
                        <option value="new" style="font-weight: bold; color: var(--primary-color);">[+] Add New Supplier
                        </option>
                        <?php foreach ($suppliers as $s): ?>
                                    <option value="<?php echo $s['Supplier_ID']; ?>">
                                        <?php echo htmlspecialchars($s['Supplier_Name'] . ' - ' . $s['Contact_Number']); ?>
                                    </option>
                                    <?php
                        endforeach; ?>
                    </select>
                </div>

                <!-- Quick Add Supplier Fields -->
                <div id="quick_add_supplier_fields"
                    style="display: none; background: var(--bg-secondary); padding: 15px; border-radius: 8px; margin-bottom: 20px; border: 1px solid var(--border-color);">
                    <h4 style="margin-top: 0; margin-bottom: 10px; font-size: 0.9rem; color: var(--primary-color);">New
                        Supplier Details</h4>
                    <div class="form-group">
                        <label>Supplier Name *</label>
                        <input type="text" id="new_supplier_name" name="new_supplier_name" placeholder="Business Name">
                    </div>
                    <div class="form-row">
                        <div class="form-group">
                            <label>Contact Number</label>
                            <input type="text" id="new_supplier_contact" name="new_supplier_contact">
                        </div>
                        <div class="form-group">
                            <label>Email</label>
                            <input type="email" id="new_supplier_email" name="new_supplier_email">
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Address</label>
                        <textarea id="new_supplier_address" name="new_supplier_address" rows="2"></textarea>
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group">
                        <label>Quantity to Order *</label>
                        <input type="number" name="quantity" id="po_quantity" min="0.01" step="any"
                            oninput="updateTotalCost()">
                    </div>

                    <div class="form-group">
                        <label>Cost Price per Unit *</label>
                        <input type="number" name="cost_price" id="cost_price" step="0.01" min="0"
                            oninput="updateTotalCost()">
                    </div>
                </div>

                <div class="form-group">
                    <label>Expected Delivery Date</label>
                    <input type="date" name="expected_date" id="po_expected_date" min="<?php echo date('Y-m-d'); ?>">
                </div>

                <div class="po-cart-container"
                    style="margin-top: 20px; border: 1px solid var(--border-color); border-radius: 8px; overflow: hidden;">
                    <div
                        style="background: var(--bg-secondary); padding: 10px; font-weight: 600; border-bottom: 1px solid var(--border-color); display: flex; justify-content: space-between; align-items: center;">
                        <span>PO Items (Cart)</span>
                        <button type="button" onclick="addToPOCart()" class="btn btn-sm btn-secondary">
                            <i class="fas fa-plus"></i> Add to List
                        </button>
                    </div>
                    <div style="max-height: 200px; overflow-y: auto;">
                        <table class="po-cart-table" style="width: 100%; border-collapse: collapse; margin-bottom: 0;">
                            <thead>
                                <tr style="background: var(--bg-hover); font-size: 0.85rem;">
                                    <th style="padding: 8px;">Product/Variant</th>
                                    <th style="padding: 8px; text-align: center;">Qty</th>
                                    <th style="padding: 8px; text-align: right;">Cost</th>
                                    <th style="padding: 8px; text-align: center;">Action</th>
                                </tr>
                            </thead>
                            <tbody id="po_cart_body">
                                <!-- Items will be added here via JS -->
                                <tr>
                                    <td colspan="4"
                                        style="text-align: center; color: var(--text-secondary); padding: 20px;">No
                                        items added yet.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div id="po_cart_footer"
                        style="padding: 10px; background: var(--bg-secondary); border-top: 1px solid var(--border-color); text-align: right; display: none;">
                        <strong>Total Batch Cost: ₱<span id="po_batch_total">0.00</span></strong>
                    </div>
                </div>

                <!-- Hidden container for submitted array data -->
                <div id="hidden_cart_inputs"></div>

                <div class="form-group" style="margin-top: 15px;">
                    <label>Shared Reason (Optional)</label>
                    <textarea name="reason" rows="2" placeholder="Why is this batch needed?"></textarea>
                </div>

                <div class="form-group">
                    <label>Shared Notes (Optional)</label>
                    <textarea name="notes" rows="2" placeholder="Additional delivery notes..."></textarea>
                </div>

                <div id="total_cost_display" class="po-total-cost-display" style="display: none;">
                    <strong class="po-total-cost-value">Total Cost: ₱<span id="total_cost_value">0.00</span></strong>
                </div>

                <div class="form-group"
                    style="margin-top: 15px; border-top: 1px solid var(--border-color); padding-top: 15px;">
                    <label>Confirm with Password *</label>
                    <input type="password" name="auth_password" required placeholder="Enter your password to confirm">
                </div>

                <button type="submit" id="submit_batch_po" class="btn btn-primary" onclick="renderPOCart()"
                    style="width: 100%; margin-top: 10px;">
                    <i class="fas fa-paper-plane"></i> Submit Batch Request
                </button>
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
    <div id="receiveModal" class="modal">
        <div class="modal-content">
            <div class="modal-header">
                <h2 style="display: flex; align-items: center; gap: 8px;">
                    <i class="fas fa-boxes" style="color: var(--accent-primary, #c11b17); font-size: 1.1rem;"></i>
                    <span>Receive Stock</span>
                </h2>
                <span class="close" onclick="closeReceiveModal()">&times;</span>
            </div>
            <form id="poReceiveForm" method="POST" action="" onsubmit="return prepareReceiveSubmit()">
                <input type="hidden" name="receive_stock" value="1">
                <input type="hidden" name="po_id" id="receive_po_id">

                <div
                    style="display: flex; justify-content: space-between; align-items: center; background: var(--bg-primary, rgba(0,0,0,0.2)); padding: 8px 14px; border-radius: 8px; border: 1px solid var(--border-color); margin-bottom: 12px;">
                    <span
                        style="font-size: 0.75rem; color: var(--text-secondary); font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em;">PO
                        NUMBER</span>
                    <strong id="receive_po_number"
                        style="font-size: 0.95rem; color: var(--accent-primary); font-family: monospace; letter-spacing: 0.03em;"></strong>
                </div>

                <div class="po-modal-stats-container">
                    <div class="po-modal-stats-grid">
                        <div>
                            <div class="po-modal-stat-label">ORDERED</div>
                            <div class="po-modal-stat-value ordered" id="receive_qty_ordered">0</div>
                        </div>
                        <div>
                            <div class="po-modal-stat-label">RECEIVED</div>
                            <div class="po-modal-stat-value received" id="receive_qty_received">0</div>
                        </div>
                        <div>
                            <div class="po-modal-stat-label">REMAINING</div>
                            <div class="po-modal-stat-value remaining" id="receive_qty_remaining">0</div>
                        </div>
                    </div>
                </div>

                <div class="form-group">
                    <label style="text-transform: uppercase; font-size: 11px; letter-spacing: 0.04em;">RIDER NAME <span
                            style="color:#e74c3c;">*</span></label>
                    <input type="text" name="rider_name" id="rider_name" required
                        placeholder="Name of rider who delivered" style="height: 32px;">
                </div>

                <div class="form-group">
                    <label style="text-transform: uppercase; font-size: 11px; letter-spacing: 0.04em;">COST
                        PRICE</label>
                    <input type="text" id="receive_cost_price" readonly placeholder="Cost price will appear here"
                        style="height: 32px; background: rgba(255,255,255,0.04); color: var(--text-secondary); cursor: not-allowed;">
                </div>

                <div class="form-group">
                    <label style="text-transform: uppercase; font-size: 11px; letter-spacing: 0.04em;">SELLING PRICE
                        <span style="color:#e74c3c;">*</span></label>
                    <input type="number" name="selling_price" id="selling_price" step="0.01" min="0.01" required
                        placeholder="Enter selling price" style="height: 32px;">
                    <small
                        style="color: var(--text-secondary); font-size: 0.78rem; display: block; margin-top: 3px;">Must
                        be greater than the PO cost price.</small>
                </div>

                <!-- Assorted Breakdown Section (shown automatically when PO has Assorted items) -->
                <div id="assorted_breakdown_section"
                    style="display:none; margin-top:16px; border: 1px solid #f39c12; border-radius:10px; padding:14px; background: rgba(243,156,18,0.06);">
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px;">
                        <div>
                            <span
                                style="font-size:0.85rem; font-weight:700; color:#f39c12; text-transform: uppercase; letter-spacing: 0.04em;">
                                <i class="fas fa-palette" style="margin-right:6px;"></i>ASSORTED STOCK — SPECIFY
                                VARIANTS
                            </span>
                            <div style="font-size:0.78rem; color: var(--text-secondary); margin-top:3px;">
                                Enter the actual Color, Size, and Quantity for each variant received.
                            </div>
                        </div>
                        <button type="button" onclick="addAssortedBreakdownRow()" class="btn btn-sm btn-secondary"
                            style="white-space:nowrap; gap:5px; height: 32px; padding: 0 10px;">
                            <i class="fas fa-plus"></i> Add Row
                        </button>
                    </div>

                    <div style="overflow-x:auto;">
                        <table style="width:100%; border-collapse:collapse; font-size:0.88rem;"
                            id="assorted_breakdown_table">
                            <thead>
                                <tr
                                    style="border-bottom:1px solid var(--border-color); color:var(--text-secondary); font-size:0.75rem; text-transform:uppercase; letter-spacing:0.04em;">
                                    <th style="padding:6px 8px; text-align:left;">COLOR *</th>
                                    <th style="padding:6px 8px; text-align:left;">SIZE *</th>
                                    <th style="padding:6px 8px; text-align:center; width:80px;">QTY *</th>
                                    <th style="padding:6px 8px; text-align:left;">BARCODE</th>
                                    <th style="padding:6px 8px; text-align:center; width:40px;"></th>
                                </tr>
                            </thead>
                            <tbody id="assorted_breakdown_body">
                                <!-- rows added via JS -->
                            </tbody>
                        </table>
                    </div>

                    <!-- Live qty validator -->
                    <div id="assorted_qty_status"
                        style="margin-top:10px; padding:8px 12px; border-radius:6px; font-size:0.85rem; font-weight:600; display:none;">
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
                    style="margin-top: 15px; border-top: 1px solid var(--border-color); padding-top: 15px;">
                    <label style="text-transform: uppercase; font-size: 11px; letter-spacing: 0.04em;">CONFIRM WITH
                        PASSWORD <span style="color:#e74c3c;">*</span></label>
                    <input type="password" name="auth_password" required placeholder="Enter your password to confirm"
                        style="height: 32px;">
                    <div id="po_auth_error" style="display: none; color: #e74c3c; font-size: 0.9rem; margin-top: 8px;">
                    </div>
                </div>

                <button type="submit" id="receive_submit_btn" class="btn btn-primary"
                    style="width: 100%; height: 38px; display: flex; align-items: center; justify-content: center; gap: 8px; font-weight: 600; font-size: 0.9rem; border-radius: 6px;">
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

            <div style="margin: 18px 0 20px; padding: 14px 16px; background: #f0f0f0; border-radius: 8px; border-left: 4px solid #c11b17; color: #1a1a1a; font-size: 0.93rem; line-height: 1.55;"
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

        function viewPODetails(id) {
            // Remove existing modal if any
            const existing = document.getElementById('poDetailsModal');
            if (existing) existing.remove();

            const po = purchaseOrders.find(p => p.Purchase_Order_ID == id);
            if (!po) return;

            let statusColor = '';
            let statusIcon = '';
            switch (po.Status) {
                case 'PENDING': statusColor = '#f39c12'; statusIcon = 'fa-clock'; break;
                case 'APPROVED': statusColor = '#3498db'; statusIcon = 'fa-check-circle'; break;
                case 'RECEIVED': statusColor = '#2ecc71'; statusIcon = 'fa-box-open'; break;
                case 'REJECTED': statusColor = '#e74c3c'; statusIcon = 'fa-times-circle'; break;
                default: statusColor = '#e74c3c'; statusIcon = 'fa-question-circle';
            }

            const orderDate = new Date(po.Order_Date).toLocaleDateString('en-US', { month: 'long', day: 'numeric', year: 'numeric' });
            const receivedDate = po.Received_Date ? new Date(po.Received_Date).toLocaleDateString('en-US', { month: 'long', day: 'numeric', year: 'numeric' }) : '-';
            const expectedDate = po.Expected_Date && po.Expected_Date !== '0000-00-00' ? new Date(po.Expected_Date).toLocaleDateString('en-US', { month: 'long', day: 'numeric', year: 'numeric' }) : '-';

            const modalHtml = `
            <div id="poDetailsModal" style="position:fixed;inset:0;z-index:9999;background:rgba(0,0,0,0.7);backdrop-filter:blur(8px);display:flex;align-items:center;justify-content:center;animation:poModalFadeIn .25s ease;" onclick="if(event.target===this)this.remove()">
                <div style="background:#111;border:1px solid #2a2a2a;border-radius:16px;width:95%;max-width:880px;max-height:90vh;overflow-y:auto;box-shadow:0 25px 60px rgba(0,0,0,0.6);animation:poModalSlideIn .3s ease;scrollbar-width:thin;scrollbar-color:#333 transparent;" onclick="event.stopPropagation()">

                    <!-- Header -->
                    <div style="padding:24px 30px;border-bottom:1px solid #222;display:flex;justify-content:space-between;align-items:center;background:linear-gradient(135deg,#111,#1a1a1a);">
                        <div>
                            <div style="display:flex;align-items:center;gap:12px;margin-bottom:6px;">
                                <i class="fas fa-file-invoice" style="font-size:20px;color:${statusColor};"></i>
                                <h2 style="margin:0;color:#fff;font-size:22px;font-weight:700;">${po.PO_Number}</h2>
                                <span style="background:${statusColor}18;color:${statusColor};padding:4px 14px;border-radius:20px;font-size:12px;font-weight:700;border:1px solid ${statusColor}35;letter-spacing:.5px;">
                                    <i class="fas ${statusIcon}" style="margin-right:4px;"></i>${po.Status}
                                </span>
                            </div>
                            <p style="margin:0;color:#666;font-size:13px;">Ordered on ${orderDate}</p>
                        </div>
                        <button onclick="document.getElementById('poDetailsModal').remove()" style="background:#1a1a1a;border:1px solid #333;color:#888;width:36px;height:36px;border-radius:10px;font-size:18px;cursor:pointer;display:flex;align-items:center;justify-content:center;transition:all .2s;" onmouseover="this.style.background='#222';this.style.color='#fff'" onmouseout="this.style.background='#1a1a1a';this.style.color='#888'">&times;</button>
                    </div>

                    <!-- Body -->
                    <div style="padding:25px 30px;display:grid;grid-template-columns:1fr 1fr;gap:24px;">

                        <!-- Product Items Table (spans full width) -->
                        <div style="background:#1a1a1a;padding:18px 20px;border-radius:10px;border:1px solid #252525;grid-column:1/-1;">
                            <h3 style="color:#666;font-size:10px;text-transform:uppercase;letter-spacing:1.2px;margin:0 0 14px 0;font-weight:600;"><i class="fas fa-box" style="margin-right:6px;color:#555;"></i>Product Information <span style="color:#3498db;font-weight:700;">(${po.Items ? po.Items.length : 1} item${(po.Items && po.Items.length > 1) ? 's' : ''})</span></h3>
                            <div style="overflow-x:auto;">
                            <table style="width:100%;border-collapse:collapse;font-size:0.88rem;">
                                <thead>
                                    <tr style="border-bottom:1px solid #2a2a2a;">
                                        <th style="padding:8px 10px;text-align:left;color:#555;font-weight:600;font-size:10px;text-transform:uppercase;letter-spacing:.5px;">Product</th>
                                        <th style="padding:8px 10px;text-align:left;color:#555;font-weight:600;font-size:10px;text-transform:uppercase;letter-spacing:.5px;">SKU</th>
                                        <th style="padding:8px 10px;text-align:center;color:#555;font-weight:600;font-size:10px;text-transform:uppercase;letter-spacing:.5px;">Size / Color</th>
                                        <th style="padding:8px 10px;text-align:center;color:#555;font-weight:600;font-size:10px;text-transform:uppercase;letter-spacing:.5px;">Unit Cost</th>
                                        <th style="padding:8px 10px;text-align:center;color:#555;font-weight:600;font-size:10px;text-transform:uppercase;letter-spacing:.5px;">Ordered</th>
                                        <th style="padding:8px 10px;text-align:center;color:#555;font-weight:600;font-size:10px;text-transform:uppercase;letter-spacing:.5px;">Received</th>
                                        <th style="padding:8px 10px;text-align:right;color:#555;font-weight:600;font-size:10px;text-transform:uppercase;letter-spacing:.5px;">Subtotal</th>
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
                        const receivedColor = isFullyReceived ? '#2ecc71' : (itemReceived > 0 ? '#f39c12' : '#888');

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
                                        <tr style="border-bottom:1px solid #1a1a1a;background:#141414;">
                                            <td style="padding:6px 10px 6px 28px;">
                                                <span style="color:#555;margin-right:4px;">↳</span>
                                                <span style="color:#bbb;font-size:0.82rem;">${(bd.Brand || '') + (bd.Brand ? ' ' : '') + (bd.Product_Name || '')}</span>
                                            </td>
                                            <td style="padding:6px 10px;color:#666;font-size:0.78rem;">${bd.SKU || '-'}</td>
                                            <td style="padding:6px 10px;text-align:center;color:#999;font-size:0.82rem;">${bd.Size || '-'} ${bd.Size_Unit || ''} · ${bd.Color_Name || '-'}</td>
                                            <td style="padding:6px 10px;text-align:center;color:#555;">-</td>
                                            <td style="padding:6px 10px;text-align:center;color:#555;">-</td>
                                            <td style="padding:6px 10px;text-align:center;"><span style="color:#2ecc71;font-weight:600;">${bdQty}</span></td>
                                            <td style="padding:6px 10px;text-align:right;color:#555;">-</td>
                                        </tr>`;
                                }).join('');
                            }
                        }

                        return `
                                        <tr style="border-bottom:1px solid #222;">
                                            <td style="padding:10px 10px;">
                                                <div style="font-weight:600;color:#eee;">${(item.Brand || '') + (item.Brand ? ' ' : '') + (item.Product_Name || 'New Product')}</div>
                                                <div style="font-size:0.75rem;color:#666;margin-top:2px;">${item.Category_Name || ''}</div>
                                            </td>
                                            <td style="padding:10px 10px;color:#888;font-size:0.82rem;">${item.SKU || '-'}</td>
                                            <td style="padding:10px 10px;text-align:center;color:#ccc;font-size:0.85rem;">${item.Size || '-'} ${item.Size_Unit || ''} · ${item.Color_Name || '-'}</td>
                                            <td style="padding:10px 10px;text-align:center;color:#ccc;">₱${parseFloat(item.Cost_Price || 0).toLocaleString(undefined, { minimumFractionDigits: 2 })}</td>
                                            <td style="padding:10px 10px;text-align:center;color:#ccc;">${itemOrdered}</td>
                                            <td style="padding:10px 10px;text-align:center;"><span style="color:${receivedColor};font-weight:600;">${itemReceived}</span></td>
                                            <td style="padding:10px 10px;text-align:right;color:#3498db;font-weight:600;">₱${subtotal.toLocaleString(undefined, { minimumFractionDigits: 2 })}</td>
                                        </tr>${subRows}`;
                    }).join('');

                    return `
${rowsHtml}
                                </tbody>
                                <tfoot>
                                    <tr style="border-top:1px solid #333;background:#141414;">
                                        <td colspan="4" style="padding:12px 10px;color:#888;font-size:13px;">Grand Total</td>
                                        <td style="padding:12px 10px;text-align:center;color:#eee;font-weight:700;">${actualTotalOrdered}</td>
                                        <td style="padding:12px 10px;text-align:center;color:${actualTotalReceived >= actualTotalOrdered ? '#2ecc71' : (actualTotalReceived > 0 ? '#f39c12' : '#888')};font-weight:700;">${actualTotalReceived}</td>
                                        <td style="padding:12px 10px;text-align:right;color:#3498db;font-size:16px;font-weight:700;">₱${actualGrandTotal.toLocaleString(undefined, { minimumFractionDigits: 2 })}</td>
                                    </tr>
                                </tfoot>`;
                })()}
                            </table>
                            </div>
                        </div>

                        <!-- Supplier -->
                        <div style="background:#1a1a1a;padding:18px 20px;border-radius:10px;border:1px solid #252525;">
                            <h3 style="color:#666;font-size:10px;text-transform:uppercase;letter-spacing:1.2px;margin:0 0 14px 0;font-weight:600;"><i class="fas fa-truck" style="margin-right:6px;color:#555;"></i>Supplier Details</h3>
                            <h4 style="margin:0 0 6px 0;color:#eee;font-size:15px;font-weight:600;">${po.Supplier_Name}</h4>
                            <p style="margin:0;color:#777;font-size:13px;"><i class="fas fa-phone-alt" style="margin-right:6px;color:#444;"></i>${po.Supplier_Contact || 'N/A'}</p>
                        </div>

                        <!-- Audit Trail -->
                        <div style="background:#1a1a1a;padding:18px 20px;border-radius:10px;border:1px solid #252525;">
                            <h3 style="color:#666;font-size:10px;text-transform:uppercase;letter-spacing:1.2px;margin:0 0 14px 0;font-weight:600;"><i class="fas fa-users" style="margin-right:6px;color:#555;"></i>Audit Trail</h3>
                            <div style="display:flex;flex-direction:column;gap:10px;">
                                <div style="display:flex;justify-content:space-between;align-items:center;">
                                    <span style="color:#666;font-size:12px;">Requested By</span>
                                    <span style="color:#ddd;font-weight:500;font-size:13px;">${po.Requested_By}</span>
                                </div>
                                <div style="display:flex;justify-content:space-between;align-items:center;">
                                    <span style="color:#666;font-size:12px;">Approved By</span>
                                    <span style="color:#ddd;font-weight:500;font-size:13px;">${po.Approved_By_Name || '-'}</span>
                                </div>
                                <div style="display:flex;justify-content:space-between;align-items:center;">
                                    <span style="color:#666;font-size:12px;">Received By</span>
                                    <span style="color:#ddd;font-weight:500;font-size:13px;">${po.Status === 'RECEIVED' && po.Received_By_Name ? po.Received_By_Name : '-'}</span>
                                </div>
                            </div>
                            ${po.Reason ? `<div style="margin-top:10px;border-top:1px solid #252525;padding-top:10px;">
                                <span style="display:block;color:#555;font-size:10px;text-transform:uppercase;margin-bottom:3px;">Reason</span>
                                <span style="color:#999;font-size:12px;font-style:italic;">"${po.Reason}"</span>
                            </div>`: ''}
                        </div>

                    </div>

                    <!-- Dates Footer -->
                    <div style="padding:14px 30px;border-top:1px solid #222;display:flex;gap:30px;background:#0d0d0d;border-radius:0 0 16px 16px;">
                        <div>
                            <span style="color:#555;font-size:10px;text-transform:uppercase;letter-spacing:.5px;">Order Date</span>
                            <p style="margin:3px 0 0;color:#aaa;font-size:12px;font-weight:500;">${orderDate}</p>
                        </div>
                        <div>
                            <span style="color:#555;font-size:10px;text-transform:uppercase;letter-spacing:.5px;">Expected Date</span>
                            <p style="margin:3px 0 0;color:#aaa;font-size:12px;font-weight:500;">${expectedDate}</p>
                        </div>
                        <div>
                            <span style="color:#555;font-size:10px;text-transform:uppercase;letter-spacing:.5px;">Received Date</span>
                            <p style="margin:3px 0 0;color:${po.Received_Date ? '#2ecc71' : '#aaa'};font-size:12px;font-weight:500;">${receivedDate}</p>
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