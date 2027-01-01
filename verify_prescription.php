<?php
require_once __DIR__ . '/core/SessionBootstrap.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/autoloader.php';

use ClinicFlow\Services\PrescriptionVerificationService;

$token = trim($_GET['token'] ?? '');
$pdo = getDB();

// Public page: slow down anyone trying token after token.
if ($token !== '' && !nxThrottle('verify-ip:' . ($_SERVER['REMOTE_ADDR'] ?? 'x'), 40, 600)) {
    http_response_code(429);
    header('Retry-After: 600');
    exit('Too many verification attempts from this connection. Please wait a few minutes and try again.');
}

$verificationService = new PrescriptionVerificationService();
$details = !empty($token) ? $verificationService->getVerificationDetails($pdo, $token) : null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Prescription Verification | Medix</title>
    <meta name="robots" content="noindex,nofollow">
    <meta name="referrer" content="no-referrer">
    <link rel="stylesheet" href="assets/css/fonts.css"/>
    <link rel="stylesheet" href="assets/css/tailwind-public.css"/>
    <style nonce="<?= nxCspNonce() ?>">
        body { font-family: "IBM Plex Sans", system-ui, sans-serif; }
    </style>
</head>
<body class="bg-slate-100 min-h-screen text-slate-800 p-4 md:p-8 flex items-center justify-center">

