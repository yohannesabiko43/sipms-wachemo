<?php
session_start();
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'cs_dept') {
    header('Location: login.php');
    exit;
}
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/helpers.php';

$return_id = (int)($_GET['id'] ?? 0);
if ($return_id <= 0) die("Invalid ID.");

try {
    $stmt = $pdo->prepare("
        SELECT u.full_name, u.institution_id, 
               ir.confidential_grade_path, ir.grade_file_hash, ir.org_name, 
               cl.letter_id, cl.file_path AS letter_file_path
        FROM internship_returns ir 
        JOIN users u ON u.user_id = ir.student_id 
        LEFT JOIN completion_letters cl ON cl.student_id = u.user_id
        WHERE ir.return_id = ?
    ");
    $stmt->execute([$return_id]);
    $student = $stmt->fetch();
    if (!$student) die("Student not found in database.");
} catch (PDOException $e) {
    die("<h2 style='color:red;'>Database Error:</h2><p>" . $e->getMessage() . "</p>");
}

$is_locked = !empty($student['confidential_grade_path']);

$message = '';
$message_type = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$is_locked) {
    if (!csrf_verify($_POST['csrf_token'] ?? '')) {
        $message = 'Security check failed.';
        $message_type = 'error';
    } elseif (!isset($_POST['legal_declaration'])) {
        $message = 'You must check the legal declaration box to proceed.';
        $message_type = 'error';
    } elseif (!isset($_POST['linked_letter_id']) || empty($_POST['linked_letter_id'])) {
        $message = 'You must drag and drop the student\'s letter into the box.';
        $message_type = 'error';
    } else {
        // Process the linked letter
        $linked_letter_id = (int)$_POST['linked_letter_id'];
        
        try {
            // 1. Fetch the letter path
            $l_stmt = $pdo->prepare("SELECT file_path FROM completion_letters WHERE letter_id = ? AND student_id = (SELECT student_id FROM internship_returns WHERE return_id = ?)");
            $l_stmt->execute([$linked_letter_id, $return_id]);
            $letter_file = $l_stmt->fetch();

            if ($letter_file) {
                $db_path = $letter_file['file_path'];
                $abs_path = __DIR__ . '/' . $db_path;

                if (file_exists($abs_path)) {
                    // 2. Generate Digital Fingerprint of the letter file
                    $file_hash = hash_file('sha256', $abs_path);
                    
                    // 3. Save it as the confidential grade path
                    $upd = $pdo->prepare("UPDATE internship_returns SET confidential_grade_path = ?, grade_file_hash = ? WHERE return_id = ?");
                    $upd->execute([$db_path, $file_hash, $return_id]);
                    
                    // 4. Log the action
                    $log = $pdo->prepare("INSERT INTO audit_logs (user_id, action, target_type, ip_address) VALUES (?, 'CS_LINK_LETTER_AS_GRADE_LOCKED', 'internship_return', ?)");
                    $log->execute([$_SESSION['user_id'], $_SERVER['REMOTE_ADDR'] ?? null]);
                    
                    flash_set('success', 'Grade Linked & Locked', 'The student\'s completion letter has been successfully linked, hashed, and permanently sealed as the grade document.');
                    header("Location: cs_dept.php");
                    exit;
                } else {
                    $message = 'The student\'s letter file is missing from the server.';
                    $message_type = 'error';
                }
            } else {
                $message = 'Could not find the letter in the database.';
                $message_type = 'error';
            }
        } catch (PDOException $e) {
            $message = 'Database Error: ' . $e->getMessage();
            $message_type = 'error';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Upload 40% Grade — SIPMS</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <style>
        body { background: #F7F8FA; font-family: 'Segoe UI', sans-serif; display: flex; align-items: center; justify-content: center; min-height: 100vh; padding: 20px; }
        .card { max-width: 600px; width: 100%; padding: 40px; border-radius: 16px; border-top: 5px solid #1B3A5C; box-shadow: 0 10px 40px rgba(0,0,0,0.1); }
        
        .student-context { background: #F0F6FF; border: 1px solid #BAD7F7; border-radius: 10px; padding: 20px; margin-bottom: 24px; }
        .student-context h6 { color: #1B3A5C; font-weight: 800; margin-bottom: 12px; font-size: 16px; }
        .context-row { display: flex; justify-content: space-between; margin-bottom: 6px; font-size: 14px; }
        .context-row span:first-child { color: #6B7280; font-weight: 600; }
        .context-row span:last-child { color: #1B3A5C; font-weight: 700; text-align: right; }
        
        /* DRAGGABLE LETTER BUTTON */
        .draggable-letter {
            cursor: grab;
            transition: all 0.2s;
        }
        .draggable-letter:active {
            cursor: grabbing;
            opacity: 0.7;
        }

        /* DRAG AND DROP ZONE */
        .drop-zone { 
            border: 3px dashed #CBD5E1; 
            border-radius: 12px; 
            padding: 40px 20px; 
            text-align: center; 
            background: #F8FAFC; 
            transition: all 0.3s ease; 
            cursor: default;
        }
        .drop-zone.dragover { 
            border-color: #3B82F6; 
            background: #EFF6FF; 
            transform: scale(1.02);
        }
        .drop-zone.success {
            border-color: #10B981;
            background: #ECFDF5;
        }
        .drop-zone i { font-size: 50px; color: #9CA3AF; transition: color 0.2s; }
        .drop-zone.dragover i { color: #3B82F6; }
        .drop-zone.success i { color: #10B981; }
        .drop-zone h6 { margin-top: 15px; font-weight: 700; color: #4B5563; font-size: 18px;}
        .drop-zone.success h6 { color: #10B981; }
        .drop-zone p { color: #9CA3AF; font-size: 14px; margin-bottom: 0; }

        .btn-submit { background: #1B3A5C; color: #fff; width: 100%; padding: 14px; border-radius: 10px; font-weight: 700; border: none; margin-top: 20px; transition: 0.2s; font-size: 16px;}
        .btn-submit:disabled { background: #9CA3AF; cursor: not-allowed; }
        .legal-box { background: #FFF8E1; border-left: 4px solid #D4A017; padding: 16px; border-radius: 8px; margin-bottom: 20px; margin-top: 20px; }
        .legal-box input { width: 20px; height: 20px; margin-right: 10px; cursor: pointer; vertical-align: middle; }
        .legal-box label { font-size: 13.5px; font-weight: 600; color: #7A5A00; cursor: pointer; vertical-align: middle; }
        .lock-screen { text-align: center; padding: 20px; }
        .lock-icon { font-size: 60px; color: #198754; margin-bottom: 20px; }
    </style>
</head>
<body>
<div class="card">
    
    <?php if ($is_locked): ?>
        
        <div class="lock-screen">
            <i class="bi bi-shield-lock-fill lock-icon"></i>
            <h3 style="color: #1B3A5C; font-weight: 800;">Grade Permanently Locked</h3>
            <p class="text-muted mt-3" style="font-size: 14px;">The 40% confidential grade (or linked letter) for this student has already been sealed. It cannot be edited or replaced.</p>
            <div class="alert alert-success mt-4" style="font-size: 13px; text-align: left;">
                <strong>Student:</strong> <?php echo htmlspecialchars($student['full_name']); ?><br>
                <strong>ID:</strong> <?php echo htmlspecialchars($student['institution_id']); ?>
            </div>
            <a href="cs_dept.php" class="btn btn-outline-secondary w-100 mt-3 py-2" style="font-weight: 600;">Back to Dashboard</a>
        </div>

    <?php else: ?>
        
        <h4 class="text-center mb-4" style="color: #1B3A5C; font-weight: 800;">Assign 40% Grade Document</h4>
        
        <div class="student-context">
            <h6><i class="bi bi-person-badge"></i> Verify Student Identity</h6>
            <div class="context-row"><span>Student Name:</span> <span><?php echo htmlspecialchars($student['full_name']); ?></span></div>
            <div class="context-row"><span>Institution ID:</span> <span><?php echo htmlspecialchars($student['institution_id']); ?></span></div>
            <div class="context-row"><span>Organization:</span> <span><?php echo htmlspecialchars($student['org_name'] ?? '—'); ?></span></div>
            
            <?php if ($student['letter_id']): ?>
                <hr style="margin: 12px 0; border-color: #BAD7F7;">
                <!-- THIS IS THE DRAGGABLE BUTTON -->
                <div class="draggable-letter btn btn-primary w-100 py-3" 
                     id="draggableLetter" 
                     draggable="true" 
                     ondragstart="dragStart(event)"
                     style="background: #1B3A5C; border: none; font-weight: 700; display: flex; align-items: center; justify-content: center; gap: 8px;">
                    <i class="bi bi-file-earmark-pdf-fill"></i> 
                    Drag This Letter Down Below
                    <a href="download_letter.php?id=<?php echo (int)$student['letter_id']; ?>" target="_blank" onclick="event.stopPropagation();" style="color: #fff; margin-left: 10px; text-decoration: underline; font-size: 12px; opacity: 0.8; font-weight: normal;">(Click to View)</a>
                </div>
            <?php else: ?>
                <div class="alert alert-danger mt-3 mb-0" style="font-size: 13px;">
                    Student has not uploaded a completion letter yet. Cannot proceed.
                </div>
            <?php endif; ?>
        </div>
        
        <?php if ($message): ?>
            <div class="alert alert-danger" style="font-size: 14px;"><?php echo $message; ?></div>
        <?php endif; ?>
        
        <form method="POST" id="gradeForm">
            <?php echo csrf_field(); ?>
            
            <!-- Hidden input to store the dropped Letter ID -->
            <input type="hidden" name="linked_letter_id" id="linked_letter_id" value="">

            <!-- DRAG AND DROP ZONE -->
            <div class="drop-zone" id="dropZone">
                <i class="bi bi-cloud-arrow-down-fill" id="dropIcon"></i>
                <h6 id="dropTitle">Drop The Letter Here</h6>
                <p id="dropSub">Drag the blue button above and drop it here</p>
            </div>

            <div class="legal-box">
                <input type="checkbox" name="legal_declaration" id="legalCheck" required onchange="checkForm()">
                <label for="legalCheck">
                    I declare under penalty of university policy that I have verified the physical paper and I am locking this student's letter as the official grade document.
                </label>
            </div>

            <button type="submit" class="btn-submit" id="submitBtn" disabled>
                <i class="bi bi-lock-fill"></i> Permanently Seal Grade
            </button>
            <a href="cs_dept.php" class="btn btn-link w-100 mt-2 text-muted">Cancel</a>
        </form>

    <?php endif; ?>
</div>

<script>
    const dropZone = document.getElementById('dropZone');
    const legalCheck = document.getElementById('legalCheck');
    const submitBtn = document.getElementById('submitBtn');
    const hiddenLetterInput = document.getElementById('linked_letter_id');
    
    const dropIcon = document.getElementById('dropIcon');
    const dropTitle = document.getElementById('dropTitle');
    const dropSub = document.getElementById('dropSub');

    function dragStart(ev) {
        // Mark the dragged item so we know it's the letter
        ev.dataTransfer.setData("text/plain", "draggableLetter");
        ev.dataTransfer.effectAllowed = "copy";
    }

    // Highlight drop zone
    dropZone.addEventListener('dragover', function(e) {
        e.preventDefault();
        dropZone.classList.add('dragover');
    });

    dropZone.addEventListener('dragleave', function(e) {
        e.preventDefault();
        dropZone.classList.remove('dragover');
    });

    // Handle the drop
    dropZone.addEventListener('drop', function(e) {
        e.preventDefault();
        dropZone.classList.remove('dragover');

        const draggedItem = e.dataTransfer.getData("text/plain");
        
        if (draggedItem === "draggableLetter") {
            // It's the correct item! Store the letter ID
            hiddenLetterInput.value = "<?php echo (int)($student['letter_id'] ?? 0); ?>";
            
            // Change visuals to success
            dropZone.classList.add('success');
            dropIcon.className = "bi bi-file-earmark-check-fill";
            dropTitle.textContent = "Letter Linked Successfully!";
            dropSub.textContent = "You may now check the legal box below.";
            
            // Disable the draggable button so they can't do it twice
            document.getElementById('draggableLetter').setAttribute('draggable', 'false');
            document.getElementById('draggableLetter').style.opacity = '0.5';
            document.getElementById('draggableLetter').style.cursor = 'default';
            
            // Check if button can be enabled
            checkForm();
        }
    });

    function checkForm() {
        if (hiddenLetterInput.value !== "" && legalCheck.checked) {
            submitBtn.disabled = false;
        } else {
            submitBtn.disabled = true;
        }
    }
</script>
</body>
</html>