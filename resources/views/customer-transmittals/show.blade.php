@extends('layouts.app')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/rfp-watermark.css') }}?v={{ filemtime(public_path('css/rfp-watermark.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/rfp.css') }}?v={{ filemtime(public_path('css/rfp.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/vehicle-form.css') }}?v={{ filemtime(public_path('css/vehicle-form.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/customer-transmittal.css') }}?v={{ filemtime(public_path('css/customer-transmittal.css')) }}">
@endpush

@push('scripts')
    <script src="{{ asset('js/customer-transmittal-upload.js') }}?v={{ filemtime(public_path('js/customer-transmittal-upload.js')) }}" defer></script>
@endpush

@section('content')
@include('customer-transmittals._show-content', ['embedded' => false])
<x-document-viewer context="rfp" />
@endsection
