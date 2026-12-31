<?php
/**
 * Email a saved letter, to the patient or to the contact it is addressed to.
 * The address always comes from the saved records, never from the request.
 */
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/autoloader.php';

use ClinicFlow\Services\AuditService;
use ClinicFlow\Services\Contacts;
use ClinicFlow\Services\EmailService;
use ClinicFlow\Services\LetterTemplates;
use ClinicFlow\Services\Letters;

requireAuth();

$letterId = trim((string) ($_POST['letter_id'] ?? ''));
$back = '../print_letter.php?id=' . urlencode($letterId);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !verifyCsrfToken($_POST['csrf_token'] ?? null)) {
    setToast('Not sent', 'That request expired. Reload the page and try again.', 'error');
    header("Location: {$back}");
    exit;
}
requireAccess('encounters', 'edit');

$pdo = getDB();
$tenantId = \ClinicFlow\Shared\TenantContext::getTenantId();
$letters = new Letters($pdo, $tenantId);
$letter = $letterId !== '' ? $letters->find($letterId) : null;
if ($letter === null) {
    setToast('Not found', 'That letter is not in this clinic.', 'error');
    header('Location: ../patients.php');
    exit;
}

$st = $pdo->prepare('SELECT * FROM patients WHERE id = ? AND tenant_id = ? LIMIT 1');
$st->execute([$letter['patient_id'], $tenantId]);
$patient = $st->fetch(PDO::FETCH_ASSOC) ?: [];

$to = (string) ($_POST['to'] ?? '');
$recipient = '';
if ($to === 'contact' && !empty($letter['contact_id'])) {
    $contact = (new Contacts($pdo, $tenantId))->find((string) $letter['contact_id']);
    $recipient = (string) ($contact['email'] ?? '');
} elseif ($to === 'patient') {
    $recipient = (string) ($patient['email'] ?? '');
}
if ($recipient === '' || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
    setToast('Not sent', 'There is no email address on file for that recipient.', 'error');
    header("Location: {$back}");
    exit;
}

$clinicName = (string) (nxClinic()['name'] ?? 'Clinic');
$subject = trim((string) $letter['subject']) !== '' ? (string) $letter['subject'] : 'Letter from ' . $clinicName;

$sent = (new EmailService($pdo))->sendLetterEmail($recipient, $subject, LetterTemplates::toHtml((string) $letter['body']), (string) $letter['id']);

try {
    (new AuditService($pdo))->log($sent ? 'LETTER_EMAILED' : 'LETTER_EMAIL_FAILED', 'Letter ' . $letter['id'] . ' to ' . $to, $_SESSION['user_id'] ?? null, $_SESSION['user_name'] ?? null, nxCurrentRole(), $tenantId, (string) $letter['patient_id']);
} catch (\Throwable $e) {
    error_log('[letter_email] audit: ' . $e->getMessage());
}

if ($sent) {
    $letters->markEmailed((string) $letter['id']);
    setToast('Email sent', 'The letter was emailed to ' . $recipient . '.');
} else {
    setToast('Email not sent', 'The email could not be sent. Check the clinic\'s email settings under Administration, Email.', 'error');
}
header("Location: {$back}");
exit;
