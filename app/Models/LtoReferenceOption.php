<?php

namespace App\Models;

use App\Support\VehicleBrands;
use App\Support\WorkflowCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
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

        $cacheKey = 'glps:ref_options:'.$field.':'.WorkflowCache::version();
        try {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return collect($cached);
            }
        } catch (\Throwable) {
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

        $result = $options
            ->filter(fn ($value) => $value !== null && trim($value) !== '')
            ->unique()->sort()->values();

        try {
            Cache::put($cacheKey, $result->all(), 300);
        } catch (\Throwable) {
        }

        return $result;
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
