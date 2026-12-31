<?php
/**
 * Save a letter on a patient's record (new, or an edit of one already written).
 */
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../config/database.php';

use ClinicFlow\Services\AuditService;
use ClinicFlow\Services\Letters;

requireAuth();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !verifyCsrfToken($_POST['csrf_token'] ?? null)) {
    setToast('Not saved', 'That request expired. Reload the page and try again.', 'error');
    header('Location: ../patients.php');
    exit;
}
requireAccess('encounters', 'edit');

$pdo = getDB();
$tenantId = \ClinicFlow\Shared\TenantContext::getTenantId();
$patientId = trim((string) ($_POST['patient_id'] ?? ''));
$letterId = trim((string) ($_POST['letter_id'] ?? ''));

// The patient must belong to this clinic (a posted id is not proof of that).
$own = $pdo->prepare("SELECT id FROM patients WHERE id = ? AND tenant_id = ? LIMIT 1");
$own->execute([$patientId, $tenantId]);
if (!$own->fetchColumn()) {
    setToast('Not found', 'That patient is not in this clinic.', 'error');
    header('Location: ../patients.php');
    exit;
}

$chart = '../patient_detail.php?id=' . urlencode($patientId);
if (trim((string) ($_POST['body'] ?? '')) === '') {
    setToast('Not saved', 'The letter has no text. Write something, then save.', 'error');
    header('Location: ../letter_write.php?patient_id=' . urlencode($patientId) . ($letterId !== '' ? '&id=' . urlencode($letterId) : ''));
    exit;
}

$doctor = nxAttendingDoctor($pdo);
$author = ['id' => $doctor['id'] ?? ($_SESSION['user_id'] ?? null), 'name' => $doctor['name'] ?? ($_SESSION['user_name'] ?? 'Attending Physician')];

try {
    $saved = (new Letters($pdo, $tenantId))->save($letterId !== '' ? $letterId : null, $patientId, $_POST, $author);
} catch (\Throwable $e) {
    error_log('[letter_save] ' . $e->getMessage());
    $saved = null;
}
if ($saved === null) {
    setToast('Not saved', 'The letter could not be saved. It may belong to another clinic, or the database needs updating.', 'error');
    header("Location: {$chart}");
    exit;
}

try {
    (new AuditService($pdo))->log($letterId !== '' ? 'LETTER_UPDATED' : 'LETTER_WRITTEN', 'Letter ' . $saved, $_SESSION['user_id'] ?? null, $_SESSION['user_name'] ?? null, nxCurrentRole(), $tenantId, $patientId);
} catch (\Throwable $e) {
    error_log('[letter_save] audit: ' . $e->getMessage());
}

setToast('Letter saved', 'The letter is on the patient\'s record.');
header('Location: ' . (($_POST['then'] ?? '') === 'print' ? '../print_letter.php?id=' . urlencode($saved) : $chart));
exit;
