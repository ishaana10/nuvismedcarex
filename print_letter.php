<?php
/**
 * Print (or email) a saved letter on the clinic's letterhead. The letterhead,
 * signature and stamp follow the clinic's document settings (Administration,
 * Documents), the same as the medical certificate.
 */
require_once __DIR__ . '/core/SessionBootstrap.php';
if (empty($_SESSION['authenticated'])) {
    header('Location: login.php');
    exit;
}
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/security.php';

use ClinicFlow\Services\Contacts;
use ClinicFlow\Services\DocumentTemplateSettings;
use ClinicFlow\Services\LetterTemplates;
use ClinicFlow\Services\Letters;

$pdo = getDB();
$tenantId = \ClinicFlow\Shared\TenantContext::getTenantId();
$e = static fn($v) => htmlspecialchars((string) $v);

// No "latest letter" fallback: a mistyped or stale link must never print another patient's letter.
$letter = (new Letters($pdo, $tenantId))->find(trim((string) ($_GET['id'] ?? ''))) ;
if (!$letter) {
    die('Letter not found.');
}
$st = $pdo->prepare('SELECT * FROM patients WHERE id = ? AND tenant_id = ? LIMIT 1');
$st->execute([$letter['patient_id'], $tenantId]);
$patient = $st->fetch(PDO::FETCH_ASSOC);
if (!$patient) {
    die('Patient profile not found.');
}
$contact = !empty($letter['contact_id']) ? (new Contacts($pdo, $tenantId))->find((string) $letter['contact_id']) : null;

$settings = nxSettings();
$clinicProfile = nxClinic();
$clinicName = $clinicProfile['name'];
$clinicAddress = $clinicProfile['address'];
$clinicPhone = $settings['clinic_phone'] ?? '';
$clinicEmail = $settings['clinic_email'] ?? '';
$clinicWebsite = $settings['clinic_website'] ?? '';

$cfg = (new DocumentTemplateSettings($pdo, $tenantId))->load('certificate');
$accent = preg_match('/^#[0-9a-fA-F]{6}$/', (string) $cfg['accent']) ? $cfg['accent'] : '#164487';
$fontStack = DocumentTemplateSettings::fontStack($cfg['font']);
$logo = !empty($cfg['show_logo']) ? ($cfg['logo'] ?: ($clinicProfile['logo'] ?? '')) : '';
$logoW = DocumentTemplateSettings::logoWidth($cfg['logo_size']);
$subtitle = $cfg['header_subtitle'] ?: ($clinicProfile['subtitle'] ?? '');
$dateFmt = $cfg['date_format'] ?: 'd M Y';

$doctor = nxFindDoctorByName($pdo, (string) $letter['doctor_name']);
$prcNo = $doctor['prc_number'] ?? $settings['doc_prc_no'] ?? '';
$esignature = $doctor['esignature'] ?? '';
$digitalStamp = $doctor['digital_stamp'] ?? '';

$canEdit = nxCan('encounters', 'edit');
$patientEmail = trim((string) ($patient['email'] ?? ''));
$contactEmail = trim((string) ($contact['email'] ?? ''));
$toast = getToast();
$csrf = htmlspecialchars(getCsrfToken());
$title = $letter['subject'] !== '' ? $letter['subject'] : 'Letter';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $e($title) ?> - <?= $e($patient['first_name'] . ' ' . $patient['last_name']) ?></title>
    <link rel="stylesheet" href="assets/css/fonts.css"/>
    <link rel="stylesheet" href="assets/css/tailwind-public.css"/>
    <style nonce="<?= nxCspNonce() ?>">
        .letter-sign { margin-top: 2rem; }
        .pre-line { white-space: pre-line; }
        .email-to { min-width: 14rem; }
        .letter-body p { margin: 0 0 .9em; line-height: 1.6; }
        .letter-body ul { margin: 0 0 .9em 1.4em; list-style: disc; }
        .letter-body li { margin: .15em 0; line-height: 1.5; }
        @media print {
            .no-print { display: none !important; }
            body { background: white; padding: 0; }
            .letter-sheet { border: 0 !important; box-shadow: none !important; padding: 0 !important; }
        }
    </style>
