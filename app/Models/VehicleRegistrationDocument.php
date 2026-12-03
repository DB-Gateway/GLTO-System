<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VehicleRegistrationDocument extends Model
{
    public const OFFICIAL_RECEIPT = 'official_receipt';

    public const CERTIFICATE_OF_REGISTRATION = 'certificate_of_registration';

    public const TYPES = [
        self::OFFICIAL_RECEIPT => 'Official Receipt (OR)',
        self::CERTIFICATE_OF_REGISTRATION => 'Certificate of Registration (CR)',
    ];

    protected $fillable = [
        'payment_request_item_id',
        'document_type',
        'disk',
        'path',
        'original_name',
        'mime_type',
        'size',
        'uploaded_by',
        'mismatch_accepted_signature',
        'accepted_mismatches',
    ];

    protected function casts(): array
    {
        return ['size' => 'integer', 'accepted_mismatches' => 'array'];
    }

    public function paymentRequestItem(): BelongsTo
    {
        return $this->belongsTo(PaymentRequestItem::class);
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
