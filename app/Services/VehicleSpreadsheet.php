<?php

namespace App\Services;

use App\Models\LtoRecord;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Support\VehicleBranches;
use App\Support\VehicleBrands;
use App\Support\VehicleFields;
use App\Support\VehicleImportHints;
use App\Support\WorkflowStatusLabel;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Shared\Date;

class VehicleSpreadsheet
{
    public const MINIMUM_ROWS = 1;

    /** Read and validate the whole worksheet without changing any records. */
    public function preview(UploadedFile $file, ?User $user = null): array
    {
        [$rows, $dateSystem] = $this->read($file);
        $map = null;
        foreach ($rows as $index => $row) {
            $candidate = VehicleFields::headingMap($row);
            if (count(array_intersect(array_keys($candidate), array_keys(VehicleFields::yanaDefinitions()))) === 12) {
                if (count(array_filter($row, fn ($heading) => VehicleFields::headingMap([$heading]) !== [])) !== 12) {
                    throw ValidationException::withMessages(['file' => 'Each YANA field must have exactly one column. Remove duplicate vehicle columns and upload again.']);
                }
                $map = $candidate;
                $headerIndex = $index;
                break;
            }
        }
        if ($map === null) {
            throw ValidationException::withMessages(['file' => 'Upload the YANA released report with BU, Site, Delivery Date, Product Description, Exterior Color, CS Number, Engine No., Chassis No., Financing Company, Customer Name, Description (BU) (Business Unit), and Outstanding Balance. The original report headings are also accepted.']);
        }

        $validatedRows = [];
        $validCsNos = [];
        $validBrands = [];
        $warnings = [];
        $unrecognized = [];
        $rejected = [];
        $csSpaceRows = [];
        $csInvalidRows = [];
        $rules = $this->importRules();
        $rowCount = 0;
        $identities = [];
        $fieldLabels = array_map(fn (array $definition) => $definition['label'], VehicleFields::definitions());
        $validationMessages = [
            'cs_no.regex' => 'CS No. must be alphanumeric (letters and numbers only, no spaces or special characters).',
            'branch.required' => 'Description (BU) (Business Unit) must identify a dealership from the available branch list.',
            'region.required' => 'The YANA Business Unit must identify a dealership with an assigned service area.',
            'region.in' => 'REGION must be one of: '.implode(', ', VehicleFields::areaBranches()).'.',
            'yana_status.required' => 'STATUS is required. Use exactly "For Request" or "Registered".',
            'yana_status.in' => 'STATUS must be exactly "For Request" or "Registered".',
            'brand.required' => 'BRAND is required when the workbook includes a BRAND column.',
            'brand.in' => 'BRAND must match one of the available brands.',
        ];
        foreach ($rows as $index => $row) {
            if ($index <= $headerIndex || ! array_filter($row, fn ($value) => $value !== null && $value !== '')) {
                continue;
            }
            $rowCount++;
            $rawCsNo = isset($map['cs_no']) ? (string) ($row[$map['cs_no']] ?? '') : '';
            $csHasSpace = self::csNoHasSpace($rawCsNo);
            $csNotAlnum = ! $csHasSpace && trim($rawCsNo) !== '' && ! VehicleFields::csNoIsAlphanumeric(trim($rawCsNo));
            $values = [];
            foreach ($map as $field => $column) {
                $value = trim((string) ($row[$column] ?? ''));
                $values[$field] = $value === '' ? null : $value;
            }
            $values = [...$values, ...VehicleFields::yanaLocation($values), 'yana_status' => 'For Request'];
            $values['cs_no'] = VehicleFields::normalizeCsNo($values['cs_no'] ?? null);
            $values['customer'] = mb_strtoupper((string) ($values['customer'] ?? ''));
            $values['outstanding_balance'] = $this->balance($values['outstanding_balance'] ?? null);
            $reasons = [];
            $hints = [];
            if ($csHasSpace) {
                $csSpaceRows[] = $index + 1;
                $reasons[] = 'CS No. contains spaces. Remove all spaces in CS No. in the Excel file and upload again.';
                $cleanedCsNo = mb_strtoupper(preg_replace('/[^A-Za-z0-9]+/u', '', $rawCsNo) ?? '', 'UTF-8');
                if ($cleanedCsNo !== '') {
                    $hints[] = 'Remove spaces and symbols in Excel (e.g. "'.$cleanedCsNo.'").';
                }
            } elseif ($csNotAlnum) {
                $csInvalidRows[] = $index + 1;
                $reasons[] = 'CS No. must be alphanumeric (letters and numbers only, no spaces or special characters).';
                $cleanedCsNo = mb_strtoupper(preg_replace('/[^A-Za-z0-9]+/u', '', $rawCsNo) ?? '', 'UTF-8');
                if ($cleanedCsNo !== '') {
                    $hints[] = 'Use alphanumeric characters in ALL CAPS in Excel (e.g. "'.$cleanedCsNo.'").';
                }
            }
            try {
                if (isset($map['release_date'])) {
                    $values['release_date'] = $this->date($values['release_date'], $dateSystem);
                }
            } catch (\Throwable) {
                $values['release_date'] = null;
                $reasons[] = 'Delivery Date must be a valid date.';
            }
            $validator = Validator::make($values, $rules, $validationMessages, $fieldLabels);
            if ($validator->fails()) {
                $validatorErrors = $validator->errors()->all();
                if ($csHasSpace) {
                    $validatorErrors = array_values(array_filter(
                        $validatorErrors,
                        fn (string $msg) => ! str_contains($msg, 'CS No. must be alphanumeric')
                    ));
                }
                $reasons = [...$reasons, ...$validatorErrors];
                foreach (array_keys($validator->errors()->messages()) as $field) {
                    $hints = [...$hints, ...VehicleImportHints::suggest($field, $values[$field] ?? null, $values['branch'])];
                }
            }
            foreach ($this->presetErrors($values, checkModelVariant: false) as $field => $error) {
                $reasons[] = $error;
                $hints = [...$hints, ...VehicleImportHints::suggest($field, $values[$field] ?? null, $values['branch'])];
            }
            $identity = mb_strtoupper(trim((string) ($values['cs_no'] ?? '')));
            if ($identity !== '') {
                if (isset($identities[$identity])) {
                    $reasons[] = 'CS NO repeats worksheet row '.$identities[$identity].'. Each importing entry must have a different CS NO.';
                } else {
                    $identities[$identity] = $index + 1;
                }
            }
            if ($scopeError = $this->scopeError($values, $user)) {
                $reasons[] = $scopeError;
            }
            $rowNumber = $index + 1;
            if ($reasons) {
                $rejected[] = [
                    'row' => $rowNumber,
                    'cs_no' => ($csHasSpace || $csNotAlnum) ? $rawCsNo : ($values['cs_no'] ?? null),
                    'cs_has_space' => $csHasSpace,
                    'cs_invalid_format' => $csNotAlnum,
                    'branch' => $values['branch'],
                    'region' => $values['region'],
                    'brand' => $values['brand'] ?? null,
                    'model' => $values['model'] ?? null,
                    'status' => $values['yana_status'] ?? null,
                    'reasons' => array_values(array_unique($reasons)),
                    'hints' => array_values(array_unique($hints)),
                ];

                continue;
            }
            $values = $validator->validated();
            $values['cs_no'] = VehicleFields::normalizeCsNo($values['cs_no'] ?? null);
            $values['transmittal_type'] = (float) $values['outstanding_balance'] > 0 ? 'Financing' : 'Cash';
            $validatedRows[] = ['row' => $rowNumber, 'values' => $values];
            if ($values['cs_no'] !== null && $values['cs_no'] !== '') {
                $validCsNos[] = $values['cs_no'];
            }
            if (! empty($values['brand'])) {
                $validBrands[$values['brand']] = true;
            }
        }

        $existingByCsNo = $this->findExistingRecordsByCsNos($validCsNos);
        $catalog = app(VehicleFeeCatalog::class);
        if ($validBrands !== []) {
            $catalog->preloadBrands(array_keys($validBrands));
        }

        $prepared = [];
        foreach ($validatedRows as $entry) {
            $rowNumber = $entry['row'];
            $values = $entry['values'];
            $csIdentity = mb_strtoupper(trim((string) ($values['cs_no'] ?? '')));
            $existingInDb = $csIdentity !== '' ? ($existingByCsNo[$csIdentity] ?? null) : null;
            if ($existingInDb) {
                $warnings[] = $this->buildDuplicateWarning($rowNumber, $values, $existingInDb, $user);
            }
            $analysis = $catalog->analyzeForImport($values['brand'], $values['model'], $values['region'], $values['bu'] ?? null);
            $variantMatched = $analysis['reference'] !== null;
            $prepared[] = [
                'row' => $rowNumber,
                'values' => $values,
                'original_model' => $values['model'],
                'matched_fee_model' => $analysis['reference']?->model,
                'variant_matched' => $variantMatched,
                'variant_unmatched' => ! $variantMatched,
                'variant_error' => $variantMatched ? null : $this->unmatchedVariantMessage($values['brand'], $values['model'], $analysis),
                'variant_reason' => $analysis['reason'],
                'variant_suggestion' => $analysis['suggestion'],
                'model_needs_selection' => ! $variantMatched,
            ];
        }

        $errors = $rowCount < self::MINIMUM_ROWS || count($identities) < self::MINIMUM_ROWS
            ? ['Upload at least 1 vehicle entry; headings and blank rows do not count.']
            : [];

        return [
            '_format' => 'yana-released-report-v1',
            'rows' => $prepared,
            'warnings' => $warnings,
            'skipped' => count($rejected),
            'unrecognized' => $unrecognized,
            'rejected' => $rejected,
            'errors' => $errors,
            'row_count' => $rowCount,
            'cs_space_count' => count($csSpaceRows),
            'cs_invalid_count' => count($csInvalidRows),
        ];
    }

