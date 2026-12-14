<?php
session_start();
require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

checkAccess(['INVENTORY_STAFF', 'CASHIER', 'ADMIN']);

$User_id = $_SESSION['User_id'];
$Username = $_SESSION['Username'];
$Role = $_SESSION['Role'];
$First_Name = $_SESSION['First_Name'];
$Last_Name = $_SESSION['Last_Name'];
$Full_Name = trim($First_Name . ' ' . $Last_Name);

$today = date('Y-m-d');
$audit_type = $_GET['type'] ?? 'SOD'; // Default to SOD
$previous_page = $_SERVER['HTTP_REFERER'] ?? 'dashboard.php';
$non_inventory_sod_block = ($audit_type === 'SOD' && $Role !== 'INVENTORY_STAFF');

if (!in_array($audit_type, ['SOD', 'EOD'])) {
    $audit_type = 'SOD';
}

if ($audit_type === 'SOD' && $Role !== 'INVENTORY_STAFF') {
    $safe_redirect = $previous_page ?: 'dashboard.php';
    if (strpos($safe_redirect, 'audit.php') !== false) {
        $safe_redirect = 'dashboard.php';
    }
    header('Location: ' . $safe_redirect);
    exit;
}

// If EOD was requested without an explicit date, auto-resolve to the most recent
// date that has an APPROVED SOD but no APPROVED EOD yet (catches missed EODs).
if ($audit_type === 'EOD' && !isset($_GET['date'])) {
    $stmt = $conn->prepare("
        SELECT sod.Audit_Date
        FROM daily_audits sod
        LEFT JOIN daily_audits eod
            ON eod.Audit_Date = sod.Audit_Date
           AND eod.Audit_Type  = 'EOD'
           AND eod.Status      = 'APPROVED'
        WHERE sod.Audit_Type = 'SOD'
          AND sod.Status     = 'APPROVED'
          AND eod.Audit_ID   IS NULL
        ORDER BY sod.Audit_Date DESC
        LIMIT 1
    ");
    $stmt->execute();
    $pending_eod_date = $stmt->fetchColumn();
    $audit_date = $pending_eod_date ?: $today;
} else {
    $audit_date = (isset($_GET['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date'])) ? $_GET['date'] : $today;
}

// Check if audit already exists for selected audit date
$stmt = $conn->prepare("SELECT da.*, CONCAT(u.First_Name, ' ', u.Last_Name) AS Initiated_By_Name
    FROM daily_audits da
    LEFT JOIN users u ON u.User_ID = da.Initiated_By
    WHERE da.Audit_Date = ? AND da.Audit_Type = ?");
$stmt->execute([$audit_date, $audit_type]);
$existing_audit = $stmt->fetch(PDO::FETCH_ASSOC);

// Audit prerequisites check:
// 1. EOD requires SOD for that date to be completed and APPROVED.
// 2. SOD requires EOD for the previous audit date to be completed and APPROVED.
$sod_completed = false;
$prev_eod_completed = true;
$last_audit_date = null;

if ($audit_type == 'EOD') {
    $stmt = $conn->prepare("SELECT Status FROM daily_audits WHERE Audit_Date = ? AND Audit_Type = 'SOD'");
    $stmt->execute([$audit_date]);
    $sod_status = $stmt->fetchColumn();
    $sod_completed = ($sod_status === 'APPROVED');
} else if ($audit_type == 'SOD') {
    $sod_completed = true; // Not applicable for SOD
    // Find the latest audit date before selected date
    $stmt = $conn->prepare("SELECT Audit_Date FROM daily_audits WHERE Audit_Date < ? ORDER BY Audit_Date DESC, Audit_ID DESC LIMIT 1");
    $stmt->execute([$audit_date]);
    $last_audit_date = $stmt->fetchColumn();

    if ($last_audit_date) {
        $stmt = $conn->prepare("SELECT Status FROM daily_audits WHERE Audit_Date = ? AND Audit_Type = 'EOD'");
        $stmt->execute([$last_audit_date]);
        $last_eod_status = $stmt->fetchColumn();
        $prev_eod_completed = ($last_eod_status === 'APPROVED');
    }
}

// Fetch all products with inventory for audit
// For SOD, expected is previous day's EOD
// For EOD, expected is current system inventory
$products = [];
if (!$existing_audit) {
    if ($audit_type == 'SOD') {
        // Find the last approved audit (regardless of date) to get reference stock
        // Or if none, use current stock? Rules say: "automatically use the previous day’s End of Day (EOD) final inventory"
        $stmt = $conn->prepare("SELECT Audit_ID FROM daily_audits WHERE Audit_Type = 'EOD' AND Status = 'APPROVED' ORDER BY Audit_Date DESC LIMIT 1");
        $stmt->execute();
        $last_eod_id = $stmt->fetchColumn();

        if ($last_eod_id) {
            $stmt = $conn->prepare("
                SELECT 
                    pv.Variant_ID, 
                    p.Product_Name, 
                    p.Brand, 
                    s.Size, 
                    c.Color_Name, 
                    ad.Counted_Qty as Expected_Qty
                FROM product_variants pv
                JOIN products p ON pv.Product_ID = p.Product_ID
                LEFT JOIN sizes s ON pv.Size_ID = s.Size_ID
                LEFT JOIN colors c ON pv.Color_ID = c.Color_ID
                INNER JOIN audit_details ad ON pv.Variant_ID = ad.Variant_ID
                WHERE ad.Audit_ID = ?
                  AND ad.Counted_Qty > 0
                ORDER BY p.Brand, p.Product_Name
            ");
            $stmt->execute([$last_eod_id]);
            $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } else {
            // First time ever? Use current stock
            $stmt = $conn->prepare("
                SELECT 
                    pv.Variant_ID, 
                    p.Product_Name, 
                    p.Brand, 
                    s.Size, 
                    c.Color_Name, 
                    COALESCE(i.Quantity_In_Stock, 0) as Expected_Qty
                FROM product_variants pv
                JOIN products p ON pv.Product_ID = p.Product_ID
                LEFT JOIN sizes s ON pv.Size_ID = s.Size_ID
                LEFT JOIN colors c ON pv.Color_ID = c.Color_ID
                LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
                WHERE p.Status = 'ACTIVE'
                  AND COALESCE(i.Quantity_In_Stock, 0) > 0
                ORDER BY p.Brand, p.Product_Name
            ");
            $stmt->execute();
            $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    } else {
        // EOD: Use Current System Stock
        $stmt = $conn->prepare("
            SELECT 
                pv.Variant_ID, 
                p.Product_Name, 
                p.Brand, 
                s.Size, 
                c.Color_Name, 
                COALESCE(i.Quantity_In_Stock, 0) as Expected_Qty
            FROM product_variants pv
            JOIN products p ON pv.Product_ID = p.Product_ID
            LEFT JOIN sizes s ON pv.Size_ID = s.Size_ID
            LEFT JOIN colors c ON pv.Color_ID = c.Color_ID
            LEFT JOIN inventory i ON pv.Variant_ID = i.Variant_ID
            WHERE p.Status = 'ACTIVE'
              AND COALESCE(i.Quantity_In_Stock, 0) > 0
            ORDER BY p.Brand, p.Product_Name
        ");
        $stmt->execute();
        $products = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

// Enrich each audited variant with its per-supplier stock from the
// supplier_inventory ledger, so variances can be traced to the right supplier.
if (!empty($products)) {
    $variantIds = array_map('intval', array_column($products, 'Variant_ID'));
    $supMap = [];
    if ($variantIds) {
        $ph = implode(',', array_fill(0, count($variantIds), '?'));
        $supStmt = $conn->prepare("
            SELECT src.Variant_ID, src.Supplier_ID, s.Supplier_Name, MAX(src.Quantity) AS Quantity
            FROM (
                SELECT si.Variant_ID, si.Supplier_ID, si.Quantity
                FROM supplier_inventory si
                WHERE si.Variant_ID IN ($ph)
                UNION ALL
                SELECT ad.Variant_ID, act.Supplier_ID, 0
                FROM activity_details ad
                JOIN activity act ON ad.Activity_ID = act.Activity_ID
                WHERE ad.Variant_ID IN ($ph)
                  AND act.Supplier_ID IS NOT NULL AND act.Supplier_ID > 0
                UNION ALL
                SELECT po.Variant_ID, po.Supplier_ID, 0
                FROM purchase_orders po
                WHERE po.Variant_ID IN ($ph)
                  AND po.Supplier_ID > 0
            ) src
            JOIN supplier s ON src.Supplier_ID = s.Supplier_ID
            GROUP BY src.Variant_ID, src.Supplier_ID, s.Supplier_Name
            ORDER BY src.Variant_ID, Quantity DESC, s.Supplier_Name
        ");
        $supStmt->execute(array_merge($variantIds, $variantIds, $variantIds));
        foreach ($supStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $supMap[(int) $row['Variant_ID']][] = $row;
        }
    }
    foreach ($products as &$p) {
        $p['suppliers'] = $supMap[(int) $p['Variant_ID']] ?? [];
    }
    unset($p);
}

/**
 * Auto-deduct a quantity from the supplier_inventory rows that hold stock for a
 * variant, largest holders first. Keeps the per-supplier ledger aligned with the
 * reconciled on-hand inventory total without choosing an arbitrary supplier.
 */
function auditDeductSupplierLedger(PDO $conn, int $variantId, int $qty, ?int $preferredSupplierId = null): void
{
    if ($qty <= 0) {
        return;
    }
    $holdersStmt = $conn->prepare("
        SELECT Supplier_ID, Quantity
        FROM supplier_inventory
        WHERE Variant_ID = ? AND Quantity > 0
        ORDER BY Quantity DESC, Supplier_ID ASC
    ");
    $holdersStmt->execute([$variantId]);
    $reduceStmt = $conn->prepare("
        UPDATE supplier_inventory
        SET Quantity = GREATEST(0, Quantity - ?), Last_Updated = CURRENT_TIMESTAMP
        WHERE Variant_ID = ? AND Supplier_ID = ?
    ");
    $remaining = $qty;

    // Deduct from the user-selected supplier first...
    if ($preferredSupplierId) {
        foreach ($holdersStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ((int) $row['Supplier_ID'] !== $preferredSupplierId) {
                continue;
            }
            $take = min($remaining, (int) $row['Quantity']);
            if ($take > 0) {
                $reduceStmt->execute([$take, $variantId, $preferredSupplierId]);
                $remaining -= $take;
            }
            break;
        }
    }

    // ...then any remainder is taken from the other stock holders.
    foreach ($holdersStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if ($remaining <= 0) {
            break;
        }
        $sid = (int) $row['Supplier_ID'];
        if ($preferredSupplierId && $sid === $preferredSupplierId) {
            continue;
        }
        $take = min($remaining, (int) $row['Quantity']);
        if ($take <= 0) {
            continue;
        }
        $reduceStmt->execute([$take, $variantId, $sid]);
        $remaining -= $take;
    }
}

/**
 * Credit a positive variance to the variant's largest stock holder, falling back
 * to the most recently associated supplier (activity history, then purchase
 * orders) when the ledger has no rows for the variant yet.
 */
function auditCreditSupplierLedger(PDO $conn, int $variantId, int $qty, ?int $supplierId = null): void
{
    if ($qty <= 0) {
        return;
    }
    if (!$supplierId) {
        $stmt = $conn->prepare("
            SELECT Supplier_ID FROM supplier_inventory
            WHERE Variant_ID = ?
            ORDER BY Quantity DESC, Supplier_ID ASC
            LIMIT 1
        ");
        $stmt->execute([$variantId]);
        $supplierId = $stmt->fetchColumn();
    }

    if (!$supplierId) {
        $stmt = $conn->prepare("
            SELECT act.Supplier_ID FROM activity_details ad
            JOIN activity act ON ad.Activity_ID = act.Activity_ID
            WHERE ad.Variant_ID = ?
              AND act.Supplier_ID IS NOT NULL AND act.Supplier_ID > 0
            ORDER BY act.Activity_ID DESC
            LIMIT 1
        ");
        $stmt->execute([$variantId]);
        $supplierId = $stmt->fetchColumn();
    }
    if (!$supplierId) {
        $stmt = $conn->prepare("
            SELECT Supplier_ID FROM purchase_orders
            WHERE Variant_ID = ? AND Supplier_ID IS NOT NULL AND Supplier_ID > 0
            ORDER BY Purchase_Order_ID DESC
            LIMIT 1
        ");
        $stmt->execute([$variantId]);
        $supplierId = $stmt->fetchColumn();
    }
    if (!$supplierId) {
        return;
    }

    $conn->prepare("
        INSERT INTO supplier_inventory (Variant_ID, Supplier_ID, Quantity)
        VALUES (?, ?, 0)
        ON DUPLICATE KEY UPDATE Quantity = Quantity, Last_Updated = CURRENT_TIMESTAMP
    ")->execute([$variantId, (int) $supplierId]);
    $conn->prepare("
        UPDATE supplier_inventory
        SET Quantity = GREATEST(0, Quantity + ?), Last_Updated = CURRENT_TIMESTAMP
        WHERE Variant_ID = ? AND Supplier_ID = ?
    ")->execute([$qty, $variantId, (int) $supplierId]);
}

// Handle Submission
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['submit_audit'])) {
    $submitted_audit_type = $_POST['audit_type'] ?? $audit_type;

    if (!in_array($submitted_audit_type, ['SOD', 'EOD'], true)) {
        $error_msg = "Invalid audit type.";
    } else if ($submitted_audit_type == 'SOD' && $Role !== 'INVENTORY_STAFF') {
        $error_msg = "Only Inventory Staff can submit the Start of Day (SOD) audit. Please return to the previous page.";
    } else if ($submitted_audit_type == 'EOD' && !$sod_completed) {
        $error_msg = "Cannot submit EOD audit: Start of Day (SOD) audit for " . date('M d, Y', strtotime($audit_date)) . " must be completed first.";
    } else if ($submitted_audit_type == 'SOD' && !$prev_eod_completed) {
        $last_date_str = $last_audit_date ? date('M d, Y', strtotime($last_audit_date)) : 'previous audit day';
        $error_msg = "Cannot submit SOD audit: End of Day (EOD) audit for " . $last_date_str . " must be completed first.";
    } else {
        try {
            $conn->beginTransaction();

            $audit_type = $submitted_audit_type;
            $counts = $_POST['counts']; // [variant_id => count]
            $reasons = $_POST['reasons'] ?? [];
            $status = 'APPROVED';
            $approved_by = null;

            // Insert primary audit record
            $stmt = $conn->prepare("INSERT INTO daily_audits (Audit_Date, Audit_Type, Initiated_By, Approved_By, Status) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$audit_date, $audit_type, $User_id, $approved_by, $status]);
            $audit_id = $conn->lastInsertId();

            foreach ($counts as $variant_id => $counted_qty) {
                $expected_qty = (int) $_POST['expected'][$variant_id];
                $counted_qty = (int) $counted_qty;
                $variance = $counted_qty - $expected_qty;
                $selectedReason = $reasons[$variant_id] ?? '';
                if ($selectedReason === 'Other') {
                    $customReason = trim($_POST['other_reasons'][$variant_id] ?? '');
                    $reason = $customReason !== '' ? $customReason : 'Other';
                } else {
                    $reason = $selectedReason !== '' ? $selectedReason : 'Unspecified';
                }
                $reason = ($variance != 0) ? $reason : null;

                $stmt = $conn->prepare("INSERT INTO audit_details (Audit_ID, Variant_ID, Expected_Qty, Counted_Qty, Variance, Reason) VALUES (?, ?, ?, ?, ?, ?)");
                $stmt->execute([$audit_id, $variant_id, $expected_qty, $counted_qty, $variance, $reason]);

                // ── Reconcile stock when a variance is recorded ─────────────────────────
                // Bring the on-hand inventory in line with the physical count and apply
                // the same delta to the per-supplier ledger so it never drifts from
                // inventory. Shortages are deducted from the supplier(s) holding that
                // variant's stock (largest first); overages are credited to the holder.
                if ($variance != 0) {
                    $conn->prepare("
                        INSERT INTO inventory (Variant_ID, Quantity_In_Stock, Last_Updated)
                        VALUES (?, ?, CURRENT_TIMESTAMP)
                        ON DUPLICATE KEY UPDATE
                            Quantity_In_Stock = VALUES(Quantity_In_Stock),
                            Last_Updated = CURRENT_TIMESTAMP
                    ")->execute([$variant_id, $counted_qty]);

                    $selectedSupplierId = (int) ($_POST['variant_suppliers'][$variant_id] ?? 0);
                    $selectedSupplierId = $selectedSupplierId > 0 ? $selectedSupplierId : null;

                    if ($variance < 0) {
                        auditDeductSupplierLedger($conn, (int) $variant_id, abs($variance), $selectedSupplierId);
                    } else {
                        auditCreditSupplierLedger($conn, (int) $variant_id, $variance, $selectedSupplierId);
                    }

                    // ── Log the change in the activity feed ─────────────────────────────
                    // An overage is recorded as a "Stock Addition" (symmetric to receiving
                    // stock); a shortage is recorded as a "Stock Discrepancy" so it is NOT
                    // reported as DAMAGED. Both carry the variance quantity, the selected
                    // reason, and explicitly note it came from Audit SOD / Audit EOD.
                    $changeNumber = generateActivityNumber($conn);
                    $auditName   = ($audit_type === 'SOD') ? 'SOD' : 'EOD';
                    $auditDateStr = date('M d, Y', strtotime($audit_date));
                    $reasonText  = $reason ?: 'Unspecified';
                    $supName = '';
                    if ($selectedSupplierId) {
                        $nStmt = $conn->prepare("SELECT Supplier_Name FROM supplier WHERE Supplier_ID = ?");
                        $nStmt->execute([$selectedSupplierId]);
                        $supName = (string) $nStmt->fetchColumn();
                    }

                    if ($variance > 0) {
                        $actNote = "[STOCK ADDITION from Audit $auditName] +$variance pc(s) on $auditDateStr."
                            . " Reason: $reasonText."
                            . ($supName !== '' ? " Credited to supplier: $supName." : '');
                        $actType = 'Stock Addition';
                    } else {
                        $actNote = "[STOCK DISCREPANCY from Audit $auditName] $variance pc(s) on $auditDateStr."
                            . " Reason: $reasonText."
                            . ($supName !== '' ? " Supplier: $supName." : '');
                        $actType = 'Stock Discrepancy';
                    }

                    $actStmt = $conn->prepare("
                        INSERT INTO activity (Activity_Type, Activity_Number, Processed_By, Supplier_ID, Status, Notes)
                        VALUES (?, ?, ?, ?, 'COMPLETED', ?)
                    ");
                    $actStmt->execute([$actType, $changeNumber, $User_id, $selectedSupplierId, $actNote]);
                    $actActivityId = $conn->lastInsertId();

                    $conn->prepare("
                        INSERT INTO activity_details (Activity_ID, Variant_ID, Quantity, Previous_Stock, New_Stock, Unit_Price)
                        VALUES (?, ?, ?, ?, ?, 0)
                    ")->execute([$actActivityId, (int) $variant_id, $variance, $expected_qty, $counted_qty]);
                }
            }

            // ── Log audit event to activity feed ────────────────────────────
            $activityNumber = generateActivityNumber($conn);
            $auditNotes = "$audit_type audit submitted for " . date('M d, Y', strtotime($audit_date)) . ". Status: $status.";
            $stmtAct = $conn->prepare("
                INSERT INTO activity (Activity_Type, Activity_Number, Processed_By, Status, Notes)
                VALUES (?, ?, ?, 'COMPLETED', ?)
            ");
            $stmtAct->execute([$audit_type, $activityNumber, $User_id, $auditNotes]);

            $conn->commit();

            $audit_title = ($audit_type === 'SOD') ? 'Start of Day (SOD) Completed!' : 'End of Day (EOD) Completed!';
            $audit_msg = ($audit_type === 'SOD')
                ? "Today's physical inventory count has been recorded. The system is now unlocked for transactions."
                : "End of Day physical count has been recorded. Daily audit cycle is complete.";

            $_SESSION['audit_success'] = [
                'type' => $audit_type,
                'title' => $audit_title,
                'message' => $audit_msg,
                'date' => date('F j, Y', strtotime($audit_date))
            ];
            $_SESSION['success_msg'] = "$audit_type audit submitted successfully! System unlocked.";

            $targetPage = ($_SESSION['Role'] === 'CASHIER') ? 'POS.php' : 'dashboard.php';
            header("Location: " . $targetPage);
            exit;
        } catch (Exception $e) {
            $conn->rollBack();
            $error_msg = "Error: " . $e->getMessage();
        }
    }
}

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title><?php echo ($audit_type === 'SOD' ? 'Start of Day' : 'End of Day'); ?> Inventory Audit</title>
    <link rel="stylesheet" href="style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        .audit-container {
            padding: 24px 30px;
            max-width: 1200px;
            margin: 0 auto;
        }

        .audit-header {
            margin-bottom: 24px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }

        .audit-header .page-title {
            color: var(--text-primary) !important;
            margin: 0 0 6px 0;
            font-size: 1.5rem;
            font-weight: 800;
        }

        .audit-header p.text-secondary {
            color: var(--text-secondary) !important;
            margin: 0;
            font-size: 13px;
        }

        .role-badge {
            padding: 6px 14px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.05em;
            text-transform: uppercase;
            background: rgba(193, 27, 23, 0.12);
            color: var(--accent-primary, #c11b17);
            border: 1px solid rgba(193, 27, 23, 0.25);
        }

        [data-theme='dark'] .role-badge {
            background: rgba(193, 27, 23, 0.2);
            color: #ff8a85;
            border-color: rgba(193, 27, 23, 0.4);
        }

        /* Lock / Notice Messages - Light & Dark Mode Readable */
        .lock-message {
            padding: 16px 20px;
            border-radius: 12px;
            margin-bottom: 24px;
            display: flex;
            align-items: center;
            gap: 15px;
            font-size: 13px;
            line-height: 1.45;
            transform: none !important;
        }

        .lock-message i {
            font-size: 20px;
            flex-shrink: 0;
            display: inline-block !important;
        }

        .lock-message-error {
            background: #fef2f2 !important;
            color: #991b1b !important;
            border: 1px solid #fecaca !important;
        }

        .lock-message-warning {
            background: #fffbeb !important;
            color: #92400e !important;
            border: 1px solid #fde68a !important;
        }

        .lock-message-success {
            background: #f0fdf4 !important;
            color: #166534 !important;
            border: 1px solid #bbf7d0 !important;
        }

        [data-theme='dark'] .lock-message-error {
            background: rgba(239, 68, 68, 0.15) !important;
            color: #fca5a5 !important;
            border: 1px solid rgba(239, 68, 68, 0.35) !important;
        }

        [data-theme='dark'] .lock-message-warning {
            background: rgba(245, 158, 11, 0.15) !important;
            color: #fcd34d !important;
            border: 1px solid rgba(245, 158, 11, 0.35) !important;
        }

        [data-theme='dark'] .lock-message-success {
            background: rgba(16, 185, 129, 0.15) !important;
            color: #6ee7b7 !important;
            border: 1px solid rgba(16, 185, 129, 0.35) !important;
        }

        /* Toolbar */
        .audit-toolbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 14px;
            background: var(--bg-card, #ffffff);
            padding: 10px 16px;
            border-radius: 10px;
            border: 1px solid var(--border-color, #ebedf2);
            transform: none !important;
            position: sticky;
            top: 0;
            z-index: 20;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.06);
        }

        .audit-toolbar span {
            color: var(--text-secondary) !important;
            font-size: 12px;
            font-weight: 500;
        }

        .audit-toolbar span i {
            display: inline-block !important;
        }

        .btn-quick-fill {
            background: #EEEEEE !important;
            border: 1px solid #d4d4d8 !important;
            color: #1a1a1a !important;
            padding: 6px 14px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
            font-family: inherit;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: all 0.2s ease;
            transform: none !important;
        }

        .btn-quick-fill i {
            display: inline-block !important;
        }

        .btn-quick-fill:hover {
            background: #e4e4e7 !important;
            color: #000000 !important;
            transform: none !important;
        }

        [data-theme='dark'] .btn-quick-fill {
            background: #262626 !important;
            border-color: #3f3f46 !important;
            color: #ffffff !important;
        }

        [data-theme='dark'] .btn-quick-fill:hover {
            background: #333333 !important;
            color: #ffffff !important;
        }

        /* Table */
        .audit-table {
            width: 100%;
            border-collapse: collapse;
            background: var(--bg-card, #ffffff);
            border-radius: 12px;
            overflow: hidden;
            box-shadow: none !important;
            border: 1px solid var(--border-color, #ebedf2);
            transform: none !important;
        }

        .audit-table th {
            background: var(--secondary-bg, #f8f9fb);
            padding: 14px 16px;
            text-align: left;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: var(--text-secondary, #5c6873) !important;
            border-bottom: 2px solid var(--border-color, #ebedf2);
            position: sticky;
            top: 66px;
            z-index: 5;
            box-shadow: 0 2px 0 var(--border-color, #ebedf2);
        }

        .main-content > .page-header {
            position: sticky;
            top: 0;
            z-index: 20;
            background: var(--bg-primary) !important;
        }

        .audit-toolbar {
            position: sticky;
            top: var(--audit-toolbar-sticky-top, 60px);
            z-index: 10;
            background: var(--bg-card, #ffffff);
        }

        .audit-table td {
            padding: 14px 16px;
            border-bottom: 1px solid var(--border-color, #ebedf2);
            vertical-align: middle;
            font-size: 13px;
            color: var(--text-primary, #1e293b) !important;
        }

        .audit-table tr {
            transform: none !important;
            transition: background 0.15s ease;
        }

        .audit-table tr:hover {
            transform: none !important;
            background: var(--bg-surface-strong, rgba(0, 0, 0, 0.02));
        }

        .audit-table td strong {
            font-size: 13px;
            font-weight: 600;
            color: var(--text-primary) !important;
            display: block;
            line-height: 1.35;
        }

        .variant-info {
            font-size: 11px;
            color: var(--text-secondary, #718096) !important;
            margin-top: 3px;
            line-height: 1.3;
        }

        .expected-val {
            font-size: 13px;
            font-weight: 700;
            color: var(--text-primary) !important;
        }

        .qty-input {
            width: 85px;
            height: 36px;
            padding: 6px 10px;
            border: 1px solid var(--border-color, #ced4da);
            border-radius: 6px;
            text-align: center;
            font-size: 13px;
            font-weight: 600;
            font-family: inherit;
            background: var(--bg-card, #ffffff);
            color: var(--text-primary, #1e293b) !important;
            box-sizing: border-box;
            transition: border-color 0.2s, box-shadow 0.2s;
        }

        .qty-input:focus {
            outline: none;
            border-color: var(--accent-primary, #c11b17);
            box-shadow: 0 0 0 2px rgba(193, 27, 23, 0.2);
        }

        .btn-match-row {
            height: 36px;
            padding: 0 10px;
            background: #EEEEEE !important;
            border: 1px solid #d4d4d8 !important;
            color: #475569 !important;
            border-radius: 6px;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 12px;
            font-weight: 700;
            transition: all 0.2s ease;
            transform: none !important;
        }

        .btn-match-row i {
            display: inline-block !important;
        }

        .btn-match-row:hover {
            background: rgba(16, 185, 129, 0.15) !important;
            color: #10b981 !important;
            border-color: #10b981 !important;
            transform: none !important;
        }

        [data-theme='dark'] .btn-match-row {
            background: #262626 !important;
            border-color: #3f3f46 !important;
            color: #d4d4d8 !important;
        }

        /* Variance Badges - High Readability */
        .variance-badge {
            padding: 5px 12px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 700;
            display: inline-block;
            min-width: 42px;
            text-align: center;
            line-height: 1.4;
        }

        .variance-pos {
            background: #dcfce7 !important;
            color: #15803d !important;
            border: 1px solid #86efac !important;
        }

        .variance-neg {
            background: #fee2e2 !important;
            color: #b91c1c !important;
            border: 1px solid #fca5a5 !important;
        }

        .variance-zero {
            background: #f1f5f9 !important;
            color: #475569 !important;
            border: 1px solid #cbd5e1 !important;
        }

        [data-theme='dark'] .variance-pos {
            background: rgba(16, 185, 129, 0.2) !important;
            color: #4ade80 !important;
            border: 1px solid rgba(16, 185, 129, 0.4) !important;
        }

        [data-theme='dark'] .variance-neg {
            background: rgba(239, 68, 68, 0.2) !important;
            color: #f87171 !important;
            border: 1px solid rgba(239, 68, 68, 0.4) !important;
        }

        [data-theme='dark'] .variance-zero {
            background: rgba(255, 255, 255, 0.08) !important;
            color: #cbd5e1 !important;
            border: 1px solid rgba(255, 255, 255, 0.16) !important;
        }

        /* Selects */
        .reason-select {
            padding: 6px 10px;
            height: 36px;
            border: 1px solid var(--border-color, #ced4da);
            border-radius: 6px;
            width: 100%;
            max-width: 220px;
            font-size: 12px;
            font-family: inherit;
            background: var(--bg-card, #ffffff);
            color: var(--text-primary, #1e293b) !important;
            box-sizing: border-box;
            transition: border-color 0.2s;
        }

        .reason-select:disabled {
            background: var(--bg-surface-strong, #f1f5f9) !important;
            color: var(--text-secondary, #94a3b8) !important;
            cursor: not-allowed;
            opacity: 0.65;
        }

        .reason-select:enabled {
            cursor: pointer;
        }

        .reason-select:focus {
            outline: none;
            border-color: var(--accent-primary, #c11b17);
        }

        .reason-other-input {
            width: 100%;
            max-width: 220px;
            padding: 6px 10px;
            border-radius: 6px;
            border: 1px solid var(--border-color, #ced4da);
            background: var(--bg-card, #ffffff);
            color: var(--text-primary, #1e293b) !important;
            font-size: 12px;
            box-sizing: border-box;
        }

        /* Submit Area */
        .submit-area {
            margin-top: 24px;
            text-align: right;
        }

        .btn-audit {
            padding: 11px 32px;
            border-radius: 24px;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.2s ease;
            border: none;
            background: var(--accent-gradient, #c11b17) !important;
            color: #ffffff !important;
            box-shadow: 0 2px 8px rgba(193, 27, 23, 0.25);
            transform: none !important;
        }

        .btn-audit:hover {
            background: linear-gradient(135deg, #d42020 0%, #a01010 100%) !important;
            box-shadow: 0 4px 14px rgba(193, 27, 23, 0.35);
            transform: none !important;
        }

        /* Explicit removal of lifting effects across audit elements */
        .audit-container *,
        .audit-table tr,
        .audit-table tr:hover,
        .audit-table td,
        .btn-audit,
        .btn-audit:hover,
        .btn-quick-fill,
        .btn-quick-fill:hover,
        .btn-match-row,
        .btn-match-row:hover {
            transform: none !important;
        }

        /* On narrow screens the toolbar can wrap taller, so only the table
           header stays pinned to avoid any overlap. */
        @media (max-width: 640px) {
            .audit-toolbar {
                position: static;
            }

            .audit-table th {
                top: 0;
            }
        }
    </style>
</head>

<body>
    <?php include 'includes/sidebar.php'; ?>

    <div class="main-content">
        <!-- Page Header -->
        <div class="page-header">
            <div class="header-left">
                <p class="date"><?php echo date('l, F j, Y', strtotime($audit_date)); ?></p>
            </div>
            <h1 class="page-title"><?php echo ($audit_type === 'SOD' ? 'Start of Day' : 'End of Day'); ?> Inventory Audit</h1>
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

        <div class="audit-container">
            <?php if (isset($error_msg)): ?>
                <div class="lock-message lock-message-error">
                    <i class="fas fa-exclamation-circle"></i>
                    <div>
                        <strong>Error:</strong> <?php echo htmlspecialchars($error_msg); ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($audit_type == 'EOD' && !$sod_completed): ?>
                <div class="lock-message lock-message-warning">
                    <i class="fas fa-lock"></i>
                    <div>
                        <strong>Action Required:</strong> Start of Day (SOD) must be completed before
                        performing End of Day (EOD).
                    </div>
                </div>
            <?php elseif ($non_inventory_sod_block): ?>
                <div class="lock-message lock-message-warning">
                    <i class="fas fa-lock"></i>
                    <div>
                        <strong>Validation:</strong> Inventory Staff is required to complete the Start of Day (SOD).
                        Admins and Cashiers are not allowed to open or continue this SOD page directly.
                        <div style="margin-top: 10px;">
                            <button type="button" class="btn btn-sm btn-secondary"
                                onclick="window.location.href = <?php echo json_encode($previous_page ?: 'dashboard.php'); ?>;"
                                style="padding:6px 16px; border-radius:20px; color:#fff; display:inline-block; font-size:12px; font-weight:600; border:none; transform:none !important;">
                                <i class="fas fa-arrow-left" style="margin-right:4px;"></i> Back
                            </button>
                        </div>
                    </div>
                </div>
            <?php elseif ($audit_type == 'SOD' && !$prev_eod_completed): ?>
                <div class="lock-message lock-message-warning">
                    <i class="fas fa-lock"></i>
                    <div>
                        <strong>Action Required:</strong> End of Day (EOD) audit for the previous audit date
                        (<?php echo date('F j, Y', strtotime($last_audit_date)); ?>) must be completed before
                        performing Start of Day (SOD).
                        <div style="margin-top: 10px;">
                            <a href="audit.php?type=EOD&date=<?php echo urlencode($last_audit_date); ?>"
                                class="btn btn-sm btn-primary"
                                style="text-decoration:none; padding:6px 16px; border-radius:20px; color:#fff; display:inline-block; font-size:12px; font-weight:600; transform:none !important;">
                                <i class="fas fa-clipboard-check" style="margin-right:4px;"></i> Perform EOD for
                                <?php echo date('M d, Y', strtotime($last_audit_date)); ?>
                            </a>
                        </div>
                    </div>
                </div>
            <?php elseif ($existing_audit): ?>
                <div style="padding: 36px 20px; text-align: center; color: var(--text-primary); max-width: 600px; margin: 40px auto;">
                    <i class="fas fa-circle-check" style="font-size: 3rem; color: #10b981; margin-bottom: 16px; display: inline-block;"></i>
                    <h2 style="margin: 0 0 8px; font-size: 1.3rem; font-weight: 700; color: var(--text-primary);"><?php echo $audit_type; ?> Audit Completed</h2>
                    <p style="margin: 0 0 6px; color: var(--text-secondary); font-size: 0.95rem;">
                        <?php echo $audit_type; ?> for today has already been submitted (Status: <strong><?php echo htmlspecialchars($existing_audit['Status']); ?></strong>).
                    </p>
                    <p style="margin: 0; color: var(--text-secondary); font-size: 0.88rem;">
                        Initiated by: <strong><?php echo htmlspecialchars(trim($existing_audit['Initiated_By_Name'] ?? '') ?: 'Unknown user'); ?></strong>
                    </p>
                </div>
            <?php else: ?>
                <form method="POST" id="auditForm">
                    <input type="hidden" name="audit_type" value="<?php echo $audit_type; ?>">

                    <div class="audit-toolbar">
                        <span style="font-size: 12px; color: var(--text-secondary);">
                            <i class="fas fa-info-circle"></i> Enter physical counts below or use quick match options.
                        </span>
                        <button type="button" class="btn-quick-fill" onclick="fillAllExpected()"
                            title="Set Actual Count equal to Expected Qty for all products">
                            <i class="fas fa-check-double"></i> Match All Expected
                        </button>
                    </div>

                    <table class="audit-table">
                            <thead>
                                <tr>
                                    <th>Product Details</th>
                                    <th>Expected Qty</th>
                                    <th>Actual Count</th>
                                    <th>Variance</th>
                                    <th>Suppliers (Stock)</th>
                                    <th>Reason (if Variance exists)</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($products as $p): ?>
                                <tr data-variant-id="<?php echo $p['Variant_ID']; ?>">
                                    <td>
                                        <strong><?php echo htmlspecialchars($p['Brand'] . ' ' . $p['Product_Name']); ?></strong>
                                        <div class="variant-info">
                                            Size: <?php echo htmlspecialchars($p['Size']); ?> | Color:
                                            <?php echo htmlspecialchars($p['Color_Name']); ?>
                                        </div>
                                    </td>
                                    <td>
                                        <input type="hidden" name="expected[<?php echo $p['Variant_ID']; ?>]"
                                            value="<?php echo $p['Expected_Qty']; ?>">
                                        <span class="expected-val"><?php echo $p['Expected_Qty']; ?></span>
                                    </td>
                                    <td>
                                        <div style="display: flex; align-items: center; gap: 6px;">
                                            <input type="number" name="counts[<?php echo $p['Variant_ID']; ?>]"
                                                class="qty-input count-field" min="0" required
                                                data-expected="<?php echo $p['Expected_Qty']; ?>"
                                                onchange="calculateVariance(this)" oninput="calculateVariance(this)">
                                            <button type="button" class="btn-match-row" onclick="matchRowExpected(this)"
                                                title="Match Expected Qty (<?php echo $p['Expected_Qty']; ?>)">
                                                <i class="fas fa-equals"></i>
                                            </button>
                                        </div>
                                    </td>
                                    <td>
                                        <span class="variance-badge variance-zero">0</span>
                                    </td>
                                    <td>
                                        <select name="variant_suppliers[<?php echo $p['Variant_ID']; ?>]"
                                            class="reason-select supplier-select"
                                            data-variant-id="<?php echo $p['Variant_ID']; ?>" disabled>
                                            <option value="">-- Select Supplier --</option>
                                            <?php if (!empty($p['suppliers'])): ?>
                                                <?php foreach ($p['suppliers'] as $sup): ?>
                                                    <option value="<?php echo (int) $sup['Supplier_ID']; ?>" data-qty="<?php echo (int) $sup['Quantity']; ?>">
                                                        <?php echo htmlspecialchars($sup['Supplier_Name']); ?> (<?php echo (int) $sup['Quantity']; ?>)
                                                    </option>
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <option value="">-- No supplier on record --</option>
                                            <?php endif; ?>
                                        </select>
                                        
                                    </td>
                                    <td>
<select name="reasons[<?php echo $p['Variant_ID']; ?>]" class="reason-select reason-pick" disabled
                                            onchange="updateReasonInput(this)">
                                            <option value="">-- No Variance --</option>
                                            <option value="Damaged">Damaged</option>
                                            <option value="Lost">Lost</option>
                                            <option value="Miscount">Miscount</option>
                                            <option value="Theft">Theft</option>
                                            <option value="System Error">System Error</option>
                                            <option value="Other">Other (Special Reason)</option>
                                        </select>
                                        <input type="text" name="other_reasons[<?php echo $p['Variant_ID']; ?>]"
                                            class="reason-other-input" maxlength="255"
                                            placeholder="Please specify the reason..."
                                            style="display:none; margin-top:5px;" disabled>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                    </table>

                    <div class="submit-area">
                        <button type="submit" name="submit_audit" class="btn-audit btn-primary">
                            Submit <?php echo ($audit_type === 'SOD' ? 'Start of Day' : 'End of Day'); ?> Audit
                        </button>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <script>
        function updateAuditStickyOffsets() {
            const pageHeader = document.querySelector('.main-content > .page-header');
            const auditToolbar = document.querySelector('#auditForm .audit-toolbar');
            if (!pageHeader || !auditToolbar) return;

            const pageHeaderHeight = pageHeader.getBoundingClientRect().height;
            const toolbarHeight = auditToolbar.getBoundingClientRect().height;
            const toolbarMarginBottom = parseFloat(getComputedStyle(auditToolbar).marginBottom) || 0;

            document.documentElement.style.setProperty('--audit-toolbar-sticky-top', pageHeaderHeight + 'px');
            document.documentElement.style.setProperty(
                '--audit-table-sticky-top',
                (pageHeaderHeight + toolbarHeight + toolbarMarginBottom) + 'px'
            );
        }

        updateAuditStickyOffsets();
        window.addEventListener('resize', updateAuditStickyOffsets);

        function calculateVariance(input) {
            // A physical count can never be negative.
            if (input.value !== '' && parseInt(input.value) < 0) {
                input.value = '0';
            }

            const row = input.closest('tr');
            const expected = parseInt(input.dataset.expected);
            const actual = parseInt(input.value) || 0;
            const variance = actual - expected;

            const badge = row.querySelector('.variance-badge');
            const select = row.querySelector('.reason-pick');
            const supSelect = row.querySelector('.supplier-select');

            badge.textContent = (variance > 0 ? '+' : '') + variance;

            if (variance === 0) {
                badge.className = 'variance-badge variance-zero';
                select.disabled = true;
                select.value = '';
                select.required = false;
                if (supSelect) {
                    supSelect.disabled = true;
                    supSelect.value = '';
                    supSelect.required = false;
                }
                updateReasonInput(select);
            } else {
                badge.className = 'variance-badge ' + (variance > 0 ? 'variance-pos' : 'variance-neg');
                select.disabled = false;
                select.required = true;
                if (select.value === '') {
                    select.options[0].textContent = '-- Select Reason --';
                }
                updateReasonInput(select);
                updateSupplierSelect(supSelect, variance);
            }
        }

        function updateReasonInput(select) {
            if (!select) return;
            const row = select.closest('tr');
            const input = row ? row.querySelector('.reason-other-input') : null;
            if (!input) return;
            const isOther = select.value === 'Other';
            input.style.display = isOther ? 'block' : 'none';
            input.disabled = !isOther;
            input.required = isOther;
            if (!isOther) {
                input.value = '';
            }
        }

        function updateSupplierSelect(supSelect, variance) {
            if (!supSelect) return;

            // Overage: every supplier on record is a valid credit target.
            // Shortage: only suppliers that actually hold stock are selectable.
            let options = [];
            for (let i = 0; i < supSelect.options.length; i++) {
                const opt = supSelect.options[i];
                if (opt.value === '') continue;
                const qty = parseInt(opt.dataset.qty) || 0;
                const available = variance > 0 || qty > 0;
                opt.disabled = !available;
                if (available) options.push(opt);
            }

            if (options.length === 0) {
                supSelect.disabled = true;
                supSelect.value = '';
                supSelect.required = false;
                return;
            }

            supSelect.disabled = false;
            supSelect.required = true;
            const current = supSelect.value;
            if (!current || supSelect.options[supSelect.selectedIndex].disabled) {
                supSelect.value = options[0].value;
            }
        }

        function matchRowExpected(btn) {
            const row = btn.closest('tr');
            const input = row.querySelector('.count-field');
            if (input) {
                input.value = input.dataset.expected;
                calculateVariance(input);
            }
        }

        function fillAllExpected() {
            const inputs = document.querySelectorAll('.count-field');
            inputs.forEach(input => {
                input.value = input.dataset.expected;
                calculateVariance(input);
            });
        }

        document.getElementById('auditForm').addEventListener('submit', function (e) {
            // Double check all fields
            const counts = document.querySelectorAll('.count-field');
            let allCounted = true;

            counts.forEach(f => {
                if (f.value === '' || parseInt(f.value) < 0) allCounted = false;
            });

            if (!allCounted) {
                e.preventDefault();
                alert('Please enter a valid non-negative count for all items before submitting.');
            }
        });
    </script>
</body>

</html>