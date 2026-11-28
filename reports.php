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
$export    = $_GET['export'] ?? '';

// ---------- DATE FILTERS ----------
$start_date = trim($_GET['start_date'] ?? '');
$end_date   = trim($_GET['end_date'] ?? '');

$where = "WHERE 1=1";
$params = [];

if ($start_date !== '') {
    $where .= " AND DATE(t.processed_at) >= ?";
    $params[] = $start_date;
}
if ($end_date !== '') {
    $where .= " AND DATE(t.processed_at) <= ?";
    $params[] = $end_date;
}

// ---------- FETCH DATA ----------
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
    $where
    ORDER BY t.transaction_id DESC
";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$txns = $stmt->fetchAll();

$total_amount = 0;
foreach ($txns as $t) $total_amount += (float)$t['amount'];
$total_count = count($txns);

// =========================================================
// EXPORT: CSV
// =========================================================
if ($export === 'csv') {
    if (!csrf_verify($_GET['token'] ?? '')) {
        flash_set('error', 'Security check failed', 'The export link is invalid or expired.');
        header('Location: reports.php');
        exit;
    }

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="SIPMS_Payment_Report_' . date('Y-m-d') . '.csv"');

    $out = fopen('php://output', 'w');
    fputcsv($out, ['Transaction ID', 'Reference', 'Student Name', 'Student ID', 'Phone', 'Batch', 'Organization', 'Amount (ETB)', 'Status', 'Processed By', 'Date']);

    foreach ($txns as $t) {
        fputcsv($out, [
            $t['transaction_id'], $t['reference'], $t['student_name'], $t['institution_id'],
            $t['phone'] ?? '', $t['batch_name'] ?? '', $t['org_name'] ?? '',
            number_format((float)$t['amount'], 2, '.', ''), $t['txn_status'],
            $t['processed_by_name'] ?? '', $t['processed_at'],
        ]);
    }

    fputcsv($out, []);
    fputcsv($out, ['', '', '', '', '', '', '', 'TOTAL', number_format($total_amount, 2, '.', ''), '', '', '']);
    fclose($out);

    try {
        $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_type, ip_address) VALUES (?, 'EXPORT_PAYMENT_REPORT_CSV', 'report', ?)");
        $log->execute([$_SESSION['user_id'], $_SERVER['REMOTE_ADDR'] ?? null]);
    } catch (Exception $e) {}
    exit;
}

