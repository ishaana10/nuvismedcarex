<?php
declare(strict_types=1);

namespace ClinicFlow\Services;

use ClinicFlow\Utils\Uuid;
use PDO;

/**
 * A clinic's letter templates, the {{merge fields}} they use, and how letter
 * text is shown.
 *
 * Letter text is plain text. The only formatting is **bold**, *italic*,
 * "- " bullet lines and blank lines between paragraphs. Everything is HTML
 * escaped before that formatting is applied, so no tag typed or merged into a
 * letter can ever run or style anything.
 */
final class LetterTemplates
{
    /** merge field => what it means (shown to whoever edits a template) */
    public const FIELDS = [
        'patient_name' => 'Patient full name',
        'dob'          => 'Patient date of birth',
        'mrn'          => 'Patient number (MRN)',
        'doctor_name'  => 'Writing doctor',
        'clinic_name'  => 'Clinic name',
        'date'         => "Today's date",
        'contact_name' => 'Contact the letter is addressed to',
    ];

    private PDO $db;
    private string $tenantId;

    public function __construct(PDO $db, string $tenantId)
    {
        $this->db = $db;
        $this->tenantId = $tenantId;
    }

    public static function starters(): array
    {
        return [
            ['name' => 'Referral letter', 'subject' => 'Referral: {{patient_name}}',
             'body' => "Dear {{contact_name}},\n\nThank you for seeing {{patient_name}} (date of birth {{dob}}, patient number {{mrn}}).\n\nReason for referral:\n\nRelevant history and treatment so far:\n\nPlease advise on further assessment and management. I am happy to be contacted at {{clinic_name}} if you need more information.\n\nYours sincerely,\n{{doctor_name}}\n{{clinic_name}}\n{{date}}"],
            ['name' => 'Sick / fitness letter', 'subject' => 'Sick / fitness letter: {{patient_name}}',
             'body' => "To whom it may concern,\n\nThis is to confirm that {{patient_name}} (date of birth {{dob}}) was seen at {{clinic_name}} on {{date}}.\n\nIn my opinion, the patient is:\n\n- Unfit for work or school from  to \n- Fit to return to work or school on \n\nAny restrictions or advice:\n\nYours faithfully,\n{{doctor_name}}\n{{clinic_name}}"],
            ['name' => 'Results letter', 'subject' => 'Your results: {{patient_name}}',
             'body' => "Dear {{patient_name}},\n\nThank you for visiting {{clinic_name}}. Your test results are ready.\n\nResults:\n\nWhat this means:\n\nNext steps:\n\nPlease contact the clinic if you have any questions.\n\nKind regards,\n{{doctor_name}}\n{{clinic_name}}\n{{date}}"],
            ['name' => 'Discharge summary', 'subject' => 'Discharge summary: {{patient_name}}',
             'body' => "DISCHARGE SUMMARY\n\nPatient: {{patient_name}}\nDate of birth: {{dob}}\nPatient number: {{mrn}}\nDate: {{date}}\n\n**Diagnosis**\n\n**Treatment given**\n\n**Medicines on discharge**\n\n**Follow-up and advice**\n\nCopy to: {{contact_name}}\n\n{{doctor_name}}\n{{clinic_name}}"],
        ];
    }

