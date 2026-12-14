<?php
require_once __DIR__ . '/config.php';

$returnTo = $_GET['return_to'] ?? $_POST['return_to'] ?? $_SESSION['return_to'] ?? '';
if (!empty($returnTo)) {
  // Ensure returnTo is a valid local URL
  if (preg_match('#^https?://#i', $returnTo) || strpos($returnTo, '//') === 0 || strpos($returnTo, "\n") !== false || strpos($returnTo, "\r") !== false) {
    $returnTo = '';
  }
}
if (!empty($returnTo)) {
  $_SESSION['return_to'] = $returnTo;
}

store_no_cache_headers();

// If the user is already signed in, never show the Sign In page again.
// Replace the history entry so the browser Back button cannot return here.
if (store_is_logged_in()) {
  store_replace_redirect($returnTo ?: 'index.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $username = trim($_POST['username'] ?? '');
  $password = $_POST['password'] ?? '';
  $return = $_POST['return_to'] ?? $_SESSION['return_to'] ?? 'index.php';

  $c = null;

  $stmt = $conn->prepare("SELECT * FROM customer WHERE Username = ? OR Email = ? LIMIT 1");
  $stmt->execute([$username, $username]);
  $c = $stmt->fetch(PDO::FETCH_ASSOC);

  if ($c && !empty($c['Password_Hash']) && password_verify($password, $c['Password_Hash'])) {
    $storeId = $c['Customer_ID'] ?? null;
    $fullName = $c['Full_Name'] ?? trim(($c['First_Name'] ?? '') . ' ' . ($c['Last_Name'] ?? ''));
    $email = $c['Email'] ?? '';

    if (empty($fullName) && isset($c['First_Name'])) {
      $fullName = trim(($c['First_Name'] ?? '') . ' ' . ($c['Last_Name'] ?? ''));
    }

    session_regenerate_id(true);

    $_SESSION['customer_id'] = $storeId;
    $_SESSION['customer_name'] = $fullName;
    $_SESSION['customer_email'] = $email;
    if ($storeId) {
      store_load_customer_cart($conn, (int) $storeId);
    }
    $_SESSION['store_msg'] = 'Welcome, ' . $fullName . '!';
    $_SESSION['store_msg_type'] = 'success';
    store_replace_redirect($return);
  } else {
    $error = 'Invalid username or password.';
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
    padding: 20px;
  }

  .auth-card::before,
  .auth-card::after {
    display: none !important;
    content: none !important;
  }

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
    max-width: 410px;
    padding: 1.3rem 2rem;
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

  .form-group {
    margin-bottom: 1.25rem;
    text-align: left;
  }

  .form-group label {
    display: block;
    color: var(--text-secondary);
    font-size: 0.875rem;
    font-weight: 500;
    margin-bottom: 0.5rem;
  }

  .form-group input {
    width: 100%;
    padding: 0.75rem 1.25rem;
    background: transparent !important;
    backdrop-filter: blur(8px);
    -webkit-backdrop-filter: blur(8px);
    border: 1px solid var(--text-secondary) !important;
    border-radius: 20px !important;
    color: var(--text-primary);
    font-size: 0.95rem;
    outline: none;
    transition: all 0.2s ease;
    box-sizing: border-box;
  }

  .form-group input::placeholder {
    color: var(--text-muted);
  }

  .form-group input:focus {
    border-color: var(--accent-primary);
    box-shadow: 0 0 0 2px rgba(176, 0, 32, 0.25);
  }

  .auth-actions {
    margin-top: 1.5rem;
  }

  .btn {
    width: 60% !important;
    border-radius: 20px !important;
    margin: 0 auto !important;
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 5px;
    padding: 9px 14px;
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

  /* FIX: removed opacity:0 so card is visible immediately */
  .auth-card {
    animation: slideUpFade 0.8s ease-out forwards;
  }
</style>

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
</script>

<div class="auth-page-wrapper">
  <div class="bg-watermark">

  </div>

  <div class="auth-card">
    <h2> Welcome back!</h2>
    <p class="auth-subtitle">Sign in to your account to track orders, manage your profile, and access exclusive deals.
    </p>

    <?php if (!empty($error)): ?>
      <div class="flash error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <form method="POST">
      <input type="hidden" name="return_to"
        value="<?= htmlspecialchars($returnTo ?: ($_GET['return_to'] ?? 'index.php')) ?>">
      <div class="form-group">
        <label>Username or Email</label>
        <input name="username" placeholder="Enter your username or email" required autofocus>
      </div>
      <div class="form-group">
        <label>Password</label>
        <div style="position: relative;">
          <input type="password" name="password" id="store_login_password" placeholder="Enter your password" required
            style="padding-right: 45px;">
          <span class="password-toggle" onclick="toggleStorePassword('store_login_password', 'store_login_eye')"
            style="position: absolute; right: 16px; top: 50%; transform: translateY(-50%); cursor: pointer; color: rgba(255, 255, 255, 0.6); display: flex; align-items: center; justify-content: center; z-index: 10;">
            <svg id="store_login_eye" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24"
              fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
              <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
              <circle cx="12" cy="12" r="3"></circle>
            </svg>
          </span>
        </div>
      </div>

      <div class="auth-actions">
        <button class="btn" type="submit"><i class="fas fa-sign-in-alt"></i> Sign In</button>
      </div>
    </form>

    <div class="auth-divider">or</div>

    <?php $signupUrl = 'signup.php' . (!empty($returnTo) ? '?return_to=' . urlencode($returnTo) : ''); ?>
    <div class="auth-bottom-link">
      Don't have an account? <a href="<?= htmlspecialchars($signupUrl) ?>">Create Account</a>
    </div>
    <div class="auth-bottom-link" style="margin-top:8px;">
      <a href="forgot.php" style="color:var(--text-muted);font-weight:400;">Forgot password?</a>
    </div>
  </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>