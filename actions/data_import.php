<?php
/**
 * Patient CSV import: upload, choose which column is which, preview, then import.
 * Clinic administrators only. Each step is a POST with the page's CSRF token.
 */
require_once __DIR__ . '/../core/SessionBootstrap.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security.php';

use ClinicFlow\Services\FileUploadService;
use ClinicFlow\Services\ImportStaging;
use ClinicFlow\Services\PatientCsvImport;
use ClinicFlow\Shared\TenantContext;

requireAuth();
requireAccess('users', 'full');

$back = '../data.php';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header("Location: {$back}");
    exit;
}
validateCsrfRequest();

$pdo = getDB();
$tenantId = TenantContext::getTenantId();
$uploads = new FileUploadService($pdo);
$staging = new ImportStaging($uploads->uploadBasePath(), $tenantId);
$action = (string) ($_POST['action'] ?? '');
$state = is_array($_SESSION['data_import'] ?? null) ? $_SESSION['data_import'] : [];

$fail = static function (string $message, string $to = '../data.php'): never {
    setToast('Import', $message, 'error');
    header("Location: {$to}");
    exit;
};

/** The staged file, read again; sends the user back to the start if it is gone or unreadable. */
$load = static function () use ($staging, $state, $fail): array {
    $path = isset($state['token']) ? $staging->path((string) $state['token']) : null;
    if ($path === null) {
        unset($_SESSION['data_import']);
        $fail('That upload has expired. Choose the file again.');
    }
    try {
        return PatientCsvImport::parseFile($path);
    } catch (\RuntimeException $e) {
        $fail($e->getMessage());
    }
};

if ($action === 'upload') {
    if (empty($_FILES['csv']) || !is_array($_FILES['csv'])) {
        $fail('Choose a CSV file to import.');
    }
    try {
        $uploads->validateUpload($_FILES['csv'], ['csv', 'txt']);
        $parsed = PatientCsvImport::parseFile((string) $_FILES['csv']['tmp_name']);
        $token = $staging->stage((string) $_FILES['csv']['tmp_name']);
    } catch (\RuntimeException $e) {
        $fail($e->getMessage());
    }
    if (!empty($state['token'])) $staging->delete((string) $state['token']);
    $_SESSION['data_import'] = [
        'token' => $token,
        'filename' => mb_substr(basename((string) $_FILES['csv']['name']), 0, 200),
        'mapping' => PatientCsvImport::autoMap($parsed['headers']),
        'mode' => PatientCsvImport::MODE_SKIP,
    ];
    header('Location: ../data.php?step=map');
    exit;
}

if ($action === 'map') {
    $file = $load();
    $mapping = PatientCsvImport::cleanMapping((array) ($_POST['map'] ?? []), count($file['headers']));
    $mode = ($_POST['mode'] ?? '') === PatientCsvImport::MODE_UPDATE ? PatientCsvImport::MODE_UPDATE : PatientCsvImport::MODE_SKIP;
    $_SESSION['data_import']['mapping'] = $mapping;
    $_SESSION['data_import']['mode'] = $mode;
    $missing = PatientCsvImport::missingRequired($mapping);
    if ($missing) {
        $names = array_map(static fn($f) => PatientCsvImport::FIELDS[$f], $missing);
        $fail('Choose a column for: ' . implode(', ', $names) . '.', '../data.php?step=map');
    }
    header('Location: ../data.php?step=preview');
    exit;
}

if ($action === 'commit') {
    $file = $load();
    $mapping = PatientCsvImport::cleanMapping((array) ($state['mapping'] ?? []), count($file['headers']));
    if (PatientCsvImport::missingRequired($mapping)) {
        $fail('Choose the columns for first name, last name and date of birth first.', '../data.php?step=map');
    }
    try {
        $result = (new PatientCsvImport($pdo, $tenantId))->run(
            $file['headers'], $file['rows'], $mapping,
            (string) ($state['mode'] ?? PatientCsvImport::MODE_SKIP), (string) ($state['filename'] ?? 'import.csv')
        );
    } catch (\Throwable $e) {
        error_log('[data_import] ' . $e->getMessage());
        $fail('The import could not be completed. Nothing was changed. Try again, or contact support if it keeps happening.', '../data.php?step=preview');
    }
    $staging->delete((string) $state['token']);
    unset($_SESSION['data_import']);
    setToast('Import finished', $result['created'] . ' added, ' . $result['updated'] . ' updated, ' . $result['skipped'] . ' skipped.');
    header('Location: ../data.php?batch=' . urlencode($result['id']));
    exit;
}

if ($action === 'cancel') {
    if (!empty($state['token'])) $staging->delete((string) $state['token']);
    unset($_SESSION['data_import']);
    setToast('Import cancelled', 'Nothing was imported and the file has been removed.');
    header("Location: {$back}");
    exit;
}

$fail('That request was not recognised.');
