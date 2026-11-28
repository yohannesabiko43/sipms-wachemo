<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if ($_SESSION['role'] !== 'student') {
    header('Location: dashboard.php');
    exit;
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

$user_id   = (int)$_SESSION['user_id'];
$full_name = $_SESSION['full_name'];
$inst_id   = $_SESSION['institution_id'];

// ==========================================
// GATEKEEPER: Check for Approved Placement
// ==========================================
$check_placement = $pdo->prepare("SELECT placement_id FROM placement_requests WHERE student_id = ? AND status = 'approved' LIMIT 1");
$check_placement->execute([$user_id]);
$has_approved_placement = $check_placement->fetch();

if (!$has_approved_placement) {
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Access Denied — SIPMS</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
        <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
        <style>
            body { background: #F7F8FA; height: 100vh; display: flex; align-items: center; justify-content: center; font-family: 'Segoe UI', sans-serif; }
            .alert-card { background: #fff; padding: 40px; border-radius: 16px; box-shadow: 0 10px 40px rgba(0,0,0,0.1); max-width: 500px; text-align: center; border-top: 5px solid #dc3545; }
            .alert-icon { font-size: 60px; color: #dc3545; margin-bottom: 20px; }
            h3 { color: #1B3A5C; font-weight: 800; }
            p { color: #6B7280; font-size: 15px; margin-bottom: 24px; }
        </style>
    </head>
    <body>
        <div class="alert-card">
            <div class="alert-icon"><i class="bi bi-shield-x"></i></div>
            <h3>Action Blocked</h3>
            <p>You cannot submit your Return Form yet because your <strong>Pre-Internship Placement</strong> has not been approved by the CS Department.</p>
            <p style="font-size: 13px; color: #9CA3AF;">Please wait for the CS Department to review and approve your placement first.</p>
            <a href="dashboard.php" class="btn btn-primary w-100 py-3" style="background: #1B3A5C; border: none; font-weight: 700;">Back to Dashboard</a>
        </div>
    </body>
    </html>
    <?php
    exit;
}
// ==========================================

$message = '';
$message_type = '';
$is_update = false;
$is_locked = false;

// Fetch user details
$u_stmt = $pdo->prepare("SELECT bank_name, bank_account_number, phone, email FROM users WHERE user_id = ? LIMIT 1");
$u_stmt->execute([$user_id]);
$user_row = $u_stmt->fetch();

// Fetch existing return form
$stmt = $pdo->prepare("SELECT * FROM internship_returns WHERE student_id = ? ORDER BY return_id DESC LIMIT 1");
$stmt->execute([$user_id]);
$existing_return = $stmt->fetch();

// Check if latest request is rejected
$stmt = $pdo->prepare("SELECT status, rejection_reason FROM payment_requests WHERE student_id = ? ORDER BY request_id DESC LIMIT 1");
$stmt->execute([$user_id]);
$latest_request = $stmt->fetch();
$is_rejected = ($latest_request && $latest_request['status'] === 'rejected');

if ($existing_return) { $is_update = true; }

// NEW LOCK LOGIC: Lock ONLY if the batch is actively moving through the offices
if ($latest_request && in_array($latest_request['status'], ['pending_college', 'pending_academic_vp', 'pending_admin_vp', 'pending_industrial', 'pending_finance', 'paid'])) {
    $is_locked = true;
}

$placement_stmt = $pdo->prepare("SELECT * FROM placement_requests WHERE student_id = ? AND status = 'approved' ORDER BY placement_id DESC LIMIT 1");
$placement_stmt->execute([$user_id]);
$approved_placement = $placement_stmt->fetch();

$org_name        = ($existing_return['org_name'] ?? '')        ?: ($approved_placement['org_name'] ?? '');
$org_address     = ($existing_return['org_address'] ?? '')     ?: ($approved_placement['org_address'] ?? '');
$supervisor_name = ($existing_return['supervisor_name'] ?? '') ?: ($approved_placement['supervisor_name'] ?? '');
$supervisor_email= ($existing_return['supervisor_email'] ?? '')?: ($approved_placement['supervisor_email'] ?? '');
$tasks_performed = ($existing_return['tasks_performed'] ?? '') ?: ($approved_placement['tasks_performed'] ?? '');
$prefilled_from_placement = (!$existing_return && $approved_placement);
$bank_name = $user_row['bank_name'] ?? '';
$bank_account = $user_row['bank_account_number'] ?? '';
$phone = $user_row['phone'] ?? '';
$email = $user_row['email'] ?? '';

$task_options = [
    'Web Development', 'Software Development', 'Networking & IT Support',
    'Database Administration', 'Cybersecurity', 'Data Science / Analytics',
    'System Analysis & Design', 'Other'
];

$ethiopian_banks = [
    'Commercial Bank of Ethiopia (CBE)',
    'Awash Bank',
    'Dashen Bank',
    'Bank of Abyssinia',
    'Wegagen Bank',
    'United Bank',
    'Nib International Bank',
    'Cooperative Bank of Oromia',
    'Lion International Bank',
    'Zemen Bank',
    'Berhan Bank',
    'Abay Bank',
    'Bunna Bank',
    'Amhara Bank',
    'Tsehay Bank',
    'Other'
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$is_locked) { 
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        $message = 'Security check failed. Please refresh the page and try again.';
        $message_type = 'error';
    } else {
        $org_name        = trim($_POST['org_name'] ?? '');
        $org_address     = trim($_POST['org_address'] ?? '');
        $supervisor_name = trim($_POST['supervisor_name'] ?? '');
        $supervisor_email= trim($_POST['supervisor_email'] ?? '');
        $tasks_performed = trim($_POST['tasks_performed'] ?? '');
        $bank_name       = trim($_POST['bank_name'] ?? '');
        $bank_account    = trim($_POST['bank_account_number'] ?? '');
        $phone           = trim($_POST['phone'] ?? '');
        $email           = trim($_POST['email'] ?? '');

        if ($org_name === '' || $supervisor_name === '' || $tasks_performed === '' || $bank_name === '' || $bank_account === '' || $phone === '') {
            $message = 'Please fill in all required fields, including your TeleBirr phone number.';
            $message_type = 'error';
        } elseif ($supervisor_email !== '' && !filter_var($supervisor_email, FILTER_VALIDATE_EMAIL)) {
            $message = 'Please enter a valid supervisor email address (or leave it blank).';
            $message_type = 'error';
        } elseif (!preg_match('/^[0-9]{8,20}$/', $bank_account)) {
            $message = 'Bank account number must be 8 to 20 digits.';
            $message_type = 'error';
        } elseif (!preg_match('/^(\+?251|0)?[79]\d{8}$/', $phone)) {
            $message = 'Please enter a valid Ethiopian TeleBirr phone number (e.g., 0911234567 or +251911234567).';
            $message_type = 'error';
        } else {
            try {
                $pdo->beginTransaction();

                $token = $existing_return['supervisor_token'] ?? bin2hex(random_bytes(24));

                if ($is_update) {
                    $upd = $pdo->prepare("UPDATE internship_returns SET org_name = ?, org_address = ?, supervisor_name = ?, supervisor_email = ?, tasks_performed = ?, supervisor_token = ? WHERE return_id = ?");
                    $upd->execute([$org_name, $org_address, $supervisor_name, $supervisor_email, $tasks_performed, $token, $existing_return['return_id']]);
                    $success_msg = 'Internship return form updated successfully.';
                } else {
                    $ins = $pdo->prepare("INSERT INTO internship_returns (student_id, org_name, org_address, supervisor_name, supervisor_email, tasks_performed, supervisor_token) VALUES (?, ?, ?, ?, ?, ?, ?)");
                    $ins->execute([$user_id, $org_name, $org_address, $supervisor_name, $supervisor_email, $tasks_performed, $token]);
                    $success_msg = 'Internship return form submitted successfully.';
                }

                $upd_user = $pdo->prepare("UPDATE users SET bank_name = ?, bank_account_number = ?, phone = ?, email = ? WHERE user_id = ?");
                $upd_user->execute([$bank_name, $bank_account, $phone, $email, $user_id]);

                $log_action = $is_update ? 'UPDATE_RETURN_FORM' : 'SUBMIT_RETURN_FORM';
                $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_type, ip_address) VALUES (?, ?, 'internship_return', ?)");
                $log->execute([$user_id, $log_action, $_SERVER['REMOTE_ADDR'] ?? null]);

                // FIX DUPLICATION: Delete old "submitted return form" notifications for this student
                $del_old = $pdo->prepare("DELETE FROM notifications WHERE recipient_id IN (SELECT user_id FROM users WHERE role = 'cs_dept') AND message LIKE ?");
                $del_old->execute(["%$full_name ($inst_id)%return form%"]);

                // Send the new clean notification
                notify_role($pdo, 'cs_dept', "$full_name ($inst_id) " . ($is_update ? "updated" : "submitted") . " their return form. Tasks: $tasks_performed.");

                $pdo->commit();

                flash_set('success', 'Success', $success_msg . ' Please wait for the CS Department to review your submission.');
                
                header('Location: submit_return.php?success=1');
                exit;

            } catch (Exception $e) {
                $pdo->rollBack();
                $message = 'Something went wrong. Please try again.';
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
    <title>Submit Return Form — SIPMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <?php echo notification_css(); ?>
    <style>
        :root { --wcu-navy: #1B3A5C; --wcu-navy-dark: #12283F; --wcu-gold: #D4A017; --wcu-bg: #F7F8FA; --wcu-border: #E5E7EB; }
        body { margin: 0; min-height: 100dvh; background: var(--wcu-bg); font-family: 'Segoe UI', system-ui, sans-serif; }
        .topbar { background: var(--wcu-navy); color: #fff; padding: 12px 0; border-bottom: 3px solid var(--wcu-gold); }
        .topbar-inner { max-width: 900px; margin: 0 auto; padding: 0 20px; display: flex; align-items: center; gap: 14px; }
        .topbar img { height: 44px; width: 44px; object-fit: contain; background: #fff; border-radius: 4px; padding: 3px; }
        .topbar-title { font-size: 15px; font-weight: 600; }
        .topbar-sub { font-size: 12px; opacity: 0.85; }
        .topbar-right { margin-left: auto; display: flex; gap: 10px; align-items: center; font-size: 13px; }
        .topbar-right a { color: #fff; text-decoration: none; border: 1px solid rgba(255,255,255,0.4); padding: 6px 14px; border-radius: 6px; }
        .topbar-right a:hover { background: rgba(255,255,255,0.1); }

        .container-main { max-width: 900px; margin: 30px auto; padding: 0 20px; }
        .page-title { color: var(--wcu-navy); font-weight: 700; font-size: 22px; margin-bottom: 4px; }
        .page-sub { color: #6B7280; font-size: 14px; margin-bottom: 24px; }

        .form-card { background: #fff; border-radius: 12px; padding: 32px; box-shadow: 0 8px 30px rgba(27,58,92,0.06); }
        
        .section-h { color: var(--wcu-navy); font-weight: 700; font-size: 15px; margin-bottom: 16px; padding-bottom: 12px; border-bottom: 1px solid var(--wcu-border); display: flex; align-items: center; gap: 8px; }
        .form-label { font-size: 13px; font-weight: 600; color: #2B3A4A; margin-bottom: 6px; }
        .form-label .req { color: #B42318; }
        .form-control, .form-select { font-size: 15px; padding: 11px 14px; border: 1.5px solid var(--wcu-border); border-radius: 8px; }
        .form-control:focus, .form-select:focus { border-color: var(--wcu-navy); box-shadow: 0 0 0 4px rgba(27,58,92,0.08); }
        .form-control:disabled, .form-select:disabled { background-color: #F3F4F6; cursor: not-allowed; }

        .info-box { background: #EEF3F9; border-left: 4px solid var(--wcu-navy); border-radius: 8px; padding: 16px 20px; margin-bottom: 24px; font-size: 13px; color: #1E40AF; }
        .rejection-box { background: #FEF2F3; border-left: 4px solid #dc3545; border-radius: 8px; padding: 16px 20px; margin-bottom: 24px; font-size: 13px; color: #842029; }
        .lock-box { background: #FFF4DB; border-left: 4px solid #D4A017; border-radius: 8px; padding: 16px 20px; margin-bottom: 24px; font-size: 13px; color: #7A5A00; }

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
            <div class="topbar-sub">Submit Internship Return Form</div>
        </div>
        <div class="topbar-right">
            <a href="dashboard.php"><i class="bi bi-arrow-left"></i> Dashboard</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">

    <div class="page-title"><?php echo $is_update ? 'Return Form' : 'Submit Return Form'; ?></div>
    <div class="page-sub">Provide the details of your internship and your TeleBirr payment account.</div>

    <?php echo flash_render(); ?>

    <?php if ($message): ?>
        <div class="alert <?php echo $message_type === 'success' ? 'alert-success' : 'alert-danger'; ?>" style="font-size:14px;">
            <?php echo htmlspecialchars($message); ?>
        </div>
    <?php endif; ?>

    <?php if ($is_locked): ?>
        <div class="lock-box">
            <strong><i class="bi bi-lock-fill"></i> Form Locked</strong><br>
            Your batch is currently moving through the approval offices. To ensure system integrity, your return form cannot be edited at this time.
        </div>
    <?php endif; ?>

    <?php if ($is_rejected): ?>
        <div class="rejection-box">
            <strong><i class="bi bi-exclamation-triangle-fill"></i> Your previous submission was rejected.</strong><br>
            Reason: <?php echo htmlspecialchars($latest_request['rejection_reason'] ?? 'Not specified'); ?><br>
            Please correct the issue and update your form below.
        </div>
    <?php endif; ?>

    <div class="form-card">
        
        <?php if ($prefilled_from_placement): ?>
            <div class="info-box" style="background: #F0FBF4; border-left-color: #198754; color: #0F5132;">
                <i class="bi bi-check2-circle"></i> <strong>Details pre-filled from your approved placement.</strong>
                We filled in your Organization and Supervisor details from your approved placement. Please edit any field if something has changed.
            </div>
        <?php endif; ?>

        <div class="info-box">
            <i class="bi bi-info-circle-fill"></i> <strong>Note:</strong> The official internship dates (Start/End) will be set by the CS Department when they create your payment batch. You do not need to enter them here.
        </div>

        <form method="POST" action="submit_return.php">
            <?php echo csrf_field(); ?>

            <div class="section-h"><i class="bi bi-building"></i> Organization Details</div>
            
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label class="form-label">Organization Name <span class="req">*</span></label>
                    <input type="text" name="org_name" class="form-control" required placeholder="e.g., Ethio Telecom" value="<?php echo htmlspecialchars($org_name); ?>" <?php echo $is_locked ? 'disabled' : ''; ?>>
                </div>
                <div class="col-md-6">
                    <label class="form-label">Organization Address</label>
                    <input type="text" name="org_address" class="form-control" placeholder="e.g., Hossana, Ethiopia" value="<?php echo htmlspecialchars($org_address); ?>" <?php echo $is_locked ? 'disabled' : ''; ?>>
                </div>
                <div class="col-md-6">
                    <label class="form-label">Supervisor Name <span class="req">*</span></label>
                    <input type="text" name="supervisor_name" class="form-control" required placeholder="e.g., Abebe Kebede" value="<?php echo htmlspecialchars($supervisor_name); ?>" <?php echo $is_locked ? 'disabled' : ''; ?>>
                </div>
                <div class="col-md-6">
                    <label class="form-label">Supervisor Email (Optional)</label>
                    <input type="email" name="supervisor_email" class="form-control" placeholder="supervisor@company.com" value="<?php echo htmlspecialchars($supervisor_email); ?>" <?php echo $is_locked ? 'disabled' : ''; ?>>
                </div>
                <div class="col-md-12">
                    <label class="form-label">Tasks Performed <span class="req">*</span></label>
                    <select name="tasks_performed" class="form-select" required <?php echo $is_locked ? 'disabled' : ''; ?>>
                        <option value="">— Select what you did —</option>
                        <?php foreach ($task_options as $task): ?>
                            <option value="<?php echo htmlspecialchars($task); ?>" <?php echo $tasks_performed === $task ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($task); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="section-h mt-4"><i class="bi bi-bank"></i> Payment Account Details</div>
            
            <div class="row g-3 mb-4">
                <div class="col-md-6">
                    <label class="form-label">TeleBirr Phone Number <span class="req">*</span></label>
                    <input type="text" name="phone" class="form-control" required placeholder="e.g., 0911234567" value="<?php echo htmlspecialchars($phone); ?>" <?php echo $is_locked ? 'disabled' : ''; ?>>
                    <div style="font-size: 11px; color: #6B7280; margin-top: 4px;">Your payment will be sent to this number.</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label">Email Address</label>
                    <input type="email" name="email" class="form-control" placeholder="you@example.com" value="<?php echo htmlspecialchars($email); ?>" <?php echo $is_locked ? 'disabled' : ''; ?>>
                </div>
                <div class="col-md-6">
                    <label class="form-label">Bank Name <span class="req">*</span></label>
                    <select name="bank_name" class="form-select" required <?php echo $is_locked ? 'disabled' : ''; ?>>
                        <option value="">— Select your bank —</option>
                        <?php foreach ($ethiopian_banks as $bank): ?>
                            <option value="<?php echo htmlspecialchars($bank); ?>" <?php echo $bank_name === $bank ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($bank); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label">Account Number <span class="req">*</span></label>
                    <input type="text" name="bank_account_number" class="form-control" required inputmode="numeric" pattern="[0-9]{8,20}" placeholder="Digits only (8-20 chars)" value="<?php echo htmlspecialchars($bank_account); ?>" <?php echo $is_locked ? 'disabled' : ''; ?>>
                </div>
            </div>

            <div style="margin-top:24px;">
                <?php if (!$is_locked): ?>
                    <button type="submit" class="btn-submit">
                        <i class="bi bi-check-circle"></i> <?php echo $is_update ? 'Update Form' : 'Submit Form'; ?>
                    </button>
                <?php endif; ?>
                <a href="dashboard.php" class="btn-back" style="margin-left:8px;">Back to Dashboard</a>
            </div>

        </form>
    </div>

</main>

</body>
</html>