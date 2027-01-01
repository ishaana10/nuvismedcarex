<?php
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/security.php';

require_once __DIR__ . '/core/SessionBootstrap.php';

$currentUserRole = $_SESSION['user_role'] ?? $_SESSION['role'] ?? 'Doctor';
if ($currentUserRole !== 'Developer') {
    setToast("Access Denied", "Developer Options are strictly restricted to system developers.", "error");
    header("Location: index.php");
    exit;
}

$pageTitle = "Developer Options - Medix";
$activePage = "developer";
require_once __DIR__ . '/includes/pagination.php';
include __DIR__ . '/includes/header.php';

$pdo = getDB();
$currentTenantId = \ClinicFlow\Shared\TenantContext::getTenantId();

// Settings for the active clinic: its own values over the shared defaults
$settings = nxSettings();

$tenantService = \ClinicFlow\Shared\Container::getInstance()->get(\ClinicFlow\Services\TenantService::class);
$tenantsList = $tenantService->getAllTenants();
$planService = \ClinicFlow\Shared\Container::getInstance()->get(\ClinicFlow\Services\PlanService::class);
$allPlans = $planService->all();
$paymentService = \ClinicFlow\Shared\Container::getInstance()->get(\ClinicFlow\Services\PaymentService::class);
$pendingClaims = $paymentService->pending();
$payDetails = $paymentService->details();
$currentTenantId = \ClinicFlow\Shared\TenantContext::getTenantId();
$labOrderService = \ClinicFlow\Shared\Container::getInstance()->get(\ClinicFlow\Services\LabOrderService::class);
$uploadService = \ClinicFlow\Shared\Container::getInstance()->get(\ClinicFlow\Services\FileUploadService::class);
$cloudSettings = $uploadService->getCloudSettings();

// Where documents go, for the whole installation
$cloudCfgProvider = (string) (\ClinicFlow\Services\Cloud\CloudConfig::get()['provider'] ?? 'local');
$cloudCfgLabel = $cloudCfgProvider === 'local'
    ? 'This server only'
    : (\ClinicFlow\Services\Cloud\Cloud::labels()[$cloudCfgProvider] ?? $cloudCfgProvider);

// --- Subscriptions, wish board and broadcast alerts (developer view) --------
$subscriptionService = \ClinicFlow\Shared\Container::getInstance()->get(\ClinicFlow\Services\SubscriptionService::class);
$alertService        = \ClinicFlow\Shared\Container::getInstance()->get(\ClinicFlow\Services\DeveloperAlertService::class);
$wishService         = \ClinicFlow\Shared\Container::getInstance()->get(\ClinicFlow\Services\WishBoardService::class);

$subTenantId = $_GET['subtenant'] ?? $currentTenantId;
$devSubPayments = $subscriptionService->getPayments($subTenantId);
$devSubSummary  = $subscriptionService->getSummary($subTenantId);
$devSubTenant   = $tenantService->getTenantById($subTenantId) ?? [];
$allDevAlerts   = $alertService->listAllAlerts();
$wishStatusCounts = $wishService->statusCounts(null);
$wishTotal = array_sum($wishStatusCounts);

$erpService = \ClinicFlow\Shared\Container::getInstance()->get(\ClinicFlow\Services\NuvisErpService::class);
$erpConfig = $erpService->config();
$erpInvoiceTenant = $_GET['erptenant'] ?? $currentTenantId;
$erpInvoices = $erpService->listInvoices($erpInvoiceTenant);
$erpLogs = $erpService->recentLogs(20);
$erpWebhookUrl = $erpService->webhookUrl();

// Monitoring dashboard data
$monService = \ClinicFlow\Shared\Container::getInstance()->get(\ClinicFlow\Services\MonitoringService::class);
$monSettings = $monService->settings();
$monApp = $monService->appMetrics();
$monErrors = $monService->errorStats();
$monDb = $monService->dbHealth();
$monCache = $monService->cacheHealth();
$monTenants = $monService->tenantHealth();
$monIncidents = $monService->runHealthChecks();
$monCronUrl = $monService->cronUrl($monSettings['monitor_cron_token']);
$fmtBytes = function ($b) {
    $b = (float) $b; if ($b <= 0) return '0 B';
    $u = ['B','KB','MB','GB','TB']; $i = (int) floor(log($b, 1024));
    return round($b / (1024 ** $i), 1) . ' ' . $u[min($i, 4)];
};
?>

<div class="mb-6 flex flex-col md:flex-row md:items-center justify-between gap-4">
    <div>
        <h1 class="text-2xl font-bold text-on-surface flex items-center gap-2">
            <span class="material-symbols-outlined text-primary text-2xl">code</span>
            <span>Developer Workspace & System Diagnostics</span>
        </h1>
        <p class="text-xs text-outline font-medium">Independent developer controls: Git continuous deployment, error logs, database diagnostics, and environment configuration</p>
    </div>

    <div class="flex items-center gap-2">
        <span class="px-3 py-1 bg-amber-100 text-amber-900 border border-amber-300 rounded-xl text-xs font-bold flex items-center gap-1.5 shadow-2xs">
            <span class="material-symbols-outlined text-sm text-amber-700">shield</span>
            <span>Developer Level Access</span>
        </span>
    </div>
</div>

<!-- Developer Child Tabs Navigation -->
<div id="dev-tabs" class="nx-tabs-scroll flex border-b border-outline-variant/30 mb-6 space-x-2 text-xs font-bold flex-wrap">
    <button type="button" data-on-click="switchDevTab('git')" id="dev-tab-btn-git" class="px-4 py-2.5 rounded-t-xl transition flex items-center gap-1.5 bg-primary text-white">
        <span class="material-symbols-outlined text-base">update</span>
        <span>Git Updates & Terminal</span>
    </button>
    <button type="button" data-on-click="switchDevTab('tenants')" id="dev-tab-btn-tenants" class="px-4 py-2.5 rounded-t-xl transition flex items-center gap-1.5 text-on-surface-variant hover:bg-surface-container-high">
        <span class="material-symbols-outlined text-base">apartment</span>
        <span>Multi-Tenancy Clinics</span>
    </button>
    <button type="button" data-on-click="switchDevTab('tax')" id="dev-tab-btn-tax" class="px-4 py-2.5 rounded-t-xl transition flex items-center gap-1.5 text-on-surface-variant hover:bg-surface-container-high">
        <span class="material-symbols-outlined text-base">point_of_sale</span>
        <span>Tax Rates</span>
    </button>
    <button type="button" data-on-click="switchDevTab('encryption')" id="dev-tab-btn-encryption" class="px-4 py-2.5 rounded-t-xl transition flex items-center gap-1.5 text-on-surface-variant hover:bg-surface-container-high">
        <span class="material-symbols-outlined text-base">key</span>
        <span>Encryption</span>
    </button>
    <button type="button" data-on-click="switchDevTab('cloud')" id="dev-tab-btn-cloud" class="px-4 py-2.5 rounded-t-xl transition flex items-center gap-1.5 text-on-surface-variant hover:bg-surface-container-high">
        <span class="material-symbols-outlined text-base">cloud</span>
        <span>Cloud Storage & Drive</span>
    </button>
    <button type="button" data-on-click="switchDevTab('lab')" id="dev-tab-btn-lab" class="px-4 py-2.5 rounded-t-xl transition flex items-center gap-1.5 text-on-surface-variant hover:bg-surface-container-high">
        <span class="material-symbols-outlined text-base">science</span>
        <span>Lab Catalog & Customization</span>
    </button>
    <button type="button" data-on-click="switchDevTab('pagination')" id="dev-tab-btn-pagination" class="px-4 py-2.5 rounded-t-xl transition flex items-center gap-1.5 text-on-surface-variant hover:bg-surface-container-high">
        <span class="material-symbols-outlined text-base">format_list_numbered</span>
        <span>Pagination Settings</span>
    </button>
    <button type="button" data-on-click="switchDevTab('rbac')" id="dev-tab-btn-rbac" class="px-4 py-2.5 rounded-t-xl transition flex items-center gap-1.5 text-on-surface-variant hover:bg-surface-container-high">
        <span class="material-symbols-outlined text-base">admin_panel_settings</span>
        <span>Role Permissions & Access Control</span>
    </button>
    <button type="button" data-on-click="switchDevTab('redis')" id="dev-tab-btn-redis" class="px-4 py-2.5 rounded-t-xl transition flex items-center gap-1.5 text-on-surface-variant hover:bg-surface-container-high">
        <span class="material-symbols-outlined text-base">memory</span>
        <span>Redis Cache & Sessions</span>
    </button>
    <button type="button" data-on-click="switchDevTab('logs')" id="dev-tab-btn-logs" class="px-4 py-2.5 rounded-t-xl transition flex items-center gap-1.5 text-on-surface-variant hover:bg-surface-container-high">
        <span class="material-symbols-outlined text-base">bug_report</span>
        <span>Error Logs & Diagnostics</span>
    </button>
    <button type="button" data-on-click="switchDevTab('integrations')" id="dev-tab-btn-integrations" class="px-4 py-2.5 rounded-t-xl transition flex items-center gap-1.5 text-on-surface-variant hover:bg-surface-container-high">
        <span class="material-symbols-outlined text-base">api</span>
        <span>API Integration & Webhooks</span>
    </button>
    <button type="button" data-on-click="switchDevTab('database')" id="dev-tab-btn-database" class="px-4 py-2.5 rounded-t-xl transition flex items-center gap-1.5 text-on-surface-variant hover:bg-surface-container-high">
        <span class="material-symbols-outlined text-base">database</span>
        <span>Database &amp; Migrations</span>
        <?php
        $nxPendingCount = 0;
        try {
            $nxPendingCount = count((new \ClinicFlow\Services\MigrationRunner($pdo))->pending());
        } catch (\Throwable $e) {
            error_log('[developer] pending migrations: ' . $e->getMessage());
        }
        if ($nxPendingCount > 0): ?>
            <span class="px-1.5 py-0.5 rounded-full bg-amber-500 text-white text-[10px] font-bold"><?= $nxPendingCount ?></span>
        <?php endif; ?>
    </button>
    <button type="button" data-on-click="switchDevTab('subscriptions')" id="dev-tab-btn-subscriptions" class="px-4 py-2.5 rounded-t-xl transition flex items-center gap-1.5 text-on-surface-variant hover:bg-surface-container-high">
        <span class="material-symbols-outlined text-base">credit_card</span>
        <span>Subscriptions &amp; Payments<?= $pendingClaims ? ' (' . count($pendingClaims) . ')' : '' ?></span>
    </button>
    <button type="button" data-on-click="switchDevTab('plans')" id="dev-tab-btn-plans" class="px-4 py-2.5 rounded-t-xl transition flex items-center gap-1.5 text-on-surface-variant hover:bg-surface-container-high">
        <span class="material-symbols-outlined text-base">workspace_premium</span>
        <span>Plans &amp; pricing</span>
    </button>
    <button type="button" data-on-click="switchDevTab('alerts')" id="dev-tab-btn-alerts" class="px-4 py-2.5 rounded-t-xl transition flex items-center gap-1.5 text-on-surface-variant hover:bg-surface-container-high">
        <span class="material-symbols-outlined text-base">campaign</span>
        <span>Broadcast Alerts</span>
    </button>
    <button type="button" data-on-click="switchDevTab('erp')" id="dev-tab-btn-erp" class="px-4 py-2.5 rounded-t-xl transition flex items-center gap-1.5 text-on-surface-variant hover:bg-surface-container-high">
        <span class="material-symbols-outlined text-base">sync_alt</span>
        <span>NuvisERPX Billing</span>
    </button>
    <button type="button" data-on-click="switchDevTab('monitoring')" id="dev-tab-btn-monitoring" class="px-4 py-2.5 rounded-t-xl transition flex items-center gap-1.5 text-on-surface-variant hover:bg-surface-container-high">
        <span class="material-symbols-outlined text-base">monitor_heart</span>
        <span>Monitoring<?php if (!empty($monIncidents)): ?> <span class="px-1.5 py-0.5 rounded-full bg-rose-500 text-white text-[10px] font-bold"><?= count($monIncidents) ?></span><?php endif; ?></span>
    </button>
    <a href="wishboard.php" class="px-4 py-2.5 rounded-t-xl transition flex items-center gap-1.5 text-on-surface-variant hover:bg-surface-container-high">
        <span class="material-symbols-outlined text-base">lightbulb</span>
        <span>Wish Board (<?= (int)$wishTotal ?>)</span>
    </a>
</div>

