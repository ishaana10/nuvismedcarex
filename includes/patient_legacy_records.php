<?php
/**
 * "Old records" card on the patient chart: scanned or photographed records added from paper files,
 * with View and Download for anyone who may open documents.
 * Expects $patient, $lrFiles, $lrCanUpload, $lrPlanLocked (patient_detail.php).
 */
if (!function_exists('nxCan') || !nxCan('documents', 'view')) { return; }
if (empty($lrFiles) && !$lrCanUpload) { return; }
?>
<section class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-6 shadow-xs" aria-labelledby="old-records-title">
    <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
        <h3 id="old-records-title" class="text-sm font-bold text-on-surface flex items-center gap-2">
            <span class="material-symbols-outlined text-primary text-base" aria-hidden="true">upload_file</span>
            <span>Old records<?= $lrFiles ? ' (' . count($lrFiles) . ')' : '' ?></span>
        </h3>
        <?php if ($lrCanUpload): ?>
            <button type="button" data-on-click="document.getElementById('legacyRecordsModal').classList.remove('hidden')" class="text-xs font-semibold text-primary hover:underline">Upload old records</button>
        <?php elseif ($lrPlanLocked): ?>
            <span class="text-[11px] text-slate-500">Uploading is included in higher plans</span>
        <?php endif; ?>
    </div>
    <?php if (!$lrFiles): ?>
        <p class="text-xs text-outline text-center py-4">No old records have been uploaded for this patient yet.</p>
    <?php else: ?>
        <ul class="divide-y divide-slate-100 text-xs">
            <?php foreach ($lrFiles as $lf):
                $lrName = (string) ($lf['original_name'] ?? 'Record');
                $lrId = (string) ($lf['id'] ?? '');
                $lrKb = max(1, (int) round(((int) ($lf['file_size'] ?? 0)) / 1024));
                $lrState = (string) ($lf['remote_status'] ?? '');
            ?>
                <li class="py-2.5">
                    <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1.5">
                        <div class="min-w-0">
                            <p class="font-semibold text-slate-800 break-words"><?= htmlspecialchars($lrName) ?></p>
                            <p class="text-[11px] text-slate-500">
                                <?= htmlspecialchars(date('j M Y', strtotime((string) ($lf['created_at'] ?? 'now')))) ?>
                                · <?= $lrKb >= 1024 ? round($lrKb / 1024, 1) . ' MB' : $lrKb . ' KB' ?>
                                <?php if (!empty($lf['uploaded_by'])): ?>· <?= htmlspecialchars((string) $lf['uploaded_by']) ?><?php endif; ?>
                            </p>
                        </div>
                        <div class="flex items-center gap-2">
                            <?php if ($lrState === 'synced'): ?>
                                <span class="inline-flex px-2 py-0.5 rounded-full bg-emerald-100 text-emerald-800 text-[10px] font-bold">In cloud</span>
                            <?php elseif ($lrState === 'failed'): ?>
                                <span class="inline-flex px-2 py-0.5 rounded-full bg-amber-100 text-amber-800 text-[10px] font-bold">Cloud copy failed</span>
                            <?php else: ?>
                                <span class="inline-flex px-2 py-0.5 rounded-full bg-slate-100 text-slate-700 text-[10px] font-bold">On this server</span>
                            <?php endif; ?>
                            <button type="button" data-on-click="openDocumentViewer('<?= htmlspecialchars($lrId) ?>', '<?= htmlspecialchars(addslashes($lrName)) ?>')" class="px-2.5 py-1 bg-primary text-white text-[11px] font-bold rounded-lg hover:bg-primary/90">View</button>
                            <a href="actions/view_file.php?id=<?= urlencode($lrId) ?>&amp;download=1" class="px-2.5 py-1 border border-slate-300 text-slate-700 text-[11px] font-bold rounded-lg hover:bg-slate-50" aria-label="Download <?= htmlspecialchars($lrName) ?>">Download</a>
                        </div>
                    </div>
                    <?php if ($lrState === 'failed' && !empty($lf['remote_error'])): ?>
                        <p class="mt-1 text-[11px] text-amber-800">Not copied to the cloud: <?= htmlspecialchars(mb_substr((string) $lf['remote_error'], 0, 160)) ?></p>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
