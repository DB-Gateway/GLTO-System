<?php

namespace App\Services;

use App\Models\ExcludedFeeModel;
use App\Models\FeeModelAlias;
use App\Models\ModelFeeReference;
use App\Support\VehicleBrands;
use Illuminate\Container\Container;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use WeakMap;

/** Resolve a YANA description only to models that currently exist in Fees. */
class VehicleFeeCatalog
{
    private static ?WeakMap $cache = null;

    public static function flushCache(): void
    {
        self::$cache = null;
    }

    private static function store(): \ArrayObject
    {
        $container = Container::getInstance();
        self::$cache ??= new WeakMap();
        if (! isset(self::$cache[$container])) {
            self::$cache[$container] = new \ArrayObject([
                'references' => [],
                'aliases' => [],
                'excluded' => [],
                'all_slim_refs' => null,
                'all_slim_aliases' => null,
                'all_payee_rows' => null,
                'ref_index' => [],
                'alias_index' => [],
                'excluded_keys' => [],
                'active_candidates' => [],
                'available_models' => [],
                'match_cache' => [],
                'closest_cache' => [],
                'analyze_cache' => [],
                'similarity_profiles' => [],
                'variant_keys' => [],
                'without_brand_patterns' => [],
                'other_brand_ref_keys' => null,
                'other_brand_alias_keys' => null,
                'other_brand_default_models' => null,
            ]);
        }

        return self::$cache[$container];
    }

    public function preloadBrands(iterable $brands): void
    {
        $store = self::store();
        $normalized = [];
        foreach ($brands as $brand) {
            $b = VehicleBrands::normalize($brand);
            if ($b !== '') {
                $normalized[$b] = true;
            }
        }
        $brandList = array_keys($normalized);
        if ($brandList === []) {
            return;
        }

        $missingRefs = array_values(array_filter($brandList, fn (string $b): bool => ! array_key_exists($b, $store['references'])));
        if ($missingRefs !== [] && RfpRates::tableExists('model_fee_references')) {
            foreach ($missingRefs as $b) {
                $store['references'][$b] = collect();
            }
            $rows = ModelFeeReference::query()
                ->whereIn(DB::raw('UPPER(TRIM(brand))'), $missingRefs)
                ->orderBy('id')
                ->get();
            foreach ($rows as $row) {
                $b = VehicleBrands::normalize($row->brand);
                if ($b !== '' && isset($store['references'][$b])) {
                    $store['references'][$b]->push($row);
                }
            }
        }

        $missingAliases = array_values(array_filter($brandList, fn (string $b): bool => ! array_key_exists($b, $store['aliases'])));
        if ($missingAliases !== [] && RfpRates::tableExists('fee_model_aliases')) {
            foreach ($missingAliases as $b) {
                $store['aliases'][$b] = collect();
            }
            $rows = FeeModelAlias::query()
                ->whereIn(DB::raw('UPPER(TRIM(brand))'), $missingAliases)
                ->orderBy('description')
                ->get();
            foreach ($rows as $row) {
                $b = VehicleBrands::normalize($row->brand);
                if ($b !== '' && isset($store['aliases'][$b])) {
                    $store['aliases'][$b]->push($row);
                }
            }
        }

        $missingExcluded = array_values(array_filter($brandList, fn (string $b): bool => ! array_key_exists($b, $store['excluded'])));
        if ($missingExcluded !== [] && RfpRates::tableExists('excluded_fee_models')) {
            foreach ($missingExcluded as $b) {
                $store['excluded'][$b] = collect();
            }
            $rows = ExcludedFeeModel::query()
                ->whereIn(DB::raw('UPPER(TRIM(brand))'), $missingExcluded)
                ->get();
            foreach ($rows as $row) {
                $b = VehicleBrands::normalize($row->brand);
                if ($b !== '' && isset($store['excluded'][$b])) {
                    $store['excluded'][$b]->push($row);
                }
            }
        }
    }

    public function referencesForBrand(string $brand): Collection
    {
        return $this->references(VehicleBrands::normalize($brand));
    }

    public function allPayeeRows(): Collection
    {
        $store = self::store();
        if ($store['all_payee_rows'] !== null) {
            return $store['all_payee_rows'];
        }
        if (! RfpRates::tableExists('model_fee_references')) {
            return $store['all_payee_rows'] = collect();
        }

        return $store['all_payee_rows'] = ModelFeeReference::query()
            ->where(function ($q) {
                $q->where(fn ($sub) => $sub->whereNotNull('lto_payee')->where('lto_payee', '<>', ''))
                    ->orWhere(fn ($sub) => $sub->whereNotNull('third_party_payee')->where('third_party_payee', '<>', ''));
            })
            ->orderBy('id')
            ->get(['brand', 'region', 'lto_payee', 'third_party_payee']);
    }
    public static function canonicalKey(string $value): string
    {
        return preg_replace('/[^\p{L}\p{N}]/u', '', mb_strtoupper(trim($value))) ?? '';
    }

    public function resolve(?string $brand, ?string $description, ?string $region = null): ?ModelFeeReference
    {
        return $this->match($brand, $description, $region)['reference'];
    }

    /** @return list<string> */
    public function acceptedModels(?string $brand): array
    {
        $brand = VehicleBrands::normalize($brand);

        return $this->references($brand)->pluck('model')->filter()->unique(fn ($model) => $this->modelKey($brand, $model))
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    }

