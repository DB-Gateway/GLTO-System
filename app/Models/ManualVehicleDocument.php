<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Source evidence for manual encoding, independent of registration completion. */
class ManualVehicleDocument extends Model
{
    protected $fillable = ['lto_record_id', 'disk', 'path', 'original_name', 'mime_type', 'size', 'uploaded_by'];

    protected function casts(): array
    {
        return ['size' => 'integer'];
    }
}
