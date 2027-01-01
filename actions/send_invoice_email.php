<?php
require_once __DIR__ . '/../core/SessionBootstrap.php';

use ClinicFlow\Shared\Container;
use ClinicFlow\Services\EmailService;
use ClinicFlow\Shared\Logger;

if (empty($_SESSION['authenticated'])) {
    header('Location: ../login.php');
    exit;
}

require_once __DIR__ . '/../includes/security.php';

// Sending is a change, so it only happens from a form post that carries the page's token.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !verifyCsrfToken($_POST['csrf_token'] ?? null)) {
    setToast('Not sent', 'That request expired. Reload the page and try again.', 'error');
    header('Location: ../billing.php');
    exit;
}

$pdo = getDB();
$currentTenantId = \ClinicFlow\Shared\TenantContext::getTenantId();
$invoiceId = trim((string) ($_POST['invoice_id'] ?? ''));
$recipientEmail = trim((string) ($_POST['email'] ?? ''));

try {
    if ($invoiceId === '') {
        throw new \Exception('Invoice ID is required.');
    }
    $stmt = $pdo->prepare("SELECT i.*, p.email AS patient_email FROM invoices i LEFT JOIN patients p ON i.patient_id = p.id AND p.tenant_id = i.tenant_id WHERE (i.id = ? OR i.invoice_number = ?) AND i.tenant_id = ?");
    $stmt->execute([$invoiceId, $invoiceId, $currentTenantId]);
    $invoice = $stmt->fetch();
    if (!$invoice) {
        throw new \Exception('Invoice record not found for active clinic.');
    }
    if ($recipientEmail === '') {
        $recipientEmail = (string) ($invoice['patient_email'] ?? '');
    }
    if ($recipientEmail === '' || !filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        throw new \Exception('Enter a valid email address for this patient.');
    }

    $emailService = Container::getInstance()->get(EmailService::class);
    if ($emailService->sendInvoiceEmail($recipientEmail, $invoice)) {
        setToast('Email sent', 'Invoice ' . $invoice['invoice_number'] . ' sent to ' . $recipientEmail . '.');
    } else {
        throw new \Exception('Failed to send the email. Please check your email settings.');
    }
} catch (\Throwable $e) {
    Container::getInstance()->get(Logger::class)->error('Send invoice email error: ' . $e->getMessage());
    setToast('Not sent', $e->getMessage(), 'error');
}

header('Location: ' . nxSafeReferer('../billing.php'));
exit;
