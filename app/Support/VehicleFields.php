<?php

namespace App\Support;

use App\Models\AreaTransferRequest;
use App\Models\LtoRecord;
use App\Models\LtoReferenceOption;
use App\Models\User;
use App\Rules\UppercaseCustomerName;
use App\Services\LtoRequestWorkflow;
use Illuminate\Validation\Rule;

/** Vehicle fields retained by GLS from the YANA released report. */
class VehicleFields
{
    public const AREA_BRANCHES = [
        'NCR',
        'SOUTH LUZON',
        'NORTH LUZON',
        'PALAWAN',
        'NEGROS',
        'ISABELA',
        'CAGAYAN DE ORO',
        'DAVAO',
        'CEBU',
        'CAMARINES SUR',
    ];

    public static function definitions(): array
    {
        return [
            'branch' => ['label' => 'BRANCH', 'type' => 'text'],
            'region' => ['label' => 'AREA REGION', 'type' => 'select', 'options' => self::areaBranches()],
            'model' => ['label' => 'MODEL', 'type' => 'text'],
            'color' => ['label' => 'COLOR', 'type' => 'text'],
            'release_date' => ['label' => 'RELEASE DATE', 'type' => 'date'],
            'cs_no' => ['label' => 'CS NO', 'type' => 'text'],
            'engine_no' => ['label' => 'ENGINE NO', 'type' => 'text'],
            'chassis_no' => ['label' => 'CHASIS NO', 'type' => 'text'],
            'customer' => ['label' => 'CUSTOMER NAME', 'type' => 'text'],
            'yana_status' => ['label' => 'STATUS', 'type' => 'select', 'options' => ['For Request', 'Registered']],
            'mv_file_no' => ['label' => 'MV FILE / FILE NO', 'type' => 'text'],
            'plate_assignment' => ['label' => 'PLATE NUMBER', 'type' => 'text'],
            'address' => ['label' => 'ADDRESS', 'type' => 'textarea'],
            'bu' => ['label' => 'BU', 'type' => 'text'],
            'site' => ['label' => 'SITE', 'type' => 'text'],
            'financing_company' => ['label' => 'FINANCING COMPANY', 'type' => 'text'],
            'business_unit' => ['label' => 'BUSINESS UNIT', 'type' => 'text'],
            'outstanding_balance' => ['label' => 'OUTSTANDING BALANCE', 'type' => 'number'],
        ];
    }

    /** Keep the plate number beside the branch and brand in the LTO table. */
    public static function tableDefinitions(): array
    {
        $definitions = self::definitions() + VehicleOtherRequestDetails::TABLE_COLUMNS;
        $definitions['region']['label'] = 'AREA';
        $definitions['branch']['label'] = 'BRANCH / BRAND';
        $definitions['chassis_no']['label'] = 'CHASSIS NO';

        return array_replace(array_flip([
            'customer', 'cs_no', 'model', 'color', 'branch', 'plate_assignment',
            VehicleOtherRequestDetails::BUCKET_PLATE_ENDING,
            VehicleOtherRequestDetails::BUCKET_SPECIAL_PLATE,
            VehicleOtherRequestDetails::BUCKET_BALANCE_PLATE,
            VehicleOtherRequestDetails::BUCKET_PENALTY,
            'region',
            'release_date', 'engine_no', 'chassis_no', 'mv_file_no', 'address', 'yana_status',
        ]), $definitions);
    }

    public static function orderedTableDefinitions(array $order = []): array
    {
        $definitions = self::tableDefinitions();
        $ordered = [];
        foreach ($order as $field) {
            if (is_string($field) && isset($definitions[$field])) {
                $ordered[$field] = $definitions[$field];
            }
        }

        return $ordered + $definitions;
    }

    public static function areaBranches(): array
    {
        return self::AREA_BRANCHES;
    }

    public static function headers(): array
    {
        return array_column(self::yanaDefinitions(), 'label');
    }

    /** Transmittal type and report metadata never form part of an upload/export. */
    public static function yanaDefinitions(): array
    {
        return [
            'bu' => ['label' => 'BU', 'type' => 'text'],
            'site' => ['label' => 'Site', 'type' => 'text'],
            'release_date' => ['label' => 'Delivery Date', 'type' => 'date'],
            'model' => ['label' => 'Product Description', 'type' => 'text'],
            'color' => ['label' => 'Exterior Color', 'type' => 'text'],
            'cs_no' => ['label' => 'CS Number', 'type' => 'text'],
            'engine_no' => ['label' => 'Engine No.', 'type' => 'text'],
            'chassis_no' => ['label' => 'Chassis No.', 'type' => 'text'],
            'financing_company' => ['label' => 'Financing Company', 'type' => 'text'],
            'customer' => ['label' => 'Customer Name', 'type' => 'text'],
            'business_unit' => ['label' => 'Description (BU) (Business Unit)', 'type' => 'text'],
            'outstanding_balance' => ['label' => 'Outstanding Balance', 'type' => 'number'],
        ];
    }

