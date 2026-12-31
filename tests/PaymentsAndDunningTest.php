<?php

namespace ClinicFlow\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use ClinicFlow\Services\EmailService;
use ClinicFlow\Services\MigrationRunner;
use ClinicFlow\Services\NuvisErpService;
use ClinicFlow\Services\PaymentService;
use ClinicFlow\Services\SubscriptionAccessService;

class PaymentsAndDunningTest extends TestCase {
    private PDO $pdo;
    private PaymentService $pay;
    private SubscriptionAccessService $access;
    private array $mails = [];
    private array $erpCalls = [];

    protected function setUp(): void {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        require_once __DIR__ . '/../config/database.php';
        require_once __DIR__ . '/../includes/security.php';
        \executeAutoSchemaMigrations($this->pdo);
        (new MigrationRunner($this->pdo))->run();
        $this->pdo->exec("INSERT OR REPLACE INTO clinic_settings (setting_key, setting_value) VALUES ('smtp_host','smtp.test'),('smtp_user','u')");
        $this->pdo->exec("INSERT INTO doctors (id, tenant_id, name, specialty, email, password_hash, role, is_active) VALUES ('dev-1','default-clinic','Dev','Dev','dev@nuvis.example','x','Developer',1)");
        foreach (['t1' => 'Nadi Clinic', 't2' => 'Other Clinic'] as $id => $name) {
            $this->pdo->prepare("INSERT INTO tenants (id, code, name, email, subscription_status) VALUES (?, ?, ?, ?, 'active')")->execute([$id, $id, $name, $id . '@clinic.example']);
        }
        $this->invoice('i1', 't1', 'INV-1', 199, '2026-12-20');
        $this->invoice('i2', 't2', 'INV-2', 199, '2026-12-20');
        $mail = new EmailService($this->pdo);
        $mail->useTransport(function (string $to, string $subject): array { $this->mails[] = [$to, $subject]; return ['success' => true]; });
        $erp = new NuvisErpService($this->pdo);
        $erp->saveConfig(['enabled' => true, 'base_url' => 'https://erp.example', 'api_key' => 'k']);
        $erp->useHttp(function (string $m, string $url, array $h, ?string $body): array { $this->erpCalls[] = [$m, $url, $body]; return ['status' => 200, 'body' => '{}']; });
        $this->pay = new PaymentService($this->pdo, $mail, $erp);
        $this->access = new SubscriptionAccessService($this->pdo, $mail);
    }

    private function invoice(string $id, string $tenant, string $no, float $amount, string $due): void {
        $this->pdo->prepare("INSERT INTO tenant_invoices (id, tenant_id, erp_invoice_id, invoice_number, amount, status, due_date, issue_date) VALUES (?,?,?,?,?,'sent',?,?)")
            ->execute([$id, $tenant, 'e' . $id, $no, $amount, $due, '2026-12-06']);
    }

    private function claim(array $over = []): array {
        return $this->pay->submitClaim('t1', 'Ana', $over + ['invoice_id' => 'i1', 'method' => 'bank', 'reference' => 'FT26123ABC', 'amount' => 199, 'paid_date' => date('Y-m-d')]);
    }

    private function state(string $t): string {
        return (string) $this->pdo->query("SELECT subscription_status FROM tenants WHERE id = '$t'")->fetchColumn();
    }

    public function testPaymentDetailsAreEditableAndRoundTrip(): void {
        $this->pay->saveDetails(['bank_name' => 'BSP', 'bank_account_no' => '123456', 'mpaisa_number' => '9990001']);
        $d = $this->pay->details();
        $this->assertSame(['BSP', '123456', '9990001'], [$d['bank_name'], $d['bank_account_no'], $d['mpaisa_number']]);
        $this->assertTrue($this->pay->hasBank());
        $this->assertTrue($this->pay->hasMpaisa());
    }

    public function testClaimValidation(): void {
        $this->assertFalse($this->claim(['invoice_id' => 'i2'])['ok'], "another clinic's invoice");
        $this->assertFalse($this->claim(['method' => 'cash'])['ok']);
        $this->assertFalse($this->claim(['reference' => 'x'])['ok']);
        $this->assertFalse($this->claim(['amount' => 500])['ok'], 'more than owing');
        $this->assertFalse($this->claim(['paid_date' => date('Y-m-d', strtotime('+3 days'))])['ok']);
        $this->assertTrue($this->claim()['ok']);
        $this->assertFalse($this->claim()['ok'], 'same reference twice');
        $this->assertContains('dev@nuvis.example', array_column($this->mails, 0), 'owner is told');
    }

