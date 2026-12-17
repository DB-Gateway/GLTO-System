<?php

namespace App\Services;

use DOMDocument;
use DOMXPath;
use GdImage;

/**
 * Read small alphanumeric registration identifiers (engine/chassis numbers)
 * using only document pixels—never entered vehicle values or adjacent columns.
 */
class RegistrationIdentifierOcr
{
    private const MAX_BOX_PIXELS = 4000000;

    /**
     * Read a single cropped identifier cell.
     *
     * @param  callable(string, int): string  $readHocr
     */
    public function readCell(GdImage $source, array $box, string $directory, int &$cropIndex, callable $readHocr): string
    {
        $batch = static fn (array $jobs): array => array_map(
            static fn (array $job): string => $readHocr($job['path'], $job['mode']),
            $jobs
        );
        $results = $this->readCells([['source' => $source, 'box' => $box]], $directory, $cropIndex, $batch);

        return $results[0] ?? '';
    }

    /**
     * Read multiple identifier cells concurrently using batched parallel hOCR passes.
     *
     * @param  array<int|string, array{source: GdImage, box: array}>  $cells
     * @param  callable(list<array{path: string, mode: int}>): list<string>  $readHocrBatch
     * @return array<int|string, string>
     */
    public function readCells(array $cells, string $directory, int &$cropIndex, callable $readHocrBatch): array
    {
        $states = [];
        $results = [];

        try {
            foreach ($cells as $key => $cell) {
                $results[$key] = '';
                $crop = $this->extractTrimmedCell($cell['source'], $cell['box']);
                if (! $crop) {
                    continue;
                }
                $inkHeight = $this->measureInkHeight($crop);
                if ($inkHeight === null) {
                    imagedestroy($crop);

                    continue;
                }
                $initialSpecs = $inkHeight <= 11
                    ? [
                        ['scale' => 1.5, 'usm' => 1.5, 'gamma' => 1.00],
                        ['scale' => 2.0, 'usm' => 0.6, 'gamma' => 1.00],
                        ['scale' => 2.5, 'usm' => 0.0, 'gamma' => 0.90],
                    ]
                    : [
                        ['scale' => max(1.0, 36.0 / $inkHeight), 'usm' => 0.0, 'gamma' => 1.00],
                    ];
                $states[$key] = [
                    'crop' => $crop,
                    'inkHeight' => $inkHeight,
                    'specs' => $initialSpecs,
                    'candidates' => [],
                ];
            }

            if ($states === []) {
                return $results;
            }

            // Round 1: run initial renders across all cells in parallel, then verify confusables in parallel.
            $this->evaluateBatchRound($states, $directory, $cropIndex, $readHocrBatch);

            // Round 2 (fallback only): for normal-sized cells that were not high-confidence on Render 1,
            // run Render 2 (and blurry pre-downscaled recovery if confidence stayed low) in parallel.
            $followUp = [];
            foreach ($states as $key => $state) {
                if ($state['inkHeight'] <= 11) {
                    continue;
                }
                $first = $state['candidates'][0] ?? null;
                if ($first !== null && $state['inkHeight'] >= 14 && $first['wconf'] >= 88.0 && $first['cconf'] >= 97.0 && ! $first['changed']) {
                    continue;
                }
                $specs = [
                    ['scale' => max(1.0, 28.0 / $state['inkHeight']), 'usm' => 0.0, 'gamma' => 1.00],
                ];
                $bestWconf = $state['candidates'] !== [] ? max(array_column($state['candidates'], 'wconf')) : 0.0;
                if ($bestWconf < 72.0) {
                    $specs[] = ['scale' => 1.5, 'usm' => 1.5, 'gamma' => 1.00, 'preDown' => 8.0 / $state['inkHeight']];
                    $specs[] = ['scale' => 2.0, 'usm' => 0.6, 'gamma' => 1.00, 'preDown' => 8.0 / $state['inkHeight']];
                }
                $followUp[$key] = [...$state, 'specs' => $specs];
            }

            if ($followUp !== []) {
                $this->evaluateBatchRound($followUp, $directory, $cropIndex, $readHocrBatch);
                foreach ($followUp as $key => $updated) {
                    $states[$key]['candidates'] = $updated['candidates'];
                }
            }

            foreach ($states as $key => $state) {
                if ($state['candidates'] === []) {
                    continue;
                }
                $scores = [];
                foreach ($state['candidates'] as $candidate) {
                    $val = $candidate['value'];
                    $scores[$val] = ($scores[$val] ?? 0.0)
                        + 100.0
                        + ($candidate['wconf'] * 0.4)
                        + ($candidate['cconf'] * 0.4)
                        + ($candidate['probeQuality'] * 30.0);
                }
                arsort($scores);
                $results[$key] = (string) array_key_first($scores);
            }

            return $results;
        } finally {
            foreach ($states as $state) {
                imagedestroy($state['crop']);
            }
        }
    }

