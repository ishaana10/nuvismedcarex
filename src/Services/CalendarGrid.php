<?php

namespace ClinicFlow\Services;

use PDO;

/**
 * Layout maths and data for the day / week calendar grid. The grid has one row per 15 minutes,
 * starting at START_MINUTE (the page widens it when something is booked outside those hours).
 */
final class CalendarGrid {
    public const START_MINUTE = 7 * 60;
    public const END_MINUTE = 19 * 60;
    public const STEP = 15;

    /** Grid row (1-based) that a time starts in. */
    public static function rowFor(int $minute, int $gridStart = self::START_MINUTE): int {
        return (int) floor(($minute - $gridStart) / self::STEP) + 1;
    }

    /** Rows a visit of this length covers; never less than one. */
    public static function spanFor(int $minutes): int {
        return max(1, (int) ceil($minutes / self::STEP));
    }

    public static function rowCount(int $gridStart = self::START_MINUTE, int $gridEnd = self::END_MINUTE): int {
        return (int) (($gridEnd - $gridStart) / self::STEP);
    }

    /** The Monday of the week holding $date (today's week when $date is not a date). */
    public static function weekStart(string $date): string {
        $d = \DateTimeImmutable::createFromFormat('Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date) { $d = new \DateTimeImmutable('today'); }
        return $d->modify('monday this week')->format('Y-m-d');
    }

    /** Hour-aligned window that holds the default hours and every item. */
    public static function window(array $items): array {
        $start = self::START_MINUTE;
        $end = self::END_MINUTE;
        foreach ($items as $it) {
            if (($it['kind'] ?? '') === 'block' && (int) $it['minutes'] >= 1440) { continue; }
            $start = min($start, (int) floor($it['start_min'] / 60) * 60);
            $end = max($end, (int) ceil(($it['start_min'] + $it['minutes']) / 60) * 60);
        }
        return [max(0, $start), min(1440, $end)];
    }

    /**
     * What goes on the grid between two dates (inclusive): live appointments and unavailable blocks,
     * optionally for one clinician. Cancelled and missed appointments are left off because their time is free.
     */
    public static function itemsFor(PDO $pdo, string $tenantId, string $from, string $to, ?string $doctorId = null): array {
        $types = new AppointmentTypeService($pdo);
        $colors = $types->byName($tenantId);
        $items = [];

        $sql = "SELECT id, patient_id, patient_name, doctor_id, appointment_date, time, type, status, duration_minutes, series_id
                  FROM appointments WHERE tenant_id = ? AND appointment_date >= ? AND appointment_date <= ? AND status NOT IN ('Cancelled','Missed')";
        $args = [$tenantId, $from, $to];
        if ($doctorId !== null) { $sql .= " AND doctor_id = ?"; $args[] = $doctorId; }
        $s = $pdo->prepare($sql);
        $s->execute($args);
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $start = AppointmentService::minutesOf((string) $a['time']);
            $len = (int) ($a['duration_minutes'] ?? 0) ?: $types->minutesFor($tenantId, (string) $a['type']);
            $color = $types->colorFor($tenantId, (string) $a['type']);
            $items[] = [
                'kind' => 'appointment', 'id' => $a['id'], 'date' => $a['appointment_date'], 'doctor_id' => $a['doctor_id'],
                'label' => $a['patient_name'], 'type' => $a['type'], 'status' => $a['status'], 'time' => $a['time'],
                'color' => $color, 'series' => !empty($a['series_id']),
                'start_min' => $start, 'minutes' => $len, 'row' => self::rowFor($start), 'span' => self::spanFor($len),
            ];
        }

        foreach ((new DoctorBlockService($pdo))->forDay($tenantId, $doctorId, $from, $to) as $b) {
            $d = new \DateTimeImmutable(max($from, (string) $b['date_from']));
            $last = min($to, (string) $b['date_to']);
            $len = (int) $b['end_minute'] - (int) $b['start_minute'];
            for (; $d->format('Y-m-d') <= $last; $d = $d->modify('+1 day')) {
                $start = (int) $b['start_minute'];
                $items[] = [
                    'kind' => 'block', 'id' => $b['id'], 'date' => $d->format('Y-m-d'), 'doctor_id' => $b['doctor_id'],
                    'label' => trim((string) ($b['reason'] ?? '')) ?: 'Unavailable', 'type' => '', 'status' => '', 'time' => DoctorBlockService::windowLabel($b),
                    'color' => '#94a3b8', 'series' => false,
                    'start_min' => $start, 'minutes' => $len,
                    'row' => max(1, self::rowFor($start)), 'span' => self::spanFor(min($len, self::END_MINUTE - max($start, self::START_MINUTE))),
                ];
            }
        }
        usort($items, static fn(array $a, array $b): int => [$a['date'], $a['start_min']] <=> [$b['date'], $b['start_min']]);
        return $items;
    }
}
