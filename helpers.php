<?php
// Shared helper functions for SIPMS

function csrf_token() {
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf_token'];
}

function csrf_field() {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars(csrf_token()) . '">';
}

function csrf_verify($token) {
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    if (empty($_SESSION['csrf_token']) || empty($token)) return false;
    return hash_equals($_SESSION['csrf_token'], $token);
}

function notify_role($pdo, $role, $message, $type = 'info') {
    $stmt = $pdo->prepare("SELECT user_id FROM users WHERE role = ? AND account_status = 'active'");
    $stmt->execute([$role]);
    $users = $stmt->fetchAll();
    if (empty($users)) return;
    $ins = $pdo->prepare("INSERT INTO notifications (recipient_id, message, type) VALUES (?, ?, ?)");
    foreach ($users as $u) {
        $ins->execute([(int)$u['user_id'], $message, $type]);
    }
}

function fetch_notifications($pdo, $user_id, $limit = 6) {
    $limit = (int)$limit;
    $stmt = $pdo->prepare("SELECT * FROM notifications WHERE recipient_id = ? ORDER BY notif_id DESC LIMIT $limit");
    $stmt->execute([$user_id]);
    $notifications = $stmt->fetchAll();

    try {
        $upd = $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE recipient_id = ? AND is_read = 0");
        $upd->execute([$user_id]);
    } catch (Exception $e) { /* silent */ }

    return $notifications;
}

function notification_meta($notif) {
    $msg = strtolower($notif['message'] ?? '');
    $stored_type = $notif['type'] ?? 'info';

    if (strpos($msg, 'payment has been processed') !== false) return ['success', 'bi-cash-stack'];
    if (strpos($msg, 'account has been approved') !== false)  return ['success', 'bi-person-check-fill'];
    if (strpos($msg, 'has been endorsed') !== false)          return ['success', 'bi-patch-check-fill'];
    if (strpos($msg, 'has been authorized') !== false)        return ['success', 'bi-shield-check'];
    if (strpos($msg, 'has been verified') !== false)          return ['success', 'bi-patch-check-fill'];
    if (strpos($msg, 'has been approved') !== false)          return ['success', 'bi-check-circle-fill'];
    if (strpos($msg, 're-submitted') !== false)               return ['warning', 'bi-arrow-clockwise'];
    if (strpos($msg, 're-uploaded') !== false)                return ['warning', 'bi-arrow-clockwise'];
    if (strpos($msg, 'reminder') !== false)                   return ['warning', 'bi-alarm'];
    if (strpos($msg, 'has not uploaded') !== false)           return ['warning', 'bi-alarm'];
    if (strpos($msg, 'was cancelled') !== false || strpos($msg, 'was canceled') !== false) return ['warning', 'bi-x-circle'];
    if (strpos($msg, 'registration was rejected') !== false)  return ['error', 'bi-person-x-fill'];
    if (strpos($msg, 'was rejected') !== false || strpos($msg, 'has been rejected') !== false || strpos($msg, 'rejected by') !== false || strpos($msg, 'rejection') !== false) return ['error', 'bi-x-octagon-fill'];
    
    if (strpos($msg, 'awaits your') !== false)                return ['action', 'bi-hourglass-split'];
    if (strpos($msg, 'new batch') !== false)                  return ['action', 'bi-box-seam-fill'];
    if (strpos($msg, 'registration pending') !== false)       return ['action', 'bi-person-plus-fill'];
    
    if (strpos($msg, 'forwarded') !== false)                  return ['progress', 'bi-arrow-right'];
    if (strpos($msg, 'included in batch') !== false)          return ['progress', 'bi-box-seam-fill'];
    if (strpos($msg, 'preparing your payment batch') !== false) return ['progress', 'bi-gear'];
    if (strpos($msg, 'is reviewing') !== false)               return ['progress', 'bi-search'];
    if (strpos($msg, 'is endorsing') !== false)               return ['progress', 'bi-pen'];
    if (strpos($msg, 'is authorizing') !== false)             return ['progress', 'bi-shield-check'];
    if (strpos($msg, 'is verifying') !== false)               return ['progress', 'bi-patch-check'];
    if (strpos($msg, 'is processing your payment') !== false) return ['progress', 'bi-cash-coin'];
    if (strpos($msg, 'uploaded the completion letter') !== false) return ['success', 'bi-cloud-upload-fill'];
    if (strpos($msg, 'submitted') !== false)                  return ['success', 'bi-file-earmark-check-fill'];

    $default_icons = ['success' => 'bi-check-circle-fill', 'info' => 'bi-info-circle-fill', 'warning' => 'bi-exclamation-triangle-fill', 'error' => 'bi-x-circle-fill'];
    $icon = $default_icons[$stored_type] ?? 'bi-bell-fill';
    $type = ($stored_type === 'info') ? 'progress' : $stored_type;
    if (!in_array($type, ['success', 'error', 'warning', 'action', 'progress', 'neutral'], true)) $type = 'neutral';
    return [$type, $icon];
}

