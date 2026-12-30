<?php
/**
 * Day and week calendar for appointment.php (?view=day|week&date=Y-m-d[&doctor_id=...]).
 *
 *  Day:  one column per clinician.  Week: one column per day for one clinician.
 *  Click an empty slot to open the booking form filled in. Blocks are coloured by visit type.
 *  Below 768px the grid is replaced by a plain vertical list (same information, same links).
 *
 * Expects: $pdo, $tenantId, $doctorsList, $view, $activeTypes (from appointment.php).
 */
use ClinicFlow\Services\AppointmentService;
use ClinicFlow\Services\CalendarGrid;
use ClinicFlow\Services\DoctorBlockService;

$calDateRaw = (string) ($_GET['date'] ?? '');
$calDate = (preg_match('/^\d{4}-\d{2}-\d{2}$/', $calDateRaw) && strtotime($calDateRaw) !== false) ? $calDateRaw : date('Y-m-d');
$today = date('Y-m-d');
$canBook = nxCan('appointments', 'edit');
$csrfCal = htmlspecialchars(getCsrfToken());

// Clinicians shown (day view: all; week view: the one chosen)
$docById = [];
foreach ($doctorsList as $d) { $docById[(string) $d['id']] = $d; }
$weekDocId = (string) ($_GET['doctor_id'] ?? '');
if (!isset($docById[$weekDocId])) {
    $weekDocId = isset($docById[$currentDoctor['id'] ?? '']) ? (string) $currentDoctor['id'] : (string) (array_key_first($docById) ?? '');
}

if ($view === 'week') {
    $rangeStart = CalendarGrid::weekStart($calDate);
    $days = [];
    for ($i = 0; $i < 7; $i++) { $days[] = date('Y-m-d', strtotime("$rangeStart +$i days")); }
    $rangeEnd = $days[6];
    $columns = array_map(static fn(string $d): array => ['key' => $d, 'label' => date('D j M', strtotime($d)), 'sub' => '', 'date' => $d, 'doctor' => $weekDocId], $days);
    $items = $weekDocId !== '' ? CalendarGrid::itemsFor($pdo, $tenantId, $rangeStart, $rangeEnd, $weekDocId) : [];
    $colOf = static fn(array $it): ?string => $it['date'];
    $prev = date('Y-m-d', strtotime("$rangeStart -7 days"));
    $next = date('Y-m-d', strtotime("$rangeStart +7 days"));
    $title = date('j M', strtotime($rangeStart)) . ' to ' . date('j M Y', strtotime($rangeEnd));
} else {
    $rangeStart = $rangeEnd = $calDate;
    $columns = array_map(static fn(array $d): array => ['key' => (string) $d['id'], 'label' => (string) ($d['name'] ?? 'Clinician'), 'sub' => (string) ($d['specialty'] ?? ''), 'date' => $calDate, 'doctor' => (string) $d['id']], $doctorsList);
    $items = CalendarGrid::itemsFor($pdo, $tenantId, $calDate, $calDate);
    $colOf = static fn(array $it): ?string => (string) $it['doctor_id'];
    $prev = date('Y-m-d', strtotime("$calDate -1 day"));
    $next = date('Y-m-d', strtotime("$calDate +1 day"));
    $title = date('l j F Y', strtotime($calDate));
}
$colIndex = [];
foreach ($columns as $i => $c) { $colIndex[$c['key']] = $i + 2; }   // grid column 1 holds the times
$items = array_values(array_filter($items, static fn(array $it): bool => isset($colIndex[$colOf($it)])));
[$gs, $ge] = CalendarGrid::window($items);
$rows = CalendarGrid::rowCount($gs, $ge);
$nCols = max(1, count($columns));

$nav = static fn(string $date): string => 'appointment.php?' . http_build_query(array_filter(['view' => $view, 'date' => $date, 'doctor_id' => $view === 'week' ? $weekDocId : ''], static fn($v) => $v !== ''));
$bookUrl = static fn(string $date, string $doctor, ?int $minute = null): string => 'appointment.php?' . http_build_query(array_filter([
    'action' => 'book', 'date' => $date, 'doctor_id' => $doctor, 'time' => $minute === null ? null : AppointmentService::labelOfMinutes($minute),
], static fn($v) => $v !== null && $v !== ''));