<div class="space-y-6">
    <!-- 1. System Updates (Git Updater) -->
    <div id="dev-panel-git" class="space-y-6">
        <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-6 shadow-xs space-y-5">
            <div class="flex flex-col md:flex-row md:items-center justify-between gap-2 border-b border-outline-variant/20 pb-3">
                <h2 class="text-xs font-bold text-primary uppercase tracking-wider flex items-center gap-2">
                    <span class="material-symbols-outlined text-base">update</span>
                    <span>Continuous System Updates (1-Click Git Updater)</span>
                </h2>
                <div class="flex gap-2">
                    <button type="button" data-on-click="switchGitSubTab('console')" id="btn-git-console" class="px-3 py-1 bg-primary text-white text-[11px] font-bold rounded-lg transition">Terminal Status</button>
                    <button type="button" data-on-click="switchGitSubTab('history')" id="btn-git-history" class="px-3 py-1 bg-surface-container-high text-on-surface text-[11px] font-bold rounded-lg transition">Commit History</button>
                </div>
            </div>

            <!-- Terminal Console Tab -->
            <div id="git-tab-console" class="space-y-4 text-xs">
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Git Repository Terminal Status</label>
                    <div id="git-status-console" class="font-mono text-xs bg-slate-900 text-emerald-400 p-4 rounded-xl border border-slate-800 h-40 overflow-y-auto whitespace-pre-wrap leading-relaxed shadow-inner">
                        Querying Git repository status...
                    </div>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-3 gap-3 pt-2">
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Executable Path</label>
                        <input type="text" id="git_path" value="<?= htmlspecialchars($settings['git_path'] ?? 'git') ?>" class="w-full bg-surface-container-low px-3 py-2 rounded-xl border border-outline-variant/40 font-mono text-xs">
                    </div>
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Repository Directory</label>
                        <input type="text" id="git_repo_dir" value="<?= htmlspecialchars($settings['git_repo_dir'] ?? __DIR__) ?>" class="w-full bg-surface-container-low px-3 py-2 rounded-xl border border-outline-variant/40 font-mono text-xs">
                    </div>
                    <div>
                        <label class="block font-bold text-slate-700 mb-1">Update Branch</label>
                        <select id="update_branch" class="w-full bg-surface-container-low px-3 py-2 rounded-xl border border-outline-variant/40 font-bold">
                            <option value="main">main</option>
                            <option value="master">master</option>
                        </select>
                    </div>
                </div>

                <div class="flex flex-wrap items-center justify-between gap-3 pt-3 border-t border-outline-variant/20">
                    <button type="button" data-on-click="saveGitSettings()" class="px-4 py-2 bg-surface-container-high text-on-surface text-xs font-semibold rounded-xl hover:bg-surface-variant transition flex items-center gap-1.5">
                        <span class="material-symbols-outlined text-sm">settings</span>
                        <span>Save Git Settings</span>
                    </button>

                    <div class="flex gap-2">
                        <button type="button" data-on-click="refreshGitStatus()" class="px-4 py-2 bg-slate-200 text-slate-800 text-xs font-semibold rounded-xl hover:bg-slate-300 transition flex items-center gap-1.5">
                            <span class="material-symbols-outlined text-sm">sync</span>
                            <span>Check Status</span>
                        </button>
                        <button type="button" data-on-click="triggerGitPull()" class="px-5 py-2 bg-emerald-600 text-white text-xs font-bold rounded-xl hover:bg-emerald-700 transition shadow-xs flex items-center gap-1.5">
                            <span class="material-symbols-outlined text-sm">download</span>
                            <span>Pull Updates from Git</span>
                        </button>
                    </div>
                </div>

                <!-- Initialize / Link Git Repo Form (if missing) -->
                <div id="git-init-card" class="mt-4 p-4 rounded-xl bg-amber-50 border border-amber-200 space-y-3">
                    <p class="font-bold text-amber-900 text-xs flex items-center gap-1.5">
                        <span class="material-symbols-outlined text-sm text-amber-700">link</span>
                        <span>Link Remote Git Repository</span>
                    </p>
                    <div class="flex gap-2">
                        <input type="text" id="git_remote_url" placeholder="https://github.com/username/repository.git" value="<?= htmlspecialchars($settings['git_remote_url'] ?? '') ?>" class="flex-1 bg-white px-3 py-2 rounded-xl border border-amber-300 text-xs font-mono">
                        <button type="button" data-on-click="initializeGitRepo()" class="px-4 py-2 bg-amber-800 text-white font-bold rounded-xl text-xs hover:bg-amber-900 transition">
                            Link & Sync
                        </button>
                    </div>
                </div>
            </div>

            <!-- Commit History Tab -->
            <div id="git-tab-history" class="hidden space-y-3 text-xs">
                <div id="git-commit-list" class="space-y-2 max-h-60 overflow-y-auto">
                    <p class="text-slate-500 italic">Loading commit logs...</p>
                </div>
            </div>
        </div>
    </div> <!-- End dev-panel-git -->

    <!-- Multi-Tenancy Clinics Panel -->
    <div id="dev-panel-tenants" class="hidden space-y-6">
        <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-6 shadow-xs space-y-6">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pb-4 border-b border-outline-variant/20">
                <div>
                    <h2 class="text-xs font-bold text-primary uppercase tracking-wider flex items-center gap-2">
                        <span class="material-symbols-outlined text-base">apartment</span>
                        <span>Multi-Clinic Tenancy Directory</span>
                    </h2>
                    <p class="text-xs text-outline font-medium mt-0.5">Manage multi-tenant clinic instances, isolation profiles, and switch active clinic context. Active Context: <code class="text-primary font-bold font-mono"><?= htmlspecialchars($currentTenantId) ?></code></p>
                </div>

                <button type="button" data-on-click="openTenantModal()" class="px-4 py-2 bg-primary text-white text-xs font-bold rounded-xl hover:bg-primary/90 transition shadow-sm flex items-center gap-1.5">
                    <span class="material-symbols-outlined text-base">add_location_alt</span>
                    <span>Add New Clinic Tenant</span>
                </button>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                <?php foreach ($tenantsList as $tnt):
                    $isCurrent = ($tnt['id'] === $currentTenantId);
                ?>
                    <div class="p-4 rounded-2xl bg-surface-container-low border border-outline-variant/30 flex flex-col justify-between gap-3 text-xs transition hover:shadow-md <?= $isCurrent ? 'ring-2 ring-primary/60 bg-primary/5' : '' ?>">
                        <div class="space-y-2">
                            <div class="flex items-center justify-between gap-2">
                                <h3 class="font-bold text-on-surface text-sm flex items-center gap-1.5">
                                    <span class="material-symbols-outlined text-base text-primary">domain</span>
                                    <span><?= htmlspecialchars($tnt['name']) ?></span>
                                </h3>
                                <?php if ($isCurrent): ?>
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-primary text-white flex items-center gap-1">
                                        <span class="w-1.5 h-1.5 rounded-full bg-white animate-pulse"></span>
                                        <span>Active Context</span>
                                    </span>
                                <?php endif; ?>
                            </div>

                            <div class="p-2.5 rounded-xl bg-surface-container-lowest border border-outline-variant/20 grid grid-cols-2 gap-2 text-[10px] font-mono text-slate-600">
                                <div><span class="text-slate-400">Code:</span> <?= htmlspecialchars($tnt['code']) ?></div>
                                <div><span class="text-slate-400">Plan:</span> <span class="uppercase font-bold text-primary"><?= htmlspecialchars($tnt['plan']) ?></span></div>
                                <div><span class="text-slate-400">Status:</span> <?= htmlspecialchars($tnt['status']) ?></div>
                                <div><span class="text-slate-400">Drive Cap:</span> <span class="font-bold text-slate-800"><?= ((int)($tnt['storage_limit_mb'] ?? 500) >= 1024) ? round(($tnt['storage_limit_mb'] ?? 500) / 1024, 1) . ' GB' : ($tnt['storage_limit_mb'] ?? 500) . ' MB' ?></span></div>
                                <div class="col-span-2 font-bold text-emerald-800"><span class="text-slate-400 font-normal">Pricing:</span> <?= htmlspecialchars($tnt['currency'] ?? 'FJD') ?> $<?= number_format((float)($tnt['plan_price'] ?? 0), 2) ?> / <?= htmlspecialchars(ucfirst($tnt['billing_cycle'] ?? 'monthly')) ?></div>
                                <?php if (!empty($tnt['nuvis_erp_client_id'])): ?>
                                    <div class="col-span-2 text-primary font-bold"><span class="text-slate-400 font-normal">Nuvis ERP ID:</span> <?= htmlspecialchars($tnt['nuvis_erp_client_id']) ?></div>
                                <?php endif; ?>
                                <?php if ((float)($tnt['plan_price'] ?? 0) > 0 && $erpService->isConfigured()): ?>
                                    <form action="actions/erp_actions.php" method="POST" class="col-span-2">
                                        <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>">
                                        <input type="hidden" name="action" value="invoice_now">
                                        <input type="hidden" name="tenant_id" value="<?= htmlspecialchars($tnt['id']) ?>">
                                        <button type="submit" class="px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 font-bold text-[10px] text-slate-700">Create invoice in NuvisERPX</button>
                                    </form>
                                <?php endif; ?>
                                <div class="col-span-2"><span class="text-slate-400">Tenant ID:</span> <?= htmlspecialchars($tnt['id']) ?></div>
                            </div>

                            <p class="text-[11px] text-slate-600 flex items-center gap-1">
                                <span class="material-symbols-outlined text-xs text-slate-400">location_on</span>
                                <span><?= htmlspecialchars($tnt['address'] ?: 'No address specified') ?></span>
                            </p>

                            <?php if (!empty($tnt['email'])): ?>
                                <div class="flex items-center justify-between gap-2 text-[11px] text-slate-600">
                                    <span class="flex items-center gap-1 min-w-0">
                                        <span class="material-symbols-outlined text-xs <?= !empty($tnt['email_verified_at']) ? 'text-emerald-600' : 'text-amber-600' ?>"><?= !empty($tnt['email_verified_at']) ? 'verified' : 'mark_email_unread' ?></span>
                                        <span class="truncate"><?= htmlspecialchars($tnt['email']) ?> · <?= !empty($tnt['email_verified_at']) ? 'confirmed' : 'not confirmed yet' ?></span>
                                    </span>
                                    <?php if (empty($tnt['email_verified_at'])): ?>
                                        <form action="actions/tenant_actions.php" method="POST" class="shrink-0">
                                            <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>">
                                            <input type="hidden" name="action" value="resend_verification">
                                            <input type="hidden" name="tenant_id" value="<?= htmlspecialchars($tnt['id']) ?>">
                                            <button type="submit" class="px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 font-bold text-[10px] text-slate-700">Send link</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        </div>

                        <div class="pt-3 border-t border-outline-variant/20 flex items-center justify-between gap-2">
                            <form action="actions/tenant_actions.php" method="POST" class="flex-1">
                                <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>">
                                <input type="hidden" name="action" value="switch_tenant">
                                <input type="hidden" name="tenant_id" value="<?= htmlspecialchars($tnt['id']) ?>">
                                <button type="submit" <?= $isCurrent ? 'disabled' : '' ?> class="w-full py-2 rounded-xl text-xs font-bold transition flex items-center justify-center gap-1.5 <?= $isCurrent ? 'bg-slate-200 text-slate-500 cursor-not-allowed' : 'bg-primary text-white hover:bg-primary/90' ?>">
                                    <span class="material-symbols-outlined text-base">swap_horiz</span>
                                    <span><?= $isCurrent ? 'Current Active Clinic' : 'Switch' ?></span>
                                </button>
                            </form>
                            <button type="button" data-on-click='openTenantModal(<?= htmlspecialchars(json_encode($tnt), ENT_QUOTES, "UTF-8") ?>)' class="px-3 py-2 bg-slate-100 hover:bg-slate-200 text-slate-800 text-xs font-bold rounded-xl transition flex items-center gap-1">
                                <span class="material-symbols-outlined text-sm">edit</span>
                                <span>Edit</span>
                            </button>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div> <!-- End dev-panel-tenants -->

    <!-- Subscriptions & Payments Panel -->
    <div id="dev-panel-subscriptions" class="hidden space-y-6">
        <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-6 shadow-xs space-y-4">
            <h2 class="text-xs font-bold text-primary uppercase tracking-wider flex items-center gap-2"><span class="material-symbols-outlined text-base">task_alt</span><span>Payments to confirm</span></h2>
            <p class="text-xs text-slate-600">A clinic reports a bank or M-PAiSA payment here. Check it against your account first, then confirm. Confirming marks the invoice paid, records it in NuvisERPX, reopens the clinic if it was limited, and emails the clinic a receipt.</p>
            <?php if (!$pendingClaims): ?>
                <p class="text-xs text-slate-400">Nothing is waiting.</p>
            <?php endif; ?>
            <?php foreach ($pendingClaims as $pc): ?>
                <div class="rounded-xl border border-outline-variant/30 p-4 space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                        <div><strong><?= htmlspecialchars((string)$pc['tenant_name']) ?></strong> reports <strong><?= htmlspecialchars((string)$pc['currency']) ?> $<?= number_format((float)$pc['amount'], 2) ?></strong> for invoice <span class="font-mono font-bold"><?= htmlspecialchars((string)$pc['invoice_number']) ?></span> (<?= htmlspecialchars((string)$pc['currency']) ?> $<?= number_format((float)$pc['invoice_amount'], 2) ?>)</div>
                        <span class="text-[11px] text-slate-500"><?= htmlspecialchars(date('d M Y H:i', strtotime($pc['submitted_at']))) ?></span>
                    </div>
                    <div class="text-xs text-slate-600"><?= htmlspecialchars(\ClinicFlow\Services\PaymentService::METHODS[$pc['method']] ?? $pc['method']) ?> on <?= htmlspecialchars(date('d M Y', strtotime((string)$pc['paid_date']))) ?> &middot; Reference <span class="font-mono font-bold"><?= htmlspecialchars($pc['reference']) ?></span><?= $pc['note'] ? ' &middot; ' . htmlspecialchars($pc['note']) : '' ?> &middot; by <?= htmlspecialchars((string)$pc['submitted_by']) ?></div>
                    <div class="flex flex-wrap items-end gap-3">
                        <form action="actions/payment_review.php" method="POST">
                            <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>"><input type="hidden" name="action" value="confirm_payment"><input type="hidden" name="claim_id" value="<?= htmlspecialchars($pc['id']) ?>">
                            <button type="submit" class="px-4 py-2 rounded-xl bg-emerald-600 text-white font-bold text-xs">Confirm payment received</button>
                        </form>
                        <form action="actions/payment_review.php" method="POST" class="flex items-end gap-2">
                            <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>"><input type="hidden" name="action" value="reject_payment"><input type="hidden" name="claim_id" value="<?= htmlspecialchars($pc['id']) ?>">
                            <input type="text" name="reason" class="form-input" maxlength="255" placeholder="Reason (the clinic is told)">
                            <button type="submit" class="px-4 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-800 font-bold text-xs">Reject</button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <form action="actions/payment_review.php" method="POST" class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-6 shadow-xs space-y-4">
            <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>"><input type="hidden" name="action" value="save_payment_details">
            <h2 class="text-xs font-bold text-primary uppercase tracking-wider flex items-center gap-2"><span class="material-symbols-outlined text-base">account_balance</span><span>Where clinics pay</span></h2>
            <p class="text-xs text-slate-600">Shown to every clinic on its Subscription page. Leave a method blank to hide it.</p>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div><label class="form-label">Bank</label><input type="text" name="bank_name" value="<?= htmlspecialchars($payDetails['bank_name']) ?>" class="form-input" maxlength="120"></div>
                <div><label class="form-label">Branch</label><input type="text" name="bank_branch" value="<?= htmlspecialchars($payDetails['bank_branch']) ?>" class="form-input" maxlength="120"></div>
                <div><label class="form-label">Account name</label><input type="text" name="bank_account_name" value="<?= htmlspecialchars($payDetails['bank_account_name']) ?>" class="form-input" maxlength="120"></div>
                <div><label class="form-label">Account number</label><input type="text" name="bank_account_no" value="<?= htmlspecialchars($payDetails['bank_account_no']) ?>" class="form-input font-mono" maxlength="120"></div>
                <div><label class="form-label">M-PAiSA number or merchant code</label><input type="text" name="mpaisa_number" value="<?= htmlspecialchars($payDetails['mpaisa_number']) ?>" class="form-input font-mono" maxlength="120"></div>
                <div><label class="form-label">M-PAiSA account name</label><input type="text" name="mpaisa_name" value="<?= htmlspecialchars($payDetails['mpaisa_name']) ?>" class="form-input" maxlength="120"></div>
                <div class="sm:col-span-2"><label class="form-label">Extra instructions <span class="font-normal text-slate-400">(optional)</span></label><input type="text" name="instructions" value="<?= htmlspecialchars($payDetails['instructions']) ?>" class="form-input" maxlength="500" placeholder="e.g. Email the slip to accounts@..."></div>
            </div>
            <button type="submit" class="px-4 py-2 rounded-xl bg-primary text-white font-bold text-xs">Save payment details</button>
        </form>

        <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-6 shadow-xs space-y-6">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pb-4 border-b border-outline-variant/20">
                <div>
                    <h2 class="text-xs font-bold text-primary uppercase tracking-wider flex items-center gap-2">
                        <span class="material-symbols-outlined text-base">credit_card</span><span>Subscription Payments by Tenant</span>
                    </h2>
                    <p class="text-xs text-outline font-medium mt-0.5">Record and review SaaS subscription payments for each clinic account.</p>
                </div>
                <form method="GET" action="developer.php" class="flex items-end gap-2">
                    <div>
                        <label class="form-label">Tenant</label>
                        <select name="subtenant" class="form-select" data-on-change="this.form.submit()">
                            <?php foreach ($tenantsList as $tnt): ?>
                                <option value="<?= htmlspecialchars($tnt['id']) ?>" <?= $tnt['id'] === $subTenantId ? 'selected' : '' ?>><?= htmlspecialchars($tnt['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <input type="hidden" name="focus" value="subscriptions">
                </form>
            </div>

            <?php
                $dsCur = $devSubTenant['currency'] ?? ($devSubSummary['currency'] ?? 'FJD');
                $dsCards = [
                    ['Plan', strtoupper($devSubTenant['plan'] ?? 'standard'), 'workspace_premium'],
                    ['Price', $dsCur . ' $' . number_format((float)($devSubTenant['plan_price'] ?? 0), 2) . '/' . ($devSubTenant['billing_cycle'] ?? 'monthly'), 'payments'],
                    ['Next renewal', !empty($devSubTenant['next_renewal_date']) ? date('d M Y', strtotime($devSubTenant['next_renewal_date'])) : '—', 'event_repeat'],
                    ['Total collected', $devSubSummary['currency'] . ' $' . number_format($devSubSummary['total_paid'], 2), 'account_balance_wallet'],
                ];
            ?>
            <div class="grid grid-cols-2 lg:grid-cols-4 gap-3">
                <?php foreach ($dsCards as [$l, $v, $ic]): ?>
                    <div class="p-3 rounded-xl bg-surface-container-low border border-outline-variant/30">
                        <div class="flex items-center gap-1.5 text-[10px] font-bold text-slate-500 uppercase tracking-wider"><span class="material-symbols-outlined text-[15px] text-primary"><?= $ic ?></span><?= $l ?></div>
                        <div class="text-base font-bold text-on-surface mt-1"><?= htmlspecialchars($v) ?></div>
                    </div>
                <?php endforeach; ?>
            </div>

            <!-- Record a payment -->
            <form action="actions/subscription_actions.php" method="POST" class="rounded-xl border border-outline-variant/30 bg-surface-container-low p-4 grid grid-cols-1 sm:grid-cols-3 lg:grid-cols-4 gap-3 items-end">
                <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>">
                <input type="hidden" name="action" value="record_payment">
                <input type="hidden" name="tenant_id" value="<?= htmlspecialchars($subTenantId) ?>">
                <div><label class="form-label">Amount</label><input type="number" step="0.01" name="amount" required class="form-input" value="<?= htmlspecialchars(number_format((float)($devSubTenant['plan_price'] ?? 0), 2, '.', '')) ?>"></div>
                <div><label class="form-label">Currency</label><input type="text" name="currency" value="<?= htmlspecialchars($dsCur) ?>" class="form-input"></div>
                <div><label class="form-label">Status</label><select name="status" class="form-select"><?php foreach (\ClinicFlow\Services\SubscriptionService::STATUSES as $s): ?><option value="<?= $s ?>"><?= ucfirst($s) ?></option><?php endforeach; ?></select></div>
                <div><label class="form-label">Method</label><input type="text" name="method" placeholder="Bank / card / M-PAiSA" class="form-input"></div>
                <div><label class="form-label">Period start</label><input type="date" name="period_start" class="form-input"></div>
                <div><label class="form-label">Period end</label><input type="date" name="period_end" class="form-input"></div>
                <div><label class="form-label">Reference / invoice</label><input type="text" name="reference" class="form-input"></div>
                <div class="flex justify-end"><button type="submit" class="btn-primary w-full justify-center"><span class="material-symbols-outlined text-[18px]">add</span>Record payment</button></div>
                <div class="sm:col-span-3 lg:col-span-4"><label class="form-label">Notes</label><input type="text" name="notes" class="form-input"></div>
            </form>

            <!-- Ledger -->
            <div class="overflow-x-auto rounded-xl border border-outline-variant/30">
                <table class="w-full text-xs">
                    <thead class="bg-surface-container-low text-slate-500 uppercase tracking-wider text-[10px]">
                        <tr><th class="text-left px-3 py-2.5">Date</th><th class="text-left px-3 py-2.5">Period</th><th class="text-right px-3 py-2.5">Amount</th><th class="text-left px-3 py-2.5">Status</th><th class="text-left px-3 py-2.5">Method</th><th class="text-left px-3 py-2.5">Reference</th><th class="text-left px-3 py-2.5">By</th></tr>
                    </thead>
                    <tbody class="divide-y divide-outline-variant/20">
                        <?php if (empty($devSubPayments)): ?><tr><td colspan="7" class="px-3 py-8 text-center text-slate-400">No payments recorded for this tenant.</td></tr><?php endif; ?>
                        <?php $chip = ['paid'=>'bg-emerald-100 text-emerald-800','pending'=>'bg-amber-100 text-amber-800','failed'=>'bg-rose-100 text-rose-800','refunded'=>'bg-slate-200 text-slate-700'];
                        foreach ($devSubPayments as $p): ?>
                            <tr class="hover:bg-surface-container-low/50">
                                <td class="px-3 py-2.5 whitespace-nowrap font-medium"><?= htmlspecialchars(date('d M Y', strtotime($p['paid_at'] ?: $p['created_at']))) ?></td>
                                <td class="px-3 py-2.5 whitespace-nowrap text-slate-500"><?= $p['period_start'] ? htmlspecialchars(date('d M', strtotime($p['period_start'])).' – '.($p['period_end']?date('d M Y', strtotime($p['period_end'])):'')) : '—' ?></td>
                                <td class="px-3 py-2.5 whitespace-nowrap text-right font-bold"><?= htmlspecialchars($p['currency']) ?> $<?= number_format((float)$p['amount'],2) ?></td>
                                <td class="px-3 py-2.5 whitespace-nowrap"><span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= $chip[$p['status']] ?? 'bg-slate-100 text-slate-600' ?>"><?= ucfirst($p['status']) ?></span></td>
                                <td class="px-3 py-2.5 whitespace-nowrap text-slate-600"><?= htmlspecialchars($p['method'] ?: '—') ?></td>
                                <td class="px-3 py-2.5 whitespace-nowrap font-mono text-[11px] text-slate-500"><?= htmlspecialchars($p['reference'] ?: $p['invoice_no'] ?: '—') ?></td>
                                <td class="px-3 py-2.5 whitespace-nowrap text-slate-500"><?= htmlspecialchars($p['recorded_by_name'] ?: '—') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div> <!-- End dev-panel-subscriptions -->

    <!-- Broadcast Alerts Panel -->
    <div id="dev-panel-plans" class="hidden space-y-6">
        <div class="bg-white rounded-2xl border border-outline-variant/30 p-5 space-y-2">
            <h3 class="font-bold text-base text-on-surface flex items-center gap-2"><span class="material-symbols-outlined text-primary">workspace_premium</span> Plans &amp; pricing</h3>
            <p class="text-xs text-slate-600">Set what each plan costs and includes. Changes to the areas a plan includes apply to its clinics straight away. A price change only affects clinics when you apply the plan to them or when they sign up; invoices already raised stay as they are. Plans stay hidden from the public sign-up until you tick <strong>Offer on sign-up</strong>.</p>
        </div>
        <?php
        $planModuleLabels = [];
        foreach (\ClinicFlow\Services\PlanService::OPTIONAL_MODULES as $pm) { $planModuleLabels[$pm] = \ClinicFlow\Services\AccessControl::MODULES[$pm]['label'] ?? $pm; }
        $planForms = $allPlans;
        $planForms[] = ['code' => '', 'name' => '', 'description' => '', 'price_monthly' => 0, 'price_yearly' => 0, 'currency' => 'FJD', 'max_users' => 0, 'storage_limit_mb' => 500, 'modules' => null, 'highlights' => '', 'sort_order' => count($allPlans) + 1, 'active' => 1, 'is_public' => 0];
        foreach ($planForms as $pl): $isNewPlan = $pl['code'] === ''; ?>
        <form action="actions/plan_actions.php" method="POST" class="bg-white rounded-2xl border border-outline-variant/30 p-5 space-y-4">
            <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>">
            <input type="hidden" name="action" value="save_plan">
            <div class="flex items-center justify-between gap-2">
                <h4 class="font-bold text-sm text-on-surface"><?= $isNewPlan ? 'Add a plan' : htmlspecialchars($pl['name']) . ' <span class="font-mono text-[11px] text-slate-400">' . htmlspecialchars($pl['code']) . '</span>' ?></h4>
                <?php if (!$isNewPlan): ?><span class="text-[11px] text-slate-500"><?= (int)$pl['is_public'] === 1 && (int)$pl['active'] === 1 ? 'Offered on sign-up' : 'Not offered on sign-up' ?></span><?php endif; ?>
            </div>
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                <div><label class="form-label">Code</label><input type="text" name="code" value="<?= htmlspecialchars($pl['code']) ?>" <?= $isNewPlan ? '' : 'readonly' ?> placeholder="e.g. premium" class="form-input font-mono" required></div>
                <div class="col-span-2"><label class="form-label">Name</label><input type="text" name="name" value="<?= htmlspecialchars($pl['name']) ?>" class="form-input" required></div>
                <div><label class="form-label">Order</label><input type="number" name="sort_order" value="<?= (int)$pl['sort_order'] ?>" class="form-input"></div>
                <div class="col-span-2 sm:col-span-4"><label class="form-label">One-line description</label><input type="text" name="description" value="<?= htmlspecialchars((string)$pl['description']) ?>" class="form-input" maxlength="255"></div>
                <div><label class="form-label">Monthly price</label><input type="number" step="0.01" min="0" name="price_monthly" value="<?= htmlspecialchars((string)$pl['price_monthly']) ?>" class="form-input"></div>
                <div><label class="form-label">Yearly price</label><input type="number" step="0.01" min="0" name="price_yearly" value="<?= htmlspecialchars((string)$pl['price_yearly']) ?>" class="form-input"><p class="text-[10px] text-slate-400 mt-0.5">0 = 12 x monthly</p></div>
                <div><label class="form-label">Currency</label><input type="text" name="currency" value="<?= htmlspecialchars($pl['currency']) ?>" maxlength="5" class="form-input font-mono"></div>
                <div><label class="form-label">Staff accounts</label><input type="number" min="0" name="max_users" value="<?= (int)$pl['max_users'] ?>" class="form-input"><p class="text-[10px] text-slate-400 mt-0.5">0 = no limit</p></div>
                <div><label class="form-label">Storage (MB)</label><input type="number" min="50" name="storage_limit_mb" value="<?= (int)$pl['storage_limit_mb'] ?>" class="form-input"></div>
            </div>
            <div>
                <p class="form-label">Areas included <span class="font-normal text-slate-400">(patients, appointments, settings and staff are always included)</span></p>
                <div class="nx-checks">
                    <?php foreach ($planModuleLabels as $pmKey => $pmLabel): $on = $pl['modules'] === null || in_array($pmKey, $pl['modules'], true); ?>
                        <label class="flex items-center gap-1.5 text-xs font-bold text-slate-700"><input type="checkbox" name="modules[]" value="<?= htmlspecialchars($pmKey) ?>" <?= $on ? 'checked' : '' ?>> <?= htmlspecialchars($pmLabel) ?></label>
                    <?php endforeach; ?>
                </div>
            </div>
            <div><label class="form-label">What the clinic sees on the sign-up page <span class="font-normal text-slate-400">(one point per line)</span></label><textarea name="highlights" rows="4" class="form-input"><?= htmlspecialchars((string)$pl['highlights']) ?></textarea></div>
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="nx-checks">
                    <label class="flex items-center gap-1.5 text-xs font-bold text-slate-700"><input type="checkbox" name="active" value="1" <?= (int)$pl['active'] === 1 ? 'checked' : '' ?>> Active</label>
                    <label class="flex items-center gap-1.5 text-xs font-bold text-slate-700"><input type="checkbox" name="is_public" value="1" <?= (int)$pl['is_public'] === 1 ? 'checked' : '' ?>> Offer on sign-up</label>
                </div>
                <button type="submit" class="px-4 py-2 rounded-xl bg-primary text-white font-bold text-xs"><?= $isNewPlan ? 'Add plan' : 'Save plan' ?></button>
            </div>
        </form>
        <?php endforeach; ?>

        <form action="actions/plan_actions.php" method="POST" class="bg-white rounded-2xl border border-outline-variant/30 p-5 space-y-3">
            <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>">
            <input type="hidden" name="action" value="apply_plan">
            <h4 class="font-bold text-sm text-on-surface">Put a clinic on a plan</h4>
            <p class="text-xs text-slate-600">Sets the clinic's plan, its price for the billing cycle you pick, and its storage.</p>
            <div class="grid grid-cols-1 sm:grid-cols-4 gap-3 items-end">
                <div><label class="form-label">Clinic</label><select name="tenant_id" class="form-select"><?php foreach ($tenantsList as $tnt): ?><option value="<?= htmlspecialchars($tnt['id']) ?>"><?= htmlspecialchars($tnt['name']) ?> (<?= htmlspecialchars($tnt['plan']) ?>)</option><?php endforeach; ?></select></div>
                <div><label class="form-label">Plan</label><select name="plan_code" class="form-select"><?php foreach ($allPlans as $pl): ?><option value="<?= htmlspecialchars($pl['code']) ?>"><?= htmlspecialchars($pl['name']) ?></option><?php endforeach; ?></select></div>
                <div><label class="form-label">Billing</label><select name="billing_cycle" class="form-select"><option value="monthly">Monthly</option><option value="yearly">Yearly</option></select></div>
                <button type="submit" class="px-4 py-2 rounded-xl bg-primary text-white font-bold text-xs">Apply plan</button>
            </div>
        </form>
    </div>

    <div id="dev-panel-alerts" class="hidden space-y-6">
        <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-6 shadow-xs space-y-6">
            <div class="pb-4 border-b border-outline-variant/20">
                <h2 class="text-xs font-bold text-primary uppercase tracking-wider flex items-center gap-2">
                    <span class="material-symbols-outlined text-base">campaign</span><span>Broadcast Alerts &amp; Messages</span>
                </h2>
                <p class="text-xs text-outline font-medium mt-0.5">Send a message across the board. Clinics see active alerts as a banner until they dismiss them.</p>
            </div>

            <form action="actions/developer_alert_actions.php" method="POST" class="rounded-xl border border-outline-variant/30 bg-surface-container-low p-4 space-y-3">
                <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>">
                <input type="hidden" name="action" value="create_alert">
                <div class="grid grid-cols-1 sm:grid-cols-4 gap-3">
                    <div class="sm:col-span-2"><label class="form-label">Title</label><input type="text" name="title" required class="form-input" placeholder="e.g. Scheduled maintenance Sunday 2am"></div>
                    <div><label class="form-label">Severity</label><select name="severity" class="form-select"><?php foreach (\ClinicFlow\Services\DeveloperAlertService::SEVERITIES as $sv): ?><option value="<?= $sv ?>"><?= ucfirst($sv) ?></option><?php endforeach; ?></select></div>
                    <div><label class="form-label">Audience</label>
                        <select name="audience" class="form-select" data-on-change="nxAlertAudience(this.value)">
                            <option value="all">All clinics</option>
                            <option value="tenant">A specific clinic</option>
                            <option value="role">A specific role</option>
                        </select>
                    </div>
                </div>
                <div class="grid grid-cols-1 sm:grid-cols-4 gap-3">
                    <div class="sm:col-span-4"><label class="form-label">Message</label><textarea name="body" rows="2" class="form-textarea" placeholder="What do the clinics need to know?"></textarea></div>
                    <div id="alert-target-tenant" class="hidden"><label class="form-label">Clinic</label><select name="target_tenant_id" class="form-select"><?php foreach ($tenantsList as $tnt): ?><option value="<?= htmlspecialchars($tnt['id']) ?>"><?= htmlspecialchars($tnt['name']) ?></option><?php endforeach; ?></select></div>
                    <div id="alert-target-role" class="hidden"><label class="form-label">Role</label><select name="target_role" class="form-select"><option>Administrator</option><option>Doctor</option><option>Nurse</option><option>Receptionist</option></select></div>
                    <div><label class="form-label">Link (optional)</label><input type="url" name="link_url" class="form-input" placeholder="https://"></div>
                    <div><label class="form-label">Expires (optional)</label><input type="datetime-local" name="expires_at" class="form-input"></div>
                    <div class="flex items-end justify-end"><button type="submit" class="btn-primary w-full justify-center"><span class="material-symbols-outlined text-[18px]">send</span>Publish</button></div>
                </div>
            </form>

            <div class="space-y-2">
                <h3 class="text-sm font-bold text-on-surface flex items-center gap-1.5"><span class="material-symbols-outlined text-[18px] text-slate-400">history</span>Sent alerts</h3>
                <?php if (empty($allDevAlerts)): ?><p class="text-xs text-slate-400 py-6 text-center">No alerts sent yet.</p><?php endif; ?>
                <?php $sevChip = ['info'=>'bg-blue-100 text-blue-700','success'=>'bg-emerald-100 text-emerald-700','warning'=>'bg-amber-100 text-amber-800','critical'=>'bg-rose-100 text-rose-700'];
                foreach ($allDevAlerts as $a): ?>
                    <div class="flex items-start justify-between gap-3 p-3 rounded-xl border border-outline-variant/30 bg-surface-container-low <?= $a['is_active'] ? '' : 'opacity-60' ?>">
                        <div class="min-w-0">
                            <div class="flex items-center gap-2 flex-wrap">
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= $sevChip[$a['severity']] ?? 'bg-slate-100 text-slate-600' ?>"><?= ucfirst($a['severity']) ?></span>
                                <span class="font-bold text-sm text-on-surface"><?= htmlspecialchars($a['title']) ?></span>
                                <span class="text-[11px] text-slate-400">· <?= $a['audience']==='all' ? 'All clinics' : ($a['audience']==='tenant' ? htmlspecialchars($a['target_tenant_name'] ?? 'Clinic') : 'Role: '.htmlspecialchars($a['target_role'] ?? '')) ?></span>
                            </div>
                            <?php if (!empty($a['body'])): ?><p class="text-[13px] text-slate-600 mt-0.5"><?= htmlspecialchars($a['body']) ?></p><?php endif; ?>
                            <div class="text-[11px] text-slate-400 mt-1"><?= htmlspecialchars(date('d M Y H:i', strtotime($a['created_at']))) ?> · dismissed by <?= (int)$a['read_count'] ?> user(s)</div>
                        </div>
                        <form action="actions/developer_alert_actions.php" method="POST" class="shrink-0">
                            <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>">
                            <input type="hidden" name="action" value="toggle_alert">
                            <input type="hidden" name="alert_id" value="<?= htmlspecialchars($a['id']) ?>">
                            <input type="hidden" name="active" value="<?= $a['is_active'] ? '0' : '1' ?>">
                            <button type="submit" class="px-3 py-1.5 rounded-lg text-xs font-bold <?= $a['is_active'] ? 'bg-slate-100 hover:bg-slate-200 text-slate-700' : 'bg-emerald-50 hover:bg-emerald-100 text-emerald-700' ?>"><?= $a['is_active'] ? 'Retire' : 'Re-activate' ?></button>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div> <!-- End dev-panel-alerts -->

    <!-- NuvisERPX Billing Panel -->
    <div id="dev-panel-erp" class="hidden space-y-6">
        <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-6 shadow-xs space-y-6">
            <div class="flex items-center justify-between pb-4 border-b border-outline-variant/20">
                <div>
                    <h2 class="text-xs font-bold text-primary uppercase tracking-wider flex items-center gap-2">
                        <span class="material-symbols-outlined text-base">sync_alt</span><span>NuvisERPX Billing Integration</span>
                    </h2>
                    <p class="text-xs text-outline font-medium mt-0.5">Invoices come from NuvisERPX. When a payment is reconciled there, the status here updates automatically via webhook.</p>
                </div>
                <span class="px-3 py-1 rounded-xl text-xs font-bold flex items-center gap-1.5 <?= $erpConfig['enabled'] && $erpService->isConfigured() ? 'bg-emerald-100 text-emerald-800 border border-emerald-300' : 'bg-slate-100 text-slate-600 border border-slate-300' ?>">
                    <span class="w-1.5 h-1.5 rounded-full <?= $erpConfig['enabled'] && $erpService->isConfigured() ? 'bg-emerald-500' : 'bg-slate-400' ?>"></span>
                    <?= $erpConfig['enabled'] && $erpService->isConfigured() ? 'Connected' : 'Not configured' ?>
                </span>
            </div>

            <!-- Connection settings -->
            <form action="actions/erp_actions.php" method="POST" class="rounded-xl border border-outline-variant/30 bg-surface-container-low p-4 space-y-3">
                <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>">
                <input type="hidden" name="action" value="save_config">
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div><label class="form-label">NuvisERPX base URL</label><input type="url" name="base_url" value="<?= htmlspecialchars($erpConfig['base_url']) ?>" placeholder="https://erp.nuvistechnologies.com.fj" class="form-input"></div>
                    <div><label class="form-label">API key</label><input type="text" name="api_key" value="<?= htmlspecialchars($erpConfig['api_key']) ?>" placeholder="Bearer token from NuvisERPX" class="form-input" autocomplete="off"></div>
                    <div class="sm:col-span-2"><label class="form-label">Webhook signing secret</label><input type="text" name="webhook_secret" value="<?= htmlspecialchars($erpConfig['webhook_secret']) ?>" placeholder="Leave blank to auto-generate" class="form-input" autocomplete="off"><p class="text-[11px] text-slate-400 mt-1">NuvisERPX signs each webhook with HMAC-SHA256 of the body using this secret (header <code class="font-mono">X-ERPX-Signature</code>).</p></div>
                </div>
                <div class="flex items-center gap-4 pt-1">
                    <label class="flex items-center gap-2 text-sm text-slate-700"><input type="checkbox" name="enabled" <?= $erpConfig['enabled'] ? 'checked' : '' ?> class="rounded"> Integration enabled</label>
                    <button type="submit" class="btn-primary ml-auto"><span class="material-symbols-outlined text-[18px]">save</span>Save connection</button>
                </div>
            </form>

            <div class="rounded-xl border border-blue-100 bg-blue-50 px-4 py-3 text-xs text-blue-900 flex items-start gap-2">
                <span class="material-symbols-outlined text-[18px] text-blue-600">webhook</span>
                <div>
                    <div class="font-bold">Webhook endpoint for NuvisERPX</div>
                    <code class="font-mono text-[12px] break-all"><?= htmlspecialchars($erpWebhookUrl) ?></code>
                    <div class="mt-1 opacity-80">Point NuvisERPX invoice &amp; reconciliation events here. Last sync: <span class="font-semibold"><?= $erpConfig['last_sync'] ? htmlspecialchars($erpConfig['last_sync']) : 'never' ?></span></div>
                </div>
            </div>

            <!-- Tenant selector + sync -->
            <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-3">
                <form method="GET" action="developer.php" class="flex items-end gap-2">
                    <div>
                        <label class="form-label">Tenant</label>
                        <select name="erptenant" class="form-select" data-on-change="this.form.submit()">
                            <?php foreach ($tenantsList as $tnt): ?>
                                <option value="<?= htmlspecialchars($tnt['id']) ?>" <?= $tnt['id'] === $erpInvoiceTenant ? 'selected' : '' ?>><?= htmlspecialchars($tnt['name']) ?><?= empty($tnt['nuvis_erp_client_id']) ? ' (no ERP client id)' : '' ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </form>
                <form action="actions/erp_actions.php" method="POST">
                    <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>">
                    <input type="hidden" name="action" value="sync_now">
                    <input type="hidden" name="tenant_id" value="<?= htmlspecialchars($erpInvoiceTenant) ?>">
                    <button type="submit" class="btn-secondary"><span class="material-symbols-outlined text-[18px]">sync</span>Sync this tenant now</button>
                </form>
            </div>

            <!-- Invoices -->
            <div class="overflow-x-auto rounded-xl border border-outline-variant/30">
                <table class="w-full text-xs">
                    <thead class="bg-surface-container-low text-slate-500 uppercase tracking-wider text-[10px]">
                        <tr><th class="text-left px-3 py-2.5">Invoice</th><th class="text-left px-3 py-2.5">ERP ID</th><th class="text-right px-3 py-2.5">Amount</th><th class="text-left px-3 py-2.5">Status</th><th class="text-left px-3 py-2.5">Reconciled</th><th class="text-right px-3 py-2.5">Action</th></tr>
                    </thead>
                    <tbody class="divide-y divide-outline-variant/20">
                        <?php if (empty($erpInvoices)): ?><tr><td colspan="6" class="px-3 py-8 text-center text-slate-400">No invoices for this tenant. Record one below or sync from NuvisERPX.</td></tr><?php endif; ?>
                        <?php $eChip = ['paid'=>'bg-emerald-100 text-emerald-800','issued'=>'bg-blue-100 text-blue-800','sent'=>'bg-indigo-100 text-indigo-800','partially_paid'=>'bg-amber-100 text-amber-800','overdue'=>'bg-rose-100 text-rose-800','void'=>'bg-slate-200 text-slate-600','draft'=>'bg-slate-100 text-slate-600'];
                        foreach ($erpInvoices as $inv): ?>
                            <tr class="hover:bg-surface-container-low/50">
                                <td class="px-3 py-2.5 whitespace-nowrap font-mono font-bold"><?= htmlspecialchars($inv['invoice_number'] ?: ('#'.substr($inv['id'],0,8))) ?></td>
                                <td class="px-3 py-2.5 whitespace-nowrap font-mono text-[11px] text-slate-500"><?= htmlspecialchars($inv['erp_invoice_id'] ?: '—') ?></td>
                                <td class="px-3 py-2.5 whitespace-nowrap text-right font-bold"><?= htmlspecialchars($inv['currency']) ?> $<?= number_format((float)$inv['amount'],2) ?></td>
                                <td class="px-3 py-2.5 whitespace-nowrap"><span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= $eChip[$inv['status']] ?? 'bg-slate-100 text-slate-600' ?>"><?= htmlspecialchars(ucfirst(str_replace('_',' ',$inv['status']))) ?></span></td>
                                <td class="px-3 py-2.5 whitespace-nowrap text-slate-500"><?= $inv['reconciled_at'] ? htmlspecialchars(date('d M Y', strtotime($inv['reconciled_at']))) : '—' ?></td>
                                <td class="px-3 py-2.5 whitespace-nowrap text-right">
                                    <?php if (!in_array($inv['status'], ['paid','void'], true)): ?>
                                        <form action="actions/erp_actions.php" method="POST" class="inline" data-on-submit="return confirm('Mark this invoice paid/reconciled? This records a payment and reactivates the subscription.');">
                                            <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>">
                                            <input type="hidden" name="action" value="set_invoice_status">
                                            <input type="hidden" name="invoice_id" value="<?= htmlspecialchars($inv['id']) ?>">
                                            <input type="hidden" name="status" value="paid">
                                            <button type="submit" class="px-2.5 py-1 bg-emerald-600 text-white rounded-lg text-[10px] font-bold">Mark reconciled</button>
                                        </form>
                                    <?php else: ?><span class="text-slate-300">—</span><?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <!-- Manual invoice entry (onboarding / testing) -->
            <details class="rounded-xl border border-outline-variant/30 bg-surface-container-low p-4">
                <summary class="text-sm font-bold text-on-surface cursor-pointer">Record an invoice manually</summary>
                <form action="actions/erp_actions.php" method="POST" class="mt-3 grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>">
                    <input type="hidden" name="action" value="record_invoice">
                    <input type="hidden" name="tenant_id" value="<?= htmlspecialchars($erpInvoiceTenant) ?>">
                    <div><label class="form-label">Invoice number</label><input type="text" name="invoice_number" class="form-input" placeholder="INV-2026-001"></div>
                    <div><label class="form-label">ERP invoice id</label><input type="text" name="erp_invoice_id" class="form-input"></div>
                    <div><label class="form-label">Amount</label><input type="number" step="0.01" name="amount" class="form-input"></div>
                    <div><label class="form-label">Currency</label><input type="text" name="currency" value="FJD" class="form-input"></div>
                    <div><label class="form-label">Status</label><select name="status" class="form-select"><?php foreach (\ClinicFlow\Services\NuvisErpService::STATUSES as $s): ?><option value="<?= $s ?>"><?= ucfirst(str_replace('_',' ',$s)) ?></option><?php endforeach; ?></select></div>
                    <div><label class="form-label">Issue date</label><input type="date" name="issue_date" class="form-input"></div>
                    <div><label class="form-label">Due date</label><input type="date" name="due_date" class="form-input"></div>
                    <div class="sm:col-span-2"><label class="form-label">PDF URL (hosted in NuvisERPX)</label><input type="url" name="pdf_url" class="form-input"></div>
                    <div class="sm:col-span-3 flex justify-end"><button type="submit" class="btn-primary"><span class="material-symbols-outlined text-[18px]">add</span>Save invoice</button></div>
                </form>
            </details>

            <!-- Sync log -->
            <?php if (!empty($erpLogs)): ?>
            <div>
                <h3 class="text-sm font-bold text-on-surface mb-2 flex items-center gap-1.5"><span class="material-symbols-outlined text-[18px] text-slate-400">receipt_long</span>Recent sync activity</h3>
                <div class="space-y-1 max-h-56 overflow-y-auto font-mono text-[11px]">
                    <?php foreach ($erpLogs as $lg): ?>
                        <div class="flex items-center gap-2 px-2 py-1 rounded <?= $lg['status']==='error' ? 'bg-rose-50 text-rose-700' : 'bg-slate-50 text-slate-600' ?>">
                            <span class="text-slate-400"><?= htmlspecialchars(date('d M H:i', strtotime($lg['created_at']))) ?></span>
                            <span class="font-bold"><?= htmlspecialchars($lg['direction']) ?>/<?= htmlspecialchars($lg['event']) ?></span>
                            <span class="truncate"><?= htmlspecialchars($lg['message']) ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div> <!-- End dev-panel-erp -->

    <!-- Monitoring Dashboard Panel -->
    <div id="dev-panel-monitoring" class="hidden space-y-6">
        <?php
            $monCritical = array_filter($monIncidents, fn($i) => $i['severity'] === 'critical');
            $monOverall = count($monCritical) ? 'critical' : (count($monIncidents) ? 'warning' : 'healthy');
            $monBanner = [
                'healthy'  => ['bg-emerald-50 border-emerald-200 text-emerald-900', 'check_circle', 'text-emerald-600', 'All systems healthy'],
                'warning'  => ['bg-amber-50 border-amber-200 text-amber-900', 'warning', 'text-amber-600', count($monIncidents) . ' issue(s) need attention'],
                'critical' => ['bg-rose-50 border-rose-200 text-rose-900', 'e911_emergency', 'text-rose-600', count($monCritical) . ' critical issue(s) detected'],
            ][$monOverall];
        ?>

        <!-- Health banner -->
        <div class="rounded-2xl border p-5 flex flex-col sm:flex-row sm:items-center justify-between gap-4 <?= $monBanner[0] ?>">
            <div class="flex items-center gap-3">
                <span class="material-symbols-outlined text-3xl <?= $monBanner[2] ?>"><?= $monBanner[1] ?></span>
                <div>
                    <div class="text-lg font-bold"><?= htmlspecialchars($monBanner[3]) ?></div>
                    <div class="text-xs opacity-75">Last check: <?= $monSettings['monitor_last_check'] ? htmlspecialchars($monSettings['monitor_last_check']) : 'never' ?> · Email alerts <?= $monSettings['monitoring_enabled'] === '1' ? 'on' : 'off' ?></div>
                </div>
            </div>
            <form action="actions/monitoring_actions.php" method="POST">
                <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>">
                <input type="hidden" name="action" value="run_now">
                <button type="submit" class="px-4 py-2 bg-white/70 hover:bg-white text-slate-800 text-xs font-bold rounded-xl transition flex items-center gap-1.5 border border-white/50"><span class="material-symbols-outlined text-base">play_circle</span>Run check &amp; notify now</button>
            </form>
        </div>

        <!-- Active incidents -->
        <?php if (!empty($monIncidents)): ?>
        <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-5 shadow-xs">
            <h3 class="text-xs font-bold text-primary uppercase tracking-wider mb-3 flex items-center gap-2"><span class="material-symbols-outlined text-base">report</span>Active issues</h3>
            <div class="space-y-2">
                <?php foreach ($monIncidents as $i): $crit = $i['severity'] === 'critical'; ?>
                    <div class="flex items-start gap-3 p-3 rounded-xl border <?= $crit ? 'bg-rose-50 border-rose-200' : 'bg-amber-50 border-amber-200' ?>">
                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold uppercase <?= $crit ? 'bg-rose-600 text-white' : 'bg-amber-500 text-white' ?>"><?= htmlspecialchars($i['severity']) ?></span>
                        <div class="min-w-0">
                            <div class="text-sm font-bold text-slate-900"><?= htmlspecialchars($i['title']) ?></div>
                            <div class="text-xs text-slate-600"><?= htmlspecialchars($i['detail']) ?></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- App + DB + Cache metrics -->
        <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
            <!-- Application -->
            <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-5 shadow-xs space-y-3">
                <h3 class="text-xs font-bold text-primary uppercase tracking-wider flex items-center gap-2"><span class="material-symbols-outlined text-base">memory</span>Application</h3>
                <dl class="text-xs space-y-1.5">
                    <div class="flex justify-between"><dt class="text-slate-500">PHP</dt><dd class="font-bold text-slate-800"><?= htmlspecialchars($monApp['php_version']) ?></dd></div>
                    <div class="flex justify-between"><dt class="text-slate-500">Server</dt><dd class="font-mono text-slate-700 truncate max-w-[160px]" title="<?= htmlspecialchars((string)$monApp['server_software']) ?>"><?= htmlspecialchars((string)$monApp['server_software']) ?></dd></div>
                    <div class="flex justify-between"><dt class="text-slate-500">Memory</dt><dd class="font-bold text-slate-800"><?= $fmtBytes($monApp['memory_used']) ?> / peak <?= $fmtBytes($monApp['memory_peak']) ?></dd></div>
                    <?php if ($monApp['load']): ?><div class="flex justify-between"><dt class="text-slate-500">Load (1/5/15m)</dt><dd class="font-mono text-slate-700"><?= implode(' ', array_map(fn($l) => number_format($l, 2), $monApp['load'])) ?></dd></div><?php endif; ?>
                    <?php if ($monApp['disk_pct'] !== null): ?>
                    <div>
                        <div class="flex justify-between"><dt class="text-slate-500">Disk used</dt><dd class="font-bold <?= $monApp['disk_pct'] >= 90 ? 'text-rose-600' : 'text-slate-800' ?>"><?= $monApp['disk_pct'] ?>%</dd></div>
                        <div class="h-1.5 rounded-full bg-slate-100 mt-1 overflow-hidden"><div class="h-full <?= $monApp['disk_pct'] >= 90 ? 'bg-rose-500' : 'bg-primary' ?>" data-css="width: <?= min(100, $monApp['disk_pct']) ?>%"></div></div>
                        <div class="text-[10px] text-slate-400 mt-0.5"><?= $fmtBytes($monApp['disk_free']) ?> free of <?= $fmtBytes($monApp['disk_total']) ?></div>
                    </div>
                    <?php endif; ?>
                    <?php if ($monApp['opcache_hit'] !== null): ?><div class="flex justify-between"><dt class="text-slate-500">OPcache hit rate</dt><dd class="font-bold text-slate-800"><?= $monApp['opcache_hit'] ?>%</dd></div><?php endif; ?>
                </dl>
            </div>

            <!-- Database -->
            <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-5 shadow-xs space-y-3">
                <h3 class="text-xs font-bold text-primary uppercase tracking-wider flex items-center gap-2"><span class="material-symbols-outlined text-base">database</span>Database
                    <span class="ml-auto w-2 h-2 rounded-full <?= $monDb['connected'] ? 'bg-emerald-500' : 'bg-rose-500' ?>"></span>
                </h3>
                <dl class="text-xs space-y-1.5">
                    <div class="flex justify-between"><dt class="text-slate-500">Status</dt><dd class="font-bold <?= $monDb['connected'] ? 'text-emerald-700' : 'text-rose-700' ?>"><?= $monDb['connected'] ? 'Connected' : 'Unreachable' ?></dd></div>
                    <?php if ($monDb['version']): ?><div class="flex justify-between"><dt class="text-slate-500">Version</dt><dd class="font-mono text-slate-700 truncate max-w-[150px]"><?= htmlspecialchars($monDb['version']) ?></dd></div><?php endif; ?>
                    <?php if ($monDb['size_mb'] !== null): ?><div class="flex justify-between"><dt class="text-slate-500">Size</dt><dd class="font-bold text-slate-800"><?= number_format($monDb['size_mb'], 1) ?> MB</dd></div><?php endif; ?>
                    <?php if ($monDb['table_count'] !== null): ?><div class="flex justify-between"><dt class="text-slate-500">Tables</dt><dd class="font-bold text-slate-800"><?= (int)$monDb['table_count'] ?></dd></div><?php endif; ?>
                    <?php if ($monDb['threads_connected'] !== null): ?><div class="flex justify-between"><dt class="text-slate-500">Connections</dt><dd class="font-bold text-slate-800"><?= (int)$monDb['threads_connected'] ?> / <?= (int)$monDb['threads_max'] ?></dd></div><?php endif; ?>
                    <?php if ($monDb['uptime_days'] !== null): ?><div class="flex justify-between"><dt class="text-slate-500">Uptime</dt><dd class="font-bold text-slate-800"><?= $monDb['uptime_days'] ?> days</dd></div><?php endif; ?>
                    <?php if ($monDb['slow_queries'] !== null): ?><div class="flex justify-between"><dt class="text-slate-500">Slow queries</dt><dd class="font-bold <?= $monDb['slow_queries'] > 100 ? 'text-amber-600' : 'text-slate-800' ?>"><?= (int)$monDb['slow_queries'] ?></dd></div><?php endif; ?>
                </dl>
                <?php if (!empty($monDb['top_tables'])): ?>
                <details class="text-xs"><summary class="text-slate-500 cursor-pointer font-semibold">Largest tables</summary>
                    <div class="mt-1.5 space-y-0.5">
                        <?php foreach ($monDb['top_tables'] as $tt): ?>
                            <div class="flex justify-between font-mono text-[11px]"><span class="text-slate-600 truncate max-w-[150px]"><?= htmlspecialchars($tt['name']) ?></span><span class="text-slate-400"><?= number_format((int)$tt['rows']) ?> rows · <?= $tt['size_mb'] ?> MB</span></div>
                        <?php endforeach; ?>
                    </div>
                </details>
                <?php endif; ?>
            </div>

            <!-- Errors / issues + cache -->
            <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-5 shadow-xs space-y-3">
                <h3 class="text-xs font-bold text-primary uppercase tracking-wider flex items-center gap-2"><span class="material-symbols-outlined text-base">bug_report</span>Errors &amp; cache</h3>
                <div class="grid grid-cols-3 gap-2 text-center">
                    <div class="p-2 rounded-xl bg-surface-container-low"><div class="text-lg font-bold <?= $monErrors['count_1h'] > 0 ? 'text-rose-600' : 'text-slate-800' ?>"><?= $monErrors['count_1h'] ?></div><div class="text-[10px] text-slate-400 uppercase font-bold">1 hour</div></div>
                    <div class="p-2 rounded-xl bg-surface-container-low"><div class="text-lg font-bold text-slate-800"><?= $monErrors['count_24h'] ?></div><div class="text-[10px] text-slate-400 uppercase font-bold">24 hours</div></div>
                    <div class="p-2 rounded-xl bg-surface-container-low"><div class="text-lg font-bold text-slate-800"><?= $monErrors['count_7d'] ?></div><div class="text-[10px] text-slate-400 uppercase font-bold">7 days</div></div>
                </div>
                <div class="flex justify-between text-xs pt-1">
                    <span class="text-slate-500">Redis cache</span>
                    <span class="font-bold <?= !$monCache['enabled'] ? 'text-slate-400' : ($monCache['connected'] ? 'text-emerald-700' : 'text-rose-700') ?>"><?= !$monCache['enabled'] ? 'Disabled' : ($monCache['connected'] ? 'Connected' : 'Down') ?></span>
                </div>
                <?php if (!empty($monErrors['top'])): ?>
                <details class="text-xs"><summary class="text-slate-500 cursor-pointer font-semibold">Top errors (7d)</summary>
                    <div class="mt-1.5 space-y-1">
                        <?php foreach ($monErrors['top'] as $te): ?>
                            <div class="flex justify-between gap-2"><span class="text-slate-600 truncate" title="<?= htmlspecialchars($te['msg']) ?>"><?= htmlspecialchars($te['msg']) ?></span><span class="text-rose-600 font-bold shrink-0">×<?= (int)$te['n'] ?></span></div>
                        <?php endforeach; ?>
                    </div>
                </details>
                <?php endif; ?>
            </div>
        </div>

        <!-- Recent errors -->
        <?php if (!empty($monErrors['recent'])): ?>
        <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-5 shadow-xs">
            <h3 class="text-xs font-bold text-primary uppercase tracking-wider mb-3 flex items-center gap-2"><span class="material-symbols-outlined text-base">list_alt</span>Recent errors</h3>
            <div class="overflow-x-auto rounded-xl border border-outline-variant/30">
                <table class="w-full text-xs">
                    <thead class="bg-surface-container-low text-slate-500 uppercase text-[10px] tracking-wider"><tr><th class="text-left px-3 py-2">Time</th><th class="text-left px-3 py-2">Type</th><th class="text-left px-3 py-2">Level</th><th class="text-left px-3 py-2">Message</th></tr></thead>
                    <tbody class="divide-y divide-outline-variant/20">
                        <?php foreach ($monErrors['recent'] as $er): ?>
                            <tr>
                                <td class="px-3 py-2 whitespace-nowrap text-slate-500 font-mono text-[11px]"><?= htmlspecialchars(date('d M H:i', strtotime($er['created_at']))) ?></td>
                                <td class="px-3 py-2 whitespace-nowrap"><span class="px-1.5 py-0.5 rounded bg-slate-100 text-slate-600 text-[10px] font-bold"><?= htmlspecialchars($er['type']) ?></span></td>
                                <td class="px-3 py-2 whitespace-nowrap"><span class="px-1.5 py-0.5 rounded text-[10px] font-bold <?= strtoupper($er['level']) === 'ERROR' ? 'bg-rose-100 text-rose-700' : 'bg-amber-100 text-amber-700' ?>"><?= htmlspecialchars($er['level']) ?></span></td>
                                <td class="px-3 py-2 text-slate-700 max-w-[480px] truncate" title="<?= htmlspecialchars($er['message']) ?>"><?= htmlspecialchars($er['message']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>

        <!-- Tenant performance -->
        <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-5 shadow-xs">
            <h3 class="text-xs font-bold text-primary uppercase tracking-wider mb-3 flex items-center gap-2"><span class="material-symbols-outlined text-base">apartment</span>Tenant performance &amp; health</h3>
            <div class="overflow-x-auto rounded-xl border border-outline-variant/30">
                <table class="w-full text-xs">
                    <thead class="bg-surface-container-low text-slate-500 uppercase text-[10px] tracking-wider">
                        <tr><th class="text-left px-3 py-2">Clinic</th><th class="text-left px-3 py-2">Health</th><th class="text-right px-3 py-2">Patients</th><th class="text-right px-3 py-2">Appts today</th><th class="text-right px-3 py-2">Errors 24h</th><th class="text-left px-3 py-2">Storage</th><th class="text-right px-3 py-2">Open inv.</th><th class="text-left px-3 py-2">Subscription</th><th class="text-left px-3 py-2">Last activity</th></tr>
                    </thead>
                    <tbody class="divide-y divide-outline-variant/20">
                        <?php if (empty($monTenants)): ?><tr><td colspan="9" class="px-3 py-6 text-center text-slate-400">No tenants.</td></tr><?php endif; ?>
                        <?php
                        $hDot = ['healthy'=>'bg-emerald-500','warning'=>'bg-amber-500','critical'=>'bg-rose-500'];
                        $subChip = ['active'=>'text-emerald-700','past_due'=>'text-amber-700','suspended'=>'text-rose-700'];
                        foreach ($monTenants as $t): ?>
                            <tr class="hover:bg-surface-container-low/50">
                                <td class="px-3 py-2 whitespace-nowrap font-bold text-slate-800"><?= htmlspecialchars($t['name']) ?></td>
                                <td class="px-3 py-2 whitespace-nowrap"><span class="inline-flex items-center gap-1.5"><span class="w-2 h-2 rounded-full <?= $hDot[$t['health']] ?>"></span><span class="capitalize text-slate-600"><?= $t['health'] ?></span></span></td>
                                <td class="px-3 py-2 whitespace-nowrap text-right text-slate-700"><?= number_format($t['patients']) ?></td>
                                <td class="px-3 py-2 whitespace-nowrap text-right text-slate-700"><?= (int)$t['appts_today'] ?></td>
                                <td class="px-3 py-2 whitespace-nowrap text-right font-bold <?= $t['errors_24h'] > 0 ? 'text-rose-600' : 'text-slate-400' ?>"><?= (int)$t['errors_24h'] ?></td>
                                <td class="px-3 py-2 whitespace-nowrap text-slate-600"><?= $t['storage_used_mb'] ?>/<?= $t['storage_limit_mb'] ?>MB <span class="<?= $t['storage_pct'] >= 85 ? 'text-amber-600 font-bold' : 'text-slate-400' ?>">(<?= $t['storage_pct'] ?>%)</span></td>
                                <td class="px-3 py-2 whitespace-nowrap text-right <?= $t['outstanding_invoices'] > 0 ? 'text-amber-700 font-bold' : 'text-slate-400' ?>"><?= (int)$t['outstanding_invoices'] ?></td>
                                <td class="px-3 py-2 whitespace-nowrap capitalize font-semibold <?= $subChip[$t['subscription_status']] ?? 'text-slate-600' ?>"><?= htmlspecialchars(str_replace('_',' ',$t['subscription_status'])) ?></td>
                                <td class="px-3 py-2 whitespace-nowrap text-slate-500"><?= $t['last_activity'] ? htmlspecialchars(date('d M H:i', strtotime($t['last_activity']))) : '—' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Notification settings -->
        <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-5 shadow-xs">
            <h3 class="text-xs font-bold text-primary uppercase tracking-wider mb-3 flex items-center gap-2"><span class="material-symbols-outlined text-base">notifications_active</span>Automatic email alerts</h3>
            <form action="actions/monitoring_actions.php" method="POST" class="space-y-4">
                <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>">
                <input type="hidden" name="action" value="save_settings">
                <label class="flex items-center gap-2 text-sm text-slate-700"><input type="checkbox" name="monitoring_enabled" <?= $monSettings['monitoring_enabled'] === '1' ? 'checked' : '' ?> class="rounded"> Email developers automatically when issues are detected</label>
                <div>
                    <label class="form-label">Recipient emails (comma-separated)</label>
                    <input type="text" name="monitor_recipients" value="<?= htmlspecialchars($monSettings['monitor_recipients']) ?>" class="form-input" placeholder="dev@nuvistechnologies.com.fj, ops@...">
                </div>
                <div class="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3">
                    <div><label class="form-label">Errors / 24h</label><input type="number" name="th_errors_24h" value="<?= htmlspecialchars($monSettings['th_errors_24h']) ?>" class="form-input"></div>
                    <div><label class="form-label">Errors / 1h</label><input type="number" name="th_errors_1h" value="<?= htmlspecialchars($monSettings['th_errors_1h']) ?>" class="form-input"></div>
                    <div><label class="form-label">Storage %</label><input type="number" name="th_storage_pct" value="<?= htmlspecialchars($monSettings['th_storage_pct']) ?>" class="form-input"></div>
                    <div><label class="form-label" for="th-disk-pct">Server disk %</label><input type="number" id="th-disk-pct" name="th_disk_pct" min="0" max="100" value="<?= htmlspecialchars($monSettings['th_disk_pct']) ?>" class="form-input"><p class="text-[10px] text-slate-400 mt-0.5">0 = don't alert (shared hosting)</p></div>
                    <div><label class="form-label">DB conns</label><input type="number" name="th_db_conn" value="<?= htmlspecialchars($monSettings['th_db_conn']) ?>" class="form-input"></div>
                    <div><label class="form-label">Cooldown (min)</label><input type="number" name="monitor_cooldown_min" value="<?= htmlspecialchars($monSettings['monitor_cooldown_min']) ?>" class="form-input"></div>
                </div>
                <div class="flex justify-end"><button type="submit" class="btn-primary"><span class="material-symbols-outlined text-[18px]">save</span>Save alert settings</button></div>
            </form>
            <div class="mt-4 rounded-xl border border-blue-100 bg-blue-50 px-4 py-3 text-xs text-blue-900 flex items-start gap-2">
                <span class="material-symbols-outlined text-[18px] text-blue-600">schedule</span>
                <div>
                    <div class="font-bold">Automate the check with cron</div>
                    <p class="opacity-80 mb-1">Add this to the server crontab to run checks every 5 minutes (alerts respect the cooldown above):</p>
                    <code class="font-mono text-[11px] break-all block bg-white/60 rounded p-2">*/5 * * * * curl -s "<?= htmlspecialchars($monCronUrl) ?>" >/dev/null 2>&1</code>
                </div>
            </div>
        </div>
    </div> <!-- End dev-panel-monitoring -->

    <!-- Lab Catalog Customization Panel -->
    <div id="dev-panel-lab" class="hidden space-y-6">
        <?php
        $labCatalog = $labOrderService->getLabCatalog();
        $labCatalogJson = json_encode($labCatalog, JSON_PRETTY_PRINT);
        ?>
        <form action="actions/admin_save_settings.php" method="POST" class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-6 shadow-xs space-y-5">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
            <div class="flex items-center justify-between border-b border-outline-variant/20 pb-3">
                <h2 class="text-xs font-bold text-primary uppercase tracking-wider flex items-center gap-2">
                    <span class="material-symbols-outlined text-base">science</span>
                    <span>Customizable Laboratory & Diagnostic Test Catalog</span>
                </h2>
                <span class="text-xs text-outline font-medium">Developer configuration for clinic lab procedures and categories</span>
            </div>

            <div class="space-y-2">
                <label class="block font-bold text-slate-700 text-xs mb-1">Lab Catalog JSON Configuration</label>
                <textarea name="lab_catalog_json" rows="14" class="w-full bg-slate-950 text-emerald-400 p-4 rounded-xl font-mono text-xs border border-slate-800 leading-relaxed shadow-inner focus:outline-none focus:ring-2 focus:ring-primary"><?= htmlspecialchars($labCatalogJson) ?></textarea>
                <p class="text-[11px] text-slate-500">Developers can modify categories and available test procedure templates in JSON format.</p>
            </div>


            <div class="flex justify-end pt-3 border-t border-outline-variant/20">
                <button type="submit" class="px-6 py-2.5 bg-primary text-white text-xs font-semibold rounded-xl hover:bg-primary/90 transition shadow-sm flex items-center gap-2">
                    <span class="material-symbols-outlined text-base">save</span>
                    <span>Save Lab Catalog Configuration</span>
                </button>
            </div>
        </form>
    </div> <!-- End dev-panel-lab -->

    <!-- Pagination Settings Panel -->
    <div id="dev-panel-pagination" class="hidden space-y-6">
        <form action="actions/admin_save_settings.php" method="POST" class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-6 shadow-xs space-y-5">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
            <h2 class="text-xs font-bold text-primary uppercase tracking-wider flex items-center gap-2">
                <span class="material-symbols-outlined text-base">format_list_numbered</span>
                <span>Global Pagination & Table Records Customization</span>
            </h2>

            <div class="space-y-4 text-xs">
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Default Items Per Page (Limit)</label>
                    <select name="default_pagination_limit" class="w-full bg-surface-container-low px-3.5 py-2.5 rounded-xl border border-outline-variant/40 font-bold text-primary max-w-xs">
                        <?php
                        $currDefLimit = (int)($settings['default_pagination_limit'] ?? 10);
                        foreach ([5, 10, 25, 50, 100] as $optLimit): ?>
                            <option value="<?= $optLimit ?>" <?= $currDefLimit === $optLimit ? 'selected' : '' ?>><?= $optLimit ?> items per page</option>
                        <?php endforeach; ?>
                    </select>
                    <p class="text-[11px] text-outline mt-1">Configures default record limit across Patients, Inventory, Billing, and User Directory tables.</p>
                </div>
            </div>

            <div class="flex justify-end pt-3 border-t border-outline-variant/20">
                <button type="submit" class="px-6 py-2.5 bg-primary text-white text-xs font-semibold rounded-xl hover:bg-primary/90 transition shadow-sm flex items-center gap-2">
                    <span class="material-symbols-outlined text-base">save</span>
                    <span>Save Pagination Settings</span>
                </button>
            </div>
        </form>
    </div> <!-- End dev-panel-pagination -->

    <!-- Encryption key & re-encryption -->
    <div id="dev-panel-encryption" class="hidden space-y-6">
        <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-6 shadow-xs space-y-4">
            <h2 class="text-xs font-bold text-primary uppercase tracking-wider flex items-center gap-2">
                <span class="material-symbols-outlined text-base">key</span>
                <span>Encryption key for clinical notes and vitals</span>
            </h2>
            <div id="enc-banner" class="rounded-xl border px-4 py-3 text-sm bg-slate-50 border-slate-200 text-slate-700">Checking&hellip;</div>

            <ol class="list-decimal pl-5 space-y-1.5 text-sm text-on-surface">
                <li><b>Back up the database</b> and keep the backup until you have checked a few patient records.</li>
                <li>Generate a key below and store it in your password manager. <b>If this key is lost, the notes cannot be recovered.</b></li>
                <li>Add it to the config file the app is actually using on the server, <code class="font-mono text-xs">config/config.php</code> (or <code class="font-mono text-xs">config/config.local.php</code> if that file exists):
                    <code class="block font-mono text-xs bg-slate-100 rounded-lg px-3 py-2 mt-1.5">'app_key' =&gt; 'paste-the-key-here',</code>
                    Do not commit it to git. Existing notes stay readable meanwhile.</li>
                <li>Reload this tab, then press <b>Re-encrypt now</b> until nothing is left to do.</li>
                <li>Optional, once everything is re-encrypted: add <code class="font-mono text-xs">'allow_legacy_key' =&gt; false,</code> so the old public key is never used again.</li>
            </ol>

            <div class="flex flex-wrap items-center gap-2">
                <button type="button" data-on-click="encGenerateKey()" class="btn-secondary">Generate a key</button>
                <input id="enc-key-out" type="text" readonly placeholder="Press Generate. Created in this browser, never sent to the server." class="form-input font-mono text-xs flex-1 min-w-[260px]" aria-label="Generated key">
                <button type="button" data-on-click="encCopyKey()" class="btn-secondary">Copy</button>
            </div>
        </div>

        <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-6 shadow-xs space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-xs font-bold text-primary uppercase tracking-wider">Where each value stands</h2>
                <button type="button" data-on-click="encLoad()" class="btn-secondary">Refresh</button>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead><tr class="text-left text-xs text-outline">
                        <th class="py-1.5 pr-4">Column</th><th class="pr-4">On your key</th><th class="pr-4">On old public key</th><th class="pr-4">Not encrypted</th><th>Unreadable</th>
                    </tr></thead>
                    <tbody id="enc-rows"><tr><td colspan="5" class="py-2 text-outline">Loading&hellip;</td></tr></tbody>
                </table>
            </div>
            <label class="flex items-center gap-2 text-sm"><input type="checkbox" id="enc-plain" class="rounded"> Also encrypt notes that were saved without encryption</label>
            <div class="flex flex-wrap items-center gap-2">
                <button type="button" id="enc-dry" data-on-click="encRun(true)" class="btn-secondary">Preview (changes nothing)</button>
                <button type="button" id="enc-go" data-on-click="encRun(false)" class="btn-primary">Re-encrypt now</button>
            </div>
            <p id="enc-result" class="text-sm text-on-surface" role="status" aria-live="polite"></p>
        </div>
    </div> <!-- End dev-panel-encryption -->

    <!-- Tax rates panel -->
    <div id="dev-panel-tax" class="hidden space-y-6">
        <form action="actions/tax_save_settings.php" method="POST" class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-6 shadow-xs space-y-5">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
            <h2 class="text-xs font-bold text-primary uppercase tracking-wider flex items-center gap-2">
                <span class="material-symbols-outlined text-base">percent</span>
                <span>Tax label rates (%)</span>
            </h2>
            <p class="text-xs text-outline">Prices include tax. Each invoice line uses the rate of its tax label (A, E, F or P).</p>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-xs">
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Label A (standard VAT %)</label>
                    <input type="number" step="0.01" min="0" max="100" name="tax_rate_a" value="<?= htmlspecialchars($settings['tax_rate_a'] ?? '15.00') ?>" class="w-full bg-surface-container-low px-3.5 py-2.5 rounded-xl border border-outline-variant/40 focus:border-primary focus:ring-0 outline-none">
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Label E (exempt %)</label>
                    <input type="number" step="0.01" min="0" max="100" name="tax_rate_e" value="<?= htmlspecialchars($settings['tax_rate_e'] ?? '0.00') ?>" class="w-full bg-surface-container-low px-3.5 py-2.5 rounded-xl border border-outline-variant/40 focus:border-primary focus:ring-0 outline-none">
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Label F (zero-rated %)</label>
                    <input type="number" step="0.01" min="0" max="100" name="tax_rate_f" value="<?= htmlspecialchars($settings['tax_rate_f'] ?? '0.00') ?>" class="w-full bg-surface-container-low px-3.5 py-2.5 rounded-xl border border-outline-variant/40 focus:border-primary focus:ring-0 outline-none">
                </div>
                <div>
                    <label class="block font-bold text-slate-700 mb-1">Label P (special %)</label>
                    <input type="number" step="0.01" min="0" max="100" name="tax_rate_p" value="<?= htmlspecialchars($settings['tax_rate_p'] ?? '0.25') ?>" class="w-full bg-surface-container-low px-3.5 py-2.5 rounded-xl border border-outline-variant/40 focus:border-primary focus:ring-0 outline-none">
                </div>
            </div>

            <div class="flex justify-end pt-3">
                <button type="submit" class="px-6 py-2.5 bg-primary text-white text-xs font-semibold rounded-xl hover:bg-primary/90 transition shadow-sm flex items-center gap-2">
                    <span class="material-symbols-outlined text-base">save</span>
                    <span>Save tax rates</span>
                </button>
            </div>
        </form>
    </div> <!-- End dev-panel-tax -->

    <!-- 2. Role Permissions & User Access Level Matrix Module -->
    <div id="dev-panel-rbac" class="hidden space-y-6">
    <?php
    $defaultRoles = ['Developer', 'Administrator', 'Doctor', 'Nurse', 'Receptionist'];
    $customRolesJson = $settings['rbac_custom_roles'] ?? '[]';
    $customRoles = json_decode($customRolesJson, true) ?: [];
    $roles = array_unique(array_merge($defaultRoles, $customRoles));
    $defaultModules = [
        'patients' => 'Patients & Clinical Records',
        'billing' => 'Billing & Financial Invoices',
        'inventory' => 'Inventory & Pharmacy',
        'admin' => 'Administrator & User Management',
        'developer' => 'Developer Workspace & Tools'
    ];
    $customModulesJson = $settings['rbac_custom_modules'] ?? '{}';
    $customModules = json_decode($customModulesJson, true) ?: [];
    $modules = array_merge($defaultModules, $customModules);

    $savedRbacJson = $settings['rbac_group_permissions'] ?? '{}';
    $savedRbac = json_decode($savedRbacJson, true) ?: [];

    $currentTenantId = \ClinicFlow\Shared\TenantContext::getTenantId();
    $usersStmt = $pdo->prepare("SELECT id, name, email, role, is_active FROM doctors WHERE tenant_id = ? ORDER BY name ASC");
    $usersStmt->execute([$currentTenantId]);
    $allUsers = $usersStmt->fetchAll();

    $totalUsersCount = count($allUsers);
    $paginationUsers = getPaginationParams(10, [5, 10, 25, 50, 100], $pdo);
    $paginatedUsers = array_slice($allUsers, $paginationUsers['offset'], $paginationUsers['limit']);
    ?>
    <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-6 shadow-xs space-y-5">
        <div class="flex items-center justify-between border-b border-outline-variant/20 pb-3">
            <h2 class="text-xs font-bold text-primary uppercase tracking-wider flex items-center gap-2">
                <span class="material-symbols-outlined text-base">admin_panel_settings</span>
                <span>Role Permissions & User Access Level Management</span>
            </h2>
        </div>

        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 p-4 rounded-xl border border-blue-200 bg-blue-50 text-[13px] text-blue-900">
            <p>Role permissions are now set per clinic and enforced on every page and action. Manage them in <span class="font-semibold">Administration → Access &amp; roles</span>.</p>
            <a href="access.php" class="btn-primary !text-[13px] !py-1.5 shrink-0">Open Access &amp; roles</a>
        </div>

        <!-- User Access Revocation List -->
        <div class="pt-4 border-t border-outline-variant/20 space-y-3">
            <p class="text-xs font-bold text-slate-800">User Access Level Status & Revocation:</p>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs border border-outline-variant/30 rounded-xl">
                    <thead class="bg-surface-container text-outline uppercase font-semibold text-[10px]">
                        <tr>
                            <th class="py-2.5 px-3">User Name</th>
                            <th class="py-2.5 px-3">Email</th>
                            <th class="py-2.5 px-3">Role</th>
                            <th class="py-2.5 px-3">Status</th>
                            <th class="py-2.5 px-3 text-right">Access Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-outline-variant/20">
                        <?php if (empty($paginatedUsers)): ?>
                            <tr>
                                <td colspan="5" class="py-6 text-center text-outline italic">No users found.</td>
                            </tr>
                        <?php else: ?>
                        <?php foreach ($paginatedUsers as $u): ?>
                            <tr class="hover:bg-surface-container-low/50">
                                <td class="py-2.5 px-3 font-bold text-on-surface"><?= htmlspecialchars($u['name']) ?></td>
                                <td class="py-2.5 px-3 text-slate-600"><?= htmlspecialchars($u['email']) ?></td>
                                <td class="py-2.5 px-3 font-semibold"><?= htmlspecialchars($u['role']) ?></td>
                                <td class="py-2.5 px-3">
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold <?= !empty($u['is_active']) ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800' ?>">
                                        <?= !empty($u['is_active']) ? 'Active' : 'Revoked' ?>
                                    </span>
                                </td>
                                <td class="py-2.5 px-3 text-right">
                                    <?php if ($u['role'] !== 'Developer'): ?>
                                        <form action="actions/admin_save_doctor.php" method="POST" class="inline">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                                            <input type="hidden" name="doctor_id" value="<?= htmlspecialchars($u['id']) ?>">
                                            <input type="hidden" name="action" value="toggle_status">
                                            <button type="submit" class="px-2.5 py-1 <?= !empty($u['is_active']) ? 'bg-rose-600 text-white' : 'bg-emerald-600 text-white' ?> rounded-lg text-[10px] font-bold transition">
                                                <?= !empty($u['is_active']) ? 'Revoke Access' : 'Restore Access' ?>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <?= renderPagination($totalUsersCount, $paginationUsers['page'], $paginationUsers['limit'], 'developer.php', ['dev_tab' => 'rbac']) ?>
        </div>
    </div>

    </div> <!-- End dev-panel-rbac -->

    <!-- Cloud Storage & Drive Integration Panel -->
    <!-- Database schema and migrations -->
    <div id="dev-panel-database" class="hidden space-y-4">
        <?php
        $nxRunner = null;
        $nxApplied = [];
        $nxPending = [];
        try {
            $nxRunner = new \ClinicFlow\Services\MigrationRunner($pdo);
            $nxApplied = $nxRunner->getAppliedMigrations();
            $nxPending = $nxRunner->pending();
        } catch (\Throwable $e) {
            error_log('[developer] migrations: ' . $e->getMessage());
        }
        $nxSigReady = \ClinicFlow\Services\InsuranceService::hasSignatureSupport($pdo);
        ?>

        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
            <div>
                <h2 class="text-sm font-semibold text-on-surface">Database schema</h2>
                <p class="text-xs text-outline mt-0.5">
                    Schema changes ship with the code and are applied automatically. One that cannot be applied is listed here
                    rather than leaving the application running against a database missing what it expects.
                </p>
            </div>
            <?php if ($nxPending): ?>
                <form action="actions/run_migrations.php" method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(getCsrfToken()) ?>">
                    <button type="submit" class="px-4 py-2 bg-primary text-white rounded-xl text-xs font-semibold hover:bg-primary/90 transition flex items-center gap-1.5">
                        <span class="material-symbols-outlined text-base">play_arrow</span>
                        <span>Apply <?= count($nxPending) ?> pending change<?= count($nxPending) === 1 ? '' : 's' ?></span>
                    </button>
                </form>
            <?php endif; ?>
        </div>

        <?php if ($nxPending): ?>
            <div class="bg-amber-50 border border-amber-200 rounded-2xl p-4">
                <h3 class="text-xs font-bold text-amber-900 flex items-center gap-1.5">
                    <span class="material-symbols-outlined text-base">pending_actions</span>
                    <span>Not applied yet</span>
                </h3>
                <ul class="mt-2 space-y-1 font-mono text-[11px] text-amber-900">
                    <?php foreach ($nxPending as $version): ?>
                        <li>&bull; <?= htmlspecialchars($version) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php else: ?>
            <div class="bg-emerald-50 border border-emerald-200 rounded-2xl p-4 text-xs text-emerald-900 flex items-center gap-2">
                <span class="material-symbols-outlined text-base">check_circle</span>
                <span>Every schema change has been applied.</span>
            </div>
        <?php endif; ?>

        <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 shadow-xs p-4">
            <h3 class="text-xs font-bold text-on-surface mb-2">What the features need</h3>
            <ul class="space-y-1.5 text-xs">
                <li class="flex items-center gap-2">
                    <span class="material-symbols-outlined text-base <?= $nxSigReady ? 'text-emerald-600' : 'text-amber-600' ?>"><?= $nxSigReady ? 'check_circle' : 'error' ?></span>
                    <span class="text-on-surface">Insurance claim signatures</span>
                    <span class="text-outline font-mono text-[11px]">insurance_claims.patient_signature</span>
                    <?php if (!$nxSigReady): ?>
                        <span class="text-amber-700">— claims cannot be signed until this is applied</span>
                    <?php endif; ?>
                </li>
                <?php $nxFilesReady = \ClinicFlow\Services\Cloud\FileStore::isReady($pdo); ?>
                <li class="flex items-center gap-2">
                    <span class="material-symbols-outlined text-base <?= $nxFilesReady ? 'text-emerald-600' : 'text-amber-600' ?>"><?= $nxFilesReady ? 'check_circle' : 'error' ?></span>
                    <span class="text-on-surface">Documents on a cloud drive</span>
                    <span class="text-outline font-mono text-[11px]">uploaded_files.remote_status</span>
                    <?php if (!$nxFilesReady): ?>
                        <span class="text-amber-700">— uploads stay on this server until this is applied</span>
                    <?php endif; ?>
                </li>
                <?php $nxConsentReady = \ClinicFlow\Services\ConsentForms::isAvailable($pdo); ?>
                <li class="flex items-center gap-2">
                    <span class="material-symbols-outlined text-base <?= $nxConsentReady ? 'text-emerald-600' : 'text-amber-600' ?>"><?= $nxConsentReady ? 'check_circle' : 'error' ?></span>
                    <span class="text-on-surface">Patient consent forms</span>
                    <span class="text-outline font-mono text-[11px]">consent_forms, consent_records</span>
                    <?php if (!$nxConsentReady): ?>
                        <span class="text-amber-700">— consent forms cannot be used until this is applied</span>
                    <?php endif; ?>
                </li>
            </ul>
        </div>

        <details class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 shadow-xs p-4">
            <summary class="text-xs font-bold text-on-surface cursor-pointer">Applied changes (<?= count($nxApplied) ?>)</summary>
            <ul class="mt-3 space-y-1 font-mono text-[11px] text-outline max-h-64 overflow-y-auto">
                <?php foreach (array_reverse($nxApplied) as $version): ?>
                    <li><?= htmlspecialchars((string) $version) ?></li>
                <?php endforeach; ?>
            </ul>
        </details>
    </div>

    <div id="dev-panel-cloud" class="hidden space-y-4">
        <?php
        $nxCloudCfg = \ClinicFlow\Services\Cloud\CloudConfig::get();
        $nxCloudLabels = \ClinicFlow\Services\Cloud\Cloud::labels();
        $nxStoreReady = \ClinicFlow\Services\Cloud\FileStore::isReady($pdo);
        $nxCloudCounts = \ClinicFlow\Services\Cloud\FileStore::counts($pdo);
        $nxCloudWritable = \ClinicFlow\Services\Cloud\CloudConfig::isWritable();
        $nxRedirect = \ClinicFlow\Services\Cloud\CloudConfig::redirectUri($nxCloudCfg);
        $nxCsrf = htmlspecialchars(getCsrfToken());
        $nxCurlOk = function_exists('curl_init');

        $nxDriveFields = [
            'gdrive' => [
                'icon' => 'add_to_drive', 'tone' => 'amber',
                'blurb' => 'Create an OAuth client (type: Web application) in Google Cloud, enable the Drive API, and add the redirect address below.',
                'docs' => 'https://console.cloud.google.com/apis/credentials',
                'fields' => [
                    'client_id' => ['OAuth client ID', 'text', '1234567890-abc.apps.googleusercontent.com'],
                    'client_secret' => ['Client secret', 'secret', ''],
                ],
            ],
            'onedrive' => [
                'icon' => 'cloud_queue', 'tone' => 'sky',
                'blurb' => 'Register an application in Entra ID with the delegated permissions Files.ReadWrite and offline_access, and add the redirect address below.',
                'docs' => 'https://learn.microsoft.com/graph/auth-register-app-v2',
                'fields' => [
                    'client_id' => ['Application (client) ID', 'text', '00000000-0000-0000-0000-000000000000'],
                    'client_secret' => ['Client secret', 'secret', ''],
                    'tenant' => ['Directory (tenant) ID', 'text', 'common'],
                ],
            ],
            'dropbox' => [
                'icon' => 'inventory_2', 'tone' => 'blue',
                'blurb' => 'Create an app in the Dropbox developer console with the files.content.write and files.content.read scopes.',
                'docs' => 'https://www.dropbox.com/developers/apps',
                'fields' => [
                    'app_key' => ['App key', 'text', ''],
                    'app_secret' => ['App secret', 'secret', ''],
                ],
            ],
            'webdav' => [
                'icon' => 'dns', 'tone' => 'emerald',
                'blurb' => 'Nextcloud, ownCloud, Synology or any WebDAV server. Use an app password rather than the account password.',
                'docs' => '',
                'fields' => [
                    'url' => ['WebDAV address', 'text', 'https://cloud.example.com/remote.php/dav/files/username'],
                    'username' => ['Username', 'text', ''],
                    'password' => ['App password', 'secret', ''],
                ],
            ],
        ];
        ?>

        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
            <div>
                <h2 class="text-sm font-semibold text-on-surface">Document storage</h2>
                <p class="text-xs text-outline mt-0.5 max-w-3xl">
                    Where uploaded documents are kept. The default drive set here is used by every upload in the
                    application &mdash; the document centre, patient records and anywhere else a file is attached.
                </p>
            </div>
            <a href="uploads.php" class="text-xs font-medium text-primary hover:underline">Open the document centre</a>
        </div>

        <?php if (!$nxCurlOk): ?>
            <p class="text-xs text-red-800 bg-red-50 border border-red-200 rounded-xl px-3 py-2">
                PHP's curl extension is not installed, so this server cannot talk to any cloud drive. Documents will stay on this server.
            </p>
        <?php endif; ?>
        <?php if (!$nxStoreReady): ?>
            <p class="text-xs text-amber-900 bg-amber-50 border border-amber-200 rounded-xl px-3 py-2">
                A pending database change is needed before files can be tracked to a drive.
                <a href="developer.php?dev_tab=database" class="underline font-semibold">Apply it in Developer &rarr; Database</a>.
            </p>
        <?php endif; ?>
        <?php if (!$nxCloudWritable): ?>
            <p class="text-xs text-red-800 bg-red-50 border border-red-200 rounded-xl px-3 py-2">
                <code class="font-mono">config/<?= htmlspecialchars(basename(\ClinicFlow\Services\Cloud\CloudConfig::file())) ?></code>
                cannot be written. Make the <code class="font-mono">config</code> folder writable by the web server, or these settings will not save.
            </p>
        <?php endif; ?>

        <!-- Where new uploads go ------------------------------------------ -->
        <form action="actions/cloud_storage_settings.php" method="POST" class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 shadow-xs p-5 space-y-4">
            <input type="hidden" name="csrf_token" value="<?= $nxCsrf ?>">
            <input type="hidden" name="action" value="save">

            <div class="flex items-center justify-between gap-2">
                <h3 class="text-xs font-bold text-on-surface">Where new uploads go</h3>
                <?php if ($nxCloudCfg['provider'] !== 'local' && \ClinicFlow\Services\Cloud\CloudConfig::isConnected($nxCloudCfg['provider'], $nxCloudCfg)): ?>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">
                        Uploading to <?= htmlspecialchars($nxCloudLabels[$nxCloudCfg['provider']]) ?>
                    </span>
                <?php elseif ($nxCloudCfg['provider'] !== 'local'): ?>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-50 text-amber-700 border border-amber-200">Chosen, not connected</span>
                <?php else: ?>
                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-slate-100 text-slate-600 border border-slate-200">This server only</span>
                <?php endif; ?>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-3">
                <div>
                    <label class="block font-bold text-on-surface mb-1 text-xs" for="cl-provider">Default drive</label>
                    <select id="cl-provider" name="provider" class="w-full bg-surface-container-low px-3 py-2 rounded-xl border border-outline-variant/40 text-xs font-semibold">
                        <?php foreach ($nxCloudLabels as $key => $label):
                            $connected = $key === 'local' || \ClinicFlow\Services\Cloud\CloudConfig::isConnected($key, $nxCloudCfg); ?>
                            <option value="<?= $key ?>" <?= $nxCloudCfg['provider'] === $key ? 'selected' : '' ?>>
                                <?= htmlspecialchars($label) ?><?= $connected || $key === 'local' ? '' : ' — not connected' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <p class="text-[10px] text-outline mt-1">Every upload in the application goes here.</p>
                </div>
                <div>
                    <label class="block font-bold text-on-surface mb-1 text-xs" for="cl-mode">Keep a copy on this server</label>
                    <select id="cl-mode" name="mode" class="w-full bg-surface-container-low px-3 py-2 rounded-xl border border-outline-variant/40 text-xs font-semibold">
                        <option value="mirror" <?= $nxCloudCfg['mode'] === 'mirror' ? 'selected' : '' ?>>Yes — keep both copies</option>
                        <option value="cloud_only" <?= $nxCloudCfg['mode'] === 'cloud_only' ? 'selected' : '' ?>>No — remove it once the drive has the file</option>
                    </select>
                    <p class="text-[10px] text-outline mt-1">Keeping both means a file still opens when the drive is unreachable.</p>
                </div>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-3">
                <div>
                    <label class="block font-bold text-on-surface mb-1 text-xs" for="cl-folder">Folder on the drive</label>
                    <input id="cl-folder" type="text" name="folder" value="<?= htmlspecialchars($nxCloudCfg['folder']) ?>" maxlength="150"
                           class="w-full bg-surface-container-low px-3 py-2 rounded-xl border border-outline-variant/40 font-mono text-xs">
                    <p class="text-[10px] text-outline mt-1">
                        Files land in <span class="font-mono"><?= htmlspecialchars(implode('/', \ClinicFlow\Services\Cloud\FileStore::remoteSegments($nxCloudCfg))) ?></span>
                    </p>
                </div>
                <div class="flex flex-col justify-center gap-2 pt-4">
                    <label class="inline-flex items-center gap-2 text-xs text-on-surface cursor-pointer">
                        <input type="checkbox" name="by_clinic" <?= !empty($nxCloudCfg['by_clinic']) ? 'checked' : '' ?> class="w-4 h-4 rounded border-outline-variant">
                        <span>A sub-folder for each clinic</span>
                    </label>
                    <label class="inline-flex items-center gap-2 text-xs text-on-surface cursor-pointer">
                        <input type="checkbox" name="by_patient" <?= !empty($nxCloudCfg['by_patient']) ? 'checked' : '' ?> class="w-4 h-4 rounded border-outline-variant">
                        <span>A sub-folder for each patient</span>
                    </label>
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-between gap-2 pt-3 border-t border-outline-variant/20">
                <div class="text-[11px] text-outline">
                    <?= number_format($nxCloudCounts['synced'] ?? 0) ?> on the drive &middot;
                    <span class="<?= ($nxCloudCounts['failed'] ?? 0) ? 'text-amber-700 font-semibold' : '' ?>"><?= number_format($nxCloudCounts['failed'] ?? 0) ?> failed</span> &middot;
                    <?= number_format($nxCloudCounts['none'] ?? 0) ?> on this server only
                </div>
                <button type="submit" class="px-5 py-2 bg-primary text-white text-xs font-semibold rounded-xl hover:bg-primary/90 transition flex items-center gap-1.5">
                    <span class="material-symbols-outlined text-base">save</span>
                    <span>Save</span>
                </button>
            </div>
        </form>

        <!-- Catching up ---------------------------------------------------- -->
        <?php if (\ClinicFlow\Services\Cloud\FileStore::cloudActive($nxCloudCfg) && (($nxCloudCounts['failed'] ?? 0) + ($nxCloudCounts['none'] ?? 0)) > 0): ?>
            <div class="bg-amber-50 border border-amber-200 rounded-2xl p-4 flex flex-wrap items-center gap-3">
                <span class="material-symbols-outlined text-amber-700">cloud_sync</span>
                <p class="text-xs text-amber-900 flex-1 min-w-[14rem]">
                    <?= number_format(($nxCloudCounts['failed'] ?? 0) + ($nxCloudCounts['none'] ?? 0)) ?> file<?= (($nxCloudCounts['failed'] ?? 0) + ($nxCloudCounts['none'] ?? 0)) === 1 ? '' : 's' ?>
                    are still only on this server. They are copied 25 at a time.
                </p>
                <?php if (($nxCloudCounts['failed'] ?? 0) > 0): ?>
                    <form action="actions/cloud_storage_settings.php" method="POST" class="inline">
                        <input type="hidden" name="csrf_token" value="<?= $nxCsrf ?>">
                        <input type="hidden" name="action" value="retry">
                        <button type="submit" class="px-3 py-1.5 bg-white border border-amber-300 text-amber-900 rounded-xl text-xs font-semibold hover:bg-amber-100">Retry the failures</button>
                    </form>
                <?php endif; ?>
                <?php if (($nxCloudCounts['none'] ?? 0) > 0): ?>
                    <form action="actions/cloud_storage_settings.php" method="POST" class="inline">
                        <input type="hidden" name="csrf_token" value="<?= $nxCsrf ?>">
                        <input type="hidden" name="action" value="backfill">
                        <button type="submit" class="px-3 py-1.5 bg-amber-600 text-white rounded-xl text-xs font-semibold hover:bg-amber-700">Copy the older files</button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <!-- The drives ------------------------------------------------------ -->
        <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 shadow-xs p-4 flex flex-wrap items-center gap-3">
            <span class="w-10 h-10 rounded-xl bg-emerald-50 text-emerald-700 flex items-center justify-center shrink-0">
                <span class="material-symbols-outlined">dns</span>
            </span>
            <div class="min-w-0 flex-1">
                <h3 class="text-xs font-bold text-on-surface">This server</h3>
                <p class="text-[11px] text-outline mt-0.5">
                    <?= htmlspecialchars($uploadService->getStorageUsage()['formatted_used'] ?? '0 B') ?>
                    of <?= htmlspecialchars($uploadService->getStorageUsage()['formatted_limit'] ?? '') ?> used
                </p>
            </div>
            <span class="text-[11px] text-outline">Always available &middot; no credentials needed</span>
        </div>

        <?php foreach ($nxDriveFields as $driveKey => $drive):
            $section = $nxCloudCfg[$driveKey] ?? [];
            $connected = \ClinicFlow\Services\Cloud\CloudConfig::isConnected($driveKey, $nxCloudCfg);
            $isDefault = $nxCloudCfg['provider'] === $driveKey;
            $hasCreds = false;
            foreach ($drive['fields'] as $fieldKey => [$lbl, $type, $ph]) {
                if (trim((string) ($section[$fieldKey] ?? '')) !== '') { $hasCreds = true; break; }
            } ?>
            <div class="bg-surface-container-lowest rounded-2xl border <?= $isDefault ? 'border-primary/40' : 'border-outline-variant/30' ?> shadow-xs overflow-hidden" data-drive="<?= $driveKey ?>">
                <div class="p-4 flex flex-wrap items-center gap-3">
                    <span class="w-10 h-10 rounded-xl bg-<?= $drive['tone'] ?>-50 text-<?= $drive['tone'] ?>-700 flex items-center justify-center shrink-0">
                        <span class="material-symbols-outlined"><?= $drive['icon'] ?></span>
                    </span>
                    <div class="min-w-0 flex-1">
                        <div class="flex items-center gap-2 flex-wrap">
                            <h3 class="text-xs font-bold text-on-surface"><?= htmlspecialchars($nxCloudLabels[$driveKey]) ?></h3>
                            <?php if ($connected): ?>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-700 border border-emerald-200">Connected</span>
                            <?php elseif ($hasCreds): ?>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-50 text-amber-700 border border-amber-200">Needs sign-in</span>
                            <?php else: ?>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-slate-100 text-slate-600 border border-slate-200">Not set up</span>
                            <?php endif; ?>
                            <?php if ($isDefault): ?>
                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-primary/10 text-primary border border-primary/30">Default drive</span>
                            <?php endif; ?>
                        </div>
                        <p class="text-[11px] text-outline mt-0.5">
                            <?php if ($connected && ($section['account'] ?? '') !== ''): ?>
                                <?= htmlspecialchars((string) $section['account']) ?>
                                <?php if (($section['connected_at'] ?? '') !== ''): ?>
                                    &middot; connected <?= htmlspecialchars(nxDate((string) $section['connected_at'])) ?>
                                <?php endif; ?>
                            <?php else: ?>
                                <?= htmlspecialchars($drive['blurb']) ?>
                            <?php endif; ?>
                        </p>
                    </div>
                    <div class="flex items-center gap-2">
                        <button type="button" data-on-click="testDrive('<?= $driveKey ?>')" id="drive-test-btn-<?= $driveKey ?>"
                                class="px-3 py-1.5 bg-surface-container border border-outline-variant/40 text-on-surface rounded-xl text-xs font-semibold hover:bg-surface-container-high transition flex items-center gap-1.5"
                                <?= $hasCreds ? '' : 'disabled' ?>>
                            <span class="material-symbols-outlined text-base">network_check</span>
                            <span>Test</span>
                        </button>
                        <?php if ($driveKey !== 'webdav'): ?>
                            <form action="actions/cloud_storage_settings.php" method="POST" class="inline">
                                <input type="hidden" name="csrf_token" value="<?= $nxCsrf ?>">
                                <input type="hidden" name="action" value="connect">
                                <input type="hidden" name="drive" value="<?= $driveKey ?>">
                                <button type="submit" class="px-3 py-1.5 <?= $connected ? 'bg-surface-container border border-outline-variant/40 text-on-surface' : 'bg-primary text-white' ?> rounded-xl text-xs font-semibold transition flex items-center gap-1.5" <?= $hasCreds ? '' : 'disabled' ?>>
                                    <span class="material-symbols-outlined text-base">link</span>
                                    <span><?= $connected ? 'Reconnect' : 'Connect' ?></span>
                                </button>
                            </form>
                        <?php endif; ?>
                        <?php if ($connected): ?>
                            <form action="actions/cloud_storage_settings.php" method="POST" class="inline"
                                  data-nx-confirm="Disconnect <?= htmlspecialchars($nxCloudLabels[$driveKey], ENT_QUOTES) ?>? New uploads will stay on this server until another drive is connected. Documents already there are untouched.">
                                <input type="hidden" name="csrf_token" value="<?= $nxCsrf ?>">
                                <input type="hidden" name="action" value="disconnect">
                                <input type="hidden" name="drive" value="<?= $driveKey ?>">
                                <button type="submit" class="nx-icon-btn hover:text-red-600" title="Disconnect">
                                    <span class="material-symbols-outlined text-[20px]">link_off</span>
                                </button>
                            </form>
                        <?php endif; ?>
                        <button type="button" data-on-click="toggleDrive('<?= $driveKey ?>')" id="drive-toggle-<?= $driveKey ?>"
                                class="nx-icon-btn" aria-expanded="false" aria-controls="drive-body-<?= $driveKey ?>" title="Credentials">
                            <span class="material-symbols-outlined text-[20px]">tune</span>
                        </button>
                    </div>
                </div>

                <pre id="drive-test-out-<?= $driveKey ?>" class="hidden mx-4 mb-4 p-3 bg-slate-900 text-slate-100 rounded-xl text-[11px] leading-relaxed overflow-x-auto max-h-56"></pre>

                <div id="drive-body-<?= $driveKey ?>" class="hidden border-t border-outline-variant/20 bg-surface-container-low/50 p-4">
                    <p class="text-[11px] text-outline mb-3">
                        <?= htmlspecialchars($drive['blurb']) ?>
                        <?php if ($drive['docs'] !== ''): ?>
                            <a href="<?= htmlspecialchars($drive['docs']) ?>" target="_blank" rel="noopener noreferrer" class="text-primary hover:underline">Open the console</a>
                        <?php endif; ?>
                    </p>
                    <?php if ($driveKey !== 'webdav'): ?>
                        <div class="mb-3 p-2.5 rounded-xl bg-surface-container border border-outline-variant/30">
                            <div class="text-[10px] uppercase tracking-wide text-outline mb-1">Redirect address to register</div>
                            <code class="text-[11px] font-mono text-on-surface break-all"><?= htmlspecialchars($nxRedirect) ?></code>
                        </div>
                    <?php endif; ?>
                    <form action="actions/cloud_storage_settings.php" method="POST" class="space-y-3">
                        <input type="hidden" name="csrf_token" value="<?= $nxCsrf ?>">
                        <input type="hidden" name="action" value="credentials">
                        <input type="hidden" name="drive" value="<?= $driveKey ?>">
                        <div class="grid grid-cols-1 md:grid-cols-3 gap-3 text-xs">
                            <?php foreach ($drive['fields'] as $fieldKey => [$label, $type, $placeholder]):
                                $stored = trim((string) ($section[$fieldKey] ?? ''));
                                $isSecret = $type === 'secret'; ?>
                                <div>
                                    <label class="block font-bold text-on-surface mb-1" for="cl-<?= $driveKey ?>-<?= $fieldKey ?>"><?= htmlspecialchars($label) ?></label>
                                    <input id="cl-<?= $driveKey ?>-<?= $fieldKey ?>" type="<?= $isSecret ? 'password' : 'text' ?>"
                                           name="<?= $fieldKey ?>" autocomplete="off" spellcheck="false"
                                           value="<?= $isSecret ? '' : htmlspecialchars($stored) ?>"
                                           placeholder="<?= $isSecret && $stored !== '' ? '••••••••' : htmlspecialchars($placeholder) ?>"
                                           class="w-full bg-surface-container-low px-3 py-2 rounded-xl border border-outline-variant/40 font-mono text-xs">
                                    <?php if ($isSecret && $stored !== ''): ?>
                                        <p class="text-[10px] text-emerald-700 mt-1">Stored — leave blank to keep it.</p>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="flex items-center justify-end gap-2 pt-3 border-t border-outline-variant/20">
                            <button type="button" data-on-click="toggleDrive('<?= $driveKey ?>')" class="px-4 py-2 bg-surface-container rounded-xl text-xs font-semibold text-on-surface">Close</button>
                            <button type="submit" class="px-5 py-2 bg-primary text-white text-xs font-semibold rounded-xl hover:bg-primary/90 transition flex items-center gap-1.5">
                                <span class="material-symbols-outlined text-base">save</span>
                                <span>Save credentials</span>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        <?php endforeach; ?>
    </div> <!-- End dev-panel-cloud -->

    <!-- Redis Cache & Sessions Diagnostics Panel -->
    <div id="dev-panel-redis" class="hidden space-y-6">
        <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-6 shadow-xs space-y-6">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-outline-variant/20 pb-4">
                <div>
                    <h2 class="text-xs font-bold text-primary uppercase tracking-wider flex items-center gap-2">
                        <span class="material-symbols-outlined text-base">memory</span>
                        <span>Redis High-Performance Cache & Session Management Status</span>
                    </h2>
                    <p class="text-xs text-outline font-medium mt-0.5">Live memory diagnostics, latency benchmark, active sessions, and key metrics</p>
                </div>

                <div class="flex items-center gap-2">
                    <button type="button" data-on-click="fetchRedisDiagnostics()" class="px-3 py-1.5 bg-slate-100 hover:bg-slate-200 text-slate-800 text-xs font-bold rounded-xl transition flex items-center gap-1">
                        <span class="material-symbols-outlined text-sm">refresh</span>
                        <span>Refresh Metrics</span>
                    </button>
                    <button type="button" data-on-click="testRedisPing()" class="px-3.5 py-1.5 bg-primary text-white text-xs font-bold rounded-xl hover:bg-primary/90 transition shadow-xs flex items-center gap-1">
                        <span class="material-symbols-outlined text-sm">speed</span>
                        <span>Test Latency (Benchmark)</span>
                    </button>
                </div>
            </div>

            <!-- Top Metric Cards Grid -->
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <!-- Card 1: Connection Status -->
                <div class="p-4 rounded-2xl bg-surface-container-low border border-outline-variant/30 space-y-1">
                    <p class="text-[11px] font-bold text-outline uppercase tracking-wider">Connection Status</p>
                    <div id="redis-card-status" class="text-sm font-bold flex items-center gap-2 mt-1">
                        <span class="w-2.5 h-2.5 rounded-full bg-slate-400"></span>
                        <span class="text-slate-600">Checking connection...</span>
                    </div>
                    <p id="redis-card-scheme" class="text-[10px] text-slate-500 font-mono mt-0.5">Scheme: unix socket</p>
                    <p id="redis-card-reason" class="text-[11px] text-slate-600 mt-1 leading-snug"></p>
                </div>

                <!-- Card 2: Server Memory & Version -->
                <div class="p-4 rounded-2xl bg-surface-container-low border border-outline-variant/30 space-y-1">
                    <p class="text-[11px] font-bold text-outline uppercase tracking-wider">Redis Memory & Engine</p>
                    <div id="redis-card-memory" class="text-sm font-bold text-on-surface mt-1">--</div>
                    <p id="redis-card-version" class="text-[10px] text-slate-500 font-mono mt-0.5">Version: --</p>
                </div>

                <!-- Card 3: Active Cache Keys -->
                <div class="p-4 rounded-2xl bg-surface-container-low border border-outline-variant/30 space-y-1">
                    <p class="text-[11px] font-bold text-outline uppercase tracking-wider">Cached App Objects</p>
                    <div id="redis-card-keys" class="text-xl font-bold text-primary mt-1">0</div>
                    <p data-redis-prefix="*" class="text-[10px] text-slate-500 font-mono mt-0.5">Prefix: nuvis:*</p>
                </div>

                <!-- Card 4: Active Sessions -->
                <div class="p-4 rounded-2xl bg-surface-container-low border border-outline-variant/30 space-y-1">
                    <p class="text-[11px] font-bold text-outline uppercase tracking-wider">Redis Active Sessions</p>
                    <div id="redis-card-sessions" class="text-xl font-bold text-emerald-600 mt-1">0</div>
                    <p data-redis-prefix="sess:*" class="text-[10px] text-slate-500 font-mono mt-0.5">Prefix: nuvis:sess:*</p>
                </div>
            </div>

            <!-- Benchmark Console / Notification Card -->
            <div id="redis-benchmark-result" class="hidden p-4 rounded-2xl bg-blue-50 border border-blue-200 text-xs font-mono text-blue-900 space-y-1">
                <div class="font-bold text-blue-900 flex items-center gap-1">
                    <span class="material-symbols-outlined text-base text-blue-700">timer</span>
                    <span>Latency Benchmark Results:</span>
                </div>
                <div id="redis-benchmark-text"></div>
            </div>

            <!-- A2 Hosting Socket & Daemon Controls -->
            <div class="p-4 rounded-2xl bg-surface-container-low border border-outline-variant/30 space-y-3 text-xs">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    <div>
                        <h3 class="font-bold text-on-surface text-xs flex items-center gap-1.5">
                            <span class="material-symbols-outlined text-base text-amber-600">extension</span>
                            <span>A2 Hosting Turbo Max Redis Daemon Initialization</span>
                        </h3>
                        <p class="text-[11px] text-slate-500 mt-0.5">
                            Socket Path: <code id="redis-socket-path-display" class="bg-white px-1.5 py-0.5 rounded font-mono border border-slate-200 text-slate-800">looking…</code>
                        </p>
                    </div>

                    <div class="flex gap-2">
                        <button type="button" data-on-click="triggerStartRedisDaemon()" class="px-4 py-2 bg-amber-700 hover:bg-amber-800 text-white font-bold text-xs rounded-xl transition flex items-center gap-1 shadow-xs">
                            <span class="material-symbols-outlined text-sm">power_settings_new</span>
                            <span>Start A2 Hosting Redis Daemon (~/.redis.on)</span>
                        </button>
                        <button type="button" data-on-click="flushRedisCache()" class="px-4 py-2 bg-rose-600 hover:bg-rose-700 text-white font-bold text-xs rounded-xl transition flex items-center gap-1 shadow-xs">
                            <span class="material-symbols-outlined text-sm">cleaning_services</span>
                            <span>Clear cache (keeps sign-ins)</span>
                        </button>
                    </div>
                </div>
            </div>

            <!-- Sample Cached Keys List -->
            <div class="space-y-3">
                <h3 class="text-xs font-bold text-slate-800 uppercase tracking-wider">Sample Cached Keys & Time To Live (TTL)</h3>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-xs border border-outline-variant/30 rounded-xl overflow-hidden">
                        <thead class="bg-surface-container text-outline uppercase font-semibold text-[10px]">
                            <tr>
                                <th class="py-2.5 px-3">Cache Key Name</th>
                                <th class="py-2.5 px-3">Full Redis Key</th>
                                <th class="py-2.5 px-3 text-right">TTL (Time to Live)</th>
                            </tr>
                        </thead>
                        <tbody id="redis-keys-table-body" class="divide-y divide-outline-variant/20 font-mono text-[11px]">
                            <tr>
                                <td colspan="3" class="py-6 text-center text-slate-400 font-sans italic">Loading cached keys...</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div> <!-- End dev-panel-redis -->

    <!-- 3. Developer Error Logger Module -->
    <div id="dev-panel-logs" class="hidden space-y-6">
    <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-6 shadow-xs space-y-5">
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-outline-variant/20 pb-3">
            <div>
                <h2 class="text-xs font-bold text-rose-700 uppercase tracking-wider flex items-center gap-2">
                    <span class="material-symbols-outlined text-base">bug_report</span>
                    <span>Developer PHP & JS Error Logger & Diagnostics</span>
                </h2>
                <p class="text-xs text-outline font-medium mt-0.5">Captures uncaught JavaScript errors, promise rejections, PHP exceptions, and runtime errors in real-time.</p>
            </div>

            <div class="flex items-center gap-2 flex-wrap">
                <select id="dev-log-type-filter" data-on-change="fetchDeveloperErrorLogs()" class="bg-surface-container-low px-3 py-1.5 rounded-xl border border-outline-variant/40 font-bold text-xs">
                    <option value="">All Errors (PHP & JS & Audit)</option>
                    <option value="PHP">PHP Server Errors</option>
                    <option value="JS">JavaScript Browser Errors</option>
                    <option value="AUDIT">Audit Activity Logs</option>
                </select>

                <button type="button" data-on-click="fetchDeveloperErrorLogs()" class="px-3 py-1.5 bg-slate-100 hover:bg-slate-200 text-slate-800 text-xs font-bold rounded-xl transition flex items-center gap-1">
                    <span class="material-symbols-outlined text-sm">refresh</span>
                    <span>Refresh Logs</span>
                </button>
                <button type="button" data-on-click="clearDeveloperErrorLogs()" class="px-3 py-1.5 bg-rose-100 hover:bg-rose-200 text-rose-800 text-xs font-bold rounded-xl transition flex items-center gap-1">
                    <span class="material-symbols-outlined text-sm">delete_sweep</span>
                    <span>Clear Logs</span>
                </button>
            </div>
        </div>

        <div>
            <div id="developer-error-console" class="font-mono text-xs bg-slate-950 text-slate-200 p-4 rounded-xl border border-slate-800 min-h-[300px] max-h-[500px] overflow-y-auto leading-relaxed space-y-2 shadow-inner">
                <p class="text-slate-500 italic">Initializing developer error logger...</p>
            </div>
        </div>
    </div>
    </div> <!-- End dev-panel-logs -->

    <!-- 4. App Integrations & Webhooks Module -->
    <div id="dev-panel-integrations" class="hidden space-y-6">
        <?php
        $webhookSubscriptions = [];
        $apiIntegrations = [];
        try {
            $webhookService = \ClinicFlow\Shared\Container::getInstance()->get(\ClinicFlow\Services\WebhookService::class);
            $webhookSubscriptions = $webhookService->getSubscriptions();
            $apiStmt = $pdo->prepare("SELECT * FROM app_integrations WHERE tenant_id = ? ORDER BY created_at DESC");
            $apiStmt->execute([$currentTenantId]);
            $apiIntegrations = $apiStmt->fetchAll();
        } catch (\Throwable $e) {}
        ?>
        <!-- Section 1: Webhook Subscriptions -->
        <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-6 shadow-xs space-y-6">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-outline-variant/20 pb-4">
                <div>
                    <h2 class="text-xs font-bold text-primary uppercase tracking-wider flex items-center gap-2">
                        <span class="material-symbols-outlined text-base">webhook</span>
                        <span>Third-Party Application Webhook Subscriptions</span>
                    </h2>
                    <p class="text-xs text-outline font-medium mt-0.5">Subscribe external laboratory, billing, insurance, or pharmacy systems to real-time clinic events.</p>
                </div>

                <button type="button" data-on-click="openWebhookModal()" class="px-4 py-2 bg-primary text-white text-xs font-bold rounded-xl hover:bg-primary/90 transition shadow-xs flex items-center gap-1.5 shrink-0">
                    <span class="material-symbols-outlined text-base">add_link</span>
                    <span>New Webhook Subscription</span>
                </button>
            </div>

            <!-- Webhooks Table -->
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs border border-outline-variant/30 rounded-xl overflow-hidden">
                    <thead class="bg-surface-container text-outline uppercase font-semibold text-[10px]">
                        <tr>
                            <th class="py-3 px-4">Application Name</th>
                            <th class="py-3 px-4">Event Trigger</th>
                            <th class="py-3 px-4">Target Webhook URL</th>
                            <th class="py-3 px-4">Secret Token</th>
                            <th class="py-3 px-4">Status</th>
                            <th class="py-3 px-4 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-outline-variant/20 font-medium">
                        <?php if (empty($webhookSubscriptions)): ?>
                            <tr>
                                <td colspan="6" class="py-8 text-center text-slate-400 italic">No webhook subscriptions registered for tenant <code class="font-mono text-primary font-bold"><?= htmlspecialchars($currentTenantId) ?></code>.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($webhookSubscriptions as $sub): ?>
                                <tr class="hover:bg-surface-container-low/50 transition">
                                    <td class="py-3 px-4 font-bold text-on-surface"><?= htmlspecialchars($sub['app_name']) ?></td>
                                    <td class="py-3 px-4 font-mono text-[11px] text-primary">
                                        <span class="px-2 py-0.5 rounded bg-primary/10 text-primary font-bold text-[10px]"><?= htmlspecialchars($sub['event_type']) ?></span>
                                    </td>
                                    <td class="py-3 px-4 font-mono text-[11px] text-slate-600 max-w-xs truncate" title="<?= htmlspecialchars($sub['target_url']) ?>">
                                        <?= htmlspecialchars($sub['target_url']) ?>
                                    </td>
                                    <td class="py-3 px-4 font-mono text-[11px] text-slate-500">
                                        <?= htmlspecialchars(substr($sub['secret_token'] ?? '••••••••', 0, 8)) ?>...
                                    </td>
                                    <td class="py-3 px-4">
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-800">Active</span>
                                    </td>
                                    <td class="py-3 px-4 text-right">
                                        <div class="inline-flex items-center gap-2">
                                            <button type="button" data-on-click="testWebhookEndpoint('<?= htmlspecialchars($sub['target_url']) ?>', '<?= htmlspecialchars($sub['event_type']) ?>')" class="px-2.5 py-1 bg-blue-50 text-blue-700 hover:bg-blue-100 rounded-lg text-xs font-semibold transition flex items-center gap-1">
                                                <span class="material-symbols-outlined text-sm">send</span>
                                                <span>Test Dispatch</span>
                                            </button>
                                            <button type="button" data-on-click="deleteWebhookSubscription('<?= htmlspecialchars($sub['id']) ?>')" class="p-1 text-rose-600 hover:bg-rose-50 rounded-lg transition" title="Delete Webhook">
                                                <span class="material-symbols-outlined text-base">delete</span>
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Section 3: REST API Endpoint Reference & Interactive Explorer -->
        <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-6 shadow-xs space-y-6">
            <div class="border-b border-outline-variant/20 pb-4">
                <h2 class="text-xs font-bold text-primary uppercase tracking-wider flex items-center gap-2">
                    <span class="material-symbols-outlined text-base">code_off</span>
                    <span>REST API Endpoint Reference & Integration Directory</span>
                </h2>
                <p class="text-xs text-outline font-medium mt-0.5">Explore standard endpoints provided for external client integration, electronic health records (EHR), and lab automation.</p>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 text-xs">
                <!-- Endpoint 1 -->
                <div class="p-4 rounded-xl bg-surface-container-low border border-outline-variant/30 space-y-2">
                    <div class="flex items-center justify-between">
                        <span class="px-2 py-0.5 rounded bg-emerald-100 text-emerald-800 font-mono font-bold text-[10px]">GET</span>
                        <span class="font-mono text-[10px] text-slate-500">JSON API</span>
                    </div>
                    <code class="block font-mono font-bold text-primary text-[11px]">/actions/load_more_activities.php</code>
                    <p class="text-slate-600 text-[11px]">Retrieves paginated clinic activity feed and system log events scoped to the active tenant.</p>
                </div>

                <!-- Endpoint 2 -->
                <div class="p-4 rounded-xl bg-surface-container-low border border-outline-variant/30 space-y-2">
                    <div class="flex items-center justify-between">
                        <span class="px-2 py-0.5 rounded bg-blue-100 text-blue-800 font-mono font-bold text-[10px]">SSE</span>
                        <span class="font-mono text-[10px] text-slate-500">Real-time Stream</span>
                    </div>
                    <code class="block font-mono font-bold text-primary text-[11px]">/api/notifications/stream.php</code>
                    <p class="text-slate-600 text-[11px]">Server-Sent Events (SSE) stream pushing instant alerts for newly registered patients and scheduled appointments.</p>
                </div>

                <!-- Endpoint 3 -->
                <div class="p-4 rounded-xl bg-surface-container-low border border-outline-variant/30 space-y-2">
                    <div class="flex items-center justify-between">
                        <span class="px-2 py-0.5 rounded bg-amber-100 text-amber-800 font-mono font-bold text-[10px]">POST</span>
                        <span class="font-mono text-[10px] text-slate-500">JSON Endpoint</span>
                    </div>
                    <code class="block font-mono font-bold text-primary text-[11px]">/actions/log_js_error.php</code>
                    <p class="text-slate-600 text-[11px]">Submits client-side JavaScript runtime errors and promise rejections for central developer diagnostics.</p>
                </div>

                <!-- Endpoint 4 -->
                <div class="p-4 rounded-xl bg-surface-container-low border border-outline-variant/30 space-y-2">
                    <div class="flex items-center justify-between">
                        <span class="px-2 py-0.5 rounded bg-purple-100 text-purple-800 font-mono font-bold text-[10px]">POST</span>
                        <span class="font-mono text-[10px] text-slate-500">Webhooks API</span>
                    </div>
                    <code class="block font-mono font-bold text-primary text-[11px]">/actions/integration_actions.php</code>
                    <p class="text-slate-600 text-[11px]">Manages webhook subscriptions, test payload dispatches, and external client API key generation.</p>
                </div>
            </div>
        </div>

        <!-- Section 2: External API Access Keys -->
        <div class="bg-surface-container-lowest rounded-2xl border border-outline-variant/30 p-6 shadow-xs space-y-6">
            <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-outline-variant/20 pb-4">
                <div>
                    <h2 class="text-xs font-bold text-primary uppercase tracking-wider flex items-center gap-2">
                        <span class="material-symbols-outlined text-base">vpn_key</span>
                        <span>External API Access Keys & EHR Integration Credentials</span>
                    </h2>
                    <p class="text-xs text-outline font-medium mt-0.5">Generate scoped API keys for external medical applications, REST APIs, or FHIR data pipelines.</p>
                </div>

                <button type="button" data-on-click="generateApiKeyPrompt()" class="px-4 py-2 bg-emerald-700 text-white text-xs font-bold rounded-xl hover:bg-emerald-800 transition shadow-xs flex items-center gap-1.5 shrink-0">
                    <span class="material-symbols-outlined text-base">key_visualizer</span>
                    <span>Generate API Key</span>
                </button>
            </div>

            <!-- API Keys Table -->
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs border border-outline-variant/30 rounded-xl overflow-hidden">
                    <thead class="bg-surface-container text-outline uppercase font-semibold text-[10px]">
                        <tr>
                            <th class="py-3 px-4">Integrated Client Application</th>
                            <th class="py-3 px-4">API Key Token</th>
                            <th class="py-3 px-4">Permissions</th>
                            <th class="py-3 px-4">Created Date</th>
                            <th class="py-3 px-4 text-right">Revoke Action</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-outline-variant/20 font-medium">
                        <?php if (empty($apiIntegrations)): ?>
                            <tr>
                                <td colspan="5" class="py-8 text-center text-slate-400 italic">No external API access keys issued for tenant <code class="font-mono text-primary font-bold"><?= htmlspecialchars($currentTenantId) ?></code>.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($apiIntegrations as $keyRow): ?>
                                <tr class="hover:bg-surface-container-low/50 transition">
                                    <td class="py-3 px-4 font-bold text-on-surface"><?= htmlspecialchars($keyRow['app_name']) ?></td>
                                    <td class="py-3 px-4 font-mono text-[11px] text-slate-700">
                                        <?= htmlspecialchars(substr($keyRow['api_key'], 0, 12)) ?>...<?= htmlspecialchars(substr($keyRow['api_key'], -4)) ?>
                                    </td>
                                    <td class="py-3 px-4 font-mono text-[11px] text-primary">
                                        <span class="px-2 py-0.5 rounded bg-surface-container-high text-on-surface font-semibold text-[10px]"><?= htmlspecialchars($keyRow['permissions'] ?? 'read,write') ?></span>
                                    </td>
                                    <td class="py-3 px-4 font-mono text-[11px] text-slate-500">
                                        <?= htmlspecialchars($keyRow['created_at']) ?>
                                    </td>
                                    <td class="py-3 px-4 text-right">
                                        <button type="button" data-on-click="revokeApiKey('<?= htmlspecialchars($keyRow['id']) ?>', '<?= htmlspecialchars(addslashes($keyRow['app_name'])) ?>')" class="px-2.5 py-1 bg-rose-50 text-rose-700 hover:bg-rose-100 rounded-lg text-xs font-semibold transition flex items-center gap-1 ml-auto">
                                            <span class="material-symbols-outlined text-sm">block</span>
                                            <span>Revoke Key</span>
                                        </button>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div> <!-- End dev-panel-integrations -->

<!-- Modal: New Webhook Subscription -->
<div id="webhookModal" class="fixed inset-0 z-50 hidden bg-slate-900/60 backdrop-blur-xs flex items-center justify-center p-4 overflow-y-auto">
    <div class="bg-white rounded-3xl max-w-lg w-full shadow-2xl border border-slate-200 overflow-hidden my-8">
        <div class="px-6 py-4 bg-slate-900 text-white flex items-center justify-between">
            <h3 class="font-bold text-sm flex items-center gap-2">
                <span class="material-symbols-outlined text-primary text-base">webhook</span>
                <span>Configure Webhook Subscription</span>
            </h3>
            <button type="button" data-on-click="closeWebhookModal()" class="text-slate-400 hover:text-white text-lg">
                <span class="material-symbols-outlined">close</span>
            </button>
        </div>

        <form id="webhookForm" data-on-submit="submitWebhookForm(event)" class="p-6 space-y-4 text-xs">
            <div>
                <label class="block font-bold text-slate-700 mb-1">Integrating Application Name <span class="text-red-500">*</span></label>
                <input type="text" name="app_name" required placeholder="e.g. Suva Central Lab System" class="w-full bg-slate-50 px-3 py-2 rounded-xl border border-slate-300 font-bold">
            </div>

            <div>
                <label class="block font-bold text-slate-700 mb-1">Event Trigger <span class="text-red-500">*</span></label>
                <select name="event_type" required class="w-full bg-slate-50 px-3 py-2 rounded-xl border border-slate-300 font-bold text-primary">
                    <option value="PATIENT_REGISTERED">PATIENT_REGISTERED (New Patient Created)</option>
                    <option value="APPOINTMENT_BOOKED">APPOINTMENT_BOOKED (New Appointment Scheduled)</option>
                    <option value="ENCOUNTER_FINALIZED">ENCOUNTER_FINALIZED (Clinical Visit Finalized)</option>
                    <option value="INVOICE_CREATED">INVOICE_CREATED (invoice issued)</option>
                    <option value="LAB_ORDER_SUBMITTED">LAB_ORDER_SUBMITTED (Laboratory Requisition Created)</option>
                    <option value="*">* (All System Events)</option>
                </select>
            </div>

            <div>
                <label class="block font-bold text-slate-700 mb-1">Target Webhook HTTPS Endpoint URL <span class="text-red-500">*</span></label>
                <input type="url" name="target_url" required placeholder="https://api.partnerapp.com/webhooks/clinicflow" class="w-full bg-slate-50 px-3 py-2 rounded-xl border border-slate-300 font-mono text-xs">
            </div>

            <div>
                <label class="block font-bold text-slate-700 mb-1">HMAC Signature Secret Token (Optional)</label>
                <input type="text" name="secret_token" placeholder="Leave blank to auto-generate secret" class="w-full bg-slate-50 px-3 py-2 rounded-xl border border-slate-300 font-mono text-xs">
            </div>

            <div class="flex items-center justify-between pt-3 border-t border-slate-200">
                <button type="button" data-on-click="closeWebhookModal()" class="px-4 py-2 bg-slate-200 text-slate-700 font-semibold rounded-xl hover:bg-slate-300 transition">
                    Cancel
                </button>
                <button type="submit" class="px-5 py-2 bg-primary text-white font-bold rounded-xl hover:bg-primary/90 transition shadow-sm flex items-center gap-1.5">
                    <span class="material-symbols-outlined text-sm">save</span>
                    <span>Save Webhook</span>
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Modal: Add/Edit Clinic Tenant -->
<div id="tenantModal" class="fixed inset-0 z-50 hidden bg-slate-900/60 backdrop-blur-xs flex items-center justify-center p-4 overflow-y-auto">
    <div class="bg-white rounded-3xl max-w-xl w-full shadow-2xl border border-slate-200 overflow-hidden my-8">
        <div class="px-6 py-4 bg-slate-900 text-white flex items-center justify-between">
            <h3 class="font-bold text-sm flex items-center gap-2">
                <span class="material-symbols-outlined text-primary text-base">apartment</span>
                <span>Clinic Tenant Profile</span>
            </h3>
            <button type="button" data-on-click="closeTenantModal()" class="text-slate-400 hover:text-white text-lg">
                <span class="material-symbols-outlined">close</span>
            </button>
        </div>

        <form action="actions/tenant_actions.php" method="POST" class="p-6 space-y-4 text-xs">
            <input type="hidden" name="csrf_token" value="<?= getCsrfToken() ?>">
            <input type="hidden" name="action" value="save_tenant">

            <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                <div class="md:col-span-2">
                    <label class="block font-bold text-slate-700 mb-1">Clinic / Practice Name <span class="text-red-500">*</span></label>
                    <input type="text" name="name" required placeholder="e.g. Lautoka Specialist Clinic" class="w-full bg-slate-50 px-3 py-2 rounded-xl border border-slate-300 font-bold">
                </div>

                <div>
                    <label class="block font-bold text-slate-700 mb-1">Unique Tenant ID <span class="text-red-500">*</span></label>
                    <input type="text" name="tenant_id" required placeholder="e.g. clinic-lautoka-01" class="w-full bg-slate-50 px-3 py-2 rounded-xl border border-slate-300 font-mono font-medium">
                </div>

                <div>
                    <label class="block font-bold text-slate-700 mb-1">Clinic Code <span class="text-red-500">*</span></label>
                    <input type="text" name="code" required placeholder="e.g. LTK-01" class="w-full bg-slate-50 px-3 py-2 rounded-xl border border-slate-300 font-mono font-bold">
                </div>

                <div>
                    <label class="block font-bold text-slate-700 mb-1">Subscription Plan</label>
                    <select name="plan" class="w-full bg-slate-50 px-3 py-2 rounded-xl border border-slate-300 font-bold">
                        <option value="enterprise" selected>Enterprise</option>
                        <option value="professional">Professional</option>
                        <option value="standard">Standard</option>
                    </select>
                </div>

                <div>
                    <label class="block font-bold text-slate-700 mb-1">Status</label>
                    <select name="status" class="w-full bg-slate-50 px-3 py-2 rounded-xl border border-slate-300 font-bold">
                        <option value="active" selected>Active</option>
                        <option value="suspended">Suspended</option>
                    </select>
                </div>

                <div class="md:col-span-2">
                    <label class="block font-bold text-slate-700 mb-1">Address</label>
                    <input type="text" name="address" placeholder="e.g. 15 Vitogo Parade, Lautoka" class="w-full bg-slate-50 px-3 py-2 rounded-xl border border-slate-300 font-medium">
                </div>

                <div>
                    <label class="block font-bold text-slate-700 mb-1">Phone</label>
                    <input type="text" name="phone" placeholder="+679 666 1234" class="w-full bg-slate-50 px-3 py-2 rounded-xl border border-slate-300 font-medium">
                </div>

                <div>
                    <label class="block font-bold text-slate-700 mb-1">Email</label>
                    <input type="email" name="email" placeholder="lautoka@clinicflow.com.fj" class="w-full bg-slate-50 px-3 py-2 rounded-xl border border-slate-300 font-medium">
                </div>

                <div>
                    <label class="block font-bold text-slate-700 mb-1">Drive Storage Allocation Plan</label>
                    <select name="storage_limit_mb" class="w-full bg-slate-50 px-3 py-2 rounded-xl border border-slate-300 font-bold text-primary">
                        <option value="250">250 MB (Starter Tier)</option>
                        <option value="500" selected>500 MB (Standard Tier)</option>
                        <option value="1024">1 GB (1,024 MB - Professional)</option>
                        <option value="2048">2 GB (2,048 MB - Professional Plus)</option>
                        <option value="5120">5 GB (5,120 MB - Enterprise)</option>
                        <option value="10240">10 GB (10,240 MB - Enterprise Max)</option>
                        <option value="51200">50 GB (51,200 MB - Unlimited Scale)</option>
                    </select>
                </div>

                <div>
                    <label class="block font-bold text-slate-700 mb-1">Where documents are kept</label>
                    <div class="px-3 py-2 bg-slate-100 rounded-xl border border-slate-300 font-bold text-slate-700 flex items-center gap-1.5">
                        <span class="material-symbols-outlined text-base"><?= $cloudCfgProvider === 'local' ? 'dns' : 'cloud_done' ?></span>
                        <span><?= htmlspecialchars($cloudCfgLabel) ?></span>
                    </div>
                    <p class="text-[11px] text-slate-500 mt-1">
                        One setting for the whole installation &mdash; change it under
                        <a href="?dev_tab=cloud" class="text-primary font-semibold hover:underline">Document storage</a>.
                    </p>
                </div>

                <div class="md:col-span-2 pt-2 border-t border-slate-200">
                    <h4 class="font-bold text-slate-800 text-xs flex items-center gap-1 mb-2">
                        <span class="material-symbols-outlined text-primary text-base">payments</span>
                        <span>Subscription & Nuvis ERP Integration Details</span>
                    </h4>
                </div>

                <div>
                    <label class="block font-bold text-slate-700 mb-1">Plan Price Amount</label>
                    <div class="flex gap-2">
                        <select name="currency" class="w-24 bg-slate-50 px-2 py-2 rounded-xl border border-slate-300 font-bold text-xs">
                            <option value="FJD" selected>FJD ($)</option>
                            <option value="USD">USD ($)</option>
                            <option value="AUD">AUD ($)</option>
                            <option value="NZD">NZD ($)</option>
                            <option value="EUR">EUR (€)</option>
                        </select>
                        <input type="number" step="0.01" min="0" name="plan_price" placeholder="99.00" class="w-full bg-slate-50 px-3 py-2 rounded-xl border border-slate-300 font-bold">
                    </div>
                </div>

                <div>
                    <label class="block font-bold text-slate-700 mb-1">Billing Cycle</label>
                    <select name="billing_cycle" class="w-full bg-slate-50 px-3 py-2 rounded-xl border border-slate-300 font-bold">
                        <option value="monthly" selected>Monthly</option>
                        <option value="quarterly">Quarterly (3 Months)</option>
                        <option value="semi_annual">Semi-Annual (6 Months)</option>
                        <option value="yearly">Yearly (Annual)</option>
                        <option value="one_time">One-Time Lifetime</option>
                    </select>
                </div>

                <div>
                    <label class="block font-bold text-slate-700 mb-1">Subscription Status</label>
                    <select name="subscription_status" class="w-full bg-slate-50 px-3 py-2 rounded-xl border border-slate-300 font-bold">
                        <option value="active" selected>Active</option>
                        <option value="trial">Trial Period</option>
                        <option value="past_due">Past Due / Pending Payment</option>
                        <option value="canceled">Canceled</option>
                    </select>
                </div>

                <div>
                    <label class="block font-bold text-slate-700 mb-1">Next Renewal Date</label>
                    <input type="date" name="next_renewal_date" class="w-full bg-slate-50 px-3 py-2 rounded-xl border border-slate-300 font-medium">
                </div>

                <div>
                    <label class="block font-bold text-slate-700 mb-1">Billing Email Contact</label>
                    <input type="email" name="billing_email" placeholder="billing@clinic.com.fj" class="w-full bg-slate-50 px-3 py-2 rounded-xl border border-slate-300 font-medium">
                </div>

                <div>
                    <label class="block font-bold text-slate-700 mb-1">Nuvis ERP Client Reference ID (nuviserpx)</label>
                    <input type="text" name="nuvis_erp_client_id" placeholder="e.g. ERP-CLI-9021" class="w-full bg-slate-50 px-3 py-2 rounded-xl border border-slate-300 font-mono font-bold text-emerald-800">
                </div>
            </div>

            <div class="flex items-center justify-between pt-3 border-t border-slate-200">
                <button type="button" data-on-click="closeTenantModal()" class="px-4 py-2 bg-slate-200 text-slate-700 font-semibold rounded-xl hover:bg-slate-300 transition">
                    Cancel
                </button>
                <button type="submit" class="px-5 py-2 bg-primary text-white font-bold rounded-xl hover:bg-primary/90 transition shadow-sm flex items-center gap-1.5">
                    <span class="material-symbols-outlined text-sm">save</span>
                    <span>Save Clinic Tenant</span>
                </button>
            </div>
        </form>
    </div>
</div>

<script nonce="<?= nxCspNonce() ?>">
function openTenantModal(tnt = null) {
    const modal = document.getElementById('tenantModal');
    if (!modal) return;
    modal.classList.remove('hidden');

    const form = modal.querySelector('form');
    if (!form) return;

    if (tnt) {
        if (form.elements['name']) form.elements['name'].value = tnt.name || '';
        if (form.elements['tenant_id']) {
            form.elements['tenant_id'].value = tnt.id || '';
            form.elements['tenant_id'].readOnly = true;
        }
        if (form.elements['code']) form.elements['code'].value = tnt.code || '';
        if (form.elements['plan']) form.elements['plan'].value = tnt.plan || 'enterprise';
        if (form.elements['status']) form.elements['status'].value = tnt.status || 'active';
        if (form.elements['address']) form.elements['address'].value = tnt.address || '';
        if (form.elements['phone']) form.elements['phone'].value = tnt.phone || '';
        if (form.elements['email']) form.elements['email'].value = tnt.email || '';
        if (form.elements['storage_limit_mb']) form.elements['storage_limit_mb'].value = tnt.storage_limit_mb || '500';
        if (form.elements['storage_provider']) form.elements['storage_provider'].value = tnt.storage_provider || 'server';
        if (form.elements['plan_price']) form.elements['plan_price'].value = tnt.plan_price || '0.00';
        if (form.elements['billing_cycle']) form.elements['billing_cycle'].value = tnt.billing_cycle || 'monthly';
        if (form.elements['currency']) form.elements['currency'].value = tnt.currency || 'FJD';
        if (form.elements['next_renewal_date']) form.elements['next_renewal_date'].value = tnt.next_renewal_date || '';
        if (form.elements['billing_email']) form.elements['billing_email'].value = tnt.billing_email || tnt.email || '';
        if (form.elements['nuvis_erp_client_id']) form.elements['nuvis_erp_client_id'].value = tnt.nuvis_erp_client_id || '';
        if (form.elements['subscription_status']) form.elements['subscription_status'].value = tnt.subscription_status || 'active';
    } else {
        form.reset();
        if (form.elements['tenant_id']) form.elements['tenant_id'].readOnly = false;
    }
}

function closeTenantModal() {
    const modal = document.getElementById('tenantModal');
    if (modal) modal.classList.add('hidden');
}

/* ---- Encryption tab ---- */
function encGenerateKey() {
    const b = new Uint8Array(32);
    crypto.getRandomValues(b);
    document.getElementById('enc-key-out').value = Array.from(b, x => x.toString(16).padStart(2, '0')).join('');
}
function encCopyKey() {
    const i = document.getElementById('enc-key-out');
    if (!i.value) return;
    i.select();
    (navigator.clipboard ? navigator.clipboard.writeText(i.value) : Promise.resolve(document.execCommand('copy'))).catch(() => {});
}
function encRender(s) {
    const banner = document.getElementById('enc-banner');
    const t = s.totals || {};
    let cls = 'rounded-xl border px-4 py-3 text-sm ';
    if (!s.key_configured) {
        cls += 'bg-red-50 border-red-200 text-red-800';
        banner.textContent = 'No app_key is set. Clinical data is protected only by a key that is public in the source code. Follow the steps above.';
    } else if (t.legacy_key > 0) {
        cls += 'bg-amber-50 border-amber-200 text-amber-900';
        banner.textContent = 'Your key is set. ' + t.legacy_key + ' value(s) are still on the old public key (they are readable). Press Re-encrypt now.';
    } else {
        cls += 'bg-emerald-50 border-emerald-200 text-emerald-900';
        banner.textContent = 'Your key is set and every encrypted value uses it.' + (s.legacy_fallback ? ' You can now add allow_legacy_key => false to the config.' : ' The old public key is disabled.');
    }
    if (t.unreadable > 0) banner.textContent += ' ' + t.unreadable + ' value(s) cannot be opened by any known key and were left untouched.';
    banner.className = cls;
    const body = document.getElementById('enc-rows');
    body.textContent = '';
    Object.keys(s.columns || {}).forEach(name => {
        const c = s.columns[name], tr = document.createElement('tr');
        tr.className = 'border-t border-outline-variant/30';
        [name, c.current_key, c.legacy_key, c.plaintext, c.unreadable].forEach((v, i) => {
            const td = document.createElement('td');
            td.className = 'py-1.5 pr-4' + (i === 0 ? ' font-mono text-xs' : '');
            td.textContent = v;
            tr.appendChild(td);
        });
        body.appendChild(tr);
    });
    document.getElementById('enc-go').disabled = !s.key_configured;
}
function encLoad() {
    fetch('actions/encryption_actions.php?action=enc_status')
        .then(r => r.json())
        .then(s => { if (s.success) encRender(s); else document.getElementById('enc-banner').textContent = s.error || 'Could not read status.'; })
        .catch(() => { document.getElementById('enc-banner').textContent = 'Could not read status.'; });
}
async function encRun(dry) {
    const out = document.getElementById('enc-result');
    const btns = [document.getElementById('enc-go'), document.getElementById('enc-dry')];
    btns.forEach(b => b.disabled = true);
    let total = 0, guard = 0;
    try {
        while (guard++ < 500) {
            const r = await fetch('actions/encryption_actions.php?action=enc_migrate', {
                method: 'POST', headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ dry_run: dry, encrypt_plaintext: document.getElementById('enc-plain').checked })
            });
            const j = await r.json();
            if (!j.success) { out.textContent = j.error || 'Stopped.'; return; }
            total += j.migrated;
            out.textContent = (dry ? 'Would re-encrypt ' : 'Re-encrypted ') + total + ' value(s)' + (dry ? '.' : '; ' + j.remaining + ' remaining\u2026');
            if (dry || j.done || j.migrated === 0) break;
        }
        if (!dry) out.textContent = 'Finished: re-encrypted ' + total + ' value(s).';
    } catch (e) {
        out.textContent = 'Stopped: ' + e.message + '. Nothing is lost; you can run it again.';
    } finally {
        btns.forEach(b => b.disabled = false);
        encLoad();
    }
}

function switchDevTab(tab) {
    const panels = ['git', 'tenants', 'tax', 'encryption', 'cloud', 'database', 'lab', 'pagination', 'rbac', 'redis', 'logs', 'integrations', 'subscriptions', 'plans', 'alerts', 'erp', 'monitoring'];
    panels.forEach(p => {
        const el = document.getElementById('dev-panel-' + p);
        if (el) el.classList.add('hidden');
        const btn = document.getElementById('dev-tab-btn-' + p);
        if (btn) btn.className = 'px-4 py-2.5 rounded-t-xl transition flex items-center gap-1.5 text-on-surface-variant hover:bg-surface-container-high';
    });

    const activeEl = document.getElementById('dev-panel-' + tab);
    if (activeEl) activeEl.classList.remove('hidden');
    const activeBtn = document.getElementById('dev-tab-btn-' + tab);
    if (activeBtn) activeBtn.className = 'px-4 py-2.5 rounded-t-xl transition flex items-center gap-1.5 bg-primary text-white';

    if (tab === 'git') {
        if (typeof refreshGitStatus === 'function') refreshGitStatus();
    } else if (tab === 'encryption') {
        if (typeof encLoad === 'function') encLoad();
    } else if (tab === 'redis') {
        if (typeof fetchRedisDiagnostics === 'function') fetchRedisDiagnostics();
    } else if (tab === 'logs') {
        if (typeof fetchDeveloperErrorLogs === 'function') fetchDeveloperErrorLogs();
    }
}

function fetchRedisDiagnostics() {
    const statusCard = document.getElementById('redis-card-status');
    if (!statusCard) return;

    fetch('actions/redis_actions.php?action=get_redis_status')
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            const socketDisplay = document.getElementById('redis-socket-path-display');
            if (socketDisplay) socketDisplay.textContent = d.socket_path || '(not found yet)';

            const schemeEl = document.getElementById('redis-card-scheme');
            if (schemeEl) schemeEl.textContent = 'Scheme: ' + (d.scheme || 'unix socket');

            document.querySelectorAll('[data-redis-prefix]').forEach(el => { el.textContent = 'Prefix: ' + (d.prefix || '') + el.getAttribute('data-redis-prefix'); });
            const reasonEl = document.getElementById('redis-card-reason');
            if (reasonEl) reasonEl.textContent = d.reason || '';

            if (d.is_connected) {
                statusCard.innerHTML = `<span class="w-2.5 h-2.5 rounded-full bg-emerald-500 animate-pulse"></span><span class="text-emerald-700">Connected & working</span>`;
            } else if (d.mode === 'off') {
                statusCard.innerHTML = `
                    <div class="space-y-1">
                        <div class="flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-full bg-amber-500"></span><span class="text-amber-800">Switched off</span></div>
                        <button type="button" data-on-click="toggleRedisConfig(true)" class="px-2.5 py-1 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-[10px] font-bold shadow-xs">Turn Redis on</button>
                    </div>`;
            } else {
                statusCard.innerHTML = `<span class="w-2.5 h-2.5 rounded-full bg-amber-500"></span><span class="text-amber-800">Not connected (the site works without it)</span>`;
            }

            document.getElementById('redis-card-memory').textContent = d.used_memory || '--';
            document.getElementById('redis-card-version').textContent = 'Version: ' + (d.redis_version || '--');
            document.getElementById('redis-card-keys').textContent = d.cached_keys_count || 0;
            document.getElementById('redis-card-sessions').textContent = d.active_sessions_count || 0;

            const tbody = document.getElementById('redis-keys-table-body');
            if (tbody) {
                if (d.keys_sample && d.keys_sample.length > 0) {
                    tbody.innerHTML = d.keys_sample.map(k => `
                        <tr class="hover:bg-surface-container-low/50">
                            <td class="py-2.5 px-3 font-bold text-primary">${escapeHtml(k.key)}</td>
                            <td class="py-2.5 px-3 text-slate-600">${escapeHtml(k.full_key)}</td>
                            <td class="py-2.5 px-3 text-right text-emerald-700 font-bold">${escapeHtml(String(k.ttl))}</td>
                        </tr>
                    `).join('');
                } else {
                    tbody.innerHTML = `<tr><td colspan="3" class="py-6 text-center text-slate-400 font-sans italic">Nothing is cached right now. (Sign-in sessions are not listed.)</td></tr>`;
                }
            }
        }
    })
    .catch(err => {
        statusCard.innerHTML = `<span class="w-2.5 h-2.5 rounded-full bg-rose-500"></span><span class="text-rose-700">Diagnostics Error</span>`;
    });
}

