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

// Fetch all payment requests for this student
$stmt = $pdo->prepare("
    SELECT pr.request_id, pr.status, pr.amount, pr.rejection_reason,
           pr.batch_id,
           pb.batch_name, pb.semester, pb.year, pb.batch_daily_rate,
           pb.batch_start_date, pb.batch_end_date, pb.created_at AS batch_created,
           t.reference, t.status AS txn_status, t.processed_at AS txn_date
    FROM payment_requests pr
    LEFT JOIN payment_batches pb ON pb.batch_id = pr.batch_id
    LEFT JOIN telebirr_transactions t ON t.request_id = pr.request_id
    WHERE pr.student_id = ?
    ORDER BY pr.request_id DESC
");
$stmt->execute([$user_id]);
$requests = $stmt->fetchAll();

// Stats
$total_paid    = 0.0;
$total_pending = 0;
$total_rejected = 0;
foreach ($requests as $r) {
    if ($r['status'] === 'paid') {
        $total_paid += (float)$r['amount'];
    } elseif ($r['status'] === 'rejected') {
        $total_rejected++;
    } else {
        $total_pending++;
    }
}

$status_labels = [
    'draft'              => ['Draft',              '#6B7280'],
    'pending_department' => ['Pending Department', '#2563EB'],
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
    <title>My Payment History — SIPMS</title>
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
        .page-title { color: var(--wcu-navy); font-weight: 700; font-size: 22px; margin-bottom: 6px; }
        .page-sub { color: #6B7280; font-size: 14px; margin-bottom: 24px; }

        .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px; margin-bottom: 24px; }
        .stat-card { background: #fff; border-radius: 10px; padding: 20px 22px; box-shadow: 0 6px 20px rgba(27,58,92,0.05); border-left: 4px solid var(--wcu-navy); }
        .stat-card .num { font-size: 24px; font-weight: 700; color: var(--wcu-navy); line-height: 1.1; }
        .stat-card .lbl { font-size: 12px; color: #6B7280; text-transform: uppercase; letter-spacing: 0.5px; margin-top: 6px; }
        .stat-card.paid { border-left-color: #198754; }
        .stat-card.paid .num { color: #0F5132; }
        .stat-card.pending { border-left-color: #2563EB; }
        .stat-card.pending .num { color: #1E40AF; }
        .stat-card.rej { border-left-color: #dc3545; }
        .stat-card.rej .num { color: #842029; }

        .panel { background: #fff; border-radius: 10px; padding: 24px; box-shadow: 0 6px 20px rgba(27,58,92,0.05); }
        .panel h5 { color: var(--wcu-navy); font-weight: 600; font-size: 16px; margin-bottom: 16px; padding-bottom: 10px; border-bottom: 1px solid var(--wcu-border); display: flex; align-items: center; gap: 10px; }
        .panel h5 .count { background: #EEF3F9; color: var(--wcu-navy); padding: 2px 10px; border-radius: 12px; font-size: 12px; font-weight: 600; }

        .table { font-size: 14px; margin-bottom: 0; }
        .table th { font-size: 12px; text-transform: uppercase; letter-spacing: 0.4px; color: #6B7280; border-bottom: 2px solid var(--wcu-border); font-weight: 600; }
        .table td { vertical-align: middle; }
        .badge-soft { font-size: 11px; padding: 4px 10px; border-radius: 20px; font-weight: 600; display: inline-block; }
        .ref-pill { display: inline-block; background: #EEF3F9; color: var(--wcu-navy); font-family: monospace; font-size: 12px; font-weight: 700; padding: 3px 10px; border-radius: 10px; }
        .rej-note { font-size: 12px; color: #842029; margin-top: 4px; font-style: italic; }

        /* NEW PDF BUTTON STYLE WITH TEXT */
        .btn-pdf-small {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            background: #dc3545;
            color: #fff !important;
            padding: 5px 12px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 600;
            text-decoration: none;
            transition: background 0.15s, transform 0.15s;
            white-space: nowrap;
        }
        .btn-pdf-small:hover {
            background: #b02a37;
            transform: translateY(-2px);
        }

        .empty { text-align: center; padding: 50px 30px; color: #9CA3AF; font-size: 14px; }
        .empty i { font-size: 42px; color: #D1D5DB; display: block; margin-bottom: 14px; }

        @media (max-width: 700px) {
            .topbar-title { font-size: 13px; }
            .topbar-sub { display: none; }
            .table-responsive { font-size: 12px; }
        }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University — SIPMS</div>
            <div class="topbar-sub">My Payment History</div>
        </div>
        <div class="topbar-right">
            <a href="dashboard.php"><i class="bi bi-arrow-left"></i> Dashboard</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">

    <div class="page-title">My Payment History</div>
    <div class="page-sub">Every payment request you've been part of — from submission to payout.</div>

    <div class="stats">
        <div class="stat-card paid">
            <div class="num"><?php echo number_format($total_paid, 2); ?> ETB</div>
            <div class="lbl">Total Received</div>
        </div>
        <div class="stat-card pending">
            <div class="num"><?php echo $total_pending; ?></div>
            <div class="lbl">In Progress</div>
        </div>
        <div class="stat-card rej">
            <div class="num"><?php echo $total_rejected; ?></div>
            <div class="lbl">Rejected</div>
        </div>
    </div>

    <div class="panel">
        <h5>
            <i class="bi bi-clock-history"></i> All Payment Requests
            <span class="count"><?php echo count($requests); ?></span>
        </h5>

        <?php if (empty($requests)): ?>
            <div class="empty">
                <i class="bi bi-inbox"></i>
                You haven't been part of any payment batch yet.<br>
                <span style="font-size:13px;">Once the CS Department adds you to a batch, your history will appear here.</span>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Batch</th>
                            <th>Semester / Year</th>
                            <th>Status</th>
                            <th style="text-align:right;">Amount</th>
                            <th>TeleBirr Ref</th>
                            <th>Paid On</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($requests as $i => $r): ?>
                            <?php $st = $status_labels[$r['status']] ?? [$r['status'], '#6B7280']; ?>
                            <tr>
                                <td style="color:#9CA3AF;">#<?php echo (int)$r['request_id']; ?></td>
                                <td>
                                    <strong style="color:var(--wcu-navy);"><?php echo htmlspecialchars($r['batch_name'] ?? '—'); ?></strong>
                                    <?php if (!empty($r['batch_created'])): ?>
                                        <div style="font-size:11px;color:#9CA3AF;margin-top:2px;">
                                            Added <?php echo htmlspecialchars(date('M j, Y', strtotime($r['batch_created']))); ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo htmlspecialchars($r['semester'] ?? '—'); ?> / <?php echo (int)($r['year'] ?? 0); ?></td>
                                <td>
                                    <span class="badge-soft" style="background:<?php echo $st[1]; ?>22;color:<?php echo $st[1]; ?>;">
                                        <?php echo htmlspecialchars($st[0]); ?>
                                    </span>
                                    <?php if ($r['status'] === 'rejected' && !empty($r['rejection_reason'])): ?>
                                        <div class="rej-note">Reason: <?php echo htmlspecialchars($r['rejection_reason']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td style="text-align:right;font-weight:700;color:<?php echo $r['status'] === 'paid' ? '#198754' : '#374151'; ?>;">
                                    <?php echo $r['amount'] ? number_format((float)$r['amount'], 2) . ' ETB' : '—'; ?>
                                </td>
                                <td>
                                    <?php if (!empty($r['reference'])): ?>
                                        <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                                            <span class="ref-pill"><?php echo htmlspecialchars($r['reference']); ?></span>
                                            <!-- UPDATED PDF BUTTON WITH TEXT -->
                                            <a href="download_receipt.php?ref=<?php echo urlencode($r['reference']); ?>" class="btn-pdf-small" title="Download PDF Receipt">
                                                <i class="bi bi-file-earmark-pdf"></i> Download PDF
                                            </a>
                                        </div>
                                    <?php else: ?>
                                        <span style="color:#9CA3AF;">—</span>
                                    <?php endif; ?>
                                </td>
                                <td style="font-size:12px;color:#6B7280;">
                                    <?php echo !empty($r['txn_date']) ? htmlspecialchars(date('M j, Y', strtotime($r['txn_date']))) : '—'; ?>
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