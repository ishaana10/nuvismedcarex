<?php
declare(strict_types=1);

namespace ClinicFlow\Services;

use ClinicFlow\Utils\SimplePdf;

/**
 * PDFs of clinic documents (lab request, medical certificate, prescription) for emailing to a patient.
 * They follow the clinic's document settings (title, accent colour, notes, date format) and carry the
 * doctor's signature and stamp. Every record is looked up inside the clinic given, nothing else.
 */
final class DocumentPdfService
{
    private string $root;

    /**
     * @param array $clinic   name, subtitle, address, logo (as nxClinic() returns)
     * @param array $settings clinic_phone, clinic_email, doc_prc_no ... (as nxSettings() returns)
     */
    public function __construct(private \PDO $pdo, private string $tenantId, private array $clinic = [], private array $settings = [], ?string $root = null)
    {
        $this->root = rtrim($root ?? dirname(__DIR__, 2), '/');
    }

    /** @return array{filename:string, bytes:string} */
    public function labRequest(string $orderId): array
    {
        $svc = new LabOrderService($this->pdo);
        $order = $svc->getOrderWithItems($orderId, $this->tenantId);
        if (!$order) throw new \RuntimeException('That lab request was not found in this clinic.');
        $patient = $this->patient((string) $order['patient_id']);
        $doctor = $this->doctorByName((string) ($order['ordered_by'] ?? ''));

        $pdf = $this->start('Lab request', '#164487');
        $accent = $this->accent('#164487');
        $this->header($pdf, $accent, 'LABORATORY REQUEST');
        $this->patientBlock($pdf, $patient);
        $pdf->field('Requested on', $this->date($order['created_at'] ?? '', 'd M Y'));
        $pdf->field('Requested by', $this->doctorLabel($doctor, (string) ($order['ordered_by'] ?? '')));
        $pdf->field('Urgency', ucfirst((string) ($order['urgency'] ?? 'Normal')));
        $pdf->skip(8);
        $this->heading($pdf, 'Tests requested', $accent);
        $items = $order['items'] ?: [['test_name' => $order['test_name'] ?? '', 'category' => $order['category'] ?? '', 'instructions' => '']];
        foreach ($items as $it) {
            $line = '- ' . trim((string) ($it['test_name'] ?? ''));
            $cat = trim((string) ($it['category'] ?? ''));
            $pdf->paragraph($line . ($cat !== '' && $cat !== 'General' ? '   (' . $cat . ')' : ''), 10.5, true, [0.1, 0.13, 0.18], $pdf->left() + 6);
            $ins = trim((string) ($it['instructions'] ?? ''));
            if ($ins !== '') $pdf->paragraph($ins, 9.5, false, [0.35, 0.4, 0.46], $pdf->left() + 16);
        }
        $notes = trim((string) ($order['clinical_notes'] ?? ''));
        if ($notes !== '') {
            $pdf->skip(8);
            $this->heading($pdf, 'Clinical notes', $accent);
            $pdf->paragraph($notes, 10);
        }
        $this->signature($pdf, $doctor, (string) ($order['ordered_by'] ?? ''), false);
        $pdf->skip(14);
        $pdf->paragraph('Please bring this request to the laboratory.', 9, false, [0.35, 0.4, 0.46]);
        return $this->finish($pdf, 'Lab-request-' . $this->slug($patient));
    }

    /** @param string $idOrNumber certificate id or certificate number */
    public function certificate(string $idOrNumber): array
    {
        $st = $this->pdo->prepare('SELECT * FROM medical_certificates WHERE (id = ? OR certificate_number = ?) AND tenant_id = ?');
        $st->execute([$idOrNumber, $idOrNumber, $this->tenantId]);
        $cert = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$cert) throw new \RuntimeException('That medical certificate was not found in this clinic.');
        $patient = $this->patient((string) $cert['patient_id']);
        $doctor = $this->doctorByName((string) ($cert['doctor_name'] ?? ''));
        $cfg = (new DocumentTemplateSettings($this->pdo, $this->tenantId))->load('certificate');
        $fmt = $cfg['date_format'] ?: 'd M Y';
        $accent = $this->accent((string) $cfg['accent']);

