<?php
// SIPMS — Home Page
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$is_logged_in = isset($_SESSION['user_id']);
$session_user_name = $_SESSION['full_name'] ?? '';
$session_user_role = $_SESSION['role'] ?? '';

// Live stats
try {
    $total_students = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'student' AND account_status = 'active'")->fetchColumn();
    $total_batches  = (int)$pdo->query("SELECT COUNT(*) FROM payment_batches")->fetchColumn();
    $total_paid     = (int)$pdo->query("SELECT COUNT(*) FROM telebirr_transactions WHERE status = 'completed'")->fetchColumn();
    $total_orgs     = (int)$pdo->query("SELECT COUNT(*) FROM organizations")->fetchColumn();
    $total_submissions = (int)$pdo->query("SELECT COUNT(*) FROM internship_returns")->fetchColumn();

    $last_activity_row = $pdo->query("SELECT MAX(timestamp) AS last_ts FROM audit_logs")->fetch();
    $last_activity_ts  = $last_activity_row['last_ts'] ?? null;
} catch (Exception $e) {
    $total_students = $total_batches = $total_paid = $total_orgs = $total_submissions = 0;
    $last_activity_ts = null;
}

// "Last activity" human string
if ($last_activity_ts) {
    $diff = max(0, time() - strtotime($last_activity_ts));
    if ($diff < 60)         $last_activity_str = 'just now';
    elseif ($diff < 3600)   $last_activity_str = floor($diff / 60) . ' min ago';
    elseif ($diff < 86400)  $last_activity_str = floor($diff / 3600) . ' hr ago';
    else                    $last_activity_str = floor($diff / 86400) . ' d ago';
} else {
    $last_activity_str = 'no activity yet';
}

// ============ PUBLIC STATUS LOOKUP ============
$lookup_result = null;
$lookup_error  = '';
$lookup_id     = '';

// Clear button
if (isset($_GET['clear']) && $_GET['clear'] === '1') {
    unset($_SESSION['lookup_result'], $_SESSION['lookup_id'], $_SESSION['lookup_error']);
}

// Load stored result (survives page refresh)
if (isset($_SESSION['lookup_result'])) {
    $lookup_result = $_SESSION['lookup_result'];
    $lookup_id     = $_SESSION['lookup_id'] ?? '';
}
if (isset($_SESSION['lookup_error'])) {
    $lookup_error = $_SESSION['lookup_error'];
    $lookup_id    = $_SESSION['lookup_id'] ?? '';
}

