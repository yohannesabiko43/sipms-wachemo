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

$user_id = (int)$_SESSION['user_id'];
$full_name = $_SESSION['full_name'];

/* ============================================================
 * HANDLE LETTER CERTIFICATION
 * ============================================================ */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'certify_letter') {
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        flash_set('error', 'Security check failed.', 'Please try again.');
    } else {
        $letter_id = (int)$_POST['letter_id'];
        
        try {
            $stmt = $pdo->prepare("SELECT file_path FROM completion_letters WHERE letter_id = ?");
            $stmt->execute([$letter_id]);
            $file = $stmt->fetch();
            
            if ($file) {
                $abs_path = __DIR__ . '/' . $file['file_path'];
                if (file_exists($abs_path)) {
                    $file_hash = hash_file('sha256', $abs_path);
                    
                    $upd = $pdo->prepare("UPDATE completion_letters SET is_certified = 1, certified_by = ?, certified_at = NOW(), file_hash = ? WHERE letter_id = ?");
                    $upd->execute([$user_id, $file_hash, $letter_id]);
                    
                    $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_id, target_type, ip_address) VALUES (?, 'CS_CERTIFY_LETTER', ?, 'completion_letter', ?)");
                    $log->execute([$user_id, $letter_id, $_SERVER['REMOTE_ADDR'] ?? null]);
                    
                    flash_set('success', 'Letter Certified', 'The physical letter has been verified against the digital scan. The file is now locked.');
                } else {
                    flash_set('error', 'Error', 'File not found on server.');
                }
            }
        } catch (Exception $e) {
            die("<h1 style='color:red;'>Database Error:</h1><p>" . $e->getMessage() . "</p>");
        }
    }
    header('Location: cs_dept.php');
    exit;
}

/* ============================================================
 * NEW: HANDLE CREATE STUDENT
 * ============================================================ */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'create_student') {
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        flash_set('error', 'Security check failed.', 'Please try again.');
    } else {
        $fn   = trim($_POST['full_name'] ?? '');
        $iid  = trim($_POST['institution_id'] ?? '');
        $un   = trim($_POST['username'] ?? '');
        $em   = trim($_POST['email'] ?? '');
        $ph   = trim($_POST['phone'] ?? '');
        $dept = trim($_POST['department'] ?? '');
        $year = (int)($_POST['year_level'] ?? 0);
        $pw   = $_POST['password'] ?? '';

        // Validate Department/Year rules (using 'A' as default grade)
        $eligibility = internship_eligibility_error($dept, $year, 'A');
        if ($eligibility !== null) {
            flash_set('error', 'Invalid Dept/Year', $eligibility);
        } elseif ($fn === '' || $iid === '' || $un === '' || $em === '' || $pw === '' || strlen($pw) < 6) {
            flash_set('error', 'Missing Fields', 'All starred fields are required. Password must be at least 6 characters.');
        } else {
            $chk = $pdo->prepare("SELECT user_id FROM users WHERE username = ? OR institution_id = ? LIMIT 1");
            $chk->execute([$un, $iid]);
            if ($chk->fetch()) {
                flash_set('error', 'Duplicate User', 'Username or Institution ID already exists.');
            } else {
                $hash = password_hash($pw, PASSWORD_DEFAULT);
                $ins = $pdo->prepare("INSERT INTO users (full_name, institution_id, username, password_hash, email, phone, role, account_status, department, year_level) VALUES (?, ?, ?, ?, ?, ?, 'student', 'active', ?, ?)");
                $ins->execute([$fn, $iid, $un, $hash, $em, $ph, $dept, $year]);
                $new_id = (int)$pdo->lastInsertId();

                // Send Email using the PHPMailer function from helpers.php
                $email_status = '';
                if (function_exists('send_system_email')) {
                    $email_subject = "Your SIPMS Account Credentials";
                    $email_body = "
                        <div style='font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; padding: 20px; border: 1px solid #E5E7EB; border-radius: 8px;'>
                            <h2 style='color: #1B3A5C;'>Welcome to SIPMS</h2>
                            <p>Hello <strong>" . htmlspecialchars($fn) . "</strong>,</p>
                            <p>Your internship student account has been created by the CS Department. Here are your login credentials:</p>
                            <div style='background: #F7F8FA; padding: 15px; border-radius: 6px; margin: 20px 0;'>
                                <p style='margin: 5px 0;'><strong>Username:</strong> " . htmlspecialchars($un) . "</p>
                                <p style='margin: 5px 0;'><strong>Password:</strong> " . htmlspecialchars($pw) . "</p>
                            </div>
                            <p>Please log in at the SIPMS portal and change your password immediately for security.</p>
                            <p style='font-size: 12px; color: #6B7280; margin-top: 30px;'>If you did not expect this email, please contact the CS Department.</p>
                        </div>
                    ";
                    
                    if (send_system_email($em, $fn, $email_subject, $email_body)) {
                        $email_status = " An email with their credentials has been sent to $em.";
                    } else {
                        $email_status = " However, the email could not be sent. Please check your SMTP settings.";
                    }
                }

                $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_id, target_type, ip_address) VALUES (?, 'CS_CREATE_STUDENT', ?, 'user', ?)");
                $log->execute([$user_id, $new_id, $_SERVER['REMOTE_ADDR'] ?? null]);

                flash_set('success', 'Student Created', "Student '$fn' created successfully.$email_status");
            }
        }
    }
    header('Location: cs_dept.php');
    exit;
}

