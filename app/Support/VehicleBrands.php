<?php

namespace App\Support;

use App\Models\LtoRecord;
use App\Models\ModelFeeReference;

class VehicleBrands
{
    public const OPTIONS = [
        'BAIC',
        'CHANGAN',
        'GEELY',
        'HONDA',
        'HYUNDAI',
        'JETOUR',
        'KIA',
        'MG',
        'MITSUBISHI',
        'OMODA & JAECOO',
        'SUZUKI',
    ];

    public const EXCLUDED = [
        'MARKANE MANUFACTURING',
        'BRP',
        'FUSO',
        'ICAR',
        'LYNK & CO',
        'MERCEDES-BENZ',
        'NISSAN',
        'VINFAST',
        'XPENG',
    ];

    public const DEFAULT_MODELS = [
        'BAIC' => [
            'B30E DUNE',
            'B60 BEAUMONT HYBRID',
            'B60E BEAUMONT REV',
            'B80 WAGON SPECIAL EDITION',
            'X55 VERVE SPORT',
        ],
        'CHANGAN' => [
            '2025 HUNTER K50 REEV',
            '2025 LUMIN',
            'ALSVIN',
            'CS15',
            'CS35 PLUS',
            'NEVO A05',
            'NEVO Q05',
            'UNI SERIES',
            'X7 PLUS',
        ],
        'GEELY' => [
            'EX5 EM-I MAX',
            'EX5 EM-I PRO',
            'GEELY COOLRAY',
            'GEELY EMGRAND',
            'GEELY EX2 MAX',
            'GEELY EX2 PRO',
            'GEELY EX5',
            'GEELY GX3',
            'GEELY OKAVANGO',
        ],
        'HONDA' => [
            'BR-V S',
            'BRIO',
            'CITY',
            'CIVIC RS',
            'CIVIC RS HYBRID',
            'CR-V',
            'CR-V HYBRID',
            'HR-V',
            'HR-V HYBRID',
            'PRELUDE HYBRID',
        ],
        'HYUNDAI' => [
            'CRETA',
            'CUSTIN',
            'ELANTRA',
            'H100',
            'IONIQ',
            'IONIQ 5 EV AWD',
            'IONIQ 6 EV',
            'IONIQ 6 EV GLS',
            'KONA',
            'PALISADE',
            'SANTA FE',
            'SANTA FE 1.6T HEV CALLIGRAPHY 6AT AWD',
            'SANTA FE 2.5T CALLIGRAPHY AWD 8DCT',
            'STARGAZER',
            'STARIA',
            'STARIA 2.2 CRDI PREMIUM+ 8AT (7-SEATER)',
            'STARIA 2.2 CRDI PREMIUM+ 8AT (9-SEATER)',
            'TUCSON',
            'VENUE',
        ],
        'JETOUR' => [
            'DASHING',
            'ICE CREAM',
            'T1',
            'T2',
            'X50',
            'X70',
        ],
        'KIA' => [
            'CARNIVAL HEV',
            'EV 5',
            'EV 9',
            'K2500',
            'SELTOS',
            'SOLUTO',
            'SONET',
            'SORENTO HYBRID',
            'SPORTAGE HYBRID',
        ],
        'MG' => [
            'MG 3',
            'MG 5',
            'MG G50',
            'MG G50 PHEV',
            'MG GT',
            'MG HS HYBRID',
            'MG HS PHEV',
            'MG RX9 PHEV',
            'MG S5 EV',
            'MG TRQ',
            'MG ZS GAS',
            'MG ZS HYBRID',
            'MG4 URBAN FULL EV',
        ],
        'MITSUBISHI' => [
            'DESTINATOR',
            'L300',
            'MIRAGE',
            'MONTERO',
            'TRITON',
            'VERSA VAN',
            'XFORCE',
            'XPANDER',
        ],
        'OMODA & JAECOO' => [
            'JAECOO EJ6',
            'JAECOO J5',
            'JAECOO J7',
            'OMODA C5',
        ],
        'SUZUKI' => [
            'APV',
            'CARRY',
            'CELERIO',
            'DZIRE',
            'ERTIGA HYBRID',
            'FRONX',
            'JIMNY',
            'S-PRESSO',
            'XL7',
        ],
    ];

