<?php

namespace App\Services;

use RuntimeException;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/** Extract document text locally. Uploaded document content never becomes a command. */
class RegistrationDocumentText
{
    private const MAX_FILE_BYTES = 10 * 1024 * 1024;

    private const MAX_TEXT_BYTES = 512 * 1024;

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

        $maxPages = max(1, min(5, (int) config('registration-documents.ocr.max_pages', 3)));
        if ($mimeType === 'application/pdf') {
            $document = null;
            try {
                $parserConfig = new Config;
                $parserConfig->setRetainImageContent(false);
                $parserConfig->setDecodeMemoryLimit(32 * 1024 * 1024);
                $parserConfig->setMaxNestingDepth(100);
                $document = (new Parser([], $parserConfig))->parseFile($path);
            } catch (Throwable) {
                // Poppler can still read some scanned PDFs that the text parser cannot.
            }

            if ($document !== null) {
                if (count($document->getPages()) > $maxPages) {
                    throw new RuntimeException("The registration document exceeds {$maxPages} pages. Upload only the OR or CR pages.");
                }

                try {
                    $text = $this->cleanText($document->getText());
                    if ($this->hasRegistrationFields($text)) {
                        return $text;
                    }
                } catch (Throwable) {
                    // Image-only or unsupported text falls through to local OCR.
                }
            }
        } else {
            $dimensions = @getimagesize($path);
            if ($dimensions === false || $dimensions[0] * $dimensions[1] > 25000000) {
                throw new RuntimeException('The OR/CR image is unreadable or too large. Upload a clear image of up to 25 megapixels.');
            }
        }

        if (! config('registration-documents.ocr.enabled', true)) {
            throw new RuntimeException('This OR/CR needs OCR. Ask the system administrator to enable local registration document OCR.');
        }

        $tesseract = $this->executable('tesseract', 'REGISTRATION_OCR_TESSERACT');
        $languages = (string) config('registration-documents.ocr.languages', 'eng+spa');
        if (! preg_match('/\A[a-zA-Z0-9_]+(?:\+[a-zA-Z0-9_]+)*\z/', $languages)) {
            throw new RuntimeException('Registration OCR languages are invalid. Ask the system administrator to check REGISTRATION_OCR_LANGUAGES.');
        }

        $deadline = microtime(true) + max(5, min(90, (int) config('registration-documents.ocr.timeout', 45)));
        $directory = $this->temporaryDirectory();

        try {
            $images = [$path];
            if ($mimeType === 'application/pdf') {
                $pdftoppm = $this->executable('pdftoppm', 'REGISTRATION_OCR_PDFTOPPM');
                $this->runProcess([
                    $pdftoppm, '-f', '1', '-l', (string) ($maxPages + 1),
                    '-r', '250', '-scale-to', '3500', '-png', $path, $directory.DIRECTORY_SEPARATOR.'page',
                ], $deadline, 'The PDF could not be read for OR/CR verification. Upload an unencrypted, readable PDF.');

                $images = glob($directory.DIRECTORY_SEPARATOR.'page-*.png') ?: [];
                natsort($images);
                if (count($images) > $maxPages) {
                    throw new RuntimeException("The registration document exceeds {$maxPages} pages. Upload only the OR or CR pages.");
                }
                if ($images === []) {
                    throw new RuntimeException('No readable pages were found in the OR/CR PDF. Upload a clear scan.');
                }
            }

            $text = [];
            foreach ($images as $index => $image) {
                $image = $this->images->prepare($image, $directory.DIRECTORY_SEPARATOR.'prepared-'.$index.'.png');
                $output = $directory.DIRECTORY_SEPARATOR.'text-'.$index;
                $command = [$tesseract, $image, $output, '-l', $languages, '--psm', '3', '--dpi', '300', '-c', 'preserve_interword_spaces=1'];
                $tessdata = trim((string) config('registration-documents.ocr.tessdata', ''));
                if ($tessdata !== '') {
                    array_push($command, '--tessdata-dir', $tessdata);
                }
                array_push($command, 'txt', 'tsv');
                $this->runProcess($command, $deadline, 'OCR could not read the OR/CR. Upload a clear scan, or ask the administrator to check Tesseract and the configured language data.');
                $result = $output.'.txt';
                if (! is_file($result) || filesize($result) > self::MAX_TEXT_BYTES) {
                    throw new RuntimeException('OCR did not produce readable OR/CR text. Upload a clearer document.');
                }
                $pageText = file_get_contents($result);
                $tsv = $output.'.tsv';
                if (is_file($tsv) && filesize($tsv) <= 4 * self::MAX_TEXT_BYTES) {
                    $pageText = $this->images->refine($image, $pageText, file_get_contents($tsv), $directory,
                        function (string $crop, int $mode, bool $identifiers) use ($tesseract, $languages, $tessdata, $deadline): string {
                            $command = [$tesseract, $crop, 'stdout', '-l', $languages, '--psm', (string) $mode, '--dpi', '300'];
                            if ($tessdata !== '') {
                                array_push($command, '--tessdata-dir', $tessdata);
                            }
                            if ($identifiers) {
                                array_push($command, '-c', 'tessedit_char_whitelist=ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789', '-c', 'load_system_dawg=0', '-c', 'load_freq_dawg=0');
                            }

                            return $this->runProcess($command, $deadline, 'OCR could not read a registration document field. Upload a clearer scan.');
                        });
                }
                $text[] = $pageText;
            }

            $text = $this->cleanText(implode("\n\n", $text));
            if (! preg_match('/[\p{L}\p{N}]/u', $text)) {
                throw new RuntimeException('No text could be read from this OR/CR. Upload a clear, upright scan.');
            }

            return $text;
        } finally {
            foreach (glob($directory.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                if (is_file($file) || is_link($file)) {
                    @unlink($file);
                }
            }
            @rmdir($directory);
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

    private function runProcess(array $command, float $deadline, string $failureMessage): string
    {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 0) {
            throw new RuntimeException('OR/CR text verification timed out. Upload a clear document with fewer pages.');
        }

        try {
            $process = new Process($command, null, ['OMP_THREAD_LIMIT' => '1'], null, min(30, $remaining));
            $process->run();
        } catch (Throwable $exception) {
            throw new RuntimeException($failureMessage, 0, $exception);
        }

        if (! $process->isSuccessful()) {
            throw new RuntimeException($failureMessage);
        }

        return $process->getOutput();
    }
}
