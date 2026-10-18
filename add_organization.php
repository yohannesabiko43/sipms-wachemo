<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if ($_SESSION['role'] !== 'industrial_linkage') {
    header('Location: dashboard.php');
    exit;
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

$user_id   = (int)$_SESSION['user_id'];
$full_name = $_SESSION['full_name'];

$message = '';
$message_type = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // ---------- CSRF CHECK ----------
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        $message = 'Security check failed. Please refresh the page and try again.';
        $message_type = 'error';
    } else {

        $org_name    = trim($_POST['org_name'] ?? '');
        $org_address = trim($_POST['org_address'] ?? '');
        $sector      = trim($_POST['sector'] ?? '');

        if ($org_name === '') {
            $message = 'Organization name is required.';
            $message_type = 'error';
        } else {
            // Check duplicate
            $chk = $pdo->prepare("SELECT org_id FROM organizations WHERE org_name = ? LIMIT 1");
            $chk->execute([$org_name]);
            if ($chk->fetch()) {
                $message = 'This organization already exists.';
                $message_type = 'error';
            } else {
                $ins = $pdo->prepare("INSERT INTO organizations (org_name, org_address, sector, added_by) VALUES (?, ?, ?, ?)");
                $ins->execute([$org_name, $org_address, $sector, $user_id]);

                $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_id, target_type, ip_address) VALUES (?, 'ADD_ORGANIZATION', ?, 'organization', ?)");
                $log->execute([$user_id, (int)$pdo->lastInsertId(), $_SERVER['REMOTE_ADDR'] ?? null]);

                $message = "Organization '$org_name' added successfully.";
                $message_type = 'success';
            }
        }
    }
}

