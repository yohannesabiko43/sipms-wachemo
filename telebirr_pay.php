<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if ($_SESSION['role'] !== 'finance') {
    header('Location: dashboard.php');
    exit;
}

require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

$user_id   = (int)$_SESSION['user_id'];
$full_name = $_SESSION['full_name'];

// ---------- CSRF PROTECTION ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        flash_set('error', 'Security check failed', 'The payment request was blocked. Please try again.');
        header('Location: finance.php');
        exit;
    }
} else {
    if (!csrf_verify($_GET['token'] ?? '')) {
        flash_set('error', 'Security check failed', 'The link you followed is invalid or expired.');
        header('Location: finance.php');
        exit;
    }
}

$batch_id   = (int)($_GET['batch_id']   ?? $_POST['batch_id']   ?? 0);
$request_id = (int)($_GET['request_id'] ?? $_POST['request_id'] ?? 0);
$amount     = (float)($_GET['amount']   ?? $_POST['amount']     ?? 0);

if ($batch_id <= 0 || $request_id <= 0) {
    header('Location: finance.php');
    exit;
}

// Policies
$SERVICE_FEE = 0.00;
$MIN_AMOUNT  = 1.00;
try {
    $r1 = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'telebirr_service_fee' LIMIT 1")->fetch();
    if ($r1 && is_numeric($r1['setting_value'])) $SERVICE_FEE = (float)$r1['setting_value'];
    $r2 = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'min_payment_amount' LIMIT 1")->fetch();
    if ($r2 && is_numeric($r2['setting_value']))  $MIN_AMOUNT  = (float)$r2['setting_value'];
} catch (Exception $e) { /* keep fallbacks */ }

$stmt = $pdo->prepare("
    SELECT pr.*, u.full_name AS student_name, u.institution_id, u.phone,
           u.bank_name, u.bank_account_number,
           pb.batch_name, pb.semester, pb.year
    FROM payment_requests pr
    INNER JOIN users u ON u.user_id = pr.student_id
    INNER JOIN payment_batches pb ON pb.batch_id = pr.batch_id
    WHERE pr.request_id = ? AND pr.batch_id = ? AND pr.status = 'pending_finance'
    LIMIT 1
");
$stmt->execute([$request_id, $batch_id]);
$req = $stmt->fetch();

if (!$req) {
    header("Location: finance_review.php?id=$batch_id&token=" . urlencode(csrf_token()));
    exit;
}

if ($amount <= 0) $amount = 1000.00;
$total_charge = $amount + $SERVICE_FEE;

$step = (int)($_POST['step'] ?? 1);
$error = '';
$success_data = null;

$otp_session_key   = 'otp_' . $request_id;
$otp_attempts_key  = 'otp_attempts_' . $request_id;
$otp_expires_key   = 'otp_expires_' . $request_id;

// STEP 1 → 2
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $step === 1) {
    if ($amount < $MIN_AMOUNT) {
        $error = 'Amount must be at least ' . number_format($MIN_AMOUNT, 2) . ' ETB.';
        $step = 1;
    } else {
        $step = 2;
    }
}

// STEP 2: PIN
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $step === 2) {
    $pin = trim($_POST['pin'] ?? '');
    if (!preg_match('/^\d{4}$/', $pin)) {
        $error = 'Please enter a valid 4-digit PIN.';
        $step = 2;
    } else {
        $_SESSION[$otp_session_key]  = (string)random_int(100000, 999999);
        $_SESSION[$otp_attempts_key] = 0;
        $_SESSION[$otp_expires_key]  = time() + 120; // 2 minutes from now
        $step = 3;
    }
}

// STEP 3: OTP → process
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $step === 3) {
    $otp      = trim($_POST['otp'] ?? '');
    $expected = $_SESSION[$otp_session_key] ?? '';
    $expires  = (int)($_SESSION[$otp_expires_key]  ?? 0);
    $attempts = (int)($_SESSION[$otp_attempts_key] ?? 0);

    if ($expected === '' || $expires < time()) {
        // Code expired or no code in session
        unset($_SESSION[$otp_session_key], $_SESSION[$otp_expires_key], $_SESSION[$otp_attempts_key]);
        $error = 'Your verification code has expired. Please go back and request a new one.';
        $step  = 2;
    } elseif (!hash_equals($expected, $otp)) {
        $attempts++;
        $_SESSION[$otp_attempts_key] = $attempts;

        if ($attempts >= 3) {
            unset($_SESSION[$otp_session_key], $_SESSION[$otp_expires_key], $_SESSION[$otp_attempts_key]);
            $error = 'Too many incorrect attempts. For your security, please go back and start again.';
            $step  = 2;
        } else {
            $remaining = 3 - $attempts;
            $error = "Incorrect verification code. You have $remaining attempt" . ($remaining == 1 ? '' : 's') . " remaining.";
            $step  = 3;
        }
    } else {
        // ===== CORRECT OTP — process payment =====
        unset($_SESSION[$otp_session_key], $_SESSION[$otp_expires_key], $_SESSION[$otp_attempts_key]);

        try {
            $pdo->beginTransaction();

            $year = date('Y');
            $ref = 'TB-' . $year . '-' . strtoupper(substr(uniqid('', true), -6));
            $tries = 0;
            while ($tries < 5) {
                $dup = $pdo->prepare("SELECT transaction_id FROM telebirr_transactions WHERE reference = ? LIMIT 1");
                $dup->execute([$ref]);
                if (!$dup->fetch()) break;
                $ref = 'TB-' . $year . '-' . strtoupper(substr(uniqid('', true), -6));
                $tries++;
            }

            $ins = $pdo->prepare("
                INSERT INTO telebirr_transactions (request_id, student_id, amount, reference, status, processed_by)
                VALUES (?, ?, ?, ?, 'completed', ?)
            ");
            $ins->execute([$request_id, (int)$req['student_id'], $amount, $ref, $user_id]);

            $upd = $pdo->prepare("UPDATE payment_requests SET status = 'paid', amount = ? WHERE request_id = ?");
            $upd->execute([$amount, $request_id]);

            $notif = $pdo->prepare("INSERT INTO notifications (recipient_id, message, type) VALUES (?, ?, 'success')");
            $notif->execute([
                (int)$req['student_id'],
                "Your payment has been processed. Amount: " . number_format($amount, 2) . " ETB. TeleBirr Reference: $ref"
            ]);

            $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_id, target_type, ip_address) VALUES (?, 'PROCESS_TELEBIRR_PAYMENT', ?, 'payment_request', ?)");
            $log->execute([$user_id, $request_id, $_SERVER['REMOTE_ADDR'] ?? null]);

            notify_role(
                $pdo,
                'cs_dept',
                "Payment completed for {$req['student_name']} ({$req['institution_id']}) in batch '{$req['batch_name']}'. Amount: "
                . number_format($amount, 2) . " ETB. Reference: $ref"
            );

            $cnt = $pdo->prepare("SELECT COUNT(*) AS total, SUM(CASE WHEN status='paid' THEN 1 ELSE 0 END) AS paid FROM payment_requests WHERE batch_id = ?");
            $cnt->execute([$batch_id]);
            $c = $cnt->fetch();
            if ((int)$c['total'] > 0 && (int)$c['total'] === (int)$c['paid']) {
                $upd_b = $pdo->prepare("UPDATE payment_batches SET status = 'paid' WHERE batch_id = ?");
                $upd_b->execute([$batch_id]);

                $hist = $pdo->prepare("INSERT INTO batch_status_history (batch_id, status, changed_by, note) VALUES (?, 'paid', ?, ?)");
                $hist->execute([$batch_id, $user_id, "All students paid via TeleBirr (payment reference: $ref)"]);
            }

            $pdo->commit();

            $success_data = [
                'reference'      => $ref,
                'amount'         => $amount,
                'service_fee'    => $SERVICE_FEE,
                'total_charge'   => $total_charge,
                'student_name'   => $req['student_name'],
                'institution_id' => $req['institution_id'],
                'phone'          => $req['phone'] ?: 'N/A',
                'bank_name'      => $req['bank_name'] ?: 'N/A',
                'bank_account'   => $req['bank_account_number'] ?: 'N/A',
                'batch_name'     => $req['batch_name'],
                'date'           => date('Y-m-d H:i:s'),
            ];
            $step = 4;

        } catch (Exception $e) {
            $pdo->rollBack();
            $error = 'Payment processing failed. Please try again.';
            $step = 3;
        }
    }
}

