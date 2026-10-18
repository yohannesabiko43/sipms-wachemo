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

$user_id   = (int)$_SESSION['user_id'];
$full_name = $_SESSION['full_name'];

$message = '';
$message_type = '';

// Load default daily rate
$DEFAULT_DAILY_RATE = 100.00;
try {
    $row = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'daily_rate' LIMIT 1")->fetch();
    if ($row && is_numeric($row['setting_value'])) {
        $DEFAULT_DAILY_RATE = (float)$row['setting_value'];
    }
} catch (Exception $e) { /* keep fallback */ }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // ---------- CSRF CHECK ----------
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        $message = 'Security check failed. Please refresh the page and try again.';
        $message_type = 'error';
    } else {

        $batch_name      = trim($_POST['batch_name'] ?? '');
        $semester        = trim($_POST['semester'] ?? '');
        $year            = (int)($_POST['year'] ?? 0);
        $batch_start     = trim($_POST['batch_start_date'] ?? '');
        $batch_end       = trim($_POST['batch_end_date'] ?? '');
        $batch_rate      = (float)($_POST['batch_daily_rate'] ?? 0);
        $students        = $_POST['students'] ?? [];

        if ($batch_name === '' || $semester === '' || $year < 2000) {
            $message = 'Please fill in batch name, semester, and year.';
            $message_type = 'error';
        } elseif (empty($students)) {
            $message = 'Please select at least one student.';
            $message_type = 'error';
        } elseif ($batch_rate <= 0) {
            $message = 'Daily rate must be a positive number.';
            $message_type = 'error';
        } elseif (($batch_start !== '' && $batch_end === '') || ($batch_start === '' && $batch_end !== '')) {
            $message = 'Please enter both start and end date, or leave both empty.';
            $message_type = 'error';
        } elseif ($batch_start !== '' && $batch_end !== '' && strtotime($batch_end) < strtotime($batch_start)) {
            $message = 'End date must be after start date.';
            $message_type = 'error';
        } else {
            $bs = ($batch_start === '') ? null : $batch_start;
            $be = ($batch_end === '')   ? null : $batch_end;

            try {
                $pdo->beginTransaction();

                $ins = $pdo->prepare("
                    INSERT INTO payment_batches
                        (batch_name, semester, year, batch_start_date, batch_end_date, batch_daily_rate, created_by, status)
                    VALUES (?, ?, ?, ?, ?, ?, ?, 'draft')
                ");
                $ins->execute([$batch_name, $semester, $year, $bs, $be, $batch_rate, $user_id]);
                $batch_id = (int)$pdo->lastInsertId();

                $hist = $pdo->prepare("INSERT INTO batch_status_history (batch_id, status, changed_by, note) VALUES (?, 'draft', ?, 'Batch created as draft by CS Department')");
                $hist->execute([$batch_id, $user_id]);

                $req_stmt = $pdo->prepare("
                    INSERT INTO payment_requests (batch_id, student_id, return_id, status)
                    VALUES (?, ?, ?, 'draft')
                ");
                $ret_stmt = $pdo->prepare("SELECT return_id FROM internship_returns WHERE student_id = ? ORDER BY return_id DESC LIMIT 1");

                foreach ($students as $sid) {
                    $sid = (int)$sid;
                    if ($sid <= 0) continue;

                    $ret_stmt->execute([$sid]);
                    $ret = $ret_stmt->fetch();
                    $return_id = $ret ? (int)$ret['return_id'] : null;

                    $req_stmt->execute([$batch_id, $sid, $return_id]);
                }

                $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_id, target_type, ip_address) VALUES (?, 'CREATE_BATCH_DRAFT', ?, 'payment_batch', ?)");
                $log->execute([$user_id, $batch_id, $_SERVER['REMOTE_ADDR'] ?? null]);

                $pdo->commit();

                header("Location: cs_dept.php?draft=1&batch=$batch_id");
                exit;

            } catch (Exception $e) {
                $pdo->rollBack();
                $message = 'Something went wrong while creating the batch.';
                $message_type = 'error';
            }
        }
    }
}

