<?php

namespace Tests\Feature;

use App\Services\RegistrationDocumentText;
use App\Services\RegistrationDocumentVerification;
use Dompdf\Dompdf;
use RuntimeException;
use Smalot\PdfParser\Exception\MissingCatalogException;
use Smalot\PdfParser\Parser;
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

    public function test_out_of_order_pdf_text_stream_is_reordered_visually_without_ocr(): void
    {
        config(['registration-documents.ocr.enabled' => false]);

        // Reproduce an LTO LTMS digital Official Receipt PDF where the content stream emits
        // the address before RECEIVED FROM and the customer name after PAYMENT DETAILS,
        // even though their visual (x, y) coordinates place them directly under their labels.
        $stream = implode("\n", [
            'BT /F1 12 Tf 1 0 0 1 106 620 Tm (OFFICIAL RECEIPT) Tj ET',
            'BT /F1 12 Tf 1 0 0 1 260 620 Tm (0716-000001566292) Tj ET',
            'BT /F1 10 Tf 1 0 0 1 106 550 Tm (Roxas South Sitio Tapon, Tabunok, Tabuelan, 6044, Cebu) Tj ET',
            'BT /F1 9 Tf 1 0 0 1 106 602 Tm (RECEIVED FROM \\(Last Name, First Name Middle Name\\)) Tj ET',
            'BT /F1 9 Tf 1 0 0 1 106 566 Tm (ADDRESS \\(No. Street, Barangay, Municipality, Zip Code, Province\\)) Tj ET',
            'BT /F1 10 Tf 1 0 0 1 106 490 Tm (PAYMENT DETAILS) Tj ET',
            'BT /F1 10 Tf 1 0 0 1 320 490 Tm (BREAKDOWN OF PAYMENT) Tj ET',
            'BT /F1 10 Tf 1 0 0 1 106 586 Tm (GUMADLAS, JEZREEL DUMASIG) Tj ET',
            'BT /F1 9 Tf 1 0 0 1 106 528 Tm (TIN \\(Tax Identification Number\\)) Tj ET',
            'BT /F1 14 Tf 1 0 0 1 112 452 Tm (Plate No:) Tj ET',
            'BT /F1 14 Tf 1 0 0 1 182 452 Tm (GBQ 7885) Tj ET',
            'BT /F1 10 Tf 1 0 0 1 310 452 Tm (MVUC) Tj ET',
            'BT /F1 10 Tf 1 0 0 1 415 452 Tm (PHP 6,000.00) Tj ET',
            'BT /F1 10 Tf 1 0 0 1 140 434 Tm (File No:) Tj ET',
            'BT /F1 10 Tf 1 0 0 1 182 434 Tm (071626009293297) Tj ET',
            'BT /F1 10 Tf 1 0 0 1 310 434 Tm (Transfer Fee) Tj ET',
            'BT /F1 10 Tf 1 0 0 1 415 434 Tm (PHP 50.00) Tj ET',
            'BT /F1 10 Tf 1 0 0 1 148 370 Tm (Color:) Tj ET',
            'BT /F1 10 Tf 1 0 0 1 182 370 Tm (TITANIUM GRAY METALLIC) Tj ET',
            'BT /F1 10 Tf 1 0 0 1 124 352 Tm (Year Model:) Tj ET',
            'BT /F1 10 Tf 1 0 0 1 182 352 Tm (2026) Tj ET',
        ]);
        $pdfPath = $this->temporaryFile($this->buildMinimalPdf($stream));

        // Confirm raw stream order really would fail extraction without visual reordering.
        $rawText = (new Parser)->parseFile($pdfPath)->getText();
        $rawFields = app(RegistrationDocumentVerification::class)->extractFields($rawText);
        $this->assertSame([], $rawFields['customer'] ?? []);

        $text = app(RegistrationDocumentText::class)->extract($pdfPath, 'application/pdf');
        $fields = app(RegistrationDocumentVerification::class)->extractFields($text);

        $this->assertSame(['GUMADLAS, JEZREEL DUMASIG'], $fields['customer'] ?? []);
        $this->assertSame(['Roxas South Sitio Tapon, Tabunok, Tabuelan, 6044, Cebu'], $fields['address'] ?? []);
        $this->assertSame(['GBQ 7885'], $fields['plate_assignment'] ?? []);
        $this->assertSame(['071626009293297'], $fields['mv_file_no'] ?? []);
        $this->assertSame(['TITANIUM GRAY METALLIC'], $fields['color'] ?? []);

        app(RegistrationDocumentVerification::class)->validateDocument(
            $pdfPath,
            'application/pdf',
            'or.pdf',
            'official_receipt',
            [
                'customer' => 'JEZREEL DUMASIG GUMADLAS',
                'engine_no' => '3A92UMX3741',
                'chassis_no' => 'PAEA13RJTSA020867',
                'color' => 'TITANIUM GRAY METALLIC',
            ],
            'official_receipt'
        );
    }

    public function test_pdf_with_incomplete_embedded_values_falls_back_to_local_ocr(): void
    {
        $privateTesseract = storage_path('app/private/ocr-tools/tesseract/tesseract'.(PHP_OS_FAMILY === 'Windows' ? '.exe' : ''));
        $privatePdftoppm = storage_path('app/private/ocr-tools/poppler/bin/pdftoppm'.(PHP_OS_FAMILY === 'Windows' ? '.exe' : ''));
        if (! is_file($privateTesseract) || ! is_file($privatePdftoppm)) {
            $this->markTestSkipped('Local Tesseract and Poppler tools are required.');
        }

        // Render visual OR content into an image, plus an incomplete native text overlay that
        // has the labels (RECEIVED FROM / ADDRESS / PLATE NO / FILE NO) but blank customer value.
        $im = imagecreatetruecolor(1200, 700);
        imagefill($im, 0, 0, 0xFFFFFF);
        $black = imagecolorallocate($im, 0, 0, 0);
        $font = 'C:/Windows/Fonts/arialbd.ttf';
        if (is_file($font) && function_exists('imagettftext')) {
            imagettftext($im, 28, 0, 60, 90, $black, $font, 'OFFICIAL RECEIPT');
            imagettftext($im, 20, 0, 60, 160, $black, $font, 'RECEIVED FROM');
            imagettftext($im, 24, 0, 60, 210, $black, $font, 'GUMADLAS, JEZREEL DUMASIG');
            imagettftext($im, 20, 0, 60, 280, $black, $font, 'ADDRESS');
            imagettftext($im, 20, 0, 60, 330, $black, $font, 'ROXAS SOUTH SITIO TAPON, TABUNOK, TABUELAN, 6044, CEBU');
            imagettftext($im, 22, 0, 60, 410, $black, $font, 'PLATE NO: GBQ 7885');
            imagettftext($im, 22, 0, 60, 470, $black, $font, 'FILE NO: 071626009293297');
        } else {
            imagestring($im, 5, 60, 60, 'OFFICIAL RECEIPT', $black);
            imagestring($im, 5, 60, 120, 'RECEIVED FROM: GUMADLAS, JEZREEL DUMASIG', $black);
            imagestring($im, 5, 60, 180, 'ADDRESS: ROXAS SOUTH, TABUELAN, 6044, CEBU', $black);
            imagestring($im, 5, 60, 240, 'PLATE NO: GBQ 7885', $black);
            imagestring($im, 5, 60, 300, 'FILE NO: 071626009293297', $black);
        }
        ob_start();
        imagepng($im);
        $pngData = ob_get_clean();
        imagedestroy($im);

        $pdf = new Dompdf;
        $pdf->loadHtml(
            '<img src="data:image/png;base64,'.base64_encode($pngData).'" style="width:100%">'
            .'<div style="font-size:1px;color:#ffffff">OFFICIAL RECEIPT RECEIVED FROM ADDRESS PLATE NO FILE NO</div>'
        );
        $pdf->render();
        $pdfPath = $this->temporaryFile($pdf->output());

        config(['registration-documents.ocr.enabled' => true]);
        $text = app(RegistrationDocumentText::class)->extract($pdfPath, 'application/pdf');
        $fields = app(RegistrationDocumentVerification::class)->extractFields($text);

        $this->assertSame(['GUMADLAS, JEZREEL DUMASIG'], $fields['customer'] ?? []);
        $this->assertSame(['GBQ 7885'], $fields['plate_assignment'] ?? []);
        $this->assertSame(['071626009293297'], $fields['mv_file_no'] ?? []);
    }

    public function test_pdf_where_pdfparser_throws_missing_catalog_falls_back_to_local_ocr(): void
    {
        $privateTesseract = storage_path('app/private/ocr-tools/tesseract/tesseract'.(PHP_OS_FAMILY === 'Windows' ? '.exe' : ''));
        $privatePdftoppm = storage_path('app/private/ocr-tools/poppler/bin/pdftoppm'.(PHP_OS_FAMILY === 'Windows' ? '.exe' : ''));
        if (! is_file($privateTesseract) || ! is_file($privatePdftoppm)) {
            $this->markTestSkipped('Local Tesseract and Poppler tools are required.');
        }

        // Build a valid PDF that Poppler renders cleanly while Smalot\PdfParser::parseFile()
        // returns a Document whose getPages() throws MissingCatalogException — the same
        // failure mode hit by scanned PDFs whose catalog/page objects PdfParser cannot enumerate.
        $pdfPath = $this->temporaryFile($this->buildPdfWithoutTypeEntries(implode("\n", [
            'BT /F1 18 Tf 1 0 0 1 60 720 Tm (CERTIFICATE OF REGISTRATION) Tj ET',
            'BT /F1 12 Tf 1 0 0 1 60 680 Tm (PLATE NO: GBQ 7885) Tj ET',
            'BT /F1 12 Tf 1 0 0 1 60 655 Tm (ENGINE NO: 3A92UMX3741) Tj ET',
            'BT /F1 12 Tf 1 0 0 1 60 630 Tm (CHASSIS NO: PAEA13RJTSA020867) Tj ET',
            'BT /F1 12 Tf 1 0 0 1 60 605 Tm (FILE NO: 071626009293297) Tj ET',
            'BT /F1 12 Tf 1 0 0 1 60 580 Tm (OWNER NAME: JEZREEL DUMASIG GUMADLAS) Tj ET',
            'BT /F1 12 Tf 1 0 0 1 60 555 Tm (ADDRESS: ROXAS SOUTH SITIO TAPON, TABUNOK, TABUELAN, CEBU, 6044) Tj ET',
        ])));

        // Confirm parseFile() succeeds while getPages() throws MissingCatalogException.
        $parsed = (new Parser)->parseFile($pdfPath);
        try {
            $parsed->getPages();
            $this->fail('Expected Smalot\PdfParser::getPages() to throw MissingCatalogException.');
        } catch (MissingCatalogException) {
            // Expected.
        }

        config(['registration-documents.ocr.enabled' => true]);
        $text = app(RegistrationDocumentText::class)->extract($pdfPath, 'application/pdf');
        $fields = app(RegistrationDocumentVerification::class)->extractFields($text);

        $this->assertSame(['JEZREEL DUMASIG GUMADLAS'], $fields['customer'] ?? []);
        $this->assertSame(['GBQ 7885'], $fields['plate_assignment'] ?? []);
        $this->assertSame(['3A92UMX3741'], $fields['engine_no'] ?? []);
        $this->assertSame(['PAEA13RJTSA020867'], $fields['chassis_no'] ?? []);
        $this->assertSame(['071626009293297'], $fields['mv_file_no'] ?? []);
    }

    public function test_malformed_scanned_pdf_extracts_embedded_jpeg_when_pdftoppm_fails(): void
    {
        $privateTesseract = storage_path('app/private/ocr-tools/tesseract/tesseract'.(PHP_OS_FAMILY === 'Windows' ? '.exe' : ''));
        if (! is_file($privateTesseract)) {
            $this->markTestSkipped('Local Tesseract tool is required.');
        }

        // Render a plain CR scan without any logo, border, colored background, or title banner.
        $im = imagecreatetruecolor(1200, 900);
        imagefill($im, 0, 0, 0xFFFFFF);
        $black = imagecolorallocate($im, 0, 0, 0);
        $font = 'C:/Windows/Fonts/arialbd.ttf';
        if (is_file($font) && function_exists('imagettftext')) {
            imagettftext($im, 20, 0, 60, 120, $black, $font, 'PLATE NO: GNV 6070');
            imagettftext($im, 20, 0, 60, 180, $black, $font, 'ENGINE NO: BHE15MFZT9B00024343');
            imagettftext($im, 20, 0, 60, 240, $black, $font, 'CHASSIS NO: LB3KX1SG2VS011510');
            imagettftext($im, 20, 0, 60, 300, $black, $font, 'FILE NO: 071626009295253');
            imagettftext($im, 20, 0, 60, 360, $black, $font, 'COLOR: CLOUD WHITE');
            imagettftext($im, 20, 0, 60, 440, $black, $font, "OWNER'S NAME");
            imagettftext($im, 24, 0, 60, 490, $black, $font, 'COLLIN LIM GO');
            imagettftext($im, 20, 0, 60, 560, $black, $font, "OWNER'S ADDRESS");
            imagettftext($im, 20, 0, 60, 610, $black, $font, '369E, MOLAVE STREET, CAMPUTHAW, CEBU CITY, CEBU, 6000');
        } else {
            imagestring($im, 5, 60, 100, 'PLATE NO: GNV 6070', $black);
            imagestring($im, 5, 60, 150, 'ENGINE NO: BHE15MFZT9B00024343', $black);
            imagestring($im, 5, 60, 200, 'CHASSIS NO: LB3KX1SG2VS011510', $black);
            imagestring($im, 5, 60, 250, 'FILE NO: 071626009295253', $black);
            imagestring($im, 5, 60, 300, 'OWNER NAME: COLLIN LIM GO', $black);
            imagestring($im, 5, 60, 350, 'ADDRESS: 369E MOLAVE ST, CEBU CITY, 6000', $black);
        }
        ob_start();
        imagejpeg($im, null, 90);
        $jpg = ob_get_clean();
        imagedestroy($im);

        // Broken PDF structure (missing xref/trailer) that causes pdftoppm to exit with code 1.
        $brokenPdf = "%PDF-1.4\n1 0 obj\n<< /Subtype /Image /Filter /DCTDecode /Length ".strlen($jpg)." >>\nstream\n{$jpg}\nendstream\nendobj\n";
        $pdfPath = $this->temporaryFile($brokenPdf);

        config(['registration-documents.ocr.enabled' => true]);
        $text = app(RegistrationDocumentText::class)->extract($pdfPath, 'application/pdf');
        $fields = app(RegistrationDocumentVerification::class)->extractFields($text);

        $this->assertSame(['COLLIN LIM GO'], $fields['customer'] ?? []);
        $this->assertSame(['GNV 6070'], $fields['plate_assignment'] ?? []);
        $this->assertSame(['BHE15MFZT9B00024343'], $fields['engine_no'] ?? []);
        $this->assertSame(['LB3KX1SG2VS011510'], $fields['chassis_no'] ?? []);
        $this->assertSame(['071626009295253'], $fields['mv_file_no'] ?? []);
    }

    public function test_plain_embedded_pdf_without_or_cr_banner_reads_fields_without_ocr(): void
    {
        config(['registration-documents.ocr.enabled' => false]);
        $pdf = new Dompdf;
        $pdf->loadHtml(
            '<p>OWNER NAME: COLLIN LIM GO</p>'
            .'<p>ADDRESS: 369E MOLAVE STREET, CEBU CITY, 6000</p>'
            .'<p>PLATE NO: GNV 6070</p>'
            .'<p>FILE NO: 071626009295253</p>'
            .'<p>ENGINE NO: BHE15MFZT9B00024343</p>'
            .'<p>CHASSIS NO: LB3KX1SG2VS011510</p>'
            .'<p>COLOR: CLOUD WHITE</p>'
        );
        $pdf->render();
        $pdfPath = $this->temporaryFile($pdf->output());

        $verifier = app(RegistrationDocumentVerification::class);
        $verifier->validateDocument(
            $pdfPath,
            'application/pdf',
            'cr.pdf',
            'certificate_of_registration',
            [
                'customer' => 'COLLIN LIM GO',
                'engine_no' => 'BHE15MFZT9B00024343',
                'chassis_no' => 'LB3KX1SG2VS011510',
                'color' => 'CLOUD WHITE',
            ],
            'certificate_of_registration'
        );
        $this->addToAssertionCount(1);
    }

    public function test_searchable_pdf_with_hidden_3tr_text_and_ink_overlay_uses_visual_ocr_instead_of_hidden_text(): void
    {
        $privateTesseract = storage_path('app/private/ocr-tools/tesseract/tesseract'.(PHP_OS_FAMILY === 'Windows' ? '.exe' : ''));
        $privatePdftoppm = storage_path('app/private/ocr-tools/poppler/bin/pdftoppm'.(PHP_OS_FAMILY === 'Windows' ? '.exe' : ''));
        if (! is_file($privateTesseract) || ! is_file($privatePdftoppm)) {
            $this->markTestSkipped('Local Tesseract and Poppler tools are required.');
        }

        // Build a scanned CR image (same 2423x3430 aspect / page-sized scan) with clean text.
        $im = imagecreatetruecolor(1200, 900);
        imagefill($im, 0, 0, 0xFFFFFF);
        $black = imagecolorallocate($im, 0, 0, 0);
        $font = 'C:/Windows/Fonts/arialbd.ttf';
        if (is_file($font) && function_exists('imagettftext')) {
            imagettftext($im, 20, 0, 60, 120, $black, $font, 'PLATE NO: GNV 6070');
            imagettftext($im, 20, 0, 60, 200, $black, $font, 'ENGINE NO: BHE15MFZT9B00024343');
            imagettftext($im, 20, 0, 60, 280, $black, $font, 'CHASSIS NO: LB3KX1SG2VS011510');
            imagettftext($im, 20, 0, 60, 360, $black, $font, 'FILE NO: 071626009295253');
            imagettftext($im, 20, 0, 60, 440, $black, $font, 'COLOR: CLOUD WHITE');
            imagettftext($im, 20, 0, 60, 520, $black, $font, "OWNER'S NAME");
            imagettftext($im, 24, 0, 60, 570, $black, $font, 'COLLIN LIM GO');
            imagettftext($im, 20, 0, 60, 640, $black, $font, "OWNER'S ADDRESS");
            imagettftext($im, 20, 0, 60, 690, $black, $font, '369E, MOLAVE STREET, CAMPUTHAW, CEBU CITY, CEBU, 6000');
        } else {
            imagestring($im, 5, 60, 100, 'PLATE NO: GNV 6070', $black);
            imagestring($im, 5, 60, 180, 'ENGINE NO: BHE15MFZT9B00024343', $black);
            imagestring($im, 5, 60, 260, 'CHASSIS NO: LB3KX1SG2VS011510', $black);
            imagestring($im, 5, 60, 340, 'FILE NO: 071626009295253', $black);
            imagestring($im, 5, 60, 420, 'COLOR: CLOUD WHITE', $black);
            imagestring($im, 5, 60, 500, 'OWNER NAME: COLLIN LIM GO', $black);
            imagestring($im, 5, 60, 580, 'ADDRESS: 369E MOLAVE ST, CEBU CITY, 6000', $black);
        }
        ob_start();
        imagejpeg($im, null, 92);
        $jpg = ob_get_clean();
        imagedestroy($im);

        // Combine: (1) full-page scanned JPEG, (2) invisible `3 Tr` searchable OCR layer with the
        // original unmodified ENGINE NO., and (3) Chrome-style `/GOOG:INKIsInker` black redaction
        // covering the ENGINE NO. digits on top of the scan (exact structure of Chrome-edited CR PDFs).
        $imgStream = 'q 600 0 0 450 0 0 cm /Im1 Do Q';
        $hiddenOcrStream = implode("\n", [
            'BT /F1 12 Tf 3 Tr 1 0 0 1 30 390 Tm (PLATE NO.: GNV 6070) Tj ET',
            'BT /F1 12 Tf 3 Tr 1 0 0 1 30 350 Tm (ENGINE NO.: BHE15MFZT9B00024343) Tj ET',
            'BT /F1 12 Tf 3 Tr 1 0 0 1 30 310 Tm (CHASSIS NO.: LB3KX1SG2VS011510) Tj ET',
            'BT /F1 12 Tf 3 Tr 1 0 0 1 30 270 Tm (FILE NO.: 071626009295253) Tj ET',
            'BT /F1 12 Tf 3 Tr 1 0 0 1 30 230 Tm (COLOR: CLOUD WHITE) Tj ET',
            'BT /F1 12 Tf 3 Tr 1 0 0 1 30 190 Tm (OWNER NAME: COLLIN LIM GO) Tj ET',
            'BT /F1 12 Tf 3 Tr 1 0 0 1 30 150 Tm (ADDRESS: 369E MOLAVE STREET, CEBU CITY, 6000) Tj ET',
        ]);
        // Black ink rectangle directly over the ENGINE NO. value (`y=200px` in 900px image => `y=350pt` in 450pt PDF).
        $inkOverlayStream = "q 0 0 0 rg /GOOG:INKIsInker BMC 120 340 260 28 re f EMC Q";

        $pdfPath = $this->temporaryFile($this->buildSearchableScanPdf($jpg, 1200, 900, $imgStream, $hiddenOcrStream, $inkOverlayStream));

        config(['registration-documents.ocr.enabled' => true]);
        $extracted = app(RegistrationDocumentText::class)->extract($pdfPath, 'application/pdf');
        $this->assertStringNotContainsString('BHE15MFZT9B00024343', $extracted);

        $verifier = app(RegistrationDocumentVerification::class);
        try {
            $verifier->validateDocument(
                $pdfPath,
                'application/pdf',
                'COLLIN_LIM_GO_GNV6070_CR.pdf',
                'certificate_of_registration',
                [
                    'customer' => 'COLLIN LIM GO',
                    'engine_no' => 'BHE15MFZT9B00024343',
                    'chassis_no' => 'LB3KX1SG2VS011510',
                    'color' => 'CLOUD WHITE',
                ],
                'certificate_of_registration'
            );
            $this->fail('Expected redacted ENGINE NO. over hidden 3 Tr text layer to fail CR PDF validation.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertContains('Engine number not matched.', $exception->errors()['certificate_of_registration'] ?? []);
        }
    }

    public function test_scanned_pdf_with_colored_background_reads_characters_ignoring_background_color(): void
    {
        $privateTesseract = storage_path('app/private/ocr-tools/tesseract/tesseract'.(PHP_OS_FAMILY === 'Windows' ? '.exe' : ''));
        $privatePdftoppm = storage_path('app/private/ocr-tools/poppler/bin/pdftoppm'.(PHP_OS_FAMILY === 'Windows' ? '.exe' : ''));
        if (! is_file($privateTesseract) || ! is_file($privatePdftoppm)) {
            $this->markTestSkipped('Local Tesseract and Poppler tools are required.');
        }

        // Render a CR scan with a heavy teal/green colored background and NO logo or title banner.
        $im = imagecreatetruecolor(1200, 900);
        $tintedBg = imagecolorallocate($im, 130, 175, 165);
        imagefill($im, 0, 0, $tintedBg);
        $darkInk = imagecolorallocate($im, 15, 20, 18);
        $font = 'C:/Windows/Fonts/arialbd.ttf';
        if (is_file($font) && function_exists('imagettftext')) {
            imagettftext($im, 20, 0, 60, 120, $darkInk, $font, 'PLATE NO: GNV 6070');
            imagettftext($im, 20, 0, 60, 190, $darkInk, $font, 'ENGINE NO: BHE15MFZT9B00024343');
            imagettftext($im, 20, 0, 60, 260, $darkInk, $font, 'CHASSIS NO: LB3KX1SG2VS011510');
            imagettftext($im, 20, 0, 60, 330, $darkInk, $font, 'FILE NO: 071626009295253');
            imagettftext($im, 20, 0, 60, 400, $darkInk, $font, 'COLOR: CLOUD WHITE');
            imagettftext($im, 20, 0, 60, 480, $darkInk, $font, "OWNER'S NAME");
            imagettftext($im, 24, 0, 60, 530, $darkInk, $font, 'COLLIN LIM GO');
            imagettftext($im, 20, 0, 60, 600, $darkInk, $font, "OWNER'S ADDRESS");
            imagettftext($im, 20, 0, 60, 650, $darkInk, $font, '369E, MOLAVE STREET, CAMPUTHAW, CEBU CITY, CEBU, 6000');
        } else {
            imagestring($im, 5, 60, 100, 'PLATE NO: GNV 6070', $darkInk);
            imagestring($im, 5, 60, 170, 'ENGINE NO: BHE15MFZT9B00024343', $darkInk);
            imagestring($im, 5, 60, 240, 'CHASSIS NO: LB3KX1SG2VS011510', $darkInk);
            imagestring($im, 5, 60, 310, 'FILE NO: 071626009295253', $darkInk);
            imagestring($im, 5, 60, 380, 'COLOR: CLOUD WHITE', $darkInk);
            imagestring($im, 5, 60, 460, 'OWNER NAME: COLLIN LIM GO', $darkInk);
            imagestring($im, 5, 60, 540, 'ADDRESS: 369E MOLAVE ST, CEBU CITY, 6000', $darkInk);
        }
        ob_start();
        imagejpeg($im, null, 92);
        $jpg = ob_get_clean();
        imagedestroy($im);

        $pdfPath = $this->temporaryFile($this->buildSearchableScanPdf($jpg, 1200, 900, 'q 600 0 0 450 0 0 cm /Im1 Do Q'));

        config(['registration-documents.ocr.enabled' => true]);
        $verifier = app(RegistrationDocumentVerification::class);
        $verifier->validateDocument(
            $pdfPath,
            'application/pdf',
            'tinted-cr.pdf',
            'certificate_of_registration',
            [
                'customer' => 'COLLIN LIM GO',
                'engine_no' => 'BHE15MFZT9B00024343',
                'chassis_no' => 'LB3KX1SG2VS011510',
                'color' => 'CLOUD WHITE',
            ],
            'certificate_of_registration'
        );
        $this->addToAssertionCount(1);
    }

    public function test_truncated_rendered_image_is_rejected_before_ocr(): void
    {
        $im = imagecreatetruecolor(200, 200);
        imagefill($im, 0, 0, 0xFFFFFF);
        ob_start();
        imagepng($im);
        $validPng = ob_get_clean();
        ob_start();
        imagejpeg($im, null, 90);
        $validJpg = ob_get_clean();
        imagedestroy($im);

        $validPngPath = $this->temporaryFile($validPng);
        $truncatedPngPath = $this->temporaryFile(substr($validPng, 0, (int) floor(strlen($validPng) / 2)));
        $validJpgPath = $this->temporaryFile($validJpg);
        $truncatedJpgPath = $this->temporaryFile(substr($validJpg, 0, (int) floor(strlen($validJpg) / 2)));

        $service = app(RegistrationDocumentText::class);
        $check = new \ReflectionMethod(RegistrationDocumentText::class, 'isCompleteRenderedImage');
        $check->setAccessible(true);

        $this->assertTrue($check->invoke($service, $validPngPath));
        $this->assertFalse($check->invoke($service, $truncatedPngPath));
        $this->assertTrue($check->invoke($service, $validJpgPath));
        $this->assertFalse($check->invoke($service, $truncatedJpgPath));
    }

    private function buildSearchableScanPdf(
        string $jpegBytes,
        int $imgWidth,
        int $imgHeight,
        string $imgStream,
        ?string $hiddenOcrStream = null,
        ?string $overlayStream = null,
    ): string {
        $contentIds = ['6 0 R'];
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            5 => "<< /Type /XObject /Subtype /Image /Width {$imgWidth} /Height {$imgHeight} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ".strlen($jpegBytes)." >>\nstream\n{$jpegBytes}\nendstream",
            6 => '<< /Length '.strlen($imgStream)." >>\nstream\n{$imgStream}\nendstream",
        ];
        $nextId = 7;
        if ($hiddenOcrStream !== null) {
            $objects[$nextId] = '<< /Length '.strlen($hiddenOcrStream)." >>\nstream\n{$hiddenOcrStream}\nendstream";
            $contentIds[] = "{$nextId} 0 R";
            $nextId++;
        }
        if ($overlayStream !== null) {
            $objects[$nextId] = '<< /Length '.strlen($overlayStream)." >>\nstream\n{$overlayStream}\nendstream";
            $contentIds[] = "{$nextId} 0 R";
        }
        $objects[3] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 600 450] /Resources << /Font << /F1 4 0 R >> /XObject << /Im1 5 0 R >> >> /Contents ['.implode(' ', $contentIds).'] >>';
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 ".(count($objects) + 1)."\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i <= count($objects); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= 'trailer'."\n".'<< /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";

        return $pdf;
    }

    private function buildPdfWithoutTypeEntries(string $contentStream): string
    {
        $objects = [
            1 => '<< /Pages 2 0 R >>',
            2 => '<< /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            5 => '<< /Length '.strlen($contentStream)." >>\nstream\n{$contentStream}\nendstream",
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref'."\n".'0 '.(count($objects) + 1)."\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i <= count($objects); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= 'trailer'."\n".'<< /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";

        return $pdf;
    }

    private function buildMinimalPdf(string $contentStream): string
    {
        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            4 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            5 => '<< /Length '.strlen($contentStream)." >>\nstream\n{$contentStream}\nendstream",
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref'."\n".'0 '.(count($objects) + 1)."\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i <= count($objects); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size ".(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";

        return $pdf;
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
