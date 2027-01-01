<?php
/**
 * One place that turns a clinical document (lab request, medical certificate, prescription) into a PDF
 * for the signed-in clinic. Used by the email action and by the preview/download endpoint, so both
 * show exactly the same file. The file is made in memory and is never saved on the server.
 */

use ClinicFlow\Services\DocumentPdfService;
use ClinicFlow\Services\PrescriptionVerificationService;
use ClinicFlow\Shared\TenantContext;

/**
 * @return array{filename:string, bytes:string, verify:?array{url:string, token:string}}|null null when the type has no PDF
 * @throws \RuntimeException when the record is not in this clinic or cannot be made into a PDF
 */
function nxBuildDocumentPdf(PDO $pdo, string $docType, string $docId, string $patientId = '', string $visitId = ''): ?array
{
    $tenantId = TenantContext::getTenantId();
    $builder = new DocumentPdfService($pdo, $tenantId, nxClinic(), nxSettings());
    $type = strtolower(trim($docType));

    switch ($type) {
        case 'lab_request':
            $pdf = $builder->labRequest((string) preg_replace('/^LAB-/', '', $docId));
            return $pdf + ['verify' => null];

        case 'medical certificate':
        case 'medical_certificate':
            return $builder->certificate($docId) + ['verify' => null];

        case 'invoice':
            return $builder->invoice($docId) + ['verify' => null];

        case 'receipt':
            return $builder->receipt($docId) + ['verify' => null];

        case 'prescription':
            if ($patientId === '' && strpos($docId, 'RX-') === 0) {
                $st = $pdo->prepare('SELECT id FROM patients WHERE mrn = ? AND tenant_id = ?');
                $st->execute([substr($docId, 3), $tenantId]);
                $patientId = (string) ($st->fetchColumn() ?: '');
            }
            // The patient must be in this clinic before a verification link is made for them.
            $own = $pdo->prepare('SELECT id FROM patients WHERE id = ? AND tenant_id = ? LIMIT 1');
            $own->execute([$patientId, $tenantId]);
            if ($patientId === '' || !$own->fetchColumn()) {
                throw new \RuntimeException('That patient is not in this clinic.');
            }
            $doctor = nxAttendingDoctor($pdo);
            $svc = new PrescriptionVerificationService();
            $token = $svc->getOrCreateToken($pdo, $tenantId, $patientId, $visitId, $doctor['id'] ?? null);
            $url = $svc->getVerificationUrl($token);
            $pdf = $builder->prescription($patientId, $visitId, $url, $token, $doctor);
            return $pdf + ['verify' => ['url' => $url, 'token' => $token]];
    }
    return null;
}
