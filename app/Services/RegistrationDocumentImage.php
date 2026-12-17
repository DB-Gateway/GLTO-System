<?php

namespace App\Services;

use GdImage;

/** Improve scan legibility without using the entered vehicle values as OCR hints. */
class RegistrationDocumentImage
{
    /** @var array<string, bool> */
    private array $deskewedPaths = [];

    public function __construct(private readonly RegistrationIdentifierOcr $identifiers = new RegistrationIdentifierOcr) {}

    public function wasDeskewed(string $path): bool
    {
        return $this->deskewedPaths[$path] ?? false;
    }

    public function prepare(string $path, string $output): string
    {
        unset($this->deskewedPaths[$output]);
        $size = @getimagesize($path);
        if (! extension_loaded('gd') || ! $size || $size[0] * $size[1] > 16000000) {
            return $path;
        }
        $scale = min(3, 3200 / max($size[0], $size[1]));
        $source = $this->open($path, $size[2]);
        if (! $source) {
            return $path;
        }
        $working = $source;
        $ownsWorking = false;
        try {
            $skewAngle = $this->detectSkewAngle($source);
            if ($scale >= 1.25) {
                // IMG_HERMITE avoids PHP GD's bicubic wraparound/staircasing artifacts on small text.
                $scaled = imagescale($source, (int) round($size[0] * $scale), (int) round($size[1] * $scale), IMG_HERMITE);
                if (! $scaled) {
                    return $path;
                }
                $working = $scaled;
                $ownsWorking = true;
            }

            if ($skewAngle !== 0.0) {
                $rotated = @imagerotate($working, $skewAngle, 0xFFFFFF);
                if ($rotated instanceof GdImage) {
                    $rotW = imagesx($rotated);
                    $rotH = imagesy($rotated);
                    if ($rotW * $rotH <= 16000000) {
                        if ($ownsWorking) {
                            imagedestroy($working);
                        }
                        $working = $rotated;
                        $ownsWorking = true;
                        $this->deskewedPaths[$output] = true;
                    } else {
                        imagedestroy($rotated);
                    }
                }
            }

            imagefilter($working, IMG_FILTER_GRAYSCALE);

            // Fast compression level 1 avoids zlib slowdowns and large uncompressed disk writes.
            return imagepng($working, $output, 1) ? $output : $path;
        } finally {
            if ($ownsWorking) {
                imagedestroy($working);
            }
            imagedestroy($source);
        }
    }

