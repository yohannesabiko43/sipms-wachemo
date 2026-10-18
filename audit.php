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

/* ============================================================
 * Browser parser — "Chrome / Firefox / Safari / Edge / curl"
 * ============================================================ */
function browser_from_ua($ua) {
    if (!$ua) return 'Unknown';
    if (stripos($ua, 'Edg/') !== false) return 'Edge';
    if (stripos($ua, 'OPR/') !== false || stripos($ua, 'Opera') !== false) return 'Opera';
    if (stripos($ua, 'Chrome/') !== false) return 'Chrome';
    if (stripos($ua, 'Firefox/') !== false) return 'Firefox';
    if (stripos($ua, 'Safari/') !== false) return 'Safari';
    if (stripos($ua, 'curl/') !== false) return 'curl';
    if (stripos($ua, 'PostmanRuntime/') !== false) return 'Postman';
    return 'Other';
}

function os_from_ua($ua) {
    if (!$ua) return '—';
    if (stripos($ua, 'Windows') !== false) return 'Windows';
    if (stripos($ua, 'Macintosh') !== false || stripos($ua, 'Mac OS') !== false) return 'macOS';
    if (stripos($ua, 'Android') !== false) return 'Android';
    if (stripos($ua, 'iPhone') !== false || stripos($ua, 'iPad') !== false) return 'iOS';
    if (stripos($ua, 'Linux') !== false) return 'Linux';
    return 'Other';
}

function human_duration($seconds) {
    if ($seconds < 0) return '—';
    if ($seconds < 60) return $seconds . 's';
    if ($seconds < 3600) return floor($seconds / 60) . 'm ' . ($seconds % 60) . 's';
    $h = floor($seconds / 3600);
    $m = floor(($seconds % 3600) / 60);
    return $h . 'h ' . $m . 'm';
}

/* ============================================================
 * CSV EXPORT
 * ============================================================ */
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="SIPMS_Audit_' . date('Y-m-d') . '.csv"');

    $out = fopen('php://output', 'w');
    fputcsv($out, ['Log ID', 'Timestamp', 'User', 'Role', 'Action', 'Target', 'IP Address', 'Browser', 'OS']);

    $rows = $pdo->query("
        SELECT al.*, u.full_name, u.role
        FROM audit_logs al
        LEFT JOIN users u ON u.user_id = al.user_id
        ORDER BY al.log_id DESC
        LIMIT 5000
    ")->fetchAll();

    foreach ($rows as $r) {
        fputcsv($out, [
            $r['log_id'],
            $r['timestamp'],
            $r['full_name'] ?? 'System',
            $r['role'] ?? '—',
            $r['action'],
            $r['target_id'] ? ($r['target_type'] ?: 'item') . '#' . $r['target_id'] : '—',
            $r['ip_address'] ?? '—',
            browser_from_ua($r['user_agent'] ?? ''),
            os_from_ua($r['user_agent'] ?? ''),
        ]);
    }
    fclose($out);
    exit;
}

/* ============================================================
 * FILTERS (for the raw log tab)
 * ============================================================ */
$filter_user   = (int)($_GET['user_id'] ?? 0);
$filter_action = trim($_GET['action'] ?? '');
$filter_date   = trim($_GET['date'] ?? '');

$where  = [];
$params = [];

if ($filter_user > 0)      { $where[] = "al.user_id = ?";              $params[] = $filter_user; }
if ($filter_action !== '') { $where[] = "al.action LIKE ?";            $params[] = '%' . $filter_action . '%'; }
if ($filter_date !== '')   { $where[] = "DATE(al.timestamp) = ?";      $params[] = $filter_date; }

$where_sql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$sql = "
    SELECT al.*, u.full_name AS user_name, u.role AS user_role
    FROM audit_logs al
    LEFT JOIN users u ON u.user_id = al.user_id
    $where_sql
    ORDER BY al.log_id DESC
    LIMIT 500
";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$logs = $stmt->fetchAll();
$total = count($logs);

/* ============================================================
 * CURRENTLY ONLINE — last LOGIN event with no LOGOUT after it
 * ============================================================ */
