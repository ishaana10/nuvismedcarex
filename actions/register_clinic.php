<?php
/**
 * Public clinic sign-up (no login). Thin wrapper: all the work is in ClinicSignupService.
 */
require_once __DIR__ . '/../core/SessionBootstrap.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../includes/autoloader.php';

use ClinicFlow\Shared\Container;
use ClinicFlow\Services\ClinicSignupService;

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Location: ../register_clinic.php');
    exit;
}
validateCsrfRequest();

$ip = $_SERVER['REMOTE_ADDR'] ?? 'x';
// A hidden field real people never see: bots fill it in. Pretend it worked so they learn nothing.
if (trim((string) ($_POST['website'] ?? '')) !== '') {
    setToast('Clinic registered', 'Thank you. Check your email to confirm your address, then sign in.');
    header('Location: ../login.php');
    exit;
}
if (!nxThrottle('signup-ip:' . $ip, 4, 3600) || !nxThrottle('signup-email:' . strtolower(trim((string) ($_POST['email'] ?? ''))), 3, 3600)) {
    setToast('Too many sign-ups', 'Please wait a while before registering again.', 'error');
    header('Location: ../register_clinic.php');
    exit;
}

$result = Container::getInstance()->get(ClinicSignupService::class)->register($_POST, nxAppBaseUrl());
if (!$result['ok']) {
    // Keep what they typed (never the password) so they only fix what is wrong.
    $_SESSION['signup_old'] = array_diff_key($_POST, ['password' => 1, 'csrf_token' => 1]);
    $_SESSION['signup_errors'] = $result['errors'] ?? [];
    setToast('Check your details', $result['message'], 'error');
    header('Location: ../register_clinic.php');
    exit;
}

unset($_SESSION['signup_old'], $_SESSION['signup_errors']);
setToast('Clinic registered', 'We have emailed you a link to confirm your address and your first invoice. Sign in with the email and password you just chose.');
header('Location: ../login.php');
exit;
