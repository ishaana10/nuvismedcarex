<?php
/**
 * Referral sources report as a CSV. Cells that a spreadsheet would run as a
 * formula are made plain text first.
 */
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../config/database.php';

use ClinicFlow\Services\AuditService;
use ClinicFlow\Services\ReferralSources;

requireAuth();
requireAccess('patients', 'view');

$pdo = getDB();
$tenantId = \ClinicFlow\Shared\TenantContext::getTenantId();
$svc = new ReferralSources($pdo, $tenantId);
[$from, $to] = ReferralSources::dateRange($_GET['from'] ?? null, $_GET['to'] ?? null);
$sourceId = trim((string) ($_GET['source'] ?? ''));
if ($sourceId !== '' && !in_array($sourceId, array_column($svc->all(), 'id'), true)) {
    $sourceId = '';
}
$report = $svc->report($from, $to, $sourceId);

try {
    (new AuditService($pdo))->log('REFERRAL_REPORT_EXPORTED', "{$from} to {$to}, {$report['total']} patient(s)", $_SESSION['user_id'] ?? null, $_SESSION['user_name'] ?? null, nxCurrentRole(), $tenantId);
} catch (\Throwable $e) {
    error_log('[referral_report_export] audit: ' . $e->getMessage());
}

$clinic = nxClinic();
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="referral-sources-' . $from . '-to-' . $to . '.csv"');
header('Cache-Control: no-store');

$out = fopen('php://output', 'w');
fwrite($out, chr(0xEF) . chr(0xBB) . chr(0xBF)); // so Excel reads accents correctly
$row = static fn(array $cells) => fputcsv($out, array_map([ReferralSources::class, 'csvCell'], $cells));

$row([($clinic['name'] ?? '') . ' - Referral sources']);
$row(['Registered from', $from, 'to', $to]);
$row(['Generated', date('Y-m-d H:i')]);
$row([]);
$row(['Source', 'Patients']);
foreach ($report['summary'] as $s) {
    $row([$s['source'], $s['patients']]);
}
$row(['Total', $report['total']]);
$row([]);
$row(['Patient', 'MRN', 'Registered', 'Source', 'Referred by contact']);
foreach ($report['rows'] as $r) {
    $row([$r['patient'], $r['mrn'], $r['registered'], $r['source'], $r['contact']]);
}
fclose($out);
exit;
