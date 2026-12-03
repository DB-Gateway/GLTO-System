<details class="import-draft-control no-print {{ $draftControlClass ?? '' }}" data-import-draft-control @if(session('existing_vehicle_import')) open @endif>
    <summary class="import-draft-toggle" aria-label="Draft: {{ count($importDrafts) }} saved import drafts" aria-controls="savedImportDrafts">
        <span>Draft</span>
        <strong data-import-draft-count>{{ count($importDrafts) }}</strong>
    </summary>
    <section class="import-draft-panel" id="savedImportDrafts" aria-labelledby="savedImportDraftsTitle">
        <div class="import-draft-panel-heading">
            <h2 id="savedImportDraftsTitle">Saved drafts <span>{{ count($importDrafts) }}</span></h2>
            <button type="button" class="import-draft-panel-close" data-close-import-drafts aria-label="Close saved drafts">&times;</button>
        </div>
        <ul class="import-draft-list">
            @foreach($importDrafts as $savedDraft)
                <li class="import-draft-item" @if(session('existing_vehicle_import') === $savedDraft['token']) data-existing-import-draft @endif>
                    <h3>{{ $savedDraft['name'] }}</h3>
                    @if(session('existing_vehicle_import') === $savedDraft['token'])
                        <p class="import-draft-duplicate-notice" role="alert">A saved draft for this filename already exists. Would you like to continue it? Your saved progress has been kept.</p>
                    @endif
                    <p>Draft #{{ $savedDraft['id'] }} &middot; {{ number_format($savedDraft['row_count']) }} vehicle(s)</p>
                    <p class="import-draft-expiry">Until {{ \Carbon\Carbon::createFromTimestamp($savedDraft['expires_at'])->timezone('Asia/Manila')->format('M d, Y g:i A') }} (PH)</p>
                    <div class="import-draft-item-actions">
                        <a class="btn btn-primary btn-sm" data-continue-import href="{{ route('lto.import.review', ['token' => $savedDraft['token']]) }}" @if(($token ?? null) === $savedDraft['token']) aria-current="page" @endif>Continue import</a>
                        <form method="POST" action="{{ route('lto.import.cancel') }}">
                            @csrf
                            <input type="hidden" name="token" value="{{ $savedDraft['token'] }}">
                            @if(request()->routeIs('dashboard'))<input type="hidden" name="return_to" value="dashboard">@endif
                            <button type="submit" class="btn btn-secondary btn-sm">Cancel import</button>
                        </form>
                    </div>
                </li>
            @endforeach
        </ul>
    </section>
</details>
