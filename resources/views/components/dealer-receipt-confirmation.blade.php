@if(auth()->user()?->isDealerPortalViewer() && !empty($step['dealer_receipts']))
    @pushOnce('styles', 'dealer-receipt-documents-styles')
        <link rel="stylesheet" href="{{ asset('css/dealer-receipt-documents.css') }}?v={{ filemtime(public_path('css/dealer-receipt-documents.css')) }}">
    @endPushOnce
    <div class="dealer-receipt-timeline-summary">
        @foreach($step['dealer_receipts'] as $confirmation)
            @php
                $receiptVehicle = $confirmation['record'];
                $canReceivePlate = (bool) ($confirmation['can_receive_plate'] ?? $receiptVehicle->canDealerReceivePhysicalPlate());
                $requiredColumns = $receiptVehicle->dealerReceiptRequiresCr()
                    ? ['dealer_received_or_at', 'dealer_received_cr_at', 'dealer_received_plate_at']
                    : ['dealer_received_or_at', 'dealer_received_plate_at'];
                $receivedCount = collect($requiredColumns)
                    ->filter(fn ($column) => $receiptVehicle->{$column} !== null)->count();
            @endphp
            <p>CS #{{ $receiptVehicle->cs_no }}: {{ $receiptVehicle->dealerReceiptComplete() && $confirmation['can_confirm'] ? ($receiptVehicle->dealer_received_cr_at ? 'All Received · COMPLETED' : 'Receiving Complete · COMPLETED') : ($receiptVehicle->dealerReceiptPartiallyComplete() ? 'OR/CR Received' : $receivedCount.' of '.count($requiredColumns).' required items received') }}@if(!$canReceivePlate && $receiptVehicle->dealer_received_plate_at === null) · Physical Plate awaiting transmittal @endif</p>
            
        @endforeach
    </div>
@endif