    public static function csNoHasSpace(?string $value): bool
    {
        return $value !== null && $value !== '' && preg_match('/[\s\x{00A0}]/u', $value) === 1;
    }

    public function refreshDuplicateWarnings(array $preview, ?User $user = null): array
    {
        $nonDuplicateWarnings = array_values(array_filter(
            $preview['warnings'] ?? [],
            fn ($warning) => empty($warning['duplicate_prompt'])
        ));
        $csNos = [];
        foreach ($preview['rows'] ?? [] as $entry) {
            $csNo = trim((string) ($entry['values']['cs_no'] ?? ''));
            if ($csNo !== '') {
                $csNos[] = $csNo;
            }
        }
        $existingByCsNo = $this->findExistingRecordsByCsNos($csNos);
        $duplicateWarnings = [];
        foreach ($preview['rows'] ?? [] as $entry) {
            $values = $entry['values'] ?? [];
            $csNo = mb_strtoupper(trim((string) ($values['cs_no'] ?? '')));
            if ($csNo === '') {
                continue;
            }
            $existingInDb = $existingByCsNo[$csNo] ?? null;
            if ($existingInDb) {
                $duplicateWarnings[] = $this->buildDuplicateWarning((int) ($entry['row'] ?? 0), $values, $existingInDb, $user);
            }
        }
        $preview['warnings'] = [...$nonDuplicateWarnings, ...$duplicateWarnings];

        return $preview;
    }

