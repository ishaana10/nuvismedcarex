<?php
/**
 * A clinic administrator reports a bank or M-PAiSA payment against one of the clinic's invoices.
 * The platform owner confirms it before anything is marked paid.
 */
require_once __DIR__ . '/../core/SessionBootstrap.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../includes/autoloader.php';

use ClinicFlow\Shared\Container;
use ClinicFlow\Shared\TenantContext;
use ClinicFlow\Services\PaymentService;

requireAuth();
validateCsrfRequest();
requireAccess('settings', 'edit');

$tenantId = TenantContext::getTenantId();
$back = '../admin.php?tab=subscription';
if (!nxThrottle('payment-claim:' . $tenantId, 10, 3600)) {
    setToast('Too many reports', 'Please wait a little before reporting another payment.', 'error');
    header('Location: ' . $back);
    exit;
}

$r = Container::getInstance()->get(PaymentService::class)->submitClaim($tenantId, (string) ($_SESSION['user_name'] ?? ''), $_POST);
setToast($r['ok'] ? 'Payment reported' : 'Check the payment', $r['message'], $r['ok'] ? 'success' : 'error');
header('Location: ' . $back);
exit;
