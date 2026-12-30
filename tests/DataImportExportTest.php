<?php
declare(strict_types=1);

namespace Tests;

use ClinicFlow\Services\CsvSafe;
use ClinicFlow\Services\DataExport;
use ClinicFlow\Services\MigrationRunner;
use ClinicFlow\Services\PatientCsvImport;
use ClinicFlow\Services\PatientIdentifiers;
use ClinicFlow\Shared\TenantContext;
use PDO;
use PHPUnit\Framework\TestCase;

final class DataImportExportTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        require_once __DIR__ . '/../config/database.php';
        \executeAutoSchemaMigrations($this->pdo);
        (new MigrationRunner($this->pdo, dirname(__DIR__) . '/database/migrations'))->run();
        TenantContext::setTenantId('clinic-a');
        $_SESSION = ['user_id' => 'u1', 'user_name' => 'Admin Person', 'user_role' => 'Administrator'];
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        $_SESSION = [];
    }

    private function csv(array $rows): array
    {
        $out = fopen('php://memory', 'w+');
        foreach ($rows as $r) { fputcsv($out, $r, ',', '"', ''); }
        rewind($out);
        $text = stream_get_contents($out);
        return PatientCsvImport::parseString($text);
    }

    private function importer(string $tenant = 'clinic-a'): PatientCsvImport
    {
        return new PatientCsvImport($this->pdo, $tenant);
    }

    private function seedPatient(string $tenant, string $id, string $mrn, string $first, string $last, string $dob, array $extra = []): void
    {
        $this->pdo->prepare('INSERT INTO patients (id, tenant_id, mrn, first_name, last_name, dob, age, gender, phone, email, registration_date) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$id, $tenant, $mrn, $first, $last, $dob, 40, 'Female', $extra['phone'] ?? null, $extra['email'] ?? null, '2020-01-01']);
    }

    private function clinikoFile(): array
    {
        return $this->csv([
            ['First name', 'Last name', 'Date of birth', 'Email', 'Mobile', 'Phone', 'Address', 'City', 'Postcode', 'Gender', 'Notes', 'Medicare', 'Emergency contact'],
            ['Mere', 'Tuilagi', '25/12/1980', 'mere@example.com', '+679 998 1234', '', '12 Ra St', 'Lautoka', '', 'Female', 'Prefers mornings', 'MC-1001', 'Jone Tuilagi'],
            ['Josefa', 'Naidu', '1975-03-09', '', '', '665 1234', '5 Main Rd', 'Nadi', '', 'M', '', '', ''],
        ]);
    }

    // ---- parsing and mapping ------------------------------------------------

    public function testAutoMapRecognisesClinikoHeaders(): void
    {
        $f = $this->clinikoFile();
        $map = PatientCsvImport::autoMap($f['headers']);
        $this->assertSame('first_name', $map[0]);
        $this->assertSame('last_name', $map[1]);
        $this->assertSame('dob', $map[2]);
        $this->assertSame('email', $map[3]);
        $this->assertSame('mobile', $map[4]);
        $this->assertSame('phone', $map[5]);
        $this->assertSame('address', $map[6]);
        $this->assertSame('city', $map[7]);
        $this->assertSame('postcode', $map[8]);
        $this->assertSame('gender', $map[9]);
        $this->assertSame('notes', $map[10]);
        $this->assertSame('id_number', $map[11]);
        $this->assertSame('emergency_contact_name', $map[12]);
    }

    public function testParseHandlesBomSemicolonsAndRowCap(): void
    {
        $f = PatientCsvImport::parseString("\xEF\xBB\xBFFirst name;Last name\nA;B\n");
        $this->assertSame(['First name', 'Last name'], $f['headers']);
        $this->assertSame([['A', 'B']], $f['rows']);

        $big = "First name,Last name\n" . str_repeat("A,B\n", PatientCsvImport::MAX_ROWS + 1);
        $this->expectException(\RuntimeException::class);
        PatientCsvImport::parseString($big);
    }

    // ---- happy path ---------------------------------------------------------

    public function testImportCreatesPatientsWithNormalMrnsAndRecordsBatch(): void
    {
        $f = $this->clinikoFile();
        $imp = $this->importer();
        $batch = $imp->run($f['headers'], $f['rows'], PatientCsvImport::autoMap($f['headers']), 'skip', 'cliniko.csv');

        $this->assertSame(2, $batch['created']);
        $this->assertSame(0, $batch['skipped']);

        $rows = $this->pdo->query("SELECT * FROM patients WHERE tenant_id = 'clinic-a' ORDER BY mrn")->fetchAll();
        $this->assertCount(2, $rows);
        $this->assertSame('#10001', $rows[0]['mrn']);
        $this->assertSame('#10002', $rows[1]['mrn']);
        $this->assertSame('Mere', $rows[0]['first_name']);
        $this->assertSame('1980-12-25', $rows[0]['dob']);
        $this->assertSame('+679 998 1234', $rows[0]['phone']);
        $this->assertSame('12 Ra St, Lautoka', $rows[0]['address']);
        $this->assertSame('Prefers mornings', $rows[0]['clinical_notes']);
        $this->assertSame('Jone Tuilagi', $rows[0]['emergency_contact_name']);
        $this->assertSame('Female', $rows[0]['gender']);
        // phone falls back to the landline column when there is no mobile
        $this->assertSame('665 1234', $rows[1]['phone']);
        $this->assertSame('Male', $rows[1]['gender']);
        $this->assertGreaterThan(40, (int) $rows[0]['age']);

        $ids = PatientIdentifiers::forPatient($this->pdo, 'clinic-a', $rows[0]['id']);
        $this->assertSame([['type' => 'Medicare', 'number' => 'MC-1001']], $ids);

        $b = $this->pdo->query("SELECT * FROM import_batches WHERE tenant_id = 'clinic-a'")->fetchAll();
        $this->assertCount(1, $b);
        $this->assertSame('cliniko.csv', $b[0]['filename']);
        $this->assertSame('Admin Person', $b[0]['user_name']);
        $this->assertSame(2, (int) $b[0]['created_count']);

        $audit = $this->pdo->query("SELECT action FROM audit_logs WHERE tenant_id = 'clinic-a'")->fetchAll(PDO::FETCH_COLUMN);
        $this->assertContains('IMPORT_PATIENTS', $audit);
    }

    public function testMrnsRunOnFromTheClinicsHighest(): void
    {
        $this->seedPatient('clinic-a', 'p-old', '#10450', 'Old', 'Patient', '1960-01-01');
        $f = $this->csv([['First name', 'Last name', 'Date of birth'], ['New', 'Person', '2000-02-02']]);
        $this->importer()->run($f['headers'], $f['rows'], PatientCsvImport::autoMap($f['headers']), 'skip', 'x.csv');
        $this->assertSame('#10451', $this->pdo->query("SELECT mrn FROM patients WHERE first_name = 'New'")->fetchColumn());
    }

    // ---- dates ----------------------------------------------------------------

    public function testDateFormatsAreUnderstood(): void
    {
        foreach (['25/12/1980', '1980-12-25', '25 Dec 1980', '25-12-1980', '25.12.1980', '12/25/1980', '25 December 1980', '1980/12/25'] as $in) {
            $this->assertSame('1980-12-25', PatientCsvImport::parseDate($in), $in);
        }
        $this->assertSame('1980-04-03', PatientCsvImport::parseDate('03/04/1980'), 'day first, as in Fiji');
        foreach (['31/02/1990', 'tomorrow', '', '25/12/80', '1990-13-01', '00/00/0000'] as $bad) {
            $this->assertNull(PatientCsvImport::parseDate($bad), $bad);
        }
    }

    public function testBadDatesSkipTheRowWithAReason(): void
    {
        $f = $this->csv([
            ['First name', 'Last name', 'Date of birth'],
            ['Good', 'One', '01/02/1990'],
            ['Bad', 'Day', '31/02/1990'],
            ['No', 'Date', ''],
            ['Future', 'Baby', date('Y-m-d', strtotime('+2 days'))],
            ['Very', 'Old', '1850-01-01'],
            ['', 'NoFirst', '01/02/1990'],
        ]);
        $batch = $this->importer()->run($f['headers'], $f['rows'], PatientCsvImport::autoMap($f['headers']), 'skip', 'dates.csv');
        $this->assertSame(1, $batch['created']);
        $this->assertSame(5, $batch['skipped']);
        $reasons = array_column($batch['skipped_rows'], 'reason', 'row');
        $this->assertStringContainsString('date of birth', strtolower($reasons[3]));
        $this->assertStringContainsString('date of birth', strtolower($reasons[4]));
        $this->assertStringContainsString('future', strtolower($reasons[5]));
        $this->assertStringContainsString('120', $reasons[6]);
        $this->assertStringContainsString('first name', strtolower($reasons[7]));
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM patients WHERE tenant_id = 'clinic-a'")->fetchColumn());
    }

    // ---- duplicates -------------------------------------------------------------

    public function testDuplicateByNameAndDobIsSkippedWhenAskedAndNothingChanges(): void
    {
        $this->seedPatient('clinic-a', 'p1', '#10001', 'Mere', 'Tuilagi', '1980-12-25', ['phone' => '111 1111']);
        $f = $this->clinikoFile();
        $batch = $this->importer()->run($f['headers'], $f['rows'], PatientCsvImport::autoMap($f['headers']), 'skip', 'c.csv');
        $this->assertSame(1, $batch['created']);
        $this->assertSame(1, $batch['skipped']);
        $this->assertStringContainsString('already', strtolower($batch['skipped_rows'][0]['reason']));
        $p = $this->pdo->query("SELECT phone, email FROM patients WHERE id = 'p1'")->fetch();
        $this->assertSame('111 1111', $p['phone']);
        $this->assertNull($p['email']);
    }

    public function testUpdateModeFillsBlanksButNeverOverwritesExistingValues(): void
    {
        $this->seedPatient('clinic-a', 'p1', '#10001', 'Mere', 'Tuilagi', '1980-12-25', ['phone' => '111 1111']);
        $f = $this->clinikoFile();
        $imp = $this->importer();
        $preview = $imp->analyse($f['headers'], $f['rows'], PatientCsvImport::autoMap($f['headers']), 'update');
        $this->assertSame('update', $preview[0]['action']);
        $this->assertContains('phone', $preview[0]['kept']);

        $batch = $imp->run($f['headers'], $f['rows'], PatientCsvImport::autoMap($f['headers']), 'update', 'c.csv');
        $this->assertSame(1, $batch['updated']);
        $this->assertSame(1, $batch['created']);
        $p = $this->pdo->query("SELECT * FROM patients WHERE id = 'p1'")->fetch();
        $this->assertSame('111 1111', $p['phone'], 'an existing phone number is kept');
        $this->assertSame('mere@example.com', $p['email'], 'a blank email is filled in');
        $this->assertSame('Prefers mornings', $p['clinical_notes']);
        $this->assertSame('#10001', $p['mrn']);
        $this->assertSame([['type' => 'Medicare', 'number' => 'MC-1001']], PatientIdentifiers::forPatient($this->pdo, 'clinic-a', 'p1'));
    }

    public function testDuplicateByIdNumberAndWithinTheFile(): void
    {
        $this->seedPatient('clinic-a', 'p1', '#10001', 'Mere', 'Tuilagi', '1980-12-25');
        PatientIdentifiers::save($this->pdo, 'clinic-a', 'p1', [['type' => 'Medicare', 'number' => 'MC-1001']]);
        $f = $this->csv([
            ['First name', 'Last name', 'Date of birth', 'Medicare'],
            ['Mere', 'T.', '25/12/1980', 'mc-1001'],     // same ID, name written differently, same DOB
            ['Ana', 'Rabuka', '02/02/1999', ''],
            ['ana', 'rabuka', '2/2/1999', ''],           // twice in the one file
            ['Wrong', 'Person', '05/05/1950', 'MC-1001'], // ID clash with someone else entirely
        ]);
        $batch = $this->importer()->run($f['headers'], $f['rows'], PatientCsvImport::autoMap($f['headers']), 'skip', 'c.csv');
        $this->assertSame(1, $batch['created']);
        $this->assertSame(3, $batch['skipped']);
        $reasons = array_column($batch['skipped_rows'], 'reason', 'row');
        $this->assertStringContainsString('ID', $reasons[2]);
        $this->assertStringContainsString('row 3', $reasons[4]);
        $this->assertStringContainsString('differ', $reasons[5]);
    }

    // ---- tenant isolation -------------------------------------------------------

    public function testAnotherClinicsPatientsAreNeverMatchedOrTouched(): void
    {
        $this->seedPatient('clinic-b', 'pb', '#10001', 'Mere', 'Tuilagi', '1980-12-25', ['phone' => '999 9999']);
        PatientIdentifiers::save($this->pdo, 'clinic-b', 'pb', [['type' => 'Medicare', 'number' => 'MC-1001']]);

        $f = $this->clinikoFile();
        $batch = $this->importer('clinic-a')->run($f['headers'], $f['rows'], PatientCsvImport::autoMap($f['headers']), 'update', 'c.csv');
        $this->assertSame(2, $batch['created']);
        $this->assertSame(0, $batch['updated']);

        $b = $this->pdo->query("SELECT * FROM patients WHERE id = 'pb'")->fetch();
        $this->assertSame('999 9999', $b['phone']);
        $this->assertNull($b['email']);
        $this->assertSame(1, count(PatientIdentifiers::forPatient($this->pdo, 'clinic-b', 'pb')));
        $this->assertSame(2, (int) $this->pdo->query("SELECT COUNT(*) FROM patients WHERE tenant_id = 'clinic-a'")->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM import_batches WHERE tenant_id = 'clinic-b'")->fetchColumn());
        // both clinics have their own #10001
        $this->assertSame('#10001', $this->pdo->query("SELECT MIN(mrn) FROM patients WHERE tenant_id = 'clinic-a'")->fetchColumn());
    }

    // ---- preview -------------------------------------------------------------------

    public function testPreviewShowsFirstTwentyRowsWithProblemsAndNothingIsSaved(): void
    {
        $rows = [['First name', 'Last name', 'Date of birth']];
        for ($i = 1; $i <= 30; $i++) { $rows[] = ['P' . $i, 'Test', $i === 3 ? 'nonsense' : '01/01/1990']; }
        $f = $this->csv($rows);
        $res = $this->importer()->preview($f['headers'], $f['rows'], PatientCsvImport::autoMap($f['headers']), 'skip');
        $this->assertCount(20, $res['rows']);
        $this->assertSame(30, $res['total']);
        $this->assertSame('error', $res['rows'][2]['action']);
        $this->assertNotEmpty($res['rows'][2]['problems']);
        $this->assertSame(29, $res['counts']['create']);
        $this->assertSame(1, $res['counts']['error']);
        $this->assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM patients')->fetchColumn());
    }

    public function testMissingRequiredMappingIsReportedBeforeImport(): void
    {
        $f = $this->csv([['Surname', 'Given', 'Birthday'], ['A', 'B', '01/01/1990']]);
        $missing = PatientCsvImport::missingRequired(['', '', '']);
        $this->assertSame(['first_name', 'last_name', 'dob'], $missing);
    }

    // ---- exports ----------------------------------------------------------------------

    public function testFormulaCellsAreNeutralisedOnExport(): void
    {
        $this->assertSame("'=1+1", CsvSafe::cell('=1+1'));
        $this->assertSame("'+679 998 1234", CsvSafe::cell('+679 998 1234'));
        $this->assertSame("'@SUM(A1)", CsvSafe::cell('@SUM(A1)'));
        $this->assertSame("'-2+3", CsvSafe::cell('-2+3'));
        $this->assertSame("'\t=cmd", CsvSafe::cell("\t=cmd"));
        $this->assertSame("'  =cmd", CsvSafe::cell('  =cmd'));
        $this->assertSame('-5.00', CsvSafe::cell('-5.00'), 'plain negative numbers stay numbers');
        $this->assertSame('Mere', CsvSafe::cell('Mere'));
        $this->assertSame('12.50', CsvSafe::cell(12.5 === 12.5 ? '12.50' : ''));
        $this->assertSame('', CsvSafe::cell(null));
        $this->assertSame('7', CsvSafe::cell(7));
    }

    private function export(string $type, string $tenant = 'clinic-a', ?string $from = null, ?string $to = null): array
    {
        $h = fopen('php://memory', 'w+');
        $count = DataExport::write($type, $this->pdo, $tenant, $h, $from, $to);
        rewind($h);
        $rows = [];
        while (($r = fgetcsv($h, 0, ',', '"', '')) !== false) { $rows[] = $r; }
        return ['count' => $count, 'rows' => $rows];
    }

    public function testPatientExportIsScopedGuardedAndHasNoClinicalNotes(): void
    {
        $this->seedPatient('clinic-a', 'p1', '#10001', '=HYPERLINK("http://evil")', 'Safe', '1980-12-25', ['phone' => '+679 111']);
        $this->pdo->exec("UPDATE patients SET clinical_notes = 'secret clinical text' WHERE id = 'p1'");
        $this->seedPatient('clinic-b', 'pb', '#10001', 'Other', 'Clinic', '1970-01-01');
        PatientIdentifiers::save($this->pdo, 'clinic-a', 'p1', [['type' => 'Medicare', 'number' => 'MC-9']]);

        $out = $this->export('patients');
        $this->assertSame(1, $out['count']);
        $this->assertCount(2, $out['rows']);
        $header = $out['rows'][0];
        $line = $out['rows'][1];
        $flat = implode('|', $line);
        $this->assertStringNotContainsString('secret clinical text', $flat);
        $this->assertStringNotContainsString('Other', $flat);
        $this->assertNotContains('Notes', $header);
        $this->assertNotContains('clinical_notes', $header);
        $first = $line[array_search('First name', $header, true)];
        $this->assertSame("'=HYPERLINK(\"http://evil\")", $first);
        $this->assertSame("'+679 111", $line[array_search('Phone', $header, true)]);
        $this->assertStringContainsString('Medicare: MC-9', $line[array_search('ID numbers', $header, true)]);
    }

    public function testInvoiceExportListsItemsFiltersDatesAndStaysInTheClinic(): void
    {
        $ins = $this->pdo->prepare("INSERT INTO invoices (id, tenant_id, invoice_number, patient_id, patient_name, patient_mrn, service_date, due_date, amount, status, insurance_covered, patient_owed, total_tax, payment_methods) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
        $ins->execute(['i1', 'clinic-a', 'INV-1', 'p1', '=cmd|calc', '#10001', '2026-03-10', '2026-03-24', 115.00, 'Paid', 0, 0, 15.00, json_encode([['type' => 'Cash', 'amount' => 100], ['type' => 'Card', 'amount' => 15]])]);
        $ins->execute(['i2', 'clinic-a', 'INV-2', 'p1', 'Late One', '#10001', '2026-06-10', '2026-06-24', 50.00, 'Pending', 0, 20.00, 0, json_encode([['type' => 'Cash', 'amount' => 10]])]);
        $ins->execute(['i3', 'clinic-b', 'INV-1', 'pb', 'Other Clinic', '#10001', '2026-03-10', '2026-03-24', 999.00, 'Paid', 0, 0, 0, '[]']);
        $item = $this->pdo->prepare("INSERT INTO invoice_items (id, tenant_id, invoice_id, name, unit_price, quantity, total_price, tax_label, tax_rate, tax_amount) VALUES (?,?,?,?,?,?,?,?,?,?)");
        $item->execute(['it1', 'clinic-a', 'i1', 'Consultation', 80, 1, 80, 'A', 15, 12]);
        $item->execute(['it2', 'clinic-a', 'i1', 'Panadol', 20, 1, 20, 'A', 15, 3]);
        $item->execute(['it3', 'clinic-b', 'i3', 'Secret item', 999, 1, 999, 'A', 15, 0]);

        $all = $this->export('invoices');
        $this->assertSame(2, $all['count'], 'counts invoices, not lines');
        $this->assertCount(1 + 3, $all['rows'], 'one line per item, one line for an invoice with none');
        $flat = json_encode($all['rows']);
        $this->assertStringNotContainsString('Other Clinic', $flat);
        $this->assertStringNotContainsString('Secret item', $flat);
        $h = $all['rows'][0];
        $this->assertSame("'=cmd|calc", $all['rows'][1][array_search('Patient', $h, true)]);
        $this->assertSame('Consultation', $all['rows'][1][array_search('Item', $h, true)]);

        $march = $this->export('invoices', 'clinic-a', '2026-03-01', '2026-03-31');
        $this->assertSame(1, $march['count']);
        $this->assertCount(1 + 2, $march['rows']);
    }

    public function testPaymentExportSplitsMethodsAndShowsLaterPayments(): void
    {
        $ins = $this->pdo->prepare("INSERT INTO invoices (id, tenant_id, invoice_number, patient_id, patient_name, patient_mrn, service_date, due_date, amount, status, insurance_covered, patient_owed, payment_methods) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)");
        $ins->execute(['i1', 'clinic-a', 'INV-1', 'p1', 'A B', '#1', '2026-03-10', '2026-03-24', 115.00, 'Paid', 0, 0, json_encode([['type' => 'Cash', 'amount' => 100], ['type' => 'Card', 'amount' => 15]])]);
        // 50 billed, 10 paid at the desk, 20 still owed, so 20 was paid later
        $ins->execute(['i2', 'clinic-a', 'INV-2', 'p1', 'A B', '#1', '2026-03-11', '2026-03-24', 50.00, 'Partial', 0, 20.00, json_encode([['type' => 'Cash', 'amount' => 10]])]);
        $ins->execute(['i3', 'clinic-b', 'INV-9', 'pb', 'Zed', '#1', '2026-03-11', '2026-03-24', 50.00, 'Paid', 0, 0, json_encode([['type' => 'Cash', 'amount' => 50]])]);

        $out = $this->export('payments');
        $h = $out['rows'][0];
        $amounts = array_map(fn($r) => $r[array_search('Amount', $h, true)], array_slice($out['rows'], 1));
        $this->assertSame(['100.00', '15.00', '10.00', '20.00'], $amounts);
        $this->assertSame(4, $out['count']);
        $this->assertStringNotContainsString('Zed', json_encode($out['rows']));
    }

    public function testAppointmentExportFiltersByDateAndClinic(): void
    {
        $ins = $this->pdo->prepare("INSERT INTO appointments (id, tenant_id, patient_id, patient_name, patient_mrn, doctor_id, doctor_name, appointment_date, time, time_slot, type, status, notes) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)");
        $ins->execute(['a1', 'clinic-a', 'p1', 'A B', '#1', 'd1', 'Dr Who', '2026-03-10', '09:00', '09:00 - 09:30', 'Consultation', 'Scheduled', '=1+1']);
        $ins->execute(['a2', 'clinic-a', 'p1', 'A B', '#1', 'd1', 'Dr Who', '2026-08-10', '09:00', '09:00 - 09:30', 'Consultation', 'Scheduled', '']);
        $ins->execute(['a3', 'clinic-b', 'pb', 'Zed', '#1', 'd2', 'Dr Other', '2026-03-10', '09:00', '09:00 - 09:30', 'Consultation', 'Scheduled', '']);
        $out = $this->export('appointments', 'clinic-a', '2026-03-01', '2026-03-31');
        $this->assertSame(1, $out['count']);
        $h = $out['rows'][0];
        $this->assertSame("'=1+1", $out['rows'][1][array_search('Notes', $h, true)]);
        $this->assertStringNotContainsString('Zed', json_encode($out['rows']));
        $this->assertSame(2, $this->export('appointments')['count']);
    }

    public function testTemplateIsImportableByTheImporter(): void
    {
        $h = fopen('php://memory', 'w+');
        DataExport::writeTemplate($h);
        rewind($h);
        $f = PatientCsvImport::parseString((string) stream_get_contents($h));
        $this->assertSame([], PatientCsvImport::missingRequired(PatientCsvImport::autoMap($f['headers'])));
        $analysis = $this->importer()->analyse($f['headers'], $f['rows'], PatientCsvImport::autoMap($f['headers']), 'skip');
        $this->assertNotEmpty($analysis);
        foreach ($analysis as $r) { $this->assertSame('create', $r['action'], json_encode($r)); }
    }

    public function testExportedPatientsCanBeImportedBackIntact(): void
    {
        $this->seedPatient('clinic-a', 'p1', '#10001', 'Mere', 'Tuilagi', '1980-12-25', ['phone' => '+679 998 1234']);
        $h = fopen('php://memory', 'w+');
        DataExport::write('patients', $this->pdo, 'clinic-a', $h, null, null);
        rewind($h);
        $f = PatientCsvImport::parseString((string) stream_get_contents($h));
        $this->assertSame('+679 998 1234', $f['rows'][0][array_search('Phone', $f['headers'], true)], 'the guard apostrophe is removed on the way in');
        $a = $this->importer()->analyse($f['headers'], $f['rows'], PatientCsvImport::autoMap($f['headers']), 'skip');
        $this->assertSame('skip', $a[0]['action'], 'the clinic\'s own export is recognised as already there');
    }

    public function testUploadRulesAndStagingAreTenantFolderedAndTokenGuarded(): void
    {
        $base = sys_get_temp_dir() . '/ie_stage_' . uniqid();
        $svc = new \ClinicFlow\Services\FileUploadService($this->pdo, $base);
        $this->assertSame('csv', $svc->validateUpload(['error' => UPLOAD_ERR_OK, 'name' => 'Patients.CSV', 'size' => 100], ['csv', 'txt']));
        foreach ([['name' => 'x.exe', 'size' => 1], ['name' => 'x.pdf', 'size' => 1], ['name' => 'x.csv', 'size' => 26 * 1024 * 1024]] as $bad) {
            try {
                $svc->validateUpload($bad + ['error' => UPLOAD_ERR_OK], ['csv', 'txt']);
                $this->fail('accepted ' . $bad['name']);
            } catch (\RuntimeException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $tmp = tempnam(sys_get_temp_dir(), 'c');
        file_put_contents($tmp, "a,b\n1,2\n");
        $st = new \ClinicFlow\Services\ImportStaging($base, 'clinic-a');
        $token = $st->stage($tmp);
        $this->assertNotNull($st->path($token));
        $this->assertStringContainsString('/tenants/clinic-a/imports/', $st->path($token));
        $this->assertNull((new \ClinicFlow\Services\ImportStaging($base, 'clinic-b'))->path($token), 'another clinic cannot open it');
        $this->assertNull($st->path('../../etc/passwd'));
        $st->delete($token);
        $this->assertNull($st->path($token));
        @unlink($tmp);
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) { $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname()); }
        rmdir($base);
    }

    // ---- wiring -------------------------------------------------------------------------

    public function testAdminOnlyAccessAndCsrfAreWired(): void
    {
        $root = dirname(__DIR__);
        $access = (string) file_get_contents($root . '/includes/access.php');
        foreach (['actions/data_import.php', 'actions/data_export.php', 'actions/data_import_skipped.php'] as $a) {
            $this->assertMatchesRegularExpression("#'" . preg_quote($a, '#') . "'\s*=>\s*\['users', 'full'\]#", $access, $a);
            $this->assertFileExists($root . '/' . $a);
        }
        $this->assertMatchesRegularExpression("#'data'\s*=>\s*\['users', 'full'\]#", $access);
        $import = (string) file_get_contents($root . '/actions/data_import.php');
        $this->assertStringContainsString('validateCsrfRequest', $import);
        $this->assertStringContainsString("requireAccess('users', 'full')", $import);
        $export = (string) file_get_contents($root . '/actions/data_export.php');
        $this->assertStringContainsString("requireAccess('users', 'full')", $export);
        $this->assertStringContainsString('DATA_EXPORT', $export);
        $page = (string) file_get_contents($root . '/data.php');
        $this->assertDoesNotMatchRegularExpression('/\sstyle=|\son(click|change|submit)=/i', $page);
    }
}
