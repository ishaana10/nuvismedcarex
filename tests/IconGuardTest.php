<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Icons must never be clipped or blank: the font is a trimmed subset, and size classes must not move the glyph. */
final class IconGuardTest extends TestCase
{
    public function testIconLineHeightCannotBeOverriddenBySizeClasses(): void
    {
        $css = (string) file_get_contents(__DIR__ . '/../assets/css/custom.css');
        // text-base / text-lg carry their own line-height; without !important the glyph sits below its 1em box and is clipped
        $this::assertMatchesRegularExpression('/\.material-symbols-outlined\s*\{[^}]*line-height:\s*1\s*!important/s', $css);
    }

    public function testNavigationIconsExistInTheTrimmedIconFont(): void
    {
        $have = array_flip(preg_split('/\s+/', trim((string) file_get_contents(__DIR__ . '/../assets/fonts/icons.txt'))));
        $src = (string) file_get_contents(__DIR__ . '/../includes/admin_nav.php') . (string) file_get_contents(__DIR__ . '/../includes/nav.php');
        preg_match_all("/'(?:icon' => )?'([a-z0-9_]{3,})'\s*,\s*'[a-z_]+\.php|'icon'\s*=>\s*'([a-z0-9_]+)'|\['[^']+',\s*'([a-z0-9_]+)',\s*'[a-z_]+\.php/", $src, $m);
        $names = array_filter(array_merge($m[1], $m[2], $m[3]));
        $this::assertNotEmpty($names);
        foreach ($names as $n) {
            $this::assertArrayHasKey($n, $have, "Icon '$n' is not in assets/fonts/icons.txt, so it would show as text or a stray letter");
        }
    }

    public function testPatientChartHasNoEmptyPhotoTile(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../patient_detail.php');
        $this::assertStringNotContainsString("\$patient['initials'] ?: 'P'", $src, 'no photo upload exists, so the chart must not reserve space for a photo');
    }
}
