<?php

namespace App\Services;

use App\Models\AreaFeeRate;
use App\Models\ExcludedFeeModel;
use App\Models\FeeModelAlias;
use App\Models\FeePayee;
use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\ScopedFeeRate;
use App\Support\VehicleBranches;
use App\Support\VehicleBrands;
use Illuminate\Container\Container;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use WeakMap;

class RfpRates
{
    public const SOURCE_NOTE = 'Vehicle LTO and convenience fees: Frebies Costing (All Brands) 2026 (lto).xlsx. PNP and MISC use area, brand and branch presets. Service fees are entered by LTO Staff or Supervisors when preparing a registration request.';

    public const FEE_FIELDS = ['lto_fee', 'pnp_fee', 'misc_fee', 'pnp_sop', 'lto_sop', 'convenience_fee', 'service_fee'];

    private static ?WeakMap $cache = null;

    private static bool $syncingModelRefs = false;

    public static function feeTotal(array $fees): float
    {
        return array_sum(array_map(fn ($field) => (int) round((float) ($fees[$field] ?? 0) * 100), self::FEE_FIELDS)) / 100.0;
    }

    private const LEGACY_STATIC_AREA_LTO_FEES = [300.0, 400.0, 450.0, 500.0, 550.0, 600.0, 650.0, 700.0, 1300.0];

    public static function flushCache(): void
    {
        self::$cache = null;
    }

    public static function isSyncingModelRefs(): bool
    {
        return self::$syncingModelRefs;
    }

    public static function invalidateModelFeeSyncCache(): void
    {
        if (self::$syncingModelRefs) {
            return;
        }
        $container = Container::getInstance();
        if ($container->bound('cache')) {
            try {
                Cache::forget(self::syncCacheKey());
            } catch (\Throwable) {
            }
        }
    }

    private static function syncCacheKey(): string
    {
        $container = Container::getInstance();
        $conn = $container->bound('db') ? $container->make('db')->connection() : null;
        $sig = $conn ? $conn->getName().'|'.$conn->getDatabaseName() : 'default';

        return 'glps:model-fee-refs-synced:'.sha1($sig);
    }

    private static function store(): \ArrayObject
    {
        $container = Container::getInstance();
        self::$cache ??= new WeakMap();
        if (! isset(self::$cache[$container])) {
            self::$cache[$container] = new \ArrayObject([
                'tables' => [],
                'all' => null,
                'scoped_rows' => null,
                'fee_payees' => null,
            ]);
        }

        return self::$cache[$container];
    }

    public static function tableExists(string $table): bool
    {
        $container = Container::getInstance();
        if (! $container->bound('db')) {
            return false;
        }

        $conn = $container->make('db')->connection();
        $cacheKey = $conn->getName().'|'.$table;
        $store = self::store();
        if (array_key_exists($cacheKey, $store['tables'])) {
            return $store['tables'][$cacheKey];
        }

        return $store['tables'][$cacheKey] = $conn->getSchemaBuilder()->hasTable($table);
    }

    private static function hasTable(string $table): bool
    {
        return self::tableExists($table);
    }

    private static function scopedRows(): Collection
    {
        $store = self::store();
        if ($store['scoped_rows'] !== null) {
            return $store['scoped_rows'];
        }
        if (! self::hasTable('scoped_fee_rates')) {
            return $store['scoped_rows'] = collect();
        }

        return $store['scoped_rows'] = ScopedFeeRate::query()
            ->orderBy('area')
            ->orderBy('brand')
            ->get();
    }

