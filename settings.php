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

$user_id   = (int)$_SESSION['user_id'];
$full_name = $_SESSION['full_name'];

$message = '';
$message_type = '';

// Handle save
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        $message = 'Security check failed. Please refresh the page and try again.';
        $message_type = 'error';
    } else {
        $daily_rate       = trim($_POST['daily_rate'] ?? '');
        $monthly_rate     = trim($_POST['monthly_rate'] ?? '');
        $inst_name        = trim($_POST['institution_name'] ?? '');
        $support          = trim($_POST['support_email'] ?? '');
        $inst_address     = trim($_POST['institution_address'] ?? '');
        $inst_phone       = trim($_POST['institution_phone'] ?? '');
        $telegram_chat    = trim($_POST['telegram_chat'] ?? '');
        $telegram_channel = trim($_POST['telegram_channel'] ?? '');
        $youtube_channel  = trim($_POST['youtube_channel'] ?? '');
        $max_upload_mb    = trim($_POST['max_upload_mb'] ?? '');
        $allowed_types    = trim($_POST['allowed_file_types'] ?? '');
        $service_fee      = trim($_POST['telebirr_service_fee'] ?? '');
        $min_amount       = trim($_POST['min_payment_amount'] ?? '');
        
        // NEW SETTINGS (Checkboxes)
        $maintenance_mode  = isset($_POST['maintenance_mode']) ? '1' : '0';
        $registration_open = isset($_POST['registration_open']) ? '1' : '0';

        if (!is_numeric($daily_rate) || (float)$daily_rate <= 0) {
            $message = 'Daily rate must be a positive number.';
            $message_type = 'error';
        } elseif (!is_numeric($monthly_rate) || (float)$monthly_rate <= 0) {
            $message = 'Monthly rate must be a positive number.';
            $message_type = 'error';
        } elseif ($inst_name === '') {
            $message = 'Institution name cannot be empty.';
            $message_type = 'error';
        } elseif (!is_numeric($max_upload_mb) || (int)$max_upload_mb < 1 || (int)$max_upload_mb > 50) {
            $message = 'Max upload size must be between 1 and 50 MB.';
            $message_type = 'error';
        } elseif ($allowed_types === '') {
            $message = 'Allowed file types cannot be empty.';
            $message_type = 'error';
        } elseif (!is_numeric($service_fee) || (float)$service_fee < 0) {
            $message = 'Service fee must be zero or positive.';
            $message_type = 'error';
        } elseif (!is_numeric($min_amount) || (float)$min_amount <= 0) {
            $message = 'Minimum payment amount must be a positive number.';
            $message_type = 'error';
        } else {
            try {
                $pdo->beginTransaction();

                $upd = $pdo->prepare("UPDATE system_settings SET setting_value = ? WHERE setting_key = ?");
                $upd->execute([number_format((float)$daily_rate, 2, '.', ''), 'daily_rate']);
                $upd->execute([number_format((float)$monthly_rate, 2, '.', ''), 'monthly_rate']);
                $upd->execute([$inst_name, 'institution_name']);
                $upd->execute([$support, 'support_email']);
                $upd->execute([$inst_address, 'institution_address']);
                $upd->execute([$inst_phone, 'institution_phone']);
                $upd->execute([$telegram_chat, 'telegram_chat']);
                $upd->execute([$telegram_channel, 'telegram_channel']);
                $upd->execute([$youtube_channel, 'youtube_channel']);
                $upd->execute([(string)(int)$max_upload_mb, 'max_upload_mb']);
                $upd->execute([$allowed_types, 'allowed_file_types']);
                $upd->execute([number_format((float)$service_fee, 2, '.', ''), 'telebirr_service_fee']);
                $upd->execute([number_format((float)$min_amount, 2, '.', ''), 'min_payment_amount']);
                
                // Save new settings
                $upd->execute([$maintenance_mode, 'maintenance_mode']);
                $upd->execute([$registration_open, 'registration_open']);

                $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_type, ip_address) VALUES (?, 'UPDATE_SETTINGS', 'system', ?)");
                $log->execute([$user_id, $_SERVER['REMOTE_ADDR'] ?? null]);

                $pdo->commit();

                $message = 'Settings updated successfully.';
                $message_type = 'success';

            } catch (Exception $e) {
                $pdo->rollBack();
                $message = 'Failed to save settings. Please try again.';
                $message_type = 'error';
            }
        }
    }
}

