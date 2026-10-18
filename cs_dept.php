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

$full_name = $_SESSION['full_name'];

$stmt = $pdo->query("
    SELECT
        u.user_id, u.full_name, u.institution_id, u.phone, u.email,
        ir.return_id, ir.org_name, ir.start_date, ir.end_date, ir.submitted_at,
        cl.letter_id,
        pr.request_id, pr.status AS request_status,
        pb.batch_id, pb.batch_name
    FROM users u
    INNER JOIN internship_returns ir ON ir.student_id = u.user_id
    LEFT JOIN completion_letters cl ON cl.student_id = u.user_id
    LEFT JOIN payment_requests pr
           ON pr.student_id = u.user_id
          AND pr.status NOT IN ('rejected')
    LEFT JOIN payment_batches pb ON pb.batch_id = pr.batch_id
    WHERE u.role = 'student'
    ORDER BY ir.submitted_at DESC
");
$submissions = $stmt->fetchAll();

$total       = count($submissions);
$with_letter = 0;
$in_batch    = 0;
$ready       = 0;
$awaiting_letter_list = [];

foreach ($submissions as $s) {
    if ($s['letter_id'])  $with_letter++;
    if ($s['request_id']) $in_batch++;
    if ($s['letter_id'] && !$s['request_id']) $ready++;

    if (!$s['letter_id'] && !$s['request_id']) {
        $days = 0;
        if (!empty($s['submitted_at'])) {
            $days = (int)floor((time() - strtotime($s['submitted_at'])) / 86400);
        }
        $s['_days_waiting'] = max(0, $days);
        $awaiting_letter_list[] = $s;
    }
}

usort($awaiting_letter_list, function ($a, $b) {
    return $b['_days_waiting'] <=> $a['_days_waiting'];
});

$awaiting_letter_count = count($awaiting_letter_list);

$batches = $pdo->query("
    SELECT pb.*,
        (SELECT COUNT(*) FROM payment_requests WHERE batch_id = pb.batch_id) AS student_count
    FROM payment_batches pb
    ORDER BY pb.batch_id DESC
")->fetchAll();

$batch_status_labels = [
    'draft'              => ['Draft',              '#6B7280'],
    'pending_college'    => ['Pending College',    '#D4A017'],
    'pending_academic_vp'=> ['Pending Academic VP','#2563EB'],
    'pending_admin_vp'   => ['Pending Admin VP',   '#2563EB'],
    'pending_industrial' => ['Pending Industrial', '#EA580C'],
    'pending_finance'    => ['Pending Finance',    '#7C3AED'],
    'paid'               => ['Paid',               '#198754'],
    'rejected'           => ['Rejected',           '#dc3545'],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>CS Department — SIPMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <?php echo notification_css(); ?>
    <style>
        :root { --wcu-navy: #1B3A5C; --wcu-navy-dark: #12283F; --wcu-gold: #D4A017; --wcu-bg: #F7F8FA; --wcu-border: #E5E7EB; }
        body { margin: 0; min-height: 100dvh; background: var(--wcu-bg); font-family: 'Segoe UI', system-ui, sans-serif; }
        .topbar { background: var(--wcu-navy); color: #fff; padding: 12px 0; border-bottom: 3px solid var(--wcu-gold); }
        .topbar-inner { max-width: 1200px; margin: 0 auto; padding: 0 20px; display: flex; align-items: center; gap: 14px; }
        .topbar img { height: 44px; width: 44px; object-fit: contain; background: #fff; border-radius: 4px; padding: 3px; }
        .topbar-title { font-size: 15px; font-weight: 600; }
        .topbar-sub { font-size: 12px; opacity: 0.85; }
        .topbar-right { margin-left: auto; display: flex; gap: 10px; align-items: center; font-size: 13px; }
        .topbar-right a { color: #fff; text-decoration: none; border: 1px solid rgba(255,255,255,0.4); padding: 6px 14px; border-radius: 6px; }
        .topbar-right a:hover { background: rgba(255,255,255,0.1); }
        .container-main { max-width: 1200px; margin: 30px auto; padding: 0 20px; }
        .page-title { color: var(--wcu-navy); font-weight: 700; font-size: 22px; margin-bottom: 6px; }
        .page-sub { color: #6B7280; font-size: 14px; margin-bottom: 24px; }
        .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 16px; margin-bottom: 24px; }
        .stat-card { background: #fff; border-radius: 10px; padding: 18px 20px; box-shadow: 0 6px 20px rgba(27,58,92,0.05); border-left: 4px solid var(--wcu-navy); }
        .stat-card .num { font-size: 26px; font-weight: 700; color: var(--wcu-navy); }
        .stat-card .lbl { font-size: 12px; color: #6B7280; text-transform: uppercase; letter-spacing: 0.5px; margin-top: 2px; }
        .stat-card.ready { border-left-color: #D4A017; }
        .stat-card.ready .num { color: #8A6300; }
        .stat-card.batched { border-left-color: #198754; }
        .stat-card.batched .num { color: #0F5132; }
        .stat-card.stuck { border-left-color: #dc3545; }
        .stat-card.stuck .num { color: #842029; }
        .panel { background: #fff; border-radius: 10px; padding: 24px; box-shadow: 0 6px 20px rgba(27,58,92,0.05); margin-bottom: 24px; }
        .panel h5 { color: var(--wcu-navy); font-weight: 600; font-size: 16px; margin-bottom: 16px; padding-bottom: 10px; border-bottom: 1px solid var(--wcu-border); display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
        .panel h5 .count { background: #EEF3F9; color: var(--wcu-navy); padding: 2px 10px; border-radius: 12px; font-size: 12px; font-weight: 600; }
        .btn-new-batch { background: var(--wcu-navy); color: #fff; padding: 8px 16px; border-radius: 8px; font-size: 13px; font-weight: 600; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; margin-left: auto; }
        .btn-new-batch:hover { background: var(--wcu-navy-dark); color: #fff; }
        .table { font-size: 14px; margin-bottom: 0; }
        .table th { font-size: 12px; text-transform: uppercase; letter-spacing: 0.4px; color: #6B7280; border-bottom: 2px solid var(--wcu-border); font-weight: 600; }
        .table td { vertical-align: middle; }
        .badge-soft { font-size: 11px; padding: 4px 10px; border-radius: 20px; font-weight: 600; display: inline-block; }
        .badge-ok    { background: #D4F4E0; color: #0F5132; }
        .badge-warn  { background: #FFF4DB; color: #8A6300; }
        .badge-bad   { background: #F8D7DA; color: #842029; }
        .badge-info  { background: #DBEAFE; color: #1E40AF; }
        .badge-grey  { background: #EEF0F3; color: #4B5563; }
        .btn-cancel { font-size: 12px; padding: 5px 12px; border-radius: 6px; background: #fff; color: #dc3545; border: 1.5px solid #dc3545; font-weight: 600; text-decoration: none; display: inline-flex; align-items: center; gap: 5px; }
        .btn-cancel:hover { background: #dc3545; color: #fff; }
        .btn-forward { font-size: 12px; padding: 5px 12px; border-radius: 6px; background: var(--wcu-navy); color: #fff; border: 1.5px solid var(--wcu-navy); font-weight: 600; text-decoration: none; display: inline-flex; align-items: center; gap: 5px; }
        .btn-forward:hover { background: var(--wcu-navy-dark); color: #fff; }
        .empty { text-align: center; padding: 30px; color: #9CA3AF; font-size: 14px; }
        .stuck-row { display: flex; align-items: center; gap: 16px; padding: 14px 16px; border: 1px solid #F0F2F5; border-left: 4px solid #D4A017; border-radius: 8px; margin-bottom: 10px; background: #FFFCF0; transition: all 0.15s; }
        .stuck-row:hover { background: #FFF8E1; border-left-color: #B8860B; }
        .stuck-row.urgent { border-left-color: #dc3545; background: #FFF5F5; }
        .stuck-row.urgent:hover { background: #FFEBEB; }
        .stuck-row .avatar { width: 40px; height: 40px; border-radius: 50%; background: var(--wcu-navy); color: #fff; display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 15px; flex-shrink: 0; }
        .stuck-row .info { flex: 1; min-width: 200px; }
        .stuck-row .name { font-weight: 700; color: var(--wcu-navy); font-size: 14px; }
        .stuck-row .meta { font-size: 12px; color: #6B7280; margin-top: 3px; line-height: 1.5; }
        .stuck-row .meta i { color: #9CA3AF; margin-right: 3px; }
        .stuck-row .meta strong { color: #374151; }
        .stuck-row .days-badge { font-size: 12px; font-weight: 700; padding: 6px 14px; border-radius: 20px; background: #FFF4DB; color: #8A6300; white-space: nowrap; }
        .stuck-row.urgent .days-badge { background: #F8D7DA; color: #842029; }
        .alert-intro { background: #FFF8E1; border-left: 4px solid #D4A017; padding: 12px 16px; border-radius: 6px; font-size: 13px; color: #7A5A00; margin-bottom: 16px; }
        .alert-intro strong { color: #4A3800; }
        .draft-badge { display: inline-block; font-size: 10px; padding: 2px 8px; border-radius: 10px; background: #EEF0F3; color: #4B5563; font-weight: 700; text-transform: uppercase; letter-spacing: 0.3px; margin-left: 6px; }
        @media (max-width: 700px) {
            .topbar-title { font-size: 13px; }
            .topbar-sub { display: none; }
            .table-responsive { font-size: 13px; }
            .btn-new-batch { margin-left: 0; width: 100%; justify-content: center; }
            .stuck-row { flex-direction: column; align-items: flex-start; }
            .stuck-row .days-badge { align-self: flex-start; }
        }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University — SIPMS</div>
            <div class="topbar-sub">CS Department Panel</div>
        </div>
        <div class="topbar-right">
            <a href="dashboard.php"><i class="bi bi-speedometer2"></i> Dashboard</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">

    <div class="page-title">CS Department Panel</div>
    <div class="page-sub">Manage internship return submissions and payment batches.</div>

    <?php echo flash_render(); ?>

    <div class="stats">
        <div class="stat-card">
            <div class="num"><?php echo (int)$total; ?></div>
            <div class="lbl">Total Submissions</div>
        </div>
        <div class="stat-card">
            <div class="num"><?php echo (int)$with_letter; ?></div>
            <div class="lbl">Letters Uploaded</div>
        </div>
        <div class="stat-card ready">
            <div class="num"><?php echo (int)$ready; ?></div>
            <div class="lbl">Ready for Batch</div>
        </div>
        <div class="stat-card batched">
            <div class="num"><?php echo (int)$in_batch; ?></div>
            <div class="lbl">Already in a Batch</div>
        </div>
        <div class="stat-card stuck">
            <div class="num"><?php echo (int)$awaiting_letter_count; ?></div>
            <div class="lbl">Awaiting Letter</div>
        </div>
    </div>

    <?php if ($awaiting_letter_count > 0): ?>
    <div class="panel">
        <h5>
            <i class="bi bi-hourglass-split"></i> Students Awaiting to Upload Letter
            <span class="count"><?php echo $awaiting_letter_count; ?></span>
        </h5>

        <div class="alert-intro">
            <strong><i class="bi bi-info-circle-fill"></i> Note:</strong>
            These students submitted their return form but haven't uploaded a completion letter yet.
            They <strong>cannot</strong> be added to a batch until they upload. Contact them if the delay is long.
        </div>

        <?php foreach ($awaiting_letter_list as $s): ?>
            <?php
                $days = (int)$s['_days_waiting'];
                $is_urgent = ($days >= 5);
                $initial = strtoupper(mb_substr($s['full_name'], 0, 1));
            ?>
            <div class="stuck-row <?php echo $is_urgent ? 'urgent' : ''; ?>">
                <div class="avatar"><?php echo htmlspecialchars($initial); ?></div>
                <div class="info">
                    <div class="name"><?php echo htmlspecialchars($s['full_name']); ?></div>
                    <div class="meta">
                        <i class="bi bi-hash"></i> <strong><?php echo htmlspecialchars($s['institution_id']); ?></strong>
                        <?php if (!empty($s['phone'])): ?>
                            &nbsp;&middot;&nbsp; <i class="bi bi-telephone"></i> <?php echo htmlspecialchars($s['phone']); ?>
                        <?php endif; ?>
                        <?php if (!empty($s['email'])): ?>
                            &nbsp;&middot;&nbsp; <i class="bi bi-envelope"></i> <?php echo htmlspecialchars($s['email']); ?>
                        <?php endif; ?>
                    </div>
                    <div class="meta" style="margin-top:4px;">
                        <i class="bi bi-building"></i> <?php echo htmlspecialchars($s['org_name']); ?>
                        &nbsp;&middot;&nbsp; <i class="bi bi-calendar-event"></i> Submitted <?php echo htmlspecialchars(date('M j, Y', strtotime($s['submitted_at']))); ?>
                    </div>
                </div>
                <div class="days-badge">
                    <?php if ($days == 0): ?>
                        Today
                    <?php elseif ($days == 1): ?>
                        1 day waiting
                    <?php else: ?>
                        <?php echo $days; ?> days waiting
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <div class="panel">
        <h5>
            <i class="bi bi-collection"></i> Payment Batches
            <span class="count"><?php echo count($batches); ?></span>
            <a href="create_batch.php" class="btn-new-batch">
                <i class="bi bi-plus-circle"></i> Create New Batch
            </a>
        </h5>

        <?php if (empty($batches)): ?>
            <div class="empty">No batches created yet. Click "Create New Batch" when you have students ready.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Batch Name</th>
                            <th>Semester / Year</th>
                            <th>Students</th>
                            <th>Status</th>
                            <th>Created</th>
                            <th style="text-align:right;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($batches as $b): ?>
                            <?php $st = $batch_status_labels[$b['status']] ?? [$b['status'], '#6B7280']; ?>
                            <tr>
                                <td>#<?php echo (int)$b['batch_id']; ?></td>
                                <td>
                                    <strong><?php echo htmlspecialchars($b['batch_name']); ?></strong>
                                    <?php if ($b['status'] === 'draft'): ?>
                                        <span class="draft-badge">Not forwarded</span>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo htmlspecialchars($b['semester']); ?> / <?php echo (int)$b['year']; ?></td>
                                <td><?php echo (int)$b['student_count']; ?></td>
                                <td><span class="badge-soft" style="background:<?php echo $st[1]; ?>22;color:<?php echo $st[1]; ?>;"><?php echo htmlspecialchars($st[0]); ?></span></td>
                                <td style="font-size:12px;"><?php echo htmlspecialchars($b['created_at']); ?></td>
                                <td style="text-align:right;">
                                    <?php if ($b['status'] === 'draft'): ?>
                                        <a href="forward_batch.php?id=<?php echo (int)$b['batch_id']; ?>&token=<?php echo urlencode(csrf_token()); ?>" class="btn-forward">
                                            <i class="bi bi-send"></i> Forward
                                        </a>
                                        <a href="cancel_batch.php?id=<?php echo (int)$b['batch_id']; ?>&token=<?php echo urlencode(csrf_token()); ?>" class="btn-cancel" style="margin-left:4px;">
                                            <i class="bi bi-x-circle"></i> Cancel
                                        </a>
                                    <?php elseif ($b['status'] === 'pending_college'): ?>
                                        <a href="cancel_batch.php?id=<?php echo (int)$b['batch_id']; ?>&token=<?php echo urlencode(csrf_token()); ?>" class="btn-cancel">
                                            <i class="bi bi-x-circle"></i> Cancel
                                        </a>
                                    <?php else: ?>
                                        <span style="font-size:12px;color:#9CA3AF;">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <div class="panel">
        <h5>
            <i class="bi bi-file-earmark-text"></i> Student Submissions
            <span class="count"><?php echo count($submissions); ?></span>
        </h5>

        <?php if (empty($submissions)): ?>
            <div class="empty">No student submissions yet.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>ID</th>
                            <th>Organization</th>
                            <th>Duration</th>
                            <th>Letter</th>
                            <th>Batch Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($submissions as $s): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($s['full_name']); ?></td>
                                <td><?php echo htmlspecialchars($s['institution_id']); ?></td>
                                <td><?php echo htmlspecialchars($s['org_name']); ?></td>
                                <td style="white-space:nowrap;font-size:12px;">
                                    <?php echo htmlspecialchars($s['start_date']); ?><br>
                                    <?php echo htmlspecialchars($s['end_date']); ?>
                                </td>
                                <td>
                                    <?php if ($s['letter_id']): ?>
                                        <span class="badge-soft badge-ok"><i class="bi bi-check-circle"></i> Uploaded</span>
                                    <?php else: ?>
                                        <span class="badge-soft badge-bad">Missing</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($s['request_id']): ?>
                                        <span class="badge-soft badge-info">In batch — <?php echo htmlspecialchars($s['batch_name']); ?></span>
                                    <?php elseif ($s['letter_id']): ?>
                                        <span class="badge-soft badge-warn">Ready</span>
                                    <?php else: ?>
                                        <span class="badge-soft badge-grey">Waiting for letter</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

</main>

</body>
</html>