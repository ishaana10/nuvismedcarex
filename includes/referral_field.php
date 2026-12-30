<?php
/**
 * "Referred by" on the patient forms: how the patient heard about the clinic,
 * and optionally which contact referred them. Draws on the clinic's own
 * lists (Referral sources page, Contacts page).
 *
 * Set before including: $pf (patient row or posted values), $pfKey (id prefix),
 * and the form control classes $inp / $sel / $lbl from patient_form_fields.php.
 */
$rfTenant = \ClinicFlow\Shared\TenantContext::getTenantId();
$rfSources = [];
$rfContacts = [];
try {
    $rfSources = (new \ClinicFlow\Services\ReferralSources($pdo, $rfTenant))->all();
    $rfContacts = (new \ClinicFlow\Services\Contacts($pdo, $rfTenant))->all();
} catch (\Throwable $rfErr) {
    error_log('[referral_field] ' . $rfErr->getMessage()); // tables missing until the migration runs
}
$rfSource = (string) ($pf['referral_source_id'] ?? '');
$rfContact = (string) ($pf['referral_contact_id'] ?? '');
?>
<?php if ($rfSources): ?>
        <div>
            <label class="<?= $lbl ?>" for="<?= htmlspecialchars($pfKey) ?>-referral-source">Referred by (how they heard of us)</label>
            <select name="referral_source_id" id="<?= htmlspecialchars($pfKey) ?>-referral-source" class="<?= $sel ?>">
                <option value="">Not recorded</option>
                <?php foreach ($rfSources as $rfS):
                    if (!$rfS['is_active'] && $rfS['id'] !== $rfSource) continue; ?>
                    <option value="<?= htmlspecialchars($rfS['id']) ?>" <?= $rfSource === $rfS['id'] ? 'selected' : '' ?>><?= htmlspecialchars($rfS['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="<?= $lbl ?>" for="<?= htmlspecialchars($pfKey) ?>-referral-contact">Referring doctor or organisation <span class="font-medium text-slate-500">(optional)</span></label>
            <select name="referral_contact_id" id="<?= htmlspecialchars($pfKey) ?>-referral-contact" class="<?= $sel ?>">
                <option value="">None</option>
                <?php foreach ($rfContacts as $rfC): ?>
                    <option value="<?= htmlspecialchars($rfC['id']) ?>" <?= $rfContact === $rfC['id'] ? 'selected' : '' ?>><?= htmlspecialchars($rfC['name'] . ($rfC['organisation'] !== '' ? ', ' . $rfC['organisation'] : '')) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
<?php endif; ?>
