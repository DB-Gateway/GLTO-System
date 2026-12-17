<?php

namespace App\Support;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Auto-invalidated short-lived cache for expensive workflow summary counts and filter lists.
 *
 * The version token is bumped automatically by AppServiceProvider whenever any
 * non-SELECT query modifies a workflow table, guaranteeing cached counts stay fresh.
 */
final class WorkflowCache
{
    private const VERSION_KEY = 'glps:workflow-cache-version';

    private const WATCHED_TABLES = [
        'lto_records',
        'payment_requests',
        'payment_request_items',
        'vehicle_registration_documents',
        'imported_registration_documents',
        'customer_transmittals',
        'area_transfer_requests',
        'dealer_receipt_documents',
        'short_payment_drafts',
        'dealership_branches',
    ];

    private static ?string $requestVersion = null;

    private static bool $bumpedSinceRead = false;

    public static function version(): string
    {
        self::$bumpedSinceRead = false;
        if (self::$requestVersion !== null) {
            return self::$requestVersion;
        }

        try {
            $stored = Cache::get(self::VERSION_KEY);
            if (is_string($stored) && $stored !== '') {
                return self::$requestVersion = $stored;
            }
            $initial = (string) microtime(true);
            Cache::forever(self::VERSION_KEY, $initial);

            return self::$requestVersion = $initial;
        } catch (\Throwable) {
            return self::$requestVersion = (string) microtime(true);
        }
    }

    public static function bump(): void
    {
        if (self::$bumpedSinceRead && self::$requestVersion !== null) {
            return;
        }
        $next = sprintf('%.6f-%d', microtime(true), random_int(1000, 9999));
        self::$requestVersion = $next;
        self::$bumpedSinceRead = true;
        try {
            Cache::forever(self::VERSION_KEY, $next);
        } catch (\Throwable) {
            // Ignore cache backend errors during tests or early boot.
        }
    }

    public static function flushRequestMemo(): void
    {
        self::$requestVersion = null;
        self::$bumpedSinceRead = false;
    }

    public static function touchesWatchedTable(string $lowercaseSql): bool
    {
        foreach (self::WATCHED_TABLES as $table) {
            if (str_contains($lowercaseSql, $table)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @template T
     *
     * @param  array<string, mixed>  $context
     * @param  Closure(): T  $resolver
     * @return T
     */
    public static function remember(string $bucket, User $user, array $context, Closure $resolver, int $ttlSeconds = 300): mixed
    {
        $key = 'glps:wf:'.$bucket.':'.md5(json_encode([
            'v' => self::version(),
            'uid' => $user->id,
            'role' => $user->role,
            'status' => $user->status,
            'region' => $user->region,
            'areas' => $user->accessibleAreas(),
            'branch' => $user->branch,
            'ctx' => $context,
        ]) ?: '');

        try {
            $cached = Cache::get($key);
            if ($cached !== null) {
                return $cached;
            }
        } catch (\Throwable) {
            return $resolver();
        }

        $value = $resolver();

        try {
            Cache::put($key, $value, $ttlSeconds);
        } catch (\Throwable) {
            // Ignore cache write errors.
        }

        return $value;
    }
}
