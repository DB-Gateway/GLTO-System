<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AreaFeeRate extends Model
{
    protected $fillable = [
        'area',
        'lto_fee',
        'pnp_fee',
        'misc_fee',
        'pnp_sop',
        'lto_sop',
        'lto_convenience_fee',
        'third_party_pnp_fee',
        'convenience_fee',
        'service_fee',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'lto_fee' => 'decimal:2',
            'pnp_fee' => 'decimal:2',
            'misc_fee' => 'decimal:2',
            'pnp_sop' => 'decimal:2',
            'lto_sop' => 'decimal:2',
            'lto_convenience_fee' => 'decimal:2',
            'third_party_pnp_fee' => 'decimal:2',
            'convenience_fee' => 'decimal:2',
            'service_fee' => 'decimal:2',
        ];
    }

    public function getTotalAttribute(): float
    {
        return ((int) round((float) $this->pnp_fee * 100)
            + (int) round((float) $this->misc_fee * 100)
            + (int) round((float) $this->pnp_sop * 100)
            + (int) round((float) $this->lto_sop * 100)) / 100;
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
