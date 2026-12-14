<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/../includes/mailer_config.php';

// Never let the browser cache this page: the Back/Refresh buttons must not
// restore a stale registration/OTP form or a stale signed-in copy.
store_no_cache_headers();

function sendOTP($recipientEmail, $recipientName, $code)
{
  $mail = null;
  try {
    $mail = getMailer();
    if (!$mail) {
      return false;
    }

    $mail->addAddress($recipientEmail, $recipientName);
    $mail->isHTML(true);
    $mail->Subject = $code . " is your Kicks on the South verification code";
    $mail->Body = "
            <!DOCTYPE html>
            <html lang='en'>
            <head>
              <meta charset='UTF-8'>
              <meta name='viewport' content='width=device-width, initial-scale=1.0'>
              <title>Verification Code</title>
            </head>
            <body style='margin:0;padding:0;background-color:#f4f6f8;font-family:'Jakarta Sans', sans-serif;'>
              <table role='presentation' width='100%' cellspacing='0' cellpadding='0' style='background-color:#f4f6f8;padding:30px 15px;'>
                <tr>
                  <td align='center'>
                    <table role='presentation' width='100%' style='max-width:500px;background:#ffffff;border-radius:12px;border:1px solid #e1e4e8;box-shadow:0 4px 12px rgba(0,0,0,0.05);overflow:hidden;'>
                      <tr>
                        <td style='background:#111111;padding:24px;text-align:center;'>
                          <h1 style='margin:0;font-size:20px;letter-spacing:2px;color:#ffffff;font-weight:700;'>KICKS ON THE SOUTH</h1>
                        </td>
                      </tr>
                      <tr>
                        <td style='padding:32px 28px;'>
                          <p style='margin:0 0 16px;font-size:15px;color:#333333;line-height:1.5;'>Hello <strong>" . htmlspecialchars($recipientName) . "</strong>,</p>
                          <p style='margin:0 0 24px;font-size:14px;color:#555555;line-height:1.5;'>Use the verification code below to confirm your account registration:</p>
                          
                          <div style='background:#f8f9fa;border:1px dashed #d1d5db;border-radius:10px;padding:20px;text-align:center;margin:0 0 24px;'>
                            <span style='font-size:32px;font-weight:800;letter-spacing:10px;color:#111111;font-family:monospace;'>" . htmlspecialchars($code) . "</span>
                          </div>
                          
                          <p style='margin:0 0 16px;font-size:13px;color:#6b7280;line-height:1.5;'>This code is valid for <strong>10 minutes</strong>. If you did not create an account with Kicks on the South, you can safely ignore this email.</p>
                        </td>
                      </tr>
                      <tr>
                        <td style='background:#f9fafb;padding:16px 28px;text-align:center;border-top:1px solid #f3f4f6;font-size:12px;color:#9ca3af;'>
                          &copy; " . date('Y') . " Kicks on the South. All rights reserved.
                        </td>
                      </tr>
                    </table>
                  </td>
                </tr>
              </table>
            </body>
            </html>
        ";
    $mail->AltBody = "Hello $recipientName,\n\nYour Kicks on the South account verification code is: $code\n\nThis code is valid for 10 minutes. If you did not request this, please ignore this email.";
    return $mail->send();
  } catch (Exception $e) {
    error_log('[signup.php] sendOTP failed for ' . $recipientEmail . ': ' . $e->getMessage() . ' | Mailer: ' . $mail->ErrorInfo);
    return false;
  }
}

// ── Step logic ─────────────────────────────────────────────────────────────
$return_to = $_GET['return_to'] ?? $_POST['return_to'] ?? $_SESSION['signup_return_to'] ?? $_SESSION['return_to'] ?? '';
if ($return_to !== '') {
  if (preg_match('#^https?://#i', $return_to) || strpos($return_to, '//') === 0 || strpos($return_to, "\n") !== false || strpos($return_to, "\r") !== false) {
    $return_to = '';
  }
}
if ($return_to !== '') {
  $_SESSION['signup_return_to'] = $return_to;
}

$step = $_GET['step'] ?? 'form';
$errors = [];
$info = $_SESSION['signup_info'] ?? '';
unset($_SESSION['signup_info']);

// A plain visit to signup.php (no ?step=verify) always shows the Create
// Account form with the input fields. This lets the browser Back button from
// the OTP verification screen return to the form so the user can review or
// change their details, instead of forcing the verification step again.
// Pending flows are only resumed at the explicit verification URL (?step=verify).
// Stale/expired/consumed pendings are dropped so they never surface.
if ($step === 'form' && !empty($_SESSION['signup_pending'])) {
    $current = store_otp_latest($conn, 'signup', $_SESSION['signup_pending']['email']);
    $pendingId = (int) ($_SESSION['signup_pending']['otp_id'] ?? 0);
    $stillValid = $current
        && (int) $current['id'] === $pendingId
        && (int) $current['used'] === 0
        && ($current['expires_at'] === null || strtotime($current['expires_at']) >= time());
    if (!$stillValid) {
        unset($_SESSION['signup_pending'], $_SESSION['signup_step']);
    }
}
if ($step === 'verify' && empty($_SESSION['signup_pending'])) {
  $step = 'form';
}

