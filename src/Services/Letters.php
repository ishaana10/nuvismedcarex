<?php
declare(strict_types=1);

namespace ClinicFlow\Services;

use ClinicFlow\Utils\Uuid;
use PDO;

/** Letters written from a patient's chart, kept on the patient's record. */
final class Letters
{
    private PDO $db;
    private string $tenantId;

    public function __construct(PDO $db, string $tenantId)
    {
        $this->db = $db;
        $this->tenantId = $tenantId;
    }

    /**
     * The values for every merge field, in the order of LetterTemplates::FIELDS.
     *
     * @param array<string, mixed>      $patient patient row
     * @param array<string, mixed>|null $doctor
     * @param array<string, mixed>|null $contact
     * @return array<string, string>
     */
    public static function mergeValues(array $patient, ?array $doctor, string $clinicName, ?array $contact, \DateTimeInterface $today): array
    {
        $fmt = static function ($d): string {
            $t = $d ? strtotime((string) $d) : false;
            return $t ? date('d M Y', $t) : '';
        };
        return [
            'patient_name' => trim((string) ($patient['first_name'] ?? '') . ' ' . (string) ($patient['last_name'] ?? '')),
            'dob'          => $fmt($patient['dob'] ?? ''),
            'mrn'          => (string) ($patient['mrn'] ?? ''),
            'doctor_name'  => (string) ($doctor['name'] ?? ''),
            'clinic_name'  => $clinicName,
            'date'         => $today->format('d M Y'),
            'contact_name' => (string) ($contact['name'] ?? ''),
        ];
    }

    /**
     * Save a letter on a patient's record (new when $id is null, else an edit).
     * Null when the patient, or the letter being edited, is not this clinic's.
     *
     * @param array{subject?: string, body?: string, template_id?: ?string, contact_id?: ?string} $data
     * @param array{id?: ?string, name?: ?string} $doctor who is writing it
     */
    public function save(?string $id, string $patientId, array $data, array $doctor): ?string
    {
        $own = $this->db->prepare('SELECT id FROM patients WHERE id = ? AND tenant_id = ? LIMIT 1');
        $own->execute([$patientId, $this->tenantId]);
        if (!$own->fetchColumn()) {
            return null;
        }
        $subject = mb_substr(trim((string) ($data['subject'] ?? '')), 0, 255);
        $body = LetterTemplates::normalise((string) ($data['body'] ?? ''), 20000);
        if ($body === '') {
            return null;
        }
        $templateId = $this->ownedId('letter_templates', $data['template_id'] ?? null);
        $contactId = $this->ownedId('contacts', $data['contact_id'] ?? null);
        $doctorId = ($doctor['id'] ?? '') !== '' ? (string) $doctor['id'] : null;
        $doctorName = mb_substr(trim((string) ($doctor['name'] ?? '')), 0, 255);

        if ($id === null || $id === '') {
            $id = Uuid::uuidv7();
            $this->db->prepare(
                'INSERT INTO letters (id, tenant_id, patient_id, template_id, contact_id, subject, body, doctor_id, doctor_name, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$id, $this->tenantId, $patientId, $templateId, $contactId, $subject, $body, $doctorId, $doctorName, date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
            return $id;
        }
        $existing = $this->find($id);
        if ($existing === null || $existing['patient_id'] !== $patientId) {
            return null;
        }
        // The author stays the doctor who first wrote it; edits change the text and addressee.
        $this->db->prepare('UPDATE letters SET contact_id = ?, subject = ?, body = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND tenant_id = ? AND patient_id = ?')
            ->execute([$contactId, $subject, $body, $id, $this->tenantId, $patientId]);
        return $id;
    }

    public function find(string $id): ?array
    {
        $st = $this->db->prepare('SELECT * FROM letters WHERE id = ? AND tenant_id = ? LIMIT 1');
        $st->execute([$id, $this->tenantId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** @return array<int, array<string, mixed>> newest first, with the addressee's name */
    public function forPatient(string $patientId): array
    {
        $st = $this->db->prepare(
            'SELECT l.*, c.name AS contact_name
               FROM letters l
          LEFT JOIN contacts c ON c.id = l.contact_id AND c.tenant_id = l.tenant_id
              WHERE l.tenant_id = ? AND l.patient_id = ?
           ORDER BY l.created_at DESC, l.id DESC'
        );
        $st->execute([$this->tenantId, $patientId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function markEmailed(string $id): void
    {
        $this->db->prepare('UPDATE letters SET emailed_at = ? WHERE id = ? AND tenant_id = ?')
            ->execute([date('Y-m-d H:i:s'), $id, $this->tenantId]);
    }

    /** The id back if it names a row of this clinic in $table, else null. */
    private function ownedId(string $table, $id): ?string
    {
        $id = trim((string) $id);
        if ($id === '' || !in_array($table, ['letter_templates', 'contacts'], true)) {
            return null;
        }
        $st = $this->db->prepare("SELECT id FROM {$table} WHERE id = ? AND tenant_id = ? LIMIT 1");
        $st->execute([$id, $this->tenantId]);
        return $st->fetchColumn() ? $id : null;
    }
}