    /**
     * @param  callable(string, int, bool): string  $readCrop
     * @param  null|callable(string, int): string  $readHocr
     * @param  null|callable(list<array{path: string, mode: int}>): list<string>  $readHocrBatch
     */
    public function refine(
        string $path,
        string $text,
        string $tsv,
        string $directory,
        callable $readCrop,
        ?string $originalPath = null,
        ?callable $readHocr = null,
        ?callable $readHocrBatch = null,
    ): string {
        $size = @getimagesize($path);
        if (! extension_loaded('gd') || ! $size || $size[0] * $size[1] > 16000000) {
            return $text;
        }
        $words = $this->words($tsv);
        $source = null;
        $originalSource = null;
        $originalSize = null;
        if ($originalPath !== null && $originalPath !== $path) {
            $candidateSize = @getimagesize($originalPath);
            if ($candidateSize && $candidateSize[0] * $candidateSize[1] <= 25000000) {
                $originalSize = $candidateSize;
            }
        }
        $cropIndex = 0;

        $hocrBatch = $readHocrBatch ?? ($readHocr !== null
            ? static fn (array $jobs): array => array_map(
                static fn (array $job): string => $readHocr($job['path'], $job['mode']),
                $jobs
            )
            : null);

        $read = function (array $box, int $mode, bool $identifiers = false, bool $invert = false) use ($path, $size, $directory, $readCrop, &$source, &$cropIndex): string {
            $source ??= $this->open($path, $size[2]);
            if (! $source) {
                return '';
            }
            $crop = $this->crop($source, $box, $invert);
            try {
                $output = $directory.'/region-'.($cropIndex++).'.png';
                if (! imagepng($crop, $output, 0)) {
                    return '';
                }

                return trim($readCrop($output, $mode, $identifiers));
            } finally {
                imagedestroy($crop);
            }
        };

        $prepareIdentifierJob = function (array $prepBox, array $cellBounds) use (
            $path, $size, $originalPath, $originalSize, &$source, &$originalSource
        ): ?array {
            if ($originalPath !== null && $originalSize !== null) {
                $originalSource ??= $this->open($originalPath, $originalSize[2]);
            }
            if ($originalSource && $originalSize !== null) {
                $sx = $originalSize[0] / max(1, $size[0]);
                $sy = $originalSize[1] / max(1, $size[1]);
                $minX = (int) floor($cellBounds[0] * $sx);
                $minY = (int) floor($cellBounds[1] * $sy);
                $maxX = (int) ceil($cellBounds[2] * $sx);
                $maxY = (int) ceil($cellBounds[3] * $sy);

                $ox = max($minX, (int) floor($prepBox[0] * $sx) - 4);
                $oy = max($minY, (int) floor($prepBox[1] * $sy) - 3);
                $ox2 = min($maxX, (int) ceil(($prepBox[0] + $prepBox[2]) * $sx) + 4);
                $oy2 = min($maxY, (int) ceil(($prepBox[1] + $prepBox[3]) * $sy) + 3);

                return [
                    'source' => $originalSource,
                    'box' => [$ox, $oy, max(1, $ox2 - $ox), max(1, $oy2 - $oy)],
                ];
            }

            $source ??= $this->open($path, $size[2]);
            if (! $source) {
                return null;
            }
            $cx = max($cellBounds[0], $prepBox[0] - 8);
            $cy = max($cellBounds[1], $prepBox[1] - 6);
            $cx2 = min($cellBounds[2], $prepBox[0] + $prepBox[2] + 8);
            $cy2 = min($cellBounds[3], $prepBox[1] + $prepBox[3] + 6);

            return [
                'source' => $source,
                'box' => [$cx, $cy, max(1, $cx2 - $cx), max(1, $cy2 - $cy)],
            ];
        };

        try {
            // Recover white-on-black CERTIFICATE OF REGISTRATION banner when full-page OCR misses it.
            if (! preg_match('/^\h*CERTIFICATE\h+OF\h+REGISTRATION\b/imu', $text)) {
                $bannerHeaders = $this->findTableHeaders($words, false);
                if (isset($bannerHeaders['CHASSIS']) && (isset($bannerHeaders['ENGINE']) || isset($bannerHeaders['VIN']) || isset($bannerHeaders['FILE']))) {
                    $anchor = $bannerHeaders['PLATE'] ?? $bannerHeaders['ENGINE'] ?? $bannerHeaders['CHASSIS'];
                    $leftX = isset($bannerHeaders['PLATE'])
                        ? $bannerHeaders['PLATE']['x'] - 20
                        : max(0, $anchor['x'] - (int) round($size[0] * 0.25));
                    $title = $read(
                        [$leftX, $anchor['y'] - (int) round($anchor['h'] * 6.0), (int) round($size[0] * 0.44), (int) round($anchor['h'] * 5.2)],
                        6,
                        false,
                        true
                    );
                    if (preg_match('/\bCERTIFICATE\h+OF\h+REGISTRATION\b/iu', $title)) {
                        $text = "CERTIFICATE OF REGISTRATION\n".$text;
                    }
                }
            }

            $refinedTableCells = false;
            $tableValues = [];
            if (preg_match('/^\h*CERTIFICATE\h+OF\h+REGISTRATION\b/imu', $text)) {
                $headers = $this->findTableHeaders($words, $hocrBatch !== null);
                $rowBottomY = $this->findIdentifierRowBottom($words, $headers, $hocrBatch !== null);
                $pendingBatchJobs = [];
                $pendingMeta = [];

                foreach (['ENGINE' => 'CHASSIS', 'CHASSIS' => 'VIN'] as $label => $rightLabel) {
                    if (! isset($headers[$label]) || $rowBottomY === null) {
                        continue;
                    }
                    $left = $headers[$label];
                    $rightX = $this->identifierColumnRightEdge($headers, $words, $label, $rightLabel, $hocrBatch !== null);
                    if ($rightX === null || $rightX <= $left['x']) {
                        continue;
                    }
                    $values = array_values(array_filter($words, fn ($word) => $word['x'] >= $left['x']
                        && $rightX > $word['x'] + $word['w']
                        && $word['y'] > $left['y'] + $left['h']
                        && $rowBottomY > $word['y'] + $word['h']
                        && preg_match('/[A-Z0-9]/', $word['text'])));
                    if (! $values) {
                        continue;
                    }
                    $original = implode(' ', array_column($values, 'text'));
                    $cellBounds = [
                        $left['x'],
                        $left['y'] + $left['h'] + 2,
                        $rightX - 2,
                        $rowBottomY - 2,
                    ];

                    if ($hocrBatch === null) {
                        if (min(array_column($values, 'confidence')) >= 85) {
                            continue;
                        }
                        // Only reread an identifier cell, never a VIN or unrelated note.
                        if (! preg_match('/\A[A-Z0-9,. ]{8,24}\z/D', $original)) {
                            continue;
                        }
                        $x = min(array_column($values, 'x'));
                        $y = min(array_column($values, 'y'));
                        $width = max(array_map(fn ($word) => $word['x'] + $word['w'], $values)) - $x;
                        $height = max(array_map(fn ($word) => $word['y'] + $word['h'], $values)) - $y;
                        $value = $read([$x - 8, $y - 6, $width + 16, $height + 12], 7, true);
                        if (! preg_match('/\A(?=[A-Z0-9]*[A-Z])(?=[A-Z0-9]*[0-9])[A-Z0-9]{8,24}\z/D', $value)) {
                            continue;
                        }
                        $tableValues[$label] = $value;
                        $pattern = implode('\h+', array_map(fn ($word) => preg_quote($word['text'], '/'), $values));
                        $text = preg_replace('/(?<![\p{L}\p{N}])'.$pattern.'(?![\p{L}\p{N}])/u', $value, $text, 1) ?? $text;

                        continue;
                    }

                    if (! preg_match('/\A[A-Z0-9,._|:\-\' ]{6,28}\z/D', $original)) {
                        continue;
                    }
                    $x = min(array_column($values, 'x'));
                    $y = min(array_column($values, 'y'));
                    $width = max(array_map(fn ($word) => $word['x'] + $word['w'], $values)) - $x;
                    $height = max(array_map(fn ($word) => $word['y'] + $word['h'], $values)) - $y;

                    $origScaleY = $originalSize ? ($originalSize[1] / max(1, $size[1])) : 1.0;
                    $origHeight = $height * $origScaleY;
                    $needsRefine = min(array_column($values, 'confidence')) < 96
                        || $origHeight <= 28
                        || count($values) > 1
                        || (bool) preg_match('/[B86GS530O1I2Z,._|:\-\']/', $original);
                    $refinedTableCells = true;

                    if (! $needsRefine) {
                        $clean = preg_replace('/\s+/', '', $original);
                        if (preg_match('/\A(?=[A-Z0-9]*[A-Z])(?=[A-Z0-9]*[0-9])[A-Z0-9]{8,24}\z/D', $clean)) {
                            $tableValues[$label] = $clean;
                        }

                        continue;
                    }

                    $job = $prepareIdentifierJob([$x, $y, $width, $height], $cellBounds);
                    if ($job !== null) {
                        $pendingBatchJobs[$label] = $job;
                        $pendingMeta[$label] = $values;
                    }
                }

                // Run ENGINE and CHASSIS identifier OCR concurrently in batched parallel waves.
                if ($hocrBatch !== null && $pendingBatchJobs !== []) {
                    $batchValues = $this->identifiers->readCells($pendingBatchJobs, $directory, $cropIndex, $hocrBatch);
                    foreach ($batchValues as $label => $value) {
                        if (! preg_match('/\A(?=[A-Z0-9]*[A-Z])(?=[A-Z0-9]*[0-9])[A-Z0-9]{8,24}\z/D', $value)) {
                            continue;
                        }
                        $tableValues[$label] = $value;
                        $pattern = implode('\h+', array_map(fn ($word) => preg_quote($word['text'], '/'), $pendingMeta[$label]));
                        $text = preg_replace('/(?<![\p{L}\p{N}])'.$pattern.'(?![\p{L}\p{N}])/u', $value, $text, 1) ?? $text;
                    }
                }

                // If Tesseract's page layout split any heading out of a visually aligned CR table row
                // (e.g. PLATE NO. moved off the ENGINE/CHASSIS line, causing column shift), bind each
                // visually verified cell value inline to its own heading.
                $rowHeadersAligned = isset($headers['ENGINE'], $headers['CHASSIS'])
                    && abs($headers['ENGINE']['y'] - $headers['CHASSIS']['y']) <= 2 * $headers['ENGINE']['h'];
                $hasPlateOnRow = isset($headers['PLATE'], $headers['ENGINE'])
                    && $headers['ENGINE']['x'] > $headers['PLATE']['x']
                    && abs($headers['ENGINE']['y'] - $headers['PLATE']['y']) <= 2 * $headers['PLATE']['h'];
                $rowFractured = $rowHeadersAligned && ($hasPlateOnRow
                    ? ! preg_match('/\bPLATE\b.*\bENGINE\b.*\bCHASS?IS\b/iu', $text)
                    : ! preg_match('/\bENGINE\b.*\bCHASS?IS\b/iu', $text));
                if ($hocrBatch !== null && $tableValues !== [] && $rowFractured) {
                    if ($hasPlateOnRow && $rowBottomY !== null) {
                        $plateWords = array_values(array_filter($words, fn ($word) => $word['x'] >= $headers['PLATE']['x']
                            && $headers['ENGINE']['x'] > $word['x'] + $word['w']
                            && $word['y'] > $headers['PLATE']['y'] + $headers['PLATE']['h']
                            && $rowBottomY > $word['y'] + $word['h']
                            && preg_match('/[A-Z0-9]/', $word['text'])));
                        if ($plateWords !== []) {
                            usort($plateWords, fn ($a, $b) => $a['x'] <=> $b['x']);
                            $plateText = implode(' ', array_column($plateWords, 'text'));
                            $text = preg_replace('/(\bPLATE\h*(?:NO\.?|NUMBER))(?=\h*$|\h{2,})/imu', '$1: '.$plateText, $text, 1) ?? $text;
                        }
                    }
                    if (isset($tableValues['ENGINE'])) {
                        $text = preg_replace('/(\bENGINE\h*(?:NO\.?|NUMBER))(?=\h*$|\h{2,})/imu', '$1: '.$tableValues['ENGINE'], $text, 1) ?? $text;
                    }
                    if (isset($tableValues['CHASSIS'])) {
                        $text = preg_replace('/(\bCHASS?IS\h*(?:NO\.?|NUMBER))(?=\h*$|\h{2,})/imu', '$1: '.$tableValues['CHASSIS'], $text, 1) ?? $text;
                    }
                    if (isset($headers['VIN']) && $rowBottomY !== null) {
                        $vinWords = array_values(array_filter($words, fn ($word) => $word['x'] >= $headers['VIN']['x'] - 10
                            && $word['y'] > $headers['VIN']['y'] + $headers['VIN']['h']
                            && $rowBottomY > $word['y'] + $word['h']
                            && preg_match('/[A-Z0-9]/', $word['text'])));
                        if ($vinWords !== []) {
                            usort($vinWords, fn ($a, $b) => $a['x'] <=> $b['x']);
                            $vinText = preg_replace('/\s+/', '', implode('', array_column($vinWords, 'text')));
                            if (is_string($vinText) && preg_match('/\A(?=[A-Z0-9-]*[A-Z])(?=[A-Z0-9-]*[0-9])[A-Z0-9-]{8,24}\z/D', $vinText)) {
                                $text = preg_replace('/(\bVIN\b)(?=\h*$|\h{2,})/imu', '$1: '.$vinText, $text, 1) ?? $text;
                            }
                        }
                    }
                }
            }

            // Also refine inline ENGINE NO. / CHASSIS NO. values printed on ORs or single-column CRs.
            if ($hocrBatch !== null && ! $refinedTableCells) {
                $text = $this->refineInlineIdentifiers($words, $text, $size, $directory, $cropIndex, $prepareIdentifierJob, $hocrBatch);
            }

            if (preg_match('/^\h*CERTIFICATE\h+OF\h+REGISTRATION\b/imu', $text)) {
                $handledColorHeading = false;
                foreach ($words as $heading) {
                    if (strtoupper(trim($heading['text'], ' .:')) !== 'COLOR') {
                        continue;
                    }
                    // Read the entire color cell separately: CR colors can occupy two lines
                    // where full-page OCR splits line 1 and line 2 across neighboring columns.
                    $right = array_filter($words, fn ($word) => $word['x'] > $heading['x'] + $heading['w']
                        && abs($word['y'] - $heading['y']) <= max($heading['h'] * 0.65, 10));
                    $below = array_filter($words, fn ($word) => $word['y'] > $heading['y'] + 2 * $heading['h']
                        && abs($word['x'] - $heading['x']) < 4 * $heading['h']
                        && strtoupper(trim($word['text'], ' .:')) === 'SERIES');
                    if (! $below) {
                        $below = array_filter($words, fn ($word) => $word['y'] > $heading['y'] + 2 * $heading['h']
                            && $word['y'] < $heading['y'] + 14 * $heading['h']
                            && in_array(strtoupper(trim($word['text'], ' .:')), ['BODY', 'SERIES', 'GROSS', 'NET'], true));
                    }
                    if (! $right || ! $below) {
                        continue;
                    }
                    $handledColorHeading = true;
                    $left = max(0, $heading['x'] - 8);
                    $top = $heading['y'] + (int) ceil($heading['h'] * .7) + 3;
                    $rightEdge = min(array_column($right, 'x')) - 10;
                    $bottom = min(array_column($below, 'y')) - 4;
                    if ($rightEdge <= $left || $bottom <= $top || $bottom - $top > 14 * $heading['h']) {
                        continue;
                    }
                    $cellWords = array_values(array_filter($words, fn ($word) => $word['x'] >= $left
                        && $rightEdge >= $word['x'] + $word['w'] && $word['y'] >= $top && $bottom >= $word['y'] + $word['h']));
                    $color = $read([$left, $top, $rightEdge - $left, $bottom - $top], 6);
                    $color = preg_replace('/\s+/u', ' ', trim($color, " \t\n\r\0\x0B|_[]'\"—–-"));
                    if (! is_string($color) || ! preg_match('/^[A-Z][A-Z0-9\h\/,&().-]{2,120}$/D', $color) || ! preg_match('/[A-Z]{3,}/', $color)) {
                        continue;
                    }
                    $replaced = 0;
                    if ($cellWords !== []) {
                        $pattern = implode('\s+', array_map(fn ($word) => preg_quote($word['text'], '/'), $cellWords));
                        $updated = preg_replace('/(?<![\p{L}\p{N}])'.$pattern.'(?![\p{L}\p{N}])/u', $color, $text, 1, $replaced);
                        if ($updated !== null && $replaced > 0) {
                            $text = $updated;
                        }
                    }
                    // Always bind the cropped CR table cell value inline to the COLOR heading:
                    // full-page OCR can split a 2-line color across rows, shift columns on blank
                    // neighbors, or fracture multi-column table headings onto separate lines
                    // (e.g. PASSENGER CAPACITY / COLOR / TYPE OF FUEL), leaving COLOR directly above another heading.
                    $text = preg_replace('/(\bCOLOR\b)(?=\h*$|\h{2,})/imu', '$1: '.$color, $text, 1) ?? $text;
                    break;
                }

                // Recover the COLOR cell when full-page OCR dropped the faint small "COLOR" heading
                // between PASSENGER CAPACITY and TYPE OF FUEL above SERIES on an LTO Form No. 3 CR.
                if (! $handledColorHeading && ! preg_match('/\bCOLOU?R\b/iu', $text)) {
                    $passenger = null;
                    foreach ($words as $word) {
                        if (strtoupper(trim($word['text'], ' .:')) === 'PASSENGER') {
                            $passenger = $word;
                            break;
                        }
                    }
                    if ($passenger !== null) {
                        $series = null;
                        foreach ($words as $word) {
                            if (strtoupper(trim($word['text'], ' .:')) === 'SERIES'
                                && $word['x'] > $passenger['x'] + $passenger['w']
                                && $word['y'] > $passenger['y'] + 2 * $passenger['h']
                                && $word['y'] < $passenger['y'] + 14 * $passenger['h']) {
                                $series = $word;
                                break;
                            }
                        }
                        if ($series !== null) {
                            $right = array_filter($words, fn ($word) => $word['x'] > $series['x'] + $series['w']
                                && abs($word['y'] - $passenger['y']) <= max($passenger['h'] * 0.85, 12)
                                && in_array(strtoupper(trim($word['text'], ' .:')), ['TYPE', 'FUEL', 'CLASSIFICATION'], true));
                            if ($right !== []) {
                                $left = max(0, $series['x'] - 8);
                                $rightEdge = min(array_column($right, 'x')) - 10;
                                $top = $passenger['y'] + (int) ceil($passenger['h'] * .7) + 3;
                                $bottom = $series['y'] - 4;
                                if ($rightEdge > $left && $bottom > $top && $bottom - $top <= 14 * $passenger['h']) {
                                    $headerCrop = $read(
                                        [$left, max(0, $passenger['y'] - 6), min($rightEdge - $left, max(160, $series['w'] * 2)), (int) round($passenger['h'] * 1.9)],
                                        6
                                    );
                                    if (preg_match('/\bCOLO(?:U?R)?\b/iu', $headerCrop)) {
                                        $color = $read([$left, $top, $rightEdge - $left, $bottom - $top], 6);
                                        $color = preg_replace('/\s+/u', ' ', trim($color, " \t\n\r\0\x0B|_[]'\"—–-"));
                                        $lineToInject = (is_string($color)
                                            && preg_match('/^[A-Z][A-Z0-9\h\/,&().-]{2,120}$/D', $color)
                                            && preg_match('/[A-Z]{3,}/', $color))
                                            ? "\nCOLOR: ".$color."\n"
                                            : "\nCOLOR:\n";
                                        $injected = preg_replace('/(?=\n[^\n]*\b(?:BODY\h+TYPE|SERIES)\b)/iu', $lineToInject, $text, 1, $count);
                                        if ($injected !== null && $count > 0) {
                                            $text = $injected;
                                        } else {
                                            $text .= $lineToInject;
                                        }
                                    }
                                }
                            }
                        }
                    }
                }
            }

            if (! preg_match('/^\h*OFFICIAL\h+RECEIPT\b/imu', $text)) {
                foreach ($words as $word) {
                    if (strtoupper($word['text']) !== 'RECEIVED') {
                        continue;
                    }
                    // White receipt titles on a dark box can disappear in page segmentation.
                    // OCR the printed title above RECEIVED FROM; do not infer it from a filename.
                    $title = $read([$word['x'] - 20, $word['y'] - 5 * $word['h'], (int) ($size[0] * .25), (int) ($word['h'] * 4.5)], 6, false, true);
                    if (preg_match('/\bOFFICIAL\h+RECEIPT\b/u', $title)) {
                        $text = "OFFICIAL RECEIPT\n".$text;
                    }
                    break;
                }
            }

            // Strip right-hand QR-code OCR noise from the OR header (RECEIVED FROM, customer, ADDRESS)
            // so stray QR tokens (e.g. `"`, `a; a ;`, `a A be :`, `Pius J`) never corrupt names/addresses
            // on scanned images or scanned PDFs.
            if (preg_match('/^\h*OFFICIAL\h+RECEIPT\b/imu', $text)) {
                $text = $this->stripOfficialReceiptQrNoise($tsv, $text, $size);
            }

            // Recover an underlined bold customer name under RECEIVED FROM if full-page layout analysis dropped it
            // or replaced it with stray non-letter QR/underline noise (e.g. `"` or `21+`).
            if (preg_match('/^\h*OFFICIAL\h+RECEIPT\b/imu', $text)
                && preg_match('/(\bRECEIVED\h+FROM\b[^\n]*\n)([^\p{L}]*)(?=\bADDRESS\b)/iu', $text)) {
                $receivedWord = null;
                foreach ($words as $word) {
                    if (strtoupper($word['text']) === 'RECEIVED') {
                        $receivedWord = $word;
                        break;
                    }
                }
                if ($receivedWord !== null) {
                    $addressWord = null;
                    foreach ($words as $word) {
                        if (strtoupper(trim($word['text'], ' .:')) === 'ADDRESS'
                            && $word['y'] > $receivedWord['y'] + $receivedWord['h']
                            && $word['y'] < $receivedWord['y'] + 12 * $receivedWord['h']) {
                            $addressWord = $word;
                            break;
                        }
                    }
                    if ($addressWord !== null) {
                        $bandTop = $receivedWord['y'] + $receivedWord['h'] + 2;
                        $bandHeight = $addressWord['y'] - $bandTop - 2;
                        if ($bandHeight > 8) {
                            $cropLeft = max(0, $receivedWord['x'] - 20);
                            $cropRight = $cropLeft + (int) round($size[0] * 0.50);
                            // Stop before the right-hand QR code (aligned beneath TIN / Date in the header).
                            foreach ($words as $word) {
                                $wUpper = strtoupper(trim($word['text'], ' .:;|'));
                                if (in_array($wUpper, ['TIN', 'DATE'], true)
                                    && $word['y'] < $receivedWord['y']
                                    && $word['y'] > $receivedWord['y'] - 15 * $receivedWord['h']
                                    && $word['x'] > $cropLeft + (int) round($size[0] * 0.35)) {
                                    $cropRight = min($cropRight, $word['x'] + (int) round($size[0] * 0.06));
                                }
                            }
                            $cropWidth = max(40, $cropRight - $cropLeft);
                            $recovered = $read(
                                [$cropLeft, $bandTop, $cropWidth, $bandHeight],
                                6
                            );
                            $recovered = preg_replace('/\s+/u', ' ', trim($recovered)) ?? '';
                            if ($recovered === '' || ! preg_match('/\p{L}/u', $recovered)) {
                                // A bold horizontal underline directly beneath the customer name can make
                                // PSM 6 drop the text; retry above the underline (PSM 6 first to keep word spaces).
                                $trimmedHeight = max(12, (int) round($bandHeight * 0.78));
                                $recovered = $read([$cropLeft, $bandTop, $cropWidth, $trimmedHeight], 6);
                                $recovered = preg_replace('/\s+/u', ' ', trim($recovered)) ?? '';
                                if ($recovered === '' || ! preg_match('/\p{L}/u', $recovered)) {
                                    $recovered = $read([$cropLeft, $bandTop, $cropWidth, $trimmedHeight], 7);
                                    $recovered = preg_replace('/\s+/u', ' ', trim($recovered)) ?? '';
                                }
                            }
                            if ($recovered !== '' && preg_match('/\p{L}/u', $recovered)) {
                                $text = preg_replace(
                                    '/(\bRECEIVED\h+FROM\b[^\n]*\n)([^\p{L}]*)(?=\bADDRESS\b)/iu',
                                    '$1'.$recovered."\n",
                                    $text,
                                    1
                                ) ?? $text;
                            }
                        }
                    }
                }
            }

            // When crooked or slightly curved OR scans cause Tesseract to split PAYMENT DETAILS
            // labels and values into separate vertical blocks, bind each empty label to its
            // geometrically aligned value on the same horizontal row.
            if (preg_match('/^\h*OFFICIAL\h+RECEIPT\b/imu', $text)) {
                $text = $this->bindOfficialReceiptRowValues($words, $text, $size);
            }

            return $text;
        } finally {
            if ($source) {
                imagedestroy($source);
            }
            if ($originalSource) {
                imagedestroy($originalSource);
            }
        }
    }