$current_otp      = $_SESSION[$otp_session_key]  ?? '';
$current_attempts = (int)($_SESSION[$otp_attempts_key] ?? 0);
$current_expires  = (int)($_SESSION[$otp_expires_key]  ?? 0);
$seconds_left     = $current_expires > 0 ? max(0, $current_expires - time()) : 0;

$csrf = csrf_token();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>TeleBirr Payment — SIPMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <style>
        :root {
            --tb-green: #0E7C3A;
            --tb-green-light: #16A34A;
            --tb-green-dark: #0A5A2A;
            --tb-gold: #F5B700;
            --tb-bg: #EDF1F4;
            --tb-border: #E2E5EA;
            --tb-red: #dc3545;
        }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100dvh; background: var(--tb-bg); font-family: 'Segoe UI', system-ui, -apple-system, sans-serif; color: #1A1A1A; overflow-x: hidden; }
        .tb-shell { min-height: 100dvh; display: flex; flex-direction: column; }

        .tb-topbar { background: linear-gradient(135deg, var(--tb-green) 0%, var(--tb-green-dark) 100%); color: #fff; padding: 14px 0; box-shadow: 0 4px 14px rgba(14,124,58,0.25); position: relative; overflow: hidden; }
        .tb-topbar::after { content: ""; position: absolute; width: 200px; height: 200px; border-radius: 50%; background: rgba(255,255,255,0.06); top: -100px; right: -60px; }
        .tb-topbar-inner { max-width: 520px; margin: 0 auto; padding: 0 20px; display: flex; align-items: center; gap: 12px; position: relative; z-index: 1; }
        
        /* UPDATED LOGO STYLE */
        .tb-logo { width: 44px; height: 44px; border-radius: 12px; background: #fff; padding: 4px; display: flex; align-items: center; justify-content: center; flex-shrink: 0; box-shadow: 0 4px 12px rgba(0,0,0,0.15); animation: logoPulse 3s ease-in-out infinite; }
        .tb-logo img { width: 100%; height: 100%; object-fit: contain; border-radius: 8px; }
        
        @keyframes logoPulse {
            0%, 100% { box-shadow: 0 4px 12px rgba(0,0,0,0.15), 0 0 0 0 rgba(255,255,255,0.4); }
            50%      { box-shadow: 0 4px 12px rgba(0,0,0,0.15), 0 0 0 10px rgba(255,255,255,0); }
        }
        .tb-brand { font-size: 16px; font-weight: 700; line-height: 1.1; }
        .tb-brand small { display: block; font-size: 11px; font-weight: 400; opacity: 0.9; margin-top: 2px; }
        .tb-signal { margin-left: auto; display: flex; gap: 3px; align-items: flex-end; height: 16px; }
        .tb-signal span { width: 3px; border-radius: 1px; background: #fff; animation: signalBar 1.4s ease-in-out infinite; }
        .tb-signal span:nth-child(1) { height: 4px;  animation-delay: 0s; }
        .tb-signal span:nth-child(2) { height: 8px;  animation-delay: 0.15s; }
        .tb-signal span:nth-child(3) { height: 12px; animation-delay: 0.3s; }
        .tb-signal span:nth-child(4) { height: 16px; animation-delay: 0.45s; }
        @keyframes signalBar { 0%, 100% { opacity: 1; } 50% { opacity: 0.35; } }
        .tb-live-clock { margin-left: 12px; font-size: 12px; opacity: 0.9; font-family: 'Consolas', monospace; letter-spacing: 0.5px; min-width: 60px; text-align: right; }

        .tb-container { flex: 1; max-width: 520px; width: 100%; margin: 0 auto; padding: 24px 20px 40px; }

        .tb-steps { display: flex; justify-content: space-between; margin-bottom: 28px; position: relative; }
        .tb-steps::before { content: ""; position: absolute; top: 15px; left: 40px; right: 40px; height: 2px; background: #D9DDE3; z-index: 1; }
        .tb-step { display: flex; flex-direction: column; align-items: center; gap: 6px; position: relative; z-index: 2; flex: 1; }
        .tb-step .circle { width: 32px; height: 32px; border-radius: 50%; background: #D9DDE3; color: #8A9099; display: flex; align-items: center; justify-content: center; font-size: 13px; font-weight: 700; border: 3px solid var(--tb-bg); transition: all 0.4s cubic-bezier(0.34, 1.56, 0.64, 1); }
        .tb-step.active .circle { background: var(--tb-green); color: #fff; transform: scale(1.15); box-shadow: 0 0 0 6px rgba(14,124,58,0.15); animation: stepPulse 2s ease-in-out infinite; }
        .tb-step.done .circle { background: #198754; color: #fff; }
        @keyframes stepPulse {
            0%, 100% { box-shadow: 0 0 0 6px rgba(14,124,58,0.15); }
            50%      { box-shadow: 0 0 0 12px rgba(14,124,58,0.05); }
        }
        .tb-step .label { font-size: 10px; text-transform: uppercase; letter-spacing: 0.4px; color: #8A9099; font-weight: 600; text-align: center; }
        .tb-step.active .label { color: var(--tb-green); }
        .tb-step.done .label { color: #198754; }

        .tb-card { background: #fff; border-radius: 18px; padding: 30px 26px; box-shadow: 0 20px 50px rgba(0,0,0,0.08), 0 2px 4px rgba(0,0,0,0.02); animation: cardSlide 0.5s cubic-bezier(0.22, 1, 0.36, 1) both; }
        @keyframes cardSlide { from { opacity: 0; transform: translateY(24px) scale(0.98); } to { opacity: 1; transform: translateY(0) scale(1); } }
        .tb-card h2 { font-size: 20px; font-weight: 700; color: #12283F; margin-bottom: 6px; }
        .tb-card .sub { font-size: 13px; color: #6B7280; margin-bottom: 24px; }

        .info-row { display: flex; justify-content: space-between; padding: 12px 0; border-bottom: 1px solid #F0F2F5; font-size: 14px; animation: rowIn 0.4s ease both; }
        .info-row:nth-child(2) { animation-delay: 0.05s; }
        .info-row:nth-child(3) { animation-delay: 0.1s; }
        .info-row:nth-child(4) { animation-delay: 0.15s; }
        .info-row:last-child { border-bottom: none; }
        @keyframes rowIn { from { opacity: 0; transform: translateX(-8px); } to { opacity: 1; transform: translateX(0); } }
        .info-row .k { color: #6B7280; }
        .info-row .v { color: #12283F; font-weight: 600; text-align: right; max-width: 60%; word-break: break-word; }

        .amount-hero { text-align: center; padding: 26px 16px; background: linear-gradient(135deg, #F0FBF4 0%, #E3F6EA 100%); border-radius: 14px; margin-bottom: 20px; border: 1px dashed #B7E4C7; position: relative; overflow: hidden; }
        .amount-hero::after { content: ""; position: absolute; width: 120px; height: 120px; border-radius: 50%; background: rgba(14,124,58,0.06); top: -60px; right: -40px; }
        .amount-hero .lbl { font-size: 12px; text-transform: uppercase; color: #6B7280; letter-spacing: 0.6px; font-weight: 600; }
        .amount-hero .val { font-size: 34px; font-weight: 800; color: var(--tb-green); margin-top: 6px; position: relative; z-index: 1; transition: all 0.3s; }
        .amount-hero .val small { font-size: 16px; font-weight: 600; opacity: 0.8; margin-left: 4px; }

        .bank-destination {
            background: linear-gradient(135deg, #F0FBF4 0%, #E3F6EA 100%);
            border: 1px solid #B7E4C7;
            border-left: 4px solid #198754;
            border-radius: 12px;
            padding: 14px 18px;
            margin: 16px 0;
            display: flex;
            gap: 14px;
            align-items: center;
            animation: rowIn 0.4s ease 0.2s both;
        }
        .bank-destination.no-bank {
            background: linear-gradient(135deg, #FFF8E1 0%, #FFFCF0 100%);
            border-color: #FFE69C;
            border-left-color: #D4A017;
        }
        .bank-destination .bico {
            width: 44px; height: 44px; border-radius: 10px;
            background: #fff; color: #198754;
            display: flex; align-items: center; justify-content: center;
            font-size: 22px; flex-shrink: 0;
            box-shadow: 0 2px 8px rgba(25,135,84,0.15);
        }
        .bank-destination.no-bank .bico { color: #D4A017; box-shadow: 0 2px 8px rgba(212,160,23,0.15); }
        .bank-destination .blabel { font-size: 10px; text-transform: uppercase; letter-spacing: 0.5px; color: #6B7280; font-weight: 700; }
        .bank-destination .bname { font-size: 14px; font-weight: 700; color: #0F5132; margin-top: 1px; }
        .bank-destination .bnum { font-family: 'Consolas', monospace; font-size: 15px; font-weight: 700; color: #0F5132; letter-spacing: 1px; margin-top: 2px; }
        .bank-destination.no-bank .bname,
        .bank-destination.no-bank .bnum { color: #7A5A00; }

        .fee-row { background: #F8FAFB; border: 1px solid var(--tb-border); border-radius: 12px; padding: 14px 18px; margin-top: 14px; font-size: 13px; }
        .fee-row .fee-line { display: flex; justify-content: space-between; padding: 4px 0; color: #4B5563; }
        .fee-row .fee-line.total { font-weight: 800; color: #12283F; font-size: 16px; border-top: 1px solid #D9DDE3; margin-top: 8px; padding-top: 10px; }

        .btn-tb-primary { background: linear-gradient(135deg, var(--tb-green) 0%, var(--tb-green-dark) 100%); color: #fff; border: none; padding: 16px; min-height: 54px; border-radius: 14px; font-weight: 700; font-size: 15px; width: 100%; transition: all 0.2s; -webkit-tap-highlight-color: transparent; box-shadow: 0 6px 20px rgba(14,124,58,0.3); }
        .btn-tb-primary:hover { transform: translateY(-2px); box-shadow: 0 10px 26px rgba(14,124,58,0.4); }
        .btn-tb-primary:active { transform: translateY(0); }
        .btn-tb-primary:disabled { opacity: 0.6; cursor: not-allowed; }
        .btn-tb-outline { background: #fff; color: #4B5563; border: 1.5px solid var(--tb-border); padding: 16px; min-height: 54px; border-radius: 14px; font-weight: 600; font-size: 15px; text-decoration: none; display: inline-flex; align-items: center; justify-content: center; gap: 6px; transition: all 0.15s; }
        .btn-tb-outline:hover { background: #F4F5F7; color: #374151; }

        .code-boxes { display: flex; justify-content: center; gap: 12px; margin: 24px 0 16px; }
        .code-boxes.pin .code-box { width: 60px; height: 60px; font-size: 26px; }
        .code-boxes.otp .code-box { width: 48px; height: 58px; font-size: 24px; }
        .code-box { background: #fff; border: 2px solid var(--tb-border); border-radius: 12px; display: flex; align-items: center; justify-content: center; font-weight: 800; color: var(--tb-green); font-family: 'Consolas', monospace; transition: all 0.18s ease; position: relative; overflow: hidden; }
        .code-box.filled { border-color: var(--tb-green); background: linear-gradient(135deg, #F0FBF4 0%, #E3F6EA 100%); animation: digitPop 0.25s cubic-bezier(0.34, 1.56, 0.64, 1); }
        .code-box.active { border-color: var(--tb-green); box-shadow: 0 0 0 4px rgba(14,124,58,0.12); animation: activeBox 1.4s ease-in-out infinite; }
        @keyframes digitPop { 0% { transform: scale(0.85); } 60% { transform: scale(1.08); } 100% { transform: scale(1); } }
        @keyframes activeBox { 0%, 100% { box-shadow: 0 0 0 4px rgba(14,124,58,0.12); } 50% { box-shadow: 0 0 0 8px rgba(14,124,58,0.05); } }
        .hidden-code-input { position: absolute; opacity: 0; pointer-events: none; width: 1px; height: 1px; }

        .phone-banner { text-align: center; padding: 16px 0 8px; }
        .phone-banner .icon { width: 76px; height: 76px; background: linear-gradient(135deg, #E3F6EA 0%, #C8EBD6 100%); color: var(--tb-green); border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 36px; margin: 0 auto 14px; position: relative; animation: phonePulse 2.2s ease-in-out infinite; }
        .phone-banner .icon::before,
        .phone-banner .icon::after { content: ""; position: absolute; inset: 0; border-radius: 50%; border: 2px solid var(--tb-green); animation: ripple 2.2s ease-out infinite; }
        .phone-banner .icon::after { animation-delay: 1.1s; }
        @keyframes phonePulse { 0%, 100% { transform: scale(1); } 50% { transform: scale(1.04); } }
        @keyframes ripple { 0% { transform: scale(1); opacity: 0.6; } 100% { transform: scale(1.6); opacity: 0; } }
        .phone-banner h3 { font-size: 17px; font-weight: 700; color: #12283F; margin-bottom: 6px; }
        .phone-banner p { font-size: 13px; color: #6B7280; margin: 0; line-height: 1.5; }
        .phone-banner .num { color: var(--tb-green); font-weight: 700; font-family: 'Consolas', monospace; }

        .demo-hint { background: linear-gradient(135deg, #FFFCF0 0%, #FFF8E1 100%); border-left: 4px solid var(--tb-gold); padding: 12px 16px; border-radius: 8px; font-size: 12px; color: #7A5A00; margin-top: 16px; line-height: 1.5; }
        .demo-hint strong { color: #4A3800; }

        /* ================= OTP TIMER ================= */
        .otp-timer-bar {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            margin-top: 18px;
            padding: 12px 16px;
            border-radius: 12px;
            background: linear-gradient(135deg, #F0FBF4 0%, #E3F6EA 100%);
            border: 1px solid #B7E4C7;
            font-size: 14px;
            color: #0F5132;
            font-weight: 600;
        }
        .otp-timer-bar.warning {
            background: linear-gradient(135deg, #FFF8E1 0%, #FFFCF0 100%);
            border-color: #FFE69C;
            color: #7A5A00;
        }
        .otp-timer-bar.expired {
            background: linear-gradient(135deg, #FFF0F1 0%, #FCE4E6 100%);
            border-color: #F5C6CB;
            color: #842029;
        }
        .otp-timer-bar .timer-icon {
            width: 28px; height: 28px;
            border-radius: 50%;
            background: #fff;
            display: flex; align-items: center; justify-content: center;
            font-size: 14px;
            color: var(--tb-green);
        }
        .otp-timer-bar.warning .timer-icon { color: #D4A017; }
        .otp-timer-bar.expired .timer-icon { color: var(--tb-red); }
        .otp-timer-bar .timer-digits {
            font-family: 'Consolas', monospace;
            font-size: 18px;
            font-weight: 800;
            letter-spacing: 1px;
        }
        .otp-timer-bar .attempts-note {
            margin-left: auto;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            opacity: 0.85;
        }

        /* ================= SMS NOTIFICATION ================= */
        .sms-notification {
            position: fixed;
            top: 20px;
            right: 20px;
            max-width: 360px;
            width: calc(100vw - 40px);
            background: rgba(250, 250, 250, 0.98);
            backdrop-filter: blur(20px);
            -webkit-backdrop-filter: blur(20px);
            border-radius: 20px;
            box-shadow: 0 20px 60px rgba(0,0,0,0.25), 0 2px 8px rgba(0,0,0,0.08);
            padding: 16px 18px;
            z-index: 10000;
            transform: translateX(calc(100% + 40px));
            transition: transform 0.5s cubic-bezier(0.22, 1, 0.36, 1);
            cursor: pointer;
            user-select: none;
        }
        .sms-notification.show { transform: translateX(0); }
        .sms-notification.hide { transform: translateX(calc(100% + 40px)); }

        .sms-header {
            display: flex;
            align-items: center;
            gap: 12px;
            margin-bottom: 10px;
        }
        .sms-app-icon {
            width: 40px; height: 40px;
            border-radius: 12px;
            background: #fff; padding: 3px;
            display: flex; align-items: center; justify-content: center;
            flex-shrink: 0;
            box-shadow: 0 4px 12px rgba(14,124,58,0.35);
        }
        .sms-app-icon img { width: 100%; height: 100%; object-fit: contain; border-radius: 8px; }
        .sms-app-info { flex: 1; min-width: 0; }
        .sms-app-name {
            font-size: 13px;
            font-weight: 700;
            color: #12283F;
            line-height: 1.2;
        }
        .sms-app-time {
            font-size: 11px;
            color: #8A9099;
            margin-top: 1px;
            font-weight: 500;
        }
        .sms-close {
            width: 26px; height: 26px;
            border-radius: 50%;
            background: #EBEDF0;
            border: none;
            display: flex; align-items: center; justify-content: center;
            font-size: 12px;
            color: #6B7280;
            cursor: pointer;
            flex-shrink: 0;
        }
        .sms-close:hover { background: #D9DDE3; color: #374151; }

        .sms-body {
            font-size: 14px;
            line-height: 1.5;
            color: #374151;
            padding-bottom: 12px;
            border-bottom: 1px solid #E5E7EB;
        }
        .sms-code-highlight {
            display: inline-block;
            background: linear-gradient(135deg, var(--tb-green) 0%, var(--tb-green-dark) 100%);
            color: #fff;
            font-family: 'Consolas', monospace;
            font-weight: 800;
            padding: 3px 10px;
            border-radius: 6px;
            letter-spacing: 2px;
            font-size: 15px;
            margin: 0 2px;
        }

        .sms-actions {
            display: flex;
            gap: 8px;
            padding-top: 12px;
        }
        .sms-btn {
            flex: 1;
            padding: 9px 12px;
            border-radius: 10px;
            border: none;
            font-size: 13px;
            font-weight: 700;
            font-family: inherit;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            transition: all 0.15s;
        }
        .sms-btn-copy {
            background: #F0F2F5;
            color: #4B5563;
        }
        .sms-btn-copy:hover { background: #E5E7EB; }
        .sms-btn-copy.copied { background: #D4F4E0; color: #0F5132; border: 1px solid #B7E4C7; }
        .sms-btn-fill {
            background: linear-gradient(135deg, var(--tb-green) 0%, var(--tb-green-dark) 100%);
            color: #fff;
            box-shadow: 0 4px 12px rgba(14,124,58,0.3);
        }
        .sms-btn-fill:hover { transform: translateY(-1px); box-shadow: 0 6px 16px rgba(14,124,58,0.4); }

        .processing-box { text-align: center; padding: 46px 20px; }
        .processing-box .spinner { width: 68px; height: 68px; border: 4px solid #E3F6EA; border-top-color: var(--tb-green); border-radius: 50%; margin: 0 auto 22px; animation: spin 0.85s linear infinite; position: relative; }
        .processing-box .spinner::after { content: ""; position: absolute; inset: 8px; border: 3px solid transparent; border-top-color: rgba(14,124,58,0.4); border-radius: 50%; animation: spin 1.2s linear infinite reverse; }
        @keyframes spin { to { transform: rotate(360deg); } }
        .processing-box p { font-size: 14px; color: #6B7280; margin: 0; animation: processingText 1.8s ease-in-out infinite; }
        @keyframes processingText { 0%, 100% { opacity: 0.6; } 50% { opacity: 1; } }

        .success-hero { text-align: center; padding: 10px 0 22px; position: relative; }
        .success-hero .check { width: 96px; height: 96px; background: linear-gradient(135deg, #198754 0%, #0F5132 100%); color: #fff; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 50px; margin: 0 auto 18px; animation: successPop 0.6s cubic-bezier(0.34, 1.56, 0.64, 1); box-shadow: 0 14px 32px rgba(25,135,84,0.35); }
        @keyframes successPop {
            0%   { transform: scale(0) rotate(-180deg); opacity: 0; }
            60%  { transform: scale(1.15) rotate(10deg); opacity: 1; }
            100% { transform: scale(1) rotate(0); }
        }
        .success-hero h2 { color: #198754; font-size: 23px; font-weight: 800; margin-bottom: 6px; animation: rowIn 0.5s ease 0.3s both; }
        .success-hero p { color: #6B7280; font-size: 14px; margin: 0; animation: rowIn 0.5s ease 0.4s both; }

        .confetti { position: absolute; top: 0; left: 50%; width: 8px; height: 8px; background: var(--tb-gold); opacity: 0; pointer-events: none; }
        .success-hero .confetti:nth-child(1)  { animation: confetti1 1.6s ease-out; background: #0E7C3A; }
        .success-hero .confetti:nth-child(2)  { animation: confetti2 1.8s ease-out; background: #F5B700; }
        .success-hero .confetti:nth-child(3)  { animation: confetti3 1.5s ease-out; background: #198754; }
        .success-hero .confetti:nth-child(4)  { animation: confetti4 1.9s ease-out; background: #D4A017; }
        .success-hero .confetti:nth-child(5)  { animation: confetti5 1.7s ease-out; background: #0E7C3A; }
        .success-hero .confetti:nth-child(6)  { animation: confetti6 1.6s ease-out; background: #F5B700; }
        .success-hero .confetti:nth-child(7)  { animation: confetti7 1.8s ease-out; background: #198754; }
        .success-hero .confetti:nth-child(8)  { animation: confetti8 1.5s ease-out; background: #D4A017; }
        @keyframes confetti1 { 0% { top: 40%; left: 50%; opacity: 1; transform: rotate(0deg); } 100% { top: 120%; left: 10%; opacity: 0; transform: rotate(720deg); } }
        @keyframes confetti2 { 0% { top: 40%; left: 50%; opacity: 1; transform: rotate(0deg); } 100% { top: 120%; left: 90%; opacity: 0; transform: rotate(-720deg); } }
        @keyframes confetti3 { 0% { top: 40%; left: 50%; opacity: 1; transform: rotate(0deg); } 100% { top: 120%; left: 25%; opacity: 0; transform: rotate(540deg); } }
        @keyframes confetti4 { 0% { top: 40%; left: 50%; opacity: 1; transform: rotate(0deg); } 100% { top: 120%; left: 75%; opacity: 0; transform: rotate(-540deg); } }
        @keyframes confetti5 { 0% { top: 40%; left: 50%; opacity: 1; transform: rotate(0deg); } 100% { top: 120%; left: 5%;  opacity: 0; transform: rotate(880deg); } }
        @keyframes confetti6 { 0% { top: 40%; left: 50%; opacity: 1; transform: rotate(0deg); } 100% { top: 120%; left: 95%; opacity: 0; transform: rotate(-880deg); } }
        @keyframes confetti7 { 0% { top: 40%; left: 50%; opacity: 1; transform: rotate(0deg); } 100% { top: 120%; left: 35%; opacity: 0; transform: rotate(620deg); } }
        @keyframes confetti8 { 0% { top: 40%; left: 50%; opacity: 1; transform: rotate(0deg); } 100% { top: 120%; left: 65%; opacity: 0; transform: rotate(-620deg); } }

        .receipt { border: 1.5px dashed var(--tb-border); border-radius: 14px; padding: 22px; background: #FBFCFD; margin: 22px 0; animation: receiptSlide 0.6s cubic-bezier(0.22, 1, 0.36, 1) 0.5s both; }
        @keyframes receiptSlide { from { opacity: 0; transform: translateY(20px); } to { opacity: 1; transform: translateY(0); } }
        .receipt-title { font-size: 11px; text-transform: uppercase; color: #6B7280; letter-spacing: 0.6px; font-weight: 700; text-align: center; margin-bottom: 14px; padding-bottom: 12px; border-bottom: 1px dashed var(--tb-border); }
        .ref-box { background: linear-gradient(135deg, #E3F6EA 0%, #C8EBD6 100%); border-radius: 12px; padding: 16px; text-align: center; margin: 14px 0; animation: refGlow 2s ease-in-out infinite; }
        @keyframes refGlow {
            0%, 100% { box-shadow: 0 0 0 0 rgba(14,124,58,0.15); }
            50%      { box-shadow: 0 0 0 8px rgba(14,124,58,0.05); }
        }
        .ref-box .lbl { font-size: 11px; text-transform: uppercase; color: #0A5A2A; letter-spacing: 0.6px; font-weight: 700; }
        .ref-box .ref { font-family: 'Consolas', monospace; font-size: 21px; font-weight: 800; color: var(--tb-green); margin-top: 4px; letter-spacing: 1.5px; }
        .qr-box { text-align: center; margin-top: 14px; padding-top: 14px; border-top: 1px dashed var(--tb-border); }
        .qr-box img { border-radius: 8px; animation: rowIn 0.5s ease 0.7s both; }
        .qr-box p { font-size: 11px; color: #9CA3AF; margin: 8px 0 0; }

        .receipt-bank-line {
            background: #F0FBF4; border-left: 3px solid #198754;
            border-radius: 8px; padding: 10px 14px; margin: 10px 0;
            font-size: 12px;
        }
        .receipt-bank-line .rbl { text-transform: uppercase; color: #6B7280; font-weight: 700; letter-spacing: 0.4px; font-size: 10px; }
        .receipt-bank-line .rbv { color: #0F5132; font-weight: 700; font-family: 'Consolas', monospace; font-size: 14px; margin-top: 2px; }

        .tb-alert { background: #FFF0F1; border-left: 4px solid var(--tb-red); color: #842029; padding: 14px 18px; border-radius: 10px; font-size: 13px; margin-bottom: 16px; animation: alertShake 0.5s ease; display: flex; align-items: center; gap: 8px; }
        @keyframes alertShake {
            0%, 100% { transform: translateX(0); }
            20%, 60% { transform: translateX(-6px); }
            40%, 80% { transform: translateX(6px); }
        }

        @media print {
            .no-print { display: none !important; }
            body { background: #fff; }
            .tb-card { box-shadow: none; padding: 0; animation: none; }
            .tb-steps, .tb-topbar { display: none !important; }
            .receipt, .ref-box, .qr-box img { animation: none; }
            .sms-notification { display: none !important; }
        }
        @media (max-width: 480px) {
            .tb-container { padding: 16px 12px 30px; }
            .tb-card { padding: 22px 18px; border-radius: 14px; }
            .amount-hero .val { font-size: 28px; }
            .code-boxes.pin .code-box { width: 52px; height: 56px; font-size: 22px; }
            .code-boxes.otp .code-box { width: 42px; height: 52px; font-size: 20px; }
            .tb-step .label { font-size: 9px; }
            .sms-notification { top: 10px; right: 10px; max-width: calc(100vw - 20px); }
        }
    </style>
</head>
<body>

<!-- ================= SMS NOTIFICATION OVERLAY ================= -->
<?php if ($step === 3 && $current_otp): ?>
<div class="sms-notification" id="smsNotif" onclick="sipmsSmsFocus()">
    <div class="sms-header">
        <div class="sms-app-icon"><img src="assets/images/telebirr-logo.jpg" alt="TB"></div>
        <div class="sms-app-info">
            <div class="sms-app-name">TeleBirr</div>
            <div class="sms-app-time" id="smsTime">Just now</div>
        </div>
        <button class="sms-close" type="button" onclick="event.stopPropagation(); sipmsSmsDismiss();" aria-label="Dismiss">
            <i class="bi bi-x"></i>
        </button>
    </div>
    <div class="sms-body">
        Your TeleBirr verification code is
        <span class="sms-code-highlight" id="smsCodeText"><?php echo htmlspecialchars($current_otp); ?></span>
        — valid for 2 minutes. Do not share this code with anyone.
    </div>
    <div class="sms-actions">
        <button class="sms-btn sms-btn-copy" id="copyBtn" type="button" onclick="event.stopPropagation(); sipmsSmsCopy();">
            <i class="bi bi-clipboard"></i> Copy
        </button>
        <button class="sms-btn sms-btn-fill" type="button" onclick="event.stopPropagation(); sipmsSmsFill();">
            <i class="bi bi-lightning-charge-fill"></i> Auto-fill
        </button>
    </div>
</div>
<?php endif; ?>

<div class="tb-shell">

    <div class="tb-topbar">
        <div class="tb-topbar-inner">
            <div class="tb-logo"><img src="assets/images/telebirr-logo.jpg" alt="TeleBirr"></div>
            <div class="tb-brand">
                TeleBirr
                <small>Secure Payment Gateway</small>
            </div>
            <div class="tb-signal"><span></span><span></span><span></span><span></span></div>
            <div class="tb-live-clock" id="liveClock"><?php echo date('H:i:s'); ?></div>
        </div>
    </div>

    <div class="tb-container">

        <?php if ($step < 4): ?>
        <div class="tb-steps no-print">
            <?php
                $step_labels = ['Confirm', 'PIN', 'OTP'];
                foreach ($step_labels as $i => $lbl):
                    $n = $i + 1;
                    $cls = 'tb-step';
                    if ($step > $n) $cls .= ' done';
                    elseif ($step === $n) $cls .= ' active';
            ?>
                <div class="<?php echo $cls; ?>">
                    <div class="circle"><?php if ($step > $n): ?><i class="bi bi-check"></i><?php else: echo $n; ?><?php endif; ?></div>
                    <div class="label"><?php echo $lbl; ?></div>
                </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="tb-alert"><i class="bi bi-exclamation-triangle-fill"></i> <?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <!-- ================= STEP 1 ================= -->
        <?php if ($step === 1): ?>
        <div class="tb-card">
            <h2>Confirm Payment</h2>
            <p class="sub">Review the payment details before proceeding</p>

            <div class="amount-hero">
                <div class="lbl">Amount to student</div>
                <div class="val" id="amountCounter" data-target="<?php echo $amount; ?>">0.00 <small>ETB</small></div>
            </div>

            <div class="info-row"><div class="k">Recipient</div><div class="v"><?php echo htmlspecialchars($req['student_name']); ?></div></div>
            <div class="info-row"><div class="k">Student ID</div><div class="v"><?php echo htmlspecialchars($req['institution_id']); ?></div></div>
            <div class="info-row"><div class="k">TeleBirr Number</div><div class="v"><?php if (!empty($req['phone'])): ?><i class="bi bi-phone"></i> <?php echo htmlspecialchars($req['phone']); ?><?php else: ?><span style="color:#dc3545;">Not on file</span><?php endif; ?></div></div>
            <div class="info-row"><div class="k">Batch</div><div class="v"><?php echo htmlspecialchars($req['batch_name']); ?></div></div>

            <?php if (!empty($req['phone'])): ?>
                <div class="bank-destination">
                    <div class="bico"><i class="bi bi-phone-fill"></i></div>
                    <div>
                        <div class="blabel">TeleBirr Destination</div>
                        <div class="bname"><?php echo htmlspecialchars($req['phone']); ?></div>
                        <div class="bnum" style="font-size:12px;letter-spacing:0;font-family:'Segoe UI',sans-serif;">
                            <?php if (!empty($req['bank_name'])): ?>
                                Bank ref: <?php echo htmlspecialchars($req['bank_name']); ?> · <?php echo htmlspecialchars($req['bank_account_number']); ?>
                            <?php else: ?>
                                No bank account on file (optional)
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php else: ?>
                <div class="bank-destination no-bank">
                    <div class="bico"><i class="bi bi-exclamation-triangle-fill"></i></div>
                    <div>
                        <div class="blabel">TeleBirr Destination</div>
                        <div class="bname">No phone number on file</div>
                        <div class="bnum">Real payout would fail</div>
                    </div>
                </div>
            <?php endif; ?>

            <div class="fee-row">
                <div class="fee-line"><span>Amount to student</span><span><?php echo number_format($amount, 2); ?> ETB</span></div>
                <div class="fee-line"><span>TeleBirr service fee</span><span><?php echo number_format($SERVICE_FEE, 2); ?> ETB</span></div>
                <div class="fee-line total"><span>Total charged</span><span><?php echo number_format($total_charge, 2); ?> ETB</span></div>
            </div>

            <?php if ($MIN_AMOUNT > 1): ?>
            <div class="demo-hint">
                <strong><i class="bi bi-info-circle"></i> Minimum:</strong>
                Payment amount must be at least <?php echo number_format($MIN_AMOUNT, 2); ?> ETB.
            </div>
            <?php endif; ?>

            <div style="margin-top:24px;display:flex;gap:10px;flex-wrap:wrap;">
                <a href="finance_review.php?id=<?php echo (int)$batch_id; ?>&token=<?php echo urlencode($csrf); ?>" class="btn-tb-outline" style="flex:1;min-width:120px;"><i class="bi bi-arrow-left"></i> Cancel</a>
                <form method="POST" action="telebirr_pay.php" style="flex:2;min-width:180px;">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="batch_id" value="<?php echo (int)$batch_id; ?>">
                    <input type="hidden" name="request_id" value="<?php echo (int)$request_id; ?>">
                    <input type="hidden" name="amount" value="<?php echo $amount; ?>">
                    <input type="hidden" name="step" value="1">
                    <button type="submit" class="btn-tb-primary"><i class="bi bi-shield-lock"></i> Confirm &amp; Continue</button>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <!-- ================= STEP 2 ================= -->
        <?php if ($step === 2): ?>
        <div class="tb-card">
            <div class="phone-banner">
                <div class="icon"><i class="bi bi-shield-lock-fill"></i></div>
                <h3>Secure PIN Verification</h3>
                <p>The customer enters their 4-digit TeleBirr PIN on their phone.<br>Enter any 4 digits to proceed.</p>
            </div>

            <form method="POST" action="telebirr_pay.php" id="pinForm">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="batch_id" value="<?php echo (int)$batch_id; ?>">
                <input type="hidden" name="request_id" value="<?php echo (int)$request_id; ?>">
                <input type="hidden" name="amount" value="<?php echo $amount; ?>">
                <input type="hidden" name="step" value="2">

                <input type="password" name="pin" id="pin" class="hidden-code-input" inputmode="numeric" maxlength="4" autocomplete="off" required>

                <div class="code-boxes pin" id="pinBoxes" onclick="document.getElementById('pin').focus();">
                    <div class="code-box" data-index="0"></div>
                    <div class="code-box" data-index="1"></div>
                    <div class="code-box" data-index="2"></div>
                    <div class="code-box" data-index="3"></div>
                </div>

                <div class="demo-hint">
                    <strong><i class="bi bi-info-circle"></i> Demo Mode:</strong>
                    The customer's PIN is never known to the merchant or system. For this simulation, enter any 4 digits.
                </div>

                <div style="margin-top:24px;display:flex;gap:10px;flex-wrap:wrap;">
                    <a href="telebirr_pay.php?batch_id=<?php echo (int)$batch_id; ?>&request_id=<?php echo (int)$request_id; ?>&amount=<?php echo $amount; ?>&token=<?php echo urlencode($csrf); ?>" class="btn-tb-outline" style="flex:1;min-width:120px;"><i class="bi bi-arrow-left"></i> Back</a>
                    <button type="submit" class="btn-tb-primary" id="pinSubmit" style="flex:2;min-width:180px;" disabled><i class="bi bi-lock-fill"></i> Confirm Payment</button>
                </div>
            </form>
        </div>
        <?php endif; ?>

        <!-- ================= STEP 3 ================= -->
        <?php if ($step === 3): ?>
        <div class="tb-card">
            <div id="processingView" class="processing-box">
                <div class="spinner"></div>
                <p>Contacting TeleBirr network...</p>
            </div>

            <div id="otpView" style="display:none;">
                <div class="phone-banner">
                    <div class="icon"><i class="bi bi-chat-dots-fill"></i></div>
                    <h3>Verify Your Number</h3>
                    <p>A 6-digit verification code has been sent via SMS to<br><span class="num"><?php echo htmlspecialchars($req['phone'] ?: '+251-XXX-XXXXXX'); ?></span></p>
                </div>

                <form method="POST" action="telebirr_pay.php" id="otpForm">
                    <?php echo csrf_field(); ?>
                    <input type="hidden" name="batch_id" value="<?php echo (int)$batch_id; ?>">
                    <input type="hidden" name="request_id" value="<?php echo (int)$request_id; ?>">
                    <input type="hidden" name="amount" value="<?php echo $amount; ?>">
                    <input type="hidden" name="step" value="3">

                    <input type="text" name="otp" id="otp" class="hidden-code-input" inputmode="numeric" maxlength="6" autocomplete="off" required>

                    <div class="code-boxes otp" id="otpBoxes" onclick="document.getElementById('otp').focus();">
                        <div class="code-box" data-index="0"></div>
                        <div class="code-box" data-index="1"></div>
                        <div class="code-box" data-index="2"></div>
                        <div class="code-box" data-index="3"></div>
                        <div class="code-box" data-index="4"></div>
                        <div class="code-box" data-index="5"></div>
                    </div>

                    <div class="otp-timer-bar" id="otpTimerBar" data-seconds="<?php echo (int)$seconds_left; ?>" data-attempts="<?php echo (int)$current_attempts; ?>">
                        <div class="timer-icon"><i class="bi bi-clock-history"></i></div>
                        <div>Code expires in <span class="timer-digits" id="otpTimerDigits">--:--</span></div>
                        <div class="attempts-note" id="otpAttemptsNote">Attempt <?php echo min(3, $current_attempts + 1); ?> of 3</div>
                    </div>

                    <div style="margin-top:24px;display:flex;gap:10px;flex-wrap:wrap;">
                        <a href="telebirr_pay.php?batch_id=<?php echo (int)$batch_id; ?>&request_id=<?php echo (int)$request_id; ?>&amount=<?php echo $amount; ?>&token=<?php echo urlencode($csrf); ?>" class="btn-tb-outline" style="flex:1;min-width:120px;"><i class="bi bi-arrow-left"></i> Back</a>
                        <button type="submit" class="btn-tb-primary" id="otpSubmit" style="flex:2;min-width:180px;" disabled><i class="bi bi-check-circle-fill"></i> Verify &amp; Pay</button>
                    </div>
                </form>
            </div>
        </div>
        <?php endif; ?>

        <!-- ================= STEP 4 ================= -->
        <?php if ($step === 4 && $success_data): ?>
        <div class="tb-card">
            <div class="success-hero">
                <span class="confetti"></span>
                <span class="confetti"></span>
                <span class="confetti"></span>
                <span class="confetti"></span>
                <span class="confetti"></span>
                <span class="confetti"></span>
                <span class="confetti"></span>
                <span class="confetti"></span>

                <div class="check"><i class="bi bi-check-lg"></i></div>
                <h2>Payment Successful</h2>
                <p>The payment has been processed via TeleBirr</p>
            </div>

            <div class="ref-box">
                <div class="lbl">TeleBirr Reference</div>
                <div class="ref"><?php echo htmlspecialchars($success_data['reference']); ?></div>
            </div>

            <div class="receipt">
                <div class="receipt-title">Transaction Receipt</div>
                <div class="info-row"><div class="k">Recipient</div><div class="v"><?php echo htmlspecialchars($success_data['student_name']); ?></div></div>
                <div class="info-row"><div class="k">Student ID</div><div class="v"><?php echo htmlspecialchars($success_data['institution_id']); ?></div></div>
                <div class="info-row"><div class="k">TeleBirr Number</div><div class="v"><?php echo htmlspecialchars($success_data['phone']); ?></div></div>
                <div class="info-row"><div class="k">Batch</div><div class="v"><?php echo htmlspecialchars($success_data['batch_name']); ?></div></div>

                <div class="receipt-bank-line">
                    <div class="rbl">Payout destination</div>
                    <div class="rbv"><?php echo htmlspecialchars($success_data['bank_name']); ?></div>
                    <div class="rbv"><?php echo htmlspecialchars($success_data['bank_account']); ?></div>
                </div>

                <div class="info-row"><div class="k">Amount to Student</div><div class="v" style="color:var(--tb-green);"><?php echo number_format($success_data['amount'], 2); ?> ETB</div></div>
                <div class="info-row"><div class="k">Service Fee</div><div class="v"><?php echo number_format($success_data['service_fee'], 2); ?> ETB</div></div>
                <div class="info-row"><div class="k">Total Charged</div><div class="v" style="color:var(--tb-green);font-size:16px;"><?php echo number_format($success_data['total_charge'], 2); ?> ETB</div></div>
                <div class="info-row"><div class="k">Date</div><div class="v"><?php echo htmlspecialchars($success_data['date']); ?></div></div>
                <div class="info-row"><div class="k">Status</div><div class="v" style="color:#198754;"><i class="bi bi-check-circle-fill"></i> Completed</div></div>

                <div class="qr-box">
                    <img src="https://api.qrserver.com/v1/create-qr-code/?size=120x120&data=<?php echo urlencode($success_data['reference']); ?>" alt="QR Code" width="120" height="120" onerror="this.style.display='none'">
                    <p>Scan to verify transaction</p>
                </div>
            </div>

            <!-- UPDATED BUTTONS HERE -->
            <div style="display:flex;gap:10px;flex-wrap:wrap;" class="no-print">
                <a href="download_receipt.php?ref=<?php echo urlencode($success_data['reference']); ?>" class="btn-tb-primary" style="flex:1;min-width:160px;text-decoration:none;background:#dc3545;">
                    <i class="bi bi-file-earmark-pdf"></i> Download PDF
                </a>
                <button onclick="window.print();" class="btn-tb-outline" style="flex:1;min-width:140px;"><i class="bi bi-printer"></i> Print</button>
                <a href="finance_review.php?id=<?php echo (int)$batch_id; ?>&token=<?php echo urlencode($csrf); ?>" class="btn-tb-outline" style="flex:1;min-width:140px;"><i class="bi bi-arrow-right"></i> Return</a>
            </div>
        </div>
        <?php endif; ?>

    </div>

</div>

<script>
/* ================= LIVE CLOCK ================= */
(function() {
    const el = document.getElementById('liveClock');
    if (!el) return;
    function tick() {
        const d = new Date();
        el.textContent = String(d.getHours()).padStart(2,'0') + ':' +
                         String(d.getMinutes()).padStart(2,'0') + ':' +
                         String(d.getSeconds()).padStart(2,'0');
    }
    tick();
    setInterval(tick, 1000);
})();

/* ================= AMOUNT COUNTER ================= */
(function() {
    const el = document.getElementById('amountCounter');
    if (!el) return;
    const target = parseFloat(el.dataset.target) || 0;
    const duration = 900;
    const start = performance.now();
    function fmt(n) { return n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); }
    function step(now) {
        const t = Math.min((now - start) / duration, 1);
        const eased = 1 - Math.pow(1 - t, 3);
        el.innerHTML = fmt(target * eased) + ' <small>ETB</small>';
        if (t < 1) requestAnimationFrame(step);
    }
    requestAnimationFrame(step);
})();

/* ================= CODE BOXES ================= */
function setupCodeBoxes(hiddenId, boxesId, submitId, length) {
    const hidden = document.getElementById(hiddenId);
    const wrap = document.getElementById(boxesId);
    const submit = document.getElementById(submitId);
    if (!hidden || !wrap || !submit) return;
    const boxes = wrap.querySelectorAll('.code-box');
    function refresh() {
        const val = hidden.value;
        boxes.forEach((b, i) => {
            const ch = val[i] || '';
            b.textContent = ch;
            b.classList.toggle('filled', ch !== '');
            b.classList.toggle('active', i === val.length && val.length < length);
        });
        submit.disabled = val.length !== length;
    }
    hidden.addEventListener('input', () => {
        hidden.value = hidden.value.replace(/\D/g, '').slice(0, length);
        refresh();
    });
    wrap.addEventListener('click', () => hidden.focus());
    refresh();
    setTimeout(() => hidden.focus(), 300);
    window['sipmsRefresh_' + hiddenId] = refresh;
}

setupCodeBoxes('pin', 'pinBoxes', 'pinSubmit', 4);

/* ================= STEP 3 — PROCESSING → OTP ================= */
(function() {
    const otpView = document.getElementById('otpView');
    if (!otpView) return;
    setTimeout(() => {
        const proc = document.getElementById('processingView');
        if (proc) proc.style.display = 'none';
        otpView.style.display = 'block';
        setupCodeBoxes('otp', 'otpBoxes', 'otpSubmit', 6);
        setTimeout(sipmsSmsShow, 400);
    }, 2000);
})();

/* ================= SMS NOTIFICATION ================= */
function sipmsSmsShow() {
    const el = document.getElementById('smsNotif');
    if (!el) return;
    const t = document.getElementById('smsTime');
    if (t) {
        const d = new Date();
        t.textContent = String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0');
    }
    requestAnimationFrame(() => el.classList.add('show'));
}

function sipmsSmsHide() {
    const el = document.getElementById('smsNotif');
    if (!el) return;
    el.classList.remove('show');
    el.classList.add('hide');
    setTimeout(() => {
        if (el.parentNode) el.style.display = 'none';
    }, 600);
}

function sipmsSmsDismiss() { sipmsSmsHide(); }

function sipmsSmsFocus() {
    const otp = document.getElementById('otp');
    if (otp) otp.focus();
}

/* UPDATED COPY FUNCTION */
function sipmsSmsCopy() {
    const text = document.getElementById('smsCodeText');
    const btn = document.getElementById('copyBtn');
    if (!text || !btn) return;
    
    const code = text.textContent.trim();
    
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(code).then(() => {
            const originalHTML = btn.innerHTML;
            btn.innerHTML = '<i class="bi bi-check2-all"></i> Copied!';
            btn.classList.add('copied');
            
            setTimeout(() => {
                btn.innerHTML = originalHTML;
                btn.classList.remove('copied');
            }, 1500);
        }).catch(() => {});
    } else {
        const ta = document.createElement('textarea');
        ta.value = code; document.body.appendChild(ta);
        ta.select(); document.execCommand('copy');
        document.body.removeChild(ta);
        
        const originalHTML = btn.innerHTML;
        btn.innerHTML = '<i class="bi bi-check2-all"></i> Copied!';
        btn.classList.add('copied');
        
        setTimeout(() => {
            btn.innerHTML = originalHTML;
            btn.classList.remove('copied');
        }, 1500);
    }
}

function sipmsSmsFill() {
    const text = document.getElementById('smsCodeText');
    const otp  = document.getElementById('otp');
    if (!text || !otp) return;
    const code = text.textContent.trim();
    otp.value = code;
    otp.dispatchEvent(new Event('input'));
    if (typeof window.sipmsRefresh_otp === 'function') {
        window.sipmsRefresh_otp();
    }
    otp.focus();
    sipmsSmsHide();
}

/* ================= OTP COUNTDOWN TIMER ================= */
(function() {
    const bar = document.getElementById('otpTimerBar');
    const digits = document.getElementById('otpTimerDigits');
    const attemptsNote = document.getElementById('otpAttemptsNote');
    if (!bar || !digits) return;

    let secondsLeft = parseInt(bar.dataset.seconds || '0', 10);
    const attempts = parseInt(bar.dataset.attempts || '0', 10);
    if (attemptsNote) attemptsNote.textContent = 'Attempt ' + Math.min(3, attempts + 1) + ' of 3';

    function fmt(s) {
        const m = Math.floor(s / 60);
        const r = s % 60;
        return String(m).padStart(2, '0') + ':' + String(r).padStart(2, '0');
    }

    function update() {
        digits.textContent = fmt(secondsLeft);

        // Color transitions
        bar.classList.remove('warning', 'expired');
        if (secondsLeft <= 0) {
            bar.classList.add('expired');
            digits.textContent = '00:00';
            const submit = document.getElementById('otpSubmit');
            if (submit) submit.disabled = true;
            if (attemptsNote) attemptsNote.textContent = 'EXPIRED';
        } else if (secondsLeft <= 30) {
            bar.classList.add('warning');
        }

        if (secondsLeft > 0) {
            secondsLeft--;
            setTimeout(update, 1000);
        }
    }
    update();
})();
</script>

</body>
</html>