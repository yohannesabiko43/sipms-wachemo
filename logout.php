<?php
session_start();

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

/* ============================================================
 * 1) Verify CSRF token — from POST or GET
 * ============================================================ */
$token = $_POST['csrf_token'] ?? $_GET['token'] ?? '';

if (!csrf_verify($token)) {

    // -------- No valid token → show "Confirm logout" page --------
    $fresh_token = csrf_token();
    ?>
    <!DOCTYPE html>
    <html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Confirm Logout — SIPMS</title>
        <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
        <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
        <style>
            body {
                margin: 0; min-height: 100dvh;
                background: #F7F8FA;
                font-family: 'Segoe UI', system-ui, sans-serif;
                display: flex; align-items: center; justify-content: center;
                padding: 20px;
            }
            .confirm-card {
                background: #fff; border-radius: 16px;
                max-width: 440px; width: 100%;
                padding: 36px 32px;
                box-shadow: 0 12px 40px rgba(27,58,92,0.10);
                text-align: center;
            }
            .confirm-icon {
                width: 72px; height: 72px;
                border-radius: 50%;
                background: #FFF4DB; color: #D4A017;
                display: flex; align-items: center; justify-content: center;
                font-size: 34px;
                margin: 0 auto 18px;
            }
            .confirm-card h3 {
                color: #1B3A5C; font-weight: 700;
                font-size: 20px; margin-bottom: 8px;
            }
            .confirm-card p {
                color: #6B7280; font-size: 14px;
                margin-bottom: 24px; line-height: 1.55;
            }
            .btn-logout {
                background: #dc3545; color: #fff; border: none;
                padding: 14px 24px; border-radius: 10px;
                font-weight: 600; font-size: 15px;
                width: 100%; margin-bottom: 10px;
                transition: background 0.2s;
            }
            .btn-logout:hover { background: #b02a37; color: #fff; }
            .btn-cancel {
                background: #fff; color: #4B5563;
                border: 1.5px solid #E5E7EB;
                padding: 14px 24px; border-radius: 10px;
                font-weight: 600; font-size: 15px;
                width: 100%; text-decoration: none;
                display: inline-block;
                transition: background 0.2s;
            }
            .btn-cancel:hover { background: #F4F5F7; color: #374151; }
        </style>
    </head>
    <body>
        <div class="confirm-card">
            <div class="confirm-icon"><i class="bi bi-shield-exclamation"></i></div>
            <h3>Confirm Logout</h3>
            <p>
                For your security, please confirm that you want to log out of the SIPMS portal.
                <br><small style="color:#9CA3AF;">(This extra step protects you from being logged out by a malicious website.)</small>
            </p>
            <form method="POST" action="logout.php">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($fresh_token); ?>">
                <button type="submit" class="btn-logout">
                    <i class="bi bi-box-arrow-right"></i> Yes, log me out
                </button>
            </form>
            <a href="dashboard.php" class="btn-cancel">Cancel</a>
        </div>
    </body>
    </html>
    <?php
    exit;
}

/* ============================================================
 * 2) Valid token → record LOGOUT in audit trail
 * ============================================================ */
if (isset($_SESSION['user_id'])) {
    try {
        $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, ip_address, user_agent) VALUES (?, 'LOGOUT', ?, ?)");
        $log->execute([
            $_SESSION['user_id'],
            $_SERVER['REMOTE_ADDR'] ?? null,
            $_SERVER['HTTP_USER_AGENT'] ?? null,
        ]);
    } catch (Exception $e) { /* silent — never block logout */ }
}

/* ============================================================
 * 3) Clear session + cookie + destroy
 * ============================================================ */
$_SESSION = [];

if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params["path"],
        $params["domain"],
        $params["secure"],
        $params["httponly"]
    );
}

session_destroy();

header('Location: login.php');
exit;