    public static function allFeePayees(): Collection
    {
        $store = self::store();
        if ($store['fee_payees'] !== null) {
            return $store['fee_payees'];
        }
        if (! self::hasTable('fee_payees')) {
            return $store['fee_payees'] = collect();
        }

        return $store['fee_payees'] = FeePayee::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /** @return array<string, array<string, int|float|string>> */
    public static function all(): array
    {
        $store = self::store();
        if ($store['all'] !== null) {
            return $store['all'];
        }

        $rates = self::defaultRates();
        if (! self::hasTable('area_fee_rates')) {
            return $store['all'] = $rates;
        }

        foreach (AreaFeeRate::query()->get() as $stored) {
            $area = self::canonicalArea($stored->area);
            if ($area === '') {
                continue;
            }
            if (! isset($rates[$area])) {
                $rates[$area] = [
                    'area' => $area,
                    'average_sales' => 0,
                    'lto_fee' => 0.00,
                    'pnp_fee' => (float) $stored->pnp_fee,
                    'misc_fee' => (float) $stored->misc_fee,
                    'pnp_sop' => isset($stored->pnp_sop) ? (float) $stored->pnp_sop : 0.00,
                    'lto_sop' => isset($stored->lto_sop) ? (float) $stored->lto_sop : 0.00,
                    'remarks' => '',
                    'payee' => 'LTO '.$area.' Department',
                    'liaison' => '',
                    'payment_channel' => 'LTO Cashier (over the counter)',
                    'lto_convenience_fee' => isset($stored->lto_convenience_fee) ? (float) $stored->lto_convenience_fee : 60.00,
                    'third_party_pnp_fee' => 0.00,
                    'convenience_fee' => isset($stored->convenience_fee) ? (float) $stored->convenience_fee : 60.00,
                    'service_fee' => isset($stored->service_fee) ? (float) $stored->service_fee : 0.00,
                ];
                $rates[$area]['total'] = self::total($rates[$area]);

                continue;
            }
            $rates[$area]['lto_fee'] = 0.00;
            foreach (['pnp_fee', 'misc_fee'] as $field) {
                $rates[$area][$field] = (float) $stored->{$field};
            }
            $rates[$area]['pnp_sop'] = isset($stored->pnp_sop) ? (float) $stored->pnp_sop : 0.00;
            $rates[$area]['lto_sop'] = isset($stored->lto_sop) ? (float) $stored->lto_sop : 0.00;
            $rates[$area]['lto_convenience_fee'] = isset($stored->lto_convenience_fee) ? (float) $stored->lto_convenience_fee : 0.00;
            $rates[$area]['third_party_pnp_fee'] = 0.00;
            $rates[$area]['convenience_fee'] = isset($stored->convenience_fee) ? (float) $stored->convenience_fee : 60.00;
            $rates[$area]['service_fee'] = isset($stored->service_fee) ? (float) $stored->service_fee : 0.00;
            $rates[$area]['total'] = self::total($rates[$area]);
        }

        return $store['all'] = $rates;
    }

    /** Regional metadata and base PNP/MISC presets, without a database dependency. */
    public static function defaultRates(): array
    {
        $cashier = 'LTO Cashier (over the counter)';

        $rows = [
            'NCR' => [849, 0.00, 200.00, 150.00, 150.00, 450.00, '450 per unit c/o Liason (not a regular employee)', 'LTO NCR Department', 'AUGUSTO CEASAR CRUZ', $cashier.' & UNIONBANK'],
            'SOUTH LUZON' => [353, 0.00, 200.00, 0.00, 150.00, 600.00, '', 'LTO SOUTH LUZON Department', 'YSMAEL GUERRERO', $cashier],
            'NORTH LUZON' => [114, 0.00, 200.00, 0.00, 200.00, 500.00, '', 'LTO NORTH LUZON Department', 'RICHARD AYSON', $cashier],
            'PALAWAN' => [14, 0.00, 200.00, 200.00, 500.00, 1300.00, '200 - Misc (Gas allowance)', 'LTO PALAWAN Department', 'IVY GRACE BALERITE', 'GCASH'],
            'NEGROS' => [92, 0.00, 200.00, 0.00, 400.00, 400.00, '', 'LTO NEGROS Department', 'EDMUND JABINIGAY', $cashier.' & UNIONBANK'],
            'ISABELA' => [26, 0.00, 200.00, 0.00, 150.00, 700.00, 'PNP c/o NCR', 'LTO ISABELA Department', 'ROLANDO MAUR', 'UNIONBANK'],
            'CAGAYAN DE ORO' => [102, 0.00, 200.00, 0.00, 400.00, 550.00, '', 'LTO CAGAYAN DE ORO Department', 'NOEL SADAGNOT', $cashier],
            'DAVAO' => [321, 0.00, 200.00, 150.00, 200.00, 650.00, '150 per unit c/o LTO Team Funds', 'LTO DAVAO Department', 'BRIAN REMONDE', $cashier],
            'CEBU' => [330, 0.00, 200.00, 280.00, 220.00, 300.00, '280 per unit c/o LTO Team Funds', 'LTO CEBU Department', 'JUN RAMOS', $cashier],
            'CAMARINES SUR' => [143, 0.00, 200.00, 0.00, 500.00, 300.00, '', 'LTO CAMARINES SUR Department', 'MARIA ANGELA LUZ', $cashier.' & UNIONBANK'],
        ];

        $defaultServiceFees = [
            'NCR' => 1399.00,
            'NORTH LUZON' => 1499.00,
        ];

        $rates = [];
        foreach ($rows as $area => $row) {
            $rates[$area] = array_combine(
                ['area', 'average_sales', 'lto_fee', 'pnp_fee', 'misc_fee', 'pnp_sop', 'lto_sop', 'remarks', 'payee', 'liaison', 'payment_channel'],
                [$area, ...$row],
            );
            $rates[$area]['lto_convenience_fee'] = 60.00;
            $rates[$area]['third_party_pnp_fee'] = 0.00;
            $rates[$area]['convenience_fee'] = 60.00;
            $rates[$area]['service_fee'] = $defaultServiceFees[$area] ?? 0.00;
            $rates[$area]['total'] = self::total($rates[$area]);
        }

        return $rates;
    }

    public static function canonicalArea(string $area): string
    {
        $area = strtoupper(trim(preg_replace('/\s+/', ' ', $area)));

        return match ($area) {
            'SL' => 'SOUTH LUZON',
            'NL' => 'NORTH LUZON',
            'PAL' => 'PALAWAN',
            'NEG' => 'NEGROS',
            'ISA', 'SAB', 'SABELA' => 'ISABELA',
            'CDO' => 'CAGAYAN DE ORO',
            'DVO' => 'DAVAO',
            'CEB' => 'CEBU',
            'CAM', 'CAM SUR', 'CAMSUR' => 'CAMARINES SUR',
            default => $area,
        };
    }

    public static function workbookAreaLabel(string $area): string
    {
        $canonical = self::canonicalArea($area);

        return $canonical === 'CAMARINES SUR' ? 'CAMSUR' : $canonical;
    }

    public static function forArea(string $area): array
    {
        $canonical = self::canonicalArea($area);

        return self::all()[$canonical]
            ?? throw new InvalidArgumentException('No RFP rate schedule is configured for area: '.$area);
    }

    /** Area + Brand presets take precedence over the area default. */
    public static function presetFor(string $area, ?string $brand = null, ?string $branch = null): array
    {
        $canonicalArea = self::canonicalArea($area);
        $rate = self::forArea($canonicalArea);
        $brand = VehicleBrands::normalize($brand);
        if ($brand !== '') {
            $matching = self::scopedRows()->filter(
                fn (ScopedFeeRate $row): bool => $row->area === $canonicalArea && $row->brand === $brand
            );
            $preset = null;
            if (filled($branch)) {
                $trimmedBranch = trim((string) $branch);
                $preset = $matching->first(fn (ScopedFeeRate $row): bool => $row->branch === $trimmedBranch);
            }
            $preset ??= $matching->first(fn (ScopedFeeRate $row): bool => $row->branch === '');
            if ($preset) {
                $rate['pnp_fee'] = (float) $preset->pnp_fee;
                $rate['misc_fee'] = (float) $preset->misc_fee;
                $rate['pnp_sop'] = isset($preset->pnp_sop) ? (float) $preset->pnp_sop : 0.00;
                $rate['lto_sop'] = isset($preset->lto_sop) ? (float) $preset->lto_sop : 0.00;
                if (isset($preset->lto_convenience_fee)) {
                    $rate['lto_convenience_fee'] = (float) $preset->lto_convenience_fee;
                }
                $rate['third_party_pnp_fee'] = 0.00;
                if (isset($preset->service_fee)) {
                    $rate['service_fee'] = (float) $preset->service_fee;
                }
                if (isset($preset->convenience_fee)) {
                    $rate['convenience_fee'] = (float) $preset->convenience_fee;
                }
                if (filled($preset->lto_payee)) {
                    $rate['lto_payee'] = trim((string) $preset->lto_payee);
                }
                if (filled($preset->third_party_payee)) {
                    $rate['third_party_payee'] = trim((string) $preset->third_party_payee);
                }
                $rate['total'] = self::total($rate);
            }
        }

        return $rate;
    }

    public static function scopedPresets(): array
    {
        return self::scopedRows()
            ->filter(fn (ScopedFeeRate $row): bool => $row->branch === '')
            ->values()
            ->map(fn (ScopedFeeRate $row): array => [
                'area' => $row->area,
                'brand' => $row->brand,
                'branch' => $row->branch,
                'pnp_fee' => $row->pnp_fee,
                'misc_fee' => $row->misc_fee,
                'pnp_sop' => $row->pnp_sop,
                'lto_sop' => $row->lto_sop,
                'lto_convenience_fee' => $row->lto_convenience_fee,
                'third_party_pnp_fee' => $row->third_party_pnp_fee,
                'service_fee' => $row->service_fee,
                'convenience_fee' => $row->convenience_fee,
                'lto_payee' => $row->lto_payee,
                'third_party_payee' => $row->third_party_payee,
            ])
            ->all();
    }

    /** @return array<string, string> */
    public static function defaultLtoPayeesByArea(): array
    {
        return [
            'NCR' => 'AUGUSTO CEASAR CRUZ',
            'SOUTH LUZON' => 'YSMAEL GUERRERO',
            'NORTH LUZON' => 'RICHARD AYSON',
            'PALAWAN' => 'IVY GRACE BALERITE',
            'NEGROS' => 'EDMUND JABINIGAY',
            'ISABELA' => 'ROLANDO MAUR',
            'CAGAYAN DE ORO' => 'NOEL SADAGNOT',
            'DAVAO' => 'BRIAN REMONDE',
            'CEBU' => 'JUN RAMOS',
            'CAMARINES SUR' => 'MARIA ANGELA LUZ',
        ];
    }

    public static function ltoPayeeFor(string $area, ?string $brand = null, ?string $model = null): string
    {
        $canonicalArea = self::canonicalArea($area);
        $normalizedBrand = VehicleBrands::normalize($brand);

        if ($normalizedBrand !== '' && self::hasTable('model_fee_references')) {
            if ($model !== null && trim($model) !== '') {
                $exact = self::modelReferenceFor($normalizedBrand, $model, $canonicalArea);
                if ($exact && self::canonicalArea($exact->region) === $canonicalArea && trim((string) $exact->lto_payee) !== '') {
                    return trim((string) $exact->lto_payee);
                }
            }

            $scopedPayee = self::scopedRows()->first(
                fn (ScopedFeeRate $row): bool => $row->area === $canonicalArea && $row->brand === $normalizedBrand && $row->branch === ''
            )?->lto_payee;
            if (is_string($scopedPayee) && trim($scopedPayee) !== '') {
                return trim($scopedPayee);
            }

            $brandPayee = app(VehicleFeeCatalog::class)->referencesForBrand($normalizedBrand)
                ->first(fn (ModelFeeReference $row): bool => self::canonicalArea((string) $row->region) === $canonicalArea && trim((string) ($row->lto_payee ?? '')) !== '')
                ?->lto_payee;
            if (is_string($brandPayee) && trim($brandPayee) !== '') {
                return trim($brandPayee);
            }
        }

        $stored = self::allFeePayees()->first(
            fn (FeePayee $payee): bool => $payee->area === $canonicalArea && $payee->channel === FeePayee::CHANNEL_LTO
        )?->payee_name;
        if (is_string($stored) && trim($stored) !== '') {
            return trim($stored);
        }

        return self::defaultLtoPayeesByArea()[$canonicalArea] ?? 'AUGUSTO CEASAR CRUZ';
    }

    public static function thirdPartyPayeeFor(string $area, ?string $brand = null, ?string $model = null): string
    {
        $canonicalArea = self::canonicalArea($area);
        $normalizedBrand = VehicleBrands::normalize($brand);

        if ($normalizedBrand !== '' && self::hasTable('model_fee_references')) {
            if ($model !== null && trim($model) !== '') {
                $exact = self::modelReferenceFor($normalizedBrand, $model, $canonicalArea);
                if ($exact && self::canonicalArea($exact->region) === $canonicalArea && trim((string) $exact->third_party_payee) !== '') {
                    return trim((string) $exact->third_party_payee);
                }
            }

            $scopedPayee = self::scopedRows()->first(
                fn (ScopedFeeRate $row): bool => $row->area === $canonicalArea && $row->brand === $normalizedBrand && $row->branch === ''
            )?->third_party_payee;
            if (is_string($scopedPayee) && trim($scopedPayee) !== '') {
                return trim($scopedPayee);
            }

            $brandPayee = app(VehicleFeeCatalog::class)->referencesForBrand($normalizedBrand)
                ->first(fn (ModelFeeReference $row): bool => self::canonicalArea((string) $row->region) === $canonicalArea && trim((string) ($row->third_party_payee ?? '')) !== '')
                ?->third_party_payee;
            if (is_string($brandPayee) && trim($brandPayee) !== '') {
                return trim($brandPayee);
            }
        }

        $tpPayees = self::allFeePayees()->filter(fn (FeePayee $payee): bool => $payee->channel === FeePayee::CHANNEL_THIRD_PARTY);
        $stored = $tpPayees->first(fn (FeePayee $payee): bool => $payee->area === $canonicalArea)?->payee_name;
        if (is_string($stored) && trim($stored) !== '') {
            return trim($stored);
        }

        $anyStored = $tpPayees->first()?->payee_name;
        if (is_string($anyStored) && trim($anyStored) !== '') {
            return trim($anyStored);
        }

        $anyRef = app(VehicleFeeCatalog::class)->allPayeeRows()
            ->first(fn (ModelFeeReference $row): bool => trim((string) ($row->third_party_payee ?? '')) !== '')
            ?->third_party_payee;
        if (is_string($anyRef) && trim($anyRef) !== '') {
            return trim($anyRef);
        }

        return 'REHISTRO PH';
    }

    /** @return array<int, string> */
    public static function thirdPartyPayees(string $area = '', ?string $brand = null): array
    {
        $canonicalArea = $area !== '' ? self::canonicalArea($area) : '';
        $normalizedBrand = VehicleBrands::normalize($brand);
        $names = [];

        $tpPayees = self::allFeePayees()->filter(fn (FeePayee $payee): bool => $payee->channel === FeePayee::CHANNEL_THIRD_PARTY);
        if ($canonicalArea !== '') {
            foreach ($tpPayees->where('area', $canonicalArea) as $payee) {
                $names[] = $payee->payee_name;
            }
        }
        foreach ($tpPayees as $payee) {
            $names[] = $payee->payee_name;
        }

        foreach (self::scopedRows() as $scoped) {
            if ($scoped->branch !== '' || trim((string) ($scoped->third_party_payee ?? '')) === '') {
                continue;
            }
            if ($canonicalArea !== '' && $scoped->area !== $canonicalArea) {
                continue;
            }
            if ($normalizedBrand !== '' && $scoped->brand !== $normalizedBrand) {
                continue;
            }
            $names[] = $scoped->third_party_payee;
        }

        $refRows = $normalizedBrand !== ''
            ? app(VehicleFeeCatalog::class)->referencesForBrand($normalizedBrand)
            : app(VehicleFeeCatalog::class)->allPayeeRows();
        foreach ($refRows as $ref) {
            if (trim((string) ($ref->third_party_payee ?? '')) === '') {
                continue;
            }
            if ($canonicalArea !== '' && self::canonicalArea((string) $ref->region) !== $canonicalArea) {
                continue;
            }
            $names[] = $ref->third_party_payee;
        }

        if (empty($names)) {
            $names = ['REHISTRO PH'];
        }

        $ltoForArea = $canonicalArea !== '' ? self::ltoPayeeFor($canonicalArea, $normalizedBrand ?: null) : '';
        $deduped = [];
        $seen = [];
        foreach ($names as $name) {
            $clean = trim(preg_replace('/\s+/', ' ', (string) $name));
            if ($clean === '' || strcasecmp($clean, 'N/A') === 0) {
                continue;
            }
            if ($ltoForArea !== '' && strcasecmp($clean, $ltoForArea) === 0 && strcasecmp($clean, 'REHISTRO PH') !== 0) {
                continue;
            }
            $upper = strtoupper($clean);
            if (! isset($seen[$upper])) {
                $seen[$upper] = true;
                $deduped[] = $clean;
            }
        }

        return $deduped;
    }

    public static function isThirdPartyPayee(?string $payee, string $area = '', ?string $brand = null): bool
    {
        $clean = trim(preg_replace('/\s+/', ' ', (string) $payee));
        if ($clean === '') {
            return false;
        }
        if (strcasecmp($clean, 'REHISTRO PH') === 0) {
            return true;
        }

        foreach (self::thirdPartyPayees($area, $brand) as $thirdParty) {
            if (strcasecmp($thirdParty, $clean) === 0) {
                return true;
            }
        }

        return false;
    }

    public static function processingChannelForPayee(?string $payee, string $area = '', ?string $brand = null): string
    {
        return self::isThirdPartyPayee($payee, $area, $brand) ? 'Rehistro PH' : 'Gateway Liason';
    }

    /** @return array<int, string> */
    public static function composerPayees(string $area = '', ?string $brand = null): array
    {
        $canonicalArea = $area !== '' ? self::canonicalArea($area) : '';
        $normalizedBrand = VehicleBrands::normalize($brand);
        $candidates = [];

        if ($canonicalArea !== '') {
            $candidates[] = self::ltoPayeeFor($canonicalArea, $normalizedBrand ?: null);
            $candidates[] = self::thirdPartyPayeeFor($canonicalArea, $normalizedBrand ?: null);
        }

        $allPayees = self::allFeePayees();
        if ($canonicalArea !== '') {
            foreach ($allPayees->where('area', $canonicalArea) as $payee) {
                $candidates[] = $payee->payee_name;
            }
        }
        foreach ($allPayees as $payee) {
            $candidates[] = $payee->payee_name;
        }

        $refRows = $normalizedBrand !== ''
            ? app(VehicleFeeCatalog::class)->referencesForBrand($normalizedBrand)
            : app(VehicleFeeCatalog::class)->allPayeeRows();
        foreach ($refRows as $refRow) {
            if ($canonicalArea !== '' && self::canonicalArea((string) $refRow->region) !== $canonicalArea) {
                continue;
            }
            if (trim((string) $refRow->lto_payee) !== '') {
                $candidates[] = trim((string) $refRow->lto_payee);
            }
            if (trim((string) $refRow->third_party_payee) !== '') {
                $candidates[] = trim((string) $refRow->third_party_payee);
            }
        }

        foreach (self::scopedRows() as $scopedRow) {
            if ($scopedRow->branch !== '') {
                continue;
            }
            if ($canonicalArea !== '' && $scopedRow->area !== $canonicalArea) {
                continue;
            }
            if ($normalizedBrand !== '' && $scopedRow->brand !== $normalizedBrand) {
                continue;
            }
            if (trim((string) $scopedRow->lto_payee) !== '') {
                $candidates[] = trim((string) $scopedRow->lto_payee);
            }
            if (trim((string) $scopedRow->third_party_payee) !== '') {
                $candidates[] = trim((string) $scopedRow->third_party_payee);
            }
        }

        $candidates = array_merge($candidates, self::liaisonPayees());

        $result = [];
        $seen = [];
        $hasOthers = false;
        foreach ($candidates as $candidate) {
            $clean = trim(preg_replace('/\s+/', ' ', (string) $candidate));
            if ($clean === '' || strcasecmp($clean, 'N/A') === 0) {
                continue;
            }
            if (strcasecmp($clean, 'Others') === 0) {
                $hasOthers = true;
                continue;
            }
            $upper = strtoupper($clean);
            if (! isset($seen[$upper])) {
                $seen[$upper] = true;
                $result[] = $clean;
            }
        }

        if ($hasOthers) {
            $result[] = 'Others';
        }

        return $result;
    }

    /** @return array<int, string> */
    public static function composerPayeesForArea(string $area, ?string $brand = null): array
    {
        $canonicalArea = self::canonicalArea($area);
        if (! array_key_exists($canonicalArea, self::all())) {
            return ['Others'];
        }

        $normalizedBrand = VehicleBrands::normalize($brand);
        $candidates = [
            self::ltoPayeeFor($canonicalArea, $normalizedBrand ?: null),
            self::thirdPartyPayeeFor($canonicalArea, $normalizedBrand ?: null),
        ];

        foreach (self::allFeePayees()->where('area', $canonicalArea) as $payee) {
            $candidates[] = $payee->payee_name;
        }

        $refRows = $normalizedBrand !== ''
            ? app(VehicleFeeCatalog::class)->referencesForBrand($normalizedBrand)
            : app(VehicleFeeCatalog::class)->allPayeeRows();
        foreach ($refRows as $refRow) {
            if (self::canonicalArea((string) $refRow->region) !== $canonicalArea) {
                continue;
            }
            $candidates[] = $refRow->lto_payee;
            $candidates[] = $refRow->third_party_payee;
        }

        foreach (self::scopedRows() as $scopedRow) {
            if ($scopedRow->area !== $canonicalArea || $scopedRow->branch !== '') {
                continue;
            }
            if ($normalizedBrand !== '' && $scopedRow->brand !== $normalizedBrand) {
                continue;
            }
            $candidates[] = $scopedRow->lto_payee;
            $candidates[] = $scopedRow->third_party_payee;
        }

        $result = [];
        $seen = [];
        foreach ([...$candidates, 'Others'] as $candidate) {
            $clean = trim(preg_replace('/\s+/', ' ', (string) $candidate));
            if ($clean === '' || strcasecmp($clean, 'N/A') === 0) {
                continue;
            }
            $key = strtoupper($clean);
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $result[] = $clean;
            }
        }

        return $result;
    }

