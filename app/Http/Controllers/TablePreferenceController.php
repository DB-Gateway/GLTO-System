<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TablePreferenceController extends Controller
{
    public function update(Request $request, string $table): JsonResponse
    {
        $preferences = $request->validate([
            'column_order' => ['present', 'array', 'list', 'max:100'],
            'column_order.*' => ['required', 'string', 'distinct:strict', 'regex:/^[A-Za-z0-9][A-Za-z0-9_-]{0,79}$/D'],
            'column_widths' => ['present', 'array', 'max:100', $this->validKeys('/^[A-Za-z0-9][A-Za-z0-9_-]{0,79}$/D')],
            'column_widths.*' => ['required', 'integer', 'min:40', 'max:3000'],
            'row_height' => ['present', 'nullable', 'integer', 'min:30', 'max:400'],
            'row_heights' => ['present', 'array', 'max:1000', $this->validKeys('/^[A-Za-z0-9][A-Za-z0-9_:-]{0,99}$/D')],
            'row_heights.*' => ['required', 'integer', 'min:30', 'max:400'],
            'table_width' => ['sometimes', 'nullable', 'integer', 'min:360', 'max:3000'],
            'table_height' => ['sometimes', 'nullable', 'integer', 'min:180', 'max:2000'],
        ]);
        $hasTableWidth = array_key_exists('table_width', $preferences);
        $hasTableHeight = array_key_exists('table_height', $preferences);
        $tableWidth = $hasTableWidth ? ($preferences['table_width'] === null ? null : (int) $preferences['table_width']) : null;
        $tableHeight = $hasTableHeight ? ($preferences['table_height'] === null ? null : (int) $preferences['table_height']) : null;
        $preferences = [
            'column_order' => $preferences['column_order'],
            'column_widths' => array_map(fn ($width) => (int) $width, $preferences['column_widths']),
            'row_height' => $preferences['row_height'] === null ? null : (int) $preferences['row_height'],
            'row_heights' => array_map(fn ($height) => (int) $height, $preferences['row_heights']),
        ];

        $connection = $request->user()->getConnection();
        if (! $connection->getSchemaBuilder()->hasColumn('users', 'table_preferences')) {
            return response()->json(['message' => 'Account table settings are not available yet. Your browser can retain the layout.'], 503);
        }

        $savedPreferences = $preferences;
        $connection->transaction(function () use ($request, $table, $preferences, $hasTableWidth, $hasTableHeight, $tableWidth, $tableHeight, &$savedPreferences): void {
            $user = $request->user()->newQuery()->whereKey($request->user()->getKey())->lockForUpdate()->firstOrFail();
            $layouts = $user->table_preferences ?? [];
            $existing = is_array($layouts[$table] ?? null) ? $layouts[$table] : [];
            $next = $preferences;
            if ($hasTableWidth) {
                $next['table_width'] = $tableWidth;
            } elseif (isset($existing['table_width'])) {
                $next['table_width'] = $existing['table_width'];
            }
            if ($hasTableHeight) {
                $next['table_height'] = $tableHeight;
            } elseif (isset($existing['table_height'])) {
                $next['table_height'] = $existing['table_height'];
            }
            $layouts[$table] = $next;
            $savedPreferences = $next;
            $user->forceFill(['table_preferences' => $layouts])->saveOrFail();
        });

        return response()->json(['table' => $table, 'preferences' => $savedPreferences]);
    }

    private function validKeys(string $pattern): \Closure
    {
        return static function (string $attribute, mixed $value, \Closure $fail) use ($pattern): void {
            if (! is_array($value)) {
                return;
            }
            foreach (array_keys($value) as $key) {
                if (! preg_match($pattern, (string) $key)) {
                    $fail('The '.$attribute.' keys must be valid table column or row identifiers.');

                    return;
                }
            }
        };
    }
}