    /**
     * Batch-load existing LTO records keyed by normalized uppercase CS No.
     *
     * @param  list<string>  $csNos
     * @return array<string, LtoRecord>
     */
    private function findExistingRecordsByCsNos(array $csNos, bool $withRelations = true): array
    {
        $identities = [];
        foreach ($csNos as $csNo) {
            $identity = mb_strtoupper(trim((string) $csNo));
            if ($identity !== '') {
                $identities[$identity] = $identity;
            }
        }
        if ($identities === []) {
            return [];
        }

        $relations = [
            'creator',
            'updater',
            'importedClosedBy',
            'latestAcceptedTransferRequest.assignedTo',
            'paymentRequests.requestedBy',
            'paymentRequests.closedBy',
            'paymentRequests.finishedBy',
        ];

        $found = [];
        foreach (array_chunk(array_values($identities), 500) as $chunk) {
            $query = LtoRecord::query();
            if ($withRelations) {
                $query->with($relations);
            }
            $records = $query
                ->whereIn(DB::raw('UPPER(TRIM(cs_no))'), $chunk)
                ->get();
            foreach ($records as $record) {
                $key = mb_strtoupper(trim((string) $record->cs_no));
                if ($key !== '' && ! isset($found[$key])) {
                    $found[$key] = $record;
                }
            }
        }

        return $found;
    }

