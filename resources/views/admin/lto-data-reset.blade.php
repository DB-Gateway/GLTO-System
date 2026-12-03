@extends('layouts.app')

@section('content')
@php($selectedTargets = (array) old('reset_targets', [\App\Services\ResetLtoData::TARGET_ALL]))
<div style="max-width: 900px; margin: 0 auto;">
    <div class="table-card" id="lto-reset-counts-card" style="padding: 24px; margin-bottom: 20px;">
        <h2 style="margin: 0 0 14px; font-size: 16px; color: #0f172a;">Current operational data</h2>
        <p style="font-size: 13px; color: #64748b; line-height: 1.6;">Choose which data to reset across all branches. A full reset also clears notification inboxes and leftover upload files, and restarts LTO numbering at 1.</p>
        <dl style="margin: 16px 0;">
            @foreach($counts as $label => $count)
                <div style="display: flex; justify-content: space-between; gap: 16px; padding: 10px 0; border-bottom: 1px solid var(--line); font-size: 13px;">
                    <dt>{{ $label }}</dt>
                    <dd style="margin: 0; font-weight: 800;">{{ number_format($count) }}</dd>
                </div>
            @endforeach
        </dl>
        <div style="background: #f0fdf4; border: 1px solid #bbf7d0; color: #166534; padding: 14px; border-radius: 8px; font-size: 13px; line-height: 1.6;">
            <strong>Information kept</strong>
            <ul style="margin: 6px 0 0; padding-left: 20px;">
                <li>All user accounts, usernames, emails, passwords, roles, and access settings</li>
                <li>Model fee masterlist and automatic fee lookup</li>
                <li>Brand and branch dropdown options, region lists, and processor choices</li>
                <li>Database tables, columns, relationships, and system settings</li>
            </ul>
        </div>
    </div>

    <div class="table-card" style="padding: 24px; border-color: #fca5a5;">
        <h2 style="margin: 0 0 12px; font-size: 16px; color: #991b1b;">Confirm permanent reset</h2>
        <p id="reset-warning" style="font-size: 13px; color: #991b1b; line-height: 1.6; margin-bottom: 20px;">This action cannot be undone. Export any LTO records and download any uploaded documents you need to keep before continuing. After the reset, active LTO Staff can encode new vehicles and create payment requests.</p>
        <div style="display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 20px;">
            <a href="{{ route('lto.export', ['format' => 'xlsx']) }}" class="btn btn-secondary" data-loading-skip>Export LTO Records</a>
            <a href="{{ route('lto.index') }}" class="btn btn-secondary">Review Payment Requests</a>
        </div>
        <form method="POST" action="{{ route('admin.lto-data-reset.destroy') }}" data-snap-on-submit="#lto-reset-counts-card" aria-describedby="reset-warning">
            @csrf
            @method('DELETE')
            <fieldset style="margin: 0 0 20px; padding: 14px; border: 1px solid var(--line); border-radius: 8px;">
                <legend style="padding: 0 6px; font-size: 13px; font-weight: 800; color: #0f172a;">What should be reset?</legend>
                <p style="margin: 0 0 12px; font-size: 12px; color: #64748b; line-height: 1.5;">Select one or more specific items, or choose All operational LTO data by itself.</p>
                <div style="display: grid; gap: 10px;">
                    @foreach($targets as $value => $target)
                    <label style="display: flex; align-items: flex-start; gap: 10px; padding: 11px; border: 1px solid {{ $value === \App\Services\ResetLtoData::TARGET_ALL ? '#fca5a5' : 'var(--line)' }}; border-radius: 7px; cursor: pointer;">
                        <input type="checkbox" name="reset_targets[]" value="{{ $value }}" @checked(in_array($value, $selectedTargets, true)) data-reset-target="{{ $value }}" style="margin-top: 3px;">
                        <span>
                            <strong style="display: block; font-size: 13px; color: #0f172a;">{{ $target['title'] }}</strong>
                            <span style="display: block; margin-top: 3px; font-size: 12px; line-height: 1.45; color: #64748b;">{{ $target['description'] }}</span>
                        </span>
                    </label>
                    @endforeach
                </div>
            </fieldset>
            <div style="max-width: 420px; margin-bottom: 16px;">
                <label for="reset-password" style="font-size: 12px; font-weight: 700; display: block; margin-bottom: 6px;">Your current administrator password</label>
                <input id="reset-password" type="password" name="password" class="form-control" autocomplete="current-password" required>
            </div>
            <div style="max-width: 420px; margin-bottom: 20px;">
                <label for="reset-confirmation" style="font-size: 12px; font-weight: 700; display: block; margin-bottom: 6px;">Type <strong>RESET LTO DATA</strong> to confirm</label>
                <input id="reset-confirmation" type="text" name="confirmation" class="form-control" autocomplete="off" spellcheck="false" required pattern="RESET LTO DATA">
            </div>
            <div style="display: flex; flex-wrap: wrap; gap: 10px;">
                <button type="submit" class="btn btn-primary">Permanently Reset Selected Data</button>
                <x-back-link :fallback="route('dashboard')">Cancel</x-back-link>
            </div>
        </form>
    </div>
</div>
@endsection

@push('scripts')
<script>
(() => {
    const all = document.querySelector('[data-reset-target="all"]');
    const specific = Array.from(document.querySelectorAll('[data-reset-target]:not([data-reset-target="all"])'));
    if (!all) return;

    all.addEventListener('change', () => {
        if (all.checked) specific.forEach(input => { input.checked = false; });
    });
    specific.forEach(input => input.addEventListener('change', () => {
        if (input.checked) all.checked = false;
    }));
})();
</script>
@endpush
