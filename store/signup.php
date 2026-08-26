<?php
require_once __DIR__ . '/config.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/../lib/PHPMailer/Exception.php';
require_once __DIR__ . '/../lib/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/../lib/PHPMailer/SMTP.php';
require_once __DIR__ . '/../includes/config_mail.php';

function sendOTP($recipientEmail, $recipientName, $code)
{
  try {
    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host = SMTP_HOST;
    $mail->SMTPAuth = true;
    $mail->Username = SMTP_USER;
    $mail->Password = SMTP_PASS;
    $mail->SMTPSecure = (SMTP_PORT == 465) ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Port = SMTP_PORT;
    $mail->setFrom(SMTP_USER, SMTP_FROM_NAME);

    $mail->addAddress($recipientEmail, $recipientName);
    $mail->isHTML(true);
    $mail->Subject = 'Verify your account – Kicks on the South';
    $mail->Body = "
            <div style='font-family:Arial,sans-serif;max-width:520px;margin:auto;background:#111;color:#fff;border-radius:12px;overflow:hidden;'>
              <div style='background:#B00020;padding:24px;text-align:center;'>
                <h2 style='margin:0;font-size:1.6rem;letter-spacing:2px;'>KICKS ON THE SOUTH</h2>
              </div>
              <div style='padding:30px;'>
                <p style='font-size:1rem;'>Hey <strong>$recipientName</strong>,</p>
                <p>Thanks for signing up! Use the verification code below to complete your registration:</p>
                <div style='background:#222;border:1px solid #B00020;border-radius:10px;padding:20px;text-align:center;font-size:2rem;font-weight:800;letter-spacing:12px;color:#fff;margin:24px 0;'>
                  $code
                </div>
                <p style='color:#aaa;font-size:0.85rem;'>This code expires in 10 minutes. If you didn't sign up, you can ignore this email.</p>
              </div>
              <div style='text-align:center;padding:16px;color:#555;font-size:0.8rem;'>
                &copy; " . date('Y') . " Kicks on the South. All rights reserved.
              </div>
            </div>
        ";
    $mail->AltBody = "Your verification code is: $code";
    return $mail->send();
  } catch (Exception $e) {
    return false;
  }
}

// ── Step logic ─────────────────────────────────────────────────────────────
$step = $_SESSION['signup_step'] ?? 'form';
$errors = [];

// STEP 1: Submit registration form
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'register') {
  $first = trim($_POST['first_name'] ?? '');
  $last = trim($_POST['last_name'] ?? '');
  $username = trim($_POST['username'] ?? '');
  $email = trim($_POST['email'] ?? '');
  $phoneRaw = trim($_POST['phone'] ?? '');
  $phoneDigits = preg_replace('/[^0-9]/', '', $phoneRaw);
  if (strlen($phoneDigits) === 10)
    $phoneDigits = '0' . $phoneDigits;
  $phone = $phoneDigits;
  $password = $_POST['password'] ?? '';
  $confirm = $_POST['confirm_password'] ?? '';

  if (!$first || !$last || !$username || !$email || !$phone || !$password)
    $errors[] = 'Please fill all required fields.';
  if (!filter_var($email, FILTER_VALIDATE_EMAIL))
    $errors[] = 'Please enter a valid email address.';
  if (!preg_match('/^09\d{9}$/', $phone))
    $errors[] = 'Contact number must be 10 digits after +63 and contain numbers only.';
  if ($password !== $confirm)
    $errors[] = 'Passwords do not match.';
  if (strlen($password) < 8)
    $errors[] = 'Password must be at least 8 characters.';
  if (!preg_match('/[0-9]/', $password))
    $errors[] = 'Password must contain at least one number.';
  if (!preg_match('/[^a-zA-Z0-9]/', $password))
    $errors[] = 'Password must contain at least one special character (e.g. @, #, !, %).';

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
  }

  if (empty($errors)) {
    // Generate OTP and store pending data in session
    $otp = strval(random_int(100000, 999999));
    $_SESSION['signup_pending'] = [
      'first_name' => $first,
      'last_name' => $last,
      'username' => $username,
      'email' => $email,
      'phone' => $phone,
      'pass_hash' => password_hash($password, PASSWORD_DEFAULT),
      'otp' => $otp,
      'otp_time' => time(),
    ];
    $_SESSION['signup_step'] = 'verify';

    $sent = sendOTP($email, $first, $otp);
    if (!$sent) {
      $errors[] = 'Could not send verification email. Please check your email and try again.';
      $_SESSION['signup_step'] = 'form';
      unset($_SESSION['signup_pending']);
    }
  }
  $step = $_SESSION['signup_step'] ?? 'form';
}

