<?php
/**
 * Shows (or downloads) a clinical document as a PDF: the same file that is attached to the email.
 * Made in memory for the signed-in clinic only; nothing is stored on the server.
 *
 *   actions/document_pdf.php?type=lab_request|medical_certificate|prescription|invoice|receipt&id=...[&patient_id=..&visit_id=..][&download=1]
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security.php';
require_once __DIR__ . '/../includes/autoloader.php';
require_once __DIR__ . '/../includes/document_pdf.php';

requireAuth();

$pdo = getDB();
// Clinical documents need clinical access, billing documents need billing access.
$type = strtolower(trim((string) ($_GET['type'] ?? '')));
$module = in_array($type, ['invoice', 'receipt'], true) ? 'billing' : 'encounters';
if (!nxCan($module, 'view')) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'You do not have access to this document.';
    exit;
}
try {
    $pdf = nxBuildDocumentPdf(
        $pdo,
        trim((string) ($_GET['type'] ?? '')),
        trim((string) ($_GET['id'] ?? '')),
        trim((string) ($_GET['patient_id'] ?? '')),
        trim((string) ($_GET['visit_id'] ?? ''))
    );
    if ($pdf === null) { throw new \RuntimeException('That kind of document has no PDF.'); }
} catch (\Throwable $e) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'This document could not be prepared: ' . $e->getMessage();
    exit;
}

header('Content-Type: application/pdf');
header('Content-Disposition: ' . (!empty($_GET['download']) ? 'attachment' : 'inline') . '; filename="' . preg_replace('/[^A-Za-z0-9._-]+/', '_', $pdf['filename']) . '"');
header('Content-Length: ' . strlen($pdf['bytes']));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
echo $pdf['bytes'];
