<?php

namespace ClinicFlow\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use ClinicFlow\Services\AppointmentService;
use ClinicFlow\Services\MigrationRunner;

class AppointmentBookingTest extends TestCase {
    private PDO $pdo;
    private AppointmentService $svc;

    protected function setUp(): void {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        require_once __DIR__ . '/../config/database.php';
        \executeAutoSchemaMigrations($this->pdo);
        (new MigrationRunner($this->pdo))->run();
        $this->pdo->exec("INSERT INTO patients (id, tenant_id, mrn, first_name, last_name, dob, age, gender, registration_date) VALUES ('p1', 'default-clinic', 'MRN1', 'Ana', 'Ravu', '1990-01-01', 36, 'Female', '2025-01-01')");
        $this->pdo->exec("INSERT INTO patients (id, tenant_id, mrn, first_name, last_name, dob, age, gender, registration_date) VALUES ('p2', 'default-clinic', 'MRN2', 'Sam', 'Naidu', '1985-05-05', 41, 'Male', '2025-01-01')");
        $this->pdo->exec("INSERT INTO doctors (id, tenant_id, name, specialty) VALUES ('d1', 'default-clinic', 'Dr. Patel', 'General')");
        $this->svc = new AppointmentService($this->pdo);
    }

    private function book(string $patient, string $date, string $time): array {
        return $this->svc->scheduleAppointment([
            'patient_id' => $patient, 'doctor_id' => 'd1', 'doctor_name' => 'Dr. Patel',
            'appointment_date' => $date, 'time' => $time, 'type' => 'Consultation',
        ], 'default-clinic');
    }

    public function testTimesAreCleanedUp(): void {
        $this->assertSame('09:30 AM', AppointmentService::normalizeTime('9:30'));
        $this->assertSame('09:30 PM', AppointmentService::normalizeTime('9.30pm'));
        $this->assertSame('02:15 PM', AppointmentService::normalizeTime('14:15'));
        $this->assertSame('12:00 AM', AppointmentService::normalizeTime('12am'));
        $this->assertSame('12:00 PM', AppointmentService::normalizeTime('12:00 PM'));
        foreach (['', 'soon', '25:00', '9:75', '13pm', '0am'] as $bad) {
            $this->assertNull(AppointmentService::normalizeTime($bad), "'$bad' should be refused");
        }
    }

    public function testSlotLabelUsesTheRealEndTime(): void {
        $this->assertSame('09:30 AM - 10:00 AM', AppointmentService::slotLabel('09:30 AM'));
        $this->assertSame('11:45 AM - 12:15 PM', AppointmentService::slotLabel('11:45 AM'));
    }

    public function testBookingFormChoices(): void {
        $c = AppointmentService::timeChoices();
        $this->assertSame('07:00 AM', $c[0]);
        $this->assertSame('06:45 PM', end($c));
        $this->assertContains(AppointmentService::nextFreeChoice(), $c);
        $this->assertSame('09:15 AM', AppointmentService::nextFreeChoice(strtotime('2026-12-29 09:02:00')));
        $this->assertSame('07:00 AM', AppointmentService::nextFreeChoice(strtotime('2026-12-29 03:10:00')));
        $this->assertSame('06:45 PM', AppointmentService::nextFreeChoice(strtotime('2026-12-29 23:40:00')));
    }

    public function testBadTimeAndPastDateAreRefused(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->book('p1', date('Y-m-d'), 'whenever');
    }

    public function testPastDateIsRefused(): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('already passed');
        $this->book('p1', date('Y-m-d', strtotime('-1 day')), '09:00 AM');
    }

    public function testSameClinicianCannotBeDoubleBooked(): void {
        $day = date('Y-m-d', strtotime('+3 days'));
        $this->book('p1', $day, '09:30 AM');
        try {
            $this->book('p2', $day, '9:45');
            $this->fail('An overlapping booking should be refused');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('already has someone', $e->getMessage());
        }
        $ok = $this->book('p2', $day, '10:00 AM');
        $this->assertSame('10:00 AM', $ok['time']);
        $this->assertSame('10:00 AM - 10:30 AM', $ok['time_slot']);
    }

    public function testOnlyTodaysBookingsJoinTheQueue(): void {
        $this->book('p1', date('Y-m-d', strtotime('+2 days')), '09:00 AM');
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM queue")->fetchColumn());

        $this->book('p2', date('Y-m-d'), '11:00 PM');
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM queue")->fetchColumn());
    }

    public function testArrivingTwiceDoesNotDuplicateTheQueue(): void {
        $this->assertTrue($this->svc->addToQueue('default-clinic', 'p1', 'Ana Ravu', 'MRN1', '09:00 AM', 'Dr. Patel'));
        $this->assertFalse($this->svc->addToQueue('default-clinic', 'p1', 'Ana Ravu', 'MRN1', '09:00 AM', 'Dr. Patel'));
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM queue")->fetchColumn());
    }

    public function testListIsOrderedByClockTimeNotByText(): void {
        $day = date('Y-m-d', strtotime('+5 days'));
        $this->book('p1', $day, '02:00 PM');
        $this->book('p2', $day, '09:30 AM');
        $times = array_column($this->svc->getAppointments($day, null, null, 'default-clinic'), 'time');
        $this->assertSame(['09:30 AM', '02:00 PM'], $times);
    }

    public function testEditKeepsTheSlotRules(): void {
        $day = date('Y-m-d', strtotime('+4 days'));
        $a = $this->book('p1', $day, '09:00 AM');
        $this->book('p2', $day, '10:00 AM');
        $this->svc->updateAppointment($a['id'], ['appointment_date' => $day, 'time' => '9.15am', 'type' => 'Consultation', 'status' => 'Scheduled'], 'default-clinic');
        $this->assertSame('09:15 AM', $this->svc->getAppointmentById($a['id'], 'default-clinic')['time']);
        $this->expectException(\InvalidArgumentException::class);
        $this->svc->updateAppointment($a['id'], ['appointment_date' => $day, 'time' => '10:15 AM', 'type' => 'Consultation', 'status' => 'Scheduled'], 'default-clinic');
    }
}
