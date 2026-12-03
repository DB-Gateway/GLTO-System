<?php

namespace App\Support;

/**
 * Philippine market vehicle variants for the 11 existing brands in the Schedule of Fees Masterlist.
 */
class VehicleModelVariants
{
    private static ?array $data = null;

    /**
     * @return list<string>
     */
    public static function forModel(string $brand, string $model): array
    {
        $normalizedBrand = VehicleBrands::normalize($brand);
        $brandMap = self::data()['brands'][$normalizedBrand] ?? [];
        if ($brandMap === []) {
            return [];
        }

        $clean = strtoupper(trim(preg_replace('/\s+/u', ' ', $model) ?? ''));
        $canonical = self::canonicalKey($normalizedBrand, $clean);

        if (isset($brandMap[$canonical])) {
            return array_values($brandMap[$canonical]);
        }

        if (isset($brandMap[$clean])) {
            return array_values($brandMap[$clean]);
        }

        $compactTarget = preg_replace('/[^A-Z0-9]/', '', $canonical) ?? '';
        foreach ($brandMap as $modelKey => $variants) {
            if ((preg_replace('/[^A-Z0-9]/', '', $modelKey) ?? '') === $compactTarget) {
                return array_values($variants);
            }
        }

        return [];
    }

    /**
     * @return array<string, array<string, list<string>>>
     */
    public static function all(): array
    {
        return self::data()['brands'] ?? [];
    }

    private static function canonicalKey(string $brand, string $upperModel): string
    {
        return match ($brand.'|'.$upperModel) {
            'HONDA|HRV HYBRID' => 'HR-V HYBRID',
            'HONDA|CRV' => 'CR-V',
            'HONDA|CRV HYBRID' => 'CR-V HYBRID',
            'MG|G50 PHEV' => 'MG G50 PHEV',
            'HYUNDAI|STA FE 2.5T CALIGRAPHY AWD 8DCT' => 'STA. FE 2.5T CALIGRAPHY AWD 8DCT',
            'HYUNDAI|STA FE 1.6T HEV CALLIGRAPHY 6AT AWD' => 'STA. FE 1.6T HEV CALLIGRAPHY 6AT AWD',
            'HYUNDAI|IONIQ EV 6 12687.18' => 'IONIC EV 6 12687.18',
            'HYUNDAI|IONIQ 5 EV AWD 7887.18' => 'IONIC 5 EV AWD 7887.18',
            'HYUNDAI|IONIQ 6 EV GLS 18689.18' => 'IONIC 6 EV GLS 18689.18',
            default => $upperModel,
        };
    }

    private static function data(): array
    {
        return self::$data ??= json_decode(
            file_get_contents(dirname(__DIR__, 2).'/database/data/vehicle_model_variants.json'),
            true,
            flags: JSON_THROW_ON_ERROR
        );
    }
}
