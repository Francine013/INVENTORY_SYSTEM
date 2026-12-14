<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/../includes/mailer_config.php';

// Sends the email-change verification code to the NEW email address.
function sendEmailChangeCode($recipientEmail, $recipientName, $code)
{
    try {
        $mail = getMailer();
        if (!$mail) {
            return false;
        }
        $mail->addAddress($recipientEmail, $recipientName);
        $mail->isHTML(true);
        $mail->Subject = 'Verify Your New Email - Kicks on the South';
        $mail->Body = "
<div style='font-family:'Jakarta Sans', sans-serif;background:#f3f4f6;padding:24px 12px;'>
  <div style='max-width:480px;margin:0 auto;background:#ffffff;border-radius:10px;overflow:hidden;border:1px solid #e5e7eb;'>
    <div style='background:#181818;padding:18px;text-align:center;border-bottom:3px solid #8b0000;'>
      <h1 style='color:#ffffff;margin:0;font-size:18px;letter-spacing:1px;font-weight:800;'>KICKS ON THE SOUTH</h1>
      <p style='color:#d9d9d9;margin:4px 0 0 0;font-size:11px;font-weight:700;text-transform:uppercase;'>Email Change Verification</p>
    </div>
    <div style='padding:22px 20px;'>
      <h2 style='color:#111827;font-size:15px;margin:0 0 8px 0;'>Hello $recipientName,</h2>
      <p style='color:#4b5563;font-size:13px;margin:0 0 16px 0;line-height:1.5;'>
        You requested to change the email address on your account to this address.
        Use the 6-digit verification code below to confirm the change.
      </p>
      <div style='background:#f8fafc;border:1px solid #eeeeee;border-left:3px solid #8b0000;border-radius:6px;padding:16px;text-align:center;margin-bottom:16px;'>
        <div style='font-size:10px;color:#64748b;font-weight:bold;text-transform:uppercase;margin-bottom:6px;'>Verification Code</div>
        <div style='font-size:28px;font-weight:800;letter-spacing:6px;color:#111827;'>$code</div>
      </div>
      <p style='color:#9ca3af;font-size:11px;margin:0;line-height:1.4;text-align:center;'>
        If you did not request this change, you can safely ignore this email.
      </p>
    </div>
    <div style='background:#f3f4f6;padding:12px;text-align:center;font-size:11px;color:#9ca3af;border-top:1px solid #e5e7eb;'>
      &copy; " . date('Y') . " Kicks on the South. All rights reserved.
    </div>
  </div>
</div>
";
        $mail->AltBody = "Your email change verification code is: $code";
        return $mail->send();
    } catch (Exception $e) {
        error_log('[Mailer] sendEmailChangeCode failed for ' . $recipientEmail . ': ' . $e->getMessage());
        return false;
    }
}

$locationData = function_exists('store_load_ph_locations') ? store_load_ph_locations() : ['provinces' => []];
$builtinProvinces = [
  'Metro Manila', 'Ilocos Norte', 'Ilocos Sur', 'La Union', 'Pangasinan', 'Batanes', 'Cagayan', 'Isabela',
  'Nueva Vizcaya', 'Quirino', 'Aurora', 'Bataan', 'Bulacan', 'Nueva Ecija', 'Pampanga', 'Tarlac', 'Zambales',
  'Batangas', 'Cavite', 'Laguna', 'Quezon', 'Rizal', 'Marinduque', 'Occidental Mindoro', 'Oriental Mindoro',
  'Palawan', 'Romblon', 'Albay', 'Camarines Norte', 'Camarines Sur', 'Catanduanes', 'Masbate', 'Sorsogon',
  'Aklan', 'Antique', 'Capiz', 'Guimaras', 'Iloilo', 'Negros Occidental', 'Bohol', 'Cebu', 'Negros Oriental',
  'Siquijor', 'Biliran', 'Eastern Samar', 'Leyte', 'Northern Samar', 'Samar (Western Samar)', 'Southern Leyte',
  'Zamboanga del Norte', 'Zamboanga del Sur', 'Zamboanga Sibugay', 'Bukidnon', 'Camiguin', 'Lanao del Norte',
  'Misamis Occidental', 'Misamis Oriental', 'Davao de Oro', 'Davao del Norte', 'Davao del Sur', 'Davao Occidental',
  'Davao Oriental', 'Cotabato (North Cotabato)', 'Sarangani', 'South Cotabato', 'Sultan Kudarat',
  'Agusan del Norte', 'Agusan del Sur', 'Dinagat Islands', 'Surigao del Norte', 'Surigao del Sur',
  'Basilan', 'Lanao del Sur', 'Maguindanao', 'Sulu', 'Tawi-Tawi', 'Abra', 'Apayao', 'Benguet', 'Ifugao',
  'Kalinga', 'Mountain Province'
];
$locationProvinces = ($locationData['provinces'] ?? []);
if (count($locationProvinces) === 0) {
  $locationProvinces = array_map(function ($name) {
    return ['name' => $name];
  }, $builtinProvinces);
}

// --- Process POST before any HTML output ---
$returnTo = $_GET['return_to'] ?? $_POST['return_to'] ?? '';
if ($returnTo && !preg_match('/^[a-zA-Z0-9_\-\.\?\=\&\%]+$/', $returnTo)) {
  $returnTo = '';
}
$redirectTo = $_GET['redirect_to'] ?? '';
if ($redirectTo && !preg_match('/^[a-zA-Z0-9_\-\.\?\=\&\%]+$/', $redirectTo)) {
  $redirectTo = '';
}

if (session_status() === PHP_SESSION_NONE)
  session_start();

// ── AJAX (JSON): request / verify the email-change OTP ─────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'email_change_request') {
  if (!store_is_logged_in()) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Not authenticated.']);
    exit;
  }
  store_require_csrf_json();
  header('Content-Type: application/json');

  $custId = (int) $_SESSION['customer_id'];
  $newEmail = trim($_POST['email'] ?? '');
  $res = ['success' => false, 'message' => '', 'cooldown' => 0];

  if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL) || !preg_match('/@(gmail|yahoo)\.com$/i', $newEmail)) {
    $res['message'] = 'Only @gmail.com and @yahoo.com email addresses are allowed.';
    echo json_encode($res);
    exit;
  }

  $dup = $conn->prepare("SELECT COUNT(*) FROM customer WHERE LOWER(Email) = ? AND Customer_ID != ?");
  $dup->execute([strtolower($newEmail), $custId]);
  if ((int) $dup->fetchColumn() > 0) {
    $res['message'] = 'This email address is already registered to another account.';
    echo json_encode($res);
    exit;
  }

  $cur = $conn->prepare("SELECT Email, COALESCE(NULLIF(Full_Name, ''), NULLIF(CONCAT_WS(' ', First_Name, Last_Name), '')) AS Name FROM customer WHERE Customer_ID = ?");
  $cur->execute([$custId]);
  $curRow = $cur->fetch(PDO::FETCH_ASSOC);
  if ($curRow && strtolower(trim((string) ($curRow['Email'] ?? ''))) === strtolower($newEmail)) {
    $res['message'] = 'You are already using this email address.';
    echo json_encode($res);
    exit;
  }

  $issued = store_otp_issue($conn, 'email_change', $newEmail);
  if (!$issued['ok']) {
    if (!empty($issued['limit'])) {
      $res['message'] = $issued['error'];
    } elseif (!empty($issued['cooldown'])) {
      $res['cooldown'] = (int) $issued['cooldown'];
      $res['message'] = 'Please wait ' . store_format_cooldown((int) $issued['cooldown']) . ' before requesting another code.';
    } else {
      $res['message'] = $issued['error'];
    }
    echo json_encode($res);
    exit;
  }

  $_SESSION['email_change_pending'] = ['email' => $newEmail, 'otp_id' => $issued['otp_id']];

  $displayName = trim((string) ($curRow['Name'] ?? ''));
  if (!$displayName) {
    $displayName = 'Valued Customer';
  }
  if (sendEmailChangeCode($newEmail, $displayName, $issued['otp'])) {
    $res['success'] = true;
    $res['message'] = 'A 6-digit verification code has been sent to ' . htmlspecialchars($newEmail) . '.';
    $res['cooldown'] = (int) $issued['cooldown'];
  } else {
    store_otp_purge($conn, (int) $issued['otp_id']);
    unset($_SESSION['email_change_pending']);
    $res['message'] = 'Could not send the verification email. Please try again later.';
  }
  echo json_encode($res);
  exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'email_change_verify') {
  if (!store_is_logged_in()) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Not authenticated.']);
    exit;
  }
  store_require_csrf_json();
  header('Content-Type: application/json');

  $pending = $_SESSION['email_change_pending'] ?? null;
  $newEmail = trim($_POST['email'] ?? '');
  $code = trim($_POST['code'] ?? '');
  $res = ['success' => false, 'message' => ''];

  if (!is_array($pending) || strcasecmp(trim((string) ($pending['email'] ?? '')), $newEmail) !== 0) {
    $res['message'] = 'Please request a new verification code for this email address.';
    echo json_encode($res);
    exit;
  }

  $attRow = $conn->prepare("SELECT attempts FROM store_otp WHERE id = ?");
  $attRow->execute([(int) ($pending['otp_id'] ?? 0)]);
  if ((int) $attRow->fetchColumn() >= 5) {
    $res['message'] = 'Too many incorrect attempts. Please request a new verification code.';
    echo json_encode($res);
    exit;
  }

  $v = store_otp_verify($conn, 'email_change', $pending['email'], (int) ($pending['otp_id'] ?? 0), $code, true);
  if ($v['ok']) {
    $res['success'] = true;
    $res['message'] = 'New email verified. You can now save your changes.';
  } else {
    $res['message'] = $v['error'];
  }
  echo json_encode($res);
  exit;
}