/* ============================================================
 * BULK EXPORT TO CSV
 * ============================================================ */
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    if (!csrf_verify($_GET['token'] ?? '')) {
        flash_set('error', 'Security check failed', 'The export link is invalid or expired.');
        header('Location: cs_dept.php');
        exit;
    }

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="SIPMS_Student_List_' . date('Y-m-d') . '.csv"');

    $output = fopen('php://output', 'w');

    fputcsv($output, [
        'Student Name', 'Institution ID', 'Phone', 'Email', 
        'Organization', 'Start Date', 'End Date', 'Letter Status', 'Batch Status'
    ]);

    $stmt = $pdo->query("
        SELECT
            u.full_name, u.institution_id, u.phone, u.email,
            ir.org_name, ir.start_date, ir.end_date,
            cl.letter_id, cl.is_certified,
            pr.request_id, pb.batch_name
        FROM users u
        INNER JOIN internship_returns ir ON ir.student_id = u.user_id
        LEFT JOIN completion_letters cl ON cl.student_id = u.user_id
        LEFT JOIN payment_requests pr ON pr.student_id = u.user_id AND pr.status NOT IN ('rejected')
        LEFT JOIN payment_batches pb ON pb.batch_id = pr.batch_id
        WHERE u.role = 'student'
        ORDER BY u.full_name ASC
    ");
    $rows = $stmt->fetchAll();

    foreach ($rows as $row) {
        $letter_status = $row['letter_id'] ? ($row['is_certified'] ? 'Certified' : 'Pending Cert') : 'Missing';
        $batch_status = $row['request_id'] ? 'In batch: ' . $row['batch_name'] : ($row['is_certified'] ? 'Ready for batch' : 'Waiting for cert');
        
        fputcsv($output, [
            $row['full_name'],
            $row['institution_id'],
            $row['phone'] ?? '—',
            $row['email'] ?? '—',
            $row['org_name'],
            $row['start_date'],
            $row['end_date'],
            $letter_status,
            $batch_status
        ]);
    }

    fclose($output);
    
    try {
        $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_type, ip_address) VALUES (?, 'EXPORT_STUDENT_LIST', 'report', ?)");
        $log->execute([$_SESSION['user_id'], $_SERVER['REMOTE_ADDR'] ?? null]);
    } catch (Exception $e) { /* silent */ }
    
    exit;
}

