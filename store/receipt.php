<?php
require_once __DIR__ . '/config.php';

if (!store_is_logged_in()) {
    header('Location: login.php');
    exit;
}

$order_id = intval($_GET['id'] ?? 0);
$trans_num = trim($_GET['trans'] ?? '');

if (!$order_id && empty($trans_num)) {
    header('Location: orders.php');
    exit;
}

$cust_id = $_SESSION['customer_id'];
if ($order_id > 0) {
    $stmt = $conn->prepare("SELECT o.*,
        c.Email,
        s.Transaction_Number AS Sales_Transaction_Number,
        s.Subtotal AS Sales_Subtotal,
        s.Promo_Discount AS Sales_Promo_Discount,
        s.Promo_Breakdown AS Sales_Promo_Breakdown,
        s.Points_Redeemed AS Sales_Points_Redeemed,
        s.Discount_Amount AS Sales_Discount_Amount,
        COALESCE(NULLIF(o.Delivery_Name, ''), COALESCE(c.Full_Name, CONCAT_WS(' ', c.First_Name, c.Last_Name))) AS Full_Name,
        COALESCE(NULLIF(o.Delivery_Phone, ''), c.Contact_Number) AS Contact_Number,
        COALESCE(NULLIF(o.Delivery_Address, ''), COALESCE(c.Address, c.Delivery_Address)) AS Address
        FROM customer_orders o
        JOIN customer c ON o.Customer_ID = c.Customer_ID
        LEFT JOIN sales s ON s.Transaction_Number = o.Transaction_Number
        WHERE o.Order_ID = ? AND o.Customer_ID = ?");
    $stmt->execute([$order_id, $cust_id]);
} else {
    $stmt = $conn->prepare("SELECT o.*,
        c.Email,
        s.Transaction_Number AS Sales_Transaction_Number,
        s.Subtotal AS Sales_Subtotal,
        s.Promo_Discount AS Sales_Promo_Discount,
        s.Promo_Breakdown AS Sales_Promo_Breakdown,
        s.Points_Redeemed AS Sales_Points_Redeemed,
        s.Discount_Amount AS Sales_Discount_Amount,
        COALESCE(NULLIF(o.Delivery_Name, ''), COALESCE(c.Full_Name, CONCAT_WS(' ', c.First_Name, c.Last_Name))) AS Full_Name,
        COALESCE(NULLIF(o.Delivery_Phone, ''), c.Contact_Number) AS Contact_Number,
        COALESCE(NULLIF(o.Delivery_Address, ''), COALESCE(c.Address, c.Delivery_Address)) AS Address
        FROM customer_orders o
        JOIN customer c ON o.Customer_ID = c.Customer_ID
        LEFT JOIN sales s ON s.Transaction_Number = o.Transaction_Number
        WHERE o.Transaction_Number = ? AND o.Customer_ID = ?");
    $stmt->execute([$trans_num, $cust_id]);
}
$order = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$order) {
    http_response_code(404);
    exit;
}

$receiptAllowedStatuses = [
    'Payment Verified', 'Preparing Order', 'Preparing to Ship',
    'Rider Assigned', 'Shipped', 'Out for Delivery', 'Delivered', 'Completed'
];
$receiptStatusUp = strtoupper(trim($order['Status']));
if (!in_array($receiptStatusUp, array_map('strtoupper', $receiptAllowedStatuses), true)) {
    header('Location: order_summary.php?id=' . (int) $order_id);
    exit;
}

$itemsStmt = $conn->prepare("SELECT oi.*, p.Product_Name,
    pv.SKU, sz.Size, sz.Size_Unit, col.Color_Name
    FROM customer_order_items oi
    JOIN products p ON oi.Product_ID = p.Product_ID
    LEFT JOIN product_variants pv ON pv.Variant_ID = oi.Variant_ID
    LEFT JOIN sizes sz ON sz.Size_ID = pv.Size_ID
    LEFT JOIN colors col ON col.Color_ID = pv.Color_ID
    WHERE oi.Order_ID = ?");
$itemsStmt->execute([$order['Order_ID']]);
$order_items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

$itemCount = 0;
foreach ($order_items as $i) {
    $itemCount += (int) ($i['Quantity'] ?? 1);
}

$recSubtotal = (float) ($order['Sales_Subtotal'] ?? (float) $order['Total_Amount']);
$recPromoBreakdown = [];
if (!empty($order['Sales_Promo_Breakdown'])) {
    $recPromoBreakdown = json_decode($order['Sales_Promo_Breakdown'], true);
    if (!is_array($recPromoBreakdown)) {
        $recPromoBreakdown = [];
    }
}
$recPromoTotal = (float) ($order['Sales_Promo_Discount'] ?? 0);
$recPoints = (int) ($order['Sales_Points_Redeemed'] ?? 0);

$txn = $order['Sales_Transaction_Number'] ?: $order['Transaction_Number'] ?: ('ORD-' . str_pad($order['Order_ID'], 5, '0', STR_PAD_LEFT));
$orderDate = (!empty($order['Created_At'])) ? date('M d, Y \a\t h:i A', strtotime($order['Created_At'])) : '—';
?>
<!doctype html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>E-Receipt | Kicks on the South</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="stylesheet" href="../jakarta-sans.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        *,
        *::before,
        *::after {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        :root {
            --bg-primary: #000000;
            --bg-card: #151515;
            --bg-secondary: #111111;
            --text-primary: #FFFFFF;
            --text-secondary: #CFCFCF;
            --text-muted: #71717a;
            --border-color: rgba(255, 255, 255, 0.08);
            --border-light: rgba(255, 255, 255, 0.12);
            --accent-primary: #B00020;
            --accent-hover: #D90429;
            --accent-gradient: linear-gradient(135deg, #B00020 0%, #D90429 100%);
            --status-success: #10b981;
            --radius-sm: 8px;
            --radius-md: 12px;
            --radius-lg: 20px;
        }

        html {
            overflow-x: hidden;
            width: 100%;
        }

        body {
            font-family: 'Jakarta Sans', sans-serif;
            background: radial-gradient(1200px 600px at 50% -10%, rgba(176, 0, 32, 0.18), transparent 60%), var(--bg-primary);
            color: var(--text-primary);
            padding: 24px 16px 60px;
        }

        .toolbar {
            position: fixed;
            bottom: 0;
            left: 0;
            right: 0;
            z-index: 50;
            display: flex;
            justify-content: center;
            gap: 12px;
            padding: 10px 16px;
            background: rgba(15, 15, 15, 0.92);
            backdrop-filter: blur(10px);
            -webkit-backdrop-filter: blur(10px);
            border-top: 1px solid var(--border-light);
        }

        .btn {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 8px 18px;
            border: none;
            border-radius: var(--radius-sm);
            font-family: 'Jakarta Sans', sans-serif;
            font-weight: 800;
            font-size: 0.78rem;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            cursor: pointer;
            text-decoration: none;
            color: #fff;
            background: var(--accent-gradient);
            transition: all 0.2s ease;
        }

        .btn:hover {
            background: var(--accent-hover);
            transform: translateY(-1px);
        }

        .btn.secondary {
            background: transparent;
            border: 1px solid var(--border-light);
            color: var(--text-secondary);
        }

        .btn.secondary:hover {
            background: rgba(255, 255, 255, 0.05);
            color: var(--text-primary);
        }

        .receipt-sheet {
            max-width: 720px;
            margin: 0 auto;
            background: var(--bg-card);
            border: 1px solid var(--border-light);
            border-radius: var(--radius-lg);
            box-shadow: 0 25px 50px rgba(0, 0, 0, 0.6);
            overflow: hidden;
        }

        .receipt-top {
            background: #111111;
            border-bottom: 2px solid var(--accent-primary);
            padding: 16px 28px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            flex-wrap: wrap;
        }

        .receipt-logo {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .receipt-logo img {
            height: 52px;
            width: auto;
            border-radius: var(--radius-sm);
            background: rgba(255, 255, 255, 0.1);
            padding: 6px;
            object-fit: contain;
        }

        .receipt-brand {
            font-family: 'Jakarta Sans', sans-serif;
            font-weight: 800;
            font-size: 1.2rem;
            letter-spacing: 0.03em;
            color: #fff;
        }

        .receipt-type {
            font-family: 'Jakarta Sans', sans-serif;
            font-weight: 800;
            font-size: 0.95rem;
            text-transform: uppercase;
            letter-spacing: 0.14em;
            color: rgba(255, 255, 255, 0.9);
            text-align: right;
            line-height: 1.5;
        }

        .receipt-type span {
            display: block;
            font-size: 0.72rem;
            font-weight: 600;
            letter-spacing: 0.1em;
            color: rgba(255, 255, 255, 0.75);
        }

        .receipt-meta {
            padding: 22px 32px 0;
            border-bottom: 1px dashed var(--border-light);
            margin-bottom: 6px;
        }

        .meta-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 16px;
            padding: 8px 0;
            border-bottom: 1px solid rgba(255, 255, 255, 0.04);
        }

        .meta-row:last-child {
            border-bottom: none;
        }

        .meta-label {
            color: var(--text-muted);
            font-size: 0.8rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }

        .meta-label i {
            width: 18px;
            margin-right: 4px;
            color: var(--accent-hover);
        }

        .meta-value {
            color: var(--text-primary);
            font-weight: 700;
            font-size: 0.85rem;
            text-align: right;
            word-break: break-word;
        }

        .meta-value.success {
            color: var(--status-success);
        }

        .receipt-body {
            padding: 20px 32px;
        }

        .section-title {
            font-family: 'Jakarta Sans', sans-serif;
            font-size: 0.85rem;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.1em;
            color: var(--accent-hover);
            margin: 4px 0 14px;
            display: flex;
            align-items: center;
            gap: 8px;
            border-bottom: 2px solid var(--border-light);
            padding-bottom: 10px;
        }

        .customer-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 14px 24px;
            margin-bottom: 26px;
        }

        .c-item .c-label {
            font-size: 0.7rem;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: var(--text-muted);
            margin-bottom: 4px;
        }

        .c-item .c-value {
            font-size: 0.85rem;
            font-weight: 700;
            color: var(--text-primary);
            line-height: 1.45;
            word-break: break-word;
        }

        .item-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 12px;
        }

        .item-table th {
            font-family: 'Jakarta Sans', sans-serif;
            font-size: 0.7rem;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.07em;
            color: var(--text-muted);
            text-align: left;
            padding: 10px 8px;
            border-bottom: 2px solid var(--border-light);
        }

        .item-table th.r {
            text-align: right;
        }

        .item-table td {
            padding: 12px 8px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.05);
            font-size: 0.82rem;
            vertical-align: top;
        }

        .item-table td.r {
            text-align: right;
            font-weight: 700;
            color: var(--text-primary);
            white-space: nowrap;
        }

        .item-name {
            font-weight: 800;
            color: var(--text-primary);
        }

        .item-variant {
            display: block;
            font-size: 0.72rem;
            font-weight: 600;
            color: var(--text-muted);
            margin-top: 3px;
        }

        .totals-wrap {
            display: flex;
            justify-content: flex-end;
        }

        .totals {
            width: 100%;
            max-width: 320px;
        }

        .t-row {
            display: flex;
            justify-content: space-between;
            gap: 16px;
            padding: 7px 0;
            font-size: 0.84rem;
        }

        .t-label {
            color: var(--text-secondary);
            font-weight: 600;
        }

        .t-val {
            color: var(--text-primary);
            font-weight: 700;
            text-align: right;
        }

        .t-disc {
            color: #e74c3c;
        }

        .t-disc .t-val {
            color: #e74c3c;
        }

        .t-points .t-val {
            color: #2ecc71;
        }

        .t-divider {
            border-top: 1px dashed var(--border-light);
            margin: 8px 0;
        }

        .t-grand {
            font-size: 1.05rem;
            font-weight: 800;
            padding-top: 4px;
        }

        .t-grand .t-val {
            color: var(--accent-hover);
            font-size: 1.15rem;
        }

        .receipt-foot {
            margin-top: 26px;
            padding: 18px 32px 22px;
            border-top: 1px dashed var(--border-light);
            text-align: center;
        }

        .receipt-foot p {
            font-size: 0.78rem;
            color: var(--text-secondary);
            line-height: 1.6;
        }

        .receipt-foot .auth-note {
            margin-top: 10px;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: 0.78rem;
            font-weight: 800;
            color: var(--status-success);
            letter-spacing: 0.03em;
        }

        @media (max-width: 640px) {
            .receipt-top {
                padding: 20px 18px;
                justify-content: center;
                text-align: center;
            }

            .receipt-type {
                text-align: center;
            }

            .receipt-body {
                padding: 16px 18px;
            }

            .receipt-meta {
                padding: 16px 18px 0;
            }

            .receipt-foot {
                padding: 16px 18px 18px;
            }

            .customer-grid {
                grid-template-columns: 1fr;
            }
        }

        @media print {
            body {
                background: #fff;
                color: #000;
                padding: 0;
            }

            .toolbar {
                display: none !important;
            }

            .receipt-sheet {
                max-width: 100%;
                margin: 0;
                border: none;
                border-radius: 0;
                box-shadow: none;
                background: #fff;
                color: #000;
            }

            .receipt-top {
                background: #111111;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }

            :root {
                --bg-card: #ffffff;
                --text-primary: #000000;
                --text-secondary: #333333;
                --text-muted: #555555;
                --border-color: #dddddd;
                --border-light: #d9d9d9;
                --accent-hover: #B00020;
                --status-success: #0d9a6c;
            }

            .meta-row {
                border-bottom: 1px solid #eee;
            }

            .item-table td {
                border-bottom: 1px solid #eee;
            }

            .item-table th {
                border-bottom: 2px solid #bbb;
            }

            .section-title {
                border-bottom: 2px solid #d9d9d9;
                color: #B00020;
            }
        }
    </style>
</head>

<body>

    <div class="receipt-sheet">

        <div class="receipt-top">
            <div class="receipt-logo">
                <img src="logo.php" alt="Kicks on the South">
                <span class="receipt-brand">Kicks on the South</span>
            </div>
            <div class="receipt-type">
                E-Receipt
                
            </div>
        </div>

        <div class="receipt-meta">
            <div class="meta-row">
                <span class="meta-label"> Transaction Number</span>
                <span class="meta-value"><?= htmlspecialchars($txn) ?></span>
            </div>
            <div class="meta-row">
                <span class="meta-label">Order Date</span>
                <span class="meta-value"><?= htmlspecialchars($orderDate) ?></span>
            </div>
            <div class="meta-row">
                <span class="meta-label">Payment Method</span>
                <span class="meta-value"><?= htmlspecialchars($order['Payment_Method'] ?? 'Unknown Gateway') ?></span>
            </div>
            
        </div>

        <div class="receipt-body">

            <div class="section-title"><i class="fas fa-user-circle"></i> Customer Details</div>
            <div class="customer-grid">
                <div class="c-item">
                    <div class="c-label">Full Name</div>
                    <div class="c-value"><?= htmlspecialchars($order['Full_Name'] ?? '—') ?></div>
                </div>
                <div class="c-item">
                    <div class="c-label">Email Address</div>
                    <div class="c-value"><?= htmlspecialchars($order['Email'] ?? '—') ?></div>
                </div>
                <div class="c-item">
                    <div class="c-label">Contact Number</div>
                    <div class="c-value"><?= htmlspecialchars($order['Contact_Number'] ?: '—') ?></div>
                </div>
                <div class="c-item">
                    <div class="c-label">Delivery Address</div>
                    <div class="c-value"><?= htmlspecialchars($order['Address'] ?? '—') ?></div>
                </div>
            </div>

            <div class="section-title"><i class="fas fa-box-open"></i> Item Description</div>
            <table class="item-table">
                <thead>
                    <tr>
                        <th style="width:34px;">#</th>
                        <th>Item</th>
                        <th style="text-align:center;">Qty</th>
                        <th class="r">Unit Price</th>
                        <th class="r">Amount</th>
                    </tr>
                </thead>
                <tbody>
                    <?php $num = 1; foreach ($order_items as $i): ?>
                        <?php
                        $variantDetails = [];
                        $sizeDetails = trim(($i['Size'] ?? '') . ' ' . ($i['Size_Unit'] ?? ''));
                        if ($sizeDetails !== '') {
                            $variantDetails[] = 'Size: ' . $sizeDetails;
                        }
                        if (!empty($i['Color_Name'])) {
                            $variantDetails[] = 'Color: ' . $i['Color_Name'];
                        }
                        $isFreebie = ((float) ($i['Price'] ?? 0) <= 0)
                            || (!empty($i['Is_Freebie']) && $i['Is_Freebie'] == 1)
                            || (stripos($i['Product_Name'] ?? '', 'freebie') !== false)
                            || (stripos($i['Product_Name'] ?? '', 'sock') !== false && (float) ($i['Price'] ?? 0) <= 0);
                        ?>
                        <tr>
                            <td style="color:var(--text-muted); font-weight:700;"><?= $num ?></td>
                            <td>
                                <span class="item-name"><?= htmlspecialchars($i['Product_Name']) ?></span>
                                <?php if (!empty($variantDetails)): ?>
                                    <span class="item-variant"><?= htmlspecialchars(implode(' | ', $variantDetails)) ?></span>
                                <?php endif; ?>
                                <?php if ($isFreebie): ?>
                                    <span class="item-variant" style="color:#10b981;">FREE GIFT</span>
                                <?php endif; ?>
                            </td>
                            <td style="text-align:center; font-weight:700;"><?= (int) $i['Quantity'] ?></td>
                            <td class="r"><?= $isFreebie ? '₱0.00' : '₱' . number_format($i['Price'], 2) ?></td>
                            <td class="r"><?= $isFreebie ? '₱0.00' : '₱' . number_format($i['Price'] * $i['Quantity'], 2) ?></td>
                        </tr>
                    <?php $num++; endforeach; ?>
                </tbody>
            </table>

            <div class="totals-wrap">
                <div class="totals">
                    <div class="t-row">
                        <span class="t-label">Total Number of Items</span>
                        <span class="t-val"><?= $itemCount ?></span>
                    </div>
                    <div class="t-row">
                        <span class="t-label">Subtotal</span>
                        <span class="t-val">₱<?= number_format($recSubtotal, 2) ?></span>
                    </div>
                    <?php if (!empty($recPromoBreakdown)): ?>
                        <?php foreach ($recPromoBreakdown as $pl):
                            $plName = (string) ($pl['promo_name'] ?? 'Promo Discount');
                            if (($pl['promo_type'] ?? '') === 'B1T1') {
                                $plName .= ' (Buy 1 Take 1)';
                            }
                            if (!empty($pl['free_qty'])) {
                                $plName .= ' (+' . (int) $pl['free_qty'] . ' FREE)';
                            }
                            ?>
                            <div class="t-row t-disc">
                                <span class="t-label">- <?= htmlspecialchars($plName) ?></span>
                                <span class="t-val">-₱<?= number_format((float) ($pl['discount'] ?? 0), 2) ?></span>
                            </div>
                        <?php endforeach; ?>
                    <?php elseif ($recPromoTotal > 0): ?>
                        <div class="t-row t-disc">
                            <span class="t-label">- Promo Discount</span>
                            <span class="t-val">-₱<?= number_format($recPromoTotal, 2) ?></span>
                        </div>
                    <?php endif; ?>
                    <?php if ($recPoints > 0): ?>
                        <div class="t-row t-points">
                            <span class="t-label">- Points Redeemed (<?= $recPoints ?>)</span>
                            <span class="t-val">-₱<?= number_format($recPoints, 2) ?></span>
                        </div>
                    <?php endif; ?>
                    <div class="t-divider"></div>
                    <div class="t-row t-grand">
                        <span class="t-label">Grand Total</span>
                        <span class="t-val">₱<?= number_format($order['Total_Amount'], 2) ?></span>
                    </div>
                </div>
            </div>

        </div>

        <div class="receipt-foot">
            <p>Thank you for shopping with Kicks on the South.<br>P3 Blk 16 Lot 34, Southville 3, Poblacion, Muntinlupa City</p>
        </div>

    </div>

    <div class="toolbar">
        <a href="receipt.php?id=<?= (int) $order_id ?><?= $order_id ? '' : '&trans=' . urlencode($trans_num) ?>" class="btn" onclick="window.print(); return false;">
            <i class="fas fa-download"></i> Download / Save as PDF
        </a>
        <a href="order_summary.php?id=<?= (int) $order_id ?><?= $order_id ? '' : '&trans=' . urlencode($trans_num) ?>" class="btn secondary">
            <i class="fas fa-arrow-left"></i> Back to Order
        </a>
    </div>

</body>

</html>