// Handle new lookup
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['lookup_institution_id'])) {

    // ---------- CSRF CHECK ----------
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        unset($_SESSION['lookup_result'], $_SESSION['lookup_id']);
        $_SESSION['lookup_error'] = 'Security check failed. Please refresh the page and try again.';
    } else {

        $lookup_id = trim($_POST['lookup_institution_id'] ?? '');

        unset($_SESSION['lookup_result'], $_SESSION['lookup_error']);
        $_SESSION['lookup_id'] = $lookup_id;

        if ($lookup_id === '') {
            $_SESSION['lookup_error'] = 'Please enter your student ID.';
        } else {
            try {
                $s = $pdo->prepare("SELECT user_id, full_name, account_status FROM users WHERE institution_id = ? AND role = 'student' LIMIT 1");
                $s->execute([$lookup_id]);
                $stu = $s->fetch();

                if (!$stu) {
                    $_SESSION['lookup_error'] = 'No student found with that ID in the system.';
                } elseif ($stu['account_status'] !== 'active') {
                    $_SESSION['lookup_error'] = 'Your account is ' . $stu['account_status'] . '. Contact the CS Department.';
                } else {
                    $r = $pdo->prepare("SELECT return_id, submitted_at FROM internship_returns WHERE student_id = ? ORDER BY return_id DESC LIMIT 1");
                    $r->execute([$stu['user_id']]);
                    $ret = $r->fetch();

                    $letter_row = $pdo->prepare("SELECT letter_id FROM completion_letters WHERE student_id = ? ORDER BY letter_id DESC LIMIT 1");
                    $letter_row->execute([$stu['user_id']]);
                    $letter = $letter_row->fetch();

                    $req_row = $pdo->prepare("SELECT request_id, status FROM payment_requests WHERE student_id = ? ORDER BY request_id DESC LIMIT 1");
                    $req_row->execute([$stu['user_id']]);
                    $req = $req_row->fetch();

                    $status_key = 'not_submitted';
                    if ($req && !empty($req['status'])) $status_key = $req['status'];
                    elseif ($ret) $status_key = 'submitted';

                    $labels = [
                        'not_submitted'       => ['Not Submitted', '#9CA3AF'],
                        'submitted'           => ['Return Form Submitted', '#6B7280'],
                        'pending_department'  => ['Pending Department', '#2563EB'],
                        'pending_college'     => ['Pending College Office', '#D4A017'],
                        'pending_academic_vp' => ['Pending Academic VP', '#2563EB'],
                        'pending_admin_vp'    => ['Pending Admin VP', '#2563EB'],
                        'pending_industrial'  => ['Pending Industrial Linkage', '#EA580C'],
                        'pending_finance'     => ['Pending Finance Office', '#7C3AED'],
                        'paid'                => ['Paid', '#198754'],
                        'rejected'            => ['Rejected', '#dc3545'],
                    ];
                    $status_label = $labels[$status_key][0] ?? ucfirst(str_replace('_', ' ', $status_key));
                    $status_color = $labels[$status_key][1] ?? '#6B7280';

                    $_SESSION['lookup_result'] = [
                        'name'         => $stu['full_name'],
                        'status_key'   => $status_key,
                        'status_label' => $status_label,
                        'status_color' => $status_color,
                        'has_return'   => (bool)$ret,
                        'has_letter'   => (bool)$letter,
                        'submitted_at' => $ret['submitted_at'] ?? null,
                    ];
                    $_SESSION['lookup_id'] = $lookup_id;
                }
            } catch (Exception $e) {
                $_SESSION['lookup_error'] = 'Something went wrong. Please try again.';
            }
        }
    }

    header('Location: index.php#track');
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>SIPMS — Student Internship Payment Management System | Wachemo University</title>
    <meta name="description" content="Official internship payment portal for Wachemo University Computer Science students. Track your payment status, upload completion letters, and receive payments digitally.">
    <meta name="keywords" content="SIPMS, Wachemo University, internship payment, student portal, WCU, Ethiopia">
    <meta name="author" content="Wachemo University — Department of Computer Science">

    <meta property="og:type" content="website">
    <meta property="og:title" content="SIPMS — Wachemo University Internship Payment Portal">
    <meta property="og:description" content="Submit your internship return, upload your completion letter, and track your payment — all in one place.">
    <meta property="og:image" content="assets/images/wcu-logo.png">
    <meta property="og:site_name" content="Wachemo University SIPMS">
    <meta name="twitter:card" content="summary_large_image">

    <link rel="icon" type="image/png" href="assets/images/wcu-logo.png">
    <link rel="apple-touch-icon" href="assets/images/wcu-logo.png">

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <?php echo notification_css(); ?>
    <style>
        :root {
            --wcu-navy: #1B3A5C;
            --wcu-navy-dark: #12283F;
            --wcu-gold: #D4A017;
            --wcu-bg: #F7F8FA;
            --wcu-border: #E5E7EB;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            background: var(--wcu-bg);
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
            color: #1A1A1A;
        }

        /* ===== HEADER ===== */
        .topbar {
            background: var(--wcu-navy);
            color: #fff;
            padding: 14px 0;
            border-bottom: 3px solid var(--wcu-gold);
        }
        .topbar-inner {
            max-width: 1200px; margin: 0 auto; padding: 0 20px;
            display: flex; align-items: center; gap: 14px;
        }
        .topbar img {
            height: 46px; width: 46px; object-fit: contain;
            background: #fff; border-radius: 6px; padding: 3px;
        }
        .topbar-title { font-size: 16px; font-weight: 700; line-height: 1.15; }
        .topbar-sub { font-size: 12px; opacity: 0.85; }
        .topbar-right { margin-left: auto; display: flex; gap: 10px; align-items: center; }
        .topbar-right a {
            color: #fff; text-decoration: none;
            border: 1px solid rgba(255,255,255,0.4);
            padding: 8px 18px; border-radius: 8px;
            font-size: 14px; font-weight: 600;
            transition: background 0.15s;
        }
        .topbar-right a:hover { background: rgba(255,255,255,0.12); }
        .topbar-right a.primary {
            background: var(--wcu-gold); border-color: var(--wcu-gold); color: #fff;
        }
        .topbar-right a.primary:hover { background: #B8860B; border-color: #B8860B; }
        .topbar-user {
            font-size: 13px;
            opacity: 0.9;
            margin-right: 6px;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        /* ===== HERO ===== */
        .hero {
            background: linear-gradient(135deg, var(--wcu-navy) 0%, var(--wcu-navy-dark) 100%);
            color: #fff;
            padding: 80px 20px 90px;
            position: relative;
            overflow: hidden;
        }
        .hero::after {
            content: "";
            position: absolute;
            width: 600px; height: 600px;
            border-radius: 50%;
            background: rgba(212, 160, 23, 0.06);
            top: -200px; right: -200px;
        }
        .hero-inner { max-width: 900px; margin: 0 auto; text-align: center; position: relative; z-index: 1; }
        .hero-tag {
            display: inline-block;
            background: rgba(255,255,255,0.1);
            border: 1px solid rgba(255,255,255,0.2);
            color: #fff;
            padding: 6px 16px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
            letter-spacing: 0.5px;
            text-transform: uppercase;
            margin-bottom: 22px;
        }
        .hero h1 {
            font-size: clamp(28px, 5vw, 44px);
            font-weight: 800;
            line-height: 1.15;
            margin-bottom: 20px;
        }
        .hero h1 .accent { color: var(--wcu-gold); }
        .hero p {
            font-size: clamp(15px, 2vw, 17px);
            opacity: 0.9;
            line-height: 1.6;
            max-width: 700px;
            margin: 0 auto 20px;
        }
        .hero-status {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: 13px;
            color: rgba(255,255,255,0.85);
            background: rgba(255,255,255,0.06);
            border: 1px solid rgba(255,255,255,0.12);
            padding: 6px 14px;
            border-radius: 20px;
            margin-bottom: 28px;
        }
        .hero-status .dot {
            width: 8px; height: 8px;
            background: #22C55E;
            border-radius: 50%;
            box-shadow: 0 0 0 3px rgba(34,197,94,0.25);
            animation: livePulse 2s ease-in-out infinite;
        }
        @keyframes livePulse {
            0%, 100% { box-shadow: 0 0 0 3px rgba(34,197,94,0.25); }
            50%      { box-shadow: 0 0 0 7px rgba(34,197,94,0.05); }
        }
        .hero-actions {
            display: flex;
            gap: 12px;
            justify-content: center;
            flex-wrap: wrap;
        }
        .btn-hero {
            padding: 14px 32px;
            border-radius: 10px;
            font-weight: 700;
            font-size: 15px;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: all 0.2s;
            min-height: 52px;
        }
        .btn-hero-primary {
            background: var(--wcu-gold);
            color: #fff;
        }
        .btn-hero-primary:hover { background: #B8860B; color: #fff; transform: translateY(-2px); }
        .btn-hero-outline {
            background: transparent;
            color: #fff;
            border: 2px solid rgba(255,255,255,0.5);
        }
        .btn-hero-outline:hover { background: rgba(255,255,255,0.1); border-color: #fff; color: #fff; }

        /* ===== STATS BAR ===== */
        .stats-bar {
            max-width: 1100px;
            margin: -50px auto 0;
            padding: 0 20px;
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 16px;
            position: relative;
            z-index: 2;
        }
        .stat-box {
            background: #fff;
            border-radius: 12px;
            padding: 24px 20px;
            box-shadow: 0 12px 40px rgba(27,58,92,0.08);
            text-align: center;
            border-top: 4px solid var(--wcu-gold);
        }
        .stat-box .num {
            font-size: clamp(24px, 3.5vw, 34px);
            font-weight: 800;
            color: var(--wcu-navy);
            line-height: 1;
        }
        .stat-box .lbl {
            font-size: 12px;
            color: #6B7280;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            font-weight: 600;
            margin-top: 8px;
        }

        /* ===== SECTIONS ===== */
        .section { padding: 70px 20px; }
        .section-inner { max-width: 1100px; margin: 0 auto; }
        .section-title {
            text-align: center;
            color: var(--wcu-navy);
            font-size: clamp(22px, 3.5vw, 30px);
            font-weight: 800;
            margin-bottom: 12px;
        }
        .section-sub {
            text-align: center;
            color: #6B7280;
            font-size: 15px;
            max-width: 640px;
            margin: 0 auto 48px;
            line-height: 1.6;
        }

        /* ===== TRACK STATUS BOX ===== */
        .track-section {
            background: #fff;
            padding: 60px 20px;
            border-top: 1px solid var(--wcu-border);
            border-bottom: 1px solid var(--wcu-border);
        }
        .track-card {
            max-width: 720px;
            margin: 0 auto;
            background: linear-gradient(135deg, #EEF3F9 0%, #DCE6F1 100%);
            border-radius: 16px;
            padding: 36px 32px;
            box-shadow: 0 12px 40px rgba(27,58,92,0.08);
            border: 1px solid var(--wcu-border);
        }
        .track-card h3 {
            color: var(--wcu-navy);
            font-weight: 800;
            font-size: clamp(20px, 3vw, 24px);
            margin-bottom: 6px;
            text-align: center;
        }
        .track-card .sub {
            color: #4B5563;
            font-size: 14px;
            text-align: center;
            margin-bottom: 24px;
        }
        .track-form {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }
        .track-form input {
            flex: 1;
            min-width: 200px;
            padding: 14px 16px;
            border: 1.5px solid var(--wcu-border);
            border-radius: 10px;
            background: #fff;
            font-size: 15px;
            outline: none;
            transition: border-color 0.2s, box-shadow 0.2s;
        }
        .track-form input:focus {
            border-color: var(--wcu-navy);
            box-shadow: 0 0 0 4px rgba(27,58,92,0.08);
        }
        .track-form button {
            background: var(--wcu-navy);
            color: #fff;
            border: none;
            padding: 14px 26px;
            border-radius: 10px;
            font-weight: 700;
            font-size: 15px;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            cursor: pointer;
            transition: background 0.15s;
            min-height: 52px;
        }
        .track-form button:hover { background: var(--wcu-navy-dark); }

        .track-clear {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 14px 22px;
            border-radius: 10px;
            border: 1.5px solid var(--wcu-border);
            background: #fff;
            color: #6B7280;
            font-weight: 600;
            font-size: 14px;
            text-decoration: none;
            min-height: 52px;
            transition: all 0.15s;
        }
        .track-clear:hover {
            background: #F4F5F7;
            color: #374151;
            border-color: #9CA3AF;
        }

        .lookup-error {
            background: #FEF2F3;
            border-left: 4px solid #dc3545;
            color: #842029;
            padding: 12px 16px;
            border-radius: 8px;
            font-size: 14px;
            margin-top: 16px;
        }
        .lookup-success {
            background: #fff;
            border: 1px solid var(--wcu-border);
            border-radius: 12px;
            padding: 20px 22px;
            margin-top: 20px;
            animation: lookupIn 0.4s ease both;
        }
        @keyframes lookupIn {
            from { opacity: 0; transform: translateY(8px); }
            to   { opacity: 1; transform: translateY(0); }
        }
        .lookup-success .name {
            color: var(--wcu-navy);
            font-weight: 700;
            font-size: 16px;
            margin-bottom: 4px;
        }
        .lookup-success .meta-line {
            font-size: 13px;
            color: #6B7280;
            margin-bottom: 12px;
        }
        .lookup-status-pill {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 8px 16px;
            border-radius: 20px;
            font-weight: 700;
            font-size: 14px;
            color: #fff;
            margin-bottom: 12px;
        }
        .lookup-checklist {
            display: flex;
            gap: 20px;
            flex-wrap: wrap;
            font-size: 13px;
            margin-top: 10px;
            padding-top: 14px;
            border-top: 1px dashed var(--wcu-border);
        }
        .lookup-checklist .item {
            display: flex;
            align-items: center;
            gap: 6px;
            color: #4B5563;
        }
        .lookup-checklist .item.ok i { color: #198754; }
        .lookup-checklist .item.pending i { color: #D4A017; }
        .lookup-hint {
            font-size: 12px;
            color: #6B7280;
            margin-top: 14px;
            text-align: center;
        }
        .lookup-hint a {
            color: var(--wcu-navy);
            font-weight: 700;
            text-decoration: none;
        }
        .lookup-hint a:hover { text-decoration: underline; }

        /* ===== WORKFLOW STRIP ===== */
        .workflow-strip {
            background: #fff;
            padding: 60px 20px;
        }
        .workflow-inner { max-width: 1200px; margin: 0 auto; }
        .workflow-line {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 8px;
            flex-wrap: nowrap;
            overflow-x: auto;
            padding: 20px 0;
            scrollbar-width: thin;
        }
        .workflow-node {
            flex: 1 0 120px;
            min-width: 120px;
            text-align: center;
            position: relative;
        }
        .workflow-node .circle {
            width: 56px; height: 56px;
            margin: 0 auto 12px;
            background: #fff;
            border: 2px solid var(--wcu-border);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 22px;
            color: var(--wcu-navy);
            position: relative;
            z-index: 2;
            transition: all 0.25s;
        }
        .workflow-node:hover .circle {
            border-color: var(--wcu-gold);
            transform: translateY(-4px);
            box-shadow: 0 8px 20px rgba(27,58,92,0.1);
        }
        .workflow-node .label {
            font-size: 12.5px;
            font-weight: 700;
            color: var(--wcu-navy);
            line-height: 1.3;
            margin-bottom: 2px;
        }
        .workflow-node .order {
            font-size: 10px;
            color: #9CA3AF;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            font-weight: 600;
        }
        .workflow-node:not(:last-child)::after {
            content: "";
            position: absolute;
            top: 27px;
            left: calc(50% + 34px);
            right: calc(-50% + 34px);
            height: 2px;
            background: repeating-linear-gradient(to right, var(--wcu-border) 0 6px, transparent 6px 12px);
            z-index: 1;
        }
        .workflow-node.paid-node .circle {
            background: #198754;
            color: #fff;
            border-color: #198754;
        }
        .workflow-final {
            margin-top: 24px;
            text-align: center;
            font-size: 13px;
            color: #6B7280;
        }
        .workflow-final strong { color: var(--wcu-navy); }

        /* About card */
        .about-card {
            background: #fff;
            border-radius: 14px;
            padding: 40px 44px;
            box-shadow: 0 8px 30px rgba(27,58,92,0.05);
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 40px;
            align-items: center;
        }
        .about-card h3 {
            color: var(--wcu-navy);
            font-weight: 700;
            font-size: 20px;
            margin-bottom: 14px;
        }
        .about-card p { font-size: 15px; line-height: 1.7; color: #4B5563; margin-bottom: 14px; }
        .about-card ul { list-style: none; padding: 0; margin: 0; }
        .about-card li {
            display: flex; gap: 10px;
            margin-bottom: 12px;
            font-size: 14px;
            color: #374151;
            line-height: 1.5;
        }
        .about-card li i {
            color: var(--wcu-gold);
            font-size: 18px;
            flex-shrink: 0;
            margin-top: 1px;
        }
        .about-visual {
            background: linear-gradient(135deg, #EEF3F9 0%, #DCE6F1 100%);
            border-radius: 14px;
            padding: 32px;
            text-align: center;
        }
        .about-visual .big-icon {
            width: 100px; height: 100px;
            background: #fff;
            color: var(--wcu-navy);
            border-radius: 24px;
            display: flex; align-items: center; justify-content: center;
            font-size: 48px;
            margin: 0 auto 20px;
            box-shadow: 0 10px 30px rgba(27,58,92,0.1);
        }
        .about-visual p { font-size: 14px; color: var(--wcu-navy); font-weight: 600; margin: 0; }

        /* Features */
        .features { background: #fff; }
        .feature-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
            gap: 20px;
        }
        .feature-card {
            background: #F7F8FA;
            border: 1px solid var(--wcu-border);
            border-radius: 14px;
            padding: 28px 24px;
            transition: all 0.2s;
        }
        .feature-card:hover {
            border-color: var(--wcu-gold);
            transform: translateY(-4px);
            box-shadow: 0 12px 30px rgba(27,58,92,0.08);
        }
        .feature-card .icon {
            width: 52px; height: 52px;
            background: #fff;
            color: var(--wcu-navy);
            border-radius: 12px;
            display: flex; align-items: center; justify-content: center;
            font-size: 24px;
            margin-bottom: 16px;
            border: 1px solid var(--wcu-border);
        }
        .feature-card h4 {
            color: var(--wcu-navy);
            font-size: 16px;
            font-weight: 700;
            margin-bottom: 8px;
        }
        .feature-card p { font-size: 13px; color: #6B7280; line-height: 1.6; margin: 0; }

        /* How It Works */
        .how { background: #F7F8FA; }
        .steps {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
            gap: 24px;
            position: relative;
        }
        .step-box {
            background: #fff;
            border-radius: 14px;
            padding: 32px 24px;
            text-align: center;
            box-shadow: 0 8px 30px rgba(27,58,92,0.05);
            position: relative;
        }
        .step-box .step-num {
            width: 44px; height: 44px;
            background: var(--wcu-navy);
            color: #fff;
            border-radius: 50%;
            display: flex; align-items: center; justify-content: center;
            font-size: 18px; font-weight: 800;
            margin: 0 auto 16px;
        }
        .step-box h4 {
            color: var(--wcu-navy);
            font-size: 16px;
            font-weight: 700;
            margin-bottom: 8px;
        }
        .step-box p { font-size: 13px; color: #6B7280; line-height: 1.6; margin: 0; }

        /* FAQ */
        .faq { background: #fff; }
        .faq-list { max-width: 800px; margin: 0 auto; }
        .faq-item {
            background: #F7F8FA;
            border: 1px solid var(--wcu-border);
            border-radius: 12px;
            margin-bottom: 12px;
            overflow: hidden;
            transition: border-color 0.2s;
        }
        .faq-item:hover { border-color: var(--wcu-gold); }
        .faq-item input { display: none; }
        .faq-item label {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 18px 22px;
            font-weight: 700;
            font-size: 15px;
            color: var(--wcu-navy);
            cursor: pointer;
            user-select: none;
        }
        .faq-item label .chev {
            margin-left: auto;
            font-size: 16px;
            transition: transform 0.25s;
            color: var(--wcu-gold);
        }
        .faq-item input:checked + label .chev { transform: rotate(180deg); }
        .faq-item .answer {
            max-height: 0;
            overflow: hidden;
            transition: max-height 0.35s ease, padding 0.35s ease;
            font-size: 14px;
            line-height: 1.7;
            color: #4B5563;
            padding: 0 22px;
        }
        .faq-item input:checked ~ .answer {
            max-height: 400px;
            padding: 0 22px 20px;
        }

        /* For Staff banner */
        .staff-banner {
            background: linear-gradient(135deg, var(--wcu-navy) 0%, var(--wcu-navy-dark) 100%);
            color: #fff;
            padding: 28px 24px;
            border-radius: 14px;
            max-width: 1100px;
            margin: 0 auto;
            display: flex;
            align-items: center;
            gap: 20px;
            flex-wrap: wrap;
            box-shadow: 0 12px 32px rgba(27,58,92,0.12);
        }
        .staff-banner .sico {
            width: 56px; height: 56px;
            background: rgba(255,255,255,0.1);
            border: 1px solid rgba(255,255,255,0.15);
            border-radius: 14px;
            display: flex; align-items: center; justify-content: center;
            font-size: 26px;
            color: var(--wcu-gold);
            flex-shrink: 0;
        }
        .staff-banner .scontent { flex: 1; min-width: 220px; }
        .staff-banner h4 {
            color: #fff;
            font-weight: 700;
            font-size: 17px;
            margin-bottom: 4px;
        }
        .staff-banner p {
            color: rgba(255,255,255,0.85);
            font-size: 13.5px;
            line-height: 1.6;
            margin: 0;
        }
        .staff-banner .sbtn {
            background: var(--wcu-gold);
            color: #fff;
            padding: 12px 22px;
            border-radius: 10px;
            font-weight: 700;
            font-size: 14px;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            white-space: nowrap;
            transition: background 0.15s;
        }
        .staff-banner .sbtn:hover { background: #B8860B; }

        /* Contact / Help */
        .contact {
            background: #fff;
            padding: 50px 20px;
            border-top: 1px solid var(--wcu-border);
            border-bottom: 1px solid var(--wcu-border);
        }
        .contact-inner {
            max-width: 900px;
            margin: 0 auto;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 20px;
            flex-wrap: wrap;
        }
        .contact-inner h4 {
            color: var(--wcu-navy);
            font-weight: 700;
            font-size: 18px;
            margin-bottom: 6px;
        }
        .contact-inner p { font-size: 14px; color: #6B7280; margin: 0; line-height: 1.7; }
        .contact-inner p a {
            color: var(--wcu-navy); font-weight: 600; text-decoration: none;
        }
        .contact-inner p a:hover { text-decoration: underline; }

        /* ===== FOOTER ===== */
        .site-footer {
            background: var(--wcu-navy-dark);
            color: #fff;
            padding: 60px 20px 24px;
            position: relative;
        }
        .site-footer::before {
            content: "";
            position: absolute;
            top: 0; left: 0; right: 0;
            height: 3px;
            background: linear-gradient(90deg, var(--wcu-gold) 0%, #B8860B 50%, var(--wcu-gold) 100%);
        }
        .footer-inner {
            max-width: 1150px;
            margin: 0 auto;
            display: grid;
            grid-template-columns: 1.5fr 1fr 1.3fr 1.3fr;
            gap: 40px;
        }
        .footer-brand {
            display: flex;
            align-items: center;
            gap: 14px;
            margin-bottom: 18px;
        }
        .footer-brand img {
            height: 50px;
            width: 50px;
            object-fit: contain;
            background: #fff;
            border-radius: 10px;
            padding: 5px;
            flex-shrink: 0;
        }
        .footer-brand .name {
            font-size: 15px;
            font-weight: 700;
            line-height: 1.2;
        }
        .footer-brand .sub {
            font-size: 11px;
            opacity: 0.7;
            margin-top: 3px;
            letter-spacing: 0.4px;
        }
        .footer-col h5 {
            font-size: 12px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 1px;
            color: var(--wcu-gold);
            margin-bottom: 18px;
            padding-bottom: 10px;
            border-bottom: 1px solid rgba(212,160,23,0.25);
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .footer-col h5 i { font-size: 13px; }
        .footer-col > p {
            font-size: 13px;
            color: rgba(255,255,255,0.75);
            line-height: 1.75;
            margin-bottom: 10px;
        }
        .footer-col > a {
            font-size: 13.5px;
            color: rgba(255,255,255,0.78);
            line-height: 1.8;
            text-decoration: none;
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 4px 0;
            transition: color 0.15s, transform 0.15s;
        }
        .footer-col > a:hover {
            color: var(--wcu-gold);
            transform: translateX(3px);
        }
        .footer-col > a i {
            font-size: 12px;
            opacity: 0.6;
        }
        .footer-contact-item {
            display: flex;
            gap: 12px;
            align-items: flex-start;
            margin-bottom: 12px;
            font-size: 13px;
            color: rgba(255,255,255,0.82);
            line-height: 1.5;
        }
        .footer-contact-item i {
            color: var(--wcu-gold);
            font-size: 15px;
            margin-top: 3px;
            flex-shrink: 0;
            width: 18px;
            text-align: center;
        }
        .footer-contact-item a,
        .footer-contact-item span {
            color: rgba(255,255,255,0.82);
            text-decoration: none;
            transition: color 0.15s;
            word-break: break-word;
        }
        .footer-contact-item a:hover { color: var(--wcu-gold); }
        .footer-socials {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
            margin-top: 18px;
        }
        .footer-social {
            width: 42px;
            height: 42px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: rgba(255,255,255,0.06);
            border: 1px solid rgba(255,255,255,0.12);
            color: #fff;
            font-size: 18px;
            text-decoration: none;
            transition: all 0.2s ease;
        }
        .footer-social:hover {
            background: var(--wcu-gold);
            border-color: var(--wcu-gold);
            color: #fff;
            transform: translateY(-3px);
            box-shadow: 0 8px 20px rgba(212,160,23,0.3);
        }
        .footer-bottom {
            max-width: 1150px;
            margin: 44px auto 0;
            padding-top: 22px;
            border-top: 1px solid rgba(255,255,255,0.1);
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 16px;
            flex-wrap: wrap;
            font-size: 12.5px;
            color: rgba(255,255,255,0.55);
        }
        .footer-bottom .made-by {
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .footer-bottom .made-by i {
            color: var(--wcu-gold);
            font-size: 13px;
        }

        /* Responsive */
        @media (max-width: 900px) {
            .about-card { grid-template-columns: 1fr; padding: 30px 24px; gap: 24px; }
            .stats-bar { grid-template-columns: repeat(2, 1fr); }
            .footer-inner { grid-template-columns: 1fr 1fr; gap: 32px; }
            .workflow-line { flex-wrap: wrap; justify-content: center; }
            .workflow-node:not(:last-child)::after { display: none; }
            .workflow-node { flex: 0 0 calc(33% - 12px); min-width: 110px; }
        }
        @media (max-width: 700px) {
            .hero { padding: 60px 20px 70px; }
            .hero-actions { flex-direction: column; align-items: stretch; }
            .btn-hero { justify-content: center; }
            .topbar-title { font-size: 14px; }
            .topbar-sub { display: none; }
            .topbar-right a { padding: 6px 12px; font-size: 13px; }
            .section { padding: 50px 20px; }
            .contact-inner { text-align: center; justify-content: center; }
            .track-form { flex-direction: column; }
            .track-form button { justify-content: center; }
            .workflow-node { flex: 0 0 calc(50% - 8px); }
            .staff-banner { flex-direction: column; text-align: center; }
            .staff-banner .scontent { text-align: center; }
        }
        @media (max-width: 600px) {
            .footer-inner { grid-template-columns: 1fr; gap: 30px; }
            .footer-bottom { justify-content: center; text-align: center; flex-direction: column; }
        }
        @media (max-width: 480px) {
            .stats-bar { grid-template-columns: 1fr; }
            .workflow-node { flex: 0 0 100%; }
        }
    </style>
</head>
<body>

<!-- ============ TOP BAR ============ -->
<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="Wachemo University logo">
        <div>
            <div class="topbar-title">Wachemo University</div>
            <div class="topbar-sub">Student Internship Payment Management System</div>
        </div>
        <div class="topbar-right">
            <?php if ($is_logged_in): ?>
                <span class="topbar-user"><i class="bi bi-person-circle"></i> <?php echo htmlspecialchars($session_user_name); ?></span>
                <a href="dashboard.php" class="primary"><i class="bi bi-speedometer2"></i> Go to Dashboard</a>
            <?php else: ?>
                <a href="register.php"><i class="bi bi-person-plus"></i> Register</a>
                <a href="login.php" class="primary"><i class="bi bi-box-arrow-in-right"></i> Login</a>
            <?php endif; ?>
        </div>
    </div>
</header>

<!-- ============ HERO ============ -->
<section class="hero">
    <div class="hero-inner">
        <span class="hero-tag">Wachemo University Portal</span>
        <h1>Student Internship<br>Payment Management <span class="accent">System</span></h1>
        <p>
            A secure digital platform that automates the entire internship payment workflow —
            from student submission through six-stage approval to TeleBirr payment.
        </p>
        <div class="hero-status">
            <span class="dot"></span>
            <span>System online · Last activity: <strong><?php echo htmlspecialchars($last_activity_str); ?></strong></span>
        </div>
        <div class="hero-actions">
            <a href="register.php" class="btn-hero btn-hero-primary">
                <i class="bi bi-person-plus-fill"></i> Register as Student
            </a>
            <a href="login.php" class="btn-hero btn-hero-outline">
                <i class="bi bi-box-arrow-in-right"></i> Sign In
            </a>
        </div>
    </div>
</section>

<!-- ============ LIVE STATS ============ -->
<div class="stats-bar">
    <div class="stat-box">
        <div class="num"><?php echo number_format($total_students); ?></div>
        <div class="lbl">Active Students</div>
    </div>
    <div class="stat-box">
        <div class="num"><?php echo number_format($total_submissions); ?></div>
        <div class="lbl">Internship Returns</div>
    </div>
    <div class="stat-box">
        <div class="num"><?php echo number_format($total_batches); ?></div>
        <div class="lbl">Payment Batches</div>
    </div>
    <div class="stat-box">
        <div class="num"><?php echo number_format($total_paid); ?></div>
        <div class="lbl">Payments Completed</div>
    </div>
</div>

<!-- ============ TRACK STATUS ============ -->
<section class="track-section" id="track">
    <div class="track-card">
        <h3><i class="bi bi-search" style="color:var(--wcu-gold);"></i> Track Your Payment</h3>
        <p class="sub">Enter your Student ID to check where your payment request is right now.</p>

        <form method="POST" action="index.php#track" class="track-form" id="trackForm">
            <?php echo csrf_field(); ?>
            <input type="text" name="lookup_institution_id" placeholder="e.g. WCU1501410"
                   value="<?php echo htmlspecialchars($lookup_id); ?>"
                   autocomplete="off" required>
            <button type="submit"><i class="bi bi-search"></i> Check Status</button>
            <?php if ($lookup_result || $lookup_error): ?>
                <a href="index.php?clear=1#track" class="track-clear">
                    <i class="bi bi-x-circle"></i> Clear
                </a>
            <?php endif; ?>
        </form>

        <?php if ($lookup_error !== ''): ?>
            <div class="lookup-error">
                <i class="bi bi-exclamation-triangle-fill"></i> <?php echo htmlspecialchars($lookup_error); ?>
            </div>
        <?php endif; ?>

        <?php if ($lookup_result): ?>
            <div class="lookup-success">
                <div class="name"><i class="bi bi-person-circle"></i> <?php echo htmlspecialchars($lookup_result['name']); ?></div>
                <div class="meta-line">ID: <?php echo htmlspecialchars($lookup_id); ?></div>

                <div class="lookup-status-pill" style="background: <?php echo $lookup_result['status_color']; ?>;">
                    <i class="bi bi-circle-fill" style="font-size:8px;"></i>
                    <?php echo htmlspecialchars($lookup_result['status_label']); ?>
                </div>

                <div class="lookup-checklist">
                    <div class="item <?php echo $lookup_result['has_return'] ? 'ok' : 'pending'; ?>">
                        <i class="bi <?php echo $lookup_result['has_return'] ? 'bi-check-circle-fill' : 'bi-hourglass-split'; ?>"></i>
                        Return form <?php echo $lookup_result['has_return'] ? 'submitted' : 'not submitted'; ?>
                    </div>
                    <div class="item <?php echo $lookup_result['has_letter'] ? 'ok' : 'pending'; ?>">
                        <i class="bi <?php echo $lookup_result['has_letter'] ? 'bi-check-circle-fill' : 'bi-hourglass-split'; ?>"></i>
                        Letter <?php echo $lookup_result['has_letter'] ? 'uploaded' : 'not uploaded'; ?>
                    </div>
                </div>

                <div class="lookup-hint">
                    <a href="login.php"><i class="bi bi-box-arrow-in-right"></i> Log in</a> to see full details and history.
                </div>
            </div>
        <?php endif; ?>
    </div>
</section>

<!-- ============ WORKFLOW STRIP ============ -->
<section class="workflow-strip">
    <div class="workflow-inner">
        <h2 class="section-title">The Approval Workflow</h2>
        <p class="section-sub">
            Every payment request travels through the same six offices — digitally, transparently, and with a full audit trail.
        </p>

        <div class="workflow-line">
            <div class="workflow-node">
                <div class="circle"><i class="bi bi-people-fill"></i></div>
                <div class="label">CS Department</div>
                <div class="order">Step 1</div>
            </div>
            <div class="workflow-node">
                <div class="circle"><i class="bi bi-building"></i></div>
                <div class="label">College Office</div>
                <div class="order">Step 2</div>
            </div>
            <div class="workflow-node">
                <div class="circle"><i class="bi bi-mortarboard"></i></div>
                <div class="label">Academic VP</div>
                <div class="order">Step 3</div>
            </div>
            <div class="workflow-node">
                <div class="circle"><i class="bi bi-briefcase"></i></div>
                <div class="label">Admin VP</div>
                <div class="order">Step 4</div>
            </div>
            <div class="workflow-node">
                <div class="circle"><i class="bi bi-diagram-3"></i></div>
                <div class="label">Industrial Linkage</div>
                <div class="order">Step 5</div>
            </div>
            <div class="workflow-node">
                <div class="circle"><i class="bi bi-cash-coin"></i></div>
                <div class="label">Finance</div>
                <div class="order">Step 6</div>
            </div>
            <div class="workflow-node paid-node">
                <div class="circle"><i class="bi bi-check-lg"></i></div>
                <div class="label">Paid</div>
                <div class="order">Done</div>
            </div>
        </div>

        <div class="workflow-final">
            What used to take <strong>15–25 days</strong> of paper movement now happens in <strong>days</strong>.
        </div>
    </div>
</section>

<!-- ============ WHAT IS SIPMS ============ -->
<section class="section">
    <div class="section-inner">
        <h2 class="section-title">What is SIPMS?</h2>
        <p class="section-sub">
            A purpose-built platform for Wachemo University that replaces the slow paper-based
            internship payment process with a transparent, auditable digital workflow.
        </p>

        <div class="about-card">
            <div>
                <h3>Built for Wachemo University</h3>
                <p>
                    The previous process required a paper file to physically travel through six offices —
                    taking 15 to 25 days, with frequent document loss and no way for students to track progress.
                </p>
                <ul>
                    <li><i class="bi bi-check-circle-fill"></i> Reduces processing time from weeks to days</li>
                    <li><i class="bi bi-check-circle-fill"></i> Real-time status tracking for every student</li>
                    <li><i class="bi bi-check-circle-fill"></i> Full audit trail of every approval action</li>
                    <li><i class="bi bi-check-circle-fill"></i> Simulated TeleBirr mobile payment gateway</li>
                </ul>
            </div>
            <div class="about-visual">
                <div class="big-icon"><i class="bi bi-mortarboard-fill"></i></div>
                <p>Department of Computer Science<br>College of Engineering and Technology</p>
            </div>
        </div>
    </div>
</section>

<!-- ============ KEY FEATURES ============ -->
<section class="section features">
    <div class="section-inner">
        <h2 class="section-title">Key Features</h2>
        <p class="section-sub">
            Everything needed to manage internship payments end-to-end, securely and transparently.
        </p>

        <div class="feature-grid">
            <div class="feature-card">
                <div class="icon"><i class="bi bi-diagram-3-fill"></i></div>
                <h4>Six-Stage Approval Workflow</h4>
                <p>A sequential digital approval chain across CS Department, College, VP Offices, Industrial Linkage, and Finance.</p>
            </div>
            <div class="feature-card">
                <div class="icon"><i class="bi bi-graph-up-arrow"></i></div>
                <h4>Real-Time Status Tracking</h4>
                <p>Students see exactly where their payment request is at any moment — with a full timestamped history.</p>
            </div>
            <div class="feature-card">
                <div class="icon"><i class="bi bi-phone-fill"></i></div>
                <h4>Simulated TeleBirr Payment</h4>
                <p>Confirm, PIN, OTP, and receipt — demonstrating modern mobile money integration end-to-end.</p>
            </div>
            <div class="feature-card">
                <div class="icon"><i class="bi bi-shield-lock-fill"></i></div>
                <h4>Enterprise-Grade Security</h4>
                <p>Bcrypt password hashing, prepared statements, role-based access, and complete audit logging.</p>
            </div>
            <div class="feature-card">
                <div class="icon"><i class="bi bi-bell-fill"></i></div>
                <h4>Smart Notifications</h4>
                <p>Role-based alerts keep every office, administrator, and student informed of relevant events.</p>
            </div>
            <div class="feature-card">
                <div class="icon"><i class="bi bi-file-earmark-bar-graph-fill"></i></div>
                <h4>Reports &amp; Analytics</h4>
                <p>Export payment summaries to Excel or PDF — with automatic totals and filters by batch or student.</p>
            </div>
        </div>
    </div>
</section>

<!-- ============ HOW IT WORKS ============ -->
<section class="section how">
    <div class="section-inner">
        <h2 class="section-title">How It Works</h2>
        <p class="section-sub">
            From internship completion to payment — three simple stages that replace a 25-day manual process.
        </p>

        <div class="steps">
            <div class="step-box">
                <div class="step-num">1</div>
                <h4>Submit</h4>
                <p>The student logs in, submits their internship return form, and uploads the official completion letter.</p>
            </div>
            <div class="step-box">
                <div class="step-num">2</div>
                <h4>Approve</h4>
                <p>The request passes through a digital approval chain — College, VP Offices, Industrial Linkage, and Finance.</p>
            </div>
            <div class="step-box">
                <div class="step-num">3</div>
                <h4>Get Paid</h4>
                <p>Finance processes the payment via simulated TeleBirr and the student receives a unique transaction reference.</p>
            </div>
        </div>
    </div>
</section>

<!-- ============ FAQ ============ -->
<section class="section faq">
    <div class="section-inner">
        <h2 class="section-title">Frequently Asked Questions</h2>
        <p class="section-sub">
            Quick answers to the questions every internship student asks.
        </p>

        <div class="faq-list">
            <div class="faq-item">
                <input type="checkbox" id="faq1">
                <label for="faq1">
                    <i class="bi bi-question-circle-fill" style="color:var(--wcu-gold);"></i>
                    Who is eligible for internship payment?
                    <i class="bi bi-chevron-down chev"></i>
                </label>
                <div class="answer">
                    Only 3rd-year and 4th-year first-semester Computer Science students who have completed their internship and submitted the required documents are eligible.
                </div>
            </div>

            <div class="faq-item">
                <input type="checkbox" id="faq2">
                <label for="faq2">
                    <i class="bi bi-question-circle-fill" style="color:var(--wcu-gold);"></i>
                    What documents do I need to submit?
                    <i class="bi bi-chevron-down chev"></i>
                </label>
                <div class="answer">
                    Two things: (1) the Internship Return Form with your organization details and dates, and (2) a scanned completion letter from the organization, uploaded as PDF, JPG, or PNG (max 5 MB).
                </div>
            </div>

            <div class="faq-item">
                <input type="checkbox" id="faq3">
                <label for="faq3">
                    <i class="bi bi-question-circle-fill" style="color:var(--wcu-gold);"></i>
                    How long does the payment process take?
                    <i class="bi bi-chevron-down chev"></i>
                </label>
                <div class="answer">
                    Once you upload your completion letter and the CS Department creates a payment batch, the request moves through six offices. Each office reviews and forwards within a few working days — much faster than the previous 15–25 day paper process.
                </div>
            </div>

            <div class="faq-item">
                <input type="checkbox" id="faq4">
                <label for="faq4">
                    <i class="bi bi-question-circle-fill" style="color:var(--wcu-gold);"></i>
                    Where will my payment be sent?
                    <i class="bi bi-chevron-down chev"></i>
                </label>
                <div class="answer">
                    To the bank account you provide on your Internship Return Form (e.g., Commercial Bank of Ethiopia). You can view it on the Track Payment page after logging in. If you need to change it, contact the System Administrator.
                </div>
            </div>

            <div class="faq-item">
                <input type="checkbox" id="faq5">
                <label for="faq5">
                    <i class="bi bi-question-circle-fill" style="color:var(--wcu-gold);"></i>
                    My account is pending — what now?
                    <i class="bi bi-chevron-down chev"></i>
                </label>
                <div class="answer">
                    After registering, your account needs approval by the System Administrator. This usually takes 1–2 working days. You'll receive a notification once approved and can then log in.
                </div>
            </div>
        </div>
    </div>
</section>

<!-- ============ FOR STAFF ============ -->
<section class="section" style="background: #F7F8FA;">
    <div class="staff-banner">
        <div class="sico"><i class="bi bi-people-fill"></i></div>
        <div class="scontent">
            <h4>Are you a university staff member?</h4>
            <p>Staff accounts (CS Department, College, VP Offices, Industrial Linkage, Finance, Admin) are created by the System Administrator — not through public registration.</p>
        </div>
        <a href="login.php" class="sbtn">
            <i class="bi bi-box-arrow-in-right"></i> Staff Login
        </a>
    </div>
</section>

<!-- ============ CONTACT ============ -->
<section class="contact">
    <div class="contact-inner">
        <div>
            <h4>Need help or more information?</h4>
            <p>
                Call us: <a href="tel:+251465551910">+251 46 555 1910</a><br>
                Email: <a href="mailto:wcusu@wcu.edu.et">wcusu@wcu.edu.et</a>
            </p>
        </div>
        <a href="login.php" class="btn-hero btn-hero-primary" style="background: var(--wcu-navy); color: #fff; text-decoration: none;">
            <i class="bi bi-box-arrow-in-right"></i> Sign In to the Portal
        </a>
    </div>
</section>

<!-- ============ FOOTER ============ -->
<footer class="site-footer">
    <div class="footer-inner">

        <div class="footer-col">
            <div class="footer-brand">
                <img src="assets/images/wcu-logo.png" alt="Wachemo University">
                <div>
                    <div class="name">Wachemo University</div>
                    <div class="sub">SIPMS Portal &middot; v1.0</div>
                </div>
            </div>
            <p>
                College of Engineering and Technology<br>
                Department of Computer Science<br>
                Hosanna, Ethiopia
            </p>
            <p style="opacity:0.6; font-size:12px;">
                Streamlining internship payments through digital workflow automation.
            </p>
        </div>

        <div class="footer-col">
            <h5><i class="bi bi-link-45deg"></i> Quick Links</h5>
            <a href="index.php"><i class="bi bi-chevron-right"></i> Home</a>
            <a href="register.php"><i class="bi bi-chevron-right"></i> Register</a>
            <a href="login.php"><i class="bi bi-chevron-right"></i> Login</a>
            <a href="index.php#track"><i class="bi bi-chevron-right"></i> Track Payment</a>
            <a href="terms.php"><i class="bi bi-chevron-right"></i> Terms of Service</a>
        </div>

        <div class="footer-col">
            <h5><i class="bi bi-headset"></i> Contact Us</h5>
            <div class="footer-contact-item">
                <i class="bi bi-telephone-fill"></i>
                <a href="tel:+251465551910">+251 46 555 1910</a>
            </div>
            <div class="footer-contact-item">
                <i class="bi bi-envelope-at-fill"></i>
                <a href="mailto:wachemosu@gmail.com">wachemosu@gmail.com</a>
            </div>
            <div class="footer-contact-item">
                <i class="bi bi-envelope-at-fill"></i>
                <a href="mailto:wcusu@wcu.edu.et">wcusu@wcu.edu.et</a>
            </div>
            <div class="footer-contact-item">
                <i class="bi bi-geo-alt-fill"></i>
                <span>Hosanna, Ethiopia</span>
            </div>
        </div>

        <div class="footer-col">
            <h5><i class="bi bi-share-fill"></i> Connect With Us</h5>
            <div class="footer-contact-item">
                <i class="bi bi-telegram"></i>
                <a href="https://t.me/WCUSU" target="_blank" rel="noopener noreferrer">Telegram Channel</a>
            </div>
            <div class="footer-contact-item">
                <i class="bi bi-youtube"></i>
                <a href="https://youtube.com/@wachemosu2026" target="_blank" rel="noopener noreferrer">YouTube Channel</a>
            </div>

            <div class="footer-socials">
                <a href="https://t.me/WCUSU" target="_blank" rel="noopener noreferrer" class="footer-social" aria-label="Telegram">
                    <i class="bi bi-telegram"></i>
                </a>
                <a href="https://youtube.com/@wachemosu2026" target="_blank" rel="noopener noreferrer" class="footer-social" aria-label="YouTube">
                    <i class="bi bi-youtube"></i>
                </a>
                <a href="mailto:wachemosu@gmail.com" class="footer-social" aria-label="Email">
                    <i class="bi bi-envelope-fill"></i>
                </a>
                <a href="tel:+251465551910" class="footer-social" aria-label="Phone">
                    <i class="bi bi-telephone-fill"></i>
                </a>
            </div>
        </div>

    </div>

    <div class="footer-bottom">
        <div>&copy; <?php echo date('Y'); ?> Wachemo University &middot; Student Internship Payment Management System. All rights reserved.</div>
        <div class="made-by">
            <i class="bi bi-code-slash"></i> Built by the Department of Computer Science
        </div>
    </div>
</footer>

<script>
// Smooth scroll to #track if URL has hash
if (window.location.hash === '#track') {
    setTimeout(() => {
        const el = document.querySelector('.track-section');
        if (el) el.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }, 200);
}
</script>
<?php echo help_widget($pdo); ?>
</body>
</html>