    public static function payees(string $area = ''): array
    {
        $canonical = $area !== '' ? self::canonicalArea($area) : '';
        $payees = array_map(fn ($rate) => $rate['payee'], self::all());
        $payees = array_merge($payees, self::composerPayees($canonical));
        if ($canonical !== '') {
            $payees[] = 'LTO '.$canonical.' Department';
        }

        $result = [];
        $seen = [];
        foreach ($payees as $payee) {
            $clean = trim(preg_replace('/\s+/', ' ', (string) $payee));
            if ($clean === '') {
                continue;
            }
            $upper = strtoupper($clean);
            if (! isset($seen[$upper])) {
                $seen[$upper] = true;
                $result[] = $clean;
            }
        }

        return $result;
    }

    public static function liaisonPayees(): array
    {
        return array_values(array_unique([
            ...config('registration-documents.gateway_liaisons', []),
            'REHISTRO PH',
        ]));
    }

    public static function canonicalPayee(?string $payee, string $area = ''): ?string
    {
        if ($payee === null) {
            return null;
        }

        $clean = trim(preg_replace('/\s+/', ' ', $payee));
        if ($clean === '') {
            return $clean;
        }

        $payees = self::payees($area);
        foreach ($payees as $validPayee) {
            if (strcasecmp($validPayee, $clean) === 0) {
                return $validPayee;
            }
        }

        try {
            $canonicalArea = self::canonicalArea($clean);
            $departmentPayee = 'LTO '.$canonicalArea.' Department';
            foreach ($payees as $validPayee) {
                if (strcasecmp($validPayee, $departmentPayee) === 0) {
                    return $validPayee;
                }
            }
        } catch (\Throwable) {
        }

        return $clean;
    }

