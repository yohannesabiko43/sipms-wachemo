<?php
// Start output buffering to prevent "headers already sent" errors
ob_start();
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    ob_end_clean();
    exit;
}

// Allow all workflow roles to access this chat
$allowed_roles = ['cs_dept', 'college', 'academic_vp', 'admin_vp', 'industrial_linkage', 'admin', 'finance'];
if (!in_array($_SESSION['role'], $allowed_roles, true)) {
    header('Location: dashboard.php');
    ob_end_clean();
    exit;
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

$user_id   = (int)$_SESSION['user_id'];
$full_name = $_SESSION['full_name'];
$role      = $_SESSION['role'];

// ---------- CSRF PROTECTION (POST ONLY) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        if (isset($_POST['ajax'])) {
            header('Content-Type: application/json');
            echo json_encode(['status' => 'error', 'message' => 'Security check failed.']);
            exit;
        }
        flash_set('error', 'Security check failed', 'The message could not be sent.');
        header('Location: batch_conversation.php?id=' . (int)($_POST['batch_id'] ?? 0));
        exit;
    }
}

$batch_id = (int)($_GET['id'] ?? $_POST['batch_id'] ?? 0);
if ($batch_id <= 0) {
    header('Location: dashboard.php');
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM payment_batches WHERE batch_id = ? LIMIT 1");
$stmt->execute([$batch_id]);
$batch = $stmt->fetch();

if (!$batch) {
    header('Location: dashboard.php');
    exit;
}

// =========================================================
// AJAX HANDLER: FETCH NEW MESSAGES
// =========================================================
if (isset($_GET['fetch_messages']) && $_GET['fetch_messages'] == 1) {
    header('Content-Type: application/json');
    $last_id = (int)($_GET['last_id'] ?? 0);
    
    try {
        $stmt = $pdo->prepare("
            SELECT m.*, u.full_name, u.role
            FROM batch_messages m
            INNER JOIN users u ON u.user_id = m.sender_id
            WHERE m.batch_id = ? AND m.message_id > ?
            ORDER BY m.created_at ASC
        ");
        $stmt->execute([$batch_id, $last_id]);
        $new_messages = $stmt->fetchAll();
        
        $html = '';
        foreach ($new_messages as $m) {
            $is_mine = ($m['sender_id'] == $user_id);
            $role_label = $role_labels[$m['role']] ?? $m['role'];
            $time_formatted = date('M j, g:i A', strtotime($m['created_at']));
            $initial = strtoupper(substr($m['full_name'], 0, 1));
            $msg_text = htmlspecialchars($m['message']);
            $name_text = htmlspecialchars($m['full_name']);
            
            $html .= '
            <div class="chat-bubble-wrap ' . ($is_mine ? 'mine' : '') . '">
                <div class="chat-avatar">' . $initial . '</div>
                <div class="chat-bubble">
                    <div class="chat-meta">
                        <strong>' . $name_text . ' (' . $role_label . ')</strong>
                        <span>' . $time_formatted . '</span>
                    </div>
                    <div class="chat-msg-text">' . $msg_text . '</div>
                </div>
            </div>';
        }
        
        echo json_encode(['status' => 'success', 'html' => $html, 'last_id' => (empty($new_messages) ? $last_id : end($new_messages)['message_id'])]);
        exit;
    } catch (Exception $e) {
        echo json_encode(['status' => 'error', 'message' => 'Database error.']);
        exit;
    }
}

// =========================================================
// AJAX HANDLER: SEND NEW MESSAGE
// =========================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['ajax'])) {
    header('Content-Type: application/json');
    $msg = trim($_POST['message'] ?? '');
    
    if ($msg !== '') {
        try {
            $ins = $pdo->prepare("INSERT INTO batch_messages (batch_id, sender_id, message) VALUES (?, ?, ?)");
            $ins->execute([$batch_id, $user_id, $msg]);
            $new_id = (int)$pdo->lastInsertId();
            
            // Notify the other party
            $notify_msg = "New message from $full_name on Batch '{$batch['batch_name']}'.";
            if ($role === 'cs_dept') {
                $current_office = str_replace('pending_', '', $batch['status']);
                if ($current_office === 'college') notify_role($pdo, 'college', $notify_msg);
                elseif ($current_office === 'academic_vp') notify_role($pdo, 'academic_vp', $notify_msg);
                elseif ($current_office === 'admin_vp') notify_role($pdo, 'admin_vp', $notify_msg);
                elseif ($current_office === 'industrial') notify_role($pdo, 'industrial_linkage', $notify_msg);
                elseif ($current_office === 'finance') notify_role($pdo, 'finance', $notify_msg);
            } else {
                notify_role($pdo, 'cs_dept', $notify_msg);
                notify_role($pdo, 'admin', $notify_msg);
            }
            
            // Return the rendered HTML for this specific message
            $time_formatted = date('M j, g:i A');
            $initial = strtoupper(substr($full_name, 0, 1));
            $msg_text = htmlspecialchars($msg);
            $name_text = htmlspecialchars($full_name);
            $role_label = $role_labels[$role] ?? $role;
            
            $html = '
            <div class="chat-bubble-wrap mine" style="animation: popIn 0.3s ease;">
                <div class="chat-avatar">' . $initial . '</div>
                <div class="chat-bubble">
                    <div class="chat-meta">
                        <strong>' . $name_text . ' (' . $role_label . ')</strong>
                        <span>' . $time_formatted . '</span>
                    </div>
                    <div class="chat-msg-text">' . $msg_text . '</div>
                </div>
            </div>';
            
            echo json_encode(['status' => 'success', 'html' => $html, 'new_id' => $new_id]);
            exit;
        } catch (Exception $e) {
            echo json_encode(['status' => 'error', 'message' => 'Failed to save message.']);
            exit;
        }
    } else {
        echo json_encode(['status' => 'error', 'message' => 'Message cannot be empty.']);
        exit;
    }
}

// ---------- FETCH INITIAL CONVERSATION ----------
$messages = [];
try {
    $stmt = $pdo->prepare("
        SELECT m.*, u.full_name, u.role
        FROM batch_messages m
        INNER JOIN users u ON u.user_id = m.sender_id
        WHERE m.batch_id = ?
        ORDER BY m.created_at ASC
    ");
    $stmt->execute([$batch_id]);
    $messages = $stmt->fetchAll();
} catch (Exception $e) {
    $messages = [];
}

// Get highest message ID for polling
$last_msg_id = 0;
if (!empty($messages)) {
    $last_msg = end($messages);
    $last_msg_id = (int)$last_msg['message_id'];
}

$role_labels = [
    'student'            => 'Student',
    'cs_dept'            => 'CS Department',
    'college'            => 'College Office',
    'academic_vp'        => 'Academic VP',
    'admin_vp'           => 'Admin VP',
    'industrial_linkage' => 'Industrial Linkage',
    'finance'            => 'Finance',
    'admin'              => 'Administrator',
];

// Determine back link
$back_link = 'dashboard.php';
if ($role === 'cs_dept') $back_link = 'cs_dept.php';
elseif ($role === 'college') $back_link = 'college.php';
elseif ($role === 'academic_vp') $back_link = 'academic_vp.php';
elseif ($role === 'admin_vp') $back_link = 'admin_vp.php';
elseif ($role === 'industrial_linkage') $back_link = 'industrial.php';
elseif ($role === 'finance') $back_link = 'finance.php';
elseif ($role === 'admin') $back_link = 'admin.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Conversation — SIPMS</title>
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

        .chat-panel {
            background: #fff;
            border-radius: 16px;
            box-shadow: 0 10px 40px rgba(27,58,92,0.08);
            display: flex;
            flex-direction: column;
            height: 70vh;
            overflow: hidden;
            border: 1px solid var(--wcu-border);
        }

        .chat-header {
            padding: 18px 24px;
            background: var(--wcu-navy);
            color: #fff;
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .chat-header h5 { margin: 0; font-size: 16px; font-weight: 700; }
        .chat-header p { margin: 0; font-size: 12px; opacity: 0.8; }

        .chat-messages {
            flex: 1;
            overflow-y: auto;
            padding: 24px;
            background: #F8FAFC;
            display: flex;
            flex-direction: column;
            gap: 20px;
            scroll-behavior: smooth;
        }

        .chat-bubble-wrap {
            display: flex;
            gap: 12px;
            max-width: 80%;
            animation: popIn 0.3s ease;
        }
        @keyframes popIn {
            from { opacity: 0; transform: translateY(10px) scale(0.98); }
            to { opacity: 1; transform: translateY(0) scale(1); }
        }
        .chat-bubble-wrap.mine {
            align-self: flex-end;
            flex-direction: row-reverse;
        }

        .chat-avatar {
            width: 36px; height: 36px;
            border-radius: 50%;
            background: var(--wcu-navy);
            color: #fff;
            display: flex; align-items: center; justify-content: center;
            font-weight: 700; font-size: 14px;
            flex-shrink: 0;
        }
        .chat-bubble-wrap.mine .chat-avatar {
            background: var(--wcu-gold);
        }

        .chat-bubble {
            background: #fff;
            border: 1px solid var(--wcu-border);
            padding: 14px 18px;
            border-radius: 16px;
            border-top-left-radius: 4px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.03);
        }
        .chat-bubble-wrap.mine .chat-bubble {
            background: #EEF3F9;
            border-color: #DCE6F1;
            border-top-left-radius: 16px;
            border-top-right-radius: 4px;
        }

        .chat-meta {
            font-size: 11px;
            color: #6B7280;
            margin-bottom: 6px;
            display: flex;
            justify-content: space-between;
            gap: 20px;
        }
        .chat-meta strong { color: var(--wcu-navy); }
        .chat-msg-text { font-size: 14px; color: #1A1A1A; line-height: 1.5; white-space: pre-wrap; }

        .chat-input-area {
            padding: 16px 24px;
            background: #fff;
            border-top: 1px solid var(--wcu-border);
        }
        .chat-input-form {
            display: flex;
            gap: 12px;
            align-items: flex-end;
        }
        .chat-textarea {
            flex: 1;
            resize: none;
            border: 1.5px solid var(--wcu-border);
            border-radius: 12px;
            padding: 12px 16px;
            font-size: 14px;
            max-height: 120px;
            outline: none;
        }
        .chat-textarea:focus {
            border-color: var(--wcu-navy);
            box-shadow: 0 0 0 3px rgba(27,58,92,0.08);
        }
        .btn-send {
            background: var(--wcu-navy);
            color: #fff;
            border: none;
            border-radius: 12px;
            width: 48px;
            height: 48px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 20px;
            cursor: pointer;
            transition: background 0.15s;
        }
        .btn-send:hover { background: var(--wcu-navy-dark); }
        .btn-send:disabled { opacity: 0.5; cursor: not-allowed; }

        .chat-empty {
            text-align: center;
            color: #9CA3AF;
            font-size: 14px;
            margin: auto;
        }
        .chat-empty i { font-size: 48px; color: #D1D5DB; margin-bottom: 12px; display: block; }
    </style>
</head>
<body>

<header class="topbar">
    <div class="topbar-inner">
        <img src="assets/images/wcu-logo.png" alt="WCU">
        <div>
            <div class="topbar-title">Wachemo University — SIPMS</div>
            <div class="topbar-sub">Conversation Thread</div>
        </div>
        <div class="topbar-right">
            <a href="<?php echo htmlspecialchars($back_link); ?>"><i class="bi bi-arrow-left"></i> Back</a>
            <a href="logout.php?token=<?php echo urlencode(csrf_token()); ?>"><i class="bi bi-box-arrow-right"></i> Logout</a>
        </div>
    </div>
</header>

<main class="container-main">

    <div class="page-title">Batch Conversation</div>
    <div class="page-sub">
        Batch: <strong><?php echo htmlspecialchars($batch['batch_name']); ?></strong> 
        &middot; Status: <span class="badge bg-primary"><?php echo htmlspecialchars($batch['status']); ?></span>
    </div>

    <div class="chat-panel">
        
        <div class="chat-header">
            <div style="width: 40px; height: 40px; background: rgba(255,255,255,0.1); border-radius: 10px; display: flex; align-items: center; justify-content: center; font-size: 20px;">
                <i class="bi bi-chat-dots-fill"></i>
            </div>
            <div>
                <h5>Discussion Thread</h5>
                <p>Communicate with other offices regarding this batch.</p>
            </div>
        </div>

        <div class="chat-messages" id="chatMessages">
            <?php if (empty($messages)): ?>
                <div class="chat-empty" id="emptyState">
                    <i class="bi bi-chat-square-text"></i>
                    No messages yet.<br>Start the conversation below.
                </div>
            <?php else: ?>
                <?php foreach ($messages as $m): ?>
                    <?php $is_mine = ($m['sender_id'] == $user_id); ?>
                    <div class="chat-bubble-wrap <?php echo $is_mine ? 'mine' : ''; ?>">
                        <div class="chat-avatar">
                            <?php echo strtoupper(substr($m['full_name'], 0, 1)); ?>
                        </div>
                        <div class="chat-bubble">
                            <div class="chat-meta">
                                <strong><?php echo htmlspecialchars($m['full_name']); ?> (<?php echo htmlspecialchars($role_labels[$m['role']] ?? $m['role']); ?>)</strong>
                                <span><?php echo date('M j, g:i A', strtotime($m['created_at'])); ?></span>
                            </div>
                            <div class="chat-msg-text"><?php echo htmlspecialchars($m['message']); ?></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <div class="chat-input-area">
            <form method="POST" action="batch_conversation.php" class="chat-input-form" id="chatForm">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="batch_id" value="<?php echo (int)$batch_id; ?>">
                <textarea name="message" id="chatInput" class="chat-textarea" rows="1" placeholder="Type your message here..." required></textarea>
                <button type="submit" class="btn-send" id="sendBtn" title="Send Message">
                    <i class="bi bi-send-fill"></i>
                </button>
            </form>
        </div>

    </div>

</main>

<script>
    const chatMessages = document.getElementById('chatMessages');
    const chatForm = document.getElementById('chatForm');
    const chatInput = document.getElementById('chatInput');
    const sendBtn = document.getElementById('sendBtn');
    let lastMsgId = <?php echo $last_msg_id; ?>;
    let isFetching = false;

    // Auto-scroll to bottom on load
    chatMessages.scrollTop = chatMessages.scrollHeight;

    // Textarea auto-resize
    chatInput.addEventListener('input', function() {
        this.style.height = 'auto';
        this.style.height = (this.scrollHeight) + 'px';
    });

    // Handle form submission via AJAX
    chatForm.addEventListener('submit', function(e) {
        e.preventDefault();
        const message = chatInput.value.trim();
        if (message === '') return;

        sendBtn.disabled = true;
        const formData = new FormData(this);
        formData.append('ajax', '1');

        fetch('batch_conversation.php', {
            method: 'POST',
            body: formData
        })
        .then(response => response.json())
        .then(data => {
            if (data.status === 'success') {
                // Remove empty state if it exists
                const emptyState = document.getElementById('emptyState');
                if (emptyState) emptyState.remove();

                // Append new message
                chatMessages.insertAdjacentHTML('beforeend', data.html);
                lastMsgId = data.new_id;
                chatInput.value = '';
                chatInput.style.height = 'auto'; // Reset height
                chatMessages.scrollTop = chatMessages.scrollHeight;
            } else {
                alert(data.message || 'Failed to send message.');
            }
        })
        .catch(err => console.error('Error:', err))
        .finally(() => {
            sendBtn.disabled = false;
            chatInput.focus();
        });
    });

    // Poll for new messages every 3 seconds
    setInterval(() => {
        if (isFetching) return;
        isFetching = true;

        fetch(`batch_conversation.php?id=<?php echo $batch_id; ?>&fetch_messages=1&last_id=${lastMsgId}`)
            .then(response => response.json())
            .then(data => {
                if (data.status === 'success' && data.html.trim() !== '') {
                    // Remove empty state if it exists
                    const emptyState = document.getElementById('emptyState');
                    if (emptyState) emptyState.remove();

                    chatMessages.insertAdjacentHTML('beforeend', data.html);
                    lastMsgId = data.last_id;
                    
                    // Only auto-scroll if user is already near the bottom
                    const isNearBottom = chatMessages.scrollHeight - chatMessages.scrollTop - chatMessages.clientHeight < 100;
                    if (isNearBottom) {
                        chatMessages.scrollTop = chatMessages.scrollHeight;
                    }
                }
            })
            .catch(err => console.error('Polling error:', err))
            .finally(() => {
                isFetching = false;
            });
    }, 3000);
</script>

</body>
</html>