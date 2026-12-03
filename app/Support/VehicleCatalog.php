<?php

namespace App\Support;

/** Published Philippine models/colors supplement the existing GLS vehicle catalog. */
class VehicleCatalog
{
    private static ?array $data = null;

    public static function checkedAt(): string
    {
        return self::data()['checked_at'] ?? '';
    }

    public static function models(?string $brand = null): array
    {
        $models = array_values(array_filter(
            self::data()['models'] ?? [],
            fn ($model) => in_array($model['brand'] ?? '', VehicleBrands::OPTIONS, true),
        ));

        return $brand === null ? $models : array_values(array_filter($models, fn ($model) => $model['brand'] === VehicleBrands::normalize($brand)));
    }

    public static function find(string $brand, string $model): ?array
    {
        $brand = VehicleBrands::normalize($brand);
        $key = self::modelKey($brand, $model);
        foreach (self::models($brand) as $entry) {
            if (self::modelKey($brand, $entry['name']) === $key) {
                return $entry;
            }
        }

        return null;
    }

    private static function modelKey(string $brand, string $model): string
    {
        $key = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $model) ?? ''));
        $prefixes = match ($brand) {
            'ICAR' => ['ICAR', 'ICAUR'],
            'FUSO' => ['MITSUBISHI FUSO', 'FUSO'],
            default => [$brand],
        };
        foreach ($prefixes as $prefix) {
            if (str_starts_with($key, $prefix.' ')) {
                $key = substr($key, strlen($prefix) + 1);
                break;
            }
        }

        return $key;
    }

    private static function data(): array
    {
        return self::$data ??= json_decode(file_get_contents(dirname(__DIR__, 2).'/database/data/vehicle_catalog_supplement.json'), true, flags: JSON_THROW_ON_ERROR);
    }
}
