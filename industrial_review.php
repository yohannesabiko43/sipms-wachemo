<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if ($_SESSION['role'] !== 'industrial_linkage') {
    header('Location: dashboard.php');
    exit;
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

$user_id   = (int)$_SESSION['user_id'];
$full_name = $_SESSION['full_name'];

// ---------- CSRF PROTECTION ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        flash_set('error', 'Security check failed', 'The review request was blocked. Please try again.');
        header('Location: industrial.php');
        exit;
    }
} else {
    if (!csrf_verify($_GET['token'] ?? '')) {
        flash_set('error', 'Security check failed', 'The link you followed is invalid or expired.');
        header('Location: industrial.php');
        exit;
    }
}

$batch_id = (int)($_GET['id'] ?? $_POST['batch_id'] ?? 0);
if ($batch_id <= 0) {
    header('Location: industrial.php');
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM payment_batches WHERE batch_id = ? LIMIT 1");
$stmt->execute([$batch_id]);
$batch = $stmt->fetch();

if (!$batch) {
    header('Location: industrial.php');
    exit;
}

$message = '';
$message_type = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $batch['status'] === 'pending_industrial') {
    $action  = $_POST['action'] ?? '';
    $comment = trim($_POST['comment'] ?? '');

    if (!in_array($action, ['approve', 'reject'], true)) {
        $message = 'Invalid action.';
        $message_type = 'error';
    } elseif ($action === 'reject' && $comment === '') {
        $message = 'Please provide a reason for rejection.';
        $message_type = 'error';
    } else {
        try {
            $pdo->beginTransaction();

            if ($action === 'approve') {
                $new_status = 'pending_finance';
                $batch_status = 'pending_finance';
                $notif_msg = "Your payment request in batch '{$batch['batch_name']}' has been verified by Industrial Linkage and forwarded to the Finance Office.";
                $log_action = 'INDUSTRIAL_APPROVE_BATCH';
                $history_note = 'Verified by Industrial Linkage';
            } else {
                $new_status = 'rejected';
                $batch_status = 'rejected';
                $notif_msg = "Your payment request in batch '{$batch['batch_name']}' was rejected by Industrial Linkage. Reason: $comment";
                $log_action = 'INDUSTRIAL_REJECT_BATCH';
                $history_note = "Rejected by Industrial Linkage. Reason: $comment";
            }

            $upd = $pdo->prepare("UPDATE payment_batches SET status = ? WHERE batch_id = ?");
            $upd->execute([$batch_status, $batch_id]);

            if ($action === 'approve') {
                $upd = $pdo->prepare("UPDATE payment_requests SET status = ? WHERE batch_id = ?");
                $upd->execute([$new_status, $batch_id]);
            } else {
                $upd = $pdo->prepare("UPDATE payment_requests SET status = 'rejected', rejection_reason = ? WHERE batch_id = ?");
                $upd->execute([$comment, $batch_id]);
            }

            $hist = $pdo->prepare("INSERT INTO batch_status_history (batch_id, status, changed_by, note) VALUES (?, ?, ?, ?)");
            $hist->execute([$batch_id, $batch_status, $user_id, $history_note]);

            $studs = $pdo->prepare("
                SELECT pr.student_id, u.full_name AS student_name, u.institution_id
                FROM payment_requests pr
                INNER JOIN users u ON u.user_id = pr.student_id
                WHERE pr.batch_id = ?
                ORDER BY u.full_name ASC
            ");
            $studs->execute([$batch_id]);
            $student_rows = $studs->fetchAll();

            $notif = $pdo->prepare("INSERT INTO notifications (recipient_id, message, type) VALUES (?, ?, 'info')");
            foreach ($student_rows as $s) {
                $notif->execute([(int)$s['student_id'], $notif_msg]);
            }

            $student_lines = [];
            foreach ($student_rows as $s) {
                $student_lines[] = $s['student_name'] . ' (' . $s['institution_id'] . ')';
            }
            $student_names_str = implode(', ', $student_lines);
            $student_count = count($student_rows);

            if ($action === 'approve') {
                notify_role($pdo, 'finance', "Batch '{$batch['batch_name']}' ({$student_count} student" . ($student_count != 1 ? 's' : '') . ") has been verified by Industrial Linkage and awaits payment processing.");
            }

            if ($action === 'reject') {
                // NEW: Save the conversation message to the database
                if ($comment !== '') {
                    $msgStmt = $pdo->prepare("INSERT INTO batch_messages (batch_id, sender_id, message) VALUES (?, ?, ?)");
                    $msgStmt->execute([$batch_id, $user_id, $comment]);
                }

                $staff_msg = "Batch '{$batch['batch_name']}' ({$student_count} student" . ($student_count != 1 ? 's' : '') . ") was REJECTED by Industrial Linkage.\nReason: $comment\nStudents: $student_names_str";
                notify_role($pdo, 'cs_dept', $staff_msg);
                notify_role($pdo, 'admin', $staff_msg);
            }

            $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_id, target_type, ip_address) VALUES (?, ?, ?, 'payment_batch', ?)");
            $log->execute([$user_id, $log_action, $batch_id, $_SERVER['REMOTE_ADDR'] ?? null]);

            $pdo->commit();

            if ($action === 'approve') {
                flash_set(
                    'success',
                    'Batch verified successfully',
                    "Batch '{$batch['batch_name']}' with {$student_count} student" . ($student_count != 1 ? 's' : '') . " was verified and forwarded to the Finance Office."
                );
            } else {
                flash_set(
                    'error',
                    'Batch rejected',
                    "Batch '{$batch['batch_name']}' was rejected. The CS Department and Admin have been notified with the reason."
                );
            }

            header('Location: industrial.php');
            exit;

        } catch (Exception $e) {
            $pdo->rollBack();
            flash_set('error', 'Operation failed', 'Something went wrong on the server. Please try again.');
            header('Location: industrial.php');
            exit;
        }
    }
}

