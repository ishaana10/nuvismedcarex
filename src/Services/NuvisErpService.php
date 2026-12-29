<?php

namespace ClinicFlow\Services;

use PDO;
use ClinicFlow\Utils\Uuid;
use ClinicFlow\Services\Cloud\CloudHttp;

/**
 * Integration with NuvisERPX, the billing system of record for tenant
 * subscriptions. Invoices are issued in NuvisERPX and mirrored here so clinics
 * can view them; when a payment is reconciled in NuvisERPX an inbound webhook
 * (or a manual sync) flips the local invoice to "paid", records the payment in
 * the subscription ledger, and reactivates the tenant's subscription.
 *
 * Connection settings are install-wide and live in the shared clinic_settings
 * table (one ERP per deployment), managed by developers.
 */
class NuvisErpService
{
    public const STATUSES = ['draft', 'issued', 'sent', 'paid', 'partially_paid', 'overdue', 'void'];
    private const PAID_STATUSES = ['paid'];

    private PDO $db;
    /** @var callable|null replaces the real HTTP call (tests) */
    private $http = null;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /** Swap the HTTP client, e.g. in tests: fn(string $method, string $url, array $headers, ?string $body): array{status:int,body:string,error:string} */
    public function useHttp(?callable $http): void
    {
        $this->http = $http;
    }

    private ?EmailService $mailer = null;

    /** Swap the mailer, e.g. in tests. */
    public function useMailer(?EmailService $mail): void
    {
        $this->mailer = $mail;
    }

    // --- Connection config (install-wide) -----------------------------------

    public function config(): array
    {
        $g = fn(string $k, string $d = '') => (string) ($this->globalSetting($k) ?? $d);
        return [
            'enabled'        => $this->globalSetting('erp_enabled') === '1',
            'base_url'       => $g('erp_base_url'),
            'api_key'        => $g('erp_api_key'),
            'webhook_secret' => $g('erp_webhook_secret'),
            'last_sync'      => $g('erp_last_sync'),
            // How new subscription invoices arrive in NuvisERPX: 'draft' (you release them) or 'unpaid' (issued at once).
            'invoice_status' => $g('erp_invoice_status', 'draft') === 'unpaid' ? 'unpaid' : 'draft',
        ];
    }

    public function saveConfig(array $in): void
    {
        $this->putGlobal('erp_enabled', !empty($in['enabled']) ? '1' : '0');
        $this->putGlobal('erp_base_url', rtrim(trim((string) ($in['base_url'] ?? '')), '/'));
        $this->putGlobal('erp_api_key', trim((string) ($in['api_key'] ?? '')));
        $secret = trim((string) ($in['webhook_secret'] ?? ''));
        if ($secret === '' && $this->globalSetting('erp_webhook_secret') === null) {
            $secret = bin2hex(random_bytes(24)); // generate one on first save
        }
        if ($secret !== '') {
            $this->putGlobal('erp_webhook_secret', $secret);
        }
    }

    public function isConfigured(): bool
    {
        $c = $this->config();
        return $c['base_url'] !== '' && $c['api_key'] !== '';
    }

