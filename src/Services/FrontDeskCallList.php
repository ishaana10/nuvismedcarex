<?php

namespace ClinicFlow\Services;

use PDO;

/**
 * The front desk's phone list. Staff ring the patient themselves; the system sends nothing.
 *
 *  toCall(): tomorrow's appointments and today's still to come, with the patient's phone number.
 *  missed(): appointments already past that nobody arrived for (not cancelled, not completed).
 *  record(): what happened on the call, kept on the appointment (call_status, call_note).
 */
class FrontDeskCallList {
    /** call_status values: confirmed = spoken to the patient; no_answer = rang, nobody answered; call_again = try once more */
    public const OUTCOMES = ['confirmed', 'no_answer', 'call_again', 'missed'];
    public const MISSED_LOOKBACK_DAYS = 14;

    private PDO $db;

    public function __construct(PDO $db) {
        $this->db = $db;
    }

    private function rows(string $tenantId, string $from, string $to, array $statuses): array {
        $in = implode(',', array_fill(0, count($statuses), '?'));
        $s = $this->db->prepare("SELECT a.*, p.phone AS phone FROM appointments a
                                  LEFT JOIN patients p ON p.id = a.patient_id AND p.tenant_id = a.tenant_id
                                 WHERE a.tenant_id = ? AND a.appointment_date >= ? AND a.appointment_date <= ? AND a.status IN ($in)");
        $s->execute(array_merge([$tenantId, $from, $to], $statuses));
        $rows = $s->fetchAll(PDO::FETCH_ASSOC) ?: [];
        usort($rows, static fn(array $a, array $b): int =>
            [$a['appointment_date'], AppointmentService::minutesOf((string) $a['time'])] <=> [$b['appointment_date'], AppointmentService::minutesOf((string) $b['time'])]);
        return $rows;
    }

    /** Patients already waiting in the clinic today (they have arrived). */
    private function queuedPatientIds(string $tenantId): array {
        $q = $this->db->prepare("SELECT patient_id FROM queue WHERE tenant_id = ?");
        $q->execute([$tenantId]);
        return array_flip($q->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    private static function minutesNow(int $now): int {
        return (int) date('G', $now) * 60 + (int) date('i', $now);
    }

    public function toCall(string $tenantId, ?int $now = null): array {
        $now = $now ?? time();
        $today = date('Y-m-d', $now);
        $tomorrow = date('Y-m-d', strtotime('+1 day', $now));
        $queued = $this->queuedPatientIds($tenantId);
        $nowMin = self::minutesNow($now);
        return array_values(array_filter(
            $this->rows($tenantId, $today, $tomorrow, ['Scheduled', 'Waiting']),
            static function (array $a) use ($today, $queued, $nowMin): bool {
                if ($a['appointment_date'] !== $today) { return true; }
                return AppointmentService::minutesOf((string) $a['time']) > $nowMin && !isset($queued[$a['patient_id']]);
            }
        ));
    }

    public function missed(string $tenantId, ?int $now = null): array {
        $now = $now ?? time();
        $today = date('Y-m-d', $now);
        $from = date('Y-m-d', strtotime('-' . self::MISSED_LOOKBACK_DAYS . ' days', $now));
        $queued = $this->queuedPatientIds($tenantId);
        $nowMin = self::minutesNow($now);
        $types = new AppointmentTypeService($this->db);
        return array_values(array_filter(
            $this->rows($tenantId, $from, $today, ['Scheduled', 'Waiting', 'Missed']),
            function (array $a) use ($today, $queued, $nowMin, $types, $tenantId): bool {
                if ($a['status'] === 'Missed') { return ($a['call_status'] ?? '') !== 'confirmed'; }
                if ($a['appointment_date'] < $today) { return true; }
                $len = (int) ($a['duration_minutes'] ?? 0) ?: $types->minutesFor($tenantId, (string) ($a['type'] ?? ''));
                return AppointmentService::minutesOf((string) $a['time']) + $len <= $nowMin && !isset($queued[$a['patient_id']]);
            }
        ));
    }

    /**
     * Save what happened. 'missed' marks the appointment Missed and puts it on the call-again list.
     * @return bool false when the outcome is unknown or the appointment is not this clinic's / is closed
     */
    public function record(string $tenantId, string $appointmentId, string $outcome, string $note = ''): bool {
        if (!in_array($outcome, self::OUTCOMES, true)) { return false; }
        $note = mb_substr(trim($note), 0, 255);
        $now = date('Y-m-d H:i:s');
        if ($outcome === 'missed') {
            $u = $this->db->prepare("UPDATE appointments SET status = 'Missed', call_status = 'call_again', call_note = ?, call_updated_at = ?, updated_at = CURRENT_TIMESTAMP
                                      WHERE id = ? AND tenant_id = ? AND status IN ('Scheduled','Waiting','Missed')");
            $u->execute([$note !== '' ? $note : null, $now, $appointmentId, $tenantId]);
        } else {
            $u = $this->db->prepare("UPDATE appointments SET call_status = ?, call_note = ?, call_updated_at = ?
                                      WHERE id = ? AND tenant_id = ? AND status NOT IN ('Cancelled','Completed')");
            $u->execute([$outcome, $note !== '' ? $note : null, $now, $appointmentId, $tenantId]);
        }
        return $u->rowCount() > 0;
    }

    public static function label(?string $callStatus): string {
        return match ($callStatus) {
            'confirmed' => 'Confirmed',
            'no_answer' => 'No answer',
            'call_again' => 'Call again',
            default => '',
        };
    }
}
