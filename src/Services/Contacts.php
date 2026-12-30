<?php
declare(strict_types=1);

namespace ClinicFlow\Services;

use ClinicFlow\Utils\Uuid;
use PDO;

/**
 * The clinic's directory of outside people and organisations: the doctors who
 * refer patients, specialists, hospitals, labs and employers. Every query is
 * scoped to the clinic. Contacts are archived, never deleted, so a letter or
 * a patient that points at one keeps working.
 */
final class Contacts
{
    public const TYPES = ['Referrer', 'Specialist', 'Hospital', 'Lab', 'Employer', 'Other'];

    private PDO $db;
    private string $tenantId;

    public function __construct(PDO $db, string $tenantId)
    {
        $this->db = $db;
        $this->tenantId = $tenantId;
    }

    /** Trim, cap lengths and fall back to a known type. */
    public static function clean(array $in): array
    {
        $s = static fn(string $k, int $max): string => mb_substr(trim((string) ($in[$k] ?? '')), 0, $max);
        $type = trim((string) ($in['type'] ?? ''));
        return [
            'name'         => $s('name', 255),
            'type'         => in_array($type, self::TYPES, true) ? $type : 'Other',
            'organisation' => $s('organisation', 255),
            'phone'        => $s('phone', 60),
            'email'        => $s('email', 255),
            'address'      => $s('address', 1000),
            'notes'        => $s('notes', 2000),
        ];
    }

    /** A plain-English problem with the input, or null when it can be saved. */
    public function validate(array $in): ?string
    {
        $c = self::clean($in);
        if ($c['name'] === '') {
            return 'Enter a name for the contact.';
        }
        if ($c['email'] !== '' && !filter_var($c['email'], FILTER_VALIDATE_EMAIL)) {
            return 'That email address does not look right.';
        }
        return null;
    }

    /** Create (id null) or update a contact; returns the id, or null if it is not this clinic's. */
    public function save(?string $id, array $in): ?string
    {
        $c = self::clean($in);
        if ($c['name'] === '') {
            return null;
        }
        if ($id === null || $id === '') {
            $id = Uuid::uuidv7();
            $this->db->prepare(
                'INSERT INTO contacts (id, tenant_id, name, type, organisation, phone, email, address, notes, is_archived)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 0)'
            )->execute([$id, $this->tenantId, $c['name'], $c['type'], $c['organisation'], $c['phone'], $c['email'], $c['address'], $c['notes']]);
            return $id;
        }
        if ($this->find($id) === null) {
            return null; // not this clinic's contact
        }
        $st = $this->db->prepare(
            'UPDATE contacts SET name = ?, type = ?, organisation = ?, phone = ?, email = ?, address = ?, notes = ?, updated_at = CURRENT_TIMESTAMP
              WHERE id = ? AND tenant_id = ?'
        );
        $st->execute([$c['name'], $c['type'], $c['organisation'], $c['phone'], $c['email'], $c['address'], $c['notes'], $id, $this->tenantId]);
        return $id;
    }

    public function setArchived(string $id, bool $archived): void
    {
        $this->db->prepare('UPDATE contacts SET is_archived = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND tenant_id = ?')
            ->execute([$archived ? 1 : 0, $id, $this->tenantId]);
    }

    public function find(string $id): ?array
    {
        $st = $this->db->prepare('SELECT * FROM contacts WHERE id = ? AND tenant_id = ? LIMIT 1');
        $st->execute([$id, $this->tenantId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ? self::shape($row) : null;
    }

    /** @return array<int, array<string, mixed>> */
    public function all(string $search = '', string $type = '', bool $includeArchived = false): array
    {
        $sql = 'SELECT * FROM contacts WHERE tenant_id = ?';
        $args = [$this->tenantId];
        if (!$includeArchived) {
            $sql .= ' AND is_archived = 0';
        }
        if ($type !== '' && in_array($type, self::TYPES, true)) {
            $sql .= ' AND type = ?';
            $args[] = $type;
        }
        $search = trim($search);
        if ($search !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
            $sql .= " AND (name LIKE ? ESCAPE '\\' OR organisation LIKE ? ESCAPE '\\' OR phone LIKE ? ESCAPE '\\' OR email LIKE ? ESCAPE '\\')";
            array_push($args, $like, $like, $like, $like);
        }
        $sql .= ' ORDER BY is_archived ASC, name ASC LIMIT 500';
        $st = $this->db->prepare($sql);
        $st->execute($args);
        return array_map([self::class, 'shape'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    private static function shape(array $row): array
    {
        $row['is_archived'] = !empty($row['is_archived']);
        foreach (['organisation', 'phone', 'email', 'address', 'notes'] as $k) {
            $row[$k] = (string) ($row[$k] ?? '');
        }
        return $row;
    }
}
