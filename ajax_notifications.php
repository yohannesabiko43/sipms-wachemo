<?php
session_start();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    exit;
}

$user_id = (int)$_SESSION['user_id'];

// Get unread count
$stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE recipient_id = ? AND is_read = 0");
$stmt->execute([$user_id]);
$unread_count = (int)$stmt->fetchColumn();

// Get latest 5 notifications for dropdown
$stmt = $pdo->prepare("SELECT * FROM notifications WHERE recipient_id = ? ORDER BY notif_id DESC LIMIT 5");
$stmt->execute([$user_id]);
$latest = $stmt->fetchAll();

header('Content-Type: application/json');

$response = [
    'count' => $unread_count,
    'html' => ''
];

if (empty($latest)) {
    $response['html'] = '<div style="text-align:center; padding:20px; color:#9CA3AF; font-size:13px;"><i class="bi bi-bell-slash" style="font-size:24px; display:block; margin-bottom:8px;"></i>No notifications yet.</div>';
} else {
    foreach ($latest as $i => $n) {
        // We use the render_notification function from helpers.php
        $response['html'] .= render_notification($n, $i);
    }
}

echo json_encode($response);
exit;