    /** @return list<string> */
    public function availableModelsForRow(?string $brand, ?string $region = null, ?string $bu = null): array
    {
        $brand = VehicleBrands::normalize($brand);
        if ($brand === '') {
            return [];
        }

        $areaKey = $this->regionCacheKey($region);
        $cacheKey = $brand."\0".$areaKey;
        $store = self::store();
        if (array_key_exists($cacheKey, $store['available_models'])) {
            return $store['available_models'][$cacheKey];
        }

        $candidates = $this->activeCandidates($brand, $this->references($brand), $region);

        return $store['available_models'][$cacheKey] = $candidates->sort(SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    }

    /** @return list<string> */
    public function closestModels(?string $brand, ?string $description, ?string $region = null): array
    {
        $brand = VehicleBrands::normalize($brand);
        $description = trim((string) $description);
        if ($brand === '' || $description === '') {
            return [];
        }

        return $this->closestFeeModels($brand, $description, $this->references($brand), $region);
    }

    public function analyzeForImport(?string $brand, ?string $description, ?string $region = null, ?string $bu = null): array
    {
        $brand = VehicleBrands::normalize($brand);
        $description = trim((string) $description);
        $areaKey = $this->regionCacheKey($region);
        $cacheKey = $brand."\0".$description."\0".$areaKey;
        $store = self::store();
        if (array_key_exists($cacheKey, $store['analyze_cache'])) {
            return $store['analyze_cache'][$cacheKey];
        }

        $match = $this->match($brand, $description, $region);
        $brandModels = $this->availableModelsForRow($brand, $region, $bu);
        $closest = ($match['reason'] === 'wrong_brand' || $brandModels === [])
            ? []
            : ($match['reference']
                ? [$match['reference']->model]
                : $this->closestModels($brand, $description, $region));

        return $store['analyze_cache'][$cacheKey] = [
            'reference' => $match['reference'],
            'reason' => $match['reason'],
            'other_brand' => $match['other_brand'],
            'models' => $match['models'],
            'suggestion' => $match['suggestion'] ?? ($closest[0] ?? null),
            'closest_models' => $closest,
            'brand_models' => $brandModels,
            'message' => $match['reference'] ? '' : $this->validationMessage($brand, $description, $region),
        ];
    }

    /** @return list<string> */
    public function aliasesFor(?string $brand, ?string $model): array
    {
        $brand = VehicleBrands::normalize($brand);
        $key = $this->modelKey($brand, (string) $model);
        if ($brand === '' || $key === '') {
            return [];
        }

        return $this->aliasesForBrand($brand)
            ->filter(fn ($alias) => $this->modelKey($brand, $alias->model) === $key)
            ->pluck('description')->unique()->values()->all();
    }

    public function validationMessage(?string $brand, ?string $description, ?string $region = null): string
    {
        $brand = VehicleBrands::normalize($brand);
        $description = trim((string) $description);
        $result = $this->match($brand, $description, $region);
        if ($result['reference']) {
            return '';
        }
        if ($result['reason'] === 'wrong_brand') {
            return 'Product Description "'.$description.'" belongs to '.$result['other_brand'].' (an approved '.$result['other_brand'].' model), not '.$brand.'. Correct the Business Unit/Site or use an approved '.$brand.' model from Fees.';
        }
        if ($result['reason'] === 'ambiguous') {
            return 'Product Description "'.$description.'" matches more than one '.$brand.' fee model: '.implode(', ', $result['models']).'. Fix the model entry in Fees (LTO FEES) before importing.';
        }
        if ($result['reason'] === 'excluded') {
            return 'Product Description "'.$description.'" has no approved fee model for '.RfpRates::canonicalArea($region ?: 'NCR').'. This model was removed from Fees for that area. Configure its fee before importing.';
        }
        if ($result['suggestion'] !== null) {
            return 'Product Description "'.$description.'" is not an accepted '.$brand.' model in Fees. Did you mean? '.$result['suggestion'].'. Choose that model from Fees or import this variant via Fees (LTO FEES).';
        }
        $models = $this->acceptedModels($brand);
        $suggestions = $models ? ' Accepted models include: '.implode(', ', array_slice($models, 0, 12)).(count($models) > 12 ? ', …' : '').'.' : ' No accepted models are configured for this brand.';

        return 'Product Description "'.$description.'" is not an accepted '.$brand.' model in Fees. Add the variant and its fees via the Fees (LTO FEES) template import.'.$suggestions;
    }

    public function suggestCorrection(?string $brand, ?string $description, ?string $region = null): ?string
    {
        $brand = VehicleBrands::normalize($brand);
        $description = trim((string) $description);
        if ($brand === '' || $description === '') {
            return null;
        }
        $result = $this->match($brand, $description, $region);
        if ($result['reference'] || $result['reason'] === 'wrong_brand') {
            return null;
        }

        return $result['suggestion'];
    }

    private function references(string $brand): Collection
    {
        if ($brand === '') {
            return collect();
        }
        $store = self::store();
        if (array_key_exists($brand, $store['references'])) {
            return $store['references'][$brand];
        }
        if (! RfpRates::tableExists('model_fee_references')) {
            return $store['references'][$brand] = collect();
        }

        return $store['references'][$brand] = ModelFeeReference::query()
            ->whereRaw('UPPER(TRIM(brand)) = ?', [$brand])
            ->orderBy('id')
            ->get();
    }

    private function aliasesForBrand(string $brand): Collection
    {
        if ($brand === '') {
            return collect();
        }
        $store = self::store();
        if (array_key_exists($brand, $store['aliases'])) {
            return $store['aliases'][$brand];
        }
        if (! RfpRates::tableExists('fee_model_aliases')) {
            return $store['aliases'][$brand] = collect();
        }

        return $store['aliases'][$brand] = FeeModelAlias::query()
            ->whereRaw('UPPER(TRIM(brand)) = ?', [$brand])
            ->orderBy('description')
            ->get();
    }

    private function excludedForBrand(string $brand): Collection
    {
        if ($brand === '') {
            return collect();
        }
        $store = self::store();
        if (array_key_exists($brand, $store['excluded'])) {
            return $store['excluded'][$brand];
        }
        if (! RfpRates::tableExists('excluded_fee_models')) {
            return $store['excluded'][$brand] = collect();
        }

        return $store['excluded'][$brand] = ExcludedFeeModel::query()
            ->whereRaw('UPPER(TRIM(brand)) = ?', [$brand])
            ->get();
    }

    private function regionCacheKey(?string $region): string
    {
        if ($region === null || trim($region) === '') {
            return '';
        }

        return RfpRates::canonicalArea($region);
    }

    /** @return array{by_model_key: array<string, list<ModelFeeReference>>, by_letter_key: array<string, list<array{ref: ModelFeeReference, nums: list<string>}>>} */
    private function refIndex(string $brand): array
    {
        $store = self::store();
        if (isset($store['ref_index'][$brand])) {
            return $store['ref_index'][$brand];
        }

        $byModelKey = [];
        $byLetterKey = [];
        foreach ($this->references($brand) as $ref) {
            $mKey = $this->modelKey($brand, (string) $ref->model);
            $byModelKey[$mKey][] = $ref;

            $lKey = $this->letterKey($brand, (string) $ref->model);
            if ($lKey !== '') {
                $byLetterKey[$lKey][] = [
                    'ref' => $ref,
                    'nums' => $this->numericTokens($brand, (string) $ref->model),
                ];
            }
        }

        return $store['ref_index'][$brand] = [
            'by_model_key' => $byModelKey,
            'by_letter_key' => $byLetterKey,
        ];
    }

    /** @return array<string, list<FeeModelAlias>> */
    private function aliasIndex(string $brand): array
    {
        $store = self::store();
        if (isset($store['alias_index'][$brand])) {
            return $store['alias_index'][$brand];
        }

        $byKey = [];
        foreach ($this->aliasesForBrand($brand) as $alias) {
            $aKey = $this->modelKey($brand, (string) $alias->description);
            $byKey[$aKey][] = $alias;
        }

        return $store['alias_index'][$brand] = $byKey;
    }

    /** @return array<string, true> */
    private function excludedKeysForBrandArea(string $brand, string $area): array
    {
        $cacheKey = $brand."\0".$area;
        $store = self::store();
        if (isset($store['excluded_keys'][$cacheKey])) {
            return $store['excluded_keys'][$cacheKey];
        }

        $keys = [];
        foreach ($this->excludedForBrand($brand) as $excluded) {
            if (RfpRates::canonicalArea($excluded->region) === $area) {
                $keys[$this->modelKey($brand, (string) $excluded->model)] = true;
            }
        }

        return $store['excluded_keys'][$cacheKey] = $keys;
    }

    private function match(?string $brand, ?string $description, ?string $region): array
    {
        $brand = VehicleBrands::normalize($brand);
        $description = trim((string) $description);
        $empty = ['reference' => null, 'reason' => 'unknown', 'models' => [], 'other_brand' => null, 'suggestion' => null];
        if ($brand === '' || $description === '') {
            return $empty;
        }

        $areaKey = $this->regionCacheKey($region);
        $cacheKey = $brand."\0".$description."\0".$areaKey;
        $store = self::store();
        if (array_key_exists($cacheKey, $store['match_cache'])) {
            return $store['match_cache'][$cacheKey];
        }

        $explicitBrand = $this->explicitBrand($description);
        if ($explicitBrand !== null && $explicitBrand !== $brand) {
            return $store['match_cache'][$cacheKey] = [...$empty, 'reason' => 'wrong_brand', 'other_brand' => $explicitBrand];
        }
        $references = $this->references($brand);
        if ($references->isNotEmpty()) {
            $refIndex = $this->refIndex($brand);
            $key = $this->modelKey($brand, $description);
            if (! empty($refIndex['by_model_key'][$key])) {
                return $store['match_cache'][$cacheKey] = $this->select(collect($refIndex['by_model_key'][$key]), $brand, $description, $region);
            }

            $aliasIndex = $this->aliasIndex($brand);
            if (! empty($aliasIndex[$key])) {
                $aliases = collect($aliasIndex[$key]);
                $targets = $aliases->pluck('model')->unique(fn ($model) => mb_strtoupper(trim($model)))->values();
                if ($targets->count() > 1) {
                    return $store['match_cache'][$cacheKey] = [...$empty, 'reason' => 'ambiguous', 'models' => $targets->all()];
                }
                $target = $targets->first();
                $targetKey = $this->modelKey($brand, $target);
                if (! empty($refIndex['by_model_key'][$targetKey])) {
                    // An alias whose model was removed must never restore the removed model,
                    // though the description may still match an active variant in Fees.
                    return $store['match_cache'][$cacheKey] = $this->select(collect($refIndex['by_model_key'][$targetKey]), $brand, $target, $region);
                }
            }

            // Optional numbers with exact letters (e.g. "BR-V VX CVT" matches "BR-V 1.5 VX CVT")
            $optionalNumericMatches = $this->matchOptionalNumbersExactLetters($references, $brand, $description);
            if ($optionalNumericMatches->isNotEmpty()) {
                return $store['match_cache'][$cacheKey] = $this->selectOptionalNumeric($optionalNumericMatches, $brand, $description, $region);
            }

            // YANA Product Description values may append an operational stock code
            // and/or a model year to the approved Fees variant. Prefer the exact
            // year first, then treat a trailing year as non-model text only when
            // that is the only way to resolve the variant.
            $importModelMatches = $this->matchImportedModelSuffix($references, $brand, $description, ignoreYear: false);
            if ($importModelMatches->isNotEmpty()) {
                return $store['match_cache'][$cacheKey] = $this->select($importModelMatches, $brand, $description, $region);
            }

            $importModelMatches = $this->matchImportedModelSuffix($references, $brand, $description, ignoreYear: true);
            if ($importModelMatches->isNotEmpty()) {
                return $store['match_cache'][$cacheKey] = $this->select($importModelMatches, $brand, $description, $region);
            }
        }

        $suggestion = $this->findClosestFeeModel($brand, $description, $references, $region);
        $otherBrand = $explicitBrand === null ? $this->otherBrandFor($brand, $description, $references) : null;
        if ($otherBrand !== null && $suggestion === null) {
            return $store['match_cache'][$cacheKey] = [...$empty, 'reason' => 'wrong_brand', 'other_brand' => $otherBrand];
        }

        return $store['match_cache'][$cacheKey] = [...$empty, 'suggestion' => $suggestion];
    }

    private function select(Collection $matches, string $brand, string $description, ?string $region): array
    {
        $result = ['reference' => null, 'reason' => 'unknown', 'models' => [], 'other_brand' => null, 'suggestion' => null];
        $groups = $matches->groupBy(fn ($ref) => $this->modelKey($brand, $ref->model));
        if ($groups->count() > 1) {
            return [...$result, 'reason' => 'ambiguous', 'models' => $matches->pluck('model')->unique()->values()->all()];
        }
        $area = RfpRates::canonicalArea($region ?: 'NCR');
        $modelKey = (string) $groups->keys()->first();
        if (isset($this->excludedKeysForBrandArea($brand, $area)[$modelKey])) {
            return [...$result, 'reason' => 'excluded'];
        }
        $rank = fn ($ref) => RfpRates::canonicalArea($ref->region) === $area ? 0 : (RfpRates::canonicalArea($ref->region) === 'NCR' ? 1 : 2);
        $bestRank = $matches->map($rank)->min();
        $best = $matches->filter(fn ($ref) => $rank($ref) === $bestRank);
        $literal = $best->filter(fn ($ref) => mb_strtoupper(trim($ref->model)) === mb_strtoupper(trim($description)));
        if ($literal->isNotEmpty()) {
            $best = $literal;
        }
        if ($best->map(fn ($ref) => $this->feeSignature($ref))->unique()->count() > 1) {
            return [...$result, 'reason' => 'ambiguous', 'models' => $best->pluck('model')->unique()->values()->all()];
        }

        return [...$result, 'reference' => $best->first()];
    }

    private function feeSignature(ModelFeeReference $ref): string
    {
        return json_encode($ref->only([
            ...RfpRates::FEE_FIELDS,
            'lto_convenience_fee',
            'third_party_lto_fee',
            'third_party_pnp_fee',
            'third_party_convenience_fee',
            'use_sop_model_fees',
            'use_third_party_model_fees',
            'has_row_pnp_misc_override',
        ])) ?: '';
    }

    private function letterKey(string $brand, string $description): string
    {
        $withoutBrand = $this->withoutBrand($brand, $description);

        return preg_replace('/[^\p{L}]/u', '', mb_strtoupper(trim($withoutBrand))) ?? '';
    }

    /** @return list<string> */
    private function numericTokens(string $brand, string $description): array
    {
        $withoutBrand = $this->withoutBrand($brand, $description);
        preg_match_all('/\d+(?:\.\d+)?/u', $withoutBrand, $matches);

        return $matches[0] ?? [];
    }

    private function numericTokenMatches(string $left, string $right): bool
    {
        if ($left === $right) {
            return true;
        }

        return is_numeric($left) && is_numeric($right) && (float) $left === (float) $right;
    }

    /** @param list<string> $shorter @param list<string> $longer */
    private function isNumericSubsequence(array $shorter, array $longer): bool
    {
        $shortCount = count($shorter);
        if ($shortCount === 0) {
            return true;
        }
        $i = 0;
        foreach ($longer as $token) {
            if ($this->numericTokenMatches($shorter[$i], $token)) {
                $i++;
                if ($i === $shortCount) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param list<string> $descNums @param list<string> $candNums */
    private function numbersCompatible(array $descNums, array $candNums): bool
    {
        return $this->isNumericSubsequence($descNums, $candNums)
            || $this->isNumericSubsequence($candNums, $descNums);
    }

    private function matchOptionalNumbersExactLetters(Collection $references, string $brand, string $description): Collection
    {
        $descLetters = $this->letterKey($brand, $description);
        if (mb_strlen($descLetters) < 3) {
            return collect();
        }
        $bucket = $this->refIndex($brand)['by_letter_key'][$descLetters] ?? [];
        if ($bucket === []) {
            return collect();
        }
        $descNums = $this->numericTokens($brand, $description);

        $matched = [];
        foreach ($bucket as $entry) {
            if ($this->numbersCompatible($descNums, $entry['nums'])) {
                $matched[] = $entry['ref'];
            }
        }

        return collect($matched);
    }

    private function matchImportedModelSuffix(Collection $references, string $brand, string $description, bool $ignoreYear): Collection
    {
        $descriptionKey = $this->importModelKey($brand, $description, $ignoreYear);
        if ($descriptionKey === '') {
            return collect();
        }

        return $references->filter(
            fn (ModelFeeReference $reference): bool => $this->importModelKey($brand, (string) $reference->model, $ignoreYear) === $descriptionKey
        )->values();
    }

    private function importModelKey(string $brand, string $description, bool $ignoreYear): string
    {
        $value = $this->withoutBrand($brand, trim($description));

        // YANA appends stock identifiers such as "(L65NYT-000)" to the
        // approved variant. They identify the unit, not the fee model.
        $value = preg_replace('/\s*\((?=[A-Z0-9-]*[A-Z])(?=[A-Z0-9-]*\d)[A-Z0-9]+-[A-Z0-9]+\)\s*$/iu', '', $value) ?? $value;
        if ($ignoreYear) {
            $value = preg_replace('/(?:\s+|^)(?:19|20)\d{2}\s*$/u', '', $value) ?? $value;
        }

        return self::canonicalKey($value);
    }

    private function selectOptionalNumeric(Collection $matches, string $brand, string $description, ?string $region): array
    {
        $result = ['reference' => null, 'reason' => 'unknown', 'models' => [], 'other_brand' => null, 'suggestion' => null];
        $groups = $matches->groupBy(fn ($ref) => $this->modelKey($brand, $ref->model));

        $resolved = [];
        $hasExcluded = false;
        $ambiguousModels = [];

        foreach ($groups as $group) {
            $selected = $this->select($group, $brand, $description, $region);
            if ($selected['reference'] !== null) {
                $resolved[] = $selected['reference'];
            } elseif ($selected['reason'] === 'excluded') {
                $hasExcluded = true;
            } elseif ($selected['reason'] === 'ambiguous') {
                $ambiguousModels = [...$ambiguousModels, ...$selected['models']];
            }
        }

        if ($ambiguousModels !== []) {
            return [...$result, 'reason' => 'ambiguous', 'models' => array_values(array_unique($ambiguousModels))];
        }
        if ($resolved === []) {
            return $hasExcluded ? [...$result, 'reason' => 'excluded'] : $result;
        }
        if (count($resolved) === 1) {
            return [...$result, 'reference' => $resolved[0]];
        }

        // Multiple distinct variants share these exact letters; the omitted number is needed to differentiate them.
        $distinctModels = array_values(array_unique(array_map(
            fn (ModelFeeReference $ref) => (string) $ref->model,
            $resolved
        )));
        sort($distinctModels, SORT_NATURAL | SORT_FLAG_CASE);

        return [
            ...$result,
            'reason' => 'ambiguous',
            'models' => $distinctModels,
        ];
    }

    public function modelKey(string $brand, string $description): string
    {
        $key = self::canonicalKey($description);
        $prefix = self::canonicalKey($brand);

        return $prefix !== '' && str_starts_with($key, $prefix) && strlen($key) > strlen($prefix) ? substr($key, strlen($prefix)) : $key;
    }

    private function withoutBrand(string $brand, string $description): string
    {
        $canonicalBrand = self::canonicalKey($brand);
        if ($canonicalBrand === '') {
            return trim($description);
        }
        $store = self::store();
        if (! isset($store['without_brand_patterns'][$canonicalBrand])) {
            $pattern = implode('[^\p{L}\p{N}]*', array_map(fn ($char) => preg_quote($char, '/'), mb_str_split($canonicalBrand)));
            $store['without_brand_patterns'][$canonicalBrand] = '/^'.$pattern.'[\s-]*(?=[\p{L}\p{N}])/iu';
        }

        return trim(preg_replace($store['without_brand_patterns'][$canonicalBrand], '', trim($description)) ?? $description);
    }

    private function variantKey(string $brand, string $description): string
    {
        $cacheKey = $brand."\0".$description;
        $store = self::store();
        if (isset($store['variant_keys'][$cacheKey])) {
            return $store['variant_keys'][$cacheKey];
        }

        $value = mb_strtoupper($this->withoutBrand($brand, $description));
        // Stock codes, a final model year and transmission do not change the fee model.
        $value = preg_replace('/\s*\((?=[A-Z0-9-]*[A-Z])(?=[A-Z0-9-]*\d)[A-Z0-9]+-[A-Z0-9]+\)\s*$/u', '', $value);
        $value = preg_replace('/\s*\([A-Z]{1,4}\d{1,3}[A-Z0-9]*\)\s*$/u', '', $value);
        do {
            $previous = $value;
            $value = preg_replace('/(?:\s+|^)(?:(?:19|20)\d{2}|\d{0,2}(?:E[- :]?)?(?:CVT|DCT|AT|MT|AGS)|AUTOMATIC|MANUAL)\s*$/u', '', $value);
        } while ($value !== $previous);

        return $store['variant_keys'][$cacheKey] = self::canonicalKey($value);
    }

    private function explicitBrand(string $description): ?string
    {
        static $pattern = null;
        if ($pattern === null) {
            $brands = array_unique([...VehicleBrands::OPTIONS, ...VehicleBrands::EXCLUDED, 'OMODA', 'JAECOO']);
            usort($brands, fn ($a, $b) => strlen($b) <=> strlen($a));
            $pattern = '/^('.implode('|', array_map(fn ($b) => preg_quote($b, '/'), $brands)).')(?:\b|(?=\d))/iu';
        }

        if (preg_match($pattern, trim($description), $matches)) {
            $matched = mb_strtoupper($matches[1]);

            return in_array($matched, ['OMODA', 'JAECOO'], true) ? 'OMODA & JAECOO' : VehicleBrands::normalize($matched);
        }

        return null;
    }

    private function hasModelBoundary(string $brand, string $description, string $model): bool
    {
        $root = preg_split('/\s+/u', $this->withoutBrand($brand, $model))[0] ?? '';
        $sourceRoot = preg_split('/\s+/u', $this->withoutBrand($brand, $description))[0] ?? '';
        $root = self::canonicalKey($root);
        $sourceRoot = self::canonicalKey($sourceRoot);
        if ($root === '' || ! str_starts_with($sourceRoot, $root)) {
            return false;
        }
        $next = substr($sourceRoot, strlen($root), 1);

        return $next === '' || ctype_digit($next);
    }

    private function powertrainSignature(string $value): ?string
    {
        $value = mb_strtoupper($value);
        if (preg_match('/PHEV|\bEM[\s-]?I\b|\bI[\s-]?DM\b/u', $value)) {
            return 'phev';
        }
        if (preg_match('/HYBRID|E[-:]?HEV|\bHEV\b/u', $value)) {
            return 'hybrid';
        }
        if (preg_match('/REEV|\bREV\b/u', $value)) {
            return 'reev';
        }
        if (preg_match('/\bEV(?:\b|\d)|\bBEV\b|ELECTRIC/u', $value)) {
            return 'ev';
        }

        return null;
    }

    private function hasExplicitIcePowertrain(string $value): bool
    {
        return (bool) preg_match('/\b(?:GAS|DIESEL|CRDI|DIE)\b/iu', $value);
    }

    private function compatiblePowertrain(string $brand, string $description, array $source): bool
    {
        $actual = $this->powertrainSignature($description);
        if ($actual === null) {
            return true;
        }
        $expected = $this->powertrainSignature($source['model'].' '.$source['source_model']);
        if ($expected === null && $brand === 'GEELY' && in_array($this->modelKey($brand, $source['model']), ['EX5', 'EX2PRO', 'EX2MAX'], true)) {
            $expected = 'ev';
        }

        return $actual === $expected;
    }

    private function activeCandidates(string $brand, Collection $references, ?string $region): Collection
    {
        if ($references->isEmpty()) {
            return collect();
        }

        $areaKey = $this->regionCacheKey($region);
        $cacheKey = $brand."\0".$areaKey;
        $store = self::store();
        if (isset($store['active_candidates'][$cacheKey])) {
            return $store['active_candidates'][$cacheKey];
        }

        $candidates = $references->pluck('model')->filter()->unique(fn ($m) => $this->modelKey($brand, (string) $m))->values();
        if ($areaKey === '') {
            return $store['active_candidates'][$cacheKey] = $candidates;
        }

        $excludedKeys = $this->excludedKeysForBrandArea($brand, $areaKey);
        if ($excludedKeys === []) {
            return $store['active_candidates'][$cacheKey] = $candidates;
        }

        return $store['active_candidates'][$cacheKey] = $candidates
            ->reject(fn ($m) => isset($excludedKeys[$this->modelKey($brand, (string) $m)]))
            ->values();
    }

    /** @return list<string> */
    private function closestFeeModels(string $brand, string $description, Collection $references, ?string $region): array
    {
        $areaKey = $this->regionCacheKey($region);
        $cacheKey = $brand."\0".$description."\0".$areaKey;
        $store = self::store();
        if (array_key_exists($cacheKey, $store['closest_cache'])) {
            return $store['closest_cache'][$cacheKey];
        }

        $candidates = $this->activeCandidates($brand, $references, $region);
        if ($candidates->isEmpty()) {
            return $store['closest_cache'][$cacheKey] = [];
        }

        $ordered = [];

        // 1. Exact variant match (ignoring stock code, trailing year and transmission)
        $variant = $this->variantKey($brand, $description);
        $variantMatches = $candidates->filter(fn ($m) => $this->variantKey($brand, $m) === $variant)->values();
        if ($variantMatches->isNotEmpty()) {
            foreach ($this->rankedSimilarityMatches($brand, $description, $variantMatches, false) as $model) {
                $ordered[] = $model;
            }
        }

        // 2. Full Fees catalog token + attribute similarity match (e.g. BR-V VX -> BR-V 1.5 VX CVT)
        foreach ($this->rankedSimilarityMatches($brand, $description, $candidates, true) as $model) {
            $ordered[] = $model;
        }

        // 3. Legacy costing family fallback only if nothing in Fees matched directly
        if ($ordered === []) {
            $descPowertrain = $this->powertrainSignature($description);
            $source = VehicleLtoCosting::match($brand, $description);
            if ($source !== null && $this->hasModelBoundary($brand, $description, $source['model']) && $this->compatiblePowertrain($brand, $description, $source)) {
                $sourceKey = $this->modelKey($brand, $source['model']);
                $costingMatches = $candidates->filter(function ($candidate) use ($brand, $sourceKey) {
                    if ($this->modelKey($brand, $candidate) === $sourceKey) {
                        return true;
                    }
                    $refSource = VehicleLtoCosting::match($brand, $candidate);

                    return $refSource !== null && $this->modelKey($brand, $refSource['model']) === $sourceKey;
                })->values();
                if ($descPowertrain !== null) {
                    $powertrainMatches = $costingMatches->filter(
                        fn ($candidate) => $this->powertrainSignature($candidate) === $descPowertrain
                    )->values();
                    if ($powertrainMatches->isNotEmpty()) {
                        $costingMatches = $powertrainMatches;
                    }
                }
                foreach ($this->rankedSimilarityMatches($brand, $description, $costingMatches, false) as $model) {
                    $ordered[] = $model;
                }
            }
        }

        return $store['closest_cache'][$cacheKey] = array_values(array_unique($ordered));
    }

    private function findClosestFeeModel(string $brand, string $description, Collection $references, ?string $region): ?string
    {
        return $this->closestFeeModels($brand, $description, $references, $region)[0] ?? null;
    }

    /**
     * Normalize a brand variant description into comparison tokens and structured attributes.
     *
     * @return array{
     *     root: string,
     *     tokens: list<string>,
     *     expanded_tokens: list<string>,
     *     transmissions: list<string>,
     *     drivetrains: list<string>,
     *     displacements: list<string>,
     *     years: list<string>,
     *     canonical: string,
     * }
     */
    private function similarityProfile(string $brand, string $value): array
    {
        $cacheKey = $brand."\0".$value;
        $store = self::store();
        if (isset($store['similarity_profiles'][$cacheKey])) {
            return $store['similarity_profiles'][$cacheKey];
        }

        $clean = mb_strtoupper($this->withoutBrand($brand, $value));
        // Strip trailing stock codes like (L65NYT-000) and stray numeric fee artifacts like 7887.18
        $clean = preg_replace('/\s*\((?=[A-Z0-9-]*[A-Z])(?=[A-Z0-9-]*\d)[A-Z0-9]+-[A-Z0-9]+\)\s*$/u', ' ', $clean) ?? $clean;
        $clean = preg_replace('/\b\d{4,}\.\d{2}\b/u', ' ', $clean) ?? $clean;

        // Normalize common model/variant abbreviations and hyphenations across Fees (LTO FEES)
        $replacements = [
            '/\bSTA\.?\s*FE\b/u' => 'SANTA FE',
            '/\bIONIC\b/u' => 'IONIQ',
            '/\bCOMPORT\b/u' => 'COMFORT',
            '/\bCALIGRAPHY\b/u' => 'CALLIGRAPHY',
            '/\bSPT\b/u' => 'SPORT',
            '/\bPREM(?=\+|\b)/u' => 'PREMIUM',
            '/\bBR[\s-]*V(?=\b|\d)/u' => 'BRV ',
            '/\bCR[\s-]*V(?=\b|\d)/u' => 'CRV ',
            '/\bHR[\s-]*V(?=\b|\d)/u' => 'HRV ',
            '/\bS[\s-]*PRESSO\b/u' => 'SPRESSO',
            '/\bTYPE[\s-]*R\b/u' => 'TYPER',
            '/\bTWO[\s-]*TONE\b/u' => 'TWOTONE',
            '/\bE[\s:-]*HEV\b/u' => 'HEV',
            '/\bE[\s:-]*CVT\b/u' => 'ECVT',
            '/\bEM[\s-]*I\b/u' => 'EMI',
            '/\bI[\s-]*DM\b/u' => 'IDM',
            '/\bN[\s-]+LINE\b/u' => 'NLINE',
            '/\bC\s*[\/&]\s*C\b/u' => 'CC',
            '/\bW\s*\/\s*A\s*\/\s*C\b/u' => 'WAC',
            '/\b(\d+)[\s-]*(?:SEATER|SEATS)\b/u' => '$1S',
            '/\bAUTOMATIC\b/u' => 'AT',
            '/\bMANUAL\b/u' => 'MT',
        ];
        foreach ($replacements as $pattern => $replacement) {
            $clean = preg_replace($pattern, $replacement, $clean) ?? $clean;
        }

        // Replace non-alphanumeric separators except decimal points between digits
        $clean = preg_replace('/(?<!\d)\.(?!\d)/u', ' ', $clean) ?? $clean;
        $clean = preg_replace('/[^\p{L}\p{N}.]+/u', ' ', $clean) ?? $clean;

        // Split fused decimal-displacement + trim/fuel suffixes (e.g. 1.5VX -> 1.5 VX, 1.5G -> 1.5 G, 2.4D -> 2.4 D)
        $clean = preg_replace('/\b(\d\.\d)([A-Z]+)\b/u', '$1 $2', $clean) ?? $clean;
        // Normalize shorthand integer liter displacements like "2L" -> "2.0"
        $clean = preg_replace('/\b([1-6])L\b/u', '$1.0', $clean) ?? $clean;

        $rawTokens = preg_split('/\s+/u', trim($clean), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        // Collapse consecutive repeated words/phrases (e.g. "SANTA FE SANTA FE", "STARIA STARIA")
        $tokens = [];
        $count = count($rawTokens);
        for ($i = 0; $i < $count; $i++) {
            $tok = $rawTokens[$i];
            if ($i > 0 && $tok === $rawTokens[$i - 1]) {
                continue;
            }
            if ($i + 1 < $count && $i >= 2 && $rawTokens[$i] === $rawTokens[$i - 2] && $rawTokens[$i + 1] === $rawTokens[$i - 1]) {
                $i++;

                continue;
            }
            $tokens[] = $tok;
        }

        // Remove single-letter "L" immediately following a decimal displacement (e.g. "1.5 L" -> "1.5")
        $filtered = [];
        foreach ($tokens as $idx => $tok) {
            if ($tok === 'L' && $idx > 0 && preg_match('/^\d\.\d$/', $tokens[$idx - 1])) {
                continue;
            }
            $filtered[] = $tok;
        }
        $tokens = array_values(array_unique($filtered));

        // Determine family root (skip leading 4-digit model year like "2025 HUNTER K50 REEV")
        $root = '';
        foreach ($tokens as $tok) {
            if (! preg_match('/^(?:19|20)\d{2}$/', $tok)) {
                $root = $tok;
                break;
            }
        }
        if ($root === '' && $tokens !== []) {
            $root = $tokens[0];
        }

        $expanded = $tokens;
        $transmissions = [];
        $drivetrains = [];
        $displacements = [];
        $years = [];

        foreach ($tokens as $tok) {
            if (preg_match('/^(?:19|20)\d{2}$/', $tok)) {
                $years[] = $tok;
            }
            if (preg_match('/^\d\.\d$/', $tok)) {
                $displacements[] = $tok;
            }
            if (preg_match('/^\d*MT$/', $tok)) {
                $transmissions[] = 'MT';
                $expanded[] = 'MT';
            } elseif ($tok === 'ECVT' || $tok === 'CVT') {
                $transmissions[] = 'CVT';
                $expanded[] = 'CVT';
            } elseif ($tok === 'IVT') {
                $transmissions[] = 'IVT';
                $expanded[] = 'IVT';
            } elseif (preg_match('/^\d*DCT$/', $tok)) {
                $transmissions[] = 'DCT';
                $expanded[] = 'DCT';
            } elseif (preg_match('/^\d*AT$/', $tok)) {
                $transmissions[] = 'AT';
                $expanded[] = 'AT';
            } elseif ($tok === 'AGS') {
                $transmissions[] = 'AGS';
                $expanded[] = 'AGS';
            }

            if (in_array($tok, ['2WD', '4X2', 'RWD', 'FWD'], true)) {
                $drivetrains[] = '2WD';
                $expanded[] = '2WD';
            } elseif (in_array($tok, ['4WD', 'AWD', '4X4', '4M'], true)) {
                $drivetrains[] = '4WD';
                $expanded[] = '4WD';
            }
        }

        return $store['similarity_profiles'][$cacheKey] = [
            'root' => $root,
            'tokens' => $tokens,
            'expanded_tokens' => array_values(array_unique($expanded)),
            'transmissions' => array_values(array_unique($transmissions)),
            'drivetrains' => array_values(array_unique($drivetrains)),
            'displacements' => array_values(array_unique($displacements)),
            'years' => array_values(array_unique($years)),
            'canonical' => self::canonicalKey(implode('', $tokens)),
        ];
    }

    /** @return list<string> */
    private function rankedSimilarityMatches(string $brand, string $description, Collection $candidates, bool $requireThreshold = true): array
    {
        $descPowertrain = $this->powertrainSignature($description);
        $descIsIce = $this->hasExplicitIcePowertrain($description);
        $desc = $this->similarityProfile($brand, $description);
        $descVariant = $this->variantKey($brand, $description);

        $scored = [];

        foreach ($candidates as $candidate) {
            $candPowertrain = $this->powertrainSignature($candidate);
            if ($descPowertrain !== null && $candPowertrain !== null && $descPowertrain !== $candPowertrain) {
                continue;
            }
            if ($descPowertrain === 'ev' && $this->hasExplicitIcePowertrain($candidate)) {
                continue;
            }
            if ($descIsIce && $candPowertrain === 'ev') {
                continue;
            }

            $cand = $this->similarityProfile($brand, $candidate);
            $candKey = $this->modelKey($brand, $candidate);

            $score = 0.0;
            $familyMatched = false;

            if ($desc['root'] !== '' && $cand['root'] !== '' && $desc['root'] === $cand['root']) {
                $score += 65.0;
                $familyMatched = true;
            } elseif ($desc['root'] !== '' && strlen($desc['root']) >= 3 && in_array($desc['root'], $cand['tokens'], true)) {
                $score += 58.0;
                $familyMatched = true;
            } elseif ($desc['root'] !== '' && $cand['root'] !== '' && strlen($desc['root']) >= 4 && strlen($cand['root']) >= 4) {
                similar_text($desc['root'], $cand['root'], $rootPct);
                $rootDist = levenshtein($desc['root'], $cand['root']);
                if ($rootPct >= 75.0 || $rootDist <= 2) {
                    $score += 55.0 + ($rootPct * 0.1);
                    $familyMatched = true;
                }
            }

            if ($familyMatched) {
                $descNonRoot = array_values(array_filter($desc['expanded_tokens'], fn ($t) => $t !== $desc['root']));
                $candNonRoot = array_values(array_filter($cand['expanded_tokens'], fn ($t) => $t !== $cand['root']));

                $matchedDescCount = 0;
                foreach ($descNonRoot as $dTok) {
                    if (in_array($dTok, $candNonRoot, true) || $dTok === $cand['root']) {
                        $score += 18.0;
                        $matchedDescCount++;
                    } elseif (strlen($dTok) >= 4) {
                        $fuzzyFound = false;
                        foreach ($candNonRoot as $cTok) {
                            if (strlen($cTok) >= 4 && levenshtein($dTok, $cTok) <= 1) {
                                $fuzzyFound = true;
                                break;
                            }
                        }
                        if ($fuzzyFound) {
                            $score += 12.0;
                            $matchedDescCount++;
                        } else {
                            $score -= 5.0;
                        }
                    } else {
                        $score -= 5.0;
                    }
                }

                // Penalize conflicting explicit specifications (transmission, drivetrain, displacement, year)
                if ($desc['transmissions'] !== [] && $cand['transmissions'] !== []
                    && array_intersect($desc['transmissions'], $cand['transmissions']) === []) {
                    $score -= 14.0;
                }
                if ($desc['drivetrains'] !== [] && $cand['drivetrains'] !== []
                    && array_intersect($desc['drivetrains'], $cand['drivetrains']) === []) {
                    $score -= 14.0;
                }
                if ($desc['displacements'] !== [] && $cand['displacements'] !== []
                    && array_intersect($desc['displacements'], $cand['displacements']) === []) {
                    $score -= 16.0;
                }
                if ($desc['years'] !== [] && $cand['years'] !== []
                    && array_intersect($desc['years'], $cand['years']) === []) {
                    $score -= 12.0;
                }

                // Prefer higher precision (fewer extra unmatched tokens in candidate)
                $extraCandTokens = count(array_diff($cand['tokens'], $desc['expanded_tokens']));
                $score -= $extraCandTokens * 1.5;

                // Small overall string similarity tie-breaker
                if ($desc['canonical'] !== '' && $cand['canonical'] !== '') {
                    similar_text($desc['canonical'], $cand['canonical'], $tiePct);
                    $score += $tiePct * 0.05;
                }
            } elseif ($candKey !== '' && $descVariant !== '') {
                similar_text($descVariant, $candKey, $percent);
                $maxLen = max(strlen($descVariant), strlen($candKey));
                $dist = $maxLen <= 64 ? levenshtein($descVariant, $candKey) : 99;
                if ($percent >= 74.0 || ($maxLen >= 4 && $dist <= 2)) {
                    $score += $percent;
                }
            }

            if ($score > 0.0 && $descPowertrain !== null && $descPowertrain === $candPowertrain) {
                $score += 22.0;
            }

            if (! $requireThreshold || $familyMatched || $score >= 65.0) {
                if ($score > 0.0 || ! $requireThreshold) {
                    $scored[$candidate] = $score;
                }
            }
        }

        arsort($scored, SORT_NUMERIC);

        return array_keys($scored);
    }

    private function otherBrandFor(string $brand, string $description, Collection $currentBrandRefs): ?string
    {
        $store = self::store();
        if ($store['other_brand_ref_keys'] === null) {
            if ($store['all_slim_refs'] === null) {
                $store['all_slim_refs'] = RfpRates::tableExists('model_fee_references')
                    ? ModelFeeReference::query()->get(['brand', 'model'])
                    : collect();
            }
            $indexed = [];
            foreach ($store['all_slim_refs'] as $ref) {
                $otherBrand = VehicleBrands::normalize($ref->brand);
                if ($otherBrand !== '') {
                    $indexed[$otherBrand][$this->modelKey($otherBrand, (string) $ref->model)] = true;
                }
            }
            $store['other_brand_ref_keys'] = $indexed;
        }
        foreach ($store['other_brand_ref_keys'] as $otherBrand => $refKeys) {
            if ($otherBrand !== $brand && isset($refKeys[$this->modelKey($otherBrand, $description)])) {
                return $otherBrand;
            }
        }

        if ($store['other_brand_alias_keys'] === null) {
            if ($store['all_slim_aliases'] === null) {
                $store['all_slim_aliases'] = RfpRates::tableExists('fee_model_aliases')
                    ? FeeModelAlias::query()->get(['brand', 'description'])
                    : collect();
            }
            $indexed = [];
            foreach ($store['all_slim_aliases'] as $alias) {
                $otherBrand = VehicleBrands::normalize($alias->brand);
                if ($otherBrand !== '') {
                    $indexed[$otherBrand][$this->modelKey($otherBrand, (string) $alias->description)] = true;
                }
            }
            $store['other_brand_alias_keys'] = $indexed;
        }
        foreach ($store['other_brand_alias_keys'] as $otherBrand => $aliasKeys) {
            if ($otherBrand !== $brand && isset($aliasKeys[$this->modelKey($otherBrand, $description)])) {
                return $otherBrand;
            }
        }

        if ($store['other_brand_default_models'] === null) {
            $defaultsIndex = [];
            foreach (VehicleBrands::OPTIONS as $candidateBrand) {
                $normalizedOther = VehicleBrands::normalize($candidateBrand);
                $variantKeys = [];
                $familyPrefixes = [];
                foreach (VehicleBrands::DEFAULT_MODELS[$candidateBrand] ?? [] as $defaultModel) {
                    $vk = $this->variantKey($normalizedOther, $defaultModel);
                    if ($vk !== '') {
                        $variantKeys[$vk] = true;
                    }
                    $modelFirst = self::canonicalKey(preg_split('/\s+/u', $this->withoutBrand($normalizedOther, $defaultModel))[0] ?? '');
                    if (strlen($modelFirst) >= 3) {
                        $familyPrefixes[$modelFirst] = true;
                    }
                }
                $defaultsIndex[] = [
                    'brand' => $normalizedOther,
                    'variant_keys' => $variantKeys,
                    'family_prefixes' => $familyPrefixes,
                ];
            }
            $store['other_brand_default_models'] = $defaultsIndex;
        }

        // Check costing/catalog families across other brands (e.g. HONDA | XPANDER GLS -> MITSUBISHI)
        $matchedOtherBrands = [];
        foreach ($store['other_brand_default_models'] as $entry) {
            $normalizedOther = $entry['brand'];
            if ($normalizedOther === $brand) {
                continue;
            }
            $source = VehicleLtoCosting::match($normalizedOther, $description);
            if ($source !== null && $this->hasModelBoundary($normalizedOther, $description, $source['model']) && $this->compatiblePowertrain($normalizedOther, $description, $source)) {
                $matchedOtherBrands[$normalizedOther] = true;

                continue;
            }
            $variant = $this->variantKey($normalizedOther, $description);
            if ($variant === '') {
                continue;
            }
            if (isset($entry['variant_keys'][$variant])) {
                $matchedOtherBrands[$normalizedOther] = true;

                continue;
            }
            $descFirst = self::canonicalKey(preg_split('/\s+/u', $this->withoutBrand($normalizedOther, $description))[0] ?? '');
            if ($descFirst !== '' && isset($entry['family_prefixes'][$descFirst])) {
                $matchedOtherBrands[$normalizedOther] = true;
            }
        }

        return count($matchedOtherBrands) === 1 ? array_key_first($matchedOtherBrands) : null;
    }
}
