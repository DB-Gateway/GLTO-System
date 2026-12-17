<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Change Your Password | Gateway New Vehicle Registration System</title>
    <link rel="icon" type="image/png" href="{{ asset('images/G-logo-no-bg.png') }}">
    <link rel="stylesheet" href="{{ asset('css/gls.css') }}?v={{ filemtime(public_path('css/gls.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/password-change.css') }}?v={{ filemtime(public_path('css/password-change.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/app-version.css') }}?v={{ filemtime(public_path('css/app-version.css')) }}">
    @include('layouts.system-dialogs')
    <script src="{{ asset('js/password-change.js') }}?v={{ filemtime(public_path('js/password-change.js')) }}" defer></script>
</head>
<body class="password-change-page">
    <div class="password-change-brand" aria-hidden="true">
        <img src="{{ asset('images/no-bg-gateway-logo-black.png') }}" alt="">
        <p>NEW VEHICLE REGISTRATION SYSTEM</p>
    </div>

    <dialog open id="requiredPasswordModal" class="password-change-dialog" aria-modal="true" aria-labelledby="passwordChangeTitle" aria-describedby="passwordChangeDescription">
        <div class="password-change-heading">
            <span class="password-change-kicker">Account security</span>
            <h1 id="passwordChangeTitle">Change your password</h1>
            <p id="passwordChangeDescription">Your account is new or your password was reset. Choose a new password before continuing.</p>
        </div>
        <form method="POST" action="{{ route('password.update') }}" class="password-change-form">
            @csrf
            @method('PUT')
            <p class="password-change-account">Signed in as <strong>{{ auth()->user()->name }}</strong></p>
            @if($errors->updatePassword->any())
                <div class="password-change-errors" role="alert">
                    @foreach($errors->updatePassword->all() as $message)
                        <p>{{ $message }}</p>
                    @endforeach
                </div>
            @endif
            <div class="password-change-field">
                <label for="temporaryPassword">Current / temporary password</label>
                <input id="temporaryPassword" name="current_password" type="password" class="form-control" autocomplete="current-password" required autofocus>
            </div>
            <div class="password-change-field">
                <label for="newPassword">New password</label>
                <input id="newPassword" name="password" type="password" class="form-control" autocomplete="new-password" minlength="8" aria-describedby="passwordRequirements" required>
                <p id="passwordRequirements">Use at least 8 characters and a different password from your temporary one.</p>
            </div>
            <div class="password-change-field">
                <label for="confirmNewPassword">Confirm new password</label>
                <input id="confirmNewPassword" name="password_confirmation" type="password" class="form-control" autocomplete="new-password" minlength="8" required>
            </div>
            <div class="password-change-actions">
                <button type="submit" form="passwordChangeLogout" class="btn btn-secondary">Log Out</button>
                <button type="submit" class="btn btn-primary">Change Password</button>
            </div>
        </form>
        <form id="passwordChangeLogout" method="POST" action="{{ route('logout') }}" data-logout-form data-csrf-url="{{ route('logout.csrf-token', absolute: false) }}" hidden>@csrf</form>
    </dialog>
    <x-app-version />
</body>
</html>