// ── AJAX (JSON): inline email availability check (database-backed) ────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'email_check') {
  if (!store_is_logged_in()) {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Not authenticated.']);
    exit;
  }
  store_require_csrf_json();
  header('Content-Type: application/json');

  $now = microtime(true);
  if (($now - (float) ($_SESSION['email_check_last'] ?? 0)) < 0.25) {
    http_response_code(429);
    echo json_encode(['available' => true, 'message' => '']);
    exit;
  }
  $_SESSION['email_check_last'] = $now;

  $custId = (int) $_SESSION['customer_id'];
  $newEmail = trim($_POST['email'] ?? '');
  $res = ['available' => true, 'message' => ''];

  if (filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
    $dup = $conn->prepare("SELECT COUNT(*) FROM customer WHERE LOWER(Email) = ? AND Customer_ID != ?");
    $dup->execute([strtolower($newEmail), $custId]);
    if ((int) $dup->fetchColumn() > 0) {
      $res['available'] = false;
      $res['message'] = 'Email address is already registered.';
    }
  }

  echo json_encode($res);
  exit;
}

// ── Profile save (classic POST) ────────────────────────────────────────────
if (isset($_POST['update_profile'])) {
  $profileRedirect = $returnTo ?: 'profile.php';

  if (empty($_SESSION['customer_id'])) {
    header('Location: login.php?return_to=' . urlencode($profileRedirect), true, 303);
    exit;
  }
  if (!store_verify_csrf()) {
    $_SESSION['store_msg'] = 'Your session expired. Please try again.';
    $_SESSION['store_msg_type'] = 'error';
    header('Location: ' . $profileRedirect, true, 303);
    exit;
  }

  $custId = (int) $_SESSION['customer_id'];
  $firstName = trim($_POST['first_name'] ?? '');
  $lastName = trim($_POST['last_name'] ?? '');
  $email = trim($_POST['email'] ?? '');
  $full = trim($firstName . ' ' . $lastName);

  if ($firstName && $email) {
    $cur = $conn->prepare("SELECT Email FROM customer WHERE Customer_ID = ?");
    $cur->execute([$custId]);
    $storedEmail = trim((string) ($cur->fetchColumn() ?: ''));
    $emailChanged = (strtolower($email) !== strtolower($storedEmail));
    $saveError = '';
    $otpOk = false;
    $pending = null;

    if ($emailChanged) {
      if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/@(gmail|yahoo)\.com$/i', $email)) {
        $saveError = 'Only @gmail.com and @yahoo.com email addresses are allowed.';
      } else {
        $dup = $conn->prepare("SELECT COUNT(*) FROM customer WHERE LOWER(Email) = ? AND Customer_ID != ?");
        $dup->execute([strtolower($email), $custId]);
        if ((int) $dup->fetchColumn() > 0) {
          $saveError = 'This email address is already registered to another account.';
        } else {
          $pending = $_SESSION['email_change_pending'] ?? null;
          $otpOk = is_array($pending)
            && strcasecmp(trim((string) ($pending['email'] ?? '')), $email) === 0
            && store_otp_require_verified($conn, 'email_change', strtolower($email), (int) ($pending['otp_id'] ?? 0));
          if (!$otpOk) {
            $saveError = 'Your new email address has not been verified. Please verify it with the code sent to your new email before saving.';
            unset($_SESSION['email_change_pending']);
          }
        }
      }
    }

    if ($saveError) {
      $_SESSION['store_msg'] = $saveError;
      $_SESSION['store_msg_type'] = 'error';
    } else {
      $finalEmail = $emailChanged ? $email : $storedEmail;
      $upd = $conn->prepare("UPDATE customer SET First_Name = ?, Last_Name = ?, Full_Name = ?, Email = ? WHERE Customer_ID = ?");
      $upd->execute([$firstName, $lastName, $full, $finalEmail, $custId]);
      if ($emailChanged && $otpOk && is_array($pending)) {
        store_otp_consume($conn, (int) ($pending['otp_id'] ?? 0));
        unset($_SESSION['email_change_pending']);
      }
      $_SESSION['customer_name'] = $full;
      $_SESSION['store_msg'] = 'Profile updated successfully!';
      $_SESSION['store_msg_type'] = 'success';
    }
  }

  header('Location: ' . $profileRedirect, true, 303);
  exit;
}

if (!store_is_logged_in()) {
  header('Location: login.php?return_to=profile.php');
  exit;
}
store_no_cache_headers();
$cust = $_SESSION['customer_id'];

// Fetch Personal Info
$stmt = $conn->prepare("SELECT * FROM customer WHERE Customer_ID = ?");
$stmt->execute([$cust]);
$customer = $stmt->fetch(PDO::FETCH_ASSOC);
$customerName = is_array($customer)
  ? trim($customer['Full_Name'] ?: (($customer['First_Name'] ?? '') . ' ' . ($customer['Last_Name'] ?? '')))
  : '';
$customerName = $customerName ?: 'there';

// Calculate Avatar Initials
$words = explode(" ", $customerName);
$initials = "";
foreach ($words as $w) {
  $initials .= strtoupper(substr($w, 0, 1));
}
$initials = substr($initials, 0, 2);
if (empty($initials)) {
  $initials = "U";
}

require_once dirname(__DIR__) . '/includes/loyalty_helper.php';
$loyalty = getCustomerLoyalty($cust, $conn);

// Fetch Addresses
ensureSingleDefaultAddress($conn, (int) $cust);

$addrStmt = $conn->prepare("SELECT * FROM customer_addresses WHERE Customer_ID = ? ORDER BY Is_Default DESC, Created_At DESC");
$addrStmt->execute([$cust]);
$addresses = $addrStmt->fetchAll(PDO::FETCH_ASSOC);

// Routing helpers (only redirect to checkout if user originally came from checkout via return_to)
$backTarget = $returnTo ?: 'index.php';
$profileFormReturn = $returnTo;
$addrModalReturn = $returnTo ? ('profile.php?redirect_to=' . urlencode($returnTo)) : 'profile.php';
$setDefaultReturn = $returnTo ? ('profile.php?redirect_to=' . urlencode($returnTo)) : 'profile.php';
$deleteReturn = $returnTo ? ('profile.php?return_to=' . urlencode($returnTo)) : 'profile.php';

require_once __DIR__ . '/includes/header.php';
?>

