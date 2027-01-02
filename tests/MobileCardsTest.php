<?php
namespace ClinicFlow\Tests;

use PHPUnit\Framework\TestCase;

final class MobileCardsTest extends TestCase
{
    private function src(string $f): string { return file_get_contents(__DIR__ . '/../' . $f); }

    public function testPatientAndInvoiceRowsCarryTheirCardHooks(): void
    {
        $pat = $this->src('patients.php');
        foreach (['nx-cards-patients', 'nx-c-who', 'nx-c-age', 'nx-c-contact', 'nx-c-ins', 'nx-c-all', 'nx-c-act'] as $c) $this->assertStringContainsString($c, $pat, $c);
        $bill = $this->src('billing.php');
        foreach (['nx-cards-invoices', 'nx-c-inv', 'nx-c-pat', 'nx-c-date', 'nx-c-total', 'nx-c-tax', 'nx-c-status', 'nx-c-act'] as $c) $this->assertStringContainsString($c, $bill, $c);
    }

    public function testPatientPhotoTagHasItsEqualsSign(): void
    {
        $this->assertStringNotContainsString('<img src"', $this->src('patients.php'));
    }

    public function testCardCssExistsForEveryHook(): void
    {
        $css = $this->src('assets/css/custom.css');
        foreach (['.nx-cards-patients', '.nx-cards-invoices', '.nx-c-total', '.nx-tabmenu-list'] as $c) $this->assertStringContainsString($c, $css, $c);
    }

    public function testTabBarsOfferAPhoneMenu(): void
    {
        foreach (['includes/billing_tabs.php', 'settings.php', 'inventory.php'] as $f) {
            $s = $this->src($f);
            $this->assertStringContainsString('nxTabMenu(', $s, $f);
            $this->assertStringContainsString('nx-has-menu', $s, $f);
        }
    }

    public function testMenuListsEveryTabAndMarksTheCurrentOne(): void
    {
        require_once __DIR__ . '/../includes/tab_menu.php';
        ob_start();
        nxTabMenu(['a' => ['Alpha', 'home', 'a.php'], 'b' => ['Beta', 'star', 'b.php', 3]], 'b', 'Test views');
        $html = ob_get_clean();
        $this->assertStringContainsString('href="a.php"', $html);
        $this->assertStringContainsString('href="b.php" aria-current="page"', $html);
        $this->assertStringContainsString('nx-tabmenu-badge', $html);
        $this->assertSame(1, substr_count($html, 'aria-current="page"'));
    }
}
