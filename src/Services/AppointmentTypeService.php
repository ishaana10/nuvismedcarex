<?php

namespace ClinicFlow\Services;

use PDO;

/**
 * The clinic's own visit types: name, how long a visit takes, a calendar colour, on/off.
 * The length drives the booking slot and the double-booking check. A type that is not found
 * (an old booking, a renamed type) falls back to AppointmentService::SLOT_MINUTES.
 */
class AppointmentTypeService {
    public const DEFAULTS = [
        ['Consultation', 30, '#2563eb'],
        ['Follow-up', 30, '#0d9488'],
        ['Routine Check', 30, '#7c3aed'],
        ['Urgent Care', 30, '#dc2626'],
        ['Lab Results', 30, '#d97706'],
        ['Physical Exam', 30, '#4f46e5'],
    ];
    public const FALLBACK_COLOR = '#64748b';
    public const MIN_MINUTES = 5;
    public const MAX_MINUTES = 240;

    private PDO $db;

    public function __construct(PDO $db) {
        $this->db = $db;
    }

    /** First use by a clinic that has no types yet: give it the original six. */
    private function seedIfEmpty(string $tenantId): void {
        $c = $this->db->prepare("SELECT COUNT(*) FROM appointment_types WHERE tenant_id = ?");
        $c->execute([$tenantId]);
        if ((int) $c->fetchColumn() > 0) { return; }
        $ins = $this->db->prepare("INSERT INTO appointment_types (id, tenant_id, name, duration_minutes, color, is_active, sort_order) VALUES (?, ?, ?, ?, ?, 1, ?)");
        foreach (self::DEFAULTS as $i => [$name, $mins, $color]) {
            $ins->execute(['atype-' . bin2hex(random_bytes(6)), $tenantId, $name, $mins, $color, $i + 1]);
        }
    }

    /** Every type, switched off ones included, in the clinic's order. */
    public function all(string $tenantId): array {
        try {
            $this->seedIfEmpty($tenantId);
            $s = $this->db->prepare("SELECT * FROM appointment_types WHERE tenant_id = ? ORDER BY sort_order ASC, name ASC");
            $s->execute([$tenantId]);
            return $s->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            // Table not there yet (migration pending): behave as the app always did.
            return array_map(static fn(array $d): array => ['id' => '', 'name' => $d[0], 'duration_minutes' => $d[1], 'color' => $d[2], 'is_active' => 1], self::DEFAULTS);
        }
    }

    /** Types offered on the booking form. */
    public function active(string $tenantId): array {
        return array_values(array_filter($this->all($tenantId), static fn(array $t): bool => (int) ($t['is_active'] ?? 1) === 1));
    }

    public function find(string $tenantId, string $id): ?array {
        $s = $this->db->prepare("SELECT * FROM appointment_types WHERE id = ? AND tenant_id = ?");
        $s->execute([$id, $tenantId]);
        return $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function idByName(string $tenantId, string $name): ?string {
        foreach ($this->all($tenantId) as $t) {
            if (strcasecmp((string) $t['name'], $name) === 0) { return (string) $t['id']; }
        }
        return null;
    }

    /** name => row, for lengths and colours. */
    public function byName(string $tenantId): array {
        $out = [];
        foreach ($this->all($tenantId) as $t) { $out[(string) $t['name']] = $t; }
        return $out;
    }

    public function minutesFor(string $tenantId, string $typeName): int {
        $t = $this->byName($tenantId)[$typeName] ?? null;
        $m = $t ? (int) $t['duration_minutes'] : 0;
        return $m >= self::MIN_MINUTES ? $m : AppointmentService::SLOT_MINUTES;
    }

    public function colorFor(string $tenantId, string $typeName): string {
        $t = $this->byName($tenantId)[$typeName] ?? null;
        return $t && preg_match('/^#[0-9a-fA-F]{6}$/', (string) $t['color']) ? (string) $t['color'] : self::FALLBACK_COLOR;
    }

    /**
     * Add ($id null) or change a type. Renaming also renames it on that clinic's existing
     * appointments so they keep their colour and length.
     * @return string the type id
     */
    public function save(string $tenantId, ?string $id, string $name, int $minutes, string $color, bool $active): string {
        $name = trim(preg_replace('/\s+/', ' ', $name));
        if ($name === '' || mb_strlen($name) > 100) {
            throw new \InvalidArgumentException('Give the appointment type a name (up to 100 characters).');
        }
        if ($minutes < self::MIN_MINUTES || $minutes > self::MAX_MINUTES) {
            throw new \InvalidArgumentException('Length must be between ' . self::MIN_MINUTES . ' and ' . self::MAX_MINUTES . ' minutes.');
        }
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
            throw new \InvalidArgumentException('Choose a colour.');
        }
        $color = strtolower($color);
        $existing = null;
        foreach ($this->all($tenantId) as $t) {
            if ($id !== null && (string) $t['id'] === $id) { $existing = $t; }
            elseif (strcasecmp((string) $t['name'], $name) === 0) {
                throw new \InvalidArgumentException("There is already an appointment type called \"{$t['name']}\".");
            }
        }
        if ($id !== null && !$existing) {
            throw new \InvalidArgumentException('That appointment type was not found.');
        }

        if ($existing) {
            $u = $this->db->prepare("UPDATE appointment_types SET name = ?, duration_minutes = ?, color = ?, is_active = ? WHERE id = ? AND tenant_id = ?");
            $u->execute([$name, $minutes, $color, $active ? 1 : 0, $id, $tenantId]);
            if ($existing['name'] !== $name) {
                $r = $this->db->prepare("UPDATE appointments SET type = ? WHERE tenant_id = ? AND type = ?");
                $r->execute([$name, $tenantId, $existing['name']]);
            }
            return $id;
        }
        $m = $this->db->prepare("SELECT COALESCE(MAX(sort_order), 0) FROM appointment_types WHERE tenant_id = ?");
        $m->execute([$tenantId]);
        $newId = 'atype-' . bin2hex(random_bytes(6));
        $i = $this->db->prepare("INSERT INTO appointment_types (id, tenant_id, name, duration_minutes, color, is_active, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $i->execute([$newId, $tenantId, $name, $minutes, $color, $active ? 1 : 0, (int) $m->fetchColumn() + 1]);
        return $newId;
    }
}