// Load current settings
$settings = [];
try {
    $rows = $pdo->query("SELECT setting_key, setting_value FROM system_settings")->fetchAll();
    foreach ($rows as $r) {
        $settings[$r['setting_key']] = $r['setting_value'];
    }
} catch (Exception $e) {
    $settings = [];
}

$daily_rate       = $settings['daily_rate']           ?? '100';
$monthly_rate     = $settings['monthly_rate']         ?? '3000';
$inst_name        = $settings['institution_name']     ?? 'Wachemo University';
$support          = $settings['support_email']        ?? 'wachemosu@gmail.com';
$inst_address     = $settings['institution_address']  ?? 'Hosanna, Ethiopia';
$inst_phone       = $settings['institution_phone']    ?? '+251 465551910';
$telegram_chat    = $settings['telegram_chat']        ?? 'WCUSU_Chat';
$telegram_channel = $settings['telegram_channel']     ?? 'https://t.me/WCUSU';
$youtube_channel  = $settings['youtube_channel']      ?? 'https://youtube.com/@wachemosu2026';
$max_upload_mb    = $settings['max_upload_mb']        ?? '5';
$allowed_types    = $settings['allowed_file_types']   ?? 'pdf,jpg,jpeg,png';
$service_fee      = $settings['telebirr_service_fee'] ?? '0';
$min_amount       = $settings['min_payment_amount']   ?? '1';

