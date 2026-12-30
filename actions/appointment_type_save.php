<?php
/**
 * Administration > Appointment types: add or change a visit type (name, length, colour, on/off).
 * Types are switched off, not deleted, so old appointments keep their colour and length.
 */
require_once __DIR__ . '/../core/SessionBootstrap.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security.php';

use ClinicFlow\Services\AppointmentTypeService;
use ClinicFlow\Services\AuditService;

$back = '../appointment_types.php';

if (empty($_SESSION['authenticated'])) {
    header('Location: ../login.php');
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !verifyCsrfToken($_POST['csrf_token'] ?? null)) {
    setToast('Not saved', 'That request expired. Reload the page and try again.', 'error');
    header("Location: {$back}");
    exit;
}
requireAccess('settings', 'edit');

try {
    $pdo = getDB();
    $tenantId = \ClinicFlow\Shared\TenantContext::getTenantId();
    $id = trim((string) ($_POST['type_id'] ?? ''));
    $name = (string) ($_POST['name'] ?? '');
    $saved = (new AppointmentTypeService($pdo))->save(
        $tenantId,
        $id !== '' ? $id : null,
        $name,
        (int) ($_POST['duration_minutes'] ?? 0),
        (string) ($_POST['color'] ?? ''),
        !empty($_POST['is_active'])
    );
    (new AuditService($pdo))->log($id !== '' ? 'UPDATE_APPOINTMENT_TYPE' : 'CREATE_APPOINTMENT_TYPE', "Appointment type \"" . trim($name) . "\" saved ($saved)", null, null, null, $tenantId);
    setToast('Saved', 'The appointment type was saved.');
} catch (\InvalidArgumentException $e) {
    setToast('Not saved', $e->getMessage(), 'error');
} catch (\Throwable $e) {
    error_log('[appointment_type_save] ' . $e->getMessage());
    setToast('Error', 'Could not save the appointment type.', 'error');
}

header("Location: {$back}");
exit;
