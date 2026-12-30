<?php
declare(strict_types=1);

namespace ClinicFlow\Services;

use ClinicFlow\Utils\Uuid;
use PDO;

/**
 * How patients came to the clinic ("Referred by"). The list belongs to the
 * clinic and starts with a few common sources. Sources are retired, not
 * deleted, so past patients keep their answer.
 */
final class ReferralSources
{
    public const STARTERS = ['Walk-in', 'Family/friend', 'Doctor referral', 'Radio/Facebook', 'Employer'];
    public const NOT_RECORDED = 'Not recorded';

    private PDO $db;
    private string $tenantId;

    public function __construct(PDO $db, string $tenantId)
    {
        $this->db = $db;
        $this->tenantId = $tenantId;
    }

    /** First use in a clinic: add the starter list (only when the clinic has no sources at all). */
    private function ensureStarters(): void
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM referral_sources WHERE tenant_id = ?');
        $st->execute([$this->tenantId]);
        if ((int) $st->fetchColumn() > 0) {
            return;
        }
        $ins = $this->db->prepare('INSERT INTO referral_sources (id, tenant_id, name, sort_order, is_active) VALUES (?, ?, ?, ?, 1)');
        foreach (self::STARTERS as $i => $name) {
            $ins->execute([Uuid::uuidv7(), $this->tenantId, $name, ($i + 1) * 10]);
        }
    }

    /** @return array<int, array{id: string, name: string, sort_order: int, is_active: bool}> */
    public function all(bool $activeOnly = false): array
    {
        $this->ensureStarters();
        $sql = 'SELECT id, name, sort_order, is_active FROM referral_sources WHERE tenant_id = ?' . ($activeOnly ? ' AND is_active = 1' : '') . ' ORDER BY sort_order ASC, name ASC';
        $st = $this->db->prepare($sql);
        $st->execute([$this->tenantId]);
        return array_map(static fn(array $r) => [
            'id' => (string) $r['id'], 'name' => (string) $r['name'],
            'sort_order' => (int) $r['sort_order'], 'is_active' => !empty($r['is_active']),
        ], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** Add a source; null when the name is blank or already on the list. */
    public function add(string $name): ?string
    {
        $name = mb_substr(trim(preg_replace('/\s+/', ' ', $name) ?? ''), 0, 120);
        if ($name === '') {
            return null;
        }
        foreach ($this->all() as $s) {
            if (mb_strtolower($s['name']) === mb_strtolower($name)) {
                return null;
            }
        }
        $st = $this->db->prepare('SELECT COALESCE(MAX(sort_order), 0) FROM referral_sources WHERE tenant_id = ?');
        $st->execute([$this->tenantId]);
        $id = Uuid::uuidv7();
        $this->db->prepare('INSERT INTO referral_sources (id, tenant_id, name, sort_order, is_active) VALUES (?, ?, ?, ?, 1)')
            ->execute([$id, $this->tenantId, $name, (int) $st->fetchColumn() + 10]);
        return $id;
    }

    public function rename(string $id, string $name): bool
    {
        $name = mb_substr(trim(preg_replace('/\s+/', ' ', $name) ?? ''), 0, 120);
        if ($name === '') {
            return false;
        }
        foreach ($this->all() as $s) {
            if ($s['id'] !== $id && mb_strtolower($s['name']) === mb_strtolower($name)) {
                return false;
            }
        }
        $known = false;
        foreach ($this->all() as $s) {
            $known = $known || $s['id'] === $id;
        }
        if (!$known) {
            return false;
        }
        $this->db->prepare('UPDATE referral_sources SET name = ? WHERE id = ? AND tenant_id = ?')
            ->execute([$name, $id, $this->tenantId]);
        return true;
    }

    public function setActive(string $id, bool $active): void
    {
        $this->db->prepare('UPDATE referral_sources SET is_active = ? WHERE id = ? AND tenant_id = ?')
            ->execute([$active ? 1 : 0, $id, $this->tenantId]);
    }

    /**
     * Record where a patient came from. Ids that are not this clinic's are
     * dropped (stored as blank), so a posted id can never link across clinics.
     */
    public function setForPatient(string $patientId, ?string $sourceId, ?string $contactId): void
    {
        $sourceId = trim((string) $sourceId);
        $contactId = trim((string) $contactId);
        if ($sourceId !== '') {
            $st = $this->db->prepare('SELECT id FROM referral_sources WHERE id = ? AND tenant_id = ? LIMIT 1');
            $st->execute([$sourceId, $this->tenantId]);
            $sourceId = (string) ($st->fetchColumn() ?: '');
        }
        if ($contactId !== '') {
            $st = $this->db->prepare('SELECT id FROM contacts WHERE id = ? AND tenant_id = ? LIMIT 1');
            $st->execute([$contactId, $this->tenantId]);
            $contactId = (string) ($st->fetchColumn() ?: '');
        }
        try {
            $this->db->prepare('UPDATE patients SET referral_source_id = ?, referral_contact_id = ? WHERE id = ? AND tenant_id = ?')
                ->execute([$sourceId !== '' ? $sourceId : null, $contactId !== '' ? $contactId : null, $patientId, $this->tenantId]);
        } catch (\Throwable $e) {
            // The migration has not run yet: registration and editing must still work.
            error_log('[referral] could not save referred-by: ' . $e->getMessage());
        }
    }

    /**
     * Patients registered between two dates (inclusive), by source.
     *
     * @return array{summary: array<int, array{source: string, patients: int}>, total: int, rows: array<int, array<string, string>>}
     */
    public function report(string $from, string $to, ?string $sourceId = null): array
    {
        $sql = "SELECT p.id, p.mrn, p.first_name, p.last_name, p.registration_date, p.referral_source_id,
                       s.name AS source_name, c.name AS contact_name
                  FROM patients p
             LEFT JOIN referral_sources s ON s.id = p.referral_source_id AND s.tenant_id = p.tenant_id
             LEFT JOIN contacts c ON c.id = p.referral_contact_id AND c.tenant_id = p.tenant_id
                 WHERE p.tenant_id = ? AND p.registration_date >= ? AND p.registration_date <= ?";
        $args = [$this->tenantId, $from, $to];
        if ($sourceId !== null && $sourceId !== '') {
            $sql .= ' AND p.referral_source_id = ?';
            $args[] = $sourceId;
        }
        $sql .= ' ORDER BY p.registration_date ASC, p.last_name ASC, p.first_name ASC';
        $st = $this->db->prepare($sql);
        $st->execute($args);

        $counts = [];
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $source = (string) ($r['source_name'] ?? '') !== '' ? (string) $r['source_name'] : self::NOT_RECORDED;
            $counts[$source] = ($counts[$source] ?? 0) + 1;
            $rows[] = [
                'patient' => trim($r['first_name'] . ' ' . $r['last_name']),
                'mrn' => (string) $r['mrn'],
                'patient_id' => (string) $r['id'],
                'registered' => (string) $r['registration_date'],
                'source' => $source,
                'contact' => (string) ($r['contact_name'] ?? ''),
            ];
        }
        arsort($counts);
        $summary = [];
        foreach ($counts as $source => $n) {
            $summary[] = ['source' => (string) $source, 'patients' => $n];
        }
        return ['summary' => $summary, 'total' => count($rows), 'rows' => $rows];
    }

    /**
     * The report's date range from request values: valid Y-m-d dates only,
     * this month so far when nothing usable is given, and in order.
     *
     * @return array{0: string, 1: string}
     */
    public static function dateRange($from, $to): array
    {
        $ok = static function ($v): ?string {
            $v = trim((string) $v);
            $d = \DateTime::createFromFormat('Y-m-d', $v);
            return ($d && $d->format('Y-m-d') === $v) ? $v : null;
        };
        $to = $ok($to) ?? date('Y-m-d');
        $from = $ok($from) ?? date('Y-m-01', strtotime($to));
        return $from <= $to ? [$from, $to] : [$to, $from];
    }

    /** One CSV cell, safe to open in a spreadsheet: values that would run as a formula are made plain text. */
    public static function csvCell($value): string
    {
        $v = (string) $value;
        if ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false) {
            return "'" . $v;
        }
        return $v;
    }
}