    private function buildDuplicateWarning(int $rowNumber, array $values, LtoRecord $existingInDb, ?User $user): array
    {
        $accessError = $this->existingAccessError($existingInDb, $user);
        $ownedByOtherStaff = $accessError !== null;
        $outsideRegionalScope = $this->isOutsideRegionalScope($existingInDb, $user);

        if ($outsideRegionalScope) {
            return [
                'row' => $rowNumber,
                'cs_no' => $values['cs_no'],
                'customer' => $values['customer'] ?? null,
                'brand' => $values['brand'] ?? null,
                'model' => $values['model'] ?? null,
                'color' => $values['color'] ?? null,
                'status' => 'For Request',
                'requires_status' => false,
                'duplicate_area' => null,
                'duplicate_prompt' => "CS No. {$values['cs_no']} already exists in another region and is not available to your account. Existing record cannot be overwritten and will be skipped.",
                'owned_by_other_staff' => true,
                'restricted_region' => true,
                'existing_record' => null,
                'incoming_record' => [
                    'bu' => $values['bu'] ?? null,
                    'site' => $values['site'] ?? null,
                    'release_date' => $values['release_date'] ?? null,
                    'model' => $values['model'] ?? null,
                    'color' => $values['color'] ?? null,
                    'cs_no' => $values['cs_no'] ?? null,
                    'engine_no' => $values['engine_no'] ?? null,
                    'chassis_no' => $values['chassis_no'] ?? null,
                    'financing_company' => $values['financing_company'] ?? null,
                    'customer' => $values['customer'] ?? null,
                    'business_unit' => $values['business_unit'] ?? ($values['branch'] ?? null),
                    'outstanding_balance' => isset($values['outstanding_balance']) && is_numeric($values['outstanding_balance'])
                        ? number_format((float) $values['outstanding_balance'], 2)
                        : '0.00',
                    'brand' => $values['brand'] ?? null,
                    'branch' => $values['branch'] ?? null,
                    'region' => $values['region'] ?? null,
                ],
            ];
        }

        $latestRfp = $existingInDb->paymentRequests
            ->sortByDesc('id')
            ->first(fn (PaymentRequest $rfp) => ! in_array(strtoupper(trim((string) $rfp->status)), ['CANCELLED', 'REJECTED'], true))
            ?? $existingInDb->paymentRequests->sortByDesc('id')->first();

        $processorUser = $existingInDb->latestAcceptedTransferRequest?->assignedTo
            ?? $latestRfp?->requestedBy
            ?? $latestRfp?->closedBy
            ?? $latestRfp?->finishedBy
            ?? $existingInDb->importedClosedBy
            ?? $existingInDb->creator
            ?? $existingInDb->updater;

        if ($processorUser instanceof User) {
            $processorName = trim((string) $processorUser->name) ?: $processorUser->username;
            $processorCode = ($processorUser->isLTOStaff() && filled($processorUser->staff_code)) ? $processorUser->staff_code : null;
            $processorLabel = $processorCode ? "{$processorName} ({$processorCode})" : $processorName;
        } else {
            $processorName = filled($existingInDb->processor_name) ? trim((string) $existingInDb->processor_name) : 'Unassigned';
            $processorCode = null;
            $processorLabel = $processorName;
        }

        $processedAt = $latestRfp?->finished_at
            ?? $latestRfp?->closed_at
            ?? $existingInDb->imported_closed_at
            ?? $latestRfp?->created_at
            ?? $existingInDb->latestAcceptedTransferRequest?->responded_at
            ?? $existingInDb->transferred_at
            ?? $existingInDb->created_at
            ?? $existingInDb->updated_at;

        $processedAtLabel = $processedAt
            ? $processedAt->copy()->timezone('Asia/Manila')->format('M d, Y · g:i A')
            : 'Not recorded';
        $uploadedAtLabel = $existingInDb->created_at
            ? $existingInDb->created_at->copy()->timezone('Asia/Manila')->format('M d, Y · g:i A')
            : 'Not recorded';

        $rawDisplayStatus = app(LtoRequestWorkflow::class)->vehicleDisplayStatus($existingInDb);
        $displayStatus = WorkflowStatusLabel::for($rawDisplayStatus ?: ($existingInDb->status ?: $existingInDb->yana_status ?: 'For Request'));

        $duplicateArea = $existingInDb->region ?: $existingInDb->branch;
        $duplicatePrompt = $ownedByOtherStaff
            ? "CS No. {$values['cs_no']} already exists (processed by {$processorLabel} on {$processedAtLabel}). Existing record cannot be overwritten and will be skipped."
            : ($this->identityError($existingInDb, $values)
                ?? "Vehicle with CS No. {$values['cs_no']} already exists with the same brand, model and color.");

        return [
            'row' => $rowNumber,
            'cs_no' => $values['cs_no'],
            'customer' => $values['customer'] ?? null,
            'brand' => $values['brand'] ?? null,
            'model' => $values['model'] ?? null,
            'color' => $values['color'] ?? null,
            'status' => 'For Request',
            'requires_status' => false,
            'duplicate_area' => $duplicateArea,
            'duplicate_prompt' => $duplicatePrompt,
            'owned_by_other_staff' => $ownedByOtherStaff,
            'existing_record' => [
                'id' => $existingInDb->id,
                'cs_no' => $existingInDb->cs_no,
                'bu' => $existingInDb->bu,
                'site' => $existingInDb->site,
                'release_date' => $existingInDb->release_date?->format('Y-m-d'),
                'model' => $existingInDb->model,
                'color' => $existingInDb->color,
                'engine_no' => $existingInDb->engine_no,
                'chassis_no' => $existingInDb->chassis_no,
                'financing_company' => $existingInDb->financing_company,
                'customer' => $existingInDb->customer,
                'business_unit' => $existingInDb->business_unit ?: $existingInDb->branch,
                'outstanding_balance' => $existingInDb->outstanding_balance !== null
                    ? number_format((float) $existingInDb->outstanding_balance, 2)
                    : '0.00',
                'brand' => $existingInDb->brand,
                'branch' => $existingInDb->branch,
                'region' => $existingInDb->region,
                'status' => $displayStatus,
                'request_series_code' => $existingInDb->request_series_code,
                'processor_name' => $processorName,
                'processor_code' => $processorCode,
                'processor_label' => $processorLabel,
                'processed_at' => $processedAtLabel,
                'uploaded_at' => $uploadedAtLabel,
            ],
            'incoming_record' => [
                'bu' => $values['bu'] ?? null,
                'site' => $values['site'] ?? null,
                'release_date' => $values['release_date'] ?? null,
                'model' => $values['model'] ?? null,
                'color' => $values['color'] ?? null,
                'cs_no' => $values['cs_no'] ?? null,
                'engine_no' => $values['engine_no'] ?? null,
                'chassis_no' => $values['chassis_no'] ?? null,
                'financing_company' => $values['financing_company'] ?? null,
                'customer' => $values['customer'] ?? null,
                'business_unit' => $values['business_unit'] ?? ($values['branch'] ?? null),
                'outstanding_balance' => isset($values['outstanding_balance']) && is_numeric($values['outstanding_balance'])
                    ? number_format((float) $values['outstanding_balance'], 2)
                    : '0.00',
                'brand' => $values['brand'] ?? null,
                'branch' => $values['branch'] ?? null,
                'region' => $values['region'] ?? null,
            ],
        ];
    }

    public function refreshModelReviewData(array $preview): array
    {
        $catalog = app(VehicleFeeCatalog::class);
        $brands = [];
        foreach ($preview['rows'] ?? [] as $entry) {
            $brand = $entry['values']['brand'] ?? null;
            if (is_string($brand) && $brand !== '') {
                $brands[$brand] = true;
            }
        }
        if ($brands !== []) {
            $catalog->preloadBrands(array_keys($brands));
        }
        foreach ($preview['rows'] as &$entry) {
            $values = $entry['values'] ?? [];
            $originalModel = $entry['original_model'] ?? ($values['model'] ?? null);
            $analysis = $catalog->analyzeForImport(
                $values['brand'] ?? null,
                $originalModel,
                $values['region'] ?? null,
                $values['bu'] ?? null
            );
            $variantMatched = $analysis['reference'] !== null;
            $entry['original_model'] = $originalModel;
            $entry['matched_fee_model'] = $analysis['reference']?->model;
            $entry['variant_matched'] = $variantMatched;
            $entry['variant_unmatched'] = ! $variantMatched;
            $entry['variant_error'] = $variantMatched ? null : $this->unmatchedVariantMessage($values['brand'] ?? null, $originalModel, $analysis);
            $entry['variant_reason'] = $analysis['reason'];
            $entry['variant_suggestion'] = $analysis['suggestion'];
            $entry['model_needs_selection'] = ! $variantMatched;
        }
        unset($entry);

        return $preview;
    }

