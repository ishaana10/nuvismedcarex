<?php
/**
 * Letter templates: add, edit, retire or restore one of the clinic's templates.
 */
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../config/database.php';

use ClinicFlow\Services\AuditService;
use ClinicFlow\Services\LetterTemplates;

requireAuth();

$back = '../letter_templates.php';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !verifyCsrfToken($_POST['csrf_token'] ?? null)) {
    setToast('Not saved', 'That request expired. Reload the page and try again.', 'error');
    header("Location: {$back}");
    exit;
}
requireAccess('settings', 'edit');

$pdo = getDB();
$tenantId = \ClinicFlow\Shared\TenantContext::getTenantId();
$svc = new LetterTemplates($pdo, $tenantId);
$action = (string) ($_POST['action'] ?? 'save');
$id = trim((string) ($_POST['template_id'] ?? ''));

$audit = static function (string $event, string $detail) use ($pdo, $tenantId): void {
    try {
        (new AuditService($pdo))->log($event, $detail, $_SESSION['user_id'] ?? null, $_SESSION['user_name'] ?? null, nxCurrentRole(), $tenantId);
    } catch (\Throwable $e) {
        error_log('[letter_template_save] audit: ' . $e->getMessage());
    }
};

try {
    $tpl = $id !== '' ? $svc->find($id) : null;
    if ($action === 'retire' || $action === 'restore') {
        if ($tpl === null) {
            setToast('Not found', 'That template is not in this clinic.', 'error');
        } else {
            $svc->setActive($id, $action === 'restore');
            $audit($action === 'retire' ? 'LETTER_TEMPLATE_RETIRED' : 'LETTER_TEMPLATE_RESTORED', $tpl['name']);
            setToast($action === 'retire' ? 'Template retired' : 'Template restored', $tpl['name'] . ($action === 'retire' ? ' is no longer offered for new letters.' : ' is offered for new letters again.'));
        }
    } else {
        if ($id !== '' && $tpl === null) {
            setToast('Not found', 'That template is not in this clinic.', 'error');
        } elseif (trim((string) ($_POST['name'] ?? '')) === '' || trim((string) ($_POST['body'] ?? '')) === '') {
            setToast('Not saved', 'A template needs a name and some text.', 'error');
            header('Location: ' . $back . ($id !== '' ? '?edit=' . urlencode($id) : '?new=1'));
            exit;
        } else {
            $svc->save($id !== '' ? $id : null, $_POST);
            $audit($id !== '' ? 'LETTER_TEMPLATE_UPDATED' : 'LETTER_TEMPLATE_ADDED', trim((string) $_POST['name']));
            setToast('Template saved', trim((string) $_POST['name']) . ' is ready to use.');
        }
    }
} catch (\Throwable $e) {
    error_log('[letter_template_save] ' . $e->getMessage());
    setToast('Not saved', 'The template could not be saved. Try again, or contact your administrator.', 'error');
}
header("Location: {$back}");
exit;
