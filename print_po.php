<?php
session_start();
if (!isset($_SESSION['User_id'])) {
    header("Location: login.php");
    exit;
}

require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

$po_number = $_GET['po_number'] ?? '';
if (empty($po_number)) {
    die("Invalid PO Number.");
}


// Fetch PO items
try {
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
            s.Contact_Number as Supplier_Contact,
            s.Email as Supplier_Email,
            s.Address as Supplier_Address,
            u.First_Name,
            u.Last_Name,
            cat.Category_Name
        FROM purchase_orders po
        INNER JOIN product_variants pv ON po.Variant_ID = pv.Variant_ID
        INNER JOIN products p ON pv.Product_ID = p.Product_ID
        INNER JOIN category cat ON p.Category_ID = cat.Category_ID
        INNER JOIN sizes sz ON pv.Size_ID = sz.Size_ID
        INNER JOIN colors c ON pv.Color_ID = c.Color_ID
        INNER JOIN supplier s ON po.Supplier_ID = s.Supplier_ID
        INNER JOIN users u ON po.User_ID = u.User_ID
        WHERE po.PO_Number = ?
        ORDER BY po.Purchase_Order_ID ASC
    ");
    $stmt->execute([$po_number]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($items)) {
        die("Purchase Order not found.");
    }

    $first = $items[0];
    $supplier_name = $first['Supplier_Name'];
    $supplier_contact = $first['Supplier_Contact'];
    $supplier_email = $first['Supplier_Email'];
    $supplier_address = $first['Supplier_Address'];
    $order_date = date('F j, Y, g:i a', strtotime($first['Order_Date']));
    $expected_date = !empty($first['Expected_Date']) && $first['Expected_Date'] !== '0000-00-00' ? date('F j, Y', strtotime($first['Expected_Date'])) : 'N/A';
    $requested_by = $first['First_Name'] . ' ' . $first['Last_Name'];
    $reason = $first['Reason'];

    // Fetch store address from settings
    $store_address = 'phase3 block16 lot34, southville 3, Poblacion, Muntinlupa, 1776 Metro Manila';
    try {
        $settingsStmt = $conn->query("SELECT store_address FROM settings WHERE id = 1 LIMIT 1");
        if ($settingsStmt && ($settingsRow = $settingsStmt->fetch(PDO::FETCH_ASSOC)) && !empty($settingsRow['store_address'])) {
            $store_address = trim($settingsRow['store_address']);
        }
    } catch (Throwable $t) {}
} catch (PDOException $e) {
    die("Database error: " . $e->getMessage());
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Purchase Order</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="jakarta-sans.css">
    <style>
        body, table, th, td, button, input {
            font-family: 'Jakarta Sans', sans-serif;
        }
        body {
            color: #333;
            margin: 0;
            padding: 30px;
            background-color: #fff;
            font-size: 14px;
            line-height: 1.5;
        }
        .container {
            max-width: 800px;
            margin: 0 auto;
        }
        .header {
            border-bottom: 3px double #c11b17;
            padding-bottom: 20px;
            margin-bottom: 30px;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .header h1 {
            color: #c11b17;
            margin: 0 0 5px 0;
            font-size: 28px;
            font-weight: 800;
            letter-spacing: 1px;
        }
        .header p {
            margin: 0;
            color: #777;
            font-size: 12px;
            text-transform: uppercase;
        }
        .po-title {
            text-align: right;
        }
        .po-title h2 {
            margin: 0 0 5px 0;
            font-size: 22px;
            color: #333;
            font-weight: 700;
        }
        .details-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 30px;
            margin-bottom: 30px;
        }
        .details-block h3 {
            margin: 0 0 10px 0;
            font-size: 14px;
            text-transform: uppercase;
            color: #777;
            border-bottom: 1px solid #ddd;
            padding-bottom: 5px;
            letter-spacing: 0.5px;
        }
        .details-block p {
            margin: 4px 0;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 35px;
        }
        th {
            background-color: #f5f5f5;
            color: #555;
            font-weight: bold;
            text-transform: uppercase;
            font-size: 12px;
            border: 1px solid #ddd;
            padding: 10px;
            text-align: left;
        }
        td {
            padding: 10px;
            border: 1px solid #ddd;
            vertical-align: top;
        }
        .text-center {
            text-align: center;
        }
        .text-right {
            text-align: right;
        }
        .total-row {
            font-weight: bold;
            background-color: #fcfcfc;
            font-size: 15px;
        }
        .total-value {
            color: #c11b17;
            font-size: 17px;
        }
        .comments-section {
            margin-top: 20px;
            background-color: #f9f9f9;
            border-left: 4px solid #c11b17;
            padding: 15px;
            border-radius: 4px;
        }
        .comments-section h4 {
            margin: 0 0 5px 0;
            font-size: 13px;
            color: #555;
            text-transform: uppercase;
        }
        .comments-section p {
            margin: 0;
            font-style: italic;
            color: #666;
        }
        .footer {
            margin-top: 50px;
            border-top: 1px solid #eee;
            padding-top: 15px;
            text-align: center;
            font-size: 11px;
            color: #999;
        }
        .no-print {
            text-align: right;
            margin-bottom: 20px;
        }
        @media print {
            .no-print {
                display: none;
            }
            body {
                padding: 0;
            }
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="no-print">
            <button onclick="window.print()" style="padding: 8px 16px; background-color: #c11b17; color: white; border: none; border-radius: 4px; cursor: pointer; font-weight: bold;">
                <i class="fas fa-print"></i> Print Document
            </button>
        </div>

        <div class="header">
            <div>
                <h1>KICKS ON THE SOUTH</h1>
                <p>Premium Sneakers & Streetwear Store</p>
            </div>
            <div class="po-title">
                <h2>PURCHASE ORDER</h2>
                <p>Document Ref: <strong><?php echo htmlspecialchars($po_number); ?></strong></p>
            </div>
        </div>

        <div class="details-grid">
            <div class="details-block">
                <h3>Supplier Details</h3>
                <p><strong>Company:</strong> <?php echo htmlspecialchars($supplier_name); ?></p>
                <?php if ($supplier_contact): ?><p><strong>Contact:</strong> <?php echo htmlspecialchars($supplier_contact); ?></p><?php endif; ?>
                <?php if ($supplier_email): ?><p><strong>Email:</strong> <?php echo htmlspecialchars($supplier_email); ?></p><?php endif; ?>
                <?php if ($supplier_address): ?><p><strong>Address:</strong> <?php echo htmlspecialchars($supplier_address); ?></p><?php endif; ?>
            </div>
            <div class="details-block">
                <h3>Order Information</h3>
                <p><strong>PO Number:</strong> <?php echo htmlspecialchars($po_number); ?></p>
                <p><strong>Order Date:</strong> <?php echo $order_date; ?></p>
                <p><strong>Expected Delivery:</strong> <?php echo $expected_date; ?></p>
                <p><strong>Requested By:</strong> <?php echo htmlspecialchars($requested_by); ?></p>
                <p><strong>Store Address:</strong> <?php echo htmlspecialchars($store_address); ?></p>
            </div>
        </div>

        <table>
            <thead>
                <tr>
                    <th style="width: 20%;">SKU</th>
                    <th>Product Description</th>
                    <th style="width: 10%;" class="text-center">Qty</th>
                    <th style="width: 15%;" class="text-right">Unit Price</th>
                    <th style="width: 20%;" class="text-right">Total</th>
                </tr>
            </thead>
            <tbody>
                <?php 
                $grand_total = 0;
                foreach ($items as $item): 
                    $qty = floatval($item['Quantity_Ordered']);
                    $cost = floatval($item['Cost_Price']);
                    $subtotal = $qty * $cost;
                    $grand_total += $subtotal;
                ?>
                    <tr>
                        <td><strong><?php echo htmlspecialchars($item['SKU']); ?></strong></td>
                        <td><?php echo htmlspecialchars($item['Brand'] . ' ' . $item['Product_Name'] . ' (' . $item['Size'] . ' ' . $item['Size_Unit'] . ' · ' . $item['Color_Name'] . ')'); ?></td>
                        <td class="text-center"><?php echo strval($qty); ?></td>
                        <td class="text-right">₱<?php echo number_format($cost, 2); ?></td>
                        <td class="text-right">₱<?php echo number_format($subtotal, 2); ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr class="total-row">
                    <td colspan="4" class="text-right">Grand Total:</td>
                    <td class="text-right total-value">₱<?php echo number_format($grand_total, 2); ?></td>
                </tr>
            </tbody>
        </table>

        <?php if (!empty($reason)): ?>
            <div class="comments-section">
                <h4>Reason for Purchase</h4>
                <p>"<?php echo htmlspecialchars($reason); ?>"</p>
            </div>
        <?php endif; ?>

    </div>
    
    <script>
        function returnToPurchaseOrders() {
            window.location.replace('purchase_orders.php');
        }

        window.addEventListener('afterprint', returnToPurchaseOrders);

        window.addEventListener('DOMContentLoaded', () => {
            // Auto open print dialog
            setTimeout(() => {
                window.print();
            }, 500);
        });
    </script>
</body>
</html>
