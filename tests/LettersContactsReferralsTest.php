<?php
declare(strict_types=1);

namespace Tests;

use ClinicFlow\Services\Contacts;
use ClinicFlow\Services\LetterTemplates;
use ClinicFlow\Services\Letters;
use ClinicFlow\Services\ReferralSources;
use PDO;
use PHPUnit\Framework\TestCase;

final class LettersContactsReferralsTest extends TestCase
{
    private PDO $pdo;

    private function root(): string { return dirname(__DIR__); }

    protected function setUp(): void
    {
        require_once $this->root() . '/config/database.php';
        $this->pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $res = executeAutoSchemaMigrations($this->pdo);
        $this->assertSame([], $res['errors']);
        foreach (['t1', 't2'] as $t) {
            $this->pdo->exec("INSERT INTO tenants (id, name, code) VALUES ('$t', 'Clinic $t', '$t')");
        }
    }

    private function patient(string $tenant, string $id, string $first, string $date = '2026-12-01'): void
    {
        $this->pdo->prepare("INSERT INTO patients (id, tenant_id, mrn, first_name, last_name, dob, age, gender, registration_date) VALUES (?, ?, ?, ?, 'Test', '1990-01-01', 36, 'Female', ?)")
            ->execute([$id, $tenant, 'M-' . $id, $first, $date]);
    }

    // ---- migration -------------------------------------------------------

    public function testMigrationAddsTablesAndPatientColumnsAndIsRepeatable(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE patients (id VARCHAR(50) PRIMARY KEY, tenant_id VARCHAR(50))');
        $file = glob($this->root() . '/database/migrations/2026_12_31_000004_*.php');
        $this->assertCount(1, $file);
        $m = require $file[0];
        $m->up($pdo);
        $m->up($pdo);
        $cols = array_column($pdo->query('PRAGMA table_info(patients)')->fetchAll(PDO::FETCH_ASSOC), 'name');
        $this->assertContains('referral_source_id', $cols);
        $this->assertContains('referral_contact_id', $cols);
        foreach (['contacts', 'referral_sources', 'letter_templates', 'letters'] as $t) {
            $this->assertSame($t, $pdo->query("SELECT name FROM sqlite_master WHERE name = '$t'")->fetchColumn());
        }
    }

    // ---- contacts --------------------------------------------------------

    public function testContactsAreSavedSearchedArchivedAndScopedToTheClinic(): void
    {
        $svc = new Contacts($this->pdo, 't1');
        $id = $svc->save(null, ['name' => ' Dr Rabuka ', 'type' => 'Specialist', 'organisation' => 'CWM Hospital', 'phone' => '999', 'email' => 'r@example.com', 'address' => 'Suva', 'notes' => 'Cardiology']);
        $svc->save(null, ['name' => 'Fiji Pharmacy Lab', 'type' => 'Lab']);
        (new Contacts($this->pdo, 't2'))->save(null, ['name' => 'Other clinic doctor', 'type' => 'Referrer']);

        $this->assertCount(2, $svc->all());
        $this->assertSame('Dr Rabuka', $svc->find($id)['name']);
        $this->assertCount(1, $svc->all('cwm'));          // organisation matches
        $this->assertCount(1, $svc->all('', 'Lab'));
        $this->assertNull((new Contacts($this->pdo, 't2'))->find($id), 'another clinic cannot read it');

        $svc->setArchived($id, true);
        $this->assertCount(1, $svc->all());
        $this->assertCount(2, $svc->all('', '', true));
        $svc->setArchived($id, false);
        $this->assertCount(2, $svc->all());

        // another clinic cannot edit or archive it
        (new Contacts($this->pdo, 't2'))->setArchived($id, true);
        (new Contacts($this->pdo, 't2'))->save($id, ['name' => 'Hijacked', 'type' => 'Other']);
        $this->assertSame('Dr Rabuka', $svc->find($id)['name']);
        $this->assertFalse($svc->find($id)['is_archived']);
    }

