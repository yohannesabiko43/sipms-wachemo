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

// --- EDIT MODE LOGIC ---
$edit_id = (int)($_GET['edit'] ?? 0);
$edit_batch = null;
$existing_students = [];

if ($edit_id > 0) {
    $stmt = $pdo->prepare("SELECT * FROM payment_batches WHERE batch_id = ? AND status = 'rejected' LIMIT 1");
    $stmt->execute([$edit_id]);
    $edit_batch = $stmt->fetch();
    
    if ($edit_batch) {
        $stmt = $pdo->prepare("SELECT student_id FROM payment_requests WHERE batch_id = ?");
        $stmt->execute([$edit_id]);
        $existing_students = $stmt->fetchAll(PDO::FETCH_COLUMN);
    } else {
        header('Location: cs_dept.php');
        exit;
    }
}

// Load default daily rate
$DEFAULT_DAILY_RATE = 100.00;
try {
    $row = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'daily_rate' LIMIT 1")->fetch();
    if ($row && is_numeric($row['setting_value'])) {
        $DEFAULT_DAILY_RATE = (float)$row['setting_value'];
    }
} catch (Exception $e) { /* keep fallback */ }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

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
            // --- BACKEND GATEKEEPER: CHECK VERIFICATION ---
            $invalid_students = [];
            foreach ($students as $sid) {
                $sid = (int)$sid;
                $chk = $pdo->prepare("
                    SELECT u.full_name, cl.is_certified, ir.confidential_grade_path 
                    FROM users u 
                    LEFT JOIN completion_letters cl ON cl.student_id = u.user_id 
                    LEFT JOIN internship_returns ir ON ir.student_id = u.user_id 
                    WHERE u.user_id = ? ORDER BY cl.letter_id DESC, ir.return_id DESC LIMIT 1
                ");
                $chk->execute([$sid]);
                $st = $chk->fetch();
                if (!$st || $st['is_certified'] != 1 || empty($st['confidential_grade_path'])) {
                    $invalid_students[] = $st['full_name'] ?? "ID $sid";
                }
            }

            if (!empty($invalid_students)) {
                $message = 'Verification Error: You cannot batch the following students because their Letter or 40% Grade is not verified: ' . implode(', ', $invalid_students);
                $message_type = 'error';
            } else {
                $bs = ($batch_start === '') ? null : $batch_start;
                $be = ($batch_end === '')   ? null : $batch_end;

                try {
                    $pdo->beginTransaction();

                    if ($edit_id > 0) {
                        // UPDATE EXISTING BATCH
                        $upd = $pdo->prepare("UPDATE payment_batches SET batch_name = ?, semester = ?, year = ?, batch_start_date = ?, batch_end_date = ?, batch_daily_rate = ?, status = 'draft' WHERE batch_id = ?");
                        $upd->execute([$batch_name, $semester, $year, $bs, $be, $batch_rate, $edit_id]);
                        $batch_id = $edit_id;

                        // Clear old students to replace with newly selected ones
                        $del = $pdo->prepare("DELETE FROM payment_requests WHERE batch_id = ?");
                        $del->execute([$batch_id]);

                        $hist = $pdo->prepare("INSERT INTO batch_status_history (batch_id, status, changed_by, note) VALUES (?, 'draft', ?, 'Batch edited and corrected after rejection')");
                        $hist->execute([$batch_id, $user_id]);
                        $log_action = 'EDIT_REJECTED_BATCH';

                    } else {
                        // CREATE NEW BATCH
                        $ins = $pdo->prepare("
                            INSERT INTO payment_batches
                                (batch_name, semester, year, batch_start_date, batch_end_date, batch_daily_rate, created_by, status)
                            VALUES (?, ?, ?, ?, ?, ?, ?, 'draft')
                        ");
                        $ins->execute([$batch_name, $semester, $year, $bs, $be, $batch_rate, $user_id]);
                        $batch_id = (int)$pdo->lastInsertId();

                        $hist = $pdo->prepare("INSERT INTO batch_status_history (batch_id, status, changed_by, note) VALUES (?, 'draft', ?, 'Batch created as draft by CS Department')");
                        $hist->execute([$batch_id, $user_id]);
                        $log_action = 'CREATE_BATCH_DRAFT';
                    }

                    // Insert students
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

                    $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_id, target_type, ip_address) VALUES (?, ?, ?, 'payment_batch', ?)");
                    $log->execute([$user_id, $log_action, $batch_id, $_SERVER['REMOTE_ADDR'] ?? null]);

                    $pdo->commit();

                    header("Location: cs_dept.php?draft=1&batch=$batch_id");
                    exit;

                } catch (Exception $e) {
                    $pdo->rollBack();
                    $message = 'Something went wrong while saving the batch.';
                    $message_type = 'error';
                }
            }
        }
    }
}

