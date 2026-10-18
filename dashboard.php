<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

$user_id    = (int)$_SESSION['user_id'];
$full_name  = $_SESSION['full_name'];
$role       = $_SESSION['role'];
$inst_id    = $_SESSION['institution_id'];

// ---------- Fetch current profile photo ----------
$stmt = $pdo->prepare("SELECT profile_photo FROM users WHERE user_id = ? LIMIT 1");
$stmt->execute([$user_id]);
$my_photo = $stmt->fetchColumn();

$role_labels = [
    'student'            => 'Internship Student',
    'cs_dept'            => 'CS Department',
    'college'            => 'College Office',
    'academic_vp'        => 'Academic VP Office',
    'admin_vp'           => 'Administrative VP Office',
    'industrial_linkage' => 'Industrial Linkage',
    'finance'            => 'Finance Office',
    'admin'              => 'System Administrator',
];
$role_label = $role_labels[$role] ?? $role;

$my_return    = null;
$my_request   = null;
$my_letters   = null;
$reminder_days = 0;

if ($role === 'student') {
    $stmt = $pdo->prepare("SELECT * FROM internship_returns WHERE student_id = ? ORDER BY return_id DESC LIMIT 1");
    $stmt->execute([$user_id]);
    $my_return = $stmt->fetch();

    if ($my_return) {
        $stmt = $pdo->prepare("SELECT * FROM payment_requests WHERE student_id = ? ORDER BY request_id DESC LIMIT 1");
        $stmt->execute([$user_id]);
        $my_request = $stmt->fetch();

        $stmt = $pdo->prepare("SELECT * FROM completion_letters WHERE student_id = ? ORDER BY letter_id DESC LIMIT 1");
        $stmt->execute([$user_id]);
        $my_letters = $stmt->fetch();

        if (!$my_letters && !empty($my_return['submitted_at'])) {
            $submitted_ts = strtotime($my_return['submitted_at']);
            $days_since   = (int)floor((time() - $submitted_ts) / 86400);
            $reminder_days = $days_since;

            if ($days_since >= 2) {
                $check = $pdo->prepare("
                    SELECT notif_id FROM notifications
                    WHERE recipient_id = ? AND message LIKE 'Reminder:%completion letter%' LIMIT 1
                ");
                $check->execute([$user_id]);

                if (!$check->fetch()) {
                    $msg = "Reminder: You submitted your internship return form on "
                         . date('M j, Y', $submitted_ts)
                         . " but haven't uploaded your completion letter yet. "
                         . "Please upload it so the CS Department can include you in a payment batch.";
                    $ins = $pdo->prepare("INSERT INTO notifications (recipient_id, message, type) VALUES (?, ?, 'warning')");
                    $ins->execute([$user_id, $msg]);

                    $cs_msg = "$full_name ($inst_id) submitted their return form $days_since day"
                            . ($days_since == 1 ? '' : 's')
                            . " ago but has not uploaded a completion letter yet.";
                    notify_role($pdo, 'cs_dept', $cs_msg, 'warning');

                    try {
                        $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_id, target_type, ip_address) VALUES (?, 'REMIND_LETTER', ?, 'internship_return', ?)");
                        $log->execute([$user_id, (int)$my_return['return_id'], $_SERVER['REMOTE_ADDR'] ?? null]);
                    } catch (Exception $e) { /* silent */ }
                }
            }
        }
    }
}

$my_notifications = fetch_notifications($pdo, $user_id, 6);