/* ============================================================
 * NORMAL PAGE LOAD
 * ============================================================ */
$stmt = $pdo->query("
    SELECT
        u.user_id, u.full_name, u.institution_id, u.phone, u.email,
        ir.return_id, ir.org_name, ir.start_date, ir.end_date, ir.submitted_at, ir.confidential_grade_path,
        cl.letter_id, cl.is_certified,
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
    if ($s['letter_id'] && $s['is_certified'] && !$s['request_id']) $ready++;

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
        
        .btn-export-csv { background: #198754; color: #fff; padding: 8px 16px; border-radius: 8px; font-size: 13px; font-weight: 600; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; margin-left: 8px; }
        .btn-export-csv:hover { background: #146c43; color: #fff; }

        .table { font-size: 14px; margin-bottom: 0; }
        .table th { font-size: 12px; text-transform: uppercase; letter-spacing: 0.4px; color: #6B7280; border-bottom: 2px solid var(--wcu-border); font-weight: 600; white-space: nowrap; }
        .table td { vertical-align: middle; }
        .badge-soft { font-size: 11px; padding: 4px 10px; border-radius: 20px; font-weight: 600; display: inline-block; }
        .badge-ok    { background: #D4F4E0; color: #0F5132; }
        .badge-warn  { background: #FFF4DB; color: #8A6300; }
        .badge-bad   { background: #F8D7DA; color: #842029; }
        .badge-info  { background: #DBEAFE; color: #1E40AF; }
        .badge-grey  { background: #EEF0F3; color: #4B5563; }
        
        .btn-certify { background: #10B981; color: #fff; border: none; padding: 4px 10px; border-radius: 6px; font-weight: 700; font-size: 11px; text-decoration: none; display: inline-flex; align-items: center; gap: 4px; box-shadow: 0 2px 5px rgba(16,185,129,0.3); margin-top: 4px; cursor: pointer; }
        .btn-certify:hover { background: #059669; color: #fff; }

        .btn-cancel { font-size: 12px; padding: 5px 12px; border-radius: 6px; background: #fff; color: #dc3545; border: 1.5px solid #dc3545; font-weight: 600; text-decoration: none; display: inline-flex; align-items: center; gap: 5px; }
        .btn-cancel:hover { background: #dc3545; color: #fff; }
        
        .btn-forward { font-size: 12px; padding: 5px 12px; border-radius: 6px; background: var(--wcu-navy); color: #fff; border: 1.5px solid var(--wcu-navy); font-weight: 600; text-decoration: none; display: inline-flex; align-items: center; gap: 5px; }
        .btn-forward:hover { background: var(--wcu-navy-dark); color: #fff; }

        .btn-edit-batch { font-size: 12px; padding: 5px 12px; border-radius: 6px; background: #F59E0B; color: #fff; border: 1.5px solid #F59E0B; font-weight: 600; text-decoration: none; display: inline-flex; align-items: center; gap: 5px; }
        .btn-edit-batch:hover { background: #D97706; border-color: #D97706; color: #fff; }

        .btn-chat { font-size: 12px; padding: 5px 12px; border-radius: 6px; background: var(--wcu-gold); color: #fff; border: 1.5px solid var(--wcu-gold); font-weight: 600; text-decoration: none; display: inline-flex; align-items: center; gap: 5px; margin-left: 4px; }
        .btn-chat:hover { background: #B8860B; color: #fff; border-color: #B8860B; }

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
        
        .form-label { font-size: 12px; font-weight: 600; color: #2B3A4A; margin-bottom: 4px; }
        .form-control, .form-select { font-size: 14px; padding: 9px 12px; border: 1.5px solid var(--wcu-border); border-radius: 8px; }
        .form-control:focus, .form-select:focus { border-color: var(--wcu-navy); box-shadow: 0 0 0 3px rgba(27,58,92,0.08); }
        .btn-create-user { background: var(--wcu-navy); color: #fff; border: none; padding: 10px 20px; border-radius: 8px; font-weight: 600; font-size: 14px; }
        .btn-create-user:hover { background: var(--wcu-navy-dark); color: #fff; }

        @media (max-width: 700px) {
            .topbar-title { font-size: 13px; }
            .topbar-sub { display: none; }
            .table-responsive { font-size: 13px; }
            .btn-new-batch { margin-left: 0; width: 100%; justify-content: center; margin-top: 10px;}
            .btn-export-csv { margin-left: 0; width: 100%; justify-content: center; margin-top: 10px;}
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
            <a href="bulk_import.php" style="background: #D4A017; color: #fff; font-weight: 700; border-color: #D4A017;"><i class="bi bi-file-earmark-spreadsheet"></i> Import Students</a>
            <a href="manage_placements.php" style="background: #7C3AED; color: #fff; font-weight: 700; border-color: #7C3AED;"><i class="bi bi-briefcase-fill"></i> Placements</a>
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

    <!-- =========== NEW: CREATE STUDENT =========== -->
    <div class="panel" style="border-left: 5px solid var(--wcu-navy); background: #FCFCFD;">
        <h5><i class="bi bi-person-plus-fill" style="color: var(--wcu-navy);"></i> Create New Internship Student</h5>
        <p style="font-size: 13px; color: #6B7280; margin-bottom: 16px;">Create an account for a student. Their login credentials will be sent to their email via SMTP.</p>
        
        <form method="POST" action="cs_dept.php">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="create_student">

            <div class="row g-3">
                <div class="col-md-4">
                    <div class="form-label">Full Name *</div>
                    <input type="text" name="full_name" class="form-control" required placeholder="e.g., Abebe Kebede">
                </div>
                <div class="col-md-4">
                    <div class="form-label">Institution ID *</div>
                    <input type="text" name="institution_id" class="form-control" required placeholder="e.g., WCU12345">
                </div>
                <div class="col-md-4">
                    <div class="form-label">Username *</div>
                    <input type="text" name="username" class="form-control" required placeholder="e.g., abebe.k">
                </div>
                <div class="col-md-4">
                    <div class="form-label">Email Address *</div>
                    <input type="email" name="email" class="form-control" required placeholder="student@gmail.com">
                </div>
                <div class="col-md-4">
                    <div class="form-label">Phone Number</div>
                    <input type="text" name="phone" class="form-control" placeholder="e.g., 0911234567">
                </div>
                <div class="col-md-4">
                    <div class="form-label">Temporary Password * (min 6 chars)</div>
                    <input type="text" name="password" class="form-control" required minlength="6" placeholder="Create a strong password">
                </div>
                <div class="col-md-6">
                    <div class="form-label">Department * (CS/IT/IS: Year 3 | SE: Year 4)</div>
                    <select name="department" class="form-select" required>
                        <option value="">— Select Department —</option>
                        <option value="CS">Computer Science (CS)</option>
                        <option value="IT">Information Technology (IT)</option>
                        <option value="IS">Information Systems (IS)</option>
                        <option value="SE">Software Engineering (SE)</option>
                    </select>
                </div>
                <div class="col-md-6">
                    <div class="form-label">Year Level *</div>
                    <select name="year_level" class="form-select" required>
                        <option value="">— Select Year —</option>
                        <option value="2">Year 2</option>
                        <option value="3">Year 3</option>
                        <option value="4">Year 4</option>
                        <option value="5">Year 5</option>
                    </select>
                </div>
            </div>

            <div style="margin-top: 20px;">
                <button type="submit" class="btn-create-user">
                    <i class="bi bi-person-check-fill"></i> Create Student & Send Email
                </button>
            </div>
        </form>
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
            <a href="cs_dept.php?export=csv&token=<?php echo urlencode(csrf_token()); ?>" class="btn-export-csv">
                <i class="bi bi-file-earmark-excel"></i> Export to Excel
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
                                <td style="text-align:right; white-space:nowrap;">
                                    
                                    <!-- LOGIC: If Draft, show Forward & Cancel -->
                                    <?php if ($b['status'] === 'draft'): ?>
                                        <a href="forward_batch.php?id=<?php echo (int)$b['batch_id']; ?>&token=<?php echo urlencode(csrf_token()); ?>" class="btn-forward">
                                            <i class="bi bi-send"></i> Forward
                                        </a>
                                        <a href="cancel_batch.php?id=<?php echo (int)$b['batch_id']; ?>&token=<?php echo urlencode(csrf_token()); ?>" class="btn-cancel" style="margin-left:4px;">
                                            <i class="bi bi-x-circle"></i> Cancel
                                        </a>
                                    
                                    <!-- LOGIC: If Rejected, show Edit button -->
                                    <?php elseif ($b['status'] === 'rejected'): ?>
                                        <a href="create_batch.php?edit=<?php echo (int)$b['batch_id']; ?>" class="btn-edit-batch">
                                            <i class="bi bi-pencil-square"></i> Edit Rejected Batch
                                        </a>
                                    
                                    <!-- LOGIC: If Pending College, show Cancel -->
                                    <?php elseif ($b['status'] === 'pending_college'): ?>
                                        <a href="cancel_batch.php?id=<?php echo (int)$b['batch_id']; ?>&token=<?php echo urlencode(csrf_token()); ?>" class="btn-cancel">
                                            <i class="bi bi-x-circle"></i> Cancel
                                        </a>
                                    <?php endif; ?>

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
                            <th>Letter & Certify</th>
                            <th>40% Grade</th>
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
                                        <?php if ($s['is_certified']): ?>
                                            <span class="badge-soft badge-ok"><i class="bi bi-shield-check"></i> Certified</span>
                                            <div style="margin-top: 4px;">
                                                <a href="download_letter.php?id=<?php echo (int)$s['letter_id']; ?>" target="_blank" style="font-size:11px; font-weight:600; text-decoration:none; color: var(--wcu-navy);">View File</a>
                                            </div>
                                        <?php else: ?>
                                            <span class="badge-soft badge-warn"><i class="bi bi-exclamation-circle"></i> Pending Cert</span>
                                            <div style="margin-top: 4px;">
                                                <button type="button" class="btn-certify certify-btn" 
                                                    data-letter-id="<?php echo (int)$s['letter_id']; ?>"
                                                    data-student-name="<?php echo htmlspecialchars($s['full_name']); ?>"
                                                    data-letter-url="download_letter.php?id=<?php echo (int)$s['letter_id']; ?>"
                                                    data-bs-toggle="modal" data-bs-target="#certifyModal">
                                                    <i class="bi bi-check-circle-fill"></i> Certify
                                                </button>
                                            </div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="badge-soft badge-bad">Missing</span>
                                    <?php endif; ?>
                                </td>
                                
                                <!-- 40% GRADE CELL -->
                                <td>
                                    <?php if (!empty($s['confidential_grade_path'])): ?>
                                        <a href="download_grade.php?id=<?php echo (int)$s['return_id']; ?>" class="badge-soft badge-info" style="text-decoration:none;">
                                            <i class="bi bi-shield-lock-fill"></i> View Grade
                                        </a>
                                    <?php else: ?>
                                        <a href="upload_grade_cs.php?id=<?php echo (int)$s['return_id']; ?>" class="badge-soft badge-warn" style="text-decoration:none;">
                                            <i class="bi bi-upload"></i> Upload 40%
                                        </a>
                                    <?php endif; ?>
                                </td>
                                
                                <td>
                                    <?php if ($s['request_id']): ?>
                                        <span class="badge-soft badge-info">In batch — <?php echo htmlspecialchars($s['batch_name']); ?></span>
                                    <?php elseif ($s['letter_id'] && $s['is_certified']): ?>
                                        <span class="badge-soft badge-warn">Ready</span>
                                    <?php else: ?>
                                        <span class="badge-soft badge-grey">Waiting for cert</span>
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

<!-- CERTIFY MODAL -->
<div class="modal fade" id="certifyModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST" action="cs_dept.php" id="certifyForm">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="certify_letter">
                <input type="hidden" name="letter_id" id="modal_letter_id" value="">
                <div class="modal-header" style="background: #1B3A5C; color: white;">
                    <h5 class="modal-title"><i class="bi bi-shield-lock-fill"></i> Certify Completion Letter</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" style="padding: 30px;">
                    <p style="font-size: 15px;">You are about to digitally lock the completion letter for <strong id="modal_student_name" style="color: var(--wcu-navy);"></strong>.</p>
                    
                    <div class="alert alert-warning mb-4" style="font-size: 13px; border-left: 4px solid #D4A017;">
                        <i class="bi bi-exclamation-triangle-fill"></i> <strong>Strict Verification Required:</strong> You must perform these checks to protect university funds.
                    </div>

                    <div class="mb-4">
                        <a href="#" id="modal_view_link" target="_blank" class="btn btn-outline-primary w-100 py-3" style="font-weight: 700; border-width: 2px;">
                            <i class="bi bi-file-earmark-pdf-fill"></i> 1. Open and View Scanned Letter
                        </a>
                    </div>

                    <div class="form-check mb-3" style="background: #F8FAFC; padding: 15px 15px 15px 45px; border-radius: 8px; border: 1px solid #E5E7EB;">
                        <input class="form-check-input" type="checkbox" id="check1" style="width: 20px; height: 20px; margin-left: -30px; margin-top: 0;">
                        <label class="form-check-label" for="check1" style="font-weight: 600; font-size: 14px; cursor: pointer; display: block;">
                            I confirm I have opened and viewed the digital scan.
                        </label>
                    </div>

                    <div class="form-check mb-3" style="background: #F8FAFC; padding: 15px 15px 15px 45px; border-radius: 8px; border: 1px solid #E5E7EB;">
                        <input class="form-check-input" type="checkbox" id="check2" style="width: 20px; height: 20px; margin-left: -30px; margin-top: 0;">
                        <label class="form-check-label" for="check2" style="font-weight: 600; font-size: 14px; cursor: pointer; display: block;">
                            I physically hold the original paper from the organization, and it matches this scan exactly.
                        </label>
                    </div>
                </div>
                <div class="modal-footer" style="background: #F8FAFC;">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success" id="confirmCertifyBtn" style="font-weight: 700;" disabled>
                        <i class="bi bi-lock-fill"></i> Sign & Certify File
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Add Bootstrap JS for the Modal -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    const certifyModal = document.getElementById('certifyModal');
    if (certifyModal) {
        certifyModal.addEventListener('show.bs.modal', function(event) {
            const button = event.relatedTarget;
            const letterId = button.getAttribute('data-letter-id');
            const studentName = button.getAttribute('data-student-name');
            const letterUrl = button.getAttribute('data-letter-url');

            // Populate modal data
            document.getElementById('modal_letter_id').value = letterId;
            document.getElementById('modal_student_name').textContent = studentName;
            document.getElementById('modal_view_link').href = letterUrl;
            
            // Reset checkboxes and disable submit button
            document.getElementById('check1').checked = false;
            document.getElementById('check2').checked = false;
            document.getElementById('confirmCertifyBtn').disabled = true;
        });

        const check1 = document.getElementById('check1');
        const check2 = document.getElementById('check2');
        const confirmBtn = document.getElementById('confirmCertifyBtn');

        function validateChecks() {
            confirmBtn.disabled = !(check1.checked && check2.checked);
        }

        check1.addEventListener('change', validateChecks);
        check2.addEventListener('change', validateChecks);
    }
});
</script>

</body>
</html>