<?php
/**
 * Administration → Note templates: the clinic's library of starting text for
 * the Subjective, Objective and Plan boxes on a clinical visit.
 */
use ClinicFlow\Services\NoteTemplates;

$pageTitle = "Note templates - Medix";
$activePage = "admin";
$pageAccess = ['settings', 'view'];
include __DIR__ . '/includes/header.php';

$pdo = getDB();
$tenantId = \ClinicFlow\Shared\TenantContext::getTenantId();
$tpls = new NoteTemplates($pdo, $tenantId);
$ready = NoteTemplates::isAvailable($pdo);
$canEdit = nxCan('settings', 'edit');
$csrf = htmlspecialchars(getCsrfToken());

if ($ready && $canEdit) {
    $tpls->ensureStarters();
}
$list = $ready ? $tpls->all(false) : [];

$editId = (string) ($_GET['template_id'] ?? '');
$editing = null;
if ($editId === 'new') {
    $editing = ['id' => '', 'name' => '', 'appointment_type' => '', 'subjective' => '', 'objective' => '', 'plan' => '', 'assessment_hints' => '', 'is_active' => 1];
} elseif ($editId !== '') {
    $editing = $tpls->find($editId);
}
?>

<div class="mb-4">
    <h1 class="nx-page-title">Administration</h1>
    <p class="nx-page-sub">Staff accounts, what each role can do, clinic details and printed documents</p>
</div>
<?php $adminSection = 'templates'; include __DIR__ . '/includes/admin_nav.php'; ?>

<?php if (!$ready): ?>
    <div class="bg-amber-50 border border-amber-200 rounded-2xl p-4 text-[13px] text-amber-900 flex items-start gap-2">
        <span class="material-symbols-outlined text-[18px]">database</span>
        <span>
            Note templates need a database change that has not been applied yet.
            <?php if (nxCan('developer', 'view')): ?>
                <a href="developer.php?dev_tab=database" class="underline font-semibold">Apply it in Developer &rarr; Database</a>.
            <?php else: ?>
                Ask your developer to apply the pending database updates.
            <?php endif; ?>
        </span>
    </div>
<?php else: ?>

<div class="mb-6 flex flex-col lg:flex-row lg:items-end justify-between gap-3">
    <div>
        <h2 class="text-base font-semibold text-slate-900">Note templates</h2>
        <p class="text-[13px] text-slate-500 mt-0.5 max-w-2xl">
            Starting text doctors can drop into the Subjective, Objective and Plan boxes of a visit.
            It only fills boxes that are empty, unless the doctor agrees to replace what they typed.
            Change the wording to suit <?= htmlspecialchars(nxClinicName()) ?>.
        </p>
    </div>
    <?php if ($canEdit): ?>
        <a href="note_templates.php?template_id=new" class="btn-primary">
            <span class="material-symbols-outlined text-[18px]">note_add</span>
            <span>New template</span>
        </a>
    <?php endif; ?>
</div>