    /**
     * Execute one round of multi-cell renders in parallel, followed by one parallel round of probe sheets.
     *
     * @param  array<int|string, array<string, mixed>>  $states
     * @param  callable(list<array{path: string, mode: int}>): list<string>  $readHocrBatch
     */
    private function evaluateBatchRound(array &$states, string $directory, int &$cropIndex, callable $readHocrBatch): void
    {
        $renderTasks = [];
        $ocrJobs = [];

        try {
            foreach ($states as $key => $state) {
                foreach ($state['specs'] as $spec) {
                    $render = $this->buildRender(
                        $state['crop'],
                        $spec['scale'],
                        $spec['usm'],
                        $spec['gamma'],
                        $spec['preDown'] ?? null
                    );
                    if (! $render) {
                        continue;
                    }
                    $renderPath = $directory.'/id-'.($cropIndex++).'.png';
                    // Level 0 uncompressed PNG is much faster for tiny ephemeral scratch crops.
                    if (! imagepng($render, $renderPath, 0)) {
                        imagedestroy($render);

                        continue;
                    }
                    $renderTasks[] = ['key' => $key, 'render' => $render];
                    $ocrJobs[] = ['path' => $renderPath, 'mode' => 7];
                }
            }

            if ($ocrJobs === []) {
                return;
            }

            $hocrOutputs = $readHocrBatch($ocrJobs);

            // Prepare all confusable-character context probe sheets in one parallel wave.
            $pendingVerify = [];
            $probeJobs = [];

            foreach ($renderTasks as $idx => $task) {
                $lines = $this->parseHocr((string) ($hocrOutputs[$idx] ?? ''));
                $line = $lines[0] ?? null;
                if (! $line) {
                    continue;
                }
                // Collapse Tesseract 5 CTC overlapping double-emissions (e.g. O+0 on the same glyph -> O00).
                $dedupedChars = $this->deduplicateOverlappingChars($line['chars']);
                $dedupedWord = implode('', array_column($dedupedChars, 'char'));
                if (! preg_match('/\A[A-Z0-9]{8,24}\z/D', $dedupedWord)) {
                    continue;
                }
                $line['chars'] = $dedupedChars;
                $line['word'] = $dedupedWord;
                $prepared = $this->prepareConfusableCheck($task['render'], $line['chars'], $directory, $cropIndex);
                $entry = [
                    'key' => $task['key'],
                    'line' => $line,
                    'prepared' => $prepared,
                    'probeJobIdx' => null,
                ];
                if ($prepared['sheetPath'] !== null) {
                    $entry['probeJobIdx'] = count($probeJobs);
                    $probeJobs[] = ['path' => $prepared['sheetPath'], 'mode' => 6];
                }
                $pendingVerify[] = $entry;
            }

            $probeOutputs = $probeJobs !== [] ? $readHocrBatch($probeJobs) : [];

            foreach ($pendingVerify as $entry) {
                $probeHocr = $entry['probeJobIdx'] !== null
                    ? (string) ($probeOutputs[$entry['probeJobIdx']] ?? '')
                    : '';
                [$verified, $changed, $probeQuality] = $this->finalizeConfusableCheck(
                    $entry['line']['chars'],
                    $entry['prepared'],
                    $probeHocr
                );
                if (! preg_match('/\A(?=[A-Z0-9]*[A-Z])(?=[A-Z0-9]*[0-9])[A-Z0-9]{8,24}\z/D', $verified)) {
                    continue;
                }
                $meanCharConf = array_sum(array_column($entry['line']['chars'], 'conf')) / max(1, count($entry['line']['chars']));
                $states[$entry['key']]['candidates'][] = [
                    'value' => $verified,
                    'wconf' => $entry['line']['wconf'],
                    'cconf' => $meanCharConf,
                    'probeQuality' => $probeQuality,
                    'changed' => $changed,
                ];
            }
        } finally {
            foreach ($renderTasks as $task) {
                imagedestroy($task['render']);
            }
        }
    }

    /** Crop the region strictly inside source bounds and strip any touching table grid lines. */
    private function extractTrimmedCell(GdImage $source, array $box): GdImage|false
    {
        [$x, $y, $width, $height] = array_map('intval', $box);
        $srcW = imagesx($source);
        $srcH = imagesy($source);
        $x = max(0, min($srcW - 1, $x));
        $y = max(0, min($srcH - 1, $y));
        $width = max(1, min($srcW - $x, $width));
        $height = max(1, min($srcH - $y, $height));

        if ($width * $height > self::MAX_BOX_PIXELS) {
            return false;
        }

        $crop = imagecreatetruecolor($width, $height);
        if (! $crop) {
            return false;
        }
        imagecopy($crop, $source, 0, 0, $x, $y, $width, $height);
        imagefilter($crop, IMG_FILTER_GRAYSCALE);

        // Trim dark full-span horizontal/vertical table border lines touching the outer margin.
        $top = 0;
        $bottom = $height - 1;
        $left = 0;
        $right = $width - 1;
        $maxTrimY = (int) floor($height * 0.2);
        $maxTrimX = (int) floor($width * 0.08);

        while ($top < $maxTrimY && $this->rowDarkFraction($crop, $top, $left, $right) > 0.78) {
            $top++;
        }
        while ($bottom > $height - 1 - $maxTrimY && $bottom > $top + 4 && $this->rowDarkFraction($crop, $bottom, $left, $right) > 0.78) {
            $bottom--;
        }
        while ($left < $maxTrimX && $this->colDarkFraction($crop, $left, $top, $bottom) > 0.78) {
            $left++;
        }
        while ($right > $width - 1 - $maxTrimX && $right > $left + 4 && $this->colDarkFraction($crop, $right, $top, $bottom) > 0.78) {
            $right--;
        }

        if ($top === 0 && $bottom === $height - 1 && $left === 0 && $right === $width - 1) {
            return $crop;
        }

        $tw = $right - $left + 1;
        $th = $bottom - $top + 1;
        $trimmed = imagecreatetruecolor($tw, $th);
        if (! $trimmed) {
            return $crop;
        }
        imagecopy($trimmed, $crop, 0, 0, $left, $top, $tw, $th);
        imagedestroy($crop);

        return $trimmed;
    }

    private function rowDarkFraction(GdImage $im, int $y, int $x0, int $x1): float
    {
        $dark = 0;
        $count = max(1, $x1 - $x0 + 1);
        for ($x = $x0; $x <= $x1; $x++) {
            if ((imagecolorat($im, $x, $y) & 0xFF) < 150) {
                $dark++;
            }
        }

        return $dark / $count;
    }

    private function colDarkFraction(GdImage $im, int $x, int $y0, int $y1): float
    {
        $dark = 0;
        $count = max(1, $y1 - $y0 + 1);
        for ($y = $y0; $y <= $y1; $y++) {
            if ((imagecolorat($im, $x, $y) & 0xFF) < 150) {
                $dark++;
            }
        }

        return $dark / $count;
    }

    /** Measure actual ink cap-height in pixels; return null if the crop is effectively blank. */
    private function measureInkHeight(GdImage $crop): ?int
    {
        $w = imagesx($crop);
        $h = imagesy($crop);
        $rowMin = [];
        $gMin = 255;
        $gMax = 0;

        for ($y = 0; $y < $h; $y++) {
            $rMin = 255;
            for ($x = 0; $x < $w; $x++) {
                $g = imagecolorat($crop, $x, $y) & 0xFF;
                if ($g < $rMin) {
                    $rMin = $g;
                }
                if ($g < $gMin) {
                    $gMin = $g;
                }
                if ($g > $gMax) {
                    $gMax = $g;
                }
            }
            $rowMin[$y] = $rMin;
        }

        if ($gMax - $gMin < 20) {
            return null;
        }

        $threshold = $gMin + ($gMax - $gMin) * 0.55;
        $y0 = 0;
        while ($y0 < $h && $rowMin[$y0] > $threshold) {
            $y0++;
        }
        $y1 = $h - 1;
        while ($y1 > $y0 && $rowMin[$y1] > $threshold) {
            $y1--;
        }

        return max(4, $y1 - $y0 + 1);
    }

