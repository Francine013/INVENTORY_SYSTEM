<?php
session_start();
require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

if(!isset($_SESSION['User_id'])){
    header("Location: login.php");
    exit;
}

$Role = $_SESSION['Role'] ?? 'STAFF';
checkAccess(['ADMIN', 'INVENTORY_STAFF']);

$success = $_GET['success'] ?? '';
$error = $_GET['error'] ?? '';

// Handle RTV Action
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'rtv_submit') {
    $variant_id = $_POST['variant_id'];
    $quantity = $_POST['quantity'];
    $reason = $_POST['reason'];
    $supplier_id = $_POST['supplier_id'];
    $processor_name = $_SESSION['First_Name'] . ' ' . $_SESSION['Last_Name'];

    try {
        $conn->beginTransaction();

        // 1. Record RTV
        $stmt = $conn->prepare("INSERT INTO rtv_records (Variant_ID, Supplier_ID, Quantity, Reason, Processor, Created_At) VALUES (?, ?, ?, ?, ?, NOW())");
        $stmt->execute([$variant_id, $supplier_id, $quantity, $reason, $processor_name]);

        // 2. Reduce Stock
        $stmt = $conn->prepare("UPDATE inventory SET Quantity_In_Stock = Quantity_In_Stock - ? WHERE Variant_ID = ? AND Quantity_In_Stock >= ?");
        $stmt->execute([$quantity, $variant_id, $quantity]);

        if ($stmt->rowCount() === 0) {
            throw new Exception("Insufficient stock for RTV");
        }

        $conn->commit();
        header("Location: rtv.php?success=RTV recorded successfully");
        exit;
    } catch (Exception $e) {
        $conn->rollBack();
        $error = "Error: " . $e->getMessage();
    }
}

// Fetch Suppliers
$suppliers = $conn->query("SELECT Supplier_ID, Supplier_Name FROM supplier")->fetchAll(PDO::FETCH_ASSOC);

// Fetch RTV History
$rtv_history = $conn->query("
    SELECT r.*, pv.SKU, p.Product_Name, s.Supplier_Name 
    FROM rtv_records r
    JOIN product_variants pv ON r.Variant_ID = pv.Variant_ID
    JOIN products p ON pv.Product_ID = p.Product_ID
    JOIN supplier s ON r.Supplier_ID = s.Supplier_ID
    ORDER BY r.Created_At DESC
")->fetchAll(PDO::FETCH_ASSOC);

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>RTV - Return to Vendor | Kicks on the South</title>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="style.css">
</head>
<body class="rtv-page">
    <?php include 'includes/sidebar.php'; ?>
    <div class="main-content">
        <div class="page-header">
            <h1 class="page-title"><i class="fas fa-undo-alt"></i> Return to Vendor (RTV)</h1>
        </div>

        <?php if($success): ?><div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div><?php endif; ?>
        <?php if($error): ?><div class="alert alert-error"><?php echo htmlspecialchars($error); ?></div><?php endif; ?>

        <div class="card" style="margin-bottom: 30px;">
            <h3>Create New RTV</h3>
            <form action="rtv.php" method="POST" style="margin-top: 20px;">
                <input type="hidden" name="action" value="rtv_submit">
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 20px;">
                    <div class="form-group">
                        <label>Select Variant (SKU)</label>
                        <select name="variant_id" required>
                            <?php
                            $items = $conn->query("SELECT pv.Variant_ID, pv.SKU, p.Product_Name, i.Quantity_In_Stock FROM product_variants pv JOIN products p ON pv.Product_ID = p.Product_ID JOIN inventory i ON pv.Variant_ID = i.Variant_ID WHERE i.Quantity_In_Stock > 0")->fetchAll(PDO::FETCH_ASSOC);
                            foreach($items as $item): ?>
                                <option value="<?php echo $item['Variant_ID']; ?>"><?php echo $item['SKU'] . ' - ' . $item['Product_Name'] . ' (' . $item['Quantity_In_Stock'] . ' left)'; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Supplier</label>
                        <select name="supplier_id" required>
                            <?php foreach($suppliers as $s): ?>
                                <option value="<?php echo $s['Supplier_ID']; ?>"><?php echo $s['Supplier_Name']; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Quantity to Return</label>
                        <input type="number" name="quantity" min="1" required style="width: 100%; padding: 10px;">
                    </div>
                    <div class="form-group">
                        <label>Reason / Notes</label>
                        <input type="text" name="reason" placeholder="e.g. Defective, Wrong item" style="width: 100%; padding: 10px;">
                    </div>
                </div>
                <button type="submit" class="btn btn-primary" style="margin-top: 20px;">Process RTV</button>
            </form>
        </div>

        <div class="card">
            <h3>RTV History</h3>
            <table style="margin-top: 20px; width: 100%; border-collapse: collapse;">
                <thead>
                    <tr style="text-align: left; border-bottom: 1px solid #444;">
                        <th style="padding: 10px;">Date</th>
                        <th style="padding: 10px;">SKU</th>
                        <th style="padding: 10px;">Product</th>
                        <th style="padding: 10px;">Supplier</th>
                        <th style="padding: 10px;">Qty</th>
                        <th style="padding: 10px;">Processor</th>
                        <th style="padding: 10px;">Reason</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach($rtv_history as $h): ?>
                    <tr style="border-bottom: 1px solid #333;">
                        <td style="padding: 10px;"><?php echo date('M d, Y', strtotime($h['Created_At'])); ?></td>
                        <td style="padding: 10px;"><strong><?php echo $h['SKU']; ?></strong></td>
                        <td style="padding: 10px;"><?php echo $h['Product_Name']; ?></td>
                        <td style="padding: 10px;"><?php echo $h['Supplier_Name']; ?></td>
                        <td style="padding: 10px;"><?php echo $h['Quantity']; ?></td>
                        <td style="padding: 10px;"><?php echo $h['Processor']; ?></td>
                        <td style="padding: 10px;"><?php echo $h['Reason']; ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</body>
</html>
