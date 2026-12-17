<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Document;
use Smalot\PdfParser\Page;
use Smalot\PdfParser\Parser;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/** Extract document text locally. Uploaded document content never becomes a command. */
class RegistrationDocumentText
{
    private const MAX_FILE_BYTES = 10 * 1024 * 1024;

    private const MAX_TEXT_BYTES = 512 * 1024;

    private const OCR_CACHE_VERSION = 'v17';

    private const OCR_CACHE_TTL_SECONDS = 900;

    public function __construct(private readonly RegistrationDocumentImage $images) {}

    public function extract(string $path, string $mimeType): string
    {
        $path = realpath($path) ?: '';
        if ($path === '' || ! is_file($path) || ! is_readable($path) || filesize($path) > self::MAX_FILE_BYTES) {
            throw new RuntimeException('The registration document is unreadable or exceeds 10 MB. Upload a readable OR/CR file.');
        }

        if (! in_array($mimeType, ['application/pdf', 'image/jpeg', 'image/png'], true)) {
            throw new RuntimeException('Upload an OR/CR document as PDF, JPG/JPEG, or PNG.');
        }

        if ($mimeType === 'application/pdf') {
            return $this->extractPdfText($path);
        }

        return $this->extractImageText($path, $mimeType);
    }

    /**
     * Dedicated image OCR pipeline for JPG/JPEG/PNG uploads (untouched image handling).
     */
    private function extractImageText(string $path, string $mimeType): string
    {
        $maxPages = max(1, min(5, (int) config('registration-documents.ocr.max_pages', 3)));
        $dimensions = @getimagesize($path);
        if ($dimensions === false || $dimensions[0] * $dimensions[1] > 25000000) {
            throw new RuntimeException('The OR/CR image is unreadable or too large. Upload a clear image of up to 25 megapixels.');
        }

        if (! config('registration-documents.ocr.enabled', true)) {
            throw new RuntimeException('This OR/CR needs OCR. Ask the system administrator to enable local registration document OCR.');
        }

        $tesseract = $this->executable('tesseract', 'REGISTRATION_OCR_TESSERACT');
        $languages = (string) config('registration-documents.ocr.languages', 'eng+spa');
        if (! preg_match('/\A[a-zA-Z0-9_]+(?:\+[a-zA-Z0-9_]+)*\z/', $languages)) {
            throw new RuntimeException('Registration OCR languages are invalid. Ask the system administrator to check REGISTRATION_OCR_LANGUAGES.');
        }

        $tessdata = trim((string) config('registration-documents.ocr.tessdata', ''));
        $cacheKey = $this->ocrCacheKey($path, $mimeType, $languages, $tessdata, $maxPages);
        if ($cacheKey !== null) {
            $cachedText = $this->readCachedText($cacheKey);
            if ($cachedText !== null) {
                return $cachedText;
            }
        }

        $deadline = microtime(true) + max(5, min(90, (int) config('registration-documents.ocr.timeout', 45)));
        $directory = $this->temporaryDirectory();

        try {
            $identifierLanguages = in_array('eng', explode('+', $languages), true) ? 'eng' : $languages;
            $pageText = $this->ocrImagePage($path, 0, $tesseract, $languages, $identifierLanguages, $tessdata, $directory, $deadline);

            $text = $this->cleanText($pageText);
            if (! preg_match('/[\p{L}\p{N}]/u', $text)) {
                throw new RuntimeException('No text could be read from this OR/CR. Upload a clear, upright scan.');
            }
            if ($cacheKey !== null) {
                $this->writeCachedText($cacheKey, $text);
            }

            return $text;
        } finally {
            $this->cleanupDirectory($directory);
        }
    }

    /**
     * Dedicated PDF extraction pipeline.
     * - Digital text-only PDFs (without visual overlays/annotations or full-page scan images)
     *   return visually-reordered embedded text immediately.
     * - Scanned, searchable (`3 Tr` hidden OCR layer), or visually annotated/ink-edited PDFs
     *   are always rasterized visually and verified via OCR so ink redactions, background tints,
     *   and multi-column CR tables are read accurately from what is actually visible.
     */
    private function extractPdfText(string $path): string
    {
        $maxPages = max(1, min(5, (int) config('registration-documents.ocr.max_pages', 3)));
        $pdfFallbackText = null;
        $parsedDocument = null;
        $document = null;
        try {
            $parserConfig = new Config;
            $parserConfig->setRetainImageContent(false);
            $parserConfig->setDecodeMemoryLimit(32 * 1024 * 1024);
            $parserConfig->setMaxNestingDepth(100);
            $parserConfig->setDataTmFontInfoHasToBeIncluded(true);
            $document = (new Parser([], $parserConfig))->parseFile($path);
            $parsedDocument = $document;
        } catch (Throwable) {
            // Poppler or embedded image extraction can still read scanned PDFs that the text parser cannot.
        }

        $pages = null;
        if ($document !== null) {
            try {
                $pages = $document->getPages();
            } catch (Throwable) {
                // Scanned PDFs with compressed object streams or missing catalogs
                // cannot be enumerated by PdfParser, but Poppler can still render them.
            }

            if ($pages !== null && count($pages) > $maxPages) {
                throw new RuntimeException("The registration document exceeds {$maxPages} pages. Upload only the OR or CR pages.");
            }
        }

        $signals = $this->inspectPdfVisualSignals($path, $document);
        $hasVisualOverlays = $signals['hasVisualOverlays'];
        $hasFullPageScanImage = $signals['hasFullPageScanImage'];

        // Only trust embedded PDF text directly on purely text-native digital PDFs.
        // Scanned PDFs with hidden `3 Tr` OCR layers, ink scribbles, annotations, or full-page
        // scan images MUST be rendered visually so edits/scribbles on top of the scan are caught.
        if ($document !== null && $pages !== null && ! $hasVisualOverlays && ! $hasFullPageScanImage) {
            $layoutText = null;
            try {
                $candidateLayout = $this->extractPdfLayoutText($document);
                if ($candidateLayout !== null && $candidateLayout !== '') {
                    $layoutText = $this->cleanText($candidateLayout);
                }
            } catch (Throwable) {
                // Fall back to stream-order text or local OCR.
            }

            $rawText = null;
            try {
                $rawText = $this->cleanText($document->getText());
            } catch (Throwable) {
                // Image-only or unsupported text falls through to local OCR.
            }

            // Prefer visual (Y, X) layout order: LTO digital OR/CR PDFs often emit
            // labels and values out of visual order in the PDF content stream.
            try {
                if ($layoutText !== null && $this->hasRegistrationFields($layoutText) && $this->hasCompleteRegistrationValues($layoutText)) {
                    return $layoutText;
                }
                if ($rawText !== null && $this->hasRegistrationFields($rawText) && $this->hasCompleteRegistrationValues($rawText)) {
                    return $rawText;
                }
            } catch (Throwable) {
                // Fall back to local OCR if native text field inspection fails unexpectedly.
            }

            if ($layoutText !== null && $this->hasRegistrationFields($layoutText)) {
                $pdfFallbackText = $layoutText;
            } elseif ($rawText !== null && $this->hasRegistrationFields($rawText)) {
                $pdfFallbackText = $rawText;
            }

            if ($pdfFallbackText !== null && ! config('registration-documents.ocr.enabled', true)) {
                return $pdfFallbackText;
            }
        }

        if (! config('registration-documents.ocr.enabled', true)) {
            throw new RuntimeException('This OR/CR needs OCR. Ask the system administrator to enable local registration document OCR.');
        }

        $pdftoppm = null;
        $pdftoppmError = null;
        try {
            $tesseract = $this->executable('tesseract', 'REGISTRATION_OCR_TESSERACT');
            $languages = (string) config('registration-documents.ocr.languages', 'eng+spa');
            if (! preg_match('/\A[a-zA-Z0-9_]+(?:\+[a-zA-Z0-9_]+)*\z/', $languages)) {
                throw new RuntimeException('Registration OCR languages are invalid. Ask the system administrator to check REGISTRATION_OCR_LANGUAGES.');
            }
        } catch (RuntimeException $exception) {
            if ($pdfFallbackText !== null) {
                return $pdfFallbackText;
            }

            throw $exception;
        }

        try {
            $pdftoppm = $this->executable('pdftoppm', 'REGISTRATION_OCR_PDFTOPPM');
        } catch (RuntimeException $exception) {
            // Allow pure-PHP embedded scan extraction when Poppler is unavailable (only without overlays).
            $pdftoppmError = $exception;
        }

        $tessdata = trim((string) config('registration-documents.ocr.tessdata', ''));
        $cacheKey = $this->ocrCacheKey($path, 'application/pdf', $languages, $tessdata, $maxPages);
        if ($cacheKey !== null) {
            $cachedText = $this->readCachedText($cacheKey);
            if ($cachedText !== null) {
                return $cachedText;
            }
        }

        $deadline = microtime(true) + max(5, min(90, (int) config('registration-documents.ocr.timeout', 45)));
        $directory = $this->temporaryDirectory();

        try {
            $images = $this->renderPdfToImages(
                $path,
                $parsedDocument,
                $pdftoppm,
                $pdftoppmError,
                $directory,
                $maxPages,
                $deadline,
                $pdfFallbackText,
                ! $hasVisualOverlays
            );
            if ($images === []) {
                if ($pdfFallbackText !== null) {
                    return $pdfFallbackText;
                }
                throw new RuntimeException('No readable pages were found in the OR/CR PDF. Upload a clear scan.');
            }

            $text = [];
            $identifierLanguages = in_array('eng', explode('+', $languages), true) ? 'eng' : $languages;
            foreach ($images as $index => $rawImage) {
                $text[] = $this->ocrPdfPage($rawImage, $index, $tesseract, $languages, $identifierLanguages, $tessdata, $directory, $deadline);
            }

            $text = $this->cleanText(implode("\n\n", $text));
            if (! preg_match('/[\p{L}\p{N}]/u', $text)) {
                throw new RuntimeException('No text could be read from this OR/CR. Upload a clear, upright scan.');
            }
            if ($cacheKey !== null) {
                $this->writeCachedText($cacheKey, $text);
            }

            return $text;
        } finally {
            $this->cleanupDirectory($directory);
        }
    }

