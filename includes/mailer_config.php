<?php
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\SMTP;

require_once __DIR__ . '/../lib/PHPMailer/Exception.php';
require_once __DIR__ . '/../lib/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/../lib/PHPMailer/SMTP.php';
require_once __DIR__ . '/config_mail.php';

function getMailer()
{
    $mail = new PHPMailer(true);

    try {
        // Use the authenticated Gmail SMTP sender configured in config_mail.php.
        $mail->isSMTP();
        $mail->Host = SMTP_HOST;
        $mail->Port = SMTP_PORT;
        $mail->SMTPAuth = true;
        $mail->Username = SMTP_USER;
        $mail->Password = SMTP_PASS;
        $mail->SMTPSecure = SMTP_PORT === 465
            ? PHPMailer::ENCRYPTION_SMTPS
            : PHPMailer::ENCRYPTION_STARTTLS;
        $mail->SMTPAutoTLS = SMTP_PORT !== 465;

        // Deliverability settings
        $mail->CharSet = 'UTF-8';
        $mail->Encoding = 'base64';
        $mail->setFrom(SMTP_USER, SMTP_FROM_NAME);
        $mail->addReplyTo(SMTP_USER, SMTP_FROM_NAME);
        $mail->XMailer = ' ';
        $mail->addCustomHeader('Auto-Submitted', 'auto-generated');
        $mail->addCustomHeader('X-Auto-Response-Suppress', 'All');

        return $mail;
    } catch (Exception $e) {
        error_log('[Mailer] getMailer() failed for ' . SMTP_HOST . ':' . SMTP_PORT . ' as ' . SMTP_USER . ': ' . $e->getMessage());
        return null;
    }
}

/**
 * Ensures Out_For_Delivery_Email_Sent column exists in both sales and customer_orders.
 * Safe to call on every request — uses IF NOT EXISTS / SHOW COLUMNS check.
 */
function ensureEmailColumns(PDO $conn): void
{
    static $ensured = false;
    if ($ensured)
        return;
    try {
        $c1 = $conn->query("SHOW COLUMNS FROM `sales` LIKE 'Out_For_Delivery_Email_Sent'");
        if ($c1 && $c1->rowCount() === 0) {
            $conn->exec("ALTER TABLE `sales` ADD COLUMN `Out_For_Delivery_Email_Sent` TINYINT(1) NOT NULL DEFAULT 0");
            error_log('[Mailer] Added Out_For_Delivery_Email_Sent column to sales.');
        }
        $c2 = $conn->query("SHOW COLUMNS FROM `customer_orders` LIKE 'Out_For_Delivery_Email_Sent'");
        if ($c2 && $c2->rowCount() === 0) {
            $conn->exec("ALTER TABLE `customer_orders` ADD COLUMN `Out_For_Delivery_Email_Sent` TINYINT(1) NOT NULL DEFAULT 0");
            error_log('[Mailer] Added Out_For_Delivery_Email_Sent column to customer_orders.');
        }
    } catch (Exception $e) {
        error_log('[Mailer] ensureEmailColumns() error: ' . $e->getMessage());
    }
    $ensured = true;
}

