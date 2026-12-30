<?php

namespace ClinicFlow\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use ClinicFlow\Services\AccessControl;
use ClinicFlow\Services\MigrationRunner;
use ClinicFlow\Services\PlanService;

class PlanServiceTest extends TestCase {
    private PDO $pdo;
    private PlanService $plans;

    protected function setUp(): void {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        require_once __DIR__ . '/../config/database.php';
        \executeAutoSchemaMigrations($this->pdo);
        (new MigrationRunner($this->pdo))->run();
        $this->pdo->exec("DELETE FROM tenants");
        $this->pdo->exec("INSERT INTO tenants (id,name,code,status,plan) VALUES ('c1','Clinic One','C1','active','starter')");
        $this->plans = new PlanService($this->pdo);
    }

    public function testSeededPlansExistButAreNotOfferedAndLimitNothing(): void {
        $codes = array_column($this->plans->all(), 'code');
        $this->assertSame(['starter', 'standard', 'enterprise'], $codes);
        $this->assertSame([], $this->plans->all(true), 'hidden from sign-up until you tick Offer on sign-up');
        $this->assertNull($this->plans->includedModules('starter'));
        $ac = new AccessControl($this->pdo, 'c1');
        $this->assertSame(AccessControl::FULL, $ac->level('Administrator', 'inventory'), 'no restriction until the plan is edited');
    }

    public function testStaffCapCountsActiveStaffOfThatClinicOnly(): void {
        $this->plans->save(['code' => 'starter', 'name' => 'Starter', 'price_monthly' => '10', 'price_yearly' => '100',
            'max_users' => 2, 'storage_limit_mb' => 500, 'modules' => [], 'highlights' => '', 'active' => 1, 'is_public' => 1]);
        $ins = $this->pdo->prepare("INSERT INTO doctors (id, tenant_id, name, specialty, email, password_hash, role, is_active) VALUES (?,?,?,'GP',?,?,?,?)");
        $ins->execute(['d1', 'c1', 'A', 'a@x.test', 'x', 'Doctor', 1]);
        $ins->execute(['d2', 'c1', 'B', 'b@x.test', 'x', 'Doctor', 0]);
        $ins->execute(['d3', 'other', 'C', 'c@x.test', 'x', 'Doctor', 1]);
        $this->assertFalse($this->plans->staffCapReached('c1'), '1 active of 2 allowed');
        $ins->execute(['d4', 'c1', 'D', 'd@x.test', 'x', 'Doctor', 1]);
        $this->assertTrue($this->plans->staffCapReached('c1'), '2 active of 2 allowed: no room for another');
        $this->assertFalse($this->plans->staffCapReached('c1', 'd4'), 'an account already counted can be edited');
    }

    public function testEditingAPlanChangesPriceAndFeatures(): void {
        [$ok] = $this->plans->save([
            'code' => 'starter', 'name' => 'Starter', 'price_monthly' => '120.5', 'price_yearly' => '1200',
            'max_users' => 3, 'storage_limit_mb' => 1000, 'modules' => ['billing', 'charts', 'nonsense'],
            'highlights' => "Up to 3 staff\n\n  Email support \n", 'active' => 1, 'is_public' => 1,
        ]);
        $this->assertTrue($ok);
        $p = (new PlanService($this->pdo))->find('starter');
        $this->assertEquals(120.5, $p['price_monthly']);
        $this->assertSame(['charts', 'billing'], $p['modules'], 'only real optional areas, in the app order');
        $this->assertSame(['Up to 3 staff', 'Email support'], $p['highlights_list']);
        $this->assertCount(1, $this->plans->all(true));
    }

    public function testAPlanCanLeaveAreasOutAndTheClinicLosesAccessToThem(): void {
        $this->plans->save(['code' => 'starter', 'name' => 'Starter', 'modules' => ['billing', 'encounters', 'charts'], 'active' => 1]);
        $ac = new AccessControl($this->pdo, 'c1');
        $this->assertSame(AccessControl::NONE, $ac->level('Administrator', 'inventory'));
        $this->assertSame(AccessControl::NONE, $ac->level('Administrator', 'documents'));
        $this->assertSame(AccessControl::FULL, $ac->level('Administrator', 'billing'));
        $this->assertSame(AccessControl::FULL, $ac->level('Administrator', 'patients'), 'core areas are always on');
        $this->assertSame(AccessControl::FULL, $ac->level('Administrator', 'users'));
        $this->assertSame(AccessControl::FULL, $ac->level('Developer', 'inventory'), 'the platform owner is never locked out');
    }

    public function testUnticktingEverythingMeansNoOptionalAreas(): void {
        $this->plans->save(['code' => 'starter', 'name' => 'Starter', 'modules' => [], 'active' => 1]);
        $this->assertSame([], $this->plans->includedModules('starter'));
        $this->assertTrue($this->plans->excludes('starter', 'billing'));
        $this->assertFalse($this->plans->excludes('starter', 'patients'));
    }

    public function testApplyingAPlanSetsPriceStorageAndCycle(): void {
        $this->plans->save(['code' => 'standard', 'name' => 'Standard', 'price_monthly' => 200, 'price_yearly' => 0, 'storage_limit_mb' => 2048, 'active' => 1]);
        $this->assertTrue($this->plans->applyToTenant('c1', 'standard', 'monthly'));
        $t = $this->pdo->query("SELECT plan, plan_price, billing_cycle, storage_limit_mb FROM tenants WHERE id='c1'")->fetch(PDO::FETCH_ASSOC);
        $this->assertSame(['standard', 200.0, 'monthly', 2048], [$t['plan'], (float) $t['plan_price'], $t['billing_cycle'], (int) $t['storage_limit_mb']]);
        $this->plans->applyToTenant('c1', 'standard', 'yearly');
        $this->assertEquals(2400.0, (float) $this->pdo->query("SELECT plan_price FROM tenants WHERE id='c1'")->fetchColumn(), 'yearly falls back to 12 x monthly');
        $this->assertFalse($this->plans->applyToTenant('c1', 'nope', 'monthly'));
    }

    public function testBadInputIsRefused(): void {
        $this->assertFalse($this->plans->save(['code' => 'Bad Code!', 'name' => 'X'])[0]);
        $this->assertFalse($this->plans->save(['code' => 'ok-code', 'name' => ' '])[0]);
        $this->assertSame(0, $this->plans->maxUsers('unknown'));
    }
}