    /**
     * Detect global page skew (in degrees for GD imagerotate) using horizontal-edge
     * projection variance. Straight scans return 0.0 so they are never unnecessarily rotated.
     */
    private function detectSkewAngle(GdImage $source): float
    {
        $w = imagesx($source);
        $h = imagesy($source);
        if ($w < 200 || $h < 200) {
            return 0.0;
        }

        $targetW = min(480, $w);
        $scale = $targetW / max(1, $w);
        $sw = max(1, (int) round($w * $scale));
        $sh = max(1, (int) round($h * $scale));
        $small = $sw < $w ? imagescale($source, $sw, $sh, IMG_BILINEAR_FIXED) : null;
        $probe = $small instanceof GdImage ? $small : $source;
        if (! ($small instanceof GdImage)) {
            $sw = $w;
            $sh = $h;
        }

        $x0 = (int) round($sw * 0.08);
        $x1 = (int) round($sw * 0.92);
        $y0 = (int) round($sh * 0.08);
        $y1 = (int) round($sh * 0.92);

        $pts = [];
        $cx = $sw / 2.0;
        $cy = $sh / 2.0;
        $prevRow = [];
        for ($y = $y0; $y < $y1; $y++) {
            $row = [];
            for ($x = $x0; $x < $x1; $x++) {
                $rgb = imagecolorat($probe, $x, $y);
                $row[$x] = ((($rgb >> 16) & 0xFF) + (($rgb >> 8) & 0xFF) + ($rgb & 0xFF)) / 3.0;
            }
            if ($prevRow !== []) {
                for ($x = $x0 + 1; $x < $x1 - 1; $x += 2) {
                    $gy = abs($row[$x] - $prevRow[$x]);
                    $gx = abs($row[$x + 1] - $row[$x - 1]);
                    if ($gy > 35.0 && $gy > $gx * 0.8) {
                        $pts[] = [$x - $cx, $y - $cy];
                    }
                }
            }
            $prevRow = $row;
        }

        if ($small instanceof GdImage) {
            imagedestroy($small);
        }

        if (count($pts) < 150) {
            return 0.0;
        }

        $score = static function (float $deg) use ($pts, $cy): float {
            $rad = deg2rad($deg);
            $sin = sin($rad);
            $cos = cos($rad);
            $bins = [];
            foreach ($pts as [$dx, $dy]) {
                $ry = (int) round(-$dx * $sin + $dy * $cos + $cy);
                $bins[$ry] = ($bins[$ry] ?? 0) + 1;
            }
            $energy = 0.0;
            foreach ($bins as $count) {
                $energy += $count * $count;
            }

            return $energy;
        };

        $zeroScore = $score(0.0);
        if ($zeroScore <= 0.0) {
            return 0.0;
        }

        $bestAngle = 0.0;
        $bestScore = $zeroScore;
        for ($angle = -10.0; $angle <= 10.01; $angle += 0.5) {
            $s = $score($angle);
            if ($s > $bestScore) {
                $bestScore = $s;
                $bestAngle = $angle;
            }
        }
        $center = $bestAngle;
        for ($angle = $center - 0.5; $angle <= $center + 0.51; $angle += 0.1) {
            $s = $score($angle);
            if ($s > $bestScore) {
                $bestScore = $s;
                $bestAngle = $angle;
            }
        }

        if (abs($bestAngle) < 0.6 || ($bestScore / $zeroScore) < 1.20) {
            return 0.0;
        }

        return round($bestAngle, 2);
    }

