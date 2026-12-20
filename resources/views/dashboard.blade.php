@extends('layouts.app')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/rfp.css') }}?v={{ filemtime(public_path('css/rfp.css')) }}">
<link rel="stylesheet" href="{{ asset('css/unified-processing.css') }}?v={{ filemtime(public_path('css/unified-processing.css')) }}">
<style>
    /* Let the cards grow and wrap to fill the available dashboard width. */
    .dashboard-processing-overview.unified-stats {
        display: grid;
        align-items: stretch;
        grid-template-columns: repeat(auto-fit, minmax(min(100%, 220px), 1fr));
        grid-auto-flow: row;
        gap: clamp(4px, 0.6vw, 8px);
        min-width: 0;
        max-width: 100%;
        margin: 0 0 14px;
        padding: 3px 0 6px;
        overflow-x: visible;
    }

    .dashboard-processing-overview.unified-stats .unified-stat {
        /* Reserve enough width for the full formatted count, even in compact mode. */
        width: 100%;
        box-sizing: border-box;
        min-width: max(48px, calc(var(--dashboard-count-digits, 1) * 9px + 14px));
        min-height: clamp(48px, 7vh, 54px);
        padding: clamp(4px, 0.8vh, 6px) clamp(4px, 0.65vw, 10px);
        container: dashboard-stat / inline-size;
        background: #ffffff;
        border: 1px solid var(--line, #e2e8f0);
        border-top: 2.5px solid var(--tone);
        border-radius: 8px;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 6px;
        box-shadow: 0 1px 2px rgba(15, 23, 42, 0.03);
        text-decoration: none;
        position: relative;
        cursor: pointer;
        transition: transform 0.16s ease, box-shadow 0.16s ease, border-color 0.16s ease;
    }

    .dashboard-processing-overview .dashboard-stat-layout {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 6px;
        width: 100%;
        min-width: 0;
    }

    .dashboard-processing-overview.unified-stats .unified-stat:hover,
    .dashboard-processing-overview.unified-stats .unified-stat:focus-visible {
        transform: translateY(-1.5px);
        box-shadow: 0 4px 12px var(--tone-glow, rgba(15, 23, 42, 0.08));
        border-color: var(--tone);
        outline: none;
    }

    .dashboard-processing-overview .unified-stat-copy {
        min-width: 0;
        flex: 1 1 auto;
        display: flex;
        flex-direction: column;
        justify-content: center;
    }

    .dashboard-processing-overview .stat-label {
        font-size: 14px;
        font-weight: 700;
        text-transform: none;
        letter-spacing: 0;
        color: #64748b;
        line-height: 1.15;
        margin: 0 0 2px;
        height: 32px;
        display: -webkit-box;
        -webkit-line-clamp: 2;
        -webkit-box-orient: vertical;
        overflow: hidden;
        word-break: break-word;
        transition: color 0.15s ease;
    }

    .dashboard-processing-overview.unified-stats .unified-stat:hover .stat-label {
        color: var(--tone);
    }

    .dashboard-processing-overview .stat-value {
        font-size: clamp(20px, calc((100cqi - 44px) / var(--dashboard-count-digits, 1)), 26px);
        font-weight: 800;
        color: #0f172a;
        line-height: 1;
        letter-spacing: -0.3px;
        margin: 0;
        white-space: nowrap;
        font-variant-numeric: tabular-nums;
    }

    .dashboard-processing-overview .unified-stat-icon {
        width: 40px;
        height: 40px;
        flex: 0 0 40px;
        border-radius: 10px;
        display: grid;
        place-items: center;
        background: var(--tone-soft);
        color: var(--tone);
        transition: background-color 0.16s ease, color 0.16s ease, transform 0.16s ease;
    }

    .dashboard-processing-overview .unified-stat-icon svg {
        width: 22px;
        height: 22px;
        stroke-width: 1.9;
    }

    .dashboard-processing-overview.unified-stats .unified-stat:hover .unified-stat-icon,
    .dashboard-processing-overview.unified-stats .unified-stat:focus-visible .unified-stat-icon {
        background: var(--tone);
        color: #ffffff;
        transform: scale(1.06);
    }

    /* Vibrant Tone Definitions */
    .dashboard-processing-overview .tone-navy {
        --tone: #0f172a;
        --tone-soft: #f1f5f9;
        --tone-line: #cbd5e1;
        --tone-glow: rgba(15, 23, 42, 0.08);
    }

    .dashboard-processing-overview .tone-teal {
        --tone: #0d9488;
        --tone-soft: #f0fdfa;
        --tone-line: #99f6e4;
        --tone-glow: rgba(13, 148, 136, 0.12);
    }

    .dashboard-processing-overview .tone-red {
        --tone: #e11d48;
        --tone-soft: #fff1f2;
        --tone-line: #fecdd3;
        --tone-glow: rgba(225, 29, 72, 0.12);
    }

    .dashboard-processing-overview .tone-amber {
        --tone: #d97706;
        --tone-soft: #fffbeb;
        --tone-line: #fde68a;
        --tone-glow: rgba(217, 119, 6, 0.12);
    }

    .dashboard-processing-overview .tone-cyan {
        --tone: #0284c7;
        --tone-soft: #f0f9ff;
        --tone-line: #bae6fd;
        --tone-glow: rgba(2, 132, 199, 0.12);
    }

    .dashboard-processing-overview .tone-orange {
        --tone: #ea580c;
        --tone-soft: #fff7ed;
        --tone-line: #fed7aa;
        --tone-glow: rgba(234, 88, 12, 0.12);
    }

    .dashboard-processing-overview .tone-rose {
        --tone: #be123c;
        --tone-soft: #fff1f2;
        --tone-line: #fecdd3;
        --tone-glow: rgba(190, 18, 60, 0.12);
    }

    .dashboard-processing-overview .tone-indigo {
        --tone: #4f46e5;
        --tone-soft: #eef2ff;
        --tone-line: #c7d2fe;
        --tone-glow: rgba(79, 70, 229, 0.12);
    }

    .dashboard-ongoing-card {
        position: relative;
        width: 100%;
        min-width: 0;
        box-sizing: border-box;
        padding: 9px 10px;
        border: 1px solid var(--line, #e2e8f0);
        border-top: 3px solid var(--dashboard-status-tone, #eab308);
        border-radius: 10px;
        background: #ffffff;
        box-shadow: 0 1px 2px rgba(15, 23, 42, 0.03);
        transition: box-shadow .16s ease, border-color .16s ease;
    }

    .dashboard-status-card-primary-link {
        position: absolute;
        inset: 0;
        z-index: 0;
        border-radius: inherit;
    }

    .dashboard-status-card-primary-link:focus-visible {
        outline: 2px solid var(--dashboard-status-tone, #eab308);
        outline-offset: 2px;
    }

    .dashboard-ongoing-card:hover,
    .dashboard-ongoing-card:focus-within {
        border-color: var(--dashboard-status-tone, #eab308);
        box-shadow: 0 4px 12px rgba(15, 23, 42, 0.1);
    }

    .dashboard-status-card--vehicles {
        --dashboard-status-tone: #0f172a;
        --dashboard-status-soft: #f1f5f9;
        --dashboard-status-ink: #334155;
    }

    .dashboard-status-card--request-payment,
    .dashboard-status-card--available-documents {
        --dashboard-status-tone: #0d9488;
        --dashboard-status-soft: #f0fdfa;
        --dashboard-status-ink: #0f766e;
    }

    .dashboard-status-card--transfers {
        --dashboard-status-tone: #7c3aed;
        --dashboard-status-soft: #f5f3ff;
        --dashboard-status-ink: #6d28d9;
    }

    .dashboard-status-card--customer-received {
        --dashboard-status-tone: #0d9488;
        --dashboard-status-soft: #f0fdfa;
        --dashboard-status-ink: #0f766e;
    }

    .dashboard-status-card--original-cr {
        --dashboard-status-tone: #4f46e5;
        --dashboard-status-soft: #eef2ff;
        --dashboard-status-ink: #4338ca;
    }

    .dashboard-ongoing-heading {
        position: relative;
        z-index: 1;
        pointer-events: none;
        display: flex;
        align-items: center;
        gap: 8px;
        margin-bottom: 8px;
        color: #64748b;
        font-size: 12px;
        font-weight: 700;
    }

    .dashboard-ongoing-heading-copy {
        display: flex;
        flex-direction: column;
        min-width: 0;
        line-height: 1.2;
    }

    .dashboard-ongoing-subtext {
        margin-top: 2px;
        font-size: 10.5px;
        font-weight: 500;
        color: #94a3b8;
    }

    .dashboard-ongoing-status-text {
        flex: 1 1 auto;
        min-width: 0;
        display: flex;
        flex-direction: column;
        gap: 1px;
    }

    .dashboard-status-card--lto-transmittal {
        --dashboard-status-tone: #0284c7;
        --dashboard-status-soft: #f0f9ff;
        --dashboard-status-ink: #0369a1;
    }

    .dashboard-ongoing-heading-icon {
        width: 30px;
        height: 30px;
        display: grid;
        place-items: center;
        border-radius: 10px;
        background: var(--dashboard-status-soft, #fef7d7);
        color: var(--dashboard-status-ink, #b77900);
        transition: background-color .16s ease, color .16s ease, transform .16s ease;
    }

    .dashboard-ongoing-heading-icon svg {
        width: 16px;
        height: 16px;
    }

    .dashboard-ongoing-card:hover .dashboard-ongoing-heading-icon,
    .dashboard-ongoing-card:focus-within .dashboard-ongoing-heading-icon {
        background: var(--dashboard-status-tone, #eab308);
        color: #ffffff;
        transform: scale(1.08);
    }

    .dashboard-ongoing-statuses {
        position: relative;
        z-index: 1;
        pointer-events: none;
        display: grid;
        gap: 4px;
    }

    .dashboard-ongoing-status {
        position: relative;
        z-index: 2;
        pointer-events: auto;
        display: flex;
        align-items: center;
        gap: 7px;
        min-height: 26px;
        padding: 3px 7px;
        border: 1px solid #dfe6ef;
        border-radius: 7px;
        background: #f8fafc;
        color: #334155;
        font-size: 11px;
        line-height: 1.15;
        text-decoration: none;
        transition: border-color .15s ease, background-color .15s ease;
    }

    .dashboard-ongoing-status:hover,
    .dashboard-ongoing-status:focus-visible {
        border-color: var(--status-tone);
        background: #ffffff;
        outline: none;
    }

    .dashboard-ongoing-status-icon {
        width: 16px;
        height: 16px;
        flex: 0 0 16px;
        display: grid;
        place-items: center;
        color: var(--status-tone);
    }

    .dashboard-ongoing-status-icon svg {
        width: 14px;
        height: 14px;
        stroke-width: 2;
    }

    .dashboard-ongoing-status-label {
        flex: 1 1 auto;
        min-width: 0;
        font-weight: 600;
    }

    .dashboard-ongoing-status-count {
        color: var(--status-tone);
        font-size: 12px;
        font-weight: 800;
        font-variant-numeric: tabular-nums;
    }

    @media (max-height: 600px) {
        .dashboard-processing-overview.unified-stats .unified-stat {
            min-height: 44px;
            padding: 4px;
        }

        .dashboard-processing-overview .stat-label {
            display: none;
        }

        .dashboard-processing-overview .dashboard-stat-layout {
            justify-content: center;
        }

        .dashboard-processing-overview .unified-stat-copy {
            flex: 0 1 auto;
        }

        .dashboard-processing-overview .stat-value {
            font-size: clamp(12px, calc((100cqi - 32px) / var(--dashboard-count-digits, 1)), 14px);
        }

        .dashboard-processing-overview.unified-stats .unified-stat:hover .stat-label,
        .dashboard-processing-overview.unified-stats .unified-stat:focus-visible .stat-label {
            display: -webkit-box;
            -webkit-line-clamp: 3;
            -webkit-box-orient: vertical;
            overflow: hidden;
            height: auto;
            max-height: 32px;
            margin: 0;
            font-size: 8px;
            letter-spacing: 0;
            line-height: 1.1;
            word-break: normal;
            overflow-wrap: normal;
            color: var(--tone);
            text-align: left;
            flex: 1 1 auto;
            min-width: 0;
        }

        .dashboard-processing-overview.unified-stats .unified-stat:hover .dashboard-stat-layout,
        .dashboard-processing-overview.unified-stats .unified-stat:focus-visible .dashboard-stat-layout {
            flex-direction: row;
            justify-content: space-between;
            align-items: center;
            width: 100%;
            gap: 4px;
        }

        .dashboard-processing-overview.unified-stats .unified-stat:hover .unified-stat-copy,
        .dashboard-processing-overview.unified-stats .unified-stat:focus-visible .unified-stat-copy {
            flex: 1 1 auto;
            display: flex;
            flex-direction: row;
            align-items: center;
            justify-content: space-between;
            gap: 4px;
            min-width: 0;
            width: 100%;
        }

        .dashboard-processing-overview.unified-stats .unified-stat:hover .stat-value,
        .dashboard-processing-overview.unified-stats .unified-stat:focus-visible .stat-value {
            font-size: 13px;
            flex: 0 0 auto;
        }

        .dashboard-processing-overview.unified-stats .unified-stat:hover .unified-stat-icon,
        .dashboard-processing-overview.unified-stats .unified-stat:focus-visible .unified-stat-icon {
            display: none !important;
        }
    }

    /* Respond to each card's actual width, including role and sidebar changes. */
    @container dashboard-stat (max-width: 112px) {
        .dashboard-processing-overview .stat-label {
            display: none;
        }

        .dashboard-processing-overview .dashboard-stat-layout {
            flex-direction: column-reverse;
            justify-content: center;
            gap: 3px;
        }

        .dashboard-processing-overview .unified-stat-copy {
            flex: 0 1 auto;
        }

        .dashboard-processing-overview .stat-value {
            font-size: 12px;
        }

        .dashboard-processing-overview .unified-stat-icon {
            width: 20px;
            height: 20px;
            flex-basis: 20px;
        }

        .dashboard-processing-overview.unified-stats .unified-stat:hover .stat-label,
        .dashboard-processing-overview.unified-stats .unified-stat:focus-visible .stat-label {
            display: -webkit-box;
            -webkit-line-clamp: 3;
            -webkit-box-orient: vertical;
            overflow: hidden;
            height: auto;
            max-height: 32px;
            margin: 0;
            font-size: 8px;
            letter-spacing: 0;
            line-height: 1.1;
            word-break: normal;
            overflow-wrap: normal;
            color: var(--tone);
            text-align: left;
            flex: 1 1 auto;
            min-width: 0;
        }

        .dashboard-processing-overview.unified-stats .unified-stat:hover .dashboard-stat-layout,
        .dashboard-processing-overview.unified-stats .unified-stat:focus-visible .dashboard-stat-layout {
            flex-direction: row;
            justify-content: space-between;
            align-items: center;
            width: 100%;
            gap: 4px;
        }

        .dashboard-processing-overview.unified-stats .unified-stat:hover .unified-stat-copy,
        .dashboard-processing-overview.unified-stats .unified-stat:focus-visible .unified-stat-copy {
            flex: 1 1 auto;
            display: flex;
            flex-direction: row;
            align-items: center;
            justify-content: space-between;
            gap: 4px;
            min-width: 0;
            width: 100%;
        }

        .dashboard-processing-overview.unified-stats .unified-stat:hover .stat-value,
        .dashboard-processing-overview.unified-stats .unified-stat:focus-visible .stat-value {
            font-size: 13px;
            flex: 0 0 auto;
        }

        .dashboard-processing-overview.unified-stats .unified-stat:hover .unified-stat-icon,
        .dashboard-processing-overview.unified-stats .unified-stat:focus-visible .unified-stat-icon {
            display: none !important;
        }
    }

    .dashboard-recent-row {
        cursor: pointer;
    }

    .dashboard-recent-row:focus-visible {
        outline: 2px solid var(--red);
        outline-offset: -2px;
    }

    #dashboardRecentVehicles .unified-table-tools { margin-left: auto; }
    #dashboardRecentVehicles .dashboard-view-all {
        color: var(--red);
        font-size: 12px;
        font-weight: 700;
        text-decoration: none;
        white-space: nowrap;
    }
    #dashboardRecentVehicles .unified-cell-content { white-space: normal; overflow-wrap: anywhere; }

    .dashboard-vehicle-options {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 12px;
    }

    .dashboard-vehicle-option {
        display: flex;
        flex-direction: column;
        gap: 6px;
        min-height: 84px;
        padding: 14px 16px;
        border: 1px solid var(--line);
        border-radius: 8px;
        color: #0f172a;
        text-decoration: none;
        background: #ffffff;
        transition: border-color .15s ease, box-shadow .15s ease, transform .15s ease;
    }

    .dashboard-vehicle-option:hover,
    .dashboard-vehicle-option:focus-visible {
        border-color: var(--red);
        box-shadow: 0 4px 12px rgba(15, 23, 42, .08);
        transform: translateY(-1px);
        outline: none;
    }

    .dashboard-vehicle-option strong {
        font-size: 13.5px;
        font-weight: 700;
        color: #0f172a;
    }

    .dashboard-vehicle-option span {
        color: #64748b;
        font-size: 11.5px;
        line-height: 1.4;
    }

    /* LTO users: keep every dashboard card strictly in one row on all screen sizes. */
    .dashboard-processing-overview--single-row.unified-stats {
        grid-template-columns: none;
        grid-auto-flow: column;
        grid-auto-columns: minmax(0, 1fr);
        overflow: hidden;
        padding-bottom: 6px;
    }

    .dashboard-processing-overview--single-row.unified-stats > * {
        min-width: 0;
        max-width: 100%;
    }

    .dashboard-processing-overview--single-row .dashboard-ongoing-card {
        padding: clamp(5px, 0.8vw, 10px);
    }

    .dashboard-processing-overview--single-row .dashboard-ongoing-heading {
        gap: clamp(4px, 0.6vw, 8px);
        font-size: clamp(10px, 1vw, 12px);
    }

    .dashboard-processing-overview--single-row .dashboard-ongoing-heading-copy,
    .dashboard-processing-overview--single-row .dashboard-ongoing-status-label {
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .dashboard-processing-overview--single-row .dashboard-ongoing-status {
        gap: clamp(3px, 0.5vw, 7px);
        padding: 3px clamp(3px, 0.5vw, 7px);
        font-size: clamp(9px, 0.9vw, 11px);
    }

    @media (max-width: 760px) {
        .dashboard-processing-overview--single-row .dashboard-ongoing-heading-icon,
        .dashboard-processing-overview--single-row .dashboard-ongoing-subtext,
        .dashboard-processing-overview--single-row .dashboard-ongoing-status-icon {
            display: none;
        }
    }

    @media (max-width: 520px) {
        .dashboard-vehicle-options {
            grid-template-columns: 1fr;
        }
    }

</style>
@endpush

@section('content')
<div style="margin-bottom: 16px; display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: 14px;">
    @if(!empty($importDrafts))
        @include('lto._import-draft', ['draftControlClass' => 'dashboard-import-drafts'])
    @endif
    <div style="display: flex; gap: 10px;">
        @can('manage-vehicle-records')
        <button type="button" class="btn btn-primary" id="addVehiclesButton" aria-haspopup="dialog" aria-controls="addVehiclesModal">
            <svg width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
            New entry
        </button>
        @endcan
    </div>
</div>

@php
    $dashboardUser = auth()->user();
    $cncDashboard = $dashboardUser->isCNC();
    $dealerDashboard = $dashboardUser->isDealerPortalViewer();
    $overviewLabels = \App\Support\VehicleStatusFilters::dashboardOverviewLabels($dashboardUser);
    $dashboardCards = [];

    if ($cncDashboard) {
        $dashboardCards = [
            [
                'type' => 'registration_statuses',
                'label' => $overviewLabels['registration_statuses'],
                'subtext' => '(Accounts With Outstanding AR)',
                'statuses' => [
                    [
                        'label' => 'Pending',
                        'count' => $registrationPendingCount,
                        'value' => 'registration_pending',
                        'hint' => 'Documents not yet complete',
                        'tone' => '#d97706',
                        'icon' => 'clock',
                    ],
                    [
                        'label' => 'Completed',
                        'count' => $registrationCompletedCount,
                        'value' => 'registration_completed',
                        'hint' => 'Documents complete',
                        'tone' => '#0d9488',
                        'icon' => 'check-circle',
                    ],
                ],
            ],
            [
                'type' => 'transmittal_from_lto_statuses',
                'label' => $overviewLabels['transmittal_from_lto_statuses'],
                'statuses' => [
                    [
                        'label' => 'Pending',
                        'count' => $ltoTransmittalPendingCount,
                        'route' => 'customer-transmittals.index',
                        'params' => ['transmittal_status' => 'lto_pending'],
                        'hint' => 'Awaiting the signed Original CR transmittal from LTO',
                        'tone' => '#d97706',
                        'icon' => 'clock',
                    ],
                    [
                        'label' => 'Completed',
                        'count' => $ltoTransmittalCompletedCount,
                        'route' => 'customer-transmittals.index',
                        'params' => ['transmittal_status' => 'lto_transmitted'],
                        'hint' => 'LTO transmitted Original CR to CNC and uploaded the signed scan',
                        'tone' => '#0284c7',
                        'icon' => 'check-circle',
                    ],
                ],
            ],
            [
                'type' => 'customer_transmittal_statuses',
                'label' => 'Bank/Company Transmittals',
                'statuses' => [
                    [
                        'label' => 'Pending',
                        'count' => $pendingTransitCount,
                        'route' => 'customer-transmittals.index',
                        'params' => ['transmittal_status' => 'pending_transit'],
                        'hint' => 'Original CR not yet confirmed submitted to bank',
                        'tone' => '#d97706',
                        'icon' => 'clock',
                    ],
                    [
                        'label' => 'Completed',
                        'count' => $transmittedCount,
                        'route' => 'customer-transmittals.index',
                        'params' => ['transmittal_status' => 'transmitted'],
                        'hint' => 'Confirmed that Original CR is submitted to bank',
                        'tone' => '#0d9488',
                        'icon' => 'send',
                    ],
                ],
            ],
        ];
    } elseif ($dealerDashboard) {
        $dashboardCards = [
            [
                'type' => 'registration_statuses',
                'label' => $overviewLabels['registration_statuses'],
                'statuses' => [
                    [
                        'label' => 'Pending',
                        'count' => $registrationPendingCount,
                        'value' => 'registration_pending',
                        'hint' => 'Awaiting OR/CR, Physical Plate, or Original CR completion',
                        'tone' => '#d97706',
                        'icon' => 'clock',
                    ],
                    [
                        'label' => 'Completed',
                        'count' => $registrationCompletedCount,
                        'value' => 'registration_completed',
                        'hint' => 'OR/CR, Physical Plate, and Original CR complete',
                        'tone' => '#0d9488',
                        'icon' => 'check-circle',
                    ],
                ],
            ],
            [
                'type' => 'transmittal_from_lto_statuses',
                'label' => $overviewLabels['transmittal_from_lto_statuses'],
                'statuses' => [
                    [
                        'label' => 'Pending',
                        'count' => $ltoTransmittalPendingCount,
                        'route' => 'customer-transmittals.index',
                        'params' => ['transmittal_status' => 'lto_pending'],
                        'hint' => 'Awaiting complete LTO confirmation and signed transmittals for all documents',
                        'tone' => '#d97706',
                        'icon' => 'clock',
                    ],
                    [
                        'label' => 'Completed',
                        'count' => $ltoTransmittalCompletedCount,
                        'route' => 'customer-transmittals.index',
                        'params' => ['transmittal_status' => 'lto_transmitted'],
                        'hint' => 'All registration documents confirmed and transmitted by LTO',
                        'tone' => '#0284c7',
                        'icon' => 'check-circle',
                    ],
                ],
            ],
            [
                'type' => 'customer_transmittal_statuses',
                'label' => 'Customer Transmittals',
                'statuses' => [
                    [
                        'label' => 'Pending',
                        'count' => $pendingTransitCount,
                        'route' => 'customer-transmittals.index',
                        'params' => ['transmittal_status' => 'pending_transit'],
                        'hint' => 'Awaiting saved customer receipt for a signed transmittal',
                        'tone' => '#d97706',
                        'icon' => 'clock',
                    ],
                    [
                        'label' => 'Completed',
                        'count' => $transmittedCount,
                        'route' => 'customer-transmittals.index',
                        'params' => ['transmittal_status' => 'transmitted'],
                        'hint' => 'All Dealer documents submitted to the customer',
                        'tone' => '#0d9488',
                        'icon' => 'send',
                    ],
                ],
            ],
        ];
    } else {
        $dashboardCards = [
            [
                'type' => 'vehicle_statuses',
                'label' => $overviewLabels['vehicle_statuses'],
                'statuses' => [
                    [
                        'label' => 'Vehicle Uploaded',
                        'count' => $totalUnits,
                        'value' => null,
                        'hint' => 'All visible vehicle records',
                        'tone' => '#334155',
                        'icon' => 'car',
                    ],
                    [
                        'label' => 'Completed Registration',
                        'count' => $completedRegistrationCount,
                        'value' => 'completed_registration',
                        'hint' => 'OR/CR, Physical Plate, and Original CR complete',
                        'tone' => '#0d9488',
                        'icon' => 'check-circle',
                    ],
                ],
            ],
            [
                'type' => 'request_payment_statuses',
                'label' => $overviewLabels['request_payment_statuses'],
                'statuses' => [
                    [
                        'label' => 'For RFP Registration',
                        'count' => $forRequestCount,
                        'value' => 'for_request',
                        'hint' => 'Ready to request RFP Registration',
                        'tone' => '#0d9488',
                        'icon' => 'plus-circle',
                    ],
                    [
                        'label' => 'For RFP Short Payment',
                        'count' => $forShortPaymentCount,
                        'value' => 'short_payment',
                        'hint' => 'Drafted RFP Short Payments awaiting preview',
                        'tone' => '#d97706',
                        'icon' => 'alert-circle',
                    ],
                ],
            ],
            [
                'type' => 'registration_statuses',
                'label' => $overviewLabels['registration_statuses'],
                'statuses' => [
                    [
                        'label' => 'Pending',
                        'count' => $registrationPendingCount,
                        'value' => 'registration_pending',
                        'hint' => 'Documents not yet complete',
                        'tone' => '#d97706',
                        'icon' => 'clock',
                    ],
                    [
                        'label' => 'Completed',
                        'count' => $registrationCompletedCount,
                        'value' => 'completed_registration',
                        'hint' => 'OR/CR, Physical Plate, and Original CR complete',
                        'tone' => '#0d9488',
                        'icon' => 'check-circle',
                    ],
                ],
            ],
            [
                'type' => 'customer_transmittal_statuses',
                'label' => $overviewLabels['customer_transmittal_statuses'],
                'statuses' => [
                    [
                        'label' => 'Pending',
                        'count' => $pendingTransitCount,
                        'route' => 'customer-transmittals.index',
                        'params' => ['transmittal_status' => 'pending_transit'],
                        'hint' => $dashboardUser->isLtoUser()
                            ? 'Awaiting confirmation or signed transmittal for all registration documents'
                            : 'Awaiting transmittal or receipt confirmation for all documents',
                        'tone' => '#d97706',
                        'icon' => 'clock',
                    ],
                    [
                        'label' => 'Completed',
                        'count' => $transmittedCount,
                        'route' => 'customer-transmittals.index',
                        'params' => ['transmittal_status' => 'transmitted'],
                        'hint' => $dashboardUser->isLtoUser()
                            ? 'All registration documents transmitted by LTO'
                            : 'Transmittals completed on Dealer customer receiving or CNC Bank/Company Transmittal',
                        'tone' => '#0d9488',
                        'icon' => 'send',
                    ],
                ],
            ],
        ];
        if ($dashboardUser->can('view-area-transfers')) {
            $isGlobalTransferAdmin = ($dashboardUser->isITAdmin() || $dashboardUser->isLTOAdmin()) && $dashboardUser->hasAllAreaAccess();
            $dashboardCards[] = [
                'type' => 'transfer_statuses',
                'label' => 'Registration Transfers',
                'statuses' => [
                    [
                        'label' => 'Transfer out',
                        'count' => $transferOutCount,
                        'hint' => 'Outgoing registration transfers awaiting acceptance',
                        'tone' => '#7c3aed',
                        'icon' => 'send',
                        'route' => 'transfers.index',
                        'params' => ['transfer_type' => 'out', 'status' => 'awaiting-approval'],
                    ],
                    [
                        'label' => 'Transfer in',
                        'count' => $transferInCount,
                        'hint' => $isGlobalTransferAdmin
                            ? 'Registration transfers awaiting acceptance'
                            : 'Incoming transfer requests and returned transfers awaiting acceptance',
                        'tone' => '#0284c7',
                        'icon' => 'download',
                        'route' => 'transfers.index',
                        'params' => ['transfer_type' => 'in', 'status' => 'awaiting-approval'],
                    ],
                ],
            ];
        }
    }
@endphp
<section class="dashboard-processing-overview unified-stats-section stats-grid unified-stats unified-stats--requests {{ $dashboardUser->isLtoUser() ? 'dashboard-processing-overview--single-row' : '' }}" aria-label="Vehicle status summary">
    @foreach($dashboardCards as $card)
        @if(in_array(($card['type'] ?? null), ['vehicle_statuses', 'available_document_statuses', 'registration_statuses', 'transmittal_from_lto_statuses', 'original_cr_statuses', 'request_payment_statuses', 'transfer_statuses', 'customer_received_statuses', 'customer_transmittal_statuses'], true))
            @php
                $isTransferCard = $card['type'] === 'transfer_statuses';
                $isTransmittalCard = in_array($card['type'], ['customer_transmittal_statuses', 'transmittal_from_lto_statuses'], true);
                $isOriginalCrCard = $card['type'] === 'original_cr_statuses';
                $statusFilter = $isTransmittalCard ? 'transmittal_status' : 'unit_status';
                [$statusCardTitleId, $statusCardIcon, $statusCardClass] = match ($card['type']) {
                    'vehicle_statuses' => ['dashboardVehiclesTitle', 'car', 'dashboard-status-card--vehicles'],
                    'available_document_statuses' => ['dashboardAvailableDocumentsTitle', 'document', 'dashboard-status-card--available-documents'],
                    'original_cr_statuses' => ['dashboardOriginalCrTitle', 'shield', 'dashboard-status-card--original-cr'],
                    'request_payment_statuses' => ['dashboardRequestPaymentTitle', 'wallet', 'dashboard-status-card--request-payment'],
                    'transfer_statuses' => ['dashboardTransfersTitle', 'transfer', 'dashboard-status-card--transfers'],
                    'customer_received_statuses' => ['dashboardCustomerReceivedTitle', 'check-circle', 'dashboard-status-card--customer-received'],
                    'transmittal_from_lto_statuses' => ['dashboardTransmittalFromLtoTitle', 'document', 'dashboard-status-card--lto-transmittal'],
                    'customer_transmittal_statuses' => ['dashboardCustomerTransmittalTitle', 'send', 'dashboard-status-card--customer-received'],
                    default => [
                        auth()->user()->isDealers() ? 'dashboardDealerRegistrationTitle' : 'dashboardOngoingRegistrationTitle',
                        auth()->user()->isDealers() ? 'document' : 'clock',
                        'dashboard-status-card--registration',
                    ],
                };
                $statusCardParams = ['scope' => 'units', 'dashboard_card' => $card['type']];
                if ($isOriginalCrCard) {
                    $statusCardParams['unit_status'] = 'original_cr_available';
                }
                $statusCardHref = match (true) {
                    $isTransferCard => route('transfers.index'),
                    $cncDashboard && $card['type'] === 'transmittal_from_lto_statuses' => route('customer-transmittals.index', ['transmittal_status' => 'lto_pending']),
                    $isTransmittalCard => route('customer-transmittals.index'),
                    default => route('lto.index', $statusCardParams),
                };
            @endphp
            <section class="dashboard-ongoing-card {{ $statusCardClass }}" aria-labelledby="{{ $statusCardTitleId }}">
                <a href="{{ $statusCardHref }}" class="dashboard-status-card-primary-link" aria-label="Open {{ $card['label'] }} overview"></a>
                <div class="dashboard-ongoing-heading" id="{{ $statusCardTitleId }}">
                    <span class="dashboard-ongoing-heading-icon" aria-hidden="true">@include('components.processing-icon', ['icon' => $statusCardIcon])</span>
                    <div class="dashboard-ongoing-heading-copy">
                        <span>{{ $card['label'] }}</span>
                        @if(!empty($card['subtext']))
                            <span class="dashboard-ongoing-subtext">{{ $card['subtext'] }}</span>
                        @endif
                    </div>
                </div>
                <div class="dashboard-ongoing-statuses">
                    @foreach($card['statuses'] as $status)
                        @php
                            $statusUrl = isset($status['route'])
                                ? route($status['route'], $status['params'] ?? [])
                                : route('lto.index', ['scope' => 'units', ...(($status['value'] ?? null) !== null ? [$statusFilter => $status['value']] : [])]);
                        @endphp
                        <a href="{{ $statusUrl }}"
                            class="dashboard-ongoing-status"
                            style="--status-tone: {{ $status['tone'] }}"
                            title="{{ $status['label'] }}: {{ $status['hint'] }}"
                            aria-label="{{ $status['label'] }}: {{ number_format($status['count']) }}; {{ $status['hint'] }}">
                            <span class="dashboard-ongoing-status-icon" aria-hidden="true">@include('components.processing-icon', ['icon' => $status['icon']])</span>
                            <span class="dashboard-ongoing-status-text">
                                <span class="dashboard-ongoing-status-label">{{ $status['label'] }}</span>
                            </span>
                            <span class="dashboard-ongoing-status-count">{{ number_format($status['count']) }}</span>
                        </a>
                    @endforeach
                </div>
            </section>
        @else
        @php
            $cardParams = ['scope' => $card['kind'], ...($card['params'] ?? [])];
            if ($card['field'] !== null) $cardParams[$card['field']] = $card['value'];
            $cardUrl = isset($card['route']) ? route($card['route'], $card['params'] ?? []) : route('lto.index', $cardParams);
        @endphp
        <a href="{{ $cardUrl }}" class="stat-card filter-card unified-stat tone-{{ $card['tone'] }}" style="--dashboard-count-digits: {{ strlen(number_format($card['count'])) }};" aria-label="{{ $card['label'] }}: {{ number_format($card['count']) }}"@if(isset($card['card_label'])) data-card-label="{{ $card['card_label'] }}"@endif title="{{ $card['label'] }}{{ !empty($card['hint']) ? ' — ' . $card['hint'] : '' }}">
            <div class="dashboard-stat-layout">
                <div class="unified-stat-copy">
                    <div class="stat-label"@if(isset($card['card_label'])) data-alias="{{ $card['card_label'] }}"@endif>{{ $card['label'] }}</div>
                    <div class="stat-value">{{ number_format($card['count']) }}</div>
                </div>
                <span class="unified-stat-icon" aria-hidden="true">@include('components.processing-icon', ['icon' => $card['icon']])</span>
            </div>
        </a>
        @endif
    @endforeach
</section>

<!-- Recent Units Table -->
@php
    $recentTablePrefs = is_array(auth()->user()->table_preferences['dashboard-recent-vehicles'] ?? null)
        ? auth()->user()->table_preferences['dashboard-recent-vehicles']
        : [];
    $savedRecentTableWidth = is_numeric($recentTablePrefs['table_width'] ?? null) ? max(360, min(3000, (int) $recentTablePrefs['table_width'])) : null;
    $savedRecentTableHeight = is_numeric($recentTablePrefs['table_height'] ?? null) ? max(180, min(2000, (int) $recentTablePrefs['table_height'])) : null;
@endphp
<div class="table-card {{ $savedRecentTableWidth !== null ? 'unified-table-resizable-card is-table-width-resized' : '' }}" id="dashboardRecentVehicles" @if($savedRecentTableWidth !== null) style="--lto-table-width: {{ $savedRecentTableWidth }}px;" @endif>
    <div class="lto-table-heading">
        <h2>Recently Encoded / Released Vehicles</h2>
        <div class="unified-table-tools">
            <a href="{{ route('lto.index') }}" class="dashboard-view-all" data-table-tools-end>View All Vehicles &rarr;</a>
        </div>
    </div>
    <div class="table-responsive {{ $savedRecentTableHeight !== null ? 'is-table-height-resized' : '' }}" @if($savedRecentTableHeight !== null) style="--lto-table-height: {{ $savedRecentTableHeight }}px;" @endif>
        <table class="gls-table lto-style-table" data-table-key="dashboard-recent-vehicles" data-table-label="Recent vehicles" data-table-fill-width="true" data-table-row-height="auto" data-resizable-columns data-resizable-table>
            <thead>
                <tr>
                    <th scope="col" data-column-key="cs-no" data-default-width="160" data-min-width="130">CS No.</th>
                    <th scope="col" data-column-key="brand-model" data-default-width="210" data-min-width="180">Brand & Model</th>
                    @if($cncDashboard || $dealerDashboard)
                        <th scope="col" data-column-key="mv-file-no" data-default-width="180" data-min-width="150">MV File No.</th>
                    @else
                        <th scope="col" data-column-key="branch-region" data-default-width="200" data-min-width="170">Branch / Region</th>
                    @endif
                    <th scope="col" data-column-key="customer" data-default-width="240" data-min-width="180">Customer</th>
                    <th scope="col" data-column-key="release-date" data-default-width="150" data-min-width="130">Release Date</th>
                    @if($cncDashboard || $dealerDashboard)
                        <th scope="col" data-column-key="plate-number" data-default-width="170" data-min-width="140">Plate Number</th>
                    @else
                        <th scope="col" data-column-key="total-initial-fee" data-default-width="180" data-min-width="150">Total Initial Fee</th>
                    @endif
                    @if($cncDashboard)
                        <th scope="col" data-column-key="outstanding-balance" data-default-width="180" data-min-width="150">Outstanding Balance</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @forelse($recentRecords as $rec)
                    @php
                        $targetSection = 'vehicle';
                        $targetParams = ['record' => $rec, 'section' => 'vehicle'];
                        if (!$cncDashboard && !$dealerDashboard) {
                            $workflow = app(\App\Services\LtoRequestWorkflow::class);
                            $recentDisplayStatus = $workflow->vehicleDisplayStatus($rec, $dashboardUser);
                            $statusUpper = strtoupper(trim($recentDisplayStatus));
                            $isPendingTransmittal = $workflow::isPendingTransmittalStatus($recentDisplayStatus);
                            $isTransmittalStatus = $isPendingTransmittal || $statusUpper === 'TRANSMITTED';
                            $isFundsReq = in_array($statusUpper, ['FUNDS REQUESTED', 'FUNDS REQ', 'FUNDS_REQUESTED', 'PROCESSING'], true);
                            $isLtoStaffOrSupervisor = $dashboardUser->isLTOStaff() || $dashboardUser->isLTOSupervisor();
                            $rfpNavigationStatus = $isPendingTransmittal ? strtoupper(trim((string) $rec->rfp_status)) : $statusUpper;
                            $isClosedOrOngoing = $isLtoStaffOrSupervisor && in_array($rfpNavigationStatus, ['CLOSED', 'COMPLETED', 'REGISTERED', 'PARTIALLY REGISTERED', 'ON GOING'], true);
                            $recentTransmittal = $rec->physical_plate_transmittal_id && ($rec->needsPhysicalPlateTransmittal() || $rec->physicalPlateTransmittal?->isTransmitted())
                                ? $rec->physicalPlateTransmittal
                                : $rec->customerTransmittal;

                            if ($recentTransmittal && ($isTransmittalStatus || $rec->customerTransmittal !== null)) {
                                $targetSection = 'transmittal';
                                $targetParams = ['record' => $rec, 'section' => 'transmittal', 'transmittal_id' => $recentTransmittal->id];
                            } elseif ($workflow->transferStatusUrl($rec, $dashboardUser)) {
                                $targetSection = 'transfer';
                                $targetParams = array_filter(['record' => $rec, 'section' => 'transfer', 'transfer_id' => ($rec->activeTransferRequest ?? $rec->latestTransferRequest)?->id]);
                            } elseif ($isFundsReq || $isClosedOrOngoing) {
                                $latestRfp = $rec->wasImportedClosed()
                                    ? $rec->paymentRequests->sortByDesc('id')->firstWhere('request_type', \App\Services\LtoRequestWorkflow::REGISTRATION)
                                    : $rec->latestPaymentRequest();
                                if ($latestRfp) {
                                    $targetSection = 'request';
                                    $targetParams = ['record' => $rec, 'section' => 'request', 'rfp_id' => $latestRfp->id];
                                }
                            }
                        }
                        $targetUrl = route('lto.show', $targetParams).'#section-'.$targetSection;
                        $displayCsNo = filled($rec->cs_no) ? mb_strtoupper((string) $rec->cs_no, 'UTF-8') : '-';
                    @endphp
                    <tr class="dashboard-recent-row" data-table-row-key="{{ $rec->id }}" data-row-href="{{ $targetUrl }}" tabindex="0" aria-label="View vehicle {{ $displayCsNo }}">
                        <td><span class="unified-cs-no">{{ $displayCsNo }}</span></td>
                        <td>
                            <div style="display: flex; align-items: center; gap: 10px;">
                                <div>
                                    <div style="font-weight: 700;">{{ $rec->brand }}</div>
                                    <div style="font-size: 11px; color: #64748b;">{{ $rec->model }}</div>
                                </div>
                            </div>
                        </td>
                        @if($cncDashboard || $dealerDashboard)
                            <td>{{ $rec->mv_file_no ?: '-' }}</td>
                        @else
                            <td>
                                <div>{{ $rec->branch ?: 'N/A' }}</div>
                                <div style="font-size: 11px; color: #64748b;">{{ $rec->region }}</div>
                            </td>
                        @endif
                        <td>{{ $rec->customer }}</td>
                        <td>{{ $rec->release_date?->format('M d, Y') ?: '-' }}</td>
                        @if($cncDashboard || $dealerDashboard)
                            <td>{{ $rec->plate_assignment ?: '-' }}</td>
                        @else
                            <td><strong>₱{{ number_format($rec->total_fee, 2) }}</strong></td>
                        @endif
                        @if($cncDashboard)
                            <td><strong>₱{{ number_format((float) ($rec->outstanding_balance ?? 0), 2) }}</strong></td>
                        @endif
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ $cncDashboard ? 7 : 6 }}" style="text-align: center; padding: 24px; color: #64748b;"><div class="lto-table-empty-state">No vehicles recorded yet.</div></td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @include('lto._table-pagination', [
        'rows' => $recentRecords,
        'actionRoute' => route('dashboard'),
        'pageSizeId' => 'dashboardRecentPageSize',
    ])
</div>

@can('manage-vehicle-records')
<div class="gls-modal" id="addVehiclesModal" role="dialog" aria-modal="true" aria-labelledby="addVehiclesModalTitle" aria-hidden="true">
    <div class="modal-card" style="max-width: 560px;">
        <div class="modal-header">
            <h3 class="modal-title" id="addVehiclesModalTitle">Add Vehicle(s)</h3>
            <button type="button" class="modal-close" id="closeAddVehiclesModal" aria-label="Close add vehicles dialog">&times;</button>
        </div>
        <div class="modal-body">
            <div class="dashboard-vehicle-options">
                <a class="dashboard-vehicle-option" href="{{ route('lto.index', ['open_import' => 1]) }}">
                    <strong>Data Upload</strong>
                    <span>Upload an Excel workbook to create vehicle records.</span>
                </a>
                <a class="dashboard-vehicle-option" href="{{ route('lto.create') }}">
                    <strong>Create a record</strong>
                    <span>Manually encode a new single vehicle record.</span>
                </a>
            </div>
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" id="cancelAddVehiclesModal">Cancel</button>
        </div>
    </div>
</div>
@endcan
@endsection

@push('scripts')
<script>
    (function () {
        const modal = document.getElementById('addVehiclesModal');
        const openButton = document.getElementById('addVehiclesButton');
        if (!modal || !openButton) return;

        const closeButtons = [
            document.getElementById('closeAddVehiclesModal'),
            document.getElementById('cancelAddVehiclesModal')
        ];

        function closeModal() {
            modal.classList.remove('open');
            modal.setAttribute('aria-hidden', 'true');
            openButton.focus();
        }

        openButton.addEventListener('click', function () {
            modal.classList.add('open');
            modal.setAttribute('aria-hidden', 'false');
            modal.querySelector('.dashboard-vehicle-option').focus();
        });

        closeButtons.forEach(function (button) {
            button.addEventListener('click', closeModal);
        });

        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && modal.classList.contains('open')) closeModal();
        });
    })();
</script>
@endpush