    /** Derive operational ownership using the dealership's YANA description. */
    public static function yanaLocation(array $values): array
    {
        foreach (['business_unit', 'site', 'branch'] as $field) {
            $candidate = $values[$field] ?? null;
            $entry = VehicleBranches::find($candidate);
            if (! $entry && is_string($candidate)) {
                $candidate = trim($candidate);
                if ($field === 'site' && ! empty($values['bu'])) {
                    $candidate = preg_replace('/^'.preg_quote(trim((string) $values['bu']), '/').'\s*[- ]\s*/i', '', $candidate);
                }
                $entry = VehicleBranches::find(preg_replace('/[- ](?:VEHICLES?|SALES)$/i', '', $candidate));
            }
            if ($entry) {
                return ['branch' => self::normalizeBranch($entry['branch']), 'region' => $entry['region'], 'brand' => $entry['brand']];
            }
        }

        return ['branch' => null, 'region' => null, 'brand' => null];
    }

    public static function isDealerUser(?User $user): bool
    {
        return (bool) ($user && ($user->isDealers() || $user->isDealerGM() || $user->isDealerPortalViewer()));
    }

    public static function exportDefinitions(?User $user = null): array
    {
        $base = self::yanaDefinitions();
        $isCnc = (bool) $user?->isCNC();

        $documentFields = $isCnc ? [
            'official_receipt' => ['label' => 'Official Receipt', 'type' => 'text'],
            'certificate_of_registration_copy' => ['label' => 'Certificate of Registration Copy', 'type' => 'text'],
            'certificate_of_registration_original' => ['label' => 'Certificate of Registration Original', 'type' => 'text'],
        ] : [
            'official_receipt' => ['label' => 'Official Receipt', 'type' => 'text'],
            'certificate_of_registration_copy' => ['label' => 'Certificate of Registration Copy', 'type' => 'text'],
            'certificate_of_registration_original' => ['label' => 'Certificate of Registration Original', 'type' => 'text'],
            'physical_plate' => ['label' => 'Physical Plate', 'type' => 'text'],
        ];

        $ordered = [];
        foreach ($base as $key => $definition) {
            $ordered[$key] = $definition;
            if ($key === 'chassis_no') {
                foreach ($documentFields as $docKey => $docDef) {
                    $ordered[$docKey] = $docDef;
                }
            }
        }

        return $ordered;
    }

    /** The current workflow is independent of the status supplied on upload. */
    public static function exportRegistrationStatus(LtoRecord $record): string
    {
        if ($record->rfp_transfer_pending || in_array(strtoupper(trim((string) $record->transfer_status)), [
            strtoupper(AreaTransferRequest::STATUS_AWAITING_APPROVAL),
            strtoupper(AreaTransferRequest::STATUS_REJECTED),
        ], true)) {
            return 'Registration Transfer';
        }

        $displayRecord = $record;
        if ($record->rfp_status === null) {
            $displayRecord = clone $record;
            app(LtoRequestWorkflow::class)->annotate(collect([$displayRecord]));
        }
        $status = strtoupper(trim((string) $displayRecord->rfp_status));
        if (in_array($status, ['FOR SHORT PAYMENT', 'SHORT PAYMENT REQUESTED'], true)) {
            return 'RFP Short Registration';
        }
        $handoffStatus = app(LtoRequestWorkflow::class)->vehicleDisplayStatus($displayRecord);
        if (in_array($handoffStatus, ['Partially Registered', 'Transmitted'], true)
            || LtoRequestWorkflow::isPendingTransmittalStatus($handoffStatus)) {
            return $handoffStatus;
        }

        if ($record->wasImportedClosed() && ! $record->registrationRequirementsComplete()) {
            return 'On Going Registration';
        }

        return match ($status) {
            'ON GOING', 'ONGOING', 'FUNDS REQUESTED', 'UNDER REGISTRATION', 'PROCESSING', 'FOR APPROVAL', 'APPROVED', 'PAID', 'TO BE VERIFIED' => 'On Going Registration',
            'CLOSED', 'FINISHED', 'COMPLETED', 'REGISTERED' => $record->registrationRequirementsComplete()
                ? (app(LtoRequestWorkflow::class)->vehicleDisplayStatus($displayRecord) === 'COMPLETED' ? 'Completed' : 'Registered')
                : 'On Going Registration',
            default => 'RFP Registration',
        };
    }

