<?php
/**
 * Subscription plan management (developer only):
 *  - save_plan   : create or edit a plan's price, limits, areas and highlights
 *  - apply_plan  : put a clinic on a plan (sets its plan, price for its billing cycle, storage)
 */
require_once __DIR__ . '/../core/SessionBootstrap.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security.php';

use ClinicFlow\Shared\Container;
use ClinicFlow\Services\PlanService;

requireAuth();
validateCsrfRequest();
requireRole(['Developer']);

$plans = Container::getInstance()->get(PlanService::class);
$action = $_POST['action'] ?? '';
$back = nxSafeReferer('../developer.php');

if ($action === 'save_plan') {
    [$ok, $msg] = $plans->save($_POST);
    setToast($ok ? 'Plan saved' : 'Check the plan', $msg, $ok ? 'success' : 'error');
} elseif ($action === 'apply_plan') {
    $tenantId = trim($_POST['tenant_id'] ?? '');
    $code = trim($_POST['plan_code'] ?? '');
    $cycle = trim($_POST['billing_cycle'] ?? 'monthly');
    if ($tenantId !== '' && $plans->applyToTenant($tenantId, $code, $cycle)) {
        setToast('Plan applied', 'The clinic is now on that plan, with its price and storage. Invoices already raised are not changed.');
    } else {
        setToast('Not applied', 'Choose a clinic and an existing plan.', 'error');
    }
}

header('Location: ' . $back);
exit;
