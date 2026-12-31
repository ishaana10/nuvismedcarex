<?php
/**
 * Administration > Appointment types: the visit types offered when booking, how long each takes
 * (this sets the booking slot and the double-booking check), and the colour used on the calendar.
 */
use ClinicFlow\Services\AppointmentService;
use ClinicFlow\Services\AppointmentTypeService;

$pageTitle = "Appointment types - Medix";
$activePage = "admin";
$pageAccess = ['settings', 'view'];
include __DIR__ . '/includes/header.php';

$typeSvc = new AppointmentTypeService($pdo);
$types = $typeSvc->all(\ClinicFlow\Shared\TenantContext::getTenantId());
$canEdit = nxCan('settings', 'edit');
$csrf = htmlspecialchars(getCsrfToken());
$dis = $canEdit ? '' : 'disabled';
$fallback = AppointmentService::SLOT_MINUTES;
?>

<div class="mb-4">
    <h1 class="nx-page-title">Administration</h1>
    <p class="nx-page-sub">Staff accounts, what each role can do, clinic details and printed documents</p>
</div>
<?php $adminSection = 'apptypes'; include __DIR__ . '/includes/admin_nav.php'; ?>

<div class="max-w-3xl space-y-5">
    <section class="bg-white rounded-2xl border border-slate-200 shadow-2xs p-5">
        <h2 class="text-base font-semibold text-slate-900">Appointment types</h2>
        <p class="text-[13px] text-slate-500 mt-0.5">
            The length is how long that visit blocks the clinician's time. A visit of an unknown type blocks <?= $fallback ?> minutes.
            A type that is switched off is not offered when booking, but appointments already booked keep it.
        </p>
    </section>

    <?php foreach ($types as $t): $active = (int) ($t['is_active'] ?? 1) === 1; ?>
    <form action="actions/appointment_type_save.php" method="POST" class="nx-type-card" aria-label="<?= htmlspecialchars($t['name']) ?>">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <input type="hidden" name="type_id" value="<?= htmlspecialchars((string) $t['id']) ?>">
        <div class="nx-type-name">
            <label class="form-label" for="tn-<?= htmlspecialchars((string) $t['id']) ?>">Name</label>
            <input type="text" id="tn-<?= htmlspecialchars((string) $t['id']) ?>" name="name" required maxlength="100" value="<?= htmlspecialchars($t['name']) ?>" class="form-input w-full" <?= $dis ?>>
        </div>
        <div>
            <label class="form-label" for="td-<?= htmlspecialchars((string) $t['id']) ?>">Minutes</label>
            <input type="number" id="td-<?= htmlspecialchars((string) $t['id']) ?>" name="duration_minutes" required min="<?= AppointmentTypeService::MIN_MINUTES ?>" max="<?= AppointmentTypeService::MAX_MINUTES ?>" step="5" value="<?= (int) $t['duration_minutes'] ?>" class="form-input w-full" <?= $dis ?>>
        </div>
        <div>
            <label class="form-label" for="tc-<?= htmlspecialchars((string) $t['id']) ?>">Colour</label>
            <input type="color" id="tc-<?= htmlspecialchars((string) $t['id']) ?>" name="color" value="<?= htmlspecialchars($t['color']) ?>" class="nx-type-color" <?= $dis ?>>
        </div>
        <div class="nx-type-active">
            <label class="inline-flex items-center gap-2 text-[13px] text-slate-700">
                <input type="checkbox" name="is_active" value="1" <?= $active ? 'checked' : '' ?> <?= $dis ?>> Offer when booking
            </label>
        </div>
        <?php if ($canEdit): ?><div class="nx-type-save"><button type="submit" class="btn-secondary">Save</button></div><?php endif; ?>
    </form>
    <?php endforeach; ?>

    <?php if ($canEdit): ?>
    <form action="actions/appointment_type_save.php" method="POST" class="nx-type-card nx-type-new" aria-label="Add an appointment type">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <input type="hidden" name="type_id" value="">
        <div class="nx-type-name">
            <label class="form-label" for="tn-new">New type</label>
            <input type="text" id="tn-new" name="name" required maxlength="100" placeholder="For example, Vaccination" class="form-input w-full">
        </div>
        <div>
            <label class="form-label" for="td-new">Minutes</label>
            <input type="number" id="td-new" name="duration_minutes" required min="<?= AppointmentTypeService::MIN_MINUTES ?>" max="<?= AppointmentTypeService::MAX_MINUTES ?>" step="5" value="<?= $fallback ?>" class="form-input w-full">
        </div>
        <div>
            <label class="form-label" for="tc-new">Colour</label>
            <input type="color" id="tc-new" name="color" value="#2563eb" class="nx-type-color">
        </div>
        <div class="nx-type-active">
            <label class="inline-flex items-center gap-2 text-[13px] text-slate-700"><input type="checkbox" name="is_active" value="1" checked> Offer when booking</label>
        </div>
        <div class="nx-type-save"><button type="submit" class="btn-primary">Add type</button></div>
    </form>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
