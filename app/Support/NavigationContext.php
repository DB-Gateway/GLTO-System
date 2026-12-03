<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;

class NavigationContext
{
    public const TRANSMITTALS = 'transmittals';

    public const TRANSFERS = 'transfers';

    public static function fromInput(mixed $value, ?User $user = null): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $normalized = strtolower(trim($value));

        if ($normalized === self::TRANSMITTALS && ($user === null || $user->can('view-customer-transmittals'))) {
            return self::TRANSMITTALS;
        }

        if ($normalized === self::TRANSFERS && ($user === null || $user->can('view-area-transfers'))) {
            return self::TRANSFERS;
        }

        return null;
    }

    public static function resolveActiveTab(Request $request, ?User $user = null): ?string
    {
        if (! $request->routeIs('lto.show', 'lto.edit')) {
            return null;
        }

        $user ??= $request->user();

        $explicit = self::fromInput($request->query('from'), $user);
        if ($explicit !== null) {
            return $explicit;
        }

        $section = strtolower(trim((string) $request->query('section', '')));
        if ($section === 'transmittal' && ($user === null || $user->can('view-customer-transmittals'))) {
            return self::TRANSMITTALS;
        }
        if ($section === 'transfer' && ($user === null || $user->can('view-area-transfers'))) {
            return self::TRANSFERS;
        }

        return self::fromReferer($request, $user);
    }

    public static function fromReferer(Request $request, ?User $user = null): ?string
    {
        $referer = (string) $request->headers->get('referer', '');
        if ($referer === '') {
            return null;
        }

        $refererHost = parse_url($referer, PHP_URL_HOST);
        if ($refererHost !== null && strcasecmp($refererHost, $request->getHost()) !== 0) {
            return null;
        }

        $refererPath = '/'.ltrim((string) parse_url($referer, PHP_URL_PATH), '/');
        $transmittalsPath = '/'.ltrim((string) parse_url(route('customer-transmittals.index'), PHP_URL_PATH), '/');
        if (($user === null || $user->can('view-customer-transmittals'))
            && ($refererPath === $transmittalsPath || str_starts_with($refererPath, $transmittalsPath.'/'))) {
            return self::TRANSMITTALS;
        }

        $transfersPath = '/'.ltrim((string) parse_url(route('transfers.index'), PHP_URL_PATH), '/');
        if (($user === null || $user->can('view-area-transfers'))
            && ($refererPath === $transfersPath || str_starts_with($refererPath, $transfersPath.'/'))) {
            return self::TRANSFERS;
        }

        return null;
    }

    public static function queryParams(Request $request, ?User $user = null): array
    {
        $context = self::fromInput($request->input('from'), $user);

        return $context !== null ? ['from' => $context] : [];
    }

    public static function fallbackIndexRoute(Request $request, ?User $user = null): string
    {
        return match (self::resolveActiveTab($request, $user)) {
            self::TRANSMITTALS => route('customer-transmittals.index'),
            self::TRANSFERS => route('transfers.index'),
            default => route('lto.index'),
        };
    }
}
