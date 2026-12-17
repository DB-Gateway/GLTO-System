<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CustomerTransmittal extends Model
{
    public const STATUS_PENDING = 'Pending';

    public const STATUS_TRANSMITTED = 'Transmitted';

    public const TYPE_CASH = 'cash';

    public const TYPE_FINANCING = 'financing';

    public const TYPE_PHYSICAL_PLATE = 'physical_plate';

    public const TYPE_ORIGINAL_CR = 'original_cr';

    public const TYPE_OR_CR = 'or_cr';

    public const TYPE_TRANSFERRED = 'transferred';

    public const DOCUMENT_LABELS = [
        'or' => 'OR',
        'cr_copy' => 'CR Copy',
        'original_cr' => 'Original CR',
        'physical_plate' => 'Physical Plate',
    ];

    public const TYPES = [
        self::TYPE_CASH => 'Dealer',
        self::TYPE_FINANCING => 'CNC',
        self::TYPE_OR_CR => 'OR/CR',
        self::TYPE_PHYSICAL_PLATE => 'TRANSMITTAL - Physical Plate',
        self::TYPE_ORIGINAL_CR => 'Original CR',
        self::TYPE_TRANSFERRED => 'Other LTO Dept.',
    ];

    protected $fillable = [
        'type', 'status', 'prepared_by', 'prepared_by_name', 'received_by', 'records_count', 'vehicles', 'document_plan',
        'disk', 'path', 'original_name', 'mime_type', 'size', 'uploaded_by', 'transmitted_at',
        'bank_receipt_disk', 'bank_receipt_path', 'bank_receipt_original_name', 'bank_receipt_mime_type',
        'bank_receipt_size', 'bank_receipt_uploaded_by', 'bank_receipt_uploaded_at',
    ];

    protected function casts(): array
    {
        return [
            'vehicles' => 'array',
            'document_plan' => 'array',
            'records_count' => 'integer',
            'size' => 'integer',
            'transmitted_at' => 'datetime',
            'bank_receipt_size' => 'integer',
            'bank_receipt_uploaded_at' => 'datetime',
        ];
    }

    public function records(): HasMany
    {
        return $this->hasMany(LtoRecord::class, 'customer_transmittal_id');
    }

    public function orCrRecords(): HasMany
    {
        return $this->hasMany(LtoRecord::class, 'or_cr_transmittal_id');
    }

    public function plateRecords(): HasMany
    {
        return $this->hasMany(LtoRecord::class, 'physical_plate_transmittal_id');
    }

    public function originalCrRecords(): HasMany
    {
        return $this->hasMany(LtoRecord::class, 'original_cr_transmittal_id');
    }

    public function transferredRecords(): BelongsToMany
    {
        return $this->belongsToMany(
            LtoRecord::class,
            'transferred_transmittal_records',
            'customer_transmittal_id',
            'lto_record_id'
        )->withPivot('area_transfer_request_id');
    }

    public static function recordLinks(): array
    {
        return [
            'records' => 'customer_transmittal_id',
            'orCrRecords' => 'or_cr_transmittal_id',
            'plateRecords' => 'physical_plate_transmittal_id',
            'originalCrRecords' => 'original_cr_transmittal_id',
            'transferredRecords' => 'transferred_transmittal_id',
        ];
    }

    public function recordLink(): string
    {
        return match ($this->type) {
            self::TYPE_OR_CR => 'orCrRecords',
            self::TYPE_PHYSICAL_PLATE => 'plateRecords',
            self::TYPE_ORIGINAL_CR => 'originalCrRecords',
            self::TYPE_TRANSFERRED => 'transferredRecords',
            default => 'records',
        };
    }

    public function linkedRecordsQuery(): HasMany|BelongsToMany|Builder
    {
        if ($this->isMixedFollowUp()) {
            return LtoRecord::query()->where(function (Builder $query) {
                $query->where('lto_records.or_cr_transmittal_id', $this->id)
                    ->orWhere('lto_records.physical_plate_transmittal_id', $this->id)
                    ->orWhere('lto_records.original_cr_transmittal_id', $this->id);
            });
        }

        return $this->{$this->recordLink()}();
    }

    /** @return Collection<int, LtoRecord> */
    public function linkedRecords(): Collection
    {
        if ($this->isMixedFollowUp()) {
            if ($this->relationLoaded('orCrRecords')
                && $this->relationLoaded('plateRecords')
                && $this->relationLoaded('originalCrRecords')) {
                return new Collection(
                    collect()
                        ->merge($this->orCrRecords)
                        ->merge($this->plateRecords)
                        ->merge($this->originalCrRecords)
                        ->unique('id')
                        ->sortBy('id')
                        ->values()
                        ->all()
                );
            }

            return $this->linkedRecordsQuery()->orderBy('lto_records.id')->get();
        }

        return $this->{$this->recordLink()};
    }

    public function uploadBlocker(): ?string
    {
        if ($this->isDocumentScoped()) {
            return null;
        }

        if ($this->isPhysicalPlate() && $this->linkedRecords()->contains(fn (LtoRecord $record) => ! $record->step1TransmittalConfirmed())) {
            return $this->isCncDestination() ? 'CNC must confirm Bank/Company Transmittal for Step 1.' : 'Dealer must save the received items for Step 1.';
        }

        return null;
    }

    public function isIndependentCnc(): bool
    {
        return $this->isDocumentScoped()
            && $this->isCncDestination()
            && $this->includesDocument('original_cr')
            && ! $this->includesDocument('or');
    }

    public function isCash(): bool
    {
        return $this->type === self::TYPE_CASH;
    }

    public function isFinancing(): bool
    {
        return $this->type === self::TYPE_FINANCING;
    }

    public function isPhysicalPlate(): bool
    {
        return $this->type === self::TYPE_PHYSICAL_PLATE;
    }

    public function isOriginalCr(): bool
    {
        return $this->type === self::TYPE_ORIGINAL_CR;
    }

    public function isOrCr(): bool
    {
        return $this->type === self::TYPE_OR_CR;
    }

    public function isTransferred(): bool
    {
        return $this->type === self::TYPE_TRANSFERRED;
    }

    public function isDocumentScoped(): bool
    {
        return $this->document_plan !== null;
    }

    public function isMixedFollowUp(): bool
    {
        return $this->isDocumentScoped() && ! empty($this->document_plan['mixed_follow_up']);
    }

    public function stepNumber(): int
    {
        return (int) ($this->document_plan['step'] ?? ($this->isPhysicalPlate() ? 2 : 1));
    }

    public function includesDocument(string $document): bool
    {
        return in_array($document, $this->document_plan['documents'] ?? [], true);
    }

    /**
     * Resolve the documents on this form that actually apply to a specific vehicle.
     * In a mixed Cash + Financing Dealer form, Original CR only applies to zero-balance (Cash) vehicles.
     *
     * @return array<int, string>
     */
    public function documentsForRecord(LtoRecord $record): array
    {
        $snapshot = $this->vehicleSnapshot($record->id);
        if (isset($snapshot['transmitted_documents']) && is_array($snapshot['transmitted_documents'])) {
            return $snapshot['transmitted_documents'];
        }

        $documents = $this->document_plan['documents'] ?? [];
        if (! $this->isCncDestination() && (float) ($record->outstanding_balance ?? 0) > 0) {
            $documents = array_values(array_diff($documents, ['original_cr']));
        }

        return $documents;
    }

    public function includesDocumentFor(string $document, LtoRecord $record): bool
    {
        return in_array($document, $this->documentsForRecord($record), true);
    }

    /** True when an Other LTO Dept. form covers the given document for this record (including Original CR for CNC on financing vehicles). */
    public function coversTransferredDocument(string $document, LtoRecord $record): bool
    {
        if ($this->includesDocumentFor($document, $record)) {
            return true;
        }

        if ($document === 'original_cr' && $this->isTransferred()) {
            $snapshot = $this->vehicleSnapshot($record->id);

            return filter_var($snapshot['original_cr_for_cnc'] ?? false, FILTER_VALIDATE_BOOLEAN);
        }

        return false;
    }

    public function scopeWithPlannedOriginalCr(Builder $query, bool $signed = false): Builder
    {
        $query->whereJsonContains('customer_transmittals.document_plan->documents', 'original_cr');
        if ($signed) {
            $query->where('customer_transmittals.status', self::STATUS_TRANSMITTED)->whereNotNull('customer_transmittals.transmitted_at')
                ->whereNotNull('customer_transmittals.path')->where('customer_transmittals.path', '!=', '');
        }

        return $query;
    }

    public function typeLabel(): string
    {
        return match ($this->type) {
            self::TYPE_FINANCING => 'Financing',
            self::TYPE_OR_CR => 'OR/CR',
            self::TYPE_PHYSICAL_PLATE => 'Physical Plate',
            self::TYPE_ORIGINAL_CR => 'Original CR',
            self::TYPE_TRANSFERRED => self::TYPES[self::TYPE_TRANSFERRED],
            default => 'Cash',
        };
    }

    public function vehicleHasPhysicalPlate(int $recordId): ?bool
    {
        $vehicle = $this->vehicleSnapshot($recordId);

        if ($this->isDocumentScoped()) {
            if (isset($vehicle['transmitted_documents']) && is_array($vehicle['transmitted_documents'])) {
                return in_array('physical_plate', $vehicle['transmitted_documents'], true);
            }

            return $this->includesDocument('physical_plate');
        }

        return array_key_exists('has_physical_plate', $vehicle)
            ? filter_var($vehicle['has_physical_plate'], FILTER_VALIDATE_BOOLEAN)
            : null;
    }

    public function vehicleSnapshot(int $recordId): array
    {
        foreach ($this->vehicles ?? [] as $vehicle) {
            if (is_array($vehicle) && (int) ($vehicle['id'] ?? 0) === $recordId) {
                return $vehicle;
            }
        }

        return [];
    }

    /** Read current Original CR confirmation and retain the recorded physical plate inclusion. */
    public function formVehicles(): array
    {
        if ($this->isDocumentScoped()) {
            return $this->vehicles ?? [];
        }

        $records = $this->linkedRecords()->keyBy('id');

        return array_map(function (array $vehicle) use ($records): array {
            $record = $records->get((int) ($vehicle['id'] ?? 0));
            if ($record) {
                $vehicle['has_original_cr'] = (bool) $record->has_original_cr;
            }

            return $vehicle;
        }, $this->vehicles ?? []);
    }

    public static function formChecklist(array $vehicle, string $type): array
    {
        if (isset($vehicle['transmitted_documents'])) {
            $documents = $vehicle['transmitted_documents'];

            return [
                'received_or' => in_array('or', $documents, true),
                'received_cr_photocopy' => in_array('cr_copy', $documents, true),
                'received_cr' => in_array('original_cr', $documents, true),
                'received_plate' => in_array('physical_plate', $documents, true),
            ];
        }

        $normalizedType = strtolower(trim($type));

        if ($normalizedType === self::TYPE_FINANCING) {
            return [
                'received_or' => false,
                'received_cr_photocopy' => false,
                'received_cr' => filter_var($vehicle['has_original_cr'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'received_plate' => false,
            ];
        }

        $hasOutstandingBalance = (float) ($vehicle['outstanding_balance'] ?? 0) > 0;
        $hasOriginalCr = filter_var($vehicle['has_original_cr'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return [
            'received_or' => filter_var($vehicle['official_receipt'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'received_cr_photocopy' => array_key_exists('certificate_of_registration', $vehicle)
                ? filter_var($vehicle['certificate_of_registration'], FILTER_VALIDATE_BOOLEAN)
                : false,
            'received_cr' => $hasOutstandingBalance ? false : $hasOriginalCr,
            'received_plate' => filter_var($vehicle['has_physical_plate'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    public static function receivingChecklist(array $vehicle, ?string $destinationType = null): array
    {
        $type = strtolower(trim((string) ($destinationType ?? $vehicle['transmittal_type'] ?? '')));
        $financing = $type === self::TYPE_FINANCING
            || ($type === '' && (float) ($vehicle['outstanding_balance'] ?? 0) > 0);

        return [
            'received_or' => filter_var($vehicle['official_receipt'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'received_cr_photocopy' => array_key_exists('certificate_of_registration', $vehicle)
                ? filter_var($vehicle['certificate_of_registration'], FILTER_VALIDATE_BOOLEAN)
                : true,
            'received_cr' => ! $financing,
            'received_plate' => filter_var($vehicle['has_physical_plate'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /** True when a primary (Cash/Financing) transmittal contains at least one vehicle without a physical plate. */
    public function isPartial(): bool
    {
        if ($this->isTransferred()) {
            return false;
        }

        if ($this->isDocumentScoped()) {
            return $this->stepNumber() === 1 && count($this->document_plan['documents']) < count(self::DOCUMENT_LABELS);
        }

        if ($this->isPhysicalPlate()) {
            return false;
        }

        $hasExplicitPlateFlag = false;
        foreach ($this->vehicles ?? [] as $vehicle) {
            if (is_array($vehicle) && array_key_exists('has_physical_plate', $vehicle)) {
                $hasExplicitPlateFlag = true;
                if (! filter_var($vehicle['has_physical_plate'], FILTER_VALIDATE_BOOLEAN)) {
                    return true;
                }
            }
        }

        if ($hasExplicitPlateFlag) {
            return false;
        }

        if ($this->relationLoaded('records')) {
            return $this->records->contains(function (LtoRecord $record): bool {
                if ($record->customer_transmittal_includes_plate !== null) {
                    return ! (bool) $record->customer_transmittal_includes_plate;
                }

                return ! (bool) $record->has_physical_plate;
            });
        }

        return false;
    }

    public function preparedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'prepared_by');
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function bankReceiptUploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'bank_receipt_uploaded_by');
    }

    public function hasBankReceipt(): bool
    {
        return filled($this->bank_receipt_path) && $this->bank_receipt_uploaded_at !== null;
    }

    public static function headerFor(string $type, bool $isPartial = false, ?string $destinationType = null): string
    {
        $normalized = strtolower(trim($type));
        if ($normalized === self::TYPE_PHYSICAL_PLATE) {
            $target = in_array(strtolower(trim((string) $destinationType)), [self::TYPE_FINANCING, 'cnc', 'c&c'], true) ? 'C&C' : 'Dealer';

            return "Transmittal to {$target}";
        }

        $target = in_array($normalized, [self::TYPE_FINANCING, 'cnc', 'c&c', self::TYPE_ORIGINAL_CR], true) ? 'C&C' : 'Dealer';

        return "Transmittal to {$target}";
    }

    public function header(): string
    {
        if ($this->isTransferred()) {
            return $this->typeLabel().' - '.$this->document_plan['from_area'].' to '.$this->document_plan['to_area'];
        }

        if ($this->isDocumentScoped()) {
            return self::documentHeader($this->document_plan['documents'], $this->destinationType());
        }

        if ($this->isPhysicalPlate()) {
            return self::headerFor($this->type, false, $this->destinationType());
        }

        return self::headerFor($this->type, $this->isPartial());
    }

    public static function documentHeader(array $documents, string $destinationType): string
    {
        $destination = in_array(strtolower(trim($destinationType)), [self::TYPE_FINANCING, 'cnc', 'c&c'], true) ? 'C&C' : 'Dealer';

        return "Transmittal to {$destination}";
    }

    /** Follow-up forms keep the destination selected on the original OR/CR form. */
    public function destinationType(): string
    {
        if ($this->isDocumentScoped()) {
            $planned = $this->document_plan['destination'] ?? null;
            if ($planned === 'cnc') {
                return self::TYPE_FINANCING;
            }
            if ($planned === 'dealer') {
                return self::TYPE_CASH;
            }
            if ($this->isOriginalCr() || $this->isFinancing()) {
                return self::TYPE_FINANCING;
            }

            return self::TYPE_CASH;
        }
        if ($this->isOriginalCr()) {
            return self::TYPE_FINANCING;
        }
        if ($this->isOrCr()) {
            return self::TYPE_CASH;
        }
        if (! $this->isPhysicalPlate()) {
            return $this->type;
        }

        $linkedDestination = $this->linkedRecords()->first()?->customerTransmittal?->type;
        if ($linkedDestination !== null) {
            return $linkedDestination;
        }

        foreach ($this->vehicles ?? [] as $vehicle) {
            if (is_array($vehicle) && str_starts_with(strtoupper((string) ($vehicle['initial_transmittal_ref'] ?? '')), 'CNT-')) {
                return self::TYPE_FINANCING;
            }
        }

        return self::TYPE_CASH;
    }

    public function isCncDestination(): bool
    {
        return $this->destinationType() === self::TYPE_FINANCING;
    }

    public function destinationLabel(): string
    {
        return match (true) {
            $this->isTransferred() => filled($this->document_plan['to_area'] ?? null)
                ? $this->document_plan['to_area'].' LTO'
                : 'Origin LTO',
            $this->isCncDestination() => 'CNC',
            default => 'Dealer',
        };
    }

    public function referencePrefix(): string
    {
        if ($this->isTransferred()) {
            return 'TRT';
        }

        return $this->isCncDestination() ? 'CNT' : 'DLT';
    }

    public function reference(): string
    {
        return $this->referencePrefix().'-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT);
    }

    public static function applyReferenceSearch(Builder $query, string $search): bool
    {
        if (! preg_match('/^(?:(CNT|DLT|TRT|CT)-)?0*(\d+)$/i', trim($search), $match)) {
            return false;
        }

        $prefix = strtoupper($match[1]);
        $id = (int) $match[2];

        $query->orWhere(function (Builder $ref) use ($prefix, $id) {
            $ref->where('customer_transmittals.id', $id);

            if ($prefix === 'TRT') {
                $ref->where('customer_transmittals.type', self::TYPE_TRANSFERRED);
            } elseif ($prefix === 'CNT') {
                $ref->where(function (Builder $cnc) {
                    $cnc->where('customer_transmittals.type', self::TYPE_FINANCING)
                        ->orWhere(fn (Builder $originalCr) => $originalCr
                            ->where('customer_transmittals.type', self::TYPE_ORIGINAL_CR)
                            ->where(fn (Builder $dest) => $dest
                                ->whereNull('customer_transmittals.document_plan')
                                ->orWhereNull('customer_transmittals.document_plan->destination')
                                ->orWhere('customer_transmittals.document_plan->destination', '!=', 'dealer')))
                        ->orWhere(function (Builder $plate) {
                            $plate->where('customer_transmittals.type', self::TYPE_PHYSICAL_PLATE)
                                ->whereNull('customer_transmittals.document_plan')
                                ->whereHas('plateRecords', fn (Builder $records) => $records
                                    ->whereHas('customerTransmittal', fn (Builder $initial) => $initial
                                        ->where($initial->qualifyColumn('type'), self::TYPE_FINANCING)));
                        });
                });
            } elseif ($prefix === 'DLT') {
                $ref->where(function (Builder $dealer) {
                    $dealer->whereIn('customer_transmittals.type', [self::TYPE_CASH, self::TYPE_OR_CR])
                        ->orWhere(fn (Builder $originalCr) => $originalCr
                            ->where('customer_transmittals.type', self::TYPE_ORIGINAL_CR)
                            ->where('customer_transmittals.document_plan->destination', 'dealer'))
                        ->orWhere(function (Builder $plate) {
                            $plate->where('customer_transmittals.type', self::TYPE_PHYSICAL_PLATE)
                                ->where(fn (Builder $destination) => $destination->whereNotNull('customer_transmittals.document_plan')
                                    ->orWhereHas('plateRecords', fn (Builder $records) => $records
                                        ->whereHas('customerTransmittal', fn (Builder $initial) => $initial
                                            ->where($initial->qualifyColumn('type'), '!=', self::TYPE_FINANCING))));
                        });
                });
            }
        });

        return true;
    }

    public function isTransmitted(): bool
    {
        return $this->status === self::STATUS_TRANSMITTED && $this->transmitted_at !== null && filled($this->path);
    }

    /** Overall delivery status, including follow-up physical plate transmittals and Dealer/CNC completion. */
    public function displayStatus(?User $user = null): string
    {
        if (! $this->isTransmitted()) {
            return \App\Services\LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO;
        }

        $records = $this->linkedRecords();
        $records->loadMissing(['customerTransmittal', 'orCrTransmittal', 'physicalPlateTransmittal', 'originalCrTransmittal', 'dealerReceiptDocuments']);

        if ($records->isEmpty()) {
            return \App\Services\LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO;
        }

        if ($this->isTransferred()) {
            return 'Transmitted';
        }

        if ($user?->isCNC()) {
            if ($records->every(fn (LtoRecord $record) => $record->hasCompletedTransmittal($user))) {
                return 'Transmitted';
            }

            return $records->contains(fn (LtoRecord $record) => $record->hasOriginalCrTransmittedToCnc() && ! $record->hasBankTransmittalCompleted())
                ? \App\Services\LtoRequestWorkflow::PENDING_TRANSMITTAL_CNC
                : \App\Services\LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO;
        }

        if ($records->every(fn (LtoRecord $record) => $record->hasCompletedTransmittal($user))) {
            return 'Transmitted';
        }

        $pendingStatuses = $records
            ->reject(fn (LtoRecord $record) => $record->hasCompletedTransmittal($user))
            ->map(fn (LtoRecord $record) => $record->customerTransmittalStatus($user));

        return match (true) {
            $pendingStatuses->contains(\App\Services\LtoRequestWorkflow::PENDING_TRANSMITTAL_DEALER) => \App\Services\LtoRequestWorkflow::PENDING_TRANSMITTAL_DEALER,
            $pendingStatuses->contains(\App\Services\LtoRequestWorkflow::PENDING_TRANSMITTAL_CNC) => \App\Services\LtoRequestWorkflow::PENDING_TRANSMITTAL_CNC,
            default => \App\Services\LtoRequestWorkflow::PENDING_TRANSMITTAL_LTO,
        };
    }
}
