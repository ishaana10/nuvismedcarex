<?php

namespace ClinicFlow\Services;

use PDO;

/**
 * What an unpaid invoice does to a clinic, run once a day:
 *   3 days before the due date  -> a reminder email
 *   after the due date          -> "past due": the clinic can look but not change anything
 *   7 days after the due date   -> "suspended": the clinic can only reach Subscription and sign out
 * Paying the invoice in full puts the clinic back to "active". The platform owner is never limited.
 */
class SubscriptionAccessService
{
    public const REMIND_DAYS_BEFORE = 3;
    public const GRACE_DAYS = 7;
    private const OPEN = ['issued', 'sent', 'overdue', 'partially_paid'];

    public function __construct(private PDO $db, private EmailService $mail)
    {
    }

    /** @return array{reminded:int,past_due:int,suspended:int} */
    public function run(?string $today = null): array
    {
        $today = $today ?? date('Y-m-d');
        $out = ['reminded' => 0, 'past_due' => 0, 'suspended' => 0];
        $in = implode(',', array_fill(0, count(self::OPEN), '?'));
        $s = $this->db->prepare("SELECT i.*, t.name AS tenant_name, t.subscription_status AS tenant_state
            FROM tenant_invoices i JOIN tenants t ON t.id = i.tenant_id
            WHERE i.status IN ($in) AND i.due_date IS NOT NULL AND COALESCE(t.status, 'active') = 'active'
              AND COALESCE(t.subscription_status, 'active') <> 'canceled'
            ORDER BY i.due_date");
        $s->execute(self::OPEN);
        $worst = [];
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $inv) {
            $days = (int) floor((strtotime($inv['due_date']) - strtotime($today)) / 86400);
            $id = $inv['id'];
            $owing = number_format((float) $inv['amount'] - (float) $inv['paid_amount'], 2);
            $label = htmlspecialchars((string) $inv['currency']) . ' $' . $owing . ' (invoice ' . htmlspecialchars((string) $inv['invoice_number']) . ')';
            $due = date('d M Y', strtotime($inv['due_date']));

            if ($days >= 0 && $days <= self::REMIND_DAYS_BEFORE && empty($inv['reminder_sent_at'])) {
                if ($this->email($inv['tenant_id'], 'Your Medix invoice is due ' . $due,
                    "<p>Your Medix subscription invoice $label is due on <strong>$due</strong>.</p><p>Please pay by bank transfer or M-PAiSA and report the payment under Administration &gt; Subscription.</p>", 'invoice_reminder')) {
                    $this->mark($id, 'reminder_sent_at');
                    $out['reminded']++;
                }
            }
            if ($days < 0) {
                $this->db->prepare("UPDATE tenant_invoices SET status = 'overdue', updated_at = CURRENT_TIMESTAMP WHERE id = ? AND status IN ('issued','sent')")->execute([$id]);
                $worst[$inv['tenant_id']] = max($worst[$inv['tenant_id']] ?? 0, 1);
                if (empty($inv['overdue_notice_sent_at'])) {
                    $this->email($inv['tenant_id'], 'Your Medix invoice is overdue',
                        "<p>Your Medix subscription invoice $label was due on <strong>$due</strong>.</p><p>Until it is paid your clinic can view records but not make changes. If it is still unpaid " . self::GRACE_DAYS . " days after the due date, access is suspended.</p>", 'invoice_overdue');
                    $this->mark($id, 'overdue_notice_sent_at');
                }
            }
            if ($days < -self::GRACE_DAYS) {
                $worst[$inv['tenant_id']] = 2;
                if (empty($inv['suspended_notice_sent_at'])) {
                    $this->email($inv['tenant_id'], 'Your Medix access is suspended',
                        "<p>Your clinic's access to Medix has been suspended because invoice $label, due on $due, is unpaid.</p><p>Pay it and report the payment under Administration &gt; Subscription. Access returns as soon as the payment is confirmed. Your data is kept safe.</p>", 'invoice_suspended');
                    $this->mark($id, 'suspended_notice_sent_at');
                }
            }
        }
        foreach ($worst as $tenantId => $level) {
            $state = $level === 2 ? 'suspended' : 'past_due';
            $cur = (string) $this->db->query("SELECT COALESCE(subscription_status,'active') FROM tenants WHERE id = " . $this->db->quote($tenantId))->fetchColumn();
            if ($cur !== $state && ($state === 'suspended' || in_array($cur, ['active', 'trial'], true))) {
                $this->db->prepare("UPDATE tenants SET subscription_status = ? WHERE id = ?")->execute([$state, $tenantId]);
                $out[$state]++;
            }
        }
        return $out;
    }

