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

// User bank info
$u_stmt = $pdo->prepare("SELECT bank_name, bank_account_number FROM users WHERE user_id = ? LIMIT 1");
$u_stmt->execute([$user_id]);
$user_row = $u_stmt->fetch();
$bank_name    = $user_row['bank_name'] ?? '';
$bank_account = $user_row['bank_account_number'] ?? '';

// Return form
$stmt = $pdo->prepare("SELECT * FROM internship_returns WHERE student_id = ? ORDER BY return_id DESC LIMIT 1");
$stmt->execute([$user_id]);
$my_return = $stmt->fetch();

// Payment request
$stmt = $pdo->prepare("SELECT * FROM payment_requests WHERE student_id = ? ORDER BY request_id DESC LIMIT 1");
$stmt->execute([$user_id]);
$my_request = $stmt->fetch();

// Completion letter
$stmt = $pdo->prepare("SELECT * FROM completion_letters WHERE student_id = ? ORDER BY letter_id DESC LIMIT 1");
$stmt->execute([$user_id]);
$my_letter = $stmt->fetch();

// TeleBirr transaction
$my_txn = null;
if ($my_request) {
    $stmt = $pdo->prepare("SELECT * FROM telebirr_transactions WHERE request_id = ? ORDER BY transaction_id DESC LIMIT 1");
    $stmt->execute([$my_request['request_id']]);
    $my_txn = $stmt->fetch();
}