    public function applyModelSelections(array $preview, array $selectedModels = []): array
    {
        // Unmatched variants are never overridden via client dropdowns; re-verify strictly against Fees (LTO FEES).
        return $this->refreshModelReviewData($preview);
    }

    private function unmatchedVariantMessage(?string $brand, ?string $model, array $analysis): string
    {
        $brandLabel = VehicleBrands::normalize($brand) ?: 'this brand';
        $reason = (string) ($analysis['reason'] ?? 'unknown');

        if ($reason === 'wrong_brand' && ! empty($analysis['other_brand'])) {
            return "Belongs to {$analysis['other_brand']}, not {$brandLabel}. Fix brand/variant.";
        }
        if ($reason === 'excluded') {
            return 'Removed from Fees for this area. Re-add in Fees or fix file.';
        }
        if ($reason === 'ambiguous') {
            $models = array_values(array_unique(array_filter($analysis['models'] ?? [], 'is_string')));
            if ($models !== []) {
                $preview = implode(', ', array_slice($models, 0, 5)).(count($models) > 5 ? ', …' : '');

                return "Matches multiple {$brandLabel} variants ({$preview}). Specify the exact variant.";
            }

            return "Matches multiple {$brandLabel} variants in Fees. Specify the exact variant.";
        }

        if (! empty($analysis['suggestion'])) {
            return "Not in {$brandLabel} Fees. Closest: {$analysis['suggestion']}.";
        }

        return "Not in {$brandLabel} Fees. Fix in file or add in Fees.";
    }

    private function importRules(): array
    {
        $allowedBrands = array_values(array_unique([...VehicleBranches::dealerBrands(), ...VehicleBrands::allOptions()]));

        return [
            ...VehicleFields::rules($allowedBrands),
            'business_unit' => 'required|string|max:255',
            'outstanding_balance' => 'required|numeric|decimal:0,2|min:0|max:9999999999999.99',
            'yana_status' => ['required', Rule::in(['For Request'])],
            'brand' => ['required', Rule::in($allowedBrands)],
        ];
    }

    private function presetErrors(array $values, bool $checkModelVariant = true): array
    {
        $errors = VehicleBranches::locationErrors($values['branch'] ?? null, $values['region'] ?? null, $values['brand'] ?? null);
        $entry = VehicleBranches::find($values['branch'] ?? null);
        if ($entry && $values['branch'] !== VehicleFields::normalizeBranch($entry['branch'])) {
            $errors['branch'] = 'BRANCH must use a name from the available dealership list.';
        }
        if (filled($values['bu'] ?? null) && $entry && ($buMatches = VehicleBranches::findByBu($values['bu'])) !== []) {
            $matchesDealer = collect($buMatches)->contains(fn (array $match) => VehicleBranches::same($match['branch'], $entry['branch']));
            if (! $matchesDealer) {
                $expected = collect($buMatches)->pluck('business_unit')->unique()->implode(' / ');
                $errors['bu'] = 'BU "'.strtoupper(trim((string) $values['bu'])).'" belongs to '.$expected.', not '.$entry['label'].'.';
            }
        }
        if ($checkModelVariant && filled($values['brand'] ?? null) && filled($values['model'] ?? null)) {
            $analysis = app(VehicleFeeCatalog::class)->analyzeForImport($values['brand'], $values['model'], $values['region'] ?? null, $values['bu'] ?? null);
            if (! $analysis['reference']) {
                $errors['model'] = '"'.trim((string) $values['model']).'": '.$this->unmatchedVariantMessage($values['brand'], $values['model'], $analysis);
            }
        }

        return $errors;
    }

