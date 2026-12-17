<button type="button" class="gateway-mobile-menu-button no-print" id="mobileMenuButton"
    aria-label="Open navigation" aria-expanded="false" aria-controls="gatewaySidebar">&#9776;</button>
<button type="button" class="gateway-mobile-menu-overlay no-print" id="mobileMenuOverlay"
    aria-label="Close navigation" tabindex="-1"></button>
<aside class="gateway-sidebar no-print" id="gatewaySidebar" data-loading-exempt>
    <div class="gateway-sidebar-top">
        <x-app-version placement="sidebar" />
        <button type="button" class="gateway-collapse-button" id="sidebarCollapseButton"
            title="Hide or show sidebar" aria-label="Hide or show sidebar" aria-controls="gatewaySidebar" aria-expanded="true">☰</button>

        <div class="gateway-brand-panel">
            <a href="{{ route('dashboard') }}" class="gateway-brand-link">
                <img class="gateway-brand-badge" src="{{ asset('images/gateway-logo.png') }}" alt="Gateway">
                <span class="gateway-brand-system">NEW VEHICLE REGISTRATION SYSTEM</span>
            </a>
        </div>
    </div>

    <nav class="gateway-menu" aria-label="Main navigation">
        <span class="gateway-menu-label">MAIN MENU</span>

        <a class="gateway-menu-link {{ request()->routeIs('dashboard') ? 'is-active' : '' }}"
            href="{{ route('dashboard') }}" title="Dashboard" @if(request()->routeIs('dashboard')) aria-current="page" @endif>
            <span class="gateway-menu-icon" aria-hidden="true">⌂</span>
            <span>Dashboard</span>
        </a>

        @php
            $resolvedNavContext = \App\Support\NavigationContext::resolveActiveTab(request(), auth()->user());
            $isCombinedTableActive = (request()->routeIs('lto.*') || request()->routeIs('rfp.*')) && $resolvedNavContext === null;
            $isTransfersActive = request()->routeIs('transfers.*') || $resolvedNavContext === \App\Support\NavigationContext::TRANSFERS;
            $isTransmittalsActive = request()->routeIs('customer-transmittals.*') || $resolvedNavContext === \App\Support\NavigationContext::TRANSMITTALS;
        @endphp

        <a class="gateway-menu-link {{ $isCombinedTableActive ? 'is-active' : '' }}"
            href="{{ route('lto.index') }}" title="Vehicles and Payment Requests" @if($isCombinedTableActive) aria-current="page" @endif>
            <span class="gateway-menu-icon" aria-hidden="true">▣</span>
            <span>Vehicle Records</span>
        </a>

        @can('view-area-transfers')
        <a class="gateway-menu-link {{ $isTransfersActive ? 'is-active' : '' }}"
            href="{{ route('transfers.index') }}" title="Area Transfers"
            @if($isTransfersActive) aria-current="page" @endif>
            <span class="gateway-menu-icon" aria-hidden="true">⇄</span>
            <span>Area Transfers</span>
        </a>
        @endcan

        @can('view-customer-transmittals')
        <a class="gateway-menu-link {{ $isTransmittalsActive ? 'is-active' : '' }}"
            href="{{ route('customer-transmittals.index') }}" title="{{ auth()->user()->transmittalLabel() }}s"
            @if($isTransmittalsActive) aria-current="page" @endif>
            <span class="gateway-menu-icon" aria-hidden="true">
                <svg width="18" height="18" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"><path d="M9 12h6"/><path d="M9 16h6"/><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><path d="M14 2v6h6"/></svg>
            </span>
            <span>{{ auth()->user()->transmittalLabel() }}s</span>
        </a>
        @endcan

        @canany(['view-fee-amounts', 'manage-user-accounts', 'backup-database', 'reset-lto-data'])
        <span class="gateway-menu-label">ADMINISTRATION</span>
        @endcanany

        @can('view-fee-amounts')
        <a class="gateway-menu-link {{ request()->routeIs('fees.*') ? 'is-active' : '' }}"
            href="{{ route('fees.index') }}" title="Schedule of Fees"
            @if(request()->routeIs('fees.*')) aria-current="page" @endif>
            <span class="gateway-menu-icon" aria-hidden="true">◎</span>
            <span>Schedule of Fees</span>
        </a>
        @endcan

        @can('manage-user-accounts')
        <a class="gateway-menu-link {{ request()->routeIs('users.*') ? 'is-active' : '' }}"
            href="{{ route('users.index') }}" title="User Accounts"
            @if(request()->routeIs('users.*')) aria-current="page" @endif>
            <span class="gateway-menu-icon" aria-hidden="true">♙</span>
            <span>User Accounts</span>
        </a>
        @endcan

        @can('administer-processing-records')
        <a class="gateway-menu-link {{ request()->routeIs('admin.activity-logs.*') ? 'is-active' : '' }}"
            href="{{ route('admin.activity-logs.index') }}" title="Activity Logs"
            @if(request()->routeIs('admin.activity-logs.*')) aria-current="page" @endif>
            <span class="gateway-menu-icon" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M9 5H7a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7a2 2 0 0 0-2-2h-2"/><rect x="9" y="3" width="6" height="4" rx="1"/><path d="M9 12h6M9 16h6"/></svg>
            </span>
            <span>Activity Logs</span>
        </a>
        @endcan

        @can('backup-database')
        <a class="gateway-menu-link {{ request()->routeIs('admin.database-backup.*') ? 'is-active' : '' }}"
            href="{{ route('admin.database-backup.index') }}" title="Database Backup"
            @if(request()->routeIs('admin.database-backup.*')) aria-current="page" @endif>
            <span class="gateway-menu-icon" aria-hidden="true">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v7c0 1.7 3.6 3 8 3m8-10v6M4 12v7c0 1.7 3.6 3 8 3m4-7 3-3 3 3m-3-3v9"/></svg>
            </span>
            <span>Database Backup</span>
        </a>
        @endcan

        @can('reset-lto-data')
        <a class="gateway-menu-link gateway-reset-db-btn {{ request()->routeIs('admin.lto-data-reset.*') ? 'is-active' : '' }}"
            href="{{ route('admin.lto-data-reset.index') }}" title="Reset LTO Data"
            @if(request()->routeIs('admin.lto-data-reset.*')) aria-current="page" @endif>
            <span class="gateway-menu-icon gateway-reset-db-icon" aria-hidden="true">⟲</span>
            <span>Reset LTO Data</span>
        </a>
        @endcan

        <span class="gateway-menu-label">ACCOUNT</span>

        <a class="gateway-menu-link {{ request()->routeIs('profile.*') ? 'is-active' : '' }}"
            href="{{ route('profile.edit') }}" title="My Profile" @if(request()->routeIs('profile.*')) aria-current="page" @endif>
            <span class="gateway-menu-icon" aria-hidden="true">●</span>
            <span>My Profile</span>
        </a>
    </nav>

    <div class="gateway-sidebar-bottom">
        <form method="POST" action="{{ route('logout') }}" id="logoutForm" data-logout-form data-csrf-url="{{ route('logout.csrf-token', absolute: false) }}">
            @csrf
            <button type="submit" class="gateway-logout-button" title="Log Out" aria-label="Log Out">
                <span class="gateway-menu-icon" aria-hidden="true">&larr;</span>
                <span>Log Out</span>
            </button>
        </form>
    </div>
</aside>