    public function testContactNeedsANameAndOnlyKnownTypes(): void
    {
        $svc = new Contacts($this->pdo, 't1');
        $this->assertNull($svc->validate(['name' => 'X', 'type' => 'Lab']));
        $this->assertNotNull($svc->validate(['name' => '  ', 'type' => 'Lab']));
        $this->assertNotNull($svc->validate(['name' => 'X', 'type' => 'Lab', 'email' => 'not-an-email']));
        $id = $svc->save(null, ['name' => 'Y', 'type' => 'Wizard']);
        $this->assertSame('Other', $svc->find($id)['type']);
    }

    // ---- referral sources ------------------------------------------------

    public function testStarterSourcesAreCreatedOncePerClinic(): void
    {
        $svc = new ReferralSources($this->pdo, 't1');
        $names = array_column($svc->all(), 'name');
        $this->assertSame(['Walk-in', 'Family/friend', 'Doctor referral', 'Radio/Facebook', 'Employer'], $names);
        $this->assertCount(5, (new ReferralSources($this->pdo, 't1'))->all());
        $this->assertCount(5, (new ReferralSources($this->pdo, 't2'))->all());
        $this->assertSame(10, (int) $this->pdo->query('SELECT COUNT(*) FROM referral_sources')->fetchColumn());
    }

    public function testSourcesCanBeAddedRenamedAndRetiredButNotDuplicated(): void
    {
        $svc = new ReferralSources($this->pdo, 't1');
        $id = $svc->add('Church group');
        $this->assertNotNull($id);
        $this->assertNull($svc->add('church GROUP'), 'same name twice is refused');
        $svc->rename($id, 'Church / community');
        $svc->setActive($id, false);
        $this->assertNotContains('Church / community', array_column($svc->all(true), 'name'));
        $this->assertContains('Church / community', array_column($svc->all(), 'name'));
        // another clinic cannot touch it
        (new ReferralSources($this->pdo, 't2'))->rename($id, 'Hijacked');
        $this->assertContains('Church / community', array_column($svc->all(), 'name'));
    }

    public function testPatientReferralIsStoredOnlyWithinTheClinic(): void
    {
        $this->patient('t1', 'p1', 'Ana');
        $svc = new ReferralSources($this->pdo, 't1');
        $src = $svc->all()[2]['id'];
        $cid = (new Contacts($this->pdo, 't1'))->save(null, ['name' => 'Dr Ravu', 'type' => 'Referrer']);
        $otherSrc = (new ReferralSources($this->pdo, 't2'))->all()[0]['id'];
        $otherContact = (new Contacts($this->pdo, 't2'))->save(null, ['name' => 'Elsewhere', 'type' => 'Referrer']);

        $svc->setForPatient('p1', $src, $cid);
        $row = $this->pdo->query("SELECT referral_source_id, referral_contact_id FROM patients WHERE id = 'p1'")->fetch();
        $this->assertSame([$src, $cid], [$row['referral_source_id'], $row['referral_contact_id']]);

        // ids from another clinic are dropped, not stored
        $svc->setForPatient('p1', $otherSrc, $otherContact);
        $row = $this->pdo->query("SELECT referral_source_id, referral_contact_id FROM patients WHERE id = 'p1'")->fetch();
        $this->assertNull($row['referral_source_id']);
        $this->assertNull($row['referral_contact_id']);

        // another clinic cannot set it on this patient
        (new ReferralSources($this->pdo, 't2'))->setForPatient('p1', $otherSrc, null);
        $this->assertNull($this->pdo->query("SELECT referral_source_id FROM patients WHERE id = 'p1'")->fetchColumn());
    }

