<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RestrictGmAccess
{
    /** A GM can review operations, but cannot process work or access fee management. */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user?->isCentralAdmin()) {
            return $this->handleCentralAdmin($request, $next);
        }
        if (! $user?->isGM() && ! $user?->isDealerGM()) {
            return $next($request);
        }

        if ($user->isDealerGM() && $request->routeIs(
            'lto.export', 'lto.export.table', 'rfp.export', 'rfp.export.list', 'rfp.print', 'fees.lookup'
        )) {
            abort(403, 'Dealer GM accounts cannot access fee-bearing exports or fee lookups.');
        }

        if (($request->isMethod('GET') || $request->isMethod('HEAD'))
            || ($user->isGM() && $request->isMethod('POST') && $request->routeIs('lto.export.table'))) {
            abort_unless($request->routeIs(
                'customer-transmittals.index', 'customer-transmittals.show', 'customer-transmittals.preview',
                'dashboard',
                'lto.index', 'lto.search', 'lto.show', 'lto.export', 'lto.export.table', 'lto.receipt', 'lto.receipt.pdf',
                'lto.imported-registration.download', 'lto.imported-registration.preview',
                'lto.receipt-documents.download', 'lto.receipt-documents.preview',
                'rfp.index', 'rfp.queue', 'rfp.timeline', 'rfp.show', 'rfp.export', 'rfp.export.list', 'rfp.print',
                'rfp.registration.download', 'rfp.registration.preview', 'rfp.activity',
                'fees.lookup',
                'profile.edit',
            ), 403, 'GM accounts can review records and payment requests.');

            return $next($request);
        }

        $ownAccountUpdate = $request->isMethod('PATCH') && $request->routeIs('profile.update', 'profile.lto-table-preferences.update', 'profile.table-preferences.update');
        $passwordUpdate = $request->isMethod('PUT') && $request->routeIs('password.update');
        $logout = $request->isMethod('POST') && $request->routeIs('logout');
        abort_unless($ownAccountUpdate || $passwordUpdate || $logout, 403, 'GM accounts cannot change operational records or manage accounts.');

        return $next($request);
    }

    private function handleCentralAdmin(Request $request, Closure $next): Response
    {
        $viewRoutes = [
            'customer-transmittals.index', 'customer-transmittals.show', 'customer-transmittals.preview',
            'dashboard',
            'lto.index', 'lto.search', 'lto.show', 'lto.export', 'lto.export.table',
            'lto.receipt', 'lto.receipt.pdf',
            'lto.imported-registration.download', 'lto.imported-registration.preview',
            'lto.receipt-documents.download', 'lto.receipt-documents.preview',
            'rfp.index', 'rfp.queue', 'rfp.timeline', 'rfp.show', 'rfp.export', 'rfp.export.list', 'rfp.print',
            'rfp.registration.download', 'rfp.registration.preview', 'rfp.activity',
            'profile.edit',
        ];

        if ($request->isMethod('GET') || $request->isMethod('HEAD')) {
            abort_unless($request->routeIs(...$viewRoutes), 403, 'Central Admin accounts can view brand records and requests only.');

            return $next($request);
        }

        if ($request->isMethod('POST') && $request->routeIs('lto.export.table')) {
            return $next($request);
        }

        $ownAccountUpdate = $request->isMethod('PATCH')
            && $request->routeIs('profile.update', 'profile.lto-table-preferences.update', 'profile.table-preferences.update');
        $passwordUpdate = $request->isMethod('PUT') && $request->routeIs('password.update');
        $logout = $request->isMethod('POST') && $request->routeIs('logout');
        abort_unless($ownAccountUpdate || $passwordUpdate || $logout, 403, 'Central Admin accounts cannot change operational records or upload files.');

        return $next($request);
    }
}
