<?php
session_start();

// 1. Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    die('Unauthorized. Please log in.');
}

// 2. Strict Role Check: ONLY CS Dept and Admin can view this.
// If a student somehow guesses the link, they will be blocked here.
$role = $_SESSION['role'] ?? '';
if (!in_array($role, ['cs_dept', 'admin'], true)) {
    http_response_code(403);
    die('Access denied. Only the CS Department and System Administrator can view confidential grades.');
}

require_once __DIR__ . '/config/db.php';

$return_id = (int)($_GET['id'] ?? 0);
if ($return_id <= 0) die('Invalid request.');

// 3. Find the file path in the database
$stmt = $pdo->prepare("SELECT confidential_grade_path FROM internship_returns WHERE return_id = ? LIMIT 1");
$stmt->execute([$return_id]);
$file_path = $stmt->fetchColumn();

if (!$file_path) {
    die('No confidential grade has been uploaded for this student yet.');
}

// 4. Check if file actually exists on the server
$abs_path = __DIR__ . '/' . $file_path;
if (!file_exists($abs_path)) {
    die('File not found on server. It may have been moved or deleted.');
}

// 5. Force download securely
header('Content-Description: File Transfer');
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="Confidential_Grade_' . $return_id . '.' . pathinfo($abs_path, PATHINFO_EXTENSION) . '"');
header('Expires: 0');
header('Cache-Control: must-revalidate');
header('Pragma: public');
header('Content-Length: ' . filesize($abs_path));
readfile($abs_path);
exit;