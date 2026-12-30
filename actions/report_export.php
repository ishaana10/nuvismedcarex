<?php
/**
 * Download one report from the Reports page as a CSV.
 * Cells that start with = + - or @ are made plain text so a spreadsheet never runs them as a formula.
 */
require_once __DIR__ . '/../core/SessionBootstrap.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security.php';

use ClinicFlow\Services\ReportsService;

requireAuth();
requireAccess('billing', 'view');

$pdo = getDB();
require_once __DIR__ . '/../includes/reports_query.php';

$clinic = nxClinic();
$slug = trim((string) preg_replace('/[^a-z0-9]+/i', '-', strtolower($clinic['name'])), '-') ?: 'clinic';
$filename = $slug . '-' . str_replace('_', '-', $rpKey) . '-' . $rpFrom . '-to-' . $rpTo . '.csv';

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store');

$out = fopen('php://output', 'w');
fwrite($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
$put = static function (array $cells) use ($out): void {
    fputcsv($out, array_map([ReportsService::class, 'csvCell'], $cells));
};
$cell = static function (array $row, array $col) {
    $v = $row[$col[0]] ?? '';
    if ($col[2] === 'money') {
        return number_format((float) $v, 2, '.', '');
    }
    return $v;
};

$put([$clinic['name'] . ' - ' . $rpReport['title']]);
if ($rpCatalogue[$rpKey][2]) {
    $put(['Period', $rpFrom, 'to', $rpTo]);
}
$put(['Currency', nxCurrencySymbol()]);
$put(['Generated', date('Y-m-d H:i')]);
$put([]);
$put(array_column($rpReport['columns'], 1));
foreach ($rpReport['rows'] as $row) {
    $put(array_map(static fn($col) => $cell($row, $col), $rpReport['columns']));
}
if (!empty($rpReport['totals'])) {
    $put(array_map(static fn($col) => $cell($rpReport['totals'], $col), $rpReport['columns']));
}
fclose($out);
exit;