    /**
     * Remove OCR tokens emitted from an Official Receipt's right-hand QR code box
     * (strictly between the upper TIN/Date header and the lower TIN/LTO Client ID line,
     * strictly to the right of the left-column text margin) without altering genuine
     * customer names or address text.
     */
    private function stripOfficialReceiptQrNoise(string $tsv, string $text, array $size): string
    {
        $pageW = max(1, (int) ($size[0] ?? 1000));
        $tsvWords = [];
        foreach (explode("\n", trim($tsv)) as $line) {
            $cells = explode("\t", rtrim($line, "\r"), 12);
            if (count($cells) !== 12 || $cells[0] !== '5' || trim($cells[11]) === '') {
                continue;
            }
            $tsvWords[] = [
                'block' => (int) $cells[2],
                'par' => (int) $cells[3],
                'line' => (int) $cells[4],
                'x' => (int) $cells[6],
                'y' => (int) $cells[7],
                'w' => (int) $cells[8],
                'h' => (int) $cells[9],
                'confidence' => (float) $cells[10],
                'text' => trim($cells[11]),
            ];
        }
        if ($tsvWords === []) {
            return $text;
        }

        $receivedWord = null;
        foreach ($tsvWords as $word) {
            if (strtoupper(trim($word['text'], ' .:;|')) === 'RECEIVED' && $word['x'] < (int) round($pageW * 0.50)) {
                $receivedWord = $word;
                break;
            }
        }
        if ($receivedWord === null) {
            return $text;
        }

        $addressWord = null;
        foreach ($tsvWords as $word) {
            if (strtoupper(trim($word['text'], ' .:;|')) === 'ADDRESS'
                && $word['x'] < (int) round($pageW * 0.50)
                && $word['y'] > $receivedWord['y'] + $receivedWord['h']
                && $word['y'] < $receivedWord['y'] + 14 * $receivedWord['h']) {
                $addressWord = $word;
                break;
            }
        }

        $headerDate = null;
        $headerTin = null;
        $lowerAnchorY = null;
        foreach ($tsvWords as $word) {
            $upper = strtoupper(trim($word['text'], ' .:;|'));
            if ($word['y'] < $receivedWord['y']
                && $word['y'] > $receivedWord['y'] - 16 * $receivedWord['h']
                && $word['x'] > $receivedWord['x'] + (int) round($pageW * 0.32)
                && $word['w'] < (int) round($pageW * 0.16)) {
                if ($upper === 'DATE' && $headerDate === null) {
                    $headerDate = $word;
                } elseif ($upper === 'TIN' && $headerTin === null) {
                    $headerTin = $word;
                }
            }

            $belowRef = $addressWord ?? $receivedWord;
            if ($word['y'] > $belowRef['y'] + $belowRef['h']
                && $word['y'] < $belowRef['y'] + 14 * $belowRef['h']) {
                $isLowerTin = $upper === 'TIN' && $word['x'] < $receivedWord['x'] + (int) round($pageW * 0.15);
                $isLowerLto = $upper === 'LTO'
                    && $word['x'] > $receivedWord['x'] + (int) round($pageW * 0.10)
                    && $word['x'] < (int) round($pageW * 0.65);
                $isPayment = $upper === 'PAYMENT' && $word['x'] < (int) round($pageW * 0.65);
                if ($isLowerTin || $isLowerLto || $isPayment) {
                    $lowerAnchorY = $lowerAnchorY === null ? $word['y'] : min($lowerAnchorY, $word['y']);
                }
            }
        }

        $qrTopY = $headerDate !== null
            ? $headerDate['y'] + $headerDate['h']
            : ($headerTin !== null ? $headerTin['y'] + $headerTin['h'] : max(0, $receivedWord['y'] - 6 * $receivedWord['h']));

        $qrBottomY = $lowerAnchorY !== null
            ? $lowerAnchorY - 4
            : ($addressWord !== null ? $addressWord['y'] + 7 * $addressWord['h'] : $receivedWord['y'] + 14 * $receivedWord['h']);

        if ($qrBottomY <= $qrTopY) {
            return $text;
        }

        $qrLeftX = $headerDate !== null
            ? $headerDate['x'] + $headerDate['w'] + (int) round($pageW * 0.02)
            : ($headerTin !== null
                ? $headerTin['x'] + $headerTin['w'] + (int) round($pageW * 0.028)
                : $receivedWord['x'] + (int) round($pageW * 0.51));
        $qrLeftX = max($qrLeftX, $receivedWord['x'] + (int) round($pageW * 0.45));

        // Never place qrLeftX inside the printed parenthetical hints of RECEIVED FROM or ADDRESS.
        foreach ($tsvWords as $word) {
            $upper = strtoupper(trim($word['text'], ' .:;|'));
            if (in_array($upper, ['NAME)', 'PROVINCE)'], true)
                && $word['y'] >= $qrTopY
                && $word['y'] < $qrBottomY
                && $word['x'] < (int) round($pageW * 0.72)) {
                $qrLeftX = max($qrLeftX, $word['x'] + $word['w'] + (int) round($pageW * 0.02));
            }
        }

        $bandWords = array_values(array_filter(
            $tsvWords,
            static fn (array $w): bool => $w['y'] >= $qrTopY && $w['y'] < $qrBottomY
        ));
        if ($bandWords === []) {
            return $text;
        }

        $hasAnyQrWord = false;
        foreach ($bandWords as $w) {
            if ($w['x'] >= $qrLeftX) {
                $hasAnyQrWord = true;
                break;
            }
        }
        if (! $hasAnyQrWord) {
            return $text;
        }

        // Group words by Tesseract's TSV line id when present, or fall back to visual Y rows
        // (for synthetic test TSVs where every word shares block=1, par=1, line=1).
        $distinctKeys = [];
        foreach ($bandWords as $w) {
            $distinctKeys[$w['block'].':'.$w['par'].':'.$w['line']] = true;
        }
        $lineGroups = [];
        if (count($distinctKeys) > 1) {
            foreach ($bandWords as $w) {
                $lineGroups[$w['block'].':'.$w['par'].':'.$w['line']][] = $w;
            }
            $lineGroups = array_values($lineGroups);
        } else {
            usort($bandWords, static fn (array $a, array $b): int => $a['y'] <=> $b['y'] ?: $a['x'] <=> $b['x']);
            foreach ($bandWords as $w) {
                $wMidY = $w['y'] + $w['h'] / 2.0;
                $placed = false;
                foreach ($lineGroups as &$group) {
                    $ref = $group[0];
                    $refMidY = $ref['y'] + $ref['h'] / 2.0;
                    if (abs($wMidY - $refMidY) <= max($ref['h'], $w['h']) * 1.4) {
                        $group[] = $w;
                        $placed = true;
                        break;
                    }
                }
                unset($group);
                if (! $placed) {
                    $lineGroups[] = [$w];
                }
            }
        }

        // Restrict edits strictly to the OR header slice (from OFFICIAL RECEIPT / RECEIVED FROM
        // up to TIN (Tax...) / LTO Client / PAYMENT DETAILS) so lower sections are never touched.
        $lines = explode("\n", $text);
        $headerStart = 0;
        $headerEnd = count($lines);
        $foundStart = false;
        foreach ($lines as $idx => $line) {
            if (! $foundStart && preg_match('/\b(?:OFFICIAL\h+RECEIPT|RECEIVED\h+FROM)\b/iu', $line)) {
                $headerStart = $idx;
                $foundStart = true;

                continue;
            }
            if ($foundStart && preg_match('/^\h*(?:TIN\h*\(|LTO\h+CLIENT\b|PAYMENT\h+DETAILS\b)/iu', $line)) {
                $headerEnd = $idx;
                break;
            }
        }

        $headerLines = array_slice($lines, $headerStart, $headerEnd - $headerStart);
        foreach ($lineGroups as $group) {
            usort($group, static fn (array $a, array $b): int => $a['x'] <=> $b['x']);
            $leftWords = [];
            $qrWords = [];
            foreach ($group as $w) {
                if ($w['x'] >= $qrLeftX) {
                    $qrWords[] = $w;
                } else {
                    $leftWords[] = $w;
                }
            }
            if ($qrWords === []) {
                continue;
            }

            $qrPattern = implode('\h+', array_map(static fn (array $w): string => preg_quote($w['text'], '/'), $qrWords));
            if ($leftWords === []) {
                foreach ($headerLines as $hIdx => $hLine) {
                    if ($hLine !== null && preg_match('/^\h*'.$qrPattern.'\h*$/u', $hLine)) {
                        $headerLines[$hIdx] = null;
                        break;
                    }
                }

                continue;
            }

            $leftPattern = implode('\h+', array_map(static fn (array $w): string => preg_quote($w['text'], '/'), $leftWords));
            $matched = false;
            foreach ($headerLines as $hIdx => $hLine) {
                if ($hLine !== null && preg_match('/^(\h*'.$leftPattern.')\h+'.$qrPattern.'\h*$/u', $hLine, $m)) {
                    $headerLines[$hIdx] = rtrim($m[1]);
                    $matched = true;
                    break;
                }
            }
            if (! $matched) {
                $tailLeft = array_slice($leftWords, -2);
                $tailPattern = implode('\h+', array_map(static fn (array $w): string => preg_quote($w['text'], '/'), $tailLeft));
                foreach ($headerLines as $hIdx => $hLine) {
                    if ($hLine !== null && preg_match('/^(.*'.$tailPattern.')\h{2,}'.$qrPattern.'\h*$/u', $hLine, $m)) {
                        $headerLines[$hIdx] = rtrim($m[1]);
                        break;
                    }
                }
            }
        }

        $cleanedHeader = array_values(array_filter($headerLines, static fn (?string $line): bool => $line !== null));
        $resultLines = array_merge(
            array_slice($lines, 0, $headerStart),
            $cleanedHeader,
            array_slice($lines, $headerEnd)
        );

        return implode("\n", $resultLines);
    }

