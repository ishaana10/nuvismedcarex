<?php
/**
 * Administration → Note templates: add, edit, archive or restore a clinical
 * note template. Templates are archived, never deleted.
 */
require_once __DIR__ . '/../core/SessionBootstrap.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security.php';

use ClinicFlow\Services\AuditService;
use ClinicFlow\Services\NoteTemplates;

$back = '../note_templates.php';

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

$pdo = getDB();
$tenantId = \ClinicFlow\Shared\TenantContext::getTenantId();
$svc = new NoteTemplates($pdo, $tenantId);
$action = (string) ($_POST['action'] ?? 'save');
$templateId = (string) ($_POST['template_id'] ?? '');

$noteTemplateAudit = static function (string $event, string $detail) use ($pdo, $tenantId): void {
    try {
        (new AuditService($pdo))->log($event, $detail, $_SESSION['user_id'] ?? null, $_SESSION['user_name'] ?? null, nxCurrentRole(), $tenantId);
    } catch (\Throwable $e) {
        error_log('[note_template_save] audit: ' . $e->getMessage());
    }
};

try {
    switch ($action) {
        case 'archive':
            $svc->archive($templateId);
            $noteTemplateAudit('NOTE_TEMPLATE_ARCHIVED', 'Archived note template ' . $templateId);
            setToast('Archived', 'It is no longer offered on visits. You can bring it back at any time.');
            break;

        case 'restore':
            $svc->restore($templateId);
            $noteTemplateAudit('NOTE_TEMPLATE_RESTORED', 'Restored note template ' . $templateId);
            setToast('Back in use', 'The template is offered on visits again.');
            break;

        case 'save':
        default:
            $clean = NoteTemplates::sanitise($_POST);
            if ($clean === null) {
                throw new \InvalidArgumentException('Give the template a name.');
            }
            $savedId = $svc->save($clean, $templateId !== '' ? $templateId : null);
            $noteTemplateAudit($templateId !== '' ? 'NOTE_TEMPLATE_UPDATED' : 'NOTE_TEMPLATE_CREATED', $clean['name']);
            setToast($templateId !== '' ? 'Template saved' : 'Template added', $clean['name'] . ' is ready to use on visits.');
            break;
    }
} catch (\InvalidArgumentException $e) {
    setToast('Not saved', $e->getMessage(), 'error');
    header("Location: {$back}" . ($templateId !== '' ? '?template_id=' . urlencode($templateId) : '?template_id=new'));
    exit;
} catch (\Throwable $e) {
    error_log('[note_template_save] ' . $e->getMessage());
    setToast('Not saved', 'The template could not be saved. Try again, or contact your administrator.', 'error');
}

header("Location: {$back}");
exit;
