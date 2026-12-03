<?php

namespace Tests\Feature;

use App\Services\RegistrationDocumentText;
use Dompdf\Dompdf;
use RuntimeException;
use Tests\TestCase;

class RegistrationDocumentTextTest extends TestCase
{
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    public function test_embedded_pdf_text_is_read_without_ocr_dependencies(): void
    {
        config(['registration-documents.ocr.enabled' => false]);
        $pdf = new Dompdf;
        $pdf->loadHtml('<h1>OFFICIAL RECEIPT</h1><p>RECEIVED FROM: JUAN DELA CRUZ</p><p>ADDRESS: 123 MANILA</p><p>PLATE NO: ABC 1234</p><p>FILE NO: 123456789012345</p>');
        $pdf->render();

        $text = app(RegistrationDocumentText::class)->extract($this->temporaryFile($pdf->output()), 'application/pdf');

        $this->assertStringContainsString('JUAN DELA CRUZ', $text);
        $this->assertStringContainsString('ABC 1234', $text);
    }

    public function test_scan_with_only_native_footer_text_still_requires_ocr(): void
    {
        config(['registration-documents.ocr.enabled' => false]);
        $pdf = new Dompdf;
        $pdf->loadHtml('<img src="data:image/png;base64,'.base64_encode($this->png()).'"><p>Electronically generated and verified through GLS 2026.</p>');
        $pdf->render();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('needs OCR');

        app(RegistrationDocumentText::class)->extract($this->temporaryFile($pdf->output()), 'application/pdf');
    }

    public function test_partial_certificate_text_without_engine_and_chassis_still_requires_ocr(): void
    {
        config(['registration-documents.ocr.enabled' => false]);
        $pdf = new Dompdf;
        $pdf->loadHtml('<h1>CERTIFICATE OF REGISTRATION</h1><p>OWNER NAME: JUAN DELA CRUZ</p><p>ADDRESS: 123 MANILA</p><p>PLATE NO: ABC 1234</p><p>FILE NO: 123456789012345</p>');
        $pdf->render();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('needs OCR');

        app(RegistrationDocumentText::class)->extract($this->temporaryFile($pdf->output()), 'application/pdf');
    }

    public function test_pdf_page_limit_is_enforced_even_when_it_contains_embedded_text(): void
    {
        config(['registration-documents.ocr.max_pages' => 1]);
        $pdf = new Dompdf;
        $pdf->loadHtml('<p>First page</p><p style="page-break-before: always">Second page</p>');
        $pdf->render();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('exceeds 1 pages');

        app(RegistrationDocumentText::class)->extract($this->temporaryFile($pdf->output()), 'application/pdf');
    }

    public function test_image_cannot_pass_when_local_ocr_is_disabled(): void
    {
        config(['registration-documents.ocr.enabled' => false]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('needs OCR');

        app(RegistrationDocumentText::class)->extract($this->temporaryFile($this->png()), 'image/png');
    }

    public function test_missing_ocr_executable_fails_with_an_actionable_message(): void
    {
        config([
            'registration-documents.ocr.enabled' => true,
            'registration-documents.ocr.tesseract' => storage_path('missing-ocr-tool/tesseract.exe'),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('REGISTRATION_OCR_TESSERACT');

        app(RegistrationDocumentText::class)->extract($this->temporaryFile($this->png()), 'image/png');
    }

    public function test_unreadable_images_are_rejected_before_ocr_runs(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('image is unreadable');

        app(RegistrationDocumentText::class)->extract($this->temporaryFile('not an image'), 'image/png');
    }

    private function temporaryFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'registration-text-');
        file_put_contents($path, $contents);
        $this->temporaryFiles[] = $path;

        return $path;
    }

    private function png(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jBFAAAAAASUVORK5CYII=');
    }
}
