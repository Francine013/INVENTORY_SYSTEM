<?php
require_once __DIR__ . '/config.php';

// ── Mailer setup ──────────────────────────────────────────────────────────────
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/../lib/PHPMailer/Exception.php';
require_once __DIR__ . '/../lib/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/../lib/PHPMailer/SMTP.php';
require_once __DIR__ . '/../includes/config_mail.php';

function sendResetOTP($recipientEmail, $recipientName, $code)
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
        $mail->Subject = 'Password Reset – Kicks on the South';
        $mail->Body = "
            <div style='font-family:Arial,sans-serif;max-width:520px;margin:auto;background:#111;color:#fff;border-radius:12px;overflow:hidden;'>
              <div style='background:#B00020;padding:24px;text-align:center;'>
                <h2 style='margin:0;font-size:1.6rem;letter-spacing:2px;'>KICKS ON THE SOUTH</h2>
              </div>
              <div style='padding:30px;'>
                <p style='font-size:1rem;'>Hey <strong>$recipientName</strong>,</p>
                <p>We received a request to reset your password. Use the code below to proceed:</p>
                <div style='background:#222;border:1px solid #B00020;border-radius:10px;padding:20px;text-align:center;font-size:2rem;font-weight:800;letter-spacing:12px;color:#fff;margin:24px 0;'>
                  $code
                </div>
                <p style='color:#aaa;font-size:0.85rem;'>This code expires in 10 minutes. If you didn't request a password reset, you can safely ignore this email.</p>
              </div>
              <div style='text-align:center;padding:16px;color:#555;font-size:0.8rem;'>
                &copy; " . date('Y') . " Kicks on the South. All rights reserved.
              </div>
            </div>
        ";
        $mail->AltBody = "Your password reset code is: $code";
        return $mail->send();
    } catch (Exception $e) {
        return false;
    }
}

// ── Step logic ─────────────────────────────────────────────────────────────────
$step = $_SESSION['forgot_step'] ?? 'identify';
$errors = [];
$info = '';

// STEP 1: Identify the account (Email only)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'identify') {
    $email = trim($_POST['email'] ?? '');

    if (!$email) {
        $errors[] = 'Please enter your email address.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid email address.';
    }

    if (empty($errors)) {
        $stmt = $conn->prepare("SELECT Customer_ID, First_Name, Full_Name, Username, Email FROM customer WHERE Email = ? LIMIT 1");
        $stmt->execute([$email]);
        $customer = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$customer) {
            $errors[] = 'No account found with that email address.';
        } else {
            $otp = strval(random_int(100000, 999999));
            $displayName = $customer['First_Name'] ?: ($customer['Full_Name'] ?: $customer['Username']);

            $_SESSION['forgot_pending'] = [
                'customer_id' => $customer['Customer_ID'],
                'username' => $customer['Username'],
                'email' => $customer['Email'],
                'name' => $displayName,
                'otp' => $otp,
                'otp_time' => time(),
            ];
            $_SESSION['forgot_step'] = 'verify';

            $sent = sendResetOTP($customer['Email'], $displayName, $otp);
            if (!$sent) {
                $errors[] = 'Could not send the verification email. Please try again later.';
                $_SESSION['forgot_step'] = 'identify';
                unset($_SESSION['forgot_pending']);
            }
        }
    }
    $step = $_SESSION['forgot_step'] ?? 'identify';
}

// STEP 2: Verify OTP
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'verify') {
    $entered = trim($_POST['otp_code'] ?? '');
    $pending = $_SESSION['forgot_pending'] ?? null;

    if (!$pending) {
        $errors[] = 'Session expired. Please start again.';
        $_SESSION['forgot_step'] = 'identify';
    } else {
        $expired = (time() - $pending['otp_time']) > 600; // 10 min
        if ($expired) {
            $errors[] = 'Verification code expired. Please start over.';
            unset($_SESSION['forgot_pending'], $_SESSION['forgot_step']);
        } elseif ($entered !== $pending['otp']) {
            $errors[] = 'Incorrect verification code. Please try again.';
        } else {
            $_SESSION['forgot_step'] = 'reset';
        }
    }
    $step = $_SESSION['forgot_step'] ?? 'identify';
}

// Resend OTP
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'resend') {
    $pending = $_SESSION['forgot_pending'] ?? null;
    if ($pending) {
        $otp = strval(random_int(100000, 999999));
        $_SESSION['forgot_pending']['otp'] = $otp;
        $_SESSION['forgot_pending']['otp_time'] = time();
        sendResetOTP($pending['email'], $pending['name'], $otp);
        $step = 'verify';
        $info = 'A new code has been sent to your email.';
    }
}

