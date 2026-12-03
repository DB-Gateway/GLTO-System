@extends('layouts.app')
@push('styles')
<link rel="stylesheet" href="{{ asset('css/rfp.css') }}?v={{ filemtime(public_path('css/rfp.css')) }}">
<link rel="stylesheet" href="{{ asset('css/rfp-timeline.css') }}?v={{ filemtime(public_path('css/rfp-timeline.css')) }}">
@endpush
@section('content')
<div class="rfp-page">
    <div class="rfp-page-heading timeline-page-heading">
        <div class="rfp-actions">
            <a href="{{ route('rfp.export.list', array_merge(['scope' => 'timeline'], request()->only(['timeline_area', 'timeline_status', 'timeline_search']))) }}" class="btn btn-secondary" id="timelineExportLink" data-loading-skip>Export</a>
        </div>
    </div>

    <div id="timeline-panel" role="region" aria-label="Processing Timeline">
        @include('rfp._timeline')
    </div>
</div>
@endsection
@push('scripts')
<script src="{{ asset('js/rfp-timeline.js') }}?v={{ filemtime(public_path('js/rfp-timeline.js')) }}" defer></script>
@endpush