function testRedisPing() {
    const resBox = document.getElementById('redis-benchmark-result');
    const resText = document.getElementById('redis-benchmark-text');
    if (resBox) resBox.classList.remove('hidden');
    if (resText) resText.innerHTML = '<span class="text-blue-700">Running SET / GET / DEL latency benchmark...</span>';

    fetch('actions/redis_actions.php?action=test_redis_ping')
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            resText.innerHTML = `<span class="text-emerald-700 font-bold">✔ ${escapeHtml(d.message)}</span>`;
            fetchRedisDiagnostics();
        } else {
            resText.innerHTML = `<span class="text-rose-600 font-bold">❌ Benchmark Failed: ${escapeHtml(d.error || 'Connection error')}</span>`;
        }
    })
    .catch(err => {
        if (resText) resText.innerHTML = `<span class="text-rose-600 font-bold">❌ ${escapeHtml(String(err))}</span>`;
    });
}

function toggleRedisConfig(enable) {
    fetch('actions/redis_actions.php?action=toggle_redis_config', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({enable: enable})
    })
    .then(r => r.json())
    .then(d => {
        alert(d.message || 'Redis configuration updated.');
        fetchRedisDiagnostics();
    });
}

function triggerStartRedisDaemon() {
    fetch('actions/redis_actions.php?action=start_redis_daemon')
    .then(r => r.json())
    .then(d => {
        alert(d.message || 'Created ~/.redis.on flag.');
        fetchRedisDiagnostics();
    })
    .catch(err => {
        alert('Error touching ~/.redis.on: ' + err);
    });
}

