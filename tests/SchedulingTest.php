<?php

namespace ClinicFlow\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use ClinicFlow\Services\AppointmentService;
use ClinicFlow\Services\AppointmentTypeService;
use ClinicFlow\Services\DoctorBlockService;
use ClinicFlow\Services\FrontDeskCallList;
use ClinicFlow\Services\CalendarGrid;
use ClinicFlow\Services\MigrationRunner;

/** Scheduling for a walk-in / phone-booking clinic: types, call list, grid, repeats, blocks. */
class SchedulingTest extends TestCase {
    private PDO $pdo;
    private AppointmentService $svc;
    private const T = 'default-clinic';

    protected function setUp(): void {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        require_once __DIR__ . '/../config/database.php';
        \executeAutoSchemaMigrations($this->pdo);
        (new MigrationRunner($this->pdo))->run();
        $this->pdo->exec("INSERT INTO patients (id, tenant_id, mrn, first_name, last_name, dob, age, gender, phone, registration_date) VALUES ('p1', 'default-clinic', 'MRN1', 'Ana', 'Ravu', '1990-01-01', 36, 'Female', '999 1111', '2025-01-01')");
        $this->pdo->exec("INSERT INTO patients (id, tenant_id, mrn, first_name, last_name, dob, age, gender, phone, registration_date) VALUES ('p2', 'default-clinic', 'MRN2', 'Sam', 'Naidu', '1985-05-05', 41, 'Male', '999 2222', '2025-01-01')");
        $this->pdo->exec("INSERT INTO doctors (id, tenant_id, name, specialty) VALUES ('d1', 'default-clinic', 'Dr. Patel', 'General')");
        $this->pdo->exec("INSERT INTO doctors (id, tenant_id, name, specialty) VALUES ('d2', 'default-clinic', 'Dr. Lal', 'General')");
        $this->svc = new AppointmentService($this->pdo);
    }

    private function book(string $date, string $time, string $type = 'Consultation', string $patient = 'p1', string $doctor = 'd1', array $extra = []): array {
        return $this->svc->scheduleAppointment($extra + [
            'patient_id' => $patient, 'doctor_id' => $doctor, 'doctor_name' => $doctor === 'd1' ? 'Dr. Patel' : 'Dr. Lal',
            'appointment_date' => $date, 'time' => $time, 'type' => $type,
        ], self::T);
    }

    private function day(int $plus): string { return date('Y-m-d', strtotime(sprintf('%+d days', $plus))); }

    // ---- appointment types -------------------------------------------------------------

    public function testTheSixOriginalTypesAreSeeded(): void {
        $types = (new AppointmentTypeService($this->pdo))->all(self::T);
        $this->assertSame(['Consultation', 'Follow-up', 'Routine Check', 'Urgent Care', 'Lab Results', 'Physical Exam'], array_column($types, 'name'));
        foreach ($types as $t) { $this->assertSame(30, (int) $t['duration_minutes']); }
    }

    public function testAClinicWithNoTypesGetsTheSixOnFirstUse(): void {
        $svc = new AppointmentTypeService($this->pdo);
        $this->assertCount(6, $svc->active('brand-new-clinic'));
        $this->assertCount(6, $svc->active('brand-new-clinic'), 'seeding happens once');
    }

