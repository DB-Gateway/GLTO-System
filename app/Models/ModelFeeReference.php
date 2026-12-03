<?php

namespace App\Models;

use App\Services\RfpRates;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ModelFeeReference extends Model
{
    use HasFactory;

    protected $fillable = [
        'brand',
        'model',
        'region',
        'bu',
        'lto_fee',
        'pnp_fee',
        'misc_fee',
        'pnp_sop',
        'lto_sop',
        'convenience_fee',
        'service_fee',
        'lto_payee',
        'third_party_payee',
        'third_party_lto_fee',
        'third_party_pnp_fee',
        'third_party_convenience_fee',
        'third_party_schedules',
        'lto_convenience_fee',
        'has_row_pnp_misc_override',
        'use_sop_model_fees',
        'use_third_party_model_fees',
        'is_custom_imported',
        'use_model_fees',
        'total_fee',
    ];

    protected function casts(): array
    {
        return [
            'lto_fee' => 'decimal:2',
            'pnp_fee' => 'decimal:2',
            'misc_fee' => 'decimal:2',
            'pnp_sop' => 'decimal:2',
            'lto_sop' => 'decimal:2',
            'convenience_fee' => 'decimal:2',
            'service_fee' => 'decimal:2',
            'third_party_lto_fee' => 'decimal:2',
            'third_party_pnp_fee' => 'decimal:2',
            'third_party_convenience_fee' => 'decimal:2',
            'third_party_schedules' => 'array',
            'lto_convenience_fee' => 'decimal:2',
            'has_row_pnp_misc_override' => 'boolean',
            'use_sop_model_fees' => 'boolean',
            'use_third_party_model_fees' => 'boolean',
            'is_custom_imported' => 'boolean',
            'use_model_fees' => 'boolean',
            'total_fee' => 'decimal:2',
        ];
    }

    public static function boot()
    {
        parent::boot();

        static::saving(function (ModelFeeReference $fee) {
            $fee->total_fee = RfpRates::feeTotal($fee->only(RfpRates::FEE_FIELDS));
        });
    }
}