    public static function brandCode(string $brand): string
    {
        return ucfirst(strtolower(substr(trim($brand), 0, 3)));
    }

    public static function areaCode(string $area): string
    {
        $canonical = self::canonicalArea($area);

        return match ($canonical) {
            'NCR' => 'NCR',
            'SOUTH LUZON' => 'SL',
            'NORTH LUZON' => 'NL',
            'PALAWAN' => 'PAL',
            'NEGROS' => 'NEG',
            'ISABELA' => 'ISA',
            'CAGAYAN DE ORO' => 'CDO',
            'DAVAO' => 'DVO',
            'CEBU' => 'CEB',
            'CAMARINES SUR' => 'CAM',
            default => isset(self::all()[$canonical])
                ? strtoupper(substr(preg_replace('/[^A-Z0-9]/', '', $canonical) ?: 'ARE', 0, 3))
                : throw new InvalidArgumentException('No RFP area code is configured for area: '.$area),
        };
    }

    public static function amountFor(LtoRecord $record, string $type): float
    {
        return self::feeBreakdownFor($record, $type)['total'];
    }

    /** Complete In-House (LTO) and 3rd-Party fee breakdowns for a destination area schedule. */
    public static function transferAreaFeeSummary(string $area, ?LtoRecord $vehicle = null): array
    {
        self::ensureModelFeeReferences();

        $canonicalArea = self::canonicalArea($area);
        $brand = $vehicle && filled($vehicle->brand) ? VehicleBrands::normalize($vehicle->brand) : null;
        $model = $vehicle && filled($vehicle->model) ? trim((string) $vehicle->model) : null;
        $preset = self::presetFor($canonicalArea, $brand);
        $reference = ($brand !== null && $model !== null)
            ? self::modelReferenceFor($brand, $model, $canonicalArea)
            : null;
        $exactAreaRef = $reference && self::canonicalArea((string) $reference->region) === $canonicalArea
            ? $reference
            : null;

        if ($vehicle) {
            $inHouseFees = self::feesForVehicle($brand, $model, $canonicalArea, (float) $vehicle->lto_fee);
        } else {
            $inHouseFees = [
                'lto_fee' => (float) ($preset['lto_fee'] ?? 0.0),
                'pnp_fee' => (float) ($preset['pnp_fee'] ?? 0.0),
                'misc_fee' => (float) ($preset['misc_fee'] ?? 0.0),
                'pnp_sop' => (float) ($preset['pnp_sop'] ?? 0.0),
                'lto_sop' => (float) ($preset['lto_sop'] ?? 0.0),
                'convenience_fee' => (float) ($preset['lto_convenience_fee'] ?? 0.0),
                'service_fee' => 0.0,
            ];
            $inHouseFees['total'] = self::feeTotal($inHouseFees);
        }

        $ltoPayee = self::ltoPayeeFor($canonicalArea, $brand, $model);

        $providerCandidates = [];
        $primaryTp = self::thirdPartyPayeeFor($canonicalArea, $brand, $model);
        if (trim($primaryTp) !== '') {
            $providerCandidates[] = trim($primaryTp);
        }
        foreach (self::allFeePayees() as $feePayee) {
            if ($feePayee->channel === FeePayee::CHANNEL_THIRD_PARTY
                && self::canonicalArea((string) $feePayee->area) === $canonicalArea
                && trim((string) $feePayee->payee_name) !== '') {
                $providerCandidates[] = trim((string) $feePayee->payee_name);
            }
        }
        if ($exactAreaRef) {
            if (trim((string) ($exactAreaRef->third_party_payee ?? '')) !== '') {
                $providerCandidates[] = trim((string) $exactAreaRef->third_party_payee);
            }
            foreach ((array) ($exactAreaRef->third_party_schedules ?? []) as $scheduleEntry) {
                if (is_array($scheduleEntry) && trim((string) ($scheduleEntry['payee'] ?? '')) !== '') {
                    $providerCandidates[] = trim((string) $scheduleEntry['payee']);
                }
            }
        }
        foreach (self::scopedRows() as $scoped) {
            if ($scoped->branch === ''
                && $scoped->area === $canonicalArea
                && ($brand === null || $scoped->brand === $brand)
                && trim((string) ($scoped->third_party_payee ?? '')) !== '') {
                $providerCandidates[] = trim((string) $scoped->third_party_payee);
            }
        }

        $providers = [];
        $seen = [];
        foreach ($providerCandidates as $candidate) {
            $clean = trim(preg_replace('/\s+/', ' ', $candidate));
            if ($clean === '' || strcasecmp($clean, 'N/A') === 0) {
                continue;
            }
            $upper = strtoupper($clean);
            if (! isset($seen[$upper])) {
                $seen[$upper] = true;
                $providers[] = $clean;
            }
        }
        if ($providers === []) {
            $providers = ['REHISTRO PH'];
        }

        $tpReference = $exactAreaRef ?? new ModelFeeReference([
            'brand' => $brand ?? '',
            'model' => $reference?->model ?? ($model ?? ''),
            'region' => $canonicalArea,
            'lto_fee' => $inHouseFees['lto_fee'],
        ]);

        $thirdPartySchedules = [];
        foreach ($providers as $provider) {
            $schedule = ThirdPartyFeeSchedule::forReference($tpReference, $provider, $preset);
            $tpLto = (float) ($schedule['lto_fee'] ?? 0.0);
            $tpService = (float) ($schedule['service_fee'] ?? 0.0);
            $tpConv = (float) ($schedule['convenience_fee'] ?? 0.0);
            $thirdPartySchedules[] = [
                'payee' => $schedule['payee'] ?: $provider,
                'lto_fee' => $tpLto,
                'service_fee' => $tpService,
                'convenience_fee' => $tpConv,
                'total' => round($tpLto + $tpService + $tpConv, 2),
            ];
        }

        return [
            'area' => $canonicalArea,
            'brand' => $brand,
            'model' => $reference?->model ?? $model,
            'has_model_reference' => $reference !== null,
            'in_house' => [
                'payee' => $ltoPayee,
                'lto_fee' => (float) ($inHouseFees['lto_fee'] ?? 0.0),
                'pnp_fee' => (float) ($inHouseFees['pnp_fee'] ?? 0.0),
                'misc_fee' => (float) ($inHouseFees['misc_fee'] ?? 0.0),
                'pnp_sop' => (float) ($inHouseFees['pnp_sop'] ?? 0.0),
                'lto_sop' => (float) ($inHouseFees['lto_sop'] ?? 0.0),
                'convenience_fee' => (float) ($inHouseFees['convenience_fee'] ?? 0.0),
                'total' => (float) ($inHouseFees['total'] ?? 0.0),
            ],
            'third_party' => $thirdPartySchedules,
        ];
    }

