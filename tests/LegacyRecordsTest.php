<?php
declare(strict_types=1);

namespace ClinicFlow\Tests;

use ClinicFlow\Services\AccessControl;
use ClinicFlow\Services\FileUploadService;
use ClinicFlow\Services\LegacyRecordService;
use ClinicFlow\Services\MigrationRunner;
use ClinicFlow\Services\PlanService;
use ClinicFlow\Services\UploadCompressor;
use ClinicFlow\Shared\TenantContext;
use PDO;
use PHPUnit\Framework\TestCase;

/** Uploading old patient records: plan-gated, compressed, and saved through the normal storage path. */
final class LegacyRecordsTest extends TestCase
{
    private PDO $pdo;
    private string $dir;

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
        TenantContext::setTenantId('c1');
        $this->dir = sys_get_temp_dir() . '/legacy_' . uniqid();
        mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        foreach (glob($this->dir . '/{,*/,*/*/}*', GLOB_BRACE) ?: [] as $f) { if (is_file($f)) @unlink($f); }
    }

    /** A scan-like picture: big and noisy so it compresses well when resized. */
    private function noisyImage(string $type, int $w = 3200, int $h = 2400, bool $alpha = false): string
    {
        $im = imagecreatetruecolor($w, $h);
        if ($alpha) { imagealphablending($im, false); imagesavealpha($im, true); }
        for ($i = 0; $i < 4000; $i++) {
            imagefilledrectangle($im, random_int(0, $w), random_int(0, $h), random_int(0, $w), random_int(0, $h), imagecolorallocate($im, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
        }
        if ($alpha) { imagefilledrectangle($im, 0, 0, 40, 40, imagecolorallocatealpha($im, 0, 0, 0, 127)); }
        $p = $this->dir . '/src_' . uniqid() . '.' . $type;
        $type === 'png' ? imagepng($im, $p, 0) : imagejpeg($im, $p, 100);
        imagedestroy($im);
        return $p;
    }

    private function fileArray(string $path, string $name): array
    {
        return ['name' => $name, 'type' => 'application/octet-stream', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => filesize($path)];
    }

    public function testBigPhotoIsResizedAndSmaller(): void
    {
        $src = $this->noisyImage('jpg');
        $r = (new UploadCompressor('/nonexistent/gs'))->compress($src, 'jpg');
        $this->assertSame('jpg', $r['extension']);
        $this->assertLessThan(filesize($src), $r['final']);
        [$w, $h] = getimagesize($r['path']);
        $this->assertLessThanOrEqual(2200, max($w, $h));
        $this->assertSame('image', $r['method']);
        $this->assertSame(filesize($src), $r['original']);
    }

    public function testOpaquePngScanBecomesJpegButTransparentPngStaysPng(): void
    {
        $opaque = (new UploadCompressor('/nonexistent/gs'))->compress($this->noisyImage('png'), 'png');
        $this->assertSame('jpg', $opaque['extension']);
        $clear = (new UploadCompressor('/nonexistent/gs'))->compress($this->noisyImage('png', 800, 600, true), 'png');
        $this->assertSame('png', $clear['extension']);
    }

    public function testUnreadableImageAndOtherTypesAreKeptAsTheyAre(): void
    {
        $bad = $this->dir . '/broken.jpg';
        file_put_contents($bad, 'not really a jpeg');
        $r = (new UploadCompressor('/nonexistent/gs'))->compress($bad, 'jpg');
        $this->assertSame($bad, $r['path']);
        $this->assertSame('none', $r['method']);

        $pdf = $this->dir . '/old.pdf';
        file_put_contents($pdf, "%PDF-1.4\n" . str_repeat('x', 500));
        $r = (new UploadCompressor('/nonexistent/gs'))->compress($pdf, 'pdf');
        $this->assertSame($pdf, $r['path'], 'with no PDF compressor on the server the file is stored unchanged');
        $this->assertSame('none', $r['method']);
    }

    public function testNeverReturnsALargerFile(): void
    {
        $small = $this->noisyImage('jpg', 60, 40);
        $r = (new UploadCompressor('/nonexistent/gs'))->compress($small, 'jpg');
        $this->assertLessThanOrEqual(filesize($small), $r['final']);
    }

    public function testOnlyHigherPlansIncludeLegacyUploads(): void
    {
        $plans = new PlanService($this->pdo);
        $this->assertContains('legacy_records', PlanService::OPTIONAL_MODULES);
        $this->assertFalse($plans->excludes('starter', 'legacy_records'), 'a plan with no limits includes every area');
        $plans->save(['code' => 'starter', 'name' => 'Starter', 'price_monthly' => '10', 'price_yearly' => '100', 'max_users' => 3,
            'storage_limit_mb' => 500, 'modules' => ['billing', 'documents'], 'highlights' => '', 'active' => 1, 'is_public' => 1]);
        $this->assertTrue($plans->excludes('starter', 'legacy_records'));
        $ac = new AccessControl($this->pdo, 'c1');
        $this->assertTrue($ac->planLeavesOut('legacy_records'), 'it is the plan, not the role, that stops this');
        $this->assertFalse($ac->planLeavesOut('billing'));
        $this->assertSame(AccessControl::NONE, $ac->level('Administrator', 'legacy_records'), 'the clinic admin cannot use it on this plan');
        $this->assertSame(AccessControl::FULL, $ac->level('Developer', 'legacy_records'));
        $plans->save(['code' => 'starter', 'name' => 'Starter', 'price_monthly' => '10', 'price_yearly' => '100', 'max_users' => 3,
            'storage_limit_mb' => 500, 'modules' => ['billing', 'documents', 'legacy_records'], 'highlights' => '', 'active' => 1, 'is_public' => 1]);
        $this->assertTrue((new AccessControl($this->pdo, 'c1'))->planLeavesOut('legacy_records') === false);
        $ac2 = new AccessControl($this->pdo, 'c1');
        $this->assertGreaterThanOrEqual(AccessControl::EDIT, $ac2->level('Administrator', 'legacy_records'));
        $this->assertSame(AccessControl::NONE, $ac2->level('Receptionist', 'legacy_records'));
    }

    public function testUploadIsCompressedStoredAndTiedToThePatient(): void
    {
        $svc = new LegacyRecordService($this->pdo, new FileUploadService($this->pdo, $this->dir), new UploadCompressor('/nonexistent/gs'));
        $src = $this->noisyImage('png');
        $res = $svc->upload($this->fileArray($src, 'Scan 1999.png'), 'p1', 'Dr Test');
        $file = $res['file'];
        $this->assertSame('p1', $file['patient_id']);
        $this->assertSame('c1', $file['tenant_id']);
        $this->assertSame('Legacy record', $file['category']);
        $this->assertSame('Scan 1999.jpg', $file['original_name']);
        $this->assertSame($res['final_bytes'], (int) $file['file_size']);
        $this->assertLessThan($res['original_bytes'], $res['final_bytes']);
        $this->assertSame('none', $res['cloud'], 'no drive connected: kept on the server');
        $this->assertCount(1, $svc->forPatient('p1'));
        $this->assertSame([], $svc->forPatient('p2'));
    }

    public function testAnotherClinicsPatientIsRefused(): void
    {
        $svc = new LegacyRecordService($this->pdo, new FileUploadService($this->pdo, $this->dir), new UploadCompressor('/nonexistent/gs'));
        $src = $this->noisyImage('jpg', 100, 100);
        $this->expectException(\RuntimeException::class);
        $svc->upload($this->fileArray($src, 'x.jpg'), 'p2', 'Dr Test');
    }

    public function testServerLimitsAreExplainedInPlainWords(): void
    {
        $this->assertSame('2 MB per file and 8 MB in total', LegacyRecordService::limitsText('2M', '8M'));
        $this->assertSame('25 MB per file and 64 MB in total', LegacyRecordService::limitsText('128M', '64M'), 'a single file is never more than 25 MB');
        $this->assertStringContainsString('bigger than this server accepts', (string) LegacyRecordService::uploadErrorText(UPLOAD_ERR_INI_SIZE, 'scan.png'));
        $this->assertNull(LegacyRecordService::uploadErrorText(UPLOAD_ERR_OK, 'scan.png'));
    }

    public function testDoctorsCanOpenTheRecordsFromTheChart(): void
    {
        $root = dirname(__DIR__);
        $chart = (string) file_get_contents($root . '/patient_detail.php');
        $this->assertStringContainsString("includes/patient_legacy_records.php", $chart, 'the chart shows an Old records card');
        // the list is loaded for anyone who may view documents, not only for people who may upload
        $this->assertMatchesRegularExpression("/nxCan\('documents', 'view'\)\)\s*\{\s*try\s*\{\s*\\\$lrFiles\s*=/s", $chart);
        $card = (string) file_get_contents($root . '/includes/patient_legacy_records.php');
        $this->assertStringContainsString("openDocumentViewer(", $card, 'View opens the existing document viewer');
        $this->assertStringContainsString('actions/view_file.php?id=', $card);
        $this->assertStringContainsString('download=1', $card);
        $this->assertStringContainsString("nxCan('documents', 'view')", $card);
        $this->assertStringContainsString('remote_error', $card, 'a failed cloud copy shows why');
    }

    public function testActionIsGatedByTheModuleAndTheChartShowsTheButton(): void
    {
        $root = dirname(__DIR__);
        $acc = (string) file_get_contents($root . '/includes/access.php');
        $this->assertMatchesRegularExpression("#actions/legacy_records_upload\.php'\s*=>\s*\['legacy_records',\s*'edit'\]#", $acc);
        $act = (string) file_get_contents($root . '/actions/legacy_records_upload.php');
        $this->assertStringContainsString('verifyCsrfToken', $act);
        $chart = (string) file_get_contents($root . '/patient_detail.php');
        $this->assertStringContainsString('legacy_records_upload.php', $chart);
    }
}