$cssFor = static function (array $it) use ($colIndex, $colOf, $gs, $ge): string {
    $rs = max($gs, $it['start_min']);
    $re = min($ge, $it['start_min'] + $it['minutes']);
    $row = CalendarGrid::rowFor($rs, $gs);
    $span = CalendarGrid::spanFor(max(1, $re - $rs));
    $css = "grid-row: {$row} / span {$span}; grid-column: " . $colIndex[$colOf($it)] . ';';
    if ($it['kind'] === 'appointment') {
        $css .= " border-left-color: {$it['color']}; background-color: {$it['color']}26;";
    }
    return $css;
};

$byColumn = [];
foreach ($items as $it) { $byColumn[$colOf($it)][] = $it; }
$blocksList = (new DoctorBlockService($pdo))->upcoming($tenantId);
?>

<section aria-label="Calendar" class="space-y-4">
    <div class="flex flex-wrap items-center gap-2">
        <a href="<?= htmlspecialchars($nav($prev)) ?>" class="btn-secondary" aria-label="Previous <?= $view ?>"><span class="material-symbols-outlined text-base" aria-hidden="true">chevron_left</span></a>
        <a href="<?= htmlspecialchars($nav($today)) ?>" class="btn-secondary">Today</a>
        <a href="<?= htmlspecialchars($nav($next)) ?>" class="btn-secondary" aria-label="Next <?= $view ?>"><span class="material-symbols-outlined text-base" aria-hidden="true">chevron_right</span></a>
        <h2 class="text-base font-semibold text-slate-900 ml-1"><?= htmlspecialchars($title) ?></h2>
        <?php if ($view === 'week' && count($docById) > 1): ?>
            <form method="get" action="appointment.php" class="ml-auto flex items-center gap-2">
                <input type="hidden" name="view" value="week"><input type="hidden" name="date" value="<?= htmlspecialchars($calDate) ?>">
                <label for="cal-doc" class="text-xs font-semibold text-slate-600">Clinician</label>
                <select name="doctor_id" id="cal-doc" class="form-select">
                    <?php foreach ($docById as $id => $d): ?><option value="<?= htmlspecialchars($id) ?>"<?= $id === $weekDocId ? ' selected' : '' ?>><?= htmlspecialchars((string) $d['name']) ?></option><?php endforeach; ?>
                </select>
                <button type="submit" class="btn-secondary">Show</button>
            </form>
        <?php endif; ?>
    </div>

    <ul class="flex flex-wrap gap-3 text-[11px] text-slate-600" aria-label="Colour key">
        <?php foreach ($typeSvc->all($tenantId) as $t): if ((int) $t['is_active'] !== 1) continue; ?>
            <li class="inline-flex items-center gap-1.5"><span class="nx-cal-swatch" data-css="background-color: <?= htmlspecialchars($t['color']) ?>"></span><?= htmlspecialchars($t['name']) ?></li>
        <?php endforeach; ?>
        <li class="inline-flex items-center gap-1.5"><span class="nx-cal-swatch nx-cal-swatch-block"></span>Unavailable</li>
    </ul>

    <?php if (!$columns): ?>
        <p class="text-sm text-slate-600">No clinicians are set up yet.</p>
    <?php else: ?>

    <!-- Grid: tablets and larger -->
    <div class="nx-cal-desktop overflow-x-auto rounded-2xl border border-slate-200 bg-white">
        <div class="nx-cal" data-css="--cols: <?= $nCols ?>; --rows: <?= $rows ?>">
            <div class="nx-cal-head">
                <div class="nx-cal-corner"></div>
                <?php foreach ($columns as $c): ?>
                    <div class="nx-cal-colhead <?= $c['date'] === $today && $view === 'week' ? 'nx-cal-today' : '' ?>">
                        <?php if ($view === 'week'): ?>
                            <a href="<?= htmlspecialchars('appointment.php?view=day&date=' . $c['date']) ?>" class="hover:underline"><?= htmlspecialchars($c['label']) ?></a>
                        <?php else: ?>
                            <span class="block truncate"><?= htmlspecialchars($c['label']) ?></span><span class="block truncate text-[10px] font-normal text-slate-500"><?= htmlspecialchars($c['sub']) ?></span>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="nx-cal-body">
                <div class="nx-cal-cells">
                    <?php for ($r = 0; $r < $rows; $r++):
                        $min = $gs + $r * CalendarGrid::STEP; $hour = $min % 60 === 0; ?>
                        <div class="nx-cal-time <?= $hour ? 'nx-cal-hour' : '' ?>"><?= $min % 30 === 0 ? htmlspecialchars(AppointmentService::labelOfMinutes($min)) : '' ?></div>
                        <?php foreach ($columns as $c):
                            $past = $c['date'] < $today;
                            if ($canBook && !$past): ?>
                                <a class="nx-cal-slot <?= $hour ? 'nx-cal-hour' : '' ?>" href="<?= htmlspecialchars($bookUrl($c['date'], $c['doctor'], $min)) ?>"
                                   aria-label="Book <?= htmlspecialchars(AppointmentService::labelOfMinutes($min)) ?> on <?= htmlspecialchars(date('D j M', strtotime($c['date']))) ?><?= $view === 'day' ? ' with ' . htmlspecialchars($c['label']) : '' ?>"></a>
                            <?php else: ?>
                                <div class="nx-cal-slot nx-cal-slot-off <?= $hour ? 'nx-cal-hour' : '' ?>"></div>
                            <?php endif;
                        endforeach;
                    endfor; ?>
                </div>
                <div class="nx-cal-layer">
                    <?php foreach ($items as $it):
                        $href = $it['kind'] === 'appointment' && $canBook ? 'appointment.php?action=edit&id=' . urlencode((string) $it['id']) : null;
                        $tag = $href ? 'a' : 'div'; ?>
                        <<?= $tag ?> class="nx-cal-item <?= $it['kind'] === 'block' ? 'nx-cal-block' : 'nx-cal-appt' ?>" data-css="<?= htmlspecialchars($cssFor($it)) ?>"
                            <?= $href ? 'href="' . htmlspecialchars($href) . '"' : '' ?>
                            title="<?= htmlspecialchars($it['time'] . ' - ' . $it['label'] . ($it['type'] ? ' (' . $it['type'] . ')' : '')) ?>">
                            <span class="block truncate font-semibold"><?= htmlspecialchars($it['label']) ?></span>
                            <span class="block truncate text-[10px] text-slate-600"><?= htmlspecialchars($it['kind'] === 'block' ? $it['time'] : $it['time'] . ' ' . $it['type']) ?></span>
                        </<?= $tag ?>>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- List: phones -->
    <div class="nx-cal-mobile space-y-4">
        <?php foreach ($columns as $c):
            $list = $byColumn[$c['key']] ?? []; ?>
            <section class="rounded-2xl border border-slate-200 bg-white" aria-label="<?= htmlspecialchars($c['label']) ?>">
                <div class="flex items-center justify-between gap-2 px-4 pt-3 pb-2">
                    <h3 class="text-sm font-semibold text-slate-900 min-w-0 truncate">
                        <?php if ($view === 'week'): ?><a href="<?= htmlspecialchars('appointment.php?view=day&date=' . $c['date']) ?>"><?= htmlspecialchars($c['label']) ?></a><?php else: ?><?= htmlspecialchars($c['label']) ?><?php endif; ?>
                    </h3>
                    <?php if ($canBook && $c['date'] >= $today): ?><a href="<?= htmlspecialchars($bookUrl($c['date'], $c['doctor'])) ?>" class="text-[13px] font-medium text-blue-700">Book</a><?php endif; ?>
                </div>
                <?php if (!$list): ?>
                    <p class="px-4 pb-3 text-[13px] text-slate-500">Nothing booked.</p>
                <?php else: ?>
                    <ul class="divide-y divide-slate-100">
                        <?php foreach ($list as $it):
                            $href = $it['kind'] === 'appointment' && $canBook ? 'appointment.php?action=edit&id=' . urlencode((string) $it['id']) : null;
                            $tag = $href ? 'a' : 'div'; ?>
                            <li>
                                <<?= $tag ?> class="nx-cal-row" <?= $href ? 'href="' . htmlspecialchars($href) . '"' : '' ?>>
                                    <span class="nx-cal-swatch <?= $it['kind'] === 'block' ? 'nx-cal-swatch-block' : '' ?>" <?= $it['kind'] === 'appointment' ? 'data-css="background-color: ' . htmlspecialchars($it['color']) . '"' : '' ?>></span>
                                    <span class="min-w-0">
                                        <span class="block text-[13px] font-semibold text-slate-900 truncate"><?= htmlspecialchars($it['label']) ?></span>
                                        <span class="block text-[12px] text-slate-600"><?= htmlspecialchars($it['time']) ?><?= $it['type'] ? ' - ' . htmlspecialchars($it['type']) : '' ?><?= $it['kind'] === 'appointment' && $it['status'] ? ' - ' . htmlspecialchars($it['status']) : '' ?></span>
                                    </span>
                                </<?= $tag ?>>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- Unavailable times -->
    <section class="rounded-2xl border border-slate-200 bg-white p-4 space-y-3" aria-labelledby="blocks-title">
        <h3 id="blocks-title" class="text-sm font-semibold text-slate-900">Unavailable times (lunch, leave)</h3>
        <p class="text-[13px] text-slate-500">Nobody can be booked for a clinician in these times. Existing appointments are not moved.</p>
        <?php if ($blocksList): ?>
            <ul class="divide-y divide-slate-100">
                <?php foreach ($blocksList as $b): ?>
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <div class="min-w-0 text-[13px]">
                            <span class="font-semibold text-slate-900"><?= htmlspecialchars((string) ($b['reason'] ?: 'Unavailable')) ?></span>
                            <span class="text-slate-600"> - <?= htmlspecialchars((string) ($b['doctor_name'] ?? 'Clinician')) ?></span>
                            <div class="text-[12px] text-slate-500">
                                <?= htmlspecialchars(date('D j M', strtotime($b['date_from']))) ?><?= $b['date_to'] !== $b['date_from'] ? ' to ' . htmlspecialchars(date('D j M', strtotime($b['date_to']))) : '' ?>,
                                <?= htmlspecialchars(DoctorBlockService::windowLabel($b)) ?>
                            </div>
                        </div>
                        <?php if ($canBook): ?>
                            <form action="actions/doctor_block_save.php" method="POST" data-nx-confirm="Remove this unavailable time? That time can then be booked.">
                                <input type="hidden" name="csrf_token" value="<?= $csrfCal ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="block_id" value="<?= htmlspecialchars((string) $b['id']) ?>">
                                <input type="hidden" name="return_date" value="<?= htmlspecialchars($calDate) ?>">
                                <button type="submit" class="btn-secondary" aria-label="Remove <?= htmlspecialchars((string) ($b['reason'] ?: 'unavailable time')) ?> for <?= htmlspecialchars((string) ($b['doctor_name'] ?? 'clinician')) ?>">Remove</button>
                            </form>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php else: ?>
            <p class="text-[13px] text-slate-500">None set.</p>
        <?php endif; ?>

        <?php if ($canBook && $docById): ?>
        <details class="rounded-xl border border-slate-200 p-3">
            <summary class="cursor-pointer text-[13px] font-semibold text-blue-700">Add an unavailable time</summary>
            <form action="actions/doctor_block_save.php" method="POST" class="mt-3 grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
                <input type="hidden" name="csrf_token" value="<?= $csrfCal ?>">
                <input type="hidden" name="action" value="add">
                <input type="hidden" name="return_date" value="<?= htmlspecialchars($calDate) ?>">
                <div class="sm:col-span-2">
                    <label class="form-label" for="blk-doc">Clinician</label>
                    <select name="doctor_id" id="blk-doc" required class="form-select w-full">
                        <?php foreach ($docById as $id => $d): ?><option value="<?= htmlspecialchars($id) ?>"<?= $id === $weekDocId ? ' selected' : '' ?>><?= htmlspecialchars((string) $d['name']) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="form-label" for="blk-from">First day</label>
                    <input type="date" name="date_from" id="blk-from" required min="<?= $today ?>" value="<?= htmlspecialchars(max($calDate, $today)) ?>" class="form-input w-full">
                </div>
                <div>
                    <label class="form-label" for="blk-to">Last day (empty = same day)</label>
                    <input type="date" name="date_to" id="blk-to" min="<?= $today ?>" class="form-input w-full">
                </div>
                <div>
                    <label class="form-label" for="blk-start">From time</label>
                    <select name="start_time" id="blk-start" class="form-select w-full">
                        <option value="">All day</option>
                        <?php foreach (AppointmentService::timeChoices() as $t): ?><option value="<?= $t ?>"><?= $t ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="form-label" for="blk-end">Until time</label>
                    <select name="end_time" id="blk-end" class="form-select w-full">
                        <option value="">All day</option>
                        <?php foreach (AppointmentService::timeChoices() as $t): ?><option value="<?= $t ?>"><?= $t ?></option><?php endforeach; ?>
                    </select>
                </div>
                <p class="sm:col-span-2 text-[11px] text-slate-500">A lunch break applies on every day from the first to the last day. For leave, keep both times on All day.</p>
                <div class="sm:col-span-2">
                    <label class="form-label" for="blk-reason">What is it? (Lunch, Leave, Training...)</label>
                    <input type="text" name="reason" id="blk-reason" maxlength="150" class="form-input w-full">
                </div>
                <div class="sm:col-span-2"><button type="submit" class="btn-primary">Block this time</button></div>
            </form>
        </details>
        <?php endif; ?>
    </section>
</section>