    /** Zero registration fees when a pending registration vehicle is not configured in Fees. */
    public static function validatedRegistrationBreakdownFor(LtoRecord $record, string $type, ?string $processingChannel = null, ?float $serviceFee = null, ?string $payee = null, array $overrides = [], ?float $convenienceFee = null): array
    {
        if ($type === LtoRequestWorkflow::REGISTRATION
            && ! $record->hasOngoingRegistrationRfp()
            && ! app(VehicleFeeCatalog::class)->resolve($record->brand, $record->model, $record->region)) {
            return [
                'configured' => false,
                'lto_fee' => 0.0,
                'pnp_fee' => 0.0,
                'misc_fee' => 0.0,
                'pnp_sop' => 0.0,
                'lto_sop' => 0.0,
                'convenience_fee' => 0.0,
                'service_fee' => 0.0,
                'total' => 0.0,
            ];
        }

        return ['configured' => true, ...self::feeBreakdownFor($record, $type, $processingChannel, $serviceFee, $payee, $overrides, $convenienceFee)];
    }

    /** PNP/MISC match the area, brand and branch. Registration service and convenience fees are per vehicle. */
    public static function feeBreakdownFor(LtoRecord $record, string $type, ?string $processingChannel = null, ?float $serviceFee = null, ?string $payee = null, array $overrides = [], ?float $convenienceFee = null): array
    {
        if ($record->hasOngoingRegistrationRfp() && $processingChannel === null && $serviceFee === null && $convenienceFee === null) {
            $fees = [
                'lto_fee' => (float) $record->lto_fee,
                'pnp_fee' => (float) $record->pnp_fee,
                'misc_fee' => (float) $record->misc_fee,
                'pnp_sop' => (float) $record->pnp_sop,
                'lto_sop' => (float) $record->lto_sop,
                'convenience_fee' => (float) $record->convenience_fee,
                'service_fee' => (float) $record->service_fee,
            ];
            $fees['total'] = (float) ($record->total_fee ?: self::feeTotal($fees));

            return $fees;
        }

        $fees = self::feesForVehicle($record->brand, $record->model, $record->region, (float) $record->lto_fee, $record->branch);
        $area = self::canonicalArea($record->region ?: 'NCR');
        $preset = self::presetFor($area, $record->brand);
        $reference = self::modelReferenceFor($record->brand, $record->model, $area);
        $exactAreaRef = $reference && self::canonicalArea($reference->region) === $area ? $reference : null;
        $defaultServiceFee = $exactAreaRef?->use_third_party_model_fees
            ? (float) $exactAreaRef->service_fee
            : (float) ($preset['service_fee'] ?? 0.00);
        $defaultThirdPartyConvenience = $exactAreaRef?->use_third_party_model_fees
            ? (float) ($exactAreaRef->third_party_convenience_fee ?? $exactAreaRef->convenience_fee)
            : (float) ($preset['convenience_fee'] ?? 60.00);
        $keepThirdPartyPnp = false;

        if ($processingChannel === 'Rehistro PH') {
            if ($exactAreaRef?->use_third_party_model_fees && $exactAreaRef->third_party_lto_fee !== null) {
                $fees['lto_fee'] = (float) $exactAreaRef->third_party_lto_fee;
            }
            $fees['pnp_fee'] = 0.0;
            $fees['service_fee'] = $type === LtoRequestWorkflow::REGISTRATION
                ? round($serviceFee ?? ((float) $record->service_fee ?: $defaultServiceFee), 2) : 0.0;
            $fees['convenience_fee'] = $type === LtoRequestWorkflow::REGISTRATION
                ? round($convenienceFee ?? $defaultThirdPartyConvenience, 2) : 0.0;
        } elseif ($processingChannel === null) {
            $fees['service_fee'] = round($serviceFee ?? (float) $record->service_fee, 2);
        } else {
            $fees['service_fee'] = 0.0;
            if ($type === LtoRequestWorkflow::REGISTRATION && $convenienceFee !== null) {
                $fees['convenience_fee'] = round($convenienceFee, 2);
            }
        }
        $fees['total'] = self::feeTotal($fees);

        $fees = $processingChannel === null ? $fees : self::applyProcessingChannel($fees, $processingChannel, $keepThirdPartyPnp);
        if ($processingChannel === 'Rehistro PH' && $payee !== null) {
            $schedule = ThirdPartyFeeSchedule::forVehicle($record, $payee);
            $fees['lto_fee'] = $schedule['lto_fee'];
            $fees['pnp_fee'] = 0.0;
            $fees['service_fee'] = $type === LtoRequestWorkflow::REGISTRATION ? round($serviceFee ?? $schedule['service_fee'], 2) : 0.0;
            $fees['convenience_fee'] = $type === LtoRequestWorkflow::REGISTRATION ? round($convenienceFee ?? $schedule['convenience_fee'], 2) : 0.0;
        }
        if ($type === LtoRequestWorkflow::REGISTRATION && $processingChannel !== null) {
            $editable = $processingChannel === 'Rehistro PH' ? ['convenience_fee'] : [];
            foreach ($editable as $field) {
                if (isset($overrides[$field])) {
                    $fees[$field] = round((float) $overrides[$field], 2);
                }
            }
        }
        $fees['total'] = self::feeTotal($fees);

        return $fees;
    }