$online_users = [];
try {
    $online_users = $pdo->query("
        SELECT u.user_id, u.full_name, u.role, u.institution_id,
               l.timestamp AS last_login,
               l.ip_address,
               l.user_agent
        FROM users u
        INNER JOIN audit_logs l
                ON l.user_id = u.user_id
               AND l.action = 'LOGIN'
        WHERE l.timestamp = (
                SELECT MAX(timestamp) FROM audit_logs
                WHERE user_id = u.user_id
                  AND action IN ('LOGIN','LOGOUT')
              )
          AND l.timestamp > NOW() - INTERVAL 8 HOUR
        ORDER BY l.timestamp DESC
    ")->fetchAll();
} catch (Exception $e) { $online_users = []; }

/* ============================================================
 * LOGIN SESSIONS — pair every LOGIN with its next LOGOUT
 * ============================================================ */
$sessions = [];
try {
    $sessions = $pdo->query("
        SELECT
            l.log_id       AS login_id,
            l.user_id,
            l.timestamp    AS login_time,
            l.ip_address   AS login_ip,
            l.user_agent   AS login_agent,
            u.full_name,
            u.role,
            (SELECT MIN(o.timestamp) FROM audit_logs o
             WHERE o.user_id = l.user_id
               AND o.action = 'LOGOUT'
               AND o.timestamp > l.timestamp)  AS logout_time,
            (SELECT o.ip_address FROM audit_logs o
             WHERE o.user_id = l.user_id
               AND o.action = 'LOGOUT'
               AND o.timestamp > l.timestamp
             ORDER BY o.timestamp ASC LIMIT 1) AS logout_ip
        FROM audit_logs l
        INNER JOIN users u ON u.user_id = l.user_id
        WHERE l.action = 'LOGIN'
        ORDER BY l.timestamp DESC
        LIMIT 100
    ")->fetchAll();
} catch (Exception $e) { $sessions = []; }

/* ============================================================
 * DROPDOWNS
 * ============================================================ */
$users   = $pdo->query("SELECT user_id, full_name, role FROM users ORDER BY full_name ASC")->fetchAll();
$actions = $pdo->query("SELECT DISTINCT action FROM audit_logs ORDER BY action ASC")->fetchAll();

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

function action_color($action) {
    if (strpos($action, 'LOGIN') === 0 || strpos($action, 'LOGOUT') === 0) return ['#6B7280', 'Session'];
    if (strpos($action, 'CSRF') === 0) return ['#dc3545', 'Security'];
    if (strpos($action, 'CREATE_BATCH') === 0) return ['#2563EB', 'Batch'];
    if (strpos($action, 'APPROVE') !== false) return ['#198754', 'Approval'];
    if (strpos($action, 'REJECT') !== false) return ['#dc3545', 'Rejection'];
    if (strpos($action, 'UPLOAD') !== false) return ['#D4A017', 'Upload'];
    if (strpos($action, 'SUBMIT') !== false) return ['#7C3AED', 'Submission'];
    if (strpos($action, 'TELEBIRR') !== false) return ['#0F5132', 'Payment'];
    if (strpos($action, 'ORGANIZATION') !== false) return ['#EA580C', 'Organization'];
    if (strpos($action, 'BACKUP') !== false) return ['#1B3A5C', 'Backup'];
    return ['#6B7280', 'Other'];
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Audit Logs — SIPMS</title>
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
        .topbar-right { margin-left: auto; display: flex; gap: 10px; align-items: center; font-size: 13px; }
        .topbar-right a { color: #fff; text-decoration: none; border: 1px solid rgba(255,255,255,0.4); padding: 6px 14px; border-radius: 6px; }
        .topbar-right a:hover { background: rgba(255,255,255,0.1); }

        .container-main { max-width: 1300px; margin: 30px auto; padding: 0 20px; }
        .page-title { color: var(--wcu-navy); font-weight: 700; font-size: 22px; margin-bottom: 6px; }
        .page-sub { color: #6B7280; font-size: 14px; margin-bottom: 24px; }

        /* Stats */
        .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 16px; margin-bottom: 24px; }
        .stat-card { background: #fff; border-radius: 10px; padding: 18px 20px; box-shadow: 0 6px 20px rgba(27,58,92,0.05); border-left: 4px solid var(--wcu-navy); }
        .stat-card .num { font-size: 24px; font-weight: 700; color: var(--wcu-navy); }
        .stat-card .lbl { font-size: 12px; color: #6B7280; text-transform: uppercase; letter-spacing: 0.5px; margin-top: 2px; }
        .stat-card.online { border-left-color: #198754; }
        .stat-card.online .num { color: #0F5132; }
        .stat-card.sessions { border-left-color: #2563EB; }
        .stat-card.sessions .num { color: #1E40AF; }
        .stat-card.actions { border-left-color: #D4A017; }
        .stat-card.actions .num { color: #8A6300; }

        /* Tab buttons */
        .tab-bar { display: flex; gap: 6px; margin-bottom: 20px; border-bottom: 2px solid var(--wcu-border); }
        .tab-btn {
            background: none; border: none;
            padding: 12px 20px;
            font-size: 14px; font-weight: 600;
            color: #6B7280;
            cursor: pointer;
            border-bottom: 3px solid transparent;
            margin-bottom: -2px;
            display: inline-flex; align-items: center; gap: 8px;
            transition: color 0.15s, border-color 0.15s;
        }
        .tab-btn:hover { color: var(--wcu-navy); }
        .tab-btn.active { color: var(--wcu-navy); border-bottom-color: var(--wcu-gold); }
        .tab-btn .count { background: #EEF3F9; color: var(--wcu-navy); padding: 2px 8px; border-radius: 10px; font-size: 11px; font-weight: 700; }
        .tab-btn.active .count { background: var(--wcu-navy); color: #fff; }

        .tab-panel { display: none; }
        .tab-panel.active { display: block; animation: fadeIn 0.3s ease; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(4px); } to { opacity: 1; transform: translateY(0); } }

        /* Panel */
        .panel { background: #fff; border-radius: 10px; box-shadow: 0 6px 20px rgba(27,58,92,0.05); overflow: hidden; }
        .panel h5 { color: var(--wcu-navy); font-weight: 600; font-size: 16px; margin: 0; padding: 20px 24px; border-bottom: 1px solid var(--wcu-border); display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
        .panel h5 .count { background: #EEF3F9; color: var(--wcu-navy); padding: 2px 10px; border-radius: 12px; font-size: 12px; font-weight: 600; }
        .panel h5 .right-tools { margin-left: auto; display: flex; gap: 8px; flex-wrap: wrap; }

        .btn-export {
            background: #198754; color: #fff; border: none;
            padding: 6px 14px; border-radius: 8px; font-size: 12px; font-weight: 600;
            text-decoration: none; display: inline-flex; align-items: center; gap: 6px;
        }
        .btn-export:hover { background: #146c43; color: #fff; }

        /* Filter card */
        .filter-card { background: #fff; border-radius: 12px; padding: 20px 24px; box-shadow: 0 6px 20px rgba(27,58,92,0.05); margin-bottom: 20px; }
        .filter-label { font-size: 12px; font-weight: 600; color: #4B5563; text-transform: uppercase; letter-spacing: 0.4px; margin-bottom: 6px; }
        .filter-input, .filter-select {
            font-size: 14px; padding: 8px 12px;
            border: 1.5px solid var(--wcu-border);
            border-radius: 8px; width: 100%;
        }
        .filter-input:focus, .filter-select:focus { border-color: var(--wcu-navy); outline: none; box-shadow: 0 0 0 3px rgba(27,58,92,0.08); }
        .btn-filter { background: var(--wcu-navy); color: #fff; border: none; padding: 10px 20px; border-radius: 8px; font-weight: 600; font-size: 14px; display: inline-flex; align-items: center; gap: 6px; }
        .btn-filter:hover { background: var(--wcu-navy-dark); color: #fff; }
        .btn-clear { background: #fff; color: #4B5563; border: 1.5px solid var(--wcu-border); padding: 10px 20px; border-radius: 8px; font-weight: 600; font-size: 14px; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; }
        .btn-clear:hover { background: #F4F5F7; color: #374151; }

        /* Table */
        .table { font-size: 13px; margin-bottom: 0; }
        .table th { font-size: 11px; text-transform: uppercase; letter-spacing: 0.4px; color: #6B7280; border-bottom: 2px solid var(--wcu-border); font-weight: 600; background: #FAFBFC; padding: 12px 16px; white-space: nowrap; }
        .table td { vertical-align: middle; padding: 12px 16px; border-bottom: 1px solid #F0F2F5; }
        .table tbody tr:hover { background: #F9FAFC; }

        .action-badge {
            font-size: 10px; padding: 3px 8px; border-radius: 12px;
            font-weight: 700; text-transform: uppercase; letter-spacing: 0.3px;
            display: inline-block;
        }
        .action-name { font-family: 'Consolas', 'Courier New', monospace; font-size: 12px; font-weight: 600; color: #374151; }
        .time-cell { font-size: 11px; color: #6B7280; white-space: nowrap; font-family: monospace; }
        .ip-cell { font-size: 11px; color: #9CA3AF; font-family: monospace; }
        .user-cell strong { color: var(--wcu-navy); font-size: 13px; }
        .user-cell small { color: #9CA3AF; font-size: 11px; display: block; }

        .role-pill { display: inline-block; background: #EEF3F9; color: var(--wcu-navy); padding: 2px 8px; border-radius: 10px; font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.3px; }
        .role-pill.admin { background: #FEF3C7; color: #92400E; }

        .online-dot {
            display: inline-block; width: 8px; height: 8px;
            border-radius: 50%; background: #22C55E; margin-right: 6px;
            box-shadow: 0 0 0 3px rgba(34,197,94,0.25);
            animation: onlinePulse 2s ease-in-out infinite;
            vertical-align: middle;
        }
        @keyframes onlinePulse {
            0%, 100% { box-shadow: 0 0 0 3px rgba(34,197,94,0.25); }
            50%      { box-shadow: 0 0 0 7px rgba(34,197,94,0.05); }
        }

        .browser-pill {
            display: inline-flex; align-items: center; gap: 4px;
            font-size: 11px; font-weight: 600;
            padding: 3px 9px; border-radius: 10px;
            background: #F4F5F7; color: #4B5563;
        }

        .empty { text-align: center; padding: 50px 30px; color: #9CA3AF; font-size: 14px; }
        .empty i { font-size: 40px; color: #D1D5DB; display: block; margin-bottom: 14px; }

        .duration-pill {
            font-family: monospace; font-size: 12px; font-weight: 600;
            padding: 3px 10px; border-radius: 10px;
            background: #DBEAFE; color: #1E40AF;
        }
        .duration-pill.long  { background: #D4F4E0; color: #0F5132; }
        .duration-pill.short { background: #FEF3C7; color: #92400E; }

        @media (max-width: 700px) {
            .topbar-title { font-size: 13px; }
            .topbar-sub { display: none; }
            .table { font-size: 12px; }
        }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University — SIPMS</div>
            <div class="topbar-sub">System Audit Trail</div>
        </div>
        <div class="topbar-right">
            <a href="admin.php"><i class="bi bi-arrow-left"></i> Admin Panel</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">

    <div class="page-title">Audit Trail</div>
    <div class="page-sub">Every login, logout, and action across the system — timestamped and accountable.</div>

    <!-- Stats -->
    <div class="stats">
        <div class="stat-card online">
            <div class="num"><?php echo count($online_users); ?></div>
            <div class="lbl">Online Now</div>
        </div>
        <div class="stat-card sessions">
            <div class="num"><?php echo count($sessions); ?></div>
            <div class="lbl">Recent Sessions</div>
        </div>
        <div class="stat-card actions">
            <div class="num"><?php echo (int)$total; ?></div>
            <div class="lbl">Actions (latest 500)</div>
        </div>
    </div>

    <!-- Tabs -->
    <div class="tab-bar">
        <button class="tab-btn active" onclick="switchTab(this, 'tab-online')">
            <i class="bi bi-broadcast"></i> Online Now
            <span class="count"><?php echo count($online_users); ?></span>
        </button>
        <button class="tab-btn" onclick="switchTab(this, 'tab-sessions')">
            <i class="bi bi-door-open"></i> Login Sessions
            <span class="count"><?php echo count($sessions); ?></span>
        </button>
        <button class="tab-btn" onclick="switchTab(this, 'tab-log')">
            <i class="bi bi-list-check"></i> Activity Log
            <span class="count"><?php echo (int)$total; ?></span>
        </button>
    </div>

    <!-- ======================= TAB 1: ONLINE NOW ======================= -->
    <div class="tab-panel active" id="tab-online">
        <div class="panel">
            <h5>
                <i class="bi bi-broadcast"></i> Currently Online
                <span class="count"><?php echo count($online_users); ?></span>
            </h5>

            <?php if (empty($online_users)): ?>
                <div class="empty">
                    <i class="bi bi-moon-stars"></i>
                    No one is currently online.
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table">
                        <thead>
                            <tr>
                                <th style="width:220px;">User</th>
                                <th>Role</th>
                                <th>Institution ID</th>
                                <th>Logged in at</th>
                                <th>Browser / OS</th>
                                <th>IP</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($online_users as $u): ?>
                                <tr>
                                    <td class="user-cell">
                                        <span class="online-dot"></span>
                                        <strong><?php echo htmlspecialchars($u['full_name']); ?></strong>
                                    </td>
                                    <td>
                                        <span class="role-pill <?php echo $u['role'] === 'admin' ? 'admin' : ''; ?>">
                                            <?php echo htmlspecialchars($role_labels[$u['role']] ?? $u['role']); ?>
                                        </span>
                                    </td>
                                    <td><?php echo htmlspecialchars($u['institution_id']); ?></td>
                                    <td class="time-cell"><?php echo htmlspecialchars($u['last_login']); ?></td>
                                    <td>
                                        <span class="browser-pill">
                                            <i class="bi bi-browser-chrome"></i>
                                            <?php echo htmlspecialchars(browser_from_ua($u['user_agent'] ?? '')); ?>
                                        </span>
                                        <small style="color:#9CA3AF;font-size:11px;margin-left:6px;">
                                            <?php echo htmlspecialchars(os_from_ua($u['user_agent'] ?? '')); ?>
                                        </small>
                                    </td>
                                    <td class="ip-cell"><?php echo htmlspecialchars($u['ip_address'] ?? '—'); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- ======================= TAB 2: LOGIN SESSIONS ======================= -->
    <div class="tab-panel" id="tab-sessions">
        <div class="panel">
            <h5>
                <i class="bi bi-door-open"></i> Login Sessions
                <span class="count"><?php echo count($sessions); ?></span>
                <div class="right-tools">
                    <a href="audit.php?export=csv" class="btn-export">
                        <i class="bi bi-file-earmark-excel"></i> Export CSV
                    </a>
                </div>
            </h5>

            <?php if (empty($sessions)): ?>
                <div class="empty">
                    <i class="bi bi-door-closed"></i>
                    No login sessions recorded yet.
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table">
                        <thead>
                            <tr>
                                <th style="width:220px;">User</th>
                                <th>Role</th>
                                <th>Login Time</th>
                                <th>Logout Time</th>
                                <th>Duration</th>
                                <th>Browser / OS</th>
                                <th>IP</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($sessions as $s): ?>
                                <?php
                                    $login_ts  = strtotime($s['login_time']);
                                    $logout_ts = $s['logout_time'] ? strtotime($s['logout_time']) : null;
                                    $duration  = $logout_ts ? ($logout_ts - $login_ts) : null;

                                    if ($duration !== null) {
                                        if ($duration >= 3600)      $dclass = 'long';
                                        elseif ($duration < 300)    $dclass = 'short';
                                        else                        $dclass = '';
                                        $dur_str = human_duration($duration);
                                    } else {
                                        $dclass  = 'short';
                                        $dur_str = 'still online';
                                    }
                                ?>
                                <tr>
                                    <td class="user-cell">
                                        <strong><?php echo htmlspecialchars($s['full_name']); ?></strong>
                                    </td>
                                    <td>
                                        <span class="role-pill <?php echo $s['role'] === 'admin' ? 'admin' : ''; ?>">
                                            <?php echo htmlspecialchars($role_labels[$s['role']] ?? $s['role']); ?>
                                        </span>
                                    </td>
                                    <td class="time-cell"><?php echo htmlspecialchars($s['login_time']); ?></td>
                                    <td class="time-cell">
                                        <?php if ($s['logout_time']): ?>
                                            <?php echo htmlspecialchars($s['logout_time']); ?>
                                        <?php else: ?>
                                            <span style="color:#198754;font-weight:700;">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="duration-pill <?php echo $dclass; ?>"><?php echo htmlspecialchars($dur_str); ?></span></td>
                                    <td>
                                        <span class="browser-pill">
                                            <i class="bi bi-browser-chrome"></i>
                                            <?php echo htmlspecialchars(browser_from_ua($s['login_agent'] ?? '')); ?>
                                        </span>
                                        <small style="color:#9CA3AF;font-size:11px;margin-left:6px;">
                                            <?php echo htmlspecialchars(os_from_ua($s['login_agent'] ?? '')); ?>
                                        </small>
                                    </td>
                                    <td class="ip-cell"><?php echo htmlspecialchars($s['login_ip'] ?? '—'); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- ======================= TAB 3: ACTIVITY LOG ======================= -->
    <div class="tab-panel" id="tab-log">

        <!-- Filter -->
        <div class="filter-card">
            <form method="GET" action="audit.php">
                <div class="row g-3 align-items-end">
                    <div class="col-md-4">
                        <div class="filter-label">User</div>
                        <select name="user_id" class="filter-select">
                            <option value="0">— All Users —</option>
                            <?php foreach ($users as $u): ?>
                                <option value="<?php echo (int)$u['user_id']; ?>" <?php echo $filter_user == $u['user_id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($u['full_name']); ?>
                                    (<?php echo htmlspecialchars($role_labels[$u['role']] ?? $u['role']); ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <div class="filter-label">Action</div>
                        <select name="action" class="filter-select">
                            <option value="">— All Actions —</option>
                            <?php foreach ($actions as $a): ?>
                                <option value="<?php echo htmlspecialchars($a['action']); ?>" <?php echo $filter_action === $a['action'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($a['action']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <div class="filter-label">Date</div>
                        <input type="date" name="date" class="filter-input" value="<?php echo htmlspecialchars($filter_date); ?>">
                    </div>
                    <div class="col-md-2">
                        <button type="submit" class="btn-filter w-100 justify-content-center">
                            <i class="bi bi-funnel"></i> Filter
                        </button>
                    </div>
                </div>
                <?php if ($filter_user || $filter_action !== '' || $filter_date !== ''): ?>
                    <div class="mt-3">
                        <a href="audit.php" class="btn-clear">
                            <i class="bi bi-x-circle"></i> Clear Filters
                        </a>
                    </div>
                <?php endif; ?>
            </form>
        </div>

        <div class="panel">
            <h5>
                <i class="bi bi-list-check"></i> Activity Log
                <span class="count"><?php echo (int)$total; ?> entries</span>
                <?php if ($total === 500): ?>
                    <span style="margin-left:auto;font-size:12px;color:#9CA3AF;">(showing latest 500)</span>
                <?php endif; ?>
            </h5>

            <?php if (empty($logs)): ?>
                <div class="empty">
                    <i class="bi bi-inbox"></i>
                    No log entries match your filters.
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table">
                        <thead>
                            <tr>
                                <th style="width:60px;">ID</th>
                                <th style="width:170px;">Timestamp</th>
                                <th>User</th>
                                <th>Action</th>
                                <th style="width:110px;">Target</th>
                                <th style="width:130px;">IP Address</th>
                                <th style="width:140px;">Browser / OS</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($logs as $log): ?>
                                <?php $ac = action_color($log['action']); ?>
                                <tr>
                                    <td style="color:#9CA3AF;">#<?php echo (int)$log['log_id']; ?></td>
                                    <td class="time-cell"><?php echo htmlspecialchars($log['timestamp']); ?></td>
                                    <td class="user-cell">
                                        <?php if ($log['user_name']): ?>
                                            <strong><?php echo htmlspecialchars($log['user_name']); ?></strong>
                                            <small><?php echo htmlspecialchars($role_labels[$log['user_role']] ?? $log['user_role']); ?></small>
                                        <?php else: ?>
                                            <span style="color:#9CA3AF;">System</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span class="action-badge" style="background:<?php echo $ac[0]; ?>22;color:<?php echo $ac[0]; ?>;">
                                            <?php echo htmlspecialchars($ac[1]); ?>
                                        </span>
                                        <div class="action-name" style="margin-top:4px;"><?php echo htmlspecialchars($log['action']); ?></div>
                                    </td>
                                    <td style="font-size:12px;color:#6B7280;">
                                        <?php if ($log['target_id']): ?>
                                            <?php echo htmlspecialchars($log['target_type'] ?: 'item'); ?>#<?php echo (int)$log['target_id']; ?>
                                        <?php else: ?>
                                            —
                                        <?php endif; ?>
                                    </td>
                                    <td class="ip-cell"><?php echo htmlspecialchars($log['ip_address'] ?? '—'); ?></td>
                                    <td>
                                        <span class="browser-pill">
                                            <?php echo htmlspecialchars(browser_from_ua($log['user_agent'] ?? '')); ?>
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

</main>

<script>
function switchTab(btn, panelId) {
    document.querySelectorAll('.tab-btn').forEach(function(b) { b.classList.remove('active'); });
    document.querySelectorAll('.tab-panel').forEach(function(p) { p.classList.remove('active'); });
    btn.classList.add('active');
    var panel = document.getElementById(panelId);
    if (panel) panel.classList.add('active');
}
</script>

</body>
</html>