    /**
     * Build a clean OCR-ready render using optional pre-scale unsharp masking,
     * artifact-free IMG_HERMITE upscaling, and white-point-only normalization.
     */
    private function buildRender(GdImage $crop, float $scale, float $preUsm, float $gamma, ?float $preDown = null, int $pad = 32): GdImage|false
    {
        $working = $crop;
        if ($preDown !== null && $preDown > 0.05 && $preDown < 0.95) {
            $pw = max(10, (int) round(imagesx($crop) * $preDown));
            $ph = max(6, (int) round(imagesy($crop) * $preDown));
            $down = imagecreatetruecolor($pw, $ph);
            if (! $down) {
                return false;
            }
            imagecopyresampled($down, $crop, 0, 0, 0, 0, $pw, $ph, imagesx($crop), imagesy($crop));
            $working = $down;
        }

        try {
            $base = $preUsm > 0.0 ? $this->unsharpMask($working, $preUsm) : $working;
            if (! $base) {
                return false;
            }

            try {
                $sw = imagesx($base);
                $sh = imagesy($base);
                $dw = max(1, (int) round($sw * $scale));
                $dh = max(1, (int) round($sh * $scale));
                if ($dw * $dh > self::MAX_BOX_PIXELS) {
                    return false;
                }

                if (abs($scale - 1.0) > 0.05) {
                    $im = imagescale($base, $dw, $dh, IMG_HERMITE);
                } else {
                    $im = imagecreatetruecolor($sw, $sh);
                    if ($im) {
                        imagecopy($im, $base, 0, 0, 0, 0, $sw, $sh);
                    }
                }
                if (! $im) {
                    return false;
                }
                // Match loop bounds to the actual GdImage size (especially when near-1x scaling skips imagescale()).
                $dw = imagesx($im);
                $dh = imagesy($im);
            } finally {
                if ($base !== $working) {
                    imagedestroy($base);
                }
            }
        } finally {
            if ($working !== $crop) {
                imagedestroy($working);
            }
        }

        try {
            imagefilter($im, IMG_FILTER_GRAYSCALE);
            $vals = [];
            for ($y = 0; $y < $dh; $y++) {
                for ($x = 0; $x < $dw; $x++) {
                    $vals[] = imagecolorat($im, $x, $y) & 0xFF;
                }
            }
            sort($vals);
            $hi = max(160, $vals[(int) floor(count($vals) * 0.85)] ?? 255);

            $canvas = imagecreatetruecolor($dw + $pad * 2, $dh + $pad * 2);
            if (! $canvas) {
                return false;
            }
            imagefill($canvas, 0, 0, 0xFFFFFF);

            for ($y = 0; $y < $dh; $y++) {
                for ($x = 0; $x < $dw; $x++) {
                    $v = imagecolorat($im, $x, $y) & 0xFF;
                    if ($v >= $hi) {
                        $iv = 255;
                    } else {
                        $t = max(0.0, min(1.0, $v / $hi));
                        if ($gamma !== 1.0) {
                            $t = pow($t, $gamma);
                        }
                        $iv = (int) round($t * 255);
                    }
                    imagesetpixel($canvas, $x + $pad, $y + $pad, ($iv << 16) | ($iv << 8) | $iv);
                }
            }

            return $canvas;
        } finally {
            imagedestroy($im);
        }
    }

