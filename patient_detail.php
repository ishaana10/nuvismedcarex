<?php
$patientId = $_GET['id'] ?? 'pat-1';

require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/pagination.php';
$pdo = getDB();

// A patient's chart (history, visits, results, notes) is for doctors and administrators
// (the "Patient charts" permission). Checked before anything about the patient is read.
require_once __DIR__ . '/includes/security.php';
requireAuth();
requireAccess('charts', 'view');

// Only a patient of the clinic being worked in
$stmt = $pdo->prepare("SELECT * FROM patients WHERE id = ? AND tenant_id = ?");
$stmt->execute([$patientId, \ClinicFlow\Shared\TenantContext::getTenantId()]);
$patient = $stmt->fetch();

if (!$patient) {
    header("Location: patients.php");
    exit;
}

// Immutable Read Audit Log
try {
    $auditService = \ClinicFlow\Shared\Container::getInstance()->get(\ClinicFlow\Services\AuditService::class);
    $auditService->logPatientRead($patient['id'], "Viewed patient medical chart for " . $patient['first_name'] . " " . $patient['last_name']);
} catch (\Throwable $e) {
    // Ignore audit log error if container unavailable
}

$pageTitle = htmlspecialchars($patient['first_name'] . ' ' . $patient['last_name']) . " - Patient Chart";
$activePage = "patients";
include __DIR__ . '/includes/header.php';

// Fetch active inventory items for invoice creation in past encounters
$currentTenantId = \ClinicFlow\Shared\TenantContext::getTenantId();
$inventoryStmt = $pdo->prepare("SELECT id, name, sku, current_stock, unit_price, tax_code FROM inventory WHERE tenant_id = ? AND is_active = 1 ORDER BY name ASC");
$inventoryStmt->execute([$currentTenantId]);
$inventoryList = $inventoryStmt->fetchAll();