function flushRedisCache() {
    if (!confirm('Are you sure you want to flush all Nuvis cached objects in Redis? Session keys will be preserved.')) return;

    fetch('actions/redis_actions.php?action=flush_cache')
    .then(r => r.json())
    .then(d => {
        alert(d.message || 'Cache flushed.');
        fetchRedisDiagnostics();
    });
}

function toggleDrive(key) {
    const body = document.getElementById('drive-body-' + key);
    const btn = document.getElementById('drive-toggle-' + key);
    if (!body) return;
    const open = body.classList.toggle('hidden') === false;
    if (btn) {
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        const label = btn.querySelector('span:last-child');
        if (label) label.textContent = open ? 'Close' : 'Configure';
    }
    if (open) {
        const first = body.querySelector('input, textarea');
        if (first) first.focus();
        body.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    }
}

// Each drive is tested on its own, so a broken OneDrive setup says nothing
// about Google Drive and the other way round.
function testDrive(key) {
    const out = document.getElementById('drive-test-out-' + key);
    const btn = document.getElementById('drive-test-btn-' + key);
    if (!out) return;
    out.classList.remove('hidden');
    out.textContent = 'Testing the connection…';
    if (btn) { btn.disabled = true; btn.classList.add('is-loading'); }

    fetch('actions/cloud_storage_settings.php?action=test_connection&drive=' + encodeURIComponent(key), {
        headers: { 'Accept': 'application/json' }
    })
        .then(r => r.json())
        .then(d => {
            // Three outcomes, not two: "warn" means nothing could be proved
            // from the server, which is not the same as a working connection.
            const state = d.status || (d.success ? 'ok' : 'fail');
            const mark = state === 'ok' ? '\u2714 ' : (state === 'warn' ? '\u26a0 ' : '\u2716 ');
            const lines = (d.logs || []).slice();
            lines.push('');
            lines.push(mark + (state === 'ok' ? (d.message || 'Connected.') : (d.error || 'The test failed.')));
            out.textContent = lines.join('\n');
            out.classList.toggle('text-emerald-200', state === 'ok');
            out.classList.toggle('text-amber-200', state === 'warn');
            out.classList.toggle('text-rose-200', state === 'fail');
        })
        .catch(err => {
            out.textContent = 'The test could not run: ' + String(err);
            out.classList.add('text-rose-200');
        })
        .finally(() => {
            if (btn) { btn.disabled = false; btn.classList.remove('is-loading'); }
        });
}

