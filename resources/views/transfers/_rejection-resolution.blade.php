@if($canResolve)
    <div class="transfer-resolution-choices" data-transfer-resolution>
        <p class="transfer-form-help">{{ $canResubmit ? 'This transfer is still ongoing. Fix the request and continue the transfer, or cancel it to resume RFP submission in the current area.' : 'This transfer is still ongoing. Cancel it to resume RFP submission in the current area.' }}</p>
        <div class="transfer-form-actions">
            @if($canResubmit)
                <button type="button" class="btn btn-primary" data-transfer-resolution-open aria-haspopup="dialog" aria-controls="transfer-resolution-modal">Fix and continue</button>
            @endif
            @if($canCancelRejected)
                <form method="POST" action="{{ route('transfers.cancel', $transfer) }}" data-confirm="Cancel this ongoing transfer and resume RFP submission in the current area?" data-confirm-title="Cancel transfer?" data-confirm-accept="Cancel transfer" data-confirm-tone="warning">
                    @csrf
                    <input type="hidden" name="return_to" value="transfer">
                    <button type="submit" class="btn btn-secondary transfer-reject-button">Cancel transfer</button>
                </form>
            @endif
        </div>
    </div>
@endif

@if($canResubmit)
    <dialog id="transfer-resolution-modal" class="transfer-resolution-modal" aria-labelledby="transferResolutionTitle" data-transfer-resolution-modal @if($errors->any() && (string) old('transfer_resolution_id') === (string) $transfer->id) data-reopen @endif>
        <div class="transfer-resolution-heading">
            <h2 id="transferResolutionTitle">Fix and continue transfer</h2>
            <button type="button" class="transfer-resolution-close" data-transfer-resolution-close aria-label="Close transfer correction">&times;</button>
        </div>
        <form id="rejected-transfer-continue" method="POST" action="{{ route('transfers.resubmit', $transfer) }}" enctype="multipart/form-data">
            @csrf
            <input type="hidden" name="transfer_resolution_id" value="{{ $transfer->id }}">
            <input type="hidden" name="to_area" value="{{ $transfer->to_area }}">
            <p class="transfer-form-help">Continue the transfer from {{ $transfer->from_area }} to {{ $transfer->to_area }}. All previously sent attachments will stay attached to the request.</p>
            <div class="transfer-form-field">
                <label for="retry_transfer_notes">New remarks <span aria-hidden="true">*</span></label>
                <textarea id="retry_transfer_notes" name="transfer_notes" class="form-control transfer-reason-input" rows="6" required maxlength="1000" placeholder="Explain how the rejection has been addressed...">{{ (string) old('transfer_resolution_id') === (string) $transfer->id ? old('transfer_notes') : '' }}</textarea>
                @error('transfer_notes')<p class="transfer-field-error" role="alert">{{ $message }}</p>@enderror
            </div>
            @include('transfers._document-upload', ['documentInputId' => 'rejected_transfer_documents', 'documentExistingCount' => 0])
            <p class="transfer-form-help">Add up to 10 additional documents if needed. Previously sent files are kept automatically.</p>
            @foreach($errors->get('documents.*') as $documentErrors)
                @foreach($documentErrors as $documentError)<p class="transfer-field-error" role="alert">{{ $documentError }}</p>@endforeach
            @endforeach
            @error('documents')<p class="transfer-field-error" role="alert">{{ $message }}</p>@enderror
            <div class="transfer-form-actions">
                <button type="button" class="btn btn-secondary" data-transfer-resolution-close>Back</button>
                <button type="submit" class="btn btn-primary">Continue transfer</button>
            </div>
        </form>
    </dialog>
    @push('scripts')
        <script src="{{ asset('js/transfer-resolution.js') }}?v={{ filemtime(public_path('js/transfer-resolution.js')) }}" defer></script>
    @endpush
@endif
