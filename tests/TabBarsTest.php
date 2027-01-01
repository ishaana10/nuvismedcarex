<?php
declare(strict_types=1);

namespace ClinicFlow\Tests;

use PHPUnit\Framework\TestCase;

/** Tab bars: focus is visible inside the tab, wide bars scroll with a hint, and the current tab is tinted. */
final class TabBarsTest extends TestCase
{
    private function read(string $f): string { return (string) file_get_contents(dirname(__DIR__) . "/$f"); }

    public function testEveryScrollingTabBarOptsIn(): void
    {
        foreach (['includes/billing_tabs.php', 'settings.php', 'inventory.php', 'reports.php', 'developer.php'] as $f) {
            $this::assertStringContainsString('nx-tabs-scroll', $this->read($f), $f);
        }
        $this::assertStringContainsString('nx-tabpills', $this->read('appointment.php'));
    }

    public function testFocusRingIsDrawnInsideSoTheScrollBoxCannotClipIt(): void
    {
        $css = $this->read('assets/css/custom.css');
        foreach (['.nx-tabs-scroll a:focus-visible', '.nx-admin-tabs a:focus-visible', '.nx-report-tab:focus-visible', '#dev-tabs button:focus-visible', '.nx-tabpills a:focus-visible'] as $sel) {
            $this::assertStringContainsString($sel, $css, $sel);
        }
        $this::assertMatchesRegularExpression('/focus-visible[^{]*\{\s*outline: 2px solid[^}]*outline-offset: -2px/s', $css);
        $this::assertStringContainsString('.nx-tabs-scroll > ul a[aria-current="page"]', $css);
    }

    public function testScrollHintAndCurrentTabScript(): void
    {
        $js = $this->read('assets/js/actions.js');
        $this::assertStringContainsString("'.nx-tabs-scroll'", $js);
        $this::assertStringContainsString('data-more', $js);
        $this::assertStringContainsString('[aria-current="page"]', $js);
        $this::assertStringContainsString('[data-more~="end"]', $this->read('assets/css/custom.css'));
    }
}