function escapeHtml(text) {
    if (!text) return '';
    return String(text)
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;")
        .replace(/"/g, "&quot;")
        .replace(/'/g, "&#039;");
}

document.addEventListener('DOMContentLoaded', function() {
    refreshGitStatus();
    fetchDeveloperErrorLogs();
    const urlParams = new URLSearchParams(window.location.search);
    const activeDevTab = urlParams.get('dev_tab') || urlParams.get('tab');
    if (activeDevTab) {
        switchDevTab(activeDevTab);
    }
});

function fetchDeveloperErrorLogs() {
    const consoleBox = document.getElementById('developer-error-console');
    if (!consoleBox) return;

    const filterSelect = document.getElementById('dev-log-type-filter');
    const filterType = filterSelect ? filterSelect.value : '';

    fetch('actions/git_actions.php?action=get_error_logs&type=' + encodeURIComponent(filterType))
    .then(r => r.json())
    .then(d => {
        if (d.success && d.logs && d.logs.length > 0) {
            consoleBox.innerHTML = d.logs.map(log => {
                let badgeClass = 'bg-slate-800 text-slate-300';
                if (log.type === 'JS') badgeClass = 'bg-amber-950 text-amber-300 border border-amber-800';
                else if (log.type === 'PHP') badgeClass = 'bg-rose-950 text-rose-300 border border-rose-800';
                else if (log.type === 'AUDIT') badgeClass = 'bg-emerald-950 text-emerald-300 border border-emerald-800';

                let fileLineHtml = log.file_line ? `<div class="text-[10px] text-amber-200/80 font-mono mt-0.5">${escapeHtml(log.file_line)}</div>` : '';
                let stackHtml = log.stack_trace ? `<details class="mt-1 cursor-pointer"><summary class="text-[10px] text-slate-400 underline hover:text-slate-200">View Stack Trace</summary><pre class="text-[10px] text-slate-300 bg-slate-900 p-2 rounded mt-1 overflow-x-auto font-mono whitespace-pre-wrap">${escapeHtml(log.stack_trace)}</pre></details>` : '';

                return `
                    <div class="p-2.5 border-b border-slate-800/80 hover:bg-slate-900/50 transition rounded-lg">
                        <div class="flex items-center justify-between gap-2 mb-1">
                            <div class="flex items-center gap-1.5">
                                <span class="px-2 py-0.5 rounded text-[9px] font-bold uppercase ${badgeClass}">${escapeHtml(log.type || 'SYS')}</span>
                                <span class="text-[10px] text-slate-400 font-mono">[${escapeHtml(log.timestamp || '')}]</span>
                            </div>
                            <span class="text-[10px] text-slate-500 font-mono">Tenant: ${escapeHtml(log.tenant_id || 'default')}</span>
                        </div>
                        <div class="font-mono text-slate-200 text-xs font-semibold">${escapeHtml(log.message || '')}</div>
                        ${fileLineHtml}
                        ${stackHtml}
                    </div>
                `;
            }).join('');
        } else {
            consoleBox.innerHTML = '<p class="text-slate-400 italic p-2">No system error log entries found matching selected filter.</p>';
        }
    })
    .catch(err => {
        consoleBox.innerHTML = '<p class="text-rose-400 font-bold p-2">Error retrieving developer logs: ' + escapeHtml(String(err)) + '</p>';
    });
}

function clearDeveloperErrorLogs() {
    if (!confirm('Are you sure you want to clear the developer error log buffer?')) return;

    fetch('actions/git_actions.php?action=clear_error_logs')
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            alert('Developer log buffer cleared.');
            fetchDeveloperErrorLogs();
        } else {
            alert('Failed to clear logs: ' + (d.error || 'Unknown error'));
        }
    });
}

