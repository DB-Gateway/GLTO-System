<?php

namespace App\Models;

use App\Services\VehicleFeeCatalog;
use App\Support\VehicleBrands;
use Illuminate\Database\Eloquent\Model;

/** Approved YANA descriptions for a current fee model, shared across service areas. */
class FeeModelAlias extends Model
{
    protected $fillable = ['brand', 'model', 'description', 'normalized_description'];

    protected static function booted(): void
    {
        static::saving(function (FeeModelAlias $alias) {
            $alias->brand = VehicleBrands::normalize($alias->brand);
            $alias->model = trim(preg_replace('/\s+/u', ' ', (string) $alias->model));
            $alias->description = trim(preg_replace('/\s+/u', ' ', (string) $alias->description));
            $alias->normalized_description = VehicleFeeCatalog::canonicalKey($alias->description);
        });
    }
}