        $pdf = $this->start('Medical certificate ' . $cert['certificate_number'], $accent);
        $this->header($pdf, $accent, $cfg['header_title'] ?: 'OFFICIAL MEDICAL CERTIFICATE', $cfg['header_subtitle'] ?: '');
        $pdf->field('Certificate no.', (string) $cert['certificate_number']);
        $pdf->field('Date issued', $this->date($cert['issue_date'] ?? '', $fmt));
        $pdf->skip(6);
        $this->patientBlock($pdf, $patient);
        $pdf->skip(6);
        $this->heading($pdf, 'Findings', $accent);
        if (!empty($cert['problem_category'])) $pdf->field('Category', (string) $cert['problem_category']);
        $pdf->field('Diagnosis', (string) $cert['diagnosis']);
        $pdf->field('Fitness', (string) $cert['fitness_status']);
        if (!empty($cert['fit_status_details'])) $pdf->field('Details', (string) $cert['fit_status_details']);
        foreach (['illness_from' => 'Ill from', 'resume_on' => 'Resume on', 'review_on' => 'Review on'] as $k => $label) {
            if (!empty($cert[$k])) $pdf->field($label, $this->date($cert[$k], $fmt));
        }
        if (!empty($cert['recommendations'])) {
            $pdf->skip(6);
            $this->heading($pdf, 'Recommendations', $accent);
            $pdf->paragraph((string) $cert['recommendations'], 10);
        }
        $this->signature($pdf, $doctor, (string) ($cert['doctor_name'] ?? ''), true, (string) ($cert['prc_number'] ?? ''));
        $pdf->skip(16);
        if (trim((string) $cfg['disclaimer']) !== '') $pdf->paragraph((string) $cfg['disclaimer'], 8.5, false, [0.4, 0.45, 0.5]);
        if (trim((string) $cfg['footer_note']) !== '') $pdf->paragraph((string) $cfg['footer_note'], 8.5, false, [0.4, 0.45, 0.5]);
        return $this->finish($pdf, 'Medical-certificate-' . preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $cert['certificate_number']));
    }

    /** @param string $patientId patient id or MRN */
    public function prescription(string $patientId, string $visitId = '', ?string $verifyUrl = null, ?string $token = null, ?array $attending = null): array
    {
        $st = $this->pdo->prepare('SELECT * FROM patients WHERE (id = ? OR mrn = ?) AND tenant_id = ?');
        $st->execute([$patientId, $patientId, $this->tenantId]);
        $patient = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$patient) throw new \RuntimeException('That patient was not found in this clinic.');
        if ($visitId !== '') {
            $q = $this->pdo->prepare('SELECT * FROM prescriptions WHERE patient_id = ? AND tenant_id = ? AND visit_id = ? ORDER BY created_at ASC');
            $q->execute([$patient['id'], $this->tenantId, $visitId]);
        } else {
            $q = $this->pdo->prepare('SELECT * FROM prescriptions WHERE patient_id = ? AND tenant_id = ? ORDER BY created_at ASC');
            $q->execute([$patient['id'], $this->tenantId]);
        }
        $rx = $q->fetchAll(\PDO::FETCH_ASSOC);
        if (!$rx) throw new \RuntimeException('There are no prescriptions to send for this patient.');
        $cfg = (new DocumentTemplateSettings($this->pdo, $this->tenantId))->load('prescription');
        $accent = $this->accent((string) $cfg['accent']);
        $doctor = $attending ?? [];

        $pdf = $this->start('Prescription', $accent);
        $this->header($pdf, $accent, $cfg['header_title'] ?: 'OFFICIAL MEDICAL PRESCRIPTION', $cfg['header_subtitle'] ?: '');
        $this->patientBlock($pdf, $patient);
        if (!empty($patient['known_allergies'])) $pdf->field('Allergies', (string) $patient['known_allergies']);
        $pdf->skip(8);
        $this->heading($pdf, 'Medicines', $accent);
        foreach ($rx as $i => $r) {
            $pdf->ensure(48);
            $pdf->paragraph(($i + 1) . '.  ' . trim((string) ($r['medication_name'] ?? '')), 11, true);
            $detail = array_filter([(string) ($r['dosage'] ?? ''), (string) ($r['frequency'] ?? ''), !empty($r['duration']) ? 'for ' . $r['duration'] : '']);
            if ($detail) $pdf->paragraph(implode('  -  ', $detail), 10, false, [0.2, 0.25, 0.32], $pdf->left() + 16);
            if (!empty($r['instructions'])) $pdf->paragraph((string) $r['instructions'], 9.5, false, [0.35, 0.4, 0.46], $pdf->left() + 16);
            $pdf->skip(4);
        }
        $this->signature($pdf, $doctor, (string) ($doctor['name'] ?? ''), true);
        if ($verifyUrl) {
            $pdf->ensure(110);
            $pdf->skip(12);
            $png = $this->qrPng($verifyUrl);
            $top = $pdf->y();
            if ($png !== null) $pdf->jpeg($png, $pdf->left(), $top, 80, 80);
            $tx = $pdf->left() + 92;
            $pdf->paragraph('Pharmacy verification', 10, true, [0.1, 0.13, 0.18], $tx);
            $pdf->paragraph('Scan the code or open:', 9, false, [0.35, 0.4, 0.46], $tx);
            $pdf->paragraph($verifyUrl, 8.5, false, [0.15, 0.35, 0.75], $tx);
            if ($token) $pdf->paragraph('Token: ' . $token, 8.5, false, [0.35, 0.4, 0.46], $tx);
            $pdf->moveTo(max($pdf->y(), $top + 84));
        }
        $pdf->skip(14);
        if (trim((string) $cfg['disclaimer']) !== '') $pdf->paragraph((string) $cfg['disclaimer'], 8.5, false, [0.4, 0.45, 0.5]);
        if (trim((string) $cfg['footer_note']) !== '') $pdf->paragraph((string) $cfg['footer_note'], 8.5, false, [0.4, 0.45, 0.5]);
        return $this->finish($pdf, 'Prescription-' . $this->slug($patient));
    }

    // ------------------------------------------------------------------ layout helpers

    private function start(string $title, string $accent): SimplePdf
    {
        $pdf = new SimplePdf($title);
        $pdf->footerText(($this->clinic['name'] ?? '') . '  |  Issued ' . date('d M Y') . ' with Medix');
        return $pdf;
    }

    private function header(SimplePdf $pdf, string $accent, string $title, string $subtitle = ''): void
    {
        $rgb = $this->rgb($accent);
        $top = $pdf->y();
        $tx = $pdf->left();
        $logo = $this->logoJpeg();
        if ($logo !== null) { $pdf->jpeg($logo, $pdf->left(), $top, 46, 46); $tx += 58; }
        $pdf->paragraph((string) ($this->clinic['name'] ?? 'Clinic'), 17, true, $rgb, $tx);
        $sub = $subtitle !== '' ? $subtitle : (string) ($this->clinic['subtitle'] ?? '');
        if ($sub !== '') $pdf->paragraph($sub, 9.5, false, [0.35, 0.4, 0.46], $tx);
        $contact = array_filter([(string) ($this->clinic['address'] ?? ''), (string) ($this->settings['clinic_phone'] ?? ''), (string) ($this->settings['clinic_email'] ?? '')]);
        if ($contact) $pdf->paragraph(implode('   |   ', $contact), 8.5, false, [0.4, 0.45, 0.5], $tx);
        $pdf->moveTo(max($pdf->y(), $top + ($logo !== null ? 50 : 0)));
        $pdf->skip(4);
        $pdf->rule($rgb, 2);
        $pdf->skip(14);
        $pdf->paragraph($title, 13, true, [0.1, 0.13, 0.18]);
        $pdf->skip(8);
    }

    private function heading(SimplePdf $pdf, string $text, string $accent): void
    {
        $pdf->ensure(34);
        $pdf->paragraph(strtoupper($text), 9.5, true, $this->rgb($accent));
        $pdf->rule([0.85, 0.88, 0.91], 0.6);
        $pdf->skip(5);
    }

    private function patientBlock(SimplePdf $pdf, array $patient): void
    {
        $name = trim(($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? ''));
        $pdf->field('Patient', $name . (!empty($patient['mrn']) ? '   (' . $patient['mrn'] . ')' : ''));
        $bits = array_filter([
            !empty($patient['dob']) ? 'Born ' . $this->date($patient['dob'], 'd M Y') : '',
            isset($patient['age']) && $patient['age'] !== '' ? $patient['age'] . ' yrs' : '',
            (string) ($patient['gender'] ?? ''),
        ]);
        if ($bits) $pdf->field('Details', implode('   |   ', $bits));
    }

    private function signature(SimplePdf $pdf, ?array $doctor, string $fallbackName, bool $withStamp, string $prc = ''): void
    {
        $pdf->ensure(110);
        $pdf->skip(22);
        $top = $pdf->y();
        $sig = $this->imageFromStored((string) ($doctor['esignature'] ?? ''), ['signatures']);
        if ($sig !== null) $pdf->jpeg($sig, $pdf->left(), $top, 140, 50);
        if ($withStamp) {
            $stamp = $this->imageFromStored((string) ($doctor['digital_stamp'] ?? ''), ['stamps']);
            if ($stamp !== null) $pdf->jpeg($stamp, $pdf->left() + 180, $top - 6, 70, 70);
        }
        $pdf->moveTo($top + 54);
        $pdf->rule([0.5, 0.55, 0.6], 0.7, $pdf->left(), $pdf->left() + 170);
        $pdf->skip(4);
        $name = (string) ($doctor['name'] ?? $fallbackName);
        if ($name !== '') $pdf->paragraph($this->doctorLabel($doctor, $name), 10, true);
        $prc = $prc !== '' ? $prc : (string) ($doctor['prc_number'] ?? $this->settings['doc_prc_no'] ?? '');
        if ($prc !== '') $pdf->paragraph('Registration no. ' . $prc, 9, false, [0.35, 0.4, 0.46]);
    }

    private function doctorLabel(?array $doctor, string $fallback): string
    {
        $n = trim((string) ($doctor['name'] ?? $fallback));
        if ($n === '') return '';
        return preg_match('/^(dr|prof)\b/i', $n) ? $n : 'Dr. ' . $n;
    }

    private function finish(SimplePdf $pdf, string $base): array
    {
        return ['filename' => $base . '.pdf', 'bytes' => $pdf->output()];
    }

    // ------------------------------------------------------------------ data helpers

    private function patient(string $id): array
    {
        $st = $this->pdo->prepare('SELECT * FROM patients WHERE id = ? AND tenant_id = ?');
        $st->execute([$id, $this->tenantId]);
        $p = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$p) throw new \RuntimeException('That patient was not found in this clinic.');
        return $p;
    }

    private function doctorByName(string $name): ?array
    {
        $name = trim($name);
        if ($name === '') return null;
        $st = $this->pdo->prepare('SELECT * FROM doctors WHERE tenant_id = ? AND name = ? LIMIT 1');
        $st->execute([$this->tenantId, $name]);
        return $st->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /** A picture the clinic stored (signature / stamp) as JPEG bytes, or null. */
    private function imageFromStored(string $path, array $folders): ?string
    {
        $path = ltrim($path, '/');
        if (!preg_match('#^uploads/(' . implode('|', $folders) . ')/[A-Za-z0-9_.-]+\.(png|jpe?g|webp|gif)$#i', $path)) return null;
        $f = $this->root . '/' . $path;
        return is_file($f) ? SimplePdf::toJpeg((string) file_get_contents($f), 700) : null;
    }

    private function logoJpeg(): ?string
    {
        $logo = ltrim((string) ($this->clinic['logo'] ?? ''), '/');
        if ($logo === '' || str_contains($logo, '..') || preg_match('#^[a-z]+://#i', $logo)) return null;
        $f = $this->root . '/' . $logo;
        return is_file($f) ? SimplePdf::toJpeg((string) file_get_contents($f), 400) : null;
    }

    private function qrPng(string $url): ?string
    {
        try {
            $uri = \ClinicFlow\Utils\QrCode::pngDataUri($url, 4);
            return SimplePdf::toJpeg((string) base64_decode(substr($uri, strpos($uri, ',') + 1)), 400);
        } catch (\Throwable) {
            return null;
        }
    }

    private function accent(string $hex): string
    {
        return preg_match('/^#[0-9a-fA-F]{6}$/', $hex) ? $hex : '#164487';
    }

    private function rgb(string $hex): array
    {
        return [hexdec(substr($hex, 1, 2)) / 255, hexdec(substr($hex, 3, 2)) / 255, hexdec(substr($hex, 5, 2)) / 255];
    }

    private function date(mixed $d, string $fmt): string
    {
        return ($d && strtotime((string) $d)) ? date($fmt, strtotime((string) $d)) : '';
    }

    private function slug(array $patient): string
    {
        return preg_replace('/[^A-Za-z0-9]+/', '-', trim(($patient['first_name'] ?? '') . '-' . ($patient['last_name'] ?? ''))) ?: 'patient';
    }
}
