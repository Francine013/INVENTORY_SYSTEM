<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/header.php';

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

// Security: Verify order belongs to logged in user
$cust_id = $_SESSION['customer_id'];
if ($order_id > 0) {
    $stmt = $conn->prepare("SELECT o.*, 
        c.Email, 
        s.Transaction_Number AS Sales_Transaction_Number,
        COALESCE(NULLIF(o.Delivery_Name, ''), COALESCE(c.Full_Name, CONCAT_WS(' ', c.First_Name, c.Last_Name))) AS Full_Name, 
        COALESCE(NULLIF(o.Delivery_Phone, ''), c.Contact_Number) AS Contact_Number,
        COALESCE(NULLIF(o.Delivery_Address, ''), COALESCE(c.Address, c.Delivery_Address)) AS Address,
        s.Rider_Name, s.Rider_Contact, s.Rider_Vehicle, s.Est_Delivery_Time, s.Delivery_Notes
        FROM customer_orders o 
        JOIN customer c ON o.Customer_ID = c.Customer_ID 
        LEFT JOIN sales s ON s.Transaction_Number = o.Transaction_Number
        WHERE o.Order_ID = ? AND o.Customer_ID = ?");
    $stmt->execute([$order_id, $cust_id]);
} else {
    $stmt = $conn->prepare("SELECT o.*, 
        c.Email, 
        s.Transaction_Number AS Sales_Transaction_Number,
        COALESCE(NULLIF(o.Delivery_Name, ''), COALESCE(c.Full_Name, CONCAT_WS(' ', c.First_Name, c.Last_Name))) AS Full_Name, 
        COALESCE(NULLIF(o.Delivery_Phone, ''), c.Contact_Number) AS Contact_Number,
        COALESCE(NULLIF(o.Delivery_Address, ''), COALESCE(c.Address, c.Delivery_Address)) AS Address,
        s.Rider_Name, s.Rider_Contact, s.Rider_Vehicle, s.Est_Delivery_Time, s.Delivery_Notes
        FROM customer_orders o 
        JOIN customer c ON o.Customer_ID = c.Customer_ID 
        LEFT JOIN sales s ON s.Transaction_Number = o.Transaction_Number
        WHERE o.Transaction_Number = ? AND o.Customer_ID = ?");
    $stmt->execute([$trans_num, $cust_id]);
}
$order = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$order) {
    $_SESSION['store_msg'] = 'Order not found or unauthorized access.';
    header('Location: orders.php');
    exit;
}

$itemsStmt = $conn->prepare("SELECT oi.*, p.Product_Name, p.Image_Path, cat.Category_Name, cat.Category_ID,
    pv.SKU, sz.Size, sz.Size_Unit, col.Color_Name,
    COALESCE(pv.Image, p.Image_Path) AS display_image,
    si.Item_ID AS Sales_Item_ID,
    pr.Review_ID, pr.Rating, pr.Comment, pr.Image_Paths, pr.Created_At AS Review_Created_At
    FROM customer_order_items oi
    JOIN products p ON oi.Product_ID = p.Product_ID
    LEFT JOIN category cat ON p.Category_ID = cat.Category_ID
    LEFT JOIN product_variants pv ON pv.Variant_ID = oi.Variant_ID
    LEFT JOIN sizes sz ON sz.Size_ID = pv.Size_ID
    LEFT JOIN colors col ON col.Color_ID = pv.Color_ID
    LEFT JOIN customer_orders co ON co.Order_ID = oi.Order_ID
    LEFT JOIN sales s ON s.Transaction_Number = co.Transaction_Number
    LEFT JOIN sales_item si ON si.Sale_ID = s.Sale_ID AND si.Variant_ID <=> oi.Variant_ID
    LEFT JOIN product_reviews pr ON pr.Item_ID = si.Item_ID
    WHERE oi.Order_ID = ?");
$itemsStmt->execute([$order['Order_ID']]);
$order_items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

$hasShoesInOrder = false;
$hasFreeSocksInOrder = false;
$freeSockItemName = '';

foreach ($order_items as $oi) {
    $cName = strtolower(trim($oi['Category_Name'] ?? ''));
    $cId = (int) ($oi['Category_ID'] ?? 0);
    $price = (float) ($oi['Price'] ?? 0);
    if ($cName === 'shoes' || $cId === 1) {
        $hasShoesInOrder = true;
    }
    if ($cName === 'sock-freebies' || $cId === 6 || ($cName === 'socks' && $price == 0.00)) {
        $hasFreeSocksInOrder = true;
        $freeSockItemName = $oi['Product_Name'];
    }
}
?>

<div class="store-content">
    <style>
        .summary-wrap {
            max-width: 680px;
            margin: 0 auto;
            padding-top: 15px;
        }

        .success-alert {
            background: rgba(16, 185, 129, 0.1);
            border: 1px solid rgba(16, 185, 129, 0.3);
            border-radius: var(--radius-md);
            padding: 16px;
            text-align: center;
            margin-bottom: 20px;
        }

        .success-icon {
            font-size: 2.2rem;
            color: var(--status-success);
            margin-bottom: 8px;
        }

        .success-title {
            font-size: 1.2rem;
            font-weight: 800;
            color: var(--text-primary);
            margin-bottom: 4px;
        }

        .success-desc {
            font-size: 0.82rem;
            color: var(--text-secondary);
            line-height: 1.5;
            max-width: 500px;
            margin: 0 auto;
        }

        .grid-summary {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 16px;
            margin-bottom: 20px;
        }

        @media (max-width: 768px) {
            .grid-summary {
                grid-template-columns: 1fr;
            }
        }

        .info-card {
            background: var(--bg-secondary);
            border: 1px solid var(--border-color);
            border-radius: var(--radius-md);
            padding: 20px 22px;
        }

        .info-title {
            font-size: 0.9rem;
            font-weight: 800;
            letter-spacing: 0.05em;
            text-transform: uppercase;
            color: var(--text-secondary);
            margin-bottom: 16px;
            border-bottom: 1px solid var(--border-light);
            padding-bottom: 10px;
            display: flex;
            align-items: center;
            gap: 8px;
        }

        .data-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 16px;
            margin-bottom: 12px;
            padding: 4px 0;
        }

        .data-row:last-child {
            margin-bottom: 0;
        }

        .data-label {
            color: var(--text-muted);
            font-weight: 600;
            font-size: 0.82rem;
            flex-shrink: 0;
            margin-right: 8px;
        }

        .data-val {
            color: var(--text-primary);
            font-weight: 700;
            font-size: 0.86rem;
            text-align: right;
            word-break: break-word;
        }

        .items-card {
            background: var(--bg-secondary);
            border: 1px solid var(--border-color);
            border-radius: var(--radius-md);
            padding: 16px;
        }

            .i-row {
                display: grid;
                grid-template-columns: 50px 1fr auto auto;
                gap: 12px;
                align-items: center;
                padding: 10px 0;
                border-bottom: 1px solid var(--border-light);
            }

            .i-row:last-child {
                border-bottom: none;
            }

            .i-img {
                width: 50px;
                height: 50px;
                background: rgba(255, 255, 255, 0.03);
                border: 1px solid var(--border-color);
                border-radius: var(--radius-sm);
                padding: 4px;
            }

            .i-img img {
                width: 100%;
                height: 100%;
                object-fit: contain;
            }

            .i-meta h4 {
                margin: 0 0 2px 0;
                font-size: 0.88rem;
                color: var(--text-primary);
                font-weight: 700;
                line-height: 1.3;
            }

            .i-meta span {
                color: var(--text-muted);
                font-size: 0.75rem;
                font-weight: 600;
                display: block;
            }

            .i-price {
                font-weight: 600;
                font-size: 0.8rem;
                color: var(--text-secondary);
            }

            .i-subtot {
                font-weight: 800;
                font-size: 0.88rem;
                color: var(--text-primary);
            }

            .totals-box {
                border-top: 2px dashed var(--border-color);
                padding-top: 14px;
                margin-top: 8px;
                display: flex;
                flex-direction: column;
                align-items: flex-end;
                gap: 8px;
            }

            .t-row {
                display: flex;
                justify-content: space-between;
                width: 100%;
                max-width: 260px;
            }

            .t-label {
                color: var(--text-muted);
                font-weight: 700;
                font-size: 0.78rem;
            }

            .t-val {
                font-weight: 800;
                font-size: 0.82rem;
                color: var(--text-primary);
            }

            .t-val.grand {
                font-size: 1.15rem;
                color: var(--accent-primary);
            }

            .action-foot {
                margin-top: 20px;
                text-align: center;
            }

            .timeline-card {
                background: var(--bg-secondary);
                border: 1px solid var(--border-color);
                border-radius: var(--radius-md);
                padding: 16px 20px;
                margin-bottom: 20px;
                box-shadow: 0 4px 15px rgba(0, 0, 0, 0.05);
            }

            .timeline-title {
                font-size: 0.9rem;
                font-weight: 800;
                text-transform: uppercase;
                letter-spacing: 0.05em;
                color: var(--text-primary);
                margin-bottom: 14px;
                border-bottom: 1px solid var(--border-light);
                padding-bottom: 8px;
                display: flex;
                align-items: center;
                gap: 8px;
            }

            .track-step {
                display: flex;
                position: relative;
                padding-bottom: 12px;
            }

            .track-step:last-child {
                padding-bottom: 0;
            }

            .track-icon {
                position: relative;
                z-index: 2;
                background: var(--bg-secondary);
                width: 16px;
                height: 16px;
                display: flex;
                align-items: center;
                justify-content: center;
                border-radius: 50%;
                font-size: 0.85rem;
            }

            .track-line {
                position: absolute;
                top: 16px;
                bottom: 0;
                left: 7px;
                width: 2px;
                background: var(--border-light);
                z-index: 1;
            }

            .track-line.completed {
                background: var(--status-success);
            }

            .track-content {
                margin-left: 12px;
                margin-top: 0px;
            }

            .track-label {
                font-weight: 700;
                font-size: 0.85rem;
            }

            .item-review-wrap {
                margin-top: 12px;
                padding: 16px 20px;
                background: rgba(255, 255, 255, 0.02);
                border: 1px solid var(--border-light);
                border-radius: var(--radius-md);
                font-size: 0.95rem;
                text-align: left;
            }

            .review-header {
                display: flex;
                justify-content: space-between;
                align-items: center;
                margin-bottom: 8px;
            }

            .review-stars {
                color: #f59e0b;
            }

            .review-comment {
                color: var(--text-secondary);
                margin: 6px 0 10px 0;
                line-height: 1.5;
                font-style: italic;
            }

            .review-images {
                display: flex;
                gap: 10px;
                margin-top: 10px;
                flex-wrap: wrap;
            }

            .review-img-thumb {
                width: 65px;
                height: 65px;
                object-fit: cover;
                border-radius: var(--radius-sm);
                border: 1px solid var(--border-color);
                cursor: pointer;
                transition: all 0.2s ease;
            }

            .review-img-thumb:hover {
                transform: scale(1.05);
                border-color: var(--accent-primary);
            }

            .btn-review-trigger {
                padding: 8px 16px;
                font-size: 0.85rem;
                font-weight: 700;
                text-transform: uppercase;
                letter-spacing: 0.03em;
                border-radius: var(--radius-sm);
                background: var(--accent-primary);
                color: #fff;
                border: none;
                cursor: pointer;
                transition: all 0.2s ease;
                display: inline-flex;
                align-items: center;
                gap: 6px;
            }

            .btn-review-trigger.edit-mode {
                background: transparent;
                border: 1px solid var(--accent-primary);
                color: var(--accent-primary);
            }

            .btn-review-trigger:hover {
                background: var(--accent-hover);
                color: #fff;
            }

            .star-select-btn {
                transition: transform 0.2s ease, color 0.2s ease;
            }

            .star-select-btn:hover {
                transform: scale(1.2);
            }
    </style>

    <div class="summary-wrap fade-in">

        <?php if ($order['Status'] === 'Payment Verification'): ?>
            <!-- SUCCESS BANNER FOR NEW ORDERS -->
            <div class="success-alert">
                <i class="fas fa-check-circle success-icon"></i>
                <h1 class="success-title">Thank you for your order!</h1>
                <p class="success-desc">
                    Your payment proof has been submitted successfully.<br>
                    Your order is now waiting for admin verification.<br>
                    You will be notified once your payment has been verified.
                </p>
            </div>
        <?php endif; ?>

        <!-- ORDER TRACKING TIMELINE -->
        <div class="timeline-card">
            <h3 class="timeline-title"><i class="fas fa-map-marker-alt"></i> Order Tracking Progress</h3>
            <?php
            $standard_steps = [
                'Payment Verification',
                'Preparing Order',
                'Preparing to Ship',
                'Rider Assigned',
                'Out for Delivery',
                'Delivered',
                'Completed'
            ];

            $curr = strtoupper($order['Status']);
            $cIndex = -1;

            if ($curr === 'PAYMENT VERIFICATION' || $curr === 'RE-UPLOAD PROOF OF PAYMENT')
                $cIndex = 0;
            else if ($curr === 'PREPARING ORDER')
                $cIndex = 1;
            else if ($curr === 'PREPARING TO SHIP')
                $cIndex = 2;
            else if ($curr === 'RIDER ASSIGNED' || $curr === 'SHIPPED')
                $cIndex = 3;
            else if ($curr === 'OUT FOR DELIVERY' || $curr === 'DELIVERY CONCERN' || $curr === 'DELIVERY CONFIRMATION' || $curr === 'DELIVERY CONFIRMATION PENDING' || $curr === 'DELIVERY ISSUE')
                $cIndex = 4;
            else if ($curr === 'DELIVERED')
                $cIndex = 5;
            else if ($curr === 'COMPLETED')
                $cIndex = 6;
            else if ($curr === 'CANCELLED')
                $cIndex = -99;
            ?>
            <div style="margin-left: 10px;">
                <?php foreach ($standard_steps as $idx => $step):
                    $is_completed = ($cIndex !== -99 && $idx < $cIndex) || $curr === 'Completed';
                    $is_current = ($idx === $cIndex);

                    $icon = $is_completed ? 'fa-check-circle' : ($is_current ? 'fa-circle' : 'fa-circle');
                    $iconType = $is_completed ? 'fas' : ($is_current ? 'fas' : 'far');

                    $color = $is_completed ? 'var(--status-success)' : ($is_current ? 'var(--accent-primary)' : 'var(--text-muted)');
                    $textColor = $is_completed ? 'var(--text-primary)' : ($is_current ? 'var(--accent-primary)' : 'var(--text-muted)');

                    $step_label = $step;
                    $extra_msg = '';

                    if ($is_current && $curr === 'RE-UPLOAD PROOF OF PAYMENT') {
                        $color = '#f59e0b';
                        $textColor = '#f59e0b';
                        $extra_msg = '<div style="margin-top:14px; padding:16px; background:rgba(245,158,11,0.06); border:1px solid rgba(245,158,11,0.25); border-radius:var(--radius-md); max-width:420px;">
                            <span style="display:block;font-size:0.9rem;margin-bottom:10px;color:#f59e0b;font-weight:700;"><i class="fas fa-exclamation-triangle"></i> Action Required: Please re-upload proof of payment.</span>
                            <form id="reuploadPopForm" enctype="multipart/form-data" style="display:flex; flex-direction:column; gap:10px;">
                                <input type="hidden" name="order_id" value="' . (int) $order_id . '">
                                <input type="file" name="proof_image" id="reuploadPopInput" accept="image/jpeg,image/png,image/jpg" required
                                    style="font-size:0.85rem; color:var(--text-secondary);">
                                <button type="submit" class="btn" style="align-self:flex-start; padding:10px 18px; font-size:0.85rem; font-weight:700;">
                                    <i class="fas fa-upload"></i> Submit Proof of Payment
                                </button>
                                <div id="reuploadPopMsg" style="font-size:0.82rem; display:none;"></div>
                            </form>
                        </div>';
                    }
                    if ($cIndex === -99) {
                        $color = 'var(--text-muted)';
                        $textColor = 'var(--text-muted)';
                    }

                    if ($step === 'Out for Delivery' && $cIndex >= 4 && isset($order['Shipping_Fee']) && $order['Shipping_Fee'] !== null) {
                        $extra_msg = '<div style="margin-top: 4px; font-size: 0.9rem; color: var(--text-muted); font-weight: 500;">
                            Shipping Fee (COD): <strong style="color: var(--text-primary);">₱' . number_format($order['Shipping_Fee'], 2) . '</strong>
                        </div>';
                    }
                    ?>
                    <div class="track-step">
                        <div class="track-icon">
                            <i class="<?= $iconType ?> <?= $icon ?>" style="color: <?= $color ?>;"></i>
                            <?php if ($idx < count($standard_steps) - 1): ?>
                                <div class="track-line <?= $is_completed ? 'completed' : '' ?>"></div>
                            <?php endif; ?>
                        </div>
                        <div class="track-content">
                            <div class="track-label" style="color: <?= $textColor ?>;"><?= $step_label ?></div>
                            <?= $extra_msg ?>
                        </div>
                    </div>
                <?php endforeach; ?>

                <?php if ($cIndex === -99): ?>
                    <div class="track-step" style="margin-top: 15px;">
                        <div class="track-icon">
                            <i class="fas fa-times-circle" style="color: var(--status-error);"></i>
                        </div>
                        <div class="track-content">
                            <div class="track-label" style="color: var(--status-error);">Order Cancelled</div>
                            <span style="display:block;font-size:0.9rem;margin-top:4px;color:var(--text-muted);">This order
                                has been cancelled and closed.</span>
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ($curr === 'DELIVERY CONCERN' || $curr === 'DELIVERY CONFIRMATION PENDING' || $curr === 'DELIVERY ISSUE' || $curr === 'PENDING DELIVERY CONFIRMATION'): ?>
                    <div
                        style="margin-top:18px; padding:16px 18px; background:rgba(245,158,11,0.08); border:1px solid rgba(245,158,11,0.35); border-radius:var(--radius-md); display:flex; gap:14px; align-items:flex-start;">
                        <i class="fas fa-exclamation-triangle" style="color:#f59e0b; font-size:1.4rem; margin-top:2px;"></i>
                        <div>
                            <div style="font-weight:800; color:#f59e0b; margin-bottom:4px;">
                                <?php
                                if ($curr === 'DELIVERY CONFIRMATION PENDING' || $curr === 'PENDING DELIVERY CONFIRMATION') {
                                    echo 'Delivery Confirmation Pending';
                                } elseif ($curr === 'DELIVERY ISSUE') {
                                    echo 'Delivery Issue';
                                } else {
                                    echo 'Delivery Concern Reported';
                                }
                                ?>
                            </div>
                            <div style="font-size:0.88rem; color:var(--text-secondary); line-height:1.5;">
                                <?php if ($curr === 'DELIVERY CONFIRMATION PENDING' || $curr === 'PENDING DELIVERY CONFIRMATION'): ?>
                                    We are still waiting for your delivery confirmation. Please confirm once the order has been
                                    received.
                                <?php elseif ($curr === 'DELIVERY ISSUE'): ?>
                                    This order has been flagged as a delivery issue and is under review by the admin team.
                                <?php else: ?>
                                    We've recorded that you have not yet received this order. Our staff will contact you to
                                    verify and resolve this concern. Please keep your phone available.
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <?php if (strcasecmp($order['Status'], 'Delivered') === 0): ?>
            <div class="info-card" style="margin-bottom:16px; text-align:center; padding: 16px;">
                <h3
                    style="margin-top:0; font-size:0.95rem; color:var(--text-primary); font-weight:800; text-transform:uppercase;">
                    <i class="fas fa-shipping-fast" style="color:var(--accent-hover);"></i> Has your order arrived?
                </h3>
                <p style="color:var(--text-muted); font-size: 0.8rem; margin-bottom:12px; line-height: 1.4;">Please click
                    the button below to confirm that you
                    have received all items in this order. This will mark the order as completed and unlock product reviews.
                </p>
                <button type="button" class="btn" id="btnMarkReceived"
                    style="padding:6px 16px; height: 32px; font-size: 0.78rem; font-weight:800; text-transform:uppercase;"><i
                        class="fas fa-check-circle"></i> Mark as Received</button>
            </div>
        <?php endif; ?>
        <?php if (!empty($order['Rider_Name'])): ?>
            <div class="info-card"
                style="margin-bottom:16px; background: rgba(59, 130, 246, 0.05); border: 1px solid rgba(59, 130, 246, 0.3); padding: 16px;">
                <h3 class="info-title"
                    style="color: #60a5fa; margin-bottom: 10px; font-size: 0.88rem; border-bottom: 1px solid rgba(59,130,246,0.2); padding-bottom: 6px;">
                    <i class="fas fa-motorcycle"></i>
                    Assigned Delivery Rider
                </h3>
                <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px;">
                    <div>
                        <span
                            style="font-size: 0.72rem; color: var(--text-muted); display: block; text-transform: uppercase; font-weight: 700;">Rider
                            Name</span>
                        <span
                            style="font-size: 0.85rem; color: var(--text-primary); font-weight: 800; display: block; margin-top: 2px;">
                            <i class="fas fa-user"
                                style="margin-right: 4px; color: #60a5fa;"></i><?= htmlspecialchars($order['Rider_Name']) ?>
                        </span>
                    </div>
                    <div>
                        <span
                            style="font-size: 0.72rem; color: var(--text-muted); display: block; text-transform: uppercase; font-weight: 700;">Contact
                            Number</span>
                        <span
                            style="font-size: 0.85rem; color: var(--text-primary); font-weight: 800; display: block; margin-top: 2px;">
                            <i class="fas fa-phone"
                                style="margin-right: 4px; color: #10b981;"></i><?= htmlspecialchars($order['Rider_Contact'] ?: '—') ?>
                        </span>
                    </div>
                    <?php if (!empty($order['Rider_Vehicle'])): ?>
                        <div>
                            <span
                                style="font-size: 0.72rem; color: var(--text-muted); display: block; text-transform: uppercase; font-weight: 700;">Vehicle
                                / Plate</span>
                            <span
                                style="font-size: 0.85rem; color: var(--text-primary); font-weight: 800; display: block; margin-top: 2px;">
                                <i class="fas fa-car"
                                    style="margin-right: 4px; color: #f59e0b;"></i><?= htmlspecialchars($order['Rider_Vehicle']) ?>
                            </span>
                        </div>
                    <?php endif; ?>
                    <?php if (!empty($order['Est_Delivery_Time'])): ?>
                        <div>
                            <span
                                style="font-size: 0.72rem; color: var(--text-muted); display: block; text-transform: uppercase; font-weight: 700;">Estimated
                                Arrival</span>
                            <span
                                style="font-size: 0.85rem; color: var(--text-primary); font-weight: 800; display: block; margin-top: 2px;">
                                <i class="far fa-clock"
                                    style="margin-right: 4px; color: #a855f7;"></i><?= htmlspecialchars($order['Est_Delivery_Time']) ?>
                            </span>
                        </div>
                    <?php endif; ?>
                </div>
                <?php if (!empty($order['Delivery_Notes'])): ?>
                    <div
                        style="margin-top: 10px; padding-top: 8px; border-top: 1px dashed rgba(255, 255, 255, 0.1); font-size: 0.78rem; color: var(--text-secondary);">
                        <strong style="color: var(--text-primary);"><i class="fas fa-info-circle"></i> Delivery Note:</strong>
                        <?= htmlspecialchars($order['Delivery_Notes']) ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <!-- FREE SOCKS PROMOTION NOTE -->
        <?php if ($hasFreeSocksInOrder): ?>
            <div
                style="background: rgba(16, 185, 129, 0.08); border: 1px solid rgba(16, 185, 129, 0.3); border-radius: var(--radius-md); padding: 14px 18px; margin-bottom: 20px; display: flex; align-items: center; gap: 14px;">
                <i class="fas fa-gift" style="font-size: 1.6rem; color: #10B981;"></i>
                <div>
                    <div style="font-weight: 800; color: #10B981; font-size: 0.95rem; margin-bottom: 2px;">🎁 Free Socks
                        Included!</div>
                    <div style="font-size: 0.85rem; color: var(--text-secondary); line-height: 1.4;">
                        This order includes <strong>1x Free Socks
                            (<?= htmlspecialchars($freeSockItemName ?: '3-Stripes High Crew Socks') ?>)</strong> as a
                        complimentary gift with your shoe purchase.
                    </div>
                </div>
            </div>
        <?php elseif ($hasShoesInOrder): ?>
            <div
                style="background: rgba(245, 158, 11, 0.08); border: 1px solid rgba(245, 158, 11, 0.3); border-radius: var(--radius-md); padding: 14px 18px; margin-bottom: 20px; display: flex; align-items: center; gap: 14px;">
                <i class="fas fa-exclamation-circle" style="font-size: 1.6rem; color: #F59E0B;"></i>
                <div>
                    <div style="font-weight: 800; color: #F59E0B; font-size: 0.95rem; margin-bottom: 2px;">Free Socks
                        Status: Out of Stock</div>
                    <div style="font-size: 0.85rem; color: var(--text-secondary); line-height: 1.4;">
                        This order contains shoes, but free socks were not included because free socks were <strong>Out of
                            Stock</strong> in inventory at the time of checkout.
                    </div>
                </div>
            </div>
        <?php else: ?>
            <div
                style="background: rgba(255, 255, 255, 0.02); border: 1px solid var(--border-light); border-radius: var(--radius-md); padding: 14px 18px; margin-bottom: 20px; display: flex; align-items: center; gap: 14px;">
                <i class="fas fa-socks" style="font-size: 1.5rem; color: var(--text-muted);"></i>
                <div>
                    <div style="font-weight: 800; color: var(--text-primary); font-size: 0.95rem; margin-bottom: 2px;">Free
                        Socks Promotion</div>
                    <div style="font-size: 0.85rem; color: var(--text-muted); line-height: 1.4;">
                        Free socks are automatically included with <strong>Shoe orders</strong> (subject to stock
                        availability).
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <div class="grid-summary">
            <!-- CUSTOMER INFO -->
            <div class="info-card">
                <h3 class="info-title"><i class="fas fa-user-circle"></i> Customer Information</h3>
                <div class="data-row">
                    <span class="data-label">Full Name</span>
                    <span class="data-val">
                        <?= htmlspecialchars($order['Full_Name']) ?>
                    </span>
                </div>
                <div class="data-row">
                    <span class="data-label">Email Address</span>
                    <span class="data-val">
                        <?= htmlspecialchars($order['Email']) ?>
                    </span>
                </div>
                <div class="data-row">
                    <span class="data-label">Contact Number</span>
                    <span class="data-val">
                        <?= htmlspecialchars($order['Contact_Number'] ?: 'Not provided in profile') ?>
                    </span>
                </div>
                <div class="data-row">
                    <span class="data-label">Delivery Address</span>
                    <span class="data-val" style="white-space: pre-wrap;">
                        <?= htmlspecialchars($order['Address'] ?? 'Pending Update') ?>
                    </span>
                </div>
            </div>

            <!-- PAYMENT INFO -->
            <div class="info-card">
                <h3 class="info-title"><i class="fas fa-money-check-alt"></i> Payment Information</h3>
                <div class="data-row">
                    <span class="data-label">Transaction Number</span>
                    <span class="data-val">
                        <?= htmlspecialchars($order['Sales_Transaction_Number'] ?: $order['Transaction_Number'] ?: 'N/A') ?>
                    </span>
                </div>
                <div class="data-row">
                    <span class="data-label">Payment Method</span>
                    <span class="data-val" style="color:var(--accent-hover);">
                        <?= htmlspecialchars($order['Payment_Method'] ?? 'Unknown Gateway') ?>
                    </span>
                </div>
                <div class="data-row">
                    <span class="data-label">Payment Status</span>
                    <span class="data-val" style="color:#F59E0B;">
                        <?= htmlspecialchars($order['Status']) ?>
                    </span>
                </div>
                <div class="data-row">
                    <span class="data-label">Submitted On</span>
                    <?php
                    $dt = new DateTime($order['Created_At']);
                    $formatted = $dt->format('M d, Y • h:i A');
                    ?>
                    <span class="data-val">
                        <?= $formatted ?>
                    </span>
                </div>
            </div>
        </div>

        <!-- ORDER LINE ITEMS -->
        <div class="items-card">
            <h3 class="info-title"><i class="fas fa-box-open"></i> Ordered Items</h3>

            <?php
            $itemCount = 0;
            foreach ($order_items as $i):
                $itemCount += $i['Quantity'];
                $img = store_resolve_product_image_url($i['display_image'] ?? '', $i['Image_Path'] ?? '');
                ?>
                <div class="i-row" style="border-bottom:none; padding-bottom:10px;">
                    <div class="i-img">
                        <img src="<?= htmlspecialchars($img) ?>" alt="Product"
                            onerror="this.onerror=null;this.src='/INVENTORY_SYSTEM/IMAGES/placeholder.png';">
                    </div>
                    <div class="i-meta">
                        <h4>
                            <?= htmlspecialchars($i['Product_Name']) ?>
                        </h4>
                        <span>Qty:
                            <?= $i['Quantity'] ?>
                        </span>
                        <?php
                        $variantDetails = [];
                        $sizeDetails = trim(($i['Size'] ?? '') . ' ' . ($i['Size_Unit'] ?? ''));
                        if ($sizeDetails !== '') {
                            $variantDetails[] = 'Size: ' . $sizeDetails;
                        }
                        if (!empty($i['Color_Name'])) {
                            $variantDetails[] = 'Color: ' . $i['Color_Name'];
                        }
                        ?>
                        <?php if (!empty($variantDetails)): ?>
                            <span style="display:block; margin-top:3px; color:var(--text-muted); font-size:0.76rem;">
                                <?= htmlspecialchars(implode(' | ', $variantDetails)) ?>
                            </span>
                        <?php endif; ?>
                    </div>
                    <div class="i-price">₱
                        <?= number_format($i['Price'], 2) ?> each
                    </div>
                    <div class="i-subtot">₱
                        <?= number_format($i['Price'] * $i['Quantity'], 2) ?>
                    </div>
                </div>

                <?php if (strcasecmp($order['Status'], 'Completed') === 0 && !empty($i['Sales_Item_ID'])): ?>
                    <div
                        style="padding-bottom: 20px; border-bottom: 1px solid var(--border-light); margin-top: -5px; margin-bottom: 10px;">
                        <?php if (!empty($i['Review_ID'])): ?>
                            <div class="item-review-wrap">
                                <div class="review-header">
                                    <span class="review-stars">
                                        <?php for ($star = 1; $star <= 5; $star++): ?>
                                            <i class="<?= $star <= (int) $i['Rating'] ? 'fas' : 'far' ?> fa-star"></i>
                                        <?php endfor; ?>
                                    </span>
                                    <span style="color:var(--text-muted); font-size:0.8rem; font-weight:600;">
                                        Reviewed: <?= date('M d, Y', strtotime($i['Review_Created_At'])) ?>
                                    </span>
                                </div>
                                <?php if (!empty($i['Comment'])): ?>
                                    <p class="review-comment">“<?= htmlspecialchars($i['Comment']) ?>”</p>
                                <?php endif; ?>

                                <?php if (!empty($i['Image_Paths'])):
                                    $paths = json_decode($i['Image_Paths'], true);
                                    if (!empty($paths)): ?>
                                        <div class="review-images">
                                            <?php foreach ($paths as $path): ?>
                                                <img src="/INVENTORY_SYSTEM/<?= htmlspecialchars($path) ?>" class="review-img-thumb" alt="Photo"
                                                    onclick="window.open('/INVENTORY_SYSTEM/<?= htmlspecialchars($path) ?>', '_blank')">
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif;
                                endif; ?>

                                <?php
                                $createdTime = strtotime($i['Review_Created_At']);
                                $currentTime = time();
                                if (($currentTime - $createdTime) <= 86400): ?>
                                    <div style="margin-top:12px; text-align:right;">
                                        <button type="button" class="btn-review-trigger edit-mode"
                                            onclick='openReviewModal(<?= (int) $i['Sales_Item_ID'] ?>, <?= (int) $i['Rating'] ?>, <?= json_encode($i['Comment'] ?? '') ?>, "Edit your review")'>
                                            <i class="fas fa-edit"></i> Edit Review
                                        </button>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php else: ?>
                            <div style="text-align: right;">
                                <button type="button" class="btn-review-trigger"
                                    onclick="openReviewModal(<?= (int) $i['Sales_Item_ID'] ?>, 0, '', 'Write a review')">
                                    <i class="fas fa-star"></i> Rate this product
                                </button>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <div style="border-bottom: 1px solid var(--border-light); margin-bottom: 10px;"></div>
                <?php endif; ?>
            <?php endforeach; ?>

            <div class="totals-box">
                <div class="t-row">
                    <span class="t-label">Total Number of Items</span>
                    <span class="t-val">
                        <?= $itemCount ?>
                    </span>
                </div>
                <div class="t-row" style="margin-top:8px;">
                    <span class="t-label" style="font-size:1.2rem;">Grand Total</span>
                    <span class="t-val grand">₱
                        <?= number_format($order['Total_Amount'], 2) ?>
                    </span>
                </div>
            </div>
        </div>

        <div class="action-foot" style="margin-top: 20px; display: flex; justify-content: center; gap: 10px;">
            <a href="index.php" class="btn"
                style="padding:6px 16px; height: 32px; font-size:0.8rem; font-weight:700; display:inline-flex; align-items:center; gap:6px;"><i
                    class="fas fa-shopping-bag"></i> Continue Shopping</a>
            <a href="orders.php" class="btn secondary"
                style="padding:6px 16px; height: 32px; font-size:0.8rem; font-weight:700; display:inline-flex; align-items:center; gap:6px;"><i
                    class="fas fa-history"></i> View My Orders</a>
        </div>

    </div>
</div>

<!-- Review Modal -->
<div id="reviewModal" class="modal"
    style="display:none; position:fixed; z-index:9999; left:0; top:0; width:100%; height:100%; overflow:auto; background-color:rgba(0,0,0,0.85); align-items:center; justify-content:center; padding: 20px;">
    <div
        style="background:var(--bg-secondary); border:1px solid var(--border-color); border-radius:var(--radius-lg); width:100%; max-width:550px; padding:30px; position:relative; box-shadow: 0 10px 25px rgba(0,0,0,0.5);">
        <span id="closeReviewModal"
            style="position:absolute; right:20px; top:15px; color:var(--text-muted); font-size:1.8rem; font-weight:bold; cursor:pointer;"
            onclick="closeModal()">&times;</span>
        <h3 id="modalHeading"
            style="margin-top:0; font-size:1.3rem; color:var(--text-primary); border-bottom:1px solid var(--border-light); padding-bottom:12px; font-weight:800; text-transform:uppercase; letter-spacing: 0.05em;">
            <i class="fas fa-edit"></i> Write a review
        </h3>

        <form id="reviewForm" enctype="multipart/form-data" style="margin-top: 20px;">
            <input type="hidden" name="item_id" id="reviewItemId">

            <div style="margin-bottom:20px;">
                <label
                    style="display:block; margin-bottom:8px; font-weight:700; color:var(--text-primary); text-transform:uppercase; font-size:0.85rem; letter-spacing:0.05em;">Product
                    Rating</label>
                <div class="star-rating-input" style="display:flex; gap:10px; font-size:2rem; color:#444;">
                    <i class="far fa-star star-select-btn" data-val="1" style="cursor:pointer;"
                        onclick="selectStars(1)"></i>
                    <i class="far fa-star star-select-btn" data-val="2" style="cursor:pointer;"
                        onclick="selectStars(2)"></i>
                    <i class="far fa-star star-select-btn" data-val="3" style="cursor:pointer;"
                        onclick="selectStars(3)"></i>
                    <i class="far fa-star star-select-btn" data-val="4" style="cursor:pointer;"
                        onclick="selectStars(4)"></i>
                    <i class="far fa-star star-select-btn" data-val="5" style="cursor:pointer;"
                        onclick="selectStars(5)"></i>
                </div>
                <input type="hidden" name="rating" id="reviewRatingVal" value="0">
            </div>

            <div style="margin-bottom:20px;">
                <label
                    style="display:block; margin-bottom:8px; font-weight:700; color:var(--text-primary); text-transform:uppercase; font-size:0.85rem; letter-spacing:0.05em;">Your
                    Feedback</label>
                <textarea name="comment" id="reviewCommentText" rows="4"
                    placeholder="What did you like or dislike about this product? (Max 500 characters)" maxlength="500"
                    style="width:100%; border:2px solid var(--border-color); border-radius:var(--radius-md); background:var(--bg-primary); color:var(--text-primary); padding:12px; outline:none; font-family:inherit; resize:vertical; font-size:0.95rem;"></textarea>
            </div>

            <div style="margin-bottom:24px;">
                <label
                    style="display:block; margin-bottom:8px; font-weight:700; color:var(--text-primary); text-transform:uppercase; font-size:0.85rem; letter-spacing:0.05em;">Upload
                    Photos (Up to 3, optional)</label>
                <input type="file" name="review_images[]" id="reviewImagesInput" multiple
                    accept="image/jpeg,image/png,image/jpg" style="display:none;" onchange="previewImages(event)">
                <div style="display:flex; gap:12px; align-items:center;">
                    <button type="button" class="btn secondary"
                        onclick="document.getElementById('reviewImagesInput').click()"
                        style="padding:10px 16px; font-size:0.85rem; font-weight:700;"><i class="fas fa-camera"></i>
                        Choose Photos</button>
                    <span id="photoCountLabel" style="color:var(--text-muted); font-size:0.85rem; font-weight:600;">0
                        photos selected</span>
                </div>
                <div id="imagePreviewContainer" style="display:flex; gap:10px; margin-top:12px;"></div>
            </div>

            <div
                style="display:flex; gap:12px; justify-content:flex-end; border-top:1px solid var(--border-light); padding-top:20px;">
                <button type="button" class="btn secondary" onclick="closeModal()"
                    style="padding:10px 20px; font-weight:700;">Cancel</button>
                <button type="submit" class="btn"
                    style="padding:10px 24px; font-weight:800; text-transform:uppercase; letter-spacing:0.03em;"><i
                        class="fas fa-paper-plane"></i> Submit Review</button>
            </div>
        </form>
    </div>
</div>

<script>
    document.addEventListener('DOMContentLoaded', function () {
        // Confirm Order Received
        const btnMarkReceived = document.getElementById('btnMarkReceived');
        if (btnMarkReceived) {
            btnMarkReceived.addEventListener('click', function () {
                if (!confirm('Mark this order as received? This will complete the order and unlock review features.')) {
                    return;
                }
                const btn = this;
                btn.disabled = true;
                btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Processing...';

                fetch('confirm_receive.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded'
                    },
                    body: 'order_id=' + encodeURIComponent(<?= (int) $order_id ?>)
                })
                    .then(r => r.json())
                    .then(data => {
                        if (data.success) {
                            alert('Order confirmed as completed! Thank you.');
                            window.location.reload();
                        } else {
                            alert(data.error || 'An error occurred.');
                            btn.disabled = false;
                            btn.innerHTML = '<i class="fas fa-check-circle"></i> Mark as Received';
                        }
                    })
                    .catch(err => {
                        console.error(err);
                        alert('An error occurred. Please try again.');
                        btn.disabled = false;
                        btn.innerHTML = '<i class="fas fa-check-circle"></i> Mark as Received';
                    });
            });
        }
    });

    // Review Modal Handlers
    function openReviewModal(itemId, rating = 0, comment = '', heading = 'Write a review') {
        document.getElementById('reviewItemId').value = itemId;
        document.getElementById('modalHeading').innerHTML = '<i class="fas fa-edit"></i> ' + heading;
        document.getElementById('reviewCommentText').value = comment;
        document.getElementById('reviewRatingVal').value = rating;
        selectStars(rating);

        // Clear choose photos file input and previews
        document.getElementById('reviewImagesInput').value = '';
        document.getElementById('photoCountLabel').innerText = '0 photos selected';
        document.getElementById('imagePreviewContainer').innerHTML = '';

        const modal = document.getElementById('reviewModal');
        modal.style.display = 'flex';
    }

    function closeModal() {
        document.getElementById('reviewModal').style.display = 'none';
    }

    function selectStars(num) {
        document.getElementById('reviewRatingVal').value = num;
        const stars = document.querySelectorAll('.star-select-btn');
        stars.forEach((s, idx) => {
            if (idx < num) {
                s.className = 'fas fa-star star-select-btn';
                s.style.color = '#f59e0b';
            } else {
                s.className = 'far fa-star star-select-btn';
                s.style.color = '#444';
            }
        });
    }

    function previewImages(event) {
        const files = event.target.files;
        const container = document.getElementById('imagePreviewContainer');
        container.innerHTML = '';

        if (files.length > 3) {
            alert('You can only select up to 3 photos.');
            event.target.value = '';
            document.getElementById('photoCountLabel').innerText = '0 photos selected';
            return;
        }

        document.getElementById('photoCountLabel').innerText = files.length + ' photo(s) selected';

        for (let i = 0; i < files.length; i++) {
            const file = files[i];
            if (!file.type.match('image.*')) continue;

            const reader = new FileReader();
            reader.onload = function (e) {
                const img = document.createElement('img');
                img.src = e.target.result;
                img.style.width = '60px';
                img.style.height = '60px';
                img.style.objectFit = 'cover';
                img.style.borderRadius = 'var(--radius-sm)';
                img.style.border = '1px solid var(--border-color)';
                container.appendChild(img);
            };
            reader.readAsDataURL(file);
        }
    }

    document.getElementById('reviewForm').addEventListener('submit', function (e) {
        e.preventDefault();
        const rating = parseInt(document.getElementById('reviewRatingVal').value);
        if (!rating || rating < 1 || rating > 5) {
            alert('Please choose a star rating.');
            return;
        }

        const formData = new FormData(this);
        const submitBtn = this.querySelector('button[type="submit"]');
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Submitting...';

        fetch('submit_review.php', {
            method: 'POST',
            body: formData
        })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    alert('Review submitted successfully!');
                    closeModal();
                    window.location.reload();
                } else {
                    alert(data.error || 'Failed to submit review.');
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = '<i class="fas fa-paper-plane"></i> Submit Review';
                }
            })
            .catch(err => {
                console.error(err);
                alert('An error occurred. Please try again.');
                submitBtn.disabled = false;
                submitBtn.innerHTML = '<i class="fas fa-paper-plane"></i> Submit Review';
            });
    });

    // Re-upload Proof of Payment (from order tracking timeline)
    document.addEventListener('submit', function (e) {
        if (e.target && e.target.id === 'reuploadPopForm') {
            e.preventDefault();
            const form = e.target;
            const msgDiv = document.getElementById('reuploadPopMsg');
            const submitBtn = form.querySelector('button[type="submit"]');

            const fileInput = document.getElementById('reuploadPopInput');
            if (!fileInput.files.length) {
                msgDiv.style.display = 'block';
                msgDiv.style.color = '#ef4444';
                msgDiv.textContent = 'Please choose an image file.';
                return;
            }

            submitBtn.disabled = true;
            submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Uploading...';
            msgDiv.style.display = 'none';

            const formData = new FormData(form);

            fetch('reupload_payment.php', {
                method: 'POST',
                body: formData
            })
                .then(r => r.json())
                .then(data => {
                    if (data.success) {
                        msgDiv.style.display = 'block';
                        msgDiv.style.color = '#10b981';
                        msgDiv.textContent = 'Proof of payment submitted! Waiting for verification.';
                        setTimeout(() => window.location.reload(), 1200);
                    } else {
                        msgDiv.style.display = 'block';
                        msgDiv.style.color = '#ef4444';
                        msgDiv.textContent = data.error || 'Upload failed. Please try again.';
                        submitBtn.disabled = false;
                        submitBtn.innerHTML = '<i class="fas fa-upload"></i> Submit Proof of Payment';
                    }
                })
                .catch(() => {
                    msgDiv.style.display = 'block';
                    msgDiv.style.color = '#ef4444';
                    msgDiv.textContent = 'Network error. Please try again.';
                    submitBtn.disabled = false;
                    submitBtn.innerHTML = '<i class="fas fa-upload"></i> Submit Proof of Payment';
                });
        }
    });
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>