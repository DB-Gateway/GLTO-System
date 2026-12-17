<?php

namespace App\Services;

use App\Models\AreaFeeRate;
use App\Models\ExcludedFeeModel;
use App\Models\FeeModelAlias;
use App\Models\FeePayee;
use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\ScopedFeeRate;
use App\Models\User;
use App\Support\VehicleBranches;
use App\Support\VehicleBrands;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Throwable;

class FeeTemplateImportExportService
{
    public const TEMPLATE_MARKER = 'GLS_FEES_TEMPLATE_V2';

    public const LEGACY_TEMPLATE_MARKER = 'GLS_FEES_TEMPLATE_V1';

    public const LTO_FEES_SHEET = 'LTO FEES';

    public const MASTERLIST_SHEET = 'LTO FEES';

    public const PAYEE_SHEET = 'PAYEE';

    public const IH_MISC_SOP_SHEET = 'IH MISC SOP';

    public const DEALERS_ACCESS_SHEET = 'DEALERS ACCESS';

    public const ACCOUNTS_ACCESS_SHEET = 'ACCOUNTS ACCESS';

    public const RPH_SERV_FEE_SHEET = 'RPH SERV FEE';

    public const LTO_FEES_HEADERS = ['BRAND', 'VARIANT', 'LTO FEES'];

    public const PAYEE_FIXED_HEADERS = ['PAYEE NAME', 'PAYEE CLASSIFICATION'];

    public const IH_MISC_SOP_HEADERS = ['REGION', 'PNP FEE', 'MISC', 'PNP(SOP)', 'LTO(SOP)', 'CONVENIENCE FEE'];

    public const RPH_SERV_FEE_HEADERS = ['REGION', 'SERVICE FEE', 'CONVENIENCE FEE'];

    public const HEADER_FILL_COLOR = 'FFD9D9D9';

    public const NUMBER_FORMAT_CURRENCY = '#,##0.00';

    public const DEFAULT_THIRD_PARTY_PAYEE = 'REHISTRO PH';

    private const LTO_FEES_BUFFER_ROWS = 6;

    private const TABLE_BUFFER_ROWS = 4;

    /**
     * Canonical brand ordering matching LTO_Fees_All_Brands.xlsx.
     *
     * @var array<int, string>
     */
    public const WORKBOOK_BRAND_ORDER = [
        'CHANGAN',
        'FUSO',
        'GEELY',
        'HYUNDAI',
        'KIA',
        'MERCEDES-BENZ',
        'MG',
        'MITSUBISHI',
        'OMODA & JAECOO',
        'SUZUKI',
        'VINFAST',
        'HONDA',
        'LYNK & CO',
        'BAIC',
        'JETOUR',
        'XPENG',
    ];

    public static function thirdPartySheetTitle(string $payeeName): string
    {
        $upper = strtoupper(trim(preg_replace('/\s+/u', ' ', $payeeName) ?? ''));
        if ($upper === '' || $upper === self::DEFAULT_THIRD_PARTY_PAYEE || $upper === 'RPH') {
            return self::RPH_SERV_FEE_SHEET;
        }

        $clean = trim(preg_replace('/[\\\\\/\?\*\[\]:]+/', ' ', $upper) ?? $upper);
        $clean = trim(preg_replace('/\s+/u', ' ', $clean) ?? $clean);
        $prefix = mb_substr($clean, 0, 22);

        return trim($prefix).' SERV FEE';
    }