function dark_mode_css() {
    return <<<HTML
<style>
body.dark-mode { --wcu-navy: #0F2440; --wcu-navy-dark: #071628; --wcu-gold: #F5B700; --wcu-bg: #0B1A2E; --wcu-border: #1F3A5C; background: #0B1A2E !important; color: #E5E7EB; }
body.dark-mode .topbar { background: #071628 !important; }
body.dark-mode .topbar-title, body.dark-mode .topbar-sub { color: #E5E7EB; }
body.dark-mode .welcome, body.dark-mode .panel, body.dark-mode .stat-card, body.dark-mode .status-card, body.dark-mode .action-card, body.dark-mode .sys-card, body.dark-mode .form-card, body.dark-mode .track-card, body.dark-mode .about-card, body.dark-mode .feature-card, body.dark-mode .step-box, body.dark-mode .faq-item, body.dark-mode .table-responsive, body.dark-mode .receipt, body.dark-mode .photo-modal-content, body.dark-mode .filter-card, body.dark-mode .hero { background: #12283F !important; color: #E5E7EB !important; border-color: #1F3A5C !important; box-shadow: 0 6px 20px rgba(0,0,0,0.35) !important; }
body.dark-mode h1, body.dark-mode h2, body.dark-mode h3, body.dark-mode h4, body.dark-mode h5, body.dark-mode h6 { color: #E5E7EB !important; }
body.dark-mode p, body.dark-mode span, body.dark-mode div:not(.no-dark-fix) { color: inherit; }
body.dark-mode .page-title, body.dark-mode .section-title { color: #F5B700 !important; }
body.dark-mode .page-sub, body.dark-mode .section-sub { color: #9CA3AF !important; }
body.dark-mode .table { color: #E5E7EB !important; }
body.dark-mode .table th { background: #0B1A2E !important; color: #9CA3AF !important; border-color: #1F3A5C !important; }
body.dark-mode .table td { color: #E5E7EB !important; border-color: #1F3A5C !important; }
body.dark-mode .table tbody tr:hover { background: #1A3350 !important; }
body.dark-mode .table tfoot td { background: #0F2440 !important; color: #F5B700 !important; }
body.dark-mode input:not([type="checkbox"]):not([type="radio"]), body.dark-mode textarea, body.dark-mode select { background: #0B1A2E !important; color: #E5E7EB !important; border-color: #1F3A5C !important; }
body.dark-mode input:focus, body.dark-mode textarea:focus, body.dark-mode select:focus { border-color: #F5B700 !important; box-shadow: 0 0 0 4px rgba(245,183,0,0.15) !important; }
body.dark-mode label { color: #9CA3AF !important; }
body.dark-mode .input-group-text { background: #0F2440 !important; color: #F5B700 !important; border-color: #1F3A5C !important; }
body.dark-mode a { color: #F5B700; } body.dark-mode a:hover { color: #FBBF24; }
body.dark-mode .btn-outline, body.dark-mode .btn-ghost, body.dark-mode .btn-back, body.dark-mode .btn-tb-outline { background: #0F2440 !important; color: #E5E7EB !important; border-color: #1F3A5C !important; }
body.dark-mode .btn-back:hover, body.dark-mode .btn-tb-outline:hover, body.dark-mode .btn-ghost:hover { background: #1A3350 !important; }
body.dark-mode .notif-card { background: #12283F !important; border-color: #1F3A5C !important; }
body.dark-mode .notif-msg { color: #E5E7EB !important; }
body.dark-mode .notif-meta { color: #9CA3AF !important; }
body.dark-mode .site-footer { background: #05101D !important; }
body.dark-mode .photo-modal { background: rgba(0,0,0,0.75) !important; }
body.dark-mode .flash-msg { color: #1A1A1A; }
.dark-mode-toggle { width: 36px; height: 36px; border-radius: 8px; border: 1px solid rgba(255,255,255,0.3); background: rgba(255,255,255,0.08); color: #fff; display: inline-flex; align-items: center; justify-content: center; font-size: 16px; cursor: pointer; transition: background 0.15s, transform 0.15s; padding: 0; margin-right: 4px; flex-shrink: 0; }
.dark-mode-toggle:hover { background: rgba(255,255,255,0.18); transform: scale(1.05); }
.dark-mode-toggle i { color: #F5B700; }
</style>
<script>
(function() {
    try { var saved = localStorage.getItem('sipms-theme'); if (saved === 'dark') document.documentElement.classList.add('dark-mode-pending'); } catch (e) {}
    function applyTheme(dark) { if (dark) document.body.classList.add('dark-mode'); else document.body.classList.remove('dark-mode'); var icons = document.querySelectorAll('.dark-mode-toggle i'); icons.forEach(function (i) { if (dark) { i.classList.remove('bi-moon-stars-fill'); i.classList.add('bi-sun-fill'); } else { i.classList.remove('bi-sun-fill'); i.classList.add('bi-moon-stars-fill'); } }); }
    function initTheme() { var dark = false; try { dark = localStorage.getItem('sipms-theme') === 'dark'; } catch (e) {} applyTheme(dark); }
    window.sipmsToggleDark = function () { var isDark = document.body.classList.contains('dark-mode'); var newDark = !isDark; try { localStorage.setItem('sipms-theme', newDark ? 'dark' : 'light'); } catch (e) {} applyTheme(newDark); };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initTheme); else initTheme();
    window.sipmsInjectToggle = function () { var topbarRight = document.querySelector('.topbar-right'); if (!topbarRight || topbarRight.querySelector('.dark-mode-toggle')) return; var btn = document.createElement('button'); btn.type = 'button'; btn.className = 'dark-mode-toggle'; btn.title = 'Toggle dark mode'; btn.setAttribute('aria-label', 'Toggle dark mode'); btn.innerHTML = '<i class="bi bi-moon-stars-fill"></i>'; btn.addEventListener('click', window.sipmsToggleDark); topbarRight.insertBefore(btn, topbarRight.firstChild); var isDark = document.body.classList.contains('dark-mode'); var icon = btn.querySelector('i'); if (isDark) { icon.classList.remove('bi-moon-stars-fill'); icon.classList.add('bi-sun-fill'); } };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', window.sipmsInjectToggle); else window.sipmsInjectToggle();
})();
</script>
HTML;
}

function notification_css() {
    $addis_epoch = time() + 3 * 3600;
    $dark_mode = dark_mode_css();

    return $dark_mode . <<<CSS
<style>
.notif-feed { display: flex; flex-direction: column; gap: 14px; }
.notif-card { display: flex; gap: 14px; padding: 16px 20px; background: #fff; border: 1px solid #E5E7EB; border-left: 4px solid var(--notif-color, #6B7280); border-radius: 12px; position: relative; overflow: hidden; transition: transform 0.2s ease, box-shadow 0.2s ease; animation: notifFadeIn 0.45s ease both; }
.notif-card:hover { transform: translateX(4px); box-shadow: 0 8px 24px rgba(27,58,92,0.12); }
.notif-card:not(.unread) .notif-msg { font-weight: 500; color: #374151; }
.notif-card:not(.unread) .notif-icon { opacity: 0.9; }

/* ===== UNIVERSAL VIBRANT STYLE ===== */
.notif-vibrant.unread {
    background: linear-gradient(135deg, var(--vbg1) 0%, var(--vbg2) 100%);
    border: 2px solid #FCD34D; border-left: 8px solid #FCD34D; color: #fff;
    box-shadow: 0 12px 40px var(--vglow1), 0 0 20px rgba(252, 211, 77, 0.5);
    animation: vibrantPulse 2s ease-in-out infinite, notifFadeIn 0.45s ease both;
    transform: scale(1.02);
}
.notif-vibrant.unread:hover { transform: translateX(4px) scale(1.03); }
@keyframes vibrantPulse { 0%, 100% { box-shadow: 0 12px 40px var(--vglow1), 0 0 20px rgba(252, 211, 77, 0.5); } 50% { box-shadow: 0 16px 50px var(--vglow2), 0 0 35px rgba(252, 211, 77, 0.9); } }
.notif-vibrant.unread .notif-msg { color: #fff; font-weight: 800; font-size: 15px; text-shadow: 0 2px 4px rgba(0,0,0,0.25); }
.notif-vibrant.unread .notif-meta { color: rgba(255,255,255,0.92); }
.notif-vibrant.unread .notif-meta i { color: #FCD34D; }
.notif-vibrant.unread .notif-icon { background: #FCD34D !important; color: var(--vbg2) !important; box-shadow: 0 4px 15px rgba(252,211,77,0.9); transform: scale(1.15) rotate(-5deg); }
.notif-vibrant.unread .notif-action-btn { background: #FCD34D; color: var(--vbg2) !important; box-shadow: 0 6px 20px rgba(252,211,77,0.6); font-size: 13px; padding: 10px 20px; font-weight: 800; }
.notif-vibrant.unread .notif-action-btn:hover { background: #FFD700; transform: translateY(-3px) scale(1.05); box-shadow: 0 8px 25px rgba(252,211,77,0.9); color: var(--vbg2) !important; }
.notif-vibrant.unread .notif-dot { background: #FCD34D; box-shadow: 0 0 0 3px rgba(252,211,77,0.5); animation: pulseDotGold 1.5s infinite; }
@keyframes pulseDotGold { 0%, 100% { box-shadow: 0 0 0 3px rgba(252,211,77,0.5); } 50% { box-shadow: 0 0 0 10px rgba(252,211,77,0.1); } }

.notif-card.unread:not(.notif-vibrant) { border-left-width: 6px; background: linear-gradient(135deg, #ffffff 0%, var(--notif-bg) 100%); box-shadow: 0 4px 16px color-mix(in srgb, var(--notif-color) 18%, transparent), 0 0 0 1px color-mix(in srgb, var(--notif-color) 20%, transparent); }
.notif-card.unread:not(.notif-vibrant) .notif-msg { font-weight: 700; color: #12283F; }
.notif-card.unread:not(.notif-vibrant) .notif-icon { box-shadow: 0 4px 12px color-mix(in srgb, var(--notif-color) 40%, transparent); transform: scale(1.05); }

.notif-icon { width: 44px; height: 44px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 20px; flex-shrink: 0; transition: all 0.3s ease; }
.notif-card:hover .notif-icon { transform: scale(1.15) rotate(-5deg); }
.notif-content { flex: 1; min-width: 0; position: relative; z-index: 1; }
.notif-msg { font-size: 14px; line-height: 1.55; margin-bottom: 6px; word-wrap: break-word; }
.notif-meta { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; font-size: 11px; color: #6B7280; font-weight: 600; }
.notif-meta i { font-size: 11px; margin-right: 3px; }
.notif-sep { opacity: 0.5; }
.notif-dot { position: absolute; top: 18px; right: 18px; width: 10px; height: 10px; border-radius: 50%; background: var(--notif-color); animation: pulseDot 1.5s ease-in-out infinite; z-index: 2; }
@keyframes pulseDot { 0%, 100% { box-shadow: 0 0 0 3px color-mix(in srgb, var(--notif-color) 30%, transparent); } 50% { box-shadow: 0 0 0 8px color-mix(in srgb, var(--notif-color) 5%, transparent); } }
@keyframes notifFadeIn { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: translateY(0); } }

.notif-empty { text-align: center; padding: 40px 20px; color: #9CA3AF; font-size: 14px; }
.notif-empty i { font-size: 42px; color: #D1D5DB; display: block; margin-bottom: 12px; }
.notif-count-badge { display: inline-block; background: #dc3545; color: #fff; font-size: 11px; font-weight: 700; padding: 2px 8px; border-radius: 10px; margin-left: 6px; vertical-align: middle; }

.notif-action-btn { display: inline-flex; align-items: center; gap: 6px; background: var(--notif-color); color: #fff !important; font-size: 12px; font-weight: 800; padding: 8px 16px; border-radius: 8px; text-decoration: none !important; margin-top: 12px; transition: all 0.2s; box-shadow: 0 4px 12px color-mix(in srgb, var(--notif-color) 40%, transparent); }
.notif-action-btn:hover { transform: translateY(-2px); color: #fff !important; }

/* Live Clock */
.live-clock { display: inline-flex; align-items: center; gap: 8px; padding: 5px 12px; background: rgba(255,255,255,0.08); border: 1px solid rgba(255,255,255,0.18); border-radius: 20px; font-size: 12px; color: #fff; font-family: 'Consolas', monospace; margin-right: 8px; white-space: nowrap; }
.live-clock i.bi-clock { color: #F5B700; animation: clockTick 1s steps(2) infinite; }
@keyframes clockTick { 0%, 100% { opacity: 1; } 50% { opacity: 0.75; } }
.live-clock .lc-time { font-weight: 700; color: #fff; min-width: 68px; text-align: center; }
.live-clock .lc-sep { width: 1px; height: 12px; background: rgba(255,255,255,0.25); }
.live-clock .lc-date { color: rgba(255,255,255,0.85); font-family: 'Segoe UI', sans-serif; font-weight: 500; }
@media (max-width: 900px) { .live-clock .lc-date, .live-clock .lc-sep { display: none; } }
@media (max-width: 500px) { .live-clock { display: none; } }

/* Alerts & Flash */
.alert { border-radius: 10px !important; padding: 14px 18px 14px 52px !important; border: 1px solid !important; font-size: 14px !important; font-weight: 500 !important; line-height: 1.5 !important; position: relative !important; box-shadow: 0 4px 14px rgba(27,58,92,0.05) !important; margin-bottom: 16px !important; animation: alertSlideIn 0.35s ease both; }
.alert::before { font-family: 'bootstrap-icons' !important; position: absolute; left: 18px; top: 50%; transform: translateY(-50%); font-size: 20px; font-weight: 400; line-height: 1; }
.alert-success { background: linear-gradient(135deg, #F0FBF4 0%, #E3F6EA 100%) !important; border-color: #B7E4C7 !important; border-left: 4px solid #198754 !important; color: #0F5132 !important; } .alert-success::before { content: "\F26A"; color: #198754; }
.alert-danger { background: linear-gradient(135deg, #FEF2F3 0%, #FCE4E6 100%) !important; border-color: #F5C6CB !important; border-left: 4px solid #dc3545 !important; color: #842029 !important; } .alert-danger::before { content: "\F33A"; color: #dc3545; }
.alert-warning { background: linear-gradient(135deg, #FFFCF0 0%, #FFF4DB 100%) !important; border-color: #FFE69C !important; border-left: 4px solid #D4A017 !important; color: #7A5A00 !important; } .alert-warning::before { content: "\F33A"; color: #D4A017; }
.alert-info { background: linear-gradient(135deg, #F0F6FF 0%, #E3EEFB 100%) !important; border-color: #BAD7F7 !important; border-left: 4px solid #2563EB !important; color: #1E40AF !important; } .alert-info::before { content: "\F430"; color: #2563EB; }
@keyframes alertSlideIn { from { opacity: 0; transform: translateY(-6px); } to { opacity: 1; transform: translateY(0); } }

.flash-msg { display: flex; align-items: flex-start; gap: 16px; padding: 20px 24px; border-radius: 14px; margin-bottom: 24px; position: relative; overflow: hidden; animation: flashSlide 0.55s cubic-bezier(0.22, 1, 0.36, 1) both; box-shadow: 0 8px 26px rgba(27,58,92,0.08); }
@keyframes flashSlide { from { opacity: 0; transform: translateY(-14px) scale(0.98); } to { opacity: 1; transform: translateY(0) scale(1); } }
.flash-msg::after { content: ""; position: absolute; width: 160px; height: 160px; border-radius: 50%; background: rgba(255,255,255,0.15); top: -80px; right: -50px; pointer-events: none; }
.flash-icon { width: 52px; height: 52px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 26px; color: #fff; flex-shrink: 0; box-shadow: 0 4px 14px rgba(0,0,0,0.12); position: relative; z-index: 1; animation: flashIconPop 0.7s cubic-bezier(0.34, 1.56, 0.64, 1) both; animation-delay: 0.15s; }
@keyframes flashIconPop { 0% { transform: scale(0) rotate(-180deg); } 60% { transform: scale(1.15) rotate(10deg); } 100% { transform: scale(1) rotate(0); } }
.flash-content { flex: 1; min-width: 0; position: relative; z-index: 1; }
.flash-title { font-size: 16px; font-weight: 800; margin-bottom: 3px; }
.flash-body { font-size: 14px; line-height: 1.55; opacity: 0.92; font-weight: 500; }
.flash-close { background: none; border: none; color: inherit; opacity: 0.6; cursor: pointer; font-size: 18px; padding: 4px 8px; border-radius: 6px; transition: opacity 0.15s, background 0.15s; align-self: flex-start; position: relative; z-index: 1; }
.flash-close:hover { opacity: 1; background: rgba(255,255,255,0.15); }
.flash-msg.flash-success { background: linear-gradient(135deg, #ECFDF5 0%, #D4F4E0 100%); border-left: 6px solid #198754; color: #0F5132; } .flash-msg.flash-success .flash-icon { background: linear-gradient(135deg, #22C55E 0%, #16A34A 100%); }
.flash-msg.flash-error { background: linear-gradient(135deg, #FEF2F3 0%, #FCE4E6 100%); border-left: 6px solid #dc3545; color: #842029; } .flash-msg.flash-error .flash-icon { background: linear-gradient(135deg, #F87171 0%, #dc3545 100%); }
.flash-msg.flash-info { background: linear-gradient(135deg, #EFF6FF 0%, #DBEAFE 100%); border-left: 6px solid #2563EB; color: #1E40AF; } .flash-msg.flash-info .flash-icon { background: linear-gradient(135deg, #60A5FA 0%, #2563EB 100%); }
.flash-msg.flash-warning { background: linear-gradient(135deg, #FFFCF0 0%, #FFF4DB 100%); border-left: 6px solid #D4A017; color: #7A5A00; } .flash-msg.flash-warning .flash-icon { background: linear-gradient(135deg, #FBBF24 0%, #D4A017 100%); }

/* ================= NOTIFICATION BELL ================= */
.sipms-bell-wrap { position: relative; display: inline-flex; align-items: center; }
.sipms-bell-btn { background: none; border: none; color: #fff; font-size: 20px; cursor: pointer; padding: 8px; position: relative; display: flex; align-items: center; justify-content: center; transition: transform 0.15s; }
.sipms-bell-btn:hover { transform: scale(1.1); }
.sipms-bell-badge { position: absolute; top: 2px; right: 2px; background: #dc3545; color: #fff; font-size: 10px; font-weight: 800; width: 18px; height: 18px; border-radius: 50%; display: flex; align-items: center; justify-content: center; border: 2px solid var(--wcu-navy); animation: bellPulse 2s infinite; }
@keyframes bellPulse { 0% { box-shadow: 0 0 0 0 rgba(220,53,69,0.5); } 70% { box-shadow: 0 0 0 6px rgba(220,53,69,0); } 100% { box-shadow: 0 0 0 0 rgba(220,53,69,0); } }

.sipms-bell-dropdown { position: absolute; top: 50px; right: -10px; width: 360px; background: #fff; border-radius: 12px; box-shadow: 0 10px 40px rgba(0,0,0,0.15); border: 1px solid #E5E7EB; z-index: 10000; display: none; flex-direction: column; overflow: hidden; animation: bellDrop 0.3s cubic-bezier(0.22, 1, 0.36, 1); }
.sipms-bell-dropdown.show { display: flex; }
@keyframes bellDrop { from { opacity: 0; transform: translateY(-10px); } to { opacity: 1; transform: translateY(0); } }
.sipms-bell-header { padding: 14px 18px; border-bottom: 1px solid #E5E7EB; display: flex; justify-content: space-between; align-items: center; background: #F7F8FA; }
.sipms-bell-header h6 { margin: 0; font-weight: 800; color: #1B3A5C; font-size: 14px; }
.sipms-bell-body { max-height: 320px; overflow-y: auto; padding: 10px; background: #fff; display: flex; flex-direction: column; gap: 8px; }
.sipms-bell-footer { padding: 12px; text-align: center; border-top: 1px solid #E5E7EB; background: #F7F8FA; font-size: 13px; font-weight: 600; }
.sipms-bell-footer a { color: #1B3A5C; text-decoration: none; }
.sipms-bell-footer a:hover { text-decoration: underline; }

/* Make dropdown notification cards smaller */
.sipms-bell-body .notif-card { padding: 12px 14px; gap: 10px; transform: none !important; }
.sipms-bell-body .notif-card:hover { transform: translateX(2px) !important; }
.sipms-bell-body .notif-icon { width: 36px; height: 36px; font-size: 16px; }
.sipms-bell-body .notif-msg { font-size: 13px; font-weight: 600; margin-bottom: 4px; line-height: 1.4; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
.sipms-bell-body .notif-meta { font-size: 10px; }
.sipms-bell-body .notif-action-btn { display: none; } /* Hide action button in dropdown to save space */
</style>
<script>
(function () {
    var ADDIS_EPOCH = {$addis_epoch};
    var START_CLIENT_MS = Date.now();
    function pad(n) { return String(n).padStart(2, '0'); }
    function buildWidget(variant) { var wrap = document.createElement('div'); wrap.className = 'live-clock' + (variant === 'brand' ? ' live-clock-brand' : ''); wrap.innerHTML = '<i class="bi bi-clock"></i><span class="lc-time">--:--:--</span><span class="lc-sep"></span><span class="lc-date">--- --, ----</span>'; return wrap; }
    function tick(widget) { var elapsedSec = Math.floor((Date.now() - START_CLIENT_MS) / 1000); var d = new Date((ADDIS_EPOCH + elapsedSec) * 1000); var hh = pad(d.getUTCHours()); var mm = pad(d.getUTCMinutes()); var ss = pad(d.getUTCSeconds()); var days = ['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday']; var months = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec']; var dateStr = days[d.getUTCDay()] + ', ' + months[d.getUTCMonth()] + ' ' + d.getUTCDate() + ', ' + d.getUTCFullYear(); var timeEl = widget.querySelector('.lc-time'); var dateEl = widget.querySelector('.lc-date'); if (timeEl) timeEl.textContent = hh + ':' + mm + ':' + ss; if (dateEl) dateEl.textContent = dateStr; }
    function startTicking(widget) { tick(widget); setInterval(function () { tick(widget); }, 1000); }
    function inject() { if (document.querySelector('.live-clock')) return; var brandPanel = document.querySelector('.brand-panel'); if (brandPanel) { var w1 = buildWidget('brand'); brandPanel.appendChild(w1); startTicking(w1); return; } var topbarRight = document.querySelector('.topbar-right'); if (topbarRight) { var w2 = buildWidget(); topbarRight.insertBefore(w2, topbarRight.firstChild); startTicking(w2); return; } }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', inject); else inject();
})();

// Toggle Bell Dropdown
window.sipmsToggleBell = function() {
    var dd = document.getElementById('sipmsBellDropdown');
    if (dd) dd.classList.toggle('show');
};

// Close dropdown when clicking outside
document.addEventListener('click', function(e) {
    var wrap = document.querySelector('.sipms-bell-wrap');
    if (wrap && !wrap.contains(e.target)) {
        var dd = document.getElementById('sipmsBellDropdown');
        if (dd) dd.classList.remove('show');
    }
});

// ==========================================
// AUTO-REFRESH NOTIFICATIONS (AJAX)
// ==========================================
(function() {
    function updateBell() {
        // Only run if the bell exists on the page
        var bellWrap = document.querySelector('.sipms-bell-wrap');
        if (!bellWrap) return;

     fetch('ajax_notifications.php?t=' + new Date().getTime())
            .then(function(res) { return res.json(); })
            .then(function(data) {
                // 1. Update the Badge
                var badge = bellWrap.querySelector('.sipms-bell-badge');
                var btn = bellWrap.querySelector('.sipms-bell-btn');
                
                if (data.count > 0) {
                    if (badge) {
                        badge.textContent = data.count > 9 ? '9+' : data.count;
                    } else {
                        var span = document.createElement('span');
                        span.className = 'sipms-bell-badge';
                        span.textContent = data.count > 9 ? '9+' : data.count;
                        btn.appendChild(span);
                    }
                } else {
                    if (badge) badge.remove();
                }

                // 2. Update the Dropdown Content (if it's open)
                var body = bellWrap.querySelector('.sipms-bell-body');
                if (body) {
                    body.innerHTML = data.html;
                }
                
                // 3. Update the "New" count in the header
                var headerCount = bellWrap.querySelector('.sipms-bell-header span');
                if (headerCount) {
                    headerCount.textContent = data.count + ' New';
                }
            })
            .catch(function(err) { /* Silent fail if offline */ });
    }

    // Poll every 30 seconds
    if (document.querySelector('.sipms-bell-wrap')) {
        setInterval(updateBell, 30000);
    }
})();
</script>
CSS;
}

function render_notification($notif, $index = 0) {
    list($type, $icon) = notification_meta($notif);

    $palette = [
        'success'  => ['#198754', '#D4F4E0', '#F0FBF4'],
        'error'    => ['#dc3545', '#FEE2E2', '#FEF2F3'],
        'warning'  => ['#EA580C', '#FEF3C7', '#FFF7ED'],
        'action'   => ['#D4A017', '#FEF9E7', '#FFFCF0'],
        'progress' => ['#2563EB', '#DBEAFE', '#F0F6FF'],
        'info'     => ['#2563EB', '#DBEAFE', '#F0F6FF'],
        'neutral'  => ['#6B7280', '#EEF0F3', '#F9FAFB'],
    ];
    $color  = $palette[$type][0] ?? '#6B7280';
    $iconbg = $palette[$type][1] ?? '#EEF0F3';
    $cardbg = $palette[$type][2] ?? '#F9FAFB';

    $is_read = (int)($notif['is_read'] ?? 1);
    $unread_class = $is_read ? '' : 'unread';
    $dot_html = $is_read ? '' : '<span class="notif-dot" style="--notif-color:' . $color . ';"></span>';

    $ts = strtotime($notif['sent_at'] ?? 'now');
    $diff = max(0, time() - $ts);
    if ($diff < 60)         $ago = 'just now';
    elseif ($diff < 3600)   $ago = floor($diff / 60) . ' min ago';
    elseif ($diff < 86400)  $ago = floor($diff / 3600) . ' hr ago';
    elseif ($diff < 604800) $ago = floor($diff / 86400) . ' d ago';
    else                    $ago = date('M j', $ts);

    $delay = min($index * 0.05, 0.5);

    $vibrant_map = [
        'admin'      => ['bg1' => '#2563EB', 'bg2' => '#1D4ED8', 'glow1' => 'rgba(37,99,235,0.5)',   'glow2' => 'rgba(37,99,235,0.8)'],
        'college'    => ['bg1' => '#F97316', 'bg2' => '#EA580C', 'glow1' => 'rgba(249,115,22,0.5)',  'glow2' => 'rgba(249,115,22,0.8)'],
        'academic'   => ['bg1' => '#8B5CF6', 'bg2' => '#6D28D9', 'glow1' => 'rgba(139,92,246,0.5)',  'glow2' => 'rgba(139,92,246,0.8)'],
        'adminvp'    => ['bg1' => '#06B6D4', 'bg2' => '#0891B2', 'glow1' => 'rgba(6,182,212,0.5)',   'glow2' => 'rgba(6,182,212,0.8)'],
        'industrial' => ['bg1' => '#E11D48', 'bg2' => '#BE123C', 'glow1' => 'rgba(225,29,72,0.5)',   'glow2' => 'rgba(225,29,72,0.8)'],
        'finance'    => ['bg1' => '#10B981', 'bg2' => '#059669', 'glow1' => 'rgba(16,185,129,0.5)',  'glow2' => 'rgba(16,185,129,0.8)'],
        'cs_ready'   => ['bg1' => '#10B981', 'bg2' => '#059669', 'glow1' => 'rgba(16,185,129,0.5)',  'glow2' => 'rgba(16,185,129,0.8)'],
        'cs_missing' => ['bg1' => '#F59E0B', 'bg2' => '#D97706', 'glow1' => 'rgba(245,158,11,0.5)',  'glow2' => 'rgba(245,158,11,0.8)'],
    ];

    $role = $_SESSION['role'] ?? '';
    $msg_lower = strtolower($notif['message'] ?? '');

    $vibrant_key    = null;
    $action_link    = '';
    $action_text    = '';
    $action_icon    = '';

    if ($role === 'admin' && strpos($msg_lower, 'registration pending') !== false) {
        $vibrant_key = 'admin'; $action_link = 'admin.php'; $action_text = 'Review Registration'; $action_icon = 'bi-person-check-fill';
    } elseif ($role === 'college' && strpos($msg_lower, 'new batch') !== false) {
        $vibrant_key = 'college'; $action_link = 'college.php'; $action_text = 'Review Batch'; $action_icon = 'bi-search';
    } elseif ($role === 'academic_vp' && strpos($msg_lower, 'awaits your endorsement') !== false) {
        $vibrant_key = 'academic'; $action_link = 'academic_vp.php'; $action_text = 'Endorse Batch'; $action_icon = 'bi-mortarboard-fill';
    } elseif ($role === 'admin_vp' && strpos($msg_lower, 'awaits your authorization') !== false) {
        $vibrant_key = 'adminvp'; $action_link = 'admin_vp.php'; $action_text = 'Authorize Batch'; $action_icon = 'bi-briefcase-fill';
    } elseif ($role === 'industrial_linkage' && strpos($msg_lower, 'awaits your verification') !== false) {
        $vibrant_key = 'industrial'; $action_link = 'industrial.php'; $action_text = 'Verify Batch'; $action_icon = 'bi-patch-check-fill';
    } elseif ($role === 'finance' && strpos($msg_lower, 'awaits payment processing') !== false) {
        $vibrant_key = 'finance'; $action_link = 'finance.php'; $action_text = 'Process Payment'; $action_icon = 'bi-cash-coin';
    } elseif ($role === 'cs_dept') {
        if (strpos($msg_lower, 'ready for batch') !== false || strpos($msg_lower, 'uploaded the completion letter') !== false) {
            $vibrant_key = 'cs_ready'; $action_link = 'cs_dept.php'; $action_text = 'Create Batch'; $action_icon = 'bi-box-seam-fill';
        } elseif (strpos($msg_lower, 'submitted the return form') !== false && strpos($msg_lower, 'not uploaded') !== false) {
            $vibrant_key = 'cs_missing'; $action_link = 'cs_dept.php'; $action_text = 'View Submissions'; $action_icon = 'bi-person-exclamation';
        }
    }

    $vibrant_class = '';
    $vibrant_style = '';
    $action_btn    = '';
    $icon_style    = 'background:' . $iconbg . '; color:' . $color . ';';

    if ($vibrant_key && !$is_read) {
        $v = $vibrant_map[$vibrant_key];
        $vibrant_class = ' notif-vibrant';
        $vibrant_style = '--vbg1:' . $v['bg1'] . '; --vbg2:' . $v['bg2'] . '; --vglow1:' . $v['glow1'] . '; --vglow2:' . $v['glow2'] . ';';
        $icon_style = '';
        $action_btn = '<div style="margin-top:14px;"><a href="' . $action_link . '" class="notif-action-btn"><i class="bi ' . $action_icon . '"></i> ' . $action_text . '</a></div>';
    }

    return '
    <div class="notif-card ' . $unread_class . $vibrant_class . '" style="--notif-color:' . $color . '; --notif-bg:' . $cardbg . '; ' . $vibrant_style . ' animation-delay:' . $delay . 's;">
        ' . $dot_html . '
        <div class="notif-icon" style="' . $icon_style . '">
            <i class="bi ' . $icon . '"></i>
        </div>
        <div class="notif-content">
            <div class="notif-msg">' . htmlspecialchars($notif['message'] ?? '') . '</div>
            <div class="notif-meta">
                <span><i class="bi bi-clock-history"></i>' . htmlspecialchars($ago) . '</span>
                <span class="notif-sep">&middot;</span>
                <span>' . htmlspecialchars(date('M j, Y', $ts)) . ' &middot; ' . htmlspecialchars(date('g:i A', $ts)) . '</span>
            </div>
            ' . $action_btn . '
        </div>
    </div>';
}

function render_notification_feed($notifications) {
    if (empty($notifications)) {
        return '<div class="notif-empty"><i class="bi bi-bell-slash"></i><div>No notifications yet.</div><div class="hint">You\'ll see updates here as things move forward.</div></div>';
    }
    $html = '<div class="notif-feed">';
    foreach ($notifications as $i => $n) {
        $html .= render_notification($n, $i);
    }
    $html .= '</div>';
    return $html;
}

/* =========================================================
 * NEW: GLOBAL NOTIFICATION BELL
 * ========================================================= */
function render_notification_bell($pdo, $user_id) {
    // Get unread count
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE recipient_id = ? AND is_read = 0");
    $stmt->execute([$user_id]);
    $unread_count = (int)$stmt->fetchColumn();

    // Get latest 5 notifications for dropdown (DO NOT mark as read yet)
    $stmt = $pdo->prepare("SELECT * FROM notifications WHERE recipient_id = ? ORDER BY notif_id DESC LIMIT 5");
    $stmt->execute([$user_id]);
    $latest = $stmt->fetchAll();

    // Render HTML
    $html = '<div class="sipms-bell-wrap">';
    $html .= '<button class="sipms-bell-btn" type="button" onclick="sipmsToggleBell()" aria-label="Notifications">';
    $html .= '<i class="bi bi-bell-fill"></i>';
    if ($unread_count > 0) {
        $html .= '<span class="sipms-bell-badge">' . ($unread_count > 9 ? '9+' : $unread_count) . '</span>';
    }
    $html .= '</button>';

    $html .= '<div class="sipms-bell-dropdown" id="sipmsBellDropdown">';
    $html .= '<div class="sipms-bell-header"><h6><i class="bi bi-bell-fill" style="color:#D4A017; margin-right:5px;"></i> Notifications</h6><span style="font-size:11px; background:#EEF3F9; padding:2px 8px; border-radius:10px; font-weight:700; color:#1B3A5C;">' . $unread_count . ' New</span></div>';
    
    $html .= '<div class="sipms-bell-body">';
    if (empty($latest)) {
        $html .= '<div style="text-align:center; padding:20px; color:#9CA3AF; font-size:13px;"><i class="bi bi-bell-slash" style="font-size:24px; display:block; margin-bottom:8px;"></i>No notifications yet.</div>';
    } else {
        foreach ($latest as $i => $n) {
            $html .= render_notification($n, $i);
        }
    }
    $html .= '</div>';
    
    // Footer to view all (or mark as read)
    $html .= '<div class="sipms-bell-footer"><a href="dashboard.php">View Dashboard to mark as read</a></div>';
    $html .= '</div>';
    $html .= '</div>';

    return $html;
}

function flash_set($type, $title, $body = '') {
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    $_SESSION['_flash'] = ['type' => in_array($type, ['success', 'error', 'info', 'warning'], true) ? $type : 'info', 'title' => $title, 'body' => $body];
}

function flash_render() {
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    if (empty($_SESSION['_flash'])) return '';
    $f = $_SESSION['_flash']; unset($_SESSION['_flash']);
    $icons = ['success' => 'bi-check-lg', 'error' => 'bi-x-lg', 'info' => 'bi-info-lg', 'warning' => 'bi-exclamation-lg'];
    $icon = $icons[$f['type']] ?? 'bi-info-lg';
    $flash_id = 'flash_' . uniqid();
    $colors = ['success' => '#198754', 'error' => '#dc3545', 'warning' => '#D4A017', 'info' => '#2563EB'];
    $color = $colors[$f['type']] ?? '#6B7280';

    return '
    <style>
        @keyframes progressBarShrink { from { width: 100%; } to { width: 0%; } }
        .flash-progress-bar { animation: progressBarShrink 5s linear forwards; }
        .flash-msg:hover .flash-progress-bar { animation-play-state: paused; }
        .flash-msg.fade-out-alert { opacity: 0 !important; transform: translateY(-10px) !important; transition: opacity 0.4s ease, transform 0.4s ease !important; }
    </style>
    <div class="flash-msg flash-' . htmlspecialchars($f['type']) . '" id="' . $flash_id . '" role="alert">
        <div class="flash-icon"><i class="bi ' . $icon . '"></i></div>
        <div class="flash-content"><div class="flash-title">' . htmlspecialchars($f['title']) . '</div>' . ($f['body'] !== '' ? '<div class="flash-body">' . htmlspecialchars($f['body']) . '</div>' : '') . '</div>
        <button type="button" class="flash-close" onclick="document.getElementById(\'' . $flash_id . '\').remove();" aria-label="Dismiss"><i class="bi bi-x"></i></button>
        <div style="position:absolute; bottom:0; left:0; height:4px; width:100%; background:rgba(0,0,0,0.05);"><div class="flash-progress-bar" id="' . $flash_id . '_bar" style="height:100%; background:' . $color . ';" onanimationend="fadeOutAlert(\'' . $flash_id . '\')"></div></div>
    </div>
    <script>
        if (typeof fadeOutAlert !== "function") { window.fadeOutAlert = function(id) { var el = document.getElementById(id); if (el) { el.classList.add("fade-out-alert"); setTimeout(function() { el.remove(); }, 450); } }; }
    </script>';
}

function help_widget($pdo = null) {
    $role = $_SESSION['role'] ?? 'guest';
    $email = 'wachemosu@gmail.com'; $phone = '+251 46 555 1910';
    if ($pdo) {
        try { $r1 = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key='support_email' LIMIT 1")->fetch(); if ($r1 && !empty($r1['setting_value'])) $email = $r1['setting_value']; $r2 = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key='institution_phone' LIMIT 1")->fetch(); if ($r2 && !empty($r2['setting_value'])) $phone = $r2['setting_value']; } catch (Exception $e) {}
    }
    $faqs = [
        'guest' => [['How do I register?', 'Click "Register" in the top-right corner. Fill in your details and submit. Your account will then be reviewed by the System Administrator.'], ['How do I track my payment?', 'Use the "Track Your Payment" section on the home page. Enter your Student ID and click Check Status.'], ['I forgot my password. What do I do?', 'Contact the CS Department or the System Administrator. They can reset your password for you.'], ['Who can see my information?', 'Only you and the university offices involved in the payment workflow. Your data is protected by role-based access control.']],
        'student' => [['How do I submit my return form?', 'From your dashboard, click "Submit Return Form". Fill in your internship details and bank account, then submit.'], ['When can I upload my completion letter?', 'After submitting your return form. Click "Upload Completion Letter" on your dashboard.'], ['How long does payment take?', 'Once your letter is uploaded and CS Dept creates a batch, your request goes through 6 offices. Typically a few days to 2 weeks.'], ['Where is my money sent?', 'To the bank account you provided in your return form. You can see it on the Track Status page.'], ['Why was my request rejected?', 'Check your notifications or open the Track Status page — the rejection reason is shown there.']],
        'cs_dept' => [['How do I create a payment batch?', 'From your panel, click "Create New Batch". Select eligible students and set the rate and dates.'], ['What if a student has not uploaded a letter?', 'They cannot be added to a batch. You will see a warning banner on the Create Batch page with their names.'], ['How do I forward a batch?', 'Open the batch from the CS Panel, click "Forward" and confirm.'], ['Can I cancel a batch after forwarding?', 'Yes, but only while the batch is at "Pending College". After College approves, cancellation is no longer allowed.']],
        'college' => [['How do I review a batch?', 'From your panel, click "Review" next to any pending batch.'], ['What if I find a problem?', 'Use the "Reject with Comment" button and explain the reason. The CS Department and Admin are notified.'], ['How do I approve?', 'Click "Approve & Forward" — the batch moves to the Academic VP Office.']],
        'academic_vp' => [['What does endorsing mean?', 'It means your office has reviewed and approved the batch. It moves to the Administrative VP.'], ['Can I reject a batch?', 'Yes — use "Reject with Comment" and provide a reason. The CS Dept and Admin are notified.'], ['What if the batch is not showing?', 'Only batches at "Pending Academic VP" status appear on your panel.']],
        'admin_vp' => [['What does authorizing mean?', 'It is the final approval before Industrial Linkage and Finance. The batch moves forward after you authorize it.'], ['Can I reject a batch?', 'Yes — a rejection reason is required.']],
        'industrial_linkage' => [['What do I verify?', 'That the student genuinely attended the organization they claimed.'], ['How do I add a new organization?', 'From your panel, click "Add Organization".'], ['What if I cannot verify a student?', 'Reject the batch with a comment explaining your concern.']],
        'finance' => [['How does payment work?', 'You process each student or the whole batch via the simulated TeleBirr gateway: Confirm → PIN → OTP → Receipt.'], ['What is the OTP for?', 'It simulates the SMS code that real TeleBirr sends. In demo mode, the code is shown on screen.'], ['Can I reverse a payment?', 'No. Double-check before submitting. Contact the System Administrator for serious errors.']],
        'admin' => [['How do I approve a user?', 'From the Admin Panel, click "Approve" next to a pending user.'], ['How do I back up the database?', 'Click "Backup" from the Admin Panel, then Download Backup.'], ['Where can I see the audit trail?', 'Open "Audit Logs" from the Admin Panel. Three tabs: Online Now, Sessions, Activity Log.'], ['How do I change system settings?', 'Open "Settings" from the Admin Panel. Update rates, contact info, and upload policy.']],
    ];
    $role_faqs = $faqs[$role] ?? $faqs['guest'];
    $role_labels = ['guest' => 'Guest', 'student' => 'Student', 'cs_dept' => 'CS Department', 'college' => 'College Office', 'academic_vp' => 'Academic VP Office', 'admin_vp' => 'Administrative VP Office', 'industrial_linkage' => 'Industrial Linkage', 'finance' => 'Finance Office', 'admin' => 'System Administrator'];
    $role_label = $role_labels[$role] ?? 'User';
    $faq_html = ''; foreach ($role_faqs as $f) { $faq_html .= '<details class="sipms-faq-item"><summary>' . htmlspecialchars($f[0], ENT_QUOTES) . '</summary><p>' . htmlspecialchars($f[1], ENT_QUOTES) . '</p></details>'; }
    $email_safe = htmlspecialchars($email, ENT_QUOTES); $phone_safe = htmlspecialchars($phone, ENT_QUOTES); $role_label_safe = htmlspecialchars($role_label, ENT_QUOTES);
    return <<<HTML
<style>
.sipms-help-btn { position: fixed; bottom: 24px; right: 24px; background: linear-gradient(135deg, #1B3A5C 0%, #12283F 100%); color: #fff; border: none; padding: 12px 20px; border-radius: 30px; font-weight: 700; font-size: 14px; box-shadow: 0 8px 24px rgba(27,58,92,0.35); cursor: pointer; z-index: 9998; display: flex; align-items: center; gap: 6px; transition: transform 0.2s, box-shadow 0.2s; }
.sipms-help-btn:hover { transform: translateY(-3px); box-shadow: 0 14px 32px rgba(27,58,92,0.45); }
.sipms-help-btn i { font-size: 17px; color: #F5B700; }
.sipms-help-modal { display: none; position: fixed; inset: 0; background: rgba(27,58,92,0.55); z-index: 9999; align-items: center; justify-content: center; padding: 20px; backdrop-filter: blur(4px); }
.sipms-help-modal.open { display: flex; }
.sipms-help-content { background: #fff; border-radius: 16px; max-width: 580px; width: 100%; max-height: 85vh; display: flex; flex-direction: column; box-shadow: 0 24px 64px rgba(0,0,0,0.35); animation: sipmsHelpSlide 0.3s cubic-bezier(0.22, 1, 0.36, 1); }
@keyframes sipmsHelpSlide { from { opacity: 0; transform: translateY(20px) scale(0.97); } to { opacity: 1; transform: translateY(0) scale(1); } }
.sipms-help-header { padding: 20px 24px; border-bottom: 1px solid #E5E7EB; display: flex; align-items: center; gap: 12px; flex-shrink: 0; }
.sipms-help-header .hicon { width: 40px; height: 40px; background: linear-gradient(135deg, #1B3A5C 0%, #12283F 100%); color: #F5B700; border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 20px; flex-shrink: 0; }
.sipms-help-header h5 { margin: 0; color: #1B3A5C; font-weight: 700; font-size: 17px; line-height: 1.2; }
.sipms-help-header .sub { font-size: 12px; color: #6B7280; margin-top: 2px; }
.sipms-help-close { margin-left: auto; background: none; border: none; font-size: 22px; color: #9CA3AF; cursor: pointer; padding: 0; width: 34px; height: 34px; border-radius: 8px; display: flex; align-items: center; justify-content: center; transition: background 0.15s, color 0.15s; }
.sipms-help-close:hover { background: #F4F5F7; color: #374151; }
.sipms-help-body { padding: 18px 24px 24px; overflow-y: auto; flex: 1; }
.sipms-help-section-title { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 1px; color: #6B7280; margin: 0 0 12px; display: flex; align-items: center; gap: 6px; }
.sipms-help-section-title i { color: #D4A017; font-size: 13px; }
.sipms-faq-item { background: #F7F8FA; border: 1px solid #E5E7EB; border-radius: 10px; margin-bottom: 10px; overflow: hidden; transition: border-color 0.15s; }
.sipms-faq-item[open] { border-color: #D4A017; background: #fff; }
.sipms-faq-item summary { padding: 14px 16px; font-weight: 600; font-size: 14px; color: #1B3A5C; cursor: pointer; user-select: none; list-style: none; display: flex; align-items: center; gap: 8px; position: relative; }
.sipms-faq-item summary::-webkit-details-marker { display: none; }
.sipms-faq-item summary::after { content: "\\F282"; font-family: 'bootstrap-icons'; margin-left: auto; font-size: 12px; color: #D4A017; transition: transform 0.2s; flex-shrink: 0; }
.sipms-faq-item[open] summary::after { transform: rotate(180deg); }
.sipms-faq-item summary:hover { background: #F0F2F5; }
.sipms-faq-item[open] summary:hover { background: transparent; }
.sipms-faq-item p { margin: 0; padding: 0 16px 16px; font-size: 13.5px; line-height: 1.6; color: #4B5563; border-top: 1px solid #F0F2F5; padding-top: 14px; }
.sipms-help-contact { background: linear-gradient(135deg, #EEF3F9 0%, #DCE6F1 100%); border-left: 4px solid #D4A017; border-radius: 10px; padding: 16px 18px; margin-top: 20px; }
.sipms-help-contact .ctitle { font-size: 12px; text-transform: uppercase; letter-spacing: 0.5px; font-weight: 700; color: #1B3A5C; margin-bottom: 10px; }
.sipms-help-contact .crow { display: flex; align-items: center; gap: 10px; font-size: 13.5px; color: #374151; margin-bottom: 6px; }
.sipms-help-contact .crow:last-child { margin-bottom: 0; }
.sipms-help-contact .crow i { color: #D4A017; font-size: 15px; width: 18px; text-align: center; flex-shrink: 0; }
.sipms-help-contact .crow a { color: #1B3A5C; font-weight: 600; text-decoration: none; }
.sipms-help-contact .crow a:hover { text-decoration: underline; }
@media (max-width: 600px) { .sipms-help-btn { padding: 10px 16px; font-size: 13px; bottom: 16px; right: 16px; } .sipms-help-btn i { font-size: 15px; } .sipms-help-modal { padding: 10px; } .sipms-help-content { max-height: 92vh; border-radius: 14px; } .sipms-help-header { padding: 16px 18px; } .sipms-help-header h5 { font-size: 15px; } .sipms-help-body { padding: 16px 18px 20px; } .sipms-faq-item summary { padding: 12px 14px; font-size: 13.5px; } .sipms-faq-item p { font-size: 13px; } }
</style>
<button class="sipms-help-btn" type="button" onclick="sipmsToggleHelp()" aria-label="Open help"><i class="bi bi-question-circle-fill"></i> Help</button>
<div class="sipms-help-modal" id="sipmsHelpModal" onclick="if (event.target === this) sipmsToggleHelp();">
    <div class="sipms-help-content" role="dialog" aria-modal="true">
        <div class="sipms-help-header">
            <div class="hicon"><i class="bi bi-question-lg"></i></div>
            <div><h5>Help &amp; Support</h5><div class="sub">Tips for <strong>{$role_label_safe}</strong></div></div>
            <button class="sipms-help-close" type="button" onclick="sipmsToggleHelp()" aria-label="Close">&times;</button>
        </div>
        <div class="sipms-help-body">
            <div class="sipms-help-section-title"><i class="bi bi-lightbulb-fill"></i> Frequently Asked Questions</div>
            {$faq_html}
            <div class="sipms-help-contact">
                <div class="ctitle"><i class="bi bi-headset"></i> Still need help?</div>
                <div class="crow"><i class="bi bi-telephone-fill"></i> <a href="tel:{$phone_safe}">{$phone_safe}</a></div>
                <div class="crow"><i class="bi bi-envelope-fill"></i> <a href="mailto:{$email_safe}">{$email_safe}</a></div>
                <div class="crow"><i class="bi bi-geo-alt-fill"></i> Hosanna, Ethiopia</div>
            </div>
        </div>
    </div>
</div>
<script>
if (typeof window.sipmsToggleHelp !== 'function') { window.sipmsToggleHelp = function () { var m = document.getElementById('sipmsHelpModal'); if (m) m.classList.toggle('open'); }; document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { var m = document.getElementById('sipmsHelpModal'); if (m) m.classList.remove('open'); } }); }
</script>
HTML;
}

function session_guard() {
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    if (empty($_SESSION['user_id'])) return;
    $timeout_seconds = 30 * 60; $now = time();
    if (empty($_SESSION['last_activity'])) { $_SESSION['last_activity'] = $now; return; }
    $idle = $now - (int)$_SESSION['last_activity'];
    if ($idle > $timeout_seconds) {
        $_SESSION = [];
        if (ini_get("session.use_cookies")) { $params = session_get_cookie_params(); setcookie(session_name(), '', time() - 42000, $params["path"], $params["domain"], $params["secure"], $params["httponly"]); }
        session_destroy(); header('Location: login.php?timeout=1'); exit;
    }
    $_SESSION['last_activity'] = $now;
}

function user_avatar($photo_path, $full_name, $size = 40) {
    $size = (int)$size; $has_photo = false;
    if (!empty($photo_path)) { $abs = __DIR__ . '/' . ltrim($photo_path, '/'); if (file_exists($abs)) $has_photo = true; }
    if ($has_photo) return '<img src="' . htmlspecialchars($photo_path, ENT_QUOTES) . '" alt="" class="user-avatar-img" style="width:' . $size . 'px;height:' . $size . 'px;border-radius:50%;object-fit:cover;">';
    $name = trim($full_name); $initials = '?';
    if ($name !== '') { $parts = preg_split('/\s+/', $name); if (count($parts) >= 2) $initials = strtoupper(mb_substr($parts[0], 0, 1) . mb_substr($parts[1], 0, 1)); else $initials = strtoupper(mb_substr($parts[0], 0, 1)); }
    return '<span class="user-avatar-initials" style="display:inline-flex;align-items:center;justify-content:center;width:' . $size . 'px;height:' . $size . 'px;border-radius:50%;background:linear-gradient(135deg,#1B3A5C 0%,#12283F 100%);color:#fff;font-weight:700;font-size:' . round($size * 0.4) . 'px;letter-spacing:0.5px;flex-shrink:0;">' . htmlspecialchars($initials) . '</span>';
}

function get_greeting() {
    $addis_time = time() + (3 * 3600); $hour = (int)date('H', $addis_time);
    if ($hour >= 5 && $hour < 12) return 'Good morning';
    elseif ($hour >= 12 && $hour < 17) return 'Good afternoon';
    elseif ($hour >= 17 && $hour < 21) return 'Good evening';
    else return 'Good night';
}

function check_system_lockdown($pdo) {
    if (session_status() !== PHP_SESSION_ACTIVE) session_start();
    
    // 1. ALLOW the login and logout pages so the admin can get in!
    $current_page = basename($_SERVER['PHP_SELF']);
    if (in_array($current_page, ['login.php', 'logout.php'])) {
        return;
    }
    
    // 2. Admins bypass the lockdown so they can fix things
    if (isset($_SESSION['role']) && $_SESSION['role'] === 'admin') {
        return;
    }

    try {
        $stmt = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'maintenance_mode' LIMIT 1");
        $maintenance = $stmt->fetchColumn();
        
        if ($maintenance == '1') {
            // Show the Maintenance Page and kill the script
            echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0"><title>Maintenance — SIPMS</title>';
            echo '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">';
            echo '<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">';
            echo '<style>body{background:#F7F8FA;display:flex;align-items:center;justify-content:center;height:100vh;margin:0;font-family:"Segoe UI",sans-serif;} .card-box{background:#fff;padding:50px 40px;border-radius:16px;box-shadow:0 10px 40px rgba(27,58,92,0.08);text-align:center;max-width:500px;width:90%;border-top:5px solid #1B3A5C;} .icon{font-size:60px;color:#1B3A5C;margin-bottom:20px;animation:pulse 2s infinite;} @keyframes pulse{0%,100%{transform:scale(1);}50%{transform:scale(1.05);}} h2{color:#1B3A5C;font-weight:700;margin-bottom:12px;} p{color:#6B7280;font-size:15px;line-height:1.6;} .btn-logout{display:inline-block;margin-top:24px;background:#1B3A5C;color:#fff;padding:10px 24px;border-radius:8px;text-decoration:none;font-weight:600;font-size:14px;transition:background 0.2s;} .btn-logout:hover{background:#12283F;color:#fff;}</style></head><body>';
            echo '<div class="card-box">';
            echo '<i class="bi bi-gear-wide-connected icon"></i>';
            echo '<h2>System Under Maintenance</h2>';
            echo '<p>The SIPMS portal is currently undergoing scheduled maintenance to improve your experience. We will be back online shortly. Please check back later.</p>';
            echo '<p style="margin-top:20px;font-size:13px;">- Wachemo University ICT Team</p>';
            
            // NEW LOGOUT BUTTON
            echo '<a href="logout.php" class="btn-logout"><i class="bi bi-box-arrow-right"></i> Logout / Switch Account</a>';
            
            echo '</div></body></html>';
            exit;
        }
    } catch (Exception $e) {
        // If the table doesn't exist yet, don't block the system
    }
}
function sipms_posted_department($department, $other_name = '') {
    $department = strtoupper(trim((string)$department));
    if ($department === 'OTHER') {
        $department = strtoupper(trim((string)$other_name));
    }
    return preg_replace('/\s+/', ' ', $department);
}

function internship_eligibility_error($department, $year, $grade = '') {
    $department = strtoupper(trim((string)$department));
    $year = (int)$year;
    $grade = strtoupper(trim((string)$grade));

    if ($department === '' || $department === 'OTHER') {
        return 'Eligibility Error: Department is required.';
    }
    if (!preg_match('/^[A-Z0-9][A-Z0-9 \-]{0,49}$/', $department)) {
        return 'Eligibility Error: Department name is not valid. Use letters, numbers, and spaces only.';
    }

    // FIX: Only check the grade if it is actually filled in
    if ($grade !== '') {
        if ($grade === 'F') {
            return 'Eligibility Error: A student with grade F cannot go to internship.';
        }
        if (!in_array($grade, ['A', 'B', 'C', 'D'], true)) {
            return 'Eligibility Error: Simulated grade must be A, B, C, or D. Grade F is not allowed.';
        }
    }

    if (in_array($department, ['CS', 'IT', 'IS'], true)) {
        if ($year !== 3) {
            return 'Eligibility Error: CS, IT, and IS students can go to internship only in Year 3.';
        }
        return null;
    }

    if ($department === 'SE') {
        if ($year !== 4) {
            return 'Eligibility Error: Software Engineering (SE) students can go to internship only in Year 4.';
        }
        return null;
    }

    if (!in_array($year, [3, 4, 5], true)) {
        return 'Eligibility Error: ' . $department . ' students can go to internship only in Year 3, Year 4, or Year 5.';
    }

    return null;
}
function sipms_send_email($to_email, $to_name, $subject, $html_body) {
    if (empty($to_email) || !filter_var($to_email, FILTER_VALIDATE_EMAIL)) {
        return "Invalid email address provided.";
    }

    $api_key = '4433674267c7a06b008ded4ce621234f'; // Your key
    $inbox_id = '5045626'; // Your Inbox ID
    $sender_email = 'hello@demomailtrap.com'; 
    $sender_name = 'Wachemo University SIPMS';
    $api_url = "https://sandbox.api.mailtrap.io/api/send/{$inbox_id}"; 

    $data = [
        'from' => ['email' => $sender_email, 'name' => $sender_name],
        'to' => [['email' => $to_email, 'name' => $to_name]],
        'subject' => $subject,
        'html' => $html_body
    ];

    try {
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $api_url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Authorization: Bearer ' . $api_key,
            'Content-Type: application/json'
        ]);
        
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10); 
        
        $response = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_error = curl_error($ch);
        curl_close($ch);

        // If success, return true
        if ($http_code >= 200 && $http_code < 300) {
            return true;
        }

        // If failed, return the EXACT error message so we can see it on the screen
        return "API Error (HTTP $http_code). Server said: " . $response . " | cURL Error: " . $curl_error;

    } catch (Exception $e) {
        return "System Error: " . $e->getMessage();
    }
}
// ==========================================
// EMAIL SENDING FUNCTION (PHPMailer + Gmail SMTP)
// ==========================================
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

// We need to manually require the PHPMailer files
require_once __DIR__ . '/PHPMailer/Exception.php';
require_once __DIR__ . '/PHPMailer/PHPMailer.php';
require_once __DIR__ . '/PHPMailer/SMTP.php';

function send_system_email($to_email, $to_name, $subject, $html_body) {
    $mail = new PHPMailer(true);

    try {
        // --- SMTP SERVER SETTINGS ---
        $mail->isSMTP();
        $mail->Host       = 'smtp.gmail.com'; 
        $mail->SMTPAuth   = true;
        
        // ⚠️ IMPORTANT: REPLACE THESE WITH YOUR REAL DETAILS ⚠️
        $mail->Username   = 'yohannesmood6@gmail.com'; // <--- PUT YOUR GMAIL HERE
        $mail->Password   = 'osbo fkse ptwc lvek';         // <--- PUT THE 16-LETTER APP PASSWORD HERE
        
        // FIX: Use Port 587 (TLS) which is more reliable on local servers
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS; 
        $mail->Port       = 587; 

        // FIX: Bypass SSL verification (MAMP/localhost often blocks SSL without this)
        $mail->SMTPOptions = array(
            'ssl' => array(
                'verify_peer' => false,
                'verify_peer_name' => false,
                'allow_self_signed' => true
            )
        );

        // --- EMAIL CONTENT ---
        $mail->setFrom('yohannesmood6@gmail.com', 'SIPMS System'); // <--- PUT YOUR GMAIL HERE AGAIN
        $mail->addAddress($to_email, $to_name);

        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $html_body;
        $mail->AltBody = strip_tags($html_body);

        $mail->send();
        return true; 
    } catch (Exception $e) {
        // RETURN THE ACTUAL ERROR MESSAGE INSTEAD OF FALSE
        return "Mailer Error: " . $mail->ErrorInfo; 
    }
}