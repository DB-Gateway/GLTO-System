<?php

namespace App\Http\Controllers;

use App\Services\DatabaseBackup;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class DatabaseBackupController extends Controller
{
    public function index(DatabaseBackup $backup): View
    {
        Gate::authorize('backup-database');

        return view('admin.database-backup', [
            'title' => 'Database Backup',
            'tables' => $backup->tableNames(),
            'databaseName' => basename(DB::connection()->getDatabaseName()),
            'driver' => DB::connection()->getDriverName(),
        ]);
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

        return response()->download($file['path'], $file['filename'], [
            'Content-Type' => 'application/sql',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ])->setPrivate()->deleteFileAfterSend(true);
    }
}
