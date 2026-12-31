<?php
/**
 * Download the rows an import skipped, with the reason beside each, so they can be fixed and imported again.
 */
require_once __DIR__ . '/../core/SessionBootstrap.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security.php';

use ClinicFlow\Services\CsvSafe;
use ClinicFlow\Services\PatientCsvImport;
use ClinicFlow\Shared\TenantContext;

requireAuth();
requireAccess('users', 'full');

$pdo = getDB();
$batch = (new PatientCsvImport($pdo, TenantContext::getTenantId()))->batch((string) ($_GET['batch'] ?? ''));
if ($batch === null) {
    setToast('Not found', 'That import could not be found.', 'error');
    header('Location: ../data.php');
    exit;
}

$headers = json_decode((string) ($batch['headers'] ?? '[]'), true) ?: [];
$skipped = json_decode((string) ($batch['skipped_rows'] ?? '[]'), true) ?: [];

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="skipped-rows-' . date('Y-m-d', strtotime((string) $batch['created_at']) ?: time()) . '.csv"');
header('Cache-Control: no-store');
$out = fopen('php://output', 'w');
fwrite($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
fputcsv($out, CsvSafe::row(array_merge(['Row in file', 'Why it was skipped'], $headers)), ',', '"', '');
foreach ($skipped as $r) {
    fputcsv($out, CsvSafe::row(array_merge([$r['row'] ?? '', $r['reason'] ?? ''], array_map('strval', (array) ($r['cells'] ?? [])))), ',', '"', '');
}
fclose($out);
exit;
