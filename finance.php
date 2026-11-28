<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
// Allow both Finance Officer and Finance Head
if (!in_array($_SESSION['role'], ['finance', 'finance_head'], true)) {
    header('Location: dashboard.php');
    exit;
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

$user_id   = (int)$_SESSION['user_id'];
$full_name = $_SESSION['full_name'];
$role      = $_SESSION['role'];

$message = '';
$message_type = '';

// ---------- HANDLE FINANCE HEAD APPROVAL ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'approve_payment' && $role === 'finance_head') {
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        flash_set('error', 'Security check failed.', 'Please try again.');
        header('Location: finance.php');
        exit;
    }

    $batch_id = (int)$_POST['batch_id'];
    $pin_input = trim($_POST['pin'] ?? '');

    // 1. Verify PIN
    $pin_stmt = $pdo->prepare("SELECT finance_pin FROM users WHERE user_id = ? LIMIT 1");
    $pin_stmt->execute([$user_id]);
    $correct_pin = $pin_stmt->fetchColumn();

    if ($pin_input !== $correct_pin) {
        flash_set('error', 'Invalid PIN', 'The PIN you entered is incorrect. Funds were not released.');
        header('Location: finance.php');
        exit;
    }

    // 2. Execute Payment
    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("SELECT pr.request_id, pr.student_id, pr.amount, u.full_name, u.institution_id, u.phone FROM payment_requests pr JOIN users u ON u.user_id = pr.student_id WHERE pr.batch_id = ? AND pr.status = 'pending_finance'");
        $stmt->execute([$batch_id]);
        $students = $stmt->fetchAll();

        if (empty($students)) {
            throw new Exception("No pending students in this batch.");
        }

        $ins_txn = $pdo->prepare("INSERT INTO telebirr_transactions (request_id, student_id, amount, reference, status, processed_by) VALUES (?, ?, ?, ?, 'completed', ?)");
        $upd_req = $pdo->prepare("UPDATE payment_requests SET status = 'paid' WHERE request_id = ?");
        $notif = $pdo->prepare("INSERT INTO notifications (recipient_id, message, type) VALUES (?, ?, 'success')");

        $year = date('Y');
        $total_paid = 0;
        $batch_name = '';

        $b_stmt = $pdo->prepare("SELECT batch_name FROM payment_batches WHERE batch_id = ?");
        $b_stmt->execute([$batch_id]);
        $batch_name = $b_stmt->fetchColumn();

        foreach ($students as $s) {
            $ref = 'TB-' . $year . '-' . strtoupper(substr(uniqid('', true), -6));
            $ins_txn->execute([$s['request_id'], $s['student_id'], $s['amount'], $ref, $user_id]);
            $upd_req->execute([$s['request_id']]);
            
            $notif->execute([$s['student_id'], "Your payment has been released by the Finance Head. Amount: " . number_format($s['amount'], 2) . " ETB. Ref: $ref"]);
            $total_paid += $s['amount'];
        }

        $upd_batch = $pdo->prepare("UPDATE payment_batches SET status = 'paid' WHERE batch_id = ?");
        $upd_batch->execute([$batch_id]);

        $hist = $pdo->prepare("INSERT INTO batch_status_history (batch_id, status, changed_by, note) VALUES (?, 'paid', ?, 'Funds released by Finance Head')");
        $hist->execute([$batch_id, $user_id]);

        $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_id, target_type, ip_address) VALUES (?, 'RELEASE_FUNDS', ?, 'payment_batch', ?)");
        $log->execute([$user_id, $batch_id, $_SERVER['REMOTE_ADDR'] ?? null]);

        $pdo->commit();
        
        // Notify CS Dept
        notify_role($pdo, 'cs_dept', "Batch '{$batch_name}' has been fully paid. Total: " . number_format($total_paid, 2) . " ETB.");
        
        flash_set('success', 'Funds Released', 'Successfully paid ' . count($students) . ' students. Total: ' . number_format($total_paid, 2) . ' ETB.');
    } catch (Exception $e) {
        $pdo->rollBack();
        flash_set('error', 'Payment Failed', 'Error: ' . $e->getMessage());
    }
    header('Location: finance.php');
    exit;
}

// Fetch University Budget
$budget = 0.00;
$bank_name = 'Not Set';
$account_number = 'Not Set';
try {
    $b_stmt = $pdo->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('university_budget', 'university_bank_name', 'university_account_number')");
    while ($row = $b_stmt->fetch()) {
        if ($row['setting_key'] === 'university_budget') $budget = (float)$row['setting_value'];
        if ($row['setting_key'] === 'university_bank_name') $bank_name = $row['setting_value'];
        if ($row['setting_key'] === 'university_account_number') $account_number = $row['setting_value'];
    }
} catch (Exception $e) { /* silent */ }

