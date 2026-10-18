<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if ($_SESSION['role'] !== 'finance') {
    header('Location: dashboard.php');
    exit;
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

$user_id   = (int)$_SESSION['user_id'];
$full_name = $_SESSION['full_name'];

// ---------- CSRF PROTECTION (page entry from finance.php) ----------
if (!csrf_verify($_GET['token'] ?? '')) {
    flash_set('error', 'Security check failed', 'The link you followed is invalid or expired.');
    header('Location: finance.php');
    exit;
}

$batch_id = (int)($_GET['id'] ?? 0);
if ($batch_id <= 0) {
    header('Location: finance.php');
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM payment_batches WHERE batch_id = ? LIMIT 1");
$stmt->execute([$batch_id]);
$batch = $stmt->fetch();

if (!$batch) {
    header('Location: finance.php');
    exit;
}

// Determine rate
$BATCH_RATE = null;
if (!empty($batch['batch_daily_rate']) && (float)$batch['batch_daily_rate'] > 0) {
    $BATCH_RATE = (float)$batch['batch_daily_rate'];
}
if ($BATCH_RATE === null) {
    $BATCH_RATE = 100.00;
    try {
        $row = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'daily_rate' LIMIT 1")->fetch();
        if ($row && is_numeric($row['setting_value'])) {
            $BATCH_RATE = (float)$row['setting_value'];
        }
    } catch (Exception $e) { /* keep fallback */ }
}

$BATCH_START = $batch['batch_start_date'] ?? null;
$BATCH_END   = $batch['batch_end_date']   ?? null;

$stmt = $pdo->prepare("
    SELECT pr.request_id, pr.status AS request_status, pr.amount,
           u.user_id, u.full_name, u.institution_id, u.phone,
           u.bank_name, u.bank_account_number,
           ir.org_name, ir.start_date, ir.end_date,
           t.reference, t.status AS txn_status, t.processed_at AS txn_processed
    FROM payment_requests pr
    INNER JOIN users u ON u.user_id = pr.student_id
    LEFT JOIN internship_returns ir ON ir.return_id = pr.return_id
    LEFT JOIN telebirr_transactions t ON t.request_id = pr.request_id
    WHERE pr.batch_id = ?
    ORDER BY u.full_name ASC
");
$stmt->execute([$batch_id]);
$students = $stmt->fetchAll();

function calculate_days($start, $end) {
    if (!$start || !$end) return 0;
    $t1 = strtotime($start);
    $t2 = strtotime($end);
    if ($t1 === false || $t2 === false || $t2 < $t1) return 0;
    return (int)floor(($t2 - $t1) / 86400) + 1;
}

$BATCH_DAYS = calculate_days($BATCH_START, $BATCH_END);

$can_act = ($batch['status'] === 'pending_finance');

$unpaid_count = 0;
$missing_phone_count = 0;
foreach ($students as $s) {
    if ($s['request_status'] !== 'paid') $unpaid_count++;
    if ($s['request_status'] !== 'paid' && empty($s['phone'])) {
        $missing_phone_count++;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Process Payments — SIPMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <?php echo notification_css(); ?>
    <style>
        :root { --wcu-navy: #1B3A5C; --wcu-navy-dark: #12283F; --wcu-gold: #D4A017; --wcu-bg: #F7F8FA; --wcu-border: #E5E7EB; --tb-green: #0E7C3A; }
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

        .rate-banner {
            background: linear-gradient(135deg, #EEF3F9 0%, #DCE6F1 100%);
            border-left: 5px solid var(--wcu-gold);
            border-radius: 10px;
            padding: 16px 20px;
            margin-bottom: 20px;
            font-size: 14px;
            color: #1E40AF;
        }
        .rate-banner strong { color: var(--wcu-navy); font-size: 15px; }
        .rate-banner .source-tag {
            display: inline-block;
            background: var(--wcu-navy);
            color: #fff;
            font-size: 11px;
            font-weight: 700;
            padding: 2px 10px;
            border-radius: 12px;
            margin-left: 6px;
            letter-spacing: 0.4px;
        }
        .rate-banner .source-tag.fallback { background: #6B7280; }

        .warn-banner {
            background: #FFF8E1;
            border-left: 5px solid #D4A017;
            border-radius: 10px;
            padding: 14px 18px;
            margin-bottom: 20px;
            font-size: 13px;
            color: #7A5A00;
        }
        .warn-banner strong { color: #4A3800; }
        .warn-banner i { color: #D4A017; }

        .pay-all-bar {
            background: linear-gradient(135deg, var(--tb-green) 0%, #0A5A2A 100%);
            color: #fff;
            border-radius: 12px;
            padding: 20px 24px;
            margin-bottom: 20px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            flex-wrap: wrap;
        }
        .pay-all-bar h4 { color: #fff; font-weight: 700; font-size: 17px; margin: 0 0 4px; }
        .pay-all-bar p { color: rgba(255,255,255,0.85); font-size: 13px; margin: 0; }
        .btn-pay-all {
            background: #fff; color: var(--tb-green); border: none;
            padding: 14px 28px; border-radius: 10px; font-weight: 700; font-size: 15px;
            text-decoration: none; display: inline-flex; align-items: center; gap: 8px;
            min-height: 52px; transition: transform 0.15s;
        }
        .btn-pay-all:hover { background: #fff; color: var(--tb-green); transform: translateY(-2px); }

        .panel { background: #fff; border-radius: 12px; padding: 24px; box-shadow: 0 8px 30px rgba(27,58,92,0.06); margin-bottom: 20px; }
        .panel h5 { color: var(--wcu-navy); font-weight: 600; font-size: 15px; margin-bottom: 16px; padding-bottom: 12px; border-bottom: 1px solid var(--wcu-border); }

        .info-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 14px; }
        .info-item .k { font-size: 12px; text-transform: uppercase; color: #6B7280; letter-spacing: 0.5px; font-weight: 600; }
        .info-item .v { font-size: 15px; color: #374151; margin-top: 2px; font-weight: 600; }

        .student-card { border: 1px solid var(--wcu-border); border-radius: 10px; padding: 20px; margin-bottom: 14px; background: #FCFCFD; }
        .student-card.paid-card { background: #F0FBF4; border-color: #B7E4C7; }
        .student-card.no-bank { background: #FFFCF0; border-color: #FFE69C; }
        .student-card h6 { color: var(--wcu-navy); font-weight: 700; font-size: 15px; margin-bottom: 4px; }
        .student-card .row-info { font-size: 13px; color: #4B5563; margin: 4px 0; }
        .student-card .row-info strong { color: #2B3A4A; display: inline-block; min-width: 140px; }
        .student-card .phone-badge { display: inline-block; background: #EEF3F9; color: var(--wcu-navy); padding: 4px 12px; border-radius: 20px; font-weight: 700; font-size: 13px; font-family: monospace; }

        /* ===== BANK LINE ===== */
        .bank-line {
            display: flex; align-items: center; gap: 10px;
            padding: 10px 14px; border-radius: 8px;
            background: #F0FBF4; border: 1px solid #B7E4C7;
            margin-top: 8px;
        }
        .bank-line.no-bank {
            background: #FFF8E1; border-color: #FFE69C;
        }
        .bank-line .bico {
            width: 32px; height: 32px; border-radius: 8px;
            background: #198754; color: #fff;
            display: flex; align-items: center; justify-content: center;
            font-size: 16px; flex-shrink: 0;
        }
        .bank-line.no-bank .bico { background: #D4A017; }
        .bank-line .binfo { flex: 1; }
        .bank-line .bname { font-size: 12px; color: #6B7280; text-transform: uppercase; letter-spacing: 0.4px; font-weight: 700; }
        .bank-line .bnum { font-family: monospace; font-size: 15px; font-weight: 700; color: #0F5132; letter-spacing: 1px; margin-top: 1px; }
        .bank-line.no-bank .bname,
        .bank-line.no-bank .bnum { color: #7A5A00; }

        .auto-amount-badge {
            display: inline-block;
            background: #FFF8E1;
            color: #7A5A00;
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 700;
            margin-left: 8px;
        }

        .amount-input {
            font-size: 16px; font-weight: 700; color: var(--wcu-navy);
            border: 1.5px solid var(--wcu-border); border-radius: 8px;
            padding: 10px 12px; width: 160px; text-align: right;
        }
        .amount-input:focus { border-color: var(--wcu-navy); outline: none; box-shadow: 0 0 0 4px rgba(27,58,92,0.08); }

        .btn-pay { background: var(--tb-green); color: #fff; border: none; padding: 12px 22px; border-radius: 10px; font-weight: 700; font-size: 14px; display: inline-flex; align-items: center; gap: 8px; cursor: pointer; transition: background 0.15s; }
        .btn-pay:hover { background: #0A5A2A; color: #fff; }
        .btn-pay:disabled { opacity: 0.5; cursor: not-allowed; }

        .ref-box { display: inline-block; background: #EEF3F9; color: var(--wcu-navy); padding: 8px 14px; border-radius: 8px; font-family: monospace; font-size: 14px; font-weight: 700; margin-top: 8px; }

        .status-banner { padding: 14px 20px; border-radius: 10px; margin-bottom: 20px; font-size: 14px; font-weight: 600; }
        .status-banner.ok  { background: #D4F4E0; color: #0F5132; }

        .btn-back { background: #fff; color: var(--wcu-navy); border: 1.5px solid var(--wcu-border); padding: 12px 22px; border-radius: 10px; font-weight: 600; text-decoration: none; display: inline-block; }
        .btn-back:hover { background: #F4F5F7; color: var(--wcu-navy); }

        @media (max-width: 700px) {
            .topbar-title { font-size: 13px; }
            .topbar-sub { display: none; }
            .pay-all-bar { flex-direction: column; align-items: stretch; text-align: center; }
        }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University — SIPMS</div>
            <div class="topbar-sub">Process TeleBirr Payments</div>
        </div>
        <div class="topbar-right">
            <a href="finance.php"><i class="bi bi-arrow-left"></i> Back</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">

    <div class="page-title">Process Payments — Batch #<?php echo (int)$batch['batch_id']; ?></div>
    <div class="page-sub"><?php echo htmlspecialchars($batch['batch_name']); ?></div>
    <?php echo flash_render(); ?>

    <div class="rate-banner">
        <i class="bi bi-cash-coin"></i>
        Daily rate: <strong><?php echo number_format($BATCH_RATE, 2); ?> ETB / day</strong>
        <?php if (!empty($batch['batch_daily_rate']) && (float)$batch['batch_daily_rate'] > 0): ?>
            <span class="source-tag">SET BY CS DEPT</span>
        <?php else: ?>
            <span class="source-tag fallback">SYSTEM DEFAULT</span>
        <?php endif; ?>
        <?php if ($BATCH_DAYS > 0): ?>
            &middot; Duration: <strong><?php echo $BATCH_DAYS; ?> days</strong>
            (<?php echo htmlspecialchars($BATCH_START); ?> → <?php echo htmlspecialchars($BATCH_END); ?>)
            <span class="source-tag">BATCH-WIDE</span>
        <?php else: ?>
            &middot; Using each student's own internship dates
        <?php endif; ?>
    </div>

        <?php if ($can_act && $missing_phone_count > 0): ?>
        <div class="warn-banner">
            <strong><i class="bi bi-exclamation-triangle-fill"></i> Warning:</strong>
            <?php echo (int)$missing_phone_count; ?> unpaid student<?php echo $missing_phone_count == 1 ? '' : 's'; ?>
            in this batch <?php echo $missing_phone_count == 1 ? 'has' : 'have'; ?> no TeleBirr phone number on file.
            Payments cannot be sent without a phone number.
        </div>
    <?php endif; ?>

    <div class="panel">
        <h5><i class="bi bi-info-circle"></i> Batch Information</h5>
        <div class="info-grid">
            <div class="info-item"><div class="k">Batch Name</div><div class="v"><?php echo htmlspecialchars($batch['batch_name']); ?></div></div>
            <div class="info-item"><div class="k">Semester / Year</div><div class="v"><?php echo htmlspecialchars($batch['semester']); ?> / <?php echo (int)$batch['year']; ?></div></div>
            <div class="info-item"><div class="k">Students</div><div class="v"><?php echo count($students); ?></div></div>
            <div class="info-item"><div class="k">Status</div><div class="v"><?php echo htmlspecialchars($batch['status']); ?></div></div>
        </div>
    </div>

    <?php if (!$can_act): ?>
        <div class="status-banner ok">
            <i class="bi bi-check-circle"></i> This batch has been fully paid. All payments are complete.
        </div>
    <?php endif; ?>

    <?php if ($can_act && $unpaid_count > 0): ?>
        <div class="pay-all-bar">
            <div>
                <h4><i class="bi bi-lightning-charge-fill"></i> Batch Payment</h4>
                <p>Pay all <strong><?php echo $unpaid_count; ?></strong> unpaid student(s) at once through a single TeleBirr flow.</p>
            </div>
            <a href="telebirr_pay_batch.php?batch_id=<?php echo (int)$batch_id; ?>&token=<?php echo urlencode(csrf_token()); ?>" class="btn-pay-all">
                <i class="bi bi-phone-fill"></i> Pay All Students
            </a>
        </div>
    <?php endif; ?>

    <div class="panel">
        <h5><i class="bi bi-people"></i> Students in This Batch (<?php echo count($students); ?>)</h5>

        <?php foreach ($students as $s): ?>
            <?php
                $is_paid = ($s['request_status'] === 'paid');
                              $has_phone = !empty($s['phone']);

                if ($BATCH_DAYS > 0) {
                    $days = $BATCH_DAYS;
                    $days_source = 'batch';
                } else {
                    $days = calculate_days($s['start_date'] ?? null, $s['end_date'] ?? null);
                    $days_source = 'student';
                }

                $suggested = $days > 0 ? ($days * $BATCH_RATE) : $BATCH_RATE;
                $days_display = $days > 0 ? "$days days" : '—';

                               $card_class = '';
                if ($is_paid)         $card_class = 'paid-card';
                elseif (!$has_phone)  $card_class = 'no-bank';
            ?>
            <div class="student-card <?php echo $card_class; ?>">
                <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap;">
                    <div style="flex:1;min-width:260px;">
                        <h6>
                            <?php echo htmlspecialchars($s['full_name']); ?>
                            <?php if ($is_paid): ?>
                                <span style="font-size:11px;padding:4px 10px;border-radius:20px;background:#19875422;color:#198754;font-weight:600;margin-left:8px;">✓ Paid</span>
                            <?php endif; ?>
                                                        <?php if (!$is_paid && !$has_phone): ?>
                                <span style="font-size:11px;padding:4px 10px;border-radius:20px;background:#FFF4DB;color:#8A6300;font-weight:600;margin-left:8px;">⚠ No Phone</span>
                            <?php endif; ?>
                        </h6>
                        <div class="row-info"><strong>ID:</strong> <?php echo htmlspecialchars($s['institution_id']); ?></div>
                
                        <div class="row-info"><strong>Organization:</strong> <?php echo htmlspecialchars($s['org_name'] ?? '—'); ?></div>
                        <div class="row-info">
                            <strong>Duration:</strong>
                            <?php if ($days_source === 'batch'): ?>
                                Batch-wide: <?php echo htmlspecialchars($BATCH_START); ?> → <?php echo htmlspecialchars($BATCH_END); ?>
                            <?php else: ?>
                                <?php echo htmlspecialchars($s['start_date'] ?? '—'); ?> → <?php echo htmlspecialchars($s['end_date'] ?? '—'); ?>
                            <?php endif; ?>
                            &nbsp;<span class="auto-amount-badge"><?php echo htmlspecialchars($days_display); ?></span>
                        </div>
                        <div class="row-info">
                            <strong>Amount:</strong>
                            <strong style="color:var(--tb-green);font-size:15px;">
                                <?php echo number_format($suggested, 2); ?> ETB
                            </strong>
                            <span style="font-size:12px;color:#6B7280;">
                                (<?php echo $days; ?> × <?php echo number_format($BATCH_RATE, 2); ?>)
                            </span>
                        </div>

                        <!-- ===== BANK ACCOUNT ===== -->
                                                <?php if ($has_phone): ?>
                            <div class="bank-line">
                                <div class="bico" style="background:#0E7C3A;"><i class="bi bi-phone-fill"></i></div>
                                <div class="binfo">
                                    <div class="bname">TeleBirr Phone Number</div>
                                    <div class="bnum"><?php echo htmlspecialchars($s['phone']); ?></div>
                                </div>
                            </div>
                        <?php else: ?>
                            <div class="bank-line no-bank">
                                <div class="bico"><i class="bi bi-exclamation-triangle-fill"></i></div>
                                <div class="binfo">
                                    <div class="bname">No phone number on file</div>
                                    <div class="bnum">Student must add one before payment</div>
                                </div>
                            </div>
                        <?php endif; ?>

                        <?php if ($is_paid && $s['reference']): ?>
                            <div class="ref-box"><i class="bi bi-phone"></i> <?php echo htmlspecialchars($s['reference']); ?></div>
                            <div class="row-info" style="margin-top:6px;font-size:12px;">
                                Amount: <strong><?php echo number_format((float)$s['amount'], 2); ?> ETB</strong>
                                &middot; <?php echo htmlspecialchars($s['txn_processed']); ?>
                            </div>
                        <?php endif; ?>
                    </div>

                    <?php if (!$is_paid && $can_act): ?>
                        <form method="GET" action="telebirr_pay.php" style="text-align:right;">
                            <input type="hidden" name="token" value="<?php echo htmlspecialchars(csrf_token()); ?>">
                            <input type="hidden" name="batch_id" value="<?php echo (int)$batch_id; ?>">
                            <input type="hidden" name="request_id" value="<?php echo (int)$s['request_id']; ?>">
                            <div style="margin-bottom:8px;">
                                <input type="number" name="amount" class="amount-input"
                                       min="1" step="0.01" required
                                       value="<?php echo number_format($suggested, 2, '.', ''); ?>">
                            </div>
                            <button type="submit" class="btn-pay">
                                <i class="bi bi-phone"></i> Pay This Student
                            </button>
                        </form>
                    <?php elseif (!$is_paid && !$can_act): ?>
                        <span style="font-size:12px;color:#9CA3AF;">Not available</span>
                    <?php endif; ?>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <div style="margin-top:10px;">
        <a href="finance.php" class="btn-back">Back to Finance Panel</a>
    </div>

</main>

</body>
</html>