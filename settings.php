<?php
session_start();
require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

if (!isset($_SESSION['User_id'])) {
    header("Location: login.php");
    exit;
}

checkAccess(['ADMIN']);
$Role = $_SESSION['Role'] ?? 'CASHIER';
$Full_Name = ($_SESSION['First_Name'] ?? '') . ' ' . ($_SESSION['Last_Name'] ?? '');

$success = $_GET['success'] ?? '';
$error = $_GET['error'] ?? '';

$allowedSections = [
    'store_pos' => 'Store & POS Setup',
    'backup_restore' => 'Backup & Restore Data',
    'account_qr' => 'Account & QR Payments'
];
$activeSection = $_GET['section'] ?? '';
if (!array_key_exists($activeSection, $allowedSections)) {
    $activeSection = 'store_pos';
}

function quoteSqlIdentifier($identifier)
{
    return '`' . str_replace('`', '``', $identifier) . '`';
}

function generateDatabaseBackup(PDO $conn)
{
    $tables = $conn->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    $sql = "-- Kicks on the South Database Backup\n";
    $sql .= "-- Generated: " . date('Y-m-d H:i:s') . "\n\n";
    $sql .= "SET FOREIGN_KEY_CHECKS=0;\n\n";

    foreach ($tables as $table) {
        $quotedTable = quoteSqlIdentifier($table);
        $create = $conn->query("SHOW CREATE TABLE $quotedTable")->fetch(PDO::FETCH_ASSOC);
        $createSql = $create['Create Table'] ?? $create['Create View'] ?? null;

        if ($createSql === null) {
            throw new RuntimeException("Unable to read the structure of table: $table");
        }

        $sql .= "DROP TABLE IF EXISTS $quotedTable;\n";
        $sql .= rtrim($createSql, " ;\r\n") . ";\n\n";

        $rows = $conn->query("SELECT * FROM $quotedTable")->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) {
            continue;
        }

        $sql .= "INSERT INTO $quotedTable VALUES\n";
        $insertRows = [];
        foreach ($rows as $row) {
            $values = [];
            foreach ($row as $value) {
                $values[] = $value === null ? 'NULL' : $conn->quote($value);
            }
            $insertRows[] = '(' . implode(', ', $values) . ')';
        }
        $sql .= implode(",\n", $insertRows) . ";\n\n";
    }

    return $sql . "SET FOREIGN_KEY_CHECKS=1;\n";
}

function saveDatabaseBackup(PDO $conn, $filename)
{
    $backupDirectory = __DIR__ . DIRECTORY_SEPARATOR . 'backups';
    if (!is_dir($backupDirectory) && !mkdir($backupDirectory, 0700, true) && !is_dir($backupDirectory)) {
        throw new RuntimeException('Unable to create the backup directory.');
    }

    $backupPath = $backupDirectory . DIRECTORY_SEPARATOR . $filename;
    $sql = generateDatabaseBackup($conn);
    $bytesWritten = file_put_contents($backupPath, $sql, LOCK_EX);
    if ($bytesWritten === false || $bytesWritten !== strlen($sql) || filesize($backupPath) === 0) {
        throw new RuntimeException('Unable to write the backup file.');
    }

    return $backupPath;
}

function splitSqlStatements($sqlContent)
{
    $statements = [];
    $statement = '';
    $length = strlen($sqlContent);
    $quote = null;
    $inLineComment = false;
    $inBlockComment = false;

    for ($i = 0; $i < $length; $i++) {
        $char = $sqlContent[$i];
        $next = $i + 1 < $length ? $sqlContent[$i + 1] : '';

        if ($inLineComment) {
            if ($char === "\n" || $char === "\r") {
                $inLineComment = false;
                $statement .= $char;
            }
            continue;
        }

        if ($inBlockComment) {
            if ($char === '*' && $next === '/') {
                $inBlockComment = false;
                $i++;
            }
            continue;
        }

        if ($quote !== null) {
            $statement .= $char;
            if ($char === '\\' && $i + 1 < $length) {
                $statement .= $sqlContent[++$i];
            } elseif ($char === $quote) {
                if ($next === $quote) {
                    $statement .= $sqlContent[++$i];
                } else {
                    $quote = null;
                }
            }
            continue;
        }

        if ($char === '-' && $next === '-' && ($i + 2 >= $length || ctype_space($sqlContent[$i + 2]))) {
            $inLineComment = true;
            $i++;
            continue;
        }
        if ($char === '#') {
            $inLineComment = true;
            continue;
        }
        if ($char === '/' && $next === '*') {
            $inBlockComment = true;
            $i++;
            continue;
        }
        if ($char === "'" || $char === '"' || $char === '`') {
            $quote = $char;
            $statement .= $char;
            continue;
        }
        if ($char === ';') {
            if (trim($statement) !== '') {
                $statements[] = trim($statement);
            }
            $statement = '';
            continue;
        }

        $statement .= $char;
    }

    if (trim($statement) !== '') {
        $statements[] = trim($statement);
    }

    return $statements;
}