function refreshGitStatus() {
    const consoleBox = document.getElementById('git-status-console');
    if (!consoleBox) return;
    consoleBox.innerText = "Querying Git repository status...";

    fetch('actions/git_actions.php?action=git_status')
    .then(r => r.json())
    .then(d => {
        if (d.git_path && document.getElementById('git_path')) document.getElementById('git_path').value = d.git_path;
        if (d.git_repo_dir && document.getElementById('git_repo_dir')) document.getElementById('git_repo_dir').value = d.git_repo_dir;
        if (d.git_remote_url && document.getElementById('git_remote_url')) document.getElementById('git_remote_url').value = d.git_remote_url;

        if (d.remote_branches && d.remote_branches.length > 0) {
            const select = document.getElementById('update_branch');
            if (select) {
                select.innerHTML = '';
                d.remote_branches.forEach(b => {
                    const opt = document.createElement('option');
                    opt.value = b;
                    opt.textContent = b;
                    if (b === d.selected_branch) opt.selected = true;
                    select.appendChild(opt);
                });
            }
        }

        if (d.success) {
            consoleBox.innerHTML = `<span class="text-emerald-400 font-bold">✔ Git Repository Active</span>\nBranch: ${escapeHtml(d.branch || 'main')}\n\n${escapeHtml(d.status)}`;
        } else {
            consoleBox.innerHTML = `<span class="text-amber-400 font-bold">⚠ Git Repository Not Linked or Unreachable</span>\n\n${escapeHtml(d.status || d.error || 'Repository not initialized.')}`;
        }
    })
    .catch(err => {
        consoleBox.innerText = "Error querying Git status: " + err;
    });
}

