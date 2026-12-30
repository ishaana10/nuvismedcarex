<?php

namespace ClinicFlow\Services;

use PDO;
use ClinicFlow\Utils\Uuid;
use ClinicFlow\Shared\TenantContext;

class AppointmentService {
    private PDO $db;
    private AuditService $audit;
    private AppointmentTypeService $types;
    private DoctorBlockService $blocks;

    public function __construct(PDO $db, ?AuditService $audit = null) {
        $this->db = $db;
        $this->audit = $audit ?? new AuditService($db);
        $this->types = new AppointmentTypeService($db);
        $this->blocks = new DoctorBlockService($db);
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

    /** "09:30 AM" -> "09:30 AM - 10:00 AM" (or as long as the visit type says) */
    public static function slotLabel(string $time, int $minutes = self::SLOT_MINUTES): string {
        $t = strtotime('2000-01-01 ' . $time);
        return $t === false ? $time : $time . ' - ' . date('h:i A', $t + $minutes * 60);
    }

    /** "09:30 AM" -> minutes after midnight (570). Unreadable times count as 0. */
    public static function minutesOf(string $time): int {
        $t = strtotime('2000-01-01 ' . $time);
        return $t === false ? 0 : (int) date('G', $t) * 60 + (int) date('i', $t);
    }

    /** 570 -> "09:30 AM" (1440 reads "12:00 AM", the end of the day) */
    public static function labelOfMinutes(int $m): string {
        $m = max(0, min(1440, $m)) % 1440;
        return date('h:i A', mktime(intdiv($m, 60), $m % 60, 0, 1, 1, 2000));
    }

    /**
     * Dates of a repeating booking, the first included. $repeat: weekly | fortnightly | monthly | none.
     * Monthly keeps the day of the month, or the last day when the month is shorter.
     * At most 26 occurrences.
     * @return string[] Y-m-d
     */
    public static function repeatDates(string $start, string $repeat, int $count): array {
        $count = max(1, min(26, $count));
        if (!in_array($repeat, ['weekly', 'fortnightly', 'monthly'], true)) { return [$start]; }
        $base = new \DateTimeImmutable($start);
        $out = [];
        for ($i = 0; $i < $count; $i++) {
            if ($repeat === 'monthly') {
                $first = $base->modify('first day of this month')->modify("+{$i} months");
                $day = min((int) $base->format('j'), (int) $first->format('t'));
                $out[] = $first->setDate((int) $first->format('Y'), (int) $first->format('n'), $day)->format('Y-m-d');
            } else {
                $out[] = $base->modify('+' . ($repeat === 'weekly' ? 7 : 14) * $i . ' days')->format('Y-m-d');
            }
        }
        return $out;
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

    /**
     * Same clinician, overlapping time or inside one of their unavailable blocks: refuse before it is saved.
     * $minutes is how long the new visit lasts; visits already booked use their own length.
     */
    private function assertSlotFree(string $tenantId, ?string $doctorId, string $date, string $time, int $minutes = self::SLOT_MINUTES, ?string $exceptId = null): void {
        $sql = "SELECT id, time, type, duration_minutes FROM appointments WHERE tenant_id = ? AND doctor_id = ? AND appointment_date = ? AND status NOT IN ('Cancelled','Completed','Missed')";
        $args = [$tenantId, $doctorId, $date];
        if ($exceptId !== null) { $sql .= " AND id <> ?"; $args[] = $exceptId; }
        $st = $this->db->prepare($sql);
        $st->execute($args);
        $start = self::minutesOf($time);
        $end = $start + $minutes;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $otherStart = self::minutesOf((string) ($row['time'] ?? ''));
            $len = (int) ($row['duration_minutes'] ?? 0) ?: $this->types->minutesFor($tenantId, (string) ($row['type'] ?? ''));
            if ($start < $otherStart + $len && $otherStart < $end) {
                throw new \InvalidArgumentException("That clinician already has someone at {$row['time']}. Choose another time.");
            }
        }
        if ($doctorId !== null) {
            $block = $this->blocks->conflict($tenantId, $doctorId, $date, $start, $end);
            if ($block) {
                $n = $this->db->prepare("SELECT name FROM doctors WHERE id = ? AND tenant_id = ?");
                $n->execute([$doctorId, $tenantId]);
                $who = (string) ($n->fetchColumn() ?: 'That clinician');
                $why = trim((string) ($block['reason'] ?? '')) ?: 'Unavailable';
                throw new \InvalidArgumentException("{$who} is not available then ({$why}, " . strtolower(DoctorBlockService::windowLabel($block)) . "). Choose another time.");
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

        $minutes = $this->types->minutesFor($tenantId, (string) $type);
        $this->assertSlotFree($tenantId, $doctorId, $appointmentDate, $time, $minutes);

        $aptId = "apt-" . time() . '-' . bin2hex(random_bytes(4));
        $timeSlot = self::slotLabel($time, $minutes);
        $seriesId = !empty($data['series_id']) ? (string) $data['series_id'] : null;

        $stmt = $this->db->prepare("INSERT INTO appointments (id, tenant_id, patient_id, patient_name, patient_mrn, patient_avatar, patient_initials, doctor_id, doctor_name, appointment_date, time, time_slot, type, status, notes, duration_minutes, series_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

        $stmt->execute([
            $aptId, $tenantId, $patientId, $patientName, $patient['mrn'] ?? ($data['patient_mrn'] ?? ''), $patient['avatar'] ?? ($data['patient_avatar'] ?? null), $patient['initials'] ?? ($data['patient_initials'] ?? 'PT'),
            $doctorId, $doctorName, $appointmentDate, $time, $timeSlot, $type, $status, $notes, $minutes, $seriesId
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
        $minutes = $this->types->minutesFor($tenantId, (string) $type);
        if ($cur && !in_array($status, ['Cancelled', 'Completed', 'Missed'], true)) {
            $this->assertSlotFree($tenantId, $cur['doctor_id'] ?? null, $appointmentDate, $time, $minutes, $id);
        }

        $stmt = $this->db->prepare("UPDATE appointments SET appointment_date = ?, time = ?, time_slot = ?, type = ?, status = ?, notes = ?, duration_minutes = ? WHERE id = ? AND tenant_id = ?");
        $timeSlot = self::slotLabel($time, $minutes);
        $success = $stmt->execute([$appointmentDate, $time, $timeSlot, $type, $status, $notes, $minutes, $id, $tenantId]);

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

    /**
     * Book a repeating appointment. Occurrences that clash (someone already booked, or the clinician
     * is unavailable) are skipped and reported; the rest are booked and share one series id.
     * Throws when none could be booked.
     *
     * @return array{created: array[], skipped: array{date: string, reason: string}[]}
     */
    public function scheduleSeries(array $data, string $repeat, int $count, ?string $tenantId = null): array {
        $tenantId = $tenantId ?? TenantContext::getTenantId();
        $first = (string) ($data['appointment_date'] ?? date('Y-m-d'));
        $d = \DateTime::createFromFormat('Y-m-d', $first);
        if (!$d || $d->format('Y-m-d') !== $first) {
            throw new \InvalidArgumentException('Choose a valid appointment date.');
        }
        $dates = self::repeatDates($first, $repeat, $count);
        if (count($dates) === 1) {
            return ['created' => [$this->scheduleAppointment($data, $tenantId)], 'skipped' => []];
        }
        $seriesId = 'ser-' . bin2hex(random_bytes(6));
        $created = [];
        $skipped = [];
        foreach ($dates as $date) {
            try {
                $created[] = $this->scheduleAppointment(['appointment_date' => $date, 'series_id' => $seriesId] + $data, $tenantId);
            } catch (\InvalidArgumentException $e) {
                $skipped[] = ['date' => $date, 'reason' => $e->getMessage()];
            }
        }
        if (!$created) {
            throw new \InvalidArgumentException($skipped[0]['reason'] ?? 'Nothing could be booked.');
        }
        return ['created' => $created, 'skipped' => $skipped];
    }

    /**
     * Cancel an appointment, keeping the record. $scope 'rest' also cancels the later ones in its repeat series.
     * @return int how many appointments were cancelled
     */
    public function cancelAppointment(string $id, string $scope = 'one', ?string $tenantId = null): int {
        $tenantId = $tenantId ?? TenantContext::getTenantId();
        $appt = $this->getAppointmentById($id, $tenantId);
        if (!$appt) { return 0; }
        if ($scope === 'rest' && !empty($appt['series_id'])) {
            $st = $this->db->prepare("UPDATE appointments SET status = 'Cancelled', updated_at = CURRENT_TIMESTAMP
                                       WHERE tenant_id = ? AND series_id = ? AND appointment_date >= ? AND status NOT IN ('Completed', 'Cancelled')");
            $st->execute([$tenantId, $appt['series_id'], $appt['appointment_date']]);
        } else {
            $st = $this->db->prepare("UPDATE appointments SET status = 'Cancelled', updated_at = CURRENT_TIMESTAMP
                                       WHERE id = ? AND tenant_id = ? AND status NOT IN ('Completed', 'Cancelled')");
            $st->execute([$id, $tenantId]);
        }
        $n = $st->rowCount();
        if ($n > 0) {
            $this->audit->log('CANCEL_APPOINTMENT', $n === 1 ? "Appointment $id cancelled" : "$n appointments in series {$appt['series_id']} cancelled from $id", null, null, null, $tenantId, $appt['patient_id'] ?? null);
        }
        return $n;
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
