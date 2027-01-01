<?php
/**
 * Public page where a clinic registers itself and picks a plan.
 */
require_once __DIR__ . '/core/SessionBootstrap.php';
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/security.php';
require_once __DIR__ . '/includes/autoloader.php';

use ClinicFlow\Services\PlanService;

if (!empty($_SESSION['authenticated'])) {
    header('Location: index.php');
    exit;
}

$plans = (new PlanService(getDB()))->all(true);
$toast = getToast();
$csrfToken = generateCsrfToken();
$old = $_SESSION['signup_old'] ?? [];
$err = $_SESSION['signup_errors'] ?? [];
unset($_SESSION['signup_old'], $_SESSION['signup_errors']);
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
$val = static fn($k) => $h($old[$k] ?? '');
$money = static fn($p, $cur) => $cur . ' $' . number_format((float) $p, 2);
$chosenPlan = $old['plan'] ?? ($plans[0]['code'] ?? '');
$chosenCycle = ($old['cycle'] ?? 'monthly') === 'yearly' ? 'yearly' : 'monthly';
?>
<!DOCTYPE html>
<html class="h-full" lang="en">
<head>
    <meta charset="utf-8"/>
    <meta content="width=device-width, initial-scale=1.0" name="viewport"/>
    <title>Register your clinic - Medix</title>
    <meta name="robots" content="noindex">
    <?php include __DIR__ . '/includes/theme_head.php'; ?>
</head>
<body class="min-h-full font-sans text-slate-900 bg-background">
<main class="rg-wrap">
    <img src="assets/images/medix_logo.webp" alt="Medix by Nuvis Technologies" width="1200" height="507" class="nx-brandlogo nx-brandlogo-lg nx-logo-onlight"><img src="assets/images/medix_logo_dark.webp" alt="" width="1200" height="507" class="nx-brandlogo nx-brandlogo-lg nx-logo-ondark" aria-hidden="true">
    <h1 class="rg-h1">Register your clinic</h1>
    <p class="rg-lead">Choose a plan and create your administrator account. Your clinic is ready as soon as you submit, and your first invoice is emailed to you.</p>

    <?php if ($toast): ?>
        <div class="rg-note <?= $toast['type'] === 'error' ? 'rg-bad' : 'rg-ok' ?>" role="<?= $toast['type'] === 'error' ? 'alert' : 'status' ?>"><strong><?= $h($toast['title']) ?></strong> <?= $h($toast['message']) ?></div>
    <?php endif; ?>

    <?php if (!$plans): ?>
        <div class="rg-note rg-bad">Online registration is not open yet. Please contact Nuvis Technologies to set up your clinic.</div>
        <p class="rg-foot"><a href="login.php">Back to sign in</a></p>
    <?php else: ?>
    <form action="actions/register_clinic.php" method="POST" class="rg-form" novalidate>
        <input type="hidden" name="csrf_token" value="<?= $h($csrfToken) ?>">
        <div class="rg-trap" aria-hidden="true"><label>Leave this empty<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>

        <fieldset class="rg-set">
            <legend>1. Pick a plan</legend>
            <div class="rg-cycle" role="radiogroup" aria-label="Billing">
                <label><input type="radio" name="cycle" value="monthly" <?= $chosenCycle === 'monthly' ? 'checked' : '' ?>> Pay monthly</label>
                <label><input type="radio" name="cycle" value="yearly" <?= $chosenCycle === 'yearly' ? 'checked' : '' ?>> Pay yearly</label>
            </div>
            <?php if (isset($err['plan'])): ?><p class="rg-err"><?= $h($err['plan']) ?></p><?php endif; ?>
            <div class="rg-plans">
                <?php foreach ($plans as $pl): ?>
                    <label class="rg-plan">
                        <input type="radio" name="plan" value="<?= $h($pl['code']) ?>" <?= $chosenPlan === $pl['code'] ? 'checked' : '' ?> required>
                        <span class="rg-plan-body">
                            <span class="rg-plan-name"><?= $h($pl['name']) ?></span>
                            <span class="rg-plan-price rg-m"><?= $h($money($pl['price_monthly'], $pl['currency'])) ?> <small>/ month</small></span>
                            <span class="rg-plan-price rg-y"><?= $h($money((new PlanService(getDB()))->priceFor($pl, 'yearly'), $pl['currency'])) ?> <small>/ year</small></span>
                            <?php if ($pl['description'] !== ''): ?><span class="rg-plan-desc"><?= $h($pl['description']) ?></span><?php endif; ?>
                            <?php if ($pl['highlights_list']): ?>
                                <ul><?php foreach ($pl['highlights_list'] as $line): ?><li><?= $h($line) ?></li><?php endforeach; ?></ul>
                            <?php endif; ?>
                        </span>
                    </label>
                <?php endforeach; ?>
            </div>
        </fieldset>

        <fieldset class="rg-set">
            <legend>2. About the clinic</legend>
            <label class="rg-field">Clinic name<input class="form-input" type="text" name="clinic_name" value="<?= $val('clinic_name') ?>" maxlength="120" required autocomplete="organization"><?php if (isset($err['clinic_name'])): ?><span class="rg-err" role="alert"><?= $h($err['clinic_name']) ?></span><?php endif; ?></label>
            <label class="rg-field"><span>Phone <span class="rg-opt">(optional)</span></span><input class="form-input" type="tel" name="phone" value="<?= $val('phone') ?>" maxlength="40" autocomplete="tel"></label>
            <label class="rg-field"><span>Address <span class="rg-opt">(optional)</span></span><input class="form-input" type="text" name="address" value="<?= $val('address') ?>" maxlength="255" autocomplete="street-address"></label>
        </fieldset>

        <fieldset class="rg-set">
            <legend>3. Your administrator account</legend>
            <label class="rg-field">Your name<input class="form-input" type="text" name="contact_name" value="<?= $val('contact_name') ?>" maxlength="100" required autocomplete="name"><?php if (isset($err['contact_name'])): ?><span class="rg-err" role="alert"><?= $h($err['contact_name']) ?></span><?php endif; ?></label>
            <label class="rg-field">Email<input class="form-input" type="email" name="email" value="<?= $val('email') ?>" maxlength="150" required autocomplete="email" placeholder="name@yourclinic.com.fj"><span class="rg-help">You sign in with this address. We send your confirmation link and invoices here.</span><?php if (isset($err['email'])): ?><span class="rg-err" role="alert"><?= $h($err['email']) ?></span><?php endif; ?></label>
            <label class="rg-field">Password<input class="form-input" type="password" name="password" required minlength="10" autocomplete="new-password"><span class="rg-help">At least 10 characters, with a capital letter, a small letter and a number.</span><?php if (isset($err['password'])): ?><span class="rg-err" role="alert"><?= $h($err['password']) ?></span><?php endif; ?></label>
        </fieldset>

        <button type="submit" class="rg-submit">Register clinic</button>
        <p class="rg-foot">Already registered? <a href="login.php">Sign in</a></p>
    </form>
    <?php endif; ?>
</main>
</body>
</html>
