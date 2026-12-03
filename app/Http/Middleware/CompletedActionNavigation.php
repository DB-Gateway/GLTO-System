<?php

namespace App\Http\Middleware;

use App\Support\NavigationContext;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

class CompletedActionNavigation
{
    private const EXCLUDED_ROUTES = [
        'rfp.draft.preview', 'rfp.import.preview',
        'lto.import.documents', 'lto.import.documents.undo', 'lto.import.remove', 'lto.import.minimize',
        'lto.export.table', 'transfers.check-series',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->isMethod('GET') || $request->isMethod('HEAD')
            || ! $request->routeIs('lto.*', 'rfp.*', 'transfers.*', 'customer-transmittals.*')
            || $request->routeIs(...self::EXCLUDED_ROUTES)) {
            return $response;
        }

        $navFrom = NavigationContext::fromInput($request->input('from'), $request->user());
        $tableUrl = route(match (true) {
            $request->routeIs('transfers.*') || $navFrom === NavigationContext::TRANSFERS => 'transfers.index',
            $request->routeIs('customer-transmittals.*') || $navFrom === NavigationContext::TRANSMITTALS => 'customer-transmittals.index',
            default => 'lto.index',
        });

        if ($response instanceof RedirectResponse
            && in_array('success', $request->session()->get('_flash.new', []), true)) {
            $request->session()->flash('back_navigation_table', $tableUrl);
            $response->headers->set('X-GLS-Back-To-Table', $tableUrl);
        } elseif ($response instanceof JsonResponse && $response->isSuccessful()) {
            $data = $response->getData(true);
            if (is_array($data) && (($data['success'] ?? null) === true
                || ($request->routeIs('lto.physical-plate.update') && is_bool($data['has_physical_plate'] ?? null)))) {
                $response->headers->set('X-GLS-Back-To-Table', $tableUrl);
            }
        }

        return $response;
    }
}