    /**
     * Bind empty Plate No, File No, and Color lines on Official Receipts to their
     * horizontally aligned TSV values when page segmentation splits labels and values
     * into separate vertical blocks (common on crooked or slightly curved scans).
     *
     * @param  list<array{x: int, y: int, w: int, h: int, confidence: float, text: string}>  $words
     */
    private function bindOfficialReceiptRowValues(array $words, string $text, array $size): string
    {
        $needsPlate = (bool) preg_match('/^\h*PLATE\h*(?:NO\.?|NUMBER)\h*[:;]?\h*$/imu', $text);
        $needsFile = (bool) preg_match('/^\h*(?:M\.?V\.?\h*)?FILE\h*(?:NO\.?|NUMBER)\h*[:;]?\h*$/imu', $text);
        $needsColor = (bool) preg_match('/^\h*COLOU?R\h*[:;]?\h*$/imu', $text);
        if (! $needsPlate && ! $needsFile && ! $needsColor) {
            return $text;
        }

        $pageW = max(1, (int) ($size[0] ?? 1000));
        $labelMaxX = (int) round($pageW * 0.50);

        $findLabelPair = static function (string $firstToken) use ($words, $labelMaxX): ?array {
            foreach ($words as $i => $word) {
                if (strtoupper(trim($word['text'], ' .:;|')) !== $firstToken || $word['x'] > $labelMaxX) {
                    continue;
                }
                $midY = $word['y'] + $word['h'] / 2.0;
                $bestNo = null;
                foreach ($words as $j => $other) {
                    if ($j === $i) {
                        continue;
                    }
                    $otherUpper = strtoupper(trim($other['text'], ' .:;|'));
                    if (! in_array($otherUpper, ['NO', 'NUMBER'], true)) {
                        continue;
                    }
                    $otherMidY = $other['y'] + $other['h'] / 2.0;
                    if ($other['x'] >= $word['x'] + $word['w'] - 4
                        && $other['x'] <= $word['x'] + $word['w'] + max($word['h'] * 3, 60)
                        && abs($otherMidY - $midY) <= max($word['h'] * 0.75, 14)) {
                        if ($bestNo === null || $other['x'] < $bestNo['x']) {
                            $bestNo = $other;
                        }
                    }
                }
                if ($bestNo !== null) {
                    return [
                        'x' => $word['x'],
                        'right' => $bestNo['x'] + $bestNo['w'],
                        'y' => min($word['y'], $bestNo['y']),
                        'h' => max($word['h'], $bestNo['h']),
                    ];
                }
            }

            return null;
        };

        $plateAnchor = $needsPlate ? $findLabelPair('PLATE') : null;
        $fileAnchor = $needsFile ? $findLabelPair('FILE') : null;
        $colorAnchor = null;
        if ($needsColor) {
            foreach ($words as $word) {
                if (in_array(strtoupper(trim($word['text'], ' .:;|')), ['COLOR', 'COLOUR'], true)
                    && $word['x'] <= $labelMaxX) {
                    $colorAnchor = [
                        'x' => $word['x'],
                        'right' => $word['x'] + $word['w'],
                        'y' => $word['y'],
                        'h' => $word['h'],
                    ];
                    break;
                }
            }
        }

        $anchors = array_values(array_filter([$plateAnchor, $fileAnchor, $colorAnchor]));
        if ($anchors === []) {
            return $text;
        }
        $minLabelRight = min(array_column($anchors, 'right'));
        $minAnchorY = min(array_column($anchors, 'y')) - 250;
        $maxAnchorY = max(array_column($anchors, 'y')) + 350;

        // Locate the BREAKDOWN OF PAYMENT right-hand column edge so fee text never leaks in.
        $rightBoundaryX = (int) round($pageW * 0.85);
        $rightCandidates = [];
        foreach ($words as $word) {
            $upper = strtoupper(trim($word['text'], ' .:;|'));
            if ($word['x'] > $minLabelRight + 120
                && $word['y'] >= $minAnchorY
                && $word['y'] <= $maxAnchorY
                && in_array($upper, ['BREAKDOWN', 'COST', 'MVUC', 'TRANSFER', 'LEGAL', 'PHP'], true)) {
                $rightCandidates[] = $word['x'];
            }
        }
        if ($rightCandidates !== []) {
            $rightBoundaryX = min($rightCandidates) - 10;
        }

        $collectRow = static function (array $anchor) use ($words, $rightBoundaryX): array {
            $midY = $anchor['y'] + $anchor['h'] / 2.0;
            $tolY = max($anchor['h'] * 0.75, 14);
            $matched = array_values(array_filter($words, static function ($word) use ($anchor, $rightBoundaryX, $midY, $tolY): bool {
                $wMidY = $word['y'] + $word['h'] / 2.0;

                return $word['x'] > $anchor['right'] + 2
                    && $word['x'] < $rightBoundaryX
                    && abs($wMidY - $midY) <= $tolY
                    && preg_match('/[\p{L}\p{N}]/u', $word['text']);
            }));
            usort($matched, static fn ($a, $b) => $a['x'] <=> $b['x']);

            return $matched;
        };

        if ($plateAnchor !== null) {
            $plateWords = $collectRow($plateAnchor);
            if ($plateWords !== []) {
                $plateVal = trim(implode(' ', array_column($plateWords, 'text')));
                if ($plateVal !== '' && preg_match('/[\p{L}\p{N}]/u', $plateVal)) {
                    $text = preg_replace('/^(\h*PLATE\h*(?:NO\.?|NUMBER)\h*[:;]?)(\h*)$/imu', '$1 '.$plateVal, $text, 1) ?? $text;
                }
            }
        }

        if ($fileAnchor !== null) {
            $fileWords = $collectRow($fileAnchor);
            if ($fileWords !== []) {
                $fileVal = trim(implode(' ', array_column($fileWords, 'text')));
                if ($fileVal !== '' && preg_match('/[0-9]{6,}/', $fileVal)) {
                    $text = preg_replace('/^(\h*(?:M\.?V\.?\h*)?FILE\h*(?:NO\.?|NUMBER)\h*[:;]?)(\h*)$/imu', '$1 '.$fileVal, $text, 1) ?? $text;
                }
            }
        }

        if ($colorAnchor !== null) {
            $colorWords = $collectRow($colorAnchor);
            if ($colorWords !== []) {
                $colorLines = [trim(implode(' ', array_column($colorWords, 'text')))];
                // Also pick up a 2nd wrapped color line strictly above "Year Model" (e.g. WITH BLACK ROOF).
                $yearY = null;
                foreach ($words as $word) {
                    if (strtoupper(trim($word['text'], ' .:;|')) === 'YEAR'
                        && $word['x'] <= $labelMaxX
                        && $word['y'] > $colorAnchor['y'] + $colorAnchor['h']
                        && $word['y'] < $colorAnchor['y'] + $colorAnchor['h'] * 6) {
                        $yearY = $word['y'];
                        break;
                    }
                }
                if ($yearY !== null) {
                    $line1Bottom = max(array_map(static fn ($w) => $w['y'] + $w['h'], $colorWords));
                    $line1Left = min(array_column($colorWords, 'x'));
                    $wrapWords = array_values(array_filter($words, static function ($word) use ($line1Bottom, $yearY, $line1Left, $rightBoundaryX, $colorAnchor): bool {
                        $upper = strtoupper(trim($word['text'], ' .:;|'));

                        return $word['x'] >= $line1Left - 30
                            && $word['x'] < $rightBoundaryX
                            && $word['y'] >= $line1Bottom - 2
                            && ($word['y'] + $word['h']) <= $yearY - 2
                            && ($word['y'] - $line1Bottom) <= max($colorAnchor['h'] * 1.5, 24)
                            && preg_match('/^[\p{L}][\p{L}\/\-]*$/u', trim($word['text'], ' ,.;'))
                            && ! in_array($upper, ['YEAR', 'MODEL', 'THIS', 'PAYMENT'], true);
                    }));
                    if ($wrapWords !== []) {
                        usort($wrapWords, static fn ($a, $b) => $a['x'] <=> $b['x']);
                        $colorLines[] = trim(implode(' ', array_column($wrapWords, 'text')));
                    }
                }
                $colorVal = trim(implode(' ', array_filter($colorLines)));
                if ($colorVal !== '' && preg_match('/\p{L}{3,}/u', $colorVal)) {
                    $text = preg_replace('/^(\h*COLOU?R\h*[:;]?)(\h*)$/imu', '$1 '.$colorVal, $text, 1) ?? $text;
                }
            }
        }

        return $text;
    }

