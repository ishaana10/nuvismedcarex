<?php
declare(strict_types=1);

namespace ClinicFlow\Services;

use PDO;
use ClinicFlow\Utils\Uuid;

/**
 * The clinic's library of clinical note templates: starting text for the
 * Subjective, Objective and Plan boxes, with optional hints for the assessment.
 *
 * Templates are clinic wording, not patient data, so they are stored as plain
 * text. They are archived rather than deleted, so a clinic that retires the
 * starter set does not get it back.
 */
final class NoteTemplates
{
    public const MAX_TEMPLATES = 100;

    private PDO $db;
    private string $tenantId;

    public function __construct(PDO $db, ?string $tenantId = null)
    {
        $this->db = $db;
        $this->tenantId = $tenantId ?? \ClinicFlow\Shared\TenantContext::getTenantId();
    }

    public static function isAvailable(PDO $db): bool
    {
        static $cache = [];
        $key = spl_object_id($db);
        if (isset($cache[$key])) {
            return $cache[$key];
        }
        try {
            $db->query("SELECT 1 FROM note_templates LIMIT 1");
            return $cache[$key] = true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** @return array<string, array{0:string,1:array}> */
    public static function starters(): array
    {
        return [
            'general' => ['General consultation', [
                'appointment_type' => 'Consultation',
                'subjective' => "Presenting complaint:\nOnset and duration:\nAssociated symptoms:\nRelevant history, medicines and allergies:",
                'objective' => "General appearance:\nExamination findings:\nInvestigations done:",
                'plan' => "Treatment given or prescribed:\nAdvice to patient:\nReview when / return if worse:",
                'assessment_hints' => 'Working diagnosis and any other problems found.',
            ]],
            'followup' => ['Follow-up', [
                'appointment_type' => 'Follow-up',
                'subjective' => "Reason for follow-up:\nProgress since last visit:\nTaking medicines as advised (yes/no):\nNew symptoms or side effects:",
                'objective' => "Examination today compared with last visit:\nResults reviewed:",
                'plan' => "Continue / change treatment:\nFurther tests:\nNext review date:",
                'assessment_hints' => 'Improving, unchanged or worse since the last visit.',
            ]],
            'antenatal' => ['Antenatal check', [
                'appointment_type' => 'Antenatal',
                'subjective' => "Weeks pregnant / LMP and EDD:\nFetal movements:\nBleeding, leakage, pain, headache or swelling:\nPrevious pregnancies and any problems:",
                'objective' => "BP:\nWeight:\nUrine (protein / sugar):\nFundal height:\nFetal heart rate and lie:",
                'plan' => "Supplements and medicines:\nBlood tests or scan due:\nWarning signs explained:\nNext antenatal visit:",
                'assessment_hints' => 'Gestation, and any risk factors found today.',
            ]],
            'wound' => ['Wound review', [
                'appointment_type' => 'Follow-up',
                'subjective' => "How and when the wound happened:\nPain, discharge or fever:\nTetanus status:",
                'objective' => "Site and size:\nWound bed (clean, slough, granulation):\nSigns of infection (redness, warmth, pus, smell):\nDressing found:",
                'plan' => "Cleaning and dressing applied:\nAntibiotics or pain relief:\nDressing change due:\nReturn if redness spreads, fever or pus:",
                'assessment_hints' => 'Healing well, infected, or needs a surgical opinion.',
            ]],
        ];
    }

    /** Put the four starter templates in place the first time this clinic has none at all. */
    public function ensureStarters(): void
    {
        if (!self::isAvailable($this->db)) {
            return;
        }
        $st = $this->db->prepare("SELECT COUNT(*) FROM note_templates WHERE tenant_id = :tid");
        $st->execute(['tid' => $this->tenantId]);
        if ((int) $st->fetchColumn() > 0) {
            return;
        }
        $order = 0;
        foreach (self::starters() as [$name, $fields]) {
            $this->save(['name' => $name, 'sort_order' => $order += 10] + $fields);
        }
    }

    /** @return array<int, array> templates in display order; archived ones only when asked */
    public function all(bool $activeOnly = true): array
    {
        if (!self::isAvailable($this->db)) {
            return [];
        }
        $sql = "SELECT * FROM note_templates WHERE tenant_id = :tid"
            . ($activeOnly ? " AND is_active = 1" : '')
            . " ORDER BY sort_order ASC, name ASC";
        $st = $this->db->prepare($sql);
        $st->execute(['tid' => $this->tenantId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function find(string $id): ?array
    {
        if ($id === '' || !self::isAvailable($this->db)) {
            return null;
        }
        $st = $this->db->prepare("SELECT * FROM note_templates WHERE id = :id AND tenant_id = :tid");
        $st->execute(['id' => $id, 'tid' => $this->tenantId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Clean posted values. Returns null when there is no usable name. */
    public static function sanitise(array $in): ?array
    {
        $cut = static fn($v, int $max) => mb_substr(trim((string) ($v ?? '')), 0, $max);
        $name = $cut($in['name'] ?? '', 160);
        if ($name === '') {
            return null;
        }
        return [
            'name' => $name,
            'appointment_type' => $cut($in['appointment_type'] ?? '', 80),
            'subjective' => $cut($in['subjective'] ?? '', 5000),
            'objective' => $cut($in['objective'] ?? '', 5000),
            'plan' => $cut($in['plan'] ?? '', 5000),
            'assessment_hints' => $cut($in['assessment_hints'] ?? '', 1000),
        ];
    }

    /** Insert, or update when $id names one of this clinic's templates. @return string the template id */
    public function save(array $clean, ?string $id = null): string
    {
        $sort = (int) ($clean['sort_order'] ?? 0);
        $clean = self::sanitise($clean) ?? throw new \InvalidArgumentException('A template needs a name.');
        $cols = ['name' => $clean['name'], 'appointment_type' => $clean['appointment_type'] ?: null,
            'subjective' => $clean['subjective'], 'objective' => $clean['objective'], 'plan' => $clean['plan'],
            'assessment_hints' => $clean['assessment_hints']];

        if ($id !== null && $this->find($id)) {
            $st = $this->db->prepare(
                "UPDATE note_templates SET name = :name, appointment_type = :appointment_type, subjective = :subjective, objective = :objective,
                 plan = :plan, assessment_hints = :assessment_hints, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND tenant_id = :tid"
            );
            $st->execute($cols + ['id' => $id, 'tid' => $this->tenantId]);
            return $id;
        }

        $count = $this->db->prepare("SELECT COUNT(*) FROM note_templates WHERE tenant_id = :tid");
        $count->execute(['tid' => $this->tenantId]);
        if ((int) $count->fetchColumn() >= self::MAX_TEMPLATES) {
            throw new \InvalidArgumentException('This clinic already has the maximum number of templates. Archive some first.');
        }
        $newId = Uuid::uuidv7();
        $st = $this->db->prepare(
            "INSERT INTO note_templates (id, tenant_id, name, appointment_type, subjective, objective, plan, assessment_hints, is_active, sort_order)
             VALUES (:id, :tid, :name, :appointment_type, :subjective, :objective, :plan, :assessment_hints, 1, :sort)"
        );
        $st->execute($cols + ['id' => $newId, 'tid' => $this->tenantId, 'sort' => $sort ?: 1000]);
        return $newId;
    }

    public function archive(string $id): void { $this->setActive($id, 0); }

    public function restore(string $id): void { $this->setActive($id, 1); }

    private function setActive(string $id, int $on): void
    {
        $st = $this->db->prepare("UPDATE note_templates SET is_active = :on, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND tenant_id = :tid");
        $st->execute(['on' => $on, 'id' => $id, 'tid' => $this->tenantId]);
    }
}
