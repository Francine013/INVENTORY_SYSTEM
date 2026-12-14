<?php
require_once __DIR__ . '/mailer_config.php';

/**
 * Ensures FPDF is downloaded and unzipped.
 */
function ensureFPDF() {
    $dir = dirname(__DIR__) . '/lib/fpdf';
    $file = $dir . '/fpdf.php';
    if (!file_exists($file)) {
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $zip_url = 'http://www.fpdf.org/en/dl.php?v=186&f=zip';
        $zip_path = dirname(__DIR__) . '/fpdf186.zip';
        
        // Download zip without curl extension
        $options = array(
            "http" => array(
                "header" => "User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/58.0.3029.110 Safari/537.3\r\n"
            )
        );
        $context = stream_context_create($options);
        $data = @file_get_contents($zip_url, false, $context);
        
        if ($data) {
            file_put_contents($zip_path, $data);
            if (class_exists('ZipArchive')) {
                $zip = new ZipArchive;
                if ($zip->open($zip_path) === TRUE) {
                    $zip->extractTo($dir);
                    $zip->close();
                    unlink($zip_path);
                    return true;
                }
            } else {
                // Fallback to powershell on Windows
                if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
                    $cmd = "powershell -Command \"Expand-Archive -Path '" . $zip_path . "' -DestinationPath '" . $dir . "' -Force\"";
                    exec($cmd, $output, $return_val);
                    if ($return_val === 0) {
                        unlink($zip_path);
                        return true;
                    }
                }
            }
        }
        return false;
    }
    return true;
}

/**
 * Renders a premium PNG summary of the Purchase Order.
 */
function generatePOImage($po_number, $supplier_name, $items, $total, $output_path) {
    if (!function_exists('imagecreatetruecolor') || !extension_loaded('gd')) {
        error_log('PO image generation skipped: GD extension is not available.');
        return false;
    }

    $item_count = count($items);
    $row_height = 30;
    $header_height = 140;
    $footer_height = 100;
    $img_width = 800;
    $img_height = $header_height + ($item_count * $row_height) + $footer_height;
    if ($img_height < 350) $img_height = 350;

    $im = imagecreatetruecolor($img_width, $img_height);

    // Color definitions
    $bg_color = imagecolorallocate($im, 17, 17, 17); // #111
    $card_bg = imagecolorallocate($im, 26, 26, 26); // #1a1a1a
    $accent_color = imagecolorallocate($im, 193, 27, 23); // #c11b17 (Red)
    $text_white = imagecolorallocate($im, 255, 255, 255);
    $text_gray = imagecolorallocate($im, 150, 150, 150);
    $border_color = imagecolorallocate($im, 42, 42, 42); // #2a2a2a

    // Fill background
    imagefilledrectangle($im, 0, 0, $img_width, $img_height, $bg_color);

    // Header Background
    imagefilledrectangle($im, 0, 0, $img_width, 100, $card_bg);
    imageline($im, 0, 100, $img_width, 100, $border_color);

    // Outer Border
    imagerectangle($im, 0, 0, $img_width - 1, $img_height - 1, $border_color);

    // Title & Brand
    imagestring($im, 5, 20, 20, "KICKS ON THE SOUTH", $accent_color);
    imagestring($im, 3, 20, 45, "Premium Sneakers & Streetwear", $text_white);

    // PO Info on Header Right
    imagestring($im, 4, 520, 20, "PO NUMBER: " . $po_number, $text_white);
    imagestring($im, 3, 520, 45, "Date: " . date('Y-m-d H:i'), $text_gray);
    imagestring($im, 3, 520, 65, "Supplier: " . substr($supplier_name, 0, 25), $text_white);

    // Draw Table Headers
    $y = $header_height - 30;
    imagefilledrectangle($im, 20, $y, $img_width - 20, $y + 24, $card_bg);
    imagerectangle($im, 20, $y, $img_width - 20, $y + 24, $border_color);

    imagestring($im, 3, 30, $y + 5, "SKU", $text_gray);
    imagestring($im, 3, 200, $y + 5, "Product Name / Description", $text_gray);
    imagestring($im, 3, 460, $y + 5, "Qty", $text_gray);
    imagestring($im, 3, 540, $y + 5, "Cost", $text_gray);
    imagestring($im, 3, 670, $y + 5, "Total Cost", $text_gray);

    // Draw Rows
    $y = $header_height;
    foreach ($items as $item) {
        imageline($im, 20, $y, $img_width - 20, $y, $border_color);

        $sku = $item['sku'] ?? 'N/A';
        $name = $item['product_name'] ?? 'Product';
        $qty = floatval($item['quantity']);
        $cost = floatval($item['cost_price']);
        $row_total = $qty * $cost;

        imagestring($im, 3, 30, $y + 8, substr($sku, 0, 18), $text_white);
        imagestring($im, 3, 200, $y + 8, substr($name, 0, 32), $text_white);
        imagestring($im, 3, 460, $y + 8, strval($qty), $text_white);
        imagestring($im, 3, 540, $y + 8, "PHP " . number_format($cost, 2), $text_white);
        imagestring($im, 3, 670, $y + 8, "PHP " . number_format($row_total, 2), $text_white);

        $y += $row_height;
    }

    imageline($im, 20, $y, $img_width - 20, $y, $border_color);

    // Draw Footer Totals
    $y += 20;
    imagestring($im, 4, 500, $y, "Grand Total:", $text_white);
    imagestring($im, 5, 620, $y - 2, "Php " . number_format($total, 2), $accent_color);

    // Save image
    imagepng($im, $output_path);
    imagedestroy($im);
    return file_exists($output_path);
}