<div class="bg-white border border-slate-200 rounded-2xl shadow-2xs overflow-hidden mb-6">
    <table class="w-full text-[13px]">
        <thead class="bg-slate-50 text-[11px] uppercase tracking-wide text-slate-500">
            <tr>
                <th class="text-left font-semibold px-4 py-2">Template</th>
                <th class="text-left font-semibold px-3 py-2">Suits</th>
                <th class="text-left font-semibold px-3 py-2">Status</th>
                <th class="text-right font-semibold px-4 py-2">Actions</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
            <?php if (!$list): ?>
                <tr><td colspan="4" class="px-4 py-6 text-center text-slate-500">No templates yet.</td></tr>
            <?php endif; ?>
            <?php foreach ($list as $t): ?>
                <tr class="hover:bg-slate-50/70">
                    <td class="px-4 py-2.5 font-medium text-slate-900"><?= htmlspecialchars($t['name']) ?></td>
                    <td class="px-3 py-2.5 text-slate-600"><?= htmlspecialchars(($t['appointment_type'] ?? '') ?: 'Any visit') ?></td>
                    <td class="px-3 py-2.5">
                        <?php if ((int) $t['is_active'] === 1): ?>
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full border border-emerald-200 bg-emerald-50 text-emerald-700 text-[11px] font-medium">In use</span>
                        <?php else: ?>
                            <span class="inline-flex items-center px-2 py-0.5 rounded-full border border-slate-200 bg-slate-100 text-slate-600 text-[11px] font-medium">Archived</span>
                        <?php endif; ?>
                    </td>
                    <td class="px-4 py-2.5 text-right">
                        <div class="inline-flex items-center gap-1">
                            <a href="note_templates.php?template_id=<?= urlencode($t['id']) ?>" class="nx-icon-btn" title="<?= $canEdit ? 'Edit' : 'View' ?>" aria-label="<?= $canEdit ? 'Edit' : 'View' ?> <?= htmlspecialchars($t['name'], ENT_QUOTES) ?>">
                                <span class="material-symbols-outlined text-[20px]"><?= $canEdit ? 'edit' : 'visibility' ?></span>
                            </a>
                            <?php if ($canEdit): $on = (int) $t['is_active'] === 1; ?>
                                <form action="actions/note_template_save.php" method="POST" class="inline">
                                    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                    <input type="hidden" name="action" value="<?= $on ? 'archive' : 'restore' ?>">
                                    <input type="hidden" name="template_id" value="<?= htmlspecialchars($t['id']) ?>">
                                    <button type="submit" class="nx-icon-btn" title="<?= $on ? 'Archive' : 'Put back in use' ?>" aria-label="<?= $on ? 'Archive' : 'Put back in use' ?> <?= htmlspecialchars($t['name'], ENT_QUOTES) ?>">
                                        <span class="material-symbols-outlined text-[20px]"><?= $on ? 'archive' : 'unarchive' ?></span>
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

<?php if ($editing): ?>
<div class="bg-white border border-slate-200 rounded-2xl shadow-2xs mb-6">
    <form action="actions/note_template_save.php" method="POST" class="p-5 space-y-4">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="template_id" value="<?= htmlspecialchars($editing['id']) ?>">
        <h3 class="text-[13px] font-semibold text-slate-900"><?= $editing['id'] === '' ? 'New template' : 'Edit template' ?></h3>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
                <label class="form-label" for="nt-name">Template name</label>
                <input id="nt-name" type="text" name="name" maxlength="160" required class="form-input w-full" value="<?= htmlspecialchars($editing['name']) ?>" <?= $canEdit ? '' : 'disabled' ?>>
            </div>
            <div>
                <label class="form-label" for="nt-type">Suits this kind of visit (optional)</label>
                <input id="nt-type" type="text" name="appointment_type" maxlength="80" class="form-input w-full" placeholder="e.g. Follow-up" value="<?= htmlspecialchars((string) ($editing['appointment_type'] ?? '')) ?>" <?= $canEdit ? '' : 'disabled' ?>>
            </div>
        </div>
        <?php foreach (['subjective' => 'Subjective (complaint and history)', 'objective' => 'Objective (examination and results)', 'plan' => 'Plan (treatment and follow-up)', 'assessment_hints' => 'Assessment hints (shown beside the diagnosis box, not filled in)'] as $key => $label): ?>
            <div>
                <label class="form-label" for="nt-<?= $key ?>"><?= htmlspecialchars($label) ?></label>
                <textarea id="nt-<?= $key ?>" name="<?= $key ?>" rows="<?= $key === 'assessment_hints' ? 2 : 4 ?>" maxlength="<?= $key === 'assessment_hints' ? 1000 : 5000 ?>" class="form-textarea w-full" <?= $canEdit ? '' : 'disabled' ?>><?= htmlspecialchars((string) ($editing[$key] ?? '')) ?></textarea>
            </div>
        <?php endforeach; ?>

        <?php if ($canEdit): ?>
        <div class="flex items-center justify-end gap-2">
            <a href="note_templates.php" class="btn-secondary">Cancel</a>
            <button type="submit" class="btn-primary">
                <span class="material-symbols-outlined text-[18px]">save</span>
                <span><?= $editing['id'] === '' ? 'Add template' : 'Save changes' ?></span>
            </button>
        </div>
        <?php endif; ?>
    </form>
</div>
<?php endif; ?>

<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