// Handle Database Backup
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'backup_db') {
    try {
        $sql = generateDatabaseBackup($conn);

        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="kos_backup_' . date('Ymd_His') . '.sql"');
        header('Content-Length: ' . strlen($sql));
        echo $sql;
        exit;
    } catch (Throwable $e) {
        header("Location: settings.php?error=" . urlencode("Backup failed: " . $e->getMessage()));
        exit;
    }
}

// Handle Database Restore
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'restore_db') {
    $preRestoreBackupPath = null;
    try {
        if (!isset($_FILES['backup_file']) || $_FILES['backup_file']['error'] !== UPLOAD_ERR_OK) {
            throw new Exception("Please upload a valid backup file.");
        }

        $originalFilename = $_FILES['backup_file']['name'] ?? '';
        if (strtolower(pathinfo($originalFilename, PATHINFO_EXTENSION)) !== 'sql') {
            throw new Exception("Only .sql backup files are allowed.");
        }

        $file_tmp = $_FILES['backup_file']['tmp_name'];
        $sql_content = file_get_contents($file_tmp);
        if ($sql_content === false || trim($sql_content) === '') {
            throw new Exception("The uploaded backup file is empty.");
        }

        $preRestoreBackupPath = saveDatabaseBackup($conn, 'pre_restore_backup_' . date('Ymd_His') . '.sql');
        $conn->exec("SET FOREIGN_KEY_CHECKS=0");

        foreach (splitSqlStatements($sql_content) as $query) {
            if (trim($query) === '') {
                continue;
            }
            $conn->exec($query);
        }

        $conn->exec("SET FOREIGN_KEY_CHECKS=1");

        header("Location: settings.php?section=backup_restore&success=" . urlencode("Database restored successfully!"));
        exit;
    } catch (Throwable $e) {
        try {
            $conn->exec("SET FOREIGN_KEY_CHECKS=1");
        } catch (Throwable $ignored) {
        }
        $backupMessage = $preRestoreBackupPath ? " Pre-restore backup preserved." : '';
        header("Location: settings.php?section=backup_restore&error=" . urlencode("Restore failed: " . $e->getMessage() . $backupMessage));
        exit;
    }
}

// Ensure settings table has payment columns
try {
    $existingCols = $conn->query("SHOW COLUMNS FROM settings")->fetchAll(PDO::FETCH_COLUMN);
    $extraCols = [
        'payment_qr_image' => 'VARCHAR(255) NULL',
        'gcash_qr_image' => 'VARCHAR(255) NULL',
        'maya_qr_image' => 'VARCHAR(255) NULL',
        'payment_account_name' => 'VARCHAR(255) NULL',
        'payment_account_number' => 'VARCHAR(50) NULL',
        'gcash_account_name' => 'VARCHAR(255) NULL',
        'gcash_account_number' => 'VARCHAR(50) NULL',
        'maya_account_name' => 'VARCHAR(255) NULL',
        'maya_account_number' => 'VARCHAR(50) NULL'
    ];
    foreach ($extraCols as $col => $type) {
        if (!in_array($col, $existingCols)) {
            $conn->exec("ALTER TABLE settings ADD COLUMN `$col` $type");
        }
    }
    // Seed gcash account fields from payment_account if empty
    $conn->exec("UPDATE settings SET gcash_account_name = payment_account_name WHERE (gcash_account_name IS NULL OR gcash_account_name = '') AND payment_account_name IS NOT NULL AND payment_account_name != ''");
    $conn->exec("UPDATE settings SET gcash_account_number = payment_account_number WHERE (gcash_account_number IS NULL OR gcash_account_number = '') AND payment_account_number IS NOT NULL AND payment_account_number != ''");
} catch (Throwable $ignored) {
}

