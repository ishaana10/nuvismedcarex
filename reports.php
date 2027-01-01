<?php
$pageTitle = "Reports - Medix";
$activePage = "reports";
include __DIR__ . '/includes/header.php';
require_once __DIR__ . '/includes/security.php';

$pdo = getDB();
require_once __DIR__ . '/includes/reports_query.php';

$cur = nxCurrencySymbol();
$rep = $rpReport;
$showDates = $rpCatalogue[$rpKey][2];

/** One cell for the screen. */
$fmt = static function ($value, string $type) use ($cur): string {
    if ($value === null || $value === '') {
        return '—';
    }
    return match ($type) {
        'money' => $cur . number_format((float) $value, 2),
        'int'   => number_format((float) $value),
        'date'  => nxDate((string) $value),
        'month' => date('M Y', strtotime($value . '-01')),
        default => (string) $value,
    };
};
?>

<div class="mb-6 flex flex-col lg:flex-row lg:items-center justify-between gap-4">
    <div>
        <h1 class="nx-page-title">Reports</h1>
        <p class="nx-page-sub">
            <?= htmlspecialchars($rep['title']) ?>
            <?php if ($showDates): ?>&middot; <?= htmlspecialchars(nxDate($rpFrom)) ?> to <?= htmlspecialchars(nxDate($rpTo)) ?><?php endif; ?>
        </p>
    </div>
    <div class="flex flex-wrap items-center gap-2">
        <a href="actions/report_export.php?<?= htmlspecialchars($rpQueryString) ?>" class="btn-secondary">
            <span class="material-symbols-outlined text-[18px]">table_view</span>
            <span>Download CSV</span>
        </a>
    </div>
</div>

<nav class="nx-report-tabs nx-tabs-scroll mb-4" aria-label="Choose a report">
    <?php foreach ($rpCatalogue as $key => $def): ?>
        <a href="reports.php?<?= htmlspecialchars(http_build_query(array_filter(['report' => $key, 'preset' => $rpPreset, 'from' => $rpPreset === '' ? $rpFrom : null, 'to' => $rpPreset === '' ? $rpTo : null, 'location' => $rpLocationId]))) ?>"
           class="nx-report-tab <?= $key === $rpKey ? 'is-on' : '' ?>" <?= $key === $rpKey ? 'aria-current="page"' : '' ?>>
            <?= htmlspecialchars($def[0]) ?>
        </a>
    <?php endforeach; ?>
</nav>

<form method="GET" action="reports.php" class="bg-white border border-slate-200 rounded-2xl p-4 mb-6 shadow-2xs space-y-4">
    <input type="hidden" name="report" value="<?= htmlspecialchars($rpKey) ?>">
    <?php if ($showDates): ?>
    <div class="flex flex-wrap items-center gap-1.5">
        <span class="text-[11px] font-semibold uppercase tracking-wide text-slate-500 mr-1">Period</span>
        <?php foreach ($rpPresets as $key => [$label, , ]): $on = $rpPreset === $key; ?>
            <a href="reports.php?<?= htmlspecialchars(http_build_query(array_filter(['report' => $rpKey, 'preset' => $key, 'location' => $rpLocationId]))) ?>"
               class="px-2.5 py-1 rounded-full text-[12px] font-medium border transition <?= $on ? 'bg-blue-700 text-white border-blue-700' : 'bg-white text-slate-600 border-slate-200 hover:border-slate-300' ?>">
                <?= htmlspecialchars($label) ?>
            </a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <div class="flex flex-wrap items-end gap-3 <?= $showDates ? 'pt-3 border-t border-slate-100' : '' ?>">
        <?php if ($showDates): ?>
        <div>
            <label class="form-label" for="rp-from">From</label>
            <input id="rp-from" type="date" name="from" value="<?= htmlspecialchars($rpFrom) ?>" class="form-input !py-2">
        </div>
        <div>
            <label class="form-label" for="rp-to">To</label>
            <input id="rp-to" type="date" name="to" value="<?= htmlspecialchars($rpTo) ?>" class="form-input !py-2">
        </div>
        <?php endif; ?>
        <?php if ($rpUseLocation): ?>
        <div>
            <label class="form-label" for="rp-location">Location</label>
            <select id="rp-location" name="location" class="form-select !py-2 min-w-[12rem]">
                <option value="">All locations</option>
                <?php foreach ($rpLocations as $loc): ?>
                    <option value="<?= htmlspecialchars($loc['id']) ?>" <?= $loc['id'] === $rpLocationId ? 'selected' : '' ?>><?= htmlspecialchars($loc['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <?php if ($showDates || $rpUseLocation): ?>
        <button type="submit" class="btn-primary"><span>Show report</span></button>
        <?php endif; ?>
    </div>
    <p class="text-[12px] text-slate-500"><?= htmlspecialchars($rep['note']) ?></p>
</form>

<div class="bg-white border border-slate-200 rounded-2xl shadow-2xs overflow-hidden">
    <table class="w-full text-left text-[13px]" data-nx-stack="on">
        <caption class="sr-only"><?= htmlspecialchars($rep['title']) ?></caption>
        <thead>
            <tr class="bg-slate-50 text-[11px] uppercase tracking-wide text-slate-500">
                <?php foreach ($rep['columns'] as $col): ?>
                    <th scope="col" class="py-2.5 px-3 font-semibold <?= in_array($col[2], ['money', 'int'], true) ? 'text-right' : '' ?>"><?= htmlspecialchars($col[1]) ?></th>
                <?php endforeach; ?>
            </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
            <?php if (empty($rep['rows'])): ?>
                <tr><td colspan="<?= count($rep['columns']) ?>" class="py-6 px-3 text-center text-slate-500 italic">Nothing to show for this period.</td></tr>
            <?php else: foreach ($rep['rows'] as $row): ?>
                <tr>
                    <?php foreach ($rep['columns'] as $col): $v = $row[$col[0]] ?? ''; ?>
                        <td class="py-2.5 px-3 <?= in_array($col[2], ['money', 'int'], true) ? 'text-right tabular-nums' : '' ?>">
                            <?php if ($col[0] === 'phone' && $v !== ''): ?>
                                <a href="tel:<?= htmlspecialchars(preg_replace('/[^0-9+]/', '', (string) $v)) ?>" class="text-blue-700 font-medium"><?= htmlspecialchars((string) $v) ?></a>
                            <?php else: ?>
                                <?= htmlspecialchars($fmt($v, $col[2])) ?>
                            <?php endif; ?>
                        </td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; endif; ?>
        </tbody>
        <?php if (!empty($rep['totals'])): ?>
        <tfoot>
            <tr class="bg-slate-50 font-bold">
                <?php foreach ($rep['columns'] as $col): $v = $rep['totals'][$col[0]] ?? ''; ?>
                    <td data-label="<?= htmlspecialchars($col[1]) ?>" class="py-2.5 px-3 <?= in_array($col[2], ['money', 'int'], true) ? 'text-right tabular-nums' : '' ?>">
                        <?= htmlspecialchars(($col[2] === 'month' || $col[2] === 'date' || $col[2] === 'text') ? (string) $v : $fmt($v, $col[2])) ?>
                    </td>
                <?php endforeach; ?>
            </tr>
        </tfoot>
        <?php endif; ?>
    </table>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
