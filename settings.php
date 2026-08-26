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

        header("Location: settings.php?success=" . urlencode("Database restored successfully!"));
        exit;
    } catch (Throwable $e) {
        try {
            $conn->exec("SET FOREIGN_KEY_CHECKS=1");
        } catch (Throwable $ignored) {
        }
        $backupMessage = $preRestoreBackupPath ? " Pre-restore backup preserved." : '';
        header("Location: settings.php?error=" . urlencode("Restore failed: " . $e->getMessage() . $backupMessage));
        exit;
    }
}

// Handle Settings Update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_settings') {
    try {
        $conn->beginTransaction();
        foreach ($_POST['setting'] as $key => $value) {
            $stmt = $conn->prepare("UPDATE settings SET $key = ? WHERE id = 1");
            $stmt->execute([$value]);
        }
        $conn->commit();
        header("Location: settings.php?success=Settings updated successfully");
        exit;
    } catch (Throwable $e) {
        if ($conn->inTransaction())
            $conn->rollBack();

        // If column is missing (SQLSTATE 42S22 or MySQL Error 1054)
        if (strpos($e->getMessage(), '1054') !== false || $e->getCode() == '42S22') {
            include_once 'fix_database.php';
            header("Location: settings.php?error=Database structure was updated. Please try saving again.");
            exit;
        }
        header("Location: settings.php?error=Error updating settings: " . $e->getMessage());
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
    if (strpos($e->getMessage(), '1054') !== false || $e->getCode() == '42S22') {
        include_once 'fix_database.php';
        // Reload to apply changes
        header("Location: settings.php?success=Database synchronized successfully");
        exit;
    }
    // For other errors, just initialize empty settings array to avoid crashes
    $settings = [];
}

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>Settings | Kicks on the South</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="style.css">
</head>

