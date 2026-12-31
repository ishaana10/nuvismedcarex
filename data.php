<?php
/**
 * Administration → Import & export: bring patients in from another system's CSV (Cliniko and similar),
 * and take patients, invoices, payments and appointments out. Clinic administrators only.
 */
use ClinicFlow\Services\DataExport;
use ClinicFlow\Services\FileUploadService;
use ClinicFlow\Services\ImportStaging;
use ClinicFlow\Services\PatientCsvImport;

$pageTitle = "Import & export - Medix";
$activePage = "data";
include __DIR__ . '/includes/header.php';

$tenantId = \ClinicFlow\Shared\TenantContext::getTenantId();
$csrf = htmlspecialchars(getCsrfToken());
$importer = new PatientCsvImport($pdo, $tenantId);

$state = is_array($_SESSION['data_import'] ?? null) ? $_SESSION['data_import'] : [];
$step = (string) ($_GET['step'] ?? '');
$batchId = (string) ($_GET['batch'] ?? '');
$batch = $batchId !== '' ? $importer->batch($batchId) : null;

// Read the staged file again for the mapping and preview steps
$file = null;
if ($batch === null && in_array($step, ['map', 'preview'], true)) {
    $staging = new ImportStaging((new FileUploadService($pdo))->uploadBasePath(), $tenantId);
    $path = isset($state['token']) ? $staging->path((string) $state['token']) : null;
    if ($path !== null) {
        try {
            $file = PatientCsvImport::parseFile($path);
        } catch (\RuntimeException $e) {
            $file = null;
        }
    }
    if ($file === null) {
        unset($_SESSION['data_import']);
        $step = '';
    }
}
if ($file !== null) {
    $mapping = PatientCsvImport::cleanMapping((array) ($state['mapping'] ?? []), count($file['headers']));
    $mode = (string) ($state['mode'] ?? PatientCsvImport::MODE_SKIP);
    if ($step === 'preview' && PatientCsvImport::missingRequired($mapping)) {
        $step = 'map';
    }
}

$fieldLabel = static fn(string $f): string => PatientCsvImport::UPDATABLE[$f] ?? PatientCsvImport::FIELDS[$f] ?? $f;
$badge = [
    'create' => ['Add', 'bg-emerald-50 text-emerald-800 border-emerald-200'],
    'update' => ['Update', 'bg-blue-50 text-blue-800 border-blue-200'],
    'skip'   => ['Skip', 'bg-slate-100 text-slate-700 border-slate-200'],
    'error'  => ['Problem', 'bg-red-50 text-red-800 border-red-200'],
];
$maxRows = PatientCsvImport::MAX_ROWS;
?>

<div class="mb-4">
    <h1 class="nx-page-title">Administration</h1>
    <p class="nx-page-sub">Staff accounts, what each role can do, clinic details and printed documents</p>
</div>
<?php $adminSection = 'data'; include __DIR__ . '/includes/admin_nav.php'; ?>

<div class="mb-6">
    <h2 class="text-base font-semibold text-slate-900">Import &amp; export</h2>
    <p class="text-[13px] text-slate-500 mt-0.5 max-w-2xl">
        Move patients in from another system, or take a copy of your records out. Only clinic administrators can see this page.
    </p>
</div>

<?php if ($batch !== null):
    $skippedN = (int) $batch['skipped_count']; ?>