// Handle Settings Update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_settings') {
    try {
        $conn->beginTransaction();

        // 1. Text & Config Settings
        if (isset($_POST['setting']) && is_array($_POST['setting'])) {
            $allowedKeys = [
                'store_name',
                'store_address',
                'store_contact',
                'theme',
                'receipt_header',
                'receipt_footer',
                'payment_account_name',
                'payment_account_number',
                'gcash_account_name',
                'gcash_account_number',
                'maya_account_name',
                'maya_account_number'
            ];
            foreach ($_POST['setting'] as $key => $value) {
                if (in_array($key, $allowedKeys)) {
                    $stmt = $conn->prepare("UPDATE settings SET `$key` = ? WHERE id = 1");
                    $stmt->execute([trim($value)]);
                }
            }
        }

        // 2. Handle QR Image Uploads & Removals
        $uploadDir = __DIR__ . '/uploads/payment/';
        if (!is_dir($uploadDir)) {
            mkdir($uploadDir, 0755, true);
        }

        $qrMap = [
            'payment_qr_image' => 'qr_code',
            'gcash_qr_image' => 'qr_gcash',
            'maya_qr_image' => 'qr_maya'
        ];

        foreach ($qrMap as $field => $prefix) {
            // Check for explicit image removal
            if (!empty($_POST['remove_' . $field])) {
                $curStmt = $conn->prepare("SELECT `$field` FROM settings WHERE id = 1");
                $curStmt->execute();
                $curFile = $curStmt->fetchColumn();
                if ($curFile && file_exists(__DIR__ . '/' . $curFile)) {
                    @unlink(__DIR__ . '/' . $curFile);
                }
                $conn->prepare("UPDATE settings SET `$field` = NULL WHERE id = 1")->execute();
            }

            // Check for new file upload
            if (isset($_FILES[$field]) && $_FILES[$field]['error'] === UPLOAD_ERR_OK) {
                $tmpName = $_FILES[$field]['tmp_name'];
                $ext = strtolower(pathinfo($_FILES[$field]['name'], PATHINFO_EXTENSION));
                $allowed = ['jpg', 'jpeg', 'png', 'webp', 'gif'];
                if (in_array($ext, $allowed)) {
                    $newFilename = $prefix . '_' . time() . '_' . rand(100, 999) . '.' . $ext;
                    $dest = $uploadDir . $newFilename;
                    if (move_uploaded_file($tmpName, $dest)) {
                        $relPath = 'uploads/payment/' . $newFilename;
                        // Delete previous file if different
                        $prevStmt = $conn->prepare("SELECT `$field` FROM settings WHERE id = 1");
                        $prevStmt->execute();
                        $prevFile = $prevStmt->fetchColumn();
                        if ($prevFile && file_exists(__DIR__ . '/' . $prevFile) && $prevFile !== $relPath) {
                            @unlink(__DIR__ . '/' . $prevFile);
                        }
                        $conn->prepare("UPDATE settings SET `$field` = ? WHERE id = 1")->execute([$relPath]);
                    }
                }
            }
        }

        $conn->commit();
        $targetSection = $_POST['active_section'] ?? 'store_pos';
        if (!array_key_exists($targetSection, $allowedSections)) {
            $targetSection = 'store_pos';
        }
        header("Location: settings.php?section=" . urlencode($targetSection) . "&success=" . urlencode("Settings and QR payment photos updated successfully!"));
        exit;
    } catch (Throwable $e) {
        if ($conn->inTransaction())
            $conn->rollBack();
        $targetSection = $_POST['active_section'] ?? 'store_pos';
        if (!array_key_exists($targetSection, $allowedSections)) {
            $targetSection = 'store_pos';
        }
        header("Location: settings.php?section=" . urlencode($targetSection) . "&error=" . urlencode("Error updating settings: " . $e->getMessage()));
        exit;
    }
}

