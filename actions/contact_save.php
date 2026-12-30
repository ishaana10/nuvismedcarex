<?php
/**
 * Contacts directory: add, edit, archive or restore a contact.
 */
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../config/database.php';

use ClinicFlow\Services\AuditService;
use ClinicFlow\Services\Contacts;

requireAuth();

$back = '../contacts.php';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !verifyCsrfToken($_POST['csrf_token'] ?? null)) {
    setToast('Not saved', 'That request expired. Reload the page and try again.', 'error');
    header("Location: {$back}");
    exit;
}
requireAccess('patients', 'edit');

$pdo = getDB();
$tenantId = \ClinicFlow\Shared\TenantContext::getTenantId();
$svc = new Contacts($pdo, $tenantId);
$action = (string) ($_POST['action'] ?? 'save');
$id = trim((string) ($_POST['contact_id'] ?? ''));

$audit = static function (string $event, string $detail) use ($pdo, $tenantId): void {
    try {
        (new AuditService($pdo))->log($event, $detail, $_SESSION['user_id'] ?? null, $_SESSION['user_name'] ?? null, nxCurrentRole(), $tenantId);
    } catch (\Throwable $e) {
        error_log('[contact_save] audit: ' . $e->getMessage());
    }
};

try {
    if ($action === 'archive' || $action === 'restore') {
        $contact = $id !== '' ? $svc->find($id) : null;
        if ($contact === null) {
            setToast('Not found', 'That contact is not in this clinic.', 'error');
        } else {
            $svc->setArchived($id, $action === 'archive');
            $audit($action === 'archive' ? 'CONTACT_ARCHIVED' : 'CONTACT_RESTORED', $contact['name']);
            setToast($action === 'archive' ? 'Contact archived' : 'Contact restored', $contact['name'] . ($action === 'archive' ? ' is hidden from the pick lists. Past letters keep the name.' : ' is back on the list.'));
        }
    } else {
        $problem = $svc->validate($_POST);
        if ($problem !== null) {
            setToast('Not saved', $problem, 'error');
            header('Location: ' . $back . ($id !== '' ? '?edit=' . urlencode($id) : ''));
            exit;
        }
        $saved = $svc->save($id !== '' ? $id : null, $_POST);
        if ($saved === null) {
            setToast('Not found', 'That contact is not in this clinic.', 'error');
        } else {
            $audit($id !== '' ? 'CONTACT_UPDATED' : 'CONTACT_ADDED', trim((string) ($_POST['name'] ?? '')));
            setToast('Contact saved', trim((string) ($_POST['name'] ?? '')) . ' is on the contacts list.');
        }
    }
} catch (\Throwable $e) {
    error_log('[contact_save] ' . $e->getMessage());
    setToast('Not saved', 'The contact could not be saved. Try again, or contact your administrator.', 'error');
}
header("Location: {$back}");
exit;