    public static function exportDocumentStatuses(LtoRecord $record, ?User $user = null): array
    {
        if ($user?->isDealers()) {
            $saved = $record->dealerReceiptSaved();

            return [
                'or' => $saved && $record->dealer_received_or_at !== null ? 'Yes' : 'No',
                'cr' => $saved && $record->dealer_received_cr_at !== null ? 'Yes' : 'No',
                'cr_copy' => $record->hasCertificateOfRegistration() ? 'Yes' : 'No',
                'cr_original' => $record->hasOriginalCrConfirmed() ? 'Yes' : 'No',
                'physical_plate' => $saved && $record->dealer_received_plate_at !== null ? 'Yes' : 'No',
            ];
        }

        return [
            'or' => $record->hasOfficialReceipt() ? 'Yes' : 'No',
            'cr' => $record->hasCertificateOfRegistration() ? 'Yes' : 'No',
            'cr_copy' => $record->hasCertificateOfRegistration() ? 'Yes' : 'No',
            'cr_original' => $record->hasOriginalCrConfirmed() ? 'Yes' : 'No',
            'physical_plate' => $record->hasPhysicalPlateConfirmed() ? 'Yes' : 'No',
        ];
    }

    public static function exportRow(LtoRecord $record, ?User $user = null): array
    {
        return array_map(function (string $field) use ($record) {
            if ($field === 'cs_no') {
                return filled($record->cs_no) ? mb_strtoupper(trim((string) $record->cs_no), 'UTF-8') : $record->cs_no;
            }
            if ($field === 'release_date') {
                return $record->release_date?->format('Y-m-d');
            }
            if ($field === 'business_unit') {
                return $record->business_unit ?: $record->branch;
            }
            if ($field === 'outstanding_balance') {
                return $record->outstanding_balance ?? '0.00';
            }

            return match ($field) {
                'official_receipt' => $record->hasOfficialReceipt() ? 'YES' : 'NO',
                'certificate_of_registration_copy' => $record->hasCertificateOfRegistration() ? 'YES' : 'NO',
                'certificate_of_registration_original' => $record->hasOriginalCrConfirmed() ? 'YES' : 'NO',
                'physical_plate' => $record->hasPhysicalPlateConfirmed() ? 'YES' : 'NO',
                default => $record->{$field},
            };
        }, array_keys(self::exportDefinitions($user)));
    }

    public static function rules(?array $supportedBrands = null): array
    {
        $supportedBrands ??= LtoReferenceOption::optionsFor('brand')->all();

        return [
            'branch' => ['bail', 'required', 'string', 'max:255', function (string $attribute, mixed $value, \Closure $fail) use ($supportedBrands) {
                if (self::branchBrands($value, $supportedBrands) === []) {
                    $fail('BRANCH must use BRAND + AREA, for example HYUNDAI MAKATI or HONDA CAINTA.');
                }
            }],
            'region' => ['bail', 'required', 'string', Rule::in(self::areaBranches())],
            'model' => 'required|string|max:255',
            'color' => 'nullable|string|max:255',
            'release_date' => 'nullable|date_format:Y-m-d',
            'cs_no' => ['bail', 'required', 'string', 'max:255', 'regex:/^[A-Za-z0-9]+$/'],
            'engine_no' => 'nullable|string|max:255',
            'chassis_no' => 'nullable|string|max:255',
            'customer' => ['bail', 'required', 'string', 'max:255', new UppercaseCustomerName],
            'yana_status' => ['sometimes', 'required', Rule::in(self::statuses())],
            'mv_file_no' => 'nullable|string|max:255',
            'plate_assignment' => 'nullable|string|max:255',
            'address' => 'nullable|string|max:1000',
            'bu' => 'nullable|string|max:255',
            'site' => 'nullable|string|max:255',
            'financing_company' => 'nullable|string|max:255',
            'business_unit' => 'nullable|string|max:255',
            'outstanding_balance' => 'nullable|numeric|min:0|max:9999999999999.99',
        ];
    }

    public static function normalizeCsNo(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $csNo = mb_strtoupper(trim((string) $value), 'UTF-8');

        return $csNo === '' ? null : $csNo;
    }

    public static function csNoIsAlphanumeric(?string $value): bool
    {
        return $value !== null && $value !== '' && preg_match('/^[A-Za-z0-9]+$/', $value) === 1;
    }

