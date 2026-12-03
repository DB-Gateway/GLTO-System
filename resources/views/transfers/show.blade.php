@extends('layouts.app')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/rfp.css') }}?v={{ filemtime(public_path('css/rfp.css')) }}">
<link rel="stylesheet" href="{{ asset('css/vehicle-form.css') }}?v={{ filemtime(public_path('css/vehicle-form.css')) }}">
<link rel="stylesheet" href="{{ asset('css/transfers.css') }}?v={{ filemtime(public_path('css/transfers.css')) }}">
<link rel="stylesheet" href="{{ asset('css/transfer-show.css') }}?v={{ filemtime(public_path('css/transfer-show.css')) }}">
@endpush

@section('content')
@include('transfers._show-content', ['embedded' => false])
<x-document-viewer context="transfer" />
@endsection