function saveGitSettings() {
    const gitPath = document.getElementById('git_path').value;
    const gitRepoDir = document.getElementById('git_repo_dir').value;
    const updateBranch = document.getElementById('update_branch').value;

    fetch('actions/git_actions.php?action=save_git_settings', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({git_path: gitPath, git_repo_dir: gitRepoDir, update_branch: updateBranch})
    })
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            alert('Git settings saved successfully.');
            refreshGitStatus();
        } else {
            alert('Failed to save Git settings: ' + (d.error || 'Unknown error'));
        }
    });
}

function triggerGitPull() {
    const branch = document.getElementById('update_branch').value || 'main';
    const consoleBox = document.getElementById('git-status-console');
    if (!confirm(`Are you sure you want to pull updates from branch '${branch}'? Local files will be updated.`)) return;

    consoleBox.innerText = `Executing 'git pull origin ${branch}'... Please wait...`;

    fetch('actions/git_actions.php?action=git_pull', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({branch: branch})
    })
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            alert('Git pull completed successfully!');
            consoleBox.innerHTML = `<span class="text-emerald-400 font-bold">✔ Git Pull Successful</span>\n\n${escapeHtml(d.output)}`;
            loadGitHistory();
        } else {
            alert('Git pull failed: ' + (d.error || 'Unknown error'));
            consoleBox.innerHTML = `<span class="text-red-400 font-bold">❌ Git Pull Error</span>\n\n${escapeHtml(d.error || 'Pull failed')}`;
        }
    });
}