    public function testReportCountsPatientsBySourceInTheDateRange(): void
    {
        $svc = new ReferralSources($this->pdo, 't1');
        $s = array_column($svc->all(), 'id', 'name');
        $this->patient('t1', 'a', 'Ana', '2026-12-02');
        $this->patient('t1', 'b', 'Bea', '2026-12-10');
        $this->patient('t1', 'c', 'Cem', '2026-12-11');
        $this->patient('t1', 'd', 'Dev', '2026-11-01');   // outside range
        $this->patient('t1', 'e', 'Eli', '2026-12-12');   // no source
        $this->patient('t2', 'z', 'Zed', '2026-12-05');   // other clinic
        $svc->setForPatient('a', $s['Walk-in'], null);
        $svc->setForPatient('b', $s['Walk-in'], null);
        $svc->setForPatient('c', $s['Employer'], null);
        $svc->setForPatient('d', $s['Employer'], null);

        $r = $svc->report('2026-12-01', '2026-12-31');
        $this->assertSame(['Walk-in' => 2, 'Employer' => 1, 'Not recorded' => 1], array_column($r['summary'], 'patients', 'source'));
        $this->assertSame(4, $r['total']);
        $this->assertCount(4, $r['rows']);

        $one = $svc->report('2026-12-01', '2026-12-31', $s['Walk-in']);
        $this->assertSame(2, $one['total']);
        $this->assertCount(2, $one['rows']);
    }

    public function testCsvCellsAreGuardedAgainstFormulaInjection(): void
    {
        foreach (['=1+1', '+SUM(A1)', '-2', '@cmd', "\tx", "\rx"] as $bad) {
            $this->assertSame("'" . $bad, ReferralSources::csvCell($bad));
        }
        $this->assertSame('Walk-in', ReferralSources::csvCell('Walk-in'));
        $this->assertSame('12', ReferralSources::csvCell(12));
    }

    // ---- templates and merge --------------------------------------------

    public function testStarterTemplatesExistOncePerClinic(): void
    {
        $svc = new LetterTemplates($this->pdo, 't1');
        $names = array_column($svc->all(), 'name');
        $this->assertSame(['Referral letter', 'Sick / fitness letter', 'Results letter', 'Discharge summary'], $names);
        $this->assertCount(4, (new LetterTemplates($this->pdo, 't1'))->all());
        $this->assertCount(4, (new LetterTemplates($this->pdo, 't2'))->all());
        foreach ($svc->all() as $t) {
            $this->assertNotSame([], LetterTemplates::fieldsUsed($t['body']));
            $this->assertSame([], array_diff(LetterTemplates::fieldsUsed($t['body'] . $t['subject']), array_keys(LetterTemplates::FIELDS)));
        }
    }

    public function testTemplatesCanBeSavedEditedAndRetiredWithinTheClinic(): void
    {
        $svc = new LetterTemplates($this->pdo, 't1');
        $id = $svc->save(null, ['name' => 'Custom', 'subject' => 'Re {{patient_name}}', 'body' => 'Hello {{contact_name}}']);
        $svc->save($id, ['name' => 'Custom 2', 'subject' => 's', 'body' => 'b']);
        $this->assertSame('Custom 2', $svc->find($id)['name']);
        (new LetterTemplates($this->pdo, 't2'))->save($id, ['name' => 'Hijack', 'subject' => '', 'body' => '']);
        $this->assertSame('Custom 2', $svc->find($id)['name']);
        $this->assertNull((new LetterTemplates($this->pdo, 't2'))->find($id));
        $svc->setActive($id, false);
        $this->assertNotContains('Custom 2', array_column($svc->all(true), 'name'));
    }

    public function testMergeFillsKnownFieldsAndNeutralisesValues(): void
    {
        $out = LetterTemplates::merge(
            'Dear {{contact_name}}, re {{patient_name}} ({{mrn}}) {{unknown}}',
            ['contact_name' => 'Dr **Evil**', 'patient_name' => 'Ana {{mrn}}', 'mrn' => '#10001']
        );
        $this->assertStringContainsString('re Ana mrn (#10001)', $out, 'a value cannot smuggle in another field');
        $this->assertStringNotContainsString('**', $out);
        $this->assertStringContainsString('{{unknown}}', $out, 'unknown fields stay visible so the writer notices');
        // missing values become blank, not the raw placeholder
        $this->assertSame('To: .', LetterTemplates::merge('To: {{contact_name}}.', []));
    }

