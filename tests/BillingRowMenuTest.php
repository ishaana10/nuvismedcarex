<?php
declare(strict_types=1);

namespace ClinicFlow\Tests;

use PHPUnit\Framework\TestCase;

/** The billing list's per-row menu: view, PDF preview and email for invoices and receipts. */
final class BillingRowMenuTest extends TestCase
{
    private string $root;
    protected function setUp(): void { $this->root = dirname(__DIR__); }

    private function read(string $f): string { return (string) file_get_contents("{$this->root}/$f"); }

    public function testEachRowHasTheMenuWithInvoiceAndReceiptActions(): void
    {
        $src = $this->read('billing.php');
        $this::assertStringContainsString('class="nx-rowmenu"', $src);
        $this::assertStringContainsString('data-nx-email-kind="invoice"', $src);
        $this::assertStringContainsString('data-nx-email-kind="receipt"', $src);
        $this::assertStringContainsString('type=invoice', $src);
        $this::assertStringContainsString('type=receipt', $src);
        $this::assertStringContainsString("includes/pdf_preview.php", $src);
        // receipt entries only for paid invoices
        $this::assertMatchesRegularExpression('/if \(\$isPaid\):.*data-nx-email-kind="receipt"/s', $src);
        // no more links that send an email just by being opened
        $this::assertStringNotContainsString('actions/send_receipt_email.php?invoice_id=', $src);
    }

    public function testInvoiceEmailEndpointIsPostOnlyCsrfCheckedAndTenantScoped(): void
    {
        $src = $this->read('actions/send_invoice_email.php');
        $this::assertStringContainsString("REQUEST_METHOD'] ?? 'GET') !== 'POST'", $src);
        $this::assertStringContainsString('verifyCsrfToken(', $src);
        $this::assertStringContainsString('i.tenant_id = ?', $src);
        $this::assertStringContainsString('sendInvoiceEmail(', $src);
        $this::assertStringContainsString("'actions/send_invoice_email.php'  => ['billing', 'view']", $this->read('includes/access.php'));
    }

    public function testMenuAndDialogAreStyledAndWiredWithoutInlineScript(): void
    {
        $js = $this->read('assets/js/actions.js');
        $this::assertStringContainsString('data-nx-email-kind', $js);
        $this::assertStringContainsString('actions/send_invoice_email.php', $js);
        $this::assertStringContainsString('actions/send_receipt_email.php', $js);
        $this::assertStringContainsString('.nx-rowmenu-panel', $this->read('assets/css/custom.css'));
        $this::assertStringNotContainsString('style="', $this->read('billing.php') === '' ? '' : substr($this->read('billing.php'), strpos($this->read('billing.php'), 'nx-rowmenu"'), 2500));
    }
}
