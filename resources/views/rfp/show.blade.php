@extends('layouts.app')
@push('styles')
<link rel="stylesheet" href="{{ asset('css/rfp.css') }}?v={{ filemtime(public_path('css/rfp.css')) }}">
<link rel="stylesheet" href="{{ asset('css/rfp-watermark.css') }}?v={{ filemtime(public_path('css/rfp-watermark.css')) }}">
<link rel="stylesheet" href="{{ asset('css/vehicle-form.css') }}?v={{ filemtime(public_path('css/vehicle-form.css')) }}">
@endpush
@section('content')
@include('rfp._show-content', ['embedded' => false])
@endsection
