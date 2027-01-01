<?php
/**
 * Email Action Handler for Sending Documents (Prescription, Medical Certificate, Invoice, Receipt)
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../includes/autoloader.php';

use ClinicFlow\Services\EmailService;
use ClinicFlow\Services\DocumentPdfService;
use ClinicFlow\Services\PrescriptionVerificationService;

requireAuth();
validateCsrfRequest();

$pdo = getDB();
$emailService = new EmailService($pdo);

$docType = trim($_POST['document_type'] ?? '');
$docId = trim($_POST['document_id'] ?? '');
$recipient = trim($_POST['email'] ?? '');
$customNotes = trim($_POST['notes'] ?? '');

if (empty($recipient) || empty($docType) || empty($docId)) {
    setToast('Email Error', 'Recipient email and document information are required.', 'error');
    header("Location: " . (nxSafeReferer('../index.php')));
    exit;
}

$qrSection = "";
if ($docType === 'prescription') {
    $patientId = trim($_POST['patient_id'] ?? '');
    $visitId = trim($_POST['visit_id'] ?? '');

    if (empty($patientId) && strpos($docId, 'RX-') === 0) {
        $mrn = str_replace('RX-', '', $docId);
        $pStmt = $pdo->prepare("SELECT id FROM patients WHERE mrn = ? AND tenant_id = ?");
        $pStmt->execute([$mrn, \ClinicFlow\Shared\TenantContext::getTenantId()]);
        $patientId = $pStmt->fetchColumn() ?: '';
    }

    // The patient must be in this clinic before a verification link is made for them.
    if (!empty($patientId)) {
        $ownP = $pdo->prepare("SELECT id FROM patients WHERE id = ? AND tenant_id = ? LIMIT 1");
        $ownP->execute([$patientId, \ClinicFlow\Shared\TenantContext::getTenantId()]);
        if (!$ownP->fetchColumn()) {
            setToast('Not sent', 'That patient is not in this clinic.', 'error');
            header("Location: " . nxSafeReferer('../index.php'));
            exit;
        }
    }

    if (!empty($patientId)) {
        $tenantId = \ClinicFlow\Shared\TenantContext::getTenantId();
        $rxService = new PrescriptionVerificationService();
        $rxDoctor = nxAttendingDoctor($pdo);
        $token = $rxService->getOrCreateToken($pdo, $tenantId, $patientId, $visitId, $rxDoctor['id'] ?? null);
        $url = $rxService->getVerificationUrl($token);

        $qrSection = "
        <div style='background-color: #f8fafc; padding: 15px; border-radius: 8px; margin: 15px 0; border: 1px solid #e2e8f0; text-align: center;'>
            <p style='margin: 0 0 10px 0; font-size: 13px; font-weight: bold; color: #1e293b;'>Pharmacy Verification QR Code</p>
            <img src='" . \ClinicFlow\Utils\QrCode::pngDataUri($url, 4) . "' alt='QR Verification' style='width: 140px; height: 140px; border-radius: 6px; border: 1px solid #cbd5e1;'>
            <p style='margin: 8px 0 0 0; font-size: 11px; font-family: monospace; color: #475569;'>Token: " . htmlspecialchars($token) . "</p>
            <p style='margin: 4px 0 0 0; font-size: 12px;'><a href='" . htmlspecialchars($url) . "' style='color: #2563eb; text-decoration: underline;'>Verify Prescription Online</a></p>
        </div>";
    }
}

$clinic = nxClinic();
$clinicName = trim((string) ($clinic['name'] ?? '')) ?: 'Your clinic';
$tenantIdForPdf = \ClinicFlow\Shared\TenantContext::getTenantId();
$docLabel = [
    'lab_request' => 'Lab request',
    'medical certificate' => 'Medical certificate',
    'prescription' => 'Prescription',
][strtolower($docType)] ?? ucwords(str_replace('_', ' ', $docType));

// Build the document as a PDF from this clinic's own record. If it cannot be built, nothing is sent:
// an email that promises an attachment and has none is worse than an error.
$attachments = [];
$pdfBuilder = new DocumentPdfService($pdo, $tenantIdForPdf, $clinic, nxSettings());
try {
    switch (strtolower($docType)) {
        case 'lab_request':
            $pdf = $pdfBuilder->labRequest(preg_replace('/^LAB-/', '', $docId));
            break;
        case 'medical certificate':
        case 'medical_certificate':
            $pdf = $pdfBuilder->certificate($docId);
            break;
        case 'prescription':
            $pdf = $pdfBuilder->prescription($patientId ?? '', $visitId ?? '', $url ?? null, $token ?? null, $rxDoctor ?? null);
            break;
        default:
            $pdf = null;
    }
} catch (\Throwable $e) {
    error_log('[send_email] PDF: ' . $e->getMessage());
    setToast('Not sent', 'The ' . strtolower($docLabel) . ' could not be prepared: ' . $e->getMessage(), 'error');
    header("Location: " . nxSafeReferer('../index.php'));
    exit;
}
if ($pdf) {
    $attachments[] = ['filename' => $pdf['filename'], 'content' => $pdf['bytes'], 'type' => 'application/pdf'];
}

$e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$subject = $clinicName . ' - ' . $docLabel;
$intro = $attachments
    ? 'Your ' . strtolower($docLabel) . ' is attached to this email as a PDF.'
    : 'Here are the details of your ' . strtolower($docLabel) . '.';
$body = "
<div style='font-family: Arial, sans-serif; max-width: 600px; margin: 0 auto; padding: 20px; border: 1px solid #e2e8f0; border-radius: 12px;'>
    <h2 style='color: #1e3a8a;'>" . $e($clinicName) . "</h2>
    <p>Hello,</p>
    <p>" . $e($intro) . "</p>
    <div style='background-color: #f8fafc; padding: 15px; border-radius: 8px; margin: 15px 0;'>
        <p><strong>Document:</strong> " . $e($docLabel) . "</p>
        <p><strong>Reference:</strong> " . $e($docId) . "</p>
        " . ($customNotes ? "<p><strong>Notes:</strong> " . nl2br($e($customNotes)) . "</p>" : "") . "
    </div>
    " . $qrSection . "
    <p>If you have any questions, please contact the clinic.</p>
    <p style='font-size: 12px; color: #64748b;'>" . $e($clinicName) . "</p>
</div>";

$success = $emailService->sendDocumentEmail($recipient, $subject, $body, $docType, $docId, $attachments);

if ($success) {
    setToast('Email sent', 'The ' . strtolower($docLabel) . ($attachments ? ' (PDF attached)' : '') . ' has been sent to ' . htmlspecialchars($recipient) . '.');
} else {
    setToast('Email failed', 'Could not send the email. Please check the address and the email settings.', 'error');
}

header("Location: " . (nxSafeReferer('../index.php')));
exit;
