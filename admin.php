<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if ($_SESSION['role'] !== 'admin') {
    header('Location: dashboard.php');
    exit;
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

$full_name = $_SESSION['full_name'];

$message = '';
$message_type = '';

/* ============================================================
 * Handle approve / reject
 * ============================================================ */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'], $_POST['user_id'])) {

    // ---------- CSRF CHECK ----------
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        $message = 'Security check failed. Please refresh the page and try again.';
        $message_type = 'error';
    } else {

        $target_id = (int)$_POST['user_id'];
        $action    = $_POST['action'];

        if (in_array($action, ['approve', 'reject'], true) && $target_id > 0) {
            $new_status = $action === 'approve' ? 'active' : 'rejected';

            $info = $pdo->prepare("SELECT full_name FROM users WHERE user_id = ? LIMIT 1");
            $info->execute([$target_id]);
            $target = $info->fetch();

            $upd = $pdo->prepare("UPDATE users SET account_status = ? WHERE user_id = ? AND role != 'admin'");
            $upd->execute([$new_status, $target_id]);

            $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_id, target_type, ip_address, user_agent) VALUES (?, ?, ?, 'user', ?, ?)");
            $log->execute([
                $_SESSION['user_id'],
                strtoupper($action) . '_USER',
                $target_id,
                $_SERVER['REMOTE_ADDR'] ?? null,
                $_SERVER['HTTP_USER_AGENT'] ?? null,
            ]);

            if ($target && $action === 'approve') {
                $notif = $pdo->prepare("INSERT INTO notifications (recipient_id, message, type) VALUES (?, ?, 'success')");
                $notif->execute([$target_id, "Your account has been approved. You can now log in to the SIPMS portal."]);
            } elseif ($target && $action === 'reject') {
                $notif = $pdo->prepare("INSERT INTO notifications (recipient_id, message, type) VALUES (?, ?, 'warning')");
                $notif->execute([$target_id, "Your registration was rejected by the System Administrator. Please contact the CS Department for assistance."]);
            }

            $message = "User #$target_id was " . ($action === 'approve' ? 'approved' : 'rejected') . ".";
            $message_type = 'success';
        }
    }
}

/* ============================================================
 * Fetch lists
 * ============================================================ */
$pending = $pdo->query("SELECT user_id, full_name, institution_id, username, email, role, created_at FROM users WHERE account_status = 'pending' ORDER BY created_at DESC")->fetchAll();
$allUsers = $pdo->query("SELECT user_id, full_name, institution_id, username, role, account_status, created_at FROM users ORDER BY user_id DESC")->fetchAll();

