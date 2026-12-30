<?php

namespace ClinicFlow\Services;

use PDO;
use ClinicFlow\Utils\Uuid;
use ClinicFlow\Utils\Encryption;
use ClinicFlow\Shared\TenantContext;

class EncounterService {
    private PDO $db;
    private AuditService $audit;

    public function __construct(PDO $db, ?AuditService $audit = null) {
        $this->db = $db;
        $this->audit = $audit ?? new AuditService($db);
    }

    public function getEncountersByPatient(string $patientId, ?string $tenantId = null): array {
        $tenantId = $tenantId ?? TenantContext::getTenantId();
        $stmt = $this->db->prepare("SELECT * FROM past_visits WHERE patient_id = :pid AND tenant_id = :tid ORDER BY created_at DESC");
        $stmt->execute(['pid' => $patientId, 'tid' => $tenantId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$row) {
            if (!empty($row['soap_notes'])) {
                $decryptedSoap = Encryption::decrypt($row['soap_notes']);
                $jsonSoap = json_decode($decryptedSoap, true);
                $row['soap_notes_parsed'] = $jsonSoap ?: $decryptedSoap;
            }
            if (!empty($row['vitals'])) {
                $decryptedVitals = Encryption::decrypt($row['vitals']);
                $row['vitals_parsed'] = json_decode($decryptedVitals, true) ?: $decryptedVitals;
            }
        }

        return $rows;
    }

    public function saveEncounter(
        string $patientId,
        array $vitalsData,
        array $soapData,
        array $prescriptions = [],
        bool $finalize = false,
        ?string $visitId = null,
        ?string $tenantId = null
    ): array {
        $tenantId = $tenantId ?? TenantContext::getTenantId();
        // A signed visit is part of the legal record: refuse before anything is written.
        $this->assertVisitOpen($patientId, $visitId, $tenantId);
        $visitId = $visitId ?: Uuid::uuidv7();
        $doctorName = $_SESSION['user_name'] ?? $_SESSION['user']['name'] ?? 'Attending Physician';

        // 1. Update / Insert Vitals
        $vStmt = $this->db->prepare("DELETE FROM vitals WHERE patient_id = ? AND tenant_id = ?");
        $vStmt->execute([$patientId, $tenantId]);

        $vInsert = $this->db->prepare(
            "INSERT INTO vitals (id, tenant_id, patient_id, blood_pressure, heart_rate, heart_rhythm, temperature, oxygen_sat, respiratory_rate, sugar, weight, height, bmi) " .
            "VALUES (:id, :tid, :pid, :bp, :hr, :hr_rhythm, :temp, :spo2, :rr, :sugar, :wt, :ht, :bmi)"
        );
        // A vital sign that was not measured is stored as NULL. This used to fall
        // back to "normal" values (120/80, HR 72, SpO2 99 ...), writing invented
        // measurements into the patient's chart.
        $num = static fn($v, callable $cast) => ($v === null || $v === '') ? null : $cast($v);
        $text = static fn($v) => ($v === null || trim((string) $v) === '') ? null : trim((string) $v);
        $weight = $num(str_replace(',', '.', (string) ($vitalsData['weight'] ?? '')), 'floatval');
        $height = $num(str_replace(',', '.', (string) ($vitalsData['height'] ?? '')), 'floatval');
        // BMI only from a real height and weight, in the units this clinic charts in.
        $bmi = VitalsUnits::bmi($weight, $height, VitalsUnits::current());
        $vInsert->execute([
            'id' => Uuid::uuidv7(),
            'tid' => $tenantId,
            'pid' => $patientId,
            'bp' => $text($vitalsData['blood_pressure'] ?? null),
            'hr' => $num($vitalsData['heart_rate'] ?? null, 'intval'),
            'hr_rhythm' => $text($vitalsData['heart_rhythm'] ?? null),
            'temp' => $num(str_replace(',', '.', (string) ($vitalsData['temperature'] ?? '')), 'floatval'),
            'spo2' => $num($vitalsData['oxygen_sat'] ?? null, 'intval'),
            'rr' => $num($vitalsData['respiratory_rate'] ?? null, 'intval'),
            'sugar' => $text($vitalsData['sugar'] ?? null),
            'wt' => $weight,
            'ht' => $height,
            'bmi' => $bmi,
        ]);

        // 2. Encrypt and save SOAP Notes
        $sStmt = $this->db->prepare("DELETE FROM soap_notes WHERE patient_id = ? AND tenant_id = ?");
        $sStmt->execute([$patientId, $tenantId]);

        $rawSoapJson = json_encode($soapData);
        $encryptedSoap = Encryption::encrypt($rawSoapJson);

        $icdCode = !empty($soapData['icd_code']) ? $soapData['icd_code'] : ('ENC-' . date('Ymd') . '-' . sprintf('%04d', rand(1, 9999)));

        $sInsert = $this->db->prepare(
            "INSERT INTO soap_notes (id, tenant_id, patient_id, subjective, objective, assessment_codes, plan) " .
            "VALUES (:id, :tid, :pid, :sub, :obj, :codes, :plan)"
        );
        $sInsert->execute([
            'id' => Uuid::uuidv7(),
            'tid' => $tenantId,
            'pid' => $patientId,
            'sub' => Encryption::encrypt($soapData['subjective'] ?? ''),
            'obj' => Encryption::encrypt($soapData['objective'] ?? ''),
            'codes' => json_encode([['code' => $icdCode, 'label' => $icdCode]]),
            'plan' => Encryption::encrypt($soapData['plan'] ?? '')
        ]);

        $pastVisitId = null;

        if ($finalize) {
            $pastVisitId = Uuid::uuidv7();
            $title = "Clinical Encounter ({$icdCode})";
            $planText = $soapData['plan'] ?? '';
            $summary = !empty($planText) ? (substr($planText, 0, 120) . (strlen($planText) > 120 ? '...' : '')) : "Clinical encounter completed.";

            // Sign-off: who finalised the visit and when. Older databases that have
            // not had the sign-off columns added yet still finalise, unsigned.
            $signed = $this->signoffColumnsExist();
            $pvInsert = $this->db->prepare(
                "INSERT INTO past_visits (id, tenant_id, patient_id, visit_id, visit_date, title, summary, doctor_name, vitals, soap_notes, prescriptions"
                . ($signed ? ", signed_by_id, signed_by_name, signed_at" : "") . ") " .
                "VALUES (:id, :tid, :pid, :vid, :vdate, :title, :summary, :doc, :vitals, :soaps, :rxs"
                . ($signed ? ", :sid, :sname, :sat" : "") . ")"
            );
            $params = [
                'id' => $pastVisitId,
                'tid' => $tenantId,
                'pid' => $patientId,
                'vid' => $visitId,
                'vdate' => date('M d, Y'),
                'title' => $title,
                'summary' => $summary,
                'doc' => $doctorName,
                'vitals' => Encryption::encrypt(json_encode(VitalsUnits::snapshot($vitalsData))),
                'soaps' => $encryptedSoap,
                'rxs' => json_encode($prescriptions)
            ];
            if ($signed) {
                $params['sid'] = $_SESSION['user_id'] ?? null;
                $params['sname'] = $doctorName;
                $params['sat'] = date('Y-m-d H:i:s');
            }
            $pvInsert->execute($params);

            // Remove patient from queue
            $qStmt = $this->db->prepare("DELETE FROM queue WHERE patient_id = ? AND tenant_id = ?");
            $qStmt->execute([$patientId, $tenantId]);

            // Update appointment status to Completed if appointment_id is provided or matched
            $appointmentId = $_REQUEST['appointment_id'] ?? null;
            if ($appointmentId) {
                $apptStmt = $this->db->prepare("UPDATE appointments SET status = 'Completed', updated_at = CURRENT_TIMESTAMP WHERE id = ? AND tenant_id = ?");
                $apptStmt->execute([$appointmentId, $tenantId]);
            } else {
                // Otherwise update any active or in-progress appointment for this patient today/recent
                $apptStmt = $this->db->prepare("UPDATE appointments SET status = 'Completed', updated_at = CURRENT_TIMESTAMP WHERE patient_id = ? AND tenant_id = ? AND (status != 'Completed' OR status IS NULL)");
                $apptStmt->execute([$patientId, $tenantId]);
            }
        }

        $this->audit->log($finalize ? 'FINALIZE_ENCOUNTER' : 'SAVE_ENCOUNTER', "Patient $patientId encounter saved", null, null, null, $tenantId);

        return [
            'visit_id' => $visitId,
            'past_visit_id' => $pastVisitId,
            'finalized' => $finalize,
            'vitals' => $vitalsData,
            'soap' => $soapData
        ];
    }

    // ---- sign-off, locking and addenda -----------------------------------

    private function signoffColumnsExist(): bool {
        static $known = [];
        $key = spl_object_id($this->db);
        if (!isset($known[$key])) {
            try {
                $this->db->query("SELECT signed_by_id, signed_by_name, signed_at FROM past_visits WHERE tenant_id = '' LIMIT 1");
                $known[$key] = true;
            } catch (\Throwable $e) {
                return false;
            }
        }
        return $known[$key];
    }

    /** Has this visit been finalised (and so signed)? */
    public function isVisitSigned(string $patientId, ?string $visitId, ?string $tenantId = null): bool {
        if ($visitId === null || $visitId === '') {
            return false;
        }
        $tenantId = $tenantId ?? TenantContext::getTenantId();
        $st = $this->db->prepare("SELECT 1 FROM past_visits WHERE tenant_id = :tid AND patient_id = :pid AND visit_id = :vid LIMIT 1");
        $st->execute(['tid' => $tenantId, 'pid' => $patientId, 'vid' => $visitId]);
        return (bool) $st->fetchColumn();
    }

    /** @throws VisitLockedException when the visit has already been signed */
    public function assertVisitOpen(string $patientId, ?string $visitId, ?string $tenantId = null): void {
        if ($this->isVisitSigned($patientId, $visitId, $tenantId)) {
            $this->audit->log('SIGNED_VISIT_EDIT_REFUSED', "Refused a change to signed visit $visitId", null, null, null, $tenantId, $patientId);
            throw new VisitLockedException();
        }
    }

    /**
     * Add a dated, attributed note to a signed visit. The original record is
     * never touched, and addenda are never edited or removed.
     *
     * @return string the new addendum id
     */
    public function addAddendum(string $patientId, string $pastVisitId, string $text, ?string $tenantId = null): string {
        $tenantId = $tenantId ?? TenantContext::getTenantId();
        $text = trim($text);
        if ($text === '') {
            throw new \InvalidArgumentException('Write the addendum before saving it.');
        }
        if (mb_strlen($text) > 5000) {
            throw new \InvalidArgumentException('An addendum can be up to 5,000 characters.');
        }
        $st = $this->db->prepare("SELECT id FROM past_visits WHERE id = :id AND patient_id = :pid AND tenant_id = :tid");
        $st->execute(['id' => $pastVisitId, 'pid' => $patientId, 'tid' => $tenantId]);
        if (!$st->fetchColumn()) {
            throw new \InvalidArgumentException('That visit is not in this clinic. Only a finalised visit can have an addendum.');
        }
        $id = Uuid::uuidv7();
        $ins = $this->db->prepare(
            "INSERT INTO visit_addenda (id, tenant_id, patient_id, past_visit_id, body, author_id, author_name, created_at) " .
            "VALUES (:id, :tid, :pid, :pv, :body, :aid, :aname, :at)"
        );
        $ins->execute([
            'id' => $id, 'tid' => $tenantId, 'pid' => $patientId, 'pv' => $pastVisitId,
            'body' => Encryption::encrypt($text),
            'aid' => $_SESSION['user_id'] ?? null,
            'aname' => $_SESSION['user_name'] ?? $_SESSION['user']['name'] ?? 'Attending Physician',
            'at' => date('Y-m-d H:i:s'),
        ]);
        $this->audit->log('ADD_VISIT_ADDENDUM', "Addendum added to visit $pastVisitId", null, null, null, $tenantId, $patientId);
        return $id;
    }

    /** @return array<int, array{id:string, body:string, author_id:?string, author_name:string, created_at:string}> oldest first */
    public function getAddenda(string $pastVisitId, ?string $tenantId = null): array {
        $tenantId = $tenantId ?? TenantContext::getTenantId();
        try {
            $st = $this->db->prepare("SELECT * FROM visit_addenda WHERE past_visit_id = :pv AND tenant_id = :tid ORDER BY created_at ASC, id ASC");
            $st->execute(['pv' => $pastVisitId, 'tid' => $tenantId]);
        } catch (\Throwable $e) {
            return []; // addenda table not created yet
        }
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as &$r) {
            $r['body'] = Encryption::decrypt((string) $r['body']);
        }
        return $rows;
    }

