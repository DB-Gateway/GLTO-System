<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DealerReceiptDocument extends Model
{
    public const SIGNED_RECEIPT = 'signed_receipt';

    public const AUTHORIZATION_LETTER = 'authorization_letter';

    public const PLATE_SIGNED_RECEIPT = 'plate_signed_receipt';

    public const PLATE_AUTHORIZATION_LETTER = 'plate_authorization_letter';

    public const ORIGINAL_CR_SIGNED_RECEIPT = 'original_cr_signed_receipt';

    public const ORIGINAL_CR_AUTHORIZATION_LETTER = 'original_cr_authorization_letter';

    public const TYPES = [
        self::SIGNED_RECEIPT => 'Signed printed receipt',
        self::AUTHORIZATION_LETTER => 'Authorization letter',
    ];

    public const PLATE_TYPES = [
        self::PLATE_SIGNED_RECEIPT => 'Signed printed receipt (With Physical Plate)',
        self::PLATE_AUTHORIZATION_LETTER => 'Authorization letter (With Physical Plate)',
    ];

    public const ORIGINAL_CR_TYPES = [
        self::ORIGINAL_CR_SIGNED_RECEIPT => 'Signed printed receipt (Original CR)',
        self::ORIGINAL_CR_AUTHORIZATION_LETTER => 'Authorization letter (Original CR)',
    ];

    protected $fillable = [
        'lto_record_id', 'document_type', 'disk', 'path', 'original_name',
        'mime_type', 'size', 'uploaded_by',
    ];

    protected function casts(): array
    {
        return ['size' => 'integer'];
    }

    public function ltoRecord(): BelongsTo
    {
        return $this->belongsTo(LtoRecord::class);
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
