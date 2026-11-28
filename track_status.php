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

// Build a keyed history map for easy lookup
$history_map = [];
foreach ($history as $h) {
    $history_map[$h['status']] = $h;
}

// Fetch notifications
$notifications = fetch_notifications($pdo, $user_id, 20);

// Determine current overall status
$current_status = $my_request['status'] ?? ($my_return ? 'submitted' : 'not_submitted');
$is_rejected = ($current_status === 'rejected');

// Define the steps for the visual timeline
$timeline = [
    [
        'key' => 'submitted',
        'title' => 'Return Form Submitted',
        'icon' => 'bi-file-earmark-text',
        'desc' => 'Your internship details are saved in the system.',
        'time' => $my_return['submitted_at'] ?? null,
        'actor' => null,
        'note' => null
    ],
    [
        'key' => 'letter',
        'title' => 'Completion Letter Uploaded',
        'icon' => 'bi-cloud-arrow-up',
        'desc' => 'Your official letter is uploaded for review.',
        'time' => $my_letter['uploaded_at'] ?? null,
        'actor' => null,
        'note' => null
    ],
    [
        'key' => 'pending_college',
        'title' => 'CS Department Review',
        'icon' => 'bi-people',
        'desc' => 'The CS Department reviews your documents and prepares your payment batch.',
        'time' => $history_map['pending_college']['created_at'] ?? null,
        'actor' => $history_map['pending_college']['changed_by_name'] ?? null,
        'note' => null
    ],
    [
        'key' => 'pending_academic_vp',
        'title' => 'College Office Review',
        'icon' => 'bi-building',
        'desc' => 'The College Office reviews and approves the batch.',
        'time' => $history_map['pending_academic_vp']['created_at'] ?? null,
        'actor' => $history_map['pending_academic_vp']['changed_by_name'] ?? null,
        'note' => null
    ],
    [
        'key' => 'pending_admin_vp',
        'title' => 'Academic VP Endorsement',
        'icon' => 'bi-mortarboard',
        'desc' => 'The Academic VP Office endorses the batch.',
        'time' => $history_map['pending_admin_vp']['created_at'] ?? null,
        'actor' => $history_map['pending_admin_vp']['changed_by_name'] ?? null,
        'note' => null
    ],
    [
        'key' => 'pending_industrial',
        'title' => 'Administrative VP Authorization',
        'icon' => 'bi-briefcase',
        'desc' => 'The Administrative VP authorizes the payment.',
        'time' => $history_map['pending_industrial']['created_at'] ?? null,
        'actor' => $history_map['pending_industrial']['changed_by_name'] ?? null,
        'note' => null
    ],
    [
        'key' => 'pending_finance',
        'title' => 'Industrial Linkage Verification',
        'icon' => 'bi-diagram-3',
        'desc' => 'Industrial Linkage verifies your internship organization.',
        'time' => $history_map['pending_finance']['created_at'] ?? null,
        'actor' => $history_map['pending_finance']['changed_by_name'] ?? null,
        'note' => null
    ],
    [
        'key' => 'paid',
        'title' => 'Finance Payment',
        'icon' => 'bi-cash-coin',
        'desc' => 'Your payment is processed via TeleBirr.',
        'time' => $my_txn['processed_at'] ?? null,
        'actor' => $history_map['paid']['changed_by_name'] ?? null,
        'note' => null,
        'txn'  => $my_txn
    ]
];

// =========================================================
// FIXED LOGIC: Accurately Determine the Current Step Index
// =========================================================
$rejected_step_index = -1;

