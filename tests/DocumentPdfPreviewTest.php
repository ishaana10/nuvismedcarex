<?php
declare(strict_types=1);

namespace ClinicFlow\Tests;

use PHPUnit\Framework\TestCase;

/** The PDF preview window: wired on every printable document, guarded like the email action, never stored. */
final class DocumentPdfPreviewTest extends TestCase
{
    private string $root;
    protected function setUp(): void { $this->root = dirname(__DIR__); }

    public function testEveryPrintPageHasAPreviewButtonAndTheWindow(): void
    {
        foreach (['print_medical_certificate.php', 'print_prescription.php', 'print_lab_order.php', 'print_invoice.php', 'print_receipt.php'] as $f) {
            $src = (string) file_get_contents("{$this->root}/$f");
            $this::assertStringContainsString('data-nx-pdf="actions/document_pdf.php?type=', $src, $f);
            $this::assertStringContainsString("includes/pdf_preview.php", $src, $f);
        }
    }

    public function testPdfEndpointChecksAccessByKindOfDocument(): void
    {
        $src = (string) file_get_contents("{$this->root}/actions/document_pdf.php");
        $this::assertStringContainsString('requireAuth()', $src);
        $this::assertStringContainsString("nxCan(\$module, 'view')", $src);
        $this::assertStringContainsString("['invoice', 'receipt'], true) ? 'billing' : 'encounters'", $src);
    }

    public function testEmailAndPreviewBuildTheSameFile(): void
    {
        $this::assertStringContainsString('nxBuildDocumentPdf(', (string) file_get_contents("{$this->root}/actions/send_email.php"));
        $this::assertStringContainsString('nxBuildDocumentPdf(', (string) file_get_contents("{$this->root}/actions/document_pdf.php"));
    }

    public function testPdfIsNeverWrittenToDisk(): void
    {
        foreach (['actions/document_pdf.php', 'actions/send_email.php', 'includes/document_pdf.php', 'src/Services/DocumentPdfService.php', 'src/Services/EmailService.php'] as $f) {
            $src = (string) file_get_contents("{$this->root}/$f");
            $this::assertDoesNotMatchRegularExpression('/file_put_contents|fopen\(|tempnam|move_uploaded_file/', $src, $f);
        }
    }

    public function testPreviewFrameOnlyOpensThisSite(): void
    {
        $js = (string) file_get_contents("{$this->root}/assets/js/actions.js");
        $this::assertStringContainsString('u.origin !== window.location.origin', $js);
    }
}