    public function testFormattingAllowsOnlyASafeSet(): void
    {
        $html = LetterTemplates::toHtml("Hello <script>alert(1)</script> & **bold** and *italic*\n\n- one\n- two\n\nNext <b onclick=x>para</b>");
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<b onclick', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringContainsString('&amp;', $html);
        $this->assertStringContainsString('<strong>bold</strong>', $html);
        $this->assertStringContainsString('<em>italic</em>', $html);
        $this->assertStringContainsString('<ul>', $html);
        $this->assertSame(2, substr_count($html, '<li>'));
        $this->assertSame(2, substr_count($html, '<p>'));
        // only these tags may ever appear
        $tags = array_unique(array_map('strtolower', preg_match_all('#</?([a-z0-9]+)#i', $html, $m) ? $m[1] : []));
        $this->assertSame([], array_diff($tags, ['p', 'strong', 'em', 'ul', 'li', 'br']));
    }

    // ---- letters ---------------------------------------------------------

    public function testLettersAreSavedAgainstThePatientAndScopedToTheClinic(): void
    {
        $this->patient('t1', 'p1', 'Ana');
        $svc = new Letters($this->pdo, 't1');
        $id = $svc->save(null, 'p1', ['subject' => 'Referral', 'body' => 'Please see Ana', 'template_id' => null, 'contact_id' => null], ['id' => 'd1', 'name' => 'Dr Who']);
        $this->assertNotNull($id);
        $l = $svc->find($id);
        $this->assertSame(['Referral', 'Dr Who', 'd1'], [$l['subject'], $l['doctor_name'], $l['doctor_id']]);
        $this->assertCount(1, $svc->forPatient('p1'));

        $svc->save($id, 'p1', ['subject' => 'Referral 2', 'body' => 'Edited'], ['id' => 'd1', 'name' => 'Dr Who']);
        $this->assertSame('Edited', $svc->find($id)['body']);
        $this->assertCount(1, $svc->forPatient('p1'));

        $other = new Letters($this->pdo, 't2');
        $this->assertNull($other->find($id));
        $this->assertSame([], $other->forPatient('p1'));
        $this->assertNull($other->save(null, 'p1', ['subject' => 'x', 'body' => 'y'], ['id' => 'd9', 'name' => 'Z']), 'patient from another clinic is refused');
        $this->assertNull($other->save($id, 'p1', ['subject' => 'x', 'body' => 'y'], ['id' => 'd9', 'name' => 'Z']));
        $this->assertSame('Edited', $svc->find($id)['body']);
    }

    public function testContactFromAnotherClinicIsNotKeptOnALetter(): void
    {
        $this->patient('t1', 'p1', 'Ana');
        $foreign = (new Contacts($this->pdo, 't2'))->save(null, ['name' => 'Elsewhere', 'type' => 'Lab']);
        $svc = new Letters($this->pdo, 't1');
        $id = $svc->save(null, 'p1', ['subject' => 's', 'body' => 'b', 'contact_id' => $foreign], ['id' => 'd1', 'name' => 'Dr']);
        $this->assertNull($svc->find($id)['contact_id']);
    }

    public function testMergeValuesComeFromPatientDoctorClinicAndContact(): void
    {
        $v = Letters::mergeValues(
            ['first_name' => 'Ana', 'last_name' => 'Ravu', 'dob' => '1990-03-04', 'mrn' => '#10001'],
            ['name' => 'Dr Who'], 'Clinic One', ['name' => 'Dr Ravu'], new \DateTimeImmutable('2026-12-31')
        );
        $this->assertSame('Ana Ravu', $v['patient_name']);
        $this->assertSame('04 Mar 1990', $v['dob']);
        $this->assertSame('#10001', $v['mrn']);
        $this->assertSame('Dr Who', $v['doctor_name']);
        $this->assertSame('Clinic One', $v['clinic_name']);
        $this->assertSame('31 Dec 2026', $v['date']);
        $this->assertSame('Dr Ravu', $v['contact_name']);
        $this->assertSame(array_keys(LetterTemplates::FIELDS), array_keys($v));
    }

