<?php
require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

$success = false;
$error = '';
$rtv_id = $_GET['id'] ?? '';
$token = $_GET['token'] ?? '';

if (!$rtv_id || !$token) {
    $error = "Invalid request: Missing RTV ID or token.";
} else {
    // Validate token
    $expected_token = md5($rtv_id . 'rtv_complete_secure_salt');
    
    if ($token !== $expected_token) {
        $error = "Invalid or expired token. The link may have been tampered with.";
    } else {
        try {
            // Verify RTV exists and fetch details
            $stmt = $conn->prepare("
                SELECT r.rtv_id, r.Status, r.Variant_ID, r.Quantity, pv.SKU, p.Product_Name, s.Supplier_Name
                FROM rtv_records r
                JOIN product_variants pv ON r.Variant_ID = pv.Variant_ID
                JOIN products p ON pv.Product_ID = p.Product_ID
                JOIN supplier s ON r.Supplier_ID = s.Supplier_ID
                WHERE r.rtv_id = ?
            ");
            $stmt->execute([$rtv_id]);
            $rtv = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$rtv) {
                $error = "RTV record not found.";
            } else {
                // Check if already completed
                if ($rtv['Status'] === 'COMPLETED') {
                    $success = true;
                    $message = "This return was already marked as received on " . date('M d, Y H:i');
                } else if ($rtv['Status'] === 'RETURNED' || $rtv['Status'] === 'PENDING' || $rtv['Status'] === 'APPROVED') {
                    // Update status to COMPLETED
                    $stmt = $conn->prepare("UPDATE rtv_records SET Status = 'COMPLETED' WHERE rtv_id = ?");
                    $stmt->execute([$rtv_id]);
                    
                    $success = true;
                    $message = "Thank you! We have confirmed receipt of " . $rtv['Quantity'] . " unit(s) of " . htmlspecialchars($rtv['SKU']);
                } else {
                    $error = "RTV status is " . $rtv['Status'] . " and cannot be marked as received.";
                }
            }
        } catch (Exception $e) {
            $error = "Database error: " . $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $success ? 'RTV Received' : 'RTV Error'; ?> - Kicks on the South</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="jakarta-sans.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        
        body, button, input, select, textarea {
            font-family: 'Jakarta Sans', sans-serif;
        }
        
        body {
            background: linear-gradient(135deg, #111 0%, #1a1a1a 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
            color: #1e293b;
        }
        
        .container {
            max-width: 500px;
            width: 100%;
            background: #fff;
            border-radius: 16px;
            box-shadow: 0 25px 60px rgba(0, 0, 0, 0.3);
            overflow: hidden;
            animation: slideIn 0.4s ease;
        }
        
        @keyframes slideIn {
            from {
                opacity: 0;
                transform: translateY(-30px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }
        
        .header {
            padding: 30px;
            text-align: center;
            border-bottom: 3px solid #c11b17;
            background: linear-gradient(135deg, #f8f9fa 0%, #f0f1f3 100%);
        }
        
        .header h1 {
            color: #c11b17;
            font-size: 1.8em;
            margin-bottom: 5px;
            letter-spacing: 0.5px;
        }
        
        .header p {
            color: #64748b;
            font-size: 0.9em;
        }
        
        .icon {
            width: 80px;
            height: 80px;
            margin: 0 auto 20px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 2.5em;
            border-radius: 50%;
        }
        
        .icon.success {
            background-color: #d1fae5;
            color: #27ae60;
        }
        
        .icon.error {
            background-color: #fee2e2;
            color: #c11b17;
        }
        
        .content {
            padding: 30px;
            text-align: center;
        }
        
        .content h2 {
            font-size: 1.3em;
            color: #1e293b;
            margin-bottom: 15px;
        }
        
        .content p {
            color: #64748b;
            line-height: 1.6;
            margin-bottom: 10px;
            font-size: 0.95em;
        }
        
        .details {
            background-color: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 8px;
            padding: 15px;
            margin: 20px 0;
            text-align: left;
        }
        
        .details-row {
            display: flex;
            justify-content: space-between;
            padding: 8px 0;
            border-bottom: 1px solid #e2e8f0;
        }
        
        .details-row:last-child {
            border-bottom: none;
        }
        
        .details-label {
            color: #64748b;
            font-weight: 500;
        }
        
        .details-value {
            color: #1e293b;
            font-weight: 600;
        }
        
        .footer {
            padding: 20px 30px;
            background-color: #f8fafc;
            border-top: 1px solid #e2e8f0;
            text-align: center;
        }
        
        .btn {
            display: inline-block;
            padding: 12px 28px;
            background-color: #c11b17;
            color: #fff;
            text-decoration: none;
            border-radius: 8px;
            font-weight: 600;
            transition: all 0.3s ease;
            border: none;
            cursor: pointer;
            font-size: 0.95em;
        }
        
        .btn:hover {
            background-color: #a01612;
            transform: translateY(-2px);
            box-shadow: 0 8px 16px rgba(193, 27, 23, 0.2);
        }

        .btn-secondary {
            background-color: #6b7280;
            margin-left: 10px;
        }

        .btn-secondary:hover {
            background-color: #4b5563;
        }

        .btn-group {
            display: flex;
            gap: 10px;
            justify-content: center;
            margin-top: 20px;
        }
        
        .timestamp {
            color: #94a3b8;
            font-size: 0.85em;
            margin-top: 15px;
        }
        
        .error-box {
            background-color: #fee2e2;
            border: 1px solid #fca5a5;
            border-radius: 8px;
            padding: 15px;
            color: #b91c1c;
            margin: 15px 0;
        }
    </style>
    <script>
        function exitToEmail() {
            // Try to close the window
            if (!window.close()) {
                // If close fails (security restriction), go back to email
                window.history.back();
            }
        }
    </script>
</head>
<body>
    <div class="container">
        <div class="header">
            <div class="icon <?php echo $success ? 'success' : 'error'; ?>">
                <i class="fas <?php echo $success ? 'fa-check-circle' : 'fa-times-circle'; ?>"></i>
            </div>
            <h1>Kicks on the South</h1>
            <p>Return to Vendor (RTV) Confirmation</p>
        </div>

        <div class="content">
            <?php if ($success): ?>
                <h2>Return Received! ✓</h2>
                <p><?php echo $message; ?></p>
                <?php if (isset($rtv)): ?>
                    <div class="details">
                        <div class="details-row">
                            <span class="details-label">SKU</span>
                            <span class="details-value"><?php echo htmlspecialchars($rtv['SKU']); ?></span>
                        </div>
                        <div class="details-row">
                            <span class="details-label">Product</span>
                            <span class="details-value"><?php echo htmlspecialchars($rtv['Product_Name']); ?></span>
                        </div>
                        <div class="details-row">
                            <span class="details-label">Quantity Received</span>
                            <span class="details-value"><?php echo $rtv['Quantity']; ?> unit(s)</span>
                        </div>
                        <div class="details-row">
                            <span class="details-label">Supplier</span>
                            <span class="details-value"><?php echo htmlspecialchars($rtv['Supplier_Name']); ?></span>
                        </div>
                    </div>
                <?php endif; ?>
                <p style="color: #27ae60; font-weight: 600; margin-top: 15px;">Status: COMPLETED</p>
            <?php else: ?>
                <h2>Unable to Process Return</h2>
                <div class="error-box">
                    <i class="fas fa-exclamation-triangle" style="margin-right: 8px;"></i>
                    <?php echo htmlspecialchars($error); ?>
                </div>
                <p style="margin-top: 20px; color: #64748b;">
                    Please contact our support team if you believe this is an error.
                </p>
            <?php endif; ?>
        </div>

        <div class="footer">
            <p style="color: #64748b; margin-bottom: 15px; font-size: 0.9em;">
                If you have any questions about this return, please contact our support team.
            </p>
            <div class="btn-group">
                <button class="btn" onclick="exitToEmail();" style="flex: 1;">
                    <i class="fas fa-times"></i> Exit to Email
                </button>
            </div>
            <p class="timestamp">&copy; <?php echo date('Y'); ?> Kicks on the South. All rights reserved.</p>
        </div>
    </div>
</body>
</html>
