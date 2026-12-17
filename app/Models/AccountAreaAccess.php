<?php

namespace App\Models;

use App\Support\SchemaCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AccountAreaAccess extends Model
{
    private const CACHE_KEY = 'glps:account_area_access_map';

    protected $table = 'account_area_access';

    protected $fillable = ['area', 'lto_admin', 'central_admin', 'cnc_groups'];

    protected function casts(): array
    {
        return [
            'lto_admin' => 'boolean',
            'central_admin' => 'boolean',
            'cnc_groups' => 'array',
        ];
    }

    private static ?array $cache = null;

    public static function flush(): void
    {
        self::$cache = null;
        try {
            Cache::forget(self::CACHE_KEY);
        } catch (\Throwable) {
        }
    }

    /** @return array<string, array{lto_admin: bool, central_admin: bool, cnc_groups: list<string>}> keyed by area */
    public static function map(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $useSharedCache = false;
        try {
            $container = \Illuminate\Container\Container::getInstance();
            if ($container->bound('db') && $container->bound('config')) {
                $conn = DB::getDefaultConnection();
                $db = (string) config("database.connections.{$conn}.database", '');
                $useSharedCache = $db !== ':memory:' && ! str_contains($db, 'test');
            }
        } catch (\Throwable) {
            $useSharedCache = false;
        }

        if ($useSharedCache) {
            try {
                $cached = Cache::get(self::CACHE_KEY);
                if (is_array($cached)) {
                    return self::$cache = $cached;
                }
            } catch (\Throwable) {
            }
        }

        $map = [];
        try {
            if (SchemaCache::hasTable('account_area_access')) {
                foreach (self::query()->get(['area', 'lto_admin', 'central_admin', 'cnc_groups']) as $row) {
                    $map[$row->area] = [
                        'lto_admin' => (bool) $row->lto_admin,
                        'central_admin' => (bool) $row->central_admin,
                        'cnc_groups' => array_values($row->cnc_groups ?? []),
                    ];
                }
            }
        } catch (\Throwable $e) {
        }

        if ($useSharedCache && $map !== []) {
            try {
                Cache::put(self::CACHE_KEY, $map, 300);
            } catch (\Throwable) {
            }
        }

        return self::$cache = $map;
    }

    /** CNC group => list of areas, or null when the table is unavailable. */
    public static function cncAreaMap(): ?array
    {
        $map = self::map();
        if ($map === []) {
            return null;
        }

        $groups = [];
        foreach (User::CNC_GROUPS as $group) {
            $groups[$group] = [];
        }
        foreach ($map as $area => $row) {
            foreach ($row['cnc_groups'] as $group) {
                $groups[$group][] = $area;
            }
        }

        return $groups;
    }

    public static function roleAllowsArea(string $column, ?string $area): bool
    {
        $map = self::map();
        if ($map === [] || $area === null || $area === '') {
            return true;
        }

        return (bool) ($map[$area][$column] ?? false);
    }
}