    /**
     * Encounters still open (in the queue) after more than $hours hours: visits
     * nobody has finalised and signed.
     *
     * @return array<int, array>
     */
    public function unsignedVisits(?string $tenantId = null, ?int $now = null, int $hours = 24): array {
        $tenantId = $tenantId ?? TenantContext::getTenantId();
        $cutoff = date('Y-m-d H:i:s', ($now ?? time()) - $hours * 3600);
        $st = $this->db->prepare("SELECT * FROM queue WHERE tenant_id = :tid AND created_at < :cutoff ORDER BY created_at ASC");
        $st->execute(['tid' => $tenantId, 'cutoff' => $cutoff]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function saveEncounterData(string $patientId, array $vitalsData, array $soapData, ?string $visitId = null, ?string $tenantId = null): array {
        return $this->saveEncounter($patientId, $vitalsData, $soapData, [], false, $visitId, $tenantId);
    }

    public function finalizeEncounter(string $patientId, ?string $visitId = null, array $finalizeOptions = [], ?string $tenantId = null): array {
        // Fetch current prescriptions specifically for this visit
        $tenantId = $tenantId ?? TenantContext::getTenantId();
        if ($visitId) {
            $rxStmt = $this->db->prepare("SELECT medication_name, dosage, frequency, duration, instructions FROM prescriptions WHERE patient_id = ? AND visit_id = ? AND tenant_id = ?");
            $rxStmt->execute([$patientId, $visitId, $tenantId]);
        } else {
            $rxStmt = $this->db->prepare("SELECT medication_name, dosage, frequency, duration, instructions FROM prescriptions WHERE patient_id = ? AND (visit_id IS NULL OR visit_id = '') AND tenant_id = ?");
            $rxStmt->execute([$patientId, $tenantId]);
        }
        $prescriptions = $rxStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        // Fetch vitals
        $vStmt = $this->db->prepare("SELECT * FROM vitals WHERE patient_id = ? AND tenant_id = ? LIMIT 1");
        $vStmt->execute([$patientId, $tenantId]);
        $vitalsRow = $vStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        // Fetch soap
        $sStmt = $this->db->prepare("SELECT * FROM soap_notes WHERE patient_id = ? AND tenant_id = ? LIMIT 1");
        $sStmt->execute([$patientId, $tenantId]);
        $soapRow = $sStmt->fetch(PDO::FETCH_ASSOC) ?: [];

        // Only what was actually measured goes into the visit record: a missing
        // reading stays empty instead of being filled with a "normal" value.
        $vitalsData = [
            'blood_pressure' => $vitalsRow['blood_pressure'] ?? null,
            'heart_rate' => $vitalsRow['heart_rate'] ?? null,
            'heart_rhythm' => $vitalsRow['heart_rhythm'] ?? null,
            'temperature' => $vitalsRow['temperature'] ?? null,
            'weight' => $vitalsRow['weight'] ?? null,
            'height' => $vitalsRow['height'] ?? null,
            'respiratory_rate' => $vitalsRow['respiratory_rate'] ?? null,
            'oxygen_sat' => $vitalsRow['oxygen_sat'] ?? null,
            'sugar' => $vitalsRow['sugar'] ?? null
        ];

        $subjective = !empty($soapRow['subjective']) ? Encryption::decrypt($soapRow['subjective']) : '';
        $objective = !empty($soapRow['objective']) ? Encryption::decrypt($soapRow['objective']) : '';
        $plan = !empty($soapRow['plan']) ? Encryption::decrypt($soapRow['plan']) : '';
        $codes = json_decode($soapRow['assessment_codes'] ?? '[]', true) ?: [];
        $icdCode = !empty($codes[0]['code']) ? $codes[0]['code'] : ('ENC-' . date('Ymd') . '-' . sprintf('%04d', rand(1, 9999)));

        $soapData = [
            'subjective' => $subjective,
            'objective' => $objective,
            'icd_code' => $icdCode,
            'plan' => $plan
        ];

        $res = $this->saveEncounter($patientId, $vitalsData, $soapData, $prescriptions, true, $visitId, $tenantId);

        if (!empty($finalizeOptions['create_invoice'])) {
            $billingService = new BillingService($this->db);
            $pStmt = $this->db->prepare("SELECT * FROM patients WHERE id = ? AND tenant_id = ?");
            $pStmt->execute([$patientId, $tenantId]);
            $patient = $pStmt->fetch(PDO::FETCH_ASSOC);

            if ($patient) {
                $billingService->createInvoice([
                    'patient_id' => $patientId,
                    'patient_name' => $patient['first_name'] . ' ' . $patient['last_name'],
                    'patient_mrn' => $patient['mrn'],
                    'service_date' => date('Y-m-d'),
                    'due_date' => date('Y-m-d', strtotime('+30 days')),
                    'amount' => $finalizeOptions['amount'] ?? 150.00,
                    'insurance_covered' => $finalizeOptions['insurance_covered'] ?? 0.00,
                    'services' => [$finalizeOptions['service_description'] ?? 'Clinical Consultation & Examination']
                ]);
            }
        }

        return $res;
    }
}
