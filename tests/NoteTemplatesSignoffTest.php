<?php
declare(strict_types=1);

namespace ClinicFlow\Tests;

use ClinicFlow\Services\EncounterService;
use ClinicFlow\Services\MigrationRunner;
use ClinicFlow\Services\NoteTemplates;
use ClinicFlow\Services\VisitLockedException;
use ClinicFlow\Utils\Encryption;
use PDO;
use PHPUnit\Framework\TestCase;

/** Clinical note templates, sign-off and locking, and addenda. */
final class NoteTemplatesSignoffTest extends TestCase
{
    private PDO $pdo;
    private EncounterService $svc;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../config/database.php';
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        \executeAutoSchemaMigrations($this->pdo);
        (new MigrationRunner($this->pdo))->run();

        foreach (['default-clinic', 'clinic-b'] as $t) {
            $this->pdo->exec("INSERT OR IGNORE INTO tenants (id, name, code) VALUES ('$t', '$t', '$t')");
        }
        $this->pdo->exec("INSERT INTO patients (id, tenant_id, mrn, first_name, last_name, dob, age, gender, registration_date) VALUES ('pat-1', 'default-clinic', 'MRN-1', 'Alice', 'Smith', '1992-05-10', 31, 'Female', '2025-01-01')");
        $_SESSION = ['user_id' => 'doc-7', 'user_name' => 'Dr. Tui', 'user_role' => 'Doctor'];
        $_REQUEST = [];
        $this->svc = new EncounterService($this->pdo);
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    private function note(string $s = 'cough'): array
    {
        return ['subjective' => $s, 'objective' => 'chest clear', 'icd_code' => 'R05', 'plan' => 'rest'];
    }

    private function finalise(string $visit = 'v1'): array
    {
        return $this->svc->saveEncounter('pat-1', ['blood_pressure' => '120/80'], $this->note(), [], true, $visit, 'default-clinic');
    }

    // ---- templates -------------------------------------------------------

    public function testFourStarterTemplatesAreInstalledOnceAndStayEditable(): void
    {
        $t = new NoteTemplates($this->pdo, 'default-clinic');
        $t->ensureStarters();
        $t->ensureStarters();
        $names = array_column($t->all(), 'name');
        $this->assertSame(['Antenatal check', 'Follow-up', 'General consultation', 'Wound review'], $this->sorted($names));

        $row = $t->find($t->all()[0]['id']);
        $t->save(['name' => 'My GP visit', 'subjective' => 'Edited'] + $row, $row['id']);
        $this->assertSame('My GP visit', $t->find($row['id'])['name']);
    }

    public function testArchivedTemplatesLeaveThePickerAndStarterAreNotReinstalled(): void
    {
        $t = new NoteTemplates($this->pdo, 'default-clinic');
        $t->ensureStarters();
        foreach ($t->all() as $row) {
            $t->archive($row['id']);
        }
        $t->ensureStarters();
        $this->assertCount(0, $t->all(true));
        $this->assertCount(4, $t->all(false));
        $first = $t->all(false)[0];
        $t->restore($first['id']);
        $this->assertCount(1, $t->all(true));
    }

    public function testNewTemplateNeedsANameAndKeepsItsHint(): void
    {
        $t = new NoteTemplates($this->pdo, 'default-clinic');
        $this->assertNull(NoteTemplates::sanitise(['name' => '   ']));
        $clean = NoteTemplates::sanitise(['name' => 'Asthma review', 'appointment_type' => 'Follow-up', 'subjective' => 'Wheeze?', 'assessment_hints' => 'J45']);
        $id = $t->save($clean);
        $this->assertSame('J45', $t->find($id)['assessment_hints']);
        $this->assertSame('Follow-up', $t->find($id)['appointment_type']);
    }

