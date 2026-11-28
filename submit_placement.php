<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if ($_SESSION['role'] !== 'student') {
    header('Location: dashboard.php');
    exit;
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

$user_id   = (int)$_SESSION['user_id'];
$full_name = $_SESSION['full_name'];
$inst_id   = $_SESSION['institution_id'];

$message = '';
$message_type = '';

// Fetch existing placement if any
$stmt = $pdo->prepare("SELECT * FROM placement_requests WHERE student_id = ? ORDER BY placement_id DESC LIMIT 1");
$stmt->execute([$user_id]);
$placement = $stmt->fetch();

$is_approved = ($placement && $placement['status'] === 'approved');
$is_rejected = ($placement && $placement['status'] === 'rejected');
$is_pending = ($placement && $placement['status'] === 'pending');

$org_name = $placement['org_name'] ?? '';
$org_address = $placement['org_address'] ?? '';
$supervisor_name = $placement['supervisor_name'] ?? '';
$supervisor_email = $placement['supervisor_email'] ?? '';
$tasks_performed = $placement['tasks_performed'] ?? '';

$task_options = [
    'Web Development', 'Software Development', 'Networking & IT Support',
    'Database Administration', 'Cybersecurity', 'Data Science / Analytics',
    'System Analysis & Design', 'Other'
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$is_approved) {
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        $message = 'Security check failed. Please try again.';
        $message_type = 'error';
    } else {
        $org_name        = trim($_POST['org_name'] ?? '');
        $org_address     = trim($_POST['org_address'] ?? '');
        $supervisor_name = trim($_POST['supervisor_name'] ?? '');
        $supervisor_email= trim($_POST['supervisor_email'] ?? '');
        $tasks_performed = trim($_POST['tasks_performed'] ?? '');

        if ($org_name === '' || $supervisor_name === '' || $tasks_performed === '') {
            $message = 'Please fill in all required fields, including the tasks you will perform.';
            $message_type = 'error';
        } else {
            try {
                if ($placement && ($is_rejected || $is_pending)) {
                    // Update existing request
                    $upd = $pdo->prepare("
                        UPDATE placement_requests 
                        SET org_name = ?, org_address = ?, supervisor_name = ?, supervisor_email = ?, tasks_performed = ?, status = 'pending', rejection_reason = NULL
                        WHERE placement_id = ?
                    ");
                    $upd->execute([$org_name, $org_address, $supervisor_name, $supervisor_email, $tasks_performed, $placement['placement_id']]);
                    $msg = 'Placement details updated and submitted for review.';
                } else {
                    // Create new placement
                    $ins = $pdo->prepare("
                        INSERT INTO placement_requests (student_id, org_name, org_address, supervisor_name, supervisor_email, tasks_performed, status)
                        VALUES (?, ?, ?, ?, ?, ?, 'pending')
                    ");
                    $ins->execute([$user_id, $org_name, $org_address, $supervisor_name, $supervisor_email, $tasks_performed]);
                    $msg = 'Placement application submitted successfully.';
                }

                // FIX DUPLICATION: Delete old placement notifications for this student
                $del_old = $pdo->prepare("DELETE FROM notifications WHERE recipient_id IN (SELECT user_id FROM users WHERE role = 'cs_dept') AND message LIKE ?");
                $del_old->execute(["%$full_name ($inst_id)%pre-internship placement request%"]);

                // Notify CS Dept
                notify_role($pdo, 'cs_dept', "$full_name ($inst_id) submitted a pre-internship placement request for $org_name. Tasks: $tasks_performed.");

                // Log action
                $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_type, ip_address) VALUES (?, 'SUBMIT_PLACEMENT', 'placement', ?)");
                $log->execute([$user_id, $_SERVER['REMOTE_ADDR'] ?? null]);

                flash_set('success', 'Success', $msg);
                header('Location: submit_placement.php');
                exit;

            } catch (Exception $e) {
                $message = 'Something went wrong. Please try again.';
                $message_type = 'error';
            }
        }
    }
}

// Refresh data
$stmt->execute([$user_id]);
$placement = $stmt->fetch();
$is_approved = ($placement && $placement['status'] === 'approved');
$is_rejected = ($placement && $placement['status'] === 'rejected');
$is_pending = ($placement && $placement['status'] === 'pending');

// Determine if we should show the form
$show_form = false;
$edit_mode = isset($_GET['edit']);

if (!$placement || $is_rejected) {
    $show_form = true;
} elseif ($is_pending && $edit_mode) {
    $show_form = true;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pre-Internship Placement — SIPMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <?php echo notification_css(); ?>
    <style>
        :root { --wcu-navy: #1B3A5C; --wcu-navy-dark: #12283F; --wcu-gold: #D4A017; --wcu-bg: #F7F8FA; --wcu-border: #E5E7EB; }
        body { margin: 0; min-height: 100dvh; background: var(--wcu-bg); font-family: 'Segoe UI', system-ui, sans-serif; }
        .topbar { background: var(--wcu-navy); color: #fff; padding: 12px 0; border-bottom: 3px solid var(--wcu-gold); }
        .topbar-inner { max-width: 900px; margin: 0 auto; padding: 0 20px; display: flex; align-items: center; gap: 14px; }
        .topbar img { height: 44px; width: 44px; object-fit: contain; background: #fff; border-radius: 4px; padding: 3px; }
        .topbar-title { font-size: 15px; font-weight: 600; }
        .topbar-sub { font-size: 12px; opacity: 0.85; }
        .topbar-right { margin-left: auto; display: flex; gap: 10px; align-items: center; font-size: 13px; }
        .topbar-right a { color: #fff; text-decoration: none; border: 1px solid rgba(255,255,255,0.4); padding: 6px 14px; border-radius: 6px; }
        .topbar-right a:hover { background: rgba(255,255,255,0.1); }

        .container-main { max-width: 900px; margin: 30px auto; padding: 0 20px; }
        .page-title { color: var(--wcu-navy); font-weight: 700; font-size: 22px; margin-bottom: 4px; }
        .page-sub { color: #6B7280; font-size: 14px; margin-bottom: 24px; }

        .form-card { background: #fff; border-radius: 12px; padding: 32px; box-shadow: 0 8px 30px rgba(27,58,92,0.06); }
        .section-h { color: var(--wcu-navy); font-weight: 700; font-size: 15px; margin-bottom: 16px; padding-bottom: 12px; border-bottom: 1px solid var(--wcu-border); display: flex; align-items: center; gap: 8px; }
        .form-label { font-size: 13px; font-weight: 600; color: #2B3A4A; margin-bottom: 6px; }
        .form-label .req { color: #dc3545; }
        .form-control, .form-select { font-size: 15px; padding: 11px 14px; border: 1.5px solid var(--wcu-border); border-radius: 8px; }
        .form-control:focus, .form-select:focus { border-color: var(--wcu-navy); box-shadow: 0 0 0 4px rgba(27,58,92,0.08); }

        .status-box { border-radius: 12px; padding: 24px; margin-bottom: 24px; text-align: center; }
        .status-box.pending { background: #FFF8E1; border: 1px solid #FFE69C; border-left: 5px solid #D4A017; }
        .status-box.approved { background: #F0FBF4; border: 1px solid #B7E4C7; border-left: 5px solid #198754; }
        .status-box.rejected { background: #FEF2F3; border: 1px solid #F5C6CB; border-left: 5px solid #dc3545; }
        .status-box h3 { font-weight: 800; font-size: 20px; margin-bottom: 8px; }
        .status-box p { font-size: 14px; margin: 0; }

        .btn-submit { background: var(--wcu-navy); color: #fff; border: none; padding: 14px 28px; border-radius: 10px; font-weight: 600; font-size: 15px; min-height: 52px; width: 100%; }
        .btn-submit:hover { background: var(--wcu-navy-dark); color: #fff; }
        .btn-back { background: #fff; color: var(--wcu-navy); border: 1.5px solid var(--wcu-border); padding: 14px 22px; border-radius: 10px; font-weight: 600; text-decoration: none; display: block; text-align: center; margin-top: 12px; }
        .btn-warning { background: #FFF4DB; color: #8A6300; border: 1.5px solid #FFE69C; padding: 12px 22px; border-radius: 10px; font-weight: 600; text-decoration: none; display: block; text-align: center; margin-top: 12px; }
        .btn-warning:hover { background: #FFE69C; color: #7A5A00; }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University — SIPMS</div>
            <div class="topbar-sub">Pre-Internship Placement</div>
        </div>
        <div class="topbar-right">
            <a href="dashboard.php"><i class="bi bi-arrow-left"></i> Dashboard</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">
    <div class="page-title">Pre-Internship Placement</div>
    <div class="page-sub">Declare your internship organization and expected tasks.</div>

    <?php echo flash_render(); ?>

    <?php if ($message): ?>
        <div class="alert <?php echo $message_type === 'success' ? 'alert-success' : 'alert-danger'; ?>" style="font-size:14px;">
            <?php echo htmlspecialchars($message); ?>
        </div>
    <?php endif; ?>

    <?php if ($is_approved): ?>
        <div class="status-box approved">
            <i class="bi bi-check-circle-fill" style="font-size: 40px; color: #198754; margin-bottom: 12px;"></i>
            <h3 style="color: #0F5132;">Placement Approved</h3>
            <p style="color: #0F5132;">Your placement at <strong><?php echo htmlspecialchars($placement['org_name']); ?></strong> has been approved by the CS Dept.<br>Good luck with your internship!</p>
        </div>
        <a href="dashboard.php" class="btn-back">Back to Dashboard</a>

    <?php elseif ($is_pending && !$edit_mode): ?>
        <div class="status-box pending">
            <i class="bi bi-hourglass-split" style="font-size: 40px; color: #D4A017; margin-bottom: 12px;"></i>
            <h3 style="color: #8A6300;">Pending Approval</h3>
            <p style="color: #8A6300; margin-bottom: 16px;">Your placement application is currently being reviewed by the CS Department.</p>
            <a href="submit_placement.php?edit=1" class="btn-warning" style="display:inline-block; width:auto;"><i class="bi bi-pencil-square"></i> Edit My Details</a>
        </div>
        <a href="dashboard.php" class="btn-back">Back to Dashboard</a>

    <?php else: ?>

        <?php if ($is_rejected): ?>
            <div class="status-box rejected">
                <i class="bi bi-x-circle-fill" style="font-size: 40px; color: #dc3545; margin-bottom: 12px;"></i>
                <h3 style="color: #842029;">Placement Rejected</h3>
                <p style="color: #842029;"><strong>Reason:</strong> <?php echo htmlspecialchars($placement['rejection_reason']); ?></p>
                <p style="color: #842029; margin-top: 8px;">Please correct the details and resubmit below.</p>
            </div>
        <?php elseif ($is_pending && $edit_mode): ?>
            <div class="status-box pending" style="padding: 16px;">
                <p style="color: #8A6300; margin:0;"><i class="bi bi-info-circle-fill"></i> You are editing a pending request. Saving will resubmit it for review.</p>
            </div>
        <?php endif; ?>

        <div class="form-card">
            <form method="POST" action="submit_placement.php">
                <?php echo csrf_field(); ?>

                <div class="section-h"><i class="bi bi-building"></i> Organization Details</div>
                <div class="row g-3 mb-4">
                    <div class="col-md-6">
                        <label class="form-label">Organization Name <span class="req">*</span></label>
                        <input type="text" name="org_name" class="form-control" required value="<?php echo htmlspecialchars($org_name); ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Organization Address</label>
                        <input type="text" name="org_address" class="form-control" value="<?php echo htmlspecialchars($org_address); ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Supervisor Name <span class="req">*</span></label>
                        <input type="text" name="supervisor_name" class="form-control" required value="<?php echo htmlspecialchars($supervisor_name); ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Supervisor Email (Optional)</label>
                        <input type="email" name="supervisor_email" class="form-control" value="<?php echo htmlspecialchars($supervisor_email); ?>">
                    </div>
                    <div class="col-md-12">
                        <label class="form-label">Expected Tasks to Perform <span class="req">*</span></label>
                        <select name="tasks_performed" class="form-select" required>
                            <option value="">— Select what you will do —</option>
                            <?php foreach ($task_options as $task): ?>
                                <option value="<?php echo htmlspecialchars($task); ?>" <?php echo $tasks_performed === $task ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($task); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <button type="submit" class="btn-submit mt-2">
                    <i class="bi bi-send"></i> <?php echo ($is_pending && $edit_mode) ? 'Update Placement' : (($is_rejected) ? 'Resubmit Placement' : 'Submit Placement for Approval'); ?>
                </button>
                <a href="<?php echo $is_pending ? 'submit_placement.php' : 'dashboard.php'; ?>" class="btn-back">Cancel</a>
            </form>
        </div>

    <?php endif; ?>
</main>

</body>
</html>