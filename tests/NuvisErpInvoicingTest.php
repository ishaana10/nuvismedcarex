<?php

namespace ClinicFlow\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use ClinicFlow\Services\MigrationRunner;
use ClinicFlow\Services\NuvisErpService;

class NuvisErpInvoicingTest extends TestCase {
    private PDO $pdo;
    private NuvisErpService $erp;
    /** @var list<array{0:string,1:string,2:?array}> */
    private array $calls = [];
    private array $invoicesByRef = [];

    protected function setUp(): void {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        require_once __DIR__ . '/../config/database.php';
        \executeAutoSchemaMigrations($this->pdo);
        (new MigrationRunner($this->pdo))->run();
        $this->pdo->exec("DELETE FROM tenants");
        $this->pdo->exec("INSERT INTO tenants (id,name,code,status,plan,email,plan_price,billing_cycle,currency,subscription_status)
            VALUES ('clinic-x','Lautoka Clinic','LTK','active','standard','owner@lautoka.example',250,'monthly','FJD','active')");
        $this->erp = new NuvisErpService($this->pdo);
        $this->erp->saveConfig(['enabled' => true, 'base_url' => 'https://erp.example', 'api_key' => 'k-123']);
        $this->erp->useHttp(function (string $method, string $url, array $headers, ?string $body): array {
            $b = $body ? json_decode($body, true) : null;
            $this->calls[] = [$method, $url, $b];
            $this->assertContains('X-API-Key: k-123', $headers);
            if (str_contains($url, '/parties.php')) {
                return ['status' => 201, 'body' => json_encode(['status' => 'success', 'id' => 77, 'party_code' => 'C-77', 'created' => true])];
            }
            if (str_contains($url, '/invoices.php') && $method === 'POST') {
                $ref = $b['external_ref'];
                if (isset($this->invoicesByRef[$ref])) {
                    return ['status' => 200, 'body' => json_encode(['status' => 'success', 'duplicate' => true, 'invoice_id' => $this->invoicesByRef[$ref], 'invoice_no' => 'INV-' . $this->invoicesByRef[$ref]])];
                }
                $id = 500 + count($this->invoicesByRef);
                $this->invoicesByRef[$ref] = $id;
                return ['status' => 201, 'body' => json_encode(['status' => 'success', 'invoice_id' => $id, 'invoice_no' => 'INV-' . $id])];
            }
            return ['status' => 404, 'body' => '{}'];
        });
    }

    private function tenant(): array {
        return $this->pdo->query("SELECT * FROM tenants WHERE id='clinic-x'")->fetch(PDO::FETCH_ASSOC);
    }

    public function testRegisteringLinksTheClinicAndRaisesADraftInvoice(): void {
        $r = $this->erp->onClinicRegistered('clinic-x');
        $this->assertTrue($r['ok'], $r['message']);
        $t = $this->tenant();
        $this->assertSame('77', (string) $t['nuvis_erp_client_id']);
        $post = array_values(array_filter($this->calls, fn($c) => str_contains($c[1], '/invoices.php')))[0][2];
        $this->assertSame(77, $post['party_id']);
        $this->assertSame('draft', $post['status']);
        $this->assertEquals(250, $post['total']);
        $this->assertSame(date('Y-m-d'), substr($post['external_ref'], -10));
        $row = $this->pdo->query("SELECT * FROM tenant_invoices WHERE tenant_id='clinic-x'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('draft', $row['status']);
        $this->assertSame('INV-500', $row['invoice_number']);
        $this->assertSame('500', (string) $row['erp_invoice_id']);
        $this->assertSame(date('Y-m-d', strtotime('+1 month')), $t['next_renewal_date'], 'first period ends a month on; the next invoice is due then');
    }

    public function testRaisingTheSamePeriodTwiceDoesNotBillTwice(): void {
        $this->erp->onClinicRegistered('clinic-x');
        $again = $this->erp->issueSubscriptionInvoice('clinic-x', date('Y-m-d'));
        $this->assertTrue($again['ok']);
        $this->assertStringContainsString('already raised', $again['message']);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM tenant_invoices")->fetchColumn());
        $this->assertSame(1, count(array_filter($this->calls, fn($c) => str_contains($c[1], '/parties.php'))), 'customer is only created once');
    }

    public function testPressingCreateInvoiceAgainDoesNotBillTheNextPeriodEarly(): void {
        $this->erp->onClinicRegistered('clinic-x');
        $r = $this->erp->onClinicRegistered('clinic-x');
        $this->assertTrue($r['ok']);
        $this->assertStringContainsString('already covers', $r['message']);
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM tenant_invoices")->fetchColumn());
        $this->assertCount(1, $this->invoicesByRef);
    }

    public function testNoPriceMeansCustomerOnly(): void {
        $this->pdo->exec("UPDATE tenants SET plan_price = 0");
        $r = $this->erp->onClinicRegistered('clinic-x');
        $this->assertTrue($r['ok']);
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM tenant_invoices")->fetchColumn());
        $this->assertNotEmpty($this->tenant()['nuvis_erp_client_id']);
    }

    public function testNotConnectedIsReportedNotThrown(): void {
        $this->erp->saveConfig(['enabled' => false, 'base_url' => '', 'api_key' => '']);
        $r = $this->erp->onClinicRegistered('clinic-x');
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('not connected', $r['message']);
        $this->assertSame([], $this->calls);
    }

    public function testClinicWithoutAnEmailCannotBeLinked(): void {
        $this->pdo->exec("UPDATE tenants SET email = '', billing_email = NULL");
        $r = $this->erp->onClinicRegistered('clinic-x');
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('email', $r['message']);
    }

    public function testRenewalsAreRaisedOnceWhenDueAndTheDateMovesOn(): void {
        $this->pdo->exec("UPDATE tenants SET nuvis_erp_client_id='77', next_renewal_date='2027-02-01'");
        [$n] = $this->erp->invoiceDueRenewals('2027-01-31');
        $this->assertSame(0, $n, 'not due yet');
        [$n, $f] = $this->erp->invoiceDueRenewals('2027-02-01');
        $this->assertSame([1, 0], [$n, $f]);
        $this->assertSame('2027-03-01', $this->tenant()['next_renewal_date']);
        [$n] = $this->erp->invoiceDueRenewals('2027-02-01');
        $this->assertSame(0, $n, 'running again the same day raises nothing');
        $this->assertSame('medix:clinic-x:2027-02-01', array_key_first($this->invoicesByRef));
    }

    public function testErpxWebhookPaymentReconcilesTheInvoiceAndKeepsItsPeriod(): void {
        $this->erp->onClinicRegistered('clinic-x');
        $start = date('Y-m-d');
        $body = json_encode(['event' => 'invoice.paid', 'timestamp' => date('c'), 'tenant_id' => 1, 'data' => [
            'invoice_id' => 500, 'invoice_no' => 'INV-500', 'party_id' => 77, 'total' => 250, 'paid_amount' => 250, 'balance' => 0, 'status' => 'paid',
        ]]);
        $sig = 'sha256=' . hash_hmac('sha256', $body, $this->erp->config()['webhook_secret']);
        [$ok, $msg, $code] = $this->erp->handleWebhook($body, $sig);
        $this->assertTrue($ok, $msg);
        $this->assertSame(200, $code);
        $row = $this->pdo->query("SELECT * FROM tenant_invoices WHERE tenant_id='clinic-x'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame('paid', $row['status']);
        $this->assertSame($start, $row['period_start'], 'a webhook without period dates must not blank them');
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM subscription_payments WHERE tenant_id='clinic-x'")->fetchColumn());
    }

    public function testWebhookWithABadSignatureIsRefused(): void {
        [$ok, , $code] = $this->erp->handleWebhook('{"event":"invoice.paid"}', 'sha256=deadbeef');
        $this->assertFalse($ok);
        $this->assertSame(401, $code);
    }

    public function testReleasingTheDraftInErpxMovesTheLocalCopyToIssued(): void {
        $this->erp->onClinicRegistered('clinic-x');
        $body = json_encode(['event' => 'invoice.updated', 'data' => ['invoice_id' => 500, 'invoice_no' => 'INV-500', 'party_id' => 77, 'total' => 250, 'status' => 'unpaid']]);
        $sig = hash_hmac('sha256', $body, $this->erp->config()['webhook_secret']);
        [$ok] = $this->erp->handleWebhook($body, $sig);
        $this->assertTrue($ok);
        $this->assertSame('issued', $this->pdo->query("SELECT status FROM tenant_invoices")->fetchColumn());
    }
}
