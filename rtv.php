<?php
session_start();
require_once "config.php";
require_once "includes/po_helpers.php";
$db = new Database();
$conn = $db->getConnection();

if (!isset($_SESSION['User_id'])) {
    header("Location: login.php");
    exit;
}

$Role = strtoupper($_SESSION['Role'] ?? 'STAFF');
$Full_Name = ($_SESSION['First_Name'] ?? '') . ' ' . ($_SESSION['Last_Name'] ?? '');
checkAccess(['ADMIN', 'INVENTORY_STAFF']);

function ensureRTVAuthorizedByColumn(PDO $conn)
{
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    try {
        // Ensure Authorized_by exists and allows NULL
        $stmt = $conn->prepare("SHOW COLUMNS FROM rtv_records LIKE 'Authorized_by'");
        $stmt->execute();
        if (!$stmt->fetch(PDO::FETCH_ASSOC)) {
            $conn->exec("ALTER TABLE rtv_records ADD COLUMN Authorized_by VARCHAR(255) DEFAULT NULL");
        } else {
            $conn->exec("ALTER TABLE rtv_records MODIFY COLUMN Authorized_by VARCHAR(255) DEFAULT NULL");
        }

        // Ensure Status column is VARCHAR(50) so REJECTED and APPROVED are supported
        $conn->exec("ALTER TABLE rtv_records MODIFY COLUMN Status VARCHAR(50) NOT NULL DEFAULT 'PENDING'");

        // Ensure Variant_ID in rtv_records allows NULL or 0 for multi-item returns
        $conn->exec("ALTER TABLE rtv_records MODIFY COLUMN Variant_ID INT(11) NULL DEFAULT NULL");

        // Ensure Activity_ID in activity_details allows 0 for RTV details
        $conn->exec("ALTER TABLE activity_details MODIFY COLUMN Activity_ID INT(11) NULL DEFAULT 0");
    } catch (PDOException $e) {
        // If the database user cannot modify schema, ignore and continue.
    }
}

ensureRTVAuthorizedByColumn($conn);
ensureSupplierInventoryTable($conn);

// ========== AJAX: Get per-supplier stock for a variant ==========
if (isset($_GET['action']) && $_GET['action'] === 'get_supplier_stock' && isset($_GET['variant_id'])) {
    $v_id = intval($_GET['variant_id']);

    // Get total in-stock for reference
    $tStmt = $conn->prepare("SELECT COALESCE(Quantity_In_Stock,0) FROM inventory WHERE Variant_ID = ?");
    $tStmt->execute([$v_id]);
    $totalStock = (int) $tStmt->fetchColumn();

    // Primary: read directly from supplier_inventory table (accurate per-supplier ledger)
    $siStmt = $conn->prepare("
        SELECT si.Supplier_ID, s.Supplier_Name, si.Quantity AS available_qty
        FROM supplier_inventory si
        JOIN supplier s ON si.Supplier_ID = s.Supplier_ID
        WHERE si.Variant_ID = ? AND si.Quantity > 0
        ORDER BY s.Supplier_Name
    ");
    $siStmt->execute([$v_id]);
    $siRows = $siStmt->fetchAll(PDO::FETCH_ASSOC);

    $result = [];
    if (!empty($siRows)) {
        // Use ledger data directly
        $ledgerTotal = array_sum(array_column($siRows, 'available_qty'));
        foreach ($siRows as $r) {
            // Cap each supplier's qty proportionally if ledger total > actual stock
            $qty = (int) $r['available_qty'];
            if ($ledgerTotal > 0 && $ledgerTotal > $totalStock) {
                $qty = (int) round(($qty / $ledgerTotal) * $totalStock);
            }
            $result[] = [
                'Supplier_ID'   => $r['Supplier_ID'],
                'Supplier_Name' => $r['Supplier_Name'],
                'available_qty' => max(0, $qty)
            ];
        }
    } else {
        // Fallback: heuristic from activity_details (for data before migration)
        $stmt = $conn->prepare("
            SELECT
                s.Supplier_ID,
                s.Supplier_Name,
                COALESCE(SUM(ad.Quantity), 0) AS received_qty,
                COALESCE((
                    SELECT SUM(si2.Quantity)
                    FROM sales_item si2
                    WHERE si2.Variant_ID = ad.Variant_ID
                      AND si2.Supplier_ID = act.Supplier_ID
                      AND si2.Status IN ('SOLD', 'COMPLETED')
                ), 0) AS sold_qty
            FROM activity_details ad
            JOIN activity act ON ad.Activity_ID = act.Activity_ID
            JOIN supplier s ON act.Supplier_ID = s.Supplier_ID
            WHERE ad.Variant_ID = ?
              AND act.Supplier_ID IS NOT NULL
              AND act.Supplier_ID > 0
              AND act.Activity_Type IN ('PURCHASE', 'ADD PRODUCT', 'Stock Addition')
            GROUP BY s.Supplier_ID, s.Supplier_Name
            ORDER BY s.Supplier_Name
        ");
        $stmt->execute([$v_id]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $r) {
            $net = min($totalStock, max(0, (int)$r['received_qty'] - (int)$r['sold_qty']));
            $result[] = [
                'Supplier_ID'   => $r['Supplier_ID'],
                'Supplier_Name' => $r['Supplier_Name'],
                'available_qty' => $net
            ];
        }

        if (empty($result) && $totalStock > 0) {
            $poSup = $conn->prepare("
                SELECT s.Supplier_ID, s.Supplier_Name
                FROM purchase_orders po
                JOIN supplier s ON po.Supplier_ID = s.Supplier_ID
                WHERE po.Variant_ID = ?
                ORDER BY po.Purchase_Order_ID DESC LIMIT 1
            ");
            $poSup->execute([$v_id]);
            $ps = $poSup->fetch(PDO::FETCH_ASSOC);
            if ($ps) {
                $result[] = [
                    'Supplier_ID'   => $ps['Supplier_ID'],
                    'Supplier_Name' => $ps['Supplier_Name'],
                    'available_qty' => $totalStock
                ];
            }
        }
    }

    header('Content-Type: application/json');
    echo json_encode(['suppliers' => $result, 'total_stock' => $totalStock]);
    exit;
}

if (!function_exists('verifyUserPassword')) {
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
}

if (!function_exists('validateRiderContact')) {
    /**
     * Rider contacts are numbers only: no spaces, letters, dashes or any other
     * special character. Must start with 639 and be exactly 12 digits.
     * Returns '' when the value is acceptable, otherwise the error message.
     */
    function validateRiderContact($contact, $required = false)
    {
        $contact = trim((string) $contact);
        if ($contact === '') {
            return $required
                ? 'Rider contact number is required when a rider is assigned.'
                : '';
        }
        if (!preg_match('/^[0-9]{12}$/', $contact)) {
            return 'Rider contact number must be 12 digits, numbers only (no letters, spaces, dashes or symbols).';
        }
        if (strpos($contact, '639') !== 0) {
            return 'Rider contact number must start with 639.';
        }
        return '';
    }
}

if (!function_exists('handleRtvAuthCheck')) {
    /**
     * Lightweight endpoint used by the Create RTV dialog to verify the
     * operator's password as they type, so the "Process RTV" button only
     * becomes clickable once the password is confirmed correct.
     * Nothing is written here: the authoritative check still runs inside the
     * rtv_submit handler below.
     */
    function handleRtvAuthCheck($conn)
    {
        header('Content-Type: application/json');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

        $password = (string) ($_POST['password'] ?? '');

        if (trim($password) === '') {
            echo json_encode([
                'ok' => false,
                'message' => 'Enter your password to confirm the RTV.',
            ]);
            exit;
        }

        if (!verifyUserPassword($conn, $_SESSION['User_id'] ?? 0, $password)) {
            echo json_encode([
                'ok' => false,
                'message' => 'Incorrect password. Please check it and try again.',
            ]);
            exit;
        }

        echo json_encode(['ok' => true]);
        exit;
    }
}

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'rtv_auth_check'
) {
    handleRtvAuthCheck($conn);
}

$success = $_GET['success'] ?? '';
$error = $_GET['error'] ?? '';

// Handle RTV Action
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'rtv_submit') {
    $supplier_id = intval($_POST['supplier_id'] ?? 0);
    $reason = trim($_POST['reason'] ?? '');
    $rider_name = trim($_POST['rider_name'] ?? '');
    $rider_contact = preg_replace('/\D/', '', trim($_POST['rider_contact'] ?? ''));
    $rider_vehicle = trim($_POST['rider_vehicle'] ?? '');
    $auth_password = (string) ($_POST['auth_password'] ?? '');
    $processor_name = trim(($_SESSION['First_Name'] ?? '') . ' ' . ($_SESSION['Last_Name'] ?? ''));
    $items = $_POST['items'] ?? [];

    // Password confirmation: required and verified on the server before any
    // RTV record is created. The password is only used for authorization and is
    // never written to the database.
    if (trim($auth_password) === '') {
        header("Location: rtv.php?error=" . urlencode("Please enter your password to confirm the RTV."));
        exit;
    }
    if (!verifyUserPassword($conn, $_SESSION['User_id'], $auth_password)) {
        header("Location: rtv.php?error=" . urlencode("Incorrect password. RTV was not created."));
        exit;
    }

    // Fallback for single variant if submitted traditionally
    if (empty($items) && !empty($_POST['variant_id'])) {
        $items = [
            [
                'variant_id' => intval($_POST['variant_id']),
                'quantity' => intval($_POST['quantity'] ?? 1)
            ]
        ];
    }

    if (empty($supplier_id) || empty($items) || !is_array($items) || $reason === '') {
        header("Location: rtv.php?error=" . urlencode("Please select a supplier, at least one product variant with valid quantity, and provide a reason/notes."));
        exit;
    }

    // Consolidate duplicate variants into clean items
    $clean_items = [];
    foreach ($items as $it) {
        $v_id = intval($it['variant_id'] ?? 0);
        $qty = intval($it['quantity'] ?? 0);
        if ($v_id > 0 && $qty > 0) {
            if (isset($clean_items[$v_id])) {
                $clean_items[$v_id] += $qty;
            } else {
                $clean_items[$v_id] = $qty;
            }
        }
    }

    if (empty($clean_items)) {
        header("Location: rtv.php?error=" . urlencode("Please specify valid return quantities for the selected variants."));
        exit;
    }

    // Validate each RTV row against the supplier-specific available stock, not the total stock.
    $supplierQtyStmt = $conn->prepare("SELECT Quantity FROM supplier_inventory WHERE Variant_ID = ? AND Supplier_ID = ? LIMIT 1");
    foreach ($clean_items as $variant_id => $quantity) {
        $supplierQtyStmt->execute([$variant_id, $supplier_id]);
        $supplierAvail = (int) $supplierQtyStmt->fetchColumn();
        if ($supplierAvail <= 0 || $quantity > $supplierAvail) {
            header("Location: rtv.php?error=" . urlencode("Return quantity exceeds the available stock for the selected supplier on one or more variants."));
            exit;
        }
    }

    // A rider may optionally be captured when creating the RTV. Both roles that
    // can reach this page (ADMIN and INVENTORY_STAFF) may supply the details.
    $has_rider_info = !empty($rider_name);
    if ($has_rider_info) {
        $contact_error = validateRiderContact($rider_contact, true);
        if ($contact_error !== '') {
            header("Location: rtv.php?error=" . urlencode($contact_error));
            exit;
        }
    } else {
        // A contact number without a rider name is meaningless.
        $rider_contact = '';
    }
    $initial_status = $has_rider_info ? 'RIDER_ASSIGNED' : 'PENDING';
    $authorized_by = null;
    $final_rider_name = $rider_name ?: null;
    $final_rider_contact = $rider_contact ?: null;
    $final_rider_vehicle = $rider_vehicle ?: null;

    try {
        $conn->beginTransaction();

        $total_qty = array_sum($clean_items);
        $first_variant_id = array_key_first($clean_items);

        // 1. Record single RTV header
        $insRtv = $conn->prepare("
            INSERT INTO rtv_records (Variant_ID, Supplier_ID, Quantity, Reason, Processor, Created_At, Status, Authorized_by, Rider_Name, Rider_Contact, Rider_Vehicle)
            VALUES (?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?)
        ");
        $insRtv->execute([$first_variant_id, $supplier_id, $total_qty, $reason, $processor_name, $initial_status, $authorized_by, $final_rider_name, $final_rider_contact, $final_rider_vehicle]);
        $rtv_id = (int) $conn->lastInsertId();

        $deductInv = $conn->prepare("UPDATE inventory SET Quantity_In_Stock = Quantity_In_Stock - ? WHERE Variant_ID = ? AND Quantity_In_Stock >= ?");
        $stkStmt = $conn->prepare("
            SELECT i.Quantity_In_Stock, COALESCE(p.Cost_Price, p.Selling_Price, 0.00) AS Unit_Price
            FROM inventory i
            JOIN product_variants pv ON i.Variant_ID = pv.Variant_ID
            JOIN products p ON pv.Product_ID = p.Product_ID
            WHERE i.Variant_ID = ?
        ");
        $insActDet = $conn->prepare("
            INSERT INTO activity_details (Activity_ID, rtv_ID, Variant_ID, Quantity, Previous_Stock, New_Stock, Unit_Price)
            VALUES (0, ?, ?, ?, ?, ?, ?)
        ");

        // 2. Process each variant: deduct stock & insert into activity_details with rtv_ID
        foreach ($clean_items as $variant_id => $quantity) {
            // Fetch current stock and price
            $stkStmt->execute([$variant_id]);
            $stkRow = $stkStmt->fetch(PDO::FETCH_ASSOC);
            if (!$stkRow || $stkRow['Quantity_In_Stock'] < $quantity) {
                throw new Exception("Insufficient stock for variant ID {$variant_id}.");
            }
            $prev_stock = (int) $stkRow['Quantity_In_Stock'];
            $new_stock = $prev_stock - $quantity;
            $unit_price = (float) $stkRow['Unit_Price'];

            // Deduct Stock immediately
            $deductInv->execute([$quantity, $variant_id, $quantity]);
            if ($deductInv->rowCount() === 0) {
                throw new Exception("Insufficient stock for variant ID {$variant_id}.");
            }

            // Deduct from supplier_inventory immediately
            if ($supplier_id) {
                $conn->prepare("
                    UPDATE supplier_inventory
                    SET Quantity = GREATEST(0, Quantity - ?),
                        Last_Updated = CURRENT_TIMESTAMP
                    WHERE Variant_ID = ? AND Supplier_ID = ?
                ")->execute([$quantity, $variant_id, $supplier_id]);
            }

            // Insert into activity_details using rtv_ID
            $insActDet->execute([$rtv_id, $variant_id, $quantity, $prev_stock, $new_stock, $unit_price]);
        }

        $conn->commit();

        $itemCount = count($clean_items);

        if ($is_admin_create) {
            // Send supplier email immediately since admin auto-approved
            $email_sent = triggerRTVEmail($conn, $rtv_id);
            $email_note = $email_sent ? ' Notification email sent to supplier.' : ' (Note: Supplier has no registered email or email could not be sent.)';
            $msg = "RTV-" . str_pad($rtv_id, 4, '0', STR_PAD_LEFT) . " created and auto-approved for {$itemCount} variant(s) ({$total_qty} pcs)." . $email_note;
        } else {
            $msg = "RTV request RTV-" . str_pad($rtv_id, 4, '0', STR_PAD_LEFT) . " for {$itemCount} variant(s) ({$total_qty} pcs) created and waiting for Admin approval.";
        }

        header("Location: rtv.php?success=" . urlencode($msg));
        exit;
    } catch (Exception $e) {
        if ($conn && $conn->inTransaction()) {
            $conn->rollBack();
        }
        $error = "Error: " . $e->getMessage();
    }
}

// Handle Assign Rider (STRICTLY Inventory Staff only - Admin cannot assign rider)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'assign_rider') {
    if ($Role !== 'INVENTORY_STAFF') {
        header("Location: rtv.php?error=" . urlencode("Access Denied: Only Inventory Staff can assign or edit riders."));
        exit;
    }
    $rtv_id = intval($_POST['rtv_id'] ?? 0);
    $rider_name = trim($_POST['rider_name'] ?? '');
    $rider_contact = preg_replace('/\D/', '', trim($_POST['rider_contact'] ?? ''));
    $rider_vehicle = trim($_POST['rider_vehicle'] ?? '');

    // Keep the user on the filtered view they opened the modal from, rather than
    // dropping them back on the unfiltered list.
    $return_status = strtolower(trim($_POST['return_status'] ?? 'all'));
    if (!in_array($return_status, ['all', 'pending', 'approved', 'rejected', 'completed'], true)) {
        $return_status = 'all';
    }
    $return_url = 'rtv.php?status=' . urlencode($return_status) . '&page=' . max(1, intval($_POST['return_page'] ?? 1));

    if (empty($rider_name)) {
        header("Location: $return_url&error=" . urlencode("Rider Name is required to assign a rider."));
        exit;
    }
    $contact_error = validateRiderContact($rider_contact, true);
    if ($contact_error !== '') {
        header("Location: $return_url&error=" . urlencode($contact_error));
        exit;
    }
    if (empty($rider_vehicle)) {
        header("Location: $return_url&error=" . urlencode("Vehicle Info / Plate No. is required to assign a rider."));
        exit;
    }

    try {
        $stmt = $conn->prepare("SELECT * FROM rtv_records WHERE rtv_id = ? AND Status IN ('PENDING', 'RIDER_ASSIGNED')");
        $stmt->execute([$rtv_id]);
        $rtv = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($rtv) {
            $updateStmt = $conn->prepare("UPDATE rtv_records SET Rider_Name = ?, Rider_Contact = ?, Rider_Vehicle = ?, Status = 'RIDER_ASSIGNED' WHERE rtv_id = ?");
            $updateStmt->execute([$rider_name, $rider_contact, $rider_vehicle, $rtv_id]);

            header("Location: $return_url&success=" . urlencode("Rider details successfully saved. RTV is now ready for Admin approval."));
            exit;
        } else {
            header("Location: $return_url&error=" . urlencode("RTV record not found or cannot be modified."));
            exit;
        }
    } catch (Exception $e) {
        $error = "Assign Rider Error: " . $e->getMessage();
    }
}

// Handle Admin Reject
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'reject_rtv' && $Role == 'ADMIN') {
    $is_ajax = !empty($_POST['ajax']);
    $rtv_id = intval($_POST['rtv_id'] ?? 0);
    $admin_password = trim($_POST['admin_password'] ?? '');

    // Verify admin password first
    if (empty($admin_password)) {
        if ($is_ajax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Please enter your admin password.']);
            exit;
        }
        header("Location: rtv.php?error=" . urlencode("Password is required to reject an RTV."));
        exit;
    }

    $adminStmt = $conn->prepare("SELECT Password_Hash FROM users WHERE User_ID = ? LIMIT 1");
    $adminStmt->execute([$_SESSION['User_id']]);
    $adminRow = $adminStmt->fetch(PDO::FETCH_ASSOC);

    if (!$adminRow || !password_verify($admin_password, $adminRow['Password_Hash'])) {
        if ($is_ajax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Incorrect password. Please try again.']);
            exit;
        }
        header("Location: rtv.php?error=" . urlencode("Incorrect password. RTV rejection was not processed."));
        exit;
    }

    try {
        $conn->beginTransaction();

        $stmt = $conn->prepare("SELECT * FROM rtv_records WHERE rtv_id = ? AND Status IN ('PENDING', 'RIDER_ASSIGNED')");
        $stmt->execute([$rtv_id]);
        $rtv = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($rtv) {
            // Check if items are recorded in activity_details
            $detStmt = $conn->prepare("SELECT Variant_ID, Quantity FROM activity_details WHERE rtv_ID = ?");
            $detStmt->execute([$rtv_id]);
            $detRows = $detStmt->fetchAll(PDO::FETCH_ASSOC);

            $rtv_supplier_id = (int) ($rtv['Supplier_ID'] ?? 0);
            $restoreSupStmt = $conn->prepare("
                INSERT INTO supplier_inventory (Variant_ID, Supplier_ID, Quantity)
                VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE Quantity = Quantity + VALUES(Quantity), Last_Updated = CURRENT_TIMESTAMP
            ");

            if (!empty($detRows)) {
                // Use ABS() because activity_details stores negative Quantity for RTV deductions
                $restoreStmt = $conn->prepare("UPDATE inventory SET Quantity_In_Stock = Quantity_In_Stock + ABS(?) WHERE Variant_ID = ?");
                foreach ($detRows as $dr) {
                    $restQty = abs((int)$dr['Quantity']);
                    $restoreStmt->execute([$restQty, $dr['Variant_ID']]);

                    // -- Also restore to supplier_inventory --
                    $itemSupId = $rtv_supplier_id;
                    if ($itemSupId > 0 && $restQty > 0) {
                        $restoreSupStmt->execute([$dr['Variant_ID'], $itemSupId, $restQty]);
                    }
                }
            } elseif (!empty($rtv['Variant_ID']) && empty($rtv['PO_ID'])) {
                // Fallback for legacy single-item records
                $fallbackQty = abs((int)$rtv['Quantity']);
                $stmt2 = $conn->prepare("UPDATE inventory SET Quantity_In_Stock = Quantity_In_Stock + ? WHERE Variant_ID = ?");
                $stmt2->execute([$fallbackQty, $rtv['Variant_ID']]);

                // -- Also restore to supplier_inventory --
                $itemSupId = $rtv_supplier_id;
                if ($itemSupId > 0 && $fallbackQty > 0) {
                    $restoreSupStmt->execute([$rtv['Variant_ID'], $itemSupId, $fallbackQty]);
                }
            }

            // -- Log the stock restoration to activity so it appears in Stock History --
            $approver_name = trim(($_SESSION['First_Name'] ?? '') . ' ' . ($_SESSION['Last_Name'] ?? ''));
            $trans_number  = generateActivityNumber($conn);
            $actStmt = $conn->prepare("
                INSERT INTO activity
                    (Activity_Type, Activity_Number, Processed_By, Supplier_ID, Status, Notes)
                VALUES ('RETURN_SUPPLIER', ?, ?, ?, 'COMPLETED', ?)
            ");
            $actStmt->execute([
                $trans_number,
                $_SESSION['User_id'],
                $rtv['Supplier_ID'] ?? null,
                "[RTV REJECTED - Stock Restored] RTV #{$rtv_id}. Stock returned to inventory."
            ]);
            $act_id = (int) $conn->lastInsertId();

            // Log per-item details so Stock History shows correct Prev/New values
            $itemsToLog = !empty($detRows) ? $detRows : (
                !empty($rtv['Variant_ID']) ? [['Variant_ID' => $rtv['Variant_ID'], 'Quantity' => abs((int)$rtv['Quantity'])]] : []
            );
            if (!empty($itemsToLog) && $act_id) {
                $curStk = $conn->prepare("SELECT Quantity_In_Stock FROM inventory WHERE Variant_ID = ?");
                $detLogStmt = $conn->prepare("
                    INSERT INTO activity_details
                        (Activity_ID, Variant_ID, Quantity, Previous_Stock, New_Stock, Unit_Price)
                    VALUES (?, ?, ?, ?, ?, 0)
                ");
                foreach ($itemsToLog as $dr) {
                    $curStk->execute([$dr['Variant_ID']]);
                    $newStk = (int) ($curStk->fetchColumn() ?: 0);
                    $restoredQty = abs((int)$dr['Quantity']);
                    $prevStk = $newStk - $restoredQty; // what it was before restore
                    $detLogStmt->execute([$act_id, $dr['Variant_ID'], $restoredQty, $prevStk, $newStk]);
                }
            }

            // Update Status to REJECTED, record rejector
            $stmt = $conn->prepare("UPDATE rtv_records SET Status = 'REJECTED', Authorized_by = ? WHERE rtv_id = ?");
            $stmt->execute([$approver_name, $rtv_id]);

            $conn->commit();

            $succMsg = "RTV request rejected and stock restored.";
            if ($is_ajax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => true, 'message' => $succMsg]);
                exit;
            }
            header("Location: rtv.php?success=" . urlencode($succMsg));
            exit;
        } else {
            $conn->rollBack();
            $errMsg = "Pending RTV record not found or already processed.";
            if ($is_ajax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => $errMsg]);
                exit;
            }
            header("Location: rtv.php?error=" . urlencode($errMsg));
            exit;
        }
    } catch (Exception $e) {
        if ($conn && $conn->inTransaction()) {
            $conn->rollBack();
        }
        if ($is_ajax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Rejection Error: ' . $e->getMessage()]);
            exit;
        }
        $error = "Rejection Error: " . $e->getMessage();
    }
}

// Handle Admin Approval
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'approve_rtv' && $Role == 'ADMIN') {
    $is_ajax = !empty($_POST['ajax']);
    $rtv_id = intval($_POST['rtv_id'] ?? 0);
    $admin_password = trim($_POST['admin_password'] ?? '');

    // Verify admin password first
    if (empty($admin_password)) {
        if ($is_ajax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Please enter your admin password.']);
            exit;
        }
        header("Location: rtv.php?error=" . urlencode("Password is required to approve an RTV."));
        exit;
    }

    $adminStmt = $conn->prepare("SELECT Password_Hash FROM users WHERE User_ID = ? LIMIT 1");
    $adminStmt->execute([$_SESSION['User_id']]);
    $adminRow = $adminStmt->fetch(PDO::FETCH_ASSOC);

    if (!$adminRow || !password_verify($admin_password, $adminRow['Password_Hash'])) {
        if ($is_ajax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Incorrect password. Please try again.']);
            exit;
        }
        header("Location: rtv.php?error=" . urlencode("Incorrect password. RTV approval was not processed."));
        exit;
    }

    try {
        $conn->beginTransaction();

        // Get RTV details
        $stmt = $conn->prepare("SELECT * FROM rtv_records WHERE rtv_id = ? AND Status IN ('PENDING', 'RIDER_ASSIGNED')");
        $stmt->execute([$rtv_id]);
        $rtv = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($rtv) {
            // A rider must be assigned by Inventory Staff before Admin can approve
            if (empty(trim((string) ($rtv['Rider_Name'] ?? ''))) && $rtv['Status'] !== 'RIDER_ASSIGNED') {
                $conn->rollBack();
                $errNotice = "Rider assignment by Inventory Staff is required before approving RTV.";
                if ($is_ajax) {
                    header('Content-Type: application/json');
                    echo json_encode(['success' => false, 'message' => $errNotice]);
                    exit;
                }
                header("Location: rtv.php?error=" . urlencode($errNotice));
                exit;
            }

            // Update Status to APPROVED, record approver
            $approver_name = trim(($_SESSION['First_Name'] ?? '') . ' ' . ($_SESSION['Last_Name'] ?? ''));
            $stmt = $conn->prepare("UPDATE rtv_records SET Status = 'APPROVED', Authorized_by = ? WHERE rtv_id = ?");
            $stmt->execute([$approver_name, $rtv_id]);

            // Stock was already deducted upon RTV creation/adjustment. Approving confirms the return.
            $conn->commit();

            // Trigger email notification to supplier when Admin approves
            $email_sent = triggerRTVEmail($conn, (int) $rtv_id);

            $succMsg = $email_sent
                ? "RTV approved and notification email sent to supplier."
                : "RTV approved. (Note: Supplier has no registered email or email could not be sent)";

            if ($is_ajax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => true, 'message' => $succMsg]);
                exit;
            }

            header("Location: rtv.php?success=" . urlencode($succMsg));
            exit;
        } else {
            $conn->rollBack();
            if ($is_ajax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => 'Pending RTV record not found or already processed.']);
                exit;
            }
            header("Location: rtv.php?error=" . urlencode("Pending RTV record not found or already processed."));
            exit;
        }
    } catch (Exception $e) {
        if ($conn && $conn->inTransaction()) {
            $conn->rollBack();
        }
        if ($is_ajax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Approval Error: ' . $e->getMessage()]);
            exit;
        }
        $error = "Approval Error: " . $e->getMessage();
    }
}

