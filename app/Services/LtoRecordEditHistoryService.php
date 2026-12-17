<?php

namespace App\Services;

use App\Models\LtoRecord;
use App\Models\LtoRecordEditHistory;
use App\Models\User;
use App\Support\VehicleFields;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;

/** Records and formats per-field LTO vehicle edit history (displayed inline like accepted mismatches). */
class LtoRecordEditHistoryService
{
    public static function fieldLabel(string $field): string
    {
        $definitions = VehicleFields::definitions();
        if (isset($definitions[$field]['label'])) {
            return match ($field) {
                'chassis_no' => 'Chassis No',
                'region' => 'Area',
                'yana_status' => 'Status',
                default => ucwords(strtolower($definitions[$field]['label'])),
            };
        }

        return match ($field) {
            'brand' => 'Brand',
            'has_physical_plate' => 'Physical Plate',
            'has_original_cr' => 'Original CR',
            default => ucwords(str_replace('_', ' ', $field)),
        };
    }

    public static function trackedFields(): array
    {
        return array_merge(
            ['brand'],
            array_keys(VehicleFields::definitions()),
            ['has_physical_plate', 'has_original_cr'],
        );
    }

    public static function normalizeValue(string $field, mixed $value): ?string
    {
        if (in_array($field, ['has_physical_plate', 'has_original_cr'], true)) {
            if ($value === null) {
                return 'No';
            }

            return (bool) $value ? 'Yes' : 'No';
        }

        if ($value instanceof CarbonInterface || $value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if ($value === null) {
            return null;
        }

        if ($field === 'outstanding_balance') {
            $trimmed = trim((string) $value);
            if ($trimmed === '') {
                return null;
            }
            if (is_numeric($trimmed)) {
                return number_format((float) $trimmed, 2, '.', '');
            }
        }

        $string = trim((string) $value);
        if ($field === 'release_date' && preg_match('/^(\d{4}-\d{2}-\d{2})/', $string, $matches)) {
            return $matches[1];
        }

        return $string === '' ? null : $string;
    }

    /**
     * Record edit history entries for each changed tracked field.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array<int, array{field: string, label: string, old: ?string, new: ?string}>
     */
    public static function recordChanges(
        LtoRecord $record,
        array $before,
        array $after,
        ?User $editor = null,
        string $source = 'manual_edit',
        ?array $fields = null,
    ): array {
        $changes = [];
        $checkFields = $fields ?? self::trackedFields();
        $now = now();
        $authUser = Auth::user();
        $actor = $editor ?? ($authUser instanceof User ? $authUser : null);

        foreach ($checkFields as $field) {
            if (! array_key_exists($field, $before) && ! array_key_exists($field, $after)) {
                continue;
            }
            $old = self::normalizeValue($field, $before[$field] ?? null);
            $new = self::normalizeValue($field, $after[$field] ?? null);
            if ($old === $new) {
                continue;
            }
            $label = self::fieldLabel($field);
            $changes[] = [
                'field' => $field,
                'label' => $label,
                'old' => $old,
                'new' => $new,
            ];
        }

        if ($changes === []) {
            return [];
        }

        try {
            if (! Schema::hasTable('lto_record_edit_histories')) {
                return $changes;
            }
        } catch (\Throwable) {
            return $changes;
        }

        $rows = [];
        foreach ($changes as $change) {
            $rows[] = [
                'lto_record_id' => $record->id,
                'field' => $change['field'],
                'field_label' => $change['label'],
                'old_value' => $change['old'],
                'new_value' => $change['new'],
                'edited_by' => $actor?->id,
                'edited_by_name' => $actor?->name ?: 'System',
                'edited_by_role' => $actor?->role,
                'source' => $source,
                'edited_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        LtoRecordEditHistory::insert($rows);

        return $changes;
    }

    /**
     * Return per-field edit history entries (newest first) keyed by field name.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public static function groupedForRecord(?LtoRecord $record): array
    {
        if (! $record || ! $record->exists) {
            return [];
        }

        try {
            if (! Schema::hasTable('lto_record_edit_histories')) {
                return [];
            }
        } catch (\Throwable) {
            return [];
        }

        /** @var Collection<int, LtoRecordEditHistory> $histories */
        $histories = $record->relationLoaded('editHistories')
            ? $record->editHistories
            : $record->editHistories()->orderByDesc('edited_at')->orderByDesc('id')->get();

        $grouped = [];
        foreach ($histories as $entry) {
            $grouped[$entry->field][] = $entry->toModalEntry();
        }

        return $grouped;
    }
}
