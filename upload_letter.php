<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if ($_SESSION['role'] !== 'student') {
    header('Location: dashboard.php');
    exit;
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

$user_id   = (int)$_SESSION['user_id'];
$full_name = $_SESSION['full_name'];
$inst_id   = $_SESSION['institution_id'];

$message = '';
$message_type = '';

// ---------- Load upload policy from settings ----------
$MAX_UPLOAD_MB = 5;
$ALLOWED_TYPES = ['pdf', 'jpg', 'jpeg', 'png'];
try {
    $row = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'max_upload_mb' LIMIT 1")->fetch();
    if ($row && is_numeric($row['setting_value'])) {
        $MAX_UPLOAD_MB = max(1, (int)$row['setting_value']);
    }
    $row2 = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'allowed_file_types' LIMIT 1")->fetch();
    if ($row2 && trim($row2['setting_value']) !== '') {
        $parsed = array_filter(array_map(function($e) {
            return strtolower(trim(str_replace('.', '', $e)));
        }, explode(',', $row2['setting_value'])));
        if (!empty($parsed)) {
            $ALLOWED_TYPES = array_values($parsed);
        }
    }
} catch (Exception $e) { /* keep fallbacks */ }

$max_size = $MAX_UPLOAD_MB * 1024 * 1024;
$accept_attr = '.' . implode(',.', $ALLOWED_TYPES);
$types_display = strtoupper(implode(', ', $ALLOWED_TYPES));

// Load return form
$stmt = $pdo->prepare("SELECT * FROM internship_returns WHERE student_id = ? ORDER BY return_id DESC LIMIT 1");
$stmt->execute([$user_id]);
$my_return = $stmt->fetch();

// Load latest letter
$stmt = $pdo->prepare("SELECT * FROM completion_letters WHERE student_id = ? ORDER BY letter_id DESC LIMIT 1");
$stmt->execute([$user_id]);
$existing_letter = $stmt->fetch();

// Load latest payment request to check rejection
$stmt = $pdo->prepare("SELECT * FROM payment_requests WHERE student_id = ? ORDER BY request_id DESC LIMIT 1");
$stmt->execute([$user_id]);
$latest_request = $stmt->fetch();

$is_rejected = ($latest_request && $latest_request['status'] === 'rejected');
$rejection_reason = $is_rejected ? ($latest_request['rejection_reason'] ?? '') : '';

$can_upload = $my_return && ((!$existing_letter) || $is_rejected);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $can_upload) {

    // ---------- CSRF CHECK ----------
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        $message = 'Security check failed. Please refresh the page and try again.';
        $message_type = 'error';
    } else {

                if (!isset($_FILES['letter']) || $_FILES['letter']['error'] !== UPLOAD_ERR_OK) {
            $message = "$full_name, please choose a file to upload.";
            $message_type = 'error';
        } else {
            $file = $_FILES['letter'];
            $ext  = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

            if (!in_array($ext, $ALLOWED_TYPES, true)) {
                $message = "$full_name, only $types_display files are allowed. Your file has a .$ext extension.";
                $message_type = 'error';
            } elseif ($file['size'] > $max_size) {
                $size_mb = round($file['size'] / 1024 / 1024, 2);
                $message = "$full_name, your file is {$size_mb} MB — the maximum is {$MAX_UPLOAD_MB} MB. Please upload a smaller file.";
                $message_type = 'error';
            } else { 
                $new_name  = 'letter_' . $user_id . '_' . time() . '.' . $ext;
                $dest_path = __DIR__ . '/uploads/letters/' . $new_name;

                if (move_uploaded_file($file['tmp_name'], $dest_path)) {
                    try {
                        if ($existing_letter && $is_rejected) {
                            // Delete old physical file
                            $old_path = __DIR__ . '/' . $existing_letter['file_path'];
                            if (file_exists($old_path)) {
                                @unlink($old_path);
                            }

                            $upd = $pdo->prepare("
                                UPDATE completion_letters
                                SET file_path = ?, file_type = ?, is_verified = 0, uploaded_at = NOW()
                                WHERE letter_id = ?
                            ");
                            $upd->execute(['uploads/letters/' . $new_name, $ext, $existing_letter['letter_id']]);

                            $action = 'REUPLOAD_LETTER';
                            $success_msg = 'Completion letter re-uploaded successfully!';
                        } else {
                            $ins = $pdo->prepare("
                                INSERT INTO completion_letters (return_id, student_id, file_path, file_type, is_verified)
                                VALUES (?, ?, ?, ?, 0)
                            ");
                            $ins->execute([$my_return['return_id'], $user_id, 'uploads/letters/' . $new_name, $ext]);

                            $action = 'UPLOAD_LETTER';
                            $success_msg = 'Completion letter uploaded successfully!';
                        }

                        $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_type, ip_address) VALUES (?, ?, 'completion_letter', ?)");
                        $log->execute([$user_id, $action, $_SERVER['REMOTE_ADDR'] ?? null]);

                        if ($is_rejected) {
                            notify_role($pdo, 'cs_dept', "$full_name ($inst_id) re-uploaded their completion letter (corrected after rejection).");
                        } else {
                            notify_role($pdo, 'cs_dept', "$full_name ($inst_id) uploaded their completion letter — ready for batch.");
                        }

                        $message = $success_msg;
                        $message_type = 'success';

                       $re_stmt = $pdo->prepare("SELECT * FROM completion_letters WHERE student_id = ? ORDER BY letter_id DESC LIMIT 1");
                        $re_stmt->execute([$user_id]);
                        $existing_letter = $re_stmt->fetch();
                        $is_rejected = false;
                        $can_upload = false;

                    } catch (Exception $e) {
                        $message = 'Upload failed. Please try again.';
                        $message_type = 'error';
                    }
                } else {
                    $message = 'Upload failed. Please try again.';
                    $message_type = 'error';
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Upload Completion Letter — SIPMS</title>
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
        .page-title { color: var(--wcu-navy); font-weight: 700; font-size: 22px; margin-bottom: 4px; }
        .page-sub { color: #6B7280; font-size: 14px; margin-bottom: 24px; }

        .rejection-banner {
            background: #FFF0F1;
            border-left: 5px solid #dc3545;
            border-radius: 10px;
            padding: 16px 20px;
            margin-bottom: 20px;
        }
        .rejection-banner h6 { color: #842029; font-weight: 700; font-size: 15px; margin-bottom: 8px; }
        .rejection-banner p { font-size: 14px; color: #5B2A2E; margin: 0; }

        .form-card { background: #fff; border-radius: 12px; padding: 32px; box-shadow: 0 8px 30px rgba(27,58,92,0.06); }

        .upload-zone {
            display: block;
            border: 2px dashed var(--wcu-border);
            border-radius: 12px;
            padding: 40px 20px;
            text-align: center;
            background: #FAFBFC;
            transition: 0.2s;
            cursor: pointer;
        }
        .upload-zone:hover { border-color: var(--wcu-navy); background: #F4F7FA; }
        .upload-zone i { font-size: 44px; color: var(--wcu-navy); }
        .upload-zone h6 { margin-top: 12px; color: var(--wcu-navy); font-weight: 600; }
        .upload-zone p { color: #6B7280; font-size: 13px; margin-bottom: 0; }
        .upload-zone input[type="file"] { display: none; }

        .file-info {
            display: none;
            margin-top: 16px;
            padding: 12px 16px;
            background: #EEF3F9;
            border-radius: 8px;
            font-size: 14px;
            color: var(--wcu-navy);
        }

        .policy-box {
            background: #F4F5F7;
            border-left: 4px solid var(--wcu-gold);
            border-radius: 6px;
            padding: 12px 16px;
            font-size: 13px;
            color: #4B5563;
            margin-top: 16px;
        }
        .policy-box strong { color: var(--wcu-navy); }

        .btn-submit {
            background: var(--wcu-navy); color: #fff; border: none;
            padding: 14px 28px; border-radius: 10px; font-weight: 600; font-size: 15px;
            min-height: 52px; margin-top: 20px;
        }
        .btn-submit:hover { background: var(--wcu-navy-dark); color: #fff; }
        .btn-submit:disabled { opacity: 0.6; cursor: not-allowed; }
        .btn-back {
            background: #fff; color: var(--wcu-navy);
            border: 1.5px solid var(--wcu-border); padding: 14px 22px;
            border-radius: 10px; font-weight: 600; text-decoration: none;
            display: inline-block; min-height: 52px; line-height: 22px; margin-top: 20px;
        }
        .btn-back:hover { background: #F4F5F7; color: var(--wcu-navy); }

        .info-box { background: #F4F5F7; border-left: 4px solid var(--wcu-gold); padding: 16px 20px; border-radius: 6px; font-size: 14px; color: #374151; margin-bottom: 24px; }
        .info-box strong { color: var(--wcu-navy); }

        @media (max-width: 700px) { .form-card { padding: 22px 18px; } .topbar-title { font-size: 13px; } .topbar-sub { display: none; } }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University — SIPMS</div>
            <div class="topbar-sub">Upload Completion Letter</div>
        </div>
        <div class="topbar-right">
            <a href="dashboard.php"><i class="bi bi-arrow-left"></i> Back</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">

    <div class="page-title">Upload Completion Letter</div>
    <div class="page-sub">Upload the official letter from your internship organization.</div>

    <?php if ($message): ?>
        <div class="alert <?php echo $message_type === 'success' ? 'alert-success' : 'alert-danger'; ?>" style="font-size:14px;">
            <?php echo htmlspecialchars($message); ?>
        </div>
    <?php endif; ?>

    <?php if ($is_rejected && $existing_letter): ?>
        <div class="rejection-banner">
            <h6><i class="bi bi-exclamation-triangle-fill"></i> Your previous submission was rejected</h6>
            <p><strong>Reason:</strong> <?php echo htmlspecialchars($rejection_reason ?: 'Not specified'); ?></p>
            <p style="margin-top:8px;">If your letter was the problem, please upload a corrected copy below.</p>
        </div>
    <?php endif; ?>

    <?php if (!$my_return): ?>

        <div class="form-card">
            <div class="info-box">
                You must <strong>submit your return form</strong> before uploading a completion letter.
            </div>
            <a href="submit_return.php" class="btn-submit" style="text-decoration:none;display:inline-block;">
                Go to Return Form
            </a>
        </div>

    <?php elseif ($can_upload): ?>

        <div class="form-card">
            <?php if ($existing_letter && $is_rejected): ?>
                <div class="info-box">
                    <strong>Current letter:</strong> <?php echo htmlspecialchars(basename($existing_letter['file_path'])); ?><br>
                    <span style="font-size:13px;">Uploading a new one will replace it.</span>
                </div>
            <?php endif; ?>

            <form method="POST" action="upload_letter.php" enctype="multipart/form-data" id="uploadForm">
                <?php echo csrf_field(); ?>

                <label for="letter" class="upload-zone" id="dropZone">
                    <i class="bi bi-cloud-arrow-up"></i>
                    <h6>Click to choose a file</h6>
                    <p><?php echo htmlspecialchars($types_display); ?> &middot; Max <?php echo (int)$MAX_UPLOAD_MB; ?> MB</p>
                    <input type="file" name="letter" id="letter"
                           accept="<?php echo htmlspecialchars($accept_attr); ?>" required>
                </label>

                <div class="file-info" id="fileInfo"></div>

                <div class="policy-box">
                    <i class="bi bi-info-circle"></i>
                    <strong>Upload policy:</strong>
                    <?php echo htmlspecialchars($types_display); ?> files, max <?php echo (int)$MAX_UPLOAD_MB; ?> MB.
                    <?php if ($existing_letter && $is_rejected): ?>
                        This will replace your previous letter.
                    <?php endif; ?>
                </div>

                <button type="submit" class="btn-submit" id="submitBtn" disabled>
                    <i class="bi bi-upload"></i> <?php echo ($existing_letter && $is_rejected) ? 'Replace & Re-upload' : 'Upload Letter'; ?>
                </button>
                <a href="dashboard.php" class="btn-back">Cancel</a>

            </form>
        </div>

    <?php else: ?>

        <div class="form-card">
            <div class="info-box">
                <strong><i class="bi bi-check-circle-fill" style="color:#198754;"></i> Letter already uploaded</strong>
                <div style="margin-top:10px;">
                    <div><strong>File:</strong> <?php echo htmlspecialchars(basename($existing_letter['file_path'])); ?></div>
                    <div><strong>Type:</strong> <?php echo htmlspecialchars($existing_letter['file_type']); ?></div>
                    <div><strong>Uploaded:</strong> <?php echo htmlspecialchars($existing_letter['uploaded_at']); ?></div>
                    <div><strong>Verified:</strong> <?php echo $existing_letter['is_verified'] ? 'Yes' : 'Not yet'; ?></div>
                </div>
            </div>
            <a href="dashboard.php" class="btn-back">Back to Dashboard</a>
        </div>

    <?php endif; ?>

</main>

<script>
const input = document.getElementById('letter');
const info  = document.getElementById('fileInfo');
const btn   = document.getElementById('submitBtn');

if (input) {
    input.addEventListener('change', () => {
        if (input.files.length > 0) {
            const f = input.files[0];
            const sizeKB = (f.size / 1024).toFixed(1);
            info.style.display = 'block';
            info.innerHTML = '<i class="bi bi-file-earmark-check"></i> <strong>' + f.name + '</strong> (' + sizeKB + ' KB)';
            btn.disabled = false;
        } else {
            info.style.display = 'none';
            btn.disabled = true;
        }
    });
}
</script>

</body>
</html>