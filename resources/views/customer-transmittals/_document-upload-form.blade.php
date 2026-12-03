@php
    $stepForm = $step['form'] ?? null;
    $stepUploaded = $stepForm?->isTransmitted() ?? false;
    $stepIsCurrentForm = $stepForm?->is($transmittal) ?? false;
    $stepFileId = $stepIsCurrentForm ? 'signedTransmittalFile' : 'signedTransmittalFile-'.$stepForm?->id;
    $stepCardKey = $step['cardKey'] ?? strtolower((string) ($step['destination'] ?? 'dealer'));
    $stepLabel = ($step['destination'] ?? 'Dealer').' · '.$step['title'];
    $stepStatus = $step['status'] ?? match (true) {
        $stepUploaded => 'Signed Scan Uploaded',
        $stepForm !== null => 'Pending Signed Scan',
        !empty($step['prepareUrl']) => 'Ready to Prepare',
        default => 'Pending',
    };
@endphp
<div @class(['rfp-registration-file' => $nestedCard, 'has-document' => $nestedCard && $stepUploaded])>
    <div class="rfp-registration-file-heading">
        <strong>{{ $step['title'] }}@if($showDestination) · {{ $step['destination'] }}@endif</strong>
        <span>{{ $stepStatus }}</span>
    </div>

    @if(!empty($step['message']))
        <p class="rfp-hint">{{ $step['message'] }}</p>
    @endif
    @if(!empty($step['lockReason']))
        <p class="rfp-hint">{{ $step['lockReason'] }}</p>
    @endif
    @if(!empty($step['prepareUrl']))
        <a href="{{ $step['prepareUrl'] }}" class="btn btn-primary btn-sm" data-prepare-document-transmittal>{{ $step['prepareLabel'] ?? ('Prepare '.$step['title'].' Form') }}</a>
    @endif

    @if($stepForm)
        @unless($stepIsCurrentForm)
            <p class="rfp-hint"><a href="{{ route('customer-transmittals.show', $stepForm) }}">{{ $stepForm->reference() }}</a></p>
        @endunless
        @if($stepUploaded)
            <div class="rfp-registration-file-row">
                <a class="rfp-registration-download rfp-doc-preview-trigger"
                   href="{{ route('customer-transmittals.preview', $stepForm) }}"
                   data-preview-url="{{ route('customer-transmittals.preview', $stepForm) }}"
                   data-download-url="{{ route('customer-transmittals.preview', [$stepForm, 'download' => 1]) }}"
                   data-doc-title="{{ $stepLabel }}"
                   data-filename="{{ $stepForm->original_name ?: 'signed-transmittal.pdf' }}"
                   data-doc-vehicle="{{ $stepForm->reference() }}"
                   data-audit="Uploaded by {{ $stepForm->uploadedBy?->name ?: 'LTO team' }}"
                   aria-haspopup="dialog" aria-controls="rfp-document-viewer-modal" data-loading-skip>
                    <x-attachment-icon :filename="$stepForm->original_name ?: 'signed-transmittal.pdf'" :mime="$stepForm->mime_type ?: 'application/pdf'" />
                    <span class="rfp-doc-filename-text">{{ $stepForm->original_name ?: 'Signed Scan' }}</span>
                </a>
                @if($step['canUndo'] ?? false)
                    <form method="POST" action="{{ route('customer-transmittals.undo', $stepForm) }}"
                          data-snap-on-submit='[data-transmittal-document-step="{{ $stepCardKey }}"]'
                          data-confirm="Undo this signed transmittal upload?"
                          data-confirm-title="Undo signed transmittal?" data-confirm-accept="Undo upload" data-confirm-tone="warning">
                        @csrf
                        @if(!empty($returnRecordId))
                            <input type="hidden" name="return_record_id" value="{{ $returnRecordId }}">
                        @endif
                        @if(!empty($returnFrom))
                            <input type="hidden" name="from" value="{{ $returnFrom }}">
                        @endif
                        <button type="submit" class="btn btn-secondary btn-sm">Undo</button>
                    </form>
                @endif
            </div>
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
                    <p class="rfp-registration-drop-hint">Choose a signed PDF, JPG, or PNG file up to 10 MB.</p>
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
    @endif
</div>