// Fetch batches awaiting head approval
$pending_approvals = [];
if ($role === 'finance_head') {
    $pending_approvals = $pdo->query("
        SELECT pb.*, u.full_name AS officer_name,
            (SELECT COUNT(*) FROM payment_requests WHERE batch_id = pb.batch_id AND status = 'pending_finance') AS student_count
        FROM payment_batches pb 
        LEFT JOIN users u ON u.user_id = pb.created_by
        WHERE pb.status = 'pending_approval'
        ORDER BY pb.batch_id DESC
    ")->fetchAll();
}

// Batches at finance stage or already paid
$stmt = $pdo->query("
    SELECT pb.*,
        (SELECT COUNT(*) FROM payment_requests WHERE batch_id = pb.batch_id) AS student_count,
        (SELECT COUNT(*) FROM payment_requests WHERE batch_id = pb.batch_id AND status = 'paid') AS paid_count
    FROM payment_batches pb
    WHERE pb.status IN ('pending_finance','paid')
    ORDER BY pb.batch_id DESC
");
$batches = $stmt->fetchAll();

$pending_payment = [];
$completed       = [];

foreach ($batches as $b) {
    if ((int)$b['student_count'] === 0) continue;
    if ($b['status'] === 'pending_finance') {
        $pending_payment[] = $b;
    } elseif ($b['status'] === 'paid') {
        $completed[] = $b;
    }
}

// Stats
$total_tx    = (int)$pdo->query("SELECT COUNT(*) FROM telebirr_transactions WHERE status = 'completed'")->fetchColumn();
$total_amt   = (float)$pdo->query("SELECT COALESCE(SUM(amount),0) FROM telebirr_transactions WHERE status = 'completed'")->fetchColumn();
$pending_tx  = (int)$pdo->query("SELECT COUNT(*) FROM payment_requests WHERE status = 'pending_finance'")->fetchColumn();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Finance Office — SIPMS</title>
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

        /* TREASURY CARD */
        .treasury-card { background: linear-gradient(135deg, var(--wcu-navy) 0%, var(--wcu-navy-dark) 100%); color: #fff; border-radius: 16px; padding: 30px; margin-bottom: 24px; box-shadow: 0 10px 30px rgba(27,58,92,0.3); position: relative; overflow: hidden; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 20px; }
        .treasury-card::after { content: "\F4E1"; font-family: 'bootstrap-icons'; position: absolute; right: -20px; bottom: -40px; font-size: 180px; opacity: 0.05; transform: rotate(-15deg); }
        .treasury-info h4 { font-size: 14px; text-transform: uppercase; letter-spacing: 1px; opacity: 0.8; margin: 0 0 8px 0; font-weight: 700; }
        .treasury-balance { font-size: 42px; font-weight: 800; color: #fff; line-height: 1; }
        .treasury-balance small { font-size: 18px; color: var(--wcu-gold); margin-left: 8px; font-weight: 600; }
        .treasury-account { font-size: 14px; margin-top: 12px; opacity: 0.9; display: flex; gap: 16px; flex-wrap: wrap; }
        .treasury-account span { display: inline-flex; align-items: center; gap: 6px; }
        .treasury-account i { color: var(--wcu-gold); }

        .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 16px; margin-bottom: 24px; }
        .stat-card { background: #fff; border-radius: 10px; padding: 18px 20px; box-shadow: 0 6px 20px rgba(27,58,92,0.05); border-left: 4px solid var(--wcu-navy); }
        .stat-card .num { font-size: 26px; font-weight: 700; color: var(--wcu-navy); }
        .stat-card .lbl { font-size: 12px; color: #6B7280; text-transform: uppercase; letter-spacing: 0.5px; margin-top: 2px; }
        .stat-card.pending { border-left-color: #7C3AED; }
        .stat-card.pending .num { color: #5B21B6; }
        .stat-card.paid { border-left-color: #198754; }
        .stat-card.paid .num { color: #0F5132; }

        .panel { background: #fff; border-radius: 10px; padding: 24px; box-shadow: 0 6px 20px rgba(27,58,92,0.05); margin-bottom: 24px; }
        .panel h5 { color: var(--wcu-navy); font-weight: 600; font-size: 16px; margin-bottom: 16px; padding-bottom: 10px; border-bottom: 1px solid var(--wcu-border); display: flex; align-items: center; gap: 10px; }
        .panel h5 .count { background: #EEF3F9; color: var(--wcu-navy); padding: 2px 10px; border-radius: 12px; font-size: 12px; font-weight: 600; }

        .table { font-size: 14px; margin-bottom: 0; }
        .table th { font-size: 12px; text-transform: uppercase; letter-spacing: 0.4px; color: #6B7280; border-bottom: 2px solid var(--wcu-border); font-weight: 600; }
        .table td { vertical-align: middle; }

        .badge-soft { font-size: 11px; padding: 4px 10px; border-radius: 20px; font-weight: 600; display: inline-block; }

        .btn-review { background: var(--wcu-navy); color: #fff; border: none; padding: 8px 18px; border-radius: 8px; font-weight: 600; font-size: 13px; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; }
        .btn-review:hover { background: var(--wcu-navy-dark); color: #fff; }

        .btn-download { background: #dc3545; color: #fff; border: none; padding: 8px 18px; border-radius: 8px; font-weight: 600; font-size: 13px; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; }
        .btn-download:hover { background: #b02a37; color: #fff; }

        .btn-approve { background: #198754; color: #fff; border: none; padding: 8px 18px; border-radius: 8px; font-weight: 700; font-size: 13px; }
        .btn-approve:hover { background: #146c43; color: #fff; }

        .progress-mini { height: 6px; background: #E5E7EB; border-radius: 3px; overflow: hidden; margin-top: 4px; }
        .progress-mini span { display: block; height: 100%; background: #198754; }

        .empty { text-align: center; padding: 30px; color: #9CA3AF; font-size: 14px; }

        @media (max-width: 700px) {
            .topbar-title { font-size: 13px; }
            .topbar-sub { display: none; }
            .table-responsive { font-size: 13px; }
            .treasury-balance { font-size: 32px; }
        }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University — SIPMS</div>
            <div class="topbar-sub"><?php echo $role === 'finance_head' ? 'Finance Head Panel' : 'Finance Office Panel'; ?></div>
        </div>
        <div class="topbar-right">
            <?php echo render_notification_bell($pdo, $user_id); ?>
            <a href="dashboard.php"><i class="bi bi-speedometer2"></i> Dashboard</a>
            <a href="reports.php"><i class="bi bi-file-earmark-bar-graph"></i> Reports</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">

    <div class="page-title">Finance Office</div>
    <div class="page-sub"><?php echo $role === 'finance_head' ? 'Review and release funds for batches prepared by the Finance Officer.' : 'Process student payments via simulated TeleBirr.'; ?></div>

    <?php echo flash_render(); ?>

    <!-- TREASURY CARD -->
    <div class="treasury-card">
        <div class="treasury-info">
            <h4><i class="bi bi-safe2-fill"></i> University Treasury</h4>
            <div class="treasury-balance">
                <?php echo number_format($budget, 2); ?> <small>ETB</small>
            </div>
            <div class="treasury-account">
                <span><i class="bi bi-bank"></i> <?php echo htmlspecialchars($bank_name); ?></span>
                <span><i class="bi bi-credit-card-2-front"></i> <?php echo htmlspecialchars($account_number); ?></span>
            </div>
        </div>
    </div>

    <!-- FINANCE HEAD APPROVAL SECTION -->
    <?php if ($role === 'finance_head'): ?>
        <div class="panel" style="border-left: 5px solid var(--wcu-gold); background: #FFFCF0;">
            <h5 style="color: #8A6300; border-bottom-color: #FFE69C;">
                <i class="bi bi-shield-lock-fill"></i> Batches Awaiting Your Approval
                <span class="count" style="background: #FFF4DB; color: #8A6300;"><?php echo count($pending_approvals); ?></span>
            </h5>

            <?php if (empty($pending_approvals)): ?>
                <div class="empty">No batches are currently awaiting your approval.</div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Batch Name</th>
                                <th>Prepared By</th>
                                <th>Students</th>
                                <th style="text-align:right;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($pending_approvals as $b): ?>
                                <tr>
                                    <td>#<?php echo (int)$b['batch_id']; ?></td>
                                    <td><strong><?php echo htmlspecialchars($b['batch_name']); ?></strong></td>
                                    <td><?php echo htmlspecialchars($b['officer_name'] ?? 'Finance Officer'); ?></td>
                                    <td><?php echo (int)$b['student_count']; ?></td>
                                    <td style="text-align:right;">
                                        <button type="button" class="btn-approve" data-bs-toggle="modal" data-bs-target="#pinModal<?php echo $b['batch_id']; ?>">
                                            <i class="bi bi-unlock-fill"></i> Review & Release
                                        </button>

                                        <!-- PIN Modal -->
                                        <div class="modal fade" id="pinModal<?php echo $b['batch_id']; ?>" tabindex="-1">
                                            <div class="modal-dialog modal-dialog-centered">
                                                <div class="modal-content">
                                                    <form method="POST">
                                                        <?php echo csrf_field(); ?>
                                                        <input type="hidden" name="action" value="approve_payment">
                                                        <input type="hidden" name="batch_id" value="<?php echo (int)$b['batch_id']; ?>">
                                                        <div class="modal-header">
                                                            <h5 class="modal-title">Approve Payment</h5>
                                                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                        </div>
                                                        <div class="modal-body text-start">
                                                            <p class="mb-3">Enter your secure 4-digit PIN to release funds for <strong><?php echo htmlspecialchars($b['batch_name']); ?></strong>.</p>
                                                            <input type="password" name="pin" class="form-control text-center" style="font-size:24px; letter-spacing:10px;" maxlength="4" inputmode="numeric" placeholder="••••" required autofocus>
                                                        </div>
                                                        <div class="modal-footer">
                                                            <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                                                            <button type="submit" class="btn-approve">Confirm & Release</button>
                                                        </div>
                                                    </form>
                                                </div>
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="stats">
        <div class="stat-card pending">
            <div class="num"><?php echo $pending_tx; ?></div>
            <div class="lbl">Payments Pending</div>
        </div>
        <div class="stat-card paid">
            <div class="num"><?php echo $total_tx; ?></div>
            <div class="lbl">Total Paid</div>
        </div>
        <div class="stat-card">
            <div class="num"><?php echo number_format($total_amt, 2); ?> ETB</div>
            <div class="lbl">Total Amount Disbursed</div>
        </div>
    </div>

    <div class="panel">
        <h5>
            <i class="bi bi-hourglass-split"></i> Batches Awaiting Payment
            <span class="count"><?php echo count($pending_payment); ?></span>
        </h5>

        <?php if (empty($pending_payment)): ?>
            <div class="empty">No batches awaiting payment right now.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Batch Name</th>
                            <th>Semester / Year</th>
                            <th>Payment Progress</th>
                            <th style="text-align:right;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($pending_payment as $b): ?>
                            <?php $pct = $b['student_count'] > 0 ? round(($b['paid_count'] / $b['student_count']) * 100) : 0; ?>
                            <tr>
                                <td>#<?php echo (int)$b['batch_id']; ?></td>
                                <td><strong><?php echo htmlspecialchars($b['batch_name']); ?></strong></td>
                                <td><?php echo htmlspecialchars($b['semester']); ?> / <?php echo (int)$b['year']; ?></td>
                                <td style="min-width:160px;">
                                    <span style="font-size:12px;color:#6B7280;"><?php echo (int)$b['paid_count']; ?> / <?php echo (int)$b['student_count']; ?> paid</span>
                                    <div class="progress-mini"><span style="width:<?php echo $pct; ?>%;"></span></div>
                                </td>
                                <td style="text-align:right;">
                                    <a href="finance_review.php?id=<?php echo (int)$b['batch_id']; ?>&token=<?php echo urlencode(csrf_token()); ?>" class="btn-review">
                                        <i class="bi bi-phone"></i> Process Payments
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
            <i class="bi bi-check2-circle"></i> Completed Batches
            <span class="count"><?php echo count($completed); ?></span>
        </h5>

        <?php if (empty($completed)): ?>
            <div class="empty">No completed batches yet.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Batch Name</th>
                            <th>Students</th>
                            <th>Status</th>
                            <th>Completed</th>
                            <th style="text-align:right;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($completed as $b): ?>
                            <tr>
                                <td>#<?php echo (int)$b['batch_id']; ?></td>
                                <td><strong><?php echo htmlspecialchars($b['batch_name']); ?></strong></td>
                                <td><?php echo (int)$b['student_count']; ?></td>
                                <td><span class="badge-soft" style="background:#19875422;color:#198754;">Paid</span></td>
                                <td style="font-size:12px;"><?php echo htmlspecialchars($b['created_at']); ?></td>
                                <td style="text-align:right;">
                                    <?php if ($b['student_count'] > 0): ?>
                                        <a href="download_receipt.php?batch=<?php echo (int)$b['batch_id']; ?>" class="btn-download">
                                            <i class="bi bi-file-earmark-pdf"></i> Download PDF
                                        </a>
                                    <?php else: ?>
                                        <span style="font-size:12px; color:#9CA3AF; font-style:italic;">Empty Batch</span>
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

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>