// STEP 1: Submit registration form
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'register') {
  $first = trim($_POST['first_name'] ?? '');
  $last = trim($_POST['last_name'] ?? '');
  $username = trim($_POST['username'] ?? '');
  $email = trim($_POST['email'] ?? '');
  $phoneRaw = trim($_POST['phone'] ?? '');
  $phone = store_normalize_phone($phoneRaw);
  $password = $_POST['password'] ?? '';
  $confirm = $_POST['confirm_password'] ?? '';

  if (!$first || !$last || !$username || !$email || !$phone || !$password)
    $errors[] = 'Please fill all required fields.';
  if (!preg_match('/^[a-zA-Z0-9_]+$/', $username))
    $errors[] = 'Username may only contain letters, numbers, and underscore (_).';
  if (!filter_var($email, FILTER_VALIDATE_EMAIL))
    $errors[] = 'Please enter a valid email address.';
  if (!preg_match('/^[a-zA-Z0-9._%+\-]+@(gmail\.com|yahoo\.com)$/i', $email))
    $errors[] = 'Email must be a valid Gmail (@gmail.com) or Yahoo (@yahoo.com) address.';
  if (!preg_match('/^09\d{9}$/', $phone))
    $errors[] = 'Contact number must be 10 digits after +63 and contain numbers only.';
  if ($password !== $confirm)
    $errors[] = 'Passwords do not match.';
  if (strlen($password) < 8)
    $errors[] = 'Password must be at least 8 characters.';
  if (!preg_match('/[0-9]/', $password))
    $errors[] = 'Password must contain at least one number.';
  if (!preg_match('/[@!_\-\&%*#$=?]/', $password))
    $errors[] = 'Password must contain at least one special character (@ ! _ - & % * # $ = ?).';
  if (preg_match('/[^a-zA-Z0-9@!_\-\&%*#$=?]/', $password))
    $errors[] = 'Password contains a symbol that is not allowed. Allowed special characters: @ ! _ - & % * # $ = ?';

  if (empty($errors)) {
    // Check uniqueness in both the main customer table and the store customer table
    $u = $conn->prepare("SELECT COUNT(*) FROM customer WHERE Username = ?");
    $u->execute([$username]);
    if ($u->fetchColumn() > 0)
      $errors[] = 'Username is already taken.';

    $e = $conn->prepare("SELECT COUNT(*) FROM customer WHERE Email = ?");
    $e->execute([$email]);
    if ($e->fetchColumn() > 0)
      $errors[] = 'Email is already registered.';

    if ($phone !== '') {
      $p = $conn->prepare("SELECT COUNT(*) FROM customer WHERE Contact_Number = ?");
      $p->execute([$phone]);
      if ($p->fetchColumn() > 0)
        $errors[] = 'This contact number is already registered.';
    }
  }

  if (empty($errors)) {
    // Issue a server-side OTP (enforces the 5-min cooldown and 3-per-24h cap).
    $issued = store_otp_issue($conn, 'signup', $email);
    if (!$issued['ok']) {
      if (!empty($issued['limit'])) {
        $errors[] = $issued['error'];
      } elseif (!empty($issued['cooldown'])) {
        $errors[] = 'Please wait ' . store_format_cooldown($issued['cooldown']) . ' before requesting another code.';
        // A signup is already in progress (double submit / resend too soon):
        // keep the user on the verification screen with the countdown message.
        if (!empty($_SESSION['signup_pending'])) {
          $step = 'verify';
        }
      } else {
        $errors[] = $issued['error'];
      }
    } else {
      // Store pending data (server-side OTP id only; the code itself is NOT
      // kept in the session — validity is proven via the database).
      $_SESSION['signup_pending'] = [
        'first_name' => $first,
        'last_name' => $last,
        'username' => $username,
        'email' => $email,
        'phone' => $phone,
        'pass_hash' => password_hash($password, PASSWORD_DEFAULT),
        'otp_id' => $issued['otp_id'],
      ];
      $_SESSION['signup_step'] = 'verify';

      $sent = sendOTP($email, $first, $issued['otp']);
      if ($sent) {
        $q = '?step=verify';
        if ($return_to !== '') {
          $q .= '&return_to=' . urlencode($return_to);
        }
        header('Location: signup.php' . $q);
        exit;
      }
      // Email failed to send: drop the code so it doesn't eat the resend
      // cooldown or count toward the 24h request cap.
      store_otp_purge($conn, $issued['otp_id']);
      $errors[] = 'Could not send verification email. Please check your email and try again.';
      $_SESSION['signup_step'] = 'form';
      unset($_SESSION['signup_pending']);
    }
  }
}

// STEP 2: Verify OTP
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'verify') {
  $entered = trim($_POST['otp_code'] ?? '');
  $pending = $_SESSION['signup_pending'] ?? null;

  if (!$pending) {
    $errors[] = 'Session expired. Please start again.';
    $_SESSION['signup_step'] = 'form';
    $step = 'form';
  } else {
    // Re-check availability so a duplicate can never slip through the gap
    // between the registration screen and the verification step.
    $u = $conn->prepare("SELECT COUNT(*) FROM customer WHERE Username = ?");
    $u->execute([$pending['username']]);
    $e = $conn->prepare("SELECT COUNT(*) FROM customer WHERE Email = ?");
    $e->execute([$pending['email']]);
    $p = $conn->prepare("SELECT COUNT(*) FROM customer WHERE Contact_Number = ?");
    $p->execute([store_normalize_phone($pending['phone'] ?? '')]);
    if ($u->fetchColumn() > 0) {
      $errors[] = 'Username is already taken. Please start over.';
      unset($_SESSION['signup_pending'], $_SESSION['signup_step']);
      $step = 'form';
    } elseif ($e->fetchColumn() > 0) {
      $errors[] = 'Email is already registered. Please start over.';
      unset($_SESSION['signup_pending'], $_SESSION['signup_step']);
      $step = 'form';
    } elseif ($p->fetchColumn() > 0) {
      $errors[] = 'This contact number is already registered. Please start over.';
      unset($_SESSION['signup_pending'], $_SESSION['signup_step']);
      $step = 'form';
    } else {
      // Account creation happens ONLY after the server verifies the code
      // against the database (correct email, correct value, unexpired, unused).
      $res = store_otp_verify($conn, 'signup', $pending['email'], (int) ($pending['otp_id'] ?? 0), $entered, true);
      if (!$res['ok']) {
        $errors[] = $res['error'];
      } else {
        // NOTE: Full_Name is included here on purpose — it's used elsewhere
        // (e.g. login.php) as a fallback display name, so keep this column filled.
        try {
          $ins = $conn->prepare("INSERT INTO customer (First_Name, Last_Name, Full_Name, Username, Email, Password_Hash, Contact_Number, Is_Verified, Created_At) VALUES (?, ?, ?, ?, ?, ?, ?, 1, NOW())");
          $ins->execute([
            $pending['first_name'],
            $pending['last_name'],
            trim($pending['first_name'] . ' ' . $pending['last_name']),
            $pending['username'],
            $pending['email'],
            $pending['pass_hash'],
            $pending['phone'],
          ]);
          $mainCustomerId = (int) $conn->lastInsertId();
          // Single-use: the verified code can never be replayed to create
          // a second account (also blocks a stale Back-button re-submit).
          store_otp_consume($conn, (int) ($pending['otp_id'] ?? 0));

          session_regenerate_id(true);

          $_SESSION['customer_id'] = $mainCustomerId;
          $_SESSION['customer_name'] = $pending['first_name'] . ' ' . $pending['last_name'];
          $_SESSION['customer_email'] = $pending['email'];
          $_SESSION['customer_username'] = $pending['username'];
          $_SESSION['customer_main_id'] = $mainCustomerId;
          $_SESSION['store_msg'] = 'Welcome, ' . $pending['first_name'] . '!';
          $_SESSION['store_msg_type'] = 'success';

          $target = !empty($_SESSION['signup_return_to']) ? $_SESSION['signup_return_to'] : ($return_to ?: '');
          unset($_SESSION['signup_pending'], $_SESSION['signup_step'], $_SESSION['signup_return_to'], $_SESSION['return_to']);

          if (empty($target) || $target === 'index.php') {
            $target = 'index.php?welcome=1';
          }
          store_replace_redirect($target);
        } catch (Exception $ex) {
          $msg = (string) $ex->getMessage();
          $mysqlErr = ($ex instanceof PDOException) ? (int) ($ex->errorInfo[1] ?? 0) : 0;
          $isDuplicate = $mysqlErr === 1062
            || (int) $ex->getCode() === 1062
            || strpos($msg, '1062') !== false;
          $errors[] = ($isDuplicate && stripos($msg, 'contact_number') !== false)
            ? 'This contact number is already registered. Please start over.'
            : 'That email address has already been registered. Please start over.';
          unset($_SESSION['signup_pending'], $_SESSION['signup_step']);
          $step = 'form';
        }
      }
    }
  }
}

