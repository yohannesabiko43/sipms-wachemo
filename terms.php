<?php
session_start();

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

$is_logged_in = isset($_SESSION['user_id']);
$session_user_name = $_SESSION['full_name'] ?? '';

// Load institution info from settings
$inst_name = 'Wachemo University';
$inst_addr = 'Hosanna, Ethiopia';
$inst_phone = '+251 46 555 1910';
$inst_email = 'wachemosu@gmail.com';
try {
    $rows = $pdo->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('institution_name','institution_address','institution_phone','support_email')")->fetchAll();
    foreach ($rows as $r) {
        if ($r['setting_key'] === 'institution_name'    && $r['setting_value'] !== '') $inst_name  = $r['setting_value'];
        if ($r['setting_key'] === 'institution_address' && $r['setting_value'] !== '') $inst_addr  = $r['setting_value'];
        if ($r['setting_key'] === 'institution_phone'   && $r['setting_value'] !== '') $inst_phone = $r['setting_value'];
        if ($r['setting_key'] === 'support_email'       && $r['setting_value'] !== '') $inst_email = $r['setting_value'];
    }
} catch (Exception $e) { /* keep defaults */ }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Terms of Service — SIPMS | Wachemo University</title>
    <meta name="description" content="Terms of Service for the Student Internship Payment Management System (SIPMS) at Wachemo University.">
    <link rel="icon" type="image/png" href="assets/images/wcu-logo.png">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <?php echo notification_css(); ?>
    <style>
        :root { --wcu-navy: #1B3A5C; --wcu-navy-dark: #12283F; --wcu-gold: #D4A017; --wcu-bg: #F7F8FA; --wcu-border: #E5E7EB; }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100dvh; background: var(--wcu-bg); font-family: 'Segoe UI', system-ui, -apple-system, sans-serif; color: #1A1A1A; }

        .topbar { background: var(--wcu-navy); color: #fff; padding: 14px 0; border-bottom: 3px solid var(--wcu-gold); }
        .topbar-inner { max-width: 1100px; margin: 0 auto; padding: 0 20px; display: flex; align-items: center; gap: 14px; }
        .topbar img { height: 44px; width: 44px; object-fit: contain; background: #fff; border-radius: 6px; padding: 3px; }
        .topbar-title { font-size: 15px; font-weight: 700; line-height: 1.15; }
        .topbar-sub { font-size: 12px; opacity: 0.85; }
        .topbar-right { margin-left: auto; display: flex; gap: 10px; align-items: center; font-size: 13px; }
        .topbar-right a { color: #fff; text-decoration: none; border: 1px solid rgba(255,255,255,0.4); padding: 7px 15px; border-radius: 8px; font-weight: 600; }
        .topbar-right a:hover { background: rgba(255,255,255,0.12); }
        .topbar-right a.primary { background: var(--wcu-gold); border-color: var(--wcu-gold); }
        .topbar-right a.primary:hover { background: #B8860B; border-color: #B8860B; }

        .hero {
            background: linear-gradient(135deg, var(--wcu-navy) 0%, var(--wcu-navy-dark) 100%);
            color: #fff;
            padding: 48px 20px 56px;
            position: relative;
            overflow: hidden;
        }
        .hero::after {
            content: ""; position: absolute;
            width: 380px; height: 380px; border-radius: 50%;
            background: rgba(212,160,23,0.06);
            top: -140px; right: -120px;
        }
        .hero-inner { max-width: 850px; margin: 0 auto; position: relative; z-index: 1; }
        .hero-tag {
            display: inline-block;
            background: rgba(255,255,255,0.1);
            border: 1px solid rgba(255,255,255,0.2);
            padding: 5px 14px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: 700;
            letter-spacing: 0.6px;
            text-transform: uppercase;
            margin-bottom: 16px;
        }
        .hero h1 { font-size: clamp(24px, 4vw, 34px); font-weight: 800; margin-bottom: 10px; line-height: 1.15; }
        .hero p { font-size: 14.5px; opacity: 0.85; margin: 0; max-width: 640px; line-height: 1.6; }

        .container-main { max-width: 850px; margin: -36px auto 60px; padding: 0 20px; position: relative; z-index: 2; }

        .terms-card {
            background: #fff;
            border-radius: 14px;
            box-shadow: 0 12px 40px rgba(27,58,92,0.08);
            overflow: hidden;
        }

        .terms-meta {
            background: #F7F8FA;
            border-bottom: 1px solid var(--wcu-border);
            padding: 18px 32px;
            display: flex;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            font-size: 13px;
            color: #6B7280;
        }
        .terms-meta strong { color: var(--wcu-navy); }
        .terms-meta .dot { color: #D1D5DB; }

        .terms-body { padding: 32px 36px 44px; }

        .terms-toc {
            background: #EEF3F9;
            border-left: 4px solid var(--wcu-gold);
            border-radius: 10px;
            padding: 18px 22px;
            margin-bottom: 32px;
        }
        .terms-toc h6 {
            color: var(--wcu-navy);
            font-weight: 700;
            font-size: 13px;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            margin: 0 0 10px;
        }
        .terms-toc ol {
            margin: 0;
            padding-left: 22px;
            font-size: 13.5px;
            line-height: 1.9;
            color: #374151;
        }
        .terms-toc ol a {
            color: var(--wcu-navy);
            text-decoration: none;
            font-weight: 500;
        }
        .terms-toc ol a:hover { color: var(--wcu-gold); text-decoration: underline; }

        .terms-section {
            padding: 22px 0;
            border-bottom: 1px solid var(--wcu-border);
        }
        .terms-section:last-of-type { border-bottom: none; }
        .terms-section h2 {
            color: var(--wcu-navy);
            font-size: 17px;
            font-weight: 700;
            margin: 0 0 12px;
            display: flex;
            align-items: center;
            gap: 10px;
            scroll-margin-top: 20px;
        }
        .terms-section h2 .num {
            background: var(--wcu-navy);
            color: #fff;
            width: 28px; height: 28px;
            border-radius: 8px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 13px;
            font-weight: 800;
            flex-shrink: 0;
        }
        .terms-section p {
            font-size: 14px;
            line-height: 1.75;
            color: #4B5563;
            margin: 0 0 10px;
        }
        .terms-section ul {
            font-size: 14px;
            line-height: 1.75;
            color: #4B5563;
            padding-left: 22px;
            margin: 0 0 10px;
        }
        .terms-section ul li { margin-bottom: 6px; }
        .terms-section strong { color: #2B3A4A; }

        .terms-notice {
            background: #FFF8E1;
            border-left: 4px solid #D4A017;
            border-radius: 8px;
            padding: 14px 18px;
            font-size: 13.5px;
            line-height: 1.6;
            color: #7A5A00;
            margin-top: 12px;
        }
        .terms-notice strong { color: #4A3800; }

        .terms-footer-note {
            background: #F7F8FA;
            border-top: 1px solid var(--wcu-border);
            padding: 22px 36px;
            text-align: center;
            font-size: 13px;
            color: #6B7280;
            line-height: 1.7;
        }
        .terms-footer-note strong { color: var(--wcu-navy); }

        .back-btn {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: var(--wcu-navy);
            color: #fff;
            padding: 12px 24px;
            border-radius: 10px;
            font-weight: 600;
            font-size: 14px;
            text-decoration: none;
            margin-top: 24px;
            transition: background 0.15s;
        }
        .back-btn:hover { background: var(--wcu-navy-dark); color: #fff; }

        @media (max-width: 700px) {
            .topbar-title { font-size: 14px; }
            .topbar-sub { display: none; }
            .topbar-right a { padding: 6px 12px; font-size: 12px; }
            .terms-body { padding: 24px 20px 32px; }
            .terms-meta, .terms-footer-note { padding: 16px 20px; }
            .terms-section h2 { font-size: 15.5px; }
            .terms-section p, .terms-section ul { font-size: 13.5px; }
        }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="Wachemo University">
        <div>
            <div class="topbar-title">Wachemo University</div>
            <div class="topbar-sub">Student Internship Payment Management System</div>
        </div>
        <div class="topbar-right">
            <?php if ($is_logged_in): ?>
                <a href="dashboard.php" class="primary"><i class="bi bi-speedometer2"></i> Dashboard</a>
            <?php else: ?>
                <a href="index.php"><i class="bi bi-house"></i> Home</a>
                <a href="login.php" class="primary"><i class="bi bi-box-arrow-in-right"></i> Sign In</a>
            <?php endif; ?>
        </div>
    </div>
</header>

<section class="hero">
    <div class="hero-inner">
        <span class="hero-tag">Legal Document</span>
        <h1>Terms of Service</h1>
        <p>These terms govern your use of the Student Internship Payment Management System (SIPMS) operated by <?php echo htmlspecialchars($inst_name); ?>.</p>
    </div>
</section>

<main class="container-main">

    <div class="terms-card">

        <div class="terms-meta">
            <span><i class="bi bi-calendar-check"></i> <strong>Effective:</strong> <?php echo date('F j, Y'); ?></span>
            <span class="dot">•</span>
            <span><i class="bi bi-file-earmark-text"></i> <strong>Version:</strong> 1.0</span>
            <span class="dot">•</span>
            <span><i class="bi bi-clock-history"></i> <strong>Last Updated:</strong> <?php echo date('F j, Y'); ?></span>
        </div>

        <div class="terms-body">

            <div class="terms-notice">
                <strong><i class="bi bi-info-circle-fill"></i> Please read carefully.</strong>
                By registering an account or using SIPMS, you agree to be bound by these Terms of Service. If you do not agree, please do not use the system.
            </div>

            <div class="terms-toc" style="margin-top:20px;">
                <h6><i class="bi bi-list-ul"></i> Contents</h6>
                <ol>
                    <li><a href="#s1">Acceptance of Terms</a></li>
                    <li><a href="#s2">Purpose of the System</a></li>
                    <li><a href="#s3">User Responsibilities</a></li>
                    <li><a href="#s4">Account Security</a></li>
                    <li><a href="#s5">Data Privacy</a></li>
                    <li><a href="#s6">Payments &amp; Accuracy</a></li>
                    <li><a href="#s7">Prohibited Conduct</a></li>
                    <li><a href="#s8">Audit &amp; Monitoring</a></li>
                    <li><a href="#s9">Service Availability</a></li>
                    <li><a href="#s10">Modifications to Terms</a></li>
                    <li><a href="#s11">Termination</a></li>
                    <li><a href="#s12">Governing Law</a></li>
                    <li><a href="#s13">Contact Information</a></li>
                </ol>
            </div>

            <div class="terms-section" id="s1">
                <h2><span class="num">1</span> Acceptance of Terms</h2>
                <p>
                    By accessing or using the Student Internship Payment Management System ("SIPMS", "the System"), you acknowledge that you have read, understood, and agreed to be bound by these Terms of Service ("Terms"). These Terms apply to all users, including students, staff, and administrators.
                </p>
            </div>

            <div class="terms-section" id="s2">
                <h2><span class="num">2</span> Purpose of the System</h2>
                <p>
                    SIPMS is provided by <?php echo htmlspecialchars($inst_name); ?> to digitize and automate the internship payment workflow for eligible Computer Science students. The System:
                </p>
                <ul>
                    <li>Allows students to submit internship return forms and completion letters</li>
                    <li>Manages a multi-stage approval workflow across university offices</li>
                    <li>Simulates mobile payment processing via TeleBirr for academic demonstration</li>
                    <li>Maintains a complete audit trail of every action performed in the system</li>
                </ul>
            </div>

            <div class="terms-section" id="s3">
                <h2><span class="num">3</span> User Responsibilities</h2>
                <p>By using SIPMS, you agree to:</p>
                <ul>
                    <li>Provide <strong>accurate, current, and complete</strong> information in all submissions</li>
                    <li>Upload only genuine documents — no forged or altered letters or forms</li>
                    <li>Use the System only for its intended purpose (internship payment processing)</li>
                    <li>Follow all instructions issued by the CS Department, Finance, or Administration</li>
                    <li>Respond promptly to requests for corrections or clarifications</li>
                </ul>
                <p>
                    Providing false information or forged documents may result in disciplinary action in accordance with the university's academic integrity policy.
                </p>
            </div>

            <div class="terms-section" id="s4">
                <h2><span class="num">4</span> Account Security</h2>
                <p>You are responsible for:</p>
                <ul>
                    <li>Keeping your password confidential and secure</li>
                    <li>Not sharing your login credentials with anyone</li>
                    <li>Logging out immediately after each session</li>
                    <li>Notifying the System Administrator if you suspect unauthorized access</li>
                </ul>
                <p>
                    All login and logout events are recorded in the audit trail with your IP address and browser information for security purposes.
                </p>
            </div>

            <div class="terms-section" id="s5">
                <h2><span class="num">5</span> Data Privacy</h2>
                <p>
                    We collect and process the following personal information solely for the purpose of processing internship payments:
                </p>
                <ul>
                    <li>Your full name, institution ID, username, email, and phone number</li>
                    <li>Your internship organization, supervisor, and dates</li>
                    <li>Your bank name and account number (required for payment)</li>
                    <li>Your completion letter document</li>
                </ul>
                <p>
                    This data is accessible only to authorized university offices involved in the payment workflow. We do not sell, share, or disclose personal data to third parties except as required by law.
                </p>
            </div>

            <div class="terms-section" id="s6">
                <h2><span class="num">6</span> Payments &amp; Accuracy</h2>
                <p>
                    Payment processing in SIPMS uses a <strong>simulated TeleBirr gateway</strong> for academic demonstration. In a production environment, actual payments would be processed through the official TeleBirr platform.
                </p>
                <ul>
                    <li>You are responsible for providing the correct bank account details</li>
                    <li>We are not liable for delays or losses caused by incorrect account information</li>
                    <li>Payment amounts are calculated based on the approved daily rate and internship duration</li>
                    <li>All payment transactions are recorded with a unique TeleBirr reference for traceability</li>
                </ul>
                <div class="terms-notice">
                    <strong><i class="bi bi-exclamation-triangle-fill"></i> Important:</strong>
                    Double-check your bank account number before submitting your return form. Payments sent to an incorrect account cannot be reversed.
                </div>
            </div>

            <div class="terms-section" id="s7">
                <h2><span class="num">7</span> Prohibited Conduct</h2>
                <p>The following actions are strictly prohibited and may result in immediate termination of access:</p>
                <ul>
                    <li>Attempting to access accounts or data belonging to other users</li>
                    <li>Submitting forged or altered documents</li>
                    <li>Attacking, probing, or attempting to compromise the System</li>
                    <li>Using automated scripts to interact with the System (except where explicitly permitted)</li>
                    <li>Reverse engineering, copying, or distributing any part of the System without written permission</li>
                    <li>Tampering with audit logs, notifications, or payment records</li>
                </ul>
            </div>

            <div class="terms-section" id="s8">
                <h2><span class="num">8</span> Audit &amp; Monitoring</h2>
                <p>
                    SIPMS maintains a comprehensive audit trail. Every action — login, logout, submission, approval, rejection, and payment — is recorded with:
                </p>
                <ul>
                    <li>Your user ID and role</li>
                    <li>Date and time (Addis Ababa timezone)</li>
                    <li>IP address</li>
                    <li>Browser and operating system</li>
                </ul>
                <p>
                    This data is used for security, accountability, and troubleshooting. By using the System, you consent to this monitoring.
                </p>
            </div>

            <div class="terms-section" id="s9">
                <h2><span class="num">9</span> Service Availability</h2>
                <p>
                    We aim to keep SIPMS available at all times, but do not guarantee uninterrupted service. The System may be temporarily unavailable for:
                </p>
                <ul>
                    <li>Scheduled maintenance and backups</li>
                    <li>Emergency repairs</li>
                    <li>Network or infrastructure issues beyond our control</li>
                </ul>
                <p>
                    We will make reasonable efforts to notify users in advance of planned downtime.
                </p>
            </div>

            <div class="terms-section" id="s10">
                <h2><span class="num">10</span> Modifications to Terms</h2>
                <p>
                    We reserve the right to update these Terms at any time. When changes are made:
                </p>
                <ul>
                    <li>The "Last Updated" date at the top of this page will change</li>
                    <li>Material changes will be announced through the System's notification feature</li>
                    <li>Continued use of the System after changes constitutes acceptance</li>
                </ul>
            </div>

            <div class="terms-section" id="s11">
                <h2><span class="num">11</span> Termination</h2>
                <p>
                    We may suspend or terminate your access to SIPMS at any time if:
                </p>
                <ul>
                    <li>You violate these Terms</li>
                    <li>You provide false information</li>
                    <li>Your account is found to be compromised</li>
                    <li>You are no longer an eligible student or staff member</li>
                </ul>
                <p>
                    Suspended or terminated accounts cannot access the System, but their audit history is retained for accountability.
                </p>
            </div>

            <div class="terms-section" id="s12">
                <h2><span class="num">12</span> Governing Law</h2>
                <p>
                    These Terms are governed by the laws of the Federal Democratic Republic of Ethiopia. Any disputes arising from the use of SIPMS shall be resolved under the jurisdiction of Ethiopian courts and in accordance with <?php echo htmlspecialchars($inst_name); ?> institutional policies.
                </p>
            </div>

            <div class="terms-section" id="s13">
                <h2><span class="num">13</span> Contact Information</h2>
                <p>For questions about these Terms, please contact:</p>
                <ul>
                    <li><strong>Institution:</strong> <?php echo htmlspecialchars($inst_name); ?></li>
                    <li><strong>Address:</strong> <?php echo htmlspecialchars($inst_addr); ?></li>
                    <li><strong>Phone:</strong> <?php echo htmlspecialchars($inst_phone); ?></li>
                    <li><strong>Email:</strong> <?php echo htmlspecialchars($inst_email); ?></li>
                </ul>
            </div>

        </div>

        <div class="terms-footer-note">
            By using SIPMS, you acknowledge that you have read and understood these Terms of Service.<br>
            <strong>Last updated: <?php echo date('F j, Y'); ?></strong>
        </div>

    </div>

    <div style="text-align:center;">
        <?php if ($is_logged_in): ?>
            <a href="dashboard.php" class="back-btn"><i class="bi bi-arrow-left"></i> Back to Dashboard</a>
        <?php else: ?>
            <a href="index.php" class="back-btn"><i class="bi bi-arrow-left"></i> Back to Home</a>
        <?php endif; ?>
    </div>

</main>

<?php echo help_widget($pdo); ?>

</body>
</html>