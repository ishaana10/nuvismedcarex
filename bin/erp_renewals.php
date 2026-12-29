<?php
/**
 * Raise the next subscription invoice in NuvisERPX for every clinic whose renewal date has arrived,
 * then move that date on by one billing period.
 *
 *   php bin/erp_renewals.php             run now
 *   php bin/erp_renewals.php 2027-01-15  run as if today were that date (still raises real invoices)
 *
 * Schedule it once a day, e.g. in cPanel > Cron Jobs:  0 6 * * *  php /path/to/bin/erp_renewals.php
 * Safe to run twice in a day: each billing period is invoiced only once.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/autoloader.php';

use ClinicFlow\Services\NuvisErpService;

$today = $argv[1] ?? null;
[$raised, $failed, $messages] = (new NuvisErpService(getDB()))->invoiceDueRenewals($today);
foreach ($messages as $m) { echo $m . "\n"; }
echo "Raised {$raised}, failed {$failed}.\n";
exit($failed > 0 ? 1 : 0);