    public function webhookUrl(): string
    {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'your-domain';
        // The app may live in a sub-folder (e.g. /NuvisMedcareX), so build from this script's own path.
        $dir = rtrim(preg_replace('#/(actions|api)$#', '', str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
        return $scheme . '://' . $host . $dir . '/api/erp_webhook.php';
    }

    // --- Invoices -----------------------------------------------------------

    public function listInvoices(?string $tenantId = null, int $limit = 300): array
    {
        try {
            $sql = "SELECT i.*, t.name AS tenant_name FROM tenant_invoices i
                    LEFT JOIN tenants t ON t.id = i.tenant_id";
            $params = [];
            if ($tenantId !== null) {
                $sql .= " WHERE i.tenant_id = ?";
                $params[] = $tenantId;
            }
            $sql .= " ORDER BY COALESCE(i.issue_date, i.created_at) DESC, i.created_at DESC LIMIT " . max(1, min(1000, $limit));
            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    public function invoiceSummary(string $tenantId): array
    {
        $out = ['outstanding' => 0.0, 'paid' => 0.0, 'open_count' => 0, 'currency' => 'FJD'];
        try {
            $stmt = $this->db->prepare(
                "SELECT
                    COALESCE(SUM(CASE WHEN status NOT IN ('paid','void') THEN amount - paid_amount ELSE 0 END),0) AS outstanding,
                    COALESCE(SUM(CASE WHEN status = 'paid' THEN amount ELSE 0 END),0) AS paid,
                    SUM(CASE WHEN status NOT IN ('paid','void') THEN 1 ELSE 0 END) AS open_count,
                    MAX(currency) AS currency
                 FROM tenant_invoices WHERE tenant_id = ?"
            );
            $stmt->execute([$tenantId]);
            $r = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($r) {
                $out['outstanding'] = (float) $r['outstanding'];
                $out['paid'] = (float) $r['paid'];
                $out['open_count'] = (int) $r['open_count'];
                $out['currency'] = $r['currency'] ?: 'FJD';
            }
        } catch (\Throwable $e) {}
        return $out;
    }

    /**
     * Insert or update an invoice, keyed on erp_invoice_id when present.
     * Returns the local invoice id.
     */
    public function upsertInvoice(string $tenantId, array $data): string
    {
        $erpId = trim((string) ($data['erp_invoice_id'] ?? ''));
        $status = in_array($data['status'] ?? 'issued', self::STATUSES, true) ? $data['status'] : 'issued';

        $existing = null;
        if ($erpId !== '') {
            $s = $this->db->prepare("SELECT id FROM tenant_invoices WHERE erp_invoice_id = ? LIMIT 1");
            $s->execute([$erpId]);
            $existing = $s->fetchColumn() ?: null;
        }

        $fields = [
            'tenant_id'      => $tenantId,
            'erp_invoice_id' => $erpId ?: null,
            'invoice_number' => trim((string) ($data['invoice_number'] ?? '')) ?: null,
            'amount'         => (float) ($data['amount'] ?? 0),
            'paid_amount'    => (float) ($data['paid_amount'] ?? 0),
            'currency'       => trim((string) ($data['currency'] ?? 'FJD')),
            'status'         => $status,
            'description'    => trim((string) ($data['description'] ?? '')) ?: null,
            'period_start'   => $this->d($data['period_start'] ?? ''),
            'period_end'     => $this->d($data['period_end'] ?? ''),
            'issue_date'     => $this->d($data['issue_date'] ?? ''),
            'due_date'       => $this->d($data['due_date'] ?? ''),
            'pdf_url'        => trim((string) ($data['pdf_url'] ?? '')) ?: null,
            'erp_reference'  => trim((string) ($data['erp_reference'] ?? '')) ?: null,
            'synced_at'      => date('Y-m-d H:i:s'),
        ];

        if ($existing) {
            // A partial update (e.g. a webhook without period dates) must not blank what we already hold.
            foreach (['invoice_number', 'description', 'period_start', 'period_end', 'issue_date', 'due_date', 'pdf_url', 'erp_reference'] as $keep) {
                if ($fields[$keep] === null) { unset($fields[$keep]); }
            }
            $sets = [];
            foreach ($fields as $k => $v) { $sets[] = "`{$k}` = ?"; }
            $sets[] = "updated_at = CURRENT_TIMESTAMP";
            $stmt = $this->db->prepare("UPDATE tenant_invoices SET " . implode(', ', $sets) . " WHERE id = ?");
            $stmt->execute(array_merge(array_values($fields), [$existing]));
            $this->notifyIssued((string) $existing);
            return (string) $existing;
        }

        $id = Uuid::uuidv7();
        $cols = array_keys($fields);
        $place = implode(', ', array_fill(0, count($cols), '?'));
        $stmt = $this->db->prepare("INSERT INTO tenant_invoices (id, " . implode(', ', $cols) . ") VALUES (?, {$place})");
        $stmt->execute(array_merge([$id], array_values($fields)));
        $this->notifyIssued($id);
        return $id;
    }

    /**
     * Tell the clinic an invoice is waiting, once, as soon as it is open (not a draft) and recent.
     * Old invoices that merely turn up in a sync are not announced.
     */
    private function notifyIssued(string $invoiceId): void
    {
        try {
            $s = $this->db->prepare("SELECT i.*, t.name AS tenant_name, t.email AS tenant_email, t.billing_email FROM tenant_invoices i JOIN tenants t ON t.id = i.tenant_id WHERE i.id = ?");
            $s->execute([$invoiceId]);
            $i = $s->fetch(PDO::FETCH_ASSOC);
            if (!$i || !empty($i['issued_notice_sent_at']) || !in_array($i['status'], ['issued', 'sent', 'overdue', 'partially_paid'], true)) { return; }
            if (!empty($i['issue_date']) && strtotime($i['issue_date']) < strtotime('-7 days')) { return; }
            $to = trim((string) ($i['billing_email'] ?: $i['tenant_email']));
            if (!filter_var($to, FILTER_VALIDATE_EMAIL)) { return; }
            $set = function (string $k): string {
                $q = $this->db->prepare("SELECT setting_value FROM clinic_settings WHERE setting_key = ? LIMIT 1");
                try { $q->execute([$k]); return trim((string) $q->fetchColumn()); } catch (\Throwable $e) { return ''; }
            };
            $h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
            $rows = [['Invoice', $i['invoice_number']], ['Amount', $i['currency'] . ' $' . number_format((float) $i['amount'] - (float) $i['paid_amount'], 2)]];
            if (!empty($i['due_date'])) { $rows[] = ['Due', date('d M Y', strtotime($i['due_date']))]; }
            if ($i['description']) { $rows[] = ['For', $i['description']]; }
            $tr = '';
            foreach ($rows as [$k, $v]) { $tr .= '<tr><td style="padding:6px 10px;color:#64748b">' . $h($k) . '</td><td style="padding:6px 10px;font-weight:600">' . $h($v) . '</td></tr>'; }
            $pay = '';
            if ($set('pay_bank_account_no') !== '') {
                $pay .= '<p style="margin:12px 0 4px"><strong>Bank transfer</strong><br>' . $h($set('pay_bank_name')) . ' &middot; ' . $h($set('pay_bank_account_name')) . ' &middot; ' . $h($set('pay_bank_account_no')) . '</p>';
            }
            if ($set('pay_mpaisa_number') !== '') {
                $pay .= '<p style="margin:4px 0"><strong>M-PAiSA</strong><br>' . $h($set('pay_mpaisa_number')) . ($set('pay_mpaisa_name') !== '' ? ' &middot; ' . $h($set('pay_mpaisa_name')) : '') . '</p>';
            }
            $html = '<div style="font-family:system-ui,Arial,sans-serif;width:100%;max-width:560px;margin:0;color:#0f172a"><p style="margin:0 0 12px"><strong style="color:#164487;font-size:18px">Medix</strong> <span style="color:#64748b;font-size:12px">by Nuvis Technologies</span></p>'
                . '<h2 style="font-size:18px;margin:8px 0">A new invoice for ' . $h($i['tenant_name']) . '</h2>'
                . '<table style="border:1px solid #e2e8f0;border-radius:8px;border-collapse:collapse;width:100%;font-size:14px">' . $tr . '</table>'
                . ($pay !== '' ? '<p style="margin:16px 0 0">Pay by:</p>' . $pay . '<p style="color:#64748b;font-size:12px">Use the invoice number as your payment reference.</p>' : '<p>Contact Nuvis Technologies to arrange payment.</p>')
                . '<p style="margin-top:16px">After paying, sign in and open Administration &gt; Subscription to report your payment. We will email you a receipt once it is confirmed.</p></div>';
            $mail = $this->mailer ?? new EmailService($this->db);
            $r = $mail->sendPlatformEmail($to, 'Your Medix invoice ' . $i['invoice_number'], $html, 'invoice_issued');
            if (!empty($r['success'])) {
                $this->db->prepare("UPDATE tenant_invoices SET issued_notice_sent_at = ? WHERE id = ?")->execute([date('Y-m-d H:i:s'), $invoiceId]);
            }
        } catch (\Throwable $e) {
            $this->log('out', 'notify', null, $invoiceId, 'error', 'Invoice email failed: ' . $e->getMessage());
        }
    }

    /**
     * Mark an invoice paid/reconciled: update the invoice, write a matching row
     * to the subscription payment ledger, and reactivate the subscription.
     * $ref may be a local invoice id or an erp_invoice_id.
     */
    public function applyReconciliation(string $ref, array $data = []): bool
    {
        $inv = $this->findInvoice($ref);
        if (!$inv) {
            $this->log('in', 'reconcile', null, $ref, 'error', 'Invoice not found for reconciliation');
            return false;
        }
        $status = in_array($data['status'] ?? 'paid', self::STATUSES, true) ? $data['status'] : 'paid';
        $paidAmount = isset($data['paid_amount']) ? (float) $data['paid_amount'] : (float) $inv['amount'];
        $reconciledAt = trim((string) ($data['reconciled_at'] ?? '')) ?: date('Y-m-d H:i:s');

        $this->db->prepare(
            "UPDATE tenant_invoices SET status = ?, paid_amount = ?, reconciled_at = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?"
        )->execute([$status, $paidAmount, $reconciledAt, $inv['id']]);

        if (in_array($status, self::PAID_STATUSES, true)) {
            // Record in the subscription ledger (idempotent on erp reference).
            try {
                $reference = 'ERP:' . ($inv['erp_invoice_id'] ?: $inv['invoice_number'] ?: $inv['id']);
                $dup = $this->db->prepare("SELECT COUNT(*) FROM subscription_payments WHERE tenant_id = ? AND reference = ?");
                $dup->execute([$inv['tenant_id'], $reference]);
                if ((int) $dup->fetchColumn() === 0) {
                    $sub = new SubscriptionService($this->db);
                    $sub->recordPayment($inv['tenant_id'], [
                        'amount'       => $paidAmount,
                        'currency'     => $inv['currency'],
                        'billing_cycle' => '',
                        'period_start' => $inv['period_start'],
                        'period_end'   => $inv['period_end'],
                        'status'       => 'paid',
                        'method'       => $data['method'] ?? 'NuvisERPX',
                        'reference'    => $reference,
                        'invoice_no'   => $inv['invoice_number'],
                        'paid_at'      => $reconciledAt,
                        'notes'        => 'Reconciled in NuvisERPX',
                        'recorded_by_name' => 'NuvisERPX',
                    ]);
                }
            } catch (\Throwable $e) {}

            // Reactivate the tenant's subscription.
            try {
                $this->db->prepare("UPDATE tenants SET subscription_status = 'active' WHERE id = ?")->execute([$inv['tenant_id']]);
            } catch (\Throwable $e) {}
        }

        $this->log('in', 'reconcile', $inv['tenant_id'], $inv['erp_invoice_id'], 'ok', "Invoice {$inv['invoice_number']} → {$status}");
        return true;
    }

    // --- Inbound webhook ----------------------------------------------------

    /**
     * Verify and process a webhook from NuvisERPX.
     * Returns [bool ok, string message, int httpCode].
     */
    public function handleWebhook(string $rawBody, string $signature): array
    {
        $cfg = $this->config();
        if (($cfg['webhook_secret'] ?? '') === '') {
            return [false, 'ERP webhook secret is not configured', 503];
        }
        if (!$this->verifySignature($rawBody, $signature, $cfg['webhook_secret'])) {
            $this->log('in', 'webhook', null, null, 'error', 'Invalid signature');
            return [false, 'Invalid signature', 401];
        }
        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            return [false, 'Malformed payload', 400];
        }

        $event = (string) ($payload['event'] ?? '');
        $inv = $payload['invoice'] ?? $payload['data'] ?? $payload;
        $tenantId = $this->resolveTenant($inv);

        try {
            if (in_array($event, ['invoice.created', 'invoice.updated', 'invoice.issued', 'invoice.sent', 'invoice.partially_paid', 'invoice.cancelled', 'invoice.overdue', ''], true)) {
                if (!$tenantId) {
                    return [false, 'Unknown tenant / client', 422];
                }
                $this->upsertInvoice($tenantId, $this->mapInvoice($inv));
                $this->log('in', $event ?: 'invoice.sync', $tenantId, (string) ($inv['id'] ?? $inv['invoice_id'] ?? ''), 'ok', 'Invoice upserted', $rawBody);
                return [true, 'Invoice synced', 200];
            }
            if (in_array($event, ['invoice.paid', 'payment.reconciled', 'invoice.reconciled'], true)) {
                $ref = (string) ($inv['id'] ?? $inv['invoice_id'] ?? $inv['erp_invoice_id'] ?? $inv['invoice_number'] ?? $inv['invoice_no'] ?? '');
                if ($tenantId && $ref !== '') {
                    // Make sure the invoice exists locally, then reconcile.
                    $this->upsertInvoice($tenantId, $this->mapInvoice($inv));
                }
                $ok = $this->applyReconciliation($ref, [
                    'status'       => 'paid',
                    'paid_amount'  => $inv['paid_amount'] ?? $inv['amount'] ?? null,
                    'reconciled_at' => $inv['reconciled_at'] ?? $inv['paid_at'] ?? null,
                    'method'       => $inv['method'] ?? 'NuvisERPX',
                ]);
                $this->log('in', $event, $tenantId, $ref, $ok ? 'ok' : 'error', $ok ? 'Reconciled' : 'Invoice not found', $rawBody);
                return $ok ? [true, 'Reconciled', 200] : [false, 'Invoice not found', 404];
            }
            if (in_array($event, ['invoice.void', 'invoice.deleted'], true)) {
                $ref = (string) ($inv['id'] ?? $inv['invoice_id'] ?? $inv['invoice_number'] ?? $inv['invoice_no'] ?? '');
                $found = $this->findInvoice($ref);
                if ($found) {
                    $this->db->prepare("UPDATE tenant_invoices SET status = 'void', updated_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([$found['id']]);
                }
                return [true, 'Voided', 200];
            }
        } catch (\Throwable $e) {
            $this->log('in', $event, $tenantId, null, 'error', $e->getMessage(), $rawBody);
            return [false, 'Processing error', 500];
        }

        return [true, 'Ignored event: ' . $event, 200];
    }

    public function verifySignature(string $rawBody, string $signature, string $secret): bool
    {
        $signature = trim($signature);
        if (stripos($signature, 'sha256=') === 0) {
            $signature = substr($signature, 7);
        }
        $expected = hash_hmac('sha256', $rawBody, $secret);
        return $signature !== '' && hash_equals($expected, $signature);
    }

    // --- Outbound sync (pull from ERP) --------------------------------------

    /**
     * Pull invoices from NuvisERPX for one tenant (or all mapped tenants).
     * Best-effort: returns [count, error]. Never throws.
     */
    public function syncFromErp(?string $tenantId = null): array
    {
        $cfg = $this->config();
        if (!$this->isConfigured()) {
            return [0, 'NuvisERPX connection is not configured'];
        }

        // Which tenants to pull, with their ERP client id.
        try {
            if ($tenantId) {
                $s = $this->db->prepare("SELECT id, nuvis_erp_client_id FROM tenants WHERE id = ?");
                $s->execute([$tenantId]);
            } else {
                $s = $this->db->query("SELECT id, nuvis_erp_client_id FROM tenants WHERE nuvis_erp_client_id IS NOT NULL AND nuvis_erp_client_id <> ''");
            }
            $tenants = $s->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            return [0, 'Could not read tenants'];
        }

        $count = 0;
        $lastError = '';
        foreach ($tenants as $t) {
            $clientId = (string) ($t['nuvis_erp_client_id'] ?? '');
            if ($clientId === '') { continue; }
            $url = $cfg['base_url'] . '/api/v1/invoices.php?per_page=100&party_id=' . rawurlencode($clientId);
            $res = $this->send('GET', $url, null);

            if (($res['status'] ?? 0) < 200 || ($res['status'] ?? 0) >= 300) {
                $lastError = CloudHttp::reason($res);
                $this->log('out', 'sync', $t['id'], null, 'error', $lastError);
                continue;
            }
            $data = CloudHttp::json($res);
            $invoices = $data['invoices'] ?? $data['data'] ?? [];
            foreach ($invoices as $inv) {
                try {
                    $id = $this->upsertInvoice($t['id'], $this->mapInvoice($inv));
                    if (in_array(($inv['status'] ?? ''), self::PAID_STATUSES, true)) {
                        $this->applyReconciliation($id, [
                            'status' => 'paid',
                            'paid_amount' => $inv['paid_amount'] ?? $inv['amount'] ?? null,
                            'reconciled_at' => $inv['reconciled_at'] ?? $inv['paid_at'] ?? null,
                        ]);
                    }
                    $count++;
                } catch (\Throwable $e) {
                    $lastError = $e->getMessage();
                }
            }
            $this->log('out', 'sync', $t['id'], null, 'ok', "Pulled " . count($invoices) . " invoice(s)");
        }

        $this->putGlobal('erp_last_sync', date('Y-m-d H:i:s'));
        return [$count, $lastError];
    }

    public function recentLogs(int $limit = 50): array
    {
        try {
            $stmt = $this->db->query("SELECT * FROM erp_sync_logs ORDER BY created_at DESC LIMIT " . max(1, min(200, $limit)));
            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    // --- Raising invoices in NuvisERPX --------------------------------------

    /**
     * Link a clinic to NuvisERPX as a customer (find-or-create by contact email) and remember
     * the ERPX customer id on the tenant. Returns [clientId|null, error].
     */
    public function ensureCustomer(string $tenantId): array
    {
        $t = $this->tenantRow($tenantId);
        if (!$t) { return [null, 'Clinic not found']; }
        if (!empty($t['nuvis_erp_client_id'])) { return [(string) $t['nuvis_erp_client_id'], '']; }
        $email = trim((string) ($t['billing_email'] ?: $t['email']));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return [null, 'The clinic has no valid billing or contact email'];
        }
        [$ok, $data, $err] = $this->call('POST', '/api/v1/parties.php', [
            'name' => $t['name'], 'email' => $email, 'phone' => (string) $t['phone'], 'address' => (string) $t['address'],
        ]);
        $id = (string) ($data['id'] ?? '');
        if (!$ok || $id === '') {
            $this->log('out', 'customer', $tenantId, null, 'error', $err ?: 'NuvisERPX returned no customer id');
            return [null, $err ?: 'NuvisERPX returned no customer id'];
        }
        $this->db->prepare("UPDATE tenants SET nuvis_erp_client_id = ? WHERE id = ?")->execute([$id, $tenantId]);
        $this->log('out', 'customer', $tenantId, $id, 'ok', !empty($data['created']) ? 'Customer created' : 'Existing customer linked');
        return [$id, ''];
    }

    /**
     * Raise one subscription invoice in NuvisERPX for the billing period starting $periodStart
     * and mirror it locally. Safe to repeat: the period is the idempotency key, so a second
     * call returns the first invoice instead of billing twice.
     * Returns ['ok'=>bool,'message'=>string,'period_end'=>?string].
     */
    public function issueSubscriptionInvoice(string $tenantId, ?string $periodStart = null, ?string $statusOverride = null): array
    {
        $t = $this->tenantRow($tenantId);
        if (!$t) { return ['ok' => false, 'message' => 'Clinic not found', 'period_end' => null]; }
        $price = (float) $t['plan_price'];
        if ($price <= 0) { return ['ok' => false, 'message' => 'No plan price is set, so there is nothing to invoice', 'period_end' => null]; }
        [$clientId, $err] = $this->ensureCustomer($tenantId);
        if ($clientId === null) { return ['ok' => false, 'message' => $err, 'period_end' => null]; }

        $start = $this->d($periodStart ?? '') ?? date('Y-m-d');
        $end = $this->periodEnd($start, (string) $t['billing_cycle']);
        $ref = 'medix:' . $tenantId . ':' . $start;
        $label = 'Medix ' . ucfirst((string) ($t['plan'] ?: 'standard')) . ' subscription (' . ucfirst((string) ($t['billing_cycle'] ?: 'monthly')) . ')';
        // 'unpaid' issues it at once (ERPX emails the customer); 'draft' waits for you to release it.
        $status = in_array($statusOverride, ['draft', 'unpaid'], true) ? $statusOverride : $this->config()['invoice_status'];

        [$ok, $data, $err] = $this->call('POST', '/api/v1/invoices.php', [
            'party_id'     => (int) $clientId,
            'invoice_date' => date('Y-m-d'),
            'due_date'     => date('Y-m-d', strtotime('+14 days')),
            'subtotal'     => $price, 'tax_amount' => 0, 'discount' => 0, 'total' => $price,
            'status'       => $status,
            'external_ref' => $ref,
            'notes'        => $label . ': ' . $start . ' to ' . $end,
            'items'        => [[
                'item_name' => $label, 'description' => $start . ' to ' . $end,
                'qty' => 1, 'unit_price' => $price, 'tax_rate' => 0,
            ]],
        ]);
        $invId = (string) ($data['invoice_id'] ?? '');
        if (!$ok || $invId === '') {
            $this->log('out', 'invoice.create', $tenantId, null, 'error', $err ?: 'NuvisERPX returned no invoice id');
            return ['ok' => false, 'message' => $err ?: 'NuvisERPX returned no invoice id', 'period_end' => null];
        }
        $this->upsertInvoice($tenantId, [
            'erp_invoice_id' => $invId,
            'invoice_number' => (string) ($data['invoice_no'] ?? ''),
            'amount'         => $price,
            'currency'       => (string) ($t['currency'] ?: 'FJD'),
            'status'         => $status === 'draft' ? 'draft' : 'issued',
            'description'    => $label,
            'period_start'   => $start, 'period_end' => $end,
            'issue_date'     => date('Y-m-d'), 'due_date' => date('Y-m-d', strtotime('+14 days')),
            'erp_reference'  => $ref,
        ]);
        $dup = !empty($data['duplicate']);
        $no = (string) ($data['invoice_no'] ?? '');
        $this->log('out', 'invoice.create', $tenantId, $invId, 'ok', ($dup ? 'Already raised: ' : 'Raised: ') . $no . ' (' . $status . ')');
        return [
            'ok' => true,
            'message' => ($dup ? 'Invoice ' . $no . ' was already raised for this period.' : 'Invoice ' . $no . ' created in NuvisERPX as ' . ($status === 'draft' ? 'a draft for your review' : 'unpaid') . '.'),
            'period_end' => $end,
        ];
    }

    /**
     * What to do when a clinic is registered: link it to NuvisERPX and raise its first invoice.
     * Never throws; the message is for the developer's toast.
     */
    public function onClinicRegistered(string $tenantId, ?string $statusOverride = null): array
    {
        try {
            if (!$this->config()['enabled'] || !$this->isConfigured()) {
                return ['ok' => false, 'message' => 'NuvisERPX is not connected, so no customer or invoice was created.'];
            }
            $t = $this->tenantRow($tenantId);
            if ($t && (float) $t['plan_price'] <= 0) {
                [$id, $err] = $this->ensureCustomer($tenantId);
                return $id !== null
                    ? ['ok' => true, 'message' => 'Linked to NuvisERPX as a customer. No plan price is set, so no invoice was raised.']
                    : ['ok' => false, 'message' => 'NuvisERPX: ' . $err];
            }
            // Pressing "Create invoice" again must not bill the next period early: renewals have their own job.
            $s = $this->db->prepare("SELECT invoice_number, period_start, period_end FROM tenant_invoices WHERE tenant_id = ? AND erp_reference LIKE 'medix:%' ORDER BY period_start DESC LIMIT 1");
            $s->execute([$tenantId]);
            if ($last = $s->fetch(PDO::FETCH_ASSOC)) {
                return ['ok' => true, 'message' => 'Invoice ' . $last['invoice_number'] . ' already covers ' . $last['period_start'] . ' to ' . $last['period_end']
                    . '. The next one is raised on the renewal date' . (!empty($t['next_renewal_date']) ? ' (' . $t['next_renewal_date'] . ').' : '.')];
            }
            $r = $this->issueSubscriptionInvoice($tenantId, $t['next_renewal_date'] ?? null, $statusOverride);
            if ($r['ok'] && !empty($r['period_end']) && empty($t['next_renewal_date'])) {
                // First invoice covers this period; the next one falls due the day after it ends.
                $this->db->prepare("UPDATE tenants SET next_renewal_date = ? WHERE id = ?")
                    ->execute([date('Y-m-d', strtotime($r['period_end'] . ' +1 day')), $tenantId]);
            }
            return ['ok' => $r['ok'], 'message' => ($r['ok'] ? '' : 'NuvisERPX: ') . $r['message']];
        } catch (\Throwable $e) {
            $this->log('out', 'invoice.create', $tenantId, null, 'error', $e->getMessage());
            return ['ok' => false, 'message' => 'NuvisERPX: ' . $e->getMessage()];
        }
    }

    /**
     * Raise the invoice for every clinic whose renewal date has arrived, then move its date on.
     * Meant for a daily job. Returns [raised, failed, messages[]].
     */
    public function invoiceDueRenewals(?string $today = null): array
    {
        $today = $today ?? date('Y-m-d');
        $raised = 0; $failed = 0; $msgs = [];
        if (!$this->config()['enabled'] || !$this->isConfigured()) {
            return [0, 0, ['NuvisERPX is not connected']];
        }
        try {
            $s = $this->db->prepare("SELECT id, name, next_renewal_date FROM tenants
                WHERE next_renewal_date IS NOT NULL AND next_renewal_date <= ? AND plan_price > 0
                  AND COALESCE(status, 'active') = 'active' AND COALESCE(subscription_status, 'active') <> 'cancelled'");
            $s->execute([$today]);
            $due = $s->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            return [0, 0, ['Could not read clinics: ' . $e->getMessage()]];
        }
        foreach ($due as $t) {
            // Catch up one period per run so a long-dormant clinic is not billed in a burst.
            $r = $this->issueSubscriptionInvoice($t['id'], $t['next_renewal_date']);
            if ($r['ok']) {
                $raised++;
                $this->db->prepare("UPDATE tenants SET next_renewal_date = ? WHERE id = ?")
                    ->execute([date('Y-m-d', strtotime($r['period_end'] . ' +1 day')), $t['id']]);
            } else {
                $failed++;
            }
            $msgs[] = $t['name'] . ': ' . $r['message'];
        }
        return [$raised, $failed, $msgs];
    }

    /**
     * Record a received payment against an invoice in NuvisERPX. Returns [ok, error].
     * ERPX then marks the invoice paid and sends its own paid event.
     */
    public function recordPayment(string $erpInvoiceId, float $amount, string $date, string $method): array
    {
        if (!$this->isConfigured() || $erpInvoiceId === '') {
            return [false, 'NuvisERPX is not connected'];
        }
        [$ok, , $err] = $this->call('POST', '/api/v1/invoices.php?action=pay&id=' . rawurlencode($erpInvoiceId), [
            'amount' => $amount, 'payment_date' => $date, 'method' => $method,
        ]);
        $this->log('out', 'payment.record', null, $erpInvoiceId, $ok ? 'ok' : 'error', $ok ? 'Payment recorded' : $err);
        return [$ok, $err];
    }

    /** Last day covered by a period that starts on $start. */
    private function periodEnd(string $start, string $cycle): string
    {
        $mod = ['quarterly' => '+3 months', 'yearly' => '+1 year', 'annual' => '+1 year', 'annually' => '+1 year'][strtolower($cycle)] ?? '+1 month';
        return date('Y-m-d', strtotime($start . ' ' . $mod . ' -1 day'));
    }

    private function tenantRow(string $tenantId): ?array
    {
        $s = $this->db->prepare("SELECT id, name, code, plan, email, phone, address, billing_email, plan_price, billing_cycle, currency, next_renewal_date, nuvis_erp_client_id FROM tenants WHERE id = ? LIMIT 1");
        $s->execute([$tenantId]);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /** JSON call to NuvisERPX. Returns [ok, decoded body, error]. */
    private function call(string $method, string $path, ?array $body): array
    {
        $res = $this->send($method, $this->config()['base_url'] . $path, $body);
        $ok = ($res['status'] ?? 0) >= 200 && ($res['status'] ?? 0) < 300;
        $data = CloudHttp::json($res);
        return [$ok, $data, $ok ? '' : (($data['message'] ?? '') !== '' ? 'HTTP ' . $res['status'] . ': ' . $data['message'] : CloudHttp::reason($res))];
    }

    private function send(string $method, string $url, ?array $body): array
    {
        $headers = ['X-API-Key: ' . $this->config()['api_key'], 'Accept: application/json'];
        $json = null;
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $json = json_encode($body, JSON_UNESCAPED_SLASHES);
        }
        if ($this->http !== null) {
            return ($this->http)($method, $url, $headers, $json) + ['status' => 0, 'body' => '', 'error' => '', 'headers' => []];
        }
        return CloudHttp::request($method, $url, $headers, $json, ['timeout' => 30]);
    }

    // --- Helpers ------------------------------------------------------------

    /** Normalise an ERP invoice payload (NuvisERPX API / webhook, or the older flat shape) into our column names. */
    private function mapInvoice(array $inv): array
    {
        $status = (string) ($inv['status'] ?? 'issued');
        $status = ['unpaid' => 'issued', 'cancelled' => 'void', 'canceled' => 'void'][$status] ?? $status;
        return [
            'erp_invoice_id' => $inv['id'] ?? $inv['invoice_id'] ?? $inv['erp_invoice_id'] ?? '',
            'invoice_number' => $inv['number'] ?? $inv['invoice_number'] ?? $inv['invoice_no'] ?? '',
            'amount'         => $inv['total'] ?? $inv['amount'] ?? 0,
            'paid_amount'    => $inv['paid_amount'] ?? 0,
            'currency'       => $inv['currency'] ?? 'FJD',
            'status'         => $status,
            'description'    => $inv['description'] ?? $inv['memo'] ?? $inv['notes'] ?? '',
            'period_start'   => $inv['period_start'] ?? '',
            'period_end'     => $inv['period_end'] ?? '',
            'issue_date'     => $inv['issue_date'] ?? $inv['invoice_date'] ?? $inv['date'] ?? '',
            'due_date'       => $inv['due_date'] ?? '',
            'pdf_url'        => $inv['pdf_url'] ?? $inv['url'] ?? '',
            'erp_reference'  => $inv['reference'] ?? $inv['external_ref'] ?? '',
        ];
    }

    private function resolveTenant(array $inv): ?string
    {
        // Direct tenant id, or map via nuvis_erp_client_id.
        $tid = (string) ($inv['tenant_id'] ?? '');
        if ($tid !== '') {
            $s = $this->db->prepare("SELECT id FROM tenants WHERE id = ? LIMIT 1");
            $s->execute([$tid]);
            if ($s->fetchColumn()) return $tid;
        }
        // Invoices we raised carry external_ref "medix:<tenant id>:<period start>".
        if (preg_match('/^medix:(.+):\d{4}-\d{2}-\d{2}$/', (string) ($inv['external_ref'] ?? ''), $m)) {
            $s = $this->db->prepare("SELECT id FROM tenants WHERE id = ? LIMIT 1");
            $s->execute([$m[1]]);
            if ($s->fetchColumn()) return $m[1];
        }
        $client = (string) ($inv['client_id'] ?? $inv['erp_client_id'] ?? $inv['party_id'] ?? '');
        if ($client !== '') {
            $s = $this->db->prepare("SELECT id FROM tenants WHERE nuvis_erp_client_id = ? LIMIT 1");
            $s->execute([$client]);
            $id = $s->fetchColumn();
            if ($id) return (string) $id;
        }
        return null;
    }

    private function findInvoice(string $ref): ?array
    {
        try {
            $s = $this->db->prepare("SELECT * FROM tenant_invoices WHERE id = ? OR erp_invoice_id = ? OR invoice_number = ? LIMIT 1");
            $s->execute([$ref, $ref, $ref]);
            $row = $s->fetch(PDO::FETCH_ASSOC);
            return $row ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function log(string $dir, string $event, ?string $tenantId, ?string $erpId, string $status, string $message, ?string $payload = null): void
    {
        try {
            $stmt = $this->db->prepare(
                "INSERT INTO erp_sync_logs (id, direction, event, tenant_id, erp_invoice_id, status, message, payload)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
            );
            $stmt->execute([Uuid::uuidv7(), $dir, $event, $tenantId, $erpId, $status, mb_substr($message, 0, 500), $payload ? mb_substr($payload, 0, 60000) : null]);
        } catch (\Throwable $e) {}
    }

    private function d($v): ?string
    {
        $v = trim((string) $v);
        if ($v === '') return null;
        // Accept full datetimes but store date part for *_date columns.
        $ts = strtotime($v);
        return $ts ? date('Y-m-d', $ts) : null;
    }

    private function globalSetting(string $key): ?string
    {
        try {
            $s = $this->db->prepare("SELECT setting_value FROM clinic_settings WHERE setting_key = ? LIMIT 1");
            $s->execute([$key]);
            $v = $s->fetchColumn();
            return $v === false ? null : (string) $v;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function putGlobal(string $key, string $value): void
    {
        try {
            $driver = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME);
            $sql = $driver === 'sqlite'
                ? "INSERT INTO clinic_settings (setting_key, setting_value) VALUES (?, ?) ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value"
                : "INSERT INTO clinic_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)";
            $this->db->prepare($sql)->execute([$key, $value]);
        } catch (\Throwable $e) {}
    }
}
