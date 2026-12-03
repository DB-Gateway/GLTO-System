@can('administer-processing-records')
    @php
        $adminRequestUndoTarget = app(\App\Services\AdminRecordMaintenance::class)->undoTarget($rfp);
        $adminRequestReference = $rfp->request_series_code ?: $rfp->rfp_number;
        $adminRequestStateToken = ($adminStateTokens ?? [])[$rfp->id]
            ?? app(\App\Services\AdminRecordMaintenance::class)->stateToken($rfp);
    @endphp
    @if($adminRequestUndoTarget !== null)
        <form method="POST" action="{{ route('rfp.undo', $rfp) }}" class="no-print" style="margin:0"
            data-confirm="Undo the last processing step for {{ $adminRequestReference }} and return it to {{ $adminRequestUndoTarget }}? This applies to every vehicle in this request. Existing files will be kept."
            data-confirm-title="Undo last processing step?" data-confirm-accept="Undo step" data-confirm-tone="warning" data-confirm-password>
            @csrf
            <input type="hidden" name="state_token" value="{{ $adminRequestStateToken }}">
            <button type="submit" class="btn btn-secondary" title="Return {{ $adminRequestReference }} to {{ $adminRequestUndoTarget }}" aria-label="Undo last processing step for request {{ $adminRequestReference }}">Undo Last Step</button>
        </form>
    @endif
    @if($showRemoval ?? false)
        <form method="POST" action="{{ route('rfp.destroy', $rfp) }}" class="no-print" style="margin:0"
            data-confirm-password
            data-confirm="Permanently remove request {{ $adminRequestReference }} and its attached documents? The vehicle records will remain. Any linked short payment requests must be removed first. This cannot be undone."
            data-confirm-title="Remove request?" data-confirm-accept="Remove request" data-confirm-tone="danger">
            @csrf
            @method('DELETE')
            <input type="hidden" name="state_token" value="{{ $adminRequestStateToken }}">
            <button type="submit" class="btn btn-secondary" style="color:#dc2626" aria-label="Remove request {{ $adminRequestReference }}">Remove Request</button>
        </form>
    @endif
@endcan
