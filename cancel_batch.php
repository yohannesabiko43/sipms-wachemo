<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if ($_SESSION['role'] !== 'cs_dept') {
    header('Location: dashboard.php');
    exit;
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

$user_id = (int)$_SESSION['user_id'];

// ---------- CSRF PROTECTION ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        flash_set('error', 'Security check failed', 'The cancellation request was blocked. Please try again.');
        header('Location: cs_dept.php');
        exit;
    }
} else {
    if (!csrf_verify($_GET['token'] ?? '')) {
        flash_set('error', 'Security check failed', 'The link you followed is invalid or expired.');
        header('Location: cs_dept.php');
        exit;
    }
}

$batch_id = (int)($_GET['id'] ?? $_POST['batch_id'] ?? 0);
if ($batch_id <= 0) {
    header('Location: cs_dept.php');
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM payment_batches WHERE batch_id = ? LIMIT 1");
$stmt->execute([$batch_id]);
$batch = $stmt->fetch();

if (!$batch) {
    header('Location: cs_dept.php');
    exit;
}

$message = '';
$message_type = '';

// Can cancel draft OR pending_college
$can_cancel = in_array($batch['status'], ['draft', 'pending_college'], true);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $can_cancel) {
    $confirm = trim($_POST['confirm'] ?? '');
    if ($confirm !== 'yes') {
        $message = 'You must tick the confirmation box.';
        $message_type = 'error';
    } else {
        try {
            $pdo->beginTransaction();

            // Get student list BEFORE deleting
            $studs = $pdo->prepare("SELECT student_id FROM payment_requests WHERE batch_id = ?");
            $studs->execute([$batch_id]);
            $students = $studs->fetchAll();

            // Notify each student (only if batch was already forwarded)
            if ($batch['status'] === 'pending_college') {
                $notif = $pdo->prepare("INSERT INTO notifications (recipient_id, message, type) VALUES (?, ?, 'warning')");
                foreach ($students as $s) {
                    $notif->execute([
                        (int)$s['student_id'],
                        "The payment batch '{$batch['batch_name']}' was cancelled by the CS Department. You can be included in a new batch later."
                    ]);
                }
            }

            // Delete the batch — payment_requests auto-delete via CASCADE
            $del = $pdo->prepare("DELETE FROM payment_batches WHERE batch_id = ?");
            $del->execute([$batch_id]);

            // Audit log
            $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_id, target_type, ip_address) VALUES (?, 'CANCEL_BATCH', ?, 'payment_batch', ?)");
            $log->execute([$user_id, $batch_id, $_SERVER['REMOTE_ADDR'] ?? null]);

            $pdo->commit();

            header('Location: cs_dept.php?cancelled=1');
            exit;

        } catch (Exception $e) {
            $pdo->rollBack();
            $message = 'Cancellation failed. Please try again.';
            $message_type = 'error';
        }
    }
}

