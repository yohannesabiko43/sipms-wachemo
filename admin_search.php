<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if ($_SESSION['role'] !== 'admin') {
    header('Location: dashboard.php');
    exit;
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

$search_query = trim($_GET['q'] ?? '');
$results = [];

if ($search_query !== '') {
    $stmt = $pdo->prepare("
        SELECT 
            u.user_id, u.full_name, u.institution_id, u.phone, u.email, u.account_status,
            ir.org_name, ir.start_date, ir.end_date, ir.submitted_at,
            cl.letter_id, cl.file_path,
            pr.status AS request_status, pr.rejection_reason,
            pb.batch_name, pb.batch_id,
            t.reference, t.amount, t.processed_at
        FROM users u
        LEFT JOIN internship_returns ir ON ir.student_id = u.user_id
        LEFT JOIN completion_letters cl ON cl.student_id = u.user_id
        LEFT JOIN payment_requests pr ON pr.student_id = u.user_id
        LEFT JOIN payment_batches pb ON pb.batch_id = pr.batch_id
        LEFT JOIN telebirr_transactions t ON t.request_id = pr.request_id
        WHERE u.role = 'student' 
          AND (u.full_name LIKE ? OR u.institution_id LIKE ?)
        ORDER BY u.full_name ASC
    ");
    $stmt->execute(["%$search_query%", "%$search_query%"]);
    $results = $stmt->fetchAll();
}

$status_map = [
    'submitted'          => ['Submitted',          '#6B7280'],
    'pending_department' => ['Pending Dept',       '#2563EB'],
    'pending_college'    => ['Pending College',    '#D4A017'],
    'pending_academic_vp'=> ['Pending Acad VP',    '#2563EB'],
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
    <title>Global Search — SIPMS</title>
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

        .search-panel { background: #fff; border-radius: 12px; padding: 24px; box-shadow: 0 8px 30px rgba(27,58,92,0.06); margin-bottom: 30px; }
        .search-form { display: flex; gap: 12px; }
        .search-input { flex: 1; padding: 14px 20px; border: 1.5px solid var(--wcu-border); border-radius: 10px; font-size: 16px; outline: none; }
        .search-input:focus { border-color: var(--wcu-navy); box-shadow: 0 0 0 4px rgba(27,58,92,0.08); }
        .btn-search { background: var(--wcu-navy); color: #fff; border: none; padding: 14px 28px; border-radius: 10px; font-weight: 600; font-size: 16px; cursor: pointer; display: flex; align-items: center; gap: 8px; }
        .btn-search:hover { background: var(--wcu-navy-dark); }

        .result-card { background: #fff; border-radius: 12px; padding: 24px; box-shadow: 0 6px 20px rgba(27,58,92,0.05); margin-bottom: 20px; border-left: 5px solid var(--wcu-navy); }
        .result-header { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 16px; border-bottom: 1px solid var(--wcu-border); padding-bottom: 16px; }
        .result-name { font-size: 18px; font-weight: 800; color: var(--wcu-navy); margin: 0; }
        .result-meta { font-size: 13px; color: #6B7280; margin-top: 4px; }
        
        .data-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px; }
        .data-item .k { font-size: 11px; text-transform: uppercase; letter-spacing: 0.5px; font-weight: 700; color: #9CA3AF; margin-bottom: 4px; }
        .data-item .v { font-size: 14px; font-weight: 600; color: #374151; }
        
        .badge-soft { font-size: 12px; padding: 5px 12px; border-radius: 20px; font-weight: 700; display: inline-block; }
        .empty { text-align: center; padding: 40px; color: #9CA3AF; font-size: 15px; }
        
        .link-doc { display: inline-flex; align-items: center; gap: 6px; background: #EEF3F9; color: var(--wcu-navy); padding: 6px 12px; border-radius: 6px; font-size: 12px; font-weight: 600; text-decoration: none; margin-top: 5px; }
        .link-doc:hover { background: #DCE6F1; color: var(--wcu-navy); }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University — SIPMS</div>
            <div class="topbar-sub">Global Search</div>
        </div>
        <div class="topbar-right">
            <a href="admin.php"><i class="bi bi-arrow-left"></i> Back to Admin Panel</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">

    <div class="page-title">Student Global Search</div>
    <div class="page-sub">Search by Name or University ID to see the complete 360-degree student profile.</div>

    <div class="search-panel">
        <form method="GET" action="admin_search.php" class="search-form">
            <input type="text" name="q" class="search-input" placeholder="e.g. Jake Paul or WCU1501010" value="<?php echo htmlspecialchars($search_query); ?>" autofocus>
            <button type="submit" class="btn-search"><i class="bi bi-search"></i> Search</button>
        </form>
    </div>

    <?php if ($search_query !== ''): ?>
        <?php if (empty($results)): ?>
            <div class="empty">
                <i class="bi bi-person-x" style="font-size: 48px; color: #D1D5DB; display: block; margin-bottom: 12px;"></i>
                No students found matching "<strong><?php echo htmlspecialchars($search_query); ?></strong>"
            </div>
        <?php else: ?>
            <?php foreach ($results as $r): ?>
                <?php 
                    $req_status = $r['request_status'] ?? 'not_submitted';
                    $st = $status_map[$req_status] ?? ['Not Submitted', '#9CA3AF'];
                ?>
                <div class="result-card">
                    <div class="result-header">
                        <div>
                            <h4 class="result-name"><?php echo htmlspecialchars($r['full_name']); ?></h4>
                            <div class="result-meta">
                                ID: <strong><?php echo htmlspecialchars($r['institution_id']); ?></strong> &middot; 
                                Phone: <?php echo htmlspecialchars($r['phone'] ?? '—'); ?> &middot; 
                                Account: <span style="text-transform: capitalize; font-weight: 700; color: <?php echo $r['account_status'] === 'active' ? '#198754' : '#dc3545'; ?>;"><?php echo htmlspecialchars($r['account_status']); ?></span>
                            </div>
                        </div>
                        <div>
                            <span class="badge-soft" style="background: <?php echo $st[1]; ?>22; color: <?php echo $st[1]; ?>;">
                                <i class="bi bi-circle-fill" style="font-size: 8px; margin-right: 4px;"></i>
                                <?php echo htmlspecialchars($st[0]); ?>
                            </span>
                        </div>
                    </div>

                    <div class="data-grid">
                        <!-- Internship Data -->
                        <div class="data-item">
                            <div class="k">Organization</div>
                            <div class="v"><?php echo htmlspecialchars($r['org_name'] ?? 'Not submitted'); ?></div>
                            <?php if ($r['start_date']): ?>
                                <div style="font-size: 12px; color: #9CA3AF; margin-top: 4px;"><?php echo htmlspecialchars($r['start_date']); ?> to <?php echo htmlspecialchars($r['end_date']); ?></div>
                            <?php endif; ?>
                        </div>

                        <!-- Letter Data -->
                        <div class="data-item">
                            <div class="k">Completion Letter</div>
                            <div class="v">
                                <?php if ($r['letter_id']): ?>
                                    <span style="color: #198754;"><i class="bi bi-check-circle-fill"></i> Uploaded</span>
                                    <br>
                                    <a href="download_letter.php?id=<?php echo (int)$r['letter_id']; ?>" target="_blank" class="link-doc"><i class="bi bi-file-earmark-pdf"></i> View Letter</a>
                                <?php else: ?>
                                    <span style="color: #dc3545;"><i class="bi bi-x-circle-fill"></i> Missing</span>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- Batch Data -->
                        <div class="data-item">
                            <div class="k">Payment Batch</div>
                            <div class="v">
                                <?php if ($r['batch_name']): ?>
                                    <?php echo htmlspecialchars($r['batch_name']); ?>
                                <?php else: ?>
                                    <span style="color: #9CA3AF;">Not in a batch yet</span>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- TeleBirr Data -->
                        <div class="data-item">
                            <div class="k">TeleBirr Receipt</div>
                            <div class="v">
                                <?php if ($r['reference']): ?>
                                    <span style="color: #0E7C3A; font-family: monospace; font-weight: 800;"><?php echo htmlspecialchars($r['reference']); ?></span>
                                    <div style="font-size: 12px; margin-top: 4px;">Amount: <?php echo number_format((float)$r['amount'], 2); ?> ETB</div>
                                <?php else: ?>
                                    <span style="color: #9CA3AF;">No payment yet</span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <?php if ($r['request_status'] === 'rejected' && $r['rejection_reason']): ?>
                        <div style="margin-top: 16px; padding: 12px; background: #FEF2F3; border-left: 3px solid #dc3545; border-radius: 6px; font-size: 13px; color: #842029;">
                            <strong>Rejection Reason:</strong> <?php echo htmlspecialchars($r['rejection_reason']); ?>
                        </div>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    <?php endif; ?>

</main>
</body>
</html>