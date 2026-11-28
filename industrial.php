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

$full_name = $_SESSION['full_name'];

$stmt = $pdo->query("
    SELECT pb.*,
        u.full_name AS created_by_name,
        (SELECT COUNT(*) FROM payment_requests WHERE batch_id = pb.batch_id) AS student_count
    FROM payment_batches pb
    LEFT JOIN users u ON u.user_id = pb.created_by
    ORDER BY pb.batch_id DESC
");
$batches = $stmt->fetchAll();

$pending_review = [];
$past_approved  = [];
$rejected       = [];

foreach ($batches as $b) {
    if ($b['status'] === 'pending_industrial') {
        $pending_review[] = $b;
    } elseif ($b['status'] === 'rejected') {
        $rejected[] = $b;
    } elseif (in_array($b['status'], ['pending_finance','paid'])) {
        $past_approved[] = $b;
    }
}

$org_count = (int)$pdo->query("SELECT COUNT(*) FROM organizations")->fetchColumn();

$status_labels = [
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
    <title>Industrial Linkage — SIPMS</title>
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
        .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 16px; margin-bottom: 24px; }
        .stat-card { background: #fff; border-radius: 10px; padding: 18px 20px; box-shadow: 0 6px 20px rgba(27,58,92,0.05); border-left: 4px solid var(--wcu-navy); }
        .stat-card .num { font-size: 26px; font-weight: 700; color: var(--wcu-navy); }
        .stat-card .lbl { font-size: 12px; color: #6B7280; text-transform: uppercase; letter-spacing: 0.5px; margin-top: 2px; }
        .stat-card.review { border-left-color: #EA580C; }
        .stat-card.review .num { color: #C2410C; }
        .stat-card.approved { border-left-color: #198754; }
        .stat-card.approved .num { color: #0F5132; }
        .stat-card.rej { border-left-color: #dc3545; }
        .stat-card.rej .num { color: #842029; }
        .stat-card.orgs { border-left-color: #D4A017; }
        .stat-card.orgs .num { color: #8A6300; }
        .panel { background: #fff; border-radius: 10px; padding: 24px; box-shadow: 0 6px 20px rgba(27,58,92,0.05); margin-bottom: 24px; }
        .panel h5 { color: var(--wcu-navy); font-weight: 600; font-size: 16px; margin-bottom: 16px; padding-bottom: 10px; border-bottom: 1px solid var(--wcu-border); display: flex; align-items: center; gap: 10px; }
        .panel h5 .count { background: #EEF3F9; color: var(--wcu-navy); padding: 2px 10px; border-radius: 12px; font-size: 12px; font-weight: 600; }
        .panel h5 .btn-right { margin-left: auto; }
        .table { font-size: 14px; margin-bottom: 0; }
        .table th { font-size: 12px; text-transform: uppercase; letter-spacing: 0.4px; color: #6B7280; border-bottom: 2px solid var(--wcu-border); font-weight: 600; }
        .table td { vertical-align: middle; }
        .badge-soft { font-size: 11px; padding: 4px 10px; border-radius: 20px; font-weight: 600; display: inline-block; }
        
        .btn-review { background: var(--wcu-navy); color: #fff; border: none; padding: 8px 18px; border-radius: 8px; font-weight: 600; font-size: 13px; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; }
        .btn-review:hover { background: var(--wcu-navy-dark); color: #fff; }
        .btn-add-org { background: var(--wcu-gold); color: #fff; border: none; padding: 8px 16px; border-radius: 8px; font-weight: 600; font-size: 13px; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; }
        .btn-add-org:hover { background: #B8860B; color: #fff; }
        
        /* CHAT BUTTON */
        .btn-chat { background: var(--wcu-gold); color: #fff; border: none; padding: 8px 18px; border-radius: 8px; font-weight: 600; font-size: 13px; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; margin-left: 4px; }
        .btn-chat:hover { background: #B8860B; color: #fff; }

        .empty { text-align: center; padding: 30px; color: #9CA3AF; font-size: 14px; }
        @media (max-width: 700px) { .topbar-title { font-size: 13px; } .topbar-sub { display: none; } .table-responsive { font-size: 13px; } }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University — SIPMS</div>
            <div class="topbar-sub">Industrial Linkage Directorate</div>
        </div>
        <div class="topbar-right">
            <a href="dashboard.php"><i class="bi bi-speedometer2"></i> Dashboard</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">

    <div class="page-title">Industrial Linkage Directorate</div>
    <div class="page-sub">Verify internship organizations and approve payment batches.</div>

    <?php echo flash_render(); ?>

    <div class="stats">
        <div class="stat-card review">
            <div class="num"><?php echo count($pending_review); ?></div>
            <div class="lbl">Awaiting Verification</div>
        </div>
        <div class="stat-card approved">
            <div class="num"><?php echo count($past_approved); ?></div>
            <div class="lbl">Verified & Forwarded</div>
        </div>
        <div class="stat-card rej">
            <div class="num"><?php echo count($rejected); ?></div>
            <div class="lbl">Rejected</div>
        </div>
        <div class="stat-card orgs">
            <div class="num"><?php echo $org_count; ?></div>
            <div class="lbl">Organizations</div>
        </div>
    </div>

    <div class="panel">
        <h5>
            <i class="bi bi-hourglass-split"></i> Batches Awaiting Verification
            <span class="count"><?php echo count($pending_review); ?></span>
            <a href="add_organization.php?token=<?php echo urlencode(csrf_token()); ?>" class="btn-add-org btn-right">
                <i class="bi bi-plus-circle"></i> Add Organization
            </a>
        </h5>

        <?php if (empty($pending_review)): ?>
            <div class="empty">No batches awaiting your verification right now.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Batch Name</th>
                            <th>Semester / Year</th>
                            <th>Students</th>
                            <th>Created</th>
                            <th style="text-align:right;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($pending_review as $b): ?>
                            <tr>
                                <td>#<?php echo (int)$b['batch_id']; ?></td>
                                <td><strong><?php echo htmlspecialchars($b['batch_name']); ?></strong></td>
                                <td><?php echo htmlspecialchars($b['semester']); ?> / <?php echo (int)$b['year']; ?></td>
                                <td><?php echo (int)$b['student_count']; ?></td>
                                <td style="font-size:12px;"><?php echo htmlspecialchars($b['created_at']); ?></td>
                                <td style="text-align:right; white-space:nowrap;">
                                    <a href="industrial_review.php?id=<?php echo (int)$b['batch_id']; ?>&token=<?php echo urlencode(csrf_token()); ?>" class="btn-review">
                                        <i class="bi bi-search"></i> Verify
                                    </a>
                                    <a href="batch_conversation.php?id=<?php echo (int)$b['batch_id']; ?>" class="btn-chat">
                                        <i class="bi bi-chat-dots-fill"></i> Chat
                                    </a>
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
            <i class="bi bi-check2-circle"></i> Previously Verified
            <span class="count"><?php echo count($past_approved); ?></span>
        </h5>

        <?php if (empty($past_approved)): ?>
            <div class="empty">No verified batches yet.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Batch Name</th>
                            <th>Students</th>
                            <th>Current Stage</th>
                            <th>Created</th>
                            <th style="text-align:right;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($past_approved as $b): ?>
                            <?php $st = $status_labels[$b['status']] ?? [$b['status'], '#6B7280']; ?>
                            <tr>
                                <td>#<?php echo (int)$b['batch_id']; ?></td>
                                <td><strong><?php echo htmlspecialchars($b['batch_name']); ?></strong></td>
                                <td><?php echo (int)$b['student_count']; ?></td>
                                <td><span class="badge-soft" style="background:<?php echo $st[1]; ?>22;color:<?php echo $st[1]; ?>;"><?php echo htmlspecialchars($st[0]); ?></span></td>
                                <td style="font-size:12px;"><?php echo htmlspecialchars($b['created_at']); ?></td>
                                <td style="text-align:right; white-space:nowrap;">
                                    <a href="batch_conversation.php?id=<?php echo (int)$b['batch_id']; ?>" class="btn-chat">
                                        <i class="bi bi-chat-dots-fill"></i> View Chat
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <?php if (!empty($rejected)): ?>
    <div class="panel">
        <h5>
            <i class="bi bi-x-circle"></i> Rejected Batches
            <span class="count"><?php echo count($rejected); ?></span>
        </h5>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Batch Name</th>
                        <th>Students</th>
                        <th>Created</th>
                        <th style="text-align:right;">Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rejected as $b): ?>
                        <tr>
                            <td>#<?php echo (int)$b['batch_id']; ?></td>
                            <td><strong><?php echo htmlspecialchars($b['batch_name']); ?></strong></td>
                            <td><?php echo (int)$b['student_count']; ?></td>
                            <td style="font-size:12px;"><?php echo htmlspecialchars($b['created_at']); ?></td>
                            <td style="text-align:right; white-space:nowrap;">
                                <a href="batch_conversation.php?id=<?php echo (int)$b['batch_id']; ?>" class="btn-chat">
                                    <i class="bi bi-chat-dots-fill"></i> View Chat
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

</main>

</body>
</html>