<?php

namespace ClinicFlow\Services;

use PDO;

/**
 * Subscription plans. A plan sets the price (monthly or yearly), how many staff accounts and how
 * much storage a clinic gets, and which optional areas of the app are included.
 *
 * The always-on areas (patients, appointments, clinic settings, staff and access) belong to every
 * plan. A plan with no modules saved includes every optional area.
 */
class PlanService
{
    /** Areas a plan can include or leave out. Everything else is always available. */
    public const OPTIONAL_MODULES = ['charts', 'encounters', 'billing', 'inventory', 'documents', 'legacy_records'];

    private PDO $db;
    /** @var array<string,?array> */
    private array $cache = [];

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /** @return list<array<string,mixed>> */
    public function all(bool $onlyPublic = false): array
    {
        try {
            $sql = "SELECT * FROM plans" . ($onlyPublic ? " WHERE active = 1 AND is_public = 1" : "") . " ORDER BY sort_order, name";
            $rows = $this->db->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            return [];
        }
        return array_map([$this, 'shape'], $rows);
    }

    public function find(string $code): ?array
    {
        $code = strtolower(trim($code));
        if (!array_key_exists($code, $this->cache)) {
            try {
                $s = $this->db->prepare("SELECT * FROM plans WHERE code = ? LIMIT 1");
                $s->execute([$code]);
                $r = $s->fetch(PDO::FETCH_ASSOC);
                $this->cache[$code] = $r ? $this->shape($r) : null;
            } catch (\Throwable $e) {
                $this->cache[$code] = null;
            }
        }
        return $this->cache[$code];
    }

    /**
     * Optional areas this plan includes, or null when there is no limit (unknown plan, or none chosen).
     * @return list<string>|null
     */
    public function includedModules(string $planCode): ?array
    {
        $p = $this->find($planCode);
        return $p === null || $p['modules'] === null ? null : $p['modules'];
    }

    /** True when the plan leaves this optional area out. Always-on areas are never excluded. */
    public function excludes(string $planCode, string $module): bool
    {
        if (!in_array($module, self::OPTIONAL_MODULES, true)) {
            return false;
        }
        $inc = $this->includedModules($planCode);
        return $inc !== null && !in_array($module, $inc, true);
    }

    /** 0 means no limit. */
    public function maxUsers(string $planCode): int
    {
        $p = $this->find($planCode);
        return $p === null ? 0 : (int) $p['max_users'];
    }

    /** True when the clinic's plan has no room for one more active staff account (ignoring $excludeId, who is being changed). */
    public function staffCapReached(string $tenantId, ?string $excludeId = null): bool
    {
        try {
            $st = $this->db->prepare("SELECT plan FROM tenants WHERE id = ?");
            $st->execute([$tenantId]);
            $cap = $this->maxUsers((string) $st->fetchColumn());
            if ($cap <= 0) {
                return false;
            }
            $cnt = $this->db->prepare("SELECT COUNT(*) FROM doctors WHERE tenant_id = ? AND is_active = 1 AND id <> ?");
            $cnt->execute([$tenantId, (string) $excludeId]);
            return (int) $cnt->fetchColumn() >= $cap;
        } catch (\PDOException $e) {
            return false;
        }
    }

    public function priceFor(array $plan, string $cycle): float
    {
        $cycle = strtolower($cycle);
        if (in_array($cycle, ['yearly', 'annual', 'annually'], true)) {
            return (float) $plan['price_yearly'] > 0 ? (float) $plan['price_yearly'] : round((float) $plan['price_monthly'] * 12, 2);
        }
        return (float) $plan['price_monthly'];
    }

    /** Validate and store a plan. Returns [ok, message]. */
    public function save(array $in): array
    {
        $code = strtolower(trim((string) ($in['code'] ?? '')));
        if (!preg_match('/^[a-z0-9][a-z0-9_-]{1,39}$/', $code)) {
            return [false, 'The plan code needs 2 to 40 letters, numbers, dashes or underscores.'];
        }
        $name = trim((string) ($in['name'] ?? ''));
        if ($name === '') {
            return [false, 'The plan needs a name.'];
        }
        $monthly = max(0, round((float) ($in['price_monthly'] ?? 0), 2));
        $yearly = max(0, round((float) ($in['price_yearly'] ?? 0), 2));
        $modules = array_values(array_intersect(self::OPTIONAL_MODULES, array_map('strval', (array) ($in['modules'] ?? []))));
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) ($in['highlights'] ?? '')) ?: [])));
        $row = [
            $name, mb_substr(trim((string) ($in['description'] ?? '')), 0, 255), $monthly, $yearly,
            preg_replace('/[^A-Z]/', '', strtoupper((string) ($in['currency'] ?? 'FJD'))) ?: 'FJD',
            max(0, (int) ($in['max_users'] ?? 0)), max(50, (int) ($in['storage_limit_mb'] ?? 500)),
            json_encode($modules), implode("\n", array_slice($lines, 0, 20)),
            (int) ($in['sort_order'] ?? 0), !empty($in['active']) ? 1 : 0, !empty($in['is_public']) ? 1 : 0,
        ];
        try {
            $exists = $this->find($code) !== null;
            if ($exists) {
                $this->db->prepare("UPDATE plans SET name=?, description=?, price_monthly=?, price_yearly=?, currency=?, max_users=?, storage_limit_mb=?, modules=?, highlights=?, sort_order=?, active=?, is_public=?, updated_at=CURRENT_TIMESTAMP WHERE code=?")
                    ->execute(array_merge($row, [$code]));
            } else {
                $this->db->prepare("INSERT INTO plans (name, description, price_monthly, price_yearly, currency, max_users, storage_limit_mb, modules, highlights, sort_order, active, is_public, code) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)")
                    ->execute(array_merge($row, [$code]));
            }
            unset($this->cache[$code]);
        } catch (\Throwable $e) {
            return [false, 'The plan could not be saved.'];
        }
        return [true, "Plan '{$name}' saved."];
    }

    /**
     * Put a clinic on a plan: sets its plan, price for the billing cycle, storage and currency.
     * Returns false for an unknown plan.
     */
    public function applyToTenant(string $tenantId, string $planCode, string $cycle = 'monthly'): bool
    {
        $p = $this->find($planCode);
        if ($p === null) {
            return false;
        }
        $cycle = in_array(strtolower($cycle), ['yearly', 'annual', 'annually'], true) ? 'yearly' : 'monthly';
        $this->db->prepare("UPDATE tenants SET plan = ?, plan_price = ?, billing_cycle = ?, currency = ?, storage_limit_mb = ? WHERE id = ?")
            ->execute([$p['code'], $this->priceFor($p, $cycle), $cycle, $p['currency'], (int) $p['storage_limit_mb'], $tenantId]);
        return true;
    }

    private function shape(array $r): array
    {
        $mods = $r['modules'] ?? null;
        $decoded = $mods === null || $mods === '' ? null : json_decode((string) $mods, true);
        // Nothing saved yet (null) means every optional area is included; a saved list, even an empty one, is exact.
        $r['modules'] = is_array($decoded) ? array_values(array_intersect(self::OPTIONAL_MODULES, $decoded)) : null;
        $r['highlights_list'] = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) ($r['highlights'] ?? '')) ?: [])));
        return $r;
    }
}