// STEP 3: Reset Password
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reset') {
    $pending = $_SESSION['forgot_pending'] ?? null;
    $password = $_POST['password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';

    if (!$pending) {
        $errors[] = 'Session expired. Please start again.';
        unset($_SESSION['forgot_step']);
    } else {
        if (strlen($password) < 8)
            $errors[] = 'Password must be at least 8 characters.';
        if (!preg_match('/[0-9]/', $password))
            $errors[] = 'Password must contain at least one number.';
        if (!preg_match('/[^a-zA-Z0-9]/', $password))
            $errors[] = 'Password must contain at least one special character (e.g. @, #, !, %).';
        if ($password !== $confirm)
            $errors[] = 'Passwords do not match.';

        if (empty($errors)) {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $upd = $conn->prepare("UPDATE customer SET Password_Hash = ? WHERE Customer_ID = ?");
            $upd->execute([$hash, $pending['customer_id']]);

            // Send a notification to the customer
            $notif = $conn->prepare("INSERT INTO notifications (User_ID, Target_Role, Type, Message, Link) VALUES (?, 'CUSTOMER', 'ACCOUNT_UPDATE', ?, 'profile.php')");
            $notif->execute([$pending['customer_id'], 'Your password was changed successfully on ' . date('M d, Y \a\t h:i A') . '. If you did not make this change, please contact support immediately.']);

            unset($_SESSION['forgot_pending'], $_SESSION['forgot_step']);
            $_SESSION['store_msg'] = 'Your password has been reset successfully. Please sign in with your new password.';
            $_SESSION['store_msg_type'] = 'success';
            header('Location: login.php');
            exit;
        }
    }
    $step = $_SESSION['forgot_step'] ?? 'identify';
}

// Cancel / Start Over
if (isset($_GET['restart'])) {
    unset($_SESSION['forgot_pending'], $_SESSION['forgot_step']);
    header('Location: forgot.php');
    exit;
}

require_once __DIR__ . '/includes/header.php';
?>

