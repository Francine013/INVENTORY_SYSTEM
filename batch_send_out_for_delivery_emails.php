<?php
session_start();
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/includes/mailer_config.php';

// Security: Web execution requires an authenticated ADMIN session.
// CLI (php batch_send_out_for_delivery_emails.php) remains supported for cron.
if (php_sapi_name() !== 'cli') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Content-Type: application/json');
        http_response_code(405);
        no_cache_json_headers();
        echo json_encode(['success' => false, 'error' => 'This action must be submitted as a POST request.']);
        exit;
    }

    $jsonConn = require_json_auth(['ADMIN']);
    no_cache_json_headers();
}

try {
    $db = new Database();
    $conn = $db->getConnection();

    // Ensure Out_For_Delivery_Email_Sent column exists
    try {
        $check = $conn->query("SHOW COLUMNS FROM sales LIKE 'Out_For_Delivery_Email_Sent'");
        if ($check && $check->rowCount() == 0) {
            $conn->exec("ALTER TABLE sales ADD COLUMN Out_For_Delivery_Email_Sent TINYINT(1) NOT NULL DEFAULT 0");
        }
        $checkCo = $conn->query("SHOW COLUMNS FROM customer_orders LIKE 'Out_For_Delivery_Email_Sent'");
        if ($checkCo && $checkCo->rowCount() == 0) {
            $conn->exec("ALTER TABLE customer_orders ADD COLUMN Out_For_Delivery_Email_Sent TINYINT(1) NOT NULL DEFAULT 0");
        }
    } catch (Exception $eCol) {
        // Ignore column check errors if already present
    }

    // Query all orders that are Out for Delivery and haven't had an email sent yet
    $stmt = $conn->prepare("
        SELECT 
            s.Sale_ID, 
            s.Transaction_Number, 
            s.Status,
            COALESCE(NULLIF(c.Email, ''), u.Email) AS Customer_Email,
            COALESCE(NULLIF(co.Delivery_Name, ''), COALESCE(c.Full_Name, CONCAT_WS(' ', c.First_Name, c.Last_Name), CONCAT_WS(' ', u.First_Name, u.Last_Name))) AS Customer_Name,
            COALESCE(s.Out_For_Delivery_Email_Sent, 0) AS Email_Sent
        FROM sales s
        LEFT JOIN customer_orders co ON co.Transaction_Number = s.Transaction_Number
        LEFT JOIN customer c ON c.Customer_ID = COALESCE(co.Customer_ID, s.Customer_ID)
        LEFT JOIN users u ON u.User_id = COALESCE(s.Customer_ID, co.Customer_ID)
        WHERE UPPER(s.Status) IN ('OUT FOR DELIVERY', 'OUT_FOR_DELIVERY')
    ");
    $stmt->execute();
    $orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $sentCount = 0;
    $skippedCount = 0;
    $failedCount = 0;
    $results = [];

    foreach ($orders as $ord) {
        $saleId = (int) $ord['Sale_ID'];
        $transNum = $ord['Transaction_Number'];
        $email = $ord['Customer_Email'];
        $alreadySent = intval($ord['Email_Sent']) === 1;

        if ($alreadySent) {
            $skippedCount++;
            $results[] = [
                'sale_id' => $saleId,
                'transaction_number' => $transNum,
                'email' => $email,
                'status' => 'SKIPPED_ALREADY_SENT',
                'message' => 'Email was already sent previously.'
            ];
            continue;
        }

        if (empty($email)) {
            $failedCount++;
            $results[] = [
                'sale_id' => $saleId,
                'transaction_number' => $transNum,
                'email' => 'N/A',
                'status' => 'FAILED_NO_EMAIL',
                'message' => 'Customer has no registered email address.'
            ];
            continue;
        }

        // Trigger sendOutForDeliveryEmail
        $success = sendOutForDeliveryEmail($conn, $saleId, false);
        if ($success) {
            $sentCount++;
            $results[] = [
                'sale_id' => $saleId,
                'transaction_number' => $transNum,
                'email' => $email,
                'status' => 'SENT_SUCCESSFULLY',
                'message' => 'Email dispatched successfully.'
            ];
        } else {
            $failedCount++;
            $results[] = [
                'sale_id' => $saleId,
                'transaction_number' => $transNum,
                'email' => $email,
                'status' => 'FAILED_SENDING',
                'message' => 'PHPMailer error or mail dispatch failed.'
            ];
        }
    }

    $response = [
        'success' => true,
        'summary' => [
            'total_out_for_delivery_orders' => count($orders),
            'emails_sent_now' => $sentCount,
            'emails_skipped_anti_spam' => $skippedCount,
            'emails_failed_or_no_email' => $failedCount
        ],
        'details' => $results
    ];

    if (isset($_GET['format']) && $_GET['format'] === 'json') {
        header('Content-Type: application/json');
        echo json_encode($response, JSON_PRETTY_PRINT);
        exit;
    }

    // Default HTML Output for easy viewing in browser
    header('Content-Type: text/html; charset=UTF-8');
    ?>
    <!DOCTYPE html>
    <html lang="en">

    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Out for Delivery Email Dispatcher</title>
        <style>
            *,
            *::before,
            *::after {
                box-sizing: border-box;
                margin: 0;
                padding: 0;
            }

            body, button, input, select, textarea, table, th, td {
                font-family: 'Jakarta Sans', sans-serif;
            }

            body {
                background: #080304;
                background-image:
                    radial-gradient(circle at 90% 10%, rgba(90, 20, 20, 0.5) 0%, transparent 55%),
                    radial-gradient(circle at 10% 90%, rgba(55, 55, 55, 0.3) 0%, transparent 50%);
                color: #e5e7eb;
                min-height: 100vh;
                padding: 40px 20px;
            }

            .wrapper {
                max-width: 900px;
                margin: 0 auto;
            }

            /* Header */
            .page-header {
                display: flex;
                align-items: center;
                gap: 14px;
                margin-bottom: 28px;
            }

            .page-header .icon-wrap {
                width: 48px;
                height: 48px;
                background: rgba(176, 0, 32, 0.15);
                border: 1.5px solid rgba(176, 0, 32, 0.5);
                border-radius: 12px;
                display: flex;
                align-items: center;
                justify-content: center;
                font-size: 22px;
            }

            .page-header h1 {
                font-size: 1.4rem;
                font-weight: 800;
                color: #ffffff;
                letter-spacing: -0.3px;
            }

            .page-header p {
                font-size: 0.8rem;
                color: #9ca3af;
                margin-top: 2px;
            }

            /* Stats */
            .stats-grid {
                display: grid;
                grid-template-columns: repeat(4, 1fr);
                gap: 12px;
                margin-bottom: 24px;
            }

            @media (max-width: 600px) {
                .stats-grid {
                    grid-template-columns: repeat(2, 1fr);
                }
            }

            .stat-card {
                background: rgba(255, 255, 255, 0.04);
                border: 1px solid rgba(255, 255, 255, 0.08);
                border-radius: 12px;
                padding: 16px 14px;
                text-align: center;
                backdrop-filter: blur(8px);
                position: relative;
                overflow: hidden;
            }

            .stat-card::before {
                content: '';
                position: absolute;
                top: 0;
                left: 0;
                right: 0;
                height: 2px;
                background: linear-gradient(90deg, #8b0000, #c11b17);
                border-radius: 12px 12px 0 0;
            }

            .stat-num {
                font-size: 2rem;
                font-weight: 800;
                line-height: 1;
                margin-bottom: 6px;
            }

            .stat-label {
                font-size: 0.7rem;
                font-weight: 600;
                color: #6b7280;
                text-transform: uppercase;
                letter-spacing: 0.5px;
            }

            /* Table Card */
            .table-card {
                background: rgba(255, 255, 255, 0.04);
                border: 1px solid rgba(255, 255, 255, 0.08);
                border-radius: 16px;
                overflow: hidden;
                backdrop-filter: blur(8px);
            }

            .table-card-header {
                padding: 16px 20px;
                border-bottom: 1px solid rgba(255, 255, 255, 0.07);
                display: flex;
                align-items: center;
                gap: 8px;
            }

            .table-card-header span {
                font-size: 0.85rem;
                font-weight: 700;
                color: #f3f4f6;
                letter-spacing: 0.2px;
            }

            .table-card-header .dot {
                width: 8px;
                height: 8px;
                background: #c11b17;
                border-radius: 50%;
                box-shadow: 0 0 6px rgba(193, 27, 23, 0.6);
            }

            table {
                width: 100%;
                border-collapse: collapse;
                font-size: 0.84rem;
            }

            thead tr {
                background: rgba(0, 0, 0, 0.3);
            }

            th {
                padding: 11px 16px;
                text-align: left;
                font-size: 0.7rem;
                font-weight: 700;
                color: #6b7280;
                text-transform: uppercase;
                letter-spacing: 0.6px;
                border-bottom: 1px solid rgba(255, 255, 255, 0.06);
            }

            tbody tr {
                border-bottom: 1px solid rgba(255, 255, 255, 0.05);
                transition: background 0.15s ease;
            }

            tbody tr:last-child {
                border-bottom: none;
            }

            tbody tr:hover {
                background: rgba(255, 255, 255, 0.03);
            }

            td {
                padding: 12px 16px;
                color: #d1d5db;
                vertical-align: middle;
            }

            td strong {
                color: #f9fafb;
                font-weight: 600;
            }

            td.sale-id {
                color: #6b7280;
                font-size: 0.78rem;
            }

            td.email-col {
                color: #9ca3af;
                font-family: monospace;
                font-size: 0.82rem;
            }

            /* Badges */
            .badge {
                display: inline-block;
                padding: 3px 10px;
                border-radius: 20px;
                font-size: 0.68rem;
                font-weight: 700;
                letter-spacing: 0.4px;
                text-transform: uppercase;
            }

            .badge-sent {
                background: rgba(34, 197, 94, 0.15);
                color: #4ade80;
                border: 1px solid rgba(34, 197, 94, 0.3);
            }

            .badge-skipped {
                background: rgba(234, 179, 8, 0.12);
                color: #fbbf24;
                border: 1px solid rgba(234, 179, 8, 0.25);
            }

            .badge-failed {
                background: rgba(239, 68, 68, 0.12);
                color: #f87171;
                border: 1px solid rgba(239, 68, 68, 0.25);
            }

            .empty-state {
                padding: 40px;
                text-align: center;
                color: #4b5563;
                font-size: 0.85rem;
            }
        </style>
    </head>

    <body>
        <div class="wrapper">

            <div class="page-header">
                <div class="icon-wrap"></div>
                <div>
                    <h1>Email Batch Dispatcher</h1>
                    <p>Out for Delivery — Automated Notification Log</p>
                </div>
            </div>

            <div class="stats-grid">
                <div class="stat-card">
                    <div class="stat-num" style="color:#c11b17;"><?php echo count($orders); ?></div>
                    <div class="stat-label">Total Out for Delivery</div>
                </div>
                <div class="stat-card">
                    <div class="stat-num" style="color:#4ade80;"><?php echo $sentCount; ?></div>
                    <div class="stat-label">Emails Sent</div>
                </div>
                <div class="stat-card">
                    <div class="stat-num" style="color:#fbbf24;"><?php echo $skippedCount; ?></div>
                    <div class="stat-label">Skipped (Anti-Spam)</div>
                </div>
                <div class="stat-card">
                    <div class="stat-num" style="color:#f87171;"><?php echo $failedCount; ?></div>
                    <div class="stat-label">Failed / No Email</div>
                </div>
            </div>

            <div class="table-card">
                <div class="table-card-header">
                    <div class="dot"></div>
                    <span>Dispatch Results</span>
                </div>
                <table>
                    <thead>
                        <tr>
                            <th>Sale ID</th>
                            <th>Transaction #</th>
                            <th>Recipient Email</th>
                            <th>Status</th>
                            <th>Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($results)): ?>
                            <tr>
                                <td colspan="5" class="empty-state">No orders currently in "Out for Delivery" status.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($results as $res): ?>
                                <tr>
                                    <td class="sale-id">#<?php echo $res['sale_id']; ?></td>
                                    <td><strong><?php echo htmlspecialchars($res['transaction_number']); ?></strong></td>
                                    <td class="email-col"><?php echo htmlspecialchars($res['email']); ?></td>
                                    <td>
                                        <?php if ($res['status'] === 'SENT_SUCCESSFULLY'): ?>
                                            <span class="badge badge-sent">Sent</span>
                                        <?php elseif ($res['status'] === 'SKIPPED_ALREADY_SENT'): ?>
                                            <span class="badge badge-skipped">Already Sent</span>
                                        <?php else: ?>
                                            <span class="badge badge-failed">Failed</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo htmlspecialchars($res['message']); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>

        </div>
    </body>

    </html>
    <?php

} catch (Exception $e) {
    header('Content-Type: application/json');
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'The email dispatch process failed. Please check the mail configuration.']);
}