    public function testTemplatesBelongToOneClinic(): void
    {
        $a = new NoteTemplates($this->pdo, 'default-clinic');
        $b = new NoteTemplates($this->pdo, 'clinic-b');
        $id = $a->save(NoteTemplates::sanitise(['name' => 'Only A']));
        $this->assertNull($b->find($id));
        $b->archive($id);
        $this->assertSame(1, (int) $a->find($id)['is_active'], 'another clinic cannot archive it');
        $this->assertNotContains('Only A', array_column($b->all(false), 'name'));
    }

    // ---- sign-off and locking -------------------------------------------

    public function testFinalisingRecordsWhoSignedAndWhen(): void
    {
        $this->finalise('v1');
        $pv = $this->pdo->query("SELECT * FROM past_visits WHERE visit_id = 'v1'")->fetch();
        $this->assertSame('doc-7', $pv['signed_by_id']);
        $this->assertSame('Dr. Tui', $pv['signed_by_name']);
        $this->assertNotEmpty($pv['signed_at']);
        $this->assertTrue($this->svc->isVisitSigned('pat-1', 'v1', 'default-clinic'));
        $this->assertFalse($this->svc->isVisitSigned('pat-1', 'v2', 'default-clinic'));
    }

    public function testEditingASignedVisitIsRejectedAndNothingChanges(): void
    {
        $this->finalise('v1');
        $before = $this->pdo->query("SELECT soap_notes FROM past_visits WHERE visit_id = 'v1'")->fetchColumn();
        $soapBefore = $this->pdo->query("SELECT subjective FROM soap_notes")->fetchColumn();

        try {
            $this->svc->saveEncounterData('pat-1', ['blood_pressure' => '200/100'], $this->note('TAMPERED'), 'v1', 'default-clinic');
            $this->fail('A signed visit accepted an edit');
        } catch (VisitLockedException $e) {
            $this->assertStringContainsString('signed', $e->getMessage());
        }
        $this->assertSame($before, $this->pdo->query("SELECT soap_notes FROM past_visits WHERE visit_id = 'v1'")->fetchColumn());
        $this->assertSame($soapBefore, $this->pdo->query("SELECT subjective FROM soap_notes")->fetchColumn());
        $this->assertSame('120/80', $this->pdo->query("SELECT blood_pressure FROM vitals")->fetchColumn());
    }

    public function testASignedVisitCannotBeFinalisedAgain(): void
    {
        $this->finalise('v1');
        $this->expectException(VisitLockedException::class);
        $this->finalise('v1');
    }

    public function testANewVisitForTheSamePatientIsStillEditable(): void
    {
        $this->finalise('v1');
        $this->svc->saveEncounterData('pat-1', [], $this->note('next visit'), 'v2', 'default-clinic');
        $this->assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM soap_notes")->fetchColumn());
    }

    public function testThePrescriptionActionsRefuseASignedVisit(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../actions/encounter_save.php');
        $this->assertStringContainsString('isVisitSigned', $src);
        $this->assertStringContainsString('VisitLockedException', $src);
        // the lock is checked before the first prescription change
        $this->assertLessThan(strpos($src, "if (\$action === 'delete_rx')"), strpos($src, 'isVisitSigned'));
    }

    public function testTheVisitPageIsReadOnlyOnceSigned(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../clinical_visit.php');
        $this->assertStringContainsString('$visitLocked', $src);
        $this->assertStringContainsString('<fieldset', $src);
        $this->assertStringContainsString('Signed by', $src);
    }

    // ---- addenda ---------------------------------------------------------

