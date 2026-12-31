<?php
/**
 * Referral sources: add, rename, retire or bring back a source on the clinic's list.
 */
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../config/database.php';

use ClinicFlow\Services\AuditService;
use ClinicFlow\Services\ReferralSources;

requireAuth();

$back = '../referral_sources.php#manage';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !verifyCsrfToken($_POST['csrf_token'] ?? null)) {
    setToast('Not saved', 'That request expired. Reload the page and try again.', 'error');
    header("Location: {$back}");
    exit;
}
requireAccess('settings', 'edit');

$pdo = getDB();
$tenantId = \ClinicFlow\Shared\TenantContext::getTenantId();
$svc = new ReferralSources($pdo, $tenantId);
$action = (string) ($_POST['action'] ?? '');
$id = trim((string) ($_POST['source_id'] ?? ''));
$name = trim((string) ($_POST['name'] ?? ''));

$audit = static function (string $event, string $detail) use ($pdo, $tenantId): void {
    try {
        (new AuditService($pdo))->log($event, $detail, $_SESSION['user_id'] ?? null, $_SESSION['user_name'] ?? null, nxCurrentRole(), $tenantId);
    } catch (\Throwable $e) {
        error_log('[referral_source_save] audit: ' . $e->getMessage());
    }
};

try {
    if ($action === 'add') {
        if ($svc->add($name) === null) {
            setToast('Not added', 'Enter a name that is not already on the list.', 'error');
        } else {
            $audit('REFERRAL_SOURCE_ADDED', $name);
            setToast('Source added', $name . ' can now be chosen when registering a patient.');
        }
    } elseif ($action === 'rename') {
        if (!$svc->rename($id, $name)) {
            setToast('Not renamed', 'Enter a name that is not already on the list.', 'error');
        } else {
            $audit('REFERRAL_SOURCE_RENAMED', $name);
            setToast('Source renamed', 'Patients who chose it now show the new name.');
        }
    } elseif ($action === 'retire' || $action === 'restore') {
        $known = array_column($svc->all(), 'id');
        if (!in_array($id, $known, true)) {
            setToast('Not found', 'That source is not on this clinic\'s list.', 'error');
        } else {
            $svc->setActive($id, $action === 'restore');
            $audit($action === 'retire' ? 'REFERRAL_SOURCE_RETIRED' : 'REFERRAL_SOURCE_RESTORED', $id);
            setToast($action === 'retire' ? 'Source retired' : 'Source restored', $action === 'retire' ? 'It is no longer offered for new patients. Past patients keep it.' : 'It is offered for new patients again.');
        }
    }
} catch (\Throwable $e) {
    error_log('[referral_source_save] ' . $e->getMessage());
    setToast('Not saved', 'The list could not be saved. Try again, or contact your administrator.', 'error');
}
header("Location: {$back}");
exit;