/**
 * Generates the PDF document matching the print_po.php layout and styling.
 */
function generatePOPDF($po_number, $supplier, $items, $total, $notes = '', $reason = '', $expected_date = null, $output_path = '', $order_info = []) {
    ensureFPDF();
    if (!class_exists('FPDF')) {
        require_once dirname(__DIR__) . '/lib/fpdf/fpdf.php';
    }

    // Support both string and array for supplier
    if (is_array($supplier)) {
        $supplier_name = $supplier['name'] ?? ($supplier['Supplier_Name'] ?? 'Supplier');
        $supplier_contact = $supplier['contact'] ?? ($supplier['Supplier_Contact'] ?? '');
        $supplier_email = $supplier['email'] ?? ($supplier['Supplier_Email'] ?? '');
        $supplier_address = $supplier['address'] ?? ($supplier['Supplier_Address'] ?? '');
    } else {
        $supplier_name = (string) $supplier;
        $supplier_contact = $order_info['supplier_contact'] ?? '';
        $supplier_email = $order_info['supplier_email'] ?? '';
        $supplier_address = $order_info['supplier_address'] ?? '';
    }

    $order_date = $order_info['order_date'] ?? date('F j, Y, g:i a');
    $expected_date_str = !empty($expected_date) && $expected_date !== '0000-00-00' 
        ? (strtotime($expected_date) ? date('F j, Y', strtotime($expected_date)) : $expected_date) 
        : ($order_info['expected_date'] ?? 'N/A');
    $requested_by = $order_info['requested_by'] ?? 'N/A';

    if (!class_exists('PO_FPDF_Design', false)) {
        class PO_FPDF_Design extends FPDF {
            function Header() {
                // Header Top Area (y: 15mm)
                $this->SetY(15);
                
                // Left Header: Brand Name & Subtitle
                $this->SetFont('Arial', 'B', 18);
                $this->SetTextColor(193, 27, 23); // #c11b17
                $this->Cell(100, 7, 'KICKS ON THE SOUTH', 0, 1, 'L');
                
                $this->SetFont('Arial', 'B', 7.5);
                $this->SetTextColor(100, 100, 100);
                $this->Cell(100, 4.5, 'PREMIUM SNEAKERS & STREETWEAR STORE', 0, 0, 'L');
                
                // Right Header: Purchase Order & Doc Ref
                $this->SetXY(115, 15);
                $this->SetFont('Arial', 'B', 15);
                $this->SetTextColor(40, 40, 40);
                $this->Cell(80, 7, 'PURCHASE ORDER', 0, 1, 'R');
                
                $this->SetXY(115, 22);
                $this->SetFont('Arial', '', 7.5);
                $this->SetTextColor(100, 100, 100);
                $docRef = isset($GLOBALS['po_doc_ref_number']) ? $GLOBALS['po_doc_ref_number'] : '';
                $this->Cell(80, 4.5, 'DOCUMENT REF: ' . $docRef, 0, 1, 'R');
                
                // Double Red Accent Line
                $this->SetDrawColor(193, 27, 23);
                $this->SetLineWidth(0.8);
                $this->Line(15, 29.5, 195, 29.5);
                $this->SetLineWidth(0.3);
                $this->Line(15, 30.7, 195, 30.7);
                $this->SetLineWidth(0.2); // reset default
                
                $this->SetY(35);
            }

            function Footer() {
            }
        }
    }

    $GLOBALS['po_doc_ref_number'] = $po_number;

    $pdf = new PO_FPDF_Design('P', 'mm', 'A4');
    $pdf->SetMargins(15, 15, 15);
    $pdf->SetAutoPageBreak(true, 22);
    $pdf->AliasNbPages();
    $pdf->AddPage();

    // 2-Column Details Grid
    $infoStartY = 35;
    
    // Left Column: SUPPLIER DETAILS
    $pdf->SetXY(15, $infoStartY);
    $pdf->SetFont('Arial', 'B', 8.5);
    $pdf->SetTextColor(50, 50, 50);
    $pdf->Cell(85, 5, 'SUPPLIER DETAILS', 0, 1, 'L');
    $pdf->SetDrawColor(220, 220, 220);
    $pdf->Line(15, $pdf->GetY(), 95, $pdf->GetY());
    $pdf->Ln(2);

    $supplierRows = [
        'Company:' => $supplier_name ?: 'N/A',
        'Contact:' => $supplier_contact ?: 'N/A',
        'Email:'   => $supplier_email ?: 'N/A',
        'Address:' => $supplier_address ?: 'N/A',
    ];
    foreach ($supplierRows as $label => $val) {
        $pdf->SetX(15);
        $pdf->SetFont('Arial', 'B', 8);
        $pdf->SetTextColor(40, 40, 40);
        $pdf->Cell(18, 4.5, $label, 0, 0, 'L');
        $pdf->SetFont('Arial', '', 8);
        $pdf->SetTextColor(70, 70, 70);
        $pdf->Cell(67, 4.5, substr($val, 0, 42), 0, 1, 'L');
    }
    $leftEndY = $pdf->GetY();

    // Right Column: ORDER INFORMATION
    $pdf->SetXY(110, $infoStartY);
    $pdf->SetFont('Arial', 'B', 8.5);
    $pdf->SetTextColor(50, 50, 50);
    $pdf->Cell(85, 5, 'ORDER INFORMATION', 0, 1, 'L');
    $pdf->SetDrawColor(220, 220, 220);
    $pdf->Line(110, $pdf->GetY(), 195, $pdf->GetY());
    $pdf->Ln(2);

    $orderRows = [
        'PO Number:'         => $po_number,
        'Order Date:'        => $order_date,
        'Expected Delivery:' => $expected_date_str,
        'Requested By:'      => $requested_by,
    ];
    foreach ($orderRows as $label => $val) {
        $pdf->SetX(110);
        $pdf->SetFont('Arial', 'B', 8);
        $pdf->SetTextColor(40, 40, 40);
        $pdf->Cell(28, 4.5, $label, 0, 0, 'L');
        $pdf->SetFont('Arial', '', 8);
        $pdf->SetTextColor(70, 70, 70);
        $pdf->Cell(57, 4.5, substr($val, 0, 36), 0, 1, 'L');
    }
    $rightEndY = $pdf->GetY();

    $tableStartY = max($leftEndY, $rightEndY) + 6;
    $pdf->SetY($tableStartY);

    // Table Header
    // Total width = 180mm: SKU(35) + Description(75) + QTY(18) + Unit Price(26) + Total(26)
    $pdf->SetFillColor(245, 245, 245);
    $pdf->SetDrawColor(220, 220, 220);
    $pdf->SetTextColor(80, 80, 80);
    $pdf->SetFont('Arial', 'B', 7.5);
    $pdf->Cell(35, 7, '  SKU', 1, 0, 'L', true);
    $pdf->Cell(75, 7, '  PRODUCT DESCRIPTION', 1, 0, 'L', true);
    $pdf->Cell(18, 7, 'QTY', 1, 0, 'C', true);
    $pdf->Cell(26, 7, 'UNIT PRICE  ', 1, 0, 'R', true);
    $pdf->Cell(26, 7, 'TOTAL  ', 1, 1, 'R', true);

    // Table Rows
    $pdf->SetFillColor(255, 255, 255);
    foreach ($items as $item) {
        $sku = $item['sku'] ?? 'N/A';
        $name = $item['product_name'] ?? 'Product';
        $qty = floatval($item['quantity']);
        $cost = floatval($item['cost_price']);
        $row_total = isset($item['total']) ? floatval($item['total']) : ($qty * $cost);

        $pdf->SetFont('Arial', 'B', 8);
        $pdf->SetTextColor(30, 30, 30);
        $pdf->Cell(35, 7, '  ' . substr($sku, 0, 18), 1, 0, 'L');

        $pdf->SetFont('Arial', '', 8);
        $pdf->SetTextColor(50, 50, 50);
        $pdf->Cell(75, 7, '  ' . substr($name, 0, 45), 1, 0, 'L');

        $pdf->SetTextColor(40, 40, 40);
        $pdf->Cell(18, 7, strval($qty), 1, 0, 'C');
        $pdf->Cell(26, 7, 'PHP ' . number_format($cost, 2) . '  ', 1, 0, 'R');
        $pdf->Cell(26, 7, 'PHP ' . number_format($row_total, 2) . '  ', 1, 1, 'R');
    }

    // Grand Total Row
    $pdf->SetFont('Arial', 'B', 9.5);
    $pdf->SetTextColor(30, 30, 30);
    $pdf->Cell(128, 9, 'Grand Total:   ', 0, 0, 'R');
    $pdf->SetFont('Arial', 'B', 11);
    $pdf->SetTextColor(193, 27, 23); // #c11b17 Red
    $pdf->Cell(52, 9, 'PHP ' . number_format($total, 2) . '  ', 0, 1, 'R');

    $pdf->SetDrawColor(220, 220, 220);
    $pdf->Line(15, $pdf->GetY(), 195, $pdf->GetY());
    $pdf->Ln(5);

    // Reason for purchase
    if (!empty($reason)) {
        if ($pdf->GetY() > 230) {
            $pdf->AddPage();
        }
        
        if (!empty($reason)) {
            $pdf->SetFont('Arial', 'B', 7.5);
            $pdf->SetTextColor(100, 100, 100);
            $pdf->Cell(0, 4.5, 'REASON FOR PURCHASE', 0, 1, 'L');
            $pdf->SetFont('Arial', 'I', 8);
            $pdf->SetTextColor(60, 60, 60);
            $pdf->MultiCell(0, 4, '"' . $reason . '"', 0, 'L');
            $pdf->Ln(2.5);
        }
    }

    if (!empty($output_path)) {
        $pdf->Output('F', $output_path);
        return file_exists($output_path);
    }
    
    return $pdf->Output('S');
}

