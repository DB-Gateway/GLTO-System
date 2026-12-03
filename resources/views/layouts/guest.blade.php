<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ config('app.name', 'Gateway New Vehicle Registration System') }}</title>
    <link rel="icon" type="image/png" href="{{ asset('images/G-logo-no-bg.png') }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/login-des.css') }}?v={{ filemtime(public_path('css/login-des.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/app-version.css') }}?v={{ filemtime(public_path('css/app-version.css')) }}">
    @include('layouts.system-dialogs')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
    <div class="ambient-lines" aria-hidden="true">
        <span class="beam beam-red beam-red-one"></span>
        <span class="beam beam-red beam-red-two"></span>
        <span class="beam beam-red beam-red-three"></span>
        <span class="beam beam-blue beam-blue-one"></span>
        <span class="beam beam-red beam-red-four"></span>
        <span class="beam beam-red beam-red-five"></span>
    </div>

    <main class="login-shell">
        <section class="login-card" style="width: min(440px, 100%);">
            <header class="login-header">
                <a class="brand-wordmark" href="{{ url('/') }}" aria-label="Gateway New Vehicle Registration System home">
                    <img src="{{ asset('images/no-bg-gateway-logo.png') }}" alt="Gateway">
                </a>
                <p class="brand-kicker">Gateway New Vehicle Registration System</p>
            </header>

            <div style="margin-top: 16px;">
                {{ $slot }}
            </div>

            <p class="copyright">© {{ date('Y') }} Gateway Motors. All Rights Reserved.</p>
        </section>
    </main>
    <x-app-version />
</body>
</html>
