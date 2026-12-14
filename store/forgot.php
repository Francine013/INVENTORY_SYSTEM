<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/../includes/mailer_config.php';

// Never let the browser cache this page: the Back/Refresh buttons must not
// restore a stale forgot-password/OTP/reset form or a stale signed-in copy.
store_no_cache_headers();

// ── Step logic ─────────────────────────────────────────────────────────────────
$step = $_GET['step'] ?? 'form';
if (!in_array($step, ['verify', 'reset'], true)) {
    $step = 'identify';
}
$errors = [];
$info = $_SESSION['forgot_info'] ?? '';
unset($_SESSION['forgot_info']);

// A plain visit to forgot.php (no ?step=verify) always starts at the Identify
// screen. This lets the browser Back button from the OTP verification screen
// return to the Identify form so the user can change the email address, instead
// of forcing the verification step again. Pending flows are only resumed at an
// explicit ?step= URL. Stale/expired/consumed pendings are dropped.
if ($step === 'identify' && !empty($_SESSION['forgot_pending'])) {
    $current = store_otp_latest($conn, 'forgot', $_SESSION['forgot_pending']['email']);
    $pendingId = (int) ($_SESSION['forgot_pending']['otp_id'] ?? 0);
    $stillValid = $current
        && (int) $current['id'] === $pendingId
        && (int) $current['used'] === 0
        && ($current['expires_at'] === null || strtotime($current['expires_at']) >= time());
    if (!$stillValid) {
        unset($_SESSION['forgot_pending'], $_SESSION['forgot_step']);
    }
}
if (($step === 'verify' || $step === 'reset') && empty($_SESSION['forgot_pending'])) {
    $step = 'identify';
}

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
            // Issue a server-side OTP (enforces the 5-min cooldown and 3-per-24h cap).
            $issued = store_otp_issue($conn, 'forgot', $customer['Email']);
            if (!$issued['ok']) {
                if (!empty($issued['limit'])) {
                    $errors[] = $issued['error'];
                } elseif (!empty($issued['cooldown'])) {
                    $errors[] = 'Please wait ' . store_format_cooldown($issued['cooldown']) . ' before requesting another code.';
                } else {
                    $errors[] = $issued['error'];
                }
            } else {
                $displayName = $customer['First_Name'] ?: ($customer['Full_Name'] ?: $customer['Username']);

                $_SESSION['forgot_pending'] = [
                    'customer_id' => $customer['Customer_ID'],
                    'username' => $customer['Username'],
                    'email' => $customer['Email'],
                    'name' => $displayName,
                    'otp_id' => $issued['otp_id'],
                ];
                $_SESSION['forgot_step'] = 'verify';

                $sent = sendResetCode($customer['Email'], $displayName, $issued['otp']);
                if ($sent) {
                    header('Location: forgot.php?step=verify');
                    exit;
                }
                // Email failed: drop the code so it doesn't eat the cooldown or
                // count toward the 24h request cap.
                store_otp_purge($conn, $issued['otp_id']);
                $errors[] = 'Could not send the verification email. Please try again later.';
                $_SESSION['forgot_step'] = 'identify';
                unset($_SESSION['forgot_pending']);
            }
        }
    }
}

// STEP 2: Verify OTP
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'verify') {
    $entered = trim($_POST['otp_code'] ?? '');
    $pending = $_SESSION['forgot_pending'] ?? null;

    if (!$pending) {
        $errors[] = 'Session expired. Please start again.';
        $step = 'identify';
    } else {
        // Password reset is unlocked only after the server verifies the code
        // against the database (correct email, correct value, unexpired, unused).
        $res = store_otp_verify($conn, 'forgot', $pending['email'], (int) ($pending['otp_id'] ?? 0), $entered, true);
        if (!$res['ok']) {
            $errors[] = $res['error'];
            $step = 'verify';
        } else {
            $_SESSION['forgot_step'] = 'reset';
            header('Location: forgot.php?step=reset');
            exit;
        }
    }
}

// Resend OTP
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'resend') {
    $pending = $_SESSION['forgot_pending'] ?? null;
    if (!$pending) {
        $step = 'identify';
    } else {
        $issued = store_otp_issue($conn, 'forgot', $pending['email']);
        if (!$issued['ok']) {
            if (!empty($issued['limit'])) {
                $errors[] = $issued['error'];
            } elseif (!empty($issued['cooldown'])) {
                $errors[] = 'Please wait ' . store_format_cooldown($issued['cooldown']) . ' before requesting another code.';
            } else {
                $errors[] = $issued['error'];
            }
        } else {
            $sent = sendResetCode($pending['email'], $pending['name'], $issued['otp']);
            if ($sent) {
                $_SESSION['forgot_pending']['otp_id'] = $issued['otp_id'];
                $_SESSION['forgot_info'] = 'A new code has been sent to your email.';
                header('Location: forgot.php?step=verify');
                exit;
            }
            store_otp_purge($conn, $issued['otp_id']);
            $errors[] = 'Could not send the verification email. Please try again.';
        }
    }
}

