<?php

namespace App\Http\Controllers;

use App\Models\PaymentRequest;
use App\Models\User;
use App\Models\UserActivityLog;
use App\Services\AdminActivityUndoService;
use App\Services\AdminUndoPrerequisiteService;
use App\Support\SchemaCache;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;

/** IT-Admin-only activity log viewer and universal action undo endpoint. */
class AdminActivityLogController extends Controller
{
    public function index(Request $request, AdminUndoPrerequisiteService $prerequisites)
    {
        Gate::authorize('administer-processing-records');

        $search = trim((string) $request->query('search', ''));
        $module = trim((string) $request->query('module', ''));
        $role = trim((string) $request->query('role', ''));
        $userId = $request->filled('user_id') ? (int) $request->query('user_id') : null;
        $requestId = $request->filled('request_id') ? (int) $request->query('request_id') : null;
        $status = trim((string) $request->query('status', 'all'));
        $dateFrom = trim((string) $request->query('date_from', ''));
        $dateTo = trim((string) $request->query('date_to', ''));

        $filteredRequest = $requestId ? PaymentRequest::query()->find($requestId) : null;
        $query = UserActivityLog::query()->latest('id');

        if ($requestId) {
            $hasRfpCol = SchemaCache::hasColumn('user_activity_logs', 'payment_request_id');
            $query->where(function ($q) use ($requestId, $hasRfpCol) {
                if ($hasRfpCol) {
                    $q->where('payment_request_id', $requestId)
                        ->orWhere(fn ($sub) => $sub->where('subject_type', PaymentRequest::class)->where('subject_id', $requestId));
                } else {
                    $q->where('subject_type', PaymentRequest::class)->where('subject_id', $requestId);
                }
            });
            // Scope to the current RFP's lifetime so stale logs from earlier DB resets don't clutter this request's view.
            if ($filteredRequest) {
                $latestCreateId = UserActivityLog::query()
                    ->where('action', 'rfp.created')
                    ->where(function ($q) use ($requestId, $hasRfpCol) {
                        if ($hasRfpCol) {
                            $q->where('payment_request_id', $requestId)
                                ->orWhere(fn ($sub) => $sub->where('subject_type', PaymentRequest::class)->where('subject_id', $requestId));
                        } else {
                            $q->where('subject_type', PaymentRequest::class)->where('subject_id', $requestId);
                        }
                    })
                    ->max('id');
                if ($latestCreateId) {
                    $query->where('id', '>=', $latestCreateId);
                }
            }
        }

        if ($search !== '') {
            $term = '%'.$search.'%';
            $query->where(function ($q) use ($term) {
                $q->where('description', 'like', $term)
                    ->orWhere('action', 'like', $term)
                    ->orWhere('subject_label', 'like', $term)
                    ->orWhere('user_name', 'like', $term)
                    ->orWhere('route_name', 'like', $term)
                    ->orWhere('ip_address', 'like', $term);
            });
        }

        if ($module !== '') {
            $query->where('module', $module);
        }

        if ($role !== '') {
            $query->where('user_role', $role);
        }

        if ($userId) {
            $query->where('user_id', $userId);
        }

        if ($status === 'undoable') {
            $query->where('is_undoable', true)->whereNull('undone_at');
        } elseif ($status === 'undone') {
            $query->whereNotNull('undone_at');
        } elseif ($status === 'active') {
            $query->whereNull('undone_at');
        }

        if ($dateFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $query->whereDate('created_at', '>=', $dateFrom);
        }

        if ($dateTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $query->whereDate('created_at', '<=', $dateTo);
        }

        $perPage = $request->boolean('modal') ? 50 : 25;
        $displayLogs = $this->collapseRequestLogs($query->get(), $prerequisites);
        $currentPage = LengthAwarePaginator::resolveCurrentPage();
        $logs = new LengthAwarePaginator(
            $displayLogs->forPage($currentPage, $perPage)->values(),
            $displayLogs->count(),
            $perPage,
            $currentPage,
            ['path' => $request->url(), 'query' => $request->query()],
        );
        $logs->withQueryString();
        $logMeta = $prerequisites->annotateLogs($logs->getCollection(), $request->user());

        if ($request->boolean('modal') || $request->ajax()) {
            return view('admin._activity-logs-table', [
                'logs' => $logs,
                'logMeta' => $logMeta,
                'isModalFragment' => true,
            ]);
        }

        $modules = UserActivityLog::query()
            ->select('module')
            ->distinct()
            ->orderBy('module')
            ->pluck('module');

        $roles = UserActivityLog::query()
            ->select('user_role')
            ->whereNotNull('user_role')
            ->where('user_role', '!=', '')
            ->distinct()
            ->orderBy('user_role')
            ->pluck('user_role');

        $users = User::query()
            ->orderBy('name')
            ->get(['id', 'name', 'role']);

        $hasAdminUndoCol = SchemaCache::hasColumn('user_activity_logs', 'is_admin_undo');
        $undoableExpr = $hasAdminUndoCol
            ? 'SUM(CASE WHEN is_undoable = 1 AND undone_at IS NULL AND is_admin_undo = 0 THEN 1 ELSE 0 END)'
            : 'SUM(CASE WHEN is_undoable = 1 AND undone_at IS NULL THEN 1 ELSE 0 END)';
        $agg = UserActivityLog::query()
            ->selectRaw("COUNT(*) as total_count, {$undoableExpr} as undoable_count, SUM(CASE WHEN undone_at IS NOT NULL THEN 1 ELSE 0 END) as undone_count")
            ->first();

        $stats = [
            'total' => (int) ($agg->total_count ?? 0),
            'undoable' => (int) ($agg->undoable_count ?? 0),
            'undone' => (int) ($agg->undone_count ?? 0),
        ];

        return view('admin.activity-logs', compact(
            'logs',
            'logMeta',
            'modules',
            'roles',
            'users',
            'stats',
            'search',
            'module',
            'role',
            'userId',
            'requestId',
            'filteredRequest',
            'status',
            'dateFrom',
            'dateTo',
        ));
    }

