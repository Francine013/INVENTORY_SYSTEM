<?php
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\SMTP;

require 'lib/PHPMailer/Exception.php';
require 'lib/PHPMailer/PHPMailer.php';
require 'lib/PHPMailer/SMTP.php';
require_once 'includes/config_mail.php';

function getMailer() {
    $mail = new PHPMailer(true);

    try {
        // Server settings
        $mail->isSMTP();
        $mail->Host       = SMTP_HOST;
        $mail->SMTPAuth   = true;
        $mail->Username   = SMTP_USER;
        $mail->Password   = SMTP_PASS;
        $mail->SMTPSecure = (SMTP_PORT == 465) ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = SMTP_PORT;

        // Recipients
        $mail->setFrom(SMTP_USER, SMTP_FROM_NAME);
        
        return $mail;
    } catch (Exception $e) {
        return null;
    }
}

function sendResetCode($recipientEmail, $recipientName, $code) {
    try {
        $mail = getMailer();
        if (!$mail) return false;

        $mail->addAddress($recipientEmail, $recipientName);

        // Content
        $mail->isHTML(true);
        $mail->Subject = 'Password Reset Code - Kicks on the South';
        $mail->Body    = "
            <div style='font-family: Arial, sans-serif; padding: 20px; border: 1px solid #ddd; border-radius: 10px; max-width: 500px;'>
                <h2 style='color: #c11b17; text-align: center;'>Kicks on the South</h2>
                <p>Hello $recipientName,</p>
                <p>We received a request to reset your password. Here is your 6-digit verification code:</p>
                <div style='background: #f4f4f4; padding: 15px; text-align: center; font-size: 24px; font-weight: bold; letter-spacing: 5px; color: #333;'>
                    $code
                </div>
                <p style='color: #666; font-size: 0.9em; margin-top: 20px;'>If you did not request a password reset, please ignore this email.</p>
                <hr style='border: 0; border-top: 1px solid #eee; margin: 20px 0;'>
                <p style='text-align: center; font-size: 0.8em; color: #999;'>&copy; " . date('Y') . " Kicks on the South. All rights reserved.</p>
            </div>
        ";
        $mail->AltBody = "Your password reset code is: $code";

        return $mail->send();
    } catch (Exception $e) {
        return false;
    }
}
?>
