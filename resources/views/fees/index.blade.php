@extends('layouts.app')
@push('styles')
<link rel="stylesheet" href="{{ asset('css/rfp.css') }}?v={{ filemtime(public_path('css/rfp.css')) }}">
<style>
.fee-channel-bar{display:inline-flex;align-items:center;gap:6px;background:#f1f5f9;border:1px solid #e2e8f0;border-radius:10px;padding:4px;margin-bottom:14px;flex-wrap:wrap}
.fee-channel-pill{display:inline-flex;align-items:baseline;gap:7px;border:1px solid transparent;background:transparent;color:#475569;border-radius:7px;padding:7px 14px;cursor:pointer;transition:all .15s ease;font-family:inherit}
.fee-channel-pill:hover{color:#0f172a;background:rgba(255,255,255,.65)}
.fee-channel-pill-title{font-size:12px;font-weight:800;letter-spacing:.01em}
.fee-channel-pill-sub{font-size:11px;font-weight:600;opacity:.82}
.fee-channel-pill[data-channel-tab="lto"].is-active{background:#fff;color:#0369a1;border-color:#bae6fd;box-shadow:0 1px 2px rgba(15,23,42,.06)}
.fee-channel-pill[data-channel-tab="third_party"].is-active{background:#fff;color:#0f766e;border-color:#99f6e4;box-shadow:0 1px 2px rgba(15,23,42,.06)}
.area-fee-payee-overview{flex:1.8 1 200px;min-width:180px}
.area-fee-payee-overview-label{display:flex;align-items:center;gap:6px;font-size:11px;font-weight:700;color:#475569;margin-bottom:4px;white-space:nowrap}
.area-fee-payee-overview-count{display:inline-flex;align-items:center;justify-content:center;min-width:18px;height:18px;padding:0 5px;border-radius:999px;background:#e0f2fe;color:#0369a1;font-size:10px;font-weight:800}
.area-fee-payee-chips{display:flex;flex-wrap:wrap;gap:5px;min-height:32px;align-items:center;padding:4px 6px;border:1px dashed #bae6fd;border-radius:6px;background:#f8fafc}
.area-fee-payee-chip{display:inline-flex;align-items:center;gap:5px;padding:3px 9px;border-radius:999px;background:#fff;border:1px solid #bae6fd;color:#0c4a6e;font-size:11px;font-weight:700;line-height:1.3;white-space:nowrap}
.area-fee-payee-chip::before{content:"";width:6px;height:6px;border-radius:50%;background:#0284c7;flex:0 0 auto}
.area-fee-payee-chip.is-default{background:#e0f2fe;border-color:#7dd3fc}
.area-fee-payee-chip-tag{font-size:9px;font-weight:800;text-transform:uppercase;letter-spacing:.04em;color:#0369a1;opacity:.85}
.area-fee-payee-empty{font-size:11px;color:#94a3b8;font-style:italic}

.fees-model-reference-heading{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;margin-bottom:12px}
.fees-model-reference-heading h2{font-size:15px;font-weight:800;margin:0 0 4px;color:#182230;display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.fees-model-reference-heading p{font-size:11px;color:#64748b;line-height:1.6;margin:0}
.fees-template-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.fee-import-modal-card{max-width:1100px;width:95vw;max-height:90vh;display:flex;flex-direction:column}
.fee-import-progress-stage{display:flex;align-items:center;justify-content:center;padding:36px 20px}
.fee-import-progress-stage .closed-import-upload-card{pointer-events:auto;width:min(440px,100%);background:#ffffff;border:1px solid #cbd5e1;border-radius:14px;box-shadow:0 20px 40px rgba(15,23,42,.14),0 4px 12px rgba(15,23,42,.08);padding:16px 18px;display:flex;flex-direction:column;text-align:left}
.fee-import-progress-stage .closed-import-upload-header{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:4px}
.fee-import-progress-stage .closed-import-upload-header h4{margin:0;font-size:14px;font-weight:700;color:#0f172a;display:flex;align-items:center;gap:8px}
.fee-import-progress-stage .closed-import-upload-desc{margin:0 0 12px;font-size:11px;color:#64748b;line-height:1.5}
.fee-import-progress-stage .closed-import-upload-spinner{display:inline-block;width:14px;height:14px;border:2px solid #0284c7;border-top-color:transparent;border-radius:50%;animation:upload-dock-spin .8s linear infinite;flex-shrink:0}
.fee-import-progress-stage .closed-import-upload-spinner[hidden]{display:none}
.fee-import-progress-stage .rfp-upload-progress-files{display:grid;gap:10px;margin:12px 0;padding:0;list-style:none;text-align:left}
.fee-import-progress-stage .rfp-upload-file-meta{margin:3px 0 10px;color:#64748b;font-size:10px;line-height:1.4}
.fee-import-progress-stage .rfp-upload-file-progress{appearance:none;-webkit-appearance:none}
.fee-import-progress-stage .rfp-upload-file-progress::-webkit-progress-value{transition:width .05s linear}
.fee-import-progress-stage .rfp-upload-file-status{margin:7px 0 0;color:#64748b;font-size:10px;line-height:1.4}
.fee-import-progress-stage .rfp-upload-file[data-upload-state="processing"] .rfp-upload-file-status{color:#0284c7;font-weight:500}
.fee-import-progress-stage .rfp-upload-file[data-upload-state="saved"] .rfp-upload-file-status{color:#15803d}
.fee-import-progress-stage .rfp-upload-file[data-upload-state="error"] .rfp-upload-file-status{color:#b91c1c}
.fee-import-progress-stage .fee-import-progress-hint{margin:8px 0 0;font-size:11px;color:#64748b;line-height:1.4}
.fee-diff-badges{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px}
.fee-diff-badge{display:inline-flex;align-items:center;gap:6px;padding:5px 12px;border-radius:999px;font-size:12px;font-weight:700}
.fee-diff-badge--add{background:#dcfce7;color:#166534;border:1px solid #86efac}
.fee-diff-badge--edit{background:#fef9c3;color:#854d0e;border:1px solid #fde047}
.fee-diff-badge--delete{background:#fee2e2;color:#991b1b;border:1px solid #fca5a5}
.fee-diff-badge--payee{background:#ccfbf1;color:#0f766e;border:1px solid #99f6e4}
.fee-diff-badge--area{background:#ede9fe;color:#5b21b6;border:1px solid #c4b5fd}
.fee-diff-badge--brand{background:#e0f2fe;color:#0369a1;border:1px solid #7dd3fc}
.fee-diff-badge--access{background:#e0e7ff;color:#3730a3;border:1px solid #a5b4fc}
.fee-diff-badge--warn{background:#fef3c7;color:#92400e;border:1px solid #fcd34d}
.fee-brand-prompt-card{background:#f0f9ff;border:1px solid #bae6fd;border-left:4px solid #0284c7;border-radius:8px;padding:16px 18px;margin-bottom:18px;color:#0c4a6e;font-size:13px}
.fee-brand-prompt-item{background:#ffffff;border:1px solid #cbd5e1;border-radius:8px;padding:12px 14px;margin-top:10px;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px}
.fee-brand-prompt-choices{display:inline-flex;gap:8px;flex-wrap:wrap}
.fee-brand-choice{display:inline-flex;align-items:center;gap:6px;padding:6px 12px;border-radius:6px;border:1px solid #cbd5e1;background:#f8fafc;cursor:pointer;font-size:12px;font-weight:700;color:#334155;transition:all .15s ease}
.fee-brand-choice:hover{border-color:#0284c7}
.fee-brand-choice input{margin:0;cursor:pointer}
.fee-brand-choice--yes:has(input:checked){background:#dcfce7;border-color:#16a34a;color:#166534}
.fee-brand-choice--no:has(input:checked){background:#fee2e2;border-color:#dc2626;color:#991b1b}
.fee-unrecognized-box{background:#fffbeb;border:1px solid #fde68a;border-left:4px solid #d97706;border-radius:8px;padding:14px 16px;margin-bottom:18px;color:#92400e;font-size:13px;line-height:1.5}
.fee-diff-section{margin-bottom:18px}
.fee-diff-section-header{padding:12px 16px;border-bottom:1px solid #e2e8f0;background:#f8fafc;display:flex;align-items:center;justify-content:space-between}
.fee-diff-section-header h4{margin:0;font-size:13px;font-weight:700;color:#0f172a}
.fee-diff-section-header span{font-size:11.5px;color:#64748b}
.fee-diff-scroll{max-height:280px;overflow:auto}
.fee-diff-box-code{display:inline-block;background:#f1f5f9;border:1px solid #cbd5e1;border-radius:4px;padding:1px 6px;font-family:ui-monospace,SFMono-Regular,Consolas,monospace;font-weight:700;color:#1e40af;font-size:11px}
.fee-diff-old{color:#dc2626;text-decoration:line-through;margin-right:6px}
.fee-diff-new{color:#15803d;font-weight:700}
.fee-diff-old,.fee-diff-new{white-space:pre-line}
.fee-import-error-banner{background:#fef2f2;border:1px solid #fecaca;color:#991b1b;padding:10px 14px;border-radius:8px;font-size:12px;margin-bottom:14px}
.toolbar-header.fee-filter-toolbar{display:grid;grid-template-columns:minmax(0,1.4fr) repeat(3,minmax(0,1fr)) auto;align-items:end;gap:clamp(4px,1vw,12px);width:100%;min-width:0}
.toolbar-header.fee-filter-toolbar--admin{grid-template-columns:minmax(0,1.4fr) repeat(2,minmax(0,1fr)) minmax(0,1.2fr) repeat(2,minmax(0,1fr)) auto}
.fee-filter-field{min-width:0}
.fee-filter-field label{display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:clamp(8px,.75vw,11px);font-weight:700;color:#64748b;margin-bottom:4px}
.fee-filter-field .form-control{box-sizing:border-box;width:100%;min-width:0;height:clamp(27px,4.2vh,36px);font-size:clamp(8px,.9vw,13px);padding:clamp(3px,.5vw,7px) clamp(3px,.7vw,10px);text-overflow:ellipsis}
.fee-filter-actions{display:flex;min-width:0;align-items:center;gap:clamp(3px,.5vw,8px);padding-bottom:1px}
.fee-filter-actions .btn{font-size:clamp(8px,.9vw,13px);padding:clamp(4px,.55vw,8px) clamp(4px,.8vw,12px);white-space:nowrap}
.fee-edit-modal-card{max-width:820px;width:95vw}
.fee-edit-meta-strip{display:flex;flex-wrap:wrap;align-items:center;gap:8px 16px;padding:10px 14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;margin-bottom:14px}
.fee-edit-meta-pill{display:inline-flex;align-items:baseline;gap:6px;font-size:12px;color:#334155}
.fee-edit-meta-label{font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:.03em;color:#64748b}
.fee-edit-meta-pill strong{color:#0f172a;font-weight:700}
.fee-edit-table-card{border:1px solid #e2e8f0;border-radius:8px;overflow:hidden;background:#fff;margin:0;box-shadow:none}
.fee-edit-table{margin:0;width:100%}
.fee-edit-table th.th-fee-editable{background:#fff2cc !important;color:#1e293b !important;font-weight:800 !important;font-size:11.5px !important;letter-spacing:.02em;text-align:right !important;padding:9px 12px !important;border-bottom:1px solid #e2e8f0}
.fee-edit-table th.th-fee-total{background:#f1f5f9 !important;color:#0f172a !important;font-weight:800 !important;font-size:11.5px !important;text-align:right !important;padding:9px 14px !important;border-bottom:1px solid #e2e8f0;width:140px}
.fee-edit-table td{padding:8px 10px !important;vertical-align:middle}
.fee-cell-input-wrap{position:relative;display:flex;align-items:center}
.fee-cell-input-prefix{position:absolute;left:8px;font-size:11.5px;font-weight:600;color:#94a3b8;pointer-events:none}
.fee-cell-input{text-align:right !important;font-size:12.5px !important;font-weight:600 !important;font-family:inherit !important;padding:6px 8px 6px 20px !important;height:34px !important;width:100% !important;min-width:95px !important;border:1px solid #cbd5e1 !important;border-radius:6px !important;background:#ffffff !important;transition:border-color .15s, box-shadow .15s}
.fee-cell-input:focus{border-color:#0284c7 !important;box-shadow:0 0 0 2px rgba(2,132,199,0.15) !important;outline:none !important}
.fee-total-cell{text-align:right !important;font-size:13.5px !important;font-weight:800 !important;color:#0f172a !important;white-space:nowrap !important;padding-right:14px !important}
#editFeeModal table[hidden],
#editFeeModal .fee-edit-table[hidden],
#editFeeModal .rfp-fields[hidden],
.rfp-fields[hidden]{
    display: none !important;
}
.fee-edit-base-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px 18px}
.fee-edit-base-grid label{display:block;font-size:12px;font-weight:650;color:#334155}
.fee-edit-base-grid .form-control{width:100%;margin-top:6px;box-sizing:border-box}
.fee-edit-base-grid [hidden]{display:none}
[data-table-key="model-fee-references"] > tbody > tr[data-preset-row][onclick]{cursor:pointer}
[data-table-key="model-fee-references"] > tbody > tr[data-preset-row][onclick]:hover > td{background:#f1f5f9}
[data-table-key="model-fee-references"] > tbody > tr[data-preset-row][onclick]:focus-visible{outline:2px solid #0284c7;outline-offset:-2px}
#model-references-section table.lto-style-table[data-table-key="model-fee-references"]{width:100%;table-layout:fixed}
#model-references-section table.lto-style-table[data-table-key="model-fee-references"] > thead > tr > th,
#model-references-section table.lto-style-table[data-table-key="model-fee-references"].is-resizable > thead > tr > th:is([data-column-key], [data-sort-field]){padding:10px 12px 10px 20px}
#model-references-section table.lto-style-table[data-table-key="model-fee-references"] .unified-column-mover{left:2px;width:16px}
#model-references-section table.lto-style-table[data-table-key="model-fee-references"] .unified-column-resizer{width:10px}
#model-references-section table.lto-style-table[data-table-key="model-fee-references"] > tbody > tr.lto-table-data-row > td{min-width:0;padding:7px 8px}
#model-references-section table.lto-style-table[data-table-key="model-fee-references"] > tbody > tr.lto-table-data-row > :first-child{padding-left:22px}
@media (max-width: 560px){.fee-edit-base-grid{grid-template-columns:1fr}}
.fee-channel-pill--tp{
    display: inline-flex;
    align-items: center;
    gap: 8px;
    border: 1px solid transparent;
    background: transparent;
    color: #475569;
    border-radius: 7px;
    padding: 5px 10px 5px 12px;
    cursor: pointer;
    transition: all .15s ease;
    font-family: inherit;
}
.fee-channel-pill--tp:hover{
    color: #0f172a;
    background: rgba(255,255,255,.65);
}
.fee-channel-pill--tp.is-active{
    background: #fff;
    color: #0f766e;
    border-color: #99f6e4;
    box-shadow: 0 1px 2px rgba(15,23,42,.06);
}
.fee-channel-tp-select-wrap{
    display: inline-flex;
    align-items: center;
}
.fee-channel-tp-select{
    font-size: 11px;
    font-weight: 700;
    color: inherit;
    background: #fff;
    border: 1px solid #cbd5e1;
    border-radius: 6px;
    padding: 3px 22px 3px 8px;
    cursor: pointer;
    outline: none;
    line-height: 1.4;
    appearance: none;
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 20 20'%3E%3Cpath stroke='%2364748b' stroke-linecap='round' stroke-linejoin='round' stroke-width='1.5' d='M6 8l4 4 4-4'/%3E%3C/svg%3E");
    background-position: right 4px center;
    background-repeat: no-repeat;
    background-size: 14px;
    transition: all .15s ease;
}
.fee-channel-pill--tp.is-active .fee-channel-tp-select{
    background-color: #f0fdfa;
    border-color: #99f6e4;
    color: #0f766e;
    background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 20 20'%3E%3Cpath stroke='%230f766e' stroke-linecap='round' stroke-linejoin='round' stroke-width='1.5' d='M6 8l4 4 4-4'/%3E%3C/svg%3E");
}
.fee-channel-tp-select:hover{
    border-color: #0d9488;
}
.fee-channel-tp-select:focus{
    border-color: #0d9488;
    box-shadow: 0 0 0 2px rgba(13,148,136,.18);
}
</style>
@endpush
@section('content')
@php
    $mayEditFees = auth()->user()->can('edit-fee-amounts');
    $user = auth()->user();
    $displayedAreaRates = $areaRates;

    $hasAreaSelector = count($displayedAreaRates) > 1;
    $selectedFeeArea = old('area', request('rate_area', request('region')));
    if (!is_string($selectedFeeArea) || !array_key_exists($selectedFeeArea, $displayedAreaRates)) {
        $selectedFeeArea = array_key_first($displayedAreaRates);
    }
    $selectedPresetChannel = old('channel', $selectedRateChannel ?? request('rate_channel', 'lto'));
    if (!in_array($selectedPresetChannel, ['lto', 'third_party'], true)) {
        $selectedPresetChannel = 'lto';
    }
    $selectedTpPayee = old('rate_third_party', $selectedThirdPartyPayee ?? request('rate_third_party', request('third_party_payee')));
    if (!is_string($selectedTpPayee) || !in_array($selectedTpPayee, $availableThirdPartyPayees, true)) {
        $selectedTpPayee = $availableThirdPartyPayees[0] ?? '';
    }
    $selectedPresetScope = old('scope', request('rate_scope', 'area'));
    if (!in_array($selectedPresetScope, ['area', 'area_brand'], true)) {
        $selectedPresetScope = 'area';
    }
    $selectedPresetBrand = old('brand', request('rate_brand', request('brand', '')));
    if (!in_array($selectedPresetBrand, $feePresetBrands, true)) {
        $selectedPresetBrand = '';
    }
@endphp
<div class="rfp-page">
    @unless($mayEditFees)
    <div class="fee-channel-bar" role="tablist" aria-label="Processing channel">
        <button type="button" class="fee-channel-pill {{ $selectedPresetChannel === 'lto' ? 'is-active' : '' }}" data-channel-tab="lto" aria-selected="{{ $selectedPresetChannel === 'lto' ? 'true' : 'false' }}">
            <span class="fee-channel-pill-title">LTO</span>
            <span class="fee-channel-pill-sub">Liasons / Payee</span>
        </button>
        <div class="fee-channel-pill fee-channel-pill--tp {{ $selectedPresetChannel === 'third_party' ? 'is-active' : '' }}" data-channel-tab="third_party" role="tab" aria-selected="{{ $selectedPresetChannel === 'third_party' ? 'true' : 'false' }}" tabindex="0">
            <span class="fee-channel-pill-title" data-channel-tab-trigger>3rd-Party</span>
            <div class="fee-channel-tp-select-wrap">
                <select class="fee-channel-tp-select" id="feeChannelTpSelect" name="third_party_payee" aria-label="Choose 3rd-Party Provider" title="Choose 3rd-Party Provider">
                    @foreach($availableThirdPartyPayees as $tp)
                        <option value="{{ $tp }}" @selected($selectedTpPayee === $tp)>{{ $tp }}</option>
                    @endforeach
                </select>
            </div>
        </div>
    </div>
    @endunless
    <input type="hidden" name="channel" value="{{ $selectedPresetChannel }}" data-preset-channel>
    <input type="hidden" name="rate_third_party" value="{{ $selectedTpPayee }}" data-preset-tp>

    <div style="display:none;" aria-hidden="true">
        @foreach($displayedAreaRates as $area => $rate)
        @php
            $defaultLtoPayee = $areaPayees[$area]['lto'] ?? '';
            $cardLiaisons = collect([$defaultLtoPayee])
                ->merge($availableLtoPayeesByArea[$area] ?? [])
                ->map(fn ($name) => trim((string) $name))
                ->filter()
                ->unique(fn ($name) => strtoupper($name))
                ->values()
                ->all();
        @endphp
        <div data-fee-area="{{ $area }}">
            <div class="area-fee-payee-overview" data-area-payee-overview aria-label="Available Liasons / Payees in {{ $area }}">
                <span class="area-fee-payee-overview-label">
                    Available Liasons / Payees
                    <span class="area-fee-payee-overview-count">{{ count($cardLiaisons) }}</span>
                </span>
                <div class="area-fee-payee-chips" role="list">
                    @forelse($cardLiaisons as $liaison)
                        <span class="area-fee-payee-chip {{ strcasecmp($liaison, $defaultLtoPayee) === 0 ? 'is-default' : '' }}" role="listitem" title="{{ $liaison }}">
                            {{ $liaison }}
                            @if(strcasecmp($liaison, $defaultLtoPayee) === 0)<span class="area-fee-payee-chip-tag">Default</span>@endif
                        </span>
                    @empty
                        <span class="area-fee-payee-empty">No liasons registered for {{ $area }}</span>
                    @endforelse
                </div>
            </div>
        </div>
        @endforeach
    </div>

    <div id="model-references-section">

        <div class="fees-model-reference-heading">
            <div>

            </div>
            @if($mayEditFees)
            <div class="fees-template-actions">
                <a href="{{ route('fees.export', array_filter(['brand' => request('brand'), 'region' => request('region'), 'rate_third_party' => $selectedTpPayee])) }}" class="btn btn-secondary btn-sm" data-loading-skip data-fee-export-btn>
                    Export Template (.xlsx)
                </a>
                <input type="file" id="feeTemplateFileInput" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" hidden>
                <button type="button" class="btn btn-primary btn-sm" id="feeTemplateImportBtn" data-fee-import-btn>
                    Import Template (.xlsx)
                </button>
            </div>
            @endif
        </div>
        <div id="feeImportInlineAlert" class="fee-import-error-banner" hidden role="alert"></div>

        <div class="toolbar-card">
            <form method="GET" action="{{ route('fees.index') }}" data-fee-filter-form>
                <input type="hidden" name="rate_channel" value="{{ $selectedPresetChannel }}" data-filter-preset-channel>
                <input type="hidden" name="rate_third_party" value="{{ $selectedTpPayee }}" data-filter-preset-tp>
                <input type="hidden" name="rate_scope" value="{{ $selectedPresetScope }}" data-filter-preset-scope>
                <input type="hidden" name="rate_area" value="{{ $selectedFeeArea }}" data-filter-preset-area>
                <input type="hidden" name="rate_brand" value="{{ $selectedPresetBrand }}" data-filter-preset-brand>
                <div class="toolbar-header fee-filter-toolbar {{ $user->isLTOAdmin() ? 'fee-filter-toolbar--admin' : '' }}">
                    <div class="fee-filter-field fee-filter-field--search">
                        <label for="feeSearch">Search model</label>
                        <input type="search" name="search" id="feeSearch" class="form-control" value="{{ request('search') }}" placeholder="Model or BU (e.g. H411)">
                    </div>
                    <div class="fee-filter-field">
                        <label for="feeBrand">Brand</label>
                        <select name="brand" id="feeBrand" class="form-control">
                            <option value="">All brands</option>
                            @foreach($brands as $b)
                                <option value="{{ $b }}" @selected(request('brand') === $b)>{{ $b }}</option>
                            @endforeach
                        </select>
                    </div>
                    @if($user->isLTOAdmin())
                    <div class="fee-filter-field">
                        <label for="feeModel">Model</label>
                        <select name="model" id="feeModel" class="form-control" @disabled(!request('brand'))>
                            <option value="" data-model-placeholder>{{ request('brand') ? 'All models' : 'Choose a brand first' }}</option>
                            @foreach($modelsByBrand as $brandName => $brandModels)
                                <optgroup label="{{ $brandName }}" data-brand-models="{{ $brandName }}" @if(request('brand') !== $brandName) hidden @endif>
                                    @foreach($brandModels as $model)
                                        <option value="{{ $model }}" @selected(request('brand') === $brandName && request('model') === $model)>{{ $model }}</option>
                                    @endforeach
                                </optgroup>
                            @endforeach
                        </select>
                    </div>
                    <div class="fee-filter-field">
                        <label for="feePayee">Payee</label>
                        <select name="payee" id="feePayee" class="form-control">
                            <option value="">All payees</option>
                            @foreach($filterPayees as $channel => $payees)
                                <optgroup label="{{ $channel === \App\Models\FeePayee::CHANNEL_LTO ? 'IN HOUSE' : '3rd Party' }}">
                                    @foreach($payees as $payee)
                                        <option value="{{ $channel.'|'.$payee }}" @selected(request('payee') === $channel.'|'.$payee)>{{ $payee }}</option>
                                    @endforeach
                                </optgroup>
                            @endforeach
                        </select>
                    </div>
                    @endif
                    <div class="fee-filter-field">
                        <label for="feeRegion">Area</label>
                        @if($dealerArea)<input type="hidden" name="region" value="{{ $dealerArea }}">@endif
                        <select name="region" id="feeRegion" class="form-control" @disabled($dealerArea !== null)>
                            @unless($dealerArea)<option value="">All areas</option>@endunless
                            @foreach($regions as $r)
                                <option value="{{ $r }}" @selected(request('region') === $r)>{{ $r }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="fee-filter-field">
                        <label for="feeBu">BU</label>
                        <select name="bu" id="feeBu" class="form-control">
                            <option value="">All BUs</option>
                            @foreach($availableBus as $buCode)
                                <option value="{{ $buCode }}" @selected(strtoupper((string) request('bu')) === $buCode)>{{ $buCode }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="fee-filter-actions">
                        <button class="btn btn-primary" type="submit">Filter</button>
                        @if(request('brand') || request('region') || request('bu') || request('search') || ($user->isLTOAdmin() && (request('model') || request('payee'))))
                            <a href="{{ route('fees.index', array_filter(['rate_channel' => $selectedPresetChannel, 'rate_third_party' => $selectedTpPayee, 'rate_scope' => $selectedPresetScope, 'rate_area' => $selectedFeeArea, 'rate_brand' => $selectedPresetBrand ?: null])) }}#model-references-section" class="btn btn-secondary">Reset</a>
                        @endif
                    </div>
                </div>
            </form>
        </div>

        @if(request('brand') || request('region') || request('bu') || request('search') || ($user->isLTOAdmin() && (request('model') || request('payee'))))
            <div class="filter-pill-bar" style="margin-bottom:14px">
                <div>
                    Showing:
                    @if(request('brand'))
                        <strong>Brand: {{ request('brand') }}</strong>
                    @endif
                    @if($user->isLTOAdmin() && request('model'))
                        {{ request('brand') ? '·' : '' }} <strong>Model: {{ request('model') }}</strong>
                    @endif
                    @if($user->isLTOAdmin() && request('payee'))
                        {{ (request('brand') || request('model')) ? '·' : '' }}
                        <strong>Payee: {{ explode('|', request('payee'), 2)[1] ?? '' }}</strong>
                    @endif
                    @if(request('region'))
                        {{ (request('brand') || ($user->isLTOAdmin() && (request('model') || request('payee')))) ? '·' : '' }} <strong>Area: {{ request('region') }}</strong>
                    @endif
                    @if(request('bu'))
                        {{ (request('brand') || request('region') || ($user->isLTOAdmin() && (request('model') || request('payee')))) ? '·' : '' }} <strong>BU: {{ strtoupper((string) request('bu')) }}</strong>
                    @endif
                    @if(request('search'))
                        {{ (request('brand') || request('region') || request('bu') || ($user->isLTOAdmin() && (request('model') || request('payee')))) ? '·' : '' }} <strong>Search: "{{ request('search') }}"</strong>
                    @endif
                    <span style="color:#64748b; margin-left:6px;">({{ number_format($fees->total()) }} models found)</span>
                </div>
                <a href="{{ route('fees.index', array_filter(['rate_channel' => $selectedPresetChannel, 'rate_third_party' => $selectedTpPayee, 'rate_scope' => $selectedPresetScope, 'rate_area' => $selectedFeeArea, 'rate_brand' => $selectedPresetBrand ?: null])) }}#model-references-section" class="clear-btn">&times; Clear model filter</a>
            </div>
        @endif

        @php
            $feesTablePrefs = is_array(auth()->user()->table_preferences['model-fee-references'] ?? null)
                ? auth()->user()->table_preferences['model-fee-references']
                : [];
            $savedFeesTableWidth = is_numeric($feesTablePrefs['table_width'] ?? null) ? max(360, min(3000, (int) $feesTablePrefs['table_width'])) : null;
            $savedFeesTableHeight = is_numeric($feesTablePrefs['table_height'] ?? null) ? max(180, min(2000, (int) $feesTablePrefs['table_height'])) : null;
        @endphp
        <div class="table-card {{ $savedFeesTableWidth !== null ? 'unified-table-resizable-card is-table-width-resized' : '' }}" @if($savedFeesTableWidth !== null) style="--lto-table-width: {{ $savedFeesTableWidth }}px;" @endif>
            <div class="table-responsive {{ $savedFeesTableHeight !== null ? 'is-table-height-resized' : '' }}" @if($savedFeesTableHeight !== null) style="--lto-table-height: {{ $savedFeesTableHeight }}px;" @endif>
                <table class="gls-table lto-style-table" data-table-key="model-fee-references" data-table-label="Schedule Of Fees" data-table-fit-width="true" data-resizable-columns data-resizable-table>
                    <thead>
                        <tr>
                            <th data-column-key="brand" data-col-weight="8.5">Brand</th>
                            <th data-column-key="vehicle-model" data-col-weight="16">Vehicle model</th>
                            <th data-column-key="area" data-col-weight="7">Area</th>
                            <th data-column-key="bu" data-col-weight="5.5">BU</th>
                            <th data-column-key="payee" data-col-weight="13" data-col-channel="third_party" @if($selectedPresetChannel !== 'third_party') hidden @endif>Payee</th>
                            <th data-column-key="lto" data-col-weight="7.5">LTO</th>
                            <th data-column-key="pnp" data-col-weight="6.5" data-col-channel="lto" @if($selectedPresetChannel !== 'lto') hidden @endif>PNP</th>
                            <th data-column-key="misc" data-col-weight="6.5" data-col-channel="lto" @if($selectedPresetChannel !== 'lto') hidden @endif>MISC</th>
                            <th data-column-key="pnp-sop" data-col-weight="7.5" data-col-channel="lto" @if($selectedPresetChannel !== 'lto') hidden @endif>PNP(SOP)</th>
                            <th data-column-key="lto-sop" data-col-weight="7.5" data-col-channel="lto" @if($selectedPresetChannel !== 'lto') hidden @endif>LTO(SOP)</th>
                            <th data-column-key="convenience" data-col-weight="9.5" data-col-channel="lto" @if($selectedPresetChannel !== 'lto') hidden @endif>CONVENIENCE</th>
                            <th data-column-key="service-fee" data-col-weight="10" data-col-channel="third_party" @if($selectedPresetChannel !== 'third_party') hidden @endif>SERVICE FEE</th>
                            <th data-column-key="tp-convenience" data-col-weight="10" data-col-channel="third_party" @if($selectedPresetChannel !== 'third_party') hidden @endif>CONVENIENCE</th>
                            <th data-column-key="total" data-col-weight="8.5">Total</th>
                            <th data-column-key="updated" data-col-weight="9.5">Updated</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($fees as $fee)
                            @php
                                $rowCanonicalArea = \App\Services\RfpRates::canonicalArea($fee->region);
                                $rowNormalizedBrand = \App\Support\VehicleBrands::normalize($fee->brand);
                                $preset = \App\Services\RfpRates::presetFor($rowCanonicalArea, $rowNormalizedBrand);

                                $hasLtoPayeeOverride = trim((string) ($fee->lto_payee ?? '')) !== '';
                                $rowLtoPayee = \App\Services\RfpRates::ltoPayeeFor($rowCanonicalArea, $rowNormalizedBrand, $fee->model);
                                $rowLto = (float) $fee->lto_fee;
                                $rowPnp = $fee->has_row_pnp_misc_override ? (float) $fee->pnp_fee : (float) $preset['pnp_fee'];
                                $rowMisc = $fee->has_row_pnp_misc_override ? (float) $fee->misc_fee : (float) $preset['misc_fee'];
                                $rowPnpSop = $fee->use_sop_model_fees ? (float) $fee->pnp_sop : (float) ($preset['pnp_sop'] ?? 0);
                                $rowLtoSop = $fee->use_sop_model_fees ? (float) $fee->lto_sop : (float) ($preset['lto_sop'] ?? 0);
                                $hasLtoConvOverride = $fee->use_model_fees && round((float) ($fee->lto_convenience_fee ?? 0), 2) !== round((float) ($preset['lto_convenience_fee'] ?? 0), 2);
                                $rowLtoConv = $hasLtoConvOverride ? (float) $fee->lto_convenience_fee : (float) ($preset['lto_convenience_fee'] ?? 0);
                                $ltoTotal = \App\Services\RfpRates::feeTotal([
                                    'lto_fee' => $rowLto,
                                    'pnp_fee' => $rowPnp,
                                    'misc_fee' => $rowMisc,
                                    'pnp_sop' => $rowPnpSop,
                                    'lto_sop' => $rowLtoSop,
                                    'convenience_fee' => $rowLtoConv,
                                ]);

                                $hasTpPayeeOverride = true;
                                $rowTpSchedules = [];
                                foreach ($availableThirdPartyPayeesByArea[$rowCanonicalArea] ?? [] as $provider) {
                                    $rowTpSchedules[\App\Services\ThirdPartyFeeSchedule::key($provider)] = \App\Services\ThirdPartyFeeSchedule::forReference($fee, $provider);
                                }
                                $rowTp = \App\Services\ThirdPartyFeeSchedule::forReference($fee, $selectedTpPayee ?: null);
                                $rowTpPayee = $rowTp['payee'];
                                $rowTpLto = $rowTp['lto_fee'];
                                $rowTpService = $rowTp['service_fee'];
                                $rowTpConv = $rowTp['convenience_fee'];
                                $tpTotal = round($rowTpLto + $rowTpService + $rowTpConv, 2);

                                $activePayee = $selectedPresetChannel === 'third_party' ? $rowTpPayee : $rowLtoPayee;
                                $activeLtoDisplay = $selectedPresetChannel === 'third_party' ? $rowTpLto : $rowLto;
                                $displayTotal = $selectedPresetChannel === 'third_party' ? $tpTotal : $ltoTotal;
                                $derivedBus = \App\Support\VehicleBranches::busForBrandArea($rowNormalizedBrand, $rowCanonicalArea);
                                $explicitBu = strtoupper(trim((string) ($fee->bu ?? '')));
                                $rowBu = $explicitBu !== '' ? $explicitBu : implode(', ', $derivedBus);
                            @endphp
                            <tr
                                data-table-row-key="{{ $fee->id }}"
                                data-preset-row
                                data-tp-schedules="{{ json_encode($rowTpSchedules) }}"
                                class="lto-table-data-row"
                                @if($mayEditFees)
                                    onclick="openEditFeeModalFromRow(this)"
                                    tabindex="0"
                                    role="button"
                                    aria-label="Edit fees for {{ $fee->brand }} {{ $fee->model }}"
                                @endif
                                data-fee-id="{{ $fee->id }}"
                                data-fee-update-url="{{ route('fees.update', $fee) }}"
                                data-fee-model="{{ $fee->model }}"
                                data-fee-area="{{ $rowCanonicalArea }}"
                                data-fee-brand="{{ $rowNormalizedBrand }}"
                                data-fee-bu="{{ $explicitBu }}"
                                data-derived-bu="{{ implode(', ', $derivedBus) }}"
                                data-lto-fee="{{ number_format($rowLto, 2, '.', '') }}"
                                data-has-row-override="{{ $fee->has_row_pnp_misc_override ? 'true' : 'false' }}"
                                data-has-sop-override="{{ $fee->use_sop_model_fees ? 'true' : 'false' }}"
                                data-has-lto-conv-override="{{ $hasLtoConvOverride ? 'true' : 'false' }}"
                                data-has-lto-payee-override="{{ $hasLtoPayeeOverride ? 'true' : 'false' }}"
                                data-row-lto-payee="{{ $rowLtoPayee }}"
                                data-row-pnp="{{ number_format($rowPnp, 2, '.', '') }}"
                                data-row-misc="{{ number_format($rowMisc, 2, '.', '') }}"
                                data-row-pnp-sop="{{ number_format($rowPnpSop, 2, '.', '') }}"
                                data-row-lto-sop="{{ number_format($rowLtoSop, 2, '.', '') }}"
                                data-row-lto-conv="{{ number_format($rowLtoConv, 2, '.', '') }}"
                                data-has-tp-override="{{ $fee->use_third_party_model_fees ? 'true' : 'false' }}"
                                data-has-tp-conv-override="{{ $fee->third_party_convenience_fee !== null ? 'true' : 'false' }}"
                                data-has-tp-payee-override="{{ $hasTpPayeeOverride ? 'true' : 'false' }}"
                                data-row-tp-payee="{{ $rowTpPayee }}"
                                data-row-tp-lto="{{ number_format($rowTpLto, 2, '.', '') }}"
                                data-row-tp-service="{{ number_format($rowTpService, 2, '.', '') }}"
                                data-row-tp-conv="{{ number_format($rowTpConv, 2, '.', '') }}"
                            >
                                <td><div class="unified-cell-content"><strong>{{ $fee->brand }}</strong></div></td>
                                <td><div class="unified-cell-content">{{ $fee->model }}</div></td>
                                <td><div class="unified-cell-content">{{ $fee->region }}</div></td>
                                <td><div class="unified-cell-content">{{ $rowBu !== '' ? $rowBu : '—' }}</div></td>
                                <td data-col-channel="third_party" data-preset-payee @if($selectedPresetChannel !== 'third_party') hidden @endif><div class="unified-cell-content">{{ $rowTpPayee }}</div></td>
                                <td data-preset-lto><div class="unified-cell-content">₱{{ number_format($activeLtoDisplay, 2) }}</div></td>
                                <td data-col-channel="lto" data-preset-pnp @if($selectedPresetChannel !== 'lto') hidden @endif><div class="unified-cell-content">₱{{ number_format($rowPnp, 2) }}</div></td>
                                <td data-col-channel="lto" data-preset-misc @if($selectedPresetChannel !== 'lto') hidden @endif><div class="unified-cell-content">₱{{ number_format($rowMisc, 2) }}</div></td>
                                <td data-col-channel="lto" data-preset-pnp-sop @if($selectedPresetChannel !== 'lto') hidden @endif><div class="unified-cell-content">₱{{ number_format($rowPnpSop, 2) }}</div></td>
                                <td data-col-channel="lto" data-preset-lto-sop @if($selectedPresetChannel !== 'lto') hidden @endif><div class="unified-cell-content">₱{{ number_format($rowLtoSop, 2) }}</div></td>
                                <td data-col-channel="lto" data-preset-lto-conv @if($selectedPresetChannel !== 'lto') hidden @endif><div class="unified-cell-content">₱{{ number_format($rowLtoConv, 2) }}</div></td>
                                <td data-col-channel="third_party" data-preset-tp-service @if($selectedPresetChannel !== 'third_party') hidden @endif><div class="unified-cell-content">₱{{ number_format($rowTpService, 2) }}</div></td>
                                <td data-col-channel="third_party" data-preset-tp-conv @if($selectedPresetChannel !== 'third_party') hidden @endif><div class="unified-cell-content">₱{{ number_format($rowTpConv, 2) }}</div></td>
                                <td><div class="unified-cell-content"><strong data-preset-total>₱{{ number_format($displayTotal, 2) }}</strong></div></td>
                                <td><div class="unified-cell-content">{{ $fee->updated_at->format('M d, Y') }}</div></td>
                            </tr>
                        @empty
                            <tr><td colspan="{{ $selectedPresetChannel === 'third_party' ? 10 : 12 }}" class="rfp-empty"><div class="lto-table-empty-state">No model fee references found matching your filter.</div></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="gls-pagination-footer">{{ $fees->links() }}</div>
        </div>
    </div>
</div>
@if($mayEditFees)
<div class="gls-modal" id="editFeeModal" role="dialog" aria-modal="true" aria-labelledby="editFeeModalTitle">
    <div class="modal-card fee-edit-modal-card">
        <div class="modal-header">
            <h3 class="modal-title" id="editFeeModalTitle">Edit <span id="editFeeChannelLabel">{{ $selectedPresetChannel === 'third_party' ? ('3rd-Party (' . ($selectedTpPayee ?: '') . ')') : 'LTO' }}</span> fees: <span id="editModelTitle"></span></h3>
            <button type="button" class="modal-close" onclick="closeFeeModal()" aria-label="Close fee editor">&times;</button>
        </div>
        <form method="POST" id="editFeeForm" action="">
            @csrf
            @method('PUT')
            <input type="hidden" name="channel" id="editFeeChannel" value="{{ $selectedPresetChannel }}">

            <div class="modal-body fee-edit-modal-body">
                <div class="fee-edit-base-grid" style="margin-bottom:16px">
                    <label data-fee-base-channel="lto">LTO fee<input type="number" min="0" max="99999999.99" step="0.01" name="lto_fee" id="editHiddenLtoFee" class="form-control" required></label>
                    <label data-fee-base-channel="lto">PNP fee<input type="number" min="0" max="99999999.99" step="0.01" name="pnp_fee" id="editHiddenPnpFee" class="form-control" required></label>
                    <label data-fee-base-channel="third_party" hidden>3rd-Party LTO fee<input type="number" min="0" max="99999999.99" step="0.01" name="third_party_lto_fee" id="editHiddenTpLtoFee" class="form-control" required disabled></label>
                </div>
                <div class="fee-edit-meta-strip">
                    <div class="fee-edit-meta-pill">
                        <span class="fee-edit-meta-label">Brand</span>
                        <strong id="editMetaBrand">—</strong>
                    </div>
                    <div class="fee-edit-meta-pill">
                        <span class="fee-edit-meta-label">Vehicle Model</span>
                        <strong id="editMetaModel">—</strong>
                    </div>
                    <div class="fee-edit-meta-pill">
                        <span class="fee-edit-meta-label">Area</span>
                        <strong id="editMetaArea">—</strong>
                    </div>
                    <div class="fee-edit-meta-pill">
                        <label for="editMetaBuInput" class="fee-edit-meta-label">BU</label>
                        <input type="text" name="bu" id="editMetaBuInput" maxlength="32" list="feeBuDatalist" class="form-control" style="font-size:11.5px; height:26px; padding:2px 8px; width:110px; text-transform:uppercase; font-weight:700;" placeholder="e.g. H411">
                        <datalist id="feeBuDatalist">
                            @foreach($availableBus ?? \App\Support\VehicleBranches::allBuCodes() as $buCode)
                                <option value="{{ $buCode }}">
                            @endforeach
                        </datalist>
                    </div>
                    <div class="fee-edit-meta-pill" id="editMetaPayeeWrap" style="display:none;">
                        <span class="fee-edit-meta-label">Payee / Provider</span>
                        <select name="third_party_payee" id="editTpPayee" class="fee-channel-tp-select" style="font-size:11.5px; height:26px; padding:2px 20px 2px 8px; font-weight:700;" @disabled($selectedPresetChannel !== 'third_party')>
                            @foreach($availableThirdPartyPayees as $tp)
                                <option value="{{ $tp }}" @selected($selectedTpPayee === $tp)>{{ $tp }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="fee-edit-meta-pill">
                        <span class="fee-edit-meta-label">Base LTO Fee</span>
                        <strong id="editMetaLtoFee">₱0.00</strong>
                    </div>
                </div>

                <div class="table-card fee-edit-table-card">
                    <div class="table-responsive">
                        <table class="gls-table lto-style-table fee-edit-table" id="editFeeTableLto" data-table-key="edit-fee-table-lto" @if($selectedPresetChannel !== 'lto') hidden style="display:none;" @endif>
                            <thead>
                                <tr>
                                    <th class="th-fee-editable">CONVENIENCE</th>
                                    <th class="th-fee-editable">MISC</th>
                                    <th class="th-fee-editable">PNP(SOP)</th>
                                    <th class="th-fee-editable">LTO(SOP)</th>
                                    <th class="th-fee-total">Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <td>
                                        <div class="fee-cell-input-wrap">
                                            <span class="fee-cell-input-prefix">₱</span>
                                            <input type="number" step="0.01" min="0" max="99999999.99" name="lto_convenience_fee" id="editLtoConvenienceFee" class="form-control fee-cell-input" required @disabled($selectedPresetChannel !== 'lto')>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="fee-cell-input-wrap">
                                            <span class="fee-cell-input-prefix">₱</span>
                                            <input type="number" step="0.01" min="0" max="99999999.99" name="misc_fee" id="editMiscFee" class="form-control fee-cell-input" required @disabled($selectedPresetChannel !== 'lto')>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="fee-cell-input-wrap">
                                            <span class="fee-cell-input-prefix">₱</span>
                                            <input type="number" step="0.01" min="0" max="99999999.99" name="pnp_sop" id="editPnpSop" class="form-control fee-cell-input" required @disabled($selectedPresetChannel !== 'lto')>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="fee-cell-input-wrap">
                                            <span class="fee-cell-input-prefix">₱</span>
                                            <input type="number" step="0.01" min="0" max="99999999.99" name="lto_sop" id="editLtoSop" class="form-control fee-cell-input" required @disabled($selectedPresetChannel !== 'lto')>
                                        </div>
                                    </td>
                                    <td class="fee-total-cell">
                                        <strong id="editLtoTotalDisplay">₱0.00</strong>
                                    </td>
                                </tr>
                            </tbody>
                        </table>

                        <table class="gls-table lto-style-table fee-edit-table" id="editFeeTableThirdParty" data-table-key="edit-fee-table-tp" @if($selectedPresetChannel !== 'third_party') hidden style="display:none;" @endif>
                            <thead>
                                <tr>
                                    <th class="th-fee-editable">CONVENIENCE</th>
                                    <th class="th-fee-editable">SERVICE FEE</th>
                                    <th class="th-fee-total">Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <td>
                                        <div class="fee-cell-input-wrap">
                                            <span class="fee-cell-input-prefix">₱</span>
                                            <input type="number" step="0.01" min="0" max="99999999.99" name="third_party_convenience_fee" id="editTpConvenienceFee" class="form-control fee-cell-input" required @disabled($selectedPresetChannel !== 'third_party')>
                                        </div>
                                    </td>
                                    <td>
                                        <div class="fee-cell-input-wrap">
                                            <span class="fee-cell-input-prefix">₱</span>
                                            <input type="number" step="0.01" min="0" max="99999999.99" name="service_fee" id="editTpServiceFee" class="form-control fee-cell-input" required @disabled($selectedPresetChannel !== 'third_party')>
                                        </div>
                                    </td>
                                    <td class="fee-total-cell">
                                        <strong id="editTpTotalDisplay">₱0.00</strong>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" onclick="closeFeeModal()">Cancel</button>
                <button type="submit" class="btn btn-primary">Update fees</button>
            </div>
        </form>
    </div>
</div>

<div class="gls-modal" id="feeImportConfirmModal" role="dialog" aria-modal="true" aria-labelledby="feeImportModalTitle">
    <div class="modal-card fee-import-modal-card">
        <div class="modal-header">
            <h3 class="modal-title" id="feeImportModalTitle">Confirm Fee Schedule Import</h3>
            <button type="button" class="modal-close" id="feeImportModalCloseBtn" aria-label="Close import preview">&times;</button>
        </div>
        <div class="modal-body" id="feeImportModalBody">
        </div>
        <div class="modal-footer">
            <button type="button" class="btn btn-secondary" id="feeImportCancelBtn">Cancel</button>
            <form method="POST" action="{{ route('fees.import.confirm') }}" id="feeImportConfirmForm" style="margin:0;">
                @csrf
                <input type="hidden" name="token" id="feeImportTokenInput" value="">
                <div id="feeImportBrandDecisionsInputs"></div>
                <button type="submit" class="btn btn-primary" id="feeImportApplyBtn">Confirm &amp; Apply Changes</button>
            </form>
        </div>
    </div>
</div>
@endif
@endsection
@push('scripts')
<script>
window.glsFeePresets = {{ Js::from([
    'areas' => $areaRates,
    'payees' => $areaPayees,
    'overrides' => $scopedFeeRates,
    'channel' => $selectedPresetChannel,
    'selectedThirdPartyPayee' => $selectedTpPayee,
    'availableThirdPartyPayees' => $availableThirdPartyPayees,
    'availableLtoPayeesByArea' => $availableLtoPayeesByArea ?? [],
    'availableThirdPartyPayeesByArea' => $availableThirdPartyPayeesByArea ?? [],
]) }};
window.glsFeeActiveChannel = {{ Js::from($selectedPresetChannel) }};
window.glsFeeActiveThirdParty = {{ Js::from($selectedTpPayee) }};
@if($user->isLTOAdmin())
(() => {
    const filterForm = document.querySelector('[data-fee-filter-form]');
    const brandSelect = document.getElementById('feeBrand');
    const modelSelect = document.getElementById('feeModel');

    if (filterForm && brandSelect && modelSelect) {
        const modelGroups = Array.from(modelSelect.querySelectorAll('[data-brand-models]'));
        const modelPlaceholder = modelSelect.querySelector('[data-model-placeholder]');
        const filterButton = filterForm.querySelector('button[type="submit"]');

        brandSelect.addEventListener('change', () => {
            modelSelect.value = '';
            modelSelect.disabled = !brandSelect.value;
            modelPlaceholder.textContent = brandSelect.value ? 'All models' : 'Choose a brand first';
            modelGroups.forEach(group => {
                group.hidden = group.dataset.brandModels !== brandSelect.value;
            });
        });

        filterForm.addEventListener('submit', event => {
            if (event.submitter !== filterButton) {
                event.preventDefault();
            }
        });
    }
})();
@endif
@if($mayEditFees)
function formatMoney(amount) {
    return '₱' + Number(amount || 0).toLocaleString('en-PH', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2
    });
}

function closeFeeModal() {
    document.getElementById('editFeeModal')?.classList.remove('open');
}

function updateEditModalLtoTotal() {
    const baseLto = Number(document.getElementById('editHiddenLtoFee')?.value || 0);
    const basePnp = Number(document.getElementById('editHiddenPnpFee')?.value || 0);
    const conv = Number(document.getElementById('editLtoConvenienceFee')?.value || 0);
    const misc = Number(document.getElementById('editMiscFee')?.value || 0);
    const pnpSop = Number(document.getElementById('editPnpSop')?.value || 0);
    const ltoSop = Number(document.getElementById('editLtoSop')?.value || 0);
    const total = baseLto + basePnp + conv + misc + pnpSop + ltoSop;
    const display = document.getElementById('editLtoTotalDisplay');
    if (display) display.textContent = formatMoney(total);
}

function updateEditModalTpTotal() {
    const baseTpLto = Number(document.getElementById('editHiddenTpLtoFee')?.value || 0);
    const conv = Number(document.getElementById('editTpConvenienceFee')?.value || 0);
    const service = Number(document.getElementById('editTpServiceFee')?.value || 0);
    const total = baseTpLto + conv + service;
    const display = document.getElementById('editTpTotalDisplay');
    if (display) display.textContent = formatMoney(total);
}

function openEditFeeModalFromRow(trigger) {
    const root = document.documentElement;
    if (root?.classList && (
        root.classList.contains('is-resizing-rows')
        || root.classList.contains('is-resizing-columns')
        || root.classList.contains('is-reordering-columns')
        || root.classList.contains('is-resizing-table-width')
        || root.classList.contains('is-resizing-table-height')
        || root.classList.contains('is-resizing-table-both')
    )) {
        return;
    }
    const selection = window.getSelection?.();
    if (selection && !selection.isCollapsed && String(selection.toString() || '').trim().length > 0) {
        return;
    }
    const row = trigger?.closest?.('[data-preset-row]');
    if (!row) return;
    const channel = window.glsFeeActiveChannel || document.querySelector('[data-preset-channel]')?.value || 'lto';
    const isTp = channel === 'third_party';
    document.querySelectorAll('[data-fee-base-channel]').forEach(group => {
        group.hidden = group.dataset.feeBaseChannel !== channel;
        group.querySelectorAll('input').forEach(input => { input.disabled = group.hidden; });
    });
    const ltoTable = document.getElementById('editFeeTableLto');
    const tpTable = document.getElementById('editFeeTableThirdParty');
    const rowArea = row.dataset.feeArea || '';
    const rowBrand = row.dataset.feeBrand || '';
    const rowModel = row.dataset.feeModel || '';
    const tpSelect = document.getElementById('feeChannelTpSelect');
    const activeTp = window.glsFeeActiveThirdParty || (tpSelect ? tpSelect.value : (window.glsFeePresets?.selectedThirdPartyPayee || ''));

    document.getElementById('editModelTitle').textContent = rowModel;
    document.getElementById('editMetaBrand').textContent = rowBrand || '—';
    document.getElementById('editMetaModel').textContent = rowModel || '—';
    document.getElementById('editMetaArea').textContent = rowArea || '—';
    const buInput = document.getElementById('editMetaBuInput');
    if (buInput) {
        buInput.value = row.dataset.feeBu || '';
        buInput.placeholder = row.dataset.derivedBu || 'e.g. H411';
    }
    document.getElementById('editFeeChannel').value = channel;
    document.getElementById('editFeeChannelLabel').textContent = isTp ? (activeTp ? `3rd-Party (${activeTp})` : '3rd-Party') : 'LTO';
    const editFeeForm = document.getElementById('editFeeForm');
    editFeeForm.action = {{ Js::from(url('fees')) }} + '/' + row.dataset.feeId;
    editFeeForm.dataset.snapOnSubmit = `tr[data-fee-id="${row.dataset.feeId}"]`;

    if (isTp) {
        if (ltoTable) {
            ltoTable.hidden = true;
            ltoTable.style.display = 'none';
            ltoTable.querySelectorAll('input').forEach(el => { el.disabled = true; });
        }
        if (tpTable) {
            tpTable.hidden = false;
            tpTable.style.display = 'table';
            tpTable.querySelectorAll('input').forEach(el => { el.disabled = false; });
        }

        const targetTp = activeTp || row.dataset.liveTpPayee || row.dataset.rowTpPayee || '';
        const tpLto = Number(row.dataset.liveTpLto ?? row.dataset.rowTpLto ?? row.dataset.ltoFee ?? 0);
        document.getElementById('editHiddenTpLtoFee').value = tpLto.toFixed(2);
        document.getElementById('editHiddenLtoFee').value = '';
        document.getElementById('editHiddenPnpFee').value = '';

        const payeeWrap = document.getElementById('editMetaPayeeWrap');
        if (payeeWrap) payeeWrap.style.display = 'inline-flex';
        const editTpPayee = document.getElementById('editTpPayee');
        if (editTpPayee) {
            editTpPayee.disabled = false;
            const areaTps = window.glsFeePresets?.availableThirdPartyPayeesByArea?.[rowArea]
                || window.glsFeePresets?.availableThirdPartyPayees
                || [];
            const mergedList = Array.from(new Set([...(areaTps || []), ...(window.glsFeePresets?.availableThirdPartyPayees || []), activeTp].filter(Boolean)));
            if (mergedList.length > 0) {
                editTpPayee.innerHTML = '';
                mergedList.forEach(tp => {
                    const opt = document.createElement('option');
                    opt.value = tp;
                    opt.textContent = tp;
                    editTpPayee.appendChild(opt);
                });
            }
            editTpPayee.value = targetTp || activeTp;
            editTpPayee.onchange = () => {
                const schedules = JSON.parse(row.dataset.tpSchedules || '{}');
                const key = editTpPayee.value.trim().replace(/\s+/g, ' ').toUpperCase();
                const schedule = schedules[key];
                if (!schedule) return;
                document.getElementById('editHiddenTpLtoFee').value = Number(schedule.lto_fee).toFixed(2);
                document.getElementById('editTpConvenienceFee').value = Number(schedule.convenience_fee).toFixed(2);
                document.getElementById('editTpServiceFee').value = Number(schedule.service_fee).toFixed(2);
                updateEditModalTpTotal();
            };
        }
        const baseLtoText = document.getElementById('editMetaLtoFee');
        if (baseLtoText) baseLtoText.textContent = formatMoney(tpLto);

        document.getElementById('editTpConvenienceFee').value = Number(row.dataset.liveTpConv ?? row.dataset.rowTpConv ?? 0).toFixed(2);
        document.getElementById('editTpServiceFee').value = Number(row.dataset.liveTpService ?? row.dataset.rowTpService ?? 0).toFixed(2);

        updateEditModalTpTotal();
    } else {
        if (ltoTable) {
            ltoTable.hidden = false;
            ltoTable.style.display = 'table';
            ltoTable.querySelectorAll('input').forEach(el => { el.disabled = false; });
        }
        if (tpTable) {
            tpTable.hidden = true;
            tpTable.style.display = 'none';
            tpTable.querySelectorAll('input').forEach(el => { el.disabled = true; });
        }

        const baseLto = Number(row.dataset.ltoFee ?? 0);
        const basePnp = Number(row.dataset.livePnp ?? row.dataset.rowPnp ?? 0);
        document.getElementById('editHiddenLtoFee').value = baseLto.toFixed(2);
        document.getElementById('editHiddenPnpFee').value = basePnp.toFixed(2);
        document.getElementById('editHiddenTpLtoFee').value = '';

        const payeeWrap = document.getElementById('editMetaPayeeWrap');
        if (payeeWrap) payeeWrap.style.display = 'none';
        const editTpPayee = document.getElementById('editTpPayee');
        if (editTpPayee) editTpPayee.disabled = true;
        const baseLtoText = document.getElementById('editMetaLtoFee');
        if (baseLtoText) baseLtoText.textContent = formatMoney(baseLto);

        document.getElementById('editLtoConvenienceFee').value = Number(row.dataset.liveLtoConv ?? row.dataset.rowLtoConv ?? 0).toFixed(2);
        document.getElementById('editMiscFee').value = Number(row.dataset.liveMisc ?? row.dataset.rowMisc ?? 0).toFixed(2);
        document.getElementById('editPnpSop').value = Number(row.dataset.livePnpSop ?? row.dataset.rowPnpSop ?? 0).toFixed(2);
        document.getElementById('editLtoSop').value = Number(row.dataset.liveLtoSop ?? row.dataset.rowLtoSop ?? 0).toFixed(2);

        updateEditModalLtoTotal();
    }

    document.getElementById('editFeeModal')?.classList.add('open');
}

document.addEventListener('DOMContentLoaded', () => {
    ['editHiddenLtoFee', 'editHiddenPnpFee', 'editLtoConvenienceFee', 'editMiscFee', 'editPnpSop', 'editLtoSop'].forEach(id => {
        document.getElementById(id)?.addEventListener('input', updateEditModalLtoTotal);
    });
    ['editHiddenTpLtoFee', 'editTpConvenienceFee', 'editTpServiceFee'].forEach(id => {
        document.getElementById(id)?.addEventListener('input', updateEditModalTpTotal);
    });
    document.querySelector('[data-table-key="model-fee-references"]')?.addEventListener('keydown', (e) => {
        if (e.defaultPrevented || (e.key !== 'Enter' && e.key !== ' ')) return;
        const row = e.target;
        if (!row || row.tagName !== 'TR' || !row.hasAttribute('data-preset-row') || !row.hasAttribute('onclick')) return;
        e.preventDefault();
        openEditFeeModalFromRow(row);
    });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && document.getElementById('editFeeModal')?.classList.contains('open')) {
            closeFeeModal();
        }
    });
});

(() => {
    const exportBtn = document.querySelector('[data-fee-export-btn]');
    const importBtn = document.getElementById('feeTemplateImportBtn');
    const fileInput = document.getElementById('feeTemplateFileInput');
    const modal = document.getElementById('feeImportConfirmModal');
    const modalTitle = document.getElementById('feeImportModalTitle');
    const modalBody = document.getElementById('feeImportModalBody');
    const closeBtn = document.getElementById('feeImportModalCloseBtn');
    const cancelBtn = document.getElementById('feeImportCancelBtn');
    const applyBtn = document.getElementById('feeImportApplyBtn');
    const confirmForm = document.getElementById('feeImportConfirmForm');
    const tokenInput = document.getElementById('feeImportTokenInput');
    const inlineAlert = document.getElementById('feeImportInlineAlert');
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || {{ Js::from(csrf_token()) }};
    let activeToken = '';
    let checkAbortController = null;
    let checkRunId = 0;

    const FEE_CHECK_TICK_MS = 45;
    const FEE_CHECK_CURVE = [
        [40, 0.75, 0.35],
        [75, 0.5, 0.3],
        [90, 0.25, 0.2],
        [95, 0.1, 0.1],
        [98, 0.04, 0.05],
        [98.7, 0.02, 0.03],
    ];
    let stopCheckProgressRunner = null;
    let checkFinishTimer = null;
    let releaseCheckKeepAlive = null;

    function bgLoading() {
        return typeof window !== 'undefined' ? window.GLSBackgroundLoading : null;
    }

    function scheduleBgTimeout(callback, delay) {
        const helper = bgLoading();
        if (typeof helper?.setTimeout === 'function') {
            return { bg: true, id: helper.setTimeout(callback, delay) };
        }
        return { bg: false, id: window.setTimeout(callback, delay) };
    }

    function cancelBgTimeout(handle) {
        if (!handle) return;
        if (handle.bg) bgLoading()?.clearTimeout?.(handle.id);
        else window.clearTimeout(handle.id);
    }

    function advanceFeeCheckProgress(currentValue, elapsedSteps) {
        const helper = bgLoading();
        if (typeof helper?.advanceCurve === 'function') {
            return helper.advanceCurve(currentValue, elapsedSteps, FEE_CHECK_CURVE, 98.8);
        }
        let value = currentValue;
        let remaining = Math.min(Math.max(0, Number(elapsedSteps) || 0), 3000);
        while (remaining > 0 && value < 98.7) {
            const fraction = Math.min(1, remaining);
            let step = 0;
            for (let i = 0; i < FEE_CHECK_CURVE.length; i++) {
                if (value < FEE_CHECK_CURVE[i][0]) {
                    step = FEE_CHECK_CURVE[i][1] + Math.random() * FEE_CHECK_CURVE[i][2];
                    break;
                }
            }
            if (step <= 0) break;
            value = Math.min(98.8, value + step * fraction);
            remaining -= fraction;
        }
        return value;
    }

    function startFeeCheckInterval(callback, delayMs) {
        const helper = bgLoading();
        if (typeof helper?.createInterval === 'function') {
            return helper.createInterval(callback, delayMs);
        }
        let stopped = false;
        let lastAt = Date.now();
        const dispatch = fromVisibility => {
            if (stopped) return;
            const current = Date.now();
            const rawElapsed = Math.max(0, current - lastAt);
            const elapsedMs = (!fromVisibility && rawElapsed === 0) ? delayMs : rawElapsed;
            if (fromVisibility && elapsedMs <= 0) return;
            lastAt = current;
            callback({ elapsedMs, elapsedSteps: elapsedMs / delayMs, now: current, fromVisibility });
        };
        const id = window.setInterval(() => dispatch(false), delayMs);
        const onVisibility = () => { if (!document.hidden) dispatch(true); };
        const onFocus = () => dispatch(true);
        document.addEventListener('visibilitychange', onVisibility);
        window.addEventListener('focus', onFocus);
        return () => {
            if (stopped) return;
            stopped = true;
            window.clearInterval(id);
            document.removeEventListener('visibilitychange', onVisibility);
            window.removeEventListener('focus', onFocus);
        };
    }

    function endCheckKeepAlive() {
        if (releaseCheckKeepAlive) {
            const release = releaseCheckKeepAlive;
            releaseCheckKeepAlive = null;
            release();
        }
    }

    function clearCheckProgressRunner() {
        if (stopCheckProgressRunner) {
            const stop = stopCheckProgressRunner;
            stopCheckProgressRunner = null;
            stop();
        }
    }

    function clearCheckTimers() {
        clearCheckProgressRunner();
        if (checkFinishTimer) {
            cancelBgTimeout(checkFinishTimer);
            checkFinishTimer = null;
        }
    }

    if (exportBtn) {
        exportBtn.setAttribute('data-loading-skip', 'true');
        exportBtn.addEventListener('click', async (e) => {
            e.preventDefault();
            if (exportBtn.hasAttribute('data-exporting')) return;
            exportBtn.setAttribute('data-exporting', 'true');
            const originalHtml = exportBtn.innerHTML;
            exportBtn.style.pointerEvents = 'none';
            exportBtn.innerHTML = `
                <span style="display:inline-block;width:12px;height:12px;border:2px solid currentColor;border-right-color:transparent;border-radius:50%;animation:glsLoadingSpin .8s linear infinite;margin-right:6px;vertical-align:middle;"></span>
                Exporting...
            `;

            const releaseExportKeepAlive = typeof bgLoading()?.keepAlive === 'function'
                ? bgLoading().keepAlive()
                : null;
            try {
                const response = await fetch(exportBtn.href, {
                    method: 'GET',
                    headers: {
                        'Accept': 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
                    }
                });

                if (!response.ok) {
                    throw new Error('Export request returned status ' + response.status);
                }

                let filename = 'GLS-Scheduled-Fees.xlsx';
                const disposition = response.headers.get('Content-Disposition');
                if (disposition) {
                    const match = disposition.match(/filename[^;=\n]*=((['"]).*?\2|[^;\n]*)/);
                    if (match && match[1]) {
                        filename = match[1].replace(/['"]/g, '').trim();
                    }
                }

                const blob = await response.blob();
                const downloadUrl = window.URL.createObjectURL(blob);
                const downloadLink = document.createElement('a');
                downloadLink.style.display = 'none';
                downloadLink.href = downloadUrl;
                downloadLink.download = filename;
                downloadLink.setAttribute('data-loading-skip', 'true');
                document.body.appendChild(downloadLink);
                downloadLink.click();

                scheduleBgTimeout(() => {
                    downloadLink.remove();
                    window.URL.revokeObjectURL(downloadUrl);
                }, 1000);
            } catch (error) {
                console.error('Export error:', error);
                alert('Unable to generate the template export. Please try again.');
            } finally {
                if (releaseExportKeepAlive) releaseExportKeepAlive();
                exportBtn.innerHTML = originalHtml;
                exportBtn.removeAttribute('data-exporting');
                exportBtn.style.pointerEvents = '';
            }
        });
    }

    if (!importBtn || !fileInput || !modal) return;

    function esc(str) {
        const div = document.createElement('div');
        div.textContent = str == null ? '' : String(str);
        return div.innerHTML;
    }

    function showError(msg) {
        if (!inlineAlert) return;
        inlineAlert.textContent = msg;
        inlineAlert.hidden = false;
    }

    function clearError() {
        if (!inlineAlert) return;
        inlineAlert.textContent = '';
        inlineAlert.hidden = true;
    }

    function closeImportModal(cancelServerToken = true) {
        checkRunId++;
        clearCheckTimers();
        endCheckKeepAlive();
        if (checkAbortController) {
            checkAbortController.abort();
            checkAbortController = null;
        }
        modal.classList.remove('open');
        if (cancelServerToken && activeToken) {
            const tokenToCancel = activeToken;
            activeToken = '';
            tokenInput.value = '';
            fetch({{ Js::from(route('fees.import.cancel')) }}, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify({ token: tokenToCancel })
            }).catch(() => {});
        }
    }

    closeBtn?.addEventListener('click', () => closeImportModal(true));
    cancelBtn?.addEventListener('click', () => closeImportModal(true));
    window.addEventListener('pagehide', () => {
        clearCheckTimers();
        endCheckKeepAlive();
    });

    importBtn.addEventListener('click', () => {
        clearError();
        fileInput.value = '';
        fileInput.click();
    });

    fileInput.addEventListener('change', async () => {
        const file = fileInput.files && fileInput.files[0];
        if (!file) return;
        clearError();

        const runId = ++checkRunId;
        clearCheckTimers();
        endCheckKeepAlive();
        if (typeof bgLoading()?.keepAlive === 'function') {
            releaseCheckKeepAlive = bgLoading().keepAlive();
        }
        if (checkAbortController) {
            checkAbortController.abort();
            checkAbortController = null;
        }

        // Immediately open the modal with the centered RFP-style 1%-100% progress card
        if (modalTitle) {
            modalTitle.textContent = 'Checking Fee Schedule Template';
        }
        confirmForm.hidden = true;
        cancelBtn.hidden = false;
        cancelBtn.textContent = 'Cancel';
        if (closeBtn) closeBtn.hidden = false;

        modalBody.innerHTML = `
            <div class="fee-import-progress-stage">
                <div class="closed-import-upload-card">
                    <div class="closed-import-upload-header">
                        <h4>
                            <span class="closed-import-upload-spinner" id="feeImportProgressSpinner" aria-hidden="true"></span>
                            <span id="feeImportProgressTitle" data-upload-dock-title-text>Checking Fee Schedule Template...</span>
                        </h4>
                    </div>
                    <p id="feeImportProgressDesc" class="closed-import-upload-desc" role="status" aria-live="polite">
                        Analyzing <strong>${esc(file.name)}</strong> across <code>LTO FEES</code>, <code>PAYEE</code>, <code>IH MISC SOP</code>, and <code>RPH SERV FEE</code>, checking table borders and calculating changes.
                    </p>
                    <ol id="fee-import-progress-files" class="rfp-upload-progress-files closed-import-upload-files" aria-label="Fee schedule check progress" tabindex="0">
                        <li class="rfp-upload-file" id="feeImportProgressItem" data-upload-state="uploading">
                            <div class="rfp-upload-file-heading">
                                <span class="rfp-upload-file-name" data-upload-file-name>${esc(file.name)}</span>
                                <span class="rfp-upload-file-percent" id="feeImportProgressPercent" data-upload-file-percent aria-hidden="true">1%</span>
                            </div>
                            <p class="rfp-upload-file-meta">Fee Schedule Template &middot; LTO FEES, PAYEE, IH MISC SOP &amp; RPH SERV FEE</p>
                            <progress id="feeImportProgressBar" class="rfp-upload-file-progress" data-upload-file-progress max="100" value="1" aria-label="Checking progress for ${esc(file.name)}"></progress>
                            <p id="feeImportProgressStatus" class="rfp-upload-file-status" data-upload-file-status>Checking template…</p>
                        </li>
                    </ol>
                    <p class="rfp-hint fee-import-progress-hint">Verification reaches 100% after checking all sheets and rates. Keep this window open.</p>
                </div>
            </div>
        `;
        modal.classList.add('open');

        const progressItem = document.getElementById('feeImportProgressItem');
        const progressBar = document.getElementById('feeImportProgressBar');
        const progressPercent = document.getElementById('feeImportProgressPercent');
        const progressStatus = document.getElementById('feeImportProgressStatus');
        const progressDesc = document.getElementById('feeImportProgressDesc');
        const progressSpinner = document.getElementById('feeImportProgressSpinner');

        let progressValue = 1;
        let serverOutcome = null;
        let completing = false;

        function setCheckProgressDisplay(value) {
            progressValue = Math.max(1, Math.min(100, value));
            const displayValue = Math.floor(progressValue);
            if (progressBar) {
                progressBar.value = displayValue;
                progressBar.setAttribute('value', String(displayValue));
            }
            if (progressPercent) {
                progressPercent.textContent = displayValue + '%';
            }
        }

        function setCheckProgressState(state, statusText, descText) {
            if (progressItem) progressItem.dataset.uploadState = state;
            if (progressStatus && typeof statusText === 'string') {
                progressStatus.textContent = statusText;
            }
            if (progressDesc && typeof descText === 'string') {
                progressDesc.textContent = descText;
            }
            if (progressSpinner) {
                progressSpinner.hidden = state === 'saved' || state === 'error';
            }
        }

        stopCheckProgressRunner = startFeeCheckInterval(({ elapsedSteps }) => {
            if (runId !== checkRunId || completing) return;

            if (serverOutcome && serverOutcome.ok) {
                completing = true;
                clearCheckProgressRunner();
                setCheckProgressDisplay(100);
                setCheckProgressState('saved', 'Verified', 'Template check complete. Opening change review…');
                checkFinishTimer = scheduleBgTimeout(() => {
                    endCheckKeepAlive();
                    if (runId !== checkRunId) return;
                    renderPreviewModal(serverOutcome.data, file.name);
                }, 100);
                return;
            }

            const nextValue = advanceFeeCheckProgress(progressValue, elapsedSteps);
            if (nextValue > progressValue) {
                setCheckProgressDisplay(nextValue);
                if (nextValue >= 45 && progressItem?.dataset.uploadState !== 'processing') {
                    setCheckProgressState('processing', 'Checking sheets and calculating changes…');
                }
            }
        }, FEE_CHECK_TICK_MS);

        const fd = new FormData();
        fd.append('fee_file', file);

        const controller = new AbortController();
        checkAbortController = controller;

        try {
            const res = await fetch({{ Js::from(route('fees.import.preview')) }}, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: fd,
                signal: controller.signal,
                glsLoading: false
            });

            if (runId !== checkRunId) return;

            const data = await res.json();
            if (runId !== checkRunId) return;

            if (!res.ok || !data.ok) {
                clearCheckTimers();
                setCheckProgressState('error', 'Verification failed · template could not be validated');
                checkFinishTimer = scheduleBgTimeout(() => {
                    endCheckKeepAlive();
                    if (runId !== checkRunId) return;
                    if (modalTitle) modalTitle.textContent = 'Template Verification Failed';
                    confirmForm.hidden = true;
                    cancelBtn.hidden = false;
                    cancelBtn.textContent = 'Close';
                    modalBody.innerHTML = `
                        <div role="alert" style="background:#fef2f2; border:1px solid #fecaca; border-left:4px solid #ef4444; padding:18px 20px; border-radius:8px; color:#991b1b; font-size:13px; line-height:1.5;">
                            <strong style="display:block; font-size:14px; margin-bottom:6px; color:#7f1d1d;">Could not validate Fee Schedule template</strong>
                            <div style="margin:0;white-space:pre-line;">${esc(data.message || 'The uploaded template could not be verified. Please ensure the template was exported first and retains its original structure.')}</div>
                        </div>
                    `;
                }, 450);
                return;
            }

            serverOutcome = { ok: true, data };
        } catch (err) {
            if (err.name === 'AbortError' || runId !== checkRunId) {
                endCheckKeepAlive();
                return;
            }
            clearCheckTimers();
            setCheckProgressState('error', 'Upload failed · unable to check template');
            checkFinishTimer = scheduleBgTimeout(() => {
                endCheckKeepAlive();
                if (runId !== checkRunId) return;
                if (modalTitle) modalTitle.textContent = 'Upload Error';
                confirmForm.hidden = true;
                cancelBtn.hidden = false;
                cancelBtn.textContent = 'Close';
                modalBody.innerHTML = `
                    <div role="alert" style="background:#fef2f2; border:1px solid #fecaca; border-left:4px solid #ef4444; padding:18px 20px; border-radius:8px; color:#991b1b; font-size:13px; line-height:1.5;">
                        <strong style="display:block; font-size:14px; margin-bottom:6px; color:#7f1d1d;">Upload Failed</strong>
                        <p style="margin:0;">Unable to upload and analyze the template. Please check your connection and try again.</p>
                    </div>
                `;
            }, 450);
        } finally {
            if (checkAbortController === controller) {
                checkAbortController = null;
            }
        }
    });

    function renderUnrecognizedSection(unrecognized) {
        if (!Array.isArray(unrecognized) || unrecognized.length === 0) {
            return '';
        }
        return `
            <div class="fee-unrecognized-box" role="alert">
                <strong style="display:block;font-size:14px;margin-bottom:4px;color:#78350f;">&#9888; Unrecognized Entries Detected (${unrecognized.length})</strong>
                <p style="margin:0 0 10px;font-size:12.5px;">
                    The following rows or columns are outside the bordered table or do not match the table's thin black border lines.
                    They were <strong>NOT recognized</strong> by the system and will <strong>NOT be imported</strong>.
                    You can cancel to fix their table borders in Excel, or proceed to apply only the recognized changes.
                </p>
                <div class="table-responsive fee-diff-scroll" style="background:#fff;border:1px solid #fde68a;border-radius:6px;">
                    <table class="gls-table lto-style-table" style="font-size:12px;margin:0;">
                        <thead>
                            <tr>
                                <th>Worksheet &amp; Cell</th>
                                <th>Unrecognized Content</th>
                                <th>Reason</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${unrecognized.map(item => `<tr>
                                <td><span class="fee-diff-box-code">${esc(item.sheet)}!${esc(item.cell)}</span></td>
                                <td><strong>${esc(item.entry)}</strong></td>
                                <td>${esc(item.reason)}</td>
                            </tr>`).join('')}
                        </tbody>
                    </table>
                </div>
            </div>
        `;
    }

    function renderPreviewModal(data, fileName) {
        activeToken = data.token || '';
        tokenInput.value = activeToken;
        const brandDecisionInputs = document.getElementById('feeImportBrandDecisionsInputs');
        if (brandDecisionInputs) {
            brandDecisionInputs.innerHTML = '';
        }
        if (modalTitle) {
            modalTitle.innerHTML = 'Fee Schedule Review &middot; <span style="font-weight:600;font-size:13px;color:#cbd5e1;">' + esc(fileName) + '</span>';
        }

        const changes = Array.isArray(data.changes) ? data.changes : [];
        const newBrands = Array.isArray(data.new_brands) ? data.new_brands : [];
        const newAreas = Array.isArray(data.new_areas) ? data.new_areas : [];
        const unrecognized = Array.isArray(data.unrecognized_entries) ? data.unrecognized_entries : [];

        if (!data.has_changes) {
            confirmForm.hidden = true;
            cancelBtn.hidden = false;
            cancelBtn.textContent = 'Close';
            if (unrecognized.length > 0) {
                modalBody.innerHTML = `
                    <div role="status" style="background:#fffbeb;border:1px solid #fde68a;padding:14px 16px;border-radius:8px;margin-bottom:14px;color:#92400e;font-size:13px;line-height:1.5;">
                        <p style="margin:0 0 4px;font-weight:700;font-size:14px;">No recognized changes detected.</p>
                        <p style="margin:0;">All recognized cells inside the bordered tables of <strong>${esc(fileName)}</strong> match the current system data, but unrecognized entries were found outside the table lines.</p>
                    </div>
                    ${renderUnrecognizedSection(unrecognized)}
                `;
            } else {
                modalBody.innerHTML = `
                    <div role="status" style="background:#f0fdf4;border:1px solid #bbf7d0;padding:18px 20px;border-radius:8px;color:#166534;font-size:13px;line-height:1.5;">
                        <p style="margin:0 0 6px;font-weight:700;font-size:14px;">No changes detected.</p>
                        <p style="margin:0;">Every cell and row in <strong>${esc(fileName)}</strong> matches the current system fee data.</p>
                    </div>
                `;
            }
            return;
        }

        confirmForm.hidden = false;
        cancelBtn.hidden = false;
        applyBtn.disabled = false;
        cancelBtn.textContent = 'Cancel Import';

        const isRoleAccess = c => String(c.kind || '').startsWith('role_access_');
        const areaChanges = changes.filter(c => (c.kind || '') === 'area');
        const payeeChanges = changes.filter(c => (c.kind || '') === 'payee');
        const roleAccessChanges = changes.filter(isRoleAccess);
        const nonPayeeEdits = (Array.isArray(data.edits) ? data.edits : []).filter(e => !['payee', 'area'].includes(e.kind || '') && !isRoleAccess(e));
        const nonPayeeAdds = (Array.isArray(data.adds) ? data.adds : []).filter(a => !['payee', 'area'].includes(a.kind || '') && !isRoleAccess(a));
        const nonPayeeDeletes = (Array.isArray(data.deletes) ? data.deletes : []).filter(d => !['payee', 'area'].includes(d.kind || '') && !isRoleAccess(d));
        const totalChanges = changes.length || (nonPayeeEdits.length + nonPayeeAdds.length + nonPayeeDeletes.length + payeeChanges.length + areaChanges.length + roleAccessChanges.length);

        let html = `
            <div role="status" style="background:#eff6ff;border:1px solid #bfdbfe;border-left:4px solid #3b82f6;padding:14px 16px;border-radius:8px;margin-bottom:18px;color:#1e40af;font-size:13px;line-height:1.5;">
                <strong>Fee Schedule Review:</strong> Review the detected changes from <strong>${esc(fileName)}</strong> below. No database changes will be saved until you click <strong>Confirm and Apply Changes</strong>.
            </div>
        `;

        html += renderUnrecognizedSection(unrecognized);

        if (newBrands.length > 0) {
            html += `
                <div class="fee-brand-prompt-card" id="feeModalNewBrandPrompt" role="region" aria-label="Confirm new brands">
                    <strong style="display:block;font-size:14px;margin-bottom:4px;color:#0369a1;">New Brand(s) Detected in LTO FEES (${newBrands.length})</strong>
                    <p style="margin:0 0 6px;font-size:12.5px;line-height:1.5;">
                        The following newly inputted brand(s) do not yet exist in the system. Would you like to add them?
                        Approved brands will be provisioned across all active areas using <code>IH MISC SOP</code> and <code>RPH SERV FEE</code> regional presets and included in <code>LTO FEES</code> on the next export.
                    </p>
                    ${newBrands.map((nb, idx) => {
                        const modelsList = Array.isArray(nb.models) ? nb.models : [];
                        const modelSummary = modelsList.map(m => {
                            const variants = Array.isArray(m.variants) && m.variants.length ? ' [' + m.variants.join(', ') + ']' : '';
                            const lto = typeof m.lto_fee === 'number' ? ' (LTO: ₱' + m.lto_fee.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ')' : '';
                            return esc(m.model) + esc(variants) + esc(lto);
                        }).join('<br>');
                        return `
                            <div class="fee-brand-prompt-item">
                                <div style="flex:1 1 320px;min-width:220px;">
                                    <div style="font-weight:800;font-size:13.5px;color:#0f172a;margin-bottom:4px;">Add new brand "${esc(nb.brand)}"?</div>
                                    <div style="font-size:12px;color:#475569;line-height:1.45;">${modelSummary}</div>
                                </div>
                                <div class="fee-brand-prompt-choices" role="radiogroup" aria-label="Add brand ${esc(nb.brand)}">
                                    <label class="fee-brand-choice fee-brand-choice--yes">
                                        <input type="radio" name="modal_brand_decision_${idx}" value="yes" data-new-brand="${esc(nb.brand)}">
                                        Yes &mdash; Add "${esc(nb.brand)}"
                                    </label>
                                    <label class="fee-brand-choice fee-brand-choice--no">
                                        <input type="radio" name="modal_brand_decision_${idx}" value="no" data-new-brand="${esc(nb.brand)}">
                                        No &mdash; Skip
                                    </label>
                                </div>
                            </div>
                        `;
                    }).join('')}
                    <div id="feeModalNewBrandStatus" style="margin-top:10px;font-size:12px;font-weight:700;color:#b45309;">
                        Please choose Yes or No for each newly inputted brand above before confirming.
                    </div>
                </div>
            `;
        }

        html += `
            <div class="fee-diff-badges">
                <span class="fee-diff-badge fee-diff-badge--edit">✎ ${nonPayeeEdits.length} Box Edit(s)</span>
                <span class="fee-diff-badge fee-diff-badge--add">+ ${nonPayeeAdds.length} Row(s) to Add</span>
                <span class="fee-diff-badge fee-diff-badge--delete">&minus; ${nonPayeeDeletes.length} Row(s) to Delete</span>
                ${payeeChanges.length > 0 ? `<span class="fee-diff-badge fee-diff-badge--payee">👥 ${payeeChanges.length} Payee Update(s)</span>` : ''}
                ${roleAccessChanges.length > 0 ? `<span class="fee-diff-badge fee-diff-badge--access">👤 ${roleAccessChanges.length} Account / Access Change(s)</span>` : ''}
                ${areaChanges.length > 0 ? `<span class="fee-diff-badge fee-diff-badge--area">📍 ${areaChanges.length} New Area(s)</span>` : ''}
                ${newBrands.length > 0 ? `<span class="fee-diff-badge fee-diff-badge--brand">🚗 ${newBrands.length} New Brand(s)</span>` : ''}
                ${unrecognized.length > 0 ? `<span class="fee-diff-badge fee-diff-badge--warn">&#9888; ${unrecognized.length} Unrecognized Entry(s)</span>` : ''}
            </div>
        `;

        if (roleAccessChanges.length > 0) {
            html += `
                <div class="table-card fee-diff-section">
                    <div class="fee-diff-section-header">
                        <h4>Account &amp; Role Access Changes (${roleAccessChanges.length})</h4>
                        <span>Creates or updates accounts across DEALERS ACCESS and ACCOUNTS ACCESS</span>
                    </div>
                    <div class="table-responsive fee-diff-scroll">
                        <table class="gls-table lto-style-table" style="font-size:12px;">
                            <thead>
                                <tr>
                                    <th>Worksheet &amp; Box</th>
                                    <th>Area</th>
                                    <th>Account / Dealer</th>
                                    <th>Role / Field</th>
                                    <th>Change / Details</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${roleAccessChanges.map(item => {
                                    const isAdd = item.action === 'add';
                                    const actionLabel = item.kind === 'role_access_dealer_branch_add'
                                        ? '+ New Branch'
                                        : (isAdd ? '+ New Account' : 'Update');
                                    const actionBadge = isAdd
                                        ? `<span class="badge" style="background:#dcfce7;color:#166534;font-weight:700;">${actionLabel}</span>`
                                        : `<span class="badge" style="background:#fef9c3;color:#854d0e;font-weight:700;">${actionLabel}</span>`;
                                    const detailHtml = isAdd
                                        ? `<span class="fee-diff-new">${esc(item.summary || '')}</span>`
                                        : `<span class="fee-diff-old">${esc(item.old_value ?? '—')}</span> <span class="fee-diff-new">${esc(item.new_value ?? '—')}</span>`;
                                    return `<tr>
                                        <td><span class="fee-diff-box-code">${esc(item.sheet)}!${esc(item.cell)}</span></td>
                                        <td>${esc(item.area)}</td>
                                        <td><strong>${esc(item.target)}</strong></td>
                                        <td>${esc(item.column)}</td>
                                        <td>${detailHtml}</td>
                                        <td>${actionBadge}</td>
                                    </tr>`;
                                }).join('')}
                            </tbody>
                        </table>
                    </div>
                </div>
            `;
        }

        if (areaChanges.length > 0) {
            html += `
                <div class="table-card fee-diff-section">
                    <div class="fee-diff-section-header">
                        <h4>New Areas to Add (${areaChanges.length})</h4>
                        <span>Validated across PAYEE, IH MISC SOP, and RPH SERV FEE sheets</span>
                    </div>
                    <div class="table-responsive fee-diff-scroll">
                        <table class="gls-table lto-style-table" style="font-size:12px;">
                            <thead>
                                <tr>
                                    <th>Worksheet &amp; Box</th>
                                    <th>New Area</th>
                                    <th>Default Preset Fees</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${areaChanges.map(a => `<tr>
                                    <td><span class="fee-diff-box-code">${esc(a.sheet)}!${esc(a.cell)}</span></td>
                                    <td><strong>${esc(a.area)}</strong></td>
                                    <td>${esc(a.summary)}</td>
                                    <td><span class="badge" style="background:#ede9fe;color:#5b21b6;font-weight:700;">+ New Area</span></td>
                                </tr>`).join('')}
                            </tbody>
                        </table>
                    </div>
                </div>
            `;
        }

        if (payeeChanges.length > 0) {
            html += `
                <div class="table-card fee-diff-section">
                    <div class="fee-diff-section-header">
                        <h4>Payee Updates (${payeeChanges.length})</h4>
                        <span>Distinction between Liasons and 3rd-Party</span>
                    </div>
                    <div class="table-responsive fee-diff-scroll">
                        <table class="gls-table lto-style-table" style="font-size:12px;">
                            <thead>
                                <tr>
                                    <th>Worksheet &amp; Box</th>
                                    <th>Area</th>
                                    <th>Payee Type / Channel</th>
                                    <th>Current System Payee</th>
                                    <th>New Payee to Save</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${payeeChanges.map(p => {
                                    const isTp = (p.channel === 'third_party') || String(p.target || '').toLowerCase().includes('3rd');
                                    const channelBadge = isTp
                                        ? '<span class="badge" style="background:#ccfbf1;color:#0f766e;font-weight:700;">3rd-Party</span>'
                                        : '<span class="badge" style="background:#e0e7ff;color:#3730a3;font-weight:700;">LTO Liaison</span>';
                                    return `<tr>
                                        <td><span class="fee-diff-box-code">${esc(p.sheet)}!${esc(p.cell)}</span></td>
                                        <td>${esc(p.area)}</td>
                                        <td>${channelBadge}</td>
                                        <td><span class="fee-diff-old">${esc(p.old_value)}</span></td>
                                        <td><span class="fee-diff-new">${esc(p.new_value)}</span></td>
                                        <td><span class="badge" style="background:#fef9c3;color:#854d0e;font-weight:700;">${esc((p.action || 'edit').toUpperCase())}</span></td>
                                    </tr>`;
                                }).join('')}
                            </tbody>
                        </table>
                    </div>
                </div>
            `;
        }

        if (nonPayeeEdits.length > 0) {
            html += `
                <div class="table-card fee-diff-section">
                    <div class="fee-diff-section-header">
                        <h4>Specific Box Edits (${nonPayeeEdits.length})</h4>
                    </div>
                    <div class="table-responsive fee-diff-scroll">
                        <table class="gls-table lto-style-table" style="font-size:12px;">
                            <thead>
                                <tr>
                                    <th>Worksheet &amp; Box</th>
                                    <th>Area</th>
                                    <th>Brand / Model</th>
                                    <th>Column / Category</th>
                                    <th>Current System Value</th>
                                    <th>New Value to Save</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${nonPayeeEdits.map(item => `<tr>
                                    <td><span class="fee-diff-box-code">${esc(item.sheet)}!${esc(item.cell)}</span></td>
                                    <td>${esc(item.area)}</td>
                                    <td><strong>${esc(item.target)}</strong></td>
                                    <td>${esc(item.column)}</td>
                                    <td><span class="fee-diff-old">${esc(item.old_value)}</span></td>
                                    <td><span class="fee-diff-new">${esc(item.new_value)}</span></td>
                                    <td><span class="badge" style="background:#fef9c3;color:#854d0e;font-weight:700;">Edit</span></td>
                                </tr>`).join('')}
                            </tbody>
                        </table>
                    </div>
                </div>
            `;
        }

        if (nonPayeeAdds.length > 0) {
            html += `
                <div class="table-card fee-diff-section">
                    <div class="fee-diff-section-header">
                        <h4>New Model Rows to Add (${nonPayeeAdds.length})</h4>
                    </div>
                    <div class="table-responsive fee-diff-scroll">
                        <table class="gls-table lto-style-table" style="font-size:12px;">
                            <thead>
                                <tr>
                                    <th>Worksheet &amp; Row</th>
                                    <th>Area</th>
                                    <th>Brand / Model</th>
                                    <th>Details to Save</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${nonPayeeAdds.map(item => `<tr>
                                    <td><span class="fee-diff-box-code">${esc(item.sheet)} (${esc(item.cell)})</span></td>
                                    <td>${esc(item.area)}</td>
                                    <td><strong>${esc(item.target)}</strong></td>
                                    <td>${esc(item.summary)}</td>
                                    <td><span class="badge" style="background:#dcfce7;color:#166534;font-weight:700;">+ Add</span></td>
                                </tr>`).join('')}
                            </tbody>
                        </table>
                    </div>
                </div>
            `;
        }

        if (nonPayeeDeletes.length > 0) {
            html += `
                <div class="table-card fee-diff-section">
                    <div class="fee-diff-section-header">
                        <h4>Model Rows to Delete (${nonPayeeDeletes.length})</h4>
                    </div>
                    <div class="table-responsive fee-diff-scroll">
                        <table class="gls-table lto-style-table" style="font-size:12px;">
                            <thead>
                                <tr>
                                    <th>Worksheet</th>
                                    <th>Area</th>
                                    <th>Brand / Model</th>
                                    <th>Current Values to Remove</th>
                                    <th>Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${nonPayeeDeletes.map(item => `<tr>
                                    <td><span class="fee-diff-box-code">${esc(item.sheet)}</span></td>
                                    <td>${esc(item.area)}</td>
                                    <td><strong>${esc(item.target)}</strong></td>
                                    <td>${esc(item.summary)}</td>
                                    <td><span class="badge" style="background:#fee2e2;color:#991b1b;font-weight:700;">− Delete</span></td>
                                </tr>`).join('')}
                            </tbody>
                        </table>
                    </div>
                </div>
            `;
        }

        modalBody.innerHTML = html;

        const syncBrandDecisions = () => {
            if (brandDecisionInputs) {
                brandDecisionInputs.innerHTML = '';
            }
            if (newBrands.length === 0) {
                if (applyBtn) {
                    applyBtn.disabled = false;
                    applyBtn.textContent = unrecognized.length > 0
                        ? 'Confirm & Apply ' + totalChanges + ' Recognized Change(s)'
                        : 'Confirm and Apply ' + totalChanges + ' Change(s)';
                }
                return;
            }

            if (brandDecisionInputs) {
                const flagInput = document.createElement('input');
                flagInput.type = 'hidden';
                flagInput.name = 'has_brand_decisions';
                flagInput.value = '1';
                brandDecisionInputs.appendChild(flagInput);
            }

            const approvedSet = new Set();
            let allDecided = true;
            newBrands.forEach((nb, idx) => {
                const checked = modalBody.querySelector(`input[name="modal_brand_decision_${idx}"]:checked`);
                if (!checked) {
                    allDecided = false;
                } else if (checked.value === 'yes') {
                    approvedSet.add(String(nb.brand || '').toUpperCase());
                    if (brandDecisionInputs) {
                        const input = document.createElement('input');
                        input.type = 'hidden';
                        input.name = 'approved_new_brands[]';
                        input.value = nb.brand;
                        brandDecisionInputs.appendChild(input);
                    }
                }
            });

            const statusEl = document.getElementById('feeModalNewBrandStatus');
            const effectiveCount = changes.filter(c => {
                if (!c.is_new_brand) return true;
                const b = String(c.new_brand_name || c.brand || '').toUpperCase();
                return approvedSet.has(b);
            }).length;

            if (!allDecided) {
                if (statusEl) {
                    statusEl.style.color = '#b45309';
                    statusEl.textContent = 'Please choose Yes or No for each newly inputted brand above before confirming.';
                }
                if (applyBtn) {
                    applyBtn.disabled = true;
                    applyBtn.textContent = 'Select Yes or No for New Brand(s)';
                }
            } else if (effectiveCount === 0) {
                if (statusEl) {
                    statusEl.style.color = '#991b1b';
                    statusEl.textContent = 'All new brands were skipped and no other changes remain. Click Cancel Import to close.';
                }
                if (applyBtn) {
                    applyBtn.disabled = true;
                    applyBtn.textContent = 'No Changes Selected to Apply';
                }
            } else {
                if (statusEl) {
                    statusEl.style.color = '#15803d';
                    statusEl.textContent = 'Brand confirmation complete. Ready to apply ' + effectiveCount + ' change(s).';
                }
                if (applyBtn) {
                    applyBtn.disabled = false;
                    applyBtn.textContent = unrecognized.length > 0
                        ? 'Confirm & Apply ' + effectiveCount + ' Recognized Change(s)'
                        : 'Confirm and Apply ' + effectiveCount + ' Change(s)';
                }
            }
        };

        if (newBrands.length > 0) {
            modalBody.querySelectorAll('#feeModalNewBrandPrompt input[type="radio"]').forEach(radio => {
                radio.addEventListener('change', syncBrandDecisions);
            });
        }
        syncBrandDecisions();
    }

    confirmForm?.addEventListener('submit', () => {
        window.GLSViewSnap?.remember?.('#model-references-section', { block: 'start' });
        activeToken = '';
        applyBtn.disabled = true;
        cancelBtn.hidden = true;
        if (closeBtn) closeBtn.hidden = true;
        if (modalTitle) {
            modalTitle.textContent = 'Applying Fee Schedule Changes';
        }
        modalBody.innerHTML = `
            <div style="text-align:center; padding: 48px 24px;">
                <div style="display:inline-block; width: 44px; height: 44px; border: 3px solid #e2e8f0; border-top-color: #16a34a; border-radius: 50%; animation: glsLoadingSpin 0.8s linear infinite; margin-bottom: 18px;"></div>
                <h3 style="margin: 0 0 8px; font-size: 17px; font-weight: 700; color: #0f172a;">Applying Fee Schedule Changes...</h3>
                <p style="margin: 0 0 16px; font-size: 13px; color: #64748b; max-width: 480px; margin-left: auto; margin-right: auto; line-height: 1.5;">
                    Saving payee updates, provisioning model fee references, and updating rate presets.
                </p>
                <div class="gls-document-loading-track" style="margin: 0 auto; width: 220px;" role="progressbar" aria-label="Saving changes">
                    <span class="gls-document-loading-fill" aria-hidden="true"></span>
                </div>
            </div>
        `;
    });
})();
@endif
</script>
<script src="{{ asset('js/fee-preset-editor.js') }}?v={{ filemtime(public_path('js/fee-preset-editor.js')) }}"></script>
@endpush
