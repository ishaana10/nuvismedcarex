<?php

namespace ClinicFlow\Services;

use PDO;
use ClinicFlow\Utils\Uuid;

/**
 * Bank transfer and M-PAiSA payments for subscription invoices. The clinic reports a payment
 * (method, transaction reference, amount, date); the platform owner confirms it against the money
 * actually received, which marks the invoice paid here and in NuvisERPX and emails a receipt.
 */
class PaymentService
{
    public const METHODS = ['bank' => 'Bank transfer', 'mpaisa' => 'M-PAiSA'];
    private const DETAIL_KEYS = ['pay_bank_name', 'pay_bank_account_name', 'pay_bank_account_no', 'pay_bank_branch', 'pay_mpaisa_number', 'pay_mpaisa_name', 'pay_instructions'];
    private const OPEN = ['issued', 'sent', 'overdue', 'partially_paid'];

    public function __construct(private PDO $db, private EmailService $mail, private NuvisErpService $erp)
    {
    }

    // --- Where to pay -------------------------------------------------------

    /** @return array<string,string> keys without the pay_ prefix */
    public function details(): array
    {
        $out = [];
        foreach (self::DETAIL_KEYS as $k) {
            $out[substr($k, 4)] = $this->setting($k);
        }
        return $out;
    }

    public function saveDetails(array $in): void
    {
        foreach (self::DETAIL_KEYS as $k) {
            $v = trim((string) ($in[substr($k, 4)] ?? ''));
            $this->putSetting($k, mb_substr($v, 0, $k === 'pay_instructions' ? 500 : 120));
        }
    }

    public function hasBank(): bool { $d = $this->details(); return $d['bank_account_no'] !== ''; }
    public function hasMpaisa(): bool { $d = $this->details(); return $d['mpaisa_number'] !== ''; }

    // --- Clinic side --------------------------------------------------------

