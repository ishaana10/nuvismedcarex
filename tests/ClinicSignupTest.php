<?php

namespace ClinicFlow\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use ClinicFlow\Services\ClinicSignupService;
use ClinicFlow\Services\EmailService;
use ClinicFlow\Services\MigrationRunner;
use ClinicFlow\Services\NuvisErpService;
use ClinicFlow\Services\PlanService;
use ClinicFlow\Services\TenantNotificationService;

class ClinicSignupTest extends TestCase {
    private PDO $pdo;
    private ClinicSignupService $svc;
    /** @var list<array{0:string,1:string}> */
    private array $mails = [];
    private array $erpPosts = [];
    private string $lastHtml = '';

    protected function setUp(): void {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        require_once __DIR__ . '/../config/database.php';
        require_once __DIR__ . '/../includes/security.php';
        \executeAutoSchemaMigrations($this->pdo);
        (new MigrationRunner($this->pdo))->run();
        $this->pdo->exec("INSERT OR REPLACE INTO clinic_settings (setting_key, setting_value) VALUES ('smtp_host','smtp.test'),('smtp_user','u')");
        $this->pdo->exec("INSERT INTO doctors (id, tenant_id, name, specialty, email, password_hash, role, is_active) VALUES ('dev-1','default-clinic','Dev','Dev','dev@nuvis.example','x','Developer',1)");
        $plans = new PlanService($this->pdo);
        $plans->save(['code' => 'standard', 'name' => 'Standard', 'price_monthly' => 199, 'price_yearly' => 1990, 'storage_limit_mb' => 5120, 'max_users' => 10, 'active' => 1, 'is_public' => 1, 'modules' => ['billing']]);
        $plans->save(['code' => 'hidden', 'name' => 'Hidden', 'price_monthly' => 1, 'active' => 1, 'is_public' => 0]);
        $mail = new EmailService($this->pdo);
        $mail->useTransport(function (string $to, string $subject, string $html): array { $this->mails[] = [$to, $subject]; if (str_contains($subject, 'Confirm')) { $this->lastHtml = $html; } return ['success' => true]; });
        $erp = new NuvisErpService($this->pdo);
        $erp->saveConfig(['enabled' => true, 'base_url' => 'https://erp.example', 'api_key' => 'k']);
        $erp->useHttp(function (string $m, string $url, array $h, ?string $body): array {
            $b = $body ? json_decode($body, true) : [];
            if (str_contains($url, 'parties')) { return ['status' => 201, 'body' => json_encode(['id' => 31, 'created' => true])]; }
            $this->erpPosts[] = $b;
            return ['status' => 201, 'body' => json_encode(['invoice_id' => 700, 'invoice_no' => 'INV-700'])];
        });
        $this->svc = new ClinicSignupService($this->pdo, $plans, new TenantNotificationService($this->pdo, $mail), $erp);
    }

    private function good(array $over = []): array {
        return $over + ['clinic_name' => 'Nadi Family Clinic', 'contact_name' => 'Dr Ana Ravu', 'email' => 'Ana@Nadi.example', 'phone' => '6701234', 'address' => 'Main St', 'password' => 'Str0ngPassw0rd', 'plan' => 'standard', 'cycle' => 'yearly'];
    }

