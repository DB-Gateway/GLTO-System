<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AreaTransferDocument extends Model
{
    public const MAX_FILES = 10;

    public const MAX_SIZE_KB = 10240;

    public const EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx', 'xls', 'xlsx'];

    protected $fillable = ['disk', 'path', 'original_name', 'mime_type', 'size'];

    public function transfer(): BelongsTo
    {
        return $this->belongsTo(AreaTransferRequest::class, 'area_transfer_request_id');
    }
}
