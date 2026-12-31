<?php
/**
 * Dashboard card for the front desk: who to phone about tomorrow's and today's coming appointments,
 * and who missed theirs. Staff make the calls; the system sends nothing. Expects $pdo, $csrf (index.php).
 */
use ClinicFlow\Services\FrontDeskCallList;

if (!function_exists('nxCan') || !nxCan('appointments', 'view') || !nxCan('patients', 'view')) { return; }

$fdTenant = \ClinicFlow\Shared\TenantContext::getTenantId();
$fdCanEdit = nxCan('appointments', 'edit');
$fdToCall = [];
$fdMissed = [];
try {
    $fdSvc = new FrontDeskCallList($pdo);
    $fdToCall = $fdSvc->toCall($fdTenant);
    $fdMissed = $fdSvc->missed($fdTenant);
} catch (\Throwable $e) {
    error_log('[front desk calls] ' . $e->getMessage());
    return;
}
if (!$fdToCall && !$fdMissed) { return; }

$fdToday = date('Y-m-d');
$fdTel = static fn(string $p): string => preg_replace('/[^0-9+]/', '', $p);
$fdChip = static function (?string $st): string {
    $label = FrontDeskCallList::label($st);
    if ($label === '') { return ''; }
    $cls = $st === 'confirmed' ? 'nx-call-chip-ok' : 'nx-call-chip-warn';
    return '<span class="nx-call-chip ' . $cls . '">' . htmlspecialchars($label) . '</span>';
};
$fdRow = static function (array $a, array $buttons, string $when) use ($fdCanEdit, $csrf, $fdTel, $fdChip): void {
    $phone = trim((string) ($a['phone'] ?? ''));
    $nid = 'cn-' . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $a['id']); ?>
    <li class="nx-call-row">
        <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2">
                <span class="text-[13px] font-semibold text-slate-900"><?= htmlspecialchars((string) $a['patient_name']) ?></span>
                <?= $fdChip($a['call_status'] ?? null) ?>
            </div>
            <div class="text-[12px] text-slate-600"><?= htmlspecialchars($when) ?> - <?= htmlspecialchars((string) $a['doctor_name']) ?></div>
            <div class="text-[13px] mt-0.5">
                <?php if ($phone !== ''): ?>
                    <a href="tel:<?= htmlspecialchars($fdTel($phone)) ?>" class="font-semibold text-blue-700 hover:underline tabular"><span class="sr-only">Phone </span><?= htmlspecialchars($phone) ?></a>
                <?php else: ?>
                    <span class="text-slate-500">No phone number on file</span>
                <?php endif; ?>
            </div>
            <?php if (!empty($a['call_note'])): ?><div class="text-[12px] text-slate-500 mt-0.5">Note: <?= htmlspecialchars((string) $a['call_note']) ?></div><?php endif; ?>
        </div>
        <?php if ($fdCanEdit): ?>
        <form method="post" action="actions/appointment_call.php" class="nx-call-actions">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="appointment_id" value="<?= htmlspecialchars((string) $a['id']) ?>">
            <label class="sr-only" for="<?= $nid ?>">Note about the call for <?= htmlspecialchars((string) $a['patient_name']) ?></label>
            <input type="text" id="<?= $nid ?>" name="note" maxlength="255" placeholder="Note (optional)" class="form-input nx-call-note">
            <?php foreach ($buttons as [$outcome, $label, $cls]): ?>
                <button type="submit" name="outcome" value="<?= $outcome ?>" class="nx-call-btn <?= $cls ?>"><?= htmlspecialchars($label) ?></button>
            <?php endforeach; ?>
        </form>
        <?php endif; ?>
    </li>
<?php };
$fdWhen = fn(array $a): string => ($a['appointment_date'] === $fdToday ? 'Today' : ($a['appointment_date'] === date('Y-m-d', strtotime('+1 day')) ? 'Tomorrow' : date('D j M', strtotime($a['appointment_date'])))) . ' ' . $a['time'];
?>
<section class="bg-white rounded-2xl border border-slate-200 shadow-2xs" aria-labelledby="calls-title">
    <div class="px-5 pt-5 pb-3">
        <h2 id="calls-title" class="text-base font-semibold text-slate-900">Calls to make</h2>
        <p class="text-xs text-slate-500 mt-0.5">Phone these patients yourself, then record what happened. Nothing is sent from here.</p>
    </div>

    <?php if ($fdToCall): ?>
        <h3 class="px-5 py-1.5 bg-slate-50 border-y border-slate-200 text-[12px] font-semibold text-slate-600">Remind: tomorrow and later today (<?= count($fdToCall) ?>)</h3>
        <ul>
            <?php foreach ($fdToCall as $a) { $fdRow($a, [['confirmed', 'Called / Confirmed', 'nx-call-btn-ok'], ['no_answer', 'No answer', 'nx-call-btn-warn']], $fdWhen($a)); } ?>
        </ul>
    <?php endif; ?>

    <?php if ($fdMissed): ?>
        <h3 class="px-5 py-1.5 bg-slate-50 border-y border-slate-200 text-[12px] font-semibold text-slate-600">Missed: did not arrive (<?= count($fdMissed) ?>)</h3>
        <ul>
            <?php foreach ($fdMissed as $a) {
                $isMissed = ($a['status'] ?? '') === 'Missed';
                $btns = $isMissed
                    ? [['confirmed', 'Called', 'nx-call-btn-ok'], ['no_answer', 'No answer', 'nx-call-btn-warn'], ['call_again', 'Call again', '']]
                    : [['missed', 'Mark missed', 'nx-call-btn-warn']];
                $fdRow($a, $btns, $fdWhen($a));
            } ?>
        </ul>
        <p class="px-5 py-2 text-[12px] text-slate-500">After a call, book a new time with <a href="appointment.php?action=book" class="text-blue-700 hover:underline">Book appointment</a>.</p>
    <?php endif; ?>
</section>
