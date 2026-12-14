<?php
// TEMP DIAGNOSTIC FILE - DELETE AFTER TESTING.

$testEmail = trim($_GET['to'] ?? 'xxx.nishimura@gmail.com');
$results = [];
$mail = null;

try {
    require_once __DIR__ . '/includes/mailer_config.php';

    $mail = getMailer();
    if (!$mail) {
        throw new RuntimeException('Mailer configuration could not be initialized.');
    }

    $mail->addAddress($testEmail);
    $mail->Subject = 'Kicks on the South SMTP test';
    $mail->isHTML(false);
    $mail->Body = 'This is a test email from the Kicks on the South shared mailer.';

    if (!$mail->send()) {
        throw new RuntimeException($mail->ErrorInfo ?: 'PHPMailer returned false.');
    }

    $results[] = 'SMTP: SENT - check inbox and spam.';
} catch (Throwable $e) {
    $errorInfo = $mail instanceof PHPMailer\PHPMailer\PHPMailer ? $mail->ErrorInfo : '';
    $results[] = 'SMTP: FAILED - ' . ($errorInfo ?: $e->getMessage());
}

header('Content-Type: text/plain; charset=UTF-8');
echo "Email Diagnostic Results\n";
echo "Sending to: " . $testEmail . "\n";
echo "Configured sender: " . (defined('SMTP_USER') ? SMTP_USER : 'not loaded') . "\n\n";
echo implode("\n", $results) . "\n";
?>