$status_map = [
    'submitted'          => ['Submitted',          'grey',   '#6B7280'],
    'pending_department' => ['Pending Department', 'blue',   '#2563EB'],
    'pending_college'    => ['Pending College',    'yellow', '#D4A017'],
    'pending_academic_vp'=> ['Pending Academic VP','blue',   '#2563EB'],
    'pending_admin_vp'   => ['Pending Admin VP',   'blue',   '#2563EB'],
    'pending_industrial' => ['Pending Industrial', 'orange', '#EA580C'],
    'pending_finance'    => ['Pending Finance',    'purple', '#7C3AED'],
    'paid'               => ['Paid',               'green',  '#198754'],
    'rejected'           => ['Rejected',           'red',    '#dc3545'],
];
$current_status_key = 'not_submitted';
if ($my_request && isset($status_map[$my_request['status']])) {
    $current_status_key = $my_request['status'];
} elseif ($my_return) {
    $current_status_key = 'submitted';
}
$current_status = $status_map[$current_status_key] ?? ['Not Submitted', 'grey', '#9CA3AF'];

$workflow_stages = [
    'pending_department' => 'Department',
    'pending_college'    => 'College',
    'pending_academic_vp'=> 'Academic VP',
    'pending_admin_vp'   => 'Admin VP',
    'pending_industrial' => 'Industrial',
    'pending_finance'    => 'Finance',
    'paid'               => 'Paid',
];
$workflow_keys   = array_keys($workflow_stages);
$current_index   = array_search($current_status_key, $workflow_keys, true);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard — SIPMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <?php echo notification_css(); ?>
    <style>
        :root { --wcu-navy: #1B3A5C; --wcu-navy-dark: #12283F; --wcu-gold: #D4A017; --wcu-bg: #F7F8FA; --wcu-border: #E5E7EB; }
        body { margin: 0; min-height: 100dvh; background: var(--wcu-bg); font-family: 'Segoe UI', system-ui, sans-serif; }
        .topbar { background: var(--wcu-navy); color: #fff; padding: 12px 0; border-bottom: 3px solid var(--wcu-gold); }
        .topbar-inner { max-width: 1140px; margin: 0 auto; padding: 0 20px; display: flex; align-items: center; gap: 14px; }
        .topbar img { height: 44px; width: 44px; object-fit: contain; background: #fff; border-radius: 4px; padding: 3px; }
        .topbar-title { font-size: 15px; font-weight: 600; }
        .topbar-sub   { font-size: 12px; opacity: 0.85; }
        .topbar-right { margin-left: auto; display: flex; gap: 10px; align-items: center; font-size: 13px; }
        .topbar-right a { color: #fff; text-decoration: none; border: 1px solid rgba(255,255,255,0.4); padding: 6px 14px; border-radius: 6px; }
        .topbar-right a:hover { background: rgba(255,255,255,0.1); }
        .topbar-user {
            display: inline-flex; align-items: center; gap: 8px;
            font-size: 13px; opacity: 0.95; margin-right: 6px;
        }

        .container-main { max-width: 1140px; margin: 30px auto; padding: 0 20px; }

        .welcome {
            background: #fff; border-radius: 12px; padding: 28px 32px;
            box-shadow: 0 8px 30px rgba(27,58,92,0.06); margin-bottom: 24px;
            display: flex; align-items: center; gap: 24px; flex-wrap: wrap;
        }
        .welcome-avatar {
            position: relative; flex-shrink: 0;
        }
        .welcome-avatar .avatar-ring {
            width: 96px; height: 96px; border-radius: 50%;
            background: linear-gradient(135deg, var(--wcu-navy) 0%, var(--wcu-navy-dark) 100%);
            display: flex; align-items: center; justify-content: center;
            overflow: hidden;
            box-shadow: 0 8px 24px rgba(27,58,92,0.2);
            border: 4px solid #fff;
            outline: 3px solid var(--wcu-gold);
            outline-offset: -1px;
        }
        .welcome-avatar .avatar-ring img {
            width: 100%; height: 100%; object-fit: cover;
        }
        .welcome-avatar .avatar-ring span {
            color: #fff; font-weight: 800;
            font-size: 38px; letter-spacing: 1px;
        }
        .welcome-avatar .edit-btn {
            position: absolute; bottom: -2px; right: -2px;
            width: 34px; height: 34px; border-radius: 50%;
            background: var(--wcu-gold); color: #fff; border: 3px solid #fff;
            display: flex; align-items: center; justify-content: center;
            cursor: pointer; font-size: 14px;
            transition: transform 0.15s, background 0.15s;
            box-shadow: 0 4px 12px rgba(212,160,23,0.4);
        }
        .welcome-avatar .edit-btn:hover {
            transform: scale(1.08);
            background: #B8860B;
        }

        .welcome-text { flex: 1; min-width: 240px; }
        .welcome-text h1 { color: var(--wcu-navy); font-size: clamp(20px, 4vw, 24px); font-weight: 700; margin-bottom: 4px; }
        .welcome-text p { color: #6B7280; margin-bottom: 0; font-size: 14px; }
        .role-pill { display: inline-block; background: #EEF3F9; color: var(--wcu-navy); padding: 4px 12px; border-radius: 20px; font-size: 12px; font-weight: 600; margin-top: 10px; }

        /* ===== PHOTO MODAL ===== */
        .photo-modal {
            display: none; position: fixed; inset: 0;
            background: rgba(27,58,92,0.6);
            z-index: 9999;
            align-items: center; justify-content: center;
            padding: 20px;
            backdrop-filter: blur(6px);
            -webkit-backdrop-filter: blur(6px);
        }
        .photo-modal.open { display: flex; }
        .photo-modal-content {
            background: #fff; border-radius: 16px;
            max-width: 460px; width: 100%;
            box-shadow: 0 24px 64px rgba(0,0,0,0.35);
            animation: pmSlide 0.3s cubic-bezier(0.22, 1, 0.36, 1);
        }
        @keyframes pmSlide {
            from { opacity: 0; transform: translateY(24px) scale(0.97); }
            to   { opacity: 1; transform: translateY(0) scale(1); }
        }
        .photo-modal-header {
            padding: 18px 22px; border-bottom: 1px solid #E5E7EB;
            display: flex; align-items: center; gap: 12px;
        }
        .photo-modal-header h5 {
            margin: 0; color: var(--wcu-navy); font-weight: 700;
            font-size: 16px; flex: 1;
        }
        .photo-modal-header .close-x {
            background: none; border: none; font-size: 22px;
            color: #9CA3AF; cursor: pointer; line-height: 1;
            width: 32px; height: 32px; border-radius: 8px;
            display: flex; align-items: center; justify-content: center;
        }
        .photo-modal-header .close-x:hover { background: #F4F5F7; color: #374151; }

        .photo-modal-body { padding: 24px 22px; }
        .photo-preview-box {
            width: 160px; height: 160px;
            margin: 0 auto 20px;
            border-radius: 50%;
            background: #F4F5F7;
            display: flex; align-items: center; justify-content: center;
            overflow: hidden;
            border: 4px dashed #D1D5DB;
            position: relative;
        }
        .photo-preview-box img {
            width: 100%; height: 100%; object-fit: cover;
        }
        .photo-preview-box .hint {
            font-size: 12px; color: #9CA3AF; text-align: center;
            padding: 20px; line-height: 1.5;
        }
        .photo-preview-box .initials-big {
            font-size: 58px; font-weight: 800; color: #9CA3AF;
            letter-spacing: 2px;
        }

        .photo-file-label {
            display: block; text-align: center;
            background: #EEF3F9; color: var(--wcu-navy);
            padding: 12px 18px; border-radius: 10px;
            cursor: pointer; font-weight: 600; font-size: 14px;
            transition: background 0.15s;
            border: 1.5px solid #DCE6F1;
        }
        .photo-file-label:hover { background: #DCE6F1; }
        .photo-file-label input { display: none; }

        .photo-help {
            font-size: 12px; color: #6B7280; text-align: center;
            margin-top: 12px; line-height: 1.5;
        }

        .photo-modal-footer {
            padding: 16px 22px 22px;
            display: flex; gap: 10px; flex-wrap: wrap;
        }
        .btn-photo-primary {
            flex: 1; min-width: 140px;
            background: var(--wcu-navy); color: #fff; border: none;
            padding: 12px 20px; border-radius: 10px;
            font-weight: 600; font-size: 14px;
            display: inline-flex; align-items: center; justify-content: center; gap: 6px;
            cursor: pointer; transition: background 0.15s;
        }
        .btn-photo-primary:hover:not(:disabled) { background: var(--wcu-navy-dark); }
        .btn-photo-primary:disabled { opacity: 0.5; cursor: not-allowed; }
        .btn-photo-outline {
            flex: 1; min-width: 140px;
            background: #fff; color: #4B5563; border: 1.5px solid #E5E7EB;
            padding: 12px 20px; border-radius: 10px;
            font-weight: 600; font-size: 14px;
            display: inline-flex; align-items: center; justify-content: center; gap: 6px;
            cursor: pointer; transition: background 0.15s;
        }
        .btn-photo-outline:hover { background: #F4F5F7; }
        .btn-photo-remove {
            flex: 1; min-width: 140px;
            background: #fff; color: #dc3545; border: 1.5px solid #F5C6CB;
            padding: 12px 20px; border-radius: 10px;
            font-weight: 600; font-size: 14px;
            display: inline-flex; align-items: center; justify-content: center; gap: 6px;
            cursor: pointer; transition: background 0.15s;
            text-decoration: none;
        }
        .btn-photo-remove:hover { background: #FEF2F3; }

        .letter-reminder {
            background: linear-gradient(135deg, #FFF8E1 0%, #FFFCF0 100%);
            border: 1px solid #FFE69C; border-left: 5px solid #D4A017;
            border-radius: 12px; padding: 18px 22px; margin-bottom: 24px;
            display: flex; align-items: center; gap: 16px; flex-wrap: wrap;
            animation: reminderPulse 2.5s ease-in-out infinite;
        }
        @keyframes reminderPulse {
            0%, 100% { box-shadow: 0 0 0 0 rgba(212,160,23,0.15); }
            50%      { box-shadow: 0 0 0 8px rgba(212,160,23,0.05); }
        }
        .letter-reminder .icon { width: 52px; height: 52px; border-radius: 12px; background: #fff; color: #D4A017; display: flex; align-items: center; justify-content: center; font-size: 26px; flex-shrink: 0; box-shadow: 0 4px 12px rgba(212,160,23,0.2); }
        .letter-reminder .content { flex: 1; min-width: 220px; }
        .letter-reminder h6 { color: #7A5A00; font-weight: 700; font-size: 15px; margin-bottom: 4px; }
        .letter-reminder p { color: #7A5A00; font-size: 13px; margin: 0; line-height: 1.5; opacity: 0.9; }
        .letter-reminder .btn-upload-now { background: #D4A017; color: #fff; border: none; padding: 10px 20px; border-radius: 8px; font-weight: 600; font-size: 13px; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; white-space: nowrap; }
        .letter-reminder .btn-upload-now:hover { background: #B8860B; color: #fff; }

        .status-card { background: #fff; border-radius: 12px; padding: 24px 28px; box-shadow: 0 8px 30px rgba(27,58,92,0.06); margin-bottom: 24px; border-left: 5px solid <?php echo $current_status[2]; ?>; }
        .status-card h5 { font-size: 13px; text-transform: uppercase; letter-spacing: 0.5px; color: #6B7280; margin-bottom: 6px; font-weight: 600; }
        .status-big { font-size: 22px; font-weight: 700; color: <?php echo $current_status[2]; ?>; margin-bottom: 20px; }
        .progress-track { display: flex; gap: 4px; margin-top: 16px; }
        .progress-step { flex: 1; height: 8px; background: #E5E7EB; border-radius: 4px; position: relative; }
        .progress-step.done    { background: <?php echo $current_status[2]; ?>; }
        .progress-step.current { background: <?php echo $current_status[2]; ?>; opacity: 0.6; }
        .progress-labels { display: flex; gap: 4px; margin-top: 8px; font-size: 10px; color: #9CA3AF; text-align: center; }
        .progress-labels span { flex: 1; }

        .action-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px; margin-bottom: 24px; }
        .action-card { background: #fff; border-radius: 12px; padding: 20px; box-shadow: 0 6px 20px rgba(27,58,92,0.05); text-decoration: none; color: inherit; transition: transform 0.15s, box-shadow 0.15s; border: 1px solid transparent; }
        .action-card:hover { transform: translateY(-2px); box-shadow: 0 10px 28px rgba(27,58,92,0.1); border-color: var(--wcu-gold); }
        .action-card .icon { width: 40px; height: 40px; background: #EEF3F9; color: var(--wcu-navy); border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 20px; margin-bottom: 12px; }
        .action-card h6 { font-weight: 600; color: var(--wcu-navy); font-size: 15px; margin-bottom: 4px; }
        .action-card p { font-size: 13px; color: #6B7280; margin: 0; }

        .panel { background: #fff; border-radius: 12px; padding: 22px 24px; box-shadow: 0 6px 20px rgba(27,58,92,0.05); margin-bottom: 24px; }
        .panel h5 { color: var(--wcu-navy); font-size: 15px; font-weight: 600; margin-bottom: 14px; padding-bottom: 10px; border-bottom: 1px solid var(--wcu-border); display: flex; align-items: center; gap: 8px; }

        .empty { text-align: center; padding: 24px; color: #9CA3AF; font-size: 13px; }

        @media (max-width: 700px) {
            .container-main { margin: 20px auto; }
            .welcome { padding: 20px 22px; flex-direction: column; text-align: center; }
            .welcome-text { text-align: center; }
            .welcome-avatar .avatar-ring { width: 80px; height: 80px; }
            .welcome-avatar .avatar-ring span { font-size: 32px; }
            .status-card { padding: 20px 20px; }
            .topbar-title { font-size: 13px; }
            .topbar-sub { display: none; }
            .topbar-user span.user-name { display: none; }
            .topbar-right a { padding: 5px 10px; font-size: 12px; }
            .letter-reminder { padding: 16px; }
            .letter-reminder .btn-upload-now { width: 100%; justify-content: center; }
            .photo-modal-body { padding: 20px 18px; }
            .photo-preview-box { width: 130px; height: 130px; }
            .photo-preview-box .initials-big { font-size: 48px; }
        }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University — SIPMS</div>
            <div class="topbar-sub">Student Internship Payment Management System</div>
        </div>
        <div class="topbar-right">
            <span class="topbar-user">
                <?php echo user_avatar($my_photo, $full_name, 28); ?>
                <span class="user-name"><?php echo htmlspecialchars($full_name); ?></span>
            </span>
            <?php if ($role === 'admin'): ?>
                <a href="admin.php"><i class="bi bi-shield-lock"></i> Admin Panel</a>
            <?php elseif ($role === 'cs_dept'): ?>
                <a href="cs_dept.php"><i class="bi bi-people"></i> CS Panel</a>
            <?php elseif ($role === 'college'): ?>
                <a href="college.php"><i class="bi bi-building"></i> College Panel</a>
            <?php elseif ($role === 'academic_vp'): ?>
                <a href="academic_vp.php"><i class="bi bi-mortarboard"></i> Academic VP Panel</a>
            <?php elseif ($role === 'admin_vp'): ?>
                <a href="admin_vp.php"><i class="bi bi-briefcase"></i> Admin VP Panel</a>
            <?php elseif ($role === 'industrial_linkage'): ?>
                <a href="industrial.php"><i class="bi bi-diagram-3"></i> Industrial Linkage Panel</a>
            <?php elseif ($role === 'finance'): ?>
                <a href="finance.php"><i class="bi bi-cash-coin"></i> Finance Panel</a>
            <?php endif; ?>
            <a href="change_password.php"><i class="bi bi-key"></i> Password</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">

    <div class="welcome">
        <div class="welcome-avatar">
            <div class="avatar-ring">
                <?php
                    $has_photo = !empty($my_photo) && file_exists(__DIR__ . '/' . $my_photo);
                    if ($has_photo):
                ?>
                    <img src="<?php echo htmlspecialchars($my_photo); ?>" alt="Profile photo">
                <?php else:
                    $name_parts = preg_split('/\s+/', trim($full_name));
                    $initials = '?';
                    if (count($name_parts) >= 2) {
                        $initials = strtoupper(mb_substr($name_parts[0], 0, 1) . mb_substr($name_parts[1], 0, 1));
                    } elseif (!empty($name_parts[0])) {
                        $initials = strtoupper(mb_substr($name_parts[0], 0, 1));
                    }
                ?>
                    <span><?php echo htmlspecialchars($initials); ?></span>
                <?php endif; ?>
            </div>
            <button class="edit-btn" type="button" onclick="openPhotoModal()" aria-label="Change photo" title="Change photo">
                <i class="bi bi-camera-fill"></i>
            </button>
        </div>

        <div class="welcome-text">
            <h1>Welcome, <?php echo htmlspecialchars($full_name); ?> 👋</h1>
            <p>Signed in as <strong><?php echo htmlspecialchars($role_label); ?></strong> &middot; ID: <?php echo htmlspecialchars($inst_id); ?></p>
            <span class="role-pill"><?php echo htmlspecialchars($role_label); ?></span>
        </div>
    </div>

    <?php if ($role === 'student'): ?>

        <?php $show_letter_banner = ($my_return && !$my_letters); ?>
        <?php if ($show_letter_banner): ?>
            <div class="letter-reminder">
                <div class="icon"><i class="bi bi-cloud-arrow-up"></i></div>
                <div class="content">
                    <h6><i class="bi bi-exclamation-triangle-fill"></i> Completion letter missing</h6>
                    <p>
                        Your return form was submitted
                        <?php if ($reminder_days > 0): ?>
                            <strong><?php echo (int)$reminder_days; ?> day<?php echo $reminder_days == 1 ? '' : 's'; ?></strong> ago
                        <?php else: ?>
                            today
                        <?php endif; ?>
                        — but we don't have your completion letter yet.
                        Upload it to be included in a payment batch.
                    </p>
                </div>
                <a href="upload_letter.php" class="btn-upload-now">
                    <i class="bi bi-upload"></i> Upload Now
                </a>
            </div>
        <?php endif; ?>

        <div class="status-card">
            <h5>Your Internship Payment Status</h5>
            <div class="status-big"><?php echo htmlspecialchars($current_status[0]); ?></div>

            <?php if ($current_status_key === 'not_submitted'): ?>
                <p style="color:#6B7280; font-size:14px; margin:0;">
                    You haven't submitted your internship return form yet. Click the button below to start.
                </p>
            <?php else: ?>
                <div class="progress-track">
                    <?php foreach ($workflow_keys as $i => $k): ?>
                        <?php
                            $cls = '';
                            if ($current_index !== false) {
                                if ($i < $current_index) $cls = 'done';
                                elseif ($i === $current_index) $cls = 'current';
                            }
                        ?>
                        <div class="progress-step <?php echo $cls; ?>"></div>
                    <?php endforeach; ?>
                </div>
                <div class="progress-labels">
                    <?php foreach ($workflow_stages as $label): ?>
                        <span><?php echo htmlspecialchars($label); ?></span>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="action-grid">
            <?php $is_rejected = ($my_request && $my_request['status'] === 'rejected'); ?>

            <a class="action-card" href="submit_return.php">
                <div class="icon"><i class="bi bi-file-earmark-text"></i></div>
                <h6>Submit Return Form</h6>
                <p>
                    <?php
                        if (!$my_return) {
                            echo 'Fill in your internship details';
                        } elseif ($is_rejected) {
                            echo 'Update your details (rejected)';
                        } else {
                            echo 'Already submitted ✓';
                        }
                    ?>
                </p>
            </a>

            <a class="action-card" href="<?php echo $my_return ? 'upload_letter.php' : '#'; ?>">
                <div class="icon"><i class="bi bi-cloud-upload"></i></div>
                <h6>Upload Completion Letter</h6>
                <p>
                    <?php
                        if (!$my_return) {
                            echo 'Submit return form first';
                        } elseif ($is_rejected && $my_letters) {
                            echo 'Re-upload letter (rejected)';
                        } elseif ($my_letters) {
                            echo 'Uploaded ✓';
                        } else {
                            echo '⚠ Upload your letter';
                        }
                    ?>
                </p>
            </a>

            <a class="action-card" href="track_status.php">
                <div class="icon"><i class="bi bi-graph-up"></i></div>
                <h6>Track Payment Status</h6>
                <p>See where your payment is</p>
            </a>

            <a class="action-card" href="my_history.php">
                <div class="icon"><i class="bi bi-clock-history"></i></div>
                <h6>My Payment History</h6>
                <p>See all your past requests</p>
            </a>
        </div>

    <?php elseif ($role === 'admin'): ?>
        <div class="action-grid">
            <a class="action-card" href="admin.php">
                <div class="icon"><i class="bi bi-shield-lock"></i></div>
                <h6>Admin Panel</h6>
                <p>Manage users and approvals</p>
            </a>
        </div>
    <?php elseif ($role === 'cs_dept'): ?>
        <div class="action-grid">
            <a class="action-card" href="cs_dept.php">
                <div class="icon"><i class="bi bi-people"></i></div>
                <h6>CS Department Panel</h6>
                <p>Manage submissions and batches</p>
            </a>
        </div>
    <?php elseif ($role === 'college'): ?>
        <div class="action-grid">
            <a class="action-card" href="college.php">
                <div class="icon"><i class="bi bi-building"></i></div>
                <h6>College Office Panel</h6>
                <p>Review and approve batches</p>
            </a>
        </div>
    <?php elseif ($role === 'academic_vp'): ?>
        <div class="action-grid">
            <a class="action-card" href="academic_vp.php">
                <div class="icon"><i class="bi bi-mortarboard"></i></div>
                <h6>Academic VP Panel</h6>
                <p>Endorse payment batches</p>
            </a>
        </div>
    <?php elseif ($role === 'admin_vp'): ?>
        <div class="action-grid">
            <a class="action-card" href="admin_vp.php">
                <div class="icon"><i class="bi bi-briefcase"></i></div>
                <h6>Administrative VP Panel</h6>
                <p>Authorize payment batches</p>
            </a>
        </div>
    <?php elseif ($role === 'industrial_linkage'): ?>
        <div class="action-grid">
            <a class="action-card" href="industrial.php">
                <div class="icon"><i class="bi bi-diagram-3"></i></div>
                <h6>Industrial Linkage Panel</h6>
                <p>Verify organizations and batches</p>
            </a>
        </div>
    <?php elseif ($role === 'finance'): ?>
        <div class="action-grid">
            <a class="action-card" href="finance.php">
                <div class="icon"><i class="bi bi-cash-coin"></i></div>
                <h6>Finance Office Panel</h6>
                <p>Process TeleBirr payments</p>
            </a>
        </div>
    <?php else: ?>
        <div class="panel">
            <h5>Your dashboard</h5>
            <div class="empty">Your role-specific dashboard will be built soon.</div>
        </div>
    <?php endif; ?>

    <div class="panel">
        <h5>
            <i class="bi bi-bell-fill"></i> Recent Notifications
            <?php if (count($my_notifications) > 0): ?>
                <span class="notif-count-badge"><?php echo count($my_notifications); ?></span>
            <?php endif; ?>
        </h5>

        <?php echo render_notification_feed($my_notifications); ?>
    </div>

</main>

<!-- ============ PHOTO MODAL ============ -->
<div class="photo-modal" id="photoModal" onclick="if (event.target === this) closePhotoModal();">
    <div class="photo-modal-content" role="dialog" aria-modal="true">

        <div class="photo-modal-header">
            <i class="bi bi-camera-fill" style="color: var(--wcu-gold); font-size: 20px;"></i>
            <h5>Profile Photo</h5>
            <button class="close-x" type="button" onclick="closePhotoModal()" aria-label="Close">&times;</button>
        </div>

        <div class="photo-modal-body">

            <div class="photo-preview-box" id="photoPreviewBox">
                <?php if ($has_photo): ?>
                    <img src="<?php echo htmlspecialchars($my_photo); ?>" id="photoPreview" alt="Preview">
                <?php else: ?>
                    <span class="initials-big" id="photoInitials"><?php echo htmlspecialchars($initials); ?></span>
                    <img id="photoPreview" alt="Preview" style="display:none;">
                <?php endif; ?>
            </div>

            <form method="POST" action="upload_photo.php" enctype="multipart/form-data" id="photoForm">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="upload">

                <label class="photo-file-label" for="photoInput">
                    <i class="bi bi-image"></i> Choose Photo
                    <input type="file" name="photo" id="photoInput" accept="image/jpeg,image/jpg,image/png">
                </label>

                <div class="photo-help">
                    JPG, JPEG, or PNG &middot; Max 4 MB
                </div>

                <div class="photo-modal-footer" style="padding: 18px 0 0;">
                    <button type="submit" class="btn-photo-primary" id="photoUploadBtn" disabled>
                        <i class="bi bi-cloud-upload-fill"></i> Upload
                    </button>
                    <button type="button" class="btn-photo-outline" onclick="closePhotoModal()">
                        Cancel
                    </button>
                </div>
            </form>

            <?php if ($has_photo): ?>
                <form method="POST" action="upload_photo.php" style="margin-top:10px;" onsubmit="return confirm('Remove your current profile photo?');">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="action" value="remove">
                    <button type="submit" class="btn-photo-remove" style="width:100%;">
                        <i class="bi bi-trash3"></i> Remove Photo
                    </button>
                </form>
            <?php endif; ?>

        </div>
    </div>
</div>

<script>
function openPhotoModal() {
    document.getElementById('photoModal').classList.add('open');
}
function closePhotoModal() {
    document.getElementById('photoModal').classList.remove('open');
}
document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') closePhotoModal();
});

// Live preview + validation
(function() {
    const input = document.getElementById('photoInput');
    const preview = document.getElementById('photoPreview');
    const initials = document.getElementById('photoInitials');
    const btn = document.getElementById('photoUploadBtn');
    const MAX_MB = 4;
    const ALLOWED = ['image/jpeg', 'image/jpg', 'image/png'];

    if (!input) return;

    input.addEventListener('change', function () {
        if (!input.files || input.files.length === 0) {
            btn.disabled = true;
            return;
        }
        const file = input.files[0];

        if (!ALLOWED.includes(file.type)) {
            alert('Only JPG, JPEG, or PNG files are allowed.');
            input.value = '';
            btn.disabled = true;
            return;
        }

        if (file.size > MAX_MB * 1024 * 1024) {
            const mb = (file.size / 1024 / 1024).toFixed(2);
            alert('Your photo is ' + mb + ' MB — the maximum is ' + MAX_MB + ' MB.');
            input.value = '';
            btn.disabled = true;
            return;
        }

        // Preview
        const reader = new FileReader();
        reader.onload = function (e) {
            preview.src = e.target.result;
            preview.style.display = 'block';
            if (initials) initials.style.display = 'none';
        };
        reader.readAsDataURL(file);
        btn.disabled = false;
    });
})();
</script>

<?php echo help_widget($pdo); ?>
</body>
</html>