    public static function variantIdentityKey(string $brand, string $variant): string
    {
        $normalizedBrand = VehicleBrands::normalize($brand);
        $normalizedVariant = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $variant) ?? ''));

        return $normalizedBrand.'|'.$normalizedVariant;
    }

    public function ensureDefaultPayees(): void
    {
        RfpRates::ensureModelFeeReferences();

        $defaults = RfpRates::defaultLtoPayeesByArea();
        $existingCount = FeePayee::query()->count();
        if ($existingCount > 0) {
            return;
        }

        $order = 1;
        foreach ($defaults as $area => $ltoPayee) {
            FeePayee::firstOrCreate(
                ['area' => $area, 'channel' => FeePayee::CHANNEL_LTO, 'payee_name' => $ltoPayee],
                ['sort_order' => $order++]
            );
            FeePayee::firstOrCreate(
                ['area' => $area, 'channel' => FeePayee::CHANNEL_THIRD_PARTY, 'payee_name' => self::DEFAULT_THIRD_PARTY_PAYEE],
                ['sort_order' => $order++]
            );
        }
    }

    /**
     * Resolve the ordered list of brands to include in export/import.
     *
     * @return array<int, string>
     */
    public function resolveScopedBrands(?string $brandFilter = null): array
    {
        $presentBrands = [];
        foreach (VehicleBrands::allOptions() as $opt) {
            $norm = VehicleBrands::normalize($opt);
            if ($norm !== '') {
                $presentBrands[$norm] = true;
            }
        }
        if (RfpRates::tableExists('model_fee_references')) {
            foreach (ModelFeeReference::query()->distinct()->pluck('brand') as $dbBrand) {
                $norm = VehicleBrands::normalize((string) $dbBrand);
                if ($norm !== '') {
                    $presentBrands[$norm] = true;
                }
            }
        }

        $ordered = [];
        foreach (self::WORKBOOK_BRAND_ORDER as $canonicalBrand) {
            if (isset($presentBrands[$canonicalBrand])) {
                $ordered[] = $canonicalBrand;
                unset($presentBrands[$canonicalBrand]);
            }
        }

        $extra = array_keys($presentBrands);
        sort($extra, SORT_STRING);
        $allBrands = [...$ordered, ...$extra];

        $normalizedFilter = VehicleBrands::normalize($brandFilter);
        if ($normalizedFilter !== '' && in_array($normalizedFilter, $allBrands, true)) {
            return [$normalizedFilter];
        }

        return $allBrands;
    }

    /**
     * Resolve the ordered list of canonical areas to include in export/import.
     *
     * @return array<int, string>
     */
    public function resolveScopedAreas(?string $areaFilter = null, ?User $user = null): array
    {
        $allAreas = array_keys(RfpRates::all());
        if ($user !== null && $user->usesAreaCheckboxes() && ! $user->hasAllAreaAccess()) {
            $allAreas = array_values(array_intersect($allAreas, $user->accessibleAreas()));
        }
        if ($areaFilter !== null && trim($areaFilter) !== '') {
            $canonical = RfpRates::canonicalArea($areaFilter);
            if (in_array($canonical, $allAreas, true)) {
                return [$canonical];
            }

            return $user !== null && $user->usesAreaCheckboxes() && ! $user->hasAllAreaAccess() ? [] : $allAreas;
        }

        return $allAreas;
    }

    /**
     * Build the current system state for all four sheets (LTO FEES, PAYEE, IH MISC SOP, RPH SERV FEE + extra 3rd-party sheets).
     *
     * @return array{
     *   areas: array<int, string>,
     *   brands: array<int, string>,
     *   lto_fees: array<int, array{brand: string, variant: string, lto_fee: float, key: string}>,
     *   payees: array<int, array{area: string, channel: string, payee_name: string, sort_order: int}>,
     *   ih_rates: array<string, array{area: string, pnp_fee: float, misc_fee: float, pnp_sop: float, lto_sop: float, lto_convenience_fee: float}>,
     *   tp_providers: array<string, array{payee_name: string, sheet_title: string, is_primary: bool, areas: array<int, string>, rates: array<string, array{area: string, service_fee: float, convenience_fee: float}>}>
     * }
     */
    public function buildSystemState(?string $brandFilter = null, ?string $areaFilter = null, ?User $user = null): array
    {
        $this->ensureDefaultPayees();

        $areas = $this->resolveScopedAreas($areaFilter, $user);
        $brands = $this->resolveScopedBrands($brandFilter);
        $allRates = RfpRates::all();

        // 1. Payees
        $payees = [];
        $tpPayeeAreas = [];
        foreach ($areas as $area) {
            $areaPayees = FeePayee::query()
                ->where('area', $area)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

            $ltoRows = $areaPayees->where('channel', FeePayee::CHANNEL_LTO)->values();
            $tpRows = $areaPayees->where('channel', FeePayee::CHANNEL_THIRD_PARTY)->values();

            if ($ltoRows->isEmpty()) {
                $defaultLto = trim((string) RfpRates::ltoPayeeFor($area));
                if ($defaultLto !== '') {
                    $payees[] = [
                        'area' => $area,
                        'channel' => FeePayee::CHANNEL_LTO,
                        'payee_name' => $defaultLto,
                        'sort_order' => 0,
                    ];
                }
            } else {
                foreach ($ltoRows as $row) {
                    $name = trim((string) $row->payee_name);
                    if ($name !== '') {
                        $payees[] = [
                            'area' => $area,
                            'channel' => FeePayee::CHANNEL_LTO,
                            'payee_name' => $name,
                            'sort_order' => (int) $row->sort_order,
                        ];
                    }
                }
            }

            if ($tpRows->isEmpty()) {
                $defaultTp = trim((string) RfpRates::thirdPartyPayeeFor($area)) ?: self::DEFAULT_THIRD_PARTY_PAYEE;
                $payees[] = [
                    'area' => $area,
                    'channel' => FeePayee::CHANNEL_THIRD_PARTY,
                    'payee_name' => $defaultTp,
                    'sort_order' => 1,
                ];
                $tpPayeeAreas[strtoupper($defaultTp)]['name'] ??= $defaultTp;
                $tpPayeeAreas[strtoupper($defaultTp)]['areas'][$area] = true;
            } else {
                foreach ($tpRows as $row) {
                    $name = trim((string) $row->payee_name);
                    if ($name !== '') {
                        $payees[] = [
                            'area' => $area,
                            'channel' => FeePayee::CHANNEL_THIRD_PARTY,
                            'payee_name' => $name,
                            'sort_order' => (int) $row->sort_order,
                        ];
                        $upper = strtoupper($name);
                        $tpPayeeAreas[$upper]['name'] ??= $name;
                        $tpPayeeAreas[$upper]['areas'][$area] = true;
                    }
                }
            }
        }

        // 2. Excluded fee models per (brand, variant, area)
        $excludedKeys = [];
        if (RfpRates::tableExists('excluded_fee_models')) {
            foreach (ExcludedFeeModel::query()->get(['brand', 'model', 'region']) as $excluded) {
                $key = self::variantIdentityKey((string) $excluded->brand, (string) $excluded->model)
                    .'|'.RfpRates::canonicalArea((string) $excluded->region);
                $excludedKeys[$key] = true;
            }
        }

        // 3. Active LTO FEES rows (one per distinct active brand + variant across scoped brands & areas)
        $allRefs = ModelFeeReference::query()
            ->whereIn(DB::raw('UPPER(TRIM(brand))'), array_map('strtoupper', $brands))
            ->orderBy('id')
            ->get();

        $refsByKey = [];
        $refsByArea = [];
        foreach ($allRefs as $ref) {
            $b = VehicleBrands::normalize($ref->brand);
            $v = trim(preg_replace('/\s+/u', ' ', (string) $ref->model) ?? '');
            $r = RfpRates::canonicalArea($ref->region ?: 'NCR');
            if ($b === '' || $v === '') {
                continue;
            }
            $idKey = self::variantIdentityKey($b, $v);
            $refsByKey[$idKey][$r] = $ref;
            $refsByArea[$r][] = $ref;
        }

        $ltoFeesByBrand = [];
        foreach ($brands as $b) {
            $ltoFeesByBrand[$b] = [];
        }

        foreach ($refsByKey as $idKey => $areaMap) {
            $selectedRef = null;
            $hasActiveArea = false;

            // Prefer exact scoped area (or NCR first when all areas are scoped)
            $preferredAreas = in_array('NCR', $areas, true)
                ? ['NCR', ...array_values(array_diff($areas, ['NCR']))]
                : $areas;

            foreach ($preferredAreas as $area) {
                if (isset($excludedKeys[$idKey.'|'.$area])) {
                    continue;
                }
                if (isset($areaMap[$area])) {
                    $hasActiveArea = true;
                    $selectedRef ??= $areaMap[$area];
                }
            }

            // Fallback: if a variant exists in NCR only (e.g. default seeded model) and is not excluded in the scoped area
            if (! $hasActiveArea) {
                $ncrRef = $areaMap['NCR'] ?? reset($areaMap);
                if ($ncrRef instanceof ModelFeeReference) {
                    foreach ($areas as $area) {
                        if (! isset($excludedKeys[$idKey.'|'.$area])) {
                            $hasActiveArea = true;
                            $selectedRef = $ncrRef;
                            break;
                        }
                    }
                }
            }

            if (! $hasActiveArea || ! $selectedRef instanceof ModelFeeReference) {
                continue;
            }

            $brand = VehicleBrands::normalize($selectedRef->brand);
            $variant = trim(preg_replace('/\s+/u', ' ', (string) $selectedRef->model) ?? '');
            $ltoFeesByBrand[$brand][] = [
                'brand' => $brand,
                'variant' => $variant,
                'lto_fee' => round((float) $selectedRef->lto_fee, 2),
                'key' => $idKey,
            ];
        }

        $ltoFees = [];
        foreach ($brands as $brand) {
            $items = $ltoFeesByBrand[$brand] ?? [];
            usort($items, static fn (array $a, array $b): int => strnatcasecmp($a['variant'], $b['variant']));
            foreach ($items as $item) {
                $ltoFees[] = $item;
            }
        }

        // 4. IH MISC SOP regional rates
        $ihRates = [];
        foreach ($areas as $area) {
            $rate = $allRates[$area] ?? RfpRates::forArea($area);
            $ihRates[$area] = [
                'area' => $area,
                'pnp_fee' => round((float) ($rate['pnp_fee'] ?? 200.00), 2),
                'misc_fee' => round((float) ($rate['misc_fee'] ?? 0.00), 2),
                'pnp_sop' => round((float) ($rate['pnp_sop'] ?? 0.00), 2),
                'lto_sop' => round((float) ($rate['lto_sop'] ?? 0.00), 2),
                'lto_convenience_fee' => round((float) ($rate['lto_convenience_fee'] ?? 60.00), 2),
            ];
        }

        // 5. RPH SERV FEE + any additional 3rd-party provider rate sheets
        $tpProviders = [];
        // Always include primary sheet RPH SERV FEE first
        $primaryPayeeName = self::DEFAULT_THIRD_PARTY_PAYEE;
        if (! isset($tpPayeeAreas[strtoupper($primaryPayeeName)]) && ! empty($tpPayeeAreas)) {
            $firstTp = reset($tpPayeeAreas);
            $primaryPayeeName = $firstTp['name'] ?? self::DEFAULT_THIRD_PARTY_PAYEE;
        }
        $primaryUpper = strtoupper($primaryPayeeName);

        $orderedProviders = [];
        $orderedProviders[$primaryUpper] = [
            'name' => $primaryPayeeName,
            'is_primary' => true,
            'areas' => $areas,
        ];
        foreach ($tpPayeeAreas as $upper => $info) {
            if ($upper === $primaryUpper) {
                continue;
            }
            $providerAreas = array_values(array_filter($areas, static fn (string $a): bool => isset($info['areas'][$a])));
            if ($providerAreas !== []) {
                $orderedProviders[$upper] = [
                    'name' => $info['name'],
                    'is_primary' => false,
                    'areas' => $providerAreas,
                ];
            }
        }

        foreach ($orderedProviders as $upper => $info) {
            $sheetTitle = $info['is_primary']
                ? self::RPH_SERV_FEE_SHEET
                : self::thirdPartySheetTitle($info['name']);
            $ratesForProvider = [];
            foreach ($info['areas'] as $area) {
                $areaRate = $allRates[$area] ?? RfpRates::forArea($area);
                $service = round((float) ($areaRate['service_fee'] ?? 0.00), 2);
                $conv = round((float) ($areaRate['convenience_fee'] ?? 60.00), 2);

                if (! $info['is_primary']) {
                    // Resolve stored provider-specific schedule from ModelFeeReference in this area if present
                    $scheduleKey = ThirdPartyFeeSchedule::key($info['name']);
                    foreach ($refsByArea[$area] ?? [] as $ref) {
                        $stored = ($ref->third_party_schedules ?? [])[$scheduleKey] ?? null;
                        if (is_array($stored)) {
                            $service = round((float) ($stored['service_fee'] ?? $service), 2);
                            $conv = round((float) ($stored['convenience_fee'] ?? $conv), 2);
                            break;
                        }
                    }
                }

                $ratesForProvider[$area] = [
                    'area' => $area,
                    'service_fee' => $service,
                    'convenience_fee' => $conv,
                ];
            }

            $tpProviders[$upper] = [
                'payee_name' => $info['name'],
                'sheet_title' => $sheetTitle,
                'is_primary' => $info['is_primary'],
                'areas' => $info['areas'],
                'rates' => $ratesForProvider,
            ];
        }

        return [
            'areas' => $areas,
            'brands' => $brands,
            'lto_fees' => $ltoFees,
            'payees' => $payees,
            'ih_rates' => $ihRates,
            'tp_providers' => $tpProviders,
        ];
    }

    public static function generateExportFilename(?string $brandFilter = null, ?string $areaFilter = null): string
    {
        $timestamp = now()->timezone('Asia/Manila')->format('Y-m-d-His');
        $parts = ['GLS-Scheduled-Fees', $timestamp];

        $normalizedBrand = VehicleBrands::normalize($brandFilter);
        if ($normalizedBrand !== '') {
            $parts[] = preg_replace('/[^A-Z0-9]+/', '-', strtoupper($normalizedBrand));
        }

        if ($areaFilter !== null && trim($areaFilter) !== '') {
            $canonicalArea = RfpRates::canonicalArea($areaFilter);
            $parts[] = preg_replace('/[^A-Z0-9]+/', '-', strtoupper($canonicalArea));
        }

        return implode('-', array_filter($parts)).'.xlsx';
    }

    public function export(?string $brandFilter = null, ?string $areaFilter = null, ?User $user = null): array
    {
        $spreadsheet = $this->exportWorkbook($brandFilter, $areaFilter, $user);
        $filename = self::generateExportFilename($brandFilter, $areaFilter);

        return [
            'spreadsheet' => $spreadsheet,
            'filename' => $filename,
        ];
    }

    public function exportWorkbook(?string $brandFilter = null, ?string $areaFilter = null, ?User $user = null): Spreadsheet
    {
        $state = $this->buildSystemState($brandFilter, $areaFilter, $user);
        $areas = $state['areas'];

        $spreadsheet = new Spreadsheet;
        $spreadsheet->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);

        // Sheet 0: LTO FEES
        $ltoFeesSheet = $spreadsheet->getActiveSheet();
        $ltoFeesSheet->setTitle(self::LTO_FEES_SHEET);
        $this->populateLtoFeesSheet($ltoFeesSheet, $state['lto_fees']);

        // Sheet 1: PAYEE
        $payeeSheet = $spreadsheet->createSheet();
        $payeeSheet->setTitle(self::PAYEE_SHEET);
        $this->populatePayeeSheet($payeeSheet, $state['payees'], $areas);

        // Sheet 2: IH MISC SOP
        $ihSheet = $spreadsheet->createSheet();
        $ihSheet->setTitle(self::IH_MISC_SOP_SHEET);
        $this->populateIhMiscSopSheet($ihSheet, $state['ih_rates'], $areas);

        // Sheet 3+: RPH SERV FEE (and optional extra <PAYEE> SERV FEE sheets for additional 3rd-party providers)
        foreach ($state['tp_providers'] as $provider) {
            $tpSheet = $spreadsheet->createSheet();
            $tpSheet->setTitle($provider['sheet_title']);
            $this->populateThirdPartyServFeeSheet($tpSheet, $provider['rates'], $provider['areas']);
        }

        $this->populateDealersAccessSheet($spreadsheet->createSheet()->setTitle(self::DEALERS_ACCESS_SHEET));
        $this->populateAccountsAccessSheet($spreadsheet->createSheet()->setTitle(self::ACCOUNTS_ACCESS_SHEET));

        $spreadsheet->setActiveSheetIndex(0);

        $scopeBrand = ($brandFilter !== null && trim($brandFilter) !== '')
            ? VehicleBrands::normalize($brandFilter)
            : 'ALL';
        $scopeArea = ($areaFilter !== null && trim($areaFilter) !== '')
            ? RfpRates::canonicalArea($areaFilter)
            : 'ALL';
        $spreadsheet->getProperties()->setSubject("SCOPE:BRAND={$scopeBrand};AREA={$scopeArea}");

        $this->signWorkbook($spreadsheet);

        return $spreadsheet;
    }

    private function populateDealersAccessSheet(Worksheet $sheet): void
    {
        $sheet->setShowGridlines(true);
        foreach (['B3' => 'BU', 'C3' => 'DETAIL DESCRIPTION', 'D3' => 'LTO ACCESS', 'E3' => 'DEALER ADMIN'] as $cell => $label) {
            $sheet->setCellValue($cell, $label);
        }
        $row = 4;
        foreach (RoleAccessManager::dealers() as $dealer) {
            $sheet->setCellValueExplicit("B{$row}", $dealer['bu'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("C{$row}", $dealer['label'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("D{$row}", $dealer['region'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("E{$row}", $dealer['dealer_accounts'] ?? '', DataType::TYPE_STRING);
            $row++;
        }
        $this->applyHeaderStyle($sheet, 'B3:E3', 11);
        $this->applyTableBodyBorders($sheet, 'B4:E'.max(4, $row - 1), 11, false);
        $sheet->getColumnDimension('A')->setWidth(4.55);
        $sheet->getColumnDimension('B')->setWidth(12);
        $sheet->getColumnDimension('C')->setWidth(36);
        $sheet->getColumnDimension('D')->setWidth(22);
        $sheet->getColumnDimension('E')->setWidth(34);
        $this->writeLegend($sheet, [
            'LEGEND - DEALERS ACCESS',
            'BU / DETAIL DESCRIPTION: the dealership branch (or add a new branch row below starting with a valid brand name).',
            'LTO ACCESS: the area this dealer belongs to. Change it to move the dealer (and its Dealer Admin / GM accounts) to another area.',
            'DEALER ADMIN: active Dealer Admin username(s) for this branch. Edit to rename/reassign an existing Dealer Admin, add comma-separated usernames, or add a new row to create a new Dealer Admin (default password: '.User::defaultPasswordForRole(User::ROLE_DEALERS).').',
            'Valid areas: '.implode(', ', User::REGIONS),
            'Edit values inside the table (B:E) or add new rows directly below it. This legend is ignored on import.',
        ], 7);
        $sheet->freezePane('B4');
    }

    /** Borderless guide text placed beside (never inside) the bordered import table. */
    private function writeLegend(Worksheet $sheet, array $lines, int $startColIdx = 7): void
    {
        $spacerCol = Coordinate::stringFromColumnIndex(max(2, $startColIdx - 1));
        $legendCol = Coordinate::stringFromColumnIndex($startColIdx);
        $sheet->getColumnDimension($spacerCol)->setWidth(3);
        $sheet->getColumnDimension($legendCol)->setWidth(110);
        foreach ($lines as $i => $line) {
            $cell = $legendCol.(3 + $i);
            $sheet->setCellValueExplicit($cell, $line, DataType::TYPE_STRING);
            $sheet->getStyle($cell)->getFont()->setItalic($i > 0)->setBold($i === 0)->getColor()->setARGB($i === 0 ? 'FF1E3A8A' : 'FF475569');
        }
    }

    private function populateAccountsAccessSheet(Worksheet $sheet): void
    {
        $sheet->setShowGridlines(true);
        $areas = User::REGIONS;

        $sheet->setCellValue('B3', 'ACCOUNT NAME');
        $sheet->setCellValue('C3', 'USERNAME');
        $sheet->setCellValue('D3', 'ROLE');

        $areaColMap = [];
        $colIdx = 5; // Column E
        foreach ($areas as $area) {
            $colLetter = Coordinate::stringFromColumnIndex($colIdx);
            $label = RfpRates::workbookAreaLabel($area);
            $sheet->setCellValue("{$colLetter}3", $label);
            $areaColMap[$area] = $colLetter;
            $sheet->getColumnDimension($colLetter)->setWidth($label === 'CAGAYAN DE ORO' ? 16.0 : max(13.0, strlen($label) + 3));
            $colIdx++;
        }
        $lastColIdx = max(4, $colIdx - 1);
        $lastCol = Coordinate::stringFromColumnIndex($lastColIdx);
        $sheet->getRowDimension(3)->setRowHeight(21.0);

        $row = 4;
        foreach (RoleAccessManager::userAccounts() as $account) {
            $sheet->setCellValueExplicit("B{$row}", $account['name'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("C{$row}", $account['username'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("D{$row}", $account['role'], DataType::TYPE_STRING);
            $allowed = array_flip($account['areas']);
            foreach ($areas as $area) {
                if (isset($allowed[$area])) {
                    $col = $areaColMap[$area];
                    $sheet->setCellValueExplicit("{$col}{$row}", 'Yes', DataType::TYPE_STRING);
                }
            }
            $sheet->getRowDimension($row)->setRowHeight(19.0);
            $row++;
        }

        $lastDataRow = max(4, $row - 1);
        $this->applyHeaderStyle($sheet, "B3:{$lastCol}3", 10);
        $this->applyTableBodyBorders($sheet, "B4:{$lastCol}{$lastDataRow}", 10, false);
        if ($lastColIdx >= 5) {
            $sheet->getStyle("E4:{$lastCol}{$lastDataRow}")
                ->getAlignment()
                ->setHorizontal(Alignment::HORIZONTAL_CENTER);
        }

        $sheet->getColumnDimension('A')->setWidth(4.55);
        $sheet->getColumnDimension('B')->setWidth(44);
        $sheet->getColumnDimension('C')->setWidth(26);
        $sheet->getColumnDimension('D')->setWidth(18);

        $this->writeLegend($sheet, [
            'LEGEND - ACCOUNTS ACCESS',
            'Each row represents an active user account synced with IT Admin > User Accounts (LTO Admin, Central Admin, CNC, CNC Staff, LTO Supervisor, LTO Staff, ITAdmin).',
            'ACCOUNT NAME / USERNAME / ROLE: edit ACCOUNT NAME or ROLE for existing users, or add a new row with a new USERNAME to create a new account (assigned its role default password automatically).',
            'AREA COLUMNS (NCR, SOUTH LUZON, ...): type Yes to grant access to that area; leave blank to remove access.',
            'Changes imported here immediately create or update accounts and Area Access checkboxes in IT Admin > User Accounts.',
            'Edit values inside the table (B:'.$lastCol.') or add new rows directly below it. This legend is ignored on import.',
        ], $lastColIdx + 2);
        $sheet->freezePane('E4');
    }

    /**
     * Infer a known brand prefix when a new dealership branch row is added in DEALERS ACCESS.
     */
    private function inferBrandFromBranchLabel(string $label): ?string
    {
        $upper = strtoupper(trim(preg_replace('/\s+/', ' ', $label) ?? ''));
        if ($upper === '') {
            return null;
        }

        $brands = VehicleBrands::allOptions();
        usort($brands, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($brands as $brand) {
            $norm = strtoupper(trim($brand));
            if ($norm === '') {
                continue;
            }
            if ($upper === $norm || str_starts_with($upper, $norm.' ') || str_starts_with($upper, $norm.'-')) {
                return VehicleBrands::normalize($brand);
            }
            // Allow space-separated form for hyphenated brands (e.g. "Mercedes Benz Cebu" -> "MERCEDES-BENZ")
            $spaceForm = str_replace('-', ' ', $norm);
            if ($spaceForm !== $norm && ($upper === $spaceForm || str_starts_with($upper, $spaceForm.' '))) {
                return VehicleBrands::normalize($brand);
            }
        }

        return null;
    }

    /** @return list<string> */
    private function parseDealerAdminUsernames(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }

        $tokens = preg_split('/[,;\r\n]+/', $raw) ?: [];
        $usernames = [];
        $seen = [];
        foreach ($tokens as $token) {
            $clean = trim($token);
            if ($clean === '' || in_array($clean, ['-', '—', 'N/A', 'n/a'], true)) {
                continue;
            }
            $key = mb_strtolower($clean);
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $usernames[] = $clean;
            }
        }

        return $usernames;
    }

    /**
     * Read the optional DEALERS ACCESS / ACCOUNTS ACCESS sheets (absent in older templates).
     *
     * @return array{dealers: list<array>, accounts: list<array>, user_accounts: list<array>}
     */
    private function parseRoleAccessSheets(Spreadsheet $spreadsheet): array
    {
        $result = ['dealers' => [], 'accounts' => [], 'user_accounts' => []];
        $text = fn (Worksheet $s, string $c): string => trim((string) $s->getCell($c)->getFormattedValue());
        $dealerUsernamesByBranch = [];
        $allDealerUsernames = [];

        if ($sheet = $this->findSheetCaseInsensitiveOrNull($spreadsheet, self::DEALERS_ACCESS_SHEET)) {
            $groupedDealers = [];

            for ($r = 4, $max = $sheet->getHighestRow(); $r <= $max; $r++) {
                $bu = $text($sheet, "B{$r}");
                $label = $text($sheet, "C{$r}");
                $area = $text($sheet, "D{$r}");
                $dealerAdminRaw = $text($sheet, "E{$r}");
                if ($bu === '' && $label === '' && $area === '' && $dealerAdminRaw === '') {
                    continue;
                }
                if ($label === '') {
                    throw new InvalidArgumentException(self::DEALERS_ACCESS_SHEET."!C{$r}: dealership branch name (DETAIL DESCRIPTION) is required.");
                }
                $region = RfpRates::canonicalArea($area);
                if (! in_array($region, User::REGIONS, true)) {
                    throw new InvalidArgumentException(self::DEALERS_ACCESS_SHEET."!D{$r}: unknown area \"{$area}\".");
                }

                $entry = VehicleBranches::find($label);
                $isNewBranch = false;
                if (! $entry) {
                    $inferredBrand = $this->inferBrandFromBranchLabel($label);
                    if ($inferredBrand === null) {
                        throw new InvalidArgumentException(self::DEALERS_ACCESS_SHEET."!C{$r}: unknown dealer \"{$label}\".");
                    }
                    $isNewBranch = true;
                    $branchName = $label;
                    $brandName = $inferredBrand;
                } else {
                    $branchName = (string) $entry['branch'];
                    $brandName = (string) ($entry['brand'] ?? '');
                }

                $usernames = $this->parseDealerAdminUsernames($dealerAdminRaw);
                $branchKey = mb_strtoupper($branchName);

                foreach ($usernames as $uname) {
                    $uKey = mb_strtolower($uname);
                    if (isset($dealerUsernamesByBranch[$uKey]) && $dealerUsernamesByBranch[$uKey] !== $branchKey) {
                        throw new InvalidArgumentException(self::DEALERS_ACCESS_SHEET."!E{$r}: username \"{$uname}\" is assigned to multiple dealership branches in the same sheet.");
                    }
                    $dealerUsernamesByBranch[$uKey] = $branchKey;
                    $allDealerUsernames[$uKey] = ['username' => $uname, 'row' => $r];
                }

                if (! isset($groupedDealers[$branchKey])) {
                    $groupedDealers[$branchKey] = [
                        'row' => $r,
                        'bu' => $bu,
                        'label' => $label,
                        'branch' => $branchName,
                        'brand' => $brandName,
                        'region' => $region,
                        'is_new_branch' => $isNewBranch,
                        'dealer_admins' => [],
                        'dealer_admin_rows' => [],
                    ];
                } else {
                    if ($groupedDealers[$branchKey]['region'] !== $region) {
                        throw new InvalidArgumentException(self::DEALERS_ACCESS_SHEET."!D{$r}: conflicting LTO ACCESS area \"{$region}\" for \"{$label}\" (previously \"{$groupedDealers[$branchKey]['region']}\").");
                    }
                }

                foreach ($usernames as $uname) {
                    $uKey = mb_strtolower($uname);
                    if (! isset($groupedDealers[$branchKey]['dealer_admin_rows'][$uKey])) {
                        $groupedDealers[$branchKey]['dealer_admins'][] = $uname;
                        $groupedDealers[$branchKey]['dealer_admin_rows'][$uKey] = $r;
                    }
                }
            }

            $result['dealers'] = array_values($groupedDealers);
        }

        if ($sheet = $this->findSheetCaseInsensitiveOrNull($spreadsheet, self::ACCOUNTS_ACCESS_SHEET)) {
            $b3 = strtoupper($text($sheet, 'B3'));
            $c3 = strtoupper($text($sheet, 'C3'));

            if ($b3 === 'ACCOUNT NAME' || $c3 === 'USERNAME') {
                // Per-user area matrix format (ACCOUNT NAME | USERNAME | ROLE | NCR | SOUTH LUZON | ...)
                $areaCols = [];
                $highestColIdx = Coordinate::columnIndexFromString($sheet->getHighestColumn());
                for ($c = 5; $c <= $highestColIdx; $c++) {
                    $colLetter = Coordinate::stringFromColumnIndex($c);
                    $headerRaw = $text($sheet, "{$colLetter}3");
                    if ($headerRaw === '') {
                        break;
                    }
                    $canonical = RfpRates::canonicalArea($headerRaw);
                    if (! in_array($canonical, User::REGIONS, true)) {
                        break;
                    }
                    $areaCols[$canonical] = $colLetter;
                }

                $allUsers = User::query()->get();
                $byUsername = [];
                $byEmail = [];
                $byId = [];
                $existingCentralAdminId = null;
                foreach ($allUsers as $u) {
                    $byId[(int) $u->id] = $u;
                    if (filled($u->username)) {
                        $byUsername[mb_strtolower(trim((string) $u->username))] = $u;
                    }
                    if (filled($u->email)) {
                        $byEmail[mb_strtolower(trim((string) $u->email))] = $u;
                    }
                    if ($u->isCentralAdmin()) {
                        $existingCentralAdminId = (int) $u->id;
                    }
                }

                $seenUsernamesInSheet = [];
                $plannedCentralAdminOwner = $existingCentralAdminId;

                for ($r = 4, $max = $sheet->getHighestRow(); $r <= $max; $r++) {
                    $name = $text($sheet, "B{$r}");
                    $username = $text($sheet, "C{$r}");
                    $roleRaw = $text($sheet, "D{$r}");
                    $hasAnyAreaCell = false;
                    foreach ($areaCols as $colLetter) {
                        if ($text($sheet, "{$colLetter}{$r}") !== '') {
                            $hasAnyAreaCell = true;
                            break;
                        }
                    }

                    if ($name === '' && $username === '' && $roleRaw === '' && ! $hasAnyAreaCell) {
                        continue;
                    }

                    if ($username === '') {
                        throw new InvalidArgumentException(self::ACCOUNTS_ACCESS_SHEET."!C{$r}: username is required.");
                    }

                    $lookupKey = mb_strtolower($username);
                    if (isset($seenUsernamesInSheet[$lookupKey])) {
                        throw new InvalidArgumentException(self::ACCOUNTS_ACCESS_SHEET."!C{$r}: duplicate username \"{$username}\" in ACCOUNTS ACCESS.");
                    }
                    $seenUsernamesInSheet[$lookupKey] = $r;

                    if (isset($allDealerUsernames[$lookupKey])) {
                        throw new InvalidArgumentException(self::ACCOUNTS_ACCESS_SHEET."!C{$r}: username \"{$username}\" cannot appear in both DEALERS ACCESS and ACCOUNTS ACCESS.");
                    }

                    $matchedUser = $byUsername[$lookupKey] ?? $byEmail[$lookupKey] ?? null;
                    if (! $matchedUser && preg_match('/^user#(\d+)$/i', $username, $m)) {
                        $matchedUser = $byId[(int) $m[1]] ?? null;
                    }

                    if ($matchedUser && ! $matchedUser->usesAreaCheckboxes()) {
                        throw new InvalidArgumentException(self::ACCOUNTS_ACCESS_SHEET."!C{$r}: username \"{$username}\" belongs to a {$matchedUser->roleLabel()} account. Manage Dealer Admin accounts in DEALERS ACCESS.");
                    }

                    $normalizedRole = $roleRaw !== ''
                        ? RoleAccessManager::normalizeAccountRole($roleRaw)
                        : ($matchedUser ? $matchedUser->roleLabel() : null);

                    if ($normalizedRole === null) {
                        throw new InvalidArgumentException(self::ACCOUNTS_ACCESS_SHEET."!D{$r}: invalid role \"{$roleRaw}\". Allowed roles: ".implode(', ', User::areaCheckboxRoles()).'.');
                    }

                    $checkedAreas = [];
                    foreach ($areaCols as $area => $colLetter) {
                        $val = strtoupper($text($sheet, "{$colLetter}{$r}"));
                        if ($val === '' || in_array($val, ['NO', 'N', 'FALSE', '0', '-', '—'], true)) {
                            continue;
                        }
                        if (in_array($val, ['YES', 'Y', 'TRUE', '1', 'X', '✓', '✔'], true)) {
                            $checkedAreas[] = $area;
                            continue;
                        }
                        throw new InvalidArgumentException(self::ACCOUNTS_ACCESS_SHEET."!{$colLetter}{$r}: use \"Yes\" or leave blank for area access.");
                    }
                    $normalizedAreas = User::normalizeAccessibleAreas($checkedAreas);

                    if (! $matchedUser) {
                        if ($name === '') {
                            throw new InvalidArgumentException(self::ACCOUNTS_ACCESS_SHEET."!B{$r}: account name is required for new account \"{$username}\".");
                        }
                        if ($normalizedAreas === []) {
                            if (in_array($normalizedRole, [User::ROLE_LTO_ADMIN, User::ROLE_CENTRAL_ADMIN, User::ROLE_IT_ADMIN], true)) {
                                $normalizedAreas = User::REGIONS;
                            } else {
                                throw new InvalidArgumentException(self::ACCOUNTS_ACCESS_SHEET."!E{$r}: mark at least one area with \"Yes\" for new {$normalizedRole} account \"{$username}\".");
                            }
                        }
                    }

                    // Enforce single Central Admin rule consistently with UserController.
                    $rowOwnerKey = $matchedUser ? (int) $matchedUser->id : 'new:'.$lookupKey;
                    if ($normalizedRole === User::ROLE_CENTRAL_ADMIN) {
                        if ($plannedCentralAdminOwner !== null && $plannedCentralAdminOwner !== $rowOwnerKey) {
                            throw new InvalidArgumentException(self::ACCOUNTS_ACCESS_SHEET."!D{$r}: only one Central Admin account is allowed.");
                        }
                        $plannedCentralAdminOwner = $rowOwnerKey;
                    } elseif ($matchedUser && $matchedUser->isCentralAdmin() && $plannedCentralAdminOwner === (int) $matchedUser->id) {
                        $plannedCentralAdminOwner = null;
                    }

                    $result['user_accounts'][] = [
                        'row' => $r,
                        'is_new' => ! $matchedUser,
                        'user_id' => $matchedUser ? (int) $matchedUser->id : null,
                        'name' => $name !== '' ? $name : (string) $matchedUser->name,
                        'username' => $matchedUser ? (string) ($matchedUser->username ?: $username) : $username,
                        'role' => $normalizedRole,
                        'areas' => $normalizedAreas,
                        'area_cols' => $areaCols,
                    ];
                }
            } else {
                // Legacy 4-column format (AREA | LTO ADMIN | CENTRAL ADMIN | CNC)
                for ($r = 4, $max = $sheet->getHighestRow(); $r <= $max; $r++) {
                    $areaRaw = $text($sheet, "B{$r}");
                    if ($areaRaw === '') {
                        continue;
                    }
                    $area = RfpRates::canonicalArea($areaRaw);
                    if (! in_array($area, User::REGIONS, true)) {
                        throw new InvalidArgumentException(self::ACCOUNTS_ACCESS_SHEET."!B{$r}: unknown area \"{$areaRaw}\".");
                    }
                    $yes = fn (string $v): bool => in_array(strtoupper($v), ['YES', 'Y', 'TRUE', '1'], true);
                    $groups = RoleAccessManager::parseCnc($text($sheet, "E{$r}"));
                    if ($groups === null) {
                        throw new InvalidArgumentException(self::ACCOUNTS_ACCESS_SHEET."!E{$r}: CNC must be a combination of CNC Luzon, CNC South Luzon, CNC North Luzon, CNC VisMin.");
                    }
                    $result['accounts'][] = [
                        'row' => $r, 'area' => $area,
                        'lto_admin' => $yes($text($sheet, "C{$r}")),
                        'central_admin' => $yes($text($sheet, "D{$r}")),
                        'cnc_groups' => $groups,
                    ];
                }
            }
        }

        return $result;
    }

    /** @return list<array> preview/apply change entries for role access */
    private function diffRoleAccess(array $roleAccess): array
    {
        $changes = [];
        $dealerRows = $roleAccess['dealers'] ?? [];

        if ($dealerRows !== []) {
            $currentDealers = collect(RoleAccessManager::dealers())->keyBy(fn ($d) => mb_strtoupper($d['branch']));
            $allUsers = User::query()->get();
            $usersByUsername = [];
            $activeDealersByBranch = [];
            foreach ($allUsers as $u) {
                if (filled($u->username)) {
                    $usersByUsername[mb_strtolower(trim((string) $u->username))] = $u;
                }
                if ($u->isDealers() && strtolower(trim((string) $u->status)) === 'active' && filled($u->branch)) {
                    $canonBranch = VehicleBranches::find($u->branch)['branch'] ?? trim((string) $u->branch);
                    $bKey = mb_strtoupper($canonBranch);
                    $activeDealersByBranch[$bKey] ??= [];
                    $activeDealersByBranch[$bKey][] = $u;
                }
            }

            // Pass 1: Identify existing Dealer Admin users being reassigned to a different branch across the sheet.
            $reassignedUserIds = [];
            foreach ($dealerRows as $row) {
                $branchKey = mb_strtoupper((string) $row['branch']);
                foreach ($row['dealer_admins'] ?? [] as $uname) {
                    $uKey = mb_strtolower($uname);
                    $existing = $usersByUsername[$uKey] ?? null;
                    if (! $existing) {
                        continue;
                    }
                    if (! $existing->isDealers()) {
                        $errRow = $row['dealer_admin_rows'][$uKey] ?? $row['row'];
                        throw new InvalidArgumentException(self::DEALERS_ACCESS_SHEET."!E{$errRow}: username \"{$uname}\" already belongs to a {$existing->roleLabel()} account and cannot be assigned as a Dealer Admin.");
                    }
                    $existingCanonBranch = filled($existing->branch)
                        ? mb_strtoupper(VehicleBranches::find($existing->branch)['branch'] ?? trim((string) $existing->branch))
                        : '';
                    $isActive = strtolower(trim((string) $existing->status)) === 'active';
                    if ($existingCanonBranch !== $branchKey || ! $isActive) {
                        $reassignedUserIds[(int) $existing->id] = true;
                    }
                }
            }

            // Pass 2: Emit branch creations, area moves, and Dealer Admin account creations/updates.
            foreach ($dealerRows as $row) {
                $branchKey = mb_strtoupper((string) $row['branch']);
                $isNewBranch = ! empty($row['is_new_branch']);

                if ($isNewBranch) {
                    $changes[] = [
                        'action' => 'add',
                        'kind' => 'role_access_dealer_branch_add',
                        'sheet' => self::DEALERS_ACCESS_SHEET,
                        'cell' => 'Row '.$row['row'],
                        'area' => $row['region'],
                        'target' => $row['label'],
                        'column' => 'New Dealership Branch',
                        'summary' => "New {$row['brand']} branch in {$row['region']}",
                        'payload' => [
                            'branch' => $row['branch'],
                            'label' => $row['label'],
                            'brand' => $row['brand'],
                            'region' => $row['region'],
                        ],
                    ];
                } else {
                    $old = $currentDealers[$branchKey]['region'] ?? VehicleBranches::areaFor($row['branch']);
                    if ($old !== $row['region']) {
                        $changes[] = [
                            'action' => 'edit',
                            'kind' => 'role_access_dealer',
                            'sheet' => self::DEALERS_ACCESS_SHEET,
                            'cell' => 'D'.$row['row'],
                            'area' => $row['region'],
                            'target' => $row['label'],
                            'column' => 'LTO ACCESS',
                            'old_value' => (string) $old,
                            'new_value' => $row['region'],
                            'payload' => ['branch' => $row['branch'], 'region' => $row['region']],
                        ];
                    }
                }

                $desiredUsernames = $row['dealer_admins'] ?? [];
                if ($desiredUsernames === []) {
                    continue;
                }

                $existingBranchDealers = $activeDealersByBranch[$branchKey] ?? [];
                $existingOnBranchByKey = [];
                foreach ($existingBranchDealers as $branchUser) {
                    if (filled($branchUser->username)) {
                        $existingOnBranchByKey[mb_strtolower(trim((string) $branchUser->username))] = $branchUser;
                    }
                }

                $keptExistingIds = [];
                $existingElsewhere = [];
                $brandNewUsernames = [];

                foreach ($desiredUsernames as $uname) {
                    $uKey = mb_strtolower($uname);
                    if (isset($existingOnBranchByKey[$uKey])) {
                        $keptExistingIds[(int) $existingOnBranchByKey[$uKey]->id] = true;
                        continue;
                    }
                    $existing = $usersByUsername[$uKey] ?? null;
                    if ($existing) {
                        $existingElsewhere[] = ['user' => $existing, 'username' => $uname, 'row' => $row['dealer_admin_rows'][$uKey] ?? $row['row']];
                    } else {
                        $brandNewUsernames[] = ['username' => $uname, 'row' => $row['dealer_admin_rows'][$uKey] ?? $row['row']];
                    }
                }

                // Existing Dealer Admin accounts on this branch not kept here and not reassigned elsewhere.
                $unmatchedExisting = array_values(array_filter(
                    $existingBranchDealers,
                    fn (User $u): bool => ! isset($keptExistingIds[(int) $u->id]) && ! isset($reassignedUserIds[(int) $u->id])
                ));

                // Reassign existing Dealer Admin user(s) from another branch (or reactivate inactive ones).
                foreach ($existingElsewhere as $item) {
                    /** @var User $targetUser */
                    $targetUser = $item['user'];
                    $oldSummary = ($targetUser->branch ?: 'Unassigned').' ('.($targetUser->region ?: '—').')';
                    $changes[] = [
                        'action' => 'edit',
                        'kind' => 'role_access_dealer_admin_update',
                        'sheet' => self::DEALERS_ACCESS_SHEET,
                        'cell' => 'E'.$item['row'],
                        'area' => $row['region'],
                        'target' => $targetUser->name.' ('.$targetUser->username.')',
                        'column' => 'Dealer Admin Assignment',
                        'old_value' => $oldSummary,
                        'new_value' => $row['label'].' ('.$row['region'].')',
                        'payload' => [
                            'user_id' => (int) $targetUser->id,
                            'username' => $item['username'],
                            'name' => $row['label'],
                            'branch' => $row['branch'],
                            'brand' => $row['brand'],
                            'region' => $row['region'],
                        ],
                    ];
                }

                // Direct 1-to-1 username rename for a branch's existing Dealer Admin account.
                if (count($unmatchedExisting) === 1 && count($brandNewUsernames) === 1 && $existingElsewhere === []) {
                    $existingTarget = $unmatchedExisting[0];
                    $newItem = $brandNewUsernames[0];
                    $changes[] = [
                        'action' => 'edit',
                        'kind' => 'role_access_dealer_admin_update',
                        'sheet' => self::DEALERS_ACCESS_SHEET,
                        'cell' => 'E'.$newItem['row'],
                        'area' => $row['region'],
                        'target' => $row['label'],
                        'column' => 'Dealer Admin Username',
                        'old_value' => (string) $existingTarget->username,
                        'new_value' => $newItem['username'],
                        'payload' => [
                            'user_id' => (int) $existingTarget->id,
                            'username' => $newItem['username'],
                            'name' => (string) $existingTarget->name,
                            'branch' => $row['branch'],
                            'brand' => $row['brand'],
                            'region' => $row['region'],
                        ],
                    ];
                } else {
                    // Create each newly listed Dealer Admin account for this branch.
                    $defaultDealerPw = User::defaultPasswordForRole(User::ROLE_DEALERS);
                    foreach ($brandNewUsernames as $newItem) {
                        $changes[] = [
                            'action' => 'add',
                            'kind' => 'role_access_dealer_admin_add',
                            'sheet' => self::DEALERS_ACCESS_SHEET,
                            'cell' => 'Row '.$newItem['row'],
                            'area' => $row['region'],
                            'target' => $row['label'].' ('.$newItem['username'].')',
                            'column' => User::ROLE_DEALERS,
                            'summary' => "New Dealer Admin account for {$row['label']} ({$row['brand']}, {$row['region']}) · Default password: {$defaultDealerPw}",
                            'payload' => [
                                'name' => $row['label'],
                                'username' => $newItem['username'],
                                'branch' => $row['branch'],
                                'brand' => $row['brand'],
                                'region' => $row['region'],
                            ],
                        ];
                    }
                }
            }
        }

        // Per-user ACCOUNTS ACCESS diffs (both new user creation and existing user updates)
        $userRows = $roleAccess['user_accounts'] ?? [];
        if ($userRows !== []) {
            $existingIds = array_values(array_filter(array_column($userRows, 'user_id')));
            $usersById = $existingIds !== []
                ? User::query()->whereIn('id', $existingIds)->get()->keyBy('id')
                : collect();

            foreach ($userRows as $row) {
                if (! empty($row['is_new'])) {
                    $areaSummary = count($row['areas']) === count(User::REGIONS)
                        ? 'All Areas'
                        : implode(', ', $row['areas']);
                    $defaultPw = User::defaultPasswordForRole($row['role']);
                    $changes[] = [
                        'action' => 'add',
                        'kind' => 'role_access_user_add',
                        'sheet' => self::ACCOUNTS_ACCESS_SHEET,
                        'cell' => 'Row '.$row['row'],
                        'area' => $areaSummary,
                        'target' => $row['name'].' ('.$row['username'].')',
                        'column' => $row['role'],
                        'summary' => "New {$row['role']} account · Areas: {$areaSummary} · Default password: {$defaultPw}",
                        'payload' => [
                            'name' => $row['name'],
                            'username' => $row['username'],
                            'role' => $row['role'],
                            'areas' => $row['areas'],
                        ],
                    ];
                    continue;
                }

                $user = $usersById->get($row['user_id']);
                if (! $user) {
                    continue;
                }

                $basePayload = [
                    'user_id' => (int) $user->id,
                    'name' => $row['name'],
                    'role' => $row['role'],
                    'areas' => $row['areas'],
                ];
                $areaLabel = count($row['areas']) === count(User::REGIONS)
                    ? 'All Areas'
                    : ($row['areas'] === [] ? 'None' : implode(', ', $row['areas']));

                if (trim((string) $user->name) !== $row['name']) {
                    $changes[] = [
                        'action' => 'edit',
                        'kind' => 'role_access_user',
                        'sheet' => self::ACCOUNTS_ACCESS_SHEET,
                        'cell' => 'B'.$row['row'],
                        'area' => $areaLabel,
                        'target' => $user->name.' ('.$row['username'].')',
                        'column' => 'Account Name',
                        'old_value' => (string) $user->name,
                        'new_value' => $row['name'],
                        'payload' => $basePayload,
                    ];
                }

                if ($user->roleLabel() !== $row['role']) {
                    $changes[] = [
                        'action' => 'edit',
                        'kind' => 'role_access_user',
                        'sheet' => self::ACCOUNTS_ACCESS_SHEET,
                        'cell' => 'D'.$row['row'],
                        'area' => $areaLabel,
                        'target' => $row['name'].' ('.$row['username'].')',
                        'column' => 'Role',
                        'old_value' => $user->roleLabel(),
                        'new_value' => $row['role'],
                        'payload' => $basePayload,
                    ];
                }

                $currentAreas = $user->accessibleAreas();
                $newAreas = $row['areas'];
                if ($currentAreas !== $newAreas) {
                    $currentSet = array_flip($currentAreas);
                    $newSet = array_flip($newAreas);
                    foreach ($row['area_cols'] as $area => $colLetter) {
                        $had = isset($currentSet[$area]);
                        $has = isset($newSet[$area]);
                        if ($had === $has) {
                            continue;
                        }
                        $changes[] = [
                            'action' => 'edit',
                            'kind' => 'role_access_user',
                            'sheet' => self::ACCOUNTS_ACCESS_SHEET,
                            'cell' => $colLetter.$row['row'],
                            'area' => $area,
                            'target' => $row['name'].' ('.$row['username'].')',
                            'column' => $row['role'].' Access',
                            'old_value' => $had ? 'Yes' : 'No',
                            'new_value' => $has ? 'Yes' : 'No',
                            'payload' => $basePayload,
                        ];
                    }
                }
            }
        }

        // Legacy ACCOUNTS ACCESS diffs
        $current = RoleAccessManager::accounts();
        foreach ($roleAccess['accounts'] ?? [] as $row) {
            $cur = $current[$row['area']];
            $fields = [
                'lto_admin' => ['LTO ADMIN', 'C', $cur['lto_admin'] ? 'YES' : 'NO', $row['lto_admin'] ? 'YES' : 'NO'],
                'central_admin' => ['CENTRAL ADMIN', 'D', $cur['central_admin'] ? 'YES' : 'NO', $row['central_admin'] ? 'YES' : 'NO'],
                'cnc_groups' => ['CNC', 'E', RoleAccessManager::cncText($cur['cnc_groups']) ?: '—', RoleAccessManager::cncText($row['cnc_groups']) ?: '—'],
            ];
            foreach ($fields as $field => [$label, $col, $oldText, $newText]) {
                if ($oldText === $newText) {
                    continue;
                }
                $changes[] = [
                    'action' => 'edit', 'kind' => 'role_access_account',
                    'sheet' => self::ACCOUNTS_ACCESS_SHEET, 'cell' => $col.$row['row'],
                    'area' => $row['area'], 'target' => 'Account Access', 'column' => $label,
                    'old_value' => $oldText, 'new_value' => $newText,
                    'payload' => [
                        'area' => $row['area'], 'field' => $field,
                        'lto_admin' => $row['lto_admin'], 'central_admin' => $row['central_admin'], 'cnc_groups' => $row['cnc_groups'],
                    ],
                ];
            }
        }

        return $changes;
    }

    /**
     * Populate Sheet 0 ("LTO FEES") matching LTO_Fees_All_Brands.xlsx.
     *
     * @param  array<int, array{brand: string, variant: string, lto_fee: float, key: string}>  $rows
     */
    private function populateLtoFeesSheet(Worksheet $sheet, array $rows): void
    {
        $sheet->setShowGridlines(true);
        $sheet->setCellValue('B3', 'BRAND');
        $sheet->setCellValue('C3', 'VARIANT');
        $sheet->setCellValue('D3', 'LTO FEES');
        $sheet->getRowDimension(3)->setRowHeight(21.6);

        $rowNum = 4;
        foreach ($rows as $entry) {
            $sheet->setCellValueExplicit("B{$rowNum}", $entry['brand'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("C{$rowNum}", $entry['variant'], DataType::TYPE_STRING);
            $sheet->setCellValue("D{$rowNum}", round((float) $entry['lto_fee'], 2));
            $rowNum++;
        }

        $lastRow = max(4, $rowNum - 1) + self::LTO_FEES_BUFFER_ROWS;

        $this->applyHeaderStyle($sheet, 'B3:D3', 11);
        $this->applyTableBodyBorders($sheet, "B4:D{$lastRow}", 11, false);
        $sheet->getStyle("D4:D{$lastRow}")->getNumberFormat()->setFormatCode(self::NUMBER_FORMAT_CURRENCY);

        $sheet->getColumnDimension('A')->setWidth(4.55);
        $sheet->getColumnDimension('B')->setWidth(23.33);
        $sheet->getColumnDimension('C')->setWidth(55.78);
        $sheet->getColumnDimension('D')->setWidth(19.78);
        $sheet->freezePane('B4');
    }

    /**
     * Populate Sheet 1 ("PAYEE") matching LTO_Fees_All_Brands.xlsx.
     *
     * @param  array<int, array{area: string, channel: string, payee_name: string, sort_order: int}>  $payees
     * @param  array<int, string>  $areas
     */
    private function populatePayeeSheet(Worksheet $sheet, array $payees, array $areas): void
    {
        $sheet->setShowGridlines(true);
        $sheet->setCellValue('B3', 'PAYEE NAME');
        $sheet->setCellValue('C3', 'PAYEE CLASSIFICATION');

        $areaColMap = [];
        $colIdx = 4; // Column D
        foreach ($areas as $area) {
            $colLetter = Coordinate::stringFromColumnIndex($colIdx);
            $label = RfpRates::workbookAreaLabel($area);
            $sheet->setCellValue("{$colLetter}3", $label);
            $areaColMap[$area] = $colLetter;
            $sheet->getColumnDimension($colLetter)->setWidth($label === 'CAGAYAN DE ORO' ? 15.11 : max(13.0, strlen($label) + 3));
            $colIdx++;
        }
        $lastCol = Coordinate::stringFromColumnIndex(max(3, $colIdx - 1));
        $sheet->getRowDimension(3)->setRowHeight(21.0);

        // Group payees by (channel, payee_name): LIAISON rows first, then 3RD-PARTY rows
        $grouped = [];
        foreach ([FeePayee::CHANNEL_LTO, FeePayee::CHANNEL_THIRD_PARTY] as $channelOrder) {
            foreach ($payees as $p) {
                if ($p['channel'] !== $channelOrder) {
                    continue;
                }
                $name = trim((string) $p['payee_name']);
                if ($name === '') {
                    continue;
                }
                $key = $channelOrder.'|'.strtoupper($name);
                if (! isset($grouped[$key])) {
                    $grouped[$key] = [
                        'name' => $name,
                        'classification' => $channelOrder === FeePayee::CHANNEL_THIRD_PARTY ? '3RD-PARTY' : 'LIAISON',
                        'areas' => [],
                    ];
                }
                $grouped[$key]['areas'][$p['area']] = true;
            }
        }

        $rowNum = 4;
        foreach ($grouped as $entry) {
            $sheet->setCellValueExplicit("B{$rowNum}", $entry['name'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("C{$rowNum}", $entry['classification'], DataType::TYPE_STRING);
            foreach ($areas as $area) {
                if (isset($entry['areas'][$area])) {
                    $col = $areaColMap[$area];
                    $sheet->setCellValueExplicit("{$col}{$rowNum}", 'Yes', DataType::TYPE_STRING);
                }
            }
            $sheet->getRowDimension($rowNum)->setRowHeight(18.45);
            $rowNum++;
        }

        $lastRow = max(4, $rowNum - 1) + self::TABLE_BUFFER_ROWS;
        for ($r = $rowNum; $r <= $lastRow; $r++) {
            $sheet->getRowDimension($r)->setRowHeight(18.45);
        }

        $this->applyHeaderStyle($sheet, "B3:{$lastCol}3", 10);
        $this->applyTableBodyBorders($sheet, "B4:{$lastCol}{$lastRow}", 10, true);

        $sheet->getColumnDimension('A')->setWidth(4.55);
        $sheet->getColumnDimension('B')->setWidth(22.78);
        $sheet->getColumnDimension('C')->setWidth(19.44);
    }

    /**
     * Populate Sheet 2 ("IH MISC SOP") matching LTO_Fees_All_Brands.xlsx.
     *
     * @param  array<string, array{area: string, pnp_fee: float, misc_fee: float, pnp_sop: float, lto_sop: float, lto_convenience_fee: float}>  $ihRates
     * @param  array<int, string>  $areas
     */
    private function populateIhMiscSopSheet(Worksheet $sheet, array $ihRates, array $areas): void
    {
        $sheet->setShowGridlines(true);
        foreach (self::IH_MISC_SOP_HEADERS as $idx => $header) {
            $col = Coordinate::stringFromColumnIndex($idx + 2); // B..G
            $sheet->setCellValue("{$col}3", $header);
        }
        $sheet->getRowDimension(3)->setRowHeight(22.5);

        $rowNum = 4;
        foreach ($areas as $area) {
            $rate = $ihRates[$area] ?? [
                'pnp_fee' => 200.00,
                'misc_fee' => 0.00,
                'pnp_sop' => 0.00,
                'lto_sop' => 0.00,
                'lto_convenience_fee' => 60.00,
            ];
            $sheet->setCellValueExplicit("B{$rowNum}", RfpRates::workbookAreaLabel($area), DataType::TYPE_STRING);
            $sheet->setCellValue("C{$rowNum}", round((float) $rate['pnp_fee'], 2));
            $this->setOptionalAmount($sheet, "D{$rowNum}", (float) $rate['misc_fee']);
            $sheet->setCellValue("E{$rowNum}", round((float) $rate['pnp_sop'], 2));
            $sheet->setCellValue("F{$rowNum}", round((float) $rate['lto_sop'], 2));
            $sheet->setCellValue("G{$rowNum}", round((float) $rate['lto_convenience_fee'], 2));
            $sheet->getRowDimension($rowNum)->setRowHeight(22.5);
            $rowNum++;
        }

        $lastRow = max(4, $rowNum - 1) + self::TABLE_BUFFER_ROWS;
        for ($r = $rowNum; $r <= $lastRow; $r++) {
            $sheet->getRowDimension($r)->setRowHeight(22.5);
        }

        $this->applyHeaderStyle($sheet, 'B3:G3', 11);
        $this->applyTableBodyBorders($sheet, "B4:G{$lastRow}", 11, true);

        $sheet->getColumnDimension('A')->setWidth(8.78);
        $sheet->getColumnDimension('B')->setWidth(20.44);
        foreach (['C', 'D', 'E', 'F', 'G'] as $col) {
            $sheet->getColumnDimension($col)->setWidth(16.55);
        }
    }

    /**
     * Populate Sheet 3 ("RPH SERV FEE") or an additional "<PAYEE> SERV FEE" sheet matching LTO_Fees_All_Brands.xlsx.
     *
     * @param  array<string, array{area: string, service_fee: float, convenience_fee: float}>  $tpRates
     * @param  array<int, string>  $areas
     */
    private function populateThirdPartyServFeeSheet(Worksheet $sheet, array $tpRates, array $areas): void
    {
        $sheet->setShowGridlines(true);
        foreach (self::RPH_SERV_FEE_HEADERS as $idx => $header) {
            $col = Coordinate::stringFromColumnIndex($idx + 2); // B..D
            $sheet->setCellValue("{$col}3", $header);
        }
        $sheet->getRowDimension(3)->setRowHeight(22.5);

        $rowNum = 4;
        foreach ($areas as $area) {
            $rate = $tpRates[$area] ?? [
                'service_fee' => 0.00,
                'convenience_fee' => 60.00,
            ];
            $sheet->setCellValueExplicit("B{$rowNum}", RfpRates::workbookAreaLabel($area), DataType::TYPE_STRING);
            $this->setOptionalAmount($sheet, "C{$rowNum}", (float) $rate['service_fee']);
            $sheet->setCellValue("D{$rowNum}", round((float) $rate['convenience_fee'], 2));
            $sheet->getRowDimension($rowNum)->setRowHeight(22.5);
            $rowNum++;
        }

        $lastRow = max(4, $rowNum - 1) + self::TABLE_BUFFER_ROWS;
        for ($r = $rowNum; $r <= $lastRow; $r++) {
            $sheet->getRowDimension($r)->setRowHeight(22.5);
        }

        $this->applyHeaderStyle($sheet, 'B3:D3', 11);
        $this->applyTableBodyBorders($sheet, "B4:D{$lastRow}", 11, true);

        $sheet->getColumnDimension('A')->setWidth(8.78);
        $sheet->getColumnDimension('B')->setWidth(20.44);
        $sheet->getColumnDimension('C')->setWidth(18.22);
        $sheet->getColumnDimension('D')->setWidth(17.22);
    }

    private function applyHeaderStyle(Worksheet $sheet, string $range, int $fontSize): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'font' => [
                'name' => 'Calibri',
                'size' => $fontSize,
                'bold' => true,
                'color' => ['argb' => 'FF000000'],
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['argb' => self::HEADER_FILL_COLOR],
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['argb' => 'FF000000'],
                ],
            ],
        ]);
    }

    private function applyTableBodyBorders(Worksheet $sheet, string $range, int $fontSize, bool $centered): void
    {
        $style = [
            'font' => [
                'name' => 'Calibri',
                'size' => $fontSize,
                'bold' => false,
                'color' => ['argb' => 'FF000000'],
            ],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['argb' => 'FF000000'],
                ],
            ],
        ];
        if ($centered) {
            $style['alignment'] = [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
            ];
        }
        $sheet->getStyle($range)->applyFromArray($style);
    }

    private function setOptionalAmount(Worksheet $sheet, string $cell, float $amount): void
    {
        if (round($amount, 2) > 0) {
            $sheet->setCellValue($cell, round($amount, 2));
        }
    }

    public function signWorkbook(Spreadsheet $spreadsheet): void
    {
        $sheetNames = [];
        foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
            $sheetNames[] = $sheet->getTitle();
        }
        $subject = trim((string) $spreadsheet->getProperties()->getSubject());
        $payload = self::TEMPLATE_MARKER.'|'.$subject.'|'.implode(',', $sheetNames);
        $signature = hash_hmac('sha256', $payload, (string) config('app.key'));

        $props = $spreadsheet->getProperties();
        $props->setCreator('Gateway New Vehicle Registration System');
        $props->setCategory(self::TEMPLATE_MARKER);
        $props->setKeywords($signature);
    }

    public function previewImport(UploadedFile $file, ?User $user = null): array
    {
        try {
            $verified = $this->verifyAndPreview($file);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                'fee_file' => [$e->getMessage()],
            ]);
        }
        try {
            app(EmergencyUploadBackup::class)->capture($file, 'fee-imports');
        } catch (Throwable $exception) {
            report($exception);
            throw ValidationException::withMessages(['fee_file' => 'The workbook backup could not be saved. Try uploading the workbook again.']);
        }

        $changes = $verified['changes'];
        $newBrands = $verified['new_brands'] ?? [];
        $newAreas = $verified['new_areas'] ?? [];
        $unrecognizedEntries = $verified['unrecognized_entries'] ?? [];

        $adds = array_values(array_filter($changes, fn ($c) => $c['action'] === 'add'));
        $edits = array_values(array_filter($changes, fn ($c) => $c['action'] === 'edit'));
        $deletes = array_values(array_filter($changes, fn ($c) => $c['action'] === 'delete'));

        $counts = [
            'adds' => count($adds),
            'edits' => count($edits),
            'deletes' => count($deletes),
            'new_brands' => count($newBrands),
            'new_areas' => count($newAreas),
            'unrecognized' => count($unrecognizedEntries),
        ];

        $token = (string) Str::uuid();
        $userId = (int) ($user?->id ?? 0);
        $filename = $file->getClientOriginalName() ?: 'Fee Schedule Template.xlsx';
        Cache::put($this->cacheKey($userId, $token), [
            'changes' => $changes,
            'counts' => $counts,
            'filename' => $filename,
            'new_brands' => $newBrands,
            'new_areas' => $newAreas,
            'unrecognized_entries' => $unrecognizedEntries,
        ], now()->addMinutes(30));

        return [
            'token' => $token,
            'filename' => $filename,
            'has_changes' => count($changes) > 0,
            'counts' => $counts,
            'adds' => $adds,
            'edits' => $edits,
            'deletes' => $deletes,
            'changes' => $changes,
            'new_brands' => $newBrands,
            'new_areas' => $newAreas,
            'unrecognized_entries' => $unrecognizedEntries,
            'has_unrecognized' => count($unrecognizedEntries) > 0,
            'requires_brand_confirmation' => count($newBrands) > 0,
        ];
    }

    public function getImportPreview(string $token, ?User $user = null): ?array
    {
        $userId = (int) ($user?->id ?? 0);
        $key = $this->cacheKey($userId, $token);
        $cached = Cache::get($key);
        if (! is_array($cached) || ! isset($cached['changes'])) {
            return null;
        }

        return $cached;
    }

    /**
     * @param  array<int, string>|null  $approvedNewBrands  Explicit list of newly inputted brands approved by the user.
     */
    public function applyImport(string $token, ?User $user = null, ?array $approvedNewBrands = null): array
    {
        $userId = (int) ($user?->id ?? 0);
        $key = $this->cacheKey($userId, $token);
        $cached = Cache::get($key);

        if (! is_array($cached) || ! isset($cached['changes'])) {
            throw ValidationException::withMessages([
                'token' => ['The import preview session has expired or was cancelled. Please re-upload the template.'],
            ]);
        }

        $newBrands = $cached['new_brands'] ?? [];
        $changesToApply = $cached['changes'];
        $appliedNewBrands = [];
        $skippedNewBrands = [];

        if (! empty($newBrands)) {
            $detectedNames = array_values(array_map(fn ($b) => VehicleBrands::normalize((string) ($b['brand'] ?? '')), $newBrands));
            if ($approvedNewBrands === null) {
                throw ValidationException::withMessages([
                    'approved_new_brands' => [
                        'Please confirm whether you want to add the newly inputted brand(s): '.implode(', ', $detectedNames).'.',
                    ],
                ]);
            }

            $approvedLookup = array_fill_keys(
                array_filter(array_map(fn ($b) => VehicleBrands::normalize((string) $b), $approvedNewBrands)),
                true
            );

            foreach ($detectedNames as $brandName) {
                if (isset($approvedLookup[$brandName])) {
                    $appliedNewBrands[] = $brandName;
                } else {
                    $skippedNewBrands[] = $brandName;
                }
            }

            $changesToApply = array_values(array_filter($changesToApply, function (array $change) use ($approvedLookup): bool {
                if (empty($change['is_new_brand'])) {
                    return true;
                }
                $brandName = VehicleBrands::normalize((string) ($change['new_brand_name'] ?? $change['brand'] ?? ''));

                return isset($approvedLookup[$brandName]);
            }));
        }

        Cache::forget($key);

        $this->applyChanges($changesToApply, $user?->id);

        return [
            'adds' => count(array_filter($changesToApply, fn ($c) => $c['action'] === 'add')),
            'edits' => count(array_filter($changesToApply, fn ($c) => $c['action'] === 'edit')),
            'deletes' => count(array_filter($changesToApply, fn ($c) => $c['action'] === 'delete')),
            'applied_new_brands' => $appliedNewBrands,
            'skipped_new_brands' => $skippedNewBrands,
        ];
    }

    public function cancelImport(string $token, ?User $user = null): void
    {
        $userId = (int) ($user?->id ?? 0);
        Cache::forget($this->cacheKey($userId, $token));
    }

    private function cacheKey(int $userId, string $token): string
    {
        return "fee_import_preview:{$userId}:{$token}";
    }

    public function verifyAndPreview(UploadedFile $file): array
    {
        $path = $file->getRealPath();
        if (! $path || ! is_file($path)) {
            throw new InvalidArgumentException('Uploaded file could not be read.');
        }

        try {
            $reader = IOFactory::createReaderForFile($path);
            $spreadsheet = $reader->load($path);
        } catch (\Throwable) {
            throw new InvalidArgumentException('The uploaded file is not a valid Excel (.xlsx) workbook.');
        }

        try {
            $this->assertValidTemplate($spreadsheet);
            $parsed = $this->parseWorkbook($spreadsheet);
            $diffs = $this->computeDiffs($parsed);

            return [
                'changes' => $diffs['changes'],
                'summary' => $diffs['summary'],
                'new_brands' => $diffs['new_brands'] ?? [],
                'new_areas' => $diffs['new_areas'] ?? [],
                'unrecognized_entries' => $parsed['unrecognized_entries'] ?? [],
            ];
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
    }

    private function findSheetCaseInsensitiveOrNull(Spreadsheet $spreadsheet, string $title): ?Worksheet
    {
        foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
            if (strcasecmp(trim($sheet->getTitle()), trim($title)) === 0) {
                return $sheet;
            }
        }

        return null;
    }

    /**
     * Extract optional export scope metadata (SCOPE:BRAND=...;AREA=...) from workbook subject.
     *
     * @return array{brand: ?string, area: ?string}
     */
    private function extractExportScope(Spreadsheet $spreadsheet): array
    {
        $subject = trim((string) $spreadsheet->getProperties()->getSubject());
        $scope = ['brand' => null, 'area' => null];
        if (preg_match('/SCOPE:BRAND=([^;]+);AREA=(.+)$/i', $subject, $m)) {
            $b = trim($m[1]);
            $a = trim($m[2]);
            if (strcasecmp($b, 'ALL') !== 0 && $b !== '') {
                $scope['brand'] = VehicleBrands::normalize($b);
            }
            if (strcasecmp($a, 'ALL') !== 0 && $a !== '') {
                $scope['area'] = RfpRates::canonicalArea($a);
            }
        }

        return $scope;
    }

    private function assertValidTemplate(Spreadsheet $spreadsheet): void
    {
        $props = $spreadsheet->getProperties();
        $category = trim((string) $props->getCategory());
        $keywords = trim((string) $props->getKeywords());
        $subject = trim((string) $props->getSubject());

        $sheetNames = [];
        foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
            $sheetNames[] = $sheet->getTitle();
        }

        $expectedV2 = hash_hmac('sha256', self::TEMPLATE_MARKER.'|'.$subject.'|'.implode(',', $sheetNames), (string) config('app.key'));
        $expectedV1 = hash_hmac('sha256', self::LEGACY_TEMPLATE_MARKER.'|'.implode(',', $sheetNames), (string) config('app.key'));

        $isSigned = ($category === self::TEMPLATE_MARKER && hash_equals($expectedV2, $keywords))
            || ($category === self::LEGACY_TEMPLATE_MARKER && hash_equals($expectedV1, $keywords));
        $isOriginalUploaded = (strcasecmp(trim((string) $props->getCreator()), 'ADMIN') === 0 || strcasecmp($category, 'SCHEDULED_FEES') === 0);

        if (! $isSigned && ! $isOriginalUploaded) {
            throw new InvalidArgumentException(
                'Only system-exported Fee Schedule templates are accepted. Please export the current Fee Schedule Template from the system first before importing.'
            );
        }

        $ltoFeesSheet = $this->findSheetCaseInsensitiveOrNull($spreadsheet, self::LTO_FEES_SHEET);
        $payeeSheet = $this->findSheetCaseInsensitiveOrNull($spreadsheet, self::PAYEE_SHEET);
        $ihSheet = $this->findSheetCaseInsensitiveOrNull($spreadsheet, self::IH_MISC_SOP_SHEET);
        $rphSheet = $this->findSheetCaseInsensitiveOrNull($spreadsheet, self::RPH_SERV_FEE_SHEET);

        if (! $ltoFeesSheet) {
            throw new InvalidArgumentException('Invalid template structure: missing the "LTO FEES" worksheet.');
        }
        if (! $payeeSheet) {
            throw new InvalidArgumentException('Invalid template structure: missing the "PAYEE" worksheet.');
        }
        if (! $ihSheet) {
            throw new InvalidArgumentException('Invalid template structure: missing the "IH MISC SOP" worksheet.');
        }
        if (! $rphSheet) {
            throw new InvalidArgumentException('Invalid template structure: missing the "RPH SERV FEE" worksheet.');
        }

        // Validate no unrecognized worksheets exist (allow the 4 core sheets + optional "<PAYEE> SERV FEE" sheets)
        foreach ($sheetNames as $name) {
            $trimmed = trim($name);
            if (strcasecmp($trimmed, self::LTO_FEES_SHEET) === 0
                || strcasecmp($trimmed, self::PAYEE_SHEET) === 0
                || strcasecmp($trimmed, self::IH_MISC_SOP_SHEET) === 0
                || strcasecmp($trimmed, self::RPH_SERV_FEE_SHEET) === 0
                || strcasecmp($trimmed, self::DEALERS_ACCESS_SHEET) === 0
                || strcasecmp($trimmed, self::ACCOUNTS_ACCESS_SHEET) === 0) {
                continue;
            }
            if (preg_match('/^(.+?)\s+SERV\s+FEE$/i', $trimmed)) {
                continue;
            }
            throw new InvalidArgumentException("Invalid template structure: unrecognized worksheet \"{$name}\".");
        }

        // Validate exact Row 3 headers on LTO FEES (B3:D3)
        $actualLtoHeaders = $this->readHeaderRow($ltoFeesSheet, 3, 2, 4);
        if ($actualLtoHeaders !== self::LTO_FEES_HEADERS) {
            throw new InvalidArgumentException('Invalid template structure: "LTO FEES" worksheet headers (B3:D3) must be BRAND, VARIANT, and LTO FEES.');
        }

        // Validate exact Row 3 fixed headers on PAYEE (B3:C3)
        $actualPayeeFixed = $this->readHeaderRow($payeeSheet, 3, 2, 3);
        if ($actualPayeeFixed !== self::PAYEE_FIXED_HEADERS) {
            throw new InvalidArgumentException('Invalid template structure: "PAYEE" worksheet headers (B3:C3) must be PAYEE NAME and PAYEE CLASSIFICATION.');
        }

        // Validate exact Row 3 headers on IH MISC SOP (B3:G3)
        $actualIhHeaders = $this->readHeaderRow($ihSheet, 3, 2, 7);
        if ($actualIhHeaders !== self::IH_MISC_SOP_HEADERS) {
            throw new InvalidArgumentException('Invalid template structure: "IH MISC SOP" worksheet headers (B3:G3) must be REGION, PNP FEE, MISC, PNP(SOP), LTO(SOP), and CONVENIENCE FEE.');
        }

        // Validate exact Row 3 headers on RPH SERV FEE and any extra <PAYEE> SERV FEE sheets (B3:D3)
        foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
            $title = trim($sheet->getTitle());
            if (strcasecmp($title, self::RPH_SERV_FEE_SHEET) === 0 || preg_match('/^(.+?)\s+SERV\s+FEE$/i', $title)) {
                $actualTpHeaders = $this->readHeaderRow($sheet, 3, 2, 4);
                if ($actualTpHeaders !== self::RPH_SERV_FEE_HEADERS) {
                    throw new InvalidArgumentException("Invalid template structure: \"{$title}\" worksheet headers (B3:D3) must be REGION, SERVICE FEE, and CONVENIENCE FEE.");
                }
            }
        }
    }

    /** @return array<int, string> */
    private function readHeaderRow(Worksheet $sheet, int $row, int $startCol, int $endCol): array
    {
        $headers = [];
        for ($c = $startCol; $c <= $endCol; $c++) {
            $coord = Coordinate::stringFromColumnIndex($c).$row;
            $headers[] = strtoupper(trim(preg_replace('/\s+/u', ' ', (string) $sheet->getCell($coord)->getValue()) ?? ''));
        }

        return $headers;
    }

    private function parseWorkbook(Spreadsheet $spreadsheet): array
    {
        $this->ensureDefaultPayees();

        $scope = $this->extractExportScope($spreadsheet);
        $validAreas = array_keys(RfpRates::all());
        $unrecognizedEntries = [];

        $ltoFeesSheet = $this->findSheetCaseInsensitiveOrNull($spreadsheet, self::LTO_FEES_SHEET);
        $payeeSheet = $this->findSheetCaseInsensitiveOrNull($spreadsheet, self::PAYEE_SHEET);
        $ihSheet = $this->findSheetCaseInsensitiveOrNull($spreadsheet, self::IH_MISC_SOP_SHEET);
        $rphSheet = $this->findSheetCaseInsensitiveOrNull($spreadsheet, self::RPH_SERV_FEE_SHEET);

        // 1. Parse PAYEE sheet
        $parsedPayee = $this->parsePayeeSheet($payeeSheet, $validAreas, $unrecognizedEntries);

        // 2. Parse IH MISC SOP sheet
        $parsedIh = $this->parseIhMiscSopSheet($ihSheet, $validAreas, $unrecognizedEntries);

        // 3. Parse RPH SERV FEE sheet + any extra "<PAYEE> SERV FEE" sheets
        $parsedRph = $this->parseThirdPartyServFeeSheet($rphSheet, $validAreas, $unrecognizedEntries);

        $extraThirdPartySheets = [];
        $payeeNamesByTitle = [];
        foreach ($parsedPayee['rows'] as $pRow) {
            if ($pRow['channel'] === FeePayee::CHANNEL_THIRD_PARTY) {
                $payeeNamesByTitle[strtoupper(self::thirdPartySheetTitle($pRow['payee_name']))] = $pRow['payee_name'];
            }
        }
        foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
            $title = trim($sheet->getTitle());
            if (strcasecmp($title, self::RPH_SERV_FEE_SHEET) !== 0 && preg_match('/^(.+?)\s+SERV\s+FEE$/i', $title, $m)) {
                $providerName = $payeeNamesByTitle[strtoupper($title)] ?? trim($m[1]);
                $extraThirdPartySheets[strtoupper($providerName)] = [
                    'payee_name' => $providerName,
                    'sheet_title' => $title,
                    'parsed' => $this->parseThirdPartyServFeeSheet($sheet, $validAreas, $unrecognizedEntries),
                ];
            }
        }

        // 4. Parse LTO FEES sheet
        $parsedLtoFees = $this->parseLtoFeesSheet($ltoFeesSheet, $scope['brand'], $unrecognizedEntries);

        // 5. Cross-sheet area completeness validation
        $payeeAreas = array_keys($parsedPayee['areas']);
        $ihAreas = array_keys($parsedIh['rows']);
        $rphAreas = array_keys($parsedRph['rows']);
        $allMentionedAreas = array_values(array_unique([...$payeeAreas, ...$ihAreas, ...$rphAreas]));
        $newAreas = [];

        foreach ($allMentionedAreas as $area) {
            $isNew = ! in_array($area, $validAreas, true);
            $inPayee = isset($parsedPayee['areas'][$area]);
            $inIh = isset($parsedIh['rows'][$area]);
            $inRph = isset($parsedRph['rows'][$area]);

            $missingSheets = [];
            if (! $inPayee) {
                $missingSheets[] = self::PAYEE_SHEET;
            }
            if (! $inIh) {
                $missingSheets[] = self::IH_MISC_SOP_SHEET;
            }
            if (! $inRph) {
                $missingSheets[] = self::RPH_SERV_FEE_SHEET;
            }

            if ($isNew) {
                if ($missingSheets !== []) {
                    throw new InvalidArgumentException(
                        "New area \"{$area}\" is incomplete: it must be added inside the bordered table on PAYEE, IH MISC SOP, and RPH SERV FEE. Missing on: ".implode(', ', $missingSheets).'.'
                    );
                }
                if (empty($parsedPayee['by_area_channel'][$area][FeePayee::CHANNEL_LTO])) {
                    throw new InvalidArgumentException(
                        "New area \"{$area}\" on \"PAYEE\" must have at least one LIAISON payee marked \"Yes\"."
                    );
                }
                if (empty($parsedPayee['by_area_channel'][$area][FeePayee::CHANNEL_THIRD_PARTY])) {
                    throw new InvalidArgumentException(
                        "New area \"{$area}\" on \"PAYEE\" must have at least one 3RD-PARTY payee marked \"Yes\"."
                    );
                }
                $newAreas[$area] = [
                    'area' => $area,
                    'cell' => $parsedPayee['areas'][$area]['cell'] ?? $parsedIh['rows'][$area]['cell'],
                    'ih' => $parsedIh['rows'][$area],
                    'rph' => $parsedRph['rows'][$area],
                ];
            } elseif ($missingSheets !== []) {
                throw new InvalidArgumentException(
                    "Area \"{$area}\" is missing required entries on: ".implode(', ', $missingSheets).'. Every included area must be present inside the bordered tables on PAYEE, IH MISC SOP, and RPH SERV FEE.'
                );
            }
        }

        // Determine scoped areas for diffing
        $scopedAreas = $scope['area'] !== null
            ? array_values(array_unique([$scope['area'], ...$allMentionedAreas]))
            : $allMentionedAreas;

        return [
            'scope' => $scope,
            'scoped_areas' => $scopedAreas,
            'new_areas' => $newAreas,
            'lto_fees' => $parsedLtoFees,
            'payee' => $parsedPayee,
            'ih_rates' => $parsedIh['rows'],
            'rph_rates' => $parsedRph['rows'],
            'extra_tp_sheets' => $extraThirdPartySheets,
            'role_access' => $this->parseRoleAccessSheets($spreadsheet),
            'unrecognized_entries' => $unrecognizedEntries,
        ];
    }

    private function parseLtoFeesSheet(Worksheet $sheet, ?string $scopedBrand, array &$unrecognizedEntries): array
    {
        $mergeMap = $this->buildMergeMap($sheet);
        $highestRow = $sheet->getHighestRow();
        $lastTableRow = $this->findContiguousBorderedRowEnd($sheet, 4, $highestRow, 2, 4, $mergeMap);

        $this->scanUnrecognizedOutsideTable($sheet, 3, 2, 4, $lastTableRow, $unrecognizedEntries);

        $existingBrands = array_fill_keys(
            array_map(static fn (string $b): string => VehicleBrands::normalize($b), VehicleBrands::allOptions()),
            true
        );
        if (RfpRates::tableExists('model_fee_references')) {
            foreach (ModelFeeReference::query()->distinct()->pluck('brand') as $dbBrand) {
                $norm = VehicleBrands::normalize((string) $dbBrand);
                if ($norm !== '') {
                    $existingBrands[$norm] = true;
                }
            }
        }

        $entries = [];
        $parsedBrands = [];
        for ($r = 4; $r <= $lastTableRow; $r++) {
            $rawBrand = trim((string) ($this->readCellWithMerge($sheet, 2, $r, $mergeMap) ?? ''));
            $rawVariant = trim(preg_replace('/\s+/u', ' ', (string) ($this->readCellWithMerge($sheet, 3, $r, $mergeMap) ?? '')) ?? '');
            $rawLto = $this->readCellWithMerge($sheet, 4, $r, $mergeMap);
            $hasLto = $rawLto !== null && trim((string) $rawLto) !== '';

            if ($rawBrand === '' && $rawVariant === '' && ! $hasLto) {
                continue;
            }

            if ($rawBrand === '') {
                throw new InvalidArgumentException("Missing BRAND on \"LTO FEES\" row {$r} (cell B{$r}). All columns (BRAND, VARIANT, LTO FEES) are required.");
            }
            if ($rawVariant === '') {
                throw new InvalidArgumentException("Missing VARIANT on \"LTO FEES\" row {$r} (cell C{$r}) for {$rawBrand}. All columns (BRAND, VARIANT, LTO FEES) are required.");
            }

            $normalizedBrand = VehicleBrands::normalize($rawBrand);
            if ($normalizedBrand === '') {
                throw new InvalidArgumentException("Invalid BRAND \"{$rawBrand}\" on \"LTO FEES\" row {$r} (cell B{$r}).");
            }

            $ltoFee = $this->readRequiredNumericCell($sheet, 4, $r, $mergeMap);
            if ($ltoFee === null || $ltoFee < 0) {
                throw new InvalidArgumentException("Missing or invalid LTO FEES on \"LTO FEES\" row {$r} (cell D{$r}) for {$normalizedBrand} {$rawVariant}.");
            }

            // If this workbook was exported for a single existing brand, reject other existing brands
            // while still allowing brand-new brands (which trigger the Yes/No confirmation prompt).
            if ($scopedBrand !== null && $normalizedBrand !== $scopedBrand && isset($existingBrands[$normalizedBrand])) {
                throw new InvalidArgumentException(
                    "Brand \"{$normalizedBrand}\" on \"LTO FEES\" row {$r} is outside this single-brand export ({$scopedBrand}). Export all brands to edit multiple existing brands."
                );
            }

            // Ensure variant does not explicitly belong to another brand (e.g. putting a HONDA variant under MG)
            $detectedBrand = VehicleBrands::detectBrand($rawVariant);
            if ($detectedBrand !== '' && $detectedBrand !== $normalizedBrand) {
                throw new InvalidArgumentException(
                    "Variant \"{$rawVariant}\" on \"LTO FEES\" row {$r} belongs to {$detectedBrand}, not {$normalizedBrand}."
                );
            }

            $idKey = self::variantIdentityKey($normalizedBrand, $rawVariant);
            if (isset($entries[$idKey])) {
                if (round($entries[$idKey]['lto_fee'], 2) !== round($ltoFee, 2)) {
                    throw new InvalidArgumentException(
                        "Duplicate variant \"{$rawVariant}\" for {$normalizedBrand} on \"LTO FEES\" row {$r} has conflicting LTO FEES (".number_format($entries[$idKey]['lto_fee'], 2).' vs '.number_format($ltoFee, 2).').'
                    );
                }
                continue;
            }

            $entries[$idKey] = [
                'row' => $r,
                'brand' => $normalizedBrand,
                'variant' => $rawVariant,
                'lto_fee' => round($ltoFee, 2),
                'key' => $idKey,
                'is_new_brand' => ! isset($existingBrands[$normalizedBrand]),
            ];
            $parsedBrands[$normalizedBrand] = true;
        }

        if ($entries === []) {
            throw new InvalidArgumentException('No vehicle fee entries were found inside the bordered table on "LTO FEES".');
        }

        return [
            'entries' => $entries,
            'brands' => array_keys($parsedBrands),
        ];
    }

    private function parsePayeeSheet(Worksheet $sheet, array $validAreas, array &$unrecognizedEntries): array
    {
        $mergeMap = $this->buildMergeMap($sheet);
        $highestRow = $sheet->getHighestRow();
        $highestCol = Coordinate::columnIndexFromString($sheet->getHighestColumn());

        // Scan contiguous bordered region header columns starting at D (col 4)
        $regionCols = [];
        $endCol = 3;
        for ($c = 4; $c <= $highestCol; $c++) {
            $colLetter = Coordinate::stringFromColumnIndex($c);
            $headerVal = trim((string) ($this->readCellWithMerge($sheet, $c, 3, $mergeMap) ?? ''));
            if ($headerVal === '') {
                break;
            }
            if (! $this->cellHasTableBorders($sheet, $c, 3, $mergeMap)) {
                break;
            }
            $canonicalArea = RfpRates::canonicalArea($headerVal);
            if ($canonicalArea === '') {
                break;
            }
            if (isset($regionCols[$canonicalArea])) {
                throw new InvalidArgumentException("Duplicate area column \"{$headerVal}\" on \"PAYEE\" (cell {$colLetter}3).");
            }
            $regionCols[$canonicalArea] = [
                'col' => $c,
                'letter' => $colLetter,
                'label' => $headerVal,
                'cell' => "{$colLetter}3",
            ];
            $endCol = $c;
        }

        if ($regionCols === []) {
            throw new InvalidArgumentException('Invalid template structure: no bordered region columns found on "PAYEE" row 3.');
        }

        // Find contiguous bordered data rows across B..$endCol; also handle a newly added column to the right
        // that doesn't have borders all the way down by clamping $endCol cleanly.
        $baseLastRow = $this->findContiguousBorderedRowEnd($sheet, 4, $highestRow, 2, 3, $mergeMap);
        $validRegionCols = [];
        $validEndCol = 3;
        foreach ($regionCols as $area => $colInfo) {
            if ($baseLastRow >= 4 && ! $this->columnHasTableBorders($sheet, $colInfo['col'], 3, $baseLastRow, $mergeMap)) {
                // Stop here — this column and any columns to its right do not match the table's borders
                break;
            }
            $validRegionCols[$area] = $colInfo;
            $validEndCol = $colInfo['col'];
        }

        if ($validRegionCols === []) {
            throw new InvalidArgumentException('Invalid template structure: region columns on "PAYEE" are missing matching thin black table borders.');
        }

        $lastTableRow = $this->findContiguousBorderedRowEnd($sheet, 4, $highestRow, 2, $validEndCol, $mergeMap);
        $this->scanUnrecognizedOutsideTable($sheet, 3, 2, $validEndCol, $lastTableRow, $unrecognizedEntries);

        $rows = [];
        $byAreaChannel = [];
        foreach (array_keys($validRegionCols) as $area) {
            $byAreaChannel[$area] = [
                FeePayee::CHANNEL_LTO => [],
                FeePayee::CHANNEL_THIRD_PARTY => [],
            ];
        }

        for ($r = 4; $r <= $lastTableRow; $r++) {
            $payeeName = trim(preg_replace('/\s+/u', ' ', (string) ($this->readCellWithMerge($sheet, 2, $r, $mergeMap) ?? '')) ?? '');
            $rawClass = trim(preg_replace('/\s+/u', ' ', (string) ($this->readCellWithMerge($sheet, 3, $r, $mergeMap) ?? '')) ?? '');

            $assignedAreas = [];
            $hasAnyAreaCell = false;
            foreach ($validRegionCols as $area => $colInfo) {
                $val = trim((string) ($this->readCellWithMerge($sheet, $colInfo['col'], $r, $mergeMap) ?? ''));
                if ($val === '') {
                    continue;
                }
                $hasAnyAreaCell = true;
                $upper = strtoupper($val);
                if (in_array($upper, ['YES', 'Y', 'X', '1', 'TRUE', '✓', '✔'], true)) {
                    $assignedAreas[$area] = $colInfo['letter'].$r;
                } elseif (! in_array($upper, ['NO', 'N', '0', 'FALSE', '-'], true)) {
                    throw new InvalidArgumentException(
                        "Invalid area assignment value \"{$val}\" on \"PAYEE\" cell {$colInfo['letter']}{$r}. Use \"Yes\" or leave blank."
                    );
                }
            }

            if ($payeeName === '' && $rawClass === '' && ! $hasAnyAreaCell) {
                continue;
            }

            if ($payeeName === '') {
                throw new InvalidArgumentException("Missing PAYEE NAME on \"PAYEE\" row {$r} (cell B{$r}).");
            }
            if ($rawClass === '') {
                throw new InvalidArgumentException("Missing PAYEE CLASSIFICATION on \"PAYEE\" row {$r} (cell C{$r}) for \"{$payeeName}\". Use \"LIAISON\" or \"3RD-PARTY\".");
            }

            $channel = $this->normalizePayeeClassification($rawClass);
            if ($channel === null) {
                throw new InvalidArgumentException(
                    "Invalid PAYEE CLASSIFICATION \"{$rawClass}\" on \"PAYEE\" row {$r} (cell C{$r}). Use \"LIAISON\" or \"3RD-PARTY\"."
                );
            }

            if ($assignedAreas === []) {
                throw new InvalidArgumentException(
                    "Payee \"{$payeeName}\" on \"PAYEE\" row {$r} has no area marked \"Yes\". Mark at least one region with \"Yes\" or remove the row."
                );
            }

            $rows[] = [
                'row' => $r,
                'payee_name' => $payeeName,
                'channel' => $channel,
                'areas' => $assignedAreas,
            ];

            foreach ($assignedAreas as $area => $cellCoord) {
                $upperPayee = strtoupper($payeeName);
                if (! isset($byAreaChannel[$area][$channel][$upperPayee])) {
                    $byAreaChannel[$area][$channel][$upperPayee] = [
                        'payee_name' => $payeeName,
                        'row' => $r,
                        'cell' => "B{$r}",
                        'mark_cell' => $cellCoord,
                    ];
                }
            }
        }

        return [
            'areas' => $validRegionCols,
            'rows' => $rows,
            'by_area_channel' => $byAreaChannel,
        ];
    }

    private function normalizePayeeClassification(string $raw): ?string
    {
        $upper = strtoupper(trim(preg_replace('/\s+/u', ' ', $raw) ?? ''));

        return match ($upper) {
            'LIAISON', 'LIASON', 'LTO', 'IN-HOUSE', 'IN HOUSE', 'IH', 'GATEWAY LIAISON', 'GATEWAY LIASON' => FeePayee::CHANNEL_LTO,
            '3RD-PARTY', '3RD PARTY', '3P', 'THIRD-PARTY', 'THIRD PARTY', '3RDPARTY', 'OUTSOURCE' => FeePayee::CHANNEL_THIRD_PARTY,
            default => null,
        };
    }

    private function parseIhMiscSopSheet(Worksheet $sheet, array $validAreas, array &$unrecognizedEntries): array
    {
        $mergeMap = $this->buildMergeMap($sheet);
        $highestRow = $sheet->getHighestRow();
        $lastTableRow = $this->findContiguousBorderedRowEnd($sheet, 4, $highestRow, 2, 7, $mergeMap);

        $this->scanUnrecognizedOutsideTable($sheet, 3, 2, 7, $lastTableRow, $unrecognizedEntries);

        $rows = [];
        for ($r = 4; $r <= $lastTableRow; $r++) {
            $rawRegion = trim((string) ($this->readCellWithMerge($sheet, 2, $r, $mergeMap) ?? ''));
            $hasAnyNumeric = false;
            for ($c = 3; $c <= 7; $c++) {
                $v = $this->readCellWithMerge($sheet, $c, $r, $mergeMap);
                if ($v !== null && trim((string) $v) !== '') {
                    $hasAnyNumeric = true;
                    break;
                }
            }

            if ($rawRegion === '' && ! $hasAnyNumeric) {
                continue;
            }
            if ($rawRegion === '') {
                throw new InvalidArgumentException("Missing REGION on \"IH MISC SOP\" row {$r} (cell B{$r}).");
            }

            $area = RfpRates::canonicalArea($rawRegion);
            if ($area === '') {
                throw new InvalidArgumentException("Invalid REGION \"{$rawRegion}\" on \"IH MISC SOP\" row {$r} (cell B{$r}).");
            }
            if (isset($rows[$area])) {
                throw new InvalidArgumentException("Duplicate REGION \"{$rawRegion}\" on \"IH MISC SOP\" row {$r} (cell B{$r}).");
            }

            $pnpFee = $this->readRequiredNumericCell($sheet, 3, $r, $mergeMap);
            if ($pnpFee === null || $pnpFee < 0) {
                throw new InvalidArgumentException("Missing or invalid PNP FEE on \"IH MISC SOP\" row {$r} (cell C{$r}) for {$area}.");
            }

            // MISC may be left blank (meaning 0.00), matching the reference workbook!
            $rawMisc = $this->readCellWithMerge($sheet, 4, $r, $mergeMap);
            if ($rawMisc === null || trim((string) $rawMisc) === '' || trim((string) $rawMisc) === '-') {
                $miscFee = 0.00;
            } else {
                $miscFee = $this->readRequiredNumericCell($sheet, 4, $r, $mergeMap);
                if ($miscFee === null || $miscFee < 0) {
                    throw new InvalidArgumentException("Invalid MISC fee on \"IH MISC SOP\" row {$r} (cell D{$r}) for {$area}.");
                }
            }

            $pnpSop = $this->readRequiredNumericCell($sheet, 5, $r, $mergeMap);
            if ($pnpSop === null || $pnpSop < 0) {
                throw new InvalidArgumentException("Missing or invalid PNP(SOP) on \"IH MISC SOP\" row {$r} (cell E{$r}) for {$area}.");
            }

            $ltoSop = $this->readRequiredNumericCell($sheet, 6, $r, $mergeMap);
            if ($ltoSop === null || $ltoSop < 0) {
                throw new InvalidArgumentException("Missing or invalid LTO(SOP) on \"IH MISC SOP\" row {$r} (cell F{$r}) for {$area}.");
            }

            $convFee = $this->readRequiredNumericCell($sheet, 7, $r, $mergeMap);
            if ($convFee === null || $convFee < 0) {
                throw new InvalidArgumentException("Missing or invalid CONVENIENCE FEE on \"IH MISC SOP\" row {$r} (cell G{$r}) for {$area}.");
            }

            $rows[$area] = [
                'area' => $area,
                'row' => $r,
                'cell' => "B{$r}",
                'pnp_fee' => round($pnpFee, 2),
                'misc_fee' => round($miscFee, 2),
                'pnp_sop' => round($pnpSop, 2),
                'lto_sop' => round($ltoSop, 2),
                'lto_convenience_fee' => round($convFee, 2),
            ];
        }

        if ($rows === []) {
            throw new InvalidArgumentException('No regional fee entries were found inside the bordered table on "IH MISC SOP".');
        }

        return ['rows' => $rows];
    }

    private function parseThirdPartyServFeeSheet(Worksheet $sheet, array $validAreas, array &$unrecognizedEntries): array
    {
        $title = $sheet->getTitle();
        $mergeMap = $this->buildMergeMap($sheet);
        $highestRow = $sheet->getHighestRow();
        $lastTableRow = $this->findContiguousBorderedRowEnd($sheet, 4, $highestRow, 2, 4, $mergeMap);

        $this->scanUnrecognizedOutsideTable($sheet, 3, 2, 4, $lastTableRow, $unrecognizedEntries);

        $rows = [];
        for ($r = 4; $r <= $lastTableRow; $r++) {
            $rawRegion = trim((string) ($this->readCellWithMerge($sheet, 2, $r, $mergeMap) ?? ''));
            $hasAnyNumeric = false;
            for ($c = 3; $c <= 4; $c++) {
                $v = $this->readCellWithMerge($sheet, $c, $r, $mergeMap);
                if ($v !== null && trim((string) $v) !== '') {
                    $hasAnyNumeric = true;
                    break;
                }
            }

            if ($rawRegion === '' && ! $hasAnyNumeric) {
                continue;
            }
            if ($rawRegion === '') {
                throw new InvalidArgumentException("Missing REGION on \"{$title}\" row {$r} (cell B{$r}).");
            }

            $area = RfpRates::canonicalArea($rawRegion);
            if ($area === '') {
                throw new InvalidArgumentException("Invalid REGION \"{$rawRegion}\" on \"{$title}\" row {$r} (cell B{$r}).");
            }
            if (isset($rows[$area])) {
                throw new InvalidArgumentException("Duplicate REGION \"{$rawRegion}\" on \"{$title}\" row {$r} (cell B{$r}).");
            }

            // SERVICE FEE may be left blank (meaning 0.00), matching the reference workbook!
            $rawService = $this->readCellWithMerge($sheet, 3, $r, $mergeMap);
            if ($rawService === null || trim((string) $rawService) === '' || trim((string) $rawService) === '-') {
                $serviceFee = 0.00;
            } else {
                $serviceFee = $this->readRequiredNumericCell($sheet, 3, $r, $mergeMap);
                if ($serviceFee === null || $serviceFee < 0) {
                    throw new InvalidArgumentException("Invalid SERVICE FEE on \"{$title}\" row {$r} (cell C{$r}) for {$area}.");
                }
            }

            $convFee = $this->readRequiredNumericCell($sheet, 4, $r, $mergeMap);
            if ($convFee === null || $convFee < 0) {
                throw new InvalidArgumentException("Missing or invalid CONVENIENCE FEE on \"{$title}\" row {$r} (cell D{$r}) for {$area}.");
            }

            $rows[$area] = [
                'area' => $area,
                'row' => $r,
                'cell' => "B{$r}",
                'service_fee' => round($serviceFee, 2),
                'convenience_fee' => round($convFee, 2),
            ];
        }

        if ($rows === []) {
            throw new InvalidArgumentException("No regional fee entries were found inside the bordered table on \"{$title}\".");
        }

        return ['rows' => $rows];
    }

    private function buildMergeMap(Worksheet $sheet): array
    {
        $map = [];
        foreach ($sheet->getMergeCells() as $range) {
            if (! str_contains($range, ':')) {
                continue;
            }
            [$start, $end] = explode(':', $range);
            [$sc, $sr] = Coordinate::coordinateFromString($start);
            [$ec, $er] = Coordinate::coordinateFromString($end);
            $scIdx = Coordinate::columnIndexFromString($sc);
            $ecIdx = Coordinate::columnIndexFromString($ec);
            $srInt = (int) $sr;
            $erInt = (int) $er;
            $info = ['sc' => $scIdx, 'sr' => $srInt, 'ec' => $ecIdx, 'er' => $erInt, 'topLeft' => $start];
            for ($r = $srInt; $r <= $erInt; $r++) {
                for ($c = $scIdx; $c <= $ecIdx; $c++) {
                    $map[$c.'|'.$r] = $info;
                }
            }
        }

        return $map;
    }

    private function isCompatibleTableBorderColor(?string $argb): bool
    {
        $upper = strtoupper(trim((string) $argb));

        return $upper === '' || $upper === 'FF000000' || $upper === '00000000' || $upper === '000000';
    }

    private function borderMatchesTableStyle(Worksheet $sheet, int $col, int $row, string $side): bool
    {
        if ($col < 1 || $row < 1) {
            return false;
        }
        $coord = Coordinate::stringFromColumnIndex($col).$row;
        $borders = $sheet->getStyle($coord)->getBorders();
        $border = match ($side) {
            'top' => $borders->getTop(),
            'bottom' => $borders->getBottom(),
            'left' => $borders->getLeft(),
            'right' => $borders->getRight(),
            default => null,
        };
        if (! $border) {
            return false;
        }

        return $border->getBorderStyle() === Border::BORDER_THIN
            && $this->isCompatibleTableBorderColor($border->getColor()->getARGB());
    }

    private function cellHasTableBorders(Worksheet $sheet, int $col, int $row, array $mergeMap): bool
    {
        $info = $mergeMap[$col.'|'.$row] ?? null;
        $topRow = $info ? $info['sr'] : $row;
        $bottomRow = $info ? $info['er'] : $row;
        $leftCol = $info ? $info['sc'] : $col;
        $rightCol = $info ? $info['ec'] : $col;

        $hasTop = $this->borderMatchesTableStyle($sheet, $col, $topRow, 'top')
            || ($topRow > 1 && $this->borderMatchesTableStyle($sheet, $col, $topRow - 1, 'bottom'));
        if (! $hasTop) {
            return false;
        }

        $hasBottom = $this->borderMatchesTableStyle($sheet, $col, $bottomRow, 'bottom')
            || $this->borderMatchesTableStyle($sheet, $col, $bottomRow + 1, 'top');
        if (! $hasBottom) {
            return false;
        }

        $hasLeft = $this->borderMatchesTableStyle($sheet, $leftCol, $row, 'left')
            || ($leftCol > 1 && $this->borderMatchesTableStyle($sheet, $leftCol - 1, $row, 'right'));
        if (! $hasLeft) {
            return false;
        }

        $hasRight = $this->borderMatchesTableStyle($sheet, $rightCol, $row, 'right')
            || $this->borderMatchesTableStyle($sheet, $rightCol + 1, $row, 'left');

        return $hasRight;
    }

    private function rowHasTableBorders(Worksheet $sheet, int $row, int $startCol, int $endCol, array $mergeMap): bool
    {
        for ($c = $startCol; $c <= $endCol; $c++) {
            if (! $this->cellHasTableBorders($sheet, $c, $row, $mergeMap)) {
                return false;
            }
        }

        return true;
    }

    private function columnHasTableBorders(Worksheet $sheet, int $col, int $startRow, int $endRow, array $mergeMap): bool
    {
        for ($r = $startRow; $r <= $endRow; $r++) {
            if (! $this->cellHasTableBorders($sheet, $col, $r, $mergeMap)) {
                return false;
            }
        }

        return true;
    }

    private function findContiguousBorderedRowEnd(Worksheet $sheet, int $startRow, int $maxRow, int $startCol, int $endCol, array $mergeMap): int
    {
        $last = $startRow - 1;
        for ($r = $startRow; $r <= $maxRow; $r++) {
            if ($this->rowHasTableBorders($sheet, $r, $startCol, $endCol, $mergeMap)) {
                $last = $r;
            } else {
                break;
            }
        }

        return $last;
    }

    private function scanUnrecognizedOutsideTable(
        Worksheet $sheet,
        int $headerRow,
        int $startCol,
        int $endCol,
        int $lastTableRow,
        array &$unrecognizedEntries
    ): void {
        $sheetTitle = $sheet->getTitle();
        $highestRow = $sheet->getHighestRow();
        $highestCol = Coordinate::columnIndexFromString($sheet->getHighestColumn());

        // 0. Check rows above the header row (e.g. Row 1..2)
        for ($r = 1; $r < $headerRow; $r++) {
            $foundCells = [];
            $firstCoord = null;
            for ($c = 1; $c <= $highestCol; $c++) {
                $val = trim((string) $sheet->getCell(Coordinate::stringFromColumnIndex($c).$r)->getValue());
                if ($val !== '') {
                    $firstCoord ??= Coordinate::stringFromColumnIndex($c).$r;
                    $foundCells[] = $val;
                }
            }
            if ($foundCells !== []) {
                $unrecognizedEntries[] = [
                    'sheet' => $sheetTitle,
                    'cell' => $firstCoord,
                    'entry' => mb_strimwidth(implode(' | ', array_slice($foundCells, 0, 4)), 0, 120, '…'),
                    'reason' => "Row {$r} is outside the bordered table boundaries.",
                ];
            }
        }

        // 1. Check rows below the contiguous bordered table
        for ($r = $lastTableRow + 1; $r <= $highestRow; $r++) {
            $foundCells = [];
            $firstCoord = null;
            for ($c = 1; $c <= $highestCol; $c++) {
                $val = trim((string) $sheet->getCell(Coordinate::stringFromColumnIndex($c).$r)->getValue());
                if ($val !== '') {
                    $firstCoord ??= Coordinate::stringFromColumnIndex($c).$r;
                    $foundCells[] = $val;
                }
            }
            if ($foundCells !== []) {
                $unrecognizedEntries[] = [
                    'sheet' => $sheetTitle,
                    'cell' => $firstCoord,
                    'entry' => mb_strimwidth(implode(' | ', array_slice($foundCells, 0, 4)), 0, 120, '…'),
                    'reason' => "Row {$r} is outside the bordered table or does not match the table's thin black border lines.",
                ];
            }
        }

        // 2. Check columns to the right of the contiguous bordered table
        for ($c = $endCol + 1; $c <= $highestCol; $c++) {
            $colLetter = Coordinate::stringFromColumnIndex($c);
            $foundVals = [];
            $firstCoord = null;
            for ($r = $headerRow; $r <= $lastTableRow; $r++) {
                $val = trim((string) $sheet->getCell("{$colLetter}{$r}")->getValue());
                if ($val !== '') {
                    $firstCoord ??= "{$colLetter}{$r}";
                    $foundVals[] = $val;
                }
            }
            if ($foundVals !== []) {
                $unrecognizedEntries[] = [
                    'sheet' => $sheetTitle,
                    'cell' => $firstCoord,
                    'entry' => mb_strimwidth(implode(' | ', array_slice($foundVals, 0, 3)), 0, 120, '…'),
                    'reason' => "Column {$colLetter} is outside the bordered table or does not match the table's thin black border lines.",
                ];
            }
        }

        // 3. Check columns to the left of the table (Col A)
        if ($startCol > 1) {
            for ($r = $headerRow; $r <= $lastTableRow; $r++) {
                for ($c = 1; $c < $startCol; $c++) {
                    $colLetter = Coordinate::stringFromColumnIndex($c);
                    $val = trim((string) $sheet->getCell("{$colLetter}{$r}")->getValue());
                    if ($val !== '') {
                        $unrecognizedEntries[] = [
                            'sheet' => $sheetTitle,
                            'cell' => "{$colLetter}{$r}",
                            'entry' => mb_strimwidth($val, 0, 120, '…'),
                            'reason' => "Cell {$colLetter}{$r} is outside the table boundaries.",
                        ];
                    }
                }
            }
        }
    }

    private function readCellWithMerge(Worksheet $sheet, int $col, int $row, array $mergeMap): mixed
    {
        $coord = Coordinate::stringFromColumnIndex($col).$row;
        $val = $sheet->getCell($coord)->getValue();
        if ($val !== null && $val !== '') {
            return $val;
        }
        $info = $mergeMap[$col.'|'.$row] ?? null;
        if ($info !== null) {
            return $sheet->getCell($info['topLeft'])->getValue();
        }

        return null;
    }

    private function readRequiredNumericCell(Worksheet $sheet, int $col, int $row, array $mergeMap): ?float
    {
        $coord = Coordinate::stringFromColumnIndex($col).$row;
        $cell = $sheet->getCell($coord);
        $raw = $cell->getValue();

        if ($raw === null || trim((string) $raw) === '') {
            $info = $mergeMap[$col.'|'.$row] ?? null;
            if ($info !== null) {
                $cell = $sheet->getCell($info['topLeft']);
                $raw = $cell->getValue();
            }
        }

        if ($raw === null || trim((string) $raw) === '') {
            return null;
        }

        if (is_string($raw) && str_starts_with(trim($raw), '=')) {
            try {
                $raw = $cell->getCalculatedValue();
            } catch (\Throwable) {
                return null;
            }
        }

        if (is_numeric($raw)) {
            return round((float) $raw, 2);
        }

        $clean = str_replace([',', '₱', 'PHP', 'php', ' '], '', trim((string) $raw));
        if ($clean === '' || ! is_numeric($clean)) {
            return null;
        }

        return round((float) $clean, 2);
    }

    private function computeDiffs(array $parsed): array
    {
        $scopeBrand = $parsed['scope']['brand'] ?? null;
        $scopeArea = $parsed['scope']['area'] ?? null;

        $systemState = $this->buildSystemState($scopeBrand, $scopeArea);
        $changes = [];
        $newAreasSummary = [];
        $newBrandsSummary = [];

        $existingAreas = array_keys(RfpRates::all());
        $activeAreasAfterImport = array_values(array_unique([...$existingAreas, ...array_keys($parsed['new_areas'])]));
        $targetAreasForVariants = $scopeArea !== null
            ? array_values(array_unique([$scopeArea, ...array_keys($parsed['new_areas'])]))
            : $activeAreasAfterImport;

        // 1. New Areas
        foreach ($parsed['new_areas'] as $area => $info) {
            $ih = $info['ih'];
            $rph = $info['rph'];
            $summary = sprintf(
                'IH: PNP %s, MISC %s, PNP(SOP) %s, LTO(SOP) %s, Conv %s | 3P: Service %s, Conv %s',
                number_format($ih['pnp_fee'], 2),
                number_format($ih['misc_fee'], 2),
                number_format($ih['pnp_sop'], 2),
                number_format($ih['lto_sop'], 2),
                number_format($ih['lto_convenience_fee'], 2),
                number_format($rph['service_fee'], 2),
                number_format($rph['convenience_fee'], 2)
            );
            $newAreasSummary[] = [
                'area' => $area,
                'sheet' => self::PAYEE_SHEET,
                'cell' => $info['cell'],
                'summary' => $summary,
            ];
            $changes[] = [
                'action' => 'add',
                'kind' => 'area',
                'sheet' => self::PAYEE_SHEET,
                'cell' => $info['cell'],
                'area' => $area,
                'target' => $area,
                'column' => 'New Area',
                'old_value' => '—',
                'new_value' => $area,
                'summary' => $summary,
                'payload' => [
                    'area' => $area,
                    'pnp_fee' => $ih['pnp_fee'],
                    'misc_fee' => $ih['misc_fee'],
                    'pnp_sop' => $ih['pnp_sop'],
                    'lto_sop' => $ih['lto_sop'],
                    'lto_convenience_fee' => $ih['lto_convenience_fee'],
                    'third_party_pnp_fee' => 0.00,
                    'service_fee' => $rph['service_fee'],
                    'convenience_fee' => $rph['convenience_fee'],
                ],
            ];
        }

        // 2. Payee sheet diffs (per area & channel)
        $currentPayeesByAreaChannel = [];
        foreach ($systemState['payees'] as $p) {
            $a = $p['area'];
            $ch = $p['channel'];
            $name = trim((string) $p['payee_name']);
            if ($name !== '') {
                $currentPayeesByAreaChannel[$a][$ch][strtoupper($name)] = $name;
            }
        }

        foreach ($parsed['payee']['by_area_channel'] as $area => $channels) {
            foreach ([FeePayee::CHANNEL_LTO, FeePayee::CHANNEL_THIRD_PARTY] as $channel) {
                $existingMap = $currentPayeesByAreaChannel[$area][$channel] ?? [];
                $parsedMap = $channels[$channel] ?? [];
                $channelLabel = $channel === FeePayee::CHANNEL_THIRD_PARTY ? '3rd-Party' : 'LTO Liaison';

                $addedKeys = array_values(array_diff(array_keys($parsedMap), array_keys($existingMap)));
                $removedKeys = array_values(array_diff(array_keys($existingMap), array_keys($parsedMap)));

                // Pair 1-for-1 replacements as edits so references rename cleanly
                $pairCount = min(count($addedKeys), count($removedKeys));
                for ($i = 0; $i < $pairCount; $i++) {
                    $oldName = $existingMap[$removedKeys[$i]];
                    $newInfo = $parsedMap[$addedKeys[$i]];
                    $changes[] = [
                        'action' => 'edit',
                        'kind' => 'payee',
                        'sheet' => self::PAYEE_SHEET,
                        'cell' => $newInfo['cell'],
                        'area' => $area,
                        'channel' => $channel,
                        'target' => $channelLabel,
                        'column' => 'PAYEE NAME',
                        'old_value' => $oldName,
                        'new_value' => $newInfo['payee_name'],
                        'payload' => [
                            'area' => $area,
                            'channel' => $channel,
                            'old_payee_name' => $oldName,
                            'payee_name' => $newInfo['payee_name'],
                        ],
                    ];
                }

                for ($i = $pairCount; $i < count($addedKeys); $i++) {
                    $newInfo = $parsedMap[$addedKeys[$i]];
                    $changes[] = [
                        'action' => 'add',
                        'kind' => 'payee',
                        'sheet' => self::PAYEE_SHEET,
                        'cell' => $newInfo['mark_cell'] ?? $newInfo['cell'],
                        'area' => $area,
                        'channel' => $channel,
                        'target' => $channelLabel,
                        'column' => 'PAYEE NAME',
                        'old_value' => '—',
                        'new_value' => $newInfo['payee_name'],
                        'summary' => "{$channelLabel}: {$newInfo['payee_name']}",
                        'payload' => [
                            'area' => $area,
                            'channel' => $channel,
                            'payee_name' => $newInfo['payee_name'],
                        ],
                    ];
                }

                for ($i = $pairCount; $i < count($removedKeys); $i++) {
                    $oldName = $existingMap[$removedKeys[$i]];
                    $colInfo = $parsed['payee']['areas'][$area] ?? null;
                    $changes[] = [
                        'action' => 'delete',
                        'kind' => 'payee',
                        'sheet' => self::PAYEE_SHEET,
                        'cell' => $colInfo ? $colInfo['cell'] : 'B4',
                        'area' => $area,
                        'channel' => $channel,
                        'target' => $channelLabel,
                        'column' => 'PAYEE NAME',
                        'old_value' => $oldName,
                        'new_value' => '—',
                        'summary' => "{$channelLabel}: {$oldName}",
                        'payload' => [
                            'area' => $area,
                            'channel' => $channel,
                            'payee_name' => $oldName,
                        ],
                    ];
                }
            }
        }

        // 3. IH MISC SOP regional rate edits (for existing areas)
        $ihFieldDefs = [
            'pnp_fee' => ['col' => 'C', 'label' => 'PNP FEE'],
            'misc_fee' => ['col' => 'D', 'label' => 'MISC'],
            'pnp_sop' => ['col' => 'E', 'label' => 'PNP(SOP)'],
            'lto_sop' => ['col' => 'F', 'label' => 'LTO(SOP)'],
            'lto_convenience_fee' => ['col' => 'G', 'label' => 'CONVENIENCE FEE'],
        ];
        foreach ($parsed['ih_rates'] as $area => $parsedRow) {
            if (isset($parsed['new_areas'][$area])) {
                continue; // Covered by New Area creation
            }
            $current = $systemState['ih_rates'][$area] ?? null;
            if ($current === null) {
                continue;
            }
            foreach ($ihFieldDefs as $field => $meta) {
                $oldVal = round((float) $current[$field], 2);
                $newVal = round((float) $parsedRow[$field], 2);
                if ($oldVal !== $newVal) {
                    $changes[] = [
                        'action' => 'edit',
                        'kind' => 'area_rate',
                        'sheet' => self::IH_MISC_SOP_SHEET,
                        'cell' => $meta['col'].$parsedRow['row'],
                        'area' => $area,
                        'target' => 'In-House Regional Preset',
                        'column' => $meta['label'],
                        'old_value' => number_format($oldVal, 2),
                        'new_value' => number_format($newVal, 2),
                        'payload' => [
                            'area' => $area,
                            'channel' => 'lto',
                            'column' => $field,
                            'value' => $newVal,
                        ],
                    ];
                }
            }
        }

        // 4. RPH SERV FEE regional rate edits (for existing areas)
        $rphFieldDefs = [
            'service_fee' => ['col' => 'C', 'label' => 'SERVICE FEE', 'db_field' => 'service_fee'],
            'convenience_fee' => ['col' => 'D', 'label' => 'CONVENIENCE FEE', 'db_field' => 'convenience_fee'],
        ];
        $primaryProvider = null;
        foreach ($systemState['tp_providers'] as $prov) {
            if ($prov['is_primary']) {
                $primaryProvider = $prov;
                break;
            }
        }
        $primaryProviderName = $primaryProvider['payee_name'] ?? self::DEFAULT_THIRD_PARTY_PAYEE;

        foreach ($parsed['rph_rates'] as $area => $parsedRow) {
            if (isset($parsed['new_areas'][$area])) {
                continue;
            }
            $current = $primaryProvider['rates'][$area] ?? null;
            if ($current === null) {
                continue;
            }
            foreach ($rphFieldDefs as $field => $meta) {
                $oldVal = round((float) $current[$field], 2);
                $newVal = round((float) $parsedRow[$field], 2);
                if ($oldVal !== $newVal) {
                    $changes[] = [
                        'action' => 'edit',
                        'kind' => 'area_rate',
                        'sheet' => self::RPH_SERV_FEE_SHEET,
                        'cell' => $meta['col'].$parsedRow['row'],
                        'area' => $area,
                        'target' => $primaryProviderName.' Regional Preset',
                        'column' => $meta['label'],
                        'old_value' => number_format($oldVal, 2),
                        'new_value' => number_format($newVal, 2),
                        'payload' => [
                            'area' => $area,
                            'channel' => 'third_party',
                            'payee_name' => $primaryProviderName,
                            'column' => $meta['db_field'],
                            'schedule_field' => $field,
                            'value' => $newVal,
                        ],
                    ];
                }
            }
        }

        // 5. Extra "<PAYEE> SERV FEE" provider rate edits
        foreach ($parsed['extra_tp_sheets'] as $upperName => $sheetData) {
            $providerName = $sheetData['payee_name'];
            $sheetTitle = $sheetData['sheet_title'];
            $currentProvider = $systemState['tp_providers'][$upperName] ?? null;

            foreach ($sheetData['parsed']['rows'] as $area => $parsedRow) {
                $current = $currentProvider['rates'][$area] ?? [
                    'service_fee' => round((float) ($parsed['rph_rates'][$area]['service_fee'] ?? 0.00), 2),
                    'convenience_fee' => round((float) ($parsed['rph_rates'][$area]['convenience_fee'] ?? 60.00), 2),
                ];
                foreach ($rphFieldDefs as $field => $meta) {
                    $oldVal = round((float) $current[$field], 2);
                    $newVal = round((float) $parsedRow[$field], 2);
                    if ($oldVal !== $newVal) {
                        $changes[] = [
                            'action' => 'edit',
                            'kind' => 'third_party_rate',
                            'sheet' => $sheetTitle,
                            'cell' => $meta['col'].$parsedRow['row'],
                            'area' => $area,
                            'target' => $providerName.' Regional Preset',
                            'column' => $meta['label'],
                            'old_value' => number_format($oldVal, 2),
                            'new_value' => number_format($newVal, 2),
                            'payload' => [
                                'area' => $area,
                                'payee_name' => $providerName,
                                'schedule_field' => $field,
                                'value' => $newVal,
                            ],
                        ];
                    }
                }
            }
        }

        // 6. LTO FEES variant adds, edits, deletes (and New Brand confirmation)
        $currentLtoByKey = [];
        foreach ($systemState['lto_fees'] as $item) {
            $currentLtoByKey[$item['key']] = $item;
        }

        $parsedEntries = $parsed['lto_fees']['entries'];
        $areaDisplayLabel = $scopeArea !== null
            ? $scopeArea
            : 'All Active Areas';

        // 6a. Adds and edits
        foreach ($parsedEntries as $key => $entry) {
            $brand = $entry['brand'];
            $variant = $entry['variant'];
            $newFee = round((float) $entry['lto_fee'], 2);

            if (! isset($currentLtoByKey[$key])) {
                $isNewBrand = ! empty($entry['is_new_brand']);
                if ($isNewBrand) {
                    $newBrandsSummary[$brand] ??= [
                        'brand' => $brand,
                        'models' => [],
                    ];
                    $newBrandsSummary[$brand]['models'][] = [
                        'model' => $variant,
                        'variants' => [],
                        'lto_fee' => $newFee,
                    ];
                }

                $changes[] = [
                    'action' => 'add',
                    'kind' => 'lto_fee',
                    'sheet' => self::LTO_FEES_SHEET,
                    'cell' => 'Row '.$entry['row'],
                    'area' => $areaDisplayLabel,
                    'brand' => $brand,
                    'target' => "{$brand} / {$variant}",
                    'column' => 'LTO FEES',
                    'old_value' => '—',
                    'new_value' => number_format($newFee, 2),
                    'summary' => 'LTO Fee: ₱'.number_format($newFee, 2),
                    'is_new_brand' => $isNewBrand,
                    'new_brand_name' => $isNewBrand ? $brand : null,
                    'payload' => [
                        'brand' => $brand,
                        'variant' => $variant,
                        'lto_fee' => $newFee,
                        'areas' => $targetAreasForVariants,
                        'is_new_brand' => $isNewBrand,
                    ],
                ];

                continue;
            }

            $oldFee = round((float) $currentLtoByKey[$key]['lto_fee'], 2);
            if ($oldFee !== $newFee) {
                $changes[] = [
                    'action' => 'edit',
                    'kind' => 'lto_fee',
                    'sheet' => self::LTO_FEES_SHEET,
                    'cell' => 'D'.$entry['row'],
                    'area' => $areaDisplayLabel,
                    'brand' => $brand,
                    'target' => "{$brand} / {$variant}",
                    'column' => 'LTO FEES',
                    'old_value' => number_format($oldFee, 2),
                    'new_value' => number_format($newFee, 2),
                    'payload' => [
                        'brand' => $brand,
                        'variant' => $variant,
                        'old_lto_fee' => $oldFee,
                        'lto_fee' => $newFee,
                        'areas' => $targetAreasForVariants,
                    ],
                ];
            }
        }

        // 6b. Deletes (items in current scoped system state not present in parsed LTO FEES)
        foreach ($currentLtoByKey as $key => $existing) {
            if (isset($parsedEntries[$key])) {
                continue;
            }
            $brand = $existing['brand'];
            $variant = $existing['variant'];
            $oldFee = round((float) $existing['lto_fee'], 2);

            $changes[] = [
                'action' => 'delete',
                'kind' => 'lto_fee',
                'sheet' => self::LTO_FEES_SHEET,
                'cell' => self::LTO_FEES_SHEET,
                'area' => $areaDisplayLabel,
                'brand' => $brand,
                'target' => "{$brand} / {$variant}",
                'column' => 'LTO FEES',
                'old_value' => number_format($oldFee, 2),
                'new_value' => '—',
                'summary' => 'LTO Fee: ₱'.number_format($oldFee, 2),
                'payload' => [
                    'brand' => $brand,
                    'variant' => $variant,
                    'areas' => $scopeArea !== null ? [$scopeArea] : $existingAreas,
                ],
            ];
        }

        $changes = [...$changes, ...$this->diffRoleAccess($parsed['role_access'] ?? ['dealers' => [], 'accounts' => []])];

        return [
            'changes' => $changes,
            'new_brands' => array_values($newBrandsSummary),
            'new_areas' => $newAreasSummary,
            'summary' => [
                'adds' => count(array_filter($changes, fn ($c) => $c['action'] === 'add')),
                'edits' => count(array_filter($changes, fn ($c) => $c['action'] === 'edit')),
                'deletes' => count(array_filter($changes, fn ($c) => $c['action'] === 'delete')),
            ],
        ];
    }

    public function applyChanges(array $changes, ?int $userId = null): int
    {
        if ($changes === []) {
            return 0;
        }

        $this->ensureDefaultPayees();

        DB::transaction(function () use ($changes, $userId) {
            $touchedModelAreas = [];
            $touchedAreas = [];
            $newlyCreatedAreas = [];

            // Pass 0: Create newly added areas first so payees and variants resolve their area rates
            foreach ($changes as $change) {
                if (($change['kind'] ?? '') === 'area' && ($change['action'] ?? '') === 'add') {
                    $area = $this->applyAreaAdd($change['payload'] ?? [], $userId);
                    if ($area !== '') {
                        $newlyCreatedAreas[] = $area;
                    }
                }
            }
            if ($newlyCreatedAreas !== []) {
                RfpRates::flushCache();
            }

            // Pass 1: Apply Payees and Regional Rate changes before adding new variants so new variants pick up fresh rates
            foreach ($changes as $change) {
                $action = (string) ($change['action'] ?? '');
                $kind = (string) ($change['kind'] ?? '');
                $payload = $change['payload'] ?? [];

                if ($kind === 'payee') {
                    $this->applyPayeeChange($action, $payload, $userId);
                } elseif ($kind === 'area_rate') {
                    $area = $this->applyAreaRateEdit($payload, $userId);
                    if ($area !== '') {
                        $touchedAreas[$area] = true;
                    }
                } elseif ($kind === 'third_party_rate') {
                    $area = $this->applyThirdPartyRateEdit($payload);
                    if ($area !== '') {
                        $touchedAreas[$area] = true;
                    }
                }
            }
            RfpRates::flushCache();

            // Role access (dealer branches, Dealer Admin accounts, and per-user/account access)
            $dealerBranchAdds = [];
            $dealerAreaEdits = [];
            $dealerAdminUpdates = [];
            $dealerAdminAdds = [];
            $userAccountsToSave = [];
            $userAccountsToCreate = [];
            $legacyAccountsToSave = [];

            foreach ($changes as $change) {
                $kind = (string) ($change['kind'] ?? '');
                $payload = $change['payload'] ?? [];
                if ($kind === 'role_access_dealer_branch_add') {
                    $dealerBranchAdds[] = $payload;
                } elseif ($kind === 'role_access_dealer') {
                    $dealerAreaEdits[] = $payload;
                } elseif ($kind === 'role_access_dealer_admin_update') {
                    $dealerAdminUpdates[(int) $payload['user_id']] = $payload;
                } elseif ($kind === 'role_access_dealer_admin_add') {
                    $dealerAdminAdds[] = $payload;
                } elseif ($kind === 'role_access_user') {
                    $userAccountsToSave[(int) $payload['user_id']] = $payload;
                } elseif ($kind === 'role_access_user_add') {
                    $userAccountsToCreate[] = $payload;
                } elseif ($kind === 'role_access_account') {
                    $legacyAccountsToSave[] = $payload;
                }
            }

            foreach ($dealerBranchAdds as $payload) {
                RoleAccessManager::createDealerBranch(
                    (string) $payload['branch'],
                    (string) ($payload['label'] ?? $payload['branch']),
                    (string) ($payload['brand'] ?? ''),
                    (string) $payload['region']
                );
            }
            foreach ($dealerAreaEdits as $payload) {
                RoleAccessManager::saveDealerArea((string) $payload['branch'], (string) $payload['region']);
            }
            foreach ($dealerAdminUpdates as $targetUserId => $payload) {
                RoleAccessManager::updateDealerAdminAccount(
                    $targetUserId,
                    (string) $payload['username'],
                    (string) ($payload['name'] ?? ''),
                    (string) $payload['branch'],
                    (string) ($payload['brand'] ?? ''),
                    (string) $payload['region']
                );
            }
            foreach ($dealerAdminAdds as $payload) {
                RoleAccessManager::createDealerAdminAccount(
                    (string) $payload['name'],
                    (string) $payload['username'],
                    (string) $payload['branch'],
                    (string) ($payload['brand'] ?? ''),
                    (string) $payload['region']
                );
            }
            foreach ($userAccountsToSave as $targetUserId => $payload) {
                RoleAccessManager::saveUserAccount(
                    $targetUserId,
                    isset($payload['name']) ? (string) $payload['name'] : null,
                    isset($payload['role']) ? (string) $payload['role'] : null,
                    (array) ($payload['areas'] ?? [])
                );
            }
            foreach ($userAccountsToCreate as $payload) {
                RoleAccessManager::createUserAccount(
                    (string) $payload['name'],
                    (string) $payload['username'],
                    (string) $payload['role'],
                    (array) ($payload['areas'] ?? [])
                );
            }
            foreach ($legacyAccountsToSave as $payload) {
                RoleAccessManager::saveAccountRow(
                    (string) $payload['area'],
                    (bool) $payload['lto_admin'],
                    (bool) $payload['central_admin'],
                    (array) $payload['cnc_groups']
                );
            }
            RfpRates::flushCache();

            // Pass 2: Provision existing active variants into any newly created areas
            foreach ($newlyCreatedAreas as $newArea) {
                $this->provisionExistingVariantsForNewArea($newArea);
            }

            // Pass 3: Apply LTO FEES variant changes (and legacy brand_cell/brand_row if passed directly)
            foreach ($changes as $change) {
                $action = (string) ($change['action'] ?? '');
                $kind = (string) ($change['kind'] ?? '');
                $payload = $change['payload'] ?? [];

                if ($kind === 'lto_fee') {
                    $affected = $this->applyLtoFeeChange($action, $payload);
                    foreach ($affected as $item) {
                        $touchedModelAreas[$item['brand'].'|'.$item['model'].'|'.$item['area']] = $item;
                    }
                } elseif ($kind === 'brand_cell') {
                    $this->applyLegacyBrandCellChange($payload);
                    $b = VehicleBrands::normalize($payload['brand'] ?? '');
                    $m = trim((string) ($payload['model'] ?? ''));
                    $a = RfpRates::canonicalArea((string) ($payload['area'] ?? ''));
                    if ($b !== '' && $m !== '' && $a !== '') {
                        $touchedModelAreas["$b|$m|$a"] = ['brand' => $b, 'model' => $m, 'area' => $a];
                    }
                }
            }

            RfpRates::flushCache();
            VehicleFeeCatalog::flushCache();

            // Pass 4: Sync open LtoRecords (strictly preserving vehicles with submitted/ongoing registration RFPs)
            foreach (array_keys($touchedAreas) as $area) {
                $this->syncVehiclesForArea($area);
            }
            foreach ($touchedModelAreas as $item) {
                if (! isset($touchedAreas[$item['area']])) {
                    $this->syncVehiclesForModelArea($item['brand'], $item['model'], $item['area']);
                }
            }
        });

        RfpRates::flushCache();
        VehicleFeeCatalog::flushCache();

        return count($changes);
    }

    private function applyAreaAdd(array $payload, ?int $userId): string
    {
        $area = RfpRates::canonicalArea((string) ($payload['area'] ?? ''));
        if ($area === '') {
            return '';
        }

        AreaFeeRate::updateOrCreate(
            ['area' => $area],
            [
                'lto_fee' => 0.00,
                'pnp_fee' => round((float) ($payload['pnp_fee'] ?? 200.00), 2),
                'misc_fee' => round((float) ($payload['misc_fee'] ?? 0.00), 2),
                'pnp_sop' => round((float) ($payload['pnp_sop'] ?? 0.00), 2),
                'lto_sop' => round((float) ($payload['lto_sop'] ?? 0.00), 2),
                'lto_convenience_fee' => round((float) ($payload['lto_convenience_fee'] ?? 60.00), 2),
                'third_party_pnp_fee' => 0.00,
                'service_fee' => round((float) ($payload['service_fee'] ?? 0.00), 2),
                'convenience_fee' => round((float) ($payload['convenience_fee'] ?? 60.00), 2),
                'updated_by' => $userId,
            ]
        );

        return $area;
    }

    private function provisionExistingVariantsForNewArea(string $newArea): void
    {
        $areaRate = RfpRates::forArea($newArea);
        $ncrRefs = ModelFeeReference::query()
            ->whereRaw('UPPER(TRIM(region)) = ?', ['NCR'])
            ->get();

        foreach ($ncrRefs as $ref) {
            $exists = ModelFeeReference::query()
                ->whereRaw('UPPER(TRIM(brand)) = ?', [strtoupper(trim((string) $ref->brand))])
                ->whereRaw('UPPER(TRIM(model)) = ?', [strtoupper(trim((string) $ref->model))])
                ->whereRaw('UPPER(TRIM(region)) = ?', [$newArea])
                ->exists();
            if ($exists) {
                continue;
            }
            $lto = round((float) $ref->lto_fee, 2);
            $pnp = round((float) ($areaRate['pnp_fee'] ?? 200.00), 2);
            $misc = round((float) ($areaRate['misc_fee'] ?? 0.00), 2);
            $pnpSop = round((float) ($areaRate['pnp_sop'] ?? 0.00), 2);
            $ltoSop = round((float) ($areaRate['lto_sop'] ?? 0.00), 2);

            ModelFeeReference::create([
                'brand' => VehicleBrands::normalize($ref->brand),
                'model' => trim((string) $ref->model),
                'region' => $newArea,
                'lto_fee' => $lto,
                'pnp_fee' => $pnp,
                'misc_fee' => $misc,
                'pnp_sop' => $pnpSop,
                'lto_sop' => $ltoSop,
                'lto_convenience_fee' => round((float) ($areaRate['lto_convenience_fee'] ?? 60.00), 2),
                'third_party_lto_fee' => $lto,
                'third_party_pnp_fee' => 0.00,
                'service_fee' => round((float) ($areaRate['service_fee'] ?? 0.00), 2),
                'convenience_fee' => round((float) ($areaRate['convenience_fee'] ?? 60.00), 2),
                'third_party_convenience_fee' => round((float) ($areaRate['convenience_fee'] ?? 60.00), 2),
                'total_fee' => round($lto + $pnp + $misc + $pnpSop + $ltoSop, 2),
                'use_model_fees' => true,
                'has_row_pnp_misc_override' => false,
                'use_sop_model_fees' => false,
                'use_third_party_model_fees' => true,
                'is_custom_imported' => (bool) $ref->is_custom_imported,
            ]);
        }
    }

    private function applyPayeeChange(string $action, array $payload, ?int $userId): void
    {
        $area = RfpRates::canonicalArea((string) ($payload['area'] ?? ''));
        $channel = (string) ($payload['channel'] ?? FeePayee::CHANNEL_LTO);
        $payeeName = trim((string) ($payload['payee_name'] ?? ''));

        if ($area === '' || $payeeName === '') {
            return;
        }

        if ($action === 'add') {
            $maxOrder = (int) FeePayee::query()->lockForUpdate()->max('sort_order');
            FeePayee::firstOrCreate(
                ['area' => $area, 'channel' => $channel, 'payee_name' => $payeeName],
                ['sort_order' => $maxOrder + 1, 'updated_by' => $userId]
            );
        } elseif ($action === 'edit') {
            $oldName = trim((string) ($payload['old_payee_name'] ?? ''));
            $existing = FeePayee::query()
                ->where('area', $area)
                ->where('channel', $channel)
                ->whereRaw('UPPER(TRIM(payee_name)) = ?', [strtoupper($oldName)])
                ->lockForUpdate()
                ->first();

            if ($existing) {
                $existing->update([
                    'payee_name' => $payeeName,
                    'updated_by' => $userId,
                ]);
            } else {
                $maxOrder = (int) FeePayee::query()->lockForUpdate()->max('sort_order');
                FeePayee::updateOrCreate(
                    ['area' => $area, 'channel' => $channel, 'payee_name' => $payeeName],
                    ['sort_order' => $maxOrder + 1, 'updated_by' => $userId]
                );
            }

            if ($oldName !== '') {
                if ($channel === FeePayee::CHANNEL_THIRD_PARTY) {
                    ModelFeeReference::query()
                        ->whereRaw('UPPER(TRIM(region)) = ?', [$area])
                        ->whereRaw('UPPER(TRIM(third_party_payee)) = ?', [strtoupper($oldName)])
                        ->update(['third_party_payee' => $payeeName]);
                    ScopedFeeRate::query()
                        ->whereRaw('UPPER(TRIM(area)) = ?', [$area])
                        ->whereRaw('UPPER(TRIM(third_party_payee)) = ?', [strtoupper($oldName)])
                        ->update(['third_party_payee' => $payeeName]);

                    // Migrate schedule key inside third_party_schedules JSON
                    $oldKey = ThirdPartyFeeSchedule::key($oldName);
                    $newKey = ThirdPartyFeeSchedule::key($payeeName);
                    if ($oldKey !== $newKey) {
                        $refs = ModelFeeReference::query()
                            ->whereRaw('UPPER(TRIM(region)) = ?', [$area])
                            ->whereNotNull('third_party_schedules')
                            ->get();
                        foreach ($refs as $ref) {
                            $schedules = $ref->third_party_schedules ?? [];
                            if (isset($schedules[$oldKey])) {
                                $schedules[$newKey] = [...$schedules[$oldKey], 'payee' => $payeeName];
                                unset($schedules[$oldKey]);
                                $ref->update(['third_party_schedules' => $schedules]);
                            }
                        }
                    }
                } elseif ($channel === FeePayee::CHANNEL_LTO) {
                    ModelFeeReference::query()
                        ->whereRaw('UPPER(TRIM(region)) = ?', [$area])
                        ->whereRaw('UPPER(TRIM(lto_payee)) = ?', [strtoupper($oldName)])
                        ->update(['lto_payee' => $payeeName]);
                    ScopedFeeRate::query()
                        ->whereRaw('UPPER(TRIM(area)) = ?', [$area])
                        ->whereRaw('UPPER(TRIM(lto_payee)) = ?', [strtoupper($oldName)])
                        ->update(['lto_payee' => $payeeName]);
                }
            }
        } elseif ($action === 'delete') {
            FeePayee::query()
                ->where('area', $area)
                ->where('channel', $channel)
                ->whereRaw('UPPER(TRIM(payee_name)) = ?', [strtoupper($payeeName)])
                ->delete();

            if ($channel === FeePayee::CHANNEL_THIRD_PARTY) {
                $remaining = FeePayee::query()
                    ->whereRaw('UPPER(TRIM(area)) = ?', [$area])
                    ->where('channel', FeePayee::CHANNEL_THIRD_PARTY)
                    ->whereRaw('UPPER(TRIM(payee_name)) <> ?', [strtoupper($payeeName)])
                    ->orderBy('sort_order')
                    ->first();
                $fallbackTpName = $remaining ? trim((string) $remaining->payee_name) : self::DEFAULT_THIRD_PARTY_PAYEE;

                ModelFeeReference::query()
                    ->whereRaw('UPPER(TRIM(region)) = ?', [$area])
                    ->whereRaw('UPPER(TRIM(third_party_payee)) = ?', [strtoupper($payeeName)])
                    ->update(['third_party_payee' => $fallbackTpName]);

                $removedKey = ThirdPartyFeeSchedule::key($payeeName);
                $refs = ModelFeeReference::query()
                    ->whereRaw('UPPER(TRIM(region)) = ?', [$area])
                    ->whereNotNull('third_party_schedules')
                    ->get();
                foreach ($refs as $ref) {
                    $schedules = $ref->third_party_schedules ?? [];
                    if (isset($schedules[$removedKey])) {
                        unset($schedules[$removedKey]);
                        $ref->update(['third_party_schedules' => $schedules]);
                    }
                }
            } elseif ($channel === FeePayee::CHANNEL_LTO) {
                ModelFeeReference::query()
                    ->whereRaw('UPPER(TRIM(region)) = ?', [$area])
                    ->whereRaw('UPPER(TRIM(lto_payee)) = ?', [strtoupper($payeeName)])
                    ->update(['lto_payee' => null]);
            }
        }
    }

    private function applyAreaRateEdit(array $payload, ?int $userId): string
    {
        $area = RfpRates::canonicalArea((string) ($payload['area'] ?? ''));
        $column = (string) ($payload['column'] ?? '');
        $value = round((float) ($payload['value'] ?? 0.00), 2);
        $channel = (string) ($payload['channel'] ?? 'lto');

        if ($area === '' || $column === '') {
            return '';
        }

        $areaRate = AreaFeeRate::firstOrCreate(
            ['area' => $area],
            [
                'lto_fee' => 0.00,
                'pnp_fee' => 200.00,
                'misc_fee' => 0.00,
                'pnp_sop' => 0.00,
                'lto_sop' => 0.00,
                'lto_convenience_fee' => 60.00,
                'third_party_pnp_fee' => 0.00,
                'service_fee' => 0.00,
                'convenience_fee' => 60.00,
            ]
        );

        $allowedColumns = ['pnp_fee', 'misc_fee', 'pnp_sop', 'lto_sop', 'lto_convenience_fee', 'service_fee', 'convenience_fee'];
        if (! in_array($column, $allowedColumns, true)) {
            return '';
        }

        $areaRate->update([
            $column => $value,
            'updated_by' => $userId,
        ]);

        // Keep scoped area overrides in sync with the updated regional preset
        ScopedFeeRate::query()
            ->where('area', $area)
            ->update([$column => $value, 'updated_by' => $userId]);

        $areaAliases = app(LtoRequestWorkflow::class)->areaAliases($area);
        $refs = ModelFeeReference::query()
            ->whereIn(DB::raw('UPPER(TRIM(region))'), $areaAliases)
            ->get();

        if ($channel === 'third_party') {
            $payeeName = trim((string) ($payload['payee_name'] ?? self::DEFAULT_THIRD_PARTY_PAYEE));
            $scheduleField = (string) ($payload['schedule_field'] ?? '');
            $scheduleKey = ThirdPartyFeeSchedule::key($payeeName);

            foreach ($refs as $ref) {
                $updates = [$column => $value, 'use_third_party_model_fees' => true];
                if ($column === 'convenience_fee') {
                    $updates['third_party_convenience_fee'] = $value;
                }
                $schedules = $ref->third_party_schedules ?? [];
                if (isset($schedules[$scheduleKey]) && $scheduleField !== '') {
                    $schedules[$scheduleKey][$scheduleField] = $value;
                    $updates['third_party_schedules'] = $schedules;
                }
                $ref->update($updates);
            }
        } else {
            foreach ($refs as $ref) {
                $updates = [$column => $value];
                if (in_array($column, ['pnp_fee', 'misc_fee'], true)) {
                    $updates['has_row_pnp_misc_override'] = false;
                }
                if (in_array($column, ['pnp_sop', 'lto_sop'], true)) {
                    $updates['use_sop_model_fees'] = false;
                }
                $ref->fill($updates);
                $ref->total_fee = round(
                    (float) $ref->lto_fee
                    + (float) $ref->pnp_fee
                    + (float) $ref->misc_fee
                    + (float) $ref->pnp_sop
                    + (float) $ref->lto_sop,
                    2
                );
                $ref->save();
            }
        }

        return $area;
    }

    private function applyThirdPartyRateEdit(array $payload): string
    {
        $area = RfpRates::canonicalArea((string) ($payload['area'] ?? ''));
        $payeeName = trim((string) ($payload['payee_name'] ?? ''));
        $scheduleField = (string) ($payload['schedule_field'] ?? '');
        $value = round((float) ($payload['value'] ?? 0.00), 2);

        if ($area === '' || $payeeName === '' || ! in_array($scheduleField, ['service_fee', 'convenience_fee'], true)) {
            return '';
        }

        $areaAliases = app(LtoRequestWorkflow::class)->areaAliases($area);
        $refs = ModelFeeReference::query()
            ->whereIn(DB::raw('UPPER(TRIM(region))'), $areaAliases)
            ->get();

        foreach ($refs as $ref) {
            ThirdPartyFeeSchedule::save($ref, $payeeName, [$scheduleField => $value]);
        }

        return $area;
    }

    /**
     * Apply LTO FEES variant add/edit/delete across target areas.
     *
     * @return array<int, array{brand: string, model: string, area: string}>
     */
    private function applyLtoFeeChange(string $action, array $payload): array
    {
        $brand = VehicleBrands::normalize($payload['brand'] ?? '');
        $variant = trim(preg_replace('/\s+/u', ' ', (string) ($payload['variant'] ?? '')) ?? '');
        $areas = array_values(array_unique(array_filter(array_map(
            static fn ($a): string => RfpRates::canonicalArea((string) $a),
            (array) ($payload['areas'] ?? array_keys(RfpRates::all()))
        ))));

        if ($brand === '' || $variant === '') {
            return [];
        }
        if ($areas === []) {
            $areas = array_keys(RfpRates::all());
        }

        $affected = [];
        $upperVariant = mb_strtoupper($variant);

        if ($action === 'add') {
            $ltoFee = round((float) ($payload['lto_fee'] ?? 0.00), 2);
            foreach ($areas as $area) {
                $preset = RfpRates::presetFor($area, $brand);
                $pnp = round((float) ($preset['pnp_fee'] ?? 200.00), 2);
                $misc = round((float) ($preset['misc_fee'] ?? 0.00), 2);
                $pnpSop = round((float) ($preset['pnp_sop'] ?? 0.00), 2);
                $ltoSop = round((float) ($preset['lto_sop'] ?? 0.00), 2);
                $ltoConv = round((float) ($preset['lto_convenience_fee'] ?? 60.00), 2);
                $tpPnp = 0.00;
                $tpService = round((float) ($preset['service_fee'] ?? 0.00), 2);
                $tpConv = round((float) ($preset['convenience_fee'] ?? 60.00), 2);

                ExcludedFeeModel::query()
                    ->whereRaw('UPPER(TRIM(brand)) = ?', [$brand])
                    ->whereRaw('UPPER(TRIM(model)) = ?', [$upperVariant])
                    ->whereRaw('UPPER(TRIM(region)) = ?', [$area])
                    ->delete();

                $existing = ModelFeeReference::query()
                    ->whereRaw('UPPER(TRIM(brand)) = ?', [$brand])
                    ->whereRaw('UPPER(TRIM(model)) = ?', [$upperVariant])
                    ->whereRaw('UPPER(TRIM(region)) = ?', [$area])
                    ->first();

                $attrs = [
                    'brand' => $brand,
                    'model' => $variant,
                    'region' => $area,
                    'lto_fee' => $ltoFee,
                    'pnp_fee' => $pnp,
                    'misc_fee' => $misc,
                    'pnp_sop' => $pnpSop,
                    'lto_sop' => $ltoSop,
                    'lto_convenience_fee' => $ltoConv,
                    'third_party_lto_fee' => $ltoFee,
                    'third_party_pnp_fee' => $tpPnp,
                    'service_fee' => $tpService,
                    'convenience_fee' => $tpConv,
                    'third_party_convenience_fee' => $tpConv,
                    'total_fee' => round($ltoFee + $pnp + $misc + $pnpSop + $ltoSop, 2),
                    'use_model_fees' => true,
                    'has_row_pnp_misc_override' => false,
                    'use_sop_model_fees' => false,
                    'use_third_party_model_fees' => true,
                    'is_custom_imported' => true,
                ];

                if ($existing) {
                    $existing->update($attrs);
                } else {
                    ModelFeeReference::create($attrs);
                }

                $affected[] = ['brand' => $brand, 'model' => $variant, 'area' => $area];
            }
        } elseif ($action === 'edit') {
            $oldFee = isset($payload['old_lto_fee']) ? round((float) $payload['old_lto_fee'], 2) : null;
            $newFee = round((float) ($payload['lto_fee'] ?? 0.00), 2);

            foreach ($areas as $area) {
                $areaAliases = app(LtoRequestWorkflow::class)->areaAliases($area);
                $refs = ModelFeeReference::query()
                    ->whereRaw('UPPER(TRIM(brand)) = ?', [$brand])
                    ->whereRaw('UPPER(TRIM(model)) = ?', [$upperVariant])
                    ->whereIn(DB::raw('UPPER(TRIM(region))'), $areaAliases)
                    ->get();

                if ($refs->isEmpty()) {
                    $preset = RfpRates::presetFor($area, $brand);
                    $pnp = round((float) ($preset['pnp_fee'] ?? 200.00), 2);
                    $misc = round((float) ($preset['misc_fee'] ?? 0.00), 2);
                    $pnpSop = round((float) ($preset['pnp_sop'] ?? 0.00), 2);
                    $ltoSop = round((float) ($preset['lto_sop'] ?? 0.00), 2);
                    ModelFeeReference::create([
                        'brand' => $brand,
                        'model' => $variant,
                        'region' => $area,
                        'lto_fee' => $newFee,
                        'pnp_fee' => $pnp,
                        'misc_fee' => $misc,
                        'pnp_sop' => $pnpSop,
                        'lto_sop' => $ltoSop,
                        'lto_convenience_fee' => round((float) ($preset['lto_convenience_fee'] ?? 60.00), 2),
                        'third_party_lto_fee' => $newFee,
                        'third_party_pnp_fee' => 0.00,
                        'service_fee' => round((float) ($preset['service_fee'] ?? 0.00), 2),
                        'convenience_fee' => round((float) ($preset['convenience_fee'] ?? 60.00), 2),
                        'third_party_convenience_fee' => round((float) ($preset['convenience_fee'] ?? 60.00), 2),
                        'total_fee' => round($newFee + $pnp + $misc + $pnpSop + $ltoSop, 2),
                        'use_model_fees' => true,
                        'use_third_party_model_fees' => true,
                        'is_custom_imported' => true,
                    ]);
                } else {
                    foreach ($refs as $ref) {
                        $updates = [
                            'lto_fee' => $newFee,
                            'third_party_lto_fee' => $newFee,
                            'use_model_fees' => true,
                            'total_fee' => round(
                                $newFee
                                + (float) $ref->pnp_fee
                                + (float) $ref->misc_fee
                                + (float) $ref->pnp_sop
                                + (float) $ref->lto_sop,
                                2
                            ),
                        ];
                        if (is_array($ref->third_party_schedules) && $ref->third_party_schedules !== []) {
                            $schedules = $ref->third_party_schedules;
                            foreach ($schedules as $sKey => $sched) {
                                if ($oldFee === null || round((float) ($sched['lto_fee'] ?? -1), 2) === $oldFee) {
                                    $schedules[$sKey]['lto_fee'] = $newFee;
                                }
                            }
                            $updates['third_party_schedules'] = $schedules;
                        }
                        $ref->update($updates);
                    }
                }

                $affected[] = ['brand' => $brand, 'model' => $variant, 'area' => $area];
            }
        } elseif ($action === 'delete') {
            foreach ($areas as $area) {
                $areaAliases = app(LtoRequestWorkflow::class)->areaAliases($area);
                ModelFeeReference::query()
                    ->whereRaw('UPPER(TRIM(brand)) = ?', [$brand])
                    ->whereRaw('UPPER(TRIM(model)) = ?', [$upperVariant])
                    ->whereIn(DB::raw('UPPER(TRIM(region))'), $areaAliases)
                    ->delete();

                // Record exclusion so ensureModelFeeReferences() / VehicleLtoCosting never re-seeds deleted default models
                ExcludedFeeModel::firstOrCreate([
                    'brand' => $brand,
                    'model' => $variant,
                    'region' => $area,
                ]);
            }

            // If no references for this brand+variant remain in any area, clean up orphaned FeeModelAliases
            $stillExists = ModelFeeReference::query()
                ->whereRaw('UPPER(TRIM(brand)) = ?', [$brand])
                ->whereRaw('UPPER(TRIM(model)) = ?', [$upperVariant])
                ->exists();
            if (! $stillExists && RfpRates::tableExists('fee_model_aliases')) {
                FeeModelAlias::query()
                    ->whereRaw('UPPER(TRIM(brand)) = ?', [$brand])
                    ->whereRaw('UPPER(TRIM(model)) = ?', [$upperVariant])
                    ->delete();
            }
        }

        return $affected;
    }

    private function applyLegacyBrandCellChange(array $payload): void
    {
        $brand = VehicleBrands::normalize($payload['brand'] ?? '');
        $model = trim((string) ($payload['model'] ?? ''));
        $area = RfpRates::canonicalArea((string) ($payload['area'] ?? 'NCR'));
        $column = (string) ($payload['column'] ?? '');
        $value = round((float) ($payload['value'] ?? 0.00), 2);

        if ($brand === '' || $model === '' || $column === '') {
            return;
        }

        $ref = ModelFeeReference::query()
            ->whereRaw('UPPER(TRIM(brand)) = ?', [$brand])
            ->whereRaw('UPPER(TRIM(model)) = ?', [mb_strtoupper($model)])
            ->whereRaw('UPPER(TRIM(region)) = ?', [$area])
            ->first();

        if (! $ref) {
            return;
        }

        if (in_array($column, ['lto_fee', 'pnp_fee', 'misc_fee', 'pnp_sop', 'lto_sop', 'lto_convenience_fee', 'third_party_lto_fee', 'third_party_pnp_fee', 'service_fee', 'convenience_fee', 'third_party_convenience_fee'], true)) {
            $ref->{$column} = $value;
            $ref->total_fee = round(
                (float) $ref->lto_fee
                + (float) $ref->pnp_fee
                + (float) $ref->misc_fee
                + (float) $ref->pnp_sop
                + (float) $ref->lto_sop,
                2
            );
            $ref->save();
        }
    }

    private function syncVehiclesForArea(string $area): void
    {
        if (! RfpRates::tableExists('lto_records')) {
            return;
        }
        $areaAliases = app(LtoRequestWorkflow::class)->areaAliases($area);
        $records = LtoRecord::query()
            ->whereIn(DB::raw('UPPER(TRIM(region))'), $areaAliases)
            ->get();

        foreach ($records as $record) {
            if ($record->hasSubmittedRegistrationRfp()) {
                continue;
            }
            $procChannel = ($record->processor_type === 'outsource' || $record->processor_name === 'Rehistro PH')
                ? 'Rehistro PH'
                : null;
            $fees = RfpRates::feeBreakdownFor($record, LtoRequestWorkflow::REGISTRATION, $procChannel);
            $record->update([
                ...array_intersect_key($fees, array_flip(RfpRates::FEE_FIELDS)),
                'total_fee' => $fees['total'],
            ]);
        }
    }

    private function syncVehiclesForModelArea(string $brand, string $model, string $area): void
    {
        if (! RfpRates::tableExists('lto_records')) {
            return;
        }
        $areaAliases = app(LtoRequestWorkflow::class)->areaAliases($area);
        $records = LtoRecord::query()
            ->whereRaw('UPPER(TRIM(brand)) = ?', [$brand])
            ->whereIn(DB::raw('UPPER(TRIM(region))'), $areaAliases)
            ->get();

        $catalog = app(VehicleFeeCatalog::class);
        $targetKey = $catalog->modelKey($brand, $model);

        foreach ($records as $record) {
            $matched = $catalog->resolve($brand, $record->model, $area);
            if (! $matched || $catalog->modelKey($brand, $matched->model) !== $targetKey) {
                continue;
            }
            if ($record->hasSubmittedRegistrationRfp()) {
                continue;
            }
            $procChannel = ($record->processor_type === 'outsource' || $record->processor_name === 'Rehistro PH')
                ? 'Rehistro PH'
                : null;
            $fees = RfpRates::feeBreakdownFor($record, LtoRequestWorkflow::REGISTRATION, $procChannel);
            $record->update([
                ...array_intersect_key($fees, array_flip(RfpRates::FEE_FIELDS)),
                'total_fee' => $fees['total'],
            ]);
        }
    }
}
