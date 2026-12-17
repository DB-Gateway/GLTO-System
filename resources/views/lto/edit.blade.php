@extends('layouts.app')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/rfp.css') }}?v={{ filemtime(public_path('css/rfp.css')) }}">
@endpush

@section('content')
@php
    $composerReturnUrl = !empty($composerReturnParams) ? route('lto.index', $composerReturnParams) : null;
    $navFrom = \App\Support\NavigationContext::resolveActiveTab(request(), auth()->user());
    $navFromParams = $navFrom !== null ? ['from' => $navFrom] : [];
    $editBackFallback = \App\Support\NavigationContext::fallbackIndexRoute(request(), auth()->user());
    $editCancelFallback = route('lto.show', ['record' => $record, ...$navFromParams]);
@endphp
<div style="max-width: 1140px; margin: 0 auto;">
    <div style="margin-bottom: 20px; display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: 14px;">
        <div style="display: flex; flex-wrap: wrap; gap: 8px;">
            <x-back-link :fallback="$editBackFallback" :return-to="$composerReturnUrl" />
        </div>
    </div>

    @include('lto._manual-source-document')
    <div class="table-card" style="padding: 24px;">
        <form method="POST" action="{{ route('lto.update', $record) }}">
            @csrf
            @method('PUT')
            @if($navFrom)
                <input type="hidden" name="from" value="{{ $navFrom }}">
            @endif
            @if($composerReturnUrl)
                <input type="hidden" name="compose_type" value="{{ $composerReturnParams['compose_type'] }}">
                @foreach($composerReturnParams['record_ids'] as $composerRecordId)<input type="hidden" name="record_ids[]" value="{{ $composerRecordId }}">@endforeach
                @if(isset($composerReturnParams['composer_resume']))<input type="hidden" name="composer_resume" value="{{ $composerReturnParams['composer_resume'] }}">@endif
            @endif

            @if($record->shouldShowPhysicalPlate())
                <div class="table-card" style="margin-bottom: 20px; padding: 18px;" data-physical-plate-editor
                     data-saved-value="{{ $record->has_physical_plate ? '1' : '0' }}"
                     data-cs-no="{{ $record->cs_no }}">
                    <label style="font-size: 13px; font-weight: 700; color: #1e293b; display: block; margin-bottom: 8px;">Physical Plate Available <x-vehicle-field-edit-history field="has_physical_plate" :history-details="$fieldEditHistories['has_physical_plate'] ?? []" /></label>
                    <input type="hidden" name="physical_plate_confirmed" value="0" data-physical-plate-confirmed>
                    <div style="display: flex; align-items: center; gap: 10px;">
                        <input type="checkbox" name="has_physical_plate" value="1" id="has_physical_plate_checkbox" data-physical-plate-checkbox @checked(old('has_physical_plate', $record->has_physical_plate))>
                        <input type="text" readonly class="form-control" style="max-width: 300px; background: #f8fafc;" data-physical-plate-status value="{{ old('has_physical_plate', $record->has_physical_plate) ? 'Yes - Physical plate available' : 'No - No physical plate yet' }}">
                    </div>
                </div>
                @push('scripts')
                    <script src="{{ asset('js/lto-physical-plate-edit.js') }}?v={{ filemtime(public_path('js/lto-physical-plate-edit.js')) }}" defer></script>
                @endpush
            @endif
            @include('lto._fields', [
                'showBranchHelp' => false,
                'showPhysicalPlateEditor' => $record->shouldShowPhysicalPlate(),
            ])

            <div style="display: flex; justify-content: flex-end; gap: 10px; border-top: 1px solid var(--line); padding-top: 16px;">
                <x-back-link :fallback="$editCancelFallback" :return-to="$composerReturnUrl">Cancel</x-back-link>
                <button type="submit" class="btn btn-primary" style="padding: 10px 24px;">Save Changes</button>
            </div>
        </form>
    </div>
    @can('manage-vehicle-records')
        @include('lto._imported-registration-replacement')
    @endcan
</div>
@include('components.vehicle-field-edit-history-modal')
@endsection