<body class="settings-page">
    <?php include 'includes/sidebar.php'; ?>
    <div class="main-content">
        <div class="page-header">
            <h1 class="page-title">System Settings</h1>
            <div class="header-right" style="display: flex; align-items: center; gap: 15px;">
                <span class="user-name"><?php echo htmlspecialchars($Full_Name); ?></span>
                <span class="role-badge <?php echo strtolower($Role); ?>"><?php echo $Role; ?></span>
                <?php include 'includes/notif_bell.php'; ?>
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
        <div class="card" style="background: transparent; border: none; box-shadow: none; padding: 0;">
            <!-- Hidden Backup and Restore Forms -->
            <form id="backupForm" method="POST" action="settings.php">
                <input type="hidden" name="action" value="backup_db">
            </form>

            <form id="restoreForm" method="POST" action="settings.php" enctype="multipart/form-data">
                <input type="hidden" name="action" value="restore_db">
            </form>

            <!-- Main Form for Settings -->
            <form action="settings.php" method="POST" id="mainSettingsForm">
                <input type="hidden" name="action" value="save_settings">
            </form>

            <div class="settings-layout-grid"
                style="display: grid; grid-template-columns: 1fr 1fr; gap: 30px; margin-bottom: 30px; align-items: start;">
                <!-- Left Column: Store Info & POS Config -->
                <div class="settings-left-col" style="display: flex; flex-direction: column; gap: 30px;">
                    <!-- Store Information -->
                    <div
                        style="background: var(--bg-card); padding: 25px; border-radius: 12px; border: 1px solid var(--border-color); box-shadow: var(--shadow);">
                        <h3
                            style="margin-top: 0; margin-bottom: 20px; border-bottom: 1px solid var(--border-color); padding-bottom: 10px; color: var(--text-primary);">
                            <i class="fas fa-store" style="color: var(--accent-primary); margin-right: 8px;"></i> Store
                            Information
                        </h3>
                        <div class="form-group" style="margin-bottom: 20px;">
                            <label style="font-weight: 600; display: block; margin-bottom: 8px;">Store Name</label>
                            <input type="text" form="mainSettingsForm" name="setting[store_name]"
                                value="<?php echo htmlspecialchars($settings['store_name'] ?? 'KICKS ON THE SOUTH'); ?>"
                                style="width: 100%;">
                        </div>
                        <div class="form-group" style="margin-bottom: 20px;">
                            <label style="font-weight: 600; display: block; margin-bottom: 8px;">Store Address</label>
                            <input type="text" form="mainSettingsForm" name="setting[store_address]"
                                value="<?php echo htmlspecialchars($settings['store_address'] ?? 'South City'); ?>"
                                style="width: 100%;">
                        </div>
                        <div class="form-group" style="margin-bottom: 0;">
                            <label style="font-weight: 600; display: block; margin-bottom: 8px;">Contact Number</label>
                            <input type="text" form="mainSettingsForm" name="setting[store_contact]"
                                value="<?php echo htmlspecialchars($settings['store_contact'] ?? '09XX-XXX-XXXX'); ?>"
                                style="width: 100%;">
                        </div>
                    </div>

                    <!-- POS Configuration -->
                    <div
                        style="background: var(--bg-card); padding: 25px; border-radius: 12px; border: 1px solid var(--border-color); box-shadow: var(--shadow);">
                        <h3
                            style="margin-top: 0; margin-bottom: 20px; border-bottom: 1px solid var(--border-color); padding-bottom: 10px; color: var(--text-primary);">
                            <i class="fas fa-print" style="color: var(--accent-primary); margin-right: 8px;"></i> POS
                            Configuration
                        </h3>
                        <div class="form-group" style="margin-bottom: 20px;">
                            <label style="font-weight: 600; display: block; margin-bottom: 8px;">Receipt Header Text</label>
                            <textarea form="mainSettingsForm" name="setting[receipt_header]"
                                style="height: 70px; width: 100%; box-sizing: border-box; resize: vertical;"><?php echo htmlspecialchars($settings['receipt_header'] ?? "Premium Sneakers & Streetwear"); ?></textarea>
                        </div>
                        <div class="form-group" style="margin-bottom: 20px;">
                            <label style="font-weight: 600; display: block; margin-bottom: 8px;">Receipt Footer Text</label>
                            <textarea form="mainSettingsForm" name="setting[receipt_footer]"
                                style="height: 70px; width: 100%; box-sizing: border-box; resize: vertical;"><?php echo htmlspecialchars($settings['receipt_footer'] ?? "Thank you for shopping!"); ?></textarea>
                        </div>
                        <div style="text-align: right; padding-top: 15px; border-top: 1px solid var(--border-color);">
                            <button type="submit" form="mainSettingsForm" class="btn btn-primary"
                                style="height: 42px; font-weight: 600; padding: 0 25px;">Save System Settings</button>
                        </div>
                    </div>
                </div> <!-- End Left Column -->

                <!-- Right Column: Backup & Restore -->
                <div class="settings-right-col">
                    <div
                        style="background: var(--bg-card); padding: 25px; border-radius: 12px; border: 1px solid var(--border-color); box-shadow: var(--shadow); height: 100%; box-sizing: border-box; display: flex; flex-direction: column;">
                        <h3
                            style="margin-top: 0; margin-bottom: 20px; border-bottom: 1px solid var(--border-color); padding-bottom: 10px; color: var(--text-primary);">
                            <i class="fas fa-database" style="color: var(--accent-primary); margin-right: 8px;"></i>
                            Database Backup & Restore
                        </h3>

                        <!-- Backup segment -->
                        <div
                            style="margin-bottom: 25px; padding-bottom: 20px; border-bottom: 1px dashed var(--border-color);">
                            <h4 style="margin-top: 0; margin-bottom: 8px; color: var(--text-primary);"><i
                                     class="fas fa-cloud-download-alt"></i> Backup Database</h4>
                            <p
                                style="font-size: 13px; color: var(--text-secondary); margin-bottom: 15px; line-height: 1.5;">
                                Download a copy of the database. You can use the generated file to restore the entire
                                system state (products, stock levels, transactions, settings, and users).
                            </p>
                            <button type="submit" form="backupForm" class="btn btn-primary"
                                style="height: 42px; display: inline-flex; align-items: center; gap: 8px; font-weight: 600;">
                                <i class="fas fa-download"></i> Generate & Download Backup
                            </button>
                        </div>

                        <!-- Restore segment -->
                        <div>
                            <h4 style="margin-top: 0; margin-bottom: 8px; color: var(--text-primary);"><i
                                     class="fas fa-cloud-upload-alt"></i> Restore Database</h4>
                            <p
                                style="font-size: 13px; color: var(--text-secondary); margin-bottom: 15px; line-height: 1.5;">
                                Upload a previously saved backup file (`.sql` format).
                            </p>
                            <div
                                style="background: rgba(239, 68, 68, 0.08); border-left: 4px solid var(--status-error); padding: 12px; border-radius: 6px; margin-bottom: 20px; font-size: 12px; color: var(--text-primary);">
                                <i class="fas fa-exclamation-triangle"
                                    style="color: var(--status-error); margin-right: 5px;"></i>
                                <strong>CRITICAL WARNING:</strong> Restoring will completely overwrite all existing
                                inventory, transactions, settings, and users.
                            </div>
                            <div class="form-group" style="margin-bottom: 15px;">
                                <input type="file" form="restoreForm" name="backup_file" accept=".sql" required
                                    style="border: 1px dashed var(--border-color); padding: 10px; border-radius: 6px; width: 100%; box-sizing: border-box; background: var(--bg-card); color: var(--text-primary);">
                            </div>
                            <button type="submit" form="restoreForm" class="btn btn-danger"
                                onclick="return confirm('WARNING: Are you absolutely sure you want to restore the database? This will overwrite ALL current data.')"
                                style="height: 42px; background: var(--status-error) !important; border: none; color: white; border-radius: 6px; font-weight: 600; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; gap: 8px; transition: 0.2s; width: 100%;">
                                <i class="fas fa-upload"></i> Upload & Restore Database
                            </button>
                        </div>
                    </div>
                </div> <!-- End Right Column -->
            </div> <!-- End Grid Layout -->
        </div>
    </div>
</body>

</html>