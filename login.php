<?php
session_start();

if (isset($_SESSION['user_id'])) {
    header('Location: dashboard.php');
    exit;
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

// ---------- FALLBACK GREETING (Prevents page crash if helpers.php fails) ----------
if (!function_exists('get_greeting')) {
    function get_greeting() {
        $hour = (int)date('H', time() + (3 * 3600));
        if ($hour >= 5 && $hour < 12) return 'Good morning';
        if ($hour >= 12 && $hour < 17) return 'Good afternoon';
        if ($hour >= 17 && $hour < 21) return 'Good evening';
        return 'Good night';
    }
}

// ---------- RATE LIMIT CONSTANTS ----------
$MAX_USERNAME_ATTEMPTS = 5;
$MAX_IP_ATTEMPTS       = 10;
$LOCKOUT_MINUTES       = 15;

$current_ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

// ---------- PICK UP FLASH MESSAGE (survives the redirect) ----------
$message = $_SESSION['login_msg'] ?? '';
$message_type = $_SESSION['login_msg_type'] ?? '';
unset($_SESSION['login_msg'], $_SESSION['login_msg_type']);

// ---------- HANDLE LOGIN POST ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // ---------- CSRF CHECK ----------
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        $_SESSION['login_msg'] = 'Security check failed. Please refresh the page and try again.';
        $_SESSION['login_msg_type'] = 'error';
        header('Location: login.php');
        exit;
    }

    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    // ---------- RATE LIMIT CHECK ----------
    $blocked = false;
    $user_attempts = 0;
    $ip_attempts   = 0;
    try {
        $cutoff = date('Y-m-d H:i:s', time() - ($LOCKOUT_MINUTES * 60));

        $r1 = $pdo->prepare("SELECT COUNT(*) FROM login_attempts WHERE username = ? AND attempted_at > ?");
        $r1->execute([$username, $cutoff]);
        $user_attempts = (int)$r1->fetchColumn();

        $r2 = $pdo->prepare("SELECT COUNT(*) FROM login_attempts WHERE ip_address = ? AND attempted_at > ?");
        $r2->execute([$current_ip, $cutoff]);
        $ip_attempts = (int)$r2->fetchColumn();

        if ($user_attempts >= $MAX_USERNAME_ATTEMPTS || $ip_attempts >= $MAX_IP_ATTEMPTS) {
            $blocked = true;
        }
    } catch (Exception $e) {
        error_log('Rate limit check error: ' . $e->getMessage());
    }

    if ($blocked) {
        $_SESSION['login_msg'] = 'Too many failed login attempts. For your security, please try again after '
                               . $LOCKOUT_MINUTES . ' minutes.';
        $_SESSION['login_msg_type'] = 'error';
        header('Location: login.php');
        exit;
    }

    if ($username === '' || $password === '') {
        $_SESSION['login_msg'] = 'Please enter both username and password.';
        $_SESSION['login_msg_type'] = 'error';
        header('Location: login.php');
        exit;
    }

    // ---------- VERIFY CREDENTIALS ----------
    $stmt = $pdo->prepare("SELECT * FROM users WHERE username = ? OR institution_id = ? LIMIT 1");
    $stmt->execute([$username, $username]);
    $user = $stmt->fetch();

    $login_ok = false;
    $fail_reason = '';

    if (!$user) {
        $fail_reason = 'Invalid username or password.';
    } elseif (!password_verify($password, $user['password_hash'])) {
        $fail_reason = 'Invalid username or password.';
    } elseif ($user['account_status'] !== 'active') {
        $fail_reason = 'Your account is not yet approved. Please wait for admin approval.';
    } else {
        $login_ok = true;
    }

    if (!$login_ok) {
        // Record the failed attempt
        try {
            $ins = $pdo->prepare("INSERT INTO login_attempts (username, ip_address) VALUES (?, ?)");
            $ins->execute([$username, $current_ip]);
        } catch (Exception $e) { /* silent */ }

        // Calculate attempts remaining
        $attempts_used = $user_attempts + 1;
        $attempts_left = max(0, $MAX_USERNAME_ATTEMPTS - $attempts_used);

        if ($attempts_left <= 0) {
            $msg = 'Too many failed login attempts. For your security, please try again after '
                 . $LOCKOUT_MINUTES . ' minutes.';
        } elseif ($attempts_left <= 2) {
            $msg = $fail_reason . ' ⚠ You have only ' . $attempts_left
                 . ' attempt' . ($attempts_left == 1 ? '' : 's') . ' remaining before your account is temporarily locked.';
        } else {
            $msg = $fail_reason . ' You have ' . $attempts_left
                 . ' attempt' . ($attempts_left == 1 ? '' : 's') . ' remaining.';
        }

        $_SESSION['login_msg'] = $msg;
        $_SESSION['login_msg_type'] = 'error';
        $_SESSION['login_username_keep'] = $username; // prefill username on next load
        header('Location: login.php');
        exit;
    }

    // ---------- SUCCESS ----------
    try {
        $del = $pdo->prepare("DELETE FROM login_attempts WHERE username = ? OR ip_address = ?");
        $del->execute([$username, $current_ip]);
    } catch (Exception $e) { /* silent */ }

    session_regenerate_id(true);

    $_SESSION['user_id']        = $user['user_id'];
    $_SESSION['full_name']      = $user['full_name'];
    $_SESSION['role']           = $user['role'];
    $_SESSION['institution_id'] = $user['institution_id'];
    $_SESSION['last_activity']  = time();

    $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, ip_address, user_agent) VALUES (?, 'LOGIN', ?, ?)");
    $log->execute([
        $user['user_id'],
        $current_ip,
        $_SERVER['HTTP_USER_AGENT'] ?? null,
    ]);

    unset($_SESSION['login_username_keep']);
    header('Location: dashboard.php');
    exit;
}

