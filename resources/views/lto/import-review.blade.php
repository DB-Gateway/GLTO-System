@extends('layouts.app')

@section('content')
@php
    $duplicateWarnings = collect($preview['warnings'] ?? [])->filter(fn ($warning) => !empty($warning['duplicate_prompt']))->values();
    $duplicateWarningsByRow = $duplicateWarnings->keyBy('row');
    $duplicateRows = $duplicateWarnings->pluck('row')->all();
    $totalUploadedCount = count($preview['rows']);
    $duplicateCount = $duplicateWarnings->count();
    $nonDuplicateRows = collect($preview['rows'])->reject(fn ($row) => in_array($row['row'], $duplicateRows, true))->values();
    $unmatchedRows = $nonDuplicateRows->filter(fn ($row) => !empty($row['variant_unmatched']) || !empty($row['model_needs_selection']))->values();
    $unmatchedRowNumbers = $unmatchedRows->pluck('row')->all();
    $matchingRows = $nonDuplicateRows->reject(fn ($row) => in_array($row['row'], $unmatchedRowNumbers, true))->values();
    $mainTableRows = collect($preview['rows'])->reject(fn ($row) => in_array($row['row'], $unmatchedRowNumbers, true))->values();
    $matchingCount = $matchingRows->count();
    $unmatchedCount = $unmatchedRows->count();
    $yanaFields = \App\Support\VehicleFields::yanaDefinitions();
    $duplicateCopyFields = [
        'cs_no' => 'CS Number',
        'customer' => 'Customer Name',
        'model' => 'Product Description',
        'color' => 'Exterior Color',
        'brand' => 'Brand',
        'branch' => 'Branch',
        'region' => 'Area / Region',
        'release_date' => 'Delivery Date',
        'engine_no' => 'Engine No.',
        'chassis_no' => 'Chassis No.',
        'bu' => 'BU',
        'site' => 'Site',
        'business_unit' => 'Description (BU)',
        'financing_company' => 'Financing Company',
        'outstanding_balance' => 'Outstanding Balance',
    ];