    public static function allOptions(): array
    {
        $brands = self::OPTIONS;

        try {
            if (\App\Services\RfpRates::tableExists('model_fee_references')) {
                $customBrands = ModelFeeReference::query()
                    ->where('is_custom_imported', true)
                    ->distinct()
                    ->pluck('brand');
                foreach ($customBrands as $brand) {
                    $normalized = self::normalize($brand);
                    if ($normalized !== '' && ! in_array($normalized, $brands, true)) {
                        $brands[] = $normalized;
                    }
                }
            }
        } catch (\Throwable) {
        }

        return $brands;
    }

    public static function normalize(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        $brand = strtoupper(trim(preg_replace('/\s+/u', ' ', $value) ?? ''));
        $brand = preg_replace('/\s*\/\s*/', ' / ', $brand);

        return match ($brand) {
            'JAECO & OMODA', 'JAECOO & OMODA', 'OMODA & JAECO', 'OMODA I JAECOO', 'OMODA | JAECOO', 'OJ' => 'OMODA & JAECOO',
            'ICAUR' => 'ICAR',
            'MERCEDES BENZ', 'MERCEDEZ', 'MERCEDEZ BENZ', 'MERCEDEZ-BENZ' => 'MERCEDES-BENZ',
            'LYNK & CO.', 'LYNK AND CO', 'LYNK AND CO.' => 'LYNK & CO',
            default => $brand,
        };
    }