    public static function applyProcessingChannel(array $fees, string $processingChannel, bool $keepThirdPartyPnp = false): array
    {
        if ($processingChannel === 'Rehistro PH') {
            if (! $keepThirdPartyPnp) {
                $fees['pnp_fee'] = 0.0;
            }
            $fees['misc_fee'] = 0.0;
            $fees['pnp_sop'] = 0.0;
            $fees['lto_sop'] = 0.0;
        } else {
            $fees['service_fee'] = 0.0;
        }
        $fees['total'] = self::feeTotal($fees);

        return $fees;
    }

    public static function feesForVehicle(?string $brand, ?string $model, ?string $region = null, ?float $fallbackRecordLto = null, ?string $branch = null): array
    {
        $area = self::canonicalArea($region ?: 'NCR');
        $rate = self::presetFor($area, $brand, $branch);
        $reference = self::modelReferenceFor($brand, $model, $area);
        $exactAreaRef = $reference && self::canonicalArea($reference->region) === $area ? $reference : null;
        $source = VehicleLtoCosting::match($brand, $model);
        $fees = [
            'lto_fee' => self::ltoFeeForVehicle($brand, $model, $area, $fallbackRecordLto),
            'pnp_fee' => (float) $rate['pnp_fee'],
            'misc_fee' => (float) $rate['misc_fee'],
            'pnp_sop' => (float) ($rate['pnp_sop'] ?? 0.0),
            'lto_sop' => (float) ($rate['lto_sop'] ?? 0.0),
            'convenience_fee' => (float) ($rate['lto_convenience_fee'] ?? 0.0),
            'service_fee' => 0.0,
        ];
        if ($exactAreaRef?->has_row_pnp_misc_override) {
            $fees['pnp_fee'] = (float) $exactAreaRef->pnp_fee;
            $fees['misc_fee'] = (float) $exactAreaRef->misc_fee;
        }
        if ($exactAreaRef?->use_sop_model_fees) {
            $fees['pnp_sop'] = (float) $exactAreaRef->pnp_sop;
            $fees['lto_sop'] = (float) $exactAreaRef->lto_sop;
        } elseif ($reference?->use_sop_model_fees && $fees['pnp_sop'] == 0.0 && $fees['lto_sop'] == 0.0) {
            $fees['pnp_sop'] = (float) $reference->pnp_sop;
            $fees['lto_sop'] = (float) $reference->lto_sop;
        }
        if ($exactAreaRef && $exactAreaRef->use_model_fees) {
            if ($exactAreaRef->lto_convenience_fee !== null && ((float) $exactAreaRef->lto_convenience_fee > 0 || (float) ($exactAreaRef->convenience_fee ?? 0) === 0.0)) {
                $fees['convenience_fee'] = (float) $exactAreaRef->lto_convenience_fee;
            }
        } elseif ($exactAreaRef && $exactAreaRef->lto_convenience_fee !== null && (float) $exactAreaRef->lto_convenience_fee > 0 && (float) ($rate['lto_convenience_fee'] ?? 0.0) === 0.0) {
            $fees['convenience_fee'] = (float) $exactAreaRef->lto_convenience_fee;
        } elseif ($reference?->use_model_fees) {
            $fees['lto_fee'] = (float) $reference->lto_fee;
            if ($reference->lto_convenience_fee !== null && ((float) $reference->lto_convenience_fee > 0 || (float) ($reference->convenience_fee ?? 0) === 0.0)) {
                $fees['convenience_fee'] = (float) $reference->lto_convenience_fee;
            }
        } elseif (! $reference && $source && $source['lto_fee'] !== null) {
            $fees['convenience_fee'] = (float) ($rate['lto_convenience_fee'] ?? VehicleLtoCosting::values($source, $area)['convenience_fee']);
        }

        return [...$fees, 'total' => self::feeTotal($fees)];
    }

    private static function modelReferenceFor(?string $brand, ?string $model, ?string $region = null): ?ModelFeeReference
    {
        return app(VehicleFeeCatalog::class)->resolve($brand, $model, $region);
    }

    public static function ltoFeeForVehicle(?string $brand, ?string $model, ?string $region = null, ?float $fallbackRecordLto = null): float
    {
        $reference = self::modelReferenceFor($brand, $model, $region);
        if ($reference) {
            return round((float) $reference->lto_fee, 2);
        }
        $source = VehicleLtoCosting::match($brand, $model);
        if ($source !== null && $source['lto_fee'] !== null) {
            return $source['lto_fee'];
        }

        if ($fallbackRecordLto !== null && $fallbackRecordLto > 0 && ! in_array(round($fallbackRecordLto, 2), self::LEGACY_STATIC_AREA_LTO_FEES, true)) {
            return round((float) $fallbackRecordLto, 2);
        }

        return self::defaultModelLtoFee(VehicleBrands::normalize($brand), (string) $model);
    }