    /**
     * Locate CR identifier table headings (PLATE, ENGINE, CHASSIS, VIN, FILE).
     *
     * @return array<string, array{x: int, y: int, w: int, h: int, confidence: float, text: string}>
     */
    private function findTableHeaders(array $words, bool $fuzzy): array
    {
        $headers = [];
        foreach ($words as $word) {
            $label = strtoupper(trim($word['text'], ' []|.,:‘’'));
            if (in_array($label, ['PLATE', 'ENGINE', 'CHASSIS', 'VIN', 'FILE'], true) && ! isset($headers[$label])) {
                $headers[$label] = $word;
            } elseif ($fuzzy && $label === 'CHASIS' && ! isset($headers['CHASSIS'])) {
                $headers['CHASSIS'] = $word;
            }
        }

        return $headers;
    }

    private function findIdentifierRowBottom(array $words, array $headers, bool $fuzzy): ?int
    {
        if (isset($headers['FILE'])) {
            return $headers['FILE']['y'];
        }
        if (! $fuzzy) {
            return null;
        }
        $anchor = $headers['ENGINE'] ?? $headers['CHASSIS'] ?? null;
        if (! $anchor) {
            return null;
        }
        $candidates = [];
        foreach ($words as $word) {
            $label = strtoupper(trim($word['text'], ' []|.,:‘’'));
            if (! in_array($label, ['FILE', 'FEE', 'VEHICLE', 'MAKE', 'BRAND'], true)) {
                continue;
            }
            if ($word['y'] > $anchor['y'] + 2 * $anchor['h'] && $word['y'] < $anchor['y'] + 14 * $anchor['h']) {
                $candidates[] = $word['y'];
            }
        }

        return $candidates !== [] ? min($candidates) : null;
    }

