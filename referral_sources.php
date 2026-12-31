<?php
/**
 * Referral sources: where new patients heard about the clinic. A report of
 * patients registered in a date range by source (with CSV), and the clinic's
 * own list of sources.
 */
use ClinicFlow\Services\ReferralSources;

$pageTitle = "Referral sources - Medix";
$activePage = "referral-sources";
include __DIR__ . '/includes/header.php';

$tenantId = \ClinicFlow\Shared\TenantContext::getTenantId();
$svc = new ReferralSources($pdo, $tenantId);
$canManage = nxCan('settings', 'edit');
$csrf = htmlspecialchars(getCsrfToken());
$e = static fn($v) => htmlspecialchars((string) $v);

$sources = $svc->all();
[$from, $to] = ReferralSources::dateRange($_GET['from'] ?? null, $_GET['to'] ?? null);
$sourceId = trim((string) ($_GET['source'] ?? ''));
if ($sourceId !== '' && !in_array($sourceId, array_column($sources, 'id'), true)) {
    $sourceId = '';
}
$report = $svc->report($from, $to, $sourceId);
$query = http_build_query(array_filter(['from' => $from, 'to' => $to, 'source' => $sourceId], static fn($v) => $v !== ''));
?>

<div class="mb-4">
    <h1 class="nx-page-title">Referral sources</h1>
    <p class="nx-page-sub">Where new patients heard about <?= $e(nxClinicName()) ?></p>
</div>

<form method="GET" action="referral_sources.php" class="bg-white border border-slate-200 rounded-2xl shadow-2xs p-4 mb-4 flex flex-wrap items-end gap-3">
    <div>
        <label class="form-label" for="r-from">Registered from</label>
        <input id="r-from" type="date" name="from" value="<?= $e($from) ?>" class="form-input w-full">
    </div>
    <div>
        <label class="form-label" for="r-to">to</label>
        <input id="r-to" type="date" name="to" value="<?= $e($to) ?>" class="form-input w-full">
    </div>
    <div>
        <label class="form-label" for="r-source">Source</label>
        <select id="r-source" name="source" class="form-select w-full">
            <option value="">All sources</option>
            <?php foreach ($sources as $s): ?>
                <option value="<?= $e($s['id']) ?>" <?= $sourceId === $s['id'] ? 'selected' : '' ?>><?= $e($s['name']) ?><?= $s['is_active'] ? '' : ' (retired)' ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <button type="submit" class="btn-primary">Show report</button>
    <a href="actions/referral_report_export.php?<?= $e($query) ?>" class="btn-secondary">
        <span class="material-symbols-outlined text-[18px]">download</span>
        <span>Download CSV</span>
    </a>
</form>

<section class="bg-white border border-slate-200 rounded-2xl shadow-2xs overflow-hidden mb-6" aria-labelledby="by-source">
    <div class="px-4 py-3 border-b border-slate-200 flex flex-wrap items-baseline justify-between gap-2">
        <h2 id="by-source" class="text-base font-semibold text-slate-900">Patients by source</h2>
        <p class="text-[13px] text-slate-500"><?= (int) $report['total'] ?> patient<?= $report['total'] === 1 ? '' : 's' ?> registered <?= $e($from) ?> to <?= $e($to) ?></p>
    </div>
    <table class="w-full text-[13px]" data-nx-stack="on">
        <thead>
            <tr class="text-left text-[11px] uppercase tracking-wide text-slate-500 bg-slate-50 border-b border-slate-200">
                <th class="px-4 py-2.5 font-semibold">Source</th>
                <th class="px-4 py-2.5 font-semibold">Patients</th>
                <th class="px-4 py-2.5 font-semibold">Share</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
        <?php if (!$report['summary']): ?>
            <tr><td colspan="3" class="px-4 py-6 text-center text-slate-500">No patients were registered in this period.</td></tr>
        <?php endif; ?>
        <?php foreach ($report['summary'] as $s): ?>
            <tr>
                <td class="px-4 py-2.5 font-medium text-slate-900" data-label="Source"><?= $e($s['source']) ?></td>
                <td class="px-4 py-2.5" data-label="Patients"><?= (int) $s['patients'] ?></td>
                <td class="px-4 py-2.5" data-label="Share"><?= $report['total'] > 0 ? round($s['patients'] * 100 / $report['total']) : 0 ?>%</td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</section>

