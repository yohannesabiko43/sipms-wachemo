<?php
// Registration — students only. Staff accounts are created by admin in admin_users.php.
session_start();

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

$message = '';
$message_type = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // ---------- CSRF CHECK ----------
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        $message = 'Security check failed. Please refresh the page and try again.';
        $message_type = 'error';
    } else {

        $full_name      = trim($_POST['full_name'] ?? '');
        $institution_id = trim($_POST['institution_id'] ?? '');
        $username       = trim($_POST['username'] ?? '');
        $email          = trim($_POST['email'] ?? '');
        $phone          = trim($_POST['phone'] ?? '');
        $password       = $_POST['password'] ?? '';
        $confirm        = $_POST['confirm_password'] ?? '';

        $role = 'student';
        $phone_clean = preg_replace('/[^0-9+]/', '', $phone);

        // Collect ALL missing required fields
        $missing = [];
        if ($full_name === '')      $missing[] = 'Full Name';
        if ($institution_id === '') $missing[] = 'University ID';
        if ($username === '')       $missing[] = 'Username';
        if ($phone_clean === '')    $missing[] = 'TeleBirr Phone Number';
        if ($password === '')       $missing[] = 'Password';
        if ($confirm === '')        $missing[] = 'Confirm Password';

        if (!empty($missing)) {
            if (count($missing) === 1) {
                $message = 'Please fill in the following required field: ' . $missing[0] . '.';
            } else {
                $message = 'Please fill in the following required fields: ' . implode(', ', $missing) . '.';
            }
            $message_type = 'error';
        } elseif (!preg_match('/^(\+?251|0)?[79]\d{8}$/', $phone_clean)) {
            $message = 'Please enter a valid Ethiopian phone number (e.g., +251911234567 or 0911234567).';
            $message_type = 'error';
        } elseif ($password !== $confirm) {
            $message = 'Passwords do not match.';
            $message_type = 'error';
        } elseif (strlen($password) < 6) {
            $message = 'Password must be at least 6 characters.';
            $message_type = 'error';
        } else {
            $check = $pdo->prepare("SELECT user_id FROM users WHERE username = ? OR institution_id = ? LIMIT 1");
            $check->execute([$username, $institution_id]);

            if ($check->fetch()) {
                $message = 'Username or Institution ID already exists.';
                $message_type = 'error';
            } else {
                $hash = password_hash($password, PASSWORD_DEFAULT);

                $stmt = $pdo->prepare("
                    INSERT INTO users (full_name, institution_id, username, password_hash, email, phone, role, account_status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 'pending')
                ");

                try {
                    $stmt->execute([$full_name, $institution_id, $username, $hash, $email, $phone_clean, $role]);

                    notify_role($pdo, 'admin', "New registration pending: $full_name ($institution_id) as $role.");

                    $message = 'Registration successful! Please wait for admin approval.';
                    $message_type = 'success';
                } catch (PDOException $e) {
                    $message = 'Something went wrong. Please try again.';
                    $message_type = 'error';
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>Register — SIPMS | Wachemo University</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <?php echo notification_css(); ?>
    <style>
        :root { --wcu-navy: #1B3A5C; --wcu-navy-dark: #12283F; --wcu-gold: #D4A017; --wcu-bg: #F7F8FA; --wcu-border: #E5E7EB; --wcu-muted: #6B7280; --wcu-danger: #dc3545; --wcu-success: #198754; }
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; }
        body { min-height: 100dvh; background: var(--wcu-bg); font-family: 'Segoe UI', system-ui, -apple-system, sans-serif; color: #1A1A1A; -webkit-font-smoothing: antialiased; overflow-x: hidden; }
        .register-wrap { min-height: 100dvh; display: grid; grid-template-columns: 1fr; grid-template-rows: auto 1fr; }
        .brand-panel { background: linear-gradient(135deg, var(--wcu-navy) 0%, var(--wcu-navy-dark) 100%); color: #fff; padding: 32px 24px; position: relative; overflow: hidden; display: flex; flex-direction: column; gap: 20px; }
        .brand-panel::after { content: ""; position: absolute; width: 320px; height: 320px; border-radius: 50%; background: rgba(212, 160, 23, 0.08); top: -140px; right: -140px; pointer-events: none; }
        .brand-logo { width: 72px; height: 72px; object-fit: contain; background: #fff; border-radius: 50%; padding: 6px; box-shadow: 0 6px 18px rgba(0,0,0,0.25); animation: fadeUp 0.5s ease both; }
        .brand-title { font-size: clamp(20px, 5vw, 26px); font-weight: 700; margin-top: 14px; line-height: 1.2; animation: fadeUp 0.5s ease 0.05s both; }
        .brand-sub { font-size: clamp(12px, 2.6vw, 14px); opacity: 0.85; margin-top: 4px; line-height: 1.4; animation: fadeUp 0.5s ease 0.1s both; }
        .brand-features { list-style: none; padding: 0; margin: 8px 0 0; animation: fadeUp 0.5s ease 0.15s both; }
        .brand-features li { display: flex; align-items: center; gap: 10px; margin-bottom: 10px; font-size: clamp(12px, 2.6vw, 14px); opacity: 0.95; }
        .brand-features i { color: var(--wcu-gold); font-size: 1.15em; flex-shrink: 0; }
        .brand-footer { font-size: 11px; opacity: 0.65; margin-top: auto; animation: fadeUp 0.5s ease 0.2s both; }
        @media (max-width: 380px) { .brand-features { display: none; } }

        .form-panel { display: flex; align-items: flex-start; justify-content: center; padding: 24px 16px 40px; }
        .form-card { width: 100%; max-width: 460px; background: #fff; border-radius: 16px; padding: 28px 22px; box-shadow: 0 12px 40px rgba(27, 58, 92, 0.08); animation: fadeUp 0.5s ease 0.1s both; }
        .form-card h4 { color: var(--wcu-navy); font-weight: 700; font-size: clamp(18px, 4.5vw, 22px); margin-bottom: 4px; }
        .form-card .sub { color: var(--wcu-muted); font-size: clamp(12px, 3vw, 14px); margin-bottom: 24px; }
        .input-group-floating { position: relative; margin-bottom: 18px; }
        .input-group-floating input, .input-group-floating select { width: 100%; padding: 20px 14px 8px; min-height: 52px; border: 1.5px solid var(--wcu-border); border-radius: 10px; background: #fff; font-size: 16px; outline: none; transition: border-color 0.2s, box-shadow 0.2s; }
        .input-group-floating input:focus, .input-group-floating select:focus { border-color: var(--wcu-navy); box-shadow: 0 0 0 4px rgba(27, 58, 92, 0.08); }
        .input-group-floating label { position: absolute; left: 14px; top: 16px; color: #9CA3AF; font-size: 15px; pointer-events: none; transition: 0.2s ease all; background: transparent; padding: 0 4px; }
        .input-group-floating input:focus + label, .input-group-floating input:not(:placeholder-shown) + label, .input-group-floating select:focus + label, .input-group-floating select:valid + label { top: -9px; font-size: 11px; color: var(--wcu-navy); background: #fff; font-weight: 600; }

        /* Red border for missing fields */
        .input-group-floating input.field-error {
            border-color: #dc3545 !important;
            background: #FFF5F5;
            box-shadow: 0 0 0 4px rgba(220,53,69,0.08);
        }
        .input-group-floating input.field-error + label {
            color: #dc3545 !important;
        }

        .input-group-floating input.locked-field {
            background: #F4F5F7;
            color: #6B7280;
            cursor: not-allowed;
            border-color: #E5E7EB;
            font-weight: 600;
        }
        .input-group-floating input.locked-field + label {
            top: -9px; font-size: 11px; color: var(--wcu-navy);
            background: #fff; font-weight: 600;
        }

        input[type="password"]::-ms-reveal,
        input[type="password"]::-ms-clear { display: none; }
        input[type="password"]::-webkit-credentials-auto-fill-button,
        input[type="password"]::-webkit-strong-password-auto-fill-button {
            visibility: hidden; display: none !important; pointer-events: none; position: absolute; right: 0;
        }

        .pwd-toggle { position: absolute; right: 6px; top: 50%; transform: translateY(-50%); background: none; border: none; color: #9CA3AF; font-size: 20px; cursor: pointer; padding: 12px; min-width: 44px; min-height: 44px; display: flex; align-items: center; justify-content: center; }
        .pwd-toggle:hover { color: var(--wcu-navy); }
        .strength-meter { height: 5px; border-radius: 3px; background: var(--wcu-border); overflow: hidden; margin-top: -12px; margin-bottom: 14px; }
        .strength-meter span { display: block; height: 100%; width: 0%; background: var(--wcu-danger); transition: width 0.3s, background 0.3s; }
        .strength-text { font-size: 12px; color: var(--wcu-muted); margin-bottom: 14px; margin-top: -10px; }
        .match-msg { font-size: 12px; margin-top: -12px; margin-bottom: 14px; min-height: 16px; }
        .btn-register { background: var(--wcu-navy); border: none; color: #fff; padding: 16px; min-height: 54px; border-radius: 10px; font-weight: 600; font-size: 16px; width: 100%; transition: background 0.2s, transform 0.1s; -webkit-tap-highlight-color: transparent; }
        .btn-register:hover { background: var(--wcu-navy-dark); color: #fff; }
        .btn-register:active { transform: scale(0.98); }
        .btn-register:disabled { opacity: 0.7; cursor: not-allowed; }
        .login-hint { text-align: center; font-size: 14px; margin-top: 18px; margin-bottom: 0; color: var(--wcu-muted); }
        .login-hint a { color: var(--wcu-navy); font-weight: 600; text-decoration: none; padding: 4px; }
        .login-hint a:hover { text-decoration: underline; }
        @keyframes fadeUp { from { opacity: 0; transform: translateY(10px); } to { opacity: 1; transform: translateY(0); } }
        @media (min-width: 640px) { .brand-panel { padding: 40px 32px; } .brand-logo { width: 84px; height: 84px; } .form-panel { padding: 40px 24px 60px; } .form-card { padding: 36px 32px; } }
        @media (min-width: 1024px) { .register-wrap { grid-template-columns: 1fr 1fr; grid-template-rows: 1fr; } .brand-panel { padding: 56px 48px; justify-content: space-between; gap: 0; } .brand-panel::after { width: 500px; height: 500px; top: -160px; right: -160px; } .brand-logo { width: 96px; height: 96px; } .brand-title { font-size: 28px; margin-top: 24px; } .brand-sub { font-size: 14px; margin-top: 6px; } .brand-features { margin-top: 32px; } .brand-features li { font-size: 14px; margin-bottom: 14px; gap: 12px; } .brand-footer { font-size: 12px; } .form-panel { align-items: center; padding: 40px; } .form-card { max-width: 480px; padding: 40px; border-radius: 18px; } .form-card h4 { font-size: 22px; } .form-card .sub { font-size: 14px; margin-bottom: 28px; } }
        @media (max-height: 500px) and (orientation: landscape) { .brand-panel { padding: 16px 24px; } .brand-logo { width: 48px; height: 48px; } .brand-title { font-size: 16px; margin-top: 6px; } .brand-features { display: none; } .form-panel { padding: 16px; } .form-card { padding: 20px; } }
        @supports (padding: env(safe-area-inset-bottom)) { body { padding-bottom: env(safe-area-inset-bottom); } }
    </style>
</head>
<body>

<div class="register-wrap">

    <aside class="brand-panel">
        <div>
            <img src="assets/images/wcu-logo.png" alt="Wachemo University" class="brand-logo">
            <div class="brand-title">Wachemo University</div>
            <div class="brand-sub">College of Engineering and Technology &middot; Department of Computer Science</div>
            <ul class="brand-features">
                <li><i class="bi bi-shield-check"></i> Secure digital approval workflow</li>
                <li><i class="bi bi-graph-up-arrow"></i> Real-time payment tracking</li>
                <li><i class="bi bi-phone"></i> Simulated TeleBirr integration</li>
                <li><i class="bi bi-clock-history"></i> Full audit trail of every action</li>
            </ul>
        </div>
        <div class="brand-footer">SIPMS &middot; <?php echo date('Y'); ?></div>
    </aside>

    <main class="form-panel">
        <div class="form-card">

            <h4>Create your account</h4>
            <p class="sub">Register as an internship student to access SIPMS</p>

            <?php if ($message): ?>
                <div class="alert <?php echo $message_type === 'success' ? 'alert-success' : 'alert-danger'; ?> mb-3" style="font-size:14px;">
                    <?php echo htmlspecialchars($message); ?>
                </div>
            <?php endif; ?>

            <form action="register.php" method="POST" id="registerForm" novalidate>
                <?php echo csrf_field(); ?>

                <div class="input-group-floating">
                    <input type="text" name="full_name" id="full_name" placeholder=" " autocomplete="name">
                    <label for="full_name">Full Name</label>
                </div>

                <div class="input-group-floating">
                    <input type="text" name="institution_id" id="institution_id" placeholder=" " autocomplete="off">
                    <label for="institution_id">University ID</label>
                </div>

                <div class="input-group-floating">
                    <input type="text" class="locked-field" value="Internship Student" disabled
                           aria-readonly="true" tabindex="-1">
                    <label>Account Type</label>
                </div>

                <div class="input-group-floating">
                    <input type="text" name="username" id="username" placeholder=" " autocomplete="username" autocapitalize="none" spellcheck="false">
                    <label for="username">Username</label>
                </div>

                <div class="input-group-floating">
                    <input type="email" name="email" id="email" placeholder=" " autocomplete="email" inputmode="email">
                    <label for="email">Email (optional)</label>
                </div>

                <div class="input-group-floating">
                    <input type="tel" name="phone" id="phone" placeholder=" " autocomplete="tel" inputmode="tel">
                    <label for="phone">TeleBirr Phone Number *</label>
                </div>
                <div class="hint-row" style="font-size:12px;color:#6B7280;margin-top:-12px;margin-bottom:14px;">
                    Your payment will be sent to this phone number.
                </div>

                <div class="input-group-floating">
                    <input type="password" name="password" id="password" placeholder=" " autocomplete="new-password">
                    <label for="password">Password</label>
                    <button type="button" class="pwd-toggle" onclick="togglePwd('password', this)" aria-label="Show password">
                        <i class="bi bi-eye"></i>
                    </button>
                </div>
                <div class="strength-meter"><span id="strengthBar"></span></div>
                <div class="strength-text" id="strengthText">Password strength</div>

                <div class="input-group-floating">
                    <input type="password" name="confirm_password" id="confirm_password" placeholder=" " autocomplete="new-password">
                    <label for="confirm_password">Confirm Password</label>
                    <button type="button" class="pwd-toggle" onclick="togglePwd('confirm_password', this)" aria-label="Show password">
                        <i class="bi bi-eye"></i>
                    </button>
                </div>
                <div class="match-msg" id="matchMsg"></div>

                <button type="submit" class="btn-register" id="submitBtn">
                    <span id="btnText">Register</span>
                    <span id="btnSpinner" class="spinner-border spinner-border-sm ms-2 d-none" role="status"></span>
                </button>

            </form>

            <p class="login-hint">
                Already have an account? <a href="login.php">Login</a>
            </p>
            <p class="login-hint" style="margin-top:6px;">
                <a href="terms.php" style="color:var(--wcu-muted); font-size:13px;">Terms of Service</a>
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
        icon.classList.remove('bi-eye');
        icon.classList.add('bi-eye-slash');
    } else {
        input.type = 'password';
        icon.classList.remove('bi-eye-slash');
        icon.classList.add('bi-eye');
    }
}

const pwd = document.getElementById('password');
const bar = document.getElementById('strengthBar');
const txt = document.getElementById('strengthText');

pwd.addEventListener('input', () => {
    const v = pwd.value;
    let score = 0;
    if (v.length >= 6) score++;
    if (/[A-Z]/.test(v)) score++;
    if (/[0-9]/.test(v)) score++;
    if (/[^A-Za-z0-9]/.test(v)) score++;
    const levels = [
        { w: '0%',   c: '#dc3545', t: 'Password strength' },
        { w: '25%',  c: '#dc3545', t: 'Weak' },
        { w: '50%',  c: '#fd7e14', t: 'Fair' },
        { w: '75%',  c: '#ffc107', t: 'Good' },
        { w: '100%', c: '#198754', t: 'Strong' }
    ];
    bar.style.width = levels[score].w;
    bar.style.background = levels[score].c;
    txt.textContent = levels[score].t;
    txt.style.color = score >= 3 ? '#198754' : '#6B7280';
});

const confirmPwd = document.getElementById('confirm_password');
const matchMsg = document.getElementById('matchMsg');

function checkMatch() {
    if (!confirmPwd.value) { matchMsg.textContent = ''; return; }
    if (confirmPwd.value === pwd.value) {
        matchMsg.textContent = '✓ Passwords match';
        matchMsg.style.color = '#198754';
    } else {
        matchMsg.textContent = '✗ Passwords do not match';
        matchMsg.style.color = '#dc3545';
    }
}
confirmPwd.addEventListener('input', checkMatch);
pwd.addEventListener('input', checkMatch);

// Clear red border when a field gets filled in
function clearFieldError(id) {
    const el = document.getElementById(id);
    if (!el) return;
    el.addEventListener('input', () => el.classList.remove('field-error'));
    el.addEventListener('change', () => el.classList.remove('field-error'));
}
['full_name','institution_id','username','phone','password','confirm_password'].forEach(clearFieldError);

document.getElementById('registerForm').addEventListener('submit', (e) => {
    // Build the missing fields list
    const fields = [
        { id: 'full_name',        label: 'Full Name' },
        { id: 'institution_id',   label: 'University ID' },
        { id: 'username',         label: 'Username' },
        { id: 'phone',            label: 'TeleBirr Phone Number' },
        { id: 'password',         label: 'Password' },
        { id: 'confirm_password', label: 'Confirm Password' }
    ];

    const missing = [];

    // Clear all previous error marks
    fields.forEach(f => {
        const el = document.getElementById(f.id);
        if (el) el.classList.remove('field-error');
    });

    // Check each field
    fields.forEach(f => {
        const el = document.getElementById(f.id);
        if (!el) return;
        if (el.value.trim() === '') {
            missing.push(f.label);
            el.classList.add('field-error');
        }
    });

    // Remove any old alert
    const oldAlert = document.getElementById('clientAlert');
    if (oldAlert) oldAlert.remove();

    if (missing.length > 0) {
        e.preventDefault();

        const alertBox = document.createElement('div');
        alertBox.id = 'clientAlert';
        alertBox.className = 'alert alert-danger mb-3';
        alertBox.style.fontSize = '14px';
        alertBox.style.fontWeight = '500';
        alertBox.style.lineHeight = '1.6';

        const word = missing.length === 1 ? 'field is' : 'fields are';
        alertBox.innerHTML =
            '<i class="bi bi-exclamation-triangle-fill"></i> ' +
            '<strong>The following ' + word + ' required and missing:</strong>' +
            '<ul style="margin:6px 0 0;padding-left:22px;">' +
            missing.map(m => '<li>' + m + '</li>').join('') +
            '</ul>';

        const form = document.getElementById('registerForm');
        form.parentNode.insertBefore(alertBox, form);

        // Scroll to the alert smoothly
        alertBox.scrollIntoView({ behavior: 'smooth', block: 'center' });

        // Focus on the first missing field
        const firstMissingId = fields.find(f => missing.includes(f.label)).id;
        setTimeout(() => {
            const first = document.getElementById(firstMissingId);
            if (first) first.focus();
        }, 400);

        return false;
    }

    // Passwords must match
    if (pwd.value !== confirmPwd.value) {
        e.preventDefault();
        matchMsg.textContent = '✗ Passwords do not match';
        matchMsg.style.color = '#dc3545';
        confirmPwd.classList.add('field-error');
        confirmPwd.focus();
        return false;
    }

    document.getElementById('btnText').textContent = 'Creating...';
    document.getElementById('btnSpinner').classList.remove('d-none');
    document.getElementById('submitBtn').disabled = true;
});
</script>
<?php echo help_widget($pdo); ?>
</body>
</html>