function sendResetCode($recipientEmail, $recipientName, $code)
{
    try {
        $mail = getMailer();
        if (!$mail)
            return false;

        $mail->addAddress($recipientEmail, $recipientName);

        // Content
        $mail->isHTML(true);
        $mail->Subject = 'Password Reset Code - Kicks on the South';
        $mail->Body = "
            <div style='font-family: 'Jakarta Sans', sans-serif; background-color: #f3f4f6; padding: 24px 12px;'>
                <div style='max-width: 480px; width: 100%; margin: 0 auto; background: #ffffff; border-radius: 10px; overflow: hidden; border: 1px solid #e5e7eb; box-sizing: border-box;'>

                    <!-- Header -->
                    <div style='background: #181818; padding: 18px; text-align: center; border-bottom: 3px solid #8b0000;'>
                        <h1 style='color: #ffffff; margin: 0; font-size: 18px; letter-spacing: 1px; font-weight: 800;'>KICKS ON THE SOUTH</h1>
                        <p style='color: #8b0000; margin: 4px 0 0 0; font-size: 11px; font-weight: 700; text-transform: uppercase;'>Password Reset Request</p>
                    </div>

                    <!-- Body -->
                    <div style='padding: 22px 20px;'>
                        <h2 style='color: #111827; font-size: 15px; margin: 0 0 8px 0;'>Hello $recipientName,</h2>
                        <p style='color: #4b5563; font-size: 13px; margin: 0 0 16px 0; line-height: 1.5;'>
                            We received a request to reset your password. Use the 6-digit verification code below to continue.
                        </p>

                        <div style='background: #f8fafc; border: 1px solid #eeeeee; border-left: 3px solid #8b0000; border-radius: 6px; padding: 16px; text-align: center; margin-bottom: 16px;'>
                            <div style='font-size: 10px; color: #64748b; font-weight: bold; text-transform: uppercase; margin-bottom: 6px;'>Verification Code</div>
                            <div style='font-size: 28px; font-weight: 800; letter-spacing: 6px; color: #111827;'>$code</div>
                        </div>

                        <p style='color: #9ca3af; font-size: 11px; margin: 0; line-height: 1.4; text-align: center;'>
                            If you did not request a password reset, you can safely ignore this email.
                        </p>
                    </div>

                    <!-- Footer -->
                    <div style='background: #f3f4f6; padding: 12px; text-align: center; font-size: 11px; color: #9ca3af; border-top: 1px solid #e5e7eb;'>
                        &copy; " . date('Y') . " Kicks on the South. All rights reserved.
                    </div>
                </div>
            </div>
        ";
        $mail->AltBody = "Your password reset code is: $code";

        return $mail->send();
    } catch (Exception $e) {
        error_log('[Mailer] sendResetCode failed for ' . $recipientEmail . ': ' . $e->getMessage() . ' | ErrorInfo: ' . ($mail->ErrorInfo ?? 'N/A'));
        return false;
    }
}