    private function identifierColumnRightEdge(array $headers, array $words, string $label, string $rightLabel, bool $fuzzy): ?int
    {
        $left = $headers[$label];
        if (isset($headers[$rightLabel])) {
            $right = $headers[$rightLabel];
            if ($right['x'] > $left['x'] && abs($right['y'] - $left['y']) <= 2 * $left['h']) {
                return $right['x'];
            }
        }
        if (! $fuzzy || $label !== 'CHASSIS' || ! isset($headers['ENGINE'])) {
            return null;
        }
        $engine = $headers['ENGINE'];
        if ($left['x'] <= $engine['x'] || abs($left['y'] - $engine['y']) > 2 * $engine['h']) {
            return null;
        }
        $colWidth = $left['x'] - $engine['x'];
        $expectedVinX = $left['x'] + $colWidth;

        // Check for a slightly misread VIN heading (e.g. "ve") aligned on the same row.
        foreach ($words as $word) {
            if ($word['x'] > $left['x'] + (int) round($colWidth * 0.75)
                && $word['x'] < $expectedVinX + (int) round($colWidth * 0.25)
                && abs($word['y'] - $left['y']) <= 2 * $left['h']) {
                return $word['x'];
            }
        }

        // Fall back to equal-width column geometry strictly inside CHASSIS (never extending into VIN).
        return $left['x'] + (int) round($colWidth * 0.97);
    }