// =========================================================
// EXPORT: PDF (Landscape)
// =========================================================
if ($export === 'pdf') {
    if (!csrf_verify($_GET['token'] ?? '')) {
        flash_set('error', 'Security check failed', 'The export link is invalid or expired.');
        header('Location: reports.php');
        exit;
    }
    
    if (!file_exists(__DIR__ . '/lib/fpdf/fpdf.php')) {
        die('PDF library not installed. Please check lib/fpdf/.');
    }
    require_once __DIR__ . '/lib/fpdf/fpdf.php';

    class ReportPDF extends FPDF {
        function Header() {
            // Navy Top Bar
            $this->SetFillColor(27, 58, 92);
            $this->Rect(0, 0, 297, 25, 'F');
            $this->SetFillColor(212, 160, 23);
            $this->Rect(0, 25, 297, 2, 'F');

            // Logo
            $logo = __DIR__ . '/assets/images/wcu-logo.png';
            if (file_exists($logo)) {
                try { $this->Image($logo, 10, 4, 16, 16, 'PNG'); } catch (Throwable $e) {}
            }

            // Title
            $this->SetTextColor(255, 255, 255);
            $this->SetFont('Helvetica', 'B', 14);
            $this->SetXY(30, 6);
            $this->Cell(0, 6, 'Wachemo University — SIPMS', 0, 1, 'L');
            $this->SetFont('Helvetica', '', 10);
            $this->SetX(30);
            $this->Cell(0, 5, 'Official TeleBirr Payment Report', 0, 1, 'L');

            $this->SetY(32);
            $this->SetTextColor(0, 0, 0);
        }

        function Footer() {
            $this->SetY(-15);
            $this->SetFont('Helvetica', 'I', 8);
            $this->SetTextColor(107, 114, 128);
            $this->Cell(0, 10, 'Generated on ' . date('F j, Y \a\t g:i A') . ' | Page ' . $this->PageNo() . '/{nb}', 0, 0, 'C');
        }
    }

    $pdf = new ReportPDF('L', 'mm', 'A4');
    $pdf->AliasNbPages();
    $pdf->AddPage();
    $pdf->SetMargins(10, 10, 10);

    // Date range info
    $pdf->SetFont('Helvetica', '', 10);
    $pdf->SetTextColor(80, 80, 80);
    $date_range = "All Time";
    if ($start_date && $end_date) $date_range = "$start_date to $end_date";
    elseif ($start_date) $date_range = "From $start_date";
    elseif ($end_date) $date_range = "Up to $end_date";
    
    $pdf->Cell(0, 7, 'Date Range: ' . $date_range . '  |  Total Transactions: ' . $total_count . '  |  Grand Total: ' . number_format($total_amount, 2) . ' ETB', 0, 1, 'L');
    $pdf->Ln(3);

    // Table Header
    $pdf->SetFillColor(27, 58, 92);
    $pdf->SetTextColor(255, 255, 255);
    $pdf->SetFont('Helvetica', 'B', 9);
    
    $pdf->Cell(12, 10, '#', 1, 0, 'C', true);
    $pdf->Cell(35, 10, 'Reference', 1, 0, 'C', true);
    $pdf->Cell(50, 10, 'Student Name', 1, 0, 'L', true);
    $pdf->Cell(25, 10, 'Student ID', 1, 0, 'L', true);
    $pdf->Cell(40, 10, 'Batch', 1, 0, 'L', true);
    $pdf->Cell(45, 10, 'Organization', 1, 0, 'L', true);
    $pdf->Cell(30, 10, 'Amount (ETB)', 1, 0, 'R', true);
    $pdf->Cell(30, 10, 'Date', 1, 1, 'C', true);

    // Table Body
    $pdf->SetTextColor(0, 0, 0);
    $pdf->SetFont('Helvetica', '', 8);
    $i = 1;
    
    foreach ($txns as $t) {
        if ($pdf->GetY() > 190) {
            $pdf->AddPage();
            // Repeat Header
            $pdf->SetFillColor(27, 58, 92);
            $pdf->SetTextColor(255, 255, 255);
            $pdf->SetFont('Helvetica', 'B', 9);
            $pdf->Cell(12, 10, '#', 1, 0, 'C', true);
            $pdf->Cell(35, 10, 'Reference', 1, 0, 'C', true);
            $pdf->Cell(50, 10, 'Student Name', 1, 0, 'L', true);
            $pdf->Cell(25, 10, 'Student ID', 1, 0, 'L', true);
            $pdf->Cell(40, 10, 'Batch', 1, 0, 'L', true);
            $pdf->Cell(45, 10, 'Organization', 1, 0, 'L', true);
            $pdf->Cell(30, 10, 'Amount (ETB)', 1, 0, 'R', true);
            $pdf->Cell(30, 10, 'Date', 1, 1, 'C', true);
            $pdf->SetTextColor(0, 0, 0);
            $pdf->SetFont('Helvetica', '', 8);
        }

        $pdf->Cell(12, 8, $i++, 1, 0, 'C');
        $pdf->Cell(35, 8, $t['reference'], 1, 0, 'L');
        $pdf->Cell(50, 8, substr($t['student_name'], 0, 30), 1, 0, 'L');
        $pdf->Cell(25, 8, $t['institution_id'], 1, 0, 'L');
        $pdf->Cell(40, 8, substr($t['batch_name'] ?? '—', 0, 25), 1, 0, 'L');
        $pdf->Cell(45, 8, substr($t['org_name'] ?? '—', 0, 28), 1, 0, 'L');
        $pdf->Cell(30, 8, number_format((float)$t['amount'], 2), 1, 0, 'R');
        $pdf->Cell(30, 8, date('Y-m-d', strtotime($t['processed_at'])), 1, 1, 'C');
    }

    // Footer Total
    $pdf->SetFont('Helvetica', 'B', 9);
    $pdf->SetFillColor(240, 251, 244);
    $pdf->Cell(237, 10, 'GRAND TOTAL', 1, 0, 'R', true);
    $pdf->Cell(30, 10, number_format($total_amount, 2), 1, 1, 'R', true);

    $pdf->Output('D', 'SIPMS_Payment_Report_' . date('Y-m-d') . '.pdf');

    try {
        $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_type, ip_address) VALUES (?, 'EXPORT_PAYMENT_REPORT_PDF', 'report', ?)");
        $log->execute([$_SESSION['user_id'], $_SERVER['REMOTE_ADDR'] ?? null]);
    } catch (Exception $e) {}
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

        /* Filter Bar */
        .filter-bar { background: #fff; border-radius: 12px; padding: 20px 24px; box-shadow: 0 6px 20px rgba(27,58,92,0.05); margin-bottom: 24px; display: flex; gap: 16px; align-items: flex-end; flex-wrap: wrap; }
        .filter-group { flex: 1; min-width: 200px; }
        .filter-label { font-size: 12px; font-weight: 700; color: #4B5563; text-transform: uppercase; letter-spacing: 0.4px; margin-bottom: 6px; display: block; }
        .filter-input { width: 100%; padding: 10px 14px; border: 1.5px solid var(--wcu-border); border-radius: 8px; font-size: 14px; }
        .filter-input:focus { border-color: var(--wcu-navy); outline: none; box-shadow: 0 0 0 3px rgba(27,58,92,0.08); }
        
        .btn-filter { background: var(--wcu-navy); color: #fff; border: none; padding: 11px 24px; border-radius: 8px; font-weight: 600; font-size: 14px; display: inline-flex; align-items: center; gap: 6px; min-height: 44px; }
        .btn-filter:hover { background: var(--wcu-navy-dark); color: #fff; }
        .btn-clear { background: #F4F5F7; color: #6B7280; border: 1.5px solid var(--wcu-border); padding: 11px 20px; border-radius: 8px; font-weight: 600; font-size: 14px; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; min-height: 44px; }
        .btn-clear:hover { background: #E5E7EB; color: #374151; }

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

        .btn-export { font-size: 13px; padding: 8px 16px; border-radius: 8px; font-weight: 600; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; border: none; cursor: pointer; }
        .btn-excel { background: #198754; color: #fff; }
        .btn-excel:hover { background: #146c43; color: #fff; }
        .btn-pdf { background: #dc3545; color: #fff; }
        .btn-pdf:hover { background: #b02a37; color: #fff; }

        .table { font-size: 14px; margin-bottom: 0; }
        .table th { font-size: 11px; text-transform: uppercase; letter-spacing: 0.4px; color: #6B7280; border-bottom: 2px solid var(--wcu-border); font-weight: 600; white-space: nowrap; }
        .table td { vertical-align: middle; }
        .table tfoot td { font-weight: 700; color: var(--wcu-navy); background: #F4F5F7; }

        .empty { text-align: center; padding: 40px; color: #9CA3AF; font-size: 14px; }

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
    <div class="page-sub">Internship payment summary &middot; Generated on <?php echo date('F j, Y'); ?> by <?php echo htmlspecialchars($full_name); ?></div>

    <?php echo flash_render(); ?>

    <!-- FILTER BAR -->
    <form method="GET" action="reports.php" class="filter-bar">
        <div class="filter-group">
            <label class="filter-label">From Date</label>
            <input type="date" name="start_date" class="filter-input" value="<?php echo htmlspecialchars($start_date); ?>">
        </div>
        <div class="filter-group">
            <label class="filter-label">To Date</label>
            <input type="date" name="end_date" class="filter-input" value="<?php echo htmlspecialchars($end_date); ?>">
        </div>
        <div style="display:flex;gap:8px;">
            <button type="submit" class="btn-filter"><i class="bi bi-funnel"></i> Filter</button>
            <?php if ($start_date !== '' || $end_date !== ''): ?>
                <a href="reports.php" class="btn-clear"><i class="bi bi-x-circle"></i> Clear</a>
            <?php endif; ?>
        </div>
    </form>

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
                <a href="reports.php?export=csv&token=<?php echo urlencode(csrf_token()); ?>&start_date=<?php echo urlencode($start_date); ?>&end_date=<?php echo urlencode($end_date); ?>" class="btn-export btn-excel">
                    <i class="bi bi-file-earmark-excel"></i> Export Excel (CSV)
                </a>
                <a href="reports.php?export=pdf&token=<?php echo urlencode(csrf_token()); ?>&start_date=<?php echo urlencode($start_date); ?>&end_date=<?php echo urlencode($end_date); ?>" class="btn-export btn-pdf">
                    <i class="bi bi-file-earmark-pdf"></i> Download PDF
                </a>
            </div>
        </h5>

        <?php if (empty($txns)): ?>
            <div class="empty">No transactions found for the selected period.</div>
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