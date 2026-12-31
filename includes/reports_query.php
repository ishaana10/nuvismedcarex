<?php
/**
 * Works out which report, period and location the Reports page wants from the
 * query string and runs it. Shared by reports.php and the CSV download so the
 * same link always gives the same figures.
 *
 * Expects $pdo. Defines: $rpKey, $rpCatalogue, $rpPreset, $rpPresets, $rpFrom, $rpTo,
 * $rpLocationId, $rpLocations, $rpReport, $rpQueryString.
 */

use ClinicFlow\Services\LocationService;
use ClinicFlow\Services\ReportsService;

$rpTenantId = \ClinicFlow\Shared\TenantContext::getTenantId();
$rpService = new ReportsService($pdo);
$rpCatalogue = ReportsService::catalogue();

$rpPresets = [
    'this_month'  => ['This month', date('Y-m-01'), date('Y-m-t')],
    'last_month'  => ['Last month', date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))],
    'this_year'   => ['This year', date('Y-01-01'), date('Y-12-31')],
    'last_12'     => ['Last 12 months', date('Y-m-01', strtotime('-11 months')), date('Y-m-t')],
];

$rpClean = static function ($value): ?string {
    $value = trim((string) $value);
    if ($value === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return null;
    }
    return date('Y-m-d', strtotime($value)) === $value ? $value : null;
};

$rpKey = (string) ($_GET['report'] ?? 'revenue');
if (!isset($rpCatalogue[$rpKey])) {
    $rpKey = 'revenue';
}

$rpPreset = (string) ($_GET['preset'] ?? '');
$rpFrom = $rpClean($_GET['from'] ?? null);
$rpTo = $rpClean($_GET['to'] ?? null);
if (isset($rpPresets[$rpPreset])) {
    [, $rpFrom, $rpTo] = $rpPresets[$rpPreset];
} else {
    $rpPreset = '';
}
if ($rpFrom === null && $rpTo === null) {
    $rpPreset = 'this_year';
    [, $rpFrom, $rpTo] = $rpPresets['this_year'];
}
$rpFrom ??= $rpTo;
$rpTo ??= $rpFrom;
if ($rpFrom > $rpTo) {
    [$rpFrom, $rpTo] = [$rpTo, $rpFrom];
}
// A report that runs over years of data must not be a way to freeze the server
if (strtotime($rpTo) - strtotime($rpFrom) > 86400 * 366 * 5) {
    $rpFrom = date('Y-m-d', strtotime($rpTo . ' -5 years'));
}

$rpLocations = (new LocationService($pdo))->getLocations($rpTenantId, true);
$rpLocationId = trim((string) ($_GET['location'] ?? ''));
if ($rpLocationId !== '' && !in_array($rpLocationId, array_column($rpLocations, 'id'), true)) {
    $rpLocationId = '';
}
$rpUseLocation = count($rpLocations) > 1 && $rpCatalogue[$rpKey][3];

$rpReport = $rpService->build($rpKey, $rpTenantId, $rpFrom, $rpTo, $rpUseLocation && $rpLocationId !== '' ? $rpLocationId : null);

$rpQueryString = http_build_query(array_filter([
    'report'   => $rpKey,
    'preset'   => $rpPreset,
    'from'     => $rpPreset === '' ? $rpFrom : null,
    'to'       => $rpPreset === '' ? $rpTo : null,
    'location' => $rpLocationId,
], static fn($v) => $v !== null && $v !== ''));