    /** Open invoices a clinic can still report a payment for. */
    public function payableInvoices(string $tenantId): array
    {
        $in = implode(',', array_fill(0, count(self::OPEN), '?'));
        $s = $this->db->prepare("SELECT * FROM tenant_invoices WHERE tenant_id = ? AND status IN ($in) ORDER BY COALESCE(due_date, issue_date) ASC");
        $s->execute(array_merge([$tenantId], self::OPEN));
        return $s->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array{ok:bool,message:string} */
    public function submitClaim(string $tenantId, string $by, array $in): array
    {
        $invoice = $this->invoice($tenantId, (string) ($in['invoice_id'] ?? ''));
        if (!$invoice || !in_array($invoice['status'], self::OPEN, true)) {
            return ['ok' => false, 'message' => 'Choose one of your unpaid invoices.'];
        }
        $method = (string) ($in['method'] ?? '');
        if (!isset(self::METHODS[$method])) {
            return ['ok' => false, 'message' => 'Choose bank transfer or M-PAiSA.'];
        }
        $reference = trim((string) ($in['reference'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9 _\-\/.]{2,59}$/', $reference)) {
            return ['ok' => false, 'message' => 'Enter the transaction reference from your bank or M-PAiSA receipt (3 to 60 letters or numbers).'];
        }
        $outstanding = round((float) $invoice['amount'] - (float) $invoice['paid_amount'], 2);
        $amount = round((float) ($in['amount'] ?? 0), 2);
        if ($amount <= 0 || $amount > $outstanding + 0.005) {
            return ['ok' => false, 'message' => 'The amount must be more than 0 and no more than the ' . number_format($outstanding, 2) . ' still owing.'];
        }
        $date = date('Y-m-d', strtotime((string) ($in['paid_date'] ?? '')) ?: 0);
        if ($date === '1970-01-01' || $date > date('Y-m-d')) {
            return ['ok' => false, 'message' => 'Enter the date you paid (not in the future).'];
        }
        $dup = $this->db->prepare("SELECT 1 FROM tenant_payment_claims WHERE LOWER(reference) = LOWER(?) AND status IN ('pending','confirmed') LIMIT 1");
        $dup->execute([$reference]);
        if ($dup->fetchColumn()) {
            return ['ok' => false, 'message' => 'That reference has already been reported.'];
        }
        $id = Uuid::uuidv7();
        $this->db->prepare("INSERT INTO tenant_payment_claims (id, tenant_id, invoice_id, method, reference, amount, paid_date, note, status, submitted_by) VALUES (?,?,?,?,?,?,?,?,'pending',?)")
            ->execute([$id, $tenantId, $invoice['id'], $method, $reference, $amount, $date, mb_substr(trim((string) ($in['note'] ?? '')), 0, 255), mb_substr($by, 0, 120)]);

        $this->tellOwners($tenantId, $invoice, $amount, $method, $reference, $date);
        $this->mailClinic($tenantId, 'We received your payment report for ' . $invoice['invoice_number'],
            '<p>Thank you. We received your report of <strong>' . htmlspecialchars($invoice['currency'] . ' $' . number_format($amount, 2)) . '</strong> by ' . htmlspecialchars(self::METHODS[$method]) . ' (reference <strong>' . htmlspecialchars($reference) . '</strong>) for invoice ' . htmlspecialchars((string) $invoice['invoice_number']) . '.</p><p>We check it against our account and email you a receipt once it is confirmed.</p>', 'payment_claim_ack');
        return ['ok' => true, 'message' => 'Thank you. We will check it against our account and email you a receipt once it is confirmed.'];
    }

    public function claimsFor(string $tenantId, int $limit = 20): array
    {
        $s = $this->db->prepare("SELECT c.*, i.invoice_number FROM tenant_payment_claims c LEFT JOIN tenant_invoices i ON i.id = c.invoice_id WHERE c.tenant_id = ? ORDER BY c.submitted_at DESC LIMIT " . max(1, min(100, $limit)));
        $s->execute([$tenantId]);
        return $s->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    // --- Platform owner side ------------------------------------------------

    public function pending(): array
    {
        try {
            return $this->db->query("SELECT c.*, t.name AS tenant_name, i.invoice_number, i.amount AS invoice_amount, i.currency FROM tenant_payment_claims c LEFT JOIN tenants t ON t.id = c.tenant_id LEFT JOIN tenant_invoices i ON i.id = c.invoice_id WHERE c.status = 'pending' ORDER BY c.submitted_at ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /** @return array{ok:bool,message:string} */
    public function confirm(string $claimId, string $by): array
    {
        $c = $this->claim($claimId);
        if (!$c || $c['status'] !== 'pending') {
            return ['ok' => false, 'message' => 'That payment is not waiting for confirmation.'];
        }
        $inv = $this->invoice($c['tenant_id'], $c['invoice_id']);
        if (!$inv) {
            return ['ok' => false, 'message' => 'The invoice for this payment no longer exists.'];
        }
        $amount = (float) $c['amount'];
        $paidAfter = round((float) $inv['paid_amount'] + $amount, 2);
        $full = $paidAfter + 0.005 >= (float) $inv['amount'];

        $erpNote = '';
        if (!empty($inv['erp_invoice_id'])) {
            [$ok, $err] = $this->erp->recordPayment((string) $inv['erp_invoice_id'], $amount, (string) $c['paid_date'], self::METHODS[$c['method']] ?? $c['method']);
            if (!$ok) {
                $erpNote = ' It could not be recorded in NuvisERPX (' . $err . '), so record the receipt there too.';
            }
        }
        $receipt = 'RCT-' . date('Ym') . '-' . strtoupper(substr(str_replace('-', '', $c['id']), -5));
        $this->erp->applyReconciliation($inv['id'], [
            'status' => $full ? 'paid' : 'partially_paid', 'paid_amount' => $paidAfter,
            'reconciled_at' => $c['paid_date'] . ' 12:00:00', 'method' => self::METHODS[$c['method']] ?? $c['method'],
        ]);
        $this->db->prepare("UPDATE tenant_payment_claims SET status = 'confirmed', receipt_no = ?, decided_by = ?, decided_at = ? WHERE id = ?")
            ->execute([$receipt, mb_substr($by, 0, 120), date('Y-m-d H:i:s'), $claimId]);
        if ($full) {
            // Paid up: the clinic is fully back, whatever state non-payment had put it in.
            (new SubscriptionAccessService($this->db, $this->mail))->reopenIfSettled($c['tenant_id']);
        }
        $mailed = $this->emailReceipt($c, $inv, $receipt, $paidAfter, $full);
        return ['ok' => true, 'message' => "Confirmed as {$receipt}." . ($mailed ? ' A receipt was emailed to the clinic.' : ' The receipt email could not be sent.') . $erpNote];
    }

    /** @return array{ok:bool,message:string} */
    public function reject(string $claimId, string $by, string $reason): array
    {
        $c = $this->claim($claimId);
        if (!$c || $c['status'] !== 'pending') {
            return ['ok' => false, 'message' => 'That payment is not waiting for confirmation.'];
        }
        $reason = mb_substr(trim($reason), 0, 255) ?: 'We could not find a matching payment.';
        $this->db->prepare("UPDATE tenant_payment_claims SET status = 'rejected', decision_note = ?, decided_by = ?, decided_at = ? WHERE id = ?")
            ->execute([$reason, mb_substr($by, 0, 120), date('Y-m-d H:i:s'), $claimId]);
        $inv = $this->invoice($c['tenant_id'], $c['invoice_id']);
        $r = htmlspecialchars($reason);
        $this->mailClinic($c['tenant_id'], 'We could not match your payment - Medix',
            "<p>We could not confirm the payment you reported (reference <strong>" . htmlspecialchars($c['reference']) . "</strong>).</p><p>$r</p>"
            . "<p>Please check the reference and amount, then report it again from Administration &gt; Subscription, or contact us.</p>", 'payment_rejected');
        return ['ok' => true, 'message' => 'Rejected. The clinic was told why.'];
    }

    // --- Internals ----------------------------------------------------------

    private function claim(string $id): ?array
    {
        $s = $this->db->prepare("SELECT * FROM tenant_payment_claims WHERE id = ? LIMIT 1");
        $s->execute([$id]);
        return $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function invoice(string $tenantId, string $id): ?array
    {
        $s = $this->db->prepare("SELECT * FROM tenant_invoices WHERE id = ? AND tenant_id = ? LIMIT 1");
        $s->execute([$id, $tenantId]);
        return $s->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function tenantEmail(string $tenantId): array
    {
        $s = $this->db->prepare("SELECT name, email, billing_email FROM tenants WHERE id = ? LIMIT 1");
        $s->execute([$tenantId]);
        $t = $s->fetch(PDO::FETCH_ASSOC) ?: ['name' => '', 'email' => '', 'billing_email' => ''];
        return [(string) $t['name'], trim((string) ($t['billing_email'] ?: $t['email']))];
    }

    private function wrap(string $inner): string
    {
        return '<div style="font-family:system-ui,Arial,sans-serif;width:100%;max-width:560px;margin:0;color:#0f172a"><p style="margin:0 0 12px"><strong style="color:#164487;font-size:18px">Medix</strong> <span style="color:#64748b;font-size:12px">by Nuvis Technologies</span></p>' . $inner . '</div>';
    }

    private function mailClinic(string $tenantId, string $subject, string $inner, string $type): bool
    {
        [, $to] = $this->tenantEmail($tenantId);
        if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        return (bool) ($this->mail->sendPlatformEmail($to, $subject, $this->wrap($inner), $type)['success'] ?? false);
    }

    private function emailReceipt(array $c, array $inv, string $receipt, float $paidAfter, bool $full): bool
    {
        [$clinic] = $this->tenantEmail($c['tenant_id']);
        $cur = htmlspecialchars((string) $inv['currency']);
        $rows = [
            ['Receipt', $receipt], ['Clinic', $clinic], ['Invoice', (string) ($inv['invoice_number'] ?: '')],
            ['Paid', $cur . ' $' . number_format((float) $c['amount'], 2)], ['Method', self::METHODS[$c['method']] ?? $c['method']],
            ['Reference', $c['reference']], ['Date paid', date('d M Y', strtotime((string) $c['paid_date']))],
            ['Invoice status', $full ? 'Paid in full' : $cur . ' $' . number_format((float) $inv['amount'] - $paidAfter, 2) . ' still owing'],
        ];
        $tr = '';
        foreach ($rows as [$k, $v]) { $tr .= '<tr><td style="padding:6px 10px;color:#64748b">' . htmlspecialchars($k) . '</td><td style="padding:6px 10px;font-weight:600">' . htmlspecialchars((string) $v) . '</td></tr>'; }
        return $this->mailClinic($c['tenant_id'], 'Payment received - receipt ' . $receipt,
            '<h2 style="font-size:18px;margin:8px 0">Payment received. Thank you.</h2><table style="border:1px solid #e2e8f0;border-radius:8px;border-collapse:collapse;width:100%;font-size:14px">' . $tr . '</table>'
            . '<p style="color:#64748b;font-size:12px;margin-top:14px">Keep this email as your receipt.</p>', 'payment_receipt');
    }

    private function tellOwners(string $tenantId, array $invoice, float $amount, string $method, string $reference, string $date): void
    {
        try {
            [$clinic] = $this->tenantEmail($tenantId);
            $to = [];
            foreach ($this->db->query("SELECT email FROM doctors WHERE role = 'Developer' AND is_active = 1")->fetchAll(PDO::FETCH_COLUMN) as $e) { $to[strtolower(trim((string) $e))] = true; }
            $body = $this->wrap('<h2 style="font-size:18px;margin:8px 0">A payment needs confirming</h2><p>' . htmlspecialchars($clinic) . ' reports paying '
                . htmlspecialchars((string) $invoice['currency']) . ' $' . number_format($amount, 2) . ' by ' . htmlspecialchars(self::METHODS[$method]) . ' on ' . htmlspecialchars($date)
                . '.</p><p>Reference: <strong>' . htmlspecialchars($reference) . '</strong><br>Invoice: ' . htmlspecialchars((string) $invoice['invoice_number']) . '</p><p>Check it against your account, then confirm it under Developer &gt; Subscriptions &amp; Payments.</p>');
            foreach (array_keys($to) as $addr) {
                if (filter_var($addr, FILTER_VALIDATE_EMAIL)) {
                    $this->mail->sendPlatformEmail($addr, 'Payment to confirm: ' . $clinic, $body, 'payment_claim');
                }
            }
        } catch (\Throwable $e) {
            error_log('[payments] owner notice: ' . $e->getMessage());
        }
    }

    private function setting(string $k): string
    {
        try {
            $s = $this->db->prepare("SELECT setting_value FROM clinic_settings WHERE setting_key = ? LIMIT 1");
            $s->execute([$k]);
            $v = $s->fetchColumn();
            return $v === false ? '' : (string) $v;
        } catch (\Throwable $e) {
            return '';
        }
    }

    private function putSetting(string $k, string $v): void
    {
        $sql = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? "INSERT INTO clinic_settings (setting_key, setting_value) VALUES (?, ?) ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value"
            : "INSERT INTO clinic_settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)";
        $this->db->prepare($sql)->execute([$k, $v]);
    }
}
