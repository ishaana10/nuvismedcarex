<?php
/**
 * A slim banner for clinic administrators when a subscription invoice is due within a week or overdue.
 * Included at the top of the main content area (see header.php). Silent on any error.
 */
if (!function_exists('nxRenderSubscriptionNotice')) {
    function nxRenderSubscriptionNotice(): void
    {
        try {
            if (empty($_SESSION['authenticated']) || nxCurrentRole() === 'Developer' || !nxCan('settings', 'edit')) return;
            if (basename($_SERVER['SCRIPT_NAME'] ?? '') === 'admin.php' && ($_GET['tab'] ?? '') === 'subscription') return;
            $tenant = \ClinicFlow\Shared\TenantContext::getTenantId();
            $c = $_SESSION['sub_notice'] ?? null;
            if (!is_array($c) || ($c['t'] ?? '') !== $tenant || (time() - (int) ($c['at'] ?? 0)) > 120) {
                $db = getDB();
                $n = (new \ClinicFlow\Services\SubscriptionAccessService($db, new \ClinicFlow\Services\EmailService($db)))->noticeFor($tenant);
                $c = $_SESSION['sub_notice'] = ['t' => $tenant, 'n' => $n, 'at' => time()];
            }
            $n = $c['n'] ?? null;
            if (!$n) return;
            $h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
            echo '<div class="nx-subnotice ' . ($n['level'] === 'late' ? 'is-late' : 'is-due') . '" role="status"><span class="material-symbols-outlined" aria-hidden="true">'
                . ($n['level'] === 'late' ? 'error' : 'event_upcoming') . '</span><span>' . $h($n['text'])
                . '</span><a href="admin.php?tab=subscription">Pay now</a></div>';
        } catch (\Throwable $e) {
            return;
        }
    }
}
nxRenderSubscriptionNotice();
