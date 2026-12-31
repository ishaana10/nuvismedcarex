<?php
/**
 * Administration: the clinic's letter templates.
 */
use ClinicFlow\Services\LetterTemplates;

$pageTitle = "Letter templates - Medix";
$activePage = "admin";
$pageAccess = ['settings', 'view'];
include __DIR__ . '/includes/header.php';

$tenantId = \ClinicFlow\Shared\TenantContext::getTenantId();
$svc = new LetterTemplates($pdo, $tenantId);
$canEdit = nxCan('settings', 'edit');
$csrf = htmlspecialchars(getCsrfToken());
$e = static fn($v) => htmlspecialchars((string) $v);

$templates = $svc->all();
$editId = trim((string) ($_GET['edit'] ?? ''));
$editing = ($canEdit && $editId !== '') ? $svc->find($editId) : null;
$open = $canEdit && ($editing !== null || !empty($_GET['new']));
$f = $editing ?? ['id' => '', 'name' => '', 'subject' => '', 'body' => ''];
?>

<div class="mb-4">
    <h1 class="nx-page-title">Administration</h1>
    <p class="nx-page-sub">Staff accounts, what each role can do, clinic details and printed documents</p>
</div>
<?php $adminSection = 'letters'; include __DIR__ . '/includes/admin_nav.php'; ?>

<div class="mb-4 flex flex-col lg:flex-row lg:items-end justify-between gap-3">
    <div>
        <h2 class="text-base font-semibold text-slate-900">Letter templates</h2>
        <p class="text-[13px] text-slate-500 mt-0.5 max-w-2xl">Starting text for letters written from a patient's chart. Fill-in fields such as {{patient_name}} are replaced with the patient's details when a letter is started, and the writer can edit the text before saving.</p>
    </div>
    <?php if ($canEdit && !$open): ?>
        <a href="letter_templates.php?new=1#template-form" class="btn-primary self-start">
            <span class="material-symbols-outlined text-[18px]">add</span>
            <span>Add template</span>
        </a>
    <?php endif; ?>
</div>

<?php if ($open): ?>
<section id="template-form" class="bg-white border border-slate-200 rounded-2xl shadow-2xs p-4 mb-5" aria-labelledby="tpl-form-title">
    <h2 id="tpl-form-title" class="text-base font-semibold text-slate-900 mb-3"><?= $editing ? 'Edit template' : 'Add a template' ?></h2>
    <form action="actions/letter_template_save.php" method="POST" class="space-y-3">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="template_id" value="<?= $e($f['id']) ?>">
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
            <div>
                <label class="form-label" for="t-name">Template name *</label>
                <input id="t-name" type="text" name="name" required maxlength="160" value="<?= $e($f['name']) ?>" class="form-input w-full" placeholder="e.g. Referral letter">
            </div>
            <div>
                <label class="form-label" for="t-subject">Subject line</label>
                <input id="t-subject" type="text" name="subject" maxlength="255" value="<?= $e($f['subject']) ?>" class="form-input w-full" placeholder="e.g. Referral: {{patient_name}}">
            </div>
        </div>
        <div>
            <label class="form-label" for="t-body">Letter text *</label>
            <textarea id="t-body" name="body" rows="14" required maxlength="20000" class="form-textarea w-full font-mono"><?= $e($f['body']) ?></textarea>
            <p class="text-[11px] text-slate-500 mt-1">Formatting: **bold**, *italic*, a line starting with "- " for a bullet, and a blank line between paragraphs. Nothing else is applied.</p>
        </div>
        <div>
            <p class="form-label">Fields you can use</p>
            <ul class="flex flex-wrap gap-2">
                <?php foreach (LetterTemplates::FIELDS as $key => $label): ?>
                    <li class="px-2 py-1 rounded-lg bg-slate-100 text-[12px] text-slate-700"><code>{{<?= $e($key) ?>}}</code> <?= $e($label) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <button type="submit" class="btn-primary">Save template</button>
            <a href="letter_templates.php" class="btn-secondary">Cancel</a>
        </div>
    </form>
</section>
<?php endif; ?>

<?php if (!$canEdit): ?>
    <p class="mb-4 text-[12px] text-slate-600 bg-slate-100 border border-slate-200 rounded-xl px-3 py-2">You can see the templates but not change them. Ask an administrator for "Clinic settings: Edit".</p>
<?php endif; ?>

<div class="bg-white border border-slate-200 rounded-2xl shadow-2xs overflow-hidden">
    <table class="w-full text-[13px]" data-nx-stack="on">
        <thead>
            <tr class="text-left text-[11px] uppercase tracking-wide text-slate-500 bg-slate-50 border-b border-slate-200">
                <th class="px-4 py-2.5 font-semibold">Template</th>
                <th class="px-4 py-2.5 font-semibold">Subject</th>
                <th class="px-4 py-2.5 font-semibold">Status</th>
                <th class="px-4 py-2.5 font-semibold"><span class="sr-only">Actions</span></th>
            </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
        <?php foreach ($templates as $t): ?>
            <tr class="<?= $t['is_active'] ? '' : 'text-slate-400' ?>">
                <td class="px-4 py-2.5 font-medium <?= $t['is_active'] ? 'text-slate-900' : '' ?>" data-label="Template"><?= $e($t['name']) ?></td>
                <td class="px-4 py-2.5" data-label="Subject"><?= $e($t['subject']) ?></td>
                <td class="px-4 py-2.5" data-label="Status"><?= $t['is_active'] ? 'In use' : 'Retired' ?></td>
                <td class="px-4 py-2.5" data-label="">
                    <?php if ($canEdit): ?>
                    <div class="flex items-center gap-1 justify-end">
                        <a href="letter_templates.php?edit=<?= urlencode($t['id']) ?>#template-form" class="nx-icon-btn" aria-label="Edit <?= $e($t['name']) ?>" title="Edit">
                            <span class="material-symbols-outlined">edit</span>
                        </a>
                        <form action="actions/letter_template_save.php" method="POST">
                            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                            <input type="hidden" name="template_id" value="<?= $e($t['id']) ?>">
                            <input type="hidden" name="action" value="<?= $t['is_active'] ? 'retire' : 'restore' ?>">
                            <button type="submit" class="nx-icon-btn" aria-label="<?= $t['is_active'] ? 'Retire' : 'Bring back' ?> <?= $e($t['name']) ?>" title="<?= $t['is_active'] ? 'Retire' : 'Bring back' ?>">
                                <span class="material-symbols-outlined"><?= $t['is_active'] ? 'archive' : 'unarchive' ?></span>
                            </button>
                        </form>
                    </div>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