// Resend OTP
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'resend') {
  $pending = $_SESSION['signup_pending'] ?? null;
  if (!$pending) {
    $step = 'form';
  } else {
    $issued = store_otp_issue($conn, 'signup', $pending['email']);
    if (!$issued['ok']) {
      if (!empty($issued['limit'])) {
        $errors[] = $issued['error'];
      } elseif (!empty($issued['cooldown'])) {
        $errors[] = 'Please wait ' . store_format_cooldown($issued['cooldown']) . ' before requesting another code.';
      } else {
        $errors[] = $issued['error'];
      }
    } else {
      $sent = sendOTP($pending['email'], $pending['first_name'], $issued['otp']);
      if ($sent) {
        $_SESSION['signup_pending']['otp_id'] = $issued['otp_id'];
        $_SESSION['signup_info'] = 'A new code has been sent to your email.';
        $q = '?step=verify';
        if ($return_to !== '') {
          $q .= '&return_to=' . urlencode($return_to);
        }
        header('Location: signup.php' . $q);
        exit;
      }
      store_otp_purge($conn, $issued['otp_id']);
      $errors[] = 'Could not send verification email. Please try again.';
    }
  }
}

if ($step === 'verify' && empty($_SESSION['signup_pending'])) {
  $step = 'form';
}

require_once __DIR__ . '/includes/header.php';
?>

