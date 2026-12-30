<?php
/**
 * Front-desk call list: record what happened when staff phoned (or tried to phone) a patient.
 * Nothing is sent to the patient; this only saves the outcome and an optional short note.
 * outcome = confirmed | no_answer | call_again | missed
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security.php';

requireAuth();
validateCsrfRequest();

use ClinicFlow\Shared\TenantContext;
use ClinicFlow\Services\FrontDeskCallList;
use ClinicFlow\Services\AuditService;

$back = '../index.php';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: ' . $back);
    exit;
}

$id = trim((string) ($_POST['appointment_id'] ?? ''));
$outcome = (string) ($_POST['outcome'] ?? '');
$note = (string) ($_POST['note'] ?? '');

try {
    $pdo = getDB();
    $tenantId = TenantContext::getTenantId();
    $list = new FrontDeskCallList($pdo);
    if ($id !== '' && $list->record($tenantId, $id, $outcome, $note)) {
        (new AuditService($pdo))->log('APPOINTMENT_CALL', "Call list: appointment $id marked $outcome", null, null, null, $tenantId);
        setToast('Saved', match ($outcome) {
            'confirmed' => 'Marked as called and confirmed.',
            'no_answer' => 'Marked as no answer. It stays on the list so you can call again.',
            'missed' => 'Marked as missed. It is on the list to call again.',
            default => 'Saved.',
        });
    } else {
        setToast('Not saved', 'That appointment could not be updated. It may be cancelled or completed. Reload the page.', 'error');
    }
} catch (\Throwable $e) {
    error_log('[appointment_call] ' . $e->getMessage());
    setToast('Error', 'Could not save the call result.', 'error');
}

header('Location: ' . $back);
exit;
