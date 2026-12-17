<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LtoRecordEditHistory extends Model
{
    protected $fillable = [
        'lto_record_id',
        'field',
        'field_label',
        'old_value',
        'new_value',
        'edited_by',
        'edited_by_name',
        'edited_by_role',
        'source',
        'edited_at',
    ];

    protected function casts(): array
    {
        return [
            'edited_at' => 'datetime',
        ];
    }

    public function record(): BelongsTo
    {
        return $this->belongsTo(LtoRecord::class, 'lto_record_id');
    }

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'edited_by');
    }

    public function toModalEntry(): array
    {
        $timestamp = ($this->edited_at ?? $this->created_at)?->timezone('Asia/Manila');

        return [
            'id' => $this->id,
            'field' => $this->field,
            'label' => $this->field_label,
            'old_value' => $this->old_value,
            'new_value' => $this->new_value,
            'edited_by' => $this->edited_by_name,
            'edited_by_role' => $this->edited_by_role,
            'source' => $this->source,
            'edited_at_display' => $timestamp ? $timestamp->format('M d, Y, g:i:s A').' PHT' : '—',
            'edited_at_iso' => $timestamp?->toIso8601String(),
        ];
    }
}