// Fetch past visits with linked invoice statuses
$pvStmt = $pdo->prepare("
    SELECT pv.*, i.id as invoice_id, i.invoice_number, i.status as invoice_status, i.amount as invoice_amount, i.patient_owed as invoice_patient_owed
    FROM past_visits pv
    LEFT JOIN invoices i ON (pv.visit_id = i.ref_no OR pv.visit_id = i.id OR (i.patient_id = pv.patient_id AND i.service_date = pv.visit_date)) AND i.tenant_id = pv.tenant_id
    WHERE pv.patient_id = ? AND pv.tenant_id = ?
    GROUP BY pv.id
    ORDER BY pv.id DESC
");
$pvStmt->execute([$patientId, $currentTenantId]);
$pastVisits = $pvStmt->fetchAll();

// Visit records keep the readings and the SOAP note encrypted. Open them here
// so the record window and the vitals history show what was saved.
$readJson = static function ($raw): array {
    if ($raw === null || $raw === '') {
        return [];
    }
    $plain = \ClinicFlow\Utils\Encryption::decrypt((string) $raw);
    $data = json_decode((string) $plain, true);
    if (!is_array($data)) {
        $data = json_decode((string) $raw, true);
    }
    return is_array($data) ? $data : [];
};
foreach ($pastVisits as &$__pv) {
    $__v = $readJson($__pv['vitals'] ?? null);
    $__pv['vitals_view'] = \ClinicFlow\Services\VitalsUnits::describe($__v);
    $__pv['soap_notes'] = json_encode($readJson($__pv['soap_notes'] ?? null));
    unset($__pv['vitals']);
}
unset($__pv);
// Addenda (decrypted here) and who may add one
$visitAddenda = [];
$nxEncounterSvc = new \ClinicFlow\Services\EncounterService($pdo);
foreach ($pastVisits as $__pvRow) {
    $visitAddenda[$__pvRow['id']] = $nxEncounterSvc->getAddenda($__pvRow['id'], $currentTenantId);
}
$canAddAddendum = nxIsClinician() && nxCan('encounters', 'edit');
// Old records upload: its own plan feature. People who could upload documents but whose plan leaves it out see why.
$lrCanUpload = nxCan('legacy_records', 'edit');
$lrPlanLocked = false;
$lrFiles = [];
if (nxCan('documents', 'view')) {
    try {
        if ($lrCanUpload) {
            $lrFiles = (new \ClinicFlow\Services\LegacyRecordService(
                $pdo,
                \ClinicFlow\Shared\Container::getInstance()->get(\ClinicFlow\Services\FileUploadService::class),
                new \ClinicFlow\Services\UploadCompressor()
            ))->forPatient((string) $patient['id']);
        } elseif (nxCan('documents', 'edit')) {
            $lrPlan = $pdo->prepare("SELECT plan FROM tenants WHERE id = ? LIMIT 1");
            $lrPlan->execute([\ClinicFlow\Shared\TenantContext::getTenantId()]);
            $lrPlanLocked = (new \ClinicFlow\Services\PlanService($pdo))->excludes((string) $lrPlan->fetchColumn(), 'legacy_records');
        }
    } catch (\Throwable $e) {
        error_log('[patient chart] old records: ' . $e->getMessage());
    }
}
$__cur = function_exists('nxCurrencySymbol') ? nxCurrencySymbol() : '$';

$totalPastVisitsCount = count($pastVisits);
$paginationPV = getPaginationParams(5, [5, 10, 25], $pdo);
$paginatedPastVisits = array_slice($pastVisits, $paginationPV['offset'], $paginationPV['limit']);

// Fetch appointments
$aptStmt = $pdo->prepare("SELECT * FROM appointments WHERE patient_id = ? AND tenant_id = ? ORDER BY appointment_date DESC");
$aptStmt->execute([$patientId, \ClinicFlow\Shared\TenantContext::getTenantId()]);
$patientAppts = $aptStmt->fetchAll();

// Fetch Lab Orders
$labOrderService = \ClinicFlow\Shared\Container::getInstance()->get(\ClinicFlow\Services\LabOrderService::class);
$patientLabOrders = $labOrderService->getOrdersByPatient($patientId);

$totalLabOrdersCount = count($patientLabOrders);
$paginationLab = getPaginationParams(5, [5, 10, 25], $pdo);
$paginatedLabOrders = array_slice($patientLabOrders, $paginationLab['offset'], $paginationLab['limit']);

// Fetch Medical Certificates
$mcStmt = $pdo->prepare("SELECT * FROM medical_certificates WHERE patient_id = ? AND tenant_id = ? ORDER BY issue_date DESC, created_at DESC");
$mcStmt->execute([$patientId, \ClinicFlow\Shared\TenantContext::getTenantId()]);
$medCerts = $mcStmt->fetchAll();

$totalMedCertsCount = count($medCerts);
$paginationMC = getPaginationParams(5, [5, 10, 25], $pdo);
$paginatedMedCerts = array_slice($medCerts, $paginationMC['offset'], $paginationMC['limit']);

// Fetch default settings for Medical Certificate modal defaults
// Settings for the active clinic (its own values over the shared defaults)
$settings = nxSettings();
$clinicSettings = [];
$clinicSettings = $settings;
?>

<!-- Patient Header Card -->
<div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-6 mb-6 shadow-xs">
    <div class="flex flex-col md:flex-row items-start md:items-center justify-between gap-6">
        <div class="flex items-center gap-4">
            <?php if (!empty($patient['avatar'])): ?>
                <img src="<?= htmlspecialchars($patient['avatar']) ?>" class="w-16 h-16 rounded-2xl object-cover border-2 border-primary/20 shadow-xs" alt="Avatar">
            <?php else: ?>
                <div class="w-16 h-16 rounded-2xl bg-primary text-white font-bold text-2xl flex items-center justify-center shadow-xs">
                    <?= htmlspecialchars($patient['initials'] ?: 'P') ?>
                </div>
            <?php endif; ?>
            <div>
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <h1 class="text-2xl font-bold text-on-surface min-w-0 break-words"><?= htmlspecialchars($patient['first_name'] . ' ' . $patient['last_name']) ?></h1>
                    <span class="px-2.5 py-0.5 rounded-full bg-primary-fixed text-on-primary-fixed text-xs font-bold font-mono">
                        <?= htmlspecialchars($patient['mrn']) ?>
                    </span>
                </div>
                <p class="text-xs text-outline mt-1 font-medium">
                    <?= htmlspecialchars($patient['age']) ?> Yrs • <?= htmlspecialchars($patient['gender']) ?> • DOB: <?= htmlspecialchars($patient['dob']) ?> • Blood: <?= htmlspecialchars($patient['blood_group'] ?: 'O+') ?>
                </p>
                <?php $hdrIds = \ClinicFlow\Services\PatientIdentifiers::forPatient($pdo, \ClinicFlow\Shared\TenantContext::getTenantId(), (string) $patient['id']); ?>
                <?php if ($hdrIds): ?>
                <p class="text-[11px] text-outline mt-1 flex flex-wrap gap-x-3 gap-y-0.5">
                    <?php foreach ($hdrIds as $hid): ?><span><?= htmlspecialchars($hid['type']) ?>: <span class="font-mono font-semibold text-on-surface"><?= htmlspecialchars($hid['number']) ?></span></span><?php endforeach; ?>
                </p>
                <?php endif; ?>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-3">
            <button data-on-click="document.getElementById('editPatientModal').classList.remove('hidden')" class="px-4 py-2 bg-slate-800 text-white text-xs font-semibold rounded-xl hover:bg-slate-900 transition shadow-xs flex items-center gap-2">
                <span class="material-symbols-outlined text-base">edit</span>
                <span>Edit Patient Info</span>
            </button>
            <?php if ($lrCanUpload): ?>
                <button type="button" data-on-click="document.getElementById('legacyRecordsModal').classList.remove('hidden')" class="px-4 py-2 bg-white text-slate-800 border border-slate-300 text-xs font-semibold rounded-xl hover:bg-slate-50 transition shadow-xs flex items-center gap-2">
                    <span class="material-symbols-outlined text-base" aria-hidden="true">upload_file</span>
                    <span>Upload old records</span>
                </button>
            <?php elseif ($lrPlanLocked): ?>
                <span class="px-4 py-2 bg-slate-100 text-slate-600 border border-slate-200 text-xs font-semibold rounded-xl flex items-center gap-2 cursor-not-allowed" title="Uploading old records is included in higher plans. Ask us about upgrading.">
                    <span class="material-symbols-outlined text-base" aria-hidden="true">lock</span>
                    <span>Upload old records <span class="font-normal">(higher plans)</span></span>
                </span>
            <?php endif; ?>
            <?php // A medical certificate is a clinician's statement ?>
            <?php if (nxCan('encounters', 'edit') && nxIsClinician()): ?>
                <button data-on-click="document.getElementById('issueMedCertModal').classList.remove('hidden')" class="px-4 py-2 bg-emerald-600 text-white text-xs font-semibold rounded-xl hover:bg-emerald-700 transition shadow-xs flex items-center gap-2">
                    <span class="material-symbols-outlined text-base">workspace_premium</span>
                    <span>Issue Certificate</span>
                </button>
            <?php endif; ?>
            <?php if (nxCan('encounters', 'edit') && nxIsClinician()): ?>
                <a href="clinical_visit.php?patient_id=<?= htmlspecialchars($patient['id']) ?>" class="px-4 py-2 bg-primary text-white text-xs font-semibold rounded-xl hover:bg-primary/90 transition shadow-xs flex items-center gap-2">
                    <span class="material-symbols-outlined text-base">clinical_notes</span>
                    <span>Start Encounter</span>
                </a>
            <?php endif; ?>
            <a href="appointment.php?action=book&patient_id=<?= htmlspecialchars($patient['id']) ?>" class="px-4 py-2 bg-primary-container text-white text-xs font-semibold rounded-xl hover:bg-primary-container/90 transition shadow-xs flex items-center gap-2">
                <span class="material-symbols-outlined text-base">calendar_add_on</span>
                <span>Schedule Visit</span>
            </a>
        </div>
    </div>
</div>

<!-- Grid Layout: Overview & History -->
<div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
    <!-- Left Column: Patient Details & Medical Alert -->
    <div class="space-y-6">
        <!-- Medical Overview -->
        <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-5 shadow-xs">
            <h2 class="text-sm font-bold text-on-surface mb-3 uppercase tracking-wider text-outline">Clinical Overview</h2>

            <div class="space-y-4 text-xs">
                <div>
                    <label class="font-bold text-slate-500 block mb-1">Known Allergies</label>
                    <?php if (!empty($patient['known_allergies']) && $patient['known_allergies'] !== 'None'): ?>
                        <div class="p-2.5 rounded-xl bg-amber-50 text-amber-900 border border-amber-200 font-medium flex items-center gap-2">
                            <span class="material-symbols-outlined text-amber-600 text-base">warning</span>
                            <span><?= htmlspecialchars($patient['known_allergies']) ?></span>
                        </div>
                    <?php else: ?>
                        <div class="text-slate-600">No known drug allergies (NKDA)</div>
                    <?php endif; ?>
                </div>

                <div>
                    <label class="font-bold text-slate-500 block mb-1">Past medical History / Medication History</label>
                    <div class="p-2.5 rounded-xl bg-surface-container-low font-medium text-on-surface">
                        <?= htmlspecialchars($patient['chronic_conditions'] ?: 'None documented') ?>
                    </div>
                </div>

                <div>
                    <label class="font-bold text-slate-500 block mb-1">Clinical Notes</label>
                    <div class="p-2.5 rounded-xl bg-surface-container-low font-medium text-on-surface-variant">
                        <?= htmlspecialchars($patient['clinical_notes'] ?: 'No additional notes.') ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Insurance & Contact Info -->
        <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-5 shadow-xs">
            <h2 class="text-sm font-bold text-on-surface mb-3 uppercase tracking-wider text-outline">Contact & Insurance</h2>

            <div class="space-y-3 text-xs">
                <div>
                    <span class="text-slate-500 font-semibold block">Phone</span>
                    <span class="font-bold text-on-surface"><?= htmlspecialchars($patient['phone']) ?></span>
                </div>
                <div>
                    <span class="text-slate-500 font-semibold block">Email</span>
                    <span class="font-medium text-on-surface"><?= htmlspecialchars($patient['email']) ?></span>
                </div>
                <div>
                    <span class="text-slate-500 font-semibold block">Address</span>
                    <span class="font-medium text-on-surface"><?= htmlspecialchars($patient['address']) ?></span>
                </div>
                <div class="pt-2 border-t border-slate-100">
                    <span class="text-slate-500 font-semibold block">Insurance Provider</span>
                    <span class="font-bold text-primary"><?= htmlspecialchars($patient['insurance_provider'] ?: 'Self Pay') ?></span>
                    <p class="text-[11px] text-slate-500 font-mono">Policy: <?= htmlspecialchars($patient['insurance_policy_number'] ?: 'N/A') ?></p>
                </div>
            </div>
        </div>
    </div>

    <!-- Right Column: Past Encounters & Medical Certificates -->
    <div class="lg:col-span-2 space-y-6">
        <!-- Lab & Diagnostic Orders Component -->
        <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-5 shadow-xs">
            <div class="flex items-center justify-between mb-3">
                <h3 class="font-bold text-sm text-on-surface flex items-center gap-2">
                    <span class="material-symbols-outlined text-primary text-base">science</span>
                    <span>Lab & Diagnostic Orders</span>
                </h3>
                <button type="button" data-on-click="openModal('modal-add-lab-order')" class="px-2.5 py-1 bg-primary text-white text-xs font-semibold rounded-lg hover:bg-primary/90 flex items-center gap-1">
                    <span class="material-symbols-outlined text-sm">add</span>
                    <span>Order Test</span>
                </button>
            </div>
            <?php if (empty($patientLabOrders)): ?>
                <p class="text-xs text-outline italic">No lab or diagnostic orders recorded for this patient.</p>
            <?php else: ?>
                <div class="space-y-3">
                    <?php foreach ($paginatedLabOrders as $lo): ?>
                        <div class="p-3 bg-surface-container-low rounded-xl border border-outline-variant/30 text-xs space-y-2">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <span class="font-bold text-on-surface text-sm"><?= htmlspecialchars($lo['test_name']) ?></span>
                                    <span class="text-outline text-[11px] block"><?= htmlspecialchars($lo['category']) ?> • Ordered by <?= htmlspecialchars($lo['ordered_by']) ?> on <?= date('M d, Y', strtotime($lo['created_at'])) ?></span>
                                </div>
                                <div class="flex items-center gap-2">
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= $lo['status'] === 'Completed' ? ($lo['is_abnormal'] ? 'bg-red-100 text-red-800' : 'bg-emerald-100 text-emerald-800') : 'bg-amber-100 text-amber-800' ?>">
                                        <?= htmlspecialchars($lo['status']) ?> <?= !empty($lo['is_abnormal']) ? '(Abnormal)' : '' ?>
                                    </span>
                                    <button type="button" data-on-click='openEditLabModal(<?= htmlspecialchars(json_encode($lo), ENT_QUOTES) ?>)' class="px-2 py-1 bg-primary text-white hover:bg-primary/90 rounded-lg text-[11px] font-bold flex items-center gap-1 transition">
                                        <span class="material-symbols-outlined text-xs">edit</span> View / Edit
                                    </button>
                                    <?php if (!empty($lo['result_file_id'])): ?>
                                        <button type="button" data-on-click="openDocumentViewer('<?= htmlspecialchars($lo['result_file_id']) ?>', '<?= htmlspecialchars(addslashes($lo['test_name'] ?? 'Lab Result')) ?>')" class="px-2 py-1 bg-amber-600 hover:bg-amber-700 text-white rounded-lg text-[11px] font-bold flex items-center gap-1 transition shadow-2xs">
                                            <span class="material-symbols-outlined text-xs">attach_file</span> View Result File
                                        </button>
                                    <?php elseif (!empty($lo['result_file_path'])): ?>
                                        <a href="<?= htmlspecialchars($lo['result_file_path']) ?>" target="_blank" class="px-2 py-1 bg-amber-600 hover:bg-amber-700 text-white rounded-lg text-[11px] font-bold flex items-center gap-1 transition shadow-2xs">
                                            <span class="material-symbols-outlined text-xs">attachment</span> View Result File
                                        </a>
                                    <?php endif; ?>
                                    <a href="print_lab_order.php?id=<?= htmlspecialchars($lo['id']) ?>" target="_blank" class="px-2 py-1 bg-slate-200 hover:bg-slate-300 text-slate-800 rounded-lg text-[11px] font-bold flex items-center gap-1 transition">
                                        <span class="material-symbols-outlined text-xs">print</span> Print
                                    </a>
                                </div>
                            </div>

                            <?php if (!empty($lo['items'])): ?>
                                <div class="pl-2 border-l-2 border-primary/30 space-y-1 my-1">
                                    <p class="text-[10px] font-bold text-outline uppercase">Order Items (<?= count($lo['items']) ?>)</p>
                                    <?php foreach ($lo['items'] as $item): ?>
                                        <div class="flex items-center justify-between text-[11px]">
                                            <span class="font-medium text-slate-700">• <?= htmlspecialchars($item['test_name']) ?> <span class="text-slate-400">(<?= htmlspecialchars($item['category']) ?>)</span></span>
                                            <span class="text-slate-500 italic"><?= htmlspecialchars($item['instructions'] ?: 'Standard') ?></span>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            <?php endif; ?>

                            <?php if (!empty($lo['results'])): ?>
                                <div class="p-2 bg-white rounded-lg border border-outline-variant/20 text-[11px]">
                                    <span class="font-bold text-slate-700">Results:</span>
                                    <span class="text-slate-800 font-mono"><?= htmlspecialchars($lo['results']) ?></span>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?= renderPagination($totalLabOrdersCount, $paginationLab['page'], $paginationLab['limit'], 'patient_detail.php', ['id' => $patientId], [5, 10, 25]) ?>
            <?php endif; ?>
        </div>

        <!-- Medical Certificates Card -->
        <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-5 shadow-xs">
            <div class="flex items-center justify-between mb-4">
                <h2 class="text-base font-bold text-on-surface flex items-center gap-2">
                    <span class="material-symbols-outlined text-emerald-600">workspace_premium</span>
                    <span>Issued Medical Certificates</span>
                </h2>
                <button data-on-click="document.getElementById('issueMedCertModal').classList.remove('hidden')" class="text-xs font-bold text-emerald-600 hover:text-emerald-700 flex items-center gap-1">
                    <span class="material-symbols-outlined text-sm">add</span> Issue New Certificate
                </button>
            </div>

            <?php if (empty($medCerts)): ?>
                <div class="p-6 text-center text-outline text-xs bg-surface-container-low/50 rounded-xl">
                    No medical certificates have been issued for this patient yet.
                </div>
            <?php else: ?>
                <div class="space-y-3">
                    <?php foreach ($paginatedMedCerts as $cert): ?>
                        <div class="p-4 rounded-xl bg-surface-container-low/40 border border-outline-variant/20 flex flex-col md:flex-row md:items-center justify-between gap-3">
                            <div class="space-y-1">
                                <div class="flex items-center gap-2">
                                    <span class="font-bold text-xs text-on-surface"><?= htmlspecialchars($cert['certificate_number']) ?></span>
                                    <span class="px-2 py-0.5 rounded text-[10px] font-bold bg-emerald-100 text-emerald-800">
                                        <?= htmlspecialchars($cert['fitness_status']) ?>
                                    </span>
                                </div>
                                <p class="text-xs text-on-surface-variant font-medium">
                                    <strong>Diagnosis:</strong> <?= htmlspecialchars($cert['diagnosis']) ?>
                                </p>
                                <p class="text-[11px] text-outline">
                                    Issued on <?= htmlspecialchars($cert['issue_date']) ?> • Attending: <?= htmlspecialchars($cert['doctor_name']) ?>
                                </p>
                            </div>
                            <div class="flex items-center gap-2">
                                <a href="print_medical_certificate.php?id=<?= urlencode($cert['id']) ?>" target="_blank" class="px-3 py-1.5 bg-surface-container-highest text-on-surface text-xs font-bold rounded-lg hover:bg-surface-variant transition flex items-center gap-1">
                                    <span class="material-symbols-outlined text-sm">print</span> Print / View
                                </a>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?= renderPagination($totalMedCertsCount, $paginationMC['page'], $paginationMC['limit'], 'patient_detail.php', ['id' => $patientId], [5, 10, 25]) ?>
            <?php endif; ?>
        </div>

        <?php include __DIR__ . '/includes/patient_letters_card.php'; ?>

        <!-- Past Encounters -->
        <?php
        $__hist = array_values(array_filter(array_slice($pastVisits, 0, 8), fn($r) => !empty($r['vitals_view'])));
        if ($__hist): ?>
        <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-5 shadow-xs" id="vitals-history">
            <h2 class="text-base font-bold text-on-surface mb-1 flex items-center gap-2">
                <span class="material-symbols-outlined text-primary">monitor_heart</span>
                <span>Vitals history</span>
            </h2>
            <p class="text-[11px] text-outline mb-3">Readings saved with each finished visit, newest first.</p>
            <ul class="divide-y divide-outline-variant/20">
                <?php foreach ($__hist as $__h):
                    $m = [];
                    foreach ($__h['vitals_view'] as [$__l, $__t]) { $m[$__l] = $__t; }
                    $cells = [
                        'BP'     => isset($m['BP']) ? str_replace(' mmHg', '', $m['BP']) : null,
                        'Pulse'  => isset($m['Pulse']) ? str_replace(' bpm', '', $m['Pulse']) : null,
                        'Temp'   => $m['Temp'] ?? null,
                        'SpO2'   => $m['SpO2'] ?? null,
                        'Weight' => $m['Weight'] ?? null,
                        'BMI'    => $m['BMI'] ?? null,
                    ]; ?>
                    <li class="py-2.5">
                        <p class="text-[11px] font-semibold text-slate-700 mb-1.5"><?= htmlspecialchars($__h['visit_date']) ?></p>
                        <dl class="nx-vh-grid font-mono text-xs text-slate-800">
                            <?php foreach ($cells as $__label => $__val): ?>
                                <div class="min-w-0">
                                    <dt class="text-[10px] text-slate-400 font-sans font-semibold"><?= htmlspecialchars($__label) ?></dt>
                                    <dd class="truncate"><?= $__val === null ? '–' : htmlspecialchars($__val) ?></dd>
                                </div>
                            <?php endforeach; ?>
                        </dl>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php endif; ?>

        <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-5 shadow-xs">
            <h2 class="text-base font-bold text-on-surface mb-4 flex items-center gap-2">
                <span class="material-symbols-outlined text-primary">history_edu</span>
                <span>Past Clinical Visits & Encounters</span>
            </h2>

            <?php if (empty($pastVisits)): ?>
                <div class="p-6 text-center text-outline text-xs bg-surface-container-low/50 rounded-xl">
                    No past visits archived for this patient yet.
                </div>
            <?php else: ?>
                <div class="space-y-4">
                    <?php foreach ($paginatedPastVisits as $pv): ?>
                        <div class="p-4 rounded-xl bg-surface-container-low/40 border border-outline-variant/20">
                            <div class="flex items-center justify-between mb-2">
                                <div class="flex items-center gap-2">
                                    <h3 class="font-bold text-xs text-on-surface"><?= htmlspecialchars($pv['title']) ?></h3>
                                    <?php if (!empty($pv['invoice_status'])): ?>
                                        <?php
                                        $invBadgeStyle = match($pv['invoice_status']) {
                                            'Paid' => 'bg-emerald-100 text-emerald-800',
                                            'Pending' => 'bg-amber-100 text-amber-800',
                                            'Overdue' => 'bg-red-100 text-red-800',
                                            default => 'bg-slate-200 text-slate-700'
                                        };
                                        ?>
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= $invBadgeStyle ?>">
                                            Invoiced (<?= htmlspecialchars($pv['invoice_status']) ?> - <?= htmlspecialchars($__cur) ?><?= number_format((float)($pv['invoice_amount'] ?? 0), 2) ?>)
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <span class="text-[11px] text-outline font-medium"><?= htmlspecialchars($pv['visit_date']) ?></span>
                            </div>
                            <p class="text-xs text-on-surface-variant mb-2"><?= htmlspecialchars($pv['summary']) ?></p>
                            <p class="text-[11px] text-slate-600 mb-2 flex items-center gap-1">
                                <span class="material-symbols-outlined text-sm text-emerald-700" aria-hidden="true">lock</span>
                                <?php if (!empty($pv['signed_at'])): ?>
                                    Signed by <strong><?= htmlspecialchars($pv['signed_by_name'] ?: $pv['doctor_name']) ?></strong>, <?= htmlspecialchars(date('j M Y, g:i a', strtotime($pv['signed_at']))) ?>. Locked.
                                <?php else: ?>
                                    Finalised and locked.
                                <?php endif; ?>
                            </p>
                            <?php $pvAddenda = $visitAddenda[$pv['id']] ?? []; ?>
                            <?php if ($pvAddenda || $canAddAddendum): ?>
                            <div class="mb-2 rounded-lg border border-slate-200 bg-white p-3 text-xs">
                                <?php if ($pvAddenda): ?>
                                    <h4 class="font-bold text-slate-700 mb-1.5">Addenda</h4>
                                    <ul class="space-y-2">
                                        <?php foreach ($pvAddenda as $ad): ?>
                                            <li class="border-l-2 border-primary/40 pl-2.5">
                                                <p class="whitespace-pre-line text-slate-800"><?= htmlspecialchars($ad['body']) ?></p>
                                                <p class="text-[10px] text-slate-500 mt-0.5"><?= htmlspecialchars($ad['author_name']) ?>, <?= htmlspecialchars(date('j M Y, g:i a', strtotime($ad['created_at']))) ?></p>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                                <?php if ($canAddAddendum): ?>
                                    <details class="<?= $pvAddenda ? 'mt-2 pt-2 border-t border-slate-100' : '' ?>">
                                        <summary class="cursor-pointer font-semibold text-primary">Add an addendum</summary>
                                        <form action="actions/visit_addendum_save.php" method="POST" class="mt-2 space-y-2">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(getCsrfToken()) ?>">
                                            <input type="hidden" name="patient_id" value="<?= htmlspecialchars($patientId) ?>">
                                            <input type="hidden" name="past_visit_id" value="<?= htmlspecialchars($pv['id']) ?>">
                                            <label for="addendum-<?= htmlspecialchars($pv['id']) ?>" class="block font-semibold text-slate-700">Addendum text</label>
                                            <textarea id="addendum-<?= htmlspecialchars($pv['id']) ?>" name="addendum" rows="3" maxlength="5000" required class="form-textarea w-full"></textarea>
                                            <p class="text-[10px] text-slate-500">Dated and signed with your name. The original visit stays as it was, and an addendum cannot be removed later.</p>
                                            <button type="submit" class="btn-secondary text-xs py-1.5 px-3">Save addendum</button>
                                        </form>
                                    </details>
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>
                            <div class="flex flex-wrap items-center justify-between gap-2 text-[11px] text-outline pt-2 border-t border-outline-variant/20">
                                <span>Attending: <strong class="text-slate-700"><?= htmlspecialchars($pv['doctor_name']) ?></strong></span>
                                <div class="flex items-center gap-2">
                                    <?php if (!empty($pv['invoice_id'])): ?>
                                        <button type="button" disabled class="px-3 py-1 bg-slate-300 text-slate-600 cursor-not-allowed font-bold text-xs rounded-lg flex items-center gap-1 shadow-xs opacity-75">
                                            <span class="material-symbols-outlined text-sm">check_circle</span>
                                            <span>Invoiced</span>
                                        </button>
                                        <a href="print_invoice.php?id=<?= htmlspecialchars($pv['invoice_id']) ?>" target="_blank" class="px-3 py-1 bg-emerald-600 text-white font-bold text-xs rounded-lg hover:bg-emerald-700 transition flex items-center gap-1 shadow-xs">
                                            <span class="material-symbols-outlined text-sm">receipt</span>
                                            <span>View Invoice</span>
                                        </a>
                                    <?php else: ?>
                                        <button type="button" data-on-click='openCreateInvoiceForVisit(<?= htmlspecialchars(json_encode($pv), ENT_QUOTES, "UTF-8") ?>)' class="px-3 py-1 bg-blue-700 text-white font-bold text-xs rounded-lg hover:bg-blue-800 transition flex items-center gap-1 shadow-xs">
                                            <span class="material-symbols-outlined text-sm">receipt_long</span>
                                            <span>Create Invoice</span>
                                        </button>
                                    <?php endif; ?>
                                    <button type="button" data-on-click='openPastVisitModal(<?= htmlspecialchars(json_encode($pv), ENT_QUOTES, "UTF-8") ?>)' class="px-3 py-1 bg-primary text-white font-bold text-xs rounded-lg hover:bg-primary/90 transition flex items-center gap-1 shadow-xs">
                                        <span class="material-symbols-outlined text-sm">visibility</span>
                                        <span>View Details</span>
                                    </button>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <?= renderPagination($totalPastVisitsCount, $paginationPV['page'], $paginationPV['limit'], 'patient_detail.php', ['id' => $patientId], [5, 10, 25]) ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Modal: Edit Patient Info -->
<div id="editPatientModal" class="fixed inset-0 bg-slate-900/60 backdrop-blur-xs z-50 flex items-center justify-center p-4 hidden overflow-y-auto">
    <div class="bg-white rounded-3xl max-w-2xl w-full shadow-2xl border border-slate-200 overflow-hidden my-8">
        <div class="px-6 py-4 bg-slate-900 text-white flex items-center justify-between">
            <h3 class="font-bold text-sm flex items-center gap-2">
                <span class="material-symbols-outlined text-primary text-base">person_edit</span>
                <span>Edit Patient Information</span>
            </h3>
            <button data-on-click="document.getElementById('editPatientModal').classList.add('hidden')" class="text-slate-400 hover:text-white">
                <span class="material-symbols-outlined">close</span>
            </button>
        </div>

        <form action="actions/patient_update.php" method="POST" class="p-6 space-y-4 text-xs">
            <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>">
            <input type="hidden" name="patient_id" value="<?= htmlspecialchars($patient['id']) ?>">

            <div class="space-y-6">
                <?php
                $pf = $patient; $pfNew = false; $pfKey = 'edit';
                $pfIds = \ClinicFlow\Services\PatientIdentifiers::forPatient($pdo, \ClinicFlow\Shared\TenantContext::getTenantId(), (string) $patient['id']);
                include __DIR__ . '/includes/patient_form_fields.php';
                ?>
            </div>

            <div class="flex items-center justify-end gap-3 pt-4 border-t border-slate-200">
                <button type="button" data-on-click="document.getElementById('editPatientModal').classList.add('hidden')" class="px-4 py-2 bg-slate-200 text-slate-700 font-semibold rounded-xl hover:bg-slate-300 transition">
                    Cancel
                </button>
                <button type="submit" class="px-5 py-2 bg-primary text-white font-bold rounded-xl hover:bg-primary/90 transition shadow-sm flex items-center gap-1.5">
                    <span class="material-symbols-outlined text-sm">save</span>
                    <span>Save Patient Changes</span>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: View Past Encounter Record -->
<div id="viewPastVisitModal" class="fixed inset-0 bg-slate-900/60 backdrop-blur-xs z-50 flex items-center justify-center p-4 hidden overflow-y-auto">
    <div class="bg-surface-container-lowest rounded-3xl max-w-2xl w-full shadow-2xl border border-outline-variant/30 overflow-hidden my-8">
        <div class="px-6 py-4 bg-primary text-white flex items-center justify-between">
            <div class="flex items-center gap-2">
                <span class="material-symbols-outlined text-lg">history_edu</span>
                <h3 class="font-bold text-sm" id="pv_modal_title">Past Clinical Encounter Details</h3>
            </div>
            <button type="button" data-on-click="closePastVisitModal()" class="text-white/80 hover:text-white">
                <span class="material-symbols-outlined">close</span>
            </button>
        </div>

        <div class="p-6 space-y-5 text-xs">
            <!-- Header Meta -->
            <div class="flex items-center justify-between pb-3 border-b border-slate-200">
                <div>
                    <span class="text-slate-500 font-semibold block text-[11px]">Encounter Date</span>
                    <span class="font-bold text-slate-800 text-sm" id="pv_modal_date">-</span>
                </div>
                <div class="text-right">
                    <span class="text-slate-500 font-semibold block text-[11px]">Attending Physician</span>
                    <span class="font-bold text-primary text-sm" id="pv_modal_doctor">-</span>
                </div>
            </div>

            <!-- Vitals Record -->
            <div id="pv_vitals_section" class="bg-surface-container-low p-4 rounded-2xl border border-outline-variant/30 space-y-2">
                <h4 class="font-bold text-slate-700 uppercase tracking-wider text-[11px] flex items-center gap-1.5">
                    <span class="material-symbols-outlined text-primary text-base">vital_signs</span>
                    <span>Vitals Summary</span>
                </h4>
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 font-mono font-medium text-slate-800" id="pv_vitals_content">
                    <!-- Populated dynamically -->
                </div>
            </div>

            <!-- SOAP Documentation -->
            <div class="bg-surface-container-low p-4 rounded-2xl border border-outline-variant/30 space-y-3">
                <h4 class="font-bold text-slate-700 uppercase tracking-wider text-[11px] flex items-center gap-1.5">
                    <span class="material-symbols-outlined text-primary text-base">edit_note</span>
                    <span>Clinical Notes & SOAP</span>
                </h4>
                <div class="space-y-2 text-slate-800">
                    <div>
                        <span class="font-bold text-slate-600 block">Subjective (Chief Complaint & History):</span>
                        <p class="mt-0.5 font-medium" id="pv_soap_subjective">None recorded.</p>
                    </div>
                    <div>
                        <span class="font-bold text-slate-600 block">Objective (Physical Exam):</span>
                        <p class="mt-0.5 font-medium" id="pv_soap_objective">None recorded.</p>
                    </div>
                    <div>
                        <span class="font-bold text-slate-600 block">Assessment / ICD Diagnosis:</span>
                        <span class="inline-block mt-0.5 px-2.5 py-0.5 rounded bg-primary-fixed text-on-primary-fixed font-bold font-mono text-[11px]" id="pv_soap_assessment">J01.90</span>
                    </div>
                    <div>
                        <span class="font-bold text-slate-600 block">Plan & Recommendations:</span>
                        <p class="mt-0.5 font-medium" id="pv_soap_plan">None recorded.</p>
                    </div>
                </div>
            </div>

            <!-- Prescriptions Issued -->
            <div class="bg-surface-container-low p-4 rounded-2xl border border-outline-variant/30 space-y-3">
                <h4 class="font-bold text-slate-700 uppercase tracking-wider text-[11px] flex items-center gap-1.5">
                    <span class="material-symbols-outlined text-primary text-base">prescriptions</span>
                    <span>Prescriptions Issued</span>
                </h4>
                <div class="space-y-2" id="pv_prescriptions_list">
                    <!-- Populated dynamically -->
                </div>
            </div>

            <div class="flex items-center justify-between pt-3 border-t border-slate-200">
                <button type="button" id="pv_create_invoice_btn" data-on-click="" class="px-4 py-2 bg-blue-700 text-white font-bold text-xs rounded-xl hover:bg-blue-800 transition flex items-center gap-1.5 shadow-xs">
                    <span class="material-symbols-outlined text-sm">receipt_long</span>
                    <span>Create Invoice for Visit</span>
                </button>
                <button type="button" data-on-click="closePastVisitModal()" class="px-5 py-2 bg-slate-200 text-slate-800 font-bold rounded-xl hover:bg-slate-300 transition">
                    Close Record
                </button>
            </div>
        </div>
    </div>
</div>

<script nonce="<?= nxCspNonce() ?>">
function openPastVisitModal(pv) {
    document.getElementById('pv_modal_title').innerText = pv.title || 'Past Clinical Encounter';
    document.getElementById('pv_modal_date').innerText = pv.visit_date || 'N/A';
    document.getElementById('pv_modal_doctor').innerText = pv.doctor_name || 'N/A';

    // Readings arrive already worded with their units
    let vitalsHtml = '';
    const view = Array.isArray(pv.vitals_view) ? pv.vitals_view : [];
    view.forEach(([label, text]) => {
        vitalsHtml += `<div><span class="text-[10px] text-slate-400 block font-sans font-semibold">${nxEsc(label)}</span><span>${nxEsc(text)}</span></div>`;
    });
    if (!vitalsHtml) {
        vitalsHtml = '<p class="col-span-4 text-slate-400 font-sans italic text-xs">No vitals were recorded for this visit.</p>';
    }
    document.getElementById('pv_vitals_content').innerHTML = vitalsHtml;

    // Parse SOAP Notes
    let soap = null;
    try {
        if (pv.soap_notes) {
            soap = typeof pv.soap_notes === 'string' ? JSON.parse(pv.soap_notes) : pv.soap_notes;
        }
    } catch(e) {}

    document.getElementById('pv_soap_subjective').innerText = (soap && soap.subjective) ? soap.subjective : (pv.summary || 'N/A');
    document.getElementById('pv_soap_objective').innerText = (soap && soap.objective) ? soap.objective : 'N/A';
    document.getElementById('pv_soap_assessment').innerText = (soap && (soap.icd_code || soap.assessment_code)) ? (soap.icd_code || soap.assessment_code) : (pv.title || 'Clinical Encounter');
    document.getElementById('pv_soap_plan').innerText = (soap && soap.plan) ? soap.plan : (pv.summary || 'N/A');

    // Parse Prescriptions
    let prescriptions = null;
    try {
        if (pv.prescriptions) {
            prescriptions = typeof pv.prescriptions === 'string' ? JSON.parse(pv.prescriptions) : pv.prescriptions;
        }
    } catch(e) {}

    let rxHtml = '';
    if (prescriptions && prescriptions.length > 0) {
        prescriptions.forEach(rx => {
            rxHtml += `
                <div class="p-2.5 rounded-xl bg-white border border-slate-200">
                    <p class="font-bold text-slate-800">${nxEsc(rx.medication_name)} <span class="text-primary font-mono">${nxEsc(rx.dosage)}</span></p>
                    <p class="text-[11px] text-slate-500 mt-0.5">${nxEsc(rx.frequency)} • ${nxEsc(rx.duration)}</p>
                    ${rx.instructions ? `<p class="text-[10px] text-slate-600 italic mt-0.5">${nxEsc(rx.instructions)}</p>` : ''}
                </div>
            `;
        });
    } else {
        rxHtml = '<p class="text-slate-400 italic text-xs">No prescriptions associated with this encounter.</p>';
    }
    document.getElementById('pv_prescriptions_list').innerHTML = rxHtml;

    const invBtn = document.getElementById('pv_create_invoice_btn');
    if (invBtn) {
        if (pv.invoice_id) {
            invBtn.outerHTML = `
                <div class="flex items-center gap-2">
                    <button type="button" disabled class="px-4 py-2 bg-slate-300 text-slate-600 cursor-not-allowed font-bold text-xs rounded-xl flex items-center gap-1.5 shadow-xs opacity-75">
                        <span class="material-symbols-outlined text-sm">check_circle</span>
                        <span>Invoiced</span>
                    </button>
                    <a href="print_invoice.php?id=${encodeURIComponent(pv.invoice_id)}" target="_blank" class="px-4 py-2 bg-emerald-600 text-white font-bold text-xs rounded-xl hover:bg-emerald-700 transition flex items-center gap-1.5 shadow-xs">
                        <span class="material-symbols-outlined text-sm">receipt</span>
                        <span>View Invoice</span>
                    </a>
                </div>
            `;
        } else {
            invBtn.outerHTML = `
                <button type="button" id="pv_create_invoice_btn" class="px-4 py-2 bg-blue-700 text-white font-bold text-xs rounded-xl hover:bg-blue-800 transition flex items-center gap-1.5 shadow-xs">
                    <span class="material-symbols-outlined text-sm">receipt_long</span>
                    <span>Create Invoice for Visit</span>
                </button>
            `;
            document.getElementById('pv_create_invoice_btn').onclick = function() {
                closePastVisitModal();
                openCreateInvoiceForVisit(pv);
            };
        }
    }

    document.getElementById('viewPastVisitModal').classList.remove('hidden');
}

function closePastVisitModal() {
    document.getElementById('viewPastVisitModal').classList.add('hidden');
}
</script>

<!-- Modal: Create Medical Invoice for Past Visit -->
<div id="createInvoiceModal" class="fixed inset-0 bg-black/50 backdrop-blur-xs z-50 flex items-center justify-center p-4 hidden">
    <div class="bg-surface-container-lowest rounded-2xl max-w-2xl w-full p-6 shadow-2xl border border-outline-variant/30 space-y-4 max-h-[90vh] overflow-y-auto text-xs">
        <div class="flex items-center justify-between pb-3 border-b border-outline-variant/20">
            <h3 class="text-base font-bold text-on-surface flex items-center gap-2">
                <span class="material-symbols-outlined text-blue-600">receipt_long</span>
                <span>Issue Medical Invoice for Encounter</span>
            </h3>
            <button type="button" data-on-click="document.getElementById('createInvoiceModal').classList.add('hidden')" class="text-outline hover:text-on-surface">
                <span class="material-symbols-outlined">close</span>
            </button>
        </div>

        <form action="actions/encounter_save.php" method="POST" class="space-y-4">
            <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>">
            <input type="hidden" name="action" value="create_invoice">
            <input type="hidden" name="patient_id" value="<?= htmlspecialchars($patient['id']) ?>">
            <input type="hidden" name="visit_id" id="inv_visit_id" value="">
            <input type="hidden" name="redirect_to" value="patient_detail.php">

            <div>
                <label class="block font-bold text-slate-700 mb-1">Patient Name & MRN</label>
                <input type="text" readonly value="<?= htmlspecialchars($patient['first_name'] . ' ' . $patient['last_name'] . ' (' . $patient['mrn'] . ')') ?>" class="w-full bg-slate-100 px-3 py-2 rounded-xl border border-slate-300 font-bold text-slate-700">
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block font-bold text-outline mb-1">Invoice Type</label>
                    <select name="invoice_type" class="w-full px-2.5 py-1.5 border border-outline-variant/40 rounded-xl font-bold text-primary bg-white">
                        <option value="Normal">Normal Invoice</option>
                        <option value="Advance">Advance Invoice</option>
                        <option value="Proforma">Proforma Invoice</option>
                        <option value="Copy">Copy Invoice</option>
                        <option value="Training">Training Invoice</option>
                    </select>
                </div>
                <div>
                    <label class="block font-bold text-outline mb-1">Transaction Type</label>
                    <select name="transaction_type" class="w-full px-2.5 py-1.5 border border-outline-variant/40 rounded-xl font-bold bg-white">
                        <option value="Sale">Sale (+)</option>
                        <option value="Refund">Refund (-)</option>
                    </select>
                </div>
            </div>

            <div>
                <div class="flex items-center justify-between mb-1.5">
                    <label class="font-bold text-on-surface">Invoice Line Items</label>
                    <button type="button" data-on-click="addPastInvoiceRow()" class="px-2 py-0.5 bg-emerald-600 text-white rounded-lg text-[10px] font-bold hover:bg-emerald-700 transition">
                        + Add Line Item
                    </button>
                </div>

                <div class="border border-outline-variant/30 rounded-xl overflow-hidden bg-white">
                    <table class="w-full text-left" id="pastInvoiceItemsTable" data-nx-stack="on">
                        <thead class="bg-surface-container-high text-[10px] font-bold uppercase text-outline">
                            <tr>
                                <th class="py-1.5 px-2">Item / Service Name</th>
                                <th class="py-1.5 px-1 w-12">Qty</th>
                                <th class="py-1.5 px-1 w-20">Price ($)</th>
                                <th class="py-1.5 px-1 w-8"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-outline-variant/20 text-xs">
                            <tr>
                                <td class="py-1.5 px-2 space-y-1">
                                    <select data-on-change="onPastInventorySelect(this)" class="w-full px-1.5 py-1 border border-outline-variant/40 rounded-lg font-semibold text-[11px] text-primary bg-white">
                                        <option value="">-- Choose Inventory Stock Item (Optional) --</option>
                                        <?php foreach ($inventoryList as $invItem): ?>
                                            <option value="<?= htmlspecialchars($invItem['id']) ?>"
                                                    data-name="<?= htmlspecialchars($invItem['name']) ?>"
                                                    data-sku="<?= htmlspecialchars($invItem['sku']) ?>"
                                                    data-price="<?= htmlspecialchars($invItem['unit_price']) ?>"
                                                    data-tax="<?= htmlspecialchars($invItem['tax_code'] ?: 'A') ?>">
                                                <?= htmlspecialchars($invItem['name']) ?> ($<?= number_format($invItem['unit_price'], 2) ?>)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <input type="hidden" name="inventory_id[]" value="">
                                    <input type="text" name="item_name[]" id="inv_service_desc" value="Clinical Consultation & Examination" required placeholder="Item / Service Name" class="w-full px-2 py-1 border border-outline-variant/40 rounded-lg text-xs font-medium">
                                </td>
                                <td class="py-1.5 px-1">
                                    <input type="number" step="0.5" name="quantity[]" value="1" data-on-input="recalculatePastInvoiceTotals()" required class="w-full px-1.5 py-1 border border-outline-variant/40 rounded-lg font-mono">
                                </td>
                                <td class="py-1.5 px-1">
                                    <input type="number" step="0.01" name="unit_price[]" value="150.00" data-on-input="recalculatePastInvoiceTotals()" required class="w-full px-1.5 py-1 border border-outline-variant/40 rounded-lg font-mono">
                                </td>
                                <td class="py-1.5 px-1 text-center">
                                    <button type="button" data-on-click="this.closest('tr').remove(); recalculatePastInvoiceTotals();" class="text-red-500 font-bold">&times;</button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Auto-Calculated Totals & Tax Summary -->
            <div class="p-3 bg-surface-container-high/60 rounded-xl border border-outline-variant/30 space-y-2">
                <div class="flex items-center justify-between text-xs">
                    <div class="flex items-center gap-2">
                        <span class="font-bold text-outline">Tax Rate:</span>
                        <select id="past_tax_rate_select" data-on-change="recalculatePastInvoiceTotals()" class="px-2 py-0.5 border border-outline-variant/40 rounded-lg bg-white font-bold text-xs">
                            <option value="15.00" selected>15% (VAT / Tax)</option>
                            <option value="0.00">0% (Exempt)</option>
                            <option value="9.00">9%</option>
                            <option value="10.00">10%</option>
                        </select>
                    </div>
                    <div class="text-right font-mono text-xs">
                        <span class="text-outline font-semibold">Tax Amount:</span>
                        <span class="font-bold text-slate-800 ml-1" id="past_tax_amount_display">$19.57</span>
                    </div>
                </div>
                <div class="flex items-center justify-between border-t border-outline-variant/20 pt-2 text-xs">
                    <span class="font-bold text-slate-700">Subtotal (Pre-Tax): <span class="font-mono text-slate-900" id="past_subtotal_display">$130.43</span></span>
                    <span class="font-extrabold text-primary text-sm">Total Amount: <span class="font-mono" id="past_total_display">$150.00</span></span>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="block font-bold text-outline mb-1">Payment Method</label>
                    <select name="payment_type" class="w-full px-2.5 py-1.5 border border-outline-variant/40 rounded-xl font-bold bg-white">
                        <option value="Cash">Cash</option>
                        <option value="Card">Card</option>
                        <option value="Check">Check</option>
                        <option value="Wire Transfer">Wire Transfer</option>
                        <option value="Mobile Money">Mobile Money</option>
                    </select>
                </div>
                <div>
                    <label class="block font-bold text-outline mb-1">Insurance Portion ($)</label>
                    <input type="number" step="0.01" min="0" name="insurance_covered" id="past_insurance_covered" value="0.00" data-on-input="recalculatePastInvoiceTotals()" class="w-full px-2.5 py-1.5 border border-outline-variant/40 rounded-xl font-mono font-bold bg-white">
                </div>
            </div>

            <div class="flex items-center justify-end gap-3 pt-4 border-t border-outline-variant/20">
                <button type="button" data-on-click="document.getElementById('createInvoiceModal').classList.add('hidden')" class="px-4 py-2 bg-surface-container-high text-on-surface font-semibold rounded-xl hover:bg-surface-variant transition">
                    Cancel
                </button>
                <button type="submit" class="px-5 py-2 bg-blue-700 text-white font-bold rounded-xl hover:bg-blue-800 transition shadow-xs flex items-center gap-2">
                    <span class="material-symbols-outlined text-base">receipt_long</span>
                    <span>Generate Invoice</span>
                </button>
            </div>
        </form>
    </div>
</div>

<script nonce="<?= nxCspNonce() ?>">
const pastInventoryList = <?= json_encode($inventoryList, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

function recalculatePastInvoiceTotals() {
    let totalGross = 0;
    const rows = document.querySelectorAll('#pastInvoiceItemsTable tbody tr');
    rows.forEach(tr => {
        const qty = parseFloat(tr.querySelector('input[name="quantity[]"]')?.value) || 0;
        const price = parseFloat(tr.querySelector('input[name="unit_price[]"]')?.value) || 0;
        totalGross += (qty * price);
    });

    const taxRate = parseFloat(document.getElementById('past_tax_rate_select')?.value) || 0;
    let preTaxSubtotal = totalGross;
    let taxAmount = 0;

    if (taxRate > 0) {
        preTaxSubtotal = totalGross / (1 + (taxRate / 100));
        taxAmount = totalGross - preTaxSubtotal;
    }

    if (document.getElementById('past_subtotal_display')) {
        document.getElementById('past_subtotal_display').innerText = '$' + preTaxSubtotal.toFixed(2);
    }
    if (document.getElementById('past_tax_amount_display')) {
        document.getElementById('past_tax_amount_display').innerText = '$' + taxAmount.toFixed(2);
    }
    if (document.getElementById('past_total_display')) {
        document.getElementById('past_total_display').innerText = '$' + totalGross.toFixed(2);
    }
}

function onPastInventorySelect(select) {
    const tr = select.closest('tr');
    const opt = select.options[select.selectedIndex];

    const invIdInput = tr.querySelector('input[name="inventory_id[]"]');
    const itemNameInput = tr.querySelector('input[name="item_name[]"]');
    const unitPriceInput = tr.querySelector('input[name="unit_price[]"]');

    if (opt.value) {
        invIdInput.value = opt.value;
        itemNameInput.value = opt.getAttribute('data-name') || '';
        unitPriceInput.value = parseFloat(opt.getAttribute('data-price') || 0).toFixed(2);
    } else {
        invIdInput.value = '';
    }
    recalculatePastInvoiceTotals();
}

function addPastInvoiceRow() {
    const tbody = document.querySelector('#pastInvoiceItemsTable tbody');
    const tr = document.createElement('tr');

    let invOptions = '<option value="">-- Choose Inventory Stock Item (Optional) --</option>';
    if (Array.isArray(pastInventoryList)) {
        pastInventoryList.forEach(item => {
            const price = parseFloat(item.unit_price) || 0;
            const tax = item.tax_code || 'A';
            invOptions += `<option value="${nxEsc(item.id)}" data-name="${nxEsc(item.name)}" data-sku="${nxEsc(item.sku)}" data-price="${price}" data-tax="${nxEsc(tax)}">${nxEsc(item.name)} ($${price.toFixed(2)})</option>`;
        });
    }

    tr.innerHTML = `
        <td class="py-1.5 px-2 space-y-1">
            <select data-on-change="onPastInventorySelect(this)" class="w-full px-1.5 py-1 border border-outline-variant/40 rounded-lg font-semibold text-[11px] text-primary bg-white">
                ${invOptions}
            </select>
            <input type="hidden" name="inventory_id[]" value="">
            <input type="text" name="item_name[]" placeholder="Item / Service Name" required class="w-full px-2 py-1 border border-outline-variant/40 rounded-lg text-xs font-medium">
        </td>
        <td class="py-1.5 px-1">
            <input type="number" step="0.5" name="quantity[]" value="1" data-on-input="recalculatePastInvoiceTotals()" required class="w-full px-1.5 py-1 border border-outline-variant/40 rounded-lg font-mono">
        </td>
        <td class="py-1.5 px-1">
            <input type="number" step="0.01" name="unit_price[]" value="0.00" data-on-input="recalculatePastInvoiceTotals()" required class="w-full px-1.5 py-1 border border-outline-variant/40 rounded-lg font-mono">
        </td>
        <td class="py-1.5 px-1 text-center">
            <button type="button" data-on-click="this.closest('tr').remove(); recalculatePastInvoiceTotals();" class="text-red-500 font-bold">&times;</button>
        </td>
    `;
    tbody.appendChild(tr);
    recalculatePastInvoiceTotals();
}

function openCreateInvoiceForVisit(pv) {
    document.getElementById('inv_visit_id').value = pv.visit_id || '';
    if (pv.title) {
        document.getElementById('inv_service_desc').value = pv.title;
    }
    document.getElementById('createInvoiceModal').classList.remove('hidden');
}
</script>

<?php if ($lrCanUpload): ?>
<!-- Modal: Upload old records -->
<div id="legacyRecordsModal" class="fixed inset-0 bg-black/50 backdrop-blur-xs z-50 flex items-center justify-center p-4 hidden">
    <div class="bg-surface-container-lowest rounded-2xl max-w-lg w-full p-6 shadow-2xl border border-outline-variant/30 max-h-[90vh] overflow-y-auto">
        <div class="flex items-center justify-between mb-4 pb-3 border-b border-outline-variant/20">
            <h3 class="text-base font-bold text-on-surface flex items-center gap-2">
                <span class="material-symbols-outlined text-primary" aria-hidden="true">upload_file</span>
                <span>Upload old records</span>
            </h3>
            <button type="button" aria-label="Close" data-on-click="document.getElementById('legacyRecordsModal').classList.add('hidden')" class="text-outline hover:text-on-surface">
                <span class="material-symbols-outlined" aria-hidden="true">close</span>
            </button>
        </div>
        <form action="actions/legacy_records_upload.php" method="POST" enctype="multipart/form-data" class="space-y-4 text-xs">
            <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>">
            <input type="hidden" name="patient_id" value="<?= htmlspecialchars($patient['id']) ?>">
            <div>
                <label class="block font-bold text-slate-700 mb-1" for="legacy-files">Scans, photos or PDFs of <?= htmlspecialchars($patient['first_name']) ?>'s old records</label>
                <input id="legacy-files" type="file" name="files[]" multiple required accept=".jpg,.jpeg,.png,.pdf,.doc,.docx,.xls,.xlsx,.txt,.csv,.zip" class="w-full text-xs text-slate-600 file:mr-4 file:py-2 file:px-4 file:rounded-xl file:border-0 file:text-xs file:font-semibold file:bg-primary file:text-white hover:file:bg-primary/90">
                <p class="text-[11px] text-slate-500 mt-1.5">Up to 20 files at a time, this server accepts <?= htmlspecialchars(\ClinicFlow\Services\LegacyRecordService::limitsText()) ?>. Photos and scans are made smaller before saving, and PDFs too when this server can. Files are kept with this clinic's records and copied to the clinic's cloud storage when it is connected.</p>
            </div>
            <div class="flex justify-end gap-2">
                <button type="button" data-on-click="document.getElementById('legacyRecordsModal').classList.add('hidden')" class="px-4 py-2 rounded-xl border border-slate-300 font-semibold text-slate-700 hover:bg-slate-50">Cancel</button>
                <button type="submit" class="btn-primary px-4 py-2 rounded-xl font-semibold">Upload</button>
            </div>
        </form>
        <?php if ($lrFiles): ?>
            <div class="mt-5 pt-4 border-t border-outline-variant/20">
                <h4 class="font-bold text-slate-700 text-xs mb-2">Already uploaded (<?= count($lrFiles) ?>)</h4>
                <ul class="divide-y divide-slate-100 text-xs">
                    <?php foreach ($lrFiles as $lf): ?>
                        <li class="py-2 flex flex-wrap items-center gap-x-3 gap-y-1 justify-between">
                            <span class="min-w-0 break-words font-semibold text-slate-800"><?= htmlspecialchars((string) $lf['original_name']) ?></span>
                            <span class="text-[11px] text-slate-500 flex items-center gap-2">
                                <?= htmlspecialchars(date('j M Y', strtotime((string) ($lf['created_at'] ?? 'now')))) ?>
                                <?= round(((int) ($lf['file_size'] ?? 0)) / 1024) ?> KB
                                <?php $lrs = (string) ($lf['remote_status'] ?? ''); ?>
                                <?php if ($lrs === 'synced'): ?><span class="inline-flex px-2 rounded-full bg-emerald-100 text-emerald-800 font-bold">In cloud</span>
                                <?php elseif ($lrs === 'failed'): ?><span class="inline-flex px-2 rounded-full bg-amber-100 text-amber-800 font-bold">Cloud copy failed</span>
                                <?php else: ?><span class="inline-flex px-2 rounded-full bg-slate-100 text-slate-700 font-bold">On this server</span><?php endif; ?>
                            </span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<!-- Modal: Issue Medical Certificate -->
<div id="issueMedCertModal" class="fixed inset-0 bg-black/50 backdrop-blur-xs z-50 flex items-center justify-center p-4 hidden">
    <div class="bg-surface-container-lowest rounded-2xl max-w-lg w-full p-6 shadow-2xl border border-outline-variant/30 max-h-[90vh] overflow-y-auto">
        <div class="flex items-center justify-between mb-4 pb-3 border-b border-outline-variant/20">
            <h3 class="text-base font-bold text-on-surface flex items-center gap-2">
                <span class="material-symbols-outlined text-emerald-600">workspace_premium</span>
                <span>Issue Medical Certificate</span>
            </h3>
            <button data-on-click="document.getElementById('issueMedCertModal').classList.add('hidden')" class="text-outline hover:text-on-surface">
                <span class="material-symbols-outlined">close</span>
            </button>
        </div>

        <form action="actions/medical_certificate_save.php" method="POST" class="space-y-4 text-xs">
            <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>">
            <input type="hidden" name="patient_id" value="<?= htmlspecialchars($patient['id']) ?>">
            <input type="hidden" name="print_immediately" value="1">

            <div>
                <label class="block font-bold text-slate-700 mb-1">Issue Date</label>
                <input type="date" name="issue_date" value="<?= date('Y-m-d') ?>" class="w-full bg-surface-container-low px-3 py-2 rounded-xl border border-outline-variant/40 font-medium" required>
            </div>

            <div>
                <label class="block font-bold text-slate-700 mb-1">Diagnosis / Clinical Impression <span class="text-red-500">*</span></label>
                <textarea name="diagnosis" rows="2" placeholder="e.g. Acute Upper Respiratory Tract Infection" class="w-full bg-surface-container-low p-3 rounded-xl border border-outline-variant/40 font-medium" required></textarea>
            </div>

            <div>
                <label class="block font-bold text-slate-700 mb-1">Fitness Status / Classification</label>
                <select name="fitness_status" class="w-full bg-surface-container-low px-3 py-2 rounded-xl border border-outline-variant/40 font-semibold">
                    <option value="Fit for Work / School">Fit for Work / School</option>
                    <option value="Fit to Resume Normal Duties">Fit to Resume Normal Duties</option>
                    <option value="Unfit for Physical Activity">Unfit for Physical Activity</option>
                    <option value="Needs Medical Rest">Needs Medical Rest</option>
                    <option value="Fit with Restrictions">Fit with Restrictions</option>
                </select>
            </div>

            <div>
                <label class="block font-bold text-slate-700 mb-1">Rest Duration / Fit Details</label>
                <input type="text" name="fit_status_details" placeholder="e.g. Advised medical leave for 3 days (Oct 24 - Oct 26)" class="w-full bg-surface-container-low px-3 py-2 rounded-xl border border-outline-variant/40 font-medium">
            </div>

            <div>
                <label class="block font-bold text-slate-700 mb-1">Remarks & Recommendations</label>
                <textarea name="recommendations" rows="2" placeholder="e.g. Hydration, completion of prescribed antibiotics, and avoidance of heavy exertion." class="w-full bg-surface-container-low p-3 rounded-xl border border-outline-variant/40 font-medium"></textarea>
            </div>

            <?php include __DIR__ . '/includes/cert_form_extras.php'; ?>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-3 pt-2 border-t border-outline-variant/20">
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Attending Physician</label>
                    <input type="text" name="doctor_name" value="<?= htmlspecialchars($_SESSION['user_name'] ?? 'Dr. Sarah Jenkins') ?>" class="w-full bg-surface-container-low px-3 py-2 rounded-xl border border-outline-variant/40 font-medium" required>
                </div>
                <div class="md:col-span-2">
                    <label class="block font-bold text-slate-700 mb-1">Medical License No.</label>
                    <input type="text" name="prc_number" value="<?= htmlspecialchars($clinicSettings['doc_prc_no'] ?? 'LIC-0098412') ?>" class="w-full bg-surface-container-low px-3 py-2 rounded-xl border border-outline-variant/40 font-mono font-medium">
                </div>
            </div>

            <div class="flex items-center justify-end gap-3 pt-4 border-t border-outline-variant/20">
                <button type="button" data-on-click="document.getElementById('issueMedCertModal').classList.add('hidden')" class="px-4 py-2 bg-surface-container-high text-on-surface font-semibold rounded-xl hover:bg-surface-variant transition">
                    Cancel
                </button>
                <button type="submit" class="px-5 py-2 bg-emerald-600 text-white font-bold rounded-xl hover:bg-emerald-700 transition shadow-xs flex items-center gap-2">
                    <span class="material-symbols-outlined text-base">print</span>
                    <span>Issue & Print Certificate</span>
                </button>
            </div>
        </form>
    </div>
</div>

<?php require_once __DIR__ . '/includes/lab_order_modal.php'; ?>
<?php include __DIR__ . '/includes/footer.php'; ?>
