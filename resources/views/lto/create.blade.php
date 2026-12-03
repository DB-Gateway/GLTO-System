@extends('layouts.app')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/lto-manual-entry.css') }}?v={{ filemtime(public_path('css/lto-manual-entry.css')) }}">
@endpush

@section('content')
@php
    $source = session(\App\Services\ManualVehicleEntry::SESSION_KEY);
    $source = is_array($source) && ($source['expires_at'] ?? 0) >= now()->timestamp && ($source['uploaded_by'] ?? null) === auth()->id() && !empty($source['pair_verified']) ? $source : null;
    $sourceToken = $source['token'] ?? '';
    $manualBranches = collect($branchCatalog)->filter(fn ($entry) => (!auth()->user()->isLTOStaff() && !auth()->user()->isLTOSupervisor()) || $entry['region'] === auth()->user()->assignedArea());
@endphp
<div class="manual-entry" data-manual-entry data-extract-url="{{ route('lto.manual-document.extract') }}" data-source-values="{{ json_encode($source['extracted_values'] ?? []) }}">
    <div class="manual-entry-heading">
        <div><h1>New Entry</h1><p>Upload a matching OR and CR, read their details, and complete your vehicle entry.</p></div>
        <x-back-link :fallback="route('lto.index')" />
    </div>
    @if($errors->any())
        <div class="manual-entry-error" role="alert"><strong>Complete the highlighted details before saving.</strong><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    <form method="POST" action="{{ route('lto.store') }}" enctype="multipart/form-data" data-entry-form>
        @csrf
        <input type="hidden" name="document_token" value="{{ $sourceToken }}" data-document-token>
        <input type="hidden" name="entry_reviewed" value="0" data-entry-reviewed>
        <div class="manual-entry-layout">
            <section class="table-card manual-source-panel">
                <h2>1. Upload OR/CR</h2>
                <p>Upload both documents for the same vehicle. PDF, JPG/JPEG or PNG, up to 10 MB each.</p>
                <div class="manual-document-stack">
                    @foreach(\App\Services\ManualVehicleEntry::DOCUMENT_LABELS as $type => $label)
                        @php $document = $source['documents'][$type] ?? null; @endphp
                        <div class="manual-document" data-document-slot="{{ $type }}" @if($document) data-retained-document="{{ json_encode(['filename' => $document['original_name'], 'preview_url' => route('lto.manual-document.preview', ['document_token' => $sourceToken, 'type' => $type])]) }}" @endif>
                            <label for="manual_{{ $type }}">{{ $label }} <span aria-hidden="true">*</span></label>
                            <div class="manual-dropzone" data-dropzone @if($document) hidden @endif>
                                <svg aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M12 16V4m-4 4 4-4 4 4M4 16v4h16v-4"/></svg>
                                <strong>Drag &amp; drop your {{ $loop->first ? 'OR' : 'CR' }} here</strong>
                                <span>or click to choose a file</span>
                                <small id="manual_{{ $type }}_help">PDF, JPG/JPEG or PNG · Max 10 MB</small>
                                <input id="manual_{{ $type }}" type="file" name="{{ $type }}" accept="application/pdf,image/jpeg,image/png,.pdf,.jpg,.jpeg,.png" data-source-file aria-describedby="manual_{{ $type }}_help" @required(!$source)>
                            </div>
                            <div class="manual-file-selection" data-file-selection @if(!$document) hidden @endif>
                                <a class="manual-uploaded-label" data-open-source href="{{ $document ? route('lto.manual-document.preview', ['document_token' => $sourceToken, 'type' => $type]) : '#' }}" aria-haspopup="dialog" title="View {{ $label }}">
                                    <svg class="attachment-file-icon" data-source-icon width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"></svg>
                                    <strong class="manual-source-name" data-source-name>{{ $document['original_name'] ?? '' }}</strong>
                                </a>
                                <button type="button" class="btn btn-secondary btn-sm" data-remove-document aria-label="Undo {{ $label }} upload">Undo</button>
                            </div>
                            <p class="manual-field-error" data-file-error role="alert" hidden></p>
                        </div>
                    @endforeach
                </div>
                <button type="button" class="btn btn-primary manual-read-button" data-read-document disabled>Read documents</button>
                <p class="manual-extraction-message" data-extraction-message data-state="{{ $source ? 'success' : 'idle' }}" role="status" aria-live="polite">{{ $source ? 'OR and CR matched. Your documents are retained. Review the entry details.' : 'Choose both documents, then click Read documents to check that they match.' }}</p>
            </section>
            <section class="table-card manual-details-panel {{ $source ? '' : 'is-locked' }}" data-details-panel>
                <div class="manual-details-content" data-details-content @if(!$source) inert @endif>
                <h2>2. Complete entry details</h2>
                <p>Check extracted values against the document. All fields are required. Enter N/A for Financing Company when it does not apply.</p>
                <fieldset class="manual-details-fields" data-details-fields @disabled(!$source)>
                <div class="manual-fields-grid">
                    @foreach(\App\Support\VehicleFields::yanaDefinitions() as $field => $definition)
                        @php $label = $field === 'customer' ? 'Customer Name' : $definition['label']; @endphp
                        <div class="manual-field">
                            <label for="manual_{{ $field }}">{{ $label }} <span aria-hidden="true">*</span></label>
                            <input id="manual_{{ $field }}" name="{{ $field }}" class="form-control" value="{{ $field === 'cs_no' ? mb_strtoupper((string) old($field, $source['extracted_values'][$field] ?? ''), 'UTF-8') : old($field, $source['extracted_values'][$field] ?? '') }}" required
                                type="{{ $field === 'release_date' ? 'date' : ($field === 'outstanding_balance' ? 'number' : 'text') }}"
                                data-entry-field data-label="{{ $label }}"
                                @if($field === 'outstanding_balance') min="0" max="9999999999999.99" step="0.01" @else maxlength="255" @endif
                                @if($field === 'cs_no') pattern="[A-Za-z0-9]+" style="text-transform: uppercase;" oninput="this.value = this.value.toUpperCase()" title="Alphanumeric only in ALL CAPS (letters and numbers, no spaces or symbols)." @endif
                                @if($field === 'business_unit') list="manual_business_units" @endif
                                @if($field === 'customer') autocomplete="name" @endif
                                @if($errors->has($field)) aria-invalid="true" aria-describedby="manual_{{ $field }}_error" @endif>
                            @error($field)<p class="manual-field-error" id="manual_{{ $field }}_error">{{ $message }}</p>@enderror
                        </div>
                    @endforeach
                </div>
                <datalist id="manual_business_units">@foreach($manualBranches as $branch)<option value="{{ $branch['branch'] }}">{{ $branch['label'] ?? $branch['branch'] }}</option>@endforeach</datalist>
                <fieldset class="manual-transmittal">
                    <legend>Transmittal Type</legend>
                    <div class="manual-transmittal-switch">
                        @foreach(['Cash', 'Financing'] as $type)
                            <label><input type="radio" name="transmittal_type" value="{{ $type }}" @checked(old('transmittal_type', 'Cash') === $type) required><span>{{ $type }}</span></label>
                        @endforeach
                    </div>
                    @error('transmittal_type')<p class="manual-field-error">{{ $message }}</p>@enderror
                </fieldset>
                <div class="manual-entry-actions"><x-back-link :fallback="route('lto.index')">Cancel</x-back-link><button type="button" class="btn btn-primary" data-preview-entry>Preview Entry</button></div>
                </fieldset>
                </div>
                <div class="manual-details-lock-overlay" data-details-lock role="status" @if($source) hidden @endif>
                    <div class="manual-details-lock-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="10" width="16" height="11" rx="2"/><path d="M8 10V7a4 4 0 1 1 8 0v3M12 14v3"/></svg></div>
                    <strong>Entry details are locked</strong>
                    <p>Upload your OR and CR in step 1, then click Read documents. Once they match, the available details will be filled in here.</p>
                </div>
            </section>
        </div>
        <dialog class="manual-entry-dialog" data-entry-dialog aria-labelledby="entry_preview_heading">
            <h2 id="entry_preview_heading">Review new entry</h2>
            <p>Confirm these details match the uploaded OR/CR and your completed information.</p>
            <dl data-entry-summary></dl>
            <label class="manual-review-confirm"><input type="checkbox" data-review-confirm> I reviewed the document and entry details.</label>
            <div class="manual-entry-actions"><button type="button" class="btn btn-secondary" data-close-preview>Back to Edit</button><button type="button" class="btn btn-primary" data-save-entry disabled>Save Vehicle</button></div>
        </dialog>
    </form>
</div>
<x-document-viewer context="lto" />
@endsection

@push('scripts')
    <script src="{{ asset('js/lto-manual-entry.js') }}?v={{ filemtime(public_path('js/lto-manual-entry.js')) }}" defer></script>
@endpush