    public static function defaultModelLtoFee(string $brand, string $model): float
    {
        $workbookFee = VehicleLtoCosting::fee($brand, $model);
        if ($workbookFee !== null) {
            return $workbookFee;
        }

        $upper = strtoupper(trim($model));
        $upperBrand = strtoupper(trim($brand));

        if ($upperBrand === 'MERCEDES-BENZ' || str_contains($upper, 'MERCEDES-BENZ') || str_contains($upper, 'CIVIC') || str_contains($upper, 'MG5 1.5L AT CORE')) {
            return 11817.18;
        }
        if (str_contains($upper, 'PATROL') || str_contains($upper, 'OUTLANDER PHEV') || str_contains($upper, 'EV6') || str_contains($upper, 'RX9')) {
            return 9022.00;
        }
        if (str_contains($upper, 'MONTERO') || str_contains($upper, 'TERRA') || str_contains($upper, 'MGZS') || str_contains($upper, 'MG ZS') || str_contains($upper, 'MG HS') || str_contains($upper, 'MG 4') || str_contains($upper, 'CARNIVAL') || str_contains($upper, 'SORENTO') || str_contains($upper, 'UNI-K') || str_contains($upper, 'JETOUR T2')) {
            return 8057.18;
        }
        if (str_contains($upper, 'VERSA VAN')) {
            return 7857.18;
        }
        if (str_contains($upper, 'STARIA')) {
            return 7737.18;
        }
        if (str_contains($upper, 'G50')) {
            return 7618.18;
        }
        if (str_contains($upper, 'TRITON') || str_contains($upper, 'NAVARA') || str_contains($upper, 'H-100') || str_contains($upper, 'HUNTER') || str_contains($upper, 'URVAN') || str_contains($upper, 'TRQ')) {
            return 7497.18;
        }
        if (str_contains($upper, 'DESTINATOR') || str_contains($upper, 'XFORCE') || str_contains($upper, 'KICKS') || str_contains($upper, 'BR-V') || str_contains($upper, 'CR-V') || str_contains($upper, 'HR-V') || str_contains($upper, 'VENUE') || str_contains($upper, 'TUCSON') || str_contains($upper, 'OKAVANGO') || str_contains($upper, 'X70') || str_contains($upper, 'JIMNY') || str_contains($upper, 'UNI-T') || str_contains($upper, 'JAECOO') || str_contains($upper, 'OMODA E5') || str_contains($upper, 'Q05')) {
            return 7917.18;
        }
        if (str_contains($upper, 'MIRAGE') || str_contains($upper, 'CITY') || str_contains($upper, 'BRIO') || str_contains($upper, 'S-PRESSO') || str_contains($upper, 'DZIRE') || str_contains($upper, 'SOLUTO') || str_contains($upper, 'ALSVIN') || str_contains($upper, 'EMGRAND') || str_contains($upper, 'GX3') || str_contains($upper, 'MG 3') || str_contains($upper, 'MG 5') || str_contains($upper, 'MG5') || str_contains($upper, 'MG GT') || str_contains($upper, 'ICE CREAM')) {
            return 5817.18;
        }

        return 7017.18;
    }

    public static function ensureModelFeeReferences(bool $force = false): void
    {
        if (! self::hasTable('model_fee_references')) {
            return;
        }

        $container = Container::getInstance();
        $syncKey = self::syncCacheKey();
        if (! $force && $container->bound('cache')) {
            try {
                if (Cache::has($syncKey)) {
                    return;
                }
            } catch (\Throwable) {
            }
        }

        self::$syncingModelRefs = true;
        try {
            $hasCustomColumn = $container->make('db')->connection()->getSchemaBuilder()->hasColumn('model_fee_references', 'is_custom_imported');

            $aliasedByBrand = [];
            if (self::hasTable('fee_model_aliases')) {
                foreach (FeeModelAlias::query()->get(['brand', 'model']) as $alias) {
                    $aliasBrand = strtoupper(trim(VehicleBrands::normalize((string) $alias->brand)));
                    $aliasModel = strtoupper(trim((string) $alias->model));
                    if ($aliasBrand !== '' && $aliasModel !== '') {
                        $aliasedByBrand[$aliasBrand][$aliasModel] = true;
                    }
                }
            }

            $excludedUpper = array_fill_keys(array_map('strtoupper', VehicleBrands::EXCLUDED), true);
            $optionsUpper = array_fill_keys(array_map('strtoupper', VehicleBrands::OPTIONS), true);
            $allowedByBrand = [];
            foreach (VehicleBrands::OPTIONS as $brand) {
                $upperBrand = strtoupper(trim($brand));
                $allowed = array_fill_keys(array_map('strtoupper', VehicleBrands::DEFAULT_MODELS[$brand] ?? []), true);
                foreach (array_keys($aliasedByBrand[$upperBrand] ?? []) as $aliasModel) {
                    $allowed[$aliasModel] = true;
                }
                $allowedByBrand[$upperBrand] = $allowed;
            }

            $selectCols = ['id', 'brand', 'model', 'region'];
            if ($hasCustomColumn) {
                $selectCols[] = 'is_custom_imported';
            }
            $allRefs = ModelFeeReference::query()->get($selectCols);
            $deleteIds = [];
            foreach ($allRefs as $row) {
                $upperBrand = strtoupper(trim((string) $row->brand));
                $upperModel = strtoupper(trim((string) $row->model));
                if (isset($excludedUpper[$upperBrand]) || ! isset($optionsUpper[$upperBrand])) {
                    if (! $hasCustomColumn || ! $row->is_custom_imported) {
                        $deleteIds[] = $row->id;
                    }
                    continue;
                }
                if (isset($allowedByBrand[$upperBrand]) && ! isset($allowedByBrand[$upperBrand][$upperModel])
                    && (! $hasCustomColumn || ! $row->is_custom_imported)) {
                    $deleteIds[] = $row->id;
                }
            }
            if ($deleteIds !== []) {
                ModelFeeReference::query()->whereIn('id', $deleteIds)->delete();
            }

            $plannedChanges = VehicleLtoCosting::plan();
            if ($plannedChanges !== []) {
                VehicleLtoCosting::apply($plannedChanges);
            }

            $areaRates = self::all();
            $ncrRate = $areaRates['NCR'] ?? self::defaultRates()['NCR'];

            $excludedKeys = [];
            if (self::hasTable('excluded_fee_models')) {
                foreach (ExcludedFeeModel::query()->get(['brand', 'model', 'region']) as $excluded) {
                    $excludedKeys[VehicleBrands::normalize($excluded->brand).'|'.strtoupper(trim((string) $excluded->model)).'|'.self::canonicalArea($excluded->region)] = true;
                }
            }

            $existingRows = $deleteIds === [] && $plannedChanges === []
                ? $allRefs
                : ModelFeeReference::query()->get(['brand', 'model', 'region']);
            $catalog = app(VehicleFeeCatalog::class);
            $existingKeys = [];
            $existingModelKeys = [];
            foreach ($existingRows as $row) {
                $rb = VehicleBrands::normalize((string) $row->brand);
                $ra = self::canonicalArea((string) $row->region);
                $existingKeys[$rb.'|'.strtoupper(trim((string) $row->model)).'|'.$ra] = true;
                $existingModelKeys[$rb.'|'.$catalog->modelKey($rb, (string) $row->model).'|'.$ra] = true;
            }

            foreach (VehicleBrands::DEFAULT_MODELS as $brand => $models) {
                $normalizedBrand = VehicleBrands::normalize($brand);
                foreach ($models as $model) {
                    $key = $normalizedBrand.'|'.strtoupper(trim($model)).'|NCR';
                    $modelKey = $normalizedBrand.'|'.$catalog->modelKey($normalizedBrand, $model).'|NCR';
                    if (! isset($existingKeys[$key]) && ! isset($existingModelKeys[$modelKey]) && ! isset($excludedKeys[$key])) {
                        $lto = self::defaultModelLtoFee($normalizedBrand, $model);
                        $pnp = (float) $ncrRate['pnp_fee'];
                        $misc = (float) $ncrRate['misc_fee'];
                        $pnpSop = (float) ($ncrRate['pnp_sop'] ?? 0.0);
                        $ltoSop = (float) ($ncrRate['lto_sop'] ?? 0.0);
                        $ltoConv = (float) ($ncrRate['lto_convenience_fee'] ?? 60.0);
                        $source = VehicleLtoCosting::match($normalizedBrand, $model);
                        $modelFees = $source && $source['lto_fee'] !== null ? VehicleLtoCosting::values($source) : [];
                        ModelFeeReference::create([
                            'brand' => $normalizedBrand,
                            'model' => $model,
                            'region' => 'NCR',
                            'lto_fee' => $lto,
                            'pnp_fee' => $pnp,
                            'misc_fee' => $misc,
                            'pnp_sop' => $pnpSop,
                            'lto_sop' => $ltoSop,
                            'lto_convenience_fee' => $ltoConv,
                            'total_fee' => round($lto + $pnp + $misc + $pnpSop + $ltoSop, 2),
                            ...$modelFees,
                        ]);
                        $existingKeys[$key] = true;
                    }
                }
            }

            if (self::hasTable('lto_records')) {
                $legacyFees = [0.0, ...self::LEGACY_STATIC_AREA_LTO_FEES];
                $records = LtoRecord::query()
                    ->whereNotNull('model')
                    ->where('model', '<>', '')
                    ->whereIn('lto_fee', $legacyFees)
                    ->with('paymentRequests')
                    ->get();
                foreach ($records as $record) {
                    if ($record->hasOngoingRegistrationRfp()) {
                        continue;
                    }
                    // Sync LtoRecord if it still has a legacy static area LTO fee
                    if (in_array(round((float) $record->lto_fee, 2), $legacyFees, true)) {
                        $breakdown = self::feeBreakdownFor($record, 'LTO Registration Fees');
                        $record->update([
                            'lto_fee' => $breakdown['lto_fee'],
                            'pnp_fee' => $breakdown['pnp_fee'],
                            'misc_fee' => $breakdown['misc_fee'],
                            'pnp_sop' => $breakdown['pnp_sop'],
                            'lto_sop' => $breakdown['lto_sop'],
                            'convenience_fee' => $breakdown['convenience_fee'],
                            'service_fee' => (float) $record->service_fee > 0 ? $record->service_fee : $breakdown['service_fee'],
                            'total_fee' => $breakdown['total'],
                        ]);
                    }
                }
            }

            if ($container->bound('cache')) {
                try {
                    Cache::put($syncKey, true, now()->addMinutes(10));
                } catch (\Throwable) {
                }
            }
        } finally {
            self::$syncingModelRefs = false;
        }
    }

