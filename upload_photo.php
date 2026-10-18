<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

$user_id = (int)$_SESSION['user_id'];

// Only accept POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: dashboard.php');
    exit;
}

// CSRF check
if (!csrf_verify($_POST['csrf_token'] ?? '')) {
    flash_set('error', 'Security check failed', 'Please try again.');
    header('Location: dashboard.php');
    exit;
}

$action = $_POST['action'] ?? '';

// ============ REMOVE PHOTO ============
if ($action === 'remove') {
    $stmt = $pdo->prepare("SELECT profile_photo FROM users WHERE user_id = ?");
    $stmt->execute([$user_id]);
    $old = $stmt->fetchColumn();

    if ($old && file_exists(__DIR__ . '/' . $old)) {
        @unlink(__DIR__ . '/' . $old);
    }

    $upd = $pdo->prepare("UPDATE users SET profile_photo = NULL WHERE user_id = ?");
    $upd->execute([$user_id]);

    try {
        $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_id, target_type, ip_address) VALUES (?, 'REMOVE_PROFILE_PHOTO', ?, 'user', ?)");
        $log->execute([$user_id, $user_id, $_SERVER['REMOTE_ADDR'] ?? null]);
    } catch (Exception $e) { /* silent */ }

    flash_set('success', 'Photo removed', 'Your profile photo has been deleted.');
    header('Location: dashboard.php');
    exit;
}

// ============ UPLOAD PHOTO ============
if (!isset($_FILES['photo']) || $_FILES['photo']['error'] !== UPLOAD_ERR_OK) {
    flash_set('error', 'No photo selected', 'Please choose a file first.');
    header('Location: dashboard.php');
    exit;
}

$file = $_FILES['photo'];
$ext  = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

$allowed  = ['jpg', 'jpeg', 'png'];
$max_size = 4 * 1024 * 1024; // 4 MB 

if (!in_array($ext, $allowed, true)) {
    flash_set('error', 'Invalid file type', 'Only JPG, JPEG, or PNG files are allowed.');
    header('Location: dashboard.php');
    exit;
}

if ($file['size'] > $max_size) {
    $size_mb = round($file['size'] / 1024 / 1024, 2);
   flash_set('error', 'File too large', "Your photo is {$size_mb} MB — the maximum is 4 MB.");
    header('Location: dashboard.php');
    exit;
}

// Ensure folder exists
$dir = __DIR__ . '/uploads/profiles';
if (!is_dir($dir)) {
    @mkdir($dir, 0755, true);
}

$new_name = 'user_' . $user_id . '_' . time() . '.' . $ext;
$dest     = $dir . '/' . $new_name;

if (!move_uploaded_file($file['tmp_name'], $dest)) {
    flash_set('error', 'Upload failed', 'Could not save the file. Please try again.');
    header('Location: dashboard.php');
    exit;
}

// Delete old photo if any
$stmt = $pdo->prepare("SELECT profile_photo FROM users WHERE user_id = ?");
$stmt->execute([$user_id]);
$old = $stmt->fetchColumn();
if ($old && file_exists(__DIR__ . '/' . $old)) {
    @unlink(__DIR__ . '/' . $old);
}

// Save new path
$rel_path = 'uploads/profiles/' . $new_name;
$upd = $pdo->prepare("UPDATE users SET profile_photo = ? WHERE user_id = ?");
$upd->execute([$rel_path, $user_id]);

// Audit log
try {
    $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_id, target_type, ip_address) VALUES (?, 'UPLOAD_PROFILE_PHOTO', ?, 'user', ?)");
    $log->execute([$user_id, $user_id, $_SERVER['REMOTE_ADDR'] ?? null]);
} catch (Exception $e) { /* silent */ }

flash_set('success', 'Photo updated', 'Your new profile photo is now live.');
header('Location: dashboard.php');
exit;