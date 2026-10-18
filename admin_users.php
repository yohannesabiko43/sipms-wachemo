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

$admin_id  = (int)$_SESSION['user_id'];
$full_name = $_SESSION['full_name'];

$message = '';
$message_type = '';
$edit_user = null;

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

$banks = [
    'Commercial Bank of Ethiopia (CBE)',
    'Awash Bank',
    'Dashen Bank',
    'Bank of Abyssinia',
    'Wegagen Bank',
    'United Bank',
    'Nib International Bank',
    'Cooperative Bank of Oromia',
    'Lion International Bank',
    'Zemen Bank',
    'Berhan Bank',
    'Abay Bank',
    'Bunna Bank',
    'Amhara Bank',
    'Tsehay Bank',
    'Other',
];

// ---------- Handle actions ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // ---------- CSRF CHECK ----------
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        $message = 'Security check failed. Please refresh the page and try again.';
        $message_type = 'error';
    } else {

        $action = $_POST['action'] ?? '';

        // ---------- CREATE USER ----------
        if ($action === 'create') {
            $fn  = trim($_POST['full_name'] ?? '');
            $iid = trim($_POST['institution_id'] ?? '');
            $un  = trim($_POST['username'] ?? '');
            $em  = trim($_POST['email'] ?? '');
            $ph  = trim($_POST['phone'] ?? '');
            $rl  = trim($_POST['role'] ?? '');
            $pw  = $_POST['password'] ?? '';

            if ($fn === '' || $iid === '' || $un === '' || $rl === '' || strlen($pw) < 6) {
                $message = 'All fields required. Password min 6 characters.';
                $message_type = 'error';
            } elseif (!array_key_exists($rl, $role_labels)) {
                $message = 'Invalid role selected.';
                $message_type = 'error';
            } else {
                $chk = $pdo->prepare("SELECT user_id FROM users WHERE username = ? OR institution_id = ? LIMIT 1");
                $chk->execute([$un, $iid]);
                if ($chk->fetch()) {
                    $message = 'Username or Institution ID already exists.';
                    $message_type = 'error';
                } else {
                    $hash = password_hash($pw, PASSWORD_DEFAULT);
                    $ins = $pdo->prepare("INSERT INTO users (full_name, institution_id, username, password_hash, email, phone, role, account_status) VALUES (?, ?, ?, ?, ?, ?, ?, 'active')");
                    $ins->execute([$fn, $iid, $un, $hash, $em, $ph, $rl]);
                    $new_id = (int)$pdo->lastInsertId();

                    $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_id, target_type, ip_address) VALUES (?, 'ADMIN_CREATE_USER', ?, 'user', ?)");
                    $log->execute([$admin_id, $new_id, $_SERVER['REMOTE_ADDR'] ?? null]);

                    $message = "User '$fn' created successfully as {$role_labels[$rl]}.";
                    $message_type = 'success';
                }
            }
        }

        // ---------- UPDATE USER ----------
        elseif ($action === 'update') {
            $uid = (int)($_POST['user_id'] ?? 0);
            $fn  = trim($_POST['full_name'] ?? '');
            $iid = trim($_POST['institution_id'] ?? '');
            $em  = trim($_POST['email'] ?? '');
            $ph  = trim($_POST['phone'] ?? '');
            $rl  = trim($_POST['role'] ?? '');
            $st  = trim($_POST['account_status'] ?? '');
            $npw = trim($_POST['new_password'] ?? '');
            $bank_name = trim($_POST['bank_name'] ?? '');
            $bank_account = trim($_POST['bank_account_number'] ?? '');

            if ($uid <= 0 || $fn === '' || $iid === '' || $rl === '') {
                $message = 'Missing required fields.';
                $message_type = 'error';
            } elseif (!array_key_exists($rl, $role_labels)) {
                $message = 'Invalid role.';
                $message_type = 'error';
            } elseif (!in_array($st, ['pending', 'active', 'rejected'], true)) {
                $message = 'Invalid status.';
                $message_type = 'error';
            } else {
                if ($uid === $admin_id && $rl !== 'admin') {
                    $message = 'You cannot change your own role.';
                    $message_type = 'error';
                } else {
                    $dup = $pdo->prepare("SELECT user_id FROM users WHERE institution_id = ? AND user_id != ? LIMIT 1");
                    $dup->execute([$iid, $uid]);
                    if ($dup->fetch()) {
                        $message = 'Another user already has this Institution ID.';
                        $message_type = 'error';
                    } else {
                        // If role is not student, clear bank fields (only students need bank)
                        if ($rl !== 'student') {
                            $bank_name = '';
                            $bank_account = '';
                        }

                        if ($npw !== '') {
                            if (strlen($npw) < 6) {
                                $message = 'New password must be at least 6 characters.';
                                $message_type = 'error';
                            } else {
                                $hash = password_hash($npw, PASSWORD_DEFAULT);
                                $upd = $pdo->prepare("UPDATE users SET full_name=?, institution_id=?, email=?, phone=?, role=?, account_status=?, bank_name=?, bank_account_number=?, password_hash=? WHERE user_id=?");
                                $upd->execute([$fn, $iid, $em, $ph, $rl, $st, $bank_name ?: null, $bank_account ?: null, $hash, $uid]);
                                $message = 'User updated successfully (including new password).';
                                $message_type = 'success';
                            }
                        } else {
                            $upd = $pdo->prepare("UPDATE users SET full_name=?, institution_id=?, email=?, phone=?, role=?, account_status=?, bank_name=?, bank_account_number=? WHERE user_id=?");
                            $upd->execute([$fn, $iid, $em, $ph, $rl, $st, $bank_name ?: null, $bank_account ?: null, $uid]);
                            $message = 'User updated successfully.';
                            $message_type = 'success';
                        }

                        if ($message_type === 'success') {
                            $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_id, target_type, ip_address) VALUES (?, 'ADMIN_UPDATE_USER', ?, 'user', ?)");
                            $log->execute([$admin_id, $uid, $_SERVER['REMOTE_ADDR'] ?? null]);
                        }
                    }
                }
            }
        }

        // ---------- DELETE USER ----------
        elseif ($action === 'delete') {
            $uid = (int)($_POST['user_id'] ?? 0);

            if ($uid === $admin_id) {
                $message = 'You cannot delete your own account.';
                $message_type = 'error';
            } else {
                $adm = $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND account_status = 'active'")->fetchColumn();
                $tgt = $pdo->prepare("SELECT role FROM users WHERE user_id = ? LIMIT 1");
                $tgt->execute([$uid]);
                $target = $tgt->fetch();

                if ($target && $target['role'] === 'admin' && (int)$adm <= 1) {
                    $message = 'Cannot delete the only active administrator.';
                    $message_type = 'error';
                } else {
                    $del = $pdo->prepare("DELETE FROM users WHERE user_id = ?");
                    $del->execute([$uid]);

                    $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_id, target_type, ip_address) VALUES (?, 'ADMIN_DELETE_USER', ?, 'user', ?)");
                    $log->execute([$admin_id, $uid, $_SERVER['REMOTE_ADDR'] ?? null]);

                    $message = 'User deleted successfully. Related records removed by cascade.';
                    $message_type = 'success';
                }
            }
        }
    }
}

