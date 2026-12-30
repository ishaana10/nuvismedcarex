<?php
/**
 * Download patients, invoices, payments or appointments as a CSV (or the blank import template).
 * Clinic administrators only. Each export is written to the audit log. Clinical note text is never included.
 */
require_once __DIR__ . '/../core/SessionBootstrap.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security.php';

use ClinicFlow\Services\AuditService;
use ClinicFlow\Services\DataExport;
use ClinicFlow\Shared\TenantContext;

requireAuth();
requireAccess('users', 'full');

$type = (string) ($_GET['type'] ?? '');
$pdo = getDB();
$tenantId = TenantContext::getTenantId();
$slug = trim((string) preg_replace('/[^a-z0-9]+/i', '-', strtolower((string) (nxClinic()['name'] ?? 'clinic'))), '-') ?: 'clinic';

$tmp = fopen('php://temp', 'w+');
if ($type === 'template') {
    DataExport::writeTemplate($tmp);
    $filename = 'patient-import-template.csv';
} elseif (isset(DataExport::TYPES[$type])) {
    $from = DataExport::cleanDate($_GET['from'] ?? null);
    $to = DataExport::cleanDate($_GET['to'] ?? null);
    if (($from !== null && $to !== null && $from > $to) || (($_GET['from'] ?? '') !== '' && $from === null) || (($_GET['to'] ?? '') !== '' && $to === null)) {
        setToast('Check the dates', 'Use real dates, with the start no later than the end.', 'error');
        header('Location: ../data.php');
        exit;
    }
    $filter = DataExport::TYPES[$type]['filter'];
    $count = DataExport::write($type, $pdo, $tenantId, $tmp, $filter ? $from : null, $filter ? $to : null);
    try {
        (new AuditService($pdo))->log(
            'DATA_EXPORT',
            "Exported {$count} {$type} record(s) to CSV" . ($filter && ($from || $to) ? ' (' . ($from ?: 'start') . ' to ' . ($to ?: 'today') . ')' : ''),
            null, null, null, $tenantId
        );
    } catch (\Throwable $e) {
        error_log('[data_export] audit: ' . $e->getMessage());
    }
    $filename = $slug . '-' . $type . '-' . date('Y-m-d') . '.csv';
} else {
    setToast('Export', 'Choose what to export.', 'error');
    header('Location: ../data.php');
    exit;
}

rewind($tmp);
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store');
echo "\xEF\xBB\xBF";
fpassthru($tmp);
fclose($tmp);
exit;
