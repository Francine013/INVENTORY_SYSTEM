<?php
session_start();
date_default_timezone_set('Asia/Manila');
if (empty($_SESSION['User_id'])) {
    http_response_code(403);
    exit("Unauthorized");
}

require_once "config.php";
$db = new Database();
$conn = $db->getConnection();

$c_text = 'var(--text-primary)';
$c_muted = 'var(--text-secondary)';

try {
    $ordersSql = "
        SELECT 
            s.*,
            COALESCE(co.Proof_Of_Payment, s.Reference_Number) AS Proof_Of_Payment,
            c.Customer_ID, c.First_Name, c.Last_Name, c.FB_Name,
            COALESCE(ca.Contact_Number, co.Delivery_Phone, c.Contact_Number) AS Contact_Number,
            COALESCE(ca.Full_Address, co.Delivery_Address, c.Delivery_Address) AS Delivery_Address
        FROM sales s
        LEFT JOIN customer_orders co ON co.Transaction_Number = s.Transaction_Number
        LEFT JOIN customer c ON s.Customer_ID = c.Customer_ID
        LEFT JOIN activity act ON (act.Activity_Number = s.Transaction_Number AND act.Activity_Type = 'SALE')
        LEFT JOIN customer_addresses ca ON act.Customer_address_ID = ca.Address_ID
        WHERE s.is_Online = 'Yes'
        ORDER BY s.Sale_Date DESC
    ";
    $all_pos_orders = $conn->query($ordersSql)->fetchAll(PDO::FETCH_ASSOC);

    $online_orders_active = [];
    $history_statuses = ['DELIVERED', 'Delivered', 'CANCELLED', 'Cancelled', 'COMPLETED', 'Completed', 'VOIDED'];
    foreach ($all_pos_orders as $order) {
        if (!in_array($order['Status'], $history_statuses)) {
            $online_orders_active[] = $order;
        }
    }
} catch (PDOException $e) {
    http_response_code(500);
    exit("Database Error");
}

if (empty($online_orders_active)): ?>
    <tr>
        <td colspan="5"
            style="padding: 80px; text-align: center; color: var(--text-secondary) !important; background: var(--bg-card) !important;">
            <div style="font-size: 3rem; margin-bottom: 20px; opacity: 0.2;"><i class="fas fa-box-open"></i></div>
            <p style="margin:0; font-size:16px; font-weight: 500; color: var(--text-primary) !important;">No active online
                orders</p>
            <p style="margin:5px 0 0; font-size:13px; color: var(--text-secondary) !important;">New orders will appear here
                automatically</p>
        </td>
    </tr>
<?php else: ?>
    <?php foreach ($online_orders_active as $order):
        $is_awaiting_rider = ($order['Status'] === 'AWAITING_RIDER');
        $row_class = $is_awaiting_rider ? 'awaiting-rider' : '';
        ?>
        <tr class="<?php echo $row_class; ?>"
            onclick="handleOrderRowClick(event, <?php echo $order['Sale_ID']; ?>, '<?php echo $order['Status']; ?>')">
            <td>
                <div style="font-weight: 700; color: <?php echo $c_text; ?> !important; margin-bottom: 4px; font-size: 14px;">
                    <?php echo htmlspecialchars($order['Transaction_Number']); ?>
                </div>
                <div style="font-size: 12px; color: <?php echo $c_muted; ?> !important;">
                    <i class="far fa-clock" style="margin-right:6px;"></i>
                    <?php echo date('M d, Y h:i A', strtotime($order['Sale_Date'])); ?>
                </div>
            </td>
            <td>
                <?php
                $cust_name = trim(($order['First_Name'] ?? '') . ' ' . ($order['Last_Name'] ?? ''));
                if (empty($cust_name))
                    $cust_name = $order['FB_Name'] ?? 'Walk-in';
                ?>
                <div style="font-weight: 600; font-size: 14px; color: <?php echo $c_text; ?>;">
                    <?php echo htmlspecialchars($cust_name); ?>
                </div>
                <?php if (!empty($order['Delivery_Address'])): ?>
                    <div
                        style="font-size: 11px; color: <?php echo $c_muted; ?>; margin-top: 2px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 200px;">
                        <i class="fas fa-map-marker-alt" style="margin-right:6px;"></i>
                        <?php echo htmlspecialchars($order['Delivery_Address']); ?>
                    </div>
                <?php endif; ?>
            </td>
            <td>
                <?php
                $status = $order['Status'];
                $displayStatus = $status;
                if ($status === 'AWAITING_RIDER')
                    $displayStatus = 'Rider Not Assigned';
                elseif ($status === 'CONFIRMED')
                    $displayStatus = 'Order Placed';
                ?>
                <span class="status-badge <?php echo strtolower(str_replace(' ', '-', $status)); ?>">
                    <i class="fas fa-circle" style="font-size: 8px;"></i>
                    <?php echo $displayStatus; ?>
                </span>
            </td>
            <td style="font-weight: 700; color: <?php echo $c_text; ?>; font-size: 15px;">
                ₱
                <?php echo number_format($order['Total'], 2); ?>
            </td>
            <td onclick="event.stopPropagation()">
                <?php
                $ref = trim($order['Proof_Of_Payment'] ?? $order['Reference_Number'] ?? '');
                $has_proof = ($ref !== '' && (stripos($ref, 'uploads/') === 0 || stripos($ref, 'http://') === 0 || stripos($ref, 'https://') === 0 || stripos($ref, '/uploads/') === 0 || stripos($ref, '\\uploads\\') !== false || stripos($ref, 'upload') !== false));

                if ($has_proof && stripos($ref, 'http') !== 0) {
                    $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
                    $host = $_SERVER['HTTP_HOST'];
                    $appBase = "/INVENTORY_SYSTEM/";
                    $cleanRef = ltrim(str_replace('\\', '/', $ref), '/');
                    if (stripos($cleanRef, 'INVENTORY_SYSTEM') === 0) {
                        $cleanRef = substr($cleanRef, strlen('INVENTORY_SYSTEM'));
                        $cleanRef = ltrim($cleanRef, '/');
                    }
                    $fullProofUrl = $proto . '://' . $host . $appBase . $cleanRef;
                } else {
                    $fullProofUrl = $ref;
                }
                ?>
                <?php if ($has_proof): ?>
                    <button class="action-btn primary"
                        onclick="viewProofOfPayment('<?php echo htmlspecialchars($fullProofUrl, ENT_QUOTES); ?>', '<?php echo htmlspecialchars($order['Transaction_Number']); ?>')"
                        title="View Proof of Payment"
                        style="width: auto; padding: 0 12px; gap: 6px; font-size: 12px; font-weight: 600;">
                        <i class="fas fa-receipt"></i> View
                    </button>
                <?php else: ?>
                    <span style="font-size: 12px; color: <?php echo $c_muted; ?>;">—</span>
                <?php endif; ?>
            </td>
            <td style="text-align: right;">
                <div style="display: flex; gap: 8px; justify-content: flex-end;" onclick="event.stopPropagation()">
                    <button class="action-btn primary"
                        onclick="openOrderDetailsWithStatusSelector(<?php echo $order['Sale_ID']; ?>, '<?php echo $order['Status']; ?>')"
                        title="Update Order Status"><i class="fas fa-pen"></i></button>
                </div>
            </td>
        </tr>
    <?php endforeach; ?>
<?php endif; ?>