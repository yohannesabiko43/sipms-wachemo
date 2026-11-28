<?php
session_start();

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

$is_logged_in = isset($_SESSION['user_id']);

// Load institution info from settings
$inst_name = 'Wachemo University';
$inst_email = 'wcusu@wcu.edu.et';
try {
    $rows = $pdo->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('institution_name','support_email')")->fetchAll();
    foreach ($rows as $r) {
        if ($r['setting_key'] === 'institution_name' && $r['setting_value'] !== '') $inst_name = $r['setting_value'];
        if ($r['setting_key'] === 'support_email' && $r['setting_value'] !== '') $inst_email = $r['setting_value'];
    }
} catch (Exception $e) { /* keep defaults */ }
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>System Policies — SIPMS | Wachemo University</title>
    <link rel="icon" type="image/png" href="assets/images/wcu-logo.png">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <?php echo notification_css(); ?>
    <style>
        :root { --wcu-navy: #1B3A5C; --wcu-navy-dark: #12283F; --wcu-gold: #D4A017; --wcu-bg: #F7F8FA; --wcu-border: #E5E7EB; }
        body { margin: 0; min-height: 100dvh; background: var(--wcu-bg); font-family: 'Segoe UI', system-ui, sans-serif; color: #1A1A1A; }
        
        .topbar { background: var(--wcu-navy); color: #fff; padding: 14px 0; border-bottom: 3px solid var(--wcu-gold); }
        .topbar-inner { max-width: 1100px; margin: 0 auto; padding: 0 20px; display: flex; align-items: center; gap: 14px; }
        .topbar img { height: 44px; width: 44px; object-fit: contain; background: #fff; border-radius: 6px; padding: 3px; }
        .topbar-title { font-size: 15px; font-weight: 700; }
        .topbar-sub { font-size: 12px; opacity: 0.85; }
        .topbar-right { margin-left: auto; display: flex; gap: 10px; }
        .topbar-right a { color: #fff; text-decoration: none; border: 1px solid rgba(255,255,255,0.4); padding: 7px 15px; border-radius: 8px; font-weight: 600; font-size: 13px; }
        .topbar-right a:hover { background: rgba(255,255,255,0.12); }
        .topbar-right a.primary { background: var(--wcu-gold); border-color: var(--wcu-gold); }
        
        .hero { background: linear-gradient(135deg, var(--wcu-navy) 0%, var(--wcu-navy-dark) 100%); color: #fff; padding: 48px 20px 56px; position: relative; overflow: hidden; }
        .hero::after { content: ""; position: absolute; width: 380px; height: 380px; border-radius: 50%; background: rgba(212,160,23,0.06); top: -140px; right: -120px; }
        .hero-inner { max-width: 850px; margin: 0 auto; position: relative; z-index: 1; }
        .hero-tag { display: inline-block; background: rgba(255,255,255,0.1); border: 1px solid rgba(255,255,255,0.2); padding: 5px 14px; border-radius: 20px; font-size: 11px; font-weight: 700; letter-spacing: 0.6px; text-transform: uppercase; margin-bottom: 16px; }
        .hero h1 { font-size: clamp(24px, 4vw, 34px); font-weight: 800; margin-bottom: 10px; }
        .hero p { font-size: 14.5px; opacity: 0.85; margin: 0; max-width: 640px; line-height: 1.6; }

        .container-main { max-width: 850px; margin: -36px auto 60px; padding: 0 20px; position: relative; z-index: 2; }
        .policy-card { background: #fff; border-radius: 14px; box-shadow: 0 12px 40px rgba(27,58,92,0.08); overflow: hidden; }
        
        .policy-meta { background: #F7F8FA; border-bottom: 1px solid var(--wcu-border); padding: 18px 32px; display: flex; align-items: center; gap: 12px; flex-wrap: wrap; font-size: 13px; color: #6B7280; }
        .policy-meta strong { color: var(--wcu-navy); }
        .policy-meta .dot { color: #D1D5DB; }
        
        .policy-body { padding: 32px 36px 44px; }
        
        .policy-toc { background: #EEF3F9; border-left: 4px solid var(--wcu-gold); border-radius: 10px; padding: 18px 22px; margin-bottom: 32px; }
        .policy-toc h6 { color: var(--wcu-navy); font-weight: 700; font-size: 13px; text-transform: uppercase; letter-spacing: 0.6px; margin: 0 0 10px; }
        .policy-toc ol { margin: 0; padding-left: 22px; font-size: 13.5px; line-height: 1.9; color: #374151; }
        .policy-toc ol a { color: var(--wcu-navy); text-decoration: none; font-weight: 500; }
        .policy-toc ol a:hover { color: var(--wcu-gold); text-decoration: underline; }
        
        .policy-section { padding: 22px 0; border-bottom: 1px solid var(--wcu-border); }
        .policy-section:last-of-type { border-bottom: none; }
        .policy-section h2 { color: var(--wcu-navy); font-size: 17px; font-weight: 700; margin: 0 0 12px; display: flex; align-items: center; gap: 10px; scroll-margin-top: 20px; }
        .policy-section h2 .num { background: var(--wcu-navy); color: #fff; width: 28px; height: 28px; border-radius: 8px; display: inline-flex; align-items: center; justify-content: center; font-size: 13px; font-weight: 800; flex-shrink: 0; }
        .policy-section p { font-size: 14px; line-height: 1.75; color: #4B5563; margin: 0 0 10px; }
        .policy-section ul { font-size: 14px; line-height: 1.75; color: #4B5563; padding-left: 22px; margin: 0 0 10px; }
        .policy-section ul li { margin-bottom: 6px; }
        .policy-section strong { color: #2B3A4A; }
        
        .policy-alert { background: #FFF0F1; border-left: 4px solid #dc3545; border-radius: 8px; padding: 14px 18px; font-size: 13.5px; line-height: 1.6; color: #842029; margin-top: 12px; }
        
        .back-btn { display: inline-flex; align-items: center; gap: 8px; background: var(--wcu-navy); color: #fff; padding: 12px 24px; border-radius: 10px; font-weight: 600; font-size: 14px; text-decoration: none; margin-top: 24px; transition: background 0.15s; }
        .back-btn:hover { background: var(--wcu-navy-dark); color: #fff; }

        @media (max-width: 700px) {
            .policy-body { padding: 24px 20px 32px; }
            .policy-meta { padding: 16px 20px; }
            .policy-section h2 { font-size: 15.5px; }
            .policy-section p, .policy-section ul { font-size: 13.5px; }
        }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University</div>
            <div class="topbar-sub">System Policies</div>
        </div>
        <div class="topbar-right">
            <?php if ($is_logged_in): ?>
                <a href="dashboard.php" class="primary"><i class="bi bi-speedometer2"></i> Dashboard</a>
            <?php else: ?>
                <a href="index.php"><i class="bi bi-house"></i> Home</a>
            <?php endif; ?>
        </div>
    </div>
</header>

<section class="hero">
    <div class="hero-inner">
        <span class="hero-tag">Official Rules</span>
        <h1>System Policies</h1>
        <p>These policies govern how data, payments, and documents are handled within the SIPMS platform.</p>
    </div>
</section>

<main class="container-main">
    <div class="policy-card">
        <div class="policy-meta">
            <span><i class="bi bi-calendar-check"></i> <strong>Effective:</strong> <?php echo date('F j, Y'); ?></span>
            <span class="dot">•</span>
            <span><i class="bi bi-shield-check"></i> <strong>Version:</strong> 1.0</span>
        </div>

        <div class="policy-body">
            <div class="policy-toc">
                <h6><i class="bi bi-list-ul"></i> Contents</h6>
                <ol>
                    <li><a href="#privacy">Data Privacy Policy</a></li>
                    <li><a href="#payment">Payment Policy</a></li>
                    <li><a href="#documents">Document Submission Policy</a></li>
                </ol>
            </div>

            <!-- 1. Privacy -->
            <div class="policy-section" id="privacy">
                <h2><span class="num">1</span> Data Privacy Policy</h2>
                <p>SIPMS is committed to protecting the personal information of all students and staff. By using this system, you agree to the following:</p>
                <ul>
                    <li><strong>Collection:</strong> We collect your name, institution ID, phone number, bank account, and completion letter.</li>
                    <li><strong>Usage:</strong> Your data is used strictly for processing internship payments and will not be shared with third parties.</li>
                    <li><strong>Security:</strong> All passwords are hashed using Bcrypt. Bank details are accessible only to the Finance Office.</li>
                    <li><strong>Audit:</strong> For accountability, all system actions are logged with IP addresses and browser information.</li>
                </ul>
            </div>

            <!-- 2. Payment -->
            <div class="policy-section" id="payment">
                <h2><span class="num">2</span> Payment Policy</h2>
                <p>Internship payments are processed via TeleBirr. The following rules apply:</p>
                <ul>
                    <li><strong>Destination:</strong> Payments are sent exclusively to the TeleBirr phone number provided in your return form.</li>
                    <li><strong>Accuracy:</strong> You are responsible for providing a valid phone number. SIPMS is not liable for funds sent to incorrect numbers.</li>
                    <li><strong>Timeline:</strong> Payments are processed within 7–14 working days after final approval by all offices.</li>
                    <li><strong>Reversals:</strong> Once a TeleBirr transaction is completed, it cannot be reversed by SIPMS.</li>
                </ul>
                <div class="policy-alert">
                    <strong><i class="bi bi-exclamation-triangle-fill"></i> Warning:</strong> Double-check your phone number before submitting. Incorrect details will delay your payment.
                </div>
            </div>

            <!-- 3. Documents -->
            <div class="policy-section" id="documents">
                <h2><span class="num">3</span> Document Submission Policy</h2>
                <p>To ensure integrity, the following rules apply to all uploaded documents:</p>
                <ul>
                    <li><strong>Authenticity:</strong> All completion letters must be signed and stamped by the internship organization.</li>
                    <li><strong>File Types:</strong> Only PDF, JPG, JPEG, and PNG files are accepted. Maximum size is 5 MB.</li>
                    <li><strong>Forgery:</strong> Submitting forged or altered documents will result in immediate account suspension.</li>
                    <li><strong>Deadlines:</strong> Return forms and completion letters must be submitted within 30 days of internship completion.</li>
                </ul>
            </div>

            <div style="text-align:center; margin-top:20px;">
                <p style="font-size:13px; color:#6B7280;">For questions regarding these policies, contact us at <strong><?php echo htmlspecialchars($inst_email); ?></strong></p>
            </div>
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