$orgs = $pdo->query("
    SELECT o.*, u.full_name AS added_by_name
    FROM organizations o
    LEFT JOIN users u ON u.user_id = o.added_by
    ORDER BY o.org_id DESC
")->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Add Organization — SIPMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <?php echo notification_css(); ?>
    <style>
        :root { --wcu-navy: #1B3A5C; --wcu-navy-dark: #12283F; --wcu-gold: #D4A017; --wcu-bg: #F7F8FA; --wcu-border: #E5E7EB; }
        body { margin: 0; min-height: 100dvh; background: var(--wcu-bg); font-family: 'Segoe UI', system-ui, sans-serif; }
        .topbar { background: var(--wcu-navy); color: #fff; padding: 12px 0; border-bottom: 3px solid var(--wcu-gold); }
        .topbar-inner { max-width: 1000px; margin: 0 auto; padding: 0 20px; display: flex; align-items: center; gap: 14px; }
        .topbar img { height: 44px; width: 44px; object-fit: contain; background: #fff; border-radius: 4px; padding: 3px; }
        .topbar-title { font-size: 15px; font-weight: 600; }
        .topbar-sub { font-size: 12px; opacity: 0.85; }
        .topbar-right { margin-left: auto; display: flex; gap: 10px; align-items: center; font-size: 13px; }
        .topbar-right a { color: #fff; text-decoration: none; border: 1px solid rgba(255,255,255,0.4); padding: 6px 14px; border-radius: 6px; }
        .topbar-right a:hover { background: rgba(255,255,255,0.1); }

        .container-main { max-width: 1000px; margin: 30px auto; padding: 0 20px; }
        .page-title { color: var(--wcu-navy); font-weight: 700; font-size: 22px; margin-bottom: 4px; }
        .page-sub { color: #6B7280; font-size: 14px; margin-bottom: 24px; }

        .form-card { background: #fff; border-radius: 12px; padding: 28px; box-shadow: 0 8px 30px rgba(27,58,92,0.06); margin-bottom: 24px; }
        .form-label { font-size: 13px; font-weight: 600; color: #2B3A4A; margin-bottom: 6px; }
        .form-label .req { color: #B42318; }
        .form-control { font-size: 15px; padding: 11px 14px; border: 1.5px solid var(--wcu-border); border-radius: 8px; }
        .form-control:focus { border-color: var(--wcu-navy); box-shadow: 0 0 0 4px rgba(27,58,92,0.08); }

        .btn-submit {
            background: var(--wcu-navy); color: #fff; border: none;
            padding: 13px 26px; border-radius: 10px; font-weight: 600; font-size: 15px;
            min-height: 50px; display: inline-flex; align-items: center; gap: 8px;
        }
        .btn-submit:hover { background: var(--wcu-navy-dark); color: #fff; }
        .btn-back {
            background: #fff; color: var(--wcu-navy);
            border: 1.5px solid var(--wcu-border); padding: 13px 22px;
            border-radius: 10px; font-weight: 600; text-decoration: none;
            display: inline-block; min-height: 50px; line-height: 22px;
        }
        .btn-back:hover { background: #F4F5F7; color: var(--wcu-navy); }

        .table { font-size: 14px; margin-bottom: 0; }
        .table th { font-size: 12px; text-transform: uppercase; letter-spacing: 0.4px; color: #6B7280; border-bottom: 2px solid var(--wcu-border); font-weight: 600; }
        .table td { vertical-align: middle; }

        .empty { text-align: center; padding: 30px; color: #9CA3AF; font-size: 14px; }

        @media (max-width: 700px) {
            .topbar-title { font-size: 13px; }
            .topbar-sub { display: none; }
            .form-card { padding: 22px 18px; }
        }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University — SIPMS</div>
            <div class="topbar-sub">Add Organization</div>
        </div>
        <div class="topbar-right">
            <a href="industrial.php"><i class="bi bi-arrow-left"></i> Back</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">

    <div class="page-title">Internship Organizations</div>
    <div class="page-sub">Add and manage organizations where students complete internships.</div>

    <?php if ($message): ?>
        <div class="alert <?php echo $message_type === 'success' ? 'alert-success' : 'alert-danger'; ?>" style="font-size:14px;">
            <?php echo htmlspecialchars($message); ?>
        </div>
    <?php endif; ?>

    <div class="form-card">
        <h5 style="color:var(--wcu-navy);font-weight:600;margin-bottom:20px;padding-bottom:12px;border-bottom:1px solid var(--wcu-border);">
            <i class="bi bi-plus-circle"></i> Add New Organization
        </h5>
        <form method="POST" action="add_organization.php">
            <?php echo csrf_field(); ?>
            <div class="row">
                <div class="col-md-6 mb-3">
                    <label class="form-label">Organization Name <span class="req">*</span></label>
                    <input type="text" name="org_name" class="form-control" required
                           placeholder="e.g., Hadiya Zone Government Office">
                </div>
                <div class="col-md-6 mb-3">
                    <label class="form-label">Address</label>
                    <input type="text" name="org_address" class="form-control"
                           placeholder="e.g., Hadiya, Hossana">
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label">Sector</label>
                <input type="text" name="sector" class="form-control"
                       placeholder="e.g., Government, Telecom, Banking, Software">
            </div>
            <button type="submit" class="btn-submit">
                <i class="bi bi-check-circle"></i> Save Organization
            </button>
            <a href="industrial.php" class="btn-back" style="margin-left:8px;">Cancel</a>
        </form>
    </div>

    <div class="form-card">
        <h5 style="color:var(--wcu-navy);font-weight:600;margin-bottom:20px;padding-bottom:12px;border-bottom:1px solid var(--wcu-border);">
            <i class="bi bi-list-ul"></i> Registered Organizations (<?php echo count($orgs); ?>)
        </h5>

        <?php if (empty($orgs)): ?>
            <div class="empty">No organizations registered yet.</div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Organization</th>
                            <th>Address</th>
                            <th>Sector</th>
                            <th>Added By</th>
                            <th>Added</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($orgs as $o): ?>
                            <tr>
                                <td>#<?php echo (int)$o['org_id']; ?></td>
                                <td><strong><?php echo htmlspecialchars($o['org_name']); ?></strong></td>
                                <td><?php echo htmlspecialchars($o['org_address'] ?: '—'); ?></td>
                                <td><?php echo htmlspecialchars($o['sector'] ?: '—'); ?></td>
                                <td><?php echo htmlspecialchars($o['added_by_name'] ?? '—'); ?></td>
                                <td style="font-size:12px;"><?php echo htmlspecialchars($o['added_at']); ?></td>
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