<div class="store-content">
  <style>
    /* Clean Luxury Monochrome & Red Profile Layout (Matching dashboard.php) */
    .profile-wrap {
      max-width: 960px;
      margin: 0 auto;
      padding: 10px 0 40px;
    }

    /* Open Containerless Hero Header */
    .profile-hero-section {
      width: 100%;
      margin-bottom: 24px;
    }

    .profile-hero-header {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 18px;
      flex-wrap: wrap;
    }

    .profile-hero-left {
      display: flex;
      align-items: center;
      gap: 16px;
      min-width: 0;
      flex: 1;
    }

    .profile-avatar-circle {
      width: 62px;
      height: 62px;
      font-size: 1.35rem;
      font-weight: 800;
      border-radius: 50%;
      background: linear-gradient(135deg, var(--accent-primary, #B00020) 0%, #68000f 100%);
      color: #fff;
      display: flex;
      justify-content: center;
      align-items: center;
      border: 2px solid rgba(255, 255, 255, 0.15);
      flex-shrink: 0;
      box-shadow: 0 4px 14px rgba(176, 0, 32, 0.35);
    }

    .profile-hero-info {
      min-width: 0;
      flex: 1;
    }

    .profile-hero-name {
      font-size: 1.25rem;
      font-weight: 800;
      color: #ffffff;
      line-height: 1.25;
      margin-bottom: 2px;
      word-break: break-word;
    }

    .profile-hero-username {
      font-size: 0.8rem;
      color: var(--accent-primary, #B00020);
      font-weight: 700;
      margin-bottom: 6px;
    }

    .profile-hero-badges {
      display: flex;
      flex-wrap: wrap;
      gap: 6px;
      align-items: center;
    }

    .profile-badge-pill {
      display: inline-flex;
      align-items: center;
      gap: 5px;
      padding: 3px 10px;
      border-radius: 14px;
      font-size: 0.72rem;
      font-weight: 700;
      letter-spacing: 0.02em;
    }

    .profile-badge-loyalty {
      background: rgba(176, 0, 32, 0.15);
      border: 1px solid rgba(176, 0, 32, 0.35);
      color: #ffffff;
    }

    .profile-badge-id {
      background: #1c1c1c;
      border: 1px solid rgba(255, 255, 255, 0.1);
      color: #d4d4d8;
    }

    .profile-hero-actions {
      display: flex;
      align-items: center;
      gap: 10px;
      flex-wrap: wrap;
    }

    .profile-btn-primary {
      padding: 9px 20px;
      font-size: 0.8rem;
      font-weight: 800;
      text-transform: uppercase;
      letter-spacing: 0.04em;
      border-radius: 20px;
      background: var(--accent-gradient, linear-gradient(135deg, #B00020 0%, #800015 100%));
      color: #fff;
      border: none;
      display: inline-flex;
      align-items: center;
      gap: 8px;
      cursor: pointer;
      text-decoration: none;
      transition: background 0.2s ease;
      box-shadow: 0 4px 14px rgba(176, 0, 32, 0.35);
    }

    .profile-btn-primary:hover {
      background: var(--accent-hover, #D90429);
      color: #fff;
    }

    .profile-btn-primary:disabled,
    .profile-btn-primary:disabled:hover {
      opacity: 0.55;
      cursor: not-allowed;
      box-shadow: none;
      background: #555;
    }

    .profile-btn-secondary {
      padding: 8px 16px;
      font-size: 0.75rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: 0.04em;
      border-radius: 20px;
      background: #181818;
      color: #d4d4d8;
      border: 1px solid rgba(255, 255, 255, 0.14);
      cursor: pointer;
      display: inline-flex;
      align-items: center;
      gap: 6px;
      text-decoration: none;
      transition: all 0.2s ease;
    }

    .profile-btn-secondary:hover {
      background: rgba(255, 255, 255, 0.1);
      border-color: rgba(255, 255, 255, 0.25);
      color: #ffffff;
    }

    /* Subtle Section Dividers */
    .dash-section-divider {
      height: 1px;
      background: rgba(255, 255, 255, 0.1);
      margin: 26px 0;
      width: 100%;
    }

    /* Section Headings */
    .dash-section-title {
      font-size: 0.95rem;
      font-weight: 800;
      letter-spacing: 0.05em;
      text-transform: uppercase;
      color: #ffffff;
      margin: 0 0 4px 0;
    }

    .dash-section-sub {
      color: #a1a1aa;
      font-size: 0.78rem;
      margin: 0 0 16px 0;
      line-height: 1.4;
    }

    .profile-section-header {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 4px;
      gap: 12px;
      flex-wrap: wrap;
    }

    /* Form Fields */
    .profile-form-grid {
      display: grid;
      grid-template-columns: repeat(2, 1fr);
      gap: 16px 20px;
    }

    .profile-form-full {
      grid-column: 1 / -1;
    }

    .profile-form-group {
      display: flex;
      flex-direction: column;
      gap: 5px;
    }

    .profile-form-group label {
      font-size: 0.72rem;
      font-weight: 700;
      color: #a1a1aa;
      text-transform: uppercase;
      letter-spacing: 0.05em;
    }

    .profile-form-group input {
      width: 100%;
      padding: 9px 12px;
      height: 38px;
      border-radius: 8px;
      border: 1px solid rgba(255, 255, 255, 0.12);
      background: #141414;
      color: #fff;
      font-size: 0.88rem;
      font-family: inherit;
      box-sizing: border-box;
      outline: none;
      transition: all 0.2s ease;
    }

    .profile-form-group input:focus {
      border-color: var(--accent-primary, #B00020);
      background: #181818;
      box-shadow: 0 0 0 3px rgba(176, 0, 32, 0.2);
    }

    .profile-form-actions {
      display: flex;
      justify-content: flex-end;
      margin-top: 16px;
    }

    /* Redirect / hand-off banner */
    .profile-redirect-banner {
      max-width: 960px;
      margin: 0 auto 20px;
      background: rgba(16, 185, 129, 0.12);
      border: 1px solid #10B981;
      border-radius: 12px;
      padding: 14px 18px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 15px;
      flex-wrap: wrap;
    }

    .profile-redirect-banner .msg {
      display: flex;
      align-items: center;
      gap: 12px;
      color: #fff;
      font-weight: 600;
      font-size: 0.88rem;
    }

    .profile-redirect-banner .msg i {
      color: #10B981;
      font-size: 1.1rem;
    }

    .profile-redirect-banner #redirectCountdown {
      color: #10B981;
      font-size: 1rem;
    }

    .profile-redirect-banner .btn {
      padding: 6px 14px;
      font-size: 0.8rem;
      font-weight: 700;
      white-space: nowrap;
    }

    /* Compact & Balanced Address Book Display */
    .addr-grid {
      display: grid;
      grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
      gap: 12px;
    }

    .addr-card {
      background: #141414;
      border: 1px solid rgba(255, 255, 255, 0.09);
      border-radius: 10px;
      padding: 12px 14px;
      position: relative;
      transition: all 0.2s ease;
      cursor: pointer;
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      min-height: 90px;
    }

    .addr-card:hover {
      border-color: rgba(255, 255, 255, 0.2);
      background: #181818;
    }

    .addr-card.is-default {
      border-color: rgba(176, 0, 32, 0.45);
      background: rgba(176, 0, 32, 0.05);
    }

    .addr-header {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 6px;
      gap: 8px;
    }

    .addr-label {
      font-weight: 800;
      font-size: 0.84rem;
      color: #ffffff;
      display: flex;
      align-items: center;
      gap: 6px;
    }

    .addr-default-badge {
      font-size: 0.62rem;
      font-weight: 800;
      background: var(--accent-primary, #B00020);
      color: #fff;
      padding: 2px 7px;
      border-radius: 10px;
      text-transform: uppercase;
      letter-spacing: 0.03em;
    }

    .addr-actions {
      display: flex;
      align-items: center;
      gap: 4px;
    }

    .btn-icon {
      background: #202020;
      border: 1px solid rgba(255, 255, 255, 0.1);
      color: #a1a1aa;
      cursor: pointer;
      transition: all 0.2s ease;
      font-size: 0.72rem;
      width: 28px;
      height: 28px;
      border-radius: 6px;
      display: inline-flex;
      align-items: center;
      justify-content: center;
    }

    .btn-icon:hover {
      color: #ffffff;
      background: #282828;
      border-color: rgba(255, 255, 255, 0.2);
    }

    .btn-icon.delete-btn:hover {
      color: #ff6b6b;
      background: rgba(176, 0, 32, 0.15);
      border-color: rgba(176, 0, 32, 0.35);
    }

    .addr-phone {
      font-weight: 600;
      color: #a1a1aa;
      font-size: 0.78rem;
      margin-bottom: 4px;
    }

    .addr-body {
      font-size: 0.82rem;
      color: #d4d4d8;
      line-height: 1.45;
      word-break: break-word;
    }

    .addr-empty-state {
      text-align: center;
      padding: 28px 16px;
      border: 1px dashed rgba(255, 255, 255, 0.12);
      border-radius: 10px;
      color: #a1a1aa;
      font-size: 0.84rem;
    }

    /* Modal styling */
    .addr-modal {
      display: none;
      position: fixed;
      inset: 0;
      background: rgba(0, 0, 0, 0.85);
      z-index: 999999 !important;
      align-items: center;
      justify-content: center;
      backdrop-filter: blur(6px);
      padding: 16px;
      overflow-y: auto;
    }

    .addr-modal.active {
      display: flex;
    }

    .modal-box {
      background: #161616;
      width: 100%;
      max-width: 480px;
      border-radius: 16px;
      border: 1px solid rgba(255, 255, 255, 0.12);
      padding: 24px;
      max-height: 90vh;
      overflow-y: auto;
      box-shadow: 0 20px 50px rgba(0, 0, 0, 0.8);
    }

    @media (max-width: 600px) {
      .modal-box {
        padding: 20px 16px;
      }
    }

    .modal-header {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 16px;
      border-bottom: 1px solid rgba(255, 255, 255, 0.08);
      padding-bottom: 12px;
    }

    .modal-title {
      font-size: 1rem;
      font-weight: 800;
      color: #ffffff;
      text-transform: uppercase;
      letter-spacing: 0.04em;
    }

    .modal-close {
      background: rgba(255, 255, 255, 0.05);
      border: 1px solid rgba(255, 255, 255, 0.1);
      color: #a1a1aa;
      cursor: pointer;
      font-size: 1rem;
      width: 30px;
      height: 30px;
      border-radius: 8px;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      transition: all 0.2s ease;
    }

    .modal-close:hover {
      color: #ffffff;
      background: rgba(255, 255, 255, 0.12);
    }

    .addr-modal .form-group {
      width: 100%;
      display: block;
      margin-bottom: 14px;
    }

    .addr-modal .form-group label {
      display: block;
      margin-bottom: 6px;
      font-size: 0.72rem;
      font-weight: 700;
      color: #a1a1aa;
      text-transform: uppercase;
      letter-spacing: 0.05em;
    }

    .addr-modal input[type="text"],
    .addr-modal select {
      width: 100%;
      padding: 9px 12px;
      height: 38px;
      border-radius: 8px;
      border: 1px solid rgba(255, 255, 255, 0.12);
      background: #141414;
      color: #fff;
      font-size: 0.88rem;
      font-family: inherit;
      outline: none;
      box-sizing: border-box;
      transition: all 0.2s ease;
    }

    .addr-modal select:disabled {
      opacity: 0.45;
      cursor: not-allowed;
      background: #101010;
    }

    .addr-modal input[type="text"]:focus,
    .addr-modal select:focus {
      border-color: var(--accent-primary, #B00020);
      background: #181818;
      box-shadow: 0 0 0 3px rgba(176, 0, 32, 0.2);
    }

    .addr-modal input[readonly] {
      background: #101010;
      color: #71717a;
      cursor: default;
    }

    .addr-modal select option {
      background: #161616;
      color: #fff;
    }

    .addr-modal .grid-2 {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 12px;
    }

    @media (max-width: 500px) {
      .addr-modal .grid-2 {
        grid-template-columns: 1fr;
      }
    }

    .addr-modal .grid-2 .form-group {
      margin-bottom: 0;
    }

    .default-checkbox-wrap {
      display: flex;
      align-items: center;
      gap: 10px;
      padding: 10px 14px;
      background: rgba(255, 255, 255, 0.03);
      border: 1px solid rgba(255, 255, 255, 0.1);
      border-radius: 8px;
      cursor: pointer;
      margin-top: 10px;
      transition: background 0.2s ease;
    }

    .default-checkbox-wrap:hover {
      background: rgba(255, 255, 255, 0.06);
    }

    .default-checkbox-wrap input[type="checkbox"] {
      width: 16px;
      height: 16px;
      cursor: pointer;
      accent-color: var(--accent-primary, #B00020);
      margin: 0;
    }

    .default-checkbox-wrap span {
      font-size: 0.82rem;
      font-weight: 600;
      color: #d4d4d8;
      cursor: pointer;
      user-select: none;
    }

    .modal-actions {
      display: flex;
      gap: 10px;
      justify-content: flex-end;
      margin-top: 18px;
      padding-top: 14px;
      border-top: 1px solid rgba(255, 255, 255, 0.08);
    }

    .modal-actions .btn {
      padding: 8px 16px;
      font-size: 0.82rem;
      font-weight: 700;
      border-radius: 8px;
    }

    @media (max-width: 768px) {
      .profile-form-grid {
        grid-template-columns: 1fr;
        gap: 12px;
      }
      .addr-grid {
        grid-template-columns: 1fr;
      }
    }

    @media (max-width: 600px) {
      .profile-avatar-circle {
        width: 48px;
        height: 48px;
        font-size: 1.1rem;
      }
      .profile-hero-name {
        font-size: 1.05rem;
      }
      .profile-hero-actions {
        width: 100%;
        justify-content: flex-start;
      }
      .profile-btn-primary, .profile-btn-secondary {
        flex: 1;
        justify-content: center;
        text-align: center;
      }
    }
  </style>



  <?php if (!empty($redirectTo)): ?>
    <div class="profile-redirect-banner">
      <div class="msg">
        <i class="fas fa-spinner fa-spin"></i>
        <span>Changes saved! Returning to checkout in <strong id="redirectCountdown">2</strong>s...</span>
      </div>
      <a href="<?= htmlspecialchars($redirectTo) ?>" class="btn">Return Now</a>
    </div>
    <script>
      (function () {
        var secondsLeft = 2;
        var countdownEl = document.getElementById('redirectCountdown');
        var timer = setInterval(function () {
          secondsLeft--;
          if (countdownEl) countdownEl.textContent = secondsLeft;
          if (secondsLeft <= 0) {
            clearInterval(timer);
            window.location.href = <?= json_encode($redirectTo) ?>;
          }
        }, 1000);
      })();
    </script>
  <?php endif; ?>

  <div class="profile-wrap fade-in">
    <!-- Hero Profile Header (Matching dashboard.php) -->
    <div class="profile-hero-section">
      <div class="profile-hero-header">
        <div class="profile-hero-left">
          <div class="profile-avatar-circle"><?= htmlspecialchars($initials) ?></div>
          <div class="profile-hero-info">
            <div class="profile-hero-name"><?= htmlspecialchars($customerName) ?></div>
            <div class="profile-hero-username">@<?= htmlspecialchars($customer['Username'] ?? 'member') ?></div>
            <div class="profile-hero-badges">
              <div class="profile-badge-pill profile-badge-loyalty">
                <i class="fas fa-crown" style="color: #ff6b6b;"></i>
                <span><?= htmlspecialchars($loyalty['badge'] ?? 'Member') ?> &bull; <?= number_format($loyalty['points'] ?? 0) ?> Pts</span>
              </div>
              <div class="profile-badge-pill profile-badge-id">
                ID: <?= htmlspecialchars(store_get_customer_display_id($conn, $cust)) ?>
              </div>
            </div>
          </div>
        </div>
        <div class="profile-hero-actions">
          <a class="profile-btn-secondary" href="dashboard.php">
            <i class="fas fa-arrow-left"></i> Dashboard
          </a>
          <a class="profile-btn-secondary" href="index.php">Store</a>
        </div>
      </div>
    </div>

    <!-- SUBTLE DIVIDER -->
    <div class="dash-section-divider"></div>

    <!-- Personal Information Section (Containerless, Open & Clean) -->
    <div class="profile-personal-section">
      <h3 class="dash-section-title">Personal Information</h3>
      <p class="dash-section-sub">Update your personal account details below.</p>

      <form method="POST" id="personalInfoForm">
        <?php echo store_csrf_field(); ?>
        <input type="hidden" name="update_profile" value="1">
        <input type="hidden" name="return_to" value="<?= htmlspecialchars($profileFormReturn) ?>">
        <div class="profile-form-grid">
          <div class="profile-form-group">
            <label>First Name</label>
            <input name="first_name" value="<?= htmlspecialchars($customer['First_Name'] ?? '') ?>" required>
          </div>
          <div class="profile-form-group">
            <label>Last Name</label>
            <input name="last_name" value="<?= htmlspecialchars($customer['Last_Name'] ?? '') ?>" required>
          </div>
          <div class="profile-form-group profile-form-full">
            <label>Email Address</label>
            <input name="email" type="email" value="<?= htmlspecialchars($customer['Email'] ?? '') ?>" required>
            <small id="emailAvailabilityMsg" class="email-availability-msg" style="display:none;margin-top:4px;color:#ef4444;font-size:0.75rem;font-weight:600;">Email address is already registered.</small>
            <small style="display:block;margin-top:5px;color:#a1a1aa;font-size:0.75rem;">Only @gmail.com and @yahoo.com addresses are allowed. Changing your email requires verifying a code sent to the new address.</small>
          </div>
        </div>
        <div class="profile-form-actions">
          <button class="profile-btn-primary" type="submit" id="profileSaveBtn" disabled>Save Changes</button>
        </div>
      </form>

      <!-- Verify New Email Modal -->
      <div class="addr-modal" id="emailOtpModal">
        <div class="modal-box">
          <div class="modal-header">
            <div class="modal-title" id="emailOtpTitle">Verify New Email</div>
            <button type="button" class="modal-close" onclick="closeEmailOtpModal()"><i class="fas fa-times"></i></button>
          </div>
          <div style="padding:18px 0 0;">
            <p style="margin:0 0 14px;font-size:0.88rem;line-height:1.5;color:#d4d4d8;">
              Current email &rarr; <strong id="emailOtpCur" style="color:#ffffff;font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-weight:600;word-break:break-all;"></strong><br>
              New email &rarr; <strong id="emailOtpNew" style="color:#ffffff;font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-weight:600;word-break:break-all;"></strong>
            </p>

            <div class="form-group" style="margin-bottom:14px;">
              <label style="display:block;margin-bottom:6px;font-size:0.72rem;font-weight:700;color:#a1a1aa;text-transform:uppercase;letter-spacing:0.05em;">Enter the 6-digit code sent to your new email</label>
              <input type="text" id="emailOtpCode" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" placeholder="000000" disabled
                style="letter-spacing:6px;font-weight:700;text-align:center;">
            </div>

            <p id="emailOtpMsg" style="margin:0 0 12px;font-size:0.8rem;min-height:1.1em;"></p>

            <div class="modal-actions">
              <button type="button" class="profile-btn-secondary" id="emailOtpSendBtn">Send Code</button>
              <button type="button" class="profile-btn-primary" id="emailOtpVerifyBtn" disabled>Verify &amp; Save</button>
            </div>
          </div>
        </div>
      </div>

      <script>
        (function () {
          var form = document.getElementById('personalInfoForm');
          var saveBtn = document.getElementById('profileSaveBtn');
          if (!form || !saveBtn) return;

          var fields = ['first_name', 'last_name', 'email'];
          var originals = {};
          fields.forEach(function (name) {
            var el = form.querySelector('[name="' + name + '"]');
            originals[name] = el ? el.value.trim() : '';
          });

          var emailFormat = /^[^\s@]+@(gmail|yahoo)\.com$/i;

          function profileHasChanges() {
            return fields.some(function (name) {
              var el = form.querySelector('[name="' + name + '"]');
              return el && el.value.trim() !== originals[name];
            });
          }

          function updateProfileSaveState() {
            saveBtn.disabled = !profileHasChanges() || emailInvalid;
          }

          fields.forEach(function (name) {
            var el = form.querySelector('[name="' + name + '"]');
            if (el) {
              el.addEventListener('input', updateProfileSaveState);
              el.addEventListener('change', updateProfileSaveState);
            }
          });

          // ── Inline email validation (format + database availability) ──
          var emailEl = form.querySelector('[name="email"]');
          var emailAvailMsg = document.getElementById('emailAvailabilityMsg');
          var emailInvalid = false;
          var emailCheckTimer = null;

          function setEmailError(message) {
            emailInvalid = !!message;
            if (emailAvailMsg) {
              emailAvailMsg.style.display = message ? 'block' : 'none';
              emailAvailMsg.textContent = message || '';
            }
            updateProfileSaveState();
          }

          function checkEmailAvailability() {
            if (!emailEl) return;
            var value = emailEl.value.trim();

            if (!value || value.toLowerCase() === originals.email.toLowerCase()) {
              setEmailError('');
              return;
            }

            if (!emailFormat.test(value)) {
              setEmailError('Only @gmail.com and @yahoo.com email addresses are allowed.');
              return;
            }

            var fd = new FormData();
            fd.append('action', 'email_check');
            fd.append('email', value);
            fetch('profile.php', { method: 'POST', body: fd })
              .then(function (r) {
                if (!r.ok) return null;
                return r.json();
              })
              .then(function (d) {
                if (!d) return;
                setEmailError(d.available === false ? (d.message || 'Email address is already registered.') : '');
              })
              .catch(function () {});
          }

          if (emailEl) {
            emailEl.addEventListener('input', function () {
              if (emailCheckTimer) clearTimeout(emailCheckTimer);
              emailCheckTimer = setTimeout(checkEmailAvailability, 400);
            });
            emailEl.addEventListener('change', checkEmailAvailability);
          }

          updateProfileSaveState();

          // ── Email-change verification (OTP modal) ─────────────────────
          var emailOtpModal = document.getElementById('emailOtpModal');
          var emailOtpCur = document.getElementById('emailOtpCur');
          var emailOtpNew = document.getElementById('emailOtpNew');
          var emailOtpMsg = document.getElementById('emailOtpMsg');
          var emailOtpCode = document.getElementById('emailOtpCode');
          var emailOtpSendBtn = document.getElementById('emailOtpSendBtn');
          var emailOtpVerifyBtn = document.getElementById('emailOtpVerifyBtn');
          if (!emailOtpModal || !emailOtpSendBtn || !emailOtpVerifyBtn) return;

          var pendingOtpEmail = null;
          var verifiedEmail = null;
          var cooldownTimer = null;
          var cooldownForEmail = null;

          function setOtpMsg(text, ok) {
            emailOtpMsg.textContent = text || '';
            emailOtpMsg.style.color = ok ? '#16a34a' : '#ef4444';
          }

          function setVerifyBtnLoading(loading) {
            if (!emailOtpVerifyBtn) return;
            emailOtpVerifyBtn.disabled = loading;
            emailOtpVerifyBtn.textContent = loading ? 'Verifying...' : 'Verify & Save';
          }

          function clearOtpCooldown() {
            if (cooldownTimer) { clearInterval(cooldownTimer); cooldownTimer = null; }
            cooldownForEmail = null;
            if (emailOtpSendBtn) {
              emailOtpSendBtn.disabled = false;
              emailOtpSendBtn.textContent = 'Send Code';
            }
          }

          function startOtpCooldown(seconds) {
            clearOtpCooldown();
            var left = Math.max(1, seconds | 0);
            cooldownForEmail = pendingOtpEmail;
            emailOtpSendBtn.disabled = true;
            emailOtpSendBtn.textContent = 'Resend in ' + left + 's';
            cooldownTimer = setInterval(function () {
              left--;
              if (left <= 0) { clearOtpCooldown(); }
              else { emailOtpSendBtn.textContent = 'Resend in ' + left + 's'; }
            }, 1000);
          }

          window.openEmailOtpModal = function (newEmail) {
            pendingOtpEmail = newEmail;
            if (newEmail && cooldownForEmail && newEmail.toLowerCase() !== cooldownForEmail.toLowerCase()) {
              clearOtpCooldown();
            }
            setVerifyBtnLoading(false);
            emailOtpCur.textContent = originals.email;
            emailOtpNew.textContent = newEmail;
            emailOtpMsg.textContent = '';
            emailOtpCode.value = '';
            emailOtpCode.disabled = true;
            emailOtpVerifyBtn.disabled = true;
            emailOtpModal.classList.add('active');
          };

          window.closeEmailOtpModal = function () {
            emailOtpModal.classList.remove('active');
          };

          emailOtpSendBtn.addEventListener('click', async function () {
            if (!pendingOtpEmail) return;
            setOtpMsg('Sending code...', false);
            emailOtpSendBtn.disabled = true;
            var fd = new FormData();
            fd.append('action', 'email_change_request');
            fd.append('email', pendingOtpEmail);
            try {
              var r = await fetch('profile.php', { method: 'POST', body: fd });
              var d = await r.json();
              if (d.success) {
                setOtpMsg(d.message || 'Code sent.', true);
                emailOtpCode.disabled = false;
                emailOtpVerifyBtn.disabled = false;
                startOtpCooldown(d.cooldown || 300);
              } else {
                setOtpMsg(d.message || 'Could not send the code.', false);
                if (d.cooldown) startOtpCooldown(d.cooldown);
                else emailOtpSendBtn.disabled = false;
              }
            } catch (err) {
              setOtpMsg('Could not reach the server. Please try again.', false);
              emailOtpSendBtn.disabled = false;
            }
          });

          emailOtpVerifyBtn.addEventListener('click', async function () {
            var code = (emailOtpCode.value || '').trim();
            if (!/^\d{6}$/.test(code)) { setOtpMsg('Please enter the 6-digit code.', false); return; }
            if (!pendingOtpEmail) return;
            setOtpMsg('Verifying code...', false);
            setVerifyBtnLoading(true);
            if (emailOtpSendBtn) emailOtpSendBtn.disabled = true;
            var fd = new FormData();
            fd.append('action', 'email_change_verify');
            fd.append('email', pendingOtpEmail);
            fd.append('code', code);
            try {
              var r = await fetch('profile.php', { method: 'POST', body: fd });
              var d = await r.json();
              if (d.success) {
                verifiedEmail = pendingOtpEmail;
                clearOtpCooldown();
                setOtpMsg('Verified! Saving...', true);
                form.submit();
              } else {
                setOtpMsg(d.message || 'Verification failed. Please try again.', false);
                setVerifyBtnLoading(false);
                if (!cooldownTimer && emailOtpSendBtn) emailOtpSendBtn.disabled = false;
              }
            } catch (err) {
              setOtpMsg('Could not reach the server. Please try again.', false);
              setVerifyBtnLoading(false);
              if (!cooldownTimer && emailOtpSendBtn) emailOtpSendBtn.disabled = false;
            }
          });

          form.addEventListener('submit', function (event) {
            if (!profileHasChanges()) {
              event.preventDefault();
              return;
            }

            if (emailInvalid) {
              event.preventDefault();
              if (emailEl) emailEl.focus();
              return;
            }

            var emailEl = form.querySelector('[name="email"]');
            var newEmail = emailEl ? emailEl.value.trim() : '';
            var emailChanged = newEmail.toLowerCase() !== originals.email.toLowerCase();

            if (!emailChanged) return;

            event.preventDefault();
            if (!emailFormat.test(newEmail)) {
              setEmailError('Only @gmail.com and @yahoo.com email addresses are allowed.');
              if (emailEl) emailEl.focus();
              return;
            }
            if (verifiedEmail && verifiedEmail.toLowerCase() === newEmail.toLowerCase()) {
              form.submit();
              return;
            }
            openEmailOtpModal(newEmail);
          });
        })();
      </script>
    </div>

    <!-- SUBTLE DIVIDER -->
    <div class="dash-section-divider"></div>

    <!-- Address Book Section (Compact, Balanced & Responsive) -->
    <div class="profile-address-section">
      <div class="profile-section-header">
        <div>
          <h3 class="dash-section-title" style="margin:0;">Address Book</h3>
          <p class="dash-section-sub" style="margin:4px 0 0 0;">Manage your delivery addresses and set a default for checkout.</p>
        </div>
        <button type="button" class="profile-btn-secondary" onclick="openAddressModal()">
          <i class="fas fa-plus"></i> Add Address
        </button>
      </div>

      <?php if (empty($addresses)): ?>
        <div class="addr-empty-state" style="margin-top:14px;">
          <p style="margin:0;">No addresses saved yet. Click "Add Address" above to save one.</p>
        </div>
      <?php else: ?>
        <div class="addr-grid" style="margin-top:14px;">
          <?php foreach ($addresses as $add): ?>
            <div class="addr-card <?= $add['Is_Default'] ? 'is-default' : '' ?>"
              data-address-id="<?= (int) $add['Address_ID'] ?>" data-is-default="<?= $add['Is_Default'] ? '1' : '0' ?>"
              title="Click to set as default address">
              <div class="addr-header">
                <div class="addr-label">
                  <i class="fas <?= $add['Label'] === 'Work' ? 'fa-building' : 'fa-home' ?>"></i>
                  <?= htmlspecialchars($add['Label']) ?>
                  <?php if ($add['Is_Default']): ?>
                    <span class="addr-default-badge">Default</span>
                  <?php endif; ?>
                </div>
                <div class="addr-actions">
                  <form id="set_default_form_<?= (int) $add['Address_ID'] ?>" method="POST" action="address_handler.php"
                    style="display:none;">
                    <input type="hidden" name="action" value="set_default">
                    <input type="hidden" name="address_id" value="<?= (int) $add['Address_ID'] ?>">
                    <input type="hidden" name="return_to" value="<?= htmlspecialchars($setDefaultReturn) ?>">
                  </form>

                  <button type="button" class="btn-icon edit-address-btn" title="Edit Address"
                    data-address='<?= json_encode($add, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>'>
                    <i class="fas fa-edit"></i>
                  </button>

                  <form method="POST" action="address_handler.php" onsubmit="return confirm('Delete this address?');">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="address_id" value="<?= $add['Address_ID'] ?>">
                    <input type="hidden" name="return_to" value="<?= htmlspecialchars($deleteReturn) ?>">
                    <button type="submit" class="btn-icon delete-btn" title="Delete Address"><i
                        class="fas fa-trash"></i></button>
                  </form>
                </div>
              </div>
              <?php if (!empty($add['Contact_Number'])): ?>
                <div class="addr-phone">
                  <?= htmlspecialchars($add['Contact_Number']) ?>
                </div>
              <?php endif; ?>
              <div class="addr-body"><?= htmlspecialchars($add['Full_Address']) ?></div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>
</div>

<script>
  window.phLocationsData = <?= json_encode($locationData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
</script>

<!-- Address Modal -->
<div class="addr-modal" id="addrModal">
  <div class="modal-box">
    <div class="modal-header">
      <div class="modal-title" id="addrModalTitle">Add New Address</div>
      <button class="modal-close" onclick="closeAddressModal()"><i class="fas fa-times"></i></button>
    </div>
    <form id="addrForm" method="POST" action="address_handler.php" onsubmit="clearAddressDraft()">
      <input type="hidden" name="action" value="add" id="addrAction">
      <input type="hidden" name="address_id" value="" id="addrId">
      <input type="hidden" name="return_to" value="<?= htmlspecialchars($addrModalReturn) ?>">

      <div class="form-group">
        <label>Label</label>
        <select name="label" id="addrLabel" required>
          <option value="Home">Home</option>
          <option value="Work">Work</option>
          <option value="Other">Other</option>
        </select>
      </div>

      <div class="form-group">
        <label>Street / House No.</label>
        <input type="text" name="addr_street" id="addrStreet" placeholder="e.g. 123 Main St, Apt 4B" required>
      </div>

      <div class="form-group">
        <label>Province</label>
        <select name="addr_province" id="addrProvince" class="location-select" required>
          <option value="">Select Province</option>
          <?php foreach ($locationProvinces as $lp): ?>
            <option value="<?= htmlspecialchars($lp['name']) ?>"><?= htmlspecialchars($lp['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="grid-2">
        <div class="form-group">
          <label>City / Municipality</label>
          <select name="addr_city" id="addrCity" class="location-select" required disabled>
            <option value="">Select City / Municipality</option>
          </select>
        </div>
        <div class="form-group">
          <label>Barangay</label>
          <select name="addr_barangay" id="addrBarangay" class="location-select" required disabled>
            <option value="">Select Barangay</option>
          </select>
        </div>
      </div>

      <div class="form-group">
        <label>Postal Code</label>
        <input type="text" name="addr_postal" id="addrPostal" placeholder="Auto-filled from location" readonly>
      </div>

      <label class="default-checkbox-wrap" for="addrDefault">
        <input type="checkbox" name="is_default" id="addrDefault" value="1">
        <span>Set as Default Address</span>
      </label>

      <div class="modal-actions">
        <button type="button" class="profile-btn-secondary" onclick="closeAddressModal()">Cancel</button>
        <button class="profile-btn-primary" type="submit">Save Address</button>
      </div>
    </form>
  </div>
</div>

<script>
  function saveAddressDraft() {
    const draft = {
      action: document.getElementById('addrAction')?.value || 'add',
      id: document.getElementById('addrId')?.value || '',
      label: document.getElementById('addrLabel')?.value || 'Home',
      street: document.getElementById('addrStreet')?.value || '',
      province: document.getElementById('addrProvince')?.value || '',
      city: document.getElementById('addrCity')?.value || '',
      barangay: document.getElementById('addrBarangay')?.value || '',
      postal: document.getElementById('addrPostal')?.value || '',
      isDefault: document.getElementById('addrDefault')?.checked || false
    };
    if (draft.street.trim() || draft.province) {
      sessionStorage.setItem('store_address_modal_draft', JSON.stringify(draft));
    }
  }

  function clearAddressDraft() {
    sessionStorage.removeItem('store_address_modal_draft');
  }

  function restoreAddressDraft() {
    try {
      const raw = sessionStorage.getItem('store_address_modal_draft');
      if (!raw) return;
      const draft = JSON.parse(raw);
      if (!draft || (!draft.street && !draft.province)) return;

      if (document.getElementById('addrAction')) document.getElementById('addrAction').value = draft.action || 'add';
      if (document.getElementById('addrId')) document.getElementById('addrId').value = draft.id || '';
      if (document.getElementById('addrLabel')) document.getElementById('addrLabel').value = draft.label || 'Home';
      if (document.getElementById('addrStreet')) document.getElementById('addrStreet').value = draft.street || '';
      if (document.getElementById('addrPostal')) document.getElementById('addrPostal').value = draft.postal || '';
      if (document.getElementById('addrDefault')) document.getElementById('addrDefault').checked = !!draft.isDefault;

      const modal = document.getElementById('addrModal');
      if (modal) modal.classList.add('active');

      if (window.populateAddressLocationOptions) {
        window.populateAddressLocationOptions(draft.province || '', draft.city || '', draft.barangay || '');
      }
    } catch (e) { }
  }

  function resetAddressFormFields() {
    clearAddressDraft();
    const modal = document.getElementById('addrModal');
    if (!modal) return;

    document.getElementById('addrAction').value = 'add';
    document.getElementById('addrId').value = '';
    document.getElementById('addrLabel').value = 'Home';
    document.getElementById('addrStreet').value = '';
    document.getElementById('addrPostal').value = '';
    document.getElementById('addrDefault').checked = false;

    const provinceSelect = document.getElementById('addrProvince');
    const citySelect = document.getElementById('addrCity');
    const barangaySelect = document.getElementById('addrBarangay');
    if (provinceSelect) provinceSelect.value = '';
    if (citySelect) {
      citySelect.innerHTML = '<option value="">Select City / Municipality</option>';
      citySelect.disabled = true;
    }
    if (barangaySelect) {
      barangaySelect.innerHTML = '<option value="">Select Barangay</option>';
      barangaySelect.disabled = true;
    }
  }

  function openAddressModal() {
    document.getElementById('addrModalTitle').textContent = 'Add New Address';
    resetAddressFormFields();
    if (window.populateAddressLocationOptions) {
      window.populateAddressLocationOptions();
    }
    document.getElementById('addrModal').classList.add('active');
  }

  function editAddress(data) {
    document.getElementById('addrModalTitle').textContent = 'Edit Address';
    document.getElementById('addrAction').value = 'edit';
    document.getElementById('addrId').value = data.Address_ID;
    document.getElementById('addrLabel').value = data.Label;
    document.getElementById('addrStreet').value = data.Address_Street;
    document.getElementById('addrPostal').value = data.Address_Postal;
    document.getElementById('addrDefault').checked = (data.Is_Default == 1);

    if (window.populateAddressLocationOptions) {
      window.populateAddressLocationOptions(data.Address_Province || '', data.Address_City || '', data.Address_Barangay || '');
    } else {
      document.getElementById('addrProvince').value = data.Address_Province || '';
      document.getElementById('addrCity').value = data.Address_City || '';
      document.getElementById('addrBarangay').value = data.Address_Barangay || '';
    }

    document.getElementById('addrModal').classList.add('active');
  }

  function closeAddressModal() {
    clearAddressDraft();
    document.getElementById('addrModal').classList.remove('active');
  }

  document.addEventListener('DOMContentLoaded', function () {
    ['addrStreet', 'addrProvince', 'addrCity', 'addrBarangay', 'addrLabel', 'addrPostal', 'addrDefault'].forEach(id => {
      const el = document.getElementById(id);
      if (el) {
        el.addEventListener('input', saveAddressDraft);
        el.addEventListener('change', saveAddressDraft);
      }
    });

    document.querySelectorAll('.edit-address-btn').forEach(function (button) {
      button.addEventListener('click', function (event) {
        event.preventDefault();
        event.stopPropagation();

        const payload = this.getAttribute('data-address');
        if (!payload) return;

        try {
          const data = JSON.parse(payload);
          editAddress(data);
        } catch (error) {
          console.error('Failed to parse address payload:', error);
        }
      });
    });

    document.querySelectorAll('.addr-card').forEach(function (card) {
      card.addEventListener('click', function (event) {
        if (event.target.closest('.btn-icon') || event.target.closest('button') || event.target.closest('form')) {
          return;
        }

        if (this.dataset.isDefault === '1') {
          return;
        }

        const form = document.getElementById('set_default_form_' + this.dataset.addressId);
        if (!form) return;

        const returnTo = window.location.pathname + window.location.search;
        let returnInput = form.querySelector('input[name="return_to"]');
        if (!returnInput) {
          returnInput = document.createElement('input');
          returnInput.type = 'hidden';
          returnInput.name = 'return_to';
          form.appendChild(returnInput);
        }
        returnInput.value = returnTo;
        form.submit();
      });
    });

    const provinceSelect = document.getElementById('addrProvince');
    const citySelect = document.getElementById('addrCity');
    const barangaySelect = document.getElementById('addrBarangay');
    const postalInput = document.getElementById('addrPostal');

    if (!provinceSelect || !citySelect || !barangaySelect) return;

    let locationData = (window.phLocationsData && Array.isArray(window.phLocationsData.provinces) && window.phLocationsData.provinces.length > 0)
      ? window.phLocationsData
      : { provinces: [] };

    function sortByName(items) {
      return [...items].sort(function (a, b) {
        return String(a.name).localeCompare(String(b.name), undefined, { sensitivity: 'base' });
      });
    }

    function normalizeLocationName(value) {
      return String(value || '').trim().replace(/\s+/g, ' ').toLowerCase();
    }

    function normalizeBarangayEntry(item, fallbackPostal) {
      if (!item) return null;
      if (typeof item === 'string') {
        const name = item.trim();
        if (!name) return null;
        return { name: name, postal: fallbackPostal || '' };
      }
      if (typeof item === 'object') {
        const name = String(item.name || item.label || '').trim();
        if (!name) return null;
        return {
          name: name,
          postal: String(item.postal || fallbackPostal || '')
        };
      }
      return null;
    }

    function createOption(value, label) {
      const option = document.createElement('option');
      option.value = String(value);
      option.textContent = String(label);
      return option;
    }

    function resetSelect(select, placeholder) {
      if (!select) return;
      select.innerHTML = '';
      select.appendChild(createOption('', placeholder));
      select.disabled = true;
    }

    function populateCities(provinceName, optTargetCity, optTargetBarangay) {
      const province = (locationData.provinces || []).find(function (item) {
        return normalizeLocationName(item.name) === normalizeLocationName(provinceName);
      });

      resetSelect(citySelect, 'Select City / Municipality');
      resetSelect(barangaySelect, 'Select Barangay');
      if (postalInput) postalInput.value = '';

      if (!province) return;

      const cities = sortByName(province.cities || []);
      cities.forEach(function (city, cityIndex) {
        const option = createOption(city.name, city.name);
        option.dataset.locationCityIndex = String(cityIndex);
        citySelect.appendChild(option);
      });

      citySelect.disabled = false;
      const targetCity = optTargetCity || citySelect.dataset.selected || '';
      if (targetCity) {
        let matchedCity = cities.find(function (c) {
          return normalizeLocationName(c.name) === normalizeLocationName(targetCity);
        });
        if (matchedCity) {
          citySelect.value = matchedCity.name;
          populateBarangays(province.name, matchedCity.name, optTargetBarangay);
        } else {
          citySelect.value = targetCity;
        }
      }
    }

    function populateBarangays(provinceName, cityName, optTargetBarangay, selectedCityRecord) {
      const province = (locationData.provinces || []).find(function (item) {
        return normalizeLocationName(item.name) === normalizeLocationName(provinceName);
      });

      resetSelect(barangaySelect, 'Select Barangay');
      if (postalInput) postalInput.value = '';

      if (!province) return;

      const city = selectedCityRecord || (province.cities || []).find(function (item) {
        return normalizeLocationName(item.name) === normalizeLocationName(cityName);
      });
      if (!city) return;

      const barangays = sortByName((city.barangays || [])
        .map(function (item) {
          return normalizeBarangayEntry(item, city.postal || '');
        })
        .filter(Boolean));

      barangays.forEach(function (barangay) {
        barangaySelect.appendChild(createOption(barangay.name, barangay.name));
      });

      barangaySelect.disabled = false;
      const targetBarangay = optTargetBarangay || barangaySelect.dataset.selected || '';
      if (targetBarangay) {
        let matchedBarangay = barangays.find(function (item) {
          return normalizeLocationName(item.name) === normalizeLocationName(targetBarangay);
        });
        if (matchedBarangay) {
          barangaySelect.value = matchedBarangay.name;
          if (matchedBarangay.postal && postalInput) {
            postalInput.value = matchedBarangay.postal;
          }
        } else {
          barangaySelect.value = targetBarangay;
        }
      }
    }

    function populateProvinces(targetProvince, targetCity, targetBarangay) {
      if ((locationData.provinces || []).length > 0) {
        const currentVal = provinceSelect.value;
        provinceSelect.innerHTML = '';
        provinceSelect.appendChild(createOption('', 'Select Province'));
        const provinces = sortByName(locationData.provinces || []);
        provinces.forEach(function (province) {
          provinceSelect.appendChild(createOption(province.name, province.name));
        });
        if (currentVal) provinceSelect.value = currentVal;
      }

      provinceSelect.disabled = false;
      const prov = targetProvince || provinceSelect.dataset.selected || provinceSelect.value || '';
      if (prov) {
        let matchedProv = (locationData.provinces || []).find(function (p) {
          return normalizeLocationName(p.name) === normalizeLocationName(prov);
        });
        if (matchedProv) {
          provinceSelect.value = matchedProv.name;
          populateCities(matchedProv.name, targetCity, targetBarangay);
        } else {
          provinceSelect.value = prov;
          resetSelect(citySelect, 'Select City / Municipality');
          resetSelect(barangaySelect, 'Select Barangay');
          if (postalInput) postalInput.value = '';
        }
      } else {
        resetSelect(citySelect, 'Select City / Municipality');
        resetSelect(barangaySelect, 'Select Barangay');
        if (postalInput) postalInput.value = '';
      }
    }

    window.populateAddressLocationOptions = populateProvinces;

    provinceSelect.addEventListener('change', function () {
      const selectedProvince = provinceSelect.value;
      if (!selectedProvince) {
        resetSelect(citySelect, 'Select City / Municipality');
        resetSelect(barangaySelect, 'Select Barangay');
        if (postalInput) postalInput.value = '';
        return;
      }
      populateCities(selectedProvince);
    });

    function handleCitySelection() {
      const selectedProvince = provinceSelect.value;
      const selectedCity = citySelect.value || (citySelect.selectedOptions[0] && citySelect.selectedOptions[0].textContent);
      if (!selectedCity || !selectedProvince) {
        resetSelect(barangaySelect, 'Select Barangay');
        if (postalInput) postalInput.value = '';
        return;
      }
      const selectedOption = citySelect.options[citySelect.selectedIndex];
      const cityIndex = selectedOption ? Number(selectedOption.dataset.locationCityIndex) : NaN;
      const province = (locationData.provinces || []).find(function (item) {
        return normalizeLocationName(item.name) === normalizeLocationName(selectedProvince);
      });
      const cities = province ? sortByName(province.cities || []) : [];
      const selectedCityRecord = Number.isInteger(cityIndex) ? cities[cityIndex] : null;
      populateBarangays(selectedProvince, selectedCityRecord ? selectedCityRecord.name : selectedCity, '', selectedCityRecord);
    }

    citySelect.addEventListener('change', handleCitySelection);
    citySelect.addEventListener('input', handleCitySelection);

    barangaySelect.addEventListener('change', function () {
      const selectedProvince = provinceSelect.value;
      const selectedCity = citySelect.value;
      const selectedBarangay = barangaySelect.value;
      if (!selectedBarangay || !selectedProvince || !selectedCity) {
        if (postalInput) postalInput.value = '';
        return;
      }

      const province = (locationData.provinces || []).find(function (item) {
        return normalizeLocationName(item.name) === normalizeLocationName(selectedProvince);
      });
      const city = (province && province.cities || []).find(function (item) {
        return normalizeLocationName(item.name) === normalizeLocationName(selectedCity);
      });
      const barangays = city ? (city.barangays || []).map(function (item) {
        return normalizeBarangayEntry(item, city.postal || '');
      }).filter(Boolean) : [];
      const barangay = barangays.find(function (item) {
        return normalizeLocationName(item.name) === normalizeLocationName(selectedBarangay);
      });
      if (postalInput) {
        postalInput.value = barangay && barangay.postal ? barangay.postal : (city && city.postal ? city.postal : '');
      }
    });

    // Populate immediately with inline data
    populateProvinces();
    restoreAddressDraft();

    // Fallback fetch if inline data has no usable Barangay lists
    const hasBarangayData = (locationData.provinces || []).some(function (province) {
      return (province.cities || []).some(function (city) {
        return Array.isArray(city.barangays) && city.barangays.length > 0;
      });
    });

    if (!hasBarangayData) {
      fetch('data/ph_locations.json')
        .then(function (response) {
          if (!response.ok) throw new Error('Unable to load Philippine location data.');
          return response.json();
        })
        .then(function (data) {
          locationData = data || { provinces: [] };
          populateProvinces();
          restoreAddressDraft();
        })
        .catch(function () {
          provinceSelect.disabled = false;
        });
    }
  });
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>