<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FeePayee extends Model
{
    public const CHANNEL_LTO = 'LTO';

    public const CHANNEL_THIRD_PARTY = '3rdParty';

    public const CHANNELS = [
        self::CHANNEL_LTO,
        self::CHANNEL_THIRD_PARTY,
    ];

    protected $fillable = [
        'area',
        'channel',
        'payee_name',
        'sort_order',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
        ];
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