$counts = $pdo->query("SELECT
    COUNT(*) AS total,
    SUM(CASE WHEN account_status = 'pending' THEN 1 ELSE 0 END) AS pending,
    SUM(CASE WHEN account_status = 'active'  THEN 1 ELSE 0 END) AS active,
    SUM(CASE WHEN account_status = 'rejected' THEN 1 ELSE 0 END) AS rejected
    FROM users")->fetch();

/* ============================================================
 * LIVE SYSTEM STATS
 * ============================================================ */

// Online now — users whose latest LOGIN/LOGOUT was a LOGIN within 15 min
$online_count = 0;
try {
    $online_count = (int)$pdo->query("
        SELECT COUNT(*) FROM users u
        INNER JOIN audit_logs l
                ON l.user_id = u.user_id
               AND l.action = 'LOGIN'
        WHERE l.timestamp = (
                SELECT MAX(timestamp) FROM audit_logs
                WHERE user_id = u.user_id
                  AND action IN ('LOGIN','LOGOUT')
              )
          AND l.timestamp > NOW() - INTERVAL 15 MINUTE
    ")->fetchColumn();
} catch (Exception $e) { $online_count = 0; }

// Database size (MB)
$db_size_mb = 0;
try {
    $row = $pdo->query("
        SELECT ROUND(SUM(data_length + index_length) / 1024 / 1024, 2) AS size_mb
        FROM information_schema.TABLES
        WHERE table_schema = DATABASE()
    ")->fetch();
    $db_size_mb = (float)($row['size_mb'] ?? 0);
} catch (Exception $e) { $db_size_mb = 0; }

// Last backup
$last_backup = null;
try {
    $row = $pdo->query("SELECT timestamp FROM audit_logs WHERE action = 'DATABASE_BACKUP' ORDER BY log_id DESC LIMIT 1")->fetch();
    $last_backup = $row['timestamp'] ?? null;
} catch (Exception $e) { $last_backup = null; }

function time_ago($ts) {
    if (!$ts) return 'Never';
    $diff = max(0, time() - strtotime($ts));
    if ($diff < 60)         return 'just now';
    if ($diff < 3600)       return floor($diff / 60) . ' min ago';
    if ($diff < 86400)      return floor($diff / 3600) . ' hr ago';
    if ($diff < 604800)     return floor($diff / 86400) . ' d ago';
    return date('M j, Y', strtotime($ts));
}

// Audit entries
$audit_count = 0;
try { $audit_count = (int)$pdo->query("SELECT COUNT(*) FROM audit_logs")->fetchColumn(); } catch (Exception $e) {}

// Notifications
$notif_count = 0;
try { $notif_count = (int)$pdo->query("SELECT COUNT(*) FROM notifications")->fetchColumn(); } catch (Exception $e) {}

// System info
$php_version   = phpversion();
$mysql_version = '—';
try { $mysql_version = $pdo->query("SELECT VERSION()")->fetchColumn(); } catch (Exception $e) {}
$server_time   = date('D, M j, Y · H:i:s');
$disk_free_mb  = 0;
try {
    $free = @disk_free_space(__DIR__);
    if ($free !== false) $disk_free_mb = round($free / 1024 / 1024, 0);
} catch (Exception $e) {}

$role_labels = [
    'student'            => 'Student',
    'cs_dept'            => 'CS Department',
    'college'            => 'College Office',
    'academic_vp'        => 'Academic VP',
    'admin_vp'           => 'Admin VP',
    'industrial_linkage' => 'Industrial Linkage',
    'finance'            => 'Finance',
    'admin'              => 'Administrator',
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Panel — SIPMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <?php echo notification_css(); ?>
    <style>
        :root { --wcu-navy: #1B3A5C; --wcu-navy-dark: #12283F; --wcu-gold: #D4A017; --wcu-bg: #F7F8FA; --wcu-border: #E5E7EB; }
        body { margin: 0; min-height: 100dvh; background: var(--wcu-bg); font-family: 'Segoe UI', system-ui, sans-serif; }
        .topbar { background: var(--wcu-navy); color: #fff; padding: 12px 0; border-bottom: 3px solid var(--wcu-gold); }
        .topbar-inner { max-width: 1300px; margin: 0 auto; padding: 0 20px; display: flex; align-items: center; gap: 14px; }
        .topbar img { height: 44px; width: 44px; object-fit: contain; background: #fff; border-radius: 4px; padding: 3px; }
        .topbar-title { font-size: 15px; font-weight: 600; }
        .topbar-sub { font-size: 12px; opacity: 0.85; }
        .topbar-right { margin-left: auto; display: flex; gap: 10px; align-items: center; font-size: 13px; flex-wrap: wrap; }
        .topbar-right a { color: #fff; text-decoration: none; border: 1px solid rgba(255,255,255,0.4); padding: 6px 14px; border-radius: 6px; }
        .topbar-right a:hover { background: rgba(255,255,255,0.1); }

        .container-main { max-width: 1300px; margin: 30px auto; padding: 0 20px; }
        .page-title { color: var(--wcu-navy); font-weight: 700; font-size: 22px; margin-bottom: 6px; }
        .page-sub { color: #6B7280; font-size: 14px; margin-bottom: 24px; }

        /* ====== STATS GRID ====== */
        .sys-stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 14px;
            margin-bottom: 24px;
        }
        .sys-card {
            background: #fff;
            border-radius: 12px;
            padding: 18px 20px;
            box-shadow: 0 6px 20px rgba(27,58,92,0.05);
            position: relative;
            overflow: hidden;
            transition: transform 0.15s, box-shadow 0.15s;
            text-decoration: none;
            color: inherit;
            display: block;
            border-left: 4px solid #6B7280;
        }
        .sys-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 26px rgba(27,58,92,0.1);
        }
        .sys-card .icon-wrap {
            width: 40px; height: 40px;
            border-radius: 10px;
            display: flex; align-items: center; justify-content: center;
            font-size: 20px;
            margin-bottom: 12px;
            background: #EEF3F9; color: var(--wcu-navy);
        }
        .sys-card .num {
            font-size: 26px; font-weight: 800;
            color: var(--wcu-navy);
            line-height: 1;
        }
        .sys-card .lbl {
            font-size: 11px;
            color: #6B7280;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            font-weight: 700;
            margin-top: 8px;
        }
        .sys-card .sub-note {
            font-size: 11px;
            color: #9CA3AF;
            margin-top: 4px;
            font-weight: 500;
        }
        .sys-card.green  { border-left-color: #198754; }
        .sys-card.green .icon-wrap  { background: #D4F4E0; color: #198754; }
        .sys-card.green .num  { color: #0F5132; }
        .sys-card.blue   { border-left-color: #2563EB; }
        .sys-card.blue .icon-wrap  { background: #DBEAFE; color: #2563EB; }
        .sys-card.blue .num   { color: #1E40AF; }
        .sys-card.gold   { border-left-color: #D4A017; }
        .sys-card.gold .icon-wrap  { background: #FEF9E7; color: #D4A017; }
        .sys-card.gold .num   { color: #8A6300; }
        .sys-card.red    { border-left-color: #dc3545; }
        .sys-card.red .icon-wrap  { background: #FEE2E2; color: #dc3545; }
        .sys-card.red .num    { color: #842029; }
        .sys-card.purple { border-left-color: #7C3AED; }
        .sys-card.purple .icon-wrap  { background: #EDE9FE; color: #7C3AED; }
        .sys-card.purple .num { color: #5B21B6; }
        .sys-card.online-card { border-left-color: #22C55E; }
        .sys-card.online-card .icon-wrap  { background: #D4F4E0; color: #16A34A; }
        .sys-card.online-card .num { color: #15803D; }
        .sys-card.online-card .pulse-dot {
            display: inline-block;
            width: 8px; height: 8px;
            border-radius: 50%;
            background: #22C55E;
            box-shadow: 0 0 0 3px rgba(34,197,94,0.25);
            animation: sysPulse 2s ease-in-out infinite;
            margin-right: 6px;
            vertical-align: middle;
        }
        @keyframes sysPulse {
            0%, 100% { box-shadow: 0 0 0 3px rgba(34,197,94,0.25); }
            50%      { box-shadow: 0 0 0 8px rgba(34,197,94,0.05); }
        }

        /* ====== SYSTEM INFO STRIP ====== */
        .sysinfo-strip {
            background: linear-gradient(135deg, #1B3A5C 0%, #12283F 100%);
            color: #fff;
            border-radius: 12px;
            padding: 18px 24px;
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
            gap: 20px;
            margin-bottom: 24px;
            box-shadow: 0 8px 26px rgba(27,58,92,0.15);
        }
        .sysinfo-item .k {
            font-size: 10px;
            text-transform: uppercase;
            letter-spacing: 1px;
            opacity: 0.65;
            font-weight: 700;
            margin-bottom: 4px;
        }
        .sysinfo-item .v {
            font-size: 14px;
            font-weight: 600;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .sysinfo-item .v i { color: var(--wcu-gold); font-size: 14px; }

        /* ====== PANEL ====== */
        .panel { background: #fff; border-radius: 10px; padding: 24px; box-shadow: 0 6px 20px rgba(27,58,92,0.05); margin-bottom: 24px; }
        .panel h5 { color: var(--wcu-navy); font-weight: 600; font-size: 16px; margin-bottom: 16px; padding-bottom: 10px; border-bottom: 1px solid var(--wcu-border); display: flex; align-items: center; gap: 10px; }
        .panel h5 .count { background: #EEF3F9; color: var(--wcu-navy); padding: 2px 10px; border-radius: 12px; font-size: 12px; font-weight: 600; }

        .table { font-size: 14px; margin-bottom: 0; }
        .table th { font-size: 12px; text-transform: uppercase; letter-spacing: 0.4px; color: #6B7280; border-bottom: 2px solid var(--wcu-border); font-weight: 600; }
        .table td { vertical-align: middle; }

        .badge-status { font-size: 11px; padding: 4px 10px; border-radius: 20px; font-weight: 600; text-transform: capitalize; }
        .badge-pending  { background: #FFF4DB; color: #8A6300; }
        .badge-active   { background: #D4F4E0; color: #0F5132; }
        .badge-rejected { background: #F8D7DA; color: #842029; }

        .btn-sm-action { font-size: 12px; padding: 5px 12px; border-radius: 6px; border: none; font-weight: 600; }
        .btn-approve { background: #198754; color: #fff; }
        .btn-approve:hover { background: #146c43; color: #fff; }
        .btn-reject  { background: #dc3545; color: #fff; }
        .btn-reject:hover  { background: #b02a37; color: #fff; }

        .empty { text-align: center; padding: 30px; color: #9CA3AF; font-size: 14px; }

        @media (max-width: 700px) {
            .table-responsive { font-size: 13px; }
            .topbar-title { font-size: 13px; }
            .topbar-sub { display: none; }
            .topbar-right a { padding: 5px 10px; font-size: 12px; }
            .sysinfo-strip { grid-template-columns: 1fr 1fr; }
        }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University — SIPMS</div>
            <div class="topbar-sub">Admin Panel</div>
        </div>
        <div class="topbar-right">
            <a href="dashboard.php"><i class="bi bi-speedometer2"></i> Dashboard</a>
            <a href="admin_users.php"><i class="bi bi-people-fill"></i> Manage Users</a>
            <a href="audit.php"><i class="bi bi-list-check"></i> Audit Logs</a>
            <a href="backup.php"><i class="bi bi-database-down"></i> Backup</a>
            <a href="settings.php"><i class="bi bi-gear"></i> Settings</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">

    <div class="page-title">Admin Panel</div>
    <div class="page-sub">System overview, user approvals, and administrative controls.</div>

    <?php if ($message): ?>
        <div class="alert <?php echo $message_type === 'success' ? 'alert-success' : 'alert-danger'; ?>" style="font-size:14px;">
            <?php echo htmlspecialchars($message); ?>
        </div>
    <?php endif; ?>

    <!-- ============ LIVE SYSTEM STATS ============ -->
    <div class="sys-stats">

        <div class="sys-card online-card">
            <div class="icon-wrap"><i class="bi bi-broadcast"></i></div>
            <div class="num"><span class="pulse-dot"></span><?php echo (int)$online_count; ?></div>
            <div class="lbl">Online Now</div>
            <div class="sub-note">Active in last 15 min</div>
        </div>

        <div class="sys-card green">
            <div class="icon-wrap"><i class="bi bi-people-fill"></i></div>
            <div class="num"><?php echo (int)$counts['active']; ?></div>
            <div class="lbl">Active Users</div>
            <div class="sub-note"><?php echo (int)$counts['total']; ?> total accounts</div>
        </div>

        <div class="sys-card gold">
            <div class="icon-wrap"><i class="bi bi-hourglass-split"></i></div>
            <div class="num"><?php echo (int)$counts['pending']; ?></div>
            <div class="lbl">Pending Approval</div>
            <div class="sub-note"><?php echo (int)$counts['rejected']; ?> rejected</div>
        </div>

        <div class="sys-card blue">
            <div class="icon-wrap"><i class="bi bi-database"></i></div>
            <div class="num"><?php echo number_format($db_size_mb, 2); ?> <span style="font-size:14px;font-weight:600;color:#6B7280;">MB</span></div>
            <div class="lbl">Database Size</div>
            <div class="sub-note">sipms_db</div>
        </div>

        <div class="sys-card purple">
            <div class="icon-wrap"><i class="bi bi-list-check"></i></div>
            <div class="num"><?php echo number_format($audit_count); ?></div>
            <div class="lbl">Audit Entries</div>
            <div class="sub-note">All actions recorded</div>
        </div>

        <div class="sys-card red">
            <div class="icon-wrap"><i class="bi bi-download"></i></div>
            <div class="num" style="font-size:16px;font-weight:700;"><?php echo htmlspecialchars(time_ago($last_backup)); ?></div>
            <div class="lbl">Last Backup</div>
            <div class="sub-note"><?php echo number_format($notif_count); ?> notifications total</div>
        </div>

    </div>

    <!-- ============ SYSTEM INFO STRIP ============ -->
    <div class="sysinfo-strip">
        <div class="sysinfo-item">
            <div class="k">PHP Version</div>
            <div class="v"><i class="bi bi-code-slash"></i> <?php echo htmlspecialchars($php_version); ?></div>
        </div>
        <div class="sysinfo-item">
            <div class="k">MySQL Version</div>
            <div class="v"><i class="bi bi-database"></i> <?php echo htmlspecialchars($mysql_version); ?></div>
        </div>
        <div class="sysinfo-item">
            <div class="k">Server Time</div>
            <div class="v"><i class="bi bi-clock"></i> <?php echo htmlspecialchars($server_time); ?></div>
        </div>
        <div class="sysinfo-item">
            <div class="k">Disk Free</div>
            <div class="v"><i class="bi bi-hdd"></i> <?php echo number_format($disk_free_mb); ?> MB</div>
        </div>
    </div>

    <!-- ============ PENDING REGISTRATIONS ============ -->
    <div class="panel">
        <h5><i class="bi bi-hourglass-split"></i> Pending Registrations <span class="count"><?php echo count($pending); ?></span></h5>

        <?php if (empty($pending)): ?>
            <div class="empty">No pending users right now.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Full Name</th>
                            <th>Institution ID</th>
                            <th>Username</th>
                            <th>Role</th>
                            <th>Registered</th>
                            <th style="width:170px;">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($pending as $u): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($u['full_name']); ?></td>
                                <td><?php echo htmlspecialchars($u['institution_id']); ?></td>
                                <td><?php echo htmlspecialchars($u['username']); ?></td>
                                <td><?php echo htmlspecialchars($role_labels[$u['role']] ?? $u['role']); ?></td>
                                <td><?php echo htmlspecialchars($u['created_at']); ?></td>
                                <td>
                                    <form method="POST" style="display:inline;">
                                        <?php echo csrf_field(); ?>
                                        <input type="hidden" name="user_id" value="<?php echo (int)$u['user_id']; ?>">
                                        <button name="action" value="approve" class="btn-sm-action btn-approve"
                                                onclick="return confirm('Approve this user?');">Approve</button>
                                        <button name="action" value="reject" class="btn-sm-action btn-reject"
                                                onclick="return confirm('Reject this user?');">Reject</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <!-- ============ ALL USERS ============ -->
    <div class="panel">
        <h5><i class="bi bi-people"></i> All Users <span class="count"><?php echo count($allUsers); ?></span></h5>
        <div class="table-responsive">
            <table class="table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Full Name</th>
                        <th>Institution ID</th>
                        <th>Username</th>
                        <th>Role</th>
                        <th>Status</th>
                        <th>Created</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($allUsers as $u): ?>
                        <tr>
                            <td><?php echo (int)$u['user_id']; ?></td>
                            <td><?php echo htmlspecialchars($u['full_name']); ?></td>
                            <td><?php echo htmlspecialchars($u['institution_id']); ?></td>
                            <td><?php echo htmlspecialchars($u['username']); ?></td>
                            <td><?php echo htmlspecialchars($role_labels[$u['role']] ?? $u['role']); ?></td>
                            <td>
                                <span class="badge-status badge-<?php echo htmlspecialchars($u['account_status']); ?>">
                                    <?php echo htmlspecialchars($u['account_status']); ?>
                                </span>
                            </td>
                            <td><?php echo htmlspecialchars($u['created_at']); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

</main>

</body>
</html>