    public function testAnAddendumIsEncryptedAttributedAndLeavesTheOriginalAlone(): void
    {
        $this->finalise('v1');
        $pvId = $this->pdo->query("SELECT id FROM past_visits")->fetchColumn();
        $original = $this->pdo->query("SELECT soap_notes, summary, signed_at FROM past_visits")->fetch();

        $_SESSION['user_id'] = 'doc-9';
        $_SESSION['user_name'] = 'Dr. Ravu';
        $id = $this->svc->addAddendum('pat-1', $pvId, '  Lab result back: normal.  ', 'default-clinic');

        $raw = $this->pdo->query("SELECT * FROM visit_addenda WHERE id = '$id'")->fetch();
        $this->assertStringNotContainsString('Lab result', $raw['body']);
        $this->assertTrue(Encryption::isEncrypted($raw['body']));
        $this->assertSame('doc-9', $raw['author_id']);
        $this->assertSame('Dr. Ravu', $raw['author_name']);

        $list = $this->svc->getAddenda($pvId, 'default-clinic');
        $this->assertCount(1, $list);
        $this->assertSame('Lab result back: normal.', $list[0]['body']);
        $this->assertNotEmpty($list[0]['created_at']);

        $this->assertSame($original, $this->pdo->query("SELECT soap_notes, summary, signed_at FROM past_visits")->fetch());
    }

    public function testAddendaNeedASignedVisitTextAndTheSameClinic(): void
    {
        $this->finalise('v1');
        $pvId = $this->pdo->query("SELECT id FROM past_visits")->fetchColumn();

        try { $this->svc->addAddendum('pat-1', $pvId, '   ', 'default-clinic'); $this->fail('empty accepted'); }
        catch (\InvalidArgumentException $e) { $this->assertTrue(true); }

        try { $this->svc->addAddendum('pat-1', $pvId, 'x', 'clinic-b'); $this->fail('other clinic accepted'); }
        catch (\InvalidArgumentException $e) { $this->assertTrue(true); }

        $this->assertSame([], $this->svc->getAddenda($pvId, 'clinic-b'));
    }

    public function testAddendaCanNeverBeDeleted(): void
    {
        $this->assertFalse(method_exists(EncounterService::class, 'deleteAddendum'));
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__), \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $rel = substr($f->getPathname(), strlen(dirname(__DIR__)) + 1);
            if (!str_ends_with($rel, '.php') || preg_match('#^(vendor|tests|\.git)/#', $rel)) { continue; }
            $s = (string) file_get_contents($f->getPathname());
            $this->assertDoesNotMatchRegularExpression('/(DELETE\s+FROM|UPDATE|DROP\s+TABLE)\s+`?visit_addenda/i', $s, "$rel changes or removes addenda");
        }
    }

    // ---- unsigned visits -------------------------------------------------

    public function testOpenEncountersOlderThanADayAreListed(): void
    {
        $ins = $this->pdo->prepare("INSERT INTO queue (id, tenant_id, patient_id, patient_name, mrn, time, doctor_name, status, created_at) VALUES (?, ?, 'pat-1', 'Alice Smith', 'MRN-1', '09:00', 'Dr. Tui', 'In Room', ?)");
        $now = strtotime('2026-12-31 12:00:00');
        $ins->execute(['q-old', 'default-clinic', date('Y-m-d H:i:s', $now - 30 * 3600)]);
        $ins->execute(['q-new', 'default-clinic', date('Y-m-d H:i:s', $now - 2 * 3600)]);
        $ins->execute(['q-other', 'clinic-b', date('Y-m-d H:i:s', $now - 50 * 3600)]);

        $rows = $this->svc->unsignedVisits('default-clinic', $now);
        $this->assertSame(['q-old'], array_column($rows, 'id'));
    }

    // ---- wiring ----------------------------------------------------------

    public function testNewActionsAreRegisteredAndGuarded(): void
    {
        $access = (string) file_get_contents(__DIR__ . '/../includes/access.php');
        $this->assertStringContainsString("'actions/note_template_save.php'", $access);
        $this->assertStringContainsString("'actions/visit_addendum_save.php'", $access);
        foreach (['actions/note_template_save.php', 'actions/visit_addendum_save.php'] as $f) {
            $src = (string) file_get_contents(__DIR__ . '/../' . $f);
            $this->assertStringContainsString('verifyCsrfToken', $src);
            $this->assertStringContainsString("'POST'", $src);
        }
        $this->assertStringContainsString("note_templates.php", (string) file_get_contents(__DIR__ . '/../includes/admin_nav.php'));
    }

    private function sorted(array $a): array
    {
        sort($a);
        return $a;
    }
}