<style>
  .index-page {
    background-color: #080304 !important;
    background-image:
      radial-gradient(circle at 90% 10%, rgba(90, 20, 20, 0.45) 0%, transparent 55%),
      radial-gradient(circle at 10% 90%, rgba(55, 55, 55, 0.35) 0%, transparent 50%),
      radial-gradient(circle at 50% 50%, rgba(35, 35, 35, 0.65) 0%, transparent 100%) !important;
    background-repeat: no-repeat;
    background-size: cover;
    background-position: center;
    background-attachment: fixed;
  }

  .auth-page-wrapper {
    position: relative;
    width: 100%;
    min-height: 100vh;
    display: flex;
    justify-content: center;
    align-items: center;
    background-color: #080304 !important;
    background-image:
      radial-gradient(circle at 90% 10%, rgba(90, 20, 20, 0.45) 0%, transparent 55%),
      radial-gradient(circle at 10% 90%, rgba(55, 55, 55, 0.35) 0%, transparent 50%),
      radial-gradient(circle at 50% 50%, rgba(35, 35, 35, 0.65) 0%, transparent 100%) !important;
    background-repeat: no-repeat;
    background-size: cover;
    background-position: center;
    overflow: hidden;
    padding: 40px 20px;
  }

  .auth-card::before,
  .auth-card::after {
    display: none !important;
    content: none !important;
  }

  html,
  body {
    overflow-x: hidden;
  }

  /* FIX: idinagdag ang left + transform para naka-center talaga ang watermark
     sa likod ng card, hindi nakadikit sa gilid */
  .bg-watermark {
    position: absolute;
    top: -50px;
    left: 50%;
    transform: translateX(-50%);
    z-index: 1;
    font-size: clamp(3rem, 9vw, 9rem);
    font-weight: 900;
    color: #D3D3D3;
    opacity: 0.90;
    letter-spacing: 12px;
    user-select: none;
    pointer-events: none;
    white-space: nowrap;
  }

  .auth-card {
    position: relative;
    z-index: 2;
    width: 100%;
    max-width: 760px;
    margin-top: 40px;
    padding: 2rem 2.5rem;
    border-radius: 20px;
    background: rgba(255, 255, 255, 0.04);
    backdrop-filter: blur(8px);
    -webkit-backdrop-filter: blur(8px);
    border: 1px solid var(--border-light);
    box-shadow: 0 12px 32px 0 rgba(0, 0, 0, 0.6);
  }

  .auth-card h2 {
    color: var(--text-primary);
    text-align: center;
    font-size: 1.75rem;
    font-weight: 700;
    margin-bottom: 0.5rem;
  }

  .auth-subtitle {
    color: #DADBDD !important;
    font-size: 0.9rem;
    margin-bottom: 1.5rem;
    line-height: 1.4;
    text-align: center;
  }

  .flash.error {
    background: rgba(239, 68, 68, 0.15);
    border: 1px solid var(--status-error);
    color: var(--status-error);
    padding: 0.75rem 1rem;
    border-radius: 8px;
    font-size: 0.875rem;
    margin-bottom: 1.25rem;
  }

  .flash.success {
    background: rgba(34, 197, 94, 0.15);
    border: 1px solid #22c55e;
    color: #22c55e;
    padding: 0.75rem 1rem;
    border-radius: 8px;
    font-size: 0.875rem;
    margin-bottom: 1.25rem;
  }

  .signup-columns {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 1.75rem;
    align-items: start;
  }

  @media (max-width: 720px) {
    .auth-card {
      max-width: 480px;
      padding: 1.5rem;
    }

    .signup-columns {
      grid-template-columns: 1fr;
      gap: 0;
    }
  }

  .form-group {
    margin-bottom: 1.1rem;
    text-align: left;
  }

  .form-group label {
    display: block;
    color: var(--text-secondary);
    font-size: 0.82rem;
    font-weight: 500;
    margin-bottom: 0.4rem;
  }

  .form-group input {
    width: 100%;
    padding: 0.65rem 1rem;
    background: transparent !important;
    backdrop-filter: blur(8px);
    -webkit-backdrop-filter: blur(8px);
    border: 1px solid var(--text-secondary) !important;
    border-radius: 20px !important;
    color: var(--text-primary);
    font-size: 0.9rem;
    outline: none;
    transition: all 0.2s ease;
    box-sizing: border-box;
  }

  .form-group input::placeholder {
    color: var(--text-muted);
  }

  .form-group input:focus {
    border-color: var(--accent-primary) !important;
    box-shadow: 0 0 0 2px rgba(176, 0, 32, 0.25);
  }

  .auth-name-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 10px;
  }

  @media (max-width: 480px) {
    .auth-name-grid {
      grid-template-columns: 1fr;
      gap: 0;
    }
  }

  .phone-input-group {
    display: flex;
    align-items: center;
    width: 100%;
    border: 1px solid var(--text-secondary);
    border-radius: 20px;
    background: transparent !important;
    backdrop-filter: blur(8px);
    -webkit-backdrop-filter: blur(8px);
    overflow: hidden;
    transition: all 0.2s ease;
    box-sizing: border-box;
  }

  .phone-input-group:focus-within {
    border-color: var(--accent-primary) !important;
    box-shadow: 0 0 0 2px rgba(176, 0, 32, 0.25);
  }

  .phone-prefix {
    padding: 0.65rem 0.85rem;
    background: rgba(255, 255, 255, 0.05);
    color: var(--text-secondary);
    font-size: 0.9rem;
    font-weight: 600;
    border-right: 1px solid var(--text-secondary);
    white-space: nowrap;
  }

  .phone-input-group input.phone-input {
    width: 100%;
    padding: 0.65rem 1rem !important;
    border: none !important;
    border-radius: 0 !important;
    background: transparent !important;
    color: var(--text-primary);
    font-size: 0.9rem;
    outline: none;
    box-shadow: none !important;
  }

  .phone-input-group input.phone-input:focus {
    border: none !important;
    box-shadow: none !important;
  }

  .pw-rule {
    color: #ee0055;
    transition: color 0.2s;
  }

  .pw-rule.ok {
    color: #2ecc71;
  }

  .auth-actions {
    margin-top: 1.5rem;
    display: flex;
    justify-content: center;
  }

  .btn {
    width: auto !important;
    min-width: 200px;
    max-width: 260px;
    border-radius: 20px !important;
    margin: 0 auto !important;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    padding: 9px 24px;
    font-weight: 700;
    font-size: 0.88rem;
    font-family: inherit;
    cursor: pointer;
    text-decoration: none;
    border: none;
    transition: all 0.3s ease;
    background: linear-gradient(135deg, #c11b17 0%, #8b0000 100%) !important;
    color: #ffffff !important;
    box-shadow: 0 4px 12px rgba(193, 27, 23, 0.3) !important;
  }

  .btn:hover {
    transform: translateY(-2px) !important;
    box-shadow: 0 6px 16px rgba(193, 27, 23, 0.4) !important;
    color: #ffffff !important;
    background: linear-gradient(135deg, #d42020 0%, #a01010 100%) !important;
  }

  .btn:active {
    transform: translateY(0) !important;
    box-shadow: 0 2px 6px rgba(193, 27, 23, 0.2) !important;
  }

  .auth-divider {
    display: flex;
    align-items: center;
    text-align: center;
    color: var(--text-muted);
    font-size: 0.85rem;
    margin: 1.5rem 0;
  }

  .auth-divider::before,
  .auth-divider::after {
    content: '';
    flex: 1;
    border-bottom: 1px solid var(--border-color);
  }

  .auth-divider::before {
    margin-right: 0.75rem;
  }

  .auth-divider::after {
    margin-left: 0.75rem;
  }

  .auth-bottom-link {
    color: #DADBDD !important;
    font-size: 0.875rem;
    text-align: center;
  }

  .auth-bottom-link a {
    color: var(--text-primary);
    font-weight: 600;
    text-decoration: none;
    transition: color 0.2s ease;
  }

  .auth-bottom-link a:hover {
    color: var(--accent-hover);
    text-decoration: underline;
  }

  @keyframes slideUpFade {
    from {
      opacity: 0;
      transform: translateY(40px);
    }

    to {
      opacity: 1;
      transform: translateY(0);
    }
  }

  @keyframes watermarkSlideUpFade {
    from {
      opacity: 0;
      transform: translate(-50%, 40px);
    }

    to {
      opacity: 0.90;
      transform: translate(-50%, 0);
    }
  }

  .store-navbar {
    animation: slideUpFade 0.7s ease-out forwards;
  }

  .bg-watermark {
    animation: watermarkSlideUpFade 0.9s ease-out forwards;
  }

  .auth-card {
    animation: slideUpFade 0.8s ease-out forwards;
  }

  /* ── Password rule checklist ── */
  .pw-rule {
    color: #e05;
    transition: color .2s;
  }

  .pw-rule.ok {
    color: #2ecc71;
  }

  /* ── Privacy Modal Styles ── */
  .privacy-modal-overlay {
    position: fixed;
    top: 0;
    left: 0;
    width: 100vw;
    height: 100vh;
    background: rgba(0, 0, 0, 0.8);
    backdrop-filter: blur(5px);
    z-index: 999999;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 16px;
    box-sizing: border-box;
  }

  .privacy-modal-card {
    background: var(--bg-secondary, #18181b);
    border: 1.5px solid var(--border-color, #27272a);
    border-radius: var(--radius-md, 12px);
    width: 100%;
    max-width: 540px;
    max-height: 90vh;
    display: flex;
    flex-direction: column;
    box-shadow: 0 20px 40px rgba(0, 0, 0, 0.7);
    animation: privacyModalIn 0.25s ease-out;
  }

  @keyframes privacyModalIn {
    from {
      opacity: 0;
      transform: translateY(16px) scale(0.97);
    }

    to {
      opacity: 1;
      transform: translateY(0) scale(1);
    }
  }

  .privacy-modal-header {
    padding: 16px 20px;
    border-bottom: 1px solid var(--border-light, #27272a);
    display: flex;
    justify-content: space-between;
    align-items: center;
  }

  .privacy-modal-header h3 {
    margin: 0;
    font-size: 1.05rem;
    font-weight: 800;
    color: var(--text-primary, #fff);
    display: flex;
    align-items: center;
    gap: 8px;
  }

  .privacy-close-btn {
    background: none;
    border: none;
    color: var(--text-muted, #a1a1aa);
    font-size: 1.5rem;
    cursor: pointer;
    line-height: 1;
    padding: 0 4px;
    transition: color 0.2s ease;
  }

  .privacy-close-btn:hover {
    color: #fff;
  }

  .privacy-modal-body {
    padding: 18px 20px;
    overflow-y: auto;
    flex: 1;
  }

  .privacy-scroll-box {
    background: var(--bg-primary, #09090b);
    border: 1.5px solid var(--border-color, #27272a);
    border-radius: var(--radius-sm, 8px);
    padding: 14px 16px;
    max-height: 240px;
    overflow-y: auto;
    font-size: 0.82rem;
    line-height: 1.6;
    color: var(--text-secondary, #d4d4d8);
    scrollbar-width: thin;
  }

  .privacy-scroll-box h4 {
    margin: 0 0 10px 0;
    font-size: 0.9rem;
    color: var(--accent-primary, #B00020);
    border-bottom: 1px dashed rgba(255, 255, 255, 0.15);
    padding-bottom: 6px;
  }

  .privacy-scroll-box ul {
    padding-left: 18px;
    margin: 6px 0 12px 0;
  }

  .privacy-checkbox-label {
    display: flex;
    align-items: flex-start;
    gap: 10px;
    cursor: pointer;
    color: var(--text-primary, #fff);
    user-select: none;
  }

  .privacy-checkbox-label input[type="checkbox"] {
    width: 18px;
    height: 18px;
    accent-color: var(--accent-primary, #B00020);
    cursor: pointer;
    margin-top: 2px;
    flex-shrink: 0;
  }

  .privacy-modal-footer {
    padding: 14px 20px;
    border-top: 1px solid var(--border-light, #27272a);
    display: flex;
    justify-content: flex-end;
    align-items: center;
    gap: 10px;
    flex-wrap: wrap;
  }

  .privacy-modal-footer .btn {
    width: auto !important;
    min-width: 0 !important;
    max-width: none !important;
    margin: 0 !important;
    flex: 1 1 auto;
    font-size: 0.85rem !important;
    padding: 10px 18px !important;
    white-space: normal !important;
    text-align: center;
    box-sizing: border-box !important;
  }

  .privacy-modal-footer .btn.secondary {
    background: transparent !important;
    border: 1px solid var(--border-color, #3f3f46) !important;
    color: var(--text-secondary, #a1a1aa) !important;
    box-shadow: none !important;
  }

  .privacy-modal-footer .btn.secondary:hover {
    background: rgba(255, 255, 255, 0.08) !important;
    color: #ffffff !important;
  }

  #btnAgreeProceed:disabled {
    opacity: 0.5;
    cursor: not-allowed;
  }

  #otpVerifyBtn:disabled {
    opacity: 0.5;
    cursor: not-allowed;
  }

  @media (max-width: 576px) {
    .privacy-modal-overlay {
      padding: 12px !important;
    }

    .privacy-modal-card {
      max-height: 94vh;
      border-radius: 12px;
      width: 100% !important;
    }

    .privacy-modal-header {
      padding: 12px 14px;
    }

    .privacy-modal-header h3 {
      font-size: 0.95rem;
    }

    .privacy-modal-body {
      padding: 12px 14px;
    }

    .privacy-scroll-box {
      max-height: 210px;
      padding: 10px 12px;
      font-size: 0.78rem;
    }

    .privacy-modal-footer {
      padding: 12px 14px;
      flex-direction: column-reverse;
      gap: 8px;
    }

    .privacy-modal-footer .btn {
      width: 100% !important;
      min-width: 100% !important;
      max-width: 100% !important;
    }
  }

  .otp-input {
    text-align: center;
    font-size: 1.3rem !important;
    letter-spacing: 6px !important;
    font-weight: 700;
  }

  .otp-input::placeholder {
    font-size: 0.85rem !important;
    letter-spacing: normal !important;
    font-weight: 400;
    color: var(--text-muted, #888);
  }
</style>

<body class="index-page">
  <div class="auth-page-wrapper">
    <div class="bg-watermark">

    </div>
    <div class="auth-card">

      <?php if ($step === 'verify'): ?>
        <!-- STEP 2: OTP Verification -->
        <div style="max-width:440px; margin:0 auto;">
          <div style="text-align:center; margin-bottom:24px;">
            <div style="width:64px;height:64px;background:rgba(176,0,32,0.1);border:2px solid var(--accent-primary);
            border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 16px;">
              <i class="fas fa-envelope-open-text" style="font-size:1.5rem;color:var(--accent-primary);"></i>
            </div>
            <h2 style="margin:0 0 8px;">Check Your Email</h2>
            <p class="auth-subtitle" style="margin-bottom:12px;">We sent a 6-digit code to
              <strong><?= htmlspecialchars($_SESSION['signup_pending']['email'] ?? '') ?></strong>. Enter it below to
              verify
              your account.
            </p>
            <div
              style="margin:14px 0 18px; padding:12px 14px; background:rgba(245,158,11,0.12); border:1px solid rgba(245,158,11,0.35); border-radius:12px; color:#f59e0b; font-size:0.83rem; text-align:center; line-height:1.4;">
              <i class="fas fa-exclamation-triangle" style="margin-right:6px; font-size:0.95rem;"></i>
              <strong>Can't find the email?</strong> Please check your <strong>Spam / Junk</strong> or Promotions folder.
            </div>
          </div>

          <?php foreach ($errors as $err): ?>
            <div class="flash error"><?= htmlspecialchars($err) ?></div>
          <?php endforeach; ?>
          <?php if (!empty($info)): ?>
            <div class="flash success"><?= htmlspecialchars($info) ?></div>
          <?php endif; ?>

          <form method="POST" id="otpVerifyForm">
            <input type="hidden" name="action" value="verify">
            <input type="hidden" name="return_to" value="<?= htmlspecialchars($return_to) ?>">
            <div class="form-group">
              <label>Verification Code</label>
              <input name="otp_code" class="otp-input" type="text" placeholder="Enter 6-digit code" maxlength="6"
                autocomplete="one-time-code" autofocus required>
            </div>
            <div class="auth-actions">
              <button class="btn" type="submit" id="otpVerifyBtn"><i class="fas fa-check-circle"></i> Verify Account</button>
            </div>
          </form>
          <script>
            (function () {
              var form = document.getElementById('otpVerifyForm');
              var btn = document.getElementById('otpVerifyBtn');
              if (!form || !btn) return;
              var submitted = false;
              form.addEventListener('submit', function (event) {
                if (submitted) {
                  event.preventDefault();
                  return;
                }
                submitted = true;
                btn.disabled = true;
                btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Verifying...';
                var resend = document.getElementById('otpResendBtn');
                if (resend) resend.disabled = true;
              });
            })();
          </script>

          <form method="POST" id="otpResendForm" style="margin-top:16px;text-align:center;">
            <input type="hidden" name="action" value="resend">
            <input type="hidden" name="return_to" value="<?= htmlspecialchars($return_to) ?>">
            <button type="submit" id="otpResendBtn"
              style="background:none;border:none;color:var(--text-secondary);cursor:pointer;font-size:0.9rem;text-decoration:underline;">
              Didn't receive a code? Resend
            </button>
            <div id="otpCountdown" style="margin-top:6px;font-size:0.85rem;color:var(--text-muted, #888);"></div>
          </form>
          <script>
            (function () {
              var seconds = <?= (int) store_otp_cooldown_left($conn, 'signup', strtolower($_SESSION['signup_pending']['email'] ?? '')) ?>;
              var btn = document.getElementById('otpResendBtn');
              var cd = document.getElementById('otpCountdown');
              var timer = null;
              function fmt(s) {
                var m = Math.floor(s / 60), ss = s % 60;
                return (m < 10 ? '0' : '') + m + ':' + (ss < 10 ? '0' : '') + ss;
              }
              function render() {
                if (seconds > 0) {
                  cd.textContent = 'Resend code in ' + fmt(seconds);
                  btn.disabled = true;
                } else {
                  cd.textContent = '';
                  btn.disabled = false;
                }
              }
              function tick() {
                if (seconds > 0) {
                  seconds--;
                  render();
                  if (seconds <= 0 && timer) { clearInterval(timer); timer = null; }
                }
              }
              if (seconds > 0) { timer = setInterval(tick, 1000); }
              render();
            })();
          </script>
        </div>

      <?php else: ?>
        <!-- STEP 1: Registration form -->
        <h2>Create Account</h2>
        <p class="auth-subtitle">Join Kicks on the South and start ordering premium kicks.</p>

        <?php foreach ($errors as $err): ?>
          <div class="flash error"><?= htmlspecialchars($err) ?></div>
        <?php endforeach; ?>

        <form method="POST" id="signupForm" onsubmit="return validateAndOpenPrivacy(event);">
          <input type="hidden" name="action" value="register">
          <input type="hidden" name="return_to" value="<?= htmlspecialchars($return_to) ?>">

          <div class="signup-columns">
            <div class="signup-column">
              <div class="auth-name-grid">
                <div class="form-group">
                  <label>First Name <span style="color:var(--accent-primary)">*</span></label>
                  <input name="first_name" placeholder="Juan" value="<?= htmlspecialchars($_POST['first_name'] ?? '') ?>"
                    required>
                </div>
                <div class="form-group">
                  <label>Last Name <span style="color:var(--accent-primary)">*</span></label>
                  <input name="last_name" placeholder="Dela Cruz"
                    value="<?= htmlspecialchars($_POST['last_name'] ?? '') ?>" required>
                </div>
              </div>

              <div class="form-group">
                <label>Username <span style="color:var(--accent-primary)">*</span></label>
                <input name="username" id="username" placeholder="juandc"
                  value="<?= htmlspecialchars($_POST['username'] ?? '') ?>" required
                  oninput="handleUsernameInput(this)">
                <div id="username-hint" style="margin-top:6px;font-size:0.82rem;display:none;"></div>
              </div>

              <div class="form-group">
                <label>Email Address <span style="color:var(--accent-primary)">*</span></label>
                <input name="email" id="email" type="email" placeholder="name@gmail.com or name@yahoo.com"
                  value="<?= htmlspecialchars($_POST['email'] ?? $_GET['email'] ?? '') ?>" required
                  oninput="debounceCheckEmail(this.value)">
                <div id="email-hint" style="margin-top:6px;font-size:0.82rem;display:none;"></div>
              </div>

              <div class="form-group">
                <label>Phone Number <span style="color:var(--accent-primary)">*</span></label>
                <div class="phone-input-group">
                  <span class="phone-prefix">+63</span>
                  <input class="phone-input" name="phone" id="phone" type="text" inputmode="numeric"
                    placeholder="9XXXXXXXXX" value="<?= htmlspecialchars($_POST['phone'] ?? '') ?>" required
                    maxlength="10"
                    oninput="this.value=this.value.replace(/[^0-9]/g,'').slice(0,10); checkPhone(this.value)"
                    onpaste="handlePhonePaste(event)"
                    onblur="checkPhoneAvailability(this.value)">
                </div>
                <div id="phone-hint" style="margin-top:6px;font-size:0.82rem;display:none;"></div>
              </div>
            </div>

            <div class="signup-column">
              <div class="form-group">
                <label>Password <span style="color:var(--accent-primary)">*</span></label>
                <div style="position: relative;">
                  <input type="password" name="password" id="password" placeholder="At least 8 characters" required
                    oninput="handlePasswordInput(this)" style="padding-right: 45px;">
                  <span class="password-toggle" onclick="toggleStorePassword('password', 'signup_pw_eye')"
                    style="position: absolute; right: 16px; top: 50%; transform: translateY(-50%); cursor: pointer; color: rgba(255, 255, 255, 0.6); display: flex; align-items: center; justify-content: center; z-index: 10;">
                    <svg id="signup_pw_eye" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24"
                      fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                      <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                      <circle cx="12" cy="12" r="3"></circle>
                    </svg>
                  </span>
                </div>
                <div id="pw-checklist" style="margin-top:10px;display:none;font-size:0.82rem;line-height:1.8;">
                  <div id="pw-len" class="pw-rule">✗ At least 8 characters</div>
                  <div id="pw-num" class="pw-rule">✗ At least 1 number (0–9)</div>
                  <div id="pw-spc" class="pw-rule">✗ At least 1 special character (@ ! _ - & % * # $ = ?)</div>
                  <div id="pw-chr" class="pw-rule">✗ Only letters, numbers, and @ ! _ - & % * # $ = ? allowed</div>
                </div>
                <div id="pw-invalid" style="margin-top:6px;font-size:0.82rem;display:none;"></div>
              </div>

              <div class="form-group">
                <label>Confirm Password <span style="color:var(--accent-primary)">*</span></label>
                <div style="position: relative;">
                  <input type="password" name="confirm_password" id="confirm_password"
                    placeholder="Re-enter your password" required oninput="checkConfirm()" style="padding-right: 45px;">
                  <span class="password-toggle" onclick="toggleStorePassword('confirm_password', 'signup_cpw_eye')"
                    style="position: absolute; right: 16px; top: 50%; transform: translateY(-50%); cursor: pointer; color: rgba(255, 255, 255, 0.6); display: flex; align-items: center; justify-content: center; z-index: 10;">
                    <svg id="signup_cpw_eye" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24"
                      fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                      <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                      <circle cx="12" cy="12" r="3"></circle>
                    </svg>
                  </span>
                </div>
                <div id="pw-match" style="margin-top:6px;font-size:0.82rem;display:none;"></div>
              </div>
            </div>
          </div>

          <script>
            function toggleStorePassword(inputId, iconId) {
              const pwdInput = document.getElementById(inputId);
              const eyeSvg = document.getElementById(iconId);
              if (!pwdInput || !eyeSvg) return;

              eyeSvg.setAttribute('viewBox', '0 0 24 24');

              if (pwdInput.type === 'password') {
                pwdInput.type = 'text';
                eyeSvg.innerHTML = `
                        <path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path>
                        <line x1="1" y1="1" x2="23" y2="23"></line>
                    `;
              } else {
                pwdInput.type = 'password';
                eyeSvg.innerHTML = `
                        <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                        <circle cx="12" cy="12" r="3"></circle>
                    `;
              }
            }

            let isPrivacyFormSubmitted = false;
            let userHasScrolledBottom = false;
            let isUsernameTaken = false;
            let isEmailTaken = false;
            let usernameTimer = null;
            let emailTimer = null;
            let phoneTimer = null;
            let usernameFlash = null;
            let pwFlash = null;

            function checkPhone(val) {
              var el = document.getElementById('phone-hint');
              if (!val.length) {
                el.style.display = 'none';
                return;
              }
              el.style.display = 'block';
              if (val.length > 0 && val[0] !== '9') {
                el.style.color = '#ee0055';
                el.textContent = '✗ Number must start with 9 (e.g. 9XXXXXXXXX).';
              } else if (val.length === 10 && val[0] === '9') {
                el.style.color = '#2ecc71';
                el.textContent = '✓ Looks good! We will format it as +63 9XXXXXXXXX.';
              } else if (val[0] === '9') {
                el.style.color = '#ee0055';
                el.textContent = '✗ ' + val.length + '/10 digits. Enter the last 10 digits only.';
              }
            }

            function handlePhonePaste(e) {
              e.preventDefault();
              var pasted = (e.clipboardData || window.clipboardData).getData('text');
              // strip everything except digits
              var digits = pasted.replace(/[^0-9]/g, '');
              // strip leading country code: 63 (e.g. 639097832283 → 9097832283)
              if (digits.startsWith('63') && digits.length > 10) {
                digits = digits.slice(2);
              }
              // strip leading 0 (e.g. 09097832283 → 9097832283)
              if (digits.startsWith('0') && digits.length > 10) {
                digits = digits.slice(1);
              }
              // take only first 10 digits
              digits = digits.slice(0, 10);
              e.target.value = digits;
              checkPhone(digits);
            }

            function checkPhoneAvailability(val) {
              clearTimeout(phoneTimer);
              const input = document.getElementById('phone');
              const hint = document.getElementById('phone-hint');
              val = (val || '').trim();
              if (val.length !== 10 || val[0] !== '9') {
                return;
              }
              hint.style.display = 'block';
              hint.style.color = 'var(--text-muted)';
              hint.textContent = 'Checking contact number availability...';

              phoneTimer = setTimeout(() => {
                fetch('check_user_availability.php?field=phone&value=' + encodeURIComponent(val))
                  .then(res => res.json())
                  .then(data => {
                    if (data.available) {
                      hint.style.color = '#2ecc71';
                      hint.textContent = '✓ ' + data.message;
                      input.style.borderColor = '#2ecc71';
                    } else {
                      hint.style.color = '#ee0055';
                      hint.textContent = '✗ ' + data.message;
                      input.style.borderColor = '#ee0055';
                    }
                  })
                  .catch(() => {
                    hint.style.display = 'none';
                  });
              }, 300);
            }

            function debounceCheckUsername(val) {
              clearTimeout(usernameTimer);
              const input = document.getElementById('username');
              const hint = document.getElementById('username-hint');
              val = val.trim();
              if (!val) {
                hint.style.display = 'none';
                input.style.borderColor = '';
                isUsernameTaken = false;
                return;
              }
              hint.style.display = 'block';
              hint.style.color = 'var(--text-muted)';
              hint.textContent = 'Checking username availability...';

              usernameTimer = setTimeout(() => {
                fetch('check_user_availability.php?field=username&value=' + encodeURIComponent(val))
                  .then(res => res.json())
                  .then(data => {
                    if (data.available) {
                      isUsernameTaken = false;
                      hint.style.color = '#2ecc71';
                      hint.textContent = '✓ ' + data.message;
                      input.style.borderColor = '#2ecc71';
                    } else {
                      isUsernameTaken = true;
                      hint.style.color = '#ee0055';
                      hint.textContent = '✗ ' + data.message;
                      input.style.borderColor = '#ee0055';
                    }
                  })
                  .catch(() => {
                    hint.style.display = 'none';
                  });
              }, 300);
            }

            function debounceCheckEmail(val) {
              clearTimeout(emailTimer);
              const input = document.getElementById('email');
              const hint = document.getElementById('email-hint');
              val = val.trim();
              if (!val || !val.includes('@')) {
                hint.style.display = 'none';
                input.style.borderColor = '';
                isEmailTaken = false;
                return;
              }
              if (!/^[a-zA-Z0-9._%+\-]+@(?:gmail\.com|yahoo\.com)$/i.test(val)) {
                hint.style.display = 'block';
                hint.style.color = '#ee0055';
                hint.textContent = '✗ Use a Gmail (@gmail.com) or Yahoo (@yahoo.com) address only.';
                input.style.borderColor = '#ee0055';
                isEmailTaken = false;
                return;
              }
              hint.style.display = 'block';
              hint.style.color = 'var(--text-muted)';
              hint.textContent = 'Checking email availability...';

              emailTimer = setTimeout(() => {
                fetch('check_user_availability.php?field=email&value=' + encodeURIComponent(val))
                  .then(res => res.json())
                  .then(data => {
                    if (data.available) {
                      isEmailTaken = false;
                      hint.style.color = '#2ecc71';
                      hint.textContent = '✓ ' + data.message;
                      input.style.borderColor = '#2ecc71';
                    } else {
                      isEmailTaken = true;
                      hint.style.color = '#ee0055';
                      hint.textContent = '✗ ' + data.message;
                      input.style.borderColor = '#ee0055';
                    }
                  })
                  .catch(() => {
                    hint.style.display = 'none';
                  });
              }, 300);
            }

            function handleUsernameInput(el) {
              var hint = document.getElementById('username-hint');
              var cleaned = el.value.replace(/[^a-zA-Z0-9_]/g, '');
              if (cleaned !== el.value) {
                el.value = cleaned;
                hint.style.display = 'block';
                hint.style.color = '#ee0055';
                hint.textContent = '✗ Username can only contain letters, numbers, and underscore (_).';
                if (usernameFlash) clearTimeout(usernameFlash);
                usernameFlash = setTimeout(function () {
                  hint.style.display = 'none';
                  debounceCheckUsername(el.value);
                }, 2000);
                return;
              }
              debounceCheckUsername(el.value);
            }

            function handlePasswordInput(el) {
              var msg = document.getElementById('pw-invalid');
              var cleaned = el.value.replace(/[^a-zA-Z0-9@!_\-\&%*#$=?]/g, '');
              if (cleaned !== el.value) {
                el.value = cleaned;
                msg.style.display = 'block';
                msg.style.color = '#e05';
                msg.textContent = '✗ Removed a symbol. Only these special characters are allowed: @ ! _ - & % * # $ = ?';
                if (pwFlash) clearTimeout(pwFlash);
                pwFlash = setTimeout(function () { msg.style.display = 'none'; }, 2500);
              }
              checkPasswordStrength(el.value);
            }

            function openPrivacyModal() {
              document.getElementById('privacyModal').style.display = 'flex';
              checkScrollPosition();
            }

            function closePrivacyModal() {
              document.getElementById('privacyModal').style.display = 'none';
            }

            function checkScrollPosition() {
              const box = document.getElementById('privacyScrollBox');
              if (!box) return;
              const isBottom = (box.scrollTop + box.clientHeight >= box.scrollHeight - 25);
              if (isBottom && !userHasScrolledBottom) {
                userHasScrolledBottom = true;
                document.getElementById('privacyConsentCheckbox').disabled = false;
                const hint = document.getElementById('scrollHint');
                if (hint) {
                  hint.style.color = '#2ecc71';
                  hint.innerHTML = '<i class="fas fa-check-circle"></i> Thank you for reviewing! Please check the consent agreement box above to continue.';
                }
                const marker = document.getElementById('scrollBottomMarker');
                if (marker) marker.style.display = 'block';
              }
            }

            document.addEventListener('DOMContentLoaded', function () {
              const box = document.getElementById('privacyScrollBox');
              if (box) {
                box.addEventListener('scroll', checkScrollPosition);
              }
            });

            function toggleAgreeButton() {
              const chk = document.getElementById('privacyConsentCheckbox');
              const btn = document.getElementById('btnAgreeProceed');
              if (btn && chk) {
                btn.disabled = !chk.checked;
              }
            }

            function validateAndOpenPrivacy(event) {
              if (isPrivacyFormSubmitted) {
                // Already firing the registration POST — swallow any further
                // submit attempts instead of letting them through.
                event.preventDefault();
                return false;
              }
              event.preventDefault();

              const form = document.getElementById('signupForm');
              const first = form.first_name.value.trim();
              const last = form.last_name.value.trim();
              const username = form.username.value.trim();
              const email = form.email.value.trim();
              const phone = form.phone.value.trim();
              const password = form.password.value;
              const confirm = form.confirm_password.value;

              if (!first || !last || !username || !email || !phone || !password || !confirm) {
                alert('Please fill out all required fields.');
                return false;
              }

              if (isUsernameTaken) {
                alert('Username is already taken. Please choose a different username.');
                return false;
              }

              if (!/^[a-zA-Z0-9_]+$/.test(username)) {
                alert('Username can only contain letters, numbers, and underscore (_).');
                document.getElementById('username').focus();
                return false;
              }

              if (!/^[a-zA-Z0-9._%+\-]+@(?:gmail\.com|yahoo\.com)$/i.test(email)) {
                alert('Email must be a valid Gmail (@gmail.com) or Yahoo (@yahoo.com) address.');
                document.getElementById('email').focus();
                return false;
              }

              if (isEmailTaken) {
                alert('Email address is already registered. Please enter a different email address.');
                return false;
              }

              if (phone.length !== 10) {
                alert('Contact number must be exactly 10 digits after +63.');
                return false;
              }

              if (phone[0] !== '9') {
                alert('Contact number must start with 9 (e.g. +63 9XXXXXXXXX).');
                document.getElementById('phone').focus();
                return false;
              }

              if (password.length < 8) {
                alert('Password must be at least 8 characters long.');
                return false;
              }

              if (!/[0-9]/.test(password)) {
                alert('Password must contain at least one number (0-9).');
                return false;
              }

              if (!/[@!_\-\&%*#$=?]/.test(password)) {
                alert('Password must contain at least one of these special characters: @ ! _ - & % * # $ = ?');
                return false;
              }

              if (/[^a-zA-Z0-9@!_\-\&%*#$=?]/.test(password)) {
                alert('Password can only contain letters, numbers, and the special characters: @ ! _ - & % * # $ = ?');
                document.getElementById('password').focus();
                return false;
              }

              if (password !== confirm) {
                alert('Passwords do not match.');
                return false;
              }

              openPrivacyModal();
              return false;
            }

            function submitRegistrationForm() {
              // Re-entry guard: only the FIRST click may submit. Spam-clicking
              // "Agree & Proceed" must not fire duplicate register POSTs.
              if (isPrivacyFormSubmitted) {
                return;
              }
              isPrivacyFormSubmitted = true;

              // Lock the modal so Cancel / close / "Agree" can't trigger more requests.
              const btn = document.getElementById('btnAgreeProceed');
              if (btn) {
                btn.disabled = true;
                btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Submitting...';
              }
              const modal = document.getElementById('privacyModal');
              if (modal) {
                const otherBtns = modal.querySelectorAll('button:not(#btnAgreeProceed)');
                for (let i = 0; i < otherBtns.length; i++) {
                  otherBtns[i].disabled = true;
                }
              }

              const form = document.getElementById('signupForm');
              form.submit();
            }

            function checkPasswordStrength(val) {
              var cl = document.getElementById('pw-checklist');
              cl.style.display = val.length ? 'block' : 'none';
              set('pw-len', val.length >= 8);
              set('pw-num', /[0-9]/.test(val));
              set('pw-spc', /[@!_\-\&%*#$=?]/.test(val));
              set('pw-chr', !/[^a-zA-Z0-9@!_\-\&%*#$=?]/.test(val));
              checkConfirm();
            }
            function set(id, ok) {
              var el = document.getElementById(id);
              el.classList.toggle('ok', ok);
              el.textContent = (ok ? '✓' : '✗') + el.textContent.slice(1);
            }
            function checkConfirm() {
              var pw = document.getElementById('password').value;
              var cf = document.getElementById('confirm_password').value;
              var el = document.getElementById('pw-match');
              if (!cf) { el.style.display = 'none'; return; }
              el.style.display = 'block';
              if (pw === cf) {
                el.style.color = '#2ecc71';
                el.textContent = '✓ Passwords match';
              } else {
                el.style.color = '#e05';
                el.textContent = '✗ Passwords do not match';
              }
            }
          </script>

          <div class="auth-actions">
            <button class="btn" type="submit"><i class="fas fa-paper-plane"></i> Create Account</button>
          </div>
        </form>

        <div class="auth-divider">or</div>

        <?php $signInUrl = 'login.php' . (!empty($return_to) ? '?return_to=' . urlencode($return_to) : ''); ?>
        <div class="auth-bottom-link">
          Already have an account? <a href="<?= htmlspecialchars($signInUrl) ?>">Sign In</a>
        </div>
      <?php endif; ?>

    </div>

    <?php if ($step !== 'verify'): ?>
      <!-- Privacy Notice & Data Consent Modal — INTENTIONALLY placed OUTSIDE .auth-card.
       .auth-card has a CSS animation (transform), and any transformed ancestor becomes
       the containing block for position:fixed children — which would push this modal
       off-center. Keeping it as a sibling of .auth-card (still inside .auth-page-wrapper,
       which has no transform) makes it center correctly on the full viewport. -->
      <div id="privacyModal" class="privacy-modal-overlay" style="display:none;">
        <div class="privacy-modal-card">
          <div class="privacy-modal-header">
            <h3><i class="fas fa-shield-alt" style="color:var(--accent-primary);"></i> Data Privacy Notice & Consent</h3>
            <button type="button" class="privacy-close-btn" onclick="closePrivacyModal()">&times;</button>
          </div>
          <div class="privacy-modal-body">
            <p style="font-size:0.82rem; color:var(--text-secondary); margin-bottom:12px; line-height:1.4;">
              Please read our Data Privacy Policy thoroughly. You must scroll to the bottom of the document to unlock and
              check the consent agreement.
            </p>

            <div id="privacyScrollBox" class="privacy-scroll-box">
              <h4>Kicks on the South - Privacy & Data Protection Policy</h4>
              <p><strong>1. Introduction</strong><br>
                Kicks on the South ("we", "us", or "our") is committed to protecting your personal data in compliance with
                Republic Act No. 10173, also known as the Data Privacy Act of 2012 (DPA). This Data Privacy Policy
                describes how we collect, use, store, process, and protect your information when you register an account
                and purchase products through our online platform.</p>

              <p><strong>2. Information We Collect</strong><br>
                When you create an account and use our store services, we collect personal information including but not
                limited to:
              <ul>
                <li>Full Name (First Name, Last Name)</li>
                <li>Username and Account Password Credentials</li>
                <li>Email Address</li>
                <li>Contact Number (+63 Mobile Number)</li>
                <li>Delivery and Billing Address</li>
                <li>Transaction records and Order history</li>
              </ul>
              </p>

              <p><strong>3. Purpose of Data Collection</strong><br>
                Your personal data is collected and processed solely for the following legitimate purposes:
              <ul>
                <li>Account Creation and Identity Verification via One-Time Password (OTP).</li>
                <li>Processing, fulfilling, and delivering your sneaker orders and purchases.</li>
                <li>Sending order confirmations, shipping updates, and customer support communications.</li>
                <li>Preventing fraudulent activities and safeguarding overall system security.</li>
              </ul>
              </p>

              <p><strong>4. Data Security and Confidentiality</strong><br>
                We implement appropriate organizational, physical, and technical security measures—including SSL
                encryption, secure password hashing, and restricted database access—to protect your personal data against
                unauthorized access, disclosure, alteration, or destruction. We will never sell or rent your personal
                information to third parties.</p>

              <p><strong>5. Data Subject Rights</strong><br>
                Under the Data Privacy Act of 2012, you have the right to be informed, access, correct, update, or request
                the deletion of your personal data stored in our system by contacting our Data Protection Officer or
                Customer Service team.</p>

              <p><strong>6. Acknowledgment & Consent</strong><br>
                By checking the agreement box below, you explicitly consent to the collection, processing, and storage of
                your personal data as outlined in this Privacy Policy.</p>

              <div id="scrollBottomMarker"
                style="display:none; text-align:center; padding:10px 0; color:#2ecc71; font-weight:700; font-size:0.82rem; border-top:1px dashed rgba(46,204,113,0.3); margin-top:10px;">
                ✓ You have reached the bottom of the Data Privacy Notice.
              </div>
            </div>

            <div class="privacy-consent-wrapper" style="margin-top:14px;">
              <label class="privacy-checkbox-label">
                <input type="checkbox" id="privacyConsentCheckbox" disabled onchange="toggleAgreeButton()">
                <span style="font-size:0.82rem; line-height:1.45;">
                  I understand and agree to the collection and use of my personal information in accordance with the Data
                  Privacy Policy.
                </span>
              </label>
              <div id="scrollHint"
                style="font-size:0.78rem; color:#e05; margin-top:8px; font-weight:600; display:flex; align-items:center; gap:5px;">
                <i class="fas fa-arrow-down"></i> Please scroll to the bottom of the Data Privacy Notice to unlock the
                consent box.
              </div>
            </div>
          </div>

          <div class="privacy-modal-footer">
            <button type="button" class="btn secondary" onclick="closePrivacyModal()">Cancel</button>
            <button type="button" class="btn" id="btnAgreeProceed" disabled onclick="submitRegistrationForm()">
              <i class="fas fa-check-circle"></i> Agree & Proceed to Verification
            </button>
          </div>
        </div>
      </div>
    <?php endif; ?>

  </div>
</body>
<?php require_once __DIR__ . '/includes/footer.php'; ?>