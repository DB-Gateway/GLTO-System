<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CancelledRegistrationUploadRecord extends Model
{
    protected $fillable = [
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
            'mismatches' => 'array',
            'errors' => 'array',
            'occurred_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
