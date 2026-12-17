@extends('layouts.app')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/database-backup.css') }}?v={{ filemtime(public_path('css/database-backup.css')) }}">
@endpush

@section('content')
@php
    $backupScope = old('scope') === 'tables' ? 'tables' : 'full';
    $selectedTables = array_filter((array) old('tables', []), 'is_string');
@endphp
<div class="database-backup">
    <section class="table-card database-backup-card" id="recovery-snapshots" aria-labelledby="recovery-backup-heading">
        <div class="database-backup-heading">
            <span class="database-backup-icon" aria-hidden="true">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7h6l2 2h10v10H3zM3 7V5h8l2 2h7M12 11v5m-2-2 2 2 2-2"/></svg>
            </span>
            <div>
                <h2 id="recovery-backup-heading">Database and upload recovery</h2>
                <p>Automatic ZIP snapshots every 4 hours (database and files).</p>
            </div>
        </div>

        @if($pendingUploads === null)
            <p class="database-backup-note">Backup storage status is unavailable. Check the server backup configuration.</p>
        @else
            <div class="database-backup-recovery-pending">
                <div>
                    <strong>Temporary upload copies</strong>
                    <p class="database-backup-hint">{{ number_format($pendingUploads) }} {{ Str::plural('copy', $pendingUploads) }} waiting for the next snapshot.</p>
                </div>
                @if($pendingUploads > 0)
                    <form method="POST" action="{{ route('admin.database-backup.pending-uploads') }}" data-loading-skip>
                        @csrf
                        <button type="submit" class="btn btn-secondary">Download Temporary Copies</button>
                    </form>
                @endif
            </div>
        @endif

        @if($snapshots->isNotEmpty())
            <div class="database-backup-snapshot-list" tabindex="0" role="region" aria-label="Recovery snapshot history">
                <table>
                    <thead>
                        <tr><th scope="col">Snapshot created (Manila time)</th><th scope="col">Saved files</th><th scope="col">New upload copies</th><th scope="col">Recovery archive</th></tr>
                    </thead>
                    <tbody>
                        @foreach($snapshots as $snapshot)
                            @php($createdAt = \Illuminate\Support\Carbon::parse($snapshot['created_at'])->setTimezone('Asia/Manila')->format('M j, Y g:i A'))
                            <tr>
                                <th scope="row"><time datetime="{{ $snapshot['created_at'] }}">{{ $createdAt }}</time></th>
                                <td>
                                    {{ number_format($snapshot['file_count']) }}
                                    @if(!empty($snapshot['missing_file_count']))
                                        <span class="database-backup-missing-files">{{ number_format($snapshot['missing_file_count']) }} missing</span>
                                    @endif
                                </td>
                                <td>{{ number_format($snapshot['upload_count']) }}</td>
                                <td>
                                    <form method="POST" action="{{ route('admin.database-backup.snapshot', $snapshot['id']) }}" data-loading-skip>
                                        @csrf
                                        <button type="submit" class="btn btn-secondary" aria-label="Download ZIP for {{ $createdAt }}">Download ZIP</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if($snapshots->hasPages())
                <nav class="database-backup-snapshot-pages" aria-label="Recovery snapshot pages">
                    @if($snapshots->previousPageUrl())
                        <a class="btn btn-secondary" href="{{ $snapshots->previousPageUrl() }}">Newer</a>
                    @endif
                    <span>Page {{ $snapshots->currentPage() }} of {{ $snapshots->lastPage() }}</span>
                    @if($snapshots->nextPageUrl())
                        <a class="btn btn-secondary" href="{{ $snapshots->nextPageUrl() }}">Older</a>
                    @endif
                </nav>
            @endif
        @elseif($pendingUploads !== null)
            <p class="database-backup-note">Recovery snapshots will appear here after the first completed backup.</p>
        @endif
    </section>

    <section class="table-card database-backup-card" aria-labelledby="backup-heading">
        <div class="database-backup-heading">
            <span class="database-backup-icon" aria-hidden="true">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v7c0 1.7 3.6 3 8 3m8-10v6M4 12v7c0 1.7 3.6 3 8 3m4-7 3-3 3 3m-3-3v9"/></svg>
            </span>
            <div>
                <h2 id="backup-heading">Download a database backup</h2>
                <p>Export database as SQL.</p>
            </div>
        </div>

        <dl class="database-backup-details">
            <div><dt>Database</dt><dd>{{ $databaseName }}</dd></div>
            <div><dt>Available tables</dt><dd>{{ count($tables) }}</dd></div>
            <div><dt>File format</dt><dd>.sql</dd></div>
        </dl>

        <form method="POST" action="{{ route('admin.database-backup.download') }}" id="database-backup-form" data-loading-skip aria-describedby="backup-download-note">
            @csrf
            <fieldset class="database-backup-scope">
                <legend>What would you like to back up?</legend>
                <label class="database-backup-option">
                    <input type="radio" name="scope" value="full" @checked($backupScope === 'full') aria-controls="backup-table-selection">
                    <span><strong>Whole database</strong><span>Include all tables, user accounts, settings, and processing records.</span></span>
                </label>
                <label class="database-backup-option">
                    <input type="radio" name="scope" value="tables" @checked($backupScope === 'tables') aria-controls="backup-table-selection">
                    <span><strong>Selected tables</strong><span>Choose one or more tables to include in the backup.</span></span>
                </label>
            </fieldset>

            <fieldset id="backup-table-selection" class="database-backup-selection">
                <legend>Select tables</legend>
                <p class="database-backup-hint">Applies to Selected tables.</p>
                @if(count($tables))
                <div class="database-backup-selection-toolbar">
                    <span id="backup-selection-count" role="status" aria-live="polite">{{ count(array_intersect($tables, $selectedTables)) }} of {{ count($tables) }} selected</span>
                    <div id="backup-selection-actions" hidden>
                        <button type="button" class="btn btn-secondary" id="backup-select-all">Select all</button>
                        <button type="button" class="btn btn-secondary" id="backup-clear-all">Clear</button>
                    </div>
                </div>
                <div class="database-backup-table-list">
                    @foreach($tables as $table)
                    <label class="database-backup-table">
                        <input type="checkbox" name="tables[]" value="{{ $table }}" @checked(in_array($table, $selectedTables, true))>
                        <span>{{ $table }}</span>
                    </label>
                    @endforeach
                </div>
                @else
                <p class="database-backup-hint">No tables are available in this database.</p>
                @endif
            </fieldset>

            <div class="database-backup-note">
                <strong>Included in the SQL file</strong>
                <p>SQL structure and records only.</p>
            </div>

            <div class="database-backup-footer">
                <button type="submit" class="btn btn-primary">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M5 17v4h14v-4"/></svg>
                    Back Up Database
                </button>
                <p id="backup-download-note">Your download will begin when the backup is ready.</p>
            </div>
        </form>
    </section>