// STEP 2: Verify OTP
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'verify') {
  $entered = trim($_POST['otp_code'] ?? '');
  $pending = $_SESSION['signup_pending'] ?? null;

  if (!$pending) {
    $errors[] = 'Session expired. Please start again.';
    $_SESSION['signup_step'] = 'form';
  } else {
    $expired = (time() - $pending['otp_time']) > 600; // 10 min
    if ($expired) {
      $errors[] = 'Verification code expired. Please register again.';
      unset($_SESSION['signup_pending'], $_SESSION['signup_step']);
    } elseif ($entered !== $pending['otp']) {
      $errors[] = 'Incorrect verification code. Please try again.';
    } else {
      // NOTE: Full_Name is included here on purpose — it's used elsewhere
      // (e.g. login.php) as a fallback display name, so keep this column filled.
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

      $_SESSION['customer_id'] = $mainCustomerId;
      $_SESSION['customer_name'] = $pending['first_name'] . ' ' . $pending['last_name'];
      $_SESSION['customer_email'] = $pending['email'];
      $_SESSION['customer_username'] = $pending['username'];
      $_SESSION['customer_main_id'] = $mainCustomerId;
      $_SESSION['store_msg'] = 'Welcome, ' . $pending['first_name'] . '!';
      $_SESSION['store_msg_type'] = 'success';
      unset($_SESSION['signup_pending'], $_SESSION['signup_step']);
      header('Location: index.php?welcome=1');
      exit;
    }
  }
  $step = $_SESSION['signup_step'] ?? 'form';
}

