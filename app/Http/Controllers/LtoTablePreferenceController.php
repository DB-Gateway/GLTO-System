<?php

namespace App\Http\Controllers;

use App\Support\VehicleFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LtoTablePreferenceController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        $preferences = $request->validate([
            'column_order' => ['sometimes', 'array', 'list', 'max:'.count(VehicleFields::tableDefinitions())],
            'column_order.*' => ['required', 'string', 'distinct:strict', Rule::in(array_keys(VehicleFields::tableDefinitions()))],
            'column_widths' => ['present', 'array:'.implode(',', array_keys(VehicleFields::tableDefinitions()))],
            'column_widths.*' => ['required', 'integer', 'min:100', 'max:3000'],
            'row_height' => ['present', 'nullable', 'integer', 'min:30', 'max:400'],
            'row_heights' => ['sometimes', 'array', 'max:2000', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_array($value)) {
                    return;
                }
                foreach (array_keys($value) as $recordId) {
                    if (! preg_match('/^[1-9][0-9]{0,19}$/D', (string) $recordId)) {
                        $fail('Row heights must be keyed by vehicle IDs.');
                        return;
                    }
                }
            }],
            'row_heights.*' => ['required', 'integer', 'min:30', 'max:400'],
            'table_width' => ['sometimes', 'nullable', 'integer', 'min:360', 'max:3000'],
            'table_height' => ['sometimes', 'nullable', 'integer', 'min:180', 'max:2000'],
        ]);
        $preferences['column_widths'] = array_map(fn ($width) => (int) $width, $preferences['column_widths']);
        $preferences['row_height'] = $preferences['row_height'] === null ? null : (int) $preferences['row_height'];
        if (array_key_exists('row_heights', $preferences)) {
            $preferences['row_heights'] = array_map(fn ($height) => (int) $height, $preferences['row_heights']);
        } elseif (isset($request->user()->lto_table_preferences['row_heights'])) {
            $preferences['row_heights'] = $request->user()->lto_table_preferences['row_heights'];
        }
        if (array_key_exists('column_order', $preferences)) {
            $preferences['column_order'] = array_keys(VehicleFields::orderedTableDefinitions($preferences['column_order']));
        } elseif (isset($request->user()->lto_table_preferences['column_order'])) {
            $preferences['column_order'] = $request->user()->lto_table_preferences['column_order'];
        }
        if (array_key_exists('table_width', $preferences)) {
            $preferences['table_width'] = $preferences['table_width'] === null ? null : (int) $preferences['table_width'];
        } elseif (isset($request->user()->lto_table_preferences['table_width'])) {
            $preferences['table_width'] = $request->user()->lto_table_preferences['table_width'];
        }
        if (array_key_exists('table_height', $preferences)) {
            $preferences['table_height'] = $preferences['table_height'] === null ? null : (int) $preferences['table_height'];
        } elseif (isset($request->user()->lto_table_preferences['table_height'])) {
            $preferences['table_height'] = $request->user()->lto_table_preferences['table_height'];
        }

        $request->user()->forceFill(['lto_table_preferences' => $preferences])->saveOrFail();

        return response()->json(['preferences' => $preferences]);
    }
}
