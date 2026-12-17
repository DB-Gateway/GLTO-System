<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class EnforceRolePermissions
{
    /** CNC accounts can view the dashboard, vehicle records, registration requests, CNC transmittals, and their own profile. */
    private const CNC_VIEW_ROUTES = [
        'customer-transmittals.index', 'customer-transmittals.show', 'customer-transmittals.preview', 'customer-transmittals.bank-receipt.preview',
        'dashboard',
        'lto.index', 'lto.search', 'lto.show', 'lto.export',
        'lto.receipt', 'lto.receipt.pdf',
        'lto.imported-registration.download', 'lto.imported-registration.preview',
        'lto.manual-source.preview',
        'lto.receipt-documents.download', 'lto.receipt-documents.preview',
        'rfp.show', 'rfp.activity', 'rfp.registration.download', 'rfp.registration.preview',
        'profile.edit',
    ];

    /** Shared viewing and export routes retain their existing record visibility checks. */
    private const VIEW_ROUTES = [
        'customer-transmittals.index', 'customer-transmittals.show', 'customer-transmittals.preview', 'customer-transmittals.print', 'customer-transmittals.export',
        'dashboard',
        'lto.index', 'lto.search', 'lto.show', 'lto.export', 'lto.receipt', 'lto.receipt.pdf', 'lto.import.activity',
        'lto.imported-registration.download', 'lto.imported-registration.preview',
        'lto.manual-source.preview',
        'lto.receipt-documents.download', 'lto.receipt-documents.preview',
        'rfp.index', 'rfp.queue', 'rfp.timeline', 'rfp.show', 'rfp.export', 'rfp.export.list', 'rfp.print', 'rfp.activity', 'rfp.registration.download', 'rfp.registration.preview',
        'fees.lookup',
        'profile.edit',
        'registration.cancelled-history.index',
    ];

    /** Every operational action requires an explicitly assigned role capability. */
    private const ACTION_ROUTES = [
        'administer-processing-records' => [
            'rfp.undo', 'rfp.destroy', 'rfp.short-payment-draft.destroy',
            'transfers.admin.undo', 'transfers.admin.undo-document', 'transfers.admin.destroy',
            'customer-transmittals.admin.destroy', 'customer-transmittals.admin.undo-scan', 'customer-transmittals.admin.undo-bank-receipt',
            'rfp.admin-registration.undo', 'rfp.admin-undo-archive.download',
            'lto.imported-timeline.undo', 'lto.imported-timeline.download',
            'lto.admin.undo-dealer-receipt', 'lto.admin.undo-dealer-receipt-document', 'lto.admin.undo-bank-transmittal',
            'admin.activity-logs.index', 'admin.activity-logs.undo',
            'registration.cancelled-history.destroy',
        ],
        'create-payment-requests' => [
            'rfp.create', 'rfp.store', 'rfp.series', 'rfp.draft.preview',
            'rfp.short-payment-draft.store', 'rfp.short-payment-draft.update',
            'rfp.import', 'rfp.import.preview', 'rfp.import.store',
        ],
        'manage-vehicle-records' => [
            'lto.create', 'lto.store', 'lto.physical-plate.update', 'lto.original-cr.update',
            'lto.manual-document.extract', 'lto.manual-document.preview',
            'lto.import', 'lto.import.review', 'lto.import.remove', 'lto.import.confirm', 'lto.import.cancel', 'lto.import.minimize',
        ],
        'edit-vehicle-records' => ['lto.edit', 'lto.update', 'lto.accepted-mismatch.ignore'],
        'delete-vehicle-records' => ['lto.destroy'],
        'approve-payment-requests' => [
            'rfp.approve',
            'rfp.reject',
            'rfp.batch.approve',
            'rfp.batch.reject',
            'rfp.short-payment-decision',
        ],
        'mark-payment-requests-paid' => ['rfp.paid'],
        'finish-lto-requests' => ['rfp.finish', 'transfers.accept-return', 'customer-transmittals.create', 'customer-transmittals.store', 'customer-transmittals.upload', 'customer-transmittals.undo', 'customer-transmittals.refresh'],
        'view-area-transfers' => ['transfers.index', 'transfers.show', 'transfers.export', 'transfers.documents.download', 'transfers.documents.preview'],
        'request-area-transfers' => ['transfers.store', 'transfers.documents.update', 'transfers.resubmit'],
        'prepare-area-transfer-series' => ['transfers.suggest-series', 'transfers.check-series'],
        'cancel-area-transfers' => ['transfers.cancel'],
        'transfer-area-requests' => ['transfers.accept', 'transfers.reject', 'transfers.assign', 'transfers.assignment.undo'],
        'upload-registration-documents' => ['rfp.registration.upload', 'rfp.registration.physical-plate', 'rfp.registration.original-cr', 'rfp.registration.undo', 'rfp.registration.reopen', 'rfp.registration.save', 'lto.imported-registration.upload', 'lto.imported-registration.undo', 'rfp.activity.acquire', 'rfp.activity.release', 'registration.cancelled-history.store'],
        'handle-customer-receipts' => [
            'lto.receipt', 'lto.receipt.pdf', 'lto.receipt-documents.upload', 'lto.receipt-documents.undo',
            'lto.receipt-recipient.update', 'lto.receipt-confirmation.update', 'lto.receipt-confirmation.undo', 'lto.cr-reminder.acknowledge',
        ],
        'review-registration-documents' => [
            'rfp.registration.verify', 'rfp.registration.close',
        ],
        'manage-user-accounts' => ['users.index', 'users.store', 'users.update', 'users.destroy', 'users.password.reset', 'branches.store', 'branches.index'],
        'view-fee-amounts' => ['fees.index'],
        'edit-fee-amounts' => ['fees.area.update', 'fees.update', 'fees.export', 'fees.import.review', 'fees.import.preview', 'fees.import.confirm', 'fees.import.cancel'],
        'reset-lto-data' => ['admin.lto-data-reset.index', 'admin.lto-data-reset.destroy'],
        'backup-database' => [
            'admin.database-backup.index', 'admin.database-backup.download',
            'admin.database-backup.pending-uploads', 'admin.database-backup.snapshot',
        ],
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->isCNC()) {
            if (($request->isMethod('GET') || $request->isMethod('HEAD'))
                && $request->routeIs(...self::CNC_VIEW_ROUTES)) {
                return $next($request);
            }

            if (($request->isMethod('PATCH') && $request->routeIs('lto.bank-transmittal.update', 'customer-transmittals.bank-transmittal.batch'))
                || ($request->isMethod('POST') && $request->routeIs('customer-transmittals.bank-transmittal.batch', 'customer-transmittals.bank-receipt.upload', 'customer-transmittals.bank-receipt.undo'))) {
                Gate::authorize('confirm-bank-transmittal');

                return $next($request);
            }

            // These writes only save table preferences or export visible vehicle rows.
            if (($request->isMethod('PATCH') && $request->routeIs('profile.update', 'profile.lto-table-preferences.update', 'profile.table-preferences.update'))
                || ($request->isMethod('DELETE') && $request->routeIs('profile.destroy'))
                || ($request->isMethod('POST') && $request->routeIs('lto.export.table'))) {
                return $next($request);
            }

            abort(403, 'CNC accounts can access the dashboard, vehicle records, and their own profile only.');
        }

        if (($request->isMethod('GET') || $request->isMethod('HEAD'))
            && $request->routeIs(...self::VIEW_ROUTES)) {
            return $next($request);
        }

        if ($request->isMethod('POST') && $request->routeIs('lto.export.table')) {
            return $next($request);
        }

        // Account controllers limit these actions to the signed-in user's own profile.
        if ($request->routeIs('profile.update', 'profile.destroy', 'profile.lto-table-preferences.update', 'profile.table-preferences.update')) {
            return $next($request);
        }

        foreach (self::ACTION_ROUTES as $ability => $routes) {
            if ($request->routeIs(...$routes)) {
                Gate::authorize($ability);

                return $next($request);
            }
        }

        abort(403, 'Your role has view and export access unless this action is specifically assigned to it.');
    }
}
