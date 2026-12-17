<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CancelledRegistrationUploadRecord extends Model
{
    public const SUBJECT_RFP_ITEM = 'payment_request_item';

    public const SUBJECT_LTO_RECORD = 'lto_record';

    protected $fillable = [
        'subject_type',
        'payment_request_id',
        'item_id',
        'vehicle_label',
        'doc_type',
        'filename',
        'mismatches',
        'errors',
        'user_id',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'payment_request_id' => 'integer',
            'mismatches' => 'array',
            'errors' => 'array',
            'occurred_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function paymentRequest(): BelongsTo
    {
        return $this->belongsTo(PaymentRequest::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function toFrontendArray(): array
    {
        return [
            'id' => (string) $this->id,
            'subjectType' => $this->subject_type,
            'rfpId' => $this->payment_request_id !== null ? (string) $this->payment_request_id : null,
            'itemId' => (string) $this->item_id,
            'vehicleLabel' => $this->vehicle_label ?: 'Vehicle',
            'docType' => $this->doc_type,
            'filename' => $this->filename ?: '',
            'mismatches' => $this->mismatches ?: [],
            'errors' => $this->errors ?: [],
            'actorName' => $this->relationLoaded('user') ? ($this->user?->name ?: null) : null,
            'timestamp' => $this->occurred_at ? $this->occurred_at->toISOString() : $this->created_at?->toISOString(),
        ];
    }
}
