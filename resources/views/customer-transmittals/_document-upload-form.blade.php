@php
    $stepForm = $step['form'] ?? null;
    $stepUploaded = $stepForm?->isTransmitted() ?? false;
    $stepIsCurrentForm = $stepForm?->is($transmittal) ?? false;
    $stepFileId = $stepIsCurrentForm ? 'signedTransmittalFile' : 'signedTransmittalFile-'.$stepForm?->id;
    $stepCardKey = $step['cardKey'] ?? strtolower((string) ($step['destination'] ?? 'dealer'));
    $stepDestination = $step['destination'] ?? 'Dealer';
    $stepLabel = match ($stepDestination) {
        'CNC' => 'Transmittal to C&C',
        'Dealer' => 'Transmittal to Dealer',
        default => 'Transmittal to '.$stepDestination,
    };
@endphp
<div @class(['rfp-registration-file' => $nestedCard, 'has-document' => $nestedCard && $stepUploaded])>
    @if($stepUploaded)
        <div class="rfp-registration-file-heading">
            <strong>{{ $stepLabel }}</strong>
            <span>Uploaded</span>
        </div>
    @endif

    @if(!empty($step['message']))
        <p class="rfp-hint">{{ $step['message'] }}</p>
    @endif
    @if(!empty($step['lockReason']))
        <p class="rfp-hint">{{ $step['lockReason'] }}</p>
    @endif
    @if(!empty($step['prepareUrl']))
        <a href="{{ $step['prepareUrl'] }}" class="btn btn-primary btn-sm" data-prepare-document-transmittal>{{ $step['prepareLabel'] ?? ('Create '.$step['title'].' Form') }}</a>
    @endif

    @if($stepForm)
        @if($stepUploaded)
            @php
                $stepPreviewUrl = route('customer-transmittals.preview', $stepForm);
                $stepDownloadUrl = route('customer-transmittals.preview', [$stepForm, 'download' => 1]);
                $stepFilename = $stepForm->original_name ?: 'signed-transmittal.pdf';
                $stepMime = $stepForm->mime_type ?: 'application/pdf';
                $stepAudit = 'Uploaded by '.($stepForm->uploadedBy?->name ?: 'LTO team')
                    .($stepForm->transmitted_at ? ' on '.$stepForm->transmitted_at->copy()->timezone('Asia/Manila')->format('M d, Y, g:i A').' PHT' : '');
            @endphp
            <div class="rfp-registration-file-row">
                <a class="rfp-registration-download rfp-doc-preview-trigger"
                   href="{{ $stepPreviewUrl }}"
                   data-preview-url="{{ $stepPreviewUrl }}"
                   data-download-url="{{ $stepDownloadUrl }}"
                   data-doc-title="{{ $stepLabel }}"
                   data-filename="{{ $stepFilename }}"
                   data-mime="{{ $stepMime }}"
                   data-doc-vehicle="{{ $step['destination'] ?? 'Transmittal' }}"
                   data-audit="{{ $stepAudit }}"
                   aria-haspopup="dialog" aria-controls="rfp-document-viewer-modal" data-loading-skip
                   title="Click to view {{ $stepFilename }} in modal">
                    <svg width="15" height="15" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" style="flex-shrink:0;color:#0284c7;"><path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                    <x-attachment-icon :filename="$stepFilename" :mime="$stepMime" />
                    <span class="rfp-doc-filename-text">{{ $stepFilename }}</span>
                </a>
                <a href="{{ $stepDownloadUrl }}" data-loading-skip
                   class="rfp-direct-download-icon"
                   title="Download {{ $stepFilename }} directly"
                   aria-label="Download {{ $stepFilename }} directly">
                    <svg width="13" height="13" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                </a>
                @if($step['canUndo'] ?? false)
                    <form method="POST" action="{{ route('customer-transmittals.undo', $stepForm) }}"
                          data-snap-on-submit='[data-transmittal-document-step="{{ $stepCardKey }}"]'
                          data-confirm="Undo this signed transmittal upload?"
                          data-confirm-title="Undo signed transmittal?" data-confirm-accept="Undo upload" data-confirm-tone="warning"
                          style="margin:0;flex-shrink:0;">
                        @csrf
                        @if(!empty($returnRecordId))
                            <input type="hidden" name="return_record_id" value="{{ $returnRecordId }}">
                        @endif
                        @if(!empty($returnFrom))
                            <input type="hidden" name="from" value="{{ $returnFrom }}">
                        @endif
                        <button type="submit" class="btn btn-secondary btn-sm">Undo</button>
                    </form>
                @elseif(auth()->user()->can('administer-processing-records'))
                    @php
                        $stepAdminTrPlan = app(\App\Services\AdminUndoPrerequisiteService::class)->forTransmittal($stepForm);
                        $stepAdminBlocker = $stepAdminTrPlan['undo_scan']['blocker_summary'] ?? null;
                    @endphp
                    <form method="POST" action="{{ route('customer-transmittals.admin.undo-scan', $stepForm) }}"
                          data-confirm="Undo the signed transmittal scan on {{ $stepForm->reference() }}? Returned to Pending.{{ $stepAdminBlocker ? ' Prerequisite(s) will be cleared automatically first: '.$stepAdminBlocker : '' }}"
                          data-confirm-title="Undo signed transmittal?" data-confirm-accept="Undo scan" data-confirm-tone="warning"
                          data-confirm-password
                          style="margin:0;flex-shrink:0;">
                        @csrf
                        <button type="submit" class="btn btn-secondary btn-sm" @if($stepAdminBlocker) title="Will auto-resolve prerequisite: {{ $stepAdminBlocker }}" @endif>Undo</button>
                    </form>
                @endif
            </div>
            @if($stepForm->transmitted_at)
                <p class="rfp-hint">{{ $stepForm->transmitted_at->copy()->timezone('Asia/Manila')->format('M d, Y, g:i A') }}</p>
            @endif
        @elseif($step['canUpload'] ?? false)
            
            <form action="{{ route('customer-transmittals.upload', $stepForm) }}" method="POST" enctype="multipart/form-data" class="transmittal-signed-upload-form" @if($stepIsCurrentForm) id="signedTransmittalForm" @endif>
                @csrf
                <input type="hidden" name="transmittal_form" value="{{ $stepForm->id }}">
                @if(!empty($returnRecordId))
                    <input type="hidden" name="return_record_id" value="{{ $returnRecordId }}">
                @endif
                @if(!empty($returnFrom))
                    <input type="hidden" name="from" value="{{ $returnFrom }}">
                @endif
                <div>
                    <label class="rfp-field-label" for="{{ $stepFileId }}">Signed Transmittal File</label>
                    <p class="rfp-registration-drop-hint">PDF, JPG or PNG · max 10 MB</p>
                    <input type="file" name="document" id="{{ $stepFileId }}" class="form-control transmittal-file-input" accept="application/pdf,image/jpeg,image/png,.pdf,.jpg,.jpeg,.png" required>
                    <p class="rfp-registration-drop-hint" data-transmittal-upload-status role="status" aria-live="polite"></p>
                    @if((int) old('transmittal_form', $transmittal->id) === (int) $stepForm->id)
                        @error('document')
                            <p class="rfp-registration-drop-error" role="alert">{{ $message }}</p>
                        @enderror
                    @endif
                </div>
                <div class="rfp-actions">
                    <button type="submit" class="btn btn-primary btn-sm">Upload Signed Transmittal</button>
                </div>
            </form>
        @endif
        @if(!empty($step['canViewBankReceipt']))
            @include('customer-transmittals._bank-receipt-card', [
                'receiptForm' => $stepForm,
                'canUploadReceipt' => $step['canUploadBankReceipt'] ?? false,
                'canUndoReceipt' => $step['canUndoBankReceipt'] ?? false,
                'nested' => true,
                'isCurrentForm' => $stepIsCurrentForm,
                'returnRecordId' => $returnRecordId ?? null,
                'returnFrom' => $returnFrom ?? null,
            ])
        @endif
    @endif
</div>