    private function unsharpMask(GdImage $im, float $amount): GdImage|false
    {
        $w = imagesx($im);
        $h = imagesy($im);
        $g = [];
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $g[$y][$x] = (float) (imagecolorat($im, $x, $y) & 0xFF);
            }
        }

        $out = imagecreatetruecolor($w, $h);
        if (! $out) {
            return false;
        }
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                if ($y > 0 && $y < $h - 1 && $x > 0 && $x < $w - 1) {
                    $blur = (
                        $g[$y - 1][$x - 1] + 2 * $g[$y - 1][$x] + $g[$y - 1][$x + 1] +
                        2 * $g[$y][$x - 1] + 4 * $g[$y][$x] + 2 * $g[$y][$x + 1] +
                        $g[$y + 1][$x - 1] + 2 * $g[$y + 1][$x] + $g[$y + 1][$x + 1]
                    ) / 16.0;
                    $v = $g[$y][$x] + $amount * ($g[$y][$x] - $blur);
                } else {
                    $v = $g[$y][$x];
                }
                $iv = max(0, min(255, (int) round($v)));
                imagesetpixel($out, $x, $y, ($iv << 16) | ($iv << 8) | $iv);
            }
        }

        return $out;
    }

    /**
     * Parse Tesseract hOCR with `hocr_char_boxes=1` and `lstm_choice_mode=2`.
     *
     * @return list<array{chars: list<array{char: string, x1: int, y1: int, x2: int, y2: int, conf: float, alts: array<string, float>}>, word: string, wconf: float}>
     */
    private function parseHocr(string $hocr): array
    {
        if (trim($hocr) === '') {
            return [];
        }

        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $dom->loadHTML($hocr, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $xpath = new DOMXPath($dom);
        $lines = [];
        foreach ($xpath->query("//span[@class='ocr_line']") ?: [] as $lineNode) {
            $chars = [];
            $wordConfSum = 0.0;
            $wordCount = 0;
            foreach ($xpath->query(".//span[@class='ocrx_word']", $lineNode) ?: [] as $wordNode) {
                if (preg_match('/x_wconf\s+([0-9.]+)/', $wordNode->getAttribute('title'), $wm)) {
                    $wordConfSum += (float) $wm[1];
                    $wordCount++;
                }
                foreach ($xpath->query("./span[@class='ocrx_cinfo']", $wordNode) ?: [] as $node) {
                    $id = $node->getAttribute('id');
                    $title = $node->getAttribute('title');
                    if (str_starts_with($id, 'lstm_choices_') && $chars !== []) {
                        $alts = [];
                        foreach ($xpath->query('./span', $node) ?: [] as $choiceNode) {
                            $sym = trim($choiceNode->textContent);
                            if (! preg_match('/\A[A-Z0-9]\z/D', $sym)) {
                                continue;
                            }
                            preg_match('/x_confs\s+([0-9.]+)/', $choiceNode->getAttribute('title'), $cm);
                            $alts[$sym] = max($alts[$sym] ?? 0.0, (float) ($cm[1] ?? 0.0));
                        }
                        if ($alts !== []) {
                            $chars[count($chars) - 1]['alts'] = $alts;
                        }
                    } elseif (preg_match('/x_bboxes\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+);\s*x_conf\s+([0-9.]+)/', $title, $m)) {
                        $sym = trim($node->textContent);
                        if (! preg_match('/\A[A-Z0-9]\z/D', $sym)) {
                            continue;
                        }
                        $chars[] = [
                            'char' => $sym,
                            'x1' => (int) $m[1],
                            'y1' => (int) $m[2],
                            'x2' => (int) $m[3],
                            'y2' => (int) $m[4],
                            'conf' => (float) $m[5],
                            'alts' => [$sym => (float) $m[5]],
                        ];
                    }
                }
            }
            if ($chars !== []) {
                $lines[] = [
                    'chars' => $chars,
                    'word' => implode('', array_column($chars, 'char')),
                    'wconf' => $wordCount > 0 ? $wordConfSum / $wordCount : 0.0,
                ];
            }
        }

        return $lines;
    }

    /**
     * Collapse Tesseract 5 CTC phantom double-emissions where two adjacent hOCR characters
     * overlap heavily on the exact same physical glyph (e.g. emitting both `O` and `0` for one `0`,
     * turning `00` into `O00`, or `Z`+`2` for one `Z`).
     *
     * @param  list<array{char: string, x1: int, y1: int, x2: int, y2: int, conf: float, alts: array<string, float>}>  $chars
     * @return list<array{char: string, x1: int, y1: int, x2: int, y2: int, conf: float, alts: array<string, float>}>
     */
    private function deduplicateOverlappingChars(array $chars): array
    {
        if (count($chars) < 2) {
            return $chars;
        }

        $widths = [];
        foreach ($chars as $c) {
            $w = $c['x2'] - $c['x1'];
            if ($w > 2) {
                $widths[] = $w;
            }
        }
        sort($widths);
        $medW = $widths !== [] ? (float) $widths[(int) floor(count($widths) / 2)] : 20.0;

        $out = [];
        foreach ($chars as $curr) {
            if ($out === []) {
                $out[] = $curr;

                continue;
            }
            $lastIdx = count($out) - 1;
            $prev = $out[$lastIdx];
            $prevW = max(1, $prev['x2'] - $prev['x1']);
            $currW = max(1, $curr['x2'] - $curr['x1']);
            $overlap = min($prev['x2'], $curr['x2']) - max($prev['x1'], $curr['x1']);
            $minW = min($prevW, $currW);
            $unionW = max($prev['x2'], $curr['x2']) - min($prev['x1'], $curr['x1']);

            if ($overlap >= $minW * 0.30 && $unionW <= $medW * 1.45) {
                // Merge alternatives from both emissions and keep the better-framed glyph box.
                $mergedAlts = $prev['alts'];
                foreach ($curr['alts'] as $sym => $score) {
                    $mergedAlts[$sym] = max($mergedAlts[$sym] ?? 0.0, $score);
                }
                if ($currW >= $prevW * 1.20) {
                    $keep = $curr;
                } elseif ($prevW >= $currW * 1.20) {
                    $keep = $prev;
                } else {
                    $keep = $curr['conf'] >= $prev['conf'] ? $curr : $prev;
                    $keep['x1'] = min($prev['x1'], $curr['x1']);
                    $keep['x2'] = max($prev['x2'], $curr['x2']);
                }
                $keep['y1'] = min($prev['y1'], $curr['y1']);
                $keep['y2'] = max($prev['y2'], $curr['y2']);
                // Force confusable verification on any merged CTC duplicate.
                $keep['conf'] = min($prev['conf'], $curr['conf'], 90.0);
                $keep['alts'] = $mergedAlts;
                $out[$lastIdx] = $keep;

                continue;
            }

            $out[] = $curr;
        }

        return $out;
    }

    /**
     * Precompute glyph metrics and build the batched probe sheet image for a candidate render.
     *
     * @return array{checkIndices: list<int>, metrics: array<int, array<string, float>>, lineDigitAr: float, probeRows: list<array<string, mixed>>, sheetPath: ?string, defaultQuality: float}
     */
    private function prepareConfusableCheck(GdImage $im, array $hocrChars, string $directory, int &$cropIndex): array
    {
        $boxData = $this->valleyCharBoxes($im, $hocrChars);
        if ($boxData === null) {
            return ['checkIndices' => [], 'metrics' => [], 'lineDigitAr' => 0.68, 'probeRows' => [], 'sheetPath' => null, 'defaultQuality' => 0.5];
        }
        [$boxes, $minY, $maxY, $minG] = $boxData;
        $inkH = $maxY - $minY + 1;
        $inkGray = max(20, min(90, (int) round($minG + 10)));

        $checkIndices = [];
        $count = count($hocrChars);
        for ($i = 0; $i < $count; $i++) {
            $c = $hocrChars[$i];
            $ch = $c['char'];
            if (in_array($ch, ['B', '8', '6', 'S', '5', '3'], true)) {
                $checkIndices[] = $i;
            } elseif ($ch === 'O' || $ch === '0') {
                // Always verify O/0 when paired with digits or another O/0, or when confidence is not near-100%.
                $prevCh = $i > 0 ? $hocrChars[$i - 1]['char'] : '';
                $nextCh = $i + 1 < $count ? $hocrChars[$i + 1]['char'] : '';
                $nearDigitOrZero = ctype_digit($prevCh) || ctype_digit($nextCh) || $prevCh === 'O' || $nextCh === 'O';
                if ($nearDigitOrZero || $c['conf'] < 97.0) {
                    $checkIndices[] = $i;
                }
            } elseif (in_array($ch, ['1', 'I'], true) && $c['conf'] < 97.0) {
                $checkIndices[] = $i;
            }
        }
        if ($checkIndices === []) {
            return ['checkIndices' => [], 'metrics' => [], 'lineDigitAr' => 0.68, 'probeRows' => [], 'sheetPath' => null, 'defaultQuality' => 1.0];
        }

        // Compute line-level median digit aspect ratio (excluding narrow '1') for font-invariant 0 vs O checks.
        $digitArs = [];
        $metrics = [];
        for ($i = 0; $i < $count; $i++) {
            $ch = $hocrChars[$i]['char'];
            $isRefDigit = in_array($ch, ['2', '3', '4', '5', '6', '7', '8', '9', '0'], true);
            $isChecked = in_array($i, $checkIndices, true);
            if (! $isRefDigit && ! $isChecked) {
                continue;
            }
            [$x1, $y1, $x2, $y2] = $boxes[$i];
            [$mat, $ar] = $this->glyphMatrix($im, $x1, $y1, $x2, $y2);
            if ($isRefDigit && $ar >= 0.40 && $ar <= 1.05) {
                $digitArs[] = $ar;
            }
            if ($isChecked) {
                $metrics[$i] = $this->glyphMetrics($mat, $ar);
            }
        }
        sort($digitArs);
        $lineDigitAr = $digitArs !== [] ? $digitArs[(int) floor(count($digitArs) / 2)] : 0.68;

        [$sheetPath, $probeRows] = $this->buildContextProbeSheet($im, $boxes, $checkIndices, $inkH, $inkGray, $directory, $cropIndex);

        return [
            'checkIndices' => $checkIndices,
            'metrics' => $metrics,
            'lineDigitAr' => $lineDigitAr,
            'probeRows' => $probeRows,
            'sheetPath' => $sheetPath,
            'defaultQuality' => 0.5,
        ];
    }

    /**
     * Disambiguate BiLSTM-biased confusable characters (B/8/6, S/5/3, 0/O, 1/I)
     * by requiring agreement between universal glyph topology and context-debiased OCR.
     *
     * @return array{0: string, 1: bool, 2: float}
     */
    private function finalizeConfusableCheck(array $hocrChars, array $prepared, string $probeHocr): array
    {
        $word = implode('', array_column($hocrChars, 'char'));
        $checkIndices = $prepared['checkIndices'];
        if ($checkIndices === []) {
            return [$word, false, $prepared['defaultQuality']];
        }

        $probes = [];
        $probeRows = $prepared['probeRows'];
        if ($probeHocr !== '' && $probeRows !== []) {
            $lines = $this->parseHocr($probeHocr);
            if (count($lines) === count($probeRows)) {
                foreach ($probeRows as $rIdx => $row) {
                    if (count($lines[$rIdx]['chars']) === 5) {
                        $probes[$row['idx']][$row['ctx']] = $lines[$rIdx]['chars'][2];
                    }
                }
            }
        }

        $metrics = $prepared['metrics'];
        $lineDigitAr = (float) ($prepared['lineDigitAr'] ?? 0.68);
        $out = str_split($word);
        $changed = false;
        $len = strlen($word);

        foreach ($checkIndices as $i) {
            $ch = $out[$i];
            $m = $metrics[$i];
            $origAlts = $hocrChars[$i]['alts'];
            $lChar = $probes[$i][0]['char'] ?? null;
            $dChar = $probes[$i][1]['char'] ?? null;
            $lAlts = $probes[$i][0]['alts'] ?? [];
            $dAlts = $probes[$i][1]['alts'] ?? [];
            $prevIsDigit = $i > 0 && ctype_digit($word[$i - 1]);
            $nextIsDigit = $i + 1 < $len && ctype_digit($word[$i + 1]);
            $prevIsAlpha = $i > 0 && ctype_alpha($word[$i - 1]);
            $nextIsAlpha = $i + 1 < $len && ctype_alpha($word[$i + 1]);
            $cornerDiff = $m['lCorn'] - $m['rCorn'];

            if ($ch === '8' || $ch === '6') {
                $bSupport = max($origAlts['B'] ?? 0.0, $lAlts['B'] ?? 0.0);
                // When flanked by digits (e.g. 9B0), BiLSTM already biases strongly toward '8',
                // so a genuine flat-left 'B' needs moderate geometric dominance + B support.
                // When flanked only by letters (e.g. T8R), BiLSTM already biases toward 'B',
                // so require unmistakable 'B' geometry + letter-probe B win before overriding '8'.
                $digitBiased = $prevIsDigit || $nextIsDigit;
                $isRealB = $digitBiased
                    ? ($m['bDom'] >= 0.19 && $cornerDiff >= 0.10 && $m['sym'] <= 0.85 && $bSupport >= 55.0
                        && ! (($lAlts['8'] ?? 0.0) >= 88.0 && ($lAlts['B'] ?? 0.0) <= 20.0))
                    : ($m['bDom'] >= 0.65 && $cornerDiff >= 0.32 && $m['sym'] <= 0.72 && $lChar === 'B'
                        && ($lAlts['B'] ?? 0.0) >= ($lAlts['8'] ?? 0.0) + 15.0);
                if ($isRealB) {
                    $out[$i] = 'B';
                    $changed = true;

                    continue;
                }
                // Closed upper-right loop + high L-R symmetry + digit-probe 8 dominance indicates 8, not 6.
                if ($ch === '6' && $m['sym'] >= 0.84 && $m['ur'] >= 0.50 && ($m['ul'] - $m['ur']) <= 0.12 && $cornerDiff <= 0.08
                    && $dChar === '8' && ($dAlts['8'] ?? 0.0) >= ($dAlts['6'] ?? 0.0) + 15.0) {
                    $out[$i] = '8';
                    $changed = true;

                    continue;
                }
            } elseif ($ch === 'B') {
                // Symmetric double-loop 8 misread as B (typically flanked by letters like T8R/T8G/T8N).
                // When flanked on both sides by digits (e.g. 9B0), BiLSTM already favored 8, so require extreme symmetry.
                $alphaBiased = $prevIsAlpha || $nextIsAlpha;
                $letterProbeConfirmsB = $lChar === 'B' && ($lAlts['B'] ?? 0.0) > ($lAlts['8'] ?? 0.0) + 15.0;
                $strongEightGeo = $m['sym'] >= 0.84 && $m['bDom'] <= 0.16 && $cornerDiff <= 0.08;
                $moderateEightGeo = $m['sym'] >= 0.72 && $m['bDom'] <= 0.32 && $cornerDiff <= 0.16;
                $isReal8 = $alphaBiased
                    ? (! $letterProbeConfirmsB && (
                        ($strongEightGeo && max($dAlts['8'] ?? 0.0, $lAlts['8'] ?? 0.0, $origAlts['8'] ?? 0.0) >= 65.0)
                        || ($moderateEightGeo && $dChar === '8' && ($dAlts['8'] ?? 0.0) >= 75.0
                            && (($lAlts['8'] ?? 0.0) >= 40.0 || ($lAlts['8'] ?? 0.0) >= ($lAlts['B'] ?? 0.0) - 10.0))
                    ))
                    : ($m['sym'] >= 0.91 && $m['bDom'] <= 0.06 && $cornerDiff <= 0.04
                        && ($lAlts['8'] ?? 0.0) > ($lAlts['B'] ?? 0.0) + 20.0);
                if ($isReal8) {
                    $out[$i] = '8';
                    $changed = true;

                    continue;
                }
            }

            if ($ch === '3') {
                // Solid upper-left ink exceeding upper-right cannot be an open-left '3'.
                if ($m['ul'] >= 0.48 && ($m['ul'] - $m['ur']) >= 0.08) {
                    $sSupport = max($origAlts['S'] ?? 0.0, $lAlts['S'] ?? 0.0);
                    $fSupport = max($origAlts['5'] ?? 0.0, $dAlts['5'] ?? 0.0);
                    $out[$i] = ($sSupport >= $fSupport && $m['barMinusGap'] <= 0.05) ? 'S' : '5';
                    $changed = true;

                    continue;
                }
            } elseif ($ch === 'S' || $ch === '5') {
                // Closed-loop symmetric 8 misread as S between letters (e.g. T8R -> TSR, T8N -> TSN).
                if ($ch === 'S' && $m['sym'] >= 0.62 && $m['ur'] >= 0.48 && $m['ll'] >= 0.52
                    && ($m['ul'] - $m['ur']) <= 0.24 && $dChar === '8' && ($dAlts['8'] ?? 0.0) >= 80.0
                    && (($lAlts['8'] ?? 0.0) >= 25.0 || $lChar === '8')) {
                    $out[$i] = '8';
                    $changed = true;

                    continue;
                }
                if ($m['ul'] <= 0.35 && ($m['ur'] - $m['ul']) >= 0.10
                    && max($origAlts['3'] ?? 0.0, $lAlts['3'] ?? 0.0, $dAlts['3'] ?? 0.0) >= 35.0) {
                    $out[$i] = '3';
                    $changed = true;

                    continue;
                }
                // Unanimous agreement across BOTH letter-flanked and digit-flanked contexts overrides local bias.
                if ($ch === '5' && $lChar === 'S' && $dChar === 'S'
                    && ($lAlts['S'] ?? 0.0) >= 65.0 && ($dAlts['S'] ?? 0.0) >= 65.0) {
                    $out[$i] = 'S';
                    $changed = true;

                    continue;
                }
                if ($ch === 'S' && $lChar === '5' && $dChar === '5'
                    && ($lAlts['5'] ?? 0.0) >= 65.0 && ($dAlts['5'] ?? 0.0) >= 65.0) {
                    $out[$i] = '5';
                    $changed = true;

                    continue;
                }
                if ($ch === '5' && ($prevIsDigit || $nextIsDigit) && ($lAlts['S'] ?? 0.0) >= 82.0
                    && ($lAlts['5'] ?? 0.0) <= 20.0 && $m['barMinusGap'] <= -0.05 && $m['rot180'] >= 0.44) {
                    $out[$i] = 'S';
                    $changed = true;

                    continue;
                }
                if ($ch === 'S' && ($prevIsAlpha || $nextIsAlpha) && ($dAlts['5'] ?? 0.0) >= 82.0
                    && ($lAlts['5'] ?? 0.0) >= 55.0 && $m['barMinusGap'] >= 0.08) {
                    $out[$i] = '5';
                    $changed = true;

                    continue;
                }
            }

            $relAr = $m['ar'] / max(0.45, $lineDigitAr);
            if ($ch === 'O' && $dChar === '0' && ($dAlts['0'] ?? 0.0) >= 80.0
                && ($relAr <= 1.15 || ($lAlts['0'] ?? 0.0) >= 65.0)) {
                $out[$i] = '0';
                $changed = true;
            } elseif ($ch === '0' && $relAr >= 1.22 && $lChar === 'O' && ($lAlts['O'] ?? 0.0) >= 85.0
                && ($lAlts['0'] ?? 0.0) <= 45.0) {
                $out[$i] = 'O';
                $changed = true;
            } elseif ($ch === 'I' && ($dAlts['1'] ?? 0.0) >= 80.0 && ($lAlts['1'] ?? 0.0) >= 70.0) {
                $out[$i] = '1';
                $changed = true;
            }
        }

        // Measure how cleanly the batched context probe sheet confirmed the verified characters.
        $probeHits = 0.0;
        $probeTotal = count($checkIndices) * 2;
        foreach ($checkIndices as $i) {
            $verifiedChar = $out[$i];
            foreach ([0, 1] as $ctx) {
                $p = $probes[$i][$ctx] ?? null;
                if (! $p) {
                    continue;
                }
                if ($p['char'] === $verifiedChar) {
                    $probeHits += 1.0;
                } elseif (($p['alts'][$verifiedChar] ?? 0.0) >= 40.0) {
                    $probeHits += 0.5;
                }
            }
        }
        $probeQuality = $probeTotal > 0 ? ($probeHits / $probeTotal) : 0.5;

        return [implode('', $out), $changed, $probeQuality];
    }

    /**
     * Pack balanced letter-flanked (`4H_H4`) and digit-flanked (`H4_4H`) rows into
     * a single batched multi-line probe PNG using pure-GD anti-aliased vector flanks.
     *
     * @return array{0: ?string, 1: list<array<string, mixed>>}
     */
    private function buildContextProbeSheet(GdImage $im, array $boxes, array $indices, int $inkH, int $inkGray, string $directory, int &$cropIndex): array
    {
        $probeH = max(32, $inkH);
        $gH = $this->drawFlankGlyph('H', $probeH, $inkGray);
        $g4 = $this->drawFlankGlyph('4', $probeH, $inkGray);
        if (! $gH || ! $g4) {
            if ($gH) {
                imagedestroy($gH);
            }
            if ($g4) {
                imagedestroy($g4);
            }

            return [null, []];
        }

        $glyphMap = ['H' => $gH, '4' => $g4];
        $gap = max(3, (int) round($probeH * 0.14));
        $padX = 32;
        $padY = 24;
        $lineSpacing = max(20, (int) round($probeH * 0.7));

        $probeRows = [];
        $maxW = 0;
        foreach ($indices as $i) {
            [$x1, $y1, $x2, $y2] = $boxes[$i];
            $srcW = max(1, $x2 - $x1 + 1);
            $srcH = max(1, $y2 - $y1 + 1);
            $dstW = max(4, (int) round($srcW * ($probeH / $srcH)));
            foreach ([['4', 'H', 'H', '4'], ['H', '4', '4', 'H']] as $ctxIdx => $flanks) {
                $rowW = $padX * 2
                    + imagesx($glyphMap[$flanks[0]]) + $gap
                    + imagesx($glyphMap[$flanks[1]]) + $gap
                    + $dstW + $gap
                    + imagesx($glyphMap[$flanks[2]]) + $gap
                    + imagesx($glyphMap[$flanks[3]]);
                if ($rowW > $maxW) {
                    $maxW = $rowW;
                }
                $probeRows[] = [
                    'idx' => $i,
                    'ctx' => $ctxIdx,
                    'flanks' => $flanks,
                    'src' => [$x1, $y1, $srcW, $srcH],
                    'dstW' => $dstW,
                ];
            }
        }

        $totalH = $padY * 2 + count($probeRows) * $probeH + max(0, count($probeRows) - 1) * $lineSpacing;
        $sheet = imagecreatetruecolor($maxW, $totalH);
        if (! $sheet) {
            imagedestroy($gH);
            imagedestroy($g4);

            return [null, []];
        }

        try {
            imagefill($sheet, 0, 0, 0xFFFFFF);
            $cy = $padY;
            foreach ($probeRows as $row) {
                [$f0, $f1, $f2, $f3] = $row['flanks'];
                [$bx, $by, $bw, $bh] = $row['src'];
                $dstW = $row['dstW'];
                $cx = $padX;

                foreach ([$f0, $f1] as $fc) {
                    $fg = $glyphMap[$fc];
                    imagecopy($sheet, $fg, $cx, $cy, 0, 0, imagesx($fg), imagesy($fg));
                    $cx += imagesx($fg) + $gap;
                }

                if ($bh === $probeH && $bw === $dstW) {
                    imagecopy($sheet, $im, $cx, $cy, $bx, $by, $bw, $bh);
                } else {
                    $sub = imagecrop($im, ['x' => $bx, 'y' => $by, 'width' => $bw, 'height' => $bh]);
                    if ($sub) {
                        $scaled = imagescale($sub, $dstW, $probeH, IMG_HERMITE);
                        imagedestroy($sub);
                        if ($scaled) {
                            imagecopy($sheet, $scaled, $cx, $cy, 0, 0, $dstW, $probeH);
                            imagedestroy($scaled);
                        }
                    }
                }
                $cx += $dstW + $gap;

                foreach ([$f2, $f3] as $fc) {
                    $fg = $glyphMap[$fc];
                    imagecopy($sheet, $fg, $cx, $cy, 0, 0, imagesx($fg), imagesy($fg));
                    $cx += imagesx($fg) + $gap;
                }
                $cy += $probeH + $lineSpacing;
            }

            $sheetPath = $directory.'/id-probe-'.($cropIndex++).'.png';
            if (! imagepng($sheet, $sheetPath, 0)) {
                return [null, []];
            }

            return [$sheetPath, $probeRows];
        } finally {
            imagedestroy($sheet);
            imagedestroy($gH);
            imagedestroy($g4);
        }
    }

    private function drawFlankGlyph(string $char, int $targetH, int $inkGray): GdImage|false
    {
        $scale = 4;
        $sh = max(24, $targetH * $scale);
        $sw = (int) round($sh * 0.72);
        $st = max(4, (int) round($sh * 0.165));
        $hi = imagecreatetruecolor($sw, $sh);
        if (! $hi) {
            return false;
        }
        try {
            imagefill($hi, 0, 0, 0xFFFFFF);
            $fg = imagecolorallocate($hi, $inkGray, $inkGray, $inkGray);
            if ($char === 'H') {
                imagefilledrectangle($hi, 0, 0, $st - 1, $sh - 1, $fg);
                imagefilledrectangle($hi, $sw - $st, 0, $sw - 1, $sh - 1, $fg);
                $mid = (int) round($sh * 0.48 - $st / 2);
                imagefilledrectangle($hi, 0, $mid, $sw - 1, $mid + $st - 1, $fg);
            } elseif ($char === '4') {
                $stemX = (int) round($sw * 0.62);
                $barY = (int) round($sh * 0.62);
                imagefilledrectangle($hi, $stemX, 0, $stemX + $st - 1, $sh - 1, $fg);
                imagefilledrectangle($hi, 0, $barY, $sw - 1, $barY + $st - 1, $fg);
                imagefilledpolygon($hi, [
                    $stemX, 0,
                    $stemX + (int) round($st * 0.7), 0,
                    (int) round($st * 0.9), $barY + (int) round($st * 0.2),
                    0, $barY + (int) round($st * 0.2),
                ], $fg);
            }
            $tw = max(4, (int) round($sw / $scale));
            $out = imagecreatetruecolor($tw, $targetH);
            if (! $out) {
                return false;
            }
            imagecopyresampled($out, $hi, 0, 0, 0, 0, $tw, $targetH, $sw, $sh);

            return $out;
        } finally {
            imagedestroy($hi);
        }
    }

    /** Compute valley-trimmed per-character bounding boxes, repairing any multi-char hOCR box glitches. */
    private function valleyCharBoxes(GdImage $im, array $hocrChars): ?array
    {
        $w = imagesx($im);
        $h = imagesy($im);
        $minY = $h;
        $maxY = 0;
        $minG = 255;
        $colInk = array_fill(0, $w, 0.0);

        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $v = imagecolorat($im, $x, $y) & 0xFF;
                if ($v < $minG) {
                    $minG = $v;
                }
                if ($v < 210) {
                    if ($y < $minY) {
                        $minY = $y;
                    }
                    if ($y > $maxY) {
                        $maxY = $y;
                    }
                    $colInk[$x] += (255 - $v) / 255.0;
                }
            }
        }
        if ($maxY <= $minY) {
            return null;
        }
        $inkH = $maxY - $minY + 1;

        $widths = [];
        foreach ($hocrChars as $c) {
            $cw = $c['x2'] - $c['x1'];
            if ($cw >= $inkH * 0.2 && $cw <= $inkH * 1.1) {
                $widths[] = $cw;
            }
        }
        sort($widths);
        $medW = $widths !== [] ? $widths[(int) floor(count($widths) / 2)] : (int) round($inkH * 0.68);

        $rawBoxes = [];
        $n = count($hocrChars);
        for ($i = 0; $i < $n; $i++) {
            $c = $hocrChars[$i];
            $cw = $c['x2'] - $c['x1'];
            if ($cw >= $inkH * 0.16 && $cw <= $inkH * 1.25) {
                $rawBoxes[$i] = [$c['x1'], $c['x2']];
            } else {
                $leftX = ($i > 0 && isset($rawBoxes[$i - 1])) ? $rawBoxes[$i - 1][1] : $c['x1'];
                $found = false;
                for ($j = $i + 1; $j < $n; $j++) {
                    $jw = $hocrChars[$j]['x2'] - $hocrChars[$j]['x1'];
                    if ($jw >= $inkH * 0.16 && $jw <= $inkH * 1.25) {
                        $step = ($hocrChars[$j]['x1'] - $leftX) / max(1, $j - $i);
                        $rawBoxes[$i] = [(int) round($leftX), (int) round($leftX + $step)];
                        $found = true;
                        break;
                    }
                }
                if (! $found) {
                    $rawBoxes[$i] = [(int) round($leftX), min($w - 1, (int) round($leftX + $medW))];
                }
            }
        }

        $boxes = [];
        $searchR = max(2, (int) round($inkH * 0.10));
        for ($i = 0; $i < $n; $i++) {
            [$x1, $x2] = $rawBoxes[$i];
            $bestL = max(0, min($w - 1, $x1));
            $bestLV = INF;
            for ($xx = max(0, $x1 - $searchR); $xx <= min($w - 1, $x1 + $searchR); $xx++) {
                if ($colInk[$xx] < $bestLV) {
                    $bestLV = $colInk[$xx];
                    $bestL = $xx;
                }
            }
            $bestR = max($bestL, min($w - 1, $x2));
            $bestRV = INF;
            for ($xx = max($bestL + 2, $x2 - $searchR); $xx <= min($w - 1, $x2 + $searchR); $xx++) {
                if ($colInk[$xx] < $bestRV) {
                    $bestRV = $colInk[$xx];
                    $bestR = $xx;
                }
            }
            while ($bestL < $bestR - 2 && $colInk[$bestL] < 0.25) {
                $bestL++;
            }
            while ($bestR > $bestL + 2 && $colInk[$bestR] < 0.25) {
                $bestR--;
            }
            $boxes[$i] = [$bestL, $minY, $bestR, $maxY];
        }

        return [$boxes, $minY, $maxY, $minG];
    }

    /**
     * Extract a tight-cropped 20x28 pixel-centered symmetric normalized ink matrix (0 = paper, 1 = ink)
     * and tight-ink aspect ratio (width / height) without GD's leftward resampling bias.
     *
     * @return array{0: list<list<float>>, 1: float}
     */
    private function glyphMatrix(GdImage $im, int $x1, int $y1, int $x2, int $y2): array
    {
        $imW = imagesx($im);
        $imH = imagesy($im);
        $x1 = max(0, min($imW - 1, $x1));
        $y1 = max(0, min($imH - 1, $y1));
        $x2 = max($x1, min($imW - 1, $x2));
        $y2 = max($y1, min($imH - 1, $y2));
        $bw = max(1, $x2 - $x1 + 1);
        $bh = max(1, $y2 - $y1 + 1);
        $g = [];
        $min = 255;
        $max = 0;
        for ($y = 0; $y < $bh; $y++) {
            for ($x = 0; $x < $bw; $x++) {
                $v = imagecolorat($im, $x1 + $x, $y1 + $y) & 0xFF;
                $g[$y][$x] = $v;
                if ($v < $min) {
                    $min = $v;
                }
                if ($v > $max) {
                    $max = $v;
                }
            }
        }

        $range = max(1.0, $max - $min);
        $dark = [];
        $lx = $bw;
        $rx = -1;
        $ty = $bh;
        $by = -1;
        for ($y = 0; $y < $bh; $y++) {
            for ($x = 0; $x < $bw; $x++) {
                $d = ($max - $g[$y][$x]) / $range;
                $dark[$y][$x] = $d;
                if ($d > 0.25) {
                    if ($x < $lx) {
                        $lx = $x;
                    }
                    if ($x > $rx) {
                        $rx = $x;
                    }
                    if ($y < $ty) {
                        $ty = $y;
                    }
                    if ($y > $by) {
                        $by = $y;
                    }
                }
            }
        }
        if ($rx < $lx || $by < $ty) {
            $lx = 0;
            $rx = $bw - 1;
            $ty = 0;
            $by = $bh - 1;
        }

        $cw = max(1, $rx - $lx + 1);
        $ch = max(1, $by - $ty + 1);
        $ar = $cw / $ch;

        $mat = [];
        for ($ny = 0; $ny < 28; $ny++) {
            $sy = $ty + ($ny + 0.5) * ($ch / 28.0) - 0.5;
            $y0 = max($ty, min($by, (int) floor($sy)));
            $y1i = max($ty, min($by, $y0 + 1));
            $fy = max(0.0, min(1.0, $sy - $y0));
            for ($nx = 0; $nx < 20; $nx++) {
                $sx = $lx + ($nx + 0.5) * ($cw / 20.0) - 0.5;
                $x0 = max($lx, min($rx, (int) floor($sx)));
                $x1i = max($lx, min($rx, $x0 + 1));
                $fx = max(0.0, min(1.0, $sx - $x0));
                $v00 = $dark[$y0][$x0];
                $v10 = $dark[$y0][$x1i];
                $v01 = $dark[$y1i][$x0];
                $v11 = $dark[$y1i][$x1i];
                $mat[$ny][$nx] = ($v00 * (1.0 - $fx) + $v10 * $fx) * (1.0 - $fy)
                    + ($v01 * (1.0 - $fx) + $v11 * $fx) * $fy;
            }
        }

        return [$mat, $ar];
    }

    /** Compute left-right symmetry, 180-degree symmetry, left-bar dominance, quadrant ink density, and aspect ratio. */
    private function glyphMetrics(array $m, float $ar = 0.70): array
    {
        $avg = static function (array $m, int $y0, int $y1, int $x0, int $x1): float {
            $sum = 0.0;
            $count = 0;
            for ($y = $y0; $y <= $y1; $y++) {
                for ($x = $x0; $x <= $x1; $x++) {
                    $sum += $m[$y][$x];
                    $count++;
                }
            }

            return $sum / max(1, $count);
        };

        $mean = 0.0;
        for ($y = 0; $y < 28; $y++) {
            for ($x = 0; $x < 20; $x++) {
                $mean += $m[$y][$x];
            }
        }
        $mean /= 560.0;

        $numLR = 0.0;
        $numR180 = 0.0;
        $den = 0.0;
        for ($y = 0; $y < 28; $y++) {
            for ($x = 0; $x < 20; $x++) {
                $a = $m[$y][$x] - $mean;
                $numLR += $a * ($m[$y][19 - $x] - $mean);
                $numR180 += $a * ($m[27 - $y][19 - $x] - $mean);
                $den += $a * $a;
            }
        }

        $lCorn = ($avg($m, 0, 4, 0, 3) + $avg($m, 23, 27, 0, 3)) * 0.5;
        $rCorn = ($avg($m, 0, 4, 16, 19) + $avg($m, 23, 27, 16, 19)) * 0.5;
        $lWaist = $avg($m, 11, 16, 0, 3);
        $rWaist = $avg($m, 11, 16, 16, 19);

        return [
            'sym' => $den > 0 ? $numLR / $den : 0.0,
            'rot180' => $den > 0 ? $numR180 / $den : 0.0,
            'lCorn' => $lCorn,
            'rCorn' => $rCorn,
            'bDom' => ($lCorn - $rCorn) + ($lWaist - $rWaist),
            'ul' => $avg($m, 5, 11, 0, 5),
            'ur' => $avg($m, 5, 11, 14, 19),
            'll' => $avg($m, 16, 22, 0, 5),
            'lr' => $avg($m, 16, 22, 14, 19),
            'barMinusGap' => $avg($m, 0, 3, 14, 19) - $avg($m, 6, 10, 14, 19),
            'ar' => $ar,
        ];
    }
}
