<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    die('Unauthorized. Please log in.');
}

require_once __DIR__ . '/config/db.php';

// ============ CHECK FPDF LIBRARY ============
if (!file_exists(__DIR__ . '/lib/fpdf/fpdf.php')) {
    http_response_code(500);
    die('PDF library not installed. Please download FPDF and place it in lib/fpdf/.');
}
require_once __DIR__ . '/lib/fpdf/fpdf.php';

// ============ USER CONTEXT ============
$user_id = (int)$_SESSION['user_id'];
$role    = $_SESSION['role'] ?? '';
$is_staff_viewer = in_array($role, ['finance', 'admin'], true);

// ============ DETERMINE MODE ============
$mode      = '';
$txn       = null;
$batch_id  = 0;
$batch_rows = [];
$batch_meta = null;

if (isset($_GET['batch'])) {
    $batch_id = (int)$_GET['batch'];
    if ($batch_id <= 0) die('Invalid batch ID.');
    if (!$is_staff_viewer) {
        http_response_code(403);
        die('Only Finance or Admin can download batch receipts.');
    }

    $stmt = $pdo->prepare("SELECT batch_name, semester, year FROM payment_batches WHERE batch_id = ? LIMIT 1");
    $stmt->execute([$batch_id]);
    $batch_meta = $stmt->fetch();
    if (!$batch_meta) die('Batch not found.');

    $stmt = $pdo->prepare("
        SELECT t.transaction_id, t.reference, t.amount, t.status, t.processed_at,
               u.full_name AS student_name, u.institution_id, u.phone,
               u.bank_name, u.bank_account_number,
               fin.full_name AS processed_by_name
        FROM telebirr_transactions t
        INNER JOIN users u ON u.user_id = t.student_id
        INNER JOIN payment_requests pr ON pr.request_id = t.request_id
        LEFT JOIN users fin ON fin.user_id = t.processed_by
        WHERE pr.batch_id = ?
        ORDER BY u.full_name ASC
    ");
    $stmt->execute([$batch_id]);
    $batch_rows = $stmt->fetchAll();
       if (empty($batch_rows)) {
        flash_set('error', 'Cannot Download', 'There are no completed transactions in this batch.');
        header('Location: finance.php');
        exit;
    }

    $mode = 'batch';

} elseif (isset($_GET['ref']) || isset($_GET['txn'])) {
    $ref    = trim($_GET['ref'] ?? '');
    $txn_id = (int)($_GET['txn'] ?? 0);
    if ($ref === '' && $txn_id <= 0) die('No receipt specified.');

    $stmt = $pdo->prepare("
        SELECT t.transaction_id, t.student_id, t.reference, t.amount, t.status, t.processed_at,
               u.full_name AS student_name, u.institution_id, u.phone,
               u.bank_name, u.bank_account_number,
               pb.batch_name, pb.semester, pb.year,
               fin.full_name AS processed_by_name
        FROM telebirr_transactions t
        INNER JOIN users u ON u.user_id = t.student_id
        LEFT JOIN payment_requests pr ON pr.request_id = t.request_id
        LEFT JOIN payment_batches pb ON pb.batch_id = pr.batch_id
        LEFT JOIN users fin ON fin.user_id = t.processed_by
        WHERE t.reference = ? OR t.transaction_id = ?
        LIMIT 1
    ");
    $stmt->execute([$ref, $txn_id]);
    $txn = $stmt->fetch();
    if (!$txn) die('Receipt not found.');

    $allowed = false;
    if ($role === 'student' && (int)$txn['student_id'] === $user_id) $allowed = true;
    if ($is_staff_viewer) $allowed = true;
    if (!$allowed) {
        http_response_code(403);
        die('Access denied.');
    }

    $mode = 'single';
} else {
    die('No receipt specified.');
}

// ============ PREMIUM PDF CLASS ============
class SIPMS_PDF extends FPDF
{
    public $c_navy  = [27, 58, 92];
    public $c_gold  = [212, 160, 23];
    public $c_green = [14, 124, 58];
    public $c_dark  = [31, 41, 55];
    public $c_muted = [107, 114, 128];
    public $c_line  = [229, 231, 235];

    function drawHeader($title = 'Official Payment Receipt')
    {
        // Navy top bar
        $this->SetFillColor(...$this->c_navy);
        $this->Rect(0, 0, 210, 32, 'F');

        // Gold accent line
        $this->SetFillColor(...$this->c_gold);
        $this->Rect(0, 32, 210, 2, 'F');

        // Logo
        $logo = __DIR__ . '/assets/images/wcu-logo.png';
        if (file_exists($logo)) {
            try { $this->Image($logo, 12, 6, 20, 20, 'PNG'); } catch (Throwable $e) {}
        }

        // Header text
        $this->SetTextColor(255, 255, 255);
        $this->SetFont('Helvetica', 'B', 16);
        $this->SetXY(38, 7);
        $this->Cell(0, 7, 'Wachemo University', 0, 1, 'L');

        $this->SetFont('Helvetica', '', 9);
        $this->SetX(38);
        $this->Cell(0, 5, 'Student Internship Payment Management System', 0, 1, 'L');

        $this->SetFont('Helvetica', 'I', 8);
        $this->SetX(38);
        $this->SetTextColor(220, 220, 220);
        $this->Cell(0, 5, $title, 0, 1, 'L');

        $this->SetY(40);
    }

    function sectionTitle($text)
    {
        $this->SetTextColor(...$this->c_navy);
        $this->SetFont('Helvetica', 'B', 11);
        $this->Cell(0, 7, $text, 0, 1, 'L');
        $this->SetDrawColor(...$this->c_gold);
        $this->SetLineWidth(0.5);
        $y = $this->GetY();
        $this->Line(10, $y, 200, $y);
        $this->Ln(3);
    }

    function infoRow($label, $value, $value_color = null)
    {
        $this->SetFont('Helvetica', '', 10);
        $this->SetTextColor(...$this->c_muted);
        $this->Cell(50, 8, $label, 0, 0, 'L');

        if ($value_color !== null) $this->SetTextColor(...$value_color);
        else                        $this->SetTextColor(...$this->c_dark);
        $this->SetFont('Helvetica', 'B', 10);
        $this->Cell(0, 8, $value, 0, 1, 'L');
    }

    function drawWatermark()
    {
        // Faint PAID watermark in the center
        $this->SetFont('Helvetica', 'B', 80);
        $this->SetTextColor(245, 245, 245); 
        $this->SetXY(10, 120);
        $this->Cell(190, 40, 'PAID', 0, 1, 'C');
    }

    function drawFooter()
    {
        $y = 270;
        $this->SetDrawColor(...$this->c_line);
        $this->Line(10, $y, 200, $y);
        $this->SetY($y + 4);
        $this->SetFont('Helvetica', 'I', 8);
        $this->SetTextColor(...$this->c_muted);
        $this->Cell(0, 5, 'This is a system-generated receipt. No signature required.', 0, 1, 'C');
        $this->Cell(0, 5, '(c) ' . date('Y') . ' Wachemo University - SIPMS', 0, 1, 'C');
    }

    function drawSingleReceipt($row, $meta)
    {
        $this->AddPage();
        $this->drawWatermark();
        $this->drawHeader('Official TeleBirr Payment Receipt');

        // Add QR Code next to the title
        $qr_url = 'https://api.qrserver.com/v1/create-qr-code/?size=100x100&data=' . urlencode($row['reference']);
        try { $this->Image($qr_url, 165, 45, 28, 28, 'PNG'); } catch (Throwable $e) {}

        $this->SetY(50);
        $this->SetFont('Helvetica', 'B', 18);
        $this->SetTextColor(...$this->c_navy);
        $this->Cell(0, 10, 'PAYMENT RECEIPT', 0, 1, 'C');

        $this->SetFont('Helvetica', '', 10);
        $this->SetTextColor(...$this->c_muted);
        $this->Cell(0, 5, 'Transaction successfully completed via TeleBirr', 0, 1, 'C');
        $this->Ln(6);

        // Reference Box
        $this->SetFillColor(...$this->c_green);
        $this->SetTextColor(255, 255, 255);
        $this->SetFont('Helvetica', 'B', 14);
        $this->Cell(0, 14, 'Reference: ' . $row['reference'], 0, 1, 'C', true);
        $this->Ln(8);

        // Student Details Box
        $this->SetDrawColor(...$this->c_line);
        $this->SetLineWidth(0.3);
        $this->Rect(10, $this->GetY(), 190, 38, 'D'); // Draw border
        $this->SetY($this->GetY() + 4); // Padding inside box
        $this->SetX(14);
        
        $this->SetTextColor(...$this->c_navy);
        $this->SetFont('Helvetica', 'B', 11);
        $this->Cell(0, 6, 'Student Details', 0, 1, 'L');
        $this->SetX(14);
        
        $this->infoRow('Full Name:', $row['student_name']);
        $this->SetX(14);
        $this->infoRow('Student ID:', $row['institution_id']);
        $this->SetX(14);
        $this->infoRow('TeleBirr Number:', $row['phone'] ?: 'N/A');

        $this->Ln(6);
        $this->sectionTitle('Payment Details');

        if ($meta) {
            $this->infoRow('Batch Name:', $meta['batch_name']);
            $this->infoRow('Semester / Year:', ($meta['semester'] ?: '—') . ' / ' . ($meta['year'] ?: '—'));
        }
        $this->infoRow('Status:', strtoupper($row['status']), $this->c_green);

        // Amount Box
        $this->Ln(10);
        $this->SetFillColor(240, 251, 244);
        $this->Rect(10, $this->GetY(), 190, 24, 'F');
        $this->SetTextColor(15, 81, 50);
        $this->SetFont('Helvetica', 'B', 18);
        $this->Cell(0, 24, 'TOTAL: ' . number_format((float)$row['amount'], 2) . ' ETB', 0, 1, 'C');

        $this->Ln(15);
        $this->SetFont('Helvetica', '', 9);
        $this->SetTextColor(...$this->c_muted);
        $this->Cell(0, 6, 'Processed on: ' . date('F j, Y \a\t g:i A', strtotime($row['processed_at'])), 0, 1, 'C');
        $this->Cell(0, 6, 'Processed by: ' . ($row['processed_by_name'] ?: 'Finance Office'), 0, 1, 'C');

        $this->drawFooter();
    }

    function drawBatchSummaryPage($meta, $rows)
    {
        $this->AddPage();
        $this->drawWatermark();
        $this->drawHeader('Official Batch Payment Summary');

        $this->SetY(45);
        $this->SetFont('Helvetica', 'B', 16);
        $this->SetTextColor(...$this->c_navy);
        $this->Cell(0, 10, 'BATCH PAYMENT SUMMARY', 0, 1, 'C');
        $this->Ln(6);

        $this->SetFont('Helvetica', '', 10);
        $this->SetTextColor(...$this->c_dark);
        $this->Cell(0, 7, 'Batch Name: ' . $meta['batch_name'] . '  |  Semester: ' . ($meta['semester'] ?: '—') . ' / ' . ($meta['year'] ?: '—'), 0, 1, 'C');
        $this->Cell(0, 7, 'Date Generated: ' . date('F j, Y'), 0, 1, 'C');
        $this->Ln(8);

        // Table Header
        $this->SetFillColor(...$this->c_navy);
        $this->SetTextColor(255, 255, 255);
        $this->SetFont('Helvetica', 'B', 10);
        $this->Cell(15, 10, '#', 1, 0, 'C', true);
        $this->Cell(65, 10, 'Student Name', 1, 0, 'L', true);
        $this->Cell(35, 10, 'Student ID', 1, 0, 'L', true);
        $this->Cell(40, 10, 'Reference', 1, 0, 'L', true);
        $this->Cell(35, 10, 'Amount (ETB)', 1, 1, 'R', true);

        // Table Body
        $this->SetTextColor(...$this->c_dark);
        $this->SetFont('Helvetica', '', 9);
        $total = 0;
        $i = 1;
        
        foreach ($rows as $r) {
            if ($this->GetY() > 250) {
                $this->AddPage();
                $this->drawHeader('Official Batch Payment Summary');
                $this->SetY(45);
                $this->SetFillColor(...$this->c_navy);
                $this->SetTextColor(255, 255, 255);
                $this->SetFont('Helvetica', 'B', 10);
                $this->Cell(15, 10, '#', 1, 0, 'C', true);
                $this->Cell(65, 10, 'Student Name', 1, 0, 'L', true);
                $this->Cell(35, 10, 'Student ID', 1, 0, 'L', true);
                $this->Cell(40, 10, 'Reference', 1, 0, 'L', true);
                $this->Cell(35, 10, 'Amount (ETB)', 1, 1, 'R', true);
                $this->SetTextColor(...$this->c_dark);
                $this->SetFont('Helvetica', '', 9);
            }

            $this->Cell(15, 8, $i++, 1, 0, 'C');
            $this->Cell(65, 8, substr($r['student_name'], 0, 25), 1, 0, 'L');
            $this->Cell(35, 8, $r['institution_id'], 1, 0, 'L');
            $this->Cell(40, 8, $r['reference'], 1, 0, 'L');
            $this->Cell(35, 8, number_format((float)$r['amount'], 2), 1, 1, 'R');
            
            $total += (float)$r['amount'];
        }

        // Grand Total
        $this->SetFont('Helvetica', 'B', 11);
        $this->SetFillColor(240, 251, 244);
        $this->Cell(155, 12, 'GRAND TOTAL', 1, 0, 'R', true);
        $this->Cell(35, 12, number_format($total, 2), 1, 1, 'R', true);

        $this->SetY(260);
        $this->SetFont('Helvetica', 'I', 8);
        $this->SetTextColor(...$this->c_muted);
        $this->Cell(0, 5, 'Generated by ' . $_SESSION['full_name'] . ' on ' . date('F j, Y \a\t g:i A'), 0, 1, 'C');
        
        $this->drawFooter();
    }
}

// ============ GENERATE PDF ============
$pdf = new SIPMS_PDF();
$pdf->SetAutoPageBreak(false);
$pdf->SetMargins(10, 10, 10);

if ($mode === 'single') {
    $pdf->drawSingleReceipt($txn, [
        'batch_name' => $txn['batch_name'],
        'semester'   => $txn['semester'],
        'year'       => $txn['year'],
    ]);
    $filename = 'SIPMS_Receipt_' . $txn['reference'] . '.pdf';
} else {
    // SMART LOGIC: If only 1 student in batch, just print their receipt. 
    // No need for a 2-page summary!
    if (count($batch_rows) === 1) {
        $pdf->drawSingleReceipt($batch_rows[0], $batch_meta);
        $filename = 'SIPMS_Receipt_' . $batch_rows[0]['reference'] . '.pdf';
    } else {
        // If multiple students, print Summary Page + Individual Receipts
        $pdf->drawBatchSummaryPage($batch_meta, $batch_rows);
        foreach ($batch_rows as $row) {
            $pdf->drawSingleReceipt($row, $batch_meta);
        }
        $filename = 'SIPMS_Batch_' . $batch_id . '_' . date('Y-m-d') . '.pdf';
    }
}

$pdf->Output('D', $filename);
exit;