// Handle Manual Completion after supplier confirmation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'complete_rtv' && in_array($Role, ['ADMIN', 'INVENTORY_STAFF'], true)) {
    $is_ajax = !empty($_POST['ajax']);
    $rtv_id = intval($_POST['rtv_id'] ?? 0);
    $admin_password = trim($_POST['admin_password'] ?? '');

    // Require password confirmation
    if (empty($admin_password)) {
        if ($is_ajax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Please enter your password to confirm.']);
            exit;
        }
        header("Location: rtv.php?error=" . urlencode("Password is required to complete an RTV."));
        exit;
    }

    $adminStmt = $conn->prepare("SELECT Password_Hash FROM users WHERE User_ID = ? LIMIT 1");
    $adminStmt->execute([$_SESSION['User_id']]);
    $adminRow = $adminStmt->fetch(PDO::FETCH_ASSOC);

    if (!$adminRow || !password_verify($admin_password, $adminRow['Password_Hash'])) {
        if ($is_ajax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Incorrect password. Please try again.']);
            exit;
        }
        header("Location: rtv.php?error=" . urlencode("Incorrect password. RTV completion was not processed."));
        exit;
    }

    try {
        $conn->beginTransaction();

        $stmt = $conn->prepare("SELECT rtv_id, Status FROM rtv_records WHERE rtv_id = ? AND Status IN ('APPROVED', 'RETURNED')");
        $stmt->execute([$rtv_id]);
        $rtv = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($rtv) {
            $stmt2 = $conn->prepare("UPDATE rtv_records SET Status = 'COMPLETED' WHERE rtv_id = ?");
            $stmt2->execute([$rtv_id]);
            $conn->commit();

            $succMsg = "RTV marked as completed.";
            if ($is_ajax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => true, 'message' => $succMsg]);
                exit;
            }
            header("Location: rtv.php?success=" . urlencode($succMsg));
            exit;
        } else {
            $conn->rollBack();
            $errMsg = "RTV record not found or cannot be marked as completed.";
            if ($is_ajax) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => $errMsg]);
                exit;
            }
            header("Location: rtv.php?error=" . urlencode($errMsg));
            exit;
        }
    } catch (Exception $e) {
        if ($conn && $conn->inTransaction()) {
            $conn->rollBack();
        }
        if ($is_ajax) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => 'Completion Error: ' . $e->getMessage()]);
            exit;
        }
        $error = "Completion Error: " . $e->getMessage();
    }
}

// Fetch active suppliers only
$suppliers = $conn->query("SELECT Supplier_ID, Supplier_Name, Email, Contact_Number, Address FROM supplier WHERE Is_Active = 1 ORDER BY Supplier_Name")->fetchAll(PDO::FETCH_ASSOC);