    /** Add the starter templates the first time a clinic looks (only when it has none at all). */
    private function ensureStarters(): void
    {
        $st = $this->db->prepare('SELECT COUNT(*) FROM letter_templates WHERE tenant_id = ?');
        $st->execute([$this->tenantId]);
        if ((int) $st->fetchColumn() > 0) {
            return;
        }
        $ins = $this->db->prepare('INSERT INTO letter_templates (id, tenant_id, name, subject, body, sort_order, is_active) VALUES (?, ?, ?, ?, ?, ?, 1)');
        foreach (self::starters() as $i => $t) {
            $ins->execute([Uuid::uuidv7(), $this->tenantId, $t['name'], $t['subject'], $t['body'], ($i + 1) * 10]);
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function all(bool $activeOnly = false): array
    {
        $this->ensureStarters();
        $st = $this->db->prepare('SELECT * FROM letter_templates WHERE tenant_id = ?' . ($activeOnly ? ' AND is_active = 1' : '') . ' ORDER BY sort_order ASC, name ASC');
        $st->execute([$this->tenantId]);
        return array_map([self::class, 'shape'], $st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    public function find(string $id): ?array
    {
        $st = $this->db->prepare('SELECT * FROM letter_templates WHERE id = ? AND tenant_id = ? LIMIT 1');
        $st->execute([$id, $this->tenantId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ? self::shape($row) : null;
    }

    /** Create (id null) or update a template; null when blank or not this clinic's. */
    public function save(?string $id, array $in): ?string
    {
        $name = mb_substr(trim((string) ($in['name'] ?? '')), 0, 160);
        $subject = mb_substr(trim((string) ($in['subject'] ?? '')), 0, 255);
        $body = self::normalise((string) ($in['body'] ?? ''), 20000);
        if ($name === '') {
            return null;
        }
        if ($id === null || $id === '') {
            $this->ensureStarters();
            $st = $this->db->prepare('SELECT COALESCE(MAX(sort_order), 0) FROM letter_templates WHERE tenant_id = ?');
            $st->execute([$this->tenantId]);
            $id = Uuid::uuidv7();
            $this->db->prepare('INSERT INTO letter_templates (id, tenant_id, name, subject, body, sort_order, is_active) VALUES (?, ?, ?, ?, ?, ?, 1)')
                ->execute([$id, $this->tenantId, $name, $subject, $body, (int) $st->fetchColumn() + 10]);
            return $id;
        }
        if ($this->find($id) === null) {
            return null;
        }
        $this->db->prepare('UPDATE letter_templates SET name = ?, subject = ?, body = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND tenant_id = ?')
            ->execute([$name, $subject, $body, $id, $this->tenantId]);
        return $id;
    }

    public function setActive(string $id, bool $active): void
    {
        $this->db->prepare('UPDATE letter_templates SET is_active = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND tenant_id = ?')
            ->execute([$active ? 1 : 0, $id, $this->tenantId]);
    }

    private static function shape(array $row): array
    {
        $row['is_active'] = !empty($row['is_active']);
        $row['subject'] = (string) ($row['subject'] ?? '');
        $row['body'] = (string) ($row['body'] ?? '');
        return $row;
    }

    /** Unix line endings, no control characters, capped length. */
    public static function normalise(string $text, int $max = 20000): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[^\P{C}\n\t]/u', '', $text) ?? '';
        return mb_substr(trim($text), 0, $max);
    }

    /** @return string[] the known and unknown {{fields}} a text uses */
    public static function fieldsUsed(string $text): array
    {
        preg_match_all('/\{\{\s*([a-z_]+)\s*\}\}/', $text, $m);
        return array_values(array_unique($m[1]));
    }

    /**
     * Fill the {{fields}} of a template. Values are made plain: no formatting
     * marks, no braces (so a value cannot name another field), one line.
     * Unknown fields are left as typed so the writer sees them.
     *
     * @param array<string, string> $values
     */
    public static function merge(string $text, array $values): string
    {
        return (string) preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', static function (array $m) use ($values): string {
            $key = $m[1];
            if (!array_key_exists($key, self::FIELDS)) {
                return $m[0];
            }
            $v = (string) ($values[$key] ?? '');
            $v = str_replace(['*', '{', '}'], '', $v);
            return trim((string) preg_replace('/\s+/', ' ', $v));
        }, $text);
    }

    /** Letter text as safe HTML: paragraphs, line breaks, bullets, bold and italic only. */
    public static function toHtml(string $text): string
    {
        $inline = static function (string $line): string {
            $h = htmlspecialchars($line, ENT_QUOTES, 'UTF-8');
            $h = preg_replace('/\*\*(?=\S)(.+?)(?<=\S)\*\*/', '<strong>$1</strong>', $h) ?? $h;
            $h = preg_replace('/(?<![*\w])\*(?=\S)([^*]+?)(?<=\S)\*(?![*\w])/', '<em>$1</em>', $h) ?? $h;
            return $h;
        };
        $out = '';
        foreach (preg_split('/\n{2,}/', self::normalise($text, 40000)) ?: [] as $block) {
            $lines = explode("\n", $block);
            $isList = count($lines) > 0;
            foreach ($lines as $l) {
                $isList = $isList && preg_match('/^\s*-\s+\S/', $l) === 1;
            }
            if ($isList) {
                $out .= '<ul>';
                foreach ($lines as $l) {
                    $out .= '<li>' . $inline(preg_replace('/^\s*-\s+/', '', $l) ?? $l) . '</li>';
                }
                $out .= '</ul>';
            } elseif (trim($block) !== '') {
                $out .= '<p>' . implode('<br>', array_map($inline, $lines)) . '</p>';
            }
        }
        return $out;
    }
}
