<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentRequestItem extends Model
{
    use HasFactory;

    protected $fillable = [
        'payment_request_id',
        'lto_record_id',
        'item_description',
        'short_type',
        'plate_number',
        'has_physical_plate',
        'has_original_cr',
        'amount',
        'account_number',
        'unit_snapshot',
        'registration_verified_by',
        'registration_verified_at',
        'registration_review_notes',
        'registration_correction_requested_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'unit_snapshot' => 'array',
            'has_physical_plate' => 'boolean',
            'has_original_cr' => 'boolean',
            'registration_verified_at' => 'datetime',
            'registration_correction_requested_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<PaymentRequest, $this> */
    public function paymentRequest(): BelongsTo
    {
        return $this->belongsTo(PaymentRequest::class);
    }

    /** @return BelongsTo<LtoRecord, $this> */
    public function record(): BelongsTo
    {
        return $this->belongsTo(LtoRecord::class, 'lto_record_id');
    }

    /** Prefer saved fees; older items without a breakdown use their linked vehicle's fees. */
    public function registrationFeeBreakdown(): array
    {
        return array_intersect_key($this->registrationCharges(), array_flip(['lto_fee', 'pnp_fee', 'misc_fee', 'pnp_sop', 'lto_sop', 'convenience_fee']));
    }

    public function registrationCharges(): array
    {
        $hasSnapshotBreakdown = is_array($this->unit_snapshot)
            && (array_key_exists('lto_fee', $this->unit_snapshot)
                || array_key_exists('pnp_fee', $this->unit_snapshot)
                || array_key_exists('misc_fee', $this->unit_snapshot));
        $labels = [
            'lto_fee' => 'LTO(?!\()',
            'pnp_fee' => 'PNP(?!\()',
            'misc_fee' => 'MISC',
            'pnp_sop' => 'PNP\(SOP\)',
            'lto_sop' => 'LTO\(SOP\)',
            'convenience_fee' => 'Convenience',
            'service_fee' => 'Service',
        ];
        $fees = [];
        foreach ($labels as $field => $pattern) {
            if (is_array($this->unit_snapshot) && array_key_exists($field, $this->unit_snapshot)) {
                $amount = $this->unit_snapshot[$field];
            } elseif (preg_match('/(?:\(|;)\s*'.$pattern.'\s+([\d,]+(?:\.\d+)?)/i', (string) $this->item_description, $match)) {
                $amount = $match[1];
            } elseif (! $hasSnapshotBreakdown) {
                $amount = $this->record?->{$field} ?? 0;
            } else {
                $amount = 0;
            }
            $fees[$field] = round((float) str_replace(',', '', (string) $amount), 2);
        }

        return $fees;
    }

    public function displayPlate(?string $plateOverride = null): string
    {
        if (filled($plateOverride)) {
            return trim($plateOverride);
        }

        $plateFee = collect($this->unit_snapshot['additional_fees'] ?? [])
            ->last(fn ($fee) => in_array(($fee['item_name'] ?? ''), ['Plate Ending', 'Regular Plate Request', 'Special Plate Request'], true)
                && filled($fee['plate_number'] ?? null)
                && ! (($fee['item_name'] ?? '') === 'Regular Plate Request' && preg_match('/^[0-9]$/', (string) $fee['plate_number'])));
        $plate = collect([$plateFee['plate_number'] ?? null, $this->plate_number,
            $this->unit_snapshot['plate_assignment'] ?? null, $this->record?->plate_assignment])
            ->first(fn ($value) => filled($value));
        if (filled($plate)) {
            return trim($plate);
        }
        $ending = $this->unit_snapshot['plate_ending_request'] ?? $this->record?->plate_ending_request;

        return filled($ending) ? 'Ending '.$ending : '—';
    }

    public function registrationDocuments(): HasMany
    {
        return $this->hasMany(VehicleRegistrationDocument::class);
    }

    public function registrationVerifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registration_verified_by');
    }

    public function registrationDocumentsComplete(): bool
    {
        if ($this->registration_correction_requested_at !== null) {
            return false;
        }

        $this->loadMissing('registrationDocuments');

        return collect(VehicleRegistrationDocument::TYPES)->keys()->every(
            fn (string $type) => $this->registrationDocuments->contains('document_type', $type)
        );
    }

    public function registrationDocumentsVerified(): bool
    {
        return $this->registration_verified_at !== null
            && $this->registration_verified_by !== null
            && $this->registrationRequirementsComplete();
    }

    public function hasPhysicalPlateAvailable(): bool
    {
        // The vehicle's current answer takes precedence over the answer saved at upload.
        if ($this->record !== null) {
            return (bool) $this->record->has_physical_plate;
        }
        // A visibility-scoped relation can omit a linked vehicle. Its saved upload
        // answer must not override the vehicle's current availability in batch status.
        if ($this->lto_record_id !== null) {
            return (bool) LtoRecord::query()->whereKey($this->lto_record_id)->value('has_physical_plate');
        }

        return (bool) $this->has_physical_plate;
    }

    public function hasOriginalCrAvailable(): bool
    {
        if ($this->record !== null) {
            return (bool) $this->record->has_original_cr
                || ($this->record->wasImportedClosed() && $this->record->importedRegistrationDocumentsComplete());
        }

        if ($this->lto_record_id !== null) {
            $record = LtoRecord::query()->with('importedRegistrationDocuments')->find($this->lto_record_id);

            return $record !== null
                && ((bool) $record->has_original_cr
                    || ($record->wasImportedClosed() && $record->importedRegistrationDocumentsComplete()));
        }

        return (bool) $this->has_original_cr;
    }

    public function registrationRequirementsComplete(): bool
    {
        return $this->registrationDocumentsComplete() && $this->hasPhysicalPlateAvailable() && $this->hasOriginalCrAvailable();
    }

    public function registrationProgressComplete(): bool
    {
        return $this->registrationDocumentsComplete()
            && (($this->hasPhysicalPlateAvailable() && $this->hasOriginalCrAvailable())
                || $this->record?->customerTransmittal?->isTransmitted());
    }

    public function scopeWithRegistrationRequirements(Builder $query): Builder
    {
        return $query->whereNull('registration_correction_requested_at')
            ->where(fn (Builder $availability) => $availability
                ->whereHas('record', fn (Builder $record) => $record
                    ->where('has_physical_plate', true)
                    ->where(fn (Builder $originalCr) => $originalCr
                        ->where('has_original_cr', true)
                        // The item-level document checks below already require
                        // OR and CR. Imported closed rows therefore do not
                        // need another pair of nested document subqueries.
                        ->orWhereNotNull('imported_closed_at')))
                ->orWhere(fn (Builder $snapshot) => $snapshot->whereNull('lto_record_id')->where('has_physical_plate', true)->where('has_original_cr', true)))
            ->whereHas('registrationDocuments', fn (Builder $documents) => $documents->where('document_type', 'official_receipt'))
            ->whereHas('registrationDocuments', fn (Builder $documents) => $documents->where('document_type', 'certificate_of_registration'));
    }
}