    public function testRegisteringCreatesTheClinicItsAdminAndSendsEverything(): void {
        $r = $this->svc->register($this->good(), 'https://medix.example');
        $this->assertTrue($r['ok'], json_encode($r));
        $t = $this->pdo->query("SELECT * FROM tenants WHERE id = " . $this->pdo->quote($r['tenant_id']))->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['standard', 'yearly', 'FJD', 5120], [$t['plan'], $t['billing_cycle'], $t['currency'], (int) $t['storage_limit_mb']]);
        $this->assertEquals(1990.0, (float) $t['plan_price']);
        $u = $this->pdo->query("SELECT * FROM doctors WHERE tenant_id = " . $this->pdo->quote($r['tenant_id']))->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['ana@nadi.example', 'Administrator', 'Dr Ana Ravu'], [$u['email'], $u['role'], $u['name']]);
        $this->assertTrue(password_verify('Str0ngPassw0rd', $u['password_hash']));
        $to = array_column($this->mails, 0);
        $this->assertContains('dev@nuvis.example', $to, 'the platform owner is told');
        $this->assertContains('ana@nadi.example', $to, 'the clinic gets its confirmation link');
        $this->assertCount(1, $this->erpPosts);
        $this->assertSame('unpaid', $this->erpPosts[0]['status'], 'issued at once so ERPX emails it to the clinic');
        $this->assertEquals(1990, $this->erpPosts[0]['total']);
    }

    public function testBadDetailsAreRefusedWithPerFieldMessagesAndNothingIsCreated(): void {
        $before = (int) $this->pdo->query("SELECT COUNT(*) FROM tenants")->fetchColumn();
        $r = $this->svc->register($this->good(['clinic_name' => '', 'email' => 'nope', 'password' => 'short', 'plan' => 'hidden']), 'https://medix.example');
        $this->assertFalse($r['ok']);
        $this->assertSame(['clinic_name', 'email', 'password', 'plan'], array_keys($r['errors']));
        $this->assertSame($before, (int) $this->pdo->query("SELECT COUNT(*) FROM tenants")->fetchColumn());
        $this->assertSame([], $this->mails);
    }

    public function testAnEmailThatAlreadyHasAnAccountCannotRegisterAgain(): void {
        $this->assertTrue($this->svc->register($this->good(), 'https://medix.example')['ok']);
        $r = $this->svc->register($this->good(['clinic_name' => 'Other', 'email' => 'ANA@nadi.example']), 'https://medix.example');
        $this->assertFalse($r['ok']);
        $this->assertArrayHasKey('email', $r['errors']);
    }

    public function testTheClinicIsStillCreatedWhenErpxIsDown(): void {
        (new NuvisErpService($this->pdo))->saveConfig(['enabled' => false, 'base_url' => '', 'api_key' => '']);
        $erp = new NuvisErpService($this->pdo);
        $svc = new ClinicSignupService($this->pdo, new PlanService($this->pdo), new TenantNotificationService($this->pdo, new EmailService($this->pdo)), $erp);
        $r = $svc->register($this->good(['email' => 'b@clinic.example']), 'https://medix.example');
        $this->assertTrue($r['ok']);
        $this->assertStringContainsString('not connected', $r['erp']);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM tenants WHERE id = " . $this->pdo->quote($r['tenant_id']))->fetchColumn());
    }

    public function testTheNewClinicOnlyGetsThePlansAreasAndLimits(): void {
        $r = $this->svc->register($this->good(), 'https://medix.example');
        $ac = new \ClinicFlow\Services\AccessControl($this->pdo, $r['tenant_id']);
        $this->assertSame(\ClinicFlow\Services\AccessControl::FULL, $ac->level('Administrator', 'billing'));
        $this->assertSame(\ClinicFlow\Services\AccessControl::NONE, $ac->level('Administrator', 'inventory'));
    }

    public function testASelfRegisteredClinicCannotSignInUntilItsEmailIsConfirmed(): void {
        $r = $this->svc->register($this->good(), 'https://medix.example');
        $notify = new TenantNotificationService($this->pdo, new EmailService($this->pdo));
        $this->assertTrue($notify->signInBlocked($r['tenant_id'], 'Administrator'));
        $this->assertTrue($notify->signInBlocked($r['tenant_id'], 'Doctor'), 'staff of that clinic too');
        $this->assertFalse($notify->signInBlocked($r['tenant_id'], 'Developer'), 'the platform owner is never held back');
        // confirm using the link that was emailed
        preg_match('/token=([a-f0-9]{48})/', $this->lastHtml, $m);
        $this->assertSame('Nadi Family Clinic', $notify->confirm($m[1]));
        $this->assertFalse($notify->signInBlocked($r['tenant_id'], 'Administrator'));
    }

    public function testClinicsAddedByADeveloperAndExistingOnesAreNotHeldBack(): void {
        $notify = new TenantNotificationService($this->pdo, new EmailService($this->pdo));
        $this->assertFalse($notify->signInBlocked('default-clinic', 'Administrator'));
        (new \ClinicFlow\Services\TenantService($this->pdo))->saveTenant(['id' => 'dev-added', 'name' => 'Dev Added', 'code' => 'DA', 'email' => 'x@y.example']);
        $this->assertFalse($notify->signInBlocked('dev-added', 'Administrator'));
        $this->assertFalse($notify->signInBlocked('', 'Administrator'));
    }
}
