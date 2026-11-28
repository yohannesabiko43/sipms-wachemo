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
$message = '';
$message_type = '';

// --- HANDLE EDIT MODE ---
$edit_id = (int)($_GET['edit'] ?? 0);
$edit_placement = null;

if ($edit_id > 0) {
    $stmt = $pdo->prepare("SELECT * FROM placement_requests WHERE placement_id = ? AND status = 'pending' LIMIT 1");
    $stmt->execute([$edit_id]);
    $edit_placement = $stmt->fetch();
}

// --- HANDLE ACTIONS ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        flash_set('error', 'Security check failed.', 'Please try again.');
        header('Location: manage_placements.php');
        exit;
    } else {
        $action = $_POST['action'];
        
        // NEW: BULK APPROVE LOGIC
        if ($action === 'bulk_approve') {
            $placement_ids = $_POST['placement_ids'] ?? [];
            if (empty($placement_ids)) {
                flash_set('error', 'Error', 'No students selected for bulk approval.');
                header('Location: manage_placements.php');
                exit;
            }

            try {
                $pdo->beginTransaction();
                $success_count = 0;
                
                // Create placeholders for the IN clause (?,?,?)
                $placeholders = implode(',', array_fill(0, count($placement_ids), '?'));
                
                // 1. Update all selected placements to 'approved'
                $upd = $pdo->prepare("UPDATE placement_requests SET status = 'approved', rejection_reason = NULL WHERE placement_id IN ($placeholders)");
                $upd->execute($placement_ids);
                $success_count = $upd->rowCount();

                // 2. Get student details for notifications and logs
                $in_stmt = $pdo->prepare("SELECT p.placement_id, u.user_id, u.full_name, p.org_name FROM placement_requests p JOIN users u ON u.user_id = p.student_id WHERE p.placement_id IN ($placeholders)");
                $in_stmt->execute($placement_ids);
                $approved_students = $in_stmt->fetchAll();

                // 3. Notify students and log
                $notif = $pdo->prepare("INSERT INTO notifications (recipient_id, message, type) VALUES (?, ?, 'success')");
                $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_id, target_type, ip_address) VALUES (?, 'BULK_APPROVE_PLACEMENT', ?, 'placement', ?)");
                
                foreach ($approved_students as $s) {
                    $msg = "Your pre-internship placement at '{$s['org_name']}' has been APPROVED by the CS Department. Good luck!";
                    $notif->execute([$s['user_id'], $msg]);
                    $log->execute([$user_id, $s['placement_id'], $_SERVER['REMOTE_ADDR'] ?? null]);
                }

                $pdo->commit();
                flash_set('success', 'Bulk Approved', "Successfully approved {$success_count} placements.");

            } catch (Exception $e) {
                $pdo->rollBack();
                flash_set('error', 'Error', 'Failed to bulk approve. Please try again.');
            }
            header('Location: manage_placements.php');
            exit;
        }

        // 1. UPDATE DETAILS
        if ($action === 'update_details') {
            $pid = (int)$_POST['placement_id'];
            $org_name = trim($_POST['org_name'] ?? '');
            $org_address = trim($_POST['org_address'] ?? '');
            $supervisor_name = trim($_POST['supervisor_name'] ?? '');
            $supervisor_email = trim($_POST['supervisor_email'] ?? '');
            $tasks = trim($_POST['tasks_performed'] ?? '');
            $start_date = trim($_POST['start_date'] ?? '');
            $end_date   = trim($_POST['end_date'] ?? '');
            $start_date = ($start_date !== '') ? $start_date : null;
            $end_date   = ($end_date !== '') ? $end_date : null;

            try {
                $upd = $pdo->prepare("UPDATE placement_requests SET org_name=?, org_address=?, supervisor_name=?, supervisor_email=?, tasks_performed=?, start_date=?, end_date=? WHERE placement_id=?");
                $upd->execute([$org_name, $org_address, $supervisor_name, $supervisor_email, $tasks, $start_date, $end_date, $pid]);
                
                $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_id, target_type, ip_address) VALUES (?, 'CS_EDIT_PLACEMENT', ?, 'placement', ?)");
                $log->execute([$user_id, $pid, $_SERVER['REMOTE_ADDR'] ?? null]);
                
                flash_set('success', 'Updated', 'Placement details updated successfully.');
            } catch (Exception $e) {
                flash_set('error', 'Error', 'Failed to update details.');
            }
            header('Location: manage_placements.php');
            exit;
        }
        
        // 2. APPROVE / REJECT (Single)
        if (in_array($action, ['approve', 'reject'])) {
            $pid = (int)$_POST['placement_id'];
            $reason = trim($_POST['reason'] ?? '');

            try {
                $pdo->beginTransaction();

                $info = $pdo->prepare("SELECT p.*, u.full_name, u.institution_id FROM placement_requests p JOIN users u ON u.user_id = p.student_id WHERE p.placement_id = ?");
                $info->execute([$pid]);
                $req = $info->fetch();

                if ($req) {
                    $new_status = ($action === 'approve') ? 'approved' : 'rejected';
                    $upd = $pdo->prepare("UPDATE placement_requests SET status = ?, rejection_reason = ? WHERE placement_id = ?");
                    $upd->execute([$new_status, ($action === 'reject' ? $reason : null), $pid]);

                    if ($action === 'approve') {
                        $msg = "Your pre-internship placement at '{$req['org_name']}' has been APPROVED by the CS Department. Good luck!";
                        $notif_type = 'success';
                    } else {
                        $msg = "Your pre-internship placement at '{$req['org_name']}' was REJECTED. Reason: $reason";
                        $notif_type = 'warning';
                    }
                    $notif = $pdo->prepare("INSERT INTO notifications (recipient_id, message, type) VALUES (?, ?, ?)");
                    $notif->execute([$req['student_id'], $msg, $notif_type]);

                    $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_id, target_type, ip_address) VALUES (?, ?, ?, 'placement', ?)");
                    $log->execute([$user_id, strtoupper($action) . '_PLACEMENT', $pid, $_SERVER['REMOTE_ADDR'] ?? null]);

                    $pdo->commit();
                    flash_set('success', 'Processed', 'Placement ' . $new_status . ' successfully.');
                }
            } catch (Exception $e) {
                $pdo->rollBack();
                flash_set('error', 'Error', 'Failed to process request.');
            }
            header('Location: manage_placements.php');
            exit;
        }
    }
}

