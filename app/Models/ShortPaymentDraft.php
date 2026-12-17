<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class ShortPaymentDraft extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_PREVIEWED = 'previewed';

    public const STATUS_GENERATED = 'generated';

    protected $fillable = [
        'token',
        'user_id',
        'source_rfp_id',
        'brand',
        'branch',
        'region',
        'status',
        'payload',
        'previewed_at',
        'generated_rfp_id',
        'generated_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'previewed_at' => 'datetime',
            'generated_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sourceRfp(): BelongsTo
    {
        return $this->belongsTo(PaymentRequest::class, 'source_rfp_id');
    }

    public function records(): BelongsToMany
    {
        return $this->belongsToMany(LtoRecord::class, 'short_payment_draft_records', 'short_payment_draft_id', 'lto_record_id');
    }
}
