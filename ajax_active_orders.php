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
    ensureHandledDateColumns($conn);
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
        /*
          Must stay in step with the identical query in POS.php. This endpoint is
          what re-renders the table straight after a status update, so it is the
          one that decides whether an updated row visibly jumps to the top.
          See the note in POS.php for why sales.Handled_Date is not enough.
        */
        ORDER BY GREATEST(
            COALESCE(s.Handled_Date, s.Sale_Date),
            COALESCE(co.Handled_Date, s.Sale_Date),
            COALESCE(act.Transaction_Date, s.Sale_Date)
        ) DESC,
        s.Sale_Date DESC,
        s.Sale_ID DESC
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
            data-status="<?php echo htmlspecialchars($order['Status']); ?>"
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
                    $docRoot = rtrim(str_replace("\\", "/", $_SERVER["DOCUMENT_ROOT"] ?? ''), "/");
                    $scriptDir = rtrim(str_replace("\\", "/", __DIR__), "/");
                    $appRelPath = trim(str_replace($docRoot, "", $scriptDir), "/");
                    $appBase = $appRelPath ? "/" . $appRelPath . "/" : "/";
                    $cleanRef = ltrim(str_replace('\\', '/', $ref), '/');
                    if (stripos($cleanRef, 'INVENTORY_SYSTEM/') === 0) {
                        $cleanRef = substr($cleanRef, strlen('INVENTORY_SYSTEM/'));
                    }
                    $fullProofUrl = $proto . '://' . $host . $appBase . $cleanRef;
                } else {
                    $fullProofUrl = $ref;
                }
                ?>
                <?php if ($has_proof): ?>
                    <button class="action-btn btn-view-proof"
                        onclick="viewProofOfPayment('<?php echo htmlspecialchars($fullProofUrl, ENT_QUOTES); ?>', '<?php echo htmlspecialchars($order['Transaction_Number']); ?>')"
                        title="View Proof of Payment">
                        <svg xmlns="http://www.w3.org/2000/svg" height="15px" viewBox="0 -960 960 960" width="15px" fill="currentColor" style="display:inline-block; vertical-align:middle;"><path d="M240-80q-33 0-56.5-23.5T160-160v-640q0-33 23.5-56.5T240-880h480q33 0 56.5 23.5T800-800v640q0 33-23.5 56.5T720-80H240Zm0-80h480v-640H240v640Zm80-120h320v-80H320v80Zm0-160h320v-80H320v80Zm0-160h320v-80H320v80ZM240-160v-640 640Z"/></svg>
                        <span>View</span>
                    </button>
                <?php else: ?>
                    <span style="font-size: 12px; color: <?php echo $c_muted; ?>;">—</span>
                <?php endif; ?>
            </td>
            <td style="text-align: right;">
                <div style="display: flex; gap: 8px; justify-content: flex-end;" onclick="event.stopPropagation()">
                    <button class="action-btn btn-action-chat"
                        onclick="_openCashierChatFromOrder(<?php echo $order['Customer_ID'] ?? 0; ?>, <?php echo $order['Sale_ID']; ?>)"
                        title="Chat with Customer">
                        <svg xmlns="http://www.w3.org/2000/svg" height="16px" viewBox="0 -960 960 960" width="16px" fill="#2563eb"><path d="M240-400h480v-80H240v80Zm0-120h480v-80H240v80Zm0-120h480v-80H240v80ZM80-80v-720q0-33 23.5-56.5T160-880h640q33 0 56.5 23.5T880-800v480q0 33-23.5 56.5T800-240H240L80-80Zm126-240h594v-480H160v525l46-45Zm-46 0v-480 480Z"/></svg>
                    </button>
                    <button class="action-btn btn-action-status"
                        onclick="openOrderDetailsWithStatusSelector(<?php echo $order['Sale_ID']; ?>, '<?php echo $order['Status']; ?>')"
                        title="Update Order Status">
                        <svg xmlns="http://www.w3.org/2000/svg" height="16px" viewBox="0 -960 960 960" width="16px" fill="#2563eb"><path d="M200-200h57l391-391-57-57-391 391v57Zm-80 80v-170l528-527q12-11 26.5-17t30.5-6q16 0 31 6t26 18l55 56q12 11 17.5 26t5.5 30q0 16-5.5 30.5T817-647L290-120H120Zm640-584-56-56 56 56Zm-141 85-28-29 57 57-29-28Z"/></svg>
                    </button>
                </div>
            </td>
        </tr>
    <?php endforeach; ?>
<?php endif; ?>