if ($is_rejected) {
    // Find where the rejection happened
    foreach ($timeline as $index => $step) {
        if ($step['time']) {
            $rejected_step_index = $index + 1; // The rejection happens at the NEXT step
        }
    }
    if ($rejected_step_index === -1) $rejected_step_index = 0;
    if ($rejected_step_index > count($timeline) - 1) $rejected_step_index = count($timeline) - 1;
} else {
    // Calculate current step normally
    $current_step_index = 0; // Default: waiting for return form

    if ($my_return) {
        $current_step_index = 1; // Return form done, waiting for letter
        if ($my_letter) {
            $current_step_index = 2; // Letter done, waiting for CS to create batch
        }
    }

    if ($my_request) {
        // If the student is in a batch, map the status to the timeline index correctly
        $status_map_to_index = [
            'pending_college'    => 3, // CS is done, waiting for College
            'pending_academic_vp'=> 4, // College is done, waiting for Acad VP
            'pending_admin_vp'   => 5, // Acad VP is done, waiting for Admin VP
            'pending_industrial' => 6, // Admin VP is done, waiting for Industrial
            'pending_finance'    => 7, // Industrial is done, waiting for Finance
            'paid'               => 8  // All done
        ];
        
        if (isset($status_map_to_index[$current_status])) {
            $current_step_index = $status_map_to_index[$current_status];
        }
    }
}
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

        .container-main { max-width: 900px; margin: 30px auto; padding: 0 20px; }
        .page-title { color: var(--wcu-navy); font-weight: 700; font-size: 22px; margin-bottom: 4px; }
        .page-sub { color: #6B7280; font-size: 14px; margin-bottom: 24px; }

        .card-panel { background: #fff; border-radius: 16px; padding: 32px 28px; box-shadow: 0 10px 40px rgba(27,58,92,0.06); margin-bottom: 24px; }
        .card-panel h5 { color: var(--wcu-navy); font-size: 16px; font-weight: 700; margin-bottom: 24px; padding-bottom: 14px; border-bottom: 1px solid var(--wcu-border); display: flex; align-items: center; gap: 10px; }

        /* ================= ULTIMATE TIMELINE ================= */
        .timeline-wrap { position: relative; padding-left: 10px; }
        
        .timeline-item { display: flex; gap: 20px; position: relative; padding-bottom: 30px; }
        .timeline-item:last-child { padding-bottom: 0; }
        
        /* The vertical line */
        .timeline-item::before {
            content: "";
            position: absolute;
            left: 23px; top: 36px; bottom: -6px;
            width: 2px;
            background: #E5E7EB;
            z-index: 1;
            transition: background 0.3s;
        }
        .timeline-item:last-child::before { display: none; }
        
        /* State-specific lines */
        .timeline-item.done::before { background: #10B981; }
        .timeline-item.rejected::before { background: #EF4444; }
        .timeline-item.skipped::before { background: repeating-linear-gradient(to bottom, #D1D5DB 0, #D1D5DB 4px, transparent 4px, transparent 8px); }

        /* The Icon Circle */
        .tl-icon {
            width: 48px; height: 48px;
            border-radius: 50%;
            background: #F3F4F6;
            color: #9CA3AF;
            display: flex; align-items: center; justify-content: center;
            font-size: 20px;
            flex-shrink: 0;
            z-index: 2;
            border: 3px solid #fff;
            box-shadow: 0 4px 10px rgba(0,0,0,0.05);
            transition: all 0.3s;
        }
        .timeline-item.done .tl-icon { background: #10B981; color: #fff; box-shadow: 0 4px 14px rgba(16,185,129,0.3); }
        .timeline-item.active .tl-icon { background: #3B82F6; color: #fff; box-shadow: 0 0 0 5px rgba(59,130,246,0.2); animation: pulseActive 2s infinite; }
        .timeline-item.rejected .tl-icon { background: #EF4444; color: #fff; box-shadow: 0 4px 14px rgba(239,68,68,0.3); }
        
        @keyframes pulseActive {
            0%, 100% { box-shadow: 0 0 0 5px rgba(59,130,246,0.2); }
            50% { box-shadow: 0 0 0 10px rgba(59,130,246,0.05); }
        }

        /* The Content Card */
        .tl-content { flex: 1; padding-top: 4px; }
        .tl-title { font-size: 15px; font-weight: 700; color: #374151; margin-bottom: 4px; }
        .timeline-item.done .tl-title { color: #065F46; }
        .timeline-item.active .tl-title { color: #1E40AF; }
        .timeline-item.rejected .tl-title { color: #991B1B; }
        
        .tl-desc { font-size: 13px; color: #6B7280; line-height: 1.5; }
        
        .tl-meta {
            margin-top: 8px;
            background: #F9FAFB;
            border: 1px solid #E5E7EB;
            border-radius: 8px;
            padding: 8px 12px;
            font-size: 12px;
            color: #4B5563;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .tl-meta i { color: #9CA3AF; }
        
        /* Rejection Box inside the timeline */
        .rejection-box {
            margin-top: 12px;
            background: #FEF2F2;
            border-left: 4px solid #EF4444;
            padding: 12px 16px;
            border-radius: 6px;
            font-size: 13px;
            color: #7F1D1D;
        }
        .rejection-box strong { color: #991B1B; display: block; margin-bottom: 4px; }

        /* Skipped Step */
        .timeline-item.skipped { opacity: 0.5; }
        .timeline-item.skipped .tl-title { color: #9CA3AF; }

        /* TeleBirr Box inside timeline */
        .telebirr-mini {
            margin-top: 12px;
            background: linear-gradient(135deg, #EEF3F9 0%, #DCE6F1 100%);
            border-radius: 10px; padding: 14px 18px;
            display: flex; gap: 14px; align-items: center; justify-content: space-between;
            flex-wrap: wrap;
        }
        .telebirr-mini .ref { font-family: monospace; font-size: 16px; font-weight: 700; color: var(--wcu-navy); }
        
        .btn-pdf {
            background: #dc3545; color: #fff; border: none; padding: 8px 16px;
            border-radius: 8px; font-weight: 600; font-size: 12px; text-decoration: none;
            display: inline-flex; align-items: center; gap: 6px; transition: background 0.15s;
        }
        .btn-pdf:hover { background: #b02a37; color: #fff; }

        /* Other standard cards */
        .info-row { display: flex; padding: 10px 0; border-bottom: 1px solid var(--wcu-border); font-size: 14px; }
        .info-row:last-child { border-bottom: none; }
        .info-row .k { flex: 0 0 180px; color: #6B7280; font-weight: 600; }
        .info-row .v { color: #374151; word-break: break-word; font-weight: 600; }
        
        .bank-box { background: linear-gradient(135deg, #F0FBF4 0%, #E3F6EA 100%); border: 1px solid #B7E4C7; border-left: 5px solid #198754; border-radius: 10px; padding: 16px 20px; display: flex; gap: 16px; align-items: center; }
        .bank-box.missing { background: linear-gradient(135deg, #FFF8E1 0%, #FFFCF0 100%); border-color: #FFE69C; border-left-color: #D4A017; }
        .bank-box .bicon { width: 52px; height: 52px; border-radius: 12px; background: #fff; color: #198754; display: flex; align-items: center; justify-content: center; font-size: 26px; flex-shrink: 0; box-shadow: 0 2px 8px rgba(25,135,84,0.15); }
        .bank-box.missing .bicon { color: #D4A017; box-shadow: 0 2px 8px rgba(212,160,23,0.15); }
        .bank-box .binfo .blabel { font-size: 11px; text-transform: uppercase; letter-spacing: 0.5px; color: #6B7280; font-weight: 700; }
        .bank-box .binfo .bname { font-size: 15px; font-weight: 700; color: #0F5132; margin-top: 2px; }
        .bank-box.missing .binfo .bname { color: #7A5A00; }
        .bank-box .binfo .bnum { font-family: monospace; font-size: 16px; font-weight: 700; color: #0F5132; letter-spacing: 1px; margin-top: 4px; }

        @media (max-width: 700px) {
            .info-row { flex-direction: column; }
            .info-row .k { flex: none; margin-bottom: 2px; }
            .topbar-title { font-size: 13px; }
            .topbar-sub { display: none; }
            .card-panel { padding: 20px; }
            .timeline-item { gap: 14px; }
            .tl-icon { width: 40px; height: 40px; font-size: 16px; }
            .timeline-item::before { left: 19px; top: 30px; }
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

    <!-- ================= THE ULTIMATE TIMELINE ================= -->
    <div class="card-panel">
        <h5><i class="bi bi-signpost-split-fill"></i> Your Payment Journey</h5>
        
        <div class="timeline-wrap">
            <?php foreach ($timeline as $index => $step): ?>
                <?php
                    // Determine step class
                    $step_class = 'pending';
                    
                    if ($is_rejected) {
                        if ($index < $rejected_step_index) {
                            $step_class = 'done';
                        } elseif ($index === $rejected_step_index) {
                            $step_class = 'rejected';
                        } else {
                            $step_class = 'skipped';
                        }
                    } else {
                        if ($current_status === 'paid') {
                            $step_class = 'done';
                        } elseif ($index < $current_step_index) {
                            $step_class = 'done';
                        } elseif ($index === $current_step_index) {
                            $step_class = 'active';
                        }
                    }

                    // Dynamic Text Logic for the CS Step (if waiting)
                    $step_title = $step['title'];
                    $step_desc = $step['desc'];
                    if ($step['key'] === 'pending_college' && !$my_request && !$is_rejected) {
                        $step_title = 'Waiting for CS Department';
                        $step_desc = 'Your documents are complete. Waiting for the CS Department to review and create a payment batch.';
                    }
                ?>
                
                <div class="timeline-item <?php echo $step_class; ?>">
                    <!-- Icon -->
                    <div class="tl-icon">
                        <?php if ($step_class === 'done'): ?>
                            <i class="bi bi-check-lg"></i>
                        <?php elseif ($step_class === 'rejected'): ?>
                            <i class="bi bi-x-lg"></i>
                        <?php elseif ($step_class === 'skipped'): ?>
                            <i class="bi bi-dash"></i>
                        <?php else: ?>
                            <i class="bi <?php echo $step['icon']; ?>"></i>
                        <?php endif; ?>
                    </div>

                    <!-- Content -->
                    <div class="tl-content">
                        <div class="tl-title"><?php echo htmlspecialchars($step_title); ?></div>
                        <div class="tl-desc"><?php echo htmlspecialchars($step_desc); ?></div>

                        <!-- Meta Data (Time / Actor) -->
                        <?php if ($step['time'] || $step['actor']): ?>
                            <div class="tl-meta">
                                <?php if ($step['time']): ?>
                                    <span><i class="bi bi-clock"></i> <?php echo date('M j, Y · g:i A', strtotime($step['time'])); ?></span>
                                <?php endif; ?>
                                <?php if ($step['actor']): ?>
                                    <span><i class="bi bi-person-badge"></i> <?php echo htmlspecialchars($step['actor']); ?></span>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>

                        <!-- Rejection Box -->
                        <?php if ($step_class === 'rejected'): ?>
                            <div class="rejection-box">
                                <strong><i class="bi bi-exclamation-octagon-fill"></i> Rejected Here</strong>
                                <?php echo htmlspecialchars($history_map['rejected']['note'] ?? $my_request['rejection_reason'] ?? 'Please contact the office for more details.'); ?>
                            </div>
                        <?php endif; ?>

                        <!-- TeleBirr Download Box -->
                        <?php if ($step_class === 'done' && $step['key'] === 'paid' && $my_txn): ?>
                            <div class="telebirr-mini">
                                <div>
                                    <div style="font-size:11px; color:#6B7280; text-transform:uppercase; font-weight:700;">TeleBirr Reference</div>
                                    <div class="ref"><?php echo htmlspecialchars($my_txn['reference']); ?></div>
                                </div>
                                <a href="download_receipt.php?ref=<?php echo urlencode($my_txn['reference']); ?>" class="btn-pdf">
                                    <i class="bi bi-file-earmark-pdf"></i> Download PDF
                                </a>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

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
                    <div style="font-size:12px;color:#6B7280;margin-top:4px;">Need to change it? Contact the System Administrator.</div>
                </div>
            </div>
        <?php else: ?>
            <div class="bank-box missing">
                <div class="bicon"><i class="bi bi-exclamation-triangle-fill"></i></div>
                <div class="binfo">
                    <div class="blabel">No account on file</div>
                    <div class="bname">You haven't added your bank account yet.</div>
                    <div style="font-size:12px;color:#6B7280;margin-top:4px;">
                        Go to <a href="submit_return.php" style="color:var(--wcu-navy);font-weight:700;">Submit Return Form</a> to add your bank account.
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <!-- ============ SUBMISSION DETAILS ============ -->
    <?php if ($my_return): ?>
    <div class="card-panel">
        <h5><i class="bi bi-file-earmark-text"></i> Your Submission Details</h5>
        <div class="info-row"><div class="k">Organization</div><div class="v"><?php echo htmlspecialchars($my_return['org_name']); ?></div></div>
        <div class="info-row"><div class="k">Address</div><div class="v"><?php echo htmlspecialchars($my_return['org_address'] ?: '—'); ?></div></div>
        <div class="info-row"><div class="k">Supervisor</div><div class="v"><?php echo htmlspecialchars($my_return['supervisor_name']); ?></div></div>
        <div class="info-row"><div class="k">Duration</div><div class="v"><?php echo htmlspecialchars($my_return['start_date'] ?? '—'); ?> → <?php echo htmlspecialchars($my_return['end_date'] ?? '—'); ?></div></div>
        <div class="info-row">
            <div class="k">Completion Letter</div>
            <div class="v">
                <?php if ($my_letter): ?>
                    <span style="color:#198754;"><i class="bi bi-check-circle-fill"></i> Uploaded</span>
                <?php else: ?>
                    <span style="color:#dc3545;"><i class="bi bi-x-circle-fill"></i> Not uploaded</span>
                    &nbsp;<a href="upload_letter.php" style="color:var(--wcu-navy);font-weight:600;">Upload now</a>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ============ NOTIFICATIONS ============ -->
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