<?php
/**
 * Contacts: the doctors who refer patients, specialists, hospitals, labs and
 * employers the clinic deals with. Letters can be addressed to them and a
 * patient can be marked as referred by one.
 */
use ClinicFlow\Services\Contacts;

$pageTitle = "Contacts - Medix";
$activePage = "contacts";
include __DIR__ . '/includes/header.php';

$tenantId = \ClinicFlow\Shared\TenantContext::getTenantId();
$svc = new Contacts($pdo, $tenantId);
$canEdit = nxCan('patients', 'edit');
$csrf = htmlspecialchars(getCsrfToken());

$q = trim((string) ($_GET['q'] ?? ''));
$type = (string) ($_GET['type'] ?? '');
$showArchived = !empty($_GET['archived']);
$contacts = $svc->all($q, $type, $showArchived);

$editId = trim((string) ($_GET['edit'] ?? ''));
$editing = ($canEdit && $editId !== '') ? $svc->find($editId) : null;
$adding = $canEdit && (!empty($_GET['new']) || $editing !== null);
$f = $editing ?? ['id' => '', 'name' => '', 'type' => 'Referrer', 'organisation' => '', 'phone' => '', 'email' => '', 'address' => '', 'notes' => ''];
$e = static fn($v) => htmlspecialchars((string) $v);
?>

<div class="mb-4 flex flex-col lg:flex-row lg:items-end justify-between gap-3">
    <div>
        <h1 class="nx-page-title">Contacts</h1>
        <p class="nx-page-sub">Referring doctors, specialists, hospitals, labs and employers</p>
    </div>
    <?php if ($canEdit && !$adding): ?>
        <a href="contacts.php?new=1#contact-form" class="btn-primary self-start">
            <span class="material-symbols-outlined text-[18px]">add</span>
            <span>Add contact</span>
        </a>
    <?php endif; ?>
</div>

<?php if ($adding): ?>
<section id="contact-form" class="bg-white border border-slate-200 rounded-2xl shadow-2xs p-4 mb-5" aria-labelledby="contact-form-title">
    <h2 id="contact-form-title" class="text-base font-semibold text-slate-900 mb-3"><?= $editing ? 'Edit contact' : 'Add a contact' ?></h2>
    <form action="actions/contact_save.php" method="POST" class="space-y-3">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="contact_id" value="<?= $e($f['id']) ?>">
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
            <div>
                <label class="form-label" for="c-name">Name *</label>
                <input id="c-name" type="text" name="name" required maxlength="255" value="<?= $e($f['name']) ?>" class="form-input w-full" placeholder="e.g. Dr Ana Ravu">
            </div>
            <div>
                <label class="form-label" for="c-type">Type</label>
                <select id="c-type" name="type" class="form-select w-full">
                    <?php foreach (Contacts::TYPES as $t): ?>
                        <option value="<?= $e($t) ?>" <?= $f['type'] === $t ? 'selected' : '' ?>><?= $e($t) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="form-label" for="c-org">Organisation</label>
                <input id="c-org" type="text" name="organisation" maxlength="255" value="<?= $e($f['organisation']) ?>" class="form-input w-full" placeholder="e.g. CWM Hospital">
            </div>
            <div>
                <label class="form-label" for="c-phone">Phone</label>
                <input id="c-phone" type="tel" name="phone" maxlength="60" value="<?= $e($f['phone']) ?>" class="form-input w-full" placeholder="+679 999 0000">
            </div>
            <div>
                <label class="form-label" for="c-email">Email</label>
                <input id="c-email" type="email" name="email" maxlength="255" value="<?= $e($f['email']) ?>" class="form-input w-full" placeholder="name@example.com">
            </div>
            <div>
                <label class="form-label" for="c-address">Address</label>
                <input id="c-address" type="text" name="address" maxlength="1000" value="<?= $e($f['address']) ?>" class="form-input w-full">
            </div>
        </div>
        <div>
            <label class="form-label" for="c-notes">Notes</label>
            <textarea id="c-notes" name="notes" rows="2" maxlength="2000" class="form-textarea w-full" placeholder="e.g. Cardiologist, sees patients on Tuesdays"><?= $e($f['notes']) ?></textarea>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <button type="submit" class="btn-primary">Save contact</button>
            <a href="contacts.php" class="btn-secondary">Cancel</a>
        </div>
    </form>
</section>
<?php endif; ?>