// Fetch in-stock variants with all associated Supplier_IDs from activity, purchase_orders, or rtv_records
$items = $conn->query("
    SELECT pv.Variant_ID, pv.SKU, p.Product_Name, p.Brand, i.Quantity_In_Stock,
           COALESCE(GROUP_CONCAT(DISTINCT sup_map.Supplier_ID), '') AS supplier_ids,
           COALESCE(
               (SELECT a.Supplier_ID 
                FROM activity_details ad 
                JOIN activity a ON ad.Activity_ID = a.Activity_ID 
                WHERE ad.Variant_ID = pv.Variant_ID AND a.Supplier_ID IS NOT NULL AND a.Supplier_ID > 0 
                ORDER BY a.Transaction_Date DESC LIMIT 1),
               (SELECT po.Supplier_ID FROM purchase_orders po WHERE po.Variant_ID = pv.Variant_ID AND po.Supplier_ID > 0 ORDER BY po.Purchase_Order_ID DESC LIMIT 1),
               (SELECT r.Supplier_ID FROM rtv_records r WHERE r.Variant_ID = pv.Variant_ID AND r.Supplier_ID > 0 ORDER BY r.Created_At DESC LIMIT 1),
               0
           ) AS Primary_Supplier_ID
    FROM product_variants pv
    JOIN products p ON pv.Product_ID = p.Product_ID
    JOIN inventory i ON pv.Variant_ID = i.Variant_ID
    LEFT JOIN (
        SELECT act.Supplier_ID, ad.Variant_ID
        FROM activity act
        JOIN activity_details ad ON act.Activity_ID = ad.Activity_ID
        WHERE act.Supplier_ID IS NOT NULL AND act.Supplier_ID > 0
        UNION
        SELECT po.Supplier_ID, po.Variant_ID
        FROM purchase_orders po
        WHERE po.Supplier_ID IS NOT NULL AND po.Supplier_ID > 0
        UNION
        SELECT r.Supplier_ID, r.Variant_ID
        FROM rtv_records r
        WHERE r.Supplier_ID IS NOT NULL AND r.Supplier_ID > 0
    ) sup_map ON pv.Variant_ID = sup_map.Variant_ID
    WHERE i.Quantity_In_Stock > 0
    GROUP BY pv.Variant_ID, pv.SKU, p.Product_Name, p.Brand, i.Quantity_In_Stock
    ORDER BY p.Product_Name, pv.SKU
")->fetchAll(PDO::FETCH_ASSOC);

foreach ($items as &$it) {
    $ids = array_filter(array_map('intval', explode(',', $it['supplier_ids'] ?? '')));

    // Also add any supplier_inventory suppliers (more reliable than activity history)
    $siIds = $conn->prepare("SELECT Supplier_ID FROM supplier_inventory WHERE Variant_ID = ? AND Quantity > 0");
    $siIds->execute([$it['Variant_ID']]);
    $siSupIds = $siIds->fetchAll(PDO::FETCH_COLUMN);
    foreach ($siSupIds as $sid) {
        $ids[] = (int) $sid;
    }

    if (empty($ids) && !empty($it['Primary_Supplier_ID'])) {
        $ids[] = (int) $it['Primary_Supplier_ID'];
    }
    $it['supplier_ids'] = array_values(array_unique($ids));
    $it['Supplier_ID'] = !empty($ids) ? $ids[0] : (int) ($it['Primary_Supplier_ID'] ?? 0);

    // Build supplier_qty_map: { supplierId: qty } from supplier_inventory
    $sqMap = [];
    if (!empty($it['supplier_ids'])) {
        $sqStmt = $conn->prepare("SELECT Supplier_ID, Quantity FROM supplier_inventory WHERE Variant_ID = ? AND Quantity > 0 ORDER BY Quantity DESC, Supplier_ID ASC");
        $sqStmt->execute([$it['Variant_ID']]);
        $supplierRows = $sqStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($supplierRows as $sqRow) {
            $sqMap[(int) $sqRow['Supplier_ID']] = (int) $sqRow['Quantity'];
        }

        $ledger_total = array_sum($sqMap);
        $actual_total = (int) $it['Quantity_In_Stock'];
        if ($ledger_total > $actual_total && $actual_total >= 0) {
            $normalized_map = [];
            $remaining = $actual_total;
            foreach ($supplierRows as $sqRow) {
                $supplier_id = (int) $sqRow['Supplier_ID'];
                $current_qty = (int) $sqRow['Quantity'];
                $allowed_qty = $remaining > 0 ? min($current_qty, $remaining) : 0;
                if ($allowed_qty > 0) {
                    $normalized_map[$supplier_id] = $allowed_qty;
                }
                $remaining -= $allowed_qty;
                if ($remaining <= 0) {
                    break;
                }
            }
            $sqMap = $normalized_map;
        }
    }
    $it['supplier_qty_map'] = $sqMap;
}
unset($it);

// Metrics counts (all time totals)
$statCompleted = (int) $conn->query("SELECT COUNT(*) FROM rtv_records WHERE Status = 'COMPLETED'")->fetchColumn();
$statApproved = (int) $conn->query("SELECT COUNT(*) FROM rtv_records WHERE Status IN ('APPROVED', 'RETURNED')")->fetchColumn();
$statPending = (int) $conn->query("SELECT COUNT(*) FROM rtv_records WHERE Status IN ('PENDING', 'RIDER_ASSIGNED')")->fetchColumn();
$statRejected = (int) $conn->query("SELECT COUNT(*) FROM rtv_records WHERE Status = 'REJECTED'")->fetchColumn();

// Filter Status
$filter_status = strtolower(trim($_GET['status'] ?? 'all'));
$valid_statuses = ['all', 'completed', 'pending', 'approved', 'rejected'];
if (!in_array($filter_status, $valid_statuses, true)) {
    $filter_status = 'all';
}

$where_clause = "";
if ($filter_status === 'completed') {
    $where_clause = "WHERE r.Status = 'COMPLETED'";
} elseif ($filter_status === 'pending') {
    $where_clause = "WHERE r.Status IN ('PENDING', 'RIDER_ASSIGNED')";
} elseif ($filter_status === 'approved') {
    $where_clause = "WHERE r.Status IN ('APPROVED', 'RETURNED')";
} elseif ($filter_status === 'rejected') {
    $where_clause = "WHERE r.Status = 'REJECTED'";
}

// Pagination
$per_page = 7;
$total_records = 0;
$page = max(1, intval($_GET['page'] ?? 1));

$count_result = $conn->query("SELECT COUNT(*) FROM rtv_records r {$where_clause}")->fetchColumn();
$total_records = (int) $count_result;
$total_pages = max(1, (int) ceil($total_records / $per_page));
$page = min($page, $total_pages);
$offset = ($page - 1) * $per_page;

$history_sql = "
    SELECT r.*, s.Supplier_Name, po.PO_Number, sl.Transaction_Number AS Sale_Number,
           pv.SKU AS Legacy_SKU, p.Product_Name AS Legacy_Product_Name,
           (
               SELECT act.Activity_Number 
               FROM activity_details ad_act 
               JOIN activity act ON ad_act.Activity_ID = act.Activity_ID 
               WHERE ad_act.rtv_ID = r.rtv_id AND act.Activity_ID > 0
               ORDER BY act.Activity_ID DESC LIMIT 1
           ) AS Activity_Number
    FROM rtv_records r
    JOIN supplier s ON r.Supplier_ID = s.Supplier_ID
    LEFT JOIN product_variants pv ON r.Variant_ID = pv.Variant_ID
    LEFT JOIN products p ON pv.Product_ID = p.Product_ID
    LEFT JOIN purchase_orders po ON r.PO_ID = po.Purchase_Order_ID
    LEFT JOIN sales sl ON r.Sale_ID = sl.Sale_ID
    {$where_clause}
    ORDER BY 
        CASE 
            WHEN r.Status IN ('PENDING', 'RIDER_ASSIGNED') THEN 1
            WHEN r.Status IN ('APPROVED', 'RETURNED') THEN 2
            WHEN r.Status = 'REJECTED' THEN 3
            WHEN r.Status = 'COMPLETED' THEN 4
            ELSE 5
        END ASC,
        r.Created_At DESC
    LIMIT {$per_page} OFFSET {$offset}
";
$rtv_history = $conn->query($history_sql)->fetchAll(PDO::FETCH_ASSOC);

// Collect activity_details items for RTVs on current page
$rtv_items_map = [];
if (!empty($rtv_history)) {
    $rtv_ids = array_column($rtv_history, 'rtv_id');
    $in_ids = implode(',', array_map('intval', $rtv_ids));
    $det_rows = $conn->query("
        SELECT ad.rtv_ID, ad.Variant_ID, ad.Quantity, pv.SKU, p.Product_Name, p.Brand
        FROM activity_details ad
        JOIN product_variants pv ON ad.Variant_ID = pv.Variant_ID
        JOIN products p ON pv.Product_ID = p.Product_ID
        WHERE ad.rtv_ID IN ({$in_ids})
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($det_rows as $dr) {
        $rtv_items_map[$dr['rtv_ID']][] = $dr;
    }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>RTV - Return to Vendor | Kicks on the South</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="style.css?v=<?php echo filemtime('style.css'); ?>">
    <style>
        html,
        body.rtv-page {
            height: 100vh !important;
            max-height: 100vh !important;
            overflow: hidden !important;
            margin: 0 !important;
        }

        body.rtv-page .main-content {
            height: 100vh !important;
            max-height: 100vh !important;
            overflow: hidden !important;
            padding: 8px 18px !important;
            box-sizing: border-box !important;
            display: flex !important;
            flex-direction: column !important;
        }

        body.rtv-page .page-header {
            margin-bottom: 16px;
            padding-bottom: 2px;
        }

        body.rtv-page .stats-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 12px;
            margin-bottom: 16px;
        }



        .filter-tabs {
            display: flex;
            gap: 5px;
            margin: 2px 0 6px 0;
            flex-wrap: wrap;
        }

        .filter-tab {
            padding: 4px 12px;
            font-size: 11px;
            border-radius: 5px;
            background: var(--bg-card);
            border: 1px solid var(--border-color);
            color: var(--text-secondary);
            cursor: pointer;
            transition: all 0.2s ease;
        }

        .filter-tab:hover {
            color: var(--text-primary);
            border-color: rgba(255, 255, 255, 0.2);
        }

        .filter-tab.active {
            background: #c11b17;
            color: #fff;
            border-color: #c11b17;
            font-weight: 700;
        }

        .rtv-history-card {
            background: transparent !important;
            border: none !important;
            box-shadow: none !important;
            padding: 0 !important;
            margin-bottom: 0 !important;
            display: flex;
            flex: 1 1 auto;
            flex-direction: column;
            min-height: 0;
        }

        .rtv-history-table-wrap {
            flex: 1 1 0;
            min-height: 0;
            overflow-y: auto;
            overflow-x: hidden;
            max-height: none;
            background: transparent !important;
            border: none !important;
            box-shadow: none !important;
            -webkit-overflow-scrolling: touch;
            scrollbar-color: var(--um-scroll) transparent;
            padding-bottom: 8px;
        }

        .rtv-history-card > .pagination {
            flex: 0 0 auto;
            gap: 10px;
            margin: 0;
            padding: 12px 0 2px;
        }

        .rtv-history-card > .pagination .page-link {
            min-width: 56px;
            height: 36px;
        }

        @media (max-width: 768px), (max-height: 650px) {
            html,
            body.rtv-page {
                height: auto !important;
                max-height: none !important;
                min-height: 100%;
                overflow: auto !important;
            }

            body.rtv-page .main-content {
                height: auto !important;
                max-height: none !important;
                min-height: 100vh;
                overflow: visible !important;
            }

            body.rtv-page .rtv-history-card {
                flex: 0 0 auto;
            }

            body.rtv-page .rtv-history-table-wrap {
                flex: 0 0 auto;
                max-height: 55vh;
            }
        }

        .rtv-history-table-wrap::-webkit-scrollbar-thumb {
            background: var(--um-scroll);
        }

        .rtv-history-table-wrap::-webkit-scrollbar-thumb:hover {
            background: var(--um-scroll);
            filter: brightness(1.15);
        }

        .rtv-history-table-wrap table thead th {
            position: sticky;
            top: 0;
            z-index: 2;
            background: var(--bg-card);
        }

        .rtv-history-table-wrap table th {
            padding: 7px 6px;
            font-size: 10px;
        }

        .rtv-history-table-wrap table td {
            padding: 6px 6px;
            font-size: 11px;
        }

        /* table-layout:fixed with percentage columns guarantees the grid can
           never grow wider than its container, so overflow-x:hidden can never
           clip the right-hand Actions column. Content wraps instead. */
        .rtv-history-table-wrap table {
            width: 100%;
            max-width: 100%;
            min-width: 0;
            table-layout: fixed;
        }

        .rtv-history-table-wrap table th,
        .rtv-history-table-wrap table td {
            box-sizing: border-box;
            white-space: normal;
            overflow-wrap: anywhere;
            word-break: normal;
            hyphens: none;
            -webkit-hyphens: none;
            vertical-align: middle;
        }

        /* Column widths must total 100% under table-layout:fixed.
           Actions needs a real budget: the "Rider Required" badge plus a 26px
           button, and the labelled "Assign Rider" button, are both wider than
           7% at any normal container size. Because the wrapper clips overflow-x,
           a too-narrow Actions cell silently cuts those controls off, so the
           free width came out of the text-heavy columns instead. */
        .rtv-history-table-wrap table th:nth-child(1),
        .rtv-history-table-wrap table td:nth-child(1) {
            width: 6%;
        }

        .rtv-history-table-wrap table th:nth-child(2),
        .rtv-history-table-wrap table td:nth-child(2) {
            width: 9%;
        }

        .rtv-history-table-wrap table th:nth-child(3),
        .rtv-history-table-wrap table td:nth-child(3) {
            width: 15%;
        }

        .rtv-history-table-wrap table th:nth-child(4),
        .rtv-history-table-wrap table td:nth-child(4) {
            width: 10%;
        }

        .rtv-history-table-wrap table th:nth-child(5),
        .rtv-history-table-wrap table td:nth-child(5) {
            width: 4%;
        }

        .rtv-history-table-wrap table th:nth-child(6),
        .rtv-history-table-wrap table td:nth-child(6) {
            width: 8%;
        }

        .rtv-history-table-wrap table th:nth-child(7),
        .rtv-history-table-wrap table td:nth-child(7) {
            width: 13%;
        }

        .rtv-history-table-wrap table th:nth-child(8),
        .rtv-history-table-wrap table td:nth-child(8) {
            width: 10%;
        }

        .rtv-history-table-wrap table th:nth-child(9),
        .rtv-history-table-wrap table td:nth-child(9) {
            width: 11%;
        }

        .rtv-history-table-wrap table th:nth-child(10),
        .rtv-history-table-wrap table td:nth-child(10) {
            width: 14%;
        }

        /* Qty and the status word must never break mid-label. */
        .rtv-history-table-wrap table th.rtv-col-qty,
        .rtv-history-table-wrap table td.rtv-col-qty {
            white-space: nowrap;
            word-break: keep-all;
        }

        .rtv-history-table-wrap table th.rtv-status-col,
        .rtv-history-table-wrap table td.rtv-status-col {
            text-align: center;
        }

        /* Keep the action buttons inline with each other but let the group
           wrap onto a second line rather than forcing the table wider. The
           labelled "Assign Rider" button must not be squeezed either, so it
           keeps its intrinsic width and the cell centres it. */
        .rtv-history-table-wrap table td:nth-child(10) .action-btns {
            display: flex !important;
            flex-wrap: wrap !important;
            align-items: center;
            justify-content: center;
            gap: 4px;
            max-width: 100%;
        }

        .rtv-history-table-wrap table td:nth-child(10) .action-btns > * {
            flex: 0 1 auto;
            max-width: 100%;
            min-width: 0;
        }

        .rtv-history-table-wrap table td:nth-child(10) .action-btns .btn-po-action {
            max-width: 100%;
            white-space: normal;
        }

        /* Counter the global "responsive table" rules in style.css so browser
           zoom cannot crush every cell into one character per line. */
        @media screen and (max-width: 900px) {
            .rtv-history-table-wrap table,
            .rtv-history-table-wrap table.rtv-history-grid {
                table-layout: fixed !important;
                width: 100% !important;
                max-width: 100% !important;
                min-width: 0 !important;
            }

            .rtv-history-table-wrap table th,
            .rtv-history-table-wrap table td {
                white-space: normal !important;
                word-break: normal !important;
                overflow-wrap: anywhere !important;
                hyphens: none !important;
                -webkit-hyphens: none !important;
            }

            .rtv-history-table-wrap table th.rtv-col-qty,
            .rtv-history-table-wrap table td.rtv-col-qty {
                white-space: nowrap !important;
            }
        }

        .btn-po-complete {
            background-color: rgba(39, 174, 96, 0.15);
            color: #27ae60;
            border-color: rgba(39, 174, 96, 0.35);
        }

        .btn-po-complete:hover {
            background-color: #27ae60;
            color: #fff;
            box-shadow: 0 0 8px rgba(39, 174, 96, 0.45);
        }

        /* Modal chrome comes from the shared .um-* system in style.css so the
           RTV dialogs match purchase_orders.php in both light and dark mode. */

        /* The Create RTV dialog is sized to match the Request Purchase Order
           dialog in purchase_orders.php (max-width:700px; width:95%). */
        #createRtvModal .um-card {
            --um-width: 700px;
        }

        /* Create RTV modal — red scrollbar for theme consistency */
        #createRtvModal .um-body.um-scroll,
        #createRtvModal .um-row-list.um-scroll {
            scrollbar-color: var(--accent-primary) transparent;
            max-height: 60vh;
        }

        #createRtvModal .um-body.um-scroll::-webkit-scrollbar-thumb,
        #createRtvModal .um-row-list.um-scroll::-webkit-scrollbar-thumb {
            background: var(--accent-primary);
        }

        #createRtvModal .um-body.um-scroll::-webkit-scrollbar-thumb:hover,
        #createRtvModal .um-row-list.um-scroll::-webkit-scrollbar-thumb:hover {
            background: var(--accent-primary);
            filter: brightness(1.25);
        }

        .rtv-item-row {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 150px 100px 36px;
            gap: 9px;
            align-items: start;
            padding: 9px 11px;
            background: var(--um-surface-alt);
            border: 1px solid var(--um-border-soft);
            border-radius: 9px;
        }

        .rtv-item-row input,
        .rtv-item-row select,
        .rtv-item-row button {
            box-sizing: border-box;
        }

        .stock-badge {
            font-size: 11px;
            color: var(--um-text-soft);
            background: var(--um-surface-sunken);
            border: 1px solid var(--um-border-soft);
            padding: 5px 8px;
            border-radius: 4px;
            display: block;
            width: 100%;
            text-align: left;
            line-height: 1.5;
        }

        @media (max-width: 720px) {
            .rtv-item-row {
                grid-template-columns: 1fr 1fr;
            }
        }

        /* ── Action Buttons & Icons Visibility ──────────────────────── */
        .action-btns .btn-po-action,
        .rtv-history-table-wrap .action-btns button {
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
            width: 28px !important;
            height: 28px !important;
            padding: 0 !important;
            border-radius: 50% !important;
            background: #EEEEEE !important;
            border: 1.2px solid #d4d4d8 !important;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.08) !important;
            cursor: pointer;
            text-decoration: none;
            transition: all 0.2s ease;
        }

        .action-btns .btn-po-action i,
        .rtv-history-table-wrap .action-btns button i,
        .main-content .rtv-history-table-wrap .action-btns i {
            display: inline-block !important;
            font-size: 12px !important;
            line-height: 1 !important;
            opacity: 1 !important;
            visibility: visible !important;
        }

        .action-btns .btn-po-reject i { color: #b91c1c !important; }
        .action-btns .btn-po-approve i { color: #15803d !important; }
        .action-btns .btn-po-complete i { color: #15803d !important; }

        /* Dark Mode Action Buttons */
        [data-theme='dark'] .action-btns .btn-po-action,
        [data-theme='dark'] .rtv-history-table-wrap .action-btns button {
            background: #262626 !important;
            border: 1.2px solid #3f3f46 !important;
            color: #ffffff !important;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.4) !important;
        }
        [data-theme='dark'] .action-btns .btn-po-action:hover,
        [data-theme='dark'] .rtv-history-table-wrap .action-btns button:hover {
            background: #333333 !important;
            border-color: #52525b !important;
        }
        [data-theme='dark'] .action-btns .btn-po-reject i { color: #f87171 !important; }
        [data-theme='dark'] .action-btns .btn-po-approve i { color: #4ade80 !important; }
        [data-theme='dark'] .action-btns .btn-po-complete i { color: #4ade80 !important; }

        /* Assign / Edit Rider Pill Button */
        .action-btns .btn-rtv-rider,
        .rtv-history-table-wrap .action-btns .btn-rtv-rider {
            width: auto !important;
            min-width: 90px !important;
            height: 28px !important;
            padding: 0 12px !important;
            border-radius: 20px !important;
            font-size: 11px !important;
            font-weight: 600 !important;
            display: inline-flex !important;
            align-items: center !important;
            gap: 5px !important;
            border: none !important;
            cursor: pointer;
            box-shadow: 0 1px 3px rgba(0, 0, 0, 0.15) !important;
        }
        .action-btns .btn-rtv-rider i,
        .rtv-history-table-wrap .action-btns .btn-rtv-rider i {
            color: #fff !important;
            font-size: 11px !important;
            display: inline-block !important;
        }

        /* ── Modal Rounded Buttons & Inputs ──────────────────────── */
        .um-modal .um-btn,
        .um-modal .um-foot button,
        .um-modal .um-foot .btn,
        .um-modal .um-foot .um-btn,
        .um-modal button:not(.um-head__close),
        #createRtvModal .um-btn,
        #approveRtvModal .um-btn,
        #rejectRtvModal .um-btn,
        #completeRtvModal .um-btn,
        #assignRiderModal .um-btn,
        #rtvConfirmModal .um-btn,
        #rtvModalActions button {
            border-radius: 24px !important;
        }

        .um-modal .um-input,
        .um-modal .um-select,
        .um-modal textarea {
            border-radius: 20px !important;
        }
    </style>
</head>

<body class="rtv-page">
    <?php include 'includes/sidebar.php'; ?>

    <div class="main-content">
        <div class="page-header">
            <div class="header-left">
                <p class="date"><?php echo date('l, F j, Y'); ?></p>
            </div>
            <h1 class="page-title">Return to Vendor (RTV)</h1>
            <div class="header-right">
                <?php include 'includes/notif_bell.php'; ?>
                <div class="user-profile-section user-header-info">
                    <?php include 'includes/theme_toggle.php'; ?>
                    <div class="user-profile-details">
                        <span class="user-role <?php echo strtolower(str_replace(' ', '_', $Role)); ?>"><?php echo htmlspecialchars(str_replace('_', ' ', $Role)); ?></span>
                        <span class="user-name"><?php echo htmlspecialchars($Full_Name); ?></span>
                    </div>
                    <div class="user-avatar-circle <?php echo strtolower(str_replace(' ', '_', $Role)); ?>">
                        <i class="fas fa-user"></i>
                    </div>
                </div>
            </div>
        </div>

        <?php if ($success): ?>
            <div class="alert alert-success" style="margin-bottom:12px;"><?php echo htmlspecialchars($success); ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="alert alert-error" style="margin-bottom:12px;"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <!-- Stats Grid / Metrics Cards -->
        <h2 class="section-title"><i class="fas fa-undo-alt"></i> Return to Vendor Overview</h2>
        <div class="stats-grid">
            <div class="stat-box completed" onclick="window.location.href='?status=completed'" style="cursor:pointer;"
                title="Filter by Completed">
                <div class="number"><?php echo number_format($statCompleted); ?></div>
                <h3>Completed</h3>
            </div>
            <div class="stat-box approved" onclick="window.location.href='?status=approved'" style="cursor:pointer;"
                title="Filter by Approved">
                <div class="number"><?php echo number_format($statApproved); ?></div>
                <h3>Approved</h3>
            </div>
            <div class="stat-box pending" onclick="window.location.href='?status=pending'" style="cursor:pointer;"
                title="Filter by Pending">
                <div class="number"><?php echo number_format($statPending); ?></div>
                <h3>Pending</h3>
            </div>
            <div class="stat-box rejected" onclick="window.location.href='?status=rejected'" style="cursor:pointer;"
                title="Filter by Rejected">
                <div class="number"><?php echo number_format($statRejected); ?></div>
                <h3>Rejected</h3>
            </div>
        </div>

        <h2 class="section-title"><i class="fas fa-history"></i> Return Requests &amp; Records</h2>

        <!-- RTV Controls Toolbar (Matching User Management) -->
        <div class="user-toolbar">
            <form method="GET" action="rtv.php" class="user-filter-controls" style="margin: 0;">
                <?php if (!empty($search)): ?>
                    <input type="hidden" name="search" value="<?php echo htmlspecialchars($search); ?>">
                <?php endif; ?>
                <div class="user-filter-group">
                    <label for="filter-status">Status</label>
                    <select id="filter-status" name="status" onchange="this.form.submit()">
                        <option value="all" <?php echo $filter_status === 'all' ? 'selected' : ''; ?>>All Status</option>
                        <option value="pending" <?php echo $filter_status === 'pending' ? 'selected' : ''; ?>>Pending</option>
                        <option value="approved" <?php echo $filter_status === 'approved' ? 'selected' : ''; ?>>Approved</option>
                        <option value="rejected" <?php echo $filter_status === 'rejected' ? 'selected' : ''; ?>>Rejected</option>
                        <option value="completed" <?php echo $filter_status === 'completed' ? 'selected' : ''; ?>>Completed</option>
                    </select>
                </div>
            </form>
            <div class="user-toolbar-actions">
                <button type="button" class="btn btn-primary" onclick="openCreateRTVModal()">
                    <svg xmlns="http://www.w3.org/2000/svg" height="24px" viewBox="0 -960 960 960" width="24px" fill="currentColor"><path d="M440-440H200v-80h240v-240h80v240h240v80H520v240h-80v-240Z"/></svg> Create RTV
                </button>
            </div>
        </div>

        <div class="rtv-history-card" style="background: transparent !important; border: none !important; box-shadow: none !important; padding: 0 !important;">
            <div class="rtv-history-table-wrap" style="background: transparent !important; border: none !important; box-shadow: none !important;">
                <table class="rtv-history-grid" style="width:100%; max-width:100%; border-collapse:collapse; table-layout:fixed; border:none !important; background:transparent !important;">
                    <thead>
                        <tr style="text-align:left; border-bottom:1px solid #444;">
                            <th style="padding:7px 6px; font-size:10px; text-transform:uppercase;">
                                RTV #</th>
                            <th style="padding:7px 6px; font-size:10px; text-transform:uppercase;">
                                Reference</th>
                            <th class="rtv-col-sku" style="padding:7px 6px; font-size:10px; text-transform:uppercase;">SKU / Product</th>
                            <th class="rtv-col-supplier" style="padding:7px 6px; font-size:10px; text-transform:uppercase;">Supplier</th>
                            <th class="rtv-col-qty" style="padding:7px 6px; font-size:10px; text-transform:uppercase; text-align:center;">
                                Qty</th>
                            <th style="padding:7px 6px; font-size:10px; text-transform:uppercase;">
                                Rider</th>
                            <th class="rtv-col-reason" style="padding:7px 6px; font-size:10px; text-transform:uppercase;">Reason</th>
                            <th style="padding:7px 6px; font-size:10px; text-transform:uppercase;">
                                Authorized By</th>
                            <th class="rtv-status-col" style="padding:7px 8px; font-size:10px; text-transform:uppercase; text-align:center;">
                                Status</th>
                            <th style="padding:7px 6px; font-size:10px; text-transform:uppercase; text-align:center;">
                                Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($rtv_history)): ?>
                            <tr>
                                <td colspan="10" style="text-align:center; padding:40px; color:var(--text-secondary);">
                                    <i class="fas fa-box-open"
                                        style="font-size:2.5rem; opacity:0.3; margin-bottom:10px; display:block;"></i>
                                    No RTV records found. Click "Create RTV" to create a new return.
                                </td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($rtv_history as $h): ?>
                                <?php $items_for_row = $rtv_items_map[$h['rtv_id']] ?? []; ?>
                                <tr
                                    style="border-bottom:1px solid #333; <?php echo $h['Status'] == 'PENDING' ? 'background:rgba(243,156,18,0.05);' : ''; ?>">
                                    <td style="padding:6px 6px; font-size:11px;">
                                        <strong>RTV-<?php echo str_pad($h['rtv_id'], 4, '0', STR_PAD_LEFT); ?></strong>
                                    </td>
                                    <td style="padding:6px 6px; font-size:11px;">
                                        <?php 
                                        $actNum = $h['Activity_Number'] ?? '';
                                        if (empty($actNum) && preg_match('/from Damage Activity Number\s+([A-Za-z0-9\-_]+)/i', $h['Reason'] ?? '', $mAct)) {
                                            $actNum = $mAct[1];
                                        }
                                        ?>
                                        <?php if (!empty($h['PO_Number'])): ?>
                                            <small style="font-size:10px;"><?php echo htmlspecialchars($h['PO_Number']); ?></small>
                                        <?php elseif (!empty($h['Sale_Number'])): ?>
                                            <small style="font-size:10px;">Sale:
                                                <?php echo htmlspecialchars($h['Sale_Number']); ?></small>
                                        <?php elseif (!empty($actNum)): ?>
                                            <small style="font-size:10px;"><?php echo htmlspecialchars($actNum); ?></small>
                                        <?php else: ?>
                                            <small style="font-size:10px; color:var(--text-secondary);">-</small>
                                        <?php endif; ?>
                                    </td>
                                    <td class="rtv-col-sku" style="padding:6px 6px; line-height:1.3;">
                                        <?php if (!empty($items_for_row)): ?>
                                            <?php foreach ($items_for_row as $it): ?>
                                                <div style="margin-bottom:3px;">
                                                    <strong style="font-size:11px;"><?php echo htmlspecialchars($it['SKU']); ?></strong>
                                                    <?php if (count($items_for_row) > 1): ?>
                                                        <span
                                                            style="font-size:10px; color:var(--text-secondary); font-weight:600;">(x<?php echo -abs((int) $it['Quantity']); ?>)</span>
                                                    <?php endif; ?>
                                                    <br>
                                                    <small
                                                        style="font-size:10px; color:var(--text-secondary);"><?php echo htmlspecialchars(($it['Brand'] ? $it['Brand'] . ' ' : '') . $it['Product_Name']); ?></small>
                                                </div>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <strong
                                                style="font-size:11px;"><?php echo htmlspecialchars($h['Legacy_SKU'] ?? 'N/A'); ?></strong><br>
                                            <small
                                                style="font-size:10px; color:var(--text-secondary);"><?php echo htmlspecialchars($h['Legacy_Product_Name'] ?? 'Product'); ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td class="rtv-col-supplier" style="padding:6px 6px; font-size:11px;">
                                        <?php echo htmlspecialchars($h['Supplier_Name']); ?>
                                    </td>
                                    <td class="rtv-col-qty" style="padding:6px 6px; font-size:11px; text-align:center;">
                                        <strong><?php echo !empty($items_for_row) ? -abs(array_sum(array_column($items_for_row, 'Quantity'))) : -abs((int) $h['Quantity']); ?></strong>
                                    </td>
                                     <td style="padding:6px 6px; font-size:11px; line-height:1.3;">
                                         <?php if (!empty(trim((string) ($h['Rider_Name'] ?? '')))): ?>
                                             <strong style="font-size:11px; color:var(--text-primary);"><?php echo htmlspecialchars($h['Rider_Name']); ?></strong>
                                             <?php if (!empty($h['Rider_Contact'])): ?>
                                                 <br><small style="font-size:10px; color:var(--text-secondary);"><i class="fas fa-phone-alt" style="font-size:9px; margin-right:3px; color:#10b981;"></i><?php echo htmlspecialchars($h['Rider_Contact']); ?></small>
                                             <?php endif; ?>
                                             <?php if (!empty($h['Rider_Vehicle'])): ?>
                                                 <br><small style="font-size:10px; color:var(--text-secondary);"><i class="fas fa-motorcycle" style="font-size:9px; margin-right:3px; color:#f59e0b;"></i><?php echo htmlspecialchars($h['Rider_Vehicle']); ?></small>
                                             <?php endif; ?>
                                         <?php else: ?>
                                             <span style="color:var(--text-secondary);">-</span>
                                         <?php endif; ?>
                                     </td>
                                     <td class="rtv-col-reason" style="padding:6px 6px; font-size:11px;">
                                         <?php 
                                         $rawReason = $h['Reason'] ?? '';
                                         if (stripos($rawReason, 'Customer Return') !== false) {
                                             $cleanedReason = $rawReason;
                                         } elseif (stripos($rawReason, '[Supplier Defect]') !== false || stripos($rawReason, '[Store Damage]') !== false || stripos($rawReason, '[DAMAGED PRODUCT]') !== false) {
                                             $tag = stripos($rawReason, '[Supplier Defect]') !== false ? '[Supplier Defect]' : (stripos($rawReason, '[Store Damage]') !== false ? '[Store Damage]' : '[Supplier Defect]');
                                             $actInReason = '';
                                             if (preg_match('/from Damage Activity Number\s+([A-Za-z0-9\-_]+)/i', $rawReason, $mActR)) {
                                                 $actInReason = $mActR[1];
                                             } elseif (!empty($h['Activity_Number'])) {
                                                 $actInReason = $h['Activity_Number'];
                                             }
                                             $noteBody = preg_replace('/from Damage Activity Number\s+[A-Za-z0-9\-_]+/i', '', $rawReason);
                                             $noteBody = preg_replace('/\[(Supplier Defect|Store Damage|DAMAGED PRODUCT)\]/i', '', $noteBody);
                                             $noteBody = preg_replace('/Damaged Product/i', '', $noteBody);
                                             $noteBody = preg_replace('/Note:\s*/i', '', $noteBody);
                                             $noteBody = trim($noteBody, " \t\n\r.");
                                             $cleanedReason = $tag . ' Damaged Product' . ($noteBody !== '' ? ' Note: ' . $noteBody : '') . ($actInReason !== '' ? ' from Damage Activity Number ' . $actInReason : '');
                                         } else {
                                             $cleanedReason = $rawReason;
                                         }
                                         ?>
                                          <?php /* Full reason is rendered, not clamped: the
                                          2-line -webkit-line-clamp truncated long notes
                                          mid-sentence. The cell already wraps, so the
                                          complete text is readable without a hover. */ ?>
                                          <div style="line-height:1.35; overflow-wrap:anywhere;" title="<?php echo htmlspecialchars($cleanedReason ?: '-', ENT_QUOTES); ?>">
                                              <small style="font-size:10px; color:var(--text-secondary);"><?php echo htmlspecialchars($cleanedReason ?: '-'); ?></small>
                                          </div>
                                     </td>
                                    <td style="padding:6px 6px; font-size:11px; line-height:1.2;">
                                        <span><?php echo htmlspecialchars($h['Authorized_by'] ?: '-'); ?></span><br>
                                         <small style="font-size:10px; color:var(--text-secondary);">Req by:
                                             <?php echo htmlspecialchars($h['Processor'] ?: '-'); ?></small>
                                     </td>
                                      <td class="rtv-status-col" style="padding:6px 8px; text-align:center;">
                                         <?php
                                         $status = $h['Status'] ?? '';
                                         if ($status === 'COMPLETED'): ?>
                                             <span style="font-size:11px;color:#27ae60;display:inline-block;font-weight:700;">
                                                 <i class="" style="margin-right:3px;"></i>COMPLETED
                                             </span>
                                         <?php elseif ($status === 'APPROVED' || $status === 'RETURNED'): ?>
                                             <span style="font-size:11px;color:#3498db;display:inline-block;font-weight:700;">
                                                 <i class="" style="margin-right:3px;"></i>APPROVED
                                             </span>
                                         <?php elseif ($status === 'REJECTED'): ?>
                                             <span style="font-size:11px;color:#e74c3c;display:inline-block;font-weight:700;">
                                                 <i class="" style="margin-right:3px;"></i>REJECTED
                                             </span>
                                         <?php elseif ($status === 'RIDER_ASSIGNED'): ?>
                                             <span style="font-size:11px;color:#2980b9;display:inline-block;font-weight:700;">
                                                 <i class="fas fa-motorcycle" style="margin-right:3px;"></i>RIDER ASSIGNED
                                             </span>
                                         <?php elseif ($status === 'PENDING'): ?>
                                             <span style="font-size:11px;color:#f39c12;display:inline-block;font-weight:700;">
                                                 <i class="" style="margin-right:3px;"></i>PENDING
                                             </span>
                                         <?php else: ?>
                                             <span style="font-size:11px;color:#95a5a6;display:inline-block;font-weight:700;">
                                                 <?php echo htmlspecialchars($status ?: 'PENDING'); ?>
                                             </span>
                                         <?php endif; ?>
                                     </td>
                                      <td style="padding:6px 6px; text-align:center;">
                                          <?php 
                                          $is_customer_return = !empty($h['Sale_ID']);
                                         $has_rider = !empty(trim((string) ($h['Rider_Name'] ?? '')));
                                         $is_pending_flow = ($status === 'PENDING' || $status === 'RIDER_ASSIGNED');
                                         $return_label = $is_customer_return ? 'Customer Return' : 'Inventory Defect';
                                         ?>
                                         <?php if ($is_pending_flow): ?>
                                             <?php if ($Role === 'ADMIN'): ?>
                                                 <?php if (!$has_rider && $status !== 'RIDER_ASSIGNED'): ?>
                                                      <div class="action-btns"
                                                          style="display:inline-flex; gap:6px; align-items:center; justify-content:center;">
                                                          <span style="font-size:10px;padding:4px 8px;background:rgba(230,126,34,0.15);color:#d35400;border-radius:4px;display:inline-block;font-weight:600;" title="Inventory staff must assign rider before admin approval">
                                                              <i class="fas fa-clock" style="margin-right:3px;"></i>Rider Required
                                                          </span>
                                                         <button type="button" class="btn-po-action btn-po-reject" data-tooltip="Reject"
                                                             data-rtv-id="<?php echo (int) $h['rtv_id']; ?>"
                                                             data-supplier="<?php echo htmlspecialchars($h['Supplier_Name'] ?? '', ENT_QUOTES); ?>"
                                                             onclick="openRejectModal(this)">
                                                             <i class="fas fa-times"></i>
                                                         </button>
                                                     </div>
                                                 <?php else: ?>
                                                     <div class="action-btns"
                                                         style="display:inline-flex; gap:6px; align-items:center; justify-content:center;">
                                                         <?php
                                                         $modal_items = !empty($items_for_row)
                                                             ? array_values($items_for_row)
                                                             : ((!empty($h['Legacy_SKU'])) ? [
                                                                 [
                                                                     'SKU' => $h['Legacy_SKU'],
                                                                     'Product_Name' => $h['Legacy_Product_Name'] ?? '',
                                                                     'Brand' => '',
                                                                     'Quantity' => (int) $h['Quantity'],
                                                                 ]
                                                             ] : []);
                                                         $modal_total_qty = !empty($items_for_row)
                                                             ? array_sum(array_column($items_for_row, 'Quantity'))
                                                             : (int) $h['Quantity'];
                                                         ?>
                                                         <button type="button" class="btn-po-action btn-po-approve" data-tooltip="Approve"
                                                             data-rtv-id="<?php echo $h['rtv_id']; ?>"
                                                             data-supplier="<?php echo htmlspecialchars($h['Supplier_Name'], ENT_QUOTES); ?>"
                                                             data-reason="<?php echo htmlspecialchars($cleanedReason, ENT_QUOTES); ?>"
                                                             data-items="<?php echo htmlspecialchars(json_encode($modal_items), ENT_QUOTES); ?>"
                                                             data-total-qty="<?php echo $modal_total_qty; ?>"
                                                             onclick="openApproveModal(this)">
                                                             <i class="fas fa-check"></i>
                                                         </button>
                                                         <button type="button" class="btn-po-action btn-po-reject" data-tooltip="Reject"
                                                             data-rtv-id="<?php echo (int) $h['rtv_id']; ?>"
                                                             data-supplier="<?php echo htmlspecialchars($h['Supplier_Name'] ?? '', ENT_QUOTES); ?>"
                                                             onclick="openRejectModal(this)">
                                                             <i class="fas fa-times"></i>
                                                         </button>
                                                     </div>
                                                 <?php endif; ?>
                                             <?php elseif ($Role === 'INVENTORY_STAFF'): ?>
                                                      <div class="action-btns"
                                                          style="display:inline-flex; gap:6px; align-items:center; justify-content:center;">
                                                      <button type="button" class="btn-rtv-rider" style="background:<?php echo $has_rider ? '#27ae60' : '#2980b9'; ?>; color:#fff;"
                                                         data-tooltip="<?php echo $has_rider ? 'Edit Rider Info' : 'Assign Delivery Rider'; ?>"
                                                         onclick="openAssignRiderModal(<?php echo $h['rtv_id']; ?>, '<?php echo htmlspecialchars(addslashes($h['Rider_Name'] ?? ''), ENT_QUOTES); ?>', '<?php echo htmlspecialchars(addslashes($h['Rider_Contact'] ?? ''), ENT_QUOTES); ?>', '<?php echo htmlspecialchars(addslashes($h['Rider_Vehicle'] ?? ''), ENT_QUOTES); ?>', '<?php echo $return_label; ?>')">
                                                         <i class="fas fa-motorcycle"></i> <?php echo $has_rider ? 'Edit Rider' : 'Assign Rider'; ?>
                                                     </button>
                                                 </div>
                                             <?php else: ?>
                                                 <span style="color:var(--text-secondary); font-size:11px;">Awaiting Rider / Admin</span>
                                             <?php endif; ?>
                                         <?php elseif (($status === 'APPROVED' || $status === 'RETURNED') && in_array($Role, ['ADMIN', 'INVENTORY_STAFF'], true)): ?>
                                            <div class="action-btns"
                                                style="display:inline-flex; gap:6px; align-items:center; justify-content:center;">
                                                <button type="button" class="btn-po-action btn-po-complete"
                                                    data-tooltip="Mark Complete"
                                                    data-rtv-id="<?php echo (int) $h['rtv_id']; ?>"
                                                    data-supplier="<?php echo htmlspecialchars($h['Supplier_Name'] ?? '', ENT_QUOTES); ?>"
                                                    onclick="openCompleteModal(this)">
                                                    <i class="fas fa-check-double"></i>
                                                </button>
                                            </div>
                                        <?php else: ?>
                                            <span style="color:var(--text-secondary); font-size:12px;">-</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($total_pages > 1): ?>
                <?php
                // Build the query explicitly rather than forwarding $_GET: rtv.php
                // also reads success/error, so echoing those into every page link
                // would replay the banner on each page change.
                $status_query = ($filter_status !== 'all') ? '&status=' . urlencode($filter_status) : '';
                ?>
                <div class="pagination rtv-pagination" aria-label="RTV history pagination">
                    <?php if ($page > 1): ?>
                        <a href="?page=<?php echo $page - 1; ?><?php echo $status_query; ?>" class="page-link"
                            title="Previous page" aria-label="Previous page">
                            <i class="fas fa-chevron-left"></i>
                        </a>
                    <?php endif; ?>

                    <span class="page-info">Page <?php echo $page; ?> of <?php echo $total_pages; ?></span>

                    <?php if ($page < $total_pages): ?>
                        <a href="?page=<?php echo $page + 1; ?><?php echo $status_query; ?>" class="page-link"
                            title="Next page" aria-label="Next page">
                            <i class="fas fa-chevron-right"></i>
                        </a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Create RTV Modal -->
    <div id="createRtvModal" class="um-modal" style="display:none;"
        onclick="if(event.target===this) closeCreateRTVModal()">
        <div class="um-card um-card--lg">
            <div class="um-head">
                <div class="um-head__lead">
                    <span class="um-head__icon"><i class="fas fa-undo-alt"></i></span>
                    <div class="um-head__text">
                        <h3 class="um-head__title">Create Return to Vendor (RTV)</h3>
                        <p class="um-head__sub">One supplier per RTV transaction &middot; one row per variant</p>
                    </div>
                </div>
                <button type="button" class="um-head__close" onclick="closeCreateRTVModal()"
                    aria-label="Close">&times;</button>
            </div>

<form action="rtv.php" method="POST" id="rtvCreateForm" onsubmit="return validateRTVBatchForm(event)"
                class="um-body um-scroll" style="padding-right: 14px;">
            <input type="hidden" name="action" value="rtv_submit">

            <!-- 1. Supplier / Seller Selection -->
            <div class="um-field" style="margin-bottom: 14px;">
                <label class="um-label" for="modal_supplier_id"
                    style="display:flex; justify-content:space-between; align-items:baseline; margin-bottom:6px;">
                    <span>Select Supplier / Seller <span class="um-label__req">*</span></span>
                    <span class="um-label__opt">One supplier per RTV transaction</span>
                </label>
                <select name="supplier_id" id="modal_supplier_id" class="um-select" required
                    onchange="onModalSupplierChange(true)">
                    <option value="">-- Select Supplier --</option>
                    <?php foreach ($suppliers as $s): ?>
                        <option value="<?php echo $s['Supplier_ID']; ?>"
                            data-email="<?php echo htmlspecialchars($s['Email'] ?? ''); ?>"
                            data-name="<?php echo htmlspecialchars($s['Supplier_Name']); ?>">
                            <?php echo htmlspecialchars($s['Supplier_Name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <div id="modal_supplier_badge" class="um-banner um-banner--info" style="display:none; margin-top:6px;"></div>
            </div>

            <!-- 2. Multiple Variants Section -->
            <div class="um-field" style="margin-bottom: 14px;">
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
                    <label class="um-label" style="margin:0;">Variants to Return <span class="um-label__req">*</span>
                    </label>
                    <button type="button" class="um-btn um-btn--secondary um-btn--sm" onclick="addRTVItemRow()">
                        <i class="fas fa-plus"></i> Add Another Variant
                    </button>
                </div>

                <div
                    style="display:grid; grid-template-columns: minmax(0, 1fr) 150px 100px 36px; gap:9px; font-size:0.63rem; font-weight:700; color:var(--um-text-soft); text-transform:uppercase; letter-spacing:0.05em; padding:0 11px 4px;">
                    <span>Variant (SKU)</span>
                    <span style="text-align:center;">In Stock</span>
                    <span style="text-align:center;">Return Qty</span>
                    <span></span>
                </div>

                <div id="rtvItemsContainer" class="um-row-list um-scroll" style="max-height: 180px;">
                </div>
            </div>

            <!-- 3. Reason & Rider Information (grouped) -->
            <div style="margin-bottom: 14px;">
                <div class="um-field" style="margin-bottom: 10px;">
                    <label class="um-label" for="modal_rtv_reason">Reason / Notes <span class="um-label__req">*</span>
                    </label>
                    <input type="text" name="reason" id="modal_rtv_reason" class="um-input" required
                        placeholder="e.g. Defective, Factory damage, Wrong item">
                </div>

                <!-- Rider Information Group -->
                <div style="background: var(--um-surface-alt); border: 1px solid var(--um-border-soft); border-radius: 8px; padding: 12px 14px;">
                    <div style="display:flex; justify-content:space-between; align-items:baseline; margin-bottom:10px;">
                        <h4 style="margin:0; font-size:0.85rem; font-weight:600; color:var(--um-text);">
                            <i class="fas fa-motorcycle" style="margin-right:6px;"></i> Rider Information
                            <span class="um-label__opt">(Optional)</span>
                        </h4>
                    </div>
                    <small class="um-hint" style="display:block; margin-bottom:10px; color:var(--um-text-soft);">
                        All 3 fields become required if any is filled. Leave all blank to create RTV without a rider.
                    </small>

                    <div class="um-grid" style="gap: 12px;">
                        <div class="um-field" style="margin:0;">
                            <label class="um-label" id="rtv_create_rider_label" for="modal_rtv_rider">Rider / Courier Name</label>
                            <input type="text" name="rider_name" id="modal_rtv_rider" class="um-input"
                                placeholder="e.g. Juan Dela Cruz / Lalamove / Grab"
                                oninput="syncRiderFieldsRequirement()" onblur="syncRiderFieldsRequirement()">
                        </div>
                        <div class="um-field" style="margin:0;">
                            <label class="um-label" id="rtv_create_contact_label" for="modal_rtv_rider_contact">Contact Number</label>
                            <input type="text" name="rider_contact" id="modal_rtv_rider_contact" class="um-input"
                                inputmode="numeric" pattern="639[0-9]{9}" maxlength="12" autocomplete="off"
                                oninput="onRiderContactLiveInput(this)"
                                onblur="validateRiderContactField(this)"
                                placeholder="639123456789">
                            <small class="um-hint" id="rtv_create_contact_hint">Must start with 639 and be exactly 12 digits (numbers only).</small>
                        </div>
                        <div class="um-field" style="margin:0;">
                            <label class="um-label" id="rtv_create_vehicle_label" for="modal_rtv_rider_vehicle">Vehicle Info / Plate No.</label>
                            <input type="text" name="rider_vehicle" id="modal_rtv_rider_vehicle" class="um-input"
                                oninput="syncRiderFieldsRequirement()" onblur="syncRiderFieldsRequirement()"
                                placeholder="e.g. Honda Click (ABC-123) / Lalamove Motorcycle">
                        </div>
                    </div>
                </div>
            </div>

            <!-- 4. Password Confirmation -->
            <div class="um-field" style="border-top:1px solid var(--um-border); padding-top:10px; margin-top:4px;">
                <label class="um-label" for="rtv_auth_password">Confirm with Password <span class="um-label__req">*</span>
                </label>
                <input type="password" name="auth_password" id="rtv_auth_password" class="um-input" required
                    autocomplete="current-password" placeholder="Enter your password to confirm"
                    oninput="onRTVAuthPasswordInput()" onblur="verifyRTVAuthPassword()">
                <small class="um-hint" id="rtv_auth_password_status">Your password is verified as you type. The
                    Process RTV button unlocks once it is correct.</small>
                <small class="um-hint um-hint--error" id="rtv_auth_password_error" style="display:none;"></small>
                <small class="um-hint" style="margin-top:6px; display:block;">
                    <i class="fas fa-lock" style="margin-right:4px;"></i>Your password authorises this RTV. It is checked on the server and is never saved.
                </small>
            </div>
            </form>

            <!-- Footer Actions -->
            <div class="um-foot">
                <button type="button" class="um-btn um-btn--secondary" onclick="closeCreateRTVModal()" style="border-radius: 24px; padding: 0 18px; height: 36px;">Cancel</button>
                <button type="submit" form="rtvCreateForm" id="rtvProcessBtn" class="um-btn um-btn--primary" disabled
                    aria-disabled="true" style="border-radius: 24px; padding: 0 22px; height: 36px; font-weight: 700;">
                    <i class="fas fa-check"></i> <span id="rtvProcessBtnLabel">Process RTV</span>
                </button>
            </div>
        </div>
    </div>

    <!-- Confirm / Error Dialog Modal -->
    <div id="rtvConfirmModal" class="um-modal" style="display:none;">
        <div class="um-card um-card--sm">
            <div class="um-body">
                <div style="display:flex; gap:13px; align-items:flex-start;">
                    <div id="rtvModalIcon" class="um-dialog-icon"></div>
                    <div style="min-width:0; flex:1 1 auto;">
                        <h3 id="rtvModalTitle" class="um-head__title" style="margin-bottom:7px;"></h3>
                        <div id="rtvModalBody" class="um-dialog-body um-scroll"
                            style="max-height:220px; overflow-y:auto;"></div>
                    </div>
                </div>
            </div>
            <div id="rtvModalActions" class="um-foot"></div>
        </div>
    </div>

    <!-- Approve RTV Modal -->
    <div id="approveRtvModal" class="um-modal" style="display:none;">
        <div class="um-card um-card--md">
            <div class="um-head">
                <div class="um-head__lead">
                    <span class="um-head__icon um-head__icon--success"><i class="fas fa-check-circle"></i></span>
                    <div class="um-head__text">
                        <h3 class="um-head__title">Approve RTV</h3>
                        <p class="um-head__sub" id="approveModalSubtitle"></p>
                    </div>
                </div>
                <button type="button" class="um-head__close" onclick="closeApproveModal()"
                    aria-label="Close">&times;</button>
            </div>

            <div class="um-body um-scroll">
                <!-- RTV Summary -->
                <div class="um-section">
                    <div class="um-section__title">Return Summary</div>
                    <div id="approveModalItems" class="um-row-list um-scroll"
                        style="max-height:130px; margin-bottom:9px;"></div>
                    <div class="um-kv">
                        <span class="um-kv__k">Reason</span>
                        <span class="um-kv__v" id="approveModalReason"></span>
                        <span class="um-kv__k">Total Qty</span>
                        <span class="um-kv__v" id="approveModalTotalQty"></span>
                    </div>
                </div>

                <!-- Inline Error Alert inside Modal -->
                <div id="approveModalError" class="um-banner um-banner--error" style="display:none; margin-top:12px;">
                    <i class="fas fa-exclamation-circle"></i>
                    <span id="approveModalErrorText"></span>
                </div>

                <form id="approveRtvForm" method="POST" onsubmit="handleApproveSubmit(event)">
                    <input type="hidden" name="action" value="approve_rtv">
                    <input type="hidden" name="rtv_id" id="approveRtvId" value="">
                    <input type="hidden" name="ajax" value="1">

                    <!-- Admin Password -->
                    <div class="um-field">
                        <label class="um-label" for="approveAdminPassword">
                            <i class="fas fa-lock" style="margin-right:5px;"></i> Confirm Your Password
                            <span class="um-label__req">*</span>
                        </label>
                        <input type="password" name="admin_password" id="approveAdminPassword" class="um-input" required
                            autocomplete="current-password" placeholder="Enter your admin password">
                    </div>

                    <p class="um-note">
                        <i class="fas fa-envelope"></i>
                        <span>Approving will send a notification email to the supplier.</span>
                    </p>
                </form>
            </div>

            <div class="um-foot">
                <button type="button" class="um-btn um-btn--secondary" onclick="closeApproveModal()">Cancel</button>
                <button type="submit" id="approveSubmitBtn" form="approveRtvForm" class="um-btn um-btn--success">
                    <i class="fas fa-check"></i> Confirm Approve
                </button>
            </div>
        </div>
    </div>

    <!-- Reject RTV Modal -->
    <div id="rejectRtvModal" class="um-modal" style="display:none;">
        <div class="um-card um-card--sm">
            <div class="um-head">
                <div class="um-head__lead">
                    <span class="um-head__icon um-head__icon--danger"><i class="fas fa-times-circle"></i></span>
                    <div class="um-head__text">
                        <h3 class="um-head__title">Reject RTV</h3>
                        <p class="um-head__sub" id="rejectModalSubtitle"></p>
                    </div>
                </div>
                <button type="button" class="um-head__close" onclick="closeRejectModal()" aria-label="Close">&times;</button>
            </div>

            <div class="um-body um-scroll">
                <!-- Warning -->
                <div class="um-banner um-banner--error" style="display:flex; align-items:center; gap:8px;">
                    <i class="fas fa-undo"></i>
                    <span>Rejecting will <strong>restore the deducted stock</strong> back to inventory.</span>
                </div>

                <!-- Inline Error Alert -->
                <div id="rejectModalError" class="um-banner um-banner--error" style="display:none;">
                    <i class="fas fa-exclamation-circle"></i>
                    <span id="rejectModalErrorText"></span>
                </div>

                <form id="rejectRtvForm" onsubmit="handleRejectSubmit(event)">
                    <input type="hidden" name="action" value="reject_rtv">
                    <input type="hidden" name="rtv_id" id="rejectRtvId" value="">
                    <input type="hidden" name="ajax" value="1">

                    <!-- Admin Password -->
                    <div class="um-field">
                        <label class="um-label" for="rejectAdminPassword">
                            <i class="fas fa-lock" style="margin-right:5px;"></i> Confirm Your Password
                            <span class="um-label__req">*</span>
                        </label>
                        <input type="password" name="admin_password" id="rejectAdminPassword" class="um-input" required
                            autocomplete="current-password" placeholder="Enter your password">
                    </div>
                </form>
            </div>

            <div class="um-foot">
                <button type="button" class="um-btn um-btn--secondary" onclick="closeRejectModal()">Cancel</button>
                <button type="submit" id="rejectSubmitBtn" form="rejectRtvForm" class="um-btn um-btn--danger">
                    <i class="fas fa-times"></i> Confirm Reject
                </button>
            </div>
        </div>
    </div>

    <!-- Complete RTV Modal -->
    <div id="completeRtvModal" class="um-modal" style="display:none;">
        <div class="um-card um-card--sm">
            <div class="um-head">
                <div class="um-head__lead">
                    <span class="um-head__icon um-head__icon--success"><i class="fas fa-check-double"></i></span>
                    <div class="um-head__text">
                        <h3 class="um-head__title">Mark RTV as Completed</h3>
                        <p class="um-head__sub" id="completeModalSubtitle"></p>
                    </div>
                </div>
                <button type="button" class="um-head__close" onclick="closeCompleteModal()"
                    aria-label="Close">&times;</button>
            </div>

            <div class="um-body um-scroll">
                <!-- Inline Error Alert -->
                <div id="completeModalError" class="um-banner um-banner--error" style="display:none;">
                    <i class="fas fa-exclamation-circle"></i>
                    <span id="completeModalErrorText"></span>
                </div>

                <form id="completeRtvForm" onsubmit="handleCompleteSubmit(event)">
                    <input type="hidden" name="action" value="complete_rtv">
                    <input type="hidden" name="rtv_id" id="completeRtvId" value="">
                    <input type="hidden" name="ajax" value="1">

                    <!-- Password -->
                    <div class="um-field">
                        <label class="um-label" for="completeAdminPassword">
                            <i class="fas fa-lock" style="margin-right:5px;"></i> Confirm Your Password
                            <span class="um-label__req">*</span>
                        </label>
                        <input type="password" name="admin_password" id="completeAdminPassword" class="um-input" required
                            autocomplete="current-password" placeholder="Enter your password">
                    </div>
                </form>
            </div>

            <div class="um-foot">
                <button type="button" class="um-btn um-btn--secondary" onclick="closeCompleteModal()">Cancel</button>
                <button type="submit" id="completeSubmitBtn" form="completeRtvForm" class="um-btn um-btn--success">
                    <i class="fas fa-check-double"></i> Confirm Complete
                </button>
            </div>
        </div>
    </div>

    <!-- Assign Rider Modal -->
    <div id="assignRiderModal" class="um-modal" style="display:none;">
        <div class="um-card um-card--sm">
            <div class="um-head">
                <div class="um-head__lead">
                    <span class="um-head__icon um-head__icon--info"><i class="fas fa-motorcycle"></i></span>
                    <div class="um-head__text">
                        <h3 id="assignRiderModalTitle" class="um-head__title">Assign Delivery Rider</h3>
                        <p id="assignRiderModalSub" class="um-head__sub">Assign a rider before forwarding to Admin for
                            approval.</p>
                    </div>
                </div>
                <button type="button" class="um-head__close" onclick="closeAssignRiderModal()"
                    aria-label="Close">&times;</button>
            </div>

            <form method="POST" action="rtv.php" class="um-body um-scroll" id="assignRiderForm"
                onsubmit="return validateAssignRiderForm(event)">
                <input type="hidden" name="action" value="assign_rider">
                <input type="hidden" name="rtv_id" id="assignRiderRtvId" value="">
                <input type="hidden" name="return_status" id="assignRiderReturnStatus"
                    value="<?php echo htmlspecialchars($filter_status, ENT_QUOTES); ?>">
                <input type="hidden" name="return_page" id="assignRiderReturnPage"
                    value="<?php echo (int) $page; ?>">

                <div class="um-field">
                    <label class="um-label" for="assignRiderName">Rider / Courier Name <span class="um-label__req">*</span>
                    </label>
                    <input type="text" name="rider_name" id="assignRiderName" class="um-input" required
                        oninput="validateAssignRiderLive()" onblur="validateAssignRiderLive()"
                        placeholder="e.g., Juan Dela Cruz / Lalamove / Grab">
                    <small class="um-hint" id="assignRiderNameHint">Required. Enter the rider or courier name.</small>
                </div>

                <div class="um-field">
                    <label class="um-label" for="assignRiderContact">Contact Number <span class="um-label__req">*</span>
                    </label>
                    <input type="text" name="rider_contact" id="assignRiderContact" class="um-input" required
                        inputmode="numeric" pattern="639[0-9]{9}" maxlength="12" autocomplete="off"
                        oninput="onAssignRiderContactInput(this)"
                        onblur="validateAssignRiderLive()"
                        placeholder="639123456789">
                    <small class="um-hint" id="assignRiderContactHint">Required. 12 digits, numbers only, must start with
                        639.</small>
                </div>

                <div class="um-field">
                    <label class="um-label" for="assignRiderVehicle">Vehicle Info / Plate No. <span class="um-label__req">*</span>
                    </label>
                    <input type="text" name="rider_vehicle" id="assignRiderVehicle" class="um-input" required
                        oninput="validateAssignRiderLive()" onblur="validateAssignRiderLive()"
                        placeholder="e.g., Honda Click (ABC-123) / Lalamove Motorcycle">
                    <small class="um-hint" id="assignRiderVehicleHint">Required. Enter the vehicle or plate number.</small>
                </div>
            </form>

            <div class="um-foot">
                <button type="button" class="um-btn um-btn--secondary" onclick="closeAssignRiderModal()">Cancel</button>
                <button type="submit" form="assignRiderForm" class="um-btn um-btn--primary"
                    id="assignRiderSubmitBtn" disabled aria-disabled="true">
                    <i class="fas fa-save"></i> Save Rider
                </button>
            </div>
        </div>
    </div>

    <script>
        let rowCounter = 0;
        const availableVariants = <?php echo json_encode($items); ?>;
        const allSuppliers = <?php echo json_encode($suppliers); ?>;

        function openAssignRiderModal(rtvId, currentRider, currentContact, currentVehicle, returnType) {
            document.getElementById('assignRiderRtvId').value = rtvId;
            document.getElementById('assignRiderName').value = currentRider || '';
            document.getElementById('assignRiderContact').value = currentContact || '';
            document.getElementById('assignRiderVehicle').value = currentVehicle || '';

            const titleEl = document.getElementById('assignRiderModalTitle');
            if (titleEl) {
                titleEl.textContent = returnType ? `Assign Rider (${returnType})` : 'Assign Delivery Rider';
            }

            const modal = document.getElementById('assignRiderModal');
            modal.style.display = 'flex';

            // Reflect the pre-filled values immediately: an already saved rider
            // must not leave the Save button locked.
            validateAssignRiderLive();

            setTimeout(() => {
                const inp = document.getElementById('assignRiderName');
                if (inp) inp.focus();
            }, 100);
        }

        function closeAssignRiderModal() {
            document.getElementById('assignRiderModal').style.display = 'none';
        }

        /* Paint an inline error under an Assign Rider field. */
        function setAssignRiderFieldError(input, hintId, message) {
            const hint = document.getElementById(hintId);
            if (!input) return;
            if (message) {
                input.classList.add('is-invalid');
                input.setCustomValidity(message);
                if (hint) {
                    hint.classList.add('um-hint--error');
                    hint.style.color = '';
                    hint.textContent = message;
                }
            } else {
                input.classList.remove('is-invalid');
                input.setCustomValidity('');
                if (hint) {
                    hint.classList.remove('um-hint--error');
                    hint.style.color = '';
                }
            }
        }

        /* Strip anything that is not a digit and hard-cap at 12 characters, so
           neither typing nor pasting can push the value past 12 digits. */
        function onAssignRiderContactInput(input) {
            if (!input) return;
            const digits = String(input.value || '').replace(/\D+/g, '').slice(0, 12);
            if (input.value !== digits) {
                input.value = digits;
            }
            validateAssignRiderLive();
        }

        /* Live validation for every Assign Rider field. All three are required,
           and "Save Rider" stays disabled until each one is filled correctly. */
        function validateAssignRiderLive() {
            const nameInput = document.getElementById('assignRiderName');
            const contactInput = document.getElementById('assignRiderContact');
            const vehicleInput = document.getElementById('assignRiderVehicle');
            const submitBtn = document.getElementById('assignRiderSubmitBtn');
            if (!nameInput || !contactInput || !vehicleInput) return false;

            const name = nameInput.value.trim();
            const contact = contactInput.value.trim();
            const vehicle = vehicleInput.value.trim();

            let nameOk = true;
            if (name === '') {
                setAssignRiderFieldError(nameInput, 'assignRiderNameHint', 'Rider / Courier Name is required.');
                nameOk = false;
            } else {
                setAssignRiderFieldError(nameInput, 'assignRiderNameHint', '');
            }

            let contactOk = true;
            if (contact === '') {
                setAssignRiderFieldError(contactInput, 'assignRiderContactHint', 'Contact Number is required.');
                contactOk = false;
            } else if (contact.length !== 12) {
                setAssignRiderFieldError(contactInput, 'assignRiderContactHint',
                    'Contact Number must be exactly 12 digits (' + contact.length + '/12).');
                contactOk = false;
            } else if (contact.slice(0, 3) !== '639') {
                setAssignRiderFieldError(contactInput, 'assignRiderContactHint',
                    'Contact Number must start with 639.');
                contactOk = false;
            } else {
                setAssignRiderFieldError(contactInput, 'assignRiderContactHint', '');
                contactOk = true;
            }

            let vehicleOk = true;
            if (vehicle === '') {
                setAssignRiderFieldError(vehicleInput, 'assignRiderVehicleHint', 'Vehicle Info / Plate No. is required.');
                vehicleOk = false;
            } else {
                setAssignRiderFieldError(vehicleInput, 'assignRiderVehicleHint', '');
            }

            const allValid = nameOk && contactOk && vehicleOk;
            if (submitBtn) {
                submitBtn.disabled = !allValid;
                submitBtn.setAttribute('aria-disabled', allValid ? 'false' : 'true');
            }
            return allValid;
        }

        function validateAssignRiderForm(e) {
            e.preventDefault();
            if (!validateAssignRiderLive()) {
                showRTVModal({
                    type: 'error',
                    title: 'Please complete the rider details',
                    message: 'Rider / Courier Name, a 12-digit Contact Number starting with 639, and Vehicle Info / Plate No. are all required.'
                });
                return false;
            }

            e.target.submit();
            return false;
        }

        function openCreateRTVModal() {
            const modal = document.getElementById('createRtvModal');
            if (!modal) {
                console.error('createRtvModal not found');
                return;
            }
            // Show first so a failure in the reset helpers can never leave the
            // button looking unresponsive.
            modal.style.display = 'flex';
            document.body.style.overflow = 'hidden';
            try {
                document.getElementById('rtvCreateForm').reset();
                document.getElementById('rtvItemsContainer').innerHTML = '';
                document.getElementById('modal_supplier_badge').style.display = 'none';
                rowCounter = 0;
                addRTVItemRow();
                syncRiderFieldsRequirement();
                clearRiderContactError(document.getElementById('modal_rtv_rider_contact'));
                if (typeof resetRTVAuthState === 'function') {
                    resetRTVAuthState();
                }
            } catch (err) {
                console.error('openCreateRTVModal init failed:', err);
            }
        }

        function closeCreateRTVModal() {
            const modal = document.getElementById('createRtvModal');
            if (modal) modal.style.display = 'none';
            document.body.style.overflow = 'auto';
        }

        // -- Rider contact: numbers only, 12 digits, must start with 639 --
        const RIDER_CONTACT_PATTERN = /^639[0-9]{9}$/;

        function riderContactHintFor(input) {
            if (input && input.id === 'assignRiderContact') {
                return document.getElementById('assignRiderContactHint');
            }
            return document.getElementById('rtv_create_contact_hint');
        }

        /* Live contact validation: strip non-digits, hard-cap at 12 digits, then
           immediately report progress/errors underneath the field as the user
           types. */
        function onRiderContactLiveInput(input) {
            if (!input) return;
            const digits = String(input.value || '').replace(/\D+/g, '').slice(0, 12);
            if (input.value !== digits) {
                input.value = digits;
            }

            // Typing here can be the very first rider field filled in, so the
            // shared requirement has to be re-evaluated before validating.
            syncRiderFieldsRequirement();
            validateRiderContactValue(input, !!input.required);
        }

        function clearRiderContactError(input) {
            if (!input) return;
            input.style.borderColor = '';
            input.classList.remove('is-invalid');
            input.setCustomValidity('');
            const hint = riderContactHintFor(input);
            if (hint) {
                hint.classList.remove('um-hint--error');
                hint.style.color = '';
                hint.textContent = 'Must start with 639 and be exactly 12 digits (numbers only).';
            }
        }

        function showRiderContactError(input, message) {
            if (!input) return false;
            input.style.borderColor = '';
            input.classList.add('is-invalid');
            input.setCustomValidity(message);
            const hint = riderContactHintFor(input);
            if (hint) {
                hint.classList.add('um-hint--error');
                hint.style.color = '';
                hint.textContent = message;
            }
            return false;
        }

        function validateRiderContactValue(input, required) {
            if (!input) return true;
            const value = String(input.value || '').trim();
            if (value === '') {
                clearRiderContactError(input);
                return required ? showRiderContactError(input, 'Contact number is required when a rider is assigned.') : true;
            }
            if (value.length !== 12) {
                return showRiderContactError(input, 'Contact number must be exactly 12 digits.');
            }
            if (value.slice(0, 3) !== '639') {
                return showRiderContactError(input, 'Contact number must start with 639.');
            }
            clearRiderContactError(input);
            return true;
        }

        function validateRiderContactField(input) {
            if (!input) return true;
            // The Assign Rider dialog requires the contact number unconditionally.
            if (input.id === 'assignRiderContact') {
                return validateRiderContactValue(input, true);
            }
            return validateRiderContactValue(input, !!input.required);
        }

        /* The Create RTV rider fields are optional as a group: as soon as any one
           of them is filled in, all three become required. Clearing all three
           makes them optional again. */
        function syncRiderFieldsRequirement() {
            const nameInput = document.getElementById('modal_rtv_rider');
            const contact = document.getElementById('modal_rtv_rider_contact');
            const vehicle = document.getElementById('modal_rtv_rider_vehicle');
            if (!nameInput || !contact || !vehicle) return;

            const anyFilled = nameInput.value.trim() !== ''
                || contact.value.trim() !== ''
                || vehicle.value.trim() !== '';

            nameInput.required = anyFilled;
            contact.required = anyFilled;
            vehicle.required = anyFilled;

            const req = '<span class="um-label__req">*</span>';
            const opt = '<span class="um-label__opt">(Optional)</span>';
            const nameLabel = document.getElementById('rtv_create_rider_label');
            const contactLabel = document.getElementById('rtv_create_contact_label');
            const vehicleLabel = document.getElementById('rtv_create_vehicle_label');
            if (nameLabel) nameLabel.innerHTML = 'Rider / Courier Name ' + (anyFilled ? req : opt);
            if (contactLabel) contactLabel.innerHTML = 'Contact Number ' + (anyFilled ? req : opt);
            if (vehicleLabel) vehicleLabel.innerHTML = 'Vehicle Info / Plate No. ' + (anyFilled ? req : opt);

            // Keep the field-level guidance in step with the current requirement,
            // without overwriting a message the user is already looking at.
            const nameHint = document.getElementById('rtv_create_rider_hint');
            if (nameHint && !nameHint.classList.contains('um-hint--error')) {
                nameHint.textContent = anyFilled
                    ? 'Required: the rider name, contact number and vehicle details must all be provided.'
                    : 'Leave blank to create the RTV without a rider - you can assign one later.';
            }
            const vehicleHint = document.getElementById('rtv_create_vehicle_hint');
            if (vehicleHint && !vehicleHint.classList.contains('um-hint--error')) {
                vehicleHint.textContent = anyFilled
                    ? 'Required: enter the vehicle or plate number.'
                    : 'Optional on its own. Required once any rider field is filled in.';
            }

            if (!anyFilled) {
                clearRiderContactError(contact);
            } else if (contact.value.trim() !== '') {
                validateRiderContactValue(contact, true);
            }
        }

        // -- Password gate for the Create RTV dialog --------------------
        // The password is verified against the server as the user types. The
        // "Process RTV" button stays disabled until the server confirms it, and
        // any failure is reported directly underneath the password field.
        const rtvAuthState = { ok: false, checked: '', inFlight: false };

        const RTV_AUTH_DEBOUNCE_MS = 450;

        function setRTVProcessEnabled(enabled) {
            const btn = document.getElementById('rtvProcessBtn');
            if (!btn) return;
            btn.disabled = !enabled;
            btn.setAttribute('aria-disabled', enabled ? 'false' : 'true');
        }

        function setRTVAuthMessage(message, state) {
            const hint = document.getElementById('rtv_auth_password_status');
            const error = document.getElementById('rtv_auth_password_error');
            const input = document.getElementById('rtv_auth_password');
            if (error) {
                if (message && state === 'error') {
                    error.textContent = message;
                    error.style.display = '';
                } else {
                    error.textContent = '';
                    error.style.display = 'none';
                }
            }
            if (hint) {
                if (state === 'error') {
                    hint.style.display = 'none';
                } else {
                    hint.style.display = '';
                    hint.textContent = message
                        || 'Your password is verified as you type. The Process RTV button unlocks once it is correct.';
                }
            }
            if (input) input.classList.toggle('is-invalid', state === 'error');
        }

        function verifyRTVAuthPassword() {
            const input = document.getElementById('rtv_auth_password');
            if (!input) return Promise.resolve(false);
            const password = input.value;

            if (password === '') {
                rtvAuthState.ok = false;
                rtvAuthState.checked = '';
                setRTVProcessEnabled(false);
                setRTVAuthMessage('Enter your password to confirm the RTV.', 'error');
                return Promise.resolve(false);
            }

            if (rtvAuthState.ok && rtvAuthState.checked === password) {
                return Promise.resolve(true);
            }

            rtvAuthState.inFlight = true;

            const body = new URLSearchParams();
            body.set('action', 'rtv_auth_check');
            body.set('password', password);

            return fetch('rtv.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                body: body.toString(),
                credentials: 'same-origin',
                cache: 'no-store'
            })
                .then((res) => res.json().catch(() => null))
                .then((data) => {
                    rtvAuthState.inFlight = false;

                    if (!data || typeof data.ok !== 'boolean') {
                        // Endpoint unreachable or malformed: fail open so the
                        // operator is never locked out. The server still
                        // re-checks the password on submit.
                        rtvAuthState.ok = true;
                        rtvAuthState.checked = password;
                        setRTVProcessEnabled(true);
                        setRTVAuthMessage('Password could not be verified in advance. It will be checked when you submit.', 'warn');
                        return true;
                    }

                    if (data.ok) {
                        rtvAuthState.ok = true;
                        rtvAuthState.checked = password;
                        setRTVProcessEnabled(true);
                        setRTVAuthMessage('Password confirmed. You can now process the RTV.', 'ok');
                        return true;
                    }

                    rtvAuthState.ok = false;
                    rtvAuthState.checked = '';
                    setRTVProcessEnabled(false);
                    setRTVAuthMessage(data.message || 'Incorrect password. Please check it and try again.', 'error');
                    return false;
                })
                .catch(() => {
                    rtvAuthState.inFlight = false;
                    rtvAuthState.ok = true;
                    rtvAuthState.checked = password;
                    setRTVProcessEnabled(true);
                    setRTVAuthMessage('Password could not be verified in advance. It will be checked when you submit.', 'warn');
                    return true;
                });
        }

        function onRTVAuthPasswordInput() {
            const input = document.getElementById('rtv_auth_password');
            if (!input) return;

            // Any edit invalidates the previous result immediately.
            rtvAuthState.ok = false;
            rtvAuthState.checked = '';
            setRTVProcessEnabled(false);

            if (input.value === '') {
                setRTVAuthMessage('Enter your password to confirm the RTV.', 'error');
                return;
            }

            setRTVAuthMessage('Checking password...', 'pending');

            clearTimeout(onRTVAuthPasswordInput._t);
            onRTVAuthPasswordInput._t = setTimeout(verifyRTVAuthPassword, RTV_AUTH_DEBOUNCE_MS);
        }

        function resetRTVAuthState() {
            clearTimeout(onRTVAuthPasswordInput._t);
            rtvAuthState.ok = false;
            rtvAuthState.checked = '';
            rtvAuthState.inFlight = false;
            setRTVProcessEnabled(false);
            setRTVAuthMessage('', 'idle');
        }

        // -- Approve Modal ------------------------------------------
        function openApproveModal(btn) {
            const rtvId = btn.dataset.rtvId;
            const supplier = btn.dataset.supplier;
            const reason = btn.dataset.reason;
            const totalQty = btn.dataset.totalQty;
            let items = [];
            try { items = JSON.parse(btn.dataset.items || '[]'); } catch (e) { }

            document.getElementById('approveRtvId').value = rtvId;
            document.getElementById('approveModalSubtitle').textContent = 'Supplier: ' + supplier;
            document.getElementById('approveModalReason').textContent = reason || '-';
            document.getElementById('approveModalTotalQty').textContent = (-Math.abs(parseInt(totalQty, 10) || 0)) + ' pcs';
            document.getElementById('approveAdminPassword').value = '';

            // Reset inline error
            const errBox = document.getElementById('approveModalError');
            if (errBox) {
                errBox.style.display = 'none';
                document.getElementById('approveModalErrorText').textContent = '';
            }

            // Build items list
            const itemsContainer = document.getElementById('approveModalItems');
            if (items && items.length > 0) {
                itemsContainer.innerHTML = items.map(it =>
                    `<div style="display:flex;justify-content:space-between;align-items:center;gap:8px;font-size:0.78rem;padding:3px 0;">
                        <span style="min-width:0;overflow-wrap:anywhere;"><strong>${it.SKU || 'SKU'}</strong>
                        <span style="color:var(--um-text-soft);font-size:0.72rem;"> - ${it.Brand ? it.Brand + ' ' : ''}${it.Product_Name || ''}</span></span>
                        <span style="flex:0 0 auto;background:var(--um-surface-sunken);border:1px solid var(--um-border-soft);border-radius:5px;padding:2px 8px;font-size:0.72rem;font-weight:700;white-space:nowrap;">x${-Math.abs(parseInt(it.Quantity, 10) || 0)}</span>
                    </div>`
                ).join('');
            } else {
                itemsContainer.innerHTML = '<div style="font-size:0.78rem;color:var(--um-text-soft);">- No item details available</div>';
            }

            document.getElementById('approveRtvModal').style.display = 'flex';
            setTimeout(() => {
                const passInp = document.getElementById('approveAdminPassword');
                if (passInp) passInp.focus();
            }, 100);
        }

        function closeApproveModal() {
            document.getElementById('approveRtvModal').style.display = 'none';
            const errBox = document.getElementById('approveModalError');
            if (errBox) errBox.style.display = 'none';
        }

        async function handleApproveSubmit(e) {
            e.preventDefault();
            const form = document.getElementById('approveRtvForm');
            const submitBtn = document.getElementById('approveSubmitBtn');
            const errBox = document.getElementById('approveModalError');
            const errText = document.getElementById('approveModalErrorText');
            const passInput = document.getElementById('approveAdminPassword');

            // Hide error before submitting
            errBox.style.display = 'none';
            errText.textContent = '';

            const originalBtnHtml = submitBtn.innerHTML;
            submitBtn.disabled = true;
            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Verifying...';

            try {
                const formData = new FormData(form);
                const response = await fetch('rtv.php', {
                    method: 'POST',
                    body: formData
                });

                const data = await response.json();

                if (data.success) {
                    // Success! Redirect to page with success message
                    window.location.href = 'rtv.php?success=' + encodeURIComponent(data.message || 'RTV approved successfully.');
                } else {
                    // Show error inside modal without closing or reloading
                    errText.textContent = data.message || 'Incorrect password. Please try again.';
                    errBox.style.display = 'flex';
                    passInput.value = '';
                    passInput.focus();
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = originalBtnHtml;
                }
            } catch (err) {
                errText.textContent = 'An unexpected error occurred. Please try again.';
                errBox.style.display = 'flex';
                submitBtn.disabled = false;
                submitBtn.innerHTML = originalBtnHtml;
            }
        }

        // -- Reject Modal ------------------------------------------
        function openRejectModal(btn) {
            const rtvId = btn.dataset.rtvId;
            const supplierName = btn.dataset.supplier;
            document.getElementById('rejectRtvId').value = rtvId;
            document.getElementById('rejectModalSubtitle').textContent = supplierName ? 'Supplier: ' + supplierName : 'RTV #' + String(rtvId).padStart(4, '0');
            document.getElementById('rejectAdminPassword').value = '';
            const errBox = document.getElementById('rejectModalError');
            if (errBox) { errBox.style.display = 'none'; document.getElementById('rejectModalErrorText').textContent = ''; }
            document.getElementById('rejectRtvModal').style.display = 'flex';
            setTimeout(() => { const p = document.getElementById('rejectAdminPassword'); if (p) p.focus(); }, 100);
        }

        function closeRejectModal() {
            document.getElementById('rejectRtvModal').style.display = 'none';
        }

        async function handleRejectSubmit(e) {
            e.preventDefault();
            const form = document.getElementById('rejectRtvForm');
            const submitBtn = document.getElementById('rejectSubmitBtn');
            const errBox = document.getElementById('rejectModalError');
            const errText = document.getElementById('rejectModalErrorText');
            const passInput = document.getElementById('rejectAdminPassword');

            errBox.style.display = 'none';
            errText.textContent = '';
            const originalBtnHtml = submitBtn.innerHTML;
            submitBtn.disabled = true;
            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Verifying...';

            try {
                const formData = new FormData(form);
                const response = await fetch('rtv.php', { method: 'POST', body: formData });
                const data = await response.json();

                if (data.success) {
                    window.location.href = 'rtv.php?success=' + encodeURIComponent(data.message || 'RTV rejected and stock restored.');
                } else {
                    errText.textContent = data.message || 'Incorrect password. Please try again.';
                    errBox.style.display = 'flex';
                    passInput.value = '';
                    passInput.focus();
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = originalBtnHtml;
                }
            } catch (err) {
                errText.textContent = 'An unexpected error occurred. Please try again.';
                errBox.style.display = 'flex';
                submitBtn.disabled = false;
                submitBtn.innerHTML = originalBtnHtml;
            }
        }

        // -- Complete Modal ------------------------------------------
        function openCompleteModal(btn) {
            const rtvId = btn.dataset.rtvId;
            const supplierName = btn.dataset.supplier;
            document.getElementById('completeRtvId').value = rtvId;
            document.getElementById('completeModalSubtitle').textContent = supplierName ? 'Supplier: ' + supplierName : 'RTV #' + String(rtvId).padStart(4, '0');
            document.getElementById('completeAdminPassword').value = '';
            const errBox = document.getElementById('completeModalError');
            if (errBox) { errBox.style.display = 'none'; document.getElementById('completeModalErrorText').textContent = ''; }
            document.getElementById('completeRtvModal').style.display = 'flex';
            setTimeout(() => { const p = document.getElementById('completeAdminPassword'); if (p) p.focus(); }, 100);
        }

        function closeCompleteModal() {
            document.getElementById('completeRtvModal').style.display = 'none';
        }

        async function handleCompleteSubmit(e) {
            e.preventDefault();
            const form = document.getElementById('completeRtvForm');
            const submitBtn = document.getElementById('completeSubmitBtn');
            const errBox = document.getElementById('completeModalError');
            const errText = document.getElementById('completeModalErrorText');
            const passInput = document.getElementById('completeAdminPassword');

            errBox.style.display = 'none';
            errText.textContent = '';
            const originalBtnHtml = submitBtn.innerHTML;
            submitBtn.disabled = true;
            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Verifying...';

            try {
                const formData = new FormData(form);
                const response = await fetch('rtv.php', { method: 'POST', body: formData });
                const data = await response.json();

                if (data.success) {
                    window.location.href = 'rtv.php?success=' + encodeURIComponent(data.message || 'RTV marked as completed.');
                } else {
                    errText.textContent = data.message || 'Incorrect password. Please try again.';
                    errBox.style.display = 'flex';
                    passInput.value = '';
                    passInput.focus();
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = originalBtnHtml;
                }
            } catch (err) {
                errText.textContent = 'An unexpected error occurred. Please try again.';
                errBox.style.display = 'flex';
                submitBtn.disabled = false;
                submitBtn.innerHTML = originalBtnHtml;
            }
        }

        function hasSupplierVariantStock(variant, supplierId) {
            const supplierQty = variant.supplier_qty_map
                ? variant.supplier_qty_map[supplierId]
                : undefined;
            return supplierQty !== undefined && Number(supplierQty) > 0;
        }

        function buildVariantOptions(selectedSupplierId, currentVal) {
            const numSupId = parseInt(selectedSupplierId, 10);
            const hasSupplier = numSupId > 0;

            const filtered = hasSupplier
                ? availableVariants.filter(v => {
                    const ids = Array.isArray(v.supplier_ids) ? v.supplier_ids : [];
                    return ids.includes(numSupId) && hasSupplierVariantStock(v, numSupId);
                  })
                : availableVariants;

            let html = '<option value="" ' + (!currentVal ? 'selected' : '') + ' disabled>-- Select Variant (SKU) --</option>';

            if (hasSupplier && filtered.length === 0) {
                html += '<option value="" disabled>-- No in-stock products for this supplier --</option>';
                return html;
            }

            filtered.forEach(v => {
                const brand = v.Brand ? v.Brand + ' ' : '';
                const isSelected = String(v.Variant_ID) === String(currentVal) ? 'selected' : '';
                const allIds = Array.isArray(v.supplier_ids) ? v.supplier_ids.join(',') : (v.Supplier_ID || 0);

                // Show supplier-specific qty if available; if a supplier has no assigned stock, do not fall back to total stock.
                let stockLabel;
                if (hasSupplier && v.supplier_qty_map && v.supplier_qty_map[numSupId] !== undefined) {
                    const supQty = v.supplier_qty_map[numSupId];
                    stockLabel = `${supQty} in stock from this supplier`;
                } else if (hasSupplier) {
                    stockLabel = `0 in stock from this supplier`;
                } else {
                    stockLabel = `${v.Quantity_In_Stock} in stock`;
                }

                const supplierQtyValue = hasSupplier
                    ? (v.supplier_qty_map && v.supplier_qty_map[numSupId] !== undefined ? v.supplier_qty_map[numSupId] : 0)
                    : v.Quantity_In_Stock;

                html += `<option value="${v.Variant_ID}" ${isSelected}
                    data-stock="${v.Quantity_In_Stock}"
                    data-sku="${v.SKU}"
                    data-supplier-ids="${allIds}"
                    data-primary-supplier="${v.Supplier_ID || 0}"
                    data-supplier-qty="${supplierQtyValue}">
                    ${v.SKU} - ${brand}${v.Product_Name} (${stockLabel})
                </option>`;
            });

            return html;
        }


        function onModalSupplierChange(syncDropdowns = true) {
            const sel = document.getElementById('modal_supplier_id');
            const badge = document.getElementById('modal_supplier_badge');
            const supplierId = sel.value;
            const numSupId = parseInt(supplierId, 10);

            if (!supplierId) {
                badge.style.display = 'none';
            } else {
                const opt = sel.options[sel.selectedIndex];
                const email = opt.getAttribute('data-email');
                const supplierName = opt.textContent.trim();

                // Count how many variants are available for this supplier
                const matchingVariants = availableVariants.filter(v => {
                    const ids = Array.isArray(v.supplier_ids) ? v.supplier_ids : [];
                    return ids.includes(numSupId) && hasSupplierVariantStock(v, numSupId);
                });
                const variantCount = matchingVariants.length;

                badge.style.display = 'block';
                let badgeHtml = '';

                if (variantCount === 0) {
                    badgeHtml += `<div style="display:flex; align-items:center; gap:6px; color:#e74c3c; font-weight:600; margin-bottom:4px;">
                        <i class="fas fa-ban"></i>
                        <span>No in-stock products found for <strong>${supplierName}</strong>. Cannot create RTV.</span>
                    </div>`;
                } else {
                    badgeHtml += `<div style="display:flex; align-items:center; gap:6px; color:#2ecc71; font-weight:600; margin-bottom:4px;">
                        <i class="fas fa-boxes-stacked"></i>
                        <span><strong>${variantCount}</strong> product variant${variantCount !== 1 ? 's' : ''} available for this supplier</span>
                    </div>`;
                }

                if (email) {
                    badgeHtml += `<div style="color:#a0aec0; font-size:11px;"><i class="fas fa-envelope-circle-check" style="color:#2ecc71;"></i> Return email will be sent to: <strong>${email}</strong></div>`;
                } else {
                    badgeHtml += `<div style="color:#f39c12; font-size:11px;"><i class="fas fa-exclamation-triangle"></i> No email address registered for this supplier.</div>`;
                }

                badge.innerHTML = badgeHtml;
            }

            if (syncDropdowns) {
                const rows = document.querySelectorAll('.rtv-item-row');
                rows.forEach(row => {
                    const selectEl = row.querySelector('.rtv-variant-select');
                    if (selectEl) {
                        const currentVal = selectEl.value;
                        selectEl.innerHTML = buildVariantOptions(supplierId, currentVal);
                        const rId = row.id.replace('rtv_row_', '');
                        const stockDisplay = document.getElementById('stock_display_' + rId);
                        const qtyInput = document.getElementById('qty_input_' + rId);

                        if (selectEl.value !== currentVal) {
                            if (stockDisplay) stockDisplay.innerHTML = '<span style="color:var(--text-secondary);">Stock: -</span>';
                            if (qtyInput) qtyInput.removeAttribute('max');
                        } else if (selectEl.value) {
                            // Re-bound existing selection based on selected supplier
                            let suppliers = [];
                            try { suppliers = JSON.parse(selectEl.dataset.supplierStock || '[]'); } catch(e) {}
                            const totalStock = parseInt(selectEl.dataset.totalStock || '0', 10);
                            let boundStock = totalStock;
                            if (supplierId && supplierId !== '0' && suppliers.length > 0) {
                                const matchSup = suppliers.find(s => String(s.Supplier_ID) === String(supplierId));
                                if (matchSup) {
                                    boundStock = matchSup.available_qty;
                                }
                            }
                            if (qtyInput) {
                                qtyInput.max = boundStock;
                                if (parseInt(qtyInput.value, 10) > boundStock) {
                                    qtyInput.value = boundStock > 0 ? boundStock : 1;
                                }
                            }
                        }
                    }
                });
            }
        }

        function addRTVItemRow() {
            rowCounter++;
            const container = document.getElementById('rtvItemsContainer');
            const rowId = 'rtv_row_' + rowCounter;
            const currentSupplierId = document.getElementById('modal_supplier_id').value;

            const row = document.createElement('div');
            row.id = rowId;
            row.className = 'rtv-item-row';

            const optionsHtml = buildVariantOptions(currentSupplierId, '');
            const selectHtml = `<select name="items[${rowCounter}][variant_id]" class="rtv-variant-select" required onchange="onRowVariantChange(this, ${rowCounter})" style="width:100%; padding:6px 8px; font-size:12px; height:32px; background:var(--bg-primary); border:1px solid var(--border-color); color:var(--text-primary); border-radius:4px;">
                ${optionsHtml}
            </select>`;

            row.innerHTML = `
                <div style="min-width:0;">${selectHtml}</div>
                <div style="font-size:12px; line-height:1.3;" id="stock_display_${rowCounter}"><span style="color:var(--text-secondary);">Stock: -</span></div>
                <div style="display:flex; flex-direction:column; gap:3px;">
                    <input type="number" name="items[${rowCounter}][quantity]" id="qty_input_${rowCounter}" min="1" value="1" required oninput="validateRTVQtyInput(this)" onchange="validateRTVQtyInput(this)"
                        style="width:100%; padding:6px 8px; font-size:12px; height:32px; background:var(--bg-primary); border:1px solid var(--border-color); color:var(--text-primary); border-radius:4px; text-align:center;">
                    <div class="rtv-qty-error" style="display:none; font-size:10px; color:#e74c3c; line-height:1.2; min-height:12px;"></div>
                </div>
                <div style="text-align:right;">
                    <button type="button" class="btn btn-danger btn-sm" onclick="removeRTVItemRow('${rowId}')" title="Remove row"
                        style="width:32px; height:32px; padding:0; display:inline-flex; align-items:center; justify-content:center; border-radius:4px;">
                        <i class="fas fa-times"></i>
                    </button>
                </div>
            `;

            container.appendChild(row);
            checkRemoveButtons();
        }

        function removeRTVItemRow(rowId) {
            const row = document.getElementById(rowId);
            if (row) {
                row.remove();
                checkRemoveButtons();
            }
        }

        function checkRemoveButtons() {
            const rows = document.querySelectorAll('.rtv-item-row');
            if (rows.length === 1) {
                const btn = rows[0].querySelector('.btn-danger');
                if (btn) {
                    btn.style.opacity = '0.3';
                    btn.style.cursor = 'not-allowed';
                    btn.disabled = true;
                }
            } else {
                rows.forEach(r => {
                    const btn = r.querySelector('.btn-danger');
                    btn.style.opacity = '1';
                    btn.style.cursor = 'pointer';
                    btn.disabled = false;
                });
            }
        }

        function validateRTVQtyInput(inputEl) {
            const row = inputEl.closest('.rtv-item-row');
            if (!row) return;

            const selectEl = row.querySelector('.rtv-variant-select');
            const errorEl = row.querySelector('.rtv-qty-error');
            if (!selectEl || !selectEl.value || !inputEl) {
                if (errorEl) {
                    errorEl.textContent = 'Please select a variant first.';
                    errorEl.style.display = 'block';
                }
                if (inputEl) inputEl.setCustomValidity('Please select a variant first.');
                return;
            }

            const option = selectEl.options[selectEl.selectedIndex];
            const maxQty = parseInt(option.getAttribute('data-supplier-qty') || option.getAttribute('data-stock') || '0', 10);
            let value = parseInt(inputEl.value, 10);
            let message = '';

            if (!Number.isInteger(value) || value <= 0) {
                message = 'Return quantity must be greater than 0.';
            } else if (maxQty > 0 && value > maxQty) {
                message = `Quantity cannot exceed ${maxQty} pcs for this supplier.`;
                value = maxQty;
                inputEl.value = String(value);
            }

            inputEl.max = String(maxQty > 0 ? maxQty : '');

            if (message) {
                inputEl.setCustomValidity(message);
                if (errorEl) {
                    errorEl.textContent = message;
                    errorEl.style.display = 'block';
                }
            } else {
                inputEl.setCustomValidity('');
                if (errorEl) {
                    errorEl.textContent = '';
                    errorEl.style.display = 'none';
                }
            }
        }

        function onRowVariantChange(selectEl, rowIndex) {
            const stockDisplay = document.getElementById('stock_display_' + rowIndex);
            const qtyInput = document.getElementById('qty_input_' + rowIndex);
            if (!selectEl.value) {
                if (stockDisplay) stockDisplay.innerHTML = '<span style="color:var(--text-secondary);">Stock: -</span>';
                if (qtyInput) qtyInput.removeAttribute('max');
                return;
            }
            const opt = selectEl.options[selectEl.selectedIndex];
            const stock = parseInt(opt.getAttribute('data-stock') || '0', 10);

            // Immediately show per-supplier qty from the option's data attribute (fast, no AJAX delay)
            const supplierQty = parseInt(opt.getAttribute('data-supplier-qty') || stock, 10);
            const curSupId = document.getElementById('modal_supplier_id') ? document.getElementById('modal_supplier_id').value : '';
            const hasSup = curSupId && curSupId !== '0';

            if (stockDisplay) {
                if (hasSup && supplierQty !== stock) {
                    stockDisplay.innerHTML = `<div style="font-size:10px; color:var(--text-secondary); margin-bottom:2px; font-weight:700;">Loading per-supplier breakdown...</div>`;
                } else {
                    stockDisplay.innerHTML = `<strong style="color:#2ecc71;">${stock}</strong><span style="font-size:10px; color:var(--text-secondary);"> in stock</span>`;
                }
            }
            if (qtyInput && hasSup) {
                qtyInput.max = supplierQty;
                if (parseInt(qtyInput.value, 10) > supplierQty) {
                    qtyInput.value = supplierQty > 0 ? supplierQty : 1;
                }
            } else if (qtyInput) {
                qtyInput.max = stock;
            }

            if (qtyInput) {
                validateRTVQtyInput(qtyInput);
            }

            // Fetch per-supplier breakdown (AJAX for full detail)
            fetch('rtv.php?action=get_supplier_stock&variant_id=' + encodeURIComponent(selectEl.value))
                .then(r => r.json())
                .then(data => {
                    const suppliers = data.suppliers || [];
                    const totalStock = data.total_stock || stock;
                    selectEl.dataset.supplierStock = JSON.stringify(suppliers);
                    selectEl.dataset.totalStock = totalStock;

                    if (stockDisplay) {
                        if (suppliers.length > 0) {
                            let html = '<div style="font-size:10px; color:var(--text-secondary); margin-bottom:3px; font-weight:700;">Per Supplier:</div>';
                            suppliers.forEach(s => {
                                const avail = s.available_qty;
                                const isCurrentSup = String(s.Supplier_ID) === String(curSupId);
                                const color = avail <= 0 ? '#e74c3c' : avail <= 2 ? '#f39c12' : '#2ecc71';
                                html += `<div style="display:flex; justify-content:space-between; font-size:10px; padding:1px 0; ${isCurrentSup ? 'font-weight:700;' : ''}">
                                    <span style="color:${isCurrentSup ? 'var(--text-primary)' : 'var(--text-secondary)'};">${s.Supplier_Name}${isCurrentSup ? ' &#10003;' : ''}</span>
                                    <strong style="color:${color};">${avail} pcs</strong>
                                </div>`;
                            });
                            html += `<div style="border-top:1px solid var(--border-color); margin-top:3px; padding-top:3px; display:flex; justify-content:space-between; font-size:11px;">
                                <span style="color:var(--text-secondary);">Total:</span>
                                <strong style="color:#2ecc71;">${totalStock} pcs</strong>
                            </div>`;
                            stockDisplay.innerHTML = html;
                        } else {
                            stockDisplay.innerHTML = '<strong style="color:#2ecc71;">' + totalStock + '</strong><span style="font-size:10px; color:var(--text-secondary);"> in stock</span>';
                        }
                    }

                    // Re-bind max to supplier-specific stock from AJAX (most accurate)
                    let boundStock = totalStock;
                    if (curSupId && curSupId !== '0' && suppliers.length > 0) {
                        const matchSup = suppliers.find(s => String(s.Supplier_ID) === String(curSupId));
                        if (matchSup) {
                            boundStock = matchSup.available_qty;
                        }
                    }

                    if (qtyInput) {
                        qtyInput.max = boundStock;
                        if (parseInt(qtyInput.value, 10) > boundStock) {
                            qtyInput.value = boundStock > 0 ? boundStock : 1;
                        }
                    }
                })
                .catch(() => {
                    // Fallback to data-stock attribute
                    if (stockDisplay) {
                        stockDisplay.innerHTML = '<strong style="color:#2ecc71;">' + stock + '</strong> in stock';
                    }
                    if (qtyInput) {
                        qtyInput.max = hasSup ? supplierQty : stock;
                        if (parseInt(qtyInput.value, 10) > (hasSup ? supplierQty : stock)) {
                            qtyInput.value = hasSup ? supplierQty : stock;
                        }
                    }
                });


            // Auto-detect supplier from the selected variant (using supplier_ids array)
            const supplierSelect = document.getElementById('modal_supplier_id');
            if (supplierSelect && !supplierSelect.value) {
                // Find the variant in availableVariants to get its supplier_ids
                const variantId = selectEl.value;
                const variantData = availableVariants.find(v => String(v.Variant_ID) === String(variantId));
                if (variantData) {
                    const ids = Array.isArray(variantData.supplier_ids) ? variantData.supplier_ids : [];
                    const primarySup = variantData.Supplier_ID || (ids.length > 0 ? ids[0] : 0);
                    if (primarySup && primarySup > 0) {
                        supplierSelect.value = String(primarySup);
                        // Trigger badge + count update without re-filtering this row
                        onModalSupplierChange(false);
                        // Filter all OTHER rows to this supplier
                        const rows = document.querySelectorAll('.rtv-item-row');
                        rows.forEach(r => {
                            const s = r.querySelector('.rtv-variant-select');
                            if (s && s !== selectEl) {
                                s.innerHTML = buildVariantOptions(String(primarySup), s.value);
                            }
                        });
                    }
                }
            }
        }


        function closeRTVModal() {
            document.getElementById('rtvConfirmModal').style.display = 'none';
        }

        function showRTVModal({ type, title, message, onConfirm }) {
            const modal = document.getElementById('rtvConfirmModal');
            const icon = document.getElementById('rtvModalIcon');
            const titleEl = document.getElementById('rtvModalTitle');
            const bodyEl = document.getElementById('rtvModalBody');
            const actions = document.getElementById('rtvModalActions');

            titleEl.textContent = title;
            bodyEl.innerHTML = message;
            actions.innerHTML = '';

            if (type === 'error') {
                icon.className = 'um-dialog-icon um-dialog-icon--danger';
                icon.innerHTML = '<i class="fas fa-exclamation-circle"></i>';

                const okBtn = document.createElement('button');
                okBtn.textContent = 'OK';
                okBtn.className = 'um-btn um-btn--secondary';
                okBtn.onclick = closeRTVModal;
                actions.appendChild(okBtn);
            } else {
                icon.className = 'um-dialog-icon um-dialog-icon--info';
                icon.innerHTML = '<i class="fas fa-undo-alt"></i>';

                const cancelBtn = document.createElement('button');
                cancelBtn.textContent = 'Cancel';
                cancelBtn.className = 'um-btn um-btn--secondary';
                cancelBtn.onclick = closeRTVModal;

                const confirmBtn = document.createElement('button');
                confirmBtn.textContent = 'Yes, Process Return';
                confirmBtn.className = 'um-btn um-btn--primary';
                confirmBtn.onclick = () => { closeRTVModal(); onConfirm(); };

                actions.appendChild(cancelBtn);
                actions.appendChild(confirmBtn);
            }

            modal.className = 'um-modal';
            modal.style.display = 'flex';
        }

        /* Builds the "Return Summary" block shown inside the confirmation
           dialog so the operator reviews exactly what is about to be created. */
        function buildRTVSummaryHtml() {
            const supplierSel = document.getElementById('modal_supplier_id');
            const supplierName = supplierSel && supplierSel.selectedIndex > 0
                ? supplierSel.options[supplierSel.selectedIndex].textContent.trim()
                : '-';

            const reasonInput = document.getElementById('modal_rtv_reason');
            const riderName = document.getElementById('modal_rtv_rider');
            const riderContact = document.getElementById('modal_rtv_rider_contact');
            const riderVehicle = document.getElementById('modal_rtv_rider_vehicle');

            const escapeHtml = (value) => String(value == null ? '' : value)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;');

            const rows = Array.from(document.querySelectorAll('.rtv-item-row'));
            let totalQty = 0;
            const lines = rows.map((row, idx) => {
                const varSelect = row.querySelector('.rtv-variant-select');
                const qtyInput = row.querySelector('input[type="number"]');
                const opt = varSelect && varSelect.selectedIndex > 0
                    ? varSelect.options[varSelect.selectedIndex]
                    : null;
                const sku = opt ? (opt.getAttribute('data-sku') || '-') : '-';
                const name = opt ? (opt.textContent || '').trim() : 'Not selected';
                const qty = parseInt(qtyInput ? qtyInput.value : '0', 10) || 0;
                totalQty += qty;
                return `<li style="margin-bottom:4px;">
                    <strong>${escapeHtml(sku)}</strong> &middot; ${escapeHtml(name)}
                    <span style="color:var(--um-text-soft);">&mdash; ${qty} pc${qty === 1 ? '' : 's'}</span>
                </li>`;
            });

            const itemCount = rows.length;
            const rider = riderName && riderName.value.trim()
                ? [
                    escapeHtml(riderName.value.trim()),
                    riderContact && riderContact.value.trim() ? escapeHtml(riderContact.value.trim()) : null,
                    riderVehicle && riderVehicle.value.trim() ? escapeHtml(riderVehicle.value.trim()) : null
                ].filter(Boolean).join(' &middot; ')
                : 'Not assigned';

            const summaryRows = [
                ['Supplier', escapeHtml(supplierName)],
                ['Variants', `${itemCount} row${itemCount === 1 ? '' : 's'}`],
                ['Total Qty', `${totalQty} pc${totalQty === 1 ? '' : 's'}`],
                ['Reason', escapeHtml(reasonInput && reasonInput.value.trim() ? reasonInput.value.trim() : '-')],
                ['Rider / Courier', rider]
            ];

            return `
                <div class="um-section" style="margin:0;">
                    <div class="um-section__title">Return Summary</div>
                    <ul style="margin:0 0 10px; padding-left:18px; font-size:0.78rem;">
                        ${lines.length
                    ? lines.join('')
                    : '<li style="color:var(--um-text-soft);">No variants selected yet.</li>'}
                    </ul>
                    <div class="um-kv">
                        ${summaryRows.map(([k, v]) =>
                `<span class="um-kv__k">${k}</span><span class="um-kv__v">${v}</span>`).join('')}
                    </div>
                </div>`;
        }

        function validateRTVBatchForm(e) {
            e.preventDefault();

            const supplierSel = document.getElementById('modal_supplier_id');
            const reasonInput = document.getElementById('modal_rtv_reason');
            const rows = document.querySelectorAll('.rtv-item-row');
            let errors = [];

            if (!supplierSel.value) {
                errors.push('Please select a supplier / seller.');
            }

            if (rows.length === 0) {
                errors.push('Please add at least one variant to return.');
            }

            let selectedVariantIds = [];
            let totalQty = 0;

            rows.forEach((row, idx) => {
                const varSelect = row.querySelector('.rtv-variant-select');
                const qtyInput = row.querySelector('input[type="number"]');

                if (!varSelect || !varSelect.value) {
                    errors.push(`Row ${idx + 1}: Please select a product variant.`);
                    return;
                }

                const vId = varSelect.value;
                const opt = varSelect.options[varSelect.selectedIndex];
                const maxStock = parseInt(opt.getAttribute('data-supplier-qty') || opt.getAttribute('data-stock') || '0', 10);
                const qty = parseInt(qtyInput ? qtyInput.value : '0', 10);

                if (!qty || qty < 1) {
                    errors.push(`Row ${idx + 1}: Please enter a valid return quantity greater than 0.`);
                } else if (qty > maxStock) {
                    errors.push(`Row ${idx + 1} (${opt.getAttribute('data-sku')}): Quantity (${qty}) exceeds available stock for this supplier (${maxStock}).`);
                }

                if (qtyInput) {
                    validateRTVQtyInput(qtyInput);
                }

                if (selectedVariantIds.includes(vId)) {
                    errors.push(`Duplicate variant selected: ${opt.getAttribute('data-sku')}. Please combine into one row.`);
                } else {
                    selectedVariantIds.push(vId);
                }

                totalQty += qty;
            });

            if (!reasonInput.value.trim()) {
                errors.push('Reason / Notes is required.');
            }

            // The password must be verified by the server before the RTV can be
            // processed. The submit button is disabled until that succeeds.
            const authPassword = document.getElementById('rtv_auth_password');
            if (!authPassword || !authPassword.value.trim()) {
                errors.push('Please enter your password to confirm the RTV.');
            } else if (!rtvAuthState.ok) {
                errors.push('Your password has not been confirmed yet. Please enter a valid password.');
            }

            // Rider is optional, but a rider name requires a valid contact number.
            const riderNameInput = document.getElementById('modal_rtv_rider');
            const riderContactInput = document.getElementById('modal_rtv_rider_contact');
            if (riderContactInput && !validateRiderContactValue(riderContactInput, !!(riderNameInput && riderNameInput.value.trim()))) {
                errors.push('Contact number must start with 639 and be exactly 12 digits (numbers only).');
            }

            if (errors.length > 0) {
                showRTVModal({
                    type: 'error',
                    title: 'Please check the form',
                    message: '<ul style="margin:0;padding-left:18px;">' + errors.map(er => `<li>${er}</li>`).join('') + '</ul>'
                });
                return false;
            }

            // Confirmation dialog now shows a full summary of the return.
            showRTVModal({
                type: 'confirm',
                title: 'Create Return to Vendor',
                message: buildRTVSummaryHtml() +
                    '<p class="um-note" style="margin-top:10px;"><i class="fas fa-shield-alt"></i>' +
                    '<span>Your password authorises this RTV. This action will deduct the listed quantities from stock.</span></p>',
                onConfirm: () => {
                    closeCreateRTVModal();
                    document.getElementById('rtvCreateForm').submit();
                }
            });

            return false;
        }

        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                closeRTVModal();
                closeApproveModal();
                closeRejectModal();
                closeCompleteModal();
                closeAssignRiderModal();
                closeCreateRTVModal();
            }
        });
    </script>
</body>

</html>