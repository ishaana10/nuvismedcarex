<?php
$pageTitle = "Appointments - Medix";
$activePage = "calendar";
include __DIR__ . '/includes/header.php';

require_once __DIR__ . '/includes/pagination.php';

$appts = [];
$patients = [];
$doctorsList = [];
$totalAppts = 0;

$tab = $_GET['tab'] ?? 'active';
if (!in_array($tab, ['active', 'completed', 'all'], true)) {
    $tab = 'active';
}

$pagination = getPaginationParams(10, [5, 10, 25, 50, 100], $pdo);
$limit = $pagination['limit'];
$offset = $pagination['offset'];
$currentPage = $pagination['page'];

$activeCount = 0;
$completedCount = 0;
$allCount = 0;

try {
    $tenantId = \ClinicFlow\Shared\TenantContext::getTenantId();

    // Counts for tabs
    $activeStmt = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE tenant_id = ? AND (status != 'Completed' OR status IS NULL)");
    $activeStmt->execute([$tenantId]);
    $activeCount = (int)$activeStmt->fetchColumn();

    $compStmt = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE tenant_id = ? AND status = 'Completed'");
    $compStmt->execute([$tenantId]);
    $completedCount = (int)$compStmt->fetchColumn();

    $allStmt = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE tenant_id = ?");
    $allStmt->execute([$tenantId]);
    $allCount = (int)$allStmt->fetchColumn();

    $where = "WHERE a.tenant_id = :tid";
    if ($tab === 'active') {
        $where .= " AND (a.status != 'Completed' OR a.status IS NULL)";
        $totalAppts = $activeCount;
    } elseif ($tab === 'completed') {
        $where .= " AND a.status = 'Completed'";
        $totalAppts = $completedCount;
    } else {
        $totalAppts = $allCount;
    }

    // Fetch paginated appointments
    $apptsStmt = $pdo->prepare("SELECT a.*, p.first_name, p.last_name, p.mrn, p.avatar, p.initials
                              FROM appointments a
                              LEFT JOIN patients p ON a.patient_id = p.id AND a.tenant_id = p.tenant_id
                              {$where}
                              ORDER BY a.appointment_date DESC, a.time ASC
                              LIMIT :limit OFFSET :offset");
    $apptsStmt->bindValue(':tid', $tenantId);
    $apptsStmt->bindValue(':limit', $limit, PDO::PARAM_INT);
    $apptsStmt->bindValue(':offset', $offset, PDO::PARAM_INT);
    $apptsStmt->execute();
    $appts = $apptsStmt->fetchAll() ?: [];
} catch (\Throwable $e) {
    error_log("Calendar appts query error: " . $e->getMessage());
}

try {
    // Only this clinic's patients may be booked here
    // The booking form searches patients as you type (actions/patient_lookup.php), so only a
    // patient passed in the link is loaded here, not the whole register.
    if (!empty($_GET['patient_id'])) {
        $patientsStmt = $pdo->prepare("SELECT id, first_name, last_name, mrn FROM patients WHERE tenant_id = ? AND id = ? AND is_active = 1");
        $patientsStmt->execute([$tenantId, (string) $_GET['patient_id']]);
        $patients = $patientsStmt->fetchAll() ?: [];
    }
} catch (\Throwable $e) {
    error_log("Calendar patients query error: " . $e->getMessage());
}

$nxCanLaunchVisit = nxCan('encounters', 'edit') && nxIsClinician();
$nxCanDeleteAppt = nxCan('appointments', 'full');   // doctors and administrators; the front desk cancels instead

try {
    // Only clinical staff can be the attending physician: the `doctors` table
    // holds the whole clinic, front desk included.
    $doctorsList = nxClinicians($pdo);
} catch (\Throwable $e) {
    error_log("Calendar doctors query error: " . $e->getMessage());
}

$typeSvc = new \ClinicFlow\Services\AppointmentTypeService($pdo);
$activeTypes = $typeSvc->active($tenantId);

// Day / week calendar (the default view stays the list)
$view = in_array($_GET['view'] ?? 'list', ['list', 'day', 'week'], true) ? $_GET['view'] : 'list';

// A click on an empty calendar slot opens the booking form with that day, time and clinician filled in
$prefillDate = (isset($_GET['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $_GET['date']) && $_GET['date'] >= date('Y-m-d')) ? (string) $_GET['date'] : date('Y-m-d');
$prefillTime = \ClinicFlow\Services\AppointmentService::normalizeTime((string) ($_GET['time'] ?? '')) ?? \ClinicFlow\Services\AppointmentService::nextFreeChoice();
$prefillDoctor = (string) ($_GET['doctor_id'] ?? '');

$action = $_GET['action'] ?? '';
$selectedPatientId = $_GET['patient_id'] ?? '';
$editApptId = $_GET['id'] ?? '';
$editAppt = null;

if ($action === 'edit' && !empty($editApptId)) {
    try {
        $editStmt = $pdo->prepare("SELECT * FROM appointments WHERE id = ? AND tenant_id = ?");
        $editStmt->execute([$editApptId, \ClinicFlow\Shared\TenantContext::getTenantId()]);
        $editAppt = $editStmt->fetch();
    } catch (\Throwable $e) {
        error_log("Edit appointment query error: " . $e->getMessage());
    }
}
?>

<div class="mb-6 flex flex-col md:flex-row md:items-center justify-between gap-4">
    <div>
        <h1 class="text-2xl font-bold text-slate-900 tracking-tight">Appointments</h1>
        <p class="text-xs text-slate-500 font-medium">Schedule, track, and manage patient visits across attending physicians</p>
    </div>
    <a href="appointment.php?action=book" class="btn-primary">
        <span class="material-symbols-outlined text-base">calendar_add_on</span>
        <span>Book Appointment</span>
    </a>
</div>

<nav class="mb-4 flex flex-wrap items-center gap-2" aria-label="Appointment views">
    <?php foreach (['list' => ['List', 'list'], 'day' => ['Day', 'today'], 'week' => ['Week', 'calendar_month']] as $vk => [$vl, $vi]): ?>
        <a href="appointment.php?view=<?= $vk ?>" <?= $view === $vk ? 'aria-current="page"' : '' ?> class="nx-view-tab <?= $view === $vk ? 'nx-view-tab-on' : '' ?>">
            <span class="material-symbols-outlined text-base" aria-hidden="true"><?= $vi ?></span><span><?= $vl ?></span>
        </a>
    <?php endforeach; ?>
</nav>

<!-- Modal Dialog for Editing Appointment -->
<?php if ($action === 'edit' && $editAppt): ?>
<div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 backdrop-blur-xs p-4">
    <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 w-full max-w-lg shadow-xl p-6">
        <div class="flex items-center justify-between mb-4 pb-3 border-b border-outline-variant/30">
            <h2 class="text-base font-bold text-on-surface flex items-center gap-2">
                <span class="material-symbols-outlined text-primary">edit_calendar</span>
                <span>Edit Appointment Details</span>
            </h2>
            <a href="appointment.php?tab=<?= $tab ?>" class="text-outline hover:text-on-surface">
                <span class="material-symbols-outlined">close</span>
            </a>
        </div>

        <form action="actions/appointment_edit.php" method="POST" class="space-y-4 text-xs">
            <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>">
            <input type="hidden" name="appointment_id" value="<?= htmlspecialchars($editAppt['id'] ?? '') ?>">

            <div>
                <label class="block font-bold text-slate-700 mb-1">Patient</label>
                <input type="text" disabled value="<?= htmlspecialchars($editAppt['patient_name'] ?? '') ?> (<?= htmlspecialchars($editAppt['patient_mrn'] ?? '') ?>)" class="w-full bg-slate-100 px-3 py-2 rounded-xl border border-slate-200 text-slate-600 font-medium">
            </div>

            <div>
                <label class="block font-bold text-slate-700 mb-1">Attending Physician <span class="text-red-500">*</span></label>
                <select name="doctor_id" required class="w-full bg-surface-container-low px-3 py-2 rounded-xl border border-outline-variant/40 focus:border-primary focus:bg-white focus:outline-none font-medium">
                    <?php foreach ($doctorsList as $doc): ?>
                        <option value="<?= htmlspecialchars($doc['id'] ?? '') ?>" <?= ($editAppt['doctor_id'] ?? '') === ($doc['id'] ?? '') ? 'selected' : '' ?>>
                            <?= htmlspecialchars($doc['name'] ?? 'Doctor') ?> - <?= htmlspecialchars($doc['specialty'] ?? 'General') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Appointment Date <span class="text-red-500">*</span></label>
                    <input type="date" name="appointment_date" value="<?= htmlspecialchars($editAppt['appointment_date'] ?? date('Y-m-d')) ?>" required class="w-full bg-surface-container-low px-3 py-2 rounded-xl border border-outline-variant/40 focus:border-primary focus:bg-white focus:outline-none font-medium">
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Time Slot <span class="text-red-500">*</span></label>
                    <?php $__cur = \ClinicFlow\Services\AppointmentService::normalizeTime((string) ($editAppt['time'] ?? '')) ?? \ClinicFlow\Services\AppointmentService::nextFreeChoice(); $__choices = \ClinicFlow\Services\AppointmentService::timeChoices(); if (!in_array($__cur, $__choices, true)) { $__choices[] = $__cur; } ?>
                    <select name="time" required class="w-full bg-surface-container-low px-3 py-2 rounded-xl border border-outline-variant/40 focus:border-primary focus:bg-white focus:outline-none font-medium">
                        <?php foreach ($__choices as $__t): ?><option value="<?= $__t ?>"<?= $__t === $__cur ? ' selected' : '' ?>><?= $__t ?></option><?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Visit Type <span class="text-red-500">*</span></label>
                    <select name="type" required class="w-full bg-surface-container-low px-3 py-2 rounded-xl border border-outline-variant/40 focus:border-primary focus:bg-white focus:outline-none font-medium">
                        <?php
                        $__editTypes = array_column($activeTypes, 'name');
                        if (!empty($editAppt['type']) && !in_array($editAppt['type'], $__editTypes, true)) { $__editTypes[] = $editAppt['type']; }
                        foreach ($__editTypes as $vType): ?>
                            <option value="<?= htmlspecialchars($vType) ?>" <?= ($editAppt['type'] ?? '') === $vType ? 'selected' : '' ?>><?= htmlspecialchars($vType) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Status <span class="text-red-500">*</span></label>
                    <select name="status" required class="w-full bg-surface-container-low px-3 py-2 rounded-xl border border-outline-variant/40 focus:border-primary focus:bg-white focus:outline-none font-medium">
                        <?php $__sts = ['Waiting', 'Arrived', 'In Progress', 'Completed'];
                        if (!empty($editAppt['status']) && !in_array($editAppt['status'], $__sts, true)) { array_unshift($__sts, $editAppt['status']); }
                        foreach ($__sts as $st): ?>
                            <option value="<?= $st ?>" <?= ($editAppt['status'] ?? '') === $st ? 'selected' : '' ?>><?= $st ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div>
                <label class="block font-bold text-slate-700 mb-1">Clinical / Booking Notes</label>
                <textarea name="notes" rows="2" placeholder="Reason for visit or special instructions..." class="w-full bg-surface-container-low p-2.5 rounded-xl border border-outline-variant/40 focus:border-primary focus:bg-white focus:outline-none font-medium"><?= htmlspecialchars($editAppt['notes'] ?? '') ?></textarea>
            </div>

            <div class="flex items-center justify-end gap-2 pt-3 border-t border-outline-variant/30">
                <a href="appointment.php?tab=<?= $tab ?>" class="px-4 py-2 bg-slate-100 text-slate-700 font-semibold rounded-xl hover:bg-slate-200 transition">Cancel</a>
                <button type="submit" class="px-5 py-2 bg-primary text-white font-semibold rounded-xl hover:bg-primary/90 transition shadow-xs">Save Changes</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- Modal Dialog for Booking Appointment -->
<?php if ($action === 'book'): ?>
<div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 backdrop-blur-xs p-4">
    <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 w-full max-w-lg shadow-xl p-6">
        <div class="flex items-center justify-between mb-4 pb-3 border-b border-outline-variant/30">
            <h2 class="text-base font-bold text-on-surface flex items-center gap-2">
                <span class="material-symbols-outlined text-primary">event</span>
                <span>Schedule Patient Appointment</span>
            </h2>
            <a href="appointment.php" class="text-outline hover:text-on-surface">
                <span class="material-symbols-outlined">close</span>
            </a>
        </div>

        <form action="actions/appointment_add.php" method="POST" class="space-y-4 text-xs">
            <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>">
            <div>
                <label class="block font-bold text-slate-700 mb-1">Select Patient <span class="text-red-500">*</span></label>
                <?php $preP = $patients[0] ?? null; ?>
                <div id="pp" class="relative">
                    <input type="hidden" name="patient_id" id="pp-id" value="<?= htmlspecialchars($preP['id'] ?? '') ?>" required>
                    <input type="text" id="pp-q" autocomplete="off" role="combobox" aria-expanded="false" aria-controls="pp-list" placeholder="Search by name, MRN, phone or ID number"
                           value="<?= $preP ? htmlspecialchars(trim(($preP['first_name'] ?? '') . ' ' . ($preP['last_name'] ?? '')) . ' (' . ($preP['mrn'] ?? '') . ')') : '' ?>"
                           class="w-full bg-surface-container-low px-3 py-2 rounded-xl border border-outline-variant/40 focus:border-primary focus:bg-white focus:outline-none font-medium">
                    <ul id="pp-list" role="listbox" hidden class="absolute z-20 left-0 right-0 mt-1 max-h-64 overflow-auto bg-white border border-slate-200 rounded-xl shadow-lg divide-y divide-slate-100"></ul>
                    <p id="pp-msg" class="mt-1 text-[11px] text-slate-500">Start typing, then choose a patient from the list.</p>
                </div>
            </div>

            <div>
                <label class="block font-bold text-slate-700 mb-1">Attending Physician <span class="text-red-500">*</span></label>
                <select name="doctor_id" required class="w-full bg-surface-container-low px-3 py-2 rounded-xl border border-outline-variant/40 focus:border-primary focus:bg-white focus:outline-none font-medium">
                    <?php foreach ($doctorsList as $doc): ?>
                        <option value="<?= htmlspecialchars($doc['id'] ?? '') ?>" <?= (($prefillDoctor !== '' ? $prefillDoctor : ($currentDoctor['id'] ?? '')) === ($doc['id'] ?? '')) ? 'selected' : '' ?>>
                            <?= htmlspecialchars($doc['name'] ?? 'Doctor') ?> - <?= htmlspecialchars($doc['specialty'] ?? 'General') ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Appointment Date <span class="text-red-500">*</span></label>
                    <input type="date" name="appointment_date" value="<?= htmlspecialchars($prefillDate) ?>" min="<?= date('Y-m-d') ?>" required class="w-full bg-surface-container-low px-3 py-2 rounded-xl border border-outline-variant/40 focus:border-primary focus:bg-white focus:outline-none font-medium">
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Time Slot <span class="text-red-500">*</span></label>
                    <select name="time" required class="w-full bg-surface-container-low px-3 py-2 rounded-xl border border-outline-variant/40 focus:border-primary focus:bg-white focus:outline-none font-medium">
                        <?php $__bookChoices = \ClinicFlow\Services\AppointmentService::timeChoices(); if (!in_array($prefillTime, $__bookChoices, true)) { $__bookChoices[] = $prefillTime; }
                        foreach ($__bookChoices as $__t): ?><option value="<?= $__t ?>"<?= $__t === $prefillTime ? ' selected' : '' ?>><?= $__t ?></option><?php endforeach; ?>
                    </select>
                </div>
            </div>

            <div>
                <label class="block font-bold text-slate-700 mb-1">Visit Type <span class="text-red-500">*</span></label>
                <select name="type" required class="w-full bg-surface-container-low px-3 py-2 rounded-xl border border-outline-variant/40 focus:border-primary focus:bg-white focus:outline-none font-medium">
                    <?php foreach ($activeTypes as $vt): ?>
                        <option value="<?= htmlspecialchars($vt['name']) ?>"><?= htmlspecialchars($vt['name']) ?> (<?= (int) $vt['duration_minutes'] ?> min)</option>
                    <?php endforeach; ?>
                </select>
            </div>

            <fieldset class="grid grid-cols-2 gap-3 border border-outline-variant/30 rounded-xl p-3">
                <legend class="px-1 font-bold text-slate-700">Repeat (optional)</legend>
                <div>
                    <label class="block font-bold text-slate-700 mb-1" for="repeat">Repeat</label>
                    <select name="repeat" id="repeat" class="w-full bg-surface-container-low px-3 py-2 rounded-xl border border-outline-variant/40 focus:border-primary focus:bg-white focus:outline-none font-medium">
                        <option value="none">Does not repeat</option>
                        <option value="weekly">Every week</option>
                        <option value="fortnightly">Every 2 weeks</option>
                        <option value="monthly">Every month</option>
                    </select>
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1" for="repeat_count">Appointments in all</label>
                    <input type="number" name="repeat_count" id="repeat_count" min="2" max="26" value="4" class="w-full bg-surface-container-low px-3 py-2 rounded-xl border border-outline-variant/40 focus:border-primary focus:bg-white focus:outline-none font-medium">
                </div>
                <p class="col-span-2 text-[11px] text-slate-500">Counts this one. Any day the clinician is already booked or unavailable is skipped, and you are told which.</p>
            </fieldset>

            <div>
                <label class="block font-bold text-slate-700 mb-1">Clinical / Booking Notes</label>
                <textarea name="notes" rows="2" placeholder="Reason for visit or special instructions..." class="w-full bg-surface-container-low p-2.5 rounded-xl border border-outline-variant/40 focus:border-primary focus:bg-white focus:outline-none font-medium"></textarea>
            </div>

            <div class="flex items-center justify-end gap-2 pt-3 border-t border-outline-variant/30">
                <a href="appointment.php" class="px-4 py-2 bg-slate-100 text-slate-700 font-semibold rounded-xl hover:bg-slate-200 transition">Cancel</a>
                <button type="submit" class="px-5 py-2 bg-primary text-white font-semibold rounded-xl hover:bg-primary/90 transition shadow-xs">Confirm Schedule</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($view !== 'list'): ?>
    <?php include __DIR__ . '/includes/appointment_calendar.php'; ?>
<?php else: ?>
<!-- Navigation Tabs: Active vs Completed -->
<div class="nx-tabpills flex flex-wrap items-center gap-2 mb-4 border-b border-outline-variant/30 pb-2">
    <a href="appointment.php?tab=active" class="px-4 py-2 rounded-xl text-xs font-bold transition flex items-center gap-1.5 <?= $tab === 'active' ? 'bg-primary text-white shadow-xs' : 'bg-surface-container-low text-slate-600 hover:bg-surface-container' ?>">
        <span class="material-symbols-outlined text-sm">schedule</span>
        <span>Active / Upcoming (<?= $activeCount ?>)</span>
    </a>
    <a href="appointment.php?tab=completed" class="px-4 py-2 rounded-xl text-xs font-bold transition flex items-center gap-1.5 <?= $tab === 'completed' ? 'bg-primary text-white shadow-xs' : 'bg-surface-container-low text-slate-600 hover:bg-surface-container' ?>">
        <span class="material-symbols-outlined text-sm">check_circle</span>
        <span>Completed (<?= $completedCount ?>)</span>
    </a>
    <a href="appointment.php?tab=all" class="px-4 py-2 rounded-xl text-xs font-bold transition flex items-center gap-1.5 <?= $tab === 'all' ? 'bg-primary text-white shadow-xs' : 'bg-surface-container-low text-slate-600 hover:bg-surface-container' ?>">
        <span class="material-symbols-outlined text-sm">list</span>
        <span>All Appointments (<?= $allCount ?>)</span>
    </a>
</div>

<!-- Appointments Overview List -->
<div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-5 shadow-xs">
    <div class="overflow-x-auto">
        <table class="w-full text-left text-xs" data-nx-stack="on">
            <thead>
                <tr class="border-b border-outline-variant/30 text-outline uppercase text-[10px] font-bold tracking-wider">
                    <th class="py-2.5 px-3">Date & Time</th>
                    <th class="py-2.5 px-3">Patient</th>
                    <th class="py-2.5 px-3">Doctor</th>
                    <th class="py-2.5 px-3">Visit Type</th>
                    <th class="py-2.5 px-3">Status</th>
                    <th class="py-2.5 px-3 text-right">Actions</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-outline-variant/20">
                <?php if (empty($appts)): ?>
                    <tr>
                        <td colspan="6" class="py-6 text-center text-outline text-xs">No scheduled appointments found.</td>
                    </tr>
                <?php endif; ?>
                <?php foreach ($appts as $a): ?>
                    <tr class="hover:bg-surface-container-low transition">
                        <td class="py-3 px-3 font-semibold text-on-surface">
                            <div><?= htmlspecialchars($a['appointment_date'] ?? '') ?></div>
                            <div class="text-[11px] text-outline font-mono"><?= htmlspecialchars($a['time'] ?? '') ?></div>
                        </td>
                        <td class="py-3 px-3 font-bold text-on-surface">
                            <?= nxChartLink((string) ($a['patient_id'] ?? ''), 'hover:underline text-primary') ?>
                                <?= htmlspecialchars(($a['first_name'] ?? 'Patient') . ' ' . ($a['last_name'] ?? '')) ?>
                            <?= nxChartLinkEnd() ?>
                            <p class="text-[10px] font-mono font-medium text-slate-500"><?= htmlspecialchars($a['mrn'] ?? '#00000') ?></p>
                        </td>
                        <td class="py-3 px-3 font-medium text-on-surface-variant"><?= htmlspecialchars($a['doctor_name'] ?? 'Doctor') ?></td>
                        <td class="py-3 px-3 font-medium text-slate-700">
                            <span class="px-2.5 py-0.5 rounded-md bg-slate-100 font-semibold text-[11px]">
                                <?= htmlspecialchars($a['type'] ?? 'Consultation') ?>
                            </span>
                            <?php if (!empty($a['series_id'])): ?><span class="ml-1 inline-flex items-center gap-0.5 text-[10px] font-semibold text-slate-500"><span class="material-symbols-outlined text-[13px]" aria-hidden="true">event_repeat</span>Repeats</span><?php endif; ?>
                        </td>
                        <td class="py-3 px-3">
                            <?php
                            $status = $a['status'] ?? 'Scheduled';
                            $statusBg = match($status) {
                                'Arrived' => 'bg-emerald-100 text-emerald-800',
                                'In Progress' => 'bg-blue-100 text-blue-800',
                                'Waiting' => 'bg-amber-100 text-amber-800',
                                'Completed' => 'bg-slate-100 text-slate-700',
                                'Missed', 'Cancelled' => 'bg-red-50 text-red-700',
                                default => 'bg-indigo-50 text-indigo-700'
                            };
                            ?>
                            <span class="inline-flex px-2.5 py-1 rounded-full text-[10px] font-bold <?= $statusBg ?>">
                                <?= htmlspecialchars($status) ?>
                            </span>
                        </td>
                        <td class="py-3 px-3 text-right min-w-[10rem]">
                            <div class="flex flex-wrap items-center gap-1.5 justify-end">
                                <?php // Launching a visit is clinical work, so the front desk is not offered it ?>
                                <?php if ($nxCanLaunchVisit): ?>
                                    <a href="clinical_visit.php?patient_id=<?= htmlspecialchars($a['patient_id'] ?? '') ?>&appointment_id=<?= htmlspecialchars($a['id'] ?? '') ?>" class="px-2.5 py-1 bg-primary text-white rounded-lg text-[11px] font-semibold hover:bg-primary/90 transition">
                                        Launch Visit
                                    </a>
                                <?php endif; ?>
                                <a href="appointment.php?action=edit&id=<?= htmlspecialchars($a['id'] ?? '') ?>&tab=<?= $tab ?>" class="p-1 text-slate-500 hover:text-blue-600 rounded-lg hover:bg-slate-100 transition" title="Edit Appointment">
                                    <span class="material-symbols-outlined text-base">edit</span>
                                </a>
                                <?php if (!in_array($a['status'] ?? '', ['Cancelled', 'Completed'], true)): ?>
                                <form action="actions/appointment_cancel.php" method="POST" class="inline" data-nx-confirm="Cancel this appointment? It stays in the record, marked as cancelled.">
                                    <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>">
                                    <input type="hidden" name="appointment_id" value="<?= htmlspecialchars($a['id'] ?? '') ?>">
                                    <button type="submit" class="p-1 text-slate-500 hover:text-amber-600 rounded-lg hover:bg-slate-100 transition" title="<?= !empty($a['series_id']) ? 'Cancel this one only' : 'Cancel Appointment' ?>" aria-label="<?= !empty($a['series_id']) ? 'Cancel this one only' : 'Cancel Appointment' ?>">
                                        <span class="material-symbols-outlined text-base">event_busy</span>
                                    </button>
                                </form>
                                <?php if (!empty($a['series_id'])): ?>
                                <form action="actions/appointment_cancel.php" method="POST" class="inline" data-nx-confirm="Cancel this appointment and every later one in the repeat? They stay in the record, marked as cancelled.">
                                    <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>">
                                    <input type="hidden" name="appointment_id" value="<?= htmlspecialchars($a['id'] ?? '') ?>">
                                    <input type="hidden" name="scope" value="rest">
                                    <button type="submit" class="p-1 text-slate-500 hover:text-red-600 rounded-lg hover:bg-slate-100 transition" title="Cancel this and all later in the series" aria-label="Cancel this and all later in the series">
                                        <span class="material-symbols-outlined text-base">event_repeat</span>
                                    </button>
                                </form>
                                <?php endif; ?>
                                <?php endif; ?>
                                <?php if ($nxCanDeleteAppt): ?>
                                <form action="actions/appointment_delete.php" method="POST" class="inline" data-nx-confirm="Delete this appointment permanently? Use Cancel to keep it in the record.">
                                    <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>">
                                    <input type="hidden" name="appointment_id" value="<?= htmlspecialchars($a['id'] ?? '') ?>">
                                    <button type="submit" class="p-1 text-slate-500 hover:text-red-600 rounded-lg hover:bg-slate-100 transition" title="Delete Appointment">
                                        <span class="material-symbols-outlined text-base">delete</span>
                                    </button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?= renderPagination($totalAppts, $currentPage, $limit, 'appointment.php', ['tab' => $tab]) ?>
</div>
<?php endif; ?>


<script nonce="<?= nxCspNonce() ?>">
// Patient picker: searches this clinic's patients as you type, so it works with any number of patients.
(function () {
    var q = document.getElementById('pp-q'), id = document.getElementById('pp-id'), list = document.getElementById('pp-list'), msg = document.getElementById('pp-msg');
    if (!q) return;
    var timer, seq = 0, items = [], active = -1;
    function close() { list.hidden = true; q.setAttribute('aria-expanded', 'false'); active = -1; }
    function pick(p) { id.value = p.id; q.value = p.name + ' (' + p.mrn + ')'; msg.textContent = p.summary || ''; close(); }
    function render() {
        list.innerHTML = '';
        if (!items.length) { var li = document.createElement('li'); li.className = 'px-3 py-2 text-slate-500'; li.textContent = 'No patient found. Check the spelling, or try the MRN or phone.'; list.appendChild(li); }
        items.forEach(function (p, i) {
            var li = document.createElement('li'); li.setAttribute('role', 'option'); li.id = 'pp-o' + i;
            li.className = 'px-3 py-2 cursor-pointer hover:bg-blue-50' + (i === active ? ' bg-blue-50' : '');
            var n = document.createElement('div'); n.className = 'font-semibold text-slate-900'; n.textContent = p.name;
            var m = document.createElement('div'); m.className = 'text-[11px] text-slate-500'; m.textContent = [p.mrn, p.summary, p.phone].filter(Boolean).join(' · ');
            li.appendChild(n); li.appendChild(m);
            li.addEventListener('mousedown', function (e) { e.preventDefault(); pick(p); });
            list.appendChild(li);
        });
        list.hidden = false; q.setAttribute('aria-expanded', 'true');
    }
    function search() {
        var my = ++seq;
        fetch('actions/patient_lookup.php?q=' + encodeURIComponent(q.value.trim()), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) { if (my !== seq) return; items = d.patients || []; active = -1; render(); })
            .catch(function () { msg.textContent = 'Could not search just now. Try again.'; });
    }
    q.addEventListener('input', function () { id.value = ''; msg.textContent = 'Choose a patient from the list.'; clearTimeout(timer); timer = setTimeout(search, 180); });
    q.addEventListener('focus', function () { if (!id.value) search(); });
    q.addEventListener('blur', function () { setTimeout(close, 120); });
    q.addEventListener('keydown', function (e) {
        if (list.hidden || !items.length) return;
        if (e.key === 'ArrowDown') { e.preventDefault(); active = (active + 1) % items.length; render(); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); active = (active - 1 + items.length) % items.length; render(); }
        else if (e.key === 'Enter' && active >= 0) { e.preventDefault(); pick(items[active]); }
        else if (e.key === 'Escape') { close(); }
    });
    q.form.addEventListener('submit', function (e) {
        if (!id.value) { e.preventDefault(); msg.textContent = 'Choose a patient from the list before saving.'; msg.className = 'mt-1 text-[11px] text-red-600'; q.focus(); }
    });
})();
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
