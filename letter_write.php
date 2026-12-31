<?php
/**
 * Write a letter for a patient: pick a template and (optionally) who it is
 * addressed to, edit the text, save it to the patient's record.
 */
use ClinicFlow\Services\Contacts;
use ClinicFlow\Services\LetterTemplates;
use ClinicFlow\Services\Letters;

$pageTitle = "Write a letter - Medix";
$activePage = "patients";
$pageAccess = ['encounters', 'edit'];
include __DIR__ . '/includes/header.php';

$tenantId = \ClinicFlow\Shared\TenantContext::getTenantId();
$e = static fn($v) => htmlspecialchars((string) $v);
$csrf = htmlspecialchars(getCsrfToken());

$patientId = trim((string) ($_GET['patient_id'] ?? ''));
$st = $pdo->prepare('SELECT * FROM patients WHERE id = ? AND tenant_id = ? LIMIT 1');
$st->execute([$patientId, $tenantId]);
$patient = $st->fetch(PDO::FETCH_ASSOC);
if (!$patient) {
    echo '<div class="max-w-xl mx-auto bg-white border border-slate-200 rounded-2xl p-6 text-center"><p class="text-slate-700 mb-3">That patient was not found in this clinic.</p><a href="patients.php" class="btn-secondary">Back to patients</a></div>';
    include __DIR__ . '/includes/footer.php';
    return;
}
$chartUrl = 'patient_detail.php?id=' . urlencode($patient['id']);

$letters = new Letters($pdo, $tenantId);
$templates = (new LetterTemplates($pdo, $tenantId))->all(true);
$contactSvc = new Contacts($pdo, $tenantId);
$contacts = $contactSvc->all();

$letterId = trim((string) ($_GET['id'] ?? ''));
$letter = $letterId !== '' ? $letters->find($letterId) : null;
if ($letter !== null && $letter['patient_id'] !== $patient['id']) {
    $letter = null;
}
$contactId = $letter ? (string) ($letter['contact_id'] ?? '') : trim((string) ($_GET['contact'] ?? ''));
$contact = $contactId !== '' ? $contactSvc->find($contactId) : null;
$contactId = $contact ? $contact['id'] : '';
if ($contact && !in_array($contact['id'], array_column($contacts, 'id'), true)) {
    $contacts[] = $contact; // an archived contact stays on a letter already addressed to them
}

$subject = '';
$body = '';
$templateId = '';
$editing = $letter !== null;
$started = $editing;
if ($editing) {
    $subject = (string) $letter['subject'];
    $body = (string) $letter['body'];
    $templateId = (string) ($letter['template_id'] ?? '');
} elseif (isset($_GET['start'])) {
    $started = true;
    $tpl = null;
    foreach ($templates as $t) {
        if ($t['id'] === (string) ($_GET['template'] ?? '')) { $tpl = $t; }
    }
    if ($tpl) {
        $templateId = $tpl['id'];
        $values = Letters::mergeValues($patient, nxAttendingDoctor($pdo) ?: ['name' => $_SESSION['user_name'] ?? ''], nxClinicName(), $contact, new DateTimeImmutable('today'));
        $subject = LetterTemplates::merge($tpl['subject'], $values);
        $body = LetterTemplates::merge($tpl['body'], $values);
    }
}
$patientName = trim($patient['first_name'] . ' ' . $patient['last_name']);
$contactLabel = static fn(array $c) => $c['name'] . ($c['organisation'] !== '' ? ', ' . $c['organisation'] : '') . ' (' . $c['type'] . ')';
?>

<div class="max-w-3xl mx-auto">
    <div class="mb-4">
        <a href="<?= $e($chartUrl) ?>" class="text-[13px] text-blue-700 hover:underline">&larr; Back to <?= $e($patientName) ?>'s chart</a>
        <h1 class="nx-page-title mt-1"><?= $editing ? 'Edit letter' : 'Write a letter' ?></h1>
        <p class="nx-page-sub"><?= $e($patientName) ?> &middot; <?= $e($patient['mrn']) ?></p>
    </div>

<?php if (!$started): ?>
    <form method="GET" action="letter_write.php" class="bg-white border border-slate-200 rounded-2xl shadow-2xs p-4 space-y-3">
        <input type="hidden" name="patient_id" value="<?= $e($patient['id']) ?>">
        <input type="hidden" name="start" value="1">
        <div>
            <label class="form-label" for="w-template">Template</label>
            <select id="w-template" name="template" class="form-select w-full">
                <option value="">Blank letter (no template)</option>
                <?php foreach ($templates as $t): ?>
                    <option value="<?= $e($t['id']) ?>"><?= $e($t['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="form-label" for="w-contact">Addressed to (optional)</label>
            <select id="w-contact" name="contact" class="form-select w-full">
                <option value="">Nobody in particular</option>
                <?php foreach ($contacts as $c): ?>
                    <option value="<?= $e($c['id']) ?>"><?= $e($contactLabel($c)) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if (!$contacts): ?><p class="text-[11px] text-slate-500 mt-1">No contacts yet. <a class="text-blue-700 hover:underline" href="contacts.php?new=1">Add one</a> to address letters to them.</p><?php endif; ?>
        </div>
        <button type="submit" class="btn-primary">Start letter</button>
    </form>
<?php else: ?>
    <form action="actions/letter_save.php" method="POST" class="bg-white border border-slate-200 rounded-2xl shadow-2xs p-4 space-y-3">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <input type="hidden" name="patient_id" value="<?= $e($patient['id']) ?>">
        <input type="hidden" name="letter_id" value="<?= $e($editing ? $letter['id'] : '') ?>">
        <input type="hidden" name="template_id" value="<?= $e($templateId) ?>">
        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
            <div>
                <label class="form-label" for="l-subject">Subject</label>
                <input id="l-subject" type="text" name="subject" maxlength="255" value="<?= $e($subject) ?>" class="form-input w-full">
            </div>
            <div>
                <label class="form-label" for="l-contact">Addressed to</label>
                <select id="l-contact" name="contact_id" class="form-select w-full">
                    <option value="">Nobody in particular</option>
                    <?php foreach ($contacts as $c): ?>
                        <option value="<?= $e($c['id']) ?>" <?= $contactId === $c['id'] ? 'selected' : '' ?>><?= $e($contactLabel($c)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <div>
            <label class="form-label" for="l-body">Letter</label>
            <textarea id="l-body" name="body" rows="18" required maxlength="20000" class="form-textarea w-full"><?= $e($body) ?></textarea>
            <p class="text-[11px] text-slate-500 mt-1">Formatting: **bold**, *italic*, a line starting with "- " for a bullet, and a blank line between paragraphs. Check anything still in {{double braces}} before saving.</p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            <button type="submit" name="then" value="chart" class="btn-primary">Save letter</button>
            <button type="submit" name="then" value="print" class="btn-secondary">
                <span class="material-symbols-outlined text-[18px]">print</span>
                <span>Save and print</span>
            </button>
            <a href="<?= $e($chartUrl) ?>" class="btn-secondary">Cancel</a>
        </div>
    </form>
<?php endif; ?>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