    public function testTypesAreSavedAndValidated(): void {
        $svc = new AppointmentTypeService($this->pdo);
        $id = $svc->save(self::T, null, 'Vaccination', 15, '#00aa11', true);
        $row = $svc->find(self::T, $id);
        $this->assertSame('Vaccination', $row['name']);
        $this->assertSame(15, (int) $row['duration_minutes']);
        foreach ([['', 30, '#112233'], ['Bad length', 0, '#112233'], ['Bad length', 600, '#112233'], ['Bad colour', 30, 'red'], ['Consultation', 30, '#112233']] as [$n, $m, $c]) {
            try {
                $svc->save(self::T, null, $n, $m, $c, true);
                $this->fail("'$n' / $m / $c should be refused");
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testRenamingATypeKeepsExistingAppointmentsOnIt(): void {
        $svc = new AppointmentTypeService($this->pdo);
        $a = $this->book($this->day(3), '09:00 AM', 'Follow-up');
        $id = $svc->find(self::T, $svc->idByName(self::T, 'Follow-up'))['id'];
        $svc->save(self::T, $id, 'Review', 30, '#0d9488', true);
        $this->assertSame('Review', $this->svc->getAppointmentById($a['id'], self::T)['type']);
    }

    public function testTypeLengthDrivesTheSlotAndTheClashCheck(): void {
        (new AppointmentTypeService($this->pdo))->save(self::T, null, 'Long consult', 60, '#112233', true);
        $day = $this->day(3);
        $a = $this->book($day, '09:00 AM', 'Long consult');
        $this->assertSame('09:00 AM - 10:00 AM', $a['time_slot']);
        $this->assertSame(60, (int) $a['duration_minutes']);
        try {
            $this->book($day, '09:30 AM', 'Consultation', 'p2');
            $this->fail('9:30 is inside the hour-long visit');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('already has someone', $e->getMessage());
        }
        $this->assertSame('10:00 AM', $this->book($day, '10:00 AM', 'Consultation', 'p2')['time']);
    }

    public function testAShorterVisitIsNotBlockedByTheOldThirtyMinuteRule(): void {
        (new AppointmentTypeService($this->pdo))->save(self::T, null, 'Quick check', 15, '#112233', true);
        $day = $this->day(3);
        $this->book($day, '09:00 AM', 'Quick check');
        $this->assertSame('09:15 AM', $this->book($day, '09:15 AM', 'Quick check', 'p2')['time']);
    }

    public function testUnknownTypeFallsBackToThirtyMinutes(): void {
        $a = $this->book($this->day(3), '09:00 AM', 'Something old');
        $this->assertSame('09:00 AM - 09:30 AM', $a['time_slot']);
        $this->assertSame(AppointmentService::SLOT_MINUTES, 30);
    }

    public function testInactiveTypesAreNotOfferedButStillCountForOldBookings(): void {
        $svc = new AppointmentTypeService($this->pdo);
        $id = $svc->idByName(self::T, 'Lab Results');
        $svc->save(self::T, $id, 'Lab Results', 30, '#d97706', false);
        $this->assertNotContains('Lab Results', array_column($svc->active(self::T), 'name'));
        $this->assertContains('Lab Results', array_column($svc->all(self::T), 'name'));
    }

    // ---- unavailable blocks ------------------------------------------------------------

    public function testLunchBlockStopsBookingsThatTouchIt(): void {
        $day = $this->day(3);
        (new DoctorBlockService($this->pdo))->add(self::T, 'd1', $day, $day, '12:00 PM', '01:00 PM', 'Lunch');
        foreach (['12:00 PM', '12:30 PM', '11:45 AM'] as $t) {
            try {
                $this->book($day, $t);
                $this->fail("$t should clash with lunch");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('Lunch', $e->getMessage());
            }
        }
        $this->assertSame('11:30 AM', $this->book($day, '11:30 AM')['time']);
        $this->assertSame('01:00 PM', $this->book($day, '01:00 PM', 'Consultation', 'p2')['time']);
        $this->assertSame('12:30 PM', $this->book($day, '12:30 PM', 'Consultation', 'p2', 'd2')['time'], 'another clinician is not affected');
    }

    public function testLeaveBlocksWholeDaysInARange(): void {
        (new DoctorBlockService($this->pdo))->add(self::T, 'd1', $this->day(5), $this->day(7), '', '', 'Leave');
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Leave');
        $this->book($this->day(6), '10:00 AM');
    }

    public function testDayOutsideTheLeaveIsFine(): void {
        (new DoctorBlockService($this->pdo))->add(self::T, 'd1', $this->day(5), $this->day(7), '', '', 'Leave');
        $this->assertSame('10:00 AM', $this->book($this->day(8), '10:00 AM')['time']);
    }

    public function testBlockInputIsChecked(): void {
        $b = new DoctorBlockService($this->pdo);
        $d = $this->day(3);
        foreach ([['d1', $d, $this->day(2), '', ''], ['d1', $d, $d, '02:00 PM', '01:00 PM'], ['d1', $d, $d, 'noon', ''], ['nobody', $d, $d, '', '']] as [$doc, $f, $t, $s, $e]) {
            try { $b->add(self::T, $doc, $f, $t, $s, $e, 'x'); $this->fail('should be refused'); } catch (\InvalidArgumentException $ex) { $this->assertTrue(true); }
        }
    }

    public function testBlocksCanBeRemovedAndListedPerClinic(): void {
        $b = new DoctorBlockService($this->pdo);
        $d = $this->day(3);
        $id = $b->add(self::T, 'd1', $d, $d, '12:00 PM', '01:00 PM', 'Lunch');
        $this->assertCount(1, $b->upcoming(self::T));
        $this->assertCount(0, $b->upcoming('other-clinic'));
        $this->assertFalse($b->remove('other-clinic', $id));
        $this->assertTrue($b->remove(self::T, $id));
        $this->assertSame('12:00 PM', $this->book($d, '12:00 PM')['time']);
    }

    public function testAddingABlockCountsBookingsAlreadyInIt(): void {
        $d = $this->day(3);
        $this->book($d, '12:15 PM');
        $b = new DoctorBlockService($this->pdo);
        $this->assertSame(1, $b->bookingsInside(self::T, 'd1', $d, $d, 12 * 60, 13 * 60));
    }

    // ---- repeats ----------------------------------------------------------------------

    public function testRepeatDates(): void {
        $this->assertSame(['2027-01-05', '2027-01-12', '2027-01-19'], AppointmentService::repeatDates('2027-01-05', 'weekly', 3));
        $this->assertSame(['2027-01-05', '2027-01-19'], AppointmentService::repeatDates('2027-01-05', 'fortnightly', 2));
        $this->assertSame(['2027-01-31', '2027-02-28', '2027-03-31'], AppointmentService::repeatDates('2027-01-31', 'monthly', 3));
        $this->assertSame(['2027-01-05'], AppointmentService::repeatDates('2027-01-05', 'none', 5));
        $this->assertCount(26, AppointmentService::repeatDates('2027-01-05', 'weekly', 500), 'capped at 26');
    }

    public function testWeeklySeriesSharesOneSeriesId(): void {
        $r = $this->svc->scheduleSeries(['patient_id' => 'p1', 'doctor_id' => 'd1', 'doctor_name' => 'Dr. Patel', 'appointment_date' => $this->day(2), 'time' => '09:00 AM', 'type' => 'Follow-up'], 'weekly', 4, self::T);
        $this->assertCount(4, $r['created']);
        $this->assertSame([], $r['skipped']);
        $ids = array_unique(array_column($r['created'], 'series_id'));
        $this->assertCount(1, $ids);
        $this->assertNotEmpty($ids[0]);
        $dates = array_column($r['created'], 'appointment_date');
        $this->assertSame([$this->day(2), $this->day(9), $this->day(16), $this->day(23)], $dates);
    }

    public function testClashingOccurrencesAreSkippedAndReported(): void {
        $this->book($this->day(9), '09:00 AM', 'Consultation', 'p2');
        (new DoctorBlockService($this->pdo))->add(self::T, 'd1', $this->day(16), $this->day(16), '', '', 'Leave');
        $r = $this->svc->scheduleSeries(['patient_id' => 'p1', 'doctor_id' => 'd1', 'doctor_name' => 'Dr. Patel', 'appointment_date' => $this->day(2), 'time' => '09:00 AM', 'type' => 'Consultation'], 'weekly', 4, self::T);
        $this->assertCount(2, $r['created']);
        $this->assertCount(2, $r['skipped']);
        $this->assertSame($this->day(9), $r['skipped'][0]['date']);
        $this->assertStringContainsString('already has someone', $r['skipped'][0]['reason']);
        $this->assertStringContainsString('Leave', $r['skipped'][1]['reason']);
    }

    public function testNoRepeatIsASingleBookingWithoutASeries(): void {
        $r = $this->svc->scheduleSeries(['patient_id' => 'p1', 'doctor_id' => 'd1', 'doctor_name' => 'Dr. Patel', 'appointment_date' => $this->day(2), 'time' => '09:00 AM', 'type' => 'Consultation'], 'none', 1, self::T);
        $this->assertCount(1, $r['created']);
        $this->assertEmpty($r['created'][0]['series_id']);
    }

    public function testASeriesWhereNothingCanBeBookedSaysSo(): void {
        $d = $this->day(2);
        (new DoctorBlockService($this->pdo))->add(self::T, 'd1', $d, $this->day(40), '', '', 'Leave');
        $this->expectException(\InvalidArgumentException::class);
        $this->svc->scheduleSeries(['patient_id' => 'p1', 'doctor_id' => 'd1', 'doctor_name' => 'Dr. Patel', 'appointment_date' => $d, 'time' => '09:00 AM', 'type' => 'Consultation'], 'weekly', 3, self::T);
    }

    public function testCancelOneOrTheRestOfASeries(): void {
        $r = $this->svc->scheduleSeries(['patient_id' => 'p1', 'doctor_id' => 'd1', 'doctor_name' => 'Dr. Patel', 'appointment_date' => $this->day(2), 'time' => '09:00 AM', 'type' => 'Consultation'], 'weekly', 4, self::T);
        $ids = array_column($r['created'], 'id');
        $this->assertSame(1, $this->svc->cancelAppointment($ids[1], 'one', self::T));
        $status = fn() => array_column($this->pdo->query("SELECT id, status FROM appointments ORDER BY appointment_date")->fetchAll(), 'status', 'id');
        $this->assertSame('Cancelled', $status()[$ids[1]]);
        $this->assertNotSame('Cancelled', $status()[$ids[2]]);
        $this->assertSame(2, $this->svc->cancelAppointment($ids[2], 'rest', self::T));
        $s = $status();
        $this->assertNotSame('Cancelled', $s[$ids[0]], 'earlier ones are kept');
        $this->assertSame('Cancelled', $s[$ids[3]]);
    }

    public function testCancelRestOnASingleAppointmentCancelsJustIt(): void {
        $a = $this->book($this->day(3), '09:00 AM');
        $this->assertSame(1, $this->svc->cancelAppointment($a['id'], 'rest', self::T));
        $this->assertSame(0, $this->svc->cancelAppointment($a['id'], 'one', self::T), 'already cancelled');
    }

    public function testCancelledAppointmentFreesTheSlot(): void {
        $a = $this->book($this->day(3), '09:00 AM');
        $this->svc->cancelAppointment($a['id'], 'one', self::T);
        $this->assertSame('09:00 AM', $this->book($this->day(3), '09:00 AM', 'Consultation', 'p2')['time']);
    }

    // ---- front desk call list -----------------------------------------------------------

    private function fixedNow(): int { return strtotime(date('Y-m-d') . ' 10:00:00'); }

    public function testCallListHasTomorrowAndTodaysUpcomingWithPhones(): void {
        $today = date('Y-m-d');
        $tomorrow = $this->day(1);
        $this->insertAppt('a-past', $today, '08:00 AM', 'Waiting');
        $this->insertAppt('a-soon', $today, '11:00 AM', 'Waiting', 'p2');
        $this->insertAppt('a-tom', $tomorrow, '09:00 AM', 'Scheduled');
        $this->insertAppt('a-later', $this->day(2), '09:00 AM', 'Scheduled');
        $this->insertAppt('a-cancel', $tomorrow, '10:00 AM', 'Cancelled');
        $rows = (new FrontDeskCallList($this->pdo))->toCall(self::T, $this->fixedNow());
        $this->assertSame(['a-soon', 'a-tom'], array_column($rows, 'id'));
        $this->assertSame('999 2222', $rows[0]['phone']);
        $this->assertSame('Dr. Patel', $rows[0]['doctor_name']);
    }

    public function testCallListSkipsPeopleAlreadyWaitingInTheClinic(): void {
        $this->insertAppt('a-soon', date('Y-m-d'), '11:00 AM', 'Waiting', 'p2');
        $this->pdo->exec("INSERT INTO queue (id, tenant_id, patient_id, patient_name, mrn, time, doctor_name, status) VALUES ('q1', 'default-clinic', 'p2', 'Sam Naidu', 'MRN2', '11:00 AM', 'Dr. Patel', 'Waiting')");
        $this->assertSame([], (new FrontDeskCallList($this->pdo))->toCall(self::T, $this->fixedNow()));
    }

    public function testCallOutcomesAreStoredPerAppointment(): void {
        $this->insertAppt('a-tom', $this->day(1), '09:00 AM', 'Scheduled');
        $list = new FrontDeskCallList($this->pdo);
        $this->assertTrue($list->record(self::T, 'a-tom', 'no_answer', 'Left voicemail'));
        $row = $this->svc->getAppointmentById('a-tom', self::T);
        $this->assertSame('no_answer', $row['call_status']);
        $this->assertSame('Left voicemail', $row['call_note']);
        $this->assertNotEmpty($row['call_updated_at']);
        $this->assertTrue($list->record(self::T, 'a-tom', 'confirmed', ''));
        $this->assertSame('confirmed', $this->svc->getAppointmentById('a-tom', self::T)['call_status']);
        $this->assertSame('a-tom', $list->toCall(self::T, $this->fixedNow())[0]['id'], 'stays listed so the desk can see it was confirmed');
    }

    public function testCallOutcomeRefusesUnknownOutcomeAndOtherClinics(): void {
        $this->insertAppt('a-tom', $this->day(1), '09:00 AM', 'Scheduled');
        $list = new FrontDeskCallList($this->pdo);
        $this->assertFalse($list->record(self::T, 'a-tom', 'sent_sms', ''));
        $this->assertFalse($list->record('other-clinic', 'a-tom', 'confirmed', ''));
        $this->assertNull($this->svc->getAppointmentById('a-tom', self::T)['call_status']);
    }

    public function testMissedAreThoseAlreadyPastAndNotArrived(): void {
        $today = date('Y-m-d');
        $this->insertAppt('m-yest', $this->day(-1), '09:00 AM', 'Waiting');
        $this->insertAppt('m-today', $today, '08:00 AM', 'Scheduled', 'p2');
        $this->insertAppt('m-done', $this->day(-1), '10:00 AM', 'Completed');
        $this->insertAppt('m-cancel', $this->day(-1), '11:00 AM', 'Cancelled');
        $this->insertAppt('m-arrived', $this->day(-1), '12:00 PM', 'Arrived');
        $this->insertAppt('m-old', $this->day(-40), '09:00 AM', 'Scheduled');
        $this->insertAppt('m-future', $today, '11:00 AM', 'Scheduled');
        $ids = array_column((new FrontDeskCallList($this->pdo))->missed(self::T, $this->fixedNow()), 'id');
        sort($ids);
        $this->assertSame(['m-today', 'm-yest'], $ids);
    }

    public function testMarkingMissedMovesToCallAgainUntilCalled(): void {
        $this->insertAppt('m-yest', $this->day(-1), '09:00 AM', 'Waiting');
        $list = new FrontDeskCallList($this->pdo);
        $this->assertTrue($list->record(self::T, 'm-yest', 'missed', ''));
        $row = $this->svc->getAppointmentById('m-yest', self::T);
        $this->assertSame('Missed', $row['status']);
        $this->assertSame('call_again', $row['call_status']);
        $this->assertCount(1, $list->missed(self::T, $this->fixedNow()));
        $list->record(self::T, 'm-yest', 'no_answer', '');
        $this->assertCount(1, $list->missed(self::T, $this->fixedNow()), 'still to ring');
        $list->record(self::T, 'm-yest', 'confirmed', 'Will rebook');
        $this->assertCount(0, $list->missed(self::T, $this->fixedNow()), 'spoken to, so off the list');
    }

    public function testMissedAppointmentFreesTheSlot(): void {
        $d = $this->day(3);
        $a = $this->book($d, '09:00 AM');
        $this->pdo->exec("UPDATE appointments SET status = 'Missed' WHERE id = '{$a['id']}'");
        $this->assertSame('09:00 AM', $this->book($d, '09:00 AM', 'Consultation', 'p2')['time']);
    }

    public function testCallListNeverMixesClinics(): void {
        $this->insertAppt('a-tom', $this->day(1), '09:00 AM', 'Scheduled');
        $this->assertSame([], (new FrontDeskCallList($this->pdo))->toCall('other-clinic', $this->fixedNow()));
    }

    private function insertAppt(string $id, string $date, string $time, string $status, string $patient = 'p1'): void {
        $s = $this->pdo->prepare("INSERT INTO appointments (id, tenant_id, patient_id, patient_name, patient_mrn, doctor_id, doctor_name, appointment_date, time, time_slot, type, status) VALUES (?, 'default-clinic', ?, 'Name', 'MRN', 'd1', 'Dr. Patel', ?, ?, ?, 'Consultation', ?)");
        $s->execute([$id, $patient, $date, $time, $time, $status]);
    }

    // ---- calendar grid ----------------------------------------------------------------

    public function testGridRowsAndSpans(): void {
        // 07:00 is row 1; 15-minute rows
        $this->assertSame(1, CalendarGrid::rowFor(7 * 60));
        $this->assertSame(5, CalendarGrid::rowFor(8 * 60));
        $this->assertSame(2, CalendarGrid::spanFor(30));
        $this->assertSame(1, CalendarGrid::spanFor(10), 'never thinner than one row');
        $this->assertSame(CalendarGrid::rowCount(), (CalendarGrid::END_MINUTE - CalendarGrid::START_MINUTE) / CalendarGrid::STEP);
    }

    public function testWeekStartsOnMonday(): void {
        $this->assertSame('2026-12-28', CalendarGrid::weekStart('2026-12-31'));
        $this->assertSame('2026-12-28', CalendarGrid::weekStart('2026-12-28'));
        $this->assertSame('2026-12-28', CalendarGrid::weekStart('2027-01-03'));
        $this->assertSame(CalendarGrid::weekStart(date('Y-m-d')), CalendarGrid::weekStart('rubbish'));
    }

    public function testDayItemsPlaceAppointmentsAndBlocks(): void {
        $d = $this->day(3);
        $this->book($d, '09:30 AM', 'Consultation');
        (new DoctorBlockService($this->pdo))->add(self::T, 'd1', $d, $d, '12:00 PM', '01:00 PM', 'Lunch');
        $items = CalendarGrid::itemsFor($this->pdo, self::T, $d, $d);
        $this->assertCount(2, $items);
        $byKind = array_column($items, null, 'kind');
        $this->assertSame(CalendarGrid::rowFor(9 * 60 + 30), $byKind['appointment']['row']);
        $this->assertSame(2, $byKind['appointment']['span']);
        $this->assertSame('#2563eb', $byKind['appointment']['color']);
        $this->assertSame(4, $byKind['block']['span']);
        $this->assertSame('Lunch', $byKind['block']['label']);
    }

    public function testCancelledAppointmentsAreLeftOffTheGrid(): void {
        $d = $this->day(3);
        $a = $this->book($d, '09:30 AM');
        $this->svc->cancelAppointment($a['id'], 'one', self::T);
        $this->assertSame([], CalendarGrid::itemsFor($this->pdo, self::T, $d, $d));
    }

    // ---- wiring (pages, actions, access, no inline code) ----------------------------------

    public function testNewActionsAreMappedForAccess(): void {
        $src = (string) file_get_contents(__DIR__ . '/../includes/access.php');
        foreach (['actions/appointment_call.php', 'actions/appointment_type_save.php', 'actions/doctor_block_save.php'] as $f) {
            $this->assertStringContainsString("'$f'", $src, "$f needs an access rule");
            $code = (string) file_get_contents(__DIR__ . '/../' . $f);
            $this->assertStringContainsString('verifyCsrf', $code . (str_contains($code, 'validateCsrfRequest') ? 'verifyCsrf' : ''));
            $this->assertStringContainsString("'POST'", $code, "$f must only accept POST");
        }
    }

    public function testThePagesCarryNoInlineStylesOrHandlers(): void {
        foreach (['appointment.php', 'appointment_types.php', 'includes/front_desk_calls.php', 'includes/appointment_calendar.php'] as $f) {
            $s = (string) file_get_contents(__DIR__ . '/../' . $f);
            $this->assertSame(0, preg_match('/\sstyle\s*=\s*["\']/i', $s), "$f has style=");
            $this->assertSame(0, preg_match('/\son[a-z]+\s*=\s*["\']/i', $s), "$f has an inline handler");
        }
    }

    public function testCallListSendsNothing(): void {
        foreach (['src/Services/FrontDeskCallList.php', 'actions/appointment_call.php', 'includes/front_desk_calls.php'] as $f) {
            $s = (string) file_get_contents(__DIR__ . '/../' . $f);
            $this->assertDoesNotMatchRegularExpression('/mail\(|EmailService|sendSms|sms/i', $s, "$f must not message patients");
        }
    }
}
