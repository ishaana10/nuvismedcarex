<?php

namespace ClinicFlow\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use ClinicFlow\Services\EncounterService;
use ClinicFlow\Services\MigrationRunner;
use ClinicFlow\Services\VitalsUnits as V;

class VitalsUnitsTest extends TestCase {
    private function ok(array $v, string $sys = V::METRIC): void {
        $this->assertNull(V::problem($v, $sys), json_encode($v));
    }

    private function bad(array $v, string $sys = V::METRIC, string $like = ''): void {
        $p = V::problem($v, $sys);
        $this->assertNotNull($p, 'should be refused: ' . json_encode($v));
        if ($like !== '') { $this->assertStringContainsString($like, $p); }
    }

    public function testMetricIsTheDefault(): void {
        $this->assertSame('metric', V::normalize(null));
        $this->assertSame('metric', V::normalize('nonsense'));
        $this->assertSame('imperial', V::normalize('imperial'));
    }

    public function testNormalReadingsPass(): void {
        $this->ok(['blood_pressure' => '120/80', 'heart_rate' => '72', 'temperature' => '36.8', 'weight' => '72.5', 'height' => '168', 'respiratory_rate' => '16', 'oxygen_sat' => '98', 'sugar' => '5.4 mmol/L']);
        $this->ok(['temperature' => '98.6', 'weight' => '145', 'height' => '66'], V::IMPERIAL);
        $this->ok([]);                       // nothing measured is fine
        $this->ok(['heart_rate' => '']);
    }

    public function testSlipsAreCaught(): void {
        $this->bad(['blood_pressure' => '9999/1'], V::METRIC, 'blood pressure');
        $this->bad(['blood_pressure' => '80/120'], V::METRIC, 'does not look right');
        $this->bad(['blood_pressure' => 'high'], V::METRIC, 'two numbers');
        $this->bad(['heart_rate' => '900'], V::METRIC, 'Heart rate');
        $this->bad(['temperature' => '99'], V::METRIC, '°C');
        $this->bad(['temperature' => '36.8'], V::IMPERIAL, '°F');   // Celsius typed into a Fahrenheit clinic
        $this->bad(['oxygen_sat' => '150'], V::METRIC, 'Oxygen');
        $this->bad(['weight' => '700'], V::METRIC, 'Weight');
        $this->bad(['height' => '5.5'], V::METRIC, 'Height');       // feet typed as centimetres
        $this->bad(['weight' => 'heavy'], V::METRIC, 'number');
        $this->bad(['sugar' => 'ok'], V::METRIC, 'number');
    }

    public function testBmiFollowsTheUnits(): void {
        $this->assertSame(24.8, V::bmi(70, 168, V::METRIC));
        $this->assertSame(23.4, V::bmi(145, 66, V::IMPERIAL));
        $this->assertNull(V::bmi(null, 168, V::METRIC));
        $this->assertNull(V::bmi(70, 0, V::METRIC));
    }

    public function testSavedWeightKeepsItsDecimalAndBmiIsMetric(): void {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        require_once __DIR__ . '/../config/database.php';
        \executeAutoSchemaMigrations($pdo);
        (new MigrationRunner($pdo))->run();
        $pdo->exec("INSERT INTO patients (id, tenant_id, mrn, first_name, last_name, dob, age, gender, registration_date) VALUES ('p1', 'default-clinic', 'MRN1', 'Ana', 'Ravu', '1990-01-01', 36, 'Female', '2025-01-01')");
        (new EncounterService($pdo))->saveEncounter('p1', ['weight' => '72.5', 'height' => '170', 'temperature' => '36.8', 'heart_rate' => '70'], ['subjective' => 'x', 'objective' => '', 'icd_code' => 'J06.9', 'plan' => ''], [], false, null, 'default-clinic');
        $row = $pdo->query("SELECT weight, height, temperature, bmi FROM vitals WHERE patient_id = 'p1'")->fetch(PDO::FETCH_ASSOC);
        $this->assertEquals(72.5, (float) $row['weight']);
        $this->assertEquals(36.8, (float) $row['temperature']);
        $this->assertEquals(25.1, (float) $row['bmi']);
    }

    public function testSnapshotKeepsOnlyWhatWasMeasuredAndRecordsUnits(): void
    {
        $snap = \ClinicFlow\Services\VitalsUnits::snapshot(['blood_pressure' => '118/76', 'heart_rate' => '', 'weight' => '72,5', 'height' => '170'], 'metric');
        $this->assertSame('metric', $snap['units']);
        $this->assertNull($snap['heart_rate']);
        $this->assertNull($snap['temperature']);
        $this->assertSame(25.1, $snap['bmi']);
    }

    public function testDescribeShowsUnitsAndNeverInventsReadings(): void
    {
        $rows = \ClinicFlow\Services\VitalsUnits::describe(\ClinicFlow\Services\VitalsUnits::snapshot(['temperature' => '36.8', 'weight' => '70'], 'metric'));
        $this->assertSame([['Temp', '36.8 °C'], ['Weight', '70 kg']], $rows);
        $this->assertSame([], \ClinicFlow\Services\VitalsUnits::describe(\ClinicFlow\Services\VitalsUnits::snapshot([], 'metric')));
    }

    public function testDescribeOldRecordsWithoutUnitsGuessOnlyTemperature(): void
    {
        $rows = \ClinicFlow\Services\VitalsUnits::describe(['temperature' => '98.6', 'weight' => '145']);
        $this->assertSame([['Temp', '98.6 °F'], ['Weight', '145']], $rows);
        $rows = \ClinicFlow\Services\VitalsUnits::describe(['temperature' => '37.1']);
        $this->assertSame([['Temp', '37.1 °C']], $rows);
    }
}
