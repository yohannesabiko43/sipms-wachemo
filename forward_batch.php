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
// On GET: verify the token in the URL (from cs_dept.php link).
// On POST: verify the hidden token in the form.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        flash_set('error', 'Security check failed', 'The forward request was blocked. Please try again.');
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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $batch['status'] === 'draft') {
    $confirm = trim($_POST['confirm'] ?? '');
    if ($confirm !== 'yes') {
        $message = 'You must tick the confirmation box.';
        $message_type = 'error';
    } else {
        try {
            $pdo->beginTransaction();

            $upd = $pdo->prepare("UPDATE payment_batches SET status = 'pending_college' WHERE batch_id = ?");
            $upd->execute([$batch_id]);

            $upd2 = $pdo->prepare("UPDATE payment_requests SET status = 'pending_college' WHERE batch_id = ?");
            $upd2->execute([$batch_id]);

            $hist = $pdo->prepare("INSERT INTO batch_status_history (batch_id, status, changed_by, note) VALUES (?, 'pending_college', ?, 'Batch forwarded to College Office')");
            $hist->execute([$batch_id, $user_id]);

            $studs = $pdo->prepare("
                SELECT pr.student_id, u.full_name, u.institution_id
                FROM payment_requests pr
                INNER JOIN users u ON u.user_id = pr.student_id
                WHERE pr.batch_id = ?
            ");
            $studs->execute([$batch_id]);
            $student_rows = $studs->fetchAll();

            $notif = $pdo->prepare("INSERT INTO notifications (recipient_id, message, type) VALUES (?, ?, 'info')");
            foreach ($student_rows as $s) {
                $notif->execute([
                    (int)$s['student_id'],
                    "Your payment request has been included in batch '{$batch['batch_name']}' and forwarded to the College Office for review."
                ]);
            }

            $count = count($student_rows);
            notify_role($pdo, 'college', "New batch '{$batch['batch_name']}' ({$count} student" . ($count != 1 ? 's' : '') . ") has been forwarded by the CS Department and awaits your review.");

            $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_id, target_type, ip_address) VALUES (?, 'FORWARD_BATCH_TO_COLLEGE', ?, 'payment_batch', ?)");
            $log->execute([$user_id, $batch_id, $_SERVER['REMOTE_ADDR'] ?? null]);

            $pdo->commit();

            flash_set(
                'success',
                'Batch forwarded successfully',
                "Batch '{$batch['batch_name']}' with {$count} student" . ($count != 1 ? 's' : '') . " has been forwarded to the College Office for review."
            );

            header('Location: cs_dept.php');
            exit;

        } catch (Exception $e) {
            $pdo->rollBack();
            flash_set('error', 'Forward failed', 'Something went wrong on the server. Please try again.');
            header('Location: cs_dept.php');
            exit;
        }
    }
}

$can_forward = ($batch['status'] === 'draft');

$stmt = $pdo->prepare("
    SELECT u.full_name, u.institution_id, u.phone, ir.org_name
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
    <title>Forward Batch — SIPMS</title>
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
        .panel { background: #fff; border-radius: 12px; padding: 24px; box-shadow: 0 8px 30px rgba(27,58,92,0.06); margin-bottom: 20px; }
        .panel h5 { color: var(--wcu-navy); font-weight: 600; font-size: 15px; margin-bottom: 16px; padding-bottom: 12px; border-bottom: 1px solid var(--wcu-border); }
        .info-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 14px; }
        .info-item .k { font-size: 12px; text-transform: uppercase; color: #6B7280; letter-spacing: 0.5px; font-weight: 600; }
        .info-item .v { font-size: 15px; color: #374151; margin-top: 2px; font-weight: 600; }
        .forward-zone { background: #F0F6FF; border-left: 5px solid var(--wcu-navy); border-radius: 10px; padding: 20px 24px; margin-bottom: 20px; }
        .forward-zone h6 { color: var(--wcu-navy); font-weight: 700; font-size: 15px; margin-bottom: 8px; }
        .forward-zone p { font-size: 14px; color: #374151; margin-bottom: 14px; }
        .forward-zone label { font-size: 14px; font-weight: 600; color: var(--wcu-navy); display: flex; align-items: center; gap: 8px; cursor: pointer; }
        .forward-zone input[type="checkbox"] { width: 18px; height: 18px; }
        .btn-forward { background: var(--wcu-navy); color: #fff; border: none; padding: 14px 26px; border-radius: 10px; font-weight: 600; font-size: 15px; min-height: 50px; display: inline-flex; align-items: center; gap: 8px; margin-top: 16px; }
        .btn-forward:hover { background: var(--wcu-navy-dark); color: #fff; }
        .btn-back { background: #fff; color: var(--wcu-navy); border: 1.5px solid var(--wcu-border); padding: 14px 22px; border-radius: 10px; font-weight: 600; text-decoration: none; display: inline-block; min-height: 50px; line-height: 22px; margin-top: 16px; }
        .btn-back:hover { background: #F4F5F7; color: var(--wcu-navy); }
        .student-row { padding: 10px 0; border-bottom: 1px solid var(--wcu-border); font-size: 14px; }
        .student-row:last-child { border-bottom: none; }
        .student-row strong { color: var(--wcu-navy); }
        .status-banner { padding: 14px 20px; border-radius: 10px; margin-bottom: 20px; font-size: 14px; font-weight: 600; }
        .status-banner.bad { background: #F8D7DA; color: #842029; }
        @media (max-width: 700px) { .topbar-title { font-size: 13px; } .topbar-sub { display: none; } }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University — SIPMS</div>
            <div class="topbar-sub">Forward Batch to College</div>
        </div>
        <div class="topbar-right">
            <a href="cs_dept.php"><i class="bi bi-arrow-left"></i> Back</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">

    <div class="page-title">Forward Batch #<?php echo (int)$batch['batch_id']; ?></div>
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
                    <?php if ($s['phone']): ?>
                        &middot; <i class="bi bi-telephone"></i> <?php echo htmlspecialchars($s['phone']); ?>
                    <?php endif; ?>
                    <?php if ($s['org_name']): ?>
                        &middot; <?php echo htmlspecialchars($s['org_name']); ?>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <?php if ($can_forward): ?>
        <div class="forward-zone">
            <h6><i class="bi bi-send-check"></i> Ready to Forward</h6>
            <p>
                Forwarding will notify all <strong><?php echo count($students_list); ?></strong> students and the
                <strong>College Office</strong>. The batch will enter the approval workflow.
                After forwarding, you can only cancel while the batch is still at <strong>Pending College</strong>.
            </p>
            <form method="POST" action="forward_batch.php" onsubmit="return confirm('Forward this batch to the College Office?');">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="batch_id" value="<?php echo (int)$batch_id; ?>">
                <label>
                    <input type="checkbox" name="confirm" value="yes" required>
                    Yes, forward this batch to the College Office.
                </label>
                <div>
                    <button type="submit" class="btn-forward">
                        <i class="bi bi-send"></i> Forward to College Office
                    </button>
                    <a href="cs_dept.php" class="btn-back">Cancel</a>
                </div>
            </form>
        </div>
    <?php else: ?>
        <div class="status-banner bad">
            <i class="bi bi-lock-fill"></i>
            This batch cannot be forwarded. Only <strong>draft</strong> batches can be forwarded.
            Current status: <strong><?php echo htmlspecialchars($batch['status']); ?></strong>.
        </div>
        <a href="cs_dept.php" class="btn-back">Back to CS Panel</a>
    <?php endif; ?>

</main>

</body>
</html>