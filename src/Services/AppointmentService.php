<?php

namespace ClinicFlow\Services;

use PDO;
use ClinicFlow\Utils\Uuid;
use ClinicFlow\Shared\TenantContext;

class AppointmentService {
    private PDO $db;
    private AuditService $audit;

    public function __construct(PDO $db, ?AuditService $audit = null) {
        $this->db = $db;
        $this->audit = $audit ?? new AuditService($db);
    }


    /** Length of one booking, in minutes. */
    public const SLOT_MINUTES = 30;

    /**
     * Turn what was typed ("9:30", "9.30pm", "14:15", "09:30 AM") into the
     * stored form "09:30 AM". Returns null when it is not a time of day.
     */
    public static function normalizeTime(string $raw): ?string {
        $raw = strtolower(trim(str_replace('.', ':', $raw)));
        if (!preg_match('/^(\d{1,2}):?(\d{2})?\s*(am|pm)?$/', $raw, $m)) {
            return null;
        }
        $h = (int) $m[1];
        $min = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : 0;
        $ap = $m[3] ?? '';
        if ($min > 59) { return null; }
        if ($ap !== '') {
            if ($h < 1 || $h > 12) { return null; }
            if ($ap === 'pm' && $h < 12) { $h += 12; }
            if ($ap === 'am' && $h === 12) { $h = 0; }
        } elseif ($h > 23) {
            return null;
        }
        return date('h:i A', mktime($h, $min, 0, 1, 1, 2000));
    }

    /** "09:30 AM" -> "09:30 AM - 10:00 AM" */
    public static function slotLabel(string $time): string {
        $t = strtotime('2000-01-01 ' . $time);
        return $t === false ? $time : $time . ' - ' . date('h:i A', $t + self::SLOT_MINUTES * 60);
    }

    /** Quarter-hour choices for the booking form, 06:00 AM to 09:45 PM. */
    public static function timeChoices(): array {
        $out = [];
        for ($m = 6 * 60; $m < 22 * 60; $m += 15) {
            $out[] = date('h:i A', mktime(intdiv($m, 60), $m % 60, 0, 1, 1, 2000));
        }
        return $out;
    }

    /** The next quarter-hour from now, kept inside the choices above. */
    public static function nextFreeChoice(?int $now = null): string {
        $now = $now ?? time();
        $m = (int) date('G', $now) * 60 + (int) date('i', $now);
        $m = (int) (ceil($m / 15) * 15);
        $m = min(max($m, 6 * 60), 21 * 60 + 45);
        return date('h:i A', mktime(intdiv($m, 60), $m % 60, 0, 1, 1, 2000));
    }

