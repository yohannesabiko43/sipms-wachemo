<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

$user_id = (int)$_SESSION['user_id'];
$full_name = $_SESSION['full_name'];
$role = $_SESSION['role'];

// Fetch current user details
$stmt = $pdo->prepare("SELECT email, phone, bank_name, bank_account_number FROM users WHERE user_id = ? LIMIT 1");
$stmt->execute([$user_id]);
$user = $stmt->fetch();

$message = '';
$message_type = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        $message = 'Security check failed. Please try again.';
        $message_type = 'error';
    } else {
        $email = trim($_POST['email'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $bank_name = trim($_POST['bank_name'] ?? '');
        $bank_account = trim($_POST['bank_account_number'] ?? '');

        if ($phone === '') {
            $message = 'TeleBirr Phone number is required.';
            $message_type = 'error';
        } elseif (!preg_match('/^(\+?251|0)?[79]\d{8}$/', $phone)) {
            $message = 'Please enter a valid Ethiopian phone number (e.g., 0911234567).';
            $message_type = 'error';
        } elseif ($bank_account !== '' && !preg_match('/^[0-9]{8,20}$/', $bank_account)) {
            $message = 'Bank account must be 8 to 20 digits.';
            $message_type = 'error';
        } else {
            try {
                $upd = $pdo->prepare("UPDATE users SET email = ?, phone = ?, bank_name = ?, bank_account_number = ? WHERE user_id = ?");
                $upd->execute([$email, $phone, $bank_name ?: null, $bank_account ?: null, $user_id]);

                $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_type, ip_address) VALUES (?, 'UPDATE_PROFILE', 'user', ?)");
                $log->execute([$user_id, $_SERVER['REMOTE_ADDR'] ?? null]);

                $message = 'Profile updated successfully.';
                $message_type = 'success';
                
                // Refresh data
                $stmt->execute([$user_id]);
                $user = $stmt->fetch();
            } catch (Exception $e) {
                $message = 'Failed to update profile. Please try again.';
                $message_type = 'error';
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
    <title>My Profile — SIPMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <?php echo notification_css(); ?>
    <style>
        :root { --wcu-navy: #1B3A5C; --wcu-navy-dark: #12283F; --wcu-gold: #D4A017; --wcu-bg: #F7F8FA; --wcu-border: #E5E7EB; }
        body { margin: 0; min-height: 100dvh; background: var(--wcu-bg); font-family: 'Segoe UI', system-ui, sans-serif; }
        .topbar { background: var(--wcu-navy); color: #fff; padding: 12px 0; border-bottom: 3px solid var(--wcu-gold); }
        .topbar-inner { max-width: 800px; margin: 0 auto; padding: 0 20px; display: flex; align-items: center; gap: 14px; }
        .topbar img { height: 44px; width: 44px; object-fit: contain; background: #fff; border-radius: 4px; padding: 3px; }
        .topbar-title { font-size: 15px; font-weight: 600; }
        .topbar-sub { font-size: 12px; opacity: 0.85; }
        .topbar-right { margin-left: auto; display: flex; gap: 10px; align-items: center; font-size: 13px; }
        .topbar-right a { color: #fff; text-decoration: none; border: 1px solid rgba(255,255,255,0.4); padding: 6px 14px; border-radius: 6px; }
        .topbar-right a:hover { background: rgba(255,255,255,0.1); }

        .container-main { max-width: 800px; margin: 30px auto; padding: 0 20px; }
        .page-title { color: var(--wcu-navy); font-weight: 700; font-size: 22px; margin-bottom: 4px; }
        .page-sub { color: #6B7280; font-size: 14px; margin-bottom: 24px; }

        .form-card { background: #fff; border-radius: 12px; padding: 32px; box-shadow: 0 8px 30px rgba(27,58,92,0.06); }
        .section-h { color: var(--wcu-navy); font-weight: 700; font-size: 15px; margin-bottom: 16px; padding-bottom: 12px; border-bottom: 1px solid var(--wcu-border); display: flex; align-items: center; gap: 8px; }
        .form-label { font-size: 13px; font-weight: 600; color: #2B3A4A; margin-bottom: 6px; }
        .form-control { font-size: 15px; padding: 11px 14px; border: 1.5px solid var(--wcu-border); border-radius: 8px; }
        .form-control:focus { border-color: var(--wcu-navy); box-shadow: 0 0 0 4px rgba(27,58,92,0.08); }
        .btn-submit { background: var(--wcu-navy); color: #fff; border: none; padding: 14px 28px; border-radius: 10px; font-weight: 600; font-size: 15px; min-height: 52px; }
        .btn-submit:hover { background: var(--wcu-navy-dark); color: #fff; }
        .btn-back { background: #fff; color: var(--wcu-navy); border: 1.5px solid var(--wcu-border); padding: 14px 22px; border-radius: 10px; font-weight: 600; text-decoration: none; display: inline-block; min-height: 52px; line-height: 22px; }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University — SIPMS</div>
            <div class="topbar-sub">My Profile</div>
        </div>
        <div class="topbar-right">
            <a href="dashboard.php"><i class="bi bi-arrow-left"></i> Dashboard</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">
    <div class="page-title">My Profile Settings</div>
    <div class="page-sub">Update your contact and payment information.</div>

    <?php echo flash_render(); ?>

    <?php if ($message): ?>
        <div class="alert <?php echo $message_type === 'success' ? 'alert-success' : 'alert-danger'; ?>" style="font-size:14px;">
            <?php echo htmlspecialchars($message); ?>
        </div>
    <?php endif; ?>

    <div class="form-card">
        <form method="POST" action="edit_profile.php">
            <?php echo csrf_field(); ?>

            <div class="section-h"><i class="bi bi-person-lines-fill"></i> Contact Information</div>
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label class="form-label">TeleBirr Phone Number <span style="color:#dc3545;">*</span></label>
                    <input type="text" name="phone" class="form-control" required placeholder="0911234567" value="<?php echo htmlspecialchars($user['phone'] ?? ''); ?>">
                </div>
                <div class="col-md-6">
                    <label class="form-label">Email Address</label>
                    <input type="email" name="email" class="form-control" placeholder="you@example.com" value="<?php echo htmlspecialchars($user['email'] ?? ''); ?>">
                </div>
            </div>

            <?php if ($role === 'student'): ?>
            <div class="section-h mt-4"><i class="bi bi-bank"></i> Bank Account Details</div>
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label class="form-label">Bank Name</label>
                    <input type="text" name="bank_name" class="form-control" placeholder="e.g., Commercial Bank of Ethiopia" value="<?php echo htmlspecialchars($user['bank_name'] ?? ''); ?>">
                </div>
                <div class="col-md-6">
                    <label class="form-label">Account Number</label>
                    <input type="text" name="bank_account_number" class="form-control" inputmode="numeric" placeholder="8-20 digits" value="<?php echo htmlspecialchars($user['bank_account_number'] ?? ''); ?>">
                </div>
            </div>
            <?php endif; ?>

            <div style="margin-top:24px;">
                <button type="submit" class="btn-submit"><i class="bi bi-check-circle"></i> Save Changes</button>
                <a href="dashboard.php" class="btn-back" style="margin-left:8px;">Cancel</a>
            </div>

        </form>
    </div>
</main>

</body>
</html>