// Resend OTP
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'resend') {
  $pending = $_SESSION['signup_pending'] ?? null;
  if ($pending) {
    $otp = strval(random_int(100000, 999999));
    $_SESSION['signup_pending']['otp'] = $otp;
    $_SESSION['signup_pending']['otp_time'] = time();
    sendOTP($pending['email'], $pending['first_name'], $otp);
    $step = 'verify';
    $info = 'A new code has been sent to your email.';
  }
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

  html, body {
  overflow-x: hidden;
}

  /* FIX: idinagdag ang left + transform para naka-center talaga ang watermark
     sa likod ng card, hindi nakadikit sa gilid */
  .bg-watermark {
    position: absolute;
    top: -7%;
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
    transition: all 0.25s ease;
    background: var(--accent-gradient);
    color: #fff;
    box-shadow: 0 2px 8px rgba(193, 27, 23, 0.25);
  }

  .btn:hover {
    transform: translateY(-1px);
    box-shadow: 0 4px 14px rgba(193, 27, 23, 0.35);
    color: #fff;
    background: linear-gradient(135deg, #d42020 0%, #a01010 100%);
  }

  .btn:active {
    transform: translateY(0);
    box-shadow: 0 1px 4px rgba(193, 27, 23, 0.2);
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

  .store-navbar {
    animation: slideUpFade 0.7s ease-out forwards;
  }

  .bg-watermark {
    animation: slideUpFade 0.9s ease-out forwards;
  }

  .auth-card {
    opacity: 0;
    animation: slideUpFade 0.8s ease-out 0.2s forwards;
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
    gap: 10px;
  }

  #btnAgreeProceed:disabled {
    opacity: 0.5;
    cursor: not-allowed;
  }
</style>

<body class="index-page">
<div class="auth-page-wrapper">
  <div class="bg-watermark">
    <span>Sign up</span>
  </div>
  <div class="auth-card">

    <?php if ($step === 'verify'): ?>
      <!-- STEP 2: OTP Verification -->
      <div style="max-width:440px; margin:0 auto;">
        <div style="text-align:center; margin-bottom:24px;">
          <div
            style="width:64px;height:64px;background:rgba(176,0,32,0.1);border:2px solid var(--accent-primary);
            border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 16px;">
            <i class="fas fa-envelope-open-text" style="font-size:1.5rem;color:var(--accent-primary);"></i>
          </div>
          <h2 style="margin:0 0 8px;">Check Your Email</h2>
          <p class="auth-subtitle" style="margin-bottom:16px;">We sent a 6-digit code to
            <strong><?= htmlspecialchars($_SESSION['signup_pending']['email'] ?? '') ?></strong>. Enter it below to verify
            your account.
          </p>
        </div>

        <?php foreach ($errors as $err): ?>
          <div class="flash error"><?= htmlspecialchars($err) ?></div>
        <?php endforeach; ?>
        <?php if (!empty($info)): ?>
          <div class="flash success"><?= htmlspecialchars($info) ?></div>
        <?php endif; ?>

        <form method="POST">
          <input type="hidden" name="action" value="verify">
          <div class="form-group">
            <label>Verification Code</label>
            <input name="otp_code" type="text" placeholder="Enter 6-digit code" maxlength="6"
              style="text-align:center;font-size:1.8rem;letter-spacing:12px;font-weight:700;" autocomplete="one-time-code"
              autofocus required>
          </div>
          <div class="auth-actions">
            <button class="btn" type="submit"><i class="fas fa-check-circle"></i> Verify Account</button>
          </div>
        </form>

        <form method="POST" style="margin-top:16px;text-align:center;">
          <input type="hidden" name="action" value="resend">
          <button type="submit"
            style="background:none;border:none;color:var(--text-secondary);cursor:pointer;font-size:0.9rem;text-decoration:underline;">
            Didn't receive a code? Resend
          </button>
        </form>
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
                <input name="last_name" placeholder="Dela Cruz" value="<?= htmlspecialchars($_POST['last_name'] ?? '') ?>"
                  required>
              </div>
            </div>

            <div class="form-group">
              <label>Username <span style="color:var(--accent-primary)">*</span></label>
              <input name="username" id="username" placeholder="juandc" value="<?= htmlspecialchars($_POST['username'] ?? '') ?>" required oninput="debounceCheckUsername(this.value)">
              <div id="username-hint" style="margin-top:6px;font-size:0.82rem;display:none;"></div>
            </div>

            <div class="form-group">
              <label>Email Address <span style="color:var(--accent-primary)">*</span></label>
              <input name="email" id="email" type="email" placeholder="juan@email.com"
                value="<?= htmlspecialchars($_POST['email'] ?? $_GET['email'] ?? '') ?>" required oninput="debounceCheckEmail(this.value)">
              <div id="email-hint" style="margin-top:6px;font-size:0.82rem;display:none;"></div>
            </div>

            <div class="form-group">
              <label>Phone Number <span style="color:var(--accent-primary)">*</span></label>
              <div class="phone-input-group">
                <span class="phone-prefix">+63</span>
                <input class="phone-input" name="phone" id="phone" type="text" inputmode="numeric" placeholder="9XXXXXXXXX"
                  value="<?= htmlspecialchars($_POST['phone'] ?? '') ?>" required maxlength="10"
                  oninput="this.value=this.value.replace(/[^0-9]/g,'').slice(0,10); checkPhone(this.value)">
              </div>
              <div id="phone-hint" style="margin-top:6px;font-size:0.82rem;display:none;"></div>
            </div>
          </div>

          <div class="signup-column">
            <div class="form-group">
              <label>Password <span style="color:var(--accent-primary)">*</span></label>
              <input type="password" name="password" id="password" placeholder="At least 8 characters" required
                oninput="checkPasswordStrength(this.value)">
              <div id="pw-checklist" style="margin-top:10px;display:none;font-size:0.82rem;line-height:1.8;">
                <div id="pw-len" class="pw-rule">✗ At least 8 characters</div>
                <div id="pw-num" class="pw-rule">✗ At least 1 number (0–9)</div>
                <div id="pw-spc" class="pw-rule">✗ At least 1 special character (@, #, !, % …)</div>
              </div>
            </div>

            <div class="form-group">
              <label>Confirm Password <span style="color:var(--accent-primary)">*</span></label>
              <input type="password" name="confirm_password" id="confirm_password" placeholder="Re-enter your password"
                required oninput="checkConfirm()">
              <div id="pw-match" style="margin-top:6px;font-size:0.82rem;display:none;"></div>
            </div>
          </div>
        </div>

        <script>
          let isPrivacyFormSubmitted = false;
          let userHasScrolledBottom = false;
          let isUsernameTaken = false;
          let isEmailTaken = false;
          let usernameTimer = null;
          let emailTimer = null;

          function checkPhone(val) {
            var el = document.getElementById('phone-hint');
            el.style.display = val.length ? 'block' : 'none';
            if (val.length === 10) {
              el.style.color = '#2ecc71';
              el.textContent = '✓ Looks good! We will format it as +63-09XXXXXXXXX.';
            } else if (val.length > 0) {
              el.style.color = '#ee0055';
              el.textContent = '✗ ' + val.length + '/10 digits. Enter the last 10 digits only.';
            } else {
              el.style.display = 'none';
            }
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
              return true;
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

            if (isEmailTaken) {
              alert('Email address is already registered. Please enter a different email address.');
              return false;
            }

            if (phone.length !== 10) {
              alert('Contact number must be exactly 10 digits after +63.');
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

            if (!/[^a-zA-Z0-9]/.test(password)) {
              alert('Password must contain at least one special character (e.g. @, #, !, %).');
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
            isPrivacyFormSubmitted = true;
            const form = document.getElementById('signupForm');
            form.submit();
          }

          function checkPasswordStrength(val) {
            var cl = document.getElementById('pw-checklist');
            cl.style.display = val.length ? 'block' : 'none';
            set('pw-len', val.length >= 8);
            set('pw-num', /[0-9]/.test(val));
            set('pw-spc', /[^a-zA-Z0-9]/.test(val));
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

      <div class="auth-bottom-link">
        Already have an account? <a href="login.php">Sign In</a>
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