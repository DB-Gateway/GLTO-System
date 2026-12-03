<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExcludedFeeModel extends Model
{
    protected $fillable = [
        'brand',
        'model',
        'region',
    ];
}