@endphp
<div class="yana-import-review">
    <div class="import-review-heading">
        <div>
            <h2>{{ $preview['_filename'] ?? 'YANA report import' }}</h2>
            <p>
                {{ number_format($totalUploadedCount) }} vehicle(s) &middot; {{ number_format($matchingCount) }} matching Fees (LTO FEES)
                @if($unmatchedCount > 0)
                    &middot; {{ number_format($unmatchedCount) }} not matching
                @endif
                &middot; {{ count($importDrafts) }} saved draft(s)
            </p>
        </div>
        <form method="POST" action="{{ route('lto.import.minimize') }}">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <input type="hidden" name="return_to" value="lto">
            <button type="submit" class="btn btn-secondary" data-minimize-import aria-label="Minimize import to saved drafts">Save draft</button>
        </form>
    </div>

    <div id="lto-review-concurrency-alert" class="yana-import-notice" role="alert" hidden>
        <strong>Area import in progress:</strong> <span id="lto-review-concurrency-message"></span>
    </div>

    @if($matchingCount > 0 && $unmatchedCount === 0)
        <div class="yana-import-prompt yana-import-prompt--ready" role="region" aria-label="Upload matching vehicles confirmation" data-variant-match-prompt>
            <p class="yana-import-prompt-question">
                <strong>Would you like to upload the {{ number_format($matchingCount) }} {{ \Illuminate\Support\Str::plural('vehicle', $matchingCount) }} matching the variants in Fees (LTO FEES)?</strong>
            </p>
            <p class="yana-import-prompt-detail">
                All {{ number_format($matchingCount) }} {{ \Illuminate\Support\Str::plural('vehicle', $matchingCount) }} match an approved variant in <strong>Fees &rarr; LTO FEES</strong>.
            </p>
        </div>
    @elseif($matchingCount === 0 && $unmatchedCount > 0)
        <div class="yana-import-prompt yana-import-prompt--blocked" role="alert" data-variant-match-prompt>
            <div class="yana-import-prompt-copy">
                <p class="yana-import-prompt-question">
                    <strong>None of the {{ number_format($unmatchedCount) }} {{ \Illuminate\Support\Str::plural('vehicle', $unmatchedCount) }} match any variant in Fees (LTO FEES) and cannot be uploaded.</strong>
                </p>
                <p class="yana-import-prompt-detail">
                    All {{ number_format($unmatchedCount) }} unmatched {{ \Illuminate\Support\Str::plural('vehicle', $unmatchedCount) }} were separated from the main table. Please fix them in your file or add the variant(s) inside the bordered table on the <strong>LTO FEES</strong> sheet in Fees, then upload again.
                </p>
            </div>
        </div>
    @endif

    @if($duplicateWarnings->isNotEmpty())
        <div class="yana-import-notice yana-import-notice--duplicate" role="alert">
            <div class="yana-import-duplicate-banner-row">
                <p>
                    <strong>{{ number_format($duplicateCount) }} of {{ number_format($totalUploadedCount) }} with existing CS no.</strong>
                    @if($matchingCount > 0)
                        {{ number_format($matchingCount) }} remaining matching {{ \Illuminate\Support\Str::plural('vehicle', $matchingCount) }} can be uploaded. Existing records will be skipped.
                    @else
                        There are no remaining matching vehicles to upload.
                    @endif
                </p>
                <button type="button" class="btn btn-secondary" data-review-duplicates>View Duplicate{{ $duplicateCount > 1 ? 's' : '' }}</button>
            </div>
        </div>
    @endif

    <form id="confirmYanaImport" method="POST" action="{{ route('lto.import.confirm') }}" data-import-activity-url="{{ route('lto.import.activity') }}" data-loading-skip>
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        <input type="hidden" name="confirmed" value="1">
        <input type="hidden" name="skip_duplicates" value="1">
        <input type="hidden" name="skip_unmatched" value="1">
        @php
            $importReviewTablePrefs = is_array(auth()->user()->table_preferences['vehicle-import-yana-review'] ?? null)
                ? auth()->user()->table_preferences['vehicle-import-yana-review']
                : [];
            $savedImportTableWidth = is_numeric($importReviewTablePrefs['table_width'] ?? null) ? max(360, min(3000, (int) $importReviewTablePrefs['table_width'])) : null;
            $savedImportTableHeight = is_numeric($importReviewTablePrefs['table_height'] ?? null) ? max(180, min(2000, (int) $importReviewTablePrefs['table_height'])) : null;
        @endphp
        <div class="table-card {{ $savedImportTableWidth !== null ? 'unified-table-resizable-card is-table-width-resized' : '' }}" @if($savedImportTableWidth !== null) style="--lto-table-width: {{ $savedImportTableWidth }}px;" @endif>
            <div class="table-responsive {{ $savedImportTableHeight !== null ? 'is-table-height-resized' : '' }}" @if($savedImportTableHeight !== null) style="--lto-table-height: {{ $savedImportTableHeight }}px;" @endif tabindex="0" role="region" aria-label="YANA vehicle information to import">
                <table class="gls-table lto-style-table yana-import-table" data-table-key="vehicle-import-yana-review" data-table-label="YANA import review" data-resizable-columns data-resizable-table>
                    <thead><tr>
                        <th scope="col">Worksheet row</th>
                        @foreach($yanaFields as $definition)<th scope="col">{{ $definition['label'] }}</th>@endforeach
                        <th scope="col">Action</th>
                    </tr></thead>
                    <tbody>
                        @forelse($mainTableRows as $entry)
                            @php
                                $isDuplicate = in_array($entry['row'], $duplicateRows, true);
                                $rowDuplicate = $isDuplicate ? $duplicateWarningsByRow->get($entry['row']) : null;
                                $rowExisting = $rowDuplicate['existing_record'] ?? null;
                            @endphp
                            <tr data-table-row-key="{{ $entry['row'] }}" @class(['yana-import-duplicate-row' => $isDuplicate])>
                                <td>
                                    {{ $entry['row'] }}
                                    @if($isDuplicate)
                                        <span class="yana-import-duplicate-label">Existing CS no. &middot; skipped</span>
                                        @if(!empty($rowExisting['processor_label']))
                                            <span class="yana-import-duplicate-meta">Processor: {{ $rowExisting['processor_label'] }}</span>
                                        @endif
                                        @if(!empty($rowExisting['processed_at']))
                                            <span class="yana-import-duplicate-meta">Processed: {{ $rowExisting['processed_at'] }}</span>
                                        @endif
                                    @endif
                                </td>
                                @foreach($yanaFields as $field => $definition)
                                    <td @if($field === 'outstanding_balance') class="yana-import-amount" @endif>
                                        @if($field === 'model')
                                            @php
                                                $rowRawModel = $entry['original_model'] ?? ($entry['values']['model'] ?? null);
                                            @endphp
                                            <div class="yana-import-model-cell" data-import-model-cell>
                                                <div class="yana-import-model-raw">
                                                    <strong>{{ filled($rowRawModel) ? $rowRawModel : '(blank)' }}</strong>
                                                </div>
                                            </div>
                                        @elseif($field === 'outstanding_balance' && is_numeric($entry['values'][$field] ?? null))
                                            {{ number_format((float) $entry['values'][$field], 2) }}
                                        @else
                                            {{ filled($entry['values'][$field] ?? null) ? $entry['values'][$field] : '(blank)' }}
                                        @endif
                                    </td>
                                @endforeach
                                <td><button type="submit" class="btn btn-secondary btn-sm" form="removeImportRecord-{{ $entry['row'] }}" aria-label="Remove CS No. {{ $entry['values']['cs_no'] }} from this import">Remove</button></td>
                            </tr>
                        @empty
                            <tr class="yana-import-empty-row" data-main-table-empty>
                                <td colspan="{{ count($yanaFields) + 2 }}">
                                    <div class="lto-table-empty-state">
                                        <span>No vehicles match any variant in <strong>Fees (LTO FEES)</strong>.
                                        @if($unmatchedCount > 0)
                                            Click <strong>View Unmatched {{ \Illuminate\Support\Str::plural('Vehicle', $unmatchedCount) }} ({{ number_format($unmatchedCount) }})</strong> below to inspect the {{ \Illuminate\Support\Str::plural('vehicle', $unmatchedCount) }} that need to be fixed.
                                        @endif</span>
                                    </div>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </form>
    @foreach($preview['rows'] as $entry)
        <form id="removeImportRecord-{{ $entry['row'] }}" method="POST" action="{{ route('lto.import.remove') }}" data-confirm="Remove this vehicle from the pending import?" data-confirm-title="Remove import record?" data-confirm-accept="Remove record" data-confirm-tone="danger" hidden>
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <input type="hidden" name="row" value="{{ $entry['row'] }}">
        </form>
    @endforeach
    <div class="yana-import-footer">
        <form id="cancelYanaImport" method="POST" action="{{ route('lto.import.cancel') }}">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <button type="submit" class="btn btn-secondary">Cancel import</button>
        </form>
        @if($unmatchedCount > 0)
            <button type="button" class="btn btn-secondary" id="openUnmatchedVariantsModal" data-open-unmatched-modal aria-haspopup="dialog" aria-controls="unmatchedVariantsModal">
                View Unmatched {{ \Illuminate\Support\Str::plural('Vehicle', $unmatchedCount) }} ({{ number_format($unmatchedCount) }})
            </button>
        @endif
        @if($matchingCount > 0)
            <button type="submit" form="confirmYanaImport" class="btn btn-primary" id="confirmYanaImportButton">
                Yes, upload {{ number_format($matchingCount) }} matching {{ \Illuminate\Support\Str::plural('vehicle', $matchingCount) }}
            </button>
        @endif
    </div>

    @if($unmatchedCount > 0)
        <div id="unmatchedVariantsModal" class="import-review-modal import-review-unmatched-modal" role="dialog" aria-modal="true" aria-labelledby="unmatchedVariantsTitle" aria-describedby="unmatchedVariantsDescription" hidden>
            <div class="modal-card import-review-modal-card import-review-unmatched-card">
                <div class="modal-header">
                    <h2 id="unmatchedVariantsTitle" class="modal-title">Unmatched Vehicles &mdash; Not in Fees (LTO FEES)</h2>
                    <span class="import-review-modal-count">{{ number_format($unmatchedCount) }} unmatched</span>
                </div>
                <div class="modal-body">
                    <div class="import-unmatched-summary-bar">
                        <div>
                            <p id="unmatchedVariantsDescription" class="import-unmatched-summary-headline">
                                <strong>{{ number_format($unmatchedCount) }} {{ \Illuminate\Support\Str::plural('vehicle', $unmatchedCount) }}</strong> {{ $unmatchedCount === 1 ? 'does' : 'do' }} not match any variant in <strong>Fees &rarr; LTO FEES</strong>.
                            </p>
                            <p class="import-unmatched-summary-subtext">
                                These {{ \Illuminate\Support\Str::plural('vehicle', $unmatchedCount) }} were separated from the main table and cannot be uploaded. Please fix their Product Description in your YANA file or add the variant inside the bordered table on the <strong>LTO FEES</strong> sheet in Fees, then upload again.
                            </p>
                        </div>
                    </div>
                    <div class="import-review-modal-table" tabindex="0" role="region" aria-label="Vehicles not matching Fees (LTO FEES)">
                        <table class="gls-table lto-style-table import-unmatched-table" data-table-key="vehicle-import-unmatched" data-table-label="Unmatched vehicles" data-table-row-height="auto">
                            <thead>
                                <tr>
                                    <th scope="col">Row</th>
                                    <th scope="col">CS No.</th>
                                    <th scope="col">Brand</th>
                                    <th scope="col">Branch / Region</th>
                                    <th scope="col">Product Description (Variant)</th>
                                    <th scope="col">Customer</th>
                                    <th scope="col">Reason / Fix Needed</th>
                                    <th scope="col">Action</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($unmatchedRows as $unmatched)
                                    @php
                                        $uVals = $unmatched['values'] ?? [];
                                        $uModel = $unmatched['original_model'] ?? ($uVals['model'] ?? null);
                                        $uLocation = trim(($uVals['branch'] ?? '').(!empty($uVals['branch']) && !empty($uVals['region']) ? ' · ' : '').($uVals['region'] ?? ''));
                                    @endphp
                                    <tr data-unmatched-row-key="{{ $unmatched['row'] }}">
                                        <td>{{ $unmatched['row'] }}</td>
                                        <td><strong>{{ filled($uVals['cs_no'] ?? null) ? $uVals['cs_no'] : '(blank)' }}</strong></td>
                                        <td>{{ filled($uVals['brand'] ?? null) ? $uVals['brand'] : '(blank)' }}</td>
                                        <td>{{ $uLocation !== '' ? $uLocation : '(blank)' }}</td>
                                        <td>
                                            <strong class="import-unmatched-variant-name">{{ filled($uModel) ? $uModel : '(blank)' }}</strong>
                                        </td>
                                        <td>{{ filled($uVals['customer'] ?? null) ? $uVals['customer'] : '(blank)' }}</td>
                                        <td class="import-review-modal-issue">
                                            {{ $unmatched['variant_error'] ?? 'Not in Fees (LTO FEES). Fix in file or add in Fees.' }}
                                        </td>
                                        <td>
                                            <button type="submit" class="btn btn-secondary btn-sm" form="removeImportRecord-{{ $unmatched['row'] }}" aria-label="Remove unmatched CS No. {{ $uVals['cs_no'] ?? '' }} from this import">Remove</button>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" id="closeUnmatchedVariantsModal" data-close-unmatched-modal>Close</button>
                </div>
            </div>
        </div>
    @endif

    @if($duplicateWarnings->isNotEmpty())
        <div id="duplicateImportModal" class="import-review-modal import-review-duplicate-modal" role="dialog" aria-modal="true" aria-labelledby="duplicateImportTitle" aria-describedby="duplicateImportDescription">
            <div class="modal-card import-review-modal-card import-review-duplicate-card">
                <div class="modal-header">
                    <h2 id="duplicateImportTitle" class="modal-title">Existing CS No. detected</h2>
                    <span class="import-review-modal-count">{{ number_format($duplicateCount) }} of {{ number_format($totalUploadedCount) }} existing</span>
                </div>
                <div class="modal-body">
                    <div class="import-duplicate-summary-bar">
                        <div>
                            <p id="duplicateImportDescription" class="import-duplicate-summary-headline">
                                <strong>{{ number_format($duplicateCount) }} of {{ number_format($totalUploadedCount) }}</strong> with existing CS no.
                            </p>
                            <p class="import-duplicate-summary-subtext">
                                Previously uploaded vehicle records will be kept and will not be overwritten.
                            </p>
                        </div>
                        @if($duplicateCount > 1)
                            <button type="button" class="btn btn-secondary btn-sm" id="toggleAllDuplicateCopies" data-toggle-all-duplicates aria-expanded="false">
                                View Duplicates
                            </button>
                        @endif
                    </div>
                    <div class="import-review-modal-table" tabindex="0" role="region" aria-label="Duplicate vehicle records">
                        <table class="gls-table lto-style-table import-duplicate-summary-table" data-table-key="vehicle-import-duplicates" data-table-label="Duplicate vehicles" data-table-row-height="auto" data-resizable-columns>
                            <thead>
                                <tr>
                                    <th>Row</th>
                                    <th>CS No.</th>
                                    <th>Processor</th>
                                    <th>Processed At</th>
                                    <th>Duplicate Copy</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($duplicateWarnings as $duplicate)
                                    @php
                                        $existingCopy = is_array($duplicate['existing_record'] ?? null) ? $duplicate['existing_record'] : null;
                                        $incomingCopy = is_array($duplicate['incoming_record'] ?? null) ? $duplicate['incoming_record'] : null;
                                        $isRestrictedRegion = ! empty($duplicate['restricted_region']);
                                        $processorLabel = $existingCopy['processor_label'] ?? ($isRestrictedRegion ? 'Restricted (other region)' : 'Unassigned');
                                        $processedAtLabel = $existingCopy['processed_at'] ?? ($isRestrictedRegion ? 'Not available' : 'Not recorded');
                                        $uploadedAtLabel = $existingCopy['uploaded_at'] ?? null;
                                    @endphp
                                    <tr data-table-row-key="{{ $duplicate['row'] }}">
                                        <td>{{ $duplicate['row'] }}</td>
                                        <td>{{ $duplicate['cs_no'] }}</td>
                                        <td>{{ $processorLabel }}</td>
                                        <td>{{ $processedAtLabel }}</td>
                                        <td>
                                            <button type="button"
                                                    class="btn btn-secondary btn-sm"
                                                    data-view-duplicate-row="{{ $duplicate['row'] }}"
                                                    aria-expanded="false"
                                                    aria-controls="duplicateCopyPanel-{{ $duplicate['row'] }}">
                                                View Duplicate
                                            </button>
                                        </td>
                                    </tr>
                                    <tr id="duplicateCopyPanel-{{ $duplicate['row'] }}" class="import-duplicate-copy-row" data-duplicate-copy-panel="{{ $duplicate['row'] }}" hidden>
                                        <td colspan="5">
                                            <div class="import-duplicate-copy-card">
                                                <div class="import-duplicate-copy-header">
                                                    <div>
                                                        <strong>Previously uploaded copy &mdash; CS No. {{ $existingCopy['cs_no'] ?? $duplicate['cs_no'] }}</strong>
                                                    </div>
                                                </div>
                                                <div class="import-duplicate-audit-grid">
                                                    <div>
                                                        <span class="import-duplicate-audit-label">Processor</span>
                                                        <strong>{{ $processorLabel }}</strong>
                                                    </div>
                                                    <div>
                                                        <span class="import-duplicate-audit-label">When Processed</span>
                                                        <strong>{{ $processedAtLabel }}</strong>
                                                    </div>
                                                    @if($uploadedAtLabel && $uploadedAtLabel !== $processedAtLabel)
                                                        <div>
                                                            <span class="import-duplicate-audit-label">Originally Uploaded</span>
                                                            <strong>{{ $uploadedAtLabel }}</strong>
                                                        </div>
                                                    @endif
                                                    @if(!empty($existingCopy['region']) || !empty($existingCopy['branch']))
                                                        <div>
                                                            <span class="import-duplicate-audit-label">Area / Branch</span>
                                                            <strong>{{ trim(($existingCopy['region'] ?? '').(!empty($existingCopy['region']) && !empty($existingCopy['branch']) ? ' · ' : '').($existingCopy['branch'] ?? '')) }}</strong>
                                                        </div>
                                                    @endif
                                                </div>
                                                @if($existingCopy)
                                                    <div class="import-duplicate-compare-wrap">
                                                        <table class="import-duplicate-compare-table">
                                                            <thead>
                                                                <tr>
                                                                    <th scope="col">Field</th>
                                                                    <th scope="col">Previously Uploaded Copy</th>
                                                                    <th scope="col">Current Upload (Row {{ $duplicate['row'] }})</th>
                                                                </tr>
                                                            </thead>
                                                            <tbody>
                                                                @foreach($duplicateCopyFields as $copyKey => $copyLabel)
                                                                    @php
                                                                        $prevVal = $existingCopy[$copyKey] ?? null;
                                                                        $currVal = $incomingCopy[$copyKey] ?? null;
                                                                        $prevDisplay = filled($prevVal) ? (string) $prevVal : '(blank)';
                                                                        $currDisplay = filled($currVal) ? (string) $currVal : '(blank)';
                                                                        $normPrev = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string) $prevVal) ?? ''));
                                                                        $normCurr = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string) $currVal) ?? ''));
                                                                        $differs = $incomingCopy !== null && $normPrev !== $normCurr;
                                                                    @endphp
                                                                    <tr @class(['is-different' => $differs])>
                                                                        <th scope="row">{{ $copyLabel }}</th>
                                                                        <td>{{ $prevDisplay }}</td>
                                                                        <td>
                                                                            {{ $currDisplay }}
                                                                        </td>
                                                                    </tr>
                                                                @endforeach
                                                            </tbody>
                                                        </table>
                                                    </div>
                                                @elseif(! $isRestrictedRegion)
                                                    <p class="import-duplicate-copy-fallback">
                                                        <strong>Product / Color:</strong> {{ $duplicate['model'] ?? '(blank)' }} / {{ $duplicate['color'] ?? '(blank)' }}
                                                    </p>
                                                @endif
                                                <p class="import-duplicate-copy-note">{{ $duplicate['duplicate_prompt'] }}</p>
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    @if($matchingCount > 0)
                        <div class="import-duplicate-choice-box" role="region" aria-label="Upload confirmation choice">
                            <p class="import-duplicate-choice-question">
                                Would you like to upload the remaining {{ number_format($matchingCount) }} matching {{ \Illuminate\Support\Str::plural('vehicle', $matchingCount) }}?
                            </p>
                            <p class="import-duplicate-choice-hint">
                                Select <strong>Yes</strong> to upload the {{ number_format($matchingCount) }} {{ \Illuminate\Support\Str::plural('vehicle', $matchingCount) }} matching Fees (LTO FEES) and skip the {{ number_format($duplicateCount) }} existing CS no.
                                @if($unmatchedCount > 0)
                                    (plus {{ number_format($unmatchedCount) }} unmatched {{ \Illuminate\Support\Str::plural('vehicle', $unmatchedCount) }} that must be fixed)
                                @endif
                                , or select <strong>No</strong> to cancel this import.
                            </p>
                        </div>
                    @else
                        <p class="import-review-modal-empty">
                            @if($unmatchedCount > 0)
                                No remaining vehicles match the variants in Fees (LTO FEES). Fix the {{ number_format($unmatchedCount) }} unmatched {{ \Illuminate\Support\Str::plural('vehicle', $unmatchedCount) }} before uploading again.
                            @else
                                All {{ number_format($totalUploadedCount) }} uploaded records already exist. There are no new records to import.
                            @endif
                        </p>
                    @endif
                </div>
                <div class="modal-footer">
                    @if($matchingCount > 0)
                        <button type="submit" form="cancelYanaImport" class="btn btn-secondary">No, cancel import</button>
                        <button type="button" id="continueNonDuplicateImport" class="btn btn-primary">Yes, upload {{ number_format($matchingCount) }} remaining matching {{ \Illuminate\Support\Str::plural('vehicle', $matchingCount) }}</button>
                    @else
                        <button type="submit" form="cancelYanaImport" class="btn btn-secondary">Cancel import</button>
                    @endif
                </div>
            </div>
        </div>
    @endif
    @if($errors->any())
        @include('lto._import-errors', ['importErrors' => [
            'messages' => $errors->all(),
            'description' => 'No vehicle records were saved. Your YANA import is still pending. Review the errors before continuing.',
            'review_pending' => true,
        ]])
    @endif
    <dialog id="confirm-import-loading-modal" class="confirm-import-loading-modal rfp-upload-progress-modal" aria-labelledby="confirmImportLoadingTitle" aria-describedby="confirmImportLoadingText" aria-modal="true" tabindex="-1">
        <div class="closed-import-upload-card">
            <div class="closed-import-upload-header">
                <h4>
                    <span class="closed-import-upload-spinner" id="confirmImportLoadingSpinner" aria-hidden="true"></span>
                    <span id="confirmImportLoadingTitle" data-upload-dock-title-text>Importing vehicle records</span>
                </h4>
            </div>
            <p id="confirmImportLoadingText" class="closed-import-upload-desc" role="status" aria-live="polite">Please wait while your vehicle information is saved.</p>
            <ol id="confirm-import-progress-files" class="rfp-upload-progress-files closed-import-upload-files" aria-label="Vehicle import progress" tabindex="0">
                <li class="rfp-upload-file" id="confirmImportProgressItem" data-upload-state="uploading">
                    <div class="rfp-upload-file-heading">
                        <span class="rfp-upload-file-name" data-upload-file-name>{{ $preview['_filename'] ?? 'YANA report import' }}</span>
                        <span class="rfp-upload-file-percent" id="confirmImportProgressPercent" data-upload-file-percent aria-hidden="true">1%</span>
                    </div>
                    <p class="rfp-upload-file-meta">{{ number_format($matchingCount) }} matching {{ \Illuminate\Support\Str::plural('vehicle', $matchingCount) }} &middot; YANA report import</p>
                    <progress id="confirmImportProgressBar" class="rfp-upload-file-progress" data-upload-file-progress max="100" value="1" aria-label="Import progress for {{ $preview['_filename'] ?? 'YANA report import' }}"></progress>
                    <p id="confirmImportProgressStatus" class="rfp-upload-file-status" data-upload-file-status>Importing…</p>
                </li>
            </ol>
            <p class="rfp-hint confirm-import-progress-hint">Import reaches 100% after checking and saving are complete. Keep this page open.</p>
        </div>
    </dialog>
</div>
@endsection

@push('styles')
<link rel="stylesheet" href="{{ asset('css/unified-processing.css') }}?v={{ filemtime(public_path('css/unified-processing.css')) }}">
<link rel="stylesheet" href="{{ asset('css/lto-import-review.css') }}?v={{ filemtime(public_path('css/lto-import-review.css')) }}">
@endpush

@push('scripts')
<script src="{{ asset('js/lto-import-duplicates.js') }}?v={{ filemtime(public_path('js/lto-import-duplicates.js')) }}" defer></script>
<script src="{{ asset('js/unified-processing.js') }}?v={{ filemtime(public_path('js/unified-processing.js')) }}" defer></script>
<script src="{{ asset('js/lto-import-review.js') }}?v={{ filemtime(public_path('js/lto-import-review.js')) }}" defer></script>
@endpush
