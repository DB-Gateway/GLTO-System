<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserActivityLog extends Model
{
    protected $fillable = [
        'user_id',
        'user_name',
        'user_role',
        'module',
        'action',
        'description',
        'subject_type',
        'subject_id',
        'payment_request_id',
        'subject_label',
        'method',
        'route_name',
        'ip_address',
        'before_state',
        'after_state',
        'undo_handler',
        'undo_payload',
        'is_undoable',
        'is_admin_undo',
        'undone_at',
        'undone_by',
        'undone_by_name',
        'undo_notes',
    ];

    protected function casts(): array
    {
        return [
            'before_state' => 'array',
            'after_state' => 'array',
            'undo_payload' => 'array',
            'is_undoable' => 'boolean',
            'is_admin_undo' => 'boolean',
            'undone_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function canBeUndone(): bool
    {
        return $this->is_undoable && $this->undone_at === null && filled($this->undo_handler);
    }
}
