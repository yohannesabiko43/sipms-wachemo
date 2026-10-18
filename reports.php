<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if (!in_array($_SESSION['role'], ['finance', 'admin'], true)) {
    header('Location: dashboard.php');
    exit;
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

$full_name = $_SESSION['full_name'];
$role      = $_SESSION['role'];

$export = $_GET['export'] ?? '';

$sql = "
    SELECT
        t.transaction_id,
        t.reference,
        t.amount,
        t.status AS txn_status,
        t.processed_at,
        u.full_name AS student_name,
        u.institution_id,
        u.phone,
        ir.org_name,
        pb.batch_name,
        fin.full_name AS processed_by_name
    FROM telebirr_transactions t
    INNER JOIN users u ON u.user_id = t.student_id
    LEFT JOIN payment_requests pr ON pr.request_id = t.request_id
    LEFT JOIN payment_batches pb ON pb.batch_id = pr.batch_id
    LEFT JOIN internship_returns ir ON ir.return_id = pr.return_id
    LEFT JOIN users fin ON fin.user_id = t.processed_by
    ORDER BY t.transaction_id DESC
";
$txns = $pdo->query($sql)->fetchAll();

$total_amount = 0;
foreach ($txns as $t) $total_amount += (float)$t['amount'];
$total_count = count($txns);

// CSV EXPORT — requires valid CSRF token
if ($export === 'csv') {

    if (!csrf_verify($_GET['token'] ?? '')) {
        flash_set('error', 'Security check failed', 'The export link is invalid or expired.');
        header('Location: reports.php');
        exit;
    }

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="SIPMS_Payment_Report_' . date('Y-m-d') . '.csv"');

    $out = fopen('php://output', 'w');

    fputcsv($out, [
        'Transaction ID', 'Reference', 'Student Name', 'Student ID',
        'Phone', 'Batch', 'Organization', 'Amount (ETB)', 'Status', 'Processed By', 'Date'
    ]);

    foreach ($txns as $t) {
        fputcsv($out, [
            $t['transaction_id'],
            $t['reference'],
            $t['student_name'],
            $t['institution_id'],
            $t['phone'] ?? '',
            $t['batch_name'] ?? '',
            $t['org_name'] ?? '',
            number_format((float)$t['amount'], 2, '.', ''),
            $t['txn_status'],
            $t['processed_by_name'] ?? '',
            $t['processed_at'],
        ]);
    }

    fputcsv($out, []);
    fputcsv($out, ['', '', '', '', '', '', '', 'TOTAL', number_format($total_amount, 2, '.', ''), '', '', '']);

    fclose($out);

    // Log the export for audit
    try {
        $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_type, ip_address) VALUES (?, 'EXPORT_PAYMENT_REPORT', 'report', ?)");
        $log->execute([$_SESSION['user_id'], $_SERVER['REMOTE_ADDR'] ?? null]);
    } catch (Exception $e) { /* silent */ }

    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Payment Reports — SIPMS</title>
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

        .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px; margin-bottom: 24px; }
        .stat-card { background: #fff; border-radius: 10px; padding: 20px 22px; box-shadow: 0 6px 20px rgba(27,58,92,0.05); border-left: 4px solid var(--wcu-navy); }
        .stat-card .num { font-size: 24px; font-weight: 700; color: var(--wcu-navy); }
        .stat-card .lbl { font-size: 12px; color: #6B7280; text-transform: uppercase; letter-spacing: 0.5px; margin-top: 2px; }
        .stat-card.amount { border-left-color: #D4A017; }
        .stat-card.amount .num { color: #8A6300; }

        .panel { background: #fff; border-radius: 10px; padding: 24px; box-shadow: 0 6px 20px rgba(27,58,92,0.05); margin-bottom: 24px; }
        .panel h5 { color: var(--wcu-navy); font-weight: 600; font-size: 16px; margin-bottom: 16px; padding-bottom: 10px; border-bottom: 1px solid var(--wcu-border); display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
        .panel h5 .count { background: #EEF3F9; color: var(--wcu-navy); padding: 2px 10px; border-radius: 12px; font-size: 12px; font-weight: 600; }
        .panel h5 .actions { margin-left: auto; display: flex; gap: 8px; flex-wrap: wrap; }

        .btn-export {
            font-size: 13px; padding: 8px 16px; border-radius: 8px; font-weight: 600;
            text-decoration: none; display: inline-flex; align-items: center; gap: 6px;
            border: none; cursor: pointer;
        }
        .btn-excel { background: #198754; color: #fff; }
        .btn-excel:hover { background: #146c43; color: #fff; }
        .btn-pdf { background: var(--wcu-navy); color: #fff; }
        .btn-pdf:hover { background: var(--wcu-navy-dark); color: #fff; }

        .table { font-size: 14px; margin-bottom: 0; }
        .table th { font-size: 11px; text-transform: uppercase; letter-spacing: 0.4px; color: #6B7280; border-bottom: 2px solid var(--wcu-border); font-weight: 600; white-space: nowrap; }
        .table td { vertical-align: middle; }
        .table tfoot td { font-weight: 700; color: var(--wcu-navy); background: #F4F5F7; }

        .empty { text-align: center; padding: 40px; color: #9CA3AF; font-size: 14px; }

        @media print {
            .topbar, .no-print { display: none !important; }
            body { background: #fff; }
            .container-main { margin: 0; padding: 0; }
            .panel { box-shadow: none; border-radius: 0; border: none; padding: 0; }
            .table { font-size: 11px; }
        }

        @media (max-width: 700px) {
            .topbar-title { font-size: 13px; }
            .topbar-sub { display: none; }
        }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University — SIPMS</div>
            <div class="topbar-sub">Payment Reports</div>
        </div>
        <div class="topbar-right">
            <a href="<?php echo $role === 'admin' ? 'admin.php' : 'finance.php'; ?>"><i class="bi bi-arrow-left"></i> Back</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">

    <div class="page-title">Payment Reports</div>
    <div class="page-sub">
        Internship payment summary &middot; Generated on <?php echo date('F j, Y'); ?> by <?php echo htmlspecialchars($full_name); ?>
    </div>

    <?php echo flash_render(); ?>

    <div class="stats">
        <div class="stat-card">
            <div class="num"><?php echo $total_count; ?></div>
            <div class="lbl">Transactions</div>
        </div>
        <div class="stat-card amount">
            <div class="num"><?php echo number_format($total_amount, 2); ?> ETB</div>
            <div class="lbl">Total Paid</div>
        </div>
    </div>

    <div class="panel">
        <h5>
            <i class="bi bi-file-earmark-text"></i> TeleBirr Transactions
            <span class="count"><?php echo count($txns); ?></span>
            <div class="actions no-print">
                <a href="reports.php?export=csv&token=<?php echo urlencode(csrf_token()); ?>" class="btn-export btn-excel">
                    <i class="bi bi-file-earmark-excel"></i> Export Excel (CSV)
                </a>
                <button onclick="window.print();" class="btn-export btn-pdf">
                    <i class="bi bi-file-earmark-pdf"></i> Print / Save as PDF
                </button>
            </div>
        </h5>

        <?php if (empty($txns)): ?>
            <div class="empty">No transactions recorded yet. Payments will appear here once Finance processes them.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>Reference</th>
                            <th>Student</th>
                            <th>Student ID</th>
                            <th>Phone</th>
                            <th>Batch</th>
                            <th>Organization</th>
                            <th style="text-align:right;">Amount (ETB)</th>
                            <th>Status</th>
                            <th>Processed By</th>
                            <th>Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($txns as $t): ?>
                            <tr>
                                <td><?php echo (int)$t['transaction_id']; ?></td>
                                <td><strong style="font-family:monospace;font-size:13px;"><?php echo htmlspecialchars($t['reference']); ?></strong></td>
                                <td><?php echo htmlspecialchars($t['student_name']); ?></td>
                                <td><?php echo htmlspecialchars($t['institution_id']); ?></td>
                                <td><?php echo htmlspecialchars($t['phone'] ?: '—'); ?></td>
                                <td><?php echo htmlspecialchars($t['batch_name'] ?? '—'); ?></td>
                                <td><?php echo htmlspecialchars($t['org_name'] ?? '—'); ?></td>
                                <td style="text-align:right;font-weight:600;"><?php echo number_format((float)$t['amount'], 2); ?></td>
                                <td>
                                    <span style="font-size:11px;padding:3px 9px;border-radius:20px;background:#19875422;color:#198754;font-weight:600;">
                                        <?php echo htmlspecialchars($t['txn_status']); ?>
                                    </span>
                                </td>
                                <td style="font-size:12px;"><?php echo htmlspecialchars($t['processed_by_name'] ?? '—'); ?></td>
                                <td style="font-size:12px;white-space:nowrap;"><?php echo htmlspecialchars($t['processed_at']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="7" style="text-align:right;">TOTAL</td>
                            <td style="text-align:right;"><?php echo number_format($total_amount, 2); ?></td>
                            <td colspan="3"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        <?php endif; ?>
    </div>

</main>

</body>
</html>