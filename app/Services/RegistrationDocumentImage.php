<?php

namespace App\Services;

use GdImage;

/** Improve scan legibility without using the entered vehicle values as OCR hints. */
class RegistrationDocumentImage
{
    public function prepare(string $path, string $output): string
    {
        $size = @getimagesize($path);
        if (! extension_loaded('gd') || ! $size || $size[0] * $size[1] > 10000000) {
            return $path;
        }
        $scale = min(3, 3200 / max($size[0], $size[1]));
        if ($scale < 1.25) {
            return $path;
        }
        $source = $this->open($path, $size[2]);
        if (! $source) {
            return $path;
        }
        try {
            $image = imagescale($source, (int) round($size[0] * $scale), (int) round($size[1] * $scale), IMG_BICUBIC_FIXED);
            if (! $image) {
                return $path;
            }
            try {
                imagefilter($image, IMG_FILTER_GRAYSCALE);

                return imagepng($image, $output) ? $output : $path;
            } finally {
                imagedestroy($image);
            }
        } finally {
            imagedestroy($source);
        }
    }

    /** @param callable(string, int, bool): string $readCrop */
    public function refine(string $path, string $text, string $tsv, string $directory, callable $readCrop): string
    {
        $size = @getimagesize($path);
        if (! extension_loaded('gd') || ! $size || $size[0] * $size[1] > 10000000) {
            return $text;
        }
        $words = $this->words($tsv);
        $source = null;
        $cropIndex = 0;
        $read = function (array $box, int $mode, bool $identifiers = false, bool $invert = false) use ($path, $size, $directory, $readCrop, &$source, &$cropIndex): string {
            $source ??= $this->open($path, $size[2]);
            if (! $source) {
                return '';
            }
            $crop = $this->crop($source, $box, $invert);
            try {
                $output = $directory.'/region-'.($cropIndex++).'.png';
                if (! imagepng($crop, $output)) {
                    return '';
                }

                return trim($readCrop($output, $mode, $identifiers));
            } finally {
                imagedestroy($crop);
            }
        };
        try {
            if (preg_match('/^\h*CERTIFICATE\h+OF\h+REGISTRATION\b/imu', $text)) {
                $headers = [];
                foreach ($words as $word) {
                    $label = strtoupper(trim($word['text'], ' []|.,:‘’'));
                    if (in_array($label, ['ENGINE', 'CHASSIS', 'VIN', 'FILE'], true) && ! isset($headers[$label])) {
                        $headers[$label] = $word;
                    }
                }
                foreach (['ENGINE' => 'CHASSIS', 'CHASSIS' => 'VIN'] as $label => $rightLabel) {
                    if (! isset($headers[$label], $headers[$rightLabel], $headers['FILE'])) {
                        continue;
                    }
                    $left = $headers[$label];
                    $right = $headers[$rightLabel];
                    if ($right['x'] <= $left['x'] || abs($right['y'] - $left['y']) > 2 * $left['h']) {
                        continue;
                    }
                    $values = array_values(array_filter($words, fn ($word) => $word['x'] >= $left['x']
                        && $right['x'] > $word['x'] + $word['w']
                        && $word['y'] > $left['y'] + $left['h']
                        && $headers['FILE']['y'] > $word['y'] + $word['h']
                        && preg_match('/[A-Z0-9]/', $word['text'])));
                    if (! $values || min(array_column($values, 'confidence')) >= 85) {
                        continue;
                    }
                    $original = implode(' ', array_column($values, 'text'));
                    // Only reread an identifier cell, never a VIN or unrelated note.
                    if (! preg_match('/\A[A-Z0-9,. ]{8,24}\z/D', $original)) {
                        continue;
                    }
                    $x = min(array_column($values, 'x'));
                    $y = min(array_column($values, 'y'));
                    $width = max(array_map(fn ($word) => $word['x'] + $word['w'], $values)) - $x;
                    $height = max(array_map(fn ($word) => $word['y'] + $word['h'], $values)) - $y;
                    $value = $read([$x - 8, $y - 6, $width + 16, $height + 12], 7, true);
                    if (! preg_match('/\A(?=[A-Z0-9]*[A-Z])(?=[A-Z0-9]*[0-9])[A-Z0-9]{8,20}\z/D', $value)) {
                        continue;
                    }
                    $pattern = implode('\h+', array_map(fn ($word) => preg_quote($word['text'], '/'), $values));
                    $text = preg_replace('/(?<![\p{L}\p{N}])'.$pattern.'(?![\p{L}\p{N}])/u', $value, $text, 1) ?? $text;
                }
            }

            if (preg_match('/^\h*CERTIFICATE\h+OF\h+REGISTRATION\b/imu', $text)) {
                foreach ($words as $heading) {
                    if (strtoupper(trim($heading['text'], ' .:')) !== 'COLOR') {
                        continue;
                    }
                    // Read the entire color cell separately: CR colors can occupy two lines.
                    $right = array_filter($words, fn ($word) => $word['x'] > $heading['x'] + $heading['w']
                        && abs($word['y'] - $heading['y']) < $heading['h'] / 2);
                    $below = array_filter($words, fn ($word) => $word['y'] > $heading['y'] + 2 * $heading['h']
                        && abs($word['x'] - $heading['x']) < 3 * $heading['h']
                        && strtoupper(trim($word['text'], ' .:')) === 'SERIES');
                    if (! $right || ! $below) {
                        continue;
                    }
                    $left = $heading['x'];
                    $top = $heading['y'] + (int) ceil($heading['h'] * .7) + 3;
                    $rightEdge = min(array_column($right, 'x')) - 10;
                    $bottom = min(array_column($below, 'y')) - 12;
                    if ($rightEdge <= $left || $bottom <= $top || $bottom - $top > 10 * $heading['h']) {
                        continue;
                    }
                    $cellWords = array_values(array_filter($words, fn ($word) => $word['x'] >= $left
                        && $rightEdge >= $word['x'] + $word['w'] && $word['y'] >= $top && $bottom >= $word['y'] + $word['h']));
                    if (! $cellWords) {
                        continue;
                    }
                    $color = $read([$left, $top, $rightEdge - $left, $bottom - $top], 6);
                    $color = preg_replace('/\s+/u', ' ', trim($color));
                    if (! preg_match('/^[A-Z][A-Z\h\/-]{2,120}$/D', $color)) {
                        continue;
                    }
                    $pattern = implode('\s+', array_map(fn ($word) => preg_quote($word['text'], '/'), $cellWords));
                    $text = preg_replace('/(?<![\p{L}\p{N}])'.$pattern.'(?![\p{L}\p{N}])/u', $color, $text, 1) ?? $text;
                    break;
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

            return $text;
        } finally {
            if ($source) {
                imagedestroy($source);
            }
        }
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
