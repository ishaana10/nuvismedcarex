<?php

namespace ClinicFlow\Services;

use PDO;

/**
 * The emails around registering a clinic:
 *  - a notice to the platform owner that a clinic was registered, and
 *  - a link to the clinic's own contact address to confirm it is theirs.
 */
final class TenantNotificationService
{
    public const LINK_DAYS = 7;

    public function __construct(private PDO $db, private EmailService $mail)
    {
    }

    /**
     * Tell the owners a clinic was registered and send the clinic its confirmation link.
     *
     * @param array<string,mixed> $tenant id, name, code, plan, email
     * @param list<string> $ownerEmails who is told (the developer who registered it, plus any monitor addresses)
     * @return array{owner_notified:bool, verification:array{sent:bool,message:string}}
     */
    public function clinicRegistered(array $tenant, string $registeredBy, array $ownerEmails, string $baseUrl): array
    {
        $ownerOk = false;
        $name = htmlspecialchars((string) $tenant['name']);
        $rows = [
            'Clinic' => $name,
            'Clinic ID' => htmlspecialchars((string) $tenant['id']),
            'Code' => htmlspecialchars((string) ($tenant['code'] ?? '')),
            'Plan' => htmlspecialchars((string) ($tenant['plan'] ?? '')),
            'Contact email' => htmlspecialchars((string) ($tenant['email'] ?? '') ?: 'none given'),
            'Registered by' => htmlspecialchars($registeredBy),
            'When' => date('j M Y, g:i A'),
        ];
        $table = '';
        foreach ($rows as $k => $v) {
            $table .= "<tr><td style='padding:6px 12px 6px 0;color:#64748b'>$k</td><td style='padding:6px 0;font-weight:600'>$v</td></tr>";
        }
        $body = $this->wrap('A clinic was registered', "<table style='font-size:14px;border-collapse:collapse'>$table</table>");
        foreach (array_unique(array_filter($ownerEmails)) as $to) {
            $res = $this->mail->sendPlatformEmail($to, 'New clinic registered: ' . $tenant['name'], $body, 'clinic_registered');
            $ownerOk = $ownerOk || $res['success'];
        }

        return [
            'owner_notified' => $ownerOk,
            'verification' => $this->sendVerification((string) $tenant['id'], $baseUrl),
        ];
    }

    /**
     * True when this person must confirm the clinic's email before signing in: the clinic registered
     * itself, has not confirmed yet, and the person is not the platform's Developer.
     */
    public function signInBlocked(string $tenantId, string $role): bool
    {
        if ($tenantId === '' || strcasecmp($role, 'Developer') === 0) {
            return false;
        }
        try {
            $s = $this->db->prepare("SELECT email_verification_required, email_verified_at FROM tenants WHERE id = ? LIMIT 1");
            $s->execute([$tenantId]);
            $t = $s->fetch(PDO::FETCH_ASSOC);
            return $t && (int) $t['email_verification_required'] === 1 && empty($t['email_verified_at']);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Make a fresh link and email it to the clinic's contact address. */
    public function sendVerification(string $tenantId, string $baseUrl): array
    {
        $stmt = $this->db->prepare("SELECT name, email, email_verified_at FROM tenants WHERE id = ? LIMIT 1");
        $stmt->execute([$tenantId]);
        $t = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$t) {
            return ['sent' => false, 'message' => 'Clinic not found.'];
        }
        $email = trim((string) ($t['email'] ?? ''));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['sent' => false, 'message' => 'The clinic has no valid contact email, so nothing was sent.'];
        }
        if (!empty($t['email_verified_at'])) {
            return ['sent' => false, 'message' => 'This email address is already confirmed.'];
        }

        $token = bin2hex(random_bytes(24));
        $upd = $this->db->prepare("UPDATE tenants SET email_verify_hash = ?, email_verify_expires = ? WHERE id = ?");
        $upd->execute([hash('sha256', $token), date('Y-m-d H:i:s', time() + self::LINK_DAYS * 86400), $tenantId]);

        $link = rtrim($baseUrl, '/') . '/verify_clinic_email.php?token=' . $token;
        $clinic = htmlspecialchars((string) $t['name']);
        $inner = "<p>Welcome to Medix. <strong>$clinic</strong> has been registered.</p>"
            . "<p>Please confirm that this is the right email address for the clinic:</p>"
            . "<p style='margin:24px 0'><a href='" . htmlspecialchars($link) . "' style='background:#164487;color:#fff;padding:12px 22px;border-radius:10px;text-decoration:none;font-weight:600'>Confirm email address</a></p>"
            . "<p style='font-size:13px;color:#64748b'>The link works for " . self::LINK_DAYS . " days. If the button does not open, copy this address into your browser:<br>"
            . "<span style='word-break:break-all'>" . htmlspecialchars($link) . "</span></p>"
            . "<p style='font-size:13px;color:#64748b'>If you did not expect this message, you can ignore it.</p>";
        $res = $this->mail->sendPlatformEmail($email, 'Confirm your clinic email - Medix', $this->wrap('Confirm your email address', $inner), 'clinic_verify');

        return $res['success']
            ? ['sent' => true, 'message' => "Confirmation link sent to $email."]
            : ['sent' => false, 'message' => 'The confirmation email could not be sent: ' . ($res['error'] ?? 'unknown error')];
    }

    /** Use a link. Returns the clinic name when it was valid. */
    public function confirm(string $token): ?string
    {
        if (!preg_match('/^[a-f0-9]{48}$/', $token)) {
            return null;
        }
        $stmt = $this->db->prepare("SELECT id, name, email_verify_expires FROM tenants WHERE email_verify_hash = ? LIMIT 1");
        $stmt->execute([hash('sha256', $token)]);
        $t = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$t || empty($t['email_verify_expires']) || strtotime((string) $t['email_verify_expires']) < time()) {
            return null;
        }
        $upd = $this->db->prepare("UPDATE tenants SET email_verified_at = ?, email_verify_hash = NULL, email_verify_expires = NULL WHERE id = ?");
        $upd->execute([date('Y-m-d H:i:s'), $t['id']]);
        return (string) $t['name'];
    }

    private function wrap(string $title, string $inner): string
    {
        return "<div style='font-family:Arial,sans-serif;width:100%;max-width:600px;margin:0;box-sizing:border-box;padding:20px;border:1px solid #e2e8f0;border-radius:12px'>"
            . "<h2 style='color:#164487;margin:0 0 4px'>Medix</h2>"
            . "<p style='color:#64748b;font-size:13px;margin:0 0 12px'>by Nuvis Technologies</p>"
            . "<hr style='border:0;border-top:1px solid #e2e8f0;margin:12px 0'>"
            . "<h3 style='margin:12px 0'>" . htmlspecialchars($title) . "</h3>$inner</div>";
    }
}