    private function ocrImagePage(
        string $rawImage,
        int $index,
        string $tesseract,
        string $languages,
        string $identifierLanguages,
        string $tessdata,
        string $directory,
        float $deadline,
    ): string {
        $image = $this->images->prepare($rawImage, $directory.DIRECTORY_SEPARATOR.'prepared-'.$index.'.png');
        $output = $directory.DIRECTORY_SEPARATOR.'text-'.$index;
        $command = [$tesseract, $image, $output, '-l', $languages, '--psm', '3', '--dpi', '300', '-c', 'preserve_interword_spaces=1'];
        if ($tessdata !== '') {
            array_push($command, '--tessdata-dir', $tessdata);
        }
        array_push($command, 'txt', 'tsv');
        $this->runProcess($command, $deadline, 'OCR could not read the OR/CR. Upload a clear scan, or ask the administrator to check Tesseract and the configured language data.', 4);
        $result = $output.'.txt';
        if (! is_file($result) || filesize($result) > self::MAX_TEXT_BYTES) {
            throw new RuntimeException('OCR did not produce readable OR/CR text. Upload a clearer document.');
        }
        $pageText = (string) file_get_contents($result);
        $tsv = $output.'.tsv';
        if (is_file($tsv) && filesize($tsv) <= 4 * self::MAX_TEXT_BYTES) {
            $pageText = $this->refineOcrPage($image, $rawImage, $pageText, (string) file_get_contents($tsv), $tesseract, $languages, $identifierLanguages, $tessdata, $directory, $deadline);
        }

        return $pageText;
    }

    /**
     * OCR a rendered PDF page with PDF-only layout recovery (TSV visual-row reconstruction
     * when multi-column CR block order fractures) and a background-neutralized contrast
     * fallback if a tinted/colored PDF background prevents characters from being read.
     */
    private function ocrPdfPage(
        string $rawImage,
        int $index,
        string $tesseract,
        string $languages,
        string $identifierLanguages,
        string $tessdata,
        string $directory,
        float $deadline,
    ): string {
        $runPass = function (string $sourceImage, string $tag) use (
            $tesseract, $languages, $identifierLanguages, $tessdata, $directory, $deadline
        ): string {
            $image = $this->images->prepare($sourceImage, $directory.DIRECTORY_SEPARATOR.'prepared-'.$tag.'.png');
            $output = $directory.DIRECTORY_SEPARATOR.'text-'.$tag;
            $command = [$tesseract, $image, $output, '-l', $languages, '--psm', '3', '--dpi', '300', '-c', 'preserve_interword_spaces=1'];
            if ($tessdata !== '') {
                array_push($command, '--tessdata-dir', $tessdata);
            }
            array_push($command, 'txt', 'tsv');
            $this->runProcess($command, $deadline, 'OCR could not read the OR/CR. Upload a clear scan, or ask the administrator to check Tesseract and the configured language data.', 4);
            $result = $output.'.txt';
            if (! is_file($result) || filesize($result) > self::MAX_TEXT_BYTES) {
                throw new RuntimeException('OCR did not produce readable OR/CR text. Upload a clearer document.');
            }

            $pageText = (string) file_get_contents($result);
            $tsvPath = $output.'.tsv';
            $tsvContent = is_file($tsvPath) && filesize($tsvPath) <= 4 * self::MAX_TEXT_BYTES
                ? (string) file_get_contents($tsvPath)
                : '';

            if ($tsvContent !== '') {
                // When Tesseract's automatic block segmentation scrambles a multi-column CR table
                // (e.g. pairing ENGINE NO. with the Date above or pushing YEAR REBUILT between
                // OWNER'S ADDRESS and its value), reconstruct exact visual (Y, X) rows from the
                // TSV word coordinates before identifier/color refinement.
                $rawScore = $this->scorePdfExtractedFields($pageText);
                if (! $rawScore['complete']) {
                    $visualText = $this->reconstructPdfVisualTextFromTsv($tsvContent);
                    if ($visualText !== '') {
                        $visualScore = $this->scorePdfExtractedFields($visualText);
                        if ($visualScore['score'] > $rawScore['score']) {
                            $pageText = $visualText;
                        }
                    }
                }

                $pageText = $this->refineOcrPage($image, $sourceImage, $pageText, $tsvContent, $tesseract, $languages, $identifierLanguages, $tessdata, $directory, $deadline);
            }

            return $pageText;
        };

        $pageText = $runPass($rawImage, 'pdf-'.$index);
        $passScore = $this->scorePdfExtractedFields($pageText);

        // If a dark or heavily tinted PDF background obscured characters on Pass 1,
        // neutralize the page background to white while keeping dark printed characters
        // and ink marks crisp, then keep whichever pass reads strictly more fields.
        if ($passScore['score'] < 3 && ($deadline - microtime(true)) >= 8.0) {
            $neutralPath = $this->neutralizePdfBackground($rawImage, $directory.DIRECTORY_SEPARATOR.'neutral-'.$index.'.png');
            if ($neutralPath !== null) {
                try {
                    $neutralText = $runPass($neutralPath, 'pdf-neutral-'.$index);
                    $neutralScore = $this->scorePdfExtractedFields($neutralText);
                    if ($neutralScore['score'] > $passScore['score']) {
                        return $neutralText;
                    }
                } catch (Throwable) {
                    // Keep Pass 1 text if the background-neutralized pass fails or times out.
                }
            }
        }

        return $pageText;
    }

