<?php

namespace ClinicFlow\Tests;

use PHPUnit\Framework\TestCase;

/** Money on screen and on paper must use the clinic's currency, never a bare "$". */
class CurrencyDisplayTest extends TestCase {
    public function testBillingAndPrintedInvoiceUseTheClinicCurrencySymbol(): void {
        foreach (['billing.php', 'print_invoice.php'] as $file) {
            $src = file_get_contents(__DIR__ . '/../' . $file);
            $this->assertStringContainsString('nxCurrencySymbol()', $src, "$file should read the clinic currency");
            $this->assertDoesNotMatchRegularExpression('/[>(\-]\$<\?= number_format/', $src, "$file prints a bare dollar sign");
        }
    }
}
