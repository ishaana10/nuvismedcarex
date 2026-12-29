<?php

namespace ClinicFlow\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use ClinicFlow\Services\EmailService;
use ClinicFlow\Services\MigrationRunner;
use ClinicFlow\Services\TenantNotificationService;

class TenantRegistrationEmailTest extends TestCase {
    private PDO $pdo;
    /** @var list<array{0:string,1:string,2:string}> */
    private array $sent = [];
    private TenantNotificationService $svc;

    protected function setUp(): void {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        require_once __DIR__ . '/../config/database.php';
        \executeAutoSchemaMigrations($this->pdo);
        (new MigrationRunner($this->pdo))->run();
        $this->pdo->exec("INSERT OR REPLACE INTO tenants (id, name, code, status, plan, email) VALUES ('clinic-x', 'Lautoka Clinic', 'LTK', 'active', 'standard', 'owner@lautoka.example')");
        // an installation-wide mail server so sending is allowed
        $this->pdo->exec("INSERT OR REPLACE INTO clinic_settings (setting_key, setting_value) VALUES ('smtp_host', 'smtp.test'), ('smtp_user', 'u')");
        $mail = new EmailService($this->pdo);
        $mail->useTransport(function (string $to, string $subject, string $html): array {
            $this->sent[] = [$to, $subject, $html];
            return ['success' => true];
        });
        $this->svc = new TenantNotificationService($this->pdo, $mail);
    }

    private function tokenFromMail(string $html): string {
        preg_match('/token=([a-f0-9]{48})/', $html, $m);
        return $m[1] ?? '';
    }

    public function testRegisteringAClinicNotifiesOwnersAndSendsTheClinicALink(): void {
        $r = $this->svc->clinicRegistered(
            ['id' => 'clinic-x', 'name' => 'Lautoka Clinic', 'code' => 'LTK', 'plan' => 'standard', 'email' => 'owner@lautoka.example'],
            'Nilesh', ['dev@nuvis.example', ''], 'https://medix.com.fj'
        );
        $this->assertTrue($r['owner_notified']);
        $this->assertTrue($r['verification']['sent']);
        $to = array_column($this->sent, 0);
        $this->assertContains('dev@nuvis.example', $to);
        $this->assertContains('owner@lautoka.example', $to);
        $link = array_values(array_filter($this->sent, fn($m) => $m[0] === 'owner@lautoka.example'))[0];
        $this->assertStringContainsString('https://medix.com.fj/verify_clinic_email.php?token=', $link[2]);
    }

    public function testTheLinkConfirmsTheEmailOnceAndOnlyOnce(): void {
        $this->svc->sendVerification('clinic-x', 'https://medix.com.fj');
        $token = $this->tokenFromMail($this->sent[0][2]);
        $this->assertNotSame('', $token);
        $this->assertSame('Lautoka Clinic', $this->svc->confirm($token));
        $this->assertNotEmpty($this->pdo->query("SELECT email_verified_at FROM tenants WHERE id='clinic-x'")->fetchColumn());
        $this->assertNull($this->svc->confirm($token), 'a used link must not work again');
        $this->assertFalse($this->svc->sendVerification('clinic-x', 'https://medix.com.fj')['sent'], 'already confirmed');
    }

    public function testExpiredOrInventedLinksAreRefused(): void {
        $this->svc->sendVerification('clinic-x', 'https://medix.com.fj');
        $token = $this->tokenFromMail($this->sent[0][2]);
        $this->pdo->exec("UPDATE tenants SET email_verify_expires = '2000-01-01 00:00:00' WHERE id='clinic-x'");
        $this->assertNull($this->svc->confirm($token));
        $this->assertNull($this->svc->confirm(str_repeat('a', 48)));
        $this->assertNull($this->svc->confirm("x' OR '1'='1"));
    }

    public function testTokenIsStoredOnlyAsAHash(): void {
        $this->svc->sendVerification('clinic-x', 'https://medix.com.fj');
        $token = $this->tokenFromMail($this->sent[0][2]);
        $stored = (string) $this->pdo->query("SELECT email_verify_hash FROM tenants WHERE id='clinic-x'")->fetchColumn();
        $this->assertNotSame($token, $stored);
        $this->assertSame(hash('sha256', $token), $stored);
    }

    public function testClinicWithoutAnEmailGetsNoLinkAndASaneMessage(): void {
        $this->pdo->exec("UPDATE tenants SET email = '' WHERE id='clinic-x'");
        $r = $this->svc->sendVerification('clinic-x', 'https://medix.com.fj');
        $this->assertFalse($r['sent']);
        $this->assertStringContainsString('no valid contact email', $r['message']);
        $this->assertSame([], $this->sent);
    }
}