    /**
     * Keep the audit rows intact in storage, but show one request-level row in the
     * Activity Logs screen. The representative is the latest active undoable action
     * so an older action cannot be selected out of order.
     */
    private function collapseRequestLogs($logs, AdminUndoPrerequisiteService $prerequisites)
    {
        $rows = [];
        $requestGroups = [];

        foreach ($logs->sortByDesc('id') as $log) {
            $groupKey = $prerequisites->groupKeyForLog($log);
            if ($groupKey !== null && str_starts_with($groupKey, 'rfp:')) {
                $requestGroups[$groupKey][] = $log;
            } else {
                $rows[] = $log;
            }
        }

        foreach ($requestGroups as $entries) {
            if (count($entries) === 1) {
                $rows[] = $entries[0];

                continue;
            }

            $representative = collect($entries)->first(fn (UserActivityLog $entry) => $entry->canBeUndone())
                ?? $entries[0];
            $rows[] = $representative;
        }

        return collect($rows)->sortByDesc('id')->values();
    }

    public function undo(Request $request, UserActivityLog $log, AdminActivityUndoService $undoService, AdminUndoPrerequisiteService $prerequisites)
    {
        Gate::authorize('administer-processing-records');

        $validated = $request->validate([
            'password' => ['required', 'string', 'current_password'],
            'undo_notes' => ['nullable', 'string', 'max:500'],
        ]);

        $eval = $prerequisites->evaluateLogUndo($log, $request->user());
        $stepLabel = $eval['step_label'] ?? null;
        $rfpId = $prerequisites->resolveLogPaymentRequestId($log);
        $summary = $undoService->undo($log, $request->user(), $validated['undo_notes'] ?? null);
        $prefix = $stepLabel ? "Step {$stepLabel} undone: " : 'Action undone: ';

        $referer = (string) $request->headers->get('referer', '');
        if ($rfpId && ! PaymentRequest::query()->whereKey($rfpId)->exists() && preg_match('#/rfp/'.preg_quote((string) $rfpId, '#').'(?:\b|[/?#])#', $referer)) {
            return redirect()->route('lto.index')->with('success', $prefix.$summary);
        }

        return back()->with('success', $prefix.$summary);
    }
}