<div class="auth-page-wrapper">
    <div class="auth-card" style="max-width:480px;">

        <?php if ($step === 'reset'): ?>
            <!-- STEP 3: New Password -->
            <div style="text-align:center; margin-bottom:24px;">
                <div
                    style="width:64px;height:64px;background:rgba(176,0,32,0.1);border:2px solid var(--accent-primary);border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 16px;">
                    <i class="fas fa-lock-open" style="font-size:1.5rem;color:var(--accent-primary);"></i>
                </div>
                <h2 style="margin:0 0 8px;">Set New Password</h2>
                <p class="auth-subtitle">Create a new password for your account
                    <strong><?= htmlspecialchars($_SESSION['forgot_pending']['username'] ?? '') ?></strong>.
                </p>
            </div>

            <?php foreach ($errors as $err): ?>
                <div class="flash error"><?= htmlspecialchars($err) ?></div>
            <?php endforeach; ?>

            <form method="POST">
                <input type="hidden" name="action" value="reset">
                <div class="form-group">
                    <label>New Password <span style="color:var(--accent-primary)">*</span></label>
                    <div class="pw-input-wrap">
                        <input type="password" name="password" id="password" placeholder="At least 8 characters" required
                            oninput="checkPasswordStrength(this.value)">
                        <button type="button" class="pw-toggle" onclick="togglePw('password', this)" tabindex="-1"
                            title="Show password">
                            <i class="far fa-eye"></i>
                        </button>
                    </div>
                    <div id="pw-checklist" style="margin-top:10px;display:none;font-size:0.82rem;line-height:1.8;">
                        <div id="pw-len" class="pw-rule">✗ At least 8 characters</div>
                        <div id="pw-num" class="pw-rule">✗ At least 1 number (0–9)</div>
                        <div id="pw-spc" class="pw-rule">✗ At least 1 special character (@, #, !, % …)</div>
                    </div>
                </div>

                <div class="form-group">
                    <label>Confirm New Password <span style="color:var(--accent-primary)">*</span></label>
                    <div class="pw-input-wrap">
                        <input type="password" name="confirm_password" id="confirm_password"
                            placeholder="Re-enter your password" required oninput="checkConfirm()">
                        <button type="button" class="pw-toggle" onclick="togglePw('confirm_password', this)" tabindex="-1"
                            title="Show password">
                            <i class="far fa-eye"></i>
                        </button>
                    </div>
                    <div id="pw-match" style="margin-top:6px;font-size:0.82rem;display:none;"></div>
                </div>

                <style>
                    .pw-rule {
                        color: #e05;
                        transition: color .2s;
                    }

                    .pw-rule.ok {
                        color: #2ecc71;
                    }

                    .pw-input-wrap {
                        position: relative;
                    }

                    .pw-input-wrap input {
                        padding-right: 44px;
                    }

                    .pw-toggle {
                        position: absolute;
                        right: 10px;
                        top: 50%;
                        transform: translateY(-50%);
                        background: none;
                        border: none;
                        color: var(--text-muted);
                        cursor: pointer;
                        font-size: 1rem;
                        padding: 4px;
                        line-height: 1;
                        transition: color 0.2s;
                    }

                    .pw-toggle:hover {
                        color: var(--accent-primary);
                    }
                </style>
                <script>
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
                        if (!cf) {
                            el.style.display = 'none';
                            return;
                        }
                        el.style.display = 'block';
                        if (pw === cf) {
                            el.style.color = '#2ecc71';
                            el.textContent = '✓ Passwords match';
                        } else {
                            el.style.color = '#e05';
                            el.textContent = '✗ Passwords do not match';
                        }
                    }

                    function togglePw(id, btn) {
                        var input = document.getElementById(id);
                        var icon = btn.querySelector('i');
                        if (input.type === 'password') {
                            input.type = 'text';
                            icon.className = 'far fa-eye-slash';
                            btn.title = 'Hide password';
                        } else {
                            input.type = 'password';
                            icon.className = 'far fa-eye';
                            btn.title = 'Show password';
                        }
                    }
                </script>

                <div class="auth-actions">
                    <button class="btn" type="submit"><i class="fas fa-save"></i> Reset Password</button>
                </div>
            </form>

            <div style="text-align:center; margin-top:16px;">
                <a href="forgot.php?restart=1"
                    style="color:var(--text-muted);font-size:0.85rem;text-decoration:underline;">Cancel &amp; Start Over</a>
            </div>

        <?php elseif ($step === 'verify'): ?>
            <!-- STEP 2: OTP Verification -->
            <div style="text-align:center; margin-bottom:24px;">
                <div
                    style="width:64px;height:64px;background:rgba(176,0,32,0.1);border:2px solid var(--accent-primary);border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 16px;">
                    <i class="fas fa-envelope-open-text" style="font-size:1.5rem;color:var(--accent-primary);"></i>
                </div>
                <h2 style="margin:0 0 8px;">Check Your Email</h2>
                <p class="auth-subtitle" style="margin-bottom:16px;">We sent a 6-digit code to
                    <strong><?= htmlspecialchars($_SESSION['forgot_pending']['email'] ?? '') ?></strong>. Enter it below to
                    verify
                    your identity.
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
                        style="text-align:center;font-size:1.8rem;letter-spacing:12px;font-weight:700;"
                        autocomplete="one-time-code" autofocus required>
                </div>
                <div class="auth-actions">
                    <button class="btn" type="submit"><i class="fas fa-check-circle"></i> Verify Code</button>
                </div>
            </form>

            <form method="POST" style="margin-top:16px;text-align:center;">
                <input type="hidden" name="action" value="resend">
                <button type="submit"
                    style="background:none;border:none;color:var(--text-secondary);cursor:pointer;font-size:0.9rem;text-decoration:underline;">
                    Didn't receive a code? Resend
                </button>
            </form>

            <div style="text-align:center; margin-top:12px;">
                <a href="forgot.php?restart=1"
                    style="color:var(--text-muted);font-size:0.85rem;text-decoration:underline;">Cancel &amp; Start Over</a>
            </div>

        <?php else: ?>
            <!-- STEP 1: Identify Account -->
            <div style="text-align:center; margin-bottom:24px;">
                <div
                    style="width:64px;height:64px;background:rgba(176,0,32,0.1);border:2px solid var(--accent-primary);border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 16px;">
                    <i class="fas fa-key" style="font-size:1.5rem;color:var(--accent-primary);"></i>
                </div>
                <h2 style="margin:0 0 8px;">Forgot Password</h2>
                <p class="auth-subtitle">Enter the email address linked to your account. We'll send a verification
                    code to reset your password.</p>
            </div>

            <?php foreach ($errors as $err): ?>
                <div class="flash error"><?= htmlspecialchars($err) ?></div>
            <?php endforeach; ?>

            <form method="POST">
                <input type="hidden" name="action" value="identify">
                <div class="form-group">
                    <label>Email Address <span style="color:var(--accent-primary)">*</span></label>
                    <input name="email" type="email" placeholder="Enter your email address"
                        value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" required autofocus>
                </div>

                <div class="auth-actions">
                    <button class="btn" type="submit"><i class="fas fa-paper-plane"></i> Send Verification Code</button>
                </div>
            </form>

            <div class="auth-divider">or</div>

            <div class="auth-bottom-link">
                Remember your password? <a href="login.php">Sign In</a>
            </div>
        <?php endif; ?>

    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>