    public function testLetterEmailCarriesTheEscapedLetterAndIsLogged(): void
    {
        \ClinicFlow\Shared\TenantContext::setTenantId('t1');
        $this->pdo->exec("INSERT INTO tenant_settings (id, tenant_id, setting_key, setting_value) VALUES ('s1', 't1', 'smtp_host', 'mail.example.com')");
        $sent = [];
        $mail = new \ClinicFlow\Services\EmailService($this->pdo);
        $mail->useTransport(function (string $to, string $subject, string $html) use (&$sent): array {
            $sent[] = [$to, $subject, $html];
            return ['success' => true];
        });
        $ok = $mail->sendLetterEmail('patient@example.com', 'Your results', LetterTemplates::toHtml("Hi <script>x</script> **there**"), 'L1');
        \ClinicFlow\Shared\TenantContext::clear();
        $this->assertTrue($ok);
        $this->assertSame('patient@example.com', $sent[0][0]);
        $this->assertStringContainsString('<strong>there</strong>', $sent[0][2]);
        $this->assertStringNotContainsString('<script>', $sent[0][2]);
        $this->assertSame('letter', $this->pdo->query("SELECT document_type FROM email_logs WHERE tenant_id = 't1'")->fetchColumn());
    }

    // ---- wiring: the repo's own rules -----------------------------------

    public function testMutatingActionsCheckPostCsrfAndAccess(): void
    {
        foreach (['contact_save', 'referral_source_save', 'letter_template_save', 'letter_save', 'letter_email'] as $a) {
            $src = (string) file_get_contents($this->root() . "/actions/$a.php");
            $this->assertStringContainsString("REQUEST_METHOD", $src, $a);
            $this->assertStringContainsString("verifyCsrfToken", $src, $a);
            $this->assertStringContainsString("requireAccess(", $src, $a);
            $this->assertStringContainsString("TenantContext::getTenantId()", $src, $a);
            $this->assertStringContainsString("AuditService", $src, $a);
        }
    }

    public function testNewScriptsAreRegisteredInTheAccessMap(): void
    {
        $src = (string) file_get_contents($this->root() . '/includes/access.php');
        foreach (['actions/contact_save.php', 'actions/referral_source_save.php', 'actions/referral_report_export.php',
                  'actions/letter_template_save.php', 'actions/letter_save.php', 'actions/letter_email.php', 'print_letter.php'] as $f) {
            $this->assertStringContainsString("'$f'", $src, "$f missing from NX_SCRIPT_ACCESS");
        }
    }

    public function testPatientFormsAndHandlersCarryReferredBy(): void
    {
        $fields = (string) file_get_contents($this->root() . '/includes/patient_form_fields.php');
        $this->assertStringContainsString('referral_field.php', $fields);
        $field = (string) file_get_contents($this->root() . '/includes/referral_field.php');
        $this->assertStringContainsString('name="referral_source_id"', $field);
        $this->assertStringContainsString('name="referral_contact_id"', $field);
        foreach (['actions/patient_add.php', 'actions/patient_update.php'] as $f) {
            $this->assertStringContainsString('setForPatient', (string) file_get_contents($this->root() . '/' . $f), $f);
        }
    }

    public function testPatientChartLinksToLetters(): void
    {
        $src = (string) file_get_contents($this->root() . '/patient_detail.php');
        $this->assertStringContainsString('patient_letters_card.php', $src);
        $card = (string) file_get_contents($this->root() . '/includes/patient_letters_card.php');
        $this->assertStringContainsString('letter_write.php?patient_id=', $card);
    }
}
