<?php

namespace ClinicFlow\Tests;

use ClinicFlow\Services\MigrationRunner;
use ClinicFlow\Services\ReportsService;
use PDO;
use PHPUnit\Framework\TestCase;

class ReportsServiceTest extends TestCase
{
    private PDO $pdo;
    private ReportsService $svc;
    private const T = 'default-clinic';

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        require_once __DIR__ . '/../config/database.php';
        \executeAutoSchemaMigrations($this->pdo);
        (new MigrationRunner($this->pdo))->run();
        // location_id is added by the 2026_11_01 migration; sqlite test runs may skip it
        foreach (['invoices', 'appointments'] as $table) {
            $cols = array_column($this->pdo->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC), 'name');
            if (!in_array('location_id', $cols, true)) {
                $this->pdo->exec("ALTER TABLE $table ADD COLUMN location_id VARCHAR(50) NULL");
            }
        }
        $this->svc = new ReportsService($this->pdo);

        $this->patient('p1', 'MRN-1', 'Ana', 'Ravu', '7770001', '2026-01-10', self::T);
        $this->patient('p2', 'MRN-2', 'Joe', 'Kumar', '7770002', '2026-02-05', self::T);
        $this->patient('p3', 'MRN-3', 'Mere', 'Tui', '7770003', '2026-02-20', self::T);
        $this->patient('x1', 'MRN-9', 'Other', 'Clinic', '9999999', '2026-02-20', 'other-clinic');

        // Jan: Sale 100 fully paid cash; Feb: Sale 200 paid 50 card, 150 owed (due long ago); Feb refund 30
        $this->invoice('i1', 'INV-1', 'p1', '2026-01-15', '2026-02-14', 100, 'Paid', 0, 0, 'Sale', [['type' => 'Cash', 'amount' => 100]]);
        $this->invoice('i2', 'INV-2', 'p2', '2026-02-10', '2026-02-24', 200, 'Pending', 0, 150, 'Sale', [['type' => 'Card', 'amount' => 50]]);
        $this->invoice('i3', 'INV-3', 'p1', '2026-02-12', '2026-02-26', 30, 'Paid', 0, 0, 'Refund', [['type' => 'Cash', 'amount' => 30]]);
        $this->invoice('i4', 'INV-4', 'p3', '2026-02-12', '2026-02-26', 999, 'Cancelled', 0, 999, 'Sale', []);
        $this->invoice('i5', 'INV-5', 'x1', '2026-02-12', '2026-02-26', 5000, 'Pending', 0, 5000, 'Sale', [], 'other-clinic');

        $this->appt('a1', 'p1', 'd1', 'Dr A', '2026-01-15', 'Completed');
        $this->appt('a2', 'p2', 'd1', 'Dr A', '2026-02-10', 'Completed');
        $this->appt('a3', 'p3', 'd2', 'Dr B', '2026-02-11', 'Completed'); // no invoice
        $this->appt('a4', 'p3', 'd2', 'Dr B', '2026-02-14', 'No Show');
        $this->appt('a5', 'p2', 'd2', 'Dr B', '2026-02-15', 'Scheduled'); // past, never closed
        $this->appt('a6', 'p1', 'd1', 'Dr A', '2026-12-30', 'Scheduled'); // upcoming
        $this->appt('a7', 'x1', 'd9', 'Dr Z', '2026-02-10', 'Completed', 'other-clinic');
    }

    private function patient(string $id, string $mrn, string $f, string $l, string $phone, string $reg, string $tenant): void
    {
        $this->pdo->prepare("INSERT INTO patients (id, tenant_id, mrn, first_name, last_name, dob, age, gender, phone, registration_date, is_active) VALUES (?,?,?,?,?,?,?,?,?,?,1)")
            ->execute([$id, $tenant, $mrn, $f, $l, '1990-01-01', 36, 'Female', $phone, $reg]);
    }

    private function invoice(string $id, string $no, string $pid, string $date, string $due, float $amt, string $status, float $ins, float $owed, string $txn, array $pay, string $tenant = self::T, ?string $loc = null): void
    {
        $this->pdo->prepare("INSERT INTO invoices (id, tenant_id, invoice_number, patient_id, patient_name, patient_mrn, service_date, due_date, amount, status, insurance_covered, patient_owed, invoice_type, transaction_type, payment_methods, location_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,'Normal',?,?,?)")
            ->execute([$id, $tenant, $no, $pid, 'Name ' . $pid, 'M', $date, $due, $amt, $status, $ins, $owed, $txn, json_encode($pay), $loc]);
    }

    private function appt(string $id, string $pid, string $did, string $dname, string $date, string $status, string $tenant = self::T, ?string $loc = null): void
    {
        $this->pdo->prepare("INSERT INTO appointments (id, tenant_id, patient_id, patient_name, patient_mrn, doctor_id, doctor_name, appointment_date, time, time_slot, type, status, location_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)")
            ->execute([$id, $tenant, $pid, 'Name ' . $pid, 'M', $did, $dname, $date, '09:00', '09:00', 'Consultation', $status, $loc]);
    }

    public function testRevenueByMonthSplitsRaisedPaidAndRefunds(): void
    {
        $rows = $this->svc->revenueByMonth(self::T, '2026-01-01', '2026-02-28');
        $this->assertSame(['2026-01', '2026-02'], array_column($rows, 'month'));
        $this->assertEquals(100.0, $rows[0]['raised']);
        $this->assertEquals(100.0, $rows[0]['paid']);
        $this->assertEquals(200.0, $rows[1]['raised']);   // cancelled and other tenant excluded
        $this->assertEquals(50.0, $rows[1]['paid']);
        $this->assertEquals(30.0, $rows[1]['refunds']);
        $this->assertEquals(150.0, $rows[1]['outstanding']);
    }

    public function testDebtorsAgingBucketsPerPatientWithPhone(): void
    {
        $r = $this->svc->debtorsAging(self::T, '2026-05-15');
        $this->assertCount(1, $r['rows']);
        $this->assertSame('7770002', $r['rows'][0]['phone']);
        $this->assertEquals(150.0, $r['rows'][0]['over_60']);
        $this->assertEquals(150.0, $r['totals']['total']);

        $r = $this->svc->debtorsAging(self::T, '2026-02-20'); // 4 days past due 2026-02-24? no: not yet due
        $this->assertEquals(150.0, $r['rows'][0]['current']);
        $r = $this->svc->debtorsAging(self::T, '2026-03-10'); // 14 days past due
        $this->assertEquals(150.0, $r['rows'][0]['d1_30']);
        $r = $this->svc->debtorsAging(self::T, '2026-04-10'); // 45 days
        $this->assertEquals(150.0, $r['rows'][0]['d31_60']);
    }

    public function testAppointmentsByMonthAndStatus(): void
    {
        $rows = $this->svc->appointmentsByMonthStatus(self::T, '2026-01-01', '2026-02-28');
        $feb = array_values(array_filter($rows, fn($r) => $r['month'] === '2026-02'));
        $by = array_column($feb, 'count', 'status');
        $this->assertSame(2, $by['Completed']);
        $this->assertSame(1, $by['No Show']);
        $this->assertSame(1, $by['Scheduled']);
    }

    public function testMissedAppointmentsIncludeNoShowAndStaleScheduled(): void
    {
        $rows = $this->svc->missedAppointments(self::T, '2026-01-01', '2026-02-28', null, '2026-03-01');
        $this->assertEqualsCanonicalizing(['a4', 'a5'], array_column($rows, 'id'));
        $this->assertNotEmpty($rows[0]['phone']);
    }

    public function testUninvoicedCompletedAppointments(): void
    {
        $rows = $this->svc->uninvoicedVisits(self::T, '2026-01-01', '2026-02-28');
        $this->assertSame(['a3'], array_column($rows, 'id'));
    }

    public function testPractitionerPerformance(): void
    {
        $rows = $this->svc->practitionerPerformance(self::T, '2026-01-01', '2026-02-28');
        $by = array_column($rows, null, 'doctor_name');
        $this->assertSame(2, $by['Dr A']['appointments']);
        $this->assertSame(2, $by['Dr A']['patients_seen']);
        $this->assertEquals(300.0, $by['Dr A']['revenue']);
        $this->assertSame(3, $by['Dr B']['appointments']);
        $this->assertEquals(0.0, $by['Dr B']['revenue']);
        $this->assertArrayNotHasKey('Dr Z', $by);
    }

    public function testPatientsWithoutUpcomingAppointment(): void
    {
        $rows = $this->svc->patientsWithoutUpcoming(self::T, '2026-03-01');
        $ids = array_column($rows, 'id');
        $this->assertContains('p2', $ids);
        $this->assertContains('p3', $ids);
        $this->assertNotContains('p1', $ids);   // has a booking on 2026-12-30
        $this->assertNotContains('x1', $ids);
        $p2 = array_values(array_filter($rows, fn($r) => $r['id'] === 'p2'))[0];
        $this->assertSame('2026-02-10', $p2['last_visit']);
        $this->assertSame('7770002', $p2['phone']);
    }

    public function testNewAndTotalPatientsByMonth(): void
    {
        $rows = $this->svc->patientsByMonth(self::T, '2026-01-01', '2026-02-28');
        $this->assertSame(1, $rows[0]['new']);
        $this->assertSame(1, $rows[0]['total']);
        $this->assertSame(2, $rows[1]['new']);
        $this->assertSame(3, $rows[1]['total']);
    }

    public function testPaymentsByMethodAndDay(): void
    {
        $r = $this->svc->paymentsSummary(self::T, '2026-01-01', '2026-02-28');
        $this->assertEquals(70.0, $r['by_method']['Cash']);   // 100 in, 30 refunded
        $this->assertEquals(50.0, $r['by_method']['Card']);
        $this->assertEquals(120.0, $r['total']);
        $feb12 = array_values(array_filter($r['by_day'], fn($d) => $d['date'] === '2026-02-12'))[0];
        $this->assertEquals(-30.0, $feb12['Cash']);
    }

    public function testLocationFilterNarrowsInvoicesAndAppointments(): void
    {
        $this->pdo->exec("UPDATE invoices SET location_id = 'L1' WHERE id = 'i1'");
        $rows = $this->svc->revenueByMonth(self::T, '2026-01-01', '2026-02-28', 'L1');
        $this->assertCount(1, $rows);
        $this->assertEquals(100.0, $rows[0]['raised']);
    }

    public function testCsvCellGuardsFormulaInjection(): void
    {
        $this->assertSame("'=1+1", ReportsService::csvCell('=1+1'));
        $this->assertSame("'+5", ReportsService::csvCell('+5'));
        $this->assertSame("'-5", ReportsService::csvCell('-5'));
        $this->assertSame("'@x", ReportsService::csvCell('@x'));
        $this->assertSame('Ana', ReportsService::csvCell('Ana'));
        $this->assertSame(12.5, ReportsService::csvCell(12.5));
        $this->assertSame(-3.0, ReportsService::csvCell(-3.0));
    }

    public function testEveryQueryNamesTheTenant(): void
    {
        $this->assertSame([], $this->svc->revenueByMonth('nobody', '2026-01-01', '2026-12-31'));
        $this->assertSame([], $this->svc->debtorsAging('nobody', '2026-04-01')['rows']);
        $this->assertSame([], $this->svc->practitionerPerformance('nobody', '2026-01-01', '2026-12-31'));
        $this->assertSame([], $this->svc->patientsWithoutUpcoming('nobody', '2026-03-01'));
    }

    public function testBuildGivesATableForEveryReport(): void
    {
        foreach (array_keys(ReportsService::catalogue()) as $key) {
            $t = $this->svc->build($key, self::T, '2026-01-01', '2026-02-28', null, '2026-03-01');
            $this->assertNotNull($t, $key);
            $this->assertNotEmpty($t['columns'], $key);
            $this->assertIsArray($t['rows'], $key);
        }
        $this->assertNull($this->svc->build('bogus', self::T, '2026-01-01', '2026-02-28'));
        $rev = $this->svc->build('revenue', self::T, '2026-01-01', '2026-02-28');
        $this->assertEquals(300.0, $rev['totals']['raised']);
        $pay = $this->svc->build('payments', self::T, '2026-01-01', '2026-02-28');
        $this->assertSame(['date', 'Card', 'Cash', 'total'], array_column($pay['columns'], 0));
    }

    public function testCatalogueLeavesReferralSourcesToTheirOwnPage(): void
    {
        $this->assertArrayNotHasKey('referrals', ReportsService::catalogue());
        $this->assertArrayNotHasKey('expenses', ReportsService::catalogue());
    }
}
