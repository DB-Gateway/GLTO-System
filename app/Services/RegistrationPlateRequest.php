<?php

namespace App\Services;

/** Compare the requested plate characters without treating spaces as characters. */
class RegistrationPlateRequest
{
    /** @return array{type: string, value: string}|null */
    public function forVehicle(array $vehicle): ?array
    {
        $request = $vehicle['_plate_request'] ?? null;
        if (! is_array($request) || ! in_array($request['type'] ?? null, ['special', 'ending'], true)) {
            return null;
        }
        $value = is_string($request['value'] ?? null) || is_int($request['value'] ?? null)
            ? $this->normalize((string) $request['value']) : '';

        return ['type' => $request['type'], 'value' => $request['type'] === 'ending' ? mb_substr($value, -1) : $value];
    }

    public function expected(array $request): string
    {
        $value = $this->normalize((string) ($request['value'] ?? ''));

        return ($request['type'] ?? null) === 'ending' ? mb_substr($value, -1) : $value;
    }

    public function matches(array $request, string $printed): bool
    {
        $actual = $this->normalize($printed);
        $expected = $this->expected($request);
        if ($actual === '' || $expected === '') {
            return false;
        }

        return ($request['type'] ?? null) === 'ending'
            ? mb_substr($actual, -1) === $expected
            : $actual === $expected;
    }

    public function matchesFull(string $expected, string $actual): bool
    {
        return $this->normalize($expected) === $this->normalize($actual);
    }

    private function normalize(string $value): string
    {
        return preg_replace('/[\s\p{Z}]+/u', '', mb_strtoupper($value, 'UTF-8')) ?? '';
    }
}