    /**
     * Split any slash-combined brand entry into independent normalized brands
     * and exclude removed entries such as Markane Manufacturing.
     *
     * @return list<string>
     */
    public static function splitIndependent(mixed $value): array
    {
        if (! is_string($value)) {
            return [];
        }

        $parts = preg_split('/\s*\/\s*/u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $brands = [];
        foreach ($parts as $part) {
            $normalized = self::normalize($part);
            if ($normalized !== '' && ! str_contains($normalized, '/') && ! in_array($normalized, self::EXCLUDED, true)) {
                $brands[] = $normalized;
            }
        }

        return $brands;
    }

    public static function detectBrand(?string $model, ?string $fallback = null): string
    {
        $normalizedModel = strtoupper(trim((string) $model));
        if ($normalizedModel === '') {
            return self::normalize($fallback);
        }

        foreach (self::OPTIONS as $brand) {
            if (preg_match('/\b'.preg_quote($brand, '/').'\b/i', $normalizedModel)) {
                return $brand;
            }
        }

        foreach (self::DEFAULT_MODELS as $brand => $models) {
            foreach ($models as $catalogModel) {
                if (strcasecmp($catalogModel, (string) $model) === 0) {
                    return self::normalize($brand);
                }
            }
        }

        foreach (array_unique(array_column(VehicleCatalog::models(), 'brand')) as $brand) {
            if (VehicleCatalog::find($brand, (string) $model)) {
                return $brand;
            }
        }

        if (preg_match('/\b(DESTINATOR|MIRAGE|MONTERO|OUTLANDER|TRITON|XFORCE|XPANDER|L300|VERSA)\b/i', $normalizedModel)) {
            return 'MITSUBISHI';
        }
        if (preg_match('/\b(BR-V|BRV|BRIO|CITY|CIVIC|CR-V|CRV|HR-V|HRV)\b/i', $normalizedModel)) {
            return 'HONDA';
        }
        if (preg_match('/\b(MG\s*[345]|G50|MG\s*GT|MGGT|GT\s*1\.5|MG\s*HS|MGHS|MG\s*ONE|RX9|MG\s*ZS|MGZS|ZS\b|TRQ)\b/i', $normalizedModel)) {
            return 'MG';
        }
        if (preg_match('/\b(ALSVIN|CS15|CS35|CS55|X7\s*PLUS|HUNTER|NEVO|UNI-K|UNI-T|UNI\s*SERIES|LUMIN)\b/i', $normalizedModel)) {
            return 'CHANGAN';
        }
        if (preg_match('/\b(COOLRAY|EMGRAND|GX3|OKAVANGO|EX5|STARRAY)\b/i', $normalizedModel)) {
            return 'GEELY';
        }
        if (preg_match('/\b(CRETA|H-100|H100|SANTA\s*FE|STARGAZER|STARIA|TUCSON|VENUE|CUSTO|PALISADE|ELANTRA|IONIQ)\b/i', $normalizedModel)) {
            return 'HYUNDAI';
        }
        if (preg_match('/\b(DASHING|ICE\s*CREAM|T1|T2|X50|X70)\b/i', $normalizedModel)) {
            return 'JETOUR';
        }
        if (preg_match('/\b(CARNIVAL|EV6|SELTOS|SOLUTO|SONET|SORENTO|SPORTAGE)\b/i', $normalizedModel)) {
            return 'KIA';
        }
        if (preg_match('/\b(CARRY|DZIRE|ERTIGA|JIMNY|S-PRESSO|SPRESSO|XL7|SWIFT|CELERIO|APV|FRONX)\b/i', $normalizedModel)) {
            return 'SUZUKI';
        }
        if (preg_match('/\b(OMODA|JAECOO)\b/i', $normalizedModel)) {
            return 'OMODA & JAECOO';
        }
        if (preg_match('/\b(X55|B30E|B60|B60E|B80|BEAUMONT|VERVE)\b/i', $normalizedModel)) {
            return 'BAIC';
        }
        if (preg_match('/\b(FUSO|CANTER)\b/i', $normalizedModel)) {
            return 'FUSO';
        }
        if (preg_match('/\b(MERCEDES[\s-]*BENZ|MERCEDEZ)\b/i', $normalizedModel)) {
            return 'MERCEDES-BENZ';
        }
        if (preg_match('/\b(VINFAST|VF3|VF5|VF6|VF7|VF8|VF9)\b/i', $normalizedModel)) {
            return 'VINFAST';
        }
        if (preg_match('/\b(LYNK\s*(?:&|AND)\s*CO\.?)\b/i', $normalizedModel)) {
            return 'LYNK & CO';
        }

        try {
            $refBrand = ModelFeeReference::where('model', $model)->value('brand');
            if ($refBrand) {
                return self::normalize($refBrand);
            }
        } catch (\Throwable) {
        }

        return self::normalize($fallback);
    }

    /**
     * Return the available vehicle colors for a specific brand and model.
     *
     * @return list<string>
     */
    public static function colorsForModel(string $brand, string $model): array
    {
        $normalizedBrand = self::normalize($brand);
        $normalizedModel = strtoupper(trim($model));

        if ($entry = VehicleCatalog::find($normalizedBrand, $model)) {
            return $entry['colors'];
        }

        if ($normalizedBrand === 'MITSUBISHI') {
            if (str_contains($normalizedModel, 'DESTINATOR GT')) {
                return ['Lunar Blue Mica w/ Black Roof', 'Quartz White Pearl w/ Black Roof'];
            }
            if (str_contains($normalizedModel, 'DESTINATOR')) {
                return ['Blade Silver Metallic', 'Graphite Gray Metallic', 'Jet Black Mica', 'Lunar Blue Mica w/ Black Roof', 'Quartz White Pearl w/ Black Roof', 'Red Metallic'];
            }
            if (str_contains($normalizedModel, 'L300')) {
                return ['White Solid'];
            }
            if (str_contains($normalizedModel, 'MIRAGE G4') || str_contains($normalizedModel, 'MIRAGE')) {
                return ['Cool Silver Metallic', 'Graphite Gray Metallic', 'Red Metallic', 'White Solid'];
            }
            if (str_contains($normalizedModel, 'MONTERO')) {
                return ['Graphite Gray Metallic', 'Jet Black Mica', 'Sterling Silver Metallic', 'White Diamond'];
            }
            if (str_contains($normalizedModel, 'OUTLANDER')) {
                return ['Black Diamond', 'Red Diamond', 'White Diamond'];
            }
            if (str_contains($normalizedModel, 'TRITON')) {
                return ['Blade Silver Metallic', 'Graphite Gray Metallic', 'Jet Black Mica', 'Red Solid', 'White Diamond', 'White Solid', 'Yamabuki Orange Metallic'];
            }
            if (str_contains($normalizedModel, 'VERSA VAN')) {
                return ['Silver Metallic', 'White Solid'];
            }
            if (str_contains($normalizedModel, 'XFORCE GT')) {
                return ['Energetic Yellow Metallic w/ Black Roof', 'Quartz White Pearl w/ Black Roof'];
            }
            if (str_contains($normalizedModel, 'XFORCE')) {
                return ['Blade Silver Metallic', 'Energetic Yellow Metallic w/ Black Roof', 'Graphite Gray Metallic', 'Jet Black Mica', 'Quartz White Pearl', 'Quartz White Pearl w/ Black Roof', 'Red Metallic'];
            }
            if (str_contains($normalizedModel, 'XPANDER CROSS')) {
                return ['Green Bronze Metallic w/ Black Roof', 'Quartz White Pearl w/ Black Roof', 'Sunrise Orange Metallic w/ Black Roof'];
            }
            if (str_contains($normalizedModel, 'XPANDER GLX')) {
                return ['Blade Silver Metallic', 'Graphite Gray Metallic', 'Jet Black Mica'];
            }
            if (str_contains($normalizedModel, 'XPANDER')) {
                return ['Blade Silver Metallic', 'Graphite Gray Metallic', 'Green Bronze Metallic', 'Green Bronze Metallic w/ Black Roof', 'Jet Black Mica', 'Quartz White Pearl', 'Quartz White Pearl w/ Black Roof', 'Red Metallic', 'Sunrise Orange Metallic w/ Black Roof'];
            }
        }

        if ($normalizedBrand === 'MG') {
            if (str_contains($normalizedModel, 'MG 3')) {
                return ['Black', 'Blue', 'Gray', 'Red', 'Silver', 'White', 'Yellow'];
            }
            if (str_contains($normalizedModel, 'MG 4') || str_contains($normalizedModel, 'MG4')) {
                return ['Andes Gray', 'Black', 'Dover White', 'Fizzy Orange', 'Green', 'Red'];
            }
            if (str_contains($normalizedModel, 'MG 5') || str_contains($normalizedModel, 'MG5')) {
                return ['Black', 'Pearl White', 'Red', 'Silver', 'White'];
            }
            if (str_contains($normalizedModel, 'G50')) {
                return ['Black', 'Blue', 'Gray', 'Pearl White', 'Silver', 'White'];
            }
            if (str_contains($normalizedModel, 'GT')) {
                return ['Black', 'Gray', 'Red', 'White', 'Yellow'];
            }
            if (str_contains($normalizedModel, 'HS')) {
                return ['Black', 'Gray', 'Pearl White', 'Red', 'Silver'];
            }
            if (str_contains($normalizedModel, 'ONE')) {
                return ['Black', 'Iron Oxide Gray', 'Orange', 'Red', 'White'];
            }
            if (str_contains($normalizedModel, 'RX9')) {
                return ['Black', 'Gray', 'Green', 'Jade Green Metallic', 'Pearl White'];
            }
            if (str_contains($normalizedModel, 'ZS')) {
                return ['Black', 'Orange', 'Red', 'Silver', 'St. Moritz Blue', 'White'];
            }
            if (str_contains($normalizedModel, 'TRQ')) {
                return ['Black', 'Gray', 'Silver', 'White'];
            }
        }

        if ($normalizedBrand === 'HONDA') {
            if (str_contains($normalizedModel, 'BR-V')) {
                return ['Crystal Black Pearl', 'Lunar Silver Metallic', 'Meteoroid Gray Metallic', 'Premium Opal White Silver Pearl', 'Taffeta White'];
            }
            if (str_contains($normalizedModel, 'BRIO')) {
                return ['Electric Lime Metallic', 'Meteoroid Gray Metallic', 'Phoenix Orange Pearl', 'Stellar Diamond Pearl', 'Taffeta White'];
            }
            if (str_contains($normalizedModel, 'CITY')) {
                return ['Ignite Red Metallic', 'Lunar Silver Metallic', 'Meteoroid Gray Metallic', 'Obsidian Blue Pearl', 'Platinum White Pearl', 'Taffeta White'];
            }
            if (str_contains($normalizedModel, 'CIVIC') || str_contains($normalizedModel, 'CR-V')) {
                return ['Canyon River Blue Metallic', 'Crystal Black Pearl', 'Ignite Red Metallic', 'Meteoroid Gray Metallic', 'Platinum White Pearl'];
            }
            if (str_contains($normalizedModel, 'HR-V')) {
                return ['Ignite Red Metallic', 'Meteoroid Gray Metallic', 'Platinum White Pearl', 'Sand Khaki Pearl'];
            }
        }

        if ($normalizedBrand === 'HYUNDAI') {
            if (str_contains($normalizedModel, 'H-100') || str_contains($normalizedModel, 'H100')) {
                return ['Creamy White'];
            }
            if (str_contains($normalizedModel, 'SANTA FE')) {
                return ['Abyss Black Pearl', 'Creamy White Pearl', 'Cyber Sage Pearl', 'Earthy Brass Matte', 'Magnetic Gray Metallic', 'Terracotta Orange'];
            }
            if (str_contains($normalizedModel, 'STARIA')) {
                return ['Abyss Black Pearl', 'Creamy White', 'Graphite Gray Metallic', 'Shimmering Silver Metallic'];
            }
            if (str_contains($normalizedModel, 'VENUE')) {
                return ['Atlas White', 'Cosmic Gray', 'Denim Blue', 'Fiery Red', 'Phantom Black'];
            }

            return ['Creamy White Pearl', 'Dragon Red Pearl', 'Magnetic Silver Metallic', 'Midnight Black Pearl', 'Titan Gray Metallic'];
        }

        if ($normalizedBrand === 'SUZUKI') {
            if (str_contains($normalizedModel, 'CARRY')) {
                return ['Superior White'];
            }
            if (str_contains($normalizedModel, 'JIMNY')) {
                return ['Bluish Black Pearl', 'Celestial Blue Pearl', 'Chiffon Ivory Metallic', 'Jungle Green', 'Kinetic Yellow', 'Sizzling Red Metallic'];
            }
            if (str_contains($normalizedModel, 'S-PRESSO')) {
                return ['Fire Red', 'Granite Gray', 'Silky Silver', 'Sizzling Red', 'Starry Blue Pearl', 'White'];
            }

            return ['Arctic White Pearl', 'Brave Khaki Pearl', 'Cool Black', 'Magma Gray Metallic', 'Silky Silver Metallic', 'Snow White Pearl'];
        }

        if ($normalizedBrand === 'KIA') {
            return ['Aurora Black Pearl', 'Gravity Gray', 'Pewter Olive', 'Runway Red', 'Snow White Pearl', 'Sparkling Silver'];
        }

        if ($normalizedBrand === 'GEELY') {
            return ['Crystal White', 'Flame Red', 'Jade Green', 'Space Gray', 'Tech Silver'];
        }

        if ($normalizedBrand === 'CHANGAN') {
            return ['Atomic Gray', 'Crystal White', 'Flame Red', 'Nebula Silver', 'Obsidian Black'];
        }

        if ($normalizedBrand === 'JETOUR') {
            return ['Glacier White', 'Hematite Black', 'Ocean Blue', 'Phantom Gray', 'Silver Snow'];
        }

        if ($normalizedBrand === 'OMODA & JAECOO') {
            return ['Aviation Silver', 'Bloodstone Red', 'Carbon Crystal Black', 'Khaki White', 'Olive Gray', 'Phantom Gray'];
        }

        return ['Black', 'Gray', 'Pearl White', 'Red', 'Silver', 'White'];
    }

    /**
     * Build the brand-to-models map with available colors from catalog and database models.
     *
     * @param  iterable<string>  $brands
     * @return array<string, list<array{name: string, colors: list<array{name: string}>}>>
     */
    public static function modelsByBrand(
        iterable $brands = [],
        ?string $currentBrand = null,
        ?string $currentModel = null,
        ?string $currentColor = null,
    ): array {
        $grouped = [];
        foreach ($brands as $brand) {
            $normalizedBrand = self::normalize($brand);
            if ($normalizedBrand !== '' && ! isset($grouped[$normalizedBrand])) {
                $grouped[$normalizedBrand] = [];
            }
        }

        $feeRows = ModelFeeReference::query()->select(['brand', 'model'])->distinct()->get();
        if ($feeRows->isNotEmpty()) {
            foreach ($feeRows as $row) {
                $model = trim((string) $row->model);
                if ($model === '') {
                    continue;
                }
                foreach (self::splitIndependent($row->brand) as $brand) {
                    $grouped[$brand][$model] = true;
                }
            }
        }

        foreach (self::DEFAULT_MODELS as $brand => $models) {
            $normalizedBrand = self::normalize($brand);
            if (empty($grouped[$normalizedBrand])) {
                $grouped[$normalizedBrand] = array_fill_keys($models, true);
            }
        }

        $recordColors = [];
        foreach (LtoRecord::query()->select(['brand', 'model', 'color'])->whereNotNull('brand')->whereNotNull('model')->distinct()->get() as $row) {
            $model = trim((string) $row->model);
            $color = trim((string) ($row->color ?? ''));
            if ($model === '' || $color === '') {
                continue;
            }
            foreach (self::splitIndependent($row->brand) as $brand) {
                if (isset($grouped[$brand][$model])) {
                    $recordColors[$brand][$model][$color] = true;
                }
            }
        }

        $normalizedCurrentBrand = self::normalize($currentBrand);
        $trimmedCurrentModel = trim((string) $currentModel);
        $trimmedCurrentColor = trim((string) $currentColor);
        if ($normalizedCurrentBrand !== '' && $trimmedCurrentModel !== '') {
            $grouped[$normalizedCurrentBrand][$trimmedCurrentModel] = true;
            if ($trimmedCurrentColor !== '') {
                $recordColors[$normalizedCurrentBrand][$trimmedCurrentModel][$trimmedCurrentColor] = true;
            }
        }

        $catalog = [];
        foreach ($grouped as $brand => $modelSet) {
            $models = array_keys($modelSet);
            natcasesort($models);
            $catalog[$brand] = array_values(array_map(function (string $model) use ($brand, $recordColors) {
                $colorSet = array_fill_keys(self::colorsForModel($brand, $model), true);
                foreach (array_keys($recordColors[$brand][$model] ?? []) as $extraColor) {
                    $colorSet[$extraColor] = true;
                }
                $colors = array_keys($colorSet);
                natcasesort($colors);

                return [
                    'name' => $model,
                    'colors' => array_values(array_map(fn (string $color) => [
                        'name' => $color,
                    ], $colors)),
                ];
            }, $models));
        }

        ksort($catalog);

        return $catalog;
    }
}