    /** After a payment: back to active unless another invoice is still past its due date. */
    public function reopenIfSettled(string $tenantId, ?string $today = null): bool
    {
        $today = $today ?? date('Y-m-d');
        $in = implode(',', array_fill(0, count(self::OPEN), '?'));
        $s = $this->db->prepare("SELECT COUNT(*) FROM tenant_invoices WHERE tenant_id = ? AND status IN ($in) AND due_date IS NOT NULL AND due_date < ?");
        $s->execute(array_merge([$tenantId], self::OPEN, [$today]));
        if ((int) $s->fetchColumn() > 0) {
            return false;
        }
        $u = $this->db->prepare("UPDATE tenants SET subscription_status = 'active' WHERE id = ? AND subscription_status IN ('past_due','suspended')");
        $u->execute([$tenantId]);
        return $u->rowCount() > 0;
    }

    /**
     * What a clinic administrator should be told in the app: the most urgent unpaid invoice that is
     * overdue or due within a week. Null when nothing needs attention.
     * @return array{level:string,text:string}|null  level is "due" or "late"
     */
    public function noticeFor(string $tenantId, ?string $today = null): ?array
    {
        $today = $today ?? date('Y-m-d');
        $in = implode(',', array_fill(0, count(self::OPEN), '?'));
        $s = $this->db->prepare("SELECT * FROM tenant_invoices WHERE tenant_id = ? AND status IN ($in) AND due_date IS NOT NULL AND due_date <= ? ORDER BY due_date ASC LIMIT 1");
        $s->execute(array_merge([$tenantId], self::OPEN, [date('Y-m-d', strtotime($today . ' +7 days'))]));
        $i = $s->fetch(PDO::FETCH_ASSOC);
        if (!$i) {
            return null;
        }
        $days = (int) floor((strtotime($i['due_date']) - strtotime($today)) / 86400);
        $owing = $i['currency'] . ' $' . number_format((float) $i['amount'] - (float) $i['paid_amount'], 2);
        $no = $i['invoice_number'] ?: 'your invoice';
        if ($days < 0) {
            $left = self::GRACE_DAYS + $days;
            $tail = $left > 0 ? " Access is suspended in {$left} day" . ($left === 1 ? '' : 's') . ' if it stays unpaid.' : ' Access is suspended until it is paid.';
            return ['level' => 'late', 'text' => "Invoice {$no} ({$owing}) was due on " . date('d M', strtotime($i['due_date'])) . '.' . $tail];
        }
        $when = $days === 0 ? 'today' : ($days === 1 ? 'tomorrow' : "in {$days} days");
        return ['level' => 'due', 'text' => "Invoice {$no} ({$owing}) is due {$when}."];
    }

    private function mark(string $invoiceId, string $col): void
    {
        $this->db->prepare("UPDATE tenant_invoices SET {$col} = ? WHERE id = ?")->execute([date('Y-m-d H:i:s'), $invoiceId]);
    }

    private function email(string $tenantId, string $subject, string $inner, string $type): bool
    {
        $s = $this->db->prepare("SELECT email, billing_email FROM tenants WHERE id = ? LIMIT 1");
        $s->execute([$tenantId]);
        $t = $s->fetch(PDO::FETCH_ASSOC) ?: [];
        $to = trim((string) (($t['billing_email'] ?? '') ?: ($t['email'] ?? '')));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }
        $html = '<div style="font-family:system-ui,Arial,sans-serif;width:100%;max-width:560px;margin:0;color:#0f172a"><p style="margin:0 0 12px"><strong style="color:#164487;font-size:18px">Medix</strong> <span style="color:#64748b;font-size:12px">by Nuvis Technologies</span></p>' . $inner . '</div>';
        return (bool) ($this->mail->sendPlatformEmail($to, $subject, $html, $type)['success'] ?? false);
    }
}
