<?php

namespace App\Http\Middleware;

use App\Services\UserActivityLogger;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Catch-all audit middleware so every authenticated state-changing request is logged even without a custom handler. */
class LogUserActivity
{
    private const IGNORED_ROUTES = [
        'rfp.activity.acquire',
        'rfp.activity.release',
        'lto.export.table',
        'rfp.draft.preview',
        'rfp.import.preview',
        'lto.manual-document.extract',
        'fees.import.preview',
        'transfers.check-series',
        'notifications.read',
        'notifications.read-all',
        'notifications.push.store',
        'notifications.push.destroy',
        'profile.table-preferences.update',
        'profile.lto-table-preferences.update',
        'rfp.short-payment-draft.update',
        // Backup downloads are read-only operations. They are already recorded
        // in the application log by DatabaseBackupController; writing the
        // catch-all activity row would mutate the very database being backed up.
        'admin.database-backup.download',
        'admin.database-backup.pending-uploads',
        'admin.database-backup.snapshot',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! in_array(strtoupper($request->method()), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $response;
        }
        if (! $request->user()) {
            return $response;
        }
        if ($response->getStatusCode() >= 400) {
            return $response;
        }
        if (UserActivityLogger::wasLoggedForRequest($request)) {
            return $response;
        }

        $routeName = (string) ($request->route()?->getName() ?? '');
        if ($routeName !== '' && in_array($routeName, self::IGNORED_ROUTES, true)) {
            return $response;
        }

        $module = match (true) {
            str_starts_with($routeName, 'rfp.registration.') => 'Registration',
            str_starts_with($routeName, 'rfp.') => 'RFP',
            str_starts_with($routeName, 'transfers.') => 'Transfer',
            str_starts_with($routeName, 'customer-transmittals.') => 'Transmittal',
            str_starts_with($routeName, 'lto.receipt') || str_starts_with($routeName, 'lto.cr-reminder') => 'Dealer Receipt',
            str_starts_with($routeName, 'lto.imported-') => 'Registration',
            str_starts_with($routeName, 'lto.') => 'Vehicle',
            str_starts_with($routeName, 'fees.') => 'Fees',
            str_starts_with($routeName, 'users.') => 'Users',
            str_starts_with($routeName, 'branches.') => 'Branches',
            str_starts_with($routeName, 'admin.') => 'Admin',
            str_starts_with($routeName, 'profile.') => 'Profile',
            default => 'System',
        };

        $subjectLabel = null;
        $routeParams = $request->route()?->parameters() ?? [];
        foreach (['rfp', 'record', 'transfer', 'transmittal', 'targetUser', 'fee', 'draft'] as $paramKey) {
            if (isset($routeParams[$paramKey])) {
                $param = $routeParams[$paramKey];
                if (is_object($param)) {
                    $subjectLabel = (string) ($param->request_series_code ?? $param->rfp_number ?? $param->cs_no ?? $param->name ?? (method_exists($param, 'reference') ? $param->reference() : $param->getKey()));
                    break;
                } elseif (is_scalar($param)) {
                    $subjectLabel = (string) $param;
                    break;
                }
            }
        }

        $actionLabel = $routeName !== '' ? $routeName : strtolower($request->method()).'.'.trim($request->path(), '/');
        UserActivityLogger::record(
            module: $module,
            action: $actionLabel,
            description: strtoupper($request->method()).' '.($routeName !== '' ? $routeName : '/'.$request->path()).($subjectLabel ? " ({$subjectLabel})" : ''),
            subjectLabel: $subjectLabel,
            afterState: $request->except(['_token', '_method', 'password', 'current_password', 'password_confirmation', 'documents', 'file', 'document']),
            actor: $request->user(),
            request: $request,
        );

        return $response;
    }
}
