<?php
/**
 * Developer only: confirm or reject a payment a clinic reported, and save where clinics should pay.
 */
require_once __DIR__ . '/../core/SessionBootstrap.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../includes/autoloader.php';

use ClinicFlow\Shared\Container;
use ClinicFlow\Services\PaymentService;

requireAuth();
validateCsrfRequest();
requireRole(['Developer']);

$pay = Container::getInstance()->get(PaymentService::class);
$by = (string) ($_SESSION['user_name'] ?? 'Developer');
$action = $_POST['action'] ?? '';
$claim = trim((string) ($_POST['claim_id'] ?? ''));

if ($action === 'confirm_payment') {
    $r = $pay->confirm($claim, $by);
    setToast($r['ok'] ? 'Payment confirmed' : 'Not confirmed', $r['message'], $r['ok'] ? 'success' : 'error');
} elseif ($action === 'reject_payment') {
    $r = $pay->reject($claim, $by, (string) ($_POST['reason'] ?? ''));
    setToast($r['ok'] ? 'Payment rejected' : 'Not rejected', $r['message'], $r['ok'] ? 'success' : 'error');
} elseif ($action === 'save_payment_details') {
    $pay->saveDetails($_POST);
    setToast('Saved', 'Clinics will see these payment details on their Subscription page.');
}

header('Location: ' . nxSafeReferer('../developer.php'));
exit;