<section class="bg-white border border-slate-200 rounded-2xl shadow-2xs p-5 mb-6" aria-labelledby="done-h">
    <h3 id="done-h" class="text-[15px] font-semibold text-slate-900">Import finished</h3>
    <p class="text-[12px] text-slate-500 mt-0.5">
        <?= htmlspecialchars((string) $batch['filename']) ?>, by <?= htmlspecialchars((string) $batch['user_name']) ?>, <?= htmlspecialchars((string) $batch['created_at']) ?>
    </p>
    <dl class="grid grid-cols-2 lg:grid-cols-4 gap-3 mt-4">
        <div class="rounded-xl bg-slate-50 border border-slate-200 p-3"><dt class="text-[11px] uppercase tracking-wide text-slate-500">Rows in file</dt><dd class="text-xl font-semibold text-slate-900"><?= (int) $batch['total_rows'] ?></dd></div>
        <div class="rounded-xl bg-emerald-50 border border-emerald-200 p-3"><dt class="text-[11px] uppercase tracking-wide text-emerald-800">Patients added</dt><dd class="text-xl font-semibold text-emerald-900"><?= (int) $batch['created_count'] ?></dd></div>
        <div class="rounded-xl bg-blue-50 border border-blue-200 p-3"><dt class="text-[11px] uppercase tracking-wide text-blue-800">Patients updated</dt><dd class="text-xl font-semibold text-blue-900"><?= (int) $batch['updated_count'] ?></dd></div>
        <div class="rounded-xl bg-amber-50 border border-amber-200 p-3"><dt class="text-[11px] uppercase tracking-wide text-amber-800">Rows skipped</dt><dd class="text-xl font-semibold text-amber-900"><?= $skippedN ?></dd></div>
    </dl>
    <div class="flex flex-wrap items-center gap-2 mt-4">
        <?php if ($skippedN > 0): ?>
            <a href="actions/data_import_skipped.php?batch=<?= urlencode((string) $batch['id']) ?>" class="btn-primary">
                <span class="material-symbols-outlined text-[18px]">download</span><span>Download skipped rows</span>
            </a>
        <?php endif; ?>
        <a href="patients.php" class="btn-secondary"><span>See the patient list</span></a>
        <a href="data.php" class="btn-secondary"><span>Import another file</span></a>
    </div>
    <?php if ($skippedN > 0): ?>
        <p class="text-[12px] text-slate-500 mt-3">The skipped-rows file lists each row with the reason it was left out. Fix the rows, then import that file again.</p>
    <?php endif; ?>
</section>

<?php elseif ($file !== null && $step === 'map'):
    $samples = [];
    foreach ($file['headers'] as $i => $h) {
        $vals = [];
        foreach ($file['rows'] as $r) {
            if (($r[$i] ?? '') !== '') $vals[] = $r[$i];
            if (count($vals) >= 3) break;
        }
        $samples[$i] = $vals;
    } ?>
