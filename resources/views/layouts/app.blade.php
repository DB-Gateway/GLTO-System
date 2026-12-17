@php
    $isModalEmbed = request()->boolean('modal');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'Dashboard' }} | Gateway New Vehicle Registration System</title>
    <link rel="icon" type="image/png" href="{{ asset('images/G-logo-no-bg.png') }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link rel="preload" as="style" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" onload="this.onload=null;this.rel='stylesheet'">
    <noscript><link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet"></noscript>
    <link rel="stylesheet" href="{{ asset('css/gls.css') }}?v={{ file_exists(public_path('css/gls.css')) ? filemtime(public_path('css/gls.css')) : time() }}">
    <link rel="stylesheet" href="{{ asset('css/gateway-shell.css') }}?v={{ filemtime(public_path('css/gateway-shell.css')) }}">
    @unless($isModalEmbed)
        <link rel="stylesheet" href="{{ asset('css/notifications.css') }}?v={{ filemtime(public_path('css/notifications.css')) }}">
    @endunless
    <link rel="stylesheet" href="{{ asset('css/app-version.css') }}?v={{ filemtime(public_path('css/app-version.css')) }}">
    @unless($isModalEmbed)
        <script src="{{ asset('js/gateway-shell.js') }}?v={{ filemtime(public_path('js/gateway-shell.js')) }}" defer></script>
        <script src="{{ asset('js/back-navigation.js') }}?v={{ filemtime(public_path('js/back-navigation.js')) }}" data-app-root="{{ url('/') }}" data-request-method="{{ request()->method() }}" data-table-url="{{ route('lto.index') }}" data-transfer-table-url="{{ route('transfers.index') }}" data-transmittal-table-url="{{ route('customer-transmittals.index') }}" @if(session('back_navigation_table')) data-completed-table="{{ session('back_navigation_table') }}" @endif defer></script>
    @endunless
    @if(!empty($importDrafts))
        <link rel="stylesheet" href="{{ asset('css/import-drafts.css') }}?v={{ filemtime(public_path('css/import-drafts.css')) }}">
        <script src="{{ asset('js/import-drafts.js') }}?v={{ filemtime(public_path('js/import-drafts.js')) }}" defer></script>
    @endif
    @include('layouts.system-dialogs')
    @stack('styles')
    <link rel="stylesheet" href="{{ asset('css/table-system.css') }}?v={{ filemtime(public_path('css/table-system.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/view-snap.css') }}?v={{ filemtime(public_path('css/view-snap.css')) }}">
    <script src="{{ asset('js/view-snap.js') }}?v={{ filemtime(public_path('js/view-snap.js')) }}" defer></script>
    <script src="{{ asset('js/floating-save-all.js') }}?v={{ filemtime(public_path('js/floating-save-all.js')) }}" defer></script>
    <script src="{{ asset('js/upload-drafts.js') }}?v={{ filemtime(public_path('js/upload-drafts.js')) }}" data-upload-drafts-user="{{ auth()->id() }}" defer></script>