</div>
@endsection

@push('scripts')
<script>
(() => {
    'use strict';
    const form = document.getElementById('database-backup-form');
    const selection = document.getElementById('backup-table-selection');
    const checkboxes = Array.from(selection.querySelectorAll('input[type="checkbox"]'));
    const count = document.getElementById('backup-selection-count');
    const actions = document.getElementById('backup-selection-actions');

    function updateSelection() {
        const selected = checkboxes.filter(checkbox => checkbox.checked).length;
        if (count) count.textContent = `${selected} of ${checkboxes.length} selected`;
        if (checkboxes[0]) checkboxes[0].setCustomValidity('');
    }

    function updateScope(userChanged = false) {
        const selectedTables = form.elements.scope.value === 'tables';
        selection.hidden = !selectedTables;
        selection.disabled = !selectedTables;
        updateSelection();
        if (userChanged && selectedTables) {
            window.GLSViewSnap?.snap?.(selection, { block: 'nearest' });
        }
    }

    form.querySelectorAll('input[name="scope"]').forEach(radio => radio.addEventListener('change', () => updateScope(true)));
    checkboxes.forEach(checkbox => checkbox.addEventListener('change', updateSelection));
    if (actions) {
        actions.hidden = false;
        document.getElementById('backup-select-all').addEventListener('click', () => {
            checkboxes.forEach(checkbox => { checkbox.checked = true; });
            updateSelection();
        });
        document.getElementById('backup-clear-all').addEventListener('click', () => {
            checkboxes.forEach(checkbox => { checkbox.checked = false; });
            updateSelection();
        });
    }
    form.addEventListener('submit', event => {
        if (form.elements.scope.value === 'tables' && checkboxes.length && !checkboxes.some(checkbox => checkbox.checked)) {
            event.preventDefault();
            window.GLSViewSnap?.snap?.(selection, { block: 'center' });
            checkboxes[0].setCustomValidity('Select at least one table to back up.');
            checkboxes[0].reportValidity();
        }
    });
    updateScope(false);
})();
</script>
@endpush
