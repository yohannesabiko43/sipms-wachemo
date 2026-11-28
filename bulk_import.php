<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if (!in_array($_SESSION['role'], ['admin', 'cs_dept'], true)) {
    header('Location: dashboard.php');
    exit;
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

$user_id   = (int)$_SESSION['user_id'];
$role      = $_SESSION['role'];
$full_name = $_SESSION['full_name'];

$message = '';
$message_type = '';
$error_rows = [];

// ---------- DOWNLOAD CREDENTIALS ----------
if (isset($_GET['download_credentials'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="SIPMS_Student_Credentials_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Full Name', 'Institution ID', 'Username', 'Password', 'Email', 'Dept', 'Year']);
    
    $stmt = $pdo->query("
        SELECT il.username, il.temp_password, il.email, u.full_name, u.institution_id, u.department, u.year_level 
        FROM import_logs il 
        JOIN users u ON u.user_id = il.student_id 
        ORDER BY il.log_id DESC
    ");
    while ($row = $stmt->fetch()) {
        fputcsv($out, [$row['full_name'], $row['institution_id'], $row['username'], $row['temp_password'], $row['email'], $row['department'], $row['year_level']]);
    }
    fclose($out);
    exit;
}

// ---------- CLEAR LOG (Admin Only) ----------
if (isset($_GET['clear_log']) && $role === 'admin') {
    $pdo->query("TRUNCATE TABLE import_logs");
    header('Location: bulk_import.php');
    exit;
}

// ---------- HANDLE BULK UPLOAD ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['csv_file'])) {
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        $message = 'Security check failed. Please refresh the page and try again.';
        $message_type = 'error';
    } else {
        $file = $_FILES['csv_file'];
        
        if ($file['error'] !== UPLOAD_ERR_OK) {
            $message = 'Please choose a valid CSV file to upload.';
            $message_type = 'error';
        } else {
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if ($ext !== 'csv') {
                $message = 'Only .CSV files are allowed.';
                $message_type = 'error';
            } else {
                $handle = fopen($file['tmp_name'], 'r');
                if ($handle !== false) {
                    fgetcsv($handle); // Skip header
                    $row_num = 1;
                    $success_count = 0;
                    
                    while (($data = fgetcsv($handle, 1000, ',')) !== false) {
                        $row_num++;
                        $s_name  = trim($data[0] ?? '');
                        $s_id    = trim($data[1] ?? '');
                        $s_dept  = strtoupper(trim($data[2] ?? ''));
                        $s_year  = (int)trim($data[3] ?? 0);
                        $s_email = trim($data[4] ?? '');
                        $s_phone = trim($data[5] ?? '');
                        
                        if ($s_name === '' && $s_id === '') continue;
                        
                        // Validation
                        if ($s_name === '' || $s_id === '' || !in_array($s_dept, ['CS', 'IT', 'IS', 'SE'])) {
                            $error_rows[] = "Row $row_num: Missing Name, ID, or invalid Department ($s_dept).";
                            continue;
                        }
                        
                        $chk = $pdo->prepare("SELECT user_id FROM users WHERE institution_id = ? LIMIT 1");
                        $chk->execute([$s_id]);
                        if ($chk->fetch()) {
                            $error_rows[] = "Row $row_num: ID $s_id already exists in the system.";
                            continue;
                        }
                        
                        try {
                            $pdo->beginTransaction(); // Start transaction to ensure both user and log are saved

                            // 1. Create User
                            $username = strtolower(str_replace(' ', '', $s_name)) . rand(10, 99);
                            $password = 'wcu' . rand(1000, 9999);
                            $hash = password_hash($password, PASSWORD_DEFAULT);
                            
                            $ins = $pdo->prepare("INSERT INTO users (full_name, institution_id, username, password_hash, email, phone, role, account_status, department, year_level) VALUES (?, ?, ?, ?, ?, ?, 'student', 'active', ?, ?)");
                            $ins->execute([$s_name, $s_id, $username, $hash, $s_email, $s_phone, $s_dept, $s_year]);
                            $new_user_id = (int)$pdo->lastInsertId();

                            // 2. Save to Permanent Log
                            $log = $pdo->prepare("INSERT INTO import_logs (student_id, username, temp_password, email, imported_by) VALUES (?, ?, ?, ?, ?)");
                            $log->execute([$new_user_id, $username, $password, $s_email, $user_id]);

                            $pdo->commit(); // Save both permanently
                            $success_count++;
                        } catch (Exception $e) {
                            $pdo->rollBack();
                            $error_rows[] = "Row $row_num: Database Error - " . $e->getMessage();
                        }
                    }
                    fclose($handle);
                    
                    if ($success_count > 0) {
                        $message = "$success_count student(s) imported successfully. They are now saved permanently below.";
                        $message_type = 'success';
                    } else {
                        $message = "No students were imported. Please check the errors below.";
                        $message_type = 'error';
                    }
                }
            }
        }
    }
}

// ---------- FETCH PERMANENT LOG ----------
$cred_stmt = $pdo->query("
    SELECT il.*, u.full_name, u.institution_id, u.department, u.year_level 
    FROM import_logs il 
    JOIN users u ON u.user_id = il.student_id 
    ORDER BY il.log_id DESC
");
$recent_credentials = $cred_stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Bulk Import Students — SIPMS</title>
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

        .panel { background: #fff; border-radius: 12px; padding: 28px; box-shadow: 0 8px 30px rgba(27,58,92,0.06); margin-bottom: 24px; }
        .panel h5 { color: var(--wcu-navy); font-weight: 700; font-size: 16px; margin-bottom: 16px; padding-bottom: 12px; border-bottom: 1px solid var(--wcu-border); display: flex; align-items: center; gap: 10px; }
        
        .btn-primary-wcu { background: var(--wcu-navy); color: #fff; border: none; padding: 12px 24px; border-radius: 8px; font-weight: 600; font-size: 14px; text-decoration: none; display: inline-flex; align-items: center; gap: 8px; }
        .btn-primary-wcu:hover { background: var(--wcu-navy-dark); color: #fff; }
        .btn-outline-wcu { background: #fff; color: var(--wcu-navy); border: 1.5px solid var(--wcu-border); padding: 12px 24px; border-radius: 8px; font-weight: 600; font-size: 14px; text-decoration: none; display: inline-flex; align-items: center; gap: 8px; }
        .btn-outline-wcu:hover { background: #F4F5F7; }
        
        .btn-download-cred { background: #198754; color: #fff; border: none; padding: 12px 24px; border-radius: 8px; font-weight: 700; font-size: 14px; text-decoration: none; display: inline-flex; align-items: center; gap: 8px; }
        .btn-download-cred:hover { background: #146c43; color: #fff; }

        .table { font-size: 13px; margin-bottom: 0; }
        .table th { font-size: 11px; text-transform: uppercase; letter-spacing: 0.4px; color: #6B7280; border-bottom: 2px solid var(--wcu-border); font-weight: 600; white-space: nowrap; }
        .table td { vertical-align: middle; white-space: nowrap; }
        
        .alert-success { background: #F0FBF4; border-left: 5px solid #198754; color: #0F5132; }
        .alert-danger { background: #FEF2F3; border-left: 5px solid #dc3545; color: #842029; }
        
        .error-list { margin: 0; padding-left: 20px; font-size: 13px; line-height: 1.6; }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University — SIPMS</div>
            <div class="topbar-sub">Student Registrar Feed</div>
        </div>
        <div class="topbar-right">
            <a href="<?php echo $role === 'admin' ? 'admin_users.php' : 'cs_dept.php'; ?>"><i class="bi bi-arrow-left"></i> Back</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">

    <div class="page-title">Student Registrar Feed</div>
    <div class="page-sub">Upload a CSV file to create multiple student accounts instantly.</div>

    <?php if ($message): ?>
        <div class="alert <?php echo $message_type === 'success' ? 'alert-success' : 'alert-danger'; ?>" style="font-size:14px; margin-bottom: 24px;">
            <?php echo htmlspecialchars($message); ?>
        </div>
    <?php endif; ?>

    <?php if (!empty($error_rows)): ?>
        <div class="panel" style="border-left: 5px solid #dc3545;">
            <h5 style="color: #842029;"><i class="bi bi-exclamation-triangle-fill"></i> Import Errors</h5>
            <ul class="error-list" style="color: #842029;">
                <?php foreach ($error_rows as $err): ?>
                    <li><?php echo htmlspecialchars($err); ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <!-- PERMANENT CREDENTIALS LOG -->
    <div class="panel" style="border-left: 5px solid #198754; background: #F0FBF4;">
        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 16px; margin-bottom: 16px;">
            <div>
                <h5 style="color: #0F5132; border: none; padding: 0; margin: 0;"><i class="bi bi-shield-lock-fill"></i> Student Credentials Log</h5>
                <p style="font-size: 13px; color: #0F5132; margin: 4px 0 0;">All generated usernames and passwords are permanently saved here.</p>
            </div>
            <div style="display: flex; gap: 10px; flex-wrap: wrap;">
                <a href="bulk_import.php?download_credentials=1" class="btn-download-cred">
                    <i class="bi bi-download"></i> Download CSV
                </a>
                <?php if ($role === 'admin'): ?>
                <a href="bulk_import.php?clear_log=1" class="btn-outline-wcu" style="border-color: #B7E4C7; color: #0F5132;" onclick="return confirm('Clear the entire credentials log?');">
                    <i class="bi bi-x-circle"></i> Clear Log
                </a>
                <?php endif; ?>
            </div>
        </div>
        
        <?php if (empty($recent_credentials)): ?>
            <div style="background: #fff; border-radius: 8px; padding: 30px; text-align: center; color: #6B7280; font-size: 14px; border: 1px solid #B7E4C7;">
                No students imported yet. Upload a CSV file below to generate credentials.
            </div>
        <?php else: ?>
            <div class="table-responsive" style="background: #fff; border-radius: 8px; border: 1px solid #B7E4C7; max-height: 400px; overflow-y: auto;">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Full Name</th>
                            <th>Institution ID</th>
                            <th>Username</th>
                            <th>Password</th>
                            <th>Email</th>
                            <th>Dept / Year</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($recent_credentials as $st): ?>
                            <tr>
                                <td><strong><?php echo htmlspecialchars($st['full_name']); ?></strong></td>
                                <td><?php echo htmlspecialchars($st['institution_id']); ?></td>
                                <td style="font-family: monospace; color: var(--wcu-navy); font-weight: 700;"><?php echo htmlspecialchars($st['username']); ?></td>
                                <td style="font-family: monospace; color: #dc3545; font-weight: 700;"><?php echo htmlspecialchars($st['temp_password']); ?></td>
                                <td style="font-size: 12px; color: #4B5563;"><?php echo htmlspecialchars($st['email'] ?? 'N/A'); ?></td>
                                <td><?php echo htmlspecialchars($st['department']); ?> - Y<?php echo htmlspecialchars($st['year_level']); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <div class="panel">
        <h5><i class="bi bi-upload"></i> Upload Student List</h5>
        <p style="font-size: 14px; color: #4B5563; margin-bottom: 20px;">
            1. Download the template below.<br>
            2. Fill in the student details.<br>
            3. Save as <strong>.CSV</strong> and upload it here.
        </p>
        
        <div style="display: flex; gap: 12px; margin-bottom: 24px; flex-wrap: wrap;">
            <a href="bulk_import.php?download_template=1" class="btn-outline-wcu">
                <i class="bi bi-download"></i> Download CSV Template
            </a>
        </div>

        <form method="POST" action="bulk_import.php" enctype="multipart/form-data">
            <?php echo csrf_field(); ?>
            <div style="background: #F8FAFC; border: 2px dashed var(--wcu-border); border-radius: 12px; padding: 32px; text-align: center;">
                <i class="bi bi-file-earmark-spreadsheet" style="font-size: 40px; color: var(--wcu-navy);"></i>
                <div style="margin-top: 16px; margin-bottom: 16px;">
                    <input type="file" name="csv_file" accept=".csv" required style="font-size: 14px;">
                </div>
                <button type="submit" class="btn-primary-wcu">
                    <i class="bi bi-cloud-upload-fill"></i> Import Students Now
                </button>
            </div>
        </form>
    </div>

</main>

</body>
</html>