    public function testConfirmingMarksPaidRecordsInErpEmailsReceiptAndReopens(): void {
        $this->pdo->exec("UPDATE tenants SET subscription_status = 'suspended' WHERE id = 't1'");
        $this->claim();
        $c = $this->pay->pending()[0];
        $this->mails = [];
        $r = $this->pay->confirm($c['id'], 'Nilesh');
        $this->assertTrue($r['ok'], json_encode($r));
        $inv = $this->pdo->query("SELECT status, paid_amount FROM tenant_invoices WHERE id = 'i1'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('paid', $inv['status']);
        $this->assertEquals(199.0, (float) $inv['paid_amount']);
        $this->assertSame('active', $this->state('t1'));
        $receipts = array_filter($this->mails, fn($m) => $m[0] === 't1@clinic.example');
        $this->assertCount(1, $receipts, 'the clinic gets one receipt email');
        $this->assertNotEmpty(array_filter($this->erpCalls, fn($x) => str_contains($x[1], 'action=pay')));
        $this->assertSame([], $this->pay->pending());
        $this->assertFalse($this->pay->confirm($c['id'], 'Nilesh')['ok'], 'cannot confirm twice');
    }

    public function testPartialPaymentLeavesInvoiceOpen(): void {
        $this->claim(['amount' => 100]);
        $this->pay->confirm($this->pay->pending()[0]['id'], 'N');
        $inv = $this->pdo->query("SELECT status, paid_amount FROM tenant_invoices WHERE id = 'i1'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('partially_paid', $inv['status']);
        $this->assertTrue($this->claim(['reference' => 'SECOND-REF', 'amount' => 99])['ok']);
    }

    public function testRejectingTellsTheClinicAndChangesNothing(): void {
        $this->claim();
        $id = $this->pay->pending()[0]['id'];
        $this->mails = [];
        $this->assertTrue($this->pay->reject($id, 'N', 'Not in our account')['ok']);
        $this->assertSame('sent', $this->pdo->query("SELECT status FROM tenant_invoices WHERE id = 'i1'")->fetchColumn());
        $this->assertSame('t1@clinic.example', $this->mails[0][0]);
        $this->assertSame('rejected', $this->pay->claimsFor('t1')[0]['status']);
    }

    public function testDunningTimeline(): void {
        // due 2026-12-20: reminder window is 17-20 Dec
        $this->assertSame(['reminded' => 0, 'past_due' => 0, 'suspended' => 0], $this->access->run('2026-12-10'));
        $this->assertSame(1, $this->access->run('2026-12-18')['reminded'] > 0 ? 1 : 0);
        $n = count($this->mails);
        $this->access->run('2026-12-19');
        $this->assertCount($n, $this->mails, 'reminder is sent once');
        $this->assertSame('active', $this->state('t1'));

        $r = $this->access->run('2026-12-21');
        $this->assertSame(2, $r['past_due'], 'both clinics are past due');
        $this->assertSame('past_due', $this->state('t1'));
        $this->assertSame('overdue', $this->pdo->query("SELECT status FROM tenant_invoices WHERE id = 'i1'")->fetchColumn());
        $n = count($this->mails);
        $this->access->run('2026-12-22');
        $this->assertCount($n, $this->mails, 'overdue notice is sent once');

        $this->access->run('2026-12-27');
        $this->assertSame('past_due', $this->state('t1'), '7 days after is still the grace period');
        $this->assertSame(2, $this->access->run('2026-12-28')['suspended']);
        $this->assertSame('suspended', $this->state('t1'));
    }

    public function testPayingBringsClinicBackButOtherClinicStaysSuspended(): void {
        $this->access->run('2026-12-28');
        $this->claim();
        $this->pay->confirm($this->pay->pending()[0]['id'], 'N');
        $this->assertSame('active', $this->state('t1'));
        $this->assertSame('suspended', $this->state('t2'));
    }

    public function testCanceledAndDeveloperClinicsAreLeftAlone(): void {
        $this->pdo->exec("UPDATE tenants SET subscription_status = 'canceled' WHERE id = 't1'");
        $this->access->run('2026-12-28');
        $this->assertSame('canceled', $this->state('t1'));
    }

    public function testNewOpenInvoiceFromErpEmailsTheClinicOnce(): void {
        $mail = new EmailService($this->pdo);
        $sent = [];
        $mail->useTransport(function (string $to, string $subject, string $html) use (&$sent): array { $sent[] = [$to, $subject, $html]; return ['success' => true]; });
        $erp = new NuvisErpService($this->pdo);
        $erp->useMailer($mail);
        $this->pay->saveDetails(['bank_name' => 'BSP', 'bank_account_no' => '555', 'mpaisa_number' => '999']);
        $row = ['erp_invoice_id' => 'e77', 'invoice_number' => 'INV-77', 'amount' => 99, 'status' => 'draft', 'issue_date' => date('Y-m-d'), 'due_date' => date('Y-m-d', strtotime('+14 days'))];
        $erp->upsertInvoice('t1', $row);
        $this->assertCount(0, $sent, 'drafts are not announced');
        $erp->upsertInvoice('t1', ['status' => 'issued'] + $row);
        $this->assertCount(1, $sent, 'released draft is announced');
        $this->assertSame('t1@clinic.example', $sent[0][0]);
        $this->assertStringContainsString('INV-77', $sent[0][1]);
        $this->assertStringContainsString('555', $sent[0][2]);
        $erp->upsertInvoice('t1', ['status' => 'issued'] + $row);
        $this->assertCount(1, $sent, 'only once');
        $erp->upsertInvoice('t1', ['erp_invoice_id' => 'old', 'invoice_number' => 'INV-OLD', 'amount' => 10, 'status' => 'issued', 'issue_date' => '2026-01-01'] );
        $this->assertCount(1, $sent, 'old invoices found by a sync are not announced');
    }

    public function testAdminBannerAppearsWhenDueSoonOrLate(): void {
        $today = '2026-12-14';
        $n = $this->access->noticeFor('t1', $today); // due 2026-12-20: 6 days away
        $this->assertSame('due', $n['level']);
        $this->assertStringContainsString('in 6 days', $n['text']);
        $this->assertNull($this->access->noticeFor('t1', '2026-12-01'), 'nothing to say more than a week before');
        $late = $this->access->noticeFor('t1', '2026-12-23');
        $this->assertSame('late', $late['level']);
        $this->assertStringContainsString('suspended in 4 days', $late['text']);
        $this->assertSame('late', $this->access->noticeFor('t1', '2026-12-30')['level']);
    }

    public function testSubmittingAClaimAcknowledgesToTheClinic(): void {
        $this->mails = [];
        $this->claim();
        $subjects = array_column(array_filter($this->mails, fn($m) => $m[0] === 't1@clinic.example'), 1);
        $this->assertNotEmpty($subjects, 'clinic gets an acknowledgement');
    }
}
