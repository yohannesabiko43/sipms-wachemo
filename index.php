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
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>SIPMS — Student Internship Payment Management System | Wachemo University</title>
    <link rel="icon" type="image/png" href="assets/images/wcu-logo.png">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <?php echo notification_css(); ?>
    <style>
        :root { --wcu-navy: #1B3A5C; --wcu-navy-dark: #0F2440; --wcu-gold: #D4A017; --wcu-bg: #F7F8FA; --wcu-border: #E5E7EB; }
        * { box-sizing: border-box; }
        html { scroll-behavior: smooth; }
        body { margin: 0; background: var(--wcu-bg); font-family: 'Segoe UI', system-ui, sans-serif; color: #1A1A1A; padding-top: 76px; /* Space for fixed navbar */ }

        /* ===== ENTERPRISE TOP NAVBAR ===== */
        .site-header { background: var(--wcu-navy); color: #fff; border-bottom: 3px solid var(--wcu-gold); position: fixed; top: 0; left: 0; right: 0; z-index: 1000; height: 73px; display: flex; align-items: center; }
        .header-inner { max-width: 1200px; margin: 0 auto; padding: 0 20px; width: 100%; display: flex; align-items: center; justify-content: space-between; gap: 20px; }
        
        .brand { display: flex; align-items: center; gap: 12px; text-decoration: none; color: #fff; }
        .brand img { height: 42px; width: 42px; object-fit: contain; background: #fff; border-radius: 6px; padding: 2px; }
        .brand-text { line-height: 1.15; }
        .brand-title { font-size: 16px; font-weight: 700; display: block; }
        .brand-sub { font-size: 11px; opacity: 0.85; display: block; text-transform: uppercase; letter-spacing: 0.5px; }

        .nav-links { display: flex; gap: 28px; align-items: center; margin: 0; padding: 0; list-style: none; }
        .nav-links a { color: rgba(255,255,255,0.85); text-decoration: none; font-size: 14px; font-weight: 600; transition: color 0.2s; }
        .nav-links a:hover { color: var(--wcu-gold); }

        .header-actions { display: flex; align-items: center; gap: 12px; }
        .btn-nav-login { background: var(--wcu-gold); color: #fff; border: none; padding: 8px 20px; border-radius: 8px; font-weight: 700; font-size: 14px; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; transition: background 0.2s; }
        .btn-nav-login:hover { background: #B8860B; color: #fff; }
        
        .user-pill { font-size: 13px; font-weight: 600; display: inline-flex; align-items: center; gap: 6px; background: rgba(255,255,255,0.1); padding: 6px 14px; border-radius: 20px; }

        /* Mobile Navbar Toggle */
        .mobile-toggle { display: none; background: none; border: none; color: #fff; font-size: 26px; cursor: pointer; }

        /* ===== HERO SECTION ===== */
        .hero { background: #0B132B; position: relative; overflow: hidden; padding: 80px 20px 110px; color: #fff; display: flex; flex-direction: column; align-items: center; text-align: center; }
        .hero-glow { position: absolute; border-radius: 50%; filter: blur(100px); z-index: 0; pointer-events: none; }
        .glow-1 { width: 600px; height: 600px; background: rgba(27, 58, 92, 0.8); top: -200px; left: -100px; }
        .glow-2 { width: 500px; height: 500px; background: rgba(212, 160, 23, 0.15); bottom: -150px; right: -100px; }
        .hero-grid { position: absolute; inset: 0; background-image: linear-gradient(rgba(255,255,255,0.03) 1px, transparent 1px), linear-gradient(90deg, rgba(255,255,255,0.03) 1px, transparent 1px); background-size: 40px 40px; z-index: 0; pointer-events: none; }
        
        .hero-inner { max-width: 900px; margin: 0 auto; position: relative; z-index: 1; }
        .hero-title { font-size: clamp(32px, 5vw, 50px); font-weight: 800; line-height: 1.2; margin-bottom: 24px; display: flex; flex-direction: column; gap: 8px; }
        .hero-title span { display: block; opacity: 0; transform: translateY(30px); animation: slideUpFade 0.8s cubic-bezier(0.16, 1, 0.3, 1) forwards; }
        .hero-title .line-1 { animation-delay: 0.1s; font-size: 0.4em; letter-spacing: 4px; text-transform: uppercase; color: var(--wcu-gold); font-weight: 700; }
        .hero-title .line-2 { animation-delay: 0.3s; }
        .hero-title .line-3 { animation-delay: 0.5s; }
        .hero-title .accent { color: var(--wcu-gold); text-shadow: 0 0 40px rgba(212,160,23,0.4); }
        @keyframes slideUpFade { from { opacity: 0; transform: translateY(30px); } to { opacity: 1; transform: translateY(0); } }

        .hero p { font-size: clamp(15px, 2vw, 17px); opacity: 0.85; line-height: 1.6; max-width: 700px; margin: 0 auto 30px; animation: fadeInUp 0.8s ease 0.7s both; }
        .hero-status { display: inline-flex; align-items: center; gap: 8px; font-size: 13px; color: rgba(255,255,255,0.85); background: rgba(255,255,255,0.05); border: 1px solid rgba(255,255,255,0.1); padding: 6px 16px; border-radius: 20px; margin-bottom: 32px; animation: fadeInUp 0.8s ease 0.8s both; }
        .hero-status .dot { width: 8px; height: 8px; background: #22C55E; border-radius: 50%; box-shadow: 0 0 0 3px rgba(34,197,94,0.25); animation: livePulse 2s ease-in-out infinite; }
        @keyframes livePulse { 0%, 100% { box-shadow: 0 0 0 3px rgba(34,197,94,0.25); } 50% { box-shadow: 0 0 0 7px rgba(34,197,94,0.05); } }
        
        .hero-actions { display: flex; gap: 12px; justify-content: center; flex-wrap: wrap; animation: fadeInUp 0.8s ease 0.9s both; }
        @keyframes fadeInUp { from { opacity: 0; transform: translateY(20px); } to { opacity: 1; transform: translateY(0); } }
        .btn-hero { padding: 14px 32px; border-radius: 12px; font-weight: 700; font-size: 15px; text-decoration: none; display: inline-flex; align-items: center; gap: 8px; transition: all 0.3s; min-height: 54px; }
        .btn-hero-primary { background: var(--wcu-gold); color: #fff; box-shadow: 0 8px 30px rgba(212,160,23,0.4); }
        .btn-hero-primary:hover { background: #B8860B; color: #fff; transform: translateY(-3px); box-shadow: 0 12px 40px rgba(212,160,23,0.5); }

        /* ===== STATS BAR ===== */
        .stats-bar { max-width: 1100px; margin: -40px auto 0; padding: 0 20px; display: grid; grid-template-columns: repeat(4, 1fr); gap: 16px; position: relative; z-index: 3; }
        .stat-box { background: #fff; border-radius: 12px; padding: 24px 20px; box-shadow: 0 12px 40px rgba(27,58,92,0.08); text-align: center; border-top: 4px solid var(--wcu-gold); transition: transform 0.3s; }
        .stat-box:hover { transform: translateY(-5px); }
        .stat-box .num { font-size: clamp(24px, 3.5vw, 34px); font-weight: 800; color: var(--wcu-navy); line-height: 1; }
        .stat-box .lbl { font-size: 12px; color: #6B7280; text-transform: uppercase; letter-spacing: 0.6px; font-weight: 600; margin-top: 8px; }

        /* ===== SECTIONS ===== */
        .section { padding: 80px 20px; }
        .section-inner { max-width: 1100px; margin: 0 auto; }
        .section-title { text-align: center; color: var(--wcu-navy); font-size: clamp(24px, 3.5vw, 32px); font-weight: 800; margin-bottom: 12px; }
        .section-sub { text-align: center; color: #6B7280; font-size: 15px; max-width: 640px; margin: 0 auto 48px; line-height: 1.6; }

        /* ===== WORKFLOW STRIP ===== */
        .workflow-strip { background: #fff; padding: 60px 20px; }
        .workflow-inner { max-width: 1200px; margin: 0 auto; }
        .workflow-line { display: flex; align-items: flex-start; justify-content: space-between; gap: 8px; flex-wrap: nowrap; overflow-x: auto; padding: 20px 0; scrollbar-width: thin; }
        .workflow-node { flex: 1 0 120px; min-width: 120px; text-align: center; position: relative; }
        .workflow-node .circle { width: 56px; height: 56px; margin: 0 auto 12px; background: #fff; border: 2px solid var(--wcu-border); border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 22px; color: var(--wcu-navy); position: relative; z-index: 2; transition: all 0.25s; }
        .workflow-node:hover .circle { border-color: var(--wcu-gold); transform: translateY(-4px); box-shadow: 0 8px 20px rgba(27,58,92,0.1); }
        .workflow-node .label { font-size: 12.5px; font-weight: 700; color: var(--wcu-navy); line-height: 1.3; margin-bottom: 2px; }
        .workflow-node .order { font-size: 10px; color: #9CA3AF; text-transform: uppercase; letter-spacing: 0.5px; font-weight: 600; }
        .workflow-node:not(:last-child)::after { content: ""; position: absolute; top: 27px; left: calc(50% + 34px); right: calc(-50% + 34px); height: 2px; background: repeating-linear-gradient(to right, var(--wcu-border) 0 6px, transparent 6px 12px); z-index: 1; }
        .workflow-node.paid-node .circle { background: #198754; color: #fff; border-color: #198754; }
        .workflow-final { margin-top: 24px; text-align: center; font-size: 13px; color: #6B7280; }
        .workflow-final strong { color: var(--wcu-navy); }

        /* ===== FEATURES ===== */
        .features { background: #fff; }
        .feature-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 20px; }
        .feature-card { background: #F7F8FA; border: 1px solid var(--wcu-border); border-radius: 14px; padding: 28px 24px; transition: all 0.2s; }
        .feature-card:hover { border-color: var(--wcu-gold); transform: translateY(-4px); box-shadow: 0 12px 30px rgba(27,58,92,0.08); }
        .feature-card .icon { width: 52px; height: 52px; background: #fff; color: var(--wcu-navy); border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 24px; margin-bottom: 16px; border: 1px solid var(--wcu-border); }
        .feature-card h4 { color: var(--wcu-navy); font-size: 16px; font-weight: 700; margin-bottom: 8px; }
        .feature-card p { font-size: 13px; color: #6B7280; line-height: 1.6; margin: 0; }

        /* ===== HOW IT WORKS ===== */
        .how { background: #F7F8FA; }
        .steps { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 24px; position: relative; }
        .step-box { background: #fff; border-radius: 14px; padding: 32px 24px; text-align: center; box-shadow: 0 8px 30px rgba(27,58,92,0.05); position: relative; }
        .step-box .step-num { width: 44px; height: 44px; background: var(--wcu-navy); color: #fff; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 18px; font-weight: 800; margin: 0 auto 16px; }
        .step-box h4 { color: var(--wcu-navy); font-size: 16px; font-weight: 700; margin-bottom: 8px; }
        .step-box p { font-size: 13px; color: #6B7280; line-height: 1.6; margin: 0; }

        /* ===== FAQ ===== */
        .faq { background: #fff; }
        .faq-list { max-width: 800px; margin: 0 auto; }
        .faq-item { background: #F7F8FA; border: 1px solid var(--wcu-border); border-radius: 12px; margin-bottom: 12px; overflow: hidden; transition: border-color 0.2s; }
        .faq-item:hover { border-color: var(--wcu-gold); }
        .faq-item input { display: none; }
        .faq-item label { display: flex; align-items: center; gap: 12px; padding: 18px 22px; font-weight: 700; font-size: 15px; color: var(--wcu-navy); cursor: pointer; user-select: none; }
        .faq-item label .chev { margin-left: auto; font-size: 16px; transition: transform 0.25s; color: var(--wcu-gold); }
        .faq-item input:checked + label .chev { transform: rotate(180deg); }
        .faq-item .answer { max-height: 0; overflow: hidden; transition: max-height 0.35s ease, padding 0.35s ease; font-size: 14px; line-height: 1.7; color: #4B5563; padding: 0 22px; }
        .faq-item input:checked ~ .answer { max-height: 400px; padding: 0 22px 20px; }

        /* ===== CONTACT ===== */
        .contact { background: #fff; padding: 50px 20px; border-top: 1px solid var(--wcu-border); border-bottom: 1px solid var(--wcu-border); }
        .contact-inner { max-width: 900px; margin: 0 auto; display: flex; justify-content: space-between; align-items: center; gap: 20px; flex-wrap: wrap; }
        .contact h4 { color: var(--wcu-navy); font-weight: 700; font-size: 18px; margin-bottom: 6px; }
        .contact p { font-size: 14px; color: #6B7280; margin: 0; line-height: 1.7; }
        .contact a { color: var(--wcu-navy); font-weight: 600; text-decoration: none; }

        /* ===== FOOTER ===== */
        .site-footer { background: var(--wcu-navy-dark); color: #fff; padding: 60px 20px 24px; position: relative; }
        .site-footer::before { content: ""; position: absolute; top: 0; left: 0; right: 0; height: 3px; background: linear-gradient(90deg, var(--wcu-gold) 0%, #B8860B 50%, var(--wcu-gold) 100%); }
        .footer-inner { max-width: 1150px; margin: 0 auto; display: grid; grid-template-columns: 1.5fr 1fr 1.3fr 1.3fr; gap: 40px; }
        .footer-brand { display: flex; align-items: center; gap: 14px; margin-bottom: 18px; }
        .footer-brand img { height: 50px; width: 50px; object-fit: contain; background: #fff; border-radius: 10px; padding: 5px; flex-shrink: 0; }
        .footer-brand .name { font-size: 15px; font-weight: 700; line-height: 1.2; }
        .footer-brand .sub { font-size: 11px; opacity: 0.7; margin-top: 3px; letter-spacing: 0.4px; }
        .footer-col h5 { font-size: 12px; font-weight: 700; text-transform: uppercase; letter-spacing: 1px; color: var(--wcu-gold); margin-bottom: 18px; padding-bottom: 10px; border-bottom: 1px solid rgba(212,160,23,0.25); display: flex; align-items: center; gap: 8px; }
        .footer-col > p { font-size: 13px; color: rgba(255,255,255,0.75); line-height: 1.75; margin-bottom: 10px; }
        .footer-col > a { font-size: 13.5px; color: rgba(255,255,255,0.78); line-height: 1.8; text-decoration: none; display: flex; align-items: center; gap: 8px; padding: 4px 0; transition: color 0.15s, transform 0.15s; }
        .footer-col > a:hover { color: var(--wcu-gold); transform: translateX(3px); }
        .footer-contact-item { display: flex; gap: 12px; align-items: flex-start; margin-bottom: 12px; font-size: 13px; color: rgba(255,255,255,0.82); line-height: 1.5; }
        .footer-contact-item i { color: var(--wcu-gold); font-size: 15px; margin-top: 3px; flex-shrink: 0; width: 18px; text-align: center; }
        .footer-contact-item a { color: rgba(255,255,255,0.82); text-decoration: none; }
        .footer-contact-item a:hover { color: var(--wcu-gold); }
        .footer-bottom { max-width: 1150px; margin: 44px auto 0; padding-top: 22px; border-top: 1px solid rgba(255,255,255,0.1); display: flex; justify-content: space-between; align-items: center; gap: 16px; flex-wrap: wrap; font-size: 12.5px; color: rgba(255,255,255,0.55); }

        /* Responsive */
        @media (max-width: 900px) {
            .stats-bar { grid-template-columns: repeat(2, 1fr); }
            .footer-inner { grid-template-columns: 1fr 1fr; gap: 32px; }
            .workflow-line { flex-wrap: wrap; justify-content: center; }
            .workflow-node:not(:last-child)::after { display: none; }
            .workflow-node { flex: 0 0 calc(33% - 12px); min-width: 110px; }
            
            /* Mobile Navbar */
            .nav-links { display: none; position: absolute; top: 73px; left: 0; right: 0; background: var(--wcu-navy-dark); flex-direction: column; padding: 20px; gap: 16px; border-bottom: 3px solid var(--wcu-gold); }
            .nav-links.active { display: flex; }
            .mobile-toggle { display: block; }
            .header-actions .user-pill { display: none; }
        }
        @media (max-width: 700px) {
            .hero { padding: 60px 20px 90px; }
            .section { padding: 50px 20px; }
            .workflow-node { flex: 0 0 calc(50% - 8px); }
            .hero-title { font-size: 28px; }
            .hero-title .line-1 { letter-spacing: 2px; }
        }
        @media (max-width: 600px) {
            .footer-inner { grid-template-columns: 1fr; gap: 30px; }
            .footer-bottom { justify-content: center; text-align: center; flex-direction: column; }
            .contact-inner { text-align: center; justify-content: center; }
        }
        @media (max-width: 480px) {
            .stats-bar { grid-template-columns: 1fr; }
            .workflow-node { flex: 0 0 100%; }
        }
    </style>
</head>
<body>

<!-- ============ ENTERPRISE TOP NAVBAR ============ -->
<header class="site-header">
    <div class="header-inner">
        <!-- Brand -->
        <a href="#home" class="brand">
            <img src="assets/images/wcu-logo.png" alt="WCU Logo">
            <div class="brand-text">
                <span class="brand-title">Wachemo University</span>
                <span class="brand-sub">SIPMS Portal</span>
            </div>
        </a>

        <!-- Navigation Links -->
        <ul class="nav-links" id="navLinks">
            <li><a href="#home">Home</a></li>
            <li><a href="#workflow">Workflow</a></li>
            <li><a href="#features">Features</a></li>
            <li><a href="#how">How It Works</a></li>
            <li><a href="#faq">FAQ</a></li>
            <li><a href="#contact">Contact</a></li>
        </ul>

        <!-- Action Buttons -->
        <div class="header-actions">
            <?php if ($is_logged_in): ?>
                <span class="user-pill"><i class="bi bi-person-circle"></i> <?php echo htmlspecialchars($session_user_name); ?></span>
                <a href="dashboard.php" class="btn-nav-login"><i class="bi bi-speedometer2"></i> Dashboard</a>
            <?php else: ?>
                <a href="login.php" class="btn-nav-login"><i class="bi bi-box-arrow-in-right"></i> Sign In</a>
            <?php endif; ?>
            
            <!-- Mobile Toggle -->
            <button class="mobile-toggle" onclick="document.getElementById('navLinks').classList.toggle('active')">
                <i class="bi bi-list"></i>
            </button>
        </div>
    </div>
</header>

<!-- ============ HERO SECTION ============ -->
<section class="hero" id="home">
    <div class="hero-glow glow-1"></div>
    <div class="hero-glow glow-2"></div>
    <div class="hero-grid"></div>
    
    <div class="hero-inner">
        <h1 class="hero-title">
            <span class="line-1">Wachemo University Portal</span>
            <span class="line-2">Student Internship</span>
            <span class="line-3"><span class="accent">Payment</span> Management System</span>
        </h1>
        
        <p>
            A secure digital platform that automates the entire internship payment workflow —
            from student submission through six-stage approval to TeleBirr payment.
        </p>
        
        <div class="hero-status">
            <span class="dot"></span>
            <span>System online · Last activity: <strong><?php echo htmlspecialchars($last_activity_str); ?></strong></span>
        </div>
        
        <div class="hero-actions">
            <?php if (!$is_logged_in): ?>
                <a href="login.php" class="btn-hero btn-hero-primary">
                    <i class="bi bi-box-arrow-in-right"></i> Sign In to Portal
                </a>
            <?php else: ?>
                <a href="dashboard.php" class="btn-hero btn-hero-primary">
                    <i class="bi bi-speedometer2"></i> Go to Dashboard
                </a>
            <?php endif; ?>
        </div>
    </div>
</section>

<!-- ============ LIVE STATS ============ -->
<div class="stats-bar">
    <div class="stat-box">
        <div class="num"><?php echo number_format($total_orgs); ?></div>
        <div class="lbl">Partner Organizations</div>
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

<!-- ============ WORKFLOW STRIP ============ -->
<section class="workflow-strip" id="workflow">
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

<!-- ============ KEY FEATURES ============ -->
<section class="section features" id="features">
    <div class="section-inner">
        <h2 class="section-title">What We Built</h2>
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
<section class="section how" id="how">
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
<section class="section faq" id="faq">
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
                    How do I get my login credentials?
                    <i class="bi bi-chevron-down chev"></i>
                </label>
                <div class="answer">
                    Student accounts are created by the Registrar or CS Department. You cannot register yourself. Please contact your department to receive your username and password.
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
                    To the bank account you provide on your Internship Return Form (e.g., Commercial Bank of Ethiopia) or your TeleBirr phone number.
                </div>
            </div>
        </div>
    </div>
</section>

<!-- ============ CONTACT ============ -->
<section class="contact" id="contact">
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
            <a href="#home"><i class="bi bi-chevron-right"></i> Home</a>
            <a href="login.php"><i class="bi bi-chevron-right"></i> Login</a>
            <a href="#workflow"><i class="bi bi-chevron-right"></i> Workflow</a>
            <a href="#contact"><i class="bi bi-chevron-right"></i> Contact</a>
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
        </div>

    </div>

    <div class="footer-bottom">
        <div>&copy; <?php echo date('Y'); ?> Wachemo University &middot; Student Internship Payment Management System. All rights reserved.</div>
        <div class="made-by">
            <i class="bi bi-code-slash"></i> Built by the Department of Computer Science
        </div>
    </div>
</footer>

<?php echo help_widget($pdo); ?>
</body>
</html>