$ready_stmt = $pdo->query("
    SELECT u.user_id, u.full_name, u.institution_id, u.phone, u.email,
           u.bank_name, u.bank_account_number,
           ir.org_name, ir.org_address, ir.supervisor_name, ir.start_date, ir.end_date,
           cl.file_path, cl.letter_id
    FROM users u
    INNER JOIN internship_returns ir ON ir.student_id = u.user_id
    INNER JOIN completion_letters cl ON cl.student_id = u.user_id
    LEFT JOIN payment_requests pr
           ON pr.student_id = u.user_id
          AND pr.status NOT IN ('rejected')
    WHERE u.role = 'student' AND pr.request_id IS NULL
    ORDER BY u.full_name ASC
");
$ready_students = $ready_stmt->fetchAll();

$missing_phone = 0;
foreach ($ready_students as $s) {
    if (empty($s['phone'])) $missing_phone++;
}
// ============ STUDENTS BLOCKED — waiting for letters ============
$blocked_stmt = $pdo->query("
    SELECT u.full_name, u.institution_id, ir.submitted_at
    FROM users u
    INNER JOIN internship_returns ir ON ir.student_id = u.user_id
    WHERE u.role = 'student'
      AND NOT EXISTS (
          SELECT 1 FROM completion_letters cl WHERE cl.student_id = u.user_id
      )
      AND NOT EXISTS (
          SELECT 1 FROM payment_requests pr
          WHERE pr.student_id = u.user_id AND pr.status NOT IN ('rejected')
      )
    ORDER BY ir.submitted_at ASC
");
$blocked_students = $blocked_stmt->fetchAll();

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Payment Batch — SIPMS</title>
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
        .page-title { color: var(--wcu-navy); font-weight: 700; font-size: 22px; margin-bottom: 4px; }
        .page-sub { color: #6B7280; font-size: 14px; margin-bottom: 24px; }
        .form-card { background: #fff; border-radius: 12px; padding: 28px; box-shadow: 0 8px 30px rgba(27,58,92,0.06); margin-bottom: 24px; }
        .form-label { font-size: 13px; font-weight: 600; color: #2B3A4A; margin-bottom: 6px; }
        .form-label .req { color: #B42318; }
        .form-control, .form-select { font-size: 15px; padding: 11px 14px; border: 1.5px solid var(--wcu-border); border-radius: 8px; }
        .form-control:focus, .form-select:focus { border-color: var(--wcu-navy); box-shadow: 0 0 0 4px rgba(27,58,92,0.08); }
        .section-h { color: var(--wcu-navy); font-weight: 700; font-size: 15px; margin-bottom: 16px; padding-bottom: 12px; border-bottom: 1px solid var(--wcu-border); display: flex; align-items: center; gap: 10px; }
        .section-h .count-pill { background:#EEF3F9; color:var(--wcu-navy); padding:2px 10px; border-radius:12px; font-size:12px; font-weight:600; margin-left:auto; }
        .student-table { font-size: 13px; margin-bottom: 0; }
        .student-table th { font-size: 11px; text-transform: uppercase; letter-spacing: 0.4px; color: #6B7280; border-bottom: 2px solid var(--wcu-border); font-weight: 600; white-space: nowrap; }
        .student-table td { vertical-align: middle; }
        .student-table .name { font-weight: 700; color: var(--wcu-navy); font-size: 14px; }
        .student-table .sub-line { font-size: 11px; color: #6B7280; margin-top: 2px; }
        .student-table .sub-line i { color: #9CA3AF; margin-right: 3px; }

        /* ===== VIEW LETTER BUTTON ===== */
        .letter-link {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 12px;
            font-weight: 600;
            text-decoration: none;
            color: #fff;
            background: linear-gradient(135deg, #198754 0%, #0F5132 100%);
            padding: 7px 14px;
            border-radius: 8px;
            border: none;
            box-shadow: 0 3px 10px rgba(25,135,84,0.25);
            transition: all 0.18s ease;
            white-space: nowrap;
        }
        .letter-link:hover {
            background: linear-gradient(135deg, #157347 0%, #0B3D26 100%);
            color: #fff;
            transform: translateY(-2px);
            box-shadow: 0 6px 16px rgba(25,135,84,0.35);
        }
        .letter-link i { font-size: 14px; }

        .bank-badge { display: inline-flex; align-items: center; gap: 4px; font-size: 11px; font-weight: 600; padding: 3px 9px; border-radius: 12px; white-space: nowrap; }
        .bank-ok   { background: #D4F4E0; color: #0F5132; }
        .bank-warn { background: #FFF4DB; color: #8A6300; }
        .btn-primary-wcu { background: var(--wcu-navy); color: #fff; border: none; padding: 13px 26px; border-radius: 10px; font-weight: 600; font-size: 15px; min-height: 50px; text-decoration: none; display: inline-flex; align-items: center; gap: 8px; }
        .btn-primary-wcu:hover { background: var(--wcu-navy-dark); color: #fff; }
        .btn-back { background: #fff; color: var(--wcu-navy); border: 1.5px solid var(--wcu-border); padding: 13px 22px; border-radius: 10px; font-weight: 600; text-decoration: none; display: inline-block; min-height: 50px; line-height: 22px; }
        .btn-back:hover { background: #F4F5F7; color: var(--wcu-navy); }
        .empty { text-align: center; padding: 40px; color: #9CA3AF; font-size: 14px; }
        .warn-strip { background: #FFF4DB; border-left: 4px solid #D4A017; padding: 12px 16px; border-radius: 6px; font-size: 13px; color: #7A5A00; margin-bottom: 16px; }
        .warn-strip strong { color: #4A3800; }
        .draft-strip { background: #EEF3F9; border-left: 4px solid var(--wcu-navy); padding: 12px 16px; border-radius: 6px; font-size: 13px; color: #1E40AF; margin-bottom: 16px; }
        .draft-strip strong { color: var(--wcu-navy); }
        .calc-box { background: linear-gradient(135deg, #EEF3F9 0%, #DCE6F1 100%); border-left: 5px solid var(--wcu-gold); border-radius: 12px; padding: 20px 24px; margin-top: 18px; }
        .calc-row { display: flex; justify-content: space-between; align-items: center; padding: 8px 0; font-size: 14px; border-bottom: 1px dashed rgba(27,58,92,0.15); }
        .calc-row:last-child { border-bottom: none; padding-top: 14px; margin-top: 6px; border-top: 2px solid var(--wcu-navy); }
        .calc-row .k { color: #4B5563; font-weight: 500; }
        .calc-row .v { color: var(--wcu-navy); font-weight: 700; font-size: 15px; }
        .calc-row.total .v { font-size: 22px; color: #198754; }
        .calc-row.total .k { font-weight: 700; color: var(--wcu-navy); font-size: 15px; }
        .hint-line { font-size: 12px; color: #6B7280; margin-top: 6px; }
        @media (max-width: 700px) { .topbar-title { font-size: 13px; } .topbar-sub { display: none; } .student-table { font-size: 12px; } }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University — SIPMS</div>
            <div class="topbar-sub">Create Payment Batch</div>
        </div>
        <div class="topbar-right">
            <a href="cs_dept.php"><i class="bi bi-arrow-left"></i> CS Panel</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">

    <div class="page-title">Create Payment Batch</div>
    <div class="page-sub">Build the batch as a draft, review it, then forward it to the College Office.</div>

    <?php if ($message): ?>
        <div class="alert <?php echo $message_type === 'success' ? 'alert-success' : 'alert-danger'; ?>" style="font-size:14px;">
            <?php echo htmlspecialchars($message); ?>
        </div>
    <?php endif; ?>

    <?php if (empty($ready_students)): ?>

        <div class="form-card">
            <div class="empty">
                <i class="bi bi-inbox" style="font-size:36px;color:#D1D5DB;"></i>
                <p style="margin-top:16px;">No students are currently ready for a new batch.</p>
                <p style="font-size:13px;">Students must have submitted a return form <strong>and</strong> uploaded a completion letter, and must not already be in an active batch.</p>
            </div>
            <div style="text-align:center;">
                <a href="cs_dept.php" class="btn-back">Back to CS Panel</a>
            </div>
        </div>

    <?php else: ?>

        <form method="POST" action="create_batch.php" id="batchForm">
            <?php echo csrf_field(); ?>

            <div class="draft-strip">
                <strong><i class="bi bi-info-circle-fill"></i> Draft mode:</strong>
                This batch will be saved as a <strong>draft</strong>. Nothing is sent to the College Office yet.
                You can review and forward it from the CS Panel when ready.
            </div>

            <div class="form-card">
                <div class="section-h">
                    <i class="bi bi-collection"></i> Batch Details
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">Batch Name <span class="req">*</span></label>
                        <input type="text" name="batch_name" class="form-control" required
                               placeholder="e.g., Batch_2026_3rdYear" value="Batch_<?php echo date('Y'); ?>">
                    </div>
                    <div class="col-md-3 mb-3">
                        <label class="form-label">Semester <span class="req">*</span></label>
                        <select name="semester" class="form-select" required>
                            <option value="">-- Select --</option>
                            <option value="First">First</option>
                            <option value="Second">Second</option>
                        </select>
                    </div>
                    <div class="col-md-3 mb-3">
                        <label class="form-label">Year <span class="req">*</span></label>
                        <input type="number" name="year" class="form-control" required
                               min="2000" max="2100" value="<?php echo date('Y'); ?>">
                    </div>
                </div>
            </div>

            <div class="form-card">
                <div class="section-h">
                    <i class="bi bi-cash-coin"></i> Payment Terms
                </div>

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">Internship Start Date</label>
                        <input type="date" name="batch_start_date" id="batch_start_date" class="form-control">
                        <div class="hint-line">Optional. If set, applies to all students.</div>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">Internship End Date</label>
                        <input type="date" name="batch_end_date" id="batch_end_date" class="form-control">
                        <div class="hint-line">Optional. Must be after start date.</div>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">Daily Rate (ETB) <span class="req">*</span></label>
                        <input type="number" name="batch_daily_rate" id="batch_daily_rate" class="form-control"
                               min="1" step="0.01" required
                               value="<?php echo number_format($DEFAULT_DAILY_RATE, 2, '.', ''); ?>">
                        <div class="hint-line">Default from system settings.</div>
                    </div>
                </div>

                <div class="calc-box" id="calcBox">
                    <div class="calc-row">
                        <span class="k"><i class="bi bi-calendar-range"></i> Duration</span>
                        <span class="v" id="calcDays">— days</span>
                    </div>
                    <div class="calc-row">
                        <span class="k"><i class="bi bi-cash"></i> Daily Rate</span>
                        <span class="v" id="calcRate">— ETB/day</span>
                    </div>
                    <div class="calc-row">
                        <span class="k"><i class="bi bi-calculator"></i> Per Student</span>
                        <span class="v" id="calcPerStudent">— ETB</span>
                    </div>
                    <div class="calc-row">
                        <span class="k"><i class="bi bi-people"></i> Selected Students</span>
                        <span class="v" id="calcStudents">0</span>
                    </div>
                    <div class="calc-row total">
                        <span class="k"><i class="bi bi-wallet2"></i> Total Payment</span>
                        <span class="v" id="calcTotal">0.00 ETB</span>
                    </div>
                </div>
            </div>

            <div class="form-card">
                <div class="section-h">
                    <i class="bi bi-people"></i> Eligible Students
                    <span class="count-pill"><?php echo count($ready_students); ?></span>
                </div>
                        

            <?php if (!empty($blocked_students)): ?>
                <div class="form-card" style="background: #FFF8E1; border-left: 5px solid #D4A017; padding: 20px 24px; margin-bottom: 24px;">
                    <div style="display:flex;align-items:flex-start;gap:14px;">
                        <i class="bi bi-exclamation-triangle-fill" style="font-size:26px;color:#D4A017;flex-shrink:0;"></i>
                        <div style="flex:1;">
                            <h6 style="color:#7A5A00;font-weight:700;font-size:15px;margin-bottom:8px;">
                                <?php echo count($blocked_students); ?> student(s) cannot be added to this batch yet
                            </h6>
                            <p style="color:#7A5A00;font-size:13px;margin-bottom:10px;">
                                These students submitted their return forms but haven't uploaded completion letters. They must upload before the CS Department can add them to a payment batch.
                            </p>
                            <ul style="margin:0;padding-left:20px;font-size:13px;color:#7A5A00;line-height:1.8;">
                                <?php foreach ($blocked_students as $bs): ?>
                                    <?php
                                        $days_waiting = !empty($bs['submitted_at'])
                                            ? (int)floor((time() - strtotime($bs['submitted_at'])) / 86400)
                                            : 0;
                                    ?>
                                    <li>
                                        <strong><?php echo htmlspecialchars($bs['full_name']); ?></strong>
                                        (<?php echo htmlspecialchars($bs['institution_id']); ?>)
                                        — waiting
                                        <?php echo $days_waiting == 0 ? 'today' : ($days_waiting . ' day' . ($days_waiting == 1 ? '' : 's')); ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <div class="form-card">
                <div class="section-h">
                    <i class="bi bi-people"></i> Eligible Students
                    <span class="count-pill"><?php echo count($ready_students); ?></span>
                </div>

                                <?php if ($missing_phone > 0): ?>
                    <div class="warn-strip">
                        <strong><i class="bi bi-exclamation-triangle-fill"></i> Note:</strong>
                        <?php echo (int)$missing_phone; ?> student<?php echo $missing_phone == 1 ? '' : 's'; ?>
                        below <?php echo $missing_phone == 1 ? 'has' : 'have'; ?> no TeleBirr phone number on file.
                        Finance will not be able to pay them until they add one.
                    </div>
                <?php endif; ?>

                <div class="mb-3">
                    <label style="font-size:14px;font-weight:600;cursor:pointer;">
                        <input type="checkbox" id="selectAll"> Select All
                    </label>
                </div>

                <div class="table-responsive">
                    <table class="student-table">
                        <thead>
                            <tr>
                                <th style="width:36px;"></th>
                                <th>Student</th>
                                <th>Contact</th>
                                <th>Internship</th>
                                <th>Letter</th>
                                <th>TeleBirr Phone</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($ready_students as $s): ?>
                                <?php $has_phone = !empty($s['phone']); ?>
                                <tr>
                                    <td>
                                        <input type="checkbox" name="students[]" value="<?php echo (int)$s['user_id']; ?>" class="student-cb">
                                    </td>
                                    <td>
                                        <div class="name"><?php echo htmlspecialchars($s['full_name']); ?></div>
                                        <div class="sub-line"><i class="bi bi-hash"></i><?php echo htmlspecialchars($s['institution_id']); ?></div>
                                    </td>
                                    <td>
                                        <?php if (!empty($s['phone'])): ?>
                                            <div class="sub-line"><i class="bi bi-telephone"></i><?php echo htmlspecialchars($s['phone']); ?></div>
                                        <?php endif; ?>
                                        <?php if (!empty($s['email'])): ?>
                                            <div class="sub-line"><i class="bi bi-envelope"></i><?php echo htmlspecialchars($s['email']); ?></div>
                                        <?php endif; ?>
                                        <?php if (empty($s['phone']) && empty($s['email'])): ?>
                                            <span style="color:#9CA3AF;font-size:12px;">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div style="font-weight:600;color:#374151;font-size:12px;"><?php echo htmlspecialchars($s['org_name']); ?></div>
                                        <?php if (!empty($s['supervisor_name'])): ?>
                                            <div class="sub-line"><i class="bi bi-person"></i><?php echo htmlspecialchars($s['supervisor_name']); ?></div>
                                        <?php endif; ?>
                                        <div class="sub-line"><i class="bi bi-calendar-range"></i><?php echo htmlspecialchars($s['start_date']); ?> → <?php echo htmlspecialchars($s['end_date']); ?></div>
                                    </td>
                                    <td>
                                        <?php if (!empty($s['file_path'])): ?>
                                            <a href="download_letter.php?id=<?php echo (int)$s['letter_id']; ?>" target="_blank" class="letter-link">
                                                <i class="bi bi-eye-fill"></i> View Letter
                                            </a>
                                        <?php else: ?>
                                            <span style="font-size:11px;color:#9CA3AF;">—</span>
                                        <?php endif; ?>
                                    </td>
                                                                        <td>
                                        <?php if ($has_phone): ?>
                                            <span class="bank-badge bank-ok">
                                                <i class="bi bi-phone-fill"></i> <?php echo htmlspecialchars($s['phone']); ?>
                                            </span>
                                        <?php else: ?>
                                            <span class="bank-badge bank-warn">
                                                <i class="bi bi-exclamation-triangle-fill"></i> Missing
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div style="display:flex;gap:10px;align-items:center;">
                <button type="submit" class="btn-primary-wcu" id="submitBtn">
                    <i class="bi bi-save"></i> Save as Draft
                </button>
                <a href="cs_dept.php" class="btn-back">Cancel</a>
            </div>

        </form>

    <?php endif; ?>

</main>

<script>
const startInput = document.getElementById('batch_start_date');
const endInput   = document.getElementById('batch_end_date');
const rateInput  = document.getElementById('batch_daily_rate');
const students   = document.querySelectorAll('.student-cb');
const selectAll  = document.getElementById('selectAll');

const elDays      = document.getElementById('calcDays');
const elRate      = document.getElementById('calcRate');
const elPerStudent = document.getElementById('calcPerStudent');
const elStudents  = document.getElementById('calcStudents');
const elTotal     = document.getElementById('calcTotal');

function calculateDays(start, end) {
    if (!start || !end) return 0;
    const t1 = new Date(start);
    const t2 = new Date(end);
    if (isNaN(t1) || isNaN(t2) || t2 < t1) return 0;
    return Math.floor((t2 - t1) / (1000*60*60*24)) + 1;
}

function fmt(n) {
    return Number(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function updatePreview() {
    const start = startInput ? startInput.value : '';
    const end   = endInput   ? endInput.value   : '';
    const rate  = parseFloat(rateInput ? rateInput.value : 0) || 0;

    let days = calculateDays(start, end);
    const perStudent = days * rate;
    const n = document.querySelectorAll('.student-cb:checked').length;

    elDays.textContent = days > 0 ? (days + ' days') : '— days (fill dates)';
    elRate.textContent = fmt(rate) + ' ETB/day';
    elPerStudent.textContent = days > 0 ? (fmt(perStudent) + ' ETB') : '— ETB';
    elStudents.textContent = n;
    elTotal.textContent = fmt(perStudent * n) + ' ETB';
}

if (startInput) startInput.addEventListener('change', updatePreview);
if (endInput)   endInput.addEventListener('change', updatePreview);
if (rateInput)  rateInput.addEventListener('input', updatePreview);
students.forEach(cb => cb.addEventListener('change', updatePreview));

if (selectAll) {
    selectAll.addEventListener('change', () => {
        students.forEach(cb => cb.checked = selectAll.checked);
        updatePreview();
    });
}

updatePreview();
</script>

</body>
</html>