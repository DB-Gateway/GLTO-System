<?php

namespace App\Http\Controllers;

use App\Models\AreaFeeRate;
use App\Models\FeePayee;
use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\ScopedFeeRate;
use App\Models\User;
use App\Services\FeeTemplateImportExportService;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use App\Services\VehicleLtoCosting;
use App\Services\VehicleFeeCatalog;
use App\Services\ThirdPartyFeeSchedule;
use App\Support\VehicleBranches;
use App\Support\VehicleBrands;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class ModelFeeReferenceController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        RfpRates::ensureModelFeeReferences();

        $dealerArea = null;
        $allowedAreas = null;
        if ($user->isDealers()) {
            $dealerArea = $user->assignedArea();
            $dealerBranch = VehicleBranches::find($user->branch);
            abort_if($dealerArea === null || ! $dealerBranch || $dealerBranch['region'] !== $dealerArea, 403);
            $request->merge(['region' => $dealerArea, 'rate_area' => $dealerArea]);
            $allowedAreas = [$dealerArea];
        } elseif ($user->usesAreaCheckboxes() && ! $user->hasAllAreaAccess()) {
            $allowedAreas = $user->accessibleAreas();
        }

        $allPayees = RfpRates::allFeePayees();
        if ($allowedAreas !== null) {
            $allPayees = $allPayees
                ->filter(fn ($payee) => in_array(RfpRates::canonicalArea((string) $payee->area), $allowedAreas, true))
                ->values();
        }
        $filterPayees = $allPayees
            ->whereIn('channel', FeePayee::CHANNELS)
            ->sortBy('payee_name')
            ->unique(fn ($payee) => $payee->channel.'|'.$payee->payee_name)
            ->groupBy('channel')
            ->map(fn ($payees) => $payees->pluck('payee_name')->values());
        $validPayeeFilters = $filterPayees->flatMap(
            fn ($payees, $channel) => $payees->map(fn ($payee) => $channel.'|'.$payee)
        )->all();

        $request->validate([
            'brand' => 'nullable|string|max:255',
            'region' => 'nullable|string|max:80',
            'bu' => 'nullable|string|max:32',
            'search' => 'nullable|string|max:255',
            'rate_channel' => ['nullable', Rule::in(['lto', 'third_party'])],
            'rate_scope' => ['nullable', Rule::in(['area', 'area_brand'])],
            'rate_area' => ['nullable', Rule::in(array_keys(RfpRates::all()))],
            'rate_brand' => ['nullable', Rule::in(VehicleBrands::allOptions())],
        ]);
        if ($user->isLTOAdmin()) {
            $request->validate([
                'model' => 'nullable|string|max:255',
                'payee' => ['nullable', 'string', Rule::in($validPayeeFilters)],
            ]);
            if ($request->filled('model') && ! $request->filled('brand')) {
                throw ValidationException::withMessages([
                    'model' => 'Select a brand before selecting a model.',
                ]);
            }
        }
        $workflow = app(LtoRequestWorkflow::class);
        $baseQuery = ModelFeeReference::query();
        if ($allowedAreas !== null) {
            if ($allowedAreas === []) {
                $baseQuery->whereRaw('1 = 0');
            } else {
                $baseQuery->whereIn(DB::raw('UPPER(TRIM(region))'), $workflow->areasAliases($allowedAreas));
            }
        }

        $query = clone $baseQuery;
        if ($request->filled('brand')) {
            $query->where('brand', $request->input('brand'));
        }
        if (! $dealerArea && $request->filled('region')) {
            $query->whereIn(DB::raw('UPPER(TRIM(region))'), $workflow->areaAliases((string) $request->input('region')));
        }
        if ($request->filled('bu')) {
            $buFilter = strtoupper(trim((string) $request->input('bu')));
            $buMatches = VehicleBranches::findByBu($buFilter);
            $buPairs = collect($buMatches)
                ->filter(fn (array $entry) => filled($entry['brand']) && filled($entry['region']))
                ->unique(fn (array $entry) => strtoupper($entry['brand']).'|'.strtoupper($entry['region']))
                ->values();

            $query->where(function ($buQuery) use ($buFilter, $buPairs, $workflow) {
                $buQuery->whereRaw("UPPER(TRIM(COALESCE(bu, ''))) = ?", [$buFilter]);
                if ($buPairs->isNotEmpty()) {
                    $buQuery->orWhere(function ($derivedQuery) use ($buPairs, $workflow) {
                        $derivedQuery->whereRaw("TRIM(COALESCE(bu, '')) = ''")
                            ->where(function ($pairQuery) use ($buPairs, $workflow) {
                                foreach ($buPairs as $pair) {
                                    $aliases = $workflow->areaAliases($pair['region']);
                                    $pairQuery->orWhere(function ($branchPair) use ($pair, $aliases) {
                                        $branchPair->whereRaw('UPPER(TRIM(brand)) = ?', [strtoupper($pair['brand'])])
                                            ->whereIn(DB::raw('UPPER(TRIM(region))'), $aliases);
                                    });
                                }
                            });
                    });
                }
            });
        }
        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $searchUpper = strtoupper($search);
            $isBuLikeSearch = in_array($searchUpper, VehicleBranches::allBuCodes(), true)
                || preg_match('/^[A-Z]{1,3}\d+[A-Z0-9]*$/', $searchUpper) === 1;
            $matchingBus = $isBuLikeSearch
                ? array_values(array_filter(VehicleBranches::allBuCodes(), static fn (string $code): bool => str_contains($code, $searchUpper)))
                : [];
            $buPairs = collect($matchingBus)
                ->flatMap(fn (string $code) => VehicleBranches::findByBu($code))
                ->filter(fn (array $entry) => filled($entry['brand']) && filled($entry['region']))
                ->unique(fn (array $entry) => strtoupper($entry['brand']).'|'.strtoupper($entry['region']))
                ->values();

            $query->where(function ($searchQuery) use ($search, $searchUpper, $buPairs, $workflow) {
                $searchQuery->where('model', 'like', '%'.$search.'%')
                    ->orWhereRaw("UPPER(COALESCE(bu, '')) LIKE ?", ['%'.$searchUpper.'%']);
                if ($buPairs->isNotEmpty()) {
                    $searchQuery->orWhere(function ($derivedQuery) use ($buPairs, $workflow) {
                        $derivedQuery->whereRaw("TRIM(COALESCE(bu, '')) = ''")
                            ->where(function ($pairQuery) use ($buPairs, $workflow) {
                                foreach ($buPairs as $pair) {
                                    $aliases = $workflow->areaAliases($pair['region']);
                                    $pairQuery->orWhere(function ($branchPair) use ($pair, $aliases) {
                                        $branchPair->whereRaw('UPPER(TRIM(brand)) = ?', [strtoupper($pair['brand'])])
                                            ->whereIn(DB::raw('UPPER(TRIM(region))'), $aliases);
                                    });
                                }
                            });
                    });
                }
            });
        }
        if ($user->isLTOAdmin() && $request->filled('model')) {
            $query->where('model', $request->input('model'));
        }
        if (! $request->filled('payee') && $request->input('rate_channel') === 'third_party' && is_string($request->input('rate_third_party')) && $request->filled('rate_third_party')) {
            $provider = trim($request->input('rate_third_party'));
            $providerUpper = strtoupper($provider);
            $areas = $allPayees
                ->filter(fn ($payee) => $payee->channel === FeePayee::CHANNEL_THIRD_PARTY && strtoupper(trim((string) $payee->payee_name)) === $providerUpper)
                ->pluck('area')->flatMap(fn ($area) => $workflow->areaAliases($area))->unique()->all();
            $query->where(function ($providerQuery) use ($areas, $provider) {
                $providerQuery->whereIn(DB::raw('UPPER(TRIM(region))'), $areas)
                    ->orWhereRaw('UPPER(TRIM(third_party_payee)) = ?', [strtoupper($provider)]);
            });
        }
        if ($user->isLTOAdmin() && $request->filled('payee')) {
            [$payeeChannel, $payeeName] = explode('|', $request->input('payee'), 2);
            $request->merge(['rate_channel' => $payeeChannel === FeePayee::CHANNEL_THIRD_PARTY ? 'third_party' : 'lto']);
            if ($payeeChannel === FeePayee::CHANNEL_THIRD_PARTY) {
                $request->merge(['rate_third_party' => $payeeName]);
                $payeeUpper = strtoupper(trim($payeeName));
                $areas = $allPayees
                    ->filter(fn ($payee) => $payee->channel === $payeeChannel && strtoupper(trim((string) $payee->payee_name)) === $payeeUpper)
                    ->pluck('area')->flatMap(fn ($area) => $workflow->areaAliases($area))->unique()->all();
                $query->where(function ($providerQuery) use ($areas, $payeeName) {
                    $providerQuery->whereIn(DB::raw('UPPER(TRIM(region))'), $areas)
                        ->orWhereRaw('UPPER(TRIM(third_party_payee)) = ?', [strtoupper(trim($payeeName))]);
                });
            } else {
            $payeeColumn = $payeeChannel === FeePayee::CHANNEL_LTO ? 'lto_payee' : 'third_party_payee';
            $areaExpression = static fn (string $table): string => "CASE UPPER(TRIM({$table}.region))"
                ." WHEN 'SL' THEN 'SOUTH LUZON' WHEN 'NL' THEN 'NORTH LUZON'"
                ." WHEN 'PAL' THEN 'PALAWAN' WHEN 'NEG' THEN 'NEGROS'"
                ." WHEN 'ISA' THEN 'ISABELA' WHEN 'SAB' THEN 'ISABELA' WHEN 'SABELA' THEN 'ISABELA'"
                ." WHEN 'CDO' THEN 'CAGAYAN DE ORO' WHEN 'DVO' THEN 'DAVAO'"
                ." WHEN 'CEB' THEN 'CEBU' WHEN 'CAM' THEN 'CAMARINES SUR'"
                ." WHEN 'CAM SUR' THEN 'CAMARINES SUR' WHEN 'CAMSUR' THEN 'CAMARINES SUR'"
                ." ELSE UPPER(TRIM({$table}.region)) END";
            $currentArea = $areaExpression('model_fee_references');
            $defaultTps = [];
            foreach (array_keys(RfpRates::all()) as $ar) {
                $defaultTps[$ar] = RfpRates::thirdPartyPayeeFor($ar);
            }
            $fallbackPayee = $payeeChannel === FeePayee::CHANNEL_LTO
                ? RfpRates::defaultLtoPayeesByArea()
                : $defaultTps;
            $fallbackCase = 'CASE '.$currentArea;
            foreach ($fallbackPayee as $area => $name) {
                $escapedArea = str_replace("'", "''", $area);
                $escapedName = str_replace("'", "''", $name);
                $fallbackCase .= " WHEN '{$escapedArea}' THEN '{$escapedName}'";
            }
            $fallbackCase .= ' END';
            $rowPayee = "COALESCE(NULLIF(TRIM(model_fee_references.{$payeeColumn}), ''), "
                ."(SELECT NULLIF(TRIM(scoped_fee_rates.{$payeeColumn}), '') FROM scoped_fee_rates"
                ." WHERE scoped_fee_rates.area = {$currentArea}"
                ." AND UPPER(TRIM(scoped_fee_rates.brand)) = UPPER(TRIM(model_fee_references.brand))"
                ." AND scoped_fee_rates.branch = '' LIMIT 1), "
                ."(SELECT NULLIF(TRIM(model_fee_fallback.{$payeeColumn}), '') FROM model_fee_references AS model_fee_fallback"
                ." WHERE UPPER(TRIM(model_fee_fallback.brand)) = UPPER(TRIM(model_fee_references.brand))"
                ." AND {$areaExpression('model_fee_fallback')} = {$currentArea}"
                ." AND NULLIF(TRIM(model_fee_fallback.{$payeeColumn}), '') IS NOT NULL"
                ." ORDER BY model_fee_fallback.id LIMIT 1), "
                ."(SELECT TRIM(fee_payees.payee_name) FROM fee_payees"
                ." WHERE fee_payees.area = {$currentArea} AND fee_payees.channel = '{$payeeChannel}'"
                ." ORDER BY fee_payees.sort_order, fee_payees.id LIMIT 1), {$fallbackCase})";
            $query->whereRaw("UPPER(TRIM({$rowPayee})) = ?", [strtoupper(trim($payeeName))]);
            }
        }
        $fees = $query->orderBy('brand')->orderBy('model')->paginate(20)->withQueryString();
        $catalog = app(VehicleFeeCatalog::class);
        $observedBrands = (clone $baseQuery)->distinct()->pluck('brand');
        $brands = collect(VehicleBranches::filterOptionsFor($user, $observedBrands)['brands']);
        $modelsByBrand = $user->isLTOAdmin()
            ? (clone $baseQuery)->select('brand', 'model')->distinct()->orderBy('brand')->orderBy('model')
                ->get()->groupBy('brand')->map(fn ($brandModels) => $brandModels->pluck('model')->values())
            : collect();
        $areaRates = RfpRates::all();
        if ($allowedAreas !== null) {
            $areaRates = array_intersect_key($areaRates, array_flip($allowedAreas));
        }
        $regions = array_keys($areaRates);
        $feePresetBrands = VehicleBrands::allOptions();
        $scopedFeeRates = array_values(array_filter(RfpRates::scopedPresets(), fn ($rate) => in_array($rate['area'], $regions, true)));
        $selectedRateChannel = in_array($request->input('rate_channel'), ['lto', 'third_party'], true)
            ? $request->input('rate_channel')
            : 'lto';

        $areaPayees = [];
        foreach ($regions as $regionArea) {
            $areaPayees[$regionArea] = [
                'lto' => RfpRates::ltoPayeeFor($regionArea),
                'third_party' => RfpRates::thirdPartyPayeeFor($regionArea),
            ];
        }

        $defaultLtoPayeesForRegions = $allowedAreas !== null
            ? array_intersect_key(RfpRates::defaultLtoPayeesByArea(), array_flip($regions))
            : RfpRates::defaultLtoPayeesByArea();
        $availableLtoPayees = $allPayees
            ->where('channel', FeePayee::CHANNEL_LTO)
            ->pluck('payee_name')
            ->merge(array_values($defaultLtoPayeesForRegions))
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        $tpFromPayees = $allPayees->where('channel', FeePayee::CHANNEL_THIRD_PARTY)->pluck('payee_name');
        $tpFromModels = $catalog->allPayeeRows()
            ->when($allowedAreas !== null, fn ($rows) => $rows->filter(
                fn ($row) => in_array(RfpRates::canonicalArea((string) ($row->region ?? '')), $allowedAreas, true)
            ))
            ->pluck('third_party_payee')
            ->filter(fn ($v) => $v !== null && trim((string) $v) !== '');
        $tpFromScoped = collect($scopedFeeRates)
            ->pluck('third_party_payee')
            ->filter(fn ($v) => $v !== null && trim((string) $v) !== '');

        $availableThirdPartyPayees = $tpFromPayees
            ->concat($tpFromModels)
            ->concat($tpFromScoped)
            ->map(fn ($p) => trim((string) $p))
            ->filter()
            ->unique(fn ($p) => strtoupper($p))
            ->sort(fn ($a, $b) => strcasecmp($a, $b))
            ->values()
            ->all();

        if (empty($availableThirdPartyPayees)) {
            $availableThirdPartyPayees = ['REHISTRO PH'];
        }

        $selectedThirdPartyPayee = $request->input('rate_third_party', $request->input('third_party_payee'));
        if (! is_string($selectedThirdPartyPayee) || ! in_array($selectedThirdPartyPayee, $availableThirdPartyPayees, true)) {
            $selectedThirdPartyPayee = $availableThirdPartyPayees[0] ?? '';
        }

        $defaultLtoByArea = RfpRates::defaultLtoPayeesByArea();
        $feePayeesGrouped = $allPayees
            ->where('channel', FeePayee::CHANNEL_LTO)
            ->groupBy(fn ($item) => RfpRates::canonicalArea($item->area));

        $availableLtoPayeesByArea = [];
        foreach ($regions as $regionArea) {
            $canonical = RfpRates::canonicalArea($regionArea);
            $defaultPayee = $defaultLtoByArea[$canonical] ?? RfpRates::ltoPayeeFor($canonical);
            $areaLiaisons = collect([$defaultPayee]);
            if (isset($feePayeesGrouped[$canonical])) {
                $areaLiaisons = $areaLiaisons->merge($feePayeesGrouped[$canonical]->pluck('payee_name'));
            }
            $availableLtoPayeesByArea[$regionArea] = $areaLiaisons
                ->filter(fn ($v) => filled($v))
                ->unique()
                ->values()
                ->all();
        }

        $feeTpPayeesGrouped = $allPayees
            ->where('channel', FeePayee::CHANNEL_THIRD_PARTY)
            ->groupBy(fn ($item) => RfpRates::canonicalArea($item->area));

        $availableThirdPartyPayeesByArea = [];
        foreach ($regions as $regionArea) {
            $canonical = RfpRates::canonicalArea($regionArea);
            $defaultTp = RfpRates::thirdPartyPayeeFor($canonical);
            $areaTps = collect(filled($defaultTp) ? [$defaultTp] : []);
            if (isset($feeTpPayeesGrouped[$canonical])) {
                $areaTps = $areaTps->merge($feeTpPayeesGrouped[$canonical]->pluck('payee_name'));
            }
            if ($areaTps->isEmpty()) {
                $areaTps = collect($availableThirdPartyPayees);
            }
            $availableThirdPartyPayeesByArea[$regionArea] = $areaTps
                ->filter(fn ($v) => filled($v))
                ->unique()
                ->values()
                ->all();
        }

        // Calculate card metrics in a single aggregate query and reuse paginator total.
        $baseMetrics = (clone $baseQuery)
            ->selectRaw('COUNT(*) as total_count, AVG(lto_fee) as avg_fee, MIN(lto_fee) as min_fee, MAX(lto_fee) as max_fee')
            ->first();
        $totalReferences = (int) ($baseMetrics->total_count ?? 0);
        $filteredReferencesCount = $fees->total();
        $averageFee = (float) ($baseMetrics->avg_fee ?? 0);
        $minFee = (float) ($baseMetrics->min_fee ?? 0);
        $maxFee = (float) ($baseMetrics->max_fee ?? 0);
        $costingSource = VehicleLtoCosting::SOURCE;
        $missingCostingPrices = collect(VehicleLtoCosting::missingPrices())->groupBy('brand');
        $csvBus = collect(VehicleBranches::buEntries())
            ->when($allowedAreas !== null, fn ($entries) => $entries->filter(fn (array $e) => $e['region'] === null || in_array($e['region'], $allowedAreas, true)))
            ->pluck('bu');
        $dbBus = (clone $baseQuery)->whereNotNull('bu')->where('bu', '<>', '')->distinct()->pluck('bu');
        $availableBus = $csvBus->merge($dbBus)
            ->map(fn ($bu) => strtoupper(trim((string) $bu)))
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        // Preload VehicleFeeCatalog for all brands on this page to prevent per-row Blade N+1 queries.
        $pageBrands = $fees->getCollection()->pluck('brand')->filter()->unique()->values()->all();
        if ($pageBrands !== []) {
            app(VehicleFeeCatalog::class)->preloadBrands($pageBrands);
        }

        return view('fees.index', compact(
            'fees',
            'dealerArea',
            'brands',
            'regions',
            'availableBus',
            'areaRates',
            'areaPayees',
            'availableLtoPayees',
            'availableThirdPartyPayees',
            'availableLtoPayeesByArea',
            'availableThirdPartyPayeesByArea',
            'filterPayees',
            'modelsByBrand',
            'feePresetBrands',
            'scopedFeeRates',
            'selectedRateChannel',
            'selectedThirdPartyPayee',
            'totalReferences',
            'filteredReferencesCount',
            'averageFee',
            'minFee',
            'maxFee',
            'costingSource',
            'missingCostingPrices'
        ));
    }

    public function updateArea(Request $request, string $area)
    {
        $area = $this->authorizeFeeArea($request, $area);
        abort_unless(array_key_exists($area, RfpRates::all()), 404);
        $scope = $request->input('scope', 'area');
        $channel = $request->input('channel', 'lto');
        $hasExplicitChannel = $request->has('channel');

        if (is_string($request->input('brand'))) {
            $request->merge(['brand' => VehicleBrands::normalize($request->input('brand'))]);
        }

        $channelRules = $channel === 'third_party'
            ? [
                'third_party_payee' => 'nullable|string|max:120',
                'third_party_pnp_fee' => 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
                'service_fee' => 'required|numeric|decimal:0,2|min:0|max:99999999.99',
                'convenience_fee' => 'required|numeric|decimal:0,2|min:0|max:99999999.99',
                'pnp_fee' => 'prohibited',
                'misc_fee' => 'prohibited',
                'pnp_sop' => 'prohibited',
                'lto_sop' => 'prohibited',
                'lto_convenience_fee' => 'prohibited',
                'plate_ending_fee' => 'prohibited',
                'short_payment_amount' => 'prohibited',
            ]
            : [
                ...$this->areaFeeRules($hasExplicitChannel),
                'lto_payee' => 'nullable|string|max:120',
                'lto_convenience_fee' => 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
            ];

        $validated = $request->validate([
            ...$channelRules,
            'scope' => ['sometimes', 'required', Rule::in(['area', 'area_brand'])],
            'channel' => ['sometimes', 'required', Rule::in(['lto', 'third_party'])],
            'brand' => $scope === 'area' ? 'exclude' : ['required', Rule::in(VehicleBrands::allOptions())],
            'branch' => 'prohibited',
        ]);

        $brand = $validated['brand'] ?? '';
        $user = $request->user();

        DB::transaction(function () use ($scope, $channel, $hasExplicitChannel, $area, $brand, $validated, $request, $user) {
            $areaRow = AreaFeeRate::where('area', $area)->lockForUpdate()->firstOrFail();
            ScopedFeeRate::where('area', $area)->where('branch', '<>', '')->delete();

            if ($channel === 'third_party') {
                $tpPayee = isset($validated['third_party_payee']) ? trim(preg_replace('/\s+/', ' ', (string) $validated['third_party_payee'])) : '';

                if ($scope === 'area') {
                    $areaRow->update([
                        'third_party_pnp_fee' => 0.00,
                        'service_fee' => $validated['service_fee'],
                        'convenience_fee' => $validated['convenience_fee'],
                        'updated_by' => $user->id,
                    ]);

                    if ($tpPayee !== '') {
                        $this->setPrimaryAreaPayee($area, FeePayee::CHANNEL_THIRD_PARTY, $tpPayee, $user);
                    }

                    ScopedFeeRate::where('area', $area)->update([
                        'third_party_pnp_fee' => 0.00,
                        'service_fee' => $validated['service_fee'],
                        'convenience_fee' => $validated['convenience_fee'],
                        'third_party_payee' => null,
                        'updated_by' => $user->id,
                    ]);
                    $this->cleanupRedundantScopedPresets($areaRow->fresh());
                } else {
                    $existingScoped = ScopedFeeRate::where('area', $area)->where('brand', $brand)->where('branch', '')->first();
                    $scopedData = [
                        'pnp_fee' => $existingScoped ? $existingScoped->pnp_fee : $areaRow->pnp_fee,
                        'misc_fee' => $existingScoped ? $existingScoped->misc_fee : $areaRow->misc_fee,
                        'pnp_sop' => $existingScoped ? $existingScoped->pnp_sop : ($areaRow->pnp_sop ?? 0),
                        'lto_sop' => $existingScoped ? $existingScoped->lto_sop : ($areaRow->lto_sop ?? 0),
                        'lto_convenience_fee' => $existingScoped ? $existingScoped->lto_convenience_fee : ($areaRow->lto_convenience_fee ?? 0),
                        'third_party_pnp_fee' => 0.00,
                        'service_fee' => $validated['service_fee'],
                        'convenience_fee' => $validated['convenience_fee'],
                        'updated_by' => $user->id,
                    ];
                    if ($request->has('third_party_payee')) {
                        $scopedData['third_party_payee'] = $tpPayee !== '' ? $tpPayee : null;
                        if ($tpPayee !== '') {
                            $this->ensurePayeeRegistered($area, FeePayee::CHANNEL_THIRD_PARTY, $tpPayee, $user);
                        }
                    }
                    ScopedFeeRate::updateOrCreate(['area' => $area, 'brand' => $brand, 'branch' => ''], $scopedData);
                }

                $areaAliases = app(LtoRequestWorkflow::class)->areaAliases($area);
                foreach (ModelFeeReference::whereIn(DB::raw('UPPER(TRIM(region))'), $areaAliases)->get() as $modelRef) {
                    if ($brand !== '' && VehicleBrands::normalize($modelRef->brand) !== $brand) {
                        continue;
                    }
                    $modelUpdate = [
                        'third_party_pnp_fee' => 0.00,
                        'service_fee' => $validated['service_fee'],
                        'third_party_convenience_fee' => $validated['convenience_fee'],
                        'convenience_fee' => $validated['convenience_fee'],
                        'use_third_party_model_fees' => false,
                    ];
                    if ($scope === 'area' && $tpPayee !== '') {
                        $modelUpdate['third_party_payee'] = null;
                    } elseif ($scope === 'area_brand' && $request->has('third_party_payee')) {
                        $modelUpdate['third_party_payee'] = $tpPayee !== '' ? $tpPayee : null;
                    }
                    $modelRef->update($modelUpdate);
                }
            } else {
                $ltoPayee = isset($validated['lto_payee']) ? trim(preg_replace('/\s+/', ' ', (string) $validated['lto_payee'])) : '';

                if ($scope === 'area') {
                    $updateData = [
                        'lto_fee' => 0,
                        'pnp_fee' => $validated['pnp_fee'],
                        'misc_fee' => $validated['misc_fee'],
                        'updated_by' => $user->id,
                    ];
                    foreach (['pnp_sop', 'lto_sop', 'lto_convenience_fee'] as $optField) {
                        if (array_key_exists($optField, $validated) && $validated[$optField] !== null) {
                            $updateData[$optField] = $validated[$optField];
                        }
                    }
                    if (! $hasExplicitChannel) {
                        foreach (['convenience_fee', 'service_fee'] as $legacyField) {
                            if (array_key_exists($legacyField, $validated) && $validated[$legacyField] !== null) {
                                $updateData[$legacyField] = $validated[$legacyField];
                            }
                        }
                    }
                    $areaRow->update($updateData);

                    if ($ltoPayee !== '') {
                        $this->setPrimaryAreaPayee($area, FeePayee::CHANNEL_LTO, $ltoPayee, $user);
                    }

                    $freshArea = $areaRow->fresh();
                    ScopedFeeRate::where('area', $area)->update([
                        'pnp_fee' => $freshArea->pnp_fee,
                        'misc_fee' => $freshArea->misc_fee,
                        'pnp_sop' => $freshArea->pnp_sop ?? 0,
                        'lto_sop' => $freshArea->lto_sop ?? 0,
                        'lto_convenience_fee' => $freshArea->lto_convenience_fee ?? 0,
                        'lto_payee' => null,
                        'updated_by' => $user->id,
                    ]);
                    $this->cleanupRedundantScopedPresets($freshArea);
                } else {
                    $existingScoped = ScopedFeeRate::where('area', $area)->where('brand', $brand)->where('branch', '')->first();
                    $scopedData = [
                        'pnp_fee' => $validated['pnp_fee'],
                        'misc_fee' => $validated['misc_fee'],
                        'pnp_sop' => array_key_exists('pnp_sop', $validated) && $validated['pnp_sop'] !== null
                            ? $validated['pnp_sop']
                            : ($existingScoped ? $existingScoped->pnp_sop : ($areaRow->pnp_sop ?? 0)),
                        'lto_sop' => array_key_exists('lto_sop', $validated) && $validated['lto_sop'] !== null
                            ? $validated['lto_sop']
                            : ($existingScoped ? $existingScoped->lto_sop : ($areaRow->lto_sop ?? 0)),
                        'lto_convenience_fee' => array_key_exists('lto_convenience_fee', $validated) && $validated['lto_convenience_fee'] !== null
                            ? $validated['lto_convenience_fee']
                            : ($existingScoped ? $existingScoped->lto_convenience_fee : ($areaRow->lto_convenience_fee ?? 0)),
                        'third_party_pnp_fee' => 0.00,
                        'service_fee' => $existingScoped ? $existingScoped->service_fee : ($areaRow->service_fee ?? 0.00),
                        'convenience_fee' => $existingScoped ? $existingScoped->convenience_fee : ($areaRow->convenience_fee ?? 60),
                        'updated_by' => $user->id,
                    ];
                    if ($request->has('lto_payee')) {
                        $scopedData['lto_payee'] = $ltoPayee !== '' ? $ltoPayee : null;
                        if ($ltoPayee !== '') {
                            $this->ensurePayeeRegistered($area, FeePayee::CHANNEL_LTO, $ltoPayee, $user);
                        }
                    }
                    ScopedFeeRate::updateOrCreate(['area' => $area, 'brand' => $brand, 'branch' => ''], $scopedData);
                }

                $areaAliases = app(LtoRequestWorkflow::class)->areaAliases($area);
                foreach (ModelFeeReference::whereIn(DB::raw('UPPER(TRIM(region))'), $areaAliases)->get() as $modelRef) {
                    if ($brand !== '' && VehicleBrands::normalize($modelRef->brand) !== $brand) {
                        continue;
                    }
                    $rate = RfpRates::presetFor($modelRef->region, $modelRef->brand);
                    $modelUpdate = [
                        'pnp_fee' => $rate['pnp_fee'],
                        'misc_fee' => $rate['misc_fee'],
                        'has_row_pnp_misc_override' => false,
                        'service_fee' => $modelRef->use_third_party_model_fees ? $modelRef->service_fee : 0,
                    ];
                    if (! $modelRef->use_sop_model_fees) {
                        $modelUpdate['pnp_sop'] = $rate['pnp_sop'] ?? 0;
                        $modelUpdate['lto_sop'] = $rate['lto_sop'] ?? 0;
                    }
                    if (array_key_exists('pnp_sop', $validated) || array_key_exists('lto_sop', $validated)) {
                        $modelUpdate['pnp_sop'] = $rate['pnp_sop'] ?? 0;
                        $modelUpdate['lto_sop'] = $rate['lto_sop'] ?? 0;
                        $modelUpdate['use_sop_model_fees'] = false;
                    }
                    if (array_key_exists('lto_convenience_fee', $validated) && $validated['lto_convenience_fee'] !== null) {
                        $modelUpdate['lto_convenience_fee'] = $validated['lto_convenience_fee'];
                    }
                    if ($scope === 'area' && $ltoPayee !== '') {
                        $modelUpdate['lto_payee'] = null;
                    } elseif ($scope === 'area_brand' && $request->has('lto_payee')) {
                        $modelUpdate['lto_payee'] = $ltoPayee !== '' ? $ltoPayee : null;
                    }
                    $modelRef->update($modelUpdate);
                }
            }

            $areaAliases = app(LtoRequestWorkflow::class)->areaAliases($area);
            foreach (LtoRecord::whereIn(DB::raw('UPPER(TRIM(region))'), $areaAliases)->get() as $record) {
                if ($brand !== '' && VehicleBrands::normalize($record->brand) !== $brand) {
                    continue;
                }
                if ($record->hasSubmittedRegistrationRfp()) {
                    continue;
                }
                $fees = RfpRates::feeBreakdownFor($record, LtoRequestWorkflow::REGISTRATION);
                $record->update([
                    ...array_intersect_key($fees, array_flip(RfpRates::FEE_FIELDS)),
                    'total_fee' => $fees['total'],
                ]);
            }
        });

        $channelLabel = $channel === 'third_party' ? '3rd-Party' : 'LTO';
        $target = $scope === 'area' ? $area : "$area / $brand";
        $filters = (! $request->has('scope') && ! $hasExplicitChannel)
            ? []
            : array_filter([
                'rate_channel' => $channel,
                'rate_area' => $area,
                'rate_scope' => $scope,
                'rate_brand' => $scope === 'area_brand' ? $brand : null,
                'region' => $area,
                'brand' => $scope === 'area_brand' ? $brand : null,
            ]);

        return redirect()->route('fees.index', $filters)->with('success', "$target $channelLabel preset fees updated.");
    }

    public function update(Request $request, ModelFeeReference $fee)
    {
        $feeArea = $this->authorizeFeeArea($request, (string) $fee->region);
        $channel = $request->input('channel');

        abort_if($channel === 'model_mapping', 403, 'Vehicle models and variants are managed through the Fee Schedule import.');

        if ($channel === 'third_party') {
            if (!$request->filled('third_party_lto_fee')) {
                $provider = is_string($request->input('third_party_payee')) ? $request->input('third_party_payee') : null;
                $defaultTpLto = ThirdPartyFeeSchedule::forReference($fee, $provider)['lto_fee'];
                $request->merge(['third_party_lto_fee' => number_format($defaultTpLto, 2, '.', '')]);
            }

            $validated = $request->validate([
                'channel' => ['required', Rule::in(['third_party'])],
                'bu' => 'nullable|string|max:32',
                'third_party_payee' => 'nullable|string|max:120',
                'third_party_lto_fee' => 'required|numeric|decimal:0,2|min:0|max:99999999.99',
                'third_party_pnp_fee' => 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
                'service_fee' => 'required|numeric|decimal:0,2|min:0|max:99999999.99',
                'third_party_convenience_fee' => 'required|numeric|decimal:0,2|min:0|max:99999999.99',
                'plate_ending_fee' => 'prohibited',
                'short_payment_amount' => 'prohibited',
            ]);

            $tpPayee = isset($validated['third_party_payee']) ? trim(preg_replace('/\s+/', ' ', (string) $validated['third_party_payee'])) : '';
            $values = [
                'third_party_lto_fee' => (float) $validated['third_party_lto_fee'],
                'third_party_pnp_fee' => 0.00,
                'service_fee' => (float) $validated['service_fee'],
                'third_party_convenience_fee' => (float) $validated['third_party_convenience_fee'],
                'convenience_fee' => (float) $validated['third_party_convenience_fee'],
                'use_third_party_model_fees' => true,
            ];
            if ($request->has('bu')) {
                $values['bu'] = $this->normalizeAndValidateBu($validated['bu'] ?? null, $fee->brand, $feeArea);
            }
            if ($request->has('third_party_payee')) {
                $values['third_party_payee'] = $tpPayee !== '' ? $tpPayee : null;
            }

            DB::transaction(function () use ($fee, $feeArea, $values, $tpPayee, $request) {
                $provider = $tpPayee ?: RfpRates::thirdPartyPayeeFor($feeArea, $fee->brand, $fee->model);
                ThirdPartyFeeSchedule::save($fee, $provider, [
                    'lto_fee' => $values['third_party_lto_fee'],
                    'service_fee' => $values['service_fee'],
                    'convenience_fee' => $values['third_party_convenience_fee'],
                ]);
                if (array_key_exists('bu', $values)) {
                    $fee->update(['bu' => $values['bu']]);
                }
                if ($tpPayee !== '') {
                    $this->ensurePayeeRegistered($feeArea, FeePayee::CHANNEL_THIRD_PARTY, $tpPayee, $request->user());
                }

                $this->syncVehiclesForModelFeeReference($fee, $feeArea);
            });

            return back()->with('success', "3rd-Party fee breakdown for {$fee->model} updated.");
        }

        if ($channel === 'lto') {
            if (!$request->filled('lto_fee')) {
                $request->merge(['lto_fee' => number_format((float) $fee->lto_fee, 2, '.', '')]);
            }
            if (!$request->filled('pnp_fee')) {
                $areaPreset = RfpRates::presetFor($feeArea, $fee->brand);
                $defaultPnp = $fee->has_row_pnp_misc_override ? (float) $fee->pnp_fee : (float) ($areaPreset['pnp_fee'] ?? 0);
                $request->merge(['pnp_fee' => number_format($defaultPnp, 2, '.', '')]);
            }

            $validated = $request->validate([
                'channel' => ['required', Rule::in(['lto'])],
                'bu' => 'nullable|string|max:32',
                'lto_payee' => 'nullable|string|max:120',
                'lto_fee' => 'required|numeric|decimal:0,2|min:0|max:99999999.99',
                'pnp_fee' => 'required|numeric|decimal:0,2|min:0|max:99999999.99',
                'misc_fee' => 'required|numeric|decimal:0,2|min:0|max:99999999.99',
                'pnp_sop' => 'required|numeric|decimal:0,2|min:0|max:99999999.99',
                'lto_sop' => 'required|numeric|decimal:0,2|min:0|max:99999999.99',
                'lto_convenience_fee' => 'required|numeric|decimal:0,2|min:0|max:99999999.99',
                'plate_ending_fee' => 'prohibited',
                'short_payment_amount' => 'prohibited',
            ]);

            $ltoPayee = isset($validated['lto_payee']) ? trim(preg_replace('/\s+/', ' ', (string) $validated['lto_payee'])) : '';
            $values = [
                'lto_fee' => (float) $validated['lto_fee'],
                'pnp_fee' => (float) $validated['pnp_fee'],
                'misc_fee' => (float) $validated['misc_fee'],
                'pnp_sop' => (float) $validated['pnp_sop'],
                'lto_sop' => (float) $validated['lto_sop'],
                'lto_convenience_fee' => (float) $validated['lto_convenience_fee'],
                'convenience_fee' => (float) $validated['lto_convenience_fee'],
                'use_model_fees' => true,
                'has_row_pnp_misc_override' => true,
                'use_sop_model_fees' => true,
            ];
            if ($request->has('bu')) {
                $values['bu'] = $this->normalizeAndValidateBu($validated['bu'] ?? null, $fee->brand, $feeArea);
            }
            if ($request->has('lto_payee')) {
                $values['lto_payee'] = $ltoPayee !== '' ? $ltoPayee : null;
            }

            $beforeFee = $fee->getAttributes();
            DB::transaction(function () use ($fee, $feeArea, $values, $ltoPayee, $request) {
                $fee->update($values);
                if ($ltoPayee !== '') {
                    $this->ensurePayeeRegistered($feeArea, FeePayee::CHANNEL_LTO, $ltoPayee, $request->user());
                }

                $this->syncVehiclesForModelFeeReference($fee, $feeArea);
            }, \App\Services\RfpSeries::TRANSACTION_ATTEMPTS);

            \App\Services\UserActivityLogger::record(
                module: 'Fees',
                action: 'fee.updated',
                description: "Updated LTO fee breakdown for {$fee->brand} {$fee->model} ({$feeArea}).",
                subject: $fee,
                subjectLabel: "{$fee->brand} {$fee->model} ({$feeArea})",
                beforeState: array_intersect_key($beforeFee, $values),
                afterState: $values,
                undoHandler: 'undo_fee_row_updated',
                undoPayload: ['fee_id' => $fee->id, 'before' => array_intersect_key($beforeFee, array_flip(array_keys($values)))],
                actor: $request->user(),
                request: $request,
            );

            return back()->with('success', "LTO fee breakdown for {$fee->model} updated.");
        }

        $validated = $request->validate($this->modelFeeRules());
        $areaRate = RfpRates::presetFor($feeArea, $fee->brand);
        $values = [
            'pnp_fee' => $fee->has_row_pnp_misc_override ? (float) $fee->pnp_fee : $areaRate['pnp_fee'],
            'misc_fee' => $fee->has_row_pnp_misc_override ? (float) $fee->misc_fee : $areaRate['misc_fee'],
            'service_fee' => $fee->use_third_party_model_fees ? (float) $fee->service_fee : 0,
        ];
        if ($request->has('bu')) {
            $values['bu'] = $this->normalizeAndValidateBu($validated['bu'] ?? null, $fee->brand, $feeArea);
        }
        foreach (['lto_fee', 'convenience_fee', 'pnp_sop', 'lto_sop'] as $field) {
            $values[$field] = isset($validated[$field]) ? (float) $validated[$field] : (float) $fee->{$field};
        }
        $values['use_model_fees'] = $fee->use_model_fees || $request->has('convenience_fee');
        if ($request->has('pnp_sop') || $request->has('lto_sop')) {
            $values['use_sop_model_fees'] = true;
        }

        DB::transaction(function () use ($fee, $feeArea, $values) {
            $fee->update($values);
            $this->syncVehiclesForModelFeeReference($fee, $feeArea);
        });

        return back()->with('success', "Fee breakdown for {$fee->model} updated.");
    }

    public function store(Request $request)
    {
        abort(403, 'Vehicle models are added through the Fee Schedule import.');
    }

    public function destroy(ModelFeeReference $fee)
    {
        abort(403, 'Fee management supports editing existing rates only.');
    }

    public function getFee(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'region' => 'nullable|string|max:80',
            'brand' => 'nullable|string|max:255',
            'model' => 'nullable|string|max:255',
            'branch' => 'nullable|string|max:160',
            'bu' => 'nullable|string|max:32',
        ]);
        $bu = ! empty($data['bu']) ? strtoupper(trim(preg_replace('/\s+/', ' ', (string) $data['bu']) ?? '')) : null;
        $buMatches = $bu !== null ? VehicleBranches::findByBu($bu) : [];

        $isBranchScoped = $user->isDealers() || $user->isGM();
        $isLtoAreaScoped = $user->isLTOStaff() || $user->isLTOSupervisor();
        $isCheckboxAreaScoped = $user->usesAreaCheckboxes() && ! $user->hasAllAreaAccess();
        $requestedArea = $request->filled('region') ? RfpRates::canonicalArea((string) $data['region']) : null;

        if ($isBranchScoped) {
            $area = $user->assignedArea();
            abort_if($area === null, 403);
            $branch = VehicleBranches::find($user->branch);
            abort_if(! $branch || $branch['region'] !== $area, 403);
            abort_if(! empty($data['branch']) && ! VehicleBranches::same($data['branch'], $branch['branch']), 403);
            abort_if($bu !== null && $buMatches !== [] && ! collect($buMatches)->contains(fn (array $m) => VehicleBranches::same($m['branch'], $branch['branch'])), 403);
            $data['branch'] = $branch['branch'];
        } elseif ($isLtoAreaScoped || $user->isCNC() || $isCheckboxAreaScoped) {
            $scopedAreas = $user->isCNC() ? $user->cncAreas() : $user->accessibleAreas();
            abort_if($scopedAreas === [], 403);
            $requestedBranch = ! empty($data['branch']) ? VehicleBranches::find($data['branch']) : null;
            if ($requestedBranch !== null) {
                abort_unless(in_array($requestedBranch['region'], $scopedAreas, true), 403);
            }
            if (($isLtoAreaScoped || $isCheckboxAreaScoped) && $bu !== null && $buMatches !== []
                && ! collect($buMatches)->contains(fn (array $m) => $m['region'] === null || in_array($m['region'], $scopedAreas, true))) {
                abort(403);
            }
            if ($requestedArea !== null && $requestedArea !== '') {
                abort_unless(in_array($requestedArea, $scopedAreas, true), 403);
                $area = $requestedArea;
            } elseif ($requestedBranch !== null && in_array($requestedBranch['region'], $scopedAreas, true)) {
                $area = $requestedBranch['region'];
            } elseif ($buMatches !== []) {
                $matchingScopedRegions = collect($buMatches)
                    ->pluck('region')
                    ->filter(fn ($r) => is_string($r) && in_array($r, $scopedAreas, true))
                    ->unique()
                    ->values();
                $area = $matchingScopedRegions->count() === 1 ? $matchingScopedRegions->first() : $scopedAreas[0];
            } else {
                $area = $scopedAreas[0];
            }
        } else {
            $area = RfpRates::canonicalArea($data['region'] ?? '');
        }

        if (! $isBranchScoped && $buMatches !== []) {
            if (! $request->filled('region') && ! $isLtoAreaScoped && ! $user->isCNC() && ! $isCheckboxAreaScoped) {
                $regions = collect($buMatches)->pluck('region')->filter()->unique()->values();
                if ($regions->count() === 1) {
                    $area = RfpRates::canonicalArea($regions->first()) ?? $area;
                }
            }
            if (empty($data['brand'])) {
                $brands = collect($buMatches)->pluck('brand')->filter()->unique()->values();
                if ($brands->count() === 1) {
                    $data['brand'] = $brands->first();
                }
            }
        }
        if (! $request->filled('region') && ! $isBranchScoped && ! $isLtoAreaScoped && ! $user->isCNC() && ! $isCheckboxAreaScoped) {
            $area = $area ?: RfpRates::canonicalArea('NCR');
        }
        if ($area === null || ! array_key_exists($area, RfpRates::all())) {
            return response()->json(['success' => false]);
        }
        if (! $isBranchScoped && empty($data['branch']) && $buMatches !== []) {
            $areaBranches = collect($buMatches)
                ->filter(fn (array $m) => $m['region'] === null || $m['region'] === $area)
                ->pluck('branch')
                ->unique()
                ->values();
            if ($areaBranches->count() === 1) {
                $data['branch'] = $areaBranches->first();
            }
        }
        $resolvedRef = null;
        if (! empty($data['model'])) {
            $catalog = app(VehicleFeeCatalog::class);
            $resolvedRef = $catalog->resolve($data['brand'] ?? '', $data['model'], $area);
            if (! $resolvedRef) {
                return response()->json([
                    'success' => false,
                    'suggestion' => $catalog->suggestCorrection($data['brand'] ?? '', $data['model'], $area),
                    'message' => $catalog->validationMessage($data['brand'] ?? '', $data['model'], $area),
                ]);
            }
        }
        $fees = RfpRates::feesForVehicle($data['brand'] ?? null, $data['model'] ?? null, $area, null, $data['branch'] ?? null);
        if (empty($data['model'])) {
            $fees['lto_fee'] = 0.0;
            $fees['total'] = RfpRates::feeTotal($fees);
        }

        $resolvedBu = $bu
            ?? VehicleBranches::buForBranch($data['branch'] ?? null)
            ?? (filled($resolvedRef?->bu) ? $resolvedRef->bu : (implode(', ', VehicleBranches::busForBrandArea($data['brand'] ?? null, $area)) ?: null));

        return response()->json([
            'success' => true,
            'area' => $area,
            'bu' => $resolvedBu,
            ...array_intersect_key($fees, array_flip(RfpRates::FEE_FIELDS)),
            'total_fee' => $fees['total'],
        ]);
    }

    public function export(Request $request, FeeTemplateImportExportService $service)
    {
        abort_unless($request->user()->canEditFees(), 403, 'Only active LTO Admin accounts can export fee templates.');

        $request->validate([
            'brand' => 'nullable|string|max:255',
            'region' => 'nullable|string|max:80',
        ]);

        $exported = $service->export(
            $request->input('brand'),
            $request->input('region'),
            $request->user()
        );

        return response()->streamDownload(function () use ($exported) {
            $writer = new Xlsx($exported['spreadsheet']);
            $writer->save('php://output');
            $exported['spreadsheet']->disconnectWorksheets();
        }, $exported['filename'], [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function importReview(Request $request, FeeTemplateImportExportService $service)
    {
        abort_unless($request->user()->canEditFees(), 403, 'Only active LTO Admin accounts can import fee templates.');
        $token = (string) $request->input('token');
        $preview = $service->getImportPreview($token, $request->user());
        if (! $preview) {
            return redirect()->route('fees.index')->withErrors(['fee_file' => 'Import preview session expired or not found. Please upload the template again.']);
        }

        $changes = $preview['changes'] ?? [];
        $newBrands = $preview['new_brands'] ?? [];
        $newAreas = $preview['new_areas'] ?? [];
        $unrecognizedEntries = $preview['unrecognized_entries'] ?? [];
        $counts = $preview['counts'] ?? [
            'adds' => count(array_filter($changes, fn ($c) => $c['action'] === 'add')),
            'edits' => count(array_filter($changes, fn ($c) => $c['action'] === 'edit')),
            'deletes' => count(array_filter($changes, fn ($c) => $c['action'] === 'delete')),
            'new_brands' => count($newBrands),
            'new_areas' => count($newAreas),
            'unrecognized' => count($unrecognizedEntries),
        ];
        $filename = $preview['filename'] ?? 'Fee Schedule Template.xlsx';
        $adds = array_values(array_filter($changes, fn ($c) => $c['action'] === 'add'));
        $edits = array_values(array_filter($changes, fn ($c) => $c['action'] === 'edit'));
        $deletes = array_values(array_filter($changes, fn ($c) => $c['action'] === 'delete'));
        $payeeChanges = array_values(array_filter($changes, fn ($c) => ($c['kind'] ?? '') === 'payee'));

        return view('fees.import-review', compact(
            'token',
            'preview',
            'counts',
            'filename',
            'adds',
            'edits',
            'deletes',
            'payeeChanges',
            'newBrands',
            'newAreas',
            'unrecognizedEntries'
        ));
    }

    public function previewImport(Request $request, FeeTemplateImportExportService $service)
    {
        abort_unless($request->user()->canEditFees(), 403, 'Only active LTO Admin accounts can import fee templates.');

        $validated = $request->validate([
            'fee_file' => 'required|file|max:20480',
        ]);

        try {
            $preview = $service->previewImport($validated['fee_file'], $request->user());
        } catch (ValidationException $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'ok' => false,
                    'message' => collect($e->errors())->flatten()->first() ?? 'Invalid Fee Schedule template.',
                    'errors' => $e->errors(),
                ], 422);
            }
            throw $e;
        }

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                ...$preview,
            ]);
        }

        return redirect()->route('fees.import.review', ['token' => $preview['token']]);
    }

    public function confirmImport(Request $request, FeeTemplateImportExportService $service)
    {
        abort_unless($request->user()->canEditFees(), 403, 'Only active LTO Admin accounts can import fee templates.');

        $validated = $request->validate([
            'token' => ['required', 'string', 'regex:/\A[0-9a-fA-F-]{36}\z/'],
            'approved_new_brands' => 'nullable|array',
            'approved_new_brands.*' => 'string|max:120',
            'brand_decisions' => 'nullable|array',
            'has_brand_decisions' => 'nullable|boolean',
        ]);

        $approvedNewBrands = null;
        if (array_key_exists('brand_decisions', $validated) && is_array($validated['brand_decisions'])) {
            $approvedNewBrands = [];
            foreach ($validated['brand_decisions'] as $brandName => $decision) {
                if (in_array(strtolower(trim((string) $decision)), ['1', 'yes', 'true', 'add'], true)) {
                    $approvedNewBrands[] = (string) $brandName;
                }
            }
        } elseif ($request->has('approved_new_brands') || $request->boolean('has_brand_decisions')) {
            $approvedNewBrands = array_values(array_map('strval', $validated['approved_new_brands'] ?? []));
        }

        try {
            $summary = $service->applyImport($validated['token'], $request->user(), $approvedNewBrands);
        } catch (ValidationException $e) {
            if ($request->expectsJson()) {
                return response()->json([
                    'ok' => false,
                    'message' => collect($e->errors())->flatten()->first() ?? 'Import confirmation failed.',
                    'errors' => $e->errors(),
                ], 422);
            }
            throw $e;
        }

        $message = sprintf(
            'Fee Schedule import confirmed and applied (%d added, %d edited, %d deleted).',
            $summary['adds'],
            $summary['edits'],
            $summary['deletes']
        );
        if (! empty($summary['applied_new_brands'])) {
            $message .= ' Added new brand(s): '.implode(', ', $summary['applied_new_brands']).'.';
        }
        if (! empty($summary['skipped_new_brands'])) {
            $message .= ' Skipped new brand(s): '.implode(', ', $summary['skipped_new_brands']).'.';
        }

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'message' => $message,
                'summary' => $summary,
            ]);
        }

        return redirect()->route('fees.index')->with('success', $message);
    }

    public function cancelImport(Request $request, FeeTemplateImportExportService $service)
    {
        abort_unless($request->user()->canEditFees(), 403, 'Only active LTO Admin accounts can import fee templates.');

        $validated = $request->validate([
            'token' => ['required', 'string', 'regex:/\A[0-9a-fA-F-]{36}\z/'],
        ]);

        $service->cancelImport($validated['token'], $request->user());

        if ($request->expectsJson()) {
            return response()->json(['ok' => true]);
        }

        return redirect()->route('fees.index')->with('info', 'Fee Schedule import was cancelled.');
    }

    private function authorizeFeeArea(Request $request, string $area): string
    {
        abort_unless($request->user()->canEditFees(), 403, 'Only active LTO Admin accounts can edit fees.');
        $canonical = RfpRates::canonicalArea($area);
        abort_unless(array_key_exists($canonical, RfpRates::all()), 404);
        abort_unless($request->user()->canAccessArea($canonical), 403, 'You do not have access to edit fees for this area.');

        return $canonical;
    }

    private function areaFeeRules(bool $strictLto = false): array
    {
        return [
            'lto_fee' => 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
            'pnp_fee' => 'required|numeric|decimal:0,2|min:0|max:99999999.99',
            'misc_fee' => 'required|numeric|decimal:0,2|min:0|max:99999999.99',
            'pnp_sop' => 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
            'lto_sop' => 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
            'convenience_fee' => $strictLto ? 'prohibited' : 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
            'service_fee' => $strictLto ? 'prohibited' : 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
            'third_party_pnp_fee' => 'prohibited',
            'third_party_payee' => 'prohibited',
            'plate_ending_fee' => 'prohibited',
            'short_payment_amount' => 'prohibited',
        ];
    }

    private function modelFeeRules(): array
    {
        return [
            'bu' => 'nullable|string|max:32',
            'lto_fee' => 'required|numeric|decimal:0,2|min:0|max:99999999.99',
            'pnp_fee' => 'prohibited',
            'misc_fee' => 'prohibited',
            'pnp_sop' => 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
            'lto_sop' => 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
            'convenience_fee' => 'nullable|numeric|decimal:0,2|min:0|max:99999999.99',
            'service_fee' => 'prohibited',
            'plate_ending_fee' => 'prohibited',
            'short_payment_amount' => 'prohibited',
        ];
    }

    private function normalizeAndValidateBu(mixed $value, string $brand, string $area): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }
        $bu = strtoupper(trim(preg_replace('/\s+/', ' ', (string) $value) ?? ''));
        if ($bu === '') {
            return null;
        }

        $entries = VehicleBranches::findByBu($bu);
        if ($entries !== []) {
            $normalizedBrand = VehicleBrands::normalize($brand);
            $canonicalArea = RfpRates::canonicalArea($area) ?? $area;
            $compatible = collect($entries)->contains(
                fn (array $entry) => ($entry['brand'] === null || $entry['brand'] === $normalizedBrand)
                    && ($entry['region'] === null || $entry['region'] === $canonicalArea)
            );
            if (! $compatible) {
                throw ValidationException::withMessages([
                    'bu' => "BU \"{$bu}\" does not belong to {$normalizedBrand} / {$canonicalArea}.",
                ]);
            }
        }

        return $bu;
    }

    private function setPrimaryAreaPayee(string $area, string $channel, string $payeeName, User $user): void
    {
        $primary = FeePayee::query()
            ->where('area', $area)
            ->where('channel', $channel)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->first();

        if ($primary) {
            FeePayee::query()
                ->where('area', $area)
                ->where('channel', $channel)
                ->where('id', '<>', $primary->id)
                ->whereRaw('UPPER(TRIM(payee_name)) = ?', [strtoupper($payeeName)])
                ->delete();

            $primary->update([
                'payee_name' => $payeeName,
                'updated_by' => $user->id,
            ]);

            return;
        }

        FeePayee::create([
            'area' => $area,
            'channel' => $channel,
            'payee_name' => $payeeName,
            'sort_order' => 0,
            'updated_by' => $user->id,
        ]);
    }

    private function ensurePayeeRegistered(string $area, string $channel, string $payeeName, User $user): void
    {
        $exists = FeePayee::query()
            ->where('area', $area)
            ->where('channel', $channel)
            ->whereRaw('UPPER(TRIM(payee_name)) = ?', [strtoupper($payeeName)])
            ->exists();

        if ($exists) {
            return;
        }

        DB::transaction(function () use ($area, $channel, $payeeName, $user) {
            $already = FeePayee::query()
                ->where('area', $area)
                ->where('channel', $channel)
                ->lockForUpdate()
                ->get(['id', 'payee_name', 'sort_order']);
            if ($already->contains(fn ($row) => strcasecmp((string) $row->payee_name, $payeeName) === 0)) {
                return;
            }
            $nextOrder = ((int) $already->max('sort_order')) + 1;

            FeePayee::create([
                'area' => $area,
                'channel' => $channel,
                'payee_name' => $payeeName,
                'sort_order' => $nextOrder,
                'updated_by' => $user->id,
            ]);
        }, \App\Services\RfpSeries::TRANSACTION_ATTEMPTS);
    }

    private function syncVehiclesForModelFeeReference(ModelFeeReference $fee, string $feeArea): void
    {
        $normalizedModel = strtoupper(trim((string) $fee->model));
        $normalizedBrand = VehicleBrands::normalize($fee->brand);
        $canonicalArea = RfpRates::canonicalArea($feeArea);
        if ($normalizedModel === '' || $normalizedBrand === '' || $canonicalArea === '') {
            return;
        }

        $areaAliases = app(LtoRequestWorkflow::class)->areaAliases($canonicalArea);
        $records = LtoRecord::whereRaw('UPPER(TRIM(brand)) = ?', [$normalizedBrand])
            ->whereIn(DB::raw('UPPER(TRIM(region))'), $areaAliases)
            ->get();
        $catalog = app(VehicleFeeCatalog::class);

        foreach ($records as $record) {
            $matched = $catalog->resolve($normalizedBrand, $record->model, $canonicalArea);
            if (! $matched || $catalog->modelKey($normalizedBrand, $matched->model) !== $catalog->modelKey($normalizedBrand, $fee->model)) {
                continue;
            }
            // If the vehicle already has an ongoing registration RFP requested before the update, preserve its fees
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

    private function cleanupRedundantScopedPresets(AreaFeeRate $areaRow): void
    {
        $scopedRows = ScopedFeeRate::where('area', $areaRow->area)->get();
        foreach ($scopedRows as $scoped) {
            $sameNumeric = collect([
                ['pnp_fee', 0.0],
                ['misc_fee', 0.0],
                ['pnp_sop', 0.0],
                ['lto_sop', 0.0],
                ['lto_convenience_fee', 0.0],
                ['third_party_pnp_fee', 0.0],
                ['service_fee', 0.0],
                ['convenience_fee', 60.0],
            ])->every(function (array $pair) use ($scoped, $areaRow) {
                [$field, $fallback] = $pair;

                return round((float) ($scoped->{$field} ?? $fallback), 2) === round((float) ($areaRow->{$field} ?? $fallback), 2);
            });

            $hasPayeeOverride = trim((string) ($scoped->lto_payee ?? '')) !== ''
                || trim((string) ($scoped->third_party_payee ?? '')) !== '';

            if ($sameNumeric && ! $hasPayeeOverride) {
                $scoped->delete();
            }
        }
    }
}
