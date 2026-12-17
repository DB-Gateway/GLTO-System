<?php

namespace App\Http\Controllers;

use App\Services\DatabaseBackup;
use App\Services\RecoveryBackup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class DatabaseBackupController extends Controller
{
    public function index(DatabaseBackup $backup, RecoveryBackup $recovery): View
    {
        Gate::authorize('backup-database');

        $snapshots = [];
        $pendingUploads = null;
        try {
            $snapshots = $recovery->snapshots();
            $pendingUploads = $recovery->pendingUploadCount();
        } catch (Throwable $exception) {
            report($exception);
        }

        $perPage = 12;
        $page = min(Paginator::resolveCurrentPage('snapshot_page'), max(1, (int) ceil(count($snapshots) / $perPage)));

        return view('admin.database-backup', [
            'title' => 'Database Backup',
            'tables' => $backup->tableNames(),
            'databaseName' => basename(DB::connection()->getDatabaseName()),
            'driver' => DB::connection()->getDriverName(),
            'pendingUploads' => $pendingUploads,
            'snapshots' => new LengthAwarePaginator(
                array_slice($snapshots, ($page - 1) * $perPage, $perPage),
                count($snapshots),
                $perPage,
                $page,
                ['path' => Paginator::resolveCurrentPath(), 'pageName' => 'snapshot_page', 'fragment' => 'recovery-snapshots'],
            ),
        ]);
    }

    public function downloadRecovery(Request $request, RecoveryBackup $recovery, ?string $snapshot = null): BinaryFileResponse|RedirectResponse
    {
        Gate::authorize('backup-database');

        try {
            $file = $snapshot === null ? $recovery->downloadPendingUploads() : $recovery->download($snapshot);
        } catch (Throwable $exception) {
            report($exception);

            return redirect()->route('admin.database-backup.index')
                ->with('error', 'The recovery archive could not be created. Check the backup storage and try again.');
        }

        if ($file === null && $snapshot === null) {
            return redirect()->route('admin.database-backup.index')
                ->with('error', 'No uploads are waiting for the next backup. Check the latest recovery snapshot.');
        }
        abort_if($file === null, 404);

        Log::notice('Recovery archive downloaded.', [
            'administrator_id' => $request->user()->id,
            'snapshot' => $snapshot,
        ]);

        return $this->privateDownload($file, 'application/zip');
    }

    public function download(Request $request, DatabaseBackup $backup): BinaryFileResponse|RedirectResponse
    {
        Gate::authorize('backup-database');

        $validated = $request->validate([
            'scope' => ['required', Rule::in(['full', 'tables'])],
            'tables' => ['exclude_unless:scope,tables', 'required_if:scope,tables', 'array', 'min:1'],
            'tables.*' => ['required', 'string', 'distinct', Rule::in($backup->tableNames())],
        ], [
            'tables.required_if' => 'Select at least one table to back up.',
            'tables.*.in' => 'One of the selected tables does not exist. Refresh the page and try again.',
        ]);

        try {
            $file = $backup->create($validated['tables'] ?? [], $validated['scope'] === 'full');
        } catch (Throwable $exception) {
            report($exception);

            return redirect()->route('admin.database-backup.index')->withInput()
                ->with('error', 'The database backup could not be created. Please try again or check the server backup configuration.');
        }

        Log::notice('Database backup downloaded.', [
            'administrator_id' => $request->user()->id,
            'scope' => $validated['scope'],
            'tables' => $validated['scope'] === 'tables' ? $validated['tables'] : 'all',
        ]);

        return $this->privateDownload($file, 'application/sql');
    }

    /** @param array{path: string, filename: string} $file */
    private function privateDownload(array $file, string $contentType): BinaryFileResponse
    {
        return response()->download($file['path'], $file['filename'], [
            'Content-Type' => $contentType,
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ])->setPrivate()->deleteFileAfterSend(true);
    }
}
