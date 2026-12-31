<?php

/**
 * Add old patient records (scans, photos, PDFs) to a chart.
 *
 * Only on plans that include "Old records upload". Each file is made smaller, then saved through the
 * normal upload path: kept on this server and copied to the clinic's assigned cloud location.
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security.php';

use ClinicFlow\Services\Cloud\Cloud;
use ClinicFlow\Services\Cloud\CloudConfig;
use ClinicFlow\Services\FileUploadService;
use ClinicFlow\Services\LegacyRecordService;
use ClinicFlow\Services\PlanService;
use ClinicFlow\Services\UploadCompressor;

requireAuth();

// A request bigger than the server allows arrives empty. Say so, and go back to the chart it came from.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $ref = (string) parse_url((string) ($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_QUERY);
    parse_str($ref, $q);
    $chart = preg_match('/^[A-Za-z0-9_-]+$/', (string) ($q['id'] ?? '')) ? '../patient_detail.php?id=' . urlencode((string) $q['id']) : '../patients.php';
    setToast('Files too large', 'Those files are bigger than this server accepts in one go (' . LegacyRecordService::limitsText() . '). Upload fewer files at a time.', 'error');
    header("Location: {$chart}");
    exit;
}

$patientId = trim((string) ($_POST['patient_id'] ?? ''));
$back = '../patient_detail.php?id=' . urlencode($patientId);
if ($patientId === '' || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../patients.php');
    exit;
}
if (!verifyCsrfToken($_POST['csrf_token'] ?? null)) {
    setToast('Not uploaded', 'That request expired. Reload the page and try again.', 'error');
    header("Location: {$back}");
    exit;
}

$pdo = getDB();
$tenantId = \ClinicFlow\Shared\TenantContext::getTenantId();

// Say so plainly when it is the plan, not the person's role, that stops this
if (!nxCan('legacy_records', 'edit') && nxCan('documents', 'edit')) {
    $s = $pdo->prepare("SELECT plan FROM tenants WHERE id = ? LIMIT 1");
    $s->execute([$tenantId]);
    if ((new PlanService($pdo))->excludes((string) $s->fetchColumn(), 'legacy_records')) {
        setToast('Not in your plan', 'Uploading old records is included in higher plans. Ask us about upgrading.', 'error');
        header("Location: {$back}");
        exit;
    }
}
requireAccess('legacy_records', 'edit');

// Normalise $_FILES['files'] (several files) into one array per file
$list = [];
$f = $_FILES['files'] ?? null;
if ($f && is_array($f['name'] ?? null)) {
    foreach ($f['name'] as $i => $name) {
        if (($f['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) { continue; }
        $list[] = ['name' => $name, 'type' => $f['type'][$i] ?? '', 'tmp_name' => $f['tmp_name'][$i], 'error' => $f['error'][$i], 'size' => $f['size'][$i]];
    }
}
if (!$list) {
    setToast('Choose files', 'Pick one or more scans, photos or PDFs to upload.', 'error');
    header("Location: {$back}");
    exit;
}
if (count($list) > 20) {
    setToast('Too many files', 'Upload up to 20 files at a time.', 'error');
    header("Location: {$back}");
    exit;
}

$container = \ClinicFlow\Shared\Container::getInstance();
$svc = new LegacyRecordService($pdo, $container->get(FileUploadService::class), new UploadCompressor());
$by = $_SESSION['user_name'] ?? 'System User';

$saved = 0; $before = 0; $after = 0; $synced = 0; $failedCopy = 0; $problems = []; $provider = '';
foreach ($list as $one) {
    try {
        if (($why = LegacyRecordService::uploadErrorText((int) $one['error'], basename((string) $one['name']))) !== null) {
            throw new RuntimeException($why);
        }
        $r = $svc->upload($one, $patientId, $by);
        $saved++; $before += $r['original_bytes']; $after += $r['final_bytes'];
        if ($r['cloud'] === 'synced') { $synced++; $provider = (string) ($r['file']['storage_provider'] ?? ''); }
        if ($r['cloud'] === 'failed') { $failedCopy++; }
    } catch (Throwable $e) {
        $problems[] = str_starts_with($e->getMessage(), basename((string) $one['name'])) ? $e->getMessage() : basename((string) $one['name']) . ': ' . $e->getMessage();
    }
}

if ($saved > 0) {
    try {
        $container->get(\ClinicFlow\Services\AuditService::class)->log('LEGACY_RECORDS_UPLOADED', "Added {$saved} old record file(s) to a patient chart", null, null, null, null, $patientId);
    } catch (Throwable $e) {
        error_log('[legacy records] audit: ' . $e->getMessage());
    }
}

$fmt = static fn(int $b): string => $b >= 1048576 ? round($b / 1048576, 1) . ' MB' : max(1, (int) round($b / 1024)) . ' KB';
if ($saved > 0) {
    $msg = $saved . ' file' . ($saved === 1 ? '' : 's') . ' saved';
    if ($after < $before) { $msg .= ', ' . $fmt($before) . ' made ' . $fmt($after); }
    $msg .= '.';
    if ($synced > 0) { $msg .= ' Copied to ' . (Cloud::labels()[$provider] ?? 'your cloud storage') . '.'; }
    if ($synced === 0 && $failedCopy === 0) {
        $cfg = CloudConfig::get();
        $msg .= ($cfg['provider'] !== 'local' && !CloudConfig::isConnected($cfg['provider'], $cfg))
            ? ' The cloud drive is not connected yet, so they are kept on this server only.'
            : ' They are kept on this server.';
    }
    if ($failedCopy > 0) { $msg .= " {$failedCopy} could not be copied to the cloud and stay safe on this server."; }
    if ($problems) { $msg .= ' Not saved: ' . implode(' ', $problems); }
    setToast('Old records uploaded', $msg, $failedCopy || $problems ? 'error' : 'success');
} else {
    setToast('Not uploaded', implode(' ', $problems) ?: 'Nothing was saved.', 'error');
}
header("Location: {$back}");
exit;
