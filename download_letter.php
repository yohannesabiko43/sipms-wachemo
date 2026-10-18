<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    die('Unauthorized.');
}

require_once __DIR__ . '/config/db.php';

$user_id = (int)$_SESSION['user_id'];
$role    = $_SESSION['role'];

$letter_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($letter_id <= 0) {
    http_response_code(400);
    die('Invalid request.');
}

$stmt = $pdo->prepare("SELECT * FROM completion_letters WHERE letter_id = ? LIMIT 1");
$stmt->execute([$letter_id]);
$letter = $stmt->fetch();

if (!$letter) {
    http_response_code(404);
    die('File not found.');
}

// ---------- AUTHORIZATION ----------
$authorized = false;
if ($role === 'student' && (int)$letter['student_id'] === $user_id) {
    $authorized = true;
}
$reviewer_roles = ['cs_dept', 'college', 'academic_vp', 'admin_vp', 'industrial_linkage', 'finance', 'admin'];
if (in_array($role, $reviewer_roles, true)) {
    $authorized = true;
}

if (!$authorized) {
    http_response_code(403);
    die('Access denied.');
}

// ---------- PATH TRAVERSAL PREVENTION ----------
$relative = $letter['file_path'];
$base     = realpath(__DIR__);
$absolute = realpath(__DIR__ . '/' . $relative);

// Must resolve AND stay strictly inside the app root
if (
    $absolute === false ||
    $base === false ||
    strpos($absolute, $base . DIRECTORY_SEPARATOR) !== 0
) {
    http_response_code(404);
    die('File not found.');
}

if (!is_file($absolute)) {
    http_response_code(404);
    die('File not found.');
}

// ---------- HARD EXTENSION WHITELIST ----------
$ext = strtolower(pathinfo($absolute, PATHINFO_EXTENSION));
$mime_map = [
    'pdf'  => 'application/pdf',
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png'  => 'image/png',
];

if (!isset($mime_map[$ext])) {
    http_response_code(403);
    die('File type not allowed.');
}

$mime = $mime_map[$ext];

// ---------- AUDIT LOG ----------
try {
    $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_id, target_type, ip_address, user_agent) VALUES (?, 'DOWNLOAD_LETTER', ?, 'completion_letter', ?, ?)");
    $log->execute([
        $user_id,
        $letter_id,
        $_SERVER['REMOTE_ADDR'] ?? null,
        $_SERVER['HTTP_USER_AGENT'] ?? null,
    ]);
} catch (Exception $e) { /* silent — never block download for a logging error */ }

// ---------- SAFE HEADERS ----------
// Sanitize filename so a stray quote or newline in the DB path can't break out
$filename = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($absolute));

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($absolute));
header('Content-Disposition: inline; filename="' . $filename . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store, no-cache, must-revalidate');
header('Pragma: no-cache');

readfile($absolute);
exit;