</head>
<body @if($isModalEmbed) class="gls-modal-embed" @endif>
    @php
        $user = auth()->user();
        $currentRoute = request()->route()?->getName();
        $activeRfpForAlert = $rfp ?? ($rfpSection['rfp'] ?? null);
        $showSuccessAlert = session('success')
            && ! ($currentRoute === 'rfp.show' && $activeRfpForAlert && $activeRfpForAlert->isFinished());
        $topbarTitle = match ($currentRoute) {
            'dashboard' => 'Overview & Operations Status',
            'lto.index' => 'Vehicles and Payment Requests',
            'lto.create' => 'Add Vehicle',
            'lto.edit' => 'Edit Vehicle - CS #' . ($record->cs_no ?? ''),
            'lto.show' => 'CS #' . ($record->cs_no ?? ''),
            'lto.import.review' => 'Review Importing Record(s)',
            'customer-transmittals.index' => 'Transmittals',
            'customer-transmittals.create' => 'Create Transmittal',
        'admin.activity-logs.index' => 'Activity Logs',
            'customer-transmittals.show', 'customer-transmittals.print' => 'Transmittal Form',
            'rfp.timeline' => 'Processing Timeline',
            'rfp.create' => ($isRegistration ?? true) ? 'New RFP Registration' : 'New RFP Short Payment',
            'rfp.show' => ($rfp ?? ($rfpSection['rfp'] ?? null))?->request_series_code ?? 'Request Details',
            'rfp.import' => 'Import a payment request PDF',
            'transfers.index' => 'Area Transfer Processing',
            'transfers.show' => 'Transfer Details'.(isset($record) && $record ? ' - CS #'.$record->cs_no : ''),
            'fees.index' => 'Schedule of Fees',
            'users.index' => 'User Accounts & Role Permissions',
            'admin.lto-data-reset.index' => 'Reset LTO Data',
            'profile.edit' => 'My Profile',
            default => $title ?? 'Gateway New Vehicle Registration System',
        };
    @endphp

    <div class="gateway-shell" id="gatewayShell">
        @unless($isModalEmbed)
            @include('layouts.gateway-navigation')
        @endunless

        <div class="gateway-main">
            @unless($isModalEmbed)
            <header class="gateway-topbar no-print">
                <h1 class="gateway-topbar-title">{{ $topbarTitle }}</h1>
                <div class="gateway-topbar-account">
                    @include('layouts.notifications')
                    <a href="{{ route('profile.edit') }}" class="gateway-user" title="Open My Profile">
                        <div class="gateway-user-avatar">
                            @if ($user->profilePhotoUrl())
                            <span style="display: none;">{{ mb_strtoupper(mb_substr($user->name, 0, 1)) }}</span>
                            <img src="{{ $user->profilePhotoUrl() }}" alt="{{ $user->name }}"
                                onerror="this.previousElementSibling.style.display='inline'; this.remove();">
                            @else
                            {{ mb_strtoupper(mb_substr($user->name, 0, 1)) }}
                            @endif
                        </div>
                        <div>
                            <p class="gateway-user-name">{{ $user->name }}</p>
                            <p class="gateway-user-role">{{ $user->roleLabel() }}</p>
                        </div>
                    </a>
                </div>
            </header>
            @endunless
            <!-- Alerts -->
            @if ($showSuccessAlert || session('error') || ($errors->any() && !View::hasSection('registrationUploadErrorsHandled')))
            <div class="no-print" style="padding: 16px 24px 0;">
                @if ($showSuccessAlert)
                    <div style="background: #dcfce7; border: 1px solid #86efac; color: #166534; padding: 12px 16px; border-radius: 8px; font-size: 13px; display: flex; align-items: center; gap: 8px; margin-bottom: 12px;">
                        <svg width="20" height="20" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                        <span>{{ session('success') }}</span>
                    </div>
                @endif

                @if (session('error'))
                    <div style="background: #fee2e2; border: 1px solid #fca5a5; color: #991b1b; padding: 12px 16px; border-radius: 8px; font-size: 13px; display: flex; align-items: center; gap: 8px; margin-bottom: 12px;">
                        <svg width="20" height="20" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
                        <span>{{ session('error') }}</span>
                    </div>
                @endif

                @if ($errors->any() && !View::hasSection('registrationUploadErrorsHandled'))
                    <div style="background: #fee2e2; border: 1px solid #fca5a5; color: #991b1b; padding: 12px 16px; border-radius: 8px; font-size: 13px; margin-bottom: 12px;">
                        <strong>Please check the following errors:</strong>
                        <ul style="margin: 6px 0 0 20px; padding: 0;">
                            @foreach ($errors->all() as $err)
                                <li>{{ $err }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>
            @endif

            <main class="gateway-page gls-content" data-loading-region>
                @unless($isModalEmbed)
                <section class="notification-prompt no-print" id="browserPushPrompt" hidden aria-label="Enable desktop notifications" data-loading-exempt>
                    <span>Get Gateway New Vehicle Registration System alerts on this device even when this tab is closed.</span>
                    <div>
                        <button type="button" data-push-enable>Enable notifications</button>
                        <button type="button" data-push-dismiss>Not now</button>
                    </div>
                    <small data-push-prompt-status role="status"></small>
                </section>
                @endunless
                {{ $slot ?? '' }}
                @yield('content')
            </main>
        </div>
    </div>
    @php
        $tableLayoutConfig = [
            'userId' => auth()->id(),
            'preferences' => auth()->user()->table_preferences ?? [],
            'saveUrl' => route('profile.table-preferences.update', ['table' => '__table__']),
        ];
    @endphp
    <script type="application/json" id="table-layout-config">@json($tableLayoutConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)</script>
    <script src="{{ asset('js/lto-table-columns.js') }}?v={{ filemtime(public_path('js/lto-table-columns.js')) }}" defer></script>
    <script src="{{ asset('js/clickable-rows.js') }}?v={{ filemtime(public_path('js/clickable-rows.js')) }}" defer></script>
    @unless($isModalEmbed)
        @include('layouts.browser-push')
        @if(PHP_SAPI !== 'cli-server')
        <script type="speculationrules">{"prefetch":[{"where":{"selector_matches":"a.gateway-menu-link, a.unified-stat, .pagination a, a.page-link"},"eagerness":"conservative"}]}</script>
        @endif
    @endunless
    @stack('scripts')
</body>
</html>