    public static function normalizeBranch(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $branch = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string) $value) ?? ''));
        $branch = preg_replace('/\s*\/\s*/u', '/', $branch) ?? $branch;
        $branch = preg_replace('/\s*&\s*/u', ' & ', $branch) ?? $branch;

        return $branch === '' ? null : $branch;
    }

    public static function normalizeRegion(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $region = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string) $value) ?? ''));

        return $region === '' ? null : $region;
    }

    /** Recognize a brand prefix followed by a locality, including shared branches. */
    public static function branchBrands(mixed $value, ?array $supportedBrands = null): array
    {
        $branch = self::normalizeBranch($value);
        if ($branch === null) {
            return [];
        }

        static $patternCache = [];
        $cacheKey = $supportedBrands === null ? '__default__' : implode("\0", $supportedBrands);
        if (! isset($patternCache[$cacheKey])) {
            $brands = [];
            foreach ([...VehicleBrands::OPTIONS, ...array_keys(VehicleBrands::DEFAULT_MODELS), ...($supportedBrands ?? [])] as $brand) {
                $brands = [...$brands, ...VehicleBrands::splitIndependent($brand)];
            }
            $brands = array_unique($brands);
            usort($brands, fn (string $left, string $right) => strlen($right) <=> strlen($left));
            $brandPattern = implode('|', array_map(fn (string $brand) => preg_quote($brand, '~'), $brands));
            $patternCache[$cacheKey] = '~^((?:'.$brandPattern.')(?:/(?:'.$brandPattern.'))*) ([\p{L}\p{N}][\p{L}\p{N} .\x{2019}\'()&/-]*)$~u';
        }

        if (! preg_match($patternCache[$cacheKey], $branch, $matches)
            || ! preg_match('/\p{L}/u', $matches[2])) {
            return [];
        }

        return array_values(array_unique(explode('/', $matches[1])));
    }

    public static function statuses(): array
    {
        return ['For Request', 'Completed', 'Registered', 'Closed'];
    }

    public static function normalizeStatus(mixed $status): ?string
    {
        if (! is_scalar($status)) {
            return null;
        }

        $normalized = trim(preg_replace('/\s+/u', ' ', (string) $status) ?? '');
        if (in_array(strtolower($normalized), ['closed', 'completed', 'registered'], true)) {
            return 'Registered';
        }
        if (strcasecmp('For Request', $normalized) === 0) {
            return 'For Request';
        }

        foreach (self::statuses() as $allowed) {
            if (strcasecmp($allowed, $normalized) === 0) {
                return $allowed;
            }
        }

        return null;
    }

    public static function row(LtoRecord $record): array
    {
        $values = $record->only(array_keys(self::definitions()));
        $values['release_date'] = $record->release_date?->format('Y-m-d');

        return array_values($values);
    }

    public static function normalizeHeading(mixed $heading): string
    {
        return strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $heading));
    }

    /** Accept YANA friendly headings and the full Dynamics released-report names. */
    public static function headingMap(array $headings): array
    {
        $aliases = [
            'bu' => 'bu', 'site' => 'site',
            'productdescription' => 'model', 'descriptionproductproduct' => 'model',
            'exteriorcolor' => 'color', 'exteriorcolornvsalesordernonvsalesorder' => 'color',
            'deliverydate' => 'release_date', 'nvsodatecompletednvsalesordernonvsalesorder' => 'release_date',
            'csno' => 'cs_no', 'csnumber' => 'cs_no',
            'csnostocknumberinventorynewvehicle' => 'cs_no',
            'engineno' => 'engine_no', 'enginenumber' => 'engine_no',
            'enginenostocknumberinventorynewvehicle' => 'engine_no',
            'chassisno' => 'chassis_no', 'chassisnumber' => 'chassis_no', 'chasisno' => 'chassis_no',
            'chassisnostocknumberinventorynewvehicle' => 'chassis_no',
            'customername' => 'customer', 'customer' => 'customer',
            'devilertocustomer' => 'customer', 'delivertocustomer' => 'customer', 'deliverytocustomer' => 'customer',
            'financingcompany' => 'financing_company', 'financingcompanynvsalesordernonvsalesorder' => 'financing_company',
            'descriptionbubusinessunit' => 'business_unit', 'descriptionbubusinessunitbusinessunit' => 'business_unit',
            'businessunit' => 'business_unit', 'descriptionbu' => 'business_unit',
            'outstandingbalance' => 'outstanding_balance', 'outstandingfinancingamount' => 'outstanding_balance',
            'outstandingfinancingamountnvsalesordernonvsalesorder' => 'outstanding_balance',
        ];
        $map = [];
        foreach ($headings as $index => $heading) {
            $normalized = self::normalizeHeading($heading);
            if ($normalized === '') {
                continue;
            }
            if (isset($aliases[$normalized])) {
                $map[$aliases[$normalized]] = $index;
            }
        }

        return $map;
    }
}
