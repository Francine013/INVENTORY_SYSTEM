<?php
session_start();
require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

if(!isset($_SESSION['User_id'])){
    header("Location: login.php");
    exit;
}

checkAccess(['ADMIN']);
$Role = $_SESSION['Role'] ?? 'CASHIER';

$success = $_GET['success'] ?? '';
$error = $_GET['error'] ?? '';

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
        if ($conn->inTransaction()) $conn->rollBack();
        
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
            <h1 class="page-title"><i class="fas fa-cog"></i> System Settings</h1>
        </div>

        <?php if($success): ?>
            <div class="alert alert-success" style="margin: 0 0 20px 0; padding: 12px 20px; border-radius: 8px; font-weight: 500; display: flex; align-items: center; gap: 10px;">
                <i class="fas fa-check-circle"></i>
                <span><?php echo htmlspecialchars($success); ?></span>
            </div>
        <?php endif; ?>
        <?php if($error): ?>
            <div class="alert alert-error" style="margin: 0 0 20px 0; padding: 12px 20px; border-radius: 8px; font-weight: 500; display: flex; align-items: center; gap: 10px;">
                <i class="fas fa-exclamation-circle"></i>
                <span><?php echo htmlspecialchars($error); ?></span>
            </div>
        <?php endif; ?>
        <div class="card">
            <form action="settings.php" method="POST">
                <input type="hidden" name="action" value="save_settings">
                
                <h3 style="margin-bottom: 20px; border-bottom: 1px solid var(--border-color); padding-bottom: 10px;">Store Information</h3>
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 30px;">
                    <div class="form-group">
                        <label>Store Name</label>
                        <input type="text" name="setting[store_name]" value="<?php echo htmlspecialchars($settings['store_name'] ?? 'KICKS ON THE SOUTH'); ?>">
                    </div>
                    <div class="form-group">
                        <label>Store Address</label>
                        <input type="text" name="setting[store_address]" value="<?php echo htmlspecialchars($settings['store_address'] ?? 'South City'); ?>">
                    </div>
                    <div class="form-group">
                        <label>Contact Number</label>
                        <input type="text" name="setting[store_contact]" value="<?php echo htmlspecialchars($settings['store_contact'] ?? '09XX-XXX-XXXX'); ?>">
                    </div>
                </div>

                <h3 style="margin-bottom: 20px; border-bottom: 1px solid var(--border-color); padding-bottom: 10px;">Appearance</h3>
                <div style="margin-bottom: 30px;">
                    <div class="form-group">
                        <label>Display Theme</label>
                        <select name="setting[theme]">
                            <option value="light" <?php echo ($settings['theme'] ?? 'light') === 'light' ? 'selected' : ''; ?>>Light Mode (Default)</option>
                            <option value="dark" <?php echo ($settings['theme'] ?? '') === 'dark' ? 'selected' : ''; ?>>Dark Mode</option>
                        </select>
                        <p style="font-size: 12px; color: #888; margin-top: 5px;">Choose how the system looks.</p>
                    </div>
                </div>

                <h2 style="margin-bottom: 20px; border-bottom: 1px solid var(--border-color); padding-bottom: 10px;">POS Configuration</h2>
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 20px;">
                    <div class="form-group">
                        <label>Receipt Header Text</label>
                        <textarea name="setting[receipt_header]" style="height: 80px;"><?php echo htmlspecialchars($settings['receipt_header'] ?? "Premium Sneakers & Streetwear"); ?></textarea>
                    </div>
                    <div class="form-group">
                        <label>Receipt Footer Text</label>
                        <textarea name="setting[receipt_footer]" style="height: 80px;"><?php echo htmlspecialchars($settings['receipt_footer'] ?? "Thank you for shopping!"); ?></textarea>
                    </div>
                </div>

                <div style="margin-top: 30px; text-align: right;">
                    <button type="submit" class="btn btn-primary">Save System Settings</button>
                </div>
            </form>
        </div>
    </div>
</body>
</html>
