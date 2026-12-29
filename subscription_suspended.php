<?php
/**
 * Where a suspended clinic lands: why, and how to get access back.
 */
require_once __DIR__ . '/core/SessionBootstrap.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/autoloader.php';

requireAuth();
$canPay = nxCan('settings', 'view');
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
?>
<!DOCTYPE html>
<html class="h-full" lang="en">
<head>
    <meta charset="utf-8"/>
    <meta content="width=device-width, initial-scale=1.0" name="viewport"/>
    <title>Access paused - Medix</title>
    <meta name="robots" content="noindex">
    <?php include __DIR__ . '/includes/theme_head.php'; ?>
</head>
<body class="min-h-full font-sans text-slate-900 bg-background">
<main class="rg-wrap">
    <span class="nx-lockup nx-lockup-lg" role="img" aria-label="Medix by Nuvis Technologies"><img src="assets/images/medix_mark.webp" alt="" width="437" height="460"><span class="nx-lockup-text"><b>Medix</b><i>by Nuvis Technologies</i></span></span>
    <h1 class="rg-h1">Your clinic's access is paused</h1>
    <p class="rg-lead">A subscription invoice is unpaid and past its grace period. Your patient records and data are safe, and nothing has been deleted.</p>
    <div class="rg-note rg-bad">Access returns as soon as the payment is confirmed.</div>
    <?php if ($canPay): ?>
        <p><a class="rg-submit rg-link" href="admin.php?tab=subscription">See the invoice and report your payment</a></p>
    <?php else: ?>
        <p class="rg-lead">Please ask your clinic administrator to open Administration &gt; Subscription and report the payment.</p>
    <?php endif; ?>
    <p class="rg-foot"><a href="actions/logout.php">Sign out</a></p>
</main>
</body>
</html>