// Fetch pending placements
$pending = $pdo->query("
    SELECT p.*, u.full_name, u.institution_id 
    FROM placement_requests p 
    JOIN users u ON u.user_id = p.student_id 
    WHERE p.status = 'pending' 
    ORDER BY p.created_at ASC
")->fetchAll();

// Fetch processed placements
$processed = $pdo->query("
    SELECT p.*, u.full_name, u.institution_id 
    FROM placement_requests p 
    JOIN users u ON u.user_id = p.student_id 
    WHERE p.status IN ('approved', 'rejected') 
    ORDER BY p.created_at DESC LIMIT 50
")->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Placements — SIPMS</title>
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

        .panel { background: #fff; border-radius: 10px; padding: 24px; box-shadow: 0 6px 20px rgba(27,58,92,0.05); margin-bottom: 24px; }
        .panel h5 { color: var(--wcu-navy); font-weight: 600; font-size: 16px; margin-bottom: 16px; padding-bottom: 10px; border-bottom: 1px solid var(--wcu-border); display: flex; align-items: center; gap: 10px; }
        .panel h5 .count { background: #EEF3F9; color: var(--wcu-navy); padding: 2px 10px; border-radius: 12px; font-size: 12px; font-weight: 600; }
        
        .placement-card { border: 1px solid var(--wcu-border); border-radius: 10px; padding: 20px; margin-bottom: 16px; background: #FCFCFD; border-left: 4px solid #D4A017; }
        .placement-card h6 { color: var(--wcu-navy); font-weight: 700; font-size: 16px; margin-bottom: 4px; }
        .placement-meta { font-size: 13px; color: #4B5563; margin-bottom: 8px; }
        .placement-meta strong { color: #2B3A4A; }
        
        .action-box { background: #F8FAFC; border: 1px solid var(--wcu-border); border-radius: 8px; padding: 16px; margin-top: 16px; }
        
        .btn-approve { background: #198754; color: #fff; border: none; padding: 8px 16px; border-radius: 6px; font-weight: 600; font-size: 13px; }
        .btn-approve:hover { background: #146c43; color: #fff; }
        .btn-reject { background: #dc3545; color: #fff; border: none; padding: 8px 16px; border-radius: 6px; font-weight: 600; font-size: 13px; }
        .btn-reject:hover { background: #b02a37; color: #fff; }
        .btn-edit-details { background: #F59E0B; color: #fff; border: none; padding: 8px 16px; border-radius: 6px; font-weight: 600; font-size: 13px; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; }
        .btn-edit-details:hover { background: #D97706; color: #fff; }
        
        .badge-soft { font-size: 11px; padding: 4px 10px; border-radius: 20px; font-weight: 600; display: inline-block; }
        .badge-ok { background: #D4F4E0; color: #0F5132; }
        .badge-bad { background: #F8D7DA; color: #842029; }

        /* Edit Form styles */
        .edit-form-panel { background: #FFFCF0; border-left: 5px solid #F59E0B; }
        .form-label { font-size: 13px; font-weight: 600; color: #2B3A4A; margin-bottom: 6px; }
        .form-control, .form-select { font-size: 14px; padding: 10px 14px; border: 1.5px solid var(--wcu-border); border-radius: 8px; }
        .form-control:focus, .form-select:focus { border-color: #F59E0B; box-shadow: 0 0 0 4px rgba(245,158,11,0.1); }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University — SIPMS</div>
            <div class="topbar-sub">Manage Pre-Internship Placements</div>
        </div>
        <div class="topbar-right">
            <a href="cs_dept.php"><i class="bi bi-arrow-left"></i> Back to CS Panel</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">
    <div class="page-title">Pre-Internship Placements</div>
    <div class="page-sub">Review where students plan to go and what tasks they will perform.</div>

    <?php echo flash_render(); ?>

    <!-- EDIT MODE FORM -->
    <?php if ($edit_placement): ?>
        <div class="panel edit-form-panel">
            <h5 style="color: #D97706; border-color: #FDE68A;">
                <i class="bi bi-pencil-square"></i> Editing Placement for <?php echo htmlspecialchars($edit_placement['org_name']); ?>
            </h5>
            <form method="POST" action="manage_placements.php">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="update_details">
                <input type="hidden" name="placement_id" value="<?php echo (int)$edit_placement['placement_id']; ?>">
                
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label">Organization Name</label>
                        <input type="text" name="org_name" class="form-control" required value="<?php echo htmlspecialchars($edit_placement['org_name']); ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Organization Address</label>
                        <input type="text" name="org_address" class="form-control" value="<?php echo htmlspecialchars($edit_placement['org_address']); ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Supervisor Name</label>
                        <input type="text" name="supervisor_name" class="form-control" required value="<?php echo htmlspecialchars($edit_placement['supervisor_name']); ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Supervisor Email</label>
                        <input type="email" name="supervisor_email" class="form-control" value="<?php echo htmlspecialchars($edit_placement['supervisor_email']); ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Expected Start Date</label>
                        <input type="date" name="start_date" class="form-control" value="<?php echo htmlspecialchars($edit_placement['start_date'] ?? ''); ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Expected End Date</label>
                        <input type="date" name="end_date" class="form-control" value="<?php echo htmlspecialchars($edit_placement['end_date'] ?? ''); ?>">
                    </div>
                    <div class="col-md-12">
                        <label class="form-label">Tasks to Perform</label>
                        <select name="tasks_performed" class="form-select" required>
                            <?php 
                                $tasks = ['Web Development', 'Software Development', 'Networking & IT Support', 'Database Administration', 'Cybersecurity', 'Data Science / Analytics', 'System Analysis & Design', 'Other'];
                                foreach($tasks as $t) {
                                    $sel = ($edit_placement['tasks_performed'] == $t) ? 'selected' : '';
                                    echo "<option value='$t' $sel>$t</option>";
                                }
                            ?>
                        </select>
                    </div>
                </div>
                
                <div style="margin-top: 20px; display: flex; gap: 10px;">
                    <button type="submit" class="btn-edit-details" style="background: #D97706;"><i class="bi bi-save"></i> Save Changes</button>
                    <a href="manage_placements.php" class="btn btn-sm btn-outline-secondary" style="padding: 8px 16px; border-radius: 6px;">Cancel</a>
                </div>
            </form>
        </div>
    <?php endif; ?>

    <!-- PENDING LIST -->
    <div class="panel">
        <h5><i class="bi bi-hourglass-split"></i> Pending Requests <span class="count"><?php echo count($pending); ?></span></h5>
        
        <?php if (empty($pending)): ?>
            <div class="text-center text-muted py-4">No pending placement requests right now.</div>
        <?php else: ?>
            
            <!-- BULK APPROVE FORM STARTS HERE -->
            <form method="POST" action="manage_placements.php" id="bulkApproveForm">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="bulk_approve">
                
                <div class="d-flex justify-content-between align-items-center mb-3 p-3" style="background: #F8FAFC; border: 1px solid #E5E7EB; border-radius: 8px;">
                    <div style="font-size: 14px; font-weight: 600; color: #1B3A5C;">
                        <input type="checkbox" id="selectAllPlacements" style="width: 18px; height: 18px; vertical-align: middle; margin-right: 8px; cursor: pointer;">
                        <label for="selectAllPlacements" style="cursor: pointer;">Select All Pending</label>
                    </div>
                    <button type="submit" class="btn-approve" onclick="return confirm('Are you sure you want to approve all selected students?');">
                        <i class="bi bi-check-all"></i> Approve Selected
                    </button>
                </div>
            <!-- BULK APPROVE FORM HEADER ENDS -->

            <?php foreach ($pending as $p): ?>
                <!-- Hide the card if it is currently being edited above -->
                <?php if ($edit_placement && $edit_placement['placement_id'] == $p['placement_id']) continue; ?>
                
                <div class="placement-card">
                    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
                        <div style="display: flex; gap: 12px; align-items: flex-start;">
                            <!-- NEW BULK CHECKBOX -->
                            <input type="checkbox" name="placement_ids[]" value="<?php echo (int)$p['placement_id']; ?>" class="placement-checkbox" style="width: 20px; height: 20px; margin-top: 2px; cursor: pointer;">
                            
                            <div>
                                <h6><?php echo htmlspecialchars($p['full_name']); ?> <span style="font-size:13px; font-weight:400; color:#6B7280;">(<?php echo htmlspecialchars($p['institution_id']); ?>)</span></h6>
                                <div class="placement-meta"><strong>Organization:</strong> <?php echo htmlspecialchars($p['org_name']); ?></div>
                                <div class="placement-meta"><strong>Supervisor:</strong> <?php echo htmlspecialchars($p['supervisor_name']); ?> (<?php echo htmlspecialchars($p['supervisor_email'] ?: 'No email'); ?>)</div>
                                <?php if (!empty($p['start_date']) || !empty($p['end_date'])): ?>
                                    <div class="placement-meta"><strong>Expected dates:</strong> <i class="bi bi-calendar-range"></i>
                                        <?php echo htmlspecialchars($p['start_date'] ?: '—'); ?> to <?php echo htmlspecialchars($p['end_date'] ?: '—'); ?>
                                    </div>
                                <?php endif; ?>
                                <div class="placement-meta"><strong>Tasks:</strong> <span class="badge bg-primary" style="font-weight:600; font-size:12px;"><?php echo htmlspecialchars($p['tasks_performed']); ?></span></div>
                            </div>
                        </div>
                        <div>
                            <!-- EDIT BUTTON -->
                            <a href="manage_placements.php?edit=<?php echo (int)$p['placement_id']; ?>" class="btn-edit-details"><i class="bi bi-pencil"></i> Edit Details</a>
                        </div>
                    </div>
                    
                    <div class="action-box">
                        <!-- We cannot nest forms in HTML, so we use the formaction attribute to handle single approval within the bulk form -->
                        <div class="row g-3 align-items-end">
                            <div class="col-md-6">
                                <label style="font-size:12px; font-weight:600; color:#4B5563;">Rejection Reason (Only if rejecting)</label>
                                <input type="text" name="reason" class="form-control form-control-sm" placeholder="e.g., Organization not recognized">
                            </div>
                            <div class="col-md-6 d-flex gap-2">
                                <!-- Single Approve -->
                                <button type="submit" name="action" value="approve" class="btn-approve w-50" onclick="this.form.action.value='approve'; this.form.querySelector('input[name=placement_id_single]').value='<?php echo $p['placement_id']; ?>';">
                                    <i class="bi bi-check-lg"></i> Approve
                                </button>
                                <!-- Single Reject -->
                                <button type="submit" name="action" value="reject" class="btn-reject w-50" onclick="this.form.action.value='reject'; this.form.querySelector('input[name=placement_id_single]').value='<?php echo $p['placement_id']; ?>';">
                                    <i class="bi bi-x-lg"></i> Reject
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
            </form> <!-- CLOSE BULK APPROVE FORM -->
        <?php endif; ?>
    </div>

    <!-- PROCESSED LIST -->
    <div class="panel">
        <h5><i class="bi bi-check2-circle"></i> Processed Requests <span class="count"><?php echo count($processed); ?></span></h5>
        
        <?php if (empty($processed)): ?>
            <div class="text-center text-muted py-4">No processed requests yet.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table" style="font-size:13px;">
                    <thead>
                        <tr>
                            <th>Student</th>
                            <th>Organization</th>
                            <th>Tasks</th>
                            <th>Status</th>
                            <th>Processed At</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($processed as $p): ?>
                            <tr>
                                <td><strong><?php echo htmlspecialchars($p['full_name']); ?></strong><br><small><?php echo htmlspecialchars($p['institution_id']); ?></small></td>
                                <td>
                                    <?php echo htmlspecialchars($p['org_name']); ?>
                                    <?php if (!empty($p['start_date']) || !empty($p['end_date'])): ?>
                                        <br><small style="font-size:11px;color:#6B7280;"><i class="bi bi-calendar-range"></i>
                                            <?php echo htmlspecialchars($p['start_date'] ?: '—'); ?> to <?php echo htmlspecialchars($p['end_date'] ?: '—'); ?>
                                        </small>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge bg-light text-dark"><?php echo htmlspecialchars($p['tasks_performed']); ?></span></td>
                                <td>
                                    <?php if ($p['status'] === 'approved'): ?>
                                        <span class="badge-soft badge-ok"><i class="bi bi-check-circle"></i> Approved</span>
                                    <?php else: ?>
                                        <span class="badge-soft badge-bad"><i class="bi bi-x-circle"></i> Rejected</span>
                                        <?php if ($p['rejection_reason']): ?>
                                            <br><small style="font-size:11px;color:#dc3545;"><?php echo htmlspecialchars($p['rejection_reason']); ?></small>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo date('M j, Y', strtotime($p['created_at'])); ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</main>

<script>
document.addEventListener('DOMContentLoaded', function() {
    const selectAll = document.getElementById('selectAllPlacements');
    if (selectAll) {
        selectAll.addEventListener('change', function() {
            const checkboxes = document.querySelectorAll('.placement-checkbox');
            checkboxes.forEach(cb => cb.checked = this.checked);
        });
    }
});
</script>

</body>
</html>