// Fetch Settings
try {
    $settings = $conn->query("SELECT * FROM settings WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    if (!$settings) {
        // Initialize if empty
        $conn->exec("INSERT INTO settings (store_name) VALUES ('Kicks on the South')");
        $settings = $conn->query("SELECT * FROM settings WHERE id = 1")->fetch(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
    $settings = [];
}

$gcashQrSrc = !empty($settings['gcash_qr_image']) ? getPublicFileUrl($settings['gcash_qr_image'], $_SERVER['SCRIPT_NAME'] ?? '/') : '';
$mayaQrSrc = !empty($settings['maya_qr_image']) ? getPublicFileUrl($settings['maya_qr_image'], $_SERVER['SCRIPT_NAME'] ?? '/') : '';
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>Settings | Kicks on the South</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="style.css">
    <style>
        /* Container-free, compact settings layout */
        .settings-section-view {
            background: transparent !important;
            border: none !important;
            box-shadow: none !important;
            padding: 0 !important;
            margin: 0 0 24px 0 !important;
        }

        .settings-section-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 12px;
            margin-bottom: 20px;
            padding-bottom: 12px;
            border-bottom: 1px solid var(--border-color);
        }

        .settings-section-title {
            font-size: 1.15rem;
            font-weight: 700;
            color: var(--text-primary);
            margin: 0;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .settings-section-desc {
            font-size: 12.5px;
            color: var(--text-secondary);
            margin: 4px 0 0 0;
            line-height: 1.4;
        }

        .settings-compact-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(360px, 1fr));
            gap: 28px;
            align-items: start;
        }

        .settings-pos-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(440px, 1fr));
            gap: 20px;
            align-items: start;
            width: 100%;
        }

        .settings-group-col {
            display: flex;
            flex-direction: column;
            gap: 14px;
        }

        .settings-sub-title {
            font-size: 0.95rem;
            font-weight: 700;
            color: var(--text-primary);
            margin: 0 0 4px 0;
            display: flex;
            align-items: center;
            gap: 8px;
            padding-bottom: 8px;
            border-bottom: 1px solid var(--border-color);
        }

        .settings-field {
            display: flex;
            flex-direction: column;
            gap: 5px;
        }

        .settings-field label {
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-secondary);
            margin: 0;
            line-height: 1.2;
        }

        [data-theme='dark'] .settings-field label {
            color: #aaaaaa;
        }

        .settings-field input[type="text"],
        .settings-field input[type="file"],
        .settings-field textarea {
            width: 100%;
            box-sizing: border-box;
            border: 1px solid var(--border-color);
            background: var(--bg-card);
            color: var(--text-primary);
            border-radius: 20px;
            padding: 8px 14px;
            font-size: 12.5px;
            font-weight: 500;
            font-family: inherit;
            transition: border-color 0.2s ease, box-shadow 0.2s ease;
        }

        .settings-field textarea {
            border-radius: 12px;
            min-height: 54px;
            max-height: 85px;
            resize: vertical;
        }

        .settings-field input[type="text"]:focus,
        .settings-field textarea:focus {
            outline: none;
            border-color: var(--accent-primary, #c11b17);
            box-shadow: 0 0 0 2px rgba(193, 27, 23, 0.15);
        }

        [data-theme='dark'] .settings-field input[type="text"]:focus,
        [data-theme='dark'] .settings-field textarea:focus {
            border-color: #ff5252;
            box-shadow: 0 0 0 2px rgba(255, 82, 82, 0.25);
        }

        .settings-field small {
            font-size: 11px;
            color: var(--text-secondary);
            line-height: 1.3;
        }

        .settings-btn-pill {
            height: 38px;
            min-height: 38px;
            padding: 0 22px;
            font-family: 'Jakarta Sans', inherit !important;
            font-size: 12.5px;
            font-weight: 700;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            border-radius: 24px !important;
            cursor: pointer;
            text-decoration: none;
            white-space: nowrap;
            transition: all 0.2s ease;
        }

        .btn-backup-dropdown-match {
            background: #EEEEEE !important;
            border: 1.30px solid #E5E4E2 !important;
            border-radius: 20px !important;
            color: #000000 !important;
            font-family: 'Jakarta Sans', inherit !important;
            font-size: 13px !important;
            font-weight: 700 !important;
            height: 38px !important;
            padding: 0 18px !important;
            display: inline-flex !important;
            align-items: center !important;
            gap: 8px !important;
            cursor: pointer !important;
            text-decoration: none !important;
            white-space: nowrap !important;
            transform: none !important;
            box-shadow: none !important;
            transition: background-color 0.18s ease, border-color 0.18s ease, color 0.18s ease !important;
        }

        .btn-backup-dropdown-match:hover,
        .btn-backup-dropdown-match:focus {
            background: #E0E0E0 !important;
            border-color: #D6D5D3 !important;
            color: #000000 !important;
            transform: none !important;
            box-shadow: none !important;
        }

        [data-theme='dark'] .btn-backup-dropdown-match {
            background: #262626 !important;
            border-color: #383838 !important;
            color: #ffffff !important;
        }

        [data-theme='dark'] .btn-backup-dropdown-match:hover,
        [data-theme='dark'] .btn-backup-dropdown-match:focus {
            background: #333333 !important;
            border-color: #484848 !important;
            color: #ffffff !important;
            transform: none !important;
            box-shadow: none !important;
        }

        .btn-restore-dark-match {
            background: #353535 !important;
            border: 1.30px solid #484848 !important;
            border-radius: 20px !important;
            color: #ffffff !important;
            font-family: 'Jakarta Sans', inherit !important;
            font-size: 13px !important;
            font-weight: 700 !important;
            height: 38px !important;
            padding: 0 18px !important;
            display: inline-flex !important;
            align-items: center !important;
            gap: 8px !important;
            cursor: pointer !important;
            text-decoration: none !important;
            white-space: nowrap !important;
            transform: none !important;
            box-shadow: none !important;
            transition: background-color 0.18s ease, border-color 0.18s ease !important;
        }

        .btn-restore-dark-match:hover,
        .btn-restore-dark-match:focus {
            background: #444444 !important;
            border-color: #585858 !important;
            color: #ffffff !important;
            transform: none !important;
            box-shadow: none !important;
        }

        .qr-preview-box {
            width: 104px;
            height: 104px;
            border-radius: 12px;
            border: 1px dashed var(--border-color);
            background: var(--bg-card);
            display: flex;
            align-items: center;
            justify-content: center;
            overflow: hidden;
            flex-shrink: 0;
        }

        .qr-preview-box img {
            max-width: 100%;
            max-height: 100%;
            object-fit: contain;
        }

        .settings-warning-box {
            display: flex;
            align-items: flex-start;
            gap: 8px;
            padding: 10px 14px;
            background: rgba(239, 68, 68, 0.08);
            border: 1px solid rgba(239, 68, 68, 0.18);
            border-radius: 8px;
            font-size: 12px;
            color: var(--text-primary);
            line-height: 1.4;
        }

        @media (max-width: 768px) {
            .settings-compact-grid,
            .settings-pos-grid {
                grid-template-columns: 1fr;
                gap: 20px;
            }
            .settings-section-header {
                flex-direction: column;
                align-items: flex-start;
            }
        }
    </style>
</head>

<body class="settings-page">
    <?php include 'includes/sidebar.php'; ?>

    <div class="main-content">
        <div class="page-header">
            <div class="header-left">
                <div class="header-category-filter-wrap">
                    <span class="header-category-text">Select Section</span>
                    <div class="header-category-select-box" onclick="const sel=document.getElementById('settingsSectionDropdown'); if(event.target!==sel){ try{ if(typeof sel.showPicker==='function') sel.showPicker(); else { sel.focus(); } }catch(e){ sel.focus(); } }">
                        <select class="header-category-select" id="settingsSectionDropdown" onchange="switchSettingsSection(this.value);" aria-label="Select Section">
                            <option value="store_pos" <?php echo ($activeSection === 'store_pos') ? 'selected' : ''; ?>>Store &amp; POS Setup</option>
                            <option value="backup_restore" <?php echo ($activeSection === 'backup_restore') ? 'selected' : ''; ?>>Backup &amp; Restore Data</option>
                            <option value="account_qr" <?php echo ($activeSection === 'account_qr') ? 'selected' : ''; ?>>Account &amp; QR Payments</option>
                        </select>
                        <svg class="header-category-dropdown-arrow" xmlns="http://www.w3.org/2000/svg" height="18px" viewBox="0 -960 960 960" width="18px" fill="currentColor">
                            <path d="M480-360 280-560h400L480-360Z"/>
                        </svg>
                    </div>
                </div>
            </div>
            <h1 class="page-title">General Settings</h1>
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
            <div class="alert alert-success"
                style="margin: 0 0 20px 0; padding: 12px 20px; border-radius: 8px; font-weight: 500; display: flex; align-items: center; gap: 10px;">
                <i class="fas fa-check-circle"></i>
                <span><?php echo htmlspecialchars($success); ?></span>
            </div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="alert alert-error"
                style="margin: 0 0 20px 0; padding: 12px 20px; border-radius: 8px; font-weight: 500; display: flex; align-items: center; gap: 10px;">
                <i class="fas fa-exclamation-circle"></i>
                <span><?php echo htmlspecialchars($error); ?></span>
            </div>
        <?php endif; ?>

        <!-- Hidden Backup and Restore Forms -->
        <form id="backupForm" method="POST" action="settings.php">
            <input type="hidden" name="action" value="backup_db">
        </form>

        <form id="restoreForm" method="POST" action="settings.php" enctype="multipart/form-data">
            <input type="hidden" name="action" value="restore_db">
        </form>

        <!-- Main Form for Settings -->
        <form action="settings.php" method="POST" id="mainSettingsForm" enctype="multipart/form-data">
            <input type="hidden" name="action" value="save_settings">
            <input type="hidden" name="active_section" id="hiddenActiveSection" value="<?php echo htmlspecialchars($activeSection); ?>">
        </form>

        <!-- SECTION 1: Store & POS Setup -->
        <div id="section_store_pos" class="settings-section-view" style="<?php echo ($activeSection === 'store_pos') ? 'display: block;' : 'display: none;'; ?>">
            <div class="settings-section-header">
                <div>
                    <h2 class="settings-section-title"><i class="fas fa-store" style="color: var(--accent-primary);"></i> Store &amp; POS Setup</h2>
                    <p class="settings-section-desc">Manage store profile details and receipt header/footer settings for point-of-sale transactions.</p>
                </div>
            </div>

            <!-- Store Information -->
            <div style="margin-bottom: 24px;">
                <h3 class="settings-sub-title"><i class="fas fa-store" style="color: var(--accent-primary);"></i> Store Information</h3>
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 16px;">
                    <div class="settings-field">
                        <label>Store Name</label>
                        <input type="text" form="mainSettingsForm" name="setting[store_name]"
                            value="<?php echo htmlspecialchars($settings['store_name'] ?? 'KICKS ON THE SOUTH'); ?>">
                    </div>
                    <div class="settings-field">
                        <label>Store Address</label>
                        <input type="text" form="mainSettingsForm" name="setting[store_address]"
                            value="<?php echo htmlspecialchars($settings['store_address'] ?? 'South City'); ?>">
                    </div>
                    <div class="settings-field">
                        <label>Contact Number</label>
                        <input type="text" form="mainSettingsForm" name="setting[store_contact]"
                            value="<?php echo htmlspecialchars($settings['store_contact'] ?? '09XX-XXX-XXXX'); ?>">
                    </div>
                </div>
            </div>

            <!-- POS Configuration -->
            <div>
                <h3 class="settings-sub-title"><i class="fas fa-receipt" style="color: var(--accent-primary);"></i> POS Configuration</h3>
                <div class="settings-pos-grid">
                    <div class="settings-field">
                        <label>Receipt Header Text</label>
                        <textarea form="mainSettingsForm" name="setting[receipt_header]" placeholder="e.g. Premium Sneakers &amp; Streetwear"><?php echo htmlspecialchars($settings['receipt_header'] ?? "Premium Sneakers & Streetwear"); ?></textarea>
                    </div>
                    <div class="settings-field">
                        <label>Receipt Footer Text</label>
                        <textarea form="mainSettingsForm" name="setting[receipt_footer]" placeholder="e.g. Thank you for shopping! Follow us on Instagram @kicksonthesouth"><?php echo htmlspecialchars($settings['receipt_footer'] ?? "Thank you for shopping!"); ?></textarea>
                    </div>
                </div>
            </div>

            <!-- Save button at bottom-right of page -->
            <div style="display: flex; justify-content: flex-end; margin-top: 24px; padding-top: 16px; border-top: 1px solid var(--border-color);">
                <button type="submit" form="mainSettingsForm" onclick="document.getElementById('hiddenActiveSection').value='store_pos'" class="btn btn-primary settings-btn-pill">
                    <i class="fas fa-save"></i> Save Settings
                </button>
            </div>
        </div>

        <!-- SECTION 2: Account & QR Payments -->
        <div id="section_account_qr" class="settings-section-view" style="<?php echo ($activeSection === 'account_qr') ? 'display: block;' : 'display: none;'; ?>">
            <div class="settings-section-header">
                <div>
                    <h2 class="settings-section-title"><i class="fas fa-qrcode" style="color: var(--accent-primary);"></i> QR Payments (Online Store)</h2>
                    <p class="settings-section-desc">Configure QR code photos and account details shown to customers during online checkout.</p>
                </div>
            </div>

            <div class="settings-compact-grid">
                <!-- GCash Column -->
                <div class="settings-group-col">
                    <div style="display:flex; justify-content:space-between; align-items:center; padding-bottom: 8px; border-bottom: 1px solid var(--border-color);">
                        <h3 class="settings-sub-title" style="border-bottom:none; padding-bottom:0; margin:0; color:#3498db;">
                            <i class="fas fa-mobile-alt"></i> GCash Configuration
                        </h3>
                        <?php if (!empty($settings['gcash_qr_image']) && file_exists(__DIR__ . '/' . ltrim($settings['gcash_qr_image'], '/'))): ?>
                            <label style="font-size:11px; color:#e74c3c; cursor:pointer; display:inline-flex; align-items:center; gap:4px; font-weight:600; text-transform:none;">
                                <input type="checkbox" form="mainSettingsForm" name="remove_gcash_qr_image" value="1">
                                <span>Remove photo</span>
                            </label>
                        <?php endif; ?>
                    </div>

                    <div class="settings-field">
                        <label>GCash Account Name</label>
                        <input type="text" form="mainSettingsForm" name="setting[gcash_account_name]"
                            value="<?php echo htmlspecialchars(!empty($settings['gcash_account_name']) ? $settings['gcash_account_name'] : (!empty($settings['payment_account_name']) ? $settings['payment_account_name'] : '')); ?>"
                            placeholder="e.g. Kicks on the South Official">
                        <small>Registered name on your GCash account.</small>
                    </div>

                    <div class="settings-field">
                        <label>GCash Mobile / Account No.</label>
                        <input type="text" form="mainSettingsForm" name="setting[gcash_account_number]"
                            value="<?php echo htmlspecialchars(!empty($settings['gcash_account_number']) ? $settings['gcash_account_number'] : (!empty($settings['payment_account_number']) ? $settings['payment_account_number'] : '')); ?>"
                            placeholder="e.g. 09310987228">
                        <small>Mobile number linked to your GCash wallet.</small>
                    </div>

                    <div class="settings-field">
                        <label>GCash QR Code Image</label>
                        <div style="display:flex; gap:14px; align-items:center;">
                            <div class="qr-preview-box" style="border-color: rgba(52, 152, 219, 0.45);">
                                <?php if (!empty($settings['gcash_qr_image']) && file_exists(__DIR__ . '/' . ltrim($settings['gcash_qr_image'], '/'))): ?>
                                    <img id="preview_gcash_qr" src="<?php echo htmlspecialchars($gcashQrSrc); ?>" alt="GCash QR">
                                    <div id="placeholder_gcash_qr" style="display:none; text-align:center; color:var(--text-secondary); font-size:0.75rem; padding:4px;">
                                        <i class="fas fa-qrcode" style="font-size:1.8rem; opacity:0.4; display:block; margin-bottom:4px;"></i><span>No Photo</span>
                                    </div>
                                <?php else: ?>
                                    <img id="preview_gcash_qr" src="" alt="Preview" style="display:none;">
                                    <div id="placeholder_gcash_qr" style="text-align:center; color:var(--text-secondary); font-size:0.75rem; padding:4px;">
                                        <i class="fas fa-qrcode" style="font-size:1.8rem; opacity:0.4; display:block; margin-bottom:4px;"></i><span>No Photo</span>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div style="flex:1;">
                                <input type="file" form="mainSettingsForm" name="gcash_qr_image" id="file_gcash_qr" accept="image/*"
                                    onchange="previewQrUpload(this, 'preview_gcash_qr', 'placeholder_gcash_qr')">
                                <small style="display:block; margin-top:4px;">Upload PNG, JPG, or WEBP QR code photo.</small>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- PayMaya Column -->
                <div class="settings-group-col">
                    <div style="display:flex; justify-content:space-between; align-items:center; padding-bottom: 8px; border-bottom: 1px solid var(--border-color);">
                        <h3 class="settings-sub-title" style="border-bottom:none; padding-bottom:0; margin:0; color:#2ecc71;">
                            <i class="far fa-credit-card"></i> PayMaya / Maya Configuration
                        </h3>
                        <?php if (!empty($settings['maya_qr_image']) && file_exists(__DIR__ . '/' . ltrim($settings['maya_qr_image'], '/'))): ?>
                            <label style="font-size:11px; color:#e74c3c; cursor:pointer; display:inline-flex; align-items:center; gap:4px; font-weight:600; text-transform:none;">
                                <input type="checkbox" form="mainSettingsForm" name="remove_maya_qr_image" value="1">
                                <span>Remove photo</span>
                            </label>
                        <?php endif; ?>
                    </div>

                    <div class="settings-field">
                        <label>PayMaya Account Name</label>
                        <input type="text" form="mainSettingsForm" name="setting[maya_account_name]"
                            value="<?php echo htmlspecialchars(!empty($settings['maya_account_name']) ? $settings['maya_account_name'] : ''); ?>"
                            placeholder="e.g. Kicks on the South (Maya)">
                        <small>Registered name on your PayMaya account.</small>
                    </div>

                    <div class="settings-field">
                        <label>PayMaya Mobile / Account No.</label>
                        <input type="text" form="mainSettingsForm" name="setting[maya_account_number]"
                            value="<?php echo htmlspecialchars(!empty($settings['maya_account_number']) ? $settings['maya_account_number'] : ''); ?>"
                            placeholder="e.g. 0918 123 4567">
                        <small>Mobile number linked to your PayMaya wallet.</small>
                    </div>

                    <div class="settings-field">
                        <label>PayMaya QR Code Image</label>
                        <div style="display:flex; gap:14px; align-items:center;">
                            <div class="qr-preview-box" style="border-color: rgba(46, 204, 113, 0.45);">
                                <?php if (!empty($settings['maya_qr_image']) && file_exists(__DIR__ . '/' . ltrim($settings['maya_qr_image'], '/'))): ?>
                                    <img id="preview_maya_qr" src="<?php echo htmlspecialchars($mayaQrSrc); ?>" alt="PayMaya QR">
                                    <div id="placeholder_maya_qr" style="display:none; text-align:center; color:var(--text-secondary); font-size:0.75rem; padding:4px;">
                                        <i class="far fa-credit-card" style="font-size:1.8rem; opacity:0.4; display:block; margin-bottom:4px;"></i><span>No Photo</span>
                                    </div>
                                <?php else: ?>
                                    <img id="preview_maya_qr" src="" alt="Preview" style="display:none;">
                                    <div id="placeholder_maya_qr" style="text-align:center; color:var(--text-secondary); font-size:0.75rem; padding:4px;">
                                        <i class="far fa-credit-card" style="font-size:1.8rem; opacity:0.4; display:block; margin-bottom:4px;"></i><span>No Photo</span>
                                    </div>
                                <?php endif; ?>
                            </div>
                            <div style="flex:1;">
                                <input type="file" form="mainSettingsForm" name="maya_qr_image" id="file_maya_qr" accept="image/*"
                                    onchange="previewQrUpload(this, 'preview_maya_qr', 'placeholder_maya_qr')">
                                <small style="display:block; margin-top:4px;">Upload PNG, JPG, or WEBP QR code photo.</small>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Save button at bottom-right of page -->
            <div style="display: flex; justify-content: flex-end; margin-top: 24px; padding-top: 16px; border-top: 1px solid var(--border-color);">
                <button type="submit" form="mainSettingsForm" onclick="document.getElementById('hiddenActiveSection').value='account_qr'" class="btn btn-primary settings-btn-pill">
                    <i class="fas fa-save"></i> Save QR Settings
                </button>
            </div>
        </div>

        <!-- SECTION 3: Database Backup & Restore -->
        <div id="section_backup_restore" class="settings-section-view" style="<?php echo ($activeSection === 'backup_restore') ? 'display: block;' : 'display: none;'; ?>">
            <div class="settings-section-header" style="justify-content: flex-start; align-items: center; gap: 14px;">
                <h2 class="settings-section-title" style="margin: 0; white-space: nowrap;">
                    <i class="fas fa-database" style="color: var(--accent-primary);"></i> Database Backup &amp; Restore
                </h2>
                <button type="submit" form="backupForm" class="btn btn-backup-dropdown-match">
                    <i class="fas fa-save"></i> Generate &amp; Download Backup
                </button>
                <button type="submit" form="restoreForm" onclick="return confirmRestore(event)" class="btn btn-restore-dark-match">
                    <i class="fas fa-upload"></i> Upload &amp; Restore Database
                </button>
            </div>

            <p class="settings-section-desc" style="margin: 0 0 16px 0;">
                Generate full database backups or restore system data from an existing .sql file.
            </p>

            <!-- Restore Database Warning Message -->
            <div class="settings-warning-box" style="max-width: 760px; margin-bottom: 14px;">
                <i class="fas fa-exclamation-triangle" style="color: #ef4444; margin-top: 2px;"></i>
                <span><strong>CRITICAL WARNING:</strong> Restoring will completely overwrite existing tables with data from the uploaded backup file.</span>
            </div>

            <!-- Restored File Placeholder / Uploader -->
            <div style="max-width: 760px; margin-top: 8px;">
                <div class="settings-field">
                    <label style="display: flex; align-items: center; gap: 6px;">
                        <i class="fas fa-file-upload" style="color: var(--accent-primary);"></i>
                        <span>Select Backup File (.sql)</span>
                    </label>
                    <input type="file" form="restoreForm" name="backup_file" id="backup_file_input" accept=".sql" required
                        onchange="onBackupFileSelected(this)"
                        style="border: 1px dashed var(--border-color); padding: 9px 14px; border-radius: 20px; width: 100%; box-sizing: border-box; background: var(--bg-card); color: var(--text-primary); font-size: 12.5px; cursor: pointer; font-family: inherit;">
                    <small style="color: var(--text-secondary); margin-top: 4px; display: block;">
                        Upload a valid <code>.sql</code> file to restore all tables, records, products, and configurations.
                    </small>
                </div>
            </div>
        </div>
    </div>

    <script>
        function switchSettingsSection(val) {
            const sections = {
                'store_pos': document.getElementById('section_store_pos'),
                'backup_restore': document.getElementById('section_backup_restore'),
                'account_qr': document.getElementById('section_account_qr')
            };

            for (const key in sections) {
                if (sections[key]) {
                    sections[key].style.display = (key === val) ? 'block' : 'none';
                }
            }

            const dropdown = document.getElementById('settingsSectionDropdown');
            if (dropdown && dropdown.value !== val) {
                dropdown.value = val;
            }

            const hiddenInput = document.getElementById('hiddenActiveSection');
            if (hiddenInput) {
                hiddenInput.value = val;
            }

            try {
                localStorage.setItem('kicks_settings_section', val);
                const url = new URL(window.location.href);
                url.searchParams.set('section', val);
                window.history.replaceState(null, '', url.toString());
            } catch(e) {}
        }

        document.addEventListener('DOMContentLoaded', function () {
            const urlParams = new URLSearchParams(window.location.search);
            let section = urlParams.get('section');
            if (!section || !['store_pos', 'backup_restore', 'account_qr'].includes(section)) {
                section = localStorage.getItem('kicks_settings_section') || 'store_pos';
            }
            if (['store_pos', 'backup_restore', 'account_qr'].includes(section)) {
                switchSettingsSection(section);
            }
        });

        function previewQrUpload(input, imgId, placeholderId) {
            if (input.files && input.files[0]) {
                var reader = new FileReader();
                reader.onload = function (e) {
                    var img = document.getElementById(imgId);
                    var placeholder = document.getElementById(placeholderId);
                    if (img) {
                        img.src = e.target.result;
                        img.style.display = 'block';
                    }
                    if (placeholder) {
                        placeholder.style.display = 'none';
                    }
                };
                reader.readAsDataURL(input.files[0]);
            }
        }

        function confirmRestore(e) {
            var fileInput = document.getElementById('backup_file_input');
            if (!fileInput || !fileInput.files || fileInput.files.length === 0) {
                if (fileInput) {
                    fileInput.click();
                }
                if (e) e.preventDefault();
                return false;
            }
            var file = fileInput.files[0];
            if (!file.name.toLowerCase().endsWith('.sql')) {
                alert('Only .sql backup files are allowed.');
                fileInput.value = '';
                if (e) e.preventDefault();
                return false;
            }
            return confirm('WARNING: Are you absolutely sure you want to restore the database from "' + file.name + '"? This will overwrite ALL current data.');
        }

        function onBackupFileSelected(input) {
            if (input.files && input.files.length > 0) {
                var file = input.files[0];
                if (!file.name.toLowerCase().endsWith('.sql')) {
                    alert('Only .sql backup files are allowed.');
                    input.value = '';
                    return;
                }
            }
        }
    </script>
</body>

</html>