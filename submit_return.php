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

$message = '';
$message_type = '';

// Load current user info (phone + bank)
$u_stmt = $pdo->prepare("SELECT phone, bank_name, bank_account_number FROM users WHERE user_id = ? LIMIT 1");
$u_stmt->execute([$user_id]);
$current_user = $u_stmt->fetch();
$saved_phone        = $current_user['phone'] ?? '';
$saved_bank_name    = $current_user['bank_name'] ?? '';
$saved_bank_account = $current_user['bank_account_number'] ?? '';

// Load latest return form
$stmt_return = $pdo->prepare("SELECT * FROM internship_returns WHERE student_id = ? ORDER BY return_id DESC LIMIT 1");
$stmt_return->execute([$user_id]);
$existing = $stmt_return->fetch();

// Load latest payment request to check rejection
$stmt_req = $pdo->prepare("SELECT * FROM payment_requests WHERE student_id = ? ORDER BY request_id DESC LIMIT 1");
$stmt_req->execute([$user_id]);
$latest_request = $stmt_req->fetch();

$is_rejected = ($latest_request && $latest_request['status'] === 'rejected');
$rejection_reason = $is_rejected ? ($latest_request['rejection_reason'] ?? '') : '';

$can_edit = (!$existing) || $is_rejected;

// Ethiopian banks list
$banks = [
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
    'Other',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $can_edit) {

    // ---------- CSRF CHECK ----------
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        $message = 'Security check failed. Please refresh the page and try again.';
        $message_type = 'error';
    } else {

        $org_name        = trim($_POST['org_name'] ?? '');
        $org_address     = trim($_POST['org_address'] ?? '');
        $supervisor      = trim($_POST['supervisor_name'] ?? '');
        $start_date      = trim($_POST['start_date'] ?? '');
        $end_date        = trim($_POST['end_date'] ?? '');
        $phone           = trim($_POST['phone'] ?? '');
        $bank_name       = trim($_POST['bank_name'] ?? '');
        $bank_account    = trim($_POST['bank_account_number'] ?? '');

        // Normalize phone: strip spaces and dashes
        $phone_clean = preg_replace('/[^0-9+]/', '', $phone);

        if ($org_name === '' || $supervisor === '' || $start_date === '' || $end_date === '') {
            $message = "$full_name, please fill in all required fields — Organization Name, Supervisor, Start Date, and End Date.";
            $message_type = 'error';
        } elseif ($phone_clean === '') {
            $message = "$full_name, your TeleBirr phone number is required. Payments are sent directly to that number.";
            $message_type = 'error';
        } elseif (!preg_match('/^(\+?251|0)?[79]\d{8}$/', $phone_clean)) {
            $message = "$full_name, please enter a valid Ethiopian phone number (e.g., +251911234567 or 0911234567).";
            $message_type = 'error';
        } elseif ($bank_account !== '' && !preg_match('/^[0-9]{8,20}$/', $bank_account)) {
            $message = "$full_name, if you provide a bank account, it must contain 8 to 20 digits only.";
            $message_type = 'error';
        } elseif (strtotime($end_date) < strtotime($start_date)) {
            $message = "$full_name, the end date must be after the start date. Please check your dates.";
            $message_type = 'error';
        } else {
            try {
                $pdo->beginTransaction();

                // Save phone + bank info to users table
                $upd_bank = $pdo->prepare("UPDATE users SET phone = ?, bank_name = ?, bank_account_number = ? WHERE user_id = ?");
                $upd_bank->execute([
                    $phone_clean,
                    ($bank_name !== '' ? $bank_name : null),
                    ($bank_account !== '' ? $bank_account : null),
                    $user_id
                ]);
                $saved_phone        = $phone_clean;
                $saved_bank_name    = $bank_name;
                $saved_bank_account = $bank_account;

                // Save return form
                if ($existing && $is_rejected) {
                    $upd = $pdo->prepare("
                        UPDATE internship_returns
                        SET org_name = ?, org_address = ?, supervisor_name = ?,
                            start_date = ?, end_date = ?, status = 'submitted',
                            submitted_at = NOW()
                        WHERE return_id = ?
                    ");
                    $upd->execute([$org_name, $org_address, $supervisor, $start_date, $end_date, $existing['return_id']]);

                    $action = 'RESUBMIT_RETURN';
                    $success_msg = 'Return form updated and re-submitted successfully! You can now upload a new completion letter.';
                } else {
                    $ins = $pdo->prepare("
                        INSERT INTO internship_returns
                            (student_id, org_name, org_address, supervisor_name, start_date, end_date, status)
                        VALUES (?, ?, ?, ?, ?, ?, 'submitted')
                    ");
                    $ins->execute([$user_id, $org_name, $org_address, $supervisor, $start_date, $end_date]);

                    $action = 'SUBMIT_RETURN';
                    $success_msg = 'Return form submitted successfully! You can now upload your completion letter.';
                }

                $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_type, ip_address) VALUES (?, ?, 'internship_return', ?)");
                $log->execute([$user_id, $action, $_SERVER['REMOTE_ADDR'] ?? null]);

                if ($is_rejected) {
                    notify_role($pdo, 'cs_dept', "$full_name ($inst_id) re-submitted their return form (corrected after rejection).");
                } else {
                    notify_role(
                        $pdo,
                        'cs_dept',
                        "⚠ $full_name ($inst_id) submitted their return form but has NOT uploaded a completion letter yet. They cannot be batched until they upload it."
                    );
                }

                $pdo->commit();

                $message = $success_msg;
                $message_type = 'success';

                // Reload
                $stmt_return->execute([$user_id]);
                $existing = $stmt_return->fetch();
                $can_edit = false;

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

        .rejection-banner {
            background: #FFF0F1;
            border-left: 5px solid #dc3545;
            border-radius: 10px;
            padding: 16px 20px;
            margin-bottom: 20px;
        }
        .rejection-banner h6 { color: #842029; font-weight: 700; font-size: 15px; margin-bottom: 8px; }
        .rejection-banner p { font-size: 14px; color: #5B2A2E; margin: 0; }

        .form-card { background: #fff; border-radius: 12px; padding: 32px; box-shadow: 0 8px 30px rgba(27,58,92,0.06); margin-bottom: 20px; }
        .form-card .section-title {
            color: var(--wcu-navy); font-weight: 700; font-size: 15px;
            margin-bottom: 18px; padding-bottom: 12px;
            border-bottom: 1px solid var(--wcu-border);
            display: flex; align-items: center; gap: 8px;
        }
        .form-label { font-size: 13px; font-weight: 600; color: #2B3A4A; margin-bottom: 6px; }
        .form-label .req { color: #B42318; }
        .form-label .opt { color: #9CA3AF; font-weight: 500; font-size: 12px; }
        .form-control, .form-select { font-size: 15px; padding: 12px 14px; border: 1.5px solid var(--wcu-border); border-radius: 8px; }
        .form-control:focus, .form-select:focus { border-color: var(--wcu-navy); box-shadow: 0 0 0 4px rgba(27,58,92,0.08); }
        .hint-line { font-size: 12px; color: #6B7280; margin-top: 5px; }

        .primary-box {
            background: linear-gradient(135deg, #F0FBF4 0%, #E3F6EA 100%);
            border-left: 5px solid #198754;
            border-radius: 10px;
            padding: 14px 18px;
            font-size: 13px;
            color: #0F5132;
            margin-bottom: 18px;
        }
        .primary-box i { color: #198754; margin-right: 4px; }

        .bank-box {
            background: #F4F5F7;
            border-left: 5px solid #9CA3AF;
            border-radius: 10px;
            padding: 14px 18px;
            font-size: 13px;
            color: #4B5563;
            margin-bottom: 18px;
        }
        .bank-box i { color: #6B7280; margin-right: 4px; }

        .btn-submit { background: var(--wcu-navy); color: #fff; border: none; padding: 14px 28px; border-radius: 10px; font-weight: 600; font-size: 15px; min-height: 52px; }
        .btn-submit:hover { background: var(--wcu-navy-dark); color: #fff; }
        .btn-back { background: #fff; color: var(--wcu-navy); border: 1.5px solid var(--wcu-border); padding: 14px 22px; border-radius: 10px; font-weight: 600; text-decoration: none; display: inline-block; min-height: 52px; line-height: 22px; }
        .btn-back:hover { background: #F4F5F7; color: var(--wcu-navy); }

        .readonly-info { background: #F4F5F7; border-left: 4px solid var(--wcu-gold); padding: 16px 20px; border-radius: 6px; margin-bottom: 24px; }
        .readonly-info h6 { color: var(--wcu-navy); font-weight: 600; margin-bottom: 12px; font-size: 14px; }
        .readonly-info .row-item { font-size: 14px; margin-bottom: 6px; color: #374151; }
        .readonly-info .row-item strong { color: var(--wcu-navy); display: inline-block; min-width: 170px; }
        .readonly-info .highlight-line {
            background: #fff;
            border: 1px solid var(--wcu-border);
            border-radius: 8px;
            padding: 12px 14px;
            margin-top: 10px;
        }
        .readonly-info .highlight-line .lbl { font-size: 11px; color: #6B7280; text-transform: uppercase; letter-spacing: 0.4px; font-weight: 700; }
        .readonly-info .highlight-line .val { font-family: monospace; font-weight: 700; font-size: 15px; margin-top: 3px; }
        .readonly-info .highlight-line.green { background: #F0FBF4; border-color: #B7E4C7; }
        .readonly-info .highlight-line.green .val { color: #0F5132; }
        .readonly-info .highlight-line.grey { background: #F4F5F7; }
        .readonly-info .highlight-line.grey .val { color: #6B7280; }

        @media (max-width: 700px) { .form-card { padding: 22px 18px; } .topbar-title { font-size: 13px; } .topbar-sub { display: none; } }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University — SIPMS</div>
            <div class="topbar-sub">Submit Internship Return</div>
        </div>
        <div class="topbar-right">
            <a href="dashboard.php"><i class="bi bi-arrow-left"></i> Back</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">

    <div class="page-title">Internship Return Form</div>
    <div class="page-sub">Provide details about your completed internship and your TeleBirr payment number.</div>

    <?php if ($message): ?>
        <div class="alert <?php echo $message_type === 'success' ? 'alert-success' : 'alert-danger'; ?>" style="font-size:14px;">
            <?php echo htmlspecialchars($message); ?>
        </div>
    <?php endif; ?>

    <?php if ($is_rejected && $existing): ?>
        <div class="rejection-banner">
            <h6><i class="bi bi-exclamation-triangle-fill"></i> Your previous submission was rejected</h6>
            <p><strong>Reason:</strong> <?php echo htmlspecialchars($rejection_reason ?: 'Not specified'); ?></p>
            <p style="margin-top:8px;">Please correct the information below and re-submit.</p>
        </div>
    <?php endif; ?>

    <?php if ($can_edit): ?>

        <form method="POST" action="submit_return.php">
            <?php echo csrf_field(); ?>

            <!-- ============ SECTION 1: INTERNSHIP DETAILS ============ -->
            <div class="form-card">
                <div class="section-title">
                    <i class="bi bi-briefcase"></i> Internship Details
                </div>

                <div class="mb-3">
                    <label class="form-label">Organization Name <span class="req">*</span></label>
                    <input type="text" name="org_name" class="form-control" required
                           placeholder="e.g., Hadiya Zone Government Office"
                           value="<?php echo htmlspecialchars($existing['org_name'] ?? ''); ?>">
                </div>

                <div class="mb-3">
                    <label class="form-label">Organization Address</label>
                    <input type="text" name="org_address" class="form-control"
                           placeholder="e.g., Hadiya, Hossana"
                           value="<?php echo htmlspecialchars($existing['org_address'] ?? ''); ?>">
                </div>

                <div class="mb-3">
                    <label class="form-label">Supervisor Name <span class="req">*</span></label>
                    <input type="text" name="supervisor_name" class="form-control" required
                           placeholder="e.g., Temesgen Wolde"
                           value="<?php echo htmlspecialchars($existing['supervisor_name'] ?? ''); ?>">
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">Start Date <span class="req">*</span></label>
                        <input type="date" name="start_date" class="form-control" required
                               value="<?php echo htmlspecialchars($existing['start_date'] ?? ''); ?>">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">End Date <span class="req">*</span></label>
                        <input type="date" name="end_date" class="form-control" required
                               value="<?php echo htmlspecialchars($existing['end_date'] ?? ''); ?>">
                    </div>
                </div>
            </div>

            <!-- ============ SECTION 2: PAYMENT DESTINATION ============ -->
            <div class="form-card">
                <div class="section-title">
                    <i class="bi bi-phone"></i> Payment Destination
                </div>

                <div class="primary-box">
                    <i class="bi bi-info-circle-fill"></i>
                    <strong>TeleBirr phone number is required.</strong>
                    Your internship payment will be sent to this phone number. Make sure it is correct.
                </div>

                <div class="mb-3">
                    <label class="form-label">TeleBirr Phone Number <span class="req">*</span></label>
                    <input type="tel" name="phone" class="form-control" required
                           placeholder="e.g., +251911234567 or 0911234567"
                           value="<?php echo htmlspecialchars($saved_phone); ?>">
                    <div class="hint-line">Ethiopian format: +251 9XX XXX XXX or 09XX XXX XXX</div>
                </div>

                <div class="bank-box">
                    <i class="bi bi-info-circle"></i>
                    <strong>Bank account (optional):</strong>
                    You can provide your bank account for reference, but TeleBirr payments go directly to your phone number.
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">Bank Name <span class="opt">(optional)</span></label>
                        <select name="bank_name" class="form-select">
                            <option value="">— None —</option>
                            <?php foreach ($banks as $b): ?>
                                <option value="<?php echo htmlspecialchars($b); ?>"
                                    <?php echo ($saved_bank_name === $b) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($b); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">Account Number <span class="opt">(optional)</span></label>
                        <input type="text" name="bank_account_number" class="form-control"
                               inputmode="numeric" pattern="[0-9]{8,20}"
                               placeholder="Digits only, 8–20 chars"
                               value="<?php echo htmlspecialchars($saved_bank_account); ?>">
                        <div class="hint-line">If provided, must be 8–20 digits.</div>
                    </div>
                </div>
            </div>

            <!-- ============ SUBMIT ============ -->
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <button type="submit" class="btn-submit">
                    <i class="bi bi-send"></i>
                    <?php echo ($existing && $is_rejected) ? 'Update &amp; Re-submit' : 'Submit Return Form'; ?>
                </button>
                <a href="dashboard.php" class="btn-back">Cancel</a>
            </div>

        </form>

    <?php else: ?>

        <div class="form-card">
            <div class="readonly-info">
                <h6><i class="bi bi-check-circle-fill" style="color:#198754;"></i> Return form submitted</h6>
                <div class="row-item"><strong>Organization:</strong> <?php echo htmlspecialchars($existing['org_name']); ?></div>
                <div class="row-item"><strong>Address:</strong> <?php echo htmlspecialchars($existing['org_address'] ?: '—'); ?></div>
                <div class="row-item"><strong>Supervisor:</strong> <?php echo htmlspecialchars($existing['supervisor_name']); ?></div>
                <div class="row-item"><strong>Duration:</strong> <?php echo htmlspecialchars($existing['start_date']); ?> → <?php echo htmlspecialchars($existing['end_date']); ?></div>
                <div class="row-item"><strong>Status:</strong> <?php echo htmlspecialchars($existing['status']); ?></div>
                <div class="row-item"><strong>Submitted:</strong> <?php echo htmlspecialchars($existing['submitted_at']); ?></div>

                <div class="highlight-line green">
                    <div class="lbl">TeleBirr Payment Number</div>
                    <div class="val"><?php echo htmlspecialchars($saved_phone ?: 'Not set'); ?></div>
                </div>

                <?php if (!empty($saved_bank_name) || !empty($saved_bank_account)): ?>
                    <div class="highlight-line grey" style="margin-top:10px;">
                        <div class="lbl">Bank Account (optional)</div>
                        <div class="val"><?php echo htmlspecialchars($saved_bank_name ?: '—'); ?> · <?php echo htmlspecialchars($saved_bank_account ?: '—'); ?></div>
                    </div>
                <?php endif; ?>

                <div style="font-size:12px;color:#6B7280;margin-top:8px;">
                    Need to change your payment number? Contact the System Administrator.
                </div>
            </div>

            <p style="font-size:14px;color:#6B7280;margin-bottom:20px;">You can now upload your completion letter if you haven't done so yet.</p>
            <a href="upload_letter.php" class="btn-submit" style="text-decoration:none;display:inline-block;"><i class="bi bi-cloud-upload"></i> Continue to Upload Letter</a>
            <a href="dashboard.php" class="btn-back">Back to Dashboard</a>
        </div>

    <?php endif; ?>

</main>

</body>
</html>