<?php
session_start();
require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

checkAccess(['INVENTORY_STAFF', 'CASHIER']);

$User_id = $_SESSION['User_id'];
$Username = $_SESSION['Username'];
$Role = $_SESSION['Role'];
$First_Name = $_SESSION['First_Name'];
$Last_Name = $_SESSION['Last_Name'];

$today = date('Y-m-d');
$audit_type = $_GET['type'] ?? 'SOD'; // Default to SOD

if (!in_array($audit_type, ['SOD', 'EOD'])) {
    $audit_type = 'SOD';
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

// Handle Submission
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['submit_audit'])) {
    $submitted_audit_type = $_POST['audit_type'] ?? $audit_type;

    if (!in_array($submitted_audit_type, ['SOD', 'EOD'], true)) {
        $error_msg = "Invalid audit type.";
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
                $variance = (int) $counted_qty - $expected_qty;
                $reason = ($variance != 0) ? ($reasons[$variant_id] ?? 'Unspecified') : null;

                $stmt = $conn->prepare("INSERT INTO audit_details (Audit_ID, Variant_ID, Expected_Qty, Counted_Qty, Variance, Reason) VALUES (?, ?, ?, ?, ?, ?)");
                $stmt->execute([$audit_id, $variant_id, $expected_qty, $counted_qty, $variance, $reason]);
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
            $_SESSION['success_msg'] = "Audit submitted successfully! System unlocked.";
            header("Location: dashboard.php");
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
    <title><?php echo $audit_type; ?> Inventory Audit</title>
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

        .audit-table {
            width: 100%;
            border-collapse: collapse;
            background: var(--bg-card, #ffffff);
            border-radius: 12px;
            overflow: hidden;
            box-shadow: var(--shadow-md, 0 4px 15px rgba(0, 0, 0, 0.05));
            border: 1px solid var(--border-color, #ebedf2);
        }

        .audit-table th {
            background: var(--bg-surface-strong, #f8f9fb);
            padding: 14px 16px;
            text-align: left;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            color: var(--text-secondary, #5c6873);
            border-bottom: 2px solid var(--border-color, #ebedf2);
        }

        .audit-table td {
            padding: 14px 16px;
            border-bottom: 1px solid var(--border-color, #ebedf2);
            vertical-align: middle;
            font-size: 13px;
            color: var(--text-primary, #1e293b);
        }

        .audit-table td strong {
            font-size: 13px;
            font-weight: 600;
            color: var(--text-primary);
            display: block;
            line-height: 1.35;
        }

        .variant-info {
            font-size: 11px;
            color: var(--text-secondary, #718096);
            margin-top: 3px;
            line-height: 1.3;
        }

        .expected-val {
            font-size: 13px;
            font-weight: 600;
            color: var(--text-primary);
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
            color: var(--text-primary, #1e293b);
            box-sizing: border-box;
            transition: border-color 0.2s, box-shadow 0.2s;
        }

        .qty-input:focus {
            outline: none;
            border-color: var(--accent-primary, #c11b17);
            box-shadow: 0 0 0 2px rgba(193, 27, 23, 0.2);
        }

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
            background: rgba(16, 185, 129, 0.15);
            color: #10b981;
            border: 1px solid rgba(16, 185, 129, 0.3);
        }

        .variance-neg {
            background: rgba(239, 68, 68, 0.15);
            color: #ef4444;
            border: 1px solid rgba(239, 68, 68, 0.3);
        }

        .variance-zero {
            background: var(--bg-surface-strong, #f8f9fb);
            color: var(--text-secondary, #718096);
            border: 1px solid var(--border-color, #e2e8f0);
        }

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
            color: var(--text-primary, #1e293b);
            box-sizing: border-box;
            transition: border-color 0.2s;
        }

        .reason-select:enabled {
            cursor: pointer;
        }

        .reason-select:focus {
            outline: none;
            border-color: var(--accent-primary, #c11b17);
        }

        .submit-area {
            margin-top: 30px;
            text-align: right;
        }

        .btn-audit {
            padding: 12px 30px;
            border-radius: 8px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.2s;
            border: none;
        }

        .btn-primary {
            background: var(--accent-primary, #c11b17);
            color: #fff;
        }

        .btn-primary:hover {
            opacity: 0.9;
        }

        .lock-message {
            background: rgba(239, 68, 68, 0.1);
            color: #ef4444;
            padding: 18px 20px;
            border-radius: 12px;
            border: 1px solid rgba(239, 68, 68, 0.3);
            margin-bottom: 24px;
            display: flex;
            align-items: center;
            gap: 15px;
            font-size: 13px;
        }

        .lock-message i {
            font-size: 22px;
        }

        .variant-info {
            font-size: 11px;
            color: var(--text-secondary, #718096);
            margin-top: 3px;
            line-height: 1.3;
        }
    </style>
</head>

<body>
    <?php include 'includes/sidebar.php'; ?>

    <div class="main-content">
        <div class="audit-container">
            <div class="audit-header">
                <div>
                    <h1 class="page-title"><?php echo $audit_type; ?> Inventory Audit</h1>
                    <p class="text-secondary"><?php echo date('l, F j, Y', strtotime($audit_date)); ?> • Initiated by:
                        <?php echo htmlspecialchars($First_Name . ' ' . $Last_Name); ?>
                    </p>
                </div>
                <div class="role-badge <?php echo strtolower($Role); ?>"><?php echo $Role; ?></div>
            </div>

            <?php if (isset($error_msg)): ?>
                <div class="lock-message"
                    style="background: #fff5f5; color: #c53030; border-color: #feb2b2; margin-bottom: 20px;">
                    <i class="fas fa-exclamation-circle"></i>
                    <div>
                        <strong>Error:</strong> <?php echo htmlspecialchars($error_msg); ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($audit_type == 'EOD' && !$sod_completed): ?>
                <div class="lock-message">
                    <i class="fas fa-lock"></i>
                    <div>
                        <strong>Action Required:</strong> Start of Day (SOD) must be completed before
                        performing End of Day (EOD).
                    </div>
                </div>
            <?php elseif ($audit_type == 'SOD' && !$prev_eod_completed): ?>
                <div class="lock-message">
                    <i class="fas fa-lock"></i>
                    <div>
                        <strong>Action Required:</strong> End of Day (EOD) audit for the previous audit date
                        (<?php echo date('F j, Y', strtotime($last_audit_date)); ?>) must be completed before
                        performing Start of Day (SOD).
                        <div style="margin-top: 10px;">
                            <a href="audit.php?type=EOD&date=<?php echo urlencode($last_audit_date); ?>"
                                class="btn btn-sm btn-primary"
                                style="text-decoration:none; padding:6px 14px; border-radius:6px; color:#fff; display:inline-block; font-size:13px; font-weight:600;">
                                <i class="fas fa-clipboard-check" style="margin-right:4px;"></i> Perform EOD for
                                <?php echo date('M d, Y', strtotime($last_audit_date)); ?>
                            </a>
                        </div>
                    </div>
                </div>
            <?php elseif ($existing_audit): ?>
                <div class="lock-message" style="background: #e6fffa; color: #2e7d32; border-color: #b2f5ea;">
                    <i class="fas fa-check-circle"></i>
                    <div>
                        <strong>Completed:</strong> <?php echo $audit_type; ?> for today has already been submitted (Status:
                        <?php echo htmlspecialchars($existing_audit['Status']); ?>).
                        <br><strong>Initiated by:</strong>
                        <?php echo htmlspecialchars(trim($existing_audit['Initiated_By_Name'] ?? '') ?: 'Unknown user'); ?>
                    </div>
                </div>
            <?php else: ?>
                <form method="POST" id="auditForm">
                    <input type="hidden" name="audit_type" value="<?php echo $audit_type; ?>">

                    <table class="audit-table">
                        <thead>
                            <tr>
                                <th>Product Details</th>
                                <th>Expected Qty</th>
                                <th>Actual Count</th>
                                <th>Variance</th>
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
                                        <input type="number" name="counts[<?php echo $p['Variant_ID']; ?>]"
                                            class="qty-input count-field" min="0" required
                                            data-expected="<?php echo $p['Expected_Qty']; ?>"
                                            onchange="calculateVariance(this)">
                                    </td>
                                    <td>
                                        <span class="variance-badge variance-zero">0</span>
                                    </td>
                                    <td>
                                        <select name="reasons[<?php echo $p['Variant_ID']; ?>]" class="reason-select" disabled>
                                            <option value="">-- No Variance --</option>
                                            <option value="Damaged">Damaged</option>
                                            <option value="Lost">Lost</option>
                                            <option value="Miscount">Miscount</option>
                                            <option value="Theft">Theft</option>
                                            <option value="System Error">System Error</option>
                                            <option value="Other">Other (Special Reason)</option>
                                        </select>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>

                    <div class="submit-area">
                        <button type="submit" name="submit_audit" class="btn-audit btn-primary">
                            Submit <?php echo $audit_type; ?> Audit
                        </button>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <script>
        function calculateVariance(input) {
            const row = input.closest('tr');
            const expected = parseInt(input.dataset.expected);
            const actual = parseInt(input.value) || 0;
            const variance = actual - expected;

            const badge = row.querySelector('.variance-badge');
            const select = row.querySelector('.reason-select');

            badge.textContent = (variance > 0 ? '+' : '') + variance;

            if (variance === 0) {
                badge.className = 'variance-badge variance-zero';
                select.disabled = true;
                select.value = '';
                select.required = false;
            } else {
                badge.className = 'variance-badge ' + (variance > 0 ? 'variance-pos' : 'variance-neg');
                select.disabled = false;
                select.required = true;
                if (select.value === '') {
                    select.options[0].textContent = '-- Select Reason --';
                }
            }
        }

        document.getElementById('auditForm').addEventListener('submit', function (e) {
            // Double check all fields
            const counts = document.querySelectorAll('.count-field');
            let allCounted = true;

            counts.forEach(f => {
                if (f.value === '') allCounted = false;
            });

            if (!allCounted) {
                e.preventDefault();
                alert('Please count all items before submitting.');
            }
    });
    </script>
</body>

</html>