    private function refineOcrPage(
        string $image,
        string $rawImage,
        string $pageText,
        string $tsvContent,
        string $tesseract,
        string $languages,
        string $identifierLanguages,
        string $tessdata,
        string $directory,
        float $deadline,
    ): string {
        $buildHocrCommand = static function (string $crop, int $mode) use ($tesseract, $identifierLanguages, $tessdata): array {
            $command = [$tesseract, $crop, 'stdout', '-l', $identifierLanguages, '--psm', (string) $mode, '--dpi', '300'];
            if ($tessdata !== '') {
                array_push($command, '--tessdata-dir', $tessdata);
            }
            array_push(
                $command,
                '-c', 'tessedit_char_whitelist=ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789',
                '-c', 'load_system_dawg=0',
                '-c', 'load_freq_dawg=0',
                '-c', 'load_number_dawg=0',
                '-c', 'load_punc_dawg=0',
                '-c', 'load_bigram_dawg=0',
                '-c', 'load_unambig_dawg=0',
                '-c', 'hocr_char_boxes=1',
                '-c', 'lstm_choice_mode=2',
                'hocr',
            );

            return $command;
        };

        return $this->images->refine(
            $image,
            $pageText,
            $tsvContent,
            $directory,
            function (string $crop, int $mode, bool $identifiers) use ($tesseract, $languages, $identifierLanguages, $tessdata, $deadline): string {
                $lang = $identifiers ? $identifierLanguages : $languages;
                $command = [$tesseract, $crop, 'stdout', '-l', $lang, '--psm', (string) $mode, '--dpi', '300'];
                if ($tessdata !== '') {
                    array_push($command, '--tessdata-dir', $tessdata);
                }
                if ($identifiers) {
                    array_push(
                        $command,
                        '-c', 'tessedit_char_whitelist=ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789',
                        '-c', 'load_system_dawg=0',
                        '-c', 'load_freq_dawg=0',
                        '-c', 'load_number_dawg=0',
                        '-c', 'load_punc_dawg=0',
                        '-c', 'load_bigram_dawg=0',
                        '-c', 'load_unambig_dawg=0',
                    );
                }

                return $this->runProcess($command, $deadline, 'OCR could not read a registration document field. Upload a clearer scan.');
            },
            $this->images->wasDeskewed($image) ? null : $rawImage,
            null,
            function (array $jobs) use ($buildHocrCommand, $deadline): array {
                if ($jobs === [] || ($deadline - microtime(true)) <= 1.5) {
                    return array_fill(0, count($jobs), '');
                }
                $commands = array_map(
                    static fn (array $job): array => $buildHocrCommand($job['path'], $job['mode']),
                    $jobs
                );

                return $this->runProcessesParallel($commands, $deadline, 'OCR could not read a registration document field. Upload a clearer scan.');
            },
        );
    }

