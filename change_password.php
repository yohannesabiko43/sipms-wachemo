<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

$user_id   = (int)$_SESSION['user_id'];
$full_name = $_SESSION['full_name'];

$message = '';
$message_type = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // ---------- CSRF CHECK ----------
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        $message = 'Security check failed. Please refresh the page and try again.';
        $message_type = 'error';
    } else {

        $current = $_POST['current_password'] ?? '';
        $new     = $_POST['new_password'] ?? '';
        $confirm = $_POST['confirm_password'] ?? '';

        if ($current === '' || $new === '' || $confirm === '') {
            $message = 'Please fill in all fields.';
            $message_type = 'error';
        } elseif (strlen($new) < 6) {
            $message = 'New password must be at least 6 characters.';
            $message_type = 'error';
        } elseif ($new !== $confirm) {
            $message = 'New password and confirmation do not match.';
            $message_type = 'error';
        } elseif ($new === $current) {
            $message = 'New password must be different from the current one.';
            $message_type = 'error';
        } else {
            $stmt = $pdo->prepare("SELECT password_hash FROM users WHERE user_id = ? LIMIT 1");
            $stmt->execute([$user_id]);
            $row = $stmt->fetch();

            if (!$row || !password_verify($current, $row['password_hash'])) {
                $message = 'Current password is incorrect.';
                $message_type = 'error';
            } else {
                $new_hash = password_hash($new, PASSWORD_DEFAULT);
                $upd = $pdo->prepare("UPDATE users SET password_hash = ? WHERE user_id = ?");
                $upd->execute([$new_hash, $user_id]);

                $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_id, target_type, ip_address) VALUES (?, 'CHANGE_PASSWORD', ?, 'user', ?)");
                $log->execute([$user_id, $user_id, $_SERVER['REMOTE_ADDR'] ?? null]);

                $message = 'Password changed successfully. Use your new password next time you log in.';
                $message_type = 'success';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Change Password — SIPMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <?php echo notification_css(); ?>
    <style>
        :root { --wcu-navy: #1B3A5C; --wcu-navy-dark: #12283F; --wcu-gold: #D4A017; --wcu-bg: #F7F8FA; --wcu-border: #E5E7EB; --wcu-muted: #6B7280; --wcu-danger: #dc3545; --wcu-success: #198754; }
        body { margin: 0; min-height: 100dvh; background: var(--wcu-bg); font-family: 'Segoe UI', system-ui, sans-serif; }
        .topbar { background: var(--wcu-navy); color: #fff; padding: 12px 0; border-bottom: 3px solid var(--wcu-gold); }
        .topbar-inner { max-width: 900px; margin: 0 auto; padding: 0 20px; display: flex; align-items: center; gap: 14px; }
        .topbar img { height: 44px; width: 44px; object-fit: contain; background: #fff; border-radius: 4px; padding: 3px; }
        .topbar-title { font-size: 15px; font-weight: 600; }
        .topbar-sub { font-size: 12px; opacity: 0.85; }
        .topbar-right { margin-left: auto; display: flex; gap: 10px; align-items: center; font-size: 13px; }
        .topbar-right a { color: #fff; text-decoration: none; border: 1px solid rgba(255,255,255,0.4); padding: 6px 14px; border-radius: 6px; }
        .topbar-right a:hover { background: rgba(255,255,255,0.1); }

        .container-main { max-width: 520px; margin: 40px auto; padding: 0 20px; }
        .page-title { color: var(--wcu-navy); font-weight: 700; font-size: 22px; margin-bottom: 4px; text-align: center; }
        .page-sub { color: var(--wcu-muted); font-size: 14px; margin-bottom: 24px; text-align: center; }

        .form-card { background: #fff; border-radius: 14px; padding: 32px 28px; box-shadow: 0 12px 40px rgba(27,58,92,0.08); }

        .input-group-floating { position: relative; margin-bottom: 18px; }
        .input-group-floating input {
            width: 100%; padding: 20px 48px 8px 14px; min-height: 52px;
            border: 1.5px solid var(--wcu-border); border-radius: 10px;
            background: #fff; font-size: 16px; outline: none;
            transition: border-color 0.2s, box-shadow 0.2s;
        }
        .input-group-floating input:focus {
            border-color: var(--wcu-navy);
            box-shadow: 0 0 0 4px rgba(27,58,92,0.08);
        }
        .input-group-floating label {
            position: absolute; left: 14px; top: 16px;
            color: #9CA3AF; font-size: 15px; pointer-events: none;
            transition: 0.2s ease all; background: transparent; padding: 0 4px;
        }
        .input-group-floating input:focus + label,
        .input-group-floating input:not(:placeholder-shown) + label {
            top: -9px; font-size: 11px; color: var(--wcu-navy);
            background: #fff; font-weight: 600;
        }

        /* Hide browser's built-in password reveal icon */
        input[type="password"]::-ms-reveal,
        input[type="password"]::-ms-clear { display: none; }
        input[type="password"]::-webkit-credentials-auto-fill-button,
        input[type="password"]::-webkit-strong-password-auto-fill-button {
            visibility: hidden; display: none !important; pointer-events: none; position: absolute; right: 0;
        }

        .pwd-toggle {
            position: absolute; right: 6px; top: 50%;
            transform: translateY(-50%); background: none; border: none;
            color: #9CA3AF; font-size: 20px; cursor: pointer;
            padding: 12px; min-width: 44px; min-height: 44px;
            display: flex; align-items: center; justify-content: center;
        }
        .pwd-toggle:hover { color: var(--wcu-navy); }

        .btn-submit {
            background: var(--wcu-navy); border: none; color: #fff;
            padding: 15px; min-height: 52px; border-radius: 10px;
            font-weight: 600; font-size: 15px; width: 100%;
            transition: background 0.2s;
        }
        .btn-submit:hover { background: var(--wcu-navy-dark); color: #fff; }

        .hint-row { font-size: 12px; color: var(--wcu-muted); margin-top: -10px; margin-bottom: 16px; }

        @media (max-width: 700px) {
            .topbar-title { font-size: 13px; }
            .topbar-sub { display: none; }
            .form-card { padding: 24px 20px; }
        }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University — SIPMS</div>
            <div class="topbar-sub">Change Password</div>
        </div>
        <div class="topbar-right">
            <a href="dashboard.php"><i class="bi bi-arrow-left"></i> Dashboard</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">

    <div class="page-title">Change Your Password</div>
    <div class="page-sub">Signed in as <strong><?php echo htmlspecialchars($full_name); ?></strong></div>

    <div class="form-card">

        <?php if ($message): ?>
            <div class="alert <?php echo $message_type === 'success' ? 'alert-success' : 'alert-danger'; ?> mb-3" style="font-size:14px;">
                <?php echo htmlspecialchars($message); ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="change_password.php" id="pwdForm">
            <?php echo csrf_field(); ?>

            <div class="input-group-floating">
                <input type="password" name="current_password" id="current_password" placeholder=" " required>
                <label for="current_password">Current Password</label>
                <button type="button" class="pwd-toggle" onclick="togglePwd('current_password', this)">
                    <i class="bi bi-eye"></i>
                </button>
            </div>

            <div class="input-group-floating">
                <input type="password" name="new_password" id="new_password" placeholder=" " required minlength="6">
                <label for="new_password">New Password</label>
                <button type="button" class="pwd-toggle" onclick="togglePwd('new_password', this)">
                    <i class="bi bi-eye"></i>
                </button>
            </div>
            <div class="hint-row">Minimum 6 characters.</div>

            <div class="input-group-floating">
                <input type="password" name="confirm_password" id="confirm_password" placeholder=" " required minlength="6">
                <label for="confirm_password">Confirm New Password</label>
                <button type="button" class="pwd-toggle" onclick="togglePwd('confirm_password', this)">
                    <i class="bi bi-eye"></i>
                </button>
            </div>
            <div class="hint-row" id="matchMsg"></div>

            <button type="submit" class="btn-submit">
                <i class="bi bi-shield-lock"></i> Update Password
            </button>

        </form>

    </div>

</main>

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

const np = document.getElementById('new_password');
const cp = document.getElementById('confirm_password');
const msg = document.getElementById('matchMsg');

function checkMatch() {
    if (!cp.value) { msg.textContent = ''; return; }
    if (np.value === cp.value) {
        msg.textContent = '✓ Passwords match';
        msg.style.color = '#198754';
    } else {
        msg.textContent = '✗ Passwords do not match';
        msg.style.color = '#dc3545';
    }
}
np.addEventListener('input', checkMatch);
cp.addEventListener('input', checkMatch);
</script>

</body>
</html>