$stmt = $pdo->prepare("
    SELECT pr.request_id, pr.status AS request_status,
           u.user_id, u.full_name, u.institution_id,
           ir.org_name, ir.org_address, ir.supervisor_name, ir.start_date, ir.end_date,
           cl.file_path, cl.letter_id
    FROM payment_requests pr
    INNER JOIN users u ON u.user_id = pr.student_id
    LEFT JOIN internship_returns ir ON ir.return_id = pr.return_id
    LEFT JOIN completion_letters cl ON cl.student_id = pr.student_id
    WHERE pr.batch_id = ?
    ORDER BY u.full_name ASC
");
$stmt->execute([$batch_id]);
$students = $stmt->fetchAll();

$can_act = ($batch['status'] === 'pending_industrial');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verify Batch — SIPMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <?php echo notification_css(); ?>
    <style>
        :root { --wcu-navy: #1B3A5C; --wcu-navy-dark: #12283F; --wcu-gold: #D4A017; --wcu-bg: #F7F8FA; --wcu-border: #E5E7EB; }
        body { margin: 0; min-height: 100dvh; background: var(--wcu-bg); font-family: 'Segoe UI', system-ui, sans-serif; }
        .topbar { background: var(--wcu-navy); color: #fff; padding: 12px 0; border-bottom: 3px solid var(--wcu-gold); }
        .topbar-inner { max-width: 1100px; margin: 0 auto; padding: 0 20px; display: flex; align-items: center; gap: 14px; }
        .topbar img { height: 44px; width: 44px; object-fit: contain; background: #fff; border-radius: 4px; padding: 3px; }
        .topbar-title { font-size: 15px; font-weight: 600; }
        .topbar-sub { font-size: 12px; opacity: 0.85; }
        .topbar-right { margin-left: auto; display: flex; gap: 10px; align-items: center; font-size: 13px; }
        .topbar-right a { color: #fff; text-decoration: none; border: 1px solid rgba(255,255,255,0.4); padding: 6px 14px; border-radius: 6px; }
        .topbar-right a:hover { background: rgba(255,255,255,0.1); }
        .container-main { max-width: 1100px; margin: 30px auto; padding: 0 20px; }
        .page-title { color: var(--wcu-navy); font-weight: 700; font-size: 22px; margin-bottom: 4px; }
        .page-sub { color: #6B7280; font-size: 14px; margin-bottom: 24px; }
        .panel { background: #fff; border-radius: 12px; padding: 24px; box-shadow: 0 8px 30px rgba(27,58,92,0.06); margin-bottom: 20px; }
        .panel h5 { color: var(--wcu-navy); font-weight: 600; font-size: 15px; margin-bottom: 16px; padding-bottom: 12px; border-bottom: 1px solid var(--wcu-border); }
        .info-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 14px; }
        .info-item .k { font-size: 12px; text-transform: uppercase; color: #6B7280; letter-spacing: 0.5px; font-weight: 600; }
        .info-item .v { font-size: 15px; color: #374151; margin-top: 2px; font-weight: 600; }
        .student-card { border: 1px solid var(--wcu-border); border-radius: 10px; padding: 18px 20px; margin-bottom: 14px; background: #FCFCFD; }
        .student-card h6 { color: var(--wcu-navy); font-weight: 700; font-size: 15px; margin-bottom: 4px; }
        .student-card .row-info { font-size: 13px; color: #4B5563; margin: 4px 0; }
        .student-card .row-info strong { color: #2B3A4A; display: inline-block; min-width: 130px; }
        .link-letter { color: var(--wcu-navy); font-weight: 600; font-size: 13px; text-decoration: none; border: 1px solid var(--wcu-navy); padding: 5px 12px; border-radius: 6px; display: inline-flex; align-items: center; gap: 5px; }
        .link-letter:hover { background: var(--wcu-navy); color: #fff; }
        .comment-box { font-size: 14px; padding: 12px 14px; border: 1.5px solid var(--wcu-border); border-radius: 8px; width: 100%; }
        .comment-box:focus { border-color: var(--wcu-navy); box-shadow: 0 0 0 4px rgba(27,58,92,0.08); outline: none; }
        .btn-approve { background: var(--wcu-navy); color: #fff; border: none; padding: 14px 26px; border-radius: 10px; font-weight: 600; font-size: 15px; min-height: 50px; display: inline-flex; align-items: center; gap: 8px; }
        .btn-approve:hover { background: var(--wcu-navy-dark); color: #fff; }
        .btn-reject { background: #dc3545; color: #fff; border: none; padding: 14px 26px; border-radius: 10px; font-weight: 600; font-size: 15px; min-height: 50px; display: inline-flex; align-items: center; gap: 8px; }
        .btn-reject:hover { background: #b02a37; color: #fff; }
        .btn-back { background: #fff; color: var(--wcu-navy); border: 1.5px solid var(--wcu-border); padding: 14px 22px; border-radius: 10px; font-weight: 600; text-decoration: none; display: inline-block; min-height: 50px; line-height: 22px; }
        .btn-back:hover { background: #F4F5F7; color: var(--wcu-navy); }
        .status-banner { padding: 14px 20px; border-radius: 10px; margin-bottom: 20px; font-size: 14px; font-weight: 600; }
        .status-banner.ok  { background: #D4F4E0; color: #0F5132; }
        .status-banner.bad { background: #F8D7DA; color: #842029; }
        .verify-checkbox { display: flex; align-items: center; gap: 8px; font-size: 14px; font-weight: 600; color: #2B3A4A; background: #EEF3F9; padding: 10px 14px; border-radius: 8px; margin-top: 10px; }
        .verify-checkbox input { width: 18px; height: 18px; }
        @media (max-width: 700px) { .topbar-title { font-size: 13px; } .topbar-sub { display: none; } }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University — SIPMS</div>
            <div class="topbar-sub">Verify Payment Batch</div>
        </div>
        <div class="topbar-right">
            <a href="industrial.php"><i class="bi bi-arrow-left"></i> Back</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">

    <div class="page-title">Verify Batch #<?php echo (int)$batch['batch_id']; ?></div>
    <div class="page-sub"><?php echo htmlspecialchars($batch['batch_name']); ?></div>

    <?php if ($message): ?>
        <div class="alert <?php echo $message_type === 'success' ? 'alert-success' : 'alert-danger'; ?>" style="font-size:14px;">
            <?php echo htmlspecialchars($message); ?>
        </div>
    <?php endif; ?>

    <div class="panel">
        <h5><i class="bi bi-info-circle"></i> Batch Information</h5>
        <div class="info-grid">
            <div class="info-item"><div class="k">Batch Name</div><div class="v"><?php echo htmlspecialchars($batch['batch_name']); ?></div></div>
            <div class="info-item"><div class="k">Semester</div><div class="v"><?php echo htmlspecialchars($batch['semester']); ?></div></div>
            <div class="info-item"><div class="k">Year</div><div class="v"><?php echo (int)$batch['year']; ?></div></div>
            <div class="info-item"><div class="k">Students</div><div class="v"><?php echo count($students); ?></div></div>
            <div class="info-item"><div class="k">Status</div><div class="v"><?php echo htmlspecialchars($batch['status']); ?></div></div>
            <div class="info-item"><div class="k">Created</div><div class="v" style="font-size:13px;"><?php echo htmlspecialchars($batch['created_at']); ?></div></div>
        </div>
    </div>

    <?php if (!$can_act): ?>
        <div class="status-banner <?php echo $batch['status'] === 'rejected' ? 'bad' : 'ok'; ?>">
            <i class="bi bi-info-circle"></i>
            <?php echo $batch['status'] === 'rejected' ? 'This batch has been rejected.' : 'This batch has already been processed.'; ?>
        </div>
    <?php endif; ?>

    <div class="panel">
        <h5><i class="bi bi-people"></i> Students in This Batch (<?php echo count($students); ?>)</h5>

        <?php foreach ($students as $s): ?>
            <div class="student-card">
                <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap;">
                    <div style="flex:1;min-width:240px;">
                        <h6><?php echo htmlspecialchars($s['full_name']); ?></h6>
                        <div class="row-info"><strong>ID:</strong> <?php echo htmlspecialchars($s['institution_id']); ?></div>
                        <div class="row-info"><strong>Organization:</strong> <?php echo htmlspecialchars($s['org_name'] ?? '—'); ?></div>
                        <div class="row-info"><strong>Address:</strong> <?php echo htmlspecialchars($s['org_address'] ?? '—'); ?></div>
                        <div class="row-info"><strong>Supervisor:</strong> <?php echo htmlspecialchars($s['supervisor_name'] ?? '—'); ?></div>
                                                <?php 
                            $disp_start = $batch['batch_start_date'] ?: ($s['start_date'] ?? '—');
                            $disp_end   = $batch['batch_end_date'] ?: ($s['end_date'] ?? '—');
                        ?>
                        <div class="row-info"><strong>Duration:</strong> <?php echo htmlspecialchars($disp_start); ?> → <?php echo htmlspecialchars($disp_end); ?></div>
                    </div>
                    <div style="text-align:right;">
                        <?php if (!empty($s['file_path'])): ?>
                            <a href="download_letter.php?id=<?php echo (int)$s['letter_id']; ?>" target="_blank" class="link-letter">
                                <i class="bi bi-file-earmark-pdf"></i> View Letter
                            </a>
                        <?php else: ?>
                            <span style="font-size:11px;padding:4px 10px;border-radius:20px;background:#F8D7DA;color:#842029;font-weight:600;">No Letter</span>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if ($can_act): ?>
                    <label class="verify-checkbox">
                        <input type="checkbox" class="verify-cb">
                        I verified that this student attended the claimed organization.
                    </label>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>

    <?php if ($can_act): ?>
        <div class="panel">
            <h5><i class="bi bi-clipboard-check"></i> Decision</h5>
            <form method="POST" action="industrial_review.php" id="verifyForm">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="batch_id" value="<?php echo (int)$batch_id; ?>">

                <label style="font-size:13px;font-weight:600;color:#2B3A4A;margin-bottom:6px;display:block;">
                    Rejection Comment (required only if rejecting)
                </label>
                <textarea name="comment" class="comment-box" rows="3"
                          placeholder="Type the reason for rejection if you reject this batch..."></textarea>

                <div style="display:flex;gap:10px;margin-top:20px;flex-wrap:wrap;">
                    <button type="submit" name="action" value="approve" class="btn-approve" id="approveBtn"
                            onclick="return confirm('Approve this batch and forward to Finance?');">
                        <i class="bi bi-check-circle"></i> Verify &amp; Forward
                    </button>
                    <button type="submit" name="action" value="reject" class="btn-reject"
                            onclick="return confirm('Reject this batch? A reason is required.');">
                        <i class="bi bi-x-circle"></i> Reject with Comment
                    </button>
                    <a href="industrial.php" class="btn-back">Cancel</a>
                </div>
            </form>
        </div>
    <?php else: ?>
        <div style="margin-top:10px;">
            <a href="industrial.php" class="btn-back">Back to Industrial Linkage Panel</a>
        </div>
    <?php endif; ?>

</main>

<script>
const boxes = document.querySelectorAll('.verify-cb');
const approveBtn = document.getElementById('approveBtn');
if (boxes.length && approveBtn) {
    approveBtn.addEventListener('click', (e) => {
        const allChecked = Array.from(boxes).every(cb => cb.checked);
        if (!allChecked) {
            const proceed = confirm('Not all students have been verified. Continue anyway?');
            if (!proceed) {
                e.preventDefault();
                return false;
            }
        }
    });
}
</script>

</body>
</html>