    /** A matching CS number may update only the same vehicle identity. */
    private function identityError(LtoRecord $record, array $values): ?string
    {
        $normalize = static fn ($value) => mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string) $value) ?? ''));
        $conflicts = [];
        foreach (['brand' => 'BRAND', 'model' => 'MODEL', 'color' => 'COLOR'] as $field => $label) {
            if ($normalize($record->{$field}) !== $normalize($values[$field] ?? null)) {
                $conflicts[] = $label;
            }
        }

        return $conflicts
            ? 'CS No. '.$values['cs_no'].' already exists, but '.implode(', ', $conflicts).' does not match the existing vehicle. Correct the workbook before importing; the existing vehicle will not be overwritten.'
            : null;
    }

    /** Explicit imported regions cannot move a vehicle outside an area's accounts. */
    private function scopeError(array $values, ?User $user): ?string
    {
        if (! $user) {
            return null;
        }
        if ($user->isLTOStaff() || $user->isLTOSupervisor()) {
            $accessible = $user->accessibleAreas();
            if ($accessible === []) {
                return 'Your account must have a valid assigned area before you can import vehicle records.';
            }

            $recordArea = filled($values['region'] ?? null) ? RfpRates::canonicalArea((string) $values['region']) : null;

            return ($recordArea !== null && in_array($recordArea, $accessible, true))
                ? null : 'AREA REGION must match your assigned area: '.implode(', ', $accessible).'.';
        }
        if ($user->isDealers()
            && $user->region && ($values['region'] ?? null) !== RfpRates::canonicalArea($user->region)) {
            return 'REGION must match your assigned region: '.RfpRates::canonicalArea($user->region).'.';
        }
        if ($user->isDealers() && $user->branch
            && ! VehicleBranches::same($values['branch'] ?? null, $user->branch)) {
            return 'BRANCH must match the branch assigned to your account.';
        }

        return null;
    }

    private function isOutsideRegionalScope(LtoRecord $record, ?User $user): bool
    {
        if (! $user || (! $user->isLTOStaff() && ! $user->isLTOSupervisor())) {
            return false;
        }

        $accessible = $user->accessibleAreas();
        if ($accessible === []) {
            return true;
        }

        $recordArea = filled($record->region) ? RfpRates::canonicalArea((string) $record->region) : null;

        return $recordArea === null || ! in_array($recordArea, $accessible, true);
    }

    private function existingAccessError(LtoRecord $record, ?User $user): ?string
    {
        if (($user?->isLTOStaff() || $user?->isLTOSupervisor())
            && ! app(LtoRequestWorkflow::class)->visibleRecords($user)->whereKey($record->id)->exists()) {
            return 'This CS No. is already in use and is not available to your account.';
        }

        return null;
    }

    /** Revalidate the entire reviewed upload before saving any entry. */
    public function persist(array $preview, User $user, Builder $visibleRecords, array $statuses = [], array $documents = [], bool $allowMissingDocuments = false, bool $skipDuplicates = false, array $physicalPlates = [], bool $skipUnmatched = false): array
    {
        $rows = $preview['rows'] ?? [];
        if (! empty($preview['rejected']) || ! empty($preview['errors'])) {
            throw ValidationException::withMessages(['file' => [...($preview['errors'] ?? []), 'Import failed. Correct every rejected entry in the workbook and upload it again. No rows were saved.']]);
        }
        if (count($rows) === 0) {
            throw ValidationException::withMessages(['file' => 'Upload at least 1 vehicle entry.']);
        }
        $errors = [];
        $rules = $this->importRules();
        $identities = [];
        $duplicateRows = collect($preview['warnings'] ?? [])->filter(fn ($warning) => ! empty($warning['duplicate_prompt']))->pluck('row')->all();
        $skippedRows = [];
        $unmatchedSkippedRows = [];
        $unmatchedCsNos = [];
        $catalog = app(VehicleFeeCatalog::class);
        $rowCsNos = [];
        $rowBrands = [];
        foreach ($rows as $rowItem) {
            $cs = VehicleFields::normalizeCsNo($rowItem['values']['cs_no'] ?? null);
            if ($cs !== null && $cs !== '') {
                $rowCsNos[] = $cs;
            }
            $b = $rowItem['values']['brand'] ?? null;
            if (is_string($b) && $b !== '') {
                $rowBrands[$b] = true;
            }
        }
        $existingByCsNo = $this->findExistingRecordsByCsNos($rowCsNos, withRelations: false);
        if ($rowBrands !== []) {
            $catalog->preloadBrands(array_keys($rowBrands));
        }
        foreach ($rows as &$row) {
            if (array_diff_key(VehicleFields::yanaDefinitions(), $row['values'])) {
                $errors['rows.'.$row['row']] = 'The reviewed entry is missing YANA vehicle columns. Upload the YANA released report again.';
            }
            $row['values'] = array_intersect_key($row['values'], VehicleFields::yanaDefinitions());
            $row['values'] = [...$row['values'], ...VehicleFields::yanaLocation($row['values']), 'yana_status' => 'For Request'];
            $row['values']['outstanding_balance'] = $this->balance($row['values']['outstanding_balance'] ?? null);
            $rawCsNo = (string) ($row['values']['cs_no'] ?? '');
            if (self::csNoHasSpace($rawCsNo)) {
                $errors['rows.'.$row['row']] = 'Worksheet row '.$row['row'].': CS No. contains spaces. Remove all spaces in CS No. in the Excel file and upload again.';
            } elseif (trim($rawCsNo) !== '' && ! VehicleFields::csNoIsAlphanumeric(trim($rawCsNo))) {
                $errors['rows.'.$row['row']] = 'Worksheet row '.$row['row'].': CS No. must be alphanumeric (letters and numbers only, no spaces or special characters).';
            }
            $row['values']['cs_no'] = VehicleFields::normalizeCsNo($rawCsNo);
            $identity = (string) ($row['values']['cs_no'] ?? '');
            if ($identity !== '' && isset($identities[$identity])) {
                $errors['rows.'.$row['row']] = 'Each importing entry must have a different CS NO.';
            }
            $identities[$identity] = true;
            $validator = Validator::make($row['values'], $rules, [
                'cs_no.regex' => 'CS No. must be alphanumeric (letters and numbers only, no spaces or special characters).',
            ]);
            if ($validator->fails()) {
                $errors['rows.'.$row['row']] = 'Worksheet row '.$row['row'].': '.implode(' ', $validator->errors()->all());
            } else {
                // Reviewed manifests may contain only vehicle fields, never ownership or workflow controls.
                $row['values'] = $validator->validated();
                $row['values']['cs_no'] = VehicleFields::normalizeCsNo($row['values']['cs_no'] ?? null);
                $row['values']['transmittal_type'] = (float) $row['values']['outstanding_balance'] > 0 ? 'Financing' : 'Cash';
            }
            if ($scopeError = $this->scopeError($row['values'], $user)) {
                $errors['rows.'.$row['row']] = 'Worksheet row '.$row['row'].': '.$scopeError;
            }
            $existing = $identity !== '' ? ($existingByCsNo[$identity] ?? null) : null;
            if ($skipDuplicates && ! isset($errors['rows.'.$row['row']]) && ($existing || in_array($row['row'], $duplicateRows, true))) {
                $skippedRows[$row['row']] = true;

                continue;
            }
            if ($locationErrors = $this->presetErrors($row['values'], checkModelVariant: false)) {
                $errors['rows.'.$row['row']] = 'Worksheet row '.$row['row'].': '.implode(' ', $locationErrors);
            }
            // Strict variant check against Fees (LTO FEES) right before saving
            if (! isset($errors['rows.'.$row['row']]) && filled($row['values']['brand'] ?? null) && filled($row['values']['model'] ?? null)) {
                $analysis = $catalog->analyzeForImport($row['values']['brand'], $row['values']['model'], $row['values']['region'] ?? null, $row['values']['bu'] ?? null);
                if (! $analysis['reference']) {
                    if ($skipUnmatched) {
                        $skippedRows[$row['row']] = true;
                        $unmatchedSkippedRows[$row['row']] = true;
                        if ($identity !== '') {
                            $unmatchedCsNos[] = $identity;
                        }

                        continue;
                    }
                    $errors['rows.'.$row['row']] = 'Worksheet row '.$row['row'].' ("'.trim((string) $row['values']['model']).'"): '.$this->unmatchedVariantMessage($row['values']['brand'], $row['values']['model'], $analysis);
                }
            }
            if ($existing && ($accessError = $this->existingAccessError($existing, $user))) {
                $errors['rows.'.$row['row']] = 'Worksheet row '.$row['row'].': '.$accessError;
            }
            if ($existing && ! isset($errors['rows.'.$row['row']])
                && ($existingError = $this->identityError($existing, $row['values']))) {
                $errors['rows.'.$row['row']] = 'Worksheet row '.$row['row'].': '.$existingError;
            }
        }
        unset($row);
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        $rows = array_values(array_filter($rows, fn ($row) => ! isset($skippedRows[$row['row']])));
        if ($rows === [] && $unmatchedSkippedRows !== []) {
            throw ValidationException::withMessages([
                'file' => 'No matching vehicles can be uploaded because none of the variants exist in Fees (LTO FEES). Please fix the unmatched vehicle(s) in your file or add the variant(s) in Fees (LTO FEES) before uploading again.',
            ]);
        }

        $unmatchedSkipped = count($unmatchedSkippedRows);
        try {
            return DB::transaction(function () use ($rows, $preview, $user, $visibleRecords, $skipDuplicates, $skippedRows, $unmatchedSkipped, $unmatchedCsNos) {
                $imported = 0;
                $skipped = ($preview['skipped'] ?? 0) + count($skippedRows);
                $duplicatePrompts = [];
                foreach ($rows as $row) {
                    $values = $row['values'];
                    $identity = strtoupper(trim($values['cs_no']));
                    // Never trust a caller-provided query to grant a regional staff or supervisor account broader access.
                    $scopedRecords = ($user->isLTOStaff() || $user->isLTOSupervisor())
                        ? app(LtoRequestWorkflow::class)->visibleRecords($user)
                        : clone $visibleRecords;
                    $anyExisting = LtoRecord::whereRaw('UPPER(TRIM(cs_no)) = ?', [$identity])->lockForUpdate()->first();
                    if ($skipDuplicates && $anyExisting) {
                        $skipped++;

                        continue;
                    }
                    if ($anyExisting && ($accessError = $this->existingAccessError($anyExisting, $user))) {
                        throw ValidationException::withMessages(['rows.'.$row['row'] => $accessError]);
                    }
                    $existing = $anyExisting ? $scopedRecords->whereKey($anyExisting->id)->first() : null;
                    // Never update an existing vehicle outside this user's visible records.
                    if (! $existing && $anyExisting) {
                        $existingArea = $anyExisting->region ?: ($anyExisting->branch ?: 'another');
                        $duplicatePrompts[] = "Vehicle with CS No. {$values['cs_no']} already exists in {$existingArea} area.";
                        $skipped++;

                        continue;
                    }
                    if ($existing && ($existingError = $this->identityError($existing, $values))) {
                        throw ValidationException::withMessages(['rows.'.$row['row'] => $existingError]);
                    }
                    if ($existing) {
                        // Reimporting vehicle details never changes an existing registration workflow.
                        unset($values['yana_status']);
                        $existing->update([...$values, 'updated_by' => $user->id]);
                        if (! $existing->hasOngoingRegistrationRfp()) {
                            $fees = RfpRates::feeBreakdownFor($existing, LtoRequestWorkflow::REGISTRATION);
                            $existing->update(array_intersect_key($fees, array_flip(RfpRates::FEE_FIELDS)));
                        }
                    } else {
                        LtoRecord::create([...VehicleRecordDefaults::forNew($values, $user), ...$values]);
                    }
                    $imported++;
                }

                return compact('imported', 'skipped', 'duplicatePrompts', 'unmatchedSkipped', 'unmatchedCsNos');
            });
        } catch (\Throwable $exception) {
            if ($exception instanceof ValidationException) {
                throw $exception;
            }
            report($exception);

            throw ValidationException::withMessages(['file' => 'The import could not be saved. No changes were saved. Please try again.']);
        }
    }

    private function read(UploadedFile $file): array
    {
        $reader = new Xlsx;
        if (strtolower($file->getClientOriginalExtension()) !== 'xlsx' || ! $reader->canRead($file->getRealPath())) {
            throw ValidationException::withMessages(['file' => 'Upload a valid Excel (.xlsx) workbook.']);
        }
        $infoList = $reader->listWorksheetInfo($file->getRealPath());
        $visibleNames = array_column(array_filter($infoList, fn ($info) => ($info['sheetState'] ?? 'visible') === 'visible'), 'worksheetName');
        if ($visibleNames === []) {
            throw ValidationException::withMessages(['file' => 'The workbook must contain a visible YANA released report sheet.']);
        }
        // Dynamics includes a very hidden metadata sheet; it is never imported.
        $reader->setLoadSheetsOnly($visibleNames);
        $reader->setReadFilter(new class implements IReadFilter
        {
            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                return $row <= 30 && Coordinate::columnIndexFromString($columnAddress) <= 100;
            }
        });
        $headers = $reader->load($file->getRealPath());
        $matches = [];
        try {
            foreach ($headers->getWorksheetIterator() as $sheet) {
                foreach ($sheet->rangeToArray('A1:CV30') as $row) {
                    if (count(VehicleFields::headingMap($row)) === 12) {
                        $matches[] = $sheet->getTitle();
                        break;
                    }
                }
            }
        } finally {
            $headers->disconnectWorksheets();
        }
        if (count($matches) !== 1) {
            throw ValidationException::withMessages(['file' => count($matches) > 1
                ? 'The workbook contains more than one YANA vehicle sheet. Upload one report at a time.'
                : 'No YANA released report was found. Include the twelve vehicle columns, including BU, Site, Description (BU) (Business Unit), and Outstanding Balance.']);
        }
        $sheetName = $matches[0];
        foreach ($infoList as $info) {
            if ($info['worksheetName'] === $sheetName && ($info['totalRows'] > 100000 || $info['totalColumns'] > 100)) {
                throw ValidationException::withMessages(['file' => 'The vehicle sheet must contain no more than 100,000 rows and 100 columns. Split larger sheets before importing.']);
            }
        }
        $reader->setLoadSheetsOnly($sheetName);
        $reader->setReadEmptyCells(false);
        // Legacy workbook sheets contain extensive formatting; load only useful cells.
        $reader->setReadFilter(new class implements IReadFilter
        {
            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                return $row <= 100000 && Coordinate::columnIndexFromString($columnAddress) <= 100;
            }
        });
        $book = $reader->load($file->getRealPath());
        try {
            $sheet = $book->getSheetByName($sheetName) ?? $book->getSheet(0);
            $lastColumn = min(100, Coordinate::columnIndexFromString($sheet->getHighestDataColumn()));
            $lastRow = min(100000, $sheet->getHighestDataRow());
            $cellCollection = $sheet->getCellCollection();
            $columnLetters = [];
            for ($column = 1; $column <= $lastColumn; $column++) {
                $columnLetters[$column] = Coordinate::stringFromColumnIndex($column);
            }
            $rows = [];
            for ($row = 1; $row <= $lastRow; $row++) {
                $values = [];
                $releaseDateCol = $map['release_date'] ?? null;
                $balanceCol = $map['outstanding_balance'] ?? null;
                for ($column = 1; $column <= $lastColumn; $column++) {
                    $coordinate = $columnLetters[$column].$row;
                    if (! $cellCollection->has($coordinate)) {
                        $values[] = '';

                        continue;
                    }
                    $cell = $cellCollection->get($coordinate);
                    $colIdx = $column - 1;
                    // Keep serial dates raw, but respect numeric masks on identifiers.
                    $useRawValue = ($balanceCol !== null && $balanceCol === $colIdx)
                        || (($releaseDateCol === null || $releaseDateCol === $colIdx) && Date::isDateTime($cell));
                    $values[] = $useRawValue ? $cell->getCalculatedValue() : $cell->getFormattedValue();
                }
                $rows[] = $values;
                if (! isset($map) && count($candidate = VehicleFields::headingMap($values)) === 12) {
                    $map = $candidate;
                }
            }

            return [$rows, $book->getExcelCalendar()];
        } finally {
            $book->disconnectWorksheets();
        }
    }

    private function balance(mixed $value): string
    {
        if ($value === null || trim((string) $value) === '') {
            return '0.00';
        }
        $value = preg_replace('/^(?:PHP|₱)\s*/iu', '', trim((string) $value));
        // Commas must be thousands separators, never a replacement decimal mark.
        if (preg_match('/^\d{1,3}(?:,\d{3})+(?:\.\d+)?$/', $value)) {
            $value = str_replace(',', '', $value);
        }

        return $value;
    }

    private function date(?string $value, int $dateSystem): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_numeric($value)) {
            $previous = Date::getExcelCalendar();
            try {
                Date::setExcelCalendar($dateSystem);

                return Date::excelToDateTimeObject((float) $value)->format('Y-m-d');
            } finally {
                Date::setExcelCalendar($previous);
            }
        }

        $date = CarbonImmutable::parse($value);
        $errors = CarbonImmutable::getLastErrors();
        if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            throw new \InvalidArgumentException('Invalid release date.');
        }

        return $date->format('Y-m-d');
    }
}