function initializeGitRepo() {
    const repoUrl = document.getElementById('git_remote_url').value;
    if (!repoUrl) {
        alert('Please enter a remote Git URL (e.g. https://github.com/username/repository.git)');
        return;
    }

    if (!confirm('This will initialize a Git repository in your directory and link it to remote origin. Proceed?')) return;

    fetch('actions/git_actions.php?action=git_init', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({repo_url: repoUrl})
    })
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            alert('Git repository linked successfully!');
            refreshGitStatus();
        } else {
            alert('Git init failed: ' + (d.error || 'Unknown error'));
        }
    });
}

function switchGitSubTab(tab) {
    if (tab === 'console') {
        document.getElementById('git-tab-console').classList.remove('hidden');
        document.getElementById('git-tab-history').classList.add('hidden');
        document.getElementById('btn-git-console').className = 'px-3 py-1 bg-primary text-white text-[11px] font-bold rounded-lg transition';
        document.getElementById('btn-git-history').className = 'px-3 py-1 bg-surface-container-high text-on-surface text-[11px] font-bold rounded-lg transition';
    } else {
        document.getElementById('git-tab-console').classList.add('hidden');
        document.getElementById('git-tab-history').classList.remove('hidden');
        document.getElementById('btn-git-console').className = 'px-3 py-1 bg-surface-container-high text-on-surface text-[11px] font-bold rounded-lg transition';
        document.getElementById('btn-git-history').className = 'px-3 py-1 bg-primary text-white text-[11px] font-bold rounded-lg transition';
        loadGitHistory();
    }
}

function loadGitHistory() {
    const list = document.getElementById('git-commit-list');
    list.innerHTML = '<p class="text-slate-500 italic">Fetching commit history...</p>';

    fetch('actions/git_actions.php?action=git_log')
    .then(r => r.json())
    .then(d => {
        if (d.success && d.commits && d.commits.length > 0) {
            list.innerHTML = d.commits.map(c => `
                <div class="p-3 rounded-xl bg-surface-container-low border border-outline-variant/30 text-xs">
                    <div class="flex items-center justify-between mb-1">
                        <span class="font-mono font-bold text-primary">${escapeHtml(c.hash)}</span>
                        <span class="text-[10px] text-outline">${escapeHtml(c.date)}</span>
                    </div>
                    <p class="font-bold text-on-surface">${escapeHtml(c.message)}</p>
                    <p class="text-[10px] text-slate-500 mt-0.5">Author: ${escapeHtml(c.author)}</p>
                </div>
            `).join('');
        } else {
            list.innerHTML = `<p class="text-slate-500 italic p-3">${escapeHtml(d.error || 'No commits found.')}</p>`;
        }
    });
}

function openWebhookModal() {
    const modal = document.getElementById('webhookModal');
    if (modal) {
        modal.classList.remove('hidden');
        document.getElementById('webhookForm').reset();
    }
}

function closeWebhookModal() {
    const modal = document.getElementById('webhookModal');
    if (modal) modal.classList.add('hidden');
}

function submitWebhookForm(e) {
    e.preventDefault();
    const form = e.target;
    const data = {
        app_name: form.elements['app_name'].value,
        event_type: form.elements['event_type'].value,
        target_url: form.elements['target_url'].value,
        secret_token: form.elements['secret_token'].value
    };

    fetch('actions/integration_actions.php?action=save_webhook', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify(data)
    })
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            alert(d.message || 'Webhook subscription saved.');
            closeWebhookModal();
            window.location.reload();
        } else {
            alert('Failed to save webhook: ' + (d.error || 'Unknown error'));
        }
    });
}

function deleteWebhookSubscription(id) {
    if (!confirm('Are you sure you want to delete this webhook subscription?')) return;

    fetch('actions/integration_actions.php?action=delete_webhook', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({id: id})
    })
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            alert('Webhook subscription deleted.');
            window.location.reload();
        } else {
            alert('Failed to delete webhook: ' + (d.error || 'Unknown error'));
        }
    });
}

function testWebhookEndpoint(targetUrl, eventType) {
    alert('Executing test webhook payload dispatch to: ' + targetUrl);

    fetch('actions/integration_actions.php?action=test_webhook', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({target_url: targetUrl, event_type: eventType})
    })
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            alert('✔ Test Webhook Payload Dispatched Successfully!\nEvent: ' + eventType + '\nURL: ' + targetUrl);
        } else {
            alert('❌ Webhook Dispatch Error: ' + (d.error || 'Test failed'));
        }
    });
}

function generateApiKeyPrompt() {
    const appName = prompt('Enter the name of the external client application (e.g. Laboratory Portal / Pharmacy Integration):', 'External Client App');
    if (!appName) return;

    fetch('actions/integration_actions.php?action=generate_api_key', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({app_name: appName})
    })
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            prompt('New API Key Generated! Copy and store this key safely (it will not be shown in plain text again):', d.api_key);
            window.location.reload();
        } else {
            alert('Failed to generate API Key: ' + (d.error || 'Unknown error'));
        }
    });
}

function revokeApiKey(id, appName) {
    if (!confirm(`Are you sure you want to revoke the API key for '${appName}'? External requests using this key will immediately fail.`)) return;

    fetch('actions/integration_actions.php?action=revoke_api_key', {
        method: 'POST',
        headers: {'Content-Type': 'application/json'},
        body: JSON.stringify({id: id})
    })
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            alert('API Access Key revoked.');
            window.location.reload();
        } else {
            alert('Failed to revoke API Key: ' + (d.error || 'Unknown error'));
        }
    });
}

// Broadcast-alert composer: reveal the right target field for the audience.
function nxAlertAudience(val) {
    var t = document.getElementById('alert-target-tenant');
    var r = document.getElementById('alert-target-role');
    if (t) t.classList.toggle('hidden', val !== 'tenant');
    if (r) r.classList.toggle('hidden', val !== 'role');
}

// Reopen the Subscriptions tab after switching tenants in its selector.
document.addEventListener('DOMContentLoaded', function () {
    try {
        var p = new URLSearchParams(window.location.search);
        if (p.get('focus') === 'subscriptions' || p.has('subtenant')) {
            if (typeof switchDevTab === 'function') switchDevTab('subscriptions');
        } else if (p.has('erptenant')) {
            if (typeof switchDevTab === 'function') switchDevTab('erp');
        }
    } catch (e) {}
});
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
