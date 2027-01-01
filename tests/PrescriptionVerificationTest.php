<?php

namespace ClinicFlow\Tests;

use PHPUnit\Framework\TestCase;
use PDO;
use ClinicFlow\Services\PrescriptionVerificationService;
use ClinicFlow\Services\MigrationRunner;

class PrescriptionVerificationTest extends TestCase {
    private PDO $pdo;

    protected function setUp(): void {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        require_once __DIR__ . '/../config/database.php';
        require_once __DIR__ . '/../includes/security.php';

        \executeAutoSchemaMigrations($this->pdo);
        $runner = new MigrationRunner($this->pdo);
        $runner->run();

        // Seed tenant
        $this->pdo->exec("INSERT INTO tenants (id, name, code, status) VALUES ('tenant-test', 'Test Clinic', 'TC01', 'active')");

        // Seed patient
        $this->pdo->exec("INSERT INTO patients (id, tenant_id, mrn, first_name, last_name, dob, age, gender, known_allergies, registration_date) VALUES ('pat-test-1', 'tenant-test', 'MRN-100', 'John', 'Doe', '1985-05-12', 39, 'Male', 'Penicillin', '2025-01-01')");

        // Seed prescription
        $this->pdo->exec("INSERT INTO prescriptions (id, tenant_id, patient_id, visit_id, medication_name, dosage, frequency, duration, instructions) VALUES ('rx-1', 'tenant-test', 'pat-test-1', 'visit-100', 'Amoxicillin 500mg', '500mg', '3x daily', '7 days', 'Take with food')");

        // Seed doctor
        $this->pdo->exec("INSERT INTO doctors (id, tenant_id, name, specialty, role, prc_number, ptr_number) VALUES ('doc-test-1', 'tenant-test', 'Dr. Sarah Jenkins', 'Internal Medicine', 'Doctor', 'PRC-001', 'PTR-002')");
    }

    public function testPrescriptionVerificationsTableExists(): void {
        $stmt = $this->pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='prescription_verifications'");
        $this->assertEquals('prescription_verifications', $stmt->fetchColumn());
    }

    public function testTokenCreationAndIdempotency(): void {
        $service = new PrescriptionVerificationService();
        $token1 = $service->getOrCreateToken($this->pdo, 'tenant-test', 'pat-test-1', 'visit-100');

        $this->assertNotEmpty($token1);
        $this->assertStringStartsWith('RXV-', $token1);

        // Call again -> should return exact same token
        $token2 = $service->getOrCreateToken($this->pdo, 'tenant-test', 'pat-test-1', 'visit-100');
        $this->assertEquals($token1, $token2);
    }

    public function testVerificationUrlGeneration(): void {
        $service = new PrescriptionVerificationService();
        $token = 'RXV-TESTTOKEN1234';

        $_SERVER['HTTP_HOST'] = 'ict-fj.com';
        $_SERVER['SCRIPT_NAME'] = '/NuvisMedCareX/print_prescription.php';
        $urlSubdir = $service->getVerificationUrl($token);

        $this->assertEquals('http://ict-fj.com/NuvisMedCareX/verify_prescription.php?token=RXV-TESTTOKEN1234', $urlSubdir);

        $_SERVER['SCRIPT_NAME'] = '/print_prescription.php';
        $urlRoot = $service->getVerificationUrl($token);
        $this->assertEquals('http://ict-fj.com/verify_prescription.php?token=RXV-TESTTOKEN1234', $urlRoot);

        unset($_SERVER['HTTP_HOST'], $_SERVER['SCRIPT_NAME']);
    }

    public function testVerificationDetailsResolution(): void {
        $service = new PrescriptionVerificationService();
        $token = $service->getOrCreateToken($this->pdo, 'tenant-test', 'pat-test-1', 'visit-100');

        $details = $service->getVerificationDetails($this->pdo, $token);

        $this->assertNotNull($details);
        $this->assertTrue($details['valid']);
        $this->assertEquals($token, $details['token']);
        $this->assertEquals('John Doe', $details['patient']['name']);
        $this->assertEquals('MRN-100', $details['patient']['mrn']);
        $this->assertEquals('Penicillin', $details['patient']['allergies']);

        $this->assertCount(1, $details['prescriptions']);
        $this->assertEquals('Amoxicillin 500mg', $details['prescriptions'][0]['medication_name']);
        $this->assertEquals('3x daily', $details['prescriptions'][0]['frequency']);
    }

    public function testLinkMadeFromAnActionsScriptStillPointsAtThePublicPage(): void {
        $service = new PrescriptionVerificationService();
        $_SERVER['HTTP_HOST'] = 'ict-fj.com';
        foreach (['/NuvisMedCareX/actions/document_pdf.php', '/NuvisMedCareX/actions/send_email.php', '/NuvisMedCareX/api/x.php'] as $script) {
            $_SERVER['SCRIPT_NAME'] = $script;
            $this->assertEquals('http://ict-fj.com/NuvisMedCareX/verify_prescription.php?token=T1', $service->getVerificationUrl('T1'), $script);
        }
        $_SERVER['SCRIPT_NAME'] = '/actions/document_pdf.php';
        $this->assertEquals('http://ict-fj.com/verify_prescription.php?token=T1', $service->getVerificationUrl('T1'));
        unset($_SERVER['HTTP_HOST'], $_SERVER['SCRIPT_NAME']);
    }

    public function testOldLinksWithActionsInThemAreRedirected(): void {
        $src = (string) file_get_contents(__DIR__ . '/../actions/verify_prescription.php');
        $this->assertStringContainsString("'Location: ../verify_prescription.php'", $src);
        $this->assertStringNotContainsString('SessionBootstrap', $src);
        $this->assertStringContainsString('[A-Za-z0-9_-]{1,64}', $src);
    }

    public function testVerificationShowsTheWholePrescription(): void {
        $service = new PrescriptionVerificationService();
        $details = $service->getVerificationDetails($this->pdo, $service->getOrCreateToken($this->pdo, 'tenant-test', 'pat-test-1', 'visit-100'));
        foreach (['title', 'footer_note', 'date_format', 'prescribed_at', 'diagnoses'] as $k) {
            $this->assertArrayHasKey($k, $details, $k);
        }
        $this->assertSame('Male', $details['patient']['gender']);
        $this->assertNotSame('', $details['title']);
        $page = (string) file_get_contents(__DIR__ . '/../verify_prescription.php');
        foreach (["details['title']", "details['prescribed_at']", "details['diagnoses']", "details['footer_note']", "details['doctor']['prc_number']"] as $needle) {
            $this->assertStringContainsString($needle, $page, $needle);
        }
    }

    public function testInvalidTokenResolution(): void {
        $service = new PrescriptionVerificationService();

        $detailsNull = $service->getVerificationDetails($this->pdo, '');
        $this->assertNull($detailsNull);

        $detailsInvalid = $service->getVerificationDetails($this->pdo, 'RXV-NONEXISTENTTOKEN');
        $this->assertNull($detailsInvalid);
    }
}