<?php if ($report['rows']): ?>
<section class="bg-white border border-slate-200 rounded-2xl shadow-2xs overflow-hidden mb-6" aria-labelledby="patient-list">
    <div class="px-4 py-3 border-b border-slate-200">
        <h2 id="patient-list" class="text-base font-semibold text-slate-900">Patients in this report</h2>
    </div>
    <table class="w-full text-[13px]" data-nx-stack="on">
        <thead>
            <tr class="text-left text-[11px] uppercase tracking-wide text-slate-500 bg-slate-50 border-b border-slate-200">
                <th class="px-4 py-2.5 font-semibold">Patient</th>
                <th class="px-4 py-2.5 font-semibold">MRN</th>
                <th class="px-4 py-2.5 font-semibold">Registered</th>
                <th class="px-4 py-2.5 font-semibold">Source</th>
                <th class="px-4 py-2.5 font-semibold">Referred by</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
        <?php foreach ($report['rows'] as $r): ?>
            <tr>
                <td class="px-4 py-2.5 font-medium text-slate-900" data-label="Patient"><?= nxChartLink($r['patient_id'], 'text-blue-700 hover:underline') . $e($r['patient']) . nxChartLinkEnd() ?></td>
                <td class="px-4 py-2.5 font-mono text-[12px]" data-label="MRN"><?= $e($r['mrn']) ?></td>
                <td class="px-4 py-2.5" data-label="Registered"><?= $e($r['registered']) ?></td>
                <td class="px-4 py-2.5" data-label="Source"><?= $e($r['source']) ?></td>
                <td class="px-4 py-2.5" data-label="Referred by"><?= $e($r['contact']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</section>
<?php endif; ?>

<section id="manage" class="bg-white border border-slate-200 rounded-2xl shadow-2xs p-4" aria-labelledby="manage-title">
    <h2 id="manage-title" class="text-base font-semibold text-slate-900">The list of sources</h2>
    <p class="text-[13px] text-slate-500 mt-0.5 mb-3 max-w-2xl">These are the choices offered under "Referred by" when a patient is registered or edited. A retired source is no longer offered, but patients who chose it keep it.</p>

    <?php if (!$canManage): ?>
        <p class="mb-3 text-[12px] text-slate-600 bg-slate-100 border border-slate-200 rounded-xl px-3 py-2">You can see this list but not change it. Ask an administrator for "Clinic settings: Edit".</p>
    <?php endif; ?>

    <ul class="divide-y divide-slate-100 mb-4">
        <?php foreach ($sources as $s): ?>
            <li class="py-2.5 flex flex-wrap items-center gap-2">
                <?php if ($canManage): ?>
                <form action="actions/referral_source_save.php" method="POST" class="flex flex-1 items-center gap-2 min-w-[14rem]">
                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                    <input type="hidden" name="action" value="rename">
                    <input type="hidden" name="source_id" value="<?= $e($s['id']) ?>">
                    <label class="sr-only" for="src-<?= $e($s['id']) ?>">Name of this source</label>
                    <input id="src-<?= $e($s['id']) ?>" type="text" name="name" value="<?= $e($s['name']) ?>" maxlength="120" class="form-input flex-1 <?= $s['is_active'] ? '' : 'text-slate-400' ?>">
                    <button type="submit" class="btn-secondary">Rename</button>
                </form>
                <form action="actions/referral_source_save.php" method="POST">
                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                    <input type="hidden" name="action" value="<?= $s['is_active'] ? 'retire' : 'restore' ?>">
                    <input type="hidden" name="source_id" value="<?= $e($s['id']) ?>">
                    <button type="submit" class="btn-secondary"><?= $s['is_active'] ? 'Retire ' : 'Bring back ' ?><span class="sr-only"><?= $e($s['name']) ?></span></button>
                </form>
                <?php else: ?>
                    <span class="flex-1 text-[13px] <?= $s['is_active'] ? 'text-slate-900' : 'text-slate-400' ?>"><?= $e($s['name']) ?><?= $s['is_active'] ? '' : ' (retired)' ?></span>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>

    <?php if ($canManage): ?>
    <form action="actions/referral_source_save.php" method="POST" class="flex flex-wrap items-end gap-2">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <input type="hidden" name="action" value="add">
        <div class="flex-1 min-w-[14rem]">
            <label class="form-label" for="new-source">Add a source</label>
            <input id="new-source" type="text" name="name" required maxlength="120" class="form-input w-full" placeholder="e.g. Church group">
        </div>
        <button type="submit" class="btn-primary">Add source</button>
    </form>
    <?php endif; ?>
</section>

<?php include __DIR__ . '/includes/footer.php'; ?>
