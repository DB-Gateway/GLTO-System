<?php

namespace App\Support;

use Illuminate\Container\Container;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Caches Schema::hasTable() and Schema::hasColumn() lookups per connection
 * to avoid repeated MySQL INFORMATION_SCHEMA queries on every HTTP request.
 */
final class SchemaCache
{
    /** @var array<string, bool> */
    private static array $tables = [];

    /** @var array<string, bool> */
    private static array $columns = [];

    public static function hasTable(string $table, ?string $connection = null): bool
    {
        [$connName, $scopeKey, $isMemory] = self::connectionMeta($connection);
        $memoKey = $scopeKey.'|t|'.$table;
        if (isset(self::$tables[$memoKey])) {
            return true;
        }

        if (! $isMemory) {
            $cacheKey = 'glps:schema:t:'.md5($memoKey);
            if (self::cacheGet($cacheKey) === true) {
                return self::$tables[$memoKey] = true;
            }
            $exists = Schema::connection($connName)->hasTable($table);
            if ($exists) {
                self::cachePut($cacheKey, true, 600);
                self::$tables[$memoKey] = true;
            }

            return $exists;
        }

        $exists = Schema::connection($connName)->hasTable($table);
        if ($exists) {
            self::$tables[$memoKey] = true;
        }

        return $exists;
    }

    public static function hasColumn(string $table, string $column, ?string $connection = null): bool
    {
        [$connName, $scopeKey, $isMemory] = self::connectionMeta($connection);
        $memoKey = $scopeKey.'|c|'.$table.'|'.$column;
        if (isset(self::$columns[$memoKey])) {
            return true;
        }

        if (! $isMemory) {
            $cacheKey = 'glps:schema:c:'.md5($memoKey);
            if (self::cacheGet($cacheKey) === true) {
                return self::$columns[$memoKey] = true;
            }
            $exists = Schema::connection($connName)->hasColumn($table, $column);
            if ($exists) {
                self::cachePut($cacheKey, true, 600);
                self::$columns[$memoKey] = true;
            }

            return $exists;
        }

        $exists = Schema::connection($connName)->hasColumn($table, $column);
        if ($exists) {
            self::$columns[$memoKey] = true;
        }

        return $exists;
    }

    public static function flush(): void
    {
        self::$tables = [];
        self::$columns = [];
    }

    /** @return array{0: string, 1: string, 2: bool} */
    private static function connectionMeta(?string $connection): array
    {
        $connName = $connection ?: DB::getDefaultConnection();
        $database = (string) config("database.connections.{$connName}.database", '');
        $isMemory = $database === ':memory:' || str_contains($database, 'test');

        return [$connName, $connName.':'.$database, $isMemory];
    }

    private static function cacheGet(string $key): mixed
    {
        $container = Container::getInstance();
        if (! $container->bound('cache')) {
            return null;
        }
        try {
            return Cache::get($key);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function cachePut(string $key, mixed $value, int $ttl): void
    {
        $container = Container::getInstance();
        if (! $container->bound('cache')) {
            return;
        }
        try {
            Cache::put($key, $value, $ttl);
        } catch (\Throwable) {
        }
    }
}
