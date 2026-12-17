@if(auth()->user()?->isDealerPortalViewer() && app(\App\Services\VehicleReceipt::class)->eligible($receiptRecord))
    @php
        $explicitReceiptStage = $receiptStageOverride ?? ($receiptRecord->requiresTwoTransmittals() ? ($transmittalStage ?? request('transmittal_stage') ?? app(\App\Services\DealerReceivingStage::class)->resolve($receiptRecord)) : null);
        $receiptRouteParameters = array_filter(['record' => $receiptRecord, ...($explicitReceiptStage ? ['transmittal_stage' => $explicitReceiptStage] : []), 'from' => $navFrom ?? null]);
    @endphp
    <a href="{{ route('lto.receipt', $receiptRouteParameters) }}" data-loading-skip
        class="{{ ($receiptIconOnly ?? false) ? 'unified-icon-action' : ($receiptButtonClass ?? 'btn btn-primary') }}"
        data-receipt-open data-receipt-pdf="{{ route('lto.receipt.pdf', [...$receiptRouteParameters, 'download' => 1]) }}"
        data-receipt-label="{{ $receiptRecord->cs_no }}"
        @isset($receiptDraftForm) data-receipt-draft-form="{{ $receiptDraftForm }}" @endisset
        data-receipt-documents-url="{{ route('lto.show', $receiptRouteParameters) }}#dealer-receipt-documents"
        aria-haspopup="dialog" aria-controls="vehicle-receipt-modal" aria-expanded="false"
        title="{{ $receiptButtonTitle ?? ('Print receipt for vehicle '.$receiptRecord->cs_no) }}" aria-label="{{ $receiptButtonTitle ?? ('Print receipt for vehicle '.$receiptRecord->cs_no) }}">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9V3h12v6M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><path d="M6 14h12v8H6zM18 12h.01"/></svg>
        @unless($receiptIconOnly ?? false)<span>{{ $receiptButtonText ?? 'Print receipt' }}</span>@endunless
    </a>
@endif