/**
 * Sends Email with a PDF Attachment.
 */
function sendPOEmail($po_number, $supplier_email, $supplier_name, $items, $total, $pdf_path, $png_path) {
    if (empty($supplier_email)) return false;

    try {
        $mail = getMailer();
        if (!$mail) return false;

        $mail->addAddress($supplier_email, $supplier_name);

        // Attachments
        if (file_exists($pdf_path)) {
            $mail->addAttachment($pdf_path, "$po_number.pdf");
        }

        // Email Body
        $mail->isHTML(true);
        $mail->Subject = "New Purchase Order: $po_number - Kicks on the South";

        $rows_html = '';
        foreach ($items as $item) {
            $sku = htmlspecialchars($item['sku'] ?? 'N/A');
            $name = htmlspecialchars($item['product_name'] ?? 'Product');
            $qty = floatval($item['quantity']);
            $cost = floatval($item['cost_price']);
            $row_total = $qty * $cost;

            $rows_html .= "
                <tr>
                    <td style='padding:10px 8px;border:1px solid #d9d9d9;font-weight:700;color:#222;'>$sku</td>
                    <td style='padding:10px 8px;border:1px solid #d9d9d9;color:#333;'>$name</td>
                    <td style='padding:10px 8px;border:1px solid #d9d9d9;text-align:center;color:#333;'>$qty</td>
                    <td style='padding:10px 8px;border:1px solid #d9d9d9;text-align:right;color:#333;'>PHP " . number_format($cost, 2) . "</td>
                    <td style='padding:10px 8px;border:1px solid #d9d9d9;text-align:right;color:#333;'>PHP " . number_format($row_total, 2) . "</td>
                </tr>
            ";
        }

        $supplier_name_html = htmlspecialchars($supplier_name, ENT_QUOTES, 'UTF-8');
        $generated_date = date('F j, Y, g:i a');

        $mail->Body = "
            <div style='margin:0;background:#f4f4f4;padding:28px 12px;font-family:'Plus Jakarta Sans',Arial,Helvetica,sans-serif;color:#333;'>
                <table role='presentation' style='width:100%;max-width:760px;margin:0 auto;border-collapse:collapse;background:#fff;'>
                    <tr>
                        <td style='padding:24px 28px 10px;border-bottom:3px solid #c11b17;width:55%;vertical-align:bottom;'>
                            <div style='font-size:25px;line-height:1;color:#c11b17;font-weight:800;letter-spacing:1px;'>KICKS ON THE SOUTH</div>
                            <div style='margin-top:6px;color:#777;font-size:10px;text-transform:uppercase;'>Premium Sneakers &amp; Streetwear Store</div>
                        </td>
                        <td style='padding:24px 28px 10px;border-bottom:3px solid #c11b17;text-align:right;vertical-align:bottom;'>
                            <div style='font-size:20px;line-height:1;color:#222;font-weight:700;'>PURCHASE ORDER</div>
                            <div style='margin-top:7px;color:#777;font-size:10px;text-transform:uppercase;'>Document Ref: <strong style='color:#333;'>$po_number</strong></div>
                        </td>
                    </tr>
                    <tr>
                        <td colspan='2' style='padding:22px 28px 8px;color:#333;font-size:13px;'>Hello $supplier_name_html,</td>
                    </tr>
                    <tr>
                        <td colspan='2' style='padding:0 28px 20px;color:#666;font-size:13px;line-height:1.5;'>Please find the purchase order details below. A PDF copy is attached for your reference.</td>
                    </tr>
                    <tr>
                        <td style='padding:0 14px 20px 28px;width:50%;vertical-align:top;'>
                            <div style='padding-bottom:7px;border-bottom:1px solid #d9d9d9;color:#555;font-size:11px;font-weight:700;letter-spacing:.5px;text-transform:uppercase;'>Supplier Details</div>
                            <div style='padding-top:10px;font-size:12px;line-height:1.7;'>
                                <strong>Company:</strong> $supplier_name_html<br>
                                <strong>Contact:</strong> " . htmlspecialchars($supplier_contact ?: 'N/A', ENT_QUOTES, 'UTF-8') . "<br>
                                <strong>Email:</strong> " . htmlspecialchars($supplier_email ?: 'N/A', ENT_QUOTES, 'UTF-8') . "<br>
                                <strong>Address:</strong> " . htmlspecialchars($supplier_address ?: 'N/A', ENT_QUOTES, 'UTF-8') . "
                            </div>
                        </td>
                        <td style='padding:0 28px 20px 14px;width:50%;vertical-align:top;'>
                            <div style='padding-bottom:7px;border-bottom:1px solid #d9d9d9;color:#555;font-size:11px;font-weight:700;letter-spacing:.5px;text-transform:uppercase;'>Order Information</div>
                            <div style='padding-top:10px;font-size:12px;line-height:1.7;'>
                                <strong>PO Number:</strong> " . htmlspecialchars($po_number, ENT_QUOTES, 'UTF-8') . "<br>
                                <strong>Order Date:</strong> $generated_date<br>
                                <strong>Requested By:</strong> Kicks on the South
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <td colspan='2' style='padding:0 28px 28px;'>
                            <table style='width:100%;border-collapse:collapse;font-size:12px;'>
                    <thead>
                        <tr style='background:#f5f5f5;'>
                            <th style='padding:10px 8px;border:1px solid #d9d9d9;text-align:left;color:#555;font-size:10px;text-transform:uppercase;'>SKU</th>
                            <th style='padding:10px 8px;border:1px solid #d9d9d9;text-align:left;color:#555;font-size:10px;text-transform:uppercase;'>Product Description</th>
                            <th style='padding:10px 8px;border:1px solid #d9d9d9;text-align:center;color:#555;font-size:10px;text-transform:uppercase;'>Qty</th>
                            <th style='padding:10px 8px;border:1px solid #d9d9d9;text-align:right;color:#555;font-size:10px;text-transform:uppercase;'>Unit Price</th>
                            <th style='padding:10px 8px;border:1px solid #d9d9d9;text-align:right;color:#555;font-size:10px;text-transform:uppercase;'>Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        $rows_html
                        <tr style='font-weight:700;background:#fcfcfc;'>
                            <td colspan='4' style='padding:11px 8px;border:1px solid #d9d9d9;text-align:right;'>Grand Total:</td>
                            <td style='padding:11px 8px;border:1px solid #d9d9d9;text-align:right;color:#c11b17;'>PHP " . number_format($total, 2) . "</td>
                        </tr>
                    </tbody>
                            </table>
                        </td>
                    </tr>
                </table>
            </div>
        ";

        return $mail->send();
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Sends Email to Supplier for Returning Products (RTV).
 */
function sendRTVEmail($supplier_email, $supplier_name, $returned_items, $rider_name, $po_number = '', $store_info = []) {
    if (empty($supplier_email)) {
        error_log("sendRTVEmail: Skipping - supplier email is empty");
        return false;
    }

    $pdf_path = null;
    try {
        $mail = getMailer();
        if (!$mail) {
            error_log("sendRTVEmail: Failed - getMailer() returned null. Check SMTP configuration.");
            return false;
        }

        $mail->addAddress($supplier_email, $supplier_name);

        $store_name = $store_info['store_name'] ?? 'KICKS ON THE SOUTH';
        $store_address = $store_info['store_address'] ?? 'South City';
        $store_contact = $store_info['store_contact'] ?? 'N/A';

        $mail->isHTML(true);
        $mail->Subject = "Returning Products Notice" . ($po_number ? " (PO: $po_number)" : "") . " - Kicks on the South";

        $rows_html = '';
        foreach ($returned_items as $item) {
            $sku = htmlspecialchars($item['sku'] ?? 'N/A', ENT_QUOTES, 'UTF-8');
            $name = htmlspecialchars($item['product_name'] ?? 'Product', ENT_QUOTES, 'UTF-8');
            $qty = floatval($item['quantity']);
            $reason = htmlspecialchars($item['reason'] ?? '', ENT_QUOTES, 'UTF-8');

            $rows_html .= "
                <tr>
                    <td style='padding:10px 8px;border:1px solid #d9d9d9;font-weight:700;color:#222;'>$sku</td>
                    <td style='padding:10px 8px;border:1px solid #d9d9d9;color:#333;'>$name</td>
                    <td style='padding:10px 8px;border:1px solid #d9d9d9;text-align:center;color:#333;'>$qty</td>
                    <td style='padding:10px 8px;border:1px solid #d9d9d9;color:#333;'>$reason</td>
                </tr>
            ";
        }

        $supplier_name_html = htmlspecialchars($supplier_name, ENT_QUOTES, 'UTF-8');
        $rider_html = htmlspecialchars($rider_name ?: 'N/A', ENT_QUOTES, 'UTF-8');
        $po_number_html = htmlspecialchars($po_number ?: 'N/A', ENT_QUOTES, 'UTF-8');
        $store_name_html = htmlspecialchars($store_name, ENT_QUOTES, 'UTF-8');
        $store_address_html = htmlspecialchars($store_address, ENT_QUOTES, 'UTF-8');
        $store_contact_html = htmlspecialchars($store_contact ?: 'N/A', ENT_QUOTES, 'UTF-8');
        $return_date = date('F j, Y, g:i a');

        ensureFPDF();
        if (!class_exists('FPDF')) {
            require_once dirname(__DIR__) . '/lib/fpdf/fpdf.php';
        }
        if (!class_exists('FPDF')) {
            throw new RuntimeException('FPDF is unavailable; RTV email PDF could not be generated.');
        }

        $pdf = new FPDF('P', 'mm', 'A4');
        $pdf->SetMargins(15, 15, 15);
        $pdf->SetAutoPageBreak(true, 18);
        $pdf->AddPage();
        $pdf->SetTextColor(193, 27, 23);
        $pdf->SetFont('Arial', 'B', 18);
        $pdf->Cell(100, 8, strtoupper(substr($store_name, 0, 30)), 0, 0, 'L');
        $pdf->SetTextColor(40, 40, 40);
        $pdf->SetFont('Arial', 'B', 15);
        $pdf->Cell(80, 8, 'RETURN NOTICE', 0, 1, 'R');
        $pdf->SetDrawColor(193, 27, 23);
        $pdf->SetLineWidth(0.8);
        $pdf->Line(15, 25, 195, 25);
        $pdf->SetLineWidth(0.2);
        $pdf->Ln(7);

        $pdf->SetFont('Arial', 'B', 9);
        $pdf->SetTextColor(50, 50, 50);
        $pdf->Cell(85, 6, 'STORE DETAILS', 0, 0, 'L');
        $pdf->Cell(95, 6, 'RETURN INFORMATION', 0, 1, 'L');
        $pdf->SetDrawColor(220, 220, 220);
        $pdf->Line(15, $pdf->GetY(), 195, $pdf->GetY());
        $pdf->Ln(2);
        $pdf->SetFont('Arial', '', 8);
        $details_y = $pdf->GetY();
        $store_details_pdf = "Store: $store_name\nAddress: $store_address\nContact: " . ($store_contact ?: 'N/A');
        $return_details_pdf = "Purchase Order: " . ($po_number ?: 'N/A') . "\nDate: $return_date\nRider/Courier: " . ($rider_name ?: 'N/A') . "\nStatus: RETURN TO SELLER";
        $pdf->SetXY(15, $details_y);
        $pdf->MultiCell(85, 5, $store_details_pdf);
        $store_details_end_y = $pdf->GetY();
        $pdf->SetXY(110, $details_y);
        $pdf->MultiCell(85, 5, $return_details_pdf);
        $return_details_end_y = $pdf->GetY();
        $pdf->SetY(max($store_details_end_y, $return_details_end_y));
        $pdf->Ln(6);

        $pdf->SetFillColor(245, 245, 245);
        $pdf->SetFont('Arial', 'B', 8);
        $pdf->Cell(30, 8, 'SKU', 1, 0, 'L', true);
        $pdf->Cell(65, 8, 'PRODUCT DESCRIPTION', 1, 0, 'L', true);
        $pdf->Cell(15, 8, 'QTY', 1, 0, 'C', true);
        $pdf->Cell(70, 8, 'REASON', 1, 1, 'L', true);
        $pdf->SetFont('Arial', '', 8);
        foreach ($returned_items as $item) {
            $pdf->Cell(30, 8, substr((string)($item['sku'] ?? 'N/A'), 0, 18), 1, 0, 'L');
            $pdf->Cell(65, 8, substr((string)($item['product_name'] ?? 'Product'), 0, 38), 1, 0, 'L');
            $pdf->Cell(15, 8, (string)floatval($item['quantity'] ?? 0), 1, 0, 'C');
            $pdf->Cell(70, 8, substr((string)($item['reason'] ?? ''), 0, 40), 1, 1, 'L');
        }

        $pdf_path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rtv_' . uniqid('', true) . '.pdf';
        $pdf->Output('F', $pdf_path);
        if (!file_exists($pdf_path)) {
            throw new RuntimeException('RTV PDF could not be saved.');
        }
        $attachment_ref = preg_replace('/[^A-Za-z0-9_-]/', '_', $po_number ?: 'return_notice');
        $mail->addAttachment($pdf_path, 'RTV_' . $attachment_ref . '.pdf');

        $mail->Body = "
            <div style='margin:0;background:#f4f4f4;padding:28px 12px;font-family:'Plus Jakarta Sans',Arial,Helvetica,sans-serif;color:#333;'>
                <table role='presentation' style='width:100%;max-width:760px;margin:0 auto;border-collapse:collapse;background:#fff;'>
                    <tr>
                        <td style='padding:24px 28px 10px;border-bottom:3px solid #c11b17;width:55%;vertical-align:bottom;'>
                            <div style='font-size:25px;line-height:1;color:#c11b17;font-weight:800;letter-spacing:1px;'>$store_name_html</div>
                            <div style='margin-top:6px;color:#777;font-size:10px;text-transform:uppercase;'>Premium Sneakers &amp; Streetwear Store</div>
                        </td>
                        <td style='padding:24px 28px 10px;border-bottom:3px solid #c11b17;text-align:right;vertical-align:bottom;'>
                            <div style='font-size:20px;line-height:1;color:#222;font-weight:700;'>RETURN NOTICE</div>
                            <div style='margin-top:7px;color:#777;font-size:10px;text-transform:uppercase;'>Purchase Order: <strong style='color:#333;'>$po_number_html</strong></div>
                        </td>
                    </tr>
                    <tr>
                        <td colspan='2' style='padding:22px 28px 8px;color:#333;font-size:13px;'>Hello $supplier_name_html,</td>
                    </tr>
                    <tr>
                        <td colspan='2' style='padding:0 28px 20px;color:#666;font-size:13px;line-height:1.5;'>The following products are being returned to you. Please find the return details in this email and the attached PDF.</td>
                    </tr>
                    <tr>
                        <td style='padding:0 14px 20px 28px;width:50%;vertical-align:top;'>
                            <div style='padding-bottom:7px;border-bottom:1px solid #d9d9d9;color:#555;font-size:11px;font-weight:700;letter-spacing:.5px;text-transform:uppercase;'>Store Details</div>
                            <div style='padding-top:10px;font-size:12px;line-height:1.7;'>
                                <strong>Store:</strong> $store_name_html<br>
                                <strong>Address:</strong> $store_address_html<br>
                                <strong>Contact:</strong> $store_contact_html
                            </div>
                        </td>
                        <td style='padding:0 28px 20px 14px;width:50%;vertical-align:top;'>
                            <div style='padding-bottom:7px;border-bottom:1px solid #d9d9d9;color:#555;font-size:11px;font-weight:700;letter-spacing:.5px;text-transform:uppercase;'>Return Information</div>
                            <div style='padding-top:10px;font-size:12px;line-height:1.7;'>
                                <strong>Purchase Order:</strong> $po_number_html<br>
                                <strong>Date:</strong> $return_date<br>
                                <strong>Rider/Courier:</strong> $rider_html<br>
                                <strong>Status:</strong> <span style='color:#d97706;font-weight:700;'>RETURN TO SELLER</span>
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <td colspan='2' style='padding:0 28px 28px;'>
                            <table style='width:100%;border-collapse:collapse;font-size:12px;'>
                    <thead>
                        <tr style='background:#f5f5f5;'>
                            <th style='padding:10px 8px;border:1px solid #d9d9d9;text-align:left;color:#555;font-size:10px;text-transform:uppercase;'>SKU</th>
                            <th style='padding:10px 8px;border:1px solid #d9d9d9;text-align:left;color:#555;font-size:10px;text-transform:uppercase;'>Product Description</th>
                            <th style='padding:10px 8px;border:1px solid #d9d9d9;text-align:center;color:#555;font-size:10px;text-transform:uppercase;'>Qty</th>
                            <th style='padding:10px 8px;border:1px solid #d9d9d9;text-align:left;color:#555;font-size:10px;text-transform:uppercase;'>Reason</th>
                        </tr>
                    </thead>
                    <tbody>
                        $rows_html
                    </tbody>
                            </table>
                        </td>
                    </tr>
                </table>
            </div>
        ";

        $result = $mail->send();
        if ($result) {
            error_log("RTV Email sent successfully to: $supplier_email for items: " . count($returned_items));
        } else {
            error_log("RTV Email failed to send to: $supplier_email - mail->send() returned false");
        }
        return $result;
    } catch (Exception $e) {
        error_log("RTV Email Exception to " . $supplier_email . ": " . $e->getMessage());
        return false;
    } finally {
        if ($pdf_path && file_exists($pdf_path)) {
            @unlink($pdf_path);
        }
    }
}

/**
 * Triggers sending an RTV Email for a given rtv_id.
 */
function triggerRTVEmail($conn, $rtv_id) {
    try {
        $stmt = $conn->prepare("
            SELECT r.rtv_id, r.Variant_ID, r.Supplier_ID, r.Quantity, r.Reason,
                   r.Status, r.PO_ID, r.Sale_ID, r.Rider_Name,
                   pv.SKU, p.Product_Name, p.Brand,
                   s.Supplier_Name, s.Email
            FROM rtv_records r
            JOIN product_variants pv ON r.Variant_ID = pv.Variant_ID
            JOIN products p ON pv.Product_ID = p.Product_ID
            JOIN supplier s ON r.Supplier_ID = s.Supplier_ID
            WHERE r.rtv_id = ?
        ");
        $stmt->execute([(int)$rtv_id]);
        $rtv = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$rtv) {
            error_log("triggerRTVEmail: RTV ID $rtv_id not found in database - check if record was inserted");
            return false;
        }

        // Fetch items from activity_details if present (multi-variant RTV)
        $items = [];
        $detStmt = $conn->prepare("
            SELECT ad.Variant_ID, ad.Quantity, pv.SKU, p.Product_Name, p.Brand
            FROM activity_details ad
            JOIN product_variants pv ON ad.Variant_ID = pv.Variant_ID
            JOIN products p ON pv.Product_ID = p.Product_ID
            WHERE ad.rtv_ID = ?
        ");
        $detStmt->execute([(int)$rtv_id]);
        $detRows = $detStmt->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($detRows)) {
            foreach ($detRows as $dr) {
                $items[] = [
                    'rtv_id'       => $rtv['rtv_id'],
                    'sku'          => $dr['SKU'],
                    'product_name' => trim(($dr['Brand'] ? $dr['Brand'] . ' ' : '') . $dr['Product_Name']),
                    'quantity'     => $dr['Quantity'],
                    'reason'       => $rtv['Reason'],
                    'status'       => $rtv['Status'],
                ];
            }
        } else {
            $items[] = [
                'rtv_id'       => $rtv['rtv_id'],
                'sku'          => $rtv['SKU'] ?? 'N/A',
                'product_name' => trim(($rtv['Brand'] ? $rtv['Brand'] . ' ' : '') . ($rtv['Product_Name'] ?? 'Product')),
                'quantity'     => $rtv['Quantity'],
                'reason'       => $rtv['Reason'],
                'status'       => $rtv['Status'],
            ];
        }

        $po_number = '';
        if (!empty($rtv['PO_ID'])) {
            $stmt_po = $conn->prepare("SELECT PO_Number FROM purchase_orders WHERE Purchase_Order_ID = ?");
            $stmt_po->execute([$rtv['PO_ID']]);
            $po_number = $stmt_po->fetchColumn() ?: '';
        }

        $rider_name = $rtv['Rider_Name'] ?? null;
        $store_info = [
            'store_name' => 'KICKS ON THE SOUTH',
            'store_address' => 'South City',
            'store_contact' => 'N/A',
        ];
        try {
            $settingsStmt = $conn->query("SELECT store_name, store_address, store_contact FROM settings WHERE id = 1");
            $settings = $settingsStmt ? $settingsStmt->fetch(PDO::FETCH_ASSOC) : false;
            if ($settings) {
                $store_info = array_merge($store_info, array_filter($settings, static function ($value) {
                    return $value !== null && $value !== '';
                }));
            }
        } catch (Throwable $ignored) {
        }

        error_log("triggerRTVEmail: Attempting to send RTV ID $rtv_id to " . $rtv['Email'] . " (Supplier: " . $rtv['Supplier_Name'] . ", Status: " . $rtv['Status'] . ", Rider: " . ($rider_name ?: 'N/A') . ")");
        $result = sendRTVEmail($rtv['Email'], $rtv['Supplier_Name'], $items, $rider_name, $po_number, $store_info);

        if ($result) {
            error_log("triggerRTVEmail: Successfully sent email for RTV ID $rtv_id to " . $rtv['Email']);
        } else {
            error_log("triggerRTVEmail: Email sending FAILED for RTV ID $rtv_id — check SMTP config or supplier email address.");
        }

        return $result;
    } catch (Exception $e) {
        error_log("triggerRTVEmail EXCEPTION for RTV ID " . $rtv_id . ": " . $e->getMessage() . " | Code: " . $e->getCode() . " | File: " . $e->getFile() . ":" . $e->getLine());
        return false;
    }
}
