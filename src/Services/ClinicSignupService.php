<?php

namespace ClinicFlow\Services;

use PDO;

/**
 * A clinic registering itself from the public sign-up page: creates the clinic on the chosen plan and
 * its first administrator, emails the owners and the clinic (email confirmation link), and raises the
 * first invoice in NuvisERPX so the clinic receives it automatically.
 */
class ClinicSignupService
{
    public function __construct(
        private PDO $db,
        private PlanService $plans,
        private TenantNotificationService $notify,
        private NuvisErpService $erp
    ) {
    }

    /**
     * @param array<string,mixed> $in clinic_name, contact_name, email, phone, address, password, plan, cycle
     * @return array{ok:bool, errors?:array<string,string>, tenant_id?:string, message:string}
     */
    public function register(array $in, string $baseUrl): array
    {
        $name = trim((string) ($in['clinic_name'] ?? ''));
        $contact = trim((string) ($in['contact_name'] ?? ''));
        $email = strtolower(trim((string) ($in['email'] ?? '')));
        $phone = trim((string) ($in['phone'] ?? ''));
        $address = trim((string) ($in['address'] ?? ''));
        $password = (string) ($in['password'] ?? '');
        $planCode = strtolower(trim((string) ($in['plan'] ?? '')));
        $cycle = in_array(strtolower((string) ($in['cycle'] ?? '')), ['yearly', 'annual'], true) ? 'yearly' : 'monthly';

        $errors = [];
        if ($name === '' || mb_strlen($name) > 120) { $errors['clinic_name'] = 'Enter the clinic name.'; }
        if ($contact === '' || mb_strlen($contact) > 100) { $errors['contact_name'] = 'Enter the name of the person registering.'; }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 150) { $errors['email'] = 'Enter a valid email address.'; }
        if (mb_strlen($phone) > 40) { $errors['phone'] = 'That phone number is too long.'; }
        if (mb_strlen($address) > 255) { $errors['address'] = 'That address is too long.'; }
        if (function_exists('nxPasswordProblem') && ($problem = nxPasswordProblem($password)) !== null) { $errors['password'] = $problem; }
        $plan = $this->plans->find($planCode);
        if ($plan === null || (int) $plan['active'] !== 1 || (int) $plan['is_public'] !== 1) { $errors['plan'] = 'Choose one of the plans shown.'; }
        if ($errors === [] && $this->emailTaken($email)) {
            $errors['email'] = 'That email address already has an account. Sign in instead, or use another address.';
        }
        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors, 'message' => 'Please check the highlighted details.'];
        }

        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
        $slug = substr($slug !== '' ? $slug : 'clinic', 0, 30);
        $tenantId = 'clinic-' . $slug . '-' . bin2hex(random_bytes(3));
        $code = strtoupper(substr($slug, 0, 12)) . '-' . strtoupper(bin2hex(random_bytes(2)));

        try {
            (new TenantService($this->db))->saveTenant([
                'id' => $tenantId, 'name' => $name, 'code' => $code, 'status' => 'active', 'plan' => $plan['code'],
                'address' => $address, 'phone' => $phone, 'email' => $email, 'billing_email' => $email,
                'storage_limit_mb' => (int) $plan['storage_limit_mb'], 'billing_cycle' => $cycle,
                'currency' => $plan['currency'], 'plan_price' => $this->plans->priceFor($plan, $cycle),
                'subscription_status' => 'active',
            ]);
            $this->plans->applyToTenant($tenantId, $plan['code'], $cycle);
            // Nobody from this clinic can sign in until its email address is confirmed.
            $this->db->prepare("UPDATE tenants SET email_verification_required = 1 WHERE id = ?")->execute([$tenantId]);
            $this->db->prepare("INSERT INTO doctors (id, tenant_id, name, specialty, email, password_hash, role, color, dot_color_class) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute(['doc-' . bin2hex(random_bytes(6)), $tenantId, $contact, 'Clinic administrator', $email, password_hash($password, PASSWORD_DEFAULT), 'Administrator', '#3B82F6', 'bg-blue-500']);
        } catch (\Throwable $e) {
            // Leave nothing half-made behind.
            try { $this->db->prepare("DELETE FROM doctors WHERE tenant_id = ?")->execute([$tenantId]); } catch (\Throwable $x) {}
            try { $this->db->prepare("DELETE FROM tenants WHERE id = ?")->execute([$tenantId]); } catch (\Throwable $x) {}
            error_log('[signup] ' . $e->getMessage());
            return ['ok' => false, 'message' => 'We could not create the clinic just now. Please try again in a few minutes.'];
        }

        // Everything below is best-effort: the clinic exists, so a mail or ERP hiccup never undoes it.
        $erpNote = '';
        try {
            $owners = $this->ownerEmails();
            $this->notify->clinicRegistered(
                ['id' => $tenantId, 'name' => $name, 'code' => $code, 'plan' => $plan['code'], 'email' => $email],
                'self-registration by ' . $contact, $owners, $baseUrl
            );
        } catch (\Throwable $e) { error_log('[signup] notify: ' . $e->getMessage()); }
        try {
            $r = $this->erp->onClinicRegistered($tenantId, 'unpaid');
            $erpNote = $r['message'];
        } catch (\Throwable $e) { error_log('[signup] erp: ' . $e->getMessage()); }

        return ['ok' => true, 'tenant_id' => $tenantId, 'message' => 'Your clinic is registered.', 'erp' => $erpNote];
    }

    private function emailTaken(string $email): bool
    {
        $s = $this->db->prepare("SELECT 1 FROM doctors WHERE LOWER(email) = ? LIMIT 1");
        $s->execute([$email]);
        return (bool) $s->fetchColumn();
    }

    /** Platform owners to tell: active Developer accounts plus the monitoring recipients. @return list<string> */
    private function ownerEmails(): array
    {
        $out = [];
        try {
            foreach ($this->db->query("SELECT email FROM doctors WHERE role = 'Developer' AND is_active = 1")->fetchAll(PDO::FETCH_COLUMN) as $e) { $out[] = (string) $e; }
        } catch (\Throwable $e) {}
        try {
            $mon = (new MonitoringService($this->db))->settings();
            foreach (preg_split('/[,;\s]+/', (string) ($mon['monitor_recipients'] ?? '')) ?: [] as $m) { $out[] = $m; }
        } catch (\Throwable $e) {}
        return $out;
    }
}
