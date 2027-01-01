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

        $pdf = new SimplePdf('Lab request');
        $pdf->footerText('');
        $ink = [0, 0, 0]; $grey = [0.4, 0.45, 0.5]; $panel = [0.945, 0.96, 0.976]; $panel2 = [0.973, 0.98, 0.988];
        $L = $pdf->left(); $R = SimplePdf::W - $L; $W = $R - $L;
        $clinicName = (string) ($this->clinic['name'] ?? '');
        $when = strtotime((string) ($order['created_at'] ?? '')) ?: time();
        $items = $order['items'] ?: [['test_name' => $order['test_name'] ?? '', 'category' => $order['category'] ?? '', 'instructions' => '']];
        $names = array_map(static fn($i) => strtolower(trim((string) ($i['test_name'] ?? ''))), $items);
        $req = static function (array $kw) use ($names): bool {
            foreach ($names as $n) { foreach ($kw as $k) { if (stripos($n, strtolower($k)) !== false) return true; } }
            return false;
        };
        $box = function (float $x, float $top, bool $on) use ($pdf): void {
            $pdf->tickBoxPlain($x, $top, 9, $on);
        };

        // Clinic heading (above the form)
        $y = $pdf->y();
        $pdf->drawText($L, $y + 14, $clinicName, 14, true, [0.09, 0.27, 0.53]);
        $pdf->drawText($L, $y + 28, 'LABORATORY REQUEST FORM', 9, true, $grey);
        $y += 40;

        // Outer frame is drawn last (needs the final height); start the table
        $frameTop = $y;
        $y += 4; $x0 = $L + 4; $w0 = $W - 8;

        // Patient / requester
        $half = $w0 / 2;
        $pdf->box($x0, $y, $half, 16, $panel, $ink); $pdf->box($x0 + $half, $y, $half, 16, $panel, $ink);
        $pdf->drawText($x0 + 5, $y + 11.5, 'Patient Details:', 9, true, $ink);
        $pdf->drawText($x0 + $half + 5, $y + 11.5, 'Requester Details:', 9, true, $ink);
        $y += 16;
        $rowH = 26;
        $cell = function (float $x, float $w, float $top, float $h) use ($pdf, $ink): void { $pdf->box($x, $top, $w, $h, [1, 1, 1], $ink); };
        $cell($x0, $half, $y, $rowH); $cell($x0 + $half, $half, $y, $rowH);
        $pdf->drawText($x0 + 5, $y + 16, 'Name:', 9, true, $ink);
        $pdf->drawText($x0 + 5 + $pdf->textWidth('Name: ', 9, true), $y + 16, trim(($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? '')), 9, false, $ink);
        $pdf->drawText($x0 + $half + 5, $y + 10, 'Sample taken from patient:', 9, true, $ink);
        $pdf->drawText($x0 + $half + 5, $y + 21, 'Date: ' . date('Y-m-d', $when) . '      Time: ' . date('H:i', $when), 9, false, $ink);
        $y += $rowH;
        $cell($x0, $half, $y, 20); $cell($x0 + $half, $half, $y, 20);
        $pdf->drawText($x0 + 5, $y + 13, 'Sample Type:', 9, true, $ink);
        $pdf->drawText($x0 + 5 + $pdf->textWidth('Sample Type: ', 9, true), $y + 13, (string) ($order['sample_type'] ?? 'Blood / Urine / Swab'), 9, false, $ink);
        $box($x0 + $half + 6, $y + 5, false); $pdf->drawText($x0 + $half + 19, $y + 13, 'Fasting', 9, false, $ink);
        $box($x0 + $half + 86, $y + 5, false); $pdf->drawText($x0 + $half + 99, $y + 13, 'Non - Fasting', 9, false, $ink);
        $y += 20;
        $cell($x0, $w0, $y, 20);
        $cx = $x0 + 6;
        foreach (['Blood' => true, 'Urine' => false, 'Swab' => false, 'Faeces' => false, 'Sputum' => false, 'Fluids' => false, 'Other, namely: ________' => false] as $t => $on) {
            $box($cx, $y + 5.5, $on); $pdf->drawText($cx + 13, $y + 13.5, $t, 9, false, $ink);
            $cx += 13 + $pdf->textWidth($t, 9) + 22;
        }
        $y += 24;

        // Clinical information
        $notes = trim((string) ($order['clinical_notes'] ?? '')) ?: 'None specified';
        $nl = $pdf->wrap($notes, 9, $w0 - 140, 'italic');
        $h = max(26, 8 + 11 * count($nl));
        $pdf->box($x0, $y, 128, $h, $panel2, $ink); $pdf->box($x0 + 128, $y, $w0 - 128, $h, [1, 1, 1], $ink);
        foreach (['Relevant clinical', 'information:'] as $k => $t) { $pdf->drawText($x0 + 5, $y + 11 + $k * 10, $t, 8.5, true, $ink); }
        foreach ($nl as $k => $l) { $pdf->drawText($x0 + 134, $y + 12 + $k * 11, $l, 9, 'italic', $ink); }
        $y += $h + 4;

        // Examination requested
        $pdf->box($x0, $y, $w0, 16, $panel, $ink);
        $pdf->drawText($x0 + 5, $y + 11.5, 'Examination Requested:', 9, true, $ink);
        $y += 16;
        $cols = [
            ['Biochemistry', [
                ['Renal Function Test', ['renal']], ['Liver Function Tests', ['liver']], ['Cardiac Enzymes', ['cardiac']], ['Lipid Profile', ['lipid']],
                ['PIH Profile', ['pih']], ['SBR', ['sbr']], ['Amylase', ['amylase']], ['ASOT', ['asot']], ['RF', ['rf']], ['UA', ['ua']], ['Minerals', ['minerals']],
                ['FBS , RBS', ['fbs', 'rbs', 'blood sugar', 'glucose']], ['hba1c', ['hba1c']], ['TFT', ['tft', 'thyroid']], ['B12 / Folate', ['b12', 'folate']],
                ['Cortisol', ['cortisol']], ['Ferritin', ['ferritin']], ['Urine ACR', ['urine acr']], ['Vit D', ['vit d']], ['24HR Urine Creatinine Clearance', ['creatinine clearance']],
            ]],
            ['Serology', [
                ['PSA', ['psa']], ['BHCG', ['bhcg']], ['Prolactin', ['prolactin']], ['LH', ['lh']], ['FSH', ['fsh']], ['Progesterone', ['progesterone']],
                ['Oestrogen', ['oestrogen', 'estrogen']], ['Testosterone', ['testosterone']], ['24 hr Urine Protein', ['24 hr urine protein']],
                ['#Serology'], ['RPR', ['rpr']], ['TPHA', ['tpha']], ['Hep B', ['hep b']], ['Hep C', ['hep c']], ['HIV', ['hiv']], ['Dengue', ['dengue']],
                ['Leptospirosis', ['leptospirosis']], ['ANA', ['ana']], ['Ds DNA', ['ds dna']],
            ]],
            ['Hematology', [
                ['FBC', ['fbc', 'cbc', 'blood count']], ['Coagulation Profile', ['coagulation']], ['ESR', ['esr']],
                ['#Microbiology'], ['Urine', ['urine']], ['Microscopy', ['microscopy']], ['Urine Analysis', ['urine analysis', 'urinalysis']],
                ['Culture / Sensitivity', ['culture', 'sensitivity']], ['Swabs', ['swabs']], ['~Throat / Ear / Eye / Wound / HVS'],
                ['Stool Test', ['stool']], ['Semen Analysis', ['semen']], ['MBA', ['mba']],
            ]],
        ];
        $widths = [$w0 * 0.33, $w0 * 0.30, $w0 * 0.22, $w0 * 0.15];
        // Tests not on the form go under "Additional Tests"
        $known = ['renal','liver','cardiac','lipid','pih','sbr','amylase','asot','rf','ua','minerals','fbs','rbs','hba1c','tft','b12','folate','cortisol','ferritin','urine acr','vit d','creatinine clearance','psa','bhcg','prolactin','lh','fsh','progesterone','oestrogen','testosterone','24 hr urine protein','rpr','tpha','hep b','hep c','hiv','dengue','leptospirosis','ana','ds dna','fbc','cbc','coagulation','esr','urine','microscopy','culture','swabs','stool','semen','mba'];
        $extra = [];
        foreach ($items as $it) {
            $tn = trim((string) ($it['test_name'] ?? ''));
            $hit = false;
            foreach ($known as $k) { if ($tn !== '' && stripos($tn, $k) !== false) { $hit = true; break; } }
            if (!$hit && $tn !== '') $extra[] = $tn;
        }
        $lineH = 12.5;
        $tallest = 0;
        foreach ($cols as $c) { $tallest = max($tallest, count($c[1])); }
        $gridH = 8 + $tallest * $lineH + 10;
        // header cells
        $hx = $x0;
        foreach (['Biochemistry', 'Serology', 'Hematology', 'Additional Tests:'] as $i => $t) {
            $pdf->box($hx, $y, $widths[$i], 15, $panel2, $ink);
            $pdf->drawText($hx + 5, $y + 10.5, $t, $i === 3 ? 7.5 : 8.5, true, $ink);
            $hx += $widths[$i];
        }
        $y += 15;
        $pdf->moveTo($y); $pdf->ensure($gridH); $y = $pdf->y();
        $hx = $x0;
        foreach ($widths as $i => $cw) {
            $pdf->box($hx, $y, $cw, $gridH, [1, 1, 1], $ink);
            $ly = $y + 6;
            if ($i < 3) {
                foreach ($cols[$i][1] as $row) {
                    $label = $row[0];
                    if ($label[0] === '#') { $pdf->hline($hx + 1, $hx + $cw - 1, $ly + 2, $ink, 0.7); $pdf->drawText($hx + 5, $ly + 11, substr($label, 1), 8.5, true, $ink); $ly += $lineH; continue; }
                    if ($label[0] === '~') { $pdf->drawText($hx + 14, $ly + 8, substr($label, 1), 5.8, 'italic', $grey); $ly += 10; continue; }
                    $box($hx + 5, $ly + 1.5, $req($row[1]));
                    $pdf->drawText($hx + 18, $ly + 9, $label, 8, false, $ink);
                    $ly += $lineH;
                }
            } else {
                if ($extra) { foreach ($extra as $e) { foreach ($pdf->wrap('- ' . $e, 8, $cw - 10, true) as $l) { $pdf->drawText($hx + 5, $ly + 9, $l, 8, true, $ink); $ly += 11; } } }
                else { $pdf->drawText($hx + 5, $ly + 9, 'None specified', 8, 'italic', [0.6, 0.65, 0.7]); }
            }
            $hx += $cw;
        }
        $y += $gridH + 6;

        if (!empty($order['results'])) {
            $pdf->moveTo($y);
            $pdf->paragraph('Laboratory Results & Findings:' . (!empty($order['is_abnormal']) ? '   (ABNORMAL FINDINGS)' : '   (NORMAL)'), 9, true);
            $pdf->paragraph((string) $order['results'], 9);
            $y = $pdf->y() + 4;
        }

        // Authorisation footer
        $pdf->moveTo($y); $pdf->ensure(80); $y = $pdf->y() + 4;
        $pdf->hline($x0, $x0 + $w0, $y, $ink, 0.8);
        $pdf->drawText($x0, $y + 13, 'REQUESTING FACILITY STAMP:', 7.5, true, $grey);
        $pdf->box($x0, $y + 18, 110, 32, [1, 1, 1], [0.6, 0.65, 0.7]);
        $cl = $pdf->wrap($clinicName, 7.5, 100);
        foreach ($cl as $k => $l) { $pdf->drawText($x0 + 55 - $pdf->textWidth($l, 7.5) / 2, $y + 31 + $k * 9, $l, 7.5, false, $grey); }
        $sig = $this->imageFromStored((string) ($doctor['esignature'] ?? ''), ['signatures']);
        if ($sig) $pdf->jpeg($sig, $x0 + $w0 - 160, $y + 6, 150, 36);
        $dn = $this->doctorLabel($doctor, (string) ($order['ordered_by'] ?? ''));
        $pdf->hline($x0 + $w0 - 190, $x0 + $w0, $y + 48, $ink, 0.8);
        if ($dn !== '') $pdf->drawText($x0 + $w0 - $pdf->textWidth($dn, 10, 'italic') - 2, $y + 45, $dn, 10, 'italic', $ink);
        $t = 'Authorized Physician Signature';
        $pdf->drawText($x0 + $w0 - $pdf->textWidth($t, 8.5, true), $y + 60, $t, 8.5, true, $ink);
        $fy = $y + 70;
        $pdf->stroke($L, $frameTop, $W, $fy - $frameTop);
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
        if (($cfg['layout'] ?? 'classic') === 'form') {
            return $this->certificateForm($cert, $patient, $doctor, $cfg);
        }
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

        $pdf = new SimplePdf('Prescription');
        $pdf->footerText('');
        $acc = $this->rgb($accent);
        $ink = [0.118, 0.161, 0.231]; $grey = [0.39, 0.45, 0.53]; $panel = [0.973, 0.98, 0.988]; $edge = [0.886, 0.91, 0.941];
        $L = $pdf->left(); $R = SimplePdf::W - $L; $W = $R - $L;
        $fmt = $cfg['date_format'] ?: 'd M Y';
        $on = static fn(string $k): bool => !empty($cfg[$k]);

        // ---- header: logo + name/subtitle/contact | Rx + date
        $top = $pdf->y();
        $logo = $on('show_logo') ? $this->logoJpeg((string) ($cfg['logo'] ?: ($this->clinic['logo'] ?? ''))) : null;
        $tx = $L;
        if ($logo) { $lw = DocumentTemplateSettings::logoWidth((string) $cfg['logo_size']) * 0.75; $pdf->jpeg($logo, $L, $top, $lw, 50); $tx += $lw + 10; }
        $y = $top;
        $pdf->drawText($tx, $y + 17, strtoupper((string) ($this->clinic['name'] ?? 'Clinic')), 17, true, $acc); $y += 22;
        $sub = $cfg['header_subtitle'] ?: (string) ($this->clinic['subtitle'] ?? '');
        if ($sub !== '') { $pdf->drawText($tx, $y + 9, $sub, 9, false, $acc); $y += 12; }
        $contact = [];
        if ($on('show_address') && !empty($this->clinic['address'])) $contact[] = (string) $this->clinic['address'];
        if ($on('show_phone') && !empty($this->settings['clinic_phone'])) $contact[] = 'Phone: ' . $this->settings['clinic_phone'];
        if ($on('show_email') && !empty($this->settings['clinic_email'])) $contact[] = (string) $this->settings['clinic_email'];
        if ($on('show_website') && !empty($this->settings['clinic_website'])) $contact[] = (string) $this->settings['clinic_website'];
        if ($contact) { foreach ($pdf->wrap(implode('  |  ', $contact), 8.5, $W - 120 - ($tx - $L)) as $l) { $pdf->drawText($tx, $y + 9, $l, 8.5, false, $grey); $y += 11; } }
        if ($on('show_rx_symbol')) { $pdf->drawText($R - $pdf->textWidth('Rx', 22, true), $top + 20, 'Rx', 22, true, $acc); }
        $d = 'Date: ' . date($fmt);
        $pdf->drawText($R - $pdf->textWidth($d, 9), $top + 36, $d, 9, false, $grey);
        $y = max($y, $top + ($logo ? 52 : 0)) + 6;
        $pdf->hline($L, $R, $y, $acc, 2);
        $y += 16;
        $title = (string) ($cfg['header_title'] ?: 'OFFICIAL MEDICAL PRESCRIPTION');
        $tw = $pdf->textWidth($title, 8.5, true);
        $pdf->hline($L, $R, $y, $edge, 0.6);
        $pdf->drawText(($L + $R) / 2 - $tw / 2, $y + 13, $title, 8.5, true, $grey);
        $pdf->hline($L, $R, $y + 19, $edge, 0.6);
        $y += 32;

        // ---- patient box
        $pdf->box($L, $y, $W, 62, $panel, $edge);
        $pdf->drawText($L + 12, $y + 16, 'PATIENT NAME', 7.5, true, $grey);
        $pdf->drawText($L + 12, $y + 31, trim(($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? '')), 11, true, $ink);
        $pdf->drawText($L + 12, $y + 45, 'DOB: ' . ($patient['dob'] ?? ''), 8.5, false, $grey);
        $pdf->drawText($L + $W / 2, $y + 16, 'MEDICAL RECORD NO.', 7.5, true, $grey);
        $pdf->drawText($L + $W / 2, $y + 31, (string) ($patient['mrn'] ?? ''), 11, true, $ink);
        if ($on('show_allergies')) {
            $al = 'Allergies: ';
            $pdf->drawText($L + $W / 2, $y + 45, $al, 8.5, false, $grey);
            $pdf->drawText($L + $W / 2 + $pdf->textWidth($al, 8.5), $y + 45, (string) (($patient['known_allergies'] ?? '') ?: 'NKDA'), 8.5, true, [0.8, 0.1, 0.1]);
        }
        $y += 76;
        $pdf->moveTo($y);

        // ---- medicines
        $pdf->drawText($L, $y + 9, 'PRESCRIBED MEDICATION DETAILS', 8.5, true, $grey);
        $pdf->hline($L, $R, $y + 16, $edge, 0.6);
        $y += 26;
        foreach ($rx as $i => $r) {
            $meta = [];
            $meta[] = ['Frequency: ', (string) ($r['frequency'] ?? '')];
            $meta[] = ['Duration: ', (string) ($r['duration'] ?? '')];
            if (!empty($r['instructions'])) $meta[] = ['Sig: ', (string) $r['instructions']];
            $metaLines = [];
            foreach ($meta as [$k, $v]) { $metaLines[] = [$k, $v]; }
            $boxH = 22 + 13 * count($metaLines) / 1.0;
            $pdf->moveTo($y); $pdf->ensure($boxH + 10); $y = $pdf->y();
            $pdf->box($L, $y, $W, $boxH, $panel, $edge);
            $pdf->drawText($L + 10, $y + 15, ($i + 1) . '. ' . trim((string) ($r['medication_name'] ?? '')), 11, true, $ink);
            $dose = (string) ($r['dosage'] ?? '');
            $pdf->drawText($R - 10 - $pdf->textWidth($dose, 10, true), $y + 15, $dose, 10, true, [0.12, 0.25, 0.6]);
            $ly = $y + 15;
            foreach ($metaLines as [$k, $v]) {
                $ly += 13;
                $pdf->drawText($L + 10, $ly, $k, 9, true, $ink);
                $pdf->drawText($L + 10 + $pdf->textWidth($k, 9, true), $ly, $v, 9, false, [0.27, 0.32, 0.39]);
            }
            $y += $boxH + 7;
        }
        $pdf->moveTo($y + 4);

        // ---- verification QR
        if ($on('show_verification_qr') && $verifyUrl) {
            $pdf->ensure(96); $y = $pdf->y();
            $pdf->box($L, $y, $W, 84, $panel, $edge);
            $png = $this->qrPng($verifyUrl);
            if ($png !== null) $pdf->jpeg($png, $L + 10, $y + 6, 72, 72);
            $qx = $L + 94;
            $pdf->drawText($qx, $y + 20, 'Pharmacy Verification QR Code', 10, true, $ink);
            $pdf->drawText($qx, $y + 33, 'Scan with a phone camera to verify this prescription with the dispensing pharmacy.', 8, false, $grey);
            if ($token) $pdf->drawText($qx, $y + 48, 'Token: ' . $token, 8.5, true, [0.12, 0.25, 0.6]);
            foreach ($pdf->wrap($verifyUrl, 7.5, $W - 104) as $k => $l) { $pdf->drawText($qx, $y + 61 + $k * 9, $l, 7.5, false, [0.15, 0.35, 0.75]); }
            $pdf->moveTo($y + 96);
        }

        // ---- refill policy + disclaimer
        $pdf->ensure(60); $y = $pdf->y();
        $note = 'Refill Policy: ' . (string) $cfg['footer_note'];
        $noteL = $pdf->wrap($note, 8.5, $W - 20); $disL = $pdf->wrap((string) $cfg['disclaimer'], 8.5, $W - 20, 'italic');
        $h = 14 + 11 * (count($noteL) + count($disL));
        $pdf->box($L, $y, $W, $h, $panel, $edge);
        $ly = $y + 6;
        foreach ($noteL as $l) { $ly += 11; $pdf->drawText($L + 10, $ly, $l, 8.5, false, [0.27, 0.32, 0.39]); }
        foreach ($disL as $l) { $ly += 11; $pdf->drawText($L + 10, $ly, $l, 8.5, 'italic', $grey); }
        $pdf->moveTo($y + $h + 14);

        // ---- signature block
        $pdf->ensure(150); $y = $pdf->y();
        $pdf->hline($L, $R, $y, [0.8, 0.84, 0.88], 0.8);
        $y += 12;
        $stamp = $on('show_stamp') ? $this->imageFromStored((string) ($doctor['digital_stamp'] ?? ''), ['stamps']) : null;
        $sig = $on('show_signature') ? $this->imageFromStored((string) ($doctor['esignature'] ?? ''), ['signatures']) : null;
        if ($stamp) $pdf->jpeg($stamp, $L, $y, 110, 80);
        $pdf->drawText($L, $y + ($stamp ? 92 : 10), 'SUBSTITUTION', 7.5, true, $grey);
        $pdf->drawText($L, $y + ($stamp ? 104 : 22), 'Refill:  [ ] 0   [ ] 1   [ ] 2   [ ] 3   [ ] PRN', 9, false, [0.27, 0.32, 0.39]);
        $bx = $R - 190;
        if ($sig) $pdf->jpeg($sig, $R - 150, $y, 150, 46);
        $ny = $y + 56;
        $dn = (string) ($doctor['name'] ?? '');
        $pdf->hline($bx, $R, $ny, [0.6, 0.65, 0.7], 0.8);
        if ($dn !== '') {
            $pdf->drawText($R - $pdf->textWidth($dn, 10, true), $ny + 14, $dn, 10, true, $ink);
            $ny += 14;
            if (!empty($doctor['specialty'])) { $pdf->drawText($R - $pdf->textWidth((string) $doctor['specialty'], 9), $ny + 12, (string) $doctor['specialty'], 9, false, $grey); $ny += 12; }
            $lic = (string) ($doctor['prc_number'] ?? $this->settings['doc_prc_no'] ?? '');
            if ($on('show_license') && $lic !== '') { $t = 'Medical Licence No: ' . $lic; $pdf->drawText($R - $pdf->textWidth($t, 8), $ny + 11, $t, 8, false, $grey); }
        }
        return $this->finish($pdf, 'Prescription-' . $this->slug($patient));
    }


    /** The clinic's "form" certificate: the same layout as the printed page (tick-box grid, filled lines, signature block). */
    private function certificateForm(array $cert, array $patient, ?array $doctor, array $cfg): array
    {
        $pdf = new SimplePdf('Medical certificate ' . $cert['certificate_number']);
        $accent = $this->rgb($this->accent((string) $cfg['accent']));
        $ink = [0.118, 0.161, 0.231];
        $blue = [0.114, 0.227, 0.541];
        $grey = [0.39, 0.45, 0.53];
        $fmt = $cfg['date_format'] ?: 'd M Y';
        $L = $pdf->left(); $R = SimplePdf::W - $L; $W = $R - $L;
        $name = (string) ($this->clinic['name'] ?? 'Clinic');
        $prc = trim((string) ($cert['prc_number'] ?: ($doctor['prc_number'] ?? $this->settings['doc_prc_no'] ?? '')));
        $docLine = $cfg['doctor_line'] !== '' ? $cfg['doctor_line'] : trim(($cert['doctor_name'] ?? '') . ($prc ? '   Reg. No. ' . $prc : ''));
        $subtitle = $cfg['header_subtitle'] ?: (string) ($this->clinic['subtitle'] ?? '');
        $on = static fn(string $k): bool => !empty($cfg[$k]);

        if ($cfg['watermark'] !== '') { $pdf->rotatedText(120, 560, (string) $cfg['watermark'], 64, 24, [0.93, 0.94, 0.95]); }

        // ---- header: caduceus | name, doctor line, consultation | logo
        $top = $pdf->y();
        $cad = $on('show_caduceus') ? $this->fileJpeg(DocumentTemplateSettings::CADUCEUS, 300) : null;
        $logo = $on('show_logo') ? $this->logoJpeg((string) ($cfg['logo'] ?: ($this->clinic['logo'] ?? ''))) : null;
        $logoW = DocumentTemplateSettings::logoWidth((string) $cfg['logo_size']) * 0.75;
        $lx = $L; $rx = $R;
        if ($cad) { $pdf->jpeg($cad, $L, $top, 58, 58); $lx += 68; }
        if ($logo) { $pdf->jpeg($logo, $R - $logoW, $top, $logoW, 58); $rx -= $logoW + 10; }
        $mid = ($lx + $rx) / 2;
        $y = $top;
        $y = $this->smallCapsCentered($pdf, $name, $mid, $y, 24, $accent);
        if ($docLine !== '') {
            foreach ($pdf->wrap($docLine, 10.5, $rx - $lx) as $l) { $pdf->drawText($mid - $pdf->textWidth($l, 10.5) / 2, $y + 10.5, $l, 10.5, false, $ink); $y += 14; }
        }
        $consultIn = (string) $cfg['consultation_in'];
        if ($consultIn !== '') {
            $t = 'Consultation in :';
            $pdf->drawText($mid - $pdf->textWidth($t, 13, true) / 2, $y + 16, $t, 13, true, $ink);
            $pdf->hline($mid - $pdf->textWidth($t, 13, true) / 2, $mid + $pdf->textWidth($t, 13, true) / 2, $y + 18.5, $ink, 0.7);
            $y += 22;
        }
        $sub = $consultIn !== '' ? $consultIn : $subtitle;
        foreach ($sub !== '' ? $pdf->wrap($sub, 8.5, $rx - $lx) : [] as $l) { $pdf->drawText($mid - $pdf->textWidth($l, 8.5) / 2, $y + 9, $l, 8.5, false, $ink); $y += 11.5; }
        $y = max($y, $top + ($cad || $logo ? 60 : 0));

        // ---- contact row
        $left = []; $right = [];
        if ($on('show_address') && !empty($this->clinic['address'])) {
            foreach (preg_split('/\s*,\s*|\R/', (string) $this->clinic['address']) as $l) { if (trim($l) !== '') $left[] = trim($l); }
        }
        if ($on('show_phone') && !empty($this->settings['clinic_phone'])) $right[] = 'Phone: ' . $this->settings['clinic_phone'];
        if ($on('show_email') && !empty($this->settings['clinic_email'])) $right[] = 'Email: ' . $this->settings['clinic_email'];
        if ($on('show_website') && !empty($this->settings['clinic_website'])) $right[] = (string) $this->settings['clinic_website'];
        $rows = max(count($left), count($right));
        $y += 6;
        for ($i = 0; $i < $rows; $i++) {
            if (isset($left[$i])) $pdf->drawText($L, $y + 9, $left[$i], 9, false, $ink);
            if (isset($right[$i])) $pdf->drawText($R - $pdf->textWidth($right[$i], 9), $y + 9, $right[$i], 9, false, $ink);
            $y += 12;
        }

        // ---- title + number
        $y += 14;
        $title = ($cfg['header_title'] === 'OFFICIAL MEDICAL CERTIFICATE' || $cfg['header_title'] === '') ? 'MEDICAL CERTIFICATE' : (string) $cfg['header_title'];
        $pdf->drawText($L, $y + 15, $title, 15, true, $ink);
        $tw = $pdf->textWidth($title, 15, true);
        $pdf->hline($L, $L + $tw, $y + 18.5, $ink, 1);
        $pdf->drawText($L + $tw + 14, $y + 15, (string) $cert['certificate_number'], 13, true, [0.84, 0.2, 0.18]);
        $y += 30;

        // ---- filled lines
        $fill = function (string $label, string $value, float $x, float $w, float $size = 11.5) use ($pdf, $ink, $blue, &$y): float {
            $pdf->drawText($x, $y + $size, $label, $size, false, $ink);
            $vx = $x + $pdf->textWidth($label, $size) + 8;
            $lines = $pdf->wrap($value, $size + 2, $x + $w - $vx - 6, 'italic') ?: [''];
            $h = 0;
            foreach ($lines as $i => $l) {
                $pdf->drawText($vx + 4, $y + $size + $h, $l, $size + 2, 'italic', $blue);
                $pdf->hline($vx, $x + $w, $y + $size + $h + 3, $ink, 0.7);
                $h += ($size + 2) * 1.35;
            }
            return max($h, $size * 1.5);
        };
        $y += $fill('This is to certify that', trim(($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? '')), $L, $W);
        $y += 9;
        if ($on('show_diagnosis')) { $y += $fill('i) is suffering from:', (string) $cert['diagnosis'], $L, $W); $y += 9; }

        if ($on('show_categories')) {
            $ticked = array_map('trim', explode(',', (string) ($cert['problem_category'] ?? '')));
            $cats = DocumentTemplateSettings::categories($cfg);
            $colW = $W / 3;
            foreach ($cats as $i => $c) {
                $cx = $L + ($i % 3) * $colW; $cy = $y + intdiv($i, 3) * 19;
                $pdf->tickBox($cx, $cy, 11.5, in_array($c, $ticked, true), $blue);
                $pdf->drawText($cx + 17, $cy + 10, $c, 10.5, false, $ink);
            }
            $y += ceil(count($cats) / 3) * 19 + 8;
        }

        $date = fn($d) => ($d && strtotime((string) $d)) ? date($fmt, strtotime((string) $d)) : '';
        if ($on('show_dates')) { $y += $fill('ii) Gives history of illness from:', $date($cert['illness_from'] ?? ''), $L, min(250, $W)) + 6; }
        $h1 = $on('show_dates') ? $fill('iii) Should resume duties on:', $date($cert['resume_on'] ?? ''), $L, $W * 0.56, 10) : 0;
        $yKeep = $y;
        $h2 = 0;
        if ($on('show_review')) { $y = $yKeep; $h2 = $fill('iv) Review', $date($cert['review_on'] ?? ''), $L + $W * 0.6, $W * 0.4, 10); }
        $y = $yKeep + max($h1, $h2) + 8;

        $comments = trim(implode(' ', array_filter([
            $on('show_fitness') ? (string) ($cert['fitness_status'] ?? '') . '.' : '',
            $on('show_rest_period') ? (string) ($cert['fit_status_details'] ?? '') : '',
            (string) ($cert['recommendations'] ?? ''),
        ])));
        $y += $fill('Comments:', $comments, $L, $W, 10) + 6;

        // ---- signature block (right) and stamp (left)
        $y += 16;
        $bx = $R - 225;
        $stamp = $on('show_stamp') ? $this->imageFromStored((string) ($doctor['digital_stamp'] ?? ''), ['stamps']) : null;
        $sig = $on('show_signature') ? $this->imageFromStored((string) ($doctor['esignature'] ?? ''), ['signatures']) : null;
        if ($stamp) $pdf->jpeg($stamp, $L, $y, 120, 90);
        $sigTop = $y;
        if ($sig) { $pdf->jpeg($sig, $bx, $sigTop, 165, 52); }
        $ly = $sigTop + 62;
        $pdf->drawText($bx, $ly - 3, 'Signature:', 10, false, $ink);
        $pdf->hline($bx, $R, $ly, $ink, 0.7);
        $pdf->drawText($bx, $ly + 14, (string) $cert['doctor_name'], 10, true, $ink);
        $ly += 14;
        if ($on('show_license') && $prc !== '') { $pdf->drawText($bx, $ly + 12, 'Licence No: ' . $prc, 8.5, false, $grey); $ly += 12; }
        if ($on('show_consult_date')) {
            $ly += 22;
            $pdf->drawText($bx, $ly - 3, 'Date of Consult: ', 10, false, $ink);
            $pdf->drawText($bx + $pdf->textWidth('Date of Consult: ', 10), $ly - 3, $date($cert['issue_date'] ?? ''), 10, true, $ink);
            $pdf->hline($bx, $R, $ly, $ink, 0.7);
        }
        $y = max($ly, $y + ($stamp ? 90 : 0)) + 18;
        $pdf->moveTo($y);
        $foot = trim((string) $cfg['disclaimer'] . ' ' . (string) $cfg['footer_note']);
        if ($foot !== '') { $pdf->paragraph($foot, 8.5, false, $grey); }
        return $this->finish($pdf, 'Medical-certificate-' . preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $cert['certificate_number']));
    }

    /** Clinic name in small capitals, centred on $mid; returns the next y. */
    private function smallCapsCentered(SimplePdf $pdf, string $name, float $mid, float $top, float $size, array $rgb): float
    {
        $parts = [];
        foreach (preg_split('/(\s+)/', $name, -1, PREG_SPLIT_DELIM_CAPTURE) as $w) {
            if ($w === '' ) continue;
            $first = mb_substr($w, 0, 1);
            $rest = mb_substr($w, 1);
            $parts[] = [$first === mb_strtolower($first) && preg_match('/\p{L}/u', $first) ? mb_strtoupper($first) : $first, $size];
            if ($rest !== '') $parts[] = [mb_strtoupper($rest), $size * 0.8];
        }
        $total = 0;
        foreach ($parts as [$t, $sz]) { $total += $pdf->textWidth($t, $sz, false); }
        $x = $mid - $total / 2;
        foreach ($parts as [$t, $sz]) { $pdf->drawText($x, $top + $size, $t, $sz, false, $rgb); $x += $pdf->textWidth($t, $sz, false); }
        return $top + $size * 1.35;
    }

    private function fileJpeg(string $rel, int $max): ?string
    {
        $f = $this->root . '/' . ltrim($rel, '/');
        return is_file($f) ? SimplePdf::toJpeg((string) file_get_contents($f), $max) : null;
    }


    // ------------------------------------------------------------------ billing documents

    private function invoiceRow(string $idOrNumber): array
    {
        $st = $this->pdo->prepare('SELECT i.*, p.insurance_provider AS patient_insurer FROM invoices i LEFT JOIN patients p ON p.id = i.patient_id AND p.tenant_id = i.tenant_id WHERE (i.id = ? OR i.invoice_number = ?) AND i.tenant_id = ?');
        $st->execute([$idOrNumber, $idOrNumber, $this->tenantId]);
        $inv = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$inv) throw new \RuntimeException('That invoice was not found in this clinic.');
        return $inv;
    }

    private function invoiceItems(array $inv): array
    {
        $st = $this->pdo->prepare('SELECT * FROM invoice_items WHERE invoice_id = ? AND tenant_id = ?');
        $st->execute([$inv['id'], $this->tenantId]);
        $items = $st->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        if (!$items) {
            $services = json_decode((string) ($inv['services'] ?? '[]'), true) ?: ['Clinical Consultation & Medical Evaluation'];
            $each = count($services) ? (float) $inv['amount'] / count($services) : (float) $inv['amount'];
            foreach ($services as $svc) {
                $items[] = ['name' => is_array($svc) ? ($svc['name'] ?? 'Service') : $svc, 'quantity' => 1, 'unit_price' => $each, 'total_price' => $each, 'tax_amount' => 0];
            }
        }
        return $items;
    }

    private function signerFor(array $inv): ?array
    {
        if (!empty($inv['cashier'])) {
            $st = $this->pdo->prepare('SELECT * FROM doctors WHERE (name = ? OR email = ?) AND tenant_id = ? LIMIT 1');
            $st->execute([$inv['cashier'], $inv['cashier'], $this->tenantId]);
            if ($r = $st->fetch(\PDO::FETCH_ASSOC)) return $r;
        }
        $st = $this->pdo->prepare('SELECT * FROM doctors WHERE tenant_id = ? AND COALESCE(is_active, 1) = 1 ORDER BY esignature DESC, digital_stamp DESC LIMIT 1');
        $st->execute([$this->tenantId]);
        return $st->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    private function cur(): string
    {
        $c = (string) ($this->clinic['currency'] ?? '') ?: 'FJD';
        return ['FJD' => 'FJ$', 'USD' => 'US$', 'AUD' => 'A$', 'NZD' => 'NZ$', 'EUR' => 'EUR ', 'GBP' => 'GBP ', 'WST' => 'WS$', 'TOP' => 'T$', 'VUV' => 'VT', 'SBD' => 'SI$', 'PGK' => 'K'][$c] ?? ($c . ' ');
    }

    /** Right-aligned text ending at $xr. */
    private function right(SimplePdf $pdf, float $xr, float $baseline, string $s, float $size, bool|string $bold, array $rgb): void
    {
        $pdf->drawText($xr - $pdf->textWidth($s, $size, $bold), $baseline, $s, $size, $bold, $rgb);
    }

    /** The invoice, laid out like print_invoice.php. */
    public function invoice(string $idOrNumber): array
    {
        $inv = $this->invoiceRow($idOrNumber);
        $items = $this->invoiceItems($inv);
        $pat = null;
        if (!empty($inv['patient_id'])) {
            $ps = $this->pdo->prepare('SELECT * FROM patients WHERE id = ? AND tenant_id = ?');
            $ps->execute([$inv['patient_id'], $this->tenantId]);
            $pat = $ps->fetch(\PDO::FETCH_ASSOC) ?: null;
        }
        $doc = $this->signerFor($inv);
        $cur = $this->cur();
        $money = fn($v) => $cur . number_format((float) $v, 2);
        $ink = [0.118, 0.161, 0.231]; $grey = [0.39, 0.45, 0.53]; $panel = [0.973, 0.98, 0.988]; $edge = [0.886, 0.91, 0.941]; $blue = [0.114, 0.3, 0.7];

        $pdf = new SimplePdf('Invoice ' . $inv['invoice_number']);
        $pdf->footerText('');
        $L = $pdf->left(); $R = SimplePdf::W - $L; $W = $R - $L;
        $top = $pdf->y();

        // header: clinic left, invoice facts right
        $y = $top;
        $pdf->drawText($L, $y + 16, strtoupper((string) ($this->clinic['name'] ?? '')), 16, true, [0.06, 0.09, 0.16]); $y += 22;
        if (!empty($this->clinic['subtitle'])) { $pdf->drawText($L, $y + 10, (string) $this->clinic['subtitle'], 9.5, true, $blue); $y += 14; }
        foreach (array_filter([(string) ($this->clinic['address'] ?? ''), trim('Phone: ' . ($this->clinic['phone'] ?? '') . '   |   Email: ' . ($this->clinic['email'] ?? '')), !empty($this->clinic['license']) ? 'Medical License: ' . $this->clinic['license'] : '']) as $l) {
            foreach ($pdf->wrap($l, 8.5, $W * 0.55) as $w) { $pdf->drawText($L, $y + 9, $w, 8.5, false, $grey); $y += 11.5; }
        }
        $title = (string) ($this->settings['invoice_header_title'] ?? 'Invoice');
        $ty = $top;
        $this->right($pdf, $R, $ty + 15, strtoupper($title), 13, true, $blue); $ty += 24;
        $this->right($pdf, $R, $ty + 13, (string) $inv['invoice_number'], 13, true, [0.06, 0.09, 0.16]); $ty += 20;
        $when = strtotime((string) ($inv['service_date'] ?? $inv['created_at'] ?? '')) ?: time();
        $due = strtotime((string) ($inv['due_date'] ?? '')) ?: strtotime('+30 days', $when);
        foreach ([['Issue Date: ', date('M d, Y', $when)], ['Due Date: ', date('M d, Y', $due)], ['Status: ', (string) ($inv['status'] ?? 'Pending')]] as [$k, $v]) {
            $vw = $pdf->textWidth($v, 9, true);
            $pdf->drawText($R - $vw - $pdf->textWidth($k, 9), $ty + 9, $k, 9, false, $grey);
            $pdf->drawText($R - $vw, $ty + 9, $v, 9, true, $ink);
            $ty += 13;
        }
        $y = max($y, $ty) + 6;
        $pdf->hline($L, $R, $y, [0.06, 0.09, 0.16], 1.6);
        $y += 16;

        // bill to / reference
        $pdf->box($L, $y, $W, 74, $panel, $edge);
        $pdf->drawText($L + 12, $y + 15, 'BILLED PATIENT / CLIENT', 7.5, true, $grey);
        $pdf->drawText($L + 12, $y + 30, (string) ($inv['patient_name'] ?? 'Patient'), 11, true, $ink);
        $pdf->drawText($L + 12, $y + 43, 'MRN: ' . ($inv['patient_mrn'] ?? 'N/A'), 8.5, false, $grey);
        if ($pat) { $pdf->drawText($L + 12, $y + 55, 'DOB: ' . ($pat['dob'] ?? 'N/A') . ' (' . ($pat['gender'] ?? '') . ')', 8.5, false, $grey); if (!empty($pat['phone'])) $pdf->drawText($L + 12, $y + 67, 'Contact: ' . $pat['phone'], 8.5, false, $grey); }
        $rx = $L + $W / 2 + 10;
        $pdf->drawText($rx, $y + 15, 'BILLING REFERENCE', 7.5, true, $grey);
        $refs = [['Invoice Type: ', ($inv['invoice_type'] ?? 'Normal') . ' Invoice'], ['Transaction: ', (string) ($inv['transaction_type'] ?? 'Sale')], ['Attending Cashier: ', (string) ($inv['cashier'] ?? 'Clinical Finance')]];
        if (!empty($inv['ref_no'])) $refs[] = ['Encounter / Visit Ref: ', (string) $inv['ref_no']];
        foreach ($refs as $i => [$k, $v]) {
            $pdf->drawText($rx, $y + 30 + $i * 11.5, $k, 8.5, false, $grey);
            $pdf->drawText($rx + $pdf->textWidth($k, 8.5), $y + 30 + $i * 11.5, $v, 8.5, true, $ink);
        }
        $y += 90;

        // items
        $cQty = $R - 200; $cUnit = $R - 120; $cTot = $R - 10;
        $pdf->box($L, $y, $W, 20, [0.06, 0.09, 0.16]);
        $white = [1, 1, 1];
        $pdf->drawText($L + 10, $y + 13.5, 'ITEM / SERVICE DESCRIPTION', 7.5, true, $white);
        $this->right($pdf, $cQty, $y + 13.5, 'QTY', 7.5, true, $white);
        $this->right($pdf, $cUnit, $y + 13.5, 'UNIT PRICE', 7.5, true, $white);
        $this->right($pdf, $cTot, $y + 13.5, 'TOTAL AMOUNT', 7.5, true, $white);
        $y += 20;
        $subtotal = 0.0;
        foreach ($items as $it) {
            $lines = $pdf->wrap((string) ($it['name'] ?? ''), 9.5, $cQty - $L - 70, true);
            $h = max(22, 10 + 12 * count($lines));
            $pdf->moveTo($y); $pdf->ensure($h + 4); $y = $pdf->y();
            foreach ($lines as $k => $l) { $pdf->drawText($L + 10, $y + 14 + $k * 12, $l, 9.5, true, $ink); }
            $this->right($pdf, $cQty, $y + 14, rtrim(rtrim(number_format((float) ($it['quantity'] ?? 1), 2), '0'), '.'), 9.5, false, $ink);
            $this->right($pdf, $cUnit, $y + 14, $money($it['unit_price'] ?? 0), 9.5, false, $ink);
            $this->right($pdf, $cTot, $y + 14, $money($it['total_price'] ?? 0), 9.5, true, $ink);
            $subtotal += (float) ($it['total_price'] ?? 0);
            $pdf->hline($L, $R, $y + $h, $edge, 0.7);
            $y += $h;
        }
        $y += 14;

        // terms (left) + totals (right)
        $tax = (float) ($inv['total_tax'] ?? 0); $grand = (float) ($inv['amount'] ?? $subtotal);
        $ins = (float) ($inv['insurance_covered'] ?? 0); $owed = (float) ($inv['patient_owed'] ?? max(0, $grand - $ins));
        $rows = [['Gross Subtotal:', $money($subtotal), false]];
        if ($tax > 0) $rows[] = ['Tax / VAT Component:', $money($tax), false];
        $rows[] = ['Invoice Total:', $money($grand), true];
        if ($ins > 0) $rows[] = ['Insurance Coverage:', '-' . $money($ins), false];
        $rows[] = ['Patient Balance Due:', $money($owed), true];
        $bh = 16 + count($rows) * 17;
        $pdf->moveTo($y); $pdf->ensure($bh + 10); $y = $pdf->y();
        $bx = $R - 230;
        $pdf->box($bx, $y, 230, $bh, $panel, $edge);
        foreach ($rows as $i => [$k, $v, $b]) {
            $ry = $y + 18 + $i * 17;
            $pdf->drawText($bx + 12, $ry, $k, 9, $b, $b ? $ink : $grey);
            $this->right($pdf, $bx + 218, $ry, $v, $b ? 10.5 : 9, true, $b ? $blue : $ink);
        }
        $ly = $y;
        $pdf->drawText($L, $ly + 10, 'PAYMENT TERMS', 7.5, true, $ink); $ly += 13;
        foreach ($pdf->wrap((string) ($this->settings['invoice_payment_terms'] ?? 'Payment due upon receipt or within 30 days.'), 8.5, $bx - $L - 20) as $l) { $pdf->drawText($L, $ly + 9, $l, 8.5, false, $grey); $ly += 11; }
        $ly += 8;
        $pdf->drawText($L, $ly + 10, 'REMARKS & NOTES', 7.5, true, $ink); $ly += 13;
        foreach ($pdf->wrap((string) ($this->settings['invoice_footer_note'] ?? ''), 8.5, $bx - $L - 20, 'italic') as $l) { $pdf->drawText($L, $ly + 9, $l, 8.5, 'italic', $grey); $ly += 11; }
        $y = max($y + $bh, $ly) + 22;

        // signature
        $pdf->moveTo($y); $pdf->ensure(110); $y = $pdf->y();
        $pdf->hline($L, $R, $y, $edge, 0.8); $y += 10;
        $stamp = $this->imageFromStored((string) ($doc['digital_stamp'] ?? ''), ['stamps']);
        $sig = $this->imageFromStored((string) ($doc['esignature'] ?? ''), ['signatures']);
        if ($stamp) $pdf->jpeg($stamp, $L, $y, 90, 60);
        $sy = $y + ($stamp ? 66 : 0);
        $pdf->drawText($L, $sy + 9, 'ISSUED BY PRACTICE', 7, true, $grey);
        $pdf->drawText($L, $sy + 21, (string) ($this->clinic['name'] ?? ''), 9, true, $ink);
        if ($sig) $pdf->jpeg($sig, $R - 150, $y, 150, 40);
        $ny = $y + 48;
        $pdf->hline($R - 200, $R, $ny, [0.6, 0.65, 0.7], 0.8);
        $dn = (string) ($doc['name'] ?? 'Authorized Finance Officer');
        $this->right($pdf, $R, $ny + 12, $dn, 9.5, true, $ink);
        $sp = (string) ($doc['specialty'] ?? 'Authorized Signatory');
        $this->right($pdf, $R, $ny + 23, $sp, 8, false, $grey);
        if (!empty($doc['prc_number'])) $this->right($pdf, $R, $ny + 33, 'License: ' . $doc['prc_number'], 8, false, $grey);
        return $this->finish($pdf, 'Invoice-' . preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $inv['invoice_number']));
    }

    /** The payment receipt, laid out like print_receipt.php (one A4 page, patient copy). */
    public function receipt(string $idOrNumber): array
    {
        $inv = $this->invoiceRow($idOrNumber);
        $items = $this->invoiceItems($inv);
        $cfg = (new ReceiptSettings($this->pdo, $this->tenantId))->load();
        $acc = $this->rgb(preg_match('/^#[0-9A-Fa-f]{6}$/', (string) $cfg['accent']) ? (string) $cfg['accent'] : '#0E7C63');
        $cur = ($cfg['currency'] ?? '') !== '' ? (string) $cfg['currency'] : $this->cur();
        $money = fn($v) => $cur . number_format((float) $v, 2);
        $fmt = (string) ($cfg['date_format'] ?: 'd M Y');
        $ink = [0.106, 0.141, 0.188]; $grey = [0.357, 0.408, 0.47]; $edge = [0.84, 0.87, 0.9];

        $insurance = max(0.0, (float) ($inv['insurance_covered'] ?? 0));
        $share = $insurance > 0 ? max(0.0, (float) $inv['amount'] - $insurance) : (float) $inv['amount'];
        $payments = json_decode((string) ($inv['payment_methods'] ?? '[]'), true);
        if (!is_array($payments) || !$payments) $payments = [['type' => $inv['payment_type'] ?? 'Cash', 'amount' => $share]];
        $payments = array_map(fn($p) => ['type' => (string) ($p['type'] ?? $p['method'] ?? 'Cash'), 'amount' => (float) ($p['amount'] ?? 0)], $payments);
        $paid = array_sum(array_column($payments, 'amount')) ?: $share;
        $tax = array_sum(array_map(fn($i) => (float) ($i['tax_amount'] ?? 0), $items)) ?: (float) ($inv['total_tax'] ?? 0);
        $balance = ($inv['status'] ?? '') === 'Paid' ? 0.0 : max(0.0, (float) ($inv['patient_owed'] ?? 0));
        $doc = $this->signerFor($inv);
        $no = (string) $cfg['number_prefix'] . $inv['invoice_number'];
        $paidAt = strtotime((string) ($inv['created_at'] ?? '')) ?: time();

        $pdf = new SimplePdf('Receipt ' . $no);
        $pdf->footerText('');
        $L = $pdf->left(); $R = SimplePdf::W - $L; $W = $R - $L;
        $top = $pdf->y();
        $tx = $L;
        $logo = !empty($cfg['show_logo']) ? $this->logoJpeg((string) ($cfg['logo'] ?: ($this->clinic['logo'] ?? ''))) : null;
        if ($logo) { $pdf->jpeg($logo, $L, $top, 70, 46); $tx += 80; }
        $y = $top;
        $pdf->drawText($tx, $y + 16, (string) ($this->clinic['name'] ?? ''), 16, true, $ink); $y += 21;
        if (!empty($this->clinic['subtitle'])) { $pdf->drawText($tx, $y + 10, (string) $this->clinic['subtitle'], 9.5, false, $grey); $y += 13; }
        $contact = [];
        if (!empty($cfg['show_address']) && !empty($this->clinic['address'])) $contact[] = (string) $this->clinic['address'];
        $l2 = [];
        if (!empty($cfg['show_phone']) && !empty($this->clinic['phone'])) $l2[] = (string) $this->clinic['phone'];
        if (!empty($cfg['show_email']) && !empty($this->clinic['email'])) $l2[] = (string) $this->clinic['email'];
        if ($l2) $contact[] = implode('  -  ', $l2);
        $ids = [];
        if (!empty($cfg['show_tin']) && !empty($this->clinic['tin'])) $ids[] = 'TIN ' . $this->clinic['tin'];
        if (!empty($cfg['show_license']) && !empty($this->clinic['license'])) $ids[] = 'Licence ' . $this->clinic['license'];
        if ($ids) $contact[] = implode('  -  ', $ids);
        foreach ($contact as $l) { $pdf->drawText($tx, $y + 9, $l, 8.5, false, $grey); $y += 11.5; }
        $ty = $top;
        $this->right($pdf, $R, $ty + 12, (string) $cfg['title'], 13, true, $acc); $ty += 18;
        $this->right($pdf, $R, $ty + 12, $no, 12, true, $ink); $ty += 16;
        $this->right($pdf, $R, $ty + 9, 'Paid ' . date($fmt, $paidAt), 9, false, $grey); $ty += 12;
        $this->right($pdf, $R, $ty + 9, 'Invoice ' . $inv['invoice_number'], 9, false, $grey); $ty += 12;
        $y = max($y, $ty, $top + ($logo ? 48 : 0)) + 8;
        $pdf->hline($L, $R, $y, $acc, 2);
        $y += 16;

        // amount paid panel
        $pdf->box($L, $y, $W, 52, [0.94, 0.975, 0.96], $edge);
        foreach ($pdf->wrap((string) $cfg['thank_you'], 9.5, $W * 0.55) as $k => $l) { $pdf->drawText($L + 14, $y + 20 + $k * 12, $l, 9.5, false, $ink); }
        $this->right($pdf, $R - 14, $y + 18, 'Amount paid', 8.5, true, $grey);
        $this->right($pdf, $R - 14, $y + 42, $money($paid), 19, true, $acc);
        $y += 68;

        // parties
        $pdf->drawText($L, $y + 8, 'Received from', 8, true, $grey);
        $pdf->drawText($L, $y + 22, (string) ($inv['patient_name'] ?? ''), 10.5, true, $ink);
        $py = $y + 22;
        if (!empty($cfg['show_mrn']) && !empty($inv['patient_mrn'])) { $py += 12; $pdf->drawText($L, $py, 'MRN ' . $inv['patient_mrn'], 9, false, $grey); }
        if (!empty($cfg['show_service_date']) && !empty($inv['service_date'])) { $py += 12; $pdf->drawText($L, $py, 'Service date ' . date($fmt, strtotime((string) $inv['service_date']) ?: $paidAt), 9, false, $grey); }
        if (!empty($cfg['show_encounter']) && !empty($inv['ref_no'])) { $py += 12; $pdf->drawText($L, $py, 'Encounter ' . $inv['ref_no'], 9, false, $grey); }
        $ry = $y;
        if (!empty($cfg['show_payments']) || !empty($cfg['show_cashier'])) {
            $this->right($pdf, $R, $ry + 8, 'Payment', 8, true, $grey); $ry += 22;
            if (!empty($cfg['show_payments'])) { foreach ($payments as $pm) { $this->right($pdf, $R, $ry, $pm['type'] . '  ' . $money($pm['amount']), 10, true, $ink); $ry += 13; } }
            if (!empty($cfg['show_cashier']) && !empty($inv['cashier'])) { $this->right($pdf, $R, $ry, 'Received by ' . $inv['cashier'], 9, false, $grey); $ry += 12; }
        }
        $y = max($py, $ry) + 16;

        // items
        $cQty = $R - 190; $cUnit = $R - 100;
        $hdr = ['Item', 'Qty', 'Unit price', 'Amount'];
        $pdf->drawText($L, $y + 9, 'Item', 8.5, true, $grey);
        if (!empty($cfg['show_qty'])) $this->right($pdf, $cQty, $y + 9, 'Qty', 8.5, true, $grey);
        if (!empty($cfg['show_unit_price'])) $this->right($pdf, $cUnit, $y + 9, 'Unit price', 8.5, true, $grey);
        $this->right($pdf, $R, $y + 9, 'Amount', 8.5, true, $grey);
        $y += 15; $pdf->hline($L, $R, $y, $edge, 0.8);
        foreach ($items as $it) {
            $lines = $pdf->wrap((string) ($it['name'] ?? ''), 10, $cQty - $L - 60);
            $h = max(22, 9 + 12 * count($lines));
            $pdf->moveTo($y); $pdf->ensure($h + 4); $y = $pdf->y();
            foreach ($lines as $k => $l) { $pdf->drawText($L, $y + 15 + $k * 12, $l, 10, false, $ink); }
            if (!empty($cfg['show_qty'])) $this->right($pdf, $cQty, $y + 15, rtrim(rtrim(number_format((float) ($it['quantity'] ?? 1), 2), '0'), '.'), 10, false, $ink);
            if (!empty($cfg['show_unit_price'])) $this->right($pdf, $cUnit, $y + 15, $money($it['unit_price'] ?? 0), 10, false, $ink);
            $this->right($pdf, $R, $y + 15, $money($it['total_price'] ?? 0), 10, false, $ink);
            $pdf->hline($L, $R, $y + $h, [0.93, 0.945, 0.96], 0.7);
            $y += $h;
        }
        $y += 12;

        // totals
        $rows = [];
        if (!empty($cfg['show_tax']) && $tax > 0) { $rows[] = ['Subtotal before VAT', $money((float) $inv['amount'] - $tax), false]; $rows[] = ['VAT included', $money($tax), false]; }
        $rows[] = ['Total', $money($inv['amount']), true];
        if (!empty($cfg['show_insurance']) && $insurance > 0) {
            $rows[] = [trim((string) ($inv['patient_insurer'] ?? '')) !== '' ? 'Less ' . $inv['patient_insurer'] : 'Less insurance', '-' . $money($insurance), false];
            $rows[] = ["Patient's share", $money($share), false];
        }
        $rows[] = ['Paid' . ($insurance > 0 ? ' by patient' : ''), $money($paid), false];
        if (!empty($cfg['show_balance'])) $rows[] = ['Balance remaining', $money($balance), false];
        $pdf->moveTo($y); $pdf->ensure(count($rows) * 16 + 10); $y = $pdf->y();
        $tx0 = $R - 240;
        foreach ($rows as $i => [$k, $v, $grand]) {
            $ry = $y + 12 + $i * 16;
            if ($grand) $pdf->hline($tx0, $R, $ry - 11, $ink, 1.4);
            $pdf->drawText($tx0, $ry + ($grand ? 2 : 0), $k, $grand ? 11 : 9.5, $grand, $grand ? $ink : $grey);
            $this->right($pdf, $R, $ry + ($grand ? 2 : 0), $v, $grand ? 11 : 9.5, $grand, $ink);
        }
        $y += count($rows) * 16 + 20;

        // sign-off
        $pdf->moveTo($y); $pdf->ensure(110); $y = $pdf->y();
        $stamp = !empty($cfg['show_stamp']) ? $this->imageFromStored((string) ($doc['digital_stamp'] ?? ''), ['stamps']) : null;
        $sig = !empty($cfg['show_signature']) ? $this->imageFromStored((string) ($doc['esignature'] ?? ''), ['signatures']) : null;
        if ($stamp) $pdf->jpeg($stamp, $L, $y, 100, 70);
        if (!empty($cfg['show_signature'])) {
            if ($sig) $pdf->jpeg($sig, $R - 150, $y, 150, 44);
            $pdf->hline($R - 190, $R, $y + 52, [0.54, 0.59, 0.65], 0.8);
            $this->right($pdf, $R, $y + 65, (string) ($doc['name'] ?? 'Authorised signature'), 10, true, $ink);
            if (!empty($doc['specialty'])) $this->right($pdf, $R, $y + 76, (string) $doc['specialty'], 8.5, false, $grey);
        }
        $y += 92;
        if ($cfg['footer_note'] !== '') {
            $pdf->moveTo($y); $pdf->hline($L, $R, $y, $edge, 0.7); $pdf->moveTo($y + 6);
            $pdf->paragraph((string) $cfg['footer_note'], 8.5, false, $grey);
        }
        return $this->finish($pdf, 'Receipt-' . preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $inv['invoice_number']));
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

    private function logoJpeg(?string $path = null): ?string
    {
        $logo = ltrim($path ?? (string) ($this->clinic['logo'] ?? ''), '/');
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