// --- FETCH FULLY VERIFIED STUDENTS ONLY ---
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
          AND pr.status NOT IN ('rejected', 'draft')
    WHERE u.role = 'student' 
      AND pr.request_id IS NULL
      AND cl.is_certified = 1 
      AND ir.confidential_grade_path IS NOT NULL
    ORDER BY u.full_name ASC
");
$ready_students = $ready_stmt->fetchAll();

$students_for_table = $ready_students;

// If editing, merge in the students from the rejected batch
if ($edit_id > 0) {
    $stmt = $pdo->prepare("
        SELECT u.user_id, u.full_name, u.institution_id, u.phone, u.email,
               ir.org_name, ir.start_date, ir.end_date,
               cl.file_path, cl.letter_id
        FROM users u
        INNER JOIN payment_requests pr ON pr.student_id = u.user_id
        LEFT JOIN internship_returns ir ON ir.return_id = pr.return_id
        LEFT JOIN completion_letters cl ON cl.student_id = u.user_id
        WHERE pr.batch_id = ?
    ");
    $stmt->execute([$edit_id]);
    $rejected_batch_students = $stmt->fetchAll();

    $merged = [];
    foreach ($students_for_table as $s) $merged[$s['user_id']] = $s;
    foreach ($rejected_batch_students as $s) $merged[$s['user_id']] = $s;
    $students_for_table = array_values($merged);
    usort($students_for_table, function($a, $b) { return strcmp($a['full_name'], $b['full_name']); });
}

$missing_phone = 0;
foreach ($students_for_table as $s) {
    if (empty($s['phone'])) $missing_phone++;
}

// --- FETCH UNVERIFIED STUDENTS FOR WARNING BANNER ---
$unverified_stmt = $pdo->query("
    SELECT u.full_name, u.institution_id, cl.is_certified, ir.confidential_grade_path, cl.letter_id
    FROM users u
    INNER JOIN internship_returns ir ON ir.student_id = u.user_id
    INNER JOIN completion_letters cl ON cl.student_id = u.user_id
    LEFT JOIN payment_requests pr ON pr.student_id = u.user_id AND pr.status NOT IN ('rejected', 'draft')
    WHERE u.role = 'student' 
      AND pr.request_id IS NULL
      AND (cl.is_certified = 0 OR ir.confidential_grade_path IS NULL)
    ORDER BY u.full_name ASC
");
$unverified_students = $unverified_stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $edit_id ? 'Edit Batch' : 'Create Batch'; ?> — SIPMS</title>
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
        .search-wrap { position: relative; flex: 1; max-width: 400px; }
        .search-wrap i { position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: #9CA3AF; font-size: 16px; }
        .search-wrap input { padding-left: 40px; border-radius: 10px; background: #F8FAFC; }
        .search-wrap input:focus { background: #fff; }
        .letter-link { display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 600; text-decoration: none; color: #fff; background: linear-gradient(135deg, #198754 0%, #0F5132 100%); padding: 7px 14px; border-radius: 8px; border: none; box-shadow: 0 3px 10px rgba(25,135,84,0.25); transition: all 0.18s ease; white-space: nowrap; }
        .letter-link:hover { background: linear-gradient(135deg, #157347 0%, #0B3D26 100%); color: #fff; transform: translateY(-2px); box-shadow: 0 6px 16px rgba(25,135,84,0.35); }
        .bank-badge { display: inline-flex; align-items: center; gap: 4px; font-size: 11px; font-weight: 600; padding: 3px 9px; border-radius: 12px; white-space: nowrap; }
        .bank-ok   { background: #D4F4E0; color: #0F5132; }
        .bank-warn { background: #FFF4DB; color: #8A6300; }
        .btn-primary-wcu { background: var(--wcu-navy); color: #fff; border: none; padding: 13px 26px; border-radius: 10px; font-weight: 600; font-size: 15px; min-height: 50px; text-decoration: none; display: inline-flex; align-items: center; gap: 8px; }
        .btn-primary-wcu:hover { background: var(--wcu-navy-dark); color: #fff; }
        .btn-back { background: #fff; color: var(--wcu-navy); border: 1.5px solid var(--wcu-border); padding: 13px 22px; border-radius: 10px; font-weight: 600; text-decoration: none; display: inline-block; min-height: 50px; line-height: 22px; }
        .btn-back:hover { background: #F4F5F7; color: var(--wcu-navy); }
        .empty { text-align: center; padding: 40px; color: #9CA3AF; font-size: 14px; }
        .warn-strip { background: #FFF4DB; border-left: 4px solid #D4A017; padding: 12px 16px; border-radius: 6px; font-size: 13px; color: #7A5A00; margin-bottom: 16px; }
        .draft-strip { background: #FEF2F3; border-left: 4px solid #dc3545; padding: 12px 16px; border-radius: 6px; font-size: 13px; color: #842029; margin-bottom: 16px; }
        .calc-box { background: linear-gradient(135deg, #EEF3F9 0%, #DCE6F1 100%); border-left: 5px solid var(--wcu-gold); border-radius: 12px; padding: 20px 24px; margin-top: 18px; }
        .calc-row { display: flex; justify-content: space-between; align-items: center; padding: 8px 0; font-size: 14px; border-bottom: 1px dashed rgba(27,58,92,0.15); }
        .calc-row:last-child { border-bottom: none; padding-top: 14px; margin-top: 6px; border-top: 2px solid var(--wcu-navy); }
        .calc-row .k { color: #4B5563; font-weight: 500; }
        .calc-row .v { color: var(--wcu-navy); font-weight: 700; font-size: 15px; }
        .calc-row.total .v { font-size: 22px; color: #198754; }
        .calc-row.total .k { font-weight: 700; color: var(--wcu-navy); font-size: 15px; }
        .hint-line { font-size: 12px; color: #6B7280; margin-top: 6px; }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University — SIPMS</div>
            <div class="topbar-sub"><?php echo $edit_id ? 'Edit Rejected Batch' : 'Create Payment Batch'; ?></div>
        </div>
        <div class="topbar-right">
            <a href="cs_dept.php"><i class="bi bi-arrow-left"></i> CS Panel</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">

    <div class="page-title"><?php echo $edit_id ? 'Edit Rejected Batch #' . $edit_id : 'Create Payment Batch'; ?></div>
    <div class="page-sub"><?php echo $edit_id ? 'Fix the issues and resubmit the batch for approval.' : 'Build the batch as a draft, review it, then forward it to the College Office.'; ?></div>

    <?php if ($message): ?>
        <div class="alert <?php echo $message_type === 'success' ? 'alert-success' : 'alert-danger'; ?>" style="font-size:14px;">
            <?php echo htmlspecialchars($message); ?>
        </div>
    <?php endif; ?>

    <!-- NEW: UNVERIFIED STUDENTS WARNING -->
    <?php if (!empty($unverified_students)): ?>
        <div class="form-card" style="background: #FFF8E1; border-left: 5px solid #D4A017; padding: 20px 24px; margin-bottom: 24px;">
            <div style="display:flex;align-items:flex-start;gap:14px;">
                <i class="bi bi-exclamation-triangle-fill" style="font-size:26px;color:#D4A017;flex-shrink:0;"></i>
                <div style="flex:1;">
                    <h6 style="color:#7A5A00;font-weight:700;font-size:15px;margin-bottom:8px;">
                        <?php echo count($unverified_students); ?> student(s) cannot be batched yet
                    </h6>
                    <p style="color:#7A5A00;font-size:13px;margin-bottom:10px;">
                        You must <strong>Certify the Completion Letter</strong> and <strong>Upload the 40% Grade</strong> for these students before they can be added to a payment batch.
                    </p>
                    <ul style="margin:0;padding-left:20px;font-size:13px;color:#7A5A00;line-height:1.8;">
                        <?php foreach ($unverified_students as $us): ?>
                            <li>
                                <strong><?php echo htmlspecialchars($us['full_name']); ?></strong>
                                (<?php echo htmlspecialchars($us['institution_id']); ?>)
                                — Missing: 
                                <?php if (!$us['is_certified']) echo '<span style="color:#dc3545;">Letter Certification</span>'; ?>
                                <?php if (!$us['is_certified'] && empty($us['confidential_grade_path'])) echo ' & '; ?>
                                <?php if (empty($us['confidential_grade_path'])) echo '<span style="color:#dc3545;">40% Grade Upload</span>'; ?>
                                <a href="cs_dept.php" style="font-weight:700;color:var(--wcu-navy);margin-left:6px;text-decoration:underline;">Go to Panel</a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <?php if (empty($students_for_table)): ?>
        <div class="form-card">
            <div class="empty">
                <i class="bi bi-inbox" style="font-size:36px;color:#D1D5DB;"></i>
                <p style="margin-top:16px;">No students are currently ready for a new batch.</p>
                <p style="font-size:13px;">Students must have their Completion Letter <strong>Certified</strong> and their 40% Grade <strong>Uploaded</strong> before they appear here.</p>
            </div>
            <div style="text-align:center;">
                <a href="cs_dept.php" class="btn-back">Back to CS Panel</a>
            </div>
        </div>
    <?php else: ?>

        <form method="POST" action="create_batch.php<?php echo $edit_id ? '?edit='.$edit_id : ''; ?>" id="batchForm">
            <?php echo csrf_field(); ?>

            <div class="draft-strip">
                <strong><i class="bi bi-exclamation-triangle-fill"></i> <?php echo $edit_id ? 'Correction Mode:' : 'Draft mode:'; ?></strong>
                <?php echo $edit_id ? 'This batch was rejected. Fix the details below and save it to send it back to Draft.' : 'This batch will be saved as a draft. Nothing is sent to the College Office yet.'; ?>
            </div>

            <div class="form-card">
                <div class="section-h"><i class="bi bi-collection"></i> Batch Details</div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">Batch Name <span class="req">*</span></label>
                        <input type="text" name="batch_name" class="form-control" required value="<?php echo htmlspecialchars($edit_batch['batch_name'] ?? 'Batch_' . date('Y')); ?>">
                    </div>
                    <div class="col-md-3 mb-3">
                        <label class="form-label">Semester <span class="req">*</span></label>
                        <select name="semester" class="form-select" required>
                            <option value="">-- Select --</option>
                            <option value="First" <?php echo ($edit_batch['semester'] ?? '') === 'First' ? 'selected' : ''; ?>>First</option>
                            <option value="Second" <?php echo ($edit_batch['semester'] ?? '') === 'Second' ? 'selected' : ''; ?>>Second</option>
                        </select>
                    </div>
                    <div class="col-md-3 mb-3">
                        <label class="form-label">Year <span class="req">*</span></label>
                        <input type="number" name="year" class="form-control" required min="2000" max="2100" value="<?php echo htmlspecialchars($edit_batch['year'] ?? date('Y')); ?>">
                    </div>
                </div>
            </div>

            <div class="form-card">
                <div class="section-h"><i class="bi bi-cash-coin"></i> Payment Terms</div>
                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">Internship Start Date</label>
                        <input type="date" name="batch_start_date" id="batch_start_date" class="form-control" value="<?php echo htmlspecialchars($edit_batch['batch_start_date'] ?? ''); ?>">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">Internship End Date</label>
                        <input type="date" name="batch_end_date" id="batch_end_date" class="form-control" value="<?php echo htmlspecialchars($edit_batch['batch_end_date'] ?? ''); ?>">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">Daily Rate (ETB) <span class="req">*</span></label>
                        <input type="number" name="batch_daily_rate" id="batch_daily_rate" class="form-control" min="1" step="0.01" required value="<?php echo htmlspecialchars($edit_batch['batch_daily_rate'] ?? number_format($DEFAULT_DAILY_RATE, 2, '.', '')); ?>">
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
                    <i class="bi bi-people"></i> Eligible Students (Certified &amp; Graded)
                    <span class="count-pill"><?php echo count($students_for_table); ?></span>
                </div>

                <?php if ($missing_phone > 0): ?>
                    <div class="warn-strip">
                        <strong><i class="bi bi-exclamation-triangle-fill"></i> Note:</strong>
                        <?php echo (int)$missing_phone; ?> student<?php echo $missing_phone == 1 ? '' : 's'; ?> below <?php echo $missing_phone == 1 ? 'has' : 'have'; ?> no TeleBirr phone number on file. Finance will not be able to pay them until they add one.
                    </div>
                <?php endif; ?>

                <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-3">
                    <div class="search-wrap">
                        <i class="bi bi-search"></i>
                        <input type="text" id="studentSearch" class="form-control" placeholder="Search by name or ID...">
                    </div>
                    <div style="font-size:14px; font-weight:600; cursor:pointer; color:var(--wcu-navy);">
                        <input type="checkbox" id="selectAll" style="cursor:pointer; width:16px; height:16px; vertical-align:middle; margin-right:6px;"> Select All
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="student-table" id="studentTable">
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
                            <?php foreach ($students_for_table as $s): ?>
                                <?php $has_phone = !empty($s['phone']); ?>
                                <tr class="student-row">
                                    <td>
                                        <input type="checkbox" name="students[]" value="<?php echo (int)$s['user_id']; ?>" class="student-cb" <?php echo in_array($s['user_id'], $existing_students) ? 'checked' : ''; ?>>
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
                                        <div style="font-weight:600;color:#374151;font-size:12px;"><?php echo htmlspecialchars($s['org_name'] ?? 'N/A'); ?></div>
                                        <?php if (!empty($s['start_date'])): ?>
                                            <div class="sub-line"><i class="bi bi-calendar-range"></i><?php echo htmlspecialchars($s['start_date']); ?> → <?php echo htmlspecialchars($s['end_date']); ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if (!empty($s['file_path'])): ?>
                                            <a href="download_letter.php?id=<?php echo (int)$s['letter_id']; ?>" target="_blank" class="letter-link">
                                                <i class="bi bi-eye-fill"></i> View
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
                    <i class="bi bi-save"></i> <?php echo $edit_id ? 'Save Changes & Reset to Draft' : 'Save as Draft'; ?>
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
const elDays     = document.getElementById('calcDays');
const elRate     = document.getElementById('calcRate');
const elPerStudent = document.getElementById('calcPerStudent');
const elStudents = document.getElementById('calcStudents');
const elTotal    = document.getElementById('calcTotal');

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

const searchInput = document.getElementById('studentSearch');
const selectAllCb = document.getElementById('selectAll');
const tableRows   = document.querySelectorAll('.student-row');

if (searchInput) {
    searchInput.addEventListener('input', function() {
        const query = this.value.toLowerCase().trim();
        tableRows.forEach(row => {
            const text = row.innerText.toLowerCase();
            if (text.includes(query)) { row.style.display = ''; } 
            else { row.style.display = 'none'; }
        });
        selectAllCb.checked = false;
        updatePreview();
    });
}

if (selectAllCb) {
    selectAllCb.addEventListener('change', function() {
        const isChecked = this.checked;
        tableRows.forEach(row => {
            if (row.style.display !== 'none') {
                const cb = row.querySelector('.student-cb');
                if (cb) cb.checked = isChecked;
            }
        });
        updatePreview();
    });
}

document.querySelectorAll('.student-cb').forEach(cb => {
    cb.addEventListener('change', function() {
        updatePreview();
        let visibleChecked = 0, visibleTotal = 0;
        tableRows.forEach(row => {
            if (row.style.display !== 'none') {
                visibleTotal++;
                const rowCb = row.querySelector('.student-cb');
                if (rowCb && rowCb.checked) visibleChecked++;
            }
        });
        if (visibleChecked === 0) { selectAllCb.checked = false; selectAllCb.indeterminate = false; }
        else if (visibleChecked === visibleTotal) { selectAllCb.checked = true; selectAllCb.indeterminate = false; }
        else { selectAllCb.checked = false; selectAllCb.indeterminate = true; }
    });
});

updatePreview();
</script>

</body>
</html>