// Load students in the batch
$stmt = $pdo->prepare("
    SELECT u.full_name, u.institution_id, ir.org_name
    FROM payment_requests pr
    INNER JOIN users u ON u.user_id = pr.student_id
    LEFT JOIN internship_returns ir ON ir.return_id = pr.return_id
    WHERE pr.batch_id = ?
    ORDER BY u.full_name ASC
");
$stmt->execute([$batch_id]);
$students_list = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cancel Batch — SIPMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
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
        .panel { background: #fff; border-radius: 12px; padding: 24px; box-shadow: 0 8px 30px rgba(27,58,92,0.06); margin-bottom: 20px; }
        .panel h5 { color: var(--wcu-navy); font-weight: 600; font-size: 15px; margin-bottom: 16px; padding-bottom: 12px; border-bottom: 1px solid var(--wcu-border); }
        .info-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 14px; }
        .info-item .k { font-size: 12px; text-transform: uppercase; color: #6B7280; letter-spacing: 0.5px; font-weight: 600; }
        .info-item .v { font-size: 15px; color: #374151; margin-top: 2px; font-weight: 600; }
        .danger-zone { background: #FFF4F4; border-left: 5px solid #dc3545; border-radius: 10px; padding: 20px 24px; margin-bottom: 20px; }
        .danger-zone h6 { color: #842029; font-weight: 700; font-size: 15px; margin-bottom: 8px; }
        .danger-zone p { font-size: 14px; color: #5B2A2E; margin-bottom: 14px; }
        .danger-zone label { font-size: 14px; font-weight: 600; color: #842029; display: flex; align-items: center; gap: 8px; cursor: pointer; }
        .danger-zone input[type="checkbox"] { width: 18px; height: 18px; }
        .btn-cancel-batch { background: #dc3545; color: #fff; border: none; padding: 14px 26px; border-radius: 10px; font-weight: 600; font-size: 15px; min-height: 50px; display: inline-flex; align-items: center; gap: 8px; margin-top: 16px; }
        .btn-cancel-batch:hover { background: #b02a37; color: #fff; }
        .btn-back { background: #fff; color: var(--wcu-navy); border: 1.5px solid var(--wcu-border); padding: 14px 22px; border-radius: 10px; font-weight: 600; text-decoration: none; display: inline-block; min-height: 50px; line-height: 22px; margin-top: 16px; }
        .btn-back:hover { background: #F4F5F7; color: var(--wcu-navy); }
        .student-row { padding: 10px 0; border-bottom: 1px solid var(--wcu-border); font-size: 14px; }
        .student-row:last-child { border-bottom: none; }
        .student-row strong { color: var(--wcu-navy); }
        .status-banner { padding: 14px 20px; border-radius: 10px; margin-bottom: 20px; font-size: 14px; font-weight: 600; }
        .status-banner.info { background: #EEF3F9; color: #1E40AF; }
        .status-banner.bad  { background: #F8D7DA; color: #842029; }
        @media (max-width: 700px) { .topbar-title { font-size: 13px; } .topbar-sub { display: none; } }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University — SIPMS</div>
            <div class="topbar-sub">Cancel Payment Batch</div>
        </div>
        <div class="topbar-right">
            <a href="cs_dept.php"><i class="bi bi-arrow-left"></i> Back</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">

    <div class="page-title">Cancel Batch #<?php echo (int)$batch['batch_id']; ?></div>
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
            <div class="info-item"><div class="k">Students</div><div class="v"><?php echo count($students_list); ?></div></div>
            <div class="info-item"><div class="k">Status</div><div class="v"><?php echo htmlspecialchars($batch['status']); ?></div></div>
            <div class="info-item"><div class="k">Created</div><div class="v" style="font-size:13px;"><?php echo htmlspecialchars($batch['created_at']); ?></div></div>
        </div>
    </div>

    <div class="panel">
        <h5><i class="bi bi-people"></i> Students in This Batch</h5>
        <?php if (empty($students_list)): ?>
            <p style="color:#9CA3AF;font-size:14px;margin:0;">No students in this batch.</p>
        <?php else: ?>
            <?php foreach ($students_list as $s): ?>
                <div class="student-row">
                    <strong><?php echo htmlspecialchars($s['full_name']); ?></strong>
                    &middot; <?php echo htmlspecialchars($s['institution_id']); ?>
                    <?php if ($s['org_name']): ?>
                        &middot; <?php echo htmlspecialchars($s['org_name']); ?>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <?php if ($can_cancel): ?>
        <div class="danger-zone">
            <h6><i class="bi bi-exclamation-triangle-fill"></i> Danger Zone — Cancel This Batch</h6>
            <p>
                Cancelling will <strong>permanently delete</strong> this batch and its payment requests.
                <?php if ($batch['status'] === 'pending_college'): ?>
                    All <strong><?php echo count($students_list); ?></strong> student(s) will be notified and returned to "ready for batch" state.
                <?php else: ?>
                    This is a <strong>draft</strong> — no students have been notified yet.
                <?php endif; ?>
                This action cannot be undone.
            </p>
            <form method="POST" action="cancel_batch.php" onsubmit="return confirm('Are you absolutely sure? This cannot be undone.');">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="batch_id" value="<?php echo (int)$batch_id; ?>">
                <label>
                    <input type="checkbox" name="confirm" value="yes" required>
                    Yes, I understand and want to cancel this batch.
                </label>
                <div>
                    <button type="submit" class="btn-cancel-batch">
                        <i class="bi bi-trash"></i> Cancel Batch Permanently
                    </button>
                    <a href="cs_dept.php" class="btn-back">Go Back</a>
                </div>
            </form>
        </div>
    <?php else: ?>
        <div class="status-banner bad">
            <i class="bi bi-lock-fill"></i>
            This batch can no longer be cancelled. Cancellation is only allowed while the batch is
            <strong>Draft</strong> or at <strong>Pending College</strong>.
            Current status: <strong><?php echo htmlspecialchars($batch['status']); ?></strong>.
        </div>
        <a href="cs_dept.php" class="btn-back">Back to CS Panel</a>
    <?php endif; ?>

</main>

</body>
</html>