// ---------- PREFILL USERNAME (after a failed attempt) ----------
$prefill_username = $_SESSION['login_username_keep'] ?? '';
unset($_SESSION['login_username_keep']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Login — SIPMS | Wachemo University</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <?php echo notification_css(); ?>
    <style>
        :root {
            --wcu-navy: #1B3A5C;
            --wcu-navy-dark: #12283F;
            --wcu-gold: #D4A017;
            --wcu-bg: #F7F8FA;
            --wcu-border: #E5E7EB;
            --wcu-muted: #6B7280;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100dvh;
            background: var(--wcu-bg);
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
        }
        .login-wrap { min-height: 100dvh; display: grid; grid-template-columns: 1fr; }
        .brand-panel {
            background: linear-gradient(135deg, var(--wcu-navy) 0%, var(--wcu-navy-dark) 100%);
            color: #fff; padding: 32px 24px;
            position: relative; overflow: hidden;
            display: flex; flex-direction: column; gap: 20px;
        }
        .brand-panel::after {
            content: ""; position: absolute;
            width: 320px; height: 320px; border-radius: 50%;
            background: rgba(212, 160, 23, 0.08);
            top: -140px; right: -140px;
        }
        .brand-logo { width: 72px; height: 72px; object-fit: contain; background: #fff; border-radius: 50%; padding: 6px; box-shadow: 0 6px 18px rgba(0,0,0,0.25); }
        .brand-title { font-size: clamp(20px, 5vw, 26px); font-weight: 700; margin-top: 14px; line-height: 1.2; }
        .brand-sub { font-size: clamp(12px, 2.6vw, 14px); opacity: 0.85; margin-top: 4px; line-height: 1.4; }
        .brand-footer { font-size: 11px; opacity: 0.65; margin-top: auto; }

        .form-panel { display: flex; align-items: center; justify-content: center; padding: 24px 16px 40px; }
        .form-card {
            width: 100%; max-width: 440px;
            background: #fff; border-radius: 16px;
            padding: 36px 28px;
            box-shadow: 0 12px 40px rgba(27, 58, 92, 0.08);
        }
        .form-card h4 { color: var(--wcu-navy); font-weight: 700; font-size: clamp(20px, 4.5vw, 22px); margin-bottom: 4px; }
        .form-card .sub { color: var(--wcu-muted); font-size: 14px; margin-bottom: 26px; }

        .input-group-floating { position: relative; margin-bottom: 20px; }
        .input-group-floating input {
            width: 100%; padding: 22px 48px 10px 16px; min-height: 56px;
            border: 1.5px solid var(--wcu-border); border-radius: 10px;
            background: #fff; font-size: 16px; outline: none;
            transition: border-color 0.2s, box-shadow 0.2s;
        }
        .input-group-floating input:focus { border-color: var(--wcu-navy); box-shadow: 0 0 0 4px rgba(27, 58, 92, 0.08); }
        .input-group-floating label {
            position: absolute; left: 16px; top: 18px;
            color: #9CA3AF; font-size: 15px; pointer-events: none;
            transition: 0.2s ease all; background: transparent; padding: 0 4px;
        }
        .input-group-floating input:focus + label,
        .input-group-floating input:not(:placeholder-shown) + label {
            top: -9px; font-size: 11px; color: var(--wcu-navy);
            background: #fff; font-weight: 600;
        }

        input[type="password"]::-ms-reveal,
        input[type="password"]::-ms-clear { display: none; }
        input[type="password"]::-webkit-credentials-auto-fill-button,
        input[type="password"]::-webkit-strong-password-auto-fill-button { visibility: hidden; display: none !important; pointer-events: none; position: absolute; right: 0; }

        .pwd-toggle {
            position: absolute; right: 12px; top: 50%;
            transform: translateY(-50%);
            background: none; border: none;
            color: #9CA3AF; font-size: 20px; cursor: pointer;
            padding: 6px; width: 36px; height: 36px;
            display: flex; align-items: center; justify-content: center;
            border-radius: 6px; transition: background 0.15s, color 0.15s;
        }
        .pwd-toggle:hover { color: var(--wcu-navy); background: #F4F5F7; }

        .btn-login {
            background: var(--wcu-navy); border: none; color: #fff;
            padding: 16px; min-height: 54px; border-radius: 10px;
            font-weight: 600; font-size: 16px; width: 100%;
            transition: background 0.2s;
        }
        .btn-login:hover { background: var(--wcu-navy-dark); color: #fff; }
        .btn-login:disabled { opacity: 0.7; cursor: not-allowed; }

        .links-hint { text-align: center; font-size: 14px; margin-top: 20px; color: var(--wcu-muted); }
        .links-hint a { color: var(--wcu-navy); font-weight: 600; text-decoration: none; padding: 4px; }
        .links-hint a:hover { text-decoration: underline; }

        @media (min-width: 1024px) {
            .login-wrap { grid-template-columns: 1fr 1fr; }
            .brand-panel { padding: 56px 48px; justify-content: space-between; }
            .brand-panel::after { width: 500px; height: 500px; top: -160px; right: -160px; }
            .brand-logo { width: 96px; height: 96px; }
            .brand-title { font-size: 28px; margin-top: 24px; }
            .form-card { padding: 40px; max-width: 460px; }
        }
    </style>
</head>
<body>

<div class="login-wrap">

    <aside class="brand-panel">
        <div>
            <img src="assets/images/wcu-logo.png" alt="Wachemo University" class="brand-logo">
            <div class="brand-title">Wachemo University</div>
            <div class="brand-sub">College of Engineering and Technology &middot; Department of Computer Science</div>
        </div>
        <div class="brand-footer">SIPMS &middot; <?php echo date('Y'); ?></div>
    </aside>

    <main class="form-panel">
        <div class="form-card">

            <h4><?php echo get_greeting(); ?></h4>
            <p class="sub">Sign in to access the SIPMS portal</p>

            <?php if (isset($_GET['timeout'])): ?>
                <div class="alert alert-warning mb-3" style="font-size:14px;">
                    <i class="bi bi-clock-history"></i> You were logged out due to inactivity. Please sign in again.
                </div>
            <?php endif; ?>

            <?php if ($message): ?>
                <div class="alert <?php echo $message_type === 'success' ? 'alert-success' : 'alert-danger'; ?> mb-3" style="font-size:14px;">
                    <?php echo htmlspecialchars($message); ?>
                </div>
            <?php endif; ?>

            <form action="login.php" method="POST" id="loginForm">
                <?php echo csrf_field(); ?>

                <div class="input-group-floating">
                    <input type="text" name="username" id="username" placeholder=" "
                           value="<?php echo htmlspecialchars($prefill_username); ?>"
                           autocomplete="username" autocapitalize="none" spellcheck="false" required>
                    <label for="username">Username or Institution ID</label>
                </div>

                <div class="input-group-floating">
                    <input type="password" name="password" id="password" placeholder=" "
                           autocomplete="current-password" required>
                    <label for="password">Password</label>
                    <button type="button" class="pwd-toggle" onclick="togglePwd('password', this)" aria-label="Show password">
                        <i class="bi bi-eye"></i>
                    </button>
                </div>

                <button type="submit" class="btn-login" id="submitBtn">
                    <span id="btnText">Sign In</span>
                    <span id="btnSpinner" class="spinner-border spinner-border-sm ms-2 d-none" role="status"></span>
                </button>

            </form>

            <p class="links-hint">
                           <p class="links-hint">
                Need an account? <strong>Contact the CS Department</strong> to get your credentials.
            </p>
            </p>
            <p class="links-hint" style="margin-top:6px;">
                <a href="terms.php">Terms of Service</a>
            </p>
            <p class="links-hint" style="margin-top:6px;">
                <a href="policy.php">System Policies</a>
            </p>
            <p class="links-hint" style="margin-top:6px;">
                <a href="index.php">← Back to Home</a>
            </p>

        </div>
    </main>

</div>

<script>
function togglePwd(fieldId, btn) {
    const input = document.getElementById(fieldId);
    const icon = btn.querySelector('i');
    if (input.type === 'password') {
        input.type = 'text';
        icon.classList.replace('bi-eye', 'bi-eye-slash');
    } else {
        input.type = 'password';
        icon.classList.replace('bi-eye-slash', 'bi-eye');
    }
}

document.getElementById('loginForm').addEventListener('submit', () => {
    document.getElementById('btnText').textContent = 'Signing in...';
    document.getElementById('btnSpinner').classList.remove('d-none');
    document.getElementById('submitBtn').disabled = true;
});
</script>

<?php echo help_widget($pdo); ?>

</body>
</html>