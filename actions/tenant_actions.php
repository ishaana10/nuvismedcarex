<?php
/**
 * Multi-Tenancy Clinic Actions Handler
 */
require_once __DIR__ . '/../core/SessionBootstrap.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security.php';

use ClinicFlow\Shared\Container;
use ClinicFlow\Services\TenantService;
use ClinicFlow\Services\TenantNotificationService;
use ClinicFlow\Services\EmailService;
use ClinicFlow\Services\MonitoringService;
use ClinicFlow\Shared\Logger;

requireAuth();
validateCsrfRequest();

$action = $_POST['action'] ?? $_GET['action'] ?? '';
$tenantService = Container::getInstance()->get(TenantService::class);
$logger = Container::getInstance()->get(Logger::class);


/** Address of this app as the browser reached it, for links in emails. */
function nxAppBaseUrl(): string {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $dir = str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/actions/x.php')));
    return ($https ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . ($dir === '/' || $dir === '.' ? '' : rtrim($dir, '/'));
}

if ($action === 'resend_verification') {
    requireRole(['Developer']);
    $tid = trim($_POST['tenant_id'] ?? '');
    $svc = new TenantNotificationService(getDB(), Container::getInstance()->get(EmailService::class));
    $r = $svc->sendVerification($tid, nxAppBaseUrl());
    setToast($r['sent'] ? 'Confirmation sent' : 'Not sent', $r['message'], $r['sent'] ? 'success' : 'error');
    header('Location: ' . (nxSafeReferer('../developer.php')));
    exit;
}

if ($action === 'switch_tenant') {
    // Working inside another clinic's records is a maintenance action, not an
    // everyday one: only developers may change the active clinic.
    if (nxCurrentRole() !== 'Developer') {
        setToast('Not allowed', 'Only a developer can change the active clinic. Ask your administrator if you need access to another clinic.', 'error');
        header('Location: ' . (nxSafeReferer('../index.php')));
        exit;
    }
    $tenantId = $_POST['tenant_id'] ?? '';
    if ($tenantService->switchTenant($tenantId)) {
        setToast('Clinic Switched', "Switched active clinic context to '{$tenantId}'.");
    } else {
        setToast('Switch Error', 'Invalid or inactive clinic selected.', 'error');
    }
    header('Location: ' . (nxSafeReferer('../admin.php?tab=tenants')));
    exit;
}

if ($action === 'save_tenant') {
    // A clinic's plan, price, status and storage are the platform owner's to set. A clinic
    // administrator must never be able to change them, nor any other clinic's record.
    requireRole(['Developer']);

    $id = trim($_POST['tenant_id'] ?? '');
    $name = trim($_POST['name'] ?? '');
    $code = trim($_POST['code'] ?? '');
    $plan = $_POST['plan'] ?? 'standard';
    $status = $_POST['status'] ?? 'active';
    $address = trim($_POST['address'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $storageLimitMb = (int)($_POST['storage_limit_mb'] ?? 500);
    $storageProvider = in_array($_POST['storage_provider'] ?? 'server', ['server', 'googledrive', 'onedrive'], true) ? $_POST['storage_provider'] : 'server';
    $planPrice = (float)($_POST['plan_price'] ?? 0.00);
    $billingCycle = trim($_POST['billing_cycle'] ?? 'monthly');
    $currency = trim($_POST['currency'] ?? 'FJD');
    $nextRenewalDate = trim($_POST['next_renewal_date'] ?? '');
    $billingEmail = trim($_POST['billing_email'] ?? '');
    $nuvisErpClientId = trim($_POST['nuvis_erp_client_id'] ?? '');
    $subscriptionStatus = trim($_POST['subscription_status'] ?? 'active');

    if ($id === '' || $name === '' || $code === '') {
        setToast('Validation Error', 'Tenant ID, Name, and Code are required.', 'error');
        header('Location: ../admin.php?tab=tenants');
        exit;
    }

    $isNewClinic = true;
    try {
        $existsStmt = getDB()->prepare("SELECT 1 FROM tenants WHERE id = ? LIMIT 1");
        $existsStmt->execute([$id]);
        $isNewClinic = !$existsStmt->fetchColumn();
    } catch (\Throwable $e) {}

    try {
        $tenantService->saveTenant([
            'id' => $id,
            'name' => $name,
            'code' => $code,
            'status' => $status,
            'plan' => $plan,
            'address' => $address,
            'phone' => $phone,
            'email' => $email,
            'storage_limit_mb' => $storageLimitMb,
            'storage_provider' => $storageProvider,
            'plan_price' => $planPrice,
            'billing_cycle' => $billingCycle,
            'currency' => $currency,
            'next_renewal_date' => $nextRenewalDate,
            'billing_email' => $billingEmail,
            'nuvis_erp_client_id' => $nuvisErpClientId,
            'subscription_status' => $subscriptionStatus
        ]);
        setToast('Clinic Saved', "Clinic tenant '{$name}' saved successfully with {$storageLimitMb}MB storage allocation.");

        // A new clinic: tell the owners, and ask the clinic to confirm its email.
        if ($isNewClinic) {
            try {
                $owners = [(string) ($_SESSION['user_email'] ?? '')];
                try {
                    $mon = (new MonitoringService(getDB()))->settings();
                    foreach (preg_split('/[,;\s]+/', (string) ($mon['monitor_recipients'] ?? '')) as $m) { $owners[] = $m; }
                } catch (\Throwable $e) {}
                $notify = new TenantNotificationService(getDB(), Container::getInstance()->get(EmailService::class));
                $res = $notify->clinicRegistered(
                    ['id' => $id, 'name' => $name, 'code' => $code, 'plan' => $plan, 'email' => $email],
                    (string) ($_SESSION['user_name'] ?? 'a developer'), $owners, nxAppBaseUrl()
                );
                $msg = $res['verification']['message'] . ($res['owner_notified'] ? ' You were emailed a registration notice.' : ' The registration notice to you could not be sent.');
                $erpRes = Container::getInstance()->get(\ClinicFlow\Services\NuvisErpService::class)->onClinicRegistered($id);
                $msg .= ' ' . $erpRes['message'];
                setToast('Clinic registered', $msg, ($res['verification']['sent'] && $res['owner_notified'] && $erpRes['ok']) ? 'success' : 'info');
            } catch (\Throwable $e) {
                $logger->error('Clinic registration emails failed: ' . $e->getMessage());
            }
        }
    } catch (\Throwable $e) {
        $logger->error("Failed to save clinic tenant: " . $e->getMessage());
        setToast('Error', 'Failed to save clinic tenant.', 'error');
    }

    header('Location: ' . (nxSafeReferer('../admin.php?tab=tenants')));
    exit;
}

header('Location: ../admin.php?tab=tenants');
exit;