// Status history
$history = [];
if ($my_request && $my_request['batch_id']) {
    $stmt = $pdo->prepare("
        SELECT h.*, u.full_name AS changed_by_name, u.role AS changed_by_role
        FROM batch_status_history h
        LEFT JOIN users u ON u.user_id = h.changed_by
        WHERE h.batch_id = ?
        ORDER BY h.history_id ASC
    ");
    $stmt->execute([$my_request['batch_id']]);
    $history = $stmt->fetchAll();
}

// ============ FETCH + AUTO-MARK-READ NOTIFICATIONS ============
$notifications = fetch_notifications($pdo, $user_id, 20);

$status_map = [
    'submitted'           => ['Submitted',            '#6B7280', 'Your return form has been submitted. Waiting for the CS Department to process it.'],
    'pending_department'  => ['Pending Department',   '#2563EB', 'The CS Department is preparing your payment batch.'],
    'pending_college'     => ['Pending College',      '#D4A017', 'The College Office is reviewing your request.'],
    'pending_academic_vp' => ['Pending Academic VP',  '#2563EB', 'The Academic VP Office is endorsing your request.'],
    'pending_admin_vp'    => ['Pending Admin VP',     '#2563EB', 'The Administrative VP Office is authorizing your request.'],
    'pending_industrial'  => ['Pending Industrial',   '#EA580C', 'Industrial Linkage is verifying your internship organization.'],
    'pending_finance'     => ['Pending Finance',      '#7C3AED', 'Finance is processing your payment.'],
    'paid'                => ['Paid',                 '#198754', 'Your payment has been processed. Check TeleBirr reference below.'],
    'rejected'            => ['Rejected',             '#dc3545', 'Your request was rejected. See reason below.'],
];

$current_key = 'submitted';
if ($my_request && isset($status_map[$my_request['status']])) {
    $current_key = $my_request['status'];
} elseif ($my_return) {
    $current_key = 'submitted';
}
$current = $status_map[$current_key] ?? ['Not Submitted', '#9CA3AF', 'You have not submitted a return form yet.'];

$workflow = [
    'pending_department'  => 'Department',
    'pending_college'     => 'College',
    'pending_academic_vp' => 'Academic VP',
    'pending_admin_vp'    => 'Admin VP',
    'pending_industrial'  => 'Industrial Linkage',
    'pending_finance'     => 'Finance',
    'paid'                => 'Paid',
];
$workflow_keys = array_keys($workflow);
$current_index = array_search($current_key, $workflow_keys, true);

$history_labels = [
    'pending_college'     => 'Batch created and forwarded to College',
    'pending_academic_vp' => 'Approved by College Office',
    'pending_admin_vp'    => 'Endorsed by Academic VP Office',
    'pending_industrial'  => 'Authorized by Administrative VP Office',
    'pending_finance'     => 'Verified by Industrial Linkage',
    'paid'                => 'Payment completed',
    'rejected'            => 'Rejected',
];

$role_labels_short = [
    'student'            => 'Student',
    'cs_dept'            => 'CS Department',
    'college'            => 'College Office',
    'academic_vp'        => 'Academic VP',
    'admin_vp'           => 'Admin VP',
    'industrial_linkage' => 'Industrial Linkage',
    'finance'            => 'Finance',
    'admin'              => 'Administrator',
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Track Payment Status — SIPMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <?php echo notification_css(); ?>
    <style>
        :root { --wcu-navy: #1B3A5C; --wcu-navy-dark: #12283F; --wcu-gold: #D4A017; --wcu-bg: #F7F8FA; --wcu-border: #E5E7EB; }
        body { margin: 0; min-height: 100dvh; background: var(--wcu-bg); font-family: 'Segoe UI', system-ui, sans-serif; }
        .topbar { background: var(--wcu-navy); color: #fff; padding: 12px 0; border-bottom: 3px solid var(--wcu-gold); }
        .topbar-inner { max-width: 1000px; margin: 0 auto; padding: 0 20px; display: flex; align-items: center; gap: 14px; }
        .topbar img { height: 44px; width: 44px; object-fit: contain; background: #fff; border-radius: 4px; padding: 3px; }
        .topbar-title { font-size: 15px; font-weight: 600; }
        .topbar-sub { font-size: 12px; opacity: 0.85; }
        .topbar-right { margin-left: auto; display: flex; gap: 10px; align-items: center; font-size: 13px; }
        .topbar-right a { color: #fff; text-decoration: none; border: 1px solid rgba(255,255,255,0.4); padding: 6px 14px; border-radius: 6px; }
        .topbar-right a:hover { background: rgba(255,255,255,0.1); }

        .container-main { max-width: 1000px; margin: 30px auto; padding: 0 20px; }
        .page-title { color: var(--wcu-navy); font-weight: 700; font-size: 22px; margin-bottom: 4px; }
        .page-sub { color: #6B7280; font-size: 14px; margin-bottom: 24px; }

        .card-panel { background: #fff; border-radius: 12px; padding: 26px 28px; box-shadow: 0 8px 30px rgba(27,58,92,0.06); margin-bottom: 20px; }
        .card-panel h5 { color: var(--wcu-navy); font-size: 15px; font-weight: 600; margin-bottom: 18px; padding-bottom: 12px; border-bottom: 1px solid var(--wcu-border); display: flex; align-items: center; gap: 8px; }

        .status-banner { background: #fff; border-radius: 12px; padding: 24px 28px; box-shadow: 0 8px 30px rgba(27,58,92,0.06); margin-bottom: 20px; border-left: 6px solid <?php echo $current[1]; ?>; }
        .status-banner .lbl { font-size: 12px; text-transform: uppercase; letter-spacing: 0.5px; color: #6B7280; font-weight: 600; margin-bottom: 6px; }
        .status-banner .val { font-size: 24px; font-weight: 700; color: <?php echo $current[1]; ?>; margin-bottom: 8px; }
        .status-banner .desc { font-size: 14px; color: #4B5563; margin: 0; }

        .timeline { position: relative; padding-left: 4px; }
        .step { display: flex; gap: 16px; align-items: flex-start; padding: 10px 0; position: relative; }
        .step .dot { width: 32px; height: 32px; border-radius: 50%; background: #E5E7EB; color: #9CA3AF; display: flex; align-items: center; justify-content: center; font-size: 14px; font-weight: 700; flex-shrink: 0; z-index: 2; }
        .step.done .dot { background: #198754; color: #fff; }
        .step.current .dot { background: <?php echo $current[1]; ?>; color: #fff; box-shadow: 0 0 0 5px rgba(27,58,92,0.08); }
        .step .label { font-size: 15px; font-weight: 600; color: #374151; }
        .step .sub { font-size: 12px; color: #6B7280; margin-top: 2px; }
        .step.done .label { color: #198754; }
        .step.current .label { color: <?php echo $current[1]; ?>; }
        .timeline::before { content: ""; position: absolute; left: 15px; top: 26px; bottom: 26px; width: 2px; background: #E5E7EB; z-index: 1; }

        .history-list { position: relative; padding-left: 8px; }
        .history-item { display: flex; gap: 16px; padding: 12px 0; position: relative; }
        .history-item .hdot {
            width: 40px; height: 40px; border-radius: 50%;
            background: #EEF3F9; color: var(--wcu-navy);
            display: flex; align-items: center; justify-content: center;
            font-size: 16px; flex-shrink: 0; z-index: 2;
            border: 2px solid #fff; box-shadow: 0 2px 8px rgba(27,58,92,0.1);
        }
        .history-item.paid .hdot { background: #D4F4E0; color: #198754; }
        .history-item.rejected .hdot { background: #F8D7DA; color: #dc3545; }
        .history-item .hcontent { flex: 1; min-width: 0; }
        .history-item .hlabel { font-size: 14px; font-weight: 600; color: #12283F; }
        .history-item .hmeta { font-size: 12px; color: #6B7280; margin-top: 2px; }
        .history-item .hnote { font-size: 13px; color: #4B5563; margin-top: 6px; background: #F4F5F7; padding: 8px 12px; border-radius: 6px; border-left: 3px solid var(--wcu-gold); }
        .history-list::before { content: ""; position: absolute; left: 27px; top: 30px; bottom: 30px; width: 2px; background: #E5E7EB; z-index: 1; }

        .info-row { display: flex; padding: 8px 0; border-bottom: 1px solid var(--wcu-border); font-size: 14px; }
        .info-row:last-child { border-bottom: none; }
        .info-row .k { flex: 0 0 180px; color: #6B7280; font-weight: 600; }
        .info-row .v { color: #374151; word-break: break-word; }

        .badge-soft { font-size: 12px; padding: 4px 12px; border-radius: 20px; font-weight: 600; }
        .badge-soft.ok { background: #D4F4E0; color: #0F5132; }
        .badge-soft.bad { background: #F8D7DA; color: #842029; }

        .empty { text-align: center; padding: 24px; color: #9CA3AF; font-size: 13px; }

        .telebirr-box {
            background: linear-gradient(135deg, #EEF3F9 0%, #DCE6F1 100%);
            border-radius: 10px; padding: 20px;
            display: flex; gap: 16px; align-items: center;
        }
        .telebirr-box .icon { width: 52px; height: 52px; border-radius: 12px; background: var(--wcu-navy); color: #fff; display: flex; align-items: center; justify-content: center; font-size: 26px; flex-shrink: 0; }
        .telebirr-box .ref { font-size: 18px; font-weight: 700; color: var(--wcu-navy); font-family: monospace; }

        .bank-box {
            background: linear-gradient(135deg, #F0FBF4 0%, #E3F6EA 100%);
            border: 1px solid #B7E4C7;
            border-left: 5px solid #198754;
            border-radius: 10px;
            padding: 16px 20px;
            display: flex;
            gap: 16px;
            align-items: center;
        }
        .bank-box.missing {
            background: linear-gradient(135deg, #FFF8E1 0%, #FFFCF0 100%);
            border-color: #FFE69C;
            border-left-color: #D4A017;
        }
        .bank-box .bicon {
            width: 52px; height: 52px; border-radius: 12px;
            background: #fff; color: #198754;
            display: flex; align-items: center; justify-content: center;
            font-size: 26px; flex-shrink: 0;
            box-shadow: 0 2px 8px rgba(25,135,84,0.15);
        }
        .bank-box.missing .bicon { color: #D4A017; box-shadow: 0 2px 8px rgba(212,160,23,0.15); }
        .bank-box .binfo .blabel { font-size: 11px; text-transform: uppercase; letter-spacing: 0.5px; color: #6B7280; font-weight: 700; }
        .bank-box .binfo .bname { font-size: 15px; font-weight: 700; color: #0F5132; margin-top: 2px; }
        .bank-box.missing .binfo .bname { color: #7A5A00; }
        .bank-box .binfo .bnum { font-family: monospace; font-size: 16px; font-weight: 700; color: #0F5132; letter-spacing: 1px; margin-top: 4px; }
        .bank-box.missing .binfo .bnum { color: #7A5A00; }
        .bank-box .binfo .bhint { font-size: 12px; color: #6B7280; margin-top: 4px; }

        @media (max-width: 700px) {
            .info-row { flex-direction: column; }
            .info-row .k { flex: none; margin-bottom: 2px; }
            .topbar-title { font-size: 13px; }
            .topbar-sub { display: none; }
            .card-panel { padding: 20px; }
        }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University — SIPMS</div>
            <div class="topbar-sub">Track Payment Status</div>
        </div>
        <div class="topbar-right">
            <a href="dashboard.php"><i class="bi bi-arrow-left"></i> Dashboard</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">

    <div class="page-title">Payment Status Tracking</div>
    <div class="page-sub">See exactly where your internship payment stands right now.</div>

    <?php echo flash_render(); ?>

    <div class="status-banner">
        <div class="lbl">Current Status</div>
        <div class="val"><?php echo htmlspecialchars($current[0]); ?></div>
        <p class="desc"><?php echo htmlspecialchars($current[2]); ?></p>
    </div>

    <?php if ($my_return): ?>
    <div class="card-panel">
        <h5><i class="bi bi-diagram-3"></i> Approval Workflow</h5>
        <div class="timeline">
            <?php foreach ($workflow as $key => $label): ?>
                <?php
                    $step_class = '';
                    if ($current_index !== false) {
                        $i = array_search($key, $workflow_keys, true);
                        if ($i < $current_index)       $step_class = 'done';
                        elseif ($i === $current_index) $step_class = 'current';
                    }
                ?>
                <div class="step <?php echo $step_class; ?>">
                    <div class="dot"><?php if ($step_class === 'done'): ?><i class="bi bi-check-lg"></i><?php else: ?><?php echo array_search($key, $workflow_keys, true) + 1; ?><?php endif; ?></div>
                    <div>
                        <div class="label"><?php echo htmlspecialchars($label); ?></div>
                        <div class="sub">
                            <?php
                                if ($step_class === 'done')          echo 'Completed';
                                elseif ($step_class === 'current')   echo 'In progress';
                                else                                 echo 'Waiting';
                            ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <?php if (!empty($history)): ?>
    <div class="card-panel">
        <h5><i class="bi bi-clock-history"></i> Full History</h5>
        <div class="history-list">
            <?php foreach ($history as $h): ?>
                <?php
                    $hlabel = $history_labels[$h['status']] ?? ucfirst(str_replace('_', ' ', $h['status']));
                    $hclass = '';
                    if ($h['status'] === 'paid')     $hclass = 'paid';
                    if ($h['status'] === 'rejected') $hclass = 'rejected';
                ?>
                <div class="history-item <?php echo $hclass; ?>">
                    <div class="hdot">
                        <?php if ($h['status'] === 'paid'): ?>
                            <i class="bi bi-check-lg"></i>
                        <?php elseif ($h['status'] === 'rejected'): ?>
                            <i class="bi bi-x-lg"></i>
                        <?php else: ?>
                            <i class="bi bi-check2"></i>
                        <?php endif; ?>
                    </div>
                    <div class="hcontent">
                        <div class="hlabel"><?php echo htmlspecialchars($hlabel); ?></div>
                        <div class="hmeta">
                            <?php echo htmlspecialchars($h['created_at']); ?>
                            <?php if ($h['changed_by_name']): ?>
                                &middot; by <?php echo htmlspecialchars($h['changed_by_name']); ?>
                                (<?php echo htmlspecialchars($role_labels_short[$h['changed_by_role']] ?? $h['changed_by_role']); ?>)
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($h['note'])): ?>
                            <div class="hnote"><?php echo htmlspecialchars($h['note']); ?></div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($my_txn): ?>
    <div class="card-panel">
        <h5><i class="bi bi-phone"></i> TeleBirr Payment Reference</h5>
        <div class="telebirr-box">
            <div class="icon"><i class="bi bi-phone"></i></div>
            <div>
                <div style="font-size:12px;color:#6B7280;text-transform:uppercase;letter-spacing:0.5px;font-weight:600;">Reference Number</div>
                <div class="ref"><?php echo htmlspecialchars($my_txn['reference']); ?></div>
                <div style="font-size:12px;color:#6B7280;margin-top:4px;">
                    Amount: <?php echo htmlspecialchars(number_format((float)$my_txn['amount'], 2)); ?> ETB
                    &middot; Status: <strong><?php echo htmlspecialchars($my_txn['status']); ?></strong>
                    &middot; <?php echo htmlspecialchars($my_txn['processed_at']); ?>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($my_request && $my_request['rejection_reason']): ?>
    <div class="card-panel" style="border-left:5px solid #dc3545;">
        <h5 style="color:#dc3545;"><i class="bi bi-x-circle"></i> Rejection Reason</h5>
        <p style="margin:0;font-size:14px;color:#374151;"><?php echo htmlspecialchars($my_request['rejection_reason']); ?></p>
    </div>
    <?php endif; ?>

    <!-- ============ PAYMENT ACCOUNT ============ -->
    <div class="card-panel">
        <h5><i class="bi bi-bank"></i> Payment Account</h5>

        <?php if (!empty($bank_name) && !empty($bank_account)): ?>
            <div class="bank-box">
                <div class="bicon"><i class="bi bi-bank2"></i></div>
                <div class="binfo">
                    <div class="blabel">Account on file</div>
                    <div class="bname"><?php echo htmlspecialchars($bank_name); ?></div>
                    <div class="bnum"><?php echo htmlspecialchars($bank_account); ?></div>
                    <div class="bhint">Your payment will be sent to this account. Need to change it? Contact the System Administrator.</div>
                </div>
            </div>
        <?php else: ?>
            <div class="bank-box missing">
                <div class="bicon"><i class="bi bi-exclamation-triangle-fill"></i></div>
                <div class="binfo">
                    <div class="blabel">No account on file</div>
                    <div class="bname">You haven't added your bank account yet.</div>
                    <div class="bhint">
                        Go to <a href="submit_return.php" style="color:var(--wcu-navy);font-weight:700;">Submit Return Form</a>
                        to add your bank account. Finance cannot pay you without it.
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <div class="card-panel">
        <h5><i class="bi bi-file-earmark-text"></i> Your Submission</h5>

        <?php if (!$my_return): ?>
            <div class="empty">You have not submitted a return form yet. Go to <a href="submit_return.php">Submit Return Form</a>.</div>
        <?php else: ?>
            <div class="info-row"><div class="k">Organization</div><div class="v"><?php echo htmlspecialchars($my_return['org_name']); ?></div></div>
            <div class="info-row"><div class="k">Address</div><div class="v"><?php echo htmlspecialchars($my_return['org_address'] ?: '—'); ?></div></div>
            <div class="info-row"><div class="k">Supervisor</div><div class="v"><?php echo htmlspecialchars($my_return['supervisor_name']); ?></div></div>
            <div class="info-row"><div class="k">Duration</div><div class="v"><?php echo htmlspecialchars($my_return['start_date']); ?> → <?php echo htmlspecialchars($my_return['end_date']); ?></div></div>
            <div class="info-row"><div class="k">Submitted At</div><div class="v"><?php echo htmlspecialchars($my_return['submitted_at']); ?></div></div>
            <div class="info-row">
                <div class="k">Completion Letter</div>
                <div class="v">
                    <?php if ($my_letter): ?>
                        <span class="badge-soft ok"><i class="bi bi-check-circle"></i> Uploaded — <?php echo htmlspecialchars(basename($my_letter['file_path'])); ?></span>
                    <?php else: ?>
                        <span class="badge-soft bad">Not uploaded</span>
                        &nbsp;<a href="upload_letter.php" style="color:var(--wcu-navy);font-weight:600;text-decoration:none;">Upload now</a>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <div class="card-panel">
        <h5>
            <i class="bi bi-bell-fill"></i> Notifications
            <?php if (count($notifications) > 0): ?>
                <span class="notif-count-badge"><?php echo count($notifications); ?></span>
            <?php endif; ?>
        </h5>
        <?php echo render_notification_feed($notifications); ?>
    </div>

</main>

</body>
</html>