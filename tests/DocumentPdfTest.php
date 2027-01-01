<?php
declare(strict_types=1);

namespace ClinicFlow\Tests;

use ClinicFlow\Services\DocumentPdfService;
use ClinicFlow\Services\EmailService;
use ClinicFlow\Services\MigrationRunner;
use ClinicFlow\Utils\SimplePdf;
use PDO;
use PHPUnit\Framework\TestCase;

/** Document emails carry a real PDF, built only from the sending clinic's own records. */
final class DocumentPdfTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        require_once __DIR__ . '/../config/database.php';
        \executeAutoSchemaMigrations($this->pdo);
        (new MigrationRunner($this->pdo, dirname(__DIR__) . '/database/migrations'))->run();
        $this->pdo->exec("DELETE FROM tenants");
        $this->pdo->exec("INSERT INTO tenants (id,name,code,status,plan) VALUES ('c1','One','C1','active','starter'),('c2','Two','C2','active','starter')");
        $this->pdo->exec("INSERT INTO patients (id, tenant_id, mrn, first_name, last_name, dob, age, gender, registration_date) VALUES ('p1','c1','M1','Ana','Ravu','1990-01-01',36,'Female','2025-01-01'),('p2','c2','M2','Sam','Naidu','1985-05-05',41,'Male','2025-01-01')");
    }

    protected function tearDown(): void
    {
        \ClinicFlow\Shared\TenantContext::clear();
    }

    private function svc(string $tenant = 'c1'): DocumentPdfService
    {
        return new DocumentPdfService($this->pdo, $tenant, ['name' => 'Nadi Family Clinic (Tester)', 'address' => '1 Queens Rd'], ['clinic_phone' => '6700000']);
    }


    public function testPdfHasValidStructure(): void
    {
        $p = new SimplePdf('T');
        $p->paragraph('Hello world', 12);
        $bytes = $p->output();
        $this::assertStringStartsWith('%PDF-1.4', $bytes);
        $this::assertStringEndsWith('%%EOF', $bytes);
        // startxref must point at the "xref" keyword
        preg_match('/startxref\n(\d+)\n%%EOF$/', $bytes, $m);
        $this::assertSame('xref', substr($bytes, (int) $m[1], 4));
        // every xref entry must point at "N 0 obj"
        preg_match('/xref\n0 (\d+)\n/', $bytes, $c);
        $rows = explode("\n", substr($bytes, (int) $m[1]));
        for ($i = 1; $i < (int) $c[1]; $i++) {
            $off = (int) substr($rows[2 + $i], 0, 10);
            $this::assertStringStartsWith($i . ' 0 obj', substr($bytes, $off, 12));
        }
    }

    public function testLongTextWrapsAndSpillsToANewPage(): void
    {
        $p = new SimplePdf('T');
        $p->paragraph(str_repeat('word ', 2500), 11);
        $this::assertGreaterThan(1, preg_match_all('#/Type /Page #', $p->output()));
    }

    public function testVeryLongUnbrokenWordIsBrokenToFit(): void
    {
        $p = new SimplePdf('T');
        foreach ($p->wrap(str_repeat('x', 400), 10, 200) as $line) {
            $this::assertLessThanOrEqual(200.5, $p->textWidth($line, 10));
        }
    }

    public function testBracketsAndAccentsDoNotBreakTheFile(): void
    {
        $p = new SimplePdf('T');
        $p->paragraph('Dose (5mg) \\ back slash, Vīti Levu', 10);
        $this::assertStringContainsString('\\(5mg\\)', $p->output());
    }

    public function testLabRequestPdfHasPatientClinicAndTests(): void
    {
        $this->pdo->exec("INSERT INTO lab_orders (id,tenant_id,patient_id,order_type,test_name,ordered_by) VALUES ('o1','c1','p1','Lab','FBC','Dr Who')");
        $this->pdo->exec("INSERT INTO lab_order_items (id,tenant_id,lab_order_id,test_name,category,instructions) VALUES ('i1','c1','o1','FBC','Haematology','Fasting')");
        $r = $this->svc()->labRequest('o1');
        $this::assertStringEndsWith('.pdf', $r['filename']);
        $this::assertStringStartsWith('%PDF', $r['bytes']);
        foreach (['Nadi Family Clinic', 'Ana Ravu', 'FBC', 'Fasting', 'Dr. Dr Who'] as $needle) {
            if ($needle === 'Dr. Dr Who') { $needle = 'Dr Who'; }
            $this::assertStringContainsString($needle, $r['bytes']);
        }
    }

    public function testCannotBuildAnotherClinicsLabRequest(): void
    {
        $this->pdo->exec("INSERT INTO lab_orders (id,tenant_id,patient_id,order_type,test_name) VALUES ('o2','c2','p2','Lab','Secret test')");
        $this->expectException(\RuntimeException::class);
        $this->svc('c1')->labRequest('o2');
    }

    public function testCertificatePdfAndTenantScoping(): void
    {
        $this->pdo->exec("INSERT INTO medical_certificates (id,tenant_id,patient_id,certificate_number,issue_date,diagnosis,fitness_status,doctor_name) VALUES ('m1','c1','p1','MC-20270101-0001','2027-01-01','Influenza','Unfit for work','Dr Who')");
        $r = $this->svc()->certificate('MC-20270101-0001');
        $this::assertStringContainsString('Influenza', $r['bytes']);
        $this::assertStringContainsString('MC-20270101-0001', $r['filename']);
        $this->expectException(\RuntimeException::class);
        $this->svc('c2')->certificate('MC-20270101-0001');
    }

    public function testPrescriptionPdfListsMedicines(): void
    {
        $this->pdo->exec("INSERT INTO prescriptions (id,tenant_id,patient_id,medication_name,dosage,frequency,duration) VALUES ('r1','c1','p1','Amoxicillin','500mg','3 times a day','7 days')");
        $r = $this->svc()->prescription('M1');
        $this::assertStringContainsString('Amoxicillin', $r['bytes']);
        $this::assertStringContainsString('3 times a day', $r['bytes']);
    }

    public function testPrescriptionNeedsPrescriptionsInThisClinic(): void
    {
        $this->pdo->exec("INSERT INTO prescriptions (id,tenant_id,patient_id,medication_name,dosage,frequency,duration) VALUES ('r2','c2','p2','Other clinic drug','1','1','1')");
        $this->expectException(\RuntimeException::class);
        $this->svc('c1')->prescription('M2');
    }

    public function testEmailCarriesThePdfAsAnAttachment(): void
    {
        $mail = new EmailService($this->pdo);
        $msg = $mail->buildMessage('a@b.co', 'Subj', '<p>Hi</p>', 'c@d.co', 'Clinic', '', 'd.co', [['filename' => 'Lab request.pdf', 'content' => "%PDF-test\n", 'type' => 'application/pdf']]);
        $this::assertStringContainsString('multipart/mixed', $msg);
        $this::assertStringContainsString('Content-Disposition: attachment; filename="Lab request.pdf"', $msg);
        $this::assertStringContainsString(chunk_split(base64_encode("%PDF-test\n"), 76, "\r\n"), $msg);
        // still a plain single-part mail when nothing is attached
        $plain = $mail->buildMessage('a@b.co', 'Subj', '<p>Hi</p>', 'c@d.co', 'Clinic', '', 'd.co');
        $this::assertStringNotContainsString('multipart/mixed', $plain);
    }

    public function testAttachmentAndInlineQrCanTravelTogether(): void
    {
        $png = base64_encode((string) file_get_contents('data://image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
        $mail = new EmailService($this->pdo);
        $msg = $mail->buildMessage('a@b.co', 'S', "<img src='data:image/png;base64,{$png}'>", 'c@d.co', 'C', '', 'd.co', [['filename' => 'a.pdf', 'content' => 'x']]);
        $this::assertStringContainsString('multipart/mixed', $msg);
        $this::assertStringContainsString('multipart/related', $msg);
        $this::assertStringContainsString('src=\'cid:', $msg);
    }

    private function invoice(): void
    {
        $this->pdo->exec("INSERT INTO invoices (id,tenant_id,invoice_number,patient_id,patient_name,patient_mrn,service_date,due_date,amount,status,insurance_covered,patient_owed,invoice_type,transaction_type,cashier,total_tax) VALUES ('i1','c1','INV-1','p1','Ana Ravu','M1','2027-01-01','2027-01-31',72.6,'Paid',0,0,'Normal','Sale','Front desk',0)");
        $this->pdo->exec("INSERT INTO invoice_items (id,tenant_id,invoice_id,name,quantity,unit_price,total_price,tax_amount) VALUES ('t1','c1','i1','General consultation',1,72.6,72.6,0)");
    }

    public function testInvoicePdfHasItemsAndTotals(): void
    {
        $this->invoice();
        $r = $this->svc()->invoice('INV-1');
        foreach (['Ana Ravu', 'General consultation', '72.60', 'INV-1'] as $needle) { $this::assertStringContainsString($needle, $r['bytes']); }
        $this::assertSame('Invoice-INV-1.pdf', $r['filename']);
    }

    public function testReceiptPdfShowsWhatWasPaid(): void
    {
        $this->invoice();
        $r = $this->svc()->receipt('i1');
        $this::assertStringContainsString('Amount paid', $r['bytes']);
        $this::assertStringContainsString('72.60', $r['bytes']);
    }

    public function testCannotBuildAnotherClinicsInvoiceOrReceipt(): void
    {
        $this->invoice();
        foreach (['invoice', 'receipt'] as $kind) {
            try { $this->svc('c2')->$kind('i1'); $this::fail("$kind leaked across clinics"); }
            catch (\RuntimeException $e) { $this::assertStringContainsString('not found', $e->getMessage()); }
        }
    }

    public function testBillingEmailsAttachThePdfAndSurviveWithoutIt(): void
    {
        $this->invoice();
        \ClinicFlow\Shared\TenantContext::setTenantId('c1');
        $mail = new EmailService($this->pdo);
        $m = new \ReflectionMethod($mail, 'billingPdf'); $m->setAccessible(true);
        $att = $m->invoke($mail, 'receipt', 'i1');
        $this::assertCount(1, $att);
        $this::assertSame('application/pdf', $att[0]['type']);
        $this::assertStringStartsWith('%PDF', $att[0]['content']);
        $this::assertSame([], $m->invoke($mail, 'invoice', 'no-such-invoice'), 'a missing invoice must not stop the email');
    }

    public function testInvoiceAndReceiptEmailsReallySendTheirPdf(): void
    {
        $this->invoice();
        $this->pdo->exec("INSERT OR REPLACE INTO clinic_settings (setting_key, setting_value) VALUES ('smtp_host','smtp.test'),('smtp_user','u')");
        \ClinicFlow\Shared\TenantContext::setTenantId('c1');
        $sent = [];
        $mail = new EmailService($this->pdo);
        $mail->useTransport(function (string $to, string $subject, string $html, array $cfg, array $attachments = []) use (&$sent): array {
            $sent[] = ['subject' => $subject, 'html' => $html, 'attachments' => $attachments];
            return ['success' => true];
        });
        $inv = ['id' => 'i1', 'invoice_number' => 'INV-1', 'patient_name' => 'Ana Ravu', 'amount' => 72.6, 'patient_owed' => 0];
        $this::assertTrue($mail->sendReceiptEmail('ana@example.com', $inv, 72.6, 'Cash'));
        $this::assertTrue($mail->sendInvoiceEmail('ana@example.com', $inv));
        $this::assertCount(2, $sent);
        foreach ($sent as $m) {
            $this::assertCount(1, $m['attachments'], $m['subject']);
            $this::assertStringStartsWith('%PDF', $m['attachments'][0]['content']);
            $this::assertStringContainsString('attached as a PDF', $m['html']);
        }
        $this::assertStringStartsWith('Receipt-', $sent[0]['attachments'][0]['filename']);
        $this::assertStringStartsWith('Invoice-', $sent[1]['attachments'][0]['filename']);
    }
}