    /**
     * Refine inline `ENGINE NO: <value>` or `CHASSIS NO: <value>` labels on ORs or non-table layouts concurrently.
     *
     * @param  callable(array, array): ?array  $prepareIdentifierJob
     * @param  callable(list<array{path: string, mode: int}>): list<string>  $hocrBatch
     */
    private function refineInlineIdentifiers(
        array $words,
        string $text,
        array $size,
        string $directory,
        int &$cropIndex,
        callable $prepareIdentifierJob,
        callable $hocrBatch,
    ): string {
        $jobs = [];
        $targets = [];
        $count = count($words);
        for ($i = 0; $i < $count; $i++) {
            $label = strtoupper(trim($words[$i]['text'], ' []|.,:‘’'));
            if (! in_array($label, ['ENGINE', 'CHASSIS', 'CHASIS'], true)) {
                continue;
            }
            $anchor = $words[$i];
            $lineWords = array_values(array_filter($words, fn ($w) => $w['x'] > $anchor['x'] + $anchor['w']
                && abs(($w['y'] + $w['h'] / 2) - ($anchor['y'] + $anchor['h'] / 2)) <= max($anchor['h'], $w['h'])));
            usort($lineWords, fn ($a, $b) => $a['x'] <=> $b['x']);

            $valueWord = null;
            foreach ($lineWords as $candidate) {
                $clean = strtoupper(trim($candidate['text'], ' .:#-'));
                if (in_array($clean, ['NO', 'NUMBER', ''], true)) {
                    continue;
                }
                if (in_array($clean, ['CHASSIS', 'CHASIS', 'VIN', 'PLATE', 'FILE'], true)) {
                    $valueWord = null;
                    break;
                }
                if (preg_match('/\A[A-Z0-9,._|:\-\']{8,24}\z/D', $candidate['text']) && preg_match('/[0-9]/', $candidate['text'])) {
                    $valueWord = $candidate;
                }
                break;
            }
            if (! $valueWord) {
                continue;
            }
            $bounds = [
                max(0, $valueWord['x'] - 12),
                max(0, $valueWord['y'] - 10),
                min($size[0] - 1, $valueWord['x'] + $valueWord['w'] + 12),
                min($size[1] - 1, $valueWord['y'] + $valueWord['h'] + 10),
            ];
            $job = $prepareIdentifierJob([$valueWord['x'], $valueWord['y'], $valueWord['w'], $valueWord['h']], $bounds);
            if ($job !== null) {
                $key = count($jobs);
                $jobs[$key] = $job;
                $targets[$key] = $valueWord['text'];
            }
        }

        if ($jobs === []) {
            return $text;
        }

        $values = $this->identifiers->readCells($jobs, $directory, $cropIndex, $hocrBatch);
        foreach ($values as $key => $value) {
            if (! preg_match('/\A(?=[A-Z0-9]*[A-Z])(?=[A-Z0-9]*[0-9])[A-Z0-9]{8,24}\z/D', $value)) {
                continue;
            }
            $pattern = preg_quote($targets[$key], '/');
            $text = preg_replace('/(?<![\p{L}\p{N}])'.$pattern.'(?![\p{L}\p{N}])/u', $value, $text, 1) ?? $text;
        }

        return $text;
    }

    private function words(string $tsv): array
    {
        $words = [];
        foreach (explode("\n", trim($tsv)) as $line) {
            $cells = explode("\t", rtrim($line, "\r"), 12);
            if (count($cells) !== 12 || $cells[0] !== '5' || trim($cells[11]) === '') {
                continue;
            }
            $words[] = ['x' => (int) $cells[6], 'y' => (int) $cells[7], 'w' => (int) $cells[8], 'h' => (int) $cells[9],
                'confidence' => (float) $cells[10], 'text' => trim($cells[11])];
        }

        return $words;
    }

    private function open(string $path, int $type): GdImage|false
    {
        return match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_PNG => @imagecreatefrompng($path),
            default => false,
        };
    }

    private function crop(GdImage $source, array $box, bool $invert): GdImage
    {
        [$x, $y, $width, $height] = array_map('intval', $box);
        $x = max(0, min(imagesx($source) - 1, $x));
        $y = max(0, min(imagesy($source) - 1, $y));
        $width = max(1, min(imagesx($source) - $x, $width));
        $height = max(1, min(imagesy($source) - $y, $height));
        $image = imagecreatetruecolor($width + 40, $height + 40);
        imagefill($image, 0, 0, $invert ? 0x000000 : 0xFFFFFF);
        imagecopy($image, $source, 20, 20, $x, $y, $width, $height);
        if ($invert) {
            imagefilter($image, IMG_FILTER_NEGATE);
        }

        return $image;
    }
}