    private static function total(array $fees): float
    {
        return array_sum(array_map(fn ($field) => (int) round((float) ($fees[$field] ?? 0) * 100), ['pnp_fee', 'misc_fee', 'pnp_sop', 'lto_sop'])) / 100;
    }

    /** Convert a peso amount without relying on the optional PHP intl extension. */
    public static function amountInWords(float|string $amount): string
    {
        if (! is_numeric($amount) || ! is_finite((float) $amount) || (float) $amount < 0) {
            throw new InvalidArgumentException('The amount must be a finite, nonnegative number.');
        }

        // Preserve decimal strings so half-cent rounding does not depend on binary floats.
        $decimal = trim((string) $amount);
        if (is_float($amount) || str_contains(strtolower($decimal), 'e')) {
            $decimal = number_format(round((float) $amount, 2, PHP_ROUND_HALF_UP), 2, '.', '');
        }

        if (! preg_match('/^\+?(\d*)(?:\.(\d*))?$/', $decimal, $matches)) {
            throw new InvalidArgumentException('The amount must be a valid decimal number.');
        }

        $whole = ltrim($matches[1], '0') ?: '0';
        $fraction = str_pad($matches[2] ?? '', 3, '0');
        $limit = (string) intdiv(PHP_INT_MAX - 100, 100);
        if (strlen($whole) > strlen($limit) || (strlen($whole) === strlen($limit) && strcmp($whole, $limit) > 0)) {
            throw new InvalidArgumentException('The amount is too large to convert accurately.');
        }

        $cents = ((int) $whole * 100) + (int) substr($fraction, 0, 2);
        if ((int) $fraction[2] >= 5) {
            $cents++;
        }

        $words = self::integerInWords(intdiv($cents, 100));
        $centavos = $cents % 100;

        return $words.($centavos === 0 ? ' PESOS' : sprintf(' AND %02d/100 PESOS', $centavos));
    }

    /** @return array{0: string, 1: string, 2: string} */
    public static function splitAmountInWords(string $text): array
    {
        $mainWords = strtoupper(trim($text));
        if ($mainWords === '') {
            return ['ZERO PESOS', '', ''];
        }

        $tail = '';
        // Accept older saved RFP wording as well as newly formatted totals.
        if (preg_match('/^(.*?)(?:\s+PESOS)?\s+(?:AND\s+)?(\d{1,2})\/100\s+PESOS(?:\s+ONLY)?$/', $mainWords, $matches)) {
            $mainWords = trim($matches[1]);
            $centavos = (int) $matches[2];
            if ($centavos === 0) {
                $mainWords .= ' PESOS';
            } else {
                $tail = sprintf('AND %02d/100 PESOS', $centavos);
            }
        } elseif (str_ends_with($mainWords, ' PESOS ONLY')) {
            $mainWords = substr($mainWords, 0, -strlen(' ONLY'));
        }

        $maxChars = 44;
        if (mb_strlen($mainWords, 'UTF-8') <= $maxChars) {
            return [$mainWords, $tail, ''];
        }

        $words = preg_split('/\s+/', $mainWords, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $line1 = '';
        $index = 0;
        while ($index < count($words)) {
            $candidate = $line1 !== '' ? $line1.' '.$words[$index] : $words[$index];
            if ($line1 !== '' && mb_strlen($candidate, 'UTF-8') > $maxChars) {
                break;
            }
            $line1 = $candidate;
            $index++;
        }

        return [
            $line1,
            implode(' ', array_slice($words, $index)),
            $tail,
        ];
    }

    private static function integerInWords(int $number): string
    {
        $ones = ['ZERO', 'ONE', 'TWO', 'THREE', 'FOUR', 'FIVE', 'SIX', 'SEVEN', 'EIGHT', 'NINE', 'TEN', 'ELEVEN', 'TWELVE', 'THIRTEEN', 'FOURTEEN', 'FIFTEEN', 'SIXTEEN', 'SEVENTEEN', 'EIGHTEEN', 'NINETEEN'];
        $tens = [2 => 'TWENTY', 3 => 'THIRTY', 4 => 'FORTY', 5 => 'FIFTY', 6 => 'SIXTY', 7 => 'SEVENTY', 8 => 'EIGHTY', 9 => 'NINETY'];

        if ($number < 20) {
            return $ones[$number];
        }
        if ($number < 100) {
            return $tens[intdiv($number, 10)].($number % 10 ? ' '.$ones[$number % 10] : '');
        }

        foreach ([1000000000000000 => 'QUADRILLION', 1000000000000 => 'TRILLION', 1000000000 => 'BILLION', 1000000 => 'MILLION', 1000 => 'THOUSAND', 100 => 'HUNDRED'] as $scale => $name) {
            if ($number >= $scale) {
                return self::integerInWords(intdiv($number, $scale)).' '.$name
                    .($number % $scale ? ' '.self::integerInWords($number % $scale) : '');
            }
        }

        throw new InvalidArgumentException('Unable to convert amount.');
    }
}
