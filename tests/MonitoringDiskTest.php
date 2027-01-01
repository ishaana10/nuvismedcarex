<?php
namespace ClinicFlow\Tests;

use PHPUnit\Framework\TestCase;

final class MonitoringDiskTest extends TestCase
{
    public function testDiskAlertLevels(): void
    {
        $this->assertNull(\ClinicFlow\Services\MonitoringService::diskLevel(89.9, 90));
        $this->assertSame('warning', \ClinicFlow\Services\MonitoringService::diskLevel(92.0, 90));
        $this->assertSame('critical', \ClinicFlow\Services\MonitoringService::diskLevel(95.4, 90));
        $this->assertNull(\ClinicFlow\Services\MonitoringService::diskLevel(null, 90));
    }

    public function testZeroThresholdSwitchesTheDiskRuleOff(): void
    {
        // Shared hosting: the server-wide partition can be 95% full while the account has plenty of quota.
        $this->assertNull(\ClinicFlow\Services\MonitoringService::diskLevel(95.4, 0));
    }

    public function testHigherThresholdIsRespected(): void
    {
        $this->assertNull(\ClinicFlow\Services\MonitoringService::diskLevel(96.0, 98));
        $this->assertSame('critical', \ClinicFlow\Services\MonitoringService::diskLevel(98.5, 98));
    }

    public function testSettingIsSavedAndShownInDeveloperPage(): void
    {
        $svc = file_get_contents(__DIR__ . '/../src/Services/MonitoringService.php');
        $this->assertStringContainsString("'th_disk_pct'", $svc);
        $this->assertStringContainsString('name="th_disk_pct"', file_get_contents(__DIR__ . '/../developer.php'));
    }

    public function testSaveActionPassesTheDiskThroughToTheService(): void
    {
        // The form posts th_disk_pct; the action builds its own field list, so it must name it or the value resets to 90.
        $this->assertStringContainsString("'th_disk_pct'", file_get_contents(__DIR__ . '/../actions/monitoring_actions.php'));
    }
}
