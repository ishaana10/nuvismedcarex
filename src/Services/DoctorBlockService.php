<?php

namespace ClinicFlow\Services;

use PDO;

/**
 * Times a clinician cannot be booked: lunch (a time window over a run of days) or leave (whole days).
 * A block covers date_from..date_to inclusive; start_minute..end_minute is the window on each of those days.
 */
class DoctorBlockService {
    private PDO $db;

    public function __construct(PDO $db) {
        $this->db = $db;
    }

    private static function validDate(string $d): bool {
        $x = \DateTime::createFromFormat('Y-m-d', $d);
        return $x && $x->format('Y-m-d') === $d;
    }

    /**
     * @param string $from/$to  Y-m-d (inclusive)
     * @param string $start/$end  clock times; both blank means the whole day
     * @return string the block id
     */
    public function add(string $tenantId, string $doctorId, string $from, string $to, string $start, string $end, string $reason): string {
        if (!self::validDate($from) || !self::validDate($to)) {
            throw new \InvalidArgumentException('Choose valid dates.');
        }
        if ($to < $from) {
            throw new \InvalidArgumentException('The last day cannot be before the first day.');
        }
        $d = $this->db->prepare("SELECT 1 FROM doctors WHERE id = ? AND tenant_id = ?");
        $d->execute([$doctorId, $tenantId]);
        if (!$d->fetchColumn()) {
            throw new \InvalidArgumentException('Choose a clinician from this clinic.');
        }
        $start = trim($start); $end = trim($end);
        if ($start === '' && $end === '') {
            $s = 0; $e = 1440;
        } else {
            $ns = AppointmentService::normalizeTime($start);
            $ne = AppointmentService::normalizeTime($end);
            if ($ns === null || $ne === null) {
                throw new \InvalidArgumentException('Enter both times, for example 12:00 PM and 01:00 PM, or leave both empty for the whole day.');
            }
            $s = AppointmentService::minutesOf($ns); $e = AppointmentService::minutesOf($ne);
            if ($e <= $s) {
                throw new \InvalidArgumentException('The end time must be after the start time.');
            }
        }
        $reason = mb_substr(trim($reason), 0, 150);
        $id = 'blk-' . bin2hex(random_bytes(6));
        $i = $this->db->prepare("INSERT INTO doctor_blocks (id, tenant_id, doctor_id, date_from, date_to, start_minute, end_minute, reason) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $i->execute([$id, $tenantId, $doctorId, $from, $to, $s, $e, $reason]);
        return $id;
    }

    public function remove(string $tenantId, string $id): bool {
        $s = $this->db->prepare("DELETE FROM doctor_blocks WHERE id = ? AND tenant_id = ?");
        $s->execute([$id, $tenantId]);
        return $s->rowCount() > 0;
    }

    /** Blocks that have not finished yet, soonest first, with the clinician's name. */
    public function upcoming(string $tenantId, ?string $today = null): array {
        $today = $today ?? date('Y-m-d');
        $s = $this->db->prepare("SELECT b.*, d.name AS doctor_name FROM doctor_blocks b LEFT JOIN doctors d ON d.id = b.doctor_id AND d.tenant_id = b.tenant_id
                                  WHERE b.tenant_id = ? AND b.date_to >= ? ORDER BY b.date_from ASC, b.start_minute ASC");
        $s->execute([$tenantId, $today]);
        return $s->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** Blocks that touch a clinician on one date. */
    public function forDay(string $tenantId, ?string $doctorId, string $dateFrom, string $dateTo): array {
        $sql = "SELECT b.*, d.name AS doctor_name FROM doctor_blocks b LEFT JOIN doctors d ON d.id = b.doctor_id AND d.tenant_id = b.tenant_id
                 WHERE b.tenant_id = ? AND b.date_from <= ? AND b.date_to >= ?";
        $args = [$tenantId, $dateTo, $dateFrom];
        if ($doctorId !== null) { $sql .= " AND b.doctor_id = ?"; $args[] = $doctorId; }
        $s = $this->db->prepare($sql);
        $s->execute($args);
        return $s->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** The block (if any) that a booking of $startMin..$endMin on $date would run into. */
    public function conflict(string $tenantId, string $doctorId, string $date, int $startMin, int $endMin): ?array {
        foreach ($this->forDay($tenantId, $doctorId, $date, $date) as $b) {
            if ($startMin < (int) $b['end_minute'] && (int) $b['start_minute'] < $endMin) { return $b; }
        }
        return null;
    }

    /** How many live appointments already sit inside a block that is about to be added. */
    public function bookingsInside(string $tenantId, string $doctorId, string $from, string $to, int $startMin, int $endMin): int {
        $s = $this->db->prepare("SELECT time, duration_minutes, type FROM appointments WHERE tenant_id = ? AND doctor_id = ? AND appointment_date >= ? AND appointment_date <= ?
                                  AND status NOT IN ('Cancelled','Completed','Missed')");
        $s->execute([$tenantId, $doctorId, $from, $to]);
        $types = new AppointmentTypeService($this->db);
        $n = 0;
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $st = AppointmentService::minutesOf((string) $a['time']);
            $len = (int) ($a['duration_minutes'] ?? 0) ?: $types->minutesFor($tenantId, (string) ($a['type'] ?? ''));
            if ($st < $endMin && $startMin < $st + $len) { $n++; }
        }
        return $n;
    }

    /** "12:00 PM - 01:00 PM" or "All day" */
    public static function windowLabel(array $b): string {
        if ((int) $b['start_minute'] <= 0 && (int) $b['end_minute'] >= 1440) { return 'All day'; }
        return AppointmentService::labelOfMinutes((int) $b['start_minute']) . ' - ' . AppointmentService::labelOfMinutes((int) $b['end_minute']);
    }
}