// ---------- Load edit target ----------
if (isset($_GET['edit'])) {
    $eid = (int)$_GET['edit'];
    $stmt = $pdo->prepare("SELECT * FROM users WHERE user_id = ? LIMIT 1");
    $stmt->execute([$eid]);
    $edit_user = $stmt->fetch();
}

// ---------- Load all users ----------
$search = trim($_GET['q'] ?? '');
if ($search !== '') {
    $stmt = $pdo->prepare("SELECT * FROM users WHERE full_name LIKE ? OR username LIKE ? OR institution_id LIKE ? ORDER BY user_id DESC");
    $like = '%' . $search . '%';
    $stmt->execute([$like, $like, $like]);
} else {
    $stmt = $pdo->query("SELECT * FROM users ORDER BY user_id DESC");
}
$users = $stmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manage Users — SIPMS</title>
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

        .panel { background: #fff; border-radius: 10px; padding: 24px; box-shadow: 0 6px 20px rgba(27,58,92,0.05); margin-bottom: 24px; }
        .panel h5 { color: var(--wcu-navy); font-weight: 600; font-size: 16px; margin-bottom: 16px; padding-bottom: 10px; border-bottom: 1px solid var(--wcu-border); display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
        .panel h5 .count { background: #EEF3F9; color: var(--wcu-navy); padding: 2px 10px; border-radius: 12px; font-size: 12px; font-weight: 600; }
        .panel h5 .right-link { margin-left: auto; font-size: 13px; font-weight: 600; color: var(--wcu-navy); text-decoration: none; }
        .panel h5 .right-link:hover { text-decoration: underline; }

        .form-label { font-size: 12px; font-weight: 600; color: #2B3A4A; margin-bottom: 4px; }
        .form-control, .form-select { font-size: 14px; padding: 9px 12px; border: 1.5px solid var(--wcu-border); border-radius: 8px; }
        .form-control:focus, .form-select:focus { border-color: var(--wcu-navy); box-shadow: 0 0 0 3px rgba(27,58,92,0.08); }

        .btn-primary-wcu { background: var(--wcu-navy); color: #fff; border: none; padding: 10px 20px; border-radius: 8px; font-weight: 600; font-size: 14px; }
        .btn-primary-wcu:hover { background: var(--wcu-navy-dark); color: #fff; }
        .btn-ghost { background: #fff; color: #4B5563; border: 1.5px solid var(--wcu-border); padding: 10px 20px; border-radius: 8px; font-weight: 600; font-size: 14px; text-decoration: none; }
        .btn-ghost:hover { background: #F4F5F7; color: #374151; }

        .table { font-size: 14px; margin-bottom: 0; }
        .table th { font-size: 11px; text-transform: uppercase; letter-spacing: 0.4px; color: #6B7280; border-bottom: 2px solid var(--wcu-border); font-weight: 600; }
        .table td { vertical-align: middle; }

        .badge-soft { font-size: 11px; padding: 4px 10px; border-radius: 20px; font-weight: 600; display: inline-block; }
        .badge-ok  { background: #D4F4E0; color: #0F5132; }
        .badge-warn { background: #FFF4DB; color: #8A6300; }
        .badge-bad { background: #F8D7DA; color: #842029; }

        .btn-icon-sm { font-size: 13px; padding: 6px 12px; border-radius: 6px; font-weight: 600; text-decoration: none; display: inline-flex; align-items: center; gap: 4px; border: none; cursor: pointer; }
        .btn-edit { background: #EEF3F9; color: var(--wcu-navy); }
        .btn-edit:hover { background: #DCE6F1; color: var(--wcu-navy); }
        .btn-del { background: #FFF0F1; color: #dc3545; }
        .btn-del:hover { background: #dc3545; color: #fff; }

        .search-bar { display: flex; gap: 10px; margin-bottom: 16px; flex-wrap: wrap; }
        .search-bar input { flex: 1; min-width: 200px; }

        .empty { text-align: center; padding: 30px; color: #9CA3AF; font-size: 14px; }

        /* Bank section in edit form */
        .bank-section {
            background: #F0FBF4;
            border-left: 4px solid #198754;
            border-radius: 8px;
            padding: 16px 18px;
            margin-top: 12px;
        }
        .bank-section .section-note {
            font-size: 12px;
            color: #0F5132;
            margin-bottom: 10px;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .bank-section .section-note i { color: #198754; }

        .bank-cell {
            font-family: monospace;
            font-size: 12px;
            color: #0F5132;
            font-weight: 600;
        }
        .bank-cell.missing {
            color: #8A6300;
            font-style: italic;
            font-weight: 500;
        }

        @media (max-width: 700px) {
            .topbar-title { font-size: 13px; }
            .topbar-sub { display: none; }
            .table-responsive { font-size: 13px; }
        }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University — SIPMS</div>
            <div class="topbar-sub">Manage Users</div>
        </div>
        <div class="topbar-right">
            <a href="admin.php"><i class="bi bi-arrow-left"></i> Admin Panel</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">

    <div class="page-title">Manage Users</div>
    <div class="page-sub">Create, edit, or delete user accounts and assign roles.</div>

    <?php if ($message): ?>
        <div class="alert <?php echo $message_type === 'success' ? 'alert-success' : 'alert-danger'; ?>" style="font-size:14px;">
            <?php echo htmlspecialchars($message); ?>
        </div>
    <?php endif; ?>

    <!-- =========== EDIT USER =========== -->
    <?php if ($edit_user): ?>
        <div class="panel" style="border-left:5px solid var(--wcu-gold);">
            <h5>
                <i class="bi bi-pencil-square"></i> Edit User #<?php echo (int)$edit_user['user_id']; ?>
                <a href="admin_users.php" class="right-link"><i class="bi bi-x-circle"></i> Cancel Edit</a>
            </h5>
            <form method="POST" action="admin_users.php">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="action" value="update">
                <input type="hidden" name="user_id" value="<?php echo (int)$edit_user['user_id']; ?>">

                <div class="row g-3">
                    <div class="col-md-6">
                        <div class="form-label">Full Name</div>
                        <input type="text" name="full_name" class="form-control" required value="<?php echo htmlspecialchars($edit_user['full_name']); ?>">
                    </div>
                    <div class="col-md-6">
                        <div class="form-label">Institution ID</div>
                        <input type="text" name="institution_id" class="form-control" required value="<?php echo htmlspecialchars($edit_user['institution_id']); ?>">
                    </div>
                    <div class="col-md-6">
                        <div class="form-label">Email</div>
                        <input type="email" name="email" class="form-control" value="<?php echo htmlspecialchars($edit_user['email'] ?? ''); ?>">
                    </div>
                    <div class="col-md-6">
                        <div class="form-label">Phone</div>
                        <input type="text" name="phone" class="form-control" value="<?php echo htmlspecialchars($edit_user['phone'] ?? ''); ?>">
                    </div>
                    <div class="col-md-3">
                        <div class="form-label">Role</div>
                        <select name="role" class="form-select" required>
                            <?php foreach ($role_labels as $rk => $rl): ?>
                                <option value="<?php echo $rk; ?>" <?php echo $edit_user['role'] === $rk ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($rl); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <div class="form-label">Status</div>
                        <select name="account_status" class="form-select" required>
                            <option value="active"    <?php echo $edit_user['account_status'] === 'active'   ? 'selected' : ''; ?>>Active</option>
                            <option value="pending"   <?php echo $edit_user['account_status'] === 'pending'  ? 'selected' : ''; ?>>Pending</option>
                            <option value="rejected"  <?php echo $edit_user['account_status'] === 'rejected' ? 'selected' : ''; ?>>Rejected</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <div class="form-label">New Password (leave blank to keep current)</div>
                        <input type="password" name="new_password" class="form-control" minlength="6" placeholder="Leave blank to keep current password">
                    </div>
                </div>

                <?php if ($edit_user['role'] === 'student'): ?>
                <div class="bank-section">
                    <div class="section-note">
                        <i class="bi bi-bank2"></i>
                        <strong>Bank account</strong> — used by Finance to pay this student. Only students have bank accounts.
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <div class="form-label">Bank Name</div>
                            <select name="bank_name" class="form-select">
                                <option value="">— None —</option>
                                <?php foreach ($banks as $b): ?>
                                    <option value="<?php echo htmlspecialchars($b); ?>"
                                        <?php echo ($edit_user['bank_name'] ?? '') === $b ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($b); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <div class="form-label">Account Number</div>
                            <input type="text" name="bank_account_number" class="form-control"
                                   inputmode="numeric" pattern="[0-9]{8,20}"
                                   placeholder="Digits only, 8–20 chars"
                                   value="<?php echo htmlspecialchars($edit_user['bank_account_number'] ?? ''); ?>">
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <div style="margin-top:20px;">
                    <button type="submit" class="btn-primary-wcu">
                        <i class="bi bi-check-circle"></i> Save Changes
                    </button>
                    <a href="admin_users.php" class="btn-ghost" style="margin-left:8px;">Cancel</a>
                </div>
            </form>
        </div>
    <?php endif; ?>

    <!-- =========== CREATE USER =========== -->
    <div class="panel">
        <h5><i class="bi bi-person-plus"></i> Create New User</h5>
        <form method="POST" action="admin_users.php">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="create">

            <div class="row g-3">
                <div class="col-md-4">
                    <div class="form-label">Full Name *</div>
                    <input type="text" name="full_name" class="form-control" required>
                </div>
                <div class="col-md-4">
                    <div class="form-label">Institution ID *</div>
                    <input type="text" name="institution_id" class="form-control" required>
                </div>
                <div class="col-md-4">
                    <div class="form-label">Username *</div>
                    <input type="text" name="username" class="form-control" required>
                </div>
                <div class="col-md-4">
                    <div class="form-label">Email</div>
                    <input type="email" name="email" class="form-control">
                </div>
                <div class="col-md-4">
                    <div class="form-label">Phone</div>
                    <input type="text" name="phone" class="form-control">
                </div>
                <div class="col-md-4">
                    <div class="form-label">Role *</div>
                    <select name="role" class="form-select" required>
                        <option value="">— Select Role —</option>
                        <?php foreach ($role_labels as $rk => $rl): ?>
                            <option value="<?php echo $rk; ?>"><?php echo htmlspecialchars($rl); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <div class="form-label">Temporary Password * (min 6 chars)</div>
                    <input type="password" name="password" class="form-control" required minlength="6">
                </div>
            </div>

            <div style="margin-top:18px;">
                <button type="submit" class="btn-primary-wcu">
                    <i class="bi bi-plus-circle"></i> Create User (Active immediately)
                </button>
            </div>
        </form>
    </div>

    <!-- =========== ALL USERS =========== -->
    <div class="panel">
        <h5>
            <i class="bi bi-people"></i> All Users
            <span class="count"><?php echo count($users); ?></span>
        </h5>

        <form method="GET" action="admin_users.php" class="search-bar">
            <input type="text" name="q" class="form-control" placeholder="Search by name, username, or institution ID..." value="<?php echo htmlspecialchars($search); ?>">
            <button type="submit" class="btn-primary-wcu"><i class="bi bi-search"></i> Search</button>
            <?php if ($search !== ''): ?>
                <a href="admin_users.php" class="btn-ghost">Clear</a>
            <?php endif; ?>
        </form>

        <?php if (empty($users)): ?>
            <div class="empty">No users found.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th style="width:50px;">ID</th>
                            <th>Full Name</th>
                            <th>Institution ID</th>
                            <th>Username</th>
                            <th>Role</th>
                            <th>TeleBirr Phone / Bank</th>
                            <th>Status</th>
                            <th style="text-align:right;width:160px;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($users as $u): ?>
                            <tr>
                                <td style="color:#9CA3AF;">#<?php echo (int)$u['user_id']; ?></td>
                                <td><strong style="color:var(--wcu-navy);"><?php echo htmlspecialchars($u['full_name']); ?></strong></td>
                                <td><?php echo htmlspecialchars($u['institution_id']); ?></td>
                                <td><?php echo htmlspecialchars($u['username']); ?></td>
                                <td><?php echo htmlspecialchars($role_labels[$u['role']] ?? $u['role']); ?></td>
                                                               <td>
                                    <?php if ($u['role'] === 'student'): ?>
                                        <?php if (!empty($u['phone'])): ?>
                                            <span style="font-family:monospace;font-size:12px;color:#0E7C3A;font-weight:700;">
                                                <i class="bi bi-phone-fill"></i> <?php echo htmlspecialchars($u['phone']); ?>
                                            </span>
                                        <?php else: ?>
                                            <span style="font-size:11px;font-weight:700;color:#8A6300;background:#FFF4DB;padding:3px 8px;border-radius:10px;display:inline-block;">
                                                ⚠ No phone
                                            </span>
                                        <?php endif; ?>

                                        <?php if (!empty($u['bank_account_number'])): ?>
                                            <div style="font-size:10px;color:#9CA3AF;margin-top:3px;font-family:monospace;">
                                                🏦 <?php echo htmlspecialchars($u['bank_account_number']); ?>
                                                <?php if (!empty($u['bank_name'])): ?>
                                                    · <?php echo htmlspecialchars($u['bank_name']); ?>
                                                <?php endif; ?>
                                            </div>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span style="color:#9CA3AF;font-size:12px;">—</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge-soft badge-<?php echo $u['account_status'] === 'active' ? 'ok' : ($u['account_status'] === 'pending' ? 'warn' : 'bad'); ?>">
                                        <?php echo htmlspecialchars($u['account_status']); ?>
                                    </span>
                                </td>
                                <td style="text-align:right;">
                                    <a href="admin_users.php?edit=<?php echo (int)$u['user_id']; ?>" class="btn-icon-sm btn-edit">
                                        <i class="bi bi-pencil"></i> Edit
                                    </a>
                                    <?php if ((int)$u['user_id'] !== $admin_id): ?>
                                        <form method="POST" action="admin_users.php" style="display:inline;" onsubmit="return confirm('Delete this user permanently? All their records (return form, letter, requests, notifications) will also be deleted.');">
                                            <?php echo csrf_field(); ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="user_id" value="<?php echo (int)$u['user_id']; ?>">
                                            <button type="submit" class="btn-icon-sm btn-del">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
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

</body>
</html>