<div class="max-w-2xl w-full bg-white rounded-2xl shadow-xl border border-slate-200 overflow-hidden my-8">
    <!-- Header branding -->
    <div class="bg-slate-900 text-white p-6 border-b border-slate-800 flex flex-wrap justify-between items-center gap-4">
        <div class="flex items-center gap-3">
            <div class="bg-blue-600 p-2.5 rounded-xl flex items-center justify-center text-white">
                <span class="material-symbols-outlined text-2xl">verified</span>
            </div>
            <div>
                <h1 class="font-bold text-lg text-white tracking-tight">Medix</h1>
                <p class="text-xs text-slate-400">Official Pharmacy Verification Portal</p>
            </div>
        </div>
        <div class="text-right text-xs text-slate-400 font-mono">
            <?= date('Y-m-d H:i:s') ?> UTC
        </div>
    </div>

    <?php if ($details && $details['valid']): ?>
        <!-- VERIFIED STATUS BANNER -->
        <div class="bg-emerald-50 border-b border-emerald-200 p-6 flex items-center gap-4">
            <div class="bg-emerald-600 text-white p-3 rounded-full flex items-center justify-center shrink-0">
                <span class="material-symbols-outlined text-3xl">check_circle</span>
            </div>
            <div>
                <span class="inline-block px-2.5 py-0.5 rounded-full text-[11px] font-extrabold uppercase tracking-wider bg-emerald-100 text-emerald-800 mb-1">
                    Verified Authentic
                </span>
                <h2 class="text-lg font-bold text-emerald-950">This prescription is genuine</h2>
                <p class="text-xs text-emerald-700 mt-0.5">
                    Verification code: <span class="font-mono font-semibold"><?= htmlspecialchars($details['token']) ?></span>
                    • Link created: <?= htmlspecialchars(date('M d, Y h:i A', strtotime($details['issued_at']))) ?>
                </p>
            </div>
        </div>

        <div class="p-6 md:p-8 space-y-6">
            <!-- Clinic Info -->
            <div class="border-b border-slate-200 pb-4 flex justify-between items-start flex-wrap gap-4">
                <div>
                    <h3 class="text-base font-bold text-slate-900"><?= htmlspecialchars($details['clinic']['name']) ?></h3>
                    <p class="text-xs text-slate-500 mt-0.5"><?= htmlspecialchars($details['clinic']['address']) ?></p>
                    <p class="text-xs text-slate-500">Phone: <?= htmlspecialchars($details['clinic']['phone']) ?> • Email: <?= htmlspecialchars($details['clinic']['email']) ?><?= !empty($details['clinic']['website']) ? ' • ' . htmlspecialchars($details['clinic']['website']) : '' ?></p>
                </div>
                <div class="text-right">
                    <span class="text-2xl font-serif font-bold text-slate-700" aria-hidden="true">&#8478;</span>
                    <p class="text-xs text-slate-500 font-mono mt-1">Date: <?= htmlspecialchars(date($details['date_format'], strtotime((string) $details['prescribed_at']))) ?></p>
                </div>
            </div>

            <h2 class="text-center text-xs font-bold uppercase tracking-widest text-slate-500 border-y border-slate-200 py-1.5"><?= htmlspecialchars($details['title']) ?></h2>

            <!-- Patient & Physician Grid -->
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-xs">
                <div class="bg-slate-50 p-4 rounded-xl border border-slate-200">
                    <p class="text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-2 flex items-center gap-1">
                        <span class="material-symbols-outlined text-sm">person</span> Patient Information
                    </p>
                    <p class="text-sm font-bold text-slate-900"><?= htmlspecialchars($details['patient']['name']) ?></p>
                    <p class="text-slate-600 mt-1">MRN: <span class="font-mono font-semibold text-slate-800"><?= htmlspecialchars($details['patient']['mrn']) ?></span></p>
                    <p class="text-slate-600">DOB: <?= htmlspecialchars($details['patient']['dob']) ?><?= !empty($details['patient']['gender']) ? ' • ' . htmlspecialchars($details['patient']['gender']) : '' ?></p>
                    <?php if (\ClinicFlow\Services\PatientAge::isChild((string) $details['patient']['dob'])): ?>
                        <p class="text-slate-900 font-bold">Age: <?= htmlspecialchars(\ClinicFlow\Services\PatientAge::exact((string) $details['patient']['dob'])) ?></p>
                    <?php endif; ?>
                    <p class="text-slate-600 mt-1">Allergies: <strong class="text-red-600"><?= htmlspecialchars($details['patient']['allergies']) ?></strong></p>
                </div>

                <div class="bg-slate-50 p-4 rounded-xl border border-slate-200">
                    <p class="text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-2 flex items-center gap-1">
                        <span class="material-symbols-outlined text-sm">medical_services</span> Attending Practitioner
                    </p>
                    <p class="text-sm font-bold text-slate-900"><?= htmlspecialchars($details['doctor']['name']) ?></p>
                    <p class="text-slate-600 mt-1"><?= htmlspecialchars($details['doctor']['specialty']) ?></p>
                    <p class="text-slate-600 mt-1 font-mono">Medical Licence: <?= htmlspecialchars($details['doctor']['prc_number']) ?></p>
                </div>
            </div>

            <?php if (!empty($details['diagnoses'])): ?>
                <div class="bg-blue-50 border border-blue-200 p-3 rounded-xl text-xs text-blue-900">
                    <p class="font-semibold text-[10px] uppercase tracking-wider text-blue-600 mb-0.5">ICD-10 Clinical Diagnosis</p>
                    <?php foreach ($details['diagnoses'] as $dx): ?><p class="font-medium"><?= htmlspecialchars($dx) ?></p><?php endforeach; ?>
                </div>
            <?php endif; ?>

            <!-- Medication List -->
            <div>
                <h3 class="text-xs font-bold uppercase tracking-wider text-slate-500 border-b border-slate-200 pb-2 mb-4 flex items-center gap-1">
                    <span class="material-symbols-outlined text-base">prescriptions</span> Verified Prescribed Medications
                </h3>

                <?php if (!empty($details['prescriptions'])): ?>
                    <div class="space-y-3">
                        <?php foreach ($details['prescriptions'] as $index => $rx): ?>
                            <div class="p-4 rounded-xl bg-slate-50 border border-slate-200">
                                <div class="flex justify-between items-baseline flex-wrap gap-2">
                                    <span class="font-bold text-sm md:text-base text-slate-900">
                                        <?= ($index + 1) ?>. <?= htmlspecialchars($rx['medication_name']) ?>
                                    </span>
                                    <span class="font-mono font-bold text-blue-800 text-xs md:text-sm bg-blue-100 px-2 py-0.5 rounded">
                                        <?= htmlspecialchars($rx['dosage']) ?>
                                    </span>
                                </div>
                                <div class="mt-2 text-xs text-slate-700 flex flex-wrap gap-4">
                                    <span><strong>Frequency:</strong> <?= htmlspecialchars($rx['frequency']) ?></span>
                                    <span><strong>Duration:</strong> <?= htmlspecialchars($rx['duration'] ?? 'N/A') ?></span>
                                </div>
                                <?php if (!empty($rx['instructions'])): ?>
                                    <p class="mt-2 text-xs text-slate-600 bg-white p-2 rounded border border-slate-200 italic">
                                        <strong>Sig / Instructions:</strong> <?= htmlspecialchars($rx['instructions']) ?>
                                    </p>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p class="text-xs text-slate-500 italic p-4 bg-slate-50 rounded-xl border border-slate-200 text-center">
                        No active medication lines associated with this verification token.
                    </p>
                <?php endif; ?>
            </div>

            <!-- Disclaimer -->
            <div class="p-4 rounded-xl bg-slate-50 border border-slate-200 text-xs text-slate-600 space-y-1">
                <?php if ($details['footer_note'] !== ''): ?><p><strong>Refill policy:</strong> <?= htmlspecialchars($details['footer_note']) ?></p><?php endif; ?>
                <p class="font-semibold text-slate-700">Pharmacy Dispensing Notice:</p>
                <p><?= htmlspecialchars($details['clinic']['disclaimer']) ?></p>
            </div>

            <!-- Prescriber (as on the printed prescription) -->
            <?php if (strpos((string) $details['doctor']['name'], 'Prescriber not recorded') !== 0): ?>
            <div class="pt-4 border-t border-slate-300 text-xs text-right">
                <p class="font-bold text-slate-900 text-sm"><?= htmlspecialchars($details['doctor']['name']) ?></p>
                <?php if (!empty($details['doctor']['specialty'])): ?><p class="text-slate-600"><?= htmlspecialchars($details['doctor']['specialty']) ?></p><?php endif; ?>
                <p class="text-slate-500 font-mono">Licence: <?= htmlspecialchars($details['doctor']['prc_number']) ?></p>
            </div>
            <?php endif; ?>
        </div>

    <?php else: ?>
        <!-- INVALID STATUS BANNER -->
        <div class="bg-red-50 border-b border-red-200 p-8 text-center space-y-3">
            <div class="bg-red-600 text-white p-4 rounded-full inline-flex items-center justify-center">
                <span class="material-symbols-outlined text-4xl">gpp_bad</span>
            </div>
            <h2 class="text-xl font-bold text-red-950">Invalid or Unverified Prescription Token</h2>
            <p class="text-xs text-red-700 max-w-md mx-auto">
                The prescription verification code provided (<span class="font-mono font-bold"><?= htmlspecialchars($token ?: 'None') ?></span>) could not be verified in the Medix database.
            </p>
            <div class="pt-4 text-xs text-slate-500">
                Please verify that the QR code or URL was scanned correctly, or contact the prescribing clinic directly for authentication.
            </div>
        </div>
    <?php endif; ?>

    <!-- Footer -->
    <div class="bg-slate-50 p-4 border-t border-slate-200 text-center text-[11px] text-slate-500">
        Medix by Nuvis Technologies &bull; Secure Digital Prescription Authentication System
    </div>
</div>

</body>
</html>