// New settings
$maintenance_mode  = $settings['maintenance_mode']  ?? '0';
$registration_open = $settings['registration_open'] ?? '1';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>System Settings — SIPMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <?php echo notification_css(); ?>
    <style>
        :root { --wcu-navy: #1B3A5C; --wcu-navy-dark: #12283F; --wcu-gold: #D4A017; --wcu-bg: #F7F8FA; --wcu-border: #E5E7EB; }
        body { margin: 0; min-height: 100dvh; background: var(--wcu-bg); font-family: 'Segoe UI', system-ui, sans-serif; }
        .topbar { background: var(--wcu-navy); color: #fff; padding: 12px 0; border-bottom: 3px solid var(--wcu-gold); }
        .topbar-inner { max-width: 900px; margin: 0 auto; padding: 0 20px; display: flex; align-items: center; gap: 14px; }
        .topbar img { height: 44px; width: 44px; object-fit: contain; background: #fff; border-radius: 4px; padding: 3px; }
        .topbar-title { font-size: 15px; font-weight: 600; }
        .topbar-sub { font-size: 12px; opacity: 0.85; }
        .topbar-right { margin-left: auto; display: flex; gap: 10px; align-items: center; font-size: 13px; }
        .topbar-right a { color: #fff; text-decoration: none; border: 1px solid rgba(255,255,255,0.4); padding: 6px 14px; border-radius: 6px; }
        .topbar-right a:hover { background: rgba(255,255,255,0.1); }

        .container-main { max-width: 900px; margin: 30px auto; padding: 0 20px; }
        .page-title { color: var(--wcu-navy); font-weight: 700; font-size: 22px; margin-bottom: 6px; }
        .page-sub { color: #6B7280; font-size: 14px; margin-bottom: 24px; }

        .form-card { background: #fff; border-radius: 12px; padding: 32px; box-shadow: 0 8px 30px rgba(27,58,92,0.06); }

        .form-section {
            border-bottom: 1px solid var(--wcu-border);
            padding-bottom: 24px;
            margin-bottom: 24px;
        }
        .form-section:last-of-type {
            border-bottom: none;
            padding-bottom: 0;
            margin-bottom: 20px;
        }
        .form-section h5 {
            color: var(--wcu-navy);
            font-weight: 700;
            font-size: 15px;
            margin-bottom: 6px;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .form-section p.help {
            font-size: 13px;
            color: #6B7280;
            margin-bottom: 16px;
        }

        .form-label { font-size: 13px; font-weight: 600; color: #2B3A4A; margin-bottom: 6px; }
        .form-control { font-size: 15px; padding: 12px 14px; border: 1.5px solid var(--wcu-border); border-radius: 8px; }
        .form-control:focus { border-color: var(--wcu-navy); box-shadow: 0 0 0 4px rgba(27,58,92,0.08); }
        .input-group-text {
            background: #EEF3F9;
            border: 1.5px solid var(--wcu-border);
            border-right: none;
            border-radius: 8px 0 0 8px;
            font-size: 13px;
            font-weight: 700;
            color: var(--wcu-navy);
            padding: 0 14px;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .input-group-text i { font-size: 15px; }
        .input-group .form-control { border-radius: 0 8px 8px 0; }

        .hint-box {
            background: #FFF8E1;
            border-left: 4px solid var(--wcu-gold);
            padding: 12px 16px;
            border-radius: 8px;
            font-size: 13px;
            color: #7A5A00;
            margin-top: 8px;
        }
        .hint-box strong { color: #4A3800; }

        /* TOGGLE SWITCHES */
        .toggle-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            background: #F8FAFC;
            border: 1px solid var(--wcu-border);
            border-radius: 10px;
            padding: 16px 20px;
            margin-bottom: 12px;
            transition: background 0.2s;
        }
        .toggle-row:hover { background: #F4F5F7; }
        .toggle-info h6 { margin: 0 0 4px; font-weight: 700; color: var(--wcu-navy); font-size: 14px; }
        .toggle-info p { margin: 0; font-size: 12px; color: #6B7280; }
        
        .form-check-input {
            width: 3em;
            height: 1.5em;
            cursor: pointer;
            border-color: #9CA3AF;
        }
        .form-check-input:checked { background-color: var(--wcu-navy); border-color: var(--wcu-navy); }
        .form-check-input:focus { box-shadow: 0 0 0 3px rgba(27,58,92,0.15); border-color: var(--wcu-navy); }

        .btn-save {
            background: var(--wcu-navy); color: #fff; border: none;
            padding: 14px 32px; border-radius: 10px; font-weight: 600; font-size: 15px;
            min-height: 50px; display: inline-flex; align-items: center; gap: 8px;
        }
        .btn-save:hover { background: var(--wcu-navy-dark); color: #fff; }
        .btn-back {
            background: #fff; color: var(--wcu-navy);
            border: 1.5px solid var(--wcu-border); padding: 14px 22px;
            border-radius: 10px; font-weight: 600; text-decoration: none;
            display: inline-block; min-height: 50px; line-height: 22px;
        }
        .btn-back:hover { background: #F4F5F7; color: var(--wcu-navy); }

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
            <div class="topbar-sub">System Settings</div>
        </div>
        <div class="topbar-right">
            <a href="admin.php"><i class="bi bi-arrow-left"></i> Admin Panel</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">

    <div class="page-title">System Settings</div>
    <div class="page-sub">Configure system locks, payment rates, and institution details.</div>

    <?php if ($message): ?>
        <div class="alert <?php echo $message_type === 'success' ? 'alert-success' : 'alert-danger'; ?>" style="font-size:14px;">
            <?php echo htmlspecialchars($message); ?>
        </div>
    <?php endif; ?>

    <div class="form-card">
        <form method="POST" action="settings.php">
            <?php echo csrf_field(); ?>

            <!-- ============ 0. SYSTEM CONTROLS (NEW) ============ -->
            <div class="form-section">
                <h5><i class="bi bi-shield-lock-fill"></i> System Controls & Locks</h5>
                <p class="help">Instantly lock the system for maintenance or close new student registrations.</p>

                <div class="toggle-row">
                    <div class="toggle-info">
                        <h6>Maintenance Mode</h6>
                        <p>If ON, the entire site goes offline. Only Admins can log in.</p>
                    </div>
                    <div class="form-check form-switch" style="margin:0; min-height:auto;">
                        <input class="form-check-input" type="checkbox" name="maintenance_mode" id="maintenance_mode" <?php echo $maintenance_mode === '1' ? 'checked' : ''; ?>>
                    </div>
                </div>

                <div class="toggle-row">
                    <div class="toggle-info">
                        <h6>Registration Open</h6>
                        <p>If OFF, students cannot create new accounts. Existing users can still log in.</p>
                    </div>
                    <div class="form-check form-switch" style="margin:0; min-height:auto;">
                        <input class="form-check-input" type="checkbox" name="registration_open" id="registration_open" <?php echo $registration_open === '1' ? 'checked' : ''; ?>>
                    </div>
                </div>
            </div>

            <!-- ============ 1. INSTITUTION INFORMATION ============ -->
            <div class="form-section">
                <h5><i class="bi bi-building"></i> Institution Information</h5>
                <p class="help">Official contact details displayed across the system.</p>

                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label">Institution Name</label>
                        <input type="text" name="institution_name" class="form-control" required
                               value="<?php echo htmlspecialchars($inst_name); ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Support Email</label>
                        <input type="email" name="support_email" class="form-control"
                               value="<?php echo htmlspecialchars($support); ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Institution Address</label>
                        <input type="text" name="institution_address" class="form-control"
                               value="<?php echo htmlspecialchars($inst_address); ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Contact Phone</label>
                        <input type="text" name="institution_phone" class="form-control"
                               value="<?php echo htmlspecialchars($inst_phone); ?>">
                    </div>
                </div>
            </div>

            <!-- ============ 2. SOCIAL & SUPPORT LINKS ============ -->
            <div class="form-section">
                <h5><i class="bi bi-share-fill"></i> Social &amp; Support Links</h5>
                <p class="help">Official Wachemo University Student Union channels — displayed on the home page footer.</p>

                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label">Telegram Chat</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="bi bi-telegram"></i></span>
                            <input type="text" name="telegram_chat" class="form-control"
                                   placeholder="WCUSU_Chat"
                                   value="<?php echo htmlspecialchars($telegram_chat); ?>">
                        </div>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label">Telegram Channel</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="bi bi-telegram"></i></span>
                            <input type="text" name="telegram_channel" class="form-control"
                                   placeholder="https://t.me/WCUSU"
                                   value="<?php echo htmlspecialchars($telegram_channel); ?>">
                        </div>
                    </div>

                    <div class="col-md-4">
                        <label class="form-label">YouTube Channel</label>
                        <div class="input-group">
                            <span class="input-group-text"><i class="bi bi-youtube"></i></span>
                            <input type="text" name="youtube_channel" class="form-control"
                                   placeholder="https://youtube.com/@..."
                                   value="<?php echo htmlspecialchars($youtube_channel); ?>">
                        </div>
                    </div>
                </div>
            </div>

            <!-- ============ 3. PAYMENT CONFIGURATION ============ -->
            <div class="form-section">
                <h5><i class="bi bi-cash-coin"></i> Payment Configuration</h5>
                <p class="help">Used to auto-calculate internship payment amounts.</p>

                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label">Daily Rate</label>
                        <div class="input-group">
                            <span class="input-group-text">ETB / day</span>
                            <input type="number" name="daily_rate" class="form-control"
                                   step="0.01" min="1" required
                                   value="<?php echo htmlspecialchars($daily_rate); ?>">
                        </div>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label">Monthly Rate <span style="color:#9CA3AF;font-weight:400;">(reference)</span></label>
                        <div class="input-group">
                            <span class="input-group-text">ETB / month</span>
                            <input type="number" name="monthly_rate" class="form-control"
                                   step="0.01" min="1" required
                                   value="<?php echo htmlspecialchars($monthly_rate); ?>">
                        </div>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label">TeleBirr Service Fee</label>
                        <div class="input-group">
                            <span class="input-group-text">ETB</span>
                            <input type="number" name="telebirr_service_fee" class="form-control"
                                   step="0.01" min="0" required
                                   value="<?php echo htmlspecialchars($service_fee); ?>">
                        </div>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label">Minimum Payment Amount</label>
                        <div class="input-group">
                            <span class="input-group-text">ETB</span>
                            <input type="number" name="min_payment_amount" class="form-control"
                                   step="0.01" min="1" required
                                   value="<?php echo htmlspecialchars($min_amount); ?>">
                        </div>
                    </div>
                </div>
            </div>

            <!-- ============ 4. UPLOAD & FILES ============ -->
            <div class="form-section">
                <h5><i class="bi bi-cloud-upload"></i> Upload &amp; Files</h5>
                <p class="help">Controls what students can upload as completion letters.</p>

                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label">Max Upload Size</label>
                        <div class="input-group">
                            <span class="input-group-text">MB</span>
                            <input type="number" name="max_upload_mb" class="form-control"
                                   min="1" max="50" step="1" required
                                   value="<?php echo htmlspecialchars($max_upload_mb); ?>">
                        </div>
                    </div>

                    <div class="col-md-6">
                        <label class="form-label">Allowed File Types</label>
                        <input type="text" name="allowed_file_types" class="form-control" required
                               value="<?php echo htmlspecialchars($allowed_types); ?>">
                    </div>
                </div>
            </div>

            <div style="display:flex;gap:10px;flex-wrap:wrap;">
                <button type="submit" class="btn-save">
                    <i class="bi bi-check-circle"></i> Save Settings
                </button>
                <a href="admin.php" class="btn-back">Cancel</a>
            </div>

        </form>
    </div>

</main>

</body>
</html>