<section class="bg-white border border-slate-200 rounded-2xl shadow-2xs p-5 mb-6" aria-labelledby="map-h">
    <h3 id="map-h" class="text-[15px] font-semibold text-slate-900">Step 2 of 3: match the columns</h3>
    <p class="text-[13px] text-slate-500 mt-0.5 max-w-2xl">
        <?= htmlspecialchars((string) ($state['filename'] ?? 'Your file')) ?> has <?= count($file['rows']) ?> patient<?= count($file['rows']) === 1 ? '' : 's' ?>.
        We matched the columns we recognised. Check them, and choose a field for any that are blank.
        First name, last name and date of birth are needed.
    </p>
    <form action="actions/data_import.php" method="POST" class="mt-4">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <input type="hidden" name="action" value="map">
        <div class="overflow-x-auto border border-slate-200 rounded-xl">
            <table class="w-full text-[13px]" data-nx-stack="on">
                <thead class="bg-slate-50 text-[11px] uppercase tracking-wide text-slate-500">
                    <tr>
                        <th class="text-left font-semibold px-3 py-2">Column in your file</th>
                        <th class="text-left font-semibold px-3 py-2">Examples</th>
                        <th class="text-left font-semibold px-3 py-2">Put it in</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                <?php foreach ($file['headers'] as $i => $h): ?>
                    <tr>
                        <td class="px-3 py-2 font-medium text-slate-800 break-words"><?= htmlspecialchars($h !== '' ? $h : '(no name)') ?></td>
                        <td class="px-3 py-2 text-slate-500 break-words"><?= htmlspecialchars(implode(' | ', array_map(static fn($v) => mb_strimwidth((string) $v, 0, 30, '...'), $samples[$i]))) ?></td>
                        <td class="px-3 py-2">
                            <label class="sr-only" for="map-<?= (int) $i ?>">Field for the column <?= htmlspecialchars($h) ?></label>
                            <select id="map-<?= (int) $i ?>" name="map[<?= (int) $i ?>]" class="form-select w-full">
                                <option value="">Do not import</option>
                                <?php foreach (PatientCsvImport::FIELDS as $key => $label): ?>
                                    <option value="<?= htmlspecialchars($key) ?>" <?= ($mapping[$i] ?? '') === $key ? 'selected' : '' ?>><?= htmlspecialchars($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="text-[12px] text-slate-500 mt-2">Address, city, state and postcode are joined into one address. Mobile is used as the phone number, or Phone when there is no mobile.</p>

        <fieldset class="mt-5">
            <legend class="form-label">If a patient is already in this clinic</legend>
            <p class="text-[12px] text-slate-500 mb-2">A patient is the same person when the ID number matches, or the first name, last name and date of birth match.</p>
            <label class="flex items-start gap-2 text-[13px] text-slate-800 mb-2 cursor-pointer">
                <input type="radio" name="mode" value="skip" class="mt-1" <?= $mode !== 'update' ? 'checked' : '' ?>>
                <span><strong>Skip them.</strong> Leave the existing patient exactly as it is.</span>
            </label>
            <label class="flex items-start gap-2 text-[13px] text-slate-800 cursor-pointer">
                <input type="radio" name="mode" value="update" class="mt-1" <?= $mode === 'update' ? 'checked' : '' ?>>
                <span><strong>Fill in what is missing.</strong> Blank details on the existing chart are filled from the file. Anything already on the chart is kept, never replaced.</span>
            </label>
        </fieldset>

        <div class="flex flex-wrap items-center gap-2 mt-5">
            <button type="submit" class="btn-primary"><span>Preview the import</span></button>
            <button type="submit" name="action" value="cancel" formnovalidate class="btn-secondary"><span>Cancel and remove the file</span></button>
        </div>
    </form>
</section>

<?php elseif ($file !== null && $step === 'preview'):
    $pv = $importer->preview($file['headers'], $file['rows'], $mapping, $mode);
    $c = $pv['counts'];
    $will = $c['create'] + $c['update']; ?>
<section class="bg-white border border-slate-200 rounded-2xl shadow-2xs p-5 mb-6" aria-labelledby="pv-h">
    <h3 id="pv-h" class="text-[15px] font-semibold text-slate-900">Step 3 of 3: check, then import</h3>
    <p class="text-[13px] text-slate-500 mt-0.5 max-w-2xl">
        Nothing has been saved yet. Below are the first <?= (int) $pv['shown'] ?> of <?= (int) $pv['total'] ?> rows.
        Rows with a problem are skipped, and you can download them afterwards.
    </p>
    <dl class="grid grid-cols-2 lg:grid-cols-4 gap-3 mt-4">
        <div class="rounded-xl bg-emerald-50 border border-emerald-200 p-3"><dt class="text-[11px] uppercase tracking-wide text-emerald-800">Will be added</dt><dd class="text-xl font-semibold text-emerald-900"><?= (int) $c['create'] ?></dd></div>
        <div class="rounded-xl bg-blue-50 border border-blue-200 p-3"><dt class="text-[11px] uppercase tracking-wide text-blue-800">Will be updated</dt><dd class="text-xl font-semibold text-blue-900"><?= (int) $c['update'] ?></dd></div>
        <div class="rounded-xl bg-slate-50 border border-slate-200 p-3"><dt class="text-[11px] uppercase tracking-wide text-slate-600">Already on file</dt><dd class="text-xl font-semibold text-slate-900"><?= (int) $c['skip'] ?></dd></div>
        <div class="rounded-xl bg-red-50 border border-red-200 p-3"><dt class="text-[11px] uppercase tracking-wide text-red-800">Rows with problems</dt><dd class="text-xl font-semibold text-red-900"><?= (int) $c['error'] ?></dd></div>
    </dl>

    <div class="overflow-x-auto border border-slate-200 rounded-xl mt-4">
        <table class="w-full text-[13px]" data-nx-stack="on">
            <thead class="bg-slate-50 text-[11px] uppercase tracking-wide text-slate-500">
                <tr>
                    <th class="text-left font-semibold px-3 py-2">Row</th>
                    <th class="text-left font-semibold px-3 py-2">Patient</th>
                    <th class="text-left font-semibold px-3 py-2">Date of birth</th>
                    <th class="text-left font-semibold px-3 py-2">What will happen</th>
                    <th class="text-left font-semibold px-3 py-2">Details</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
            <?php foreach ($pv['rows'] as $r): [$bl, $bc] = $badge[$r['action']]; ?>
                <tr>
                    <td class="px-3 py-2 text-slate-500"><?= (int) $r['row'] ?></td>
                    <td class="px-3 py-2 font-medium text-slate-800 break-words"><?= htmlspecialchars($r['name'] !== '' ? $r['name'] : '(no name)') ?></td>
                    <td class="px-3 py-2 text-slate-600"><?= htmlspecialchars((string) ($r['record']['dob'] ?? '')) ?></td>
                    <td class="px-3 py-2"><span class="inline-flex items-center px-2 py-0.5 rounded-full border text-[11px] font-semibold <?= $bc ?>"><?= $bl ?></span></td>
                    <td class="px-3 py-2 text-slate-600 break-words">
                        <?php if ($r['reason'] !== ''): ?><div><?= htmlspecialchars($r['reason']) ?></div><?php endif; ?>
                        <?php if ($r['action'] === 'update'): ?>
                            <div>Matched <?= htmlspecialchars($r['match']['mrn'] . ' ' . $r['match']['name']) ?> by <?= htmlspecialchars($r['match']['by']) ?>.</div>
                            <?php if ($r['filled'] || !empty($r['newIds'])): ?>
                                <div class="text-emerald-800">Will fill in: <?= htmlspecialchars(implode(', ', array_merge(array_map($fieldLabel, $r['filled']), !empty($r['newIds']) ? ['ID number'] : []))) ?>.</div>
                            <?php endif; ?>
                            <?php if ($r['kept']): ?>
                                <div class="text-slate-500">Kept as it is on the chart: <?= htmlspecialchars(implode(', ', array_map($fieldLabel, $r['kept']))) ?>.</div>
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php foreach ($r['warnings'] as $w): ?><div class="text-amber-800"><?= htmlspecialchars($w) ?></div><?php endforeach; ?>
                        <?php if ($r['action'] === 'create' && !$r['warnings']): ?><div class="text-slate-400">New patient number will be issued.</div><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div class="flex flex-wrap items-center gap-2 mt-5">
        <form action="actions/data_import.php" method="POST">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="commit">
            <button type="submit" class="btn-primary" <?= $will === 0 ? 'disabled' : '' ?>>
                <span class="material-symbols-outlined text-[18px]">upload_file</span>
                <span>Import <?= $will ?> patient<?= $will === 1 ? '' : 's' ?></span>
            </button>
        </form>
        <a href="data.php?step=map" class="btn-secondary"><span>Change the columns</span></a>
        <form action="actions/data_import.php" method="POST">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="action" value="cancel">
            <button type="submit" class="btn-secondary"><span>Cancel and remove the file</span></button>
        </form>
    </div>
</section>

<?php else: ?>
<section class="bg-white border border-slate-200 rounded-2xl shadow-2xs p-5 mb-6" aria-labelledby="imp-h">
    <h3 id="imp-h" class="text-[15px] font-semibold text-slate-900">Import patients from a CSV file</h3>
    <p class="text-[13px] text-slate-500 mt-0.5 max-w-2xl">
        Works with patient exports from Cliniko and most other systems. You will check the columns and see a preview before anything is saved.
        Up to <?= number_format($maxRows) ?> patients per file. Each new patient gets the next patient number, just as if you had registered them.
    </p>
    <form action="actions/data_import.php" method="POST" enctype="multipart/form-data" class="mt-4 flex flex-col sm:flex-row sm:items-end gap-3">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <input type="hidden" name="action" value="upload">
        <div class="flex-1 min-w-0">
            <label class="form-label" for="import-file">CSV file</label>
            <input id="import-file" type="file" name="csv" accept=".csv,text/csv" required class="block w-full text-[13px]">
        </div>
        <button type="submit" class="btn-primary"><span class="material-symbols-outlined text-[18px]">upload</span><span>Upload and continue</span></button>
    </form>
    <p class="text-[12px] text-slate-500 mt-3">
        Not sure how the file should look?
        <a href="actions/data_export.php?type=template" class="text-blue-700 hover:underline">Download a sample CSV</a>.
        Dates can be written 25/12/1980, 1980-12-25 or 25 Dec 1980. When a date could be read two ways, the day comes first.
    </p>
</section>
<?php endif; ?>

<section class="bg-white border border-slate-200 rounded-2xl shadow-2xs p-5 mb-6" aria-labelledby="exp-h">
    <h3 id="exp-h" class="text-[15px] font-semibold text-slate-900">Export your records</h3>
    <p class="text-[13px] text-slate-500 mt-0.5 max-w-2xl">
        Download a CSV that opens in Excel or Google Sheets. Every download is recorded in the audit log.
        Visit notes and other clinical note text are never included.
    </p>
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-3 mt-4">
        <?php foreach (DataExport::TYPES as $key => $t): ?>
            <form action="actions/data_export.php" method="GET" class="rounded-xl border border-slate-200 p-4">
                <input type="hidden" name="type" value="<?= htmlspecialchars($key) ?>">
                <h4 class="text-[14px] font-semibold text-slate-900"><?= htmlspecialchars($t['label']) ?></h4>
                <?php if ($t['filter']): ?>
                    <div class="flex flex-wrap items-end gap-3 mt-2">
                        <div>
                            <label class="form-label" for="from-<?= $key ?>">From</label>
                            <input id="from-<?= $key ?>" type="date" name="from" class="form-input">
                        </div>
                        <div>
                            <label class="form-label" for="to-<?= $key ?>">To</label>
                            <input id="to-<?= $key ?>" type="date" name="to" class="form-input">
                        </div>
                    </div>
                    <p class="text-[11px] text-slate-500 mt-1">Leave both blank to export everything.</p>
                <?php else: ?>
                    <p class="text-[12px] text-slate-500 mt-1">Every patient in this clinic, with their ID numbers.</p>
                <?php endif; ?>
                <button type="submit" class="btn-secondary mt-3"><span class="material-symbols-outlined text-[18px]">download</span><span>Download <?= htmlspecialchars(strtolower(explode(' (', $t['label'])[0])) ?> CSV</span></button>
            </form>
        <?php endforeach; ?>
    </div>
</section>

<?php $recent = $importer->recentBatches(10); if ($recent): ?>
<section class="bg-white border border-slate-200 rounded-2xl shadow-2xs p-5 mb-6" aria-labelledby="hist-h">
    <h3 id="hist-h" class="text-[15px] font-semibold text-slate-900">Recent imports</h3>
    <div class="overflow-x-auto border border-slate-200 rounded-xl mt-3">
        <table class="w-full text-[13px]" data-nx-stack="on">
            <thead class="bg-slate-50 text-[11px] uppercase tracking-wide text-slate-500">
                <tr>
                    <th class="text-left font-semibold px-3 py-2">When</th>
                    <th class="text-left font-semibold px-3 py-2">File</th>
                    <th class="text-left font-semibold px-3 py-2">By</th>
                    <th class="text-left font-semibold px-3 py-2">Added</th>
                    <th class="text-left font-semibold px-3 py-2">Updated</th>
                    <th class="text-left font-semibold px-3 py-2">Skipped</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
            <?php foreach ($recent as $b): ?>
                <tr>
                    <td class="px-3 py-2 text-slate-600"><?= htmlspecialchars((string) $b['created_at']) ?></td>
                    <td class="px-3 py-2 break-words"><a class="text-blue-700 hover:underline" href="data.php?batch=<?= urlencode((string) $b['id']) ?>"><?= htmlspecialchars((string) $b['filename']) ?></a></td>
                    <td class="px-3 py-2 text-slate-600"><?= htmlspecialchars((string) $b['user_name']) ?></td>
                    <td class="px-3 py-2"><?= (int) $b['created_count'] ?></td>
                    <td class="px-3 py-2"><?= (int) $b['updated_count'] ?></td>
                    <td class="px-3 py-2">
                        <?= (int) $b['skipped_count'] ?>
                        <?php if ((int) $b['skipped_count'] > 0): ?>
                            <a class="text-blue-700 hover:underline ml-1" href="actions/data_import_skipped.php?batch=<?= urlencode((string) $b['id']) ?>" aria-label="Download the skipped rows from <?= htmlspecialchars((string) $b['filename']) ?>">download</a>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
