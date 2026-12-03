<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An area + brand fee preset across LTO and 3rd-Party channels. */
class ScopedFeeRate extends Model
{
    protected $fillable = [
        'area',
        'brand',
        'branch',
        'pnp_fee',
        'misc_fee',
        'pnp_sop',
        'lto_sop',
        'lto_convenience_fee',
        'third_party_pnp_fee',
        'service_fee',
        'convenience_fee',
        'lto_payee',
        'third_party_payee',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'pnp_fee' => 'decimal:2',
            'misc_fee' => 'decimal:2',
            'pnp_sop' => 'decimal:2',
            'lto_sop' => 'decimal:2',
            'lto_convenience_fee' => 'decimal:2',
            'third_party_pnp_fee' => 'decimal:2',
            'service_fee' => 'decimal:2',
            'convenience_fee' => 'decimal:2',
        ];
    }
}
