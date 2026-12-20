@php
    $canViewRequestFees = auth()->user()->canViewRfpFees();
    $shortPaymentAvailableRecordIds = $shortPaymentAvailableRecordIds ?? [];
    $shortPaymentRecordIds = $rfp->items
        ->filter(function ($item) use ($rfp, $shortPaymentAvailableRecordIds) {
            if ($item->record === null || !in_array((int) $item->lto_record_id, $shortPaymentAvailableRecordIds, true)) {
                return false;
            }
            if (in_array($rfp->short_payment_decision, ['allowed', 'none'], true)) {
                return true;
            }
            if ($item->record->hasConfirmedRegistrationDocuments()) {
                return true;
            }
            return $item->registrationDocumentsComplete()
                && ($item->registrationDocumentsVerified() || in_array($rfp->status, ['Closed', 'Completed', 'Registered', 'Finished'], true));
        })
        ->pluck('lto_record_id')->unique()->values()->all();

    $companionRfpSections = collect($companionRfpSections ?? []);
    $allDisplayedRfps = collect([$rfp])->concat($companionRfpSections->pluck('rfp'))->values();
    $regRfpCount = $allDisplayedRfps->filter(fn ($entry) => $entry->request_type !== 'LTO Fees - Short Payment')->count();
    $spRfpCount = $allDisplayedRfps->filter(fn ($entry) => $entry->request_type === 'LTO Fees - Short Payment')->count();
    $rfpButtonLabelFor = function ($entry) use ($regRfpCount, $spRfpCount): string {
        $isSp = $entry->request_type === 'LTO Fees - Short Payment';
        $base = $isSp ? 'View RFP Short Payment' : 'View RFP Registration';
        $sameTypeCount = $isSp ? $spRfpCount : $regRfpCount;
        $series = $entry->request_series_code ?: $entry->rfp_number;

        return $sameTypeCount > 1 && filled($series) ? "{$base} ({$series})" : $base;
    };
    $rfpModalId = 'rfp-document-modal';
    $isDestinationReturnedRfp = $rfp->isDestinationReturnedTransferFor(auth()->user())
        || (isset($record) && $record !== null && $record->isDestinationReturnedTransferViewer(auth()->user()));
@endphp
@if(!$isDestinationReturnedRfp && auth()->user()->can('create-payment-requests') && $rfp->canCreateShortPayment() && !empty($shortPaymentRecordIds))
    @php
        $spDraftRecordIds = (isset($record) && $record !== null)
            ? [(int) $record->id]
            : $shortPaymentRecordIds;
        $rfpActiveSpDraft = \App\Models\ShortPaymentDraft::query()
            ->where('status', \App\Models\ShortPaymentDraft::STATUS_DRAFT)
            ->whereHas('records', fn ($r) => $r->whereIn('lto_records.id', $spDraftRecordIds))
            ->with('records:id')
            ->latest('id')
            ->first();
    @endphp
    @if($rfpActiveSpDraft)
        <a href="{{ route('lto.index', ['rfp_type' => 'short_payment', 'compose_type' => 'short_payment', 'record_ids' => $rfpActiveSpDraft->records->pluck('id')->all() ?: $shortPaymentRecordIds, 'sp_draft' => $rfpActiveSpDraft->token]) }}" class="btn btn-secondary" style="border-color:#f59e0b;color:#92400e;">Resume Short Payment</a>
    @else
        <form method="POST" action="{{ route('rfp.short-payment-draft.store') }}" style="margin:0">
            @csrf
            @foreach($shortPaymentRecordIds as $spRecId)
                <input type="hidden" name="record_ids[]" value="{{ $spRecId }}">
            @endforeach
            <input type="hidden" name="source_rfp_id" value="{{ $rfp->id }}">
            <button type="submit" class="btn btn-secondary">Create RFP Short Payment</button>
        </form>
    @endif
@endif
@if($canViewRequestFees)
    <button type="button" class="btn btn-primary" data-rfp-document-open="{{ $rfpModalId }}" aria-haspopup="dialog" aria-controls="{{ $rfpModalId }}" aria-expanded="false">{{ $rfpButtonLabelFor($rfp) }}</button>
    @foreach($companionRfpSections as $companionSection)
        @php
            $companionRfp = $companionSection['rfp'];
            $companionModalId = 'rfp-document-modal-'.$companionRfp->id;
        @endphp
        <button type="button" class="btn btn-primary" data-rfp-document-open="{{ $companionModalId }}" aria-haspopup="dialog" aria-controls="{{ $companionModalId }}" aria-expanded="false">{{ $rfpButtonLabelFor($companionRfp) }}</button>
    @endforeach
@endif
@foreach($transmittalPrintableEntries ?? [] as $printableEntry)
    <button type="button"
            class="btn btn-primary"
            data-transmittal-document-open="{{ $printableEntry['modalId'] }}"
            aria-haspopup="dialog"
            aria-controls="{{ $printableEntry['modalId'] }}"
            aria-expanded="{{ !empty($printableEntry['isPrintOpen']) ? 'true' : 'false' }}">
        {{ $printableEntry['buttonLabel'] }}
    </button>
@endforeach
@if($rfp->request_type === 'LTO Fees - Short Payment')
    @if($rfp->status === 'Cancelled')
        <span class="badge rfp-status-cancelled" style="align-self:center;">Short Payment Cancelled</span>
    @endif
@elseif(!$isDestinationReturnedRfp && auth()->user()->can('mark-payment-requests-paid', $rfp) && $rfp->request_type !== 'LTO Registration Fees' && !in_array($rfp->status, ['Paid', 'Closed', 'Completed', 'Registered', 'Cancelled', 'Finished'], true))
    <form method="POST" action="{{ route('rfp.paid', $rfp) }}" style="margin:0" data-confirm="Mark this Request for Payment as paid?" data-confirm-title="Mark request as paid" data-confirm-accept="Mark as paid" data-confirm-tone="success">
        @csrf
        <button type="submit" class="btn btn-success">Mark as paid</button>
    </form>
@endif
@include('transfers._transfer-modal', ['rfp' => $rfp, 'showTransferredBadge' => false])
@include('admin._request-controls', ['rfp' => $rfp, 'showRemoval' => true])