    private function cleanupDirectory(string $directory): void
    {
        foreach (glob($directory.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
            if (is_file($file) || is_link($file)) {
                @unlink($file);
            }
        }
        @rmdir($directory);
    }

    /**
     * Detect whether a PDF contains hidden searchable OCR text (`3 Tr`), visual annotations /
     * ink scribbles (`/GOOG:INKIsInker`, `/Annots`, markup subtypes), or a full-page raster
     * scan image so embedded text layers never mask visual edits or scribbled fields.
     *
     * @return array{hasVisualOverlays: bool, hasFullPageScanImage: bool}
     */
    private function inspectPdfVisualSignals(string $path, ?Document $document): array
    {
        $hasVisualOverlays = false;
        $hasFullPageScanImage = false;

        $visualAnnotSubtypes = [
            'Ink', 'Square', 'Circle', 'FreeText', 'Stamp', 'Redact',
            'Polygon', 'PolyLine', 'Line', 'Highlight', 'StrikeOut',
            'Underline', 'Squiggly', 'Caret', 'Widget',
        ];

        if ($document !== null) {
            try {
                foreach ($document->getObjects() as $object) {
                    $header = $object->getHeader();
                    $type = (string) $header->get('Type')->getContent();
                    $subtype = (string) $header->get('Subtype')->getContent();

                    if ($subtype === 'Image') {
                        $w = (int) $header->get('Width')->getContent();
                        $h = (int) $header->get('Height')->getContent();
                        if (max($w, $h) >= 600 && ($w * $h) >= 300000) {
                            $hasFullPageScanImage = true;
                        }

                        continue;
                    }

                    if (in_array($subtype, $visualAnnotSubtypes, true)
                        || ($type === 'Annot' && $subtype !== 'Link')) {
                        $hasVisualOverlays = true;
                    }

                    if (! $hasVisualOverlays) {
                        $content = $object->getContent();
                        if (is_string($content) && $content !== '' && strlen($content) <= 2 * 1024 * 1024) {
                            if (preg_match('/(?:^|[\s\r\n])3\s+Tr\b/', $content) === 1
                                || str_contains($content, '/GOOG:INKIsInker')) {
                                $hasVisualOverlays = true;
                            }
                        }
                    }
                }
            } catch (Throwable) {
                // Fall through to raw-byte inspection.
            }
        }

        if (! $hasVisualOverlays) {
            $raw = @file_get_contents($path);
            if (is_string($raw) && $raw !== '') {
                if (preg_match('/\/Subtype\s*\/(?:Ink|Square|Circle|FreeText|Stamp|Redact|Polygon|PolyLine|Line|Highlight|StrikeOut|Underline|Squiggly|Caret|Widget)\b/', $raw) === 1
                    || str_contains($raw, '/GOOG:INKIsInker')) {
                    $hasVisualOverlays = true;
                }
            }
        }

        return [
            'hasVisualOverlays' => $hasVisualOverlays,
            'hasFullPageScanImage' => $hasFullPageScanImage,
        ];
    }

    /**
     * Reconstruct visual top-to-bottom, left-to-right rows from Tesseract TSV word boxes
     * so fractured multi-column CR tables keep every heading aligned directly above its value.
     */
    private function reconstructPdfVisualTextFromTsv(string $tsv): string
    {
        $words = [];
        foreach (explode("\n", trim($tsv)) as $line) {
            $cells = explode("\t", rtrim($line, "\r"), 12);
            if (count($cells) !== 12 || $cells[0] !== '5') {
                continue;
            }
            $text = trim($cells[11]);
            if ($text === '') {
                continue;
            }
            $w = (int) $cells[8];
            $h = (int) $cells[9];
            if ($w <= 0 || $h <= 0 || $h > 250 || $w > 1800) {
                continue;
            }
            $y = (int) $cells[7];
            $words[] = [
                'x' => (int) $cells[6],
                'y' => $y,
                'w' => $w,
                'h' => $h,
                'cy' => $y + ($h / 2.0),
                'text' => $text,
            ];
        }

        if ($words === []) {
            return '';
        }

        usort($words, static function (array $left, array $right): int {
            if ($left['cy'] !== $right['cy']) {
                return $left['cy'] <=> $right['cy'];
            }

            return $left['x'] <=> $right['x'];
        });

        $rows = [];
        foreach ($words as $word) {
            $placed = false;
            if ($rows !== []) {
                $lastIdx = count($rows) - 1;
                $tolerance = max(10.0, min($rows[$lastIdx]['h'], $word['h']) * 0.6);
                if (abs($word['cy'] - $rows[$lastIdx]['cy']) <= $tolerance) {
                    $rows[$lastIdx]['words'][] = $word;
                    $rows[$lastIdx]['h'] = max($rows[$lastIdx]['h'], $word['h']);
                    $placed = true;
                }
            }
            if (! $placed) {
                $rows[] = [
                    'cy' => $word['cy'],
                    'h' => $word['h'],
                    'words' => [$word],
                ];
            }
        }

        $lines = [];
        foreach ($rows as $row) {
            $rowWords = $row['words'];
            usort($rowWords, static fn (array $left, array $right): int => $left['x'] <=> $right['x']);
            $line = '';
            $prevRight = null;
            $prevHeight = 20;
            foreach ($rowWords as $word) {
                if ($line !== '' && $prevRight !== null) {
                    $gap = $word['x'] - $prevRight;
                    $colGap = max(45, (int) round(max($prevHeight, $word['h']) * 1.8));
                    $wideGap = max(180, (int) round(max($prevHeight, $word['h']) * 6.0));
                    if ($gap >= $wideGap) {
                        $line .= '      ';
                    } elseif ($gap >= $colGap) {
                        $line .= '    ';
                    } else {
                        $line .= ' ';
                    }
                }
                $line .= $word['text'];
                $prevRight = $word['x'] + $word['w'];
                $prevHeight = $word['h'];
            }
            $line = trim($line);
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Score how completely a PDF OCR pass populated the expected registration fields
     * (without using any system vehicle values as hints).
     *
     * @return array{score: int, complete: bool}
     */
    private function scorePdfExtractedFields(string $text): array
    {
        $fields = (new RegistrationDocumentVerification($this))->extractFields($text);
        $isCr = (bool) preg_match('/\bCERTIFICATE\h+OF\h+REGISTRATION\b/iu', $text)
            || ((bool) preg_match('/\bENGINE\b/iu', $text) && (bool) preg_match('/\bCHASS?IS\b/iu', $text));

        $required = $isCr
            ? ['customer', 'address', 'plate_assignment', 'mv_file_no', 'engine_no', 'chassis_no']
            : ['customer', 'address', 'plate_assignment', 'mv_file_no'];

        $score = 0;
        $complete = true;
        foreach ($required as $field) {
            $value = isset($fields[$field][0]) ? trim((string) $fields[$field][0]) : '';
            $invalid = $value === ''
                || (bool) preg_match('/^(?:-+|N\/?A|NONE|TBA|TBD|PENDING)$/iu', $value)
                || (in_array($field, ['engine_no', 'chassis_no'], true) && (bool) preg_match('/^\d{1,2}\/\d{1,2}\/\d{2,4}$/', $value));
            if ($invalid) {
                $complete = false;
            } else {
                $score++;
            }
        }

        $color = isset($fields['color'][0]) ? trim((string) $fields['color'][0]) : '';
        if ($color !== '' && ! preg_match('/^(?:-+|N\/?A|NONE|TBA|TBD|PENDING)$/iu', $color)) {
            $score++;
        }

        return ['score' => $score, 'complete' => $complete];
    }

    /**
     * Normalize a PDF page image so tinted/colored backgrounds and faint watermarks
     * wash out to white while dark printed text and black ink marks stay sharp.
     */
    private function neutralizePdfBackground(string $sourcePath, string $outputPath): ?string
    {
        if (! extension_loaded('gd')) {
            return null;
        }
        $info = @getimagesize($sourcePath);
        if ($info === false || $info[0] <= 0 || $info[1] <= 0 || ($info[0] * $info[1]) > 16000000) {
            return null;
        }
        $im = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($sourcePath),
            IMAGETYPE_PNG => @imagecreatefrompng($sourcePath),
            default => false,
        };
        if (! $im instanceof \GdImage) {
            return null;
        }

        try {
            $w = imagesx($im);
            $h = imagesy($im);
            // Sample interior pixels (skipping decorative outer borders) to find background luminance.
            $hist = array_fill(0, 256, 0);
            $samples = 0;
            $x0 = (int) round($w * 0.12);
            $x1 = (int) round($w * 0.88);
            $y0 = (int) round($h * 0.12);
            $y1 = (int) round($h * 0.88);
            $stepX = max(1, (int) floor(($x1 - $x0) / 140));
            $stepY = max(1, (int) floor(($y1 - $y0) / 180));
            for ($y = $y0; $y < $y1; $y += $stepY) {
                for ($x = $x0; $x < $x1; $x += $stepX) {
                    $rgb = imagecolorat($im, $x, $y);
                    $lum = (int) round(0.299 * (($rgb >> 16) & 0xFF) + 0.587 * (($rgb >> 8) & 0xFF) + 0.114 * ($rgb & 0xFF));
                    $hist[$lum]++;
                    $samples++;
                }
            }
            if ($samples === 0) {
                return null;
            }
            $bgTarget = (int) round($samples * 0.72);
            $acc = 0;
            $whitePoint = 235;
            for ($i = 0; $i < 256; $i++) {
                $acc += $hist[$i];
                if ($acc >= $bgTarget) {
                    $whitePoint = max(120, min(245, $i - 8));
                    break;
                }
            }
            $blackPoint = max(15, (int) round($whitePoint * 0.25));
            $span = max(1, $whitePoint - $blackPoint);

            $lut = [];
            for ($i = 0; $i < 256; $i++) {
                if ($i <= $blackPoint) {
                    $v = 0;
                } elseif ($i >= $whitePoint) {
                    $v = 255;
                } else {
                    $v = (int) round((($i - $blackPoint) * 255) / $span);
                }
                $lut[$i] = ($v << 16) | ($v << 8) | $v;
            }

            $out = @imagecreatetruecolor($w, $h);
            if (! $out instanceof \GdImage) {
                return null;
            }
            try {
                for ($y = 0; $y < $h; $y++) {
                    for ($x = 0; $x < $w; $x++) {
                        $rgb = imagecolorat($im, $x, $y);
                        $lum = (int) ((77 * (($rgb >> 16) & 0xFF) + 150 * (($rgb >> 8) & 0xFF) + 29 * ($rgb & 0xFF)) >> 8);
                        imagesetpixel($out, $x, $y, $lut[$lum]);
                    }
                }

                return @imagepng($out, $outputPath, 1) && is_file($outputPath) ? $outputPath : null;
            } finally {
                imagedestroy($out);
            }
        } finally {
            imagedestroy($im);
        }
    }

    private function cleanText(string $text): string
    {
        if (strlen($text) > self::MAX_TEXT_BYTES) {
            throw new RuntimeException('The OR/CR contains too much text. Upload only the registration document pages.');
        }

        // Keep horizontal spacing: CR tables have multiple labels above one row of values.
        return trim(str_replace(["\r\n", "\r", "\0", "\f"], ["\n", "\n", '', "\n"], $text));
    }

    private function hasRegistrationFields(string $text): bool
    {
        // A scan may have only a selectable watermark/footer. That is not its
        // registration text layer, so let OCR read the actual page contents.
        foreach ([
            '/\b(?:NAME|RECEIVED\s+FROM)\b/iu',
            '/\bADDRESS\b/iu',
            '/\bPLATE\s*(?:NO\.?|NUMBER|#)?\b/iu',
            '/\b(?:MV[\s-]*FILE|FILE)\s*(?:NO\.?|NUMBER|#)\b/iu',
        ] as $field) {
            if (! preg_match($field, $text)) {
                return false;
            }
        }

        return ! preg_match('/\bCERTIFICATE\s+OF\s+REGISTRATION\b/iu', $text)
            || (preg_match('/\bENGINE\b/iu', $text) && preg_match('/\bCHASS?IS\b/iu', $text));
    }

    /**
     * Confirm that embedded PDF text actually associates readable non-empty values
     * with the required registration fields. Does not depend on a specific OR/CR
     * visual banner so plain or custom-formatted digital PDFs work cleanly, while
     * still falling back to visual OCR when a PDF stream decouples labels from values.
     */
    private function hasCompleteRegistrationValues(string $text): bool
    {
        $isOr = (bool) preg_match('/^\h*[^a-zA-Z0-9\n]{0,4}OFFICIAL\h+RECEIPT\b/imu', $text);
        $isCr = (bool) preg_match('/^\h*[^a-zA-Z0-9\n]{0,4}CERTIFICATE\h+OF\h+REGISTRATION\b/imu', $text);
        if ($isOr && $isCr) {
            return false;
        }
        if (! $isOr && ! $isCr) {
            $isCr = (bool) preg_match('/\bENGINE\b/iu', $text) && (bool) preg_match('/\bCHASS?IS\b/iu', $text);
        }

        $fields = (new RegistrationDocumentVerification($this))->extractFields($text);
        $required = $isCr
            ? ['customer', 'address', 'plate_assignment', 'mv_file_no', 'engine_no', 'chassis_no']
            : ['customer', 'address', 'plate_assignment', 'mv_file_no'];

        foreach ($required as $field) {
            $value = isset($fields[$field][0]) ? trim((string) $fields[$field][0]) : '';
            if ($value === '' || preg_match('/^(?:-+|N\/?A|NONE|TBA|TBD|PENDING)$/iu', $value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Reconstruct PDF text in visual top-to-bottom, left-to-right reading order
     * using each text element's PDF transformation matrix (Tm).
     */
    private function extractPdfLayoutText(Document $document): ?string
    {
        $pages = [];
        foreach ($document->getPages() as $page) {
            $pageText = $this->extractPdfPageLayoutText($page);
            if ($pageText !== null && trim($pageText) !== '') {
                $pages[] = $pageText;
            }
        }

        return $pages !== [] ? implode("\n\n", $pages) : null;
    }

    private function extractPdfPageLayoutText(Page $page): ?string
    {
        $dataTm = $page->getDataTm();
        if (! is_array($dataTm) || $dataTm === []) {
            return null;
        }

        $fragments = [];
        $distinctY = [];
        foreach ($dataTm as $entry) {
            if (! is_array($entry) || count($entry) < 2 || ! is_array($entry[0])) {
                continue;
            }
            $tm = $entry[0];
            $raw = str_replace(["\r\n", "\r", "\n", "\0", "\f", "\xc2\xa0"], [' ', ' ', ' ', '', '', ' '], (string) $entry[1]);
            if (trim($raw) === '') {
                continue;
            }
            $a = (float) ($tm[0] ?? 1.0);
            $b = (float) ($tm[1] ?? 0.0);
            $c = (float) ($tm[2] ?? 0.0);
            $d = (float) ($tm[3] ?? 1.0);
            // Ignore diagonal watermarks while preserving upright or 90-degree text.
            if (abs($a) > 0.01 && abs($b) > 0.01 && abs($c) > 0.01 && abs($d) > 0.01) {
                continue;
            }
            $x = (float) ($tm[4] ?? 0.0);
            $y = (float) ($tm[5] ?? 0.0);
            $tmScale = max(abs($a), abs($d));
            $tfSize = isset($entry[3]) ? abs((float) $entry[3]) : 0.0;
            $fontSize = $tfSize > 0.0 && $tmScale > 0.0
                ? ($tmScale > 2.5 ? $tmScale : $tfSize * $tmScale)
                : ($tfSize > 0.0 ? $tfSize : ($tmScale > 2.5 ? $tmScale : 10.0));
            $fontSize = max(5.0, min(48.0, $fontSize));

            $fragments[] = [
                'x' => $x,
                'y' => $y,
                'fontSize' => $fontSize,
                'text' => $raw,
            ];
            $distinctY[(string) round($y, 1)] = true;
        }

        if ($fragments === [] || count($distinctY) < 2) {
            return null;
        }

        // PDF user-space Y increases upward, so higher Y sits higher on the page.
        usort($fragments, static function (array $left, array $right): int {
            if (abs($left['y'] - $right['y']) > 0.01) {
                return $right['y'] <=> $left['y'];
            }

            return $left['x'] <=> $right['x'];
        });

        $rows = [];
        foreach ($fragments as $fragment) {
            $placed = false;
            if ($rows !== []) {
                $lastIdx = count($rows) - 1;
                $tolerance = max(3.5, min(6.0, max($rows[$lastIdx]['fontSize'], $fragment['fontSize']) * 0.35));
                if (abs($fragment['y'] - $rows[$lastIdx]['y']) <= $tolerance) {
                    $rows[$lastIdx]['items'][] = $fragment;
                    $rows[$lastIdx]['fontSize'] = max($rows[$lastIdx]['fontSize'], $fragment['fontSize']);
                    $placed = true;
                }
            }
            if (! $placed) {
                $rows[] = [
                    'y' => $fragment['y'],
                    'fontSize' => $fragment['fontSize'],
                    'items' => [$fragment],
                ];
            }
        }

        $lines = [];
        foreach ($rows as $row) {
            $items = $row['items'];
            usort($items, static fn (array $left, array $right): int => $left['x'] <=> $right['x']);
            $line = '';
            $prevRight = null;
            $prevFontSize = 10.0;
            $prevTrimmed = '';

            foreach ($items as $item) {
                $text = $item['text'];
                $trimmed = trim($text);
                if ($trimmed === '') {
                    continue;
                }

                if ($line !== '' && $prevRight !== null) {
                    $gap = $item['x'] - $prevRight;
                    $endsWithColon = str_ends_with($prevTrimmed, ':');
                    $endsWithPunctuation = $endsWithColon || str_ends_with($prevTrimmed, ',');
                    // Keep `Label: value` together in one cell even when a right-aligned label
                    // has a small visual padding gap, while separating distinct columns with 4 spaces.
                    $columnGap = $endsWithColon
                        ? max(36.0, $prevFontSize * 3.5)
                        : max(18.0, $prevFontSize * 1.8);

                    if ($gap >= $columnGap) {
                        $line = rtrim($line).'    '.ltrim($text);
                    } elseif (! $endsWithPunctuation
                        && $gap <= 0.5
                        && $gap >= -$prevFontSize * 0.4
                        && ! str_ends_with($line, ' ')
                        && ! str_starts_with($text, ' ')) {
                        $line .= $text;
                    } else {
                        $line = rtrim($line).' '.ltrim($text);
                    }
                } else {
                    $line .= ltrim($text);
                }

                $prevRight = $item['x'] + $this->estimatePrintedWidth($text, $item['fontSize']);
                $prevFontSize = $item['fontSize'];
                $prevTrimmed = $trimmed;
            }

            $line = trim($line);
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines !== [] ? implode("\n", $lines) : null;
    }

    private function estimatePrintedWidth(string $text, float $fontSize): float
    {
        $units = 0.0;
        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            if (preg_match('/^[iIl1|.,:;!\'"() ]$/u', $char)) {
                $units += 0.28;
            } elseif (preg_match('/^[MW@#%]$/u', $char)) {
                $units += 0.78;
            } elseif (preg_match('/^[A-Z]$/u', $char)) {
                $units += 0.62;
            } else {
                $units += 0.52;
            }
        }

        return $units * $fontSize;
    }

    private function executable(string $name, string $setting): string
    {
        $configured = trim((string) config('registration-documents.ocr.'.$name, ''));
        $private = storage_path('app/private/ocr-tools/'.($name === 'pdftoppm' ? 'poppler/bin/pdftoppm' : 'tesseract/tesseract').(PHP_OS_FAMILY === 'Windows' ? '.exe' : ''));
        $executable = $configured !== '' ? $configured : (is_file($private) ? $private : (new ExecutableFinder)->find($name));

        if (! $executable || (strpbrk($executable, '/\\') !== false && ! is_file($executable))) {
            throw new RuntimeException("This OR/CR needs local OCR. Ask the system administrator to install {$name} and set {$setting}.");
        }

        return $executable;
    }

    private function temporaryDirectory(): string
    {
        $directory = storage_path('app/private/registration-ocr/'.bin2hex(random_bytes(16)));
        if (! @mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('The server cannot create private OCR working files. Ask the system administrator to check storage permissions.');
        }

        return $directory;
    }

    /**
     * Render a PDF into raster page images with multi-stage resilience so scanned
     * CR/OR PDFs with non-standard borders, color profiles, syntax warnings, or
     * broken xref/catalogs still pass through the exact same OCR pipeline as images.
     *
     * @return list<string>
     */
    private function renderPdfToImages(
        string $path,
        ?Document $parsedDocument,
        ?string $pdftoppm,
        ?RuntimeException $pdftoppmError,
        string $directory,
        int $maxPages,
        float $deadline,
        ?string $pdfFallbackText,
        bool $allowRawImageFallback = true,
    ): array {
        $renderPath = $path;
        $header = @file_get_contents($path, false, null, 0, 4096);
        if (is_string($header)) {
            $pdfOffset = strpos($header, '%PDF-');
            if ($pdfOffset === false) {
                // Handle a raw JPEG/PNG image uploaded with a .pdf extension/MIME.
                $imageInfo = @getimagesize($path);
                if ($imageInfo !== false
                    && in_array($imageInfo[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)
                    && ($imageInfo[0] * $imageInfo[1]) <= 25000000) {
                    return [$path];
                }
            } elseif ($pdfOffset > 0) {
                $raw = @file_get_contents($path);
                if (is_string($raw) && strlen($raw) > $pdfOffset) {
                    $normalized = $directory.DIRECTORY_SEPARATOR.'normalized.pdf';
                    if (@file_put_contents($normalized, substr($raw, $pdfOffset)) !== false) {
                        $renderPath = $normalized;
                    }
                }
            }
        }

        $diagnostics = [];
        if ($pdftoppm !== null) {
            // High-quality JPEG rendering avoids Poppler's slow zlib PNG compression on noisy
            // 300 DPI scanned CR pages (completing in ~0.8s instead of 18-30s) while keeping
            // full character crispness and rendering all PDF ink/annotation overlays faithfully.
            $attempts = [
                [
                    'prefix' => 'page',
                    'pattern' => 'page-*.jpg',
                    'timeout' => 20.0,
                    'args' => ['-f', '1', '-l', (string) ($maxPages + 1), '-r', '300', '-scale-to', '3200', '-gray', '-jpeg', '-jpegopt', 'quality=95'],
                ],
                [
                    'prefix' => 'page-color',
                    'pattern' => 'page-color-*.jpg',
                    'timeout' => 15.0,
                    'args' => ['-f', '1', '-l', (string) ($maxPages + 1), '-r', '250', '-scale-to', '2600', '-jpeg', '-jpegopt', 'quality=92'],
                ],
                [
                    'prefix' => 'page-png',
                    'pattern' => 'page-png-*.png',
                    'timeout' => 18.0,
                    'args' => ['-f', '1', '-l', (string) ($maxPages + 1), '-r', '200', '-scale-to', '2200', '-png'],
                ],
            ];

            foreach ($attempts as $attempt) {
                $remaining = $deadline - microtime(true);
                if ($remaining <= 1.0) {
                    break;
                }
                $prefixPath = $directory.DIRECTORY_SEPARATOR.$attempt['prefix'];
                $globPattern = $directory.DIRECTORY_SEPARATOR.$attempt['pattern'];
                $command = [$pdftoppm, ...$attempt['args'], $renderPath, $prefixPath];
                $result = $this->runProcessTolerant($command, min($attempt['timeout'], $remaining));

                if ($result['timed_out']) {
                    // Never accept half-written files left behind by a timed-out pdftoppm run.
                    foreach (glob($globPattern) ?: [] as $partial) {
                        if (is_file($partial)) {
                            @unlink($partial);
                        }
                    }
                    $diagnostics[] = [
                        'prefix' => $attempt['prefix'],
                        'exit' => $result['exit'],
                        'error' => 'timed_out: '.$result['stderr'],
                    ];

                    continue;
                }

                $rendered = $this->validRenderedImages($globPattern);
                if ($rendered !== []) {
                    if (count($rendered) > $maxPages) {
                        throw new RuntimeException("The registration document exceeds {$maxPages} pages. Upload only the OR or CR pages.");
                    }

                    return $rendered;
                }

                // Clean up any corrupt/truncated files from this failed attempt.
                foreach (glob($globPattern) ?: [] as $stale) {
                    if (is_file($stale)) {
                        @unlink($stale);
                    }
                }
                $diagnostics[] = [
                    'prefix' => $attempt['prefix'],
                    'exit' => $result['exit'],
                    'error' => $result['stderr'],
                ];
            }
        }

        // Pure-PHP embedded raster image fallback (works even if Poppler fails on scanner
        // PDFs with weird color spaces, owner permissions, broken xrefs, or missing catalogs).
        // Disabled when visual annotations/ink overlays exist so overlays are never stripped.
        if ($allowRawImageFallback) {
            $extracted = $this->extractEmbeddedPdfImages($renderPath, $parsedDocument, $directory, $maxPages);
            if ($extracted !== []) {
                return $extracted;
            }
        }

        if ($pdfFallbackText !== null) {
            return [];
        }

        if ($pdftoppmError !== null) {
            throw $pdftoppmError;
        }

        try {
            Log::warning('Registration PDF rasterization failed across all stages.', [
                'size' => @filesize($path),
                'attempts' => $diagnostics,
            ]);
        } catch (Throwable) {
            // Never let logging failures mask validation messages.
        }

        throw new RuntimeException('The PDF could not be read for OR/CR verification. Upload an unencrypted, readable PDF.');
    }

    /**
     * @return list<string>
     */
    private function validRenderedImages(string $globPattern): array
    {
        $candidates = glob($globPattern) ?: [];
        natsort($candidates);
        $valid = [];
        foreach ($candidates as $file) {
            if (! is_file($file) || ! $this->isCompleteRenderedImage($file)) {
                continue;
            }
            $valid[] = $file;
        }

        return $valid;
    }

    /**
     * Verify a rendered JPEG/PNG is not truncated or corrupt before handing it to Tesseract.
     */
    private function isCompleteRenderedImage(string $file): bool
    {
        $size = @filesize($file);
        if ($size === false || $size < 32) {
            return false;
        }
        $info = @getimagesize($file);
        if ($info === false || $info[0] <= 0 || $info[1] <= 0) {
            return false;
        }

        $tailLen = min(64, $size);
        $fh = @fopen($file, 'rb');
        if (! is_resource($fh)) {
            return false;
        }
        try {
            if (fseek($fh, -$tailLen, SEEK_END) !== 0) {
                return false;
            }
            $tail = fread($fh, $tailLen);
        } finally {
            fclose($fh);
        }
        if (! is_string($tail) || $tail === '') {
            return false;
        }

        if ($info[2] === IMAGETYPE_JPEG) {
            if (! str_contains($tail, "\xFF\xD9")) {
                return false;
            }
            if (extension_loaded('gd')) {
                $im = @imagecreatefromjpeg($file);
                if (! $im instanceof \GdImage) {
                    return false;
                }
                imagedestroy($im);
            }

            return true;
        }

        if ($info[2] === IMAGETYPE_PNG) {
            if (! str_contains($tail, 'IEND')) {
                return false;
            }
            if (extension_loaded('gd')) {
                $im = @imagecreatefrompng($file);
                if (! $im instanceof \GdImage) {
                    return false;
                }
                imagedestroy($im);
            }

            return true;
        }

        return false;
    }

    /**
     * Extract embedded raster page scans (JPEG / FlateDecode) directly from a PDF
     * without invoking external Poppler tools.
     *
     * @return list<string>
     */
    private function extractEmbeddedPdfImages(string $path, ?Document $parsedDocument, string $directory, int $maxPages): array
    {
        if (! extension_loaded('gd')) {
            return [];
        }

        $candidates = [];
        $seenHashes = [];

        $registerGd = static function (\GdImage $image, string $fingerprint) use (&$candidates, &$seenHashes): void {
            $w = imagesx($image);
            $h = imagesy($image);
            if ($w <= 0 || $h <= 0 || ($w * $h) > 25000000) {
                imagedestroy($image);

                return;
            }
            if (isset($seenHashes[$fingerprint])) {
                imagedestroy($image);

                return;
            }
            $seenHashes[$fingerprint] = true;
            $candidates[] = [
                'image' => $image,
                'w' => $w,
                'h' => $h,
                'area' => $w * $h,
            ];
        };

        $registerEncoded = static function (string $binary) use ($registerGd): void {
            $info = @getimagesizefromstring($binary);
            if ($info === false || $info[0] <= 0 || $info[1] <= 0 || ($info[0] * $info[1]) > 25000000) {
                return;
            }
            $image = @imagecreatefromstring($binary);
            if (! $image instanceof \GdImage) {
                return;
            }
            $registerGd($image, sha1($binary));
        };

        try {
            // Strategy 4a: Read image XObjects via PdfParser when catalog/objects parsed.
            if ($parsedDocument !== null) {
                try {
                    foreach ($parsedDocument->getObjects() as $object) {
                        if (count($candidates) >= 16) {
                            break;
                        }
                        $header = $object->getHeader();
                        if ($header->get('Subtype')->getContent() !== 'Image') {
                            continue;
                        }
                        $filterText = strtoupper((string) $header->get('Filter'));
                        $content = $object->getContent();
                        if (! is_string($content) || $content === '') {
                            continue;
                        }
                        if (str_contains($filterText, 'DCTDECODE') || str_starts_with($content, "\xFF\xD8\xFF")) {
                            $registerEncoded($content);
                        } elseif (str_contains($filterText, 'FLATEDECODE')
                            && ! str_contains($filterText, 'JPXDECODE')
                            && ! str_contains($filterText, 'JBIG2DECODE')
                            && ! str_contains($filterText, 'CCITTFAXDECODE')) {
                            $w = (int) $header->get('Width')->getContent();
                            $h = (int) $header->get('Height')->getContent();
                            $bpc = (int) ($header->get('BitsPerComponent')->getContent() ?: 8);
                            $cs = strtoupper((string) $header->get('ColorSpace'));
                            $image = $this->decodeFlatePdfImage($content, $w, $h, $bpc, $cs, 1);
                            if ($image instanceof \GdImage) {
                                $registerGd($image, sha1($w.'x'.$h.':'.substr($content, 0, 4096).':'.strlen($content)));
                            }
                        }
                    }
                } catch (Throwable) {
                    // Fall through to raw binary stream extraction.
                }
            }

            // Strategy 4b: Raw binary scan for embedded JPEG streams and FlateDecode Image objects
            // (succeeds even on corrupt xref tables, missing catalogs, or malformed scanner PDFs).
            if ($candidates === []) {
                $raw = @file_get_contents($path);
                if (is_string($raw) && $raw !== '' && strlen($raw) <= self::MAX_FILE_BYTES) {
                    foreach ($this->scanRawJpegsFromPdf($raw) as $jpeg) {
                        if (count($candidates) >= 16) {
                            break;
                        }
                        $registerEncoded($jpeg);
                    }
                    if ($candidates === []) {
                        foreach ($this->scanRawFlateImagesFromPdf($raw) as $decoded) {
                            if (count($candidates) >= 16) {
                                break;
                            }
                            $registerGd($decoded['image'], $decoded['hash']);
                        }
                    }
                }
            }

            if ($candidates === []) {
                return [];
            }

            // Filter out tiny embedded logos/emblems/barcodes whenever real page-sized scans exist.
            $hasPageSized = false;
            foreach ($candidates as $candidate) {
                if (max($candidate['w'], $candidate['h']) >= 600 && $candidate['area'] >= 200000) {
                    $hasPageSized = true;
                    break;
                }
            }
            $selected = $hasPageSized
                ? array_values(array_filter(
                    $candidates,
                    static fn (array $item): bool => max($item['w'], $item['h']) >= 400 && $item['area'] >= 120000
                ))
                : $candidates;

            if (count($selected) > $maxPages) {
                throw new RuntimeException("The registration document exceeds {$maxPages} pages. Upload only the OR or CR pages.");
            }

            $paths = [];
            foreach ($selected as $idx => $item) {
                $out = $directory.DIRECTORY_SEPARATOR.'extracted-'.$idx.'.png';
                if (@imagepng($item['image'], $out, 1) && is_file($out) && @filesize($out) > 0) {
                    $paths[] = $out;
                }
            }

            return $paths;
        } finally {
            foreach ($candidates as $item) {
                if (isset($item['image']) && $item['image'] instanceof \GdImage) {
                    imagedestroy($item['image']);
                }
            }
        }
    }

    /**
     * Walk JPEG markers inside raw PDF bytes to extract complete embedded JPEG streams
     * without prematurely stopping at embedded EXIF/APP thumbnail EOI markers.
     *
     * @return list<string>
     */
    private function scanRawJpegsFromPdf(string $raw): array
    {
        $jpegs = [];
        $len = strlen($raw);
        $offset = 0;

        while ($offset < $len && count($jpegs) < 16) {
            $start = strpos($raw, "\xFF\xD8\xFF", $offset);
            if ($start === false) {
                break;
            }
            $end = $this->findJpegEnd($raw, $start, $len);
            if ($end !== null && $end > $start + 64) {
                $jpegs[] = substr($raw, $start, $end - $start);
                $offset = $end;
            } else {
                $offset = $start + 3;
            }
        }

        return $jpegs;
    }

    private function findJpegEnd(string $raw, int $start, int $len): ?int
    {
        $pos = $start + 2;
        while ($pos + 1 < $len) {
            if ($raw[$pos] !== "\xFF") {
                return null;
            }
            while ($pos < $len && $raw[$pos] === "\xFF") {
                $pos++;
            }
            if ($pos >= $len) {
                return null;
            }
            $marker = ord($raw[$pos]);
            $pos++;
            if ($marker === 0xD9) { // EOI
                return $pos;
            }
            if ($marker === 0xD8 || $marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
                continue;
            }
            if ($pos + 1 >= $len) {
                return null;
            }
            $segLen = (ord($raw[$pos]) << 8) | ord($raw[$pos + 1]);
            if ($segLen < 2 || $pos + $segLen > $len) {
                return null;
            }
            $pos += $segLen;
            if ($marker === 0xDA) { // Start of Scan: scan entropy-coded data until next marker
                while ($pos + 1 < $len) {
                    $ff = strpos($raw, "\xFF", $pos);
                    if ($ff === false || $ff + 1 >= $len) {
                        return null;
                    }
                    $next = ord($raw[$ff + 1]);
                    if ($next === 0x00 || ($next >= 0xD0 && $next <= 0xD7)) {
                        $pos = $ff + 2;

                        continue;
                    }
                    if ($next === 0xFF) {
                        $pos = $ff + 1;

                        continue;
                    }
                    $pos = $ff;
                    break;
                }
            }
        }

        return null;
    }

    /**
     * Linear O(N) scan of raw PDF object streams for FlateDecode raster Image XObjects.
     *
     * @return list<array{image: \GdImage, hash: string}>
     */
    private function scanRawFlateImagesFromPdf(string $raw): array
    {
        $results = [];
        $len = strlen($raw);
        $offset = 0;

        while ($offset < $len && count($results) < 16) {
            $marker = strpos($raw, '/Image', $offset);
            if ($marker === false) {
                break;
            }
            $offset = $marker + 6;

            $dictStart = strrpos(substr($raw, max(0, $marker - 512), min($marker, 512)), '<<');
            if ($dictStart === false) {
                continue;
            }
            $absDictStart = max(0, $marker - 512) + $dictStart;
            $dictEnd = strpos($raw, '>>', $marker);
            if ($dictEnd === false || ($dictEnd - $absDictStart) > 1024) {
                continue;
            }
            $dict = substr($raw, $absDictStart + 2, $dictEnd - $absDictStart - 2);
            if (! preg_match('/\/Subtype\s*\/Image\b/', $dict)
                || ! preg_match('/\/Filter\b[^\/]*\/FlateDecode\b/i', $dict)
                || preg_match('/\/(?:DCTDecode|JPXDecode|JBIG2Decode|CCITTFaxDecode)\b/i', $dict)) {
                continue;
            }
            if (! preg_match('/\/Width\s+(\d+)/', $dict, $wm) || ! preg_match('/\/Height\s+(\d+)/', $dict, $hm)) {
                continue;
            }
            $w = (int) $wm[1];
            $h = (int) $hm[1];
            if ($w <= 0 || $h <= 0 || ($w * $h) > 25000000) {
                continue;
            }

            $streamPos = strpos($raw, 'stream', $dictEnd + 2);
            if ($streamPos === false || ($streamPos - $dictEnd) > 32) {
                continue;
            }
            $dataStart = $streamPos + 6;
            if ($dataStart < $len && $raw[$dataStart] === "\r") {
                $dataStart++;
            }
            if ($dataStart < $len && $raw[$dataStart] === "\n") {
                $dataStart++;
            }
            $endStreamPos = strpos($raw, 'endstream', $dataStart);
            if ($endStreamPos === false || $endStreamPos <= $dataStart) {
                continue;
            }
            $stream = rtrim(substr($raw, $dataStart, $endStreamPos - $dataStart), "\r\n");
            $offset = $endStreamPos + 9;

            $bpc = preg_match('/\/BitsPerComponent\s+(\d+)/', $dict, $bm) ? (int) $bm[1] : 8;
            $cs = preg_match('/\/ColorSpace\s+(\/\w+)/', $dict, $cm) ? strtoupper($cm[1]) : '';
            $predictor = preg_match('/\/Predictor\s+(\d+)/', $dict, $pm) ? (int) $pm[1] : 1;

            $decoded = @gzuncompress($stream);
            if ($decoded === false && strlen($stream) > 2) {
                $decoded = @gzinflate(substr($stream, 2));
            }
            if (! is_string($decoded) || $decoded === '') {
                continue;
            }

            $image = $this->decodeFlatePdfImage($decoded, $w, $h, $bpc, $cs, $predictor);
            if ($image instanceof \GdImage) {
                $results[] = [
                    'image' => $image,
                    'hash' => sha1($w.'x'.$h.':'.substr($decoded, 0, 4096).':'.strlen($decoded)),
                ];
            }
        }

        return $results;
    }

    private function decodeFlatePdfImage(string $pixels, int $w, int $h, int $bpc, string $colorSpace, int $predictor): ?\GdImage
    {
        if ($w <= 0 || $h <= 0 || $bpc !== 8 || ($w * $h) > 25000000) {
            return null;
        }
        $channels = str_contains($colorSpace, 'GRAY') ? 1 : (str_contains($colorSpace, 'RGB') ? 3 : 0);
        if ($channels === 0) {
            $len = strlen($pixels);
            if ($len === $w * $h * 3 || $len === ($w * 3 + 1) * $h) {
                $channels = 3;
            } elseif ($len === $w * $h || $len === ($w + 1) * $h) {
                $channels = 1;
            } else {
                return null;
            }
        }

        $rowBytes = $w * $channels;
        if ($predictor >= 10 || strlen($pixels) === ($rowBytes + 1) * $h) {
            $unfiltered = $this->unfilterPngRows($pixels, $rowBytes, $h, $channels);
            if ($unfiltered === null) {
                return null;
            }
            $pixels = $unfiltered;
        }

        if (strlen($pixels) < $rowBytes * $h) {
            return null;
        }

        $im = @imagecreatetruecolor($w, $h);
        if (! $im instanceof \GdImage) {
            return null;
        }
        $idx = 0;
        if ($channels === 3) {
            for ($y = 0; $y < $h; $y++) {
                for ($x = 0; $x < $w; $x++) {
                    $color = (ord($pixels[$idx]) << 16) | (ord($pixels[$idx + 1]) << 8) | ord($pixels[$idx + 2]);
                    imagesetpixel($im, $x, $y, $color);
                    $idx += 3;
                }
            }
        } else {
            for ($y = 0; $y < $h; $y++) {
                for ($x = 0; $x < $w; $x++) {
                    $g = ord($pixels[$idx++]);
                    imagesetpixel($im, $x, $y, ($g << 16) | ($g << 8) | $g);
                }
            }
        }

        return $im;
    }

    private function unfilterPngRows(string $data, int $rowBytes, int $height, int $bpp): ?string
    {
        if (strlen($data) < ($rowBytes + 1) * $height) {
            return null;
        }
        $out = '';
        $prev = array_fill(0, $rowBytes, 0);
        $offset = 0;
        for ($y = 0; $y < $height; $y++) {
            $filter = ord($data[$offset++]);
            $row = [];
            for ($i = 0; $i < $rowBytes; $i++) {
                $raw = ord($data[$offset++]);
                $left = $i >= $bpp ? $row[$i - $bpp] : 0;
                $up = $prev[$i];
                $upLeft = $i >= $bpp ? $prev[$i - $bpp] : 0;
                $val = match ($filter) {
                    0 => $raw,
                    1 => ($raw + $left) & 0xFF,
                    2 => ($raw + $up) & 0xFF,
                    3 => ($raw + (($left + $up) >> 1)) & 0xFF,
                    4 => ($raw + $this->paethPredictor($left, $up, $upLeft)) & 0xFF,
                    default => null,
                };
                if ($val === null) {
                    return null;
                }
                $row[$i] = $val;
            }
            $prev = $row;
            $out .= pack('C*', ...$row);
        }

        return $out;
    }

    private function paethPredictor(int $a, int $b, int $c): int
    {
        $p = $a + $b - $c;
        $pa = abs($p - $a);
        $pb = abs($p - $b);
        $pc = abs($p - $c);
        if ($pa <= $pb && $pa <= $pc) {
            return $a;
        }

        return $pb <= $pc ? $b : $c;
    }

    /**
     * @return array{exit: ?int, timed_out: bool, stdout: string, stderr: string}
     */
    private function runProcessTolerant(array $command, float $timeoutSeconds): array
    {
        try {
            $process = new Process(
                $command,
                null,
                $this->processEnv($command[0] ?? '', 1),
                null,
                max(2.0, $timeoutSeconds)
            );
            $process->run();

            return [
                'exit' => $process->getExitCode(),
                'timed_out' => false,
                'stdout' => $process->getOutput(),
                'stderr' => mb_substr(trim(preg_replace('/\s+/', ' ', $process->getErrorOutput()) ?? ''), 0, 240),
            ];
        } catch (Throwable $exception) {
            return [
                'exit' => null,
                'timed_out' => $exception instanceof \Symfony\Component\Process\Exception\ProcessTimedOutException,
                'stdout' => '',
                'stderr' => mb_substr($exception->getMessage(), 0, 240),
            ];
        }
    }

    /**
     * Build subprocess environment ensuring bundled OCR binaries always locate their
     * sibling DLLs under both CLI and Apache/XAMPP on Windows.
     *
     * @return array<string, string>
     */
    private function processEnv(string $executable, int $threads): array
    {
        $env = ['OMP_THREAD_LIMIT' => (string) $threads];
        if (PHP_OS_FAMILY === 'Windows') {
            foreach (['SystemRoot', 'WINDIR', 'TEMP', 'TMP', 'COMSPEC'] as $var) {
                $val = getenv($var);
                if (is_string($val) && $val !== '') {
                    $env[$var] = $val;
                }
            }
            $binDir = $executable !== '' ? dirname($executable) : '';
            $currentPath = getenv('PATH');
            if ($binDir !== '' && is_dir($binDir)) {
                $env['PATH'] = is_string($currentPath) && $currentPath !== ''
                    ? $binDir.';'.$currentPath
                    : $binDir;
            }
        }

        return $env;
    }

    private function runProcess(array $command, float $deadline, string $failureMessage, int $threads = 1): string
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            throw new RuntimeException('OR/CR text verification timed out. Upload a clear document with fewer pages.');
        }

        try {
            $process = new Process($command, null, $this->processEnv($command[0] ?? '', $threads), null, min(30, $remaining));
            $process->run();
        } catch (Throwable $exception) {
            throw new RuntimeException($failureMessage, 0, $exception);
        }

        if (! $process->isSuccessful()) {
            throw new RuntimeException($failureMessage);
        }

        return $process->getOutput();
    }

    /**
     * Execute multiple short OCR commands concurrently while strictly enforcing the shared deadline.
     *
     * @param  list<list<string>>  $commands
     * @return list<string>
     */
    private function runProcessesParallel(array $commands, float $deadline, string $failureMessage): array
    {
        if (count($commands) === 1) {
            return [$this->runProcess($commands[0], $deadline, $failureMessage)];
        }

        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            throw new RuntimeException('OR/CR text verification timed out. Upload a clear document with fewer pages.');
        }

        $processes = [];
        try {
            foreach ($commands as $index => $command) {
                $process = new Process($command, null, $this->processEnv($command[0] ?? '', 1), null, min(20, $remaining));
                $process->start();
                $processes[$index] = $process;
            }

            while (true) {
                $running = false;
                foreach ($processes as $process) {
                    if ($process->isRunning()) {
                        $running = true;
                        $process->checkTimeout();
                    }
                }
                if (! $running) {
                    break;
                }
                if (microtime(true) >= $deadline) {
                    throw new RuntimeException('OR/CR text verification timed out. Upload a clear document with fewer pages.');
                }
                usleep(3000);
            }

            $outputs = [];
            foreach ($processes as $index => $process) {
                if (! $process->isSuccessful()) {
                    throw new RuntimeException($failureMessage);
                }
                $outputs[$index] = $process->getOutput();
            }

            return $outputs;
        } catch (RuntimeException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new RuntimeException($failureMessage, 0, $exception);
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop(0);
                }
            }
        }
    }

    private function ocrCacheKey(string $path, string $mimeType, string $languages, string $tessdata, int $maxPages): ?string
    {
        $fileHash = @hash_file('sha256', $path);
        if ($fileHash === false) {
            return null;
        }

        return 'registration_ocr:'.self::OCR_CACHE_VERSION.':'.hash(
            'sha256',
            implode('|', [$fileHash, $mimeType, $languages, $tessdata, (string) $maxPages])
        );
    }

    private function readCachedText(string $cacheKey): ?string
    {
        try {
            $payload = Cache::get($cacheKey);
            if (! is_string($payload) || $payload === '') {
                return null;
            }
            $text = Crypt::decryptString($payload);
            if ($text === '' || strlen($text) > self::MAX_TEXT_BYTES || ! preg_match('/[\p{L}\p{N}]/u', $text)) {
                return null;
            }

            return $text;
        } catch (Throwable) {
            return null;
        }
    }

    private function writeCachedText(string $cacheKey, string $text): void
    {
        try {
            Cache::put($cacheKey, Crypt::encryptString($text), self::OCR_CACHE_TTL_SECONDS);
        } catch (Throwable) {
            // Cache unavailability must never fail local OCR.
        }
    }
}
