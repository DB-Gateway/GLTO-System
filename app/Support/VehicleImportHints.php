<?php

namespace App\Support;

/** Suggestions for rejected spreadsheet values; these never change imported data. */
class VehicleImportHints
{
    /** @return list<string> */
    public static function suggest(string $field, mixed $value, ?string $branch = null): array
    {
        if (! is_scalar($value) && $value !== null) {
            return [];
        }

        $raw = (string) $value;
        $normalized = self::normalize($raw);
        $entry = VehicleBranches::find($branch);

        if ($entry && in_array($field, ['brand', 'region'], true)) {
            $expected = $field === 'brand' ? VehicleBranches::brandLabel($entry['brand']) : $entry['region'];

            return $raw === $expected ? [] : [self::hint($expected)];
        }

        if ($field === 'branch' && ($entry = VehicleBranches::find($raw))) {
            return $raw === $entry['label'] ? [] : [self::hint($entry['label'])];
        }

        $options = match ($field) {
            'branch' => array_column(VehicleBranches::entries(), 'label'),
            'brand' => array_map(VehicleBranches::brandLabel(...), VehicleBranches::brands()),
            'region' => VehicleFields::areaBranches(),
            'yana_status' => ['For Request', 'Registered'],
            default => [],
        };

        if ($normalized === '') {
            return $field === 'yana_status' ? ['Use "For Request" or "Registered".'] : [];
        }

        // Ignore unusably long values rather than comparing them with every preset.
        if (mb_strlen($normalized) > 255) {
            return [];
        }

        $matches = [];
        foreach ($options as $option) {
            if ($raw === $option) {
                return [];
            }

            $candidate = self::normalize($option);
            if ($normalized === $candidate) {
                return [self::hint($option)];
            }

            $length = max(mb_strlen($normalized), mb_strlen($candidate));
            $limit = $length <= 4 ? 1 : min(4, max(1, (int) floor($length * 0.2)));
            $distance = self::distance($normalized, $candidate);
            $missingWord = self::hasOneMissingWord($field, $normalized, $candidate);

            if (($distance <= $limit && $distance / $length <= 0.34) || $missingWord) {
                $matches[] = [
                    'value' => $option,
                    'score' => $missingWord ? max($distance / $length, 0.25) : $distance / $length,
                    'distance' => $distance,
                ];
            }
        }

        usort($matches, fn (array $left, array $right): int => ($left['score'] <=> $right['score'])
            ?: ($left['distance'] <=> $right['distance'])
            ?: strcmp($left['value'], $right['value'])
        );

        return array_map(fn (array $match): string => self::hint($match['value']), array_slice($matches, 0, 3));
    }

    private static function hint(string $value): string
    {
        return 'Did you mean "'.$value.'"?';
    }

    private static function normalize(string $value): string
    {
        $value = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $value) ?? ''));

        // Compare spelling without accent bytes, while preserving the preset's display text.
        return strtr($value, ['Ñ' => 'N', 'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U']);
    }

    private static function hasOneMissingWord(string $field, string $value, string $candidate): bool
    {
        $words = explode(' ', $value);
        $candidateWords = explode(' ', $candidate);
        if (mb_strlen($value) < 4 || ($field === 'branch' && count($words) < 2)
            || count($candidateWords) !== count($words) + 1) {
            return false;
        }

        foreach (array_keys($candidateWords) as $index) {
            $remaining = $candidateWords;
            array_splice($remaining, $index, 1);
            if (implode(' ', $remaining) === $value) {
                return true;
            }
        }

        return false;
    }

    /** Unicode edit distance with adjacent transpositions counted as one typo. */
    private static function distance(string $left, string $right): int
    {
        $left = preg_split('//u', $left, -1, PREG_SPLIT_NO_EMPTY);
        $right = preg_split('//u', $right, -1, PREG_SPLIT_NO_EMPTY);
        $previous = range(0, count($right));
        $beforePrevious = [];

        foreach ($left as $leftIndex => $leftCharacter) {
            $row = [$leftIndex + 1];
            foreach ($right as $rightIndex => $rightCharacter) {
                $row[$rightIndex + 1] = min(
                    $previous[$rightIndex + 1] + 1,
                    $row[$rightIndex] + 1,
                    $previous[$rightIndex] + ($leftCharacter === $rightCharacter ? 0 : 1),
                );

                if ($leftIndex > 0 && $rightIndex > 0
                    && $leftCharacter === $right[$rightIndex - 1]
                    && $left[$leftIndex - 1] === $rightCharacter) {
                    $row[$rightIndex + 1] = min($row[$rightIndex + 1], $beforePrevious[$rightIndex - 1] + 1);
                }
            }
            $beforePrevious = $previous;
            $previous = $row;
        }

        return $previous[count($right)];
    }
}