<form method="GET" action="contacts.php" class="bg-white border border-slate-200 rounded-2xl shadow-2xs p-4 mb-4 nx-filter-row gap-3 items-end" role="search">
    <div>
        <label class="form-label" for="f-q">Search</label>
        <input id="f-q" type="search" name="q" value="<?= $e($q) ?>" class="form-input w-full" placeholder="Name, organisation, phone or email">
    </div>
    <div>
        <label class="form-label" for="f-type">Type</label>
        <select id="f-type" name="type" class="form-select w-full">
            <option value="">All types</option>
            <?php foreach (Contacts::TYPES as $t): ?>
                <option value="<?= $e($t) ?>" <?= $type === $t ? 'selected' : '' ?>><?= $e($t) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="flex items-center gap-3">
        <label class="inline-flex items-center gap-2 text-[13px] text-slate-700">
            <input type="checkbox" name="archived" value="1" <?= $showArchived ? 'checked' : '' ?> class="w-4 h-4 rounded border-slate-300">
            <span>Show archived</span>
        </label>
        <button type="submit" class="btn-secondary">Search</button>
    </div>
</form>

<div class="bg-white border border-slate-200 rounded-2xl shadow-2xs overflow-hidden">
    <table class="w-full text-[13px]" data-nx-stack="on">
        <thead>
            <tr class="text-left text-[11px] uppercase tracking-wide text-slate-500 bg-slate-50 border-b border-slate-200">
                <th class="px-4 py-2.5 font-semibold">Name</th>
                <th class="px-4 py-2.5 font-semibold">Type</th>
                <th class="px-4 py-2.5 font-semibold">Organisation</th>
                <th class="px-4 py-2.5 font-semibold">Phone</th>
                <th class="px-4 py-2.5 font-semibold">Email</th>
                <th class="px-4 py-2.5 font-semibold">Notes</th>
                <th class="px-4 py-2.5 font-semibold"><span class="sr-only">Actions</span></th>
            </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
        <?php if (!$contacts): ?>
            <tr><td colspan="7" class="px-4 py-8 text-center text-slate-500">
                <?= ($q !== '' || $type !== '') ? 'No contacts match that search.' : 'No contacts yet. Add the doctors and organisations you work with.' ?>
            </td></tr>
        <?php endif; ?>
        <?php foreach ($contacts as $c): ?>
            <tr class="<?= $c['is_archived'] ? 'text-slate-400' : '' ?>">
                <td class="px-4 py-2.5 font-medium text-slate-900" data-label="Name">
                    <?= $e($c['name']) ?>
                    <?php if ($c['is_archived']): ?><span class="ml-1 px-1.5 py-0.5 rounded bg-slate-100 text-[10px] font-semibold text-slate-500">Archived</span><?php endif; ?>
                </td>
                <td class="px-4 py-2.5" data-label="Type"><?= $e($c['type']) ?></td>
                <td class="px-4 py-2.5" data-label="Organisation"><?= $e($c['organisation']) ?></td>
                <td class="px-4 py-2.5" data-label="Phone"><?php if ($c['phone'] !== ''): ?><a class="text-blue-700 hover:underline" href="tel:<?= $e(preg_replace('/[^0-9+]/', '', $c['phone'])) ?>"><?= $e($c['phone']) ?></a><?php endif; ?></td>
                <td class="px-4 py-2.5" data-label="Email"><?php if ($c['email'] !== ''): ?><a class="text-blue-700 hover:underline" href="mailto:<?= $e($c['email']) ?>"><?= $e($c['email']) ?></a><?php endif; ?></td>
                <td class="px-4 py-2.5" data-label="Notes"><?= $e($c['notes']) ?></td>
                <td class="px-4 py-2.5" data-label="">
                    <?php if ($canEdit): ?>
                    <div class="flex items-center gap-1 justify-end">
                        <a href="contacts.php?edit=<?= urlencode($c['id']) ?>#contact-form" class="nx-icon-btn" aria-label="Edit <?= $e($c['name']) ?>" title="Edit">
                            <span class="material-symbols-outlined">edit</span>
                        </a>
                        <form action="actions/contact_save.php" method="POST">
                            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                            <input type="hidden" name="contact_id" value="<?= $e($c['id']) ?>">
                            <input type="hidden" name="action" value="<?= $c['is_archived'] ? 'restore' : 'archive' ?>">
                            <button type="submit" class="nx-icon-btn" aria-label="<?= $c['is_archived'] ? 'Restore' : 'Archive' ?> <?= $e($c['name']) ?>" title="<?= $c['is_archived'] ? 'Restore' : 'Archive' ?>">
                                <span class="material-symbols-outlined"><?= $c['is_archived'] ? 'unarchive' : 'archive' ?></span>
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