function sendOutForDeliveryEmail(PDO $conn, $saleId, bool $force = false)
{
    try {
        // Ensure tracking columns exist (no-op after first call per request)
        ensureEmailColumns($conn);

        $mail = getMailer();
        if (!$mail) {
            error_log('[Mailer] sendOutForDeliveryEmail: getMailer() returned null for saleId=' . $saleId);
            return false;
        }

        // Fetch Order & Customer Details (starting from sales with LEFT JOIN fallbacks)
        $stmt = $conn->prepare("
            SELECT 
                s.Sale_ID,
                s.Transaction_Number,
                s.Payment_Method,
                COALESCE(s.Out_For_Delivery_Email_Sent, 0) AS Email_Sent,
                COALESCE(co.Total_Amount, s.Total) AS Total_Amount,
                COALESCE(s.Shipping_Fee, co.Shipping_Fee, 0) AS Shipping_Fee,
                COALESCE(s.Points_Redeemed, co.Points_Redeemed, 0) AS Points_Redeemed,
                COALESCE(NULLIF(co.Delivery_Name, ''), COALESCE(c.Full_Name, CONCAT_WS(' ', c.First_Name, c.Last_Name), CONCAT_WS(' ', u.First_Name, u.Last_Name))) AS Customer_Name,
                COALESCE(NULLIF(c.Email, ''), u.Email) AS Customer_Email,
                COALESCE(NULLIF(co.Delivery_Phone, ''), c.Contact_Number) AS Customer_Phone,
                COALESCE(NULLIF(co.Delivery_Address, ''), COALESCE(c.Address, c.Delivery_Address)) AS Delivery_Address,
                s.Rider_Name,
                s.Rider_Contact,
                s.Rider_Vehicle
            FROM sales s
            LEFT JOIN customer_orders co ON co.Transaction_Number = s.Transaction_Number
            LEFT JOIN customer c ON c.Customer_ID = COALESCE(co.Customer_ID, s.Customer_ID)
            LEFT JOIN users u ON u.User_id = COALESCE(s.Customer_ID, co.Customer_ID)
            WHERE s.Sale_ID = ? OR co.Order_ID = ?
        ");
        $stmt->execute([$saleId, $saleId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$order) {
            error_log('[Mailer] sendOutForDeliveryEmail: No order found for saleId=' . $saleId);
            return false;
        }
        if (empty($order['Customer_Email'])) {
            error_log('[Mailer] sendOutForDeliveryEmail: Customer email missing for saleId=' . $saleId . ' (name=' . ($order['Customer_Name'] ?? 'N/A') . ')');
            return false;
        }

        // Anti-spam: skip if already sent (unless $force = true)
        if (!$force && !empty($order['Email_Sent']) && (int) $order['Email_Sent'] === 1) {
            error_log('[Mailer] sendOutForDeliveryEmail: Already sent for saleId=' . $saleId . '. Skipping duplicate.');
            return true;
        }

        // Fetch Order Items (try customer_order_items first, then sales_item)
        $itemsStmt = $conn->prepare("
            SELECT 
                coi.Quantity,
                coi.Price,
                p.Product_Name,
                sz.Size,
                col.Color_Name
            FROM customer_order_items coi
            JOIN customer_orders co ON co.Order_ID = coi.Order_ID
            JOIN sales s ON s.Transaction_Number = co.Transaction_Number
            JOIN products p ON coi.Product_ID = p.Product_ID
            LEFT JOIN product_variants pv ON pv.Variant_ID = coi.Variant_ID
            LEFT JOIN sizes sz ON sz.Size_ID = pv.Size_ID
            LEFT JOIN colors col ON col.Color_ID = pv.Color_ID
            WHERE s.Sale_ID = ? OR co.Order_ID = ?
        ");
        $itemsStmt->execute([$saleId, $saleId]);
        $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

        // Fallback to sales_item table if customer_order_items is empty
        if (empty($items)) {
            $salesItemsStmt = $conn->prepare("
                SELECT 
                    si.Quantity,
                    si.Unit_Price AS Price,
                    p.Product_Name,
                    sz.Size,
                    col.Color_Name
                FROM sales_item si
                JOIN product_variants pv ON pv.Variant_ID = si.Variant_ID
                JOIN products p ON p.Product_ID = pv.Product_ID
                LEFT JOIN sizes sz ON sz.Size_ID = pv.Size_ID
                LEFT JOIN colors col ON col.Color_ID = pv.Color_ID
                WHERE si.Sale_ID = ?
            ");
            $salesItemsStmt->execute([$saleId]);
            $items = $salesItemsStmt->fetchAll(PDO::FETCH_ASSOC);
        }

        $transNum = $order['Transaction_Number'];
        $customerName = htmlspecialchars($order['Customer_Name'] ?: 'Valued Customer');
        $recipientEmail = $order['Customer_Email'];
        $deliveryAddress = htmlspecialchars($order['Delivery_Address'] ?: 'N/A');
        $paymentMethod = htmlspecialchars($order['Payment_Method'] ?: 'N/A');

        $shippingFee = floatval($order['Shipping_Fee'] ?: 0);
        $itemsSubtotal = floatval($order['Total_Amount'] ?: 0);
        $totalCODAmount = $shippingFee; // Shipping fee is the ONLY COD amount!

        $formattedShipping = '₱' . number_format($shippingFee, 2);
        $formattedSubtotal = '₱' . number_format($itemsSubtotal, 2);
        $formattedTotalCOD = '₱' . number_format($totalCODAmount, 2);

        // Build HTML Table for Items (Compact 3-column table fixed layout for mobile)
        $itemsHtml = '';
        foreach ($items as $item) {
            $pName = htmlspecialchars($item['Product_Name']);
            $variantMeta = [];
            if (!empty($item['Size']))
                $variantMeta[] = "Size: " . htmlspecialchars($item['Size']);
            if (!empty($item['Color_Name']))
                $variantMeta[] = "Color: " . htmlspecialchars($item['Color_Name']);

            $metaStr = !empty($variantMeta)
                ? '<div style="font-size: 11px; color: #777; margin-top: 3px; line-height: 1.3;">' . implode(' &nbsp;•&nbsp; ', $variantMeta) . '</div>'
                : '';

            $qty = intval($item['Quantity']);
            $price = floatval($item['Price']);
            $sub = '₱' . number_format($qty * $price, 2);

            $itemsHtml .= "
                <tr>
                    <td style='padding: 8px 6px; border-bottom: 1px solid #eeeeee; word-break: break-word;'>
                        <strong style='font-size: 12px; color: #111827;'>$pName</strong>
                        $metaStr
                    </td>
                    <td style='padding: 8px 6px; border-bottom: 1px solid #eeeeee; text-align: center; font-size: 12px; color: #374151;'>$qty</td>
                    <td style='padding: 8px 6px; border-bottom: 1px solid #eeeeee; text-align: right; font-size: 12px; font-weight: 600; color: #111827;'>$sub</td>
                </tr>
            ";
        }

        // Rider Info block (compact)
        $riderHtml = '';
        if (!empty($order['Rider_Name'])) {
            $rName = htmlspecialchars($order['Rider_Name']);
            $rContact = htmlspecialchars($order['Rider_Contact'] ?: 'N/A');
            $rVehicle = htmlspecialchars($order['Rider_Vehicle'] ?: 'N/A');
            $riderHtml = "
                <div style='background: #181818; color: #ffffff; padding: 12px 14px; border-radius: 8px; margin: 0 0 14px 0; font-size: 12px; border-left: 3px solid #8b0000;'>
                    <div style='color: #ffffff; font-weight: bold; font-size: 13px; margin-bottom: 6px; display: flex; align-items: center;'>
                        🚚 &nbsp;Delivery Rider Assigned
                    </div>
                    <div style='color: #d1d5db; line-height: 1.6;'>
                        <strong style='color:#ffffff;'>Rider:</strong> $rName &nbsp;|&nbsp; <strong style='color:#ffffff;'>Contact:</strong> $rContact<br>
                        <strong style='color:#ffffff;'>Vehicle:</strong> $rVehicle
                    </div>
                </div>
            ";
        }

        $mail->addAddress($recipientEmail, $customerName);
        $mail->isHTML(true);
        $mail->Subject = "Your Order #{$transNum} is Out for Delivery - Kicks on the South";

        $mail->Body = "
            <div style='font-family: 'Jakarta Sans', sans-serif; background-color: #f3f4f6; padding: 24px 12px;'>
                <div style='max-width: 480px; width: 100%; margin: 0 auto; background: #ffffff; border-radius: 10px; overflow: hidden; border: 1px solid #e5e7eb; box-sizing: border-box;'>

                    <!-- Header -->
                    <div style='background: #181818; padding: 18px; text-align: center; border-bottom: 3px solid #8b0000;'>
                        <h1 style='color: #ffffff; margin: 0; font-size: 18px; letter-spacing: 1px; font-weight: 800;'>KICKS ON THE SOUTH</h1>
                        <p style='color: #8b0000; margin: 4px 0 0 0; font-size: 11px; font-weight: 700; text-transform: uppercase;'>Out for Delivery Notification</p>
                    </div>

                    <!-- Body Content -->
                    <div style='padding: 20px 18px;'>
                        <h2 style='color: #111827; font-size: 15px; margin: 0 0 8px 0;'>Hello $customerName,</h2>
                        <p style='color: #4b5563; font-size: 13px; margin: 0 0 14px 0; line-height: 1.5;'>
                            Great news! Your order <strong>#$transNum</strong> is currently <strong style='color:#8b0000;'>Out for Delivery</strong>.
                        </p>

                        $riderHtml

                        <!-- Delivery Address -->
                        <div style='background: #f8fafc; border: 1px solid #eeeeee; border-left: 3px solid #8b0000; padding: 10px 12px; margin: 0 0 16px 0; border-radius: 6px;'>
                            <div style='font-size: 10px; color: #64748b; font-weight: bold; text-transform: uppercase; margin-bottom: 3px;'>Delivery Address</div>
                            <div style='font-size: 12px; color: #1e293b; line-height: 1.4;'>$deliveryAddress</div>
                        </div>

                        <!-- Order Summary Table -->
                        <div style='font-size: 13px; font-weight: 700; color: #111827; margin: 0 0 8px 0; padding-bottom: 6px; border-bottom: 2px solid #f3f4f6; display: flex; align-items: center;'>
                            📦 &nbsp;Order Summary
                        </div>
                        <table style='width: 100%; border-collapse: collapse; table-layout: fixed; margin-bottom: 14px;'>
                            <thead>
                                <tr style='background: #f3f4f6; color: #374151; font-size: 11px;'>
                                    <th style='padding: 8px 6px; text-align: left; width: 55%; font-weight: 700;'>Item</th>
                                    <th style='padding: 8px 6px; text-align: center; width: 15%; font-weight: 700;'>Qty</th>
                                    <th style='padding: 8px 6px; text-align: right; width: 30%; font-weight: 700;'>Subtotal</th>
                                </tr>
                            </thead>
                            <tbody>
                                $itemsHtml
                            </tbody>
                        </table>

                        <!-- Totals Breakdown -->
                        <div style='background: #fafafa; padding: 14px; border-radius: 8px; border: 1px solid #eeeeee;'>
                            <table style='width: 100%; border-collapse: collapse; table-layout: fixed;'>
                                <tr>
                                    <td style='padding: 4px 0; color: #4b5563; font-size: 12px; width: 60%;'>Items Subtotal:</td>
                                    <td style='padding: 4px 0; font-weight: 600; text-align: right; color: #15803d; font-size: 12px; width: 40%; word-break: break-word;'>
                                        $formattedSubtotal &nbsp;<span style='font-size: 10px; background: #dcfce7; color: #15803d; padding: 2px 6px; border-radius: 4px; font-weight: 700;'>PAID</span>
                                    </td>
                                </tr>
                                <tr>
                                    <td style='padding: 6px 0; color: #8b0000; font-weight: bold; font-size: 12px;'>🚚 Shipping Fee (COD):</td>
                                    <td style='padding: 6px 0; font-weight: bold; text-align: right; color: #8b0000; font-size: 12px;'>$formattedShipping</td>
                                </tr>
                                <tr>
                                    <td style='padding: 10px 0 0 0; color: #111827; font-size: 13px; font-weight: 800; border-top: 2px solid #e5e7eb;'>Total to Pay Rider (COD):</td>
                                    <td style='padding: 10px 0 0 0; font-size: 14px; font-weight: 800; text-align: right; color: #8b0000; border-top: 2px solid #e5e7eb;'>$formattedTotalCOD</td>
                                </tr>
                            </table>
                        </div>

                        <p style='color: #6b7280; font-size: 11px; margin: 14px 0 0 0; text-align: center; line-height: 1.5;'>
                            Items are <strong style='color:#111827;'>Fully Paid</strong>. Please prepare <strong style='color:#8b0000;'>$formattedTotalCOD</strong> in cash for the rider to cover shipping upon delivery.
                        </p>
                    </div>

                    <!-- Footer -->
                    <div style='background: #f3f4f6; padding: 12px; text-align: center; font-size: 11px; color: #9ca3af; border-top: 1px solid #e5e7eb;'>
                        &copy; " . date('Y') . " Kicks on the South. All rights reserved.
                    </div>
                </div>
            </div>
        ";

        // Plain-text fallback (required to avoid spam filters)
        $plainItems = '';
        foreach ($items as $item) {
            $plainItems .= '  - ' . ($item['Product_Name'] ?? 'Item') . ' x' . intval($item['Quantity']) . ' = ' . number_format(floatval($item['Price']) * intval($item['Quantity']), 2) . "\n";
        }
        $mail->AltBody = "Hello {$customerName},\n\nYour order #{$transNum} is now OUT FOR DELIVERY.\n\nDelivery Address: {$order['Delivery_Address']}\n\nOrder Summary:\n{$plainItems}\nItems Subtotal: {$formattedSubtotal} (PAID)\nShipping Fee (COD): {$formattedShipping}\nTotal to Pay Rider: {$formattedTotalCOD}\n\nIf you have questions, please contact Kicks on the South.\n\n© " . date('Y') . " Kicks on the South. All rights reserved.";

        $sent = $mail->send();
        if ($sent) {
            error_log('[Mailer] Out for Delivery email sent successfully for saleId=' . $saleId . ' to ' . $recipientEmail);
            try {
                $conn->prepare("UPDATE `sales` SET `Out_For_Delivery_Email_Sent` = 1 WHERE `Sale_ID` = ?")->execute([$saleId]);
                if (!empty($transNum)) {
                    $conn->prepare("UPDATE `customer_orders` SET `Out_For_Delivery_Email_Sent` = 1 WHERE `Transaction_Number` = ?")->execute([$transNum]);
                }
            } catch (Exception $eSent) {
                error_log('[Mailer] Failed to mark email as sent for saleId=' . $saleId . ': ' . $eSent->getMessage());
            }
        } else {
            error_log('[Mailer] PHPMailer->send() returned false for saleId=' . $saleId . '. ErrorInfo: ' . $mail->ErrorInfo);
        }
        return $sent;
    } catch (Exception $e) {
        error_log('[Mailer] sendOutForDeliveryEmail() exception for saleId=' . $saleId . ': ' . $e->getMessage());
        return false;
    }
}
?>