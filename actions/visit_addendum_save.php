<?php
/**
 * Add a dated, attributed addendum to a signed visit. Addenda are only ever
 * added: there is no edit and no delete.
 */
require_once __DIR__ . '/../core/SessionBootstrap.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security.php';

use ClinicFlow\Services\EncounterService;

if (empty($_SESSION['authenticated'])) {
    header('Location: ../login.php');
    exit;
}

$patientId = (string) ($_POST['patient_id'] ?? '');
$back = $patientId !== '' ? '../patient_detail.php?id=' . urlencode($patientId) : '../patients.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !verifyCsrfToken($_POST['csrf_token'] ?? null)) {
    setToast('Not saved', 'That request expired. Reload the page and try again.', 'error');
    header("Location: {$back}");
    exit;
}
requireAccess('encounters', 'edit');
nxRequireClinician('add an addendum to a visit');

$pdo = getDB();
$tenantId = \ClinicFlow\Shared\TenantContext::getTenantId();

try {
    // The patient and the visit are both looked up inside this clinic
    $svc = new EncounterService($pdo);
    $svc->addAddendum($patientId, (string) ($_POST['past_visit_id'] ?? ''), (string) ($_POST['addendum'] ?? ''), $tenantId);
    setToast('Addendum added', 'It is dated and signed with your name. The original visit record is unchanged.');
} catch (\InvalidArgumentException $e) {
    setToast('Not saved', $e->getMessage(), 'error');
} catch (\Throwable $e) {
    error_log('[visit_addendum_save] ' . $e->getMessage());
    setToast('Not saved', 'The addendum could not be saved. Try again.', 'error');
}

header("Location: {$back}");
exit;
