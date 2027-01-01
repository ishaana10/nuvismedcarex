<?php
declare(strict_types=1);

namespace ClinicFlow\Tests;

use ClinicFlow\Services\MigrationRunner;
use ClinicFlow\Services\PatientPhotoService;
use PDO;
use PHPUnit\Framework\TestCase;

/** Patient photos: shrunk, kept private to the clinic, replaceable and removable. */
final class PatientPhotoTest extends TestCase
{
    private PDO $pdo;
    private string $root;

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
        $this->root = sys_get_temp_dir() . '/photo_' . uniqid();
        mkdir($this->root, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->root . '/*/*/*') ?: [] as $f) { @unlink($f); }
    }

    private function picture(int $w = 2400, int $h = 1600, string $type = 'jpeg'): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 200, 120, 60));
        $f = tempnam(sys_get_temp_dir(), 'ph');
        $type === 'png' ? imagepng($im, $f) : imagejpeg($im, $f, 95);
        return $f;
    }

    public function testPhotoIsShrunkAndRecordedForThePatient(): void
    {
        $src = $this->picture();
        $rel = (new PatientPhotoService($this->pdo, $this->root))->save($src, 'c1', 'p1');
        $this::assertStringStartsWith('uploads/patient_photos/', $rel);
        [$w, $h] = getimagesize($this->root . '/' . $rel);
        $this::assertSame(PatientPhotoService::MAX_SIDE, max($w, $h));
        $this::assertLessThan(filesize($src), filesize($this->root . '/' . $rel));
        $this::assertSame($rel, $this->pdo->query("SELECT avatar FROM patients WHERE id='p1'")->fetchColumn());
    }

    public function testCannotAttachAPhotoToAnotherClinicsPatient(): void
    {
        $this->expectException(\RuntimeException::class);
        (new PatientPhotoService($this->pdo, $this->root))->save($this->picture(), 'c1', 'p2');
    }

    public function testNewPhotoReplacesTheOldFile(): void
    {
        $svc = new PatientPhotoService($this->pdo, $this->root);
        $first = $svc->save($this->picture(), 'c1', 'p1');
        $second = $svc->save($this->picture(800, 800, 'png'), 'c1', 'p1');
        $this::assertNotSame($first, $second);
        $this::assertFileDoesNotExist($this->root . '/' . $first);
        $this::assertFileExists($this->root . '/' . $second);
    }

    public function testRemoveClearsTheRecordAndDeletesTheFile(): void
    {
        $svc = new PatientPhotoService($this->pdo, $this->root);
        $rel = $svc->save($this->picture(), 'c1', 'p1');
        $svc->remove('c1', 'p1');
        $this::assertFileDoesNotExist($this->root . '/' . $rel);
        $this::assertEmpty($this->pdo->query("SELECT avatar FROM patients WHERE id='p1'")->fetchColumn());
    }

    public function testProblemWordsForBadFiles(): void
    {
        $txt = tempnam(sys_get_temp_dir(), 'tx'); file_put_contents($txt, 'not a picture');
        $this::assertNull(PatientPhotoService::problem(['error' => UPLOAD_ERR_NO_FILE]));
        $this::assertStringContainsString('JPG, PNG or WebP', (string) PatientPhotoService::problem(['error' => UPLOAD_ERR_OK, 'tmp_name' => $txt, 'size' => 10]));
        $this::assertStringContainsString('too large', (string) PatientPhotoService::problem(['error' => UPLOAD_ERR_INI_SIZE]));
        $this::assertNull(PatientPhotoService::problem(['error' => UPLOAD_ERR_OK, 'tmp_name' => $this->picture(300, 300), 'size' => 5000]));
    }

    public function testStoredPhotosGoThroughTheSignedInScriptOnly(): void
    {
        $this::assertSame('media.php?p=uploads%2Fpatient_photos%2Fp_x.jpg', PatientPhotoService::url('uploads/patient_photos/p_x.jpg'));
        $this::assertSame('', PatientPhotoService::url(null));
        $this::assertSame('', PatientPhotoService::url('https://images.unsplash.com/photo-1.jpg'), 'addresses on other sites are never loaded');
        $media = (string) file_get_contents(__DIR__ . '/../media.php');
        $this::assertStringContainsString('patient_photos', $media);
        $this::assertMatchesRegularExpression('/FROM patients WHERE tenant_id = \? AND avatar = \?/', $media);
    }

    public function testBothFormsCanSendAFile(): void
    {
        foreach (['register_patient.php' => 'patient_add.php', 'patient_detail.php' => 'patient_update.php'] as $page => $action) {
            $src = (string) file_get_contents(__DIR__ . '/../' . $page);
            $this::assertMatchesRegularExpression('#actions/' . preg_quote($action, '#') . '" method="POST" enctype="multipart/form-data"#', $src, "$page must send files");
        }
        $this::assertStringContainsString('name="patient_photo"', (string) file_get_contents(__DIR__ . '/../includes/patient_form_fields.php'));
    }
}