// STEP 3: Reset Password
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reset') {
    $pending = $_SESSION['forgot_pending'] ?? null;
    $password = $_POST['password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';

    if (!$pending) {
        $errors[] = 'Session expired. Please start again.';
        $step = 'identify';
    } else {
        // The password may only be changed when this exact flow has a
        // server-side confirmed OTP (verified, still the latest, unused, unexpired).
        $otpVerified = store_otp_require_verified($conn, 'forgot', $pending['email'], (int) ($pending['otp_id'] ?? 0));
        if (!$otpVerified) {
            $errors[] = 'Session expired. Please verify your code again.';
            $step = 'verify';
        }
        if (strlen($password) < 8)
            $errors[] = 'Password must be at least 8 characters.';
        if (!preg_match('/[0-9]/', $password))
            $errors[] = 'Password must contain at least one number.';
        if (!preg_match('/[@!_\-\&%*#$=?]/', $password))
            $errors[] = 'Password must contain at least one special character (@ ! _ - & % * # $ = ?).';
        if (preg_match('/[^a-zA-Z0-9@!_\-\&%*#$=?]/', $password))
            $errors[] = 'Password contains a symbol that is not allowed. Allowed special characters: @ ! _ - & % * # $ = ?';
        if ($password !== $confirm)
            $errors[] = 'Passwords do not match.';
        // The new password must differ from the current one (checked
        // server-side against the stored hash).
        if (empty($errors) && $password !== '') {
            try {
                $hashStmt = $conn->prepare("SELECT Password_Hash FROM customer WHERE Customer_ID = ? LIMIT 1");
                $hashStmt->execute([$pending['customer_id']]);
                $currentHash = $hashStmt->fetchColumn();
                if (!empty($currentHash) && password_verify($password, (string) $currentHash)) {
                    $errors[] = 'New password must be different from your current password.';
                }
            } catch (Exception $e) {
                // Fail open: keep the existing reset behavior if the hash
                // cannot be read; other validations still apply.
            }
        }

        if (empty($errors) && $otpVerified) {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            $upd = $conn->prepare("UPDATE customer SET Password_Hash = ? WHERE Customer_ID = ?");
            $upd->execute([$hash, $pending['customer_id']]);
            try {
                $conn->prepare("INSERT INTO system_audit_logs (User_ID, Action, Description) VALUES (?, 'FORGOT_PASSWORD', 'Customer reset password via forgot password flow.')")->execute([$pending['customer_id']]);
            } catch (Exception $e) {
            }
            // Single-use: the verified code can never be replayed to reset the
            // password again (also blocks a stale Back-button re-submit).
            store_otp_consume($conn, (int) ($pending['otp_id'] ?? 0));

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
}

// Hide the New Password form unless this flow actually passed OTP verification;
// a forced/direct visit to ?step=reset without a verified code goes to Verify.
if ($step === 'reset' && !empty($_SESSION['forgot_pending'])) {
    if (!store_otp_require_verified($conn, 'forgot', $_SESSION['forgot_pending']['email'], (int) ($_SESSION['forgot_pending']['otp_id'] ?? 0))) {
        $step = 'verify';
    }
}

if ($step !== 'identify' && empty($_SESSION['forgot_pending'])) {
    $step = 'identify';
}

// Cancel / Start Over
if (isset($_GET['restart'])) {
    unset($_SESSION['forgot_pending'], $_SESSION['forgot_step']);
    header('Location: forgot.php');
    exit;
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
        -webkit-backdrop-filter: blur(8px)#080304;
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
        padding: 6px 14px;
        font-weight: 700;
        font-size: 0.82rem;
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

    #otpVerifyBtn:disabled,
    #forgotSendBtn:disabled {
        opacity: 0.5;
        cursor: not-allowed;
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
        animation: slideUpFade 0.8s ease-out forwards;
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

                <form method="POST" id="resetPasswordForm">
                    <input type="hidden" name="action" value="reset">
                    <div class="form-group">
                        <label>New Password <span style="color:var(--accent-primary)">*</span></label>
                        <div class="pw-input-wrap">
                            <input type="password" name="password" id="password" placeholder="At least 8 characters"
                                required oninput="handleResetPasswordInput(this)">
                            <button type="button" class="pw-toggle" onclick="togglePw('password', this)" tabindex="-1"
                                title="Show password">
                                <i class="far fa-eye"></i>
                            </button>
                        </div>
                        <div id="pw-checklist" style="margin-top:10px;display:none;font-size:0.82rem;line-height:1.8;">
                            <div id="pw-len" class="pw-rule">✗ At least 8 characters</div>
                            <div id="pw-num" class="pw-rule">✗ At least 1 number (0–9)</div>
                            <div id="pw-spc" class="pw-rule">✗ At least 1 special character (@ ! _ - & % * # $ = ?)</div>
                            <div id="pw-chr" class="pw-rule">✗ Only letters, numbers, and @ ! _ - & % * # $ = ? allowed</div>
                        </div>
                        <div id="reset-pw-invalid" style="margin-top:6px;font-size:0.82rem;display:none;"></div>
                        <div id="pw-reuse" style="margin-top:6px;font-size:0.82rem;display:none;"></div>
                    </div>

                    <div class="form-group">
                        <label>Confirm New Password <span style="color:var(--accent-primary)">*</span></label>
                        <div class="pw-input-wrap">
                            <input type="password" name="confirm_password" id="confirm_password"
                                placeholder="Re-enter your password" required oninput="checkConfirm()">
                            <button type="button" class="pw-toggle" onclick="togglePw('confirm_password', this)"
                                tabindex="-1" title="Show password">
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
                            set('pw-spc', /[@!_\-\&%*#$=?]/.test(val));
                            set('pw-chr', !/[^a-zA-Z0-9@!_\-\&%*#$=?]/.test(val));
                            checkConfirm();
                        }

                        let resetPwFlash = null;

                        function handleResetPasswordInput(el) {
                            var msg = document.getElementById('reset-pw-invalid');
                            var cleaned = el.value.replace(/[^a-zA-Z0-9@!_\-\&%*#$=?]/g, '');
                            if (cleaned !== el.value) {
                                el.value = cleaned;
                                msg.style.display = 'block';
                                msg.style.color = '#e05';
                                msg.textContent = '✗ Removed a symbol. Only these special characters are allowed: @ ! _ - & % * # $ = ?';
                                if (resetPwFlash) clearTimeout(resetPwFlash);
                                resetPwFlash = setTimeout(function () { msg.style.display = 'none'; }, 2500);
                            }
                            checkPasswordStrength(el.value);
                            scheduleReuseCheck();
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
                                updateResetSubmitState();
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
                            updateResetSubmitState();
                        }

                        // Live "different from current password" state (server-verified).
                        var pwReuseInvalid = false;
                        var pwReusePending = false;
                        var reuseTimer = null;
                        var reuseSeq = 0;

                        function updateResetSubmitState() {
                            var btn = document.getElementById('resetSubmitBtn');
                            if (!btn) return;
                            var pwEl = document.getElementById('password');
                            var cfEl = document.getElementById('confirm_password');
                            var pw = pwEl ? pwEl.value : '';
                            var cf = cfEl ? cfEl.value : '';
                            var ok = pw.length >= 8
                                && /[0-9]/.test(pw)
                                && /[@!_\-\&%*#$=?]/.test(pw)
                                && !/[^a-zA-Z0-9@!_\-\&%*#$=?]/.test(pw)
                                && !pwReuseInvalid && !pwReusePending
                                && cf.length > 0 && pw === cf;
                            btn.disabled = !ok;
                            btn.style.opacity = ok ? '1' : '0.5';
                            btn.style.cursor = ok ? 'pointer' : 'not-allowed';
                        }

                        function scheduleReuseCheck() {
                            var pwEl = document.getElementById('password');
                            var msg = document.getElementById('pw-reuse');
                            var pw = pwEl ? pwEl.value : '';
                            if (reuseTimer) clearTimeout(reuseTimer);
                            if (!pw) {
                                pwReuseInvalid = false;
                                pwReusePending = false;
                                if (msg) msg.style.display = 'none';
                                updateResetSubmitState();
                                return;
                            }
                            pwReusePending = true;
                            updateResetSubmitState();
                            var mySeq = ++reuseSeq;
                            reuseTimer = setTimeout(function () {
                                var fd = new FormData();
                                fd.append('password', pw);
                                fetch('check_password_reuse.php', { method: 'POST', body: fd })
                                    .then(function (r) { return r.json().catch(function () { return {}; }); })
                                    .then(function (d) {
                                        if (mySeq !== reuseSeq) return;
                                        pwReusePending = false;
                                        pwReuseInvalid = !!(d && d.same);
                                        if (msg) {
                                            if (pwReuseInvalid) {
                                                msg.style.display = 'block';
                                                msg.style.color = '#e05';
                                                msg.textContent = '✗ New password must be different from your current password.';
                                            } else {
                                                msg.style.display = 'none';
                                            }
                                        }
                                        updateResetSubmitState();
                                    })
                                    .catch(function () {
                                        if (mySeq !== reuseSeq) return;
                                        // Fail open on the live check only: the
                                        // server-side reset validation still applies.
                                        pwReusePending = false;
                                        updateResetSubmitState();
                                    });
                            }, 350);
                        }

                        (function initResetSubmitGate() {
                            var form = document.getElementById('resetPasswordForm');
                            updateResetSubmitState();
                            if (!form) return;
                            form.addEventListener('submit', function (event) {
                                var btn = document.getElementById('resetSubmitBtn');
                                if (btn && btn.disabled) {
                                    event.preventDefault();
                                }
                            });
                        })();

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
                        <button class="btn" type="submit" id="resetSubmitBtn"><i class="fas fa-save"></i> Reset Password</button>
                    </div>
                </form>

                <div style="text-align:center; margin-top:16px;">
                    <a href="forgot.php?restart=1"
                        style="color:var(--text-muted);font-size:0.85rem;text-decoration:underline;">Cancel &amp; Start
                        Over</a>
                </div>

            <?php elseif ($step === 'verify'): ?>
                <!-- STEP 2: OTP Verification -->
                <div style="text-align:center; margin-bottom:24px;">
                    <div
                        style="width:64px;height:64px;background:rgba(176,0,32,0.1);border:2px solid var(--accent-primary);border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 16px;">
                        <i class="fas fa-envelope-open-text" style="font-size:1.5rem;color:var(--accent-primary);"></i>
                    </div>
                    <h2 style="margin:0 0 8px;">Check Your Email</h2>
                    <p class="auth-subtitle" style="margin-bottom:12px;">We sent a 6-digit code to
                        <strong><?= htmlspecialchars($_SESSION['forgot_pending']['email'] ?? '') ?></strong>. Enter it below
                        to verify your identity.
                    </p>
                    <div
                        style="margin:14px 0 18px; padding:12px 14px; background:rgba(245,158,11,0.12); border:1px solid rgba(245,158,11,0.35); border-radius:12px; color:#f59e0b; font-size:0.83rem; text-align:center; line-height:1.4;">
                        <i class="fas fa-exclamation-triangle" style="margin-right:6px; font-size:0.95rem;"></i>
                        <strong>Can't find the email?</strong> Please check your <strong>Spam / Junk</strong> or Promotions
                        folder.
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
                    <div class="form-group">
                        <label>Verification Code</label>
                        <input name="otp_code" class="otp-input" type="text" placeholder="Enter 6-digit code" maxlength="6"
                            autocomplete="one-time-code" autofocus required>
                    </div>
                    <div class="auth-actions">
                        <button class="btn" type="submit" id="otpVerifyBtn"><i class="fas fa-check-circle"></i> Verify Code</button>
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
                    <button type="submit" id="otpResendBtn"
                        style="background:none;border:none;color:var(--text-secondary);cursor:pointer;font-size:0.9rem;text-decoration:underline;">
                        Didn't receive a code? Resend
                    </button>
                    <div id="otpCountdown" style="margin-top:6px;font-size:0.85rem;color:var(--text-muted, #888);"></div>
                </form>
                <script>
                    (function () {
                        var seconds = <?= (int) store_otp_cooldown_left($conn, 'forgot', strtolower($_SESSION['forgot_pending']['email'] ?? '')) ?>;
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

                <div style="text-align:center; margin-top:12px;">
                    <a href="forgot.php?restart=1"
                        style="color:var(--text-muted);font-size:0.85rem;text-decoration:underline;">Cancel &amp; Start
                        Over</a>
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

                <form method="POST" id="forgotIdentifyForm">
                    <input type="hidden" name="action" value="identify">
                    <div class="form-group">
                        <label>Email Address <span style="color:var(--accent-primary)">*</span></label>
                        <input name="email" type="email" placeholder="Enter your email address"
                            value="<?= htmlspecialchars($_POST['email'] ?? '') ?>" required autofocus>
                    </div>

                    <div class="auth-actions">
                        <button class="btn" type="submit" id="forgotSendBtn"><i class="fas fa-paper-plane"></i> Send Verification Code</button>
                    </div>
                </form>
                <script>
                    (function () {
                        var form = document.getElementById('forgotIdentifyForm');
                        var btn = document.getElementById('forgotSendBtn');
                        if (!form || !btn) return;
                        var submitted = false;
                        form.addEventListener('submit', function (event) {
                            if (submitted) {
                                event.preventDefault();
                                return;
                            }
                            submitted = true;
                            btn.disabled = true;
                            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Sending...';
                        });
                    })();
                </script>

                <div class="auth-divider">or</div>

                <div class="auth-bottom-link">
                    Remember your password? <a href="login.php">Sign In</a>
                </div>
            <?php endif; ?>

        </div>
    </div>
</body>
<?php require_once __DIR__ . '/includes/footer.php'; ?>