</head>
<body class="bg-slate-100 p-6 min-h-screen text-slate-800 font-sans">
<div class="max-w-3xl mx-auto">

    <div class="no-print mb-6 bg-white p-4 rounded-xl border border-slate-200 shadow-sm space-y-3">
        <?php if ($toast): ?>
            <p class="text-xs font-semibold rounded-lg px-3 py-2 <?= ($toast['type'] ?? '') === 'error' ? 'bg-red-50 text-red-800 border border-red-200' : 'bg-emerald-50 text-emerald-800 border border-emerald-200' ?>" role="status">
                <?= $e($toast['title']) ?>: <?= $e($toast['message']) ?>
            </p>
        <?php endif; ?>
        <div class="flex flex-wrap justify-between items-center gap-2">
            <a href="patient_detail.php?id=<?= urlencode($patient['id']) ?>" class="text-xs font-semibold text-slate-600 hover:text-slate-900">&larr; Back to Patient Chart</a>
            <div class="flex flex-wrap gap-2">
                <?php if ($canEdit): ?>
                <a href="letter_write.php?patient_id=<?= urlencode($patient['id']) ?>&amp;id=<?= urlencode($letter['id']) ?>" class="px-3 py-2 bg-slate-100 text-slate-700 text-xs font-semibold rounded-lg hover:bg-slate-200 transition">Edit letter</a>
                <?php endif; ?>
                <button type="button" data-on-click="window.print()" class="px-4 py-2 bg-emerald-600 text-white text-xs font-bold rounded-lg hover:bg-emerald-700 transition flex items-center gap-1.5 shadow-sm">
                    <span class="material-symbols-outlined text-sm">print</span> Print letter
                </button>
            </div>
        </div>

        <?php if ($canEdit && ($patientEmail !== '' || $contactEmail !== '')): ?>
        <form action="actions/letter_email.php" method="POST" class="flex flex-wrap items-end gap-2 pt-2 border-t border-slate-100">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="letter_id" value="<?= $e($letter['id']) ?>">
            <div class="flex-1 email-to">
                <label for="email-to" class="block text-[11px] font-semibold text-slate-600 mb-1">Email this letter to</label>
                <select id="email-to" name="to" class="w-full px-3 py-1.5 border border-slate-300 rounded-lg text-xs">
                    <?php if ($patientEmail !== ''): ?><option value="patient">Patient: <?= $e($patientEmail) ?></option><?php endif; ?>
                    <?php if ($contactEmail !== ''): ?><option value="contact"><?= $e($contact['name']) ?>: <?= $e($contactEmail) ?></option><?php endif; ?>
                </select>
            </div>
            <button type="submit" class="px-3 py-1.5 bg-blue-600 text-white font-semibold text-xs rounded-lg hover:bg-blue-700 transition flex items-center gap-1">
                <span class="material-symbols-outlined text-sm">mail</span> Email letter
            </button>
            <?php if (!empty($letter['emailed_at'])): ?><span class="text-[11px] text-slate-500 w-full">Last emailed <?= $e(date('d M Y H:i', strtotime((string) $letter['emailed_at']))) ?></span><?php endif; ?>
        </form>
        <?php endif; ?>
    </div>

    <div class="letter-sheet bg-white p-10 rounded-2xl shadow-xl border border-slate-300 relative" data-css="font-family: <?= $fontStack ?>">

        <div class="pb-6 mb-6 flex items-center gap-4" data-css="border-bottom: 2px solid <?= $e($accent) ?>">
            <?php if ($logo): ?>
                <img src="<?= $e($logo) ?>" alt="Clinic logo" data-css="width: <?= (int) $logoW ?>px" class="object-contain shrink-0">
            <?php endif; ?>
            <div class="flex-1 min-w-0 <?= $logo ? '' : 'text-center' ?>">
                <h1 class="text-2xl font-extrabold uppercase tracking-tight" data-css="color: <?= $e($accent) ?>"><?= $e($clinicName) ?></h1>
                <?php if ($subtitle): ?><p class="text-sm font-semibold text-slate-700 mt-0.5"><?= $e($subtitle) ?></p><?php endif; ?>
                <?php
                $contactLine = [];
                if (!empty($cfg['show_address']) && $clinicAddress) $contactLine[] = $e($clinicAddress);
                if (!empty($cfg['show_phone']) && $clinicPhone) $contactLine[] = 'Tel: ' . $e($clinicPhone);
                if (!empty($cfg['show_email']) && $clinicEmail) $contactLine[] = $e($clinicEmail);
                if (!empty($cfg['show_website']) && $clinicWebsite) $contactLine[] = $e($clinicWebsite);
                if ($contactLine): ?><p class="text-xs text-slate-500 mt-1"><?= implode(' &bull; ', $contactLine) ?></p><?php endif; ?>
            </div>
        </div>

        <div class="flex flex-wrap justify-between gap-4 mb-6 text-sm">
            <div>
                <?php if ($contact): ?>
                    <p class="font-semibold text-slate-900"><?= $e($contact['name']) ?></p>
                    <?php if ($contact['organisation'] !== ''): ?><p><?= $e($contact['organisation']) ?></p><?php endif; ?>
                    <?php if ($contact['address'] !== ''): ?><p class="pre-line"><?= $e($contact['address']) ?></p><?php endif; ?>
                <?php endif; ?>
            </div>
            <p class="text-slate-600"><?= $e(date($dateFmt, strtotime((string) $letter['created_at']) ?: time())) ?></p>
        </div>

        <?php if ($letter['subject'] !== ''): ?>
            <p class="font-bold text-slate-900 mb-1"><?= $e($letter['subject']) ?></p>
            <p class="text-xs text-slate-500 mb-5">Re: <?= $e($patient['first_name'] . ' ' . $patient['last_name']) ?>, <?= $e($patient['mrn']) ?></p>
        <?php endif; ?>

        <div class="letter-body text-sm text-slate-800"><?= LetterTemplates::toHtml((string) $letter['body']) ?></div>

        <div class="pt-8 letter-sign flex justify-between items-end gap-4">
            <div>
                <?php if (!empty($cfg['show_stamp']) && !empty($digitalStamp)): ?>
                    <img src="<?= $e(nxMediaUrl($digitalStamp)) ?>" class="max-h-36 max-w-[200px] object-contain opacity-95" alt="Official Digital Stamp">
                <?php endif; ?>
            </div>
            <div class="text-center w-72 relative">
                <?php if (!empty($cfg['show_signature']) && !empty($esignature)): ?>
                    <img src="<?= $e(nxMediaUrl($esignature)) ?>" class="max-h-24 max-w-[220px] object-contain mx-auto -mb-4 relative z-10" alt="E-Signature">
                <?php endif; ?>
                <div class="border-t border-slate-900 pt-1">
                    <p class="font-bold text-slate-900 text-sm"><?= $e($letter['doctor_name']) ?></p>
                    <?php if (!empty($cfg['show_license']) && $prcNo): ?><p class="text-xs text-slate-500 font-mono mt-0.5">Licence No: <?= $e($prcNo) ?></p><?php endif; ?>
                </div>
            </div>
        </div>

    </div>
</div>
<script src="assets/js/actions.js" defer></script>
</body>
</html>
