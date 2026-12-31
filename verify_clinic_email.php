<?php
/**
 * Public page the clinic reaches from its confirmation email.
 */
require_once __DIR__ . '/core/SessionBootstrap.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/autoloader.php';

use ClinicFlow\Services\TenantNotificationService;
use ClinicFlow\Services\EmailService;

$token = trim((string) ($_GET['token'] ?? ''));
$pdo = getDB();

if (!nxThrottle('verify-clinic-ip:' . ($_SERVER['REMOTE_ADDR'] ?? 'x'), 30, 600)) {
    http_response_code(429);
    header('Retry-After: 600');
    exit('Too many attempts from this connection. Please wait a few minutes and try again.');
}

$clinic = $token !== '' ? (new TenantNotificationService($pdo, new EmailService($pdo)))->confirm($token) : null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Confirm email | Medix</title>
    <meta name="robots" content="noindex,nofollow">
    <meta name="referrer" content="no-referrer">
    <style nonce="<?= htmlspecialchars(nxCspNonce(), ENT_QUOTES) ?>">
        body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f4f7fb;font-family:system-ui,-apple-system,"Segoe UI",Arial,sans-serif;color:#0f172a}
        main{background:#fff;border:1px solid #e2e8f0;border-radius:16px;padding:32px;max-width:440px;margin:16px;text-align:center}
        h1{font-size:22px;margin:12px 0 8px} p{color:#475569;line-height:1.5;margin:0 0 8px} .by{font-size:13px;color:#64748b}
        .ok{color:#047857}.bad{color:#b91c1c} .brand{color:#164487;font-size:18px}
    </style>
</head>
<body>
<main>
    <div class="by"><strong class="brand">Medix</strong> by Nuvis Technologies</div>
    <?php if ($clinic !== null): ?>
        <h1 class="ok">Email confirmed</h1>
        <p>Thank you. The email address for <strong><?= htmlspecialchars($clinic) ?></strong> is now confirmed.</p>
        <p><a href="login.php">Sign in</a></p>
    <?php else: ?>
        <h1 class="bad">This link cannot be used</h1>
        <p>It may have expired or already been used. Sign in with your email and password and we will email you a fresh link.</p>
    <?php endif; ?>
</main>
</body>
</html>
