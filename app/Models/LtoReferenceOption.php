<?php

namespace App\Models;

use App\Support\VehicleBrands;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class LtoReferenceOption extends Model
{
    public const FIELDS = ['brand', 'branch'];

    public $timestamps = false;

    public static function optionsFor(string $field): Collection
    {
        if (! in_array($field, self::FIELDS, true)) {
            throw new InvalidArgumentException('Unsupported LTO reference field.');
        }

        $query = LtoRecord::query()->select($field)
            ->union(self::query()->select('value')->where('field', $field))
            ->union(User::query()->select($field));

        if ($field === 'brand') {
            $query->union(ModelFeeReference::query()->select('brand'));
        }

        $options = $query->get()->pluck($field);
        if ($field === 'brand') {
            $options = $options
                ->concat(VehicleBrands::OPTIONS)
                ->flatMap(fn ($value) => VehicleBrands::splitIndependent($value));
        }

        return $options
            ->filter(fn ($value) => $value !== null && trim($value) !== '')
            ->unique()->sort()->values();
    }

    public static function preserveRecordOptions(): void
    {
        // Keep shared dropdown values without retaining customer or vehicle details.
        foreach (self::FIELDS as $field) {
            $options = LtoRecord::query()->whereNotNull($field)->where($field, '!=', '')
                ->distinct()->pluck($field)
                ->map(fn ($value) => ['field' => $field, 'value' => $value])->all();

            foreach (array_chunk($options, 500) as $chunk) {
                self::query()->insertOrIgnore($chunk);
            }
        }
    }
}
