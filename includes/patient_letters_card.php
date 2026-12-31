<?php
/**
 * Letters on a patient's chart: the list, and a link to write a new one.
 * Set before including: $pdo, $patientId (or $patient['id']).
 */
$lcTenant = \ClinicFlow\Shared\TenantContext::getTenantId();
$lcPatientId = (string) ($patientId ?? ($patient['id'] ?? ''));
$lcLetters = [];
if ($lcPatientId !== '' && nxCan('encounters', 'view')) {
    try {
        $lcLetters = (new \ClinicFlow\Services\Letters($pdo, $lcTenant))->forPatient($lcPatientId);
    } catch (\Throwable $lcErr) {
        error_log('[patient_letters_card] ' . $lcErr->getMessage()); // table missing until the migration runs
    }
}
if ($lcPatientId !== '' && nxCan('encounters', 'view')): ?>
        <!-- Letters Card -->
        <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-5 shadow-xs">
            <div class="flex items-center justify-between mb-4">
                <h2 class="text-base font-bold text-on-surface flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary">mail</span>
                    <span>Letters</span>
                </h2>
                <?php if (nxCan('encounters', 'edit')): ?>
                <a href="letter_write.php?patient_id=<?= urlencode($lcPatientId) ?>" class="text-xs font-bold text-primary hover:underline flex items-center gap-1">
                    <span class="material-symbols-outlined text-sm">add</span> Write a letter
                </a>
                <?php endif; ?>
            </div>
            <?php if (!$lcLetters): ?>
                <div class="p-6 text-center text-outline text-xs bg-surface-container-low/50 rounded-xl">No letters have been written for this patient yet.</div>
            <?php else: ?>
                <div class="space-y-3">
                    <?php foreach ($lcLetters as $lcLetter): ?>
                        <div class="p-4 rounded-xl bg-surface-container-low/40 border border-outline-variant/20 flex flex-col md:flex-row md:items-center justify-between gap-3">
                            <div class="space-y-1 min-w-0">
                                <p class="font-bold text-xs text-on-surface break-words"><?= htmlspecialchars($lcLetter['subject'] !== '' ? $lcLetter['subject'] : 'Letter') ?></p>
                                <p class="text-[11px] text-outline">
                                    <?= htmlspecialchars(date('d M Y', strtotime((string) $lcLetter['created_at']))) ?>
                                    &bull; By <?= htmlspecialchars((string) $lcLetter['doctor_name']) ?>
                                    <?php if (!empty($lcLetter['contact_name'])): ?>&bull; To <?= htmlspecialchars((string) $lcLetter['contact_name']) ?><?php endif; ?>
                                    <?php if (!empty($lcLetter['emailed_at'])): ?>&bull; Emailed<?php endif; ?>
                                </p>
                            </div>
                            <div class="flex items-center gap-2">
                                <a href="print_letter.php?id=<?= urlencode($lcLetter['id']) ?>" target="_blank" rel="noopener" class="px-3 py-1.5 bg-surface-container-highest text-on-surface text-xs font-bold rounded-lg hover:bg-surface-variant transition flex items-center gap-1">
                                    <span class="material-symbols-outlined text-sm">print</span> Print / View
                                </a>
                                <?php if (nxCan('encounters', 'edit')): ?>
                                <a href="letter_write.php?patient_id=<?= urlencode($lcPatientId) ?>&amp;id=<?= urlencode($lcLetter['id']) ?>" class="px-3 py-1.5 bg-surface-container-highest text-on-surface text-xs font-bold rounded-lg hover:bg-surface-variant transition flex items-center gap-1">
                                    <span class="material-symbols-outlined text-sm">edit</span> Edit
                                </a>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
<?php endif; ?>