    /** Same clinician, same day, overlapping time: refuse before it is saved. */
    private function assertSlotFree(string $tenantId, ?string $doctorId, string $date, string $time, ?string $exceptId = null): void {
        $sql = "SELECT id, time FROM appointments WHERE tenant_id = ? AND doctor_id = ? AND appointment_date = ? AND status NOT IN ('Cancelled','Completed')";
        $args = [$tenantId, $doctorId, $date];
        if ($exceptId !== null) { $sql .= " AND id <> ?"; $args[] = $exceptId; }
        $st = $this->db->prepare($sql);
        $st->execute($args);
        $start = strtotime('2000-01-01 ' . $time);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $other = strtotime('2000-01-01 ' . ($row['time'] ?? ''));
            if ($other !== false && abs($other - $start) < self::SLOT_MINUTES * 60) {
                throw new \InvalidArgumentException("That clinician already has someone at {$row['time']}. Choose another time.");
            }
        }
    }

    public function getAppointments(?string $date = null, ?string $doctorId = null, ?string $patientId = null, ?string $tenantId = null): array {
        $tenantId = $tenantId ?? TenantContext::getTenantId();
        $sql = "SELECT * FROM appointments WHERE tenant_id = :tid";
        $params = ['tid' => $tenantId];

        if ($date) {
            $sql .= " AND appointment_date = :adate";
            $params['adate'] = $date;
        }

        if ($doctorId) {
            $sql .= " AND doctor_id = :docid";
            $params['docid'] = $doctorId;
        }

        if ($patientId) {
            $sql .= " AND patient_id = :pid";
            $params['pid'] = $patientId;
        }

        $sql .= " ORDER BY appointment_date ASC, time ASC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        // Times are stored as text ("02:00 PM"), which sorts before "09:30 AM": order them as times.
        usort($rows, static function (array $a, array $b): int {
            $ka = ($a['appointment_date'] ?? '') . ' ' . str_pad((string) (strtotime('2000-01-01 ' . ($a['time'] ?? '')) ?: 0), 12, '0', STR_PAD_LEFT);
            $kb = ($b['appointment_date'] ?? '') . ' ' . str_pad((string) (strtotime('2000-01-01 ' . ($b['time'] ?? '')) ?: 0), 12, '0', STR_PAD_LEFT);
            return $ka <=> $kb;
        });
        return $rows;
    }

    public function getAppointmentById(string $id, ?string $tenantId = null): ?array {
        $tenantId = $tenantId ?? TenantContext::getTenantId();
        $stmt = $this->db->prepare("SELECT * FROM appointments WHERE id = :id AND tenant_id = :tid");
        $stmt->execute(['id' => $id, 'tid' => $tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function scheduleAppointment(array $data, ?string $tenantId = null): array {
        $tenantId = $tenantId ?? TenantContext::getTenantId();

        $patientId = $data['patient_id'] ?? '';
        $doctorId = $data['doctor_id'] ?? 'doc-1';
        $appointmentDate = $data['appointment_date'] ?? date('Y-m-d');
        $time = $data['time'] ?? '09:30 AM';
        $type = $data['type'] ?? 'Consultation';
        $status = $data['status'] ?? 'Waiting';
        if (isset($data['status'])) {
            $status = $data['status'];
        }
        $notes = trim($data['notes'] ?? '');

        $time = self::normalizeTime((string) $time);
        if ($time === null) {
            throw new \InvalidArgumentException('Enter the time as, for example, 09:30 AM.');
        }
        $dateOk = \DateTime::createFromFormat('Y-m-d', (string) $appointmentDate);
        if (!$dateOk || $dateOk->format('Y-m-d') !== $appointmentDate) {
            throw new \InvalidArgumentException('Choose a valid appointment date.');
        }
        if ($appointmentDate < date('Y-m-d')) {
            throw new \InvalidArgumentException('That date has already passed. Choose today or a later day.');
        }

        // The patient must belong to this clinic. Without this check a booking
        // could be made against another clinic's patient id.
        $pStmt = $this->db->prepare("SELECT * FROM patients WHERE id = ? AND tenant_id = ?");
        $pStmt->execute([$patientId, $tenantId]);
        $patient = $pStmt->fetch(PDO::FETCH_ASSOC);
        if (!$patient) {
            throw new \InvalidArgumentException('Choose a patient registered at this clinic.');
        }

        // Always name the patient from their record, never from the form
        $patientName = trim(($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? ''));

        // Fetch doctor
        $dStmt = $this->db->prepare("SELECT * FROM doctors WHERE id = ? AND tenant_id = ?");
        $dStmt->execute([$doctorId, $tenantId]);
        $doctor = $dStmt->fetch(PDO::FETCH_ASSOC);
        $doctorName = $data['doctor_name'] ?? ($doctor['name'] ?? 'Dr. Jenkins');

        $this->assertSlotFree($tenantId, $doctorId, $appointmentDate, $time);

        $aptId = "apt-" . time() . '-' . bin2hex(random_bytes(3));
        $timeSlot = self::slotLabel($time);

        $stmt = $this->db->prepare("INSERT INTO appointments (id, tenant_id, patient_id, patient_name, patient_mrn, patient_avatar, patient_initials, doctor_id, doctor_name, appointment_date, time, time_slot, type, status, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

        $stmt->execute([
            $aptId, $tenantId, $patientId, $patientName, $patient['mrn'] ?? ($data['patient_mrn'] ?? ''), $patient['avatar'] ?? ($data['patient_avatar'] ?? null), $patient['initials'] ?? ($data['patient_initials'] ?? 'PT'),
            $doctorId, $doctorName, $appointmentDate, $time, $timeSlot, $type, $status, $notes
        ]);

        // Only someone due today joins the waiting list now. Everyone else is
        // added when they arrive ("Arrived" on the dashboard), so a booking for
        // next week does not show up as waiting today.
        if ($appointmentDate === date('Y-m-d')) {
            $this->addToQueue($tenantId, $patientId, $patientName, (string) ($patient['mrn'] ?? ''), $time, (string) $doctorName, (string) $status);
        }

        // Activity log
        $actStmt = $this->db->prepare("INSERT INTO activities (id, tenant_id, type, title, detail, timestamp, badge_type) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $actStmt->execute([
            "act-" . time() . '-' . bin2hex(random_bytes(3)),
            $tenantId,
            "appointment_booked",
            "Appointment Booked: $patientName",
            "For $time with $doctorName",
            date('Y-m-d H:i:s'),
            "blue"
        ]);

        $this->audit->log("CREATE_APPOINTMENT", "Appointment scheduled for $patientName on $appointmentDate", null, null, $patientId, $tenantId);

        return $this->getAppointmentById($aptId, $tenantId);
    }

    /** Put a patient on today's waiting list unless they are already on it. */
    public function addToQueue(string $tenantId, string $patientId, string $patientName, string $mrn, string $time, string $doctorName, string $status = 'Waiting'): bool {
        $chk = $this->db->prepare("SELECT 1 FROM queue WHERE tenant_id = ? AND patient_id = ?");
        $chk->execute([$tenantId, $patientId]);
        if ($chk->fetchColumn()) { return false; }
        $qId = "q-" . time() . '-' . bin2hex(random_bytes(3));
        $q = $this->db->prepare("INSERT INTO queue (id, tenant_id, patient_id, patient_name, mrn, time, doctor_name, status, check_in_time) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
        return $q->execute([$qId, $tenantId, $patientId, $patientName, $mrn, $time, $doctorName, $status === 'In Room' ? 'In Room' : 'Waiting', date('h:i A')]);
    }

    public function updateAppointment(string $id, array $data, ?string $tenantId = null): bool {
        $tenantId = $tenantId ?? TenantContext::getTenantId();

        $appointmentDate = $data['appointment_date'] ?? date('Y-m-d');
        $time = $data['time'] ?? '09:30 AM';
        $type = $data['type'] ?? 'Consultation';
        $status = $data['status'] ?? 'Waiting';
        $notes = trim($data['notes'] ?? '');

        $time = self::normalizeTime((string) $time);
        if ($time === null) {
            throw new \InvalidArgumentException('Enter the time as, for example, 09:30 AM.');
        }
        $cur = $this->getAppointmentById($id, $tenantId);
        if ($cur && !in_array($status, ['Cancelled', 'Completed'], true)) {
            $this->assertSlotFree($tenantId, $cur['doctor_id'] ?? null, $appointmentDate, $time, $id);
        }

        $stmt = $this->db->prepare("UPDATE appointments SET appointment_date = ?, time = ?, time_slot = ?, type = ?, status = ?, notes = ? WHERE id = ? AND tenant_id = ?");
        $timeSlot = self::slotLabel($time);
        $success = $stmt->execute([$appointmentDate, $time, $timeSlot, $type, $status, $notes, $id, $tenantId]);

        if ($success) {
            $this->audit->log("UPDATE_APPOINTMENT", "Appointment $id updated", null, null, null, $tenantId);
        }

        return $success;
    }

    public function deleteAppointment(string $id, ?string $tenantId = null): bool {
        $tenantId = $tenantId ?? TenantContext::getTenantId();

        $stmt = $this->db->prepare("DELETE FROM appointments WHERE id = ? AND tenant_id = ?");
        $success = $stmt->execute([$id, $tenantId]);

        if ($success) {
            $this->audit->log("DELETE_APPOINTMENT", "Appointment $id deleted", null, null, null, $tenantId);
        }

        return $success;
    }

    public function createAppointment(array $data, ?string $tenantId = null): array {
        if (empty($data['status'])) {
            $data['status'] = 'Scheduled';
        }
        return $this->scheduleAppointment($data, $tenantId);
    }

    public function updateStatus(string $id, string $status, ?string $tenantId = null): bool {
        $tenantId = $tenantId ?? TenantContext::getTenantId();
        $stmt = $this->db->prepare("UPDATE appointments SET status = :status WHERE id = :id AND tenant_id = :tid");
        $res = $stmt->execute(['status' => $status, 'id' => $id, 'tid' => $tenantId]);
        if ($res) {
            $this->audit->log("UPDATE_APPOINTMENT_STATUS", "Status updated to $status for appointment $id", null, null, null, $tenantId);
        }
        return $res;
    }
}
